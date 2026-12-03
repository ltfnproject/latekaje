<?php

namespace Tests\Feature;

use App\Filament\Pages\ScanLookup;
use App\Filament\Resources\AssetItems\AssetItemResource;
use App\Filament\Resources\AssetItems\Pages\EditAssetItem;
use App\Filament\Resources\BulkStocks\BulkStockResource;
use App\Filament\Resources\BulkStocks\Pages\EditBulkStock;
use App\Filament\Resources\Kits\KitResource;
use App\Filament\Resources\Kits\Pages\EditKit;
use App\Filament\Resources\Loans\Pages\CreateLoan;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\UserResource;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Group;
use App\Models\Kit;
use App\Models\KitItem;
use App\Models\Location;
use App\Models\Member;
use App\Models\User;
use App\Services\MemberAccountSync;
use Livewire\Livewire;
use Tests\TestCase;

class UnifiedAccountManagementTest extends TestCase
{
    public function test_default_email_uses_smkw9_domain_and_member_nav_is_unified(): void
    {
        $this->assertFalse(MemberResource::shouldRegisterNavigation(), 'Menu Anggota terpisah harus disembunyikan');

        Group::firstOrCreate(['key' => 'x_tjkt_a'], ['label' => 'X TJKT A']);
        $member = Member::create([
            'code' => '998123',
            'name' => 'Siswa Domain SMKW9',
            'group' => 'X TJKT A',
            'member_type' => Member::TYPE_STUDENT,
            'birth_date' => '2009-04-15',
            'aktif' => true,
        ]);

        $user = null;

        try {
            $user = MemberAccountSync::provisionAccountForMember($member);

            $this->assertSame('998123@smkw9jepara.sch.id', $user->email);
            $this->assertSame('users', $user->role);
            $this->assertSame($member->id, $user->member_id);
        } finally {
            $user?->delete();
            $member->delete();
        }
    }

