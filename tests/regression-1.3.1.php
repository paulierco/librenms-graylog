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
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogOverviewController;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Symfony\Component\HttpKernel\Exception\HttpException;

$passed = 0;
function regCheck(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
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
} catch (\Throwable $e) {
    DB::rollBack();
    fwrite(STDERR, "UNCAUGHT ERROR: ".get_class($e).': '.$e->getMessage()." at {$e->getFile()}:{$e->getLine()}\n");
    exit(1);
} finally {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

echo "\nAll {$passed} v1.3.1 regression assertions passed.\n";
