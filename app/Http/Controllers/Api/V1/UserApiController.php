<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksApiAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\MemberAccountSync;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserApiController extends Controller
{
    use ChecksApiAccess;

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'users:read')) {
            return $denied;
        }

        $perPage = $this->resolvePerPage($request);

        $query = User::query()
            ->with('member:id,code,name,group,member_type,birth_date,aktif')
            ->orderBy('name');

        if ($request->filled('q')) {
            $like = '%'.mb_strtolower(trim((string) $request->query('q'))).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(code, "")) LIKE ?', [$like]);
            });
        }

        if ($request->filled('role')) {
            $query->where('role', trim((string) $request->query('role')));
        }

        if ($request->filled('group')) {
            $group = trim((string) $request->query('group'));
            $query->whereHas('member', fn (Builder $mq) => $mq->where('group', $group));
        }

        if ($request->has('is_active') && $request->query('is_active') !== '') {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (User $u): array => $this->formatUser($u))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, string $identifier): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'users:read')) {
            return $denied;
        }

        $user = $this->findUserByIdentifier($identifier);
        if (! $user) {
            return response()->json(['message' => 'Pengguna tidak ditemukan.'], 404);
        }

        return response()->json([
            'data' => $this->formatUser($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'users:write')) {
            return $denied;
        }

        if (strtolower(trim((string) $request->input('role', ''))) === 'superadmin') {
            return response()->json([
                'message' => 'Pembuatan akun dengan peran superadmin tidak diperbolehkan melalui API.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:64', 'required_without:email'],
            'email' => ['nullable', 'email', 'max:150'],
            'role' => ['nullable', 'string', Rule::in(['users', 'assistant', 'staff', 'admin'])],
            'group' => ['nullable', 'string', 'max:80'],
            'member_type' => ['nullable', 'string', Rule::in(['student', 'teacher', 'employee', 'siswa', 'guru', 'karyawan'])],
            'birth_date' => ['nullable', 'date'],
            'password' => ['nullable', 'string', 'min:6', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $code = filled($validated['code'] ?? null) ? trim((string) $validated['code']) : null;
        $email = filled($validated['email'] ?? null)
            ? strtolower(trim((string) $validated['email']))
            : MemberAccountSync::defaultEmailForCode($code);

        $role = $validated['role'] ?? 'users';
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;

        // Upsert berdasarkan email atau code eksak
        $existing = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->when($code !== null, fn (Builder $q) => $q->orWhere('code', $code))
            ->first();

        if ($existing !== null) {
            if ($existing->isSuperadmin()) {
                return response()->json([
                    'message' => 'Akun superadmin tidak dapat ditimpa melalui endpoint buat/upsert.',
                ], 403);
            }

            $existing->fill([
                'name' => trim((string) $validated['name']),
                'code' => $code ?? $existing->code,
                'role' => $role,
                'is_active' => $isActive,
            ]);

            if (filled($validated['password'] ?? null)) {
                $existing->password = (string) $validated['password'];
                $existing->must_change_password = true;
                $existing->keepMustChangePassword = true;
            }

            $existing->save();
            $existing->keepMustChangePassword = false;

            $profile = $this->extractMemberProfile($validated);
            if (in_array($existing->role, ['users', 'assistant'], true)) {
                MemberAccountSync::syncFromUser($existing, $profile);
            }

            $existing->load('member');

            ActivityLogger::log(
                'api.user_updated',
                "Memperbarui pengguna via API (upsert): {$existing->name} ({$existing->email})",
                $existing,
                ['role' => $existing->role, 'code' => $existing->code, 'is_active' => $existing->is_active],
                $request->user(),
            );

            return response()->json([
                'created' => false,
                'data' => $this->formatUser($existing),
            ], 200);
        }

        // Password awal: eksplisit -> DDMMYYYY dari birth_date -> code -> random
        $initialPassword = null;
        if (filled($validated['password'] ?? null)) {
            $initialPassword = (string) $validated['password'];
        } elseif (filled($validated['birth_date'] ?? null)) {
            $initialPassword = Carbon::parse((string) $validated['birth_date'])->format('dmY');
        } elseif ($code !== null && mb_strlen($code) >= 4) {
            $initialPassword = $code;
        } else {
            $initialPassword = Str::password(12, symbols: false);
        }

        $user = User::create([
            'name' => trim((string) $validated['name']),
            'email' => $email,
            'code' => $code,
            'role' => $role,
            'password' => $initialPassword,
            'is_active' => $isActive,
            'must_change_password' => true,
        ]);

        $profile = $this->extractMemberProfile($validated);
        if (in_array($user->role, ['users', 'assistant'], true)) {
            MemberAccountSync::syncFromUser($user, $profile);
        }

        $user->load('member');

        ActivityLogger::log(
            'api.user_created',
            "Membuat pengguna baru via API: {$user->name} ({$user->email})",
            $user,
            ['role' => $user->role, 'code' => $user->code, 'is_active' => $user->is_active],
            $request->user(),
        );

        return response()->json([
            'created' => true,
            'data' => $this->formatUser($user),
        ], 201);
    }

    public function update(Request $request, string $identifier): JsonResponse
    {
        if ($denied = $this->denyUnlessScope($request, 'users:write')) {
            return $denied;
        }

        $user = $this->findUserByIdentifier($identifier);
        if (! $user) {
            return response()->json(['message' => 'Pengguna tidak ditemukan.'], 404);
        }

        if ($user->isSuperadmin() && ! $request->user()->isSuperadmin()) {
            return response()->json([
                'message' => 'Hanya Super Admin yang diperbolehkan mengubah akun Super Admin.',
            ], 403);
        }

        if (strtolower(trim((string) $request->input('role', ''))) === 'superadmin') {
            return response()->json([
                'message' => 'Promosi peran menjadi superadmin tidak diperbolehkan melalui API.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'role' => ['sometimes', 'string', Rule::in(['users', 'assistant', 'staff', 'admin'])],
            'group' => ['sometimes', 'nullable', 'string', 'max:80'],
            'member_type' => ['sometimes', 'nullable', 'string', Rule::in(['student', 'teacher', 'employee', 'siswa', 'guru', 'karyawan'])],
            'birth_date' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'reset_password_to_birthdate' => ['sometimes', 'boolean'],
        ]);

        $changes = [];

        if (array_key_exists('name', $validated)) {
            $user->name = trim((string) $validated['name']);
            $changes[] = 'name';
        }

        if (array_key_exists('code', $validated)) {
            $newCode = filled($validated['code']) ? trim((string) $validated['code']) : null;
            if ($newCode !== null && User::query()->where('code', $newCode)->whereKeyNot($user->id)->exists()) {
                return response()->json([
                    'message' => 'Kode/NIS/NIP sudah digunakan oleh pengguna lain.',
                ], 422);
            }
            $user->code = $newCode;
            $changes[] = 'code';
        }

        if (array_key_exists('role', $validated) && ! $user->isSuperadmin()) {
            $user->role = (string) $validated['role'];
            $changes[] = 'role';
        }

        if (array_key_exists('is_active', $validated)) {
            $user->is_active = (bool) $validated['is_active'];
            $changes[] = 'is_active';
        }

        $resetToDob = (bool) ($validated['reset_password_to_birthdate'] ?? false);
        if ($resetToDob) {
            $rawDob = $validated['birth_date'] ?? $user->resolvedMember()?->birth_date;
            if (blank($rawDob)) {
                return response()->json([
                    'message' => 'Reset password ke tanggal lahir gagal: tanggal lahir tidak tersedia.',
                ], 422);
            }
            $dobPassword = $rawDob instanceof \DateTimeInterface
                ? $rawDob->format('dmY')
                : Carbon::parse((string) $rawDob)->format('dmY');

            $user->password = $dobPassword;
            $user->must_change_password = true;
            $user->keepMustChangePassword = true;
            $changes[] = 'password_reset_to_birthdate';
        }

        $user->save();
        $user->keepMustChangePassword = false;

        $profile = $this->extractMemberProfile($validated);
        if (in_array($user->role, ['users', 'assistant'], true) || ($user->member_id !== null && $profile !== [])) {
            MemberAccountSync::syncFromUser($user, $profile);
        }

        $user->refresh()->load('member');

        ActivityLogger::log(
            'api.user_updated',
            "Memperbarui pengguna via API: {$user->name} ({$user->email})",
            $user,
            ['changed_fields' => $changes, 'is_active' => $user->is_active],
            $request->user(),
        );

        return response()->json([
            'data' => $this->formatUser($user),
        ]);
    }

    private function findUserByIdentifier(string $identifier): ?User
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return null;
        }

        $query = User::query()->with('member:id,code,name,group,member_type,birth_date,aktif');

        if (ctype_digit($clean)) {
            $byId = (clone $query)->find((int) $clean);
            if ($byId) {
                return $byId;
            }
        }

        return $query
            ->where('code', $clean)
            ->orWhereRaw('LOWER(email) = ?', [mb_strtolower($clean)])
            ->first();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function extractMemberProfile(array $validated): array
    {
        $profile = [];
        foreach (['group', 'member_type', 'birth_date'] as $key) {
            if (array_key_exists($key, $validated)) {
                $profile[$key] = $validated[$key];
            }
        }

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatUser(User $user): array
    {
        $member = $user->relationLoaded('member') ? $user->member : $user->resolvedMember();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'code' => $user->code,
            'role' => $user->role,
            'is_active' => (bool) $user->is_active,
            'must_change_password' => (bool) $user->must_change_password,
            'member' => $member ? [
                'id' => $member->id,
                'code' => $member->code,
                'group' => $member->group,
                'member_type' => $member->member_type,
                'birth_date' => $member->birth_date?->format('Y-m-d'),
                'aktif' => (bool) $member->aktif,
            ] : null,
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
        ];
    }
}
