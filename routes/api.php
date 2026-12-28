<?php

use App\Http\Controllers\Api\DeviceAgentController;
use App\Http\Middleware\AuthenticateDeviceClient;
use Illuminate\Support\Facades\Route;

Route::prefix('device')
    ->middleware([AuthenticateDeviceClient::class])
    ->group(function (): void {
        Route::middleware(['throttle:device-api'])->group(function (): void {
            Route::get('/bootstrap', [DeviceAgentController::class, 'bootstrap'])->name('api.device.bootstrap');
            Route::get('/poll', [DeviceAgentController::class, 'poll'])->name('api.device.poll');
            Route::get('/directory', [DeviceAgentController::class, 'directory'])->name('api.device.directory');
            Route::get('/release/download', [DeviceAgentController::class, 'downloadRelease'])->name('api.device.release.download');
            Route::post('/sessions/sync', [DeviceAgentController::class, 'syncSessions'])->name('api.device.sessions.sync');
            Route::post('/damage-report', [DeviceAgentController::class, 'damageReport'])->name('api.device.damage-report');
        });

        Route::post('/verify-login', [DeviceAgentController::class, 'verifyLogin'])
            ->middleware(['throttle:device-login'])
            ->name('api.device.verify-login');
    });
