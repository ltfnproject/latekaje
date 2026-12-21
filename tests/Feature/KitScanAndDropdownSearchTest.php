<?php

namespace Tests\Feature;

use App\Filament\Pages\ScanLookup;
use App\Filament\Resources\AssetItems\Pages\EditAssetItem;
use App\Filament\Resources\AssetItems\Pages\ListAssetItems;
use App\Filament\Resources\Consumables\Pages\ListConsumables;
use App\Filament\Resources\DamageTickets\Pages\CreateDamageTicket;
use App\Filament\Resources\Kits\Pages\EditKit;
use App\Filament\Resources\Kits\RelationManagers\KitItemsRelationManager;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\FundingSource;
use App\Models\Kit;
use App\Models\KitItem;
use App\Models\Location;
use App\Models\Member;
use App\Models\Procurement;
use App\Models\Setting;
use App\Models\User;
use App\Services\AssetCodeGenerator;
use App\Services\GovernanceService;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Tests\TestCase;

class KitScanAndDropdownSearchTest extends TestCase
{
    public function test_server_side_search_finds_items_beyond_500_limit_and_respects_filters(): void
    {
        $admin = User::updateOrCreate(
            ['email' => 'ksd-admin-1@latekaje.test'],
            ['name' => 'Admin KSD 1', 'password' => 'secret1234', 'role' => 'superadmin', 'is_active' => true, 'must_change_password' => false],
        );

        $location = Location::where('key', 'gudang')->firstOrFail();
        $category = AssetCategory::firstOrFail();

        $fillerAsset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-KSDFILL',
            'nama_alat' => 'Unit Filler Uji KSD',
            'jenis' => 'Router',
            'spesifikasi' => 'Filler Specification',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $targetAsset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-KSDTGT',
            'nama_alat' => 'MikroTikBeyond500 Test',
            'jenis' => 'Router',
            'spesifikasi' => 'SpekUnik500 Dual Band SFP+',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $otherKit = null;
        $mainKit = null;
        $bulkFillerIds = [];
        $targetBulk = null;
        $memberTarget = null;
        $consumable = null;
        $createdUnitIds = [];

        try {
            $now = now();
            $rows = [];
            for ($i = 1; $i <= 520; $i++) {
                $rows[] = [
                    'asset_id' => $fillerAsset->id,
                    'nomor_seri_atau_qr' => sprintf('TJKT-AAA-%04d', $i),
                    'status' => AssetItem::STATUS_AVAILABLE,
                    'kondisi' => 'baik',
                    'location_id' => $location->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                AssetItem::insert($chunk);
            }
            $createdUnitIds = AssetItem::where('asset_id', $fillerAsset->id)->pluck('id')->all();

            $targetUnit = AssetItem::create([
                'asset_id' => $targetAsset->id,
                'nomor_seri_atau_qr' => 'TJKT-ZZZ-9999',
                'serial_number_pabrik' => 'SN-BEYOND-500',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
                'mac_address' => 'DE:AD:BE:EF:12:34',
                'extra_specs' => [
                    'enabled' => true,
                    'active_fields' => [AssetItem::EXTRA_FIELD_MAC],
                ],
            ]);
            $createdUnitIds[] = $targetUnit->id;

            $inactiveMacUnit = AssetItem::create([
                'asset_id' => $targetAsset->id,
                'nomor_seri_atau_qr' => 'TJKT-ZZZ-9998',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
                'mac_address' => 'CA:FE:BA:BE:00:01',
                'extra_specs' => [
                    'enabled' => false,
                    'active_fields' => [AssetItem::EXTRA_FIELD_MAC],
                ],
            ]);
            $createdUnitIds[] = $inactiveMacUnit->id;

            $installedUnit = AssetItem::create([
                'asset_id' => $targetAsset->id,
                'nomor_seri_atau_qr' => 'TJKT-ZZZ-9997',
                'status' => AssetItem::STATUS_INSTALLED,
                'kondisi' => 'baik',
                'location_id' => $location->id,
            ]);
            $createdUnitIds[] = $installedUnit->id;

            $retiredUnit = AssetItem::create([
                'asset_id' => $targetAsset->id,
                'nomor_seri_atau_qr' => 'TJKT-ZZZ-9996',
                'status' => AssetItem::STATUS_RETIRED,
                'kondisi' => 'rusak_total',
                'location_id' => $location->id,
            ]);
            $createdUnitIds[] = $retiredUnit->id;

            $otherKit = Kit::create([
                'code' => 'TJKT-KIT-KSDOTH',
                'name' => 'Kit Lain KSD',
                'location_id' => $location->id,
                'is_active' => true,
            ]);
            $mainKit = Kit::create([
                'code' => 'TJKT-KIT-KSDMAIN',
                'name' => 'Kit Utama KSD',
                'location_id' => $location->id,
                'is_active' => true,
            ]);

            $takenUnit = AssetItem::create([
                'asset_id' => $targetAsset->id,
                'nomor_seri_atau_qr' => 'TJKT-ZZZ-9995',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
            ]);
            $createdUnitIds[] = $takenUnit->id;
            $otherKit->items()->create([
                'item_type' => KitItem::TYPE_UNIT,
                'asset_item_id' => $takenUnit->id,
                'quantity' => 1,
            ]);

            // BulkStock untuk uji search wadah di Kit
            for ($i = 1; $i <= 55; $i++) {
                $b = BulkStock::create([
                    'asset_id' => $fillerAsset->id,
                    'location_id' => $location->id,
                    'container_qr' => sprintf('TJKT-BLK-A%03d', $i),
                    'label' => sprintf('AAA Wadah Filler %03d', $i),
                    'total_qty' => 10,
                    'available_qty' => 10,
                ]);
                $bulkFillerIds[] = $b->id;
            }
            $targetBulk = BulkStock::create([
                'asset_id' => $targetAsset->id,
                'location_id' => $location->id,
                'container_qr' => 'TJKT-BLK-Z999',
                'label' => 'ZZZ Wadah Kabel Unik',
                'total_qty' => 20,
                'available_qty' => 20,
            ]);

            // Member & Consumable untuk uji search penerima BHP
            $memberTarget = Member::create([
                'code' => 'NIS-KSD-9999',
                'name' => 'Zzzz Penerima BHP Unik',
                'group' => 'XII TJKT B',
                'member_type' => Member::TYPE_STUDENT,
                'aktif' => true,
            ]);
            $consumable = Consumable::create([
                'name' => 'RJ45 Uji Search KSD',
                'category_label' => 'Konektor',
                'unit' => 'pcs',
                'stock' => 50,
                'min_stock' => 5,
                'location_id' => $location->id,
                'is_active' => true,
            ]);

            // 1. Uji helper AssetItem::searchSelectOptions langsung
            $initial = AssetItem::searchSelectOptions('');
            $this->assertLessThanOrEqual(50, count($initial));
            $this->assertArrayNotHasKey($targetUnit->id, $initial);

            $this->assertArrayHasKey($targetUnit->id, AssetItem::searchSelectOptions('ZZZ-9999'));
            $this->assertArrayHasKey($targetUnit->id, AssetItem::searchSelectOptions('sn-beyond-500'));
            $this->assertArrayHasKey($targetUnit->id, AssetItem::searchSelectOptions('dead.beef.1234'));
            $this->assertArrayNotHasKey($inactiveMacUnit->id, AssetItem::searchSelectOptions('cafebabe0001'));
            $this->assertArrayHasKey($targetUnit->id, AssetItem::searchSelectOptions('mikrotikbeyond500'));
            $this->assertArrayHasKey($targetUnit->id, AssetItem::searchSelectOptions('spekunik500'));

            $this->actingAs($admin);

            // 2. Uji KitItemsRelationManager addUnit (server-side search & filter) + addBulk
            $kitLw = Livewire::test(KitItemsRelationManager::class, [
                'ownerRecord' => $mainKit,
                'pageClass' => EditKit::class,
            ]);
            $kitLw->assertTableActionExists('addUnit');
            $kitLw->mountTableAction('addUnit');

            $addUnitSchema = $kitLw->instance()->getMountedTableActionForm();
            $this->assertNotNull($addUnitSchema);
            /** @var Select $unitSelect */
            $unitSelect = collect($addUnitSchema->getFlatComponents())
                ->first(fn ($c) => $c instanceof Select && $c->getName() === 'asset_item_ids');
            $this->assertNotNull($unitSelect);
            $this->assertTrue($unitSelect->isMultiple());
            $this->assertLessThanOrEqual(50, count($unitSelect->getOptions()));

            $kitResults = $unitSelect->getSearchResults('ZZZ-999');
            $this->assertArrayHasKey($targetUnit->id, $kitResults);
            $this->assertArrayNotHasKey($installedUnit->id, $kitResults);
            $this->assertArrayNotHasKey($retiredUnit->id, $kitResults);
            $this->assertArrayNotHasKey($takenUnit->id, $kitResults);
            $unitSelect->state([$targetUnit->id]);
            $this->assertArrayHasKey($targetUnit->id, $unitSelect->getOptionLabels());
            $kitLw->unmountTableAction();

            $kitLw->mountTableAction('addBulk');
            $addBulkSchema = $kitLw->instance()->getMountedTableActionForm();
            $this->assertNotNull($addBulkSchema);
            /** @var Select $bulkSelect */
            $bulkSelect = collect($addBulkSchema->getFlatComponents())
                ->first(fn ($c) => $c instanceof Select && $c->getName() === 'bulk_stock_id');
            $this->assertNotNull($bulkSelect);
            $this->assertLessThanOrEqual(50, count($bulkSelect->getOptions()));
            $this->assertArrayHasKey($targetBulk->id, $bulkSelect->getSearchResults('z999'));
            $this->assertArrayHasKey($targetBulk->id, $bulkSelect->getSearchResults('mikrotikbeyond500'));
            $bulkSelect->state($targetBulk->id);
            $this->assertNotNull($bulkSelect->getOptionLabel());

            // 3. Uji AssetItemForm parent_asset_item_id
            $editLw = Livewire::test(EditAssetItem::class, ['record' => $targetUnit->getRouteKey()]);
            /** @var Select $parentSelect */
            $parentSelect = collect($editLw->instance()->form->getFlatComponents(withHidden: true))
                ->first(fn ($c) => $c instanceof Select && $c->getName() === 'parent_asset_item_id');
            $this->assertNotNull($parentSelect);
            $parentResults = $parentSelect->getSearchResults('ZZZ-999');
            // Mengecualikan $record sendiri & unit afkir, tetapi tetap menampilkan unit lain di luar 500
            $this->assertArrayNotHasKey($targetUnit->id, $parentResults);
            $this->assertArrayNotHasKey($retiredUnit->id, $parentResults);
            $this->assertArrayHasKey($takenUnit->id, $parentResults);

            // 4. Uji AssetItemsTable installFixed parent_asset_item_id
            $tableLw = Livewire::test(ListAssetItems::class);
            $tableLw->mountTableAction('installFixed', $targetUnit);
            $installSchema = $tableLw->instance()->getMountedTableActionForm();
            $this->assertNotNull($installSchema);
            /** @var Select $tableParentSelect */
            $tableParentSelect = collect($installSchema->getFlatComponents())
                ->first(fn ($c) => $c instanceof Select && $c->getName() === 'parent_asset_item_id');
            $this->assertNotNull($tableParentSelect);
            $tableParentResults = $tableParentSelect->getSearchResults('ZZZ-999');
            $this->assertArrayNotHasKey($targetUnit->id, $tableParentResults);
            $this->assertArrayNotHasKey($retiredUnit->id, $tableParentResults);
            $this->assertArrayHasKey($takenUnit->id, $tableParentResults);

            // 5. Uji DamageTicketResource asset_item_id
            $ticketLw = Livewire::test(CreateDamageTicket::class);
            /** @var Select $ticketUnitSelect */
            $ticketUnitSelect = collect($ticketLw->instance()->form->getFlatComponents())
                ->first(fn ($c) => $c instanceof Select && $c->getName() === 'asset_item_id');
            $this->assertNotNull($ticketUnitSelect);
            $this->assertLessThanOrEqual(50, count($ticketUnitSelect->getOptions()));
            $ticketResults = $ticketUnitSelect->getSearchResults('ZZZ-9999');
            $this->assertArrayHasKey($targetUnit->id, $ticketResults);
            $this->assertArrayNotHasKey($retiredUnit->id, $ticketUnitSelect->getSearchResults('ZZZ-9996'));
            $ticketUnitSelect->state($targetUnit->id);
            $this->assertStringContainsString('TJKT-ZZZ-9999', (string) $ticketUnitSelect->getOptionLabel());

            // 6. Uji ConsumableResource member_id (aktif, bukan is_active)
            $consLw = Livewire::test(ListConsumables::class);
            $consLw->mountTableAction('recordUsage', $consumable);
            $usageSchema = $consLw->instance()->getMountedTableActionForm();
            $this->assertNotNull($usageSchema);
            /** @var Select $memberSelect */
            $memberSelect = collect($usageSchema->getFlatComponents())
                ->first(fn ($c) => $c instanceof Select && $c->getName() === 'member_id');
            $this->assertNotNull($memberSelect);
            $this->assertArrayHasKey($memberTarget->id, $memberSelect->getSearchResults('zzzz penerima'));
            $this->assertArrayHasKey($memberTarget->id, $memberSelect->getSearchResults('nis-ksd-9999'));
            $this->assertArrayHasKey($memberTarget->id, $memberSelect->getSearchResults('xii tjkt b'));
            $memberSelect->state($memberTarget->id);
            $this->assertStringContainsString('Zzzz Penerima BHP Unik', (string) $memberSelect->getOptionLabel());
        } finally {
            $otherKit?->items()->delete();
            $mainKit?->items()->delete();
            $otherKit?->delete();
            $mainKit?->delete();
            if ($createdUnitIds !== []) {
                AssetItem::whereIn('id', $createdUnitIds)->delete();
            }
            if ($bulkFillerIds !== []) {
                BulkStock::whereIn('id', $bulkFillerIds)->delete();
            }
            $targetBulk?->delete();
            $consumable?->delete();
            $memberTarget?->delete();
            $targetAsset->delete();
            $fillerAsset->delete();
            $admin->delete();
        }
    }

    public function test_kit_multi_select_add_unit_adds_multiple_and_skips_unavailable(): void
    {
        $admin = User::updateOrCreate(
            ['email' => 'ksd-admin-2@latekaje.test'],
            ['name' => 'Admin KSD 2', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );

        $location = Location::where('key', 'gudang')->firstOrFail();
        $category = AssetCategory::firstOrFail();

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-KSDMS',
            'nama_alat' => 'Switch Multi Select Uji',
            'jenis' => 'Switch',
            'spesifikasi' => '8-Port',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $kitA = null;
        $kitB = null;
        $units = [];

        try {
            $kitA = Kit::create(['code' => 'TJKT-KIT-MS-A', 'name' => 'Kit MS A', 'location_id' => $location->id, 'is_active' => true]);
            $kitB = Kit::create(['code' => 'TJKT-KIT-MS-B', 'name' => 'Kit MS B', 'location_id' => $location->id, 'is_active' => true]);

            $u1 = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-MS-0001', 'status' => AssetItem::STATUS_AVAILABLE, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $u2 = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-MS-0002', 'status' => AssetItem::STATUS_AVAILABLE, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $uTaken = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-MS-0003', 'status' => AssetItem::STATUS_AVAILABLE, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $uInstalled = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-MS-0004', 'status' => AssetItem::STATUS_INSTALLED, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $units = [$u1, $u2, $uTaken, $uInstalled];

            $kitB->items()->create([
                'item_type' => KitItem::TYPE_UNIT,
                'asset_item_id' => $uTaken->id,
                'quantity' => 1,
            ]);

            $this->actingAs($admin);

            Livewire::test(KitItemsRelationManager::class, [
                'ownerRecord' => $kitA,
                'pageClass' => EditKit::class,
            ])
                ->callTableAction('addUnit', data: [
                    'asset_item_ids' => [$u1->id, $u2->id, $uTaken->id, $uInstalled->id],
                    'notes' => 'Batch pilih banyak',
                ]);

            $this->assertTrue($kitA->items()->where('asset_item_id', $u1->id)->exists());
            $this->assertTrue($kitA->items()->where('asset_item_id', $u2->id)->exists());
            $this->assertFalse($kitA->items()->where('asset_item_id', $uTaken->id)->exists());
            $this->assertFalse($kitA->items()->where('asset_item_id', $uInstalled->id)->exists());
            $this->assertTrue($kitB->items()->where('asset_item_id', $uTaken->id)->exists());
            $this->assertSame('Batch pilih banyak', $kitA->items()->where('asset_item_id', $u1->id)->value('notes'));
        } finally {
            $kitA?->items()->delete();
            $kitB?->items()->delete();
            $kitA?->delete();
            $kitB?->delete();
            foreach ($units as $u) {
                $u->delete();
            }
            $asset->delete();
            $admin->delete();
        }
    }

    public function test_kit_quick_scan_supports_unit_bulk_and_enforces_403_for_borrower(): void
    {
        $staff = User::updateOrCreate(
            ['email' => 'ksd-staff-3@latekaje.test'],
            ['name' => 'Toolman KSD 3', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'ksd-borrower-3@latekaje.test'],
            ['name' => 'Siswa KSD 3', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $location = Location::where('key', 'gudang')->firstOrFail();
        $category = AssetCategory::firstOrFail();

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-KSDSCAN',
            'nama_alat' => 'Router Uji Scan Kit',
            'jenis' => 'Router',
            'spesifikasi' => '5x Gigabit',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $kit = null;
        $otherKit = null;
        $bulk = null;
        $units = [];

        try {
            $kit = Kit::create(['code' => 'TJKT-KIT-SC-1', 'name' => 'Kit Scan 1', 'location_id' => $location->id, 'is_active' => true]);
            $otherKit = Kit::create(['code' => 'TJKT-KIT-SC-2', 'name' => 'Kit Scan Lain', 'location_id' => $location->id, 'is_active' => true]);

            $uFull = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-NET-0104', 'status' => AssetItem::STATUS_AVAILABLE, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $uShort = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-NET-0105', 'status' => AssetItem::STATUS_AVAILABLE, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $uSn = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-NET-0106', 'serial_number_pabrik' => 'SN-KITSCAN-06', 'status' => AssetItem::STATUS_AVAILABLE, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $uMac = AssetItem::create([
                'asset_id' => $asset->id,
                'nomor_seri_atau_qr' => 'TJKT-NET-0107',
                'status' => AssetItem::STATUS_AVAILABLE,
                'kondisi' => 'baik',
                'location_id' => $location->id,
                'mac_address' => 'AA:BB:CC:DD:EE:07',
                'extra_specs' => ['enabled' => true, 'active_fields' => [AssetItem::EXTRA_FIELD_MAC]],
            ]);
            $uOther = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-NET-0108', 'status' => AssetItem::STATUS_AVAILABLE, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $uInstalled = AssetItem::create(['asset_id' => $asset->id, 'nomor_seri_atau_qr' => 'TJKT-NET-0109', 'status' => AssetItem::STATUS_INSTALLED, 'kondisi' => 'baik', 'location_id' => $location->id]);
            $units = [$uFull, $uShort, $uSn, $uMac, $uOther, $uInstalled];

            $otherKit->items()->create([
                'item_type' => KitItem::TYPE_UNIT,
                'asset_item_id' => $uOther->id,
                'quantity' => 1,
            ]);

            $bulk = BulkStock::create([
                'asset_id' => $asset->id,
                'location_id' => $location->id,
                'container_qr' => 'TJKT-BLK-SC01',
                'label' => 'Wadah Patchcord Scan',
                'total_qty' => 10,
                'available_qty' => 10,
            ]);

            $this->actingAs($staff);

            $lw = Livewire::test(KitItemsRelationManager::class, [
                'ownerRecord' => $kit,
                'pageClass' => EditKit::class,
            ]);

            // QR penuh
            $lw->set('scanCode', 'TJKT-NET-0104')
                ->call('scanAddToKit')
                ->assertSet('scanCode', '')
                ->assertSet('scanFeedbackType', 'success')
                ->assertDispatched('lk-cart-beep')
                ->assertDispatched('lk-kit-scan-refocus');

            // Kode pendek tanpa TJKT-
            $lw->call('scanAddToKit', 'NET-0105')
                ->assertSet('scanCode', '')
                ->assertSet('scanFeedbackType', 'success');

            // S/N pabrik
            $lw->call('scanAddToKit', 'sn-kitscan-06')
                ->assertSet('scanCode', '')
                ->assertSet('scanFeedbackType', 'success');

            // MAC address aktif
            $lw->call('scanAddToKit', 'aa-bb-cc-dd-ee-07')
                ->assertSet('scanCode', '')
                ->assertSet('scanFeedbackType', 'success');

            $this->assertSame(4, $kit->items()->where('item_type', KitItem::TYPE_UNIT)->count());

            // Scan ulang unit yang sama -> info ramah, tetap 1 baris
            $lw->call('scanAddToKit', 'NET-0105')
                ->assertSet('scanFeedbackType', 'info');
            $this->assertSame(1, $kit->items()->where('asset_item_id', $uShort->id)->count());

            // Scan unit milik Kit lain -> ditolak & menyebut kode/nama Kit lain
            $lw->call('scanAddToKit', 'TJKT-NET-0108')
                ->assertSet('scanFeedbackType', 'warning');
            $this->assertStringContainsString('TJKT-KIT-SC-2', (string) $lw->get('scanFeedback'));
            $this->assertStringContainsString('Kit Scan Lain', (string) $lw->get('scanFeedback'));

            // Scan unit berstatus Terpasang -> ditolak ramah
            $lw->call('scanAddToKit', 'TJKT-NET-0109')
                ->assertSet('scanFeedbackType', 'warning');
            $this->assertFalse($kit->items()->where('asset_item_id', $uInstalled->id)->exists());

            // Scan Wadah Massal 2x berturut-turut -> qty jadi 2
            $lw->call('scanAddToKit', 'BLK-SC01')
                ->assertSet('scanFeedbackType', 'success');
            $this->assertSame(1, (int) $kit->items()->where('bulk_stock_id', $bulk->id)->value('quantity'));

            $lw->call('scanAddToKit', 'TJKT-BLK-SC01')
                ->assertSet('scanFeedbackType', 'success');
            $this->assertSame(2, (int) $kit->items()->where('bulk_stock_id', $bulk->id)->value('quantity'));
            $this->assertStringContainsString('2×', (string) $lw->get('scanFeedback'));

            // Scan kode tidak dikenal
            $lw->call('scanAddToKit', 'TIDAK-ADA-XYZ')
                ->assertSet('scanFeedbackType', 'danger')
                ->assertSet('scanCode', '');

            // Negatif: Peminjam (users) ditolak 403 saat memanggil scanAddToKit
            $this->actingAs($borrower);
            Livewire::test(KitItemsRelationManager::class, [
                'ownerRecord' => $kit,
                'pageClass' => EditKit::class,
            ])
                ->call('scanAddToKit', 'TJKT-NET-0104')
                ->assertForbidden();
        } finally {
            $kit?->items()->delete();
            $otherKit?->items()->delete();
            $kit?->delete();
            $otherKit?->delete();
            $bulk?->delete();
            foreach ($units as $u) {
                $u->delete();
            }
            $asset->delete();
            $staff->delete();
            $borrower->delete();
        }
    }

    public function test_scan_lookup_batch_buttons_and_links_respect_policy_and_delegation(): void
    {
        $prevDelegated = Setting::get(GovernanceService::KEY_DELEGATION_ENABLED);
        $prevUntil = Setting::get(GovernanceService::KEY_DELEGATION_UNTIL);

        $kkk = User::updateOrCreate(
            ['email' => 'ksd-kkk-4@latekaje.test'],
            ['name' => 'KKK KSD 4', 'password' => 'secret1234', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false],
        );
        $toolman = User::updateOrCreate(
            ['email' => 'ksd-toolman-4@latekaje.test'],
            ['name' => 'Toolman KSD 4', 'password' => 'secret1234', 'role' => 'staff', 'is_active' => true, 'must_change_password' => false],
        );
        $assistant = User::updateOrCreate(
            ['email' => 'ksd-prakerin-4@latekaje.test'],
            ['name' => 'Prakerin KSD 4', 'password' => 'secret1234', 'role' => 'assistant', 'is_active' => true, 'must_change_password' => false],
        );
        $borrower = User::updateOrCreate(
            ['email' => 'ksd-borrower-4@latekaje.test'],
            ['name' => 'Siswa KSD 4', 'password' => 'secret1234', 'role' => 'users', 'is_active' => true, 'must_change_password' => false],
        );

        $location = Location::where('key', 'gudang')->firstOrFail();
        $category = AssetCategory::firstOrFail();

        $funding = FundingSource::create([
            'name' => 'BOS ScanLookup Batch Test',
            'source_type' => FundingSource::TYPE_PURCHASE,
            'fiscal_year' => 2026,
            'is_active' => true,
        ]);

        $batch = Procurement::create([
            'batch_code' => AssetCodeGenerator::nextProcurementBatchCode(),
            'entry_type' => Procurement::TYPE_NEW,
            'funding_source_id' => $funding->id,
            'received_at' => today(),
            'created_by' => $kkk->id,
        ]);

        $asset = Asset::create([
            'category_id' => $category->id,
            'kode_aset' => 'TJKT-TST-KSDBTC',
            'nama_alat' => 'AP Uji Batch ScanLookup',
            'jenis' => 'Access Point',
            'spesifikasi' => 'WiFi 6',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'kegunaan' => 'umum',
        ]);

        $unit = AssetItem::create([
            'asset_id' => $asset->id,
            'procurement_id' => $batch->id,
            'purchase_price' => 1250000,
            'nomor_seri_atau_qr' => 'TJKT-BTC-0001',
            'status' => AssetItem::STATUS_AVAILABLE,
            'kondisi' => 'baik',
            'location_id' => $location->id,
        ]);

        try {
            // 1. KKK melihat Edit Batch, Lihat Batch URL, & tautan Batch di financials
            $this->actingAs($kkk);
            $kkkLw = Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-BTC-0001')
                ->assertSet('result.batch_code', $batch->batch_code)
                ->assertSee('Edit Batch')
                ->assertSee($batch->batch_code);
            $this->assertNotEmpty($kkkLw->get('result.batch_view_url'));
            $this->assertNotEmpty($kkkLw->get('result.batch_edit_url'));
            $this->assertNotEmpty($kkkLw->get('result.financials'));

            // 2. Toolman saat Delegasi OFF: Lihat Batch saja, tanpa Edit Batch & tanpa financials Rp
            Setting::set(GovernanceService::KEY_DELEGATION_ENABLED, '0');
            Setting::set(GovernanceService::KEY_DELEGATION_UNTIL, '');
            $this->actingAs($toolman);
            $tmOffLw = Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-BTC-0001')
                ->assertSet('result.batch_edit_url', null)
                ->assertSet('result.financials', null)
                ->assertSee('Lihat Batch')
                ->assertDontSee('Edit Batch')
                ->assertDontSee('1.250.000');
            $this->assertNotEmpty($tmOffLw->get('result.batch_view_url'));

            // 3. Toolman saat Delegasi ON: Edit Batch muncul, tetap tanpa financials Rp
            Setting::set(GovernanceService::KEY_DELEGATION_ENABLED, '1');
            Setting::set(GovernanceService::KEY_DELEGATION_UNTIL, now()->addHours(6)->toIso8601String());
            $this->actingAs($toolman);
            $tmOnLw = Livewire::test(ScanLookup::class)
                ->call('lookupCode', 'TJKT-BTC-0001')
                ->assertSet('result.financials', null)
                ->assertSee('Edit Batch')
                ->assertDontSee('1.250.000');
            $this->assertNotEmpty($tmOnLw->get('result.batch_view_url'));
            $this->assertNotEmpty($tmOnLw->get('result.batch_edit_url'));

            // 4. Admin Prakerin & Peminjam: tidak melihat batch_view_url, batch_edit_url, maupun tombol Batch
            foreach ([$assistant, $borrower] as $restrictedUser) {
                $this->actingAs($restrictedUser);
                Livewire::test(ScanLookup::class)
                    ->call('lookupCode', 'TJKT-BTC-0001')
                    ->assertSet('result.batch_view_url', null)
                    ->assertSet('result.batch_edit_url', null)
                    ->assertSet('result.financials', null)
                    ->assertDontSee('Edit Batch')
                    ->assertDontSee('Lihat Batch')
                    ->assertDontSee('1.250.000');
            }
        } finally {
            Setting::set(GovernanceService::KEY_DELEGATION_ENABLED, $prevDelegated ?? '0');
            Setting::set(GovernanceService::KEY_DELEGATION_UNTIL, $prevUntil ?? '');
            $unit->delete();
            $asset->delete();
            $batch->delete();
            $funding->delete();
            $kkk->delete();
            $toolman->delete();
            $assistant->delete();
            $borrower->delete();
        }
    }
}
