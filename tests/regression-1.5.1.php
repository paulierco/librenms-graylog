<?php

declare(strict_types=1);

/**
 * Integration test suite for PR A / v1.5.1 (Graylog 7 API contract fixes A1-A7).
 *
 * Exception-safe: all DB changes are wrapped in a transaction and rolled back;
 * all JSON files use isolated temporary paths; uses the strict FakeGraylogServer.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.5.1 Graylog API contract integration tests.\n";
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
    'src/Http/Controllers/GraylogIdentityController.php',
    'src/Http/Controllers/GraylogDeviceController.php',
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogDeviceController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogIdentityController;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogMcpController;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\EventIngestionService;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\FleetExplorerService;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\LogSilenceMonitor;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Services\SourceInventoryStore;
use LibreNMS\Plugins\Graylog\Tests\FakeGraylogServer;

final class Regression151Exception extends RuntimeException
{
}

$passed = 0;
function check151(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        throw new Regression151Exception("FAIL: {$label}");
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function make151User(string $role): User
{
    $u = new User();
    $u->username = 'gl151_'.$role.'_'.bin2hex(random_bytes(3));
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

function enable151Plugin(): void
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

$tmpDir = sys_get_temp_dir().'/librenms-graylog-test-151-'.bin2hex(random_bytes(4));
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
    enable151Plugin();
    $app['config']->set('graylog_plugin.url', 'https://graylog-151.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-151');
    $app['config']->set('graylog_plugin.silence_events', false);
    $app['config']->set('graylog_plugin.servers', '');
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-151.example.test:9000',
        'token' => 'test-token-151',
        'source_field' => 'source',
        'default_streams' => '65a1b2c3d4e5f60718293a4b',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => SettingsStore::MODE_READ_WRITE,
        'cache_ttl' => 0,
    ]);
    CacheManager::invalidateAll();

    $admin = make151User('admin');
    $restricted = make151User('user');

    $locPrimary = DB::table('locations')->insertGetId(['location' => 'Gl151Loc_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $locRegional = DB::table('locations')->insertGetId(['location' => 'Gl151Reg_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);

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

    // Disable any pre-existing devices inside this rolled-back transaction so counts stay deterministic
    DB::table('devices')->update(['disabled' => 1]);

    // =========================================================================
    // A1: POST /api/search/aggregate with group_by[].limit — 100 logging devices
    // =========================================================================
    $server = new FakeGraylogServer();
    $devs100 = [];
    for ($i = 1; $i <= 100; $i++) {
        $host = sprintf('gl151-sw-%03d.example.test', $i);
        $devs100[] = $makeDev($host, "192.0.2.{$i}", $locPrimary, sprintf('gl151-sw-%03d', $i));
        $server->sources[$host] = 10 + $i;
    }
    $server->install();

    $dataSvc = new GraylogDataService();
    $ov100 = $dataSvc->fleetOverview($admin, 3600, true);
    check151(
        ($ov100['totals']['active_logging_devices'] ?? -1) === 100
            && ($ov100['totals']['silent_devices'] ?? -1) === 0
            && ($ov100['auditStatus'] ?? '') === 'ok',
        'A1: live fleetOverview finds 100 logging and 0 silent devices via POST /api/search/aggregate'
    );

    $invPath = $tmpDir.'/inv-v2.json';
    $basePath = $tmpDir.'/base.json';
    $fleet = new FleetAuditService();
    $sync100 = $fleet->syncSourceInventory(3600, 5000, $invPath, $basePath);
    check151(
        ($sync100['ok'] ?? false) === true
            && ($sync100['sources_indexed'] ?? -1) === 100,
        'A1: syncSourceInventory indexes all 100 logging devices via POST /api/search/aggregate'
    );

    // Verify timestamp grouping omits limit
    $glClient = new GraylogClient();
    $tsCountRes = $glClient->countMessages('*', ['type' => 'relative', 'from' => 3600], []);
    check151($tsCountRes['error'] === null && $server->violations === [], 'A1: timestamp grouping omits limit and passes strict contract check');

    // Verify SourceInventoryStore rejects v1 files and accepts v2
    $v1InvPath = $tmpDir.'/inv-v1.json';
    file_put_contents($v1InvPath, (string) json_encode([
        'version' => 1,
        'synced_at' => time(),
        'range' => 3600,
        'source_field' => 'source',
        'sources' => ['gl151-sw-001.example.test' => ['source' => 'gl151-sw-001.example.test', 'count' => 5]],
        'errors' => [],
    ]));
    check151(SourceInventoryStore::read(3600, 900, $v1InvPath) === null, 'A1: SourceInventoryStore ignores older version 1 cache files');
    $v2Read = SourceInventoryStore::read(3600, 900, $invPath);
    check151(is_array($v2Read) && (int) ($v2Read['version'] ?? 0) === 2, 'A1: SourceInventoryStore writes and reads version 2 cache files');

    // Verify LogSilenceMonitor STATE_VERSION is 2 and resets learning on version 1 state
    $t0 = 1767000000;
    $oldSilence = [
        'version' => 1,
        'config_fingerprint' => 'fp1',
        'last_sync_at' => $t0 - 600,
        'devices' => [
            '42' => [
                'first_seen' => $t0 - 400000,
                'last_active' => $t0 - 1000,
                'active_runs' => 50,
                'quiet_seconds' => 1000,
                'candidates_hash' => 'h42',
                'silent' => false,
                'silent_since' => null,
                'recent_gaps' => [],
                'pending' => null,
            ],
        ],
    ];
    $evSilence = LogSilenceMonitor::evaluate(
        $oldSilence,
        [['device_id' => 42, 'active' => false, 'eligible' => true, 'candidates_hash' => 'h42']],
        $t0,
        ['config_fingerprint' => 'fp1', 'range_seconds' => 3600, 'min_hours' => 2]
    );
    check151(
        LogSilenceMonitor::STATE_VERSION === 2
            && (int) ($evSilence['state']['version'] ?? 0) === 2
            && (int) ($evSilence['state']['devices']['42']['active_runs'] ?? -1) === 0,
        'A1: LogSilenceMonitor bumps STATE_VERSION to 2 and resets learning on v1 state'
    );

    // Verify truncated batch marks audit incomplete (and skips silence check in sync)
    $serverBatch = new FakeGraylogServer();
    $serverBatch->customAggregateRows = static function (array $reqData): array {
        $rows = [];
        for ($i = 1; $i <= 500; $i++) {
            $rows[] = ["trunc-src-{$i}.example.test", 1];
        }

        return $rows;
    };
    $serverBatch->install();
    $batchRes = $fleet->aggregateCandidatesInBatches(['gl151-sw-001.example.test'], 3600, 'source', [], 120);
    check151(($batchRes['truncated'] ?? false) === true, 'A1: aggregateCandidatesInBatches marks batch truncated when row count hits limit');

    // Verify FakeGraylogServer enforces 15-group default when limit is omitted
    $strictProbe = new FakeGraylogServer();
    $strictProbe->sources = $server->sources;
    $strictProbe->install();
    $noLimitRes = Http::withBasicAuth('tok', 'token')->post('https://graylog-151.example.test:9000/api/search/aggregate', [
        'query' => '*',
        'timerange' => ['type' => 'relative', 'from' => 3600],
        'group_by' => [['field' => 'source']],
        'metrics' => [['function' => 'count']],
    ]);
    check151(count($noLimitRes->json('datarows') ?? []) === 15, 'A1/A7: FakeGraylogServer caps aggregation at 15 rows when group_by.limit is omitted');

    // Verify FakeGraylogServer catches forbidden legacy requests
    $badCheck = new FakeGraylogServer();
    $badCheck->install();
    Http::get('https://graylog-151.example.test:9000/api/search/aggregate?query=*');
    Http::get('https://graylog-151.example.test:9000/api/system/buffers');
    Http::post('https://graylog-151.example.test:9000/api/system/inputstates/abc123');
    Http::get('https://graylog-151.example.test:9000/api/system/indexer/failures/count');
    check151(count($badCheck->violations) === 4, 'A7: FakeGraylogServer rejects legacy GET aggregate, /system/buffers, POST inputstates, and missing since');

    // =========================================================================
    // A2 & A3: Event device resolution, never event.source, priority mapping
    // =========================================================================
    $devAllowed = $makeDev('gl151-allowed.example.test', '198.51.100.10', $locPrimary, 'gl151-allowed');
    $devOther = $makeDev('gl151-other.example.test', '198.51.100.11', $locPrimary, 'gl151-other');
    $devDupA = $makeDev('dup151.sitea.example.test', '198.51.100.12', $locPrimary, 'dup151');
    $devDupB = $makeDev('dup151.siteb.example.test', '198.51.100.13', $locPrimary, 'dup151');
    CacheManager::invalidateAll();

    DB::table('devices_perms')->insert([
        'user_id' => $restricted->user_id,
        'device_id' => $devAllowed->device_id,
    ]);

    $ingester = new EventIngestionService();
    $dedupPath = $tmpDir.'/events-dedup.json';

    // A2.1 group_by_fields.source
    $rGb = $ingester->ingestSingleEvent(['event' => [
        'id' => 'EV-GB-1',
        'source' => 'graylog-node-01.example.test',
        'message' => 'BGP down',
        'priority' => 4,
        'group_by_fields' => ['source' => 'gl151-allowed.example.test'],
    ]], null, $dedupPath);
    check151(($rGb['device_id'] ?? null) === (int) $devAllowed->device_id, 'A2: resolves device from group_by_fields.source');

    // A3 Priority 4 Critical -> Error + "Critical" + real hostname
    $evGbRow = DB::table('eventlog')->where('message', 'like', '%[EV-GB-1]%')->orWhere('message', 'like', '%[Graylog EV-GB-1]%')->first();
    check151(
        $evGbRow !== null
            && (int) $evGbRow->severity === Severity::Error->value
            && str_contains((string) $evGbRow->message, '[Critical]')
            && str_contains((string) $evGbRow->message, '(gl151-allowed.example.test)'),
        'A3/A2: priority 4 maps to Error with [Critical] label and real device hostname'
    );

    // A2.2 fields.source
    $rFld = $ingester->ingestSingleEvent(['event' => [
        'id' => 'EV-FLD-1',
        'source' => 'graylog-node-01.example.test',
        'message' => 'Link flap',
        'priority' => 3,
        'fields' => ['source' => 'gl151-allowed.example.test'],
    ]], null, $dedupPath);
    $evFldRow = DB::table('eventlog')->where('message', 'like', '%EV-FLD-1%')->first();
    check151(
        ($rFld['device_id'] ?? null) === (int) $devAllowed->device_id
            && $evFldRow !== null
            && (int) $evFldRow->severity === Severity::Error->value
            && str_contains((string) $evFldRow->message, '[High]'),
        'A2/A3: resolves device from fields.source and maps priority 3 to Error [High]'
    );

    // A2.3 webhook backlog with one consistent source
    $rBl1 = $ingester->ingestSingleEvent([
        'event' => ['id' => 'EV-BL-1', 'source' => 'graylog-node-01.example.test', 'message' => 'Storm', 'priority' => 2],
        'backlog' => [
            ['source' => 'gl151-allowed.example.test', 'message' => 'm1'],
            ['source' => 'GL151-ALLOWED.EXAMPLE.TEST', 'message' => 'm2'],
        ],
    ], null, $dedupPath);
    $evBlRow = DB::table('eventlog')->where('message', 'like', '%EV-BL-1%')->first();
    check151(
        ($rBl1['device_id'] ?? null) === (int) $devAllowed->device_id
            && $evBlRow !== null
            && (int) $evBlRow->severity === Severity::Warning->value
            && str_contains((string) $evBlRow->message, '[Medium]'),
        'A2/A3: resolves device from consistent backlog sources and maps priority 2 to Warning [Medium]'
    );

    // A2.4 webhook backlog with two different sources -> no device
    $rBl2 = $ingester->ingestSingleEvent([
        'event' => ['id' => 'EV-BL-2', 'source' => 'gl151-allowed.example.test', 'message' => 'Multi', 'priority' => 1],
        'backlog' => [
            ['source' => 'gl151-allowed.example.test', 'message' => 'm1'],
            ['source' => 'gl151-other.example.test', 'message' => 'm2'],
        ],
    ], null, $dedupPath);
    $evBl2Row = DB::table('eventlog')->where('message', 'like', '%EV-BL-2%')->first();
    check151(
        ($rBl2['device_id'] ?? null) === null
            && $evBl2Row !== null
            && (int) $evBl2Row->severity === Severity::Notice->value
            && str_contains((string) $evBl2Row->message, '[Low]')
            && str_contains((string) $evBl2Row->message, '(Graylog)'),
        'A2/A3: mixed backlog sources link to no device ("Graylog") and priority 1 maps to Notice [Low]'
    );

    // A2.5 shared/ambiguous name -> no device
    $rAmb = $ingester->ingestSingleEvent(['event' => [
        'id' => 'EV-AMB-1',
        'source' => 'graylog-node-01.example.test',
        'message' => 'Shared name',
        'priority' => 0,
        'group_by_fields' => ['source' => 'dup151'],
    ]], null, $dedupPath);
    $evAmbRow = DB::table('eventlog')->where('message', 'like', '%EV-AMB-1%')->first();
    check151(
        ($rAmb['device_id'] ?? null) === null
            && $evAmbRow !== null
            && (int) $evAmbRow->severity === Severity::Info->value
            && str_contains((string) $evAmbRow->message, '[Info]')
            && str_contains((string) $evAmbRow->message, '(Graylog)'),
        'A2/A3: ambiguous shared name links to no device and priority 0 maps to Info [Info]'
    );

    // A2.6 event.source equals LibreNMS hostname with NO other hints -> no device!
    $rEvSrc = $ingester->ingestSingleEvent(['event' => [
        'id' => 'EV-EVSRC-1',
        'source' => 'gl151-allowed.example.test',
        'message' => 'Only event.source',
        'priority' => 7,
    ]], null, $dedupPath);
    $evSrcRow = DB::table('eventlog')->where('message', 'like', '%EV-EVSRC-1%')->first();
    check151(
        ($rEvSrc['device_id'] ?? null) === null
            && $evSrcRow !== null
            && (int) $evSrcRow->severity === Severity::Error->value
            && str_contains((string) $evSrcRow->message, '(Graylog)'),
        'A2/A3: event.source matching a LibreNMS hostname is never trusted; unknown priority >4 maps to Error'
    );

    // A2.7 Restricted user overview sees only events resolving to their authorized devices
    $server->events = [
        ['event' => ['id' => 'OV-ALLOW', 'source' => 'graylog-node-01.example.test', 'message' => 'ok', 'group_by_fields' => ['source' => 'gl151-allowed.example.test']]],
        ['event' => ['id' => 'OV-OTHER', 'source' => 'graylog-node-01.example.test', 'message' => 'deny', 'group_by_fields' => ['source' => 'gl151-other.example.test']]],
        ['event' => ['id' => 'OV-EVSRC', 'source' => 'gl151-allowed.example.test', 'message' => 'spoof']],
        ['event' => ['id' => 'OV-DUP', 'source' => 'graylog-node-01.example.test', 'message' => 'dup', 'fields' => ['source' => 'dup151']]],
    ];
    $server->install();
    $ovRestricted = $dataSvc->fleetOverview($restricted, 3600, true);
    $ovEventIds = array_map(static fn (array $e): string => (string) ($e['event']['id'] ?? ''), $ovRestricted['events'] ?? []);
    check151($ovEventIds === ['OV-ALLOW'], 'A2: restricted user overview shows only events clearly belonging to authorized device');

    // =========================================================================
    // A4: PUT / DELETE /api/cluster/inputstates/{id}
    // =========================================================================
    $server->requests = [];
    $server->inputStateResults = ['node-1' => ['state' => 'RUNNING'], 'node-2' => ['state' => 'RUNNING']];
    $server->install();
    $startOk = $glClient->startInput('inp12345');
    $stopOk = $glClient->stopInput('inp12345');
    $methods = array_column($server->requests, 'method');
    $paths = array_column($server->requests, 'path');
    check151(
        ($startOk['ok'] ?? false) === true
            && ($stopOk['ok'] ?? false) === true
            && $methods[0] === 'PUT'
            && $methods[1] === 'DELETE'
            && $paths[0] === '/api/cluster/inputstates/inp12345'
            && $paths[1] === '/api/cluster/inputstates/inp12345',
        'A4: startInput uses PUT and stopInput uses DELETE on /api/cluster/inputstates/{id}'
    );

    $server->inputStateResults = ['node-1' => ['state' => 'RUNNING'], 'node-2' => null];
    $server->install();
    $startPartial = $glClient->startInput('inp12345');
    check151(
        ($startPartial['ok'] ?? true) === false && str_contains((string) ($startPartial['error'] ?? ''), 'node-2'),
        'A4: partial null node response reports failure naming the failed node'
    );

    // =========================================================================
    // A5: Health checks — since param, POST metrics buffers, null node, 403
    // =========================================================================
    $server->requests = [];
    $server->clusterNodes = [
        'node-1' => ['hostname' => 'graylog-1.example.test', 'version' => '7.0.9', 'is_processing' => true, 'lifecycle' => 'running', 'lb_status' => 'alive'],
        'node-2' => null,
    ];
    $server->indexerFailures = 3;
    $server->install();
    $healthDeg = $glClient->clusterHealth();
    $failReq = null;
    $metricsReq = null;
    foreach ($server->requests as $rq) {
        if ($rq['path'] === '/api/system/indexer/failures/count') {
            $failReq = $rq;
        }
        if ($rq['path'] === '/api/cluster/metrics/multiple') {
            $metricsReq = $rq;
        }
    }
    check151(
        $failReq !== null && str_contains($failReq['query'], 'since=')
            && $metricsReq !== null && $metricsReq['method'] === 'POST'
            && ($healthDeg['nodes_total'] ?? -1) === 2
            && ($healthDeg['nodes_running'] ?? -1) === 1
            && ($healthDeg['nodes'][1]['lifecycle'] ?? '') === 'Not responding'
            && ($healthDeg['buffers']['input_pct'] ?? -1) === 25
            && ($healthDeg['buffers']['process_pct'] ?? -1) === 25
            && ($healthDeg['buffers']['output_pct'] ?? -1) === 13
            && ($healthDeg['indexer']['failures'] ?? -1) === 3
            && ($healthDeg['indexer']['failures_window'] ?? '') === 'last 24 hours'
            && ($healthDeg['journal']['scope'] ?? '') === 'cluster'
            && ($healthDeg['status'] ?? '') === 'degraded',
        'A5: clusterHealth uses since=24h, POST cluster/metrics/multiple, counts null nodes as Not responding, and marks degraded'
    );

    // A5: 403 on optional failures with everything else good -> healthy + exact text
    $serverReader = new FakeGraylogServer();
    $serverReader->forceStatus = ['/api/system/indexer/failures/count' => 403];
    $serverReader->install();
    $healthReader = $glClient->clusterHealth();
    check151(
        ($healthReader['ok'] ?? false) === true
            && ($healthReader['status'] ?? '') === 'healthy'
            && $healthReader['indexer']['failures'] === null
            && ($healthReader['errors']['indexer_failures'] ?? '') === GraylogClient::NO_PERMISSION_MESSAGE
            && count($healthReader['no_permission_reasons'] ?? []) === 1
            && ($healthReader['unavailable_reasons'] ?? []) === [],
        'A5: 403 on indexing failures (optional) keeps status healthy and shows no-permission text'
    );

    // A5: 500 on optional failures -> unknown (non-403 failure)
    $server500 = new FakeGraylogServer();
    $server500->forceStatus = ['/api/system/indexer/failures/count' => 500];
    $server500->install();
    $health500 = $glClient->clusterHealth();
    check151(
        ($health500['ok'] ?? false) === true
            && ($health500['status'] ?? '') === 'unknown'
            && $health500['indexer']['failures'] === null
            && str_contains((string) ($health500['errors']['indexer_failures'] ?? ''), '500'),
        'A5: HTTP 500 on indexing failures sets overall status unknown'
    );

    // A5: missing metrics in HTTP 200 -> unknown (fail-safe)
    $serverUnk = new FakeGraylogServer();
    $serverUnk->forceStatus = ['/api/system/indexer/failures/count' => 403];
    $serverUnk->nodeBuffers = ['node-1' => []];
    $serverUnk->install();
    $healthUnk = $glClient->clusterHealth();
    check151(
        ($healthUnk['ok'] ?? false) === true
            && ($healthUnk['status'] ?? '') === 'unknown'
            && $healthUnk['indexer']['failures'] === null
            && $healthUnk['buffers']['input_pct'] === null
            && ($healthUnk['errors']['indexer_failures'] ?? '') === GraylogClient::NO_PERMISSION_MESSAGE,
        'A5: missing metrics / 403 failures return null (never 0) and overall status unknown'
    );

    // A5: /api/cluster returns 403 -> status unknown, nodes_total null, journal scope single_node
    $serverSingle = new FakeGraylogServer();
    $serverSingle->forceStatus = ['/api/cluster' => 403];
    $serverSingle->install();
    $healthSingle = $glClient->clusterHealth();
    check151(
        array_key_exists('nodes_total', $healthSingle)
            && $healthSingle['nodes_total'] === null
            && ($healthSingle['journal']['scope'] ?? '') === 'single_node'
            && ($healthSingle['status'] ?? '') === 'unknown',
        'A5: 403 on /api/cluster marks nodes_total null, journal scope single_node, and status unknown'
    );

    // =========================================================================
    // A6: Exact counts via count aggregation (Explorer, Identity Test, JSON export)
    // =========================================================================
    $server->messages = [];
    for ($i = 1; $i <= 120; $i++) {
        $server->messages[] = [
            'timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', time() - $i),
            'source' => 'gl151-allowed.example.test',
            'level' => 6,
            'message' => "msg {$i}",
        ];
    }
    $server->forceStatus = [];
    $server->failCountAggregation = false;
    $server->install();

    $explorer = new FleetExplorerService();
    $expRes = $explorer->searchFleet($admin, Request::create('/plugin/graylog/explorer/search', 'GET', ['range' => 3600, 'limit' => 50]));
    check151(
        ($expRes['total'] ?? -1) === 120 && ($expRes['total_exact'] ?? false) === true && count($expRes['rows']) === 50,
        'A6: Explorer returns exact count (120) from count aggregation instead of page row count (50)'
    );

    // Explorer count fails -> shows "50 or more" (never 50)
    $server->failCountAggregation = true;
    $server->install();
    $expFailCount = $explorer->searchFleet($admin, Request::create('/plugin/graylog/explorer/search', 'GET', ['range' => 3600, 'limit' => 50]));
    check151(
        $expFailCount['total'] === null
            && ($expFailCount['total_exact'] ?? true) === false
            && ($expFailCount['total_label'] ?? '') === '50 or more',
        'A6: Explorer shows "50 or more" when count aggregation fails'
    );

    // Identity Test uses regional server + profile default_streams + exact countMessages()
    $app['config']->set('graylog_plugin.servers', json_encode([
        [
            'id' => 'eu-151',
            'name' => 'EU 151',
            'url' => 'https://gl-eu-151.example.test:9000',
            'token' => 'eu-tok-151',
            'source_field' => 'host',
            'default_streams' => '66b1b2c3d4e5f60718293a99',
            'location_ids' => [$locRegional],
        ],
    ]));
    $devReg = $makeDev('gl151-reg.example.test', '198.51.100.55', $locRegional, 'gl151-reg');
    $serverReg = new FakeGraylogServer();
    $serverReg->messages = $server->messages;
    $capturedRegUrls = [];
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (\Illuminate\Http\Client\Request $req) use ($serverReg, &$capturedRegUrls) {
        $capturedRegUrls[] = $req->url();

        return ($serverReg->handler())($req);
    });
    $idCtrl = new GraylogIdentityController();
    $idReq = Request::create('/plugin/graylog/identity/test', 'POST', [
        'device_id' => $devReg->device_id,
        'sources' => 'gl151-reg.example.test',
    ]);
    $idReq->setUserResolver(static fn () => $admin);
    $idResp = $idCtrl->test($idReq, $glClient)->getData(true);
    check151(
        ($idResp['ok'] ?? false) === true
            && ($idResp['count'] ?? -1) === 120
            && ($idResp['count_exact'] ?? false) === true
            && ($idResp['streams'] ?? []) === ['66b1b2c3d4e5f60718293a99']
            && str_contains((string) ($capturedRegUrls[0] ?? ''), 'gl-eu-151.example.test')
            && (($serverReg->requests[0]['data']['streams'] ?? []) === ['66b1b2c3d4e5f60718293a99']),
        'A6: Identity test uses countMessages(), profile default_streams, and device regional ServerRegistry client'
    );

    // JSON export returns exact count (120) without running histogram aggregations
    $server->requests = [];
    $server->failCountAggregation = false;
    $server->install();
    $devCtrl = new GraylogDeviceController();
    $expJsonReq = Request::create('/device/'.$devAllowed->device_id.'/graylog7/export', 'GET', ['format' => 'json', 'range' => 3600]);
    $expJsonReq->setUserResolver(static fn () => $admin);
    \Illuminate\Support\Facades\Auth::setUser($admin);
    $expJsonResp = $devCtrl->export($devAllowed, $expJsonReq, $dataSvc);
    $expJsonBody = $expJsonResp->getData(true);
    $aggGroupsUsed = array_map(static fn (array $r): array => $r['data']['group_by'] ?? [], array_filter($server->requests, static fn (array $r): bool => $r['path'] === '/api/search/aggregate'));
    $hasHistogramGroup = false;
    foreach ($aggGroupsUsed as $gs) {
        if (count($gs) > 1) {
            $hasHistogramGroup = true;
        }
    }
    check151(
        ($expJsonBody['total'] ?? -1) === 120
            && ($expJsonBody['total_exact'] ?? false) === true
            && ! $hasHistogramGroup,
        'A6: JSON export returns exact total (120) via countMessages without running histogram aggregations'
    );

    // MCP getDeviceLastSeen returns null (not 0) when total is unknown
    $serverMcp = new FakeGraylogServer();
    $serverMcp->messages = $server->messages;
    $serverMcp->failAggregates = true;
    $serverMcp->install();
    $mcpCtrl = new GraylogMcpController();
    $mcpReq = Request::create('/plugin/graylog/mcp/call', 'POST', [
        'tool' => 'get_device_last_seen',
        'arguments' => ['device_id' => $devAllowed->device_id, 'range' => 3600],
    ]);
    $mcpReq->setUserResolver(static fn () => $admin);
    $mcpBody = $mcpCtrl->call($mcpReq, $dataSvc, $glClient)->getData(true);
    check151(
        ($mcpBody['ok'] ?? false) === true
            && array_key_exists('total_in_window', $mcpBody)
            && $mcpBody['total_in_window'] === null,
        'MCP: getDeviceLastSeen returns total_in_window=null (not 0) when total is unknown'
    );

    // Ensure zero contract violations on the main server instance across the whole test run
    check151($server->violations === [] && $serverReg->violations === [], 'A7: zero Graylog API contract violations across all PR A integration checks');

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
