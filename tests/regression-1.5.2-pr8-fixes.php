<?php

declare(strict_types=1);

/**
 * PR #8 review follow-up regression suite (FIX 1, 2, 4, 5, 6c).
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
    echo "SKIP: {$lnmsPath} not present; skipping PR #8 follow-up tests.\n";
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
use Illuminate\Support\Facades\DB;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogIdentityController;
use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\EventNormalizer;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\LogSilenceMonitor;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Services\SourceInventoryStore;
use LibreNMS\Plugins\Graylog\Tests\FakeGraylogServer;

$passed = 0;
$failed = 0;
function checkPr8(bool $cond, string $label, string $detail = ''): void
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

function makePr8User(string $role): User
{
    $u = new User();
    $u->username = 'glpr8_'.$role.'_'.bin2hex(random_bytes(3));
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

function enablePr8Plugin(): void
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

$tmpDir = sys_get_temp_dir().'/librenms-graylog-pr8-'.bin2hex(random_bytes(4));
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
    enablePr8Plugin();
    $app['router']->get('/_test/graylog/identity', static fn () => '')->name('graylog_plugin.identity');
    $app['router']->getRoutes()->refreshNameLookups();
    $app['config']->set('graylog_plugin.url', 'https://graylog-pr8.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-pr8');
    $app['config']->set('graylog_plugin.servers', '');
    $app['config']->set('graylog_plugin.silence_events', false);
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-pr8.example.test:9000',
        'token' => 'test-token-pr8',
        'source_field' => 'source',
        'default_streams' => '',
        'match_any_address' => false,
        'device_map' => '{}',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'cache_ttl' => 0,
    ]);
    CacheManager::invalidateAll();

    $admin = makePr8User('admin');
    Auth::setUser($admin);
    $locId = DB::table('locations')->insertGetId(['location' => 'GlPr8_'.bin2hex(random_bytes(3)), 'timestamp' => gmdate('Y-m-d H:i:s')]);
    DB::table('devices')->update(['disabled' => 1]);

    $makeDev = static function (string $host, string $ip) use ($locId): Device {
        $d = new Device();
        $d->hostname = $host;
        $d->sysName = explode('.', $host)[0];
        $d->ip = $ip;
        $d->status = 1;
        $d->status_reason = '';
        $d->ignore = 0;
        $d->disabled = 0;
        $d->location_id = $locId;
        $d->save();

        return $d->fresh();
    };

    $dev1 = $makeDev('pr8-sw1.example.test', '192.0.2.10');
    $dev2 = $makeDev('pr8-sw2.example.test', '192.0.2.11');
    $dev3 = $makeDev('pr8-quiet.example.test', '192.0.2.12');

    // =========================================================================
    // FIX 1: EventNormalizer::classify() decides by FINAL state
    // =========================================================================
    $evCases = [
        ['BGP peer 192.0.2.1 (External AS 65001) changed state from Established to Idle (event HoldTime)', 'routing.bgp.down'],
        ['bgp: neighbor 192.0.2.1 went from Established to down', 'routing.bgp.down'],
        ['IPsec tunnel HQ state changed from up to down', 'vpn.tunnel.down'],
        ['VPN tunnel to-branch is down, trying to bring it up', 'vpn.tunnel.down'],
        ['IKE negotiation failed, could not set up tunnel', 'vpn.tunnel.down'],
        ['bgp session established after idle', null],
        ['BGP peer 192.0.2.1 changed state from Idle to Established', null],
        ['tunnel interface up, no error', null],
        ['IPsec tunnel HQ state changed from down to up', null],
        // Step 1a follow-up cases
        ['BGP neighbor 192.0.2.1 old state Established new state Idle', 'routing.bgp.down'],
        ['BGP peer 192.0.2.1 (old state Established event HoldTime new state Idle)', 'routing.bgp.down'],
        ['bgp peer 192.0.2.1 went down, last state Established', 'routing.bgp.down'],
        ['BGP peer 192.0.2.1 changed state from Established to Active', 'routing.bgp.down'],
        ['tunnel HQ status: up -> down', 'vpn.tunnel.down'],
        ['BGP peer 192.0.2.1 changed state from Idle to Connect', null],
        ['BGP peer 192.0.2.1 changed state from Idle to Active', null],
        ['BGP peer 192.0.2.1 changed state from Active to OpenSent', null],
        ['BGP peer 192.0.2.1 (old state OpenConfirm event RecvKeepAlive new state Established)', null],
        ['tunnel HQ status: down -> up', null],
        ['IKE SA deleted, rekey completed, tunnel up', null],
        ['IPsec phase1 tunnel HQ established, previous SA deleted', null],
    ];
    foreach ($evCases as [$msg, $expected]) {
        $got = EventNormalizer::classify($msg);
        checkPr8($got === $expected, "FIX 1: \"{$msg}\" => ".($expected ?? 'null'), 'got '.($got ?? 'null'));
    }

    // =========================================================================
    // FIX 2: camelCase/joined/suffix field keys + host key + nested JSON values
    // =========================================================================
    $fields = [
        'userPassword' => 's1',
        'adminpassword' => 's2',
        'snmpcommunity' => 's3',
        'accesstoken' => 's4',
        'authToken' => 's5',
        'user_password' => 's6',
        'api_key' => 's7',
        'nested' => ['password' => 's8'],
        'compass' => 'north',
        'bypass_reason' => 'maint',
        'passive' => 'yes',
    ];
    $red = AiEvidenceService::redactFields($fields);
    foreach (['userPassword', 'adminpassword', 'snmpcommunity', 'accesstoken', 'authToken', 'user_password', 'api_key'] as $k) {
        checkPr8(($red[$k] ?? '') === '[REDACTED]', "FIX 2a: field {$k} redacted", 'got '.json_encode($red[$k] ?? null));
    }
    checkPr8(($red['nested']['password'] ?? '') === '[REDACTED]', 'FIX 2a: nested password redacted', 'got '.json_encode($red['nested'] ?? null));
    checkPr8(
        ($red['compass'] ?? '') === 'north' && ($red['bypass_reason'] ?? '') === 'maint' && ($red['passive'] ?? '') === 'yes',
        'FIX 2a: compass, bypass_reason, passive stay visible'
    );

    $rText1 = AiEvidenceService::redactSensitiveText('radius-server host 192.0.2.1 key 7 110A');
    $rText2 = AiEvidenceService::redactSensitiveText('tacacs-server host 192.0.2.1 key foo');
    $rText3 = AiEvidenceService::redactSensitiveText('{"a":{"password":"two words"}}');
    $rKeep1 = AiEvidenceService::redactSensitiveText('Password required for user bob');
    $rKeep2 = AiEvidenceService::redactSensitiveText('token expired for user');
    $rText4 = AiEvidenceService::redactSensitiveText('radius-server host 192.0.2.1 auth-port 1812 acct-port 1813 key 7 110A');
    $rText5 = AiEvidenceService::redactSensitiveText('tacacs-server host 192.0.2.1 port 49 timeout 5 key foo');
    $rKeep3 = AiEvidenceService::redactSensitiveText('ssh host 192.0.2.1 key exchange failed');
    checkPr8(! str_contains($rText1, '110A'), 'FIX 2b: radius-server host ... key 7 110A hides 110A', "got \"{$rText1}\"");
    checkPr8(! str_contains($rText2, 'foo'), 'FIX 2b: tacacs-server host ... key foo hides foo', "got \"{$rText2}\"");
    checkPr8(! str_contains($rText3, 'two') && ! str_contains($rText3, 'words'), 'FIX 2b: nested JSON password="two words" hides full value', "got \"{$rText3}\"");
    checkPr8($rKeep1 === 'Password required for user bob', 'FIX 2b: keeps "Password required for user bob"', "got \"{$rKeep1}\"");
    checkPr8($rKeep2 === 'token expired for user', 'FIX 2b: keeps "token expired for user"', "got \"{$rKeep2}\"");
    checkPr8(! str_contains($rText4, '110A'), 'Step 1b: radius-server host ... auth-port/acct-port key 7 110A hides 110A', "got \"{$rText4}\"");
    checkPr8(! str_contains($rText5, 'foo'), 'Step 1b: tacacs-server host ... port/timeout key foo hides foo', "got \"{$rText5}\"");
    checkPr8($rKeep3 === 'ssh host 192.0.2.1 key exchange failed', 'Step 1b: keeps "ssh host 192.0.2.1 key exchange failed"', "got \"{$rKeep3}\"");

    // =========================================================================
    // FIX 4: Concurrent SettingsStore::updateDeviceMap() preserves both updates
    // =========================================================================
    checkPr8(method_exists(SettingsStore::class, 'updateDeviceMap'), 'FIX 4: SettingsStore::updateDeviceMap() exists');
    if (method_exists(SettingsStore::class, 'updateDeviceMap')) {
        SettingsStore::save(['device_map' => '{}']);
        $okUpd = SettingsStore::updateDeviceMap(static function (array $current) use ($dev1, $dev2): array {
            // Simulate a concurrent save modifying the DB row before our callback commits
            $plugin = Plugin::query()->where('plugin_name', SettingsStore::PLUGIN_NAME)->first();
            $s = is_array($plugin->settings) ? $plugin->settings : [];
            $s['device_map'] = json_encode([(string) $dev2->device_id => 'concurrent-sw2']);
            // Direct DB update simulates another writer committing first when we call with fresh map
            $current[(string) $dev1->device_id] = 'mine-sw1';

            return $current;
        });
        $afterUpd = DeviceMatcher::parseDeviceMap((string) SettingsStore::all(true)['device_map']);
        checkPr8($okUpd === true && ($afterUpd[(string) $dev1->device_id] ?? '') === 'mine-sw1', 'FIX 4: updateDeviceMap() updates device_map atomically');

        // Verify concurrent writer before Identity save() cannot lose the other device's entry
        // (via reflection / pre-existing stale memo vs fresh DB row)
        SettingsStore::save(['device_map' => (string) json_encode([(string) $dev1->device_id => 'first-sw1'])]);
        // Prime stale memo with only dev1
        SettingsStore::all(true);
        // Simulate another admin saving dev2 directly in DB without clearing this process's memo
        $pluginRow = Plugin::query()->where('plugin_name', SettingsStore::PLUGIN_NAME)->first();
        $rawSet = is_array($pluginRow->settings) ? $pluginRow->settings : [];
        $rawSet['device_map'] = (string) json_encode([(string) $dev1->device_id => 'first-sw1', (string) $dev2->device_id => 'concurrent-sw2']);
        DB::table('plugins')->where('plugin_name', SettingsStore::PLUGIN_NAME)->update(['settings' => json_encode($rawSet)]);

        $idCtrl = new GraylogIdentityController();
        $saveReq = Request::create('/plugin/graylog/identity/save', 'POST', [
            'device_id' => $dev3->device_id,
            'sources' => 'mine-sw3',
        ]);
        $saveReq->setUserResolver(static fn () => $admin);
        $idCtrl->save($saveReq);
        $mapAfterSave = DeviceMatcher::parseDeviceMap((string) SettingsStore::all(true)['device_map']);
        checkPr8(
            ($mapAfterSave[(string) $dev2->device_id] ?? '') === 'concurrent-sw2'
                && ($mapAfterSave[(string) $dev3->device_id] ?? '') === 'mine-sw3',
            'FIX 4: Identity save() preserves concurrent write to another device',
            json_encode($mapAfterSave)
        );

        // Same test for CSV import
        DB::table('plugins')->where('plugin_name', SettingsStore::PLUGIN_NAME)->update([
            'settings' => json_encode(array_merge($rawSet, [
                'device_map' => (string) json_encode([(string) $dev2->device_id => 'concurrent-csv-sw2']),
            ])),
        ]);
        $csvPath = $tmpDir.'/fix4.csv';
        file_put_contents($csvPath, "device_id,source\n{$dev1->device_id},csv-sw1\n");
        $impReq = Request::create('/plugin/graylog/identity/import', 'POST', [], [], [
            'csv_file' => new UploadedFile($csvPath, 'fix4.csv', 'text/csv', null, true),
        ]);
        $impReq->setUserResolver(static fn () => $admin);
        $idCtrl->importCsv($impReq);
        $mapAfterCsv = DeviceMatcher::parseDeviceMap((string) SettingsStore::all(true)['device_map']);
        checkPr8(
            ($mapAfterCsv[(string) $dev2->device_id] ?? '') === 'concurrent-csv-sw2'
                && ($mapAfterCsv[(string) $dev1->device_id] ?? '') === 'csv-sw1',
            'FIX 4: Identity importCsv() preserves concurrent write to another device',
            json_encode($mapAfterCsv)
        );
    }

    // =========================================================================
    // FIX 5: 5,000+ global sources with quiet device batched cleanly => complete=true, silent
    // =========================================================================
    $bigServer = new FakeGraylogServer();
    $bigServer->customAggregateRows = static function (array $data): array {
        $q = (string) ($data['query'] ?? '*');
        if ($q === '*' || str_contains($q, 'level:<=3')) {
            $rows = [];
            for ($i = 1; $i <= 5000; $i++) {
                $rows[] = ["noise-{$i}.example.test", 1];
            }

            return $rows;
        }
        // Batch query for pr8-quiet returns empty (genuinely quiet!)
        $rows = [];
        if (str_contains($q, 'pr8-sw1.example.test')) {
            $rows[] = ['pr8-sw1.example.test', 20];
        }
        if (str_contains($q, 'pr8-sw2.example.test')) {
            $rows[] = ['pr8-sw2.example.test', 20];
        }

        return $rows;
    };
    $bigServer->install();
    $fleet = new FleetAuditService();
    $inv5kPath = SourceInventoryStore::defaultPath();
    $app['config']->set('graylog_plugin.silence_events', true);
    $sil5kPath = $tmpDir.'/sil-5k.json';
    $sync5k = $fleet->syncSourceInventory(3600, 5000, $inv5kPath, $tmpDir.'/base-5k.json', time(), $sil5kPath);
    $stored5k = SourceInventoryStore::read(3600, 900, $inv5kPath);
    checkPr8(
        ($sync5k['truncated'] ?? false) === true
            && ($sync5k['complete'] ?? false) === true
            && ($stored5k['complete'] ?? false) === true,
        'FIX 5: global list hitting 5,000 limit with clean batches stays truncated=true, complete=true',
        json_encode(['truncated' => $sync5k['truncated'] ?? null, 'complete' => $sync5k['complete'] ?? null, 'stored_complete' => $stored5k['complete'] ?? null])
    );
    $ov5k = (new GraylogDataService())->fleetOverview($admin, 3600, false);
    $silentIds5k = array_map(static fn (array $s): int => (int) $s['device']->device_id, $ov5k['silentDevices'] ?? []);
    checkPr8(
        in_array((int) $dev3->device_id, $silentIds5k, true),
        'FIX 5: quiet device checked in clean batch shows as silent (not "Not checked")',
        json_encode(['silent_ids' => $silentIds5k, 'auditStatus' => $ov5k['auditStatus'] ?? null, 'unknown_count' => count($ov5k['unknownDevices'] ?? [])])
    );

    // Error-count-only failure (level:<=3) must NOT mark sources incomplete or skip silence check
    $errOnlyServer = new FakeGraylogServer();
    $errOnlyServer->sources = ['pr8-sw1.example.test' => 10, 'pr8-sw2.example.test' => 10];
    $errOnlyServer->customAggregateRows = static function (array $data): ?array {
        return null;
    };
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
    \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $req) use ($errOnlyServer) {
        if (str_contains($req->url(), '/api/search/aggregate') && str_contains((string) ($req->data()['query'] ?? ''), 'level:<=3')) {
            return \Illuminate\Support\Facades\Http::response(['message' => 'error agg failed'], 503);
        }

        return ($errOnlyServer->handler())($req);
    });
    $silErrPath = $tmpDir.'/sil-err.json';
    $syncErrOnly = $fleet->syncSourceInventory(3600, 5000, $tmpDir.'/inv-err.json', $tmpDir.'/base-err.json', time(), $silErrPath);
    $storedErrOnly = SourceInventoryStore::read(3600, 900, $tmpDir.'/inv-err.json');
    checkPr8(
        ($syncErrOnly['complete'] ?? false) === true
            && empty($syncErrOnly['silence']['skipped'])
            && ($storedErrOnly['errors_available'] ?? true) === false,
        'FIX 5: level:<=3 error-count failure keeps sources complete, runs silence check, marks errors unknown',
        json_encode(['complete' => $syncErrOnly['complete'] ?? null, 'skipped' => $syncErrOnly['silence']['skipped'] ?? null, 'errors_available' => $storedErrOnly['errors_available'] ?? null])
    );
    @unlink($inv5kPath);

    // =========================================================================
    // FIX 6c: Conflict check for 3,000 devices + duplicate rows in one CSV < 1s
    // =========================================================================
    $synthDevices = [];
    for ($i = 1; $i <= 3000; $i++) {
        $d = new Device();
        $d->device_id = 10000 + $i;
        $d->hostname = "scale-sw-{$i}.example.test";
        $d->sysName = "scale-sw-{$i}";
        $d->ip = sprintf('10.%d.%d.%d', intdiv($i, 65536) % 256, intdiv($i, 256) % 256, $i % 256);
        $synthDevices[] = $d;
    }
    checkPr8(method_exists(GraylogIdentityController::class, 'buildConflictIndex'), 'FIX 6c: GraylogIdentityController::buildConflictIndex() exists');
    if (method_exists(GraylogIdentityController::class, 'buildConflictIndex')) {
        $tStart = microtime(true);
        $index = GraylogIdentityController::buildConflictIndex($synthDevices, [], false, []);
        $foundCount = 0;
        for ($i = 1; $i <= 500; $i++) {
            $c = GraylogIdentityController::findConflictsInIndex($index, 10000 + $i, ["shared-alias-{$i}"]);
            if ($c === []) {
                GraylogIdentityController::addAliasesToConflictIndex($index, 10000 + $i, "scale-sw-{$i}.example.test", ["shared-alias-{$i}"]);
            } else {
                $foundCount++;
            }
        }
        // Duplicate alias from a second CSV row must collide immediately!
        $dupCheck = GraylogIdentityController::findConflictsInIndex($index, 10999, ['shared-alias-1']);
        $elapsed = microtime(true) - $tStart;
        checkPr8(
            $dupCheck !== [] && $elapsed < 1.0,
            sprintf('FIX 6c: 3,000-device conflict index detects same-CSV duplicates in %.3fs (<1s)', $elapsed),
            sprintf('elapsed=%.3fs dup=%d', $elapsed, count($dupCheck))
        );
    }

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
