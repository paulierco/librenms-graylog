<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Tests;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

/**
 * Strict fake Graylog 7.0.9 / 7.2.3 HTTP API contract server for plugin tests.
 *
 * Validates HTTP method, path, query parameters, and JSON request body fields
 * against Graylog's actual REST resource classes. Any unknown endpoint, wrong
 * method, unknown parameter, or invalid payload records a contract violation
 * and returns HTTP 400 (never silently accepting broken requests).
 */
final class FakeGraylogServer
{
    public const DEFAULT_GROUP_LIMIT = 15;

    /** @var array<int, array{method: string, path: string, query: string, data: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<int, string> */
    public array $violations = [];

    /** @var array<string, int> source => count */
    public array $sources = [];

    /** @var array<string, int> source => error count */
    public array $errorSources = [];

    /** @var array<int, array<string, mixed>> */
    public array $messages = [];

    /** @var array<int, array<string, mixed>> */
    public array $events = [];

    /** @var array<int, array<string, mixed>> */
    public array $streams = [];

    /** @var array<int, array<string, mixed>> */
    public array $inputs = [];

    /** @var array<string, array<string, mixed>|null> */
    public array $clusterNodes = [
        'node-1' => [
            'hostname' => 'graylog-1.example.test',
            'version' => '7.0.9+abcdef0',
            'is_processing' => true,
            'lifecycle' => 'running',
            'lb_status' => 'alive',
        ],
    ];

    public int $throughput = 120;

    /** @var array<string, array<string, mixed>|int> */
    public array $nodeJournals = [
        'node-1' => [
            'enabled' => true,
            'append_events_per_second' => 120,
            'read_events_per_second' => 120,
            'uncommitted_journal_entries' => 5,
            'journal_size' => 104857600,
            'journal_size_limit' => 1073741824,
            'number_of_segments' => 2,
        ],
    ];

    /** @var array<string, array<string, int|float>|null> */
    public array $nodeBuffers = [
        'node-1' => [
            'org.graylog2.buffers.input.usage' => 16384,
            'org.graylog2.buffers.input.size' => 65536,
            'org.graylog2.buffers.process.usage' => 256,
            'org.graylog2.buffers.process.size' => 1024,
            'org.graylog2.buffers.output.usage' => 128,
            'org.graylog2.buffers.output.size' => 1024,
        ],
    ];

    public string $indexerStatus = 'green';
    public int $indexerFailures = 0;

    /** @var array<string, array<string, mixed>|null> */
    public array $inputStateResults = [
        'node-1' => ['state' => 'RUNNING'],
    ];

    /** @var array<string, int> path => forced HTTP status */
    public array $forceStatus = [];

    public bool $failAggregates = false;
    public bool $failCountAggregation = false;

    /** @var (\Closure(array<string, mixed>): (array<int, array<int, mixed>>|null))|null */
    public ?\Closure $customMessageRows = null;

    /** @var (\Closure(array<string, mixed>): (array<int, array<int, mixed>>|null))|null */
    public ?\Closure $customAggregateRows = null;

    public bool $enforceStrict = true;

    public function install(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($this->handler());
    }

