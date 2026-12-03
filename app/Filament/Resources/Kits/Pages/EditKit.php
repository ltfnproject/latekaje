<?php

namespace App\Filament\Resources\Kits\Pages;

use App\Filament\Concerns\RedirectsToPreviousPage;
use App\Filament\Resources\Kits\KitResource;
use App\Models\AssetItem;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;

class EditKit extends EditRecord
{
    use RedirectsToPreviousPage;

    protected static string $resource = KitResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printQr')
                ->label('Cetak Stiker QR Kit')
                ->icon('heroicon-o-qr-code')
                ->color('warning')
                ->visible(fn (): bool => Gate::allows('print', AssetItem::class))
                ->url(fn (): string => route('print.qr', ['type' => 'kit', 'ids' => $this->record->id, 'preset' => 'medium_24']))
                ->openUrlInNewTab(),
            DeleteAction::make()->label(__('common.delete')),
        ];
    }

    protected function getScanLookupCode(): ?string
    {
        return $this->getRecord()->code;
    }
}
