<?php

declare(strict_types=1);

use App\Support\OpenWa\OpenWaReconnectBackoff;
use Illuminate\Support\Facades\Cache;

it('marca y respeta backoff por sesión', function (): void {
    config(['openwa.reconnect_backoff_minutes' => 20]);
    Cache::flush();

    expect(OpenWaReconnectBackoff::isCoolingDown('sess-a'))->toBeFalse();

    OpenWaReconnectBackoff::mark('sess-a');

    expect(OpenWaReconnectBackoff::isCoolingDown('sess-a'))->toBeTrue()
        ->and(OpenWaReconnectBackoff::isCoolingDown('sess-b'))->toBeFalse();
});