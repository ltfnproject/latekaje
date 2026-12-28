<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksApiAccess;
use App\Http\Controllers\Controller;
use App\Models\DeviceClient;
use App\Models\Location;
use App\Models\Setting;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeviceControlApiController extends Controller
{
    use ChecksApiAccess;

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'devices:read')) {
            return $denied;
        }

        $perPage = $this->resolvePerPage($request);

        $query = DeviceClient::query()
            ->with(['assetItem.asset:id,kode_aset,nama_alat', 'assetItem.location:id,key,label'])
            ->orderByDesc('last_seen_at')
            ->orderBy('id');

        if ($request->filled('location_id')) {
            $locId = (int) $request->query('location_id');
            $query->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId));
        }

        if ($request->boolean('alert_only')) {
            $query->whereNotNull('hardware_alert')->where('hardware_alert', '!=', '');
        }

        if ($request->filled('q')) {
            $like = '%'.mb_strtolower(trim((string) $request->query('q'))).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(COALESCE(hostname, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(last_ip, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(last_mac, "")) LIKE ?', [$like])
                    ->orWhereHas('assetItem', function (Builder $iq) use ($like): void {
                        $iq->whereRaw('LOWER(nomor_seri_atau_qr) LIKE ?', [$like])
                            ->orWhereHas('asset', fn (Builder $aq) => $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like]));
                    });
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (DeviceClient $c): array => $this->formatDevice($c))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function unlock(Request $request, DeviceClient $deviceClient): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'devices:control')) {
            return $denied;
        }

        $validated = $request->validate([
            'mode' => ['nullable', 'string', Rule::in([DeviceClient::UNLOCK_MODE_ASSIGNED, DeviceClient::UNLOCK_MODE_EVENT])],
            'borrower_name' => ['required', 'string', 'max:150'],
            'borrower_group' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'until' => ['nullable', 'date', 'after:now'],
        ]);

        $until = filled($validated['until'] ?? null)
            ? Carbon::parse((string) $validated['until'])
            : now()->addHours((int) ($validated['hours'] ?? 4));

        $mode = $validated['mode'] ?? DeviceClient::UNLOCK_MODE_ASSIGNED;

        $deviceClient->update([
            'unlock_mode' => $mode,
            'unlock_borrower_name' => trim((string) $validated['borrower_name']),
            'unlock_borrower_group' => filled($validated['borrower_group'] ?? null) ? trim((string) $validated['borrower_group']) : null,
            'unlock_note' => filled($validated['note'] ?? null) ? trim((string) $validated['note']) : null,
            'unlock_until' => $until,
        ]);

        $deviceClient->refresh()->loadMissing(['assetItem.asset', 'assetItem.location']);
        $label = $deviceClient->assetItem?->displayLabel() ?? "Device #{$deviceClient->id}";

        ActivityLogger::log(
            'api.device_unlock_enabled',
            "Mengaktifkan Mode Khusus via API untuk {$label} — {$deviceClient->unlock_borrower_name} s/d {$until->format('d M Y H:i')}",
            $deviceClient,
            [
                'unlock_mode' => $deviceClient->unlock_mode,
                'unlock_borrower_name' => $deviceClient->unlock_borrower_name,
                'unlock_until' => $until->toIso8601String(),
            ],
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'data' => $this->formatDevice($deviceClient),
        ]);
    }

    public function clearUnlock(Request $request, DeviceClient $deviceClient): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'devices:control')) {
            return $denied;
        }

        $prev = [
            'previous_mode' => $deviceClient->unlock_mode,
            'previous_borrower_name' => $deviceClient->unlock_borrower_name,
        ];

        $deviceClient->clearUnlock();
        $deviceClient->refresh()->loadMissing(['assetItem.asset', 'assetItem.location']);
        $label = $deviceClient->assetItem?->displayLabel() ?? "Device #{$deviceClient->id}";

        ActivityLogger::log(
            'api.device_unlock_cleared',
            "Mencabut Mode Khusus via API pada {$label}",
            $deviceClient,
            $prev,
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'data' => $this->formatDevice($deviceClient),
        ]);
    }

    public function roomUnlock(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'devices:control')) {
            return $denied;
        }

        $validated = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'mode' => ['nullable', 'string', Rule::in([DeviceClient::UNLOCK_MODE_ASSIGNED, DeviceClient::UNLOCK_MODE_EVENT])],
            'borrower_name' => ['required', 'string', 'max:150'],
            'borrower_group' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'until' => ['nullable', 'date', 'after:now'],
        ]);

        $location = Location::query()->findOrFail((int) $validated['location_id']);
        $until = filled($validated['until'] ?? null)
            ? Carbon::parse((string) $validated['until'])
            : now()->addHours((int) ($validated['hours'] ?? 4));
        $mode = $validated['mode'] ?? DeviceClient::UNLOCK_MODE_EVENT;
        $borrowerName = trim((string) $validated['borrower_name']);
        $borrowerGroup = filled($validated['borrower_group'] ?? null) ? trim((string) $validated['borrower_group']) : null;
        $note = filled($validated['note'] ?? null) ? trim((string) $validated['note']) : null;

        $affected = DeviceClient::query()
            ->where('is_active', true)
            ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $location->id))
            ->update([
                'unlock_mode' => $mode,
                'unlock_borrower_name' => $borrowerName,
                'unlock_borrower_group' => $borrowerGroup,
                'unlock_note' => $note,
                'unlock_until' => $until,
            ]);

        ActivityLogger::log(
            'api.device_room_unlock_enabled',
            "Mengaktifkan Mode Khusus massal via API di {$location->label} ({$affected} PC aktif) — {$borrowerName}",
            null,
            [
                'location_id' => $location->id,
                'location_label' => $location->label,
                'affected_count' => $affected,
                'unlock_mode' => $mode,
                'unlock_borrower_name' => $borrowerName,
                'unlock_until' => $until->toIso8601String(),
            ],
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'location' => ['id' => $location->id, 'key' => $location->key, 'label' => $location->label],
            'affected_count' => $affected,
            'unlock' => [
                'mode' => $mode,
                'borrower_name' => $borrowerName,
                'borrower_group' => $borrowerGroup,
                'note' => $note,
                'until' => $until->toIso8601String(),
            ],
        ]);
    }

    public function clearRoomUnlock(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'devices:control')) {
            return $denied;
        }

        $validated = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
        ]);

        $location = Location::query()->findOrFail((int) $validated['location_id']);

        $affected = DeviceClient::query()
            ->where('is_active', true)
            ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $location->id))
            ->update([
                'unlock_mode' => null,
                'unlock_borrower_name' => null,
                'unlock_borrower_group' => null,
                'unlock_note' => null,
                'unlock_until' => null,
            ]);

        ActivityLogger::log(
            'api.device_room_unlock_cleared',
            "Mencabut Mode Khusus massal via API di {$location->label} ({$affected} PC aktif)",
            null,
            [
                'location_id' => $location->id,
                'location_label' => $location->label,
                'affected_count' => $affected,
            ],
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'location' => ['id' => $location->id, 'key' => $location->key, 'label' => $location->label],
            'affected_count' => $affected,
        ]);
    }

    public function updatePolicy(Request $request, DeviceClient $deviceClient): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'devices:control')) {
            return $denied;
        }

        $validated = $request->validate([
            'tracking_level_override' => ['sometimes', 'nullable', 'integer', 'in:0,1,2,3'],
            'auth_mode_override' => ['sometimes', 'nullable', 'string', Rule::in([DeviceClient::AUTH_MODE_NIS_ONLY, DeviceClient::AUTH_MODE_PASSWORD])],
            'require_ddmm_override' => ['sometimes', 'nullable', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $updates = [];
        foreach (['tracking_level_override', 'auth_mode_override', 'require_ddmm_override', 'is_active'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = $validated[$field];
            }
        }

        if ($updates !== []) {
            $deviceClient->update($updates);
        }

        $deviceClient->refresh()->loadMissing(['assetItem.asset', 'assetItem.location']);
        $label = $deviceClient->assetItem?->displayLabel() ?? "Device #{$deviceClient->id}";

        ActivityLogger::log(
            'api.device_policy_updated',
            "Memperbarui kebijakan Lab Agent via API untuk {$label}",
            $deviceClient,
            $updates,
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'data' => $this->formatDevice($deviceClient),
        ]);
    }

    public function updateGlobalPolicy(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'devices:control')) {
            return $denied;
        }

        $validated = $request->validate([
            'agent_auth_mode' => ['sometimes', 'string', Rule::in([DeviceClient::AUTH_MODE_NIS_ONLY, DeviceClient::AUTH_MODE_PASSWORD])],
            'agent_default_level' => ['sometimes', 'integer', 'in:0,1,2,3'],
            'agent_popup_required' => ['sometimes', 'boolean'],
            'agent_sync_interval_sec' => ['sometimes', 'integer', 'min:60', 'max:1800'],
            'agent_require_ddmm' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('agent_auth_mode', $validated)) {
            Setting::set('agent_auth_mode', (string) $validated['agent_auth_mode']);
        }
        if (array_key_exists('agent_default_level', $validated)) {
            Setting::set('agent_default_level', (string) $validated['agent_default_level']);
        }
        if (array_key_exists('agent_popup_required', $validated)) {
            Setting::set('agent_popup_required', $validated['agent_popup_required'] ? '1' : '0');
        }
        if (array_key_exists('agent_sync_interval_sec', $validated)) {
            Setting::set('agent_sync_interval_sec', (string) $validated['agent_sync_interval_sec']);
        }
        if (array_key_exists('agent_require_ddmm', $validated)) {
            Setting::set('agent_require_ddmm', $validated['agent_require_ddmm'] ? '1' : '0');
        }

        ActivityLogger::log(
            'api.device_global_policy_updated',
            'Memperbarui kebijakan global Lab Agent via API',
            null,
            $validated,
            $request->user(),
        );

        return response()->json([
            'ok' => true,
            'policy' => [
                'agent_auth_mode' => (string) Setting::get('agent_auth_mode', DeviceClient::AUTH_MODE_NIS_ONLY),
                'agent_default_level' => (int) Setting::get('agent_default_level', DeviceClient::LEVEL_TIMELINE),
                'agent_popup_required' => Setting::boolean('agent_popup_required', true),
                'agent_sync_interval_sec' => max(30, (int) Setting::get('agent_sync_interval_sec', 180)),
                'agent_require_ddmm' => Setting::boolean('agent_require_ddmm', false),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDevice(DeviceClient $client): array
    {
        return [
            'id' => $client->id,
            'client_uid' => $client->client_uid,
            'asset_item_id' => $client->asset_item_id,
            'asset_qr' => $client->assetItem?->nomor_seri_atau_qr,
            'asset_name' => $client->assetItem?->asset?->nama_alat,
            'location' => $client->assetItem?->location ? [
                'id' => $client->assetItem->location->id,
                'key' => $client->assetItem->location->key,
                'label' => $client->assetItem->location->label,
            ] : null,
            'is_active' => (bool) $client->is_active,
            'hostname' => $client->hostname,
            'os_version' => $client->os_version,
            'last_ip' => $client->last_ip,
            'last_mac' => $client->last_mac,
            'agent_version' => $client->agent_version,
            'last_seen_at' => $client->last_seen_at?->toIso8601String(),
            'tracking_level_override' => $client->tracking_level_override,
            'effective_tracking_level' => $client->effectiveTrackingLevel(),
            'auth_mode_override' => $client->auth_mode_override,
            'effective_auth_mode' => $client->effectiveAuthMode(),
            'unlock' => $client->activeUnlockPayload(),
            'hardware_alert' => $client->hardware_alert,
            'hardware_current' => $client->hardware_current,
        ];
    }
}
