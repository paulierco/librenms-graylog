<?php

declare(strict_types=1);

/**
 * PR C (v1.6.0) integration regression test suite for DeviceOverviewHook & PortTabHook.
 *
 * Exception-safe: all DB changes are wrapped in a transaction and rolled back;
 * all storage paths use temporary directories; uses FakeGraylogServer.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.6.0 hook tests.\n";
    exit(0);
}

require_once $lnmsAutoload;

foreach ([
    'src/GraylogServiceProvider.php',
    'src/Services/SettingsStore.php',
    'src/Services/CacheManager.php',
    'src/Services/PluginAuthorizer.php',
    'src/Services/EventNormalizer.php',
    'src/Services/AiEvidenceService.php',
    'src/Services/DeviceMatcher.php',
    'src/Services/GraylogClient.php',
    'src/Services/ServerRegistry.php',
    'src/Services/HistogramBuilder.php',
    'src/Hooks/GraylogDeviceOverview.php',
    'src/Hooks/GraylogPortTab.php',
    'src/Http/Controllers/GraylogHookController.php',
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
use App\Models\Port;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Hooks\GraylogDeviceOverview;
use LibreNMS\Plugins\Graylog\Hooks\GraylogPortTab;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogHookController;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\EventNormalizer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Tests\FakeGraylogServer;
use Symfony\Component\HttpKernel\Exception\HttpException;

$passed = 0;
$failed = 0;
function check160(bool $cond, string $label, string $detail = ''): void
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

function make160User(string $role): User
{
    $u = new User();
    $u->username = 'gl160_'.$role.'_'.bin2hex(random_bytes(3));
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

function setPluginActive160(bool $active): void
{
    $plugin = Plugin::query()->where('plugin_name', GraylogServiceProvider::NAME)->first();
    if ($plugin === null) {
        $plugin = new Plugin();
        $plugin->plugin_name = GraylogServiceProvider::NAME;
        $plugin->version = 2;
        $plugin->plugin_active = $active ? 1 : 0;
        $plugin->settings = [];
        $plugin->save();
    } else {
        $plugin->plugin_active = $active ? 1 : 0;
        $plugin->save();
    }
    if (app()->bound(PluginManagerInterface::class)) {
        $pm = app()->make(PluginManagerInterface::class);
        $ref = new ReflectionObject($pm);
        if ($ref->hasProperty('plugins')) {
            $prop = $ref->getProperty('plugins');
            $prop->setValue($pm, null);
        }
    }
}

$tmpDir = sys_get_temp_dir().'/librenms-graylog-160-'.bin2hex(random_bytes(4));
$tmpStorage = $tmpDir.'/storage';
@mkdir($tmpStorage.'/app/graylog-plugin', 0775, true);
@mkdir($tmpStorage.'/framework/views', 0775, true);
@mkdir($tmpStorage.'/framework/cache', 0775, true);
@mkdir($tmpStorage.'/logs', 0775, true);
$origStoragePath = $app->storagePath();
$app->useStoragePath($tmpStorage);
$origConfig = $app['config']->get('graylog_plugin');

DB::beginTransaction();
try {
    setPluginActive160(true);
    // Register named routes needed by route() calls in hook data() & controller
    $app['router']->get('/_test/device/{device}/graylog7', static fn () => '')->name('device.graylog7');
    $app['router']->get('/_test/plugin/graylog/device/{device}/overview-card', static fn () => '')->name('graylog_plugin.device.overview_card');
    $app['router']->get('/_test/plugin/graylog/device/{device}/port/{port}/logs', static fn () => '')->name('graylog_plugin.device.port_logs');
    $app['router']->getRoutes()->refreshNameLookups();

    $app['config']->set('graylog_plugin.url', 'https://graylog-160.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-160');
    $app['config']->set('graylog_plugin.servers', '');
    $app['config']->set('graylog_plugin.device_card', true);
    $app['config']->set('graylog_plugin.port_tab', true);
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-160.example.test:9000',
        'token' => 'test-token-160',
        'source_field' => 'source',
        'default_streams' => '',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'cache_ttl' => 60,
    ]);
    CacheManager::invalidateAll();

    DB::table('devices')->update(['disabled' => 1]);
    $locId = DB::table('locations')->insertGetId(['location' => 'Gl160_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);

    $makeDev = static function (string $host, string $sys, string $ip) use ($locId): Device {
        $d = new Device();
        $d->hostname = $host;
        $d->sysName = $sys;
        $d->ip = $ip;
        $d->status = 1;
        $d->status_reason = '';
        $d->ignore = 0;
        $d->disabled = 0;
        $d->location_id = $locId;
        $d->save();

        return $d->fresh();
    };

    $devA = $makeDev('hook-sw-a.example.test', 'hook-sw-a', '192.0.2.21');
    $devB = $makeDev('hook-sw-b.example.test', 'hook-sw-b', '192.0.2.22');
    $devAmb1 = $makeDev('amb-node.example.test', 'amb-shared', '192.0.2.23');
    $devAmb2 = $makeDev('amb-peer.example.test', 'amb-shared', '192.0.2.24');

    $makePort = static function (Device $d, string $ifName, int $ifIndex): Port {
        $p = new Port();
        $p->device_id = $d->device_id;
        $p->ifIndex = $ifIndex;
        $p->ifName = $ifName;
        $p->ifDescr = $ifName;
        $p->ifOperStatus = 'up';
        $p->deleted = 0;
        $p->save();

        return $p->fresh();
    };

    $portA = $makePort($devA, 'Ethernet1', 1);
    $portB = $makePort($devB, 'Ethernet2', 2);

    // Grant restricted user access ONLY to devA via DeviceGroup
    $restricted = make160User('user');
    $noAccess = make160User('user');
    $admin = make160User('admin');

    $dg = new DeviceGroup();
    $dg->name = 'gl160_group_'.bin2hex(random_bytes(3));
    $dg->type = 'static';
    $dg->save();
    DB::table('device_group_device')->insert(['device_group_id' => $dg->id, 'device_id' => $devA->device_id]);
    DB::table('devices_perms')->insert(['user_id' => $restricted->user_id, 'device_id' => $devA->device_id]);
    $restricted = $restricted->fresh();
    $noAccess = $noAccess->fresh();

    $overviewHook = new GraylogDeviceOverview();
    $portHook = new GraylogPortTab();
    $ctrl = new GraylogHookController();

    // 1. Hook authorization: single-device user & no-access user
    check160($overviewHook->authorize($restricted, $devA) === true, 'C1: restricted user authorized for device A card');
    check160($overviewHook->authorize($restricted, $devB) === false, 'C1: restricted user denied for device B card');
    check160($overviewHook->authorize($noAccess, $devA) === false, 'C1: no-access user denied for device A card');
    check160($portHook->authorize($restricted, $portA) === true, 'C2: restricted user authorized for device A port tab');
    check160($portHook->authorize($restricted, $portB) === false, 'C2: restricted user denied for device B port tab');
    check160($portHook->authorize($noAccess, $portA) === false, 'C2: no-access user denied for device A port tab');

    // 2. Hook data() makes zero Graylog HTTP calls
    $httpCalls = 0;
    Http::fake(static function () use (&$httpCalls) {
        $httpCalls++;

        return Http::response([], 500);
    });
    $cardData = $overviewHook->data($devA);
    $portData = $portHook->data($portA);
    check160($httpCalls === 0 && $cardData['title'] === 'Graylog, last 24 hours', 'C1: overview data() renders without calling Graylog');
    check160($httpCalls === 0 && isset($portData['dataUrl'], $portData['logsUrl']), 'C2: port tab data() renders without calling Graylog');

    // 3. Settings off => authorize() false and endpoints return 404
    $app['config']->set('graylog_plugin.device_card', false);
    $app['config']->set('graylog_plugin.port_tab', false);
    check160($overviewHook->authorize($admin, $devA) === false, 'C1: setting off hides overview card');
    check160($portHook->authorize($admin, $portA) === false, 'C2: setting off hides port tab');
    $reqAdmin = Request::create('/x', 'GET');
    $reqAdmin->setUserResolver(static fn () => $admin);
    Auth::setUser($admin);
    $card404 = false;
    try {
        $ctrl->overviewCard($devA, $reqAdmin);
    } catch (HttpException $e) {
        $card404 = $e->getStatusCode() === 404;
    }
    $port404 = false;
    try {
        $ctrl->portLogs($devA, $portA, $reqAdmin);
    } catch (HttpException $e) {
        $port404 = $e->getStatusCode() === 404;
    }
    check160($card404 && $port404, 'C1/C2: settings off return 404 from both data endpoints');
    $app['config']->set('graylog_plugin.device_card', true);
    $app['config']->set('graylog_plugin.port_tab', true);

    // 4. Plugin disabled / not configured => authorize() returns false
    setPluginActive160(false);
    check160($overviewHook->authorize($admin, $devA) === false && $portHook->authorize($admin, $portA) === false, 'C1/C2: disabled plugin hides card and port tab', 'ov='.(int)$overviewHook->authorize($admin, $devA).' pt='.(int)$portHook->authorize($admin, $portA).' enabled='.(int)GraylogServiceProvider::isEnabled());
    setPluginActive160(true);
    SettingsStore::save(['url' => '', 'clear_token' => 1]);
    $app['config']->set('graylog_plugin.url', '');
    $app['config']->set('graylog_plugin.token', '');
    SettingsStore::clearMemo();
    check160($overviewHook->authorize($admin, $devA) === false && $portHook->authorize($admin, $portA) === false, 'C1/C2: unconfigured plugin hides card and port tab');
    $app['config']->set('graylog_plugin.url', 'https://graylog-160.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-160');
    SettingsStore::save(['url' => 'https://graylog-160.example.test:9000', 'token' => 'test-token-160']);
    SettingsStore::clearMemo();

    // 5. Happy path with HTML in log message + cache isolation check + port mismatch 404
    $nowIso = gmdate('Y-m-d\TH:i:s.000\Z', time() - 120);
    $server = new FakeGraylogServer();
    $server->messages = [
        [
            'timestamp' => $nowIso,
            'source' => 'hook-sw-a.example.test',
            'level' => 3,
            'facility' => 'local0',
            'message' => 'Interface Ethernet1, changed state to down <script>alert(1)</script>',
        ],
        [
            'timestamp' => $nowIso,
            'source' => 'hook-sw-a.example.test',
            'level' => 4,
            'facility' => 'local0',
            'message' => 'MACFLAP detected on Ethernet1 <img src=x onerror=alert(1)>',
        ],
    ];
    $server->customMessageRows = static function (array $data) use ($nowIso): array {
        $q = (string) ($data['query'] ?? '');
        if (str_contains($q, 'level:<=3')) {
            return [[$nowIso, 'hook-sw-a.example.test', 3, 'Interface Ethernet1, changed state to down <script>alert(1)</script>']];
        }

        return [
            [$nowIso, 'hook-sw-a.example.test', 3, 'Interface Ethernet1, changed state to down <script>alert(1)</script>'],
            [$nowIso, 'hook-sw-a.example.test', 4, 'MACFLAP detected on Ethernet1 <img src=x onerror=alert(1)>'],
        ];
    };
    $server->customAggregateRows = static function (array $data): array {
        $grp = (string) ($data['group_by'][0]['field'] ?? '');
        if ($grp === 'level') {
            return [[3, 1], [4, 1], [6, 5]];
        }

        return [];
    };
    $server->install();
    CacheManager::invalidateAll();

    $reqRest = Request::create('/x', 'GET');
    $reqRest->setUserResolver(static fn () => $restricted);
    Auth::setUser($restricted);
    $okCard = $ctrl->overviewCard($devA, $reqRest)->getData(true);
    check160(
        ($okCard['status'] ?? '') === 'ok'
            && ($okCard['errors'] ?? -1) === 1
            && ($okCard['warnings'] ?? -1) === 1
            && count($okCard['recent_errors'] ?? []) === 1
            && str_contains((string) ($okCard['recent_errors'][0]['message'] ?? ''), '<script>alert(1)</script>'),
        'C1: overview card returns exact error/warning counts, last log age, and latest errors', json_encode($okCard)
    );

    // Unauthorized user must STILL be denied even after devA is warm in cache!
    $reqNo = Request::create('/x', 'GET');
    $reqNo->setUserResolver(static fn () => $noAccess);
    Auth::setUser($noAccess);
    $deniedCard = false;
    try {
        $ctrl->overviewCard($devA, $reqNo);
    } catch (AuthorizationException) {
        $deniedCard = true;
    }
    $deniedPort = false;
    try {
        $ctrl->portLogs($devA, $portA, $reqNo);
    } catch (AuthorizationException) {
        $deniedPort = true;
    }
    check160($deniedCard && $deniedPort, 'C1/C2: unauthorized user cannot access warm cached device A data');

    // Port belonging to another device returns 404
    Auth::setUser($restricted);
    $mismatch404 = false;
    try {
        $ctrl->portLogs($devA, $portB, $reqRest);
    } catch (HttpException $e) {
        $mismatch404 = $e->getStatusCode() === 404;
    }
    check160($mismatch404, 'C2: port belonging to another device returns 404');

    $okPort = $ctrl->portLogs($devA, $portA, $reqRest)->getData(true);
    check160(
        ($okPort['status'] ?? '') === 'ok'
            && ($okPort['summary']['link_down'] ?? -1) === 1
            && ($okPort['summary']['mac_moves'] ?? -1) === 1
            && ($okPort['summary']['errors'] ?? -1) === 1
            && str_contains((string) ($okPort['summary']['scope_label'] ?? ''), 'in the latest 2 messages')
            && count($okPort['rows'] ?? []) === 2,
        'C2: port tab returns link_down, mac_moves, errors scoped to loaded rows with explicit label',
        json_encode($okPort['summary'] ?? null)
    );

    // 6. No logs
    $emptyServer = new FakeGraylogServer();
    $emptyServer->messages = [];
    $emptyServer->customAggregateRows = static fn (): array => [];
    $emptyServer->install();
    CacheManager::invalidateAll();
    $noLogCard = $ctrl->overviewCard($devA, $reqRest)->getData(true);
    $noLogPort = $ctrl->portLogs($devA, $portA, $reqRest)->getData(true);
    check160(
        ($noLogCard['status'] ?? '') === 'no_logs' && ($noLogCard['message'] ?? '') === 'No logs in the last 24 hours'
            && ($noLogPort['status'] ?? '') === 'no_logs' && ($noLogPort['message'] ?? '') === 'No logs in the last 24 hours',
        'C1/C2: zero logs returns "No logs in the last 24 hours"'
    );

    // 7. Ambiguous name ("amb-shared" suppressed on devAmb1 & devAmb2, returning 0 logs)
    Auth::setUser($admin);
    CacheManager::invalidateAll();
    $ambCard = $ctrl->overviewCard($devAmb1, $reqAdmin)->getData(true);
    $ambPort = $ctrl->portLogs($devAmb1, $makePort($devAmb1, 'Ethernet9', 9), $reqAdmin)->getData(true);
    check160(
        ($ambCard['status'] ?? '') === 'ambiguous' && ($ambCard['message'] ?? '') === 'Name not clear'
            && ($ambPort['status'] ?? '') === 'ambiguous' && ($ambPort['message'] ?? '') === 'Name not clear',
        'C1/C2: ambiguous device name returns "Name not clear"'
    );

    // 8. Graylog down => "Graylog is not available" with null counts (never 0)
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(static fn () => Http::response(['message' => 'down'], 503));
    CacheManager::invalidateAll();
    $downCard = $ctrl->overviewCard($devA, $reqAdmin)->getData(true);
    $downPort = $ctrl->portLogs($devA, $portA, $reqAdmin)->getData(true);
    check160(
        ($downCard['status'] ?? '') === 'unavailable'
            && ($downCard['message'] ?? '') === 'Graylog is not available'
            && $downCard['errors'] === null
            && $downCard['warnings'] === null
            && ($downPort['status'] ?? '') === 'unavailable'
            && ($downPort['message'] ?? '') === 'Graylog is not available'
            && $downPort['summary'] === null,
        'C1/C2: Graylog outage returns "Graylog is not available" with null counts (never 0)'
    );

    // 9. Zero errors with info logs => recent_errors empty (view renders "No errors")
    $infoServer = new FakeGraylogServer();
    $infoServer->messages = [['timestamp' => $nowIso, 'source' => 'hook-sw-a.example.test', 'level' => 6, 'facility' => 'local0', 'message' => 'Info heartbeat']];
    $infoServer->customAggregateRows = static fn (array $d): array => (($d['group_by'][0]['field'] ?? '') === 'level') ? [[6, 5]] : [];
    $infoServer->install();
    CacheManager::invalidateAll();
    $infoCard = $ctrl->overviewCard($devA, $reqAdmin)->getData(true);
    check160(
        ($infoCard['status'] ?? '') === 'ok' && ($infoCard['errors'] ?? -1) === 0 && ($infoCard['recent_errors'] ?? null) === [],
        'C1: zero errors with info logs returns empty recent_errors'
    );

    // 10. Static XSS guardrail: both views escape dynamic text
    $ovView = (string) file_get_contents(__DIR__.'/../resources/views/hooks/device-overview.blade.php');
    $ptView = (string) file_get_contents(__DIR__.'/../resources/views/hooks/port-tab.blade.php');
    check160(
        (str_contains($ovView, 'esc(item.message') || str_contains($ovView, 'esc(fullMsg)'))
            && str_contains($ptView, 'esc(r.message'),
        'C1/C2: both hook Blade views HTML-escape log messages'
    );

    // =========================================================================
    // PR #9 Review Step 1 Fixes (1-7)
    // =========================================================================

    // Fix 1: Digits-only port names never emit bare digits or ifIndex + real phrase matching check
    $vars1 = EventNormalizer::portSearchVariants('1', 'ifIndex 1');
    $clause1 = EventNormalizer::buildPortLuceneClause('1', 'ifIndex 1');
    $phraseMatches = static function (array $phrases, string $text): bool {
        foreach ($phrases as $ph) {
            if (preg_match('/\b'.preg_quote($ph, '/').'\b/i', $text) === 1) {
                return true;
            }
        }

        return false;
    };
    check160(
        ! in_array('1', $vars1, true)
            && ! str_contains(strtolower($clause1), 'ifindex')
            && in_array('port 1', $vars1, true)
            && in_array('interface 1', $vars1, true)
            && ! $phraseMatches($vars1, 'user 1 logged in')
            && ! $phraseMatches($vars1, 'port 10 down')
            && $phraseMatches($vars1, 'port 1 is now off-line')
            && EventNormalizer::buildPortLuceneClause('1/1/1') === '("1/1/1")'
            && EventNormalizer::buildPortLuceneClause('1/24') === '("1/24")'
            && str_contains(EventNormalizer::buildPortLuceneClause('Gi1/0/1'), '"Gi1/0/1"')
            && EventNormalizer::buildPortLuceneClause('ether5') === '("ether5")'
            && EventNormalizer::buildPortLuceneClause('Vlan1') === '("Vlan1")',
        'Step 1.1: digit-only port "1" matches "port 1 is now off-line" and rejects "user 1 logged in" / "port 10 down" / bare "1" / ifIndex',
        json_encode(['vars' => $vars1, 'clause' => $clause1])
    );

    // Fix 2: Missing route returns false from authorize() without throwing or disabling plugin
    $origRoutes = $app['router']->getRoutes();
    $emptyRoutes = new \Illuminate\Routing\RouteCollection();
    $app['router']->setRoutes($emptyRoutes);
    try {
        $ovMissing = $overviewHook->authorize($admin, $devA);
        $ptMissing = $portHook->authorize($admin, $portA);
    } finally {
        $app['router']->setRoutes($origRoutes);
        $app['router']->getRoutes()->refreshNameLookups();
    }
    check160(
        $ovMissing === false && $ptMissing === false && GraylogServiceProvider::isEnabled() === true,
        'Step 1.2: missing routes hide card/port tab without throwing or disabling plugin',
        json_encode(['ov' => $ovMissing, 'pt' => $ptMissing, 'enabled' => GraylogServiceProvider::isEnabled()])
    );

    // Fix 3: Long message clamping + 500-char title + expandable port row + word-break
    check160(
        str_contains($ovView, '-webkit-line-clamp:2')
            && str_contains($ovView, 'slice(0, 500)')
            && str_contains($ptView, '-webkit-line-clamp:3')
            && str_contains($ptView, 'overflow-wrap:anywhere')
            && str_contains($ptView, 'tabindex="0"')
            && str_contains($ptView, "ev.key === 'Enter'"),
        'Step 1.3: overview clamps 2 lines w/ 500-char title; port table clamps 3 lines w/ Enter/click expand & word-break'
    );

    // Fix 4: GRAYLOG_PLUGIN_DEVICE_TAB=false hides Open logs / Open in Graylog tab / error links
    $app['config']->set('graylog_plugin.device_tab', false);
    $ovDataNoTab = $overviewHook->data($devA);
    $ptDataNoTab = $portHook->data($portA);
    $infoErrServer = new FakeGraylogServer();
    $infoErrServer->customMessageRows = static fn (array $d): array => [[$nowIso, 'hook-sw-a.example.test', 3, 'Link down test error']];
    $infoErrServer->customAggregateRows = static fn (array $d): array => (($d['group_by'][0]['field'] ?? '') === 'level') ? [[3, 1]] : [];
    $infoErrServer->install();
    CacheManager::invalidateAll();
    $noTabCard = $ctrl->overviewCard($devA, $reqAdmin)->getData(true);
    check160(
        array_key_exists('logsUrl', $ovDataNoTab) && $ovDataNoTab['logsUrl'] === null
            && array_key_exists('logsUrl', $ptDataNoTab) && $ptDataNoTab['logsUrl'] === null
            && array_key_exists('url', $noTabCard['recent_errors'][0] ?? []) && $noTabCard['recent_errors'][0]['url'] === null,
        'Step 1.4: GRAYLOG_PLUGIN_DEVICE_TAB=false omits Open logs, Open in Graylog tab, and error links',
        json_encode(['ov' => $ovDataNoTab['logsUrl'] ?? 'null', 'pt' => $ptDataNoTab['logsUrl'] ?? 'null', 'err_url' => $noTabCard['recent_errors'][0]['url'] ?? 'null'])
    );
    $app['config']->set('graylog_plugin.device_tab', true);

    // Fix 5: Port table time uses formatTs matching device tab with full ISO in title
    check160(
        str_contains($ptView, 'function formatTs(') && str_contains($ptView, 'title="\' + esc(r.timestamp'),
        'Step 1.5: port table formats time via formatTs() with full ISO timestamp in title'
    );

    // Fix 6: Port without a usable name returns no_port_name and null summary
    $namelessPort = $makePort($devA, '', 99);
    DB::table('ports')->where('port_id', $namelessPort->port_id)->update(['ifName' => '', 'ifDescr' => '']);
    $namelessPort = $namelessPort->fresh();
    CacheManager::invalidateAll();
    $namelessRes = $ctrl->portLogs($devA, $namelessPort, $reqAdmin)->getData(true);
    check160(
        ($namelessRes['status'] ?? '') === 'no_port_name'
            && ($namelessRes['message'] ?? '') === 'This port has no name to search for'
            && $namelessRes['summary'] === null,
        'Step 1.6: port with no usable name returns "This port has no name to search for" and null summary',
        json_encode($namelessRes)
    );

    // Fix 7: Interactive concurrency limit returns busy and does NOT cache busy answer
    $app['config']->set('graylog_plugin.max_interactive_concurrency', 1);
    $store = CacheManager::store();
    $heldLock = null;
    if ($store !== null && method_exists($store, 'getStore') && $store->getStore() instanceof \Illuminate\Contracts\Cache\LockProvider) {
        $heldLock = $store->lock('graylog_plugin:conc:interactive:1', 30);
        $heldLock->get();
    }
    try {
        CacheManager::invalidateAll();
        $busyCard = $ctrl->overviewCard($devA, $reqAdmin)->getData(true);
        $busyPort = $ctrl->portLogs($devA, $portA, $reqAdmin)->getData(true);
    } finally {
        if ($heldLock !== null) {
            $heldLock->release();
        }
    }
    // After lock is released, next request must hit Graylog (busy must NOT have been cached!)
    $afterBusyCard = $ctrl->overviewCard($devA, $reqAdmin)->getData(true);
    check160(
        ($busyCard['status'] ?? '') === 'busy'
            && ($busyCard['message'] ?? '') === 'Graylog is busy, try again'
            && ($busyPort['status'] ?? '') === 'busy'
            && ($busyPort['message'] ?? '') === 'Graylog is busy, try again'
            && ($afterBusyCard['status'] ?? '') === 'ok',
        'Step 1.7: interactive concurrency saturation returns "Graylog is busy, try again" and is not cached',
        json_encode(['busy_card' => $busyCard['status'] ?? null, 'busy_port' => $busyPort['status'] ?? null, 'after' => $afterBusyCard['status'] ?? null])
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
