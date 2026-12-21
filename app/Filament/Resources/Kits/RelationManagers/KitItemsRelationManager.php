<?php

namespace App\Filament\Resources\Kits\RelationManagers;

use App\Models\AssetItem;
use App\Models\BulkStock;
use App\Models\Kit;
use App\Models\KitItem;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class KitItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Isi Kit (Unit Fisik & Kabel / Wadah Massal)';

    public string $scanCode = '';

    public string $scanFeedback = '';

    public string $scanFeedbackType = 'info';

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getTabsContentComponent(),
                View::make('filament.components.kit-quick-scan')
                    ->viewData(fn (): array => [
                        'scanFeedback' => $this->scanFeedback,
                        'scanFeedbackType' => $this->scanFeedbackType,
                    ])
                    ->visible(fn (): bool => (bool) auth()->user()?->can('update', $this->getOwnerRecord())),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_AFTER),
            ]);
    }

    public function scanAddToKit(?string $override = null): void
    {
        /** @var Kit $kit */
        $kit = $this->getOwnerRecord();
        abort_unless((bool) auth()->user()?->can('update', $kit), 403);

        $raw = trim((string) ($override ?? $this->scanCode));
        $this->scanCode = '';
        $this->scanFeedback = '';
        $this->scanFeedbackType = 'info';

        if ($raw === '') {
            $this->scanFeedback = 'Masukkan atau scan kode QR terlebih dahulu.';
            $this->scanFeedbackType = 'warning';
            $this->dispatch('lk-kit-scan-refocus');

            return;
        }

        $needle = mb_strtolower($raw);
        $prefixedNeedle = str_starts_with($needle, 'tjkt-') ? $needle : 'tjkt-'.$needle;

        // 1. Cek Unit Fisik (QR penuh, kode pendek tanpa TJKT-, S/N Pabrik, atau MAC Address aktif)
        $unit = AssetItem::query()
            ->with(['asset', 'kitItem.kit'])
            ->where(function (Builder $q) use ($needle, $prefixedNeedle): void {
                $q->whereRaw('LOWER(nomor_seri_atau_qr) = ?', [$needle])
                    ->orWhereRaw('LOWER(nomor_seri_atau_qr) = ?', [$prefixedNeedle])
                    ->orWhere(function (Builder $sn) use ($needle): void {
                        $sn->whereNotNull('serial_number_pabrik')
                            ->whereRaw('LOWER(serial_number_pabrik) = ?', [$needle]);
                    });
            })
            ->first();

        if (! $unit) {
            $normalizedMac = AssetItem::normalizeMacAddress($raw);
            if ($normalizedMac !== null) {
                $unit = AssetItem::query()
                    ->with(['asset', 'kitItem.kit'])
                    ->where('mac_address', $normalizedMac)
                    ->get()
                    ->first(fn (AssetItem $candidate): bool => $candidate->isExtraSpecActive(AssetItem::EXTRA_FIELD_MAC));
            }
        }

        if ($unit) {
            $result = DB::transaction(function () use ($kit, $unit): array {
                $lockedUnit = AssetItem::query()
                    ->with(['asset'])
                    ->lockForUpdate()
                    ->find($unit->getKey());

                if (! $lockedUnit) {
                    return ['type' => 'danger', 'title' => 'Unit tidak ditemukan', 'body' => 'Unit fisik sudah tidak tersedia di database.'];
                }

                if (in_array($lockedUnit->status, [AssetItem::STATUS_INSTALLED, AssetItem::STATUS_RETIRED], true)) {
                    $statusLabel = AssetItem::statusOptions()[$lockedUnit->status] ?? $lockedUnit->status;

                    return [
                        'type' => 'warning',
                        'title' => 'Unit tidak dapat dimasukkan ke Kit',
                        'body' => "Unit {$lockedUnit->nomor_seri_atau_qr} berstatus {$statusLabel} sehingga tidak dapat dimasukkan ke Kit.",
                    ];
                }

                $existingKitItem = KitItem::query()
                    ->with('kit')
                    ->where('asset_item_id', $lockedUnit->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($existingKitItem) {
                    if ((int) $existingKitItem->kit_id === (int) $kit->getKey()) {
                        return [
                            'type' => 'info',
                            'title' => 'Unit sudah ada di Kit ini',
                            'body' => "Unit {$lockedUnit->nomor_seri_atau_qr} sudah ada di dalam Kit ini.",
                        ];
                    }

                    $otherCode = $existingKitItem->kit?->code ?? '-';
                    $otherName = $existingKitItem->kit?->name ?? 'Kit Lain';

                    return [
                        'type' => 'warning',
                        'title' => 'Unit sudah terdaftar di Kit lain',
                        'body' => "Unit {$lockedUnit->nomor_seri_atau_qr} sudah terdaftar di Kit {$otherCode} — {$otherName}.",
                    ];
                }

                $kit->items()->create([
                    'item_type' => KitItem::TYPE_UNIT,
                    'asset_item_id' => $lockedUnit->getKey(),
                    'quantity' => 1,
                ]);

                $nama = $lockedUnit->asset?->nama_alat ?? 'Unit';

                return [
                    'type' => 'success',
                    'title' => "Unit ditambahkan ke Kit",
                    'body' => "{$lockedUnit->nomor_seri_atau_qr} — {$nama} berhasil ditambahkan ke {$kit->code}.",
                ];
            });

            $this->scanFeedback = $result['body'];
            $this->scanFeedbackType = $result['type'];

            $notif = Notification::make()->title($result['title'])->body($result['body']);
            match ($result['type']) {
                'success' => $notif->success()->send(),
                'warning' => $notif->warning()->send(),
                'danger' => $notif->danger()->send(),
                default => $notif->info()->send(),
            };

            if ($result['type'] === 'success') {
                $this->dispatch('lk-cart-beep');
            }
            $this->dispatch('lk-kit-scan-refocus');
            $this->resetTable();

            return;
        }

        // 2. Cek Wadah Pinjam Massal (BulkStock)
        $bulk = BulkStock::query()
            ->with('asset')
            ->whereRaw('LOWER(container_qr) = ?', [$needle])
            ->orWhereRaw('LOWER(container_qr) = ?', [$prefixedNeedle])
            ->first();

        if ($bulk) {
            $result = DB::transaction(function () use ($kit, $bulk): array {
                $existing = $kit->items()
                    ->where('item_type', KitItem::TYPE_BULK)
                    ->where('bulk_stock_id', $bulk->getKey())
                    ->lockForUpdate()
                    ->first();

                $label = $bulk->label ?: ($bulk->asset?->nama_alat ?? $bulk->container_qr);

                if ($existing) {
                    $newQty = (int) $existing->quantity + 1;
                    $existing->update(['quantity' => $newQty]);

                    return [
                        'title' => 'Qty wadah ditambah',
                        'body' => "Qty wadah {$label} ditambah menjadi {$newQty}×",
                    ];
                }

                $kit->items()->create([
                    'item_type' => KitItem::TYPE_BULK,
                    'bulk_stock_id' => $bulk->getKey(),
                    'quantity' => 1,
                ]);

                return [
                    'title' => 'Wadah massal ditambahkan',
                    'body' => "Wadah {$bulk->container_qr} — {$label} ditambahkan ke Kit (1×).",
                ];
            });

            $this->scanFeedback = $result['body'];
            $this->scanFeedbackType = 'success';
            Notification::make()->title($result['title'])->body($result['body'])->success()->send();
            $this->dispatch('lk-cart-beep');
            $this->dispatch('lk-kit-scan-refocus');
            $this->resetTable();

            return;
        }

        // 3. Tidak ditemukan
        $this->scanFeedback = "Kode \"{$raw}\" tidak ditemukan pada Unit Fisik maupun Wadah Pinjam Massal.";
        $this->scanFeedbackType = 'danger';
        Notification::make()
            ->title('Kode tidak ditemukan')
            ->body($this->scanFeedback)
            ->danger()
            ->send();
        $this->dispatch('lk-kit-scan-refocus');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['assetItem.asset', 'assetItem.location', 'bulkStock.asset']))
            ->defaultSort('id', 'asc')
            ->columns([
                TextColumn::make('item_type')
                    ->label('Tipe')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === KitItem::TYPE_BULK ? 'Wadah Massal' : 'Unit Satuan')
                    ->color(fn (string $state): string => $state === KitItem::TYPE_BULK ? 'info' : 'primary'),

                TextColumn::make('kode')
                    ->label('Kode QR')
                    ->badge()
                    ->color('gray')
                    ->state(fn (KitItem $record): string => $record->item_type === KitItem::TYPE_BULK
                        ? (string) ($record->bulkStock?->container_qr ?? '-')
                        : (string) ($record->assetItem?->nomor_seri_atau_qr ?? '-')),

                TextColumn::make('nama')
                    ->label('Nama Alat / Wadah')
                    ->state(fn (KitItem $record): string => $record->item_type === KitItem::TYPE_BULK
                        ? (string) ($record->bulkStock?->label ?: ($record->bulkStock?->asset?->nama_alat ?? '-'))
                        : (string) ($record->assetItem?->asset?->nama_alat ?? '-'))
                    ->description(fn (KitItem $record): ?string => $record->notes),

                TextColumn::make('quantity')
                    ->label('Qty')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn (int $state): string => "{$state}×"),

                TextColumn::make('status_ketersediaan')
                    ->label('Kondisi / Ketersediaan')
                    ->badge()
                    ->state(function (KitItem $record): string {
                        if ($record->item_type === KitItem::TYPE_BULK) {
                            $avail = (int) ($record->bulkStock?->available_qty ?? 0);

                            return $avail >= $record->quantity
                                ? "Tersedia ({$avail} di wadah)"
                                : "Stok Kurang ({$avail}/{$record->quantity})";
                        }

                        $unit = $record->assetItem;
                        if (! $unit) {
                            return 'Unit Dihapus';
                        }

                        if ($unit->kondisi !== 'baik') {
                            return 'Rusak ('.strtoupper($unit->kondisi).')';
                        }

                        return AssetItem::statusOptions()[$unit->status] ?? $unit->status;
                    })
                    ->color(function (KitItem $record): string {
                        if ($record->item_type === KitItem::TYPE_BULK) {
                            return ((int) ($record->bulkStock?->available_qty ?? 0)) >= $record->quantity ? 'success' : 'danger';
                        }

                        $unit = $record->assetItem;
                        if (! $unit || $unit->kondisi !== 'baik') {
                            return 'danger';
                        }

                        return $unit->status === AssetItem::STATUS_AVAILABLE ? 'success' : 'warning';
                    }),
            ])
            ->headerActions([
                Action::make('addUnit')
                    ->label('Tambah Unit Fisik')
                    ->icon('heroicon-o-plus-circle')
                    ->color('primary')
                    ->visible(fn (): bool => (bool) auth()->user()?->can('update', $this->getOwnerRecord()))
                    ->schema([
                        Select::make('asset_item_ids')
                            ->label('Pilih Unit Fisik (Bisa Banyak Sekaligus)')
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => AssetItem::searchSelectOptions(
                                '',
                                fn (Builder $q) => $q
                                    ->whereNotIn('status', [AssetItem::STATUS_INSTALLED, AssetItem::STATUS_RETIRED])
                                    ->whereDoesntHave('kitItem'),
                                fn (AssetItem $u): string => "{$u->nomor_seri_atau_qr} — ".($u->asset?->nama_alat ?? 'Unit')." ({$u->status})",
                            ))
                            ->getSearchResultsUsing(fn (string $search): array => AssetItem::searchSelectOptions(
                                $search,
                                fn (Builder $q) => $q
                                    ->whereNotIn('status', [AssetItem::STATUS_INSTALLED, AssetItem::STATUS_RETIRED])
                                    ->whereDoesntHave('kitItem'),
                                fn (AssetItem $u): string => "{$u->nomor_seri_atau_qr} — ".($u->asset?->nama_alat ?? 'Unit')." ({$u->status})",
                            ))
                            ->getOptionLabelsUsing(fn (array $values): array => AssetItem::optionLabelsFor(
                                $values,
                                fn (AssetItem $u): string => "{$u->nomor_seri_atau_qr} — ".($u->asset?->nama_alat ?? 'Unit')." ({$u->status})",
                            ))
                            ->required()
                            ->helperText('Ketik kode QR (boleh tanpa awalan TJKT-), S/N pabrik, MAC aktif, nama alat, atau spesifikasi. Bisa pilih banyak unit sekaligus; 1 unit fisik hanya bisa berada di 1 kit.'),

                        TextInput::make('notes')
                            ->label('Catatan (opsional)')
                            ->placeholder('cth: Unit utama dalam box')
                            ->maxLength(255),
                    ])
                    ->action(function (array $data): void {
                        /** @var Kit $kit */
                        $kit = $this->getOwnerRecord();
                        abort_unless((bool) auth()->user()?->can('update', $kit), 403);

                        $unitIds = array_values(array_unique(array_filter(
                            array_map('intval', (array) ($data['asset_item_ids'] ?? []))
                        )));
                        $notes = blank($data['notes'] ?? null) ? null : trim((string) $data['notes']);

                        $result = DB::transaction(function () use ($kit, $unitIds, $notes): array {
                            $added = 0;
                            $skipped = 0;

                            foreach ($unitIds as $unitId) {
                                $unit = AssetItem::query()->lockForUpdate()->find($unitId);
                                if (! $unit || in_array($unit->status, [AssetItem::STATUS_INSTALLED, AssetItem::STATUS_RETIRED], true)) {
                                    $skipped++;

                                    continue;
                                }

                                if (KitItem::where('asset_item_id', $unitId)->lockForUpdate()->exists()) {
                                    $skipped++;

                                    continue;
                                }

                                $kit->items()->create([
                                    'item_type' => KitItem::TYPE_UNIT,
                                    'asset_item_id' => $unitId,
                                    'quantity' => 1,
                                    'notes' => $notes,
                                ]);
                                $added++;
                            }

                            return ['added' => $added, 'skipped' => $skipped];
                        });

                        if ($result['added'] > 0) {
                            $body = "{$result['added']} unit fisik berhasil ditambahkan ke Kit.";
                            if ($result['skipped'] > 0) {
                                $body .= " ({$result['skipped']} dilewati karena sudah masuk kit lain / tidak tersedia.)";
                            }
                            Notification::make()->title($body)->success()->send();
                        } else {
                            Notification::make()
                                ->title('Tidak ada unit yang ditambahkan')
                                ->body('Unit yang dipilih sudah terdaftar di kit lain atau tidak tersedia.')
                                ->danger()
                                ->send();
                        }
                    }),

                Action::make('addBulk')
                    ->label('Tambah Kabel / Wadah Massal')
                    ->icon('heroicon-o-cube')
                    ->color('info')
                    ->visible(fn (): bool => (bool) auth()->user()?->can('update', $this->getOwnerRecord()))
                    ->schema([
                        Select::make('bulk_stock_id')
                            ->label('Pilih Wadah Pinjam Massal')
                            ->searchable()
                            ->options(fn (): array => BulkStock::query()
                                ->with('asset')
                                ->orderBy('label')
                                ->limit(50)
                                ->get()
                                ->mapWithKeys(fn (BulkStock $b): array => [
                                    $b->id => "{$b->container_qr} — {$b->label} (tersedia: {$b->available_qty})",
                                ])
                                ->all())
                            ->getSearchResultsUsing(function (string $search): array {
                                $needle = mb_strtolower(trim($search));
                                $like = "%{$needle}%";

                                return BulkStock::query()
                                    ->with('asset')
                                    ->when($needle !== '', function (Builder $q) use ($like): void {
                                        $q->where(function (Builder $w) use ($like): void {
                                            $w->whereRaw('LOWER(container_qr) LIKE ?', [$like])
                                                ->orWhereRaw('LOWER(label) LIKE ?', [$like])
                                                ->orWhereHas('asset', fn (Builder $aq) => $aq->whereRaw('LOWER(nama_alat) LIKE ?', [$like]));
                                        });
                                    })
                                    ->orderBy('label')
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(fn (BulkStock $b): array => [
                                        $b->id => "{$b->container_qr} — {$b->label} (tersedia: {$b->available_qty})",
                                    ])
                                    ->all();
                            })
                            ->getOptionLabelUsing(function (mixed $value): ?string {
                                $b = filled($value) ? BulkStock::with('asset')->find($value) : null;

                                return $b ? "{$b->container_qr} — {$b->label} (tersedia: {$b->available_qty})" : null;
                            })
                            ->required(),

                        TextInput::make('quantity')
                            ->label('Jumlah per 1× Pinjam Kit')
                            ->numeric()
                            ->default(1)
                            ->minValue(1)
                            ->maxValue(200)
                            ->required(),

                        TextInput::make('notes')
                            ->label('Catatan (opsional)')
                            ->placeholder('cth: Patchcord UTP 1m untuk praktik router')
                            ->maxLength(255),
                    ])
                    ->action(function (array $data): void {
                        /** @var Kit $kit */
                        $kit = $this->getOwnerRecord();
                        abort_unless((bool) auth()->user()?->can('update', $kit), 403);

                        $bulkId = (int) $data['bulk_stock_id'];
                        $qty = max(1, (int) $data['quantity']);

                        $existing = $kit->items()
                            ->where('item_type', KitItem::TYPE_BULK)
                            ->where('bulk_stock_id', $bulkId)
                            ->first();

                        if ($existing) {
                            $existing->update([
                                'quantity' => $existing->quantity + $qty,
                                'notes' => blank($data['notes'] ?? null) ? $existing->notes : trim((string) $data['notes']),
                            ]);
                        } else {
                            $kit->items()->create([
                                'item_type' => KitItem::TYPE_BULK,
                                'bulk_stock_id' => $bulkId,
                                'quantity' => $qty,
                                'notes' => blank($data['notes'] ?? null) ? null : trim((string) $data['notes']),
                            ]);
                        }

                        Notification::make()->title('Wadah massal ditambahkan ke Kit')->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('editQty')
                    ->label('Ubah Qty')
                    ->icon('heroicon-o-pencil-square')
                    ->color('gray')
                    ->visible(fn (KitItem $record): bool => $record->item_type === KitItem::TYPE_BULK && (bool) auth()->user()?->can('update', $this->getOwnerRecord()))
                    ->schema([
                        TextInput::make('quantity')
                            ->label('Jumlah')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(200)
                            ->default(fn (KitItem $record): int => $record->quantity)
                            ->required(),
                    ])
                    ->action(function (KitItem $record, array $data): void {
                        abort_unless((bool) auth()->user()?->can('update', $this->getOwnerRecord()), 403);
                        $record->update(['quantity' => max(1, (int) $data['quantity'])]);
                        Notification::make()->title('Jumlah diperbarui')->success()->send();
                    }),

                DeleteAction::make()
                    ->label('Keluarkan')
                    ->modalHeading('Keluarkan Item dari Kit?')
                    ->modalDescription('Item tidak dihapus dari inventaris, hanya dikeluarkan dari paket Kit ini dan dicatat di Audit Log.')
                    ->visible(fn (): bool => (bool) auth()->user()?->can('update', $this->getOwnerRecord())),
            ]);
    }
}
