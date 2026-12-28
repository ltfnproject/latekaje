<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOpname extends Model
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'code',
        'title',
        'location_id',
        'include_bulk',
        'status',
        'notes',
        'created_by',
        'completed_by',
        'started_at',
        'completed_at',
        'total_expected',
        'total_matched',
        'total_misplaced',
        'total_damaged',
        'total_missing',
    ];

    protected function casts(): array
    {
        return [
            'include_bulk' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'total_expected' => 'integer',
            'total_matched' => 'integer',
            'total_misplaced' => 'integer',
            'total_damaged' => 'integer',
            'total_missing' => 'integer',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function bulkChecks(): HasMany
    {
        return $this->hasMany(StockOpnameBulkCheck::class);
    }

    public function isInProgress(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_IN_PROGRESS => 'Sedang Berjalan',
            self::STATUS_COMPLETED => 'Selesai',
            self::STATUS_CANCELLED => 'Dibatalkan',
            default => ucfirst((string) $this->status),
        };
    }

    public function scopeLabel(): string
    {
        return $this->location?->label ?? 'Semua Ruangan TJKT';
    }
}
