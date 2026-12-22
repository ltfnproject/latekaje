<?php

namespace App\Filament\Resources\Procurements\Pages;

use App\Filament\Resources\Procurements\ProcurementResource;
use App\Models\Procurement;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListProcurements extends ListRecords
{
    protected static string $resource = ProcurementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Catat Barang Masuk'),
        ];
    }

    public function getTabs(): array
    {
        return [
            'semua' => Tab::make('Semua')
                ->badge(fn (): int => Procurement::count()),
            'unprinted' => Tab::make('Ada QR Belum Dicetak')
                ->badge(fn (): int => Procurement::whereHas('assetItems', fn (Builder $q): Builder => $q->whereNull('qr_printed_at'))->count())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas('assetItems', fn (Builder $q): Builder => $q->whereNull('qr_printed_at'))),
            'printed' => Tab::make('Semua Tercetak')
                ->badge(fn (): int => Procurement::whereHas('assetItems')
                    ->whereDoesntHave('assetItems', fn (Builder $q): Builder => $q->whereNull('qr_printed_at'))
                    ->count())
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas('assetItems')
                    ->whereDoesntHave('assetItems', fn (Builder $q): Builder => $q->whereNull('qr_printed_at'))),
        ];
    }
}