    /**
     * @return \Closure(HttpClientRequest): PromiseInterface
     */
    public function handler(): \Closure
    {
        return function (HttpClientRequest $req): PromiseInterface {
            $method = strtoupper($req->method());
            $parsed = parse_url($req->url());
            $path = (string) ($parsed['path'] ?? '');
            $query = (string) ($parsed['query'] ?? '');
            $rawData = $req->data();
            $data = is_array($rawData) ? $rawData : [];

            $this->requests[] = [
                'method' => $method,
                'path' => $path,
                'query' => $query,
                'data' => $data,
            ];

            foreach ($this->forceStatus as $prefix => $status) {
                if (str_ends_with($prefix, '*')) {
                    if (str_starts_with($path, rtrim($prefix, '*'))) {
                        return Http::response(['message' => "Forced HTTP {$status} for {$prefix}"], $status);
                    }
                } elseif ($path === $prefix) {
                    return Http::response(['message' => "Forced HTTP {$status} for {$prefix}"], $status);
                }
            }

            // POST /api/search/messages — ScriptingApiResource (no total_results in Metadata!)
            if ($path === '/api/search/messages') {
                if ($method !== 'POST') {
                    return $this->violation("Expected POST /api/search/messages, got {$method}", 405);
                }
                if ($msg = $this->checkAllowedKeys($data, ['query', 'streams', 'stream_categories', 'timerange', 'sort', 'sort_order', 'from', 'size', 'fields'], 'POST /api/search/messages')) {
                    return $this->violation($msg, 400);
                }

                return $this->handleSearchMessages($data);
            }

            // POST /api/search/aggregate — ScriptingApiResource (GET is forbidden by contract test!)
            if ($path === '/api/search/aggregate') {
                if ($method !== 'POST') {
                    return $this->violation("GET /api/search/aggregate has no limit in Graylog 7.0.x; use POST /api/search/aggregate (got {$method})", 400);
                }
                if ($query !== '') {
                    return $this->violation("Unexpected query string on POST /api/search/aggregate: {$query}", 400);
                }
                if ($msg = $this->checkAllowedKeys($data, ['query', 'streams', 'stream_categories', 'timerange', 'group_by', 'metrics'], 'POST /api/search/aggregate')) {
                    return $this->violation($msg, 400);
                }

                return $this->handleAggregate($data);
            }

            // POST /api/events/search — EventsResource
            if ($path === '/api/events/search') {
                if ($method !== 'POST') {
                    return $this->violation("Expected POST /api/events/search, got {$method}", 405);
                }
                if ($msg = $this->checkAllowedKeys($data, ['query', 'filter', 'page', 'per_page', 'sort_by', 'sort_direction', 'timerange'], 'POST /api/events/search')) {
                    return $this->violation($msg, 400);
                }

                return Http::response([
                    'events' => $this->events,
                    'total_events' => count($this->events),
                    'used_indices' => [],
                    'duration' => 1,
                ], 200);
            }

            // GET /api/streams
            if ($path === '/api/streams') {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET /api/streams, got {$method}", 405);
                }

                return Http::response(['total' => count($this->streams), 'streams' => $this->streams], 200);
            }

            // POST /api/streams/{id}/rules
            if (preg_match('#^/api/streams/([A-Za-z0-9_-]+)/rules$#', $path) === 1) {
                if ($method !== 'POST') {
                    return $this->violation("Expected POST {$path}, got {$method}", 405);
                }
                if ($msg = $this->checkAllowedKeys($data, ['field', 'value', 'type', 'inverted', 'description'], "POST {$path}")) {
                    return $this->violation($msg, 400);
                }

                return Http::response(['streamrule_id' => 'rule-fake-001'], 201);
            }

            // POST /api/streams/{id}/pause | /resume
            if (preg_match('#^/api/streams/([A-Za-z0-9_-]+)/(pause|resume)$#', $path) === 1) {
                if ($method !== 'POST') {
                    return $this->violation("Expected POST {$path}, got {$method}", 405);
                }

                return Http::response([], 204);
            }

            // GET /api/system/inputs
            if ($path === '/api/system/inputs') {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET /api/system/inputs, got {$method}", 405);
                }

                return Http::response(['total' => count($this->inputs), 'inputs' => $this->inputs], 200);
            }

            // PUT / DELETE /api/cluster/inputstates/{id} — ClusterInputStatesResource
            if (preg_match('#^/api/cluster/inputstates/([A-Za-z0-9_-]+)$#', $path) === 1) {
                if (! in_array($method, ['PUT', 'DELETE'], true)) {
                    return $this->violation("Expected PUT or DELETE {$path}, got {$method}", 405);
                }

                return Http::response($this->inputStateResults, 200);
            }

