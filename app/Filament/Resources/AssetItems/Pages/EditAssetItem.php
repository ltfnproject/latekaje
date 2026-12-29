<?php

namespace App\Filament\Resources\AssetItems\Pages;

use App\Filament\Concerns\RedirectsToPreviousPage;
use App\Filament\Resources\AssetItems\AssetItemResource;
use App\Models\AssetItem;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAssetItem extends EditRecord
{
    use RedirectsToPreviousPage;

    protected static string $resource = AssetItemResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (! auth()->user()?->canViewFinancials()) {
            unset($data['purchase_price']);
        }

        $existing = is_array($data['extra_specs'] ?? null) ? $data['extra_specs'] : [];

        $data['extra_specs'] = [
            'enabled' => (bool) ($existing['enabled'] ?? false),
            'active_fields' => array_values(array_filter(
                is_array($existing['active_fields'] ?? null) ? $existing['active_fields'] : [],
                static fn (mixed $field): bool => is_string($field)
            )),
            AssetItem::EXTRA_FIELD_TECHNICAL_NOTE => isset($existing[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE]) && is_string($existing[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE])
                ? $existing[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE]
                : null,
        ];

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! auth()->user()?->canViewFinancials()) {
            unset($data['purchase_price']);
        }

        /** @var AssetItem $record */
        $record = $this->getRecord();
        $existingSpecs = is_array($record->extra_specs) ? $record->extra_specs : [];
        $incomingSpecs = is_array($data['extra_specs'] ?? null) ? $data['extra_specs'] : [];
        $allowedKeys = array_keys(AssetItem::optionalSpecFields());

        $enabled = (bool) ($incomingSpecs['enabled'] ?? false);

        // Saat toggle OFF, CheckboxList disembunyikan (tidak ter-dehydrate) -> pertahankan active_fields lama.
        $activeFields = $enabled && array_key_exists('active_fields', $incomingSpecs)
            ? array_values(array_intersect(
                $allowedKeys,
                array_map('strval', is_array($incomingSpecs['active_fields']) ? $incomingSpecs['active_fields'] : [])
            ))
            : array_values(array_intersect(
                $allowedKeys,
                array_map('strval', is_array($existingSpecs['active_fields'] ?? null) ? $existingSpecs['active_fields'] : [])
            ));

        // Saat field catatan teknis sedang disembunyikan -> pertahankan data lama agar tidak hilang mendadak.
        $technicalNote = array_key_exists(AssetItem::EXTRA_FIELD_TECHNICAL_NOTE, $incomingSpecs)
            ? (filled($incomingSpecs[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE])
                ? trim((string) $incomingSpecs[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE])
                : null)
            : (isset($existingSpecs[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE]) && filled($existingSpecs[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE])
                ? trim((string) $existingSpecs[AssetItem::EXTRA_FIELD_TECHNICAL_NOTE])
                : null);

        $data['extra_specs'] = [
            'enabled' => $enabled,
            'active_fields' => $activeFields,
            AssetItem::EXTRA_FIELD_TECHNICAL_NOTE => $technicalNote,
        ];

        if (array_key_exists('mac_address', $data)) {
            $data['mac_address'] = AssetItem::normalizeMacAddress(
                is_string($data['mac_address']) ? $data['mac_address'] : null
            );
        } else {
            $data['mac_address'] = $record->mac_address;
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
