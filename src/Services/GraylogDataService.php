<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * High-level orchestration for the Device Graylog Tab, Fleet Overview,
 * Silent-Logger Audit, Deep Links, and CSV/JSON exports.
 */
final class GraylogDataService
{
    public const LIVE_GLOBAL_LIMIT = 2000;
    public const BATCH_CANDIDATE_CHUNK = 120;
    public const LIVE_SUPPLEMENT_MAX_CANDIDATES = 1200;
    public const MAX_SEARCH_OFFSET = 10000;
    public const MAX_WINDOW_SECONDS = 2592000; // 30 days

    public const AUDIT_ACTIVE = 'active';
    public const AUDIT_SILENT = 'silent';
    public const AUDIT_GRAYLOG_UNAVAILABLE = 'graylog_unavailable';
    public const AUDIT_INCOMPLETE_RESULTS = 'incomplete_results';
    public const AUDIT_MAPPING_MISSING = 'mapping_missing';
    public const AUDIT_PERMISSION_DENIED = 'permission_denied';
    public const AUDIT_UNKNOWN = 'unknown';

    public function __construct(private readonly ?GraylogClient $client = null)
    {
    }

    private function api(?Device $device = null): GraylogClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        if ($device !== null && class_exists(ServerRegistry::class)) {
            return ServerRegistry::clientForDevice($device);
        }

