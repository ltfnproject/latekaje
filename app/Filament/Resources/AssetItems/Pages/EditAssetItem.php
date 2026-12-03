<?php

namespace App\Filament\Resources\AssetItems\Pages;

use App\Filament\Concerns\RedirectsToPreviousPage;
use App\Filament\Resources\AssetItems\AssetItemResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAssetItem extends EditRecord
{
    use RedirectsToPreviousPage;

    protected static string $resource = AssetItemResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! auth()->user()?->canViewFinancials()) {
            unset($data['purchase_price']);
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->label(__('common.delete')),
        ];
    }

    protected function getScanLookupCode(): ?string
    {
        return $this->getRecord()->nomor_seri_atau_qr;
    }
}
