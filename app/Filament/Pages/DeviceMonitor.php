<?php

namespace App\Filament\Pages;

use App\Models\ActivityLog;
use App\Models\AssetItem;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Location;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\DeviceAgentReleaseService;
use App\Services\DeviceAgentService;
use App\Services\DeviceRealtimeBroadcaster;
use BackedEnum;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\WithPagination;

class DeviceMonitor extends Page
{
    use WithPagination;

    public const TAB_DEVICES = 'devices';

    public const TAB_SESSIONS = 'sessions';

    public const TAB_SETTINGS = 'settings';

    public const ONLINE_THRESHOLD_SECONDS = 60;

    /** @var list<int> */
    public const MONITOR_POLL_OPTIONS = [0, 5, 10, 15, 30, 60];

    public const DEFAULT_LOCK_MESSAGE = 'Perhatikan penjelasan di depan — sesi Anda tetap aktif.';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static ?string $slug = 'device-monitor';

    protected static ?int $navigationSort = 14;

    protected string $view = 'filament.pages.device-monitor';

    public string $activeTab = self::TAB_DEVICES;

    // Tab 1: Filters
    public string $deviceLocationId = '';

    public string $deviceSearch = '';

    public bool $deviceAlertOnly = false;

    // Tab 1: Register Modal
    public bool $showRegisterModal = false;

    public string $registerUnitSearch = '';

    public string $registerAssetItemId = '';

    public string $registerLevelOverride = '';

    public string $registerDdmmOverride = '';

    public string $registerAuthModeOverride = '';

    // Tab 1: Edit Override Modal (KKK & Superadmin only)
    public bool $showEditModal = false;

    public ?int $editClientId = null;

    public string $editClientLabel = '';

    public string $editLevelOverride = '';

    public string $editDdmmOverride = '';

    public string $editAuthModeOverride = '';

    public bool $editIsActive = true;

    // Tab 1: Mode Khusus / Unlock Per-PC Modal (Superadmin, KKK, Toolman)
    public bool $showUnlockModal = false;

    public ?int $unlockClientId = null;

    public string $unlockClientLabel = '';

    public bool $unlockCurrentlyActive = false;

    public string $unlockMode = DeviceClient::UNLOCK_MODE_ASSIGNED;

    public string $unlockBorrowerName = '';

    public string $unlockBorrowerGroup = '';

    public string $unlockNote = '';

    public string $unlockUntil = '';

    // Tab 1: Mode Khusus Massal 1 Ruangan Modal (Superadmin, KKK, Toolman)
    public bool $showRoomUnlockModal = false;

    public string $roomUnlockLocationId = '';

    public string $roomUnlockMode = DeviceClient::UNLOCK_MODE_EVENT;

    public string $roomUnlockBorrowerName = '';

    public string $roomUnlockBorrowerGroup = 'AGENDA UMUM';

    public string $roomUnlockNote = '';

    public string $roomUnlockUntil = '';

    // Tab 1: Kunci Layar Sementara Per-PC Modal (Superadmin, KKK, Toolman)
    public bool $showLockModal = false;

    public ?int $lockClientId = null;

    public string $lockClientLabel = '';

    public string $lockMessage = self::DEFAULT_LOCK_MESSAGE;

    public int $lockDurationMinutes = 30;

    // Tab 1: Kunci Layar Sementara Per-Ruangan Modal (Superadmin, KKK, Toolman)
    public bool $showRoomLockModal = false;

    public string $roomLockLocationId = '';

    public string $roomLockMessage = self::DEFAULT_LOCK_MESSAGE;

    public int $roomLockDurationMinutes = 30;

    // Tab 1: Logout Paksa Per-Ruangan Modal (Superadmin, KKK, Toolman)
    public bool $showRoomLogoutModal = false;

    public string $roomLogoutLocationId = '';

    // Tab 1: One-time ready package banner
    /** @var array<string, mixed>|null */
    public ?array $readyPackage = null;

    // Tab 2: Session Filters & Detail Modal
    public string $sessionDateFrom = '';

    public string $sessionDateTo = '';

    public string $sessionLocationId = '';

    public string $sessionDeviceClientId = '';

    public string $sessionBorrowerGroup = '';

    public string $sessionSearch = '';

    public ?int $detailSessionId = null;

    /** @var array<int, int|string> */
    public array $selectedSessionIds = [];

    public bool $selectAllSessionsOnPage = false;

    // Tab 3: Global Settings (KKK & Superadmin only)
    public int $settingDefaultLevel = DeviceClient::LEVEL_TIMELINE;

    public string $settingAuthMode = DeviceClient::AUTH_MODE_NIS_ONLY;

    public bool $settingRequireDdmm = false;

    public bool $settingPopupRequired = true;

    public int $settingSyncIntervalSec = 180;

    public int $settingRetentionDays = 180;

    public string $settingTechnicianPin = '';

    public bool $settingTamperWaEnabled = true;

    public string $settingTamperWaTarget = '';

    public int $settingMonitorPollSec = 15;

    public int $settingOfflineThresholdSec = self::ONLINE_THRESHOLD_SECONDS;

    public int $settingTamperWaCooldownMin = 10;

    public int $settingTamperBadgeHours = 24;

    public static function monitorPollSeconds(): int
    {
        $raw = (int) Setting::get('agent_monitor_poll_sec', 15);

        return in_array($raw, self::MONITOR_POLL_OPTIONS, true) ? $raw : 15;
    }

    public static function offlineThresholdSeconds(): int
    {
        return max(30, min(600, (int) Setting::get('agent_offline_threshold_sec', self::ONLINE_THRESHOLD_SECONDS)));
    }

    public static function tamperWaCooldownMinutes(): int
    {
        return max(1, min(120, (int) Setting::get('agent_tamper_wa_cooldown_min', 10)));
    }

    public static function tamperBadgeHours(): int
    {
        return max(1, min(168, (int) Setting::get('agent_tamper_badge_hours', 24)));
    }

    /**
     * @return array<int, string>
     */
    public static function monitorPollOptions(): array
    {
        return [
            0 => 'Mati (Manual / Reverb Saja)',
            5 => '5 detik',
            10 => '10 detik',
            15 => '15 detik (Default)',
            30 => '30 detik',
            60 => '60 detik',
        ];
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_master');
    }

    public static function getNavigationLabel(): string
    {
        return 'Monitor PC & Laptop';
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Monitor PC & Laptop';
    }

    public static function canAccess(): bool
    {
        return DeviceAgentReleaseService::canAccessMonitor(auth()->user());
    }

    public function mount(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $requestedTab = (string) request()->query('tab', self::TAB_DEVICES);
        $this->activeTab = in_array($requestedTab, [self::TAB_DEVICES, self::TAB_SESSIONS, self::TAB_SETTINGS], true)
            ? $requestedTab
            : self::TAB_DEVICES;

        $initialSearch = trim((string) request()->query('search', ''));
        if ($initialSearch !== '') {
            $this->deviceSearch = $initialSearch;
        }

        $this->sessionDateFrom = now()->subDays(7)->format('Y-m-d');
        $this->sessionDateTo = now()->format('Y-m-d');

        if (DeviceAgentReleaseService::canManageSensitive(auth()->user())) {
            $this->loadGlobalSettings();
        }
    }

