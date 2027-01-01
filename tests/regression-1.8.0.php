<?php

declare(strict_types=1);

/**
 * PR D part 2 (v1.8.0) integration regression tests for the Device Graylog tab layout.
 *
 * Exception-safe: DB changes rolled back; temp storage paths used; FakeGraylogServer only.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.8.0 device tab tests.\n";
    exit(0);
}

require_once $lnmsAutoload;

foreach ([
    'src/GraylogServiceProvider.php',
    'src/Services/SettingsStore.php',
    'src/Services/CacheManager.php',
    'src/Services/PluginAuthorizer.php',
    'src/Services/EventNormalizer.php',
    'src/Services/PatternAnalyzer.php',
    'src/Services/AiEvidenceService.php',
    'src/Services/DeviceMatcher.php',
    'src/Services/GraylogClient.php',
    'src/Services/ServerRegistry.php',
    'src/Services/SourceInventoryStore.php',
    'src/Services/HistogramBuilder.php',
    'src/Services/LogSilenceMonitor.php',
    'src/Services/EventIngestionService.php',
    'src/Services/DeviceLogService.php',
    'src/Services/TimelineService.php',
    'src/Services/FleetAuditService.php',
    'src/Services/FleetExplorerService.php',
    'src/Services/GraylogDataService.php',
    'tests/support/FakeGraylogServer.php',
] as $relFile) {
    require_once __DIR__.'/../'.$relFile;
}

$app = require $lnmsBootstrap;
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$pluginConfig = require __DIR__.'/../config/graylog_plugin.php';
$app['config']->set('graylog_plugin', $pluginConfig);

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceLogService;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Tests\FakeGraylogServer;

$passed = 0;
$failed = 0;
function check180(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if (! $cond) {
        $failed++;
        echo "FAIL: {$label}".($detail !== '' ? " — {$detail}" : '')."\n";

        return;
    }
    $passed++;
    echo "PASS: {$label}\n";
}

$tmpDir = sys_get_temp_dir().'/librenms-graylog-180-'.bin2hex(random_bytes(4));
$tmpStorage = $tmpDir.'/storage';
@mkdir($tmpStorage.'/app/graylog-plugin', 0775, true);
@mkdir($tmpStorage.'/framework/views', 0775, true);
@mkdir($tmpStorage.'/framework/cache', 0775, true);
$origStoragePath = $app->storagePath();
$app->useStoragePath($tmpStorage);
$origConfig = $app['config']->get('graylog_plugin');

$viewFactory = $app->make('view');
$viewFactory->prependNamespace('graylog_plugin', __DIR__.'/../resources/views');

DB::beginTransaction();
try {
    foreach ([
        'graylog_plugin.device.search' => '/_t/dev/{device}/search',
        'graylog_plugin.device.timeline' => '/_t/dev/{device}/timeline',
        'graylog_plugin.device.investigate' => '/_t/dev/{device}/investigate',
        'graylog_plugin.device.export' => '/_t/dev/{device}/export',
        'graylog_plugin.identity' => '/_t/identity',
        'graylog_plugin.health' => '/_t/health',
        'graylog_plugin.settings' => '/_t/settings',
        'device.graylog7' => '/_t/device/{device}/graylog7',
    ] as $name => $path) {
        $app['router']->get($path, static fn () => '')->name($name);
    }
    $app['router']->getRoutes()->refreshNameLookups();

    $app['config']->set('graylog_plugin.url', 'https://graylog-180.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-180');
    $app['config']->set('graylog_plugin.servers', '');
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-180.example.test:9000',
        'token' => 'test-token-180',
        'source_field' => 'source',
        'default_streams' => '',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'cache_ttl' => 0,
    ]);
    CacheManager::invalidateAll();

    $admin = new User();
    $admin->username = 'gl180_admin_'.bin2hex(random_bytes(3));
    $admin->auth_type = 'mysql';
    $admin->auth_id = (string) random_int(100000, 999999);
    $admin->email = $admin->username.'@example.test';
    $admin->password = bcrypt('not-used');
    $admin->save();
    if (method_exists($admin, 'assignRole')) {
        $admin->assignRole('admin');
    }
    $admin = $admin->fresh();
    Auth::setUser($admin);

    $dev = new Device();
    $dev->hostname = 'core-sw-01.example.test';
    $dev->sysName = 'core-sw-01';
    $dev->ip = '192.0.2.10';
    $dev->status = 1;
    $dev->status_reason = '';
    $dev->ignore = 0;
    $dev->disabled = 0;
    $dev->save();
    $dev = $dev->fresh();

    DB::table('ports')->insert([
        'device_id' => $dev->device_id,
        'ifIndex' => 1,
        'ifName' => '1/1/48',
        'ifDescr' => '1/1/48',
        'ifAlias' => 'Uplink',
        'ifOperStatus' => 'up',
        'deleted' => 0,
    ]);

    $server = new FakeGraylogServer();
    $server->messages = [
        [
            'timestamp' => '2027-01-01T12:00:00.000Z',
            'source' => 'core-sw-01.example.test',
            'level' => 3,
            'facility' => 'local0',
            'message' => 'Port 1/1/48 link down',
        ],
    ];
    $server->install();

    $svc = new DeviceLogService();

    // 1. defer_facets=1 skips /api/search/aggregate so messages return first
    $reqMsg = Request::create('/search', 'GET', ['range' => 3600, 'defer_facets' => '1']);
    $reqMsg->setUserResolver(static fn () => $admin);
    $resMsg = $svc->searchForDevice($dev, $reqMsg);
    $aggCalls = array_filter($server->requests, static fn (array $r): bool => str_contains((string) ($r['path'] ?? ''), '/api/search/aggregate'));
    check180(
        ! empty($resMsg['ok']) && ! empty($resMsg['facets_deferred']) && $resMsg['severity_totals'] === null && count($aggCalls) === 0,
        'v1.8.0: defer_facets=1 returns messages without calling /api/search/aggregate'
    );

    // 2. facets_only=1 skips /api/search/messages and returns full-window aggregation
    $server->requests = [];
    $reqFac = Request::create('/search', 'GET', ['range' => 3600, 'facets_only' => '1']);
    $reqFac->setUserResolver(static fn () => $admin);
    $resFac = $svc->searchForDevice($dev, $reqFac);
    $msgCalls = array_filter($server->requests, static fn (array $r): bool => str_contains((string) ($r['path'] ?? ''), '/api/search/messages'));
    check180(
        ! empty($resFac['ok']) && ! empty($resFac['facets_only']) && is_array($resFac['severity_totals']) && count($msgCalls) === 0,
        'v1.8.0: facets_only=1 runs server aggregation without calling /api/search/messages'
    );

    // 3. facets_only=1 when Graylog aggregation fails -> ok=false and severity_totals=null (never 0)
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(static fn () => Http::response(['message' => 'agg error'], 500));
    $resFail = $svc->searchForDevice($dev, $reqFac);
    check180(
        empty($resFail['ok']) && $resFail['severity_totals'] === null,
        'v1.8.0: failed facets_only returns null severity_totals (never 0)'
    );

    // 4. deviceTabPayload honors ?limit=100, ?q=, ?view=grouped, and provides eventCatalog
    $server->install();
    $reqTab = Request::create('/device/graylog7', 'GET', [
        'q' => 'bgp',
        'limit' => '100',
        'level' => '4',
        'view' => 'grouped',
    ]);
    $reqTab->setUserResolver(static fn () => $admin);
    $payload = $svc->deviceTabPayload($dev, $reqTab);
    check180(
        ($payload['defaultLimit'] ?? 0) === 100
            && ($payload['initialQuery'] ?? '') === 'bgp'
            && ($payload['initialLevel'] ?? '') === '4'
            && ($payload['initialView'] ?? '') === 'grouped'
            && isset($payload['eventCatalog']['routing.ospf.down']['label']),
        'v1.8.0: deviceTabPayload preserves old URL params and supplies eventCatalog'
    );

    // 5. Render toolbar + panels partials and verify clean layout contract
    $toolbarHtml = $viewFactory->make('graylog_plugin::device.tabs.partials.toolbar', $payload)->render();
    $panelsHtml = $viewFactory->make('graylog_plugin::device.tabs.partials.panels', $payload)->render();
    check180(
        ! str_contains($toolbarHtml, 'gl-more-menu')
            && str_contains($toolbarHtml, 'Saved searches')
            && str_contains($toolbarHtml, 'Export CSV')
            && str_contains($toolbarHtml, 'Export JSON')
            && str_contains($toolbarHtml, 'Share link')
            && str_contains($toolbarHtml, 'Live: off')
            && str_contains($panelsHtml, 'aria-label="Narrow down"')
            && str_contains($panelsHtml, 'on this page')
            && str_contains($panelsHtml, 'Group repeats')
            && str_contains($panelsHtml, 'With alerts and changes')
            && str_contains($panelsHtml, 'Device info &amp; related tools'),
        'v1.8.0: rendered toolbar and panels match PR D part 2 layout with no More menu'
    );

    // 6. PR #11 Fix 6: PHP clamps limit to 10-250 and renders non-preset range/limit options
    $reqLow = Request::create('/device/graylog7', 'GET', ['limit' => '5', 'range' => '1800']);
    $reqLow->setUserResolver(static fn () => $admin);
    $payLow = $svc->deviceTabPayload($dev, $reqLow);
    $reqHigh = Request::create('/device/graylog7', 'GET', ['limit' => '999', 'range' => '2592000']);
    $reqHigh->setUserResolver(static fn () => $admin);
    $payHigh = $svc->deviceTabPayload($dev, $reqHigh);
    $reqCustLim = Request::create('/device/graylog7', 'GET', ['limit' => '30', 'range' => '1800']);
    $reqCustLim->setUserResolver(static fn () => $admin);
    $payCust = $svc->deviceTabPayload($dev, $reqCustLim);
    $tbCust = $viewFactory->make('graylog_plugin::device.tabs.partials.toolbar', $payCust)->render();
    $pnCust = $viewFactory->make('graylog_plugin::device.tabs.partials.panels', $payCust)->render();
    check180(
        ($payLow['defaultLimit'] ?? 0) === 10
            && ($payHigh['defaultLimit'] ?? 0) === 250
            && array_key_exists('settingsDefaultLimit', $payCust)
            && str_contains($tbCust, 'Last 30 minutes')
            && str_contains($pnCust, '30 rows'),
        'PR #11 Fix 6: PHP clamps limit to 10-250, exposes settingsDefaultLimit, renders custom range and limit options',
        sprintf('low=%s high=%s hasSettingsLim=%s has30m=%s has30r=%s', var_export($payLow['defaultLimit'] ?? null, true), var_export($payHigh['defaultLimit'] ?? null, true), array_key_exists('settingsDefaultLimit', $payCust) ? 'y' : 'n', str_contains($tbCust, 'Last 30 minutes') ? 'y' : 'n', str_contains($pnCust, '30 rows') ? 'y' : 'n')
    );

    echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n".$e->getTraceAsString()."\n");
    $failed++;
} finally {
    DB::rollBack();
    $app['config']->set('graylog_plugin', $origConfig);
    $app->useStoragePath($origStoragePath);
    if (is_dir($tmpDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($tmpDir);
    }
}

exit($failed > 0 ? 1 : 0);
