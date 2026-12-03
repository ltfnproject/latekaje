<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Services\ActivityLogger;
use App\Services\InventoryReportExportService;
use App\Services\InventoryReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class InventoryReportController extends Controller
{
    public function printKir(Request $request, InventoryReportService $reportService): Response
    {
        $user = $request->user();
        abort_unless(InventoryReportService::canAccessReports($user), 403);

        $locationId = (int) $request->query('location_id', 0);
        if ($locationId <= 0) {
            $locationId = (int) (Location::query()->orderBy('label')->value('id') ?? 0);
        }
        abort_if($locationId <= 0, 404, 'Belum ada data lokasi ruangan.');

        $canViewFinancials = InventoryReportService::canViewFinancialReports($user);
        // Server-side guard: Toolman can NEVER force show_prices=1
        $showPrices = $canViewFinancials && $request->boolean('show_prices', false);
        $includeRetired = $request->boolean('include_retired', false);
        $showAppendix = $request->boolean('show_appendix', false);

        $paper = in_array((string) $request->query('paper', 'a4'), ['a4', 'f4'], true)
            ? (string) $request->query('paper', 'a4')
            : 'a4';
        $orientation = in_array((string) $request->query('orientation', 'landscape'), ['portrait', 'landscape'], true)
            ? (string) $request->query('orientation', 'landscape')
            : 'landscape';

        $kir = $reportService->getKirForLocation(
            locationId: $locationId,
            includeFinancials: $showPrices,
            includeRetired: $includeRetired,
        );
        $signatories = InventoryReportService::getSignatorySettings();

        ActivityLogger::log(
            'report.kir_printed',
            "Membuka cetak KIR Ruangan {$kir['location']['label']} ({$paper} / {$orientation})",
            null,
            [
                'location_id' => $locationId,
                'location_label' => $kir['location']['label'],
                'paper' => $paper,
                'orientation' => $orientation,
                'show_prices' => $showPrices,
                'show_appendix' => $showAppendix,
            ],
        );

        return response()
            ->view('reports.kir-print', [
                'kir' => $kir,
                'signatories' => $signatories,
                'paper' => $paper,
                'orientation' => $orientation,
                'canViewFinancials' => $canViewFinancials,
                'showPrices' => $showPrices,
                'includeRetired' => $includeRetired,
                'showAppendix' => $showAppendix,
                'printedDate' => InventoryReportService::formatIndonesianDate(),
                'locations' => Location::query()->orderBy('label')->get(['id', 'label']),
            ])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function printGlobal(Request $request, InventoryReportService $reportService): Response
    {
        $user = $request->user();
        // STRICTLY KKK & Super Admin only
        abort_unless(InventoryReportService::canViewFinancialReports($user), 403);

        $paper = in_array((string) $request->query('paper', 'a4'), ['a4', 'f4'], true)
            ? (string) $request->query('paper', 'a4')
            : 'a4';
        $orientation = in_array((string) $request->query('orientation', 'portrait'), ['portrait', 'landscape'], true)
            ? (string) $request->query('orientation', 'portrait')
            : 'portrait';

        $entryType = $request->query('entry_type') ?: null;
        $fiscalYear = $request->filled('fiscal_year') ? (int) $request->query('fiscal_year') : null;
        $sourceType = $request->query('source_type') ?: null;
        $dateFrom = $request->query('date_from') ?: null;
        $dateTo = $request->query('date_to') ?: null;

        $overview = $reportService->getGlobalOverview(includeFinancials: true);
        $funding = $reportService->getFundingRecap($entryType, $fiscalYear, $sourceType);
        $operations = $reportService->getOperationalRecap($dateFrom, $dateTo, includeFinancials: true);
        $signatories = InventoryReportService::getSignatorySettings();

        ActivityLogger::log(
            'report.global_printed',
            "Membuka cetak Laporan Global Inventaris TJKT ({$paper} / {$orientation})",
            null,
            [
                'paper' => $paper,
                'orientation' => $orientation,
                'entry_type' => $entryType,
                'fiscal_year' => $fiscalYear,
                'source_type' => $sourceType,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        );

        return response()
            ->view('reports.global-report-print', [
                'overview' => $overview,
                'funding' => $funding,
                'operations' => $operations,
                'signatories' => $signatories,
                'paper' => $paper,
                'orientation' => $orientation,
                'printedDate' => InventoryReportService::formatIndonesianDate(),
                'filters' => [
                    'entry_type' => $entryType,
                    'fiscal_year' => $fiscalYear,
                    'source_type' => $sourceType,
                    'date_from' => $dateFrom,
                    'date_to' => $dateTo,
                ],
            ])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function printOperations(Request $request, InventoryReportService $reportService): Response
    {
        $user = $request->user();
        abort_unless(InventoryReportService::canAccessReports($user), 403);

        $canViewFinancials = InventoryReportService::canViewFinancialReports($user);
        $paper = in_array((string) $request->query('paper', 'a4'), ['a4', 'f4'], true)
            ? (string) $request->query('paper', 'a4')
            : 'a4';
        $orientation = in_array((string) $request->query('orientation', 'portrait'), ['portrait', 'landscape'], true)
            ? (string) $request->query('orientation', 'portrait')
            : 'portrait';

        $dateFrom = $request->query('date_from') ?: null;
        $dateTo = $request->query('date_to') ?: null;

        $operations = $reportService->getOperationalRecap($dateFrom, $dateTo, includeFinancials: $canViewFinancials);
        $signatories = InventoryReportService::getSignatorySettings();

        ActivityLogger::log(
            'report.operations_printed',
            "Membuka cetak Rekap Operasional Peminjaman & Servis ({$operations['period']['label']})",
            null,
            [
                'paper' => $paper,
                'orientation' => $orientation,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'include_financials' => $canViewFinancials,
            ],
        );

        return response()
            ->view('reports.operations-print', [
                'operations' => $operations,
                'signatories' => $signatories,
                'paper' => $paper,
                'orientation' => $orientation,
                'includeFinancials' => $canViewFinancials,
                'printedDate' => InventoryReportService::formatIndonesianDate(),
                'filters' => [
                    'date_from' => $dateFrom,
                    'date_to' => $dateTo,
                ],
            ])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function exportExcel(
        Request $request,
        InventoryReportService $reportService,
        InventoryReportExportService $exportService,
    ): Response {
        $user = $request->user();
        abort_unless(InventoryReportService::canAccessReports($user), 403);

        $canViewFinancials = InventoryReportService::canViewFinancialReports($user);
        $scope = (string) $request->query('scope', $canViewFinancials ? 'global' : 'kir');

        if (! in_array($scope, ['global', 'kir', 'operations'], true)) {
            $scope = $canViewFinancials ? 'global' : 'kir';
        }

        // Strict guard: Toolman cannot export Global (financial) workbook
        if ($scope === 'global') {
            abort_unless($canViewFinancials, 403);
        }

        $stamp = now()->format('Ymd-His');

        if ($scope === 'global') {
            $entryType = $request->query('entry_type') ?: null;
            $fiscalYear = $request->filled('fiscal_year') ? (int) $request->query('fiscal_year') : null;
            $sourceType = $request->query('source_type') ?: null;
            $dateFrom = $request->query('date_from') ?: null;
            $dateTo = $request->query('date_to') ?: null;

            $binary = $exportService->buildGlobalWorkbook(
                $reportService,
                $entryType,
                $fiscalYear,
                $sourceType,
                $dateFrom,
                $dateTo,
            );
            $filename = "laporan-global-inventaris-tjkt-{$stamp}.xlsx";
            $logDesc = 'Mengekspor Excel Multi-Sheet (6 sheet) Laporan Global Inventaris TJKT';
            $logMeta = [
                'scope' => 'global',
                'entry_type' => $entryType,
                'fiscal_year' => $fiscalYear,
                'source_type' => $sourceType,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ];
        } elseif ($scope === 'kir') {
            $locationId = (int) $request->query('location_id', 0);
            if ($locationId <= 0) {
                $locationId = (int) (Location::query()->orderBy('label')->value('id') ?? 0);
            }
            abort_if($locationId <= 0, 404, 'Belum ada data lokasi ruangan.');

            $location = Location::query()->findOrFail($locationId);
            $includeRetired = $request->boolean('include_retired', false);
            $includePrices = $canViewFinancials && $request->boolean('show_prices', true);

            $binary = $exportService->buildKirWorkbook(
                $reportService,
                $location->id,
                includeFinancials: $includePrices,
                includeRetired: $includeRetired,
            );
            $slug = Str::slug($location->label) ?: 'ruangan';
            $filename = "kir-tjkt-{$slug}-{$stamp}.xlsx";
            $logDesc = "Mengekspor Excel KIR Ruangan {$location->label}";
            $logMeta = [
                'scope' => 'kir',
                'location_id' => $location->id,
                'include_financials' => $includePrices,
                'include_retired' => $includeRetired,
            ];
        } else {
            $dateFrom = $request->query('date_from') ?: null;
            $dateTo = $request->query('date_to') ?: null;

            $binary = $exportService->buildOperationsWorkbook(
                $reportService,
                $dateFrom,
                $dateTo,
                includeFinancials: $canViewFinancials,
            );
            $filename = "rekap-operasional-tjkt-{$stamp}.xlsx";
            $logDesc = 'Mengekspor Excel Rekap Operasional Peminjaman & Kerusakan/Servis TJKT';
            $logMeta = [
                'scope' => 'operations',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'include_financials' => $canViewFinancials,
            ];
        }

        ActivityLogger::log('report.excel_exported', $logDesc, null, $logMeta);

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
