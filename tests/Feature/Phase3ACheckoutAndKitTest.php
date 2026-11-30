<?php

namespace Tests\Feature;

use App\Filament\Resources\Loans\Pages\CreateLoan;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Group;
use App\Models\Kit;
use App\Models\KitItem;
use App\Models\Loan;
use App\Models\Location;
use App\Models\Member;
use App\Models\User;
use App\Services\LoanService;
use App\Services\RecapService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Phase3ACheckoutAndKitTest extends TestCase
{
    public function test_kit_custom_one_scan_qr_print_and_member_mutation_audit_log(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'p3a-kit-kkk@latekaje.test'],
            ['name' => 'KKK Kit 3A', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'p3a-kit-usr@latekaje.test'],
            ['name' => 'Siswa Kit 3A', 'code' => 'P3AKIT01', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();
        $kblCat = AssetCategory::where('code', 'KBL')->firstOrFail();

        $routerAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Router Uji Kit 3A',
            'spesifikasi' => '5x Gigabit',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => false,
        ]);
        $cableAsset = Asset::create([
            'category_id' => $kblCat->id,
            'nama_alat' => 'Patchcord Uji Kit 3A',
            'spesifikasi' => 'UTP Cat6 1m',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
            'requires_approval' => false,
        ]);

        $unit = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P3A-NET-1001',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);

        $bulk = BulkStock::create([
            'asset_id' => $cableAsset->id,
            'container_qr' => 'P3A-KBL-1001',
            'label' => 'Box Patchcord Kit 3A',
            'location_id' => $gudang->id,
            'storage_spot' => 'Rak Kit 3A',
            'total_qty' => 10,
            'available_qty' => 10,
            'borrowed_qty' => 0,
        ]);

        $kit = null;

        try {
            $this->actingAs($kkk);

            $kit = Kit::create([
                'name' => 'Kit Praktik Routing 3A',
                'location_id' => $gudang->id,
                'storage_spot' => 'Almari Kit 3A',
                'requires_approval' => false,
                'is_active' => true,
            ]);

            $this->assertMatchesRegularExpression('/^TJKT-KIT-\d{4}$/', $kit->code);

            $unitMember = $kit->items()->create([
                'item_type' => KitItem::TYPE_UNIT,
                'asset_item_id' => $unit->id,
                'quantity' => 1,
            ]);

            $bulkMember = $kit->items()->create([
                'item_type' => KitItem::TYPE_BULK,
                'bulk_stock_id' => $bulk->id,
                'quantity' => 2,
            ]);

            // Audit log mutasi anggota kit tercatat otomatis
            $this->assertTrue(
                ActivityLog::where('action', 'kit.member_added')
                    ->where('subject_type', 'Kit')
                    ->where('subject_id', $kit->id)
                    ->count() >= 2
            );

            // Resolusi 1x Scan QR Kit mengembalikan unit + wadah massal sekaligus
            $resolved = LoanService::resolveScanCode($kit->code);
            $this->assertSame('kit', $resolved['kind']);
            $this->assertCount(2, $resolved['entries']);

            // Akses halaman Master Kit (KKK 200 OK, Borrower 403)
            $this->get('/admin/kits')->assertOk()->assertSee($kit->code);
            $this->get("/admin/kits/{$kit->id}/edit")->assertOk()->assertSee('Kit Praktik Routing 3A');

            // Cetak QR Kit (default menampilkan lokasi/rak) + tandai sudah dicetak
            $this->get('/print-qr?type=kit&ids='.$kit->id.'&preset=medium_24')
                ->assertOk()
                ->assertSee($kit->code)
                ->assertSee('Almari Kit 3A');

            $this->postJson('/print-qr/mark-printed', ['type' => 'kit', 'ids' => [$kit->id]])
                ->assertOk()
                ->assertJson(['ok' => true, 'updated' => 1]);

            $this->assertNotNull($kit->fresh()->qr_printed_at);
            $this->assertSame(1, $kit->fresh()->qr_print_count);

            // Borrower tidak boleh akses Master Kit maupun Print QR Kit
            $this->flushSession();
            $this->actingAs($borrower)->get('/admin/kits')->assertForbidden();
            $this->actingAs($borrower)->get('/print-qr?type=kit&ids='.$kit->id)->assertForbidden();

            // Hapus 1 anggota kit -> audit log kit.member_removed tercatat
            $this->flushSession();
            $this->actingAs($kkk);
            $bulkMember->delete();
            $unitMember->delete();

            $this->assertTrue(
                ActivityLog::where('action', 'kit.member_removed')
                    ->where('subject_type', 'Kit')
                    ->where('subject_id', $kit->id)
                    ->exists()
            );
        } finally {
            if ($kit) {
                ActivityLog::where('subject_type', 'Kit')->where('subject_id', $kit->id)->delete();
                ActivityLog::whereIn('action', ['qr.printed', 'kit.qr_printed'])->where('user_id', $kkk->id)->delete();
                $kit->delete();
            }
            $bulk->delete();
            $unit->delete();
            $routerAsset->delete();
            $cableAsset->delete();
            $kkk->delete();
            $borrower->delete();
        }
    }

    public function test_unified_checkout_cart_mixes_kit_unit_and_bulk_without_pin_and_returns_cleanly(): void
    {
        $toolman = User::updateOrCreate(
            ['email' => 'p3a-cart-staff@latekaje.test'],
            ['name' => 'Toolman Cart 3A', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );

        Group::firstOrCreate(['key' => 'xi_tjkt_a'], ['label' => 'XI TJKT A']);
        $member = Member::updateOrCreate(
            ['code' => 'P3AMEM01'],
            ['name' => 'Siswa Keranjang 3A', 'group' => 'XI TJKT A', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();
        $kblCat = AssetCategory::where('code', 'KBL')->firstOrFail();

        $routerAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'MikroTik Cart 3A',
            'spesifikasi' => 'RB750Gr3',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => false,
        ]);
        $cableAsset = Asset::create([
            'category_id' => $kblCat->id,
            'nama_alat' => 'Kabel Power Cart 3A',
            'spesifikasi' => 'AC 1.5m',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
            'requires_approval' => false,
        ]);

        $kitUnit = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P3A-UNIT-K1',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);
        $soloUnit = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P3A-UNIT-S2',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);
        $bulkStock = BulkStock::create([
            'asset_id' => $cableAsset->id,
            'container_qr' => 'P3A-BULK-01',
            'label' => 'Box Kabel Power Cart 3A',
            'location_id' => $gudang->id,
            'total_qty' => 12,
            'available_qty' => 12,
            'borrowed_qty' => 0,
        ]);

        $kit = Kit::create([
            'name' => 'Kit Cart Uji 3A',
            'location_id' => $gudang->id,
            'is_active' => true,
        ]);
        $kit->items()->create(['item_type' => KitItem::TYPE_UNIT, 'asset_item_id' => $kitUnit->id, 'quantity' => 1]);
        $kit->items()->create(['item_type' => KitItem::TYPE_BULK, 'bulk_stock_id' => $bulkStock->id, 'quantity' => 2]);

        $loan = null;

        try {
            $this->actingAs($toolman);

            // Pastikan halaman Checkout Cart 1 Layar tidak lagi menampilkan PIN Pengembalian 6 digit
            $this->get('/admin/loans/create')
                ->assertOk()
                ->assertSee('Keranjang Pinjam')
                ->assertDontSee('PIN Pengembalian');

            // Simulasi alur kasir 1 layar: Scan Kit -> Scan Unit Tambahan -> Scan Wadah Massal (qty 3) -> Checkout!
            Livewire::test(CreateLoan::class)
                ->call('scanCode', $kit->code)
                ->call('scanCode', $soloUnit->nomor_seri_atau_qr)
                ->call('scanCode', $bulkStock->container_qr)
                ->call('updateQty', 'bulk:'.$bulkStock->id, 3)
                ->set('memberId', $member->id)
                ->set('loanType', Loan::TYPE_DAILY)
                ->set('purpose', 'Praktik Routing Lab TJKT')
                ->call('submitCheckout')
                ->assertRedirect();

            $loan = Loan::with('items')->where('member_id', $member->id)->latest('id')->firstOrFail();

            $this->assertMatchesRegularExpression('/^PNJ-\d{4}-\d{4}$/', (string) $loan->loan_code);
            $this->assertNull($loan->return_pin, 'PIN 6 digit harus dihapus (null)');
            $this->assertSame(Loan::STATUS_ACTIVE, $loan->status);
            $this->assertSame('petugas', $loan->checkout_mode);
            $this->assertCount(4, $loan->items); // 1 unit kit + 1 bulk kit (2) + 1 solo unit + 1 bulk tambahan (3)

            // Cek dampak stok real-time
            $this->assertSame(AssetItem::STATUS_BORROWED, $kitUnit->fresh()->status);
            $this->assertSame(AssetItem::STATUS_BORROWED, $soloUnit->fresh()->status);
            $this->assertSame(7, $bulkStock->fresh()->available_qty); // 12 - (2 + 3) = 7
            $this->assertSame(5, $bulkStock->fresh()->borrowed_qty);

            // Tabel Peminjaman render bersih 200 OK
            $this->get('/admin/loans')->assertOk()->assertSee($loan->loan_code);

            // Kembalikan transaksi TANPA PIN memakai QR Kit -> seluruh unit & stok wadah pulih penuh
            LoanService::returnLoan($loan, [
                'qr' => $kit->code,
                'returned_by' => $member->name,
                'return_relation' => 'sendiri',
                'received_by' => $toolman->name,
            ]);

            $this->assertSame(Loan::STATUS_RETURNED, $loan->fresh()->status);
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $kitUnit->fresh()->status);
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $soloUnit->fresh()->status);
            $this->assertSame(12, $bulkStock->fresh()->available_qty);
            $this->assertSame(0, $bulkStock->fresh()->borrowed_qty);
        } finally {
            if ($loan) {
                ActivityLog::where('subject_type', 'Loan')->where('subject_id', $loan->id)->delete();
                $loan->delete();
            }
            ActivityLog::where('subject_type', 'Kit')->where('subject_id', $kit->id)->delete();
            $kit->delete();
            $bulkStock->delete();
            $kitUnit->delete();
            $soloUnit->delete();
            $routerAsset->delete();
            $cableAsset->delete();
            $member->delete();
            $toolman->delete();
        }
    }

    public function test_selective_critical_approval_pjbl_rules_and_borrower_anti_impersonation(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'p3a-acc-kkk@latekaje.test'],
            ['name' => 'KKK ACC 3A', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'p3a-acc-staff@latekaje.test'],
            ['name' => 'Toolman ACC 3A', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $prakerin = User::updateOrCreate(
            ['email' => 'p3a-acc-asst@latekaje.test'],
            ['name' => 'Prakerin ACC 3A', 'password' => 'secret1234', 'role' => 'assistant', 'is_active' => true, 'must_change_password' => false],
        );

        Group::firstOrCreate(['key' => 'xii_tjkt_a'], ['label' => 'XII TJKT A']);
        $studentMember = Member::updateOrCreate(
            ['code' => 'P3ASTU01'],
            ['name' => 'Siswa Kritis 3A', 'group' => 'XII TJKT A', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );
        $otherMember = Member::updateOrCreate(
            ['code' => 'P3ASTU02'],
            ['name' => 'Siswa Lain 3A', 'group' => 'XII TJKT A', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );
        $studentUser = User::updateOrCreate(
            ['email' => 'p3a-acc-stu@latekaje.test'],
            [
                'name' => 'Siswa Kritis 3A',
                'code' => 'P3ASTU01',
                'member_id' => $studentMember->id,
                'password' => 'secret1234',
                'role' => 'users',
                'is_active' => true,
                'must_change_password' => false,
            ],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $foCat = AssetCategory::where('code', 'FO')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();

        $splicerAsset = Asset::create([
            'category_id' => $foCat->id,
            'nama_alat' => 'Fusion Splicer Uji ACC',
            'spesifikasi' => 'Core Alignment',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => true,
        ]);
        $normalAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Router Uji PJBL 3A',
            'spesifikasi' => 'RB750Gr3',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => false,
        ]);

        $splicerUnit = AssetItem::create([
            'asset_id' => $splicerAsset->id,
            'nomor_seri_atau_qr' => 'P3A-FO-9001',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);
        $pjblUnit = AssetItem::create([
            'asset_id' => $normalAsset->id,
            'nomor_seri_atau_qr' => 'P3A-NET-9002',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);

        $createdLoans = [];

        try {
            // 1. Peminjam mandiri scan alat kritis + coba memalsukan identitas member lain -> terkunci ke diri sendiri & masuk Menunggu ACC
            $this->actingAs($studentUser);

            Livewire::test(CreateLoan::class)
                ->call('scanCode', $splicerUnit->nomor_seri_atau_qr)
                ->set('memberId', $otherMember->id)
                ->set('borrowerName', 'Nama Palsu')
                ->call('submitCheckout')
                ->assertRedirect();

            $critLoan = Loan::where('asset_item_id', $splicerUnit->id)->latest('id')->firstOrFail();
            $createdLoans[] = $critLoan;

            $this->assertSame('Siswa Kritis 3A', $critLoan->borrower_name, 'anti-impersonasi wajib kunci nama peminjam');
            $this->assertSame($studentMember->id, $critLoan->member_id);
            $this->assertSame(Loan::STATUS_PENDING_APPROVAL, $critLoan->status);
            $this->assertSame('mandiri', $critLoan->checkout_mode);
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $splicerUnit->fresh()->status, 'unit belum keluar sebelum di-ACC');

            // 2. Admin Prakerin (assistant) WAJIB ditolak 403 saat mencoba ACC
            $assistantBlocked = false;
            try {
                LoanService::approveLoan($critLoan, $prakerin);
            } catch (HttpException $e) {
                $assistantBlocked = $e->getStatusCode() === 403;
            }
            $this->assertTrue($assistantBlocked, 'Admin Prakerin tidak boleh ACC alat kritis');

            // 3. KKK menyetujui -> status menjadi aktif & unit langsung dipinjam
            $approved = LoanService::approveLoan($critLoan, $kkk);
            $this->assertSame(Loan::STATUS_ACTIVE, $approved->status);
            $this->assertSame($kkk->id, $approved->approved_by);
            $this->assertSame(AssetItem::STATUS_BORROWED, $splicerUnit->fresh()->status);

            // 4. Validasi PJBL (long_term): tanpa due_at / usage_location wajib ditolak
            $pjblMissingRejected = false;
            try {
                LoanService::checkoutCart([
                    'borrower_name' => $studentMember->name,
                    'group' => $studentMember->group,
                    'member_id' => $studentMember->id,
                    'code' => $studentMember->code,
                    'loan_type' => Loan::TYPE_LONG_TERM,
                    'items' => [['type' => 'unit', 'id' => $pjblUnit->id]],
                ], $studentUser);
            } catch (ValidationException) {
                $pjblMissingRejected = true;
            }
            $this->assertTrue($pjblMissingRejected, 'PJBL wajib isi due_at & usage_location');

            // 5. PJBL valid oleh peminjam mandiri -> masuk Menunggu ACC -> ditolak Toolman dengan alasan
            $pjblReq = LoanService::checkoutCart([
                'borrower_name' => $studentMember->name,
                'group' => $studentMember->group,
                'member_id' => $studentMember->id,
                'code' => $studentMember->code,
                'loan_type' => Loan::TYPE_LONG_TERM,
                'due_at' => now()->addDays(14)->toDateTimeString(),
                'usage_location' => 'Rack Server 2 / Lab TJKT',
                'purpose' => 'Proyek PJBL ISP',
                'items' => [['type' => 'unit', 'id' => $pjblUnit->id]],
            ], $studentUser);
            $createdLoans[] = $pjblReq;

            $this->assertSame(Loan::STATUS_PENDING_APPROVAL, $pjblReq->status);

            $rejected = LoanService::rejectLoan($pjblReq, $toolman, 'Jadwal rack server penuh');
            $this->assertSame(Loan::STATUS_REJECTED, $rejected->status);
            $this->assertSame('Jadwal rack server penuh', $rejected->rejected_reason);
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $pjblUnit->fresh()->status);

            // 6. PJBL yang diinput langsung oleh Toolman -> Auto-ACC Aktif & TIDAK spam alarm rekap WA harian (due_at > H+1)
            $pjblActive = LoanService::checkoutCart([
                'borrower_name' => $studentMember->name,
                'group' => $studentMember->group,
                'member_id' => $studentMember->id,
                'code' => $studentMember->code,
                'loan_type' => Loan::TYPE_LONG_TERM,
                'due_at' => now()->addDays(14)->toDateTimeString(),
                'usage_location' => 'Rack Server 2 / Lab TJKT',
                'purpose' => 'Proyek PJBL MikroTik',
                'items' => [['type' => 'unit', 'id' => $pjblUnit->id]],
            ], $toolman);
            $createdLoans[] = $pjblActive;

            $this->assertSame(Loan::STATUS_ACTIVE, $pjblActive->status);
            $this->assertSame($toolman->id, $pjblActive->approved_by);
            $this->assertSame('Berjangka', $pjblActive->loanTypeLabel());
            $this->assertSame('Harian', $critLoan->loanTypeLabel());
            $this->assertSame('Berjangka (Jangka Panjang)', Loan::loanTypeOptions()[Loan::TYPE_LONG_TERM]);
            $this->assertStringNotContainsString('PJBL', $pjblActive->loanTypeLabel());
            $this->assertStringNotContainsString('PJBL', Loan::loanTypeOptions()[Loan::TYPE_LONG_TERM]);

            $recapIds = collect(RecapService::unreturned())->pluck('loan_id')->all();
            $this->assertNotContains($pjblActive->id, $recapIds, 'Pinjaman Berjangka yang masih jauh dari jatuh tempo tidak boleh spam alarm rekap harian');
            $this->assertContains($critLoan->id, $recapIds, 'Pinjaman harian aktif wajib masuk rekap harian');
        } finally {
            foreach ($createdLoans as $l) {
                ActivityLog::where('subject_type', 'Loan')->where('subject_id', $l->id)->delete();
                $l->delete();
            }
            $splicerUnit->delete();
            $pjblUnit->delete();
            $splicerAsset->delete();
            $normalAsset->delete();
            $studentUser->delete();
            $studentMember->delete();
            $otherMember->delete();
            $kkk->delete();
            $toolman->delete();
            $prakerin->delete();
        }
    }
}
