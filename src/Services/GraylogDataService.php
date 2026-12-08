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
        $candidates = DeviceMatcher::candidatesForDevice($device);
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? true);
        $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);

        $streams = [];
        $streamsError = null;
        if ($api->isConfigured()) {
            $cacheTtl = (int) ($settings['cache_ttl'] ?? 30);
            $streamResult = $cacheTtl > 0
                ? Cache::remember('graylog_plugin:streams', $cacheTtl, static fn (): array => $api->listStreams())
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
        $candidates = DeviceMatcher::candidatesForDevice($device);
        $sourceField = (string) ($settings['source_field'] ?? 'source');
        $matchAny = (bool) ($settings['match_any_address'] ?? true);
        $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);

        $userQuery = trim((string) $request->query('q', ''));
        $levelRaw = $request->query('level', '');
        $maxLevel = ($levelRaw !== '' && is_numeric($levelRaw)) ? max(0, min(7, (int) $levelRaw)) : null;

        $composedQuery = DeviceMatcher::composeQuery($deviceClause, $userQuery, $maxLevel);

        $fromIso = trim((string) $request->query('from', ''));
        $toIso = trim((string) $request->query('to', ''));
        $range = max(300, min(2592000, (int) $request->query('range', (int) ($settings['default_range'] ?? 3600))));

        if ($fromIso !== '' && $toIso !== '') {
            $timerange = ['type' => 'absolute', 'from' => $fromIso, 'to' => $toIso];
        } else {
            $timerange = ['type' => 'relative', 'from' => $range];
        }

        $limit = max(10, min(250, (int) $request->query('limit', (int) ($settings['default_limit'] ?? 50))));
        $page = max(1, (int) $request->query('page', 1));
        $offset = ($page - 1) * $limit;

        $streamParam = trim((string) $request->query('stream', ''));
        $streams = $streamParam !== ''
            ? [$streamParam]
            : self::parseStreamList((string) ($settings['default_streams'] ?? ''));

        $result = $api->searchMessages($composedQuery, $timerange, $limit, $offset, $streams);
        $histogram = self::buildHistogramFromRows($result['rows'], $range);
        $subsystems = self::summarizeSubsystems($result['rows']);

        $severityTotals = null;
        if (($timerange['type'] ?? '') === 'relative' && $result['error'] === null) {
            $lvlAgg = $api->aggregate($composedQuery, $range, ['level'], ['count'], $streams, 20);
            if ($lvlAgg['error'] === null && ! empty($lvlAgg['rows'])) {
                $severityTotals = self::summarizeSeverityAggregate($lvlAgg['rows']);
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
            'shadowSources' => [],
            'streams' => [],
            'inputs' => [],
            'events' => [],
            'totals' => [
                'authorized_devices' => 0,
                'active_logging_devices' => 0,
                'silent_devices' => 0,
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

        $fetch = static function (string $key, callable $fn) use ($cacheTtl): mixed {
            if ($cacheTtl <= 0) {
                return $fn();
            }

            return Cache::remember($key, $cacheTtl, $fn);
        };

        $sourcesAgg = $fetch("graylog_plugin:agg:sources:{$range}:{$sourceField}", static fn (): array => $api->aggregate('*', $range, [$sourceField], ['count'], $streamsFilter, 500));
        $errorsAgg = $fetch("graylog_plugin:agg:errors:{$range}:{$sourceField}", static fn (): array => $api->aggregate('level:<=3', $range, [$sourceField], ['count'], $streamsFilter, 500));
        $eventsRes = $fetch("graylog_plugin:events:{$range}", static fn (): array => $api->searchEvents($range, 20));
        $streamsRes = $canViewGlobal ? $fetch('graylog_plugin:streams', static fn (): array => $api->listStreams()) : ['streams' => [], 'error' => null];
        $inputsRes = $canViewGlobal ? $fetch('graylog_plugin:inputs', static fn (): array => $api->listInputs()) : ['inputs' => [], 'error' => null];

        foreach (['sources' => $sourcesAgg, 'errors' => $errorsAgg, 'streams' => $streamsRes, 'inputs' => $inputsRes, 'events' => $eventsRes] as $label => $res) {
            if (! empty($res['error'])) {
                $base['errors'][] = ucfirst($label).': '.$res['error'];
            }
        }

        $base['streams'] = $canViewGlobal ? ($streamsRes['streams'] ?? []) : [];
        $base['inputs'] = $canViewGlobal ? ($inputsRes['inputs'] ?? []) : [];

        // Index Graylog counts by lowercase source key.
        $sourceCounts = [];
        foreach ($sourcesAgg['rows'] ?? [] as $row) {
            $src = trim((string) ($row[$sourceField] ?? ''));
            if ($src === '') {
                continue;
            }
            $cnt = (int) ($row['count'] ?? 0);
            $sourceCounts[strtolower($src)] = ['source' => $src, 'count' => $cnt];
        }

        $errorCounts = [];
        foreach ($errorsAgg['rows'] ?? [] as $row) {
            $src = trim((string) ($row[$sourceField] ?? ''));
            if ($src === '') {
                continue;
            }
            $errorCounts[strtolower($src)] = (int) ($row['count'] ?? 0);
        }

        // Load authorized LibreNMS devices and correlate with Graylog sources.
        $devices = $this->authorizedDevices($user);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? true);

        $matchedSourceKeys = [];
        $authorizedCandidateKeys = [];
        $topDevices = [];
        $silentDevices = [];
        $totalMessages = 0;
        $totalErrors = 0;

        foreach ($devices as $device) {
            $candidates = DeviceMatcher::candidatesFromArray([
                'device_id' => $device->device_id,
                'hostname' => (string) $device->hostname,
                'sysName' => (string) ($device->sysName ?? ''),
                'ip' => (string) ($device->ip ?? ''),
            ], $deviceMap, $matchAny);

            $devMessages = 0;
            $devErrors = 0;
            $matchedSources = [];

            foreach ($candidates as $cand) {
                $k = strtolower($cand);
                $authorizedCandidateKeys[$k] = true;
                if (isset($sourceCounts[$k])) {
                    $devMessages += $sourceCounts[$k]['count'];
                    $devErrors += $errorCounts[$k] ?? 0;
                    $matchedSources[] = $sourceCounts[$k]['source'];
                    $matchedSourceKeys[$k] = true;
                }
            }

            if ($devMessages > 0) {
                $totalMessages += $devMessages;
                $totalErrors += $devErrors;
                $topDevices[] = [
                    'device' => $device,
                    'messages' => $devMessages,
                    'errors' => $devErrors,
                    'matched_sources' => array_values(array_unique($matchedSources)),
                ];
            } else {
                $silentDevices[] = [
                    'device' => $device,
                    'candidates' => $candidates,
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
                        'source' => $info['source'],
                        'messages' => $info['count'],
                        'errors' => $errorCounts[$k] ?? 0,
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

        $base['topDevices'] = $topDevices;
        $base['silentDevices'] = $silentDevices;
        $base['shadowSources'] = $shadowSources;
        $base['totals'] = [
            'authorized_devices' => count($devices),
            'active_logging_devices' => count($topDevices),
            'silent_devices' => count($silentDevices),
            'shadow_sources' => count($shadowSources),
            'total_messages' => $totalMessages,
            'total_errors' => $totalErrors,
        ];

        return $base;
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
     * Bucket retrieved messages into a severity-stacked histogram (Emergency..Error, Warning, Info..Debug).
     * Automatically adapts bucket width to the actual timestamp span of the messages so high-volume
     * bursts render as multiple readable bars instead of a single flat block.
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
                $buckets[$slot] = ['bucket' => $label, 'error' => 0, 'warning' => 0, 'info' => 0, 'total' => 0];
            }

            $lvl = $row['level'] ?? 6;
            if (is_int($lvl) && $lvl <= 3) {
                $buckets[$slot]['error']++;
            } elseif (is_int($lvl) && $lvl === 4) {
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
        $out = ['error' => 0, 'warning' => 0, 'info' => 0, 'total' => 0];
        foreach ($aggRows as $row) {
            $cnt = (int) ($row['count'] ?? 0);
            $lvlRaw = $row['level'] ?? null;
            $lvl = is_numeric($lvlRaw) ? (int) $lvlRaw : 6;

            if ($lvl <= 3) {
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
