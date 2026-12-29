<?php

namespace App\Filament\Resources\Procurements\Pages;

use App\Filament\Resources\Procurements\ProcurementResource;
use App\Models\AssetItem;
use App\Services\GovernanceService;
use App\Services\ProcurementService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ViewProcurement extends ViewRecord
{
    protected static string $resource = ProcurementResource::class;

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
                ->modalHeading(fn (): string => "Cetak QR — Batch {$this->record->batch_code}")
                ->modalDescription('Pilih jenis barang dan status cetak sebelum membuka halaman cetak. Tautan terbuka langsung di tab baru.')
                ->schema(fn (): array => ProcurementResource::printBatchQrFormSchema($this->record))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup'),

            Action::make('transferPhotos')
                ->label('Pindahkan / Salin Foto')
                ->icon('heroicon-o-arrows-right-left')
                ->color('info')
                ->visible(fn (): bool => ! empty($this->record->photo_paths)
                    && GovernanceService::canManageProcurements(auth()->user()))
                ->modalHeading(fn (): string => "Pindahkan / Salin Foto — {$this->record->batch_code}")
                ->schema(fn (): array => ProcurementResource::transferPhotosFormSchema($this->record))
                ->action(function (array $data): void {
                    abort_unless(GovernanceService::canManageProcurements(auth()->user()), 403);

                    if (ProcurementResource::handleTransferPhotosAction($this->record, $data)) {
                        $this->record->refresh();
                        $this->fillForm();
                    }
                }),

            EditAction::make()
                ->label(__('common.edit'))
                ->visible(fn (): bool => Gate::allows('update', $this->record)),

            Action::make('rollbackGeneration')
                ->label('Reset Generate (Hapus Unit)')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->visible(fn (): bool => $this->record->isGenerated() && Gate::allows('delete', $this->record))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => "Reset Generate Batch {$this->record->batch_code}?")
                ->modalDescription('Seluruh unit satuan, tambahan stok wadah massal, dan tambahan stok BHP yang dibuat oleh batch ini akan dihapus/dikembalikan ke status draft. Untuk sekadar mengubah harga, rak, SN, atau jumlah tanpa menghapus QR lama, cukup gunakan tombol Ubah.')
                ->action(function (): void {
                    abort_unless(Gate::allows('delete', $this->record), 403);

                    try {
                        $res = ProcurementService::rollbackGeneration($this->record);
                        Notification::make()
                            ->title('Generate batch berhasil dibatalkan')
                            ->body("{$res['units_deleted']} unit dihapus, {$res['bulk_reverted']} stok massal & {$res['consumables_reverted']} stok BHP dikembalikan. Silakan klik Ubah untuk memperbaiki batch.")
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

                    return "Batch ini akan dihapus beserta {$unitCount} unit fisik satuan, tambahan stok wadah massal, {$consumableQty} stok Bahan Habis Pakai, dan foto kedatangannya. Tindakan ini tidak dapat dibatalkan.";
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
}
