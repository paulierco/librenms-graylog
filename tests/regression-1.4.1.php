<?php

declare(strict_types=1);

/**
 * Regression test suite for v1.4.1 (PR A: EventIngestionService reliability & locking).
 *
 * Exception-safe: assertion failures throw RuntimeException so DB::rollBack()
 * and temporary file cleanup always run cleanly before exiting with code 1.
 * Never writes to real Eventlog rows (all DB operations are rolled back) or
 * real storage files (storage path is redirected to a temp directory).
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.4.1 LibreNMS event ingestion regression tests.\n";
    exit(0);
}

require_once $lnmsAutoload;

foreach ([
    'src/GraylogServiceProvider.php',
    'src/Services/SettingsStore.php',
    'src/Services/CacheManager.php',
    'src/Services/PluginAuthorizer.php',
    'src/Services/AiEvidenceService.php',
    'src/Services/DeviceMatcher.php',
    'src/Services/GraylogClient.php',
    'src/Services/EventIngestionService.php',
    'src/Console/IngestEventsCommand.php',
    'src/Http/Controllers/GraylogWebhookController.php',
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\Console\IngestEventsCommand;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogWebhookController;
use LibreNMS\Plugins\Graylog\Services\EventIngestionService;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class Regression141Exception extends RuntimeException
{
}

$passed = 0;
function check141(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        throw new Regression141Exception("FAIL: {$label}");
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function enable141Plugin(): void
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

/**
 * Controllable Eventlog subclass bound in Laravel's container so Eventlog::log()
 * can deterministically fail on selected messages while delegating normal writes
 * to the real Eventlog::_log() inside our rolled-back DB transaction.
 */
final class ControllableEventlog extends Eventlog
{
    /** @var array<string, bool> */
    public array $failSubstrings = [];

    public bool $failAll = false;

    public int $attempts = 0;

    public function _log(string $text, Device|int|null $device = null, ?string $type = null, Severity $severity = Severity::Info, int|string|null $reference = null): void
    {
        $this->attempts++;
        if ($this->failAll) {
            throw new RuntimeException('Simulated Eventlog DB failure (token=SUPERSECRET999)');
        }
        foreach ($this->failSubstrings as $needle => $active) {
            if ($active && str_contains($text, $needle)) {
                throw new RuntimeException("Simulated Eventlog failure for {$needle}");
            }
        }
        parent::_log($text, $device, $type, $severity, $reference);
    }
}

