<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\ApiScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        $isPat = $token instanceof PersonalAccessToken;

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'token_name' => $isPat ? $token->name : null,
            'abilities' => $isPat ? ($token->abilities ?? []) : ['*'],
            'expires_at' => $isPat ? $token->expires_at?->toIso8601String() : null,
            'api_capabilities' => ApiScopes::capabilities(),
        ]);
    }
}
