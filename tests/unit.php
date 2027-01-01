<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/CacheManager.php';
require_once __DIR__.'/../src/Services/PluginAuthorizer.php';
require_once __DIR__.'/../src/Services/DeviceMatcher.php';
require_once __DIR__.'/../src/Services/EventNormalizer.php';
require_once __DIR__.'/../src/Services/EventIngestionService.php';
require_once __DIR__.'/../src/Services/AiEvidenceService.php';
require_once __DIR__.'/../src/Services/PatternAnalyzer.php';
require_once __DIR__.'/../src/Services/GraylogClient.php';
require_once __DIR__.'/../src/Services/ServerRegistry.php';
require_once __DIR__.'/../src/Services/SourceInventoryStore.php';
require_once __DIR__.'/../src/Services/HistogramBuilder.php';
require_once __DIR__.'/../src/Services/DeviceLogService.php';
require_once __DIR__.'/../src/Services/TimelineService.php';
require_once __DIR__.'/../src/Services/FleetAuditService.php';
require_once __DIR__.'/../src/Services/FleetExplorerService.php';
require_once __DIR__.'/../src/Services/GraylogDataService.php';

use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceLogService;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\EventIngestionService;
use LibreNMS\Plugins\Graylog\Services\EventNormalizer;
use LibreNMS\Plugins\Graylog\Services\FleetAuditService;
use LibreNMS\Plugins\Graylog\Services\FleetExplorerService;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\HistogramBuilder;
use LibreNMS\Plugins\Graylog\Services\PatternAnalyzer;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\ServerRegistry;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Services\SourceInventoryStore;
use LibreNMS\Plugins\Graylog\Services\TimelineService;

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
check($parsedMessages['total'] === 42, 'extracts total_results from metadata when explicitly present');
$parsedNoTotal = GraylogClient::parseSearchMessagesResponse([
    'schema' => [['column_type' => 'field', 'field' => 'timestamp'], ['column_type' => 'field', 'field' => 'source'], ['column_type' => 'field', 'field' => 'message']],
    'datarows' => [['2026-12-06T09:00:00.000Z', 'fw-edge-01', 'hello']],
    'metadata' => ['effective_timerange' => ['from' => '2026-12-06T08:00:00.000Z', 'to' => '2026-12-06T09:00:00.000Z']],
]);
check($parsedNoTotal['total'] === null, 'returns total=null (never row count) when Graylog omits total_results');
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
check(count($histo) === 3 && $histo[0]['error'] === 1 && $histo[1]['warning'] === 1 && $histo[2]['info'] === 1, 'adaptive histogram splits short 2-minute burst into fine bars');

// 7. v0.2.0 "-" placeholder filtering, subsystem extraction & AOS7 quick filters
$normAos = GraylogClient::normalizeMessageRecord([
    'timestamp' => '2026-12-06T13:03:49.000Z',
    'source' => 'switch0-7',
    'level' => 4,
    'facility' => 'local0',
    'message' => 'switch0-7 swlogd ipni dos WARN: VRF 0: DoS type invalid ip from 0.0.0.0/bc:24:11:87:46:77 on port 2/1/23',
    'action' => '-',
    'srcip' => '-',
    'gl2_remote_port' => 514,
]);
check(! isset($normAos['fields']['action']) && ! isset($normAos['fields']['srcip']), 'strips Graylog "-" placeholder fields');
check(($normAos['fields']['gl2_remote_port'] ?? 0) === 514, 'keeps non-placeholder structured fields');
check($normAos['subsystem'] === 'ipni/dos', 'extracts OmniSwitch swlogd ipni/dos subsystem');

check(GraylogClient::extractSubsystem('switch0-7 swlogd flashManager Main INFO: flashMgrValidateImage_exec: valid') === 'flashManager', 'extracts flashManager subsystem');
check(GraylogClient::extractSubsystem('switch0-7 sshd-session[31460] Received publickey for root') === 'sshd-session', 'extracts sshd-session daemon');
check(GraylogClient::extractSubsystem('%BGP-5-ADJCHANGE: neighbor 10.0.0.1 Up') === 'BGP', 'extracts Cisco BGP mnemonic');
check(GraylogClient::extractSubsystem('fw log', ['type' => 'traffic', 'subtype' => 'forward']) === 'traffic/forward', 'extracts FortiGate type/subtype');

$aosFilters = DeviceMatcher::quickFiltersForOs('aos7');
$aosIds = array_column($aosFilters, 'id');
check(in_array('aos_custlog', $aosIds, true) && in_array('aos_no_noise', $aosIds, true) && in_array('aos_dos', $aosIds, true) && in_array('aos_arp', $aosIds, true), 'AOS7 gets CUSTLOG + OmniSwitch quick filters');

// 8. v0.3.0 OmniSwitch RFC5424 + Custom Quick Filters
check(
    GraylogClient::extractSubsystem('2016-10-11T13:21:00+09:30 6900 swlog - - - AAA Switch-Access debug1(6) In aaaSnapshot:3540') === 'AAA/Switch-Access',
    'extracts OmniSwitch RFC5424 swlog subsystem'
);

$sanitizedCustom = SettingsStore::sanitizeCustomFilters([
    ['label' => 'My BGP', 'query' => 'bgp', 'level' => '', 'os' => 'aos7, routeros'],
    ['label' => 'Only Errors', 'query' => '', 'level' => '3', 'os' => '*'],
    ['label' => '', 'query' => 'ignored', 'level' => '', 'os' => ''],
]);
check(count($sanitizedCustom) === 2, 'sanitizeCustomFilters keeps valid filters and drops empty label');

$mergedAos = DeviceMatcher::quickFiltersForOs('aos7', $sanitizedCustom, false);
check(count($mergedAos) === 2 && $mergedAos[0]['label'] === 'My BGP' && $mergedAos[1]['label'] === 'Only Errors', 'applies OS-scoped and wildcard custom filters when built-ins disabled');

