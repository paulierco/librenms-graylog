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

use App\Models\Plugin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogOverviewController;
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
