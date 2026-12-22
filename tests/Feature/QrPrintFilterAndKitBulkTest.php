<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetItems\Pages\ListAssetItems;
use App\Filament\Resources\Kits\Pages\ListKits;
use App\Filament\Resources\Procurements\Pages\ListProcurements;
use App\Filament\Resources\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurements\ProcurementResource;
use App\Filament\Resources\Procurements\RelationManagers\AssetItemsRelationManager;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\Kit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\Procurement;
use App\Models\User;
use Filament\Actions\DeleteBulkAction;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

class QrPrintFilterAndKitBulkTest extends TestCase
{
    public function test_kit_tabs_bulk_actions_rbac_and_active_loan_delete_guard(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'qrpf-kkk@latekaje.test'],
            ['name' => 'KKK QRPF', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'qrpf-staff@latekaje.test'],
            ['name' => 'Toolman QRPF', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $assistant = User::updateOrCreate(
            ['email' => 'qrpf-assistant@latekaje.test'],
            ['name' => 'Prakerin QRPF', 'password' => 'secret1234', 'role' => 'assistant', 'is_active' => true, 'must_change_password' => false],
        );

        $locA = Location::where('key', 'gudang')->firstOrFail();
        $locB = Location::where('id', '!=', $locA->id)->first();
        $createdTempLoc = null;
        if (! $locB) {
            $createdTempLoc = Location::create([
                'key' => 'qrpf_temp_loc',
                'label' => 'Ruang Uji QRPF',
            ]);
            $locB = $createdTempLoc;
        }

        $kitUnprinted = null;
        $kitPrinted = null;
        $kitLocked = null;
        $kitLockedPending = null;
        $kitLockedVerify = null;
        $loanIds = [];
        $loanItemIds = [];

        try {
            $kitUnprinted = Kit::create([
                'code' => 'QRPF-KIT-001',
                'name' => 'Kit QRPF Belum Cetak',
                'location_id' => $locA->id,
                'qr_printed_at' => null,
                'qr_print_count' => 0,
            ]);
            $kitPrinted = Kit::create([
                'code' => 'QRPF-KIT-002',
                'name' => 'Kit QRPF Sudah Cetak',
                'location_id' => $locA->id,
                'qr_printed_at' => now(),
                'qr_print_count' => 1,
            ]);
            $kitLocked = Kit::create([
                'code' => 'QRPF-KIT-LOCK1',
                'name' => 'Kit QRPF Dipinjam Aktif',
                'location_id' => $locA->id,
                'qr_printed_at' => null,
                'qr_print_count' => 0,
            ]);
            $kitLockedPending = Kit::create([
                'code' => 'QRPF-KIT-LOCK2',
                'name' => 'Kit QRPF Menunggu ACC',
                'location_id' => $locA->id,
                'qr_printed_at' => null,
                'qr_print_count' => 0,
            ]);
            $kitLockedVerify = Kit::create([
                'code' => 'QRPF-KIT-LOCK3',
                'name' => 'Kit QRPF Menunggu Verifikasi',
                'location_id' => $locA->id,
                'qr_printed_at' => null,
                'qr_print_count' => 0,
            ]);

            foreach ([
                [$kitLocked, Loan::STATUS_ACTIVE],
                [$kitLockedPending, Loan::STATUS_PENDING_APPROVAL],
                [$kitLockedVerify, Loan::STATUS_PENDING_VERIFICATION],
            ] as $idx => [$lockedKit, $loanStatus]) {
                $loan = Loan::create([
                    'loan_code' => 'QRPF-PNJ-00'.$idx,
                    'borrower_name' => 'Peminjam Uji QRPF',
                    'group' => 'X TJKT A',
                    'status' => $loanStatus,
                    'loan_type' => Loan::TYPE_DAILY,
                    'tanggal_pinjam' => now(),
                ]);
                $loanIds[] = $loan->id;

                $li = LoanItem::create([
                    'loan_id' => $loan->id,
                    'item_type' => LoanItem::TYPE_UNIT,
                    'source_kit_id' => $lockedKit->id,
                    'item_code_snapshot' => $lockedKit->code,
                    'item_name_snapshot' => $lockedKit->name,
                    'qty_borrowed' => 1,
                    'qty_returned' => 0,
                    'status' => LoanItem::STATUS_BORROWED,
                ]);
                $loanItemIds[] = $li->id;
            }

            // 1. Tab filter ListKits
            $this->actingAs($kkk);
            Livewire::test(ListKits::class)
                ->set('activeTab', 'semua')
                ->assertCanSeeTableRecords([$kitUnprinted, $kitPrinted, $kitLocked])
                ->set('activeTab', 'unprinted')
                ->assertCanSeeTableRecords([$kitUnprinted, $kitLocked])
                ->assertCanNotSeeTableRecords([$kitPrinted])
                ->set('activeTab', 'printed')
                ->assertCanSeeTableRecords([$kitPrinted])
                ->assertCanNotSeeTableRecords([$kitUnprinted, $kitLocked]);

            // 2. Bulk mark printed & unprinted + toggle row action
            Livewire::test(ListKits::class)
                ->callTableBulkAction('markBulkPrinted', [$kitUnprinted]);
            $kitUnprinted->refresh();
            $this->assertNotNull($kitUnprinted->qr_printed_at);
            $this->assertSame(1, $kitUnprinted->qr_print_count);
            $this->assertTrue(ActivityLog::where('action', 'kit.qr_printed')->exists());

            Livewire::test(ListKits::class)
                ->callTableBulkAction('markBulkUnprinted', [$kitUnprinted]);
            $kitUnprinted->refresh();
            $this->assertNull($kitUnprinted->qr_printed_at);

            Livewire::test(ListKits::class)
                ->callTableAction('toggleQrPrinted', $kitUnprinted);
            $this->assertNotNull($kitUnprinted->fresh()->qr_printed_at);

            Livewire::test(ListKits::class)
                ->callTableAction('toggleQrPrinted', $kitUnprinted);
            $this->assertNull($kitUnprinted->fresh()->qr_printed_at);

            // 3. Bulk pindah ruangan oleh Toolman
            $this->actingAs($toolman);
            Livewire::test(ListKits::class)
                ->callTableBulkAction('pindahRuanganMassal', [$kitUnprinted], [
                    'location_id' => $locB->id,
                    'storage_spot' => 'Rak Uji 99',
                ]);
            $kitUnprinted->refresh();
            $this->assertSame($locB->id, $kitUnprinted->location_id);
            $this->assertSame('Rak Uji 99', $kitUnprinted->storage_spot);
            $this->assertTrue(ActivityLog::where('action', 'kit.moved_bulk')->exists());

            // 4. RBAC Admin Prakerin: boleh tandai cetak, TIDAK boleh pindah ruangan atau hapus kit
            $this->actingAs($assistant);
            Livewire::test(ListKits::class)
                ->assertTableBulkActionVisible('printBulkQr')
                ->assertTableBulkActionVisible('markBulkPrinted')
                ->assertTableBulkActionVisible('markBulkUnprinted')
                ->assertTableBulkActionHidden('pindahRuanganMassal')
                ->assertTableBulkActionHidden(DeleteBulkAction::class)
                ->callTableBulkAction('markBulkPrinted', [$kitUnprinted]);
            $this->assertNotNull($kitUnprinted->fresh()->qr_printed_at);

            // 5. DeleteBulkAction KKK: melindungi seluruh kit pinjaman aktif/menunggu_acc/menunggu_verifikasi, menghapus kit bebas
            $this->actingAs($kkk);
            Livewire::test(ListKits::class)
                ->callTableBulkAction(DeleteBulkAction::class, [$kitPrinted, $kitLocked, $kitLockedPending, $kitLockedVerify]);

            $this->assertDatabaseMissing('kits', ['id' => $kitPrinted->id]);
            $this->assertDatabaseHas('kits', ['id' => $kitLocked->id]);
            $this->assertDatabaseHas('kits', ['id' => $kitLockedPending->id]);
            $this->assertDatabaseHas('kits', ['id' => $kitLockedVerify->id]);
            $kitPrinted = null;
        } finally {
            if ($loanItemIds !== []) {
                LoanItem::whereIn('id', $loanItemIds)->delete();
            }
            if ($loanIds !== []) {
                Loan::whereIn('id', $loanIds)->delete();
            }
            foreach ([$kitUnprinted, $kitPrinted, $kitLocked, $kitLockedPending, $kitLockedVerify] as $k) {
                $k?->delete();
            }
            if ($createdTempLoc) {
                $createdTempLoc->delete();
            }
            ActivityLog::whereIn('action', ['kit.qr_printed', 'kit.moved_bulk'])
                ->where('user_id', '!=', null)
                ->whereIn('user_id', [$kkk->id, $toolman->id, $assistant->id])
                ->delete();
            User::whereIn('email', ['qrpf-kkk@latekaje.test', 'qrpf-staff@latekaje.test', 'qrpf-assistant@latekaje.test'])->delete();
        }
    }

