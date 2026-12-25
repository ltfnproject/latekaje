<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AssetItem extends Model
{
    use HasFactory;

    public const STATUS_AVAILABLE = 'tersedia';
    public const STATUS_BORROWED = 'dipinjam';
    public const STATUS_INSTALLED = 'terpasang';
    public const STATUS_RETIRED = 'afkir';

    public const EXTRA_FIELD_MAC = 'mac_address';
    public const EXTRA_FIELD_TECHNICAL_NOTE = 'technical_note';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'purchase_price' => 'integer',
            'installed_at' => 'datetime',
            'qr_printed_at' => 'datetime',
            'qr_print_count' => 'integer',
            'extra_specs' => 'array',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function optionalSpecFields(): array
    {
        return [
            self::EXTRA_FIELD_MAC => 'MAC Address',
            self::EXTRA_FIELD_TECHNICAL_NOTE => 'Catatan Teknis Khusus Unit',
        ];
    }

    public static function normalizeMacAddress(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $clean = preg_replace('/[\s:\-\.]+/', '', $trimmed);
        if (! is_string($clean) || preg_match('/^[0-9a-fA-F]{12}$/', $clean) !== 1) {
            return null;
        }

        return strtoupper(implode(':', str_split($clean, 2)));
    }

    public function isExtraSpecsEnabled(): bool
    {
        $specs = is_array($this->extra_specs) ? $this->extra_specs : [];

        return (bool) ($specs['enabled'] ?? false);
    }

    public function isExtraSpecActive(string $field): bool
    {
        if (! $this->isExtraSpecsEnabled()) {
            return false;
        }

        $specs = is_array($this->extra_specs) ? $this->extra_specs : [];
        $activeFields = is_array($specs['active_fields'] ?? null) ? $specs['active_fields'] : [];

        return in_array($field, $activeFields, true);
    }

    /**
     * Kembalikan hanya spesifikasi opsional yang sedang aktif dan bernilai non-kosong.
     *
     * @return array<string, string>
     */
    public function activeExtraSpecs(): array
    {
        if (! $this->isExtraSpecsEnabled()) {
            return [];
        }

        $result = [];

        if ($this->isExtraSpecActive(self::EXTRA_FIELD_MAC) && filled($this->mac_address)) {
            $normalized = self::normalizeMacAddress((string) $this->mac_address);
            if ($normalized !== null) {
                $result[self::EXTRA_FIELD_MAC] = $normalized;
            }
        }

        $specs = is_array($this->extra_specs) ? $this->extra_specs : [];
        $note = trim((string) ($specs[self::EXTRA_FIELD_TECHNICAL_NOTE] ?? ''));
        if ($this->isExtraSpecActive(self::EXTRA_FIELD_TECHNICAL_NOTE) && $note !== '') {
            $result[self::EXTRA_FIELD_TECHNICAL_NOTE] = $note;
        }

        return $result;
    }

    public static function statusOptions(): array
    {
        return [
            self::STATUS_AVAILABLE => __('units.status_available'),
            self::STATUS_BORROWED => __('units.status_borrowed'),
            self::STATUS_INSTALLED => __('units.status_installed'),
            self::STATUS_RETIRED => __('units.status_retired'),
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function procurement(): BelongsTo
    {
        return $this->belongsTo(Procurement::class);
    }

    public function parentItem(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_asset_item_id');
    }

    public function installedComponents(): HasMany
    {
        return $this->hasMany(self::class, 'parent_asset_item_id');
    }

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    public function activeLoan(): HasOne
    {
        return $this->hasOne(Loan::class)->where('status', Loan::STATUS_ACTIVE);
    }

    public function loanItems(): HasMany
    {
        return $this->hasMany(LoanItem::class);
    }

    public function kitItem(): HasOne
    {
        return $this->hasOne(KitItem::class);
    }

    public function damageTickets(): HasMany
    {
        return $this->hasMany(DamageTicket::class)->latest('id');
    }

    public function deviceClient(): HasOne
    {
        return $this->hasOne(DeviceClient::class);
    }

    public function deviceUsageSessions(): HasMany
    {
        return $this->hasMany(DeviceUsageSession::class)->latest('started_at');
    }

    public function isInstalled(): bool
    {
        return $this->status === self::STATUS_INSTALLED;
    }

    public function isRetired(): bool
    {
        return $this->status === self::STATUS_RETIRED;
    }

    public function isQrPrinted(): bool
    {
        return $this->qr_printed_at !== null;
    }

    public function displayLabel(): string
    {
        $tool = $this->asset?->nama_alat ?? 'Unit';

        return "{$this->nomor_seri_atau_qr} — {$tool}";
    }

    /**
     * Pencarian server-side opsi dropdown Unit Fisik tanpa batas 500 unit.
     * Mencocokkan QR penuh, kode pendek tanpa awalan TJKT-, S/N pabrik, MAC aktif, nama alat, & spesifikasi.
     *
     * @param  (callable(Builder): mixed)|null  $scope
     * @param  (callable(self): string)|null  $labelFormatter
     * @return array<int, string>
     */
    public static function searchSelectOptions(
        string $search = '',
        ?callable $scope = null,
        ?callable $labelFormatter = null,
        int $limit = 50,
    ): array {
        $baseQuery = static::query()->with('asset');
        if ($scope !== null) {
            $scope($baseQuery);
        }

        $format = $labelFormatter ?? fn (self $item): string => $item->displayLabel();
        $raw = trim($search);

        if ($raw === '') {
            return $baseQuery
                ->orderBy('nomor_seri_atau_qr')
                ->limit($limit)
                ->get()
                ->mapWithKeys(fn (self $item): array => [$item->getKey() => $format($item)])
                ->all();
        }

        $needle = mb_strtolower($raw);
        $prefixedNeedle = str_starts_with($needle, 'tjkt-') ? $needle : 'tjkt-'.$needle;
        $like = "%{$needle}%";

        $matches = collect();

        $normalizedMac = self::normalizeMacAddress($raw);
        if ($normalizedMac !== null) {
            $macMatches = (clone $baseQuery)
                ->where('mac_address', $normalizedMac)
                ->orderBy('nomor_seri_atau_qr')
                ->limit($limit)
                ->get()
                ->filter(fn (self $item): bool => $item->isExtraSpecActive(self::EXTRA_FIELD_MAC));

            $matches = $matches->concat($macMatches);
        }

        $textMatches = (clone $baseQuery)
            ->where(function (Builder $q) use ($needle, $prefixedNeedle, $like): void {
                $q->whereRaw('LOWER(nomor_seri_atau_qr) = ?', [$needle])
                    ->orWhereRaw('LOWER(nomor_seri_atau_qr) = ?', [$prefixedNeedle])
                    ->orWhereRaw('LOWER(nomor_seri_atau_qr) LIKE ?', [$like])
                    ->orWhere(function (Builder $sn) use ($like): void {
                        $sn->whereNotNull('serial_number_pabrik')
                            ->whereRaw('LOWER(serial_number_pabrik) LIKE ?', [$like]);
                    })
                    ->orWhereHas('asset', function (Builder $aq) use ($like): void {
                        $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(spesifikasi) LIKE ?', [$like]);
                    });
            })
            ->orderBy('nomor_seri_atau_qr')
            ->limit($limit)
            ->get();

        return $matches
            ->concat($textMatches)
            ->unique(fn (self $item) => $item->getKey())
            ->take($limit)
            ->mapWithKeys(fn (self $item): array => [$item->getKey() => $format($item)])
            ->all();
    }

    /**
     * @param  (callable(self): string)|null  $labelFormatter
     */
    public static function optionLabelFor(int|string|null $id, ?callable $labelFormatter = null): ?string
    {
        if (blank($id)) {
            return null;
        }

        $item = static::query()->with('asset')->find($id);
        if (! $item) {
            return null;
        }

        $format = $labelFormatter ?? fn (self $u): string => $u->displayLabel();

        return $format($item);
    }

    /**
     * @param  array<int, int|string>  $ids
     * @param  (callable(self): string)|null  $labelFormatter
     * @return array<int|string, string>
     */
    public static function optionLabelsFor(array $ids, ?callable $labelFormatter = null): array
    {
        if ($ids === []) {
            return [];
        }

        $format = $labelFormatter ?? fn (self $u): string => $u->displayLabel();

        return static::query()
            ->with('asset')
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (self $item): array => [$item->getKey() => $format($item)])
            ->all();
    }

    protected static function booted(): void
    {
        static::saving(function (AssetItem $item): void {
            if (filled($item->mac_address)) {
                $item->mac_address = self::normalizeMacAddress((string) $item->mac_address);
            } else {
                $item->mac_address = null;
            }

            // Jangan pindahkan paksa lokasi barang yang sedang terpasang tetap (misal Exhaust Fan / PC Lab rusak sebelum dicopot)
            if (
                in_array($item->kondisi, ['rusak', 'rusak_total'], true)
                && ! in_array($item->status, [self::STATUS_INSTALLED, self::STATUS_RETIRED], true)
            ) {
                $gudang = Location::where('key', 'gudang')->first();
                if ($gudang) {
                    $item->location_id = $gudang->id;
                }
            }
        });
    }
}
