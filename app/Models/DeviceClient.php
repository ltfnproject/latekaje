<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeviceClient extends Model
{
    public const LEVEL_SESSION_ONLY = 0;
    public const LEVEL_APP_SUMMARY = 1;
    public const LEVEL_TIMELINE = 2;
    public const LEVEL_TIMELINE_DOMAIN = 3;

    public const UNLOCK_MODE_ASSIGNED = 'assigned';
    public const UNLOCK_MODE_EVENT = 'event';

    public const AUTH_MODE_NIS_ONLY = 'nis_only';
    public const AUTH_MODE_PASSWORD = 'password';

    protected $fillable = [
        'asset_item_id',
        'client_uid',
        'device_token_hash',
        'device_salt',
        'tracking_level_override',
        'require_ddmm_override',
        'auth_mode_override',
        'agent_version',
        'hostname',
        'os_version',
        'last_ip',
        'last_mac',
        'hardware_baseline',
        'hardware_current',
        'hardware_alert',
        'last_seen_at',
        'is_active',
        'unlock_mode',
        'unlock_borrower_name',
        'unlock_borrower_group',
        'unlock_note',
        'unlock_until',
        'screen_lock_until',
        'screen_lock_message',
        'screen_lock_by',
        'force_logout_at',
    ];

    protected $hidden = [
        'device_token_hash',
        'device_salt',
    ];

    protected function casts(): array
    {
        return [
            'tracking_level_override' => 'integer',
            'require_ddmm_override' => 'boolean',
            'hardware_baseline' => 'array',
            'hardware_current' => 'array',
            'last_seen_at' => 'datetime',
            'is_active' => 'boolean',
            'unlock_until' => 'datetime',
            'screen_lock_until' => 'datetime',
            'force_logout_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function levelOptions(): array
    {
        return [
            self::LEVEL_SESSION_ONLY => 'Level 0 — Sesi & Telemetry Hardware Saja',
            self::LEVEL_APP_SUMMARY => 'Level 1 — Sesi + Ringkasan Aplikasi',
            self::LEVEL_TIMELINE => 'Level 2 — Sesi + Timeline Jendela, Idle & USB (Default)',
            self::LEVEL_TIMELINE_DOMAIN => 'Level 3 — Level 2 + Daftar Domain Website Aktif',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function authModeOptions(): array
    {
        return [
            self::AUTH_MODE_NIS_ONLY => 'Mode Cepat — NIS / NIP / Username Saja',
            self::AUTH_MODE_PASSWORD => 'Mode Aman — NIS / NIP / Username + Password Akun LATEKAJE (Default DDMMYYYY)',
        ];
    }

    public function assetItem(): BelongsTo
    {
        return $this->belongsTo(AssetItem::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(DeviceUsageSession::class)->latest('started_at');
    }

    public function effectiveTrackingLevel(): int
    {
        $raw = $this->tracking_level_override !== null
            ? (int) $this->tracking_level_override
            : (int) Setting::get('agent_default_level', self::LEVEL_TIMELINE);

        return max(self::LEVEL_SESSION_ONLY, min(self::LEVEL_TIMELINE_DOMAIN, $raw));
    }

    public function effectiveRequireDdmm(): bool
    {
        if ($this->require_ddmm_override !== null) {
            return (bool) $this->require_ddmm_override;
        }

        return Setting::boolean('agent_require_ddmm', false);
    }

    public function effectiveAuthMode(): string
    {
        if (in_array($this->auth_mode_override, [self::AUTH_MODE_NIS_ONLY, self::AUTH_MODE_PASSWORD], true)) {
            return (string) $this->auth_mode_override;
        }

        $globalMode = trim((string) Setting::get('agent_auth_mode', ''));
        if (in_array($globalMode, [self::AUTH_MODE_NIS_ONLY, self::AUTH_MODE_PASSWORD], true)) {
            return $globalMode;
        }

        return $this->effectiveRequireDdmm() ? self::AUTH_MODE_PASSWORD : self::AUTH_MODE_NIS_ONLY;
    }

    public function policyHash(): string
    {
        $payload = json_encode([
            $this->effectiveTrackingLevel(),
            $this->effectiveAuthMode(),
            $this->effectiveRequireDdmm(),
            Setting::boolean('agent_popup_required', true),
            max(30, (int) Setting::get('agent_sync_interval_sec', 180)),
            $this->activeUnlockPayload(),
            $this->activeScreenLockPayload(),
            $this->force_logout_at?->toIso8601String(),
            (bool) $this->is_active,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return substr(hash('sha256', (string) $payload), 0, 32);
    }

    public function verifyToken(string $plainToken): bool
    {
        if ($plainToken === '' || blank($this->device_token_hash)) {
            return false;
        }

        return hash_equals((string) $this->device_token_hash, hash('sha256', $plainToken));
    }

    public function isUnlockActive(): bool
    {
        return filled($this->unlock_mode)
            && $this->unlock_until !== null
            && $this->unlock_until->isFuture();
    }

    /**
     * @return array{active: bool, mode: string, borrower_name: string, borrower_group: ?string, note: ?string, until: string}|null
     */
    public function activeUnlockPayload(): ?array
    {
        if (! $this->isUnlockActive()) {
            return null;
        }

        return [
            'active' => true,
            'mode' => (string) $this->unlock_mode,
            'borrower_name' => (string) $this->unlock_borrower_name,
            'borrower_group' => $this->unlock_borrower_group,
            'note' => $this->unlock_note,
            'until' => $this->unlock_until->toIso8601String(),
        ];
    }

    public function clearUnlock(): void
    {
        $this->unlock_mode = null;
        $this->unlock_borrower_name = null;
        $this->unlock_borrower_group = null;
        $this->unlock_note = null;
        $this->unlock_until = null;
        $this->save();
    }

    public function isScreenLocked(): bool
    {
        return $this->screen_lock_until !== null && $this->screen_lock_until->isFuture();
    }

    /**
     * @return array{active: bool, message: ?string, locked_by: ?string, until: string}|null
     */
    public function activeScreenLockPayload(): ?array
    {
        if (! $this->isScreenLocked()) {
            return null;
        }

        return [
            'active' => true,
            'message' => $this->screen_lock_message,
            'locked_by' => $this->screen_lock_by,
            'until' => $this->screen_lock_until->toIso8601String(),
        ];
    }

    public function clearScreenLock(): void
    {
        $this->screen_lock_until = null;
        $this->screen_lock_message = null;
        $this->screen_lock_by = null;
        $this->save();
    }
}
