<?php

declare(strict_types=1);

/**
 * Large-fleet (10,000 simulated devices), IPv4/IPv6 identity, XSS/CSV safety,
 * and Graylog API contract test suite.
 */

require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/CacheManager.php';
require_once __DIR__.'/../src/Services/PluginAuthorizer.php';
require_once __DIR__.'/../src/Services/DeviceMatcher.php';
require_once __DIR__.'/../src/Services/EventNormalizer.php';
require_once __DIR__.'/../src/Services/AiEvidenceService.php';
require_once __DIR__.'/../src/Services/PatternAnalyzer.php';
require_once __DIR__.'/../src/Services/GraylogClient.php';
require_once __DIR__.'/../src/Services/SourceInventoryStore.php';
require_once __DIR__.'/../src/Services/HistogramBuilder.php';
require_once __DIR__.'/../src/Services/DeviceLogService.php';
require_once __DIR__.'/../src/Services/TimelineService.php';
require_once __DIR__.'/../src/Services/FleetAuditService.php';
require_once __DIR__.'/../src/Services/FleetExplorerService.php';
require_once __DIR__.'/../src/Services/GraylogDataService.php';

use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\SourceInventoryStore;

$passed = 0;
function checkContract(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

// 1. 10,000 simulated devices scale test (duplicate short hostnames across 50 sites + cached inventory)
$t0 = microtime(true);
$simDevices = [];
$simSources = [];
$simErrors = [];
for ($i = 1; $i <= 10000; $i++) {
    $site = 'site'.((int) floor(($i - 1) / 10) % 50);
    // First 500 devices reuse short hostnames across sites (sw1..sw10 x 50 sites)
    $short = $i <= 500 ? ('sw'.((($i - 1) % 10) + 1)) : ('dev'.$i);
    $fqdn = "{$short}.{$site}.corp.local";
    $ip = '10.'.(($i >> 16) & 255).'.'.(($i >> 8) & 255).'.'.($i & 255);
    $simDevices[] = [
        'device_id' => $i,
        'hostname' => $fqdn,
        'sysName' => $short,
        'ip' => $ip,
    ];
    $simSources[strtolower($fqdn)] = ['source' => $fqdn, 'count' => ($i % 100) + 1];
    if ($i % 20 === 0) {
        $simErrors[strtolower($fqdn)] = 2;
    }
}

$ambiguous = DeviceMatcher::detectAmbiguousAliases($simDevices);
checkContract(count($ambiguous) === 10 && ($ambiguous['sw1'] ?? 0) === 50, '10k fleet: detects all 10 duplicate short hostnames across 50 sites');

$allCandidates = [];
foreach ($simDevices as $d) {
    $m = DeviceMatcher::matchDeviceArray($d, [], true, $ambiguous);
    foreach ($m['candidates'] as $c) {
        $allCandidates[] = $c;
    }
}
$chunks = GraylogDataService::chunkCandidates($allCandidates, 120);
checkContract(count($chunks) >= 160 && count($chunks) <= 300, '10k fleet: chunks all candidates into bounded Lucene batches');

$tmpInv = sys_get_temp_dir().'/librenms-graylog-10k-'.getmypid().'.json';
@unlink($tmpInv);
checkContract(SourceInventoryStore::write(3600, 'source', $simSources, $simErrors, false, $tmpInv) === true, '10k fleet: writes 10,000-source cached inventory atomically');
$loaded10k = SourceInventoryStore::read(3600, 900, $tmpInv);
checkContract(is_array($loaded10k) && count($loaded10k['sources'] ?? []) === 10000, '10k fleet: reloads all 10,000 sources from local cache');
@unlink($tmpInv);

$elapsed = microtime(true) - $t0;
checkContract($elapsed < 3.0, sprintf('10k fleet: full match + chunk + cache round-trip completed in %.3fs (<3s)', $elapsed));

// 2. IPv4 + IPv6 identity matching & loopback exclusion
$v6Match = DeviceMatcher::matchDeviceArray([
    'device_id' => 500,
    'hostname' => 'core-v6.ro.corp.local',
    'sysName' => 'core-v6',
    'ip' => '2001:db8:1::10',
    'extra_ips' => ['127.0.0.1', '::1', '2001:db8:2::20', '10.99.0.1'],
], [], true, []);
checkContract(
    in_array('2001:db8:1::10', $v6Match['candidates'], true)
        && in_array('2001:db8:2::20', $v6Match['candidates'], true)
        && in_array('10.99.0.1', $v6Match['candidates'], true)
        && ! in_array('::1', $v6Match['candidates'], true)
        && ! in_array('127.0.0.1', $v6Match['candidates'], true),
    'IPv4 + IPv6 identity matching keeps global v4/v6 and drops loopbacks'
);
$v6Clause = DeviceMatcher::buildDeviceQuery($v6Match['candidates'], 'source', true);
checkContract(str_contains($v6Clause, 'gl2_remote_ip:("2001:db8:1::10" OR "2001:db8:2::20" OR "10.99.0.1")'), 'IPv6 addresses included in gl2_remote_ip Lucene clause');

// 3. XSS & CSV injection fixture verification
$xssPayload = '"><script>alert(1)</script> =HYPERLINK("http://evil.test","click")';
$safeCsv = PluginAuthorizer::csvSafeCell('=HYPERLINK("http://evil.test","click")');
checkContract(str_starts_with($safeCsv, "'="), 'CSV export neutralizes formula injection payload');
$sanitizedEvidence = AiEvidenceService::sanitizeRowsForEvidence([
    ['timestamp' => '2026-12-08T10:00:00Z', 'source' => 'sw1', 'level' => null, 'level_name' => 'Unknown', 'message' => $xssPayload.' password=TopSecret!'],
]);
checkContract(! str_contains($sanitizedEvidence[0]['message'], 'TopSecret!') && $sanitizedEvidence[0]['level'] === null, 'evidence pipeline preserves null severity and strips passwords from XSS fixture');

// 4. Graylog outage / invalid API contract tests
$htmlProxyErr = GraylogClient::parseSearchMessagesResponse([]);
checkContract($htmlProxyErr['error'] !== null, 'empty/malformed Graylog search payload returns explicit error');
$badAggPayload = GraylogClient::parseAggregateResponse(['html' => '502 Bad Gateway']);
checkContract($badAggPayload['error'] !== null, '502 HTML/malformed aggregate payload returns explicit error');
$outageState = GraylogDataService::classifyDeviceAuditState(0, ['ro-core-01'], true, false);
checkContract($outageState['state'] === GraylogDataService::AUDIT_GRAYLOG_UNAVAILABLE, 'Graylog outage never classifies devices as silent');

echo "\nAll {$passed} scale & contract assertions passed.\n";