$mergedLinux = DeviceMatcher::quickFiltersForOs('linux', $sanitizedCustom, false);
check(count($mergedLinux) === 1 && $mergedLinux[0]['label'] === 'Only Errors', 'excludes custom filters not matching device OS');

$subSummary = GraylogDataService::summarizeSubsystems([
    ['subsystem' => 'flashManager', 'level' => 6],
    ['subsystem' => 'flashManager', 'level' => 6],
    ['subsystem' => 'ipni/dos', 'level' => 4],
]);
check(count($subSummary) === 2 && $subSummary[0]['name'] === 'flashManager' && $subSummary[0]['count'] === 2, 'summarizes subsystems sorted by count');

$sevAgg = GraylogDataService::summarizeSeverityAggregate([
    ['level' => 3, 'count' => 2],
    ['level' => 4, 'count' => 15],
    ['level' => 6, 'count' => 100],
]);
check($sevAgg['error'] === 2 && $sevAgg['warning'] === 15 && $sevAgg['info'] === 100 && $sevAgg['total'] === 117, 'summarizes full-window severity aggregate');

// 9. v0.3.1 Fail-closed device authorization checks
$svc = new GraylogDataService();
check($svc->authorizedDevices(null) === [], 'authorizedDevices(null) fails closed');
check(GraylogDataService::canViewGlobalFleet(null) === false, 'canViewGlobalFleet(null) fails closed');

// 10. v0.4.0 Local cached SourceInventoryStore & batched candidate chunking
$chunks = GraylogDataService::chunkCandidates(['SW1', 'sw1', '  ', 'SW2', 'SW3', 'SW4', 'SW5'], 2);
check(count($chunks) === 3 && $chunks[0] === ['SW1', 'SW2'] && $chunks[2] === ['SW5'], 'chunkCandidates deduplicates case-insensitively and chunks cleanly');

$tmpInv = sys_get_temp_dir().'/librenms-graylog-test-inv-'.getmypid().'.json';
@unlink($tmpInv);
check(SourceInventoryStore::read(3600, 900, $tmpInv) === null, 'SourceInventoryStore::read returns null when file missing');
$wrote = SourceInventoryStore::write(
    3600,
    'source',
    ['ro-core-01' => ['source' => 'RO-CORE-01', 'count' => 420]],
    ['ro-core-01' => 5],
    false,
    $tmpInv
);
check($wrote === true, 'SourceInventoryStore::write atomically persists inventory JSON');
$loaded = SourceInventoryStore::read(3600, 900, $tmpInv);
check(
    is_array($loaded)
        && ($loaded['sources']['ro-core-01']['count'] ?? 0) === 420
        && ($loaded['errors']['ro-core-01'] ?? 0) === 5
        && ($loaded['truncated'] ?? true) === false,
    'SourceInventoryStore::read loads matching range inventory'
);
check(SourceInventoryStore::read(86400, 900, $tmpInv) === null, 'SourceInventoryStore::read returns null on range mismatch');
check(SourceInventoryStore::read(3600, -1, $tmpInv) === null, 'SourceInventoryStore::read returns null when expired');
@unlink($tmpInv);

// 11. v0.4.1 Full-window server-side histogram with empty quiet-period buckets
$aggHisto = GraylogDataService::buildHistogramFromAggregate(
    [
        ['timestamp' => '2026-12-08T00:00:00.000Z', 'level' => 3, 'count' => 120],
        ['timestamp' => '2026-12-08T00:00:00.000Z', 'level' => 6, 'count' => 880],
        ['timestamp' => '2026-12-08T12:00:00.000Z', 'level' => 4, 'count' => 5000],
        ['timestamp' => '2026-12-08T23:30:00.000Z', 'level' => 6, 'count' => 44000],
    ],
    ['type' => 'absolute', 'from' => '2026-12-08T00:00:00.000Z', 'to' => '2026-12-08T23:59:59.000Z'],
    86400
);
$bucketSum = array_sum(array_column($aggHisto['buckets'], 'total'));
$emptyBuckets = count(array_filter($aggHisto['buckets'], static fn (array $b): bool => $b['total'] === 0));
check(
    $aggHisto['severity_totals']['total'] === 50000
        && $aggHisto['severity_totals']['error'] === 120
        && $aggHisto['severity_totals']['warning'] === 5000
        && $aggHisto['severity_totals']['info'] === 44880,
    'buildHistogramFromAggregate computes full-window severity totals accurately'
);
check($bucketSum === 50000, 'histogram bucket totals match full-window severity total');
check(count($aggHisto['buckets']) === 48 && $emptyBuckets === 45, '24h histogram pre-populates empty buckets for quiet periods');

// 12. v0.5.0 P0 fail-closed empty device scope & adversarial Lucene query validation
check(DeviceMatcher::composeQuery('', 'action:deny') === '', 'composeQuery fails closed on empty deviceClause');
check(DeviceMatcher::composeQuery('   ', '') === '', 'composeQuery never falls back to wildcard *');

$adversarialQueries = [
    ') OR * OR (',
    'foo) OR source:* OR (bar',
    'foo" ) OR * OR ("bar',
    'unclosed (paren',
    'unclosed "quote',
    'trailing escape \\',
    'OR source:*',
    'foo AND',
    'level:[1 TO 3',
];
foreach ($adversarialQueries as $badQ) {
    $v = DeviceMatcher::validateUserQuery($badQ);
    check($v['ok'] === false, "rejects adversarial query: {$badQ}");
    check(DeviceMatcher::composeQuery('source:("ro-sw1")', $badQ) === '', "composeQuery fails closed on adversarial query: {$badQ}");
}

$validQueries = [
    '((bgp OR ospf) AND "has ) inside quotes")',
    'NOT "flashManager" AND level:<=4',
    'action:(deny OR drop)',
    'message:"escaped \\"quote\\""',
];
foreach ($validQueries as $goodQ) {
    $v = DeviceMatcher::validateUserQuery($goodQ);
    check($v['ok'] === true, "accepts valid balanced Lucene query: {$goodQ}");
}

