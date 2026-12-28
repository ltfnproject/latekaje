<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceUsageSession extends Model
{
    public const END_REASON_ACTIVE = 'active';
    public const END_REASON_NORMAL = 'normal';
    public const END_REASON_SWITCH_USER = 'switch_user';
    public const END_REASON_SHUTDOWN = 'shutdown';
    public const END_REASON_SLEEP = 'sleep';
    public const END_REASON_UNCLEAN_RECOVERY = 'unclean_recovery';
    public const END_REASON_UNLOCK_EXPIRED = 'unlock_expired';
    public const END_REASON_FORCE_LOGOUT = 'force_logout';

    public const END_REASONS = [
        self::END_REASON_ACTIVE,
        self::END_REASON_NORMAL,
        self::END_REASON_SWITCH_USER,
        self::END_REASON_SHUTDOWN,
        self::END_REASON_SLEEP,
        self::END_REASON_UNCLEAN_RECOVERY,
        self::END_REASON_UNLOCK_EXPIRED,
        self::END_REASON_FORCE_LOGOUT,
    ];

    public const SYNC_SOURCE_ONLINE = 'online';
    public const SYNC_SOURCE_OFFLINE = 'offline_sync';

    public const SYNC_SOURCES = [
        self::SYNC_SOURCE_ONLINE,
        self::SYNC_SOURCE_OFFLINE,
    ];

    protected $fillable = [
        'session_uuid',
        'device_client_id',
        'asset_item_id',
        'member_id',
        'borrower_code',
        'borrower_name',
        'borrower_group',
        'purpose',
        'tracking_level',
        'started_at',
        'ended_at',
        'duration_minutes',
        'active_minutes',
        'idle_minutes',
        'end_reason',
        'sync_source',
        'app_summary',
        'timeline',
        'domains',
        'usb_events',
        'telemetry_snapshot',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'tracking_level' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_minutes' => 'integer',
            'active_minutes' => 'integer',
            'idle_minutes' => 'integer',
            'app_summary' => 'array',
            'timeline' => 'array',
            'domains' => 'array',
            'usb_events' => 'array',
            'telemetry_snapshot' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    public function deviceClient(): BelongsTo
    {
        return $this->belongsTo(DeviceClient::class);
    }

    public function assetItem(): BelongsTo
    {
        return $this->belongsTo(AssetItem::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
