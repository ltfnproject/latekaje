<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksApiAccess;
use App\Http\Controllers\Controller;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\DamageTicket;
use App\Models\Location;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryApiController extends Controller
{
    use ChecksApiAccess;

    public function items(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'inventory:read')) {
            return $denied;
        }

        $includePrivate = $this->resolveIncludePrivate($request);
        if ($includePrivate instanceof JsonResponse) {
            return $includePrivate;
        }

        $perPage = $this->resolvePerPage($request);

        $query = AssetItem::query()
            ->with(['asset.category:id,code,name', 'location:id,key,label'])
            ->orderBy('nomor_seri_atau_qr');

        if ($request->filled('location_id')) {
            $query->where('location_id', (int) $request->query('location_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', trim((string) $request->query('status')));
        }

        if ($request->filled('kondisi')) {
            $query->where('kondisi', trim((string) $request->query('kondisi')));
        }

        if ($request->filled('category')) {
            $cat = trim((string) $request->query('category'));
            $query->whereHas('asset.category', function (Builder $cq) use ($cat): void {
                if (ctype_digit($cat)) {
                    $cq->where('id', (int) $cat);
                } else {
                    $cq->whereRaw('LOWER(code) = ?', [mb_strtolower($cat)])
                        ->orWhereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($cat).'%']);
                }
            });
        }

        if ($request->filled('q')) {
            $raw = trim((string) $request->query('q'));
            $like = '%'.mb_strtolower($raw).'%';
            $normalizedMac = AssetItem::normalizeMacAddress($raw);

            $query->where(function (Builder $q) use ($like, $normalizedMac): void {
                $q->whereRaw('LOWER(nomor_seri_atau_qr) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(serial_number_pabrik, "")) LIKE ?', [$like])
                    ->orWhereHas('asset', fn (Builder $aq) => $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like]));

                if ($normalizedMac !== null) {
                    $q->orWhere('mac_address', $normalizedMac);
                }
            });
        }

        $paginator = $query->paginate($perPage);

        $data = $paginator->getCollection()->map(
            fn (AssetItem $item): array => $this->formatItem($item, $includePrivate === true)
        )->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function showItem(Request $request, string $code): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'inventory:read')) {
            return $denied;
        }

        $includePrivate = $this->resolveIncludePrivate($request);
        if ($includePrivate instanceof JsonResponse) {
            return $includePrivate;
        }

        $clean = trim($code);
        $query = AssetItem::query()->with([
            'asset.category:id,code,name',
            'location:id,key,label',
            'deviceClient',
            'activeLoan.member:id,code,name,group',
            'damageTickets' => fn ($q) => $q->limit(5),
        ]);

        $item = null;
        if (ctype_digit($clean)) {
            $item = (clone $query)->find((int) $clean);
        }

        if (! $item) {
            $item = $query->whereRaw('LOWER(nomor_seri_atau_qr) = ?', [mb_strtolower($clean)])->first();
        }

        if (! $item) {
            return response()->json(['message' => 'Unit inventaris tidak ditemukan.'], 404);
        }

        $payload = $this->formatItem($item, $includePrivate === true);

        $payload['device_client'] = $item->deviceClient ? [
            'id' => $item->deviceClient->id,
            'client_uid' => $item->deviceClient->client_uid,
            'is_active' => (bool) $item->deviceClient->is_active,
            'hostname' => $item->deviceClient->hostname,
            'agent_version' => $item->deviceClient->agent_version,
            'last_seen_at' => $item->deviceClient->last_seen_at?->toIso8601String(),
            'hardware_alert' => $item->deviceClient->hardware_alert,
            'unlock' => $item->deviceClient->activeUnlockPayload(),
        ] : null;

        $payload['active_loan'] = $item->activeLoan ? [
            'id' => $item->activeLoan->id,
            'loan_code' => $item->activeLoan->displayCode(),
            'loan_type' => $item->activeLoan->loan_type,
            'borrower_name' => $item->activeLoan->borrower_name ?? $item->activeLoan->member?->name,
            'borrower_code' => $item->activeLoan->code ?? $item->activeLoan->member?->code,
            'tanggal_pinjam' => $item->activeLoan->tanggal_pinjam?->toIso8601String(),
            'due_at' => $item->activeLoan->due_at?->toIso8601String(),
        ] : null;

        $payload['recent_damage_tickets'] = $item->damageTickets->map(fn (DamageTicket $t): array => [
            'id' => $t->id,
            'ticket_code' => $t->ticket_code,
            'severity' => $t->severity,
            'status' => $t->status,
            'title' => $t->title,
            'reported_at' => $t->reported_at?->toIso8601String(),
            'resolved_at' => $t->resolved_at?->toIso8601String(),
        ])->values()->all();

        return response()->json(['data' => $payload]);
    }

    public function bulkStocks(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'inventory:read')) {
            return $denied;
        }

        $perPage = $this->resolvePerPage($request);

        $query = BulkStock::query()
            ->with(['asset:id,kode_aset,nama_alat', 'location:id,key,label'])
            ->orderBy('container_qr');

        if ($request->filled('location_id')) {
            $query->where('location_id', (int) $request->query('location_id'));
        }

        if ($request->filled('q')) {
            $like = '%'.mb_strtolower(trim((string) $request->query('q'))).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(container_qr) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(label, "")) LIKE ?', [$like])
                    ->orWhereHas('asset', fn (Builder $aq) => $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like]));
            });
        }

        $paginator = $query->paginate($perPage);

        $data = $paginator->getCollection()->map(fn (BulkStock $b): array => [
            'id' => $b->id,
            'container_qr' => $b->container_qr,
            'label' => $b->label,
            'asset' => $b->asset ? [
                'id' => $b->asset->id,
                'kode_aset' => $b->asset->kode_aset,
                'nama_alat' => $b->asset->nama_alat,
            ] : null,
            'location' => $b->location ? [
                'id' => $b->location->id,
                'key' => $b->location->key,
                'label' => $b->location->label,
            ] : null,
            'storage_spot' => $b->storage_spot,
            'total_qty' => (int) $b->total_qty,
            'available_qty' => (int) $b->available_qty,
            'borrowed_qty' => (int) $b->borrowed_qty,
            'damaged_qty' => (int) $b->damaged_qty,
            'notes' => $b->notes,
        ])->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function consumables(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'inventory:read')) {
            return $denied;
        }

        $perPage = $this->resolvePerPage($request);

        $query = Consumable::query()
            ->with('location:id,key,label')
            ->orderBy('name');

        if ($request->boolean('low_stock')) {
            $query->where('is_active', true)->whereColumn('stock', '<=', 'min_stock');
        }

        if ($request->filled('location_id')) {
            $query->where('location_id', (int) $request->query('location_id'));
        }

        if ($request->filled('q')) {
            $like = '%'.mb_strtolower(trim((string) $request->query('q'))).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(category_label, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(specification, "")) LIKE ?', [$like]);
            });
        }

        $paginator = $query->paginate($perPage);

        $data = $paginator->getCollection()->map(fn (Consumable $c): array => [
            'id' => $c->id,
            'name' => $c->name,
            'category_label' => $c->category_label,
            'specification' => $c->specification,
            'unit' => $c->unit,
            'stock' => (int) $c->stock,
            'min_stock' => (int) $c->min_stock,
            'is_low_stock' => $c->isLowStock(),
            'is_active' => (bool) $c->is_active,
            'location' => $c->location ? [
                'id' => $c->location->id,
                'key' => $c->location->key,
                'label' => $c->location->label,
            ] : null,
            'storage_spot' => $c->storage_spot,
        ])->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function locations(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'inventory:read')) {
            return $denied;
        }

        $locations = Location::query()
            ->withCount('assetItems')
            ->orderBy('label')
            ->get()
            ->map(fn (Location $loc): array => [
                'id' => $loc->id,
                'key' => $loc->key,
                'label' => $loc->label,
                'asset_items_count' => (int) $loc->asset_items_count,
            ])
            ->values()
            ->all();

        return response()->json(['data' => $locations]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatItem(AssetItem $item, bool $includePrivate): array
    {
        $row = [
            'id' => $item->id,
            'nomor_seri_atau_qr' => $item->nomor_seri_atau_qr,
            'serial_number_pabrik' => $item->serial_number_pabrik,
            'mac_address' => $item->mac_address,
            'status' => $item->status,
            'kondisi' => $item->kondisi,
            'storage_spot' => $item->storage_spot,
            'asset' => $item->asset ? [
                'id' => $item->asset->id,
                'kode_aset' => $item->asset->kode_aset,
                'nama_alat' => $item->asset->nama_alat,
                'spesifikasi' => $item->asset->spesifikasi,
                'category' => $item->asset->category ? [
                    'id' => $item->asset->category->id,
                    'code' => $item->asset->category->code,
                    'name' => $item->asset->category->name,
                ] : null,
            ] : null,
            'location' => $item->location ? [
                'id' => $item->location->id,
                'key' => $item->location->key,
                'label' => $item->location->label,
            ] : null,
        ];

        if ($includePrivate) {
            $row['purchase_price'] = $item->purchase_price !== null ? (int) $item->purchase_price : null;
        }

        return $row;
    }
}
