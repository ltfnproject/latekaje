<?php

namespace App\Filament\Resources\BulkStocks\Pages;

use App\Filament\Concerns\RedirectsToPreviousPage;
use App\Filament\Resources\BulkStocks\BulkStockResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBulkStock extends EditRecord
{
    use RedirectsToPreviousPage;

    protected static string $resource = BulkStockResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->label(__('common.delete')),
        ];
    }

    protected function getScanLookupCode(): ?string
    {
        return $this->getRecord()->container_qr;
    }
}
