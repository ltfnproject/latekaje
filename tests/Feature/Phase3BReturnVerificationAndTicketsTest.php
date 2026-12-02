<?php

namespace Tests\Feature;

use App\Filament\Resources\Loans\Pages\ListLoans;
use App\Filament\Resources\Loans\Pages\ReturnLoan;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\DamageTicket;
use App\Models\Group;
use App\Models\Loan;
use App\Models\LoanReturn;
use App\Models\Location;
use App\Models\Member;
use App\Models\User;
use App\Services\DamageTicketService;
use App\Services\LoanService;
use App\Services\SecureImageService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Phase3BReturnVerificationAndTicketsTest extends TestCase
{
    private function makeSanitizedTestPhoto(string $folder = 'returns'): string
    {
        $img = imagecreatetruecolor(80, 60);
        $bg = imagecolorallocate($img, 30, 64, 175);
        imagefill($img, 0, 0, $bg);
        ob_start();
        imagejpeg($img, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $raw = "{$folder}/raw/test_".uniqid().'.jpg';
        Storage::disk('local')->put($raw, $bytes);

        return SecureImageService::sanitizeStoredImage($raw, 'local', $folder);
    }

    public function test_partial_return_by_petugas_creates_damage_tickets_and_completes_on_second_return(): void
    {
        $toolman = User::updateOrCreate(
            ['email' => 'p3b-part-staff@latekaje.test'],
            ['name' => 'Toolman Parsial 3B', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );

        Group::firstOrCreate(['key' => 'xi_tjkt_b'], ['label' => 'XI TJKT B']);
        $member = Member::updateOrCreate(
            ['code' => 'P3BPART01'],
            ['name' => 'Siswa Parsial 3B', 'group' => 'XI TJKT B', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $labTjkt = Location::where('key', 'lab_tjkt')->first() ?? $gudang;
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();
        $kblCat = AssetCategory::where('code', 'KBL')->firstOrFail();

        $routerAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Router Parsial 3B',
            'spesifikasi' => 'RB941',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);
        $cableAsset = Asset::create([
            'category_id' => $kblCat->id,
            'nama_alat' => 'Patchcord Parsial 3B',
            'spesifikasi' => 'UTP 2m',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
        ]);

        $u1 = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P3B-NET-2001',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $labTjkt->id,
        ]);
        $u2 = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P3B-NET-2002',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);
        $bulk = BulkStock::create([
            'asset_id' => $cableAsset->id,
            'container_qr' => 'P3B-KBL-2001',
            'label' => 'Box Patchcord 3B',
            'location_id' => $gudang->id,
            'total_qty' => 10,
            'available_qty' => 10,
            'borrowed_qty' => 0,
            'damaged_qty' => 0,
        ]);

        $loan = null;

        try {
            $this->actingAs($toolman);

            $loan = LoanService::checkoutCart([
                'borrower_name' => $member->name,
                'group' => $member->group,
                'member_id' => $member->id,
                'code' => $member->code,
                'loan_type' => Loan::TYPE_DAILY,
                'items' => [
                    ['type' => 'unit', 'id' => $u1->id],
                    ['type' => 'unit', 'id' => $u2->id],
                    ['type' => 'bulk', 'id' => $bulk->id, 'qty' => 5],
                ],
            ], $toolman);

            $liU1 = $loan->items->firstWhere('asset_item_id', $u1->id);
            $liU2 = $loan->items->firstWhere('asset_item_id', $u2->id);
            $liBulk = $loan->items->firstWhere('bulk_stock_id', $bulk->id);

            // Tahap 1 (Parsial): kembalikan U1 (rusak) + 2 pcs kabel (1 baik, 1 rusak)
            $ret1 = LoanService::submitReturn($loan, [
                'returned_by' => $member->name,
                'return_relation' => 'sendiri',
                'received_by' => $toolman->name,
                'items' => [
                    ['loan_item_id' => $liU1->id, 'qty' => 1, 'condition' => 'rusak', 'notes' => 'Port Ether2 mati'],
                    ['loan_item_id' => $liBulk->id, 'qty' => 2, 'condition' => 'rusak', 'damaged_qty' => 1, 'notes' => '1 klip RJ45 patah'],
                ],
            ], $toolman);

            $this->assertSame(LoanReturn::STATUS_VERIFIED, $ret1->status);
            $this->assertSame(Loan::STATUS_ACTIVE, $loan->fresh()->status, 'parsial: transaksi masih aktif karena U2 & 3 kabel belum kembali');
            $this->assertSame('Kembali sebagian (3/7)', $loan->fresh('items')->returnProgressLabel());

            // U1 kembali tersedia namun kondisi rusak + otomatis pindah karantina ke Gudang TJKT
            $u1Fresh = $u1->fresh();
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $u1Fresh->status);
            $this->assertSame('rusak', $u1Fresh->kondisi);
            $this->assertSame($gudang->id, $u1Fresh->location_id);

            // U2 masih dipinjam
            $this->assertSame(AssetItem::STATUS_BORROWED, $u2->fresh()->status);

            // BulkStock: 10 - 5 dipinjam = 5; kembali 2 (1 baik, 1 rusak) => available 6, borrowed 3, damaged 1
            $bulkFresh = $bulk->fresh();
            $this->assertSame(6, $bulkFresh->available_qty);
            $this->assertSame(3, $bulkFresh->borrowed_qty);
            $this->assertSame(1, $bulkFresh->damaged_qty);

            // Tiket kerusakan otomatis terbuat untuk U1 dan BulkStock
            $tickets = DamageTicket::where('loan_id', $loan->id)->get();
            $this->assertCount(2, $tickets);
            $this->assertNotNull($tickets->firstWhere('asset_item_id', $u1->id));
            $this->assertNotNull($tickets->firstWhere('bulk_stock_id', $bulk->id));

            // Tahap 2 (Pelunasan via Livewire ReturnLoan page): kembalikan sisa U2 & 3 kabel baik
            $this->get("/admin/loans/{$loan->id}/return")
                ->assertOk()
                ->assertSee($u2->nomor_seri_atau_qr)
                ->assertSee('compressImage', false);

            Livewire::test(ReturnLoan::class, ['record' => $loan->id])
                ->call('selectAllRemaining')
                ->call('submitReturn')
                ->assertRedirect();

            $this->assertSame(Loan::STATUS_RETURNED, $loan->fresh()->status);
            $this->assertSame($toolman->name, $loan->fresh()->returnCheckerName());
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $u2->fresh()->status);
            $this->assertSame(9, $bulk->fresh()->available_qty);
            $this->assertSame(0, $bulk->fresh()->borrowed_qty);
            $this->assertSame(1, $bulk->fresh()->damaged_qty);

            Livewire::test(ListLoans::class)
                ->filterTable('status', Loan::STATUS_RETURNED)
                ->assertSee('Cek: '.$toolman->name)
                ->mountAction(TestAction::make('detailItems')->table($loan->fresh()))
                ->assertMountedActionModalSee('Dicek Kembali Oleh:')
                ->assertMountedActionModalSee($toolman->name);
        } finally {
            if ($loan) {
                foreach (DamageTicket::where('loan_id', $loan->id)->get() as $t) {
                    ActivityLog::where('subject_type', 'DamageTicket')->where('subject_id', $t->id)->delete();
                    $t->delete();
                }
                ActivityLog::where('subject_type', 'Loan')->where('subject_id', $loan->id)->delete();
                $loan->delete();
            }
            $bulk->delete();
            $u1->delete();
            $u2->delete();
            $routerAsset->delete();
            $cableAsset->delete();
            $member->delete();
            $toolman->delete();
        }
    }

    public function test_self_service_return_enforces_photo_qr_verification_queue_and_private_photo_acl(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'p3b-ver-kkk@latekaje.test'],
            ['name' => 'KKK Verif 3B', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'p3b-ver-staff@latekaje.test'],
            ['name' => 'Toolman Verif 3B', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $prakerin = User::updateOrCreate(
            ['email' => 'p3b-ver-asst@latekaje.test'],
            ['name' => 'Prakerin Verif 3B', 'password' => 'secret1234', 'role' => 'assistant', 'is_active' => true, 'must_change_password' => false],
        );

        Group::firstOrCreate(['key' => 'xii_tjkt_b'], ['label' => 'XII TJKT B']);
        $studentMember = Member::updateOrCreate(
            ['code' => 'P3BVER01'],
            ['name' => 'Siswa Verif 3B', 'group' => 'XII TJKT B', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );
        $otherMember = Member::updateOrCreate(
            ['code' => 'P3BVER02'],
            ['name' => 'Siswa Lain 3B', 'group' => 'XII TJKT B', 'member_type' => Member::TYPE_STUDENT, 'aktif' => true],
        );
        $studentUser = User::updateOrCreate(
            ['email' => 'p3b-ver-stu1@latekaje.test'],
            ['name' => 'Siswa Verif 3B', 'code' => 'P3BVER01', 'member_id' => $studentMember->id, 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );
        $otherUser = User::updateOrCreate(
            ['email' => 'p3b-ver-stu2@latekaje.test'],
            ['name' => 'Siswa Lain 3B', 'code' => 'P3BVER02', 'member_id' => $otherMember->id, 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();

        $asset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Switch Verif 3B',
            'spesifikasi' => '8 Port Gigabit',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'requires_approval' => false,
        ]);

        $u1 = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'P3B-SW-3001',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);
        $u2 = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'P3B-SW-3002',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);

        $loan = null;
        $storedPhotos = [];

        try {
            $this->actingAs($studentUser);

            $loan = LoanService::checkoutCart([
                'borrower_name' => $studentMember->name,
                'group' => $studentMember->group,
                'member_id' => $studentMember->id,
                'code' => $studentMember->code,
                'loan_type' => Loan::TYPE_DAILY,
                'items' => [
                    ['type' => 'unit', 'id' => $u1->id],
                    ['type' => 'unit', 'id' => $u2->id],
                ],
            ], $studentUser);

            $li1 = $loan->items->firstWhere('asset_item_id', $u1->id);
            $li2 = $loan->items->firstWhere('asset_item_id', $u2->id);

            // 1. Mandiri tanpa foto wajib ditolak
            $noPhotoBlocked = false;
            try {
                LoanService::submitReturn($loan, [
                    'returned_by' => $studentMember->name,
                    'scanned_qr' => $u1->nomor_seri_atau_qr,
                    'items' => [['loan_item_id' => $li1->id, 'qty' => 1]],
                ], $studentUser);
            } catch (ValidationException) {
                $noPhotoBlocked = true;
            }
            $this->assertTrue($noPhotoBlocked, 'pengembalian mandiri tanpa foto wajib ditolak');

            // 2. Mandiri dengan QR salah wajib ditolak
            $photo1 = $this->makeSanitizedTestPhoto();
            $storedPhotos[] = $photo1;

            $wrongQrBlocked = false;
            try {
                LoanService::submitReturn($loan, [
                    'returned_by' => $studentMember->name,
                    'scanned_qr' => 'QR-SALAH-9999',
                    'photo_path' => $photo1,
                    'items' => [['loan_item_id' => $li1->id, 'qty' => 1]],
                ], $studentUser);
            } catch (ValidationException) {
                $wrongQrBlocked = true;
            }
            $this->assertTrue($wrongQrBlocked, 'pengembalian mandiri dengan QR tidak cocok wajib ditolak');

            // 3. Mandiri valid (parsial U1) -> masuk antrean Menunggu Verifikasi, unit belum dilepas
            $pending1 = LoanService::submitReturn($loan, [
                'returned_by' => $studentMember->name,
                'scanned_qr' => $u1->nomor_seri_atau_qr,
                'photo_path' => $photo1,
                'received_by' => 'Spoof Petugas',
                'items' => [['loan_item_id' => $li1->id, 'qty' => 1]],
            ], $studentUser);

            $this->assertSame(LoanReturn::STATUS_PENDING_VERIFICATION, $pending1->status);
            $this->assertSame('mandiri', $pending1->return_method);
            $this->assertSame(Loan::STATUS_PENDING_VERIFICATION, $loan->fresh()->status);
            $this->assertSame(AssetItem::STATUS_BORROWED, $u1->fresh()->status, 'unit belum dilepas sebelum diverifikasi petugas');

            // 4. Proteksi foto bukti privat (anti-IDOR)
            $photoUrl = route('files.loan-returns.photo', $pending1);
            $this->get($photoUrl)
                ->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff');

            $this->flushSession();
            $this->actingAs($toolman)->get($photoUrl)->assertOk();

            $this->flushSession();
            $this->actingAs($otherUser)->get($photoUrl)->assertForbidden();

            // 5. Admin Prakerin tidak boleh memverifikasi (403)
            $assistantBlocked = false;
            try {
                LoanService::verifyReturn($pending1, $prakerin);
            } catch (HttpException $e) {
                $assistantBlocked = $e->getStatusCode() === 403;
            }
            $this->assertTrue($assistantBlocked, 'Admin Prakerin tidak boleh verifikasi pengembalian');

            // 6. Toolman menolak verifikasi -> Loan balik aktif & U1 tetap dipinjam
            LoanService::rejectReturn($pending1, $toolman, 'Foto buram, adaptor belum terlihat');
            $this->assertSame(LoanReturn::STATUS_REJECTED, $pending1->fresh()->status);
            $this->assertSame(Loan::STATUS_ACTIVE, $loan->fresh()->status);
            $this->assertSame(AssetItem::STATUS_BORROWED, $u1->fresh()->status);

            // 7. Siswa kirim ulang via Livewire ReturnLoan (Upload file foto nyata) untuk U1
            $this->flushSession();
            $this->actingAs($studentUser);

            Livewire::test(ReturnLoan::class, ['record' => $loan->id])
                ->call('scanVerify', $u1->nomor_seri_atau_qr)
                ->set('photo', UploadedFile::fake()->image('bukti-kembali.jpg', 320, 240))
                ->call('submitReturn')
                ->assertRedirect();

            $pending2 = $loan->pendingReturns()->latest('id')->firstOrFail();
            if ($pending2->photo_path) {
                $storedPhotos[] = $pending2->photo_path;
            }

            // KKK verifikasi U1 sambil menandai rusak saat cek fisik -> otomatis buat tiket kerusakan & loan balik aktif (U2 masih keluar)
            LoanService::verifyReturn($pending2, $kkk, [
                'verification_note' => 'Casing retak saat cek fisik',
                'condition_overrides' => [
                    $li1->id => ['condition' => 'rusak', 'notes' => 'Casing switch retak'],
                ],
            ]);

            $this->assertSame(Loan::STATUS_ACTIVE, $loan->fresh()->status);
            $this->assertSame($kkk->name, $loan->fresh()->returnCheckerName());
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $u1->fresh()->status);
            $this->assertSame('rusak', $u1->fresh()->kondisi);
            $this->assertTrue(DamageTicket::where('loan_return_id', $pending2->id)->where('asset_item_id', $u1->id)->exists());

            // 8. Siswa kembalikan sisa U2 -> Toolman verifikasi -> Loan selesai 100% (kembali)
            $photo3 = $this->makeSanitizedTestPhoto();
            $storedPhotos[] = $photo3;

            $pending3 = LoanService::submitReturn($loan, [
                'returned_by' => $studentMember->name,
                'scanned_qr' => $u2->nomor_seri_atau_qr,
                'photo_path' => $photo3,
                'items' => [['loan_item_id' => $li2->id, 'qty' => 1]],
            ], $studentUser);

            LoanService::verifyReturn($pending3, $toolman, ['verification_note' => 'Lengkap dan normal']);

            $this->assertSame(Loan::STATUS_RETURNED, $loan->fresh()->status);
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $u2->fresh()->status);
            $this->assertSame($toolman->id, $loan->fresh()->verified_by);
            $this->assertSame($toolman->name, $loan->fresh()->returnCheckerName());

            $this->flushSession();
            $this->actingAs($toolman);
            Livewire::test(ListLoans::class)
                ->filterTable('status', Loan::STATUS_RETURNED)
                ->assertSee('Cek: '.$toolman->name)
                ->mountAction(TestAction::make('detailItems')->table($loan->fresh()))
                ->assertMountedActionModalSee('Dicek Kembali Oleh:')
                ->assertMountedActionModalSee('Cek: '.$kkk->name)
                ->assertMountedActionModalSee('Cek: '.$toolman->name)
                ->assertMountedActionModalSee('Ditolak: '.$toolman->name);
        } finally {
            foreach ($storedPhotos as $p) {
                Storage::disk('local')->delete($p);
            }
            if ($loan) {
                foreach (DamageTicket::where('loan_id', $loan->id)->get() as $t) {
                    ActivityLog::where('subject_type', 'DamageTicket')->where('subject_id', $t->id)->delete();
                    $t->delete();
                }
                ActivityLog::where('subject_type', 'Loan')->where('subject_id', $loan->id)->delete();
                $loan->delete();
            }
            $u1->delete();
            $u2->delete();
            $asset->delete();
            $studentUser->delete();
            $otherUser->delete();
            $studentMember->delete();
            $otherMember->delete();
            $kkk->delete();
            $toolman->delete();
            $prakerin->delete();
        }
    }

    public function test_damage_ticket_service_lifecycle_and_kkk_only_retire_permission(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'p3b-tkt-kkk@latekaje.test'],
            ['name' => 'KKK Tiket 3B', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'p3b-tkt-staff@latekaje.test'],
            ['name' => 'Toolman Tiket 3B', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'p3b-tkt-usr@latekaje.test'],
            ['name' => 'Siswa Tiket 3B', 'code' => 'P3BTKT01', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $pcCat = AssetCategory::where('code', 'PC')->firstOrFail();

        $asset = Asset::create([
            'category_id' => $pcCat->id,
            'nama_alat' => 'Monitor Uji Servis 3B',
            'spesifikasi' => '24 inch IPS',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);

        $unit1 = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'P3B-PC-4001',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);
        $unit2 = AssetItem::create([
            'asset_id' => $asset->id,
            'nomor_seri_atau_qr' => 'P3B-PC-4002',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $gudang->id,
        ]);

        $ticketPhoto = $this->makeSanitizedTestPhoto('damage-tickets');
        $ticket1 = null;
        $ticket2 = null;

        try {
            $this->actingAs($toolman);

            // 1. Buat tiket kerusakan ringan -> unit otomatis karantina rusak -> servis -> selesai kembali baik
            $ticket1 = DamageTicketService::createTicket([
                'asset_item_id' => $unit1->id,
                'severity' => DamageTicket::SEVERITY_MEDIUM,
                'title' => 'Adaptor monitor mati',
                'description' => 'Tidak ada lampu indikator menyala',
                'photo_path' => $ticketPhoto,
            ], $toolman);

            $this->assertMatchesRegularExpression('/^SRVS-\d{4}-\d{4}$/', $ticket1->ticket_code);
            $this->assertSame('rusak', $unit1->fresh()->kondisi);

            // Halaman Tiket Kerusakan & Foto Privat: Toolman OK, Borrower 403
            $this->get('/admin/damage-tickets')->assertOk()->assertSee($ticket1->ticket_code);
            $this->get(route('files.damage-tickets.photo', $ticket1))->assertOk();

            $this->flushSession();
            $this->actingAs($borrower)->get('/admin/damage-tickets')->assertForbidden();
            $this->actingAs($borrower)->get(route('files.damage-tickets.photo', $ticket1))->assertForbidden();

            // Mulai servis & selesaikan
            $this->flushSession();
            $this->actingAs($toolman);
            DamageTicketService::startService($ticket1, $toolman, 'Ganti adaptor 12V 3A');
            $this->assertSame(DamageTicket::STATUS_IN_SERVICE, $ticket1->fresh()->status);

            DamageTicketService::resolveAsFixed($ticket1, 'Adaptor diganti baru, display normal', 85000, $kkk);
            $this->assertSame(DamageTicket::STATUS_RESOLVED, $ticket1->fresh()->status);
            $this->assertSame('baik', $unit1->fresh()->kondisi, 'unit otomatis kembali baik setelah servis selesai');

            // 2. Tiket kerusakan berat -> Toolman ditolak Afkir (403) -> KKK setujui Afkir
            $ticket2 = DamageTicketService::createTicket([
                'asset_item_id' => $unit2->id,
                'severity' => DamageTicket::SEVERITY_HIGH,
                'title' => 'Panel LCD pecah parah',
            ], $toolman);
            $this->assertSame('rusak_total', $unit2->fresh()->kondisi);

            $toolmanBlocked = false;
            try {
                DamageTicketService::markAsRetired($ticket2, 'Tidak layak', $toolman);
            } catch (HttpException $e) {
                $toolmanBlocked = $e->getStatusCode() === 403;
            }
            $this->assertTrue($toolmanBlocked, 'Toolman tidak berwenang menandai Afkir');

            DamageTicketService::markAsRetired($ticket2, 'Panel pecah, tidak ekonomis diperbaiki', $kkk);
            $this->assertSame(DamageTicket::STATUS_RETIRED, $ticket2->fresh()->status);
            $this->assertSame(AssetItem::STATUS_RETIRED, $unit2->fresh()->status);
        } finally {
            Storage::disk('local')->delete($ticketPhoto);
            foreach ([$ticket1, $ticket2] as $t) {
                if ($t) {
                    ActivityLog::where('subject_type', 'DamageTicket')->where('subject_id', $t->id)->delete();
                    $t->delete();
                }
            }
            ActivityLog::where('subject_type', 'AssetItem')->whereIn('subject_id', [$unit1->id, $unit2->id])->delete();
            $unit1->delete();
            $unit2->delete();
            $asset->delete();
            $kkk->delete();
            $toolman->delete();
            $borrower->delete();
        }
    }

    public function test_secure_image_service_downscales_oversized_images_and_applies_exif_orientation(): void
    {
        // 1. Foto besar 2400x1800 otomatis dikompres & diperkecil ke maks 1600px (1600x1200) JPEG bersih
        $bigImg = imagecreatetruecolor(2400, 1800);
        $bg = imagecolorallocate($bigImg, 15, 118, 110);
        imagefill($bigImg, 0, 0, $bg);
        ob_start();
        imagejpeg($bigImg, null, 95);
        $bigBytes = (string) ob_get_clean();
        imagedestroy($bigImg);

        $storedBig = null;
        $storedExif = null;

        try {
            $storedBig = SecureImageService::sanitizeBytesAndStore($bigBytes, 'local', 'returns');
            $cleanBytes = (string) Storage::disk('local')->get($storedBig);
            $info = getimagesizefromstring($cleanBytes);

            $this->assertIsArray($info);
            $this->assertSame(IMAGETYPE_JPEG, $info[2]);
            $this->assertSame(1600, $info[0], 'Lebar maks harus dikompres ke 1600px');
            $this->assertSame(1200, $info[1], 'Tinggi harus proporsional 1200px');

            // 2. Foto JPEG landscape 200x100 dengan EXIF Orientation=6 (90 deg CW) -> otomatis diputar jadi portrait 100x200
            if (function_exists('exif_read_data')) {
                $rectImg = imagecreatetruecolor(200, 100);
                $fill = imagecolorallocate($rectImg, 37, 99, 235);
                imagefill($rectImg, 0, 0, $fill);
                ob_start();
                imagejpeg($rectImg, null, 90);
                $rectJpeg = (string) ob_get_clean();
                imagedestroy($rectImg);

                // Bangun segmen APP1 EXIF minimal (Little Endian, 1 IFD entry: tag 0x0112 Orientation = 6)
                $tiff = "II"
                    .pack('v', 42)
                    .pack('V', 8)
                    .pack('v', 1)
                    .pack('v', 0x0112)
                    .pack('v', 3)
                    .pack('V', 1)
                    .pack('v', 6).pack('v', 0)
                    .pack('V', 0);
                $exifPayload = "Exif\0\0".$tiff;
                $app1 = "\xFF\xE1".pack('n', strlen($exifPayload) + 2).$exifPayload;
                $exifJpeg = substr($rectJpeg, 0, 2).$app1.substr($rectJpeg, 2);

                $storedExif = SecureImageService::sanitizeBytesAndStore($exifJpeg, 'local', 'procurements');
                $rotatedBytes = (string) Storage::disk('local')->get($storedExif);
                $rotInfo = getimagesizefromstring($rotatedBytes);

                $this->assertIsArray($rotInfo);
                $this->assertSame(100, $rotInfo[0], 'EXIF Orientation=6 wajib memutar lebar 200->100');
                $this->assertSame(200, $rotInfo[1], 'EXIF Orientation=6 wajib memutar tinggi 100->200');
            }
        } finally {
            if ($storedBig) {
                Storage::disk('local')->delete($storedBig);
            }
            if ($storedExif) {
                Storage::disk('local')->delete($storedExif);
            }
        }
    }
}
