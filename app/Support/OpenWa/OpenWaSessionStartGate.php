<?php

declare(strict_types=1);

namespace App\Support\OpenWa;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Un solo POST /start (motor Chromium) a la vez en todo el VPS.
 * Con ~15 tenants (openwa-legacy-cpu / Baileys), arranques en paralelo saturan la API → 504/429.
 */
final class OpenWaSessionStartGate
{
    public const LOCK_NAME = 'openwa:session-start';

    public const DEFAULT_TTL_SECONDS = 180;

    public const DEFAULT_USER_WAIT_SECONDS = 120;

    public function busy(): bool
    {
        $lock = $this->lock();

        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null null = cupo ocupado (no se lanzó el motor)
     */
    public function run(callable $callback, bool $waitForSlot): mixed
    {
        $lock = $this->lock();
        $acquired = $waitForSlot
            ? $lock->block(self::DEFAULT_USER_WAIT_SECONDS)
            : $lock->get();

        if (! $acquired) {
            Log::info('OpenWA session start skipped: another engine is starting', [
                'wait_for_slot' => $waitForSlot,
            ]);

            return null;
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function lock(): Lock
    {
        $ttl = max(60, (int) config('openwa.start_gate_ttl_seconds', self::DEFAULT_TTL_SECONDS));

        return Cache::lock(self::LOCK_NAME, $ttl);
    }
}