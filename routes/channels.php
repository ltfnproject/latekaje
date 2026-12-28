<?php

use App\Models\User;
use App\Services\DeviceAgentReleaseService;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('device-monitor', function (?User $user): bool {
    return DeviceAgentReleaseService::canAccessMonitor($user);
});
