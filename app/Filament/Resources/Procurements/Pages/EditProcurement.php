<?php

namespace App\Filament\Resources\Procurements\Pages;

use App\Filament\Resources\Procurements\ProcurementResource;
use App\Models\AssetItem;
use App\Services\ProcurementService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditProcurement extends EditRecord
{
    protected static string $resource = ProcurementResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    /** @var array<string, mixed>|null */
    protected ?array $previousSnapshot = null;

    /** @var array{units_updated: int, units_created: int, units_deleted: int, bulk_delta: int, consumables_delta: int}|null */
    protected ?array $syncSummary = null;

    protected function beforeSave(): void
    {
        $this->previousSnapshot = $this->record->isGenerated()
            ? ProcurementService::captureSnapshot($this->record)
            : null;
        $this->syncSummary = null;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['photo_paths'] = ProcurementService::sanitizePhotos($data['photo_paths'] ?? []);

        return $data;
    }

    protected function afterSave(): void
    {
        if (! $this->record->isGenerated() || $this->previousSnapshot === null) {
            return;
        }

        try {
            $this->syncSummary = ProcurementService::syncGeneratedInventory($this->record, $this->previousSnapshot);
        } catch (ValidationException $e) {
            Notification::make()
                ->title('Perubahan batch tidak dapat disimpan')
                ->body(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    protected function getSavedNotification(): ?Notification
    {
        if ($this->syncSummary === null) {
            return parent::getSavedNotification();
        }

        $parts = [];
        if ($this->syncSummary['units_updated'] > 0) {
            $parts[] = "{$this->syncSummary['units_updated']} unit diperbarui";
        }
        if ($this->syncSummary['units_created'] > 0) {
            $parts[] = "+{$this->syncSummary['units_created']} unit baru";
        }
        if ($this->syncSummary['units_deleted'] > 0) {
            $parts[] = "-{$this->syncSummary['units_deleted']} unit dihapus";
        }
        if ($this->syncSummary['bulk_delta'] !== 0) {
            $sign = $this->syncSummary['bulk_delta'] > 0 ? '+' : '';
            $parts[] = "{$sign}{$this->syncSummary['bulk_delta']} stok massal";
        }
        if ($this->syncSummary['consumables_delta'] !== 0) {
            $sign = $this->syncSummary['consumables_delta'] > 0 ? '+' : '';
            $parts[] = "{$sign}{$this->syncSummary['consumables_delta']} stok BHP";
        }

        return Notification::make()
            ->success()
            ->title('Batch barang masuk berhasil diperbarui')
            ->body($parts !== []
                ? 'Inventaris otomatis disinkronkan: '.implode(', ', $parts).'.'
                : 'Info batch & rincian berhasil diperbarui.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printBatchQr')
                ->label('Cetak QR Batch Ini')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->visible(fn (): bool => $this->record->isGenerated()
                    && $this->record->assetItems()->exists()
                    && Gate::allows('print', AssetItem::class))
                ->url(fn (): string => route('print.qr', ['procurement_id' => $this->record->getKey()]))
                ->openUrlInNewTab(),

            Action::make('generateInventory')
                ->label('Generate Unit & Stok Sekarang')
                ->icon('heroicon-o-bolt')
                ->color('success')
                ->visible(fn (): bool => ! $this->record->isGenerated())
                ->requiresConfirmation()
                ->action(function (): void {
                    abort_unless(Gate::allows('update', $this->record), 403);

                    try {
                        $result = ProcurementService::generateInventory($this->record);
                        Notification::make()
                            ->title('Inventaris berhasil digenerate')
                            ->body("Dibuat {$result['units_created']} unit satuan, +{$result['bulk_added']} stok massal, & +{$result['consumables_added']} stok BHP.")
                            ->success()
                            ->send();
                        $this->redirect(ProcurementResource::getUrl('view', ['record' => $this->record]));
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title('Gagal generate inventaris')
                            ->body(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('rollbackGeneration')
                ->label('Reset Generate (Hapus Unit)')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->visible(fn (): bool => $this->record->isGenerated() && Gate::allows('delete', $this->record))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => "Reset Generate Batch {$this->record->batch_code}?")
                ->modalDescription('Seluruh unit satuan, tambahan stok wadah massal, dan tambahan stok BHP yang dibuat oleh batch ini akan dihapus/dikembalikan ke status draft. Untuk sekadar mengubah harga, rak, SN, atau jumlah tanpa menghapus QR lama, cukup edit langsung di form lalu klik Simpan.')
                ->action(function (): void {
                    abort_unless(Gate::allows('delete', $this->record), 403);

                    try {
                        $res = ProcurementService::rollbackGeneration($this->record);
                        Notification::make()
                            ->title('Generate batch dibatalkan')
                            ->body("{$res['units_deleted']} unit dihapus, {$res['bulk_reverted']} stok massal & {$res['consumables_reverted']} stok BHP dikembalikan. Silakan ubah rincian lalu klik Generate lagi.")
                            ->success()
                            ->send();
                        $this->redirect(ProcurementResource::getUrl('edit', ['record' => $this->record]));
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title('Tidak dapat membatalkan batch')
                            ->body(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),

            Action::make('cancelAndDelete')
                ->label('Batalkan & Hapus Batch')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn (): bool => Gate::allows('delete', $this->record))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => "Batalkan & Hapus Batch {$this->record->batch_code}?")
                ->modalDescription(function (): string {
                    $unitCount = $this->record->assetItems()->count();
                    $consumableQty = (int) $this->record->consumableTransactions()->sum('quantity');

                    return "Membatalkan batch ini akan menghapus {$unitCount} unit fisik satuan, mengurangi tambahan stok wadah massal, mengembalikan {$consumableQty} stok Bahan Habis Pakai, dan menghapus foto kedatangan. Lanjutkan?";
                })
                ->action(function (): void {
                    abort_unless(Gate::allows('delete', $this->record), 403);

                    try {
                        $res = ProcurementService::cancelAndDelete($this->record);
                        Notification::make()
                            ->title('Batch barang masuk dibatalkan & dihapus')
                            ->body("{$res['units_deleted']} unit satuan dihapus, {$res['bulk_reverted']} stok massal & {$res['consumables_reverted']} stok BHP dikembalikan.")
                            ->success()
                            ->send();
                        $this->redirect(ProcurementResource::getUrl('index'));
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title('Tidak dapat membatalkan batch')
                            ->body(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }
}
