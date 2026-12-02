<?php

namespace App\Filament\Resources\Loans\Tables;

use App\Filament\Exports\LoanExporter;
use App\Filament\Resources\Loans\LoanResource;
use App\Models\Loan;
use App\Models\LoanReturn;
use App\Services\LoanService;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class LoansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'assetItem.asset',
                'member',
                'items.sourceKit',
                'approver',
                'verifier',
                'pendingReturns',
                'returns.verifier',
            ]))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('loan_code')
                    ->label('Kode / Barang')
                    ->state(fn (Loan $record): string => $record->primaryCodeLabel())
                    ->description(fn (Loan $record): string => $record->itemsSummary())
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $w) use ($search): void {
                            $w->where('loan_code', 'like', "%{$search}%")
                                ->orWhereHas('assetItem', fn (Builder $q) => $q->where('nomor_seri_atau_qr', 'like', "%{$search}%"))
                                ->orWhereHas('items', fn (Builder $q) => $q
                                    ->where('item_code_snapshot', 'like', "%{$search}%")
                                    ->orWhere('item_name_snapshot', 'like', "%{$search}%"));
                        });
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('id', $direction)),

                TextColumn::make('borrower_name')
                    ->label(__('loans.col_borrower'))
                    ->description(fn (Loan $record): string => trim(
                        (string) $record->group
                        .($record->member ? ' · '.$record->member->memberTypeLabel() : '')
                        .($record->code ? ' · '.$record->code : '')
                    ))
                    ->searchable(['borrower_name', 'group', 'code'])
                    ->sortable(),

                TextColumn::make('loan_type')
                    ->label('Jenis')
                    ->badge()
                    ->state(fn (Loan $record): string => $record->loanTypeLabel())
                    ->color(fn (Loan $record): string => $record->isLongTerm() ? 'info' : 'gray')
                    ->description(function (Loan $record): ?string {
                        if (! $record->isLongTerm()) {
                            return $record->purpose ?: null;
                        }

                        $parts = [];
                        if ($record->due_at) {
                            $parts[] = 'Tempo: '.$record->due_at->format('d M Y H:i');
                        }
                        if ($record->usage_location) {
                            $parts[] = $record->usage_location;
                        }

                        return $parts !== [] ? implode(' · ', $parts) : null;
                    }),

                TextColumn::make('tanggal_pinjam')
                    ->label(__('loans.col_borrowed_at'))
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('tanggal_kembali')
                    ->label(__('loans.col_returned_at'))
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('status')
                    ->label(__('loans.col_status'))
                    ->badge()
                    ->state(fn (Loan $record): string => $record->isOverdue()
                        ? 'Terlambat (Berjangka)'
                        : $record->statusLabel())
                    ->color(fn (Loan $record): string => $record->statusColor())
                    ->description(function (Loan $record): ?string {
                        if ($record->status === Loan::STATUS_REJECTED && filled($record->rejected_reason)) {
                            return 'Alasan: '.$record->rejected_reason;
                        }
                        if ($record->isPendingVerification()) {
                            return 'Foto bukti menunggu cek fisik Toolman/KKK';
                        }
                        if ($progress = $record->returnProgressLabel()) {
                            return $progress;
                        }

                        $parts = [];
                        if ($record->approved_at && $record->approver) {
                            $parts[] = 'ACC: '.$record->approver->name;
                        }
                        if ($record->status === Loan::STATUS_RETURNED && ($checker = $record->returnCheckerName())) {
                            $parts[] = 'Cek: '.$checker;
                        }

                        return $parts !== [] ? implode(' · ', $parts) : null;
                    }),

                TextColumn::make('returned_by')
                    ->label(__('loans.col_returned_by'))
                    ->description(function (Loan $record): string {
                        $checker = $record->returnCheckerName();

                        return trim(
                            ($record->return_relation === 'wakil' ? __('loans.relation_proxy') : __('loans.relation_self'))
                            .($checker ? __('loans.received_by_suffix', ['name' => $checker]) : '')
                        );
                    })
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('return_method')
                    ->label(__('loans.col_method'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === 'petugas' ? __('loans.method_staff') : ($state ? __('loans.method_self') : '-'))
                    ->color(fn (?string $state): string => $state === 'petugas' ? 'info' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('loans.filter_status'))
                    ->options([
                        'aktif_acc_verifikasi' => 'Aktif, Menunggu ACC & Verifikasi',
                        Loan::STATUS_PENDING_APPROVAL => 'Menunggu ACC (Kritis / Berjangka)',
                        Loan::STATUS_PENDING_VERIFICATION => 'Menunggu Verifikasi Kembali',
                        Loan::STATUS_ACTIVE => __('loans.filter_borrowed'),
                        Loan::STATUS_RETURNED => __('loans.filter_returned'),
                        Loan::STATUS_REJECTED => 'Ditolak',
                        'semua' => __('loans.filter_all'),
                    ])
                    ->default('aktif_acc_verifikasi')
                    ->placeholder(__('loans.filter_all'))
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (blank($value) || $value === 'semua') {
                            return $query;
                        }

                        if ($value === 'aktif_acc_verifikasi') {
                            return $query->whereIn('status', [
                                Loan::STATUS_PENDING_APPROVAL,
                                Loan::STATUS_ACTIVE,
                                Loan::STATUS_PENDING_VERIFICATION,
                            ]);
                        }

                        return $query->where('status', $value);
                    }),

                SelectFilter::make('loan_type')
                    ->label('Jenis Peminjaman')
                    ->options(Loan::loanTypeOptions()),
            ])
            ->headerActions([
                ExportAction::make()
                    ->exporter(LoanExporter::class)
                    ->visible(fn (): bool => in_array(auth()->user()?->role, ['superadmin', 'admin', 'staff', 'assistant'], true))
                    ->formats([ExportFormat::Xlsx, ExportFormat::Csv])
                    ->label(__('loans.export_recap'))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success'),
            ])
            ->recordActions([
                Action::make('detailItems')
                    ->label('Detail')
                    ->icon('heroicon-o-list-bullet')
                    ->color('gray')
                    ->modalHeading(fn (Loan $record): string => 'Rincian Peminjaman '.$record->displayCode())
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(function (Loan $record): HtmlString {
                        $record->loadMissing(['items.sourceKit', 'approver', 'verifier', 'returns.verifier']);
                        $rows = '';
                        foreach ($record->items as $li) {
                            $typeBadge = $li->isBulk() ? 'Wadah Massal' : 'Unit Satuan';
                            $kitInfo = $li->sourceKit ? ' · Kit: '.e($li->sourceKit->code) : '';
                            $qtyInfo = $li->isBulk() ? "{$li->qty_borrowed} pcs (kembali {$li->qty_returned})" : ($li->qty_returned > 0 ? '1/1 kembali' : '0/1 belum');
                            $condInfo = $li->return_condition && $li->return_condition !== 'baik'
                                ? ' <span style="color:#dc2626;font-weight:700;">['.e(strtoupper($li->return_condition)).']</span>'
                                : '';
                            $rows .= '<tr>'
                                .'<td style="padding:6px 8px;border-bottom:1px solid #e5e7eb;font-family:monospace;font-weight:700;">'.e($li->item_code_snapshot).'</td>'
                                .'<td style="padding:6px 8px;border-bottom:1px solid #e5e7eb;">'.e($li->item_name_snapshot).$condInfo.'<div style="font-size:11px;color:#6b7280;">'.$typeBadge.$kitInfo.'</div></td>'
                                .'<td style="padding:6px 8px;border-bottom:1px solid #e5e7eb;">'.e($qtyInfo).'</td>'
                                .'<td style="padding:6px 8px;border-bottom:1px solid #e5e7eb;">'.e($li->status).'</td>'
                                .'</tr>';
                        }

                        if ($rows === '') {
                            $rows = '<tr><td colspan="4" style="padding:8px;color:#6b7280;">'.e($record->nama_alat).'</td></tr>';
                        }

                        $returnsHtml = '';
                        if ($record->returns->isNotEmpty()) {
                            $returnsHtml = '<div style="margin-top:12px;"><strong style="font-size:13px;">Riwayat Pengembalian (Parsial / Verifikasi):</strong><ul style="margin:6px 0 0 16px;font-size:12.5px;">';
                            foreach ($record->returns as $ret) {
                                $photoLink = $ret->photo_path
                                    ? ' · <a href="'.e(route('files.loan-returns.photo', $ret)).'" target="_blank" style="color:#d97706;text-decoration:underline;">Lihat Foto</a>'
                                    : '';
                                $checkerTxt = $ret->verifier
                                    ? ($ret->status === LoanReturn::STATUS_REJECTED
                                        ? ' · Ditolak: '.e($ret->verifier->name)
                                        : ' · Cek: '.e($ret->verifier->name))
                                    : '';
                                $noteTxt = $ret->verification_note ? ' — <em>'.e($ret->verification_note).'</em>' : '';
                                $returnsHtml .= '<li style="margin-bottom:4px;"><strong>'.e($ret->statusLabel()).'</strong> · '.e($ret->returned_by).' ('.$ret->totalItemsQty().' pcs · '.e($ret->submitted_at?->format('d M H:i')).')'.$checkerTxt.$photoLink.$noteTxt.'</li>';
                            }
                            $returnsHtml .= '</ul></div>';
                        }

                        $checkerName = $record->returnCheckerName();
                        $checkerLine = $checkerName
                            ? '<div><strong>Dicek Kembali Oleh:</strong> '.e($checkerName)
                                .($record->verified_at ? ' ('.e($record->verified_at->format('d M Y H:i')).')' : '')
                                .'</div>'
                            : '';

                        $meta = '<div style="margin-bottom:10px;font-size:13px;line-height:1.55;">'
                            .'<div><strong>Peminjam:</strong> '.e($record->borrower_name).' ('.e($record->group).')</div>'
                            .'<div><strong>Jenis:</strong> '.e($record->loanTypeLabel()).' · <strong>Status:</strong> '.e($record->statusLabel()).'</div>'
                            .($record->due_at ? '<div><strong>Estimasi Kembali:</strong> '.e($record->due_at->format('d M Y H:i')).'</div>' : '')
                            .($record->usage_location ? '<div><strong>Lokasi Pemakaian:</strong> '.e($record->usage_location).'</div>' : '')
                            .($record->purpose ? '<div><strong>Keperluan:</strong> '.e($record->purpose).'</div>' : '')
                            .($record->approver ? '<div><strong>Diproses ACC Oleh:</strong> '.e($record->approver->name).'</div>' : '')
                            .$checkerLine
                            .($record->rejected_reason ? '<div style="color:#dc2626;"><strong>Alasan Penolakan:</strong> '.e($record->rejected_reason).'</div>' : '')
                            .'</div>';

                        return new HtmlString(
                            $meta
                            .'<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:13px;">'
                            .'<thead><tr style="text-align:left;border-bottom:2px solid #cbd5e1;">'
                            .'<th style="padding:6px 8px;">Kode QR</th>'
                            .'<th style="padding:6px 8px;">Nama Barang</th>'
                            .'<th style="padding:6px 8px;">Jumlah</th>'
                            .'<th style="padding:6px 8px;">Status</th>'
                            .'</tr></thead><tbody>'.$rows.'</tbody></table></div>'
                            .$returnsHtml
                        );
                    }),

                Action::make('approveLoan')
                    ->label('Setujui (ACC)')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (Loan $record): bool => $record->isPendingApproval() && (bool) auth()->user()?->can('approve', $record))
                    ->requiresConfirmation()
                    ->modalHeading('Setujui (ACC) Peminjaman?')
                    ->modalDescription(fn (Loan $record): string => "Menyetujui peminjaman {$record->displayCode()} untuk {$record->borrower_name} ({$record->group}) — {$record->itemsSummary()}. Unit & stok wadah akan langsung dikunci sebagai Dipinjam.")
                    ->action(function (Loan $record): void {
                        $user = auth()->user();
                        abort_unless($user !== null && $user->canApproveLoans(), 403);

                        try {
                            LoanService::approveLoan($record, $user);
                        } catch (ValidationException $e) {
                            Notification::make()
                                ->title('Gagal menyetujui peminjaman')
                                ->body(collect($e->errors())->flatten()->implode(' '))
                                ->danger()
                                ->persistent()
                                ->send();

                            throw $e;
                        }

                        Notification::make()
                            ->title("Peminjaman {$record->displayCode()} disetujui (ACC)")
                            ->success()
                            ->send();
                    }),

                Action::make('rejectLoan')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Loan $record): bool => $record->isPendingApproval() && (bool) auth()->user()?->can('approve', $record))
                    ->modalHeading('Tolak Pengajuan Peminjaman')
                    ->schema([
                        Textarea::make('rejected_reason')
                            ->label('Alasan Penolakan')
                            ->placeholder('cth: Alat sedang dijadwalkan untuk ujian praktik besok')
                            ->required()
                            ->maxLength(255)
                            ->rows(2),
                    ])
                    ->action(function (Loan $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user !== null && $user->canApproveLoans(), 403);

                        LoanService::rejectLoan($record, $user, (string) ($data['rejected_reason'] ?? ''));

                        Notification::make()
                            ->title("Pengajuan {$record->displayCode()} ditolak")
                            ->warning()
                            ->send();
                    }),

                Action::make('verifyReturn')
                    ->label('Verifikasi Kembali')
                    ->icon('heroicon-o-shield-check')
                    ->color('success')
                    ->visible(fn (Loan $record): bool => $record->hasPendingVerification() && (bool) auth()->user()?->can('approve', $record))
                    ->modalHeading(fn (Loan $record): string => 'Verifikasi Fisik Pengembalian '.$record->displayCode())
                    ->modalDescription(function (Loan $record): HtmlString {
                        /** @var LoanReturn|null $pending */
                        $pending = $record->pendingReturns->first() ?? $record->pendingReturns()->latest('id')->first();
                        if (! $pending) {
                            return new HtmlString('<p>Tidak ada pengajuan pengembalian tertunda.</p>');
                        }

                        $photoHtml = $pending->photo_path
                            ? '<div style="margin:8px 0;"><a href="'.e(route('files.loan-returns.photo', $pending)).'" target="_blank">'
                                .'<img src="'.e(route('files.loan-returns.photo', $pending)).'" alt="Bukti Pengembalian" style="max-height:240px;border-radius:8px;border:1px solid #cbd5e1;" />'
                                .'</a><div style="font-size:11px;color:#6b7280;margin-top:3px;">Klik foto untuk memperbesar di tab baru.</div></div>'
                            : '<p style="color:#dc2626;">Tidak ada foto terlampir.</p>';

                        $listHtml = '<ul style="margin:6px 0 0 16px;font-size:13px;">';
                        foreach ((array) ($pending->items_payload ?? []) as $it) {
                            $cond = (string) ($it['condition'] ?? 'baik');
                            $listHtml .= '<li><code>'.e((string) ($it['code'] ?? '-')).'</code> — '.e((string) ($it['name'] ?? '')).' <strong>('.((int) ($it['qty'] ?? 1)).' pcs · '.e($cond).')</strong>'.(filled($it['notes'] ?? null) ? ' — '.e((string) $it['notes']) : '').'</li>';
                        }
                        $listHtml .= '</ul>';

                        return new HtmlString(
                            '<div style="font-size:13px;line-height:1.5;">'
                            .'<div><strong>Dikembalikan oleh:</strong> '.e($pending->returned_by).' ('.e($pending->return_relation).') · <strong>QR Scan:</strong> <code>'.e((string) ($pending->scanned_qr ?: '-')).'</code></div>'
                            .$listHtml
                            .$photoHtml
                            .'</div>'
                        );
                    })
                    ->schema(function (Loan $record): array {
                        /** @var LoanReturn|null $pending */
                        $pending = $record->pendingReturns->first() ?? $record->pendingReturns()->latest('id')->first();
                        $itemOptions = [];
                        foreach ((array) ($pending?->items_payload ?? []) as $it) {
                            $liId = (int) ($it['loan_item_id'] ?? 0);
                            if ($liId > 0) {
                                $itemOptions[$liId] = ($it['code'] ?? '').' — '.($it['name'] ?? '');
                            }
                        }

                        return [
                            Select::make('damaged_loan_item_id')
                                ->label('Laporkan Barang Rusak Saat Cek Fisik? (opsional)')
                                ->options($itemOptions)
                                ->placeholder('Semua barang baik — tidak perlu tiket kerusakan')
                                ->searchable(),

                            Select::make('damaged_condition')
                                ->label('Tingkat Kerusakan (jika pilih barang di atas)')
                                ->options([
                                    'rusak' => 'Rusak Ringan/Sedang (Buka Tiket Servis)',
                                    'rusak_total' => 'Rusak Berat / Total (Kandidat Afkir)',
                                ])
                                ->default('rusak'),

                            TextInput::make('verification_note')
                                ->label('Catatan Verifikasi / Kerusakan (opsional)')
                                ->placeholder('cth: Fisik lengkap dan berfungsi normal')
                                ->maxLength(255),
                        ];
                    })
                    ->action(function (Loan $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user !== null && $user->canApproveLoans(), 403);

                        $pending = $record->pendingReturns()->latest('id')->firstOrFail();

                        $overrides = [];
                        if (filled($data['damaged_loan_item_id'] ?? null)) {
                            $liId = (int) $data['damaged_loan_item_id'];
                            $overrides[$liId] = [
                                'condition' => (string) ($data['damaged_condition'] ?? 'rusak'),
                                'notes' => (string) ($data['verification_note'] ?? 'Kerusakan ditemukan saat verifikasi petugas'),
                            ];
                        }

                        LoanService::verifyReturn($pending, $user, [
                            'verification_note' => (string) ($data['verification_note'] ?? ''),
                            'condition_overrides' => $overrides,
                        ]);

                        Notification::make()
                            ->title("Pengembalian {$record->displayCode()} terverifikasi")
                            ->body($overrides !== [] ? 'Stok diperbarui dan Tiket Kerusakan otomatis dibuat.' : 'Stok barang telah dipulihkan.')
                            ->success()
                            ->send();
                    }),

                Action::make('rejectReturn')
                    ->label('Tolak Kembali')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->visible(fn (Loan $record): bool => $record->hasPendingVerification() && (bool) auth()->user()?->can('approve', $record))
                    ->modalHeading(fn (Loan $record): string => 'Tolak Verifikasi Pengembalian '.$record->displayCode())
                    ->schema([
                        Textarea::make('verification_note')
                            ->label('Alasan Penolakan')
                            ->placeholder('cth: Foto buram / adaptor belum dikembalikan bersama router')
                            ->required()
                            ->maxLength(255)
                            ->rows(2),
                    ])
                    ->action(function (Loan $record, array $data): void {
                        $user = auth()->user();
                        abort_unless($user !== null && $user->canApproveLoans(), 403);

                        $pending = $record->pendingReturns()->latest('id')->firstOrFail();
                        LoanService::rejectReturn($pending, $user, (string) ($data['verification_note'] ?? ''));

                        Notification::make()
                            ->title("Verifikasi kembali {$record->displayCode()} ditolak")
                            ->body('Status transaksi dikembalikan ke Dipinjam agar peminjam melengkapi pengembalian.')
                            ->warning()
                            ->send();
                    }),

                Action::make('kembalikan')
                    ->label(__('loans.action_return'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Loan $record): bool => $record->isActive() && (bool) auth()->user()?->can('view', $record))
                    ->url(fn (Loan $record): string => LoanResource::getUrl('return', ['record' => $record])),

                Action::make('lihatFoto')
                    ->label(__('loans.action_view_photo'))
                    ->icon('heroicon-o-photo')
                    ->color('gray')
                    ->visible(fn (Loan $record): bool => filled($record->return_photo_path) && (bool) auth()->user()?->can('view', $record))
                    ->url(fn (Loan $record): string => route('files.loans.return-photo', $record))
                    ->openUrlInNewTab(),

                Action::make('forceClose')
                    ->label(__('loans.action_force_close'))
                    ->icon('heroicon-o-bolt')
                    ->color('danger')
                    ->visible(fn (Loan $record): bool => ($record->isActive() || $record->isPendingVerification()) && (bool) auth()->user()?->isSuperadmin())
                    ->requiresConfirmation()
                    ->modalHeading(__('loans.force_close_heading'))
                    ->modalDescription(__('loans.force_close_desc'))
                    ->schema([
                        TextInput::make('received_by')
                            ->label(__('loans.form_received_by_label'))
                            ->required()
                            ->default(fn () => auth()->user()?->name),

                        TextInput::make('returned_by')
                            ->label(__('loans.form_returned_by_label'))
                            ->placeholder(__('loans.form_returned_by_placeholder')),
                    ])
                    ->action(function (Loan $record, array $data): void {
                        abort_unless((bool) auth()->user()?->isSuperadmin(), 403);

                        LoanService::forceClose(
                            $record,
                            (string) ($data['received_by'] ?? ''),
                            isset($data['returned_by']) && $data['returned_by'] !== '' ? (string) $data['returned_by'] : null,
                        );

                        Notification::make()
                            ->title(__('loans.force_closed_title'))
                            ->success()
                            ->send();
                    }),
            ]);
    }
}
