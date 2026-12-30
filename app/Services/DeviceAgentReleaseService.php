<?php

namespace App\Services;

use App\Models\DeviceClient;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

class DeviceAgentReleaseService
{
    public const RELEASE_DIR = 'agent-releases';

    public const MAX_RELEASE_BYTES = 80 * 1024 * 1024; // 80 MB

    public const PACKAGE_CACHE_PREFIX = 'agent_pkg:';

    public const PACKAGE_TTL_MINUTES = 10;

    public static function canAccessMonitor(?User $user): bool
    {
        return $user !== null
            && (bool) $user->is_active
            && in_array($user->role, ['superadmin', 'admin', 'staff'], true);
    }

    public static function canManageSensitive(?User $user): bool
    {
        return $user !== null
            && (bool) $user->is_active
            && in_array($user->role, ['superadmin', 'admin'], true);
    }

    public static function sessionDeleteUnlockedUntil(): ?Carbon
    {
        $raw = trim((string) Setting::get('agent_session_delete_until', ''));
        if ($raw === '') {
            return null;
        }

        try {
            $until = Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }

        return $until->isFuture() ? $until : null;
    }

    public static function isSessionDeleteUnlocked(): bool
    {
        return self::sessionDeleteUnlockedUntil() !== null;
    }

    public static function sessionDeleteUnlockedBy(): string
    {
        return self::isSessionDeleteUnlocked()
            ? (string) Setting::get('agent_session_delete_unlocked_by', '')
            : '';
    }

    public static function canDeleteSessions(?User $user): bool
    {
        return self::canManageSensitive($user) && self::isSessionDeleteUnlocked();
    }

    public static function unlockSessionDelete(int $minutes, User $actor): Carbon
    {
        abort_unless(self::canManageSensitive($actor), 403);

        $safeMinutes = max(5, min(1440, $minutes));
        $until = now()->addMinutes($safeMinutes);

        Setting::set('agent_session_delete_until', $until->toIso8601String());
        Setting::set('agent_session_delete_unlocked_by', (string) $actor->name);

        ActivityLogger::log(
            'device_sessions.delete_unlocked',
            "Membuka akses hapus riwayat sesi perangkat selama {$safeMinutes} menit (s/d {$until->format('d M Y H:i')})",
            null,
            [
                'minutes' => $safeMinutes,
                'until' => $until->toIso8601String(),
            ],
        );

        return $until;
    }

    public static function lockSessionDelete(User $actor): void
    {
        abort_unless(self::canManageSensitive($actor), 403);

        Setting::set('agent_session_delete_until', '');
        Setting::set('agent_session_delete_unlocked_by', '');

        ActivityLogger::log(
            'device_sessions.delete_locked',
            'Mengunci kembali akses hapus riwayat sesi perangkat',
        );
    }

    /**
     * Validasi dan simpan file rilis .exe Windows ke disk privat (storage/app/private/agent-releases/).
     *
     * @return array{version: string, filename: string, relative_path: string, path: string, sha256: string, size: int, changelog: string, uploaded_at: string, exists: bool}
     *
     * @throws ValidationException
     */
    public static function storeRelease(
        UploadedFile $file,
        string $version,
        ?string $changelog = null,
        ?User $actor = null,
    ): array {
        $sanitizedVersion = preg_replace('/[^0-9A-Za-z.\-_]/', '', trim($version)) ?? '';
        $sanitizedVersion = mb_substr($sanitizedVersion, 0, 32);

        if ($sanitizedVersion === '') {
            throw ValidationException::withMessages([
                'releaseVersion' => 'Nomor versi wajib diisi (contoh: 1.0.0).',
            ]);
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        if ($extension !== 'exe') {
            throw ValidationException::withMessages([
                'releaseFile' => 'Hanya file berekstensi .exe yang diperbolehkan.',
            ]);
        }

        $fileSize = (int) ($file->getSize() ?: 0);
        if ($fileSize <= 0 || $fileSize > self::MAX_RELEASE_BYTES) {
            throw ValidationException::withMessages([
                'releaseFile' => 'Ukuran file .exe harus antara 1 byte hingga maksimal 80 MB.',
            ]);
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                'releaseFile' => 'File unggahan tidak dapat dibaca di server.',
            ]);
        }

        // Validasi magic bytes PE header Windows: "MZ" (0x4D 0x5A)
        $handle = @fopen($realPath, 'rb');
        $magic = $handle !== false ? fread($handle, 2) : false;
        if ($handle !== false) {
            fclose($handle);
        }

        if ($magic !== "\x4D\x5A") {
            throw ValidationException::withMessages([
                'releaseFile' => 'File ditolak: header biner PE Windows (MZ / 0x4D 0x5A) tidak valid.',
            ]);
        }

        $filename = "LATEKAJE-Agent-v{$sanitizedVersion}.exe";
        $relativePath = self::RELEASE_DIR.'/'.$filename;
        $disk = Storage::disk('local');

        $previousFilename = trim((string) Setting::get('agent_release_filename', ''));

