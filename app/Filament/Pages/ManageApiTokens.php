<?php

namespace App\Filament\Pages;

use App\Services\ActivityLogger;
use App\Services\DeviceAgentReleaseService;
use App\Support\ApiScopes;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\Rule;

class ManageApiTokens extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $slug = 'api-tokens';

    protected static ?int $navigationSort = 33;

    protected string $view = 'filament.pages.manage-api-tokens';

    public string $tokenName = '';

    /** @var array<int, string> */
    public array $selectedScopes = [];

    public string $expiryOption = '90';

    public ?string $plainTextToken = null;

    public ?string $createdTokenName = null;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_system');
    }

    public static function getNavigationLabel(): string
    {
        return 'API Token';
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'API Token (REST API v1)';
    }

    public static function canAccess(): bool
    {
        return DeviceAgentReleaseService::canManageSensitive(auth()->user());
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    public function applyPreset(string $preset): void
    {
        abort_unless(self::canAccess(), 403);

        $scopes = ApiScopes::presetScopes($preset);
        if ($scopes !== []) {
            $this->selectedScopes = $scopes;
        }
    }

    public function resetScopes(): void
    {
        abort_unless(self::canAccess(), 403);

        $this->selectedScopes = [];
    }

    public function createToken(): void
    {
        abort_unless(self::canAccess(), 403);

        $allowedScopes = ApiScopes::keys();

        $validated = $this->validate([
            'tokenName' => ['required', 'string', 'max:80'],
            'selectedScopes' => ['required', 'array', 'min:1'],
            'selectedScopes.*' => ['string', Rule::in($allowedScopes)],
            'expiryOption' => ['required', Rule::in(['30', '90', '365', 'never'])],
        ], [
            'tokenName.required' => 'Nama token wajib diisi (misal: Antigravity AI Admin).',
            'selectedScopes.required' => 'Pilih minimal 1 scope izin untuk token ini.',
            'selectedScopes.min' => 'Pilih minimal 1 scope izin untuk token ini.',
        ]);

        $name = trim((string) $validated['tokenName']);
        $scopes = array_values(array_unique($validated['selectedScopes']));

        $expiresAt = match ($validated['expiryOption']) {
            '30' => now()->addDays(30),
            '90' => now()->addDays(90),
            '365' => now()->addDays(365),
            default => null,
        };

        $user = auth()->user();
        $newToken = $user->createToken($name, $scopes, $expiresAt);

        $this->plainTextToken = $newToken->plainTextToken;
        $this->createdTokenName = $name;
        $this->tokenName = '';
        $this->selectedScopes = [];
        $this->expiryOption = '90';

        ActivityLogger::log(
            'api_token.created',
            "Membuat API Token v1 '{$name}' (".count($scopes).' scope)',
            null,
            [
                'token_id' => $newToken->accessToken->id,
                'token_name' => $name,
                'abilities' => $scopes,
                'expires_at' => $expiresAt?->toIso8601String(),
            ],
            $user,
        );

        Notification::make()
            ->title('API Token Berhasil Dibuat')
            ->body('Salin token sekarang dari banner hijau di atas. Token hanya ditampilkan 1 kali.')
            ->success()
            ->send();
    }

    public function dismissPlainTextToken(): void
    {
        abort_unless(self::canAccess(), 403);

        $this->plainTextToken = null;
        $this->createdTokenName = null;
    }

    public function revokeToken(int $tokenId): void
    {
        abort_unless(self::canAccess(), 403);

        $user = auth()->user();
        $token = $user->tokens()->whereKey($tokenId)->first();

        if (! $token) {
            Notification::make()
                ->title('Token Tidak Ditemukan')
                ->warning()
                ->send();

            return;
        }

        $name = (string) $token->name;
        $token->delete();

        ActivityLogger::log(
            'api_token.revoked',
            "Mencabut API Token v1 '{$name}' (#{$tokenId})",
            null,
            [
                'token_id' => $tokenId,
                'token_name' => $name,
            ],
            $user,
        );

        Notification::make()
            ->title('Token Dicabut')
            ->body("API Token '{$name}' sudah tidak berlaku lagi.")
            ->success()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $tokens = $user
            ? $user->tokens()->latest('id')->get()
            : collect();

        return [
            'allScopes' => ApiScopes::all(),
            'tokens' => $tokens,
            'baseUrl' => rtrim((string) config('app.url'), '/').'/api/v1',
        ];
    }
}
