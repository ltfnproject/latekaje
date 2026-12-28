<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockOpnameBulkCheck extends Model
{
    protected $fillable = [
        'stock_opname_id',
        'bulk_stock_id',
        'system_total_qty',
        'system_available_qty',
        'physical_qty',
        'diff_qty',
        'checked_at',
        'checked_by',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'system_total_qty' => 'integer',
            'system_available_qty' => 'integer',
            'physical_qty' => 'integer',
            'diff_qty' => 'integer',
            'checked_at' => 'datetime',
        ];
    }

    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    public function bulkStock(): BelongsTo
    {
        return $this->belongsTo(BulkStock::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