        $stored = $disk->putFileAs(self::RELEASE_DIR, $file, $filename);
        if (! is_string($stored) || $stored === '') {
            throw new RuntimeException('Gagal menyimpan file rilis ke penyimpanan privat.');
        }

        $fullPath = $disk->path($relativePath);
        $sha256 = (string) hash_file('sha256', $fullPath);
        $actualSize = (int) (@filesize($fullPath) ?: $fileSize);
        $uploadedAt = now()->toIso8601String();
        $cleanChangelog = mb_substr(trim((string) $changelog), 0, 2000);

        Setting::set('agent_release_version', $sanitizedVersion);
        Setting::set('agent_release_filename', $filename);
        Setting::set('agent_release_sha256', $sha256);
        Setting::set('agent_release_size', (string) $actualSize);
        Setting::set('agent_release_changelog', $cleanChangelog);
        Setting::set('agent_release_uploaded_at', $uploadedAt);

        if (
            $previousFilename !== ''
            && $previousFilename !== $filename
            && ! str_contains($previousFilename, '..')
            && ! str_contains($previousFilename, '/')
            && ! str_contains($previousFilename, '\\')
        ) {
            $oldPath = self::RELEASE_DIR.'/'.$previousFilename;
            if ($disk->exists($oldPath)) {
                $disk->delete($oldPath);
            }
        }

        ActivityLogger::log(
            'device_agent.release_uploaded',
            "Mengunggah rilis LATEKAJE-Agent v{$sanitizedVersion} ({$filename})",
            null,
            [
                'version' => $sanitizedVersion,
                'filename' => $filename,
                'sha256' => $sha256,
                'size' => $actualSize,
                'actor_id' => $actor?->id,
            ],
        );

