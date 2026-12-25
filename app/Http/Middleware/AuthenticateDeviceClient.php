<?php

namespace App\Http\Middleware;

use App\Models\DeviceClient;
use App\Services\DeviceAgentService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDeviceClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! is_string($token) || $token === '' || ! str_starts_with($token, DeviceAgentService::TOKEN_PREFIX)) {
            return response()->json([
                'message' => 'Token perangkat tidak valid atau tidak ditemukan.',
            ], 401);
        }

        $tokenHash = hash('sha256', $token);

        $client = DeviceClient::query()
            ->with(['assetItem.asset', 'assetItem.location'])
            ->where('device_token_hash', $tokenHash)
            ->where('is_active', true)
            ->first();

        if (
            ! $client
            || ! $client->assetItem
            || $client->assetItem->isRetired()
            || ! $client->verifyToken($token)
        ) {
            return response()->json([
                'message' => 'Perangkat tidak terdaftar, nonaktif, atau berstatus afkir.',
            ], 401);
        }

        $request->attributes->set('device_client', $client);

        return $next($request);
    }
}
