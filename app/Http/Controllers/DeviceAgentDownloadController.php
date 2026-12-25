<?php

namespace App\Http\Controllers;

use App\Models\DeviceClient;
use App\Services\ActivityLogger;
use App\Services\DeviceAgentReleaseService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DeviceAgentDownloadController extends Controller
{
    public function downloadExe(Request $request): BinaryFileResponse
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($request->user()), 403);

        $release = DeviceAgentReleaseService::currentRelease();
        if ($release === null || ! $release['exists']) {
            abort(404, 'Rilis LATEKAJE-Agent.exe belum tersedia di server.');
        }

        $response = response()->download($release['path'], $release['filename'], [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    public function downloadInstallScript(Request $request): Response
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($request->user()), 403);

        $script = DeviceAgentReleaseService::generateInstallScript();

        return response($script, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="install-agent.ps1"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadUpdatePackage(Request $request): Response
    {
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($request->user()), 403);

        $release = DeviceAgentReleaseService::currentRelease();
        if ($release === null || ! $release['exists'] || ! is_file($release['path'])) {
            abort(404, 'Rilis LATEKAJE-Agent.exe belum tersedia di server.');
        }

        $package = DeviceAgentReleaseService::buildUpdatePackageZip();

        ActivityLogger::log(
            'device_agent.update_package_downloaded',
            "Mengunduh Paket Update (.zip) LATEKAJE Lab Agent v{$release['version']}",
            null,
            [
                'version' => $release['version'],
                'filename' => $package['filename'],
            ],
        );

        return response($package['binary'], 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$package['filename'].'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadPackage(Request $request, DeviceClient $deviceClient): Response
    {
        $user = $request->user();
        abort_unless(DeviceAgentReleaseService::canAccessMonitor($user), 403);

        $downloadKey = (string) $request->query('key', '');
        $plainToken = DeviceAgentReleaseService::consumeOneTimeDownloadKey(
            $downloadKey,
            $deviceClient,
            (int) $user->id,
        );

        if ($plainToken === null) {
            abort(410, 'Tautan unduh paket sudah kedaluwarsa atau telah digunakan. Silakan klik "Siapkan Paket / Rotasi Token" terlebih dahulu.');
        }

        $package = DeviceAgentReleaseService::buildDevicePackageZip($deviceClient, $plainToken);

        $deviceClient->loadMissing('assetItem.asset');
        $label = $deviceClient->assetItem?->displayLabel() ?? "Unit #{$deviceClient->asset_item_id}";

        ActivityLogger::log(
            'device_client.package_downloaded',
            "Mengunduh paket siap pasang (.zip) Lab Agent untuk {$label}",
            $deviceClient,
            [
                'asset_item_id' => $deviceClient->asset_item_id,
                'client_uid' => $deviceClient->client_uid,
                'filename' => $package['filename'],
            ],
        );

        return response($package['binary'], 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$package['filename'].'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
