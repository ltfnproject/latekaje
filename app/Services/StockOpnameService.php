<?php

namespace App\Services;

use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Location;
use App\Models\StockOpname;
use App\Models\StockOpnameBulkCheck;
use App\Models\StockOpnameItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockOpnameService
{
    public static function canAccess(?User $user): bool
    {
        return $user !== null
            && (bool) $user->is_active
            && in_array($user->role, ['superadmin', 'admin', 'staff', 'assistant'], true);
    }

    public static function canCreateOrPrint(?User $user): bool
    {
        return $user !== null
            && (bool) $user->is_active
            && in_array($user->role, ['superadmin', 'admin', 'staff'], true);
    }

    public static function canFinalizeOrDelete(?User $user): bool
    {
        return $user !== null
            && (bool) $user->is_active
            && in_array($user->role, ['superadmin', 'admin'], true);
    }

    /**
     * Buat sesi Stock Opname baru & snapshot unit non-afkir (+ wadah massal bila aktif) secara atomik.
     *
     * @param  array{title: string, location_id?: int|string|null, include_bulk?: bool, notes?: string|null}  $data
     */
    public static function createSession(array $data, User $actor): StockOpname
    {
        abort_unless(self::canCreateOrPrint($actor), 403);

        $title = mb_substr(trim((string) ($data['title'] ?? '')), 0, 150);
        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => 'Judul / periode Stock Opname wajib diisi.',
            ]);
        }

        $locationId = filled($data['location_id'] ?? null) ? (int) $data['location_id'] : null;
        if ($locationId !== null) {
            Location::query()->findOrFail($locationId);
        }

        $includeBulk = (bool) ($data['include_bulk'] ?? true);
        $notes = filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null;

        return DB::transaction(function () use ($title, $locationId, $includeBulk, $notes, $actor): StockOpname {
            $now = now();
            $code = self::generateNextCode();

            $opname = StockOpname::create([
                'code' => $code,
                'title' => $title,
                'location_id' => $locationId,
                'include_bulk' => $includeBulk,
                'status' => StockOpname::STATUS_IN_PROGRESS,
                'notes' => $notes,
                'created_by' => $actor->id,
                'started_at' => $now,
            ]);

            $unitQuery = AssetItem::query()
                ->where('status', '!=', AssetItem::STATUS_RETIRED)
                ->orderBy('id');

            if ($locationId !== null) {
                $unitQuery->where('location_id', $locationId);
            }

            $units = $unitQuery->get(['id', 'location_id', 'status', 'kondisi']);

            if ($units->isNotEmpty()) {
                $rows = $units->map(fn (AssetItem $unit): array => [
                    'stock_opname_id' => $opname->id,
                    'asset_item_id' => $unit->id,
                    'expected_location_id' => $unit->location_id,
                    'scanned_location_id' => null,
                    'system_status' => (string) $unit->status,
                    'system_condition' => (string) $unit->kondisi,
                    'found_condition' => null,
                    'scan_result' => StockOpnameItem::RESULT_MISSING,
                    'scanned_at' => null,
                    'scanned_by' => null,
                    'note' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                foreach (array_chunk($rows, 200) as $chunk) {
                    StockOpnameItem::query()->insert($chunk);
                }
            }

            $bulkCount = 0;
            if ($includeBulk) {
                $bulkQuery = BulkStock::query()->orderBy('id');
                if ($locationId !== null) {
                    $bulkQuery->where('location_id', $locationId);
                }

                $bulks = $bulkQuery->get(['id', 'total_qty', 'available_qty']);
                $bulkCount = $bulks->count();

                if ($bulks->isNotEmpty()) {
                    $bulkRows = $bulks->map(fn (BulkStock $bulk): array => [
                        'stock_opname_id' => $opname->id,
                        'bulk_stock_id' => $bulk->id,
                        'system_total_qty' => (int) $bulk->total_qty,
                        'system_available_qty' => (int) $bulk->available_qty,
                        'physical_qty' => null,
                        'diff_qty' => null,
                        'checked_at' => null,
                        'checked_by' => null,
                        'note' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all();

                    foreach (array_chunk($bulkRows, 200) as $chunk) {
                        StockOpnameBulkCheck::query()->insert($chunk);
                    }
                }
            }

            $opname = self::recalculateCounters($opname);
            $opname->load('location');

            ActivityLogger::log(
                'stock_opname.created',
                "Membuat sesi Stock Opname {$opname->code} ({$opname->title}) — {$opname->scopeLabel()}",
                $opname,
                [
                    'code' => $opname->code,
                    'location_id' => $opname->location_id,
                    'include_bulk' => $opname->include_bulk,
                    'total_expected' => $opname->total_expected,
                    'bulk_count' => $bulkCount,
                ],
            );

            return $opname;
        });
    }

    /**
     * Rekam hasil scan 1 kode QR/S/N pada sesi Stock Opname yang sedang berjalan.
     *
     * @return array<string, mixed>
     */
    public static function recordUnitScan(
        StockOpname $opname,
        string $rawCode,
        User $actor,
        ?string $foundCondition = null,
        ?string $note = null,
    ): array {
        abort_unless(self::canAccess($actor), 403);

        if (! $opname->isInProgress()) {
            return [
                'ok' => false,
                'status' => 'closed',
                'message' => 'Sesi Stock Opname sudah ditutup/selesai dan tidak dapat menerima scan baru.',
            ];
        }

        $trimmed = trim($rawCode);
        if ($trimmed === '') {
            return [
                'ok' => false,
                'status' => 'empty',
                'message' => 'Kode QR / S/N tidak boleh kosong.',
            ];
        }

        $needle = mb_strtolower($trimmed);
        $prefixed = str_starts_with($needle, 'tjkt-') ? $needle : 'tjkt-'.$needle;

        $item = AssetItem::query()
            ->with(['asset', 'location'])
            ->where(function ($q) use ($needle, $prefixed): void {
                $q->whereRaw('LOWER(nomor_seri_atau_qr) = ?', [$needle])
                    ->orWhereRaw('LOWER(nomor_seri_atau_qr) = ?', [$prefixed])
                    ->orWhere(function ($sn) use ($needle): void {
                        $sn->whereNotNull('serial_number_pabrik')
                            ->whereRaw('LOWER(serial_number_pabrik) = ?', [$needle]);
                    });
            })
            ->first();

        if (! $item) {
            $bulk = BulkStock::query()
                ->with(['asset', 'location'])
                ->where(function ($q) use ($needle, $prefixed): void {
                    $q->whereRaw('LOWER(container_qr) = ?', [$needle])
                        ->orWhereRaw('LOWER(container_qr) = ?', [$prefixed]);
                })
                ->first();

            if ($bulk) {
                return [
                    'ok' => true,
                    'status' => 'bulk_container',
                    'bulk_stock_id' => $bulk->id,
                    'container_qr' => $bulk->container_qr,
                    'label' => $bulk->label,
                    'message' => "QR {$bulk->container_qr} adalah Wadah Massal ({$bulk->label}). Silakan cek & isi stok fisik pada tab Wadah Massal.",
                ];
            }

            return [
                'ok' => false,
                'status' => 'not_found',
                'message' => "Kode '{$trimmed}' tidak ditemukan pada data Unit maupun Wadah Massal.",
            ];
        }

        if ($item->isRetired()) {
            return [
                'ok' => false,
                'status' => 'retired',
                'item_label' => $item->displayLabel(),
                'message' => "Unit {$item->displayLabel()} berstatus AFKIR (hapus buku) sehingga tidak masuk target Stock Opname.",
            ];
        }

        $cleanFoundCondition = ($foundCondition !== null && in_array($foundCondition, StockOpnameItem::CONDITIONS, true))
            ? $foundCondition
            : null;
        $cleanNote = $note !== null ? mb_substr(trim($note), 0, 255) : null;

        return DB::transaction(function () use ($opname, $item, $actor, $cleanFoundCondition, $cleanNote): array {
            $now = now();
            $existing = StockOpnameItem::query()
                ->where('stock_opname_id', $opname->id)
                ->where('asset_item_id', $item->id)
                ->first();

            $alreadyScanned = false;

            if ($existing) {
                $alreadyScanned = $existing->scanned_at !== null;
                $isMisplaced = $opname->location_id !== null
                    && (int) ($existing->expected_location_id ?? 0) !== (int) $opname->location_id;

                $resultType = $isMisplaced
                    ? StockOpnameItem::RESULT_MISPLACED
                    : StockOpnameItem::RESULT_MATCHED;

                $updates = [
                    'scan_result' => $resultType,
                    'scanned_location_id' => $opname->location_id ?? $item->location_id,
                    'scanned_at' => $now,
                    'scanned_by' => $actor->id,
                    'found_condition' => $cleanFoundCondition ?? $existing->found_condition ?? (string) $item->kondisi,
                ];

                if ($cleanNote !== null) {
                    $updates['note'] = $cleanNote !== '' ? $cleanNote : null;
                }

                $existing->update($updates);
                $row = $existing->fresh(['assetItem.asset', 'expectedLocation', 'scannedLocation']);
            } else {
                $isMisplaced = $opname->location_id !== null
                    && (int) ($item->location_id ?? 0) !== (int) $opname->location_id;

                $resultType = $isMisplaced
                    ? StockOpnameItem::RESULT_MISPLACED
                    : StockOpnameItem::RESULT_MATCHED;

                $row = StockOpnameItem::create([
                    'stock_opname_id' => $opname->id,
                    'asset_item_id' => $item->id,
                    'expected_location_id' => $item->location_id,
                    'scanned_location_id' => $opname->location_id ?? $item->location_id,
                    'system_status' => (string) $item->status,
                    'system_condition' => (string) $item->kondisi,
                    'found_condition' => $cleanFoundCondition ?? (string) $item->kondisi,
                    'scan_result' => $resultType,
                    'scanned_at' => $now,
                    'scanned_by' => $actor->id,
                    'note' => $cleanNote !== '' ? $cleanNote : null,
                ]);
                $row->load(['assetItem.asset', 'expectedLocation', 'scannedLocation']);
            }

            $updatedOpname = self::recalculateCounters($opname);

            $originLabel = $row->expectedLocation?->label ?? 'Belum diset';
            if ($row->scan_result === StockOpnameItem::RESULT_MISPLACED) {
                $msg = $alreadyScanned
                    ? "Scan ulang (Salah Ruangan): {$item->displayLabel()} — terdaftar di {$originLabel}."
                    : "Salah Ruangan: {$item->displayLabel()} — di sistem terdaftar di {$originLabel}.";
            } else {
                $msg = $alreadyScanned
                    ? "Sudah terscan sebelumnya (Sesuai): {$item->displayLabel()}."
                    : "Sesuai: {$item->displayLabel()} berhasil dicatat.";
            }

            return [
                'ok' => true,
                'status' => $row->scan_result,
                'already_scanned' => $alreadyScanned,
                'row' => $row,
                'item_label' => $item->displayLabel(),
                'origin_location' => $originLabel,
                'opname' => $updatedOpname,
                'message' => $msg,
            ];
        });
    }

    public static function updateItemAudit(
        StockOpnameItem $row,
        string $foundCondition,
        ?string $note,
        User $actor,
    ): StockOpnameItem {
        abort_unless(self::canAccess($actor), 403);

        $opname = $row->stockOpname()->firstOrFail();
        if (! $opname->isInProgress()) {
            throw ValidationException::withMessages([
                'status' => 'Sesi Stock Opname sudah selesai dan terkunci.',
            ]);
        }

        if (! in_array($foundCondition, StockOpnameItem::CONDITIONS, true)) {
            throw ValidationException::withMessages([
                'found_condition' => 'Kondisi temuan tidak valid.',
            ]);
        }

        return DB::transaction(function () use ($row, $opname, $foundCondition, $note, $actor): StockOpnameItem {
            $cleanNote = $note !== null ? mb_substr(trim($note), 0, 255) : null;

            $row->update([
                'found_condition' => $foundCondition,
                'note' => $cleanNote !== '' ? $cleanNote : null,
                'scanned_by' => $row->scanned_by ?? $actor->id,
            ]);

            self::recalculateCounters($opname);

            return $row->fresh();
        });
    }

    public static function recordBulkCheck(
        StockOpnameBulkCheck $check,
        int $physicalQty,
        ?string $note,
        User $actor,
    ): StockOpnameBulkCheck {
        abort_unless(self::canAccess($actor), 403);

        $opname = $check->stockOpname()->firstOrFail();
        if (! $opname->isInProgress()) {
            throw ValidationException::withMessages([
                'status' => 'Sesi Stock Opname sudah selesai dan terkunci.',
            ]);
        }

        if ($physicalQty < 0) {
            throw ValidationException::withMessages([
                'physical_qty' => 'Stok fisik tidak boleh bernilai negatif.',
            ]);
        }

        $cleanNote = $note !== null ? mb_substr(trim($note), 0, 255) : null;

        $check->update([
            'physical_qty' => $physicalQty,
            'diff_qty' => $physicalQty - (int) $check->system_total_qty,
            'checked_at' => now(),
            'checked_by' => $actor->id,
            'note' => $cleanNote !== '' ? $cleanNote : null,
        ]);

        return $check->fresh();
    }

    public static function completeSession(
        StockOpname $opname,
        User $actor,
        bool $applyLocationFixes = false,
        bool $applyConditionFixes = false,
    ): StockOpname {
        abort_unless(self::canFinalizeOrDelete($actor), 403);

        return DB::transaction(function () use ($opname, $actor, $applyLocationFixes, $applyConditionFixes): StockOpname {
            $locked = StockOpname::query()->lockForUpdate()->findOrFail($opname->id);
            if (! $locked->isInProgress()) {
                throw ValidationException::withMessages([
                    'status' => 'Sesi Stock Opname ini sudah berstatus selesai atau dibatalkan.',
                ]);
            }

            $conditionsUpdated = 0;
            $locationsUpdated = 0;

            if ($applyConditionFixes) {
                $scannedItems = StockOpnameItem::query()
                    ->with('assetItem')
                    ->where('stock_opname_id', $locked->id)
                    ->whereNotNull('scanned_at')
                    ->whereIn('found_condition', StockOpnameItem::CONDITIONS)
                    ->get();

                foreach ($scannedItems as $row) {
                    $unit = $row->assetItem;
                    if ($unit && ! $unit->isRetired() && $unit->kondisi !== $row->found_condition) {
                        AssetItem::query()
                            ->whereKey($unit->id)
                            ->update([
                                'kondisi' => $row->found_condition,
                                'updated_at' => now(),
                            ]);
                        $conditionsUpdated++;
                    }
                }
            }

            if ($applyLocationFixes && $locked->location_id !== null) {
                $misplacedRows = StockOpnameItem::query()
                    ->with('assetItem')
                    ->where('stock_opname_id', $locked->id)
                    ->where('scan_result', StockOpnameItem::RESULT_MISPLACED)
                    ->get();

                foreach ($misplacedRows as $row) {
                    $unit = $row->assetItem;
                    if ($unit && ! $unit->isRetired() && (int) $unit->location_id !== (int) $locked->location_id) {
                        AssetItem::query()
                            ->whereKey($unit->id)
                            ->update([
                                'location_id' => $locked->location_id,
                                'updated_at' => now(),
                            ]);
                        $locationsUpdated++;
                    }
                }
            }

            $locked = self::recalculateCounters($locked);

            $locked->update([
                'status' => StockOpname::STATUS_COMPLETED,
                'completed_by' => $actor->id,
                'completed_at' => now(),
            ]);

            $locked->refresh()->load('location');

            ActivityLogger::log(
                'stock_opname.completed',
                "Menyelesaikan sesi Stock Opname {$locked->code} ({$locked->title}) — Sesuai: {$locked->total_matched}, Salah Ruangan: {$locked->total_misplaced}, Belum Terscan: {$locked->total_missing}",
                $locked,
                [
                    'code' => $locked->code,
                    'location_id' => $locked->location_id,
                    'apply_location_fixes' => $applyLocationFixes,
                    'apply_condition_fixes' => $applyConditionFixes,
                    'locations_updated' => $locationsUpdated,
                    'conditions_updated' => $conditionsUpdated,
                    'total_expected' => $locked->total_expected,
                    'total_matched' => $locked->total_matched,
                    'total_misplaced' => $locked->total_misplaced,
                    'total_damaged' => $locked->total_damaged,
                    'total_missing' => $locked->total_missing,
                ],
            );

            return $locked;
        });
    }

    public static function deleteSession(StockOpname $opname, User $actor): void
    {
        abort_unless(self::canFinalizeOrDelete($actor), 403);

        $meta = [
            'id' => $opname->id,
            'code' => $opname->code,
            'title' => $opname->title,
            'status' => $opname->status,
        ];

        $code = $opname->code;
        $title = $opname->title;
        $opname->delete();

        ActivityLogger::log(
            'stock_opname.deleted',
            "Menghapus sesi Stock Opname {$code} ({$title})",
            null,
            $meta,
        );
    }

    public static function recalculateCounters(StockOpname $opname): StockOpname
    {
        $base = StockOpnameItem::query()->where('stock_opname_id', $opname->id);

        $totalExpected = (clone $base)
            ->where('scan_result', '!=', StockOpnameItem::RESULT_MISPLACED)
            ->count();
        $totalMatched = (clone $base)
            ->where('scan_result', StockOpnameItem::RESULT_MATCHED)
            ->count();
        $totalMisplaced = (clone $base)
            ->where('scan_result', StockOpnameItem::RESULT_MISPLACED)
            ->count();
        $totalMissing = (clone $base)
            ->where('scan_result', StockOpnameItem::RESULT_MISSING)
            ->count();
        $totalDamaged = (clone $base)
            ->whereNotNull('scanned_at')
            ->whereIn('found_condition', ['rusak', 'rusak_total'])
            ->count();

        $opname->update([
            'total_expected' => $totalExpected,
            'total_matched' => $totalMatched,
            'total_misplaced' => $totalMisplaced,
            'total_damaged' => $totalDamaged,
            'total_missing' => $totalMissing,
        ]);

        return $opname->fresh();
    }

    private static function generateNextCode(): string
    {
        $year = now()->format('Y');
        $prefix = "SO-{$year}-";

        $lastCode = StockOpname::query()
            ->where('code', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderByDesc('code')
            ->value('code');

        $seq = 1;
        if (is_string($lastCode) && preg_match('/^SO-\d{4}-(\d+)$/', $lastCode, $m) === 1) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%04d', $prefix, $seq);
    }
}
