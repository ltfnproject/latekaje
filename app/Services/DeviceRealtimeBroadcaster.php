<?php

namespace App\Services;

use App\Events\DeviceCommandEvent;
use App\Events\DeviceMonitorUpdatedEvent;
use App\Models\DeviceClient;
use Illuminate\Support\Facades\Log;

class DeviceRealtimeBroadcaster
{
    public static function isEnabled(): bool
    {
        return config('broadcasting.default') === 'reverb'
            && filled(config('broadcasting.connections.reverb.key'));
    }

    /**
     * @param  array<string, mixed>|null  $unlock
     */
    public static function sendDeviceCommand(DeviceClient $client, string $action, ?array $unlock = null): bool
    {
        return self::safeBroadcast(new DeviceCommandEvent(
            scope: 'device',
            targetId: (string) $client->client_uid,
            action: $action,
            screenLock: $client->activeScreenLockPayload(),
            forceLogoutAt: $client->force_logout_at?->toIso8601String(),
            unlock: $unlock,
            policyHash: $client->policyHash(),
        ));
    }

    /**
     * @param  array<string, mixed>|null  $screenLock
     * @param  array<string, mixed>|null  $unlock
     */
    public static function sendRoomCommand(
        int $locationId,
        string $action,
        ?array $screenLock = null,
        ?string $forceLogoutAt = null,
        ?array $unlock = null,
    ): bool {
        return self::safeBroadcast(new DeviceCommandEvent(
            scope: 'room',
            targetId: (string) $locationId,
            action: $action,
            screenLock: $screenLock,
            forceLogoutAt: $forceLogoutAt,
            unlock: $unlock,
        ));
    }

    public static function notifyMonitorUpdated(string $reason, ?int $deviceClientId = null): bool
    {
        return self::safeBroadcast(new DeviceMonitorUpdatedEvent(
            reason: $reason,
            deviceClientId: $deviceClientId,
        ));
    }

    private static function safeBroadcast(object $event): bool
    {
        if (! self::isEnabled()) {
            return false;
        }

        try {
            broadcast($event);

            return true;
        } catch (\Throwable $e) {
            Log::warning('DeviceRealtimeBroadcaster failed: '.$e->getMessage(), [
                'event' => $event::class,
            ]);

            return false;
        }
    }
}
