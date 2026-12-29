<?php

namespace App\Services;

use App\Models\AssetItem;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Member;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DeviceAgentService
{
    public const TOKEN_PREFIX = 'lkdev_';

    /**
     * Daftarkan atau pair ulang unit AssetItem sebagai DeviceClient.
     *
     * @return array{client: DeviceClient, plain_token: string}
     *
     * @throws ValidationException
     */
    public static function registerOrPair(
        AssetItem $item,
        ?int $trackingLevelOverride = null,
        ?bool $requireDdmmOverride = null,
        ?string $authModeOverride = null,
    ): array {
        if ($item->isRetired()) {
            throw ValidationException::withMessages([
                'asset_item_id' => 'Unit berstatus Afkir tidak dapat didaftarkan ke LATEKAJE Lab Agent.',
            ]);
        }

        if ($trackingLevelOverride !== null) {
            $trackingLevelOverride = max(
                DeviceClient::LEVEL_SESSION_ONLY,
                min(DeviceClient::LEVEL_TIMELINE_DOMAIN, $trackingLevelOverride)
            );
        }

        if ($authModeOverride !== null && ! in_array($authModeOverride, [DeviceClient::AUTH_MODE_NIS_ONLY, DeviceClient::AUTH_MODE_PASSWORD], true)) {
            $authModeOverride = null;
        }

        $plainToken = self::generatePlainToken();
        $tokenHash = hash('sha256', $plainToken);
        $salt = bin2hex(random_bytes(32));

        $client = DB::transaction(function () use ($item, $tokenHash, $salt, $trackingLevelOverride, $requireDdmmOverride, $authModeOverride): DeviceClient {
            $existing = DeviceClient::query()->where('asset_item_id', $item->id)->first();

            if ($existing) {
                $existing->update([
                    'device_token_hash' => $tokenHash,
                    'device_salt' => $salt,
                    'tracking_level_override' => $trackingLevelOverride,
                    'require_ddmm_override' => $requireDdmmOverride,
                    'auth_mode_override' => $authModeOverride,
                    'is_active' => true,
                ]);
                $client = $existing->fresh();
            } else {
                $client = DeviceClient::create([
                    'asset_item_id' => $item->id,
                    'client_uid' => (string) Str::uuid(),
                    'device_token_hash' => $tokenHash,
                    'device_salt' => $salt,
                    'tracking_level_override' => $trackingLevelOverride,
                    'require_ddmm_override' => $requireDdmmOverride,
                    'auth_mode_override' => $authModeOverride,
                    'is_active' => true,
                ]);
            }

            ActivityLogger::log(
                'device_client.registered',
                "Mendaftarkan perangkat Lab Agent untuk {$item->displayLabel()}",
                $client,
                [
                    'asset_item_id' => $item->id,
                    'client_uid' => $client->client_uid,
                    'tracking_level_override' => $trackingLevelOverride,
                    'require_ddmm_override' => $requireDdmmOverride,
                    'auth_mode_override' => $authModeOverride,
                ],
            );

            return $client;
        });

        return [
            'client' => $client,
            'plain_token' => $plainToken,
        ];
    }

    /**
     * Rotasi token & salt perangkat secara aman.
     */
    public static function rotateToken(DeviceClient $client): string
    {
        $plainToken = self::generatePlainToken();
        $tokenHash = hash('sha256', $plainToken);
        $salt = bin2hex(random_bytes(32));

        DB::transaction(function () use ($client, $tokenHash, $salt): void {
            $client->update([
                'device_token_hash' => $tokenHash,
                'device_salt' => $salt,
                'is_active' => true,
            ]);

            $client->loadMissing('assetItem.asset');
            $label = $client->assetItem?->displayLabel() ?? "Unit #{$client->asset_item_id}";

            ActivityLogger::log(
                'device_client.token_rotated',
                "Merotasi token Lab Agent untuk {$label}",
                $client,
                [
                    'asset_item_id' => $client->asset_item_id,
                    'client_uid' => $client->client_uid,
                ],
            );
        });

        return $plainToken;
    }

    /**
     * Bangun HMAC-SHA256 verifikasi offline 4 digit tanggal lahir (DDMM) tanpa membocorkan birth_date.
     */
    public static function buildVerifyHash(
        string $memberCode,
        Carbon|\DateTimeInterface|string|null $birthDate,
        string $deviceSalt,
    ): ?string {
        $normalizedCode = strtolower(trim($memberCode));
        if ($normalizedCode === '' || $deviceSalt === '' || $birthDate === null) {
            return null;
        }

        if ($birthDate instanceof \DateTimeInterface) {
            $ddmm = $birthDate->format('dm');
        } else {
            $raw = trim($birthDate);
            if ($raw === '') {
                return null;
            }
            try {
                $ddmm = Carbon::parse($raw)->format('dm');
            } catch (\Throwable) {
                return null;
            }
        }

        return hash_hmac('sha256', $normalizedCode.':'.$ddmm, $deviceSalt);
    }

    /**
     * Bangun HMAC-SHA256 verifikasi fallback offline 8 digit tanggal lahir (DDMMYYYY)
     * tanpa pernah membocorkan birth_date plaintext atau bcrypt users.password.
     */
    public static function buildPasswordFallbackHash(
        string $memberCode,
        Carbon|\DateTimeInterface|string|null $birthDate,
        string $deviceSalt,
    ): ?string {
        $normalizedCode = strtolower(trim($memberCode));
        if ($normalizedCode === '' || $deviceSalt === '' || $birthDate === null) {
            return null;
        }

        if ($birthDate instanceof \DateTimeInterface) {
            $ddmmyyyy = $birthDate->format('dmY');
        } else {
            $raw = trim($birthDate);
            if ($raw === '') {
                return null;
            }
            try {
                $ddmmyyyy = Carbon::parse($raw)->format('dmY');
            } catch (\Throwable) {
                return null;
            }
        }

        return hash_hmac('sha256', $normalizedCode.':'.$ddmmyyyy, $deviceSalt);
    }

    /**
     * Bandingkan snapshot hardware terbaru terhadap baseline untuk mendeteksi pengurangan komponen / disk kritis.
     *
     * @param  array<string, mixed>|null  $baseline
     * @param  array<string, mixed>  $current
     */
    public static function evaluateHardwareAlert(?array $baseline, array $current): ?string
    {
        $alerts = [];

        if (
            is_array($baseline)
            && isset($baseline['ram_gb'], $current['ram_gb'])
            && is_numeric($baseline['ram_gb'])
            && is_numeric($current['ram_gb'])
        ) {
            $baseRam = (float) $baseline['ram_gb'];
            $currRam = (float) $current['ram_gb'];
            if (($baseRam - $currRam) > 0.5) {
                $alerts[] = sprintf(
                    'RAM berkurang dari %s GB ke %s GB',
                    self::formatNumber($baseRam),
                    self::formatNumber($currRam)
                );
            }
        }

        if (
            is_array($baseline)
            && isset($baseline['disk_total_gb'], $current['disk_total_gb'])
            && is_numeric($baseline['disk_total_gb'])
            && is_numeric($current['disk_total_gb'])
        ) {
            $baseDisk = (float) $baseline['disk_total_gb'];
            $currDisk = (float) $current['disk_total_gb'];
            if (($baseDisk - $currDisk) > 5.0) {
                $alerts[] = sprintf(
                    'Kapasitas disk berkurang dari %s GB ke %s GB',
                    self::formatNumber($baseDisk),
                    self::formatNumber($currDisk)
                );
            }
        }

        if (
            isset($current['disk_free_percent'])
            && is_numeric($current['disk_free_percent'])
            && (float) $current['disk_free_percent'] < 10.0
        ) {
            $alerts[] = 'Sisa ruang disk kritis (< 10%)';
        }

        if ($alerts === []) {
            return null;
        }

        return mb_substr(implode(' · ', $alerts), 0, 255);
    }

    /**
     * Sinkronisasi telemetry perangkat & batch sesi penggunaan secara idempoten.
     *
     * @param  array<string, mixed>|null  $telemetry
     * @param  array<int, array<string, mixed>>  $sessions
     * @return array{accepted_uuids: array<int, string>, hardware_alert: ?string}
     */
    public static function syncSessions(
        DeviceClient $client,
        ?array $telemetry,
        array $sessions,
        ?string $requestIp = null,
    ): array {
        $now = now();

        $updates = [
            'last_seen_at' => $now,
        ];

        $ipCandidate = is_array($telemetry) && filled($telemetry['ip'] ?? null)
            ? trim((string) $telemetry['ip'])
            : ($requestIp ? trim($requestIp) : null);
        if ($ipCandidate !== null && $ipCandidate !== '') {
            $updates['last_ip'] = mb_substr($ipCandidate, 0, 45);
        }

        if (is_array($telemetry)) {
            if (filled($telemetry['mac'] ?? null)) {
                $normalizedMac = AssetItem::normalizeMacAddress((string) $telemetry['mac']);
                if ($normalizedMac !== null) {
                    $updates['last_mac'] = $normalizedMac;
                }
            }

            if (filled($telemetry['hostname'] ?? null)) {
                $updates['hostname'] = mb_substr(trim((string) $telemetry['hostname']), 0, 120);
            }

            if (filled($telemetry['os_version'] ?? null)) {
                $updates['os_version'] = mb_substr(trim((string) $telemetry['os_version']), 0, 120);
            }

            if (filled($telemetry['agent_version'] ?? null)) {
                $updates['agent_version'] = mb_substr(trim((string) $telemetry['agent_version']), 0, 32);
            }

            $sanitizedTelemetry = self::sanitizeTelemetry($telemetry);
            $updates['hardware_current'] = $sanitizedTelemetry;

            $baseline = is_array($client->hardware_baseline) ? $client->hardware_baseline : null;
            if (empty($baseline) && (isset($sanitizedTelemetry['ram_gb']) || isset($sanitizedTelemetry['disk_total_gb']))) {
                $baseline = array_filter([
                    'ram_gb' => $sanitizedTelemetry['ram_gb'] ?? null,
                    'disk_total_gb' => $sanitizedTelemetry['disk_total_gb'] ?? null,
                    'cpu' => $sanitizedTelemetry['cpu'] ?? null,
                ], fn ($v) => $v !== null);
                $updates['hardware_baseline'] = $baseline;
            }

            $updates['hardware_alert'] = self::evaluateHardwareAlert($baseline, $sanitizedTelemetry);
        }

        $client->update($updates);
        $client->refresh();

        $acceptedUuids = [];
        $incomingActiveUuids = [];
        $latestIncomingStartedAt = null;

        foreach ($sessions as $row) {
            if (! is_array($row)) {
                continue;
            }

            $uuid = trim((string) ($row['session_uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }

            // Keamanan anti-cross-device hijack: jangan pernah menimpa sesi milik perangkat lain
            $existing = DeviceUsageSession::query()
                ->where('session_uuid', $uuid)
                ->first();

            if ($existing && (int) $existing->device_client_id !== (int) $client->id) {
                continue;
            }

            $borrowerCode = filled($row['borrower_code'] ?? null)
                ? mb_substr(trim((string) $row['borrower_code']), 0, 64)
                : null;

            $memberId = null;
            if ($borrowerCode !== null && strtoupper($borrowerCode) !== 'TEKNISI') {
                $memberId = Member::query()
                    ->where('code', $borrowerCode)
                    ->value('id');
            }

            $trackingLevel = isset($row['tracking_level']) && is_numeric($row['tracking_level'])
                ? max(DeviceClient::LEVEL_SESSION_ONLY, min(DeviceClient::LEVEL_TIMELINE_DOMAIN, (int) $row['tracking_level']))
                : $client->effectiveTrackingLevel();

            $endReason = is_string($row['end_reason'] ?? null) && in_array($row['end_reason'], DeviceUsageSession::END_REASONS, true)
                ? $row['end_reason']
                : DeviceUsageSession::END_REASON_ACTIVE;

            $syncSource = is_string($row['sync_source'] ?? null) && in_array($row['sync_source'], DeviceUsageSession::SYNC_SOURCES, true)
                ? $row['sync_source']
                : DeviceUsageSession::SYNC_SOURCE_ONLINE;

            $startedAt = Carbon::parse($row['started_at']);
            $endedAt = filled($row['ended_at'] ?? null) ? Carbon::parse($row['ended_at']) : null;

            DeviceUsageSession::updateOrCreate(
                ['session_uuid' => $uuid],
                [
                    'device_client_id' => $client->id,
                    'asset_item_id' => $client->asset_item_id,
                    'member_id' => $memberId,
                    'borrower_code' => $borrowerCode,
                    'borrower_name' => mb_substr(trim((string) ($row['borrower_name'] ?? 'Pengguna')), 0, 150),
                    'borrower_group' => filled($row['borrower_group'] ?? null)
                        ? mb_substr(trim((string) $row['borrower_group']), 0, 80)
                        : null,
                    'purpose' => filled($row['purpose'] ?? null)
                        ? mb_substr(trim((string) $row['purpose']), 0, 255)
                        : null,
                    'tracking_level' => $trackingLevel,
                    'started_at' => $startedAt,
                    'ended_at' => $endedAt,
                    'duration_minutes' => max(0, (int) ($row['duration_minutes'] ?? 0)),
                    'active_minutes' => max(0, (int) ($row['active_minutes'] ?? 0)),
                    'idle_minutes' => max(0, (int) ($row['idle_minutes'] ?? 0)),
                    'end_reason' => $endReason,
                    'sync_source' => $syncSource,
                    'app_summary' => isset($row['app_summary']) && is_array($row['app_summary'])
                        ? self::sanitizeAppSummary($row['app_summary'])
                        : null,
                    'timeline' => isset($row['timeline']) && is_array($row['timeline'])
                        ? self::sanitizeTimeline($row['timeline'])
                        : null,
                    'domains' => isset($row['domains']) && is_array($row['domains'])
                        ? self::sanitizeDomains($row['domains'])
                        : null,
                    'usb_events' => isset($row['usb_events']) && is_array($row['usb_events'])
                        ? self::sanitizeUsbEvents($row['usb_events'])
                        : null,
                    'telemetry_snapshot' => isset($row['telemetry_snapshot']) && is_array($row['telemetry_snapshot'])
                        ? self::sanitizeTelemetry($row['telemetry_snapshot'])
                        : null,
                    'synced_at' => $now,
                ]
            );

            $acceptedUuids[] = $uuid;

            if ($endedAt === null && $endReason === DeviceUsageSession::END_REASON_ACTIVE) {
                $incomingActiveUuids[] = $uuid;
            }

            if ($latestIncomingStartedAt === null || $startedAt->gt($latestIncomingStartedAt)) {
                $latestIncomingStartedAt = $startedAt;
            }
        }

        if ($latestIncomingStartedAt !== null) {
            $staleQuery = DeviceUsageSession::query()
                ->where('device_client_id', $client->id)
                ->whereNull('ended_at')
                ->where('end_reason', DeviceUsageSession::END_REASON_ACTIVE)
                ->where('started_at', '<', $latestIncomingStartedAt);

            if ($incomingActiveUuids !== []) {
                $staleQuery->whereNotIn('session_uuid', $incomingActiveUuids);
            }

            $staleQuery->get(['id', 'started_at', 'updated_at'])
                ->each(function (DeviceUsageSession $stale) use ($now): void {
                    $stale->update([
                        'ended_at' => $stale->updated_at ?? $stale->started_at ?? $now,
                        'end_reason' => DeviceUsageSession::END_REASON_UNCLEAN_RECOVERY,
                    ]);
                });
        }

        return [
            'accepted_uuids' => $acceptedUuids,
            'hardware_alert' => $client->hardware_alert,
        ];
    }

    /**
     * Kosongkan detail log (timeline, domains, usb_events) untuk sesi lebih tua dari retensi
     * sambil tetap mempertahankan ringkasan sesi (siapa, kapan, durasi, app_summary).
     */
    public static function pruneOldSessionDetails(?int $retentionDays = null): int
    {
        $days = $retentionDays ?? (int) Setting::get('agent_retention_days', 180);
        $days = max(1, $days);
        $cutoff = now()->subDays($days);

        return DeviceUsageSession::query()
            ->where('started_at', '<', $cutoff)
            ->where(function ($query): void {
                $query->whereNotNull('timeline')
                    ->orWhereNotNull('domains')
                    ->orWhereNotNull('usb_events');
            })
            ->update([
                'timeline' => null,
                'domains' => null,
                'usb_events' => null,
            ]);
    }

    /**
     * Ekstrak host domain saja (tanpa skema, path, query, fragment, atau port) maks 120 karakter.
     */
    public static function sanitizeDomainHost(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $candidate = str_contains($trimmed, '://') ? $trimmed : 'https://'.$trimmed;
        $host = parse_url($candidate, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            $host = preg_split('/[\/\?#:\s]/', $trimmed)[0] ?? '';
        }

        $host = strtolower(trim($host, " .\t\n\r\0\x0B"));

        return mb_substr($host, 0, 120);
    }

    private static function generatePlainToken(): string
    {
        return self::TOKEN_PREFIX.bin2hex(random_bytes(32));
    }

    private static function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * @param  array<string, mixed>  $telemetry
     * @return array<string, mixed>
     */
    private static function sanitizeTelemetry(array $telemetry): array
    {
        $allowed = [];

        foreach (['ram_gb', 'disk_total_gb', 'disk_free_gb', 'disk_free_percent', 'battery_percent'] as $numericKey) {
            if (isset($telemetry[$numericKey]) && is_numeric($telemetry[$numericKey])) {
                $allowed[$numericKey] = round((float) $telemetry[$numericKey], 2);
            }
        }

        if (array_key_exists('battery_charging', $telemetry) && $telemetry['battery_charging'] !== null) {
            $allowed['battery_charging'] = (bool) $telemetry['battery_charging'];
        }

        foreach (['cpu' => 160, 'hostname' => 120, 'os_version' => 120, 'agent_version' => 32, 'ip' => 45] as $strKey => $maxLen) {
            if (filled($telemetry[$strKey] ?? null)) {
                $allowed[$strKey] = mb_substr(trim((string) $telemetry[$strKey]), 0, $maxLen);
            }
        }

        if (filled($telemetry['mac'] ?? null)) {
            $normalizedMac = AssetItem::normalizeMacAddress((string) $telemetry['mac']);
            if ($normalizedMac !== null) {
                $allowed['mac'] = $normalizedMac;
            }
        }

        return $allowed;
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private static function sanitizeAppSummary(array $items): array
    {
        $result = [];
        foreach (array_slice($items, 0, 100) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $app = mb_substr(trim((string) ($item['app'] ?? '')), 0, 120);
            if ($app === '') {
                continue;
            }
            $result[] = [
                'app' => $app,
                'minutes' => max(0, (int) ($item['minutes'] ?? 0)),
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private static function sanitizeTimeline(array $items): array
    {
        $result = [];
        foreach (array_slice($items, 0, 500) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $result[] = [
                'start' => mb_substr(trim((string) ($item['start'] ?? '')), 0, 32),
                'end' => mb_substr(trim((string) ($item['end'] ?? '')), 0, 32),
                'app' => mb_substr(trim((string) ($item['app'] ?? '')), 0, 120),
                'title' => mb_substr(trim((string) ($item['title'] ?? '')), 0, 160),
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private static function sanitizeDomains(array $items): array
    {
        $result = [];
        foreach (array_slice($items, 0, 200) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $domain = self::sanitizeDomainHost((string) ($item['domain'] ?? ''));
            if ($domain === '') {
                continue;
            }
            $result[] = [
                'domain' => $domain,
                'minutes' => max(0, (int) ($item['minutes'] ?? 0)),
                'visits' => max(0, (int) ($item['visits'] ?? 0)),
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private static function sanitizeUsbEvents(array $items): array
    {
        $result = [];
        foreach (array_slice($items, 0, 100) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $result[] = [
                'at' => mb_substr(trim((string) ($item['at'] ?? '')), 0, 32),
                'action' => mb_substr(trim((string) ($item['action'] ?? '')), 0, 32),
                'label' => mb_substr(trim((string) ($item['label'] ?? '')), 0, 160),
            ];
        }

        return $result;
    }

    /**
     * Tutup sesi berstatus aktif pada perangkat offline sebagai Logout Paksa.
     *
     * @param  array<int, int>  $deviceClientIds
     */
    public static function closeActiveSessionsAsForceLogout(array $deviceClientIds, Carbon $now): int
    {
        if ($deviceClientIds === []) {
            return 0;
        }

        $openSessions = DeviceUsageSession::query()
            ->whereIn('device_client_id', $deviceClientIds)
            ->whereNull('ended_at')
            ->where('end_reason', DeviceUsageSession::END_REASON_ACTIVE)
            ->get(['id', 'started_at']);

        foreach ($openSessions as $session) {
            $duration = $session->started_at !== null
                ? max(0, (int) $session->started_at->diffInMinutes($now))
                : 0;

            $session->update([
                'ended_at' => $now,
                'duration_minutes' => $duration,
                'end_reason' => DeviceUsageSession::END_REASON_FORCE_LOGOUT,
            ]);
        }

        return $openSessions->count();
    }
}
