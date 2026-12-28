@echo off
setlocal EnableDelayedExpansion
chcp 65001 >nul
title Simpan LATEKAJE API Token ke Windows Environment
cd /d "%~dp0"

set "DEFAULT_URL=https://inv.tjkt.smkw9jepara.sch.id/api/v1"

echo ====================================================================
echo   LATEKAJE v4 - Simpan API Token ke Windows User Environment
echo ====================================================================
echo.
echo Token disimpan secara lokal di akun Windows Anda (HKCU\Environment),
echo BUKAN di folder proyek / Git / OneDrive.
echo.

set "LK_URL="
set /p "LK_URL=API Base URL [ENTER = %DEFAULT_URL%]: "
if "!LK_URL!"=="" set "LK_URL=%DEFAULT_URL%"

echo.
set "LK_TOKEN="
set /p "LK_TOKEN=Tempel API Token (/admin/api-tokens) lalu ENTER: "
if "!LK_TOKEN!"=="" (
    echo [ERROR] Token kosong. Dibatalkan.
    echo.
    pause
    exit /b 1
)

echo.
echo [1/2] Memverifikasi token ke server (/me)...
curl.exe -sS -w "\nHTTP Status: %%{http_code}\n" "!LK_URL!/me" ^
  -H "Authorization: Bearer !LK_TOKEN!" ^
  -H "Accept: application/json"

echo.
set "SAVE_OK="
set /p "SAVE_OK=Simpan ke Windows User Environment sekarang? (Y/N) [ENTER = Y]: "
if /i "!SAVE_OK!"=="N" (
    set "LK_TOKEN="
    echo Dibatalkan. Environment Windows tidak diubah.
    echo.
    pause
    exit /b 0
)

echo.
echo [2/2] Menyimpan LATEKAJE_API_BASE_URL ^& LATEKAJE_API_TOKEN...
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "[Environment]::SetEnvironmentVariable('LATEKAJE_API_BASE_URL', $env:LK_URL, 'User'); [Environment]::SetEnvironmentVariable('LATEKAJE_API_TOKEN', $env:LK_TOKEN, 'User')"

if errorlevel 1 (
    set "LK_TOKEN="
    echo [ERROR] Gagal menyimpan environment variable.
    echo.
    pause
    exit /b 1
)

set "LK_TOKEN="
echo [OK] Berhasil disimpan ke Windows User Environment!
echo.
echo CATATAN:
echo - Tutup ^& buka ulang PowerShell / Antigravity agar variabel baru langsung terbaca.
echo - Ke depan upload-release.bat ^& Antigravity otomatis konek tanpa paste token lagi.
echo.
pause
endlocal
