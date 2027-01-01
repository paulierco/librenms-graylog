<?php

declare(strict_types=1);

/**
 * Integration test suite for v1.5.0 (PR B: LogSilenceMonitor inside graylog:sync-inventory).
 *
 * Exception-safe: all DB changes are wrapped in a transaction and rolled back;
 * all JSON files (source inventory, baseline, silence state) use temporary paths.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.5.0 LibreNMS log-silence integration tests.\n";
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
    'src/Services/DeviceLogService.php',
    'src/Services/TimelineService.php',
    'src/Services/FleetAuditService.php',
    'src/Services/FleetExplorerService.php',
    'src/Services/GraylogDataService.php',
    'src/Console/SyncInventoryCommand.php',
] as $relFile) {
    require_once __DIR__.'/../'.$relFile;
}

$app = require $lnmsBootstrap;
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$pluginConfig = require __DIR__.'/../config/graylog_plugin.php';
$app['config']->set('graylog_plugin', $pluginConfig);

use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Plugin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\Console\SyncInventoryCommand;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\LogSilenceMonitor;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class Regression150Exception extends RuntimeException
{
}

$passed = 0;
function check150(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        throw new Regression150Exception("FAIL: {$label}");
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function enable150Plugin(): void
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

$tmpDir = sys_get_temp_dir().'/librenms-graylog-test-150-'.bin2hex(random_bytes(4));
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
    enable150Plugin();
    $app['config']->set('graylog_plugin.url', 'https://graylog-150.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-150');
    $app['config']->set('graylog_plugin.silence_events', false);
    $app['config']->set('graylog_plugin.silence_min_hours', 2);
    $app['config']->set('graylog_plugin.servers', '');
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-150.example.test:9000',
        'token' => 'test-token-150',
        'source_field' => 'source',
        'default_streams' => '',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => 'read_only',
    ]);

    // Create isolated test locations: primary + regional (for ServerRegistry test)
    $locPrimary = DB::table('locations')->insertGetId(['location' => 'Gl150Primary_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $locRegional = DB::table('locations')->insertGetId(['location' => 'Gl150Regional_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);
    $app['config']->set('graylog_plugin.servers', json_encode([
        ['id' => 'eu-reg', 'name' => 'EU Regional', 'url' => 'https://gl-eu.example.test:9000', 'token' => 'eu-tok', 'location_ids' => [$locRegional]],
    ]));

    $makeDev = static function (string $host, string $sysName, string $ip, int $status, int $ignore, int $locId): Device {
        $d = new Device();
        $d->hostname = $host;
        $d->sysName = $sysName;
        $d->ip = $ip;
        $d->status = $status;
        $d->status_reason = '';
        $d->ignore = $ignore;
        $d->disabled = 0;
        $d->location_id = $locId;
        $d->save();

        return $d->fresh();
    };

    $devBusy = $makeDev('gl150-busy.example.test', 'gl150-busy', '10.250.1.1', 1, 0, $locPrimary);
    $devDown = $makeDev('gl150-down.example.test', 'gl150-down', '10.250.1.2', 0, 0, $locPrimary);
    $devIgnored = $makeDev('gl150-ignored.example.test', 'gl150-ignored', '10.250.1.3', 1, 1, $locPrimary);
    $devOtherSrv = $makeDev('gl150-regional.example.test', 'gl150-regional', '10.250.1.4', 1, 0, $locRegional);
    $devAmbigA = $makeDev('dup150.sitea.example.test', 'dup150', '10.250.1.5', 1, 0, $locPrimary);
    $devAmbigB = $makeDev('dup150.siteb.example.test', 'dup150', '10.250.1.6', 1, 0, $locPrimary);

    $fakeGraylog = static function (array $activeSources, bool $failGlobal = false): void {
        Http::swap(new \Illuminate\Http\Client\Factory());
        if ($failGlobal) {
            Http::fake(['*' => Http::response(['message' => 'Graylog unavailable'], 503)]);

            return;
        }
        $datarows = [];
        foreach ($activeSources as $src => $cnt) {
            $datarows[] = [$src, $cnt];
        }
        $aggPayload = [
            'schema' => [
                ['name' => 'source', 'field' => 'source', 'type' => 'string'],
                ['name' => 'count', 'function' => 'count', 'type' => 'number'],
            ],
            'datarows' => $datarows,
        ];
        Http::fake([
            '*/api/search/aggregate*' => Http::response($aggPayload, 200),
            '*' => Http::response(['datarows' => [], 'schema' => []], 200),
        ]);
    };

    $storePath = $tmpDir.'/source-inventory.json';
    $baselinePath = $tmpDir.'/pattern-baseline.json';
    $silencePath = $tmpDir.'/log-silence.json';
    $fleet = new FleetAuditService(new GraylogClient());
    $t0 = 1700000000;

    // 1. Feature OFF: no state file created, no events written
    $fakeGraylog(['gl150-busy.example.test' => 50]);
    $resOff = $fleet->syncSourceInventory(3600, 5000, $storePath, $baselinePath, $t0, $silencePath);
    $offEvents = DB::table('eventlog')->where('device_id', $devBusy->device_id)->where('type', 'graylog')->count();
    check150(
        ! is_file($silencePath) && empty($resOff['silence']['enabled']) && $offEvents === 0,
        'PR B (1): feature off creates no state file and writes no events'
    );

    // 2. Turn feature ON; seed learned state for busy, down, ignored, regional, and ambiguous devices
    $app['config']->set('graylog_plugin.silence_events', true);
    $fp = LogSilenceMonitor::configFingerprint('https://graylog-150.example.test:9000', 'source', [], false, 3600);
    $allTestDevs = [$devBusy, $devDown, $devIgnored, $devOtherSrv, $devAmbigA, $devAmbigB];
    $bulk = DeviceMatcher::matchDevicesBulk($allTestDevs, [], false);
    $seedDevices = [];
    foreach ($allTestDevs as $d) {
        $id = (int) $d->device_id;
        $seedDevices[(string) $id] = [
            'first_seen' => $t0,
            'last_active' => $t0 + 72 * 3600,
            'active_runs' => 50,
            'quiet_seconds' => 2 * 3600, // already 2h quiet
            'was_ineligible' => false,
            'recent_gaps' => [],
            'silent' => false,
            'silent_since' => null,
            'candidates_hash' => LogSilenceMonitor::candidatesHash($bulk[$id]['candidates'] ?? []),
            'pending' => null,
        ];
    }
    LogSilenceMonitor::saveState([
        'version' => LogSilenceMonitor::STATE_VERSION,
        'config_fingerprint' => $fp,
        'last_sync_at' => $t0 + 74 * 3600,
        'flood_active' => false,
        'flood_pending' => null,
        'devices' => $seedDevices,
    ], $silencePath);

    // 3. Graylog fails for several hours -> sync returns error and writes ZERO events, state unchanged
    $fakeGraylog([], true);
    $resFail1 = $fleet->syncSourceInventory(3600, 5000, $storePath, $baselinePath, $t0 + 75 * 3600, $silencePath);
    $resFail2 = $fleet->syncSourceInventory(3600, 5000, $storePath, $baselinePath, $t0 + 78 * 3600, $silencePath);
    $evAfterOutage = DB::table('eventlog')->whereIn('device_id', array_map(static fn (Device $d): int => (int) $d->device_id, $allTestDevs))->where('type', 'graylog')->count();
    check150(
        $resFail1['ok'] === false && $resFail2['ok'] === false && $evAfterOutage === 0,
        'PR B (2): Graylog outage for several hours skips silence check and writes 0 events'
    );

    // 4. Sync runs at t0 + 75h with ALL devices silent:
    //    ONLY devBusy is eligible -> 1 Warning Eventlog row for devBusy, 0 for down/ignored/regional/ambiguous!
    $fakeGraylog([]);
    $resSilent = $fleet->syncSourceInventory(3600, 5000, $storePath, $baselinePath, $t0 + 75 * 3600, $silencePath);
    $busySilentRows = DB::table('eventlog')
        ->where('device_id', $devBusy->device_id)
        ->where('type', 'graylog')
        ->where('severity', Severity::Warning->value)
        ->where('message', 'like', 'Stopped sending logs%')
        ->get();
    $otherSilentRows = DB::table('eventlog')
        ->whereIn('device_id', [$devDown->device_id, $devIgnored->device_id, $devOtherSrv->device_id, $devAmbigA->device_id, $devAmbigB->device_id])
        ->where('type', 'graylog')
        ->count();
    check150(
        $resSilent['ok'] === true
            && ($resSilent['silence']['events_written'] ?? 0) === 1
            && ($resSilent['silence']['silent'] ?? 0) === 1
            && count($busySilentRows) === 1
            && $otherSilentRows === 0,
        'PR B (3): sync writes 1 Warning event for eligible silent device and 0 for down, ignored, regional, and ambiguous devices'
    );

    // 5. Verify LibreNMS alert rule builder SQL matches the written Eventlog row!
    $builder = [
        'condition' => 'AND',
        'rules' => [
            ['id' => 'eventlog.type', 'field' => 'eventlog.type', 'type' => 'string', 'input' => 'text', 'operator' => 'equal', 'value' => 'graylog'],
            ['id' => 'eventlog.message', 'field' => 'eventlog.message', 'type' => 'string', 'input' => 'text', 'operator' => 'begins_with', 'value' => 'Stopped sending logs'],
            ['id' => 'eventlog.datetime', 'field' => 'eventlog.datetime', 'type' => 'datetime', 'input' => 'text', 'operator' => 'greater_or_equal', 'value' => '`macros.past_60m`'],
        ],
        'valid' => true,
    ];
    $ruleSql = \LibreNMS\Alerting\QueryBuilderParser::fromJson((string) json_encode($builder))->toSql();
    $ruleMatches = DB::select($ruleSql, [$devBusy->device_id]);
    check150(
        count($ruleMatches) === 1 && str_contains($ruleSql, 'DATE_SUB(NOW(),INTERVAL 60 MINUTE)'),
        'PR B (4): LibreNMS alert rule SQL matches the written silence Eventlog entry for devBusy'
    );

    // 6. Logs return for devBusy -> writes 1 Ok recovery event
    $fakeGraylog(['gl150-busy.example.test' => 25]);
    $resRec = $fleet->syncSourceInventory(3600, 5000, $storePath, $baselinePath, $t0 + 78 * 3600, $silencePath);
    $recRows = DB::table('eventlog')
        ->where('device_id', $devBusy->device_id)
        ->where('type', 'graylog')
        ->where('severity', Severity::Ok->value)
        ->where('message', 'like', 'Sending logs to Graylog again%')
        ->count();
    check150(
        ($resRec['silence']['events_written'] ?? 0) === 1 && ($resRec['silence']['silent'] ?? -1) === 0 && $recRows === 1,
        'PR B (5): recovery writes 1 Ok Eventlog entry and clears silent state'
    );

    // 7. Flood event writes cleanly with device_id = NULL into LibreNMS eventlog table
    $floodSeedDevs = [];
    for ($i = 1; $i <= 5; $i++) {
        $floodSeedDevs[(string) (90000 + $i)] = [
            'first_seen' => $t0,
            'last_active' => $t0 + 72 * 3600,
            'active_runs' => 20,
            'quiet_seconds' => 2 * 3600,
            'was_ineligible' => false,
            'recent_gaps' => [],
            'silent' => false,
            'silent_since' => null,
            'candidates_hash' => "h{$i}",
            'pending' => null,
        ];
    }
    $floodPath = $tmpDir.'/flood-real.json';
    LogSilenceMonitor::saveState([
        'version' => LogSilenceMonitor::STATE_VERSION,
        'config_fingerprint' => $fp,
        'last_sync_at' => $t0 + 74 * 3600,
        'flood_active' => false,
        'flood_pending' => null,
        'devices' => $floodSeedDevs,
    ], $floodPath);
    $floodRes = LogSilenceMonitor::run(
        array_map(static fn (int $i): array => ['device_id' => 90000 + $i, 'active' => false, 'eligible' => true, 'candidates_hash' => "h{$i}"], [1, 2, 3, 4, 5]),
        $t0 + 75 * 3600,
        ['config_fingerprint' => $fp, 'range_seconds' => 3600, 'min_hours' => 2],
        $floodPath
    );
    $floodRowCount = DB::table('eventlog')
        ->whereNull('device_id')
        ->where('type', 'graylog')
        ->where('message', 'Graylog: 5 devices stopped sending logs at the same time. Check the Graylog input.')
        ->count();
    check150(
        $floodRes['events_written'] === 1 && $floodRowCount === 1,
        'PR B (6): flood protection writes 1 Eventlog row with device_id=NULL'
    );

    // 8. SyncInventoryCommand prints silence monitor summary line
    $fakeGraylog(['gl150-busy.example.test' => 10]);
    $syncCmd = new SyncInventoryCommand();
    $syncCmd->setLaravel($app);
    $bufOut = new BufferedOutput();
    $syncExit = $syncCmd->run(new ArrayInput([]), $bufOut);
    $syncOut = $bufOut->fetch();
    check150(
        $syncExit === Command::SUCCESS
            && str_contains($syncOut, 'Log silence monitor: tracked ')
            && str_contains($syncOut, 'learning ')
            && str_contains($syncOut, 'silent ')
            && str_contains($syncOut, 'not monitored ')
            && str_contains($syncOut, 'events written '),
        'PR B (7): graylog:sync-inventory prints tracked/learning/silent/not monitored/events summary line'
    );
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    $exitCode = 1;
} finally {
    DB::rollBack();
    $app->useStoragePath($origStoragePath);
    $app['config']->set('graylog_plugin', $origConfig);
    SettingsStore::clearMemo();
    if (is_dir($tmpDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($tmpDir);
    }
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "\nAll {$passed} v1.5.0 log-silence integration assertions passed.\n";
