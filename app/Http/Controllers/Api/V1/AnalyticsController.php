<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksApiAccess;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Consumable;
use App\Models\DamageTicket;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Loan;
use App\Models\StockOpname;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    use ChecksApiAccess;

    public function overview(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'analytics:read')) {
            return $denied;
        }

        $includePrivate = $this->resolveIncludePrivate($request);
        if ($includePrivate instanceof JsonResponse) {
            return $includePrivate;
        }

        $now = now();
        $sevenDaysAgo = $now->copy()->subDays(7);

        $unitsByStatus = AssetItem::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $unitsByCondition = AssetItem::query()
            ->select('kondisi', DB::raw('COUNT(*) as total'))
            ->groupBy('kondisi')
            ->pluck('total', 'kondisi')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $sessions7dQuery = DeviceUsageSession::query()->where('started_at', '>=', $sevenDaysAgo);

        $latestOpname = StockOpname::query()
            ->with('location:id,key,label')
            ->latest('id')
            ->first();

        $payload = [
            'generated_at' => $now->toIso8601String(),
            'inventory' => [
                'total_assets' => Asset::query()->count(),
                'total_units' => AssetItem::query()->count(),
                'units_by_status' => $unitsByStatus,
                'units_by_condition' => $unitsByCondition,
                'bulk_containers' => BulkStock::query()->count(),
                'open_damage_tickets' => DamageTicket::query()
                    ->whereIn('status', [DamageTicket::STATUS_REPORTED, DamageTicket::STATUS_IN_SERVICE])
                    ->count(),
            ],
            'loans' => [
                'active' => Loan::query()->where('status', Loan::STATUS_ACTIVE)->count(),
                'pending_approval' => Loan::query()->where('status', Loan::STATUS_PENDING_APPROVAL)->count(),
                'pending_verification' => Loan::query()->where('status', Loan::STATUS_PENDING_VERIFICATION)->count(),
                'overdue' => Loan::query()
                    ->where('status', Loan::STATUS_ACTIVE)
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', $now)
                    ->count(),
                'long_term_active' => Loan::query()
                    ->where('status', Loan::STATUS_ACTIVE)
                    ->where('loan_type', Loan::TYPE_LONG_TERM)
                    ->count(),
            ],
            'consumables' => [
                'total_active' => Consumable::query()->where('is_active', true)->count(),
                'low_stock_alerts' => Consumable::query()
                    ->where('is_active', true)
                    ->whereColumn('stock', '<=', 'min_stock')
                    ->count(),
            ],
            'devices' => [
                'total_registered' => DeviceClient::query()->count(),
                'active_clients' => DeviceClient::query()->where('is_active', true)->count(),
                'hardware_alerts' => DeviceClient::query()
                    ->whereNotNull('hardware_alert')
                    ->where('hardware_alert', '!=', '')
                    ->count(),
                'unlocked_now' => DeviceClient::query()
                    ->whereNotNull('unlock_mode')
                    ->whereNotNull('unlock_until')
                    ->where('unlock_until', '>', $now)
                    ->count(),
            ],
            'device_sessions_last_7_days' => [
                'total_sessions' => (clone $sessions7dQuery)->count(),
                'total_minutes' => (int) (clone $sessions7dQuery)->sum('duration_minutes'),
                'unique_devices' => (clone $sessions7dQuery)->distinct('device_client_id')->count('device_client_id'),
                'unique_borrowers' => (clone $sessions7dQuery)->distinct('borrower_name')->count('borrower_name'),
            ],
            'latest_stock_opname' => $latestOpname ? [
                'id' => $latestOpname->id,
                'code' => $latestOpname->code,
                'title' => $latestOpname->title,
                'status' => $latestOpname->status,
                'location' => $latestOpname->location?->label ?? 'Semua Ruangan TJKT',
                'started_at' => $latestOpname->started_at?->toIso8601String(),
                'completed_at' => $latestOpname->completed_at?->toIso8601String(),
                'total_expected' => (int) $latestOpname->total_expected,
                'total_matched' => (int) $latestOpname->total_matched,
                'total_misplaced' => (int) $latestOpname->total_misplaced,
                'total_damaged' => (int) $latestOpname->total_damaged,
                'total_missing' => (int) $latestOpname->total_missing,
            ] : null,
        ];

        if ($includePrivate === true) {
            $payload['financials'] = [
                'active_units_value_idr' => (int) AssetItem::query()
                    ->where('status', '!=', AssetItem::STATUS_RETIRED)
                    ->sum('purchase_price'),
                'all_units_value_idr' => (int) AssetItem::query()->sum('purchase_price'),
            ];
        }

        return response()->json($payload);
    }

    public function loans(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'analytics:read')) {
            return $denied;
        }

        $perPage = $this->resolvePerPage($request);

        $query = Loan::query()
            ->with(['member:id,code,name,group,member_type', 'items', 'assetItem.asset'])
            ->latest('tanggal_pinjam')
            ->latest('id');

        if ($request->filled('status')) {
            $query->where('status', trim((string) $request->query('status')));
        }

        if ($request->filled('loan_type')) {
            $query->where('loan_type', trim((string) $request->query('loan_type')));
        }

        if ($request->boolean('overdue')) {
            $query->where('status', Loan::STATUS_ACTIVE)
                ->whereNotNull('due_at')
                ->where('due_at', '<', now());
        }

        if ($request->filled('from')) {
            try {
                $query->where('tanggal_pinjam', '>=', Carbon::parse((string) $request->query('from'))->startOfDay());
            } catch (\Throwable) {
            }
        }

        if ($request->filled('to')) {
            try {
                $query->where('tanggal_pinjam', '<=', Carbon::parse((string) $request->query('to'))->endOfDay());
            } catch (\Throwable) {
            }
        }

        if ($request->filled('q')) {
            $like = '%'.mb_strtolower(trim((string) $request->query('q'))).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(COALESCE(loan_code, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(borrower_name, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(code, "")) LIKE ?', [$like]);
            });
        }

        $paginator = $query->paginate($perPage);

        $data = $paginator->getCollection()->map(fn (Loan $loan): array => [
            'id' => $loan->id,
            'loan_code' => $loan->displayCode(),
            'status' => $loan->status,
            'status_label' => $loan->statusLabel(),
            'loan_type' => $loan->loan_type ?? Loan::TYPE_DAILY,
            'loan_type_label' => $loan->loanTypeLabel(),
            'is_overdue' => $loan->isOverdue(),
            'requires_approval' => (bool) $loan->requires_approval,
            'borrower' => [
                'member_id' => $loan->member_id,
                'code' => $loan->code ?? $loan->member?->code,
                'name' => $loan->borrower_name ?? $loan->member?->name,
                'group' => $loan->group ?? $loan->member?->group,
            ],
            'items_summary' => $loan->itemsSummary(),
            'items_count' => $loan->items->count(),
            'tanggal_pinjam' => $loan->tanggal_pinjam?->toIso8601String(),
            'due_at' => $loan->due_at?->toIso8601String(),
            'tanggal_kembali' => $loan->tanggal_kembali?->toIso8601String(),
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

    public function deviceSessions(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'analytics:read')) {
            return $denied;
        }

        $perPage = $this->resolvePerPage($request);

        $baseQuery = DeviceUsageSession::query();

        if ($request->filled('device_client_id')) {
            $baseQuery->where('device_client_id', (int) $request->query('device_client_id'));
        }

        if ($request->filled('location_id')) {
            $locId = (int) $request->query('location_id');
            $baseQuery->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId));
        }

        if ($request->filled('from')) {
            try {
                $baseQuery->where('started_at', '>=', Carbon::parse((string) $request->query('from'))->startOfDay());
            } catch (\Throwable) {
            }
        }

        if ($request->filled('to')) {
            try {
                $baseQuery->where('started_at', '<=', Carbon::parse((string) $request->query('to'))->endOfDay());
            } catch (\Throwable) {
            }
        }

        if ($request->filled('q')) {
            $like = '%'.mb_strtolower(trim((string) $request->query('q'))).'%';
            $baseQuery->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(borrower_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(borrower_code, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(borrower_group, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(purpose, "")) LIKE ?', [$like]);
            });
        }

        $summaryRow = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total_sessions, COALESCE(SUM(duration_minutes), 0) as total_minutes, COALESCE(SUM(active_minutes), 0) as total_active_minutes, COALESCE(SUM(idle_minutes), 0) as total_idle_minutes')
            ->first();

        $topUsers = (clone $baseQuery)
            ->select('borrower_name', 'borrower_code')
            ->selectRaw('COUNT(*) as session_count, COALESCE(SUM(duration_minutes), 0) as total_minutes')
            ->groupBy('borrower_name', 'borrower_code')
            ->orderByDesc('total_minutes')
            ->limit(5)
            ->get()
            ->map(fn ($row): array => [
                'borrower_name' => (string) $row->borrower_name,
                'borrower_code' => $row->borrower_code,
                'session_count' => (int) $row->session_count,
                'total_minutes' => (int) $row->total_minutes,
            ])
            ->values()
            ->all();

        $topDeviceRows = (clone $baseQuery)
            ->select('device_client_id')
            ->selectRaw('COUNT(*) as session_count, COALESCE(SUM(duration_minutes), 0) as total_minutes')
            ->groupBy('device_client_id')
            ->orderByDesc('total_minutes')
            ->limit(5)
            ->get();

        $deviceClientsMap = DeviceClient::query()
            ->with(['assetItem.asset:id,nama_alat', 'assetItem.location:id,label'])
            ->whereIn('id', $topDeviceRows->pluck('device_client_id')->all())
            ->get()
            ->keyBy('id');

        $topDevices = $topDeviceRows->map(function ($row) use ($deviceClientsMap): array {
            $client = $deviceClientsMap->get($row->device_client_id);

            return [
                'device_client_id' => (int) $row->device_client_id,
                'hostname' => $client?->hostname,
                'asset_qr' => $client?->assetItem?->nomor_seri_atau_qr,
                'asset_name' => $client?->assetItem?->asset?->nama_alat,
                'location' => $client?->assetItem?->location?->label,
                'session_count' => (int) $row->session_count,
                'total_minutes' => (int) $row->total_minutes,
            ];
        })->values()->all();

        $paginator = (clone $baseQuery)
            ->with(['deviceClient:id,hostname,asset_item_id', 'assetItem.asset:id,nama_alat', 'assetItem.location:id,key,label'])
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $data = $paginator->getCollection()->map(fn (DeviceUsageSession $s): array => [
            'id' => $s->id,
            'session_uuid' => $s->session_uuid,
            'device_client_id' => $s->device_client_id,
            'hostname' => $s->deviceClient?->hostname,
            'asset_qr' => $s->assetItem?->nomor_seri_atau_qr,
            'asset_name' => $s->assetItem?->asset?->nama_alat,
            'location' => $s->assetItem?->location?->label,
            'borrower_code' => $s->borrower_code,
            'borrower_name' => $s->borrower_name,
            'borrower_group' => $s->borrower_group,
            'purpose' => $s->purpose,
            'tracking_level' => (int) $s->tracking_level,
            'started_at' => $s->started_at?->toIso8601String(),
            'ended_at' => $s->ended_at?->toIso8601String(),
            'duration_minutes' => (int) $s->duration_minutes,
            'active_minutes' => (int) $s->active_minutes,
            'idle_minutes' => (int) $s->idle_minutes,
            'end_reason' => $s->end_reason,
            'sync_source' => $s->sync_source,
        ])->values()->all();

        return response()->json([
            'summary' => [
                'total_sessions' => (int) ($summaryRow->total_sessions ?? 0),
                'total_minutes' => (int) ($summaryRow->total_minutes ?? 0),
                'total_active_minutes' => (int) ($summaryRow->total_active_minutes ?? 0),
                'total_idle_minutes' => (int) ($summaryRow->total_idle_minutes ?? 0),
                'top_users' => $topUsers,
                'top_devices' => $topDevices,
            ],
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function stockOpnames(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'analytics:read')) {
            return $denied;
        }

        $perPage = $this->resolvePerPage($request);

        $query = StockOpname::query()
            ->with(['location:id,key,label', 'creator:id,name', 'completer:id,name'])
            ->latest('id');

        if ($request->filled('status')) {
            $query->where('status', trim((string) $request->query('status')));
        }

        if ($request->filled('location_id')) {
            $query->where('location_id', (int) $request->query('location_id'));
        }

        $paginator = $query->paginate($perPage);

        $data = $paginator->getCollection()->map(fn (StockOpname $so): array => [
            'id' => $so->id,
            'code' => $so->code,
            'title' => $so->title,
            'status' => $so->status,
            'status_label' => $so->statusLabel(),
            'location' => $so->location ? [
                'id' => $so->location->id,
                'key' => $so->location->key,
                'label' => $so->location->label,
            ] : null,
            'scope_label' => $so->scopeLabel(),
            'include_bulk' => (bool) $so->include_bulk,
            'created_by' => $so->creator?->name,
            'completed_by' => $so->completer?->name,
            'started_at' => $so->started_at?->toIso8601String(),
            'completed_at' => $so->completed_at?->toIso8601String(),
            'findings' => [
                'expected' => (int) $so->total_expected,
                'matched' => (int) $so->total_matched,
                'misplaced' => (int) $so->total_misplaced,
                'damaged' => (int) $so->total_damaged,
                'missing' => (int) $so->total_missing,
            ],
            'notes' => $so->notes,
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
}
