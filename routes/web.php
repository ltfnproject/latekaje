<?php

use App\Http\Controllers\DeviceAgentDownloadController;
use App\Http\Controllers\DeviceUsageReportController;
use App\Http\Controllers\InventoryReportController;
use App\Http\Controllers\PrintQrController;
use App\Http\Controllers\PrivateFileController;
use App\Http\Controllers\StockOpnameReportController;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::middleware(['auth', EnsureUserIsActive::class])->group(function (): void {
    Route::get('/print-qr', PrintQrController::class)->name('print.qr');
    Route::post('/print-qr/mark-printed', [PrintQrController::class, 'markPrinted'])
        ->name('print.qr.mark-printed');
    Route::get('/print-qr/export-ptouch', [PrintQrController::class, 'exportPtouchCsv'])
        ->name('print.qr.export-ptouch');
    Route::get('/print-qr/export-ptouch-xlsx', [PrintQrController::class, 'exportPtouchXlsx'])
        ->name('print.qr.export-ptouch-xlsx');
    Route::get('/print-qr/export-ptouch-lbx', [PrintQrController::class, 'exportPtouchLbx'])
        ->name('print.qr.export-ptouch-lbx');
    Route::get('/print-qr/export-ptouch-lbxs', [PrintQrController::class, 'exportPtouchLbxs'])
        ->name('print.qr.export-ptouch-lbxs');
    Route::get('/print-qr/export-ptouch-zip', [PrintQrController::class, 'exportPtouchZip'])
        ->name('print.qr.export-ptouch-zip');

    Route::get('/files/loans/{loan}/return-photo', [PrivateFileController::class, 'loanReturnPhoto'])
        ->name('files.loans.return-photo');

    Route::get('/files/loan-returns/{loanReturn}/photo', [PrivateFileController::class, 'loanReturnBatchPhoto'])
        ->name('files.loan-returns.photo');

    Route::get('/files/damage-tickets/{damageTicket}/photo', [PrivateFileController::class, 'damageTicketPhoto'])
        ->name('files.damage-tickets.photo');

    Route::get('/files/procurements/{procurement}/photos/{index}', [PrivateFileController::class, 'procurementPhoto'])
        ->whereNumber('index')
        ->name('files.procurements.photo');

    Route::get('/files/agent/download', [DeviceAgentDownloadController::class, 'downloadExe'])
        ->name('files.agent.download');
    Route::get('/files/agent/install-script', [DeviceAgentDownloadController::class, 'downloadInstallScript'])
        ->name('files.agent.install-script');
    Route::get('/files/agent/update-package', [DeviceAgentDownloadController::class, 'downloadUpdatePackage'])
        ->name('files.agent.update-package');
    Route::get('/files/agent/package/{deviceClient}', [DeviceAgentDownloadController::class, 'downloadPackage'])
        ->name('files.agent.package');

    Route::get('/reports/kir/print', [InventoryReportController::class, 'printKir'])
        ->name('reports.kir.print');
    Route::get('/reports/global/print', [InventoryReportController::class, 'printGlobal'])
        ->name('reports.global.print');
    Route::get('/reports/operations/print', [InventoryReportController::class, 'printOperations'])
        ->name('reports.operations.print');
    Route::get('/reports/export-excel', [InventoryReportController::class, 'exportExcel'])
        ->name('reports.export-excel');

    Route::get('/reports/stock-opname/{stockOpname}/print', [StockOpnameReportController::class, 'printBeritaAcara'])
        ->name('reports.stock-opname.print');
    Route::get('/reports/stock-opname/{stockOpname}/export-excel', [StockOpnameReportController::class, 'exportExcel'])
        ->name('reports.stock-opname.export-excel');

    Route::get('/reports/device-usage/print', [DeviceUsageReportController::class, 'print'])
        ->name('reports.device-usage.print');
    Route::get('/reports/device-usage/export-excel', [DeviceUsageReportController::class, 'exportExcel'])
        ->name('reports.device-usage.export-excel');
});

Route::redirect('/login', '/admin/login')->name('login');
