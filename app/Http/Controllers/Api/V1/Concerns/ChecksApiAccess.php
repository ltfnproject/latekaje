<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait ChecksApiAccess
{
    protected function denyUnlessScope(Request $request, string $scope): ?JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->tokenCan($scope)) {
            return response()->json([
                'message' => "Token API tidak memiliki scope yang dibutuhkan: {$scope}.",
                'required_scope' => $scope,
            ], 403);
        }

        return null;
    }

    /**
     * @param  array<int, string>  $scopes
     */
    protected function denyUnlessAnyScope(Request $request, array $scopes): ?JsonResponse
    {
        $user = $request->user();

        if ($user) {
            foreach ($scopes as $scope) {
                if ($user->tokenCan($scope)) {
                    return null;
                }
            }
        }

        return response()->json([
            'message' => 'Token API tidak memiliki salah satu scope yang dibutuhkan: '.implode(', ', $scopes).'.',
            'required_scopes_any' => $scopes,
        ], 403);
    }

    protected function resolveIncludePrivate(Request $request): bool|JsonResponse
    {
        $requested = $request->boolean('include_private');

        if (! $requested) {
            return false;
        }

        if (! $request->user()?->tokenCan('private:read')) {
            return response()->json([
                'message' => 'Parameter ?include_private=1 memerlukan scope private:read.',
                'required_scope' => 'private:read',
            ], 403);
        }

        return true;
    }

    protected function resolvePerPage(Request $request, int $default = 25, int $max = 100): int
    {
        $raw = (int) $request->integer('per_page', $default);

        return max(1, min($max, $raw));
    }
}
