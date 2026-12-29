<?php

use App\Http\Controllers\Api\DeviceAgentController;
use App\Http\Controllers\Api\V1\AgentReleaseApiController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\DeviceControlApiController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InventoryApiController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\UserApiController;
use App\Http\Middleware\AuthenticateDeviceClient;
use App\Http\Middleware\EnsureApiUserIsActive;
use App\Http\Middleware\ForceJsonResponse;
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
            Route::post('/tamper-alert', [DeviceAgentController::class, 'tamperAlert'])->name('api.device.tamper-alert');
            Route::post('/broadcasting/auth', [DeviceAgentController::class, 'broadcastingAuth'])->name('api.device.broadcasting.auth');
        });

        Route::post('/verify-login', [DeviceAgentController::class, 'verifyLogin'])
            ->middleware(['throttle:device-login'])
            ->name('api.device.verify-login');
    });

Route::prefix('v1')
    ->middleware([ForceJsonResponse::class, 'throttle:api-v1'])
    ->group(function (): void {
        Route::get('/health', HealthController::class)->name('api.v1.health');

        Route::middleware(['auth:sanctum', EnsureApiUserIsActive::class])->group(function (): void {
            Route::get('/me', MeController::class)->name('api.v1.me');

            Route::prefix('analytics')->group(function (): void {
                Route::get('/overview', [AnalyticsController::class, 'overview'])->name('api.v1.analytics.overview');
                Route::get('/loans', [AnalyticsController::class, 'loans'])->name('api.v1.analytics.loans');
                Route::get('/device-sessions', [AnalyticsController::class, 'deviceSessions'])->name('api.v1.analytics.device-sessions');
                Route::get('/stock-opnames', [AnalyticsController::class, 'stockOpnames'])->name('api.v1.analytics.stock-opnames');
            });

            Route::prefix('users')->group(function (): void {
                Route::get('/', [UserApiController::class, 'index'])->name('api.v1.users.index');
                Route::post('/', [UserApiController::class, 'store'])->name('api.v1.users.store');
                Route::get('/{identifier}', [UserApiController::class, 'show'])->name('api.v1.users.show');
                Route::patch('/{identifier}', [UserApiController::class, 'update'])->name('api.v1.users.update');
            });

            Route::prefix('inventory')->group(function (): void {
                Route::get('/items', [InventoryApiController::class, 'items'])->name('api.v1.inventory.items');
                Route::get('/items/{code}', [InventoryApiController::class, 'showItem'])->name('api.v1.inventory.items.show');
                Route::get('/bulk-stocks', [InventoryApiController::class, 'bulkStocks'])->name('api.v1.inventory.bulk-stocks');
                Route::get('/consumables', [InventoryApiController::class, 'consumables'])->name('api.v1.inventory.consumables');
                Route::get('/locations', [InventoryApiController::class, 'locations'])->name('api.v1.inventory.locations');
            });

            Route::prefix('devices')->group(function (): void {
                Route::get('/', [DeviceControlApiController::class, 'index'])->name('api.v1.devices.index');
                Route::post('/room-unlock', [DeviceControlApiController::class, 'roomUnlock'])->name('api.v1.devices.room-unlock');
                Route::delete('/room-unlock', [DeviceControlApiController::class, 'clearRoomUnlock'])->name('api.v1.devices.room-unlock.clear');
                Route::post('/room-screen-lock', [DeviceControlApiController::class, 'roomScreenLock'])->name('api.v1.devices.room-screen-lock');
                Route::delete('/room-screen-lock', [DeviceControlApiController::class, 'clearRoomScreenLock'])->name('api.v1.devices.room-screen-lock.clear');
                Route::post('/room-force-logout', [DeviceControlApiController::class, 'roomForceLogout'])->name('api.v1.devices.room-force-logout');
                Route::patch('/global-policy', [DeviceControlApiController::class, 'updateGlobalPolicy'])->name('api.v1.devices.global-policy');
                Route::post('/{deviceClient}/unlock', [DeviceControlApiController::class, 'unlock'])->name('api.v1.devices.unlock');
                Route::delete('/{deviceClient}/unlock', [DeviceControlApiController::class, 'clearUnlock'])->name('api.v1.devices.unlock.clear');
                Route::post('/{deviceClient}/screen-lock', [DeviceControlApiController::class, 'screenLock'])->name('api.v1.devices.screen-lock');
                Route::delete('/{deviceClient}/screen-lock', [DeviceControlApiController::class, 'clearScreenLock'])->name('api.v1.devices.screen-lock.clear');
                Route::post('/{deviceClient}/force-logout', [DeviceControlApiController::class, 'forceLogout'])->name('api.v1.devices.force-logout');
                Route::patch('/{deviceClient}/policy', [DeviceControlApiController::class, 'updatePolicy'])->name('api.v1.devices.policy');
            });

            Route::prefix('agent/releases')->group(function (): void {
                Route::get('/current', [AgentReleaseApiController::class, 'current'])->name('api.v1.agent.releases.current');
                Route::post('/', [AgentReleaseApiController::class, 'store'])->name('api.v1.agent.releases.store');
                Route::delete('/current', [AgentReleaseApiController::class, 'destroy'])->name('api.v1.agent.releases.destroy');
            });
        });
    });
