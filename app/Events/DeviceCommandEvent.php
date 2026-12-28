<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DeviceCommandEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>|null  $screenLock
     * @param  array<string, mixed>|null  $unlock
     */
    public function __construct(
        public string $scope,
        public string $targetId,
        public string $action,
        public ?array $screenLock = null,
        public ?string $forceLogoutAt = null,
        public ?array $unlock = null,
        public ?string $policyHash = null,
        public ?string $serverTime = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        if ($this->scope === 'room') {
            return [new PrivateChannel("device-room.{$this->targetId}")];
        }

        return [new PrivateChannel("device.{$this->targetId}")];
    }

    public function broadcastAs(): string
    {
        return 'device.command';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $payload = [
            'scope' => $this->scope,
            'action' => $this->action,
            'screen_lock' => $this->screenLock,
            'force_logout_at' => $this->forceLogoutAt,
            'server_time' => $this->serverTime ?? now()->toIso8601String(),
        ];

        if (in_array($this->action, ['unlock_updated', 'unlock_cleared', 'force_logout'], true)) {
            $payload['unlock'] = $this->unlock;
        }

        if ($this->scope === 'device') {
            $payload['policy_hash'] = $this->policyHash;
        }

        return $payload;
    }
}
