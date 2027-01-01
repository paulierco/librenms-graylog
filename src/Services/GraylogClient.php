<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Native Graylog 7.x REST API client (Search Scripting API, Events, Streams, Inputs).
 *
 * Uses Graylog API Access Token authentication (`<token>:token` via HTTP Basic Auth)
 * and enforces the plugin's `read_only` / `read_write` access mode on all write calls.
 */
final class GraylogClient
{
    private string $baseUrl;
    private string $token;
    private string $writeToken;
    private string $accessMode;
    private bool $verifySsl;
    private string $caBundle;
    private int $timeout;

    /**
     * @param array<string, mixed>|null $overrides Optional overrides (useful for Test Connection & unit tests)
     */
    public function __construct(?array $overrides = null)
    {
        $settings = array_merge(SettingsStore::all(), $overrides ?? []);
        $this->baseUrl = self::normalizeBaseUrl((string) ($settings['url'] ?? ''));
        $this->token = trim((string) ($settings['token'] ?? ''));
        // Only apply global write_token to the primary server client, never to regional override clients.
        $cfgWrite = $overrides === null ? trim((string) SettingsStore::cfg('graylog_plugin.write_token', '')) : '';
        $this->writeToken = trim((string) ($overrides['write_token'] ?? $cfgWrite));
        $this->accessMode = SettingsStore::normalizeAccessMode((string) ($settings['access_mode'] ?? SettingsStore::MODE_READ_ONLY));
        $this->verifySsl = (bool) ($settings['verify_ssl'] ?? true);
        $cfgCa = trim((string) SettingsStore::cfg('graylog_plugin.ca_bundle', ''));
        $this->caBundle = trim((string) ($overrides['ca_bundle'] ?? $cfgCa));
        $this->timeout = max(2, min(30, (int) ($settings['timeout'] ?? 10)));
    }

    /**
     * Strictly validate a Graylog API base URL (only http/https, valid host, no embedded credentials).
     *
     * @return array{ok: bool, url: string, error: string|null}
     */
    public static function validateApiUrl(string $url): array
    {
        $clean = self::normalizeBaseUrl($url);
        if ($clean === '') {
            return ['ok' => false, 'url' => '', 'error' => 'Graylog URL is required.'];
        }

        $parsed = parse_url($clean);
        if (! is_array($parsed)) {
            return ['ok' => false, 'url' => '', 'error' => 'Invalid Graylog URL syntax.'];
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'url' => '', 'error' => 'Graylog URL must use http:// or https://.'];
        }

        if (! empty($parsed['user']) || ! empty($parsed['pass'])) {
            return ['ok' => false, 'url' => '', 'error' => 'Graylog URL must not contain embedded credentials.'];
        }

        $host = trim((string) ($parsed['host'] ?? ''));
        if ($host === '') {
            return ['ok' => false, 'url' => '', 'error' => 'Graylog URL must include a valid hostname or IP.'];
        }

