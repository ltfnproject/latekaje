<?php

namespace Tests\Feature;

use App\Filament\Pages\InventoryReports;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\DamageTicket;
use App\Models\FundingSource;
use App\Models\Group;
use App\Models\Kit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\Member;
use App\Models\Procurement;
use App\Models\ProcurementItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\InventoryReportExportService;
use App\Services\InventoryReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class Phase4ReportsAndKirTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role, string $suffix, bool $active = true): User
    {
        return User::create([
            'name' => 'Uji Fase4 '.$role.' '.$suffix,
            'email' => "p4-{$role}-{$suffix}@latekaje.test",
            'password' => 'secret1234',
            'role' => $role,
            'is_active' => $active,
            'must_change_password' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function seedReportFixture(User $kkk): array
    {
        $labTjkt = Location::firstOrCreate(['key' => 'lab_tjkt'], ['label' => 'Lab TJKT']);
        $serverRoom = Location::firstOrCreate(['key' => 'server_room'], ['label' => 'Server Room']);
        $netCat = AssetCategory::where('code', 'NET')->firstOrFail();
        $kblCat = AssetCategory::where('code', 'KBL')->firstOrFail();

        $fsBanpem = FundingSource::create([
            'name' => 'BANPEM Fase4 2026',
            'source_type' => FundingSource::TYPE_BANPEM,
            'fiscal_year' => 2026,
            'is_active' => true,
        ]);

        $procNew = Procurement::create([
            'batch_code' => 'P4-NEW-2026-001',
            'entry_type' => Procurement::TYPE_NEW,
            'funding_source_id' => $fsBanpem->id,
            'received_at' => now()->format('Y-m-d'),
            'vendor' => '=SUM(1+1) Vendor Uji',
            'created_by' => $kkk->id,
            'generated_at' => now(),
        ]);

        $procLegacy = Procurement::create([
            'batch_code' => 'P4-LEG-2025-001',
            'entry_type' => Procurement::TYPE_LEGACY,
            'funding_source_id' => null,
            'received_at' => '2025-07-10',
            'vendor' => 'Saldo Awal Lab',
            'created_by' => $kkk->id,
            'generated_at' => now(),
        ]);

        $routerAsset = Asset::create([
            'category_id' => $netCat->id,
            'nama_alat' => '=HYPERLINK("http://evil") MikroTik Fase4',
            'spesifikasi' => 'RB4011iGS+',
            'tracking_mode' => Asset::MODE_SERIALIZED,
        ]);

        $cableAsset = Asset::create([
            'category_id' => $kblCat->id,
            'nama_alat' => 'Patchcord Cat6 Fase4',
            'spesifikasi' => 'UTP 2 Meter',
            'tracking_mode' => Asset::MODE_BULK_RETURNABLE,
        ]);

        ProcurementItem::create([
            'procurement_id' => $procNew->id,
            'asset_id' => $routerAsset->id,
            'location_id' => $labTjkt->id,
            'quantity' => 2,
            'unit_price' => 3_456_789,
            'initial_condition' => 'baik',
            'initial_status' => AssetItem::STATUS_AVAILABLE,
        ]);

        $uActive = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P4-NET-0001',
            'serial_number_pabrik' => 'SN-P4-001',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_AVAILABLE,
            'location_id' => $labTjkt->id,
            'storage_spot' => 'Rak A1',
            'procurement_id' => $procNew->id,
            'purchase_price' => 3_456_789,
        ]);

        $uInstalled = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P4-NET-0002',
            'kondisi' => 'baik',
            'status' => AssetItem::STATUS_INSTALLED,
            'location_id' => $serverRoom->id,
            'storage_spot' => 'Rack Server 1',
            'procurement_id' => $procNew->id,
            'purchase_price' => 3_456_789,
            'installed_at' => now(),
            'installed_note' => 'Core Router Rack',
        ]);

        $uRetired = AssetItem::create([
            'asset_id' => $routerAsset->id,
            'nomor_seri_atau_qr' => 'P4-NET-0003',
            'kondisi' => 'rusak_total',
            'status' => AssetItem::STATUS_RETIRED,
            'location_id' => $labTjkt->id,
            'procurement_id' => $procLegacy->id,
            'purchase_price' => 1_111_000,
        ]);

        $bulk = BulkStock::create([
            'asset_id' => $cableAsset->id,
            'location_id' => $labTjkt->id,
            'storage_spot' => 'Container K1',
            'container_qr' => 'P4-BLK-0001',
            'label' => 'Box Patchcord Fase4',
            'total_qty' => 20,
            'available_qty' => 18,
            'borrowed_qty' => 2,
            'damaged_qty' => 0,
        ]);

        $kit = Kit::create([
            'code' => 'P4-KIT-0001',
            'name' => 'Kit Praktik Routing Fase4',
            'location_id' => $labTjkt->id,
            'storage_spot' => 'Almari 2',
            'is_active' => true,
            'requires_approval' => true,
            'created_by' => $kkk->id,
        ]);

        $consumable = Consumable::create([
            'name' => 'Konektor RJ45 Fase4',
            'category_label' => 'Konektor & Material FO/LAN',
            'unit' => 'pcs',
            'stock' => 5,
            'min_stock' => 20,
            'location_id' => $labTjkt->id,
            'is_active' => true,
        ]);

        Group::firstOrCreate(['key' => 'xi_tjkt_a'], ['label' => 'XI TJKT A']);
        $member = Member::create([
            'code' => 'P4SISWA01',
            'name' => 'Siswa Laporan Fase4',
            'group' => 'XI TJKT A',
            'member_type' => Member::TYPE_STUDENT,
            'aktif' => true,
        ]);

        $loanDaily = Loan::create([
            'loan_code' => 'P4-PNJ-001',
            'member_id' => $member->id,
            'borrower_name' => $member->name,
            'code' => $member->code,
            'group' => 'XI TJKT A',
            'loan_type' => Loan::TYPE_DAILY,
            'checkout_mode' => 'petugas',
            'status' => Loan::STATUS_RETURNED,
            'tanggal_pinjam' => now()->subHours(5),
            'tanggal_kembali' => now()->subHours(2),
            'created_by' => $kkk->id,
        ]);
        LoanItem::create([
            'loan_id' => $loanDaily->id,
            'item_type' => LoanItem::TYPE_UNIT,
            'asset_item_id' => $uActive->id,
            'item_code_snapshot' => $uActive->nomor_seri_atau_qr,
            'item_name_snapshot' => $routerAsset->nama_alat,
            'qty_borrowed' => 1,
            'qty_returned' => 1,
            'status' => LoanItem::STATUS_RETURNED,
        ]);

        $loanLong = Loan::create([
            'loan_code' => 'P4-PNJ-002',
            'member_id' => $member->id,
            'borrower_name' => $member->name,
            'code' => $member->code,
            'group' => 'XI TJKT A',
            'loan_type' => Loan::TYPE_LONG_TERM,
            'checkout_mode' => 'mandiri',
            'status' => Loan::STATUS_ACTIVE,
            'tanggal_pinjam' => now()->subDays(2),
            'due_at' => now()->addDays(5),
            'usage_location' => 'Lab TJKT',
            'created_by' => $kkk->id,
        ]);
        LoanItem::create([
            'loan_id' => $loanLong->id,
            'item_type' => LoanItem::TYPE_BULK,
            'bulk_stock_id' => $bulk->id,
            'item_code_snapshot' => $bulk->container_qr,
            'item_name_snapshot' => $bulk->label,
            'qty_borrowed' => 2,
            'qty_returned' => 0,
            'status' => LoanItem::STATUS_BORROWED,
        ]);

        $ticket = DamageTicket::create([
            'ticket_code' => 'P4-SRVS-001',
            'asset_item_id' => $uActive->id,
            'severity' => DamageTicket::SEVERITY_MEDIUM,
            'status' => DamageTicket::STATUS_RESOLVED,
            'title' => '+2+2 Port Ether1 Mati',
            'repair_cost' => 789_000,
            'reported_by' => $kkk->id,
            'reported_at' => now()->subDay(),
            'resolved_at' => now(),
        ]);

        return compact(
            'labTjkt',
            'serverRoom',
            'fsBanpem',
            'procNew',
            'procLegacy',
            'routerAsset',
            'uActive',
            'uInstalled',
            'uRetired',
            'bulk',
            'kit',
            'consumable',
            'loanDaily',
            'loanLong',
            'ticket',
        );
    }

    public function test_role_access_matrix_and_strict_financial_privacy_across_all_5_roles(): void
    {
        $superadmin = $this->makeUser('superadmin', 'm1');
        $kkk = $this->makeUser('admin', 'm2');
        $toolman = $this->makeUser('staff', 'm3');
        $prakerin = $this->makeUser('assistant', 'm4');
        $borrower = $this->makeUser('users', 'm5');
        $inactiveKkk = $this->makeUser('admin', 'm6', active: false);

        $fx = $this->seedReportFixture($kkk);
        $locId = $fx['labTjkt']->id;

        // 1. Prakerin, Peminjam, & Inactive KKK strictly blocked (403 / redirect for inactive)
        foreach ([$prakerin, $borrower] as $blockedUser) {
            $this->flushSession();
            $this->actingAs($blockedUser)->get('/admin/inventory-reports')->assertStatus(403);
            $this->actingAs($blockedUser)->get("/reports/kir/print?location_id={$locId}")->assertStatus(403);
            $this->actingAs($blockedUser)->get('/reports/global/print')->assertStatus(403);
            $this->actingAs($blockedUser)->get('/reports/operations/print')->assertStatus(403);
            $this->actingAs($blockedUser)->get("/reports/export-excel?scope=kir&location_id={$locId}")->assertStatus(403);
            $this->actingAs($blockedUser)->get('/reports/export-excel?scope=global')->assertStatus(403);
        }

        // Inactive user gets logged out / redirected by EnsureUserIsActive
        $this->flushSession();
        $this->actingAs($inactiveKkk)->get('/reports/global/print')->assertRedirect();

        // 2. Super Admin & KKK get full access to all pages, prints, and exports
        foreach ([$superadmin, $kkk] as $fullUser) {
            $this->flushSession();
            $this->actingAs($fullUser)
                ->get('/admin/inventory-reports')
                ->assertStatus(200)
                ->assertSee('Ringkasan Global')
                ->assertSee('Sumber Anggaran')
                ->assertSee('3.456.789');

            $this->actingAs($fullUser)
                ->get('/reports/global/print?paper=f4&orientation=portrait')
                ->assertStatus(200)
                ->assertSee('LAPORAN GLOBAL INVENTARIS')
                ->assertSee('215mm 330mm')
                ->assertSee('Waka Sarana')
                ->assertSee('Kepala SMK Walisongo Pecangaan')
                ->assertSee('Ketua Kompetensi Keahlian TJKT');

            $this->actingAs($fullUser)
                ->get("/reports/kir/print?location_id={$locId}&show_prices=1&show_appendix=1")
                ->assertStatus(200)
                ->assertSee('KARTU INVENTARIS RUANGAN (KIR)')
                ->assertSee('3.456.789')
                ->assertSee('P4-NET-0001');
        }

        // 3. Toolman: allowed ONLY KIR & Operations, strictly ZERO Rp / prices / funding / global report
        $this->flushSession();
        $this->actingAs($toolman)
            ->get('/admin/inventory-reports?tab=funding')
            ->assertStatus(200)
            ->assertSee('KIR Ruangan')
            ->assertSee('Rekap Peminjaman')
            ->assertDontSee('Sumber Anggaran &amp; Tahun', false)
            ->assertDontSee('3.456.789')
            ->assertDontSee('789.000');

        // Toolman cannot force show_prices=1 on KIR print
        $this->actingAs($toolman)
            ->get("/reports/kir/print?location_id={$locId}&show_prices=1")
            ->assertStatus(200)
            ->assertSee('KARTU INVENTARIS RUANGAN (KIR)')
            ->assertSee('MikroTik Fase4')
            ->assertDontSee('Estimasi Nilai (Rp)')
            ->assertDontSee('3.456.789');

        // Toolman can open Operations print without repair cost Rp
        $this->actingAs($toolman)
            ->get('/reports/operations/print')
            ->assertStatus(200)
            ->assertSee('REKAP OPERASIONAL PEMINJAMAN')
            ->assertSee('P4-SRVS-001')
            ->assertDontSee('Biaya Servis (Rp)')
            ->assertDontSee('789.000');

        // Toolman strictly 403 on Global Print & Global Excel Export
        $this->actingAs($toolman)->get('/reports/global/print')->assertStatus(403);
        $this->actingAs($toolman)->get('/reports/export-excel?scope=global')->assertStatus(403);

        // Toolman Livewire tamper attempt to switch to funding or edit signatories
        $this->actingAs($toolman);
        Livewire::test(InventoryReports::class)
            ->call('setTab', InventoryReportService::TAB_FUNDING)
            ->assertSet('activeTab', InventoryReportService::TAB_KIR)
            ->assertDontSee('3.456.789');

        Livewire::test(InventoryReports::class)
            ->call('saveSignatories')
            ->assertForbidden();
    }

    public function test_signatory_settings_persist_in_settings_table_and_render_in_3_party_print(): void
    {
        $kkk = $this->makeUser('admin', 'sig');
        $fx = $this->seedReportFixture($kkk);

        $this->actingAs($kkk);

        Livewire::test(InventoryReports::class)
            ->call('toggleSignatoryEditor')
            ->set('signatoryForm.report_principal_name', 'Drs. H. Ahmad Kepala, M.Pd')
            ->set('signatoryForm.report_principal_nip', 'NIY. 19750101')
            ->set('signatoryForm.report_sarpras_name', 'Budi Sarpras, S.T')
            ->set('signatoryForm.report_sarpras_nip', 'NIY. 19820202')
            ->set('signatoryForm.report_kkk_name', 'Lutfi Nurohman, S.Kom')
            ->set('signatoryForm.report_kkk_nip', 'NIY. 19900711')
            ->call('saveSignatories')
            ->assertHasNoErrors();

        $this->assertSame('Lutfi Nurohman, S.Kom', Setting::get('report_kkk_name'));
        $this->assertTrue(
            ActivityLog::query()->where('action', 'report.signatories_updated')->exists()
        );

        $this->actingAs($kkk)
            ->get('/reports/kir/print?location_id='.$fx['labTjkt']->id.'&paper=f4&orientation=landscape')
            ->assertStatus(200)
            ->assertSee('330mm 215mm')
            ->assertSee('Drs. H. Ahmad Kepala, M.Pd')
            ->assertSee('Budi Sarpras, S.T')
            ->assertSee('Lutfi Nurohman, S.Kom');
    }

    public function test_excel_exports_validate_6_sheets_formula_injection_and_toolman_privacy(): void
    {
        $kkk = $this->makeUser('admin', 'xls1');
        $toolman = $this->makeUser('staff', 'xls2');
        $fx = $this->seedReportFixture($kkk);

        // 1. Formula injection sanitizer unit check
        $this->assertSame("'=SUM(1+1)", InventoryReportExportService::sanitizeText('=SUM(1+1)'));
        $this->assertSame("'+2+2", InventoryReportExportService::sanitizeText('+2+2'));
        $this->assertSame("'-10", InventoryReportExportService::sanitizeText('-10'));
        $this->assertSame("'@cmd", InventoryReportExportService::sanitizeText('@cmd'));
        $this->assertSame('Normal Text', InventoryReportExportService::sanitizeText('Normal Text'));

        // 2. KKK Global 6-sheet Excel download
        $resGlobal = $this->actingAs($kkk)->get('/reports/export-excel?scope=global');
        $resGlobal->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $resGlobal->headers->get('Content-Type')
        );

        $tmpGlobal = tempnam(sys_get_temp_dir(), 'p4_global_').'.xlsx';
        file_put_contents($tmpGlobal, $resGlobal->getContent());
        try {
            $wb = IOFactory::load($tmpGlobal);
            $this->assertSame([
                'Ringkasan Global',
                'Sumber Anggaran',
                'KIR Semua Ruangan',
                'Rekap Peminjaman',
                'Kerusakan & Servis',
                'Bahan Habis Pakai',
            ], $wb->getSheetNames());

            // Verify formula injection escaped in sheet cells
            $fundingDump = json_encode($wb->getSheetByName('Sumber Anggaran')->toArray());
            $this->assertStringContainsString("'=SUM(1+1) Vendor Uji", (string) $fundingDump);

            $ticketDump = json_encode($wb->getSheetByName('Kerusakan & Servis')->toArray());
            $this->assertStringContainsString("'+2+2 Port Ether1 Mati", (string) $ticketDump);
            $this->assertStringContainsString('789,000', (string) $ticketDump);
        } finally {
            @unlink($tmpGlobal);
        }

        // 3. Toolman KIR Excel (even with ?show_prices=1) contains ZERO financial columns or secret prices
        $this->flushSession();
        $resToolmanKir = $this->actingAs($toolman)
            ->get('/reports/export-excel?scope=kir&location_id='.$fx['labTjkt']->id.'&show_prices=1');
        $resToolmanKir->assertStatus(200);

        $tmpKir = tempnam(sys_get_temp_dir(), 'p4_kir_').'.xlsx';
        file_put_contents($tmpKir, $resToolmanKir->getContent());
        try {
            $wbKir = IOFactory::load($tmpKir);
            $this->assertSame(['KIR Ruangan', 'Rincian Unit QR', 'Wadah Massal & Kit'], $wbKir->getSheetNames());

            $kirText = json_encode($wbKir->getSheetByName('KIR Ruangan')->toArray());
            $detailText = json_encode($wbKir->getSheetByName('Rincian Unit QR')->toArray());

            $this->assertStringNotContainsString('Estimasi Nilai', (string) $kirText);
            $this->assertStringNotContainsString('3456789', (string) $kirText);
            $this->assertStringNotContainsString('3,456,789', (string) $kirText);
            $this->assertStringNotContainsString('Harga Perolehan', (string) $detailText);
            $this->assertStringNotContainsString('3456789', (string) $detailText);
            $this->assertStringNotContainsString('3,456,789', (string) $detailText);
            $this->assertStringContainsString('P4-NET-0001', (string) $detailText);
            // Retired unit excluded by default
            $this->assertStringNotContainsString('P4-NET-0003', (string) $detailText);
        } finally {
            @unlink($tmpKir);
        }

        // 4. Toolman Operations Excel contains ZERO repair_cost
        $resToolmanOps = $this->actingAs($toolman)->get('/reports/export-excel?scope=operations');
        $resToolmanOps->assertStatus(200);

        $tmpOps = tempnam(sys_get_temp_dir(), 'p4_ops_').'.xlsx';
        file_put_contents($tmpOps, $resToolmanOps->getContent());
        try {
            $wbOps = IOFactory::load($tmpOps);
            $this->assertSame(['Rekap Peminjaman', 'Kerusakan & Servis', 'Bahan Habis Pakai'], $wbOps->getSheetNames());

            $dmgText = json_encode($wbOps->getSheetByName('Kerusakan & Servis')->toArray());
            $this->assertStringNotContainsString('Biaya Servis', (string) $dmgText);
            $this->assertStringNotContainsString('789000', (string) $dmgText);
            $this->assertStringNotContainsString('789,000', (string) $dmgText);
            $this->assertStringContainsString('P4-SRVS-001', (string) $dmgText);
        } finally {
            @unlink($tmpOps);
        }
    }

    public function test_report_service_aggregations_match_expected_counts_and_filters(): void
    {
        $kkk = $this->makeUser('admin', 'agg');
        $fx = $this->seedReportFixture($kkk);

        /** @var InventoryReportService $service */
        $service = app(InventoryReportService::class);

        // Funding filter: only new_procurement + year 2026 + banpem
        $funding = $service->getFundingRecap(
            entryType: Procurement::TYPE_NEW,
            fiscalYear: 2026,
            sourceType: FundingSource::TYPE_BANPEM,
        );
        $this->assertGreaterThanOrEqual(1, $funding['kpi']['batch_count']);
        $this->assertSame(0, $funding['kpi']['legacy_batch_count']);
        $batchCodes = array_column($funding['batches'], 'batch_code');
        $this->assertContains('P4-NEW-2026-001', $batchCodes);
        $this->assertNotContains('P4-LEG-2025-001', $batchCodes);

        // KIR Lab TJKT default excludes retired, include_retired=true includes it
        $kirActive = $service->getKirForLocation($fx['labTjkt']->id, includeFinancials: true, includeRetired: false);
        $qrActive = array_column($kirActive['unit_details'], 'qr');
        $this->assertContains('P4-NET-0001', $qrActive);
        $this->assertNotContains('P4-NET-0003', $qrActive);

        $kirAll = $service->getKirForLocation($fx['labTjkt']->id, includeFinancials: true, includeRetired: true);
        $qrAll = array_column($kirAll['unit_details'], 'qr');
        $this->assertContains('P4-NET-0003', $qrAll);

        // Operations recap with and without financials
        $opsNoMoney = $service->getOperationalRecap(now()->subWeek()->format('Y-m-d'), now()->format('Y-m-d'), includeFinancials: false);
        $this->assertArrayNotHasKey('total_repair_cost', $opsNoMoney['damage_kpi']);
        $this->assertGreaterThanOrEqual(1, $opsNoMoney['loan_kpi']['daily_loans']);
        $this->assertGreaterThanOrEqual(1, $opsNoMoney['loan_kpi']['long_term_loans']);

        $opsWithMoney = $service->getOperationalRecap(now()->subWeek()->format('Y-m-d'), now()->format('Y-m-d'), includeFinancials: true);
        $this->assertArrayHasKey('total_repair_cost', $opsWithMoney['damage_kpi']);
        $this->assertGreaterThanOrEqual(789_000, $opsWithMoney['damage_kpi']['total_repair_cost']);
    }
}
