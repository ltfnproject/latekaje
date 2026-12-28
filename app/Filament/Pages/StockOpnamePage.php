<?php

namespace App\Filament\Pages;

use App\Models\Location;
use App\Models\StockOpname;
use App\Models\StockOpnameBulkCheck;
use App\Models\StockOpnameItem;
use App\Services\StockOpnameService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Livewire\WithPagination;

class StockOpnamePage extends Page
{
    use WithPagination;

    public const FILTER_ALL = 'all';
    public const FILTER_MISSING = 'missing';
    public const FILTER_MATCHED = 'matched';
    public const FILTER_MISPLACED = 'misplaced';
    public const FILTER_DAMAGED = 'damaged';
    public const FILTER_BULK = 'bulk';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $slug = 'stock-opname';

    protected static ?int $navigationSort = 18;

    protected string $view = 'filament.pages.stock-opname';

    // Sesi aktif
    public ?int $activeOpnameId = null;

    // Modal Buat Sesi
    public bool $showCreateModal = false;

    public string $newTitle = '';

    public string $newLocationId = '';

    public bool $newIncludeBulk = true;

    public string $newNotes = '';

    // Scanner & Filter Tab
    public string $scanInput = '';

    /** @var array<string, mixed>|null */
    public ?array $lastScanFeedback = null;

    public string $activeFilter = self::FILTER_ALL;

    public string $itemSearch = '';

    // Edit Kondisi & Catatan Unit Terscan
    public bool $showEditItemModal = false;

    public ?int $editItemId = null;

    public string $editItemLabel = '';

    public string $editItemCondition = 'baik';

    public string $editItemNote = '';

    // Inline Input Cek Wadah Massal
    /** @var array<int, string|int|null> */
    public array $bulkPhysicalQty = [];

    /** @var array<int, string|null> */
    public array $bulkNotes = [];

    // Modal Finalisasi Sesi (Super Admin & KKK)
    public bool $showCompleteModal = false;

    public bool $applyLocationFixes = false;