    public function test_asset_items_tabs_procurement_tabs_modal_and_print_qr_asset_filtering(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'qrpf-kkk-2@latekaje.test'],
            ['name' => 'KKK QRPF 2', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'qrpf-user@latekaje.test'],
            ['name' => 'Siswa QRPF', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $location = Location::where('key', 'gudang')->firstOrFail();
        $category = AssetCategory::firstOrFail();

        $assetA = null;
        $assetB = null;
        $batchMixed = null;
        $batchAllPrinted = null;
        $batchEmpty = null;
        $unitIds = [];

        try {
            $assetA = Asset::create([
                'category_id' => $category->id,
                'kode_aset' => 'QRPF-AST-A',
                'nama_alat' => 'MikroTik QRPF Alpha',
                'jenis' => 'Router',
                'spesifikasi' => 'Test Alpha Router',
                'tracking_mode' => Asset::MODE_SERIALIZED,
                'default_qr_preset' => 'medium_24',
                'kegunaan' => 'umum',
            ]);
            $assetB = Asset::create([
                'category_id' => $category->id,
                'kode_aset' => 'QRPF-AST-B',
                'nama_alat' => 'Adaptor QRPF Beta',
                'jenis' => 'Adaptor',
                'spesifikasi' => '12V 2A Test',
                'tracking_mode' => Asset::MODE_SERIALIZED,
                'default_qr_preset' => 'flag_12',
                'kegunaan' => 'umum',
            ]);

            $batchMixed = Procurement::create([
                'batch_code' => 'BM-QRPF-MIXED',
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today(),
                'generated_at' => now(),
                'created_by' => $kkk->id,
            ]);
            $batchAllPrinted = Procurement::create([
                'batch_code' => 'BM-QRPF-DONE',
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today(),
                'generated_at' => now(),
                'created_by' => $kkk->id,
            ]);
            $batchEmpty = Procurement::create([
                'batch_code' => 'BM-QRPF-EMPTY',
                'entry_type' => Procurement::TYPE_LEGACY,
                'received_at' => today(),
                'generated_at' => null,
                'created_by' => $kkk->id,
            ]);

            $uAUnprinted = AssetItem::create([
                'asset_id' => $assetA->id,
                'procurement_id' => $batchMixed->id,
                'nomor_seri_atau_qr' => 'QRPF-A-0001',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
                'qr_printed_at' => null,
                'qr_print_count' => 0,
            ]);
            $uAPrinted = AssetItem::create([
                'asset_id' => $assetA->id,
                'procurement_id' => $batchMixed->id,
                'nomor_seri_atau_qr' => 'QRPF-A-0002',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
                'qr_printed_at' => now(),
                'qr_print_count' => 1,
            ]);
            $uBUnprinted = AssetItem::create([
                'asset_id' => $assetB->id,
                'procurement_id' => $batchMixed->id,
                'nomor_seri_atau_qr' => 'QRPF-B-0001',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
                'qr_printed_at' => null,
                'qr_print_count' => 0,
            ]);
            $uDone = AssetItem::create([
                'asset_id' => $assetA->id,
                'procurement_id' => $batchAllPrinted->id,
                'nomor_seri_atau_qr' => 'QRPF-DONE-0001',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
                'qr_printed_at' => now(),
                'qr_print_count' => 1,
            ]);

            $unitIds = [$uAUnprinted->id, $uAPrinted->id, $uBUnprinted->id, $uDone->id];

            $this->actingAs($kkk);

            // 1. ListAssetItems tabs
            Livewire::test(ListAssetItems::class)
                ->set('activeTab', 'semua')
                ->assertCanSeeTableRecords([$uAUnprinted, $uAPrinted, $uBUnprinted, $uDone])
                ->set('activeTab', 'unprinted')
                ->assertCanSeeTableRecords([$uAUnprinted, $uBUnprinted])
                ->assertCanNotSeeTableRecords([$uAPrinted, $uDone])
                ->set('activeTab', 'printed')
                ->assertCanSeeTableRecords([$uAPrinted, $uDone])
                ->assertCanNotSeeTableRecords([$uAUnprinted, $uBUnprinted]);

            // 2. ListProcurements tabs
            Livewire::test(ListProcurements::class)
                ->set('activeTab', 'semua')
                ->assertCanSeeTableRecords([$batchMixed, $batchAllPrinted, $batchEmpty])
                ->set('activeTab', 'unprinted')
                ->assertCanSeeTableRecords([$batchMixed])
                ->assertCanNotSeeTableRecords([$batchAllPrinted, $batchEmpty])
                ->set('activeTab', 'printed')
                ->assertCanSeeTableRecords([$batchAllPrinted])
                ->assertCanNotSeeTableRecords([$batchMixed, $batchEmpty]);

            // 3. Modal summary helper returns clean counts without prices
            $summary = ProcurementResource::batchAssetPrintSummary($batchMixed);
            $this->assertCount(2, $summary);
            $alphaSummary = collect($summary)->firstWhere('id', $assetA->id);
            $this->assertSame(2, $alphaSummary['total_count']);
            $this->assertSame(1, $alphaSummary['unprinted_count']);

            // 4. ViewProcurement & AssetItemsRelationManager load with filters & actions
            Livewire::test(ViewProcurement::class, ['record' => $batchMixed->getRouteKey()])
                ->assertActionVisible('printBatchQr');

            Livewire::test(AssetItemsRelationManager::class, [
                'ownerRecord' => $batchMixed,
                'pageClass' => ViewProcurement::class,
            ])
                ->assertCanSeeTableRecords([$uAUnprinted, $uAPrinted, $uBUnprinted])
                ->filterTable('asset_id', $assetA->id)
                ->assertCanSeeTableRecords([$uAUnprinted, $uAPrinted])
                ->assertCanNotSeeTableRecords([$uBUnprinted])
                ->filterTable('qr_print_status', 'unprinted')
                ->assertCanSeeTableRecords([$uAUnprinted])
                ->assertCanNotSeeTableRecords([$uAPrinted, $uBUnprinted]);

            // 5. GET /print-qr filtered by procurement_id + asset_ids + only_unprinted=1
            $res = $this->get(route('print.qr', [
                'procurement_id' => $batchMixed->id,
                'asset_ids' => $assetA->id,
                'only_unprinted' => 1,
            ]));
            $res->assertOk()
                ->assertSee('QRPF-A-0001')
                ->assertDontSee('QRPF-A-0002')
                ->assertDontSee('QRPF-B-0001')
                ->assertSee('Belum Dicetak di Batch (2)')
                ->assertSee('Semua di Batch (3)')
                ->assertSee('Pilih Barang di Batch Ini:')
                ->assertSee('MikroTik QRPF Alpha (1/2)')
                ->assertSee('Adaptor QRPF Beta (1/1)');

            // 6. Auto-adapt preset saat pindah ke Asset B (flag_12)
            $resB = $this->get(route('print.qr', [
                'procurement_id' => $batchMixed->id,
                'asset_ids' => $assetB->id,
                'only_unprinted' => 0,
            ]));
            $resB->assertOk()
                ->assertSee('QRPF-B-0001')
                ->assertDontSee('QRPF-A-0001')
                ->assertSee('label-flag_12', false);

            // 7. Export .lbxs terfilter identik
            $lbxsRes = $this->get(route('print.qr.export-ptouch-lbxs', [
                'procurement_id' => $batchMixed->id,
                'asset_ids' => $assetA->id,
                'only_unprinted' => 1,
            ]));
            $lbxsRes->assertOk();

            $tmpLbxs = tempnam(sys_get_temp_dir(), 'qrpf_lbxs_');
            file_put_contents($tmpLbxs, $lbxsRes->getContent());
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tmpLbxs) === true);
            $dbCsv = (string) $zip->getFromName('Database.csv');
            $zip->close();
            @unlink($tmpLbxs);

