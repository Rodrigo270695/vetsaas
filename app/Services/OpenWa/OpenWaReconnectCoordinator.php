<?php

declare(strict_types=1);

namespace App\Services\OpenWa;

use App\Jobs\ReconnectOpenWaSessionJob;
use App\Models\PlatformWhatsAppSession;
use App\Models\Tenant;
use App\Models\TenantWhatsAppSession;
use App\Services\Subscriptions\TenantSubscriptionAccess;
use App\Support\OpenWa\OpenWaReconnectBackoff;
use App\Support\OpenWa\OpenWaReconnectPolicy;
use App\Support\OpenWa\OpenWaSessionStatusClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Refresca estados (por sesión o listado) y encola
 * reconexiones seriales. Nunca dispara start masivo.
 *
 * @phpstan-type QueueItem array{kind: 'platform'|'tenant', id: string}
 */
final class OpenWaReconnectCoordinator
{
    public const CHAIN_CACHE_KEY = 'openwa:reconnect-serial';

    public function __construct(
        private readonly OpenWaClient $client,
        private readonly TenantSubscriptionAccess $access,
    ) {}

    /**
     * @return array{refreshed: int, queued: int, skipped_live: int, chain_already_running: bool}
     */
    public function syncAndEnqueue(): array
    {
        if (! $this->client->ping()) {
            Log::warning('OpenWA ping failed; sync skipped to avoid aggravating legacy gateway');

            return [
                'refreshed' => 0,
                'queued' => 0,
                'skipped_live' => 0,
                'chain_already_running' => false,
            ];
        }

        $refreshed = $this->refreshAllRemoteStatuses();
        $queue = $this->pendingQueue();
        $skippedLive = max(0, $refreshed - count($queue));

        $maxReconnects = max(1, (int) config('openwa.sync_max_reconnects_per_run', 1));
        if (count($queue) > $maxReconnects) {
            $queue = array_slice($queue, 0, $maxReconnects);
        }

        if ($queue === []) {
            return [
                'refreshed' => $refreshed,
                'queued' => 0,
                'skipped_live' => $skippedLive,
                'chain_already_running' => false,
            ];
        }

        if (Cache::has(self::CHAIN_CACHE_KEY)) {
            Log::info('OpenWA reconnect chain already running; new downs wait for the next cycle', [
                'pending' => count($queue),
            ]);

            return [
                'refreshed' => $refreshed,
                'queued' => 0,
                'skipped_live' => $skippedLive,
                'chain_already_running' => true,
            ];
        }

        Cache::put(self::CHAIN_CACHE_KEY, [
            'total' => count($queue),
            'started_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        ReconnectOpenWaSessionJob::dispatch($queue, 0);

        return [
            'refreshed' => $refreshed,
            'queued' => count($queue),
            'skipped_live' => $skippedLive,
            'chain_already_running' => false,
        ];
    }

    public function releaseChain(): void
    {
        Cache::forget(self::CHAIN_CACHE_KEY);
    }

    public function touchChainTtl(): void
    {
        $payload = Cache::get(self::CHAIN_CACHE_KEY);
        if ($payload === null) {
            $payload = ['total' => 0, 'started_at' => now()->toIso8601String()];
        }

        Cache::put(self::CHAIN_CACHE_KEY, $payload, now()->addHours(2));
    }

    public function refreshAllRemoteStatuses(): int
    {
        $mode = strtolower(trim((string) config('openwa.sync_refresh_mode', 'per_session')));

        if ($mode === 'list') {
            $this->client->forgetSessionListCache();

            return $this->refreshAllFromList();
        }

        return $this->refreshAllFromPerSessionGet();
    }

    public function refreshAllFromList(): int
    {
        try {
            $list = $this->client->listSessions();
        } catch (OpenWaRateLimitedException $e) {
            Log::warning('OpenWA listSessions 429 during status refresh', [
                'error' => $e->getMessage(),
            ]);

            return 0;
        } catch (\Throwable $e) {
            Log::warning('OpenWA listSessions failed during status refresh', [
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        $byId = [];
        $byName = [];
        foreach ($list as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['id'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ($id !== '') {
                $byId[$id] = $row;
            }
            if ($name !== '') {
                $byName[$name] = $row;
            }
        }

        $updated = 0;

        $tenants = TenantWhatsAppSession::query()->get();
        foreach ($tenants as $session) {
            $remote = $this->matchRemote($session->openwa_session_id, $session->openwa_session_name, $byId, $byName);
            if ($remote === null) {
                continue;
            }
            $this->applyRemote($session, $remote);
            $updated++;
        }

        $platforms = PlatformWhatsAppSession::query()->get();
        foreach ($platforms as $session) {
            $remote = $this->matchRemote($session->openwa_session_id, $session->openwa_session_name, $byId, $byName);
            if ($remote === null) {
                continue;
            }
            $this->applyRemote($session, $remote);
            $updated++;
        }

        return $updated;
    }

    /**
     * GET /api/sessions/{id} por sesión registrada (menos bloqueo que listar todo en legacy-cpu).
     */
    public function refreshAllFromPerSessionGet(): int
    {
        $updated = 0;
        $pauseMs = max(0, (int) config('openwa.sync_pause_ms', 700));

        $tenants = TenantWhatsAppSession::query()->get();
        foreach ($tenants as $session) {
            $id = trim((string) $session->openwa_session_id);
            if ($id === '') {
                continue;
            }
            try {
                $remote = $this->client->tryGetSession($id);
            } catch (OpenWaRateLimitedException $e) {
                Log::warning('OpenWA per-session refresh hit 429', ['error' => $e->getMessage()]);

                break;
            }
            if ($remote === null) {
                continue;
            }
            $this->applyRemote($session, $remote);
            $updated++;
            if ($pauseMs > 0) {
                usleep($pauseMs * 1000);
            }
        }

        $platforms = PlatformWhatsAppSession::query()->get();
        foreach ($platforms as $session) {
            $id = trim((string) $session->openwa_session_id);
            if ($id === '') {
                continue;
            }
            try {
                $remote = $this->client->tryGetSession($id);
            } catch (OpenWaRateLimitedException $e) {
                Log::warning('OpenWA per-session refresh hit 429 (platform)', ['error' => $e->getMessage()]);

                break;
            }
            if ($remote === null) {
                continue;
            }
            $this->applyRemote($session, $remote);
            $updated++;
            if ($pauseMs > 0) {
                usleep($pauseMs * 1000);
            }
        }

        return $updated;
    }

    /**
     * @return list<QueueItem>
     */
    public function pendingQueue(): array
    {
        $queue = [];

        $platformName = trim((string) config('openwa.platform_session_name', 'vetsaas-platform'));
        $platform = PlatformWhatsAppSession::query()
            ->when($platformName !== '', fn ($q) => $q->where('openwa_session_name', $platformName))
            ->orderByDesc('updated_at')
            ->first();

        if ($platform instanceof PlatformWhatsAppSession) {
            $platformSessionId = trim((string) $platform->openwa_session_id);
            if (
                $platformSessionId !== ''
                && ! OpenWaReconnectBackoff::isCoolingDown($platformSessionId)
                && OpenWaReconnectPolicy::shouldEnqueueAutoReconnect(
                    (string) $platform->status,
                    (bool) $platform->auto_reconnect,
                    filled($platform->phone),
                    true,
                    OpenWaSessionStatusClock::touchedAt($platform, (string) $platform->status)
                        ?? $platform->status_changed_at
                        ?? $platform->created_at,
                )
            ) {
                $queue[] = ['kind' => 'platform', 'id' => (string) $platform->id];
            }
        }

        $tenants = Tenant::query()
            ->whereIn('estado', ['trial', 'active'])
            ->with(['whatsappSession', 'subscriptions.plan'])
            ->get()
            ->filter(function (Tenant $tenant): bool {
                if (! $tenant->qualifiesForPaidWhatsApp() || ! $this->access->allowsAccess($tenant)) {
                    return false;
                }

                $session = $tenant->whatsappSession;
                if (! $session instanceof TenantWhatsAppSession) {
                    return false;
                }

                $sessionId = trim((string) $session->openwa_session_id);
                if ($sessionId === '' || OpenWaReconnectBackoff::isCoolingDown($sessionId)) {
                    return false;
                }

                return OpenWaReconnectPolicy::shouldEnqueueAutoReconnect(
                    (string) $session->status,
                    (bool) $session->auto_reconnect,
                    filled($session->phone),
                    true,
                    OpenWaSessionStatusClock::touchedAt($session, (string) $session->status)
                        ?? $session->status_changed_at
                        ?? $session->created_at,
                );
            })
            ->sortBy(fn (Tenant $tenant): string => (string) (
                $tenant->whatsappSession?->last_synced_at?->toIso8601String() ?? '1970-01-01'
            ))
            ->values();

        foreach ($tenants as $tenant) {
            $queue[] = ['kind' => 'tenant', 'id' => (string) $tenant->id];
        }

        return $queue;
    }

    /**
     * @param  array<string, array<string, mixed>>  $byId
     * @param  array<string, array<string, mixed>>  $byName
     * @return array<string, mixed>|null
     */
    private function matchRemote(
        ?string $sessionId,
        ?string $sessionName,
        array $byId,
        array $byName,
    ): ?array {
        $id = trim((string) $sessionId);
        if ($id !== '' && isset($byId[$id])) {
            return $byId[$id];
        }

        $name = trim((string) $sessionName);
        if ($name !== '' && isset($byName[$name])) {
            return $byName[$name];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $remote
     */
    private function applyRemote(TenantWhatsAppSession|PlatformWhatsAppSession $session, array $remote): void
    {
        $status = (string) ($remote['status'] ?? $session->status);
        $sessionId = trim((string) ($remote['id'] ?? $session->openwa_session_id));
        $newStatus = $status !== '' ? $status : (string) $session->status;

        $session->forceFill([
            'openwa_session_id' => $sessionId !== '' ? $sessionId : $session->openwa_session_id,
            'openwa_session_name' => (string) ($remote['name'] ?? $session->openwa_session_name),
            'status' => $newStatus,
            'status_changed_at' => OpenWaSessionStatusClock::nextChangedAt($session, $newStatus),
            'phone' => isset($remote['phone']) ? (string) $remote['phone'] : $session->phone,
            'push_name' => isset($remote['pushName']) ? (string) $remote['pushName'] : $session->push_name,
            'connected_at' => filled($remote['connectedAt'] ?? null)
                ? Carbon::parse((string) $remote['connectedAt'])
                : $session->connected_at,
            'last_synced_at' => now(),
        ])->save();
    }
}
