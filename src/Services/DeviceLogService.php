<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Per-device Graylog tab payload, scoped log search + histogram,
 * and RBAC-filtered LLDP/CDP neighbor discovery.
 */
final class DeviceLogService
{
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
        $profile = ($this->client === null && class_exists(ServerRegistry::class))
            ? ServerRegistry::profileForDevice($device)
            : null;
        $api = $this->api($device);
        $matchInfo = DeviceMatcher::matchDevice($device);
        $candidates = $matchInfo['candidates'];
        $sourceField = $profile !== null
            ? (string) ($profile['source_field'] ?? 'source')
            : (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);
        $defaultStreams = $profile !== null
            ? HistogramBuilder::parseStreamList((string) ($profile['default_streams'] ?? ''))
            : HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));
        $canViewGlobal = GraylogDataService::canViewGlobalFleet($request->user());

        $streams = [];
        $streamsError = null;
        if ($api->isConfigured() && ($canViewGlobal || $defaultStreams !== [])) {
            $cacheTtl = (int) ($settings['cache_ttl'] ?? 30);
            $fp = HistogramBuilder::cacheFingerprint($api->baseUrl(), $defaultStreams, $sourceField);
            $streamResult = $cacheTtl > 0
                ? CacheManager::remember("{$fp}:streams", $cacheTtl, static fn (): array => $api->listStreams())
                : $api->listStreams();
            $allStreams = $streamResult['streams'] ?? [];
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

        $settingsDefaultLimit = max(10, min(250, (int) ($settings['default_limit'] ?? 50)));
        $defaultRange = max(300, min(2592000, (int) $request->query('range', (int) ($settings['default_range'] ?? 3600))));
        $defaultLimit = max(10, min(250, (int) $request->query('limit', $settingsDefaultLimit)));

        $selectedPortId = (int) $request->query('port_id', 0);
        $devicePorts = [];
        $seenPortIds = [];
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
                        $pid = (int) $pr->port_id;
                        $seenPortIds[$pid] = true;
                        $devicePorts[] = [
                            'port_id' => $pid,
                            'name' => $name,
                            'alias' => trim((string) ($pr->ifAlias ?? '')),
                            'oper' => (string) ($pr->ifOperStatus ?? ''),
                        ];
                    }
                }
                if ($selectedPortId > 0 && ! isset($seenPortIds[$selectedPortId])) {
                    $selRow = DB::table('ports')
                        ->where('device_id', $device->device_id)
                        ->where('port_id', $selectedPortId)
                        ->select(['port_id', 'ifName', 'ifDescr', 'ifAlias', 'ifOperStatus'])
                        ->first();
                    if ($selRow !== null) {
                        $selName = trim((string) ($selRow->ifName ?: $selRow->ifDescr));
                        if ($selName !== '') {
                            array_unshift($devicePorts, [
                                'port_id' => (int) $selRow->port_id,
                                'name' => $selName,
                                'alias' => trim((string) ($selRow->ifAlias ?? '')),
                                'oper' => (string) ($selRow->ifOperStatus ?? ''),
                            ]);
                        }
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
            'defaultRange' => $defaultRange,
            'defaultLimit' => $defaultLimit,
            'settingsDefaultLimit' => $settingsDefaultLimit,
            'defaultStreams' => $defaultStreams,
            'quickFilters' => DeviceMatcher::quickFiltersForOs(
                $device->os ?? null,
                (array) ($settings['custom_filters'] ?? []),
                (bool) ($settings['show_builtin_filters'] ?? true)
            ),
            'eventCatalog' => EventNormalizer::catalog(),
            'publicUrl' => $profile !== null
                ? GraylogClient::normalizeBaseUrl((string) ($profile['public_url'] ?? $profile['url'] ?? ''))
                : HistogramBuilder::publicBaseUrl(),
        ];
    }

    /**
     * Execute a device-scoped Graylog 7 search + full-window severity histogram.
     *
     * @return array<string, mixed>
     */
    public function searchForDevice(Device $device, Request $request, bool $includeHistogram = true): array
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
        $profile = ($this->client === null && class_exists(ServerRegistry::class))
            ? ServerRegistry::profileForDevice($device)
            : null;
        $matchInfo = DeviceMatcher::matchDevice($device);
        $candidates = $matchInfo['candidates'];
        $sourceField = $profile !== null
            ? (string) ($profile['source_field'] ?? 'source')
            : (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);

        // Fail closed: an unresolved device must never execute an unrestricted Graylog query.
        if ($candidates === [] || trim($deviceClause) === '') {
            return $this->emptyErrorResponse(
                'No unambiguous Graylog source identifiers could be resolved for this device. Add an explicit device_map entry in Settings.'
            );
        }

        $userQuery = trim((string) $request->query('q', ''));
        $validatedQuery = DeviceMatcher::validateUserQuery($userQuery);
        if (! $validatedQuery['ok']) {
            return $this->emptyErrorResponse((string) ($validatedQuery['error'] ?? 'Invalid search query.'));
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
            return $this->emptyErrorResponse('Refused to execute an unscoped Graylog query.');
        }

        $fromIso = trim((string) $request->query('from', ''));
        $toIso = trim((string) $request->query('to', ''));
        $range = max(300, min(GraylogDataService::MAX_WINDOW_SECONDS, (int) $request->query('range', (int) ($settings['default_range'] ?? 3600))));

        if ($fromIso !== '' || $toIso !== '') {
            $absCheck = HistogramBuilder::validateAbsoluteTimerange($fromIso, $toIso, GraylogDataService::MAX_WINDOW_SECONDS);
            if (! $absCheck['ok']) {
                return $this->emptyErrorResponse((string) ($absCheck['error'] ?? 'Invalid absolute time range.'));
            }
            $timerange = ['type' => 'absolute', 'from' => $absCheck['from'], 'to' => $absCheck['to']];
            $range = (int) $absCheck['duration'];
        } else {
            $timerange = ['type' => 'relative', 'from' => $range];
        }

        $limit = max(10, min(250, (int) $request->query('limit', (int) ($settings['default_limit'] ?? 50))));
        $maxPage = max(1, (int) floor(GraylogDataService::MAX_SEARCH_OFFSET / $limit) + 1);
        $page = max(1, min($maxPage, (int) $request->query('page', 1)));
        $offset = min(GraylogDataService::MAX_SEARCH_OFFSET, ($page - 1) * $limit);

        $streamParam = trim((string) $request->query('stream', ''));
        $defaultStreams = $profile !== null
            ? HistogramBuilder::parseStreamList((string) ($profile['default_streams'] ?? ''))
            : HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));
        if ($streamParam !== '') {
            if ($defaultStreams !== [] && ! in_array($streamParam, $defaultStreams, true)) {
                return $this->emptyErrorResponse('Requested stream is outside the configured allowed streams.');
            }
            $streams = [$streamParam];
        } else {
            $streams = $defaultStreams;
        }

        $deferFacets = $request->query('defer_facets') === '1';
        $facetsOnly = $request->query('facets_only') === '1';
        $effectiveIncludeHistogram = $includeHistogram && ! $deferFacets;

        $slot = class_exists(CacheManager::class)
            ? CacheManager::withConcurrencyLimit('interactive', static function () use ($api, $composedQuery, $timerange, $limit, $offset, $streams, $effectiveIncludeHistogram, $facetsOnly): array {
                $result = $facetsOnly ? null : $api->searchMessages($composedQuery, $timerange, $limit, $offset, $streams);
                $tsAgg = null;
                $lvlAgg = null;
                if (($facetsOnly || ($effectiveIncludeHistogram && $result !== null && $result['error'] === null))) {
                    $tsAgg = $api->aggregate($composedQuery, $timerange, ['timestamp', 'level'], ['count'], $streams, 2000);
                    if ($tsAgg['error'] !== null) {
                        $lvlAgg = $api->aggregate($composedQuery, $timerange, ['level'], ['count'], $streams, 20);
                    }
                }

                return ['result' => $result, 'tsAgg' => $tsAgg, 'lvlAgg' => $lvlAgg];
            }, 25)
            : ['acquired' => true, 'result' => null];

        if (! $slot['acquired']) {
            return $this->emptyErrorResponse(
                'Graylog interactive query concurrency limit reached. Please retry in a few seconds.',
                $composedQuery
            );
        }

        if (is_array($slot['result'])) {
            $result = $slot['result']['result'];
            $tsAgg = $slot['result']['tsAgg'];
            $lvlAgg = $slot['result']['lvlAgg'];
        } else {
            $result = $facetsOnly ? null : $api->searchMessages($composedQuery, $timerange, $limit, $offset, $streams);
            $tsAgg = null;
            $lvlAgg = null;
        }

        if ($facetsOnly) {
            if ($tsAgg === null) {
                $tsAgg = $api->aggregate($composedQuery, $timerange, ['timestamp', 'level'], ['count'], $streams, 2000);
            }
            if ($tsAgg['error'] === null) {
                $effRange = ! empty($tsAgg['effective_timerange']) ? $tsAgg['effective_timerange'] : $timerange;
                $built = HistogramBuilder::buildFromAggregate($tsAgg['rows'], $effRange, $range);

                return [
                    'ok' => true,
                    'error' => null,
                    'facets_only' => true,
                    'histogram' => $built['buckets'],
                    'histogram_source' => 'server',
                    'severity_totals' => $built['severity_totals'],
                    'total' => $built['severity_totals']['total'] ?? null,
                    'effective_timerange' => $effRange,
                    'query' => $composedQuery,
                ];
            }
            if ($lvlAgg === null) {
                $lvlAgg = $api->aggregate($composedQuery, $timerange, ['level'], ['count'], $streams, 20);
            }
            $sevTotals = ($lvlAgg['error'] === null && ! empty($lvlAgg['rows']))
                ? HistogramBuilder::summarizeSeverityAggregate($lvlAgg['rows'])
                : null;

            return [
                'ok' => $sevTotals !== null,
                'error' => $sevTotals !== null ? null : (string) ($tsAgg['error'] ?? $lvlAgg['error'] ?? 'Aggregation unavailable.'),
                'facets_only' => true,
                'histogram' => [],
                'histogram_source' => 'unavailable',
                'severity_totals' => $sevTotals,
                'total' => $sevTotals['total'] ?? null,
                'effective_timerange' => $timerange,
                'query' => $composedQuery,
            ];
        }

        $subsystems = HistogramBuilder::summarizeSubsystems($result['rows']);

        $histogram = [];
        $severityTotals = null;
        $histogramSource = $effectiveIncludeHistogram ? 'server' : ($deferFacets ? 'deferred' : 'skipped');

        if ($effectiveIncludeHistogram && $result['error'] === null) {
            if ($tsAgg === null) {
                $tsAgg = $api->aggregate($composedQuery, $timerange, ['timestamp', 'level'], ['count'], $streams, 2000);
            }

            if ($tsAgg['error'] === null) {
                $effRange = ! empty($tsAgg['effective_timerange'])
                    ? $tsAgg['effective_timerange']
                    : $result['effective_timerange'];
                $built = HistogramBuilder::buildFromAggregate($tsAgg['rows'], $effRange, $range);
                $histogram = $built['buckets'];
                $severityTotals = $built['severity_totals'];
            } else {
                $histogramSource = 'page_fallback';
                $histogram = HistogramBuilder::buildFromRows($result['rows'], $range);
                if ($lvlAgg === null) {
                    $lvlAgg = $api->aggregate($composedQuery, $timerange, ['level'], ['count'], $streams, 20);
                }
                if ($lvlAgg['error'] === null && ! empty($lvlAgg['rows'])) {
                    $severityTotals = HistogramBuilder::summarizeSeverityAggregate($lvlAgg['rows']);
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
            'facets_deferred' => $deferFacets,
            'effective_timerange' => $result['effective_timerange'],
            'histogram' => $histogram,
            'histogram_source' => $histogramSource,
            'subsystems' => $subsystems,
            'severity_totals' => $severityTotals,
            'suppressed_aliases' => $matchInfo['suppressed_aliases'] ?? [],
            'query' => $composedQuery,
            'deep_link' => HistogramBuilder::buildDeepLink(
                $profile !== null
                    ? GraylogClient::normalizeBaseUrl((string) ($profile['public_url'] ?? $profile['url'] ?? ''))
                    : HistogramBuilder::publicBaseUrl(),
                $composedQuery,
                $timerange,
                $streams
            ),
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

    /**
     * @return array<string, mixed>
     */
    private function emptyErrorResponse(string $error, string $query = ''): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'rows' => [],
            'total' => 0,
            'histogram' => [],
            'subsystems' => [],
            'severity_totals' => ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0],
            'query' => $query,
            'deep_link' => '',
        ];
    }
}