            $this->assertStringContainsString('QRPF-A-0001', $dbCsv);
            $this->assertStringNotContainsString('QRPF-A-0002', $dbCsv);
            $this->assertStringNotContainsString('QRPF-B-0001', $dbCsv);

            // 8. Export .xlsx terfilter identik
            $xlsxRes = $this->get(route('print.qr.export-ptouch-xlsx', [
                'procurement_id' => $batchMixed->id,
                'asset_ids' => $assetA->id,
                'only_unprinted' => 1,
            ]));
            $xlsxRes->assertOk();

            $tmpXlsx = tempnam(sys_get_temp_dir(), 'qrpf_xlsx_');
            file_put_contents($tmpXlsx, $xlsxRes->streamedContent());
            $spreadsheet = IOFactory::load($tmpXlsx);
            @unlink($tmpXlsx);

            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, false);
            $spreadsheet->disconnectWorksheets();

            // Baris 1 = header, Baris 2 = QRPF-A-0001 saja
            $this->assertCount(2, $rows);
            $this->assertSame('QRPF-A-0001', $rows[1][0]);

            // 9. Role users (Peminjam) tetap mendapat 403 di seluruh endpoint /print-qr*
            $this->actingAs($borrower);
            $this->get(route('print.qr', ['procurement_id' => $batchMixed->id]))->assertForbidden();
            $this->get(route('print.qr.export-ptouch-lbxs', ['procurement_id' => $batchMixed->id]))->assertForbidden();
            $this->get(route('print.qr.export-ptouch-xlsx', ['procurement_id' => $batchMixed->id]))->assertForbidden();
            $this->get(route('print.qr.export-ptouch', ['procurement_id' => $batchMixed->id]))->assertForbidden();
            $this->get(route('print.qr.export-ptouch-zip', ['procurement_id' => $batchMixed->id]))->assertForbidden();
            $this->get(route('print.qr.export-ptouch-lbx', ['procurement_id' => $batchMixed->id]))->assertForbidden();
            $this->postJson(route('print.qr.mark-printed'), [
                'type' => 'item',
                'ids' => [$uAUnprinted->id],
            ])->assertForbidden();
        } finally {
            if ($unitIds !== []) {
                AssetItem::whereIn('id', $unitIds)->delete();
            }
            $batchMixed?->delete();
            $batchAllPrinted?->delete();
            $batchEmpty?->delete();
            $assetA?->delete();
            $assetB?->delete();
            ActivityLog::whereIn('user_id', [$kkk->id, $borrower->id])->delete();
            User::whereIn('email', ['qrpf-kkk-2@latekaje.test', 'qrpf-user@latekaje.test'])->delete();
        }
    }
}