$tmpDir = sys_get_temp_dir().'/librenms-graylog-test-141-'.bin2hex(random_bytes(4));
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
    enable141Plugin();
    $app['config']->set('graylog_plugin.url', 'https://graylog-141.example.test:9000');
    $app['config']->set('graylog_plugin.token', 'test-token-141');
    $app['config']->set('graylog_plugin.webhook_secret', 'wh-secret-141');
    SettingsStore::clearMemo();
    SettingsStore::save([
        'url' => 'https://graylog-141.example.test:9000',
        'token' => 'test-token-141',
        'access_mode' => 'read_only',
    ]);

    $eventlogFake = new ControllableEventlog();
    $app->instance(Eventlog::class, $eventlogFake);

    $service = new EventIngestionService();
    $dedupPath = $tmpDir.'/ingested-events.json';

    // 1. Failed write is NOT marked as seen, and the same event is saved on the next try.
    $eventlogFake->failAll = true;
    $ev1 = [
        'event' => [
            'id' => '01J141FAILRETRY001',
            'source' => 'sw-141.example.test',
            'message' => 'BGP session dropped',
            'priority' => 3,
        ],
    ];
    $rFail = $service->ingestSingleEvent($ev1, [], $dedupPath);
    $seenAfterFail = EventIngestionService::loadDedupMap($dedupPath);
    $rowsAfterFail = DB::table('eventlog')->where('message', 'like', '%01J141FAILRETRY001%')->count();
    check141(
        $rFail['ok'] === false
            && $rFail['status'] === 'write_failed'
            && ! isset($seenAfterFail['01J141FAILRETRY001'])
            && $rowsAfterFail === 0,
        'PR A (1): failed Eventlog::log() returns write_failed, does not mark event ID seen, writes 0 rows'
    );

    $eventlogFake->failAll = false;
    $rRetry = $service->ingestSingleEvent($ev1, [], $dedupPath);
    $seenAfterRetry = EventIngestionService::loadDedupMap($dedupPath);
    $rowsAfterRetry = DB::table('eventlog')->where('message', 'like', '%01J141FAILRETRY001%')->count();
    check141(
        $rRetry['ok'] === true
            && $rRetry['status'] === 'ingested'
            && isset($seenAfterRetry['01J141FAILRETRY001'])
            && $rowsAfterRetry === 1,
        'PR A (1): same event is saved on retry and marked as seen'
    );

    // 2. Duplicate is still skipped.
    $rDup = $service->ingestSingleEvent($ev1, [], $dedupPath);
    $rowsAfterDup = DB::table('eventlog')->where('message', 'like', '%01J141FAILRETRY001%')->count();
    check141(
        $rDup['ok'] === true && $rDup['status'] === 'duplicate_skipped' && $rowsAfterDup === 1,
        'PR A (2): duplicate event is skipped without creating a second Eventlog row'
    );

    // 3. One failed event in ingestRecentFromGraylog() does not stop the remaining events.
    $batchDedup = $tmpDir.'/batch-events.json';
    $fakeGraylogEvents = [
        'events' => [
            ['event' => ['id' => '01J141BATCH001', 'source' => 'rtr-1', 'message' => 'Event one', 'priority' => 2]],
            ['event' => ['id' => '01J141BATCH002', 'source' => 'rtr-2', 'message' => 'Event two fails', 'priority' => 3]],
            ['event' => ['id' => '01J141BATCH003', 'source' => 'rtr-3', 'message' => 'Event three', 'priority' => 1]],
        ],
    ];
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        '*' => Http::response($fakeGraylogEvents, 200),
    ]);

    $eventlogFake->failSubstrings = ['01J141BATCH002' => true];
    $batchRes = $service->ingestRecentFromGraylog(900, 50, $batchDedup);
    $batchRows1 = DB::table('eventlog')->where('message', 'like', '%01J141BATCH001%')->count();
    $batchRows2 = DB::table('eventlog')->where('message', 'like', '%01J141BATCH002%')->count();
    $batchRows3 = DB::table('eventlog')->where('message', 'like', '%01J141BATCH003%')->count();
    check141(
        $batchRes['ok'] === false
            && $batchRes['ingested'] === 2
            && $batchRes['duplicates'] === 0
            && $batchRes['failed'] === 1
            && $batchRes['total'] === 3
            && ! empty($batchRes['error'])
            && $batchRows1 === 1
            && $batchRows2 === 0
            && $batchRows3 === 1,
        'PR A (3): one failed event in ingestRecentFromGraylog does not stop remaining events and returns failed=1, ok=false'
    );

    // Retry batch once failure clears -> event 2 is ingested, events 1 & 3 are duplicates
    $eventlogFake->failSubstrings = [];
    $batchRetry = $service->ingestRecentFromGraylog(900, 50, $batchDedup);
    $batchRows2After = DB::table('eventlog')->where('message', 'like', '%01J141BATCH002%')->count();
    check141(
        $batchRetry['ok'] === true
            && $batchRetry['ingested'] === 1
            && $batchRetry['duplicates'] === 2
            && $batchRetry['failed'] === 0
            && $batchRows2After === 1,
        'PR A (3): subsequent ingestRecentFromGraylog ingests previously failed event and skips already-ingested ones'
    );

    // 4. IngestEventsCommand displays Failed count and exits FAILURE when failed > 0.
    $eventlogFake->failSubstrings = ['01J141CMDFAIL' => true];
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        '*' => Http::response([
            'events' => [
                ['event' => ['id' => '01J141CMDOK', 'source' => 'rtr-1', 'message' => 'Cmd ok', 'priority' => 2]],
                ['event' => ['id' => '01J141CMDFAIL', 'source' => 'rtr-2', 'message' => 'Cmd fail', 'priority' => 3]],
            ],
        ], 200),
    ]);
    $cmd = new IngestEventsCommand();
    $cmd->setLaravel($app);
    $bufOut = new BufferedOutput();
    $cmdExit = $cmd->run(new ArrayInput([]), $bufOut);
    $cmdOutput = $bufOut->fetch();
    check141(
        $cmdExit === Command::FAILURE && str_contains($cmdOutput, 'Failed: 1'),
        'PR A (4): IngestEventsCommand prints Failed count and exits with FAILURE when any event fails'
    );

    // 5. GraylogWebhookController returns 503 on write_failed, 503 on busy, 422 on invalid payload, 200 on success.
    $webhookCtrl = new GraylogWebhookController();
    $makeWebhookReq = static function (array $body): Request {
        $req = Request::create(
            '/plugin/graylog/webhook/events',
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_GRAYLOG_WEBHOOK_SECRET' => 'wh-secret-141',
            ],
            (string) json_encode($body)
        );

        return $req;
    };

    $eventlogFake->failSubstrings = [];
    $eventlogFake->failAll = true;
    $whFail = $webhookCtrl->receive($makeWebhookReq([
        'event' => ['id' => '01J141WHFAIL01', 'source' => 'fw-01', 'message' => 'IPS drop', 'priority' => 3],
    ]), $service);
    $whFailData = $whFail->getData(true);
    check141(
        $whFail->getStatusCode() === 503 && ($whFailData['status'] ?? '') === 'write_failed',
        'PR A (5): webhook returns HTTP 503 on write_failed'
    );

    // Invalid payload -> 422 (explicitly empty id, source, and message yields empty event_id)
    $eventlogFake->failAll = false;
    $whInvalid = $webhookCtrl->receive($makeWebhookReq([
        'event' => ['id' => '', 'source' => '', 'message' => ''],
    ]), $service);
    $whInvalidData = $whInvalid->getData(true);
    check141(
        $whInvalid->getStatusCode() === 422 && ($whInvalidData['status'] ?? '') === 'invalid_payload',
        'PR A (5): webhook returns HTTP 422 on invalid payload'
    );

    // Busy lock -> 503 (hold lock in a tiny child process for ~6s so default 5s timeout triggers, OR test via short timeout helper?
    // Wait: controller calls ingestSingleEvent($payload) with default 5s lock timeout; holding lock in a child for 6s takes ~5s and exercises the real controller!)
    $defaultLockPath = EventIngestionService::defaultLockPath();
    @mkdir(dirname($defaultLockPath), 0775, true);
    $lockHolderCode = '$fp = fopen($argv[1], "c+"); flock($fp, LOCK_EX); echo "LOCKED\n"; flush(); sleep(7); flock($fp, LOCK_UN); fclose($fp);';
    $holderProc = proc_open(
        PHP_BINARY.' -r '.escapeshellarg($lockHolderCode).' '.escapeshellarg($defaultLockPath),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $holderPipes
    );
    $lockedLine = is_resource($holderProc) ? trim((string) fgets($holderPipes[1])) : '';
    try {
        $whBusy = $webhookCtrl->receive($makeWebhookReq([
            'event' => ['id' => '01J141WHBUSY01', 'source' => 'fw-01', 'message' => 'Locked test', 'priority' => 2],
        ]), $service);
        $whBusyData = $whBusy->getData(true);
    } finally {
        if (is_resource($holderProc)) {
            proc_terminate($holderProc);
            foreach ($holderPipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_close($holderProc);
        }
    }
    check141(
        $lockedLine === 'LOCKED' && $whBusy->getStatusCode() === 503 && ($whBusyData['status'] ?? '') === 'busy',
        'PR A (5): webhook returns HTTP 503 when exclusive file lock times out (busy)'
    );

    // Success -> 200
    $whOk = $webhookCtrl->receive($makeWebhookReq([
        'event' => ['id' => '01J141WHOK01', 'source' => 'fw-01', 'message' => 'Recovered', 'priority' => 2],
    ]), $service);
    $whOkData = $whOk->getData(true);
    check141(
        $whOk->getStatusCode() === 200 && ($whOkData['status'] ?? '') === 'ingested',
        'PR A (5): webhook returns HTTP 200 on successful ingestion'
    );

    // 6. Read-only lock file (mode 0444) still ingests cleanly (skipped if root)
    $roDedup141 = $tmpDir.'/ro-141.json';
    $roLock141 = $roDedup141.'.lock';
    file_put_contents($roLock141, '');
    chmod($roLock141, 0444);
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        echo "SKIP: PR A (6): read-only lock file test skipped when running as root\n";
    } else {
        $roRes = $service->ingestSingleEvent([
            'event' => ['id' => '01J141ROLOCK01', 'source' => 'sw-ro', 'message' => 'RO lock test', 'priority' => 2],
        ], [], $roDedup141);
        $roRows = DB::table('eventlog')->where('message', 'like', '%01J141ROLOCK01%')->count();
        check141(
            $roRes['ok'] === true && $roRes['status'] === 'ingested' && $roRows === 1,
            'PR A (6): read-only lock file (0444) still acquires flock(LOCK_EX) and ingests event'
        );
    }
    @chmod($roLock141, 0644);

    // 7. Unopenable lock path returns lock_unavailable, logs path to LibreNMS log, and webhook returns 503
    $loggedMessages = [];
    \Illuminate\Support\Facades\Log::listen(static function ($entry) use (&$loggedMessages): void {
        $loggedMessages[] = (string) ($entry->message ?? '');
    });
    $blockingFile = $tmpDir.'/blocking-file';
    file_put_contents($blockingFile, 'x');
    $badDedup = $blockingFile.'/nested/ingested-events.json';
    $badLockPath = EventIngestionService::defaultLockPath($badDedup);
    $unavailRes = $service->ingestSingleEvent([
        'event' => ['id' => '01J141UNAVAIL01', 'source' => 'sw-u', 'message' => 'Lock fail', 'priority' => 2],
    ], [], $badDedup);
    $loggedHasPath = false;
    foreach ($loggedMessages as $lm) {
        if (str_contains($lm, $badLockPath)) {
            $loggedHasPath = true;
            break;
        }
    }
    check141(
        $unavailRes['ok'] === false && $unavailRes['status'] === 'lock_unavailable' && $loggedHasPath,
        'PR A (7): unopenable lock returns lock_unavailable and logs the lock path to LibreNMS log'
    );

    // Webhook returns HTTP 503 on lock_unavailable (point storagePath to a regular file so defaultLockPath cannot be opened)
    $app->useStoragePath($blockingFile);
    try {
        $whUnavail = $webhookCtrl->receive($makeWebhookReq([
            'event' => ['id' => '01J141WHUNAVAIL01', 'source' => 'fw-01', 'message' => 'Unavail test', 'priority' => 2],
        ]), $service);
        $whUnavailData = $whUnavail->getData(true);
    } finally {
        $app->useStoragePath($tmpStorage);
    }
    check141(
        $whUnavail->getStatusCode() === 503 && ($whUnavailData['status'] ?? '') === 'lock_unavailable',
        'PR A (7): webhook returns HTTP 503 on lock_unavailable'
    );

    // 8. ingestRecentFromGraylog() stops immediately after first busy and counts remaining events as failed
    $busyBatchDedup = $tmpDir.'/busy-batch.json';
    $busyBatchLock = EventIngestionService::defaultLockPath($busyBatchDedup);
    $busyBatchEvents = [];
    for ($i = 1; $i <= 5; $i++) {
        $busyBatchEvents[] = ['event' => ['id' => "01J141BUSYLOOP0{$i}", 'source' => 'rtr-busy', 'message' => "Busy {$i}", 'priority' => 2]];
    }
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['*' => Http::response(['events' => $busyBatchEvents], 200)]);

    $holderProc2 = proc_open(
        PHP_BINARY.' -r '.escapeshellarg($lockHolderCode).' '.escapeshellarg($busyBatchLock),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $holderPipes2
    );
    $lockedLine2 = is_resource($holderProc2) ? trim((string) fgets($holderPipes2[1])) : '';
    $tStartBusy = microtime(true);
    try {
        $busyBatchRes = $service->ingestRecentFromGraylog(900, 50, $busyBatchDedup, 0.25);
    } finally {
        if (is_resource($holderProc2)) {
            proc_terminate($holderProc2);
            foreach ($holderPipes2 as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_close($holderProc2);
        }
    }
    $busyElapsed = microtime(true) - $tStartBusy;
    check141(
        $lockedLine2 === 'LOCKED'
            && $busyBatchRes['ok'] === false
            && $busyBatchRes['ingested'] === 0
            && $busyBatchRes['failed'] === 5
            && $busyBatchRes['total'] === 5
            && $busyElapsed < 1.0,
        sprintf('PR A (8): ingestRecentFromGraylog stops after first busy (elapsed=%.2fs < 1.0s) and counts all 5 events as failed', $busyElapsed)
    );
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    $exitCode = 1;
} finally {
    DB::rollBack();
    $app->useStoragePath($origStoragePath);
    $app['config']->set('graylog_plugin', $origConfig);
    SettingsStore::clearMemo();
    // Recursive cleanup of temporary directory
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

echo "\nAll {$passed} v1.4.1 event-ingestion regression assertions passed.\n";
