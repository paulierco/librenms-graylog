<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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

    private function api(): GraylogClient
    {
        return $this->client ?? new GraylogClient();
    }

    /**
     * Initial view payload for the native LibreNMS Device `Graylog` tab.
     *
     * @return array<string, mixed>
     */
    public function deviceTabPayload(Device $device, Request $request): array
    {
        $settings = SettingsStore::all();
        $api = $this->api();
        $matchInfo = DeviceMatcher::matchDevice($device);
        $candidates = $matchInfo['candidates'];
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? true);
        $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);

        $streams = [];
        $streamsError = null;
        if ($api->isConfigured()) {
            $cacheTtl = (int) ($settings['cache_ttl'] ?? 30);
            $fp = self::cacheFingerprint($api->baseUrl(), self::parseStreamList((string) ($settings['default_streams'] ?? '')), $sourceField);
            $streamResult = $cacheTtl > 0
                ? Cache::remember("graylog_plugin:{$fp}:streams", $cacheTtl, static fn (): array => $api->listStreams())
                : $api->listStreams();
            $streams = $streamResult['streams'] ?? [];
            $streamsError = $streamResult['error'] ?? null;
        }

        $defaultRange = (int) $request->query('range', (int) ($settings['default_range'] ?? 3600));
        $defaultLimit = (int) ($settings['default_limit'] ?? 50);

        return [
            'device' => $device,
            'configured' => $api->isConfigured(),
            'accessMode' => (string) ($settings['access_mode'] ?? SettingsStore::MODE_READ_ONLY),
            'isReadWrite' => $api->isReadWrite(),
            'candidates' => $candidates,
            'matchMeta' => $matchInfo,
            'deviceClause' => $deviceClause,
            'sourceField' => $sourceField,
            'streams' => $streams,
            'streamsError' => $streamsError,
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
        $api = $this->api();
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
        $matchAny = (bool) ($settings['match_any_address'] ?? true);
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

        $composedQuery = DeviceMatcher::composeQuery($deviceClause, $validatedQuery['query'], $maxLevel);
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
        $streams = $streamParam !== ''
            ? [$streamParam]
            : self::parseStreamList((string) ($settings['default_streams'] ?? ''));

        $result = $api->searchMessages($composedQuery, $timerange, $limit, $offset, $streams);
        $subsystems = self::summarizeSubsystems($result['rows']);

        // Build full-window server-side histogram + severity totals independent of pagination.
        $histogram = [];
        $severityTotals = null;
        $histogramSource = 'server';

        if ($result['error'] === null) {
            $tsAgg = ($timerange['type'] ?? '') === 'absolute'
                ? $api->aggregatePost($composedQuery, $timerange, ['timestamp', 'level'], ['count'], $streams, 2000)
                : $api->aggregate($composedQuery, $range, ['timestamp', 'level'], ['count'], $streams, 2000);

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
                $lvlAgg = ($timerange['type'] ?? '') === 'absolute'
                    ? $api->aggregatePost($composedQuery, $timerange, ['level'], ['count'], $streams, 20)
                    : $api->aggregate($composedQuery, $range, ['level'], ['count'], $streams, 20);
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
            $scopedKey = "graylog_plugin:{$fp}:{$key}";
            if ($cacheTtl <= 0) {
                return $fn();
            }

            return Cache::remember($scopedKey, $cacheTtl, $fn);
        };

        // Load authorized LibreNMS devices and resolve canonical source candidates (including discovered IPv4/IPv6 + duplicate alias suppression).
        $devices = $this->authorizedDevices($user);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? true);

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
        $matchAny = (bool) ($settings['match_any_address'] ?? true);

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
                ->select(['devices.device_id', 'devices.hostname', 'devices.sysName', 'devices.ip', 'devices.os', 'devices.status', 'devices.disabled'])
                ->orderBy('devices.hostname')
                ->get()
                ->all();
        } catch (Throwable) {
            // Fail closed if authorization query cannot be established.
            return [];
        }
    }
}
