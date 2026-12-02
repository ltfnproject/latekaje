<?php

namespace App\Filament\Resources\UserResource;

use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Group;
use App\Models\Member;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\ActivityLogger;
use App\Services\MemberAccountSync;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Hash;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 12;

    public static function getNavigationGroup(): string | \UnitEnum | null
    {
        return __('common.nav_group_master');
    }

    public static function getNavigationLabel(): string
    {
        return __('common.nav_users');
    }

    public static function getModelLabel(): string
    {
        return __('users.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('users.model_plural');
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('member');
        $actor = auth()->user();

        if (! $actor || ! $actor->is_active) {
            return $query->whereRaw('1 = 0');
        }

        return match ($actor->role) {
            'superadmin' => $query,
            'admin' => $query->where('role', '!=', 'superadmin'),
            'staff' => $query->whereIn('role', ['assistant', 'users']),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * @return array<string, string>
     */
    public static function roleLabels(): array
    {
        return [
            'superadmin' => __('users.role_superadmin'),
            'admin' => __('users.role_admin'),
            'staff' => __('users.role_staff'),
            'assistant' => __('users.role_assistant'),
            'users' => __('users.role_users'),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('users.section_account'))
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label(__('users.name_label'))
                        ->required()
                        ->maxLength(255),

                    TextInput::make('code')
                        ->label(__('users.code_label'))
                        ->unique(ignoreRecord: true)
                        ->maxLength(64)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                            if (filled($state) && blank($get('email'))) {
                                $set('email', MemberAccountSync::defaultEmailForCode($state));
                            }
                        })
                        ->placeholder(__('users.code_placeholder')),

                    TextInput::make('email')
                        ->label(__('users.email_label'))
                        ->email()
                        ->required()
                        ->unique(ignoreRecord: true)
                        ->maxLength(255)
                        ->placeholder('nis@smkw9jepara.sch.id')
                        ->helperText('Otomatis terisi <NIS/NIP>@smkw9jepara.sch.id saat NIS/NIP diisi; tetap boleh diubah manual.'),

                    Select::make('role')
                        ->label('Peran / Hak Akses')
                        ->required()
                        ->default('users')
                        ->live()
                        ->options(function (?User $record): array {
                            $labels = self::roleLabels();
                            $allowed = UserPolicy::assignableRoles(auth()->user());
                            $opts = array_intersect_key($labels, array_flip($allowed));

                            // Pertahankan nilai peran saat ini bila sekadar membuka tampilan record
                            if ($record && isset($labels[$record->role]) && ! isset($opts[$record->role])) {
                                $opts[$record->role] = $labels[$record->role];
                            }

                            return $opts;
                        }),

                    Toggle::make('is_active')
                        ->label(__('users.account_active_label'))
                        ->default(true)
                        ->helperText(__('users.account_active_helper')),

                    Toggle::make('must_change_password')
                        ->label(__('users.must_change_password_label'))
                        ->default(false)
                        ->helperText(__('users.must_change_password_helper')),

                    TextInput::make('password')
                        ->label(__('users.new_password_label'))
                        ->password()
                        ->revealable()
                        ->dehydrated(fn ($state): bool => filled($state))
                        ->dehydrateStateUsing(fn ($state): ?string => filled($state) ? Hash::make($state) : null)
                        ->required(fn (string $context, Get $get): bool => $context === 'create'
                            && (! in_array($get('role'), ['users', 'assistant'], true) || (blank($get('member_birth_date')) && blank($get('code')))))
                        ->helperText(fn (string $context, Get $get): string => $context === 'edit'
                            ? __('users.password_helper_edit')
                            : (in_array($get('role'), ['users', 'assistant'], true) ? __('users.password_helper_borrower_create') : ''))
                        ->maxLength(255)
                        ->columnSpanFull(),
                ]),

            Section::make(__('users.section_borrower_profile'))
                ->description(__('users.section_borrower_profile_desc'))
                ->columns(2)
                ->visible(fn (Get $get): bool => in_array($get('role'), ['users', 'assistant'], true))
                ->schema([
                    Select::make('member_id')
                        ->label(__('users.link_member_label'))
                        ->placeholder(__('users.link_member_placeholder'))
                        ->searchable()
                        ->preload()
                        ->live()
                        ->options(fn () => Member::query()
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (Member $m): array => [$m->id => $m->label()])
                            ->all())
                        ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                            if (blank($state)) {
                                return;
                            }

                            $member = Member::find($state);
                            if (! $member) {
                                return;
                            }

                            $set('name', $member->name);
                            if (filled($member->code)) {
                                $set('code', $member->code);
                                if (blank($get('email'))) {
                                    $set('email', MemberAccountSync::defaultEmailForCode($member->code, $member->id));
                                }
                            }
                            $set('member_type', $member->member_type ?? Member::TYPE_STUDENT);
                            $set('member_group', $member->group);
                            $set('member_birth_date', $member->birth_date?->format('Y-m-d'));
                        })
                        ->helperText(__('users.link_member_helper'))
                        ->columnSpanFull(),

                    Select::make('member_type')
                        ->label(__('members.member_type_label'))
                        ->options(Member::memberTypeOptions())
                        ->default(Member::TYPE_STUDENT)
                        ->live()
                        ->required(fn (Get $get): bool => $get('role') === 'users')
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                            $currentGroup = (string) ($get('member_group') ?? '');
                            if ($state === Member::TYPE_TEACHER && ($currentGroup === '' || $currentGroup === 'KARYAWAN')) {
                                $set('member_group', MemberAccountSync::defaultGroupForType(Member::TYPE_TEACHER));
                            } elseif ($state === Member::TYPE_EMPLOYEE && ($currentGroup === '' || $currentGroup === 'GURU')) {
                                $set('member_group', MemberAccountSync::defaultGroupForType(Member::TYPE_EMPLOYEE));
                            }
                        }),

                    Select::make('member_group')
                        ->label(__('members.group_label'))
                        ->searchable()
                        ->preload()
                        ->required(fn (Get $get): bool => $get('role') === 'users')
                        ->options(function (Get $get): array {
                            $options = Group::query()->orderBy('label')->pluck('label', 'label')->all();
                            $current = trim((string) ($get('member_group') ?? ''));
                            if ($current !== '' && ! array_key_exists($current, $options)) {
                                $options[$current] = $current;
                            }

                            return $options;
                        })
                        ->createOptionForm([
                            TextInput::make('label')
                                ->label(__('members.group_label'))
                                ->required()
                                ->maxLength(120),
                        ])
                        ->createOptionUsing(fn (array $data): string => MemberAccountSync::ensureGroupExists((string) ($data['label'] ?? '')) ?? ''),

                    DatePicker::make('member_birth_date')
                        ->label(__('members.birth_date_label'))
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->format('Y-m-d')
                        ->placeholder('dd/mm/yyyy')
                        ->closeOnDateSelection()
                        ->maxDate(now())
                        ->live()
                        ->helperText(__('members.birth_date_helper'))
                        ->columnSpanFull(),
                ]),

            Section::make(__('users.section_acl'))
                ->collapsed()
                ->visible(fn (): bool => (bool) auth()->user()?->isSuperadmin())
                ->schema([
                    CheckboxList::make('permissions.allow')
                        ->label(__('users.perm_allow_label'))
                        ->options(\App\Support\Acl::labels())
                        ->columns(2),

                    CheckboxList::make('permissions.deny')
                        ->label(__('users.perm_deny_label'))
                        ->options(\App\Support\Acl::labels())
                        ->columns(2),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('member'))
            ->defaultSort(fn (Builder $query, string $direction): Builder => self::applyDefaultSort($query, $direction))
            ->paginationPageOptions([10, 25, 50, 100, 'all'])
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('name')
                    ->label(__('users.name_label'))
                    ->searchable()
                    ->sortable()
                    ->description(fn (User $record): string => $record->email),

                TextColumn::make('code')
                    ->label(__('users.code_label'))
                    ->badge()
                    ->color('gray')
                    ->copyable()
                    ->searchable()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => self::applyCodeSort($query, $direction))
                    ->placeholder('-'),

                TextColumn::make('role')
                    ->label('Peran / Hak Akses')
                    ->badge()
                    ->sortable(query: fn (Builder $query, string $direction): Builder => self::applyRoleSort($query, $direction))
                    ->formatStateUsing(fn (string $state): string => self::roleLabels()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'superadmin' => 'danger',
                        'admin' => 'warning',
                        'staff' => 'info',
                        'assistant' => 'success',
                        default => 'gray',
                    }),

                TextColumn::make('member.member_type')
                    ->label(__('members.member_type_label'))
                    ->badge()
                    ->state(fn (User $record): ?string => in_array($record->role, ['users', 'assistant'], true)
                        ? ($record->resolvedMember()?->member_type ?? Member::TYPE_STUDENT)
                        : null)
                    ->formatStateUsing(fn (?string $state): string => $state ? (Member::memberTypeOptions()[$state] ?? __('members.type_student')) : '-')
                    ->color(fn (?string $state): string => match ($state) {
                        Member::TYPE_TEACHER => 'success',
                        Member::TYPE_EMPLOYEE => 'warning',
                        Member::TYPE_STUDENT => 'info',
                        default => 'gray',
                    })
                    ->placeholder('-'),

                TextColumn::make('member.group')
                    ->label(__('members.group_label'))
                    ->badge()
                    ->color('gray')
                    ->state(fn (User $record): ?string => $record->resolvedMember()?->group)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('member', fn (Builder $m) => $m->where('group', 'like', "%{$search}%")))
                    ->placeholder('-'),

                IconColumn::make('is_active')
                    ->label(__('common.active'))
                    ->boolean(),

                TextColumn::make('created_at')
                    ->label(__('users.created_label'))
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('role')
                    ->label('Peran / Hak Akses')
                    ->options(function (): array {
                        $labels = self::roleLabels();
                        $actor = auth()->user();

                        return match ($actor?->role) {
                            'superadmin' => $labels,
                            'admin' => array_intersect_key($labels, array_flip(['admin', 'staff', 'assistant', 'users'])),
                            'staff' => array_intersect_key($labels, array_flip(['assistant', 'users'])),
                            default => [],
                        };
                    })
                    ->placeholder(__('common.all')),

                SelectFilter::make('member_type')
                    ->label(__('members.member_type_label'))
                    ->options(Member::memberTypeOptions())
                    ->placeholder(__('common.all'))
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (blank($value)) {
                            return $query;
                        }

                        return $query->whereIn('role', ['users', 'assistant'])
                            ->whereHas('member', fn (Builder $m): Builder => $m->where('member_type', $value));
                    }),

                SelectFilter::make('member_group')
                    ->label(__('members.group_label'))
                    ->options(fn (): array => Group::query()->orderBy('label')->pluck('label', 'label')->all())
                    ->searchable()
                    ->placeholder(__('common.all'))
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (blank($value)) {
                            return $query;
                        }

                        return $query->whereHas('member', fn (Builder $m): Builder => $m->where('group', $value));
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('promoteToAssistant')
                        ->label('Jadikan Admin Prakerin')
                        ->icon('heroicon-o-arrow-up-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('Promosikan Menjadi Admin TJKT (Prakerin)?')
                        ->modalDescription(fn (User $record): string => "{$record->name} akan mendapatkan akses operasional Admin Prakerin (bantu input pinjam/kembali & cetak QR, tanpa akses ACC kritis/hapus/finansial). Profil kelas & riwayat pinjam tetap terjaga.")
                        ->visible(fn (User $record): bool => $record->role === 'users'
                            && (bool) auth()->user()?->can('update', $record)
                            && in_array('assistant', UserPolicy::assignableRoles(auth()->user()), true))
                        ->action(function (User $record): void {
                            $actor = auth()->user();
                            abort_unless($actor !== null && $actor->can('update', $record) && in_array('assistant', UserPolicy::assignableRoles($actor), true), 403);

                            $oldRole = $record->role;
                            $record->update(['role' => 'assistant']);

                            ActivityLogger::log(
                                'user.role_changed',
                                "Mempromosikan {$record->name} ({$record->code}) dari Peminjam menjadi Admin Prakerin",
                                $record,
                                ['from_role' => $oldRole, 'to_role' => 'assistant'],
                            );

                            Notification::make()
                                ->title("{$record->name} kini menjadi Admin Prakerin")
                                ->success()
                                ->send();
                        }),

                    Action::make('demoteToBorrower')
                        ->label('Kembalikan ke Peminjam')
                        ->icon('heroicon-o-arrow-down-circle')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalHeading('Kembalikan Status Menjadi Peminjam?')
                        ->modalDescription(fn (User $record): string => "Hak akses Admin Prakerin untuk {$record->name} akan dicabut dan akun dikembalikan menjadi Peminjam reguler.")
                        ->visible(fn (User $record): bool => $record->role === 'assistant'
                            && (bool) auth()->user()?->can('update', $record)
                            && in_array('users', UserPolicy::assignableRoles(auth()->user()), true))
                        ->action(function (User $record): void {
                            $actor = auth()->user();
                            abort_unless($actor !== null && $actor->can('update', $record) && in_array('users', UserPolicy::assignableRoles($actor), true), 403);

                            $oldRole = $record->role;
                            $record->update(['role' => 'users']);
                            MemberAccountSync::syncFromUser($record);

                            ActivityLogger::log(
                                'user.role_changed',
                                "Mengembalikan peran {$record->name} ({$record->code}) dari Admin Prakerin ke Peminjam",
                                $record,
                                ['from_role' => $oldRole, 'to_role' => 'users'],
                            );

                            Notification::make()
                                ->title("{$record->name} dikembalikan menjadi Peminjam")
                                ->info()
                                ->send();
                        }),

                    Action::make('resetPasswordAwal')
                        ->label(__('members.reset_password'))
                        ->icon('heroicon-o-key')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalHeading('Reset Password ke Awal (DDMMYYYY / ID)?')
                        ->modalDescription(fn (User $record): string => "Password {$record->name} akan direset ke tanggal lahir (DDMMYYYY) atau NIS/NIP bila tanggal lahir kosong, dan wajib ganti saat login berikutnya.")
                        ->visible(fn (User $record): bool => (bool) auth()->user()?->can('update', $record)
                            && in_array($record->role, ['users', 'assistant'], true)
                            && ($record->resolvedMember() !== null || filled($record->code)))
                        ->action(function (User $record): void {
                            $actor = auth()->user();
                            abort_unless($actor !== null && $actor->can('update', $record), 403);

                            $member = $record->resolvedMember();
                            $initialPassword = $member?->defaultInitialPassword() ?: trim((string) ($record->code ?? ''));

                            if ($initialPassword === '') {
                                Notification::make()
                                    ->title('Gagal reset password')
                                    ->body('Akun belum memiliki Tanggal Lahir maupun NIS/NIP.')
                                    ->danger()
                                    ->send();

                                return;
                            }

                            $record->keepMustChangePassword = true;
                            $record->update([
                                'password' => $initialPassword,
                                'must_change_password' => true,
                            ]);
                            $record->keepMustChangePassword = false;

                            ActivityLogger::log(
                                'member.password_reset',
                                "Mereset password awal akun {$record->name} (ID: {$record->code})",
                                $record,
                                ['uses_dob_password' => $member?->birth_date !== null],
                            );

                            Notification::make()
                                ->title(__('members.password_reset_title'))
                                ->body($member?->birth_date
                                    ? __('members.account_created_body_dob', ['code' => $record->code ?: $record->email])
                                    : __('members.account_created_body', ['code' => $record->code ?: $record->email]))
                                ->success()
                                ->send();
                        }),

                    Action::make('toggleAktif')
                        ->label(fn (User $record): string => $record->is_active ? __('users.deactivate') : __('users.activate'))
                        ->icon(fn (User $record): string => $record->is_active ? 'heroicon-o-no-symbol' : 'heroicon-o-check-circle')
                        ->color(fn (User $record): string => $record->is_active ? 'danger' : 'success')
                        ->requiresConfirmation()
                        ->visible(fn (User $record): bool => (bool) auth()->user()?->can('update', $record) && auth()->id() !== $record->id)
                        ->action(function (User $record): void {
                            $actor = auth()->user();
                            abort_unless($actor !== null && $actor->can('update', $record) && $actor->id !== $record->id, 403);

                            $newState = ! $record->is_active;
                            $record->update(['is_active' => $newState]);

                            if ($newState) {
                                ActivityLogger::log(
                                    'user.activated',
                                    "Mengaktifkan kembali akun {$record->name} ({$record->email})",
                                    $record,
                                    ['target_role' => $record->role],
                                );
                            }

                            Notification::make()
                                ->title($record->is_active ? __('users.activated_title') : __('users.deactivated_title'))
                                ->success()
                                ->send();
                        }),

                    EditAction::make()->label(__('common.edit')),
                    DeleteAction::make()->label(__('common.delete')),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkUpdateGroup')
                        ->label('Ubah Grup / Naik Kelas Massal')
                        ->icon('heroicon-o-academic-cap')
                        ->color('info')
                        ->schema([
                            Select::make('target_group')
                                ->label('Grup / Kelas Tujuan')
                                ->searchable()
                                ->preload()
                                ->options(fn (): array => Group::query()->orderBy('label')->pluck('label', 'label')->all())
                                ->required(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $actor = auth()->user();
                            $targetGroup = MemberAccountSync::ensureGroupExists((string) ($data['target_group'] ?? ''));
                            if (! $targetGroup) {
                                return;
                            }

                            $updated = 0;
                            foreach ($records as $user) {
                                if (! $user instanceof User || ! $actor?->can('update', $user)) {
                                    continue;
                                }
                                if (! in_array($user->role, ['users', 'assistant'], true)) {
                                    continue;
                                }
                                $member = $user->resolvedMember() ?? MemberAccountSync::syncFromUser($user, ['group' => $targetGroup]);
                                if ($member) {
                                    $member->update(['group' => $targetGroup]);
                                    $updated++;
                                }
                            }

                            if ($updated > 0) {
                                ActivityLogger::log(
                                    'member.bulk_group_updated',
                                    "Memindahkan {$updated} akun peminjam ke grup {$targetGroup}",
                                    null,
                                    ['count' => $updated, 'target_group' => $targetGroup],
                                );
                            }

                            Notification::make()
                                ->title("{$updated} akun dipindahkan ke {$targetGroup}")
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('bulkResetPasswordAwal')
                        ->label('Reset Password Awal Massal')
                        ->icon('heroicon-o-key')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalHeading('Reset Password Awal (DDMMYYYY / ID) Secara Massal?')
                        ->modalDescription('Seluruh akun Peminjam / Admin Prakerin yang dipilih akan direset passwordnya ke tanggal lahir (DDMMYYYY) atau NIS/NIP bila tanggal lahir kosong, dan wajib mengganti password saat login berikutnya. Akun Super Admin, KKK, & Toolman dilewati otomatis.')
                        ->action(function (Collection $records): void {
                            $actor = auth()->user();
                            $resetCount = 0;
                            $skippedCount = 0;

                            foreach ($records as $user) {
                                if (! $user instanceof User || ! $actor?->can('update', $user)) {
                                    $skippedCount++;
                                    continue;
                                }

                                if (! in_array($user->role, ['users', 'assistant'], true)) {
                                    $skippedCount++;
                                    continue;
                                }

                                $member = $user->resolvedMember();
                                $initialPassword = $member?->defaultInitialPassword() ?: trim((string) ($user->code ?? ''));

                                if ($initialPassword === '') {
                                    $skippedCount++;
                                    continue;
                                }

                                $user->keepMustChangePassword = true;
                                $user->update([
                                    'password' => $initialPassword,
                                    'must_change_password' => true,
                                ]);
                                $user->keepMustChangePassword = false;
                                $resetCount++;
                            }

                            if ($resetCount > 0) {
                                ActivityLogger::log(
                                    'member.bulk_password_reset',
                                    "Mereset password awal (DDMMYYYY / ID) untuk {$resetCount} akun peminjam secara massal",
                                    null,
                                    ['reset_count' => $resetCount, 'skipped_count' => $skippedCount],
                                );
                            }

                            Notification::make()
                                ->title("{$resetCount} akun direset ke password awal")
                                ->body($skippedCount > 0
                                    ? "Password awal memakai tanggal lahir (DDMMYYYY) atau NIS/NIP. {$skippedCount} akun dilewati (non-peminjam atau belum punya ID/tanggal lahir)."
                                    : 'Password awal memakai tanggal lahir (DDMMYYYY) atau NIS/NIP, wajib ganti saat login.')
                                ->{ $resetCount > 0 ? 'success' : 'warning' }()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    DeleteBulkAction::make()
                        ->label(__('common.delete'))
                        ->visible(fn (): bool => in_array(auth()->user()?->role, ['superadmin', 'admin'], true)),
                ]),
            ]);
    }

    public static function applyDefaultSort(Builder $query, string $direction = 'asc'): Builder
    {
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        self::applyRoleSort($query, $dir);
        self::applyCodeSort($query, 'asc');

        return $query->orderBy('users.name', 'asc')->orderBy('users.id', 'asc');
    }

    public static function applyRoleSort(Builder $query, string $direction = 'asc'): Builder
    {
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return $query->orderByRaw(
            "CASE users.role
                WHEN 'superadmin' THEN 1
                WHEN 'admin' THEN 2
                WHEN 'staff' THEN 3
                WHEN 'assistant' THEN 4
                WHEN 'users' THEN 5
                ELSE 99
            END {$dir}"
        );
    }

    public static function applyCodeSort(Builder $query, string $direction = 'asc'): Builder
    {
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return $query
            ->orderByRaw("CASE WHEN users.code IS NULL OR TRIM(users.code) = '' THEN 1 ELSE 0 END ASC")
            ->orderByRaw("CASE WHEN users.code REGEXP '^[0-9]+$' THEN LPAD(users.code, 32, '0') ELSE CONCAT('z', LOWER(users.code)) END {$dir}");
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