    public function setTab(string $tab): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        if (in_array($tab, [self::TAB_DEVICES, self::TAB_SESSIONS, self::TAB_SETTINGS], true)) {
            $this->activeTab = $tab;
            $this->resetSessionSelection();
        }
    }

    public function updatedSessionDateFrom(): void
    {
        $this->resetSessionSelection();
        $this->resetPage('sessionsPage');
    }

    public function updatedSessionDateTo(): void
    {
        $this->resetSessionSelection();
        $this->resetPage('sessionsPage');
    }

    public function updatedSessionLocationId(): void
    {
        $this->resetSessionSelection();
        $this->resetPage('sessionsPage');
    }

    public function updatedSessionDeviceClientId(): void
    {
        $this->resetSessionSelection();
        $this->resetPage('sessionsPage');
    }

    public function updatedSessionBorrowerGroup(): void
    {
        $this->resetSessionSelection();
        $this->resetPage('sessionsPage');
    }

    public function updatedSessionSearch(): void
    {
        $this->resetSessionSelection();
        $this->resetPage('sessionsPage');
    }

    public function updatingSessionsPage(): void
    {
        $this->resetSessionSelection();
    }

    public function updatedSelectAllSessionsOnPage(bool $value): void
    {
        if (! DeviceAgentReleaseService::canDeleteSessions(auth()->user())) {
            $this->resetSessionSelection();

            return;
        }

        if ($value) {
            $page = max(1, (int) $this->getPage('sessionsPage'));
            $this->selectedSessionIds = $this->buildSessionsQuery()
                ->setEagerLoads([])
                ->paginate(15, ['id'], 'sessionsPage', $page)
                ->getCollection()
                ->pluck('id')
                ->map(fn ($id): string => (string) $id)
                ->all();
        } else {
            $this->selectedSessionIds = [];
        }
    }

    public function updatedSelectedSessionIds(): void
    {
        if ($this->selectedSessionIds === []) {
            $this->selectAllSessionsOnPage = false;
        }
    }

    private function resetSessionSelection(): void
    {
        $this->selectedSessionIds = [];
        $this->selectAllSessionsOnPage = false;
    }

    public function openRegisterModal(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->registerUnitSearch = '';
        $this->registerAssetItemId = '';
        $this->registerLevelOverride = '';
        $this->registerDdmmOverride = '';
        $this->registerAuthModeOverride = '';
        $this->showRegisterModal = true;
    }

    public function closeRegisterModal(): void
    {
        $this->showRegisterModal = false;
    }

    public function registerDevice(): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($user), 403);

        $this->validate([
            'registerAssetItemId' => ['required', 'integer', 'exists:asset_items,id'],
            'registerLevelOverride' => ['nullable', 'in:,0,1,2,3'],
            'registerDdmmOverride' => ['nullable', 'in:,0,1'],
            'registerAuthModeOverride' => ['nullable', 'in:,nis_only,password'],
        ], [
            'registerAssetItemId.required' => 'Pilih unit PC atau Laptop terlebih dahulu.',
        ]);

        $item = AssetItem::query()->with('asset')->findOrFail((int) $this->registerAssetItemId);

        if (DeviceClient::query()->where('asset_item_id', $item->id)->exists()) {
            throw ValidationException::withMessages([
                'registerAssetItemId' => 'Unit ini sudah terdaftar di Monitor PC & Laptop.',
            ]);
        }

        // Override per-PC hanya untuk KKK & Super Admin; Toolman mengikuti policy global
        $canManage = DeviceAgentReleaseService::canManageSensitive($user);
        $levelOverride = ($canManage && $this->registerLevelOverride !== '')
            ? (int) $this->registerLevelOverride
            : null;
        $ddmmOverride = ($canManage && $this->registerDdmmOverride !== '')
            ? ($this->registerDdmmOverride === '1')
            : null;
        $authModeOverride = ($canManage && $this->registerAuthModeOverride !== '')
            ? $this->registerAuthModeOverride
            : null;

        $paired = DeviceAgentService::registerOrPair($item, $levelOverride, $ddmmOverride, $authModeOverride);
        /** @var DeviceClient $client */
        $client = $paired['client'];
        $plainToken = $paired['plain_token'];

        $downloadKey = DeviceAgentReleaseService::createOneTimeDownloadKey($client, $plainToken, (int) $user->id);

        $this->readyPackage = [
            'client_id' => $client->id,
            'asset_qr' => $item->nomor_seri_atau_qr,
            'asset_name' => $item->asset?->nama_alat ?? 'PC / Laptop',
            'plain_token' => $plainToken,
            'download_url' => route('files.agent.package', ['deviceClient' => $client->id, 'key' => $downloadKey]),
            'expires_at' => now()->addMinutes(DeviceAgentReleaseService::PACKAGE_TTL_MINUTES)->format('H:i'),
        ];

        $this->showRegisterModal = false;
        $this->registerAssetItemId = '';
        $this->registerUnitSearch = '';

        Notification::make()
            ->title('Perangkat Berhasil Didaftarkan')
            ->body("Unit {$item->nomor_seri_atau_qr} siap dipasang. Unduh Paket ZIP (berlaku 10 menit, 1× unduh).")
            ->success()
            ->send();
    }

    public function dismissReadyPackage(): void
    {
        $this->readyPackage = null;
    }

    public function rotateAndPreparePackage(int $deviceClientId): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canManageSensitive($user), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $plainToken = DeviceAgentService::rotateToken($client);
        $downloadKey = DeviceAgentReleaseService::createOneTimeDownloadKey($client, $plainToken, (int) $user->id);

        $this->readyPackage = [
            'client_id' => $client->id,
            'asset_qr' => $client->assetItem?->nomor_seri_atau_qr ?? "UNIT-{$client->asset_item_id}",
            'asset_name' => $client->assetItem?->asset?->nama_alat ?? 'PC / Laptop',
            'plain_token' => $plainToken,
            'download_url' => route('files.agent.package', ['deviceClient' => $client->id, 'key' => $downloadKey]),
            'expires_at' => now()->addMinutes(DeviceAgentReleaseService::PACKAGE_TTL_MINUTES)->format('H:i'),
        ];

        Notification::make()
            ->title('Token Dirotasi & Paket ZIP Siap')
            ->body('Token lama telah dicabut. Unduh Paket ZIP baru (berlaku 10 menit, 1× unduh).')
            ->success()
            ->send();
    }

    public function openEditOverrideModal(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canManageSensitive(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);

        $this->editClientId = $client->id;
        $this->editClientLabel = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";
        $this->editLevelOverride = $client->tracking_level_override === null ? '' : (string) $client->tracking_level_override;
        $this->editDdmmOverride = $client->require_ddmm_override === null ? '' : ($client->require_ddmm_override ? '1' : '0');
        $this->editAuthModeOverride = (string) ($client->auth_mode_override ?? '');
        $this->editIsActive = (bool) $client->is_active;
        $this->showEditModal = true;
    }

    public function closeEditOverrideModal(): void
    {
        $this->showEditModal = false;
        $this->editClientId = null;
    }

    public function saveDeviceOverride(): void
    {
        abort_unless(DeviceAgentReleaseService::canManageSensitive(auth()->user()), 403);

        $this->validate([
            'editLevelOverride' => ['nullable', 'in:,0,1,2,3'],
            'editDdmmOverride' => ['nullable', 'in:,0,1'],
            'editAuthModeOverride' => ['nullable', 'in:,nis_only,password'],
            'editIsActive' => ['boolean'],
        ]);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail((int) $this->editClientId);

        $levelOverride = $this->editLevelOverride === '' ? null : (int) $this->editLevelOverride;
        $ddmmOverride = $this->editDdmmOverride === '' ? null : ($this->editDdmmOverride === '1');
        $authModeOverride = $this->editAuthModeOverride === '' ? null : $this->editAuthModeOverride;

        $client->update([
            'tracking_level_override' => $levelOverride,
            'require_ddmm_override' => $ddmmOverride,
            'auth_mode_override' => $authModeOverride,
            'is_active' => $this->editIsActive,
        ]);

        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

        ActivityLogger::log(
            'device_client.override_updated',
            "Memperbarui policy perangkat Lab Agent untuk {$label}",
            $client,
            [
                'tracking_level_override' => $levelOverride,
                'require_ddmm_override' => $ddmmOverride,
                'auth_mode_override' => $authModeOverride,
                'is_active' => $this->editIsActive,
            ],
        );

        $this->showEditModal = false;
        $this->editClientId = null;

        Notification::make()
            ->title('Override Perangkat Disimpan')
            ->success()
            ->send();
    }

    public function toggleDeviceActive(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canManageSensitive(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $newState = ! (bool) $client->is_active;
        $client->update(['is_active' => $newState]);

        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";
        $stateText = $newState ? 'Mengaktifkan' : 'Menonaktifkan';

        ActivityLogger::log(
            'device_client.status_toggled',
            "{$stateText} perangkat Lab Agent {$label}",
            $client,
            ['is_active' => $newState],
        );

        Notification::make()
            ->title($newState ? 'Perangkat Diaktifkan' : 'Perangkat Dinonaktifkan')
            ->success()
            ->send();
    }

    public function resetHardwareBaseline(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $current = is_array($client->hardware_current) ? $client->hardware_current : [];

        $newBaseline = array_filter([
            'ram_gb' => $current['ram_gb'] ?? null,
            'disk_total_gb' => $current['disk_total_gb'] ?? null,
            'cpu' => $current['cpu'] ?? null,
        ], fn ($v) => $v !== null);

        $client->update([
            'hardware_baseline' => $newBaseline !== [] ? $newBaseline : $client->hardware_current,
            'hardware_alert' => null,
        ]);

        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

        ActivityLogger::log(
            'device_client.baseline_reset',
            "Mereset baseline hardware & membersihkan alert untuk {$label}",
            $client,
            ['asset_item_id' => $client->asset_item_id],
        );

        Notification::make()
            ->title('Baseline Hardware Direset')
            ->body("Snapshot hardware terbaru untuk {$label} kini menjadi baseline acuan.")
            ->success()
            ->send();
    }

    public function dismissTamperAlert(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

        ActivityLogger::log(
            'device_agent.tamper_alert_dismissed',
            "Menandai alert anti-tamper selesai / dibersihkan untuk {$label}",
            $client,
            ['device_client_id' => $client->id],
        );

        Notification::make()
            ->title('Alert Anti-Tamper Dibersihkan')
            ->body("Alert anti-tamper untuk {$label} telah ditandai selesai.")
            ->success()
            ->send();
    }

    public function deleteDevicePairing(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canManageSensitive(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";
        $meta = [
            'asset_item_id' => $client->asset_item_id,
            'client_uid' => $client->client_uid,
        ];

        $client->delete();

        if (($this->readyPackage['client_id'] ?? null) === $deviceClientId) {
            $this->readyPackage = null;
        }

        ActivityLogger::log(
            'device_client.deleted',
            "Menghapus pairing Lab Agent untuk {$label}",
            null,
            $meta,
        );

        Notification::make()
            ->title('Pairing Perangkat Dihapus')
            ->success()
            ->send();
    }

    public function openUnlockModal(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $isActive = $client->isUnlockActive();

        $this->unlockClientId = $client->id;
        $this->unlockClientLabel = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";
        $this->unlockCurrentlyActive = $isActive;
        $this->unlockMode = $isActive && in_array($client->unlock_mode, [DeviceClient::UNLOCK_MODE_ASSIGNED, DeviceClient::UNLOCK_MODE_EVENT], true)
            ? (string) $client->unlock_mode
            : DeviceClient::UNLOCK_MODE_ASSIGNED;
        $this->unlockBorrowerName = $isActive ? (string) $client->unlock_borrower_name : '';
        $this->unlockBorrowerGroup = $isActive ? (string) ($client->unlock_borrower_group ?? '') : '';
        $this->unlockNote = $isActive ? (string) ($client->unlock_note ?? '') : '';
        $this->unlockUntil = $isActive && $client->unlock_until
            ? $client->unlock_until->format('Y-m-d\TH:i')
            : now()->addHours(4)->format('Y-m-d\TH:i');

        $this->resetValidation();
        $this->showUnlockModal = true;
    }

    public function closeUnlockModal(): void
    {
        $this->showUnlockModal = false;
        $this->unlockClientId = null;
        $this->unlockCurrentlyActive = false;
    }

    public function applyUnlockPreset(int $hours): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);
        $safeHours = max(1, min(720, $hours));
        $this->unlockUntil = now()->addHours($safeHours)->format('Y-m-d\TH:i');
    }

    public function saveDeviceUnlock(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->validate([
            'unlockMode' => ['required', 'in:assigned,event'],
            'unlockBorrowerName' => ['required', 'string', 'max:150'],
            'unlockBorrowerGroup' => ['nullable', 'string', 'max:80'],
            'unlockNote' => ['nullable', 'string', 'max:255'],
            'unlockUntil' => ['required', 'date', 'after:now'],
        ], [
            'unlockBorrowerName.required' => 'Nama pengguna atau nama agenda wajib diisi.',
            'unlockUntil.required' => 'Batas waktu Berlaku Sampai wajib diisi.',
            'unlockUntil.after' => 'Batas waktu Berlaku Sampai harus berada di masa depan.',
        ]);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail((int) $this->unlockClientId);
        $until = Carbon::parse($this->unlockUntil);

        $client->update([
            'unlock_mode' => $this->unlockMode,
            'unlock_borrower_name' => trim($this->unlockBorrowerName),
            'unlock_borrower_group' => filled($this->unlockBorrowerGroup) ? trim($this->unlockBorrowerGroup) : null,
            'unlock_note' => filled($this->unlockNote) ? trim($this->unlockNote) : null,
            'unlock_until' => $until,
        ]);

        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";
        $modeLabel = $this->unlockMode === DeviceClient::UNLOCK_MODE_EVENT ? 'Agenda Umum / TKA' : 'Dipinjam / Pengguna Tetap';

        ActivityLogger::log(
            'device_client.unlock_enabled',
            "Mengaktifkan Mode Khusus ({$modeLabel}) untuk {$label} — {$client->unlock_borrower_name} s/d {$until->format('d M Y H:i')}",
            $client,
            [
                'unlock_mode' => $client->unlock_mode,
                'unlock_borrower_name' => $client->unlock_borrower_name,
                'unlock_borrower_group' => $client->unlock_borrower_group,
                'unlock_note' => $client->unlock_note,
                'unlock_until' => $until->toIso8601String(),
            ],
        );

        $client->refresh();
        DeviceRealtimeBroadcaster::sendDeviceCommand($client, 'unlock_updated', $client->activeUnlockPayload());
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('unlock_updated', $client->id);

        $this->closeUnlockModal();

        Notification::make()
            ->title('Mode Khusus Diaktifkan')
            ->body("{$label} dibuka untuk {$client->unlock_borrower_name} hingga {$until->format('d M H:i')}.")
            ->success()
            ->send();
    }

    public function clearDeviceUnlock(?int $deviceClientId = null): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $targetId = $deviceClientId ?? $this->unlockClientId;
        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail((int) $targetId);
        $prevName = $client->unlock_borrower_name;
        $prevMode = $client->unlock_mode;

        $client->clearUnlock();

        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

        ActivityLogger::log(
            'device_client.unlock_cleared',
            "Mencabut Mode Khusus pada {$label}",
            $client,
            [
                'previous_mode' => $prevMode,
                'previous_borrower_name' => $prevName,
            ],
        );

        $client->refresh();
        DeviceRealtimeBroadcaster::sendDeviceCommand($client, 'unlock_cleared', null);
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('unlock_cleared', $client->id);

        $this->closeUnlockModal();

        Notification::make()
            ->title('Mode Khusus Dicabut')
            ->body("{$label} kembali ke mode check-in normal.")
            ->success()
            ->send();
    }

    public function openRoomUnlockModal(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->roomUnlockLocationId = $this->deviceLocationId;
        $this->roomUnlockMode = DeviceClient::UNLOCK_MODE_EVENT;
        $this->roomUnlockBorrowerName = '';
        $this->roomUnlockBorrowerGroup = 'AGENDA UMUM';
        $this->roomUnlockNote = '';
        $this->roomUnlockUntil = now()->addHours(4)->format('Y-m-d\TH:i');

        $this->resetValidation();
        $this->showRoomUnlockModal = true;
    }

    public function closeRoomUnlockModal(): void
    {
        $this->showRoomUnlockModal = false;
    }

    public function applyRoomUnlockPreset(int $hours): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);
        $safeHours = max(1, min(720, $hours));
        $this->roomUnlockUntil = now()->addHours($safeHours)->format('Y-m-d\TH:i');
    }

    public function saveRoomUnlock(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->validate([
            'roomUnlockLocationId' => ['required', 'integer', 'exists:locations,id'],
            'roomUnlockMode' => ['required', 'in:assigned,event'],
            'roomUnlockBorrowerName' => ['required', 'string', 'max:150'],
            'roomUnlockBorrowerGroup' => ['nullable', 'string', 'max:80'],
            'roomUnlockNote' => ['nullable', 'string', 'max:255'],
            'roomUnlockUntil' => ['required', 'date', 'after:now'],
        ], [
            'roomUnlockLocationId.required' => 'Pilih ruangan terlebih dahulu.',
            'roomUnlockBorrowerName.required' => 'Nama agenda atau pengguna wajib diisi.',
            'roomUnlockUntil.required' => 'Batas waktu Berlaku Sampai wajib diisi.',
            'roomUnlockUntil.after' => 'Batas waktu Berlaku Sampai harus berada di masa depan.',
        ]);

        $locId = (int) $this->roomUnlockLocationId;
        $location = Location::query()->findOrFail($locId);
        $until = Carbon::parse($this->roomUnlockUntil);

        $borrowerName = trim($this->roomUnlockBorrowerName);
        $borrowerGroup = filled($this->roomUnlockBorrowerGroup) ? trim($this->roomUnlockBorrowerGroup) : null;
        $note = filled($this->roomUnlockNote) ? trim($this->roomUnlockNote) : null;

        $affected = DeviceClient::query()
            ->where('is_active', true)
            ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId))
            ->update([
                'unlock_mode' => $this->roomUnlockMode,
                'unlock_borrower_name' => $borrowerName,
                'unlock_borrower_group' => $borrowerGroup,
                'unlock_note' => $note,
                'unlock_until' => $until,
            ]);

        ActivityLogger::log(
            'device_client.room_unlock_enabled',
            "Mengaktifkan Mode Khusus massal di {$location->label} ({$affected} PC aktif) — {$borrowerName} s/d {$until->format('d M Y H:i')}",
            null,
            [
                'location_id' => $location->id,
                'location_label' => $location->label,
                'affected_count' => $affected,
                'unlock_mode' => $this->roomUnlockMode,
                'unlock_borrower_name' => $borrowerName,
                'unlock_borrower_group' => $borrowerGroup,
                'unlock_note' => $note,
                'unlock_until' => $until->toIso8601String(),
            ],
        );

        DeviceRealtimeBroadcaster::sendRoomCommand(
            locationId: $locId,
            action: 'unlock_updated',
            unlock: [
                'active' => true,
                'mode' => $this->roomUnlockMode,
                'borrower_name' => $borrowerName,
                'borrower_group' => $borrowerGroup,
                'note' => $note,
                'until' => $until->toIso8601String(),
            ],
        );
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('room_unlock_updated');

        $this->closeRoomUnlockModal();

        Notification::make()
            ->title('Mode Khusus Ruangan Diaktifkan')
            ->body("{$affected} PC aktif di {$location->label} dibuka untuk {$borrowerName} s/d {$until->format('d M H:i')}.")
            ->success()
            ->send();
    }

    public function clearRoomUnlock(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->validate([
            'roomUnlockLocationId' => ['required', 'integer', 'exists:locations,id'],
        ], [
            'roomUnlockLocationId.required' => 'Pilih ruangan terlebih dahulu.',
        ]);

        $locId = (int) $this->roomUnlockLocationId;
        $location = Location::query()->findOrFail($locId);

        $affected = DeviceClient::query()
            ->where('is_active', true)
            ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId))
            ->update([
                'unlock_mode' => null,
                'unlock_borrower_name' => null,
                'unlock_borrower_group' => null,
                'unlock_note' => null,
                'unlock_until' => null,
            ]);

        ActivityLogger::log(
            'device_client.room_unlock_cleared',
            "Mencabut Mode Khusus massal di {$location->label} ({$affected} PC aktif)",
            null,
            [
                'location_id' => $location->id,
                'location_label' => $location->label,
                'affected_count' => $affected,
            ],
        );

        DeviceRealtimeBroadcaster::sendRoomCommand(
            locationId: $locId,
            action: 'unlock_cleared',
            unlock: null,
        );
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('room_unlock_cleared');

        $this->closeRoomUnlockModal();

        Notification::make()
            ->title('Mode Khusus Ruangan Dicabut')
            ->body("{$affected} PC aktif di {$location->label} kembali ke mode check-in normal.")
            ->success()
            ->send();
    }

    public function openLockModal(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);

        $this->lockClientId = $client->id;
        $this->lockClientLabel = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";
        $this->lockMessage = filled($client->screen_lock_message)
            ? (string) $client->screen_lock_message
            : self::DEFAULT_LOCK_MESSAGE;
        $this->lockDurationMinutes = 30;
        $this->resetValidation();
        $this->showLockModal = true;
    }

    public function closeLockModal(): void
    {
        $this->showLockModal = false;
        $this->lockClientId = null;
    }

    public function setLockDuration(int $minutes): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);
        $this->lockDurationMinutes = max(1, min(1440, $minutes));
    }

    public function saveDeviceLock(): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($user), 403);

        $this->validate([
            'lockMessage' => ['nullable', 'string', 'max:200'],
            'lockDurationMinutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ]);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail((int) $this->lockClientId);
        $until = now()->addMinutes((int) $this->lockDurationMinutes);
        $message = filled($this->lockMessage) ? trim($this->lockMessage) : self::DEFAULT_LOCK_MESSAGE;
        $lockedBy = mb_substr(trim((string) ($user?->name ?? 'Pengelola')), 0, 100);

        $client->update([
            'screen_lock_until' => $until,
            'screen_lock_message' => $message,
            'screen_lock_by' => $lockedBy,
        ]);

        $client->refresh();
        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

        ActivityLogger::log(
            'device_client.screen_locked',
            "Mengunci layar sementara {$label} selama {$this->lockDurationMinutes} mnt (s/d {$until->format('H:i')})",
            $client,
            [
                'screen_lock_until' => $until->toIso8601String(),
                'screen_lock_message' => $message,
                'screen_lock_by' => $lockedBy,
                'duration_minutes' => (int) $this->lockDurationMinutes,
            ],
        );

        DeviceRealtimeBroadcaster::sendDeviceCommand($client, 'screen_lock');
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('screen_lock', $client->id);

        $this->closeLockModal();

        Notification::make()
            ->title('Layar Perangkat Dikunci')
            ->body("{$label} dikunci sementara hingga pukul {$until->format('H:i')}.")
            ->success()
            ->send();
    }

    public function unlockDeviceScreen(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $client->clearScreenLock();
        $client->refresh();

        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

        ActivityLogger::log(
            'device_client.screen_unlocked',
            "Membuka kunci layar sementara {$label}",
            $client,
        );

        DeviceRealtimeBroadcaster::sendDeviceCommand($client, 'screen_unlock');
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('screen_unlock', $client->id);

        Notification::make()
            ->title('Kunci Layar Dibuka')
            ->body("Layar {$label} kembali aktif normal.")
            ->success()
            ->send();
    }

    public function forceLogoutDevice(int $deviceClientId): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $client = DeviceClient::query()->with('assetItem.asset')->findOrFail($deviceClientId);
        $now = now();
        $isOffline = $client->last_seen_at === null
            || $client->last_seen_at->lt($now->copy()->subSeconds(self::offlineThresholdSeconds()));

        $client->update([
            'force_logout_at' => $now,
            'unlock_mode' => null,
            'unlock_borrower_name' => null,
            'unlock_borrower_group' => null,
            'unlock_note' => null,
            'unlock_until' => null,
        ]);

        $closedSessions = 0;
        if ($isOffline) {
            $closedSessions = DeviceAgentService::closeActiveSessionsAsForceLogout([$client->id], $now);
        }

        $client->refresh();
        $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

        ActivityLogger::log(
            'device_client.force_logout',
            "Mengirim Logout Paksa ke {$label}".($closedSessions > 0 ? " (menutup {$closedSessions} sesi offline)" : ''),
            $client,
            [
                'force_logout_at' => $now->toIso8601String(),
                'was_offline' => $isOffline,
                'closed_offline_sessions' => $closedSessions,
            ],
        );

        DeviceRealtimeBroadcaster::sendDeviceCommand($client, 'force_logout', null);
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('force_logout', $client->id);

        Notification::make()
            ->title('Logout Paksa Dikirim')
            ->body(
                $closedSessions > 0
                    ? "Perintah dikirim ke {$label} dan {$closedSessions} sesi offline telah ditutup."
                    : "Perintah Logout Paksa dikirim ke {$label}."
            )
            ->warning()
            ->send();
    }

    public function openRoomLockModal(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->roomLockLocationId = $this->deviceLocationId;
        $this->roomLockMessage = self::DEFAULT_LOCK_MESSAGE;
        $this->roomLockDurationMinutes = 30;
        $this->resetValidation();
        $this->showRoomLockModal = true;
    }

    public function closeRoomLockModal(): void
    {
        $this->showRoomLockModal = false;
    }

    public function setRoomLockDuration(int $minutes): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);
        $this->roomLockDurationMinutes = max(1, min(1440, $minutes));
    }

    public function saveRoomLock(): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($user), 403);

        $this->validate([
            'roomLockLocationId' => ['required', 'integer', 'exists:locations,id'],
            'roomLockMessage' => ['nullable', 'string', 'max:200'],
            'roomLockDurationMinutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ], [
            'roomLockLocationId.required' => 'Pilih ruangan terlebih dahulu.',
        ]);

        $locId = (int) $this->roomLockLocationId;
        $location = Location::query()->findOrFail($locId);
        $until = now()->addMinutes((int) $this->roomLockDurationMinutes);
        $message = filled($this->roomLockMessage) ? trim($this->roomLockMessage) : self::DEFAULT_LOCK_MESSAGE;
        $lockedBy = mb_substr(trim((string) ($user?->name ?? 'Pengelola')), 0, 100);

        $affected = DeviceClient::query()
            ->where('is_active', true)
            ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId))
            ->update([
                'screen_lock_until' => $until,
                'screen_lock_message' => $message,
                'screen_lock_by' => $lockedBy,
            ]);

        ActivityLogger::log(
            'device_client.room_screen_locked',
            "Mengunci layar massal di {$location->label} ({$affected} PC aktif) s/d {$until->format('H:i')}",
            null,
            [
                'location_id' => $location->id,
                'location_label' => $location->label,
                'affected_count' => $affected,
                'screen_lock_until' => $until->toIso8601String(),
                'screen_lock_message' => $message,
                'screen_lock_by' => $lockedBy,
                'duration_minutes' => (int) $this->roomLockDurationMinutes,
            ],
        );

        DeviceRealtimeBroadcaster::sendRoomCommand(
            locationId: $locId,
            action: 'screen_lock',
            screenLock: [
                'active' => true,
                'message' => $message,
                'locked_by' => $lockedBy,
                'until' => $until->toIso8601String(),
            ],
        );
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('room_screen_lock');

        $this->closeRoomLockModal();

        Notification::make()
            ->title('Kunci Layar Ruangan Diaktifkan')
            ->body("{$affected} PC aktif di {$location->label} dikunci hingga pukul {$until->format('H:i')}.")
            ->success()
            ->send();
    }

    public function clearRoomLock(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->validate([
            'roomLockLocationId' => ['required', 'integer', 'exists:locations,id'],
        ], [
            'roomLockLocationId.required' => 'Pilih ruangan terlebih dahulu.',
        ]);

        $locId = (int) $this->roomLockLocationId;
        $location = Location::query()->findOrFail($locId);

        $affected = DeviceClient::query()
            ->where('is_active', true)
            ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId))
            ->update([
                'screen_lock_until' => null,
                'screen_lock_message' => null,
                'screen_lock_by' => null,
            ]);

        ActivityLogger::log(
            'device_client.room_screen_unlocked',
            "Membuka kunci layar massal di {$location->label} ({$affected} PC aktif)",
            null,
            [
                'location_id' => $location->id,
                'location_label' => $location->label,
                'affected_count' => $affected,
            ],
        );

        DeviceRealtimeBroadcaster::sendRoomCommand(
            locationId: $locId,
            action: 'screen_unlock',
            screenLock: null,
        );
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('room_screen_unlock');

        $this->closeRoomLockModal();

        Notification::make()
            ->title('Kunci Layar Ruangan Dibuka')
            ->body("{$affected} PC aktif di {$location->label} telah dibuka kembali.")
            ->success()
            ->send();
    }

    public function openRoomLogoutModal(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->roomLogoutLocationId = $this->deviceLocationId;
        $this->resetValidation();
        $this->showRoomLogoutModal = true;
    }

    public function closeRoomLogoutModal(): void
    {
        $this->showRoomLogoutModal = false;
    }

    public function forceLogoutRoom(): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);

        $this->validate([
            'roomLogoutLocationId' => ['required', 'integer', 'exists:locations,id'],
        ], [
            'roomLogoutLocationId.required' => 'Pilih ruangan terlebih dahulu.',
        ]);

        $locId = (int) $this->roomLogoutLocationId;
        $location = Location::query()->findOrFail($locId);
        $now = now();
        $offlineCutoff = $now->copy()->subSeconds(self::offlineThresholdSeconds());

        $roomClients = DeviceClient::query()
            ->where('is_active', true)
            ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId))
            ->get(['id', 'last_seen_at']);

        $clientIds = $roomClients->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $offlineIds = $roomClients
            ->filter(fn (DeviceClient $dc): bool => $dc->last_seen_at === null || $dc->last_seen_at->lt($offlineCutoff))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $affected = $clientIds === []
            ? 0
            : DeviceClient::query()
                ->whereIn('id', $clientIds)
                ->update([
                    'force_logout_at' => $now,
                    'unlock_mode' => null,
                    'unlock_borrower_name' => null,
                    'unlock_borrower_group' => null,
                    'unlock_note' => null,
                    'unlock_until' => null,
                ]);

        $closedSessions = $offlineIds === []
            ? 0
            : DeviceAgentService::closeActiveSessionsAsForceLogout($offlineIds, $now);

        ActivityLogger::log(
            'device_client.room_force_logout',
            "Mengirim Logout Paksa massal di {$location->label} ({$affected} PC aktif)",
            null,
            [
                'location_id' => $location->id,
                'location_label' => $location->label,
                'affected_count' => $affected,
                'closed_offline_sessions' => $closedSessions,
                'force_logout_at' => $now->toIso8601String(),
            ],
        );

        DeviceRealtimeBroadcaster::sendRoomCommand(
            locationId: $locId,
            action: 'force_logout',
            screenLock: null,
            forceLogoutAt: $now->toIso8601String(),
            unlock: null,
        );
        DeviceRealtimeBroadcaster::notifyMonitorUpdated('room_force_logout');

        $this->closeRoomLogoutModal();

        Notification::make()
            ->title('Logout Paksa Ruangan Dikirim')
            ->body(
                $closedSessions > 0
                    ? "{$affected} PC aktif di {$location->label} menerima Logout Paksa ({$closedSessions} sesi offline ditutup)."
                    : "{$affected} PC aktif di {$location->label} menerima perintah Logout Paksa."
            )
            ->warning()
            ->send();
    }

    /**
     * @param  array<int, int>  $deviceClientIds
     */
    private function closeActiveSessionsAsForceLogout(array $deviceClientIds, Carbon $now): int
    {
        return DeviceAgentService::closeActiveSessionsAsForceLogout($deviceClientIds, $now);
    }

    public function openSessionDetail(int $sessionId): void
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor(auth()->user()), 403);
        $this->detailSessionId = $sessionId;
    }

    public function closeSessionDetail(): void
    {
        $this->detailSessionId = null;
    }

    public function unlockSessionDelete(int $minutes): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canManageSensitive($user), 403);
        abort_unless(in_array($minutes, [15, 60, 1440], true), 422);

        $until = DeviceAgentReleaseService::unlockSessionDelete($minutes, $user);

        Notification::make()
            ->title('Akses Hapus Riwayat Sesi Dibuka')
            ->body("Aktif sementara hingga {$until->format('d M Y H:i')}, lalu terkunci otomatis.")
            ->warning()
            ->send();
    }

    public function lockSessionDelete(): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canManageSensitive($user), 403);

        DeviceAgentReleaseService::lockSessionDelete($user);
        $this->resetSessionSelection();

        Notification::make()
            ->title('Akses Hapus Riwayat Sesi Dikunci')
            ->body('Tombol & checkbox hapus di Tab Riwayat Pemakaian telah disembunyikan kembali.')
            ->success()
            ->send();
    }

    public function deleteSession(int $sessionId): void
    {
        abort_unless(DeviceAgentReleaseService::canDeleteSessions(auth()->user()), 403);

        $session = DeviceUsageSession::query()->with('assetItem')->findOrFail($sessionId);
        $assetQr = (string) ($session->assetItem?->nomor_seri_atau_qr ?? '-');
        $borrowerName = (string) $session->borrower_name;
        $meta = [
            'session_id' => $session->id,
            'session_uuid' => $session->session_uuid,
            'asset_qr' => $assetQr,
            'borrower_name' => $borrowerName,
            'started_at' => $session->started_at?->toIso8601String(),
        ];

        $session->delete();

        $this->selectedSessionIds = array_values(array_filter(
            $this->selectedSessionIds,
            fn ($id): bool => (int) $id !== $sessionId,
        ));
        if ($this->selectedSessionIds === []) {
            $this->selectAllSessionsOnPage = false;
        }
        if ($this->detailSessionId === $sessionId) {
            $this->detailSessionId = null;
        }

        ActivityLogger::log(
            'device_sessions.deleted',
            "Menghapus riwayat sesi pemakaian {$borrowerName} ({$assetQr})",
            null,
            $meta,
        );

        Notification::make()
            ->title('Riwayat Sesi Dihapus')
            ->body("Sesi pemakaian {$borrowerName} ({$assetQr}) berhasil dihapus.")
            ->success()
            ->send();
    }

    public function deleteSelectedSessions(): void
    {
        abort_unless(DeviceAgentReleaseService::canDeleteSessions(auth()->user()), 403);

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $this->selectedSessionIds),
            fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            Notification::make()
                ->title('Tidak Ada Sesi Dipilih')
                ->body('Pilih minimal 1 riwayat sesi terlebih dahulu.')
                ->warning()
                ->send();

            return;
        }

        $count = DeviceUsageSession::query()->whereIn('id', $ids)->count();
        $deleted = DeviceUsageSession::query()->whereIn('id', $ids)->delete();

        if ($this->detailSessionId !== null && in_array($this->detailSessionId, $ids, true)) {
            $this->detailSessionId = null;
        }

        $this->resetSessionSelection();

        ActivityLogger::log(
            'device_sessions.bulk_deleted',
            "Menghapus {$deleted} riwayat sesi pemakaian perangkat terpilih",
            null,
            [
                'deleted_count' => $deleted,
                'matched_count' => $count,
                'session_ids' => array_slice($ids, 0, 50),
            ],
        );

        Notification::make()
            ->title('Riwayat Sesi Terpilih Dihapus')
            ->body("{$deleted} riwayat sesi berhasil dihapus.")
            ->success()
            ->send();
    }

    public function deleteRelease(): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canManageSensitive($user), 403);

        if (DeviceAgentReleaseService::deleteRelease($user)) {
            Notification::make()
                ->title('Rilis .exe Dihapus')
                ->success()
                ->send();
        }
    }

    public function saveGlobalSettings(): void
    {
        $user = auth()->user();
        abort_unless(DeviceAgentReleaseService::canManageSensitive($user), 403);

        $this->validate([
            'settingDefaultLevel' => ['required', 'integer', 'in:0,1,2,3'],
            'settingAuthMode' => ['required', 'in:nis_only,password'],
            'settingRequireDdmm' => ['boolean'],
            'settingPopupRequired' => ['boolean'],
            'settingSyncIntervalSec' => ['required', 'integer', 'min:60', 'max:1800'],
            'settingRetentionDays' => ['required', 'integer', 'min:30', 'max:730'],
            'settingTechnicianPin' => ['nullable', 'string', 'min:4', 'max:32'],
            'settingTamperWaEnabled' => ['boolean'],
            'settingTamperWaTarget' => ['nullable', 'string', 'max:120'],
            'settingMonitorPollSec' => ['required', 'integer', 'in:0,5,10,15,30,60'],
            'settingOfflineThresholdSec' => ['required', 'integer', 'min:30', 'max:600'],
            'settingTamperWaCooldownMin' => ['required', 'integer', 'min:1', 'max:120'],
            'settingTamperBadgeHours' => ['required', 'integer', 'min:1', 'max:168'],
        ]);

        Setting::set('agent_default_level', (string) $this->settingDefaultLevel);
        Setting::set('agent_auth_mode', $this->settingAuthMode);
        Setting::set('agent_require_ddmm', $this->settingRequireDdmm ? '1' : '0');
        Setting::set('agent_popup_required', $this->settingPopupRequired ? '1' : '0');
        Setting::set('agent_sync_interval_sec', (string) $this->settingSyncIntervalSec);
        Setting::set('agent_retention_days', (string) $this->settingRetentionDays);
        Setting::set('agent_tamper_wa_enabled', $this->settingTamperWaEnabled ? '1' : '0');
        Setting::set('agent_tamper_wa_target', trim($this->settingTamperWaTarget));
        Setting::set('agent_monitor_poll_sec', (string) $this->settingMonitorPollSec);
        Setting::set('agent_offline_threshold_sec', (string) $this->settingOfflineThresholdSec);
        Setting::set('agent_tamper_wa_cooldown_min', (string) $this->settingTamperWaCooldownMin);
        Setting::set('agent_tamper_badge_hours', (string) $this->settingTamperBadgeHours);

        $pinUpdated = false;
        $cleanPin = trim($this->settingTechnicianPin);
        if ($cleanPin !== '') {
            Setting::set('agent_technician_pin_hash', hash('sha256', $cleanPin));
            $this->settingTechnicianPin = '';
            $pinUpdated = true;
        }

        ActivityLogger::log(
            'device_agent.settings_updated',
            'Memperbarui pengaturan global LATEKAJE Lab Agent',
            null,
            [
                'agent_default_level' => $this->settingDefaultLevel,
                'agent_auth_mode' => $this->settingAuthMode,
                'agent_require_ddmm' => $this->settingRequireDdmm,
                'agent_popup_required' => $this->settingPopupRequired,
                'agent_sync_interval_sec' => $this->settingSyncIntervalSec,
                'agent_retention_days' => $this->settingRetentionDays,
                'agent_tamper_wa_enabled' => $this->settingTamperWaEnabled,
                'agent_tamper_wa_target' => trim($this->settingTamperWaTarget) !== '' ? trim($this->settingTamperWaTarget) : null,
                'agent_monitor_poll_sec' => $this->settingMonitorPollSec,
                'agent_offline_threshold_sec' => $this->settingOfflineThresholdSec,
                'agent_tamper_wa_cooldown_min' => $this->settingTamperWaCooldownMin,
                'agent_tamper_badge_hours' => $this->settingTamperBadgeHours,
                'technician_pin_updated' => $pinUpdated,
            ],
        );

        Notification::make()
            ->title('Pengaturan Global Agent Tersimpan')
            ->body($pinUpdated ? 'Pengaturan global & PIN Mode Teknisi berhasil diperbarui.' : 'Pengaturan global berhasil diperbarui.')
            ->success()
            ->send();
    }

    private function loadGlobalSettings(): void
    {
        $this->settingDefaultLevel = max(
            DeviceClient::LEVEL_SESSION_ONLY,
            min(DeviceClient::LEVEL_TIMELINE_DOMAIN, (int) Setting::get('agent_default_level', DeviceClient::LEVEL_TIMELINE))
        );
        $this->settingRequireDdmm = Setting::boolean('agent_require_ddmm', false);
        $savedAuthMode = trim((string) Setting::get('agent_auth_mode', ''));
        $this->settingAuthMode = in_array($savedAuthMode, [DeviceClient::AUTH_MODE_NIS_ONLY, DeviceClient::AUTH_MODE_PASSWORD], true)
            ? $savedAuthMode
            : ($this->settingRequireDdmm ? DeviceClient::AUTH_MODE_PASSWORD : DeviceClient::AUTH_MODE_NIS_ONLY);
        $this->settingPopupRequired = Setting::boolean('agent_popup_required', true);
        $this->settingSyncIntervalSec = max(60, min(1800, (int) Setting::get('agent_sync_interval_sec', 180)));
        $this->settingRetentionDays = max(30, min(730, (int) Setting::get('agent_retention_days', 180)));
        $this->settingTechnicianPin = '';
        $this->settingTamperWaEnabled = Setting::boolean('agent_tamper_wa_enabled', true);
        $this->settingTamperWaTarget = trim((string) Setting::get('agent_tamper_wa_target', ''));
        $this->settingMonitorPollSec = self::monitorPollSeconds();
        $this->settingOfflineThresholdSec = self::offlineThresholdSeconds();
        $this->settingTamperWaCooldownMin = self::tamperWaCooldownMinutes();
        $this->settingTamperBadgeHours = self::tamperBadgeHours();
    }

    private function buildSessionsQuery(): Builder
    {
        $sessionQuery = DeviceUsageSession::query()
            ->with(['assetItem.asset', 'assetItem.location', 'deviceClient'])
            ->orderByDesc('started_at')
            ->orderByDesc('id');

        if ($this->sessionDateFrom !== '') {
            try {
                $sessionQuery->where('started_at', '>=', Carbon::parse($this->sessionDateFrom)->startOfDay());
            } catch (\Throwable) {
            }
        }

        if ($this->sessionDateTo !== '') {
            try {
                $sessionQuery->where('started_at', '<=', Carbon::parse($this->sessionDateTo)->endOfDay());
            } catch (\Throwable) {
            }
        }

        if ($this->sessionLocationId !== '') {
            $locId = (int) $this->sessionLocationId;
            $sessionQuery->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId));
        }

        if ($this->sessionDeviceClientId !== '') {
            $sessionQuery->where('device_client_id', (int) $this->sessionDeviceClientId);
        }

        if ($this->sessionBorrowerGroup !== '') {
            $sessionQuery->where('borrower_group', $this->sessionBorrowerGroup);
        }

        $sSearch = trim($this->sessionSearch);
        if ($sSearch !== '') {
            $like = '%'.mb_strtolower($sSearch).'%';
            $sessionQuery->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(borrower_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(borrower_code, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(purpose, "")) LIKE ?', [$like]);
            });
        }

        return $sessionQuery;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $canManageSensitive = DeviceAgentReleaseService::canManageSensitive($user);
        $canDeleteSessions = DeviceAgentReleaseService::canDeleteSessions($user);
        $sessionDeleteUnlockedUntil = DeviceAgentReleaseService::sessionDeleteUnlockedUntil();
        $sessionDeleteUnlockedBy = DeviceAgentReleaseService::sessionDeleteUnlockedBy();
        $locations = Location::query()->orderBy('label')->get(['id', 'label']);

        // KPI Tab 1 (Real-Time 3-Kondisi: Aktif Dipakai, Standby/Layar Kunci, Offline/Mati)
        $totalDevices = DeviceClient::query()->count();
        $offlineThresholdSec = self::offlineThresholdSeconds();
        $monitorPollSec = self::monitorPollSeconds();
        $tamperBadgeHours = self::tamperBadgeHours();
        $onlineThreshold = now()->subSeconds($offlineThresholdSec);

        $onlineClientIds = DeviceClient::query()
            ->where('is_active', true)
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '>=', $onlineThreshold)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $activeSessionsByClient = [];
        if ($onlineClientIds !== []) {
            $openSessions = DeviceUsageSession::query()
                ->whereNull('ended_at')
                ->where('end_reason', DeviceUsageSession::END_REASON_ACTIVE)
                ->whereIn('device_client_id', $onlineClientIds)
                ->where('started_at', '>=', now()->subHours(24))
                ->orderByDesc('started_at')
                ->orderByDesc('id')
                ->get(['device_client_id', 'borrower_code', 'borrower_name', 'borrower_group', 'started_at']);

            foreach ($openSessions as $sessionRow) {
                $cid = (int) $sessionRow->device_client_id;
                if (isset($activeSessionsByClient[$cid])) {
                    continue;
                }

                $codeUpper = strtoupper(trim((string) ($sessionRow->borrower_code ?? '')));
                $groupUpper = strtoupper(trim((string) ($sessionRow->borrower_group ?? '')));

                $activeSessionsByClient[$cid] = [
                    'borrower_code' => $sessionRow->borrower_code,
                    'borrower_name' => (string) $sessionRow->borrower_name,
                    'borrower_group' => $sessionRow->borrower_group,
                    'started_at' => $sessionRow->started_at,
                    'is_technician' => $codeUpper === 'TEKNISI' || $groupUpper === 'TEKNISI',
                ];
            }
        }

        $activeClientIds = array_keys($activeSessionsByClient);

        $standbyClientIds = array_values(array_diff($onlineClientIds, $activeClientIds));

        $activeCount = count($activeClientIds);
        $standbyCount = count($standbyClientIds);
        $offlineCount = max(0, $totalDevices - count($onlineClientIds));
        $alertCount = DeviceClient::query()
            ->whereNotNull('hardware_alert')
            ->where('hardware_alert', '!=', '')
            ->count();

        // Tab 1: Filtered Devices
        $devices = collect();
        if ($this->activeTab === self::TAB_DEVICES) {
            $deviceQuery = DeviceClient::query()
                ->with(['assetItem.asset', 'assetItem.location'])
                ->orderByDesc('last_seen_at')
                ->orderByDesc('id');

            if ($this->deviceLocationId !== '') {
                $locId = (int) $this->deviceLocationId;
                $deviceQuery->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId));
            }

            if ($this->deviceAlertOnly) {
                $deviceQuery->whereNotNull('hardware_alert')->where('hardware_alert', '!=', '');
            }

            $search = trim($this->deviceSearch);
            if ($search !== '') {
                $like = '%'.mb_strtolower($search).'%';
                $deviceQuery->where(function (Builder $q) use ($like): void {
                    $q->whereRaw('LOWER(COALESCE(hostname, "")) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(last_ip, "")) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(last_mac, "")) LIKE ?', [$like])
                        ->orWhereHas('assetItem', function (Builder $iq) use ($like): void {
                            $iq->whereRaw('LOWER(nomor_seri_atau_qr) LIKE ?', [$like])
                                ->orWhereHas('asset', fn (Builder $aq) => $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like]));
                        });
                });
            }

            $devices = $deviceQuery->get();
        }

        // Tab 1: Kejadian anti-tamper dalam jendela waktu konfigurasi (append-only: cek event terbaru per perangkat)
        $recentTampers = [];
        if ($this->activeTab === self::TAB_DEVICES && $devices->isNotEmpty()) {
            $deviceIds = $devices->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $tamperLogs = ActivityLog::query()
                ->whereIn('action', ['device_agent.tamper_detected', 'device_agent.tamper_alert_dismissed'])
                ->whereIn('subject_id', $deviceIds)
                ->where('created_at', '>=', now()->subHours($tamperBadgeHours))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(['subject_id', 'action', 'properties', 'created_at']);

            $seenTamperSubjects = [];
            foreach ($tamperLogs as $log) {
                $cid = (int) $log->subject_id;
                if (isset($seenTamperSubjects[$cid])) {
                    continue;
                }
                $seenTamperSubjects[$cid] = true;

                if ($log->action !== 'device_agent.tamper_detected') {
                    continue;
                }

                $props = is_array($log->properties) ? $log->properties : [];
                $timeCarbon = $log->created_at ?? now();
                $detectedRaw = $props['detected_at'] ?? null;
                if (is_string($detectedRaw) && trim($detectedRaw) !== '') {
                    try {
                        $timeCarbon = Carbon::parse($detectedRaw);
                    } catch (\Throwable) {
                    }
                }
                $borrower = trim((string) ($props['last_borrower_name'] ?? ''));
                $recentTampers[$cid] = [
                    'time' => $timeCarbon->copy()->setTimezone('Asia/Jakarta')->format('H:i'),
                    'borrower' => $borrower !== '' ? $borrower : 'Layar Kunci',
                ];
            }
        }

        // Tab 1: Server-side search options when register modal is open
        $registerUnitOptions = [];
        if ($this->showRegisterModal) {
            $registerUnitOptions = AssetItem::searchSelectOptions(
                search: $this->registerUnitSearch,
                scope: fn (Builder $q) => $q
                    ->where('status', '!=', AssetItem::STATUS_RETIRED)
                    ->whereDoesntHave('deviceClient'),
                limit: 40,
            );
        }

        // Tab 2: Sessions
        $sessions = null;
        $allDeviceOptions = [];
        $groupOptions = [];
        $detailSession = null;

        if ($this->activeTab === self::TAB_SESSIONS) {
            $sessions = $this->buildSessionsQuery()->paginate(15, ['*'], 'sessionsPage');

            $allDeviceOptions = DeviceClient::query()
                ->with('assetItem.asset')
                ->orderBy('id')
                ->get()
                ->mapWithKeys(fn (DeviceClient $dc): array => [
                    $dc->id => $dc->assetItem?->displayLabel() ?? "Perangkat #{$dc->id}",
                ])
                ->all();

            $groupOptions = DeviceUsageSession::query()
                ->whereNotNull('borrower_group')
                ->where('borrower_group', '!=', '')
                ->distinct()
                ->orderBy('borrower_group')
                ->pluck('borrower_group')
                ->all();

            if ($this->detailSessionId !== null) {
                $detailSession = DeviceUsageSession::query()
                    ->with(['assetItem.asset', 'assetItem.location', 'deviceClient'])
                    ->find($this->detailSessionId);
            }
        }

        // Tab 3: Release Info
        $currentRelease = DeviceAgentReleaseService::currentRelease();
        $hasTechnicianPin = filled(Setting::get('agent_technician_pin_hash', ''));

        // Hitung jumlah PC aktif per ruangan untuk modal aksi massal ruangan
        $roomActiveCounts = [];
        if ($this->showRoomUnlockModal || $this->showRoomLockModal || $this->showRoomLogoutModal) {
            $roomActiveCounts = DeviceClient::query()
                ->join('asset_items', 'asset_items.id', '=', 'device_clients.asset_item_id')
                ->where('device_clients.is_active', true)
                ->whereNotNull('asset_items.location_id')
                ->selectRaw('asset_items.location_id as loc_id, COUNT(*) as cnt')
                ->groupBy('asset_items.location_id')
                ->pluck('cnt', 'loc_id')
                ->map(fn ($v) => (int) $v)
                ->all();
        }

        return [
            'canManageSensitive' => $canManageSensitive,
            'canDeleteSessions' => $canDeleteSessions,
            'sessionDeleteUnlockedUntil' => $sessionDeleteUnlockedUntil,
            'sessionDeleteUnlockedBy' => $sessionDeleteUnlockedBy,
            'locations' => $locations,
            'roomActiveCounts' => $roomActiveCounts,
            'kpi' => [
                'total' => $totalDevices,
                'active' => $activeCount,
                'standby' => $standbyCount,
                'offline' => $offlineCount,
                'alert' => $alertCount,
            ],
            'activeClientIds' => $activeClientIds,
            'activeSessionsByClient' => $activeSessionsByClient,
            'standbyClientIds' => $standbyClientIds,
            'onlineClientIds' => $onlineClientIds,
            'devices' => $devices,
            'recentTampers' => $recentTampers,
            'registerUnitOptions' => $registerUnitOptions,
            'sessions' => $sessions,
            'allDeviceOptions' => $allDeviceOptions,
            'groupOptions' => $groupOptions,
            'detailSession' => $detailSession,
            'currentRelease' => $currentRelease,
            'hasTechnicianPin' => $hasTechnicianPin,
            'levelOptions' => DeviceClient::levelOptions(),
            'authModeOptions' => DeviceClient::authModeOptions(),
            'monitorPollSec' => $monitorPollSec,
            'offlineThresholdSec' => $offlineThresholdSec,
            'tamperBadgeHours' => $tamperBadgeHours,
            'monitorPollOptions' => self::monitorPollOptions(),
        ];
    }
}
