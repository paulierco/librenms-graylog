<?php

declare(strict_types=1);

/**
 * Live contract test against a real Graylog 7 container (invoked by .github/workflows/graylog-live.yml).
 *
 * Verifies:
 *  1. Creating a GELF UDP input, sending 40 distinct test sources.
 *  2. POST /api/search/aggregate with group_by[].limit returns all 40 sources (not capped at 15).
 *  3. POST /api/search/messages works and Metadata omits total_results.
 *  4. Timestamp count aggregation returns 40.
 *  5. POST /api/events/search accepts our payload shape.
 *  6. GET /api/system/indexer/failures/count?since=<ISO8601> succeeds.
 *  7. POST /api/cluster/metrics/multiple returns all 6 buffer metrics.
 *  8. DELETE & PUT /api/cluster/inputstates/{id} stop and restart the input across cluster nodes.
 */

$baseUrl = rtrim((string) getenv('GRAYLOG_LIVE_URL'), '/');
$user = (string) getenv('GRAYLOG_LIVE_USER');
$pass = (string) getenv('GRAYLOG_LIVE_PASSWORD');
$gelfHost = (string) (getenv('GRAYLOG_LIVE_GELF_HOST') ?: '127.0.0.1');
$gelfPort = (int) (getenv('GRAYLOG_LIVE_GELF_PORT') ?: 12201);

if ($baseUrl === '' || $user === '' || $pass === '') {
    echo "SKIP: GRAYLOG_LIVE_URL / GRAYLOG_LIVE_USER / GRAYLOG_LIVE_PASSWORD not set.\n";
    exit(0);
}

$passed = 0;
function liveCheck(bool $cond, string $label, string $detail = ''): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}".($detail !== '' ? " — {$detail}" : '')."\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

/**
 * @param array<string, mixed>|null $jsonBody
 * @return array{status: int, body: string, json: mixed}
 */
function glReq(string $method, string $path, ?array $jsonBody = null): array
{
    global $baseUrl, $user, $pass;
    $ch = curl_init($baseUrl.$path);
    $headers = [
        'Accept: application/json',
        'X-Requested-By: librenms-graylog-live-test',
    ];
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_USERPWD, "{$user}:{$pass}");
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    if ($jsonBody !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($jsonBody));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'json' => json_decode($body, true)];
}

// 1. Create a global GELF UDP input
$inpCreate = glReq('POST', '/api/system/inputs', [
    'title' => 'CI Live Test GELF UDP',
    'type' => 'org.graylog2.inputs.gelf.udp.GELFUDPInput',
    'global' => true,
    'configuration' => [
        'bind_address' => '0.0.0.0',
        'port' => $gelfPort,
        'recv_buffer_size' => 262144,
        'decompress_size_limit' => 8388608,
    ],
]);
liveCheck($inpCreate['status'] === 201 && ! empty($inpCreate['json']['id']), 'Created global GELF UDP input', $inpCreate['body']);
$inputId = (string) $inpCreate['json']['id'];
sleep(2);

// 2. Send 40 distinct test sources over GELF UDP
$sock = stream_socket_client("udp://{$gelfHost}:{$gelfPort}", $errno, $errstr, 5);
liveCheck($sock !== false, 'Opened UDP socket to GELF input', "{$errno} {$errstr}");
$expectedSources = [];
for ($i = 1; $i <= 40; $i++) {
    $host = sprintf('ci-live-sw-%02d.example.test', $i);
    $expectedSources[$host] = true;
    $pkt = (string) json_encode([
        'version' => '1.1',
        'host' => $host,
        'short_message' => "Live contract test message {$i}",
        'level' => 6,
    ]);
    fwrite($sock, $pkt);
}
fclose($sock);

// Poll until all 40 sources are indexed (up to 60s)
$foundSources = 0;
$aggRows = [];
for ($attempt = 1; $attempt <= 30; $attempt++) {
    $agg = glReq('POST', '/api/search/aggregate', [
        'query' => '*',
        'timerange' => ['type' => 'relative', 'from' => 3600],
        'group_by' => [['field' => 'source', 'limit' => 500]],
        'metrics' => [['function' => 'count']],
    ]);
    if ($agg['status'] === 200 && is_array($agg['json']['datarows'] ?? null)) {
        $aggRows = $agg['json']['datarows'];
        $foundSources = count($aggRows);
        if ($foundSources >= 40) {
            break;
        }
    }
    sleep(2);
}
liveCheck($foundSources >= 40, "POST /api/search/aggregate returns all 40 sources (got {$foundSources})");

