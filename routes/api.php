<?php

use App\Http\Controllers\Api\DashboardApiController;
use App\Http\Controllers\Api\DeviceApiController;
use App\Http\Controllers\Api\DeviceMonitorController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| JSON endpoints for administrative clients and webhook consumers.
*/

Route::prefix('device')->group(function () {
    // Anonymous device registration disabled. Provision pilot devices via authenticated admin.

    Route::post('/ping', [DeviceApiController::class, 'ping']);
    Route::post('/logs', [DeviceApiController::class, 'logs']);
    Route::post('/command', [DeviceApiController::class, 'command']);
});

Route::middleware(['auth:sanctum', 'admin'])->prefix('dashboard')->group(function () {
    Route::get('/summary', [DashboardApiController::class, 'summary']);
    Route::get('/devices', [DashboardApiController::class, 'devices']);
    Route::get('/logs', [DashboardApiController::class, 'logs']);
});

Route::get('/health', [DeviceApiController::class, 'health']);

// n8n offline alert: read only, own key (ZKTECO_MONITOR_KEY).
Route::get('/monitor/devices', DeviceMonitorController::class)->middleware('throttle:30,1');
