<?php

namespace App\Http\Controllers;

use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Services\ActivityLogger;
use App\Services\InventoryReportExportService;
use App\Services\InventoryReportService;
use App\Services\StockOpnameService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class StockOpnameReportController extends Controller
{
    public function printBeritaAcara(Request $request, StockOpname $stockOpname): Response
    {
        abort_unless(StockOpnameService::canCreateOrPrint($request->user()), 403);

        $paper = in_array((string) $request->query('paper', 'a4'), ['a4', 'f4'], true)
            ? (string) $request->query('paper', 'a4')
            : 'a4';
        $orientation = in_array((string) $request->query('orientation', 'portrait'), ['portrait', 'landscape'], true)
            ? (string) $request->query('orientation', 'portrait')
            : 'portrait';

        $stockOpname->load([
            'location',
            'creator',
            'completer',
            'items' => fn ($q) => $q->with(['assetItem.asset', 'expectedLocation', 'scannedLocation', 'scanner'])
                ->orderByRaw("CASE scan_result WHEN 'missing' THEN 0 WHEN 'misplaced' THEN 1 ELSE 2 END")
                ->orderBy('id'),
            'bulkChecks' => fn ($q) => $q->with(['bulkStock.asset', 'bulkStock.location', 'checker'])->orderBy('id'),
        ]);

        $signatories = InventoryReportService::getSignatorySettings();
        $printedDate = InventoryReportService::formatIndonesianDate();

        ActivityLogger::log(
            'stock_opname.printed',
            "Membuka cetak Berita Acara Stock Opname {$stockOpname->code} ({$paper} / {$orientation})",
            $stockOpname,
            [
                'code' => $stockOpname->code,
                'paper' => $paper,
                'orientation' => $orientation,
            ],
        );

        return response()
            ->view('reports.stock-opname-print', [
                'opname' => $stockOpname,
                'signatories' => $signatories,
                'paper' => $paper,
                'orientation' => $orientation,
                'printedDate' => $printedDate,
            ])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function exportExcel(Request $request, StockOpname $stockOpname): Response
    {
        abort_unless(StockOpnameService::canCreateOrPrint($request->user()), 403);

        $stockOpname->load([
            'location',
            'creator',
            'completer',
            'items' => fn ($q) => $q->with(['assetItem.asset', 'expectedLocation', 'scannedLocation', 'scanner'])->orderBy('id'),
            'bulkChecks' => fn ($q) => $q->with(['bulkStock.asset', 'bulkStock.location', 'checker'])->orderBy('id'),
        ]);

        $signatories = InventoryReportService::getSignatorySettings();

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator('LATEKAJE v4 TJKT')
            ->setTitle('Berita Acara Stock Opname '.$stockOpname->code)
            ->setSubject('Hasil Stock Opname Inventaris TJKT');

        // Sheet 1: Ringkasan
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Ringkasan');

        $row = $this->writeBanner(
            $sheet1,
            'BERITA ACARA STOCK OPNAME INVENTARIS TJKT — '.$stockOpname->code,
            $signatories['report_school_name'].' · '.$signatories['report_department_name'].' · Dicetak: '.InventoryReportService::formatIndonesianDate(),
            4,
        );

        $metaHeaders = ['Informasi Sesi', 'Nilai'];
        $h1 = $row;
        $this->writeHeaders($sheet1, $h1, $metaHeaders);
        $row++;

        $metaRows = [
            ['Kode Sesi', $stockOpname->code],
            ['Judul / Periode', $stockOpname->title],
            ['Cakupan Ruangan', $stockOpname->scopeLabel()],
            ['Status Sesi', $stockOpname->statusLabel()],
            ['Waktu Mulai', $stockOpname->started_at?->format('d/m/Y H:i') ?? '-'],
            ['Waktu Selesai', $stockOpname->completed_at?->format('d/m/Y H:i') ?? '-'],
            ['Dibuat Oleh', $stockOpname->creator?->name ?? '-'],
            ['Diselesaikan Oleh', $stockOpname->completer?->name ?? '-'],
            ['Catatan Sesi', $stockOpname->notes ?: '-'],
        ];

        foreach ($metaRows as [$label, $val]) {
            $this->writeText($sheet1, 1, $row, $label);
            $this->writeText($sheet1, 2, $row, $val);
            $row++;
        }
        $this->styleBorders($sheet1, $h1, $row - 1, 2);

        $row += 2;
        $kpiHeaders = ['Indikator Hasil Opname', 'Jumlah'];
        $h2 = $row;
        $this->writeHeaders($sheet1, $h2, $kpiHeaders);
        $row++;

        $kpiRows = [
            ['Target Unit (Diharapkan)', $stockOpname->total_expected],
            ['Unit Sesuai (Matched)', $stockOpname->total_matched],
            ['Unit Salah Ruangan (Misplaced)', $stockOpname->total_misplaced],
            ['Unit Kondisi Rusak / Rusak Total', $stockOpname->total_damaged],
            ['Unit Belum Terscan (Missing)', $stockOpname->total_missing],
            ['Total Wadah Massal Dicek', $stockOpname->bulkChecks->whereNotNull('checked_at')->count()],
        ];

        foreach ($kpiRows as [$label, $val]) {
            $this->writeText($sheet1, 1, $row, $label);
            $this->writeNumeric($sheet1, 2, $row, (int) $val);
            $row++;
        }
        $this->styleBorders($sheet1, $h2, $row - 1, 2);
        $this->autoSize($sheet1, 4);

        // Sheet 2: Hasil Unit Serialized
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Hasil Unit Serialized');

        $unitHeaders = [
            'No',
            'Kode QR',
            'S/N Pabrik',
            'Nama Alat',
            'Letak / Rak',
            'Lokasi Sistem',
            'Lokasi Scan',
            'Status Sistem',
            'Kondisi Sistem',
            'Kondisi Temuan',
            'Hasil Scan',
            'Waktu Scan',
            'Pemeriksa',
            'Catatan',
        ];
        $r2 = $this->writeBanner(
            $sheet2,
            'HASIL STOCK OPNAME UNIT SERIALIZED — '.$stockOpname->code,
            $stockOpname->title.' · '.$stockOpname->scopeLabel(),
            count($unitHeaders),
        );
        $hu = $r2;
        $this->writeHeaders($sheet2, $hu, $unitHeaders);
        $r2++;

        $no = 1;
        foreach ($stockOpname->items as $item) {
            $col = 1;
            $this->writeNumeric($sheet2, $col++, $r2, $no++);
            $this->writeText($sheet2, $col++, $r2, $item->assetItem?->nomor_seri_atau_qr ?? '-');
            $this->writeText($sheet2, $col++, $r2, $item->assetItem?->serial_number_pabrik ?? '-');
            $this->writeText($sheet2, $col++, $r2, $item->assetItem?->asset?->nama_alat ?? '-');
            $this->writeText($sheet2, $col++, $r2, $item->assetItem?->storage_spot ?? '-');
            $this->writeText($sheet2, $col++, $r2, $item->expectedLocation?->label ?? '-');
            $this->writeText($sheet2, $col++, $r2, $item->scannedLocation?->label ?? '-');
            $this->writeText($sheet2, $col++, $r2, ucfirst((string) $item->system_status));
            $this->writeText($sheet2, $col++, $r2, StockOpnameItem::conditionLabel($item->system_condition));
            $this->writeText($sheet2, $col++, $r2, StockOpnameItem::conditionLabel($item->found_condition));
            $this->writeText($sheet2, $col++, $r2, $item->resultLabel());
            $this->writeText($sheet2, $col++, $r2, $item->scanned_at?->format('d/m/Y H:i') ?? '-');
            $this->writeText($sheet2, $col++, $r2, $item->scanner?->name ?? '-');
            $this->writeText($sheet2, $col++, $r2, $item->note ?? '-');
            $r2++;
        }
        $this->styleBorders($sheet2, $hu, max($hu, $r2 - 1), count($unitHeaders));
        $this->autoSize($sheet2, count($unitHeaders));

        // Sheet 3: Cek Wadah Massal
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle('Cek Wadah Massal');

        $bulkHeaders = [
            'No',
            'QR Wadah',
            'Label Wadah',
            'Nama Katalog',
            'Ruangan',
            'Stok Sistem Total',
            'Tersedia Sistem',
            'Stok Fisik',
            'Selisih',
            'Waktu Cek',
            'Pemeriksa',
            'Catatan',
        ];
        $r3 = $this->writeBanner(
            $sheet3,
            'HASIL PENGECEKAN WADAH MASSAL — '.$stockOpname->code,
            $stockOpname->title.' · '.$stockOpname->scopeLabel(),
            count($bulkHeaders),
        );
        $hb = $r3;
        $this->writeHeaders($sheet3, $hb, $bulkHeaders);
        $r3++;

        $nb = 1;
        foreach ($stockOpname->bulkChecks as $chk) {
            $col = 1;
            $this->writeNumeric($sheet3, $col++, $r3, $nb++);
            $this->writeText($sheet3, $col++, $r3, $chk->bulkStock?->container_qr ?? '-');
            $this->writeText($sheet3, $col++, $r3, $chk->bulkStock?->label ?? '-');
            $this->writeText($sheet3, $col++, $r3, $chk->bulkStock?->asset?->nama_alat ?? '-');
            $this->writeText($sheet3, $col++, $r3, $chk->bulkStock?->location?->label ?? '-');
            $this->writeNumeric($sheet3, $col++, $r3, (int) $chk->system_total_qty);
            $this->writeNumeric($sheet3, $col++, $r3, (int) $chk->system_available_qty);
            if ($chk->physical_qty !== null) {
                $this->writeNumeric($sheet3, $col++, $r3, (int) $chk->physical_qty);
                $this->writeNumeric($sheet3, $col++, $r3, (int) ($chk->diff_qty ?? 0));
            } else {
                $this->writeText($sheet3, $col++, $r3, '-');
                $this->writeText($sheet3, $col++, $r3, '-');
            }
            $this->writeText($sheet3, $col++, $r3, $chk->checked_at?->format('d/m/Y H:i') ?? '-');
            $this->writeText($sheet3, $col++, $r3, $chk->checker?->name ?? '-');
            $this->writeText($sheet3, $col++, $r3, $chk->note ?? '-');
            $r3++;
        }
        $this->styleBorders($sheet3, $hb, max($hb, $r3 - 1), count($bulkHeaders));
        $this->autoSize($sheet3, count($bulkHeaders));

        $spreadsheet->setActiveSheetIndex(0);

        $tmpFile = tempnam(sys_get_temp_dir(), 'lk_so_xlsx_');
        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save($tmpFile);
            $binary = (string) file_get_contents($tmpFile);
        } finally {
            if (is_string($tmpFile) && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }

        $safeCode = Str::slug($stockOpname->code) ?: 'stock-opname';
        $filename = "stock-opname-{$safeCode}-".now()->format('Ymd-His').'.xlsx';

        ActivityLogger::log(
            'stock_opname.excel_exported',
            "Mengekspor Excel hasil Stock Opname {$stockOpname->code}",
            $stockOpname,
            ['code' => $stockOpname->code, 'filename' => $filename],
        );

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function writeBanner(Worksheet $sheet, string $title, string $subtitle, int $colCount): int
    {
        $lastCol = Coordinate::stringFromColumnIndex(max(2, $colCount));
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->mergeCells("A2:{$lastCol}2");

        $sheet->setCellValueExplicit('A1', InventoryReportExportService::sanitizeText($title), DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A2', InventoryReportExportService::sanitizeText($subtitle), DataType::TYPE_STRING);

        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['size' => 9.5, 'color' => ['rgb' => '1F2937']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getRowDimension(2)->setRowHeight(18);

        return 4;
    }

    /**
     * @param  array<int, string>  $headers
     */
    private function writeHeaders(Worksheet $sheet, int $row, array $headers): void
    {
        foreach ($headers as $idx => $label) {
            $cell = Coordinate::stringFromColumnIndex($idx + 1).$row;
            $sheet->setCellValueExplicit($cell, InventoryReportExportService::sanitizeText($label), DataType::TYPE_STRING);
        }

        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '111827']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF3C7']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
    }

    private function writeText(Worksheet $sheet, int $col, int $row, mixed $value): void
    {
        $cell = Coordinate::stringFromColumnIndex($col).$row;
        $sheet->setCellValueExplicit($cell, InventoryReportExportService::sanitizeText($value), DataType::TYPE_STRING);
    }

    private function writeNumeric(Worksheet $sheet, int $col, int $row, int $value): void
    {
        $cell = Coordinate::stringFromColumnIndex($col).$row;
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(InventoryReportExportService::NUMBER_FORMAT);
    }

    private function styleBorders(Worksheet $sheet, int $startRow, int $endRow, int $colCount): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($colCount);
        $sheet->getStyle("A{$startRow}:{$lastCol}{$endRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '9CA3AF'],
                ],
            ],
        ]);
    }

    private function autoSize(Worksheet $sheet, int $colCount): void
    {
        for ($i = 1; $i <= $colCount; $i++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
    }
}
