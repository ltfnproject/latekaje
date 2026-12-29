<?php

namespace App\Http\Controllers\Api;

use App\Filament\Pages\DeviceMonitor;
use App\Http\Controllers\Controller;
use App\Models\DamageTicket;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Member;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\DamageTicketService;
use App\Services\DeviceAgentReleaseService;
use App\Services\DeviceAgentService;
use App\Services\DeviceRealtimeBroadcaster;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DeviceAgentController extends Controller
{
    public function bootstrap(Request $request): JsonResponse
    {
        $client = $this->deviceClient($request);
        $this->touchClientPresence($client, $request);
        $client->loadMissing(['assetItem.asset', 'assetItem.location']);

        $requireDdmm = $client->effectiveRequireDdmm();
        $authMode = $client->effectiveAuthMode();
        $entries = $this->activeDirectoryEntries();
        $directoryVersion = $this->computeDirectoryVersion($client, $requireDdmm, $authMode, $entries);

        $release = DeviceAgentReleaseService::currentRelease();
        $releasePayload = ($release !== null && $release['exists'] && is_file($release['path']))
            ? [
                'version' => $release['version'],
                'sha256' => $release['sha256'],
                'size' => $release['size'],
                'download_url' => url('/api/device/release/download'),
            ]
            : null;

        $locId = $client->assetItem?->location_id;
        $realtimePayload = null;
        if (DeviceRealtimeBroadcaster::isEnabled()) {
            $scheme = trim((string) config('broadcasting.connections.reverb.public.scheme', ''));
            if ($scheme === '') {
                $scheme = (string) (parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https');
            }
            $host = trim((string) config('broadcasting.connections.reverb.public.host', ''));
            if ($host === '') {
                $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: $request->getHost());
            }
            $configuredPort = config('broadcasting.connections.reverb.public.port');
            $port = ($configuredPort !== null && $configuredPort !== '')
                ? (int) $configuredPort
                : ($scheme === 'https' ? 443 : 80);

            $channels = ["private-device.{$client->client_uid}"];
            if ($locId !== null) {
                $channels[] = "private-device-room.{$locId}";
            }

            $realtimePayload = [
                'enabled' => true,
                'app_key' => (string) config('broadcasting.connections.reverb.key'),
                'host' => $host,
                'port' => $port,
                'scheme' => $scheme,
                'auth_path' => '/api/device/broadcasting/auth',
                'channels' => $channels,
            ];
        }

        DeviceRealtimeBroadcaster::notifyMonitorUpdated('bootstrap', $client->id);

        return response()->json([
            'device' => [
                'client_uid' => $client->client_uid,
                'asset_item_id' => $client->asset_item_id,
                'location_id' => $locId,
                'asset_qr' => $client->assetItem?->nomor_seri_atau_qr,
                'asset_name' => $client->assetItem?->asset?->nama_alat,
                'location' => $client->assetItem?->location?->label,
            ],
            'policy' => [
                'tracking_level' => $client->effectiveTrackingLevel(),
                'auth_mode' => $authMode,
                'policy_hash' => $client->policyHash(),
                'require_ddmm' => $requireDdmm,
                'popup_required' => Setting::boolean('agent_popup_required', true),
                'sync_interval_sec' => max(30, (int) Setting::get('agent_sync_interval_sec', 180)),
                'technician_pin_hash' => Setting::get('agent_technician_pin_hash'),
                'device_salt' => $client->device_salt,
                'unlock' => $client->activeUnlockPayload(),
                'screen_lock' => $client->activeScreenLockPayload(),
                'force_logout_at' => $client->force_logout_at?->toIso8601String(),
            ],
            'realtime' => $realtimePayload,
            'release' => $releasePayload,
            'directory_version' => $directoryVersion,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function broadcastingAuth(Request $request): JsonResponse
    {
        $client = $this->deviceClient($request);
        $client->loadMissing('assetItem');

        $validated = $request->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/'],
            'channel_name' => ['required', 'string', 'max:120'],
        ]);

        $key = (string) config('broadcasting.connections.reverb.key', '');
        $secret = (string) config('broadcasting.connections.reverb.secret', '');

        if (config('broadcasting.default') !== 'reverb' || $key === '' || $secret === '') {
            return response()->json([
                'message' => 'Layanan realtime Reverb tidak aktif.',
            ], 503);
        }

        $channelName = (string) $validated['channel_name'];
        $allowedChannels = ["private-device.{$client->client_uid}"];
        if ($client->assetItem?->location_id !== null) {
            $allowedChannels[] = "private-device-room.{$client->assetItem->location_id}";
        }

        if (! in_array($channelName, $allowedChannels, true)) {
            return response()->json([
                'message' => 'Akses channel ditolak untuk perangkat ini.',
            ], 403);
        }

        $socketId = (string) $validated['socket_id'];
        $sig = hash_hmac('sha256', "{$socketId}:{$channelName}", $secret);

        return response()->json([
            'auth' => "{$key}:{$sig}",
        ]);
    }

    public function poll(Request $request): JsonResponse
    {
        $client = $this->deviceClient($request);
        $this->touchClientPresence($client, $request);

        if ($request->boolean('idle')) {
            DeviceUsageSession::query()
                ->where('device_client_id', $client->id)
                ->whereNull('ended_at')
                ->where('end_reason', DeviceUsageSession::END_REASON_ACTIVE)
                ->where('started_at', '<', now()->subSeconds(30))
                ->get(['id', 'started_at', 'updated_at'])
                ->each(function (DeviceUsageSession $stale): void {
                    $stale->update([
                        'ended_at' => $stale->updated_at ?? $stale->started_at ?? now(),
                        'end_reason' => DeviceUsageSession::END_REASON_UNCLEAN_RECOVERY,
                    ]);
                });
        }

        $releaseVersion = trim((string) Setting::get('agent_release_version', ''));

        return response()->json([
            'policy_hash' => $client->policyHash(),
            'auth_mode' => $client->effectiveAuthMode(),
            'tracking_level' => $client->effectiveTrackingLevel(),
            'require_ddmm' => $client->effectiveRequireDdmm(),
            'popup_required' => Setting::boolean('agent_popup_required', true),
            'sync_interval_sec' => max(30, (int) Setting::get('agent_sync_interval_sec', 180)),
            'unlock' => $client->activeUnlockPayload(),
            'screen_lock' => $client->activeScreenLockPayload(),
            'force_logout_at' => $client->force_logout_at?->toIso8601String(),
            'release_version' => $releaseVersion !== '' ? $releaseVersion : null,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function verifyLogin(Request $request): JsonResponse
    {
        $this->deviceClient($request);

        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:100'],
        ]);

        $id = mb_strtolower(trim((string) $validated['identifier']));
        $password = (string) $validated['password'];
        $genericError = 'NIS / Username atau password tidak sesuai.';

        if ($id === '' || $password === '') {
            return response()->json(['ok' => false, 'message' => $genericError], 422);
        }

        $escapedPrefix = addcslashes($id, '%_\\').'@%';

        $candidateUsers = User::query()
            ->with('member:id,code,name,group,member_type,aktif')
            ->where(function ($q) use ($id, $escapedPrefix): void {
                $q->whereRaw('LOWER(COALESCE(code, "")) = ?', [$id])
                    ->orWhereRaw('LOWER(email) = ?', [$id])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$escapedPrefix])
                    ->orWhereHas('member', fn ($mq) => $mq->whereRaw('LOWER(code) = ?', [$id]));
            })
            ->get();

        $matchedUsers = $candidateUsers->filter(function (User $u) use ($id): bool {
            if (filled($u->code) && mb_strtolower(trim((string) $u->code)) === $id) {
                return true;
            }
            if ($u->member !== null && filled($u->member->code) && mb_strtolower(trim((string) $u->member->code)) === $id) {
                return true;
            }
            $emailLower = mb_strtolower(trim((string) $u->email));
            if ($emailLower === $id) {
                return true;
            }

            return $this->extractUsername($u->email) === $id;
        })->values();

        if ($matchedUsers->isNotEmpty()) {
            foreach ($matchedUsers as $user) {
                if (! $user->is_active) {
                    continue;
                }
                if ($user->member !== null && ! $user->member->aktif) {
                    continue;
                }
                if (! Hash::check($password, (string) $user->password)) {
                    continue;
                }

                $username = $this->extractUsername($user->email);

                if ($user->member !== null) {
                    return response()->json([
                        'ok' => true,
                        'member' => [
                            'code' => trim((string) $user->member->code),
                            'username' => $username,
                            'name' => (string) $user->member->name,
                            'group' => $user->member->group,
                            'member_type' => $user->member->member_type,
                        ],
                    ]);
                }

                $code = filled($user->code)
                    ? trim((string) $user->code)
                    : (string) ($username ?? '');

                $groupLabel = match ($user->role) {
                    'superadmin' => 'SUPER ADMIN',
                    'admin' => 'KKK TJKT',
                    'staff' => 'TOOLMAN',
                    default => strtoupper((string) $user->role),
                };

                return response()->json([
                    'ok' => true,
                    'member' => [
                        'code' => $code,
                        'username' => $username,
                        'name' => (string) $user->name,
                        'group' => $groupLabel,
                        'member_type' => (string) $user->role,
                    ],
                ]);
            }

            return response()->json(['ok' => false, 'message' => $genericError], 422);
        }

        // Fallback untuk Member aktif yang belum tertaut akun User
        $member = Member::query()
            ->with('user:id,member_id,is_active')
            ->where('aktif', true)
            ->whereRaw('LOWER(code) = ?', [$id])
            ->first();

        if ($member !== null && $member->user === null) {
            $defaultPassword = $member->defaultInitialPassword();
            if ($defaultPassword !== '' && hash_equals($defaultPassword, $password)) {
                return response()->json([
                    'ok' => true,
                    'member' => [
                        'code' => trim((string) $member->code),
                        'username' => null,
                        'name' => (string) $member->name,
                        'group' => $member->group,
                        'member_type' => $member->member_type,
                    ],
                ]);
            }
        }

        return response()->json(['ok' => false, 'message' => $genericError], 422);
    }

    public function directory(Request $request): JsonResponse|Response
    {
        $client = $this->deviceClient($request);
        $requireDdmm = $client->effectiveRequireDdmm();
        $authMode = $client->effectiveAuthMode();
        $entries = $this->activeDirectoryEntries();
        $version = $this->computeDirectoryVersion($client, $requireDdmm, $authMode, $entries);
        $etag = '"'.$version.'"';

        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
        if ($ifNoneMatch !== '') {
            $normalized = trim(preg_replace('/^W\//', '', $ifNoneMatch) ?? '', " \t\n\r\0\x0B\"");
            if ($normalized !== '' && hash_equals($version, $normalized)) {
                return response('', 304)->header('ETag', $etag);
            }
        }

        $includePasswordFallback = $authMode === DeviceClient::AUTH_MODE_PASSWORD;

        $items = $entries->map(function (array $entry) use ($client, $requireDdmm, $includePasswordFallback): array {
            $row = [
                'code' => $entry['code'],
                'username' => $entry['username'],
                'name' => $entry['name'],
                'group' => $entry['group'],
                'member_type' => $entry['member_type'],
            ];

            if ($requireDdmm && $entry['birth_date'] !== null) {
                $verifyHash = DeviceAgentService::buildVerifyHash(
                    (string) $entry['code'],
                    $entry['birth_date'],
                    (string) $client->device_salt,
                );
                if ($verifyHash !== null) {
                    $row['verify_hash'] = $verifyHash;
                }
            }

            if ($includePasswordFallback && $entry['birth_date'] !== null) {
                $fallbackHash = DeviceAgentService::buildPasswordFallbackHash(
                    (string) $entry['code'],
                    $entry['birth_date'],
                    (string) $client->device_salt,
                );
                if ($fallbackHash !== null) {
                    $row['password_fallback_hash'] = $fallbackHash;
                }
            }

            return $row;
        })->values()->all();

        return response()
            ->json([
                'directory_version' => $version,
                'auth_mode' => $authMode,
                'require_ddmm' => $requireDdmm,
                'members' => $items,
            ])
            ->header('ETag', $etag);
    }

    public function downloadRelease(Request $request): BinaryFileResponse
    {
        $this->deviceClient($request);

        $release = DeviceAgentReleaseService::currentRelease();
        if ($release === null || ! $release['exists'] || ! is_file($release['path'])) {
            abort(404, 'Rilis LATEKAJE-Agent.exe belum tersedia di server.');
        }

        $response = response()->download($release['path'], $release['filename'], [
            'Content-Type' => 'application/octet-stream',
            'X-Release-Version' => $release['version'],
            'X-Release-Sha256' => $release['sha256'],
            'X-Content-Type-Options' => 'nosniff',
        ]);

        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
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

        DeviceRealtimeBroadcaster::notifyMonitorUpdated('session_synced', $client->id);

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

    public function tamperAlert(Request $request): JsonResponse
    {
        $client = $this->deviceClient($request);
        $this->touchClientPresence($client, $request);

        $validated = $request->validate([
            'event' => ['nullable', 'string', Rule::in(['process_killed', 'service_stopped'])],
            'last_borrower_name' => ['nullable', 'string', 'max:150'],
            'last_borrower_code' => ['nullable', 'string', 'max:64'],
            'last_borrower_group' => ['nullable', 'string', 'max:80'],
            'detected_at' => ['nullable', 'date'],
            'revived' => ['nullable', 'boolean'],
        ]);

        $event = (string) ($validated['event'] ?? 'process_killed');
        $lastBorrowerName = filled($validated['last_borrower_name'] ?? null)
            ? trim((string) $validated['last_borrower_name'])
            : null;
        $lastBorrowerCode = filled($validated['last_borrower_code'] ?? null)
            ? trim((string) $validated['last_borrower_code'])
            : null;
        $lastBorrowerGroup = filled($validated['last_borrower_group'] ?? null)
            ? trim((string) $validated['last_borrower_group'])
            : null;
        $detectedAt = filled($validated['detected_at'] ?? null)
            ? Carbon::parse((string) $validated['detected_at'])
            : now();
        $revived = array_key_exists('revived', $validated) && $validated['revived'] !== null
            ? (bool) $validated['revived']
            : true;

        $client->loadMissing(['assetItem.asset', 'assetItem.location']);

        $assetQr = (string) ($client->assetItem?->nomor_seri_atau_qr ?? "UNIT-{$client->asset_item_id}");
        $assetName = (string) ($client->assetItem?->asset?->nama_alat ?? 'PC / Laptop TJKT');
        $location = (string) ($client->assetItem?->location?->label ?? '-');

        $descUser = $lastBorrowerName !== null
            ? "pengguna terakhir: {$lastBorrowerName}"
            : 'Belum check-in / Layar Kunci';

        ActivityLogger::log(
            'device_agent.tamper_detected',
            "Anti-Tamper ({$event}) pada {$assetQr} — {$assetName} ({$descUser})",
            $client,
            [
                'device_client_id' => $client->id,
                'asset_qr' => $assetQr,
                'asset_name' => $assetName,
                'location' => $location,
                'event' => $event,
                'last_borrower_name' => $lastBorrowerName,
                'last_borrower_code' => $lastBorrowerCode,
                'last_borrower_group' => $lastBorrowerGroup,
                'detected_at' => $detectedAt->toIso8601String(),
                'revived' => $revived,
            ],
        );

        $waDispatched = false;
        $waThrottled = false;

        if (Setting::boolean('agent_tamper_wa_enabled', true) && Setting::boolean('gowa_enabled')) {
            $cooldownKey = "device_tamper_wa_cooldown:{$client->id}";
            $cooldownMinutes = DeviceMonitor::tamperWaCooldownMinutes();
            if (Cache::add($cooldownKey, true, now()->addMinutes($cooldownMinutes))) {
                if ($lastBorrowerName !== null) {
                    $detailParts = array_values(array_filter(
                        [$lastBorrowerGroup, $lastBorrowerCode],
                        fn (?string $v): bool => $v !== null && $v !== '',
                    ));
                    $userLabel = $detailParts !== []
                        ? "{$lastBorrowerName} (".implode(' / ', $detailParts).')'
                        : $lastBorrowerName;
                } else {
                    $userLabel = 'Belum check-in / Layar Kunci';
                }

                if ($event === 'service_stopped') {
                    $statusText = $revived
                        ? 'Layanan Watchdog dihentikan paksa dan telah dihidupkan ulang otomatis.'
                        : 'Layanan Watchdog dihentikan paksa dan belum berhasil dihidupkan ulang otomatis.';
                } else {
                    $statusText = $revived
                        ? 'Agent dimatikan paksa (Task Manager / taskkill) dan telah dihidupkan ulang otomatis.'
                        : 'Agent dimatikan paksa (Task Manager / taskkill) dan belum berhasil dihidupkan ulang otomatis.';
                }

                $detectedWib = $detectedAt->copy()->setTimezone('Asia/Jakarta')->format('d M Y H:i').' WIB';
                $waMessage = implode("\n", [
                    "Unit: {$assetQr} — {$assetName}",
                    "Lokasi: {$location}",
                    "Pengguna Terakhir: {$userLabel}",
                    "Status: {$statusText}",
                    "Waktu Deteksi: {$detectedWib}",
                ]);

                $customTarget = trim((string) Setting::get('agent_tamper_wa_target', ''));
                $artisanParams = array_filter([
                    'message' => $waMessage,
                    '--title' => 'PERINGATAN ANTI-TAMPER LAB TJKT',
                    '--target' => $customTarget !== '' ? $customTarget : null,
                ], fn ($v): bool => $v !== null);

                Artisan::call('system:notify-wa', $artisanParams);
                $waDispatched = true;
            } else {
                $waThrottled = true;
            }
        }

        DeviceRealtimeBroadcaster::notifyMonitorUpdated('tamper_alert', $client->id);

        return response()->json([
            'ok' => true,
            'logged' => true,
            'wa_dispatched' => $waDispatched,
            'wa_throttled' => $waThrottled,
        ]);
    }

    private function deviceClient(Request $request): DeviceClient
    {
        $client = $request->attributes->get('device_client');
        abort_unless($client instanceof DeviceClient, 401, 'Perangkat belum terautentikasi.');

        return $client;
    }

    private function touchClientPresence(DeviceClient $client, Request $request): void
    {
        $rawVersion = trim((string) ($request->header('X-Agent-Version') ?: $request->query('v', '')));
        $agentVersion = mb_substr(preg_replace('/[^0-9A-Za-z.\-_]/', '', $rawVersion) ?? '', 0, 32);

        $thresholdSec = DeviceMonitor::offlineThresholdSeconds();
        $presenceThrottleSec = min(20, max(10, intdiv($thresholdSec, 3)));
        $needsLastSeen = $client->last_seen_at === null || $client->last_seen_at->lt(now()->subSeconds($presenceThrottleSec));
        $needsVersion = $agentVersion !== '' && $agentVersion !== (string) ($client->agent_version ?? '');

        if (! $needsLastSeen && ! $needsVersion) {
            return;
        }

        $updates = [];

        if ($needsLastSeen) {
            $updates['last_seen_at'] = now();
        }

        if ($needsVersion) {
            $updates['agent_version'] = $agentVersion;
        }

        $ip = trim((string) $request->ip());
        if ($ip !== '' && ($client->last_ip === null || $client->last_ip === '' || $client->last_ip !== $ip)) {
            $updates['last_ip'] = mb_substr($ip, 0, 45);
        }

        if ($updates !== []) {
            $client->update($updates);
        }
    }

    /**
     * Kumpulkan seluruh Member aktif + User pengelola aktif (superadmin/admin/staff) tanpa duplikasi.
     *
     * @return Collection<int, array{source: string, id: int, code: string, username: ?string, name: string, group: ?string, member_type: ?string, birth_date: mixed, updated_at: string}>
     */
    private function activeDirectoryEntries(): Collection
    {
        $members = Member::query()
            ->with('user:id,member_id,email,is_active,updated_at')
            ->where('aktif', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'group', 'member_type', 'birth_date', 'updated_at']);

        $staffUsers = User::query()
            ->where('is_active', true)
            ->whereIn('role', ['superadmin', 'admin', 'staff'])
            ->orderBy('name')
            ->get(['id', 'member_id', 'code', 'name', 'email', 'role', 'updated_at']);

        $staffByCode = [];
        foreach ($staffUsers as $su) {
            if (filled($su->code)) {
                $staffByCode[strtolower(trim((string) $su->code))] = $su;
            }
        }

        $coveredMemberIds = [];
        $coveredCodes = [];
        $entries = [];

        foreach ($members as $member) {
            $code = trim((string) $member->code);
            if ($code === '') {
                continue;
            }

            $codeLower = strtolower($code);
            $linkedUser = $member->user;
            if ($linkedUser === null && isset($staffByCode[$codeLower])) {
                $linkedUser = $staffByCode[$codeLower];
            }

            $username = $this->extractUsername($linkedUser?->email);
            $updatedAt = $member->updated_at?->toIso8601String() ?? '';
            if ($linkedUser?->updated_at) {
                $updatedAt .= '|'.$linkedUser->updated_at->toIso8601String();
            }

            $entries[] = [
                'source' => 'member',
                'id' => (int) $member->id,
                'code' => $code,
                'username' => $username,
                'name' => (string) $member->name,
                'group' => $member->group,
                'member_type' => $member->member_type,
                'birth_date' => $member->birth_date,
                'updated_at' => $updatedAt,
            ];

            $coveredMemberIds[(int) $member->id] = true;
            $coveredCodes[$codeLower] = true;
        }

        foreach ($staffUsers as $user) {
            if ($user->member_id !== null && isset($coveredMemberIds[(int) $user->member_id])) {
                continue;
            }

            $username = $this->extractUsername($user->email);
            $code = filled($user->code)
                ? trim((string) $user->code)
                : (string) ($username ?? '');

            if ($code === '') {
                continue;
            }

            $codeLower = strtolower($code);
            if (isset($coveredCodes[$codeLower])) {
                continue;
            }

            $groupLabel = match ($user->role) {
                'superadmin' => 'SUPER ADMIN',
                'admin' => 'KKK TJKT',
                'staff' => 'TOOLMAN',
                default => strtoupper((string) $user->role),
            };

            $entries[] = [
                'source' => 'user',
                'id' => (int) $user->id,
                'code' => $code,
                'username' => $username,
                'name' => (string) $user->name,
                'group' => $groupLabel,
                'member_type' => (string) $user->role,
                'birth_date' => null,
                'updated_at' => $user->updated_at?->toIso8601String() ?? '',
            ];

            $coveredCodes[$codeLower] = true;
        }

        return collect($entries)->sortBy([
            fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']),
            fn (array $a, array $b): int => strcasecmp($a['code'], $b['code']),
        ])->values();
    }

    private function extractUsername(?string $email): ?string
    {
        if (! filled($email)) {
            return null;
        }

        $prefix = trim((string) Str::before(trim((string) $email), '@'));

        return $prefix !== '' ? Str::lower($prefix) : null;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $entries
     */
    private function computeDirectoryVersion(
        DeviceClient $client,
        bool $requireDdmm,
        string $authMode,
        Collection $entries,
    ): string {
        $includePasswordFallback = $authMode === DeviceClient::AUTH_MODE_PASSWORD;

        $fingerprint = $entries->map(fn (array $entry): string => implode('|', [
            (string) $entry['source'],
            (string) $entry['id'],
            (string) $entry['code'],
            (string) ($entry['username'] ?? ''),
            (string) $entry['name'],
            (string) ($entry['group'] ?? ''),
            (string) ($entry['member_type'] ?? ''),
            $requireDdmm && $entry['birth_date'] instanceof \DateTimeInterface
                ? $entry['birth_date']->format('dm')
                : '',
            $includePasswordFallback && $entry['birth_date'] instanceof \DateTimeInterface
                ? $entry['birth_date']->format('dmY')
                : '',
            (string) $entry['updated_at'],
        ]))->implode(';');

        $payload = ($requireDdmm ? '1' : '0').'|'.$authMode.'|'.($client->device_salt ?? '').'|'.$fingerprint;

        return substr(hash('sha256', $payload), 0, 32);
    }
}
