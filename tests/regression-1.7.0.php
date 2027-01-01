<?php

declare(strict_types=1);

/**
 * PR D part 1 (v1.7.0) integration regression tests for shared navigation (D1)
 * and Fleet Overview problems-first layout (D2).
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
    echo "SKIP: {$lnmsPath} not present; skipping v1.7.0 layout tests.\n";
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
use App\Models\DeviceGroup;
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Services\SourceInventoryStore;
use LibreNMS\Plugins\Graylog\Tests\FakeGraylogServer;

$passed = 0;
$failed = 0;
function check170(bool $cond, string $label, string $detail = ''): void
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

function make170User(string $role): User
{
    $u = new User();
    $u->username = 'gl170_'.$role.'_'.bin2hex(random_bytes(3));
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

$tmpDir = sys_get_temp_dir().'/librenms-graylog-170-'.bin2hex(random_bytes(4));
$tmpStorage = $tmpDir.'/storage';
@mkdir($tmpStorage.'/app/graylog-plugin', 0775, true);
@mkdir($tmpStorage.'/framework/views', 0775, true);
@mkdir($tmpStorage.'/framework/cache', 0775, true);
@mkdir($tmpStorage.'/logs', 0775, true);
$origStoragePath = $app->storagePath();
$app->useStoragePath($tmpStorage);
$origConfig = $app['config']->get('graylog_plugin');

// Point Blade view finder at repo resources/views under graylog_plugin namespace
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
        'graylog_plugin.identity' => '/_t/identity',
        'graylog_plugin.health' => '/_t/health',
        'graylog_plugin.health.metrics' => '/_t/health/metrics',
        'graylog_plugin.settings' => '/_t/settings',
        'graylog_plugin.streams.rule' => '/_t/streams/rule',
        'device.graylog7' => '/_t/device/{device}/graylog7',
    ] as $name => $path) {
        $app['router']->get($path, static fn () => '')->name($name);
    }
    $app['router']->getRoutes()->refreshNameLookups();

    $app['config']->set('graylog_plugin.url', 'https://graylog-170.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-170');
    $app['config']->set('graylog_plugin.servers', '');
    $app['config']->set('graylog_plugin.device_tab', true);
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-170.example.test:9000',
        'token' => 'test-token-170',
        'source_field' => 'source',
        'default_streams' => '',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'cache_ttl' => 0,
    ]);
    CacheManager::invalidateAll();

    DB::table('devices')->update(['disabled' => 1]);
    $locPrimary = DB::table('locations')->insertGetId(['location' => 'SiteA', 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $locOther = DB::table('locations')->insertGetId(['location' => 'SiteB', 'timestamp' => gmdate('Y-m-d H:i:s')]);

    $makeDev = static function (string $host, string $sys, string $ip, int $locId, int $status = 1): Device {
        $d = new Device();
        $d->hostname = $host;
        $d->sysName = $sys;
        $d->ip = $ip;
        $d->status = $status;
        $d->status_reason = '';
        $d->ignore = 0;
        $d->disabled = 0;
        $d->location_id = $locId;
        $d->save();

        return $d->fresh();
    };

    $admin = make170User('admin');
    $globalRead = make170User('global-read');
    $restricted = make170User('user');
    $noDevUser = make170User('user');

    // Helper: render nav partial for a given user
    $renderNav = static function (User $u) use ($viewFactory): string {
        Auth::setUser($u);

        return $viewFactory->make('graylog_plugin::partials.nav', ['active' => 'overview'])->render();
    };

    // 1. Shared nav menu RBAC (D1)
    $navAdmin = $renderNav($admin);
    $navGlobal = $renderNav($globalRead);
    $navRest = $renderNav($restricted);
    check170(
        str_contains($navAdmin, 'Overview')
            && str_contains($navAdmin, 'Log Explorer')
            && str_contains($navAdmin, 'Identity')
            && str_contains($navAdmin, 'Graylog server')
            && str_contains($navAdmin, 'Settings'),
        'D1: admin sees all 5 nav links'
    );
    check170(
        str_contains($navGlobal, 'Overview')
            && str_contains($navGlobal, 'Log Explorer')
            && str_contains($navGlobal, 'Graylog server')
            && ! str_contains($navGlobal, 'Identity')
            && ! str_contains($navGlobal, 'Settings'),
        'D1: global-read sees Overview, Log Explorer, and Graylog server (no Identity/Settings)'
    );
    check170(
        str_contains($navRest, 'Overview')
            && str_contains($navRest, 'Log Explorer')
            && ! str_contains($navRest, 'Identity')
            && ! str_contains($navRest, 'Graylog server')
            && ! str_contains($navRest, 'Settings'),
        'D1: restricted user sees Overview and Log Explorer only'
    );

    // 2. Render overview with plain-language check
    $ovSrc = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
    foreach (['Shadow Sources', 'Top Noisy Devices', 'Detected Log Anomalies', 'Mapping unresolved'] as $oldTerm) {
        check170(! str_contains($ovSrc, $oldTerm), "D2: overview replaces \"{$oldTerm}\" with plain wording");
    }

    // Check D1 nav included across all 5 plugin pages
    foreach (['overview/index', 'explorer/index', 'identity/index', 'health/index', 'settings/index'] as $pg) {
        $pgSrc = (string) file_get_contents(__DIR__."/../resources/views/{$pg}.blade.php");
        check170(str_contains($pgSrc, "graylog_plugin::partials.nav"), "D1: {$pg} uses shared nav partial");
    }

    // Helper: render overview view directly from real overview payload
    $renderOv = static function (User $u, array $data) use ($viewFactory): string {
        Auth::setUser($u);
        $data['isAdmin'] = PluginAuthorizer::isAdmin($u);
        // Strip @extends('layouts.librenmsv1') wrapper for fast isolated render check
        $raw = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
        $raw = str_replace(["@extends('layouts.librenmsv1')", "@section('content')", '@endsection'], ['', '', ''], $raw);
        $raw = preg_replace('/@section\(\'title\'.*?\)/', '', $raw) ?? $raw;
        $tmpBlade = sys_get_temp_dir().'/gl-ov-render-'.bin2hex(random_bytes(3)).'.blade.php';
        file_put_contents($tmpBlade, $raw);
        try {
            return $viewFactory->file($tmpBlade, $data)->render();
        } finally {
            @unlink($tmpBlade);
        }
    };

    // 3. 0 devices
    $server = new FakeGraylogServer();
    $server->sources = ['core-01.example.test' => 50, 'unmanaged-01.example.test' => 10];
    $server->install();
    $svc = new GraylogDataService();
    $ovZero = $svc->fleetOverview($noDevUser, 3600, true);
    $htmlZero = $renderOv($noDevUser, $ovZero);
    check170(
        str_contains($htmlZero, 'No devices in your view.') && ! str_contains($htmlZero, 'All 0 devices are sending logs'),
        'D2: 0 devices shows "No devices in your view."'
    );

    // 4. Populate mixed devices: logging, up-silent, down, ambiguous, other-server
    $devLog = $makeDev('core-01.example.test', 'core-01', '192.0.2.10', $locPrimary, 1);
    $devSilent = $makeDev('quiet-01.example.test', 'quiet-01', '192.0.2.11', $locPrimary, 1);
    $devDown = $makeDev('down-01.example.test', 'down-01', '192.0.2.12', $locPrimary, 0);
    $devOther = $makeDev('regional-01.example.test', 'regional-01', '192.0.2.13', $locOther, 1);
    $devAmb1 = $makeDev('sw1.site-a.example.test', 'sw1-dup', '192.0.2.14', $locPrimary, 1);
    $devAmb2 = $makeDev('sw1.site-b.example.test', 'sw1-dup', '192.0.2.15', $locPrimary, 1);

    // Configure regional server for SiteB
    $app['config']->set('graylog_plugin.servers', json_encode([[
        'id' => 'siteb',
        'name' => 'Site B Graylog',
        'url' => 'https://graylog-siteb.example.test:9000',
        'token' => 'siteb-token',
        'location_ids' => [$locOther],
    ]]));

    // Restricted user sees ONLY $devLog (1 device)
    $dg = new DeviceGroup();
    $dg->name = 'gl170_grp_'.bin2hex(random_bytes(3));
    $dg->type = 'static';
    $dg->save();
    DB::table('device_group_device')->insert(['device_group_id' => $dg->id, 'device_id' => $devLog->device_id]);
    DB::table('devices_perms')->insert(['user_id' => $restricted->user_id, 'device_id' => $devLog->device_id]);
    $restricted = $restricted->fresh();

    $server->sources['sw1-dup'] = 25;
    $server->install();
    CacheManager::invalidateAll();

    // Admin overview
    $ovAdmin = $svc->fleetOverview($admin, 3600, true);
    $htmlAdmin = $renderOv($admin, $ovAdmin);
    check170(
        str_contains($htmlAdmin, 'other Graylog server') || str_contains($htmlAdmin, 'another Graylog server'),
        'D2: device on another Graylog server appears as not checked'
    );
    check170(
        str_contains($htmlAdmin, 'sources not in LibreNMS')
            && str_contains($htmlAdmin, 'Show syslog setup')
            && str_contains($htmlAdmin, 'Choose a name')
            && str_contains($htmlAdmin, 'Last log: unknown')
            && str_contains($htmlAdmin, '4 of 6 devices need attention (1 not checked)'),
        'D2: admin overview shows status sentence, regional not-checked, syslog setup, Choose a name, Last log: unknown, and sources not in LibreNMS'
    );

    // Global read overview: sees sources not in LibreNMS, does NOT see Choose a name link to Identity
    $htmlGlobal = $renderOv($globalRead, $svc->fleetOverview($globalRead, 3600, true));
    check170(
        str_contains($htmlGlobal, 'sources not in LibreNMS') && ! str_contains($htmlGlobal, 'Choose a name'),
        'D2: global-read sees sources not in LibreNMS but no admin-only Choose a name link'
    );

    // Restricted user overview: 1 device only, zero shadow sources
    $ovRest = $svc->fleetOverview($restricted, 3600, true);
    $htmlRest = $renderOv($restricted, $ovRest);
    check170(
        ($ovRest['totals']['authorized_devices'] ?? -1) === 1
            && ($ovRest['totals']['shadow_sources'] ?? -1) === 0
            && str_contains($htmlRest, 'All 1 devices are sending logs')
            && ! str_contains($htmlRest, 'unmanaged-01.example.test'),
        'D2: restricted user sees totals for 1 device only and zero shadow sources'
    );

    // 5. Graylog down: never says "all good"
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(static fn () => Http::response(['message' => 'down'], 503));
    CacheManager::invalidateAll();
    $htmlDown = $renderOv($admin, $svc->fleetOverview($admin, 3600, true));
    check170(
        str_contains($htmlDown, 'Graylog could not be reached')
            && ! str_contains($htmlDown, 'are sending logs')
            && ! str_contains($htmlDown, 'Nothing needs attention'),
        'D2: Graylog outage never claims all devices are sending logs'
    );

    // 6. Incomplete cached inventory: never says "all good"
    $incPath = SourceInventoryStore::defaultPath();
    SourceInventoryStore::write(3600, 'source', ['core-01.example.test' => ['source' => 'core-01.example.test', 'count' => 10]], [], false, $incPath, [
        'complete' => false,
        'url' => 'https://graylog-170.example.test:9000',
        'default_streams' => [],
        'match_any_address' => false,
    ]);
    $ovInc = $svc->fleetOverview($admin, 3600, false);
    $htmlInc = $renderOv($admin, $ovInc);
    @unlink($incPath);
    check170(
        str_contains($htmlInc, 'could not be checked') && ! str_contains($htmlInc, 'All 6 devices are sending logs'),
        'D2: incomplete inventory reports not-checked devices and never claims all good'
    );

    // 7. 500 devices: all accounted for with pagination (no silent truncation)
    $app['config']->set('graylog_plugin.servers', '');
    $bulkRows = [];
    for ($i = 1; $i <= 494; $i++) {
        $bulkRows[] = [
            'hostname' => sprintf('bulk-sw-%03d.example.test', $i),
            'sysName' => sprintf('bulk-sw-%03d', $i),
            'ip' => sprintf('10.200.%d.%d', intdiv($i, 250), ($i % 250) + 1),
            'status' => 1,
            'status_reason' => '',
            'ignore' => 0,
            'disabled' => 0,
            'location_id' => $locPrimary,
        ];
    }
    DB::table('devices')->insert($bulkRows);
    $server500 = new FakeGraylogServer();
    $server500->sources = ['core-01.example.test' => 50];
    $server500->install();
    CacheManager::invalidateAll();
    $ov500 = $svc->fleetOverview($admin, 3600, true);
    $html500 = $renderOv($admin, $ov500);
    check170(
        ($ov500['totals']['authorized_devices'] ?? 0) === 500
            && (count($ov500['topDevices']) + count($ov500['silentDevices']) + count($ov500['unknownDevices'])) === 500
            && str_contains($html500, 'gl-attention-pager'),
        'D2: 500 devices all counted exactly once and wired to Show all pager'
    );

    // 8. Graylog server page holds Streams, Inputs, and stream rules (D2.7)
    $healthSrc = (string) file_get_contents(__DIR__.'/../resources/views/health/index.blade.php');
    check170(
        str_contains($healthSrc, 'gl-streams-panel')
            && str_contains($healthSrc, 'gl-inputs-panel')
            && str_contains($healthSrc, 'gl-server-rule-form')
            && ! str_contains($ovSrc, 'gl-streams-panel')
            && ! str_contains($ovSrc, 'gl-overview-rule-form'),
        'D2.7: Streams, Inputs, and stream rule form moved from Overview to Graylog server page'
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
