<?php

namespace App\Filament\Pages;

use App\Models\Location;
use App\Services\InventoryReportService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class InventoryReports extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static ?string $slug = 'inventory-reports';

    protected static ?int $navigationSort = 19;

    protected string $view = 'filament.pages.inventory-reports';

    public string $activeTab = InventoryReportService::TAB_OVERVIEW;

    // Tab 2 filters (Funding)
    public string $fundingEntryType = '';

    public string $fundingYear = '';

    public string $fundingSourceType = '';

    // Tab 3 filters (KIR)
    public int $kirLocationId = 0;

    public bool $kirIncludeRetired = false;

    public bool $kirShowDetails = false;

    public bool $kirPrintPrices = false;

    public bool $kirPrintAppendix = false;

    public string $printPaper = 'a4';

    // Tab 4 filters (Operations)
    public string $dateFrom = '';

    public string $dateTo = '';

    // Kop & 3-Party Signatory Settings Modal/Panel (KKK & Super Admin only)
    public bool $showSignatoryEditor = false;

    /** @var array<string, string> */
    public array $signatoryForm = [];

    public static function getNavigationLabel(): string
    {
        return InventoryReportService::canViewFinancialReports(auth()->user())
            ? __('common.nav_inventory_reports')
            : __('common.nav_kir_reports');
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return self::getNavigationLabel();
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_reports');
    }

    public static function canAccess(): bool
    {
        return InventoryReportService::canAccessReports(auth()->user());
    }

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless(InventoryReportService::canAccessReports($user), 403);

        $requestedTab = (string) request()->query('tab', InventoryReportService::defaultTab($user));
        $this->activeTab = InventoryReportService::clampTab($requestedTab, $user);

        $requestedLoc = (int) request()->query('location_id', 0);
        if ($requestedLoc > 0 && Location::query()->whereKey($requestedLoc)->exists()) {
            $this->kirLocationId = $requestedLoc;
        } else {
            $this->kirLocationId = (int) (Location::query()->orderBy('label')->value('id') ?? 0);
        }

        // Default operational period: current month
        $this->dateFrom = now()->startOfMonth()->format('Y-m-d');
        $this->dateTo = now()->format('Y-m-d');

        $this->signatoryForm = InventoryReportService::getSignatorySettings();
    }

    public function setTab(string $tab): void
    {
        abort_unless(InventoryReportService::canAccessReports(auth()->user()), 403);

        $this->activeTab = InventoryReportService::clampTab($tab, auth()->user());
    }

    public function updatedActiveTab(string $value): void
    {
        abort_unless(InventoryReportService::canAccessReports(auth()->user()), 403);

        $this->activeTab = InventoryReportService::clampTab($value, auth()->user());
    }

    public function selectKirLocation(int $locationId): void
    {
        abort_unless(InventoryReportService::canAccessReports(auth()->user()), 403);

        if (Location::query()->whereKey($locationId)->exists()) {
            $this->kirLocationId = $locationId;
        }
        $this->activeTab = InventoryReportService::clampTab(InventoryReportService::TAB_KIR, auth()->user());
    }

    public function applyPeriodPreset(string $preset): void
    {
        abort_unless(InventoryReportService::canAccessReports(auth()->user()), 403);

        $now = now();

        if ($preset === 'month') {
            $this->dateFrom = $now->copy()->startOfMonth()->format('Y-m-d');
            $this->dateTo = $now->format('Y-m-d');
        } elseif ($preset === 'semester') {
            $this->dateFrom = $now->copy()->subMonths(6)->startOfDay()->format('Y-m-d');
            $this->dateTo = $now->format('Y-m-d');
        } elseif ($preset === 'year') {
            $this->dateFrom = $now->copy()->startOfYear()->format('Y-m-d');
            $this->dateTo = $now->format('Y-m-d');
        } else {
            $this->dateFrom = '';
            $this->dateTo = '';
        }
    }

    public function toggleSignatoryEditor(): void
    {
        abort_unless(InventoryReportService::canViewFinancialReports(auth()->user()), 403);

        $this->showSignatoryEditor = ! $this->showSignatoryEditor;
        if ($this->showSignatoryEditor) {
            $this->signatoryForm = InventoryReportService::getSignatorySettings();
        }
    }

    public function saveSignatories(): void
    {
        $user = auth()->user();
        abort_unless(InventoryReportService::canViewFinancialReports($user), 403);

        InventoryReportService::saveSignatorySettings($this->signatoryForm, $user);
        $this->signatoryForm = InventoryReportService::getSignatorySettings();
        $this->showSignatoryEditor = false;

        Notification::make()
            ->title('Kop & Penandatangan Tersimpan')
            ->body('Pengaturan kop surat dan blok tanda tangan 3 pihak (Kepala Sekolah, Waka Sarpras, & KKK TJKT) telah diperbarui.')
            ->success()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $canViewFinancials = InventoryReportService::canViewFinancialReports($user);
        $allowedTabs = InventoryReportService::allowedTabs($user);
        $this->activeTab = InventoryReportService::clampTab($this->activeTab, $user);

        /** @var InventoryReportService $service */
        $service = app(InventoryReportService::class);

        $locations = Location::query()->orderBy('label')->get(['id', 'key', 'label']);
        if ($this->kirLocationId <= 0 && $locations->isNotEmpty()) {
            $this->kirLocationId = (int) $locations->first()->id;
        }

        $overview = null;
        $funding = null;
        $kir = null;
        $operations = null;
        $locationsSummary = $service->getLocationsSummary(includeFinancials: $canViewFinancials);

        if ($this->activeTab === InventoryReportService::TAB_OVERVIEW && $canViewFinancials) {
            $overview = $service->getGlobalOverview(includeFinancials: true);
        } elseif ($this->activeTab === InventoryReportService::TAB_FUNDING && $canViewFinancials) {
            $funding = $service->getFundingRecap(
                entryType: $this->fundingEntryType !== '' ? $this->fundingEntryType : null,
                fiscalYear: $this->fundingYear !== '' ? (int) $this->fundingYear : null,
                sourceType: $this->fundingSourceType !== '' ? $this->fundingSourceType : null,
            );
        } elseif ($this->activeTab === InventoryReportService::TAB_KIR && $this->kirLocationId > 0) {
            $kir = $service->getKirForLocation(
                locationId: $this->kirLocationId,
                includeFinancials: $canViewFinancials,
                includeRetired: $this->kirIncludeRetired,
            );
        } elseif ($this->activeTab === InventoryReportService::TAB_OPERATIONS) {
            $operations = $service->getOperationalRecap(
                dateFrom: $this->dateFrom !== '' ? $this->dateFrom : null,
                dateTo: $this->dateTo !== '' ? $this->dateTo : null,
                includeFinancials: $canViewFinancials,
            );
        }

        $paper = in_array($this->printPaper, ['a4', 'f4'], true) ? $this->printPaper : 'a4';

        $globalQuery = array_filter([
            'paper' => $paper,
            'entry_type' => $this->fundingEntryType,
            'fiscal_year' => $this->fundingYear,
            'source_type' => $this->fundingSourceType,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
        ], fn ($v) => $v !== '' && $v !== null);

        $kirQuery = array_filter([
            'location_id' => $this->kirLocationId ?: null,
            'paper' => $paper,
            'orientation' => 'landscape',
            'include_retired' => $this->kirIncludeRetired ? '1' : null,
            'show_prices' => ($canViewFinancials && $this->kirPrintPrices) ? '1' : null,
            'show_appendix' => $this->kirPrintAppendix ? '1' : null,
        ], fn ($v) => $v !== null && $v !== '');

        $opsQuery = array_filter([
            'paper' => $paper,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
        ], fn ($v) => $v !== '' && $v !== null);

        return [
            'canViewFinancials' => $canViewFinancials,
            'allowedTabs' => $allowedTabs,
            'locations' => $locations,
            'locationsSummary' => $locationsSummary,
            'overview' => $overview,
            'funding' => $funding,
            'kir' => $kir,
            'operations' => $operations,
            'signatories' => InventoryReportService::getSignatorySettings(),
            'urls' => [
                'print_global' => $canViewFinancials ? route('reports.global.print', $globalQuery) : null,
                'excel_global' => $canViewFinancials ? route('reports.export-excel', array_merge(['scope' => 'global'], $globalQuery)) : null,
                'print_kir' => $this->kirLocationId > 0 ? route('reports.kir.print', $kirQuery) : null,
                'excel_kir' => $this->kirLocationId > 0 ? route('reports.export-excel', array_merge(['scope' => 'kir', 'location_id' => $this->kirLocationId, 'include_retired' => $this->kirIncludeRetired ? 1 : 0, 'show_prices' => $canViewFinancials ? 1 : 0])) : null,
                'print_operations' => route('reports.operations.print', $opsQuery),
                'excel_operations' => route('reports.export-excel', array_merge(['scope' => 'operations'], $opsQuery)),
            ],
        ];
    }
}