        return ['ok' => true, 'url' => $clean, 'error' => null];
    }

    public static function normalizeBaseUrl(string $url): string
    {
        $clean = rtrim(trim($url), '/');
        if (str_ends_with(strtolower($clean), '/api')) {
            $clean = substr($clean, 0, -4);
        }

        return rtrim($clean, '/');
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->token !== '';
    }

    public function isReadWrite(): bool
    {
        return $this->accessMode === SettingsStore::MODE_READ_WRITE;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Verify connectivity, Graylog version, and Search Scripting API availability.
     *
     * @return array{ok: bool, version: string, hostname: string, cluster_id: string, streams_count: int, search_api_ok: bool, access_mode: string, error: string|null}
     */
    public function testConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'version' => '',
                'hostname' => '',
                'cluster_id' => '',
                'streams_count' => 0,
                'search_api_ok' => false,
                'access_mode' => $this->accessMode,
                'error' => 'Graylog URL and API token are required.',
            ];
        }

        try {
            $sysRes = $this->request()->get('/api/system');
            if (! $sysRes->successful()) {
                return [
                    'ok' => false,
                    'version' => '',
                    'hostname' => '',
                    'cluster_id' => '',
                    'streams_count' => 0,
                    'search_api_ok' => false,
                    'access_mode' => $this->accessMode,
                    'error' => 'HTTP '.$sysRes->status().': '.self::extractErrorMessage($sysRes->json(), $sysRes->body()),
                ];
            }

            $sys = $sysRes->json() ?: [];
            $streamsCount = 0;
            try {
                $stRes = $this->request()->get('/api/streams');
                if ($stRes->successful()) {
                    $streamsCount = count((array) ($stRes->json()['streams'] ?? []));
                }
            } catch (Throwable) {
                // Non-fatal
            }

            $searchApiOk = false;
            $searchApiError = null;
            try {
                $searchRes = $this->request()->post('/api/search/messages', [
                    'query' => '*',
                    'timerange' => ['type' => 'relative', 'from' => 300],
                    'size' => 1,
                    'from' => 0,
                ]);
                $searchJson = $searchRes->json();
                $searchApiOk = $searchRes->successful() && is_array($searchJson) && (is_array($searchJson['schema'] ?? null) || is_array($searchJson['messages'] ?? null));
                if (! $searchApiOk) {
                    $searchApiError = $searchRes->successful()
                        ? 'Search Scripting API returned an unexpected response schema.'
                        : 'Search Scripting API failed (HTTP '.$searchRes->status().'): '.self::extractErrorMessage($searchJson, $searchRes->body());
                }
            } catch (Throwable $e) {
                $searchApiOk = false;
                $searchApiError = 'Search Scripting API failed: '.$e->getMessage();
            }

            return [
                'ok' => $searchApiOk,
                'connected' => true,
                'operational' => $searchApiOk,
                'version' => (string) ($sys['version'] ?? 'unknown'),
                'hostname' => (string) ($sys['hostname'] ?? ''),
                'cluster_id' => (string) ($sys['cluster_id'] ?? ''),
                'streams_count' => $streamsCount,
                'search_api_ok' => $searchApiOk,
                'access_mode' => $this->accessMode,
                'error' => $searchApiOk ? null : ('Connected to Graylog '.($sys['version'] ?? '').', but not operational: '.($searchApiError ?? 'Search API unavailable')),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'version' => '',
                'hostname' => '',
                'cluster_id' => '',
                'streams_count' => 0,
                'search_api_ok' => false,
                'access_mode' => $this->accessMode,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Search messages via Graylog 7 Search Scripting API (`POST /api/search/messages`).
     *
     * Note: Graylog 7's scripting API `Metadata` contains only `effective_timerange`
     * and does NOT return a `total_results` count. `total` is therefore `null` unless
     * the server explicitly includes `total_results`; call {@see self::countMessages()}
     * when an exact count is required.
     *
     * @param array<string, mixed> $timerange e.g. ['type' => 'relative', 'from' => 3600] or ['type' => 'absolute', 'from' => ..., 'to' => ...]
     * @param array<int, string> $streams
     * @param array<int, string> $fields
     * @return array{rows: array<int, array<string, mixed>>, total: int|null, effective_timerange: array<string, mixed>, error: string|null}
     */
    public function searchMessages(
        string $query,
        array $timerange,
        int $size = 50,
        int $offset = 0,
        array $streams = [],
        array $fields = [],
        string $sortOrder = 'Descending'
    ): array {
        if (! $this->isConfigured()) {
            return ['rows' => [], 'total' => null, 'effective_timerange' => [], 'error' => 'Graylog is not configured.'];
        }

        $payload = [
            'query' => trim($query) !== '' ? trim($query) : '*',
            'timerange' => $timerange,
            'size' => max(1, min(250, $size)),
            'from' => max(0, $offset),
            'sort' => 'timestamp',
            'sort_order' => in_array($sortOrder, ['Ascending', 'Descending'], true) ? $sortOrder : 'Descending',
        ];

        $cleanStreams = array_values(array_filter(array_map('trim', $streams), static fn (string $s): bool => $s !== ''));
        if ($cleanStreams !== []) {
            $payload['streams'] = $cleanStreams;
        }
        if ($fields !== []) {
            $payload['fields'] = array_values($fields);
        }

        try {
            $res = $this->readRequest()->post('/api/search/messages', $payload);
            if (! $res->successful()) {
                return [
                    'rows' => [],
                    'total' => null,
                    'effective_timerange' => [],
                    'error' => 'Graylog search failed (HTTP '.$res->status().'): '.self::extractErrorMessage($res->json(), $res->body()),
                ];
            }

            $json = $res->json();
            if (! is_array($json)) {
                return [
                    'rows' => [],
                    'total' => null,
                    'effective_timerange' => [],
                    'error' => 'Graylog search returned a malformed non-JSON response.',
                ];
            }

            return self::parseSearchMessagesResponse($json);
        } catch (Throwable $e) {
            return [
                'rows' => [],
                'total' => null,
                'effective_timerange' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Run a Graylog 7 aggregation via `POST /api/search/aggregate`.
     *
     * Supports both relative (`['type' => 'relative', 'from' => 3600]`) and absolute
     * timeranges. Per Graylog's `Grouping` spec, `limit` is omitted for `timestamp`
     * groupings because only one of `limit`, `timeunit`, `scaling`, or `ranges` is allowed.
     *
     * @param array<string, mixed> $timerange
     * @param array<int, string> $groups
     * @param array<int, string> $metrics
     * @param array<int, string> $streams
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, effective_timerange: array<string, mixed>, error: string|null}
     */
    public function aggregate(
        string $query,
        array $timerange,
        array $groups,
        array $metrics = ['count'],
        array $streams = [],
        int $limit = 50
    ): array {
        if (! $this->isConfigured()) {
            return ['columns' => [], 'rows' => [], 'effective_timerange' => [], 'error' => 'Graylog is not configured.'];
        }

        $groupBy = [];
        $cappedLimit = max(1, min(10000, $limit));
        foreach ($groups as $g) {
            $clean = trim($g);
            if ($clean === '') {
                continue;
            }
            $entry = ['field' => $clean];
            if ($clean !== 'timestamp') {
                $entry['limit'] = $cappedLimit;
            }
            $groupBy[] = $entry;
        }

        if ($groupBy === []) {
            return ['columns' => [], 'rows' => [], 'effective_timerange' => [], 'error' => 'Graylog aggregate requires at least one group_by field.'];
        }

        $metricDefs = [];
        foreach ($metrics as $m) {
            $clean = trim($m);
            if ($clean !== '') {
                $metricDefs[] = ['function' => $clean];
            }
        }
        if ($metricDefs === []) {
            $metricDefs[] = ['function' => 'count'];
        }

        $payload = [
            'query' => trim($query) !== '' ? trim($query) : '*',
            'timerange' => $timerange,
            'group_by' => $groupBy,
            'metrics' => $metricDefs,
        ];

        $cleanStreams = array_values(array_filter(array_map('trim', $streams), static fn (string $s): bool => $s !== ''));
        if ($cleanStreams !== []) {
            $payload['streams'] = $cleanStreams;
        }

        try {
            $res = $this->readRequest()->post('/api/search/aggregate', $payload);
            if (! $res->successful()) {
                return [
                    'columns' => [],
                    'rows' => [],
                    'effective_timerange' => [],
                    'error' => 'Graylog aggregate failed (HTTP '.$res->status().'): '.self::extractErrorMessage($res->json(), $res->body()),
                ];
            }

            $json = $res->json();
            if (! is_array($json)) {
                return [
                    'columns' => [],
                    'rows' => [],
                    'effective_timerange' => [],
                    'error' => 'Graylog aggregate returned a malformed non-JSON response.',
                ];
            }

            return self::parseAggregateResponse($json);
        } catch (Throwable $e) {
            return [
                'columns' => [],
                'rows' => [],
                'effective_timerange' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Count messages matching a query/timerange/streams via `POST /api/search/aggregate`.
     *
     * Graylog's `AggregationRequestSpec` marks `group_by` as `@NotEmpty`, so we group
     * by `timestamp` (present on every Graylog message) with automatic interval and sum
     * the `count` column across all returned buckets.
     *
     * @param array<string, mixed> $timerange
     * @param array<int, string> $streams
     * @return array{count: int|null, error: string|null}
     */
    public function countMessages(
        string $query,
        array $timerange,
        array $streams = []
    ): array {
        $agg = $this->aggregate($query, $timerange, ['timestamp'], ['count'], $streams);
        if ($agg['error'] !== null) {
            return ['count' => null, 'error' => $agg['error']];
        }

        $total = 0;
        foreach ($agg['rows'] as $row) {
            if (! isset($row['count']) || ! is_numeric($row['count'])) {
                return ['count' => null, 'error' => 'Graylog count aggregation returned unexpected row format.'];
            }
            $total += (int) $row['count'];
        }

        return ['count' => $total, 'error' => null];
    }

    public const NO_PERMISSION_MESSAGE = 'Not available: this Graylog user has no permission';

    /**
     * Collect Graylog 7 infrastructure health metrics (nodes, throughput, journal,
     * buffers via metrics API, OpenSearch/Elasticsearch cluster health, and indexing
     * failures over the last 24 hours).
     *
     * Never masks failed calls or non-responding nodes as `0` or healthy.
     * HTTP 403 on optional values (throughput, journal, buffers, indexing failures)
     * shows `NO_PERMISSION_MESSAGE` without changing the overall status.
     *
     * @return array<string, mixed>
     */
    public function clusterHealth(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 'unavailable', 'error' => 'Graylog is not configured.'];
        }

        $safeGet = function (string $path): array {
            try {
                $res = $this->readRequest()->get($path);
                if (! $res->successful()) {
                    $status = $res->status();
                    if ($status === 403) {
                        return ['ok' => false, 'status' => 403, 'data' => [], 'error' => self::NO_PERMISSION_MESSAGE];
                    }
                    $detail = self::extractErrorMessage($res->json(), $res->body());

                    return ['ok' => false, 'status' => $status, 'data' => [], 'error' => 'HTTP '.$status.($detail !== '' ? ': '.$detail : '')];
                }
                $json = $res->json();

                return is_array($json)
                    ? ['ok' => true, 'status' => $res->status(), 'data' => $json, 'error' => null]
                    : ['ok' => false, 'status' => $res->status(), 'data' => [], 'error' => 'Invalid JSON'];
            } catch (Throwable $e) {
                return ['ok' => false, 'status' => 0, 'data' => [], 'error' => $e->getMessage()];
            }
        };

        $safePost = function (string $path, array $body): array {
            try {
                $res = $this->readRequest()->post($path, $body);
                if (! $res->successful()) {
                    $status = $res->status();
                    if ($status === 403) {
                        return ['ok' => false, 'status' => 403, 'data' => [], 'error' => self::NO_PERMISSION_MESSAGE];
                    }
                    $detail = self::extractErrorMessage($res->json(), $res->body());

                    return ['ok' => false, 'status' => $status, 'data' => [], 'error' => 'HTTP '.$status.($detail !== '' ? ': '.$detail : '')];
                }
                $json = $res->json();

                return is_array($json)
                    ? ['ok' => true, 'status' => $res->status(), 'data' => $json, 'error' => null]
                    : ['ok' => false, 'status' => $res->status(), 'data' => [], 'error' => 'Invalid JSON'];
            } catch (Throwable $e) {
                return ['ok' => false, 'status' => 0, 'data' => [], 'error' => $e->getMessage()];
            }
        };

        $bufferMetrics = [
            'org.graylog2.buffers.input.usage',
            'org.graylog2.buffers.input.size',
            'org.graylog2.buffers.process.usage',
            'org.graylog2.buffers.process.size',
            'org.graylog2.buffers.output.usage',
            'org.graylog2.buffers.output.size',
        ];

        $sinceIso = gmdate('Y-m-d\TH:i:s.000\Z', time() - 86400);

        $clusterRes = $safeGet('/api/cluster');
        $throughputRes = $safeGet('/api/system/throughput');
        $indexerRes = $safeGet('/api/system/indexer/cluster/health');
        $failuresRes = $safeGet('/api/system/indexer/failures/count?since='.rawurlencode($sinceIso));
        $clusterMetricsRes = $safePost('/api/cluster/metrics/multiple', ['metrics' => $bufferMetrics]);

        $degradedReasons = [];
        $unavailableReasons = [];
        $noPermissionReasons = [];
        $sectionErrors = [];

        $recordOptionalFailure = static function (
            string $label,
            string $sectionKey,
            array $res
        ) use (&$sectionErrors, &$noPermissionReasons, &$unavailableReasons): void {
            $err = (string) ($res['error'] ?? 'Unavailable');
            $sectionErrors[$sectionKey] = $err;
            if ((int) ($res['status'] ?? 0) === 403) {
                $noPermissionReasons[] = "{$label}: ".self::NO_PERMISSION_MESSAGE;
            } else {
                $unavailableReasons[] = "{$label} unavailable: {$err}";
            }
        };

        $nodes = [];
        $respondingNodeIds = [];
        if ($clusterRes['ok']) {
            foreach ($clusterRes['data'] as $nodeId => $nodeInfo) {
                $idStr = (string) $nodeId;
                if (! is_array($nodeInfo)) {
                    $nodes[] = [
                        'id' => $idStr,
                        'hostname' => $idStr,
                        'version' => '',
                        'is_processing' => false,
                        'lifecycle' => 'Not responding',
                        'lb_status' => 'unknown',
                        'responding' => false,
                    ];
                    $degradedReasons[] = "Node {$idStr} is not responding";
                    continue;
                }
                $respondingNodeIds[] = $idStr;
                $isProc = (bool) ($nodeInfo['is_processing'] ?? false);
                $lifecycle = (string) ($nodeInfo['lifecycle'] ?? 'unknown');
                $hostname = (string) ($nodeInfo['hostname'] ?? $idStr);
                $nodes[] = [
                    'id' => $idStr,
                    'hostname' => $hostname,
                    'version' => (string) ($nodeInfo['version'] ?? ''),
                    'is_processing' => $isProc,
                    'lifecycle' => $lifecycle,
                    'lb_status' => (string) ($nodeInfo['lb_status'] ?? 'unknown'),
                    'responding' => true,
                ];
                if (! $isProc || strtolower($lifecycle) !== 'running') {
                    $degradedReasons[] = "Node {$hostname} lifecycle={$lifecycle}";
                }
            }
        } else {
            $sectionErrors['cluster'] = $clusterRes['error'];
            $unavailableReasons[] = 'Cluster nodes unavailable: '.$clusterRes['error'];
        }

        // Read journal per responding node via ClusterJournalResource; fall back to responding node if /api/cluster failed.
        $nodeJournals = [];
        $journalScope = 'cluster';
        $journalAnyOk = false;
        $journalError = null;
        if ($respondingNodeIds !== []) {
            foreach ($respondingNodeIds as $nid) {
                $nName = $nid;
                foreach ($nodes as $nRow) {
                    if ($nRow['id'] === $nid) {
                        $nName = $nRow['hostname'];
                        break;
                    }
                }
                $jRes = $safeGet('/api/cluster/'.rawurlencode($nid).'/journal');
                if ($jRes['ok']) {
                    $journalAnyOk = true;
                    $nodeJournals[] = self::normalizeJournalPayload($nid, $nName, $jRes['data']);
                } else {
                    $nodeJournals[] = [
                        'node_id' => $nid,
                        'hostname' => $nName,
                        'available' => false,
                        'enabled' => null,
                        'uncommitted_entries' => null,
                        'utilization_pct' => null,
                        'size_bytes' => null,
                        'max_bytes' => null,
                        'error' => $jRes['error'],
                    ];
                    $journalError = $jRes['error'];
                    if ((int) ($jRes['status'] ?? 0) === 403) {
                        $noPermissionReasons[] = "Journal for {$nName}: ".self::NO_PERMISSION_MESSAGE;
                    } else {
                        $unavailableReasons[] = "Journal for {$nName} unavailable: {$jRes['error']}";
                    }
                }
            }
        } else {
            $journalScope = 'single_node';
            $jRes = $safeGet('/api/system/journal');
            if ($jRes['ok']) {
                $journalAnyOk = true;
                $nodeJournals[] = self::normalizeJournalPayload('', 'Responding node', $jRes['data']);
            } else {
                $journalError = $jRes['error'];
                $recordOptionalFailure('Journal', 'journal', $jRes);
            }
        }

        if (! $clusterRes['ok'] && ! $throughputRes['ok'] && ! $journalAnyOk) {
            return [
                'ok' => false,
                'status' => 'unavailable',
                'error' => $clusterRes['error'] ?? $throughputRes['error'] ?? ($journalError !== '' ? $journalError : 'Graylog unreachable'),
                'nodes' => [],
                'errors' => $sectionErrors,
            ];
        }

        $throughput = null;
        if ($throughputRes['ok'] && isset($throughputRes['data']['throughput']) && is_numeric($throughputRes['data']['throughput'])) {
            $throughput = (int) $throughputRes['data']['throughput'];
        } else {
            $tErr = $throughputRes['error'] ?? 'Missing throughput field';
            $recordOptionalFailure('Throughput', 'throughput', array_merge($throughputRes, ['error' => $tErr]));
        }

        // Summarize journal (worst utilization across responding nodes, or null if none readable).
        $journalSummary = [
            'available' => false,
            'scope' => $journalScope,
            'enabled' => null,
            'uncommitted_entries' => null,
            'utilization_pct' => null,
            'size_bytes' => null,
            'max_bytes' => null,
            'error' => $journalError,
            'nodes' => $nodeJournals,
        ];
        $readableJournals = array_values(array_filter($nodeJournals, static fn (array $nj): bool => ! empty($nj['available'])));
        if ($readableJournals !== []) {
            $worst = $readableJournals[0];
            $totalUncommitted = 0;
            foreach ($readableJournals as $nj) {
                $totalUncommitted += (int) ($nj['uncommitted_entries'] ?? 0);
                if (($nj['utilization_pct'] ?? -1) > ($worst['utilization_pct'] ?? -1)) {
                    $worst = $nj;
                }
            }
            $jUtilPct = $worst['utilization_pct'];
            $journalSummary = [
                'available' => true,
                'scope' => $journalScope,
                'enabled' => $worst['enabled'],
                'uncommitted_entries' => $totalUncommitted,
                'utilization_pct' => $jUtilPct,
                'size_bytes' => $worst['size_bytes'],
                'max_bytes' => $worst['max_bytes'],
                'error' => $journalError,
                'nodes' => $nodeJournals,
            ];
            if ($jUtilPct !== null && $jUtilPct >= 70) {
                $degradedReasons[] = "Journal utilization high ({$jUtilPct}%)";
            }
        } elseif ($journalError !== null && ! isset($sectionErrors['journal'])) {
            $sectionErrors['journal'] = $journalError;
        }

        // Parse buffer utilization from POST /api/cluster/metrics/multiple (worst-case across nodes).
        $buffers = [
            'available' => false,
            'scope' => 'cluster',
            'input_pct' => null,
            'process_pct' => null,
            'output_pct' => null,
            'error' => null,
            'nodes' => [],
        ];
        if (! $clusterMetricsRes['ok']) {
            $buffers['error'] = $clusterMetricsRes['error'];
            $recordOptionalFailure('Buffer metrics', 'buffers', $clusterMetricsRes);
        } else {
            $maxInput = null;
            $maxProcess = null;
            $maxOutput = null;
            $missingMetrics = false;
            foreach ($clusterMetricsRes['data'] as $nid => $nodePayload) {
                $nidStr = (string) $nid;
                if (! is_array($nodePayload) || ! is_array($nodePayload['metrics'] ?? null)) {
                    $buffers['nodes'][$nidStr] = [
                        'available' => false,
                        'input_pct' => null,
                        'process_pct' => null,
                        'output_pct' => null,
                        'error' => 'Node did not return metrics',
                    ];
                    $unavailableReasons[] = "Buffer metrics for node {$nidStr} unavailable";
                    continue;
                }
                $vals = [];
                foreach ($nodePayload['metrics'] as $mEntry) {
                    if (! is_array($mEntry)) {
                        continue;
                    }
                    $fullName = (string) ($mEntry['full_name'] ?? '');
                    $rawVal = $mEntry['metric']['value'] ?? null;
                    if ($fullName !== '' && is_numeric($rawVal)) {
                        $vals[$fullName] = (float) $rawVal;
                    }
                }
                $calcPct = static function (array $map, string $kind): ?int {
                    $usage = $map["org.graylog2.buffers.{$kind}.usage"] ?? null;
                    $size = $map["org.graylog2.buffers.{$kind}.size"] ?? null;
                    if ($usage === null || $size === null || $size <= 0.0) {
                        return null;
                    }

                    return min(100, max(0, (int) round(($usage / $size) * 100)));
                };
                $inP = $calcPct($vals, 'input');
                $prP = $calcPct($vals, 'process');
                $ouP = $calcPct($vals, 'output');
                if ($inP === null || $prP === null || $ouP === null) {
                    $missingMetrics = true;
                }
                $buffers['nodes'][$nidStr] = [
                    'available' => ($inP !== null && $prP !== null && $ouP !== null),
                    'input_pct' => $inP,
                    'process_pct' => $prP,
                    'output_pct' => $ouP,
                    'error' => ($inP === null || $prP === null || $ouP === null) ? 'Metric not returned (check metrics:read permission)' : null,
                ];
                if ($inP !== null) {
                    $maxInput = $maxInput === null ? $inP : max($maxInput, $inP);
                }
                if ($prP !== null) {
                    $maxProcess = $maxProcess === null ? $prP : max($maxProcess, $prP);
                }
                if ($ouP !== null) {
                    $maxOutput = $maxOutput === null ? $ouP : max($maxOutput, $ouP);
                }
            }
            $buffers['input_pct'] = $maxInput;
            $buffers['process_pct'] = $maxProcess;
            $buffers['output_pct'] = $maxOutput;
            $buffers['available'] = ($maxInput !== null || $maxProcess !== null || $maxOutput !== null);
            if ($missingMetrics || ! $buffers['available']) {
                $bErr = 'Buffer metrics incomplete or missing (check metrics:read permission)';
                $buffers['error'] = $bErr;
                $sectionErrors['buffers'] = $bErr;
                $unavailableReasons[] = $bErr;
            }
            if (($maxProcess !== null && $maxProcess >= 80) || ($maxOutput !== null && $maxOutput >= 80)) {
                $degradedReasons[] = 'Buffer utilization high';
            }
        }

        $indexerStatus = null;
        $indexerError = null;
        if ($indexerRes['ok'] && isset($indexerRes['data']['status']) && trim((string) $indexerRes['data']['status']) !== '') {
            $indexerStatus = strtolower(trim((string) $indexerRes['data']['status']));
            if ($indexerStatus === 'red' || $indexerStatus === 'yellow') {
                $degradedReasons[] = "Indexer cluster status is {$indexerStatus}";
            }
        } else {
            $indexerError = $indexerRes['error'] ?? 'Missing indexer status';
            $sectionErrors['indexer'] = $indexerError;
            $unavailableReasons[] = 'Indexer health unavailable: '.$indexerError;
        }

        $indexFailures = null;
        $failuresError = null;
        if ($failuresRes['ok'] && isset($failuresRes['data']['count']) && is_numeric($failuresRes['data']['count'])) {
            $indexFailures = (int) $failuresRes['data']['count'];
            if ($indexFailures > 0) {
                $degradedReasons[] = "{$indexFailures} indexing failure(s) in the last 24 hours";
            }
        } else {
            $failuresError = $failuresRes['error'] ?? 'Missing count field';
            $recordOptionalFailure('Indexing failures', 'indexer_failures', array_merge($failuresRes, ['error' => $failuresError]));
        }

        $nodesTotal = $clusterRes['ok'] ? count($nodes) : null;
        $nodesRunning = $clusterRes['ok']
            ? count(array_filter($nodes, static fn (array $n): bool => ! empty($n['responding']) && $n['is_processing'] && strtolower($n['lifecycle']) === 'running'))
            : null;

        $overallStatus = match (true) {
            $degradedReasons !== [] => 'degraded',
            $unavailableReasons !== [] => 'unknown',
            default => 'healthy',
        };

        return [
            'ok' => true,
            'status' => $overallStatus,
            'degraded_reasons' => $degradedReasons,
            'unavailable_reasons' => $unavailableReasons,
            'no_permission_reasons' => $noPermissionReasons,
            'errors' => $sectionErrors,
            'throughput_per_sec' => $throughput,
            'nodes_total' => $nodesTotal,
            'nodes_running' => $nodesRunning,
            'nodes' => $nodes,
            'journal' => $journalSummary,
            'buffers' => $buffers,
            'indexer' => [
                'status' => $indexerStatus,
                'error' => $indexerError,
                'failures' => $indexFailures,
                'failures_error' => $failuresError,
                'failures_since' => $sinceIso,
                'failures_window' => 'last 24 hours',
            ],
            'error' => null,
        ];
    }

    /**
     * @param array<string, mixed> $j
     * @return array<string, mixed>
     */
    private static function normalizeJournalPayload(string $nodeId, string $hostname, array $j): array
    {
        $enabled = (bool) ($j['enabled'] ?? false);
        $jMaxSize = (int) ($j['journal_size_limit'] ?? $j['journal_config']['max_size'] ?? 0);
        $jCurSize = (int) ($j['journal_size'] ?? 0);
        $jUncommitted = (int) ($j['uncommitted_journal_entries'] ?? 0);
        $jUtilPct = ($enabled && $jMaxSize > 0)
            ? min(100, max(0, (int) round(($jCurSize / $jMaxSize) * 100)))
            : ($enabled ? null : 0);

        return [
            'node_id' => $nodeId,
            'hostname' => $hostname,
            'available' => true,
            'enabled' => $enabled,
            'uncommitted_entries' => $jUncommitted,
            'utilization_pct' => $jUtilPct,
            'size_bytes' => $jCurSize,
            'max_bytes' => $jMaxSize,
            'error' => null,
        ];
    }

    /**
     * List Graylog streams (`GET /api/streams`).
     *
     * @return array{streams: array<int, array<string, mixed>>, error: string|null}
     */
    public function listStreams(?int $timeoutSeconds = null): array
    {
        if (! $this->isConfigured()) {
            return ['streams' => [], 'error' => 'Graylog is not configured.'];
        }

        try {
            $req = $this->readRequest();
            if ($timeoutSeconds !== null) {
                $req = $req->timeout(max(1, min(30, $timeoutSeconds)));
            }
            $res = $req->get('/api/streams');
            if (! $res->successful()) {
                return ['streams' => [], 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }
            $json = $res->json();
            if (! is_array($json) || ! is_array($json['streams'] ?? null)) {
                return ['streams' => [], 'error' => 'Unexpected Graylog streams response schema.'];
            }
            $streams = $json['streams'];
            usort($streams, static fn (array $a, array $b): int => strcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? '')));

            return ['streams' => $streams, 'error' => null];
        } catch (Throwable $e) {
            return ['streams' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * List Graylog inputs (`GET /api/system/inputs`).
     *
     * @return array{inputs: array<int, array<string, mixed>>, error: string|null}
     */
    public function listInputs(): array
    {
        if (! $this->isConfigured()) {
            return ['inputs' => [], 'error' => 'Graylog is not configured.'];
        }

        try {
            $res = $this->readRequest()->get('/api/system/inputs');
            if (! $res->successful()) {
                return ['inputs' => [], 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }
            $json = $res->json();
            if (! is_array($json) || ! is_array($json['inputs'] ?? null)) {
                return ['inputs' => [], 'error' => 'Unexpected Graylog inputs response schema.'];
            }

            return ['inputs' => $json['inputs'], 'error' => null];
        } catch (Throwable $e) {
            return ['inputs' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Search Graylog 7 Events & Alerts (`POST /api/events/search`).
     *
     * @return array{events: array<int, array<string, mixed>>, total: int, error: string|null}
     */
    public function searchEvents(int $relativeSeconds = 86400, int $perPage = 25, string $query = ''): array
    {
        if (! $this->isConfigured()) {
            return ['events' => [], 'total' => 0, 'error' => 'Graylog is not configured.'];
        }

        try {
            $res = $this->readRequest()->post('/api/events/search', [
                'query' => $query,
                'filter' => (object) [],
                'page' => 1,
                'per_page' => max(1, min(100, $perPage)),
                'sort_by' => 'timestamp',
                'sort_direction' => 'desc',
                'timerange' => [
                    'type' => 'relative',
                    'from' => max(60, $relativeSeconds),
                ],
            ]);

            if (! $res->successful()) {
                return ['events' => [], 'total' => 0, 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }

            $json = $res->json() ?: [];

            return [
                'events' => (array) ($json['events'] ?? []),
                'total' => (int) ($json['total_events'] ?? 0),
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['events' => [], 'total' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Pause a Graylog stream (`POST /api/streams/{streamId}/pause`). Requires read_write mode.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function pauseStream(string $streamId): array
    {
        $this->assertWriteAllowed();
        $id = self::sanitizeId($streamId);

        try {
            $res = $this->writeRequest()->post('/api/streams/'.rawurlencode($id).'/pause');
            if (! $res->successful()) {
                return ['ok' => false, 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Resume a Graylog stream (`POST /api/streams/{streamId}/resume`). Requires read_write mode.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function resumeStream(string $streamId): array
    {
        $this->assertWriteAllowed();
        $id = self::sanitizeId($streamId);

        try {
            $res = $this->writeRequest()->post('/api/streams/'.rawurlencode($id).'/resume');
            if (! $res->successful()) {
                return ['ok' => false, 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Start a Graylog input on all cluster nodes (`PUT /api/cluster/inputstates/{inputId}`).
     * Requires read_write mode. Succeeds only if every node returned a non-null result.
     *
     * @return array{ok: bool, error: string|null, nodes?: array<string, mixed>}
     */
    public function startInput(string $inputId): array
    {
        $this->assertWriteAllowed();
        $id = self::sanitizeId($inputId);

        try {
            $res = $this->writeRequest()->put('/api/cluster/inputstates/'.rawurlencode($id));

            return self::parseClusterInputStateResponse($res, 'start');
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Stop a Graylog input on all cluster nodes (`DELETE /api/cluster/inputstates/{inputId}`).
     * Requires read_write mode. Succeeds only if every node returned a non-null result.
     *
     * @return array{ok: bool, error: string|null, nodes?: array<string, mixed>}
     */
    public function stopInput(string $inputId): array
    {
        $this->assertWriteAllowed();
        $id = self::sanitizeId($inputId);

        try {
            $res = $this->writeRequest()->delete('/api/cluster/inputstates/'.rawurlencode($id));

            return self::parseClusterInputStateResponse($res, 'stop');
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param \Illuminate\Http\Client\Response $res
     * @return array{ok: bool, error: string|null, nodes?: array<string, mixed>}
     */
    private static function parseClusterInputStateResponse($res, string $action): array
    {
        if (! $res->successful()) {
            return ['ok' => false, 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
        }

        $json = $res->json();
        if (! is_array($json) || $json === []) {
            return ['ok' => false, 'error' => "Graylog returned no node results when trying to {$action} input."];
        }

        $failedNodes = [];
        foreach ($json as $nodeId => $result) {
            if ($result === null || ! is_array($result)) {
                $failedNodes[] = (string) $nodeId;
            }
        }

        if ($failedNodes !== []) {
            return [
                'ok' => false,
                'nodes' => $json,
                'error' => sprintf('Failed to %s input on node(s): %s', $action, implode(', ', $failedNodes)),
            ];
        }

        return ['ok' => true, 'error' => null, 'nodes' => $json];
    }

    /**
     * Add a stream rule (`POST /api/streams/{streamId}/rules`). Requires read_write mode.
     *
     * @return array{ok: bool, rule_id: string|null, error: string|null}
     */
    public function createStreamRule(string $streamId, string $field, string $value, int $type = 1, string $description = ''): array
    {
        $this->assertWriteAllowed();
        $id = self::sanitizeId($streamId);

        try {
            $res = $this->writeRequest()->post('/api/streams/'.rawurlencode($id).'/rules', [
                'field' => SettingsStore::sanitizeField($field),
                'value' => $value,
                'type' => max(1, min(7, $type)),
                'inverted' => false,
                'description' => $description !== '' ? $description : 'Added via LibreNMS Graylog plugin',
            ]);

            if (! $res->successful()) {
                return ['ok' => false, 'rule_id' => null, 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }

            $json = $res->json() ?: [];

            return [
                'ok' => true,
                'rule_id' => isset($json['streamrule_id']) ? (string) $json['streamrule_id'] : null,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'rule_id' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Parse Graylog 7 `/api/search/messages` JSON response (`schema` + `datarows` + `metadata`)
     * into normalized structured message objects.
     *
     * @param array<string, mixed> $json
     * @return array{rows: array<int, array<string, mixed>>, total: int|null, effective_timerange: array<string, mixed>, error: string|null}
     */
    public static function parseSearchMessagesResponse(array $json): array
    {
        $rows = [];
        $metadata = is_array($json['metadata'] ?? null) ? $json['metadata'] : [];
        $effectiveTimerange = is_array($metadata['effective_timerange'] ?? null) ? $metadata['effective_timerange'] : [];

        $hasTabular = isset($json['schema']) && is_array($json['schema']) && isset($json['datarows']) && is_array($json['datarows']);
        $hasMessages = isset($json['messages']) && is_array($json['messages']);
        if (! $hasTabular && ! $hasMessages) {
            return [
                'rows' => [],
                'total' => null,
                'effective_timerange' => $effectiveTimerange,
                'error' => 'Unexpected Graylog search response schema (missing schema/datarows).',
            ];
        }

        if ($hasTabular) {
            $columns = [];
            foreach ($json['schema'] as $col) {
                if (is_array($col)) {
                    $columns[] = (string) ($col['field'] ?? $col['name'] ?? '');
                } else {
                    $columns[] = (string) $col;
                }
            }

            foreach ($json['datarows'] as $rawRow) {
                if (! is_array($rawRow)) {
                    continue;
                }
                $assoc = [];
                foreach ($columns as $idx => $colName) {
                    if ($colName === '') {
                        continue;
                    }
                    if (array_key_exists($idx, $rawRow)) {
                        $assoc[$colName] = $rawRow[$idx];
                    }
                }
                $rows[] = self::normalizeMessageRecord($assoc);
            }
        } elseif (isset($json['messages']) && is_array($json['messages'])) {
            // Graceful fallback for object-style message envelopes.
            foreach ($json['messages'] as $entry) {
                $msg = is_array($entry['message'] ?? null) ? $entry['message'] : (is_array($entry) ? $entry : []);
                if ($msg !== []) {
                    $rows[] = self::normalizeMessageRecord($msg);
                }
            }
        }

        $rawTotal = $metadata['total_results'] ?? $json['total_results'] ?? null;
        $total = is_numeric($rawTotal) ? (int) $rawTotal : null;

        return [
            'rows' => $rows,
            'total' => $total,
            'effective_timerange' => $effectiveTimerange,
            'error' => null,
        ];
    }

    /**
     * Parse Graylog 7 `/api/search/aggregate` JSON response (`schema` + `datarows` + `metadata`).
     *
     * @param array<string, mixed> $json
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, effective_timerange: array<string, mixed>, error: string|null}
     */
    public static function parseAggregateResponse(array $json): array
    {
        if (! isset($json['schema'], $json['datarows']) || ! is_array($json['schema']) || ! is_array($json['datarows'])) {
            return [
                'columns' => [],
                'rows' => [],
                'effective_timerange' => [],
                'error' => 'Unexpected Graylog aggregate response schema (missing schema/datarows).',
            ];
        }

        $columns = [];
        $schema = $json['schema'];
        foreach ($schema as $idx => $col) {
            if (! is_array($col)) {
                $columns[] = 'col_'.$idx;
                continue;
            }
            if (($col['column_type'] ?? '') === 'metric') {
                $fn = (string) ($col['function'] ?? 'count');
                $field = (string) ($col['field'] ?? '');
                $columns[] = $field !== '' ? "{$fn}_{$field}" : $fn;
            } else {
                $columns[] = (string) ($col['field'] ?? $col['name'] ?? 'col_'.$idx);
            }
        }

        $rows = [];
        $datarows = is_array($json['datarows'] ?? null) ? $json['datarows'] : [];
        foreach ($datarows as $rawRow) {
            if (! is_array($rawRow)) {
                continue;
            }
            $assoc = [];
            foreach ($columns as $idx => $name) {
                $assoc[$name] = $rawRow[$idx] ?? null;
            }
            $rows[] = $assoc;
        }

        $metadata = is_array($json['metadata'] ?? null) ? $json['metadata'] : [];

        return [
            'columns' => $columns,
            'rows' => $rows,
            'effective_timerange' => is_array($metadata['effective_timerange'] ?? null) ? $metadata['effective_timerange'] : [],
            'error' => null,
        ];
    }

    /**
     * Normalize a single Graylog message dictionary into standard + structured fields.
     * Filters out Graylog 7's "-" placeholder values for unset index fields.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalizeMessageRecord(array $raw): array
    {
        $coreKeys = ['timestamp', 'source', 'message', 'level', 'facility', 'gl2_remote_ip', 'gl2_message_id', '_id', 'streams'];
        $extra = [];
        foreach ($raw as $k => $v) {
            if (in_array($k, $coreKeys, true) || $v === null || $v === '' || $v === '-') {
                continue;
            }
            $extra[(string) $k] = $v;
        }
        ksort($extra);

        $levelRaw = $raw['level'] ?? null;
        $level = is_numeric($levelRaw) ? (int) $levelRaw : null;

        $cleanCore = static fn (mixed $val): string => ($val === null || $val === '-') ? '' : (string) $val;
        $message = $cleanCore($raw['message'] ?? '');
        $facility = $cleanCore($raw['facility'] ?? '');

        return [
            'id' => $cleanCore($raw['_id'] ?? $raw['gl2_message_id'] ?? ''),
            'timestamp' => $cleanCore($raw['timestamp'] ?? ''),
            'source' => $cleanCore($raw['source'] ?? ''),
            'gl2_remote_ip' => $cleanCore($raw['gl2_remote_ip'] ?? ''),
            'level' => $level,
            'level_name' => self::severityName($level),
            'facility' => $facility,
            'subsystem' => self::extractSubsystem($message, $extra),
            'normalized_event' => class_exists(EventNormalizer::class) ? EventNormalizer::classify($message, $extra) : null,
            'interface' => class_exists(EventNormalizer::class) ? EventNormalizer::extractInterface($message, $extra) : null,
            'message' => $message,
            'streams' => is_array($raw['streams'] ?? null) ? $raw['streams'] : [],
            'fields' => $extra,
        ];
    }

    /**
     * Extract a clean daemon / subsystem tag from structured fields or syslog message text
     * (OmniSwitch swlogd, FortiGate subtype, Cisco/EOS mnemonics, Linux daemons).
     *
     * @param array<string, mixed> $fields
     */
    public static function extractSubsystem(string $message, array $fields = []): string
    {
        // 1. Structured firewall/vendor fields (e.g. FortiGate type/subtype)
        if (! empty($fields['subtype']) && is_string($fields['subtype']) && $fields['subtype'] !== '-') {
            $type = (! empty($fields['type']) && is_string($fields['type']) && $fields['type'] !== '-') ? $fields['type'].'/' : '';

            return $type.$fields['subtype'];
        }
        if (! empty($fields['application_name']) && is_string($fields['application_name']) && $fields['application_name'] !== '-') {
            return $fields['application_name'];
        }

        // 2. Alcatel-Lucent OmniSwitch RFC3164: "<host> swlogd <app> <subapp> <SEV>: ..."
        if (preg_match('/\bswlogd\s+([A-Za-z0-9_.-]+)(?:\s+([A-Za-z0-9_.-]+))?\s+(?:INFO|WARN|WARNING|ERR|ERROR|EVENT|ALERT|CRIT|DEBUG):/i', $message, $m)) {
            $app = $m[1];
            $sub = $m[2] ?? '';
            if ($sub !== '' && strcasecmp($sub, $app) !== 0 && ! in_array(strtolower($sub), ['main', 'pkg', 'mipgwd', 'lanni', 'lancmmmip'], true)) {
                return $app.'/'.$sub;
            }

            return $app;
        }
        // 2b. Alcatel-Lucent OmniSwitch RFC5424 (`swlog advanced enable`): "swlog - - - <app> <subapp> <sev>(<n>) ..."
        if (preg_match('/\bswlog\s+-\s+-\s+-\s+([A-Za-z0-9_.-]+)(?:\s+([A-Za-z0-9_.-]+))?\s+[a-z0-9]+\(\d+\)/i', $message, $m)) {
            $app = $m[1];
            $sub = $m[2] ?? '';
            if ($sub !== '' && strcasecmp($sub, $app) !== 0 && ! in_array(strtolower($sub), ['main', 'pkg', 'mipgwd'], true)) {
                return $app.'/'.$sub;
            }

            return $app;
        }
        if (str_contains($message, 'swlogd ^^ repeated')) {
            return 'swlogd/repeated';
        }

        // 3. Cisco / NX-OS / Arista EOS mnemonic: %BGP-5-ADJCHANGE:
        if (preg_match('/%([A-Z0-9_]+)-\d+-[A-Z0-9_]+:/', $message, $m)) {
            return $m[1];
        }

        // 4. Standard syslog daemon with PID: "<host> sshd-session[31460] ..."
        if (preg_match('/^(?:\S+\s+)?([A-Za-z0-9_.-]+)\[\d+\]/', $message, $m)) {
            return $m[1];
        }

        // 5. Simple prefix like "validate_sig ..."
        if (preg_match('/^(validate_sig|kernel|systemd|cron|sudo)\b/i', $message, $m)) {
            return strtolower($m[1]);
        }

        return '';
    }

    public static function severityName(?int $level): string
    {
        return match ($level) {
            0 => 'Emergency',
            1 => 'Alert',
            2 => 'Critical',
            3 => 'Error',
            4 => 'Warning',
            5 => 'Notice',
            6 => 'Informational',
            7 => 'Debug',
            default => 'Unknown',
        };
    }

    public function assertWriteAllowed(): void
    {
        if (! $this->isReadWrite()) {
            throw new RuntimeException('Graylog plugin is configured in read-only mode. Enable read-write mode in plugin settings to perform this action.');
        }
    }

    private function request(?string $overrideToken = null): PendingRequest
    {
        $verifyOption = $this->verifySsl;
        if ($this->verifySsl && $this->caBundle !== '' && is_file($this->caBundle) && is_readable($this->caBundle)) {
            $verifyOption = $this->caBundle;
        }

        return Http::baseUrl($this->baseUrl)
            ->withBasicAuth($overrideToken !== null && $overrideToken !== '' ? $overrideToken : $this->token, 'token')
            ->withHeaders([
                'Accept' => 'application/json',
                'X-Requested-By' => 'librenms-graylog',
            ])
            ->timeout($this->timeout)
            ->withOptions([
                'verify' => $verifyOption,
                'allow_redirects' => false,
            ]);
    }

    /**
     * Non-retrying HTTP client for write operations, using the dedicated write token
     * (`GRAYLOG_PLUGIN_WRITE_TOKEN`) when configured.
     */
    private function writeRequest(): PendingRequest
    {
        return $this->request($this->writeToken !== '' ? $this->writeToken : $this->token);
    }

    /**
     * Bounded-retry HTTP client strictly for safe, idempotent read requests.
     * Retries transient connection errors or HTTP 429/502/503/504 up to 2 times.
     */
    private function readRequest(): PendingRequest
    {
        return $this->request()->retry(
            2,
            200,
            static function (Throwable $e): bool {
                if ($e instanceof ConnectionException) {
                    return true;
                }
                if ($e instanceof RequestException && $e->response !== null) {
                    return in_array($e->response->status(), [429, 502, 503, 504], true);
                }

                return false;
            },
            false
        );
    }

    private static function sanitizeId(string $id): string
    {
        $clean = trim($id);
        if (! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clean)) {
            throw new RuntimeException('Invalid Graylog resource identifier.');
        }

        return $clean;
    }

    private static function extractErrorMessage(mixed $json, string $fallbackBody): string
    {
        if (is_array($json)) {
            foreach (['message', 'error', 'detail'] as $k) {
                if (! empty($json[$k]) && is_string($json[$k])) {
                    return $json[$k];
                }
            }
        }

        $trimmed = trim(strip_tags($fallbackBody));

        return $trimmed !== '' ? substr($trimmed, 0, 200) : 'Unknown error';
    }
}
