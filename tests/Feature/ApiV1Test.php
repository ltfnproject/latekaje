<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageApiTokens;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Loan;
use App\Models\Location;
use App\Models\Member;
use App\Models\Setting;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\DeviceAgentReleaseService;
use App\Services\DeviceAgentService;
use App\Support\ApiScopes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ApiV1Test extends TestCase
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

    private function makeUser(string $role = 'admin', bool $active = true): User
    {
        $suffix = strtolower(Str::random(6));

        return User::create([
            'name' => 'API '.strtoupper($role).' '.$suffix,
            'email' => "api.{$role}.{$suffix}@smkw9jepara.sch.id",
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => $active,
            'must_change_password' => false,
        ]);
    }

    /**
     * @param  array<int, string>  $abilities
     */
    private function tokenFor(User $user, array $abilities): string
    {
        return $user->createToken('Test Token', $abilities)->plainTextToken;
    }

    private function resetAuthGuards(): void
    {
        $this->app['auth']->forgetGuards();
    }

    public function test_health_unauthenticated_inactive_and_role_guards(): void
    {
        // 1. Public health endpoint
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('service', 'LATEKAJE v4 API')
            ->assertJsonPath('version', 'v1')
            ->assertJsonPath('app_version', \App\Filament\Pages\AboutApp::APP_VERSION);

        // 2. Unauthenticated -> 401
        $this->getJson('/api/v1/me')->assertUnauthorized();

        // 3. Inactive admin -> 403
        $inactiveAdmin = $this->makeUser('admin', false);
        $inactiveToken = $this->tokenFor($inactiveAdmin, ApiScopes::keys());
        $this->withToken($inactiveToken)
            ->getJson('/api/v1/me')
            ->assertForbidden();

        // 4. Non-admin roles (staff, assistant, users) -> 403
        foreach (['staff', 'assistant', 'users'] as $deniedRole) {
            $this->resetAuthGuards();
            $user = $this->makeUser($deniedRole, true);
            $tok = $this->tokenFor($user, ApiScopes::keys());

            $this->withToken($tok)
                ->getJson('/api/v1/me')
                ->assertForbidden();
        }

        // 5. Active admin -> 200 /me
        $this->resetAuthGuards();
        $admin = $this->makeUser('admin', true);
        $tok = $this->tokenFor($admin, ['analytics:read', 'users:read']);
        $this->withToken($tok)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('id', $admin->id)
            ->assertJsonPath('role', 'admin')
            ->assertJsonPath('token_name', 'Test Token')
            ->assertJsonPath('abilities', ['analytics:read', 'users:read'])
            ->assertJsonPath('api_capabilities', ApiScopes::capabilities());
    }

    public function test_scope_enforcement_and_private_read_protection(): void
    {
        $admin = $this->makeUser('admin');
        $location = Location::firstOrCreate(['key' => 'lab_tjkt'], ['label' => 'Lab TJKT']);
        $category = AssetCategory::firstOrCreate(
            ['code' => 'NET'],
            ['name' => 'Jaringan', 'default_tracking_mode' => Asset::MODE_SERIALIZED, 'default_status' => 'tersedia', 'default_qr_preset' => 'medium_24']
        );

        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-NET-A'.$suffix,
            'nama_alat' => 'Router Uji API '.$suffix,
            'jenis' => 'Jaringan',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);

        $item = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-NET-'.random_int(10000, 99999).$suffix,
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'purchase_price' => 1750000,
        ]);

        // Token hanya memiliki analytics:read (tanpa private:read & tanpa inventory:read)
        $readOnlyToken = $this->tokenFor($admin, ['analytics:read']);

        $this->withToken($readOnlyToken)
            ->getJson('/api/v1/inventory/items')
            ->assertForbidden();

        // Analytics overview tanpa include_private -> tidak membocorkan financials
        $overviewResp = $this->withToken($readOnlyToken)
            ->getJson('/api/v1/analytics/overview')
            ->assertOk()
            ->assertJsonMissingPath('financials');
        $this->assertStringNotContainsString('purchase_price', (string) $overviewResp->getContent());

        // Meminta include_private=1 tanpa private:read -> 403
        $this->withToken($readOnlyToken)
            ->getJson('/api/v1/analytics/overview?include_private=1')
            ->assertForbidden();

        // Token dengan inventory:read (tanpa private:read): purchase_price TIDAK bocor
        $this->resetAuthGuards();
        $invToken = $this->tokenFor($admin, ['inventory:read']);
        $invResp = $this->withToken($invToken)
            ->getJson('/api/v1/inventory/items?q='.$item->nomor_seri_atau_qr)
            ->assertOk();
        $firstItem = $invResp->json('data.0');
        $this->assertSame($item->nomor_seri_atau_qr, $firstItem['nomor_seri_atau_qr'] ?? null);
        $this->assertArrayNotHasKey('purchase_price', $firstItem);

        // Meminta include_private=1 pada inventory tanpa private:read -> 403
        $this->withToken($invToken)
            ->getJson('/api/v1/inventory/items?include_private=1')
            ->assertForbidden();

        // Token dengan private:read -> financials & purchase_price tersedia
        $this->resetAuthGuards();
        $privToken = $this->tokenFor($admin, ['analytics:read', 'inventory:read', 'private:read']);
        $this->withToken($privToken)
            ->getJson('/api/v1/analytics/overview?include_private=1')
            ->assertOk()
            ->assertJsonStructure(['financials' => ['active_units_value_idr', 'all_units_value_idr']]);

        $this->withToken($privToken)
            ->getJson('/api/v1/inventory/items/'.$item->nomor_seri_atau_qr.'?include_private=1')
            ->assertOk()
            ->assertJsonPath('data.purchase_price', 1750000);
    }

    public function test_analytics_endpoints_loans_device_sessions_and_stock_opnames(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->tokenFor($admin, ['analytics:read']);
        $location = Location::firstOrCreate(['key' => 'lab_tjkt'], ['label' => 'Lab TJKT']);

        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-PC-AN'.$suffix,
            'nama_alat' => 'PC Analitik '.$suffix,
            'jenis' => 'Komputer',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);
        $item = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-PC-AN'.random_int(1000, 9999).$suffix,
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_INSTALLED,
        ]);

        $paired = DeviceAgentService::registerOrPair($item);

        DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $paired['client']->id,
            'asset_item_id' => $item->id,
            'borrower_code' => '24999',
            'borrower_name' => 'Siswa Analitik',
            'borrower_group' => 'XI TJKT A',
            'tracking_level' => 2,
            'started_at' => now()->subHours(2),
            'ended_at' => now()->subHour(),
            'duration_minutes' => 60,
            'active_minutes' => 50,
            'idle_minutes' => 10,
            'end_reason' => DeviceUsageSession::END_REASON_NORMAL,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        Loan::create([
            'loan_code' => 'LN-API-'.$suffix,
            'borrower_name' => 'Siswa Pinjam API',
            'code' => '24998',
            'group' => 'XI TJKT B',
            'status' => Loan::STATUS_ACTIVE,
            'loan_type' => Loan::TYPE_LONG_TERM,
            'tanggal_pinjam' => now()->subDays(3),
            'due_at' => now()->subDay(),
        ]);

        StockOpname::create([
            'code' => 'SO-API-'.$suffix,
            'title' => 'Opname Uji API',
            'location_id' => $location->id,
            'include_bulk' => true,
            'status' => StockOpname::STATUS_COMPLETED,
            'created_by' => $admin->id,
            'completed_by' => $admin->id,
            'started_at' => now()->subHours(3),
            'completed_at' => now()->subHour(),
            'total_expected' => 10,
            'total_matched' => 8,
            'total_misplaced' => 1,
            'total_damaged' => 0,
            'total_missing' => 1,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/analytics/loans?overdue=1&loan_type=long_term')
            ->assertOk()
            ->assertJsonPath('data.0.loan_code', 'LN-API-'.$suffix)
            ->assertJsonPath('data.0.loan_type_label', 'Berjangka');

        $this->withToken($token)
            ->getJson('/api/v1/analytics/device-sessions?device_client_id='.$paired['client']->id)
            ->assertOk()
            ->assertJsonPath('summary.total_sessions', 1)
            ->assertJsonPath('summary.total_minutes', 60)
            ->assertJsonPath('summary.top_users.0.borrower_name', 'Siswa Analitik')
            ->assertJsonPath('summary.top_devices.0.device_client_id', $paired['client']->id);

        $this->withToken($token)
            ->getJson('/api/v1/analytics/stock-opnames')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'SO-API-'.$suffix)
            ->assertJsonPath('data.0.findings.missing', 1);
    }

    public function test_users_api_crud_member_sync_and_superadmin_guard(): void
    {
        $admin = $this->makeUser('admin');
        $superadmin = $this->makeUser('superadmin');
        $token = $this->tokenFor($admin, ['users:read', 'users:write']);

        // 1. Tolak membuat akun superadmin via API
        $this->withToken($token)
            ->postJson('/api/v1/users', [
                'name' => 'Hacker Super',
                'code' => '999999',
                'role' => 'superadmin',
            ])
            ->assertForbidden();

        // 2. Buat siswa baru (auto email + password DDMMYYYY + sinkron Member)
        $nis = '24'.random_int(10000, 99999);
        $createResp = $this->withToken($token)
            ->postJson('/api/v1/users', [
                'name' => 'Siswa Baru API',
                'code' => $nis,
                'role' => 'users',
                'group' => 'X TJKT A',
                'member_type' => 'student',
                'birth_date' => '2009-08-17',
            ])
            ->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('data.email', strtolower($nis).'@smkw9jepara.sch.id')
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.member.group', 'X TJKT A');

        $rawCreate = (string) $createResp->getContent();
        $this->assertStringNotContainsString('"password"', $rawCreate);
        $this->assertStringNotContainsString('remember_token', $rawCreate);

        $createdUser = User::where('code', $nis)->firstOrFail();
        $this->assertTrue(Hash::check('17082009', $createdUser->password));
        $this->assertNotNull($createdUser->member_id);
        $this->assertDatabaseHas('members', ['code' => $nis, 'group' => 'X TJKT A', 'aktif' => true]);

        // 3. Lookup by code & email
        $this->withToken($token)
            ->getJson('/api/v1/users/'.$nis)
            ->assertOk()
            ->assertJsonPath('data.id', $createdUser->id);

        // 4. PATCH update + reset password + nonaktifkan
        $this->withToken($token)
            ->patchJson('/api/v1/users/'.$nis, [
                'name' => 'Siswa Diedit API',
                'group' => 'XI TJKT B',
                'birth_date' => '2009-09-21',
                'reset_password_to_birthdate' => true,
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Siswa Diedit API')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.member.group', 'XI TJKT B');

        $createdUser->refresh();
        $this->assertTrue(Hash::check('21092009', $createdUser->password));
        $this->assertTrue((bool) $createdUser->must_change_password);
        $this->assertFalse((bool) Member::findOrFail($createdUser->member_id)->aktif);

        // 5. Admin (KKK) tidak boleh memodifikasi akun superadmin via PATCH
        $this->withToken($token)
            ->patchJson('/api/v1/users/'.$superadmin->id, ['name' => 'Diubah KKK'])
            ->assertForbidden();
    }

    public function test_inventory_bulk_consumables_and_locations(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->tokenFor($admin, ['inventory:read']);
        $location = Location::firstOrCreate(['key' => 'gudang'], ['label' => 'Gudang TJKT']);

        $suffix = strtoupper(Str::random(5));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-TLS-B'.$suffix,
            'nama_alat' => 'Obeng Set '.$suffix,
            'jenis' => 'Tools',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
            'stok' => 10,
        ]);

        BulkStock::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'container_qr' => 'TJKT-BLK-'.$suffix,
            'label' => 'Box Obeng '.$suffix,
            'total_qty' => 10,
            'available_qty' => 8,
            'borrowed_qty' => 2,
            'damaged_qty' => 0,
        ]);

        Consumable::create([
            'name' => 'Konektor RJ45 Uji '.$suffix,
            'category_label' => 'Konektor & Material FO/LAN',
            'unit' => 'pcs',
            'stock' => 5,
            'min_stock' => 20,
            'location_id' => $location->id,
            'is_active' => true,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/inventory/bulk-stocks?q=TJKT-BLK-'.$suffix)
            ->assertOk()
            ->assertJsonPath('data.0.available_qty', 8);

        $this->withToken($token)
            ->getJson('/api/v1/inventory/consumables?low_stock=1&q='.$suffix)
            ->assertOk()
            ->assertJsonPath('data.0.is_low_stock', true);

        $this->withToken($token)
            ->getJson('/api/v1/inventory/locations')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'key', 'label', 'asset_items_count']]]);
    }

    public function test_device_control_and_agent_release_upload_via_api(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->tokenFor($admin, ['devices:read', 'devices:control', 'releases:upload']);
        $location = Location::firstOrCreate(['key' => 'lab_fo'], ['label' => 'Lab FO']);

        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-PC-DC'.$suffix,
            'nama_alat' => 'PC Lab FO '.$suffix,
            'jenis' => 'Komputer',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);
        $item = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-PC-DC'.random_int(1000, 9999).$suffix,
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_INSTALLED,
        ]);

        $paired = DeviceAgentService::registerOrPair($item);
        $client = $paired['client'];

        // 1. List devices
        $this->withToken($token)
            ->getJson('/api/v1/devices?location_id='.$location->id)
            ->assertOk()
            ->assertJsonPath('data.0.id', $client->id);

        // 2. Per-PC unlock & clear
        $this->withToken($token)
            ->postJson("/api/v1/devices/{$client->id}/unlock", [
                'mode' => 'assigned',
                'borrower_name' => 'Pak Guru FO',
                'borrower_group' => 'GURU',
                'hours' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('data.unlock.mode', 'assigned')
            ->assertJsonPath('data.unlock.borrower_name', 'Pak Guru FO');

        $this->withToken($token)
            ->deleteJson("/api/v1/devices/{$client->id}/unlock")
            ->assertOk()
            ->assertJsonPath('data.unlock', null);

        // 3. Room unlock & clear
        $this->withToken($token)
            ->postJson('/api/v1/devices/room-unlock', [
                'location_id' => $location->id,
                'mode' => 'event',
                'borrower_name' => 'Ujian TKA FO',
                'hours' => 5,
            ])
            ->assertOk()
            ->assertJsonPath('affected_count', 1);

        $this->assertTrue($client->fresh()->isUnlockActive());

        $this->withToken($token)
            ->deleteJson('/api/v1/devices/room-unlock?location_id='.$location->id)
            ->assertOk()
            ->assertJsonPath('affected_count', 1);

        $this->assertFalse($client->fresh()->isUnlockActive());

        // 4. Policy per-PC & global policy
        $this->withToken($token)
            ->patchJson("/api/v1/devices/{$client->id}/policy", [
                'tracking_level_override' => 3,
                'auth_mode_override' => DeviceClient::AUTH_MODE_PASSWORD,
            ])
            ->assertOk()
            ->assertJsonPath('data.effective_tracking_level', 3)
            ->assertJsonPath('data.effective_auth_mode', DeviceClient::AUTH_MODE_PASSWORD);

        $this->withToken($token)
            ->patchJson('/api/v1/devices/global-policy', [
                'agent_auth_mode' => DeviceClient::AUTH_MODE_PASSWORD,
                'agent_default_level' => 2,
                'agent_popup_required' => true,
                'agent_sync_interval_sec' => 120,
            ])
            ->assertOk()
            ->assertJsonPath('policy.agent_auth_mode', DeviceClient::AUTH_MODE_PASSWORD)
            ->assertJsonPath('policy.agent_sync_interval_sec', 120);

        $this->assertSame(DeviceClient::AUTH_MODE_PASSWORD, (string) Setting::get('agent_auth_mode'));

        // 5. Agent release upload: tolak non-MZ (422)
        $badExe = UploadedFile::fake()->createWithContent('bad.exe', 'NOT_MZ_HEADER');
        $this->withToken($token)
            ->post('/api/v1/agent/releases', [
                'version' => '1.9.0-bad',
                'file' => $badExe,
            ])
            ->assertUnprocessable();

        // 6. Agent release upload: terima valid PE MZ (201) + GET current
        $ver = '1.9.8-api'.random_int(10, 99);
        $validExe = UploadedFile::fake()->createWithContent('LATEKAJE-Agent.exe', "\x4D\x5A\x90\x00API_RELEASE_TEST");
        $uploadResp = $this->withToken($token)
            ->post('/api/v1/agent/releases', [
                'version' => $ver,
                'changelog' => 'Rilis uji via API v1',
                'file' => $validExe,
            ])
            ->assertCreated()
            ->assertJsonPath('release.version', $ver)
            ->assertJsonPath('release.exists', true);

        $current = DeviceAgentReleaseService::currentRelease();
        if ($current !== null) {
            $this->createdReleasePaths[] = $current['relative_path'];
        }

        $this->withToken($token)
            ->getJson('/api/v1/agent/releases/current')
            ->assertOk()
            ->assertJsonPath('release.version', $ver)
            ->assertJsonPath('release.sha256', $uploadResp->json('release.sha256'));

        // 7. DELETE /api/v1/agent/releases/current: ditolak 403 tanpa scope releases:upload
        $this->resetAuthGuards();
        $readOnlyDeviceToken = $this->tokenFor($admin, ['devices:read']);
        $this->withToken($readOnlyDeviceToken)
            ->deleteJson('/api/v1/agent/releases/current')
            ->assertForbidden();

        // 8. DELETE /api/v1/agent/releases/current: sukses 200 dengan scope releases:upload
        $this->resetAuthGuards();
        $this->withToken($token)
            ->deleteJson('/api/v1/agent/releases/current')
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonStructure(['deleted', 'message']);

        $this->withToken($token)
            ->getJson('/api/v1/agent/releases/current')
            ->assertOk()
            ->assertJsonPath('release', null);

        // Hapus kedua kali saat sudah kosong -> 200 dengan deleted: false
        $this->withToken($token)
            ->deleteJson('/api/v1/agent/releases/current')
            ->assertOk()
            ->assertJsonPath('deleted', false);
    }

    public function test_manage_api_tokens_rbac_blocks_non_admins(): void
    {
        foreach (['staff', 'assistant', 'users'] as $deniedRole) {
            $this->flushSession();
            $this->resetAuthGuards();
            $user = $this->makeUser($deniedRole);
            $this->actingAs($user)
                ->get('/admin/api-tokens')
                ->assertForbidden();
        }
    }

    public function test_manage_api_tokens_lifecycle_for_admin(): void
    {
        $this->assertManageApiTokensLifecycleForRole('admin');
    }

    public function test_manage_api_tokens_lifecycle_for_superadmin(): void
    {
        $this->assertManageApiTokensLifecycleForRole('superadmin');
    }

    private function assertManageApiTokensLifecycleForRole(string $role): void
    {
        $user = $this->makeUser($role);

        $this->actingAs($user)
            ->get('/admin/api-tokens')
            ->assertOk()
            ->assertSee('Buat API Token Baru', false);

        $component = Livewire::test(ManageApiTokens::class)
            ->call('applyPreset', 'agent_ops')
            ->assertSet('selectedScopes', ApiScopes::presetScopes('agent_ops'))
            ->set('tokenName', 'Bot Ops '.strtoupper($role))
            ->set('expiryOption', '30')
            ->call('createToken')
            ->assertHasNoErrors();

        $plain = $component->get('plainTextToken');
        $this->assertIsString($plain);
        $this->assertStringContainsString('|', $plain);

        $tokenRecord = $user->tokens()->where('name', 'Bot Ops '.strtoupper($role))->firstOrFail();
        $this->assertNotNull($tokenRecord->expires_at);
        $this->assertSame(ApiScopes::presetScopes('agent_ops'), $tokenRecord->abilities);

        // Token hasil UI bisa dipakai autentikasi API v1!
        $this->flushSession();
        $this->resetAuthGuards();
        $this->withToken($plain)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('token_name', 'Bot Ops '.strtoupper($role));

        // Cabut token via UI
        $this->flushHeaders();
        $this->resetAuthGuards();
        $this->actingAs($user);
        $component->call('revokeToken', $tokenRecord->id);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenRecord->id]);
    }
}
