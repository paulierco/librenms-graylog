<?php

declare(strict_types=1);

/**
 * Integration & regression test suite for PR B / v1.5.2 (B1-B9 + regional server status).
 *
 * Exception-safe: all DB changes are wrapped in a transaction and rolled back;
 * all JSON/storage files use isolated temporary paths; uses FakeGraylogServer.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.5.2 reliability regression tests.\n";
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
    'src/Http/Controllers/GraylogDeviceController.php',
    'src/Http/Controllers/GraylogIdentityController.php',
    'src/Http/Controllers/GraylogSettingsController.php',
    'src/Http/Controllers/GraylogMcpController.php',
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
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogDeviceController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogIdentityController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogSettingsController;
use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceLogService;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\EventIngestionService;
use LibreNMS\Plugins\Graylog\Services\EventNormalizer;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\LogSilenceMonitor;
use LibreNMS\Plugins\Graylog\Services\PatternAnalyzer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Services\SourceInventoryStore;
use LibreNMS\Plugins\Graylog\Services\TimelineService;
use LibreNMS\Plugins\Graylog\Tests\FakeGraylogServer;

final class Regression152Exception extends RuntimeException
{
}

$passed = 0;
function check152(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        throw new Regression152Exception("FAIL: {$label}");
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function make152User(string $role): User
{
    $u = new User();
    $u->username = 'gl152_'.$role.'_'.bin2hex(random_bytes(3));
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

function enable152Plugin(): void
{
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
    if (app()->bound(PluginManagerInterface::class)) {
        $pm = app()->make(PluginManagerInterface::class);
        if (method_exists($pm, 'cleanup')) {
            $pm->cleanup();
        }
    }
}

$tmpDir = sys_get_temp_dir().'/librenms-graylog-test-152-'.bin2hex(random_bytes(4));
$tmpStorage = $tmpDir.'/storage';
@mkdir($tmpStorage.'/app/graylog-plugin', 0775, true);
@mkdir($tmpStorage.'/framework/views', 0775, true);
@mkdir($tmpStorage.'/framework/cache', 0775, true);
@mkdir($tmpStorage.'/logs', 0775, true);
$origStoragePath = $app->storagePath();
$app->useStoragePath($tmpStorage);
$origConfig = $app['config']->get('graylog_plugin');

$exitCode = 0;
DB::beginTransaction();
try {
    enable152Plugin();
    $app['config']->set('graylog_plugin.url', 'https://graylog-152.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-152');
    $app['config']->set('graylog_plugin.silence_events', false);
    $app['config']->set('graylog_plugin.servers', '');
    $app['config']->set('graylog_plugin.syslog_host', 'syslog.example.test');
    $app['config']->set('graylog_plugin.syslog_port', 1514);
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-152.example.test:9000',
        'token' => 'test-token-152',
        'source_field' => 'source',
        'default_streams' => '',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'cache_ttl' => 0,
    ]);
    CacheManager::invalidateAll();

    $app['router']->get('/_test/graylog/settings', static fn () => '')->name('graylog_plugin.settings');
    $app['router']->get('/_test/graylog/identity', static fn () => '')->name('graylog_plugin.identity');
    $app['router']->getRoutes()->refreshNameLookups();

    $admin = make152User('admin');
    Auth::setUser($admin);
    $locPrimary = DB::table('locations')->insertGetId(['location' => 'Gl152Pri_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $locRegional = DB::table('locations')->insertGetId(['location' => 'Gl152Reg_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);

    $makeDev = static function (string $host, string $ip, int $locId, string $sysName = ''): Device {
        $d = new Device();
        $d->hostname = $host;
        $d->sysName = $sysName !== '' ? $sysName : explode('.', $host)[0];
        $d->ip = $ip;
        $d->status = 1;
        $d->status_reason = '';
        $d->ignore = 0;
        $d->disabled = 0;
        $d->location_id = $locId;
        $d->save();

        return $d->fresh();
    };

    DB::table('devices')->update(['disabled' => 1]);
    $devA = $makeDev('gl152-a.example.test', '192.0.2.10', $locPrimary, 'gl152-a');
    $devB = $makeDev('gl152-b.example.test', '192.0.2.11', $locPrimary, 'gl152-b');
    $devReg = $makeDev('gl152-reg.example.test', '192.0.2.20', $locRegional, 'gl152-reg');

    // =========================================================================
    // B1: CacheManager callback runs exactly once when it throws
    // =========================================================================
    foreach (['withLock', 'withConcurrencyLimit', 'remember'] as $method) {
        $calls = 0;
        $caught = false;
        try {
            if ($method === 'withLock') {
                CacheManager::withLock('b1-test', 10, static function () use (&$calls): never {
                    $calls++;
                    throw new RuntimeException('boom-withLock');
                });
            } elseif ($method === 'withConcurrencyLimit') {
                CacheManager::withConcurrencyLimit('interactive', static function () use (&$calls): never {
                    $calls++;
                    throw new RuntimeException('boom-conc');
                }, 10);
            } else {
                CacheManager::remember('b1-rem-'.bin2hex(random_bytes(3)), 60, static function () use (&$calls): never {
                    $calls++;
                    throw new RuntimeException('boom-rem');
                });
            }
        } catch (RuntimeException $e) {
            $caught = str_starts_with($e->getMessage(), 'boom-');
        }
        check152($calls === 1 && $caught, "B1: CacheManager::{$method}() runs failing callback exactly once and propagates exception");
    }

    // =========================================================================
    // B2: Quick Diagnosis reports Graylog unreachable instead of "0 logs"
    // =========================================================================
    $app['config']->set('graylog_plugin.ai_url', 'http://llm.example.test/v1/chat/completions');
    $llmCalled = false;
    $serverDown = new FakeGraylogServer();
    $serverDown->forceStatus = ['/api/search/messages' => 503];
    $serverDown->install();
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (\Illuminate\Http\Client\Request $req) use ($serverDown, &$llmCalled) {
        if (str_contains($req->url(), 'llm.example.test')) {
            $llmCalled = true;

            return Http::response([], 200);
        }

        return ($serverDown->handler())($req);
    });
    $aiSvc = new AiEvidenceService();
    $diagDown = $aiSvc->investigateDevice($devA, 'why?', 3600);
    check152(
        ($diagDown['ok'] ?? true) === false
            && str_contains((string) ($diagDown['likely_cause'] ?? ''), 'Graylog could not be reached')
            && ($diagDown['confidence'] ?? 'x') === ''
            && ! $llmCalled,
        'B2: Quick Diagnosis fails safely when Graylog is down (no "0 logs" guess, LLM not called)'
    );
    $app['config']->set('graylog_plugin.ai_url', '');

    $warnSynth = AiEvidenceService::synthesizeDeterministically([
        'device' => ['hostname' => 'gl152-a.example.test', 'reachable' => true],
        'search_ok' => true,
        'severity_filter_applied' => true,
        'severity_totals' => ['error' => 2, 'warning' => 3, 'info' => 0, 'total' => 5],
        'sample_logs' => [],
        'timeline' => [],
    ]);
    check152(
        str_contains((string) ($warnSynth['likely_cause'] ?? ''), 'warnings and errors')
            && ! str_contains((string) ($warnSynth['likely_cause'] ?? ''), 'total logs'),
        'B2: filtered diagnosis says "warnings and errors" instead of "total logs"'
    );

    // =========================================================================
    // B3: SourceInventoryStore complete flag, config mismatch, keep fresh complete
    // =========================================================================
    $b3Path = $tmpDir.'/b3-inv.json';
    $ctxBase = [
        'url' => 'https://graylog-152.example.test:9000',
        'source_field' => 'source',
        'default_streams' => ['s1'],
        'match_any_address' => false,
    ];
    SourceInventoryStore::write(3600, 'source', ['gl152-a.example.test' => ['source' => 'gl152-a.example.test', 'count' => 5]], [], false, $b3Path, array_merge($ctxBase, ['complete' => true]));
    check152(SourceInventoryStore::read(3600, 900, $b3Path, $ctxBase) !== null, 'B3: reads fresh complete inventory with matching context');
    check152(SourceInventoryStore::read(3600, 900, $b3Path, array_merge($ctxBase, ['url' => 'https://other.example.test:9000'])) === null, 'B3: ignores inventory when URL changed');
    check152(SourceInventoryStore::read(3600, 900, $b3Path, array_merge($ctxBase, ['default_streams' => ['s2']])) === null, 'B3: ignores inventory when streams changed');
    check152(SourceInventoryStore::read(3600, 900, $b3Path, array_merge($ctxBase, ['match_any_address' => true])) === null, 'B3: ignores inventory when match_any_address changed');

    // Sync keeps existing fresh complete inventory when a new sync is incomplete
    $b3SyncPath = $tmpDir.'/b3-sync.json';
    $b3Meta = [
        'complete' => true,
        'url' => 'https://graylog-152.example.test:9000',
        'default_streams' => [],
        'match_any_address' => false,
    ];
    SourceInventoryStore::write(3600, 'source', ['gl152-a.example.test' => ['source' => 'gl152-a.example.test', 'count' => 99]], [], false, $b3SyncPath, $b3Meta);
    $serverTrunc = new FakeGraylogServer();
    $serverTrunc->sources = ['gl152-a.example.test' => 10];
    $serverTrunc->customAggregateRows = static function (array $data): array {
        $q = (string) ($data['query'] ?? '*');
        if ($q === '*') {
            return [['gl152-a.example.test', 10]];
        }
        $rows = [];
        for ($i = 1; $i <= 500; $i++) {
            $rows[] = ["trunc-{$i}.example.test", 1];
        }

        return $rows;
    };
    $serverTrunc->install();
    $fleet = new FleetAuditService();
    $syncInc = $fleet->syncSourceInventory(3600, 5000, $b3SyncPath, $tmpDir.'/b3-base.json');
    $kept = SourceInventoryStore::read(3600, 900, $b3SyncPath, $b3Meta);
    check152(
        ($syncInc['complete'] ?? true) === false
            && ($kept['complete'] ?? false) === true
            && (int) ($kept['sources']['gl152-a.example.test']['count'] ?? 0) === 99,
        'B3: incomplete sync keeps previous fresh complete inventory'
    );

    // Incomplete cached inventory marks 0-log devices as "Not checked" (never silent)
    $incompleteInvPath = SourceInventoryStore::defaultPath();
    SourceInventoryStore::write(3600, 'source', ['gl152-a.example.test' => ['source' => 'gl152-a.example.test', 'count' => 10]], [], false, $incompleteInvPath, [
        'complete' => false,
        'url' => 'https://graylog-152.example.test:9000',
        'default_streams' => [],
        'match_any_address' => false,
    ]);
    $dataSvc = new GraylogDataService();
    $ovInc = $dataSvc->fleetOverview($admin, 3600, false);
    $devBUnk = null;
    foreach ($ovInc['unknownDevices'] as $u) {
        if ((int) $u['device']->device_id === (int) $devB->device_id) {
            $devBUnk = $u;
        }
    }
    check152(
        ($ovInc['totals']['silent_devices'] ?? -1) === 0
            && $devBUnk !== null
            && ($devBUnk['audit_label'] ?? '') === 'Not checked',
        'B3: incomplete cached inventory labels 0-log devices "Not checked" (not silent)'
    );
    @unlink($incompleteInvPath);

    // =========================================================================
    // Regional server device shown as "Not checked (other Graylog server)"
    // =========================================================================
    $app['config']->set('graylog_plugin.servers', json_encode([
        ['id' => 'eu-152', 'name' => 'EU 152', 'url' => 'https://gl-eu-152.example.test:9000', 'token' => 'eu-tok', 'location_ids' => [$locRegional]],
    ]));
    $serverRegOk = new FakeGraylogServer();
    $serverRegOk->sources = ['gl152-a.example.test' => 10, 'gl152-b.example.test' => 10];
    $serverRegOk->install();
    $ovReg = $dataSvc->fleetOverview($admin, 3600, true);
    $regEntry = null;
    foreach ($ovReg['unknownDevices'] as $u) {
        if ((int) $u['device']->device_id === (int) $devReg->device_id) {
            $regEntry = $u;
        }
    }
    check152(
        $regEntry !== null
            && ($regEntry['audit_state'] ?? '') === GraylogDataService::AUDIT_OTHER_SERVER
            && ($regEntry['audit_label'] ?? '') === 'Not checked (other Graylog server)'
            && ($ovReg['totals']['silent_devices'] ?? -1) === 0,
        'Regional server device is shown as "Not checked (other Graylog server)" on overview (not silent)'
    );
    $app['config']->set('graylog_plugin.servers', '');

    // =========================================================================
    // B4 & B5: Identity conflicts, confirmation, Settings device_map removal,
    //          hostname key clearing, CSV unescape/validation, pagination, ambiguous
    // =========================================================================
    $idCtrl = new GraylogIdentityController();
    $reqConflict = Request::create('/plugin/graylog/identity/save', 'POST', [
        'device_id' => $devA->device_id,
        'sources' => 'gl152-b.example.test',
    ]);
    $reqConflict->setUserResolver(static fn () => $admin);
    $resConflict = $idCtrl->save($reqConflict);
    check152($resConflict->getStatusCode() === 409 && ! empty($resConflict->getData(true)['conflict']), 'B4: saving alias belonging to another device returns 409 conflict');

    $reqConfirm = Request::create('/plugin/graylog/identity/save', 'POST', [
        'device_id' => $devA->device_id,
        'sources' => 'gl152-b.example.test',
        'confirm_conflict' => '1',
    ]);
    $reqConfirm->setUserResolver(static fn () => $admin);
    $resConfirm = $idCtrl->save($reqConfirm);
    check152($resConfirm->getStatusCode() === 200 && ($resConfirm->getData(true)['ok'] ?? false) === true, 'B4: confirmed conflict override saves cleanly');

    // B5.1/B5.2: Saving Settings does not wipe Identity device_map
    $setCtrl = new GraylogSettingsController();
    $setReq = Request::create('/plugin/graylog/settings', 'POST', [
        'url' => 'https://graylog-152.example.test:9000',
        'access_mode' => 'read_only',
        'timeout' => 10,
        'cache_ttl' => 30,
        'default_range' => 3600,
        'default_limit' => 50,
        'source_field' => 'source',
        'verify_ssl' => '1',
        'device_map' => '{}',
    ]);
    $setReq->setUserResolver(static fn () => $admin);
    $setCtrl->save($setReq);
    $mapAfterSettings = DeviceMatcher::parseDeviceMap((string) SettingsStore::get('device_map', '{}'));
    check152(($mapAfterSettings[(string) $devA->device_id] ?? '') === 'gl152-b.example.test', 'B5: saving Settings never overwrites Identity device_map');
    $settingsHtml = (string) file_get_contents(__DIR__.'/../resources/views/settings/index.blade.php');
    check152(! str_contains($settingsHtml, 'name="device_map"'), 'B5: Settings view no longer contains device_map textarea');

    // B5.3: Clearing removes hostname-keyed entry too
    SettingsStore::save(['device_map' => (string) json_encode(['gl152-a.example.test' => 'legacy-alias'])]);
    $reqClear = Request::create('/plugin/graylog/identity/save', 'POST', ['device_id' => $devA->device_id, 'sources' => '']);
    $reqClear->setUserResolver(static fn () => $admin);
    $idCtrl->save($reqClear);
    $mapAfterClear = DeviceMatcher::parseDeviceMap((string) SettingsStore::get('device_map', '{}'));
    check152(! isset($mapAfterClear['gl152-a.example.test']) && ! isset($mapAfterClear[(string) $devA->device_id]), 'B5: clearing identity removes both device_id and hostname keys');

    // B5.6: csvSafeCell round-trip unescape
    check152(GraylogIdentityController::unescapeCsvSafeCell("'=SUM(1)") === '=SUM(1)', 'B5: unescapeCsvSafeCell removes leading quote added for = formula');
    check152(GraylogIdentityController::unescapeCsvSafeCell("'normal") === "'normal", 'B5: unescapeCsvSafeCell keeps legitimate leading apostrophe');

    // B5.7 & B4 CSV import: skips unknown ID, skips 3-col row, skips conflict without confirm
    $csvFile = $tmpDir.'/import-test.csv';
    file_put_contents($csvFile, implode("\n", [
        'device_id,hostname,ip,explicit_sources',
        "{$devA->device_id},gl152-a.example.test,192.0.2.10,unique-alias-a",
        '999999,missing.example.test,192.0.2.99,ghost-src',
        "{$devB->device_id},gl152-b.example.test,192.0.2.11",
        "{$devA->device_id},gl152-a.example.test,192.0.2.10,gl152-b.example.test",
    ]));
    $upload = new UploadedFile($csvFile, 'import-test.csv', 'text/csv', null, true);
    $impReq = Request::create('/plugin/graylog/identity/import', 'POST', [], [], ['csv_file' => $upload]);
    $impReq->setUserResolver(static fn () => $admin);
    $impResp = $idCtrl->importCsv($impReq);
    $mapAfterCsv = DeviceMatcher::parseDeviceMap((string) SettingsStore::get('device_map', '{}'));
    check152(
        ($mapAfterCsv[(string) $devA->device_id] ?? '') === 'unique-alias-a'
            && ! isset($mapAfterCsv['999999'])
            && ! isset($mapAfterCsv[(string) $devB->device_id])
            && str_contains((string) $impResp->getSession()->get('status', ''), 'Skipped 1 unknown device ID'),
        'B5/B4: CSV import accepts valid row, skips unknown ID, ignores 3-col row, and blocks unconfirmed conflict'
    );

    // =========================================================================
    // B6: Timeline from/to + graylog_truncated + DeviceLogService selectedPortId > 300
    // =========================================================================
    $serverTl = new FakeGraylogServer();
    $serverTl->messages = [];
    for ($i = 1; $i <= 105; $i++) {
        $serverTl->messages[] = ['timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', time() - $i), 'source' => 'gl152-a.example.test', 'level' => 3, 'message' => "err {$i}"];
    }
    $serverTl->install();
    $tlSvc = new TimelineService();
    $fromIso = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
    $toIso = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
    $tlRes = $tlSvc->deviceTimeline($devA, Request::create('/tl', 'GET', ['from' => $fromIso, 'to' => $toIso]));
    $tlSearchReq = $serverTl->requests[0]['data'] ?? [];
    check152(
        ($tlSearchReq['timerange']['type'] ?? '') === 'absolute'
            && ($tlRes['graylog_truncated'] ?? false) === true,
        'B6: Timeline uses absolute from/to timerange and flags graylog_truncated when 100 messages returned'
    );

    $extraPortId = 0;
    for ($pi = 1; $pi <= 305; $pi++) {
        $pid = DB::table('ports')->insertGetId([
            'device_id' => $devA->device_id,
            'ifIndex' => $pi,
            'ifName' => "GigabitEthernet1/0/{$pi}",
            'ifDescr' => "GigabitEthernet1/0/{$pi}",
            'ifOperStatus' => 'up',
            'deleted' => 0,
        ]);
        if ($pi === 305) {
            $extraPortId = (int) $pid;
        }
    }
    $tabPayload = (new DeviceLogService())->deviceTabPayload($devA, Request::create('/tab', 'GET', ['port_id' => $extraPortId]));
    $portIdsInPayload = array_column($tabPayload['devicePorts'] ?? [], 'port_id');
    check152(in_array($extraPortId, $portIdsInPayload, true), 'B6: Device tab always includes linked port_id even beyond 300 ports');

    // =========================================================================
    // B7: EventNormalizer interface extraction & false-positive fixes
    // =========================================================================
    $ifCases = [
        ['Interface Ethernet1, changed state to down', 'Ethernet1'],
        ['Interface Port-channel10, changed state to down', 'Port-channel10'],
        ['Interface Vlan100, changed state to up', 'Vlan100'],
        ['TwentyFiveGigE1/0/5 down', 'TwentyFiveGigE1/0/5'],
        ['HundredGigE1/0/49 link down', 'HundredGigE1/0/49'],
        ['Interface TenGigE0/0/0/1 down', 'TenGigE0/0/0/1'],
        ['port 1/24 link down', '1/24'],
        ['2027/01/24 backup completed', null],
        ['ether5 link down', 'ether5'],
        ['interface bridge1 link down', 'bridge1'],
    ];
    foreach ($ifCases as [$msg, $expected]) {
        $got = EventNormalizer::extractInterface($msg);
        check152($got === $expected, "B7 interface: \"{$msg}\" => ".($expected ?? 'null').' (got '.($got ?? 'null').')');
    }
    check152(EventNormalizer::classify('tunnel interface up, no error') === null, 'B7 classify: "tunnel interface up, no error" => null');
    check152(EventNormalizer::classify('bgp session established after idle') === null, 'B7 classify: "bgp session established after idle" => null');
    check152(EventNormalizer::classify('login failure for user root from 192.0.2.9 via ssh') === 'security.auth.failure', 'B7 classify: MikroTik login failure => security.auth.failure');

    // =========================================================================
    // B8: Password & secret redaction improvements
    // =========================================================================
    $redactionCases = [
        ['radius-server key 7 110A1234', '110A1234'],
        ['tacacs key fooSecret99', 'fooSecret99'],
        ['key-string 7 0822ABCD', '0822ABCD'],
        ['pre-shared-key abcSecret88', 'abcSecret88'],
        ['user bob pass hunter2', 'hunter2'],
        ['community string public', 'public'],
    ];
    foreach ($redactionCases as [$input, $secret]) {
        $out = AiEvidenceService::redactSensitiveText($input);
        check152(! str_contains($out, $secret), "B8 redact: hides \"{$secret}\" in \"{$input}\" (got \"{$out}\")");
    }
    $nested = AiEvidenceService::redactFields([
        'nested' => ['auth' => '{"password":"two words"}'],
        'compass' => 'north',
        'bypass_reason' => 'maintenance',
        'passive' => 'yes',
    ]);
    check152(
        ! str_contains((string) ($nested['nested']['auth'] ?? ''), 'two words')
            && ($nested['compass'] ?? '') === 'north'
            && ($nested['bypass_reason'] ?? '') === 'maintenance'
            && ($nested['passive'] ?? '') === 'yes',
        'B8 redactFields: hides nested JSON secrets and keeps compass/bypass_reason/passive intact'
    );
    check152(AiEvidenceService::redactSensitiveText('Password required for user bob') === 'Password required for user bob', 'B8 redact: keeps "Password required for user bob" readable');
    check152(AiEvidenceService::redactSensitiveText('token expired') === 'token expired', 'B8 redact: keeps "token expired" readable');

    // =========================================================================
    // B9: Low fixes
    // =========================================================================
    check152(str_contains(EventNormalizer::syslogRemediationHint('aos8'), 'syslog.example.test 1514'), 'B9.1: syslogRemediationHint uses configured syslog_host and syslog_port');

    $infoHash = PatternAnalyzer::hash(PatternAnalyzer::fingerprint('periodic sync ok'));
    $infoMulti = PatternAnalyzer::analyze([
        ['source' => 'sw1', 'level' => 6, 'timestamp' => '2027-01-01T10:00:00Z', 'message' => 'periodic sync ok'],
        ['source' => 'sw2', 'level' => 6, 'timestamp' => '2027-01-01T10:00:01Z', 'message' => 'periodic sync ok'],
    ], [$infoHash => 2]);
    check152($infoMulti === [], 'B9.2: PatternAnalyzer does not mark harmless info messages as Multi-device anomaly');

    check152(! method_exists(GraylogDeviceController::class, 'logEvent'), 'B9.3: unused GraylogDeviceController::logEvent() removed');

    $numDedup = $tmpDir.'/num-dedup.json';
    file_put_contents($numDedup, (string) json_encode(['123456' => time()]));
    $loadedDedup = EventIngestionService::loadDedupMap($numDedup);
    check152(isset($loadedDedup['123456']) && EventIngestionService::isDuplicate('123456', $loadedDedup), 'B9.4: loadDedupMap casts numeric event IDs to string');

    // B9.5: different --range skips silence check instead of wiping learning
    $app['config']->set('graylog_plugin.silence_events', true);
    $silPath = $tmpDir.'/b9-silence.json';
    $t0 = time() - 1000;
    LogSilenceMonitor::saveState([
        'version' => LogSilenceMonitor::STATE_VERSION,
        'config_fingerprint' => 'fp-3600',
        'range_seconds' => 3600,
        'last_sync_at' => $t0,
        'flood_active' => false,
        'flood_pending' => null,
        'devices' => ['1' => ['first_seen' => $t0 - 300000, 'last_active' => $t0, 'active_runs' => 20, 'quiet_seconds' => 0, 'recent_gaps' => [], 'silent' => false, 'silent_since' => null, 'candidates_hash' => 'h1', 'pending' => null]],
    ], $silPath);
    $serverB9 = new FakeGraylogServer();
    $serverB9->sources = ['gl152-a.example.test' => 5, 'gl152-b.example.test' => 5];
    $serverB9->install();
    $resDiffRange = $fleet->syncSourceInventory(86400, 5000, $tmpDir.'/b9-inv.json', $tmpDir.'/b9-base.json', time(), $silPath, false);
    $stateAfter = LogSilenceMonitor::loadState($silPath);
    check152(
        ! empty($resDiffRange['silence']['skipped'])
            && str_contains((string) ($resDiffRange['silence']['warning'] ?? ''), '--reset-silence')
            && (int) ($stateAfter['devices']['1']['active_runs'] ?? 0) === 20,
        'B9.5: sync with different --range skips silence check and preserves learning state'
    );

    echo "\nSUMMARY: {$passed} passed, 0 failed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n".$e->getTraceAsString()."\n");
    $exitCode = 1;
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

exit($exitCode);
