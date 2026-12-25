<?php

namespace App\Services;

use App\Models\DeviceClient;
use App\Models\Setting;
use App\Models\User;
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
     * Hasilkan script PowerShell install-agent.ps1 untuk pemasangan cepat di Windows 10/11.
     */
    public static function generateInstallScript(): string
    {
        return <<<'PS1'
# ==============================================================================
# LATEKAJE Lab Agent - Installer Windows 10/11 (TJKT SMK Walisongo Pecangaan)
# Jalankan sebagai Administrator (Klik kanan -> Run with PowerShell / Admin)
# ==============================================================================

$ErrorActionPreference = "Stop"

# 1. Pastikan dijalankan sebagai Administrator
$currentPrincipal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $currentPrincipal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Host "[ERROR] Jalankan script ini sebagai Administrator!" -ForegroundColor Red
    exit 1
}

$ScriptDir   = Split-Path -Parent $MyInvocation.MyCommand.Path
$InstallDir  = "C:\Program Files\LATEKAJE-Agent"
$DataDir     = "C:\ProgramData\LATEKAJE-Agent"
$DbDataDir   = Join-Path $DataDir "data"
$TargetExe   = Join-Path $InstallDir "LATEKAJE-Agent.exe"
$TargetCfg   = Join-Path $DataDir "config.json"
$TaskName    = "LATEKAJE-Lab-Agent"

Write-Host "=== Memasang LATEKAJE Lab Agent ===" -ForegroundColor Cyan

# 2. Hentikan proses lama jika sedang berjalan
Get-Process -Name "LATEKAJE-Agent" -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue

# 3. Siapkan folder tujuan & subfolder data SQLite
New-Item -ItemType Directory -Path $InstallDir -Force | Out-Null
New-Item -ItemType Directory -Path $DataDir -Force | Out-Null
New-Item -ItemType Directory -Path $DbDataDir -Force | Out-Null

# Atur izin NTFS universal (SID *S-1-5-32-545 = BUILTIN\Users)
# - Root DataDir: hanya baca/eksekusi (RX) agar config.json aman dari edit/hapus siswa
# - Subfolder data: Modify (M) penuh agar SQLite (agent.db, -wal, -shm) dapat ditulis oleh semua user setelah restart
icacls "$DataDir" /grant "*S-1-5-32-545:(RX)" | Out-Null
icacls "$DbDataDir" /grant "*S-1-5-32-545:(OI)(CI)M" /T | Out-Null
Get-ChildItem -Path $DataDir -Filter "agent.db*" -File -ErrorAction SilentlyContinue | ForEach-Object {
    icacls "$($_.FullName)" /grant "*S-1-5-32-545:M" | Out-Null
}

# 4. Salin binary LATEKAJE-Agent.exe bila tersedia di folder paket
$SourceExe = Join-Path $ScriptDir "LATEKAJE-Agent.exe"
if (Test-Path $SourceExe) {
    Copy-Item -Path $SourceExe -Destination $TargetExe -Force
    Write-Host "[OK] LATEKAJE-Agent.exe terpasang di $TargetExe" -ForegroundColor Green
} else {
    Write-Host "[INFO] LATEKAJE-Agent.exe tidak ada di folder paket. Unduh terpisah dari Tab Rilis & Pengaturan LATEKAJE lalu taruh di $InstallDir" -ForegroundColor Yellow
}

# 5. Salin config.json khusus perangkat
$SourceCfg = Join-Path $ScriptDir "config.json"
if (Test-Path $SourceCfg) {
    Copy-Item -Path $SourceCfg -Destination $TargetCfg -Force
    icacls "$TargetCfg" /grant "*S-1-5-32-545:R" | Out-Null
    Write-Host "[OK] config.json terpasang di $TargetCfg" -ForegroundColor Green
} elseif (-not (Test-Path $TargetCfg)) {
    Write-Host "[WARN] config.json tidak ditemukan di folder paket maupun $TargetCfg" -ForegroundColor Yellow
} else {
    icacls "$TargetCfg" /grant "*S-1-5-32-545:R" | Out-Null
}

# 6. Daftarkan Windows Task Scheduler (At Log On, non-blocking)
if (Test-Path $TargetExe) {
    $Action    = New-ScheduledTaskAction -Execute $TargetExe -WorkingDirectory $InstallDir
    $Trigger   = New-ScheduledTaskTrigger -AtLogOn
    $Settings  = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Days 0)
    $Principal = New-ScheduledTaskPrincipal -GroupId "BUILTIN\Users" -RunLevel Limited

    Register-ScheduledTask -TaskName $TaskName -Action $Action -Trigger $Trigger -Settings $Settings -Principal $Principal -Description "LATEKAJE Lab Agent - Inventaris TJKT SMK Walisongo Pecangaan" -Force | Out-Null
    Write-Host "[OK] Windows Task Scheduler '$TaskName' terdaftar (At Log On)." -ForegroundColor Green

    # 7. Jalankan agent sekarang melalui Task Scheduler agar konteks hak akses konsisten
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
            : "- CATATAN: File LATEKAJE-Agent.exe belum diunggah di server.\r\n  Silakan unduh LATEKAJE-Agent.exe secara terpisah dari menu Monitor PC & Laptop -> Tab 3 (Rilis & Pengaturan),\r\n  lalu letakkan di folder yang sama dengan install-agent.ps1 sebelum menjalankan installer.";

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
            '- config.json        : Identitas & token unik perangkat ini (JANGAN dibagikan ke PC lain)',
            '- install-agent.ps1  : Script pemasangan otomatis ke Program Files & Task Scheduler',
            '- CARA-PASANG.txt    : Panduan ini',
            $exeNote,
            '',
            'Langkah Pemasangan:',
            '1. Ekstrak seluruh isi file ZIP ini ke folder sementara (misal C:\Temp\LATEKAJE-Agent).',
            '2. Buka PowerShell sebagai Administrator (Run as Administrator).',
            '3. Jalankan perintah:',
            '   Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass',
            '   .\install-agent.ps1',
            '4. Setelah selesai, hapus folder sementara & file ZIP agar token tidak tertinggal di Desktop/Downloads.',
            '',
            'Tips Update Versi .exe di Masa Depan:',
            '- Cukup unduh LATEKAJE-Agent.exe terbaru dari Tab 3 (Rilis & Pengaturan) dan timpa file di',
            '  C:\Program Files\LATEKAJE-Agent\LATEKAJE-Agent.exe tanpa mengubah config.json.',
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