// 13. v0.5.0 P1 duplicate short hostname detection & canonical match metadata
$fleetDevices = [
    ['device_id' => 1, 'hostname' => 'switch01.romania.example.com', 'sysName' => 'switch01', 'ip' => '10.1.0.1'],
    ['device_id' => 2, 'hostname' => 'switch01.germany.example.com', 'sysName' => 'switch01', 'ip' => '10.2.0.1'],
    ['device_id' => 3, 'hostname' => 'switch01.china.example.com', 'sysName' => 'switch01', 'ip' => '10.3.0.1'],
    ['device_id' => 4, 'hostname' => 'unique-core.romania.example.com', 'sysName' => 'unique-core', 'ip' => '10.1.0.2'],
];
$ambiguous = DeviceMatcher::detectAmbiguousAliases($fleetDevices);
check(($ambiguous['switch01'] ?? 0) === 3, 'detectAmbiguousAliases flags duplicate short hostname across 3 sites');
check(! isset($ambiguous['unique-core']), 'detectAmbiguousAliases keeps unique short hostname');

$roMatch = DeviceMatcher::matchDeviceArray($fleetDevices[0], [], true, $ambiguous);
check(! in_array('switch01', $roMatch['candidates'], true), 'ambiguous short hostname is excluded from candidates');
check(in_array('switch01.romania.example.com', $roMatch['candidates'], true) && in_array('10.1.0.1', $roMatch['candidates'], true), 'FQDN and IP remain in candidates');
check(in_array('switch01', $roMatch['suppressed_aliases'], true), 'suppressed_aliases records skipped ambiguous short hostname');
check($roMatch['method'] === 'fqdn+ip' && $roMatch['confidence'] === 'high', 'reports canonical match method and confidence');

$explicitMatch = DeviceMatcher::matchDeviceArray($fleetDevices[0], ['1' => 'ro-switch01-syslog'], true, $ambiguous);
check($explicitMatch['candidates'] === ['ro-switch01-syslog'] && $explicitMatch['method'] === 'device_map' && $explicitMatch['confidence'] === 'explicit', 'explicit device_map takes highest priority');

// 14. v0.5.1 P1 explicit audit states (never classify devices as silent during Graylog failure/truncation/missing mapping)
$stActive = GraylogDataService::classifyDeviceAuditState(42, ['ro-sw1'], false, false);
check($stActive['state'] === GraylogDataService::AUDIT_ACTIVE, 'classifies device with logs as active');

$stSilent = GraylogDataService::classifyDeviceAuditState(0, ['ro-sw1'], false, false);
check($stSilent['state'] === GraylogDataService::AUDIT_SILENT, 'classifies device with 0 logs and healthy Graylog as silent');

$stOutage = GraylogDataService::classifyDeviceAuditState(0, ['ro-sw1'], true, false);
check($stOutage['state'] === GraylogDataService::AUDIT_GRAYLOG_UNAVAILABLE, 'never classifies device as silent when Graylog aggregation failed');

$stIncomplete = GraylogDataService::classifyDeviceAuditState(0, ['ro-sw1'], false, true);
check($stIncomplete['state'] === GraylogDataService::AUDIT_INCOMPLETE_RESULTS, 'never classifies device as silent when search results are incomplete');

$stNoMap = GraylogDataService::classifyDeviceAuditState(0, [], false, false);
check($stNoMap['state'] === GraylogDataService::AUDIT_MAPPING_MISSING, 'never classifies device as silent when device mapping is missing');

$deniedOverview = $svc->fleetOverview(null, 3600);
check($deniedOverview['auditStatus'] === GraylogDataService::AUDIT_PERMISSION_DENIED, 'fleetOverview(null) reports permission_denied auditStatus');

// 15. v0.6.0 Additional P1/P2 audit fixes
// 15a. Cache fingerprint includes server URL, stream filters, and source field
$fp1 = GraylogDataService::cacheFingerprint('https://gl1.local:9000', ['s1', 's2'], 'source');
$fp2 = GraylogDataService::cacheFingerprint('https://gl1.local:9000', ['s2', 's1'], 'source');
$fp3 = GraylogDataService::cacheFingerprint('https://gl2.local:9000', ['s1', 's2'], 'source');
$fp4 = GraylogDataService::cacheFingerprint('https://gl1.local:9000', ['s1'], 'source');
check($fp1 === $fp2 && $fp1 !== $fp3 && $fp1 !== $fp4, 'cacheFingerprint varies by server URL and stream list, order-independent');

// 15b. Absolute time window validation & max duration bound
$absOk = GraylogDataService::validateAbsoluteTimerange('2026-12-08T00:00:00Z', '2026-12-08T06:00:00Z');
check($absOk['ok'] === true && $absOk['duration'] === 21600, 'validateAbsoluteTimerange accepts valid 6h window');
check(GraylogDataService::validateAbsoluteTimerange('not-a-date', '2026-12-08T06:00:00Z')['ok'] === false, 'validateAbsoluteTimerange rejects invalid date');
check(GraylogDataService::validateAbsoluteTimerange('2026-12-08T06:00:00Z', '2026-12-08T00:00:00Z')['ok'] === false, 'validateAbsoluteTimerange rejects inverted range');
check(GraylogDataService::validateAbsoluteTimerange('2026-01-01T00:00:00Z', '2026-12-08T00:00:00Z')['ok'] === false, 'validateAbsoluteTimerange enforces 30-day max duration');

// 15c. Case-insensitive source count merging
$mergedSrc = [];
GraylogDataService::mergeSourceCount($mergedSrc, 'RO-CORE-01', 100);
GraylogDataService::mergeSourceCount($mergedSrc, 'ro-core-01', 50);
check(($mergedSrc['ro-core-01']['count'] ?? 0) === 150 && count($mergedSrc['ro-core-01']['variants'] ?? []) === 2, 'mergeSourceCount sums mixed-case counts instead of overwriting');

// 15d. Malformed API response schema validation
$badMsg = GraylogClient::parseSearchMessagesResponse(['unexpected' => true]);
check($badMsg['error'] !== null, 'parseSearchMessagesResponse rejects unexpected schema');
$badAgg = GraylogClient::parseAggregateResponse(['unexpected' => true]);
check($badAgg['error'] !== null, 'parseAggregateResponse rejects unexpected schema');

