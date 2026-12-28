<?php

declare(strict_types=1);

/**
 * Regression test suite for v1.3.1 bug fixes.
 *
 * Exercises real controllers, services, GraylogClient (with Laravel Http::fake()),
 * and LibreNMS models inside a rolled-back DB transaction.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.3.1 Laravel/LibreNMS regression tests.\n";
    exit(0);
}

require_once $lnmsAutoload;

// Load plugin classes directly (do not require plugin installation in /opt/librenms)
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
    'src/Services/DeviceLogService.php',
    'src/Services/TimelineService.php',
    'src/Services/FleetAuditService.php',
    'src/Services/FleetExplorerService.php',
    'src/Services/GraylogDataService.php',
    'src/Services/PluginBridge.php',
    'src/Tabs/GraylogTab.php',
    'src/Http/Controllers/GraylogOverviewController.php',
    'src/Http/Controllers/GraylogDeviceController.php',
    'src/Http/Controllers/GraylogSettingsController.php',
    'src/Http/Controllers/GraylogIdentityController.php',
    'src/Http/Controllers/GraylogMcpController.php',
] as $relFile) {
    require_once __DIR__.'/../'.$relFile;
}

$app = require $lnmsBootstrap;
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

// Load plugin default config into Laravel config repository
$pluginConfig = require __DIR__.'/../config/graylog_plugin.php';
$app['config']->set('graylog_plugin', $pluginConfig);
$app['view']->addNamespace('graylog_plugin', __DIR__.'/../resources/views');
if ($app['router']->getRoutes() instanceof \Illuminate\Routing\CompiledRouteCollection) {
    $app['router']->setRoutes(new \Illuminate\Routing\RouteCollection());
}
require __DIR__.'/../routes/web.php';
$app['router']->getRoutes()->refreshNameLookups();
$app['url']->setRoutes($app['router']->getRoutes());

use App\Models\Device;
use App\Models\Location;
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogDeviceController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogIdentityController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogMcpController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogOverviewController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogSettingsController;
use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PatternAnalyzer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Symfony\Component\HttpKernel\Exception\HttpException;

$passed = 0;
function regCheck(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        throw new \RuntimeException("FAIL: {$label}");
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function makeTestUser(string $suffix, string $role): User
{
    $user = new User();
    $user->auth_type = 'mysql';
    $user->username = 'gl_reg_'.$suffix.'_'.bin2hex(random_bytes(3));
    $user->email = $user->username.'@example.test';
    $user->password = password_hash('UnusedTestPass!1', PASSWORD_BCRYPT);
    $user->save();
    if ($role !== '') {
        $user->assignRole($role);
    }

    return $user->fresh();
}

function ensurePluginRowEnabled(): void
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
    // Clear PluginManager cached state if bound
    if (app()->bound(PluginManagerInterface::class)) {
        $pm = app()->make(PluginManagerInterface::class);
        if (method_exists($pm, 'cleanup')) {
            $pm->cleanup();
        }
    }
}

$tmpDir131 = sys_get_temp_dir().'/librenms-graylog-test-131-'.bin2hex(random_bytes(4));
$tmpStorage131 = $tmpDir131.'/storage';
@mkdir($tmpStorage131.'/app/graylog-plugin', 0775, true);
@mkdir($tmpStorage131.'/framework/views', 0775, true);
@mkdir($tmpStorage131.'/framework/cache', 0775, true);
@mkdir($tmpStorage131.'/logs', 0775, true);
$origStoragePath131 = $app->storagePath();
$app->useStoragePath($tmpStorage131);

$exitCode131 = 0;
DB::beginTransaction();
try {
    ensurePluginRowEnabled();
    $admin = makeTestUser('admin', 'admin');
    $restricted = makeTestUser('user', 'user');

    // =========================================================================
    // TASK 1: GraylogOverviewController::addStreamRule()
    // =========================================================================
    SettingsStore::save([
        'url' => 'https://graylog.example.test:9000',
        'token' => 'test-secret-token',
        'access_mode' => SettingsStore::MODE_READ_WRITE,
        'verify_ssl' => true,
        'source_field' => 'source',
    ]);

    $captured = [];
    Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$captured) {
        $captured[] = [
            'method' => $req->method(),
            'url' => $req->url(),
            'data' => $req->data(),
        ];

        return Http::response(['streamrule_id' => 'rule-abc-123'], 201);
    });

    $ovController = new GraylogOverviewController();

    // 1a. Valid admin request in read_write mode -> POST /api/streams/{id}/rules with type 1
    $reqOk = Request::create('/plugin/graylog/streams/rule', 'POST', [
        'stream_id' => '65a1b2c3d4e5f60718293a4b',
        'field' => 'source',
        'value' => 'ro-core-01.corp.local',
    ]);
    $reqOk->setUserResolver(static fn () => $admin);
    $resOk = $ovController->addStreamRule($reqOk);
    $bodyOk = $resOk->getData(true);
    regCheck($resOk->getStatusCode() === 200 && ($bodyOk['ok'] ?? false) === true && ($bodyOk['rule_id'] ?? '') === 'rule-abc-123', 'Task 1: admin addStreamRule succeeds with faked HTTP 201');
    regCheck(
        count($captured) === 1
            && $captured[0]['method'] === 'POST'
            && str_ends_with($captured[0]['url'], '/api/streams/65a1b2c3d4e5f60718293a4b/rules')
            && ($captured[0]['data']['type'] ?? null) === 1
            && ($captured[0]['data']['field'] ?? '') === 'source'
            && ($captured[0]['data']['value'] ?? '') === 'ro-core-01.corp.local'
            && ($captured[0]['data']['description'] ?? '') === 'Added via LibreNMS Graylog Overview',
        'Task 1: addStreamRule sends POST /api/streams/{id}/rules with type=1 and expected payload'
    );

    // 1b. Invalid stream_id returns 422
    $reqBadId = Request::create('/plugin/graylog/streams/rule', 'POST', [
        'stream_id' => 'bad/id',
        'field' => 'source',
        'value' => 'ro-core-01',
    ]);
    $reqBadId->setUserResolver(static fn () => $admin);
    $resBadId = $ovController->addStreamRule($reqBadId);
    regCheck($resBadId->getStatusCode() === 422, 'Task 1: invalid stream_id returns 422');

    // 1c. Overlong value (>255 chars) returns 422
    $reqLongVal = Request::create('/plugin/graylog/streams/rule', 'POST', [
        'stream_id' => '65a1b2c3d4e5f60718293a4b',
        'field' => 'source',
        'value' => str_repeat('a', 256),
    ]);
    $reqLongVal->setUserResolver(static fn () => $admin);
    $resLongVal = $ovController->addStreamRule($reqLongVal);
    regCheck($resLongVal->getStatusCode() === 422, 'Task 1: value > 255 chars returns 422');

    // 1d. Non-admin returns 403
    $nonAdminStatus = 0;
    try {
        $reqNonAdmin = Request::create('/plugin/graylog/streams/rule', 'POST', [
            'stream_id' => '65a1b2c3d4e5f60718293a4b',
            'field' => 'source',
            'value' => 'ro-core-01',
        ]);
        $reqNonAdmin->setUserResolver(static fn () => $restricted);
        $nonAdminStatus = $ovController->addStreamRule($reqNonAdmin)->getStatusCode();
    } catch (HttpException $e) {
        $nonAdminStatus = $e->getStatusCode();
    }
    regCheck($nonAdminStatus === 403, 'Task 1: non-admin user returns 403');

    // 1e. Read-only mode returns 403
    SettingsStore::save(['access_mode' => SettingsStore::MODE_READ_ONLY]);
    $reqRo = Request::create('/plugin/graylog/streams/rule', 'POST', [
        'stream_id' => '65a1b2c3d4e5f60718293a4b',
        'field' => 'source',
        'value' => 'ro-core-01',
    ]);
    $reqRo->setUserResolver(static fn () => $admin);
    $resRo = $ovController->addStreamRule($reqRo);
    regCheck($resRo->getStatusCode() === 403, 'Task 1: read-only mode returns 403');

    // =========================================================================
    // TASK 2: Ambiguous device names -> mapping_ambiguous (not silent)
    // =========================================================================
    $ambigLocName = 'GlRegAmbigSite_'.bin2hex(random_bytes(3));
    $ambigLocId = DB::table('locations')->insertGetId(['location' => $ambigLocName, 'timestamp' => gmdate('Y-m-d H:i:s')]);

    $devA = new Device();
    $devA->hostname = 'core1';
    $devA->sysName = 'core1';
    $devA->ip = '10.254.250.1';
    $devA->status = 1;
    $devA->status_reason = '';
    $devA->disabled = 0;
    $devA->os = 'ios';
    $devA->location_id = $ambigLocId;
    $devA->save();

    $devB = new Device();
    $devB->hostname = 'branch-b-reg.example.test';
    $devB->sysName = 'core1';
    $devB->ip = '10.254.250.2';
    $devB->status = 1;
    $devB->status_reason = '';
    $devB->disabled = 0;
    $devB->os = 'ios';
    $devB->location_id = $ambigLocId;
    $devB->save();

    SettingsStore::save([
        'url' => 'https://graylog.example.test:9000',
        'token' => 'test-secret-token',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'verify_ssl' => true,
        'source_field' => 'source',
        'match_any_address' => false,
        'default_streams' => '',
        'device_map' => '{}',
        'cache_ttl' => 0,
    ]);

    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (\Illuminate\Http\Client\Request $req) {
        $url = $req->url();
        if (str_contains($url, '/api/search/aggregate')) {
            $q = (string) ($req->data()['query'] ?? '');
            if ($q === '*') {
                return Http::response([
                    'schema' => [
                        ['column_type' => 'grouping', 'field' => 'source'],
                        ['column_type' => 'metric', 'name' => 'count'],
                    ],
                    'datarows' => [
                        ['core1', 120],
                    ],
                ], 200);
            }

            return Http::response(['schema' => [], 'datarows' => []], 200);
        }
        if (str_contains($url, '/api/search/messages')) {
            $q = (string) ($req->data()['query'] ?? '');
            if (str_contains($q, '"core1"')) {
                return Http::response([
                    'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                    'datarows' => [['2026-12-28T20:00:00.000Z', 'core1', 6, 'Interface Gi0/1 up']],
                    'metadata' => ['total_results' => 1],
                ], 200);
            }

            return Http::response([
                'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                'datarows' => [],
                'metadata' => ['total_results' => 0],
            ], 200);
        }
        if (str_contains($url, '/api/events/search')) {
            return Http::response(['events' => []], 200);
        }
        if (str_contains($url, '/api/streams')) {
            return Http::response(['streams' => []], 200);
        }
        if (str_contains($url, '/api/system/inputs')) {
            return Http::response(['inputs' => []], 200);
        }

        return Http::response([], 200);
    });

    $dataSvc = new GraylogDataService();

    // Priority check: graylog_unavailable & incomplete_results beat mapping_ambiguous
    $prioUnavail = FleetAuditService::classifyDeviceAuditState(0, ['10.254.250.1'], true, false, ['core1']);
    regCheck($prioUnavail['state'] === GraylogDataService::AUDIT_GRAYLOG_UNAVAILABLE, 'Task 2: graylog_unavailable takes priority over mapping_ambiguous');
    $prioIncomp = FleetAuditService::classifyDeviceAuditState(0, ['10.254.250.1'], false, true, ['core1']);
    regCheck($prioIncomp['state'] === GraylogDataService::AUDIT_INCOMPLETE_RESULTS, 'Task 2: incomplete_results takes priority over mapping_ambiguous');

    // 2a. Without device_map: core1 is suppressed; A & B are mapping_ambiguous, NOT silent, NOT reachable_silent
    $ovNoMap = $dataSvc->fleetOverview($admin, 3600, true);
    $silentIds = array_map(static fn (array $x): int => (int) $x['device']->device_id, $ovNoMap['silentDevices']);
    $topIds = array_map(static fn (array $x): int => (int) $x['device']->device_id, $ovNoMap['topDevices']);
    $unknownById = [];
    foreach ($ovNoMap['unknownDevices'] as $u) {
        $unknownById[(int) $u['device']->device_id] = $u;
    }

    regCheck(! in_array((int) $devA->device_id, $topIds, true) && ! in_array((int) $devB->device_id, $topIds, true), 'Task 2: suppression preserved (neither A nor B receives ambiguous core1 logs)');
    regCheck(! in_array((int) $devA->device_id, $silentIds, true), 'Task 2: device A is NOT classified as silent');
    regCheck(
        isset($unknownById[(int) $devA->device_id])
            && ($unknownById[(int) $devA->device_id]['audit_state'] ?? '') === 'mapping_ambiguous'
            && ($unknownById[(int) $devA->device_id]['audit_label'] ?? '') === 'Ambiguous name: mapping needed',
        'Task 2: device A classified as mapping_ambiguous ("Ambiguous name: mapping needed")'
    );
    regCheck(($ovNoMap['compliance']['mapping_unresolved'] ?? 0) >= 2, 'Task 2: ambiguous devices counted under compliance.mapping_unresolved');

    $ambigSiteRow = null;
    foreach ($ovNoMap['locationCoverage'] as $lc) {
        if (($lc['location'] ?? '') === $ambigLocName) {
            $ambigSiteRow = $lc;
            break;
        }
    }
    regCheck($ambigSiteRow !== null && ($ambigSiteRow['reachable_silent'] ?? -1) === 0, 'Task 2: ambiguous devices excluded from locationCoverage.reachable_silent');

    // Device tab search returns 0 rows + suppressed_aliases for device A
    $devAReq = Request::create('/plugin/graylog/device/'.$devA->device_id.'/search', 'GET', ['range' => 3600]);
    $devAReq->setUserResolver(static fn () => $admin);
    $devASearch = $dataSvc->searchForDevice($devA, $devAReq);
    regCheck(
        ($devASearch['ok'] ?? false) === true
            && ($devASearch['rows'] ?? null) === []
            && in_array('core1', $devASearch['suppressed_aliases'] ?? [], true),
        'Task 2: device tab search reports suppressed_aliases when 0 rows returned'
    );

    // 2b. With explicit device_map for device A: A overrides suppression and matches core1; B stays suppressed
    SettingsStore::save(['device_map' => json_encode([(string) $devA->device_id => 'core1'])]);
    $ovWithMap = $dataSvc->fleetOverview($admin, 3600, true);
    $topById = [];
    foreach ($ovWithMap['topDevices'] as $t) {
        $topById[(int) $t['device']->device_id] = $t;
    }
    regCheck(
        isset($topById[(int) $devA->device_id]) && ($topById[(int) $devA->device_id]['messages'] ?? 0) === 120,
        'Task 2: explicit device_map overrides suppression for device A (120 msgs)'
    );
    regCheck(! isset($topById[(int) $devB->device_id]), 'Task 2: device B remains suppressed and does not receive A logs');

    // =========================================================================
    // TASK 3: GraylogDeviceController::export() pagination, window, errors, no histogram
    // =========================================================================
    $expDev = new Device();
    $expDev->hostname = 'export-sw-01.example.test';
    $expDev->sysName = 'export-sw-01';
    $expDev->ip = '10.254.251.10';
    $expDev->status = 1;
    $expDev->status_reason = '';
    $expDev->disabled = 0;
    $expDev->os = 'ios';
    $expDev->save();

    SettingsStore::save([
        'url' => 'https://graylog.example.test:9000',
        'token' => 'test-secret-token',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'verify_ssl' => true,
        'source_field' => 'source',
        'match_any_address' => false,
        'default_streams' => '',
        'device_map' => '{}',
    ]);

    $allFakeRows = [];
    for ($i = 0; $i < 1200; $i++) {
        $allFakeRows[] = [
            gmdate('Y-m-d\TH:i:s.000\Z', 1766900000 - $i),
            'export-sw-01.example.test',
            6,
            sprintf('LOG-SEQ-%04d', $i),
        ];
    }

    $devController = new GraylogDeviceController();
    \Illuminate\Support\Facades\Auth::setUser($admin);

    foreach ([10, 250, 300, 600, 1000] as $maxExpRows) {
        $app['config']->set('graylog_plugin.max_export_rows', $maxExpRows);
        $aggCalls = 0;
        $seenTimeranges = [];

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$aggCalls, &$seenTimeranges, $allFakeRows) {
            $url = $req->url();
            if (str_contains($url, '/api/search/aggregate')) {
                $aggCalls++;

                return Http::response(['schema' => [], 'datarows' => []], 200);
            }
            if (str_contains($url, '/api/search/messages')) {
                $body = $req->data();
                $size = (int) ($body['size'] ?? 50);
                $offset = (int) ($body['from'] ?? 0);
                $seenTimeranges[] = $body['timerange'] ?? [];
                $slice = array_slice($allFakeRows, $offset, $size);

                return Http::response([
                    'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                    'datarows' => $slice,
                    'metadata' => ['total_results' => count($allFakeRows)],
                ], 200);
            }

            return Http::response([], 200);
        });

        $expReq = Request::create('/plugin/graylog/device/'.$expDev->device_id.'/export', 'GET', [
            'format' => 'json',
            'range' => 3600,
        ]);
        $expReq->setUserResolver(static fn () => $admin);
        $expRes = $devController->export($expDev, $expReq, $dataSvc);
        $expJson = $expRes->getData(true);
        $msgs = array_map(static fn (array $r): string => (string) ($r['message'] ?? ''), $expJson['messages'] ?? []);
        $expectedMsgs = array_map(static fn (int $idx): string => sprintf('LOG-SEQ-%04d', $idx), range(0, $maxExpRows - 1));

        regCheck(
            $expRes->getStatusCode() === 200
                && count($msgs) === $maxExpRows
                && count(array_unique($msgs)) === $maxExpRows
                && $msgs === $expectedMsgs,
            "Task 3: export max_export_rows={$maxExpRows} returns {$maxExpRows} unique consecutive rows"
        );
        regCheck($aggCalls === 0, "Task 3: export max_export_rows={$maxExpRows} skips histogram aggregations (0 aggregate calls)");
        regCheck(
            count($seenTimeranges) >= 1
                && ($seenTimeranges[0]['type'] ?? '') === 'absolute'
                && count(array_unique(array_map('json_encode', $seenTimeranges))) === 1,
            "Task 3: export max_export_rows={$maxExpRows} freezes relative range to a single absolute window across all pages"
        );
    }

    // 3b. Failure on page 2 returns an error instead of a partial file
    $app['config']->set('graylog_plugin.max_export_rows', 600);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (\Illuminate\Http\Client\Request $req) use ($allFakeRows) {
        if (str_contains($req->url(), '/api/search/messages')) {
            $body = $req->data();
            $from = (int) ($body['from'] ?? 0);
            if ($from >= 250) {
                return Http::response(['message' => 'Graylog backend timeout'], 502);
            }
            $slice = array_slice($allFakeRows, $from, (int) ($body['size'] ?? 250));

            return Http::response([
                'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                'datarows' => $slice,
                'metadata' => ['total_results' => count($allFakeRows)],
            ], 200);
        }

        return Http::response([], 200);
    });

    $failReq = Request::create('/plugin/graylog/device/'.$expDev->device_id.'/export', 'GET', [
        'format' => 'csv',
        'range' => 3600,
    ]);
    $failReq->setUserResolver(static fn () => $admin);
    $failRes = $devController->export($expDev, $failReq, $dataSvc);
    regCheck(
        $failRes->getStatusCode() >= 400 && $failRes instanceof \Illuminate\Http\JsonResponse && (($failRes->getData(true)['ok'] ?? true) === false),
        'Task 3: failure on page 2 returns error response instead of partial file'
    );

    // =========================================================================
    // TASK 4: Anomaly detection — 4a cap 250, 4b range/scope baseline, 4c LRU 2000 + numeric keys
    // =========================================================================

    // 4a. sanitizeRowsForEvidence() honors 150 rows (cap 250), while AI evidence stays <=30 and MCP <=50
    $manyRows = [];
    for ($i = 0; $i < 260; $i++) {
        $manyRows[] = [
            'timestamp' => '2026-12-28T10:00:00Z',
            'source' => 'sw1',
            'level' => 3,
            'level_name' => 'Error',
            'subsystem' => 'bgp',
            'message' => "BGP error {$i}",
        ];
    }
    regCheck(count(AiEvidenceService::sanitizeRowsForEvidence($manyRows, 150)) === 150, 'Task 4a: sanitizeRowsForEvidence honors limit=150');
    regCheck(count(AiEvidenceService::sanitizeRowsForEvidence($manyRows, 300)) === 250, 'Task 4a: sanitizeRowsForEvidence hard cap is 250');

    // 4c. saveBaseline() keeps 2000 most recently seen patterns and preserves fully numeric hash keys
    $tmpBasePath = sys_get_temp_dir().'/gl-reg-baseline-'.bin2hex(random_bytes(4)).'.json';
    try {
        $bigPatterns = [];
        for ($i = 0; $i < 2050; $i++) {
            $k = $i === 2049 ? '123456789012' : sprintf('p%011x', $i);
            $bigPatterns[$k] = $i + 1;
        }
        regCheck(PatternAnalyzer::saveBaseline($bigPatterns, $tmpBasePath, 3600) === true, 'Task 4c: saveBaseline writes 2050-entry baseline with range');
        $loadedSame = PatternAnalyzer::loadBaseline($tmpBasePath, 3600);
        $loadedDiff = PatternAnalyzer::loadBaseline($tmpBasePath, 86400);
        regCheck(count($loadedSame) === 2000, 'Task 4c: saveBaseline trims to 2000 entries');
        regCheck(! isset($loadedSame['p00000000000']), 'Task 4c: oldest pattern evicted');
        regCheck(isset($loadedSame['123456789012']) && ($loadedSame['123456789012']['count'] ?? null) === 2050, 'Task 4c: newest fully-numeric hash key preserved intact');
        regCheck($loadedDiff === [], 'Task 4b: loadBaseline returns [] when stored range does not match requested range');
    } finally {
        @unlink($tmpBasePath);
    }

    // 4b. End-to-end: global fleet matching range uses baseline; different range, restricted user, single-device AI & MCP do NOT
    $defaultBasePath = PatternAnalyzer::defaultBaselinePath();
    $origBaseContent = is_file($defaultBasePath) ? file_get_contents($defaultBasePath) : null;
    try {
        $knownMsg = 'OSPF neighbor 10.1.1.1 down on interface Gi0/1';
        $knownHash = PatternAnalyzer::hash(PatternAnalyzer::fingerprint($knownMsg));
        PatternAnalyzer::saveBaseline([$knownHash => 1], null, 3600);

        $anomRows = [];
        for ($i = 0; $i < 4; $i++) {
            $anomRows[] = ['2026-12-28T20:00:0'.$i.'.000Z', 'export-sw-01.example.test', 3, $knownMsg];
        }
        $newMsg = 'BRAND NEW hardware thermal fault sensor 7';
        for ($i = 0; $i < 3; $i++) {
            $anomRows[] = ['2026-12-28T20:01:0'.$i.'.000Z', 'export-sw-01.example.test', 3, $newMsg];
        }

        // Grant restricted user access to $expDev via static DeviceGroup so restricted fleetOverview queries Graylog
        $grp4 = new \App\Models\DeviceGroup();
        $grp4->name = 'gl_reg_t4_'.bin2hex(random_bytes(3));
        $grp4->type = 'static';
        $grp4->save();
        DB::table('device_group_device')->insert(['device_group_id' => $grp4->id, 'device_id' => $expDev->device_id]);
        DB::table('devices_group_perms')->insert(['user_id' => $restricted->user_id, 'device_group_id' => $grp4->id]);
        \App\Facades\Permissions::invalidateCache();

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (\Illuminate\Http\Client\Request $req) use ($anomRows) {
            $url = $req->url();
            if (str_contains($url, '/api/search/aggregate')) {
                return Http::response([
                    'schema' => [['column_type' => 'grouping', 'field' => 'source'], ['column_type' => 'metric', 'name' => 'count']],
                    'datarows' => [['export-sw-01.example.test', 7]],
                ], 200);
            }
            if (str_contains($url, '/api/search/messages')) {
                return Http::response([
                    'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                    'datarows' => $anomRows,
                    'metadata' => ['total_results' => count($anomRows)],
                ], 200);
            }
            if (str_contains($url, '/api/events/search')) {
                return Http::response(['events' => []], 200);
            }
            if (str_contains($url, '/api/streams')) {
                return Http::response(['streams' => []], 200);
            }
            if (str_contains($url, '/api/system/inputs')) {
                return Http::response(['inputs' => []], 200);
            }

            return Http::response([], 200);
        });

        // Global fleet + matching range (3600): baseline IS applied (is_new=true or change_pct!==null)
        $ovGlobalSame = $dataSvc->fleetOverview($admin, 3600, true);
        $hasBaselineSignals = false;
        foreach ($ovGlobalSame['anomalies'] as $a) {
            if (! empty($a['is_new']) || ($a['change_pct'] ?? null) !== null) {
                $hasBaselineSignals = true;
                break;
            }
        }
        regCheck($hasBaselineSignals, 'Task 4b: global fleet with matching range (3600) applies baseline');

        // Global fleet + different range (86400): baseline NOT applied
        $ovGlobalDiff = $dataSvc->fleetOverview($admin, 86400, true);
        $diffHasBaseline = false;
        foreach ($ovGlobalDiff['anomalies'] as $a) {
            if (! empty($a['is_new']) || ($a['change_pct'] ?? null) !== null) {
                $diffHasBaseline = true;
            }
        }
        regCheck(! $diffHasBaseline, 'Task 4b: global fleet with different range (86400) uses empty baseline (no First seen / +X%)');

        // Restricted user + same range (3600): baseline NOT applied
        $ovRestr = $dataSvc->fleetOverview($restricted, 3600, true);
        $restrHasBaseline = false;
        foreach ($ovRestr['anomalies'] as $a) {
            if (! empty($a['is_new']) || ($a['change_pct'] ?? null) !== null) {
                $restrHasBaseline = true;
            }
        }
        regCheck(! $restrHasBaseline, 'Task 4b: restricted user fleet overview uses empty baseline');

        // Single-device AI evidence bundle: baseline NOT applied
        $aiSvc = new AiEvidenceService($dataSvc);
        $bundle = $aiSvc->buildDeviceEvidenceBundle($expDev, 3600);
        $aiHasBaseline = false;
        foreach ($bundle['anomalies'] as $a) {
            if (! empty($a['is_new']) || ($a['change_pct'] ?? null) !== null) {
                $aiHasBaseline = true;
            }
        }
        regCheck(! $aiHasBaseline && count($bundle['sample_logs']) <= 30, 'Task 4b: AiEvidenceService single-device bundle uses empty baseline and <=30 sample logs');

        // MCP get_log_patterns: baseline NOT applied
        \Illuminate\Support\Facades\Auth::setUser($admin);
        $mcpCtrl = new GraylogMcpController();
        $mcpReq = Request::create('/plugin/graylog/mcp/call', 'POST', [
            'tool' => 'get_log_patterns',
            'arguments' => ['device_id' => $expDev->device_id, 'range' => 3600],
        ]);
        $mcpReq->setUserResolver(static fn () => $admin);
        $mcpRes = $mcpCtrl->call($mcpReq, $dataSvc, new \LibreNMS\Plugins\Graylog\Services\GraylogClient());
        $mcpBody = $mcpRes->getData(true);
        $mcpHasBaseline = false;
        foreach ($mcpBody['patterns'] ?? [] as $a) {
            if (! empty($a['is_new']) || ($a['change_pct'] ?? null) !== null) {
                $mcpHasBaseline = true;
            }
        }
        regCheck(! $mcpHasBaseline, 'Task 4b: MCP get_log_patterns uses empty baseline');
    } finally {
        if ($origBaseContent === null) {
            @unlink($defaultBasePath);
        } else {
            @file_put_contents($defaultBasePath, $origBaseContent);
        }
    }

    // =========================================================================
    // TASK 5: GraylogSettingsController::save() refuses token reuse on origin change
    // =========================================================================
    $settingsCtrl = new GraylogSettingsController();
    $makeSettingsReq = static function (array $overrides) use ($admin): Request {
        $req = Request::create('/plugin/graylog/settings', 'POST', array_merge([
            'url' => 'https://graylog-a.example.test:9000',
            'public_url' => '',
            'token' => '',
            'access_mode' => 'read_only',
            'verify_ssl' => '1',
            'timeout' => 10,
            'cache_ttl' => 30,
            'default_range' => 3600,
            'default_limit' => 50,
            'source_field' => 'source',
            'default_streams' => '',
            'device_map' => '{}',
            'show_builtin_filters' => '1',
        ], $overrides));
        $req->setUserResolver(static fn () => $admin);
        $req->setLaravelSession(app('session.store'));

        return $req;
    };

    $resetBaseSettings = static function (): void {
        app('session.store')->flush();
        SettingsStore::save([
            'url' => 'https://graylog-a.example.test:9000',
            'token' => 'orig-secret-token',
            'access_mode' => 'read_only',
            'verify_ssl' => true,
        ]);
    };

    // 5a. Changed host without new token -> rejected, nothing saved
    $resetBaseSettings();
    $resHost = $settingsCtrl->save($makeSettingsReq(['url' => 'https://evil.example.test:9000']));
    $errsHost = $resHost->getSession()?->get('errors');
    regCheck($errsHost !== null && $errsHost->has('token'), 'Task 5: changed host without new token returns token validation error');
    regCheck(SettingsStore::all(true)['url'] === 'https://graylog-a.example.test:9000', 'Task 5: changed host saves nothing');

    // 5b. Changed port without new token -> rejected, nothing saved
    $resetBaseSettings();
    $resPort = $settingsCtrl->save($makeSettingsReq(['url' => 'https://graylog-a.example.test:9443']));
    $errsPort = $resPort->getSession()?->get('errors');
    regCheck($errsPort !== null && $errsPort->has('token'), 'Task 5: changed port without new token returns token validation error');
    regCheck(SettingsStore::all(true)['url'] === 'https://graylog-a.example.test:9000', 'Task 5: changed port saves nothing');

    // 5c. https -> http downgrade without new token -> rejected, nothing saved
    $resetBaseSettings();
    $resScheme = $settingsCtrl->save($makeSettingsReq(['url' => 'http://graylog-a.example.test:9000']));
    $errsScheme = $resScheme->getSession()?->get('errors');
    regCheck($errsScheme !== null && $errsScheme->has('token'), 'Task 5: https to http without new token returns token validation error');
    regCheck(SettingsStore::all(true)['url'] === 'https://graylog-a.example.test:9000', 'Task 5: https to http saves nothing');

    // 5d. Unchanged origin (path-only change) -> succeeds and preserves existing token
    $resetBaseSettings();
    $resPath = $settingsCtrl->save($makeSettingsReq(['url' => 'https://graylog-a.example.test:9000/graylog']));
    $errsPath = $resPath->getSession()?->get('errors');
    $afterPath = SettingsStore::all(true);
    regCheck(($errsPath === null || ! $errsPath->any()) && $afterPath['url'] === 'https://graylog-a.example.test:9000/graylog' && $afterPath['token'] === 'orig-secret-token', 'Task 5: unchanged origin (path-only change) succeeds and keeps token');

    // 5e. Changed origin with new token supplied -> succeeds and updates URL + token
    $resetBaseSettings();
    $resNewTok = $settingsCtrl->save($makeSettingsReq(['url' => 'https://graylog-b.example.test:9000', 'token' => 'new-secret-token']));
    $errsNewTok = $resNewTok->getSession()?->get('errors');
    $afterNewTok = SettingsStore::all(true);
    regCheck(($errsNewTok === null || ! $errsNewTok->any()) && $afterNewTok['url'] === 'https://graylog-b.example.test:9000' && $afterNewTok['token'] === 'new-secret-token', 'Task 5: changed origin with new token succeeds');

    // 5f. Changed origin with clear_token=1 -> succeeds, saves URL and clears stored token
    $resetBaseSettings();
    $resClear = $settingsCtrl->save($makeSettingsReq(['url' => 'https://graylog-c.example.test:9000', 'clear_token' => '1']));
    $errsClear = $resClear->getSession()?->get('errors');
    $afterClear = SettingsStore::all(true);
    regCheck(($errsClear === null || ! $errsClear->any()) && $afterClear['url'] === 'https://graylog-c.example.test:9000' && empty($afterClear['has_db_token']), 'Task 5: changed origin with clear_token succeeds and clears token');

    // =========================================================================
    // TASK 6: Duplicate-IP DB failure fails closed + Identity/Device parity
    // =========================================================================
    $fwA = new Device();
    $fwA->hostname = 'fw-t6-a.example.test';
    $fwA->sysName = 'fw-t6-a';
    $fwA->ip = '10.254.252.1';
    $fwA->status = 1;
    $fwA->status_reason = '';
    $fwA->disabled = 0;
    $fwA->os = 'fortigate';
    $fwA->save();

    $fwB = new Device();
    $fwB->hostname = 'fw-t6-b.example.test';
    $fwB->sysName = 'fw-t6-b';
    $fwB->ip = '10.254.252.2';
    $fwB->status = 1;
    $fwB->status_reason = '';
    $fwB->disabled = 0;
    $fwB->os = 'fortigate';
    $fwB->save();

    $portA = DB::table('ports')->insertGetId(['device_id' => $fwA->device_id, 'ifIndex' => 1, 'ifName' => 'port1', 'ifDescr' => 'port1']);
    $portB = DB::table('ports')->insertGetId(['device_id' => $fwB->device_id, 'ifIndex' => 1, 'ifName' => 'port1', 'ifDescr' => 'port1']);
    DB::table('ipv4_addresses')->insert([
        ['ipv4_address' => '192.168.99.1', 'ipv4_prefixlen' => 24, 'port_id' => $portA],
        ['ipv4_address' => '192.168.99.1', 'ipv4_prefixlen' => 24, 'port_id' => $portB],
        ['ipv4_address' => '10.254.252.11', 'ipv4_prefixlen' => 32, 'port_id' => $portA],
    ]);

    SettingsStore::save([
        'url' => 'https://graylog.example.test:9000',
        'token' => 'test-secret-token',
        'match_any_address' => true,
        'device_map' => '{}',
    ]);
    CacheManager::invalidateAll();

    // 6b. Identity page and Device tab both suppress shared interface IP 192.168.99.1 (while keeping unique 10.254.252.11)
    $devTabMatchA = DeviceMatcher::matchDevice($fwA, '{}', true);
    regCheck(
        ! in_array('192.168.99.1', $devTabMatchA['candidates'], true)
            && in_array('192.168.99.1', $devTabMatchA['suppressed_aliases'], true)
            && in_array('10.254.252.11', $devTabMatchA['candidates'], true),
        'Task 6b: device tab suppresses shared interface IP 192.168.99.1 and keeps unique 10.254.252.11'
    );

    $idCtrl = new GraylogIdentityController();
    $idReq = Request::create('/plugin/graylog/identity', 'GET', ['q' => 'fw-t6-a']);
    $idReq->setUserResolver(static fn () => $admin);
    $idView = $idCtrl->index($idReq);
    $idRows = $idView->getData()['rows'] ?? [];
    $idRowA = null;
    foreach ($idRows as $r) {
        if ((int) $r['device']->device_id === (int) $fwA->device_id) {
            $idRowA = $r;
            break;
        }
    }
    regCheck(
        $idRowA !== null
            && ! in_array('192.168.99.1', $idRowA['candidates'], true)
            && in_array('192.168.99.1', $idRowA['suppressed_aliases'], true),
        'Task 6b: Identity page suppresses shared interface IP 192.168.99.1 identically to device tab'
    );

    // 6a. Simulated DB error during bulkExtraIps() makes fleetAmbiguousAliases(true) return null -> zero interface-IP candidates
    $origDb = DB::getFacadeRoot();
    $failingDb = new class ($origDb) {
        public function __construct(private readonly object $inner) {}
        public function table(string $table, ...$args): mixed
        {
            if ($table === 'ipv4_addresses' || $table === 'ipv6_addresses') {
                throw new \RuntimeException('Simulated DB error on '.$table);
            }

            return $this->inner->table($table, ...$args);
        }
        public function __call(string $name, array $args): mixed
        {
            return $this->inner->$name(...$args);
        }
    };
    try {
        CacheManager::invalidateAll();
        DB::swap($failingDb);
        regCheck(DeviceMatcher::bulkExtraIps([(int) $fwA->device_id]) === null, 'Task 6a: bulkExtraIps() returns null on DB error');
        regCheck(DeviceMatcher::fleetAmbiguousAliases(true) === null, 'Task 6a: fleetAmbiguousAliases(true) returns null when bulkExtraIps() fails');
        $failMatchA = DeviceMatcher::matchDevice($fwA, '{}', true);
        regCheck(
            ! in_array('192.168.99.1', $failMatchA['candidates'], true)
                && ! in_array('10.254.252.11', $failMatchA['candidates'], true),
            'Task 6a: simulated DB failure produces zero interface-IP candidates'
        );
    } finally {
        DB::swap($origDb);
        CacheManager::invalidateAll();
    }

    // =========================================================================
    // TASK 7: Regional servers use their own source_field and default_streams
    // =========================================================================
    $regLoc1Id = DB::table('locations')->insertGetId(['location' => 'GlRegEU_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $regLoc2Id = DB::table('locations')->insertGetId(['location' => 'GlRegAPAC_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);

    $regDev1 = new Device();
    $regDev1->hostname = 'eu-sw-01.example.test';
    $regDev1->sysName = 'eu-sw-01';
    $regDev1->ip = '10.254.253.1';
    $regDev1->status = 1;
    $regDev1->status_reason = '';
    $regDev1->disabled = 0;
    $regDev1->os = 'ios';
    $regDev1->location_id = $regLoc1Id;
    $regDev1->save();

    $regDev2 = new Device();
    $regDev2->hostname = 'apac-sw-01.example.test';
    $regDev2->sysName = 'apac-sw-01';
    $regDev2->ip = '10.254.253.2';
    $regDev2->status = 1;
    $regDev2->status_reason = '';
    $regDev2->disabled = 0;
    $regDev2->os = 'ios';
    $regDev2->location_id = $regLoc2Id;
    $regDev2->save();

    SettingsStore::save([
        'url' => 'https://graylog-primary.example.test:9000',
        'token' => 'primary-token',
        'source_field' => 'source',
        'default_streams' => 'primary_stream_1',
        'match_any_address' => false,
        'device_map' => '{}',
    ]);
    $app['config']->set('graylog_plugin.servers', json_encode([
        [
            'id' => 'eu',
            'name' => 'EU Graylog',
            'url' => 'https://gl-eu.example.test:9000',
            'token' => 'eu-token',
            'source_field' => 'gl_host',
            'default_streams' => 'eu_stream_1',
            'location_ids' => [$regLoc1Id],
        ],
        [
            'id' => 'apac',
            'name' => 'APAC Graylog',
            'url' => 'https://gl-apac.example.test:9000',
            'token' => 'apac-token',
            'source_field' => 'device_host',
            'location_ids' => [$regLoc2Id],
        ],
    ]));

    try {
        $regCaptured = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$regCaptured) {
            if (str_contains($req->url(), '/api/search/messages')) {
                $regCaptured[] = ['url' => $req->url(), 'data' => $req->data()];

                return Http::response([
                    'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                    'datarows' => [],
                    'metadata' => ['total_results' => 0],
                ], 200);
            }
            if (str_contains($req->url(), '/api/streams')) {
                return Http::response(['streams' => []], 200);
            }

            return Http::response(['schema' => [], 'datarows' => []], 200);
        });

        // 7a. Regional device with source_field + default_streams
        $tabEu = $dataSvc->deviceTabPayload($regDev1, Request::create('/device/'.$regDev1->device_id.'/graylog7', 'GET'));
        regCheck($tabEu['sourceField'] === 'gl_host' && $tabEu['defaultStreams'] === ['eu_stream_1'], 'Task 7: deviceTabPayload uses regional source_field and default_streams');

        $regCaptured = [];
        $dataSvc->searchForDevice($regDev1, Request::create('/search', 'GET', ['range' => 3600]), false);
        regCheck(
            count($regCaptured) === 1
                && str_starts_with($regCaptured[0]['url'], 'https://gl-eu.example.test:9000/')
                && str_contains((string) ($regCaptured[0]['data']['query'] ?? ''), 'gl_host:')
                && ($regCaptured[0]['data']['streams'] ?? []) === ['eu_stream_1'],
            'Task 7: DeviceLogService search uses regional server source_field and default_streams'
        );

        $regCaptured = [];
        $dataSvc->deviceTimeline($regDev1, Request::create('/timeline', 'GET', ['range' => 3600]));
        regCheck(
            count($regCaptured) === 1
                && str_starts_with($regCaptured[0]['url'], 'https://gl-eu.example.test:9000/')
                && str_contains((string) ($regCaptured[0]['data']['query'] ?? ''), 'gl_host:')
                && ($regCaptured[0]['data']['streams'] ?? []) === ['eu_stream_1'],
            'Task 7: TimelineService uses regional server source_field and default_streams'
        );

        // 7b. Regional device with NO default_streams must NOT send primary_stream_1
        $regCaptured = [];
        $dataSvc->searchForDevice($regDev2, Request::create('/search', 'GET', ['range' => 3600]), false);
        regCheck(
            count($regCaptured) === 1
                && str_starts_with($regCaptured[0]['url'], 'https://gl-apac.example.test:9000/')
                && str_contains((string) ($regCaptured[0]['data']['query'] ?? ''), 'device_host:')
                && ! isset($regCaptured[0]['data']['streams']),
            'Task 7: regional profile without default_streams sends no stream filter (never primary streams)'
        );

        $regCaptured = [];
        $dataSvc->deviceTimeline($regDev2, Request::create('/timeline', 'GET', ['range' => 3600]));
        regCheck(
            count($regCaptured) === 1
                && str_starts_with($regCaptured[0]['url'], 'https://gl-apac.example.test:9000/')
                && str_contains((string) ($regCaptured[0]['data']['query'] ?? ''), 'device_host:')
                && ! isset($regCaptured[0]['data']['streams']),
            'Task 7: TimelineService on regional profile without default_streams sends no stream filter'
        );

        // 7c. Device without regional profile uses primary server settings unchanged
        $regCaptured = [];
        $dataSvc->searchForDevice($expDev, Request::create('/search', 'GET', ['range' => 3600]), false);
        regCheck(
            count($regCaptured) === 1
                && str_starts_with($regCaptured[0]['url'], 'https://graylog-primary.example.test:9000/')
                && str_contains((string) ($regCaptured[0]['data']['query'] ?? ''), 'source:')
                && ($regCaptured[0]['data']['streams'] ?? []) === ['primary_stream_1'],
            'Task 7: device without regional profile keeps primary server source_field and default_streams'
        );
    } finally {
        $app['config']->set('graylog_plugin.servers', '');
    }

    // =========================================================================
    // TASK 8: Small fixes (Timeline severity, "is" redaction, settings Blade default)
    // =========================================================================

    // 8a. TimelineService LibreNMS eventlog severity: 5=danger, 4=warning, 3/other=info
    $nowLocal = date('Y-m-d H:i:s');
    DB::table('eventlog')->insert([
        ['device_id' => $expDev->device_id, 'datetime' => $nowLocal, 'type' => 'system', 'severity' => 5, 'message' => 'T8_SEV_ERROR_5', 'username' => ''],
        ['device_id' => $expDev->device_id, 'datetime' => $nowLocal, 'type' => 'system', 'severity' => 4, 'message' => 'T8_SEV_WARN_4', 'username' => ''],
        ['device_id' => $expDev->device_id, 'datetime' => $nowLocal, 'type' => 'system', 'severity' => 3, 'message' => 'T8_SEV_NOTICE_3', 'username' => ''],
    ]);
    $tl8 = $dataSvc->deviceTimeline($expDev, Request::create('/timeline', 'GET', ['range' => 3600]));
    $sevByMsg = [];
    foreach ($tl8['events'] as $ev) {
        $sevByMsg[(string) ($ev['message'] ?? '')] = (string) ($ev['severity'] ?? '');
    }
    regCheck(($sevByMsg['T8_SEV_ERROR_5'] ?? '') === 'danger', 'Task 8a: LibreNMS eventlog severity 5 maps to danger');
    regCheck(($sevByMsg['T8_SEV_WARN_4'] ?? '') === 'warning', 'Task 8a: LibreNMS eventlog severity 4 maps to warning');
    regCheck(($sevByMsg['T8_SEV_NOTICE_3'] ?? '') === 'info', 'Task 8a: LibreNMS eventlog severity 3 (Notice) maps to info');

    // 8b. Redaction: "password is hunter2", "passphrase is ...", "secret is ..."
    $r8 = AiEvidenceService::redactSensitiveText('User login failed: password is hunter2; passphrase is myPass99; secret is s3cr3tVal');
    regCheck(
        ! str_contains($r8, 'hunter2') && ! str_contains($r8, 'myPass99') && ! str_contains($r8, 's3cr3tVal'),
        'Task 8b: redactSensitiveText strips password/passphrase/secret "is <value>" forms'
    );

    // 8c. settings/index.blade.php match_any_address fallback is false + relay warning present
    $settingsBladeSrc = (string) file_get_contents(__DIR__.'/../resources/views/settings/index.blade.php');
    regCheck(
        str_contains($settingsBladeSrc, "\$settings['match_any_address'] ?? false")
            && ! str_contains($settingsBladeSrc, "\$settings['match_any_address'] ?? true")
            && stripos($settingsBladeSrc, 'relay') !== false,
        'Task 8c: settings view defaults match_any_address to false and warns about syslog relay exposure'
    );
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    $exitCode131 = 1;
} finally {
    $app->useStoragePath($origStoragePath131);
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    if (is_dir($tmpDir131)) {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tmpDir131, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $fileInfo) {
            if ($fileInfo->isDir()) {
                @rmdir($fileInfo->getPathname());
            } else {
                @unlink($fileInfo->getPathname());
            }
        }
        @rmdir($tmpDir131);
    }
}

if ($exitCode131 !== 0) {
    exit($exitCode131);
}

echo "\nAll {$passed} v1.3.1 regression assertions passed.\n";
