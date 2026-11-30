<?php

namespace App\Filament\Resources\Loans\Pages;

use App\Filament\Resources\Loans\LoanResource;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Group;
use App\Models\Kit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Member;
use App\Services\LoanService;
use App\Services\MemberAccountSync;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Validation\ValidationException;

class CreateLoan extends Page
{
    protected static string $resource = LoanResource::class;

    protected string $view = 'filament.resources.loans.pages.checkout-cart';

    protected static ?string $title = 'Keranjang Pinjam Alat (1 Layar)';

    // Scanner & Manual Picker
    public string $scanInput = '';

    public string $manualPick = '';

    public string $scanError = '';

    public string $scanSuccess = '';

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $cart = [];

    // Identitas Peminjam
    public ?int $memberId = null;

    public string $memberSearch = '';

    public string $borrowerName = '';

    public string $group = '';

    public string $borrowerCode = '';

    // Jenis Pinjam (Harian vs PJBL)
    public string $loanType = Loan::TYPE_DAILY;

    public string $dueAt = '';

    public string $usageLocation = '';

    public string $purpose = '';

    public static function canAccess(array $parameters = []): bool
    {
        return (bool) auth()->user()?->can('create', Loan::class);
    }

    public function mount(): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }

        if ($user->isPersonalBorrower()) {
            $member = $user->resolvedMember();
            $this->memberId = $member?->id ?? $user->member_id;
            $this->borrowerCode = (string) ($member?->code ?? $user->code ?? '');
            $this->borrowerName = (string) ($member?->name ?? $user->name);
            $this->group = (string) ($member?->group ?? '');
        }

        // Dukungan tombol cepat "Pinjam Alat Ini" dari halaman Cek Alat (Scan QR)
        $preScan = trim((string) request()->query('scan', ''));
        if ($preScan !== '') {
            $this->scanCode($preScan);
        }
    }

    public function getIsLockedBorrowerProperty(): bool
    {
        return (bool) auth()->user()?->isPersonalBorrower();
    }

    public function getCanSelectAnyMemberProperty(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if (! $user->isBorrower()) {
            return true;
        }

        return $user->isGenericKiosk() && (bool) config('latekaje.allow_generic_kiosk', false);
    }

    public function getCanAutoApproveProperty(): bool
    {
        return (bool) auth()->user()?->canApproveLoans();
    }

    public function getCartNeedsApprovalProperty(): bool
    {
        if ($this->loanType === Loan::TYPE_LONG_TERM) {
            return true;
        }

        foreach ($this->cart as $item) {
            if (! empty($item['requires_approval'])) {
                return true;
            }
        }

        return false;
    }

    public function getTotalQuantityProperty(): int
    {
        return (int) collect($this->cart)->sum(fn (array $row): int => max(1, (int) ($row['qty'] ?? 1)));
    }

    /**
     * @return array<int, array{id: int, label: string, name: string, group: string, code: ?string}>
     */
    public function getMemberOptionsProperty(): array
    {
        if (! $this->canSelectAnyMember) {
            return [];
        }

        $q = Member::query()->where('aktif', true);

        if (trim($this->memberSearch) !== '') {
            $term = '%'.trim($this->memberSearch).'%';
            $q->where(function ($w) use ($term): void {
                $w->where('name', 'like', $term)
                    ->orWhere('code', 'like', $term)
                    ->orWhere('group', 'like', $term);
            });
        }

        return $q->orderBy('name')
            ->limit(100)
            ->get()
            ->map(fn (Member $m): array => [
                'id' => $m->id,
                'label' => $m->label(),
                'name' => $m->name,
                'group' => (string) $m->group,
                'code' => $m->code,
            ])
            ->all();
    }

    /**
     * @return list<string>
     */
    public function getGroupOptionsProperty(): array
    {
        $options = Group::query()->orderBy('label')->pluck('label')->all();

        if (filled($this->group) && ! in_array($this->group, $options, true)) {
            $options[] = $this->group;
        }

        return $options;
    }

    /**
     * Pilihan manual cepat (Kit aktif, Wadah Massal tersedia, & Unit tersedia) untuk backup bila stiker rusak.
     *
     * @return array<string, array<string, string>>
     */
    public function getManualCatalogProperty(): array
    {
        $kits = Kit::query()
            ->where('is_active', true)
            ->has('items')
            ->orderBy('code')
            ->limit(60)
            ->get()
            ->mapWithKeys(fn (Kit $k): array => [
                $k->code => "📦 [{$k->code}] {$k->name} ({$k->summaryLabel()})",
            ])
            ->all();

        $bulks = BulkStock::query()
            ->where('available_qty', '>', 0)
            ->orderBy('label')
            ->limit(80)
            ->get()
            ->mapWithKeys(fn (BulkStock $b): array => [
                $b->container_qr => "🧰 [{$b->container_qr}] {$b->label} (tersedia {$b->available_qty})",
            ])
            ->all();

        $units = AssetItem::query()
            ->with('asset')
            ->where('status', AssetItem::STATUS_AVAILABLE)
            ->where('kondisi', 'baik')
            ->orderBy('nomor_seri_atau_qr')
            ->limit(120)
            ->get()
            ->mapWithKeys(fn (AssetItem $u): array => [
                $u->nomor_seri_atau_qr => "🔧 [{$u->nomor_seri_atau_qr}] ".($u->asset?->nama_alat ?? 'Unit'),
            ])
            ->all();

        return array_filter([
            'Kit Custom (1× Scan)' => $kits,
            'Wadah Pinjam Massal' => $bulks,
            'Unit Fisik Satuan (Tersedia)' => $units,
        ], fn (array $group): bool => $group !== []);
    }

    public function updatedMemberId($value): void
    {
        if (! $this->canSelectAnyMember) {
            return;
        }

        if (blank($value)) {
            $this->memberId = null;
            $this->borrowerCode = '';

            return;
        }

        $member = Member::find((int) $value);
        if ($member) {
            $this->memberId = $member->id;
            $this->borrowerName = $member->name;
            $this->group = (string) $member->group;
            $this->borrowerCode = (string) ($member->code ?? '');
        }
    }

    public function applyLastBorrower(string $name, string $group): void
    {
        if (! $this->canSelectAnyMember) {
            return;
        }

        $this->borrowerName = trim($name);
        $this->group = trim($group);
        $this->memberId = null;
        $this->borrowerCode = '';
    }

    public function borrowForSelf(): void
    {
        $user = auth()->user();
        if (! $user || ! $this->canSelectAnyMember) {
            return;
        }

        $member = $user->resolvedMember();
        $this->memberId = $member?->id;
        $this->borrowerName = (string) ($member?->name ?? $user->name);
        $this->borrowerCode = (string) ($member?->code ?? $user->code ?? '');

        if (filled($member?->group)) {
            $this->group = (string) $member->group;
        } elseif ($user->isKkk()) {
            $this->group = MemberAccountSync::defaultGroupForType(Member::TYPE_TEACHER);
        } elseif ($user->isToolman()) {
            $this->group = MemberAccountSync::defaultGroupForType(Member::TYPE_EMPLOYEE);
        } elseif ($this->group === '') {
            $this->group = MemberAccountSync::defaultGroupForType(Member::TYPE_TEACHER);
        }
    }

    public function scanCode(?string $overrideCode = null): void
    {
        $code = trim((string) ($overrideCode ?? $this->scanInput));
        $this->scanError = '';
        $this->scanSuccess = '';

        if ($code === '') {
            return;
        }

        try {
            $resolved = LoanService::resolveScanCode($code);
        } catch (ValidationException $e) {
            $this->scanError = collect($e->errors())->flatten()->implode(' ');
            $this->scanInput = '';

            return;
        }

        if ($resolved['kind'] === 'kit') {
            $addedCount = 0;
            foreach ($resolved['entries'] as $entry) {
                if ($this->appendResolvedEntry($entry)) {
                    $addedCount++;
                }
            }

            $this->scanSuccess = $addedCount > 0
                ? "Kit {$resolved['code']} ({$resolved['name']}) masuk keranjang ({$addedCount} item)."
                : "Seluruh isi Kit {$resolved['code']} sudah ada di keranjang.";
        } else {
            $entry = [
                'type' => $resolved['kind'] === 'bulk' ? LoanItem::TYPE_BULK : LoanItem::TYPE_UNIT,
                'id' => $resolved['id'],
                'code' => $resolved['code'],
                'name' => $resolved['name'],
                'qty' => 1,
                'max_qty' => $resolved['max_qty'],
                'requires_approval' => $resolved['requires_approval'],
                'location' => $resolved['location'],
                'source_kit_id' => null,
                'source_kit_code' => null,
                'source_kit_name' => null,
            ];

            $added = $this->appendResolvedEntry($entry);
            $this->scanSuccess = $added
                ? "{$resolved['code']} ({$resolved['name']}) ditambahkan ke keranjang."
                : "{$resolved['code']} sudah ada di keranjang.";
        }

        $this->scanInput = '';
        $this->manualPick = '';
        $this->dispatch('lk-cart-beep');
    }

    public function addFromManualPick(): void
    {
        if (trim($this->manualPick) === '') {
            return;
        }

        $this->scanCode($this->manualPick);
    }

    public function incrementQty(string $key): void
    {
        foreach ($this->cart as $idx => $row) {
            if ($row['key'] === $key && $row['type'] === LoanItem::TYPE_BULK) {
                $max = max(1, (int) ($row['max_qty'] ?? 1));
                $this->cart[$idx]['qty'] = min($max, (int) $row['qty'] + 1);
                break;
            }
        }
    }

    public function decrementQty(string $key): void
    {
        foreach ($this->cart as $idx => $row) {
            if ($row['key'] === $key && $row['type'] === LoanItem::TYPE_BULK) {
                $next = (int) $row['qty'] - 1;
                if ($next <= 0) {
                    unset($this->cart[$idx]);
                    $this->cart = array_values($this->cart);
                } else {
                    $this->cart[$idx]['qty'] = $next;
                }
                break;
            }
        }
    }

    public function updateQty(string $key, $value): void
    {
        $qty = max(1, (int) $value);
        foreach ($this->cart as $idx => $row) {
            if ($row['key'] === $key && $row['type'] === LoanItem::TYPE_BULK) {
                $max = max(1, (int) ($row['max_qty'] ?? 1));
                $this->cart[$idx]['qty'] = min($max, $qty);
                break;
            }
        }
    }

    public function removeItem(string $key): void
    {
        $this->cart = array_values(array_filter(
            $this->cart,
            fn (array $row): bool => $row['key'] !== $key,
        ));
    }

    public function removeKit(int $kitId): void
    {
        $this->cart = array_values(array_filter(
            $this->cart,
            fn (array $row): bool => (int) ($row['source_kit_id'] ?? 0) !== $kitId,
        ));
    }

    public function clearCart(): void
    {
        $this->cart = [];
        $this->scanError = '';
        $this->scanSuccess = '';
    }

    public function submitCheckout(): void
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->can('create', Loan::class), 403);

        $memberId = $this->memberId;
        $borrowerName = trim($this->borrowerName);
        $group = trim($this->group);
        $code = trim($this->borrowerCode);

        // Anti-impersonasi ketat di sisi server untuk peminjam
        if ($user->isBorrower()) {
            if ($user->isPersonalBorrower()) {
                $member = $user->resolvedMember();

                if (! $member || blank($member->group)) {
                    $member = MemberAccountSync::syncFromUser($user, array_filter([
                        'group' => $group !== '' ? $group : null,
                    ], fn ($v) => $v !== null));
                }

                $memberId = $member?->id ?? $user->member_id;
                $code = (string) ($member?->code ?? $user->code ?? '');
                $borrowerName = (string) ($member?->name ?? $user->name);
                $group = (string) ($member?->group ?? ($group !== '' ? $group : '-'));
            } elseif (! config('latekaje.allow_generic_kiosk', false)) {
                abort(403, 'Akun peminjam belum terhubung ke data anggota.');
            }
        } elseif ($memberId && ($member = Member::find($memberId))) {
            $code = (string) ($member->code ?? '');
            $borrowerName = $member->name;
            $group = (string) $member->group;
        }

        try {
            $loan = LoanService::checkoutCart([
                'member_id' => $memberId,
                'code' => $code !== '' ? $code : null,
                'borrower_name' => $borrowerName,
                'group' => $group,
                'loan_type' => $this->loanType,
                'due_at' => $this->loanType === Loan::TYPE_LONG_TERM ? $this->dueAt : null,
                'usage_location' => $this->usageLocation,
                'purpose' => $this->purpose,
                'items' => array_map(fn (array $row): array => [
                    'type' => $row['type'],
                    'id' => $row['id'],
                    'qty' => $row['qty'],
                    'source_kit_id' => $row['source_kit_id'] ?? null,
                ], $this->cart),
            ], $user);
        } catch (ValidationException $e) {
            $this->scanError = collect($e->errors())->flatten()->implode(' ');

            Notification::make()
                ->title('Gagal mencatat peminjaman')
                ->body($this->scanError)
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        if ($this->canSelectAnyMember && $borrowerName !== '' && $group !== '') {
            $this->dispatch('lk-save-last-borrower', name: $borrowerName, group: $group);
        }

        if ($loan->status === Loan::STATUS_PENDING_APPROVAL) {
            Notification::make()
                ->title("Pengajuan {$loan->displayCode()} — Menunggu ACC KKK / Toolman")
                ->body("Transaksi mengandung alat kritis atau pinjaman Berjangka ({$loan->items->count()} item). Alat dapat diambil setelah disetujui.")
                ->warning()
                ->persistent()
                ->send();
        } else {
            Notification::make()
                ->title("Peminjaman {$loan->displayCode()} tercatat ({$loan->items->count()} item)")
                ->body("Peminjam: {$loan->borrower_name} ({$loan->group}). Saat mengembalikan, cukup scan ulang QR alat/kit.")
                ->success()
                ->send();
        }

        $this->redirect(LoanResource::getUrl('index'));
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function appendResolvedEntry(array $entry): bool
    {
        $kitSuffix = ! empty($entry['source_kit_id']) ? ':kit'.$entry['source_kit_id'] : '';
        $key = $entry['type'].':'.$entry['id'].$kitSuffix;

        // Untuk Unit Satuan: jangan duplikat unit yang sama walaupun dari kit vs scan satuan
        if ($entry['type'] === LoanItem::TYPE_UNIT) {
            foreach ($this->cart as $existing) {
                if ($existing['type'] === LoanItem::TYPE_UNIT && (int) $existing['id'] === (int) $entry['id']) {
                    return false;
                }
            }
        } else {
            // Untuk Wadah Massal yang sama: tambah qty (maks available_qty)
            foreach ($this->cart as $idx => $existing) {
                if ($existing['key'] === $key) {
                    $max = max(1, (int) ($entry['max_qty'] ?? $existing['max_qty'] ?? 1));
                    $nextQty = min($max, (int) $existing['qty'] + max(1, (int) ($entry['qty'] ?? 1)));
                    $this->cart[$idx]['qty'] = $nextQty;
                    $this->cart[$idx]['max_qty'] = $max;

                    return true;
                }
            }
        }

        $entry['key'] = $key;
        $this->cart[] = $entry;

        return true;
    }
}