// 15e. Separate unknown severity bucket
$sevWithUnk = GraylogDataService::summarizeSeverityAggregate([
    ['level' => 3, 'count' => 2],
    ['level' => null, 'count' => 7],
    ['level' => '-', 'count' => 3],
    ['level' => 6, 'count' => 5],
]);
check($sevWithUnk['error'] === 2 && $sevWithUnk['info'] === 5 && $sevWithUnk['unknown'] === 10 && $sevWithUnk['total'] === 17, 'missing/non-numeric severity is classified as unknown instead of info');

// 15f. Firewall deny filter excludes close and uses unquoted utmaction:blocked
$fgFilters2 = DeviceMatcher::quickFiltersForOs('fortigate');
$fwDeny = null;
foreach ($fgFilters2 as $f) {
    if ($f['id'] === 'fw_deny') {
        $fwDeny = $f['query'];
    }
}
check($fwDeny !== null && ! str_contains($fwDeny, 'close') && str_contains($fwDeny, 'utmaction:blocked') && ! str_contains($fwDeny, '"utmaction:blocked"'), 'fw_deny omits close and uses unquoted utmaction:blocked');

// 15g. Strict device_map JSON validation
check(DeviceMatcher::validateDeviceMapJson('{"42":"fw-01","sw1":["a","b"]}')['ok'] === true, 'validateDeviceMapJson accepts valid map');
check(DeviceMatcher::validateDeviceMapJson('{bad json')['ok'] === false, 'validateDeviceMapJson rejects malformed JSON');
check(DeviceMatcher::validateDeviceMapJson('["not","object"]')['ok'] === false, 'validateDeviceMapJson rejects JSON array');
check(DeviceMatcher::validateDeviceMapJson('{"42":123}')['ok'] === false, 'validateDeviceMapJson rejects non-string map values');

// 16. v0.7.0 EventNormalizer, Port-level variants, Remediation hints, and PatternAnalyzer
check(EventNormalizer::classify('%LINK-3-UPDOWN: Interface GigabitEthernet1/0/48, changed state to down') === 'interface.down', 'classifies Cisco link down as interface.down');
check(EventNormalizer::classify('%BGP-5-ADJCHANGE: neighbor 10.0.0.1 Down BGP Notification') === 'routing.bgp.down', 'classifies BGP Down as routing.bgp.down');
check(EventNormalizer::classify('switch01 swlogd STP WARN: STP topology change detected on port 1/1/48') === 'security.loop.detected', 'classifies OmniSwitch STP event as security.loop.detected');
check(EventNormalizer::classify('MACFLAP: MAC address 00:11:22:33:44:55 flapping between port 1/1/10 and 1/1/12') === 'security.mac.flap', 'classifies MAC flap as security.mac.flap');
check(EventNormalizer::classify('FortiGate IPsec VPN tunnel phase1 failed peer-dead') === 'vpn.tunnel.down', 'classifies VPN failure as vpn.tunnel.down');
check(EventNormalizer::extractInterface('%LINK-3-UPDOWN: Interface GigabitEthernet1/0/48, changed state to down') === 'GigabitEthernet1/0/48', 'extracts Cisco GigabitEthernet1/0/48');
check(EventNormalizer::extractInterface('switch0-7 swlogd ipni dos WARN: DoS on port 2/1/23') === '2/1/23', 'extracts OmniSwitch 2/1/23');
check(EventNormalizer::extractInterface('FortiGate link down on port12') === 'port12', 'extracts Fortinet port12');

$ciscoPortVars = EventNormalizer::portSearchVariants('GigabitEthernet1/0/48');
check(in_array('GigabitEthernet1/0/48', $ciscoPortVars, true) && in_array('Gi1/0/48', $ciscoPortVars, true) && in_array('1/0/48', $ciscoPortVars, true), 'generates Cisco long, short, and slot/port variants');
check(str_contains(EventNormalizer::syslogRemediationHint('aos8'), 'swlog output socket'), 'returns OmniSwitch remediation hint');

$tpl1 = PatternAnalyzer::fingerprint('switch0-7 swlogd ipni dos WARN: DoS from 10.1.2.3/bc:24:11:87:46:77 on port 2/1/23');
$tpl2 = PatternAnalyzer::fingerprint('switch0-7 swlogd ipni dos WARN: DoS from 10.9.8.7/aa:bb:cc:dd:ee:ff on port 1/1/12');
check($tpl1 === $tpl2, 'PatternAnalyzer::fingerprint normalizes IPs, MACs, and ports to identical template');

$h = PatternAnalyzer::hash($tpl1);
$anoms = PatternAnalyzer::analyze([
    ['source' => 'sw1', 'level' => 4, 'timestamp' => '2026-12-08T10:00:00Z', 'message' => 'switch0-7 swlogd ipni dos WARN: DoS from 10.1.2.3/bc:24:11:87:46:77 on port 2/1/23'],
    ['source' => 'sw2', 'level' => 4, 'timestamp' => '2026-12-08T10:01:00Z', 'message' => 'switch0-7 swlogd ipni dos WARN: DoS from 10.9.8.7/aa:bb:cc:dd:ee:ff on port 1/1/12'],
    ['source' => 'sw3', 'level' => 4, 'timestamp' => '2026-12-08T10:02:00Z', 'message' => 'switch0-7 swlogd ipni dos WARN: DoS from 10.5.5.5/11:22:33:44:55:66 on port 1/1/14'],
    ['source' => 'sw3', 'level' => 4, 'timestamp' => '2026-12-08T10:03:00Z', 'message' => 'switch0-7 swlogd ipni dos WARN: DoS from 10.5.5.6/11:22:33:44:55:67 on port 1/1/15'],
], [$h => 1]);
check(count($anoms) === 1 && $anoms[0]['change_pct'] === 300 && $anoms[0]['affected_sources'] === 3, 'PatternAnalyzer detects +300% multi-device anomaly spike');

