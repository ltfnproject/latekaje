<?php

namespace App\Filament\Pages;

use App\Filament\Resources\AssetItems\AssetItemResource;
use App\Filament\Resources\BulkStocks\BulkStockResource;
use App\Filament\Resources\Kits\KitResource;
use App\Filament\Resources\Loans\LoanResource;
use App\Filament\Resources\Procurements\ProcurementResource;
use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\DamageTicket;
use App\Models\DeviceUsageSession;
use App\Models\Kit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Services\DeviceAgentReleaseService;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class ScanLookup extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'scan-lookup';

    protected string $view = 'filament.pages.scan-lookup';

    public string $codeInput = '';

    public string $errorMessage = '';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $result = null;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_transactions');
    }

    public static function getNavigationLabel(): string
    {
        return 'Cek Alat (Scan QR)';
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Cek Detail Alat (Scan QR)';
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_active;
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);

        $initial = trim((string) request()->query('code', ''));
        if ($initial !== '') {
            $this->codeInput = $initial;
            $this->lookupCode($initial);
        }
    }

    public function lookupCode(?string $override = null): void
    {
        abort_unless(self::canAccess(), 403);

        $raw = trim((string) ($override ?? $this->codeInput));
        $this->errorMessage = '';
        $this->result = null;

        if ($raw === '') {
            $this->errorMessage = 'Masukkan atau scan kode QR terlebih dahulu.';
            $this->dispatch('lk-lookup-refocus');

            return;
        }

        // Kosongkan field segera agar USB 2D Barcode/QR Scanner siap langsung memindai kode berikutnya tanpa hapus manual
        $this->codeInput = '';
        $needle = mb_strtolower($raw);
        $prefixedNeedle = str_starts_with($needle, 'tjkt-') ? $needle : 'tjkt-'.$needle;

        $user = auth()->user();
        $isStaffOrAbove = $user !== null && ! $user->isBorrower();
        $canViewFinancials = (bool) $user?->canViewFinancials();
        $canBorrow = (bool) $user?->can('create', Loan::class);
        $canPrintQr = (bool) ($user && Gate::allows('print', AssetItem::class));

        // 1. Cek Unit Fisik (QR penuh, kode pendek stiker Micro 12x12mm tanpa TJKT-, S/N Pabrik, atau MAC Address aktif)
        $unitRelations = [
            'asset.category',
            'location',
            'parentItem.asset',
            'installedComponents.asset',
            'kitItem.kit',
            'procurement.fundingSource',
            'deviceClient',
        ];

        $unit = AssetItem::query()
            ->with($unitRelations)
            ->whereRaw('LOWER(nomor_seri_atau_qr) = ?', [$needle])
            ->orWhereRaw('LOWER(nomor_seri_atau_qr) = ?', [$prefixedNeedle])
            ->orWhere(function ($q) use ($needle): void {
                $q->whereNotNull('serial_number_pabrik')
                    ->whereRaw('LOWER(serial_number_pabrik) = ?', [$needle]);
            })
            ->first();

        if (! $unit) {
            $normalizedMac = AssetItem::normalizeMacAddress($raw);
            if ($normalizedMac !== null) {
                $unit = AssetItem::query()
                    ->with($unitRelations)
                    ->where('mac_address', $normalizedMac)
                    ->get()
                    ->first(fn (AssetItem $candidate): bool => $candidate->isExtraSpecActive(AssetItem::EXTRA_FIELD_MAC));
            }
        }

        if ($unit) {
            $this->result = $this->buildUnitResult($unit, $user, $isStaffOrAbove, $canViewFinancials, $canBorrow, $canPrintQr);
            $this->dispatch('lk-cart-beep');

            return;
        }

        // 2. Cek Kit Custom (1x Scan)
        $kit = Kit::query()
            ->with(['location', 'items.assetItem.asset', 'items.bulkStock.asset'])
            ->whereRaw('LOWER(code) = ?', [$needle])
            ->orWhereRaw('LOWER(code) = ?', [$prefixedNeedle])
            ->first();

        if ($kit) {
            $this->result = $this->buildKitResult($kit, $isStaffOrAbove, $canBorrow, $canPrintQr);
            $this->dispatch('lk-cart-beep');

            return;
        }

        // 3. Cek Wadah Pinjam Massal (BulkStock)
        $bulk = BulkStock::query()
            ->with(['asset.category', 'location'])
            ->whereRaw('LOWER(container_qr) = ?', [$needle])
            ->orWhereRaw('LOWER(container_qr) = ?', [$prefixedNeedle])
            ->first();

        if ($bulk) {
            $this->result = $this->buildBulkResult($bulk, $isStaffOrAbove, $canBorrow, $canPrintQr);
            $this->dispatch('lk-cart-beep');

            return;
        }

        // 4. Cek Kode Katalog Master Aset (cth: TJKT-NET-001)
        $asset = Asset::query()
            ->with('category')
            ->whereRaw('LOWER(kode_aset) = ?', [$needle])
            ->orWhereRaw('LOWER(kode_aset) = ?', [$prefixedNeedle])
            ->first();

        if ($asset) {
            $this->result = $this->buildAssetCatalogResult($asset);
            $this->dispatch('lk-cart-beep');

            return;
        }

        $this->errorMessage = "Kode \"{$raw}\" tidak ditemukan pada Unit Fisik, Kit Custom, Wadah Massal, maupun Katalog Aset.";
        $this->dispatch('lk-lookup-refocus');
    }

    public function clearResult(): void
    {
        abort_unless(self::canAccess(), 403);

        $this->codeInput = '';
        $this->errorMessage = '';
        $this->result = null;
        $this->dispatch('lk-lookup-refocus');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildUnitResult(
        AssetItem $unit,
        ?\App\Models\User $user,
        bool $isStaffOrAbove,
        bool $canViewFinancials,
        bool $canBorrow,
        bool $canPrintQr,
    ): array {
        $activeLoanItem = LoanItem::query()
            ->with('loan')
            ->where('asset_item_id', $unit->id)
            ->where('status', LoanItem::STATUS_BORROWED)
            ->whereHas('loan', fn ($q) => $q->whereIn('status', [Loan::STATUS_ACTIVE, Loan::STATUS_PENDING_VERIFICATION]))
            ->latest('id')
            ->first();

        $activeLoan = $activeLoanItem?->loan
            ?? $unit->loans()->whereIn('status', [Loan::STATUS_ACTIVE, Loan::STATUS_PENDING_VERIFICATION])->latest('id')->first();

        $isOwnActiveLoan = $activeLoan !== null && $user !== null && $user->ownsLoan($activeLoan);
        $canBorrowNow = $canBorrow && $unit->status === AssetItem::STATUS_AVAILABLE && $unit->kondisi === 'baik' && ! $activeLoan;

        $activeLoanInfo = null;
        if ($activeLoan) {
            if ($isStaffOrAbove) {
                $activeLoanInfo = [
                    'loan_code' => $activeLoan->displayCode(),
                    'borrower' => "{$activeLoan->borrower_name} ({$activeLoan->group})",
                    'loan_type' => $activeLoan->loanTypeLabel(),
                    'borrowed_at' => $activeLoan->tanggal_pinjam?->format('d M Y H:i') ?? '-',
                    'due_at' => $activeLoan->due_at?->format('d M Y H:i'),
                    'usage_location' => $activeLoan->usage_location,
                    'status_label' => $activeLoan->statusLabel(),
                    'return_url' => $activeLoan->isActive() ? LoanResource::getUrl('return', ['record' => $activeLoan]) : null,
                ];
            } elseif ($isOwnActiveLoan) {
                $activeLoanInfo = [
                    'loan_code' => $activeLoan->displayCode(),
                    'borrower' => 'Sedang Anda pinjam sendiri',
                    'loan_type' => $activeLoan->loanTypeLabel(),
                    'borrowed_at' => $activeLoan->tanggal_pinjam?->format('d M Y H:i') ?? '-',
                    'due_at' => $activeLoan->due_at?->format('d M Y H:i'),
                    'usage_location' => $activeLoan->usage_location,
                    'status_label' => $activeLoan->statusLabel(),
                    'return_url' => $activeLoan->isActive() ? LoanResource::getUrl('return', ['record' => $activeLoan]) : null,
                ];
            }
        }

        $recentLoans = [];
        $openTickets = [];
        if ($isStaffOrAbove) {
            $recentLoans = LoanItem::query()
                ->with('loan')
                ->where('asset_item_id', $unit->id)
                ->whereHas('loan')
                ->latest('id')
                ->limit(5)
                ->get()
                ->map(fn (LoanItem $li): array => [
                    'code' => $li->loan->displayCode(),
                    'borrower' => "{$li->loan->borrower_name} ({$li->loan->group})",
                    'date' => $li->loan->tanggal_pinjam?->format('d M Y H:i') ?? '-',
                    'status' => $li->loan->statusLabel(),
                ])
                ->all();

            $openTickets = DamageTicket::query()
                ->where('asset_item_id', $unit->id)
                ->latest('id')
                ->limit(5)
                ->get()
                ->map(fn (DamageTicket $t): array => [
                    'code' => $t->ticket_code,
                    'title' => $t->title,
                    'status' => DamageTicket::statusOptions()[$t->status] ?? $t->status,
                    'date' => $t->reported_at?->format('d M Y') ?? '-',
                ])
                ->all();
        }

        $financials = null;
        if ($canViewFinancials) {
            $financials = [
                'price' => $unit->purchase_price !== null ? 'Rp '.number_format((int) $unit->purchase_price, 0, ',', '.') : '—',
                'batch' => $unit->procurement?->batch_code ?? '—',
                'received_at' => $unit->procurement?->received_at?->format('d M Y') ?? '—',
                'funding' => $unit->procurement?->fundingSource?->name ?? '—',
            ];
        }

        $components = $unit->installedComponents->map(fn (AssetItem $c): string => "{$c->nomor_seri_atau_qr} — ".($c->asset?->nama_alat ?? 'Komponen'))->all();

        $deviceMonitor = null;
        if ($isStaffOrAbove && DeviceAgentReleaseService::canAccessMonitor($user) && $unit->deviceClient) {
            $dc = $unit->deviceClient;
            $recentSessions = DeviceUsageSession::query()
                ->where('device_client_id', $dc->id)
                ->orderByDesc('started_at')
                ->limit(5)
                ->get()
                ->map(fn (DeviceUsageSession $s): array => [
                    'borrower_name' => $s->borrower_name,
                    'borrower_group' => $s->borrower_group ?: '-',
                    'started_at' => $s->started_at?->format('d M Y H:i') ?? '-',
                    'duration_minutes' => (int) $s->duration_minutes,
                    'end_reason' => $s->end_reason,
                ])
                ->all();

            $activeSession = DeviceUsageSession::query()
                ->where('device_client_id', $dc->id)
                ->whereNull('ended_at')
                ->where('end_reason', DeviceUsageSession::END_REASON_ACTIVE)
                ->where('started_at', '>=', now()->subHours(24))
                ->latest('started_at')
                ->first();

            $deviceMonitor = [
                'is_active' => (bool) $dc->is_active,
                'in_use' => $activeSession !== null,
                'active_user' => $activeSession
                    ? trim($activeSession->borrower_name.($activeSession->borrower_group ? " ({$activeSession->borrower_group})" : ''))
                    : null,
                'last_seen_at' => $dc->last_seen_at?->format('d M Y H:i') ?? 'Belum pernah sync',
                'hostname' => $dc->hostname,
                'hardware_alert' => $dc->hardware_alert,
                'recent_sessions' => $recentSessions,
                'monitor_url' => DeviceMonitor::getUrl(['search' => $unit->nomor_seri_atau_qr]),
            ];
        }

        return [
            'kind' => 'unit',
            'kind_label' => 'Unit Fisik Satuan',
            'code' => $unit->nomor_seri_atau_qr,
            'name' => $unit->asset?->nama_alat ?? 'Unit Inventaris',
            'category' => $unit->asset?->category?->label() ?? ($unit->asset?->jenis ?? '-'),
            'asset_code' => $unit->asset?->kode_aset ?? '-',
            'spec' => $unit->asset?->spesifikasi ?? '-',
            'factory_sn' => $unit->serial_number_pabrik,
            'extra_specs' => $unit->activeExtraSpecs(),
            'status' => $unit->status,
            'status_label' => AssetItem::statusOptions()[$unit->status] ?? $unit->status,
            'kondisi' => $unit->kondisi,
            'kondisi_label' => match ($unit->kondisi) {
                'baik' => 'Baik (Layak Pakai)',
                'rusak' => 'Rusak (Karantina Servis)',
                'rusak_total' => 'Rusak Berat / Total',
                default => (string) $unit->kondisi,
            },
            'is_critical' => (bool) ($unit->asset?->requires_approval ?? false),
            'location' => $unit->location?->label ?? '-',
            'storage_spot' => $unit->storage_spot,
            'parent_unit' => $unit->parentItem
                ? "{$unit->parentItem->nomor_seri_atau_qr} — ".($unit->parentItem->asset?->nama_alat ?? 'Perangkat Induk')
                : null,
            'installed_note' => $unit->installed_note,
            'installed_components' => $components,
            'kit' => $unit->kitItem?->kit
                ? ['code' => $unit->kitItem->kit->code, 'name' => $unit->kitItem->kit->name]
                : null,
            'active_loan' => $activeLoanInfo,
            'recent_loans' => $recentLoans,
            'tickets' => $openTickets,
            'device_monitor' => $deviceMonitor,
            'financials' => $financials,
            'batch_code' => $unit->procurement?->batch_code,
            'batch_view_url' => ($unit->procurement && $user?->can('view', $unit->procurement))
                ? ProcurementResource::getUrl('view', ['record' => $unit->procurement])
                : null,
            'batch_edit_url' => ($unit->procurement && $user?->can('update', $unit->procurement))
                ? ProcurementResource::getUrl('edit', ['record' => $unit->procurement])
                : null,
            'borrow_url' => $canBorrowNow ? LoanResource::getUrl('create').'?scan='.urlencode($unit->nomor_seri_atau_qr) : null,
            'edit_url' => ($isStaffOrAbove && $user?->can('update', $unit))
                ? AssetItemResource::getUrl('edit', [
                    'record' => $unit,
                    'return_to' => $this->scanLookupReturnPath($unit->nomor_seri_atau_qr),
                ])
                : null,
            'print_url' => $canPrintQr ? route('print.qr', ['ids' => $unit->id]) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildKitResult(Kit $kit, bool $isStaffOrAbove, bool $canBorrow, bool $canPrintQr): array
    {
        $members = [];
        $allReady = $kit->is_active && $kit->items->isNotEmpty();

        foreach ($kit->items as $ki) {
            if ($ki->item_type === 'unit') {
                $u = $ki->assetItem;
                $ready = $u !== null && $u->status === AssetItem::STATUS_AVAILABLE && $u->kondisi === 'baik';
                if (! $ready) {
                    $allReady = false;
                }
                $members[] = [
                    'type' => 'Unit',
                    'code' => $u?->nomor_seri_atau_qr ?? '(dihapus)',
                    'name' => $u?->asset?->nama_alat ?? '-',
                    'qty' => '1 unit',
                    'ready' => $ready,
                    'status' => $u ? (($u->kondisi !== 'baik' ? strtoupper($u->kondisi) : (AssetItem::statusOptions()[$u->status] ?? $u->status))) : 'Dihapus',
                ];
            } else {
                $b = $ki->bulkStock;
                $ready = $b !== null && (int) $b->available_qty >= (int) $ki->quantity;
                if (! $ready) {
                    $allReady = false;
                }
                $members[] = [
                    'type' => 'Wadah',
                    'code' => $b?->container_qr ?? '(dihapus)',
                    'name' => $b?->label ?: ($b?->asset?->nama_alat ?? '-'),
                    'qty' => "{$ki->quantity}×",
                    'ready' => $ready,
                    'status' => $b ? "Tersedia {$b->available_qty}" : 'Dihapus',
                ];
            }
        }

        return [
            'kind' => 'kit',
            'kind_label' => 'Kit Custom (1× Scan)',
            'code' => $kit->code,
            'name' => $kit->name,
            'description' => $kit->description,
            'summary' => $kit->summaryLabel(),
            'is_active' => $kit->is_active,
            'is_critical' => $kit->needsApproval(),
            'all_ready' => $allReady,
            'location' => $kit->location?->label ?? '-',
            'storage_spot' => $kit->storage_spot,
            'members' => $members,
            'borrow_url' => ($canBorrow && $allReady) ? LoanResource::getUrl('create').'?scan='.urlencode($kit->code) : null,
            'edit_url' => ($isStaffOrAbove && auth()->user()?->can('update', $kit))
                ? KitResource::getUrl('edit', [
                    'record' => $kit,
                    'return_to' => $this->scanLookupReturnPath($kit->code),
                ])
                : null,
            'print_url' => $canPrintQr ? route('print.qr', ['type' => 'kit', 'ids' => $kit->id, 'preset' => 'medium_24']) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBulkResult(BulkStock $bulk, bool $isStaffOrAbove, bool $canBorrow, bool $canPrintQr): array
    {
        return [
            'kind' => 'bulk',
            'kind_label' => 'Wadah Pinjam Massal',
            'code' => $bulk->container_qr,
            'name' => $bulk->label ?: ($bulk->asset?->nama_alat ?? 'Wadah Massal'),
            'asset_name' => $bulk->asset?->nama_alat ?? '-',
            'asset_code' => $bulk->asset?->kode_aset ?? '-',
            'spec' => $bulk->asset?->spesifikasi ?? '-',
            'is_critical' => (bool) ($bulk->asset?->requires_approval ?? false),
            'location' => $bulk->location?->label ?? '-',
            'storage_spot' => $bulk->storage_spot,
            'available_qty' => (int) $bulk->available_qty,
            'borrowed_qty' => (int) $bulk->borrowed_qty,
            'damaged_qty' => (int) $bulk->damaged_qty,
            'total_qty' => (int) $bulk->total_qty,
            'notes' => $bulk->notes,
            'borrow_url' => ($canBorrow && $bulk->available_qty > 0) ? LoanResource::getUrl('create').'?scan='.urlencode($bulk->container_qr) : null,
            'edit_url' => ($isStaffOrAbove && auth()->user()?->can('update', $bulk))
                ? BulkStockResource::getUrl('edit', [
                    'record' => $bulk,
                    'return_to' => $this->scanLookupReturnPath($bulk->container_qr),
                ])
                : null,
            'print_url' => $canPrintQr ? route('print.qr', ['type' => 'bulk', 'ids' => $bulk->id, 'preset' => 'medium_24']) : null,
        ];
    }

    private function scanLookupReturnPath(string $code): string
    {
        $url = static::getUrl(['code' => $code]);
        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        $query = (string) parse_url($url, PHP_URL_QUERY);

        return $path.($query !== '' ? '?'.$query : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAssetCatalogResult(Asset $asset): array
    {
        $counts = [
            'tersedia' => $asset->items()->where('status', AssetItem::STATUS_AVAILABLE)->where('kondisi', 'baik')->count(),
            'dipinjam' => $asset->items()->where('status', AssetItem::STATUS_BORROWED)->count(),
            'terpasang' => $asset->items()->where('status', AssetItem::STATUS_INSTALLED)->count(),
            'rusak' => $asset->items()->where('status', '!=', AssetItem::STATUS_RETIRED)->whereIn('kondisi', ['rusak', 'rusak_total'])->count(),
            'bulk_avail' => (int) $asset->bulkStocks()->sum('available_qty'),
        ];

        return [
            'kind' => 'asset',
            'kind_label' => 'Katalog Master Aset',
            'code' => $asset->kode_aset,
            'name' => $asset->nama_alat,
            'category' => $asset->category?->label() ?? $asset->jenis,
            'spec' => $asset->spesifikasi,
            'tracking_mode' => Asset::trackingModeOptions()[$asset->tracking_mode] ?? $asset->tracking_mode,
            'is_critical' => (bool) $asset->requires_approval,
            'counts' => $counts,
        ];
    }
}
