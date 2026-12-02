<?php

namespace App\Filament\Exports;

use App\Models\Loan;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Carbon;

class LoanExporter extends Exporter
{
    protected static ?string $model = Loan::class;

    public static function getColumns(): array
    {
        $dt = fn ($state) => $state
            ? Carbon::parse($state)->format('d M Y H:i')
            : '-';

        return [
            ExportColumn::make('loan_code')
                ->label('Kode Transaksi')
                ->state(fn (Loan $record): string => $record->displayCode()),

            ExportColumn::make('nama_alat')
                ->label(__('loans.exp_tool'))
                ->state(fn (Loan $record): string => $record->itemsSummary()),

            ExportColumn::make('primary_code')
                ->label(__('loans.exp_qr'))
                ->state(fn (Loan $record): string => $record->primaryCodeLabel()),

            ExportColumn::make('loan_type')
                ->label('Jenis Pinjam')
                ->state(fn (Loan $record): string => $record->loanTypeLabel()),

            ExportColumn::make('code')
                ->label(__('loans.exp_code')),

            ExportColumn::make('borrower_name')
                ->label(__('loans.exp_borrower')),

            ExportColumn::make('group')
                ->label(__('loans.exp_group')),

            ExportColumn::make('tanggal_pinjam')
                ->label(__('loans.exp_borrowed_at'))
                ->formatStateUsing($dt),

            ExportColumn::make('due_at')
                ->label('Estimasi Kembali')
                ->formatStateUsing($dt),

            ExportColumn::make('tanggal_kembali')
                ->label(__('loans.exp_returned_at'))
                ->formatStateUsing($dt),

            ExportColumn::make('usage_location')
                ->label('Lokasi Pemakaian'),

            ExportColumn::make('purpose')
                ->label('Keperluan'),

            ExportColumn::make('status')
                ->label(__('loans.exp_status'))
                ->state(fn (Loan $record): string => $record->statusLabel()),

            ExportColumn::make('lama_hari')
                ->label(__('loans.exp_duration')),

            ExportColumn::make('returned_by')
                ->label(__('loans.exp_returned_by')),

            ExportColumn::make('return_relation')
                ->label(__('loans.exp_returner_status')),

            ExportColumn::make('return_method')
                ->label(__('loans.exp_method')),

            ExportColumn::make('received_by')
                ->label(__('loans.exp_received_by'))
                ->state(fn (Loan $record): string => $record->returnCheckerName() ?? '-'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = __('loans.export_done', ['count' => number_format($export->successful_rows)]);

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.__('loans.export_failed', ['count' => number_format($failedRowsCount)]);
        }

        return $body;
    }
}