    public bool $applyConditionFixes = false;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_reports');
    }

    public static function getNavigationLabel(): string
    {
        return 'Stock Opname';
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Stock Opname Berkala';
    }

    public static function canAccess(): bool
    {
        return StockOpnameService::canAccess(auth()->user());
    }

    public function mount(): void
    {
        abort_unless(StockOpnameService::canAccess(auth()->user()), 403);

        $requestedId = (int) request()->query('session', 0);
        if ($requestedId > 0 && StockOpname::query()->whereKey($requestedId)->exists()) {
            $this->selectSession($requestedId);

            return;
        }

        $latest = StockOpname::query()
            ->orderByRaw("CASE WHEN status = 'in_progress' THEN 0 ELSE 1 END")
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();

        if ($latest) {
            $this->selectSession($latest->id);
        }
    }

    public function selectSession(int $opnameId): void
    {
        abort_unless(StockOpnameService::canAccess(auth()->user()), 403);

        $opname = StockOpname::query()->findOrFail($opnameId);
        $this->activeOpnameId = $opname->id;
        $this->activeFilter = self::FILTER_ALL;
        $this->itemSearch = '';
        $this->lastScanFeedback = null;
        $this->resetPage('opnameItemsPage');
        $this->loadBulkInputs($opname->id);
    }

    public function setFilter(string $filter): void
    {
        abort_unless(StockOpnameService::canAccess(auth()->user()), 403);

        $allowed = [
            self::FILTER_ALL,
            self::FILTER_MISSING,
            self::FILTER_MATCHED,
            self::FILTER_MISPLACED,
            self::FILTER_DAMAGED,
            self::FILTER_BULK,
        ];

        if (in_array($filter, $allowed, true)) {
            $this->activeFilter = $filter;
            $this->resetPage('opnameItemsPage');
        }
    }

    public function updatedItemSearch(): void
    {
        $this->resetPage('opnameItemsPage');
    }

    public function openCreateModal(): void
    {
        abort_unless(StockOpnameService::canCreateOrPrint(auth()->user()), 403);

        $this->newTitle = 'Stock Opname TJKT — '.now()->translatedFormat('F Y');
        $this->newLocationId = '';
        $this->newIncludeBulk = true;
        $this->newNotes = '';
        $this->resetValidation();
        $this->showCreateModal = true;
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;
    }

    public function createSession(): void
    {
        $user = auth()->user();
        abort_unless(StockOpnameService::canCreateOrPrint($user), 403);

        $this->validate([
            'newTitle' => ['required', 'string', 'max:150'],
            'newLocationId' => ['nullable', 'integer', 'exists:locations,id'],
            'newIncludeBulk' => ['boolean'],
            'newNotes' => ['nullable', 'string', 'max:2000'],
        ], [
            'newTitle.required' => 'Judul / periode Stock Opname wajib diisi.',
        ]);

        $opname = StockOpnameService::createSession([
            'title' => $this->newTitle,
            'location_id' => $this->newLocationId !== '' ? (int) $this->newLocationId : null,
            'include_bulk' => $this->newIncludeBulk,
            'notes' => $this->newNotes,
        ], $user);

        $this->showCreateModal = false;
        $this->selectSession($opname->id);

        Notification::make()
            ->title("Sesi {$opname->code} Dibuat")
            ->body("Snapshot {$opname->total_expected} unit target siap discan.")
            ->success()
            ->send();
    }

    public function scanCode(?string $overrideCode = null): void
    {
        $user = auth()->user();
        abort_unless(StockOpnameService::canAccess($user), 403);

        if ($this->activeOpnameId === null) {
            return;
        }

        $code = trim((string) ($overrideCode ?? $this->scanInput));
        $this->scanInput = '';

        if ($code === '') {
            $this->dispatch('lk-opname-refocus');

            return;
        }

        $opname = StockOpname::query()->findOrFail($this->activeOpnameId);
        $res = StockOpnameService::recordUnitScan($opname, $code, $user);

        if (($res['status'] ?? '') === 'bulk_container') {
            $this->activeFilter = self::FILTER_BULK;
            $this->lastScanFeedback = [
                'tone' => 'info',
                'title' => 'Wadah Massal Terdeteksi',
                'message' => (string) $res['message'],
                'code' => $code,
            ];
            $this->dispatch('lk-opname-beep');

            return;
        }

        if (! ($res['ok'] ?? false)) {
            $this->lastScanFeedback = [
                'tone' => 'danger',
                'title' => ($res['status'] ?? '') === 'retired' ? 'Unit Berstatus Afkir' : 'Gagal Scan',
                'message' => (string) ($res['message'] ?? 'Kode tidak dikenali.'),
                'code' => $code,
            ];
            $this->dispatch('lk-opname-refocus');

            return;
        }

        $isMisplaced = ($res['status'] ?? '') === StockOpnameItem::RESULT_MISPLACED;
        $this->lastScanFeedback = [
            'tone' => $isMisplaced ? 'warning' : 'success',
            'title' => $isMisplaced ? 'Salah Ruangan' : 'Unit Sesuai',
            'message' => (string) $res['message'],
            'code' => $code,
        ];

        $this->dispatch('lk-opname-beep');
    }

    public function openEditItemModal(int $itemId): void
    {
        abort_unless(StockOpnameService::canAccess(auth()->user()), 403);

        $row = StockOpnameItem::query()
            ->with(['assetItem.asset', 'stockOpname'])
            ->findOrFail($itemId);

        abort_unless($row->stockOpname && $row->stockOpname->isInProgress(), 403);

        $this->editItemId = $row->id;
        $this->editItemLabel = $row->assetItem?->displayLabel() ?? "Unit #{$row->asset_item_id}";
        $this->editItemCondition = (string) ($row->found_condition ?: $row->system_condition ?: 'baik');
        $this->editItemNote = (string) ($row->note ?? '');
        $this->resetValidation();
        $this->showEditItemModal = true;
    }

    public function closeEditItemModal(): void
    {
        $this->showEditItemModal = false;
        $this->editItemId = null;
    }

    public function saveItemAudit(): void
    {
        $user = auth()->user();
        abort_unless(StockOpnameService::canAccess($user), 403);

        $this->validate([
            'editItemCondition' => ['required', 'in:baik,rusak,rusak_total'],
            'editItemNote' => ['nullable', 'string', 'max:255'],
        ]);

        $row = StockOpnameItem::query()->findOrFail((int) $this->editItemId);
        StockOpnameService::updateItemAudit($row, $this->editItemCondition, $this->editItemNote, $user);

        $this->closeEditItemModal();

        Notification::make()
            ->title('Temuan Kondisi Disimpan')
            ->success()
            ->send();
    }

    public function saveBulkCheck(int $bulkCheckId): void
    {
        $user = auth()->user();
        abort_unless(StockOpnameService::canAccess($user), 403);

        $rawQty = $this->bulkPhysicalQty[$bulkCheckId] ?? null;
        if ($rawQty === null || $rawQty === '' || ! is_numeric($rawQty) || (int) $rawQty < 0) {
            Notification::make()
                ->title('Stok Fisik Tidak Valid')
                ->body('Masukkan angka bulat minimal 0 untuk stok fisik wadah.')
                ->danger()
                ->send();

            return;
        }

        $check = StockOpnameBulkCheck::query()->findOrFail($bulkCheckId);
        $note = isset($this->bulkNotes[$bulkCheckId]) ? (string) $this->bulkNotes[$bulkCheckId] : null;

        StockOpnameService::recordBulkCheck($check, (int) $rawQty, $note, $user);

        Notification::make()
            ->title('Cek Wadah Massal Disimpan')
            ->success()
            ->send();
    }

    public function openCompleteModal(): void
    {
        abort_unless(StockOpnameService::canFinalizeOrDelete(auth()->user()), 403);

        if ($this->activeOpnameId === null) {
            return;
        }

        $this->applyLocationFixes = false;
        $this->applyConditionFixes = false;
        $this->showCompleteModal = true;
    }

    public function closeCompleteModal(): void
    {
        $this->showCompleteModal = false;
    }

    public function completeSession(): void
    {
        $user = auth()->user();
        abort_unless(StockOpnameService::canFinalizeOrDelete($user), 403);

        $opname = StockOpname::query()->findOrFail((int) $this->activeOpnameId);
        $completed = StockOpnameService::completeSession(
            $opname,
            $user,
            $this->applyLocationFixes,
            $this->applyConditionFixes,
        );

        $this->showCompleteModal = false;

        Notification::make()
            ->title("Stock Opname {$completed->code} Selesai")
            ->body('Hasil opname telah dikunci dan siap dicetak menjadi Berita Acara resmi.')
            ->success()
            ->send();
    }

    public function deleteSession(int $opnameId): void
    {
        $user = auth()->user();
        abort_unless(StockOpnameService::canFinalizeOrDelete($user), 403);

        $opname = StockOpname::query()->findOrFail($opnameId);
        $code = $opname->code;
        StockOpnameService::deleteSession($opname, $user);

        if ($this->activeOpnameId === $opnameId) {
            $next = StockOpname::query()->orderByDesc('started_at')->orderByDesc('id')->first();
            $this->activeOpnameId = $next?->id;
            if ($next) {
                $this->loadBulkInputs($next->id);
            }
        }

        Notification::make()
            ->title("Sesi {$code} Dihapus")
            ->success()
            ->send();
    }

    private function loadBulkInputs(int $opnameId): void
    {
        $this->bulkPhysicalQty = [];
        $this->bulkNotes = [];

        $checks = StockOpnameBulkCheck::query()
            ->where('stock_opname_id', $opnameId)
            ->get(['id', 'physical_qty', 'note']);

        foreach ($checks as $check) {
            $this->bulkPhysicalQty[$check->id] = $check->physical_qty !== null ? (string) $check->physical_qty : '';
            $this->bulkNotes[$check->id] = (string) ($check->note ?? '');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $canCreateOrPrint = StockOpnameService::canCreateOrPrint($user);
        $canFinalizeOrDelete = StockOpnameService::canFinalizeOrDelete($user);
        $locations = Location::query()->orderBy('label')->get(['id', 'label']);

        $sessions = StockOpname::query()
            ->with(['location', 'creator'])
            ->orderByRaw("CASE WHEN status = 'in_progress' THEN 0 ELSE 1 END")
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $activeOpname = $this->activeOpnameId
            ? StockOpname::query()->with(['location', 'creator', 'completer'])->find($this->activeOpnameId)
            : null;

        $items = null;
        $bulkChecks = collect();
        $bulkCount = 0;

        if ($activeOpname) {
            $bulkCount = StockOpnameBulkCheck::query()
                ->where('stock_opname_id', $activeOpname->id)
                ->count();

            if ($this->activeFilter === self::FILTER_BULK) {
                $bulkQuery = StockOpnameBulkCheck::query()
                    ->with(['bulkStock.asset', 'bulkStock.location', 'checker'])
                    ->where('stock_opname_id', $activeOpname->id)
                    ->orderBy('id');

                $search = trim($this->itemSearch);
                if ($search !== '') {
                    $like = '%'.mb_strtolower($search).'%';
                    $bulkQuery->whereHas('bulkStock', function (Builder $bq) use ($like): void {
                        $bq->whereRaw('LOWER(container_qr) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(label) LIKE ?', [$like])
                            ->orWhereHas('asset', fn (Builder $aq) => $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like]));
                    });
                }

                $bulkChecks = $bulkQuery->get();
            } else {
                $itemQuery = StockOpnameItem::query()
                    ->with(['assetItem.asset', 'expectedLocation', 'scannedLocation', 'scanner'])
                    ->where('stock_opname_id', $activeOpname->id);

                if ($this->activeFilter === self::FILTER_MISSING) {
                    $itemQuery->where('scan_result', StockOpnameItem::RESULT_MISSING);
                } elseif ($this->activeFilter === self::FILTER_MATCHED) {
                    $itemQuery->where('scan_result', StockOpnameItem::RESULT_MATCHED);
                } elseif ($this->activeFilter === self::FILTER_MISPLACED) {
                    $itemQuery->where('scan_result', StockOpnameItem::RESULT_MISPLACED);
                } elseif ($this->activeFilter === self::FILTER_DAMAGED) {
                    $itemQuery->whereNotNull('scanned_at')
                        ->whereIn('found_condition', ['rusak', 'rusak_total']);
                }

                $search = trim($this->itemSearch);
                if ($search !== '') {
                    $like = '%'.mb_strtolower($search).'%';
                    $itemQuery->whereHas('assetItem', function (Builder $iq) use ($like): void {
                        $iq->whereRaw('LOWER(nomor_seri_atau_qr) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(serial_number_pabrik, "")) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(storage_spot, "")) LIKE ?', [$like])
                            ->orWhereHas('asset', fn (Builder $aq) => $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like]));
                    });
                }

                $items = $itemQuery
                    ->orderByDesc('scanned_at')
                    ->orderBy('id')
                    ->paginate(25, ['*'], 'opnameItemsPage');
            }
        }

        return [
            'canCreateOrPrint' => $canCreateOrPrint,
            'canFinalizeOrDelete' => $canFinalizeOrDelete,
            'locations' => $locations,
            'sessions' => $sessions,
            'activeOpname' => $activeOpname,
            'items' => $items,
            'bulkChecks' => $bulkChecks,
            'bulkCount' => $bulkCount,
        ];
    }
}
