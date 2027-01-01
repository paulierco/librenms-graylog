<?php

declare(strict_types=1);

/**
 * PR D part 3 (v1.9.0) integration regression tests for Log Explorer & Settings.
 *
 * Exception-safe: all DB changes rolled back; temp storage paths used; FakeGraylogServer only.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.9.0 tests.\n";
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
    'src/Http/Controllers/GraylogExplorerController.php',
    'src/Http/Controllers/GraylogSettingsController.php',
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
use App\Models\DeviceGroup;
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogExplorerController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogSettingsController;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Tests\FakeGraylogServer;

$passed = 0;
$failed = 0;
function check190(bool $cond, string $label, string $detail = ''): void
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

function make190User(string $role): User
{
    $u = new User();
    $u->username = 'gl190_'.$role.'_'.bin2hex(random_bytes(3));
    $u->auth_type = 'mysql';
    $u->auth_id = (string) random_int(100000, 999999);
    $u->email = $u->username.'@example.test';
    $u->password = bcrypt('not-used');
    $u->save();
    if (method_exists($u, 'assignRole')) {
        $u->assignRole($role);
    }

    return $u->fresh();
}

$tmpDir = sys_get_temp_dir().'/librenms-graylog-190-'.bin2hex(random_bytes(4));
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
    $plugin = Plugin::query()->where('plugin_name', GraylogServiceProvider::NAME)->first();
    if ($plugin === null) {
        $plugin = new Plugin();
        $plugin->plugin_name = GraylogServiceProvider::NAME;
        $plugin->version = 2;
        $plugin->plugin_active = 1;
        $plugin->settings = [];
        $plugin->save();
    } else {
        $plugin->plugin_active = 1;
        $plugin->save();
    }

    foreach ([
        'graylog_plugin.overview' => '/_t/overview',
        'graylog_plugin.explorer' => '/_t/explorer',
        'graylog_plugin.explorer.search' => '/_t/explorer/search',
        'graylog_plugin.explorer.export' => '/_t/explorer/export',
        'graylog_plugin.identity' => '/_t/identity',
        'graylog_plugin.health' => '/_t/health',
        'graylog_plugin.settings' => '/_t/settings',
        'graylog_plugin.settings.save' => '/_t/settings/save',
        'graylog_plugin.settings.test' => '/_t/settings/test',
        'device.graylog7' => '/_t/device/{device}/graylog7',
    ] as $name => $path) {
        $app['router']->get($path, static fn () => '')->name($name);
    }
    $app['router']->getRoutes()->refreshNameLookups();

    $app['config']->set('graylog_plugin.url', 'https://graylog-190.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-190');
    $app['config']->set('graylog_plugin.servers', '');
    $app['config']->set('graylog_plugin.allow_noc_export', true);
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-190.example.test:9000',
        'token' => 'test-token-190',
        'source_field' => 'source',
        'default_streams' => '',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'cache_ttl' => 0,
        'timeout' => 12,
        'default_range' => 3600,
        'default_limit' => 50,
        'show_builtin_filters' => true,
        'custom_filters' => [['label' => 'Link', 'query' => 'link', 'level' => 4, 'os' => 'aos']],
    ]);
    CacheManager::invalidateAll();

    DB::table('devices')->update(['disabled' => 1]);
    $locA = DB::table('locations')->insertGetId(['location' => 'SiteA', 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $locB = DB::table('locations')->insertGetId(['location' => 'SiteB', 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $locReg = DB::table('locations')->insertGetId(['location' => 'RegionalSite', 'timestamp' => gmdate('Y-m-d H:i:s')]);

    $makeDev = static function (string $host, string $sys, string $ip, int $locId, string $os = 'iosxe'): Device {
        $d = new Device();
        $d->hostname = $host;
        $d->sysName = $sys;
        $d->ip = $ip;
        $d->os = $os;
        $d->status = 1;
        $d->status_reason = '';
        $d->ignore = 0;
        $d->disabled = 0;
        $d->location_id = $locId;
        $d->save();

        return $d->fresh();
    };

    $dev1 = $makeDev('sw-a.example.test', 'sw-a', '192.0.2.10', $locA, 'aos');
    $dev2 = $makeDev('sw-b.example.test', 'sw-b', '192.0.2.11', $locB, 'iosxe');
    $devReg = $makeDev('sw-reg.example.test', 'sw-reg', '192.0.2.12', $locReg, 'fortios');
    DB::table('ports')->insert([
        ['device_id' => $dev1->device_id, 'ifIndex' => 1, 'ifName' => '1/1/48', 'ifDescr' => '1/1/48', 'ifAlias' => 'Uplink', 'ifOperStatus' => 'up', 'deleted' => 0],
        ['device_id' => $dev2->device_id, 'ifIndex' => 1, 'ifName' => 'Gi1/0/1', 'ifDescr' => 'Gi1/0/1', 'ifAlias' => 'Peer', 'ifOperStatus' => 'up', 'deleted' => 0],
    ]);

    $dg = new DeviceGroup();
    $dg->name = 'gl190_grp';
    $dg->type = 'static';
    $dg->save();
    DB::table('device_group_device')->insert(['device_group_id' => $dg->id, 'device_id' => $dev1->device_id]);

    $admin = make190User('admin');
    $globalRead = make190User('global-read');
    $restricted = make190User('user');
    $noDevUser = make190User('user');
    DB::table('devices_perms')->insert(['user_id' => $restricted->user_id, 'device_id' => $dev1->device_id]);
    $restricted = $restricted->fresh();

    // Regional server for $locReg
    $app['config']->set('graylog_plugin.servers', json_encode([[
        'id' => 'reg1',
        'name' => 'Regional',
        'url' => 'https://graylog-reg.example.test:9000',
        'token' => 'reg-tok',
        'location_ids' => [$locReg],
    ]]));

    $server = new FakeGraylogServer();
    $server->streams = [
        ['id' => '66b1b2c3d4e5f60718293a01', 'title' => 'Core Network'],
        ['id' => '66b1b2c3d4e5f60718293a02', 'title' => 'Security'],
    ];
    $server->messages = [
        ['timestamp' => '2027-01-01T12:10:00.000Z', 'source' => 'sw-b.example.test', 'level' => 3, 'message' => 'Port Gi1/0/1 link down'],
        ['timestamp' => '2027-01-01T12:05:00.000Z', 'source' => 'sw-a.example.test', 'level' => 3, 'message' => '=CMD|calc <script>alert(1)</script>'],
        ['timestamp' => '2027-01-01T12:02:00.000Z', 'source' => 'sw-a.example.test', 'level' => 4, 'message' => 'Port 1/1/48 link down'],
    ];
    $server->install();

    $dataSvc = new GraylogDataService();

    // 1. Admin Explorer search: sorts Which devices by first reporter (sw-a reported at 12:02 before sw-b at 12:10), reports regional exclusion, includes per-device ports
    $reqAdmin = Request::create('/explorer/search', 'GET', ['range' => 3600]);
    $reqAdmin->setUserResolver(static fn () => $admin);
    $resAdmin = $dataSvc->searchFleet($admin, $reqAdmin);
    check190(
        ! empty($resAdmin['ok'])
            && count($resAdmin['rows']) === 3
            && ($resAdmin['other_server_count'] ?? 0) === 1
            && ($resAdmin['which_devices'][0]['device_id'] ?? 0) === (int) $dev1->device_id
            && ($resAdmin['which_devices'][1]['device_id'] ?? 0) === (int) $dev2->device_id
            && isset($resAdmin['ports_by_device'][(string) $dev1->device_id])
            && isset($resAdmin['ports_by_device'][(string) $dev2->device_id]),
        'Explorer admin: returns rows, excludes regional device with count, sorts Which devices by first reporter, supplies per-device ports'
    );

    // 2. Global read Explorer facets & search
    $facetsGlobal = $dataSvc->explorerFacets($globalRead);
    $resGlobal = $dataSvc->searchFleet($globalRead, $reqAdmin);
    check190(
        count($facetsGlobal['locations']) === 3 && count($resGlobal['rows']) === 3,
        'Explorer global-read: sees all locations and matching rows'
    );

    // 3. Restricted user with 1 device: sees ONLY sw-a in facets, results, Which devices, and spoofed device_id=sw-b returns 0
    $facetsRest = $dataSvc->explorerFacets($restricted);
    $resRest = $dataSvc->searchFleet($restricted, $reqAdmin);
    $reqSpoof = Request::create('/explorer/search', 'GET', ['range' => 3600, 'device_id' => $dev2->device_id]);
    $reqSpoof->setUserResolver(static fn () => $restricted);
    $resSpoof = $dataSvc->searchFleet($restricted, $reqSpoof);
    check190(
        count($facetsRest['locations']) === 1
            && count($facetsRest['oses']) === 1
            && count($resRest['rows']) === 2
            && count($resRest['which_devices']) === 1
            && ($resRest['which_devices'][0]['device_id'] ?? 0) === (int) $dev1->device_id
            && count($resSpoof['rows']) === 0,
        'Explorer restricted user: sees ONLY authorized device in facets, rows, Which devices, and spoofed device_id returns 0'
    );

    // 4. Restricted user CSV export: ONLY authorized device rows + formula neutralization + XSS text intact as safe cell
    $expCtrl = new GraylogExplorerController();
    Auth::setUser($restricted);
    $reqExp = Request::create('/explorer/export', 'GET', ['range' => 3600, 'format' => 'csv']);
    $reqExp->setUserResolver(static fn () => $restricted);
    $csvResp = $expCtrl->export($reqExp, $dataSvc);
    ob_start();
    $csvResp->sendContent();
    $csvText = (string) ob_get_clean();
    check190(
        str_contains($csvText, 'sw-a.example.test')
            && ! str_contains($csvText, 'sw-b.example.test')
            && str_contains($csvText, "'=CMD|calc"),
        'Explorer export (restricted user): contains only authorized device rows and neutralizes CSV formulas'
    );

    // 5. User without devices -> 0 rows and empty facets
    $facetsNone = $dataSvc->explorerFacets($noDevUser);
    $resNone = $dataSvc->searchFleet($noDevUser, $reqAdmin);
    check190(
        count($facetsNone['locations']) === 0 && ! empty($resNone['ok']) && count($resNone['rows']) === 0,
        'Explorer user without devices: empty facets and 0 rows'
    );

    // 6. No results
    $serverEmpty = new FakeGraylogServer();
    $serverEmpty->messages = [];
    $serverEmpty->install();
    $resEmpty = $dataSvc->searchFleet($admin, $reqAdmin);
    check190(
        ! empty($resEmpty['ok']) && count($resEmpty['rows']) === 0 && ($resEmpty['total'] ?? -1) === 0,
        'Explorer no results: returns ok=true, 0 rows, total=0'
    );

    // 7. Graylog down
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(static fn () => Http::response(['message' => 'down'], 503));
    $resDown = $dataSvc->searchFleet($admin, $reqAdmin);
    check190(
        empty($resDown['ok']) && ! empty($resDown['error']),
        'Explorer Graylog down: returns ok=false with error'
    );

    // 8. 3,000 devices: chunked facets + accurate truncated_scope when OS filter applied
    $server3k = new FakeGraylogServer();
    $server3k->messages = [];
    $server3k->install();
    $bulk = [];
    for ($i = 1; $i <= 2997; $i++) {
        $bulk[] = [
            'hostname' => sprintf('scale-sw-%04d.example.test', $i),
            'sysName' => sprintf('scale-sw-%04d', $i),
            'ip' => sprintf('10.210.%d.%d', intdiv($i, 250), ($i % 250) + 1),
            'os' => 'iosxe',
            'status' => 1,
            'status_reason' => '',
            'ignore' => 0,
            'disabled' => 0,
            'location_id' => $locB,
        ];
    }
    DB::table('devices')->insert($bulk);
    $req3k = Request::create('/explorer/search', 'GET', ['range' => 3600, 'os' => 'iosxe']);
    $req3k->setUserResolver(static fn () => $admin);
    $res3k = $dataSvc->searchFleet($admin, $req3k);
    $facets3k = $dataSvc->explorerFacets($admin);
    check190(
        ! empty($res3k['ok'])
            && ! empty($res3k['truncated_scope'])
            && ($res3k['searched_devices_count'] ?? 0) > 0
            && ($res3k['searched_devices_count'] ?? 0) < ($res3k['matched_devices_count'] ?? 0)
            && ($facets3k['authorizedCount'] ?? 0) === 3000,
        'Explorer 3,000 devices: facets work cleanly and truncated_scope reports exact searched count'
    );

    // 9. Settings: stream checklist preserves missing saved streams as "Not found in Graylog", fallback text field on outage, token never rendered, Advanced opens on error
    $serverSet = new FakeGraylogServer();
    $serverSet->streams = [['id' => '66b1b2c3d4e5f60718293a01', 'title' => 'Core Network']];
    $serverSet->install();
    SettingsStore::save([
        'default_streams' => '66b1b2c3d4e5f60718293a01,66b1b2c3d4e5f6071829dead',
        'url' => 'https://graylog-190.example.test:9000',
        'token' => 'super-secret-tok-190',
    ]);
    Auth::setUser($admin);
    $setCtrl = new GraylogSettingsController();
    $reqSet = Request::create('/settings', 'GET');
    $reqSet->setUserResolver(static fn () => $admin);
    $renderSettings = static function (array $viewData, ViewErrorBag $errors) use ($viewFactory): string {
        $raw = (string) file_get_contents(__DIR__.'/../resources/views/settings/index.blade.php');
        $raw = str_replace(["@extends('layouts.librenmsv1')", "@section('content')", '@endsection'], ['', '', ''], $raw);
        $raw = preg_replace('/@section\(\'title\'.*?\)/', '', $raw) ?? $raw;
        $tmpBlade = sys_get_temp_dir().'/gl-set-render-'.bin2hex(random_bytes(3)).'.blade.php';
        file_put_contents($tmpBlade, $raw);
        try {
            return $viewFactory->file($tmpBlade, array_merge($viewData, ['errors' => $errors]))->render();
        } finally {
            @unlink($tmpBlade);
        }
    };
    $setView = $setCtrl->show($reqSet);
    $emptyBag = new ViewErrorBag();
    $setHtml = $renderSettings($setView->getData(), $emptyBag);
    check190(
        str_contains($setHtml, 'Core Network')
            && str_contains($setHtml, 'Not found in Graylog')
            && ! str_contains($setHtml, 'super-secret-tok-190')
            && str_contains($setHtml, 'The token is never shown')
            && ! str_contains($setHtml, 'id="gl-settings-advanced" class="gl-dt-details" style="margin-top:8px;" open'),
        'Settings stream checklist: shows names, keeps missing saved stream as "Not found in Graylog", hides token, Advanced closed by default'
    );

    // Advanced opens automatically on timeout error
    $errBag = new ViewErrorBag();
    $errBag->put('default', new MessageBag(['timeout' => ['The timeout must be at least 2.']]));
    $setErrHtml = $renderSettings($setView->getData(), $errBag);
    check190(
        preg_match('/id="gl-settings-advanced"[^>]*\bopen\b/', $setErrHtml) === 1,
        'Settings Advanced: opens automatically when an Advanced field has a validation error'
    );

    // Fallback text field when Graylog streams call fails
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(static fn () => Http::response(['message' => 'down'], 503));
    $setDownHtml = $renderSettings($setCtrl->show($reqSet)->getData(), $emptyBag);
    check190(
        str_contains($setDownHtml, 'id="gl-default-streams"')
            && str_contains($setDownHtml, '66b1b2c3d4e5f6071829dead')
            && str_contains($setDownHtml, 'Could not load stream names from Graylog'),
        'Settings streams fallback: shows text field preserving saved IDs when Graylog fails'
    );

    // 10. Saving Settings twice without changes produces identical values (including missing stream ID and hidden token)
    $makeSaveReq = static fn (): Request => tap(Request::create('/settings', 'POST', [
        'url' => 'https://graylog-190.example.test:9000',
        'public_url' => '',
        'token' => '',
        'access_mode' => 'read_only',
        'verify_ssl' => '1',
        'timeout' => '12',
        'cache_ttl' => '0',
        'default_range' => '3600',
        'default_limit' => '50',
        'source_field' => 'source',
        'default_streams_mode' => 'list',
        'default_streams_ids' => ['66b1b2c3d4e5f60718293a01', '66b1b2c3d4e5f6071829dead'],
        'show_builtin_filters' => '1',
        'custom_filters' => [['label' => 'Link', 'query' => 'link', 'level' => 4, 'os' => 'aos']],
    ]), static function (Request $r) use ($admin): void {
        $r->setUserResolver(static fn () => $admin);
    });

    $before = SettingsStore::all(true);
    $setCtrl->save($makeSaveReq());
    $after1 = SettingsStore::all(true);
    $setCtrl->save($makeSaveReq());
    $after2 = SettingsStore::all(true);
    check190(
        $after1 === $after2
            && $after2['default_streams'] === $before['default_streams']
            && $after2['token'] === 'super-secret-tok-190'
            && $after2['timeout'] === 12
            && $after2['custom_filters'] === $before['custom_filters'],
        'Settings double-save: saving twice without changes keeps identical values including missing stream and token'
    );

    // --- PR #12 review fixes (Fixes 1 & 7 PHP tests) ---
    $app['config']->set('graylog_plugin.servers', '');
    $app['config']->set('graylog_plugin.match_any_address', true);
    SettingsStore::save(['match_any_address' => true]);
    $locScope = DB::table('locations')->insertGetId(['location' => 'ScopeTest', 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $serverScope = new FakeGraylogServer();
    $serverScope->messages = [];
    $serverScope->install();

    // Fix 1a: 100 devices with 3 names each (hostname, sysName, primary IP) -> ALL 100 searched
    DB::table('devices')->update(['disabled' => 1]);
    $rows100 = [];
    for ($i = 1; $i <= 100; $i++) {
        $rows100[] = [
            'hostname' => sprintf('sc100-%03d.example.test', $i),
            'sysName' => sprintf('sys100-%03d', $i),
            'ip' => sprintf('10.220.%d.%d', intdiv($i, 250), ($i % 250) + 1),
            'os' => 'iosxe', 'status' => 1, 'status_reason' => '', 'ignore' => 0, 'disabled' => 0, 'location_id' => $locScope,
        ];
    }
    DB::table('devices')->insert($rows100);
    CacheManager::invalidateAll();
    $reqScope = Request::create('/explorer/search', 'GET', ['range' => 3600, 'location_id' => $locScope]);
    $reqScope->setUserResolver(static fn () => $admin);
    $res100 = $dataSvc->searchFleet($admin, $reqScope);
    check190(
        ($res100['searched_devices_count'] ?? 0) === 100 && empty($res100['truncated_scope']),
        'PR #12 Fix 1a: 100 devices with 3 names each -> all 100 searched',
        sprintf('searched=%s trunc=%s', var_export($res100['searched_devices_count'] ?? null, true), var_export($res100['truncated_scope'] ?? null, true))
    );

    // Fix 1b: 400 devices with 3 names each -> floor(500 / 3) = 166 searched + yellow scope_warning
    DB::table('devices')->update(['disabled' => 1]);
    $rows400 = [];
    for ($i = 1; $i <= 400; $i++) {
        $rows400[] = [
            'hostname' => sprintf('sc400-%03d.example.test', $i),
            'sysName' => sprintf('sys400-%03d', $i),
            'ip' => sprintf('10.221.%d.%d', intdiv($i, 250), ($i % 250) + 1),
            'os' => 'iosxe', 'status' => 1, 'status_reason' => '', 'ignore' => 0, 'disabled' => 0, 'location_id' => $locScope,
        ];
    }
    DB::table('devices')->insert($rows400);
    CacheManager::invalidateAll();
    $res400 = $dataSvc->searchFleet($admin, $reqScope);
    check190(
        ($res400['searched_devices_count'] ?? 0) === 166
            && ! empty($res400['truncated_scope'])
            && str_contains((string) ($res400['scope_warning'] ?? ''), 'Only 166 of 400 devices were searched.'),
        'PR #12 Fix 1b: 400 devices with 3 names each -> 166 searched with scope_warning',
        sprintf('searched=%s warning=%s', var_export($res400['searched_devices_count'] ?? null, true), var_export($res400['scope_warning'] ?? null, true))
    );

    // Fix 1c: 1 device with 300 IPs (capped at 20 names) + 50 normal devices -> all 51 searched
    DB::table('devices')->update(['disabled' => 1]);
    $bigDev = $makeDev('big-rtr.example.test', 'big-rtr', '10.222.0.1', $locScope, 'iosxe');
    $pIdBig = DB::table('ports')->insertGetId(['device_id' => $bigDev->device_id, 'ifIndex' => 1, 'ifName' => 'Lo0', 'ifDescr' => 'Lo0', 'ifAlias' => '', 'ifOperStatus' => 'up', 'deleted' => 0]);
    $ipRows = [];
    for ($i = 1; $i <= 300; $i++) {
        $ipRows[] = ['port_id' => $pIdBig, 'ipv4_address' => sprintf('10.223.%d.%d', intdiv($i, 250), ($i % 250) + 1), 'ipv4_prefixlen' => 32, 'ipv4_network_id' => 1];
    }
    DB::table('ipv4_addresses')->insert($ipRows);
    $rows50 = [];
    for ($i = 1; $i <= 50; $i++) {
        $rows50[] = [
            'hostname' => sprintf('nm50-%02d.example.test', $i),
            'sysName' => sprintf('sys50-%02d', $i),
            'ip' => sprintf('10.224.0.%d', $i),
            'os' => 'iosxe', 'status' => 1, 'status_reason' => '', 'ignore' => 0, 'disabled' => 0, 'location_id' => $locScope,
        ];
    }
    DB::table('devices')->insert($rows50);
    CacheManager::invalidateAll();
    $res51 = $dataSvc->searchFleet($admin, $reqScope);
    check190(
        ($res51['searched_devices_count'] ?? 0) === 51 && empty($res51['truncated_scope']),
        'PR #12 Fix 1c: 1 device with 300 IPs + 50 normal devices -> all 51 searched (20-name cap per device)',
        sprintf('searched=%s matched=%s trunc=%s', var_export($res51['searched_devices_count'] ?? null, true), var_export($res51['matched_devices_count'] ?? null, true), var_export($res51['truncated_scope'] ?? null, true))
    );

    // Fix 7: deviceTabEnabled=false flag, ports_by_device contains only ports referenced in rows, and skip_ports=1 returns empty ports_by_device
    $app['config']->set('graylog_plugin.device_tab', false);
    $facetsNoTab = $dataSvc->explorerFacets($admin);
    $serverPorts = new FakeGraylogServer();
    $serverPorts->messages = [['timestamp' => '2027-01-01T12:00:00.000Z', 'source' => 'big-rtr.example.test', 'level' => 3, 'message' => 'Port 1/1/99 down']];
    $serverPorts->install();
    $pUsed = DB::table('ports')->insertGetId(['device_id' => $bigDev->device_id, 'ifIndex' => 2, 'ifName' => '1/1/99', 'ifDescr' => '1/1/99', 'ifAlias' => '', 'ifOperStatus' => 'up', 'deleted' => 0]);
    DB::table('ports')->insert(['device_id' => $bigDev->device_id, 'ifIndex' => 3, 'ifName' => '1/1/88', 'ifDescr' => '1/1/88', 'ifAlias' => '', 'ifOperStatus' => 'up', 'deleted' => 0]);
    $resPorts = $dataSvc->searchFleet($admin, $reqScope);
    $bigPorts = $resPorts['ports_by_device'][(string) $bigDev->device_id] ?? [];
    $portNames = array_column($bigPorts, 'name');
    $reqSkip = Request::create('/explorer/search', 'GET', ['range' => 3600, 'location_id' => $locScope, 'skip_ports' => '1']);
    $reqSkip->setUserResolver(static fn () => $admin);
    $resSkip = $dataSvc->searchFleet($admin, $reqSkip);
    check190(
        ($facetsNoTab['deviceTabEnabled'] ?? true) === false
            && $portNames === ['1/1/99']
            && ($resSkip['ports_by_device'] ?? ['x']) === [],
        'PR #12 Fix 7: deviceTabEnabled=false, ports_by_device only includes referenced ports, and skip_ports=1 omits ports',
        sprintf('tabEnabled=%s portNames=%s skipPorts=%d', var_export($facetsNoTab['deviceTabEnabled'] ?? null, true), implode(',', $portNames), count($resSkip['ports_by_device'] ?? []))
    );
    $app['config']->set('graylog_plugin.device_tab', true);
    $app['config']->set('graylog_plugin.match_any_address', false);
    SettingsStore::save(['match_any_address' => false]);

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
