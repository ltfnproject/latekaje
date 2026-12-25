<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DamageTicket;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Member;
use App\Models\Setting;
use App\Services\DamageTicketService;
use App\Services\DeviceAgentService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class DeviceAgentController extends Controller
{
    public function bootstrap(Request $request): JsonResponse
    {
        $client = $this->deviceClient($request);
        $client->loadMissing(['assetItem.asset', 'assetItem.location']);

        $requireDdmm = $client->effectiveRequireDdmm();
        $members = $this->activeMembers();
        $directoryVersion = $this->computeDirectoryVersion($client, $requireDdmm, $members);

        return response()->json([
            'device' => [
                'client_uid' => $client->client_uid,
                'asset_item_id' => $client->asset_item_id,
                'asset_qr' => $client->assetItem?->nomor_seri_atau_qr,
                'asset_name' => $client->assetItem?->asset?->nama_alat,
                'location' => $client->assetItem?->location?->label,
            ],
            'policy' => [
                'tracking_level' => $client->effectiveTrackingLevel(),
                'require_ddmm' => $requireDdmm,
                'popup_required' => Setting::boolean('agent_popup_required', true),
                'sync_interval_sec' => max(30, (int) Setting::get('agent_sync_interval_sec', 180)),
                'technician_pin_hash' => Setting::get('agent_technician_pin_hash'),
                'device_salt' => $client->device_salt,
            ],
            'directory_version' => $directoryVersion,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function directory(Request $request): JsonResponse|Response
    {
        $client = $this->deviceClient($request);
        $requireDdmm = $client->effectiveRequireDdmm();
        $members = $this->activeMembers();
        $version = $this->computeDirectoryVersion($client, $requireDdmm, $members);
        $etag = '"'.$version.'"';

        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
        if ($ifNoneMatch !== '') {
            $normalized = trim(preg_replace('/^W\//', '', $ifNoneMatch) ?? '', " \t\n\r\0\x0B\"");
            if ($normalized !== '' && hash_equals($version, $normalized)) {
                return response('', 304)->header('ETag', $etag);
            }
        }

        $items = $members->map(function (Member $member) use ($client, $requireDdmm): array {
            $row = [
                'code' => $member->code,
                'name' => $member->name,
                'group' => $member->group,
                'member_type' => $member->member_type,
            ];

            if ($requireDdmm) {
                $row['verify_hash'] = DeviceAgentService::buildVerifyHash(
                    (string) $member->code,
                    $member->birth_date,
                    (string) $client->device_salt,
                );
            }

            return $row;
        })->values()->all();

        return response()
            ->json([
                'directory_version' => $version,
                'require_ddmm' => $requireDdmm,
                'members' => $items,
            ])
            ->header('ETag', $etag);
    }

    public function syncSessions(Request $request): JsonResponse
    {
        $client = $this->deviceClient($request);

        $validated = $request->validate([
            'telemetry' => ['nullable', 'array'],
            'telemetry.ram_gb' => ['nullable', 'numeric', 'min:0'],
            'telemetry.disk_total_gb' => ['nullable', 'numeric', 'min:0'],
            'telemetry.disk_free_gb' => ['nullable', 'numeric', 'min:0'],
            'telemetry.disk_free_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'telemetry.battery_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'telemetry.battery_charging' => ['nullable', 'boolean'],
            'telemetry.cpu' => ['nullable', 'string', 'max:160'],
            'telemetry.hostname' => ['nullable', 'string', 'max:120'],
            'telemetry.os_version' => ['nullable', 'string', 'max:120'],
            'telemetry.agent_version' => ['nullable', 'string', 'max:32'],
            'telemetry.ip' => ['nullable', 'string', 'max:45'],
            'telemetry.mac' => ['nullable', 'string', 'max:32'],
            'sessions' => ['required', 'array', 'max:50'],
            'sessions.*.session_uuid' => ['required', 'uuid'],
            'sessions.*.borrower_code' => ['nullable', 'string', 'max:64'],
            'sessions.*.borrower_name' => ['required', 'string', 'max:150'],
            'sessions.*.borrower_group' => ['nullable', 'string', 'max:80'],
            'sessions.*.purpose' => ['nullable', 'string', 'max:255'],
            'sessions.*.tracking_level' => ['required', 'integer', 'between:0,3'],
            'sessions.*.started_at' => ['required', 'date'],
            'sessions.*.ended_at' => ['nullable', 'date'],
            'sessions.*.duration_minutes' => ['nullable', 'integer', 'min:0'],
            'sessions.*.active_minutes' => ['nullable', 'integer', 'min:0'],
            'sessions.*.idle_minutes' => ['nullable', 'integer', 'min:0'],
            'sessions.*.end_reason' => ['nullable', 'string', Rule::in(DeviceUsageSession::END_REASONS)],
            'sessions.*.sync_source' => ['nullable', 'string', Rule::in(DeviceUsageSession::SYNC_SOURCES)],
            'sessions.*.app_summary' => ['nullable', 'array'],
            'sessions.*.timeline' => ['nullable', 'array'],
            'sessions.*.domains' => ['nullable', 'array'],
            'sessions.*.usb_events' => ['nullable', 'array'],
            'sessions.*.telemetry_snapshot' => ['nullable', 'array'],
        ]);

        $result = DeviceAgentService::syncSessions(
            $client,
            $validated['telemetry'] ?? null,
            $validated['sessions'],
            $request->ip(),
        );

        return response()->json([
            'ok' => true,
            'accepted_uuids' => $result['accepted_uuids'],
            'hardware_alert' => $result['hardware_alert'],
        ]);
    }

    public function damageReport(Request $request): JsonResponse
    {
        $client = $this->deviceClient($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:1000'],
            'severity' => ['nullable', 'string', Rule::in([
                DamageTicket::SEVERITY_LOW,
                DamageTicket::SEVERITY_MEDIUM,
                DamageTicket::SEVERITY_HIGH,
            ])],
            'borrower_code' => ['nullable', 'string', 'max:64'],
            'borrower_name' => ['nullable', 'string', 'max:150'],
        ]);

        $actor = null;
        $borrowerCode = filled($validated['borrower_code'] ?? null)
            ? trim((string) $validated['borrower_code'])
            : null;
        $borrowerName = filled($validated['borrower_name'] ?? null)
            ? trim((string) $validated['borrower_name'])
            : null;

        if ($borrowerCode !== null && strtoupper($borrowerCode) !== 'TEKNISI') {
            $member = Member::query()
                ->with('user')
                ->where('code', $borrowerCode)
                ->first();
            $actor = $member?->user;
        }

        $descriptionParts = [];
        if ($borrowerName !== null || $borrowerCode !== null) {
            $reporterLabel = trim(($borrowerName ?? 'Pengguna').($borrowerCode ? " ({$borrowerCode})" : ''));
            $descriptionParts[] = "[LATEKAJE Lab Agent] Pelapor: {$reporterLabel}";
        } else {
            $descriptionParts[] = '[LATEKAJE Lab Agent] Laporan langsung dari perangkat';
        }

        if (filled($validated['description'] ?? null)) {
            $descriptionParts[] = trim((string) $validated['description']);
        }

        $ticket = DamageTicketService::createTicket([
            'asset_item_id' => $client->asset_item_id,
            'title' => $validated['title'],
            'description' => implode("\n", $descriptionParts),
            'severity' => $validated['severity'] ?? DamageTicket::SEVERITY_LOW,
        ], $actor);

        return response()->json([
            'ok' => true,
            'ticket_code' => $ticket->ticket_code,
            'ticket_id' => $ticket->id,
            'severity' => $ticket->severity,
            'status' => $ticket->status,
        ], 201);
    }

    private function deviceClient(Request $request): DeviceClient
    {
        $client = $request->attributes->get('device_client');
        abort_unless($client instanceof DeviceClient, 401, 'Perangkat belum terautentikasi.');

        return $client;
    }

    /**
     * @return Collection<int, Member>
     */
    private function activeMembers(): Collection
    {
        return Member::query()
            ->where('aktif', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'group', 'member_type', 'birth_date', 'updated_at']);
    }

    /**
     * @param  Collection<int, Member>  $members
     */
    private function computeDirectoryVersion(DeviceClient $client, bool $requireDdmm, Collection $members): string
    {
        $fingerprint = $members->map(fn (Member $m): string => implode('|', [
            (string) $m->id,
            (string) $m->code,
            (string) $m->name,
            (string) $m->group,
            (string) $m->member_type,
            $requireDdmm ? ($m->birth_date?->format('dm') ?? '') : '',
            $m->updated_at?->toIso8601String() ?? '',
        ]))->implode(';');

        $payload = ($requireDdmm ? '1' : '0').'|'.($client->device_salt ?? '').'|'.$fingerprint;

        return substr(hash('sha256', $payload), 0, 32);
    }
}
