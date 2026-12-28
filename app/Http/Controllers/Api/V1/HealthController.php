<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'service' => 'LATEKAJE v4 API',
            'version' => 'v1',
            'time' => now()->toIso8601String(),
        ]);
    }
}
