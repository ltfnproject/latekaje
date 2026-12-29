<?php

namespace App\Filament\Resources\DamageTickets\Pages;

use App\Filament\Resources\DamageTickets\DamageTicketResource;
use App\Services\SecureImageService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDamageTicket extends EditRecord
{
    protected static string $resource = DamageTicketResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (! auth()->user()?->canViewFinancials()) {
            unset($data['repair_cost']);
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! auth()->user()?->canViewFinancials()) {
            unset($data['repair_cost']);
        }

        if (
            filled($data['photo_path'] ?? null)
            && is_string($data['photo_path'])
            && str_starts_with($data['photo_path'], 'damage-tickets/raw/')
        ) {
            $data['photo_path'] = SecureImageService::sanitizeStoredImage($data['photo_path'], 'local', 'damage-tickets');
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->label(__('common.delete')),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
