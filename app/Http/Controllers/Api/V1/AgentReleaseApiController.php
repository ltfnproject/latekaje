<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksApiAccess;
use App\Http\Controllers\Controller;
use App\Services\DeviceAgentReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentReleaseApiController extends Controller
{
    use ChecksApiAccess;

    public function current(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAnyScope($request, ['devices:read', 'releases:upload'])) {
            return $denied;
        }

        $release = DeviceAgentReleaseService::currentRelease();

        if ($release === null) {
            return response()->json([
                'release' => null,
            ]);
        }

        return response()->json([
            'release' => [
                'version' => $release['version'],
                'filename' => $release['filename'],
                'sha256' => $release['sha256'],
                'size' => $release['size'],
                'changelog' => $release['changelog'],
                'uploaded_at' => $release['uploaded_at'],
                'exists' => $release['exists'],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'releases:upload')) {
            return $denied;
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:81920'],
            'version' => ['required', 'string', 'max:32'],
            'changelog' => ['nullable', 'string', 'max:2000'],
        ]);

        $stored = DeviceAgentReleaseService::storeRelease(
            $request->file('file'),
            (string) $validated['version'],
            $validated['changelog'] ?? null,
            $request->user(),
        );

        return response()->json([
            'message' => "Rilis LATEKAJE-Agent v{$stored['version']} berhasil diunggah.",
            'release' => [
                'version' => $stored['version'],
                'filename' => $stored['filename'],
                'sha256' => $stored['sha256'],
                'size' => $stored['size'],
                'changelog' => $stored['changelog'],
                'uploaded_at' => $stored['uploaded_at'],
                'exists' => $stored['exists'],
            ],
        ], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'releases:upload')) {
            return $denied;
        }

        $deleted = DeviceAgentReleaseService::deleteRelease($request->user());

        return response()->json([
            'deleted' => $deleted,
            'message' => $deleted
                ? 'Rilis LATEKAJE-Agent.exe aktif berhasil dihapus.'
                : 'Tidak ada rilis aktif untuk dihapus.',
        ]);
    }
}