    public function test_toolman_and_kkk_rbac_isolation_and_prakerin_promotion_demotion(): void
    {
        $superadmin = User::where('role', 'superadmin')->firstOrFail();

        $kkk = User::updateOrCreate(
            ['email' => 'uam-kkk@smkw9jepara.sch.id'],
            ['name' => 'KKK Uji Akun', 'code' => 'UAMKKK01', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'uam-toolman@smkw9jepara.sch.id'],
            ['name' => 'Toolman Uji Akun', 'code' => 'UAMSTF01', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $prakerin = User::updateOrCreate(
            ['email' => 'uam-prakerin@smkw9jepara.sch.id'],
            ['name' => 'Prakerin Uji Akun', 'code' => 'UAMAST01', 'password' => 'secret1234', 'role' => 'assistant', 'is_active' => true, 'must_change_password' => false],
        );

        Group::firstOrCreate(['key' => 'xi_tjkt_a'], ['label' => 'XI TJKT A']);
        $studentMember = Member::updateOrCreate(
            ['code' => 'UAMSTU01'],
            ['name' => 'Siswa Uji Promosi', 'group' => 'XI TJKT A', 'member_type' => Member::TYPE_STUDENT, 'birth_date' => '2008-05-10', 'aktif' => true],
        );
        $studentUser = User::updateOrCreate(
            ['email' => 'uamstu01@smkw9jepara.sch.id'],
            [
                'name' => 'Siswa Uji Promosi',
                'code' => 'UAMSTU01',
                'member_id' => $studentMember->id,
                'password' => '10052008',
                'role' => 'users',
                'is_active' => true,
                'must_change_password' => false,
            ],
        );

        $createdByToolman = null;

        try {
            // 1. Prakerin & Peminjam ditolak 403 akses menu Akun & Pengguna
            $this->actingAs($prakerin)->get('/admin/user-resource/users')->assertForbidden();
            $this->flushSession();
            $this->actingAs($studentUser)->get('/admin/user-resource/users')->assertForbidden();

            // 2. Toolman: hanya melihat assistant & users (TIDAK melihat superadmin, KKK, Toolman)
            $this->flushSession();
            $this->actingAs($toolman);
            $this->get('/admin/user-resource/users')->assertOk()->assertSee('Siswa Uji Promosi');

            $visibleToToolman = UserResource::getEloquentQuery()->pluck('id')->all();
            $this->assertContains($studentUser->id, $visibleToToolman);
            $this->assertContains($prakerin->id, $visibleToToolman);
            $this->assertNotContains($superadmin->id, $visibleToToolman);
            $this->assertNotContains($kkk->id, $visibleToToolman);
            $this->assertNotContains($toolman->id, $visibleToToolman);

            // Toolman ditolak edit/hapus Super Admin, KKK, & Toolman lain; tidak boleh hapus permanen
            $this->assertFalse($toolman->can('update', $superadmin));
            $this->assertFalse($toolman->can('update', $kkk));
            $this->assertFalse($toolman->can('update', $toolman));
            $this->assertFalse($toolman->can('delete', $studentUser));

            // Toolman BOLEH buat akun peminjam baru (email otomatis @smkw9jepara.sch.id)
            Livewire::test(CreateUser::class)
                ->fillForm([
                    'name' => 'Siswa Baru Toolman',
                    'code' => 'UAMNEW01',
                    'email' => 'uamnew01@smkw9jepara.sch.id',
                    'role' => 'users',
                    'is_active' => true,
                    'member_type' => Member::TYPE_STUDENT,
                    'member_group' => 'XI TJKT A',
                    'member_birth_date' => '2009-01-20',
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $createdByToolman = User::where('code', 'UAMNEW01')->firstOrFail();
            $this->assertSame('users', $createdByToolman->role);
            $this->assertSame('uamnew01@smkw9jepara.sch.id', $createdByToolman->email);
            $this->assertNotNull($createdByToolman->member_id);

            // Toolman BOLEH mempromosikan Siswa -> Admin Prakerin (member_id & kelas XI TJKT A tetap utuh!)
            Livewire::test(EditUser::class, ['record' => $studentUser->getRouteKey()])
                ->fillForm([
                    'role' => 'assistant',
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $studentUser->refresh();
            $this->assertSame('assistant', $studentUser->role);
            $this->assertSame($studentMember->id, $studentUser->member_id, 'promosi ke Prakerin tidak boleh menghapus tautan Member');
            $this->assertSame('XI TJKT A', $studentUser->resolvedMember()?->group);

            // Toolman BOLEH menurunkan kembali Admin Prakerin -> Peminjam
            Livewire::test(EditUser::class, ['record' => $studentUser->getRouteKey()])
                ->fillForm([
                    'role' => 'users',
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame('users', $studentUser->fresh()->role);

            // Toolman TIDAK boleh eskalasi ke role staff / admin / superadmin
            $this->assertFalse(in_array('staff', \App\Policies\UserPolicy::assignableRoles($toolman), true));
            $this->assertFalse(in_array('admin', \App\Policies\UserPolicy::assignableRoles($toolman), true));
            $this->assertFalse(in_array('superadmin', \App\Policies\UserPolicy::assignableRoles($toolman), true));

            // 3. KKK: melihat semua kecuali Super Admin, boleh kelola Toolman/Prakerin/Peminjam, ditolak sentuh Super Admin
            $this->flushSession();
            $this->actingAs($kkk);
            $this->get('/admin/user-resource/users')->assertOk();

            $visibleToKkk = UserResource::getEloquentQuery()->pluck('id')->all();
            $this->assertNotContains($superadmin->id, $visibleToKkk);
            $this->assertContains($toolman->id, $visibleToKkk);
            $this->assertContains($studentUser->id, $visibleToKkk);

            $this->assertFalse($kkk->can('update', $superadmin));
            $this->assertFalse($kkk->can('delete', $superadmin));
            $this->assertTrue($kkk->can('update', $toolman));
            $this->assertTrue($kkk->can('delete', $studentUser));
        } finally {
            if ($createdByToolman) {
                $mId = $createdByToolman->member_id;
                ActivityLog::where('subject_type', 'User')->where('subject_id', $createdByToolman->id)->delete();
                $createdByToolman->delete();
                if ($mId) {
                    Member::whereKey($mId)->delete();
                }
            }
            ActivityLog::where('subject_type', 'User')->whereIn('subject_id', [$studentUser->id, $prakerin->id, $toolman->id, $kkk->id])->delete();
            $studentUser->delete();
            $studentMember->delete();
            $prakerin->delete();
            $toolman->delete();
            $kkk->delete();
        }
    }

    public function test_kkk_and_toolman_can_self_fill_borrower_in_checkout_cart(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'uam-self-kkk@smkw9jepara.sch.id'],
            ['name' => 'Pak Lutfi KKK', 'code' => 'NIP198801', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'uam-self-stf@smkw9jepara.sch.id'],
            ['name' => 'Mas Toolman', 'code' => 'KAR202001', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );

        try {
            $this->actingAs($kkk);
            Livewire::test(CreateLoan::class)
                ->call('borrowForSelf')
                ->assertSet('borrowerName', 'Pak Lutfi KKK')
                ->assertSet('borrowerCode', 'NIP198801')
                ->assertSet('group', 'GURU');

            $this->flushSession();
            $this->actingAs($toolman);
            Livewire::test(CreateLoan::class)
                ->call('borrowForSelf')
                ->assertSet('borrowerName', 'Mas Toolman')
                ->assertSet('borrowerCode', 'KAR202001')
                ->assertSet('group', 'KARYAWAN');

            // Halaman Tentang Aplikasi v4 menyesuaikan hak akses & panduan tiap peran
            $this->get('/admin/about-app')
                ->assertOk()
                ->assertSee('Fitur & Menu Sesuai Hak Akses Anda', false)
                ->assertSee('Rotasi Admin Prakerin')
                ->assertSee('PHP Runtime')
                ->assertSee('Lutfi Nurohman - LTFN Project')
                ->assertSee('Alfin (Toolman TJKT)')
                ->assertSee('TJKT SMK Walisongo Pecangaan')
                ->assertDontSee('Crafted by Alfin')
                ->assertDontSee('ACL kustom');

            $this->flushSession();
            $this->actingAs($kkk)
                ->get('/admin/about-app')
                ->assertOk()
                ->assertSee('Sumber Anggaran & Barang Masuk')
                ->assertSee('Delegasi Toolman & Mode Ketat')
                ->assertDontSee('ACL kustom');

            $borrower = User::where('role', 'users')->where('is_active', true)->where('must_change_password', false)->first();
            if ($borrower) {
                $this->flushSession();
                $this->actingAs($borrower)
                    ->get('/admin/about-app')
                    ->assertOk()
                    ->assertSee('Pinjam Alat Mandiri via Kamera HP')
                    ->assertSee('Tata Tertib Peminjaman TJKT')
                    ->assertDontSee('PHP Runtime')
                    ->assertDontSee('Sumber Anggaran & Barang Masuk')
                    ->assertDontSee('Rotasi Admin Prakerin');
            }
        } finally {
            $kkk->delete();
            $toolman->delete();
        }
    }

    public function test_scan_lookup_resolves_unit_micro_code_kit_bulk_and_enforces_privacy(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'uam-scan-kkk@smkw9jepara.sch.id'],
            ['name' => 'KKK Scan Lookup', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'uam-scan-usr@smkw9jepara.sch.id'],
            ['name' => 'Siswa Scan Lookup', 'code' => 'UAMSCN01', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $iotCat = AssetCategory::where('code', 'IOT')->firstOrFail();
        $kblCat = AssetCategory::where('code', 'KBL')->firstOrFail();

        $sensorAsset = Asset::create([
            'category_id' => $iotCat->id,
            'nama_alat' => 'Sensor DHT22 Uji Lookup',
            'spesifikasi' => '3.3V-5V Digital Temp & Humidity',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => false,
        ]);
        $cableAsset = Asset::create([
            'category_id' => $kblCat->id,
            'nama_alat' => 'Patchcord Uji Lookup',
            'spesifikasi' => 'UTP Cat6 1m',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
        ]);

        $unit = AssetItem::create([
            'asset_id' => $sensorAsset->id,
            'nomor_seri_atau_qr' => 'TJKT-IOT-7766',
            'serial_number_pabrik' => 'SN-DHT-7766',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
            'storage_spot' => 'Box Sensor 7',
            'purchase_price' => 45000,
        ]);
        $bulk = BulkStock::create([
            'asset_id' => $cableAsset->id,
            'container_qr' => 'TJKT-KBL-7766',
            'label' => 'Box Patchcord Lookup',
            'location_id' => $gudang->id,
            'total_qty' => 8,
            'available_qty' => 8,
            'borrowed_qty' => 0,
        ]);
        $kit = Kit::create([
            'name' => 'Kit IoT Lookup',
            'location_id' => $gudang->id,
            'is_active' => true,
        ]);
        $kit->items()->create(['item_type' => KitItem::TYPE_UNIT, 'asset_item_id' => $unit->id, 'quantity' => 1]);
        $kit->items()->create(['item_type' => KitItem::TYPE_BULK, 'bulk_stock_id' => $bulk->id, 'quantity' => 2]);

        try {
            // 1. Peminjam bisa cek unit via kode pendek stiker Micro 12x12mm (IOT-7766), TIDAK melihat harga perolehan & TIDAK melihat tombol Setting Scanner
            $this->actingAs($borrower);
            $this->get('/admin/scan-lookup?code=IOT-7766')
                ->assertOk()
                ->assertSee('Sensor DHT22 Uji Lookup')
                ->assertSee('3.3V-5V Digital Temp & Humidity')
                ->assertSee('wire:ignore', false)
                ->assertDontSee('Setting Scanner')
                ->assertDontSee('Harga Perolehan')
                ->assertDontSee('45.000');

            // 2. Peminjam bisa cek Kit & Wadah Massal via Livewire lookupCode, dan input otomatis dikosongkan setelah scan/Enter
            Livewire::test(ScanLookup::class)
                ->set('codeInput', $kit->code)
                ->call('lookupCode')
                ->assertSet('codeInput', '')
                ->assertDispatched('lk-cart-beep')
                ->assertSee('Kit IoT Lookup')
                ->assertSee('TJKT-IOT-7766')
                ->set('codeInput', $bulk->container_qr)
                ->call('lookupCode')
                ->assertSet('codeInput', '')
                ->assertSee('Box Patchcord Lookup')
                ->assertSee('8 pcs')
                ->set('codeInput', 'KODE-TIDAK-ADA-999')
                ->call('lookupCode')
                ->assertSet('codeInput', '')
                ->assertDispatched('lk-lookup-refocus')
                ->assertSee('tidak ditemukan');

            // 3. KKK (Petugas) melihat harga perolehan, tombol Setting Scanner Deli ES228WB, & seluruh 27 aset barcode PNG tersedia
            $this->flushSession();
            $this->actingAs($kkk)
                ->get('/admin/scan-lookup?code=TJKT-IOT-7766')
                ->assertOk()
                ->assertSee('Harga Perolehan')
                ->assertSee('45.000')
                ->assertSee('Setting Scanner')
                ->assertSee('Deli ES228WB')
                ->assertSee('Mode Wireless 2.4G')
                ->assertSee('Sleep 1 Menit')
                ->assertSee('Sleep 30 Menit');

            $this->actingAs($kkk)
                ->get('/admin/loans/create')
                ->assertOk()
                ->assertSee('Setting Scanner')
                ->assertSee('wire:ignore', false);

            $expectedBarcodes = [
                'wireless-24g', 'pair-24g', 'wireless-bluetooth', 'pair-bluetooth', 'bt-speed-normal', 'bt-speed-low',
                'sleep-1m', 'sleep-30m', 'sleep-5m', 'sleep-10m', 'battery-status',
                'terminator-cr', 'terminator-crlf', 'terminator-tab', 'terminator-none', 'factory-reset',
                'read-manual', 'read-continuous', 'read-all-barcodes', 'read-default',
                'sound-on', 'sound-off',
                'mode-normal', 'mode-counting', 'data-upload', 'data-count', 'data-clear',
            ];
            foreach ($expectedBarcodes as $slug) {
                $path = public_path("images/scanner/es228wb/{$slug}.png");
                $this->assertFileExists($path, "Barcode PNG {$slug}.png wajib tersedia");
                $this->assertGreaterThan(100, filesize($path));
            }
        } finally {
            ActivityLog::where('subject_type', 'Kit')->where('subject_id', $kit->id)->delete();
            $kit->delete();
            $bulk->delete();
            $unit->delete();
            $sensorAsset->delete();
            $cableAsset->delete();
            $kkk->delete();
            $borrower->delete();
        }
    }

    public function test_borrower_dashboard_displays_personal_widgets_and_catalog_availability_safely(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'uam-dash-kkk@smkw9jepara.sch.id'],
            ['name' => 'KKK Dash Uji', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $memberA = Member::updateOrCreate(
            ['code' => 'UAMDASH01'],
            ['name' => 'Siswa Dashboard A', 'group' => 'XI TJKT A', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );
        $memberB = Member::updateOrCreate(
            ['code' => 'UAMDASH02'],
            ['name' => 'Siswa Dashboard B Rahasia', 'group' => 'XI TJKT B', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );

        $borrowerA = User::updateOrCreate(
            ['email' => 'uam-dash-a@smkw9jepara.sch.id'],
            [
                'name' => 'Siswa Dashboard A',
                'code' => 'UAMDASH01',
                'member_id' => $memberA->id,
                'password' => 'secret1234',
                'role' => 'users',
                'is_active' => true,
                'must_change_password' => false,
            ],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();

        $readyAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Router Dashboard Uji Tersedia',
            'spesifikasi' => '5x Gigabit Ethernet',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => false,
        ]);
        $installedOnlyAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Core Switch Server Terpasang Rahasia',
            'spesifikasi' => 'Terpasang tetap di Server Room',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => true,
        ]);

        $readyUnit = AssetItem::create([
            'asset_id' => $readyAsset->id,
            'nomor_seri_atau_qr' => 'TJKT-NET-8891',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
            'purchase_price' => 1750000,
        ]);
        $readyUnit2 = AssetItem::create([
            'asset_id' => $readyAsset->id,
            'nomor_seri_atau_qr' => 'TJKT-NET-8893',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
            'purchase_price' => 1750000,
        ]);
        $installedUnit = AssetItem::create([
            'asset_id' => $installedOnlyAsset->id,
            'nomor_seri_atau_qr' => 'TJKT-NET-8892',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_INSTALLED,
            'location_id' => $gudang->id,
            'purchase_price' => 9500000,
        ]);

        $loanA = \App\Models\Loan::create([
            'loan_code' => 'PNJ-2026-8891',
            'asset_item_id' => $readyUnit->id,
            'member_id' => $memberA->id,
            'code' => $memberA->code,
            'borrower_name' => $memberA->name,
            'group' => $memberA->group,
            'loan_type' => \App\Models\Loan::TYPE_DAILY,
            'status' => \App\Models\Loan::STATUS_ACTIVE,
            'tanggal_pinjam' => now()->subHours(2),
        ]);
        $loanB = \App\Models\Loan::create([
            'loan_code' => 'PNJ-2026-8892',
            'asset_item_id' => null,
            'member_id' => $memberB->id,
            'code' => $memberB->code,
            'borrower_name' => $memberB->name,
            'group' => $memberB->group,
            'loan_type' => \App\Models\Loan::TYPE_DAILY,
            'status' => \App\Models\Loan::STATUS_ACTIVE,
            'tanggal_pinjam' => now()->subHours(1),
        ]);

        try {
            // 1. Peminjam melihat 3 widget dashboard peminjam, melihat pinjamannya sendiri & ketersediaan operasional,
            //    TIDAK melihat pinjaman siswa lain, unit terpasang permanen, maupun harga Rp
            $this->actingAs($borrowerA);
            $this->assertTrue(\App\Filament\Widgets\BorrowerWelcomeWidget::canView());
            $this->assertTrue(\App\Filament\Widgets\BorrowerActiveLoansWidget::canView());
            $this->assertTrue(\App\Filament\Widgets\BorrowerCatalogAvailabilityWidget::canView());

            $this->get('/admin')
                ->assertOk()
                ->assertSee('Siswa Dashboard A')
                ->assertSee('Pinjam Alat')
                ->assertSee('Cek Alat (Scan QR)')
                ->assertSee('Tanggungan & Pengajuan Aktif Saya')
                ->assertSee('PNJ-2026-8891')
                ->assertSee('Cek Ketersediaan Alat TJKT')
                ->assertDontSee('PNJ-2026-8892')
                ->assertDontSee('Siswa Dashboard B Rahasia')
                ->assertDontSee('Core Switch Server Terpasang Rahasia')
                ->assertDontSee('1.750.000')
                ->assertDontSee('9.500.000');

            // 2. Uji tabel ketersediaan lewat Livewire search (1 sedang dipinjam, 1 masih tersedia -> 1 / 2 unit)
            Livewire::test(\App\Filament\Widgets\BorrowerCatalogAvailabilityWidget::class)
                ->searchTable('Router Dashboard Uji Tersedia')
                ->assertSee('Router Dashboard Uji Tersedia')
                ->assertSee('Tersedia 1 / 2 unit')
                ->assertDontSee('Core Switch Server Terpasang Rahasia');

            // 3. KKK/Staff TIDAK melihat widget peminjam
            $this->flushSession();
            $this->actingAs($kkk);
            $this->assertFalse(\App\Filament\Widgets\BorrowerWelcomeWidget::canView());
            $this->assertFalse(\App\Filament\Widgets\BorrowerActiveLoansWidget::canView());
            $this->assertFalse(\App\Filament\Widgets\BorrowerCatalogAvailabilityWidget::canView());
        } finally {
            $loanA->delete();
            $loanB->delete();
            $readyUnit->delete();
            $readyUnit2->delete();
            $installedUnit->delete();
            $readyAsset->delete();
            $installedOnlyAsset->delete();
            $borrowerA->delete();
            $memberA->delete();
            $memberB->delete();
            $kkk->delete();
        }
    }

    public function test_edit_pages_redirect_back_to_scan_lookup_or_originating_index_safely(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'uam-redir-kkk@smkw9jepara.sch.id'],
            ['name' => 'KKK Redirect Uji', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $iotCat = AssetCategory::where('code', 'IOT')->firstOrFail();
        $kblCat = AssetCategory::where('code', 'KBL')->firstOrFail();

        $sensorAsset = Asset::create([
            'category_id' => $iotCat->id,
            'nama_alat' => 'ESP32 Redirect Uji',
            'spesifikasi' => 'WiFi + BLE',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);
        $cableAsset = Asset::create([
            'category_id' => $kblCat->id,
            'nama_alat' => 'Patchcord Redirect Uji',
            'spesifikasi' => 'Cat6 1m',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
        ]);

        $unit = AssetItem::create([
            'asset_id' => $sensorAsset->id,
            'nomor_seri_atau_qr' => 'TJKT-IOT-8811',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
            'storage_spot' => 'Rak Awal',
        ]);
        $bulk = BulkStock::create([
            'asset_id' => $cableAsset->id,
            'container_qr' => 'TJKT-KBL-8811',
            'label' => 'Box Redirect Awal',
            'location_id' => $gudang->id,
            'total_qty' => 5,
            'available_qty' => 5,
            'borrowed_qty' => 0,
            'damaged_qty' => 0,
            'storage_spot' => 'Rak KBL 1',
        ]);
        $kit = Kit::create([
            'code' => 'TJKT-KIT-8811',
            'name' => 'Kit Redirect Awal',
            'location_id' => $gudang->id,
            'storage_spot' => 'Box Kit 1',
            'is_active' => true,
        ]);

        try {
            $this->actingAs($kkk);

            // 1. ScanLookup menyertakan ?return_to= menuju /admin/scan-lookup?code=... untuk Unit, Wadah Massal, & Kit
            $unitLookup = Livewire::test(ScanLookup::class)->call('lookupCode', $unit->nomor_seri_atau_qr);
            $unitEditUrl = (string) ($unitLookup->get('result')['edit_url'] ?? '');
            $this->assertStringContainsString('return_to=', $unitEditUrl);
            $this->assertStringContainsString(urlencode('/admin/scan-lookup?code=TJKT-IOT-8811'), $unitEditUrl);

            $bulkLookup = Livewire::test(ScanLookup::class)->call('lookupCode', $bulk->container_qr);
            $bulkEditUrl = (string) ($bulkLookup->get('result')['edit_url'] ?? '');
            $this->assertStringContainsString('return_to=', $bulkEditUrl);
            $this->assertStringContainsString(urlencode('/admin/scan-lookup?code=TJKT-KBL-8811'), $bulkEditUrl);

            $kitLookup = Livewire::test(ScanLookup::class)->call('lookupCode', $kit->code);
            $kitEditUrl = (string) ($kitLookup->get('result')['edit_url'] ?? '');
            $this->assertStringContainsString('return_to=', $kitEditUrl);
            $this->assertStringContainsString(urlencode('/admin/scan-lookup?code=TJKT-KIT-8811'), $kitEditUrl);

            // 2. Edit Unit dari ScanLookup (termasuk jika kode QR diubah) -> kembali ke /admin/scan-lookup?code=<KODE_BARU>
            Livewire::withQueryParams(['return_to' => '/admin/scan-lookup?code=TJKT-IOT-8811'])
                ->test(EditAssetItem::class, ['record' => $unit->id])
                ->fillForm([
                    'nomor_seri_atau_qr' => 'TJKT-IOT-8812',
                    'storage_spot' => 'Rak Baru B2',
                ])
                ->call('save')
                ->assertHasNoFormErrors()
                ->assertRedirect(ScanLookup::getUrl(['code' => 'TJKT-IOT-8812']));

            // Saat kembali ke /admin/scan-lookup?code=TJKT-IOT-8812, hasil terbaru langsung tampil & field scan kosong siap scan berikutnya
            Livewire::withQueryParams(['code' => 'TJKT-IOT-8812'])
                ->test(ScanLookup::class)
                ->assertSet('codeInput', '')
                ->assertSee('Rak Baru B2')
                ->assertSee('TJKT-IOT-8812');

            // 3. Edit Unit langsung dari daftar /admin/asset-items (dengan Referer & filter) -> kembali ke /admin/asset-items tersebut
            $assetItemsFilteredUrl = AssetItemResource::getUrl('index').'?tableSearch=ESP32';
            $this->from($assetItemsFilteredUrl);
            Livewire::withQueryParams([])
                ->test(EditAssetItem::class, ['record' => $unit->id])
                ->fillForm(['storage_spot' => 'Rak Dari Index'])
                ->call('save')
                ->assertHasNoFormErrors()
                ->assertRedirect($assetItemsFilteredUrl);

            // 4. Edit Wadah Massal & Kit dari ScanLookup -> kembali ke ScanLookup?code=..., sedangkan dari index -> kembali ke index masing-masing
            Livewire::withQueryParams(['return_to' => '/admin/scan-lookup?code=TJKT-KBL-8811'])
                ->test(EditBulkStock::class, ['record' => $bulk->id])
                ->fillForm(['storage_spot' => 'Rak KBL Baru'])
                ->call('save')
                ->assertHasNoFormErrors()
                ->assertRedirect(ScanLookup::getUrl(['code' => 'TJKT-KBL-8811']));

            $this->from(BulkStockResource::getUrl('index'));
            Livewire::withQueryParams([])
                ->test(EditBulkStock::class, ['record' => $bulk->id])
                ->fillForm(['storage_spot' => 'Rak KBL Index'])
                ->call('save')
                ->assertHasNoFormErrors()
                ->assertRedirect(BulkStockResource::getUrl('index'));

            Livewire::withQueryParams(['return_to' => '/admin/scan-lookup?code=TJKT-KIT-8811'])
                ->test(EditKit::class, ['record' => $kit->id])
                ->fillForm(['storage_spot' => 'Box Kit Baru'])
                ->call('save')
                ->assertHasNoFormErrors()
                ->assertRedirect(ScanLookup::getUrl(['code' => 'TJKT-KIT-8811']));

            $this->from(KitResource::getUrl('index'));
            Livewire::withQueryParams([])
                ->test(EditKit::class, ['record' => $kit->id])
                ->fillForm(['storage_spot' => 'Box Kit Index'])
                ->call('save')
                ->assertHasNoFormErrors()
                ->assertRedirect(KitResource::getUrl('index'));

            // 5. Keamanan: tolak Open-Redirect eksternal, /admin/login, dan self-loop halaman edit -> fallback aman ke index
            foreach ([
                'https://evil.example/admin/scan-lookup',
                '//evil.example/admin/scan-lookup',
                '/admin/login',
                parse_url(AssetItemResource::getUrl('edit', ['record' => $unit]), PHP_URL_PATH),
            ] as $malicious) {
                $this->from('https://evil.example/phish');
                Livewire::withQueryParams(['return_to' => $malicious])
                    ->test(EditAssetItem::class, ['record' => $unit->id])
                    ->fillForm(['storage_spot' => 'Rak Aman'])
                    ->call('save')
                    ->assertHasNoFormErrors()
                    ->assertRedirect(AssetItemResource::getUrl('index'));
            }
        } finally {
            ActivityLog::where('subject_type', 'Kit')->where('subject_id', $kit->id)->delete();
            ActivityLog::where('subject_type', 'AssetItem')->where('subject_id', $unit->id)->delete();
            ActivityLog::where('subject_type', 'BulkStock')->where('subject_id', $bulk->id)->delete();
            $kit->delete();
            $bulk->delete();
            $unit->delete();
            $sensorAsset->delete();
            $cableAsset->delete();
            $kkk->delete();
        }
    }
}
