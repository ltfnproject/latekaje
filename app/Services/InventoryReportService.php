<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\ConsumableTransaction;
use App\Models\DamageTicket;
use App\Models\FundingSource;
use App\Models\Kit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\Procurement;
use App\Models\ProcurementConsumable;
use App\Models\ProcurementItem;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class InventoryReportService
{
    public const TAB_OVERVIEW = 'overview';
    public const TAB_FUNDING = 'funding';
    public const TAB_KIR = 'kir';
    public const TAB_OPERATIONS = 'operations';

    /**
     * Whitelist setting keys for report kop & 3-party signatories (0 DB migration).
     */
    public const SIGNATORY_DEFAULTS = [
        'report_school_name' => 'SMK WALISONGO PECANGAAN',
        'report_department_name' => 'KOMPETENSI KEAHLIAN TEKNIK JARINGAN KOMPUTER DAN TELEKOMUNIKASI (TJKT)',
        'report_school_address' => 'Jl. Kauman No. 1 Pecangaan, Kabupaten Jepara, Jawa Tengah · inv.tjkt.smkw9jepara.sch.id',
        'report_city' => 'Pecangaan',
        'report_principal_title' => 'Kepala SMK Walisongo Pecangaan',
        'report_principal_name' => '',
        'report_principal_nip' => '',
        'report_sarpras_title' => 'Waka Sarana & Prasarana',
        'report_sarpras_name' => '',
        'report_sarpras_nip' => '',
        'report_kkk_title' => 'Ketua Kompetensi Keahlian TJKT',
        'report_kkk_name' => '',
        'report_kkk_nip' => '',
    ];

    public static function canAccessReports(?User $user): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        return $user->isSuperadmin() || $user->isKkk() || $user->isToolman();
    }

    public static function canViewFinancialReports(?User $user): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        return $user->canViewFinancials();
    }

    /**
     * @return list<string>
     */
    public static function allowedTabs(?User $user): array
    {
        if (self::canViewFinancialReports($user)) {
            return [
                self::TAB_OVERVIEW,
                self::TAB_FUNDING,
                self::TAB_KIR,
                self::TAB_OPERATIONS,
            ];
        }

        if (self::canAccessReports($user)) {
            return [
                self::TAB_KIR,
                self::TAB_OPERATIONS,
            ];
        }

        return [];
    }

    public static function defaultTab(?User $user): string
    {
        return self::canViewFinancialReports($user)
            ? self::TAB_OVERVIEW
            : self::TAB_KIR;
    }

    public static function clampTab(string $tab, ?User $user): string
    {
        $allowed = self::allowedTabs($user);

        if (in_array($tab, $allowed, true)) {
            return $tab;
        }

        return $allowed[0] ?? self::TAB_KIR;
    }

    /**
     * @return array<string, string>
     */
    public static function getSignatorySettings(): array
    {
        $result = [];

        foreach (self::SIGNATORY_DEFAULTS as $key => $default) {
            $value = Setting::get($key);
            $result[$key] = ($value !== null && trim((string) $value) !== '')
                ? trim((string) $value)
                : $default;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function saveSignatorySettings(array $input, ?User $actor = null): void
    {
        abort_unless(self::canViewFinancialReports($actor ?? auth()->user()), 403);

        $saved = [];

        foreach (array_keys(self::SIGNATORY_DEFAULTS) as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            $clean = trim((string) ($input[$key] ?? ''));
            $clean = mb_substr($clean, 0, 180);
            Setting::set($key, $clean);
            $saved[$key] = $clean;
        }

        ActivityLogger::log(
            'report.signatories_updated',
            'Memperbarui pengaturan kop surat & blok penandatangan laporan resmi TJKT',
            null,
            ['keys' => array_keys($saved)],
            $actor,
        );
    }

    public static function formatRupiah(?int $amount): string
    {
        if ($amount === null) {
            return '-';
        }

        return 'Rp '.number_format($amount, 0, ',', '.');
    }

    public static function formatIndonesianDate(?Carbon $date = null): string
    {
        $target = ($date ?? now())->copy()->timezone(config('app.timezone', 'Asia/Jakarta'));

        $months = [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ];

        return $target->day.' '.($months[$target->month] ?? $target->format('F')).' '.$target->year;
    }

    /**
     * Tab 1: Global KPI & Category Recap (financials strictly stripped when $includeFinancials=false).
     *
     * @return array<string, mixed>
     */
    public function getGlobalOverview(bool $includeFinancials = false): array
    {
        $items = AssetItem::query()
            ->with('asset:id,category_id,kode_aset,nama_alat,tracking_mode')
            ->get([
                'id',
                'asset_id',
                'location_id',
                'status',
                'kondisi',
                'parent_asset_item_id',
                'purchase_price',
            ]);

        $bulkStocks = BulkStock::query()
            ->with('asset:id,category_id,kode_aset,nama_alat')
            ->get(['id', 'asset_id', 'location_id', 'total_qty', 'available_qty', 'borrowed_qty', 'damaged_qty']);

        $consumables = Consumable::query()
            ->where('is_active', true)
            ->get(['id', 'stock', 'min_stock']);

        $activeItems = $items->where('status', '!=', AssetItem::STATUS_RETIRED);
        $retiredItems = $items->where('status', AssetItem::STATUS_RETIRED);

        $kpi = [
            'catalog_count' => Asset::query()->count(),
            'total_units' => $items->count(),
            'active_units' => $activeItems->count(),
            'available_units' => $items->where('status', AssetItem::STATUS_AVAILABLE)->count(),
            'borrowed_units' => $items->where('status', AssetItem::STATUS_BORROWED)->count(),
            'installed_units' => $items->where('status', AssetItem::STATUS_INSTALLED)->count(),
            'retired_units' => $retiredItems->count(),
            'good_active_units' => $activeItems->where('kondisi', 'baik')->count(),
            'damaged_active_units' => $activeItems->where('kondisi', 'rusak')->count(),
            'total_loss_active_units' => $activeItems->where('kondisi', 'rusak_total')->count(),
            'bulk_containers' => $bulkStocks->count(),
            'bulk_total_qty' => (int) $bulkStocks->sum('total_qty'),
            'bulk_available_qty' => (int) $bulkStocks->sum('available_qty'),
            'bulk_borrowed_qty' => (int) $bulkStocks->sum('borrowed_qty'),
            'bulk_damaged_qty' => (int) $bulkStocks->sum('damaged_qty'),
            'kit_count' => Kit::query()->where('is_active', true)->count(),
            'consumable_types' => $consumables->count(),
            'consumable_low_stock' => $consumables->filter(fn (Consumable $c) => $c->stock <= $c->min_stock)->count(),
            'location_count' => Location::query()->count(),
        ];

        if ($includeFinancials) {
            $pricedActive = $activeItems->whereNotNull('purchase_price')->where('purchase_price', '>', 0);
            $kpi['active_asset_value'] = (int) $pricedActive->sum('purchase_price');
            $kpi['priced_active_units'] = $pricedActive->count();
            $kpi['unpriced_active_units'] = $activeItems->count() - $pricedActive->count();
            $kpi['retired_asset_value'] = (int) $retiredItems->whereNotNull('purchase_price')->sum('purchase_price');
            $kpi['total_procurement_value'] = $this->calculateTotalProcurementValue();
        }

        // Category breakdown
        $categories = AssetCategory::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $catalogCountsByCat = Asset::query()
            ->selectRaw('category_id, COUNT(*) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');

        $itemsByCat = $items->groupBy(fn (AssetItem $i) => $i->asset?->category_id ?? 0);
        $bulksByCat = $bulkStocks->groupBy(fn (BulkStock $b) => $b->asset?->category_id ?? 0);

        $categoryRows = [];

        foreach ($categories as $category) {
            $catItems = $itemsByCat->get($category->id, collect());
            $catBulks = $bulksByCat->get($category->id, collect());
            $categoryRows[] = $this->buildCategoryRow(
                code: $category->code,
                name: $category->name,
                catalogCount: (int) ($catalogCountsByCat[$category->id] ?? 0),
                catItems: $catItems,
                catBulks: $catBulks,
                includeFinancials: $includeFinancials,
            );
        }

        // Include uncategorized bucket only if any exist
        $uncatItems = $itemsByCat->get(0, collect());
        $uncatBulks = $bulksByCat->get(0, collect());
        $uncatCatalogs = (int) ($catalogCountsByCat[null] ?? $catalogCountsByCat[''] ?? 0);
        if ($uncatItems->isNotEmpty() || $uncatBulks->isNotEmpty() || $uncatCatalogs > 0) {
            $categoryRows[] = $this->buildCategoryRow(
                code: 'LAIN',
                name: 'Belum Berkategori',
                catalogCount: $uncatCatalogs,
                catItems: $uncatItems,
                catBulks: $uncatBulks,
                includeFinancials: $includeFinancials,
            );
        }

        // Location overview summary
        $locationRows = $this->getLocationsSummary($includeFinancials);

        return [
            'kpi' => $kpi,
            'categories' => $categoryRows,
            'locations' => $locationRows,
        ];
    }

    /**
     * @param  Collection<int, AssetItem>  $catItems
     * @param  Collection<int, BulkStock>  $catBulks
     * @return array<string, mixed>
     */
    private function buildCategoryRow(
        string $code,
        string $name,
        int $catalogCount,
        Collection $catItems,
        Collection $catBulks,
        bool $includeFinancials,
    ): array {
        $active = $catItems->where('status', '!=', AssetItem::STATUS_RETIRED);
        $row = [
            'code' => $code,
            'name' => $name,
            'catalog_count' => $catalogCount,
            'total_units' => $catItems->count(),
            'active_units' => $active->count(),
            'available_units' => $catItems->where('status', AssetItem::STATUS_AVAILABLE)->count(),
            'borrowed_units' => $catItems->where('status', AssetItem::STATUS_BORROWED)->count(),
            'installed_units' => $catItems->where('status', AssetItem::STATUS_INSTALLED)->count(),
            'retired_units' => $catItems->where('status', AssetItem::STATUS_RETIRED)->count(),
            'good_units' => $active->where('kondisi', 'baik')->count(),
            'damaged_units' => $active->whereIn('kondisi', ['rusak', 'rusak_total'])->count(),
            'bulk_qty' => (int) $catBulks->sum('total_qty'),
        ];

        if ($includeFinancials) {
            $priced = $active->whereNotNull('purchase_price')->where('purchase_price', '>', 0);
            $row['priced_units'] = $priced->count();
            $row['active_value'] = (int) $priced->sum('purchase_price');
            $row['retired_value'] = (int) $catItems
                ->where('status', AssetItem::STATUS_RETIRED)
                ->whereNotNull('purchase_price')
                ->sum('purchase_price');
        }

        return $row;
    }

    /**
     * Tab 2: Funding Source & Year Recap (STRICTLY KKK & Super Admin only).
     *
     * @return array<string, mixed>
     */
    public function getFundingRecap(
        ?string $entryType = null,
        ?int $fiscalYear = null,
        ?string $sourceType = null,
    ): array {
        $entryType = in_array($entryType, [Procurement::TYPE_NEW, Procurement::TYPE_LEGACY], true)
            ? $entryType
            : null;
        $sourceType = array_key_exists((string) $sourceType, FundingSource::sourceTypeOptions())
            ? (string) $sourceType
            : null;

        $procurements = Procurement::query()
            ->with([
                'fundingSource',
                'creator:id,name',
                'items',
                'consumableItems',
            ])
            ->when($entryType !== null, fn ($q) => $q->where('entry_type', $entryType))
            ->when($sourceType !== null, fn ($q) => $q->whereHas('fundingSource', fn ($fs) => $fs->where('source_type', $sourceType)))
            ->when($fiscalYear !== null, function ($q) use ($fiscalYear): void {
                $q->where(function ($sub) use ($fiscalYear): void {
                    $sub->whereHas('fundingSource', fn ($fs) => $fs->where('fiscal_year', $fiscalYear))
                        ->orWhereYear('received_at', $fiscalYear);
                });
            })
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get();

        // Available years for dropdown
        $yearsFromFunding = FundingSource::query()
            ->whereNotNull('fiscal_year')
            ->distinct()
            ->pluck('fiscal_year')
            ->map(fn ($y) => (int) $y);

        $yearsFromProc = Procurement::query()
            ->whereNotNull('received_at')
            ->pluck('received_at')
            ->map(fn ($d) => (int) Carbon::parse($d)->year);

        $availableYears = $yearsFromFunding
            ->merge($yearsFromProc)
            ->filter(fn (int $y) => $y >= 2000 && $y <= 2100)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        // Group by FundingSource (including null -> "Tanpa Sumber Anggaran / Saldo Awal")
        $grouped = [];
        $bySourceType = [];
        $batchRows = [];

        $totalAssetUnits = 0;
        $totalConsumableQty = 0;
        $totalAssetValue = 0;
        $totalConsumableValue = 0;
        $newBatches = 0;
        $legacyBatches = 0;

        foreach ($procurements as $proc) {
            $assetQty = (int) $proc->items->sum('quantity');
            $consQty = (int) $proc->consumableItems->sum('quantity');

            $assetVal = (int) $proc->items->sum(fn (ProcurementItem $pi) => $pi->unit_price !== null ? ($pi->quantity * $pi->unit_price) : 0);
            $consVal = (int) $proc->consumableItems->sum(fn (ProcurementConsumable $pc) => $pc->unit_price !== null ? ($pc->quantity * $pc->unit_price) : 0);
            $batchVal = $assetVal + $consVal;

            $totalAssetUnits += $assetQty;
            $totalConsumableQty += $consQty;
            $totalAssetValue += $assetVal;
            $totalConsumableValue += $consVal;

            if ($proc->entry_type === Procurement::TYPE_NEW) {
                $newBatches++;
            } else {
                $legacyBatches++;
            }

            $fs = $proc->fundingSource;
            $groupKey = $fs ? 'fs_'.$fs->id : 'fs_none';

            if (! isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'funding_source_id' => $fs?->id,
                    'name' => $fs ? $fs->name : 'Tanpa Sumber Anggaran / Inventaris Lama',
                    'source_type' => $fs?->source_type ?? 'lainnya',
                    'source_type_label' => $fs ? $fs->sourceTypeLabel() : 'Saldo Awal / Belum Ditentukan',
                    'fiscal_year' => $fs?->fiscal_year,
                    'batch_count' => 0,
                    'new_batch_count' => 0,
                    'legacy_batch_count' => 0,
                    'asset_units' => 0,
                    'consumable_qty' => 0,
                    'asset_value' => 0,
                    'consumable_value' => 0,
                    'total_value' => 0,
                ];
            }

            $grouped[$groupKey]['batch_count']++;
            if ($proc->entry_type === Procurement::TYPE_NEW) {
                $grouped[$groupKey]['new_batch_count']++;
            } else {
                $grouped[$groupKey]['legacy_batch_count']++;
            }
            $grouped[$groupKey]['asset_units'] += $assetQty;
            $grouped[$groupKey]['consumable_qty'] += $consQty;
            $grouped[$groupKey]['asset_value'] += $assetVal;
            $grouped[$groupKey]['consumable_value'] += $consVal;
            $grouped[$groupKey]['total_value'] += $batchVal;

            // Source type breakdown
            $stKey = $fs?->source_type ?? 'unassigned';
            if (! isset($bySourceType[$stKey])) {
                $bySourceType[$stKey] = [
                    'key' => $stKey,
                    'label' => $fs ? $fs->sourceTypeLabel() : 'Tanpa Sumber Anggaran',
                    'batch_count' => 0,
                    'total_units' => 0,
                    'total_value' => 0,
                ];
            }
            $bySourceType[$stKey]['batch_count']++;
            $bySourceType[$stKey]['total_units'] += ($assetQty + $consQty);
            $bySourceType[$stKey]['total_value'] += $batchVal;

            $batchRows[] = [
                'id' => $proc->id,
                'batch_code' => $proc->batch_code,
                'entry_type' => $proc->entry_type,
                'entry_type_label' => Procurement::entryTypeOptions()[$proc->entry_type] ?? $proc->entry_type,
                'received_at' => $proc->received_at?->format('d/m/Y') ?? '-',
                'received_year' => $proc->received_at?->year,
                'funding_source' => $fs ? $fs->name : '-',
                'fiscal_year' => $fs?->fiscal_year,
                'vendor' => $proc->vendor ?: '-',
                'asset_units' => $assetQty,
                'consumable_qty' => $consQty,
                'total_value' => $batchVal,
                'is_generated' => $proc->isGenerated(),
                'creator' => $proc->creator?->name ?? '-',
            ];
        }

        // Sort sources by fiscal year desc, then total value desc
        $sources = collect(array_values($grouped))
            ->sortByDesc(fn (array $row) => sprintf('%04d-%015d', (int) ($row['fiscal_year'] ?? 0), (int) $row['total_value']))
            ->values()
            ->all();

        $sourceTypeSummary = collect(array_values($bySourceType))
            ->sortByDesc('total_value')
            ->values()
            ->all();

        return [
            'available_years' => $availableYears,
            'kpi' => [
                'batch_count' => $procurements->count(),
                'new_batch_count' => $newBatches,
                'legacy_batch_count' => $legacyBatches,
                'asset_units' => $totalAssetUnits,
                'consumable_qty' => $totalConsumableQty,
                'asset_value' => $totalAssetValue,
                'consumable_value' => $totalConsumableValue,
                'total_value' => $totalAssetValue + $totalConsumableValue,
            ],
            'by_source_type' => $sourceTypeSummary,
            'sources' => $sources,
            'batches' => $batchRows,
        ];
    }

    /**
     * Summary across all locations (for quick room selector & global report).
     *
     * @return list<array<string, mixed>>
     */
    public function getLocationsSummary(bool $includeFinancials = false): array
    {
        $locations = Location::query()->orderBy('label')->get();

        $items = AssetItem::query()
            ->get(['id', 'location_id', 'status', 'kondisi', 'purchase_price']);

        $bulks = BulkStock::query()
            ->get(['id', 'location_id', 'total_qty', 'available_qty', 'borrowed_qty', 'damaged_qty']);

        $kits = Kit::query()
            ->where('is_active', true)
            ->get(['id', 'location_id']);

        $itemsByLoc = $items->groupBy('location_id');
        $bulksByLoc = $bulks->groupBy('location_id');
        $kitsByLoc = $kits->groupBy('location_id');

        $rows = [];

        foreach ($locations as $loc) {
            $locItems = $itemsByLoc->get($loc->id, collect());
            $activeItems = $locItems->where('status', '!=', AssetItem::STATUS_RETIRED);
            $locBulks = $bulksByLoc->get($loc->id, collect());
            $locKits = $kitsByLoc->get($loc->id, collect());

            $row = [
                'id' => $loc->id,
                'key' => $loc->key,
                'label' => $loc->label,
                'total_units' => $locItems->count(),
                'active_units' => $activeItems->count(),
                'available_units' => $locItems->where('status', AssetItem::STATUS_AVAILABLE)->count(),
                'borrowed_units' => $locItems->where('status', AssetItem::STATUS_BORROWED)->count(),
                'installed_units' => $locItems->where('status', AssetItem::STATUS_INSTALLED)->count(),
                'retired_units' => $locItems->where('status', AssetItem::STATUS_RETIRED)->count(),
                'good_units' => $activeItems->where('kondisi', 'baik')->count(),
                'damaged_units' => $activeItems->whereIn('kondisi', ['rusak', 'rusak_total'])->count(),
                'bulk_containers' => $locBulks->count(),
                'bulk_total_qty' => (int) $locBulks->sum('total_qty'),
                'kit_count' => $locKits->count(),
            ];

            if ($includeFinancials) {
                $row['active_value'] = (int) $activeItems
                    ->whereNotNull('purchase_price')
                    ->where('purchase_price', '>', 0)
                    ->sum('purchase_price');
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Tab 3: Kartu Inventaris Ruangan (KIR) for a single location.
     *
     * @return array<string, mixed>
     */
    public function getKirForLocation(
        int $locationId,
        bool $includeFinancials = false,
        bool $includeRetired = false,
    ): array {
        $location = Location::query()->findOrFail($locationId);

        $unitQuery = AssetItem::query()
            ->with([
                'asset.category',
                'procurement.fundingSource',
                'parentItem:id,nomor_seri_atau_qr,asset_id',
                'parentItem.asset:id,nama_alat',
            ])
            ->where('location_id', $location->id);

        if (! $includeRetired) {
            $unitQuery->where('status', '!=', AssetItem::STATUS_RETIRED);
        }

        $units = $unitQuery
            ->orderBy('asset_id')
            ->orderBy('nomor_seri_atau_qr')
            ->get();

        $bulkStocks = BulkStock::query()
            ->with('asset.category')
            ->where('location_id', $location->id)
            ->orderBy('container_qr')
            ->get();

        $kits = Kit::query()
            ->withCount('items')
            ->where('location_id', $location->id)
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        // Group serialized units into official KIR rows (per Asset)
        $groupedUnits = [];

        foreach ($units->groupBy('asset_id') as $assetUnits) {
            /** @var AssetItem $first */
            $first = $assetUnits->first();
            $asset = $first->asset;
            $category = $asset?->category;

            $spots = $assetUnits
                ->pluck('storage_spot')
                ->filter(fn ($v) => filled($v))
                ->unique()
                ->values()
                ->all();

            $years = $assetUnits
                ->map(fn (AssetItem $u) => $u->procurement?->fundingSource?->fiscal_year ?? $u->procurement?->received_at?->year)
                ->filter()
                ->unique()
                ->sort()
                ->values()
                ->all();

            $sources = $assetUnits
                ->map(fn (AssetItem $u) => $u->procurement?->fundingSource?->name)
                ->filter()
                ->unique()
                ->values()
                ->all();

            $row = [
                'asset_id' => $asset?->id,
                'kode_aset' => $asset?->kode_aset ?? '-',
                'nama_alat' => $asset?->nama_alat ?? '(Aset terhapus)',
                'spesifikasi' => $asset?->spesifikasi ?: '-',
                'category_code' => $category?->code ?? '-',
                'category_name' => $category?->name ?? 'Umum',
                'qty' => $assetUnits->count(),
                'good_qty' => $assetUnits->where('kondisi', 'baik')->count(),
                'damaged_qty' => $assetUnits->where('kondisi', 'rusak')->count(),
                'total_loss_qty' => $assetUnits->where('kondisi', 'rusak_total')->count(),
                'available_qty' => $assetUnits->where('status', AssetItem::STATUS_AVAILABLE)->count(),
                'borrowed_qty' => $assetUnits->where('status', AssetItem::STATUS_BORROWED)->count(),
                'installed_qty' => $assetUnits->where('status', AssetItem::STATUS_INSTALLED)->count(),
                'retired_qty' => $assetUnits->where('status', AssetItem::STATUS_RETIRED)->count(),
                'storage_spots' => $spots !== [] ? implode(', ', $spots) : '-',
                'years_label' => $years !== [] ? implode(', ', $years) : '-',
                'sources_label' => $sources !== [] ? implode(', ', $sources) : '-',
                'qr_codes' => $assetUnits->pluck('nomor_seri_atau_qr')->all(),
            ];

            if ($includeFinancials) {
                $priced = $assetUnits->whereNotNull('purchase_price')->where('purchase_price', '>', 0);
                $row['total_value'] = (int) $priced->sum('purchase_price');
                $row['priced_qty'] = $priced->count();
            }

            $groupedUnits[] = $row;
        }

        // Sort grouped KIR rows by category code then asset code
        $groupedUnits = collect($groupedUnits)
            ->sortBy(fn (array $r) => $r['category_code'].'|'.$r['kode_aset'].'|'.$r['nama_alat'])
            ->values()
            ->all();

        // Detailed unit list for appendix / Excel
        $unitDetails = $units->map(function (AssetItem $u) use ($includeFinancials): array {
            $detail = [
                'id' => $u->id,
                'qr' => $u->nomor_seri_atau_qr,
                'serial_number_pabrik' => $u->serial_number_pabrik ?: '-',
                'kode_aset' => $u->asset?->kode_aset ?? '-',
                'nama_alat' => $u->asset?->nama_alat ?? '-',
                'category_code' => $u->asset?->category?->code ?? '-',
                'kondisi' => $u->kondisi,
                'kondisi_label' => match ($u->kondisi) {
                    'baik' => 'Baik',
                    'rusak' => 'Rusak',
                    'rusak_total' => 'Rusak Total',
                    default => (string) $u->kondisi,
                },
                'status' => $u->status,
                'status_label' => AssetItem::statusOptions()[$u->status] ?? (string) $u->status,
                'storage_spot' => $u->storage_spot ?: '-',
                'parent_label' => $u->parentItem
                    ? trim($u->parentItem->nomor_seri_atau_qr.' · '.($u->parentItem->asset?->nama_alat ?? ''))
                    : null,
                'installed_note' => $u->installed_note,
                'funding_source' => $u->procurement?->fundingSource?->name ?? '-',
                'fiscal_year' => $u->procurement?->fundingSource?->fiscal_year ?? $u->procurement?->received_at?->year,
            ];

            if ($includeFinancials) {
                $detail['purchase_price'] = $u->purchase_price;
            }

            return $detail;
        })->values()->all();

        $bulkRows = $bulkStocks->map(fn (BulkStock $b): array => [
            'container_qr' => $b->container_qr,
            'label' => $b->label,
            'asset_name' => $b->asset?->nama_alat ?? '-',
            'category_code' => $b->asset?->category?->code ?? '-',
            'storage_spot' => $b->storage_spot ?: '-',
            'total_qty' => (int) $b->total_qty,
            'available_qty' => (int) $b->available_qty,
            'borrowed_qty' => (int) $b->borrowed_qty,
            'damaged_qty' => (int) $b->damaged_qty,
        ])->values()->all();

        $kitRows = $kits->map(fn (Kit $k): array => [
            'code' => $k->code,
            'name' => $k->name,
            'storage_spot' => $k->storage_spot ?: '-',
            'items_count' => (int) $k->items_count,
            'requires_approval' => (bool) $k->requires_approval,
        ])->values()->all();

        $summary = [
            'total_units' => $units->count(),
            'good_units' => $units->where('kondisi', 'baik')->count(),
            'damaged_units' => $units->where('kondisi', 'rusak')->count(),
            'total_loss_units' => $units->where('kondisi', 'rusak_total')->count(),
            'available_units' => $units->where('status', AssetItem::STATUS_AVAILABLE)->count(),
            'borrowed_units' => $units->where('status', AssetItem::STATUS_BORROWED)->count(),
            'installed_units' => $units->where('status', AssetItem::STATUS_INSTALLED)->count(),
            'retired_units' => $units->where('status', AssetItem::STATUS_RETIRED)->count(),
            'bulk_containers' => $bulkStocks->count(),
            'bulk_total_qty' => (int) $bulkStocks->sum('total_qty'),
            'kit_count' => $kits->count(),
            'distinct_assets' => count($groupedUnits),
        ];

        if ($includeFinancials) {
            $summary['total_value'] = (int) $units
                ->whereNotNull('purchase_price')
                ->where('purchase_price', '>', 0)
                ->sum('purchase_price');
        }

        return [
            'location' => [
                'id' => $location->id,
                'key' => $location->key,
                'label' => $location->label,
            ],
            'include_retired' => $includeRetired,
            'summary' => $summary,
            'grouped_items' => $groupedUnits,
            'unit_details' => $unitDetails,
            'bulk_stocks' => $bulkRows,
            'kits' => $kitRows,
        ];
    }

    /**
     * Tab 4: Operational Loans & Damage/Service Recap.
     * Financial repair cost is strictly omitted when $includeFinancials=false.
     *
     * @return array<string, mixed>
     */
    public function getOperationalRecap(
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $includeFinancials = false,
    ): array {
        $from = filled($dateFrom) ? Carbon::parse($dateFrom)->startOfDay() : null;
        $to = filled($dateTo) ? Carbon::parse($dateTo)->endOfDay() : null;

        $loans = Loan::query()
            ->with([
                'items.assetItem.asset',
                'items.bulkStock.asset',
                'assetItem.asset',
                'verifier:id,name',
                'approver:id,name',
            ])
            ->when($from !== null, fn ($q) => $q->where('tanggal_pinjam', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('tanggal_pinjam', '<=', $to))
            ->orderByDesc('tanggal_pinjam')
            ->orderByDesc('id')
            ->get();

        $loanKpi = [
            'total_loans' => $loans->count(),
            'daily_loans' => $loans->filter(fn (Loan $l) => ! $l->isLongTerm())->count(),
            'long_term_loans' => $loans->filter(fn (Loan $l) => $l->isLongTerm())->count(),
            'active_loans' => $loans->where('status', Loan::STATUS_ACTIVE)->count(),
            'pending_approval' => $loans->where('status', Loan::STATUS_PENDING_APPROVAL)->count(),
            'pending_verification' => $loans->where('status', Loan::STATUS_PENDING_VERIFICATION)->count(),
            'returned_loans' => $loans->where('status', Loan::STATUS_RETURNED)->count(),
            'rejected_loans' => $loans->where('status', Loan::STATUS_REJECTED)->count(),
            'overdue_loans' => $loans->filter(fn (Loan $l) => $l->isOverdue())->count(),
            'self_checkout_loans' => $loans->where('checkout_mode', 'mandiri')->count(),
            'officer_checkout_loans' => $loans->where('checkout_mode', '!=', 'mandiri')->count(),
        ];

        // Top groups/classes
        $topGroups = $loans
            ->groupBy(fn (Loan $l) => trim((string) ($l->group ?: 'Tanpa Grup')))
            ->map(function (Collection $groupLoans, string $groupName): array {
                return [
                    'group' => $groupName,
                    'total_loans' => $groupLoans->count(),
                    'daily_loans' => $groupLoans->filter(fn (Loan $l) => ! $l->isLongTerm())->count(),
                    'long_term_loans' => $groupLoans->filter(fn (Loan $l) => $l->isLongTerm())->count(),
                    'active_loans' => $groupLoans->where('status', Loan::STATUS_ACTIVE)->count(),
                    'returned_loans' => $groupLoans->where('status', Loan::STATUS_RETURNED)->count(),
                ];
            })
            ->sortByDesc('total_loans')
            ->take(10)
            ->values()
            ->all();

        // Top 10 borrowed tools (aggregated by catalog asset or snapshot name)
        $toolStats = [];
        foreach ($loans as $loan) {
            if ($loan->status === Loan::STATUS_REJECTED) {
                continue;
            }

            if ($loan->items->isNotEmpty()) {
                foreach ($loan->items as $li) {
                    $asset = $li->isUnit() ? $li->assetItem?->asset : $li->bulkStock?->asset;
                    $key = $asset ? 'asset_'.$asset->id : 'snap_'.mb_strtolower(trim((string) $li->item_name_snapshot));
                    if (! isset($toolStats[$key])) {
                        $toolStats[$key] = [
                            'kode_aset' => $asset?->kode_aset ?? '-',
                            'nama_alat' => $asset?->nama_alat ?? $li->item_name_snapshot,
                            'item_type' => $li->isBulk() ? 'Massal' : 'Satuan',
                            'loan_count' => 0,
                            'total_qty' => 0,
                        ];
                    }
                    $toolStats[$key]['loan_count']++;
                    $toolStats[$key]['total_qty'] += max(1, (int) $li->qty_borrowed);
                }
            } elseif ($loan->assetItem) {
                $asset = $loan->assetItem->asset;
                $key = $asset ? 'asset_'.$asset->id : 'unit_'.$loan->assetItem->id;
                if (! isset($toolStats[$key])) {
                    $toolStats[$key] = [
                        'kode_aset' => $asset?->kode_aset ?? '-',
                        'nama_alat' => $asset?->nama_alat ?? $loan->assetItem->nomor_seri_atau_qr,
                        'item_type' => 'Satuan',
                        'loan_count' => 0,
                        'total_qty' => 0,
                    ];
                }
                $toolStats[$key]['loan_count']++;
                $toolStats[$key]['total_qty']++;
            }
        }

        $topTools = collect(array_values($toolStats))
            ->sortByDesc(fn (array $r) => ($r['total_qty'] * 100000) + $r['loan_count'])
            ->take(10)
            ->values()
            ->all();

        // Recent loans table rows (for Excel & print)
        $loanRows = $loans->map(fn (Loan $l): array => [
            'loan_code' => $l->displayCode(),
            'tanggal_pinjam' => $l->tanggal_pinjam?->format('d/m/Y H:i') ?? '-',
            'tanggal_kembali' => $l->tanggal_kembali?->format('d/m/Y H:i') ?? '-',
            'due_at' => $l->due_at?->format('d/m/Y H:i') ?? '-',
            'loan_type_label' => $l->loanTypeLabel(),
            'peminjam' => $l->borrower_name ?: '-',
            'code' => $l->code ?: '-',
            'group' => $l->group ?: '-',
            'items_summary' => $l->itemsSummary(),
            'status_label' => $l->statusLabel(),
            'is_overdue' => $l->isOverdue(),
            'approver' => $l->approver?->name ?? '-',
            'checker' => $l->returnCheckerName() ?? '-',
            'usage_location' => $l->usage_location ?: '-',
        ])->values()->all();

        // Damage Tickets
        $tickets = DamageTicket::query()
            ->with([
                'assetItem.asset',
                'bulkStock.asset',
                'reporter:id,name',
                'assignee:id,name',
            ])
            ->when($from !== null, fn ($q) => $q->where('reported_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('reported_at', '<=', $to))
            ->orderByDesc('reported_at')
            ->orderByDesc('id')
            ->get();

        $damageKpi = [
            'total_tickets' => $tickets->count(),
            'reported' => $tickets->where('status', DamageTicket::STATUS_REPORTED)->count(),
            'in_service' => $tickets->where('status', DamageTicket::STATUS_IN_SERVICE)->count(),
            'resolved' => $tickets->where('status', DamageTicket::STATUS_RESOLVED)->count(),
            'retired' => $tickets->where('status', DamageTicket::STATUS_RETIRED)->count(),
            'severity_low' => $tickets->where('severity', DamageTicket::SEVERITY_LOW)->count(),
            'severity_medium' => $tickets->where('severity', DamageTicket::SEVERITY_MEDIUM)->count(),
            'severity_high' => $tickets->where('severity', DamageTicket::SEVERITY_HIGH)->count(),
        ];

        if ($includeFinancials) {
            $damageKpi['total_repair_cost'] = (int) $tickets->whereNotNull('repair_cost')->sum('repair_cost');
        }

        $ticketRows = $tickets->map(function (DamageTicket $t) use ($includeFinancials): array {
            $row = [
                'ticket_code' => $t->ticket_code,
                'reported_at' => $t->reported_at?->format('d/m/Y') ?? '-',
                'resolved_at' => $t->resolved_at?->format('d/m/Y') ?? '-',
                'target_label' => $t->targetLabel(),
                'title' => $t->title,
                'severity' => $t->severity,
                'severity_label' => match ($t->severity) {
                    DamageTicket::SEVERITY_LOW => 'Ringan',
                    DamageTicket::SEVERITY_MEDIUM => 'Sedang',
                    DamageTicket::SEVERITY_HIGH => 'Berat',
                    default => (string) $t->severity,
                },
                'status' => $t->status,
                'status_label' => DamageTicket::statusOptions()[$t->status] ?? (string) $t->status,
                'reporter' => $t->reporter?->name ?? '-',
                'assignee' => $t->assignee?->name ?? '-',
                'resolution_note' => $t->resolution_note ?: '-',
            ];

            if ($includeFinancials) {
                $row['repair_cost'] = $t->repair_cost;
            }

            return $row;
        })->values()->all();

        // Consumables snapshot for Excel/Operations context
        $consumables = Consumable::query()
            ->with('location:id,label')
            ->where('is_active', true)
            ->orderBy('category_label')
            ->orderBy('name')
            ->get();

        $txSums = ConsumableTransaction::query()
            ->when($from !== null, fn ($q) => $q->where('transacted_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('transacted_at', '<=', $to))
            ->selectRaw("consumable_id, SUM(CASE WHEN type = 'in' THEN quantity ELSE 0 END) as qty_in, SUM(CASE WHEN type = 'out' THEN quantity ELSE 0 END) as qty_out")
            ->groupBy('consumable_id')
            ->get()
            ->keyBy('consumable_id');

        $consumableRows = $consumables->map(function (Consumable $c) use ($txSums): array {
            $tx = $txSums->get($c->id);

            return [
                'name' => $c->name,
                'category_label' => $c->category_label ?: 'Umum',
                'specification' => $c->specification ?: '-',
                'unit' => $c->unit ?: 'pcs',
                'stock' => (int) $c->stock,
                'min_stock' => (int) $c->min_stock,
                'is_low_stock' => $c->isLowStock(),
                'location' => $c->location?->label ?? '-',
                'storage_spot' => $c->storage_spot ?: '-',
                'period_in' => (int) ($tx->qty_in ?? 0),
                'period_out' => (int) ($tx->qty_out ?? 0),
            ];
        })->values()->all();

        return [
            'period' => [
                'from' => $from?->format('Y-m-d'),
                'to' => $to?->format('Y-m-d'),
                'label' => $this->formatPeriodLabel($from, $to),
            ],
            'loan_kpi' => $loanKpi,
            'top_groups' => $topGroups,
            'top_tools' => $topTools,
            'loans' => $loanRows,
            'damage_kpi' => $damageKpi,
            'damage_tickets' => $ticketRows,
            'consumables' => $consumableRows,
        ];
    }

    private function calculateTotalProcurementValue(): int
    {
        $assetVal = (int) ProcurementItem::query()
            ->whereNotNull('unit_price')
            ->selectRaw('COALESCE(SUM(quantity * unit_price), 0) as total')
            ->value('total');

        $consVal = (int) ProcurementConsumable::query()
            ->whereNotNull('unit_price')
            ->selectRaw('COALESCE(SUM(quantity * unit_price), 0) as total')
            ->value('total');

        return $assetVal + $consVal;
    }

    private function formatPeriodLabel(?Carbon $from, ?Carbon $to): string
    {
        if ($from === null && $to === null) {
            return 'Semua Waktu';
        }

        if ($from !== null && $to !== null) {
            return $from->format('d/m/Y').' – '.$to->format('d/m/Y');
        }

        if ($from !== null) {
            return 'Mulai '.$from->format('d/m/Y');
        }

        return 'Sampai '.$to->format('d/m/Y');
    }
}
