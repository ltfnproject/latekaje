<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogger;
use App\Services\DeviceAgentReleaseService;
use App\Services\DeviceUsageReportExportService;
use App\Services\DeviceUsageReportService;
use App\Services\InventoryReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DeviceUsageReportController extends Controller
{
    public function print(Request $request, DeviceUsageReportService $reportService): Response
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($request->user()), 403);

        $paper = in_array((string) $request->query('paper', 'a4'), ['a4', 'f4'], true)
            ? (string) $request->query('paper', 'a4')
            : 'a4';
        $orientation = in_array((string) $request->query('orientation', 'portrait'), ['portrait', 'landscape'], true)
            ? (string) $request->query('orientation', 'portrait')
            : 'portrait';

        $report = $reportService->buildReport($this->extractFilters($request));
        $signatories = InventoryReportService::getSignatorySettings();
        $printedDate = InventoryReportService::formatIndonesianDate();

        ActivityLogger::log(
            'report.device_usage_printed',
            "Membuka cetak Laporan Pemakaian PC/Laptop Lab TJKT ({$report['filters']['period_label']} · {$paper}/{$orientation})",
            null,
            [
                'paper' => $paper,
                'orientation' => $orientation,
                'date_from' => $report['filters']['date_from'],
                'date_to' => $report['filters']['date_to'],
                'location_id' => $report['filters']['location_id'],
                'device_client_id' => $report['filters']['device_client_id'],
                'borrower_group' => $report['filters']['borrower_group'],
                'total_sessions' => $report['kpi']['total_sessions'],
            ],
        );

        return response()
            ->view('reports.device-usage-print', [
                'report' => $report,
                'signatories' => $signatories,
                'paper' => $paper,
                'orientation' => $orientation,
                'printedDate' => $printedDate,
            ])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function exportExcel(
        Request $request,
        DeviceUsageReportService $reportService,
        DeviceUsageReportExportService $exportService,
    ): Response {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($request->user()), 403);

        $report = $reportService->buildReport($this->extractFilters($request));
        $signatories = InventoryReportService::getSignatorySettings();
        $binary = $exportService->buildWorkbook($report, $signatories);

        $stamp = now()->format('Ymd-His');
        $filename = "laporan-pemakaian-lab-tjkt-{$stamp}.xlsx";

        ActivityLogger::log(
            'report.device_usage_excel_exported',
            "Mengekspor Excel Laporan Pemakaian PC/Laptop Lab TJKT ({$report['filters']['period_label']})",
            null,
            [
                'date_from' => $report['filters']['date_from'],
                'date_to' => $report['filters']['date_to'],
                'location_id' => $report['filters']['location_id'],
                'device_client_id' => $report['filters']['device_client_id'],
                'borrower_group' => $report['filters']['borrower_group'],
                'total_sessions' => $report['kpi']['total_sessions'],
                'filename' => $filename,
            ],
        );

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFilters(Request $request): array
    {
        return [
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
            'location_id' => $request->query('location_id'),
            'device_client_id' => $request->query('device_client_id'),
            'borrower_group' => $request->query('borrower_group'),
            'search' => $request->query('search'),
        ];
    }
}