        return self::currentRelease() ?? [
            'version' => $sanitizedVersion,
            'filename' => $filename,
            'relative_path' => $relativePath,
            'path' => $fullPath,
            'sha256' => $sha256,
            'size' => $actualSize,
            'changelog' => $cleanChangelog,
            'uploaded_at' => $uploadedAt,
            'exists' => true,
        ];
    }

    /**
     * Hapus rilis .exe aktif dari penyimpanan privat dan bersihkan metadata.
     */
    public static function deleteRelease(?User $actor = null): bool
    {
        $current = self::currentRelease();
        if ($current === null) {
            return false;
        }

        $disk = Storage::disk('local');
        if ($current['exists']) {
            $disk->delete($current['relative_path']);
        }

        foreach ([
            'agent_release_version',
            'agent_release_filename',
            'agent_release_sha256',
            'agent_release_size',
            'agent_release_changelog',
            'agent_release_uploaded_at',
        ] as $key) {
            Setting::set($key, '');
        }

        ActivityLogger::log(
            'device_agent.release_deleted',
            "Menghapus rilis LATEKAJE-Agent v{$current['version']} ({$current['filename']})",
            null,
            [
                'version' => $current['version'],
                'filename' => $current['filename'],
                'actor_id' => $actor?->id,
            ],
        );

        return true;
    }

    /**
     * Info rilis .exe aktif jika ada.
     *
     * @return array{version: string, filename: string, relative_path: string, path: string, sha256: string, size: int, changelog: string, uploaded_at: string, exists: bool}|null
     */
    public static function currentRelease(): ?array
    {
        $version = trim((string) Setting::get('agent_release_version', ''));
        $filename = trim((string) Setting::get('agent_release_filename', ''));

        if ($version === '' || $filename === '') {
            return null;
        }

        if (str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
            return null;
        }

        $relativePath = self::RELEASE_DIR.'/'.$filename;
        $disk = Storage::disk('local');

        return [
            'version' => $version,
            'filename' => $filename,
            'relative_path' => $relativePath,
            'path' => $disk->path($relativePath),
            'sha256' => (string) Setting::get('agent_release_sha256', ''),
            'size' => (int) Setting::get('agent_release_size', 0),
            'changelog' => (string) Setting::get('agent_release_changelog', ''),
            'uploaded_at' => (string) Setting::get('agent_release_uploaded_at', ''),
            'exists' => $disk->exists($relativePath),
        ];
    }

    /**
     * Buat kunci sekali pakai (TTL 10 menit) untuk mengunduh paket ZIP perangkat.
     */
    public static function createOneTimeDownloadKey(DeviceClient $client, string $plainToken, int $userId): string
    {
        $downloadKey = bin2hex(random_bytes(24));

        Cache::put(
            self::PACKAGE_CACHE_PREFIX.$downloadKey,
            [
                'client_id' => (int) $client->id,
                'user_id' => $userId,
                'token' => $plainToken,
            ],
            now()->addMinutes(self::PACKAGE_TTL_MINUTES)
        );

        return $downloadKey;
    }

    /**
     * Ambil & hanguskan token sekali pakai jika kunci cocok dengan deviceClient & userId.
     */
    public static function consumeOneTimeDownloadKey(string $downloadKey, DeviceClient $client, int $userId): ?string
    {
        $cleanKey = trim($downloadKey);
        if ($cleanKey === '' || preg_match('/^[a-f0-9]{32,128}$/i', $cleanKey) !== 1) {
            return null;
        }

        $cacheKey = self::PACKAGE_CACHE_PREFIX.$cleanKey;
        $payload = Cache::get($cacheKey);

        if (
            ! is_array($payload)
            || (int) ($payload['client_id'] ?? 0) !== (int) $client->id
            || (int) ($payload['user_id'] ?? 0) !== $userId
            || ! is_string($payload['token'] ?? null)
            || $payload['token'] === ''
        ) {
            return null;
        }

        $pulled = Cache::pull($cacheKey);
        if (! is_array($pulled) || ! is_string($pulled['token'] ?? null)) {
            return null;
        }

        return $pulled['token'];
    }

    /**
     * Hasilkan launcher 1x double-click PASANG-LATEKAJE.bat (CRLF) yang otomatis meminta UAC Administrator.
     */
    public static function generateBatchLauncher(): string
    {
        return implode("\r\n", [
            '@echo off',
            'setlocal',
            'title Pemasangan LATEKAJE Lab Agent - Inventaris TJKT',
            'net session >nul 2>&1',
            'if %errorLevel% neq 0 (',
            '    echo Meminta izin Administrator... Silakan klik YES pada jendela UAC.',
            '    set "LK_BAT=%~f0"',
            '    powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath $env:LK_BAT -Verb RunAs"',
            '    exit /b',
            ')',
            'cd /d "%~dp0"',
            'echo ====================================================================',
            'echo  Pemasangan / Update LATEKAJE Lab Agent (Inventaris TJKT)',
            'echo ====================================================================',
            'echo.',
            'powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0install-agent.ps1"',
            'echo.',
            'echo Tekan tombol apa saja untuk menutup jendela ini...',
            'pause >nul',
            '',
        ]);
    }

    private static function scriptAgentVersionLabel(): string
    {
        $raw = trim((string) (self::currentRelease()['version'] ?? ''));
        $clean = preg_replace('/[^0-9A-Za-z._-]/', '', $raw) ?? '';

        return $clean !== '' ? $clean : '1.5.0';
    }

    /**
     * Hasilkan helper C:\Program Files\LATEKAJE-Agent\apply-update.ps1 untuk auto-update AtStartup & LiveMode (SYSTEM).
     */
    public static function generateApplyUpdateScript(): string
    {
        $ver = self::scriptAgentVersionLabel();

        $script = <<<'PS1'
# ==============================================================================
# LATEKAJE Lab Agent - Smart Auto-Updater (AtStartup & LiveMode / SYSTEM)
# Inventaris TJKT - SMK Walisongo Pecangaan (v__AGENT_VERSION__)
# ==============================================================================

param(
    [switch]$LiveMode
)

$ErrorActionPreference = "Stop"

$InstallDir          = "C:\Program Files\LATEKAJE-Agent"
$DataRootDir         = "C:\ProgramData\LATEKAJE-Agent"
$DataDir             = Join-Path $DataRootDir "data"
$ConfigPath          = Join-Path $DataRootDir "config.json"
$TargetExe           = Join-Path $InstallDir "LATEKAJE-Agent.exe"
$PendingExe          = Join-Path $DataDir "pending-update.exe"
$PendingSha          = Join-Path $DataDir "pending-update.sha256"
$PendingTmp          = Join-Path $DataDir "pending-update.tmp"
$ApplyFlag           = Join-Path $DataDir "apply-now.flag"
$UpdatingFlag        = Join-Path $DataDir "updating.flag"
$MainTaskName        = "LATEKAJE-Lab-Agent"
$WatchdogServiceName = "LATEKAJEWatchdog"

function Remove-StagingFiles {
    Remove-Item -Path $PendingExe   -Force -ErrorAction SilentlyContinue
    Remove-Item -Path $PendingSha   -Force -ErrorAction SilentlyContinue
    Remove-Item -Path $PendingTmp   -Force -ErrorAction SilentlyContinue
    Remove-Item -Path $ApplyFlag    -Force -ErrorAction SilentlyContinue
    Remove-Item -Path $UpdatingFlag -Force -ErrorAction SilentlyContinue
}

# Pada LiveMode (jalan tiap 2 menit), langsung keluar (<30ms) jika belum ada flag apply-now.flag
if ($LiveMode -and (-not (Test-Path $ApplyFlag))) {
    exit 0
}

if (-not (Test-Path $PendingExe) -or -not (Test-Path $PendingSha)) {
    if ($LiveMode) {
        Remove-Item -Path $ApplyFlag -Force -ErrorAction SilentlyContinue
    }
    exit 0
}

try {
    $localExpectedHash = (Get-Content -Path $PendingSha -Raw -ErrorAction Stop).Trim().ToLowerInvariant()
    if ($localExpectedHash -notmatch '^[a-f0-9]{64}$') {
        Remove-StagingFiles
        exit 0
    }

    # Hardening Anti-Tamper: verifikasi SHA-256 online ke server memakai config.json (read-only bagi Users)
    $expectedHash = $localExpectedHash
    $onlineVerified = $false

    if (Test-Path $ConfigPath) {
        try {
            $cfg = Get-Content -Path $ConfigPath -Raw -ErrorAction Stop | ConvertFrom-Json
            $serverUrl   = [string]$cfg.server_url
            $deviceToken = [string]$cfg.device_token

            if (-not [string]::IsNullOrWhiteSpace($serverUrl) -and -not [string]::IsNullOrWhiteSpace($deviceToken)) {
                [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
                $bootstrapUrl = "$($serverUrl.TrimEnd('/'))/api/device/bootstrap"
                $headers = @{
                    "Authorization" = "Bearer $deviceToken"
                    "Accept"        = "application/json"
                }

                $resp = Invoke-RestMethod -Method Get -Uri $bootstrapUrl -Headers $headers -TimeoutSec 6 -ErrorAction Stop
                $serverSha = ""
                if ($null -ne $resp -and $null -ne $resp.release -and $null -ne $resp.release.sha256) {
                    $serverSha = ([string]$resp.release.sha256).Trim().ToLowerInvariant()
                }

                if ($serverSha -notmatch '^[a-f0-9]{64}$' -or $serverSha -ne $localExpectedHash) {
                    # Hash tidak cocok dengan rilis resmi server -> batalkan & bersihkan staging demi keamanan
                    Remove-StagingFiles
                    exit 0
                }

                $expectedHash = $serverSha
                $onlineVerified = $true
            }
        } catch {
            # Offline atau gagal menjangkau server
            if ($LiveMode) {
                # Saat LiveMode & offline: tunda sampai online atau boot berikutnya
                exit 0
            }
        }
    } elseif ($LiveMode) {
        # Tanpa config.json valid, LiveMode tidak diizinkan menerapkan binary
        exit 0
    }

    if ($LiveMode -and (-not $onlineVerified)) {
        exit 0
    }

    # Validasi header PE Windows: MZ (0x4D 0x5A)
    $fs = [System.IO.File]::OpenRead($PendingExe)
    try {
        if ($fs.Length -lt 2) {
            $fs.Close()
            Remove-StagingFiles
            exit 0
        }
        $b0 = $fs.ReadByte()
        $b1 = $fs.ReadByte()
    } finally {
        $fs.Dispose()
    }

    if ($b0 -ne 0x4D -or $b1 -ne 0x5A) {
        Remove-StagingFiles
        exit 0
    }

    # Validasi hash SHA-256 biner fisik
    $actualHash = (Get-FileHash -Path $PendingExe -Algorithm SHA256 -ErrorAction Stop).Hash.ToLowerInvariant()
    if ($actualHash -ne $expectedHash) {
        Remove-StagingFiles
        exit 0
    }

    $watchdogInstalled = $false
    try {
        # 1. Tulis penanda updating.flag agar Watchdog tidak false-alarm
        New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
        [System.IO.File]::WriteAllText($UpdatingFlag, (Get-Date).ToString("o"))

        # 2. Hentikan Windows Service Watchdog agar file lock LATEKAJE-Agent.exe dilepas bersih (maks 5 detik)
        $watchdogSvc = Get-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
        if ($null -ne $watchdogSvc) {
            $watchdogInstalled = $true
            if ($watchdogSvc.Status -ne [System.ServiceProcess.ServiceControllerStatus]::Stopped) {
                Stop-Service -Name $WatchdogServiceName -Force -ErrorAction SilentlyContinue
                for ($i = 0; $i -lt 10; $i++) {
                    Start-Sleep -Milliseconds 500
                    $watchdogSvc.Refresh()
                    if ($watchdogSvc.Status -eq [System.ServiceProcess.ServiceControllerStatus]::Stopped) {
                        break
                    }
                }
            }
        }

        # 3. Hentikan proses GUI LATEKAJE-Agent yang tersisa, tunggu 500ms, lalu salin binary baru
        Get-Process -Name "LATEKAJE-Agent" -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
        Start-Sleep -Milliseconds 500

        New-Item -ItemType Directory -Path $InstallDir -Force | Out-Null
        Copy-Item -Path $PendingExe -Destination $TargetExe -Force

        # 4. Bersihkan staging files & updating.flag
        Remove-StagingFiles

        # 5. Nyalakan kembali Windows Service Watchdog
        if ($watchdogInstalled) {
            Start-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
            $watchdogInstalled = $false
        }

        # 6. Pada LiveMode: langsung jalankan kembali LATEKAJE-Agent versi baru (~2-3 detik)
        if ($LiveMode) {
            try {
                Start-ScheduledTask -TaskName $MainTaskName -ErrorAction SilentlyContinue
            } catch {
                # Abaikan jika belum ada user logon aktif
            }
        }
    } finally {
        Remove-Item -Path $UpdatingFlag -Force -ErrorAction SilentlyContinue
        if ($watchdogInstalled) {
            Start-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
        }
    }
} catch {
    Remove-Item -Path $UpdatingFlag -Force -ErrorAction SilentlyContinue
    $svcFallback = Get-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
    if ($null -ne $svcFallback -and $svcFallback.Status -ne [System.ServiceProcess.ServiceControllerStatus]::Running) {
        Start-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
    }
    exit 0
}
PS1;

        return str_replace('__AGENT_VERSION__', $ver, $script);
    }

    /**
     * Hasilkan script PowerShell install-agent.ps1 untuk pemasangan cepat di Windows 10/11.
     */
    public static function generateInstallScript(): string
    {
        $template = <<<'PS1'
# ==============================================================================
# LATEKAJE Lab Agent - Installer Windows 10/11 (TJKT SMK Walisongo Pecangaan)
# Jalankan lewat PASANG-LATEKAJE.bat (double-click) atau PowerShell Administrator
# ==============================================================================

$ErrorActionPreference = "Stop"

# 1. Pastikan dijalankan sebagai Administrator
$currentPrincipal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $currentPrincipal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Host "[ERROR] Jalankan script ini sebagai Administrator (atau double-click PASANG-LATEKAJE.bat)!" -ForegroundColor Red
    exit 1
}

$ScriptDir         = Split-Path -Parent $MyInvocation.MyCommand.Path
$InstallDir        = "C:\Program Files\LATEKAJE-Agent"
$DataDir           = "C:\ProgramData\LATEKAJE-Agent"
$DbDataDir         = Join-Path $DataDir "data"
$TargetExe         = Join-Path $InstallDir "LATEKAJE-Agent.exe"
$ApplyUpdateScript = Join-Path $InstallDir "apply-update.ps1"
$TargetCfg           = Join-Path $DataDir "config.json"
$TaskName            = "LATEKAJE-Lab-Agent"
$UpdaterTaskName     = "LATEKAJE-Lab-Agent-Updater"
$LiveUpdaterTaskName = "LATEKAJE-Lab-Agent-LiveUpdater"
$WatchdogServiceName = "LATEKAJEWatchdog"

Write-Host "=== Memasang / Memperbarui LATEKAJE Lab Agent (v__AGENT_VERSION__) ===" -ForegroundColor Cyan

# 2. Hentikan Windows Service Watchdog & proses lama jika sedang berjalan (lepas file lock .exe)
$existingWatchdog = Get-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
if ($null -ne $existingWatchdog -and $existingWatchdog.Status -ne [System.ServiceProcess.ServiceControllerStatus]::Stopped) {
    Stop-Service -Name $WatchdogServiceName -Force -ErrorAction SilentlyContinue
    for ($i = 0; $i -lt 10; $i++) {
        Start-Sleep -Milliseconds 500
        $existingWatchdog.Refresh()
        if ($existingWatchdog.Status -eq [System.ServiceProcess.ServiceControllerStatus]::Stopped) {
            break
        }
    }
}
Get-Process -Name "LATEKAJE-Agent" -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
Start-Sleep -Milliseconds 500

# 3. Siapkan folder tujuan & subfolder data SQLite
New-Item -ItemType Directory -Path $InstallDir -Force | Out-Null
New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
New-Item -ItemType Directory -Path $DbDataDir -Force | Out-Null

# Atur izin NTFS universal (SID *S-1-5-32-545 = BUILTIN\Users)
# - Root DataDir: hanya baca/eksekusi (RX) agar config.json aman dari edit/hapus siswa
# - Subfolder data: Modify (M) penuh agar SQLite (agent.db, -wal, -shm) & staging auto-update dapat ditulis user
icacls "$DataDir" /grant "*S-1-5-32-545:(RX)" | Out-Null
icacls "$DbDataDir" /grant "*S-1-5-32-545:(OI)(CI)M" /T | Out-Null
Get-ChildItem -Path $DataDir -Filter "agent.db*" -File -ErrorAction SilentlyContinue | ForEach-Object {
    icacls "$($_.FullName)" /grant "*S-1-5-32-545:M" | Out-Null
}

# 4. Auto-deteksi binary LATEKAJE-Agent.exe atau LATEKAJE-Agent-v*.exe di folder paket
$SourceExe = Join-Path $ScriptDir "LATEKAJE-Agent.exe"
if (-not (Test-Path $SourceExe)) {
    $VersionedExe = Get-ChildItem -Path $ScriptDir -Filter "LATEKAJE-Agent-v*.exe" -File -ErrorAction SilentlyContinue |
        Sort-Object LastWriteTime -Descending |
        Select-Object -First 1
    if ($VersionedExe) {
        $SourceExe = $VersionedExe.FullName
        Write-Host "[INFO] Terdeteksi file rilis: $($VersionedExe.Name)" -ForegroundColor Cyan
    }
}

if (Test-Path $SourceExe) {
    Copy-Item -Path $SourceExe -Destination $TargetExe -Force
    Write-Host "[OK] LATEKAJE-Agent.exe terpasang di $TargetExe" -ForegroundColor Green
} else {
    Write-Host "[INFO] LATEKAJE-Agent.exe tidak ada di folder paket. Unduh terpisah dari Tab Rilis & Pengaturan LATEKAJE lalu taruh di $InstallDir" -ForegroundColor Yellow
}

# 5. Salin config.json khusus perangkat (tanpa menimpa config.json lama saat mode Paket Update)
$SourceCfg = Join-Path $ScriptDir "config.json"
if (Test-Path $SourceCfg) {
    Copy-Item -Path $SourceCfg -Destination $TargetCfg -Force
    icacls "$TargetCfg" /grant "*S-1-5-32-545:R" | Out-Null
    Write-Host "[OK] config.json terpasang di $TargetCfg" -ForegroundColor Green
} elseif (-not (Test-Path $TargetCfg)) {
    Write-Host "[WARN] config.json tidak ditemukan di folder paket maupun $TargetCfg" -ForegroundColor Yellow
} else {
    icacls "$TargetCfg" /grant "*S-1-5-32-545:R" | Out-Null
    Write-Host "[OK] config.json perangkat lama dipertahankan di $TargetCfg" -ForegroundColor Green
}

# 6. Pasang helper auto-updater (apply-update.ps1) & Task Scheduler AtStartup (SYSTEM)
$ApplyUpdateContent = @'
__APPLY_UPDATE_SCRIPT__
'@
[System.IO.File]::WriteAllText($ApplyUpdateScript, $ApplyUpdateContent, (New-Object System.Text.UTF8Encoding($false)))
Write-Host "[OK] Helper auto-update terpasang di $ApplyUpdateScript" -ForegroundColor Green

$UpdaterAction    = New-ScheduledTaskAction -Execute "powershell.exe" -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$ApplyUpdateScript`"" -WorkingDirectory $InstallDir
$UpdaterTrigger   = New-ScheduledTaskTrigger -AtStartup
$UpdaterSettings  = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
$UpdaterPrincipal = New-ScheduledTaskPrincipal -UserId "NT AUTHORITY\SYSTEM" -LogonType ServiceAccount -RunLevel Highest

Register-ScheduledTask -TaskName $UpdaterTaskName -Action $UpdaterAction -Trigger $UpdaterTrigger -Settings $UpdaterSettings -Principal $UpdaterPrincipal -Description "LATEKAJE Lab Agent Auto-Updater (AtStartup SYSTEM) - Inventaris TJKT" -Force | Out-Null
Write-Host "[OK] Windows Task Scheduler '$UpdaterTaskName' terdaftar (AtStartup / SYSTEM)." -ForegroundColor Green

# 6b. Task pendamping LiveUpdater (setiap 2 menit, hanya bekerja jika ada apply-now.flag)
$LiveUpdaterAction      = New-ScheduledTaskAction -Execute "powershell.exe" -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$ApplyUpdateScript`" -LiveMode" -WorkingDirectory $InstallDir
$LiveUpdaterOnceTrigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 2) -RepetitionDuration (New-TimeSpan -Days 9999)
$LiveUpdaterBootTrigger = New-ScheduledTaskTrigger -AtStartup
$LiveUpdaterBootTrigger.Repetition = $LiveUpdaterOnceTrigger.Repetition
$LiveUpdaterSettings    = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 3)

