<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            ! $user instanceof User
            || (bool) $user->is_active !== true
            || ! in_array($user->role, ['superadmin', 'admin'], true)
        ) {
            return response()->json([
                'message' => 'Akses API ditolak: akun tidak aktif atau peran tidak memiliki kewenangan API v1.',
            ], 403);
        }

        return $next($request);
    }
}