$ignored = PatternAnalyzer::analyze([
    ['source' => 'sw1', 'level' => 4, 'timestamp' => '2026-12-08T10:00:00Z', 'message' => 'switch0-7 swlogd ipni dos WARN: DoS from 10.1.2.3/bc:24:11:87:46:77 on port 2/1/23'],
    ['source' => 'sw2', 'level' => 4, 'timestamp' => '2026-12-08T10:01:00Z', 'message' => 'switch0-7 swlogd ipni dos WARN: DoS from 10.9.8.7/aa:bb:cc:dd:ee:ff on port 1/1/12'],
], [$h => 1], [$h]);
check($ignored === [], 'PatternAnalyzer respects ignored pattern hashes');

// 17. v0.8.0 Config change actor extraction & idempotent event ingestion
$actor = EventNormalizer::extractConfigChangeActor('%SYS-5-CONFIG_I: Configured from ssh by network-admin (10.42.1.50)');
check(
    $actor['user'] === 'network-admin' && $actor['method'] === 'SSH' && $actor['source_ip'] === '10.42.1.50',
    'extractConfigChangeActor extracts user, method, and source IP'
);

$normHook = EventIngestionService::normalizeWebhookEvent([
    'event_definition_title' => 'BGP Session Down',
    'event' => [
        'id' => '01JGRAYLOGEVENT0001',
        'source' => 'graylog-node-01.example.test',
        'message' => 'BGP peer 10.0.0.1 disconnected',
        'priority' => 3,
        'fields' => ['librenms_device_id' => 42],
    ],
]);
check(
    $normHook['event_id'] === '01JGRAYLOGEVENT0001'
        && $normHook['device_id'] === 42
        && $normHook['priority'] === 3
        && $normHook['priority_label'] === 'High'
        && $normHook['source'] === '',
    'normalizeWebhookEvent extracts event_id, priority, librenms_device_id and ignores event.source'
);
$hintsGb = EventIngestionService::extractEventDeviceHints(['event' => [
    'source' => 'graylog-node-01.example.test',
    'group_by_fields' => ['source' => 'sw-a.example.test'],
    'fields' => ['source' => 'sw-b.example.test'],
]], 'source');
check($hintsGb['source'] === 'sw-a.example.test' && $hintsGb['source_origin'] === 'group_by_fields.source', 'extractEventDeviceHints prefers group_by_fields over fields');
$hintsCustom = EventIngestionService::extractEventDeviceHints(['event' => [
    'source' => 'graylog-node-01.example.test',
    'group_by_fields' => ['host' => 'custom-sw.example.test', 'source' => 'fallback-sw.example.test'],
]], 'host');
check($hintsCustom['source'] === 'custom-sw.example.test' && $hintsCustom['source_origin'] === 'group_by_fields.host', 'extractEventDeviceHints prefers configured source field');
$hintsBlOk = EventIngestionService::extractEventDeviceHints([
    'event' => ['source' => 'graylog-node-01.example.test'],
    'backlog' => [['source' => 'sw-c.example.test'], ['source' => 'SW-C.EXAMPLE.TEST']],
], 'source');
check($hintsBlOk['source'] === 'sw-c.example.test' && $hintsBlOk['source_origin'] === 'backlog', 'extractEventDeviceHints uses consistent backlog source');
$hintsBlMix = EventIngestionService::extractEventDeviceHints([
    'event' => ['source' => 'sw-c.example.test'],
    'backlog' => [['source' => 'sw-c.example.test'], ['source' => 'sw-d.example.test']],
], 'source');
check($hintsBlMix['source'] === '' && $hintsBlMix['source_origin'] === 'none', 'extractEventDeviceHints returns empty on mixed backlog sources');
check(EventIngestionService::mapPriority(4)['label'] === 'Critical', 'mapPriority maps 4 to Critical');
check(EventIngestionService::mapPriority(3)['label'] === 'High', 'mapPriority maps 3 to High');
check(EventIngestionService::mapPriority(2)['label'] === 'Medium', 'mapPriority maps 2 to Medium');
check(EventIngestionService::mapPriority(1)['label'] === 'Low', 'mapPriority maps 1 to Low');
check(EventIngestionService::mapPriority(0)['label'] === 'Info', 'mapPriority maps 0 to Info');
check(EventIngestionService::mapPriority(9)['severity'] === EventIngestionService::mapPriority(4)['severity'], 'mapPriority maps unknown priority >4 to Error');

$tmpDedup = sys_get_temp_dir().'/librenms-graylog-dedup-test-'.getmypid().'.json';
@unlink($tmpDedup);
$ingester = new EventIngestionService();
$first = $ingester->ingestSingleEvent([
    'event' => ['id' => '01JGRAYLOGEVENT0001', 'source' => 'RO-CORE-01', 'message' => 'BGP down', 'priority' => 3],
], [], $tmpDedup);
$second = $ingester->ingestSingleEvent([
    'event' => ['id' => '01JGRAYLOGEVENT0001', 'source' => 'RO-CORE-01', 'message' => 'BGP down', 'priority' => 3],
], [], $tmpDedup);
check($first['status'] === 'ingested' && $second['status'] === 'duplicate_skipped', 'EventIngestionService deduplicates Graylog events idempotently by event ID');
@unlink($tmpDedup);
@unlink($tmpDedup.'.lock');

