<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fleet-wide logging compliance, silent-logger audit, shadow source detection,
 * location coverage, pattern anomaly analysis, and background inventory sync.
 */
final class FleetAuditService
{
    public function __construct(
        private readonly ?GraylogClient $client = null,
        private readonly ?GraylogDataService $dataService = null
    ) {
    }

    private function api(): GraylogClient
    {
        return $this->client ?? new GraylogClient();
    }

    /**
     * Build the Fleet Overview payload strictly scoped to the viewer's authorized devices.
     *
     * @return array<string, mixed>
     */
    public function fleetOverview(?User $user, int $rangeSeconds = 3600, bool $refresh = false): array
    {
        $api = $this->api();
        $settings = SettingsStore::all();
        $range = max(300, min(604800, $rangeSeconds));
        $canViewGlobal = GraylogDataService::canViewGlobalFleet($user);

        $base = [
            'configured' => $api->isConfigured(),
            'accessMode' => (string) ($settings['access_mode'] ?? SettingsStore::MODE_READ_ONLY),
            'isReadWrite' => $api->isReadWrite(),
            'canViewGlobal' => $canViewGlobal,
            'range' => $range,
            'sourceField' => (string) ($settings['source_field'] ?? 'source'),
            'publicUrl' => HistogramBuilder::publicBaseUrl(),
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
            'auditStatus' => $user === null ? GraylogDataService::AUDIT_PERMISSION_DENIED : GraylogDataService::AUDIT_UNKNOWN,
            'errorsAvailable' => true,
            'inventoryMeta' => [
                'mode' => 'live',
                'synced_at_iso' => null,
                'age_seconds' => null,
                'truncated' => false,
                'complete' => true,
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
        $streamsFilter = HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));
        $fp = HistogramBuilder::cacheFingerprint($api->baseUrl(), $streamsFilter, $sourceField);

        $fetch = static function (string $key, callable $fn) use ($cacheTtl, $fp): mixed {
            return CacheManager::remember("{$fp}:{$key}", $cacheTtl, $fn);
        };

        $devices = $this->dataService !== null
            ? $this->dataService->authorizedDevices($user)
            : (new GraylogDataService($this->client))->authorizedDevices($user);

        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);

        $bulkMatches = DeviceMatcher::matchDevicesBulk($devices, $deviceMap, $matchAny);
        $deviceCandidates = [];
        $allAuthorizedCandidates = [];
        $authorizedCandidateKeys = [];
        $authorizedDevicesById = [];
        $authorizedSourceLookup = [];

        foreach ($devices as $device) {
            $id = (int) $device->device_id;
            $authorizedDevicesById[$id] = $device;
            $candidates = $bulkMatches[$id]['candidates'] ?? [];
            $deviceCandidates[$id] = $candidates;

            foreach ($candidates as $cand) {
                $k = strtolower($cand);
                if (! isset($authorizedCandidateKeys[$k])) {
                    $authorizedCandidateKeys[$k] = true;
                    $allAuthorizedCandidates[] = $cand;
                    $authorizedSourceLookup[$k] = $device;
                }
            }
        }

        $sourceCounts = [];
        $errorCounts = [];
        $inventoryTruncated = false;
        $sourceCollectionFailed = false;
        $incompleteAudit = false;
        $errorsAvailable = true;
        $inventoryMode = 'live';
        $syncedAtIso = null;
        $ageSeconds = null;

