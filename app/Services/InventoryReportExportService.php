<?php

namespace App\Services;

use App\Models\Location;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class InventoryReportExportService
{
    public const CURRENCY_FORMAT = '"Rp "#,##0';
    public const NUMBER_FORMAT = '#,##0';

    /**
     * Sanitize arbitrary string against Excel / CSV formula injection (=, +, -, @, tab, CR, LF).
     */
    public static function sanitizeText(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));

        if ($text === '' || $text === '-') {
            return $text;
        }

        if (preg_match('/^[\s]*[=+\-@\t\r\n]/u', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    /**
     * 6-Sheet Global Excel Workbook (STRICTLY for KKK & Super Admin).
     */
    public function buildGlobalWorkbook(
        InventoryReportService $reportService,
        ?string $entryType = null,
        ?int $fiscalYear = null,
        ?string $sourceType = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): string {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator('LATEKAJE v4 TJKT')
            ->setTitle('Laporan Global Inventaris TJKT')
            ->setSubject('Rekap Global Aset, Anggaran, KIR, Peminjaman, Servis & BHP');

        $overview = $reportService->getGlobalOverview(includeFinancials: true);
        $funding = $reportService->getFundingRecap($entryType, $fiscalYear, $sourceType);
        $operations = $reportService->getOperationalRecap($dateFrom, $dateTo, includeFinancials: true);
        $signatories = InventoryReportService::getSignatorySettings();

        // Sheet 1: Ringkasan Global
        $sheet1 = $spreadsheet->getActiveSheet();
        $this->fillGlobalOverviewSheet($sheet1, $overview, $signatories);

        // Sheet 2: Sumber Anggaran
        $sheet2 = $spreadsheet->createSheet();
        $this->fillFundingSheet($sheet2, $funding, $signatories);

        // Sheet 3: KIR Semua Ruangan
        $sheet3 = $spreadsheet->createSheet();
        $this->fillAllRoomsKirSheet($sheet3, $reportService, includeFinancials: true, signatories: $signatories);

        // Sheet 4: Rekap Peminjaman
        $sheet4 = $spreadsheet->createSheet();
        $this->fillLoansSheet($sheet4, $operations, $signatories);

        // Sheet 5: Kerusakan & Servis
        $sheet5 = $spreadsheet->createSheet();
        $this->fillDamageTicketsSheet($sheet5, $operations, includeFinancials: true, signatories: $signatories);

        // Sheet 6: Bahan Habis Pakai
        $sheet6 = $spreadsheet->createSheet();
        $this->fillConsumablesSheet($sheet6, $operations, $signatories);

        $spreadsheet->setActiveSheetIndex(0);

        return $this->toXlsxBinary($spreadsheet);
    }

    /**
     * Single-location KIR Excel Workbook (KKK/Super Admin get Rp columns; Toolman gets 0 Rp columns).
     */
    public function buildKirWorkbook(
        InventoryReportService $reportService,
        int $locationId,
        bool $includeFinancials,
        bool $includeRetired = false,
    ): string {
        $spreadsheet = new Spreadsheet;
        $kir = $reportService->getKirForLocation($locationId, $includeFinancials, $includeRetired);
        $signatories = InventoryReportService::getSignatorySettings();

        $spreadsheet->getProperties()
            ->setCreator('LATEKAJE v4 TJKT')
            ->setTitle('KIR Ruangan - '.$kir['location']['label']);

        // Sheet 1: Rekap KIR Ruangan
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('KIR Ruangan');

        $row = $this->writeBanner(
            $sheet1,
            'KARTU INVENTARIS RUANGAN (KIR) — '.mb_strtoupper($kir['location']['label']),
            $signatories['report_school_name'].' · '.$signatories['report_department_name'].' · Dicetak: '.InventoryReportService::formatIndonesianDate(),
            $includeFinancials ? 12 : 11,
        );

        $headers = [
            'No',
            'Kode Aset',
            'Nama Barang / Alat',
            'Spesifikasi',
            'Kategori',
            'Tahun / Sumber',
            'Jumlah',
            'Baik',
            'Rusak',
            'Terpasang',
            'Letak / Rak',
        ];
        if ($includeFinancials) {
            $headers[] = 'Estimasi Nilai (Rp)';
        }

        $headerRow = $row;
        $this->writeTableHeaders($sheet1, $headerRow, $headers);
        $row++;

        $no = 1;
        foreach ($kir['grouped_items'] as $item) {
            $col = 1;
            $this->writeNumeric($sheet1, $col++, $row, $no++);
            $this->writeText($sheet1, $col++, $row, $item['kode_aset']);
            $this->writeText($sheet1, $col++, $row, $item['nama_alat']);
            $this->writeText($sheet1, $col++, $row, $item['spesifikasi']);
            $this->writeText($sheet1, $col++, $row, '['.$item['category_code'].'] '.$item['category_name']);
            $this->writeText($sheet1, $col++, $row, trim($item['years_label'].' / '.$item['sources_label'], ' /'));
            $this->writeNumeric($sheet1, $col++, $row, $item['qty']);
            $this->writeNumeric($sheet1, $col++, $row, $item['good_qty']);
            $this->writeNumeric($sheet1, $col++, $row, $item['damaged_qty'] + $item['total_loss_qty']);
            $this->writeNumeric($sheet1, $col++, $row, $item['installed_qty']);
            $this->writeText($sheet1, $col++, $row, $item['storage_spots']);
            if ($includeFinancials) {
                $this->writeCurrency($sheet1, $col++, $row, (int) ($item['total_value'] ?? 0));
            }
            $row++;
        }

        // Totals row
        $this->writeText($sheet1, 1, $row, 'TOTAL');
        $this->writeText($sheet1, 3, $row, count($kir['grouped_items']).' jenis barang');
        $this->writeNumeric($sheet1, 7, $row, $kir['summary']['total_units']);
        $this->writeNumeric($sheet1, 8, $row, $kir['summary']['good_units']);
        $this->writeNumeric($sheet1, 9, $row, $kir['summary']['damaged_units'] + $kir['summary']['total_loss_units']);
        $this->writeNumeric($sheet1, 10, $row, $kir['summary']['installed_units']);
        if ($includeFinancials) {
            $this->writeCurrency($sheet1, 12, $row, (int) ($kir['summary']['total_value'] ?? 0));
        }
        $this->styleTotalRow($sheet1, $row, count($headers));
        $this->styleTableBorders($sheet1, $headerRow, $row, count($headers));
        $this->autoSizeColumns($sheet1, count($headers));

        // Sheet 2: Rincian Unit & QR
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Rincian Unit QR');
        $detailHeaders = [
            'No',
            'Kode QR Unit',
            'S/N Pabrik',
            'Kode Aset',
            'Nama Alat',
            'Kategori',
            'Kondisi',
            'Status',
            'Letak / Rak',
            'Terpasang di Induk',
            'Sumber Anggaran',
            'Tahun',
        ];
        if ($includeFinancials) {
            $detailHeaders[] = 'Harga Perolehan (Rp)';
        }

        $r2 = $this->writeBanner(
            $sheet2,
            'LAMPIRAN RINCIAN UNIT QR — '.mb_strtoupper($kir['location']['label']),
            'Total '.$kir['summary']['total_units'].' unit fisik',
            count($detailHeaders),
        );
        $h2 = $r2;
        $this->writeTableHeaders($sheet2, $h2, $detailHeaders);
        $r2++;

        $n2 = 1;
        foreach ($kir['unit_details'] as $unit) {
            $col = 1;
            $this->writeNumeric($sheet2, $col++, $r2, $n2++);
            $this->writeText($sheet2, $col++, $r2, $unit['qr']);
            $this->writeText($sheet2, $col++, $r2, $unit['serial_number_pabrik']);
            $this->writeText($sheet2, $col++, $r2, $unit['kode_aset']);
            $this->writeText($sheet2, $col++, $r2, $unit['nama_alat']);
            $this->writeText($sheet2, $col++, $r2, $unit['category_code']);
            $this->writeText($sheet2, $col++, $r2, $unit['kondisi_label']);
            $this->writeText($sheet2, $col++, $r2, $unit['status_label']);
            $this->writeText($sheet2, $col++, $r2, $unit['storage_spot']);
            $this->writeText($sheet2, $col++, $r2, $unit['parent_label'] ?? '-');
            $this->writeText($sheet2, $col++, $r2, $unit['funding_source']);
            $this->writeText($sheet2, $col++, $r2, $unit['fiscal_year'] ? (string) $unit['fiscal_year'] : '-');
            if ($includeFinancials) {
                $price = $unit['purchase_price'] ?? null;
                if ($price !== null) {
                    $this->writeCurrency($sheet2, $col++, $r2, (int) $price);
                } else {
                    $this->writeText($sheet2, $col++, $r2, '-');
                }
            }
            $r2++;
        }
        $this->styleTableBorders($sheet2, $h2, max($h2, $r2 - 1), count($detailHeaders));
        $this->autoSizeColumns($sheet2, count($detailHeaders));

        // Sheet 3: Wadah Massal & Kit
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle('Wadah Massal & Kit');
        $bulkHeaders = ['No', 'QR Wadah', 'Label Wadah', 'Nama Katalog', 'Rak / Posisi', 'Total Qty', 'Tersedia', 'Dipinjam', 'Rusak'];
        $r3 = $this->writeBanner(
            $sheet3,
            'WADAH PINJAM MASSAL & KIT — '.mb_strtoupper($kir['location']['label']),
            'Wadah Massal: '.$kir['summary']['bulk_containers'].' · Kit Aktif: '.$kir['summary']['kit_count'],
            count($bulkHeaders),
        );
        $h3 = $r3;
        $this->writeTableHeaders($sheet3, $h3, $bulkHeaders);
        $r3++;

        $n3 = 1;
        foreach ($kir['bulk_stocks'] as $bulk) {
            $col = 1;
            $this->writeNumeric($sheet3, $col++, $r3, $n3++);
            $this->writeText($sheet3, $col++, $r3, $bulk['container_qr']);
            $this->writeText($sheet3, $col++, $r3, $bulk['label']);
            $this->writeText($sheet3, $col++, $r3, $bulk['asset_name']);
            $this->writeText($sheet3, $col++, $r3, $bulk['storage_spot']);
            $this->writeNumeric($sheet3, $col++, $r3, $bulk['total_qty']);
            $this->writeNumeric($sheet3, $col++, $r3, $bulk['available_qty']);
            $this->writeNumeric($sheet3, $col++, $r3, $bulk['borrowed_qty']);
            $this->writeNumeric($sheet3, $col++, $r3, $bulk['damaged_qty']);
            $r3++;
        }
        $this->styleTableBorders($sheet3, $h3, max($h3, $r3 - 1), count($bulkHeaders));

        // Kits section below
        $r3 += 2;
        $kitHeaders = ['No', 'Kode QR Kit', 'Nama Kit', 'Rak / Posisi', 'Jumlah Isi', 'Wajib ACC'];
        $hk = $r3;
        $this->writeTableHeaders($sheet3, $hk, $kitHeaders);
        $r3++;

        $nk = 1;
        foreach ($kir['kits'] as $kit) {
            $col = 1;
            $this->writeNumeric($sheet3, $col++, $r3, $nk++);
            $this->writeText($sheet3, $col++, $r3, $kit['code']);
            $this->writeText($sheet3, $col++, $r3, $kit['name']);
            $this->writeText($sheet3, $col++, $r3, $kit['storage_spot']);
            $this->writeNumeric($sheet3, $col++, $r3, $kit['items_count']);
            $this->writeText($sheet3, $col++, $r3, $kit['requires_approval'] ? 'Ya' : 'Tidak');
            $r3++;
        }
        $this->styleTableBorders($sheet3, $hk, max($hk, $r3 - 1), count($kitHeaders));
        $this->autoSizeColumns($sheet3, count($bulkHeaders));

        $spreadsheet->setActiveSheetIndex(0);

        return $this->toXlsxBinary($spreadsheet);
    }

    /**
     * Operational Excel Workbook (Loans, Damage Tickets, Consumables).
     * Strictly strips repair cost when $includeFinancials=false (for Toolman).
     */
    public function buildOperationsWorkbook(
        InventoryReportService $reportService,
        ?string $dateFrom,
        ?string $dateTo,
        bool $includeFinancials,
    ): string {
        $spreadsheet = new Spreadsheet;
        $operations = $reportService->getOperationalRecap($dateFrom, $dateTo, $includeFinancials);
        $signatories = InventoryReportService::getSignatorySettings();

        $spreadsheet->getProperties()
            ->setCreator('LATEKAJE v4 TJKT')
            ->setTitle('Rekap Operasional Peminjaman & Servis TJKT');

        $sheet1 = $spreadsheet->getActiveSheet();
        $this->fillLoansSheet($sheet1, $operations, $signatories);

        $sheet2 = $spreadsheet->createSheet();
        $this->fillDamageTicketsSheet($sheet2, $operations, $includeFinancials, $signatories);

        $sheet3 = $spreadsheet->createSheet();
        $this->fillConsumablesSheet($sheet3, $operations, $signatories);

        $spreadsheet->setActiveSheetIndex(0);

        return $this->toXlsxBinary($spreadsheet);
    }

    /**
     * @param  array<string, mixed>  $overview
     * @param  array<string, string>  $signatories
     */
    private function fillGlobalOverviewSheet(Worksheet $sheet, array $overview, array $signatories): void
    {
        $sheet->setTitle('Ringkasan Global');
        $kpi = $overview['kpi'];

        $row = $this->writeBanner(
            $sheet,
            'LAPORAN GLOBAL INVENTARIS TJKT — '.$signatories['report_school_name'],
            $signatories['report_department_name'].' · Dicetak: '.InventoryReportService::formatIndonesianDate(),
            11,
        );

        // KPI Summary Block
        $kpiHeaders = ['Indikator Utama', 'Nilai', 'Keterangan'];
        $kpiHeaderRow = $row;
        $this->writeTableHeaders($sheet, $kpiHeaderRow, $kpiHeaders);
        $row++;

        $kpiEntries = [
            ['Total Katalog Aset', $kpi['catalog_count'], 'Jumlah jenis alat terdaftar', false],
            ['Total Unit Fisik Satuan (Aktif)', $kpi['active_units'], "Tersedia: {$kpi['available_units']} · Dipinjam: {$kpi['borrowed_units']} · Terpasang: {$kpi['installed_units']}", false],
            ['Unit Kondisi Baik (Aktif)', $kpi['good_active_units'], "Rusak: {$kpi['damaged_active_units']} · Rusak Total: {$kpi['total_loss_active_units']}", false],
            ['Unit Afkir / Hapus Buku', $kpi['retired_units'], 'Tercatat sebagai arsip hapus buku', false],
            ['Wadah Pinjam Massal (Total Qty)', $kpi['bulk_total_qty'], "{$kpi['bulk_containers']} wadah (Tersedia: {$kpi['bulk_available_qty']} · Dipinjam: {$kpi['bulk_borrowed_qty']})", false],
            ['Kit Custom Aktif', $kpi['kit_count'], 'Paket alat 1× scan siap pakai', false],
            ['Bahan Habis Pakai (Jenis)', $kpi['consumable_types'], "Stok Menipis: {$kpi['consumable_low_stock']} jenis", false],
            ['Estimasi Nilai Aset Aktif (Rp)', (int) ($kpi['active_asset_value'] ?? 0), "Dari {$kpi['priced_active_units']} unit berharga ({$kpi['unpriced_active_units']} unit belum diisi harga)", true],
            ['Nilai Aset Afkir (Rp)', (int) ($kpi['retired_asset_value'] ?? 0), 'Akumulasi nilai historis unit afkir', true],
            ['Total Belanja Barang Masuk (Rp)', (int) ($kpi['total_procurement_value'] ?? 0), 'Akumulasi seluruh batch barang masuk (Aset + BHP)', true],
        ];

        foreach ($kpiEntries as [$label, $val, $note, $isMoney]) {
            $this->writeText($sheet, 1, $row, $label);
            if ($isMoney) {
                $this->writeCurrency($sheet, 2, $row, (int) $val);
            } else {
                $this->writeNumeric($sheet, 2, $row, (int) $val);
            }
            $this->writeText($sheet, 3, $row, $note);
            $row++;
        }
        $this->styleTableBorders($sheet, $kpiHeaderRow, $row - 1, 3);

        // Category Table
        $row += 2;
        $catHeaders = [
            'Kode',
            'Kategori Aset TJKT',
            'Katalog',
            'Total Unit',
            'Baik',
            'Rusak',
            'Tersedia',
            'Dipinjam',
            'Terpasang',
            'Afkir',
            'Nilai Aset Aktif (Rp)',
        ];
        $catHeaderRow = $row;
        $this->writeTableHeaders($sheet, $catHeaderRow, $catHeaders);
        $row++;

        $totCatalog = 0;
        $totUnits = 0;
        $totGood = 0;
        $totDmg = 0;
        $totAvail = 0;
        $totBorr = 0;
        $totInst = 0;
        $totRet = 0;
        $totVal = 0;

        foreach ($overview['categories'] as $cat) {
            $col = 1;
            $this->writeText($sheet, $col++, $row, $cat['code']);
            $this->writeText($sheet, $col++, $row, $cat['name']);
            $this->writeNumeric($sheet, $col++, $row, $cat['catalog_count']);
            $this->writeNumeric($sheet, $col++, $row, $cat['total_units']);
            $this->writeNumeric($sheet, $col++, $row, $cat['good_units']);
            $this->writeNumeric($sheet, $col++, $row, $cat['damaged_units']);
            $this->writeNumeric($sheet, $col++, $row, $cat['available_units']);
            $this->writeNumeric($sheet, $col++, $row, $cat['borrowed_units']);
            $this->writeNumeric($sheet, $col++, $row, $cat['installed_units']);
            $this->writeNumeric($sheet, $col++, $row, $cat['retired_units']);
            $this->writeCurrency($sheet, $col++, $row, (int) ($cat['active_value'] ?? 0));

            $totCatalog += $cat['catalog_count'];
            $totUnits += $cat['total_units'];
            $totGood += $cat['good_units'];
            $totDmg += $cat['damaged_units'];
            $totAvail += $cat['available_units'];
            $totBorr += $cat['borrowed_units'];
            $totInst += $cat['installed_units'];
            $totRet += $cat['retired_units'];
            $totVal += (int) ($cat['active_value'] ?? 0);
            $row++;
        }

        $this->writeText($sheet, 1, $row, 'TOTAL');
        $this->writeText($sheet, 2, $row, 'Seluruh Kategori');
        $this->writeNumeric($sheet, 3, $row, $totCatalog);
        $this->writeNumeric($sheet, 4, $row, $totUnits);
        $this->writeNumeric($sheet, 5, $row, $totGood);
        $this->writeNumeric($sheet, 6, $row, $totDmg);
        $this->writeNumeric($sheet, 7, $row, $totAvail);
        $this->writeNumeric($sheet, 8, $row, $totBorr);
        $this->writeNumeric($sheet, 9, $row, $totInst);
        $this->writeNumeric($sheet, 10, $row, $totRet);
        $this->writeCurrency($sheet, 11, $row, $totVal);
        $this->styleTotalRow($sheet, $row, count($catHeaders));
        $this->styleTableBorders($sheet, $catHeaderRow, $row, count($catHeaders));

        // Locations Summary below
        $row += 2;
        $locHeaders = [
            'Ruangan / Lokasi',
            'Unit Aktif',
            'Baik',
            'Rusak',
            'Tersedia',
            'Dipinjam',
            'Terpasang',
            'Afkir',
            'Wadah Massal (Qty)',
            'Kit',
            'Nilai Aset Aktif (Rp)',
        ];
        $locHeaderRow = $row;
        $this->writeTableHeaders($sheet, $locHeaderRow, $locHeaders);
        $row++;

        foreach ($overview['locations'] as $loc) {
            $col = 1;
            $this->writeText($sheet, $col++, $row, $loc['label']);
            $this->writeNumeric($sheet, $col++, $row, $loc['active_units']);
            $this->writeNumeric($sheet, $col++, $row, $loc['good_units']);
            $this->writeNumeric($sheet, $col++, $row, $loc['damaged_units']);
            $this->writeNumeric($sheet, $col++, $row, $loc['available_units']);
            $this->writeNumeric($sheet, $col++, $row, $loc['borrowed_units']);
            $this->writeNumeric($sheet, $col++, $row, $loc['installed_units']);
            $this->writeNumeric($sheet, $col++, $row, $loc['retired_units']);
            $this->writeNumeric($sheet, $col++, $row, $loc['bulk_total_qty']);
            $this->writeNumeric($sheet, $col++, $row, $loc['kit_count']);
            $this->writeCurrency($sheet, $col++, $row, (int) ($loc['active_value'] ?? 0));
            $row++;
        }
        $this->styleTableBorders($sheet, $locHeaderRow, max($locHeaderRow, $row - 1), count($locHeaders));
        $this->autoSizeColumns($sheet, count($catHeaders));
    }

    /**
     * @param  array<string, mixed>  $funding
     * @param  array<string, string>  $signatories
     */
    private function fillFundingSheet(Worksheet $sheet, array $funding, array $signatories): void
    {
        $sheet->setTitle('Sumber Anggaran');

        $row = $this->writeBanner(
            $sheet,
            'REKAP SUMBER ANGGARAN & PENGADAAN TJKT',
            $signatories['report_school_name'].' · Total Batch: '.$funding['kpi']['batch_count'].' · Total Nilai: '.InventoryReportService::formatRupiah($funding['kpi']['total_value']),
            9,
        );

        $srcHeaders = [
            'No',
            'Sumber Anggaran',
            'Jenis Sumber',
            'Tahun',
            'Jumlah Batch',
            'Qty Aset',
            'Qty BHP',
            'Nilai Aset (Rp)',
            'Total Nilai (Rp)',
        ];
        $h1 = $row;
        $this->writeTableHeaders($sheet, $h1, $srcHeaders);
        $row++;

        $no = 1;
        foreach ($funding['sources'] as $src) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $no++);
            $this->writeText($sheet, $col++, $row, $src['name']);
            $this->writeText($sheet, $col++, $row, $src['source_type_label']);
            $this->writeText($sheet, $col++, $row, $src['fiscal_year'] ? (string) $src['fiscal_year'] : '-');
            $this->writeNumeric($sheet, $col++, $row, $src['batch_count']);
            $this->writeNumeric($sheet, $col++, $row, $src['asset_units']);
            $this->writeNumeric($sheet, $col++, $row, $src['consumable_qty']);
            $this->writeCurrency($sheet, $col++, $row, $src['asset_value']);
            $this->writeCurrency($sheet, $col++, $row, $src['total_value']);
            $row++;
        }

        $this->writeText($sheet, 1, $row, 'TOTAL');
        $this->writeNumeric($sheet, 5, $row, $funding['kpi']['batch_count']);
        $this->writeNumeric($sheet, 6, $row, $funding['kpi']['asset_units']);
        $this->writeNumeric($sheet, 7, $row, $funding['kpi']['consumable_qty']);
        $this->writeCurrency($sheet, 8, $row, $funding['kpi']['asset_value']);
        $this->writeCurrency($sheet, 9, $row, $funding['kpi']['total_value']);
        $this->styleTotalRow($sheet, $row, count($srcHeaders));
        $this->styleTableBorders($sheet, $h1, $row, count($srcHeaders));

        // Batches table
        $row += 2;
        $batchHeaders = [
            'Kode Batch',
            'Tanggal Masuk',
            'Tipe Batch',
            'Sumber Anggaran',
            'Vendor / Keterangan',
            'Qty Aset',
            'Qty BHP',
            'Diinput Oleh',
            'Total Nilai (Rp)',
        ];
        $h2 = $row;
        $this->writeTableHeaders($sheet, $h2, $batchHeaders);
        $row++;

        foreach ($funding['batches'] as $batch) {
            $col = 1;
            $this->writeText($sheet, $col++, $row, $batch['batch_code']);
            $this->writeText($sheet, $col++, $row, $batch['received_at']);
            $this->writeText($sheet, $col++, $row, $batch['entry_type_label']);
            $this->writeText($sheet, $col++, $row, $batch['funding_source']);
            $this->writeText($sheet, $col++, $row, $batch['vendor']);
            $this->writeNumeric($sheet, $col++, $row, $batch['asset_units']);
            $this->writeNumeric($sheet, $col++, $row, $batch['consumable_qty']);
            $this->writeText($sheet, $col++, $row, $batch['creator']);
            $this->writeCurrency($sheet, $col++, $row, $batch['total_value']);
            $row++;
        }
        $this->styleTableBorders($sheet, $h2, max($h2, $row - 1), count($batchHeaders));
        $this->autoSizeColumns($sheet, count($batchHeaders));
    }

    /**
     * @param  array<string, string>  $signatories
     */
    private function fillAllRoomsKirSheet(
        Worksheet $sheet,
        InventoryReportService $reportService,
        bool $includeFinancials,
        array $signatories,
    ): void {
        $sheet->setTitle('KIR Semua Ruangan');

        $headers = [
            'Ruangan / Lokasi',
            'Kode Aset',
            'Nama Barang / Alat',
            'Kategori',
            'Jumlah',
            'Baik',
            'Rusak',
            'Terpasang',
            'Letak / Rak',
            'Tahun / Sumber',
        ];
        if ($includeFinancials) {
            $headers[] = 'Estimasi Nilai (Rp)';
        }

        $row = $this->writeBanner(
            $sheet,
            'REKAP KARTU INVENTARIS RUANGAN (KIR) — SELURUH LOKASI TJKT',
            $signatories['report_school_name'].' · Hanya Unit Aktif (Non-Afkir)',
            count($headers),
        );
        $headerRow = $row;
        $this->writeTableHeaders($sheet, $headerRow, $headers);
        $row++;

        $locations = Location::query()->orderBy('label')->get();
        foreach ($locations as $loc) {
            $kir = $reportService->getKirForLocation($loc->id, $includeFinancials, includeRetired: false);
            foreach ($kir['grouped_items'] as $item) {
                $col = 1;
                $this->writeText($sheet, $col++, $row, $loc->label);
                $this->writeText($sheet, $col++, $row, $item['kode_aset']);
                $this->writeText($sheet, $col++, $row, $item['nama_alat']);
                $this->writeText($sheet, $col++, $row, '['.$item['category_code'].'] '.$item['category_name']);
                $this->writeNumeric($sheet, $col++, $row, $item['qty']);
                $this->writeNumeric($sheet, $col++, $row, $item['good_qty']);
                $this->writeNumeric($sheet, $col++, $row, $item['damaged_qty'] + $item['total_loss_qty']);
                $this->writeNumeric($sheet, $col++, $row, $item['installed_qty']);
                $this->writeText($sheet, $col++, $row, $item['storage_spots']);
                $this->writeText($sheet, $col++, $row, trim($item['years_label'].' / '.$item['sources_label'], ' /'));
                if ($includeFinancials) {
                    $this->writeCurrency($sheet, $col++, $row, (int) ($item['total_value'] ?? 0));
                }
                $row++;
            }
        }

        $this->styleTableBorders($sheet, $headerRow, max($headerRow, $row - 1), count($headers));
        $this->autoSizeColumns($sheet, count($headers));
    }

    /**
     * @param  array<string, mixed>  $operations
     * @param  array<string, string>  $signatories
     */
    private function fillLoansSheet(Worksheet $sheet, array $operations, array $signatories): void
    {
        $sheet->setTitle('Rekap Peminjaman');
        $kpi = $operations['loan_kpi'];

        $row = $this->writeBanner(
            $sheet,
            'REKAP OPERASIONAL PEMINJAMAN ALAT TJKT',
            $signatories['report_school_name'].' · Periode: '.$operations['period']['label']." · Total: {$kpi['total_loans']} (Harian: {$kpi['daily_loans']} · Berjangka: {$kpi['long_term_loans']})",
            10,
        );

        // Top Groups
        $grpHeaders = ['Peringkat', 'Kelas / Grup Peminjam', 'Total Pinjam', 'Harian', 'Berjangka', 'Masih Dipinjam', 'Sudah Kembali'];
        $hg = $row;
        $this->writeTableHeaders($sheet, $hg, $grpHeaders);
        $row++;

        $rank = 1;
        foreach ($operations['top_groups'] as $grp) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $rank++);
            $this->writeText($sheet, $col++, $row, $grp['group']);
            $this->writeNumeric($sheet, $col++, $row, $grp['total_loans']);
            $this->writeNumeric($sheet, $col++, $row, $grp['daily_loans']);
            $this->writeNumeric($sheet, $col++, $row, $grp['long_term_loans']);
            $this->writeNumeric($sheet, $col++, $row, $grp['active_loans']);
            $this->writeNumeric($sheet, $col++, $row, $grp['returned_loans']);
            $row++;
        }
        $this->styleTableBorders($sheet, $hg, max($hg, $row - 1), count($grpHeaders));

        // Top 10 Tools
        $row += 2;
        $toolHeaders = ['Peringkat', 'Kode Aset', 'Nama Alat', 'Tipe', 'Frekuensi Pinjam', 'Total Qty Dipinjam'];
        $ht = $row;
        $this->writeTableHeaders($sheet, $ht, $toolHeaders);
        $row++;

        $tRank = 1;
        foreach ($operations['top_tools'] as $tool) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $tRank++);
            $this->writeText($sheet, $col++, $row, $tool['kode_aset']);
            $this->writeText($sheet, $col++, $row, $tool['nama_alat']);
            $this->writeText($sheet, $col++, $row, $tool['item_type']);
            $this->writeNumeric($sheet, $col++, $row, $tool['loan_count']);
            $this->writeNumeric($sheet, $col++, $row, $tool['total_qty']);
            $row++;
        }
        $this->styleTableBorders($sheet, $ht, max($ht, $row - 1), count($toolHeaders));

        // Transaction log
        $row += 2;
        $loanHeaders = [
            'Kode Pinjam',
            'Tgl Pinjam',
            'Tgl Kembali',
            'Jenis',
            'Peminjam',
            'NIS / NIP',
            'Grup / Kelas',
            'Barang Dipinjam',
            'Status',
            'Pemeriksa Kembali',
        ];
        $hl = $row;
        $this->writeTableHeaders($sheet, $hl, $loanHeaders);
        $row++;

        foreach ($operations['loans'] as $loan) {
            $col = 1;
            $this->writeText($sheet, $col++, $row, $loan['loan_code']);
            $this->writeText($sheet, $col++, $row, $loan['tanggal_pinjam']);
            $this->writeText($sheet, $col++, $row, $loan['tanggal_kembali']);
            $this->writeText($sheet, $col++, $row, $loan['loan_type_label']);
            $this->writeText($sheet, $col++, $row, $loan['peminjam']);
            $this->writeText($sheet, $col++, $row, $loan['code']);
            $this->writeText($sheet, $col++, $row, $loan['group']);
            $this->writeText($sheet, $col++, $row, $loan['items_summary']);
            $this->writeText($sheet, $col++, $row, $loan['status_label']);
            $this->writeText($sheet, $col++, $row, $loan['checker']);
            $row++;
        }
        $this->styleTableBorders($sheet, $hl, max($hl, $row - 1), count($loanHeaders));
        $this->autoSizeColumns($sheet, count($loanHeaders));
    }

    /**
     * @param  array<string, mixed>  $operations
     * @param  array<string, string>  $signatories
     */
    private function fillDamageTicketsSheet(
        Worksheet $sheet,
        array $operations,
        bool $includeFinancials,
        array $signatories,
    ): void {
        $sheet->setTitle('Kerusakan & Servis');
        $kpi = $operations['damage_kpi'];

        $headers = [
            'Kode Tiket',
            'Tgl Lapor',
            'Tgl Selesai',
            'Barang / Unit',
            'Keluhan / Judul',
            'Keparahan',
            'Status',
            'Pelapor',
            'Teknisi',
            'Catatan Penyelesaian',
        ];
        if ($includeFinancials) {
            $headers[] = 'Biaya Servis (Rp)';
        }

        $subtitle = $signatories['report_school_name'].' · Periode: '.$operations['period']['label']." · Total Tiket: {$kpi['total_tickets']} (Selesai: {$kpi['resolved']} · Afkir: {$kpi['retired']})";
        if ($includeFinancials) {
            $subtitle .= ' · Total Biaya Servis: '.InventoryReportService::formatRupiah((int) ($kpi['total_repair_cost'] ?? 0));
        }

        $row = $this->writeBanner($sheet, 'REKAP KERUSAKAN & RIWAYAT SERVIS TJKT', $subtitle, count($headers));
        $headerRow = $row;
        $this->writeTableHeaders($sheet, $headerRow, $headers);
        $row++;

        foreach ($operations['damage_tickets'] as $ticket) {
            $col = 1;
            $this->writeText($sheet, $col++, $row, $ticket['ticket_code']);
            $this->writeText($sheet, $col++, $row, $ticket['reported_at']);
            $this->writeText($sheet, $col++, $row, $ticket['resolved_at']);
            $this->writeText($sheet, $col++, $row, $ticket['target_label']);
            $this->writeText($sheet, $col++, $row, $ticket['title']);
            $this->writeText($sheet, $col++, $row, $ticket['severity_label']);
            $this->writeText($sheet, $col++, $row, $ticket['status_label']);
            $this->writeText($sheet, $col++, $row, $ticket['reporter']);
            $this->writeText($sheet, $col++, $row, $ticket['assignee']);
            $this->writeText($sheet, $col++, $row, $ticket['resolution_note']);
            if ($includeFinancials) {
                $cost = $ticket['repair_cost'] ?? null;
                if ($cost !== null) {
                    $this->writeCurrency($sheet, $col++, $row, (int) $cost);
                } else {
                    $this->writeText($sheet, $col++, $row, '-');
                }
            }
            $row++;
        }

        if ($includeFinancials) {
            $this->writeText($sheet, 1, $row, 'TOTAL BIAYA SERVIS');
            $this->writeCurrency($sheet, count($headers), $row, (int) ($kpi['total_repair_cost'] ?? 0));
            $this->styleTotalRow($sheet, $row, count($headers));
            $this->styleTableBorders($sheet, $headerRow, $row, count($headers));
        } else {
            $this->styleTableBorders($sheet, $headerRow, max($headerRow, $row - 1), count($headers));
        }

        $this->autoSizeColumns($sheet, count($headers));
    }

    /**
     * @param  array<string, mixed>  $operations
     * @param  array<string, string>  $signatories
     */
    private function fillConsumablesSheet(Worksheet $sheet, array $operations, array $signatories): void
    {
        $sheet->setTitle('Bahan Habis Pakai');

        $headers = [
            'No',
            'Kategori BHP',
            'Nama Bahan',
            'Spesifikasi',
            'Satuan',
            'Stok Saat Ini',
            'Stok Minimal',
            'Status Stok',
            'Masuk (Periode)',
            'Keluar (Periode)',
            'Lokasi / Rak',
        ];

        $row = $this->writeBanner(
            $sheet,
            'REKAP STOK & MUTASI BAHAN HABIS PAKAI (BHP)',
            $signatories['report_school_name'].' · Periode Mutasi: '.$operations['period']['label'],
            count($headers),
        );
        $headerRow = $row;
        $this->writeTableHeaders($sheet, $headerRow, $headers);
        $row++;

        $no = 1;
        foreach ($operations['consumables'] as $c) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $no++);
            $this->writeText($sheet, $col++, $row, $c['category_label']);
            $this->writeText($sheet, $col++, $row, $c['name']);
            $this->writeText($sheet, $col++, $row, $c['specification']);
            $this->writeText($sheet, $col++, $row, $c['unit']);
            $this->writeNumeric($sheet, $col++, $row, $c['stock']);
            $this->writeNumeric($sheet, $col++, $row, $c['min_stock']);
            $this->writeText($sheet, $col++, $row, $c['is_low_stock'] ? 'Menipis' : 'Aman');
            $this->writeNumeric($sheet, $col++, $row, $c['period_in']);
            $this->writeNumeric($sheet, $col++, $row, $c['period_out']);
            $this->writeText($sheet, $col++, $row, trim($c['location'].' · '.$c['storage_spot'], ' ·'));
            $row++;
        }

        $this->styleTableBorders($sheet, $headerRow, max($headerRow, $row - 1), count($headers));
        $this->autoSizeColumns($sheet, count($headers));
    }

    private function writeBanner(Worksheet $sheet, string $title, string $subtitle, int $colCount): int
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $colCount));

        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValueExplicit('A1', self::sanitizeText($title), DataType::TYPE_STRING);
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->setCellValueExplicit('A2', self::sanitizeText($subtitle), DataType::TYPE_STRING);
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['size' => 10, 'color' => ['rgb' => '4B5563']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(18);

        return 4;
    }

    /**
     * @param  list<string>  $headers
     */
    private function writeTableHeaders(Worksheet $sheet, int $row, array $headers): void
    {
        foreach ($headers as $idx => $label) {
            $col = $idx + 1;
            $coord = Coordinate::stringFromColumnIndex($col).$row;
            $sheet->setCellValueExplicit($coord, self::sanitizeText($label), DataType::TYPE_STRING);
        }

        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F2937']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(22);
    }

    private function writeText(Worksheet $sheet, int $col, int $row, mixed $value): void
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $sheet->setCellValueExplicit($coord, self::sanitizeText($value), DataType::TYPE_STRING);
    }

    private function writeNumeric(Worksheet $sheet, int $col, int $row, int|float $value): void
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $sheet->setCellValueExplicit($coord, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coord)->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
    }

    private function writeCurrency(Worksheet $sheet, int $col, int $row, int $value): void
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $sheet->setCellValueExplicit($coord, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coord)->getNumberFormat()->setFormatCode(self::CURRENCY_FORMAT);
    }

    private function styleTotalRow(Worksheet $sheet, int $row, int $colCount): void
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $colCount));
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '111827']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF3C7']],
        ]);
    }

    private function styleTableBorders(Worksheet $sheet, int $fromRow, int $toRow, int $colCount): void
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $colCount));
        $sheet->getStyle("A{$fromRow}:{$lastCol}{$toRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D1D5DB'],
                ],
            ],
        ]);
    }

    private function autoSizeColumns(Worksheet $sheet, int $colCount): void
    {
        for ($c = 1; $c <= $colCount; $c++) {
            $colLetter = Coordinate::stringFromColumnIndex($c);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }
    }

    private function toXlsxBinary(Spreadsheet $spreadsheet): string
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'latekaje_report_xlsx_');
        if ($tmpPath === false) {
            $spreadsheet->disconnectWorksheets();
            throw new \RuntimeException('Gagal membuat file Excel sementara.');
        }

        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save($tmpPath);
            $binary = file_get_contents($tmpPath);
            if ($binary === false) {
                throw new \RuntimeException('Gagal membaca file Excel sementara.');
            }

            return $binary;
        } finally {
            $spreadsheet->disconnectWorksheets();
            @unlink($tmpPath);
        }
    }
}