// 17b. v1.4.1 Two-process concurrent ingestion & flock timeout (busy)
$tmpConcDir = sys_get_temp_dir().'/librenms-graylog-conc-'.getmypid().'-'.bin2hex(random_bytes(3));
@mkdir($tmpConcDir, 0775, true);
$concDedup = $tmpConcDir.'/ingested-events.json';
$concLog = $tmpConcDir.'/written-events.log';
$workerScript = $tmpConcDir.'/worker.php';
$repoRootEsc = var_export(realpath(__DIR__.'/..'), true);
$workerCode = <<<'PHP'
<?php
declare(strict_types=1);
namespace LibreNMS\Enum {
    enum Severity: int { case Unknown = 0; case Ok = 1; case Info = 2; case Notice = 3; case Warning = 4; case Error = 5; }
}
namespace App\Models {
    use LibreNMS\Enum\Severity;
    class Eventlog {
        public static string $outFile = '';
        public static int $delayUs = 80000;
        public static function log(string $text, mixed $device = null, ?string $type = null, Severity $severity = Severity::Info): void {
            if (self::$delayUs > 0) {
                usleep(self::$delayUs);
            }
            file_put_contents(self::$outFile, $text."\n", FILE_APPEND | LOCK_EX);
        }
    }
}
namespace {
    require_once REPO_ROOT.'/src/Services/AiEvidenceService.php';
    require_once REPO_ROOT.'/src/Services/EventIngestionService.php';
    \App\Models\Eventlog::$outFile = $argv[2];
    $timeout = isset($argv[3]) ? (float) $argv[3] : 5.0;
    $svc = new \LibreNMS\Plugins\Graylog\Services\EventIngestionService();
    $res = $svc->ingestSingleEvent([
        'event' => [
            'id' => '01JCONCURRENTEVENT01',
            'source' => 'RO-CORE-01',
            'message' => 'BGP peer flap',
            'priority' => 3,
        ],
    ], [], $argv[1], $timeout);
    echo json_encode($res);
}
PHP;
file_put_contents($workerScript, str_replace('REPO_ROOT', $repoRootEsc, $workerCode));

$cmdWorker = PHP_BINARY.' '.escapeshellarg($workerScript).' '.escapeshellarg($concDedup).' '.escapeshellarg($concLog);
$spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$p1 = proc_open($cmdWorker, $spec, $pipes1);
$p2 = proc_open($cmdWorker, $spec, $pipes2);
$out1 = is_resource($p1) ? (string) stream_get_contents($pipes1[1]) : '';
$out2 = is_resource($p2) ? (string) stream_get_contents($pipes2[1]) : '';
foreach ([$pipes1, $pipes2] as $pp) {
    foreach ($pp as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
}
if (is_resource($p1)) {
    proc_close($p1);
}
if (is_resource($p2)) {
    proc_close($p2);
}
$r1 = json_decode(trim($out1), true);
$r2 = json_decode(trim($out2), true);
$statuses = [is_array($r1) ? ($r1['status'] ?? '') : '', is_array($r2) ? ($r2['status'] ?? '') : ''];
sort($statuses);
$writtenLines = is_file($concLog) ? array_values(array_filter(explode("\n", trim((string) file_get_contents($concLog))))) : [];
check(
    $statuses === ['duplicate_skipped', 'ingested'] && count($writtenLines) === 1,
    'EventIngestionService concurrent two-process ingestion creates exactly 1 entry and skips the duplicate'
);

// Lock timeout returns ok=false, status=busy without writing
$busyLockFp = fopen($concDedup.'.lock', 'c+');
$gotLock = is_resource($busyLockFp) && flock($busyLockFp, LOCK_EX);
$busyCmd = PHP_BINARY.' '.escapeshellarg($workerScript).' '.escapeshellarg($concDedup).' '.escapeshellarg($concLog).' 0.15';
$busyOut = (string) shell_exec($busyCmd);
if (is_resource($busyLockFp)) {
    flock($busyLockFp, LOCK_UN);
    fclose($busyLockFp);
}
$busyRes = json_decode(trim($busyOut), true);
$writtenLinesAfterBusy = is_file($concLog) ? array_values(array_filter(explode("\n", trim((string) file_get_contents($concLog))))) : [];
check(
    $gotLock && is_array($busyRes) && ($busyRes['ok'] ?? true) === false && ($busyRes['status'] ?? '') === 'busy' && count($writtenLinesAfterBusy) === 1,
    'EventIngestionService returns ok=false, status=busy on flock timeout and does not write event'
);

// Read-only lock file (mode 0444, readable but not writable) still works via read-only flock fallback (skipped as root)
$roDedup = $tmpConcDir.'/ro-events.json';
$roLock = $roDedup.'.lock';
file_put_contents($roLock, '');
chmod($roLock, 0444);
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    echo "SKIP: read-only lock file test skipped when running as root\n";
} else {
    $roFirst = $ingester->ingestSingleEvent([
        'event' => ['id' => '01JROLOCK001', 'source' => 'RO-SW-01', 'message' => 'Read-only lock works', 'priority' => 2],
    ], [], $roDedup);
    $roDup = $ingester->ingestSingleEvent([
        'event' => ['id' => '01JROLOCK001', 'source' => 'RO-SW-01', 'message' => 'Read-only lock works', 'priority' => 2],
    ], [], $roDedup);
    check(
        $roFirst['ok'] === true && $roFirst['status'] === 'ingested' && $roDup['status'] === 'duplicate_skipped',
        'EventIngestionService works when existing lock file is read-only (0444)'
    );
}
@chmod($roLock, 0644);
@unlink($roDedup);
@unlink($roLock);

// Unopenable lock path returns lock_unavailable (not busy)
$blockFile = $tmpConcDir.'/not-a-dir';
file_put_contents($blockFile, 'x');
$unavailRes = $ingester->ingestSingleEvent([
    'event' => ['id' => '01JLOCKUNAVAIL01', 'source' => 'RO-SW-01', 'message' => 'Cannot open lock', 'priority' => 2],
], [], $blockFile.'/sub/ingested-events.json');
check(
    $unavailRes['ok'] === false && $unavailRes['status'] === 'lock_unavailable',
    'EventIngestionService returns ok=false, status=lock_unavailable when lock file cannot be opened'
);
@unlink($blockFile);

@unlink($workerScript);
@unlink($concDedup);
@unlink($concDedup.'.lock');
@unlink($concLog);
@rmdir($tmpConcDir);

