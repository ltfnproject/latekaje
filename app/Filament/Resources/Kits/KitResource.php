<?php

namespace App\Filament\Resources\Kits;

use App\Filament\Resources\Kits\Pages\CreateKit;
use App\Filament\Resources\Kits\Pages\EditKit;
use App\Filament\Resources\Kits\Pages\ListKits;
use App\Filament\Resources\Kits\RelationManagers\KitItemsRelationManager;
use App\Models\AssetItem;
use App\Models\Kit;
use App\Models\Loan;
use App\Models\LoanItem;
use App\Models\Location;
use App\Services\ActivityLogger;
use App\Services\AssetCodeGenerator;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class KitResource extends Resource
{
    protected static ?string $model = Kit::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static ?int $navigationSort = 14;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('common.nav_group_master');
    }

    public static function getNavigationLabel(): string
    {
        return 'Kit Custom (1× Scan)';
    }

    public static function getModelLabel(): string
    {
        return 'Kit Custom';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Kit Custom (1× Scan)';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')
                ->label('Kode QR Kit (1× Scan)')
                ->default(fn (): string => AssetCodeGenerator::nextKitCode())
                ->required()
                ->unique(ignoreRecord: true)
                ->maxLength(64)
                ->suffixAction(
                    Action::make('generateKitCode')
                        ->icon('heroicon-o-arrow-path')
                        ->tooltip('Generate kode QR Kit baru')
                        ->action(fn (Set $set) => $set('code', AssetCodeGenerator::nextKitCode()))
                )
                ->helperText('Tempel stiker QR ini di luar kotak/box kit agar peminjaman cukup 1× scan.'),

            TextInput::make('name')
                ->label('Nama Kit / Paket Praktik')
                ->placeholder('cth: Kit Praktik FTTH 01 / Box MikroTik Dasar A')
                ->required()
                ->maxLength(150),

            Select::make('location_id')
                ->label(__('units.placement_label'))
                ->relationship('location', 'label')
                ->default(fn () => Location::where('key', 'gudang')->value('id'))
                ->searchable()
                ->preload()
                ->required(),

            TextInput::make('storage_spot')
                ->label('Titik Simpan / Almari / Rak')
                ->placeholder('cth: Almari 2 · Rak A')
                ->maxLength(120),

            Toggle::make('requires_approval')
                ->label('Wajib ACC KKK / Toolman')
                ->default(false)
                ->helperText('Jika mati, kit tetap otomatis meminta ACC bila di dalamnya ada unit bertanda alat kritis.'),

            Toggle::make('is_active')
                ->label('Kit Aktif (Siap Dipinjam)')
                ->default(true),

            Textarea::make('description')
                ->label('Deskripsi / Daftar Kelengkapan')
                ->rows(2)
                ->maxLength(500)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['location', 'items.assetItem.asset', 'items.bulkStock.asset']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('code')
                    ->label('QR Kit')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('name')
                    ->label('Nama Kit')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Kit $record): string => $record->summaryLabel()),

                TextColumn::make('location.label')
                    ->label(__('units.location_label'))
                    ->badge()
                    ->color('info')
                    ->description(fn (Kit $record): ?string => $record->storage_spot),

                IconColumn::make('critical')
                    ->label('Wajib ACC')
                    ->state(fn (Kit $record): bool => $record->needsApproval())
                    ->boolean()
                    ->trueIcon('heroicon-o-shield-exclamation')
                    ->falseIcon('heroicon-o-check-circle')
                    ->trueColor('warning')
                    ->falseColor('gray'),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),

                TextColumn::make('qr_printed_at')
                    ->label(__('units.print_status_label'))
                    ->badge()
                    ->state(fn (Kit $record): string => $record->isQrPrinted()
                        ? __('units.print_status_printed')
                        : __('units.print_status_unprinted'))
                    ->color(fn (Kit $record): string => $record->isQrPrinted() ? 'success' : 'warning')
                    ->description(fn (Kit $record): ?string => $record->isQrPrinted()
                        ? $record->qr_printed_at->format('d M Y H:i').' · '.max(1, (int) $record->qr_print_count).'×'
                        : null)
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('units.location_label'))
                    ->relationship('location', 'label'),

                SelectFilter::make('qr_print_status')
                    ->label(__('units.print_status_label'))
                    ->options([
                        'unprinted' => __('units.print_status_unprinted'),
                        'printed' => __('units.print_status_printed'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'unprinted' => $query->whereNull('qr_printed_at'),
                            'printed' => $query->whereNotNull('qr_printed_at'),
                            default => $query,
                        };
                    }),
            ])
            ->headerActions([
                Action::make('printUnprintedKitQr')
                    ->label('Cetak QR Kit Belum Dicetak')
                    ->icon('heroicon-o-printer')
                    ->color('warning')
                    ->badge(fn (): ?string => ($c = Kit::whereNull('qr_printed_at')->count()) > 0 ? (string) $c : null)
                    ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                    ->url(fn (): string => route('print.qr', ['type' => 'kit', 'ids' => 'unprinted', 'preset' => 'medium_24']))
                    ->openUrlInNewTab(),

                Action::make('printAllKitQr')
                    ->label('Cetak Semua QR Kit')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                    ->url(fn (): string => route('print.qr', ['type' => 'kit', 'ids' => 'all', 'preset' => 'medium_24']))
                    ->openUrlInNewTab(),
            ])
            ->recordActions([
                Action::make('printQr')
                    ->label('Cetak QR')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                    ->url(fn (Kit $record): string => route('print.qr', ['type' => 'kit', 'ids' => $record->id, 'preset' => 'medium_24']))
                    ->openUrlInNewTab(),
                Action::make('toggleQrPrinted')
                    ->label(fn (Kit $record): string => $record->isQrPrinted()
                        ? __('units.mark_unprinted')
                        : __('units.mark_printed'))
                    ->icon(fn (Kit $record): string => $record->isQrPrinted()
                        ? 'heroicon-o-arrow-path'
                        : 'heroicon-o-check-badge')
                    ->color(fn (Kit $record): string => $record->isQrPrinted() ? 'warning' : 'success')
                    ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                    ->action(function (Kit $record): void {
                        abort_unless(Gate::allows('print', AssetItem::class), 403);

                        if ($record->isQrPrinted()) {
                            $record->update(['qr_printed_at' => null]);
                            Notification::make()->title('Status cetak kit direset ke Belum Dicetak')->info()->send();
                        } else {
                            $record->update([
                                'qr_printed_at' => now(),
                                'qr_print_count' => max(1, (int) $record->qr_print_count + 1),
                            ]);

                            ActivityLogger::log(
                                'kit.qr_printed',
                                "Menandai Kit Custom {$record->code} sebagai Sudah Dicetak QR",
                                $record,
                                ['count' => 1, 'ids' => [$record->getKey()]],
                            );

                            Notification::make()->title('Kit ditandai Sudah Dicetak')->success()->send();
                        }
                    }),
                EditAction::make()->label('Kelola Isi & Edit'),
                DeleteAction::make()
                    ->label(__('common.delete'))
                    ->before(function (DeleteAction $action, Kit $record): void {
                        $hasActiveLoan = LoanItem::query()
                            ->where('source_kit_id', $record->getKey())
                            ->whereHas('loan', fn (Builder $q) => $q->whereIn('status', [
                                Loan::STATUS_ACTIVE,
                                Loan::STATUS_PENDING_APPROVAL,
                                Loan::STATUS_PENDING_VERIFICATION,
                            ]))
                            ->exists();

                        if ($hasActiveLoan) {
                            Notification::make()
                                ->title("Kit {$record->code} tidak dapat dihapus")
                                ->body('Kit ini masih terikat pada peminjaman aktif / menunggu ACC / menunggu verifikasi.')
                                ->warning()
                                ->persistent()
                                ->send();

                            $action->halt();
                        }
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('printBulkQr')
                        ->label('Cetak QR Terpilih')
                        ->icon('heroicon-o-qr-code')
                        ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                        ->action(function (Collection $records) {
                            abort_unless(Gate::allows('print', AssetItem::class), 403);

                            return redirect()->away(
                                route('print.qr', [
                                    'type' => 'kit',
                                    'ids' => $records->pluck('id')->implode(','),
                                    'preset' => 'medium_24',
                                ])
                            );
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('markBulkPrinted')
                        ->label('Tandai Sudah Dicetak')
                        ->icon('heroicon-o-check-badge')
                        ->color('success')
                        ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                        ->action(function (Collection $records): void {
                            abort_unless(Gate::allows('print', AssetItem::class), 403);

                            $ids = $records->pluck('id')->all();
                            $updated = Kit::whereIn('id', $ids)->update([
                                'qr_printed_at' => now(),
                                'qr_print_count' => DB::raw('CASE WHEN qr_print_count = 0 THEN 1 ELSE qr_print_count END'),
                            ]);

                            ActivityLogger::log(
                                'kit.qr_printed',
                                "Menandai {$updated} Kit Custom terpilih sebagai Sudah Dicetak QR",
                                null,
                                ['count' => $updated, 'ids' => array_slice($ids, 0, 50)],
                            );

                            Notification::make()
                                ->title("{$updated} kit ditandai Sudah Dicetak")
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('markBulkUnprinted')
                        ->label('Tandai Belum Dicetak (Cetak Ulang)')
                        ->icon('heroicon-o-arrow-path')
                        ->color('warning')
                        ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                        ->action(function (Collection $records): void {
                            abort_unless(Gate::allows('print', AssetItem::class), 403);

                            $ids = $records->pluck('id')->all();
                            $updated = Kit::whereIn('id', $ids)->update(['qr_printed_at' => null]);

                            Notification::make()
                                ->title("{$updated} kit direset ke Belum Dicetak")
                                ->info()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('pindahRuanganMassal')
                        ->label('Pindah Ruangan Massal')
                        ->icon('heroicon-o-map-pin')
                        ->visible(fn (): bool => in_array(auth()->user()?->role, ['superadmin', 'admin', 'staff'], true))
                        ->form([
                            Select::make('location_id')
                                ->label(__('units.target_location_label'))
                                ->relationship('location', 'label')
                                ->searchable()
                                ->preload()
                                ->required(),
                            TextInput::make('storage_spot')
                                ->label('Titik Simpan Baru (Opsional)')
                                ->maxLength(120),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            abort_unless(in_array(auth()->user()?->role, ['superadmin', 'admin', 'staff'], true), 403);

                            $locationId = (int) $data['location_id'];
                            $update = ['location_id' => $locationId];
                            if (filled($data['storage_spot'] ?? null)) {
                                $update['storage_spot'] = trim((string) $data['storage_spot']);
                            }

                            $ids = $records->pluck('id')->all();
                            $updated = Kit::whereIn('id', $ids)->update($update);
                            $locationLabel = Location::whereKey($locationId)->value('label') ?? '#'.$locationId;

                            ActivityLogger::log(
                                'kit.moved_bulk',
                                "Memindahkan {$updated} Kit Custom secara massal ke {$locationLabel}",
                                null,
                                [
                                    'count' => $updated,
                                    'location_id' => $locationId,
                                    'storage_spot' => $update['storage_spot'] ?? null,
                                    'ids' => array_slice($ids, 0, 50),
                                ],
                            );

                            Notification::make()
                                ->title("{$updated} kit dipindahkan ke {$locationLabel}")
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    DeleteBulkAction::make()
                        ->label(__('common.delete'))
                        ->visible(fn (): bool => in_array(auth()->user()?->role, ['superadmin', 'admin'], true))
                        ->action(function (Collection $records): void {
                            abort_unless(in_array(auth()->user()?->role, ['superadmin', 'admin'], true), 403);

                            $kitIds = $records->pluck('id')->all();
                            $blockedIds = LoanItem::query()
                                ->whereIn('source_kit_id', $kitIds)
                                ->whereHas('loan', fn (Builder $q) => $q->whereIn('status', [
                                    Loan::STATUS_ACTIVE,
                                    Loan::STATUS_PENDING_APPROVAL,
                                    Loan::STATUS_PENDING_VERIFICATION,
                                ]))
                                ->pluck('source_kit_id')
                                ->filter()
                                ->map(fn ($id): int => (int) $id)
                                ->unique()
                                ->all();

                            $blockedKits = $records->filter(fn (Kit $kit): bool => in_array((int) $kit->getKey(), $blockedIds, true));
                            $deletableKits = $records->reject(fn (Kit $kit): bool => in_array((int) $kit->getKey(), $blockedIds, true));

                            $deletedCount = 0;
                            foreach ($deletableKits as $kit) {
                                $kit->delete();
                                $deletedCount++;
                            }

                            if ($blockedKits->isNotEmpty()) {
                                $codes = $blockedKits->pluck('code')->implode(', ');
                                $body = "Kit tidak dihapus karena masih terikat pada peminjaman aktif / menunggu ACC / menunggu verifikasi: {$codes}.";
                                if ($deletedCount > 0) {
                                    $body = "{$deletedCount} kit berhasil dihapus. ".$body;
                                }

                                Notification::make()
                                    ->title('Sebagian atau seluruh kit dilindungi dari penghapusan')
                                    ->body($body)
                                    ->warning()
                                    ->persistent()
                                    ->send();
                            } elseif ($deletedCount > 0) {
                                Notification::make()
                                    ->title("{$deletedCount} kit berhasil dihapus")
                                    ->success()
                                    ->send();
                            }
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->paginated([10, 25, 50, 100, 'all'])
            ->defaultPaginationPageOption(25);
    }

    public static function getRelations(): array
    {
        return [
            KitItemsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKits::route('/'),
            'create' => CreateKit::route('/create'),
            'edit' => EditKit::route('/{record}/edit'),
        ];
    }
}
