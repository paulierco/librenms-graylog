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
 * filtered by Location, Vendor/OS, Device Group, Normalized Event Type, and Lucene query.
 */
final class FleetExplorerService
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
            'publicUrl' => HistogramBuilder::publicBaseUrl(),
            'locations' => $locations,
            'oses' => $oses,
            'deviceGroups' => $deviceGroups,
            'eventCatalog' => EventNormalizer::catalog(),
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
            return ['ok' => false, 'error' => 'Graylog 7 plugin is not configured or user is unauthorized.', 'rows' => [], 'total' => 0, 'matched_devices_count' => 0, 'deep_link' => ''];
        }

        $settings = SettingsStore::all();
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $streams = HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));

        $devices = $this->dataService !== null
            ? $this->dataService->authorizedDevices($user)
            : (new GraylogDataService($this->client))->authorizedDevices($user);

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

        $range = max(300, min(GraylogDataService::MAX_WINDOW_SECONDS, (int) $request->query('range', 3600)));
        $timerange = ['type' => 'relative', 'from' => $range];
        $limit = max(10, min(250, (int) $request->query('limit', 50)));
        $maxPage = max(1, (int) floor(GraylogDataService::MAX_SEARCH_OFFSET / $limit) + 1);
        $page = max(1, min($maxPage, (int) $request->query('page', 1)));
        $offset = min(GraylogDataService::MAX_SEARCH_OFFSET, ($page - 1) * $limit);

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
        $canViewGlobal = GraylogDataService::canViewGlobalFleet($user);
        $truncatedScope = false;

        if (! $hasDeviceFilter && $canViewGlobal && count($allCandidates) > 150) {
            $parts = [];
            if ($combinedUserQuery !== '') {
                $parts[] = '('.$combinedUserQuery.')';
            }
            if ($maxLevel !== null) {
                $parts[] = 'level:<='.$maxLevel;
            }
            $query = $parts !== [] ? implode(' AND ', $parts) : '*';
        } else {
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
        $total = $res['total'];
        $totalExact = is_int($total);
        $totalLabel = null;
        if ($res['error'] === null && ! $totalExact) {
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
            'total' => $total,
            'total_exact' => $totalExact,
            'total_label' => $totalLabel,
            'matched_devices_count' => count($filteredDevices),
            'truncated_scope' => $truncatedScope,
            'scoped_candidates' => min(150, count($allCandidates)),
            'total_candidates' => count($allCandidates),
            'page' => $page,
            'limit' => $limit,
            'query' => $query,
            'deep_link' => HistogramBuilder::buildDeepLink(HistogramBuilder::publicBaseUrl(), $query, $timerange, $streams),
        ];
    }
}