// 18. v0.9.0 Read-only AI Evidence Redaction & Deterministic Synthesizer
$redacted = AiEvidenceService::redactSensitiveText('login failed password=SuperSecret123 Authorization: Bearer eyJhbGciOi token="xyz987" snmp-server community myPrivateRO');
check(
    ! str_contains($redacted, 'SuperSecret123')
        && ! str_contains($redacted, 'eyJhbGciOi')
        && ! str_contains($redacted, 'xyz987')
        && ! str_contains($redacted, 'myPrivateRO'),
    'redactSensitiveText strips passwords, Bearer tokens, and SNMP communities'
);

$redactedFields = AiEvidenceService::redactFields(['srcip' => '10.0.0.1', 'api_key' => 'secret123', 'user_password' => 'p@ss']);
check(
    $redactedFields['srcip'] === '10.0.0.1'
        && $redactedFields['api_key'] === '[REDACTED]'
        && $redactedFields['user_password'] === '[REDACTED]',
    'redactFields redacts sensitive structured keys while keeping benign fields'
);

$synth = AiEvidenceService::synthesizeDeterministically([
    'device' => ['device_id' => 10, 'hostname' => 'RO-CORE-01', 'os' => 'aos8', 'reachable' => true],
    'severity_totals' => ['error' => 3, 'warning' => 5, 'info' => 20, 'unknown' => 0, 'total' => 28],
    'sample_logs' => [],
    'anomalies' => [],
    'timeline' => [
        ['timestamp' => '2026-12-08T14:31:02Z', 'source_label' => 'Graylog', 'title' => 'Config Changed', 'badge' => 'system.config.changed', 'actor' => ['user' => 'network-admin']],
        ['timestamp' => '2026-12-08T14:31:15Z', 'source_label' => 'Graylog', 'title' => 'Interface Down', 'badge' => 'interface.down', 'interface' => '1/1/48'],
        ['timestamp' => '2026-12-08T14:31:19Z', 'source_label' => 'Graylog', 'title' => 'OSPF Adjacency Down', 'badge' => 'routing.ospf.down'],
    ],
]);
check(
    $synth['read_only'] === true
        && $synth['mode'] === 'deterministic'
        && str_contains($synth['likely_cause'], 'configuration change')
        && count($synth['evidence']) === 3
        && count($synth['hypotheses']) >= 1
        && count($synth['recommended_checks']) >= 1,
    'synthesizeDeterministically separates timestamped evidence, hypotheses, and read-only checks'
);

// 19. v1.1.0 CacheManager epoch scoping & ServerRegistry multi-server routing
check(str_starts_with(CacheManager::scopedKey('foo'), 'glp:e'), 'CacheManager::scopedKey prefixes keys with epoch');
$lockRun = CacheManager::withLock('unit_test', 10, static fn (): string => 'ok');
check($lockRun['acquired'] === true && $lockRun['result'] === 'ok', 'CacheManager::withLock executes callback safely without Laravel');

$srvJson = json_encode([
    ['id' => 'eu', 'name' => 'EU Graylog', 'url' => 'https://gl-eu.local:9000/api/', 'token' => 'tok-eu', 'location_ids' => [1, 2]],
    ['id' => 'us', 'name' => 'US Graylog', 'url' => 'https://gl-us.local:9000/', 'token' => 'tok-us', 'location_ids' => [3]],
    ['id' => 'bad', 'url' => 'https://missing-token.local:9000'],
]);
$profs = ServerRegistry::profiles($srvJson ?: '');
check(count($profs) === 2 && $profs[0]['url'] === 'https://gl-eu.local:9000' && $profs[1]['id'] === 'us', 'ServerRegistry parses valid multi-server profiles and skips incomplete ones');
$foundUs = ServerRegistry::findById('us', $srvJson ?: '');
check($foundUs !== null && $foundUs['location_ids'] === [3], 'ServerRegistry::findById locates regional server profile');

// 20. v1.2.0 Enterprise Security Hardening (CSV formula guard, URL validation, query complexity, fail-closed RBAC)
check(PluginAuthorizer::csvSafeCell('=CMD("calc")') === "'=CMD(\"calc\")", 'csvSafeCell neutralizes leading = formula');
check(PluginAuthorizer::csvSafeCell('+1+1') === "'+1+1", 'csvSafeCell neutralizes leading + formula');
check(PluginAuthorizer::csvSafeCell('@SUM(A1:A2)') === "'@SUM(A1:A2)", 'csvSafeCell neutralizes leading @ formula');
check(PluginAuthorizer::csvSafeCell('normal syslog line') === 'normal syslog line', 'csvSafeCell preserves benign text');
check(PluginAuthorizer::canExportLogs(null) === false && PluginAuthorizer::canViewHealth(null) === false && PluginAuthorizer::canManageWriteOps(null) === false, 'PluginAuthorizer fails closed for null user');

check(GraylogClient::validateApiUrl('https://graylog.corp.local:9000/api/')['ok'] === true, 'validateApiUrl accepts clean https URL');
check(GraylogClient::validateApiUrl('ftp://graylog.corp.local')['ok'] === false, 'validateApiUrl rejects non-http/https scheme');
check(GraylogClient::validateApiUrl('https://user:pass@graylog.corp.local:9000')['ok'] === false, 'validateApiUrl rejects embedded credentials');

$deepNested = '(((((((a)))))))';
check(DeviceMatcher::validateUserQuery($deepNested)['ok'] === false, 'validateUserQuery rejects excessive parenthesis nesting (>6)');
$tooManyOps = implode(' OR ', array_fill(0, 25, 'foo'));
check(DeviceMatcher::validateUserQuery($tooManyOps)['ok'] === false, 'validateUserQuery rejects excessive boolean operator count (>20)');

