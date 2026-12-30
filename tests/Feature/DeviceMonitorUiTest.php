<?php

namespace Tests\Feature;

use App\Filament\Pages\DeviceMonitor;
use App\Filament\Pages\ScanLookup;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Location;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceAgentReleaseService;
use App\Services\DeviceAgentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class DeviceMonitorUiTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<int, string> */
    private array $createdReleasePaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdReleasePaths as $relPath) {
            if (Storage::disk('local')->exists($relPath)) {
                Storage::disk('local')->delete($relPath);
            }
        }
        $this->createdReleasePaths = [];
        Cache::flush();
        parent::tearDown();
    }

    private function makeUser(string $role): User
    {
        $suffix = strtolower(Str::random(6));

        return User::create([
            'name' => 'User '.strtoupper($role).' '.$suffix,
            'email' => "{$role}.{$suffix}@smkw9jepara.sch.id",
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    /**
     * @return array{location: Location, asset: Asset, item: AssetItem}
     */
    private function makePcUnit(): array
    {
        $location = Location::firstOrCreate(
            ['key' => 'lab_tjkt'],
            ['label' => 'Lab TJKT']
        );

        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-PC-U'.$suffix,
            'nama_alat' => 'PC Praktik UI '.$suffix,
            'jenis' => 'Komputer',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);

        $item = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-PC-'.random_int(10000, 99999).$suffix,
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_INSTALLED,
        ]);

        return [
            'location' => $location,
            'asset' => $asset,
            'item' => $item,
        ];
    }

    public function test_rbac_page_and_download_routes_for_all_roles(): void
    {
        $unit = $this->makePcUnit();
        $paired = DeviceAgentService::registerOrPair($unit['item']);
        $client = $paired['client'];

        // Role yang BOLEH akses halaman & install-script
        foreach (['superadmin', 'admin', 'staff'] as $allowedRole) {
            $this->flushSession();
            $user = $this->makeUser($allowedRole);
            $this->actingAs($user)
                ->get('/admin/device-monitor')
                ->assertOk()
                ->assertSee('Monitor PC &amp; Laptop', false);

            $this->actingAs($user)
                ->get(route('files.agent.install-script'))
                ->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff');
        }

        // Role yang DITOLAK 403 (assistant = Admin Prakerin, users = Peminjam)
        foreach (['assistant', 'users'] as $deniedRole) {
            $this->flushSession();
            $user = $this->makeUser($deniedRole);

            $this->actingAs($user)
                ->get('/admin/device-monitor')
                ->assertForbidden();

            $this->actingAs($user)
                ->get(route('files.agent.download'))
                ->assertForbidden();

            $this->actingAs($user)
                ->get(route('files.agent.install-script'))
                ->assertForbidden();

            $this->actingAs($user)
                ->get(route('files.agent.update-package'))
                ->assertForbidden();

            $this->actingAs($user)
                ->get(route('files.agent.package', ['deviceClient' => $client->id, 'key' => str_repeat('a', 48)]))
                ->assertForbidden();
        }
    }

    public function test_rbac_sensitive_actions_block_staff_and_allow_admin_and_superadmin(): void
    {
        $staff = $this->makeUser('staff');
        $admin = $this->makeUser('admin');
        $superadmin = $this->makeUser('superadmin');

        $unit1 = $this->makePcUnit();
        $unit2 = $this->makePcUnit();

        // 1. Toolman (staff) BOLEH mendaftarkan PC & reset baseline hardware
        $this->actingAs($staff);
        Livewire::test(DeviceMonitor::class)
            ->call('openRegisterModal')
            ->set('registerAssetItemId', (string) $unit1['item']->id)
            ->call('registerDevice')
            ->assertHasNoErrors();

        $client1 = DeviceClient::where('asset_item_id', $unit1['item']->id)->firstOrFail();
        $client1->update([
            'hardware_baseline' => ['ram_gb' => 16],
            'hardware_current' => ['ram_gb' => 8, 'disk_total_gb' => 512],
            'hardware_alert' => 'RAM berkurang dari 16 GB ke 8 GB',
        ]);

        Livewire::test(DeviceMonitor::class)
            ->call('resetHardwareBaseline', $client1->id);

        $client1->refresh();
        $this->assertNull($client1->hardware_alert);
        $this->assertEquals(8, $client1->hardware_baseline['ram_gb'] ?? null);

        // 2. Toolman (staff) DITOLAK 403 pada aksi sensitif (settings, delete release, rotate, delete pairing)
        Livewire::test(DeviceMonitor::class)
            ->call('saveGlobalSettings')
            ->assertForbidden();

        Livewire::test(DeviceMonitor::class)
            ->call('deleteRelease')
            ->assertForbidden();

        Livewire::test(DeviceMonitor::class)
            ->call('rotateAndPreparePackage', $client1->id)
            ->assertForbidden();

        Livewire::test(DeviceMonitor::class)
            ->call('deleteDevicePairing', $client1->id)
            ->assertForbidden();

        // 3. KKK (admin) BERHASIL menyimpan pengaturan global (termasuk PIN Mode Teknisi terenkripsi) & rotasi token
        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->set('settingDefaultLevel', 3)
            ->set('settingRequireDdmm', true)
            ->set('settingPopupRequired', false)
            ->set('settingSyncIntervalSec', 240)
            ->set('settingRetentionDays', 90)
            ->set('settingTechnicianPin', '998877')
            ->call('saveGlobalSettings')
            ->assertHasNoErrors();

        $this->assertSame('3', (string) Setting::get('agent_default_level'));
        $this->assertTrue(Setting::boolean('agent_require_ddmm'));
        $this->assertFalse(Setting::boolean('agent_popup_required'));
        $this->assertSame('240', (string) Setting::get('agent_sync_interval_sec'));
        $this->assertSame('90', (string) Setting::get('agent_retention_days'));
        $this->assertSame(hash('sha256', '998877'), (string) Setting::get('agent_technician_pin_hash'));

        $rawPin = Setting::where('key', 'agent_technician_pin_hash')->value('value');
        $this->assertStringStartsWith('enc::', (string) $rawPin);

        $oldHash = $client1->device_token_hash;
        Livewire::test(DeviceMonitor::class)
            ->call('rotateAndPreparePackage', $client1->id)
            ->assertHasNoErrors();
        $this->assertNotSame($oldHash, $client1->fresh()->device_token_hash);

        // 4. Superadmin BERHASIL menghapus pairing
        $paired2 = DeviceAgentService::registerOrPair($unit2['item']);
        $this->actingAs($superadmin);
        Livewire::test(DeviceMonitor::class)
            ->call('deleteDevicePairing', $paired2['client']->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('device_clients', ['id' => $paired2['client']->id]);
    }

    public function test_release_upload_validates_pe_magic_bytes_and_serves_private_download(): void
    {
        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff');

        // 1. File palsu .exe (tanpa magic bytes MZ) harus ditolak
        $fakeExe = UploadedFile::fake()->createWithContent('fake-agent.exe', 'NOT_A_PE_BINARY_FILE');
        try {
            DeviceAgentReleaseService::storeRelease($fakeExe, '1.0.0-bad', 'fake', $admin);
            $this->fail('File .exe tanpa header MZ seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('releaseFile', $e->errors());
        }

        // 2. File valid .exe (diawali magic bytes MZ / 0x4D 0x5A) tersimpan di disk privat
        $version = '1.9.9-test'.random_int(10, 99);
        $validBinary = "\x4D\x5A\x90\x00\x03\x00\x00\x00LATEKAJE_TEST_PE_BINARY";
        $validExe = UploadedFile::fake()->createWithContent('LATEKAJE-Agent.exe', $validBinary);

        $release = DeviceAgentReleaseService::storeRelease($validExe, $version, 'Rilis uji otomatis', $admin);
        $this->createdReleasePaths[] = $release['relative_path'];

        $this->assertTrue($release['exists']);
        $this->assertSame($version, $release['version']);
        $this->assertSame(hash('sha256', $validBinary), $release['sha256']);
        $this->assertSame($release['sha256'], (string) Setting::get('agent_release_sha256'));
        $this->assertTrue(Storage::disk('local')->exists($release['relative_path']));

        // 3. Toolman (staff) dapat mengunduh melalui /files/agent/download dengan header aman
        $response = $this->actingAs($staff)->get(route('files.agent.download'));
        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
    }

    public function test_one_time_zip_package_download_contains_expected_files_and_expires_after_first_use(): void
    {
        $admin = $this->makeUser('admin');
        $unit = $this->makePcUnit();

        // Unggah rilis .exe valid dulu agar ikut dikemas ke ZIP
        $version = '2.0.0-zip'.random_int(10, 99);
        $validBinary = "\x4D\x5A\x90\x00ZIP_TEST_AGENT_BINARY";
        $validExe = UploadedFile::fake()->createWithContent('LATEKAJE-Agent.exe', $validBinary);
        $release = DeviceAgentReleaseService::storeRelease($validExe, $version, 'Untuk uji ZIP', $admin);
        $this->createdReleasePaths[] = $release['relative_path'];

        // Daftarkan unit melalui Livewire DeviceMonitor
        $this->actingAs($admin);
        $component = Livewire::test(DeviceMonitor::class)
            ->call('openRegisterModal')
            ->set('registerAssetItemId', (string) $unit['item']->id)
            ->call('registerDevice')
            ->assertHasNoErrors();

        $readyPackage = $component->get('readyPackage');
        $this->assertIsArray($readyPackage);
        $this->assertNotEmpty($readyPackage['download_url']);
        $this->assertStringStartsWith('lkdev_', (string) $readyPackage['plain_token']);

        // Unduh pertama: 200 OK + ZIP valid
        $downloadResponse = $this->actingAs($admin)->get($readyPackage['download_url']);
        $downloadResponse->assertOk();
        $downloadResponse->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('application/zip', (string) $downloadResponse->headers->get('Content-Type'));

        $tmpZip = tempnam(sys_get_temp_dir(), 'lk_test_zip_');
        $this->assertNotFalse($tmpZip);
        file_put_contents($tmpZip, (string) $downloadResponse->getContent());

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tmpZip) === true);

            $configRaw = $zip->getFromName('config.json');
            $batRaw = $zip->getFromName('PASANG-LATEKAJE.bat');
            $scriptRaw = $zip->getFromName('install-agent.ps1');
            $readmeRaw = $zip->getFromName('CARA-PASANG.txt');
            $exeRaw = $zip->getFromName('LATEKAJE-Agent.exe');

            $zip->close();

            $this->assertIsString($configRaw);
            $config = json_decode($configRaw, true);
            $this->assertSame($unit['item']->nomor_seri_atau_qr, $config['asset_qr'] ?? null);
            $this->assertSame($readyPackage['plain_token'], $config['device_token'] ?? null);
            $this->assertStringStartsWith('lkdev_', (string) ($config['device_token'] ?? ''));

            $this->assertIsString($batRaw);
            $this->assertStringContainsString("\r\n", $batRaw);
            $this->assertStringContainsString('net session', $batRaw);
            $this->assertStringContainsString('-Verb RunAs', $batRaw);
            $this->assertStringContainsString('install-agent.ps1', $batRaw);

            $this->assertIsString($scriptRaw);
            $this->assertStringContainsString('LATEKAJE-Lab-Agent', $scriptRaw);
            $this->assertStringContainsString('LATEKAJE-Lab-Agent-Updater', $scriptRaw);
            $this->assertStringContainsString('apply-update.ps1', $scriptRaw);
            $this->assertStringContainsString('LATEKAJE-Agent-v*.exe', $scriptRaw);

            $this->assertIsString($readmeRaw);
            $this->assertStringContainsString($unit['item']->nomor_seri_atau_qr, $readmeRaw);
            $this->assertStringContainsString('PASANG-LATEKAJE.bat', $readmeRaw);

            $this->assertSame($validBinary, $exeRaw);
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
        }

        // Unduh kedua dengan key yang sama WAJIB gagal (410 Gone)
        $this->actingAs($admin)
            ->get($readyPackage['download_url'])
            ->assertStatus(410);
    }

    public function test_update_package_zip_contains_bat_and_ps1_without_config_json(): void
    {
        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff');

        $version = '1.1.0-upd'.random_int(10, 99);
        $validBinary = "\x4D\x5A\x90\x00UPDATE_PACKAGE_BINARY";
        $validExe = UploadedFile::fake()->createWithContent('LATEKAJE-Agent.exe', $validBinary);
        $release = DeviceAgentReleaseService::storeRelease($validExe, $version, 'Paket update test', $admin);
        $this->createdReleasePaths[] = $release['relative_path'];

        // Tab 3 menampilkan tombol Download Paket Update (.zip)
        $this->actingAs($staff)
            ->get('/admin/device-monitor?tab=settings')
            ->assertOk()
            ->assertSee('Download Paket Update (.zip)');

        $resp = $this->actingAs($staff)->get(route('files.agent.update-package'));
        $resp->assertOk();
        $resp->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('application/zip', (string) $resp->headers->get('Content-Type'));
        $cacheControl = (string) $resp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);

        $tmpZip = tempnam(sys_get_temp_dir(), 'lk_test_upd_');
        $this->assertNotFalse($tmpZip);
        file_put_contents($tmpZip, (string) $resp->getContent());

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tmpZip) === true);

            $this->assertFalse($zip->getFromName('config.json'));
            $this->assertSame($validBinary, $zip->getFromName('LATEKAJE-Agent.exe'));

            $batRaw = $zip->getFromName('PASANG-LATEKAJE.bat');
            $ps1Raw = $zip->getFromName('install-agent.ps1');
            $readmeRaw = $zip->getFromName('CARA-UPDATE.txt');

            $zip->close();

            $this->assertIsString($batRaw);
            $this->assertStringContainsString('install-agent.ps1', $batRaw);
            $this->assertIsString($ps1Raw);
            $this->assertStringContainsString('LATEKAJE-Lab-Agent-Updater', $ps1Raw);
            $this->assertIsString($readmeRaw);
            $this->assertStringContainsString('PASANG-LATEKAJE.bat', $readmeRaw);
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
        }
    }

    public function test_scan_lookup_shows_device_monitor_block_only_for_admin_and_staff(): void
    {
        $unit = $this->makePcUnit();
        $paired = DeviceAgentService::registerOrPair($unit['item']);
        $client = $paired['client'];

        $client->update([
            'hostname' => 'PC-LAB-TJKT-07',
            'hardware_alert' => 'Sisa ruang disk kritis (< 10%)',
            'last_seen_at' => now()->subMinutes(2),
        ]);

        // Buat 6 sesi (ScanLookup hanya menampilkan 5 terbaru)
        for ($i = 1; $i <= 6; $i++) {
            DeviceUsageSession::create([
                'session_uuid' => (string) Str::uuid(),
                'device_client_id' => $client->id,
                'asset_item_id' => $unit['item']->id,
                'borrower_code' => 'NIS00'.$i,
                'borrower_name' => 'Siswa Ke-'.$i,
                'borrower_group' => 'XI TJKT A',
                'tracking_level' => 2,
                'started_at' => now()->subMinutes(10 * (7 - $i)),
                'ended_at' => $i === 6 ? null : now()->subMinutes(10 * (7 - $i) - 5),
                'duration_minutes' => 5,
                'end_reason' => $i === 6 ? DeviceUsageSession::END_REASON_ACTIVE : DeviceUsageSession::END_REASON_NORMAL,
                'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
            ]);
        }

        // 1. Admin (KKK) & Staff (Toolman) melihat blok device_monitor + 5 sesi terakhir
        foreach (['admin', 'staff'] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user);

            $lw = Livewire::test(ScanLookup::class)
                ->call('lookupCode', $unit['item']->nomor_seri_atau_qr);

            $result = $lw->get('result');
            $this->assertIsArray($result['device_monitor'] ?? null);
            $this->assertCount(5, $result['device_monitor']['recent_sessions']);
            $this->assertSame('Siswa Ke-6', $result['device_monitor']['recent_sessions'][0]['borrower_name']);
            $this->assertSame('Sisa ruang disk kritis (< 10%)', $result['device_monitor']['hardware_alert']);
            $this->assertStringContainsString('/admin/device-monitor', (string) $result['device_monitor']['monitor_url']);
        }

        // 2. Peminjam (users) & Admin Prakerin (assistant) TIDAK melihat blok device_monitor
        foreach (['users', 'assistant'] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user);

            $lw = Livewire::test(ScanLookup::class)
                ->call('lookupCode', $unit['item']->nomor_seri_atau_qr);

            $result = $lw->get('result');
            $this->assertNull($result['device_monitor'] ?? null);
        }
    }

    public function test_per_device_unlock_mode_rbac_enable_and_clear(): void
    {
        $unit = $this->makePcUnit();
        $client = DeviceAgentService::registerOrPair($unit['item'])['client'];

        $staff = $this->makeUser('staff');
        $admin = $this->makeUser('admin');
        $assistant = $this->makeUser('assistant');
        $borrower = $this->makeUser('users');

        // 1. Toolman (staff) BOLEH mengaktifkan & mencabut Mode Khusus per-PC
        $untilStaff = now()->addHours(4)->format('Y-m-d\TH:i');
        $this->actingAs($staff);
        Livewire::test(DeviceMonitor::class)
            ->call('openUnlockModal', $client->id)
            ->set('unlockMode', DeviceClient::UNLOCK_MODE_ASSIGNED)
            ->set('unlockBorrowerName', 'Pak Guru Rapat')
            ->set('unlockBorrowerGroup', 'GURU')
            ->set('unlockNote', 'Presentasi kurikulum')
            ->set('unlockUntil', $untilStaff)
            ->call('saveDeviceUnlock')
            ->assertHasNoErrors();

        $client->refresh();
        $this->assertTrue($client->isUnlockActive());
        $this->assertSame(DeviceClient::UNLOCK_MODE_ASSIGNED, $client->unlock_mode);
        $this->assertSame('Pak Guru Rapat', $client->unlock_borrower_name);

        // Badge muncul di Tab 1
        $this->actingAs($staff)
            ->get('/admin/device-monitor')
            ->assertOk()
            ->assertSee('Dipinjam: Pak Guru Rapat');

        // Cabut Mode Khusus oleh Toolman
        Livewire::test(DeviceMonitor::class)
            ->call('openUnlockModal', $client->id)
            ->call('clearDeviceUnlock')
            ->assertHasNoErrors();

        $client->refresh();
        $this->assertFalse($client->isUnlockActive());
        $this->assertNull($client->unlock_mode);

        // 2. KKK (admin) juga BOLEH mengaktifkan Mode Khusus (event)
        $untilAdmin = now()->addHours(6)->format('Y-m-d\TH:i');
        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->call('openUnlockModal', $client->id)
            ->set('unlockMode', DeviceClient::UNLOCK_MODE_EVENT)
            ->set('unlockBorrowerName', 'Ujian TKA Sesi 1')
            ->set('unlockBorrowerGroup', 'AGENDA UMUM')
            ->set('unlockUntil', $untilAdmin)
            ->call('saveDeviceUnlock')
            ->assertHasNoErrors();

        $client->refresh();
        $this->assertTrue($client->isUnlockActive());
        $this->assertSame(DeviceClient::UNLOCK_MODE_EVENT, $client->unlock_mode);

        // 3. Admin Prakerin (assistant) & Peminjam (users) DITOLAK 403
        foreach ([$assistant, $borrower] as $deniedUser) {
            $this->actingAs($deniedUser);
            Livewire::test(DeviceMonitor::class)
                ->assertForbidden();
        }
    }

    public function test_room_bulk_unlock_only_affects_active_devices_in_selected_location(): void
    {
        $locA = Location::firstOrCreate(['key' => 'lab_tjkt'], ['label' => 'Lab TJKT']);
        $locB = Location::firstOrCreate(['key' => 'lab_kkpi'], ['label' => 'Lab KKPI']);

        $makeUnitAt = function (Location $loc, bool $isActive = true): DeviceClient {
            $suffix = strtoupper(Str::random(6));
            $asset = Asset::create([
                'kode_aset' => 'TJKT-PC-RM'.$suffix,
                'nama_alat' => 'PC Room '.$suffix,
                'jenis' => 'Komputer',
                'tracking_mode' => Asset::MODE_SERIALIZED,
                'stok' => 1,
            ]);
            $item = AssetItem::create([
                'asset_id' => $asset->id,
                'location_id' => $loc->id,
                'nomor_seri_atau_qr' => 'TJKT-PC-'.random_int(10000, 99999).$suffix,
                'kondisi' => 'baik',
                'status' => AssetItem::STATUS_INSTALLED,
            ]);
            $client = DeviceAgentService::registerOrPair($item)['client'];
            if (! $isActive) {
                $client->update(['is_active' => false]);
            }

            return $client->fresh();
        };

        $clientA1 = $makeUnitAt($locA, true);
        $clientA2 = $makeUnitAt($locA, true);
        $clientAInactive = $makeUnitAt($locA, false);
        $clientB1 = $makeUnitAt($locB, true);

        $staff = $this->makeUser('staff');
        $until = now()->addHours(8)->format('Y-m-d\TH:i');

        // 1. Aktifkan massal untuk Lab TJKT saja
        $this->actingAs($staff);
        Livewire::test(DeviceMonitor::class)
            ->call('openRoomUnlockModal')
            ->set('roomUnlockLocationId', (string) $locA->id)
            ->set('roomUnlockMode', DeviceClient::UNLOCK_MODE_EVENT)
            ->set('roomUnlockBorrowerName', 'TKA Gelombang 1')
            ->set('roomUnlockBorrowerGroup', 'AGENDA UMUM')
            ->set('roomUnlockNote', 'Lab TJKT')
            ->set('roomUnlockUntil', $until)
            ->call('saveRoomUnlock')
            ->assertHasNoErrors();

        $clientA1->refresh();
        $clientA2->refresh();
        $clientAInactive->refresh();
        $clientB1->refresh();

        $this->assertTrue($clientA1->isUnlockActive());
        $this->assertSame('TKA Gelombang 1', $clientA1->unlock_borrower_name);
        $this->assertTrue($clientA2->isUnlockActive());
        $this->assertSame('TKA Gelombang 1', $clientA2->unlock_borrower_name);

        // PC nonaktif di Lab TJKT & PC di Lab KKPI tidak tersentuh
        $this->assertFalse($clientAInactive->isUnlockActive());
        $this->assertNull($clientAInactive->unlock_mode);
        $this->assertFalse($clientB1->isUnlockActive());
        $this->assertNull($clientB1->unlock_mode);

        // Set unlock di Lab KKPI agar kita bisa verifikasi cabut massal Lab TJKT tidak menyentuh Lab KKPI
        $clientB1->update([
            'unlock_mode' => DeviceClient::UNLOCK_MODE_ASSIGNED,
            'unlock_borrower_name' => 'Pengguna KKPI',
            'unlock_until' => now()->addHours(3),
        ]);

        // 2. Cabut massal Lab TJKT
        Livewire::test(DeviceMonitor::class)
            ->call('openRoomUnlockModal')
            ->set('roomUnlockLocationId', (string) $locA->id)
            ->call('clearRoomUnlock')
            ->assertHasNoErrors();

        $clientA1->refresh();
        $clientA2->refresh();
        $clientB1->refresh();

        $this->assertFalse($clientA1->isUnlockActive());
        $this->assertNull($clientA1->unlock_mode);
        $this->assertFalse($clientA2->isUnlockActive());
        $this->assertNull($clientA2->unlock_mode);

        // Lab KKPI tetap utuh
        $this->assertTrue($clientB1->isUnlockActive());
        $this->assertSame('Pengguna KKPI', $clientB1->unlock_borrower_name);
    }

    public function test_session_history_delete_is_locked_by_default_and_hides_ui_controls(): void
    {
        $unit = $this->makePcUnit();
        $client = DeviceAgentService::registerOrPair($unit['item'])['client'];

        Setting::set('agent_session_delete_until', '');
        Setting::set('agent_session_delete_unlocked_by', '');

        $session = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $client->id,
            'asset_item_id' => $unit['item']->id,
            'borrower_code' => 'NIS901',
            'borrower_name' => 'Siswa Terkunci',
            'borrower_group' => 'XII TJKT A',
            'tracking_level' => 1,
            'started_at' => now()->subMinutes(30),
            'ended_at' => now()->subMinutes(5),
            'duration_minutes' => 25,
            'end_reason' => DeviceUsageSession::END_REASON_NORMAL,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        foreach (['superadmin', 'admin'] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user);

            Livewire::test(DeviceMonitor::class)
                ->call('setTab', DeviceMonitor::TAB_SESSIONS)
                ->assertDontSee('Mode Hapus Riwayat Aktif')
                ->assertDontSee('Hapus Terpilih')
                ->assertDontSee('selectAllSessionsOnPage')
                ->assertDontSee('deleteSession('.$session->id.')', false);

            Livewire::test(DeviceMonitor::class)
                ->call('deleteSession', $session->id)
                ->assertForbidden();

            Livewire::test(DeviceMonitor::class)
                ->set('selectedSessionIds', [(string) $session->id])
                ->call('deleteSelectedSessions')
                ->assertForbidden();
        }

        $this->assertDatabaseHas('device_usage_sessions', ['id' => $session->id]);
    }

    public function test_session_history_delete_unlock_single_bulk_lock_and_expiry_flow(): void
    {
        $unit = $this->makePcUnit();
        $client = DeviceAgentService::registerOrPair($unit['item'])['client'];

        $makeSession = function (string $name) use ($client, $unit): DeviceUsageSession {
            return DeviceUsageSession::create([
                'session_uuid' => (string) Str::uuid(),
                'device_client_id' => $client->id,
                'asset_item_id' => $unit['item']->id,
                'borrower_code' => 'NIS'.random_int(100, 999),
                'borrower_name' => $name,
                'borrower_group' => 'XI TJKT B',
                'tracking_level' => 1,
                'started_at' => now()->subMinutes(40),
                'ended_at' => now()->subMinutes(10),
                'duration_minutes' => 30,
                'end_reason' => DeviceUsageSession::END_REASON_NORMAL,
                'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
            ]);
        };

        $s1 = $makeSession('Siswa Hapus Satu');
        $s2 = $makeSession('Siswa Bulk A');
        $s3 = $makeSession('Siswa Bulk B');
        $sKeep = $makeSession('Siswa Tetap Utuh');

        $admin = $this->makeUser('admin');
        $superadmin = $this->makeUser('superadmin');

        // 1. Durasi tidak valid ditolak 422
        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->call('unlockSessionDelete', 30)
            ->assertStatus(422);

        // 2. KKK membuka akses 15 menit & melihat kontrol hapus di Tab 2 + status terbuka di Tab 3
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SETTINGS)
            ->assertSee('Akses Hapus Riwayat Sesi Pemakaian')
            ->assertSee('Terkunci (Default')
            ->call('unlockSessionDelete', 15)
            ->assertHasNoErrors()
            ->assertSee('Terbuka s/d');

        $this->assertTrue(DeviceAgentReleaseService::isSessionDeleteUnlocked());
        $this->assertSame($admin->name, DeviceAgentReleaseService::sessionDeleteUnlockedBy());
        $this->assertTrue(
            ActivityLog::query()->where('action', 'device_sessions.delete_unlocked')->exists()
        );

        // 3. Hapus 1 baris oleh KKK
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SESSIONS)
            ->assertSee('Mode Hapus Riwayat Aktif')
            ->assertSee('deleteSession('.$s1->id.')', false)
            ->call('deleteSession', $s1->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('device_usage_sessions', ['id' => $s1->id]);
        $this->assertTrue(
            ActivityLog::query()->where('action', 'device_sessions.deleted')->exists()
        );

        // 4. Hapus massal terpilih oleh Super Admin (hanya s2 & s3, sKeep tetap utuh)
        $this->actingAs($superadmin);
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SESSIONS)
            ->set('selectedSessionIds', [(string) $s2->id, (string) $s3->id])
            ->call('deleteSelectedSessions')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('device_usage_sessions', ['id' => $s2->id]);
        $this->assertDatabaseMissing('device_usage_sessions', ['id' => $s3->id]);
        $this->assertDatabaseHas('device_usage_sessions', ['id' => $sKeep->id]);
        $this->assertTrue(
            ActivityLog::query()->where('action', 'device_sessions.bulk_deleted')->exists()
        );

        // 5. Kunci kembali -> deleteSession & deleteSelectedSessions kembali 403
        Livewire::test(DeviceMonitor::class)
            ->call('lockSessionDelete')
            ->assertHasNoErrors();

        $this->assertFalse(DeviceAgentReleaseService::isSessionDeleteUnlocked());
        $this->assertTrue(
            ActivityLog::query()->where('action', 'device_sessions.delete_locked')->exists()
        );

        Livewire::test(DeviceMonitor::class)
            ->call('deleteSession', $sKeep->id)
            ->assertForbidden();

        Livewire::test(DeviceMonitor::class)
            ->set('selectedSessionIds', [(string) $sKeep->id])
            ->call('deleteSelectedSessions')
            ->assertForbidden();

        // 6. Timer sudah kadaluarsa (expired) -> kembali terkunci & 403
        Setting::set('agent_session_delete_until', now()->subMinute()->toIso8601String());
        Setting::set('agent_session_delete_unlocked_by', $admin->name);
        $this->assertFalse(DeviceAgentReleaseService::isSessionDeleteUnlocked());
        $this->assertSame('', DeviceAgentReleaseService::sessionDeleteUnlockedBy());

        Livewire::test(DeviceMonitor::class)
            ->call('deleteSession', $sKeep->id)
            ->assertForbidden();

        $this->assertDatabaseHas('device_usage_sessions', ['id' => $sKeep->id]);
    }

    public function test_session_history_delete_rbac_denies_staff_assistant_and_users_even_when_unlocked(): void
    {
        $unit = $this->makePcUnit();
        $client = DeviceAgentService::registerOrPair($unit['item'])['client'];

        $session = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $client->id,
            'asset_item_id' => $unit['item']->id,
            'borrower_code' => 'NIS999',
            'borrower_name' => 'Siswa Dilindungi',
            'borrower_group' => 'X TJKT A',
            'tracking_level' => 1,
            'started_at' => now()->subMinutes(20),
            'ended_at' => now()->subMinutes(5),
            'duration_minutes' => 15,
            'end_reason' => DeviceUsageSession::END_REASON_NORMAL,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        // KKK membuka akses hapus sementara
        $admin = $this->makeUser('admin');
        DeviceAgentReleaseService::unlockSessionDelete(15, $admin);
        $this->assertTrue(DeviceAgentReleaseService::isSessionDeleteUnlocked());

        // Toolman (staff) tetap TIDAK bisa melihat kontrol hapus maupun memanggil aksi sensitif
        $staff = $this->makeUser('staff');
        $this->actingAs($staff);

        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SESSIONS)
            ->assertDontSee('Mode Hapus Riwayat Aktif')
            ->assertDontSee('Hapus Terpilih')
            ->assertDontSee('deleteSession('.$session->id.')', false);

        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SETTINGS)
            ->assertDontSee('Akses Hapus Riwayat Sesi Pemakaian');

        foreach (['unlockSessionDelete', 'lockSessionDelete', 'deleteSession', 'deleteSelectedSessions'] as $method) {
            $call = Livewire::test(DeviceMonitor::class);
            if (in_array($method, ['unlockSessionDelete'], true)) {
                $call->call($method, 15)->assertForbidden();
            } elseif ($method === 'deleteSession') {
                $call->call($method, $session->id)->assertForbidden();
            } else {
                $call->call($method)->assertForbidden();
            }
        }

        // Admin Prakerin (assistant) & Peminjam (users) ditolak total 403
        foreach (['assistant', 'users'] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user);

            $this->assertFalse(DeviceAgentReleaseService::canDeleteSessions($user));
            Livewire::test(DeviceMonitor::class)->assertForbidden();
        }

        $this->assertDatabaseHas('device_usage_sessions', ['id' => $session->id]);
    }

    public function test_dual_auth_mode_global_and_per_device_override_rbac(): void
    {
        $unit = $this->makePcUnit();
        $client = DeviceAgentService::registerOrPair($unit['item'])['client'];

        $admin = $this->makeUser('admin');
        $superadmin = $this->makeUser('superadmin');
        $staff = $this->makeUser('staff');
        $assistant = $this->makeUser('assistant');
        $borrower = $this->makeUser('users');

        // 1. KKK (admin) dapat mengubah agent_auth_mode global ke password
        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SETTINGS)
            ->assertSee('Mode Login Agent')
            ->set('settingAuthMode', DeviceClient::AUTH_MODE_PASSWORD)
            ->call('saveGlobalSettings')
            ->assertHasNoErrors();

        $this->assertSame(DeviceClient::AUTH_MODE_PASSWORD, (string) Setting::get('agent_auth_mode'));
        $this->assertSame(DeviceClient::AUTH_MODE_PASSWORD, $client->fresh()->effectiveAuthMode());

        // 2. Super Admin dapat mengatur override per-PC ke nis_only (override menang atas global)
        $this->actingAs($superadmin);
        Livewire::test(DeviceMonitor::class)
            ->call('openEditOverrideModal', $client->id)
            ->set('editAuthModeOverride', DeviceClient::AUTH_MODE_NIS_ONLY)
            ->call('saveDeviceOverride')
            ->assertHasNoErrors();

        $client->refresh();
        $this->assertSame(DeviceClient::AUTH_MODE_NIS_ONLY, $client->auth_mode_override);
        $this->assertSame(DeviceClient::AUTH_MODE_NIS_ONLY, $client->effectiveAuthMode());

        // Badge Mode Cepat (Override) tampil di Tab 1
        $this->actingAs($superadmin)
            ->get('/admin/device-monitor')
            ->assertOk()
            ->assertSee('Mode Cepat (Override)');

        // 3. Toolman (staff) ditolak 403 saat mencoba ubah global settings atau override per-PC
        $this->actingAs($staff);
        Livewire::test(DeviceMonitor::class)
            ->set('settingAuthMode', DeviceClient::AUTH_MODE_NIS_ONLY)
            ->call('saveGlobalSettings')
            ->assertForbidden();

        Livewire::test(DeviceMonitor::class)
            ->call('openEditOverrideModal', $client->id)
            ->assertForbidden();

        Livewire::test(DeviceMonitor::class)
            ->set('editClientId', $client->id)
            ->set('editAuthModeOverride', DeviceClient::AUTH_MODE_PASSWORD)
            ->call('saveDeviceOverride')
            ->assertForbidden();

        // 4. Assistant & Users ditolak 403 akses DeviceMonitor
        foreach ([$assistant, $borrower] as $denied) {
            $this->actingAs($denied);
            Livewire::test(DeviceMonitor::class)->assertForbidden();
        }
    }

    public function test_v140_live_updater_and_install_scripts_contain_live_mode_and_anti_tamper(): void
    {
        $applyScript = DeviceAgentReleaseService::generateApplyUpdateScript();
        $this->assertStringContainsString('[switch]$LiveMode', $applyScript);
        $this->assertStringContainsString('apply-now.flag', $applyScript);
        $this->assertStringContainsString('/api/device/bootstrap', $applyScript);
        $this->assertStringContainsString('Start-ScheduledTask', $applyScript);
        $this->assertStringContainsString('Get-FileHash', $applyScript);

        $installScript = DeviceAgentReleaseService::generateInstallScript();
        $this->assertStringContainsString('LATEKAJE-Lab-Agent-Updater', $installScript);
        $this->assertStringContainsString('LATEKAJE-Lab-Agent-LiveUpdater', $installScript);
        $this->assertStringContainsString('-LiveMode', $installScript);
        $this->assertStringContainsString('apply-now.flag', $installScript);
        $this->assertStringContainsString('New-TimeSpan -Minutes 2', $installScript);
        $this->assertStringContainsString('HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Run', $installScript);
    }

    public function test_device_monitor_tab1_distinguishes_3_realtime_states_and_never_marks_offline_pc_as_active(): void
    {
        $admin = $this->makeUser('admin');

        // 1. PC Aktif: online (last_seen <= 60 detik, mis. 30 detik lalu) + sesi active
        $unitActive = $this->makePcUnit();
        $clientActive = DeviceAgentService::registerOrPair($unitActive['item'])['client'];
        $clientActive->update(['last_seen_at' => now()->subSeconds(30)]);
        DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $clientActive->id,
            'asset_item_id' => $unitActive['item']->id,
            'borrower_name' => 'Siswa Aktif',
            'tracking_level' => 2,
            'started_at' => now()->subMinutes(10),
            'ended_at' => null,
            'duration_minutes' => 10,
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        // 2. PC Standby: online (last_seen <= 60 detik, mis. 45 detik lalu) tanpa sesi active
        $unitStandby = $this->makePcUnit();
        $clientStandby = DeviceAgentService::registerOrPair($unitStandby['item'])['client'];
        $clientStandby->update(['last_seen_at' => now()->subSeconds(45)]);

        // 3. PC Offline: last_seen > 60 detik (mis. 75 detik lalu) meskipun ada sesi active nyangkut
        $unitOffline = $this->makePcUnit();
        $clientOffline = DeviceAgentService::registerOrPair($unitOffline['item'])['client'];
        $clientOffline->update(['last_seen_at' => now()->subSeconds(75)]);
        DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $clientOffline->id,
            'asset_item_id' => $unitOffline['item']->id,
            'borrower_name' => 'Siswa Nyangkut Offline',
            'tracking_level' => 2,
            'started_at' => now()->subMinutes(30),
            'ended_at' => null,
            'duration_minutes' => 20,
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $this->actingAs($admin);
        $lw = Livewire::test(DeviceMonitor::class)
            ->assertSee('wire:poll.15s.visible', false)
            ->assertSee('Auto-refresh 15 dtk')
            ->assertSee('Aktif Dipakai')
            ->assertSee('Standby (Layar Kunci)')
            ->assertSee('Offline / Mati');

        $viewData = $lw->viewData('activeClientIds');
        $standbyIds = $lw->viewData('standbyClientIds');

        $this->assertContains((int) $clientActive->id, $viewData);
        $this->assertNotContains((int) $clientStandby->id, $viewData);
        $this->assertNotContains((int) $clientOffline->id, $viewData);

        $this->assertContains((int) $clientStandby->id, $standbyIds);
        $this->assertNotContains((int) $clientActive->id, $standbyIds);
        $this->assertNotContains((int) $clientOffline->id, $standbyIds);

        // Saat modal terbuka di Tab 1, polling Livewire harus dijeda
        $lw->call('openRegisterModal')
            ->assertDontSee('wire:poll.15s.visible', false)
            ->assertSee('Auto-refresh dijeda');
    }

    public function test_tamper_badge_in_tab1_and_tamper_wa_settings_in_tab3(): void
    {
        $admin = $this->makeUser('admin');

        $unitRecent = $this->makePcUnit();
        $clientRecent = DeviceAgentService::registerOrPair($unitRecent['item'])['client'];

        $unitOld = $this->makePcUnit();
        $clientOld = DeviceAgentService::registerOrPair($unitOld['item'])['client'];

        // Kejadian tamper 10 menit lalu -> HARUS muncul badge di Tab 1
        ActivityLog::create([
            'user_id' => null,
            'action' => 'device_agent.tamper_detected',
            'subject_type' => 'DeviceClient',
            'subject_id' => $clientRecent->id,
            'description' => 'Anti-Tamper test recent',
            'properties' => [
                'device_client_id' => $clientRecent->id,
                'event' => 'process_killed',
                'last_borrower_name' => 'Rizky XI TJKT A',
                'detected_at' => now()->subMinutes(10)->toIso8601String(),
                'revived' => true,
            ],
            'created_at' => now()->subMinutes(10),
        ]);

        // Kejadian tamper 30 jam lalu -> TIDAK boleh muncul badge di Tab 1
        ActivityLog::create([
            'user_id' => null,
            'action' => 'device_agent.tamper_detected',
            'subject_type' => 'DeviceClient',
            'subject_id' => $clientOld->id,
            'description' => 'Anti-Tamper test old',
            'properties' => [
                'device_client_id' => $clientOld->id,
                'event' => 'process_killed',
                'last_borrower_name' => 'Siswa Lama 30 Jam',
                'detected_at' => now()->subHours(30)->toIso8601String(),
                'revived' => true,
            ],
            'created_at' => now()->subHours(30),
        ]);

        $this->actingAs($admin);

        Livewire::test(DeviceMonitor::class)
            ->assertSee('Sempat Dimatikan')
            ->assertSee('Rizky XI TJKT A')
            ->assertDontSee('Siswa Lama 30 Jam');

        // Tab 3: simpan pengaturan anti-tamper WA
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SETTINGS)
            ->assertSee('Kirim Alert WhatsApp Otomatis Jika Agent Dimatikan Paksa (Anti-Tamper)')
            ->set('settingTamperWaEnabled', false)
            ->set('settingTamperWaTarget', '120363999888@g.us')
            ->call('saveGlobalSettings')
            ->assertHasNoErrors();

        $this->assertFalse(Setting::boolean('agent_tamper_wa_enabled'));
        $this->assertSame('120363999888@g.us', (string) Setting::get('agent_tamper_wa_target'));

        // Muat ulang komponen -> nilai tersimpan dimuat kembali dengan akurat
        Livewire::test(DeviceMonitor::class)
            ->assertSet('settingTamperWaEnabled', false)
            ->assertSet('settingTamperWaTarget', '120363999888@g.us');
    }

    public function test_v144_watchdog_and_apply_update_scripts_contain_service_and_lock_handling(): void
    {
        $applyScript = DeviceAgentReleaseService::generateApplyUpdateScript();
        $this->assertStringContainsString('LATEKAJEWatchdog', $applyScript);
        $this->assertStringContainsString('Stop-Service', $applyScript);
        $this->assertStringContainsString('Start-Service', $applyScript);
        $this->assertStringContainsString('updating.flag', $applyScript);

        $installScript = DeviceAgentReleaseService::generateInstallScript();
        $this->assertStringContainsString('LATEKAJEWatchdog', $installScript);
        $this->assertStringContainsString('Stop-Service', $installScript);
        $this->assertStringContainsString('Start-Service', $installScript);
        $this->assertStringContainsString('updating.flag', $installScript);
        $this->assertStringContainsString('--watchdog', $installScript);
        $this->assertStringContainsString('sc.exe create', $installScript);
        $this->assertStringContainsString('sc.exe config', $installScript);
        $this->assertStringContainsString('sc.exe failure', $installScript);

        $batchLauncher = DeviceAgentReleaseService::generateBatchLauncher();

        // Pastikan seluruh script yang dikirim ke Windows 10/11 100% pure ASCII
        // agar kebal bug encoding UTF-8 tanpa BOM vs CP1252 di PowerShell 5.1.
        $this->assertSame(0, preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $installScript));
        $this->assertSame(0, preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $applyScript));
        $this->assertSame(0, preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $batchLauncher));
    }

    public function test_dismiss_tamper_alert_is_append_only_reappears_on_new_tamper_and_enforces_rbac(): void
    {
        $unit = $this->makePcUnit();
        $client = DeviceAgentService::registerOrPair($unit['item'])['client'];

        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff');
        $assistant = $this->makeUser('assistant');
        $borrower = $this->makeUser('users');

        // 1. Kejadian tamper 10 menit lalu -> badge & tombol Bersihkan Alert tampil di Tab 1
        $originalTamper = ActivityLog::create([
            'user_id' => null,
            'action' => 'device_agent.tamper_detected',
            'subject_type' => 'DeviceClient',
            'subject_id' => $client->id,
            'description' => 'Anti-Tamper awal',
            'properties' => [
                'device_client_id' => $client->id,
                'event' => 'process_killed',
                'last_borrower_name' => 'Budi XII TJKT A',
                'detected_at' => now()->subMinutes(10)->toIso8601String(),
                'revived' => true,
            ],
            'created_at' => now()->subMinutes(10),
        ]);

        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->assertSee('Sempat Dimatikan')
            ->assertSee('Budi XII TJKT A')
            ->assertSee('Bersihkan Alert')
            ->call('dismissTamperAlert', $client->id)
            ->assertHasNoErrors()
            ->assertDontSee('Sempat Dimatikan')
            ->assertDontSee('Budi XII TJKT A')
            ->assertDontSee('Bersihkan Alert');

        // Pastikan append-only: log asli tetap utuh & log dismiss baru tercatat
        $this->assertDatabaseHas('activity_logs', [
            'id' => $originalTamper->id,
            'action' => 'device_agent.tamper_detected',
            'subject_id' => $client->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'device_agent.tamper_alert_dismissed',
            'subject_type' => 'DeviceClient',
            'subject_id' => $client->id,
        ]);

        // 2. Jika muncul kejadian tamper BARU setelah dismiss -> badge otomatis muncul lagi
        $newTamper = ActivityLog::create([
            'user_id' => null,
            'action' => 'device_agent.tamper_detected',
            'subject_type' => 'DeviceClient',
            'subject_id' => $client->id,
            'description' => 'Anti-Tamper susulan',
            'properties' => [
                'device_client_id' => $client->id,
                'event' => 'process_killed',
                'last_borrower_name' => 'Siti XI TJKT B',
                'detected_at' => now()->toIso8601String(),
                'revived' => true,
            ],
            'created_at' => now(),
        ]);

        // 3. Toolman (staff) juga BOLEH melihat & membersihkan alert baru tersebut
        $this->actingAs($staff);
        Livewire::test(DeviceMonitor::class)
            ->assertSee('Sempat Dimatikan')
            ->assertSee('Siti XI TJKT B')
            ->call('dismissTamperAlert', $client->id)
            ->assertHasNoErrors()
            ->assertDontSee('Siti XI TJKT B')
            ->assertDontSee('Sempat Dimatikan');

        $this->assertDatabaseHas('activity_logs', ['id' => $newTamper->id]);
        $this->assertSame(
            2,
            ActivityLog::query()
                ->where('action', 'device_agent.tamper_alert_dismissed')
                ->where('subject_id', $client->id)
                ->count()
        );

        // 4. Role assistant & users ditolak 403
        foreach ([$assistant, $borrower] as $deniedUser) {
            $this->actingAs($deniedUser);
            Livewire::test(DeviceMonitor::class)->assertForbidden();
        }
    }

    public function test_release_upload_is_api_only_in_tab3_and_delete_release_remains_functional(): void
    {
        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff');

        $version = '1.9.9-apionly'.random_int(10, 99);
        $validBinary = "\x4D\x5A\x90\x00API_ONLY_RELEASE_TEST";
        $validExe = UploadedFile::fake()->createWithContent('LATEKAJE-Agent.exe', $validBinary);
        $release = DeviceAgentReleaseService::storeRelease($validExe, $version, 'Rilis uji API-only', $admin);
        $this->createdReleasePaths[] = $release['relative_path'];

        // Tab 3 untuk KKK (admin): tidak menampilkan form upload / releaseFile / wire:submit="uploadRelease"
        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SETTINGS)
            ->assertDontSee('wire:submit="uploadRelease"', false)
            ->assertDontSee('releaseFile', false)
            ->assertSee('POST /api/v1/agent/releases', false)
            ->assertSee('releases:upload', false)
            ->assertSee('Hapus Rilis Aktif');

        // Toolman (staff) tetap ditolak 403 memanggil deleteRelease
        $this->actingAs($staff);
        Livewire::test(DeviceMonitor::class)
            ->call('deleteRelease')
            ->assertForbidden();

        $this->assertNotNull(DeviceAgentReleaseService::currentRelease());

        // KKK (admin) dapat menghapus rilis aktif via tombol deleteRelease
        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->call('deleteRelease')
            ->assertHasNoErrors();

        $this->assertNull(DeviceAgentReleaseService::currentRelease());
        $this->assertFalse(Storage::disk('local')->exists($release['relative_path']));
    }

    public function test_tab2_sessions_custom_pagination_renders_cleanly_and_navigates_pages(): void
    {
        $admin = $this->makeUser('admin');
        $unit = $this->makePcUnit();
        $client = DeviceAgentService::registerOrPair($unit['item'])['client'];

        // Pastikan terjemahan pagination bahasa Indonesia tersedia
        $this->assertSame('&laquo; Sebelumnya', trans('pagination.previous', [], 'id'));
        $this->assertSame('Berikutnya &raquo;', trans('pagination.next', [], 'id'));

        // Buat 18 sesi (lebih dari batas 15/halaman -> 2 halaman)
        for ($i = 1; $i <= 18; $i++) {
            DeviceUsageSession::create([
                'session_uuid' => (string) Str::uuid(),
                'device_client_id' => $client->id,
                'asset_item_id' => $unit['item']->id,
                'borrower_code' => sprintf('NIS%04d', $i),
                'borrower_name' => sprintf('Siswa Paginasi %02d', $i),
                'borrower_group' => 'XI TJKT A',
                'tracking_level' => 1,
                'started_at' => now()->subMinutes(100 - $i),
                'ended_at' => now()->subMinutes(95 - $i),
                'duration_minutes' => 5,
                'end_reason' => DeviceUsageSession::END_REASON_NORMAL,
                'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
            ]);
        }

        $this->actingAs($admin);

        // Halaman 1 (diurutkan terbaru dulu: sesi 18..04)
        $lw = Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SESSIONS)
            ->set('sessionDeviceClientId', (string) $client->id)
            ->assertDontSee('pagination.previous')
            ->assertDontSee('pagination.next')
            ->assertDontSee('<svg', false)
            ->assertSee('Menampilkan 1–15 dari 18 sesi')
            ->assertSee('Sebelumnya')
            ->assertSee('Berikutnya')
            ->assertSee('Siswa Paginasi 18')
            ->assertDontSee('Siswa Paginasi 01');

        // Pindah ke halaman 2 via nextPage('sessionsPage')
        $lw->call('nextPage', 'sessionsPage')
            ->assertSee('Menampilkan 16–18 dari 18 sesi')
            ->assertSee('Siswa Paginasi 01')
            ->assertSee('Siswa Paginasi 03')
            ->assertDontSee('Siswa Paginasi 18');

        // Kembali ke halaman 1 via gotoPage(1, 'sessionsPage')
        $lw->call('gotoPage', 1, 'sessionsPage')
            ->assertSee('Menampilkan 1–15 dari 18 sesi')
            ->assertSee('Siswa Paginasi 18')
            ->assertDontSee('Siswa Paginasi 01');
    }
}