            // Reject deprecated single-node /api/system/inputstates/{id}
            if (preg_match('#^/api/system/inputstates/#', $path) === 1) {
                return $this->violation("Use /api/cluster/inputstates/{id} instead of {$method} {$path}", 400);
            }

            // Reject non-existent /api/system/buffers
            if ($path === '/api/system/buffers') {
                return $this->violation('GET /api/system/buffers does not exist in Graylog 7', 404);
            }

            // GET /api/cluster — ClusterSystemResource
            if ($path === '/api/cluster') {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET /api/cluster, got {$method}", 405);
                }

                return Http::response($this->clusterNodes, 200);
            }

            // GET /api/cluster/{nodeId}/journal — ClusterJournalResource
            if (preg_match('#^/api/cluster/([^/]+)/journal$#', $path, $m) === 1) {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET {$path}, got {$method}", 405);
                }
                $nid = rawurldecode($m[1]);
                $entry = $this->nodeJournals[$nid] ?? null;
                if (is_int($entry)) {
                    return Http::response(['message' => 'Journal error'], $entry);
                }
                if (! is_array($entry)) {
                    return Http::response(['message' => "Unknown node {$nid}"], 404);
                }

                return Http::response($entry, 200);
            }

            // GET /api/system/journal — JournalResource
            if ($path === '/api/system/journal') {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET /api/system/journal, got {$method}", 405);
                }
                $first = reset($this->nodeJournals);
                if (is_int($first)) {
                    return Http::response(['message' => 'Journal error'], $first);
                }

                return Http::response(is_array($first) ? $first : ['enabled' => false], 200);
            }

            // POST /api/cluster/metrics/multiple — ClusterMetricsResource
            if ($path === '/api/cluster/metrics/multiple') {
                if ($method !== 'POST') {
                    return $this->violation("Expected POST /api/cluster/metrics/multiple, got {$method}", 405);
                }
                if ($msg = $this->checkAllowedKeys($data, ['metrics'], 'POST /api/cluster/metrics/multiple')) {
                    return $this->violation($msg, 400);
                }
                if (! is_array($data['metrics'] ?? null)) {
                    return $this->violation('POST /api/cluster/metrics/multiple requires metrics array', 400);
                }
                $out = [];
                foreach ($this->nodeBuffers as $nid => $metricMap) {
                    if ($metricMap === null) {
                        $out[$nid] = null;
                        continue;
                    }
                    $list = [];
                    foreach ($data['metrics'] as $mName) {
                        if (is_string($mName) && array_key_exists($mName, $metricMap)) {
                            $parts = explode('.', $mName);
                            $list[] = [
                                'full_name' => $mName,
                                'name' => end($parts),
                                'type' => 'gauge',
                                'metric' => ['value' => $metricMap[$mName]],
                            ];
                        }
                    }
                    $out[$nid] = ['total' => count($list), 'metrics' => $list];
                }

                return Http::response($out, 200);
            }

            // GET /api/system/throughput — ThroughputResource
            if ($path === '/api/system/throughput') {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET /api/system/throughput, got {$method}", 405);
                }

                return Http::response(['throughput' => $this->throughput], 200);
            }

            // GET /api/system/indexer/cluster/health — IndexerClusterResource
            if ($path === '/api/system/indexer/cluster/health') {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET /api/system/indexer/cluster/health, got {$method}", 405);
                }

                return Http::response(['status' => $this->indexerStatus], 200);
            }

            // GET /api/system/indexer/failures/count?since=<ISO8601> — FailuresResource
            if ($path === '/api/system/indexer/failures/count') {
                if ($method !== 'GET') {
                    return $this->violation("Expected GET /api/system/indexer/failures/count, got {$method}", 405);
                }
                parse_str($query, $qs);
                foreach (array_keys($qs) as $qk) {
                    if ($qk !== 'since') {
                        return $this->violation("Unexpected query parameter '{$qk}' on /api/system/indexer/failures/count", 400);
                    }
                }
                $since = (string) ($qs['since'] ?? '');
                if ($since === '' || strtotime($since) === false) {
                    return $this->violation('Missing or invalid ISO-8601 since query parameter on /api/system/indexer/failures/count', 400);
                }

                return Http::response(['count' => $this->indexerFailures], 200);
            }

            return $this->violation("Unknown Graylog 7 API endpoint: {$method} {$path}", 404);
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleSearchMessages(array $data): PromiseInterface
    {
        if ($this->customMessageRows !== null) {
            $rows = ($this->customMessageRows)($data);
            if ($rows !== null) {
                return Http::response([
                    'schema' => [
                        ['column_type' => 'field', 'field' => 'timestamp'],
                        ['column_type' => 'field', 'field' => 'source'],
                        ['column_type' => 'field', 'field' => 'level'],
                        ['column_type' => 'field', 'field' => 'message'],
                    ],
                    'datarows' => $rows,
                    'metadata' => [
                        'effective_timerange' => [
                            'from' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 3600),
                            'to' => gmdate('Y-m-d\TH:i:s.000\Z'),
                        ],
                    ],
                ], 200);
            }
        }

        $from = max(0, (int) ($data['from'] ?? 0));
        $size = max(1, (int) ($data['size'] ?? 10));
        $slice = array_slice($this->messages, $from, $size);
        $datarows = [];
        foreach ($slice as $m) {
            $datarows[] = [
                (string) ($m['timestamp'] ?? gmdate('Y-m-d\TH:i:s.000\Z')),
                (string) ($m['source'] ?? ''),
                (int) ($m['level'] ?? 6),
                (string) ($m['message'] ?? ''),
            ];
        }

        return Http::response([
            'schema' => [
                ['column_type' => 'field', 'field' => 'timestamp'],
                ['column_type' => 'field', 'field' => 'source'],
                ['column_type' => 'field', 'field' => 'level'],
                ['column_type' => 'field', 'field' => 'message'],
            ],
            'datarows' => $datarows,
            // Intentionally NO metadata.total_results — matches Graylog 7.0.9 / 7.2.3 Metadata.java!
            'metadata' => [
                'effective_timerange' => [
                    'from' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 3600),
                    'to' => gmdate('Y-m-d\TH:i:s.000\Z'),
                ],
            ],
        ], 200);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleAggregate(array $data): PromiseInterface
    {
        if ($this->failAggregates) {
            return Http::response(['message' => 'Graylog aggregate unavailable'], 503);
        }

        $groupBy = $data['group_by'] ?? null;
        if (! is_array($groupBy) || $groupBy === []) {
            return $this->violation('AggregationRequestSpec requires non-empty group_by', 400);
        }

        $primaryGroup = $groupBy[0] ?? null;
        if (! is_array($primaryGroup) || empty($primaryGroup['field']) || ! is_string($primaryGroup['field'])) {
            return $this->violation('group_by entry must contain non-empty string field', 400);
        }

        // Validate Grouping: at most one of limit, timeunit, scaling, ranges
        foreach ($groupBy as $g) {
            if (! is_array($g)) {
                return $this->violation('Each group_by entry must be an object', 400);
            }
            if ($msg = $this->checkAllowedKeys($g, ['field', 'limit', 'timeunit', 'scaling', 'ranges'], 'group_by entry')) {
                return $this->violation($msg, 400);
            }
            $exclusive = 0;
            foreach (['limit', 'timeunit', 'scaling', 'ranges'] as $k) {
                if (array_key_exists($k, $g)) {
                    $exclusive++;
                }
            }
            if ($exclusive > 1) {
                return $this->violation("Only one attribute out of 'limit', 'timeunit', 'scaling' or 'ranges' can be specified", 400);
            }
            if (($g['field'] ?? '') === 'timestamp' && array_key_exists('limit', $g)) {
                return $this->violation('timestamp grouping must not specify limit', 400);
            }
        }

        // Validate timerange format
        $tr = $data['timerange'] ?? null;
        if (! is_array($tr) || ! in_array($tr['type'] ?? '', ['relative', 'absolute'], true)) {
            return $this->violation('timerange must be an object with type relative or absolute', 400);
        }

        $field = (string) $primaryGroup['field'];
        $groupLimit = isset($primaryGroup['limit']) && is_numeric($primaryGroup['limit']) && (int) $primaryGroup['limit'] > 0
            ? (int) $primaryGroup['limit']
            : self::DEFAULT_GROUP_LIMIT;

        if ($field === 'timestamp' && count($groupBy) === 1 && $this->failCountAggregation) {
            return Http::response(['message' => 'Count aggregation failed'], 503);
        }

        if ($this->customAggregateRows !== null) {
            $custom = ($this->customAggregateRows)($data);
            if ($custom !== null) {
                $schema = [];
                foreach ($groupBy as $g) {
                    $schema[] = ['column_type' => 'grouping', 'field' => (string) $g['field']];
                }
                $schema[] = ['column_type' => 'metric', 'name' => 'count'];

                return Http::response([
                    'schema' => $schema,
                    'datarows' => array_slice($custom, 0, $field === 'timestamp' ? count($custom) : $groupLimit),
                    'metadata' => [
                        'effective_timerange' => [
                            'from' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 3600),
                            'to' => gmdate('Y-m-d\TH:i:s.000\Z'),
                        ],
                    ],
                ], 200);
            }
        }

        $query = (string) ($data['query'] ?? '*');

        // Single timestamp grouping (used by GraylogClient::countMessages)
        if ($field === 'timestamp' && count($groupBy) === 1) {
            $total = count($this->messages);

            return Http::response([
                'schema' => [
                    ['column_type' => 'grouping', 'field' => 'timestamp'],
                    ['column_type' => 'metric', 'name' => 'count'],
                ],
                'datarows' => $total > 0
                    ? [
                        [gmdate('Y-m-d\TH:i:s.000\Z', time() - 1800), (int) floor($total / 2)],
                        [gmdate('Y-m-d\TH:i:s.000\Z', time() - 600), $total - (int) floor($total / 2)],
                    ]
                    : [],
                'metadata' => [
                    'effective_timerange' => [
                        'from' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 3600),
                        'to' => gmdate('Y-m-d\TH:i:s.000\Z'),
                    ],
                ],
            ], 200);
        }

        // Source (or custom source field) aggregation — strictly honors Values.DEFAULT_LIMIT = 15 when limit omitted!
        $map = str_contains($query, 'level:<=3') ? $this->errorSources : $this->sources;
        $rows = [];
        foreach ($map as $src => $cnt) {
            if ($query !== '*' && ! str_contains($query, 'level:<=3')) {
                if (! str_contains($query, $src)) {
                    continue;
                }
            }
            $rows[] = [$src, $cnt];
        }
        $rows = array_slice($rows, 0, $groupLimit);

        return Http::response([
            'schema' => [
                ['column_type' => 'grouping', 'field' => $field],
                ['column_type' => 'metric', 'name' => 'count'],
            ],
            'datarows' => $rows,
            'metadata' => [
                'effective_timerange' => [
                    'from' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 3600),
                    'to' => gmdate('Y-m-d\TH:i:s.000\Z'),
                ],
            ],
        ], 200);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $allowed
     */
    private function checkAllowedKeys(array $data, array $allowed, string $context): ?string
    {
        foreach (array_keys($data) as $key) {
            if (! in_array($key, $allowed, true)) {
                return "Unknown field '{$key}' in {$context}";
            }
        }

        return null;
    }

    private function violation(string $message, int $status): PromiseInterface
    {
        if ($this->enforceStrict) {
            $this->violations[] = $message;
        }

        return Http::response(['message' => $message], $status);
    }
}
