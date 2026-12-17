<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetItems\Pages\ListAssetItems;
use App\Filament\Resources\Procurements\Pages\EditProcurement;
use App\Filament\Resources\Procurements\Pages\ListProcurements;
use App\Filament\Resources\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurements\RelationManagers\AssetItemsRelationManager;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\FundingSource;
use App\Models\Loan;
use App\Models\Location;
use App\Models\Procurement;
use App\Models\ProcurementItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\AssetCodeGenerator;
use App\Services\AssetItemService;
use App\Services\GovernanceService;
use App\Services\LoanService;
use App\Services\ProcurementService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProcurementTransferTest extends TestCase
{
    public function test_reassign_units_between_batches_keeps_identity_syncs_totals_and_allows_safe_delete_of_empty_batch(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'pt-kkk-1@latekaje.test'],
            ['name' => 'KKK Transfer 1', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $labKkpi = Location::where('key', 'lab_kkpi')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();

        $funding = FundingSource::create([
            'name' => 'BOS Transfer Test 2026',
            'source_type' => FundingSource::TYPE_PURCHASE,
            'fiscal_year' => 2026,
            'is_active' => true,
        ]);

        $routerAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Router Uji Transfer Batch',
            'spesifikasi' => 'RB750Gr3',
            'kegunaan' => 'Praktik Siswa',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);

        $switchAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Switch Uji Transfer Batch',
            'spesifikasi' => 'CSS106-5G-1S',
            'kegunaan' => 'Praktik Siswa',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);

        $batchA = null;
        $batchB = null;
        $batchDraft = null;
        $createdUnitIds = [];

        try {
            $this->actingAs($kkk);

            $batchA = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'funding_source_id' => $funding->id,
                'received_at' => today()->subDays(2),
                'created_by' => $kkk->id,
            ]);

            ProcurementItem::create([
                'procurement_id' => $batchA->id,
                'asset_id' => $routerAsset->id,
                'location_id' => $gudang->id,
                'storage_spot' => 'Almari A1',
                'quantity' => 2,
                'unit_price' => 450000,
                'initial_condition' => 'baik',
                'initial_status' => AssetItem::STATUS_AVAILABLE,
                'serial_numbers_text' => "SN-RTR-01\nSN-RTR-02",
            ]);

            ProcurementService::generateInventory($batchA);

            $batchB = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'funding_source_id' => $funding->id,
                'received_at' => today()->subDay(),
                'created_by' => $kkk->id,
            ]);

            ProcurementItem::create([
                'procurement_id' => $batchB->id,
                'asset_id' => $switchAsset->id,
                'location_id' => $gudang->id,
                'storage_spot' => 'Almari B1',
                'quantity' => 1,
                'unit_price' => 300000,
                'initial_condition' => 'baik',
                'initial_status' => AssetItem::STATUS_AVAILABLE,
            ]);

            ProcurementService::generateInventory($batchB);

            $batchDraft = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'funding_source_id' => $funding->id,
                'received_at' => today(),
                'created_by' => $kkk->id,
            ]);

            $unitsA = AssetItem::where('procurement_id', $batchA->id)->orderBy('id')->get();
            $unitsB = AssetItem::where('procurement_id', $batchB->id)->orderBy('id')->get();
            $createdUnitIds = $unitsA->pluck('id')->merge($unitsB->pluck('id'))->all();

            $this->assertCount(2, $unitsA);
            $u1 = $unitsA[0];
            $u2 = $unitsA[1];

            // Set MAC, extra_specs, and mutasi lokasi pada u1 untuk memverifikasi semuanya tetap utuh 100%
            $u1->update([
                'location_id' => $labKkpi->id,
                'mac_address' => 'aa:bb:cc:dd:ee:01',
                'extra_specs' => [
                    'enabled' => true,
                    'active_fields' => [AssetItem::EXTRA_FIELD_MAC, AssetItem::EXTRA_FIELD_TECHNICAL_NOTE],
                    AssetItem::EXTRA_FIELD_TECHNICAL_NOTE => 'Port 5 untuk trunk lab',
                ],
            ]);
            $u1->refresh();
            $origQr1 = $u1->nomor_seri_atau_qr;
            $origSn1 = $u1->serial_number_pabrik;
            $origQr2 = $u2->nomor_seri_atau_qr;

            // 1. Pindah ke batch draft WAJIB ditolak ValidationException
            $draftRejected = false;
            try {
                ProcurementService::reassignUnitsToProcurement([$u1->id], $batchDraft, $kkk);
            } catch (ValidationException) {
                $draftRejected = true;
            }
            $this->assertTrue($draftRejected, 'Batch tujuan yang masih draft wajib ditolak');
            $this->assertSame($batchA->id, $u1->fresh()->procurement_id);

            // 2. Pindah u1 (Batch A -> Batch B)
            $res1 = ProcurementService::reassignUnitsToProcurement([$u1->id], $batchB, $kkk);
            $this->assertSame(['moved' => 1, 'skipped' => 0], $res1);

            $u1->refresh();
            $this->assertSame($batchB->id, $u1->procurement_id);
            $this->assertSame($origQr1, $u1->nomor_seri_atau_qr);
            $this->assertSame($origSn1, $u1->serial_number_pabrik);
            $this->assertSame('AA:BB:CC:DD:EE:01', $u1->mac_address);
            $this->assertSame('Port 5 untuk trunk lab', $u1->activeExtraSpecs()[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE] ?? null);
            $this->assertSame($labKkpi->id, $u1->location_id);
            $this->assertSame('Almari A1', $u1->storage_spot);
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $u1->status);
            $this->assertSame('baik', $u1->kondisi);
            $this->assertSame(450000, $u1->purchase_price);

            // ProcurementItem & totalPrice kedua batch ikut tersinkron
            $this->assertSame(1, (int) $batchA->items()->where('asset_id', $routerAsset->id)->sum('quantity'));
            $this->assertSame(450000, $batchA->totalPrice());
            $this->assertSame(1, (int) $batchB->items()->where('asset_id', $routerAsset->id)->sum('quantity'));
            $this->assertSame(750000, $batchB->totalPrice());

            // 3. Pindah [u1 (sudah di B), u2 (di A)] -> Batch B: u1 di-skip, u2 dipindah; Batch A jadi kosong & barisnya terhapus
            $res2 = ProcurementService::reassignUnitsToProcurement([$u1->id, $u2->id], $batchB, $kkk);
            $this->assertSame(['moved' => 1, 'skipped' => 1], $res2);

            $u2->refresh();
            $this->assertSame($batchB->id, $u2->procurement_id);
            $this->assertSame($origQr2, $u2->nomor_seri_atau_qr);
            $this->assertSame(0, $batchA->items()->count(), 'Baris ProcurementItem ber-qty 0 wajib terhapus');
            $this->assertSame(0, $batchA->totalPrice());
            $this->assertSame(2, (int) $batchB->items()->where('asset_id', $routerAsset->id)->sum('quantity'));
            $this->assertSame(1200000, $batchB->totalPrice());

            // Log audit tercatat
            $this->assertTrue(
                ActivityLog::where('action', 'procurement.units_reassigned')
                    ->where('subject_id', $batchB->id)
                    ->where('user_id', $kkk->id)
                    ->exists()
            );

            // 4. Hapus Batch A setelah kosong -> units_deleted = 0, dan unit di Batch B 100% selamat!
            $deletedBatch = ProcurementService::cancelAndDelete($batchA);
            $this->assertSame(0, $deletedBatch['units_deleted']);
            $this->assertNull(Procurement::find($batchA->id));
            $batchA = null;

            $this->assertSame(3, AssetItem::where('procurement_id', $batchB->id)->count());
            $this->assertNotNull(AssetItem::find($u1->id));
            $this->assertNotNull(AssetItem::find($u2->id));
        } finally {
            if ($createdUnitIds !== []) {
                AssetItem::whereIn('id', $createdUnitIds)->delete();
            }
            foreach ([$batchA, $batchB, $batchDraft] as $b) {
                if ($b) {
                    AssetItem::where('procurement_id', $b->id)->delete();
                    ActivityLog::where('subject_type', 'Procurement')->where('subject_id', $b->id)->delete();
                    $b->delete();
                }
            }
            ActivityLog::where('action', 'procurement.units_reassigned')->where('user_id', $kkk->id)->delete();
            $routerAsset->delete();
            $switchAsset->delete();
            $funding->delete();
            $kkk->delete();
        }
    }

    public function test_reassign_unassigned_to_batch_detach_from_batch_and_borrowed_unit_stays_safe(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'pt-kkk-2@latekaje.test'],
            ['name' => 'KKK Transfer 2', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $pcCat = AssetCategory::where('code', 'PC')->firstOrFail();

        $laptopAsset = Asset::create([
            'category_id' => $pcCat->id,
            'nama_alat' => 'Laptop Uji NonBatch & Pinjam',
            'spesifikasi' => 'Core i5',
            'kegunaan' => 'Praktik Siswa',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);

        $batchB = null;
        $batchC = null;
        $uFree = null;
        $loan = null;
        $createdUnitIds = [];

        try {
            $this->actingAs($kkk);

            $batchB = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today()->subDay(),
                'created_by' => $kkk->id,
            ]);

            ProcurementItem::create([
                'procurement_id' => $batchB->id,
                'asset_id' => $laptopAsset->id,
                'location_id' => $gudang->id,
                'storage_spot' => 'Rak B',
                'quantity' => 2,
                'unit_price' => 8000000,
                'initial_condition' => 'baik',
                'initial_status' => AssetItem::STATUS_AVAILABLE,
            ]);
            ProcurementService::generateInventory($batchB);
            $batchB->refresh();

            $batchC = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_LEGACY,
                'received_at' => today(),
                'created_by' => $kkk->id,
            ]);

            ProcurementItem::create([
                'procurement_id' => $batchC->id,
                'asset_id' => $laptopAsset->id,
                'location_id' => $gudang->id,
                'storage_spot' => 'Rak C',
                'quantity' => 1,
                'unit_price' => 8000000,
                'initial_condition' => 'baik',
                'initial_status' => AssetItem::STATUS_AVAILABLE,
            ]);
            ProcurementService::generateInventory($batchC);
            $batchC->refresh();

            // Buat 1 unit Non-Batch (procurement_id = null)
            $uFree = AssetItemService::bulkCreate(
                asset: $laptopAsset,
                qty: 1,
                locationId: $gudang->id,
                kondisi: 'baik',
                status: AssetItem::STATUS_AVAILABLE,
                storageSpot: 'Meja Persiapan',
                procurementId: null,
                purchasePrice: 7500000,
                factorySerials: ['SN-NON-001'],
            )->firstOrFail();

            $unitsB = AssetItem::where('procurement_id', $batchB->id)->orderBy('id')->get();
            $unitsC = AssetItem::where('procurement_id', $batchC->id)->orderBy('id')->get();
            $createdUnitIds = array_merge([$uFree->id], $unitsB->pluck('id')->all(), $unitsC->pluck('id')->all());

            $freeQr = $uFree->nomor_seri_atau_qr;

            // 1. Masukkan Unit Non-Batch ke Batch B lewat Header Action AssetItemsRelationManager di ViewProcurement
            Livewire::test(AssetItemsRelationManager::class, [
                'ownerRecord' => $batchB,
                'pageClass' => ViewProcurement::class,
            ])
                ->assertTableActionVisible('attachUnassignedUnits')
                ->callTableAction('attachUnassignedUnits', data: [
                    'unit_ids' => [$uFree->id],
                ])
                ->assertHasNoTableActionErrors()
                ->assertNotified();

            $uFree->refresh();
            $this->assertSame($batchB->id, $uFree->procurement_id);
            $this->assertSame($freeQr, $uFree->nomor_seri_atau_qr);
            $this->assertSame('SN-NON-001', $uFree->serial_number_pabrik);
            $this->assertSame(7500000, $uFree->purchase_price);
            $this->assertSame(3, (int) $batchB->items()->sum('quantity'));
            $this->assertSame(23500000, $batchB->totalPrice());

            // 2. Pinjam uFree (status = dipinjam) -> pindahkan dari Batch B ke Batch C lewat Row Action RelationManager
            $loan = LoanService::borrow($uFree->id, 'Siswa Pinjam Transfer', 'XI TJKT A', '123456');
            $uFree->refresh();
            $this->assertSame(AssetItem::STATUS_BORROWED, $uFree->status);

            Livewire::test(AssetItemsRelationManager::class, [
                'ownerRecord' => $batchB,
                'pageClass' => ViewProcurement::class,
            ])
                ->callTableAction('reassignBatch', $uFree, data: [
                    'mode' => 'move',
                    'target_procurement_id' => $batchC->id,
                ])
                ->assertHasNoTableActionErrors()
                ->assertNotified('Batch unit diperbarui');

            $uFree->refresh();
            $loan->refresh();
            $this->assertSame($batchC->id, $uFree->procurement_id);
            $this->assertSame(AssetItem::STATUS_BORROWED, $uFree->status, 'Status dipinjam tidak boleh berubah');
            $this->assertSame('aktif', $loan->status);
            $this->assertSame($uFree->id, $loan->asset_item_id);
            $this->assertSame(2, (int) $batchB->items()->sum('quantity'));
            $this->assertSame(16000000, $batchB->totalPrice());
            $this->assertSame(2, (int) $batchC->items()->sum('quantity'));
            $this->assertSame(15500000, $batchC->totalPrice());

            // 3b. Bulk Action di AssetItemsRelationManager: lepas sisa unit di Batch B ke Non-Batch (null)
            $remainingInB = AssetItem::where('procurement_id', $batchB->id)->get();
            $this->assertCount(2, $remainingInB);
            $batchOptionsExcludingB = ProcurementService::generatedBatchOptions($batchB->id);
            $this->assertArrayNotHasKey($batchB->id, $batchOptionsExcludingB);
            $this->assertArrayHasKey($batchC->id, $batchOptionsExcludingB);

            Livewire::test(AssetItemsRelationManager::class, [
                'ownerRecord' => $batchB,
                'pageClass' => ViewProcurement::class,
            ])
                ->callTableBulkAction('reassignBatchBulk', [$remainingInB[1]], data: [
                    'mode' => 'detach',
                ])
                ->assertHasNoTableActionErrors()
                ->assertNotified('Unit dilepas dari batch');

            $this->assertNull($remainingInB[1]->fresh()->procurement_id);

            // 3. Lepas unit pertama dari Batch B ke Non-Batch (null) lewat Bulk Action di ListAssetItems
            $uDetach = $unitsB[0];
            Livewire::test(ListAssetItems::class)
                ->callTableBulkAction('reassignBatchBulk', [$uDetach], data: [
                    'mode' => 'detach',
                ])
                ->assertHasNoTableActionErrors()
                ->assertNotified('Unit dilepas dari batch');

            $uDetach->refresh();
            $this->assertNull($uDetach->procurement_id);
            $this->assertSame(AssetItem::STATUS_AVAILABLE, $uDetach->status);
            $this->assertSame(8000000, $uDetach->purchase_price);
            $this->assertSame(0, (int) $batchB->items()->sum('quantity'));
            $this->assertSame(0, $batchB->totalPrice());
        } finally {
            if ($loan) {
                ActivityLog::where('subject_type', 'Loan')->where('subject_id', $loan->id)->delete();
                $loan->delete();
            }
            if ($createdUnitIds !== []) {
                AssetItem::whereIn('id', $createdUnitIds)->delete();
            }
            foreach ([$batchB, $batchC] as $b) {
                if ($b) {
                    AssetItem::where('procurement_id', $b->id)->delete();
                    ActivityLog::where('subject_type', 'Procurement')->where('subject_id', $b->id)->delete();
                    $b->delete();
                }
            }
            ActivityLog::where('action', 'procurement.units_reassigned')->where('user_id', $kkk->id)->delete();
            $laptopAsset->delete();
            $kkk->delete();
        }
    }

    public function test_transfer_photos_move_and_copy_and_max_limit_validation(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'pt-kkk-3@latekaje.test'],
            ['name' => 'KKK Transfer Foto', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $createdPaths = [];
        $batchA = null;
        $batchB = null;
        $batchC = null;
        $batchFull = null;

        try {
            $this->actingAs($kkk);

            $p1 = $this->createSanitizedDummyPhoto();
            $p2 = $this->createSanitizedDummyPhoto();
            $p3 = $this->createSanitizedDummyPhoto();
            $createdPaths = [$p1, $p2, $p3];

            $batchA = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today()->subDays(3),
                'photo_paths' => [$p1, $p2],
                'created_by' => $kkk->id,
            ]);

            $batchB = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today()->subDays(2),
                'photo_paths' => [$p3],
                'created_by' => $kkk->id,
            ]);

            $batchC = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today()->subDay(),
                'photo_paths' => [],
                'created_by' => $kkk->id,
            ]);

            // 1. Mode MOVE lewat ViewProcurement header action: pindah Foto #1 (index 0 = p1) dari Batch A -> Batch B
            Livewire::test(ViewProcurement::class, ['record' => $batchA->getRouteKey()])
                ->assertActionVisible('transferPhotos')
                ->callAction('transferPhotos', data: [
                    'photo_indexes' => ['0'],
                    'target_procurement_id' => $batchB->id,
                    'mode' => 'move',
                ])
                ->assertHasNoActionErrors()
                ->assertNotified("1 foto dipindahkan ke {$batchB->batch_code}");

            $batchA->refresh();
            $batchB->refresh();
            $this->assertSame([$p2], array_values($batchA->photo_paths ?? []));
            $this->assertSame([$p3, $p1], array_values($batchB->photo_paths ?? []));
            $this->assertTrue(Storage::disk('local')->exists($p1));
            $this->assertTrue(
                ActivityLog::where('action', 'procurement.photos_moved')
                    ->where('subject_id', $batchB->id)
                    ->exists()
            );

            // Hapus Batch A via cancelAndDelete -> hanya p2 terhapus, p1 di Batch B WAJIB tetap ada & bisa diakses!
            ProcurementService::cancelAndDelete($batchA);
            $batchA = null;
            $this->assertFalse(Storage::disk('local')->exists($p2));
            $this->assertTrue(Storage::disk('local')->exists($p1), 'Foto yang sudah dipindahkan tidak boleh ikut terhapus saat batch asal dihapus');
            $this->actingAs($kkk)->get(route('files.procurements.photo', ['procurement' => $batchB, 'index' => 1]))->assertOk();

            // 2. Mode COPY lewat ListProcurements row action: salin Foto #2 (index 1 = p1) dari Batch B -> Batch C
            Livewire::test(ListProcurements::class)
                ->callTableAction('transferPhotos', $batchB, data: [
                    'photo_indexes' => ['1'],
                    'target_procurement_id' => $batchC->id,
                    'mode' => 'copy',
                ])
                ->assertHasNoTableActionErrors()
                ->assertNotified("1 foto disalin ke {$batchC->batch_code}");

            $batchB->refresh();
            $batchC->refresh();
            $this->assertCount(2, $batchB->photo_paths ?? []);
            $this->assertCount(1, $batchC->photo_paths ?? []);
            $copiedPath = $batchC->photo_paths[0];
            $createdPaths[] = $copiedPath;
            $this->assertNotSame($p1, $copiedPath, 'Mode salin harus membuat salinan file baru ber-UUID terpisah');
            $this->assertTrue(Storage::disk('local')->exists($copiedPath));
            $this->assertTrue(
                ActivityLog::where('action', 'procurement.photos_copied')
                    ->where('subject_id', $batchC->id)
                    ->exists()
            );

            // Hapus Batch B -> p3 & p1 terhapus, namun file hasil salin di Batch C WAJIB tetap utuh & dapat diakses!
            ProcurementService::cancelAndDelete($batchB);
            $batchB = null;
            $this->assertFalse(Storage::disk('local')->exists($p1));
            $this->assertFalse(Storage::disk('local')->exists($p3));
            $this->assertTrue(Storage::disk('local')->exists($copiedPath));
            $this->actingAs($kkk)->get(route('files.procurements.photo', ['procurement' => $batchC, 'index' => 0]))->assertOk();

            // 3. Validasi batas maksimal 10 foto di batch tujuan
            $ninePhotos = [];
            for ($i = 0; $i < 9; $i++) {
                $p = $this->createSanitizedDummyPhoto();
                $ninePhotos[] = $p;
                $createdPaths[] = $p;
            }
            $extra1 = $this->createSanitizedDummyPhoto();
            $createdPaths[] = $extra1;
            $batchC->update(['photo_paths' => [$copiedPath, $extra1]]);

            $batchFull = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today(),
                'photo_paths' => $ninePhotos,
                'created_by' => $kkk->id,
            ]);

            $limitRejected = false;
            try {
                ProcurementService::transferPhotos($batchC, $batchFull, [0, 1], copy: true, actor: $kkk);
            } catch (ValidationException) {
                $limitRejected = true;
            }
            $this->assertTrue($limitRejected, 'Transfer foto yang menyebabkan total > 10 wajib ditolak ValidationException');
            $this->assertCount(9, $batchFull->fresh()->photo_paths ?? []);

            // 4. Validasi tolak batch tujuan sama dengan asal, index kosong, atau index invalid
            $selfRejected = false;
            try {
                ProcurementService::transferPhotos($batchC, $batchC, [0], copy: false, actor: $kkk);
            } catch (ValidationException) {
                $selfRejected = true;
            }
            $this->assertTrue($selfRejected);

            $emptyRejected = false;
            try {
                ProcurementService::transferPhotos($batchC, $batchFull, [], copy: false, actor: $kkk);
            } catch (ValidationException) {
                $emptyRejected = true;
            }
            $this->assertTrue($emptyRejected);

            $oobRejected = false;
            try {
                ProcurementService::transferPhotos($batchC, $batchFull, [99], copy: false, actor: $kkk);
            } catch (ValidationException) {
                $oobRejected = true;
            }
            $this->assertTrue($oobRejected);

            // 5. Jika mode copy gagal di foto kedua (file fisik hilang), file hasil copy pertama WAJIB ikut dibersihkan (cleanup)
            $beforeFiles = collect(Storage::disk('local')->allFiles('procurements'));
            $batchWithMissingSecond = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today(),
                'photo_paths' => [$copiedPath, 'procurements/2026/12/nonexistent-missing.jpg'],
                'created_by' => $kkk->id,
            ]);
            $copyRollbackTriggered = false;
            try {
                ProcurementService::transferPhotos($batchWithMissingSecond, $batchC, [0, 1], copy: true, actor: $kkk);
            } catch (ValidationException) {
                $copyRollbackTriggered = true;
            } finally {
                $batchWithMissingSecond->delete();
            }
            $this->assertTrue($copyRollbackTriggered);
            $afterFiles = collect(Storage::disk('local')->allFiles('procurements'));
            $this->assertSame($beforeFiles->sort()->values()->all(), $afterFiles->sort()->values()->all(), 'File copy yatim wajib dibersihkan saat transaksi transfer foto gagal');
        } finally {
            foreach ($createdPaths as $path) {
                Storage::disk('local')->delete($path);
            }
            foreach ([$batchA, $batchB, $batchC, $batchFull] as $b) {
                if ($b) {
                    ActivityLog::where('subject_type', 'Procurement')->where('subject_id', $b->id)->delete();
                    $b->delete();
                }
            }
            ActivityLog::whereIn('action', ['procurement.photos_moved', 'procurement.photos_copied'])
                ->where('user_id', $kkk->id)
                ->delete();
            $kkk->delete();
        }
    }

    public function test_authorization_and_price_privacy_for_unit_and_photo_transfers(): void
    {
        $superadmin = User::updateOrCreate(
            ['email' => 'pt-sa@latekaje.test'],
            ['name' => 'SA Auth Transfer', 'password' => 'secret1234', 'role' => 'superadmin', 'is_active' => true, 'must_change_password' => false],
        );
        $kkk = User::updateOrCreate(
            ['email' => 'pt-kkk-4@latekaje.test'],
            ['name' => 'KKK Auth Transfer', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'pt-toolman@latekaje.test'],
            ['name' => 'Toolman Auth Transfer', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $assistant = User::updateOrCreate(
            ['email' => 'pt-assistant@latekaje.test'],
            ['name' => 'Prakerin Auth Transfer', 'password' => 'secret1234', 'role' => 'assistant', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'pt-borrower@latekaje.test'],
            ['name' => 'Peminjam Auth Transfer', 'code' => 'PTBOR01', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $gudang = Location::where('key', 'gudang')->firstOrFail();
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();

        $asset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => 'Switch Auth Transfer Test',
            'spesifikasi' => '8-Port Gigabit',
            'kegunaan' => 'Praktik Siswa',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);

        $prevDelegation = Setting::where('key', GovernanceService::KEY_DELEGATION_ENABLED)->value('value');
        $prevUntil = Setting::where('key', GovernanceService::KEY_DELEGATION_UNTIL)->value('value');

        $batch1 = null;
        $batch2 = null;
        $photo1 = null;
        $unitIds = [];

        try {
            $this->actingAs($kkk);
            $photo1 = $this->createSanitizedDummyPhoto();

            $batch1 = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today()->subDay(),
                'photo_paths' => [$photo1],
                'created_by' => $kkk->id,
            ]);
            ProcurementItem::create([
                'procurement_id' => $batch1->id,
                'asset_id' => $asset->id,
                'location_id' => $gudang->id,
                'quantity' => 2,
                'unit_price' => 7750000,
                'initial_condition' => 'baik',
                'initial_status' => AssetItem::STATUS_AVAILABLE,
            ]);
            ProcurementService::generateInventory($batch1);
            $batch1->refresh();

            $batch2 = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today(),
                'photo_paths' => [],
                'created_by' => $kkk->id,
            ]);
            ProcurementItem::create([
                'procurement_id' => $batch2->id,
                'asset_id' => $asset->id,
                'location_id' => $gudang->id,
                'quantity' => 1,
                'unit_price' => 5000000,
                'initial_condition' => 'baik',
                'initial_status' => AssetItem::STATUS_AVAILABLE,
            ]);
            ProcurementService::generateInventory($batch2);
            $batch2->refresh();

            $units1 = AssetItem::where('procurement_id', $batch1->id)->orderBy('id')->get();
            $units2 = AssetItem::where('procurement_id', $batch2->id)->orderBy('id')->get();
            $unitIds = $units1->pluck('id')->merge($units2->pluck('id'))->all();
            $unit = $units1[0];

            // 1. Delegasi OFF -> Toolman, Prakerin, Peminjam WAJIB ditolak 403 di server & tersembunyi di UI
            GovernanceService::setToolmanDelegation(false, null, $kkk);

            foreach ([$toolman, $assistant, $borrower] as $blockedUser) {
                $unitBlocked = false;
                try {
                    ProcurementService::reassignUnitsToProcurement([$unit->id], $batch2, $blockedUser);
                } catch (HttpException $e) {
                    $unitBlocked = $e->getStatusCode() === 403;
                }
                $this->assertTrue($unitBlocked, "Role {$blockedUser->role} wajib ditolak 403 memindah unit");

                $photoBlocked = false;
                try {
                    ProcurementService::transferPhotos($batch1, $batch2, [0], false, $blockedUser);
                } catch (HttpException $e) {
                    $photoBlocked = $e->getStatusCode() === 403;
                }
                $this->assertTrue($photoBlocked, "Role {$blockedUser->role} wajib ditolak 403 memindah foto");

                $this->actingAs($blockedUser);
                $uiUnitBlocked = false;
                try {
                    \App\Filament\Resources\AssetItems\Tables\AssetItemsTable::handleReassignUnitsAction([$unit->id], [
                        'mode' => 'move',
                        'target_procurement_id' => $batch2->id,
                    ]);
                } catch (HttpException $e) {
                    $uiUnitBlocked = $e->getStatusCode() === 403;
                }
                $this->assertTrue($uiUnitBlocked, "Handler action unit untuk {$blockedUser->role} wajib ditolak 403");

                $uiPhotoBlocked = false;
                try {
                    \App\Filament\Resources\Procurements\ProcurementResource::handleTransferPhotosAction($batch1, [
                        'photo_indexes' => ['0'],
                        'target_procurement_id' => $batch2->id,
                        'mode' => 'move',
                    ]);
                } catch (HttpException $e) {
                    $uiPhotoBlocked = $e->getStatusCode() === 403;
                }
                $this->assertTrue($uiPhotoBlocked, "Handler action foto untuk {$blockedUser->role} wajib ditolak 403");
            }

            // UI hidden checks saat Delegasi OFF untuk Toolman
            $this->actingAs($toolman);
            Livewire::test(ListAssetItems::class)
                ->assertTableActionHidden('reassignBatch', $unit)
                ->assertTableBulkActionHidden('reassignBatchBulk');

            Livewire::test(ViewProcurement::class, ['record' => $batch1->getRouteKey()])
                ->assertActionHidden('transferPhotos');

            Livewire::test(ListProcurements::class)
                ->assertTableActionHidden('transferPhotos', $batch1);

            Livewire::test(AssetItemsRelationManager::class, [
                'ownerRecord' => $batch1,
                'pageClass' => ViewProcurement::class,
            ])
                ->assertTableActionHidden('attachUnassignedUnits')
                ->assertTableActionHidden('reassignBatch', $unit)
                ->assertTableBulkActionHidden('reassignBatchBulk');

            // 2. Delegasi ON -> Toolman DIIZINKAN memindah unit & foto, dan harga unit tetap utuh & tersembunyi!
            GovernanceService::setToolmanDelegation(true, 24, $kkk);

            $dropdownOptions = ProcurementService::generatedBatchOptions();
            foreach ($dropdownOptions as $label) {
                $this->assertStringNotContainsString('Rp', $label, 'Dropdown batch tujuan tidak boleh memuat nominal Rp');
                $this->assertStringNotContainsString('7.750.000', $label);
                $this->assertStringNotContainsString('7750000', $label);
            }

            $this->actingAs($toolman);
            Livewire::test(ListAssetItems::class)
                ->assertTableActionVisible('reassignBatch', $unit)
                ->assertTableBulkActionVisible('reassignBatchBulk')
                ->assertDontSee('7.750.000')
                ->callTableAction('reassignBatch', $unit, data: [
                    'mode' => 'move',
                    'target_procurement_id' => $batch2->id,
                ])
                ->assertHasNoTableActionErrors()
                ->assertNotified('Batch unit diperbarui');

            $unit->refresh();
            $this->assertSame($batch2->id, $unit->procurement_id);
            $this->assertSame(7750000, $unit->purchase_price, 'Harga perolehan rahasia unit wajib tetap utuh saat dipindah oleh Toolman');

            // RelationManager saat Delegasi ON: Toolman juga dapat melihat tombol + Masukkan Unit Non-Batch & Pindah / Lepas Batch
            Livewire::test(AssetItemsRelationManager::class, [
                'ownerRecord' => $batch2,
                'pageClass' => ViewProcurement::class,
            ])
                ->assertTableActionVisible('attachUnassignedUnits')
                ->assertTableActionVisible('reassignBatch', $unit)
                ->assertTableBulkActionVisible('reassignBatchBulk')
                ->assertDontSee('7.750.000');

            // Toolman juga dapat memindahkan foto saat Delegasi ON
            Livewire::test(ViewProcurement::class, ['record' => $batch1->getRouteKey()])
                ->assertActionVisible('transferPhotos')
                ->callAction('transferPhotos', data: [
                    'photo_indexes' => ['0'],
                    'target_procurement_id' => $batch2->id,
                    'mode' => 'move',
                ])
                ->assertHasNoActionErrors()
                ->assertNotified("1 foto dipindahkan ke {$batch2->batch_code}");

            $this->assertCount(0, $batch1->fresh()->photo_paths ?? []);
            $this->assertCount(1, $batch2->fresh()->photo_paths ?? []);

            // 3. Super Admin juga selalu diizinkan memindahkan unit kembali
            $resSa = ProcurementService::reassignUnitsToProcurement([$unit->id], $batch1, $superadmin);
            $this->assertSame(['moved' => 1, 'skipped' => 0], $resSa);
            $this->assertSame($batch1->id, $unit->fresh()->procurement_id);
            $this->assertSame(7750000, $unit->fresh()->purchase_price);
        } finally {
            Setting::set(GovernanceService::KEY_DELEGATION_ENABLED, (string) ($prevDelegation ?? '0'));
            Setting::set(GovernanceService::KEY_DELEGATION_UNTIL, (string) ($prevUntil ?? ''));
            if ($photo1) {
                Storage::disk('local')->delete($photo1);
            }
            if ($unitIds !== []) {
                AssetItem::whereIn('id', $unitIds)->delete();
            }
            foreach ([$batch1, $batch2] as $b) {
                if ($b) {
                    AssetItem::where('procurement_id', $b->id)->delete();
                    ActivityLog::where('subject_type', 'Procurement')->where('subject_id', $b->id)->delete();
                    $b->delete();
                }
            }
            ActivityLog::whereIn('user_id', [$superadmin->id, $kkk->id, $toolman->id])
                ->whereIn('action', ['governance.delegation_on', 'governance.delegation_off', 'procurement.units_reassigned', 'procurement.photos_moved'])
                ->delete();
            $asset->delete();
            $superadmin->delete();
            $kkk->delete();
            $toolman->delete();
            $assistant->delete();
            $borrower->delete();
        }
    }

    public function test_batch_photo_preview_renders_once_on_view_and_once_on_edit_without_duplication(): void
    {
        $kkk = User::updateOrCreate(
            ['email' => 'pt-kkk-5@latekaje.test'],
            ['name' => 'KKK Preview Test', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $photoPath = null;
        $batch = null;

        try {
            $this->actingAs($kkk);
            $photoPath = $this->createSanitizedDummyPhoto();

            $batch = Procurement::create([
                'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
                'entry_type' => Procurement::TYPE_NEW,
                'received_at' => today(),
                'photo_paths' => [$photoPath],
                'created_by' => $kkk->id,
            ]);

            // Halaman Detail (ViewProcurement): hanya tampil Galeri Foto Tersimpan 1x, tanpa FileUpload FilePond
            $viewComponent = Livewire::test(ViewProcurement::class, ['record' => $batch->getRouteKey()])
                ->assertOk()
                ->assertSee('Galeri Foto Tersimpan (Privat)')
                ->assertSee('Foto #1')
                ->assertSee('Buka penuh')
                ->assertDontSee('Foto Fisik Barang Masuk');

            $viewHtml = $viewComponent->html();
            $this->assertSame(1, substr_count($viewHtml, 'Galeri Foto Tersimpan (Privat)'));
            $this->assertSame(1, substr_count($viewHtml, 'Buka penuh'));

            // Halaman Ubah (EditProcurement): hanya tampil FileUpload, tanpa blok existing_photos_preview ganda
            Livewire::test(EditProcurement::class, ['record' => $batch->getRouteKey()])
                ->assertOk()
                ->assertSee('Foto Fisik Barang Masuk')
                ->assertDontSee('Galeri Foto Tersimpan (Privat)')
                ->assertDontSee('Buka penuh');
        } finally {
            if ($photoPath) {
                Storage::disk('local')->delete($photoPath);
            }
            if ($batch) {
                $batch->delete();
            }
            $kkk->delete();
        }
    }

    private function createSanitizedDummyPhoto(): string
    {
        $img = imagecreatetruecolor(40, 30);
        ob_start();
        imagepng($img);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($img);

        $rawPath = 'procurements/raw/test_'.uniqid('', true).'.png';
        Storage::disk('local')->put($rawPath, $pngBytes);

        return ProcurementService::sanitizePhotos([$rawPath])[0];
    }
}
