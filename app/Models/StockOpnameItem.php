<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockOpnameItem extends Model
{
    public const RESULT_MISSING = 'missing';
    public const RESULT_MATCHED = 'matched';
    public const RESULT_MISPLACED = 'misplaced';

    /** @var array<int, string> */
    public const CONDITIONS = ['baik', 'rusak', 'rusak_total'];

    protected $fillable = [
        'stock_opname_id',
        'asset_item_id',
        'expected_location_id',
        'scanned_location_id',
        'system_status',
        'system_condition',
        'found_condition',
        'scan_result',
        'scanned_at',
        'scanned_by',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
        ];
    }

    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    public function assetItem(): BelongsTo
    {
        return $this->belongsTo(AssetItem::class);
    }

    public function expectedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'expected_location_id');
    }

    public function scannedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'scanned_location_id');
    }

    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }

    public function resultLabel(): string
    {
        return match ($this->scan_result) {
            self::RESULT_MATCHED => 'Sesuai',
            self::RESULT_MISPLACED => 'Salah Ruangan',
            self::RESULT_MISSING => 'Belum Terscan',
            default => ucfirst((string) $this->scan_result),
        };
    }

    public static function conditionLabel(?string $condition): string
    {
        return match ($condition) {
            'baik' => 'Baik',
            'rusak' => 'Rusak',
            'rusak_total' => 'Rusak Total',
            default => '-',
        };
    }
}