// 3. POST /api/search/messages — confirm Metadata omits total_results
$msgs = glReq('POST', '/api/search/messages', [
    'query' => '*',
    'timerange' => ['type' => 'relative', 'from' => 3600],
    'size' => 10,
    'from' => 0,
    'sort' => 'timestamp',
    'sort_order' => 'Descending',
]);
liveCheck($msgs['status'] === 200 && count($msgs['json']['datarows'] ?? []) === 10, 'POST /api/search/messages returns 10 rows', $msgs['body']);
liveCheck(! array_key_exists('total_results', (array) ($msgs['json']['metadata'] ?? [])), 'Graylog metadata omits total_results as expected');

// 3b. Verify POST /api/search/messages accepts a 500-name source:(...) OR query
$names500 = [];
for ($i = 1; $i <= 500; $i++) {
    $names500[] = sprintf('"ci-live-500-%03d.example.test"', $i);
}
$query500 = 'source:('.implode(' OR ', $names500).')';
$res500 = glReq('POST', '/api/search/messages', [
    'query' => $query500,
    'timerange' => ['type' => 'relative', 'from' => 3600],
    'size' => 1,
    'from' => 0,
    'sort' => 'timestamp',
    'sort_order' => 'Descending',
]);
liveCheck($res500['status'] === 200 && is_array($res500['json']['datarows'] ?? null), 'POST /api/search/messages accepts 500-name source OR query (len='.strlen($query500).')', 'HTTP '.$res500['status'].' '.substr($res500['body'], 0, 300));

// 4. Timestamp count aggregation returns 40
$cntAgg = glReq('POST', '/api/search/aggregate', [
    'query' => '*',
    'timerange' => ['type' => 'relative', 'from' => 3600],
    'group_by' => [['field' => 'timestamp']],
    'metrics' => [['function' => 'count']],
]);
$sumCount = 0;
foreach ((array) ($cntAgg['json']['datarows'] ?? []) as $row) {
    $sumCount += (int) ($row[1] ?? 0);
}
liveCheck($cntAgg['status'] === 200 && $sumCount >= 40, "Timestamp count aggregation returns >= 40 (got {$sumCount})", $cntAgg['body']);

// 5. POST /api/events/search
$evRes = glReq('POST', '/api/events/search', [
    'query' => '',
    'filter' => new stdClass(),
    'page' => 1,
    'per_page' => 10,
    'sort_by' => 'timestamp',
    'sort_direction' => 'desc',
    'timerange' => ['type' => 'relative', 'from' => 3600],
]);
liveCheck($evRes['status'] === 200 && array_key_exists('events', (array) $evRes['json']), 'POST /api/events/search succeeds', $evRes['body']);

// 6. GET /api/system/indexer/failures/count?since=<ISO8601>
$since = gmdate('Y-m-d\TH:i:s.000\Z', time() - 86400);
$failRes = glReq('GET', '/api/system/indexer/failures/count?since='.rawurlencode($since));
liveCheck($failRes['status'] === 200 && isset($failRes['json']['count']), 'GET /api/system/indexer/failures/count?since=... succeeds', $failRes['body']);

// 7. POST /api/cluster/metrics/multiple returns all 6 buffer metrics
$metricNames = [
    'org.graylog2.buffers.input.usage',
    'org.graylog2.buffers.input.size',
    'org.graylog2.buffers.process.usage',
    'org.graylog2.buffers.process.size',
    'org.graylog2.buffers.output.usage',
    'org.graylog2.buffers.output.size',
];
$metRes = glReq('POST', '/api/cluster/metrics/multiple', ['metrics' => $metricNames]);
$firstNodeMetrics = is_array($metRes['json']) ? reset($metRes['json']) : null;
$returnedCount = is_array($firstNodeMetrics) ? count((array) ($firstNodeMetrics['metrics'] ?? [])) : 0;
liveCheck($metRes['status'] === 200 && $returnedCount === 6, "POST /api/cluster/metrics/multiple returns all 6 buffer metrics (got {$returnedCount})", $metRes['body']);

/**
 * Poll GET /api/cluster/inputstates until the input reaches the expected state on all nodes
 * (or is absent from all nodes when waiting for stopped).
 */