Register-ScheduledTask -TaskName $LiveUpdaterTaskName -Action $LiveUpdaterAction -Trigger @($LiveUpdaterOnceTrigger, $LiveUpdaterBootTrigger) -Settings $LiveUpdaterSettings -Principal $UpdaterPrincipal -Description "LATEKAJE Lab Agent Smart Live Auto-Updater (tiap 2 menit / SYSTEM) - Inventaris TJKT" -Force | Out-Null
Write-Host "[OK] Windows Task Scheduler '$LiveUpdaterTaskName' terdaftar (Smart Live Auto-Update tiap 2 menit / SYSTEM)." -ForegroundColor Green

# 7. Daftarkan Windows Task Scheduler utama (At Log On, non-blocking)
if (Test-Path $TargetExe) {
    $Action    = New-ScheduledTaskAction -Execute $TargetExe -WorkingDirectory $InstallDir
    $Trigger   = New-ScheduledTaskTrigger -AtLogOn
    $Settings  = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Days 0)
    $Principal = New-ScheduledTaskPrincipal -GroupId "BUILTIN\Users" -RunLevel Limited

    Register-ScheduledTask -TaskName $TaskName -Action $Action -Trigger $Trigger -Settings $Settings -Principal $Principal -Description "LATEKAJE Lab Agent - Inventaris TJKT SMK Walisongo Pecangaan" -Force | Out-Null
    Write-Host "[OK] Windows Task Scheduler '$TaskName' terdaftar (At Log On)." -ForegroundColor Green

    # 7b. Daftarkan juga Registry Startup cepat (HKLM\...\Run) - Single Instance Mutex menjamin tidak ada proses ganda
    Set-ItemProperty -Path "HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Run" -Name $TaskName -Value "`"$TargetExe`""
    Write-Host "[OK] Registry Startup cepat HKLM\...\Run '$TaskName' terdaftar." -ForegroundColor Green

    # 7c. Daftarkan / perbarui Windows Service Watchdog Anti-Tamper (NT AUTHORITY\SYSTEM)
    $watchdogSvc = Get-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
    if ($null -ne $watchdogSvc) {
        & sc.exe config $WatchdogServiceName binPath= "\`"$TargetExe\`" --watchdog" start= auto DisplayName= "LATEKAJE Lab Agent Watchdog" | Out-Null
    } else {
        & sc.exe create $WatchdogServiceName binPath= "\`"$TargetExe\`" --watchdog" start= auto DisplayName= "LATEKAJE Lab Agent Watchdog" | Out-Null
    }
    & sc.exe description $WatchdogServiceName "Pengawas anti-tamper & pemulihan otomatis LATEKAJE Lab Agent - Inventaris TJKT" | Out-Null
    & sc.exe failure $WatchdogServiceName reset= 86400 actions= restart/5000/restart/5000/restart/10000 | Out-Null
    Start-Service -Name $WatchdogServiceName -ErrorAction SilentlyContinue
    Write-Host "[OK] Windows Service '$WatchdogServiceName' terdaftar & aktif (NT AUTHORITY\SYSTEM - Anti-Tamper Watchdog)." -ForegroundColor Green

    # 8. Jalankan agent sekarang melalui Task Scheduler agar konteks hak akses konsisten
    try {
        Start-ScheduledTask -TaskName $TaskName -ErrorAction Stop
        Write-Host "[OK] LATEKAJE-Agent dijalankan melalui Task Scheduler." -ForegroundColor Green
    } catch {
        Write-Host "[WARN] Gagal memulai via Task Scheduler ($($_.Exception.Message)), menjalankan langsung..." -ForegroundColor Yellow
        Start-Process -FilePath $TargetExe -WorkingDirectory $InstallDir
        Write-Host "[OK] LATEKAJE-Agent dijalankan." -ForegroundColor Green
    }
} else {
    Write-Host "[INFO] Task Scheduler akan aktif setelah LATEKAJE-Agent.exe diletakkan di $TargetExe lalu script ini dijalankan ulang." -ForegroundColor Yellow
}

Write-Host "=== Selesai ===" -ForegroundColor Cyan
PS1;

        return str_replace(
            ['__APPLY_UPDATE_SCRIPT__', '__AGENT_VERSION__'],
            [self::generateApplyUpdateScript(), self::scriptAgentVersionLabel()],
            $template,
        );
    }

    /**
     * Bangun arsip ZIP paket siap pasang secara on-the-fly untuk 1 perangkat.
     *
     * @return array{binary: string, filename: string}
     */
    public static function buildDevicePackageZip(DeviceClient $client, string $plainToken): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia di server.');
        }

        $client->loadMissing('assetItem.asset', 'assetItem.location');
        $assetQr = (string) ($client->assetItem?->nomor_seri_atau_qr ?? '');
        $assetName = (string) ($client->assetItem?->asset?->nama_alat ?? 'PC / Laptop TJKT');
        $locationLabel = (string) ($client->assetItem?->location?->label ?? '-');

        $configPayload = json_encode([
            'server_url' => rtrim((string) config('app.url'), '/'),
            'asset_qr' => $assetQr,
            'client_uid' => $client->client_uid,
            'device_token' => $plainToken,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $release = self::currentRelease();
        $hasExe = $release !== null && $release['exists'];

        $exeNote = $hasExe
            ? "- Paket ini SUDAH menyertakan LATEKAJE-Agent.exe versi {$release['version']}."
            : "- CATATAN: File LATEKAJE-Agent.exe belum diunggah di server.\r\n  Silakan unduh LATEKAJE-Agent.exe secara terpisah dari menu Monitor PC & Laptop -> Tab 3 (Rilis & Pengaturan),\r\n  lalu letakkan di folder yang sama dengan PASANG-LATEKAJE.bat sebelum menjalankan installer.";

        $readme = implode("\r\n", [
            '====================================================================',
            'LATEKAJE Lab Agent - Panduan Pasang Cepat (Windows 10 / 11)',
            'Inventaris TJKT - SMK Walisongo Pecangaan',
            '====================================================================',
            '',
            "Perangkat : {$assetQr} - {$assetName}",
            "Lokasi    : {$locationLabel}",
            "Client ID : {$client->client_uid}",
            '',
            'Isi Paket:',
            '- PASANG-LATEKAJE.bat : Installer 1x klik ganda (otomatis meminta izin Administrator)',
            '- config.json         : Identitas & token unik perangkat ini (JANGAN dibagikan ke PC lain)',
            '- install-agent.ps1   : Script pemasangan otomatis ke Program Files & Task Scheduler',
            '- CARA-PASANG.txt     : Panduan ini',
            $exeNote,
            '',
            'Langkah Pemasangan (Super Mudah):',
            '1. Ekstrak seluruh isi file ZIP ini ke folder sementara (misal di Downloads / Desktop).',
            '2. Double-click file PASANG-LATEKAJE.bat.',
            '3. Klik YES saat muncul jendela izin Administrator (UAC), tunggu hingga muncul pesan Selesai.',
            '4. Setelah selesai, hapus folder sementara & file ZIP agar token tidak tertinggal.',
            '',
            'Auto-Update & Anti-Tamper Watchdog (v1.4.4+):',
            '- Mulai v1.4.4, PC dilengkapi Windows Service LATEKAJEWatchdog (NT AUTHORITY\SYSTEM)',
            '  yang otomatis menghidupkan ulang Agent dalam <= 5 detik jika dimatikan paksa dan',
            '  mengirim peringatan anti-tamper ke server/WhatsApp.',
            '- Auto-update berjalan otomatis secara live saat idle / layar check-in maupun setelah',
            '  pengguna menekan Selesai Pakai tanpa menunggu restart Windows.',
            '',
        ]);

        $tmpFile = tempnam(sys_get_temp_dir(), 'lk_agent_pkg_');
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal membuat berkas sementara untuk arsip ZIP.');
        }

        try {
            $zip = new ZipArchive;
            $opened = $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($opened !== true) {
                throw new RuntimeException('Gagal membuka ZipArchive untuk membuat paket perangkat.');
            }

            $zip->addFromString('config.json', (string) $configPayload);
            $zip->addFromString('PASANG-LATEKAJE.bat', self::generateBatchLauncher());
            $zip->addFromString('install-agent.ps1', self::generateInstallScript());
            $zip->addFromString('CARA-PASANG.txt', $readme);

            if ($hasExe && is_file($release['path'])) {
                $zip->addFile($release['path'], 'LATEKAJE-Agent.exe');
            }

            $zip->close();

            $binary = file_get_contents($tmpFile);
            if ($binary === false) {
                throw new RuntimeException('Gagal membaca arsip ZIP yang telah dibuat.');
            }
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }

        $safeQr = preg_replace('/[^A-Za-z0-9\-_]/', '-', $assetQr) ?: 'UNIT-'.$client->id;

        return [
            'binary' => $binary,
            'filename' => "LATEKAJE-Agent-{$safeQr}.zip",
        ];
    }

    /**
     * Bangun arsip ZIP Paket Update untuk PC yang sudah terpasang sebelumnya (TANPA config.json).
     *
     * @return array{binary: string, filename: string}
     */
    public static function buildUpdatePackageZip(): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia di server.');
        }

        $release = self::currentRelease();
        if ($release === null || ! $release['exists'] || ! is_file($release['path'])) {
            throw new RuntimeException('Rilis LATEKAJE-Agent.exe belum tersedia di server.');
        }

        $readme = implode("\r\n", [
            '====================================================================',
            'LATEKAJE Lab Agent - Panduan Update Cepat (Tanpa Ubah Token)',
            'Inventaris TJKT - SMK Walisongo Pecangaan',
            '====================================================================',
            '',
            "Versi Rilis : v{$release['version']}",
            "SHA-256     : {$release['sha256']}",
            '',
            'Isi Paket Update (TANPA config.json - token PC lama aman tidak tertimpa):',
            '- LATEKAJE-Agent.exe  : Aplikasi agent versi terbaru',
            '- PASANG-LATEKAJE.bat : Installer/updater 1x double-click (otomatis UAC)',
            '- install-agent.ps1   : Script update & pendaftaran task Auto-Updater',
            '- CARA-UPDATE.txt     : Panduan ini',
            '',
            'Langkah Update:',
            '1. Ekstrak seluruh isi file ZIP ini ke folder sementara.',
            '2. Double-click file PASANG-LATEKAJE.bat.',
            '3. Klik YES pada jendela UAC dan tunggu hingga muncul pesan Selesai.',
            '4. Setelah terpasang v1.4.4+, Windows Service LATEKAJEWatchdog (SYSTEM) otomatis aktif',
            '   untuk perlindungan anti-tamper, dan update berikutnya berjalan live otomatis tanpa restart.',
            '',
        ]);

        $tmpFile = tempnam(sys_get_temp_dir(), 'lk_agent_upd_');
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal membuat berkas sementara untuk paket update ZIP.');
        }

        try {
            $zip = new ZipArchive;
            $opened = $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($opened !== true) {
                throw new RuntimeException('Gagal membuka ZipArchive untuk membuat paket update.');
            }

            $zip->addFile($release['path'], 'LATEKAJE-Agent.exe');
            $zip->addFromString('PASANG-LATEKAJE.bat', self::generateBatchLauncher());
            $zip->addFromString('install-agent.ps1', self::generateInstallScript());
            $zip->addFromString('CARA-UPDATE.txt', $readme);

            $zip->close();

            $binary = file_get_contents($tmpFile);
            if ($binary === false) {
                throw new RuntimeException('Gagal membaca arsip ZIP paket update.');
            }
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }

        $safeVer = preg_replace('/[^0-9A-Za-z.\-_]/', '-', $release['version']) ?: 'latest';

        return [
            'binary' => $binary,
            'filename' => "LATEKAJE-Agent-Update-v{$safeVer}.zip",
        ];
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2, ',', '.').' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1, ',', '.').' KB';
        }

        return $bytes.' B';
    }
}
