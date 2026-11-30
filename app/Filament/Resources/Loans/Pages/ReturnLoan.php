<?php

namespace App\Filament\Resources\Loans\Pages;

use App\Filament\Resources\Loans\LoanResource;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\LoanReturn;
use App\Services\LoanService;
use App\Services\SecureImageService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

class ReturnLoan extends Page
{
    use InteractsWithRecord;
    use WithFileUploads;

    protected static string $resource = LoanResource::class;

    protected string $view = 'filament.resources.loans.pages.return-loan';

    protected static ?string $title = 'Pengembalian Alat (Penuh / Parsial)';

    public string $scanInput = '';

    public string $scannedQr = '';

    public string $scanFeedback = '';

    public string $errorMessage = '';

    public string $returnedBy = '';

    public string $returnRelation = 'sendiri';

    public string $receivedBy = '';

    /** @var mixed */
    public $photo = null;

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $rows = [];

    public static function canAccess(array $parameters = []): bool
    {
        $user = auth()->user();
        if (! $user || ! $user->is_active) {
            return false;
        }

        $record = $parameters['record'] ?? null;
        if ($record instanceof Loan) {
            return $user->can('view', $record);
        }

        return true;
    }

    public function mount(int|string $record): void
    {
        /** @var Loan $loan */
        $loan = $this->resolveRecord($record);
        $loan->load([
            'items.sourceKit',
            'items.assetItem.asset',
            'items.bulkStock',
            'assetItem.asset',
            'returns.verifier',
            'member',
        ]);

        abort_unless((bool) auth()->user()?->can('view', $loan), 403);

        $this->record = $loan;

        // Self-heal tampilan jika pinjaman legacy belum punya loan_items
        if ($loan->items->isEmpty() && $loan->asset_item_id) {
            $loan->items()->create([
                'item_type' => LoanItem::TYPE_UNIT,
                'asset_item_id' => $loan->asset_item_id,
                'item_code_snapshot' => (string) ($loan->assetItem?->nomor_seri_atau_qr ?? 'UNIT-#'.$loan->asset_item_id),
                'item_name_snapshot' => (string) ($loan->assetItem?->asset?->nama_alat ?? 'Unit'),
                'qty_borrowed' => 1,
                'qty_returned' => $loan->status === Loan::STATUS_RETURNED ? 1 : 0,
                'status' => $loan->status === Loan::STATUS_RETURNED ? LoanItem::STATUS_RETURNED : LoanItem::STATUS_BORROWED,
            ]);
            $this->record = $loan->fresh(['items.sourceKit', 'items.assetItem.asset', 'items.bulkStock', 'returns.verifier', 'member']);
        }

        $user = auth()->user();
        if ($user?->isBorrower()) {
            $this->returnedBy = (string) ($user->resolvedMember()?->name ?? $user->name);
            $this->receivedBy = '';
        } else {
            $this->returnedBy = (string) $this->record->borrower_name;
            $this->receivedBy = (string) ($user?->name ?? '');
        }

        $unreturned = $this->record->items->filter(fn (LoanItem $li): bool => $li->remainingQty() > 0)->values();
        $defaultSelect = ! $this->isSelfReturn || $unreturned->count() === 1;

        foreach ($unreturned as $li) {
            $remaining = $li->remainingQty();
            $this->rows[$li->id] = [
                'loan_item_id' => $li->id,
                'item_type' => $li->item_type,
                'code' => $li->item_code_snapshot,
                'name' => $li->item_name_snapshot,
                'source_kit_code' => $li->sourceKit?->code,
                'remaining' => $remaining,
                'selected' => $defaultSelect,
                'qty' => $remaining,
                'condition' => 'baik',
                'damaged_qty' => 0,
                'notes' => '',
                'scanned' => false,
            ];
        }
    }

    public function getIsSelfReturnProperty(): bool
    {
        return (bool) auth()->user()?->isBorrower();
    }

    public function getSelectedCountProperty(): int
    {
        $count = 0;
        foreach ($this->rows as $row) {
            if (! empty($row['selected']) && (int) ($row['qty'] ?? 0) > 0) {
                $count++;
            }
        }

        return $count;
    }