function waitForInputState(string $inputId, string $want, int $timeoutSeconds = 20): array
{
    $deadline = time() + $timeoutSeconds;
    $lastSummary = '';
    while (time() <= $deadline) {
        $st = glReq('GET', '/api/cluster/inputstates');
        if ($st['status'] === 200 && is_array($st['json']) && $st['json'] !== []) {
            $allOk = true;
            $seen = [];
            foreach ($st['json'] as $nodeId => $states) {
                if (! is_array($states)) {
                    $allOk = false;
                    $seen[] = "{$nodeId}:null";
                    continue;
                }
                $foundState = null;
                foreach ($states as $entry) {
                    if (is_array($entry) && (string) ($entry['id'] ?? '') === $inputId) {
                        $foundState = strtoupper((string) ($entry['state'] ?? ''));
                        break;
                    }
                }
                $seen[] = "{$nodeId}:".($foundState ?? 'ABSENT');
                if ($want === 'STOPPED') {
                    if ($foundState !== null && $foundState !== 'STOPPED') {
                        $allOk = false;
                    }
                } elseif ($foundState !== $want) {
                    $allOk = false;
                }
            }
            $lastSummary = implode(', ', $seen);
            if ($allOk) {
                return ['ok' => true, 'detail' => $lastSummary];
            }
        } else {
            $lastSummary = 'HTTP '.$st['status'].' '.$st['body'];
        }
        sleep(1);
    }

    return ['ok' => false, 'detail' => $lastSummary];
}

// 8. DELETE & PUT /api/cluster/inputstates/{id} + verify real state transition via GET /api/cluster/inputstates
$stopRes = glReq('DELETE', '/api/cluster/inputstates/'.rawurlencode($inputId));
liveCheck($stopRes['status'] === 200 && is_array($stopRes['json']) && $stopRes['json'] !== [], 'DELETE /api/cluster/inputstates/{id} stops input', $stopRes['body']);
$stopPoll = waitForInputState($inputId, 'STOPPED', 20);
liveCheck($stopPoll['ok'], 'Input actually reached STOPPED (or absent) state within 20s', $stopPoll['detail']);

$startRes = glReq('PUT', '/api/cluster/inputstates/'.rawurlencode($inputId));
liveCheck($startRes['status'] === 200 && is_array($startRes['json']) && $startRes['json'] !== [], 'PUT /api/cluster/inputstates/{id} starts input', $startRes['body']);
$startPoll = waitForInputState($inputId, 'RUNNING', 20);
liveCheck($startPoll['ok'], 'Input actually reached RUNNING state within 20s', $startPoll['detail']);

// 9. Parse every pipeline rule in docs/graylog-pipeline-rules.txt against POST /api/system/pipelines/rule/parse
$rulesFile = __DIR__.'/../docs/graylog-pipeline-rules.txt';
$rulesText = is_file($rulesFile) ? (string) file_get_contents($rulesFile) : '';
preg_match_all('/^rule\s+"([^"]+)".*?^end\s*$/ms', $rulesText, $ruleMatches, PREG_SET_ORDER);
liveCheck(count($ruleMatches) >= 10, 'Found pipeline rules in docs/graylog-pipeline-rules.txt (count='.count($ruleMatches).')');
$ruleParseFailures = [];
foreach ($ruleMatches as $rm) {
    $ruleName = $rm[1];
    $ruleSource = $rm[0];
    $parseRes = glReq('POST', '/api/system/pipelines/rule/parse', [
        'title' => $ruleName,
        'source' => $ruleSource,
    ]);
    $parseErrors = is_array($parseRes['json'] ?? null) ? ($parseRes['json']['errors'] ?? null) : null;
    if ($parseRes['status'] === 200 && empty($parseErrors)) {
        $passed++;
        echo "PASS: Pipeline rule \"{$ruleName}\" parses cleanly in Graylog\n";
    } else {
        $ruleParseFailures[] = "FAIL: Pipeline rule \"{$ruleName}\" — HTTP {$parseRes['status']} {$parseRes['body']}";
        fwrite(STDERR, "FAIL: Pipeline rule \"{$ruleName}\" — HTTP {$parseRes['status']} {$parseRes['body']}\n");
    }
}
liveCheck($ruleParseFailures === [], 'All pipeline rules parsed cleanly in Graylog', count($ruleParseFailures).' failed');

echo "\nSUMMARY: {$passed} live Graylog 7 contract checks passed.\n";
