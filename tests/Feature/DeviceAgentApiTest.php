<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\DamageTicket;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Location;
use App\Models\Member;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceAgentReleaseService;
use App\Services\DeviceAgentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeviceAgentApiTest extends TestCase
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

    /**
     * @return array{location: Location, asset: Asset, item: AssetItem, client: DeviceClient, token: string}
     */
    private function createPairedDevice(
        ?int $levelOverride = null,
        ?bool $ddmmOverride = null,
        string $status = AssetItem::STATUS_INSTALLED,
    ): array {
        $location = Location::firstOrCreate(
            ['key' => 'lab_tjkt'],
            ['label' => 'Lab TJKT']
        );

        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-PC-T'.$suffix,
            'nama_alat' => 'PC Praktik Lab '.$suffix,
            'jenis' => 'Komputer',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);

        $item = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-PC-'.random_int(10000, 99999).$suffix,
            'kondisi' => 'baik',
            'status' => $status,
        ]);

        $paired = DeviceAgentService::registerOrPair($item, $levelOverride, $ddmmOverride);

        return [
            'location' => $location,
            'asset' => $asset,
            'item' => $item,
            'client' => $paired['client'],
            'token' => $paired['plain_token'],
        ];
    }

    public function test_auth_rejects_missing_wrong_invalid_inactive_and_retired_tokens(): void
    {
        $paired = $this->createPairedDevice();

        // 1. Tanpa token
        $this->getJson('/api/device/bootstrap')->assertStatus(401);

        // 2. Format token invalid (tanpa awalan lkdev_)
        $this->withToken('invalid_prefix_token_123')
            ->getJson('/api/device/bootstrap')
            ->assertStatus(401);

        // 3. Token salah dengan prefix valid
        $this->withToken('lkdev_'.str_repeat('a', 64))
            ->getJson('/api/device/bootstrap')
            ->assertStatus(401);

        // 4. Device nonaktif (is_active = false)
        $paired['client']->update(['is_active' => false]);
        $this->withToken($paired['token'])
            ->getJson('/api/device/bootstrap')
            ->assertStatus(401);

        // 5. Unit berstatus afkir
        $paired['client']->update(['is_active' => true]);
        $paired['item']->update(['status' => AssetItem::STATUS_RETIRED]);
        $this->withToken($paired['token'])
            ->getJson('/api/device/bootstrap')
            ->assertStatus(401);

        // 6. Tidak bisa registerOrPair unit afkir
        $this->expectException(ValidationException::class);
        DeviceAgentService::registerOrPair($paired['item']->fresh());
    }

    public function test_bootstrap_returns_global_policy_and_per_device_overrides(): void
    {
        Setting::set('agent_default_level', '2');
        Setting::set('agent_require_ddmm', '0');
        Setting::set('agent_popup_required', '1');
        Setting::set('agent_sync_interval_sec', '180');
        Setting::set('agent_technician_pin_hash', 'sha256:techpinhash-encrypted-test');

        $globalDevice = $this->createPairedDevice();

        $this->withToken($globalDevice['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('device.asset_qr', $globalDevice['item']->nomor_seri_atau_qr)
            ->assertJsonPath('device.asset_name', $globalDevice['asset']->nama_alat)
            ->assertJsonPath('device.location', $globalDevice['location']->label)
            ->assertJsonPath('policy.tracking_level', 2)
            ->assertJsonPath('policy.require_ddmm', false)
            ->assertJsonPath('policy.popup_required', true)
            ->assertJsonPath('policy.sync_interval_sec', 180)
            ->assertJsonPath('policy.technician_pin_hash', 'sha256:techpinhash-encrypted-test')
            ->assertJsonPath('policy.device_salt', $globalDevice['client']->device_salt);

        // Override per-PC: Level 3 & require_ddmm = true
        $overrideDevice = $this->createPairedDevice(
            levelOverride: DeviceClient::LEVEL_TIMELINE_DOMAIN,
            ddmmOverride: true,
        );

        $this->withToken($overrideDevice['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('policy.tracking_level', 3)
            ->assertJsonPath('policy.require_ddmm', true);

        // Pastikan setting PIN teknisi tersimpan terenkripsi di database
        $rawPin = Setting::where('key', 'agent_technician_pin_hash')->value('value');
        $this->assertIsString($rawPin);
        $this->assertStringStartsWith('enc::', $rawPin);
    }

    public function test_directory_omits_sensitive_fields_and_supports_etag_and_ddmm_verify_hash(): void
    {
        $studentCode = 'NIS'.random_int(100000, 999999);
        $member = Member::create([
            'code' => $studentCode,
            'name' => 'Siswa Uji Agent',
            'group' => 'XI TJKT A',
            'member_type' => Member::TYPE_STUDENT,
            'birth_date' => '2009-08-17',
            'aktif' => true,
        ]);

        Setting::set('agent_require_ddmm', '0');
        $device = $this->createPairedDevice();

        // 1. Saat require_ddmm = false: tidak ada birth_date, email, maupun verify_hash
        $resp = $this->withToken($device['token'])
            ->getJson('/api/device/directory')
            ->assertOk()
            ->assertHeader('ETag');

        $rawBody = $resp->getContent();
        $this->assertStringNotContainsString('birth_date', (string) $rawBody);
        $this->assertStringNotContainsString('2009-08-17', (string) $rawBody);
        $this->assertStringNotContainsString('verify_hash', (string) $rawBody);

        $found = collect($resp->json('members'))->firstWhere('code', $studentCode);
        $this->assertNotNull($found);
        $this->assertSame('Siswa Uji Agent', $found['name']);
        $this->assertArrayNotHasKey('verify_hash', $found);
        $this->assertArrayNotHasKey('birth_date', $found);
        $this->assertArrayNotHasKey('email', $found);

        // 2. If-None-Match -> 304 Not Modified
        $etag = (string) $resp->headers->get('ETag');
        $this->withToken($device['token'])
            ->withHeader('If-None-Match', $etag)
            ->getJson('/api/device/directory')
            ->assertStatus(304);

        // 3. Saat require_ddmm = true: kirim verify_hash sesuai HMAC(strtolower(code):ddmm, device_salt), tetap 0 birth_date plaintext
        $device['client']->update(['require_ddmm_override' => true]);
        $device['client']->refresh();

        $respDdmm = $this->withToken($device['token'])
            ->getJson('/api/device/directory')
            ->assertOk()
            ->assertJsonPath('require_ddmm', true);

        $rawDdmm = (string) $respDdmm->getContent();
        $this->assertStringNotContainsString('birth_date', $rawDdmm);
        $this->assertStringNotContainsString('2009-08-17', $rawDdmm);

        $foundDdmm = collect($respDdmm->json('members'))->firstWhere('code', $studentCode);
        $expectedHash = hash_hmac('sha256', strtolower($studentCode).':1708', $device['client']->device_salt);

        $this->assertNotNull($foundDdmm);
        $this->assertSame($expectedHash, $foundDdmm['verify_hash'] ?? null);
        $this->assertSame($expectedHash, DeviceAgentService::buildVerifyHash($studentCode, $member->birth_date, $device['client']->device_salt));
    }

    public function test_sessions_sync_is_idempotent_prevents_hijack_detects_hardware_alert_sanitizes_domains_and_enforces_max_50(): void
    {
        $studentCode = 'NIS'.random_int(100000, 999999);
        $member = Member::create([
            'code' => $studentCode,
            'name' => 'Budi Praktikum',
            'group' => 'XII TJKT B',
            'member_type' => Member::TYPE_STUDENT,
            'birth_date' => '2008-05-12',
            'aktif' => true,
        ]);

        $deviceA = $this->createPairedDevice();
        $deviceB = $this->createPairedDevice();
        $sessionUuid = (string) Str::uuid();

        // Sync pertama: baseline RAM 16 GB, Disk 512 GB, free 45% + URL penuh pada domains
        $payload1 = [
            'telemetry' => [
                'ram_gb' => 16,
                'disk_total_gb' => 512,
                'disk_free_percent' => 45,
                'hostname' => 'PC-LAB-TJKT-01',
                'os_version' => 'Windows 11 Pro 24H2',
                'agent_version' => '1.0.0',
                'mac' => 'aa-bb-cc-dd-ee-ff',
            ],
            'sessions' => [[
                'session_uuid' => $sessionUuid,
                'borrower_code' => $studentCode,
                'borrower_name' => 'Budi Praktikum',
                'borrower_group' => 'XII TJKT B',
                'purpose' => 'Konfigurasi MikroTik',
                'tracking_level' => 3,
                'started_at' => now()->subMinutes(30)->toIso8601String(),
                'duration_minutes' => 30,
                'active_minutes' => 25,
                'idle_minutes' => 5,
                'end_reason' => 'active',
                'sync_source' => 'online',
                'domains' => [
                    ['domain' => 'https://mikrotik.com/secret?token=123', 'minutes' => 15, 'visits' => 4],
                    ['domain' => 'HTTP://DOCS.GITHUB.COM:443/en/actions#top', 'minutes' => 5, 'visits' => 2],
                ],
                'timeline' => [
                    ['start' => '08:00', 'end' => '08:30', 'app' => 'winbox64.exe', 'title' => str_repeat('X', 200)],
                ],
            ]],
        ];

        $this->withToken($deviceA['token'])
            ->postJson('/api/device/sessions/sync', $payload1)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('accepted_uuids.0', $sessionUuid)
            ->assertJsonPath('hardware_alert', null);

        $this->assertSame(1, DeviceUsageSession::where('session_uuid', $sessionUuid)->count());
        $saved = DeviceUsageSession::where('session_uuid', $sessionUuid)->firstOrFail();
        $this->assertSame($member->id, $saved->member_id);
        $this->assertSame('mikrotik.com', $saved->domains[0]['domain'] ?? null);
        $this->assertSame('docs.github.com', $saved->domains[1]['domain'] ?? null);
        $this->assertSame(160, mb_strlen((string) ($saved->timeline[0]['title'] ?? '')));

        $deviceA['client']->refresh();
        $this->assertSame('AA:BB:CC:DD:EE:FF', $deviceA['client']->last_mac);
        $this->assertSame(16, $deviceA['client']->hardware_baseline['ram_gb'] ?? null);

        // Sync kedua dengan session_uuid sama (idempoten) + RAM turun 16->8 GB & disk free 7%
        $payload2 = $payload1;
        $payload2['telemetry']['ram_gb'] = 8;
        $payload2['telemetry']['disk_free_percent'] = 7;
        $payload2['sessions'][0]['duration_minutes'] = 45;
        $payload2['sessions'][0]['end_reason'] = 'normal';
        $payload2['sessions'][0]['ended_at'] = now()->toIso8601String();

        $resp2 = $this->withToken($deviceA['token'])
            ->postJson('/api/device/sessions/sync', $payload2)
            ->assertOk()
            ->assertJsonPath('accepted_uuids.0', $sessionUuid);

        $alert = (string) $resp2->json('hardware_alert');
        $this->assertStringContainsString('RAM berkurang dari 16 GB ke 8 GB', $alert);
        $this->assertStringContainsString('Sisa ruang disk kritis (< 10%)', $alert);

        // Tetap 1 baris di DB dan data ter-update
        $this->assertSame(1, DeviceUsageSession::where('session_uuid', $sessionUuid)->count());
        $saved->refresh();
        $this->assertSame(45, $saved->duration_minutes);
        $this->assertSame('normal', $saved->end_reason);

        // Anti-cross-device hijack: PC B mencoba menimpa session_uuid milik PC A
        $hijackPayload = [
            'sessions' => [[
                'session_uuid' => $sessionUuid,
                'borrower_name' => 'Penyusup PC B',
                'tracking_level' => 1,
                'started_at' => now()->toIso8601String(),
            ]],
        ];

        $this->withToken($deviceB['token'])
            ->postJson('/api/device/sessions/sync', $hijackPayload)
            ->assertOk()
            ->assertJsonPath('accepted_uuids', []);

        $saved->refresh();
        $this->assertSame($deviceA['client']->id, $saved->device_client_id);
        $this->assertSame('Budi Praktikum', $saved->borrower_name);

        // Batas max:50 sesi -> 51 sesi ditolak 422
        $tooMany = [];
        for ($i = 0; $i < 51; $i++) {
            $tooMany[] = [
                'session_uuid' => (string) Str::uuid(),
                'borrower_name' => 'Siswa '.$i,
                'tracking_level' => 0,
                'started_at' => now()->subMinutes($i + 1)->toIso8601String(),
            ];
        }

        $this->withToken($deviceA['token'])
            ->postJson('/api/device/sessions/sync', ['sessions' => $tooMany])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sessions']);
    }

    public function test_damage_report_creates_damage_ticket_and_updates_unit_condition(): void
    {
        $device = $this->createPairedDevice();

        $resp = $this->withToken($device['token'])
            ->postJson('/api/device/damage-report', [
                'title' => 'Monitor berkedip dan kabel VGA longgar',
                'description' => 'Terjadi saat praktikum jaringan pagi.',
                'severity' => DamageTicket::SEVERITY_MEDIUM,
                'borrower_code' => 'TEKNISI',
                'borrower_name' => 'Teknisi Lab',
            ])
            ->assertStatus(201)
            ->assertJsonPath('ok', true);

        $ticketCode = (string) $resp->json('ticket_code');
        $this->assertMatchesRegularExpression('/^SRVS-\d{4}-\d{4}$/', $ticketCode);

        $ticket = DamageTicket::where('ticket_code', $ticketCode)->firstOrFail();
        $this->assertSame($device['item']->id, $ticket->asset_item_id);
        $this->assertSame('rusak', $device['item']->fresh()->kondisi);

        // Severity berat -> kondisi menjadi rusak_total
        $this->withToken($device['token'])
            ->postJson('/api/device/damage-report', [
                'title' => 'PSU terbakar tidak menyala',
                'severity' => DamageTicket::SEVERITY_HIGH,
            ])
            ->assertStatus(201);

        $this->assertSame('rusak_total', $device['item']->fresh()->kondisi);
    }

    public function test_prune_command_clears_old_session_details_without_deleting_rows_or_touching_recent_sessions(): void
    {
        Setting::set('agent_retention_days', '180');
        $device = $this->createPairedDevice();

        $oldSession = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $device['client']->id,
            'asset_item_id' => $device['item']->id,
            'borrower_name' => 'Siswa Lama',
            'tracking_level' => 3,
            'started_at' => now()->subDays(200),
            'ended_at' => now()->subDays(200)->addHour(),
            'duration_minutes' => 60,
            'end_reason' => 'normal',
            'app_summary' => [['app' => 'winbox64.exe', 'minutes' => 40]],
            'timeline' => [['start' => '08:00', 'end' => '08:40', 'app' => 'winbox64.exe', 'title' => 'MikroTik']],
            'domains' => [['domain' => 'mikrotik.com', 'minutes' => 10, 'visits' => 2]],
            'usb_events' => [['at' => '08:15', 'action' => 'mounted', 'label' => 'SANDISK']],
        ]);

        $recentSession = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $device['client']->id,
            'asset_item_id' => $device['item']->id,
            'borrower_name' => 'Siswa Baru',
            'tracking_level' => 3,
            'started_at' => now()->subDays(10),
            'ended_at' => now()->subDays(10)->addHour(),
            'duration_minutes' => 60,
            'end_reason' => 'normal',
            'app_summary' => [['app' => 'Code.exe', 'minutes' => 50]],
            'timeline' => [['start' => '09:00', 'end' => '09:50', 'app' => 'Code.exe', 'title' => 'LATEKAJE']],
            'domains' => [['domain' => 'github.com', 'minutes' => 15, 'visits' => 3]],
            'usb_events' => [['at' => '09:10', 'action' => 'mounted', 'label' => 'KINGSTON']],
        ]);

        $this->artisan('device-agent:prune-logs')
            ->assertExitCode(0);

        $oldSession->refresh();
        $recentSession->refresh();

        // Baris sesi lama tetap ada + app_summary utuh, namun detail timeline/domains/usb_events dikosongkan
        $this->assertNotNull($oldSession->id);
        $this->assertSame('Siswa Lama', $oldSession->borrower_name);
        $this->assertNotEmpty($oldSession->app_summary);
        $this->assertNull($oldSession->timeline);
        $this->assertNull($oldSession->domains);
        $this->assertNull($oldSession->usb_events);

        // Sesi baru tetap utuh 100%
        $this->assertNotNull($recentSession->timeline);
        $this->assertNotNull($recentSession->domains);
        $this->assertNotNull($recentSession->usb_events);
    }

    public function test_rotate_token_invalidates_old_token_and_activates_new_token(): void
    {
        $device = $this->createPairedDevice();
        $oldToken = $device['token'];

        $newToken = DeviceAgentService::rotateToken($device['client']);

        $this->assertNotSame($oldToken, $newToken);
        $this->assertStringStartsWith('lkdev_', $newToken);

        $this->withToken($oldToken)
            ->getJson('/api/device/bootstrap')
            ->assertStatus(401);

        $this->withToken($newToken)
            ->getJson('/api/device/bootstrap')
            ->assertOk();
    }

    public function test_directory_includes_active_managers_without_duplicates_or_sensitive_leaks(): void
    {
        $suffix = strtolower(Str::random(6));

        // 1. Member aktif + akun User terhubung (punya username email)
        $linkedMemberCode = 'NIS'.random_int(100000, 999999);
        $linkedMember = Member::create([
            'code' => $linkedMemberCode,
            'name' => 'Siswa Terhubung '.$suffix,
            'group' => 'XI TJKT A',
            'member_type' => Member::TYPE_STUDENT,
            'birth_date' => '2009-04-21',
            'aktif' => true,
        ]);
        User::create([
            'name' => $linkedMember->name,
            'email' => "siswa.{$suffix}@smkw9jepara.sch.id",
            'code' => $linkedMemberCode,
            'member_id' => $linkedMember->id,
            'password' => 'Password123!',
            'role' => 'users',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        // 2. KKK (admin) non-member dengan code NIP & username email
        $kkkUser = User::create([
            'name' => 'Lutfi KKK '.$suffix,
            'email' => "lutfi.kkk.{$suffix}@smkw9jepara.sch.id",
            'code' => 'NIP-KKK-'.$suffix,
            'password' => 'Password123!',
            'role' => 'admin',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        // 3. Toolman (staff) non-member tanpa code -> fallback prefix email
        $toolmanUser = User::create([
            'name' => 'Andi Toolman '.$suffix,
            'email' => "andi.toolman.{$suffix}@smkw9jepara.sch.id",
            'code' => null,
            'password' => 'Password123!',
            'role' => 'staff',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        // 4. Super Admin aktif
        $superadminUser = User::create([
            'name' => 'Root Superadmin '.$suffix,
            'email' => "root.sa.{$suffix}@smkw9jepara.sch.id",
            'code' => 'SA-'.$suffix,
            'password' => 'Password123!',
            'role' => 'superadmin',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        // 5. Manager nonaktif -> TIDAK boleh muncul
        User::create([
            'name' => 'Toolman Nonaktif '.$suffix,
            'email' => "inactive.staff.{$suffix}@smkw9jepara.sch.id",
            'code' => 'INACTIVE-'.$suffix,
            'password' => 'Password123!',
            'role' => 'staff',
            'is_active' => false,
            'must_change_password' => false,
        ]);

        // 6. Staff yang sudah terhubung ke Member aktif -> TIDAK boleh duplikat
        $staffMemberCode = 'STF'.random_int(100000, 999999);
        $staffMember = Member::create([
            'code' => $staffMemberCode,
            'name' => 'Guru Toolman '.$suffix,
            'group' => 'GURU',
            'member_type' => Member::TYPE_TEACHER,
            'aktif' => true,
        ]);
        User::create([
            'name' => $staffMember->name,
            'email' => "gurutoolman.{$suffix}@smkw9jepara.sch.id",
            'code' => $staffMemberCode,
            'member_id' => $staffMember->id,
            'password' => 'Password123!',
            'role' => 'staff',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $device = $this->createPairedDevice();

        $resp = $this->withToken($device['token'])
            ->getJson('/api/device/directory')
            ->assertOk();

        $raw = (string) $resp->getContent();
        $this->assertStringNotContainsString('@smkw9jepara.sch.id', $raw);
        $this->assertStringNotContainsString('birth_date', $raw);
        $this->assertStringNotContainsString('2009-04-21', $raw);

        $members = collect($resp->json('members'));

        $foundStudent = $members->firstWhere('code', $linkedMemberCode);
        $this->assertNotNull($foundStudent);
        $this->assertSame("siswa.{$suffix}", $foundStudent['username'] ?? null);

        $foundKkk = $members->firstWhere('code', $kkkUser->code);
        $this->assertNotNull($foundKkk);
        $this->assertSame('KKK TJKT', $foundKkk['group'] ?? null);
        $this->assertSame("lutfi.kkk.{$suffix}", $foundKkk['username'] ?? null);

        $foundToolman = $members->firstWhere('username', "andi.toolman.{$suffix}");
        $this->assertNotNull($foundToolman);
        $this->assertSame("andi.toolman.{$suffix}", $foundToolman['code'] ?? null);
        $this->assertSame('TOOLMAN', $foundToolman['group'] ?? null);

        $foundSa = $members->firstWhere('code', $superadminUser->code);
        $this->assertNotNull($foundSa);
        $this->assertSame('SUPER ADMIN', $foundSa['group'] ?? null);
        $this->assertSame("root.sa.{$suffix}", $foundSa['username'] ?? null);

        // Nonaktif tidak masuk
        $this->assertNull($members->firstWhere('code', 'INACTIVE-'.$suffix));

        // Staff yang sudah punya member_id hanya muncul 1 kali
        $this->assertSame(1, $members->where('code', $staffMemberCode)->count());
        $this->assertSame("gurutoolman.{$suffix}", $members->firstWhere('code', $staffMemberCode)['username'] ?? null);

        // Perubahan pada user pengelola mengubah directory_version
        $verBefore = (string) $resp->json('directory_version');
        $kkkUser->update(['name' => 'Lutfi KKK Updated '.$suffix]);
        $verAfter = (string) $this->withToken($device['token'])
            ->getJson('/api/device/directory')
            ->assertOk()
            ->json('directory_version');
        $this->assertNotSame($verBefore, $verAfter);
    }

    public function test_bootstrap_includes_release_info_and_device_release_download_endpoint_is_authenticated(): void
    {
        $device = $this->createPairedDevice();

        // 1. Tanpa token -> 401
        $this->get('/api/device/release/download')->assertStatus(401);

        // 2. Pastikan state awal tanpa rilis -> bootstrap.release = null & download = 404
        foreach ([
            'agent_release_version',
            'agent_release_filename',
            'agent_release_sha256',
            'agent_release_size',
            'agent_release_changelog',
            'agent_release_uploaded_at',
        ] as $key) {
            Setting::set($key, '');
        }

        $this->withToken($device['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('release', null);

        $this->withToken($device['token'])
            ->get('/api/device/release/download')
            ->assertStatus(404);

        // 3. Unggah rilis .exe valid -> bootstrap.release terisi & /api/device/release/download kirim biner + header
        $version = '1.1.0-api'.random_int(10, 99);
        $validBinary = "\x4D\x5A\x90\x00API_AUTO_UPDATE_BINARY_CONTENT";
        $validExe = UploadedFile::fake()->createWithContent('LATEKAJE-Agent.exe', $validBinary);
        $release = DeviceAgentReleaseService::storeRelease($validExe, $version, 'Auto-update test');
        $this->createdReleasePaths[] = $release['relative_path'];

        $this->withToken($device['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('release.version', $version)
            ->assertJsonPath('release.sha256', $release['sha256'])
            ->assertJsonPath('release.size', strlen($validBinary))
            ->assertJsonPath('release.download_url', url('/api/device/release/download'));

        $dlResp = $this->withToken($device['token'])
            ->get('/api/device/release/download')
            ->assertOk()
            ->assertHeader('X-Release-Version', $version)
            ->assertHeader('X-Release-Sha256', $release['sha256'])
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $cacheControl = (string) $dlResp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertSame($validBinary, $dlResp->streamedContent());
    }

    public function test_bootstrap_returns_unlock_policy_when_active_and_null_when_unset_or_expired(): void
    {
        $device = $this->createPairedDevice();

        // 1. Belum diset -> policy.unlock = null
        $this->withToken($device['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('policy.unlock', null);

        // 2. Aktif di masa depan -> policy.unlock terisi lengkap
        $until = now()->addHours(4)->startOfMinute();
        $device['client']->update([
            'unlock_mode' => DeviceClient::UNLOCK_MODE_ASSIGNED,
            'unlock_borrower_name' => 'Budi Guru TJKT',
            'unlock_borrower_group' => 'GURU',
            'unlock_note' => 'Dipinjam untuk rapat kurikulum',
            'unlock_until' => $until,
        ]);

        $this->withToken($device['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('policy.unlock.active', true)
            ->assertJsonPath('policy.unlock.mode', 'assigned')
            ->assertJsonPath('policy.unlock.borrower_name', 'Budi Guru TJKT')
            ->assertJsonPath('policy.unlock.borrower_group', 'GURU')
            ->assertJsonPath('policy.unlock.note', 'Dipinjam untuk rapat kurikulum')
            ->assertJsonPath('policy.unlock.until', $until->toIso8601String());

        // 3. Sudah expired -> policy.unlock = null
        $device['client']->update([
            'unlock_until' => now()->subMinute(),
        ]);

        $this->withToken($device['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('policy.unlock', null);
    }

    public function test_sessions_sync_accepts_unlock_expired_end_reason(): void
    {
        $device = $this->createPairedDevice();
        $sessionUuid = (string) Str::uuid();

        $this->withToken($device['token'])
            ->postJson('/api/device/sessions/sync', [
                'sessions' => [[
                    'session_uuid' => $sessionUuid,
                    'borrower_name' => 'TKA Gelombang 1',
                    'borrower_group' => 'AGENDA UMUM',
                    'purpose' => '[Mode Khusus] Ujian TKA',
                    'tracking_level' => 2,
                    'started_at' => now()->subHours(2)->toIso8601String(),
                    'ended_at' => now()->toIso8601String(),
                    'duration_minutes' => 120,
                    'end_reason' => DeviceUsageSession::END_REASON_UNLOCK_EXPIRED,
                    'sync_source' => DeviceUsageSession::SYNC_SOURCE_OFFLINE,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('accepted_uuids.0', $sessionUuid);

        $saved = DeviceUsageSession::where('session_uuid', $sessionUuid)->firstOrFail();
        $this->assertSame(DeviceUsageSession::END_REASON_UNLOCK_EXPIRED, $saved->end_reason);
        $this->assertSame('TKA Gelombang 1', $saved->borrower_name);
    }

    public function test_poll_returns_policy_hash_auth_mode_and_unlock_and_updates_when_changed(): void
    {
        Setting::set('agent_auth_mode', DeviceClient::AUTH_MODE_NIS_ONLY);
        $device = $this->createPairedDevice();

        // 1. State awal: nis_only, unlock = null
        $r1 = $this->withToken($device['token'])
            ->getJson('/api/device/poll')
            ->assertOk()
            ->assertJsonPath('auth_mode', DeviceClient::AUTH_MODE_NIS_ONLY)
            ->assertJsonPath('unlock', null);

        $hash1 = (string) $r1->json('policy_hash');
        $this->assertNotEmpty($hash1);

        // Bootstrap juga menyertakan auth_mode & policy_hash identik
        $this->withToken($device['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('policy.auth_mode', DeviceClient::AUTH_MODE_NIS_ONLY)
            ->assertJsonPath('policy.policy_hash', $hash1);

        // 2. Ubah auth_mode global ke password -> policy_hash berubah
        Setting::set('agent_auth_mode', DeviceClient::AUTH_MODE_PASSWORD);
        $r2 = $this->withToken($device['token'])
            ->getJson('/api/device/poll')
            ->assertOk()
            ->assertJsonPath('auth_mode', DeviceClient::AUTH_MODE_PASSWORD);
        $hash2 = (string) $r2->json('policy_hash');
        $this->assertNotSame($hash1, $hash2);

        // 3. Aktifkan Mode Khusus -> unlock terisi & policy_hash berubah lagi
        $until = now()->addHours(2)->startOfMinute();
        $device['client']->update([
            'unlock_mode' => DeviceClient::UNLOCK_MODE_EVENT,
            'unlock_borrower_name' => 'Ujian TKA Lab',
            'unlock_borrower_group' => 'AGENDA UMUM',
            'unlock_until' => $until,
        ]);

        $r3 = $this->withToken($device['token'])
            ->getJson('/api/device/poll')
            ->assertOk()
            ->assertJsonPath('unlock.active', true)
            ->assertJsonPath('unlock.mode', DeviceClient::UNLOCK_MODE_EVENT)
            ->assertJsonPath('unlock.borrower_name', 'Ujian TKA Lab');
        $hash3 = (string) $r3->json('policy_hash');
        $this->assertNotSame($hash2, $hash3);

        // 4. Cabut Mode Khusus -> unlock null & policy_hash kembali sama dengan hash2
        $device['client']->clearUnlock();
        $r4 = $this->withToken($device['token'])
            ->getJson('/api/device/poll')
            ->assertOk()
            ->assertJsonPath('unlock', null);
        $this->assertSame($hash2, (string) $r4->json('policy_hash'));
    }

    public function test_verify_login_supports_user_password_changed_password_member_fallback_and_rejects_invalid_or_inactive(): void
    {
        $device = $this->createPairedDevice();
        $suffix = strtolower(Str::random(6));

        // 1. User tertaut Member dengan password yang sudah diganti dari DDMMYYYY
        $studentCode = 'NIS'.random_int(100000, 999999);
        $linkedMember = Member::create([
            'code' => $studentCode,
            'name' => 'Siswa Password Baru '.$suffix,
            'group' => 'XII TJKT A',
            'member_type' => Member::TYPE_STUDENT,
            'birth_date' => '2008-08-17',
            'aktif' => true,
        ]);
        $linkedUser = User::create([
            'name' => $linkedMember->name,
            'email' => "siswa.pw.{$suffix}@smkw9jepara.sch.id",
            'code' => $studentCode,
            'member_id' => $linkedMember->id,
            'password' => 'PasswordAwal123!',
            'role' => 'users',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        // Ganti password user
        $linkedUser->update(['password' => 'PasswordBaru456!']);

        // Login sukses pakai NIS + password baru
        $this->withToken($device['token'])
            ->postJson('/api/device/verify-login', [
                'identifier' => strtolower($studentCode),
                'password' => 'PasswordBaru456!',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('member.code', $studentCode)
            ->assertJsonPath('member.username', "siswa.pw.{$suffix}")
            ->assertJsonPath('member.name', $linkedMember->name);

        // Login sukses pakai username prefix email + password baru
        $this->withToken($device['token'])
            ->postJson('/api/device/verify-login', [
                'identifier' => "siswa.pw.{$suffix}",
                'password' => 'PasswordBaru456!',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('member.code', $studentCode);

        // Password lama atau DDMMYYYY lama ditolak 422 karena User sudah mengganti password
        $this->withToken($device['token'])
            ->postJson('/api/device/verify-login', [
                'identifier' => $studentCode,
                'password' => '17082008',
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'NIS / Username atau password tidak sesuai.');

        // 2. Member aktif TANPA akun User -> sukses pakai fallback DDMMYYYY
        $plainMemberCode = 'NIS'.random_int(100000, 999999);
        $plainMember = Member::create([
            'code' => $plainMemberCode,
            'name' => 'Siswa Fallback '.$suffix,
            'group' => 'X TJKT B',
            'member_type' => Member::TYPE_STUDENT,
            'birth_date' => '2010-03-05',
            'aktif' => true,
        ]);

        $this->withToken($device['token'])
            ->postJson('/api/device/verify-login', [
                'identifier' => $plainMemberCode,
                'password' => '05032010',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('member.code', $plainMemberCode)
            ->assertJsonPath('member.name', $plainMember->name);

        // Password salah untuk Member -> 422
        $this->withToken($device['token'])
            ->postJson('/api/device/verify-login', [
                'identifier' => $plainMemberCode,
                'password' => '00000000',
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        // 3. User nonaktif -> ditolak 422
        $inactiveUser = User::create([
            'name' => 'Staff Nonaktif '.$suffix,
            'email' => "nonaktif.{$suffix}@smkw9jepara.sch.id",
            'code' => 'NIP-OFF-'.$suffix,
            'password' => 'SecretPass99!',
            'role' => 'staff',
            'is_active' => false,
            'must_change_password' => false,
        ]);

        $this->withToken($device['token'])
            ->postJson('/api/device/verify-login', [
                'identifier' => $inactiveUser->code,
                'password' => 'SecretPass99!',
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'NIS / Username atau password tidak sesuai.');
    }

    public function test_directory_sends_password_fallback_hash_only_in_password_mode_without_leaking_secrets(): void
    {
        $studentCode = 'NIS'.random_int(100000, 999999);
        $member = Member::create([
            'code' => $studentCode,
            'name' => 'Siswa Uji Fallback Hash',
            'group' => 'XI TJKT B',
            'member_type' => Member::TYPE_STUDENT,
            'birth_date' => '2009-11-25',
            'aktif' => true,
        ]);
        User::create([
            'name' => $member->name,
            'email' => 'hashcheck'.random_int(100, 999).'@smkw9jepara.sch.id',
            'code' => $studentCode,
            'member_id' => $member->id,
            'password' => 'RahasiaSuper123!',
            'role' => 'users',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        Setting::set('agent_auth_mode', DeviceClient::AUTH_MODE_NIS_ONLY);
        Setting::set('agent_require_ddmm', '0');
        $device = $this->createPairedDevice();

        // Mode nis_only: TIDAK ada password_fallback_hash
        $respFast = $this->withToken($device['token'])
            ->getJson('/api/device/directory')
            ->assertOk()
            ->assertJsonPath('auth_mode', DeviceClient::AUTH_MODE_NIS_ONLY);

        $verFast = (string) $respFast->json('directory_version');
        $foundFast = collect($respFast->json('members'))->firstWhere('code', $studentCode);
        $this->assertArrayNotHasKey('password_fallback_hash', $foundFast);

        // Mode password: ada password_fallback_hash HMAC(code:ddmmyyyy, salt) & TANPA birth_date / bcrypt hash
        $device['client']->update(['auth_mode_override' => DeviceClient::AUTH_MODE_PASSWORD]);
        $device['client']->refresh();

        $respPw = $this->withToken($device['token'])
            ->getJson('/api/device/directory')
            ->assertOk()
            ->assertJsonPath('auth_mode', DeviceClient::AUTH_MODE_PASSWORD);

        $rawBody = (string) $respPw->getContent();
        $this->assertStringNotContainsString('birth_date', $rawBody);
        $this->assertStringNotContainsString('2009-11-25', $rawBody);
        $this->assertStringNotContainsString('$2y$', $rawBody);

        $verPw = (string) $respPw->json('directory_version');
        $this->assertNotSame($verFast, $verPw);

        $foundPw = collect($respPw->json('members'))->firstWhere('code', $studentCode);
        $expectedHash = hash_hmac('sha256', strtolower($studentCode).':25112009', $device['client']->device_salt);
        $this->assertSame($expectedHash, $foundPw['password_fallback_hash'] ?? null);
        $this->assertSame(
            $expectedHash,
            DeviceAgentService::buildPasswordFallbackHash($studentCode, $member->birth_date, $device['client']->device_salt)
        );
    }

    public function test_poll_returns_lightweight_release_version_from_setting_cache(): void
    {
        $device = $this->createPairedDevice();

        Setting::set('agent_release_version', '');
        $this->withToken($device['token'])
            ->getJson('/api/device/poll')
            ->assertOk()
            ->assertJsonPath('release_version', null);

        Setting::set('agent_release_version', '1.4.0');
        $this->withToken($device['token'])
            ->getJson('/api/device/poll')
            ->assertOk()
            ->assertJsonPath('release_version', '1.4.0');
    }

    public function test_poll_updates_last_seen_agent_version_and_auto_closes_stale_active_session_when_idle(): void
    {
        $device = $this->createPairedDevice();
        $client = $device['client'];
        $client->update([
            'last_seen_at' => now()->subMinutes(5),
            'agent_version' => '1.4.2',
        ]);

        // Sesi nyangkut lama (> 30 detik lalu)
        $staleSession = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $client->id,
            'asset_item_id' => $device['item']->id,
            'borrower_name' => 'Siswa Nyangkut',
            'tracking_level' => 2,
            'started_at' => now()->subMinutes(20),
            'ended_at' => null,
            'duration_minutes' => 15,
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        // Sesi yang baru saja dimulai 5 detik lalu (tidak boleh ditutup oleh idle poll)
        $veryRecentSession = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $client->id,
            'asset_item_id' => $device['item']->id,
            'borrower_name' => 'Siswa Baru Mulai',
            'tracking_level' => 2,
            'started_at' => now()->subSeconds(5),
            'ended_at' => null,
            'duration_minutes' => 0,
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $this->withToken($device['token'])
            ->withHeader('X-Agent-Version', '1.4.3')
            ->getJson('/api/device/poll?idle=1')
            ->assertOk();

        $client->refresh();
        $this->assertSame('1.4.3', $client->agent_version);
        $this->assertNotNull($client->last_seen_at);
        $this->assertTrue($client->last_seen_at->gt(now()->subSeconds(10)));

        $staleSession->refresh();
        $this->assertNotNull($staleSession->ended_at);
        $this->assertSame(DeviceUsageSession::END_REASON_UNCLEAN_RECOVERY, $staleSession->end_reason);

        $veryRecentSession->refresh();
        $this->assertNull($veryRecentSession->ended_at);
        $this->assertSame(DeviceUsageSession::END_REASON_ACTIVE, $veryRecentSession->end_reason);
    }

    public function test_sessions_sync_auto_closes_stale_active_sessions_when_newer_session_arrives(): void
    {
        $device = $this->createPairedDevice();
        $client = $device['client'];

        $staleSession = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $client->id,
            'asset_item_id' => $device['item']->id,
            'borrower_name' => 'Sesi Lama Nyangkut',
            'tracking_level' => 2,
            'started_at' => now()->subHours(2),
            'ended_at' => null,
            'duration_minutes' => 30,
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $newUuid = (string) Str::uuid();
        $this->withToken($device['token'])
            ->postJson('/api/device/sessions/sync', [
                'sessions' => [[
                    'session_uuid' => $newUuid,
                    'borrower_name' => 'Siswa Baru Aktif',
                    'tracking_level' => 2,
                    'started_at' => now()->subMinute()->toIso8601String(),
                    'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
                    'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('accepted_uuids.0', $newUuid);

        $staleSession->refresh();
        $this->assertNotNull($staleSession->ended_at);
        $this->assertSame(DeviceUsageSession::END_REASON_UNCLEAN_RECOVERY, $staleSession->end_reason);

        $newSession = DeviceUsageSession::where('session_uuid', $newUuid)->firstOrFail();
        $this->assertNull($newSession->ended_at);
        $this->assertSame(DeviceUsageSession::END_REASON_ACTIVE, $newSession->end_reason);
    }

    public function test_tamper_alert_logs_activity_sends_wa_with_cooldown_and_respects_toggle(): void
    {
        config(['latekaje.safe_url_allowed_hosts' => ['gowa.smkw9.test']]);

        Http::fake([
            'https://gowa.smkw9.test/send/message' => Http::response([
                'code' => 'SUCCESS',
                'message' => 'Message sent',
            ], 200),
        ]);

        Setting::set('gowa_enabled', '1');
        Setting::set('wa_provider', 'gowa');
        Setting::set('gowa_base_url', 'https://gowa.smkw9.test');
        Setting::set('gowa_relay_url', '');
        Setting::set('gowa_target', '120363011223344@g.us');
        Setting::set('agent_tamper_wa_enabled', '1');
        Setting::set('agent_tamper_wa_target', '120363099988877@g.us');

        $deviceA = $this->createPairedDevice();
        $deviceB = $this->createPairedDevice();

        // 0. Tanpa token -> 401
        $this->postJson('/api/device/tamper-alert', ['event' => 'process_killed'])
            ->assertStatus(401);

        // 1. Request pertama -> catat ActivityLog & kirim WA via GOWA ke target khusus anti-tamper
        $this->withToken($deviceA['token'])
            ->withHeader('X-Agent-Version', '1.4.4')
            ->postJson('/api/device/tamper-alert', [
                'event' => 'process_killed',
                'last_borrower_name' => 'Budi Siswa',
                'last_borrower_code' => '24001',
                'last_borrower_group' => 'XI TJKT A',
                'detected_at' => now()->toIso8601String(),
                'revived' => true,
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'logged' => true,
                'wa_dispatched' => true,
                'wa_throttled' => false,
            ]);

        $log = ActivityLog::query()
            ->where('action', 'device_agent.tamper_detected')
            ->where('subject_id', $deviceA['client']->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('process_killed', $log->properties['event'] ?? null);
        $this->assertSame('Budi Siswa', $log->properties['last_borrower_name'] ?? null);
        $this->assertSame('24001', $log->properties['last_borrower_code'] ?? null);
        $this->assertSame('XI TJKT A', $log->properties['last_borrower_group'] ?? null);
        $this->assertTrue((bool) ($log->properties['revived'] ?? false));

        Http::assertSentCount(1);
        Http::assertSent(function (HttpClientRequest $req) use ($deviceA): bool {
            $data = $req->data();
            $msg = (string) ($data['message'] ?? '');

            return $req->method() === 'POST'
                && $req->url() === 'https://gowa.smkw9.test/send/message'
                && ($data['phone'] ?? '') === '120363099988877@g.us'
                && str_contains($msg, '[PERINGATAN ANTI-TAMPER LAB TJKT]')
                && str_contains($msg, $deviceA['item']->nomor_seri_atau_qr)
                && str_contains($msg, 'Budi Siswa')
                && str_contains($msg, 'XI TJKT A')
                && str_contains($msg, 'WIB');
        });

        // 2. Request kedua dalam < 10 menit untuk PC sama -> tetap log, tapi WA kena cooldown (throttled)
        $this->withToken($deviceA['token'])
            ->postJson('/api/device/tamper-alert', [
                'event' => 'process_killed',
                'last_borrower_name' => 'Budi Siswa',
                'revived' => true,
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'logged' => true,
                'wa_dispatched' => false,
                'wa_throttled' => true,
            ]);

        Http::assertSentCount(1);
        $this->assertSame(
            2,
            ActivityLog::query()
                ->where('action', 'device_agent.tamper_detected')
                ->where('subject_id', $deviceA['client']->id)
                ->count()
        );

        // 3. Jika agent_tamper_wa_enabled = OFF -> tetap log, tapi TIDAK kirim WA dan tidak throttled
        Setting::set('agent_tamper_wa_enabled', '0');

        $this->withToken($deviceB['token'])
            ->postJson('/api/device/tamper-alert', [
                'event' => 'process_killed',
                'revived' => true,
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'logged' => true,
                'wa_dispatched' => false,
                'wa_throttled' => false,
            ]);

        Http::assertSentCount(1);
        $this->assertTrue(
            ActivityLog::query()
                ->where('action', 'device_agent.tamper_detected')
                ->where('subject_id', $deviceB['client']->id)
                ->exists()
        );
    }

    public function test_poll_throttles_last_seen_at_update_at_20_seconds(): void
    {
        $device = $this->createPairedDevice();
        $client = $device['client'];

        // 1. Jika last_seen_at berumur 10 detik (< 20 detik) dan versi sama -> tidak di-update
        $recentSeen = now()->subSeconds(10)->startOfSecond();
        $client->update([
            'last_seen_at' => $recentSeen,
            'agent_version' => '1.4.4',
        ]);

        $this->withToken($device['token'])
            ->withHeader('X-Agent-Version', '1.4.4')
            ->getJson('/api/device/poll')
            ->assertOk();

        $client->refresh();
        $this->assertSame($recentSeen->toIso8601String(), $client->last_seen_at?->toIso8601String());

        // 2. Jika last_seen_at berumur 25 detik (>= 20 detik) -> wajib di-update ke waktu terbaru
        $staleSeen = now()->subSeconds(25)->startOfSecond();
        $client->update([
            'last_seen_at' => $staleSeen,
            'agent_version' => '1.4.4',
        ]);

        $this->withToken($device['token'])
            ->withHeader('X-Agent-Version', '1.4.4')
            ->getJson('/api/device/poll')
            ->assertOk();

        $client->refresh();
        $this->assertNotNull($client->last_seen_at);
        $this->assertTrue($client->last_seen_at->gt($staleSeen));
        $this->assertTrue($client->last_seen_at->gt(now()->subSeconds(10)));
    }
}
