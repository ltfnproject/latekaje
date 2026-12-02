<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Loan extends Model
{
    use HasFactory;

    public const STATUS_PENDING_APPROVAL = 'menunggu_acc';
    public const STATUS_ACTIVE = 'aktif';
    public const STATUS_PENDING_VERIFICATION = 'menunggu_verifikasi';
    public const STATUS_RETURNED = 'kembali';
    public const STATUS_REJECTED = 'ditolak';

    public const TYPE_DAILY = 'daily';
    public const TYPE_LONG_TERM = 'long_term';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tanggal_pinjam' => 'datetime',
            'tanggal_kembali' => 'datetime',
            'due_at' => 'datetime',
            'approved_at' => 'datetime',
            'verified_at' => 'datetime',
            'requires_approval' => 'boolean',
        ];
    }

    public static function statusOptions(): array
    {
        return [
            self::STATUS_PENDING_APPROVAL => 'Menunggu ACC',
            self::STATUS_ACTIVE => 'Dipinjam',
            self::STATUS_PENDING_VERIFICATION => 'Menunggu Verifikasi',
            self::STATUS_RETURNED => 'Kembali',
            self::STATUS_REJECTED => 'Ditolak',
        ];
    }

    public static function loanTypeOptions(): array
    {
        return [
            self::TYPE_DAILY => 'Harian (Praktik)',
            self::TYPE_LONG_TERM => 'Berjangka (Jangka Panjang)',
        ];
    }

    public function assetItem(): BelongsTo
    {
        return $this->belongsTo(AssetItem::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(LoanItem::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(LoanReturn::class)->latest('id');
    }

    public function pendingReturns(): HasMany
    {
        return $this->hasMany(LoanReturn::class)->where('status', LoanReturn::STATUS_PENDING_VERIFICATION);
    }

    public function damageTickets(): HasMany
    {
        return $this->hasMany(DamageTicket::class)->latest('id');
    }

    public function isPendingApproval(): bool
    {
        return $this->status === self::STATUS_PENDING_APPROVAL;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPendingVerification(): bool
    {
        return $this->status === self::STATUS_PENDING_VERIFICATION;
    }

    public function hasPendingVerification(): bool
    {
        if ($this->isPendingVerification()) {
            return true;
        }

        return $this->relationLoaded('pendingReturns')
            ? $this->pendingReturns->isNotEmpty()
            : $this->pendingReturns()->exists();
    }

    public function hasPartialReturns(): bool
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        if ($items->isEmpty()) {
            return false;
        }

        $totalBorrowed = (int) $items->sum('qty_borrowed');
        $totalReturned = (int) $items->sum('qty_returned');

        return $totalReturned > 0 && $totalReturned < $totalBorrowed;
    }

    public function returnProgressLabel(): ?string
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        if ($items->isEmpty()) {
            return null;
        }

        $totalBorrowed = (int) $items->sum('qty_borrowed');
        $totalReturned = (int) $items->sum('qty_returned');

        if ($totalReturned > 0 && $totalReturned < $totalBorrowed) {
            return "Kembali sebagian ({$totalReturned}/{$totalBorrowed})";
        }

        return null;
    }

    /**
     * Nama petugas yang mengecek/memverifikasi/menerima pengembalian.
     */
    public function returnCheckerName(): ?string
    {
        $verifierName = $this->relationLoaded('verifier')
            ? $this->verifier?->name
            : ($this->verified_by ? $this->verifier()->value('name') : null);

        if (filled($verifierName)) {
            return (string) $verifierName;
        }

        $receivedBy = trim((string) ($this->received_by ?? ''));
        if ($receivedBy !== '') {
            return $receivedBy;
        }

        $returns = $this->relationLoaded('returns')
            ? $this->returns
            : $this->returns()->with('verifier')->get();

        foreach ($returns as $ret) {
            if ($ret->status !== LoanReturn::STATUS_VERIFIED) {
                continue;
            }

            $name = $ret->relationLoaded('verifier')
                ? $ret->verifier?->name
                : ($ret->verified_by ? $ret->verifier()->value('name') : null);

            if (filled($name)) {
                return (string) $name;
            }
        }

        return null;
    }

    public function isLongTerm(): bool
    {
        return ($this->loan_type ?? self::TYPE_DAILY) === self::TYPE_LONG_TERM;
    }

    public function isOverdue(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->due_at !== null
            && $this->due_at->isPast();
    }

    public function displayCode(): string
    {
        return filled($this->loan_code) ? (string) $this->loan_code : ('#'.$this->id);
    }

    public function statusLabel(): string
    {
        return self::statusOptions()[$this->status] ?? (string) $this->status;
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING_APPROVAL => 'info',
            self::STATUS_ACTIVE => $this->isOverdue() ? 'danger' : 'warning',
            self::STATUS_PENDING_VERIFICATION => 'primary',
            self::STATUS_RETURNED => 'success',
            self::STATUS_REJECTED => 'danger',
            default => 'gray',
        };
    }

    public function loanTypeLabel(): string
    {
        return $this->isLongTerm() ? 'Berjangka' : 'Harian';
    }

    public function itemsSummary(): string
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        if ($items->isEmpty()) {
            if ($this->assetItem) {
                return trim(($this->assetItem->nomor_seri_atau_qr ?? '').' · '.($this->assetItem->asset?->nama_alat ?? ''));
            }

            return __('loans.unit_deleted');
        }

        if ($items->count() === 1) {
            /** @var LoanItem $only */
            $only = $items->first();
            $prefix = $only->isBulk() ? "{$only->qty_borrowed}× " : '';

            return trim("{$prefix}{$only->item_name_snapshot}");
        }

        $unitCount = $items->where('item_type', LoanItem::TYPE_UNIT)->count();
        $bulkQty = (int) $items->where('item_type', LoanItem::TYPE_BULK)->sum('qty_borrowed');
        $parts = [];
        if ($unitCount > 0) {
            $parts[] = "{$unitCount} unit";
        }
        if ($bulkQty > 0) {
            $parts[] = "{$bulkQty} massal";
        }

        $first = $items->first();

        return ($first ? $first->item_name_snapshot.' (+'.($items->count() - 1).' lainnya)' : implode(' · ', $parts));
    }

    public function primaryCodeLabel(): string
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        if ($items->count() === 1) {
            /** @var LoanItem $only */
            $only = $items->first();

            return $only->isBulk()
                ? "{$only->item_code_snapshot} ({$only->qty_borrowed}×)"
                : $only->item_code_snapshot;
        }

        if ($items->count() > 1) {
            return $this->displayCode().' · '.$items->count().' item';
        }

        return $this->assetItem?->nomor_seri_atau_qr ?? $this->displayCode();
    }

    public function getNamaAlatAttribute(): string
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        if ($items->isNotEmpty()) {
            return $this->itemsSummary();
        }

        return $this->assetItem?->asset?->nama_alat ?? '(unit dihapus)';
    }

    public function getLamaHariAttribute(): string
    {
        return self::formatDuration($this->tanggal_pinjam, $this->tanggal_kembali);
    }

    /**
     * Format durasi peminjaman: Bulan, Hari, Jam, Menit.
     * - Sembunyikan bulan jika < 1 bulan
     * - Sembunyikan hari jika < 1 hari
     * - Sembunyikan jam jika < 1 jam
     */
    public static function formatDuration(mixed $start, mixed $end = null): string
    {
        if (! $start) {
            return '-';
        }

        $from = \Illuminate\Support\Carbon::parse($start);
        $to = $end ? \Illuminate\Support\Carbon::parse($end) : \Illuminate\Support\Carbon::now();

        if ($to->lessThanOrEqualTo($from)) {
            return __('dashboard.duration_minutes', ['count' => 0]);
        }

        $diff = $from->diff($to);
        $months = ($diff->y * 12) + $diff->m;
        $days = $diff->d;
        $hours = $diff->h;
        $minutes = $diff->i;

        $parts = [];

        if ($months > 0) {
            $parts[] = __('dashboard.duration_months', ['count' => $months]);
        }

        if ($days > 0) {
            $parts[] = __('dashboard.duration_days', ['count' => $days]);
        }

        if ($hours > 0) {
            $parts[] = __('dashboard.duration_hours', ['count' => $hours]);
        }

        if ($minutes > 0 || $parts === []) {
            $parts[] = __('dashboard.duration_minutes', ['count' => $minutes]);
        }

        return implode(' ', $parts);
    }

    protected static function booted(): void
    {
        static::created(function (Loan $loan): void {
            if ($loan->status === self::STATUS_ACTIVE && $loan->asset_item_id) {
                $loan->assetItem()->update(['status' => AssetItem::STATUS_BORROWED]);
            }
        });
    }
}
