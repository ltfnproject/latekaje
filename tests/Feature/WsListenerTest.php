<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class WsListenerTest extends TestCase
{
    private function resolveStaffOrAdminUser(): User
    {
        return User::where('email', 'admin@latekaje.net')->first()
            ?? User::where('email', 'admin@gmail.com')->first()
            ?? User::whereIn('role', ['superadmin', 'admin', 'staff'])->where('is_active', true)->firstOrFail();
    }

    private function resolveBorrowerUser(): User
    {
        $borrower = User::where('role', 'users')
            ->where('is_active', true)
            ->where('must_change_password', false)
            ->first();

        if ($borrower) {
            return $borrower;
        }

        return User::create([
            'name' => 'Siswa Uji WS',
            'email' => 'ws-siswa-test@smkw9jepara.sch.id',
            'code' => '99887766',
            'password' => 'P@ssw0rdAman99!',
            'role' => 'users',
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    public function test_ws_listener_renders_local_bundle_for_staff_when_reverb_active(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'latekaje-test-reverb-key',
        ]);

        $staff = $this->resolveStaffOrAdminUser();

        $res = $this->actingAs($staff)->get('/admin');

        $res->assertOk();
        $res->assertSee('latekaje-lab', false);
        $res->assertSee('/js/vendor/pusher.min.js', false);
        $res->assertSee('/js/vendor/laravel-echo.iife.js', false);
        $res->assertSee('window.Echo = echo;', false);
        $res->assertDontSee('cdn.jsdelivr.net', false);
    }

    public function test_ws_listener_hidden_from_borrower_even_when_reverb_active(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'latekaje-test-reverb-key',
        ]);

        $borrower = $this->resolveBorrowerUser();

        $res = $this->actingAs($borrower)->get('/admin');

        $res->assertOk();
        $res->assertDontSee('latekaje-lab', false);
        $res->assertDontSee('pusher.min.js', false);
        $res->assertDontSee('laravel-echo.iife.js', false);
    }

    public function test_ws_listener_not_loaded_for_staff_when_reverb_inactive(): void
    {
        $staff = $this->resolveStaffOrAdminUser();

        // Case A: default driver is not reverb
        config([
            'broadcasting.default' => 'null',
            'broadcasting.connections.reverb.key' => 'latekaje-test-reverb-key',
        ]);

        $resNullDriver = $this->actingAs($staff)->get('/admin');
        $resNullDriver->assertOk();
        $resNullDriver->assertDontSee('latekaje-lab', false);
        $resNullDriver->assertDontSee('pusher.min.js', false);

        // Case B: driver is reverb, but key is empty
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => '',
        ]);

        $resEmptyKey = $this->actingAs($staff)->get('/admin');
        $resEmptyKey->assertOk();
        $resEmptyKey->assertDontSee('latekaje-lab', false);
        $resEmptyKey->assertDontSee('pusher.min.js', false);
    }
}