    public function scanVerify(?string $override = null): void
    {
        $code = trim((string) ($override ?? $this->scanInput));
        $this->errorMessage = '';
        $this->scanFeedback = '';

        if ($code === '') {
            return;
        }

        $needle = mb_strtolower($code);
        $matched = 0;

        foreach ($this->rows as $id => $row) {
            $codeMatch = mb_strtolower((string) $row['code']) === $needle;
            $kitMatch = filled($row['source_kit_code']) && mb_strtolower((string) $row['source_kit_code']) === $needle;

            if ($codeMatch || $kitMatch) {
                $this->rows[$id]['selected'] = true;
                $this->rows[$id]['scanned'] = true;
                if ((int) ($this->rows[$id]['qty'] ?? 0) <= 0) {
                    $this->rows[$id]['qty'] = (int) $row['remaining'];
                }
                $matched++;
            }
        }

        if ($matched === 0 && filled($this->record->loan_code) && mb_strtolower((string) $this->record->loan_code) === $needle) {
            $this->scannedQr = $code;
            $this->scanFeedback = "Kode transaksi {$code} terverifikasi.";
            $this->scanInput = '';
            $this->dispatch('lk-cart-beep');

            return;
        }

        if ($matched > 0) {
            $this->scannedQr = $code;
            $this->scanFeedback = "✓ QR {$code} cocok — {$matched} item otomatis ditandai untuk dikembalikan.";
            $this->dispatch('lk-cart-beep');
        } else {
            $this->errorMessage = "QR \"{$code}\" tidak cocok dengan item yang belum dikembalikan pada transaksi {$this->record->displayCode()}.";
        }

        $this->scanInput = '';
    }

    public function selectAllRemaining(): void
    {
        foreach ($this->rows as $id => $row) {
            $this->rows[$id]['selected'] = true;
            $this->rows[$id]['qty'] = (int) $row['remaining'];
        }
    }

    public function clearSelection(): void
    {
        foreach ($this->rows as $id => $row) {
            $this->rows[$id]['selected'] = false;
        }
    }

    public function submitReturn(): void
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->can('view', $this->record), 403);

        $this->errorMessage = '';

        if ($this->photo !== null) {
            $this->validate([
                'photo' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            ], [
                'photo.image' => 'File bukti harus berupa gambar.',
                'photo.mimes' => 'Format foto harus JPG, PNG, atau WebP.',
                'photo.max' => 'Ukuran foto maksimal 20 MB.',
            ]);
        }

        if ($this->isSelfReturn && $this->photo === null) {
            $this->errorMessage = 'Pengembalian mandiri wajib mengambil foto bukti langsung dari kamera HP.';

            return;
        }

        $selectedItems = [];
        foreach ($this->rows as $row) {
            if (empty($row['selected'])) {
                continue;
            }
            $qty = $row['item_type'] === LoanItem::TYPE_UNIT
                ? 1
                : max(0, min((int) $row['remaining'], (int) ($row['qty'] ?? 0)));

            if ($qty <= 0) {
                continue;
            }

            $condition = (string) ($row['condition'] ?? 'baik');
            $damagedQty = $row['item_type'] === LoanItem::TYPE_BULK
                ? max(0, min($qty, (int) ($row['damaged_qty'] ?? 0)))
                : ($condition !== 'baik' ? 1 : 0);

            $selectedItems[] = [
                'loan_item_id' => (int) $row['loan_item_id'],
                'qty' => $qty,
                'condition' => $condition,
                'damaged_qty' => $damagedQty,
                'notes' => trim((string) ($row['notes'] ?? '')),
            ];
        }

        if ($selectedItems === []) {
            $this->errorMessage = 'Pilih minimal 1 item / jumlah yang akan dikembalikan.';

            return;
        }

        $sanitizedPhotoPath = null;
        try {
            if ($this->photo !== null) {
                $rawPath = $this->photo->store('returns/raw', 'local');
                $sanitizedPhotoPath = SecureImageService::sanitizeStoredImage($rawPath, 'local', 'returns');
            }

            $loanReturn = LoanService::submitReturn($this->record, [
                'returned_by' => $this->returnedBy,
                'return_relation' => $this->returnRelation,
                'scanned_qr' => $this->scannedQr !== '' ? $this->scannedQr : $this->scanInput,
                'photo_path' => $sanitizedPhotoPath,
                'received_by' => $this->isSelfReturn ? '' : $this->receivedBy,
                'items' => $selectedItems,
            ], $user);
        } catch (ValidationException $e) {
            $this->errorMessage = collect($e->errors())->flatten()->implode(' ');

            Notification::make()
                ->title(__('loans.return_failed_title'))
                ->body($this->errorMessage)
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        if ($loanReturn->status === LoanReturn::STATUS_PENDING_VERIFICATION) {
            Notification::make()
                ->title("Pengembalian {$this->record->displayCode()} terkirim — Menunggu Verifikasi")
                ->body('Foto bukti telah diterima. Toolman / KKK akan mengecek fisik barang lalu menyetujui pengembalian Anda.')
                ->warning()
                ->persistent()
                ->send();
        } elseif ($this->record->fresh()->status === Loan::STATUS_RETURNED) {
            Notification::make()
                ->title("Pengembalian {$this->record->displayCode()} selesai 100%")
                ->body("Seluruh barang peminjaman {$this->record->borrower_name} telah kembali & stok diperbarui.")
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title("Pengembalian parsial {$this->record->displayCode()} dicatat")
                ->body("{$loanReturn->totalItemsQty()} item telah dikembalikan. Sisa barang masih tercatat Dipinjam.")
                ->info()
                ->send();
        }

        $this->redirect(LoanResource::getUrl('index'));
    }
}
