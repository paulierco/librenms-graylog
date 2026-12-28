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

use App\Facades\Permissions;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Http\Controllers\GraylogSettingsController;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PatternAnalyzer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Services\SourceInventoryStore;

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

    // 1j (Problem A): .env has URL + token; saving new origin + token=junk + clear_token=1 stores junk token (not .env token)
    $resetEnv('https://env-a.example.test:9000', 'env-secret-a');
    SettingsStore::save(['url' => '', 'clear_token' => true]);
    $resProbA = $settingsCtrl->save($makeReq([
        'url' => 'https://other.example.test:9000',
        'token' => 'junk',
        'clear_token' => '1',
    ]));
    $errsProbA = $resProbA->getSession()?->get('errors');
    $afterProbA = SettingsStore::all(true);
    check132(
        ($errsProbA === null || ! $errsProbA->any())
            && $afterProbA['url'] === 'https://other.example.test:9000'
            && ! empty($afterProbA['has_db_token'])
            && $afterProbA['token'] === 'junk',
        'Task 1 (Problem A): submitted token overrides clear_token so junk token is stored and .env token is not in effect'
    );

    // 1k (Problem B): .env has URL; saving url="" with token=MYTOKEN stores MYTOKEN and uses it with .env URL
    $resetEnv('https://env-b.example.test:9000', '');
    SettingsStore::save(['url' => '', 'clear_token' => true]);
    $resProbB = $settingsCtrl->save($makeReq([
        'url' => '',
        'token' => 'MYTOKEN',
    ]));
    $errsProbB = $resProbB->getSession()?->get('errors');
    $afterProbB = SettingsStore::all(true);
    check132(
        ($errsProbB === null || ! $errsProbB->any())
            && $afterProbB['url'] === 'https://env-b.example.test:9000'
            && ! empty($afterProbB['has_db_token'])
            && $afterProbB['token'] === 'MYTOKEN',
        'Task 1 (Problem B): saving empty URL with submitted token stores MYTOKEN and uses it with .env URL'
    );

    // 1l (Problem C): .env has URL + token, DB has different URL + token; saving url="" returns to .env config and removes DB token
    $resetEnv('https://env-c.example.test:9000', 'env-secret-c');
    SettingsStore::save(['url' => 'https://db-c.example.test:9000', 'token' => 'db-secret-c']);
    $resProbC = $settingsCtrl->save($makeReq([
        'url' => '',
        'token' => '',
    ]));
    $errsProbC = $resProbC->getSession()?->get('errors');
    $afterProbC = SettingsStore::all(true);
    check132(
        ($errsProbC === null || ! $errsProbC->any())
            && $afterProbC['url'] === 'https://env-c.example.test:9000'
            && empty($afterProbC['has_db_token'])
            && $afterProbC['token'] === 'env-secret-c',
        'Task 1 (Problem C): saving empty URL returns to .env URL and .env token and removes DB token'
    );

    // 1m: .env URL without .env token, DB token present, url="" and no token submitted -> accepted and DB token removed
    $resetEnv('https://env-d.example.test:9000', '');
    SettingsStore::save(['url' => 'https://db-d.example.test:9000', 'token' => 'db-secret-d']);
    $resEnvUrlNoTok = $settingsCtrl->save($makeReq([
        'url' => '',
        'token' => '',
    ]));
    $errsEnvUrlNoTok = $resEnvUrlNoTok->getSession()?->get('errors');
    $afterEnvUrlNoTok = SettingsStore::all(true);
    check132(
        ($errsEnvUrlNoTok === null || ! $errsEnvUrlNoTok->any())
            && $afterEnvUrlNoTok['url'] === 'https://env-d.example.test:9000'
            && empty($afterEnvUrlNoTok['has_db_token'])
            && $afterEnvUrlNoTok['token'] === '',
        'Task 1 (.env URL without .env token): saving empty URL with no token is accepted and removes DB token'
    );

    // 1n: .env token without .env URL -> changing to new origin with no token, or only clear_token, is rejected and saves nothing
    $resetEnv('', 'env-only-secret');
    SettingsStore::save(['url' => 'https://db-e.example.test:9000', 'clear_token' => true]);
    $resEnvTokNoTok = $settingsCtrl->save($makeReq([
        'url' => 'https://other-e.example.test:9000',
        'token' => '',
    ]));
    $errsEnvTokNoTok = $resEnvTokNoTok->getSession()?->get('errors');
    $afterEnvTokNoTok = SettingsStore::all(true);
    check132(
        $errsEnvTokNoTok !== null
            && $errsEnvTokNoTok->has('token')
            && $afterEnvTokNoTok['url'] === 'https://db-e.example.test:9000'
            && empty($afterEnvTokNoTok['has_db_token'])
            && $afterEnvTokNoTok['token'] === 'env-only-secret',
        'Task 1 (.env token without .env URL): changing origin with no token is rejected and saves nothing'
    );

    $resetEnv('', 'env-only-secret');
    SettingsStore::save(['url' => 'https://db-e.example.test:9000', 'clear_token' => true]);
    $resEnvTokClearOnly = $settingsCtrl->save($makeReq([
        'url' => 'https://other-e.example.test:9000',
        'token' => '',
        'clear_token' => '1',
    ]));
    $errsEnvTokClearOnly = $resEnvTokClearOnly->getSession()?->get('errors');
    $afterEnvTokClearOnly = SettingsStore::all(true);
    check132(
        $errsEnvTokClearOnly !== null
            && $errsEnvTokClearOnly->has('token')
            && $afterEnvTokClearOnly['url'] === 'https://db-e.example.test:9000'
            && empty($afterEnvTokClearOnly['has_db_token'])
            && $afterEnvTokClearOnly['token'] === 'env-only-secret',
        'Task 1 (.env token without .env URL): changing origin with only clear_token is rejected and saves nothing'
    );

    // 1o (fix/env-token-switch): two-step bypass — save other URL + junk token, then same URL + clear_token=1 must NOT let .env token take over
    $resetEnv('https://env-sw.example.test:9000', 'env-secret-sw');
    SettingsStore::save(['url' => '', 'clear_token' => true]);
    $resSwStep1 = $settingsCtrl->save($makeReq([
        'url' => 'https://other.example.test:9000',
        'token' => 'junk',
    ]));
    $errsSwStep1 = $resSwStep1->getSession()?->get('errors');
    $afterSwStep1 = SettingsStore::all(true);
    check132(
        ($errsSwStep1 === null || ! $errsSwStep1->any())
            && $afterSwStep1['url'] === 'https://other.example.test:9000'
            && ! empty($afterSwStep1['has_db_token'])
            && $afterSwStep1['token'] === 'junk',
        'Task 1 (env-token-switch step 1): saving new URL with junk token is accepted and stores junk token'
    );

    app('session.store')->flush();
    $resSwStep2 = $settingsCtrl->save($makeReq([
        'url' => 'https://other.example.test:9000',
        'token' => '',
        'clear_token' => '1',
    ]));
    $errsSwStep2 = $resSwStep2->getSession()?->get('errors');
    $msgSwStep2 = $errsSwStep2 !== null ? (string) $errsSwStep2->first('token') : '';
    $afterSwStep2 = SettingsStore::all(true);
    check132(
        $errsSwStep2 !== null
            && $errsSwStep2->has('token')
            && str_contains($msgSwStep2, '.env')
            && $afterSwStep2['url'] === 'https://other.example.test:9000'
            && ! empty($afterSwStep2['has_db_token'])
            && $afterSwStep2['token'] === 'junk',
        'Task 1 (env-token-switch step 2): clearing DB token on non-.env URL is rejected and junk token stays in effect'
    );

    // 1p (fix/env-token-switch): .env token without .env URL, DB URL and DB token, clear_token=1 -> rejected and saves nothing
    $resetEnv('', 'env-only-sw');
    SettingsStore::save(['url' => 'https://db-sw.example.test:9000', 'token' => 'db-tok-sw']);
    $resSwNoEnvUrl = $settingsCtrl->save($makeReq([
        'url' => 'https://db-sw.example.test:9000',
        'token' => '',
        'clear_token' => '1',
    ]));
    $errsSwNoEnvUrl = $resSwNoEnvUrl->getSession()?->get('errors');
    $msgSwNoEnvUrl = $errsSwNoEnvUrl !== null ? (string) $errsSwNoEnvUrl->first('token') : '';
    $afterSwNoEnvUrl = SettingsStore::all(true);
    check132(
        $errsSwNoEnvUrl !== null
            && $errsSwNoEnvUrl->has('token')
            && str_contains($msgSwNoEnvUrl, '.env')
            && $afterSwNoEnvUrl['url'] === 'https://db-sw.example.test:9000'
            && ! empty($afterSwNoEnvUrl['has_db_token'])
            && $afterSwNoEnvUrl['token'] === 'db-tok-sw',
        'Task 1 (env-token-switch no .env URL): clear_token with DB URL+token and .env token is rejected and saves nothing'
    );

    // 1q (fix/env-token-switch): DB URL with same origin as .env URL, clear_token=1 -> accepted, .env token in effect
    $resetEnv('https://env-same.example.test:9000', 'env-secret-same');
    SettingsStore::save(['url' => 'https://env-same.example.test:9000/graylog', 'token' => 'db-tok-same']);
    $resSwSameOrigin = $settingsCtrl->save($makeReq([
        'url' => 'https://env-same.example.test:9000/graylog',
        'token' => '',
        'clear_token' => '1',
    ]));
    $errsSwSameOrigin = $resSwSameOrigin->getSession()?->get('errors');
    $afterSwSameOrigin = SettingsStore::all(true);
    check132(
        ($errsSwSameOrigin === null || ! $errsSwSameOrigin->any())
            && $afterSwSameOrigin['url'] === 'https://env-same.example.test:9000/graylog'
            && empty($afterSwSameOrigin['has_db_token'])
            && $afterSwSameOrigin['token'] === 'env-secret-same',
        'Task 1 (env-token-switch same origin): clear_token on DB URL matching .env origin is accepted and .env token takes effect'
    );

    // 1r (fix/env-token-switch): url="" returning to full .env configuration -> still accepted
    $resetEnv('https://env-ret.example.test:9000', 'env-secret-ret');
    SettingsStore::save(['url' => 'https://other-ret.example.test:9000', 'token' => 'db-tok-ret']);
    $resSwReturnEnv = $settingsCtrl->save($makeReq([
        'url' => '',
        'token' => '',
    ]));
    $errsSwReturnEnv = $resSwReturnEnv->getSession()?->get('errors');
    $afterSwReturnEnv = SettingsStore::all(true);
    check132(
        ($errsSwReturnEnv === null || ! $errsSwReturnEnv->any())
            && $afterSwReturnEnv['url'] === 'https://env-ret.example.test:9000'
            && empty($afterSwReturnEnv['has_db_token'])
            && $afterSwReturnEnv['token'] === 'env-secret-ret',
        'Task 1 (env-token-switch return to .env): saving empty URL returns to full .env config and removes DB token'
    );

    // 1s (fix/env-token-switch): clear_token with no .env token -> still accepted
    $resetEnv('', '');
    SettingsStore::save(['url' => 'https://db-noenv.example.test:9000', 'token' => 'db-tok-noenv']);
    $resSwNoEnvTok = $settingsCtrl->save($makeReq([
        'url' => 'https://db-noenv.example.test:9000',
        'token' => '',
        'clear_token' => '1',
    ]));
    $errsSwNoEnvTok = $resSwNoEnvTok->getSession()?->get('errors');
    $afterSwNoEnvTok = SettingsStore::all(true);
    check132(
        ($errsSwNoEnvTok === null || ! $errsSwNoEnvTok->any())
            && $afterSwNoEnvTok['url'] === 'https://db-noenv.example.test:9000'
            && empty($afterSwNoEnvTok['has_db_token'])
            && $afterSwNoEnvTok['token'] === '',
        'Task 1 (env-token-switch no .env token): clear_token with no .env token is accepted and removes DB token'
    );

    // =========================================================================
    // TASK 2: Genuinely silent devices with duplicate short name vs active ambiguous source
    // =========================================================================
    $resetEnv('', '');
    $t2LocName = 'Gl132Site_'.bin2hex(random_bytes(3));
    $t2LocId = DB::table('locations')->insertGetId(['location' => $t2LocName, 'timestamp' => gmdate('Y-m-d H:i:s')]);

    $sw1a = new Device();
    $sw1a->hostname = 'sw1.a.corp.test';
    $sw1a->sysName = 'sw1.a.corp.test';
    $sw1a->ip = '10.253.1.1';
    $sw1a->status = 1;
    $sw1a->status_reason = '';
    $sw1a->disabled = 0;
    $sw1a->os = 'ios';
    $sw1a->location_id = $t2LocId;
    $sw1a->save();

    $sw1b = new Device();
    $sw1b->hostname = 'sw1.b.corp.test';
    $sw1b->sysName = 'sw1.b.corp.test';
    $sw1b->ip = '10.253.1.2';
    $sw1b->status = 1;
    $sw1b->status_reason = '';
    $sw1b->disabled = 0;
    $sw1b->os = 'ios';
    $sw1b->location_id = $t2LocId;
    $sw1b->save();

    // Grant restricted user access ONLY to sw1.a.corp.test
    $t2Grp = new DeviceGroup();
    $t2Grp->name = 'gl132_t2_grp_'.bin2hex(random_bytes(3));
    $t2Grp->type = 'static';
    $t2Grp->save();
    DB::table('device_group_device')->insert(['device_group_id' => $t2Grp->id, 'device_id' => $sw1a->device_id]);
    DB::table('devices_group_perms')->insert(['user_id' => $restricted->user_id, 'device_group_id' => $t2Grp->id]);
    Permissions::invalidateCache();

    SettingsStore::save([
        'url' => 'https://graylog.example.test:9000',
        'token' => 'test-secret-token',
        'access_mode' => SettingsStore::MODE_READ_ONLY,
        'source_field' => 'source',
        'match_any_address' => false,
        'default_streams' => '',
        'device_map' => '{}',
        'cache_ttl' => 0,
    ]);
    CacheManager::invalidateAll();

    $dataSvc = new GraylogDataService();
    $fakeAggSources = [];
    $capturedAggQueries = [];
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$fakeAggSources, &$capturedAggQueries) {
        $url = $req->url();
        if (str_contains($url, '/api/search/aggregate')) {
            $q = (string) ($req->data()['query'] ?? '');
            $capturedAggQueries[] = $q;
            if (str_contains($q, 'level:<=3')) {
                return Http::response(['schema' => [], 'datarows' => []], 200);
            }

            return Http::response([
                'schema' => [
                    ['column_type' => 'grouping', 'field' => 'source'],
                    ['column_type' => 'metric', 'name' => 'count'],
                ],
                'datarows' => $fakeAggSources,
            ], 200);
        }
        if (str_contains($url, '/api/search/messages')) {
            return Http::response(['schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']], 'datarows' => [], 'metadata' => ['total_results' => 0]], 200);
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

    // 2a. Admin live mode, "sw1" has NO messages -> sw1.a.corp.test is genuinely SILENT
    $fakeAggSources = [['other-healthy-device.corp.test', 25]];
    $ovSilent = $dataSvc->fleetOverview($admin, 3600, true);
    $silentIds2a = array_map(static fn (array $x): int => (int) $x['device']->device_id, $ovSilent['silentDevices']);
    $unkIds2a = array_map(static fn (array $x): int => (int) $x['device']->device_id, $ovSilent['unknownDevices']);
    check132(
        in_array((int) $sw1a->device_id, $silentIds2a, true) && ! in_array((int) $sw1a->device_id, $unkIds2a, true),
        'Task 2a: silent device with unused duplicate short name "sw1" is classified as silent'
    );

    // 2b. Admin live mode, "sw1" HAS messages -> sw1.a.corp.test is mapping_ambiguous
    $fakeAggSources = [['sw1', 50]];
    $ovAmbig = $dataSvc->fleetOverview($admin, 3600, true);
    $silentIds2b = array_map(static fn (array $x): int => (int) $x['device']->device_id, $ovAmbig['silentDevices']);
    $unkById2b = [];
    foreach ($ovAmbig['unknownDevices'] as $u) {
        $unkById2b[(int) $u['device']->device_id] = $u;
    }
    check132(
        ! in_array((int) $sw1a->device_id, $silentIds2b, true)
            && ($unkById2b[(int) $sw1a->device_id]['audit_state'] ?? '') === GraylogDataService::AUDIT_MAPPING_AMBIGUOUS,
        'Task 2b: device becomes mapping_ambiguous when suppressed alias "sw1" has messages'
    );

    // 2c. Restricted user in live mode -> cannot observe suppressed "sw1"; stays mapping_ambiguous, never queries "sw1", no shadow counts
    $capturedAggQueries = [];
    $fakeAggSources = [];
    $ovRestrLive = $dataSvc->fleetOverview($restricted, 3600, true);
    $unkById2c = [];
    foreach ($ovRestrLive['unknownDevices'] as $u) {
        $unkById2c[(int) $u['device']->device_id] = $u;
    }
    $queriedSuppressed = false;
    foreach ($capturedAggQueries as $q) {
        if (str_contains($q, '"sw1"')) {
            $queriedSuppressed = true;
        }
    }
    check132(
        ($unkById2c[(int) $sw1a->device_id]['audit_state'] ?? '') === GraylogDataService::AUDIT_MAPPING_AMBIGUOUS
            && ! $queriedSuppressed
            && ($ovRestrLive['shadowSources'] ?? []) === [],
        'Task 2c: restricted live mode keeps mapping_ambiguous without querying or exposing suppressed "sw1"'
    );

    // 2d. Cached inventory mode: without "sw1" -> silent; with "sw1" -> mapping_ambiguous (and no shadowSources for restricted user)
    SourceInventoryStore::write(3600, 'source', ['other.corp.test' => ['source' => 'other.corp.test', 'count' => 10]], [], false);
    $ovCacheSilent = $dataSvc->fleetOverview($admin, 3600, false);
    $cacheSilentIds = array_map(static fn (array $x): int => (int) $x['device']->device_id, $ovCacheSilent['silentDevices']);
    check132(
        ($ovCacheSilent['inventoryMeta']['mode'] ?? '') === 'cached' && in_array((int) $sw1a->device_id, $cacheSilentIds, true),
        'Task 2d: cached inventory without "sw1" classifies sw1.a.corp.test as silent'
    );

    SourceInventoryStore::write(3600, 'source', ['sw1' => ['source' => 'sw1', 'count' => 40]], [], false);
    $ovCacheAmbig = $dataSvc->fleetOverview($restricted, 3600, false);
    $cacheUnkById = [];
    foreach ($ovCacheAmbig['unknownDevices'] as $u) {
        $cacheUnkById[(int) $u['device']->device_id] = $u;
    }
    check132(
        ($ovCacheAmbig['inventoryMeta']['mode'] ?? '') === 'cached'
            && ($cacheUnkById[(int) $sw1a->device_id]['audit_state'] ?? '') === GraylogDataService::AUDIT_MAPPING_AMBIGUOUS
            && ($ovCacheAmbig['shadowSources'] ?? []) === [],
        'Task 2d: cached inventory with "sw1" classifies sw1.a.corp.test as mapping_ambiguous without leaking shadowSources'
    );
    @unlink(SourceInventoryStore::defaultPath());

    // =========================================================================
    // TASK 4: Pattern baseline 24h first_seen window (controlled clock)
    // =========================================================================
    $t0 = 1767000000;
    $t4BasePath = $tmpDir.'/t4-baseline.json';
    $t4InvPath = $tmpDir.'/t4-inventory.json';
    $oldMsg = 'BGP peer 10.0.0.1 state changed to Established';
    $newMsg = 'OPTICS DOM laser temperature critical on port 1/1/48';
    $oldHash = PatternAnalyzer::hash(PatternAnalyzer::fingerprint($oldMsg));
    $newHash = PatternAnalyzer::hash(PatternAnalyzer::fingerprint($newMsg));

    $syncRows = [
        ['2026-12-28T20:00:01.000Z', 'sw1.a.corp.test', 4, $oldMsg],
        ['2026-12-28T20:00:02.000Z', 'sw1.b.corp.test', 4, $oldMsg],
        ['2026-12-28T20:00:03.000Z', 'sw1.a.corp.test', 4, $oldMsg],
    ];
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$syncRows) {
        $url = $req->url();
        if (str_contains($url, '/api/search/aggregate')) {
            return Http::response([
                'schema' => [['column_type' => 'grouping', 'field' => 'source'], ['column_type' => 'metric', 'name' => 'count']],
                'datarows' => [['sw1.a.corp.test', 10]],
            ], 200);
        }
        if (str_contains($url, '/api/search/messages')) {
            return Http::response([
                'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                'datarows' => $syncRows,
                'metadata' => ['total_results' => count($syncRows)],
            ], 200);
        }

        return Http::response([], 200);
    });

    $fleetAudit = new FleetAuditService();

    // 4a. Initial baseline creation via real syncSourceInventory(): existing patterns marked already known (NOT all First seen)
    $fleetAudit->syncSourceInventory(3600, 500, $t4InvPath, $t4BasePath, $t0);
    $initBase = PatternAnalyzer::loadBaseline($t4BasePath, 3600, $t0);
    $initRows = [
        ['source' => 'sw1.a.corp.test', 'level' => 4, 'timestamp' => '2026-12-28T20:00:01Z', 'message' => $oldMsg],
        ['source' => 'sw1.b.corp.test', 'level' => 4, 'timestamp' => '2026-12-28T20:00:02Z', 'message' => $oldMsg],
        ['source' => 'sw1.a.corp.test', 'level' => 4, 'timestamp' => '2026-12-28T20:00:03Z', 'message' => $oldMsg],
    ];
    $initAnoms = PatternAnalyzer::analyze($initRows, $initBase, [], $t0);
    $oldAnomInit = null;
    foreach ($initAnoms as $a) {
        if ($a['hash'] === $oldHash) {
            $oldAnomInit = $a;
        }
    }
    check132(
        isset($initBase[$oldHash]) && is_array($initBase[$oldHash]) && ($oldAnomInit === null || $oldAnomInit['is_new'] === false),
        'Task 4 (initial baseline): patterns in initial baseline are marked already known, not First seen'
    );

    // 4b. New pattern arrives at T+10m (sync #1) and is synced again at T+20m (sync #2) -> still First seen, first_seen not overwritten!
    $tSync1 = $t0 + 600;
    $tSync2 = $t0 + 1200;
    $syncRows[] = ['2026-12-28T20:10:01.000Z', 'sw1.a.corp.test', 3, $newMsg];
    $syncRows[] = ['2026-12-28T20:10:02.000Z', 'sw1.a.corp.test', 3, $newMsg];
    $fleetAudit->syncSourceInventory(3600, 500, $t4InvPath, $t4BasePath, $tSync1);
    $fleetAudit->syncSourceInventory(3600, 500, $t4InvPath, $t4BasePath, $tSync2);

    $afterTwoSyncs = PatternAnalyzer::loadBaseline($t4BasePath, 3600, $tSync2);
    check132(
        isset($afterTwoSyncs[$newHash]['first_seen']) && $afterTwoSyncs[$newHash]['first_seen'] === $tSync1,
        'Task 4 (two syncs): first_seen is set once on first observation and never overwritten by later syncs'
    );

    $checkRows = [
        ['source' => 'sw1.a.corp.test', 'level' => 3, 'timestamp' => '2026-12-28T20:20:01Z', 'message' => $newMsg],
        ['source' => 'sw1.a.corp.test', 'level' => 3, 'timestamp' => '2026-12-28T20:20:02Z', 'message' => $newMsg],
    ];
    $anomsAt20m = PatternAnalyzer::analyze($checkRows, $afterTwoSyncs, [], $tSync2);
    check132(
        count($anomsAt20m) === 1 && $anomsAt20m[0]['hash'] === $newHash && $anomsAt20m[0]['is_new'] === true,
        'Task 4 (two syncs): new pattern is still reported as First seen after two syncs (<24h)'
    );

    // 4c. After 25 hours -> NO LONGER First seen
    $t25h = $tSync1 + (25 * 3600);
    $anomsAt25h = PatternAnalyzer::analyze($checkRows, $afterTwoSyncs, [], $t25h);
    $newAnom25h = null;
    foreach ($anomsAt25h as $a) {
        if ($a['hash'] === $newHash) {
            $newAnom25h = $a;
        }
    }
    check132(
        $newAnom25h === null || $newAnom25h['is_new'] === false,
        'Task 4 (25h elapsed): pattern is no longer First seen after 25 hours'
    );

    // 4d. Conversion from v1.3.1 format (plain integer counts without first_seen)
    $v131Path = $tmpDir.'/v131-baseline.json';
    file_put_contents($v131Path, json_encode([
        'updated_at' => $t0,
        'range' => 3600,
        'patterns' => [$oldHash => 5, '123456789012' => 9],
    ]));
    $converted = PatternAnalyzer::loadBaseline($v131Path, 3600, $t0);
    $convAnoms = PatternAnalyzer::analyze($initRows, $converted, [], $t0);
    $convOld = null;
    foreach ($convAnoms as $a) {
        if ($a['hash'] === $oldHash) {
            $convOld = $a;
        }
    }
    check132(
        isset($converted[$oldHash]['count']) && $converted[$oldHash]['count'] === 5
            && isset($converted['123456789012']['count']) && $converted['123456789012']['count'] === 9
            && ($convOld === null || $convOld['is_new'] === false),
        'Task 4 (v1.3.1 conversion): legacy integer baseline converts cleanly as already known and preserves numeric hash key'
    );

    // 4e. 2000 most recently seen + numeric hash keys + range matching
    $t4BigPath = $tmpDir.'/t4-big-baseline.json';
    $bigBase = [];
    for ($i = 0; $i < 2050; $i++) {
        $k = $i === 2049 ? '987654321098' : sprintf('k%011x', $i);
        $bigBase[$k] = ['count' => $i + 1, 'first_seen' => $t0];
    }
    PatternAnalyzer::saveBaseline($bigBase, $t4BigPath, 3600, $t0);
    $reloadedBig = PatternAnalyzer::loadBaseline($t4BigPath, 3600, $t0);
    check132(
        count($reloadedBig) === 2000
            && ! isset($reloadedBig['k00000000000'])
            && isset($reloadedBig['987654321098'])
            && $reloadedBig['987654321098']['count'] === 2050
            && $reloadedBig['987654321098']['first_seen'] === $t0
            && PatternAnalyzer::loadBaseline($t4BigPath, 86400, $t0) === [],
        'Task 4 (LRU 2000 + numeric key + range): keeps 2000 newest entries, preserves numeric key and first_seen, enforces range'
    );
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    $exitCode = 1;
} finally {
    $app['config']->set('graylog_plugin', $origConfig);
    $app->useStoragePath($origStoragePath);
    SettingsStore::clearMemo();
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $it = is_dir($tmpDir) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) : [];
    foreach ($it as $fileInfo) {
        if ($fileInfo->isDir()) {
            @rmdir($fileInfo->getPathname());
        } else {
            @unlink($fileInfo->getPathname());
        }
    }
    @rmdir($tmpDir);
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "\nAll {$passed} v1.3.2 regression assertions passed.\n";
