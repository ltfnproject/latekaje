<?php

namespace App\Filament\Resources\AssetItems\Pages;

use App\Filament\Resources\AssetItems\AssetItemResource;
use App\Models\AssetItem;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListAssetItems extends ListRecords
{
    protected static string $resource = AssetItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('units.create_action')),
        ];
    }

    public function getTabs(): array
    {
        return [
            'semua' => Tab::make('Semua')
                ->badge(fn (): int => AssetItem::count()),
            'unprinted' => Tab::make('QR Belum Dicetak')
                ->badge(fn (): int => AssetItem::whereNull('qr_printed_at')->count())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('qr_printed_at')),
            'printed' => Tab::make('QR Sudah Dicetak')
                ->badge(fn (): int => AssetItem::whereNotNull('qr_printed_at')->count())
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('qr_printed_at')),
        ];
    }
}
