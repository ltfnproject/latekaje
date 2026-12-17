<?php

namespace App\Filament\Resources\Procurements\RelationManagers;

use App\Filament\Resources\AssetItems\AssetItemResource;
use App\Filament\Resources\AssetItems\Tables\AssetItemsTable;
use App\Models\AssetItem;
use App\Services\GovernanceService;
use App\Services\ProcurementService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AssetItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'assetItems';

    protected static ?string $title = 'Daftar Detail Data Unit (Satuan)';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['asset', 'location', 'parentItem']))
            ->defaultSort('id', 'asc')
            ->columns([
                TextColumn::make('nomor_seri_atau_qr')
                    ->label(__('units.serial_label'))
                    ->badge()
                    ->color('primary')
                    ->copyable()
                    ->searchable()
                    ->sortable(),

                TextColumn::make('asset.nama_alat')
                    ->label(__('units.name_label'))
                    ->searchable()
                    ->sortable()
                    ->description(fn (AssetItem $record): ?string => $record->asset?->spesifikasi),

                TextColumn::make('serial_number_pabrik')
                    ->label('S/N Pabrik')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('location.label')
                    ->label(__('units.location_label'))
                    ->badge()
                    ->color('info')
                    ->description(fn (AssetItem $record): ?string => $record->storage_spot),

                TextColumn::make('status')
                    ->label(__('units.status_label'))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        AssetItem::STATUS_AVAILABLE => 'success',
                        AssetItem::STATUS_BORROWED => 'warning',
                        AssetItem::STATUS_INSTALLED => 'info',
                        AssetItem::STATUS_RETIRED => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => AssetItem::statusOptions()[$state] ?? (string) $state),

                TextColumn::make('kondisi')
                    ->label(__('units.condition_label'))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'baik' => 'success',
                        'rusak' => 'warning',
                        'rusak_total' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'baik' => __('units.condition_good'),
                        'rusak' => __('units.condition_damaged'),
                        'rusak_total' => __('units.condition_total_loss'),
                        default => (string) $state,
                    }),

                TextColumn::make('qr_printed_at')
                    ->label(__('units.print_status_label'))
                    ->badge()
                    ->state(fn (AssetItem $record): string => $record->isQrPrinted()
                        ? __('units.print_status_printed')
                        : __('units.print_status_unprinted'))
                    ->color(fn (AssetItem $record): string => $record->isQrPrinted() ? 'success' : 'warning')
                    ->description(fn (AssetItem $record): ?string => $record->isQrPrinted()
                        ? $record->qr_printed_at->format('d M Y H:i').' · '.max(1, (int) $record->qr_print_count).'×'
                        : null),

                TextColumn::make('purchase_price')
                    ->label('Harga Perolehan')
                    ->money('IDR', locale: 'id')
                    ->placeholder('—')
                    ->visible(fn (): bool => (bool) auth()->user()?->canViewFinancials())
                    ->toggleable(),
            ])
            ->headerActions([
                Action::make('printBatchQr')
                    ->label('Cetak Semua QR Batch Ini')
                    ->icon('heroicon-o-printer')
                    ->color('primary')
                    ->visible(fn (): bool => Gate::allows('print', AssetItem::class)
                        && $this->getOwnerRecord()->assetItems()->exists())
                    ->url(fn (): string => route('print.qr', ['procurement_id' => $this->getOwnerRecord()->getKey()]))
                    ->openUrlInNewTab(),

                Action::make('attachUnassignedUnits')
                    ->label('+ Masukkan Unit Non-Batch')
                    ->icon('heroicon-o-plus-circle')
                    ->color('success')
                    ->visible(fn (): bool => $this->getOwnerRecord()->isGenerated()
                        && GovernanceService::canManageProcurements(auth()->user()))
                    ->modalHeading(fn (): string => "Masukkan Unit Non-Batch ke {$this->getOwnerRecord()->batch_code}")
                    ->schema([
                        Select::make('unit_ids')
                            ->label('Pilih Unit Fisik Tanpa Batch')
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => AssetItem::query()
                                ->with('asset')
                                ->whereNull('procurement_id')
                                ->orderBy('nomor_seri_atau_qr')
                                ->limit(200)
                                ->get()
                                ->mapWithKeys(fn (AssetItem $item): array => [
                                    $item->getKey() => $item->displayLabel(),
                                ])
                                ->all())
                            ->getSearchResultsUsing(function (string $search): array {
                                $term = trim($search);

                                return AssetItem::query()
                                    ->with('asset')
                                    ->whereNull('procurement_id')
                                    ->when($term !== '', function (Builder $q) use ($term): void {
                                        $q->where(function (Builder $sub) use ($term): void {
                                            $sub->where('nomor_seri_atau_qr', 'like', "%{$term}%")
                                                ->orWhere('serial_number_pabrik', 'like', "%{$term}%")
                                                ->orWhereHas('asset', fn (Builder $aq) => $aq->where('nama_alat', 'like', "%{$term}%"));
                                        });
                                    })
                                    ->orderBy('nomor_seri_atau_qr')
                                    ->limit(100)
                                    ->get()
                                    ->mapWithKeys(fn (AssetItem $item): array => [
                                        $item->getKey() => $item->displayLabel(),
                                    ])
                                    ->all();
                            })
                            ->getOptionLabelsUsing(function (array $values): array {
                                $ids = array_filter(array_map('intval', $values), fn (int $id): bool => $id > 0);
                                if ($ids === []) {
                                    return [];
                                }

                                return AssetItem::query()
                                    ->with('asset')
                                    ->whereNull('procurement_id')
                                    ->whereIn('id', $ids)
                                    ->get()
                                    ->mapWithKeys(fn (AssetItem $item): array => [
                                        $item->getKey() => $item->displayLabel(),
                                    ])
                                    ->all();
                            })
                            ->required()
                            ->helperText('Hanya menampilkan unit fisik yang belum tertaut ke batch pengadaan mana pun.'),
                    ])
                    ->action(function (array $data): void {
                        abort_unless(GovernanceService::canManageProcurements(auth()->user()), 403);

                        $unitIds = is_array($data['unit_ids'] ?? null) ? $data['unit_ids'] : [];

                        try {
                            $res = ProcurementService::reassignUnitsToProcurement(
                                $unitIds,
                                $this->getOwnerRecord(),
                                auth()->user(),
                            );

                            Notification::make()
                                ->title("{$res['moved']} unit ditambahkan ke batch {$this->getOwnerRecord()->batch_code}")
                                ->body('QR lama, S/N, lokasi, status, & riwayat peminjaman unit tetap utuh.')
                                ->success()
                                ->send();
                        } catch (ValidationException $e) {
                            Notification::make()
                                ->title('Gagal memasukkan unit ke batch')
                                ->body(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                                ->danger()
                                ->persistent()
                                ->send();
                        }
                    }),
            ])
            ->recordActions([
                Action::make('printUnitQr')
                    ->label(__('units.print_qr'))
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                    ->url(fn (AssetItem $record): string => route('print.qr', ['ids' => $record->getKey()]))
                    ->openUrlInNewTab(),
                Action::make('reassignBatch')
                    ->label('Pindah / Lepas Batch')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('info')
                    ->visible(fn (): bool => GovernanceService::canManageProcurements(auth()->user()))
                    ->modalHeading(fn (AssetItem $record): string => "Pindah / Lepas Batch — {$record->nomor_seri_atau_qr}")
                    ->schema(fn (): array => AssetItemsTable::reassignBatchFormSchema((int) $this->getOwnerRecord()->getKey()))
                    ->action(fn (AssetItem $record, array $data) => AssetItemsTable::handleReassignUnitsAction([$record->getKey()], $data)),
                Action::make('editUnit')
                    ->label(__('common.edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (AssetItem $record): bool => Gate::allows('update', $record))
                    ->url(fn (AssetItem $record): string => AssetItemResource::getUrl('edit', ['record' => $record])),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('reassignBatchBulk')
                        ->label('Pindah / Lepas Batch')
                        ->icon('heroicon-o-arrows-right-left')
                        ->color('info')
                        ->visible(fn (): bool => GovernanceService::canManageProcurements(auth()->user()))
                        ->modalHeading('Pindah / Lepas Batch Unit Terpilih')
                        ->schema(fn (): array => AssetItemsTable::reassignBatchFormSchema((int) $this->getOwnerRecord()->getKey()))
                        ->action(fn (Collection $records, array $data) => AssetItemsTable::handleReassignUnitsAction($records->pluck('id')->all(), $data))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->emptyStateHeading('Tidak ada unit satuan pada batch ini')
            ->emptyStateDescription('Batch ini mungkin hanya berisi Wadah Pinjam Massal / Bahan Habis Pakai, atau belum digenerate.');
    }
}
