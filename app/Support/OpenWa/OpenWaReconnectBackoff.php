<?php

declare(strict_types=1);

namespace App\Support\OpenWa;

use Illuminate\Support\Facades\Cache;

/**
 * Evita reintentar start sobre la misma sesión cada pocos minutos (motor Baileys).
 */
final class OpenWaReconnectBackoff
{
    private const KEY_PREFIX = 'openwa:reconnect-backoff:';

    public static function minutes(): int
    {
        return max(5, (int) config('openwa.reconnect_backoff_minutes', 20));
    }

    public static function mark(string $openWaSessionId): void
    {
        $id = trim($openWaSessionId);
        if ($id === '') {
            return;
        }

        Cache::put(
            self::KEY_PREFIX.$id,
            time(),
            now()->addMinutes(self::minutes()),
        );
    }

    public static function isCoolingDown(string $openWaSessionId): bool
    {
        $id = trim($openWaSessionId);
        if ($id === '') {
            return false;
        }

        return Cache::has(self::KEY_PREFIX.$id);
    }
}