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
     * @param array<string, mixed> $timerange e.g. ['type' => 'relative', 'from' => 3600] or ['type' => 'absolute', 'from' => ..., 'to' => ...]
     * @param array<int, string> $streams
     * @param array<int, string> $fields
     * @return array{rows: array<int, array<string, mixed>>, total: int, effective_timerange: array<string, mixed>, error: string|null}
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
            return ['rows' => [], 'total' => 0, 'effective_timerange' => [], 'error' => 'Graylog is not configured.'];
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
                    'total' => 0,
                    'effective_timerange' => [],
                    'error' => 'Graylog search failed (HTTP '.$res->status().'): '.self::extractErrorMessage($res->json(), $res->body()),
                ];
            }

            $json = $res->json();
            if (! is_array($json)) {
                return [
                    'rows' => [],
                    'total' => 0,
                    'effective_timerange' => [],
                    'error' => 'Graylog search returned a malformed non-JSON response.',
                ];
            }

            return self::parseSearchMessagesResponse($json);
        } catch (Throwable $e) {
            return [
                'rows' => [],
                'total' => 0,
                'effective_timerange' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Run a Graylog 7 aggregation (`GET /api/search/aggregate`).
     *
     * @param array<int, string> $groups
     * @param array<int, string> $metrics
     * @param array<int, string> $streams
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, effective_timerange: array<string, mixed>, error: string|null}
     */
    public function aggregate(
        string $query,
        int $relativeSeconds,
        array $groups,
        array $metrics = ['count'],
        array $streams = [],
        int $limit = 50
    ): array {
        if (! $this->isConfigured()) {
            return ['columns' => [], 'rows' => [], 'effective_timerange' => [], 'error' => 'Graylog is not configured.'];
        }

        $qsParts = [
            'query='.rawurlencode(trim($query) !== '' ? trim($query) : '*'),
            'timerange='.max(60, $relativeSeconds),
            'limit='.max(1, min(10000, $limit)),
        ];

        foreach ($groups as $g) {
            if (trim($g) !== '') {
                $qsParts[] = 'groups='.rawurlencode(trim($g));
            }
        }
        foreach ($metrics as $m) {
            if (trim($m) !== '') {
                $qsParts[] = 'metrics='.rawurlencode(trim($m));
            }
        }
        foreach ($streams as $s) {
            if (trim($s) !== '') {
                $qsParts[] = 'streams='.rawurlencode(trim($s));
            }
        }

        try {
            $res = $this->readRequest()->get('/api/search/aggregate?'.implode('&', $qsParts));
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
     * Run a Graylog 7 aggregation via `POST /api/search/aggregate`, supporting both
     * relative and absolute timeranges.
     *
     * @param array<string, mixed> $timerange
     * @param array<int, string> $groups
     * @param array<int, string> $metrics
     * @param array<int, string> $streams
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>, effective_timerange: array<string, mixed>, error: string|null}
     */
    public function aggregatePost(
        string $query,
        array $timerange,
        array $groups,
        array $metrics = ['count'],
        array $streams = [],
        int $limit = 2000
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
     * Collect Graylog 7 infrastructure health metrics (nodes, throughput, journal,
     * buffers, OpenSearch/Elasticsearch cluster health, and indexing failures).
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
                    return ['ok' => false, 'data' => [], 'error' => 'HTTP '.$res->status()];
                }
                $json = $res->json();

                return is_array($json)
                    ? ['ok' => true, 'data' => $json, 'error' => null]
                    : ['ok' => false, 'data' => [], 'error' => 'Invalid JSON'];
            } catch (Throwable $e) {
                return ['ok' => false, 'data' => [], 'error' => $e->getMessage()];
            }
        };

        $clusterRes = $safeGet('/api/cluster');
        $throughputRes = $safeGet('/api/system/throughput');
        $journalRes = $safeGet('/api/system/journal');
        $buffersRes = $safeGet('/api/system/buffers');
        $indexerRes = $safeGet('/api/system/indexer/cluster/health');
        $failuresRes = $safeGet('/api/system/indexer/failures/count');

        if (! $clusterRes['ok'] && ! $throughputRes['ok'] && ! $journalRes['ok']) {
            return [
                'ok' => false,
                'status' => 'unavailable',
                'error' => $clusterRes['error'] ?? $throughputRes['error'] ?? 'Graylog unreachable',
                'nodes' => [],
            ];
        }

        $nodes = [];
        foreach ($clusterRes['data'] as $nodeId => $nodeInfo) {
            if (! is_array($nodeInfo)) {
                continue;
            }
            $nodes[] = [
                'id' => (string) $nodeId,
                'hostname' => (string) ($nodeInfo['hostname'] ?? $nodeId),
                'version' => (string) ($nodeInfo['version'] ?? ''),
                'is_processing' => (bool) ($nodeInfo['is_processing'] ?? false),
                'lifecycle' => (string) ($nodeInfo['lifecycle'] ?? 'unknown'),
                'lb_status' => (string) ($nodeInfo['lb_status'] ?? 'unknown'),
            ];
        }

        $throughput = (int) ($throughputRes['data']['throughput'] ?? 0);

        $j = $journalRes['data'];
        $jMaxSize = max(1, (int) ($j['journal_config']['max_size'] ?? 0));
        $jCurSize = (int) ($j['journal_size'] ?? 0);
        $jUncommitted = (int) ($j['uncommitted_journal_entries'] ?? 0);
        $jUtilPct = $jMaxSize > 1 ? min(100, (int) round(($jCurSize / $jMaxSize) * 100)) : 0;

        $b = $buffersRes['data']['buffers'] ?? $buffersRes['data'];
        $bufPct = static function (array $bufs, string $key): int {
            $raw = $bufs[$key]['utilization_percentage'] ?? null;
            if (is_numeric($raw)) {
                return min(100, max(0, (int) round((float) $raw)));
            }
            $size = (int) ($bufs[$key]['size'] ?? 0);
            $util = (int) ($bufs[$key]['utilization'] ?? 0);

            return $size > 0 ? min(100, (int) round(($util / $size) * 100)) : 0;
        };

        $inputBufPct = is_array($b) ? $bufPct($b, 'input') : 0;
        $processBufPct = is_array($b) ? $bufPct($b, 'process') : 0;
        $outputBufPct = is_array($b) ? $bufPct($b, 'output') : 0;

        $indexerStatus = strtolower((string) ($indexerRes['data']['status'] ?? 'unknown'));
        $indexFailures = (int) ($failuresRes['data']['count'] ?? 0);

        $degradedReasons = [];
        if ($indexerStatus === 'red' || $indexerStatus === 'yellow') {
            $degradedReasons[] = "Indexer cluster status is {$indexerStatus}";
        }
        if ($jUtilPct >= 70) {
            $degradedReasons[] = "Journal utilization high ({$jUtilPct}%)";
        }
        if ($processBufPct >= 80 || $outputBufPct >= 80) {
            $degradedReasons[] = 'Buffer utilization high';
        }
        if ($indexFailures > 0) {
            $degradedReasons[] = "{$indexFailures} indexing failure(s)";
        }
        foreach ($nodes as $n) {
            if (! $n['is_processing'] || strtolower($n['lifecycle']) !== 'running') {
                $degradedReasons[] = "Node {$n['hostname']} lifecycle={$n['lifecycle']}";
            }
        }

        return [
            'ok' => true,
            'status' => $degradedReasons === [] ? 'healthy' : 'degraded',
            'degraded_reasons' => $degradedReasons,
            'throughput_per_sec' => $throughput,
            'nodes_total' => count($nodes),
            'nodes_running' => count(array_filter($nodes, static fn (array $n): bool => $n['is_processing'] && strtolower($n['lifecycle']) === 'running')),
            'nodes' => $nodes,
            'journal' => [
                'enabled' => (bool) ($j['enabled'] ?? false),
                'uncommitted_entries' => $jUncommitted,
                'utilization_pct' => $jUtilPct,
                'size_bytes' => $jCurSize,
                'max_bytes' => $jMaxSize,
            ],
            'buffers' => [
                'input_pct' => $inputBufPct,
                'process_pct' => $processBufPct,
                'output_pct' => $outputBufPct,
            ],
            'indexer' => [
                'status' => $indexerStatus,
                'failures' => $indexFailures,
            ],
            'error' => null,
        ];
    }

    /**
     * List Graylog streams (`GET /api/streams`).
     *
     * @return array{streams: array<int, array<string, mixed>>, error: string|null}
     */
    public function listStreams(): array
    {
        if (! $this->isConfigured()) {
            return ['streams' => [], 'error' => 'Graylog is not configured.'];
        }

        try {
            $res = $this->readRequest()->get('/api/streams');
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
     * Start a Graylog input (`POST /api/system/inputstates/{inputId}`). Requires read_write mode.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function startInput(string $inputId): array
    {
        $this->assertWriteAllowed();
        $id = self::sanitizeId($inputId);

        try {
            $res = $this->writeRequest()->post('/api/system/inputstates/'.rawurlencode($id));
            if (! $res->successful()) {
                return ['ok' => false, 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Stop a Graylog input (`DELETE /api/system/inputstates/{inputId}`). Requires read_write mode.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function stopInput(string $inputId): array
    {
        $this->assertWriteAllowed();
        $id = self::sanitizeId($inputId);

        try {
            $res = $this->writeRequest()->delete('/api/system/inputstates/'.rawurlencode($id));
            if (! $res->successful()) {
                return ['ok' => false, 'error' => 'HTTP '.$res->status().': '.self::extractErrorMessage($res->json(), $res->body())];
            }

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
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
     * @return array{rows: array<int, array<string, mixed>>, total: int, effective_timerange: array<string, mixed>, error: string|null}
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
                'total' => 0,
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

        $total = (int) ($metadata['total_results'] ?? $json['total_results'] ?? count($rows));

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
