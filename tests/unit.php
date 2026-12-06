<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/DeviceMatcher.php';
require_once __DIR__.'/../src/Services/GraylogClient.php';
require_once __DIR__.'/../src/Services/GraylogDataService.php';

use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

$passed = 0;
function check(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

// 1. SettingsStore normalization & sanitization
check(SettingsStore::normalizeAccessMode('read_write') === 'read_write', 'access_mode accepts read_write');
check(SettingsStore::normalizeAccessMode('READ_WRITE') === 'read_write', 'access_mode is case-insensitive');
check(SettingsStore::normalizeAccessMode('admin') === 'read_only', 'unknown access_mode defaults to read_only');
check(SettingsStore::sanitizeField('gl2_remote_ip') === 'gl2_remote_ip', 'sanitizeField keeps valid field');
check(SettingsStore::sanitizeField('source; DROP TABLE') === 'source', 'sanitizeField rejects unsafe chars');

// 2. GraylogClient URL normalization & read-only guard
check(GraylogClient::normalizeBaseUrl('https://graylog.local:9000/api/') === 'https://graylog.local:9000', 'strips trailing /api/');
check(GraylogClient::normalizeBaseUrl('https://graylog.local:9000/') === 'https://graylog.local:9000', 'strips trailing slash');

$roClient = new GraylogClient(['url' => 'https://graylog.local:9000', 'token' => 'abc', 'access_mode' => 'read_only']);
check($roClient->isConfigured() === true, 'client reports configured when url + token set');
check($roClient->isReadWrite() === false, 'read_only client reports isReadWrite=false');

$blocked = false;
try {
    $roClient->pauseStream('5f9a1b2c3d4e5f6a7b8c9d0e');
} catch (RuntimeException $e) {
    $blocked = str_contains($e->getMessage(), 'read-only mode');
}
check($blocked, 'read_only client blocks pauseStream write call');

$rwClient = new GraylogClient(['url' => 'https://graylog.local:9000', 'token' => 'abc', 'access_mode' => 'read_write']);
check($rwClient->isReadWrite() === true, 'read_write client reports isReadWrite=true');

// 3. Graylog 7 /api/search/messages schema + datarows parsing
$parsedMessages = GraylogClient::parseSearchMessagesResponse([
    'schema' => [
        ['column_type' => 'field', 'field' => 'timestamp'],
        ['column_type' => 'field', 'field' => 'source'],
        ['column_type' => 'field', 'field' => 'level'],
        ['column_type' => 'field', 'field' => 'facility'],
        ['column_type' => 'field', 'field' => 'message'],
        ['column_type' => 'field', 'field' => 'srcip'],
        ['column_type' => 'field', 'field' => 'action'],
    ],
    'datarows' => [
        ['2026-12-06T09:00:00.000Z', 'fw-edge-01', 3, 'local7', 'Deny TCP 10.0.0.5 -> 1.1.1.1:443', '10.0.0.5', 'deny'],
    ],
    'metadata' => [
        'total_results' => 42,
        'effective_timerange' => ['type' => 'absolute', 'from' => '2026-12-06T08:00:00.000Z', 'to' => '2026-12-06T09:00:00.000Z'],
    ],
]);
check(count($parsedMessages['rows']) === 1, 'parses 1 message row from Graylog 7 schema+datarows');
check($parsedMessages['total'] === 42, 'extracts total_results from metadata');
check($parsedMessages['rows'][0]['level'] === 3 && $parsedMessages['rows'][0]['level_name'] === 'Error', 'maps level 3 to Error');
check(($parsedMessages['rows'][0]['fields']['srcip'] ?? '') === '10.0.0.5', 'preserves extra structured field srcip');
check(($parsedMessages['rows'][0]['fields']['action'] ?? '') === 'deny', 'preserves extra structured field action');

// 4. Graylog 7 /api/search/aggregate schema + datarows parsing
$parsedAgg = GraylogClient::parseAggregateResponse([
    'schema' => [
        ['column_type' => 'grouping', 'field' => 'source', 'type' => 'string'],
        ['column_type' => 'metric', 'function' => 'count', 'type' => 'numeric'],
    ],
    'datarows' => [
        ['fw-edge-01', 1200],
        ['core-sw-01', 350],
    ],
    'metadata' => [],
]);
check(count($parsedAgg['rows']) === 2, 'parses 2 aggregate rows');
check(($parsedAgg['rows'][0]['source'] ?? '') === 'fw-edge-01' && ($parsedAgg['rows'][0]['count'] ?? 0) === 1200, 'maps aggregate columns accurately');

// 5. DeviceMatcher candidates, map override, Lucene query builder & OS quick filters
$map = DeviceMatcher::parseDeviceMap('{"42":"fw-edge-01","sw1.corp":["sw1","10.1.1.1"]}');
check(($map['42'] ?? '') === 'fw-edge-01', 'parses scalar device_map entry');
check(is_array($map['sw1.corp'] ?? null) && count($map['sw1.corp']) === 2, 'parses array device_map entry');

$mappedCands = DeviceMatcher::candidatesFromArray(['device_id' => 42, 'hostname' => '10.0.0.99'], $map);
check($mappedCands === ['fw-edge-01'], 'device_map overrides hostname/IP candidates');

$autoCands = DeviceMatcher::candidatesFromArray([
    'device_id' => 99,
    'hostname' => 'core-sw01.lab.local',
    'sysName' => 'core-sw01',
    'ip' => '192.168.4.10',
    'extra_ips' => ['127.0.0.1', '10.20.30.1', '::1'],
], [], true);
check(in_array('core-sw01.lab.local', $autoCands, true), 'includes full hostname');
check(in_array('core-sw01', $autoCands, true), 'includes short hostname');
check(in_array('10.20.30.1', $autoCands, true), 'includes extra non-loopback IP');
check(! in_array('127.0.0.1', $autoCands, true), 'excludes loopback IPv4');

$devClause = DeviceMatcher::buildDeviceQuery($autoCands, 'source', true);
check(str_contains($devClause, 'source:(') && str_contains($devClause, 'gl2_remote_ip:('), 'builds source + gl2_remote_ip clause');

$composed = DeviceMatcher::composeQuery($devClause, 'action:deny', 3);
check(str_contains($composed, 'AND (action:deny) AND level:<=3'), 'composes device + user query + level filter');

$fgFilters = DeviceMatcher::quickFiltersForOs('fortigate');
$fgIds = array_column($fgFilters, 'id');
check(in_array('fw_deny', $fgIds, true) && in_array('routing', $fgIds, true), 'FortiGate gets firewall + routing quick filters');

// 6. Deep link & histogram bucketing
$link = GraylogDataService::buildDeepLink('https://graylog.local:9000', 'source:"fw-edge-01"', ['type' => 'relative', 'from' => 3600], ['stream1']);
check(str_starts_with($link, 'https://graylog.local:9000/search?') && str_contains($link, 'relative=3600') && str_contains($link, 'streams=stream1'), 'builds Graylog 7 search deep link');

$histo = GraylogDataService::buildHistogramFromRows([
    ['timestamp' => '2026-12-06T09:01:00Z', 'level' => 3],
    ['timestamp' => '2026-12-06T09:02:00Z', 'level' => 4],
    ['timestamp' => '2026-12-06T09:03:00Z', 'level' => 6],
], 3600);
check(count($histo) === 1 && $histo[0]['error'] === 1 && $histo[0]['warning'] === 1 && $histo[0]['info'] === 1, 'buckets severity counts accurately');

echo "\nAll {$passed} unit assertions passed.\n";
