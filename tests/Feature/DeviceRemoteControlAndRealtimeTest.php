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
use App\Models\User;
use App\Services\DeviceAgentService;
use App\Services\DeviceRealtimeBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DeviceRemoteControlAndRealtimeTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role): User
    {
        $suffix = strtolower(Str::random(6));

        return User::create([
            'name' => 'RC User '.strtoupper($role).' '.$suffix,
            'email' => "rc.{$role}.{$suffix}@smkw9jepara.sch.id",
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => true,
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
            'kode_aset' => 'TJKT-RC-'.$suffix,
            'nama_alat' => 'PC Remote Test '.$suffix,
            'jenis' => 'Komputer',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);

        $item = AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $location->id,
            'nomor_seri_atau_qr' => 'TJKT-RC-'.random_int(10000, 99999).$suffix,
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
            'broadcasting.connections.reverb.app_id' => '999001',
            'broadcasting.connections.reverb.public.host' => 'inv.tjkt.smkw9jepara.sch.id',
            'broadcasting.connections.reverb.public.port' => 443,
            'broadcasting.connections.reverb.public.scheme' => 'https',
        ]);
    }

    public function test_broadcasting_auth_allows_own_channels_and_denies_cross_device_or_room(): void
    {
        $this->enableReverbConfig();

        $devA = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devB = $this->makeDevice('lab_kkpi', 'Lab KKPI');

        $socketId = '12345.67890';
        $ownDeviceChannel = "private-device.{$devA['client']->client_uid}";
        $ownRoomChannel = "private-device-room.{$devA['location']->id}";

        $expectedDeviceSig = hash_hmac('sha256', "{$socketId}:{$ownDeviceChannel}", 'test-reverb-secret');
        $this->withToken($devA['token'])
            ->postJson('/api/device/broadcasting/auth', [
                'socket_id' => $socketId,
                'channel_name' => $ownDeviceChannel,
            ])
            ->assertOk()
            ->assertExactJson([
                'auth' => "test-reverb-key:{$expectedDeviceSig}",
            ]);

        $expectedRoomSig = hash_hmac('sha256', "{$socketId}:{$ownRoomChannel}", 'test-reverb-secret');
        $this->withToken($devA['token'])
            ->postJson('/api/device/broadcasting/auth', [
                'socket_id' => $socketId,
                'channel_name' => $ownRoomChannel,
            ])
            ->assertOk()
            ->assertExactJson([
                'auth' => "test-reverb-key:{$expectedRoomSig}",
            ]);

        // Cross-device denied
        $this->withToken($devA['token'])
            ->postJson('/api/device/broadcasting/auth', [
                'socket_id' => $socketId,
                'channel_name' => "private-device.{$devB['client']->client_uid}",
            ])
            ->assertForbidden();

        // Cross-room denied
        $this->withToken($devA['token'])
            ->postJson('/api/device/broadcasting/auth', [
                'socket_id' => $socketId,
                'channel_name' => "private-device-room.{$devB['location']->id}",
            ])
            ->assertForbidden();

        // Monitor channel denied for device tokens
        $this->withToken($devA['token'])
            ->postJson('/api/device/broadcasting/auth', [
                'socket_id' => $socketId,
                'channel_name' => 'private-device-monitor',
            ])
            ->assertForbidden();

        // Invalid socket_id returns 422
        $this->withToken($devA['token'])
            ->postJson('/api/device/broadcasting/auth', [
                'socket_id' => 'not-valid',
                'channel_name' => $ownDeviceChannel,
            ])
            ->assertUnprocessable();

        // Disabled Reverb returns 503
        config(['broadcasting.default' => 'null']);
        $this->withToken($devA['token'])
            ->postJson('/api/device/broadcasting/auth', [
                'socket_id' => $socketId,
                'channel_name' => $ownDeviceChannel,
            ])
            ->assertStatus(503);
    }

    public function test_bootstrap_and_poll_include_realtime_screen_lock_force_logout_and_update_policy_hash(): void
    {
        Event::fake([DeviceMonitorUpdatedEvent::class]);
        $dev = $this->makeDevice('lab_tjkt', 'Lab TJKT');

        // Saat Reverb nonaktif: realtime = null
        config(['broadcasting.default' => 'null']);
        $this->withToken($dev['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('device.location_id', $dev['location']->id)
            ->assertJsonPath('policy.screen_lock', null)
            ->assertJsonPath('policy.force_logout_at', null)
            ->assertJsonPath('realtime', null);

        // Saat Reverb aktif: realtime terisi lengkap
        $this->enableReverbConfig();
        $initialHash = $dev['client']->policyHash();

        $this->withToken($dev['token'])
            ->getJson('/api/device/bootstrap')
            ->assertOk()
            ->assertJsonPath('device.location_id', $dev['location']->id)
            ->assertJsonPath('realtime.enabled', true)
            ->assertJsonPath('realtime.app_key', 'test-reverb-key')
            ->assertJsonPath('realtime.host', 'inv.tjkt.smkw9jepara.sch.id')
            ->assertJsonPath('realtime.port', 443)
            ->assertJsonPath('realtime.scheme', 'https')
            ->assertJsonPath('realtime.auth_path', '/api/device/broadcasting/auth')
            ->assertJsonPath('realtime.channels', [
                "private-device.{$dev['client']->client_uid}",
                "private-device-room.{$dev['location']->id}",
            ]);

        Event::assertDispatched(DeviceMonitorUpdatedEvent::class);

        // Aktifkan screen lock & force logout -> policy_hash berubah dan muncul di poll
        $lockUntil = now()->addMinutes(30);
        $logoutAt = now();
        $dev['client']->update([
            'screen_lock_until' => $lockUntil,
            'screen_lock_message' => 'Harap simak materi di depan',
            'screen_lock_by' => 'Pak Toolman',
            'force_logout_at' => $logoutAt,
        ]);
        $dev['client']->refresh();

        $this->assertNotSame($initialHash, $dev['client']->policyHash());

        $this->withToken($dev['token'])
            ->getJson('/api/device/poll')
            ->assertOk()
            ->assertJsonPath('policy_hash', $dev['client']->policyHash())
            ->assertJsonPath('screen_lock.active', true)
            ->assertJsonPath('screen_lock.message', 'Harap simak materi di depan')
            ->assertJsonPath('screen_lock.locked_by', 'Pak Toolman')
            ->assertJsonPath('force_logout_at', $logoutAt->toIso8601String());
    }

    public function test_tab1_displays_active_user_yellow_technician_badge_and_screen_lock_badge(): void
    {
        $staff = $this->makeUser('staff');
        $devUser = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devTech = $this->makeDevice('lab_tjkt', 'Lab TJKT');

        $devUser['client']->update([
            'last_seen_at' => now(),
            'screen_lock_until' => now()->addMinutes(20),
            'screen_lock_message' => 'Perhatikan penjelasan guru',
            'screen_lock_by' => $staff->name,
        ]);
        DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devUser['client']->id,
            'asset_item_id' => $devUser['item']->id,
            'borrower_code' => '250011',
            'borrower_name' => 'Ahmad Fauzi',
            'borrower_group' => 'XI TJKT A',
            'tracking_level' => 2,
            'started_at' => now()->subMinutes(10),
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $devTech['client']->update(['last_seen_at' => now()]);
        DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devTech['client']->id,
            'asset_item_id' => $devTech['item']->id,
            'borrower_code' => 'TEKNISI',
            'borrower_name' => 'Budi Maint',
            'borrower_group' => 'TEKNISI',
            'tracking_level' => 1,
            'started_at' => now()->subMinutes(5),
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $this->actingAs($staff)
            ->get('/admin/device-monitor')
            ->assertOk()
            ->assertSee('Aktif Dipakai')
            ->assertSee('Ahmad Fauzi · XI TJKT A')
            ->assertSee('lk-dm-badge-warning', false)
            ->assertSee('Mode Teknisi · Budi Maint')
            ->assertSee('Layar Dikunci')
            ->assertSee('Perhatikan penjelasan guru');
    }

    public function test_screen_lock_unlock_per_pc_and_per_room_dispatch_events_and_log(): void
    {
        $this->enableReverbConfig();
        Event::fake([DeviceCommandEvent::class, DeviceMonitorUpdatedEvent::class]);

        $admin = $this->makeUser('admin');
        $devA1 = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devA2 = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devAInactive = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devAInactive['client']->update(['is_active' => false]);
        $devB = $this->makeDevice('lab_kkpi', 'Lab KKPI');

        $this->actingAs($admin);

        // Lock Per-PC
        Livewire::test(DeviceMonitor::class)
            ->call('openLockModal', $devA1['client']->id)
            ->set('lockMessage', 'Istirahat sejenak')
            ->call('setLockDuration', 15)
            ->call('saveDeviceLock')
            ->assertHasNoErrors();

        $devA1['client']->refresh();
        $this->assertTrue($devA1['client']->isScreenLocked());
        $this->assertSame('Istirahat sejenak', $devA1['client']->screen_lock_message);
        $this->assertTrue(ActivityLog::where('action', 'device_client.screen_locked')->exists());

        Event::assertDispatched(DeviceCommandEvent::class, function (DeviceCommandEvent $e) use ($devA1): bool {
            return $e->scope === 'device'
                && $e->targetId === $devA1['client']->client_uid
                && $e->action === 'screen_lock';
        });

        // Unlock Per-PC
        Livewire::test(DeviceMonitor::class)
            ->call('unlockDeviceScreen', $devA1['client']->id)
            ->assertHasNoErrors();

        $devA1['client']->refresh();
        $this->assertFalse($devA1['client']->isScreenLocked());
        Event::assertDispatched(DeviceCommandEvent::class, fn (DeviceCommandEvent $e): bool => $e->action === 'screen_unlock');

        // Lock Per-Ruangan (hanya PC aktif di Lab TJKT)
        Livewire::test(DeviceMonitor::class)
            ->call('openRoomLockModal')
            ->set('roomLockLocationId', (string) $devA1['location']->id)
            ->set('roomLockMessage', 'Briefing Praktikum')
            ->call('setRoomLockDuration', 60)
            ->call('saveRoomLock')
            ->assertHasNoErrors();

        $this->assertTrue($devA1['client']->fresh()->isScreenLocked());
        $this->assertTrue($devA2['client']->fresh()->isScreenLocked());
        $this->assertFalse($devAInactive['client']->fresh()->isScreenLocked());
        $this->assertFalse($devB['client']->fresh()->isScreenLocked());

        Event::assertDispatched(DeviceCommandEvent::class, function (DeviceCommandEvent $e) use ($devA1): bool {
            return $e->scope === 'room'
                && $e->targetId === (string) $devA1['location']->id
                && $e->action === 'screen_lock';
        });

        // Clear Lock Per-Ruangan
        Livewire::test(DeviceMonitor::class)
            ->call('openRoomLockModal')
            ->set('roomLockLocationId', (string) $devA1['location']->id)
            ->call('clearRoomLock')
            ->assertHasNoErrors();

        $this->assertFalse($devA1['client']->fresh()->isScreenLocked());
        $this->assertFalse($devA2['client']->fresh()->isScreenLocked());
    }

    public function test_force_logout_per_pc_and_per_room_closes_only_offline_sessions_and_clears_unlock(): void
    {
        $this->enableReverbConfig();
        Event::fake([DeviceCommandEvent::class, DeviceMonitorUpdatedEvent::class]);

        $staff = $this->makeUser('staff');
        $devOnline = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devOffline = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $devOtherRoom = $this->makeDevice('lab_kkpi', 'Lab KKPI');

        $devOnline['client']->update([
            'last_seen_at' => now(),
            'unlock_mode' => DeviceClient::UNLOCK_MODE_EVENT,
            'unlock_borrower_name' => 'TKA Sesi 1',
            'unlock_until' => now()->addHours(2),
        ]);
        $sessionOnline = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devOnline['client']->id,
            'asset_item_id' => $devOnline['item']->id,
            'borrower_code' => '1001',
            'borrower_name' => 'Siswa Online',
            'tracking_level' => 1,
            'started_at' => now()->subMinutes(15),
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $devOffline['client']->update([
            'last_seen_at' => now()->subMinutes(5),
            'unlock_mode' => DeviceClient::UNLOCK_MODE_ASSIGNED,
            'unlock_borrower_name' => 'User Offline',
            'unlock_until' => now()->addHours(2),
        ]);
        $sessionOffline = DeviceUsageSession::create([
            'session_uuid' => (string) Str::uuid(),
            'device_client_id' => $devOffline['client']->id,
            'asset_item_id' => $devOffline['item']->id,
            'borrower_code' => '1002',
            'borrower_name' => 'Siswa Offline',
            'tracking_level' => 1,
            'started_at' => now()->subMinutes(30),
            'end_reason' => DeviceUsageSession::END_REASON_ACTIVE,
            'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
        ]);

        $this->actingAs($staff);

        // Force logout Per-PC (offline) -> sesi langsung ditutup force_logout, unlock dibersihkan
        Livewire::test(DeviceMonitor::class)
            ->call('forceLogoutDevice', $devOffline['client']->id)
            ->assertHasNoErrors();

        $devOffline['client']->refresh();
        $sessionOffline->refresh();
        $this->assertNotNull($devOffline['client']->force_logout_at);
        $this->assertFalse($devOffline['client']->isUnlockActive());
        $this->assertNotNull($sessionOffline->ended_at);
        $this->assertSame(DeviceUsageSession::END_REASON_FORCE_LOGOUT, $sessionOffline->end_reason);

        // Force logout Per-Ruangan -> PC online diberi force_logout_at & unlock dicabut, sesi tetap terbuka untuk agent
        Livewire::test(DeviceMonitor::class)
            ->call('openRoomLogoutModal')
            ->set('roomLogoutLocationId', (string) $devOnline['location']->id)
            ->call('forceLogoutRoom')
            ->assertHasNoErrors();

        $devOnline['client']->refresh();
        $sessionOnline->refresh();
        $this->assertNotNull($devOnline['client']->force_logout_at);
        $this->assertFalse($devOnline['client']->isUnlockActive());
        $this->assertNull($sessionOnline->ended_at);
        $this->assertSame(DeviceUsageSession::END_REASON_ACTIVE, $sessionOnline->end_reason);
        $this->assertNull($devOtherRoom['client']->fresh()->force_logout_at);

        Event::assertDispatched(DeviceCommandEvent::class, function (DeviceCommandEvent $e) use ($devOnline): bool {
            return $e->scope === 'room'
                && $e->targetId === (string) $devOnline['location']->id
                && $e->action === 'force_logout';
        });
    }

    public function test_broadcaster_fails_safely_when_reverb_throws_exception(): void
    {
        $this->enableReverbConfig();

        $mockManager = \Mockery::mock(BroadcastManager::class);
        $mockManager->shouldReceive('event')->andThrow(new RuntimeException('Reverb down simulated'));
        $this->app->instance(BroadcastManager::class, $mockManager);
        $this->app->instance(\Illuminate\Contracts\Broadcasting\Factory::class, $mockManager);

        $dev = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $result = DeviceRealtimeBroadcaster::sendDeviceCommand($dev['client'], 'screen_lock');

        $this->assertFalse($result);
    }

    public function test_sync_sessions_accepts_force_logout_end_reason_and_tab2_renders_label(): void
    {
        $admin = $this->makeUser('admin');
        $dev = $this->makeDevice('lab_tjkt', 'Lab TJKT');
        $uuid = (string) Str::uuid();

        $this->withToken($dev['token'])
            ->postJson('/api/device/sessions/sync', [
                'sessions' => [
                    [
                        'session_uuid' => $uuid,
                        'borrower_code' => '250099',
                        'borrower_name' => 'Siswa Force Logout',
                        'borrower_group' => 'XII TJKT A',
                        'tracking_level' => 1,
                        'started_at' => now()->subMinutes(20)->toIso8601String(),
                        'ended_at' => now()->subMinutes(5)->toIso8601String(),
                        'duration_minutes' => 15,
                        'end_reason' => DeviceUsageSession::END_REASON_FORCE_LOGOUT,
                        'sync_source' => DeviceUsageSession::SYNC_SOURCE_ONLINE,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('accepted_uuids.0', $uuid);

        $this->assertDatabaseHas('device_usage_sessions', [
            'session_uuid' => $uuid,
            'end_reason' => DeviceUsageSession::END_REASON_FORCE_LOGOUT,
        ]);

        $this->actingAs($admin);
        Livewire::test(DeviceMonitor::class)
            ->call('setTab', DeviceMonitor::TAB_SESSIONS)
            ->assertSee('Logout Paksa');
    }

    public function test_rbac_denies_assistant_and_borrower_on_remote_control_actions(): void
    {
        $dev = $this->makeDevice('lab_tjkt', 'Lab TJKT');

        foreach (['assistant', 'users'] as $deniedRole) {
            $user = $this->makeUser($deniedRole);
            $this->actingAs($user);

            Livewire::test(DeviceMonitor::class)
                ->assertForbidden();
        }

        $this->assertFalse($dev['client']->fresh()->isScreenLocked());
    }

    public function test_ws_listener_uses_public_reverb_config_and_subscribes_device_monitor_without_hardcoded_8446(): void
    {
        $this->enableReverbConfig();

        $staff = $this->makeUser('staff');
        $res = $this->actingAs($staff)->get('/admin');

        $res->assertOk();
        $res->assertDontSee('8446', false);
        $res->assertSee('inv.tjkt.smkw9jepara.sch.id', false);
        $res->assertSee('device-monitor', false);
        $res->assertSee('.monitor.updated', false);
        $res->assertSee('/broadcasting/auth', false);
    }
}
