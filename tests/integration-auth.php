<?php

declare(strict_types=1);

/**
 * Integration regression test against a real LibreNMS installation.
 *
 * Verifies that GraylogDataService::authorizedDevices() and canViewGlobalFleet()
 * fail closed for null/restricted users and strictly enforce LibreNMS's
 * Device::hasAccess() scope (including Device Group permissions).
 *
 * Runs entirely inside a rolled-back DB transaction so no test records persist.
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping LibreNMS integration auth test.\n";
    exit(0);
}

require_once $lnmsAutoload;
require_once __DIR__.'/../src/GraylogServiceProvider.php';
require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/CacheManager.php';
require_once __DIR__.'/../src/Services/PluginAuthorizer.php';
require_once __DIR__.'/../src/Services/EventNormalizer.php';
require_once __DIR__.'/../src/Services/PatternAnalyzer.php';
require_once __DIR__.'/../src/Services/AiEvidenceService.php';
require_once __DIR__.'/../src/Services/DeviceMatcher.php';
require_once __DIR__.'/../src/Services/GraylogClient.php';
require_once __DIR__.'/../src/Services/ServerRegistry.php';
require_once __DIR__.'/../src/Services/SourceInventoryStore.php';
require_once __DIR__.'/../src/Services/HistogramBuilder.php';
require_once __DIR__.'/../src/Services/DeviceLogService.php';
require_once __DIR__.'/../src/Services/TimelineService.php';
require_once __DIR__.'/../src/Services/FleetAuditService.php';
require_once __DIR__.'/../src/Services/FleetExplorerService.php';
require_once __DIR__.'/../src/Services/GraylogDataService.php';

$app = require $lnmsBootstrap;
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Facades\Permissions;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

$passed = 0;
function assertTrue(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

$service = new GraylogDataService();

// 1. Null user must fail closed
assertTrue($service->authorizedDevices(null) === [], 'authorizedDevices(null) fails closed with []');
assertTrue(GraylogDataService::canViewGlobalFleet(null) === false, 'canViewGlobalFleet(null) fails closed with false');

DB::beginTransaction();
try {
    $suffix = bin2hex(random_bytes(4));

    // Create two distinct locations (Romania vs Germany) to verify cross-location isolation
    $now = gmdate('Y-m-d H:i:s');
    $roLocId = DB::table('locations')->insertGetId(['location' => "GL-Romania-{$suffix}", 'timestamp' => $now]);
    $deLocId = DB::table('locations')->insertGetId(['location' => "GL-Germany-{$suffix}", 'timestamp' => $now]);

    // Create two enabled devices in different locations
    $allowedDev = new Device();
    $allowedDev->hostname = "gl-auth-allowed-{$suffix}.test";
    $allowedDev->disabled = 0;
    $allowedDev->status_reason = '';
    $allowedDev->location_id = $roLocId;
    $allowedDev->save();

    $deniedDev = new Device();
    $deniedDev->hostname = "gl-auth-denied-{$suffix}.test";
    $deniedDev->disabled = 0;
    $deniedDev->status_reason = '';
    $deniedDev->location_id = $deLocId;
    $deniedDev->save();

    // Create a restricted user (no global-read / admin role)
    $restricted = new User();
    $restricted->username = "gl_restricted_{$suffix}";
    $restricted->auth_type = 'mysql';
    $restricted->auth_id = (string) random_int(100000, 999999);
    $restricted->email = "gl_restricted_{$suffix}@example.test";
    $restricted->password = bcrypt('not-used');
    $restricted->save();
    $restricted->assignRole('user');

    Permissions::invalidateCache();

    // 2. Restricted user with zero grants must see zero devices (must NOT fail open!)
    $zeroIds = array_map(static fn (Device $d): int => (int) $d->device_id, $service->authorizedDevices($restricted));
    assertTrue($zeroIds === [], 'restricted user with no grants sees 0 devices');
    assertTrue(GraylogDataService::canViewGlobalFleet($restricted) === false, 'restricted user cannot view global fleet');

    // 3. Grant ONLY $allowedDev via a static DeviceGroup
    $group = new DeviceGroup();
    $group->name = "gl_test_group_{$suffix}";
    $group->type = 'static';
    $group->save();

    DB::table('device_group_device')->insert([
        'device_group_id' => $group->id,
        'device_id' => $allowedDev->device_id,
    ]);
    DB::table('devices_group_perms')->insert([
        'user_id' => $restricted->user_id,
        'device_group_id' => $group->id,
    ]);

    Permissions::invalidateCache();

    $groupIds = array_map(static fn (Device $d): int => (int) $d->device_id, $service->authorizedDevices($restricted));
    assertTrue(in_array((int) $allowedDev->device_id, $groupIds, true), 'restricted user sees device granted via DeviceGroup');
    assertTrue(! in_array((int) $deniedDev->device_id, $groupIds, true), 'restricted user does NOT see unauthorized device');
    assertTrue(count($groupIds) === 1, 'restricted user sees exactly 1 authorized device');

    // 3b. Cross-location isolation across Explorer facets, Fleet search, Gate, and Health RBAC
    $facets = $service->explorerFacets($restricted);
    $facetLocIds = array_column($facets['locations'] ?? [], 'id');
    assertTrue(in_array((int) $roLocId, $facetLocIds, true), 'restricted user sees authorized Romania location in Explorer facets');
    assertTrue(! in_array((int) $deLocId, $facetLocIds, true), 'restricted user does NOT see unauthorized Germany location in Explorer facets');

    $crossLocSearch = $service->searchFleet($restricted, Request::create('/plugin/graylog/explorer/search', 'GET', ['location_id' => $deLocId]));
    assertTrue((int) ($crossLocSearch['matched_devices_count'] ?? -1) === 0 && ($crossLocSearch['rows'] ?? null) === [], 'cross-location Explorer search for Germany returns 0 devices and 0 rows');

    assertTrue(Gate::forUser($restricted)->allows('view', $allowedDev) === true, 'Gate allows view on authorized Romania device');
    assertTrue(Gate::forUser($restricted)->allows('view', $deniedDev) === false, 'Gate denies view on unauthorized Germany device');
    assertTrue(PluginAuthorizer::canViewHealth($restricted) === false, 'restricted user cannot view Graylog infrastructure health');
    assertTrue(PluginAuthorizer::canManageIdentity($restricted) === false, 'restricted user cannot manage device identity mappings');

    // 3c. Shared interface IP isolation: two devices share an interface IP; user allowed only one must not get the shared IP or the other device's identifiers in any query
    $portAllowed = DB::table('ports')->insertGetId(['device_id' => $allowedDev->device_id, 'ifIndex' => 1, 'ifName' => 'eth0', 'ifDescr' => 'eth0']);
    $portDenied = DB::table('ports')->insertGetId(['device_id' => $deniedDev->device_id, 'ifIndex' => 1, 'ifName' => 'eth0', 'ifDescr' => 'eth0']);
    DB::table('ipv4_addresses')->insert([
        ['ipv4_address' => '192.168.88.1', 'ipv4_prefixlen' => 24, 'port_id' => $portAllowed],
        ['ipv4_address' => '192.168.88.1', 'ipv4_prefixlen' => 24, 'port_id' => $portDenied],
        ['ipv4_address' => '10.99.88.1', 'ipv4_prefixlen' => 32, 'port_id' => $portAllowed],
        ['ipv4_address' => '10.99.88.2', 'ipv4_prefixlen' => 32, 'port_id' => $portDenied],
    ]);
    CacheManager::invalidateAll();

    $matchAllowed = DeviceMatcher::matchDevice($allowedDev, '{}', true);
    $deviceQueryAllowed = DeviceMatcher::buildDeviceQuery($matchAllowed['candidates'], 'source', true);
    assertTrue(
        ! in_array('192.168.88.1', $matchAllowed['candidates'], true)
            && in_array('192.168.88.1', $matchAllowed['suppressed_aliases'], true)
            && in_array('10.99.88.1', $matchAllowed['candidates'], true),
        'shared interface IP 192.168.88.1 is suppressed while unique IP 10.99.88.1 is kept'
    );
    assertTrue(
        ! str_contains($deviceQueryAllowed, '192.168.88.1')
            && ! str_contains($deviceQueryAllowed, '10.99.88.2')
            && ! str_contains($deviceQueryAllowed, (string) $deniedDev->hostname),
        'device query for restricted user excludes shared interface IP and unauthorized device identifiers'
    );

    $capturedFleetQueries = [];
    $pluginRow = \App\Models\Plugin::query()->where('plugin_name', \LibreNMS\Plugins\Graylog\GraylogServiceProvider::NAME)->first();
    if ($pluginRow === null) {
        $pluginRow = new \App\Models\Plugin();
        $pluginRow->plugin_name = \LibreNMS\Plugins\Graylog\GraylogServiceProvider::NAME;
        $pluginRow->version = 2;
        $pluginRow->plugin_active = 1;
        $pluginRow->settings = [];
        $pluginRow->save();
    }
    SettingsStore::save([
        'url' => 'https://graylog.example.test:9000',
        'token' => 'test-token',
        'match_any_address' => true,
        'device_map' => '{}',
    ]);
    CacheManager::invalidateAll();
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(function (\Illuminate\Http\Client\Request $req) use (&$capturedFleetQueries) {
        if (str_contains($req->url(), '/api/search/messages')) {
            $capturedFleetQueries[] = (string) ($req->data()['query'] ?? '');

            return Http::response([
                'schema' => [['field' => 'timestamp'], ['field' => 'source'], ['field' => 'level'], ['field' => 'message']],
                'datarows' => [],
                'metadata' => ['total_results' => 0],
            ], 200);
        }

        return Http::response(['schema' => [], 'datarows' => []], 200);
    });

    $service->searchFleet($restricted, Request::create('/plugin/graylog/explorer/search', 'GET', ['range' => 3600]));
    $fleetQ = $capturedFleetQueries[0] ?? '';
    assertTrue(
        $fleetQ !== ''
            && str_contains($fleetQ, '10.99.88.1')
            && ! str_contains($fleetQ, '192.168.88.1')
            && ! str_contains($fleetQ, '10.99.88.2')
            && ! str_contains($fleetQ, (string) $deniedDev->hostname),
        'Explorer fleet query for restricted user includes allowed unique IP and excludes shared IP and denied device identifiers'
    );

    // 4. Admin user sees both devices and has global fleet access
    $admin = new User();
    $admin->username = "gl_admin_{$suffix}";
    $admin->auth_type = 'mysql';
    $admin->auth_id = (string) random_int(100000, 999999);
    $admin->email = "gl_admin_{$suffix}@example.test";
    $admin->password = bcrypt('not-used');
    $admin->save();
    $admin->assignRole('admin');

    Permissions::invalidateCache();

    $adminIds = array_map(static fn (Device $d): int => (int) $d->device_id, $service->authorizedDevices($admin));
    assertTrue(GraylogDataService::canViewGlobalFleet($admin) === true, 'admin user can view global fleet');
    assertTrue(
        in_array((int) $allowedDev->device_id, $adminIds, true) && in_array((int) $deniedDev->device_id, $adminIds, true),
        'admin user sees both test devices'
    );
} finally {
    DB::rollBack();
}

echo "\nAll {$passed} LibreNMS integration auth assertions passed.\n";
