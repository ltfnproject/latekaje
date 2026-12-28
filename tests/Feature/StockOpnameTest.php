<?php

namespace Tests\Feature;

use App\Filament\Pages\StockOpnamePage;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Location;
use App\Models\StockOpname;
use App\Models\StockOpnameBulkCheck;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Services\StockOpnameService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class StockOpnameTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role): User
    {
        $suffix = strtolower(Str::random(6));

        return User::create([
            'name' => 'SO '.strtoupper($role).' '.$suffix,
            'email' => "so.{$role}.{$suffix}@smkw9jepara.sch.id",
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    private function makeLocation(string $key, string $label): Location
    {
        return Location::firstOrCreate(['key' => $key], ['label' => $label]);
    }

    private function makeUnit(Location $loc, string $status = AssetItem::STATUS_AVAILABLE, string $kondisi = 'baik'): AssetItem
    {
        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-NET-SO'.$suffix,
            'nama_alat' => 'Router Uji SO '.$suffix,
            'jenis' => 'Jaringan',
            'tracking_mode' => Asset::MODE_SERIALIZED,
            'stok' => 1,
        ]);

        return AssetItem::create([
            'asset_id' => $asset->id,
            'location_id' => $loc->id,
            'nomor_seri_atau_qr' => 'TJKT-NET-'.random_int(10000, 99999).$suffix,
            'serial_number_pabrik' => 'SN-'.$suffix,
            'storage_spot' => 'Rak A-1',
            'kondisi' => $kondisi,
            'status' => $status,
        ]);
    }

    private function makeBulk(Location $loc, int $totalQty = 20): BulkStock
    {
        $suffix = strtoupper(Str::random(6));
        $asset = Asset::create([
            'kode_aset' => 'TJKT-KBL-SO'.$suffix,
            'nama_alat' => 'Kabel Patch UTP '.$suffix,
            'jenis' => 'Kabel',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
            'stok' => $totalQty,
        ]);

        return BulkStock::create([
            'asset_id' => $asset->id,
            'location_id' => $loc->id,
            'storage_spot' => 'Box B-2',
            'container_qr' => 'TJKT-BOX-'.random_int(1000, 9999).$suffix,
            'label' => 'Box Kabel '.$suffix,
            'total_qty' => $totalQty,
            'available_qty' => $totalQty - 2,
            'borrowed_qty' => 2,
            'damaged_qty' => 0,
        ]);
    }

    public function test_rbac_for_stock_opname_page_actions_and_report_routes(): void
    {
        $loc = $this->makeLocation('lab_so_rbac_'.strtolower(Str::random(4)), 'Lab Uji RBAC');
        $this->makeUnit($loc);

        $superadmin = $this->makeUser('superadmin');
        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff');
        $assistant = $this->makeUser('assistant');
        $borrower = $this->makeUser('users');

        $opname = StockOpnameService::createSession([
            'title' => 'Opname RBAC Test',
            'location_id' => $loc->id,
            'include_bulk' => true,
        ], $staff);

        // 1. superadmin, admin, staff, assistant BOLEH akses halaman /admin/stock-opname
        foreach ([$superadmin, $admin, $staff, $assistant] as $allowed) {
            $this->flushSession();
            $this->actingAs($allowed)
                ->get('/admin/stock-opname')
                ->assertOk()
                ->assertSee('Sesi Stock Opname Inventaris TJKT');
        }

        // 2. users (Peminjam) DITOLAK 403 di halaman & route report
        $this->flushSession();
        $this->actingAs($borrower)
            ->get('/admin/stock-opname')
            ->assertForbidden();
        $this->actingAs($borrower)
            ->get(route('reports.stock-opname.print', $opname))
            ->assertForbidden();
        $this->actingAs($borrower)
            ->get(route('reports.stock-opname.export-excel', $opname))
            ->assertForbidden();

        // 3. assistant DITOLAK 403 untuk buat sesi, cetak BA, export Excel, finalisasi & hapus
        $this->flushSession();
        $this->actingAs($assistant)
            ->get(route('reports.stock-opname.print', $opname))
            ->assertForbidden();
        $this->actingAs($assistant)
            ->get(route('reports.stock-opname.export-excel', $opname))
            ->assertForbidden();

        $this->actingAs($assistant);
        Livewire::test(StockOpnamePage::class)
            ->call('openCreateModal')
            ->assertForbidden();
        Livewire::test(StockOpnamePage::class)
            ->call('openCompleteModal')
            ->assertForbidden();
        Livewire::test(StockOpnamePage::class)
            ->call('deleteSession', $opname->id)
            ->assertForbidden();

        // 4. staff BOLEH cetak & export, namun DITOLAK 403 pada finalisasi & hapus
        $this->flushSession();
        $this->actingAs($staff)
            ->get(route('reports.stock-opname.print', $opname))
            ->assertOk();
        $this->actingAs($staff)
            ->get(route('reports.stock-opname.export-excel', $opname))
            ->assertOk();

        $this->actingAs($staff);
        Livewire::test(StockOpnamePage::class)
            ->set('activeOpnameId', $opname->id)
            ->call('openCompleteModal')
            ->assertForbidden();
        Livewire::test(StockOpnamePage::class)
            ->call('deleteSession', $opname->id)
            ->assertForbidden();

        // 5. admin (KKK) & superadmin BOLEH finalisasi & hapus
        $this->actingAs($admin);
        Livewire::test(StockOpnamePage::class)
            ->set('activeOpnameId', $opname->id)
            ->call('completeSession')
            ->assertHasNoErrors();

        $this->assertSame(StockOpname::STATUS_COMPLETED, $opname->fresh()->status);

        $this->actingAs($superadmin);
        Livewire::test(StockOpnamePage::class)
            ->call('deleteSession', $opname->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('stock_opnames', ['id' => $opname->id]);
    }

    public function test_full_stock_opname_workflow_snapshot_scan_bulk_and_atomic_completion(): void
    {
        $suffix = strtolower(Str::random(4));
        $roomA = $this->makeLocation('lab_so_a_'.$suffix, 'Lab SO A '.$suffix);
        $roomB = $this->makeLocation('lab_so_b_'.$suffix, 'Lab SO B '.$suffix);

        $unitA1 = $this->makeUnit($roomA, AssetItem::STATUS_AVAILABLE, 'baik');
        $unitA2 = $this->makeUnit($roomA, AssetItem::STATUS_INSTALLED, 'baik');
        $unitA3Missing = $this->makeUnit($roomA, AssetItem::STATUS_AVAILABLE, 'baik');
        $unitARetired = $this->makeUnit($roomA, AssetItem::STATUS_RETIRED, 'rusak_total');
        $unitBMisplaced = $this->makeUnit($roomB, AssetItem::STATUS_AVAILABLE, 'baik');

        $bulkA = $this->makeBulk($roomA, 25);
        $this->makeBulk($roomB, 10);

        $staff = $this->makeUser('staff');
        $assistant = $this->makeUser('assistant');
        $kkk = $this->makeUser('admin');

        // 1. Buat sesi untuk roomA -> snapshot mengecualikan unit afkir & hanya ambil bulk roomA
        $opname = StockOpnameService::createSession([
            'title' => 'Opname Semester 1 '.$suffix,
            'location_id' => $roomA->id,
            'include_bulk' => true,
            'notes' => 'Pengecekan rutin semester',
        ], $staff);

        $this->assertMatchesRegularExpression('/^SO-\d{4}-\d{4}$/', $opname->code);
        $this->assertSame(3, $opname->total_expected);
        $this->assertSame(0, $opname->total_matched);
        $this->assertSame(3, $opname->total_missing);
        $this->assertSame(1, $opname->bulkChecks()->count());
        $this->assertDatabaseMissing('stock_opname_items', [
            'stock_opname_id' => $opname->id,
            'asset_item_id' => $unitARetired->id,
        ]);

        // 2. Scan unit sesuai (matched) oleh assistant -> idempoten saat discan ulang
        $res1 = StockOpnameService::recordUnitScan($opname, strtolower($unitA1->nomor_seri_atau_qr), $assistant);
        $this->assertTrue($res1['ok']);
        $this->assertSame(StockOpnameItem::RESULT_MATCHED, $res1['status']);
        $this->assertFalse($res1['already_scanned']);

        $res1Repeat = StockOpnameService::recordUnitScan($opname, $unitA1->nomor_seri_atau_qr, $assistant);
        $this->assertTrue($res1Repeat['ok']);
        $this->assertTrue($res1Repeat['already_scanned']);
        $this->assertSame(1, StockOpnameItem::where('stock_opname_id', $opname->id)->where('asset_item_id', $unitA1->id)->count());

        // Scan unitA2 via S/N pabrik -> matched
        $res2 = StockOpnameService::recordUnitScan($opname, (string) $unitA2->serial_number_pabrik, $staff);
        $this->assertTrue($res2['ok']);
        $this->assertSame(StockOpnameItem::RESULT_MATCHED, $res2['status']);

        // 3. Scan unit dari roomB -> misplaced (total_expected tetap 3!)
        $resMisplaced = StockOpnameService::recordUnitScan($opname, $unitBMisplaced->nomor_seri_atau_qr, $staff);
        $this->assertTrue($resMisplaced['ok']);
        $this->assertSame(StockOpnameItem::RESULT_MISPLACED, $resMisplaced['status']);

        // 4. Scan unit afkir -> ditolak
        $resRetired = StockOpnameService::recordUnitScan($opname, $unitARetired->nomor_seri_atau_qr, $staff);
        $this->assertFalse($resRetired['ok']);
        $this->assertSame('retired', $resRetired['status']);

        // 5. Scan QR wadah massal -> info bulk_container
        $resBulkQr = StockOpnameService::recordUnitScan($opname, $bulkA->container_qr, $staff);
        $this->assertTrue($resBulkQr['ok']);
        $this->assertSame('bulk_container', $resBulkQr['status']);

        // 6. Update kondisi temuan unitA2 menjadi rusak -> total_damaged = 1
        $rowA2 = StockOpnameItem::where('stock_opname_id', $opname->id)
            ->where('asset_item_id', $unitA2->id)
            ->firstOrFail();
        StockOpnameService::updateItemAudit($rowA2, 'rusak', 'Port LAN 2 patah', $staff);

        // 7. Cek fisik BulkStock -> hitung diff_qty (22 - 25 = -3)
        $bulkCheck = StockOpnameBulkCheck::where('stock_opname_id', $opname->id)
            ->where('bulk_stock_id', $bulkA->id)
            ->firstOrFail();
        $bulkCheck = StockOpnameService::recordBulkCheck($bulkCheck, 22, '3 kabel belum ditemukan', $staff);
        $this->assertSame(22, $bulkCheck->physical_qty);
        $this->assertSame(-3, $bulkCheck->diff_qty);

        // Verifikasi counter live sebelum finalisasi
        $opname->refresh();
        $this->assertSame(3, $opname->total_expected);
        $this->assertSame(2, $opname->total_matched);
        $this->assertSame(1, $opname->total_misplaced);
        $this->assertSame(1, $opname->total_damaged);
        $this->assertSame(1, $opname->total_missing);

        // 8. Finalisasi oleh KKK dengan sync lokasi + kondisi = true
        $completed = StockOpnameService::completeSession(
            $opname,
            $kkk,
            applyLocationFixes: true,
            applyConditionFixes: true,
        );

        $this->assertSame(StockOpname::STATUS_COMPLETED, $completed->status);
        $this->assertSame($kkk->id, $completed->completed_by);
        $this->assertNotNull($completed->completed_at);

        // Unit salah ruangan pindah ke roomA; unit rusak berubah kondisi jadi rusak; unit missing tidak tersentuh
        $this->assertSame($roomA->id, $unitBMisplaced->fresh()->location_id);
        $this->assertSame('rusak', $unitA2->fresh()->kondisi);
        $this->assertSame('baik', $unitA3Missing->fresh()->kondisi);

        // Scan baru setelah selesai ditolak
        $resAfterClose = StockOpnameService::recordUnitScan($completed, $unitA3Missing->nomor_seri_atau_qr, $staff);
        $this->assertFalse($resAfterClose['ok']);
        $this->assertSame('closed', $resAfterClose['status']);

        // Tercatat di activity_logs
        $this->assertTrue(ActivityLog::where('action', 'stock_opname.created')->exists());
        $this->assertTrue(ActivityLog::where('action', 'stock_opname.completed')->exists());
    }

    public function test_print_berita_acara_and_excel_export_sanitize_formula_injection(): void
    {
        $loc = $this->makeLocation('lab_so_rpt_'.strtolower(Str::random(4)), 'Lab SO Report');
        $unit = $this->makeUnit($loc);
        $bulk = $this->makeBulk($loc, 12);

        $admin = $this->makeUser('admin');

        $opname = StockOpnameService::createSession([
            'title' => '=SUM(A1:A5) Opname Formula Test',
            'location_id' => $loc->id,
            'include_bulk' => true,
            'notes' => '+1+1 catatan bahaya',
        ], $admin);

        StockOpnameService::recordUnitScan($opname, $unit->nomor_seri_atau_qr, $admin, 'rusak', '@cmd|calc');

        $bulkCheck = StockOpnameBulkCheck::where('stock_opname_id', $opname->id)
            ->where('bulk_stock_id', $bulk->id)
            ->firstOrFail();
        StockOpnameService::recordBulkCheck($bulkCheck, 10, '-2 hilang', $admin);

        // 1. Cetak Berita Acara HTML (A4/F4 + TTD 3 pihak + header aman)
        $printResp = $this->actingAs($admin)
            ->get(route('reports.stock-opname.print', [
                'stockOpname' => $opname->id,
                'paper' => 'f4',
                'orientation' => 'landscape',
            ]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('BERITA ACARA STOCK OPNAME INVENTARIS TJKT')
            ->assertSee($opname->code)
            ->assertSee('Mengetahui,')
            ->assertSee('Menyetujui,')
            ->assertSee($unit->nomor_seri_atau_qr)
            ->assertSee($bulk->container_qr);

        $printCache = (string) $printResp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $printCache);
        $this->assertStringContainsString('no-store', $printCache);

        // 2. Export Excel (.xlsx) 3 sheet + sanitasi formula injection
        $excelResp = $this->actingAs($admin)
            ->get(route('reports.stock-opname.export-excel', $opname))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $excelResp->headers->get('Content-Type')
        );
        $excelCache = (string) $excelResp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $excelCache);
        $this->assertStringContainsString('no-store', $excelCache);

        $tmpXlsx = tempnam(sys_get_temp_dir(), 'lk_test_so_xlsx_');
        $this->assertNotFalse($tmpXlsx);
        file_put_contents($tmpXlsx, (string) $excelResp->getContent());

        try {
            $spreadsheet = IOFactory::load($tmpXlsx);
            $this->assertSame(
                ['Ringkasan', 'Hasil Unit Serialized', 'Cek Wadah Massal'],
                $spreadsheet->getSheetNames()
            );

            // Sheet 1: title & notes diawali apostrof pengaman (anti-formula injection)
            $sheet1 = $spreadsheet->getSheetByName('Ringkasan');
            $this->assertNotNull($sheet1);
            $this->assertSame("'=SUM(A1:A5) Opname Formula Test", (string) $sheet1->getCell('B6')->getValue());
            $this->assertSame("'+1+1 catatan bahaya", (string) $sheet1->getCell('B13')->getValue());

            // Sheet 2: catatan unit diawali '@' tersanitasi
            $sheet2 = $spreadsheet->getSheetByName('Hasil Unit Serialized');
            $this->assertNotNull($sheet2);
            $this->assertSame("'@cmd|calc", (string) $sheet2->getCell('N5')->getValue());

            // Sheet 3: catatan bulk diawali '-' tersanitasi
            $sheet3 = $spreadsheet->getSheetByName('Cek Wadah Massal');
            $this->assertNotNull($sheet3);
            $this->assertSame("'-2 hilang", (string) $sheet3->getCell('L5')->getValue());
        } finally {
            if (is_file($tmpXlsx)) {
                @unlink($tmpXlsx);
            }
        }
    }
}
