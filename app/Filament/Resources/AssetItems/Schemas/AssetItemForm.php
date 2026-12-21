<?php

namespace App\Filament\Resources\AssetItems\Schemas;

use App\Models\Asset;
use App\Models\AssetItem;
use App\Models\Location;
use App\Services\AssetCodeGenerator;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class AssetItemForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('asset_id')
                ->label(__('units.asset_label'))
                ->relationship('asset', 'nama_alat')
                ->searchable(['kode_aset', 'nama_alat'])
                ->getOptionLabelFromRecordUsing(fn (Asset $record): string => "[{$record->kode_aset}] {$record->nama_alat}")
                ->preload()
                ->live()
                ->afterStateUpdated(function (mixed $state, Set $set, ?AssetItem $record): void {
                    if ($record || ! $state) {
                        return;
                    }

                    $asset = Asset::with('category')->find($state);
                    if ($asset) {
                        $set('nomor_seri_atau_qr', AssetCodeGenerator::nextUnitQr($asset));
                    }
                })
                ->required(),

            TextInput::make('nomor_seri_atau_qr')
                ->label(__('units.serial_label'))
                ->required()
                ->unique(ignoreRecord: true)
                ->maxLength(255)
                ->suffixAction(
                    Action::make('generate')
                        ->icon('heroicon-o-arrow-path')
                        ->tooltip('Generate kode QR pendek otomatis')
                        ->action(function (Get $get, Set $set): void {
                            $asset = $get('asset_id') ? Asset::with('category')->find($get('asset_id')) : null;
                            $set('nomor_seri_atau_qr', AssetCodeGenerator::nextUnitQr($asset));
                        })
                ),

            TextInput::make('serial_number_pabrik')
                ->label('Nomor Seri Pabrik (S/N)')
                ->placeholder('Opsional — SN tercetak di stiker pabrik')
                ->maxLength(120),

            TextInput::make('jumlah')
                ->label(__('units.qty_created_label'))
                ->numeric()
                ->default(1)
                ->minValue(1)
                ->maxValue(500)
                ->required()
                ->helperText(__('units.qty_created_helper'))
                ->hiddenOn('edit'),

            Textarea::make('sn_manual')
                ->label(__('units.sn_manual_label'))
                ->rows(3)
                ->placeholder(__('units.sn_manual_placeholder'))
                ->helperText(__('units.sn_manual_helper'))
                ->hiddenOn('edit'),

            Select::make('status')
                ->label(__('units.status_label'))
                ->options(AssetItem::statusOptions())
                ->default(AssetItem::STATUS_AVAILABLE)
                ->live()
                ->required(),

            Select::make('kondisi')
                ->label(__('units.condition_label'))
                ->options([
                    'baik' => __('units.condition_good'),
                    'rusak' => __('units.condition_damaged'),
                    'rusak_total' => __('units.condition_total_loss'),
                ])
                ->default('baik')
                ->required()
                ->live()
                ->afterStateUpdated(function (mixed $state, Set $set, Get $get): void {
                    $status = $get('status');
                    if (
                        in_array($state, ['rusak', 'rusak_total'], true)
                        && ! in_array($status, [AssetItem::STATUS_INSTALLED, AssetItem::STATUS_RETIRED], true)
                    ) {
                        $gudangId = Location::where('key', 'gudang')->value('id');

                        if ($gudangId) {
                            $set('location_id', $gudangId);
                        }
                    }
                }),

            Select::make('location_id')
                ->label(__('units.placement_label'))
                ->relationship('location', 'label')
                ->required()
                ->preload()
                ->searchable()
                ->afterStateHydrated(function (Select $component, mixed $state, Set $set, mixed $record): void {
                    if (! $record && blank($state)) {
                        $gudangId = Location::where('key', 'gudang')->value('id');

                        if ($gudangId) {
                            $set('location_id', $gudangId);
                            $component->state($gudangId);
                        }
                    }
                }),

            TextInput::make('storage_spot')
                ->label('Titik Simpan / Rak / Meja')
                ->placeholder('cth: Almari 1 · Rak B, Meja PC-04, Rak Server U3')
                ->maxLength(120),

            Select::make('parent_asset_item_id')
                ->label('Terpasang pada Perangkat Induk (Opsional)')
                ->searchable()
                ->options(fn (?AssetItem $record): array => AssetItem::searchSelectOptions(
                    '',
                    fn ($q) => $q
                        ->when($record, fn ($inner) => $inner->whereKeyNot($record->getKey()))
                        ->where('status', '!=', AssetItem::STATUS_RETIRED),
                ))
                ->getSearchResultsUsing(fn (string $search, ?AssetItem $record): array => AssetItem::searchSelectOptions(
                    $search,
                    fn ($q) => $q
                        ->when($record, fn ($inner) => $inner->whereKeyNot($record->getKey()))
                        ->where('status', '!=', AssetItem::STATUS_RETIRED),
                ))
                ->getOptionLabelUsing(fn (mixed $value): ?string => AssetItem::optionLabelFor($value))
                ->visible(fn (Get $get): bool => $get('status') === AssetItem::STATUS_INSTALLED)
                ->helperText('Ketik kode QR (boleh tanpa awalan TJKT-), S/N pabrik, MAC aktif, nama alat, atau spesifikasi. Unit afkir tidak ditampilkan.'),

            TextInput::make('installed_note')
                ->label('Catatan Pemasangan / Penghapusan')
                ->placeholder('cth: Terpasang di Lab KKPI Meja 04 / Rusak tidak ekonomis diperbaiki')
                ->maxLength(255)
                ->visible(fn (Get $get): bool => in_array($get('status'), [AssetItem::STATUS_INSTALLED, AssetItem::STATUS_RETIRED], true)),

            TextInput::make('purchase_price')
                ->label(__('units.purchase_price_label'))
                ->numeric()
                ->prefix('Rp')
                ->minValue(0)
                ->placeholder('Opsional untuk barang lama')
                ->visible(fn (): bool => (bool) auth()->user()?->canViewFinancials()),

            Placeholder::make('mounted_components_info')
                ->label('Komponen Terpasang di Perangkat Ini')
                ->content(function (?AssetItem $record): string {
                    if (! $record) {
                        return '-';
                    }

                    $components = $record->installedComponents()->with('asset')->get();
                    if ($components->isEmpty()) {
                        return 'Belum ada komponen yang ditautkan.';
                    }

                    return $components
                        ->map(fn (AssetItem $c): string => "{$c->nomor_seri_atau_qr} ({$c->asset?->nama_alat})")
                        ->implode(' • ');
                })
                ->visible(fn (?AssetItem $record): bool => $record !== null && $record->installedComponents()->exists())
                ->columnSpanFull(),

            Section::make('Info Teknis Tambahan (Opsional)')
                ->compact()
                ->columnSpanFull()
                ->schema([
                    Toggle::make('extra_specs.enabled')
                        ->label('Aktifkan Info Teknis Tambahan')
                        ->default(false)
                        ->live()
                        ->helperText('Secara default mati agar form ringkas. Jika mati, info teknis tidak ditampilkan di Cek Alat (Scan QR).'),

                    CheckboxList::make('extra_specs.active_fields')
                        ->label('Pilih Kolom yang Diaktifkan')
                        ->options(AssetItem::optionalSpecFields())
                        ->default([])
                        ->columns(2)
                        ->live()
                        ->visible(fn (Get $get): bool => (bool) $get('extra_specs.enabled') === true),

                    TextInput::make('mac_address')
                        ->label('MAC Address')
                        ->placeholder('cth: AA:BB:CC:DD:EE:FF atau scan barcode MAC')
                        ->maxLength(32)
                        ->helperText('Format AA:BB:CC:DD:EE:FF, AA-BB-CC-DD-EE-FF, aabb.ccdd.eeff, atau 12 digit hex polos otomatis dirapikan. MAC Address unik per 1 unit (tidak diduplikasi saat pembuatan massal > 1 unit).')
                        ->rules([
                            fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                if (blank($value)) {
                                    return;
                                }

                                if (AssetItem::normalizeMacAddress((string) $value) === null) {
                                    $fail('Format MAC Address tidak valid. Gunakan 12 karakter hex (cth: AA:BB:CC:DD:EE:FF, AA-BB-CC-DD-EE-FF, aabb.ccdd.eeff, atau AABBCCDDEEFF).');
                                }
                            },
                        ])
                        ->dehydrateStateUsing(fn (?string $state): ?string => AssetItem::normalizeMacAddress($state))
                        ->visible(fn (Get $get): bool => (bool) $get('extra_specs.enabled') === true
                            && in_array(AssetItem::EXTRA_FIELD_MAC, (array) $get('extra_specs.active_fields'), true)),

                    Textarea::make('extra_specs.technical_note')
                        ->label('Catatan Teknis Khusus Unit')
                        ->rows(3)
                        ->maxLength(1000)
                        ->placeholder('cth: Port Ether4 rusak pakai Ether1-3 / Wajib adaptor 24V 1.2A')
                        ->visible(fn (Get $get): bool => (bool) $get('extra_specs.enabled') === true
                            && in_array(AssetItem::EXTRA_FIELD_TECHNICAL_NOTE, (array) $get('extra_specs.active_fields'), true)),
                ]),
        ]);
    }
}
