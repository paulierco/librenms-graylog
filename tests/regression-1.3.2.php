<?php

declare(strict_types=1);

/**
 * Regression test suite for v1.3.2 bug fixes.
 *
 * Exception-safe: assertion failures throw RuntimeException so DB::rollBack()
 * and temporary file cleanup always run cleanly before exiting with code 1.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping v1.3.2 LibreNMS regression tests.\n";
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

$pluginConfig = require __DIR__.'/../config/graylog_plugin.php';
$app['config']->set('graylog_plugin', $pluginConfig);
$app['view']->addNamespace('graylog_plugin', __DIR__.'/../resources/views');
if ($app['router']->getRoutes() instanceof \Illuminate\Routing\CompiledRouteCollection) {
    $app['router']->setRoutes(new \Illuminate\Routing\RouteCollection());
}
require __DIR__.'/../routes/web.php';
$app['router']->getRoutes()->refreshNameLookups();
$app['url']->setRoutes($app['router']->getRoutes());

use App\Models\Plugin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogSettingsController;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

final class RegressionAssertionException extends RuntimeException
{
}

$passed = 0;
function check132(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        throw new RegressionAssertionException("FAIL: {$label}");
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function make132User(string $suffix, string $role): User
{
    $user = new User();
    $user->auth_type = 'mysql';
    $user->username = 'gl132_'.$suffix.'_'.bin2hex(random_bytes(3));
    $user->email = $user->username.'@example.test';
    $user->password = password_hash('UnusedTestPass!1', PASSWORD_BCRYPT);
    $user->save();
    if ($role !== '') {
        $user->assignRole($role);
    }

    return $user->fresh();
}

function enable132Plugin(): void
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

$tmpDir = sys_get_temp_dir().'/librenms-graylog-test-132-'.bin2hex(random_bytes(4));
@mkdir($tmpDir, 0775, true);
$origConfig = $app['config']->get('graylog_plugin');

$exitCode = 0;
DB::beginTransaction();
try {
    enable132Plugin();
    $admin = make132User('admin', 'admin');
    $restricted = make132User('user', 'user');

    // =========================================================================
    // TASK 1: Settings URL origin & token exfiltration bypasses
    // =========================================================================
    $settingsCtrl = new GraylogSettingsController();
    $makeReq = static function (array $overrides) use ($admin): Request {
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
    $resetEnv = static function (string $envUrl = '', string $envToken = '') use ($app): void {
        app('session.store')->flush();
        $app['config']->set('graylog_plugin.url', $envUrl);
        $app['config']->set('graylog_plugin.token', $envToken);
        SettingsStore::clearMemo();
    };

    // 1a. Bypass A: save empty URL -> must remove DB token; even if DB token exists with empty URL, saving a new URL without token must fail
    $resetEnv('', '');
    SettingsStore::save(['url' => 'https://graylog-a.example.test:9000', 'token' => 'secret-a', 'access_mode' => 'read_only']);
    $resEmpty = $settingsCtrl->save($makeReq(['url' => '']));
    $afterEmpty = SettingsStore::all(true);
    check132(
        $afterEmpty['url'] === '' && empty($afterEmpty['has_db_token']) && $afterEmpty['token'] === '',
        'Task 1 (Bypass A step 1): saving empty URL removes stored DB token'
    );
    // Simulate legacy state: DB has empty URL + stored DB token (e.g. from v1.3.1), then try saving https://other:9000 without token
    $resetEnv('', '');
    SettingsStore::save(['url' => '', 'token' => 'legacy-dangling-token']);
    $resBypassA = $settingsCtrl->save($makeReq(['url' => 'https://other.example.test:9000']));
    $errsBypassA = $resBypassA->getSession()?->get('errors');
    check132(
        $errsBypassA !== null && $errsBypassA->has('token') && SettingsStore::all(true)['url'] === '',
        'Task 1 (Bypass A step 2): empty previous URL with existing token rejects new URL without token and saves nothing'
    );

    // 1b. Bypass B: .env token present + new origin with clear_token=1 -> rejected with .env explanation, saves nothing
    $resetEnv('', 'env-secret-token');
    SettingsStore::save(['url' => 'https://graylog-a.example.test:9000', 'clear_token' => true]);
    $resBypassB = $settingsCtrl->save($makeReq(['url' => 'https://other.example.test:9000', 'clear_token' => '1']));
    $errsBypassB = $resBypassB->getSession()?->get('errors');
    $msgBypassB = $errsBypassB !== null ? (string) $errsBypassB->first('token') : '';
    check132(
        $errsBypassB !== null && $errsBypassB->has('token') && str_contains($msgBypassB, '.env') && SettingsStore::all(true)['url'] === 'https://graylog-a.example.test:9000',
        'Task 1 (Bypass B): clear_token with .env token rejects origin change, explains .env, and saves nothing'
    );

    // 1c. DB token over .env URL: saving empty URL removes DB token so it is never sent to .env URL; changing origin from .env URL with DB token requires new token
    $resetEnv('https://env-graylog.example.test:9000', '');
    SettingsStore::save(['url' => 'https://db-graylog.example.test:9000', 'token' => 'db-only-token']);
    $resClearToEnv = $settingsCtrl->save($makeReq(['url' => '']));
    $afterClearToEnv = SettingsStore::all(true);
    check132(
        $afterClearToEnv['url'] === 'https://env-graylog.example.test:9000' && empty($afterClearToEnv['has_db_token']) && $afterClearToEnv['token'] === '',
        'Task 1 (DB token over .env URL): saving empty URL removes DB token so .env URL receives no DB token'
    );
    $resetEnv('https://env-graylog.example.test:9000', '');
    SettingsStore::save(['url' => '', 'token' => 'db-token-for-env-url']);
    $resMoveFromEnv = $settingsCtrl->save($makeReq(['url' => 'https://attacker.example.test:9000']));
    $errsMoveFromEnv = $resMoveFromEnv->getSession()?->get('errors');
    check132(
        $errsMoveFromEnv !== null && $errsMoveFromEnv->has('token') && SettingsStore::all(true)['url'] === 'https://env-graylog.example.test:9000',
        'Task 1 (DB token over .env URL): changing from effective .env URL with DB token rejects without new token'
    );

    // 1d. First-time setup with URL and token together succeeds
    $resetEnv('', '');
    SettingsStore::save(['url' => '', 'clear_token' => true]);
    $resFirst = $settingsCtrl->save($makeReq(['url' => 'https://fresh.example.test:9000', 'token' => 'first-token']));
    $errsFirst = $resFirst->getSession()?->get('errors');
    $afterFirst = SettingsStore::all(true);
    check132(
        ($errsFirst === null || ! $errsFirst->any()) && $afterFirst['url'] === 'https://fresh.example.test:9000' && $afterFirst['token'] === 'first-token',
        'Task 1: first-time setup with URL and token together succeeds'
    );

    // 1e. Unchanged origin succeeds without re-entering token
    $resetEnv('', '');
    $resSame = $settingsCtrl->save($makeReq(['url' => 'https://fresh.example.test:9000']));
    $errsSame = $resSame->getSession()?->get('errors');
    check132(
        ($errsSame === null || ! $errsSame->any()) && SettingsStore::all(true)['token'] === 'first-token',
        'Task 1: unchanged origin succeeds and keeps token'
    );

    // 1f. Path-only change succeeds without re-entering token
    $resetEnv('', '');
    $resPath = $settingsCtrl->save($makeReq(['url' => 'https://fresh.example.test:9000/graylog']));
    $errsPath = $resPath->getSession()?->get('errors');
    check132(
        ($errsPath === null || ! $errsPath->any()) && SettingsStore::all(true)['url'] === 'https://fresh.example.test:9000/graylog' && SettingsStore::all(true)['token'] === 'first-token',
        'Task 1: path-only change succeeds and keeps token'
    );

    // 1g. New origin with new token supplied succeeds (even with .env token set)
    $resetEnv('', 'env-secret-token');
    SettingsStore::save(['url' => 'https://graylog-a.example.test:9000', 'clear_token' => true]);
    $resNewTok = $settingsCtrl->save($makeReq(['url' => 'https://graylog-b.example.test:9000', 'token' => 'brand-new-token']));
    $errsNewTok = $resNewTok->getSession()?->get('errors');
    $afterNewTok = SettingsStore::all(true);
    check132(
        ($errsNewTok === null || ! $errsNewTok->any()) && $afterNewTok['url'] === 'https://graylog-b.example.test:9000' && $afterNewTok['token'] === 'brand-new-token',
        'Task 1: new origin with new token supplied succeeds'
    );

    // 1h. clear_token with DB-only token succeeds
    $resetEnv('', '');
    SettingsStore::save(['url' => 'https://graylog-a.example.test:9000', 'token' => 'db-only-tok']);
    $resClearDb = $settingsCtrl->save($makeReq(['url' => 'https://graylog-c.example.test:9000', 'clear_token' => '1']));
    $errsClearDb = $resClearDb->getSession()?->get('errors');
    $afterClearDb = SettingsStore::all(true);
    check132(
        ($errsClearDb === null || ! $errsClearDb->any()) && $afterClearDb['url'] === 'https://graylog-c.example.test:9000' && empty($afterClearDb['has_db_token']),
        'Task 1: clear_token with DB-only token succeeds and removes DB token'
    );

    // 1i. testConnection with empty saved URL refuses to use stored token (DB or .env)
    $resetEnv('', 'env-secret-token');
    SettingsStore::save(['url' => '', 'clear_token' => true]);
    $httpCalled = false;
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function () use (&$httpCalled) {
        $httpCalled = true;

        return Http::response(['version' => '7.0.0'], 200);
    });
    $tcReq = Request::create('/plugin/graylog/settings/test', 'POST', [
        'url' => 'https://attacker.example.test:9000',
        'token' => '',
    ]);
    $tcReq->setUserResolver(static fn () => $admin);
    $tcRes = $settingsCtrl->testConnection($tcReq);
    check132(
        $tcRes->getStatusCode() === 422 && ! $httpCalled,
        'Task 1: testConnection with empty saved URL refuses to send stored token (returns 422, 0 HTTP calls)'
    );
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    $exitCode = 1;
} finally {
    $app['config']->set('graylog_plugin', $origConfig);
    SettingsStore::clearMemo();
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach (glob($tmpDir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "\nAll {$passed} v1.3.2 regression assertions passed.\n";
