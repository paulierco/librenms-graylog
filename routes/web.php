<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogDeviceController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogExplorerController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogOverviewController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogSettingsController;

Route::middleware(['web', 'auth'])->group(function (): void {
    // Native Device Tab route (distinct from LibreNMS built-in device.graylog under Logs)
    Route::get('/device/{device}/graylog7', [GraylogDeviceController::class, 'show'])
        ->whereNumber('device')
        ->name('device.graylog7');
});

Route::middleware(['web', 'auth'])->prefix('plugin/graylog')->name('graylog_plugin.')->group(function (): void {
    // Fleet overview (Top noisy devices, Silent-logger audit, Streams & Events)
    Route::get('/', [GraylogOverviewController::class, 'index'])
        ->name('overview');

    // Global Network Log Explorer (Location / OS / Device Group / Normalized Event search)
    Route::get('/explorer', [GraylogExplorerController::class, 'index'])
        ->name('explorer');

    Route::get('/explorer/search', [GraylogExplorerController::class, 'search'])
        ->name('explorer.search');

    // Device JSON search, unified incident timeline, histogram, export & optional read-write actions
    Route::get('/device/{device}/search', [GraylogDeviceController::class, 'search'])
        ->whereNumber('device')
        ->name('device.search');

    Route::get('/device/{device}/timeline', [GraylogDeviceController::class, 'timeline'])
        ->whereNumber('device')
        ->name('device.timeline');

    Route::get('/device/{device}/export', [GraylogDeviceController::class, 'export'])
        ->whereNumber('device')
        ->name('device.export');

    Route::post('/device/{device}/stream-rule', [GraylogDeviceController::class, 'addStreamRule'])
        ->whereNumber('device')
        ->name('device.stream_rule');

    // Read-write stream & input management (requires access_mode=read_write + admin)
    Route::post('/streams/{streamId}/toggle', [GraylogOverviewController::class, 'toggleStream'])
        ->where('streamId', '[A-Za-z0-9_-]{8,64}')
        ->name('streams.toggle');

    Route::post('/inputs/{inputId}/toggle', [GraylogOverviewController::class, 'toggleInput'])
        ->where('inputId', '[A-Za-z0-9_-]{8,64}')
        ->name('inputs.toggle');

    // Plugin Settings UI (admin only)
    Route::get('/settings', [GraylogSettingsController::class, 'show'])
        ->name('settings');

    Route::post('/settings', [GraylogSettingsController::class, 'save'])
        ->name('settings.save');

    Route::post('/settings/test', [GraylogSettingsController::class, 'testConnection'])
        ->name('settings.test');
});
