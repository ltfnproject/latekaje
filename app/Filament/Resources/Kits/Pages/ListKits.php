<?php

namespace App\Filament\Resources\Kits\Pages;

use App\Filament\Resources\Kits\KitResource;
use App\Models\Kit;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListKits extends ListRecords
{
    protected static string $resource = KitResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Buat Kit Baru'),
        ];
    }

    public function getTabs(): array
    {
        return [
            'semua' => Tab::make('Semua')
                ->badge(fn (): int => Kit::count()),
            'unprinted' => Tab::make('QR Belum Dicetak')
                ->badge(fn (): int => Kit::whereNull('qr_printed_at')->count())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('qr_printed_at')),
            'printed' => Tab::make('QR Sudah Dicetak')
                ->badge(fn (): int => Kit::whereNotNull('qr_printed_at')->count())
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('qr_printed_at')),
        ];
    }
}
