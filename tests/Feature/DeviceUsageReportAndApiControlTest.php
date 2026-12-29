<?php

namespace Tests\Feature;

use App\Events\DeviceCommandEvent;
use App\Events\DeviceMonitorUpdatedEvent;
use App\Filament\Pages\DeviceMonitor;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Location;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceAgentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class DeviceUsageReportAndApiControlTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    private function makeUser(string $role, bool $active = true): User
    {
        $suffix = strtolower(Str::random(6));

        return User::create([
            'name' => 'M2 '.strtoupper($role).' '.$suffix,
            'email' => "m2.{$role}.{$suffix}@smkw9jepara.sch.id",
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => $active,
            'must_change_password' => false,
        ]);
    }

    /**
     * @return array{location: Location, asset: Asset, item: AssetItem, client: DeviceClient, token: string}
     */
    private function makeDevice(string $locationKey = 'lab_tjkt', string $locationLabel = 'Lab TJKT'): array
    {
        $location = Location::firstOrCreate(
            ['key' => $locationKey],
            ['label' => $locationLabel],
        );

        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-M2-'.$suffix,
            'nama_alat' => 'PC Lab M2 '.$suffix,
            'jenis' => 'Komputer',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);

        $item = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-M2-'.random_int(10000, 99999).$suffix,
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_INSTALLED,
        ]);

        $paired = DeviceAgentService::registerOrPair($item);

        return [
            'location' => $location,
            'asset' => $asset,
            'item' => $item,
            'client' => $paired['client'],
            'token' => $paired['plain_token'],
        ];
    }

    private function enableReverbConfig(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => '999002',
            'broadcasting.connections.reverb.public.host' => 'inv.tjkt.smkw9jepara.sch.id',
            'broadcasting.connections.reverb.public.port' => 443,
            'broadcasting.connections.reverb.public.scheme' => 'https',
        ]);
    }

    public function test_device_usage_reports_enforce_rbac_for_print_and_excel(): void
    {
        foreach (['users', 'assistant'] as $deniedRole) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $user = $this->makeUser($deniedRole);

            $this->actingAs($user)
                ->get('/reports/device-usage/print')
                ->assertForbidden();

            $this->actingAs($user)
                ->get('/reports/device-usage/export-excel')
                ->assertForbidden();
        }

        // Superadmin, KKK (admin), & Toolman (staff) diizinkan
        foreach (['superadmin', 'admin', 'staff'] as $allowedRole) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $user = $this->makeUser($allowedRole);

            $printResp = $this->actingAs($user)
                ->get('/reports/device-usage/print?paper=f4')
                ->assertOk();
            $this->assertStringContainsString('no-store', (string) $printResp->headers->get('Cache-Control'));
            $this->assertSame('nosniff', $printResp->headers->get('X-Content-Type-Options'));

            $excelResp = $this->actingAs($user)
                ->get('/reports/device-usage/export-excel')
                ->assertOk();
            $this->assertStringContainsString('no-store', (string) $excelResp->headers->get('Cache-Control'));
            $this->assertSame('nosniff', $excelResp->headers->get('X-Content-Type-Options'));
        }
    }

    public function test_device_usage_print_and_excel_sync_filters_sanitize_formulas_and_escape_xss(): void
    {
        $kkk = $this->makeUser('admin');
        $devA = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devB = $this->makeDevice('lab_kkpi', 'Lab KKPI');

        $devA['client']->update(['hostname' => 'PC-TJKT-01']);

        $formulaName = '=CMD|\' /C calc\'!A0 <script>alert(1)</script>';
        $formulaPurpose = '+SUM(1,2) Praktik Routing';

        // Sesi 1: cocok filter Lab TJKT & formula injection + force_logout
        DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devA['client']->id,
            'asset_item_id' => $devA['item']->id,
            'borrower_code' => '250101',
            'borrower_name' => $formulaName,
            'borrower_group' => 'XI TJKT A',
            'purpose' => $formulaPurpose,
            'tracking_level' => 2,
            'started_at' => now()->subHours(3),
            'ended_at' => now()->subHours(2),
            'duration_minutes' => 60,
            'active_minutes' => 50,
            'idle_minutes' => 10,
            'end_reason' => DeviceUsageSession::END_REASON_FORCE_LOGOUT,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        // Sesi 2: ruangan lain (harus tersaring keluar saat filter location_id Lab TJKT)
        DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devB['client']->id,
            'asset_item_id' => $devB['item']->id,
            'borrower_code' => '250202',
            'borrower_name' => 'Siswa Lab KKPI Terfilter',
            'borrower_group' => 'X TJKT B',
            'purpose' => 'Desain Jaringan',
            'tracking_level' => 1,
            'started_at' => now()->subHours(2),
            'ended_at' => now()->subHour(),
            'duration_minutes' => 45,
            'active_minutes' => 45,
            'idle_minutes' => 0,
            'end_reason' => DeviceUsageSession::END_REASON_NORMAL,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        // Kejadian Anti-Tamper untuk devA pada hari ini
        ActivityLog::create([
            'action' => 'device_agent.tamper_detected',
            'description' => 'Anti-tamper uji',
            'subject_type' => DeviceClient::class,
            'subject_id' => $devA['client']->id,
            'properties' => ['device_client_id' => $devA['client']->id, 'event' => 'process_killed'],
            'created_at' => now()->subMinutes(30),
        ]);

        $today = now()->format('Y-m-d');
        $query = http_build_query([
            'date_from' => $today,
            'date_to' => $today,
            'location_id' => $devA['location']->id,
            'paper' => 'a4',
        ]);

        // 1. Cek tombol cetak & Excel di Tab 2 meneruskan filter aktif
        $this->actingAs($kkk);
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SESSIONS)
            ->set('sessionDateFrom', $today)
            ->set('sessionDateTo', $today)
            ->set('sessionLocationId', (string) $devA['location']->id)
            ->assertSee('Cetak Laporan (A4/F4)')
            ->assertSee('Export Excel (.xlsx)')
            ->assertSee('/reports/device-usage/print?', false)
            ->assertSee('location_id='.$devA['location']->id, false);

        // 2. Cek halaman cetak HTML A4/F4: XSS aman, filter bekerja, kop & TTD 3 pihak tampil, bebas teks Rahasia KKK
        $printResponse = $this->actingAs($kkk)
            ->get('/reports/device-usage/print?'.$query)
            ->assertOk()
            ->assertSee('LAPORAN PEMAKAIAN PC &amp; LAPTOP INVENTARIS TJKT', false)
            ->assertSee('Ketua Kompetensi Keahlian TJKT')
            ->assertSee($devA['item']->nomor_seri_atau_qr)
            ->assertDontSee('Siswa Lab KKPI Terfilter')
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('Rahasia KKK');

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', (string) $printResponse->getContent());

        // 3. Cek Export Excel (.xlsx): 3 sheet & anti-Formula Injection
        $excelResponse = $this->actingAs($kkk)
            ->get('/reports/device-usage/export-excel?'.$query)
            ->assertOk();

        $tmpFile = tempnam(sys_get_temp_dir(), 'test_dev_usage_xlsx_');
        $this->assertNotFalse($tmpFile);
        file_put_contents($tmpFile, (string) $excelResponse->getContent());

        try {
            $spreadsheet = IOFactory::load($tmpFile);
            $sheetNames = $spreadsheet->getSheetNames();
            $this->assertSame(['Ringkasan Lab', 'Rekap Per Perangkat', 'Detail Sesi Pemakaian'], $sheetNames);

            $detailSheet = $spreadsheet->getSheetByName('Detail Sesi Pemakaian');
            $this->assertNotNull($detailSheet);

            // Baris data pertama berada di baris 5 (banner 1-2, kosong 3, header 4, data 5)
            $borrowerCell = $detailSheet->getCell('G5');
            $purposeCell = $detailSheet->getCell('J5');

            $this->assertSame(DataType::TYPE_STRING, $borrowerCell->getDataType());
            $this->assertSame("'".$formulaName, $borrowerCell->getValue());
            $this->assertSame(DataType::TYPE_STRING, $purposeCell->getDataType());
            $this->assertSame("'".$formulaPurpose, $purposeCell->getValue());

            // Pastikan sesi ruangan lain tidak masuk sheet detail
            $this->assertStringNotContainsString('Siswa Lab KKPI Terfilter', (string) $detailSheet->getCell('G6')->getValue());

            $spreadsheet->disconnectWorksheets();
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_api_v1_remote_control_endpoints_enforce_scope_broadcast_and_update_state(): void
    {
        $this->enableReverbConfig();
        Event::fake([DeviceCommandEvent::class, DeviceMonitorUpdatedEvent::class]);

        $admin = $this->makeUser('admin');
        $readOnlyToken = $admin->createToken('ReadOnly', ['devices:read'])->plainTextToken;
        $controlToken = $admin->createToken('Control', ['devices:read', 'devices:control'])->plainTextToken;

        $devOnline = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devOffline = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devOtherRoom = $this->makeDevice('lab_fo', 'Lab FO');

        $devOnline['client']->update(['last_seen_at' => now()]);
        $devOffline['client']->update(['last_seen_at' => now()->subMinutes(10)]);
        $devOtherRoom['client']->update(['last_seen_at' => now()->subMinutes(10)]);

        // Jalur negatif: token tanpa scope devices:control ditolak 403 di seluruh 6 endpoint baru
        $this->withToken($readOnlyToken)
            ->postJson("/api/v1/devices/{$devOnline['client']->id}/screen-lock", ['minutes' => 15])
            ->assertForbidden();
        $this->withToken($readOnlyToken)
            ->deleteJson("/api/v1/devices/{$devOnline['client']->id}/screen-lock")
            ->assertForbidden();
        $this->withToken($readOnlyToken)
            ->postJson("/api/v1/devices/{$devOnline['client']->id}/force-logout")
            ->assertForbidden();
        $this->withToken($readOnlyToken)
            ->postJson('/api/v1/devices/room-screen-lock', ['location_id' => $devOnline['location']->id])
            ->assertForbidden();
        $this->withToken($readOnlyToken)
            ->deleteJson('/api/v1/devices/room-screen-lock?location_id='.$devOnline['location']->id)
            ->assertForbidden();
        $this->withToken($readOnlyToken)
            ->postJson('/api/v1/devices/room-force-logout', ['location_id' => $devOnline['location']->id])
            ->assertForbidden();

        // Reset guard agar Sanctum memverifikasi token baru
        $this->app['auth']->forgetGuards();

        // Validasi batas minutes > 240 -> 422
        $this->withToken($controlToken)
            ->postJson("/api/v1/devices/{$devOnline['client']->id}/screen-lock", ['minutes' => 300])
            ->assertUnprocessable();

        // 1. Per-device screen-lock
        $this->withToken($controlToken)
            ->postJson("/api/v1/devices/{$devOnline['client']->id}/screen-lock", [
                'message' => 'Fokus ke proyektor depan',
                'minutes' => 25,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.screen_lock.active', true)
            ->assertJsonPath('data.screen_lock.message', 'Fokus ke proyektor depan');

        Event::assertDispatched(DeviceCommandEvent::class, fn (DeviceCommandEvent $e): bool => $e->scope === 'device'
            && $e->targetId === $devOnline['client']->client_uid
            && $e->action === 'screen_lock');

        // formatDevice() pada GET /api/v1/devices menyertakan screen_lock & force_logout_at
        $this->withToken($controlToken)
            ->getJson('/api/v1/devices?location_id='.$devOnline['location']->id)
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'screen_lock', 'force_logout_at']]]);

        // 2. Per-device clear screen-lock
        $this->withToken($controlToken)
            ->deleteJson("/api/v1/devices/{$devOnline['client']->id}/screen-lock")
            ->assertOk()
            ->assertJsonPath('data.screen_lock', null);

        Event::assertDispatched(DeviceCommandEvent::class, fn (DeviceCommandEvent $e): bool => $e->scope === 'device'
            && $e->action === 'screen_unlock');

        // 3. Per-device force-logout pada PC offline: tutup sesi aktif & hapus unlock
        $devOffline['client']->update([
            'unlock_mode' => DeviceClient::UNLOCK_MODE_ASSIGNED,
            'unlock_borrower_name' => 'Pak Uji',
            'unlock_until' => now()->addHours(2),
        ]);
        $offlineSession = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devOffline['client']->id,
            'asset_item_id' => $devOffline['item']->id,
            'borrower_name' => 'Siswa Offline',
            'tracking_level' => 2,
            'started_at' => now()->subMinutes(20),
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $this->withToken($controlToken)
            ->postJson("/api/v1/devices/{$devOffline['client']->id}/force-logout")
            ->assertOk()
            ->assertJsonPath('was_offline', true)
            ->assertJsonPath('closed_offline_sessions', 1)
            ->assertJsonPath('data.unlock', null);

        $offlineSession->refresh();
        $this->assertSame(DeviceUsageSession::END_REASON_FORCE_LOGOUT, $offlineSession->end_reason);
        $this->assertNotNull($offlineSession->ended_at);
        $this->assertNotNull($devOffline['client']->fresh()->force_logout_at);

        // 4. Room screen-lock & clear
        $this->withToken($controlToken)
            ->postJson('/api/v1/devices/room-screen-lock', [
                'location_id' => $devOnline['location']->id,
                'message' => 'Briefing Lab TJKT',
                'minutes' => 15,
            ])
            ->assertOk()
            ->assertJsonPath('screen_lock.message', 'Briefing Lab TJKT');

        $this->assertTrue($devOnline['client']->fresh()->isScreenLocked());
        $this->assertTrue($devOffline['client']->fresh()->isScreenLocked());
        $this->assertFalse($devOtherRoom['client']->fresh()->isScreenLocked());

        Event::assertDispatched(DeviceCommandEvent::class, fn (DeviceCommandEvent $e): bool => $e->scope === 'room'
            && $e->targetId === (string) $devOnline['location']->id
            && $e->action === 'screen_lock');

        $this->withToken($controlToken)
            ->deleteJson('/api/v1/devices/room-screen-lock?location_id='.$devOnline['location']->id)
            ->assertOk();

        $this->assertFalse($devOnline['client']->fresh()->isScreenLocked());
        $this->assertFalse($devOffline['client']->fresh()->isScreenLocked());

        // 5. Room force-logout: hanya menutup sesi offline di ruangan target (PC online dibiarkan ditutup Agent)
        $onlineSession = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devOnline['client']->id,
            'asset_item_id' => $devOnline['item']->id,
            'borrower_name' => 'Siswa Online',
            'tracking_level' => 2,
            'started_at' => now()->subMinutes(10),
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);
        $offlineSession2 = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devOffline['client']->id,
            'asset_item_id' => $devOffline['item']->id,
            'borrower_name' => 'Siswa Offline 2',
            'tracking_level' => 2,
            'started_at' => now()->subMinutes(15),
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $this->withToken($controlToken)
            ->postJson('/api/v1/devices/room-force-logout', [
                'location_id' => $devOnline['location']->id,
            ])
            ->assertOk()
            ->assertJsonPath('closed_offline_sessions', 1);

        $this->assertSame(DeviceUsageSession::END_REASON_ACTIVE, $onlineSession->fresh()->end_reason);
        $this->assertSame(DeviceUsageSession::END_REASON_FORCE_LOGOUT, $offlineSession2->fresh()->end_reason);

        Event::assertDispatched(DeviceCommandEvent::class, fn (DeviceCommandEvent $e): bool => $e->scope === 'room'
            && $e->targetId === (string) $devOnline['location']->id
            && $e->action === 'force_logout');
    }

    public function test_tab3_timing_settings_validation_persistence_and_runtime_effects(): void
    {
        $kkk = $this->makeUser('admin');
        $staff = $this->makeUser('staff');

        // 1. Toolman ditolak 403 saat mencoba saveGlobalSettings
        $this->actingAs($staff);
        Livewire::test(DeviceMonitor::class)
            ->call('saveGlobalSettings')
            ->assertForbidden();

        // 2. Validasi min/max & whitelist ditolak
        $this->actingAs($kkk);
        Livewire::test(DeviceMonitor::class)
            ->set('settingMonitorPollSec', 7)
            ->set('settingOfflineThresholdSec', 15)
            ->set('settingTamperWaCooldownMin', 0)
            ->set('settingTamperBadgeHours', 200)
            ->call('saveGlobalSettings')
            ->assertHasErrors([
                'settingMonitorPollSec',
                'settingOfflineThresholdSec',
                'settingTamperWaCooldownMin',
                'settingTamperBadgeHours',
            ]);

        // 3. Simpan nilai valid: poll=0 (Mati), offline=180s, cooldown=3m, badge=2h
        Livewire::test(DeviceMonitor::class)
            ->set('settingMonitorPollSec', 0)
            ->set('settingOfflineThresholdSec', 180)
            ->set('settingTamperWaCooldownMin', 3)
            ->set('settingTamperBadgeHours', 2)
            ->call('saveGlobalSettings')
            ->assertHasNoErrors();

        $this->assertSame(0, DeviceMonitor::monitorPollSeconds());
        $this->assertSame(180, DeviceMonitor::offlineThresholdSeconds());
        $this->assertSame(3, DeviceMonitor::tamperWaCooldownMinutes());
        $this->assertSame(2, DeviceMonitor::tamperBadgeHours());

        // 4. Efek aktual poll=0 -> wire:poll tidak muncul di Tab 1
        $this->actingAs($kkk)
            ->get('/admin/device-monitor')
            ->assertOk()
            ->assertDontSee('wire:poll.', false)
            ->assertSee('Auto-refresh mati (Reverb / Manual)');

        // poll=30 -> wire:poll.30s.visible muncul
        Setting::set('agent_monitor_poll_sec', '30');
        $this->actingAs($kkk)
            ->get('/admin/device-monitor')
            ->assertOk()
            ->assertSee('wire:poll.30s.visible', false)
            ->assertSee('Live · Auto-refresh 30 dtk');

        // 5. Efek aktual offline_threshold=180s & tamper_badge_hours=2h
        $dev = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $dev['client']->update(['last_seen_at' => now()->subSeconds(120)]);

        // Tamper 3 jam lalu -> TIDAK tampil saat badge=2h
        ActivityLog::create([
            'action' => 'device_agent.tamper_detected',
            'description' => 'Tamper lama 3 jam lalu',
            'subject_type' => DeviceClient::class,
            'subject_id' => $dev['client']->id,
            'properties' => ['device_client_id' => $dev['client']->id, 'last_borrower_name' => 'Siswa Lama'],
            'created_at' => now()->subHours(3),
        ]);

        $this->actingAs($kkk)
            ->get('/admin/device-monitor?search='.urlencode($dev['item']->nomor_seri_atau_qr))
            ->assertOk()
            ->assertSee('Standby (Layar Kunci)')
            ->assertDontSee('Sempat Dimatikan');

        // Turunkan threshold ke 30s -> perangkat 120s lalu jadi Offline + throttle presence turun jadi 10s
        Setting::set('agent_offline_threshold_sec', '30');
        $this->actingAs($kkk)
            ->get('/admin/device-monitor?search='.urlencode($dev['item']->nomor_seri_atau_qr))
            ->assertOk()
            ->assertSee('Offline / Mati');

        // Presence throttle saat threshold=30s adalah min(20, max(10, intdiv(30, 3))) = 10s
        $twelveSecondsAgo = now()->subSeconds(12);
        $dev['client']->update(['last_seen_at' => $twelveSecondsAgo]);
        $this->withToken($dev['token'])
            ->getJson('/api/device/poll')
            ->assertOk();
        $this->assertTrue($dev['client']->fresh()->last_seen_at->gt($twelveSecondsAgo));

        // 6. Efek aktual tamper_wa_cooldown_min=3: panggilan 1 dispatch, panggilan 2 throttled
        Setting::set('agent_tamper_wa_enabled', '1');
        Setting::set('gowa_enabled', '1');
        Setting::set('agent_tamper_wa_cooldown_min', '3');
        Artisan::shouldReceive('call')->once()->andReturn(0);

        $this->withToken($dev['token'])
            ->postJson('/api/device/tamper-alert', ['event' => 'process_killed', 'revived' => true])
            ->assertOk()
            ->assertJsonPath('wa_dispatched', true)
            ->assertJsonPath('wa_throttled', false);

        $this->withToken($dev['token'])
            ->postJson('/api/device/tamper-alert', ['event' => 'process_killed', 'revived' => true])
            ->assertOk()
            ->assertJsonPath('wa_dispatched', false)
            ->assertJsonPath('wa_throttled', true);

        $this->assertTrue(Cache::has("device_tamper_wa_cooldown:{$dev['client']->id}"));
    }
}