// 21. v1.2.2 Critical Security & Correctness Regression Tests (Claude review fixes)
// 21a. Partial SettingsStore::mergeSettings must NEVER wipe url, verify_ssl, access_mode, or default_streams
$existingSettings = [
    'url' => 'https://graylog.corp.local:9000',
    'verify_ssl' => true,
    'access_mode' => 'read_write',
    'default_streams' => 'streamA,streamB',
    'source_field' => 'gl2_source_input',
    'match_any_address' => false,
    'device_map' => '{}',
];
$mergedPartial = SettingsStore::mergeSettings($existingSettings, ['device_map' => '{"42":"ro-core-01"}']);
check(
    $mergedPartial['url'] === 'https://graylog.corp.local:9000'
        && $mergedPartial['verify_ssl'] === true
        && $mergedPartial['access_mode'] === 'read_write'
        && $mergedPartial['default_streams'] === 'streamA,streamB'
        && $mergedPartial['source_field'] === 'gl2_source_input'
        && $mergedPartial['device_map'] === '{"42":"ro-core-01"}',
    'SettingsStore::mergeSettings preserves all omitted settings (never disables verify_ssl or wipes url)'
);

// 21b. Shared RFC1918/VRRP interface IPs & full hostname vs sysName collisions are dropped
$sharedDevs = [
    ['device_id' => 1, 'hostname' => 'fw-cust-a.corp.local', 'sysName' => 'fw-a', 'ip' => '10.1.0.1', 'extra_ips' => ['192.168.1.1', '2001:0db8:0000:0000:0000:0000:0000:0001']],
    ['device_id' => 2, 'hostname' => 'fw-cust-b.corp.local', 'sysName' => 'fw-b', 'ip' => '10.2.0.1', 'extra_ips' => ['192.168.1.1']],
    ['device_id' => 3, 'hostname' => 'core1', 'sysName' => 'core1', 'ip' => '10.3.0.1'],
    ['device_id' => 4, 'hostname' => 'branch.corp.local', 'sysName' => 'core1', 'ip' => '10.4.0.1'],
];
$sharedAmbig = DeviceMatcher::detectAmbiguousAliases($sharedDevs);
check(isset($sharedAmbig['192.168.1.1']), 'detectAmbiguousAliases flags shared interface IP 192.168.1.1');
check(isset($sharedAmbig['core1']), 'detectAmbiguousAliases flags full hostname vs sysName collision (core1)');

$fwAMatch = DeviceMatcher::matchDeviceArray($sharedDevs[0], [], true, $sharedAmbig);
check(! in_array('192.168.1.1', $fwAMatch['candidates'], true), 'shared interface IP 192.168.1.1 is excluded from customer firewall candidates');
check(in_array('2001:db8::1', $fwAMatch['candidates'], true), 'uncompressed IPv6 address is normalized to canonical compressed 2001:db8::1');

// 21c. DB failure in ambiguity check (null) fails safely (suppresses short hostname, sysName, extra IPs)
$failClosedMatch = DeviceMatcher::matchDeviceArray($sharedDevs[0], [], true, null);
check(
    $failClosedMatch['candidates'] === ['fw-cust-a.corp.local'],
    'matchDeviceArray fails safely to FQDN-only when ambiguity lookup returns null'
);

// 21d. Strengthened AI redaction (Cisco secret 8/9, token: Bearer, pwd=, FortiGate psksecret ENC) + PatternAnalyzer never leaks secrets
$hardSecrets = AiEvidenceService::redactSensitiveText('secret 9 $9$hash999 secret 8 $8$hash888 token: Bearer eyJSecretJWT pwd=hunter2 psksecret ENC FortiEncBlob');
check(
    ! str_contains($hardSecrets, 'hash999')
        && ! str_contains($hardSecrets, 'hash888')
        && ! str_contains($hardSecrets, 'eyJSecretJWT')
        && ! str_contains($hardSecrets, 'hunter2')
        && ! str_contains($hardSecrets, 'FortiEncBlob'),
    'redactSensitiveText strips Cisco secret 8/9, token: Bearer, pwd=, and FortiGate psksecret ENC'
);
$redactedRows = AiEvidenceService::sanitizeRowsForEvidence([
    ['source' => 'sw1', 'level' => 3, 'timestamp' => '2026-12-28T10:00:00Z', 'message' => 'auth failed password=hunter2'],
    ['source' => 'sw2', 'level' => 3, 'timestamp' => '2026-12-28T10:01:00Z', 'message' => 'auth failed password=hunter2'],
]);
$safeAnoms = PatternAnalyzer::analyze($redactedRows, []);
check(
    count($safeAnoms) === 1 && ! str_contains($safeAnoms[0]['sample'], 'hunter2') && ! str_contains($safeAnoms[0]['template'], 'hunter2'),
    'PatternAnalyzer receives redacted rows and never exposes password=hunter2 in sample or template'
);

// 21e. Lucene unquoted regex literal rejection without breaking up/down
check(DeviceMatcher::validateUserQuery('/[(]/ ) OR (*')['ok'] === false, 'validateUserQuery rejects unquoted Lucene regex literal /[(]/');
check(DeviceMatcher::validateUserQuery('(link OR interface OR up/down)')['ok'] === true, 'validateUserQuery still allows up/down inside built-in quick filter');

// 22. v1.3.0 Modular services & facade parity
check(
    HistogramBuilder::cacheFingerprint('https://gl.local:9000', ['b', 'a'], 'source')
        === GraylogDataService::cacheFingerprint('https://gl.local:9000', ['a', 'b'], 'source'),
    'HistogramBuilder::cacheFingerprint matches GraylogDataService facade'
);
check(
    FleetAuditService::classifyDeviceAuditState(0, ['sw1'], true, false)['state']
        === GraylogDataService::AUDIT_GRAYLOG_UNAVAILABLE,
    'FleetAuditService::classifyDeviceAuditState directly handles outage state'
);
check(
    count(FleetAuditService::chunkCandidates(['a', 'A', 'b', 'c'], 2)) === 2,
    'FleetAuditService::chunkCandidates deduplicates and chunks directly'
);
$facadeSvc = new GraylogDataService(
    null,
    new DeviceLogService(),
    new TimelineService(),
    new FleetAuditService(),
    new FleetExplorerService()
);
check(
    $facadeSvc->fleetOverview(null)['auditStatus'] === GraylogDataService::AUDIT_PERMISSION_DENIED,
    'GraylogDataService facade cleanly delegates to injected FleetAuditService'
);

echo "\nAll {$passed} unit assertions passed.\n";
