<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\DeviceClient;
use App\Models\DeviceUsageSession;
use App\Models\Location;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class DeviceUsageReportService
{
    /**
     * @param  array<string, mixed>  $rawFilters
     * @return array<string, mixed>
     */
    public function buildReport(array $rawFilters = []): array
    {
        $filters = $this->normalizeFilters($rawFilters);

        $query = DeviceUsageSession::query()
            ->with(['assetItem.asset', 'assetItem.location', 'deviceClient'])
            ->orderByDesc('started_at')
            ->orderByDesc('id');

        if ($filters['from_carbon'] instanceof Carbon) {
            $query->where('started_at', '>=', $filters['from_carbon']->copy()->startOfDay());
        }

        if ($filters['to_carbon'] instanceof Carbon) {
            $query->where('started_at', '<=', $filters['to_carbon']->copy()->endOfDay());
        }

        if ($filters['location_id'] !== null) {
            $locId = $filters['location_id'];
            $query->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $locId));
        }

        if ($filters['device_client_id'] !== null) {
            $query->where('device_client_id', $filters['device_client_id']);
        }

        if ($filters['borrower_group'] !== null) {
            $query->where('borrower_group', $filters['borrower_group']);
        }

        if ($filters['search'] !== null) {
            $like = '%'.mb_strtolower($filters['search']).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(borrower_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(borrower_code, "")) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(purpose, "")) LIKE ?', [$like]);
            });
        }

        $sessions = $query->get();

        // Hitung kejadian anti-tamper dalam rentang tanggal & cakupan ruangan/perangkat yang sama
        $tamperByClient = [];
        $tamperCount = 0;

        $scopedClientIds = null;
        if ($filters['device_client_id'] !== null) {
            $scopedClientIds = [$filters['device_client_id']];
        } elseif ($filters['location_id'] !== null) {
            $scopedClientIds = DeviceClient::query()
                ->whereHas('assetItem', fn (Builder $q) => $q->where('location_id', $filters['location_id']))
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        if ($scopedClientIds === null || $scopedClientIds !== []) {
            $tamperQuery = ActivityLog::query()
                ->where('action', 'device_agent.tamper_detected');

            if ($filters['from_carbon'] instanceof Carbon) {
                $tamperQuery->where('created_at', '>=', $filters['from_carbon']->copy()->startOfDay());
            }

            if ($filters['to_carbon'] instanceof Carbon) {
                $tamperQuery->where('created_at', '<=', $filters['to_carbon']->copy()->endOfDay());
            }

            if ($scopedClientIds !== null) {
                $tamperQuery->whereIn('subject_id', $scopedClientIds);
            }

            $tamperLogs = $tamperQuery->get(['subject_id']);
            $tamperCount = $tamperLogs->count();

            foreach ($tamperLogs as $log) {
                $cid = (int) ($log->subject_id ?? 0);
                if ($cid > 0) {
                    $tamperByClient[$cid] = ($tamperByClient[$cid] ?? 0) + 1;
                }
            }
        }

        // Petakan device_client_id -> location_id untuk menghitung anti-tamper per ruangan
        $tamperByLocation = [];
        if ($tamperByClient !== []) {
            $clientLocs = DeviceClient::query()
                ->with('assetItem:id,location_id')
                ->whereIn('id', array_keys($tamperByClient))
                ->get(['id', 'asset_item_id']);

            foreach ($clientLocs as $dc) {
                $locKey = (int) ($dc->assetItem?->location_id ?? 0);
                $tamperByLocation[$locKey] = ($tamperByLocation[$locKey] ?? 0) + ($tamperByClient[(int) $dc->id] ?? 0);
            }
        }

        $totalSessions = $sessions->count();
        $totalMinutes = 0;
        $totalActiveMinutes = 0;
        $totalIdleMinutes = 0;
        $forceLogoutCount = 0;
        $uniqueUsersMap = [];

        $rooms = [];
        $devices = [];
        $groups = [];
        $sessionRows = [];

        foreach ($sessions as $s) {
            $duration = max(0, (int) $s->duration_minutes);
            $activeMin = max(0, (int) $s->active_minutes);
            $idleMin = max(0, (int) $s->idle_minutes);
            $isForceLogout = $s->end_reason === DeviceUsageSession::END_REASON_FORCE_LOGOUT;

            $totalMinutes += $duration;
            $totalActiveMinutes += $activeMin;
            $totalIdleMinutes += $idleMin;
            if ($isForceLogout) {
                $forceLogoutCount++;
            }

            $userKey = self::userIdentityKey($s->borrower_code, $s->borrower_name, $s->borrower_group);
            $uniqueUsersMap[$userKey] = true;

            $locId = (int) ($s->assetItem?->location_id ?? 0);
            $locLabel = (string) ($s->assetItem?->location?->label ?? 'Tanpa Ruangan');
            $dcId = (int) ($s->device_client_id ?? 0);
            $assetQr = (string) ($s->assetItem?->nomor_seri_atau_qr ?? '-');
            $assetName = (string) ($s->assetItem?->asset?->nama_alat ?? 'PC / Laptop TJKT');
            $hostname = (string) ($s->deviceClient?->hostname ?? '-');
            $groupLabel = filled($s->borrower_group) ? trim((string) $s->borrower_group) : 'Tanpa Grup';

            // Rekap per ruangan
            if (! isset($rooms[$locId])) {
                $rooms[$locId] = [
                    'location_id' => $locId,
                    'location_label' => $locLabel,
                    'devices_set' => [],
                    'users_set' => [],
                    'session_count' => 0,
                    'total_minutes' => 0,
                    'active_minutes' => 0,
                    'idle_minutes' => 0,
                    'force_logout_count' => 0,
                    'tamper_count' => (int) ($tamperByLocation[$locId] ?? 0),
                ];
            }
            $rooms[$locId]['devices_set'][$dcId > 0 ? $dcId : $assetQr] = true;
            $rooms[$locId]['users_set'][$userKey] = true;
            $rooms[$locId]['session_count']++;
            $rooms[$locId]['total_minutes'] += $duration;
            $rooms[$locId]['active_minutes'] += $activeMin;
            $rooms[$locId]['idle_minutes'] += $idleMin;
            if ($isForceLogout) {
                $rooms[$locId]['force_logout_count']++;
            }

            // Rekap per perangkat
            $devKey = $dcId > 0 ? 'dc_'.$dcId : 'item_'.(int) ($s->asset_item_id ?? 0);
            if (! isset($devices[$devKey])) {
                $devices[$devKey] = [
                    'device_client_id' => $dcId,
                    'asset_qr' => $assetQr,
                    'asset_name' => $assetName,
                    'hostname' => $hostname,
                    'location_label' => $locLabel,
                    'users_set' => [],
                    'session_count' => 0,
                    'total_minutes' => 0,
                    'active_minutes' => 0,
                    'idle_minutes' => 0,
                    'force_logout_count' => 0,
                    'tamper_count' => $dcId > 0 ? (int) ($tamperByClient[$dcId] ?? 0) : 0,
                    'last_used_at' => $s->started_at?->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i') ?? '-',
                ];
            }
            $devices[$devKey]['users_set'][$userKey] = true;
            $devices[$devKey]['session_count']++;
            $devices[$devKey]['total_minutes'] += $duration;
            $devices[$devKey]['active_minutes'] += $activeMin;
            $devices[$devKey]['idle_minutes'] += $idleMin;
            if ($isForceLogout) {
                $devices[$devKey]['force_logout_count']++;
            }

            // Rekap per kelas / grup
            if (! isset($groups[$groupLabel])) {
                $groups[$groupLabel] = [
                    'group' => $groupLabel,
                    'users_set' => [],
                    'session_count' => 0,
                    'total_minutes' => 0,
                ];
            }
            $groups[$groupLabel]['users_set'][$userKey] = true;
            $groups[$groupLabel]['session_count']++;
            $groups[$groupLabel]['total_minutes'] += $duration;

            $sessionRows[] = [
                'id' => (int) $s->id,
                'started_at' => $s->started_at?->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i') ?? '-',
                'ended_at' => $s->ended_at ? $s->ended_at->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i') : 'Aktif',
                'asset_qr' => $assetQr,
                'asset_name' => $assetName,
                'hostname' => $hostname,
                'location_label' => $locLabel,
                'borrower_name' => (string) $s->borrower_name,
                'borrower_code' => (string) ($s->borrower_code ?: '-'),
                'borrower_group' => (string) ($s->borrower_group ?: '-'),
                'purpose' => (string) ($s->purpose ?: '-'),
                'duration_minutes' => $duration,
                'active_minutes' => $activeMin,
                'idle_minutes' => $idleMin,
                'tracking_level' => (int) $s->tracking_level,
                'sync_source' => (string) ($s->sync_source ?: '-'),
                'end_reason' => (string) $s->end_reason,
                'end_reason_label' => self::endReasonLabel((string) $s->end_reason),
            ];
        }

        $roomRecap = collect($rooms)
            ->map(function (array $r): array {
                return [
                    'location_id' => $r['location_id'],
                    'location_label' => $r['location_label'],
                    'device_count' => count($r['devices_set']),
                    'session_count' => $r['session_count'],
                    'unique_users' => count($r['users_set']),
                    'total_minutes' => $r['total_minutes'],
                    'total_hours' => round($r['total_minutes'] / 60, 2),
                    'active_minutes' => $r['active_minutes'],
                    'idle_minutes' => $r['idle_minutes'],
                    'force_logout_count' => $r['force_logout_count'],
                    'tamper_count' => $r['tamper_count'],
                ];
            })
            ->sortBy([
                ['total_minutes', 'desc'],
                ['location_label', 'asc'],
            ])
            ->values()
            ->all();

        $deviceRecap = collect($devices)
            ->map(function (array $d): array {
                return [
                    'device_client_id' => $d['device_client_id'],
                    'asset_qr' => $d['asset_qr'],
                    'asset_name' => $d['asset_name'],
                    'hostname' => $d['hostname'],
                    'location_label' => $d['location_label'],
                    'session_count' => $d['session_count'],
                    'unique_users' => count($d['users_set']),
                    'total_minutes' => $d['total_minutes'],
                    'total_hours' => round($d['total_minutes'] / 60, 2),
                    'active_minutes' => $d['active_minutes'],
                    'idle_minutes' => $d['idle_minutes'],
                    'force_logout_count' => $d['force_logout_count'],
                    'tamper_count' => $d['tamper_count'],
                    'last_used_at' => $d['last_used_at'],
                ];
            })
            ->sortBy([
                ['location_label', 'asc'],
                ['asset_qr', 'asc'],
            ])
            ->values()
            ->all();

        $groupRecap = collect($groups)
            ->map(function (array $g): array {
                return [
                    'group' => $g['group'],
                    'session_count' => $g['session_count'],
                    'unique_users' => count($g['users_set']),
                    'total_minutes' => $g['total_minutes'],
                    'total_hours' => round($g['total_minutes'] / 60, 2),
                ];
            })
            ->sortBy([
                ['total_minutes', 'desc'],
                ['group', 'asc'],
            ])
            ->values()
            ->all();

        $locationLabel = 'Semua Ruangan';
        if ($filters['location_id'] !== null) {
            $loc = Location::query()->find($filters['location_id']);
            $locationLabel = $loc ? (string) $loc->label : 'Ruangan #'.$filters['location_id'];
        }

        $deviceLabel = 'Semua Perangkat';
        if ($filters['device_client_id'] !== null) {
            $dc = DeviceClient::query()->with('assetItem.asset')->find($filters['device_client_id']);
            $deviceLabel = $dc?->assetItem?->displayLabel() ?? 'Perangkat #'.$filters['device_client_id'];
        }

        return [
            'filters' => [
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
                'location_id' => $filters['location_id'],
                'device_client_id' => $filters['device_client_id'],
                'borrower_group' => $filters['borrower_group'],
                'search' => $filters['search'],
                'location_label' => $locationLabel,
                'device_label' => $deviceLabel,
                'period_label' => $this->buildPeriodLabel($filters['from_carbon'], $filters['to_carbon']),
            ],
            'kpi' => [
                'total_sessions' => $totalSessions,
                'total_minutes' => $totalMinutes,
                'total_hours' => round($totalMinutes / 60, 2),
                'total_duration_label' => self::formatMinutes($totalMinutes),
                'total_active_minutes' => $totalActiveMinutes,
                'total_idle_minutes' => $totalIdleMinutes,
                'unique_users' => count($uniqueUsersMap),
                'force_logout_count' => $forceLogoutCount,
                'tamper_count' => $tamperCount,
                'active_devices_count' => count($deviceRecap),
            ],
            'room_recap' => $roomRecap,
            'device_recap' => $deviceRecap,
            'group_recap' => $groupRecap,
            'sessions' => $sessionRows,
        ];
    }

    public static function endReasonLabel(string $reason): string
    {
        return match ($reason) {
            DeviceUsageSession::END_REASON_ACTIVE => 'Aktif',
            DeviceUsageSession::END_REASON_NORMAL => 'Normal',
            DeviceUsageSession::END_REASON_SWITCH_USER => 'Ganti Pengguna',
            DeviceUsageSession::END_REASON_SHUTDOWN => 'Shutdown',
            DeviceUsageSession::END_REASON_SLEEP => 'Sleep',
            DeviceUsageSession::END_REASON_UNCLEAN_RECOVERY => 'Pemulihan Tidak Normal',
            DeviceUsageSession::END_REASON_UNLOCK_EXPIRED => 'Mode Khusus Selesai',
            DeviceUsageSession::END_REASON_FORCE_LOGOUT => 'Logout Paksa',
            default => $reason !== '' ? $reason : '-',
        };
    }

    public static function formatMinutes(int $minutes): string
    {
        $safe = max(0, $minutes);
        $hours = intdiv($safe, 60);
        $rem = $safe % 60;

        if ($hours === 0) {
            return "{$rem} mnt";
        }

        if ($rem === 0) {
            return "{$hours} jam";
        }

        return "{$hours} jam {$rem} mnt";
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{
     *   date_from: ?string,
     *   date_to: ?string,
     *   from_carbon: ?Carbon,
     *   to_carbon: ?Carbon,
     *   location_id: ?int,
     *   device_client_id: ?int,
     *   borrower_group: ?string,
     *   search: ?string
     * }
     */
    private function normalizeFilters(array $raw): array
    {
        $fromCarbon = $this->parseDate($raw['date_from'] ?? null);
        $toCarbon = $this->parseDate($raw['date_to'] ?? null);

        if ($fromCarbon !== null && $toCarbon !== null && $fromCarbon->gt($toCarbon)) {
            [$fromCarbon, $toCarbon] = [$toCarbon, $fromCarbon];
        }

        $locId = is_numeric($raw['location_id'] ?? null) ? (int) $raw['location_id'] : 0;
        $dcId = is_numeric($raw['device_client_id'] ?? null) ? (int) $raw['device_client_id'] : 0;
        $group = trim((string) ($raw['borrower_group'] ?? ''));
        $search = trim((string) ($raw['search'] ?? ''));

        return [
            'date_from' => $fromCarbon?->format('Y-m-d'),
            'date_to' => $toCarbon?->format('Y-m-d'),
            'from_carbon' => $fromCarbon,
            'to_carbon' => $toCarbon,
            'location_id' => $locId > 0 ? $locId : null,
            'device_client_id' => $dcId > 0 ? $dcId : null,
            'borrower_group' => $group !== '' ? mb_substr($group, 0, 80) : null,
            'search' => $search !== '' ? mb_substr($search, 0, 120) : null,
        ];
    }

    private function parseDate(mixed $value): ?Carbon
    {
        $str = trim((string) ($value ?? ''));
        if ($str === '') {
            return null;
        }

        try {
            return Carbon::parse($str);
        } catch (\Throwable) {
            return null;
        }
    }

    private function buildPeriodLabel(?Carbon $from, ?Carbon $to): string
    {
        if ($from !== null && $to !== null) {
            $fromStr = InventoryReportService::formatIndonesianDate(\Illuminate\Support\Carbon::instance($from));
            $toStr = InventoryReportService::formatIndonesianDate(\Illuminate\Support\Carbon::instance($to));

            return $from->isSameDay($to) ? $fromStr : "{$fromStr} – {$toStr}";
        }

        if ($from !== null) {
            return 'Mulai '.InventoryReportService::formatIndonesianDate(\Illuminate\Support\Carbon::instance($from));
        }

        if ($to !== null) {
            return 'Sampai '.InventoryReportService::formatIndonesianDate(\Illuminate\Support\Carbon::instance($to));
        }

        return 'Semua Periode';
    }

    private static function userIdentityKey(?string $code, string $name, ?string $group): string
    {
        $cleanCode = mb_strtolower(trim((string) ($code ?? '')));
        if ($cleanCode !== '' && $cleanCode !== '-') {
            return 'code:'.$cleanCode;
        }

        return 'name:'.mb_strtolower(trim($name)).'|'.mb_strtolower(trim((string) ($group ?? '')));
    }
}