        return new GraylogClient();
    }

    /**
     * Initial view payload for the native LibreNMS Device `Graylog` tab.
     *
     * @return array<string, mixed>
     */
    public function deviceTabPayload(Device $device, Request $request): array
    {
        $settings = SettingsStore::all();
        $api = $this->api($device);
        $matchInfo = DeviceMatcher::matchDevice($device);
        $candidates = $matchInfo['candidates'];
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);
        $defaultStreams = self::parseStreamList((string) ($settings['default_streams'] ?? ''));
        $canViewGlobal = self::canViewGlobalFleet($request->user());

        $streams = [];
        $streamsError = null;
        if ($api->isConfigured() && ($canViewGlobal || $defaultStreams !== [])) {
            $cacheTtl = (int) ($settings['cache_ttl'] ?? 30);
            $fp = self::cacheFingerprint($api->baseUrl(), $defaultStreams, $sourceField);
            $streamResult = $cacheTtl > 0
                ? CacheManager::remember("{$fp}:streams", $cacheTtl, static fn (): array => $api->listStreams())
                : $api->listStreams();
            $allStreams = $streamResult['streams'] ?? [];
            // Never expose global stream names outside default_streams to restricted users.
            if (! $canViewGlobal && $defaultStreams !== []) {
                $allowedSet = array_flip($defaultStreams);
                $streams = array_values(array_filter(
                    $allStreams,
                    static fn (array $st): bool => isset($allowedSet[(string) ($st['id'] ?? '')])
                ));
            } else {
                $streams = $allStreams;
            }
            $streamsError = $streamResult['error'] ?? null;
        }

        $defaultRange = (int) $request->query('range', (int) ($settings['default_range'] ?? 3600));
        $defaultLimit = (int) ($settings['default_limit'] ?? 50);

        $devicePorts = [];
        if (class_exists(DB::class)) {
            try {
                $pRows = DB::table('ports')
                    ->where('device_id', $device->device_id)
                    ->where('deleted', 0)
                    ->orderBy('ifIndex')
                    ->limit(300)
                    ->select(['port_id', 'ifName', 'ifDescr', 'ifAlias', 'ifOperStatus'])
                    ->get();
                foreach ($pRows as $pr) {
                    $name = trim((string) ($pr->ifName ?: $pr->ifDescr));
                    if ($name !== '') {
                        $devicePorts[] = [
                            'port_id' => (int) $pr->port_id,
                            'name' => $name,
                            'alias' => trim((string) ($pr->ifAlias ?? '')),
                            'oper' => (string) ($pr->ifOperStatus ?? ''),
                        ];
                    }
                }
            } catch (Throwable) {
                // Ignore if ports table unavailable
            }
        }

        return [
            'device' => $device,
            'configured' => $api->isConfigured(),
            'accessMode' => (string) ($settings['access_mode'] ?? SettingsStore::MODE_READ_ONLY),
            'isReadWrite' => $api->isReadWrite(),
            'isAdmin' => class_exists(PluginAuthorizer::class) && PluginAuthorizer::isAdmin($request->user()),
            'hasLocalLlm' => trim((string) SettingsStore::cfg('graylog_plugin.ai_url', '')) !== '',
            'candidates' => $candidates,
            'matchMeta' => $matchInfo,
            'deviceClause' => $deviceClause,
            'sourceField' => $sourceField,
            'streams' => $streams,
            'streamsError' => $streamsError,
            'devicePorts' => $devicePorts,
            'neighbors' => $this->deviceNeighbors($device, $request->user()),
            'pluginLinks' => class_exists(PluginBridge::class) ? PluginBridge::deviceLinks($device) : [],
            'selectedPortId' => (int) $request->query('port_id', 0),
            'initialQuery' => trim((string) $request->query('q', '')),
            'initialFrom' => trim((string) $request->query('from', '')),
            'initialTo' => trim((string) $request->query('to', '')),
            'initialLevel' => trim((string) $request->query('level', '')),
            'initialStream' => trim((string) $request->query('stream', '')),
            'initialView' => in_array((string) $request->query('view', 'raw'), ['raw', 'grouped', 'timeline'], true) ? (string) $request->query('view', 'raw') : 'raw',
            'defaultRange' => max(300, min(2592000, $defaultRange)),
            'defaultLimit' => max(10, min(250, $defaultLimit)),
            'defaultStreams' => self::parseStreamList((string) ($settings['default_streams'] ?? '')),
            'quickFilters' => DeviceMatcher::quickFiltersForOs(
                $device->os ?? null,
                (array) ($settings['custom_filters'] ?? []),
                (bool) ($settings['show_builtin_filters'] ?? true)
            ),
            'publicUrl' => $this->publicBaseUrl(),
        ];
    }

    /**
     * Execute a device-scoped Graylog 7 search + severity histogram.
     *
     * @return array<string, mixed>
     */
    public function searchForDevice(Device $device, Request $request): array
    {
        $api = $this->api($device);
        if (! $api->isConfigured()) {
            return [
                'ok' => false,
                'error' => 'Graylog 7 plugin is not configured yet. Configure it under Plugins → Graylog → Settings.',
                'rows' => [],
                'total' => 0,
                'histogram' => [],
                'query' => '',
                'deep_link' => '',
            ];
        }

        $settings = SettingsStore::all();
        $matchInfo = DeviceMatcher::matchDevice($device);
        $candidates = $matchInfo['candidates'];
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);

        // Fail closed: an unresolved device must never execute an unrestricted Graylog query.
        if ($candidates === [] || trim($deviceClause) === '') {
            return [
                'ok' => false,
                'error' => 'No unambiguous Graylog source identifiers could be resolved for this device. Add an explicit device_map entry in Settings.',
                'rows' => [],
                'total' => 0,
                'histogram' => [],
                'subsystems' => [],
                'severity_totals' => ['error' => 0, 'warning' => 0, 'info' => 0, 'total' => 0],
                'query' => '',
                'deep_link' => '',
            ];
        }

        $userQuery = trim((string) $request->query('q', ''));
        $validatedQuery = DeviceMatcher::validateUserQuery($userQuery);
        if (! $validatedQuery['ok']) {
            return [
                'ok' => false,
                'error' => (string) ($validatedQuery['error'] ?? 'Invalid search query.'),
                'rows' => [],
                'total' => 0,
                'histogram' => [],
                'subsystems' => [],
                'severity_totals' => ['error' => 0, 'warning' => 0, 'info' => 0, 'total' => 0],
                'query' => '',
                'deep_link' => '',
            ];
        }

        $levelRaw = $request->query('level', '');
        $maxLevel = ($levelRaw !== '' && is_numeric($levelRaw)) ? max(0, min(7, (int) $levelRaw)) : null;

        // Optional Port-Level filter (strictly verified to belong to this device).
        $extraQueryParts = [];
        if ($validatedQuery['query'] !== '') {
            $extraQueryParts[] = '('.$validatedQuery['query'].')';
        }
        $portId = (int) $request->query('port_id', 0);
        if ($portId > 0 && class_exists(DB::class)) {
            try {
                $portRow = DB::table('ports')
                    ->where('port_id', $portId)
                    ->where('device_id', $device->device_id)
                    ->select(['ifName', 'ifDescr'])
                    ->first();
                if ($portRow !== null) {
                    $portClause = EventNormalizer::buildPortLuceneClause(
                        (string) ($portRow->ifName ?? ''),
                        (string) ($portRow->ifDescr ?? '')
                    );
                    if ($portClause !== '') {
                        $extraQueryParts[] = $portClause;
                    }
                }
            } catch (Throwable) {
                // Ignore if ports query fails
            }
        }

        $effectiveUserQuery = implode(' AND ', $extraQueryParts);
        $composedQuery = DeviceMatcher::composeQuery($deviceClause, $effectiveUserQuery, $maxLevel);
        if ($composedQuery === '') {
            return [
                'ok' => false,
                'error' => 'Refused to execute an unscoped Graylog query.',
                'rows' => [],
                'total' => 0,
                'histogram' => [],
                'subsystems' => [],
                'severity_totals' => ['error' => 0, 'warning' => 0, 'info' => 0, 'total' => 0],
                'query' => '',
                'deep_link' => '',
            ];
        }

        $fromIso = trim((string) $request->query('from', ''));
        $toIso = trim((string) $request->query('to', ''));
        $range = max(300, min(self::MAX_WINDOW_SECONDS, (int) $request->query('range', (int) ($settings['default_range'] ?? 3600))));

        if ($fromIso !== '' || $toIso !== '') {
            $absCheck = self::validateAbsoluteTimerange($fromIso, $toIso, self::MAX_WINDOW_SECONDS);
            if (! $absCheck['ok']) {
                return [
                    'ok' => false,
                    'error' => (string) ($absCheck['error'] ?? 'Invalid absolute time range.'),
                    'rows' => [],
                    'total' => 0,
                    'histogram' => [],
                    'subsystems' => [],
                    'severity_totals' => ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0],
                    'query' => '',
                    'deep_link' => '',
                ];
            }
            $timerange = ['type' => 'absolute', 'from' => $absCheck['from'], 'to' => $absCheck['to']];
            $range = (int) $absCheck['duration'];
        } else {
            $timerange = ['type' => 'relative', 'from' => $range];
        }

        $limit = max(10, min(250, (int) $request->query('limit', (int) ($settings['default_limit'] ?? 50))));
        $maxPage = max(1, (int) floor(self::MAX_SEARCH_OFFSET / $limit) + 1);
        $page = max(1, min($maxPage, (int) $request->query('page', 1)));
        $offset = min(self::MAX_SEARCH_OFFSET, ($page - 1) * $limit);

        $streamParam = trim((string) $request->query('stream', ''));
        $defaultStreams = self::parseStreamList((string) ($settings['default_streams'] ?? ''));
        // Enforce default_streams boundary: when default_streams is configured, ?stream= cannot escape it.
        if ($streamParam !== '') {
            if ($defaultStreams !== [] && ! in_array($streamParam, $defaultStreams, true)) {
                return [
                    'ok' => false,
                    'error' => 'Requested stream is outside the configured allowed streams.',
                    'rows' => [],
                    'total' => 0,
                    'histogram' => [],
                    'subsystems' => [],
                    'severity_totals' => ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0],
                    'query' => '',
                    'deep_link' => '',
                ];
            }
            $streams = [$streamParam];
        } else {
            $streams = $defaultStreams;
        }

        $slot = class_exists(CacheManager::class)
            ? CacheManager::withConcurrencyLimit('interactive', static function () use ($api, $composedQuery, $timerange, $limit, $offset, $streams, $range): array {
                $result = $api->searchMessages($composedQuery, $timerange, $limit, $offset, $streams);
                $tsAgg = null;
                $lvlAgg = null;
                if ($result['error'] === null) {
                    $tsAgg = ($timerange['type'] ?? '') === 'absolute'
                        ? $api->aggregatePost($composedQuery, $timerange, ['timestamp', 'level'], ['count'], $streams, 2000)
                        : $api->aggregate($composedQuery, $range, ['timestamp', 'level'], ['count'], $streams, 2000);
                    if ($tsAgg['error'] !== null) {
                        $lvlAgg = ($timerange['type'] ?? '') === 'absolute'
                            ? $api->aggregatePost($composedQuery, $timerange, ['level'], ['count'], $streams, 20)
                            : $api->aggregate($composedQuery, $range, ['level'], ['count'], $streams, 20);
                    }
                }

                return ['result' => $result, 'tsAgg' => $tsAgg, 'lvlAgg' => $lvlAgg];
            }, 25)
            : ['acquired' => true, 'result' => null];

        if (! $slot['acquired']) {
            return [
                'ok' => false,
                'error' => 'Graylog interactive query concurrency limit reached. Please retry in a few seconds.',
                'rows' => [],
                'total' => 0,
                'histogram' => [],
                'subsystems' => [],
                'severity_totals' => ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0],
                'query' => $composedQuery,
                'deep_link' => '',
            ];
        }

        if (is_array($slot['result'])) {
            $result = $slot['result']['result'];
            $tsAgg = $slot['result']['tsAgg'];
            $lvlAgg = $slot['result']['lvlAgg'];
        } else {
            $result = $api->searchMessages($composedQuery, $timerange, $limit, $offset, $streams);
            $tsAgg = null;
            $lvlAgg = null;
        }

        $subsystems = self::summarizeSubsystems($result['rows']);

        // Build full-window server-side histogram + severity totals independent of pagination.
        $histogram = [];
        $severityTotals = null;
        $histogramSource = 'server';

        if ($result['error'] === null) {
            if ($tsAgg === null) {
                $tsAgg = ($timerange['type'] ?? '') === 'absolute'
                    ? $api->aggregatePost($composedQuery, $timerange, ['timestamp', 'level'], ['count'], $streams, 2000)
                    : $api->aggregate($composedQuery, $range, ['timestamp', 'level'], ['count'], $streams, 2000);
            }

            if ($tsAgg['error'] === null) {
                $effRange = ! empty($tsAgg['effective_timerange'])
                    ? $tsAgg['effective_timerange']
                    : $result['effective_timerange'];
                $built = self::buildHistogramFromAggregate($tsAgg['rows'], $effRange, $range);
                $histogram = $built['buckets'];
                $severityTotals = $built['severity_totals'];
            } else {
                // Graceful fallback if server rejects 2-field timestamp+level aggregation.
                $histogramSource = 'page_fallback';
                $histogram = self::buildHistogramFromRows($result['rows'], $range);
                if ($lvlAgg === null) {
                    $lvlAgg = ($timerange['type'] ?? '') === 'absolute'
                        ? $api->aggregatePost($composedQuery, $timerange, ['level'], ['count'], $streams, 20)
                        : $api->aggregate($composedQuery, $range, ['level'], ['count'], $streams, 20);
                }
                if ($lvlAgg['error'] === null && ! empty($lvlAgg['rows'])) {
                    $severityTotals = self::summarizeSeverityAggregate($lvlAgg['rows']);
                }
            }
        }

        return [
            'ok' => $result['error'] === null,
            'error' => $result['error'],
            'rows' => $result['rows'],
            'total' => $severityTotals['total'] ?? $result['total'],
            'page' => $page,
            'limit' => $limit,
            'effective_timerange' => $result['effective_timerange'],
            'histogram' => $histogram,
            'histogram_source' => $histogramSource,
            'subsystems' => $subsystems,
            'severity_totals' => $severityTotals,
            'query' => $composedQuery,
            'deep_link' => self::buildDeepLink($this->publicBaseUrl(), $composedQuery, $timerange, $streams),
        ];
    }

    /**
     * Build the Fleet Overview payload (Top Noisy Devices, Silent-Logger Audit,
     * Shadow Sources, Streams, Inputs, and Recent Events), strictly scoped to
     * the viewer's authorized LibreNMS devices.
     *
     * @return array<string, mixed>
     */
    public function fleetOverview(?User $user, int $rangeSeconds = 3600, bool $refresh = false): array
    {
        $api = $this->api();
        $settings = SettingsStore::all();
        $range = max(300, min(604800, $rangeSeconds));

        $canViewGlobal = self::canViewGlobalFleet($user);

        $base = [
            'configured' => $api->isConfigured(),
            'accessMode' => (string) ($settings['access_mode'] ?? SettingsStore::MODE_READ_ONLY),
            'isReadWrite' => $api->isReadWrite(),
            'canViewGlobal' => $canViewGlobal,
            'range' => $range,
            'publicUrl' => $this->publicBaseUrl(),
            'topDevices' => [],
            'silentDevices' => [],
            'unknownDevices' => [],
            'shadowSources' => [],
            'locationCoverage' => [],
            'anomalies' => [],
            'compliance' => [
                'logging_normally' => 0,
                'reachable_not_logging' => 0,
                'unreachable' => 0,
                'mapping_unresolved' => 0,
                'other_unknown' => 0,
            ],
            'streams' => [],
            'inputs' => [],
            'events' => [],
            'auditStatus' => $user === null ? self::AUDIT_PERMISSION_DENIED : self::AUDIT_UNKNOWN,
            'inventoryMeta' => [
                'mode' => 'live',
                'synced_at_iso' => null,
                'age_seconds' => null,
                'truncated' => false,
                'sources_indexed' => 0,
            ],
            'totals' => [
                'authorized_devices' => 0,
                'active_logging_devices' => 0,
                'silent_devices' => 0,
                'unknown_devices' => 0,
                'shadow_sources' => 0,
                'total_messages' => 0,
                'total_errors' => 0,
            ],
            'errors' => [],
        ];

        if (! $api->isConfigured() || $user === null) {
            return $base;
        }

        $cacheTtl = $refresh ? 0 : (int) ($settings['cache_ttl'] ?? 30);
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $streamsFilter = self::parseStreamList((string) ($settings['default_streams'] ?? ''));
        $fp = self::cacheFingerprint($api->baseUrl(), $streamsFilter, $sourceField);

        $fetch = static function (string $key, callable $fn) use ($cacheTtl, $fp): mixed {
            return CacheManager::remember("{$fp}:{$key}", $cacheTtl, $fn);
        };

        // Load authorized LibreNMS devices and resolve canonical source candidates (including discovered IPv4/IPv6 + duplicate alias suppression).
        $devices = $this->authorizedDevices($user);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);

        $bulkMatches = DeviceMatcher::matchDevicesBulk($devices, $deviceMap, $matchAny);
        $deviceCandidates = [];
        $allAuthorizedCandidates = [];
        $authorizedCandidateKeys = [];

        foreach ($devices as $device) {
            $id = (int) $device->device_id;
            $candidates = $bulkMatches[$id]['candidates'] ?? [];
            $deviceCandidates[$id] = $candidates;

            foreach ($candidates as $cand) {
                $k = strtolower($cand);
                if (! isset($authorizedCandidateKeys[$k])) {
                    $authorizedCandidateKeys[$k] = true;
                    $allAuthorizedCandidates[] = $cand;
                }
            }
        }

        $sourceCounts = [];
        $errorCounts = [];
        $inventoryTruncated = false;
        $sourceCollectionFailed = false;
        $incompleteAudit = false;
        $inventoryMode = 'live';
        $syncedAtIso = null;
        $ageSeconds = null;

        $cachedInventory = ! $refresh ? SourceInventoryStore::read($range) : null;
        if (
            is_array($cachedInventory)
            && ((string) ($cachedInventory['source_field'] ?? 'source')) === $sourceField
        ) {
            $sourceCounts = is_array($cachedInventory['sources'] ?? null) ? $cachedInventory['sources'] : [];
            $errorCounts = is_array($cachedInventory['errors'] ?? null) ? $cachedInventory['errors'] : [];
            $inventoryTruncated = ! empty($cachedInventory['truncated']);
            $inventoryMode = 'cached';
            $syncedAtIso = isset($cachedInventory['synced_at_iso']) ? (string) $cachedInventory['synced_at_iso'] : null;
            $ageSeconds = isset($cachedInventory['age_seconds']) ? (int) $cachedInventory['age_seconds'] : 0;
        } elseif (! $canViewGlobal) {
            // Restricted users never run global '*' source aggregation; query only their authorized device candidates in batches.
            $userId = (int) ($user->user_id ?? $user->getKey() ?? 0);
            $batchInput = $allAuthorizedCandidates;
            if (count($batchInput) > self::LIVE_SUPPLEMENT_MAX_CANDIDATES) {
                $batchInput = array_slice($batchInput, 0, self::LIVE_SUPPLEMENT_MAX_CANDIDATES);
                $inventoryTruncated = true;
                $incompleteAudit = true;
            }
            $batched = $fetch(
                "graylog_plugin:agg:user:{$userId}:{$range}:{$sourceField}:".($matchAny ? '1' : '0'),
                fn (): array => $this->aggregateCandidatesInBatches($batchInput, $range, $sourceField, $streamsFilter, self::BATCH_CANDIDATE_CHUNK, $matchAny)
            );
            $sourceCounts = $batched['sources'] ?? [];
            $errorCounts = $batched['errors'] ?? [];
            if (! empty($batched['api_errors'])) {
                $sourceCollectionFailed = true;
                foreach ($batched['api_errors'] as $apiErr) {
                    $base['errors'][] = $apiErr;
                }
            }
        } else {
            // Admin / global-read live query: fetch top LIVE_GLOBAL_LIMIT sources, then supplement unmatched known devices if capped.
            $sourcesAgg = $fetch(
                "graylog_plugin:agg:sources:{$range}:{$sourceField}:".self::LIVE_GLOBAL_LIMIT,
                static fn (): array => $api->aggregate('*', $range, [$sourceField], ['count'], $streamsFilter, self::LIVE_GLOBAL_LIMIT)
            );
            $errorsAgg = $fetch(
                "graylog_plugin:agg:errors:{$range}:{$sourceField}:".self::LIVE_GLOBAL_LIMIT,
                static fn (): array => $api->aggregate('level:<=3', $range, [$sourceField], ['count'], $streamsFilter, self::LIVE_GLOBAL_LIMIT)
            );

            if (! empty($sourcesAgg['error'])) {
                $sourceCollectionFailed = true;
                $base['errors'][] = 'Sources: '.$sourcesAgg['error'];
            }
            if (! empty($errorsAgg['error'])) {
                $base['errors'][] = 'Errors: '.$errorsAgg['error'];
            }

            foreach ($sourcesAgg['rows'] ?? [] as $row) {
                $src = trim((string) ($row[$sourceField] ?? ''));
                if ($src !== '') {
                    self::mergeSourceCount($sourceCounts, $src, (int) ($row['count'] ?? 0));
                }
            }

            foreach ($errorsAgg['rows'] ?? [] as $row) {
                $src = trim((string) ($row[$sourceField] ?? ''));
                if ($src !== '') {
                    self::mergeErrorCount($errorCounts, $src, (int) ($row['count'] ?? 0));
                }
            }

            if (! $sourceCollectionFailed && count($sourcesAgg['rows'] ?? []) >= self::LIVE_GLOBAL_LIMIT) {
                $inventoryTruncated = true;
                $incompleteAudit = true;
            }

            // Supplement unmatched known devices (on sourceField if truncated, and on gl2_remote_ip when match_any_address is enabled).
            if (! $sourceCollectionFailed) {
                $missingCandidates = [];
                $missingIpCandidates = [];
                foreach ($devices as $device) {
                    $cands = $deviceCandidates[(int) $device->device_id] ?? [];
                    $matched = false;
                    foreach ($cands as $c) {
                        if (isset($sourceCounts[strtolower($c)])) {
                            $matched = true;
                            break;
                        }
                    }
                    if (! $matched) {
                        foreach ($cands as $c) {
                            if ($inventoryTruncated) {
                                $missingCandidates[] = $c;
                            }
                            if ($matchAny && $sourceField !== 'gl2_remote_ip' && filter_var($c, FILTER_VALIDATE_IP) !== false) {
                                $missingIpCandidates[] = $c;
                            }
                        }
                    }
                }

                if ($inventoryTruncated && $missingCandidates !== [] && count($missingCandidates) <= self::LIVE_SUPPLEMENT_MAX_CANDIDATES) {
                    $supp = $this->aggregateCandidatesInBatches($missingCandidates, $range, $sourceField, $streamsFilter, self::BATCH_CANDIDATE_CHUNK, $matchAny);
                    foreach ($supp['sources'] as $k => $info) {
                        $sourceCounts[$k] = $info;
                    }
                    foreach ($supp['errors'] as $k => $cnt) {
                        $errorCounts[$k] = $cnt;
                    }
                    if (! empty($supp['api_errors'])) {
                        $sourceCollectionFailed = true;
                        foreach ($supp['api_errors'] as $apiErr) {
                            $base['errors'][] = $apiErr;
                        }
                    } else {
                        // All known devices were exhaustively checked in batches.
                        $incompleteAudit = false;
                    }
                } elseif (! $inventoryTruncated && $missingIpCandidates !== [] && count($missingIpCandidates) <= self::LIVE_SUPPLEMENT_MAX_CANDIDATES) {
                    $suppIp = $this->aggregateCandidatesInBatches($missingIpCandidates, $range, 'gl2_remote_ip', $streamsFilter, self::BATCH_CANDIDATE_CHUNK, false);
                    foreach ($suppIp['sources'] as $k => $info) {
                        if (! isset($sourceCounts[$k])) {
                            $sourceCounts[$k] = $info;
                        }
                    }
                    foreach ($suppIp['errors'] as $k => $cnt) {
                        if (! isset($errorCounts[$k])) {
                            $errorCounts[$k] = $cnt;
                        }
                    }
                    if (! empty($suppIp['api_errors'])) {
                        $sourceCollectionFailed = true;
                        foreach ($suppIp['api_errors'] as $apiErr) {
                            $base['errors'][] = $apiErr;
                        }
                    }
                }
            }
        }

        $eventsRes = $fetch("graylog_plugin:events:{$range}", static fn (): array => $api->searchEvents($range, 20));
        $streamsRes = $canViewGlobal ? $fetch('graylog_plugin:streams', static fn (): array => $api->listStreams()) : ['streams' => [], 'error' => null];
        $inputsRes = $canViewGlobal ? $fetch('graylog_plugin:inputs', static fn (): array => $api->listInputs()) : ['inputs' => [], 'error' => null];

        foreach (['streams' => $streamsRes, 'inputs' => $inputsRes, 'events' => $eventsRes] as $label => $res) {
            if (! empty($res['error'])) {
                $base['errors'][] = ucfirst($label).': '.$res['error'];
            }
        }

        $base['streams'] = $canViewGlobal ? ($streamsRes['streams'] ?? []) : [];
        $base['inputs'] = $canViewGlobal ? ($inputsRes['inputs'] ?? []) : [];

        $matchedSourceKeys = [];
        $topDevices = [];
        $silentDevices = [];
        $unknownDevices = [];
        $totalMessages = 0;
        $totalErrors = 0;

        foreach ($devices as $device) {
            $id = (int) $device->device_id;
            $matchMeta = $bulkMatches[$id] ?? ['candidates' => [], 'suppressed_aliases' => [], 'method' => 'none', 'confidence' => 'none'];
            $candidates = $matchMeta['candidates'];

            $devMessages = 0;
            $devErrors = 0;
            $matchedSources = [];

            foreach ($candidates as $cand) {
                $k = strtolower($cand);
                if (isset($sourceCounts[$k])) {
                    $devMessages += (int) ($sourceCounts[$k]['count'] ?? 0);
                    $devErrors += (int) ($errorCounts[$k] ?? 0);
                    $matchedSources[] = (string) ($sourceCounts[$k]['source'] ?? $cand);
                    $matchedSourceKeys[$k] = true;
                }
            }

            $classification = self::classifyDeviceAuditState($devMessages, $candidates, $sourceCollectionFailed, $incompleteAudit);

            if ($classification['state'] === self::AUDIT_ACTIVE) {
                $totalMessages += $devMessages;
                $totalErrors += $devErrors;
                $topDevices[] = [
                    'device' => $device,
                    'messages' => $devMessages,
                    'errors' => $devErrors,
                    'matched_sources' => array_values(array_unique($matchedSources)),
                    'match_method' => $matchMeta['method'],
                    'match_confidence' => $matchMeta['confidence'],
                    'suppressed_aliases' => $matchMeta['suppressed_aliases'],
                    'audit_state' => $classification['state'],
                    'audit_label' => $classification['label'],
                ];
            } elseif ($classification['state'] === self::AUDIT_SILENT) {
                $silentDevices[] = [
                    'device' => $device,
                    'candidates' => $candidates,
                    'reachable' => ((int) ($device->status ?? 0)) === 1,
                    'remediation' => EventNormalizer::syslogRemediationHint($device->os ?? null),
                    'match_method' => $matchMeta['method'],
                    'match_confidence' => $matchMeta['confidence'],
                    'suppressed_aliases' => $matchMeta['suppressed_aliases'],
                    'audit_state' => $classification['state'],
                    'audit_label' => $classification['label'],
                ];
            } else {
                $unknownDevices[] = [
                    'device' => $device,
                    'candidates' => $candidates,
                    'match_method' => $matchMeta['method'],
                    'match_confidence' => $matchMeta['confidence'],
                    'suppressed_aliases' => $matchMeta['suppressed_aliases'],
                    'audit_state' => $classification['state'],
                    'audit_label' => $classification['label'],
                ];
            }
        }

        usort($topDevices, static fn (array $a, array $b): int => $b['messages'] <=> $a['messages']);

        // Shadow sources are global-only (do not leak unauthorized hostnames/IPs to restricted users).
        $shadowSources = [];
        if ($canViewGlobal) {
            foreach ($sourceCounts as $k => $info) {
                if (! isset($matchedSourceKeys[$k])) {
                    $shadowSources[] = [
                        'source' => (string) ($info['source'] ?? $k),
                        'messages' => (int) ($info['count'] ?? 0),
                        'errors' => (int) ($errorCounts[$k] ?? 0),
                    ];
                }
            }
            usort($shadowSources, static fn (array $a, array $b): int => $b['messages'] <=> $a['messages']);
        }

        // Scope Graylog events to authorized devices for restricted users.
        $rawEvents = $eventsRes['events'] ?? [];
        if ($canViewGlobal) {
            $base['events'] = $rawEvents;
        } else {
            $base['events'] = array_values(array_filter($rawEvents, static function (mixed $evWrap) use ($authorizedCandidateKeys): bool {
                if (! is_array($evWrap)) {
                    return false;
                }
                $ev = is_array($evWrap['event'] ?? null) ? $evWrap['event'] : $evWrap;
                $src = strtolower(trim((string) ($ev['source'] ?? '')));

                return $src !== '' && isset($authorizedCandidateKeys[$src]);
            }));
        }

        // Compute Logging Compliance breakdown & Location Logging Coverage (Section 4).
        $reachableNotLogging = 0;
        $unreachableSilent = 0;
        foreach ($silentDevices as $sItem) {
            if (! empty($sItem['reachable'])) {
                $reachableNotLogging++;
            } else {
                $unreachableSilent++;
            }
        }
        $mappingUnresolved = 0;
        $otherUnknown = 0;
        foreach ($unknownDevices as $uItem) {
            if (($uItem['audit_state'] ?? '') === self::AUDIT_MAPPING_MISSING) {
                $mappingUnresolved++;
            } else {
                $otherUnknown++;
            }
        }

        // Location coverage breakdown
        $locNames = [];
        $locIds = array_values(array_unique(array_filter(array_map(
            static fn (Device $d): int => (int) ($d->location_id ?? 0),
            $devices
        ), static fn (int $id): bool => $id > 0)));
        if ($locIds !== [] && class_exists(DB::class)) {
            try {
                foreach (DB::table('locations')->whereIn('id', $locIds)->select(['id', 'location'])->get() as $lr) {
                    $locNames[(int) $lr->id] = (string) $lr->location;
                }
            } catch (Throwable) {
                // Ignore if locations table unavailable
            }
        }
        $activeDeviceIds = [];
        foreach ($topDevices as $td) {
            $activeDeviceIds[(int) $td['device']->device_id] = true;
        }
        $locStats = [];
        foreach ($devices as $d) {
            $lid = (int) ($d->location_id ?? 0);
            $lname = $lid > 0 ? ($locNames[$lid] ?? "Location #{$lid}") : 'Unassigned';
            if (! isset($locStats[$lname])) {
                $locStats[$lname] = ['location' => $lname, 'total' => 0, 'logging' => 0, 'reachable_silent' => 0];
            }
            $locStats[$lname]['total']++;
            if (isset($activeDeviceIds[(int) $d->device_id])) {
                $locStats[$lname]['logging']++;
            } elseif (! $sourceCollectionFailed && ! $incompleteAudit && ((int) ($d->status ?? 0)) === 1) {
                $locStats[$lname]['reachable_silent']++;
            }
        }
        $locationCoverage = [];
        foreach ($locStats as $ls) {
            $ls['coverage_pct'] = $ls['total'] > 0 ? (int) round(($ls['logging'] / $ls['total']) * 100) : 0;
            $locationCoverage[] = $ls;
        }
        usort($locationCoverage, static fn (array $a, array $b): int => $a['coverage_pct'] <=> $b['coverage_pct'] ?: $b['total'] <=> $a['total']);

        // Statistical log-pattern anomaly detection across recent warnings/errors (Section 3.5).
        $anomalies = [];
        if (! $sourceCollectionFailed && class_exists(PatternAnalyzer::class)) {
            $anomQuery = $canViewGlobal
                ? 'level:<=4'
                : DeviceMatcher::composeQuery(
                    DeviceMatcher::buildDeviceQuery(array_slice($allAuthorizedCandidates, 0, 100), $sourceField, $matchAny),
                    '',
                    4
                );
            if ($anomQuery !== '') {
                $anomKey = $canViewGlobal
                    ? "anom:global:{$range}"
                    : 'anom:user:'.((int) ($user->user_id ?? $user->getKey() ?? 0)).":{$range}";
                $anomRes = $fetch($anomKey, static fn (): array => $api->searchMessages($anomQuery, ['type' => 'relative', 'from' => $range], 150, 0, $streamsFilter));
                if (empty($anomRes['error']) && ! empty($anomRes['rows'])) {
                    // Always redact sensitive credentials/tokens before pattern fingerprinting or MCP exposure.
                    $safeAnomRows = class_exists(AiEvidenceService::class)
                        ? AiEvidenceService::sanitizeRowsForEvidence($anomRes['rows'], 150)
                        : $anomRes['rows'];
                    $anomalies = PatternAnalyzer::analyze($safeAnomRows, PatternAnalyzer::loadBaseline());
                }
            }
        }

        $base['auditStatus'] = match (true) {
            $sourceCollectionFailed => self::AUDIT_GRAYLOG_UNAVAILABLE,
            $incompleteAudit => self::AUDIT_INCOMPLETE_RESULTS,
            default => 'ok',
        };
        $base['inventoryMeta'] = [
            'mode' => $inventoryMode,
            'synced_at_iso' => $syncedAtIso,
            'age_seconds' => $ageSeconds,
            'truncated' => $inventoryTruncated,
            'sources_indexed' => count($sourceCounts),
        ];
        $base['topDevices'] = $topDevices;
        $base['silentDevices'] = $silentDevices;
        $base['unknownDevices'] = $unknownDevices;
        $base['shadowSources'] = $shadowSources;
        $base['locationCoverage'] = array_slice($locationCoverage, 0, 20);
        $base['anomalies'] = $anomalies;
        $base['compliance'] = [
            'logging_normally' => count($topDevices),
            'reachable_not_logging' => $reachableNotLogging,
            'unreachable' => $unreachableSilent,
            'mapping_unresolved' => $mappingUnresolved,
            'other_unknown' => $otherUnknown,
        ];
        $base['totals'] = [
            'authorized_devices' => count($devices),
            'active_logging_devices' => count($topDevices),
            'silent_devices' => count($silentDevices),
            'unknown_devices' => count($unknownDevices),
            'shadow_sources' => count($shadowSources),
            'total_messages' => $totalMessages,
            'total_errors' => $totalErrors,
        ];

        return $base;
    }

    /**
     * Classify a device's logging audit state without ever falsely marking it silent
     * when Graylog collection failed, results were incomplete, or device mapping is missing.
     *
     * @param array<int, string> $candidates
     * @return array{state: string, label: string}
     */
    public static function classifyDeviceAuditState(
        int $messages,
        array $candidates,
        bool $sourceCollectionFailed = false,
        bool $incompleteResults = false
    ): array {
        if ($messages > 0) {
            return ['state' => self::AUDIT_ACTIVE, 'label' => 'Logging'];
        }
        if ($sourceCollectionFailed) {
            return ['state' => self::AUDIT_GRAYLOG_UNAVAILABLE, 'label' => 'Graylog unavailable'];
        }
        if ($candidates === []) {
            return ['state' => self::AUDIT_MAPPING_MISSING, 'label' => 'Device mapping missing'];
        }
        if ($incompleteResults) {
            return ['state' => self::AUDIT_INCOMPLETE_RESULTS, 'label' => 'Incomplete search results'];
        }

        return ['state' => self::AUDIT_SILENT, 'label' => 'No logs received'];
    }

    /**
     * Deduplicate (case-insensitively) and chunk source candidates into batches
     * suitable for Graylog `source:(...)` aggregation queries.
     *
     * @param array<int, string> $candidates
     * @return array<int, array<int, string>>
     */
    public static function chunkCandidates(array $candidates, int $chunkSize = self::BATCH_CANDIDATE_CHUNK): array
    {
        $size = max(1, $chunkSize);
        $seen = [];
        $unique = [];

        foreach ($candidates as $cand) {
            $clean = trim($cand);
            if ($clean === '') {
                continue;
            }
            $key = strtolower($clean);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $clean;
        }

        if ($unique === []) {
            return [];
        }

        return array_chunk($unique, $size);
    }

    /**
     * Query Graylog aggregate counts and error counts for a list of known device source
     * candidates in batches so large fleets are never truncated by top-N bucket caps.
     *
     * @param array<int, string> $candidates
     * @param array<int, string> $streamsFilter
     * @return array{sources: array<string, array{source: string, count: int}>, errors: array<string, int>, api_errors: array<int, string>}
     */
    public function aggregateCandidatesInBatches(
        array $candidates,
        int $range,
        string $sourceField,
        array $streamsFilter = [],
        int $chunkSize = self::BATCH_CANDIDATE_CHUNK,
        bool $includeRemoteIp = false
    ): array {
        $api = $this->api();
        $sources = [];
        $errors = [];
        $apiErrors = [];

        foreach (self::chunkCandidates($candidates, $chunkSize) as $chunk) {
            $clause = DeviceMatcher::buildDeviceQuery($chunk, $sourceField, false);
            if ($clause === '') {
                continue;
            }

            $limit = max(500, count($chunk) * 2);
            $agg = $api->aggregate($clause, $range, [$sourceField], ['count'], $streamsFilter, $limit);
            if (! empty($agg['error'])) {
                $apiErrors[] = 'Batched sources: '.$agg['error'];
            } else {
                foreach ($agg['rows'] ?? [] as $row) {
                    $src = trim((string) ($row[$sourceField] ?? ''));
                    if ($src !== '') {
                        self::mergeSourceCount($sources, $src, (int) ($row['count'] ?? 0));
                    }
                }
            }

            $errAgg = $api->aggregate('('.$clause.') AND level:<=3', $range, [$sourceField], ['count'], $streamsFilter, $limit);
            if (! empty($errAgg['error'])) {
                $apiErrors[] = 'Batched errors: '.$errAgg['error'];
            } else {
                foreach ($errAgg['rows'] ?? [] as $row) {
                    $src = trim((string) ($row[$sourceField] ?? ''));
                    if ($src !== '') {
                        self::mergeErrorCount($errors, $src, (int) ($row['count'] ?? 0));
                    }
                }
            }
        }

        // Also match gl2_remote_ip for IP candidates not already matched on $sourceField.
        if ($includeRemoteIp && $sourceField !== 'gl2_remote_ip') {
            $unmatchedIps = array_values(array_filter(
                $candidates,
                static fn (string $c): bool => filter_var($c, FILTER_VALIDATE_IP) !== false && ! isset($sources[strtolower($c)])
            ));
            if ($unmatchedIps !== []) {
                $ipRes = $this->aggregateCandidatesInBatches($unmatchedIps, $range, 'gl2_remote_ip', $streamsFilter, $chunkSize, false);
                foreach ($ipRes['sources'] as $k => $info) {
                    if (! isset($sources[$k])) {
                        $sources[$k] = $info;
                    }
                }
                foreach ($ipRes['errors'] as $k => $cnt) {
                    if (! isset($errors[$k])) {
                        $errors[$k] = $cnt;
                    }
                }
                foreach ($ipRes['api_errors'] as $err) {
                    $apiErrors[] = $err;
                }
            }
        }

        return [
            'sources' => $sources,
            'errors' => $errors,
            'api_errors' => array_values(array_unique($apiErrors)),
        ];
    }

    /**
     * Background sync job (called by `php artisan graylog:sync-inventory`) that populates
     * the local cached source inventory across all enabled LibreNMS devices + top global sources.
     *
     * @return array<string, mixed>
     */
    public function syncSourceInventory(int $rangeSeconds = 3600, int $globalLimit = 5000, ?string $storePath = null): array
    {
        $api = $this->api();
        if (! $api->isConfigured()) {
            return [
                'ok' => false,
                'error' => 'Graylog 7 plugin is not configured yet.',
            ];
        }

        $settings = SettingsStore::all();
        $range = max(300, min(604800, $rangeSeconds));
        $limit = max(500, min(10000, $globalLimit));
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $streamsFilter = self::parseStreamList((string) ($settings['default_streams'] ?? ''));
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);

        $errors = [];
        $sourceCounts = [];
        $errorCounts = [];

        $globalSources = $api->aggregate('*', $range, [$sourceField], ['count'], $streamsFilter, $limit);
        if (! empty($globalSources['error'])) {
            // Never overwrite a valid cached inventory with an empty snapshot during a Graylog outage.
            return [
                'ok' => false,
                'written' => false,
                'error' => 'Graylog unavailable during global source sync: '.$globalSources['error'],
                'errors' => ['Global sources: '.$globalSources['error']],
            ];
        }
        foreach ($globalSources['rows'] ?? [] as $row) {
            $src = trim((string) ($row[$sourceField] ?? ''));
            if ($src !== '') {
                self::mergeSourceCount($sourceCounts, $src, (int) ($row['count'] ?? 0));
            }
        }

        $globalErrors = $api->aggregate('level:<=3', $range, [$sourceField], ['count'], $streamsFilter, $limit);
        if (! empty($globalErrors['error'])) {
            $errors[] = 'Global errors: '.$globalErrors['error'];
        }
        foreach ($globalErrors['rows'] ?? [] as $row) {
            $src = trim((string) ($row[$sourceField] ?? ''));
            if ($src !== '') {
                self::mergeErrorCount($errorCounts, $src, (int) ($row['count'] ?? 0));
            }
        }

        $truncated = count($globalSources['rows'] ?? []) >= $limit;

        // Exhaustively check all enabled LibreNMS devices not yet matched in the global pass.
        $devices = [];
        if (class_exists(Device::class)) {
            $devices = Device::query()
                ->where('disabled', 0)
                ->select(['device_id', 'hostname', 'sysName', 'ip'])
                ->orderBy('hostname')
                ->get()
                ->all();
        }

        $ambiguousAliases = DeviceMatcher::detectAmbiguousAliases($devices);
        $bulkMatches = DeviceMatcher::matchDevicesBulk($devices, $deviceMap, $matchAny, $ambiguousAliases);

        $unmatchedCandidates = [];
        foreach ($devices as $device) {
            $cands = $bulkMatches[(int) $device->device_id]['candidates'] ?? [];

            $matched = false;
            foreach ($cands as $c) {
                if (isset($sourceCounts[strtolower($c)])) {
                    $matched = true;
                    break;
                }
            }

            if (! $matched) {
                foreach ($cands as $c) {
                    $unmatchedCandidates[] = $c;
                }
            }
        }

        if ($unmatchedCandidates !== []) {
            $batched = $this->aggregateCandidatesInBatches($unmatchedCandidates, $range, $sourceField, $streamsFilter, self::BATCH_CANDIDATE_CHUNK, $matchAny);
            foreach ($batched['sources'] as $k => $info) {
                $sourceCounts[$k] = $info;
            }
            foreach ($batched['errors'] as $k => $cnt) {
                $errorCounts[$k] = $cnt;
            }
            foreach ($batched['api_errors'] as $err) {
                $errors[] = $err;
            }
        }

        $written = SourceInventoryStore::write($range, $sourceField, $sourceCounts, $errorCounts, $truncated, $storePath);
        if (! $written) {
            $errors[] = 'Failed to write source inventory file to '.($storePath ?? SourceInventoryStore::defaultPath());
        }

        // Update rolling PatternAnalyzer baseline (redacted) so First-seen and +X% spikes work.
        if (class_exists(PatternAnalyzer::class)) {
            $sampleRes = $api->searchMessages('level:<=4', ['type' => 'relative', 'from' => $range], 150, 0, $streamsFilter);
            if (empty($sampleRes['error']) && ! empty($sampleRes['rows'])) {
                $safeSample = class_exists(AiEvidenceService::class)
                    ? AiEvidenceService::sanitizeRowsForEvidence($sampleRes['rows'], 150)
                    : $sampleRes['rows'];
                $prevBase = PatternAnalyzer::loadBaseline();
                $curCounts = [];
                foreach ($safeSample as $row) {
                    $tpl = PatternAnalyzer::fingerprint((string) ($row['message'] ?? ''));
                    if ($tpl === '') {
                        continue;
                    }
                    $h = PatternAnalyzer::hash($tpl);
                    $curCounts[$h] = ($curCounts[$h] ?? 0) + 1;
                }
                foreach ($curCounts as $h => $cnt) {
                    $prevBase[$h] = isset($prevBase[$h])
                        ? max(1, (int) round(($prevBase[$h] * 0.7) + ($cnt * 0.3)))
                        : $cnt;
                }
                PatternAnalyzer::saveBaseline($prevBase);
            }
        }

        return [
            'ok' => $written && $errors === [],
            'written' => $written,
            'range' => $range,
            'devices_total' => count($devices),
            'sources_indexed' => count($sourceCounts),
            'batched_candidates' => count($unmatchedCandidates),
            'truncated' => $truncated,
            'path' => $storePath ?? SourceInventoryStore::defaultPath(),
            'errors' => $errors,
        ];
    }

    /**
     * Build a deterministic cache key fingerprint covering the Graylog server URL,
     * configured default stream filters, and source field name.
     *
     * @param array<int, string> $streamsFilter
     */
    public static function cacheFingerprint(string $baseUrl, array $streamsFilter = [], string $sourceField = 'source'): string
    {
        $sortedStreams = array_values(array_unique(array_filter(array_map('trim', $streamsFilter), static fn (string $s): bool => $s !== '')));
        sort($sortedStreams);

        return substr(hash('sha256', GraylogClient::normalizeBaseUrl($baseUrl).'|'.implode(',', $sortedStreams).'|'.trim($sourceField)), 0, 12);
    }

    /**
     * Validate and bound an absolute time window (`from`..`to`), rejecting malformed dates,
     * inverted windows, or spans exceeding $maxDurationSeconds.
     *
     * @return array{ok: bool, from: string, to: string, duration: int, error: string|null}
     */
    public static function validateAbsoluteTimerange(string $fromIso, string $toIso, int $maxDurationSeconds = self::MAX_WINDOW_SECONDS): array
    {
        if (trim($fromIso) === '' || trim($toIso) === '') {
            return ['ok' => false, 'from' => '', 'to' => '', 'duration' => 0, 'error' => 'Both "from" and "to" timestamps are required for an absolute time range.'];
        }

        $fromTs = strtotime($fromIso);
        $toTs = strtotime($toIso);
        if ($fromTs === false || $toTs === false) {
            return ['ok' => false, 'from' => '', 'to' => '', 'duration' => 0, 'error' => 'Invalid ISO-8601 timestamp in absolute time range.'];
        }

        $duration = $toTs - $fromTs;
        if ($duration <= 0) {
            return ['ok' => false, 'from' => '', 'to' => '', 'duration' => 0, 'error' => 'Absolute time range "to" must be after "from".'];
        }

        if ($duration > $maxDurationSeconds) {
            return [
                'ok' => false,
                'from' => '',
                'to' => '',
                'duration' => $duration,
                'error' => sprintf('Absolute time range exceeds the maximum allowed window of %d days.', (int) floor($maxDurationSeconds / 86400)),
            ];
        }

        return [
            'ok' => true,
            'from' => gmdate('Y-m-d\TH:i:s.000\Z', $fromTs),
            'to' => gmdate('Y-m-d\TH:i:s.000\Z', $toTs),
            'duration' => $duration,
            'error' => null,
        ];
    }

    /**
     * Merge case-insensitive Graylog source counts instead of overwriting existing entries.
     *
     * @param array<string, array{source: string, count: int, variants?: array<int, string>}> $sourceCounts
     */
    public static function mergeSourceCount(array &$sourceCounts, string $src, int $count): void
    {
        $clean = trim($src);
        if ($clean === '') {
            return;
        }
        $k = strtolower($clean);
        if (! isset($sourceCounts[$k])) {
            $sourceCounts[$k] = ['source' => $clean, 'count' => max(0, $count)];

            return;
        }

        $sourceCounts[$k]['count'] = (int) ($sourceCounts[$k]['count'] ?? 0) + max(0, $count);
        if (($sourceCounts[$k]['source'] ?? '') !== $clean) {
            $variants = $sourceCounts[$k]['variants'] ?? [$sourceCounts[$k]['source']];
            if (! in_array($clean, $variants, true)) {
                $variants[] = $clean;
            }
            $sourceCounts[$k]['variants'] = $variants;
        }
    }

    /**
     * Merge case-insensitive Graylog error counts instead of overwriting existing entries.
     *
     * @param array<string, int> $errorCounts
     */
    public static function mergeErrorCount(array &$errorCounts, string $src, int $count): void
    {
        $clean = trim($src);
        if ($clean === '') {
            return;
        }
        $k = strtolower($clean);
        $errorCounts[$k] = (int) ($errorCounts[$k] ?? 0) + max(0, $count);
    }

    /**
     * Build a Graylog 7 web UI deep link preserving query, timerange, and stream.
     *
     * @param array<string, mixed> $timerange
     * @param array<int, string> $streams
     */
    public static function buildDeepLink(string $publicBaseUrl, string $query, array $timerange, array $streams = []): string
    {
        $base = GraylogClient::normalizeBaseUrl($publicBaseUrl);
        if ($base === '') {
            return '';
        }

        $params = [
            'q' => trim($query) !== '' ? trim($query) : '*',
        ];

        if (($timerange['type'] ?? '') === 'absolute' && ! empty($timerange['from']) && ! empty($timerange['to'])) {
            $params['rangetype'] = 'absolute';
            $params['from'] = (string) $timerange['from'];
            $params['to'] = (string) $timerange['to'];
        } else {
            $params['rangetype'] = 'relative';
            $params['relative'] = (string) ($timerange['from'] ?? 3600);
        }

        $cleanStreams = array_values(array_filter(array_map('trim', $streams), static fn (string $s): bool => $s !== ''));
        if ($cleanStreams !== []) {
            $params['streams'] = implode(',', $cleanStreams);
        }

        return $base.'/search?'.http_build_query($params);
    }

    /**
     * Build a full-window severity-stacked histogram (including empty time buckets for quiet periods)
     * and matching severity totals directly from Graylog's server-side `groups=[timestamp, level]`
     * aggregation. Independent of pagination.
     *
     * @param array<int, array<string, mixed>> $aggRows
     * @param array<string, mixed> $effectiveTimerange
     * @return array{
     *     buckets: array<int, array{bucket: string, error: int, warning: int, info: int, total: int}>,
     *     severity_totals: array{error: int, warning: int, info: int, total: int},
     *     bucket_seconds: int
     * }
     */
    public static function buildHistogramFromAggregate(
        array $aggRows,
        array $effectiveTimerange = [],
        int $rangeSeconds = 3600,
        ?int $nowTs = null
    ): array {
        $now = $nowTs ?? time();
        $fromTs = ! empty($effectiveTimerange['from']) ? strtotime((string) $effectiveTimerange['from']) : false;
        $toTs = ! empty($effectiveTimerange['to']) ? strtotime((string) $effectiveTimerange['to']) : false;

        if ($fromTs === false || $toTs === false || $toTs <= $fromTs) {
            $toTs = $now;
            $fromTs = $now - max(60, $rangeSeconds);
        }

        $windowSpan = max(60, $toTs - $fromTs);

        // Parse aggregate timestamps and detect Graylog's native bucket interval when present.
        $parsed = [];
        $uniqueTs = [];
        foreach ($aggRows as $row) {
            $rawTs = $row['timestamp'] ?? null;
            $ts = is_numeric($rawTs)
                ? (int) $rawTs
                : strtotime((string) $rawTs);
            if ($ts === false || $ts <= 0) {
                continue;
            }
            $cnt = max(0, (int) ($row['count'] ?? 0));
            $lvlRaw = $row['level'] ?? null;
            $lvl = (is_numeric($lvlRaw) && (int) $lvlRaw >= 0 && (int) $lvlRaw <= 7) ? (int) $lvlRaw : null;
            $parsed[] = ['ts' => $ts, 'level' => $lvl, 'count' => $cnt];
            $uniqueTs[$ts] = true;
        }

        $defaultBucket = match (true) {
            $windowSpan <= 900 => 60,
            $windowSpan <= 3600 => 120,
            $windowSpan <= 21600 => 600,
            $windowSpan <= 86400 => 1800,
            $windowSpan <= 604800 => 14400,
            default => 86400,
        };

        $bucketSeconds = $defaultBucket;
        if (count($uniqueTs) >= 2) {
            $sortedTs = array_keys($uniqueTs);
            sort($sortedTs);
            $minDelta = null;
            for ($i = 1, $n = count($sortedTs); $i < $n; $i++) {
                $delta = $sortedTs[$i] - $sortedTs[$i - 1];
                if ($delta > 0 && ($minDelta === null || $delta < $minDelta)) {
                    $minDelta = $delta;
                }
            }
            if ($minDelta !== null && $minDelta >= 60 && $minDelta <= $defaultBucket) {
                $estimatedBuckets = (int) ceil($windowSpan / $minDelta);
                if ($estimatedBuckets >= 2 && $estimatedBuckets <= 72) {
                    $bucketSeconds = $minDelta;
                }
            }
        }

        $dateFmt = match (true) {
            $bucketSeconds < 60 => 'H:i:s',
            $windowSpan > 86400 => 'm-d H:i',
            default => 'H:i',
        };

        // Pre-populate every bucket across the full selected window so quiet periods appear as 0.
        $startSlot = (int) (floor($fromTs / $bucketSeconds) * $bucketSeconds);
        $endSlot = (int) (floor($toTs / $bucketSeconds) * $bucketSeconds);

        $buckets = [];
        for ($slot = $startSlot; $slot <= $endSlot; $slot += $bucketSeconds) {
            $buckets[$slot] = [
                'bucket' => gmdate($dateFmt, $slot),
                'start_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot),
                'end_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot + $bucketSeconds),
                'error' => 0,
                'warning' => 0,
                'info' => 0,
                'unknown' => 0,
                'total' => 0,
            ];
        }

        $totals = ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0];

        foreach ($parsed as $item) {
            $slot = (int) (floor($item['ts'] / $bucketSeconds) * $bucketSeconds);
            if (! isset($buckets[$slot])) {
                $buckets[$slot] = [
                    'bucket' => gmdate($dateFmt, $slot),
                    'start_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot),
                    'end_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot + $bucketSeconds),
                    'error' => 0,
                    'warning' => 0,
                    'info' => 0,
                    'unknown' => 0,
                    'total' => 0,
                ];
            }

            $cnt = $item['count'];
            $lvl = $item['level'];
            if ($lvl === null) {
                $buckets[$slot]['unknown'] += $cnt;
                $totals['unknown'] += $cnt;
            } elseif ($lvl <= 3) {
                $buckets[$slot]['error'] += $cnt;
                $totals['error'] += $cnt;
            } elseif ($lvl === 4) {
                $buckets[$slot]['warning'] += $cnt;
                $totals['warning'] += $cnt;
            } else {
                $buckets[$slot]['info'] += $cnt;
                $totals['info'] += $cnt;
            }
            $buckets[$slot]['total'] += $cnt;
            $totals['total'] += $cnt;
        }

        ksort($buckets);

        return [
            'buckets' => array_values($buckets),
            'severity_totals' => $totals,
            'bucket_seconds' => $bucketSeconds,
        ];
    }

    /**
     * Bucket retrieved messages into a severity-stacked histogram (Emergency..Error, Warning, Info..Debug).
     * Fallback helper when server-side time-bucket aggregation is unavailable.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{bucket: string, error: int, warning: int, info: int, total: int}>
     */
    public static function buildHistogramFromRows(array $rows, int $rangeSeconds = 3600): array
    {
        if ($rows === []) {
            return [];
        }

        $timestamps = [];
        foreach ($rows as $idx => $row) {
            $ts = strtotime((string) ($row['timestamp'] ?? ''));
            if ($ts !== false) {
                $timestamps[$idx] = $ts;
            }
        }

        if ($timestamps === []) {
            return [];
        }

        $minTs = min($timestamps);
        $maxTs = max($timestamps);
        $span = max(1, $maxTs - $minTs);

        $bucketSeconds = match (true) {
            $span <= 60 => 5,
            $span <= 180 => 10,
            $span <= 600 => 30,
            $span <= 1800 => 60,
            $span <= 7200 => 300,
            $span <= 21600 => 900,
            $span <= 86400 => 3600,
            default => 21600,
        };

        $dateFmt = match (true) {
            $bucketSeconds < 60 => 'H:i:s',
            $span > 86400 => 'm-d H:i',
            default => 'H:i',
        };

        $buckets = [];
        foreach ($timestamps as $idx => $ts) {
            $row = $rows[$idx];
            $slot = (int) (floor($ts / $bucketSeconds) * $bucketSeconds);
            $label = gmdate($dateFmt, $slot);

            if (! isset($buckets[$slot])) {
                $buckets[$slot] = ['bucket' => $label, 'error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0];
            }

            $lvl = $row['level'] ?? null;
            if (! is_int($lvl) || $lvl < 0 || $lvl > 7) {
                $buckets[$slot]['unknown']++;
            } elseif ($lvl <= 3) {
                $buckets[$slot]['error']++;
            } elseif ($lvl === 4) {
                $buckets[$slot]['warning']++;
            } else {
                $buckets[$slot]['info']++;
            }
            $buckets[$slot]['total']++;
        }

        ksort($buckets);

        return array_values($buckets);
    }

    /**
     * Summarize extracted subsystems across returned rows for clickable filter/exclude chips.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{name: string, count: int, errors: int, warnings: int}>
     */
    public static function summarizeSubsystems(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['subsystem'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (! isset($counts[$name])) {
                $counts[$name] = ['name' => $name, 'count' => 0, 'errors' => 0, 'warnings' => 0];
            }
            $counts[$name]['count']++;
            $lvl = $row['level'] ?? null;
            if (is_int($lvl) && $lvl <= 3) {
                $counts[$name]['errors']++;
            } elseif (is_int($lvl) && $lvl === 4) {
                $counts[$name]['warnings']++;
            }
        }

        usort($counts, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_slice($counts, 0, 14);
    }

    /**
     * Aggregate Graylog `groups=level` rows into Error/Warning/Info/Total window counts.
     *
     * @param array<int, array<string, mixed>> $aggRows
     * @return array{error: int, warning: int, info: int, total: int}
     */
    public static function summarizeSeverityAggregate(array $aggRows): array
    {
        $out = ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0];
        foreach ($aggRows as $row) {
            $cnt = (int) ($row['count'] ?? 0);
            $lvlRaw = $row['level'] ?? null;
            $lvl = (is_numeric($lvlRaw) && (int) $lvlRaw >= 0 && (int) $lvlRaw <= 7) ? (int) $lvlRaw : null;

            if ($lvl === null) {
                $out['unknown'] += $cnt;
            } elseif ($lvl <= 3) {
                $out['error'] += $cnt;
            } elseif ($lvl === 4) {
                $out['warning'] += $cnt;
            } else {
                $out['info'] += $cnt;
            }
            $out['total'] += $cnt;
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    public static function parseStreamList(string $csv): array
    {
        if (trim($csv) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $csv)), static fn (string $s): bool => $s !== ''));
    }

    private function publicBaseUrl(): string
    {
        $public = trim((string) SettingsStore::get('public_url', ''));
        if ($public !== '') {
            return GraylogClient::normalizeBaseUrl($public);
        }

        return GraylogClient::normalizeBaseUrl((string) SettingsStore::get('url', ''));
    }

    /**
     * Determine whether the user has global fleet read permissions (admin or global-read / viewAll).
     * Fails closed (false) if user is missing or authorization cannot be established.
     */
    public static function canViewGlobalFleet(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        try {
            if (method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('global-read'))) {
                return true;
            }
            if (method_exists($user, 'can') && ($user->can('global-read') || $user->can('global-admin'))) {
                return true;
            }
            if (class_exists(Gate::class) && class_exists(Device::class) && Gate::forUser($user)->allows('viewAll', Device::class)) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Return enabled LibreNMS devices the given user is authorized to view.
     * Strictly fails closed (returns []) when user is null or authorization fails.
     *
     * @return array<int, Device>
     */
    public function authorizedDevices(?User $user): array
    {
        if ($user === null || ! class_exists(Device::class)) {
            return [];
        }

        try {
            // Invoke LibreNMS's Eloquent scopeHasAccess() directly (never guard with method_exists on Builder).
            return Device::hasAccess($user)
                ->where('devices.disabled', 0)
                ->select([
                    'devices.device_id',
                    'devices.hostname',
                    'devices.sysName',
                    'devices.ip',
                    'devices.os',
                    'devices.type',
                    'devices.status',
                    'devices.disabled',
                    'devices.location_id',
                ])
                ->orderBy('devices.hostname')
                ->get()
                ->all();
        } catch (Throwable) {
            // Fail closed if authorization query cannot be established.
            return [];
        }
    }

    /**
     * Load filter facets (Locations, OSes, Device Groups, Normalized Events) strictly
     * scoped to the viewer's authorized LibreNMS devices for the Network Log Explorer.
     *
     * @return array<string, mixed>
     */
    public function explorerFacets(?User $user): array
    {
        $api = $this->api();
        $devices = $this->authorizedDevices($user);

        $osSet = [];
        $locationIds = [];
        $deviceIds = [];

        foreach ($devices as $dev) {
            $deviceIds[] = (int) $dev->device_id;
            $os = trim((string) ($dev->os ?? ''));
            if ($os !== '') {
                $osSet[$os] = true;
            }
            $locId = (int) ($dev->location_id ?? 0);
            if ($locId > 0) {
                $locationIds[$locId] = true;
            }
        }

        $oses = array_keys($osSet);
        sort($oses, SORT_NATURAL | SORT_FLAG_CASE);

        $locations = [];
        if ($locationIds !== [] && class_exists(DB::class)) {
            try {
                $rows = DB::table('locations')
                    ->whereIn('id', array_keys($locationIds))
                    ->select(['id', 'location'])
                    ->orderBy('location')
                    ->get();
                foreach ($rows as $r) {
                    $locations[] = ['id' => (int) $r->id, 'name' => (string) $r->location];
                }
            } catch (Throwable) {
                // Ignore if locations table unavailable
            }
        }

        $deviceGroups = [];
        if ($deviceIds !== [] && class_exists(DB::class)) {
            try {
                $rows = DB::table('device_groups')
                    ->join('device_group_device', 'device_groups.id', '=', 'device_group_device.device_group_id')
                    ->whereIn('device_group_device.device_id', array_slice($deviceIds, 0, 5000))
                    ->select(['device_groups.id', 'device_groups.name'])
                    ->distinct()
                    ->orderBy('device_groups.name')
                    ->get();
                foreach ($rows as $r) {
                    $deviceGroups[] = ['id' => (int) $r->id, 'name' => (string) $r->name];
                }
            } catch (Throwable) {
                // Ignore if device_groups table unavailable
            }
        }

        return [
            'configured' => $api->isConfigured(),
            'publicUrl' => $this->publicBaseUrl(),
            'locations' => $locations,
            'oses' => $oses,
            'deviceGroups' => $deviceGroups,
            'eventCatalog' => EventNormalizer::catalog(),
        ];
    }

    /**
     * Global Network Log Explorer search across authorized LibreNMS devices filtered
     * by Location, Vendor/OS, Device Group, Normalized Event Type, Severity, and Lucene query.
     *
     * @return array<string, mixed>
     */
    public function searchFleet(?User $user, Request $request): array
    {
        $api = $this->api();
        if (! $api->isConfigured() || $user === null) {
            return ['ok' => false, 'error' => 'Graylog 7 plugin is not configured or user is unauthorized.', 'rows' => [], 'total' => 0, 'matched_devices_count' => 0, 'deep_link' => ''];
        }

        $settings = SettingsStore::all();
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $streams = self::parseStreamList((string) ($settings['default_streams'] ?? ''));

        $devices = $this->authorizedDevices($user);

        // Apply Location, OS, and Device Group filters strictly within the user's authorized device set.
        $locationId = (int) $request->query('location_id', 0);
        $osFilter = trim((string) $request->query('os', ''));
        $groupId = (int) $request->query('group_id', 0);

        $groupDeviceIds = null;
        if ($groupId > 0 && class_exists(DB::class)) {
            try {
                $groupDeviceIds = array_flip(
                    DB::table('device_group_device')
                        ->where('device_group_id', $groupId)
                        ->pluck('device_id')
                        ->map(static fn (mixed $v): int => (int) $v)
                        ->all()
                );
            } catch (Throwable) {
                $groupDeviceIds = [];
            }
        }

        $filteredDevices = array_values(array_filter($devices, static function (Device $d) use ($locationId, $osFilter, $groupDeviceIds): bool {
            if ($locationId > 0 && (int) ($d->location_id ?? 0) !== $locationId) {
                return false;
            }
            if ($osFilter !== '' && strcasecmp((string) ($d->os ?? ''), $osFilter) !== 0) {
                return false;
            }
            if ($groupDeviceIds !== null && ! isset($groupDeviceIds[(int) $d->device_id])) {
                return false;
            }

            return true;
        }));

        if ($filteredDevices === []) {
            return [
                'ok' => true,
                'error' => null,
                'rows' => [],
                'total' => 0,
                'matched_devices_count' => 0,
                'deep_link' => '',
            ];
        }

        $userQuery = trim((string) $request->query('q', ''));
        $validatedQuery = DeviceMatcher::validateUserQuery($userQuery);
        if (! $validatedQuery['ok']) {
            return [
                'ok' => false,
                'error' => (string) ($validatedQuery['error'] ?? 'Invalid search query.'),
                'rows' => [],
                'total' => 0,
                'matched_devices_count' => count($filteredDevices),
                'deep_link' => '',
            ];
        }

        $eventType = trim((string) $request->query('event_type', ''));
        $eventLucene = $eventType !== '' ? EventNormalizer::luceneForEvent($eventType) : '';

        $combinedUserParts = [];
        if ($validatedQuery['query'] !== '') {
            $combinedUserParts[] = '('.$validatedQuery['query'].')';
        }
        if ($eventLucene !== '') {
            $combinedUserParts[] = '('.$eventLucene.')';
        }
        $combinedUserQuery = implode(' AND ', $combinedUserParts);

        $levelRaw = $request->query('level', '');
        $maxLevel = ($levelRaw !== '' && is_numeric($levelRaw)) ? max(0, min(7, (int) $levelRaw)) : null;

        $range = max(300, min(self::MAX_WINDOW_SECONDS, (int) $request->query('range', 3600)));
        $timerange = ['type' => 'relative', 'from' => $range];
        $limit = max(10, min(250, (int) $request->query('limit', 50)));
        $maxPage = max(1, (int) floor(self::MAX_SEARCH_OFFSET / $limit) + 1);
        $page = max(1, min($maxPage, (int) $request->query('page', 1)));
        $offset = min(self::MAX_SEARCH_OFFSET, ($page - 1) * $limit);

        $bulkMatches = DeviceMatcher::matchDevicesBulk($filteredDevices, $deviceMap, $matchAny);
        $sourceToDevice = [];
        $perDeviceCands = [];
        $maxCandDepth = 0;
        foreach ($filteredDevices as $dev) {
            $cands = $bulkMatches[(int) $dev->device_id]['candidates'] ?? [];
            $perDeviceCands[] = ['device' => $dev, 'cands' => $cands];
            if (count($cands) > $maxCandDepth) {
                $maxCandDepth = count($cands);
            }
            foreach ($cands as $c) {
                $k = strtolower($c);
                if (! isset($sourceToDevice[$k])) {
                    $sourceToDevice[$k] = $dev;
                }
            }
        }

        // Select candidates round-robin across devices so a single router with many IPs never starves other devices.
        $allCandidates = [];
        $seenCand = [];
        for ($depth = 0; $depth < $maxCandDepth; $depth++) {
            foreach ($perDeviceCands as $entry) {
                if (! isset($entry['cands'][$depth])) {
                    continue;
                }
                $c = $entry['cands'][$depth];
                $k = strtolower($c);
                if (! isset($seenCand[$k])) {
                    $seenCand[$k] = true;
                    $allCandidates[] = $c;
                }
            }
        }

        $hasDeviceFilter = $locationId > 0 || $osFilter !== '' || $groupId > 0;
        $canViewGlobal = self::canViewGlobalFleet($user);
        $truncatedScope = false;

        if (! $hasDeviceFilter && $canViewGlobal && count($allCandidates) > 150) {
            // Global admin with no device filter on large fleet: search '*' and correlate rows back to LibreNMS devices.
            $parts = [];
            if ($combinedUserQuery !== '') {
                $parts[] = '('.$combinedUserQuery.')';
            }
            if ($maxLevel !== null) {
                $parts[] = 'level:<='.$maxLevel;
            }
            $query = $parts !== [] ? implode(' AND ', $parts) : '*';
        } else {
            // Strictly scope to matching authorized devices (up to 150 candidates per Lucene clause).
            $truncatedScope = count($allCandidates) > 150;
            $scopeCands = array_slice($allCandidates, 0, 150);
            $deviceClause = DeviceMatcher::buildDeviceQuery($scopeCands, $sourceField, $matchAny);
            if ($deviceClause === '') {
                return [
                    'ok' => false,
                    'error' => 'No unambiguous Graylog source identifiers could be resolved for the selected devices.',
                    'rows' => [],
                    'total' => 0,
                    'matched_devices_count' => count($filteredDevices),
                    'truncated_scope' => false,
                    'deep_link' => '',
                ];
            }
            $query = DeviceMatcher::composeQuery($deviceClause, $combinedUserQuery, $maxLevel);
            if ($query === '') {
                return [
                    'ok' => false,
                    'error' => 'Refused to execute an unscoped Graylog query.',
                    'rows' => [],
                    'total' => 0,
                    'matched_devices_count' => count($filteredDevices),
                    'truncated_scope' => false,
                    'deep_link' => '',
                ];
            }
        }

        $res = $api->searchMessages($query, $timerange, $limit, $offset, $streams);
        $enrichedRows = [];
        foreach ($res['rows'] as $row) {
            $srcKey = strtolower(trim((string) ($row['source'] ?? '')));
            $ipKey = strtolower(trim((string) ($row['gl2_remote_ip'] ?? '')));
            $matchedDev = $sourceToDevice[$srcKey] ?? ($ipKey !== '' ? ($sourceToDevice[$ipKey] ?? null) : null);

            $row['device_id'] = $matchedDev !== null ? (int) $matchedDev->device_id : null;
            $row['device_hostname'] = $matchedDev !== null ? (string) $matchedDev->hostname : null;
            $row['device_os'] = $matchedDev !== null ? (string) ($matchedDev->os ?? '') : null;
            $enrichedRows[] = $row;
        }

        return [
            'ok' => $res['error'] === null,
            'error' => $res['error'],
            'rows' => $enrichedRows,
            'total' => $res['total'],
            'matched_devices_count' => count($filteredDevices),
            'truncated_scope' => $truncatedScope,
            'scoped_candidates' => min(150, count($allCandidates)),
            'total_candidates' => count($allCandidates),
            'page' => $page,
            'limit' => $limit,
            'query' => $query,
            'deep_link' => self::buildDeepLink($this->publicBaseUrl(), $query, $timerange, $streams),
        ];
    }

    /**
     * Build a Unified Incident Timeline for a single authorized LibreNMS device,
     * correlating Graylog syslog messages with LibreNMS alerts, eventlog entries,
     * interface state changes, and device reboots in chronological order.
     *
     * @return array{ok: bool, error: string|null, events: array<int, array<string, mixed>>, counts: array<string, int>}
     */
    public function deviceTimeline(Device $device, Request $request): array
    {
        $range = max(300, min(self::MAX_WINDOW_SECONDS, (int) $request->query('range', 3600)));
        // LibreNMS alert_log.time_logged and eventlog.datetime use local/app timezone, not forced UTC.
        $sinceDb = date('Y-m-d H:i:s', time() - $range);
        $timeline = [];
        $counts = ['graylog' => 0, 'alert' => 0, 'eventlog' => 0];
        $error = null;

        // 1. Graylog syslog messages (uses regional ServerRegistry client when configured)
        $api = $this->api($device);
        if ($api->isConfigured()) {
            $settings = SettingsStore::all();
            $matchInfo = DeviceMatcher::matchDevice($device);
            $sourceField = (string) ($settings['source_field'] ?? 'source');
            $matchAny = (bool) ($settings['match_any_address'] ?? false);
            $deviceClause = DeviceMatcher::buildDeviceQuery($matchInfo['candidates'], $sourceField, $matchAny);
            $streams = self::parseStreamList((string) ($settings['default_streams'] ?? ''));

            if ($deviceClause !== '') {
                $onlyNotable = $request->boolean('notable', true);
                $maxLvl = $onlyNotable ? 4 : null;
                $query = DeviceMatcher::composeQuery($deviceClause, '', $maxLvl);
                if ($query !== '') {
                    $glRes = $api->searchMessages($query, ['type' => 'relative', 'from' => $range], 100, 0, $streams);
                    if ($glRes['error'] !== null) {
                        $error = $glRes['error'];
                    }
                    foreach ($glRes['rows'] as $row) {
                        $ts = strtotime((string) ($row['timestamp'] ?? '')) ?: 0;
                        $lvl = $row['level'] ?? null;
                        $sev = (is_int($lvl) && $lvl <= 3) ? 'danger' : ((is_int($lvl) && $lvl === 4) ? 'warning' : 'info');
                        $normEv = $row['normalized_event'] ?? null;
                        $actor = ($normEv === 'system.config.changed')
                            ? EventNormalizer::extractConfigChangeActor((string) ($row['message'] ?? ''), is_array($row['fields'] ?? null) ? $row['fields'] : [])
                            : null;
                        $timeline[] = [
                            'ts' => $ts,
                            'timestamp' => (string) ($row['timestamp'] ?? ''),
                            'source_type' => 'graylog',
                            'source_label' => 'Graylog',
                            'severity' => $sev,
                            'title' => $normEv
                                ? (EventNormalizer::catalog()[$normEv]['label'] ?? $normEv)
                                : ($row['subsystem'] !== '' ? $row['subsystem'] : ($row['level_name'] ?? 'Syslog')),
                            'badge' => $normEv ?: ($row['subsystem'] ?: null),
                            'interface' => $row['interface'] ?? null,
                            'actor' => $actor,
                            'message' => (string) ($row['message'] ?? ''),
                        ];
                        $counts['graylog']++;
                    }
                }
            }
        }

        // 2. LibreNMS Alert Log (`alert_log` + `alert_rules`)
        if (class_exists(DB::class)) {
            try {
                $alerts = DB::table('alert_log')
                    ->leftJoin('alert_rules', 'alert_rules.id', '=', 'alert_log.rule_id')
                    ->where('alert_log.device_id', $device->device_id)
                    ->where('alert_log.time_logged', '>=', $sinceDb)
                    ->orderByDesc('alert_log.time_logged')
                    ->limit(50)
                    ->select(['alert_log.time_logged', 'alert_log.state', 'alert_rules.name', 'alert_rules.severity'])
                    ->get();

                foreach ($alerts as $al) {
                    $stateInt = (int) ($al->state ?? 0);
                    $stateLabel = match ($stateInt) {
                        1 => 'Alert Raised',
                        0 => 'Alert Recovered',
                        2 => 'Alert Acknowledged',
                        default => 'Alert State '.$stateInt,
                    };
                    $sev = $stateInt === 0 ? 'success' : ($stateInt === 1 ? 'danger' : 'warning');
                    $ts = strtotime((string) $al->time_logged) ?: 0;
                    $timeline[] = [
                        'ts' => $ts,
                        'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $ts),
                        'source_type' => 'alert',
                        'source_label' => 'LibreNMS Alert',
                        'severity' => $sev,
                        'title' => (string) ($al->name ?? 'LibreNMS Alert'),
                        'badge' => $stateLabel,
                        'interface' => null,
                        'message' => $stateLabel.': '.(string) ($al->name ?? 'Alert rule'),
                    ];
                    $counts['alert']++;
                }
            } catch (Throwable) {
                // Ignore if alert_log schema differs
            }

            // 3. LibreNMS Eventlog (`eventlog` — interface up/down, reboots, Oxidized, config/plugin events)
            try {
                $evLogs = DB::table('eventlog')
                    ->where('device_id', $device->device_id)
                    ->where('datetime', '>=', $sinceDb)
                    ->orderByDesc('datetime')
                    ->limit(80)
                    ->select(['datetime', 'type', 'severity', 'message'])
                    ->get();

                foreach ($evLogs as $ev) {
                    $ts = strtotime((string) $ev->datetime) ?: 0;
                    $type = (string) ($ev->type ?? 'system');
                    $evSev = (int) ($ev->severity ?? 1);
                    $sev = $evSev >= 4 ? 'danger' : ($evSev === 3 ? 'warning' : 'info');
                    $srcLabel = match (strtolower($type)) {
                        'oxidized' => 'Oxidized',
                        'interface' => 'LibreNMS Interface',
                        'reboot' => 'LibreNMS Reboot',
                        default => 'LibreNMS Eventlog',
                    };
                    $timeline[] = [
                        'ts' => $ts,
                        'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $ts),
                        'source_type' => 'eventlog',
                        'source_label' => $srcLabel,
                        'severity' => $sev,
                        'title' => ucfirst($type),
                        'badge' => $type,
                        'interface' => EventNormalizer::extractInterface((string) ($ev->message ?? '')),
                        'message' => (string) ($ev->message ?? ''),
                    ];
                    $counts['eventlog']++;
                }
            } catch (Throwable) {
                // Ignore if eventlog table unavailable
            }
        }

        // Correlate subsequent LibreNMS alerts within +30m of any configuration change event (Section 8).
        $alertTimestamps = [];
        foreach ($timeline as $ev) {
            if (($ev['source_type'] ?? '') === 'alert' && ($ev['severity'] ?? '') === 'danger') {
                $alertTimestamps[] = (int) $ev['ts'];
            }
        }
        foreach ($timeline as &$ev) {
            if (($ev['badge'] ?? '') === 'system.config.changed') {
                $cfgTs = (int) $ev['ts'];
                $followed = 0;
                foreach ($alertTimestamps as $aTs) {
                    if ($aTs >= $cfgTs && $aTs <= ($cfgTs + 1800)) {
                        $followed++;
                    }
                }
                $ev['alerts_after'] = $followed;
            }
        }
        unset($ev);

        usort($timeline, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);

        return [
            'ok' => true,
            'error' => $error,
            'events' => array_slice($timeline, 0, 150),
            'counts' => $counts,
        ];
    }

    /**
     * Return authorized LLDP/CDP neighboring LibreNMS devices for neighbor-device log correlation.
     *
     * @return array<int, array{device_id: int, hostname: string, os: string}>
     */
    public function deviceNeighbors(Device $device, ?User $user): array
    {
        if ($user === null || ! class_exists(DB::class) || ! class_exists(Device::class)) {
            return [];
        }

        try {
            $neighborIds = DB::table('links')
                ->where('local_device_id', $device->device_id)
                ->where('remote_device_id', '>', 0)
                ->where('remote_device_id', '!=', $device->device_id)
                ->distinct()
                ->limit(25)
                ->pluck('remote_device_id')
                ->map(static fn (mixed $v): int => (int) $v)
                ->all();

            if ($neighborIds === []) {
                return [];
            }

            // Enforce strict RBAC on discovered neighbor devices.
            $allowed = Device::hasAccess($user)
                ->whereIn('devices.device_id', $neighborIds)
                ->where('devices.disabled', 0)
                ->select(['devices.device_id', 'devices.hostname', 'devices.os'])
                ->orderBy('devices.hostname')
                ->get();

            $out = [];
            foreach ($allowed as $nd) {
                $out[] = [
                    'device_id' => (int) $nd->device_id,
                    'hostname' => (string) $nd->hostname,
                    'os' => (string) ($nd->os ?? ''),
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }
}
