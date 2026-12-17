<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\ConsumableTransaction;
use App\Models\KitItem;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Models\Procurement;
use App\Models\ProcurementItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProcurementService
{
    /**
     * Sanitize any newly uploaded raw photos on private disk into `procurements/YYYY/MM/<uuid>.jpg`.
     *
     * @param  array<int, string>|null  $paths
     * @return list<string>
     */
    public static function sanitizePhotos(?array $paths): array
    {
        if (! is_array($paths) || $paths === []) {
            return [];
        }

        $clean = [];

        foreach ($paths as $path) {
            if (! is_string($path) || trim($path) === '') {
                continue;
            }

            $path = trim($path);

            // Sudah melewati sanitasi sebelumnya (berada di procurements/YYYY/MM/...)
            if (preg_match('#^procurements/\d{4}/\d{2}/[a-f0-9-]+\.jpg$#i', $path)) {
                $clean[] = $path;
                continue;
            }

            $clean[] = SecureImageService::sanitizeStoredImage($path, 'local', 'procurements');
        }

        return $clean;
    }

    /**
     * Generate seluruh Unit Fisik (serialized), tambah stok Wadah Massal (bulk_returnable),
     * & tambah stok Bahan Habis Pakai (consumables) secara atomik dari satu batch Barang Masuk.
     *
     * @return array{units_created: int, bulk_added: int, consumables_added: int}
     *
     * @throws ValidationException
     */
    public static function generateInventory(Procurement $procurement): array
    {
        return DB::transaction(function () use ($procurement): array {
            /** @var Procurement $locked */
            $locked = Procurement::lockForUpdate()
                ->with(['items.asset.category', 'consumableItems.consumable', 'fundingSource'])
                ->findOrFail($procurement->getKey());

            if ($locked->isGenerated()) {
                throw ValidationException::withMessages([
                    'generated_at' => 'Unit / stok untuk batch barang masuk ini sudah pernah digenerate.',
                ]);
            }

            if ($locked->items->isEmpty() && $locked->consumableItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Tambahkan minimal 1 baris Aset atau Bahan Habis Pakai sebelum menyimpan batch.',
                ]);
            }

            $unitsCreated = 0;
            $bulkAdded = 0;
            $consumablesAdded = 0;

            foreach ($locked->items as $line) {
                $asset = $line->asset;
                if (! $asset) {
                    continue;
                }

                $qty = max(1, (int) $line->quantity);

                if ($asset->isBulkReturnable()) {
                    $spot = filled($line->storage_spot) ? trim((string) $line->storage_spot) : null;

                    $bulk = BulkStock::query()
                        ->where('asset_id', $asset->id)
                        ->where('location_id', $line->location_id)
                        ->where(function ($q) use ($spot): void {
                            if ($spot === null) {
                                $q->whereNull('storage_spot');
                            } else {
                                $q->where('storage_spot', $spot);
                            }
                        })
                        ->lockForUpdate()
                        ->first();

                    if (! $bulk) {
                        $bulk = BulkStock::create([
                            'asset_id' => $asset->id,
                            'location_id' => $line->location_id,
                            'storage_spot' => $spot,
                            'container_qr' => AssetCodeGenerator::nextUnitQr($asset),
                            'label' => trim($asset->nama_alat.($spot ? " ({$spot})" : '')),
                            'total_qty' => 0,
                            'available_qty' => 0,
                            'borrowed_qty' => 0,
                            'damaged_qty' => 0,
                        ]);
                    }

                    $isDamaged = in_array($line->initial_condition, ['rusak', 'rusak_total'], true);

                    $bulk->increment('total_qty', $qty);
                    if ($isDamaged) {
                        $bulk->increment('damaged_qty', $qty);
                    } else {
                        $bulk->increment('available_qty', $qty);
                    }

                    $bulkAdded += $qty;
                } else {
                    $factorySerials = collect(preg_split('/\r\n|\r|\n/', (string) ($line->serial_numbers_text ?? '')))
                        ->map(fn ($s) => trim((string) $s))
                        ->filter()
                        ->values()
                        ->all();

                    $units = AssetItemService::bulkCreate(
                        asset: $asset,
                        qty: $qty,
                        locationId: (int) $line->location_id,
                        kondisi: (string) ($line->initial_condition ?: 'baik'),
                        status: (string) ($line->initial_status ?: AssetItem::STATUS_AVAILABLE),
                        serials: [],
                        storageSpot: $line->storage_spot,
                        procurementId: $locked->id,
                        purchasePrice: $line->unit_price,
                        factorySerials: $factorySerials,
                    );

                    $unitsCreated += $units->count();
                }
            }

            foreach ($locked->consumableItems as $cLine) {
                $consumable = $cLine->consumable;
                if (! $consumable) {
                    continue;
                }

                $qty = max(1, (int) $cLine->quantity);

                ConsumableService::recordTransaction(
                    $consumable,
                    ConsumableTransaction::TYPE_IN,
                    $qty,
                    [
                        'procurement_id' => $locked->id,
                        'funding_source_id' => $locked->funding_source_id,
                        'unit_price' => $cLine->unit_price,
                        'purpose' => trim("Barang Masuk {$locked->batch_code}".(filled($cLine->notes) ? " — {$cLine->notes}" : '')),
                    ],
                );

                $consumablesAdded += $qty;
            }

            $locked->update(['generated_at' => now()]);

            ActivityLogger::log(
                'procurement.generated',
                "Generate inventaris batch {$locked->batch_code} ({$unitsCreated} unit satuan, {$bulkAdded} stok massal, {$consumablesAdded} stok BHP)",
                $locked,
                [
                    'batch_code' => $locked->batch_code,
                    'entry_type' => $locked->entry_type,
                    'funding_source' => $locked->fundingSource?->name,
                    'units_created' => $unitsCreated,
                    'bulk_added' => $bulkAdded,
                    'consumables_added' => $consumablesAdded,
                ],
            );

            return [
                'units_created' => $unitsCreated,
                'bulk_added' => $bulkAdded,
                'consumables_added' => $consumablesAdded,
            ];
        });
    }

    /**
     * Ambil snapshot rincian Aset & BHP sebelum form edit disimpan agar perubahan dapat disinkronkan secara atomik.
     *
     * @return array{items: list<array<string, mixed>>, consumables: list<array<string, mixed>>}
     */
    public static function captureSnapshot(Procurement $procurement): array
    {
        $fresh = Procurement::with(['items.asset', 'consumableItems'])->findOrFail($procurement->getKey());

        return [
            'items' => $fresh->items->map(fn ($line): array => [
                'asset_id' => (int) $line->asset_id,
                'is_bulk' => (bool) ($line->asset?->isBulkReturnable() ?? false),
                'location_id' => (int) $line->location_id,
                'storage_spot' => filled($line->storage_spot) ? trim((string) $line->storage_spot) : null,
                'quantity' => max(1, (int) $line->quantity),
                'unit_price' => $line->unit_price,
                'initial_condition' => (string) ($line->initial_condition ?: 'baik'),
                'initial_status' => (string) ($line->initial_status ?: AssetItem::STATUS_AVAILABLE),
                'serial_numbers_text' => (string) ($line->serial_numbers_text ?? ''),
            ])->values()->all(),
            'consumables' => $fresh->consumableItems->map(fn ($line): array => [
                'consumable_id' => (int) $line->consumable_id,
                'quantity' => max(1, (int) $line->quantity),
                'unit_price' => $line->unit_price,
                'notes' => (string) ($line->notes ?? ''),
            ])->values()->all(),
        ];
    }

    /**
     * Sinkronisasi cerdas pasca-edit batch yang sudah digenerate (khusus KKK & Super Admin):
     * - Harga, lokasi, rak, kondisi, & SN pabrik diperbarui langsung pada unit eksisting TANPA mengubah QR lama.
     * - Penambahan qty/baris membuat unit/stok baru; pengurangan qty/hapus baris divalidasi aman (anti-hapus unit dipinjam/Kit).
     *
     * @param  array{items: list<array<string, mixed>>, consumables: list<array<string, mixed>>}  $previousSnapshot
     * @return array{units_updated: int, units_created: int, units_deleted: int, bulk_delta: int, consumables_delta: int}
     *
     * @throws ValidationException
     */
    public static function syncGeneratedInventory(Procurement $procurement, array $previousSnapshot): array
    {
        return DB::transaction(function () use ($procurement, $previousSnapshot): array {
            /** @var Procurement $locked */
            $locked = Procurement::lockForUpdate()
                ->with(['items.asset.category', 'consumableItems.consumable', 'fundingSource'])
                ->findOrFail($procurement->getKey());

            if (! $locked->isGenerated()) {
                return [
                    'units_updated' => 0,
                    'units_created' => 0,
                    'units_deleted' => 0,
                    'bulk_delta' => 0,
                    'consumables_delta' => 0,
                ];
            }

            if ($locked->items->isEmpty() && $locked->consumableItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Batch barang masuk wajib memiliki minimal 1 baris Aset atau Bahan Habis Pakai.',
                ]);
            }

            $unitsUpdated = 0;
            $unitsCreated = 0;
            $unitsDeleted = 0;
            $bulkDelta = 0;
            $consumablesDelta = 0;

            // 1. Sinkronisasi Aset Satuan (Serialized) per asset_id — menjaga kode QR lama tetap utuh
            // Sertakan seluruh asset_id yang sudah memiliki AssetItem pada batch ini agar unit yatim / aset
            // yang berubah mode tetap ikut dibersihkan saat barisnya dihapus dari batch.
            $oldSerializedIds = collect($previousSnapshot['items'] ?? [])
                ->filter(fn (array $row): bool => empty($row['is_bulk']))
                ->pluck('asset_id')
                ->map(fn ($id): int => (int) $id);

            $newSerializedIds = $locked->items
                ->filter(fn ($line): bool => $line->asset !== null && ! $line->asset->isBulkReturnable())
                ->pluck('asset_id')
                ->map(fn ($id): int => (int) $id);

            $existingUnitAssetIds = AssetItem::query()
                ->where('procurement_id', $locked->id)
                ->distinct()
                ->pluck('asset_id')
                ->map(fn ($id): int => (int) $id);

            $allSerializedAssetIds = $oldSerializedIds
                ->merge($newSerializedIds)
                ->merge($existingUnitAssetIds)
                ->unique()
                ->values();

            foreach ($allSerializedAssetIds as $assetId) {
                $asset = Asset::with('category')->find($assetId);
                $existingUnits = AssetItem::query()
                    ->where('procurement_id', $locked->id)
                    ->where('asset_id', $assetId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $oldSlots = [];
                foreach (collect($previousSnapshot['items'] ?? [])
                    ->where('asset_id', $assetId)
                    ->filter(fn (array $row): bool => empty($row['is_bulk'])) as $oldLine) {
                    $oldQty = max(1, (int) ($oldLine['quantity'] ?? 1));
                    $oldFactorySerials = collect(preg_split('/\r\n|\r|\n/', (string) ($oldLine['serial_numbers_text'] ?? '')))
                        ->map(fn ($s) => trim((string) $s))
                        ->filter()
                        ->values()
                        ->all();

                    for ($idx = 0; $idx < $oldQty; $idx++) {
                        $oldSlots[] = [
                            'location_id' => (int) ($oldLine['location_id'] ?? 0),
                            'storage_spot' => filled($oldLine['storage_spot'] ?? null) ? trim((string) $oldLine['storage_spot']) : null,
                            'kondisi' => (string) (($oldLine['initial_condition'] ?? '') ?: 'baik'),
                            'status' => (string) (($oldLine['initial_status'] ?? '') ?: AssetItem::STATUS_AVAILABLE),
                            'purchase_price' => $oldLine['unit_price'] ?? null,
                            'factory_sn' => $oldFactorySerials[$idx] ?? null,
                        ];
                    }
                }

                $targetSlots = [];
                foreach ($locked->items
                    ->where('asset_id', $assetId)
                    ->filter(fn ($line): bool => $line->asset !== null && ! $line->asset->isBulkReturnable()) as $line) {
                    $qty = max(1, (int) $line->quantity);
                    $factorySerials = collect(preg_split('/\r\n|\r|\n/', (string) ($line->serial_numbers_text ?? '')))
                        ->map(fn ($s) => trim((string) $s))
                        ->filter()
                        ->values()
                        ->all();

                    for ($idx = 0; $idx < $qty; $idx++) {
                        $targetSlots[] = [
                            'location_id' => (int) $line->location_id,
                            'storage_spot' => filled($line->storage_spot) ? trim((string) $line->storage_spot) : null,
                            'kondisi' => (string) ($line->initial_condition ?: 'baik'),
                            'status' => (string) ($line->initial_status ?: AssetItem::STATUS_AVAILABLE),
                            'purchase_price' => $line->unit_price,
                            'factory_sn' => $factorySerials[$idx] ?? null,
                        ];
                    }
                }

                $existingCount = $existingUnits->count();
                $targetCount = count($targetSlots);
                $overlap = min($existingCount, $targetCount);

                // 1a. Perbarui unit eksisting tanpa menyentuh kode QR (field-level diff agar mutasi/tiket kerusakan & harga KKK tidak tertimpa)
                for ($i = 0; $i < $overlap; $i++) {
                    /** @var AssetItem $unit */
                    $unit = $existingUnits[$i];
                    $slot = $targetSlots[$i];
                    $oldSlot = $oldSlots[$i] ?? null;

                    if ($oldSlot === null || $slot['purchase_price'] !== $oldSlot['purchase_price']) {
                        $unit->purchase_price = $slot['purchase_price'];
                    }

                    if ($slot['factory_sn'] !== null) {
                        $unit->serial_number_pabrik = $slot['factory_sn'];
                    } elseif (($oldSlot['factory_sn'] ?? null) !== null) {
                        $unit->serial_number_pabrik = null;
                    }

                    // Lindungi lokasi & status unit yang sedang dipinjam atau sudah afkir,
                    // dan hanya perbarui kolom yang benar-benar berubah di batch.
                    if (! in_array($unit->status, [AssetItem::STATUS_BORROWED, AssetItem::STATUS_RETIRED], true)) {
                        if ($oldSlot === null || $slot['location_id'] !== $oldSlot['location_id']) {
                            $unit->location_id = $slot['location_id'];
                        }
                        if ($oldSlot === null || $slot['storage_spot'] !== $oldSlot['storage_spot']) {
                            $unit->storage_spot = $slot['storage_spot'];
                        }
                        if ($oldSlot === null || $slot['kondisi'] !== $oldSlot['kondisi']) {
                            $unit->kondisi = $slot['kondisi'];
                        }
                        if ($oldSlot === null || $slot['status'] !== $oldSlot['status']) {
                            $unit->status = $slot['status'];
                        }
                    }

                    if ($unit->isDirty()) {
                        $unit->save();
                        $unitsUpdated++;
                    }
                }

                // 1b. Buat unit tambahan bila jumlah bertambah atau baris aset baru ditambahkan
                if ($targetCount > $existingCount && $asset !== null) {
                    for ($i = $existingCount; $i < $targetCount; $i++) {
                        $slot = $targetSlots[$i];
                        $created = AssetItemService::bulkCreate(
                            asset: $asset,
                            qty: 1,
                            locationId: $slot['location_id'],
                            kondisi: $slot['kondisi'],
                            status: $slot['status'],
                            serials: [],
                            storageSpot: $slot['storage_spot'],
                            procurementId: $locked->id,
                            purchasePrice: $slot['purchase_price'],
                            factorySerials: $slot['factory_sn'] !== null ? [$slot['factory_sn']] : [],
                        );
                        $unitsCreated += $created->count();
                    }
                }

                // 1c. Hapus unit berlebih dari urutan terbaru bila jumlah dikurangi / baris dihapus (dengan guard ketat)
                if ($targetCount < $existingCount) {
                    $toRemove = $existingCount - $targetCount;
                    $unitIds = $existingUnits->pluck('id')->all();

                    $activeLoanIds = Loan::query()
                        ->whereIn('asset_item_id', $unitIds)
                        ->whereIn('status', ['aktif', 'menunggu_acc', 'menunggu_verifikasi'])
                        ->pluck('asset_item_id')
                        ->all();

                    $activeLoanItemIds = LoanItem::query()
                        ->whereIn('asset_item_id', $unitIds)
                        ->whereHas('loan', fn ($q) => $q->whereIn('status', ['aktif', 'menunggu_acc', 'menunggu_verifikasi']))
                        ->pluck('asset_item_id')
                        ->all();

                    $kitUnitIds = KitItem::query()
                        ->whereIn('asset_item_id', $unitIds)
                        ->pluck('asset_item_id')
                        ->all();

                    $parentWithExternalChildIds = AssetItem::query()
                        ->whereIn('parent_asset_item_id', $unitIds)
                        ->whereNotIn('id', $unitIds)
                        ->pluck('parent_asset_item_id')
                        ->all();

                    $protectedIds = array_unique(array_merge(
                        $activeLoanIds,
                        $activeLoanItemIds,
                        $kitUnitIds,
                        $parentWithExternalChildIds,
                    ));

                    $removable = $existingUnits
                        ->reverse()
                        ->filter(fn (AssetItem $u): bool => $u->status !== AssetItem::STATUS_BORROWED
                            && ! in_array($u->id, $protectedIds, true))
                        ->values();

                    if ($removable->count() < $toRemove) {
                        $assetName = $asset?->nama_alat ?? "Aset #{$assetId}";
                        throw ValidationException::withMessages([
                            'items' => "Tidak dapat mengurangi jumlah '{$assetName}' dari {$existingCount} menjadi {$targetCount} karena sebagian unit sedang dipinjam, tergabung dalam Kit Custom, atau terpasang komponen eksternal.",
                        ]);
                    }

                    $deleteIds = $removable->take($toRemove)->pluck('id')->all();
                    AssetItem::whereIn('parent_asset_item_id', $deleteIds)->update(['parent_asset_item_id' => null]);
                    $unitsDeleted += AssetItem::whereIn('id', $deleteIds)->delete();
                }
            }

            // 2. Sinkronisasi Wadah Pinjam Massal (bulk_stocks) berdasarkan selisih qty per bucket
            $oldBulkMap = [];
            foreach (($previousSnapshot['items'] ?? []) as $row) {
                if (empty($row['is_bulk'])) {
                    continue;
                }
                $isDamaged = in_array((string) ($row['initial_condition'] ?? 'baik'), ['rusak', 'rusak_total'], true);
                $spot = filled($row['storage_spot'] ?? null) ? trim((string) $row['storage_spot']) : null;
                $key = "{$row['asset_id']}|{$row['location_id']}|".($spot ?? '').'|'.($isDamaged ? '1' : '0');
                $oldBulkMap[$key] = [
                    'asset_id' => (int) $row['asset_id'],
                    'location_id' => (int) $row['location_id'],
                    'storage_spot' => $spot,
                    'is_damaged' => $isDamaged,
                    'qty' => ($oldBulkMap[$key]['qty'] ?? 0) + max(1, (int) $row['quantity']),
                ];
            }

            $newBulkMap = [];
            foreach ($locked->items as $line) {
                $asset = $line->asset;
                if (! $asset || ! $asset->isBulkReturnable()) {
                    continue;
                }
                $isDamaged = in_array((string) ($line->initial_condition ?: 'baik'), ['rusak', 'rusak_total'], true);
                $spot = filled($line->storage_spot) ? trim((string) $line->storage_spot) : null;
                $key = "{$asset->id}|{$line->location_id}|".($spot ?? '').'|'.($isDamaged ? '1' : '0');
                $newBulkMap[$key] = [
                    'asset_id' => (int) $asset->id,
                    'location_id' => (int) $line->location_id,
                    'storage_spot' => $spot,
                    'is_damaged' => $isDamaged,
                    'qty' => ($newBulkMap[$key]['qty'] ?? 0) + max(1, (int) $line->quantity),
                ];
            }

            $allBulkKeys = array_unique(array_merge(array_keys($oldBulkMap), array_keys($newBulkMap)));
            foreach ($allBulkKeys as $key) {
                $meta = $newBulkMap[$key] ?? $oldBulkMap[$key];
                $delta = (int) ($newBulkMap[$key]['qty'] ?? 0) - (int) ($oldBulkMap[$key]['qty'] ?? 0);
                if ($delta === 0) {
                    continue;
                }

                $asset = Asset::with('category')->find($meta['asset_id']);
                $spot = $meta['storage_spot'];

                $bulk = BulkStock::query()
                    ->where('asset_id', $meta['asset_id'])
                    ->where('location_id', $meta['location_id'])
                    ->where(function ($q) use ($spot): void {
                        if ($spot === null) {
                            $q->whereNull('storage_spot');
                        } else {
                            $q->where('storage_spot', $spot);
                        }
                    })
                    ->lockForUpdate()
                    ->first();

                if ($delta > 0) {
                    if (! $bulk && $asset) {
                        $bulk = BulkStock::create([
                            'asset_id' => $asset->id,
                            'location_id' => $meta['location_id'],
                            'storage_spot' => $spot,
                            'container_qr' => AssetCodeGenerator::nextUnitQr($asset),
                            'label' => trim($asset->nama_alat.($spot ? " ({$spot})" : '')),
                            'total_qty' => 0,
                            'available_qty' => 0,
                            'borrowed_qty' => 0,
                            'damaged_qty' => 0,
                        ]);
                    }

                    if ($bulk) {
                        $bulk->increment('total_qty', $delta);
                        if ($meta['is_damaged']) {
                            $bulk->increment('damaged_qty', $delta);
                        } else {
                            $bulk->increment('available_qty', $delta);
                        }
                    }
                } else {
                    $reduce = abs($delta);

                    // Fallback bila lokasi / titik simpan wadah massal pernah diubah langsung di menu Wadah Pinjam Massal
                    if (! $bulk) {
                        $byLocation = BulkStock::query()
                            ->where('asset_id', $meta['asset_id'])
                            ->where('location_id', $meta['location_id'])
                            ->lockForUpdate()
                            ->get();

                        if ($byLocation->count() === 1) {
                            $bulk = $byLocation->first();
                        } else {
                            $byAsset = BulkStock::query()
                                ->where('asset_id', $meta['asset_id'])
                                ->lockForUpdate()
                                ->get();
                            if ($byAsset->count() === 1) {
                                $bulk = $byAsset->first();
                            }
                        }
                    }

                    if ($bulk) {
                        $freeQty = max(0, (int) $bulk->total_qty - (int) $bulk->borrowed_qty);
                        if ($freeQty < $reduce) {
                            throw ValidationException::withMessages([
                                'items' => "Stok bebas wadah {$bulk->label} ({$freeQty}) tidak mencukupi untuk dikurangi {$reduce} karena sebagian sedang dipinjam.",
                            ]);
                        }

                        $newTotal = max(0, (int) $bulk->total_qty - $reduce);
                        $newAvail = (int) $bulk->available_qty;
                        $newDamaged = (int) $bulk->damaged_qty;

                        if ($meta['is_damaged']) {
                            $takeDamaged = min($newDamaged, $reduce);
                            $newDamaged -= $takeDamaged;
                            $newAvail = max(0, $newAvail - ($reduce - $takeDamaged));
                        } else {
                            $takeAvail = min($newAvail, $reduce);
                            $newAvail -= $takeAvail;
                            $newDamaged = max(0, $newDamaged - ($reduce - $takeAvail));
                        }

                        if ($newTotal === 0 && (int) $bulk->borrowed_qty === 0 && $newAvail === 0 && $newDamaged === 0) {
                            $bulk->delete();
                        } else {
                            $bulk->update([
                                'total_qty' => $newTotal,
                                'available_qty' => $newAvail,
                                'damaged_qty' => $newDamaged,
                            ]);
                        }
                    }
                }

                $bulkDelta += $delta;
            }

            // 3. Sinkronisasi Bahan Habis Pakai (consumables & consumable_transactions)
            $existingTxs = ConsumableTransaction::query()
                ->where('procurement_id', $locked->id)
                ->where('type', ConsumableTransaction::TYPE_IN)
                ->lockForUpdate()
                ->get();

            $oldBhpById = [];
            foreach ($existingTxs as $tx) {
                $cid = (int) $tx->consumable_id;
                $oldBhpById[$cid] = ($oldBhpById[$cid] ?? 0) + (int) $tx->quantity;
            }

            $newBhpById = [];
            foreach ($locked->consumableItems as $cLine) {
                $cid = (int) $cLine->consumable_id;
                $newBhpById[$cid] = ($newBhpById[$cid] ?? 0) + max(1, (int) $cLine->quantity);
            }

            $allConsumableIds = array_unique(array_merge(array_keys($oldBhpById), array_keys($newBhpById)));
            $consumableAdjustments = [];

            foreach ($allConsumableIds as $cid) {
                $oldQty = (int) ($oldBhpById[$cid] ?? 0);
                $newQty = (int) ($newBhpById[$cid] ?? 0);
                $delta = $newQty - $oldQty;

                /** @var Consumable|null $consumable */
                $consumable = Consumable::lockForUpdate()->find($cid);
                if (! $consumable) {
                    continue;
                }

                if ($delta < 0 && (int) $consumable->stock < abs($delta)) {
                    throw ValidationException::withMessages([
                        'consumableItems' => "Stok Bahan Habis Pakai '{$consumable->name}' tersisa {$consumable->stock} {$consumable->unit}, tidak mencukupi untuk dikurangi ".abs($delta).' karena sebagian sudah dipakai.',
                    ]);
                }

                $consumableAdjustments[] = ['consumable' => $consumable, 'delta' => $delta];
            }

            // Terapkan perubahan stok BHP + perbarui catatan transaksi masuk batch
            if ($existingTxs->isNotEmpty()) {
                ConsumableTransaction::whereIn('id', $existingTxs->pluck('id')->all())->delete();
            }

            foreach ($consumableAdjustments as $adj) {
                /** @var Consumable $c */
                $c = $adj['consumable'];
                $d = (int) $adj['delta'];
                if ($d > 0) {
                    $c->increment('stock', $d);
                } elseif ($d < 0) {
                    $c->decrement('stock', abs($d));
                }
                $consumablesDelta += $d;
            }

            foreach ($locked->consumableItems as $cLine) {
                if (! $cLine->consumable) {
                    continue;
                }
                ConsumableTransaction::create([
                    'consumable_id' => $cLine->consumable_id,
                    'type' => ConsumableTransaction::TYPE_IN,
                    'quantity' => max(1, (int) $cLine->quantity),
                    'user_id' => auth()->id(),
                    'procurement_id' => $locked->id,
                    'funding_source_id' => $locked->funding_source_id,
                    'unit_price' => $cLine->unit_price,
                    'purpose' => trim("Barang Masuk {$locked->batch_code}".(filled($cLine->notes) ? " — {$cLine->notes}" : '')),
                ]);
            }

            ActivityLogger::log(
                'procurement.updated',
                "Memperbarui batch barang masuk {$locked->batch_code} (unit diperbarui: {$unitsUpdated}, +{$unitsCreated}/-{$unitsDeleted} unit, delta massal: {$bulkDelta}, delta BHP: {$consumablesDelta})",
                $locked,
                [
                    'batch_code' => $locked->batch_code,
                    'units_updated' => $unitsUpdated,
                    'units_created' => $unitsCreated,
                    'units_deleted' => $unitsDeleted,
                    'bulk_delta' => $bulkDelta,
                    'consumables_delta' => $consumablesDelta,
                ],
            );

            return [
                'units_updated' => $unitsUpdated,
                'units_created' => $unitsCreated,
                'units_deleted' => $unitsDeleted,
                'bulk_delta' => $bulkDelta,
                'consumables_delta' => $consumablesDelta,
            ];
        });
    }

    /**
     * Batalkan hasil generate sebuah batch (hapus seluruh unit fisik batch, kurangi stok wadah massal,
     * dan kembalikan stok Bahan Habis Pakai) secara atomik agar batch bisa diedit ulang atau dihapus.
     *
     * @return array{units_deleted: int, bulk_reverted: int, consumables_reverted: int}
     *
     * @throws ValidationException
     */
    public static function rollbackGeneration(Procurement $procurement): array
    {
        return DB::transaction(function () use ($procurement): array {
            /** @var Procurement $locked */
            $locked = Procurement::lockForUpdate()
                ->with(['items.asset', 'consumableItems.consumable'])
                ->findOrFail($procurement->getKey());

            if (! $locked->isGenerated()
                && ! $locked->assetItems()->exists()
                && ! $locked->consumableTransactions()->exists()) {
                return [
                    'units_deleted' => 0,
                    'bulk_reverted' => 0,
                    'consumables_reverted' => 0,
                ];
            }

            // 1. Validasi unit fisik satuan dari batch ini
            $units = AssetItem::query()
                ->where('procurement_id', $locked->id)
                ->lockForUpdate()
                ->get();

            $unitIds = $units->pluck('id')->all();

            if ($unitIds !== []) {
                $borrowedUnits = $units->filter(fn (AssetItem $u): bool => $u->status === AssetItem::STATUS_BORROWED);
                $activeLoanUnitIds = Loan::query()
                    ->whereIn('asset_item_id', $unitIds)
                    ->where('status', 'aktif')
                    ->pluck('asset_item_id')
                    ->all();

                if ($borrowedUnits->isNotEmpty() || $activeLoanUnitIds !== []) {
                    $sampleQr = $borrowedUnits->first()?->nomor_seri_atau_qr
                        ?? $units->firstWhere('id', $activeLoanUnitIds[0] ?? null)?->nomor_seri_atau_qr
                        ?? '-';

                    throw ValidationException::withMessages([
                        'procurement' => "Batch {$locked->batch_code} tidak dapat dibatalkan karena masih ada unit yang sedang dipinjam (cth: {$sampleQr}). Kembalikan pinjaman terlebih dahulu.",
                    ]);
                }

                $externalMounted = AssetItem::query()
                    ->whereIn('parent_asset_item_id', $unitIds)
                    ->whereNotIn('id', $unitIds)
                    ->first();

                if ($externalMounted) {
                    throw ValidationException::withMessages([
                        'procurement' => "Batch {$locked->batch_code} tidak dapat dibatalkan karena unit {$externalMounted->nomor_seri_atau_qr} dari luar batch sedang terpasang pada perangkat di batch ini. Copot komponen tersebut lebih dahulu.",
                    ]);
                }
            }

            // 2. Validasi & kumpulkan pengurangan Wadah Pinjam Massal (bulk_stocks)
            $bulkReverts = [];
            foreach ($locked->items as $line) {
                $asset = $line->asset;
                if (! $asset || ! $asset->isBulkReturnable()) {
                    continue;
                }

                $qty = max(1, (int) $line->quantity);
                $spot = filled($line->storage_spot) ? trim((string) $line->storage_spot) : null;

                $bulk = BulkStock::query()
                    ->where('asset_id', $asset->id)
                    ->where('location_id', $line->location_id)
                    ->where(function ($q) use ($spot): void {
                        if ($spot === null) {
                            $q->whereNull('storage_spot');
                        } else {
                            $q->where('storage_spot', $spot);
                        }
                    })
                    ->lockForUpdate()
                    ->first();

                if (! $bulk) {
                    continue;
                }

                $isDamaged = in_array($line->initial_condition, ['rusak', 'rusak_total'], true);
                $freeQty = max(0, (int) $bulk->total_qty - (int) $bulk->borrowed_qty);

                if ($freeQty < $qty) {
                    throw ValidationException::withMessages([
                        'procurement' => "Stok bebas wadah {$bulk->label} ({$freeQty}) lebih kecil dari jumlah batch ({$qty}) karena sebagian sedang dipinjam. Kembalikan pinjaman terlebih dahulu.",
                    ]);
                }

                $bulkReverts[] = [
                    'bulk' => $bulk,
                    'qty' => $qty,
                    'is_damaged' => $isDamaged,
                ];
            }

            // 3. Validasi pengembalian stok Bahan Habis Pakai (consumables)
            $consumableTxs = ConsumableTransaction::query()
                ->where('procurement_id', $locked->id)
                ->where('type', ConsumableTransaction::TYPE_IN)
                ->lockForUpdate()
                ->get();

            $consumableDeltas = [];
            foreach ($consumableTxs->groupBy('consumable_id') as $consumableId => $txGroup) {
                $addedQty = (int) $txGroup->sum('quantity');
                /** @var Consumable|null $consumable */
                $consumable = Consumable::lockForUpdate()->find($consumableId);
                if (! $consumable) {
                    continue;
                }

                if ((int) $consumable->stock < $addedQty) {
                    throw ValidationException::withMessages([
                        'procurement' => "Stok Bahan Habis Pakai '{$consumable->name}' saat ini tersisa {$consumable->stock} {$consumable->unit}, lebih kecil dari jumlah masuk batch ({$addedQty} {$consumable->unit}) karena sebagian sudah dipakai.",
                    ]);
                }

                $consumableDeltas[] = [
                    'consumable' => $consumable,
                    'qty' => $addedQty,
                ];
            }

            // Semua pengecekan aman → eksekusi rollback atomik
            $unitsDeleted = 0;
            if ($unitIds !== []) {
                // Lepas relasi parent internal sebelum hapus massal
                AssetItem::whereIn('id', $unitIds)->update(['parent_asset_item_id' => null]);
                $unitsDeleted = AssetItem::whereIn('id', $unitIds)->delete();
            }

            $bulkReverted = 0;
            foreach ($bulkReverts as $entry) {
                /** @var BulkStock $bulk */
                $bulk = $entry['bulk']->fresh();
                if (! $bulk) {
                    continue;
                }
                $qty = (int) $entry['qty'];

                $newTotal = max(0, (int) $bulk->total_qty - $qty);
                $newAvail = (int) $bulk->available_qty;
                $newDamaged = (int) $bulk->damaged_qty;

                if ($entry['is_damaged']) {
                    $takeDamaged = min($newDamaged, $qty);
                    $newDamaged -= $takeDamaged;
                    $remainder = $qty - $takeDamaged;
                    $newAvail = max(0, $newAvail - $remainder);
                } else {
                    $takeAvail = min($newAvail, $qty);
                    $newAvail -= $takeAvail;
                    $remainder = $qty - $takeAvail;
                    $newDamaged = max(0, $newDamaged - $remainder);
                }

                if ($newTotal === 0 && (int) $bulk->borrowed_qty === 0 && $newAvail === 0 && $newDamaged === 0) {
                    $bulk->delete();
                } else {
                    $bulk->update([
                        'total_qty' => $newTotal,
                        'available_qty' => $newAvail,
                        'damaged_qty' => $newDamaged,
                    ]);
                }

                $bulkReverted += $qty;
            }

            $consumablesReverted = 0;
            foreach ($consumableDeltas as $entry) {
                /** @var Consumable $consumable */
                $consumable = $entry['consumable'];
                $qty = (int) $entry['qty'];
                $consumable->decrement('stock', $qty);
                $consumablesReverted += $qty;
            }

            if ($consumableTxs->isNotEmpty()) {
                ConsumableTransaction::whereIn('id', $consumableTxs->pluck('id')->all())->delete();
            }

            $locked->update(['generated_at' => null]);

            ActivityLogger::log(
                'procurement.rolled_back',
                "Membatalkan generate batch {$locked->batch_code} (menghapus {$unitsDeleted} unit satuan, mengembalikan {$bulkReverted} stok massal & {$consumablesReverted} stok BHP)",
                $locked,
                [
                    'batch_code' => $locked->batch_code,
                    'units_deleted' => $unitsDeleted,
                    'bulk_reverted' => $bulkReverted,
                    'consumables_reverted' => $consumablesReverted,
                ],
            );

            return [
                'units_deleted' => $unitsDeleted,
                'bulk_reverted' => $bulkReverted,
                'consumables_reverted' => $consumablesReverted,
            ];
        });
    }

    /**
     * Batalkan dan hapus total satu batch Barang Masuk beserta seluruh unit fisik, stok massal,
     * stok BHP, dan file foto privatnya secara atomik.
     *
     * @return array{units_deleted: int, bulk_reverted: int, consumables_reverted: int}
     *
     * @throws ValidationException
     */
    public static function cancelAndDelete(Procurement $procurement): array
    {
        $photosToDelete = [];
        $batchCode = $procurement->batch_code;

        $summary = DB::transaction(function () use ($procurement, &$photosToDelete, &$batchCode): array {
            /** @var Procurement $locked */
            $locked = Procurement::lockForUpdate()->findOrFail($procurement->getKey());
            $batchCode = $locked->batch_code;
            $photosToDelete = is_array($locked->photo_paths) ? $locked->photo_paths : [];

            $result = self::rollbackGeneration($locked);

            ActivityLogger::log(
                'procurement.cancelled',
                "Membatalkan & menghapus batch {$batchCode} ({$result['units_deleted']} unit dihapus, {$result['bulk_reverted']} stok massal & {$result['consumables_reverted']} stok BHP dikembalikan)",
                null,
                array_merge(['batch_code' => $batchCode], $result),
            );

            $locked->delete();

            return $result;
        });

        // Hapus file foto privat setelah transaksi DB berhasil commit
        foreach ($photosToDelete as $path) {
            if (is_string($path) && trim($path) !== '') {
                Storage::disk('local')->delete(trim($path));
            }
        }

        return $summary;
    }

    /**
     * Daftar opsi Batch Barang Masuk (bebas nominal harga Rp demi privasi antar-role).
     *
     * @return array<int, string>
     */
    public static function batchOptions(?int $excludeProcurementId = null, bool $onlyGenerated = false): array
    {
        return Procurement::query()
            ->with('fundingSource')
            ->when($onlyGenerated, fn ($q) => $q->whereNotNull('generated_at'))
            ->when($excludeProcurementId !== null, fn ($q) => $q->whereKeyNot($excludeProcurementId))
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(function (Procurement $p) use ($onlyGenerated): array {
                $label = "{$p->batch_code} · "
                    .($p->fundingSource?->name ?? 'Tanpa Sumber')
                    .($p->received_at ? ' · '.$p->received_at->format('d M Y') : '');

                if (! $onlyGenerated && ! $p->isGenerated()) {
                    $label .= ' (Draft)';
                }

                return [$p->getKey() => $label];
            })
            ->all();
    }

    /**
     * Daftar opsi Batch Barang Masuk yang sudah digenerate (bebas nominal harga Rp).
     *
     * @return array<int, string>
     */
    public static function generatedBatchOptions(?int $excludeProcurementId = null): array
    {
        return self::batchOptions($excludeProcurementId, onlyGenerated: true);
    }

    /**
     * Pindahkan / atur ulang batch unit fisik (3 arah: Batch A -> Batch B, Non-Batch -> Batch B,
     * atau Batch A -> Non-Batch/null) secara atomik tanpa mengubah QR lama, S/N, MAC, lokasi, status,
     * harga unit, maupun riwayat peminjaman/kit/tiket.
     *
     * @param  array<int, int|string>  $unitIds
     * @return array{moved: int, skipped: int}
     *
     * @throws ValidationException
     */
    public static function reassignUnitsToProcurement(array $unitIds, ?Procurement $targetProcurement, ?User $actor = null): array
    {
        $resolvedActor = $actor ?? auth()->user();
        if ($resolvedActor !== null) {
            abort_unless(
                GovernanceService::canManageProcurements($resolvedActor),
                403,
                'Anda tidak memiliki hak akses untuk mengatur batch pengadaan unit.'
            );
        }

        $cleanIds = collect($unitIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($cleanIds === []) {
            throw ValidationException::withMessages([
                'unit_ids' => 'Pilih minimal 1 unit fisik yang akan diatur batch-nya.',
            ]);
        }

        return DB::transaction(function () use ($cleanIds, $targetProcurement, $resolvedActor): array {
            $units = AssetItem::query()
                ->whereIn('id', $cleanIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($units->isEmpty()) {
                throw ValidationException::withMessages([
                    'unit_ids' => 'Unit fisik yang dipilih tidak ditemukan.',
                ]);
            }

            $targetId = $targetProcurement?->getKey();
            $procurementIds = $units->pluck('procurement_id')
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->when($targetId !== null, fn ($c) => $c->push((int) $targetId))
                ->unique()
                ->sort()
                ->values()
                ->all();

            $lockedProcurements = $procurementIds !== []
                ? Procurement::query()
                    ->with('fundingSource')
                    ->whereIn('id', $procurementIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id')
                : collect();

            /** @var Procurement|null $lockedTarget */
            $lockedTarget = $targetId !== null ? $lockedProcurements->get((int) $targetId) : null;
            if ($targetId !== null && ! $lockedTarget) {
                throw ValidationException::withMessages([
                    'target_procurement_id' => 'Batch tujuan tidak ditemukan.',
                ]);
            }

            if ($lockedTarget !== null && ! $lockedTarget->isGenerated()) {
                throw ValidationException::withMessages([
                    'target_procurement_id' => "Batch tujuan {$lockedTarget->batch_code} masih berstatus draft (belum digenerate).",
                ]);
            }

            $fallbackLocationId = (int) (Location::where('key', 'gudang')->value('id') ?? Location::value('id') ?? 1);

            $moved = 0;
            $skipped = 0;
            $sampleQrs = [];
            $sourceLabels = [];

            foreach ($units as $unit) {
                $sourceProcurementId = $unit->procurement_id !== null ? (int) $unit->procurement_id : null;

                if ($sourceProcurementId === ($lockedTarget?->getKey())) {
                    $skipped++;
                    continue;
                }

                if ($sourceProcurementId !== null) {
                    self::decrementSourceProcurementItem($sourceProcurementId, $unit);
                    $sourceLabels[] = $lockedProcurements->get($sourceProcurementId)?->batch_code ?? "Batch #{$sourceProcurementId}";
                } else {
                    $sourceLabels[] = 'Tanpa Batch';
                }

                if ($lockedTarget !== null) {
                    self::incrementTargetProcurementItem((int) $lockedTarget->getKey(), $unit, $fallbackLocationId);
                }

                $unit->forceFill([
                    'procurement_id' => $lockedTarget?->getKey(),
                ])->saveQuietly();

                $moved++;
                if (count($sampleQrs) < 10) {
                    $sampleQrs[] = (string) $unit->nomor_seri_atau_qr;
                }
            }

            if ($moved > 0) {
                $uniqueSources = array_values(array_unique($sourceLabels));
                $sourceSummary = implode(', ', $uniqueSources);
                $targetLabel = $lockedTarget?->batch_code ?? 'Tanpa Batch';
                $qrPreview = implode(', ', array_slice($sampleQrs, 0, 5)).($moved > 5 ? ', ...' : '');

                ActivityLogger::log(
                    'procurement.units_reassigned',
                    "Memindahkan {$moved} unit ({$sourceSummary} → {$targetLabel}; QR: {$qrPreview})",
                    $lockedTarget,
                    [
                        'moved' => $moved,
                        'skipped' => $skipped,
                        'sample_qrs' => $sampleQrs,
                        'source_batches' => $uniqueSources,
                        'target_procurement_id' => $lockedTarget?->getKey(),
                        'target_batch_code' => $targetLabel,
                        'actor_id' => $resolvedActor?->getKey(),
                        'actor_name' => $resolvedActor?->name,
                    ],
                    $resolvedActor,
                );
            }

            return [
                'moved' => $moved,
                'skipped' => $skipped,
            ];
        });
    }

    private static function decrementSourceProcurementItem(int $sourceProcurementId, AssetItem $unit): void
    {
        $candidates = ProcurementItem::query()
            ->where('procurement_id', $sourceProcurementId)
            ->where('asset_id', $unit->asset_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($candidates->isEmpty()) {
            return;
        }

        $unitPrice = $unit->purchase_price;
        $unitLocationId = $unit->location_id !== null ? (int) $unit->location_id : null;

        $matched = $candidates->first(fn (ProcurementItem $pi): bool => $pi->unit_price === $unitPrice
            && $unitLocationId !== null
            && (int) $pi->location_id === $unitLocationId)
            ?? $candidates->first(fn (ProcurementItem $pi): bool => $pi->unit_price === $unitPrice)
            ?? $candidates->first();

        if (! $matched) {
            return;
        }

        $nextQty = (int) $matched->quantity - 1;
        if ($nextQty <= 0) {
            $matched->delete();
        } else {
            $matched->update(['quantity' => $nextQty]);
        }
    }

    private static function incrementTargetProcurementItem(int $targetProcurementId, AssetItem $unit, int $fallbackLocationId): void
    {
        $unitSpot = filled($unit->storage_spot) ? trim((string) $unit->storage_spot) : null;
        $unitCond = (string) ($unit->kondisi ?: 'baik');
        $unitLocationId = (int) ($unit->location_id ?: $fallbackLocationId);
        $unitPrice = $unit->purchase_price;

        $candidates = ProcurementItem::query()
            ->where('procurement_id', $targetProcurementId)
            ->where('asset_id', $unit->asset_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $matched = $candidates->first(function (ProcurementItem $pi) use ($unitLocationId, $unitSpot, $unitCond, $unitPrice): bool {
            $piSpot = filled($pi->storage_spot) ? trim((string) $pi->storage_spot) : null;
            $piCond = (string) ($pi->initial_condition ?: 'baik');

            return (int) $pi->location_id === $unitLocationId
                && $piSpot === $unitSpot
                && $piCond === $unitCond
                && $pi->unit_price === $unitPrice;
        }) ?? $candidates->first(fn (ProcurementItem $pi): bool => (int) $pi->location_id === $unitLocationId
            && $pi->unit_price === $unitPrice);

        if ($matched) {
            $matched->increment('quantity');

            return;
        }

        ProcurementItem::create([
            'procurement_id' => $targetProcurementId,
            'asset_id' => $unit->asset_id,
            'location_id' => $unitLocationId,
            'storage_spot' => $unitSpot !== null ? mb_substr($unitSpot, 0, 100) : null,
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'initial_condition' => $unitCond,
            'initial_status' => $unit->status === AssetItem::STATUS_INSTALLED
                ? AssetItem::STATUS_INSTALLED
                : AssetItem::STATUS_AVAILABLE,
        ]);
    }

    /**
     * Pindahkan atau salin foto fisik barang masuk antar batch secara atomik.
     *
     * @param  array<int, int|string>  $photoIndexes
     * @return array{transferred: int, mode: string}
     *
     * @throws ValidationException
     */
    public static function transferPhotos(
        Procurement $source,
        Procurement $target,
        array $photoIndexes,
        bool $copy = false,
        ?User $actor = null,
    ): array {
        $resolvedActor = $actor ?? auth()->user();
        abort_unless(
            GovernanceService::canManageProcurements($resolvedActor),
            403,
            'Anda tidak memiliki hak akses untuk memindahkan atau menyalin foto barang masuk.'
        );

        if ((int) $source->getKey() === (int) $target->getKey()) {
            throw ValidationException::withMessages([
                'target_procurement_id' => 'Batch tujuan tidak boleh sama dengan batch asal.',
            ]);
        }

        $normalizedIndexes = [];
        foreach ($photoIndexes as $idx) {
            if (is_int($idx)) {
                if ($idx < 0) {
                    throw ValidationException::withMessages([
                        'photo_indexes' => 'Pilihan indeks foto tidak valid.',
                    ]);
                }
                $normalizedIndexes[] = $idx;
            } elseif (is_string($idx) && ctype_digit(trim($idx))) {
                $normalizedIndexes[] = (int) trim($idx);
            } else {
                throw ValidationException::withMessages([
                    'photo_indexes' => 'Pilihan indeks foto tidak valid.',
                ]);
            }
        }

        $normalizedIndexes = array_values(array_unique($normalizedIndexes));
        if ($normalizedIndexes === []) {
            throw ValidationException::withMessages([
                'photo_indexes' => 'Pilih minimal 1 foto untuk dipindahkan atau disalin.',
            ]);
        }

        sort($normalizedIndexes);
        $copiedPaths = [];

        try {
            return DB::transaction(function () use ($source, $target, $normalizedIndexes, $copy, $resolvedActor, &$copiedPaths): array {
                $ids = [(int) $source->getKey(), (int) $target->getKey()];
                sort($ids);

                $lockedMap = Procurement::query()
                    ->whereIn('id', $ids)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                /** @var Procurement $lockedSource */
                $lockedSource = $lockedMap->get((int) $source->getKey())
                    ?? throw ValidationException::withMessages(['source' => 'Batch asal tidak ditemukan.']);
                /** @var Procurement $lockedTarget */
                $lockedTarget = $lockedMap->get((int) $target->getKey())
                    ?? throw ValidationException::withMessages(['target_procurement_id' => 'Batch tujuan tidak ditemukan.']);

                $sourcePhotos = array_values(array_filter(
                    is_array($lockedSource->photo_paths) ? $lockedSource->photo_paths : [],
                    fn ($p): bool => is_string($p) && trim($p) !== '',
                ));
                $targetPhotos = array_values(array_filter(
                    is_array($lockedTarget->photo_paths) ? $lockedTarget->photo_paths : [],
                    fn ($p): bool => is_string($p) && trim($p) !== '',
                ));

                $selectedPaths = [];
                foreach ($normalizedIndexes as $idx) {
                    if (! array_key_exists($idx, $sourcePhotos)) {
                        throw ValidationException::withMessages([
                            'photo_indexes' => 'Foto #'.($idx + 1).' tidak ditemukan pada batch asal.',
                        ]);
                    }
                    $selectedPaths[$idx] = trim($sourcePhotos[$idx]);
                }

                if (count($targetPhotos) + count($selectedPaths) > 10) {
                    throw ValidationException::withMessages([
                        'target_procurement_id' => 'Jumlah foto pada batch tujuan maksimal 10 foto (saat ini '
                            .count($targetPhotos)
                            .' foto, akan ditambah '
                            .count($selectedPaths)
                            .' foto).',
                    ]);
                }

                if ($copy) {
                    $storage = Storage::disk('local');
                    $subDir = 'procurements/'.now()->format('Y/m');
                    $copiedForTarget = [];

                    foreach ($selectedPaths as $srcPath) {
                        if (
                            str_contains($srcPath, '..')
                            || str_starts_with($srcPath, '/')
                            || str_starts_with($srcPath, '\\')
                            || ! $storage->exists($srcPath)
                        ) {
                            throw ValidationException::withMessages([
                                'photo_indexes' => 'File fisik foto asal tidak ditemukan di penyimpanan privat.',
                            ]);
                        }

                        $destPath = $subDir.'/'.Str::uuid()->toString().'.jpg';
                        if (! $storage->copy($srcPath, $destPath)) {
                            throw ValidationException::withMessages([
                                'photo_indexes' => 'Gagal menduplikasi file foto ke penyimpanan privat.',
                            ]);
                        }

                        $copiedPaths[] = $destPath;
                        $copiedForTarget[] = $destPath;
                    }

                    $lockedTarget->update([
                        'photo_paths' => array_values(array_merge($targetPhotos, $copiedForTarget)),
                    ]);
                } else {
                    $remainingSource = [];
                    foreach ($sourcePhotos as $idx => $path) {
                        if (! array_key_exists($idx, $selectedPaths)) {
                            $remainingSource[] = $path;
                        }
                    }

                    $lockedSource->update([
                        'photo_paths' => $remainingSource,
                    ]);
                    $lockedTarget->update([
                        'photo_paths' => array_values(array_merge($targetPhotos, array_values($selectedPaths))),
                    ]);
                }

                $transferred = count($selectedPaths);
                $mode = $copy ? 'copy' : 'move';

                ActivityLogger::log(
                    $copy ? 'procurement.photos_copied' : 'procurement.photos_moved',
                    ($copy ? 'Menyalin ' : 'Memindahkan ')
                        ."{$transferred} foto barang masuk ({$lockedSource->batch_code} → {$lockedTarget->batch_code})",
                    $lockedTarget,
                    [
                        'source_procurement_id' => $lockedSource->getKey(),
                        'source_batch_code' => $lockedSource->batch_code,
                        'target_procurement_id' => $lockedTarget->getKey(),
                        'target_batch_code' => $lockedTarget->batch_code,
                        'photo_indexes' => $normalizedIndexes,
                        'transferred' => $transferred,
                        'mode' => $mode,
                        'actor_id' => $resolvedActor?->getKey(),
                        'actor_name' => $resolvedActor?->name,
                    ],
                    $resolvedActor,
                );

                return [
                    'transferred' => $transferred,
                    'mode' => $mode,
                ];
            });
        } catch (\Throwable $e) {
            foreach ($copiedPaths as $path) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }
    }
}
