<?php

namespace App\Filament\Resources\DamageTickets;

use App\Filament\Resources\DamageTickets\Pages\CreateDamageTicket;
use App\Filament\Resources\DamageTickets\Pages\EditDamageTicket;
use App\Filament\Resources\DamageTickets\Pages\ListDamageTickets;
use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\DamageTicket;
use App\Services\AssetCodeGenerator;
use App\Services\DamageTicketService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DamageTicketResource extends Resource
{
    protected static ?string $model = DamageTicket::class;

    protected static ?string $recordTitleAttribute = 'ticket_code';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_transactions');
    }

    public static function getNavigationLabel(): string
    {
        return 'Tiket Kerusakan & Servis';
    }

    public static function getModelLabel(): string
    {
        return 'Tiket Kerusakan';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Tiket Kerusakan & Servis';
    }

    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();
        if (! $user || $user->isBorrower()) {
            return null;
        }

        $open = DamageTicket::query()
            ->whereIn('status', [DamageTicket::STATUS_REPORTED, DamageTicket::STATUS_IN_SERVICE])
            ->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('ticket_code')
                ->label('Kode Tiket Servis')
                ->default(fn (): string => AssetCodeGenerator::nextTicketCode())
                ->disabled()
                ->dehydrated(false),

            Select::make('severity')
                ->label('Tingkat Kerusakan')
                ->options(DamageTicket::severityOptions())
                ->default(DamageTicket::SEVERITY_LOW)
                ->required(),

            Select::make('asset_item_id')
                ->label('Unit Fisik Bermasalah')
                ->searchable()
                ->options(fn (): array => AssetItem::searchSelectOptions(
                    '',
                    fn (Builder $q) => $q->where('status', '!=', AssetItem::STATUS_RETIRED),
                    fn (AssetItem $u): string => "{$u->nomor_seri_atau_qr} — ".($u->asset?->nama_alat ?? 'Unit')." ({$u->kondisi})",
                ))
                ->getSearchResultsUsing(fn (string $search): array => AssetItem::searchSelectOptions(
                    $search,
                    fn (Builder $q) => $q->where('status', '!=', AssetItem::STATUS_RETIRED),
                    fn (AssetItem $u): string => "{$u->nomor_seri_atau_qr} — ".($u->asset?->nama_alat ?? 'Unit')." ({$u->kondisi})",
                ))
                ->getOptionLabelUsing(fn (mixed $value): ?string => AssetItem::optionLabelFor(
                    $value,
                    fn (AssetItem $u): string => "{$u->nomor_seri_atau_qr} — ".($u->asset?->nama_alat ?? 'Unit')." ({$u->kondisi})",
                ))
                ->helperText('Ketik kode QR (boleh tanpa awalan TJKT-), S/N pabrik, MAC aktif, nama alat, atau spesifikasi. Kondisi unit otomatis masuk karantina rusak.'),

            Select::make('bulk_stock_id')
                ->label('Atau Wadah Pinjam Massal (opsional)')
                ->searchable()
                ->preload()
                ->options(fn (): array => BulkStock::query()
                    ->orderBy('label')
                    ->get()
                    ->mapWithKeys(fn (BulkStock $b): array => [
                        $b->id => "{$b->container_qr} — {$b->label}",
                    ])
                    ->all()),

            TextInput::make('title')
                ->label('Ringkasan Kerusakan / Gejala')
                ->placeholder('cth: Port Ether2 mati / Adaptor 24V tidak menyala')
                ->required()
                ->maxLength(180)
                ->columnSpanFull(),

            Textarea::make('description')
                ->label('Kronologi / Detail Kerusakan')
                ->rows(3)
                ->maxLength(2000)
                ->columnSpanFull(),

            FileUpload::make('photo_path')
                ->label('Foto Bukti Kerusakan (opsional)')
                ->image()
                ->imageResizeMode('contain')
                ->imageResizeTargetWidth('1600')
                ->imageResizeTargetHeight('1600')
                ->imageResizeUpscale(false)
                ->orientImagesFromExif(true)
                ->disk('local')
                ->directory('damage-tickets/raw')
                ->visibility('private')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(20480)
                ->helperText('Maks 20 MB — otomatis dikompres di perangkat sebelum unggah & disimpan privat.')
                ->columnSpanFull(),

            Textarea::make('diagnosis')
                ->label('Hasil Diagnosis Teknisi / Toolman')
                ->rows(2)
                ->maxLength(2000)
                ->columnSpanFull(),

            Textarea::make('resolution_note')
                ->label('Catatan Perbaikan / Sparepart Dipasang')
                ->rows(2)
                ->maxLength(2000)
                ->columnSpanFull(),

            TextInput::make('repair_cost')
                ->label('Biaya Servis / Sparepart (Rp)')
                ->numeric()
                ->minValue(0)
                ->prefix('Rp')
                ->visible(fn (): bool => (bool) auth()->user()?->canViewFinancials()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'assetItem.asset',
                'bulkStock',
                'loan',
                'reporter',
                'assignee',
            ]))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('ticket_code')
                    ->label('Kode Tiket')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('target')
                    ->label('Unit / Barang')
                    ->state(fn (DamageTicket $record): string => $record->targetLabel())
                    ->description(fn (DamageTicket $record): ?string => $record->loan
                        ? 'Terkait Pinjaman: '.$record->loan->displayCode().' ('.$record->loan->borrower_name.')'
                        : null)
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $w) use ($search): void {
                            $w->where('title', 'like', "%{$search}%")
                                ->orWhere('ticket_code', 'like', "%{$search}%")
                                ->orWhereHas('assetItem', fn (Builder $q) => $q->where('nomor_seri_atau_qr', 'like', "%{$search}%"));
                        });
                    }),

                TextColumn::make('title')
                    ->label('Keluhan / Gejala')
                    ->limit(45)
                    ->tooltip(fn (DamageTicket $record): string => $record->title)
                    ->description(fn (DamageTicket $record): ?string => $record->resolution_note ?: $record->diagnosis),

                TextColumn::make('severity')
                    ->label('Tingkat')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        DamageTicket::SEVERITY_HIGH => 'Berat',
                        DamageTicket::SEVERITY_MEDIUM => 'Sedang',
                        default => 'Ringan',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        DamageTicket::SEVERITY_HIGH => 'danger',
                        DamageTicket::SEVERITY_MEDIUM => 'warning',
                        default => 'info',
                    }),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => DamageTicket::statusOptions()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        DamageTicket::STATUS_REPORTED => 'danger',
                        DamageTicket::STATUS_IN_SERVICE => 'warning',
                        DamageTicket::STATUS_RESOLVED => 'success',
                        DamageTicket::STATUS_RETIRED => 'gray',
                        default => 'gray',
                    }),

                TextColumn::make('repair_cost')
                    ->label('Biaya Servis')
                    ->money('IDR', locale: 'id')
                    ->placeholder('—')
                    ->visible(fn (): bool => (bool) auth()->user()?->canViewFinancials())
                    ->toggleable(),

                TextColumn::make('reported_at')
                    ->label('Dilaporkan')
                    ->dateTime('d M Y H:i')
                    ->description(fn (DamageTicket $record): string => 'Pelapor: '.($record->reporter?->name ?? 'Sistem'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status Tiket')
                    ->options([
                        'terbuka' => 'Aktif (Dilaporkan & Proses Servis)',
                        DamageTicket::STATUS_REPORTED => 'Dilaporkan (Karantina)',
                        DamageTicket::STATUS_IN_SERVICE => 'Proses Servis',
                        DamageTicket::STATUS_RESOLVED => 'Selesai (Kembali Baik)',
                        DamageTicket::STATUS_RETIRED => 'Afkir',
                        'semua' => 'Semua Tiket',
                    ])
                    ->default('terbuka')
                    ->query(function (Builder $query, array $data): Builder {
                        $val = $data['value'] ?? null;
                        if (blank($val) || $val === 'semua') {
                            return $query;
                        }
                        if ($val === 'terbuka') {
                            return $query->whereIn('status', [DamageTicket::STATUS_REPORTED, DamageTicket::STATUS_IN_SERVICE]);
                        }

                        return $query->where('status', $val);
                    }),

                SelectFilter::make('severity')
                    ->label('Tingkat Kerusakan')
                    ->options(DamageTicket::severityOptions()),
            ])
            ->recordActions([
                Action::make('lihatFoto')
                    ->label('Foto')
                    ->icon('heroicon-o-photo')
                    ->color('gray')
                    ->visible(fn (DamageTicket $record): bool => filled($record->photo_path))
                    ->url(fn (DamageTicket $record): string => route('files.damage-tickets.photo', $record))
                    ->openUrlInNewTab(),

                Action::make('startService')
                    ->label('Mulai Servis')
                    ->icon('heroicon-o-wrench')
                    ->color('warning')
                    ->visible(fn (DamageTicket $record): bool => $record->status === DamageTicket::STATUS_REPORTED && (bool) auth()->user()?->can('update', $record))
                    ->schema([
                        Textarea::make('diagnosis')
                            ->label('Diagnosis Awal / Rencana Perbaikan')
                            ->placeholder('cth: Cek IC regulator power / ganti adaptor 24V')
                            ->rows(2)
                            ->maxLength(2000),
                    ])
                    ->action(function (DamageTicket $record, array $data): void {
                        DamageTicketService::startService(
                            $record,
                            auth()->user(),
                            isset($data['diagnosis']) ? (string) $data['diagnosis'] : null,
                        );
                        Notification::make()->title("Tiket {$record->ticket_code} masuk Proses Servis")->success()->send();
                    }),

                Action::make('resolveFixed')
                    ->label('Selesai (Baik)')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (DamageTicket $record): bool => $record->isOpen() && (bool) auth()->user()?->can('update', $record))
                    ->modalHeading(fn (DamageTicket $record): string => "Selesaikan Servis {$record->ticket_code}")
                    ->modalDescription('Menyelesaikan tiket akan otomatis mengembalikan kondisi unit menjadi BAIK (siap dipinjam/dipasang).')
                    ->schema([
                        Textarea::make('resolution_note')
                            ->label('Tindakan Perbaikan / Penggantian Komponen')
                            ->placeholder('cth: Ganti konektor RJ45 & uji ping normal')
                            ->required()
                            ->rows(2)
                            ->maxLength(2000),

                        TextInput::make('repair_cost')
                            ->label('Biaya Servis (Rp, opsional)')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('Rp')
                            ->visible(fn (): bool => (bool) auth()->user()?->canViewFinancials()),
                    ])
                    ->action(function (DamageTicket $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user !== null && (bool) $user->can('update', $record), 403);

                        $cost = $user->canViewFinancials() && isset($data['repair_cost']) && $data['repair_cost'] !== ''
                            ? (int) $data['repair_cost']
                            : null;

                        DamageTicketService::resolveAsFixed(
                            $record,
                            (string) ($data['resolution_note'] ?? ''),
                            $cost,
                            $user,
                        );

                        Notification::make()
                            ->title("Servis {$record->ticket_code} selesai — Unit kembali BAIK")
                            ->success()
                            ->send();
                    }),

                Action::make('retireFromTicket')
                    ->label('Setujui Afkir')
                    ->icon('heroicon-o-archive-box-x-mark')
                    ->color('danger')
                    ->visible(fn (DamageTicket $record): bool => $record->isOpen() && (bool) auth()->user()?->can('retire', $record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (DamageTicket $record): string => "Setujui Afkir {$record->ticket_code}?")
                    ->modalDescription('Unit akan ditandai Afkir / Hapus Buku dan tidak lagi muncul di stok aktif. Hanya KKK / Super Admin yang berwenang.')
                    ->schema([
                        Textarea::make('resolution_note')
                            ->label('Alasan Afkir / Tidak Layak Servis')
                            ->placeholder('cth: Mainboard terbakar, biaya perbaikan melebihi unit baru')
                            ->required()
                            ->rows(2)
                            ->maxLength(2000),
                    ])
                    ->action(function (DamageTicket $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user !== null && (bool) $user->can('retire', $record), 403);

                        DamageTicketService::markAsRetired(
                            $record,
                            (string) ($data['resolution_note'] ?? ''),
                            $user,
                        );

                        Notification::make()
                            ->title("Tiket {$record->ticket_code} & unit ditandai Afkir")
                            ->warning()
                            ->send();
                    }),

                EditAction::make()->label('Edit'),
                DeleteAction::make()->label(__('common.delete')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDamageTickets::route('/'),
            'create' => CreateDamageTicket::route('/create'),
            'edit' => EditDamageTicket::route('/{record}/edit'),
        ];
    }
}