        $inventoryContext = [
            'url' => $api->baseUrl(),
            'source_field' => $sourceField,
            'default_streams' => $streamsFilter,
            'match_any_address' => $matchAny,
        ];
        $cachedInventory = ! $refresh ? SourceInventoryStore::read($range, SourceInventoryStore::DEFAULT_MAX_AGE_SECONDS, null, $inventoryContext) : null;
        if (is_array($cachedInventory)) {
            $sourceCounts = is_array($cachedInventory['sources'] ?? null) ? $cachedInventory['sources'] : [];
            $errorCounts = is_array($cachedInventory['errors'] ?? null) ? $cachedInventory['errors'] : [];
            $inventoryTruncated = ! empty($cachedInventory['truncated']);
            if (array_key_exists('complete', $cachedInventory) && empty($cachedInventory['complete'])) {
                $incompleteAudit = true;
            }
            if (array_key_exists('errors_available', $cachedInventory)) {
                $errorsAvailable = (bool) $cachedInventory['errors_available'];
            }
            $inventoryMode = 'cached';
            $syncedAtIso = isset($cachedInventory['synced_at_iso']) ? (string) $cachedInventory['synced_at_iso'] : null;
            $ageSeconds = isset($cachedInventory['age_seconds']) ? (int) $cachedInventory['age_seconds'] : 0;
        } elseif (! $canViewGlobal) {
            $userId = (int) ($user->user_id ?? $user->getKey() ?? 0);
            $batchInput = $allAuthorizedCandidates;
            if (count($batchInput) > GraylogDataService::LIVE_SUPPLEMENT_MAX_CANDIDATES) {
                $batchInput = array_slice($batchInput, 0, GraylogDataService::LIVE_SUPPLEMENT_MAX_CANDIDATES);
                $inventoryTruncated = true;
                $incompleteAudit = true;
            }
            $batched = $fetch(
                "graylog_plugin:agg:user:{$userId}:{$range}:{$sourceField}:".($matchAny ? '1' : '0'),
                fn (): array => $this->aggregateCandidatesInBatches($batchInput, $range, $sourceField, $streamsFilter, GraylogDataService::BATCH_CANDIDATE_CHUNK, $matchAny)
            );
            $sourceCounts = $batched['sources'] ?? [];
            $errorCounts = $batched['errors'] ?? [];
            if (! empty($batched['truncated'])) {
                $inventoryTruncated = true;
                $incompleteAudit = true;
            }
            if (! empty($batched['api_errors'])) {
                $sourceCollectionFailed = true;
                foreach ($batched['api_errors'] as $apiErr) {
                    $base['errors'][] = $apiErr;
                }
            }
            if (array_key_exists('errors_available', $batched) && ! $batched['errors_available']) {
                $errorsAvailable = false;
            }
            foreach ($batched['error_api_errors'] ?? [] as $errApiErr) {
                $base['errors'][] = $errApiErr;
            }
        } else {
            $timerange = ['type' => 'relative', 'from' => $range];
            $sourcesAgg = $fetch(
                "graylog_plugin:agg:sources:{$range}:{$sourceField}:".GraylogDataService::LIVE_GLOBAL_LIMIT,
                static fn (): array => $api->aggregate('*', $timerange, [$sourceField], ['count'], $streamsFilter, GraylogDataService::LIVE_GLOBAL_LIMIT)
            );
            $errorsAgg = $fetch(
                "graylog_plugin:agg:errors:{$range}:{$sourceField}:".GraylogDataService::LIVE_GLOBAL_LIMIT,
                static fn (): array => $api->aggregate('level:<=3', $timerange, [$sourceField], ['count'], $streamsFilter, GraylogDataService::LIVE_GLOBAL_LIMIT)
            );

            if (! empty($sourcesAgg['error'])) {
                $sourceCollectionFailed = true;
                $base['errors'][] = 'Sources: '.$sourcesAgg['error'];
            }
            if (! empty($errorsAgg['error'])) {
                $errorsAvailable = false;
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

            if (! $sourceCollectionFailed && count($sourcesAgg['rows'] ?? []) >= GraylogDataService::LIVE_GLOBAL_LIMIT) {
                $inventoryTruncated = true;
                $incompleteAudit = true;
            }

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

                if ($inventoryTruncated && $missingCandidates !== [] && count($missingCandidates) <= GraylogDataService::LIVE_SUPPLEMENT_MAX_CANDIDATES) {
                    $supp = $this->aggregateCandidatesInBatches($missingCandidates, $range, $sourceField, $streamsFilter, GraylogDataService::BATCH_CANDIDATE_CHUNK, $matchAny);
                    foreach ($supp['sources'] as $k => $info) {
                        $sourceCounts[$k] = $info;
                    }
                    foreach ($supp['errors'] as $k => $cnt) {
                        $errorCounts[$k] = $cnt;
                    }
                    if (array_key_exists('errors_available', $supp) && ! $supp['errors_available']) {
                        $errorsAvailable = false;
                    }
                    foreach ($supp['error_api_errors'] ?? [] as $errApiErr) {
                        $base['errors'][] = $errApiErr;
                    }
                    if (! empty($supp['api_errors'])) {
                        $sourceCollectionFailed = true;
                        foreach ($supp['api_errors'] as $apiErr) {
                            $base['errors'][] = $apiErr;
                        }
                    } elseif (! empty($supp['truncated'])) {
                        $incompleteAudit = true;
                    } else {
                        $incompleteAudit = false;
                    }
                } elseif (! $inventoryTruncated && $missingIpCandidates !== [] && count($missingIpCandidates) <= GraylogDataService::LIVE_SUPPLEMENT_MAX_CANDIDATES) {
                    $suppIp = $this->aggregateCandidatesInBatches($missingIpCandidates, $range, 'gl2_remote_ip', $streamsFilter, GraylogDataService::BATCH_CANDIDATE_CHUNK, false);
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
                    if (array_key_exists('errors_available', $suppIp) && ! $suppIp['errors_available']) {
                        $errorsAvailable = false;
                    }
                    foreach ($suppIp['error_api_errors'] ?? [] as $errApiErr) {
                        $base['errors'][] = $errApiErr;
                    }
                    if (! empty($suppIp['truncated'])) {
                        $inventoryTruncated = true;
                        $incompleteAudit = true;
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
        if (! empty($eventsRes['error'])) {
            $base['errors'][] = 'Events: '.$eventsRes['error'];
        }

        $base['streams'] = [];
        $base['inputs'] = [];

        $matchedSourceKeys = [];
        $topDevices = [];
        $silentDevices = [];
        $unknownDevices = [];
        $totalMessages = 0;
        $totalErrors = 0;

        // Identify locations routed to a regional (non-primary) Graylog server so those devices
        // are shown as "Not checked (other Graylog server)" instead of falsely marked silent.
        $regionalLocationMap = [];
        if (class_exists(ServerRegistry::class)) {
            foreach (ServerRegistry::profiles() as $prof) {
                foreach ((array) ($prof['location_ids'] ?? []) as $locId) {
                    $regionalLocationMap[(int) $locId] = true;
                }
            }
        }

        $locNames = $this->resolveLocationNames($devices);
        $nowTs = time();
        $rangeStartTs = $nowTs - $range;
        $silenceFresh = false;
        $silenceDevices = [];
        if (class_exists(LogSilenceMonitor::class) && LogSilenceMonitor::isEnabled()) {
            $silenceState = LogSilenceMonitor::loadState();
            $silenceVersion = (int) ($silenceState['version'] ?? 0);
            $silenceLastSyncAt = is_numeric($silenceState['last_sync_at'] ?? null) ? (int) $silenceState['last_sync_at'] : 0;
            if (
                $silenceVersion === LogSilenceMonitor::STATE_VERSION
                && $silenceLastSyncAt > 0
                && ($nowTs - $silenceLastSyncAt) <= 7200
                && is_array($silenceState['devices'] ?? null)
            ) {
                $silenceFresh = true;
                $silenceDevices = $silenceState['devices'];
            }
        }

        // Global live (non-truncated) and cached (non-truncated) inventories show whether a suppressed alias has logs.
        // Restricted users in live mode only query authorized candidates, so suppressed aliases cannot be observed.
        $canObserveSuppressedSources = ! $inventoryTruncated && ! $incompleteAudit && ($inventoryMode === 'cached' || $canViewGlobal);

        foreach ($devices as $device) {
            $id = (int) $device->device_id;
            $matchMeta = $bulkMatches[$id] ?? ['candidates' => [], 'suppressed_aliases' => [], 'method' => 'none', 'confidence' => 'none'];
            $candidates = $matchMeta['candidates'];
            $devLocId = (int) ($device->location_id ?? 0);
            $devLocName = $devLocId > 0 ? ($locNames[$devLocId] ?? '') : '';

            if ($devLocId > 0 && isset($regionalLocationMap[$devLocId])) {
                $unknownDevices[] = [
                    'device' => $device,
                    'location_name' => $devLocName,
                    'candidates' => $candidates,
                    'match_method' => $matchMeta['method'],
                    'match_confidence' => $matchMeta['confidence'],
                    'suppressed_aliases' => $matchMeta['suppressed_aliases'],
                    'audit_state' => GraylogDataService::AUDIT_OTHER_SERVER,
                    'audit_label' => 'Not checked (other Graylog server)',
                ];
                continue;
            }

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

            $suppressedAliases = $matchMeta['suppressed_aliases'] ?? [];
            $activeSuppressed = [];
            if ($suppressedAliases !== []) {
                if (! $canObserveSuppressedSources) {
                    $activeSuppressed = $suppressedAliases;
                } else {
                    foreach ($suppressedAliases as $alias) {
                        $ak = strtolower($alias);
                        if (isset($sourceCounts[$ak]) && (int) ($sourceCounts[$ak]['count'] ?? 0) > 0) {
                            $activeSuppressed[] = $alias;
                        }
                    }
                }
            }

            $classification = self::classifyDeviceAuditState(
                $devMessages,
                $candidates,
                $sourceCollectionFailed,
                $incompleteAudit,
                $activeSuppressed
            );

            if ($classification['state'] === GraylogDataService::AUDIT_ACTIVE) {
                $totalMessages += $devMessages;
                $totalErrors += $devErrors;
                $topDevices[] = [
                    'device' => $device,
                    'location_name' => $devLocName,
                    'messages' => $devMessages,
                    'errors' => $devErrors,
                    'matched_sources' => array_values(array_unique($matchedSources)),
                    'match_method' => $matchMeta['method'],
                    'match_confidence' => $matchMeta['confidence'],
                    'suppressed_aliases' => $matchMeta['suppressed_aliases'],
                    'audit_state' => $classification['state'],
                    'audit_label' => $classification['label'],
                ];
            } elseif ($classification['state'] === GraylogDataService::AUDIT_SILENT) {
                $lastActiveTs = null;
                if ($silenceFresh) {
                    $silRec = is_array($silenceDevices[(string) $id] ?? null) ? $silenceDevices[(string) $id] : null;
                    $expectedHash = LogSilenceMonitor::candidatesHash($candidates);
                    if (
                        $silRec !== null
                        && (string) ($silRec['candidates_hash'] ?? '') === $expectedHash
                        && is_numeric($silRec['last_active'] ?? null)
                        && (int) $silRec['last_active'] > 0
                    ) {
                        $candTs = (int) $silRec['last_active'];
                        // Ignore times newer than the start of the selected window because this page says there are no logs in it.
                        if ($candTs < $rangeStartTs) {
                            $lastActiveTs = $candTs;
                        }
                    }
                }
                $lastLogLabel = $lastActiveTs !== null
                    ? 'Last log '.LogSilenceMonitor::formatHours(max(0, $nowTs - $lastActiveTs)).' ago.'
                    : 'Last log: unknown.';
                $silentDevices[] = [
                    'device' => $device,
                    'location_name' => $devLocName,
                    'candidates' => $candidates,
                    'reachable' => ((int) ($device->status ?? 0)) === 1,
                    'remediation' => EventNormalizer::syslogRemediationHint($device->os ?? null),
                    'last_active_ts' => $lastActiveTs,
                    'last_log_label' => $lastLogLabel,
                    'match_method' => $matchMeta['method'],
                    'match_confidence' => $matchMeta['confidence'],
                    'suppressed_aliases' => $matchMeta['suppressed_aliases'],
                    'audit_state' => $classification['state'],
                    'audit_label' => $classification['label'],
                ];
            } else {
                $unknownDevices[] = [
                    'device' => $device,
                    'location_name' => $devLocName,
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

        // Shadow sources are global-only (never leak unauthorized hostnames/IPs to restricted users).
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

        // Scope Graylog events to authorized devices using the shared resolver
        // (never trusting `event.source`, which is the Graylog server hostname).
        $rawEvents = $eventsRes['events'] ?? [];
        if ($canViewGlobal) {
            $base['events'] = $rawEvents;
        } else {
            $base['events'] = array_values(array_filter($rawEvents, static function (mixed $evWrap) use ($authorizedSourceLookup, $sourceField, $authorizedDevicesById): bool {
                if (! is_array($evWrap)) {
                    return false;
                }

                return EventIngestionService::resolveEventDeviceFromMap(
                    $evWrap,
                    $authorizedSourceLookup,
                    $sourceField,
                    $authorizedDevicesById
                ) !== null;
            }));
        }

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
            $uState = (string) ($uItem['audit_state'] ?? '');
            if ($uState === GraylogDataService::AUDIT_MAPPING_MISSING || $uState === GraylogDataService::AUDIT_MAPPING_AMBIGUOUS) {
                $mappingUnresolved++;
            } else {
                $otherUnknown++;
            }
        }

        $locationCoverage = $this->buildLocationCoverage($devices, $topDevices, $silentDevices, $sourceCollectionFailed, $incompleteAudit);

        // Statistical log-pattern anomaly detection across recent warnings/errors (redacted).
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
                    $safeAnomRows = class_exists(AiEvidenceService::class)
                        ? AiEvidenceService::sanitizeRowsForEvidence($anomRes['rows'], 150)
                        : $anomRes['rows'];
                    $baseline = $canViewGlobal ? PatternAnalyzer::loadBaseline(null, $range) : [];
                    $anomalies = PatternAnalyzer::analyze($safeAnomRows, $baseline);
                }
            }
        }

        $base['auditStatus'] = match (true) {
            $sourceCollectionFailed => GraylogDataService::AUDIT_GRAYLOG_UNAVAILABLE,
            $incompleteAudit => GraylogDataService::AUDIT_INCOMPLETE_RESULTS,
            default => 'ok',
        };
        $base['errorsAvailable'] = $errorsAvailable;
        $base['inventoryMeta'] = [
            'mode' => $inventoryMode,
            'synced_at_iso' => $syncedAtIso,
            'age_seconds' => $ageSeconds,
            'truncated' => $inventoryTruncated,
            'complete' => ! $incompleteAudit,
            'sources_indexed' => count($sourceCounts),
        ];
        $base['topDevices'] = $topDevices;
        $base['silentDevices'] = $silentDevices;
        $base['unknownDevices'] = $unknownDevices;
        $base['shadowSources'] = $shadowSources;
        $base['locationCoverage'] = $locationCoverage;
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
     * when Graylog collection failed, results were incomplete, or device mapping is missing/ambiguous.
     *
     * @param array<int, string> $candidates
     * @param array<int, string> $suppressedAliases
     * @return array{state: string, label: string}
     */
    public static function classifyDeviceAuditState(
        int $messages,
        array $candidates,
        bool $sourceCollectionFailed = false,
        bool $incompleteResults = false,
        array $suppressedAliases = []
    ): array {
        if ($messages > 0) {
            return ['state' => GraylogDataService::AUDIT_ACTIVE, 'label' => 'Logging'];
        }
        if ($sourceCollectionFailed) {
            return ['state' => GraylogDataService::AUDIT_GRAYLOG_UNAVAILABLE, 'label' => 'Graylog unavailable'];
        }
        if ($incompleteResults) {
            return ['state' => GraylogDataService::AUDIT_INCOMPLETE_RESULTS, 'label' => 'Not checked'];
        }
        if ($suppressedAliases !== []) {
            return ['state' => GraylogDataService::AUDIT_MAPPING_AMBIGUOUS, 'label' => 'Ambiguous name: mapping needed'];
        }
        if ($candidates === []) {
            return ['state' => GraylogDataService::AUDIT_MAPPING_MISSING, 'label' => 'Device mapping missing'];
        }

        return ['state' => GraylogDataService::AUDIT_SILENT, 'label' => 'No logs received'];
    }

    /**
     * Deduplicate (case-insensitively) and chunk source candidates into batches
     * suitable for Graylog `source:(...)` aggregation queries.
     *
     * @param array<int, string> $candidates
     * @return array<int, array<int, string>>
     */
    public static function chunkCandidates(array $candidates, int $chunkSize = GraylogDataService::BATCH_CANDIDATE_CHUNK): array
    {
        $size = max(1, $chunkSize);
        $seen = [];
        $unique = [];
        foreach ($candidates as $cand) {
            $clean = trim($cand);
            if ($clean === '') {
                continue;
            }
            $k = strtolower($clean);
            if (! isset($seen[$k])) {
                $seen[$k] = true;
                $unique[] = $clean;
            }
        }

        return $unique === [] ? [] : array_chunk($unique, $size);
    }

    /**
     * Aggregate source counts + error counts for a list of known candidates in chunks.
     *
     * @param array<int, string> $candidates
     * @param array<int, string> $streamsFilter
     * @return array{
     *     sources: array<string, array{source: string, count: int}>,
     *     errors: array<string, int>,
     *     api_errors: array<int, string>,
     *     error_api_errors: array<int, string>,
     *     errors_available: bool,
     *     truncated: bool
     * }
     */
    public function aggregateCandidatesInBatches(
        array $candidates,
        int $range,
        string $sourceField,
        array $streamsFilter = [],
        int $chunkSize = GraylogDataService::BATCH_CANDIDATE_CHUNK,
        bool $includeRemoteIp = false
    ): array {
        $api = $this->api();
        $sources = [];
        $errors = [];
        $apiErrors = [];
        $errorApiErrors = [];
        $errorsAvailable = true;
        $truncated = false;
        $timerange = ['type' => 'relative', 'from' => $range];

        foreach (self::chunkCandidates($candidates, $chunkSize) as $chunk) {
            $clause = DeviceMatcher::buildDeviceQuery($chunk, $sourceField, false);
            if ($clause === '') {
                continue;
            }

            $limit = max(500, count($chunk) * 2);
            $agg = $api->aggregate($clause, $timerange, [$sourceField], ['count'], $streamsFilter, $limit);
            if (! empty($agg['error'])) {
                $apiErrors[] = 'Batched sources: '.$agg['error'];
            } else {
                $rows = $agg['rows'] ?? [];
                if (count($rows) >= $limit) {
                    $truncated = true;
                }
                foreach ($rows as $row) {
                    $src = trim((string) ($row[$sourceField] ?? ''));
                    if ($src !== '') {
                        self::mergeSourceCount($sources, $src, (int) ($row['count'] ?? 0));
                    }
                }
            }

            $errAgg = $api->aggregate('('.$clause.') AND level:<=3', $timerange, [$sourceField], ['count'], $streamsFilter, $limit);
            if (! empty($errAgg['error'])) {
                $errorApiErrors[] = 'Batched errors: '.$errAgg['error'];
                $errorsAvailable = false;
            } else {
                $errRows = $errAgg['rows'] ?? [];
                if (count($errRows) >= $limit) {
                    $errorsAvailable = false;
                }
                foreach ($errRows as $row) {
                    $src = trim((string) ($row[$sourceField] ?? ''));
                    if ($src !== '') {
                        self::mergeErrorCount($errors, $src, (int) ($row['count'] ?? 0));
                    }
                }
            }
        }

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
                if (! empty($ipRes['truncated'])) {
                    $truncated = true;
                }
                if (array_key_exists('errors_available', $ipRes) && ! $ipRes['errors_available']) {
                    $errorsAvailable = false;
                }
                foreach ($ipRes['api_errors'] as $err) {
                    $apiErrors[] = $err;
                }
                foreach ($ipRes['error_api_errors'] as $err) {
                    $errorApiErrors[] = $err;
                }
            }
        }

        return [
            'sources' => $sources,
            'errors' => $errors,
            'api_errors' => array_values(array_unique($apiErrors)),
            'error_api_errors' => array_values(array_unique($errorApiErrors)),
            'errors_available' => $errorsAvailable,
            'truncated' => $truncated,
        ];
    }

    /**
     * Background sync job (called by `php artisan graylog:sync-inventory`) that populates
     * the local cached source inventory and updates the rolling anomaly baseline.
     *
     * @return array<string, mixed>
     */
    public function syncSourceInventory(
        int $rangeSeconds = 3600,
        int $globalLimit = 5000,
        ?string $storePath = null,
        ?string $baselinePath = null,
        ?int $now = null,
        ?string $silenceStatePath = null,
        bool $resetSilence = false
    ): array {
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
        $streamsFilter = HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);

        $errors = [];
        $sourceCounts = [];
        $errorCounts = [];

        $timerange = ['type' => 'relative', 'from' => $range];
        $globalSources = $api->aggregate('*', $timerange, [$sourceField], ['count'], $streamsFilter, $limit);
        if (! empty($globalSources['error'])) {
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

        $globalErrors = $api->aggregate('level:<=3', $timerange, [$sourceField], ['count'], $streamsFilter, $limit);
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

        $devices = [];
        if (class_exists(Device::class)) {
            $devices = Device::query()
                ->where('disabled', 0)
                ->select(['device_id', 'hostname', 'sysName', 'ip', 'status', 'ignore', 'disabled', 'location_id'])
                ->orderBy('hostname')
                ->get()
                ->all();
        }

        $bulkMatches = DeviceMatcher::matchDevicesBulk($devices, $deviceMap, $matchAny);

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

        $errorsAvailable = empty($globalErrors['error']);
        $sourceQueryFailed = false;
        $batchTruncated = false;
        $failedBatches = 0;
        if ($unmatchedCandidates !== []) {
            $batched = $this->aggregateCandidatesInBatches($unmatchedCandidates, $range, $sourceField, $streamsFilter, GraylogDataService::BATCH_CANDIDATE_CHUNK, $matchAny);
            foreach ($batched['sources'] as $k => $info) {
                $sourceCounts[$k] = $info;
            }
            foreach ($batched['errors'] as $k => $cnt) {
                $errorCounts[$k] = $cnt;
            }
            foreach ($batched['api_errors'] as $err) {
                $errors[] = $err;
                $sourceQueryFailed = true;
                $failedBatches++;
            }
            foreach ($batched['error_api_errors'] ?? [] as $err) {
                $errors[] = $err;
            }
            $errorsAvailable = $errorsAvailable && ($batched['errors_available'] ?? true);
            if (! empty($batched['truncated'])) {
                $truncated = true;
                $batchTruncated = true;
                $sourceQueryFailed = true;
                $failedBatches++;
                $errors[] = 'One or more batched source aggregations hit their bucket limit and may be incomplete.';
            }
        }

        $complete = ! $sourceQueryFailed && ! $batchTruncated;
        $invMeta = [
            'complete' => $complete,
            'errors_available' => $errorsAvailable,
            'failed_batches' => $failedBatches,
            'url' => $api->baseUrl(),
            'default_streams' => $streamsFilter,
            'match_any_address' => $matchAny,
        ];
        $existingFreshComplete = ! $complete
            ? SourceInventoryStore::read($range, SourceInventoryStore::DEFAULT_MAX_AGE_SECONDS, $storePath, array_merge($invMeta, ['require_complete' => true]))
            : null;
        if ($existingFreshComplete !== null) {
            // Keep the last complete fresh inventory instead of overwriting it with an incomplete run.
            $written = true;
            $errors[] = 'Kept previous fresh complete source inventory because this sync run was incomplete.';
        } else {
            $written = SourceInventoryStore::write($range, $sourceField, $sourceCounts, $errorCounts, $truncated, $storePath, $invMeta);
            if (! $written) {
                $errors[] = 'Failed to write source inventory file to '.($storePath ?? SourceInventoryStore::defaultPath());
            }
        }

        // Optional adaptive log-silence monitoring (reuses collected counts; never breaks inventory sync).
        $silenceSummary = [
            'enabled' => false,
            'skipped' => false,
            'tracked' => 0,
            'learning' => 0,
            'silent' => 0,
            'not_monitored' => 0,
            'events_written' => 0,
            'events_failed' => 0,
            'flood_active' => false,
            'warning' => null,
        ];
        if (class_exists(LogSilenceMonitor::class) && LogSilenceMonitor::isEnabled()) {
            $silenceSummary['enabled'] = true;
            $savedSilence = ! $resetSilence ? LogSilenceMonitor::loadState($silenceStatePath) : [];
            $savedRange = isset($savedSilence['range_seconds']) && is_numeric($savedSilence['range_seconds'])
                ? (int) $savedSilence['range_seconds']
                : null;
            if ($sourceQueryFailed) {
                $silenceSummary['skipped'] = true;
                $silenceSummary['warning'] = 'Skipped log silence check because one or more Graylog source queries failed in this run.';
            } elseif (! $resetSilence && $savedRange !== null && $savedRange !== $range) {
                $silenceSummary['skipped'] = true;
                $silenceSummary['warning'] = sprintf(
                    'Skipped log silence check because --range=%d differs from saved state range (%d). Pass --reset-silence to restart learning with the new range.',
                    $range,
                    $savedRange
                );
            } else {
                try {
                    $regionalProfiles = class_exists(ServerRegistry::class) ? ServerRegistry::profiles() : [];
                    $regionalLocationMap = [];
                    foreach ($regionalProfiles as $prof) {
                        foreach ((array) ($prof['location_ids'] ?? []) as $locId) {
                            $regionalLocationMap[(int) $locId] = true;
                        }
                    }

                    $observations = [];
                    $devicesById = [];
                    foreach ($devices as $device) {
                        $devId = (int) $device->device_id;
                        $devicesById[$devId] = $device;
                        $matchMeta = $bulkMatches[$devId] ?? ['candidates' => [], 'suppressed_aliases' => []];
                        $cands = (array) ($matchMeta['candidates'] ?? []);
                        $suppressed = (array) ($matchMeta['suppressed_aliases'] ?? []);

                        $active = false;
                        foreach ($cands as $c) {
                            $ck = strtolower($c);
                            if (isset($sourceCounts[$ck]) && (int) ($sourceCounts[$ck]['count'] ?? 0) > 0) {
                                $active = true;
                                break;
                            }
                        }

                        $locId = (int) ($device->location_id ?? 0);
                        $onOtherServer = $locId > 0 && isset($regionalLocationMap[$locId]);
                        $isUp = ((int) ($device->status ?? 0)) === 1;
                        $isIgnored = ((int) ($device->ignore ?? 0)) !== 0;
                        $isDisabled = ((int) ($device->disabled ?? 0)) !== 0;
                        $eligible = $isUp && ! $isIgnored && ! $isDisabled && $cands !== [] && $suppressed === [] && ! $onOtherServer;

                        $observations[] = [
                            'device_id' => $devId,
                            'hostname' => (string) ($device->hostname ?? ''),
                            'active' => $active,
                            'eligible' => $eligible,
                            'disabled' => $isDisabled,
                            'candidates_hash' => LogSilenceMonitor::candidatesHash($cands),
                        ];
                    }

                    $silenceSummary = LogSilenceMonitor::run(
                        $observations,
                        $now ?? time(),
                        [
                            'config_fingerprint' => LogSilenceMonitor::configFingerprint(
                                $api->baseUrl(),
                                $sourceField,
                                $streamsFilter,
                                $matchAny,
                                $range
                            ),
                            'range_seconds' => $range,
                            'min_hours' => LogSilenceMonitor::minHours(),
                        ],
                        $silenceStatePath,
                        $devicesById
                    );
                } catch (Throwable $e) {
                    $safeMsg = class_exists(AiEvidenceService::class)
                        ? AiEvidenceService::redactSensitiveText($e->getMessage())
                        : $e->getMessage();
                    $silenceSummary['warning'] = 'Log silence check failed: '.$safeMsg;
                    if (class_exists(\Illuminate\Support\Facades\Log::class)) {
                        try {
                            \Illuminate\Support\Facades\Log::error('Graylog LogSilenceMonitor unexpected error', [
                                'exception' => $e::class,
                                'message' => $safeMsg,
                            ]);
                        } catch (Throwable) {
                            // Never fail inventory sync on logging failure
                        }
                    }
                }
            }
        }

        // Update rolling PatternAnalyzer baseline (redacted) preserving immutable first_seen timestamps.
        if (class_exists(PatternAnalyzer::class)) {
            $sampleRes = $api->searchMessages('level:<=4', ['type' => 'relative', 'from' => $range], 150, 0, $streamsFilter);
            if (empty($sampleRes['error']) && ! empty($sampleRes['rows'])) {
                $safeSample = class_exists(AiEvidenceService::class)
                    ? AiEvidenceService::sanitizeRowsForEvidence($sampleRes['rows'], 150)
                    : $sampleRes['rows'];
                $prevBase = PatternAnalyzer::loadBaseline($baselinePath, $range, $now);
                $nextBase = PatternAnalyzer::updateBaseline($safeSample, $prevBase, $now);
                PatternAnalyzer::saveBaseline($nextBase, $baselinePath, $range, $now);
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
            'complete' => $complete,
            'failed_batches' => $failedBatches,
            'path' => $storePath ?? SourceInventoryStore::defaultPath(),
            'errors' => $errors,
            'silence' => $silenceSummary,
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
     * @param array<int, Device> $devices
     * @return array<int, string>
     */
    private function resolveLocationNames(array $devices): array
    {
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

        return $locNames;
    }

    /**
     * @param array<int, Device> $devices
     * @param array<int, array<string, mixed>> $topDevices
     * @param array<int, array<string, mixed>> $silentDevices
     * @return array<int, array{location: string, total: int, logging: int, reachable_silent: int, coverage_pct: int}>
     */
    private function buildLocationCoverage(array $devices, array $topDevices, array $silentDevices, bool $sourceCollectionFailed, bool $incompleteAudit): array
    {
        $locNames = $this->resolveLocationNames($devices);
        $activeDeviceIds = [];
        foreach ($topDevices as $td) {
            $activeDeviceIds[(int) $td['device']->device_id] = true;
        }
        $silentDeviceIds = [];
        foreach ($silentDevices as $sd) {
            $silentDeviceIds[(int) $sd['device']->device_id] = true;
        }
        $locStats = [];
        foreach ($devices as $d) {
            $lid = (int) ($d->location_id ?? 0);
            $lname = $lid > 0 ? ($locNames[$lid] ?? "Location #{$lid}") : 'Unassigned';
            if (! isset($locStats[$lname])) {
                $locStats[$lname] = ['location' => $lname, 'total' => 0, 'logging' => 0, 'reachable_silent' => 0];
            }
            $locStats[$lname]['total']++;
            $devId = (int) $d->device_id;
            if (isset($activeDeviceIds[$devId])) {
                $locStats[$lname]['logging']++;
            } elseif (! $sourceCollectionFailed && ! $incompleteAudit && isset($silentDeviceIds[$devId]) && ((int) ($d->status ?? 0)) === 1) {
                $locStats[$lname]['reachable_silent']++;
            }
        }
        $locationCoverage = [];
        foreach ($locStats as $ls) {
            $ls['coverage_pct'] = $ls['total'] > 0 ? (int) round(($ls['logging'] / $ls['total']) * 100) : 0;
            $locationCoverage[] = $ls;
        }
        usort($locationCoverage, static fn (array $a, array $b): int => $a['coverage_pct'] <=> $b['coverage_pct'] ?: $b['total'] <=> $a['total']);

        return $locationCoverage;
    }
}
