<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogDeviceController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogExplorerController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogHealthController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogHookController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogIdentityController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogMcpController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogOverviewController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogSettingsController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogWebhookController;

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

    Route::get('/explorer/export', [GraylogExplorerController::class, 'export'])
        ->name('explorer.export');

    // Graylog Infrastructure Health Dashboard & JSON Metrics (admin / global-read)
    Route::get('/health', [GraylogHealthController::class, 'index'])
        ->name('health');

    Route::get('/health/metrics', [GraylogHealthController::class, 'metrics'])
        ->name('health.metrics');

    // Device Identity Mapping UI (admin only)
    Route::get('/identity', [GraylogIdentityController::class, 'index'])
        ->name('identity');

    Route::post('/identity/save', [GraylogIdentityController::class, 'save'])
        ->name('identity.save');

    Route::post('/identity/test', [GraylogIdentityController::class, 'test'])
        ->name('identity.test');

    Route::get('/identity/export', [GraylogIdentityController::class, 'exportCsv'])
        ->name('identity.export');

    Route::post('/identity/import', [GraylogIdentityController::class, 'importCsv'])
        ->name('identity.import');

    // Device JSON search, unified incident timeline, histogram, export & optional read-write actions
    Route::get('/device/{device}/search', [GraylogDeviceController::class, 'search'])
        ->whereNumber('device')
        ->name('device.search');

    Route::get('/device/{device}/timeline', [GraylogDeviceController::class, 'timeline'])
        ->whereNumber('device')
        ->name('device.timeline');

    Route::get('/device/{device}/overview-card', [GraylogHookController::class, 'overviewCard'])
        ->whereNumber('device')
        ->name('device.overview_card');

    Route::get('/device/{device}/port/{port}/logs', [GraylogHookController::class, 'portLogs'])
        ->whereNumber(['device', 'port'])
        ->name('device.port_logs');

    Route::post('/device/{device}/investigate', [GraylogMcpController::class, 'investigateDevice'])
        ->whereNumber('device')
        ->name('device.investigate');

    // Read-only MCP / Internal Tool API (complements librenms-mcp)
    Route::get('/mcp/tools', [GraylogMcpController::class, 'tools'])
        ->name('mcp.tools');

    Route::match(['get', 'post'], '/mcp/call', [GraylogMcpController::class, 'call'])
        ->name('mcp.call');

    Route::get('/device/{device}/export', [GraylogDeviceController::class, 'export'])
        ->whereNumber('device')
        ->name('device.export');

    Route::post('/device/{device}/stream-rule', [GraylogDeviceController::class, 'addStreamRule'])
        ->whereNumber('device')
        ->name('device.stream_rule');

    // Read-write stream & input management (requires access_mode=read_write + admin)
    Route::post('/streams/rule', [GraylogOverviewController::class, 'addStreamRule'])
        ->name('streams.rule');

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

// Authenticated Graylog HTTP Notification webhook receiver (requires GRAYLOG_PLUGIN_WEBHOOK_SECRET)
Route::post('/plugin/graylog/webhook/events', [GraylogWebhookController::class, 'receive'])
    ->name('graylog_plugin.webhook.events');
