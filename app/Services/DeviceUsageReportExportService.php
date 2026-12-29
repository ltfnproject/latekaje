<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DeviceUsageReportExportService
{
    public const NUMBER_FORMAT = '#,##0';

    public const DECIMAL_FORMAT = '#,##0.00';

    /**
     * Bangun workbook Excel (.xlsx) 3-Sheet Laporan Pemakaian PC/Laptop Lab TJKT.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, string>  $signatories
     */
    public function buildWorkbook(array $report, array $signatories): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator('LATEKAJE v4 TJKT')
            ->setTitle('Laporan Pemakaian PC & Laptop Lab TJKT')
            ->setSubject('Rekap Sesi Pemakaian, Perangkat Lab & Anti-Tamper TJKT');

        // Sheet 1: Ringkasan Lab
        $sheet1 = $spreadsheet->getActiveSheet();
        $this->fillSummarySheet($sheet1, $report, $signatories);

        // Sheet 2: Rekap Per Perangkat
        $sheet2 = $spreadsheet->createSheet();
        $this->fillDeviceRecapSheet($sheet2, $report, $signatories);

        // Sheet 3: Detail Sesi Pemakaian
        $sheet3 = $spreadsheet->createSheet();
        $this->fillSessionDetailSheet($sheet3, $report, $signatories);

        $spreadsheet->setActiveSheetIndex(0);

        return $this->toXlsxBinary($spreadsheet);
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, string>  $signatories
     */
    private function fillSummarySheet(Worksheet $sheet, array $report, array $signatories): void
    {
        $sheet->setTitle('Ringkasan Lab');

        $filters = $report['filters'];
        $kpi = $report['kpi'];

        $subtitle = implode(' · ', array_filter([
            $signatories['report_school_name'],
            'Periode: '.$filters['period_label'],
            'Ruangan: '.$filters['location_label'],
            $filters['device_client_id'] !== null ? 'Perangkat: '.$filters['device_label'] : null,
            $filters['borrower_group'] !== null ? 'Grup: '.$filters['borrower_group'] : null,
            $filters['search'] !== null ? 'Cari: '.$filters['search'] : null,
            'Dicetak: '.InventoryReportService::formatIndonesianDate(),
        ]));

        $row = $this->writeBanner($sheet, 'LAPORAN PEMAKAIAN PC & LAPTOP LAB TJKT', $subtitle, 9);

        // Blok KPI Utama
        $kpiHeaderRow = $row;
        $this->writeTableHeaders($sheet, $kpiHeaderRow, ['Indikator Ringkasan Lab', 'Nilai', 'Keterangan']);
        $row++;

        $kpiRows = [
            ['Total Sesi Pemakaian', (int) $kpi['total_sessions'], 'Sesi sesuai filter aktif', false],
            ['Total Jam Pakai (Jam)', (float) $kpi['total_hours'], $kpi['total_duration_label'].' ('.number_format((int) $kpi['total_minutes']).' menit)', true],
            ['Durasi Aktif (Menit)', (int) $kpi['total_active_minutes'], 'Akumulasi menit aktif (Lv 2+)', false],
            ['Durasi Idle (Menit)', (int) $kpi['total_idle_minutes'], 'Akumulasi menit idle (Lv 2+)', false],
            ['Pengguna Unik', (int) $kpi['unique_users'], 'Jumlah siswa/guru/teknisi berbeda', false],
            ['Perangkat Digunakan', (int) $kpi['active_devices_count'], 'PC/Laptop dengan riwayat sesi pada filter', false],
            ['Jumlah Logout Paksa', (int) $kpi['force_logout_count'], 'Sesi berakhir karena force_logout', false],
            ['Jumlah Kejadian Anti-Tamper', (int) $kpi['tamper_count'], 'Kejadian process_killed / service_stopped pada rentang tanggal', false],
        ];

        foreach ($kpiRows as [$label, $val, $note, $isDecimal]) {
            $this->writeText($sheet, 1, $row, $label);
            if ($isDecimal) {
                $this->writeDecimal($sheet, 2, $row, (float) $val);
            } else {
                $this->writeNumeric($sheet, 2, $row, (int) $val);
            }
            $this->writeText($sheet, 3, $row, $note);
            $row++;
        }
        $this->styleTableBorders($sheet, $kpiHeaderRow, $row - 1, 3);

        // Blok Rekap per Ruangan
        $row += 2;
        $roomHeaders = [
            'No',
            'Ruangan',
            'Perangkat Aktif',
            'Total Sesi',
            'Pengguna Unik',
            'Total Menit',
            'Total Jam',
            'Logout Paksa',
            'Anti-Tamper',
        ];
        $roomHeaderRow = $row;
        $this->writeTableHeaders($sheet, $roomHeaderRow, $roomHeaders);
        $row++;

        $no = 1;
        foreach ($report['room_recap'] as $r) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $no++);
            $this->writeText($sheet, $col++, $row, $r['location_label']);
            $this->writeNumeric($sheet, $col++, $row, (int) $r['device_count']);
            $this->writeNumeric($sheet, $col++, $row, (int) $r['session_count']);
            $this->writeNumeric($sheet, $col++, $row, (int) $r['unique_users']);
            $this->writeNumeric($sheet, $col++, $row, (int) $r['total_minutes']);
            $this->writeDecimal($sheet, $col++, $row, (float) $r['total_hours']);
            $this->writeNumeric($sheet, $col++, $row, (int) $r['force_logout_count']);
            $this->writeNumeric($sheet, $col++, $row, (int) $r['tamper_count']);
            $row++;
        }

        $this->writeText($sheet, 1, $row, 'TOTAL');
        $this->writeText($sheet, 2, $row, count($report['room_recap']).' ruangan');
        $this->writeNumeric($sheet, 3, $row, (int) $kpi['active_devices_count']);
        $this->writeNumeric($sheet, 4, $row, (int) $kpi['total_sessions']);
        $this->writeNumeric($sheet, 5, $row, (int) $kpi['unique_users']);
        $this->writeNumeric($sheet, 6, $row, (int) $kpi['total_minutes']);
        $this->writeDecimal($sheet, 7, $row, (float) $kpi['total_hours']);
        $this->writeNumeric($sheet, 8, $row, (int) $kpi['force_logout_count']);
        $this->writeNumeric($sheet, 9, $row, (int) $kpi['tamper_count']);
        $this->styleTotalRow($sheet, $row, count($roomHeaders));
        $this->styleTableBorders($sheet, $roomHeaderRow, $row, count($roomHeaders));

        // Blok Rekap per Kelas / Grup
        $row += 2;
        $groupHeaders = ['No', 'Kelas / Grup', 'Total Sesi', 'Pengguna Unik', 'Total Menit', 'Total Jam'];
        $groupHeaderRow = $row;
        $this->writeTableHeaders($sheet, $groupHeaderRow, $groupHeaders);
        $row++;

        $gn = 1;
        foreach ($report['group_recap'] as $g) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $gn++);
            $this->writeText($sheet, $col++, $row, $g['group']);
            $this->writeNumeric($sheet, $col++, $row, (int) $g['session_count']);
            $this->writeNumeric($sheet, $col++, $row, (int) $g['unique_users']);
            $this->writeNumeric($sheet, $col++, $row, (int) $g['total_minutes']);
            $this->writeDecimal($sheet, $col++, $row, (float) $g['total_hours']);
            $row++;
        }
        $this->styleTableBorders($sheet, $groupHeaderRow, max($groupHeaderRow, $row - 1), count($groupHeaders));

        $this->autoSizeColumns($sheet, count($roomHeaders));
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, string>  $signatories
     */
    private function fillDeviceRecapSheet(Worksheet $sheet, array $report, array $signatories): void
    {
        $sheet->setTitle('Rekap Per Perangkat');

        $headers = [
            'No',
            'Kode QR',
            'Nama Perangkat',
            'Hostname',
            'Ruangan',
            'Total Sesi',
            'Pengguna Unik',
            'Total Menit',
            'Total Jam',
            'Aktif (Menit)',
            'Idle (Menit)',
            'Logout Paksa',
            'Anti-Tamper',
            'Terakhir Dipakai',
        ];

        $filters = $report['filters'];
        $kpi = $report['kpi'];

        $row = $this->writeBanner(
            $sheet,
            'REKAP PEMAKAIAN PER PERANGKAT (PC / LAPTOP TJKT)',
            $signatories['report_school_name'].' · Periode: '.$filters['period_label'].' · Ruangan: '.$filters['location_label'],
            count($headers),
        );

        $headerRow = $row;
        $this->writeTableHeaders($sheet, $headerRow, $headers);
        $row++;

        $no = 1;
        foreach ($report['device_recap'] as $d) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $no++);
            $this->writeText($sheet, $col++, $row, $d['asset_qr']);
            $this->writeText($sheet, $col++, $row, $d['asset_name']);
            $this->writeText($sheet, $col++, $row, $d['hostname']);
            $this->writeText($sheet, $col++, $row, $d['location_label']);
            $this->writeNumeric($sheet, $col++, $row, (int) $d['session_count']);
            $this->writeNumeric($sheet, $col++, $row, (int) $d['unique_users']);
            $this->writeNumeric($sheet, $col++, $row, (int) $d['total_minutes']);
            $this->writeDecimal($sheet, $col++, $row, (float) $d['total_hours']);
            $this->writeNumeric($sheet, $col++, $row, (int) $d['active_minutes']);
            $this->writeNumeric($sheet, $col++, $row, (int) $d['idle_minutes']);
            $this->writeNumeric($sheet, $col++, $row, (int) $d['force_logout_count']);
            $this->writeNumeric($sheet, $col++, $row, (int) $d['tamper_count']);
            $this->writeText($sheet, $col++, $row, $d['last_used_at']);
            $row++;
        }

        $this->writeText($sheet, 1, $row, 'TOTAL');
        $this->writeText($sheet, 3, $row, count($report['device_recap']).' perangkat');
        $this->writeNumeric($sheet, 6, $row, (int) $kpi['total_sessions']);
        $this->writeNumeric($sheet, 7, $row, (int) $kpi['unique_users']);
        $this->writeNumeric($sheet, 8, $row, (int) $kpi['total_minutes']);
        $this->writeDecimal($sheet, 9, $row, (float) $kpi['total_hours']);
        $this->writeNumeric($sheet, 10, $row, (int) $kpi['total_active_minutes']);
        $this->writeNumeric($sheet, 11, $row, (int) $kpi['total_idle_minutes']);
        $this->writeNumeric($sheet, 12, $row, (int) $kpi['force_logout_count']);
        $this->writeNumeric($sheet, 13, $row, (int) $kpi['tamper_count']);
        $this->styleTotalRow($sheet, $row, count($headers));
        $this->styleTableBorders($sheet, $headerRow, $row, count($headers));
        $this->autoSizeColumns($sheet, count($headers));
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, string>  $signatories
     */
    private function fillSessionDetailSheet(Worksheet $sheet, array $report, array $signatories): void
    {
        $sheet->setTitle('Detail Sesi Pemakaian');

        $headers = [
            'No',
            'Waktu Mulai',
            'Waktu Selesai',
            'Kode QR',
            'Nama Perangkat',
            'Ruangan',
            'Nama Pengguna',
            'NIS / NIP / Kode',
            'Kelas / Grup',
            'Keperluan',
            'Durasi (Menit)',
            'Aktif (Menit)',
            'Idle (Menit)',
            'Level Tracking',
            'Sumber Sync',
            'Status Selesai',
        ];

        $filters = $report['filters'];
        $kpi = $report['kpi'];

        $row = $this->writeBanner(
            $sheet,
            'DETAIL SESI PEMAKAIAN PC & LAPTOP LAB TJKT',
            $signatories['report_school_name'].' · Periode: '.$filters['period_label'].' · Total '.$kpi['total_sessions'].' sesi',
            count($headers),
        );

        $headerRow = $row;
        $this->writeTableHeaders($sheet, $headerRow, $headers);
        $row++;

        $no = 1;
        foreach ($report['sessions'] as $s) {
            $col = 1;
            $this->writeNumeric($sheet, $col++, $row, $no++);
            $this->writeText($sheet, $col++, $row, $s['started_at']);
            $this->writeText($sheet, $col++, $row, $s['ended_at']);
            $this->writeText($sheet, $col++, $row, $s['asset_qr']);
            $this->writeText($sheet, $col++, $row, $s['asset_name']);
            $this->writeText($sheet, $col++, $row, $s['location_label']);
            $this->writeText($sheet, $col++, $row, $s['borrower_name']);
            $this->writeText($sheet, $col++, $row, $s['borrower_code']);
            $this->writeText($sheet, $col++, $row, $s['borrower_group']);
            $this->writeText($sheet, $col++, $row, $s['purpose']);
            $this->writeNumeric($sheet, $col++, $row, (int) $s['duration_minutes']);
            $this->writeNumeric($sheet, $col++, $row, (int) $s['active_minutes']);
            $this->writeNumeric($sheet, $col++, $row, (int) $s['idle_minutes']);
            $this->writeText($sheet, $col++, $row, 'Lv '.$s['tracking_level']);
            $this->writeText($sheet, $col++, $row, $s['sync_source']);
            $this->writeText($sheet, $col++, $row, $s['end_reason_label']);
            $row++;
        }

        $this->writeText($sheet, 1, $row, 'TOTAL');
        $this->writeText($sheet, 7, $row, $kpi['total_sessions'].' sesi ('.$kpi['unique_users'].' pengguna unik)');
        $this->writeNumeric($sheet, 11, $row, (int) $kpi['total_minutes']);
        $this->writeNumeric($sheet, 12, $row, (int) $kpi['total_active_minutes']);
        $this->writeNumeric($sheet, 13, $row, (int) $kpi['total_idle_minutes']);
        $this->styleTotalRow($sheet, $row, count($headers));
        $this->styleTableBorders($sheet, $headerRow, $row, count($headers));
        $this->autoSizeColumns($sheet, count($headers));
    }

    private function writeBanner(Worksheet $sheet, string $title, string $subtitle, int $colCount): int
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $colCount));

        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValueExplicit('A1', InventoryReportExportService::sanitizeText($title), DataType::TYPE_STRING);
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->setCellValueExplicit('A2', InventoryReportExportService::sanitizeText($subtitle), DataType::TYPE_STRING);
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
            $coord = Coordinate::stringFromColumnIndex($idx + 1).$row;
            $sheet->setCellValueExplicit($coord, InventoryReportExportService::sanitizeText($label), DataType::TYPE_STRING);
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
        $sheet->setCellValueExplicit($coord, InventoryReportExportService::sanitizeText($value), DataType::TYPE_STRING);
    }

    private function writeNumeric(Worksheet $sheet, int $col, int $row, int $value): void
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $sheet->setCellValueExplicit($coord, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coord)->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
    }

    private function writeDecimal(Worksheet $sheet, int $col, int $row, float $value): void
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $sheet->setCellValueExplicit($coord, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coord)->getNumberFormat()->setFormatCode(self::DECIMAL_FORMAT);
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
        $tmpPath = tempnam(sys_get_temp_dir(), 'latekaje_dev_usage_xlsx_');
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
