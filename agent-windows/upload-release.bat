@echo off
setlocal EnableDelayedExpansion
chcp 65001 >nul
title Upload Rilis LATEKAJE-Agent ke Server (API v1)
cd /d "%~dp0"

set "BASE_URL=https://inv.tjkt.smkw9jepara.sch.id/api/v1"
if not "!LATEKAJE_API_BASE_URL!"=="" set "BASE_URL=!LATEKAJE_API_BASE_URL!"
set "EXE_PATH=dist\LATEKAJE-Agent.exe"
set "DEFAULT_VER=1.4.4"
set "DEFAULT_CHANGELOG=Anti-Tamper Watchdog Windows Service (LATEKAJEWatchdog / NT AUTHORITY\SYSTEM), auto-revive instan <= 5 detik, alert WhatsApp anti-tamper dengan cooldown 10 menit, dan badge peringatan di Monitor PC."

echo ====================================================================
echo   LATEKAJE v4 - Upload Rilis Binary Agent via REST API v1
echo ====================================================================
echo.

if not exist "%EXE_PATH%" (
    echo [ERROR] File %EXE_PATH% tidak ditemukan!
    echo         Jalankan build-release.ps1 terlebih dahulu.
    echo.
    pause
    exit /b 1
)

echo Server  : %BASE_URL%
echo Binary  : %~dp0%EXE_PATH%
echo.

set "LK_VER="
set /p "LK_VER=Versi rilis [ENTER = %DEFAULT_VER%]: "
if "!LK_VER!"=="" set "LK_VER=%DEFAULT_VER%"

set "LK_LOG="
set /p "LK_LOG=Changelog   [ENTER = default v%DEFAULT_VER%]: "
if "!LK_LOG!"=="" set "LK_LOG=%DEFAULT_CHANGELOG%"

echo.
set "LK_TOKEN="
if not "!LATEKAJE_API_TOKEN!"=="" (
    echo [INFO] Terdeteksi LATEKAJE_API_TOKEN tersimpan di Windows Environment.
    set /p "LK_TOKEN=Tekan ENTER untuk pakai token tersimpan, atau tempel token lain: "
    if "!LK_TOKEN!"=="" set "LK_TOKEN=!LATEKAJE_API_TOKEN!"
) else (
    set /p "LK_TOKEN=Tempel API Token (/admin/api-tokens) lalu ENTER: "
)
if "!LK_TOKEN!"=="" (
    echo [ERROR] Token kosong. Dibatalkan.
    echo.
    pause
    exit /b 1
)

echo.
echo [1/2] Memeriksa identitas ^& scope token (/me)...
curl.exe -sS -w "\nHTTP Status: %%{http_code}\n" "%BASE_URL%/me" ^
  -H "Authorization: Bearer !LK_TOKEN!" ^
  -H "Accept: application/json"

echo.
set "CONFIRM="
set /p "CONFIRM=Lanjut unggah v!LK_VER! ke server produksi? (Y/N) [ENTER = Y]: "
if /i "!CONFIRM!"=="N" (
    set "LK_TOKEN="
    echo Dibatalkan oleh pengguna.
    echo.
    pause
    exit /b 0
)

echo.
echo [2/2] Mengunggah %EXE_PATH% (v!LK_VER!)... Mohon tunggu hingga selesai...
echo.
curl.exe --progress-bar -w "\n\nHTTP Status: %%{http_code}\n" -X POST "%BASE_URL%/agent/releases" ^
  -H "Authorization: Bearer !LK_TOKEN!" ^
  -H "Accept: application/json" ^
  -F "version=!LK_VER!" ^
  -F "changelog=!LK_LOG!" ^
  -F "file=@%EXE_PATH%"

set "LK_TOKEN="
echo.
echo ====================================================================
echo   Selesai. Token tidak disimpan ke file mana pun.
echo ====================================================================
pause
endlocal
