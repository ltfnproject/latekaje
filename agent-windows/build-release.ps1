# ==============================================================================
# Build Rilis Single-File LATEKAJE-Agent.exe (.NET 8 Windows x64)
# Kompatibel dengan Windows PowerShell 5.1
# ==============================================================================

$ErrorActionPreference = "Stop"

$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$CsprojPath = Join-Path $ScriptDir "LATEKAJE-Agent.csproj"
$DistDir = Join-Path $ScriptDir "dist"
$OutputExe = Join-Path $DistDir "LATEKAJE-Agent.exe"

# 1. Temukan binary dotnet SDK (PATH atau lokasi instalasi standar)
$DotnetCmd = Get-Command dotnet -ErrorAction SilentlyContinue
if ($DotnetCmd) {
    $DotnetExe = $DotnetCmd.Source
} elseif (Test-Path "C:\Program Files\dotnet\dotnet.exe") {
    $DotnetExe = "C:\Program Files\dotnet\dotnet.exe"
} else {
    Write-Host "[ERROR] .NET 8 SDK tidak ditemukan di PATH maupun C:\Program Files\dotnet\dotnet.exe." -ForegroundColor Red
    exit 1
}

Write-Host "=== Build Rilis LATEKAJE-Agent.exe ===" -ForegroundColor Cyan
Write-Host "Dotnet SDK : $DotnetExe"

# Pastikan SDK 8.x tersedia
$SdkList = & $DotnetExe --list-sdks
if (-not ($SdkList -match "^8\.")) {
    Write-Host "[ERROR] .NET 8 SDK belum terpasang. SDK tersedia:" -ForegroundColor Red
    Write-Host $SdkList
    exit 1
}

# 2. Bersihkan folder dist lama
if (Test-Path $DistDir) {
    Remove-Item -Path $DistDir -Recurse -Force
}

# 3. Publish self-contained single-file win-x64
Push-Location $ScriptDir
try {
    & $DotnetExe publish "LATEKAJE-Agent.csproj" `
        -c Release `
        -r win-x64 `
        --self-contained true `
        -p:PublishSingleFile=true `
        -p:IncludeNativeLibrariesForSelfExtract=true `
        -p:EnableCompressionInSingleFile=true `
        -o "dist"

    if ($LASTEXITCODE -ne 0) {
        Write-Host "[ERROR] dotnet publish gagal dengan kode $LASTEXITCODE." -ForegroundColor Red
        exit $LASTEXITCODE
    }
} finally {
    Pop-Location
}

# 4. Validasi file hasil build & header PE MZ (0x4D 0x5A)
if (-not (Test-Path $OutputExe)) {
    Write-Host "[ERROR] File hasil build tidak ditemukan: $OutputExe" -ForegroundColor Red
    exit 1
}

$HeaderBytes = [System.IO.File]::ReadAllBytes($OutputExe)
if ($HeaderBytes.Length -lt 2 -or $HeaderBytes[0] -ne 0x4D -or $HeaderBytes[1] -ne 0x5A) {
    Write-Host "[ERROR] Header PE Windows (MZ / 0x4D 0x5A) tidak valid!" -ForegroundColor Red
    exit 1
}

$FileInfo = Get-Item $OutputExe
$SizeMb = [Math]::Round($FileInfo.Length / 1MB, 2)
$Sha256 = (Get-FileHash -Path $OutputExe -Algorithm SHA256).Hash.ToLowerInvariant()

Write-Host ""
Write-Host "[OK] Build berhasil!" -ForegroundColor Green
Write-Host "File    : $OutputExe"
Write-Host "Header  : MZ (0x4D 0x5A) VALID"
Write-Host "Ukuran  : $SizeMb MB ($($FileInfo.Length) bytes)"
Write-Host "SHA-256 : $Sha256"
Write-Host ""
Write-Host "Siap diunggah ke LATEKAJE v4 -> Monitor PC & Laptop -> Tab 3 (Rilis & Pengaturan)." -ForegroundColor Cyan
