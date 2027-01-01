<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Global Network Log Explorer: facet discovery and RBAC-scoped fleet log search
 * filtered by Location, Vendor/OS, Device Group, Device, Normalized Event Type, and Lucene query.
 */
final class FleetExplorerService
{
    public const MAX_SCOPE_NAMES = 500;
    public const MAX_NAMES_PER_DEVICE = 20;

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
     * Load filter facets (Locations, OSes, Device Groups, Normalized Events) strictly
     * scoped to the viewer's authorized LibreNMS devices.
     *
     * @return array<string, mixed>
     */
    public function explorerFacets(?User $user): array
    {
        $api = $this->api();
        $devices = $this->dataService !== null
            ? $this->dataService->authorizedDevices($user)
            : (new GraylogDataService($this->client))->authorizedDevices($user);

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
                // Chunk to stay safe even for 3,000+ authorized devices
                $seenGroups = [];
                foreach (array_chunk($deviceIds, 1000) as $chunk) {
                    $rows = DB::table('device_groups')
                        ->join('device_group_device', 'device_groups.id', '=', 'device_group_device.device_group_id')
                        ->whereIn('device_group_device.device_id', $chunk)
                        ->select(['device_groups.id', 'device_groups.name'])
                        ->distinct()
                        ->get();
                    foreach ($rows as $r) {
                        $seenGroups[(int) $r->id] = (string) $r->name;
                    }
                }
                asort($seenGroups, SORT_NATURAL | SORT_FLAG_CASE);
                foreach ($seenGroups as $gid => $gname) {
                    $deviceGroups[] = ['id' => $gid, 'name' => $gname];
                }
            } catch (Throwable) {
                // Ignore if device_groups table unavailable
            }
        }

        $settings = SettingsStore::all();

        return [
            'configured' => $api->isConfigured(),
            'isAdmin' => class_exists(PluginAuthorizer::class) && PluginAuthorizer::isAdmin($user),
            'canExport' => class_exists(PluginAuthorizer::class) && PluginAuthorizer::canExportLogs($user),
            'deviceTabEnabled' => (bool) SettingsStore::cfg('graylog_plugin.device_tab', true),
            'publicUrl' => HistogramBuilder::publicBaseUrl(),
            'locations' => $locations,
            'oses' => $oses,
            'deviceGroups' => $deviceGroups,
            'eventCatalog' => EventNormalizer::catalog(),
            'authorizedCount' => count($devices),
            'defaultRange' => max(300, min(2592000, (int) ($settings['default_range'] ?? 3600))),
            'defaultLimit' => max(10, min(250, (int) ($settings['default_limit'] ?? 50))),
            'settingsDefaultLimit' => max(10, min(250, (int) ($settings['default_limit'] ?? 50))),
        ];
    }

    /**
     * Global Network Log Explorer search across authorized LibreNMS devices.
     *
     * @return array<string, mixed>
     */
    public function searchFleet(?User $user, Request $request): array
    {
        $api = $this->api();
        if (! $api->isConfigured() || $user === null) {
            return $this->emptyResponse('Graylog 7 plugin is not configured or user is unauthorized.', false);
        }

        $settings = SettingsStore::all();
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $streams = HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));

        $authorizedDevices = $this->dataService !== null
            ? $this->dataService->authorizedDevices($user)
            : (new GraylogDataService($this->client))->authorizedDevices($user);

        // Identify locations routed to a regional (non-primary) Graylog server
        $regionalLocationMap = [];
        if (class_exists(ServerRegistry::class)) {
            foreach (ServerRegistry::profiles() as $prof) {
                foreach ((array) ($prof['location_ids'] ?? []) as $locId) {
                    $regionalLocationMap[(int) $locId] = true;
                }
            }
        }

        $locationId = (int) $request->query('location_id', 0);
        $osFilter = trim((string) $request->query('os', ''));
        $groupId = (int) $request->query('group_id', 0);
        $deviceIdFilter = (int) $request->query('device_id', 0);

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

        // Strict server-side authorization + facet filtering
        $filteredDevices = [];
        $otherServerCount = 0;
        foreach ($authorizedDevices as $d) {
            if ($deviceIdFilter > 0 && (int) $d->device_id !== $deviceIdFilter) {
                continue;
            }
            if ($locationId > 0 && (int) ($d->location_id ?? 0) !== $locationId) {
                continue;
            }
            if ($osFilter !== '' && strcasecmp((string) ($d->os ?? ''), $osFilter) !== 0) {
                continue;
            }
            if ($groupDeviceIds !== null && ! isset($groupDeviceIds[(int) $d->device_id])) {
                continue;
            }
            $devLocId = (int) ($d->location_id ?? 0);
            if ($devLocId > 0 && isset($regionalLocationMap[$devLocId])) {
                $otherServerCount++;
                continue;
            }
            $filteredDevices[] = $d;
        }

        if ($filteredDevices === []) {
            $resp = $this->emptyResponse(null, true);
            $resp['other_server_count'] = $otherServerCount;
            $resp['authorized_devices_count'] = count($authorizedDevices);

            return $resp;
        }

        $userQuery = trim((string) $request->query('q', ''));
        $validatedQuery = DeviceMatcher::validateUserQuery($userQuery);
        if (! $validatedQuery['ok']) {
            return $this->emptyResponse((string) ($validatedQuery['error'] ?? 'Invalid search query.'), false, count($filteredDevices));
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

        $fromIso = trim((string) $request->query('from', ''));
        $toIso = trim((string) $request->query('to', ''));
        $range = max(300, min(GraylogDataService::MAX_WINDOW_SECONDS, (int) $request->query('range', (int) ($settings['default_range'] ?? 3600))));

        if ($fromIso !== '' || $toIso !== '') {
            $absCheck = HistogramBuilder::validateAbsoluteTimerange($fromIso, $toIso, GraylogDataService::MAX_WINDOW_SECONDS);
            if (! $absCheck['ok']) {
                return $this->emptyResponse((string) ($absCheck['error'] ?? 'Invalid absolute time range.'), false, count($filteredDevices));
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

        $bulkMatches = DeviceMatcher::matchDevicesBulk($filteredDevices, $deviceMap, $matchAny);
        $sourceToDevice = [];
        $ambiguousByDevId = [];
        $orderedDeviceCands = [];
        $totalCandidatesCount = 0;

        foreach ($filteredDevices as $dev) {
            $id = (int) $dev->device_id;
            $meta = $bulkMatches[$id] ?? ['candidates' => [], 'suppressed_aliases' => []];
            $rawCands = $meta['candidates'] ?? [];
            $ambiguousByDevId[$id] = ! empty($meta['suppressed_aliases']);

            // Order each device's allowed (non-suppressed) candidates:
            // manual name, hostname, sysName, short names, primary IP, other IPs; capped at MAX_NAMES_PER_DEVICE.
            $ordered = self::orderDeviceCandidates($dev, $rawCands, $deviceMap, self::MAX_NAMES_PER_DEVICE);
            $orderedDeviceCands[] = ['device' => $dev, 'cands' => $ordered];
            $totalCandidatesCount += count($ordered);
        }

        // Fill device by device so every searched device has ALL its names (up to 20) in the query or none at all.
        $hasDeviceFilter = $locationId > 0 || $osFilter !== '' || $groupId > 0 || $deviceIdFilter > 0;
        $canViewGlobal = GraylogDataService::canViewGlobalFleet($user);
        $truncatedScope = false;
        $includesUnmanaged = false;
        $scopeWarning = null;
        $searchedDevicesCount = count($filteredDevices);
        $allCandidates = [];
        $seenCand = [];
        $searchedDevices = [];

        if (! $hasDeviceFilter && $canViewGlobal && $totalCandidatesCount > self::MAX_SCOPE_NAMES) {
            // Admin global search without device filter searches '*' so all devices (and unmanaged sources) are covered.
            $includesUnmanaged = true;
            $parts = [];
            if ($combinedUserQuery !== '') {
                $parts[] = '('.$combinedUserQuery.')';
            }
            if ($maxLevel !== null) {
                $parts[] = 'level:<='.$maxLevel;
            }
            $query = $parts !== [] ? implode(' AND ', $parts) : '*';
            foreach ($orderedDeviceCands as $entry) {
                $searchedDevices[] = $entry['device'];
                foreach ($entry['cands'] as $c) {
                    $k = strtolower($c);
                    if (! isset($sourceToDevice[$k])) {
                        $sourceToDevice[$k] = $entry['device'];
                    }
                }
            }
        } else {
            foreach ($orderedDeviceCands as $entry) {
                $dev = $entry['device'];
                $devCands = $entry['cands'];
                if ($devCands === []) {
                    continue;
                }
                // Calculate how many NEW names this device would add
                $newNames = [];
                foreach ($devCands as $c) {
                    $k = strtolower($c);
                    if (! isset($seenCand[$k])) {
                        $newNames[$k] = $c;
                    }
                }
                if (count($allCandidates) + count($newNames) > self::MAX_SCOPE_NAMES) {
                    $truncatedScope = true;
                    break;
                }
                foreach ($newNames as $k => $c) {
                    $seenCand[$k] = true;
                    $allCandidates[] = $c;
                }
                foreach ($devCands as $c) {
                    $k = strtolower($c);
                    if (! isset($sourceToDevice[$k])) {
                        $sourceToDevice[$k] = $dev;
                    }
                }
                $searchedDevices[] = $dev;
            }

            $searchedDevicesCount = count($searchedDevices);
            if ($truncatedScope) {
                $scopeWarning = sprintf(
                    'Only %d of %d devices were searched. Choose a location, system or group to search the rest.',
                    $searchedDevicesCount,
                    count($filteredDevices)
                );
            }

            $deviceClause = DeviceMatcher::buildDeviceQuery($allCandidates, $sourceField, $matchAny);
            if ($deviceClause === '') {
                return $this->emptyResponse(
                    'No unambiguous Graylog source identifiers could be resolved for the selected devices.',
                    false,
                    count($filteredDevices)
                );
            }
            $query = DeviceMatcher::composeQuery($deviceClause, $combinedUserQuery, $maxLevel);
            if ($query === '') {
                return $this->emptyResponse('Refused to execute an unscoped Graylog query.', false, count($filteredDevices));
            }
        }

        $deferFacets = $request->query('defer_facets') === '1';
        $facetsOnly = $request->query('facets_only') === '1';
        $skipPorts = $request->query('skip_ports') === '1';

        $runGraylog = static function () use ($api, $query, $timerange, $limit, $offset, $streams, $facetsOnly, $deferFacets, $page, $range): array {
            if ($facetsOnly) {
                $tsAgg = $api->aggregate($query, $timerange, ['timestamp', 'level'], ['count'], $streams, 2000);
                if ($tsAgg['error'] === null) {
                    $effRange = ! empty($tsAgg['effective_timerange']) ? $tsAgg['effective_timerange'] : $timerange;
                    $built = HistogramBuilder::buildFromAggregate($tsAgg['rows'], $effRange, $range);

                    return ['facets_ok' => true, 'histogram' => $built['buckets'], 'severity_totals' => $built['severity_totals'], 'total' => $built['severity_totals']['total'] ?? null, 'error' => null];
                }
                $lvlAgg = $api->aggregate($query, $timerange, ['level'], ['count'], $streams, 20);
                $sevTotals = ($lvlAgg['error'] === null && ! empty($lvlAgg['rows']))
                    ? HistogramBuilder::summarizeSeverityAggregate($lvlAgg['rows'])
                    : null;

                return ['facets_ok' => $sevTotals !== null, 'histogram' => [], 'severity_totals' => $sevTotals, 'total' => $sevTotals['total'] ?? null, 'error' => $sevTotals !== null ? null : (string) ($tsAgg['error'] ?? $lvlAgg['error'] ?? 'Aggregation unavailable.')];
            }

            $res = $api->searchMessages($query, $timerange, $limit, $offset, $streams);
            $total = $res['total'];
            $totalExact = is_int($total);
            $totalLabel = null;
            if ($res['error'] === null && ! $totalExact && ! $deferFacets) {
                $countRes = $api->countMessages($query, $timerange, $streams);
                if ($countRes['error'] === null && $countRes['count'] !== null) {
                    $total = $countRes['count'];
                    $totalExact = true;
                } elseif (count($res['rows']) === 0 && $page === 1) {
                    $total = 0;
                    $totalExact = true;
                } else {
                    $total = null;
                    $totalExact = false;
                    $totalLabel = (count($res['rows']) >= $limit ? $limit : max(1, count($res['rows']))).' or more';
                }
            }

            return ['res' => $res, 'total' => $total, 'total_exact' => $totalExact, 'total_label' => $totalLabel];
        };

        $slot = class_exists(CacheManager::class)
            ? CacheManager::withConcurrencyLimit('interactive', $runGraylog, 25)
            : ['acquired' => true, 'result' => $runGraylog()];

        if (! $slot['acquired']) {
            $busy = $this->emptyResponse('Graylog is busy, try again', false, count($filteredDevices));
            $busy['busy'] = true;

            return $busy;
        }

        $glData = is_array($slot['result']) ? $slot['result'] : $runGraylog();

        if ($facetsOnly) {
            return [
                'ok' => ! empty($glData['facets_ok']),
                'error' => $glData['error'] ?? null,
                'facets_only' => true,
                'histogram' => $glData['histogram'] ?? [],
                'severity_totals' => $glData['severity_totals'] ?? null,
                'total' => $glData['total'] ?? null,
                'total_exact' => ! empty($glData['facets_ok']),
            ];
        }

        $res = $glData['res'];
        $total = $glData['total'];
        $totalExact = (bool) $glData['total_exact'];
        $totalLabel = $glData['total_label'];

        $enrichedRows = [];
        $whichMap = [];
        $rowDeviceIds = [];
        foreach ($res['rows'] as $row) {
            $srcKey = strtolower(trim((string) ($row['source'] ?? '')));
            $ipKey = strtolower(trim((string) ($row['gl2_remote_ip'] ?? '')));
            $matchedDev = $sourceToDevice[$srcKey] ?? ($ipKey !== '' ? ($sourceToDevice[$ipKey] ?? null) : null);

            // Never leak messages belonging to unauthorized devices when a global query was used.
            if (! $canViewGlobal && $matchedDev === null) {
                continue;
            }
            if ($matchedDev === null && ! $hasDeviceFilter && $otherServerCount > 0) {
                // Skip rows outside authorized/primary inventory cleanly.
            }

            $devId = $matchedDev !== null ? (int) $matchedDev->device_id : null;
            $devHost = $matchedDev !== null ? (string) $matchedDev->hostname : null;
            $row['device_id'] = $devId;
            $row['device_hostname'] = $devHost;
            $row['device_os'] = $matchedDev !== null ? (string) ($matchedDev->os ?? '') : null;
            $row['device_url'] = $devId !== null ? (function_exists('url') ? url('/device/'.$devId) : '/device/'.$devId) : null;
            $row['name_ambiguous'] = $devId !== null && ! empty($ambiguousByDevId[$devId]);
            $enrichedRows[] = $row;

            if ($devId !== null) {
                $rowDeviceIds[$devId] = true;
                $ts = (string) ($row['timestamp'] ?? '');
                if (! isset($whichMap[$devId])) {
                    $whichMap[$devId] = [
                        'device_id' => $devId,
                        'hostname' => (string) $devHost,
                        'first_ts' => $ts,
                        'count' => 1,
                        'name_ambiguous' => $row['name_ambiguous'],
                    ];
                } else {
                    $whichMap[$devId]['count']++;
                    if ($ts !== '' && ($whichMap[$devId]['first_ts'] === '' || strcmp($ts, $whichMap[$devId]['first_ts']) < 0)) {
                        $whichMap[$devId]['first_ts'] = $ts;
                    }
                }
            }
        }

        // Sort "Which devices" by who reported it FIRST (ascending first_ts, tie-break by count desc).
        $whichDevices = array_values($whichMap);
        usort($whichDevices, static function (array $a, array $b): int {
            $cmp = strcmp((string) $a['first_ts'], (string) $b['first_ts']);

            return $cmp !== 0 ? $cmp : ($b['count'] <=> $a['count']);
        });

        // Load ports ONLY when not skipped (skip for export) and return ONLY ports actually referenced in the loaded rows.
        $portsByDevice = [];
        if (! $skipPorts && $rowDeviceIds !== [] && class_exists(DB::class)) {
            $haystacksByDev = [];
            foreach ($enrichedRows as $er) {
                $eid = $er['device_id'] ?? null;
                if ($eid === null) {
                    continue;
                }
                $fields = is_array($er['fields'] ?? null) ? $er['fields'] : [];
                $haystacksByDev[(int) $eid][] = implode(' ', [
                    (string) ($er['message'] ?? ''),
                    (string) ($er['interface'] ?? ''),
                    (string) ($fields['interface'] ?? ''),
                    (string) ($fields['port'] ?? ''),
                    (string) ($fields['ifName'] ?? ''),
                ]);
            }
            try {
                $pRows = DB::table('ports')
                    ->whereIn('device_id', array_keys($rowDeviceIds))
                    ->where('deleted', 0)
                    ->select(['device_id', 'port_id', 'ifName', 'ifDescr'])
                    ->get();
                foreach ($pRows as $pr) {
                    $name = trim((string) ($pr->ifName ?: $pr->ifDescr));
                    if ($name === '') {
                        continue;
                    }
                    $pidDev = (int) $pr->device_id;
                    $joined = implode("\n", $haystacksByDev[$pidDev] ?? []);
                    if ($joined === '' || stripos($joined, $name) === false) {
                        continue;
                    }
                    $safe = preg_quote($name, '/');
                    $pattern = preg_match('/^\d+$/', $name) === 1
                        ? '/\b(?:port|interface|intf)\s+'.$safe.'(?![A-Za-z0-9\/])/i'
                        : '/(^|[^A-Za-z0-9\/])'.$safe.'($|[^A-Za-z0-9\/])/i';
                    if (preg_match($pattern, $joined) === 1) {
                        $portsByDevice[(string) $pidDev][] = [
                            'port_id' => (int) $pr->port_id,
                            'name' => $name,
                        ];
                    }
                }
            } catch (Throwable) {
                // Ignore if ports table unavailable
            }
        }

        return [
            'ok' => $res['error'] === null,
            'error' => $res['error'],
            'rows' => $enrichedRows,
            'which_devices' => $whichDevices,
            'ports_by_device' => $portsByDevice,
            'total' => $total,
            'total_exact' => $totalExact,
            'total_label' => $totalLabel,
            'facets_deferred' => $deferFacets,
            'includes_unmanaged' => $includesUnmanaged,
            'matched_devices_count' => count($filteredDevices),
            'searched_devices_count' => $searchedDevicesCount,
            'authorized_devices_count' => count($authorizedDevices),
            'other_server_count' => $otherServerCount,
            'truncated_scope' => $truncatedScope,
            'scope_warning' => $scopeWarning,
            'scoped_candidates' => count($allCandidates),
            'total_candidates' => $totalCandidatesCount,
            'page' => $page,
            'limit' => $limit,
            'effective_timerange' => $res['effective_timerange'] ?? $timerange,
            'query' => $query,
            'deep_link' => HistogramBuilder::buildDeepLink(HistogramBuilder::publicBaseUrl(), $query, $timerange, $streams),
        ];
    }

    /**
     * Order a single device's allowed (non-suppressed) candidates:
     * manual name, hostname, sysName, short names, primary IP, other IPs — capped at $maxNames.
     *
     * @param array<int, string> $allowedCandidates
     * @param array<string, string|array<int, string>> $deviceMap
     * @return array<int, string>
     */
    private static function orderDeviceCandidates(Device $dev, array $allowedCandidates, array $deviceMap, int $maxNames): array
    {
        $allowedMap = [];
        foreach ($allowedCandidates as $c) {
            $trim = trim($c);
            if ($trim !== '') {
                $allowedMap[strtolower($trim)] = $trim;
            }
        }
        if ($allowedMap === []) {
            return [];
        }

        $ordered = [];
        $pushIfAllowed = static function (string $val) use (&$ordered, &$allowedMap, $maxNames): void {
            if (count($ordered) >= $maxNames) {
                return;
            }
            $clean = trim($val);
            if ($clean === '') {
                return;
            }
            $k = strtolower($clean);
            if (isset($allowedMap[$k])) {
                $ordered[] = $allowedMap[$k];
                unset($allowedMap[$k]);
            }
        };

        // 1. Manual device_map entry
        foreach ([(string) $dev->device_id, trim((string) ($dev->hostname ?? ''))] as $lk) {
            if ($lk !== '' && isset($deviceMap[$lk])) {
                $mapped = is_array($deviceMap[$lk]) ? $deviceMap[$lk] : [$deviceMap[$lk]];
                foreach ($mapped as $mv) {
                    $pushIfAllowed((string) $mv);
                }
            }
        }

        // 2. Hostname
        $host = trim((string) ($dev->hostname ?? ''));
        $pushIfAllowed($host);

        // 3. sysName
        $sys = trim((string) ($dev->sysName ?? ''));
        $pushIfAllowed($sys);

        // 4. Short names
        if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false && str_contains($host, '.')) {
            $pushIfAllowed(explode('.', $host, 2)[0]);
        }
        if ($sys !== '' && filter_var($sys, FILTER_VALIDATE_IP) === false && str_contains($sys, '.')) {
            $pushIfAllowed(explode('.', $sys, 2)[0]);
        }

        // 5. Primary IP
        $ip = DeviceMatcher::normalizeIp((string) ($dev->ip ?? ''));
        if ($ip !== null) {
            $pushIfAllowed($ip);
        }

        // 6. Other IPs / remaining allowed entries
        foreach ($allowedMap as $rem) {
            if (count($ordered) >= $maxNames) {
                break;
            }
            $ordered[] = $rem;
        }

        return $ordered;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyResponse(?string $error, bool $ok, int $matched = 0): array
    {
        return [
            'ok' => $ok,
            'error' => $error,
            'rows' => [],
            'which_devices' => [],
            'ports_by_device' => [],
            'total' => 0,
            'total_exact' => true,
            'total_label' => null,
            'matched_devices_count' => $matched,
            'searched_devices_count' => $matched,
            'authorized_devices_count' => $matched,
            'other_server_count' => 0,
            'truncated_scope' => false,
            'scoped_candidates' => 0,
            'total_candidates' => 0,
            'deep_link' => '',
        ];
    }
}
