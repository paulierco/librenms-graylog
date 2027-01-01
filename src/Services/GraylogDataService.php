<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Facade coordinating per-device logs, incident timelines, fleet audits,
 * global log explorer, and histogram/timerange utilities.
 *
 * Delegates to focused single-responsibility services while preserving
 * backwards-compatible signatures for controllers, commands, MCP tools, and tests.
 */
final class GraylogDataService
{
    public const LIVE_GLOBAL_LIMIT = 2000;
    public const BATCH_CANDIDATE_CHUNK = 120;
    public const LIVE_SUPPLEMENT_MAX_CANDIDATES = 1200;
    public const MAX_SEARCH_OFFSET = 10000;
    public const MAX_WINDOW_SECONDS = HistogramBuilder::MAX_WINDOW_SECONDS; // 30 days

    public const AUDIT_ACTIVE = 'active';
    public const AUDIT_SILENT = 'silent';
    public const AUDIT_GRAYLOG_UNAVAILABLE = 'graylog_unavailable';
    public const AUDIT_INCOMPLETE_RESULTS = 'incomplete_results';
    public const AUDIT_MAPPING_MISSING = 'mapping_missing';
    public const AUDIT_MAPPING_AMBIGUOUS = 'mapping_ambiguous';
    public const AUDIT_OTHER_SERVER = 'other_server';
    public const AUDIT_PERMISSION_DENIED = 'permission_denied';
    public const AUDIT_UNKNOWN = 'unknown';

    private readonly DeviceLogService $deviceLogs;
    private readonly TimelineService $timelines;
    private readonly FleetAuditService $fleetAudit;
    private readonly FleetExplorerService $fleetExplorer;

    public function __construct(
        private readonly ?GraylogClient $client = null,
        ?DeviceLogService $deviceLogs = null,
        ?TimelineService $timelines = null,
        ?FleetAuditService $fleetAudit = null,
        ?FleetExplorerService $fleetExplorer = null
    ) {
        $this->deviceLogs = $deviceLogs ?? new DeviceLogService($this->client);
        $this->timelines = $timelines ?? new TimelineService($this->client);
        $this->fleetAudit = $fleetAudit ?? new FleetAuditService($this->client, $this);
        $this->fleetExplorer = $fleetExplorer ?? new FleetExplorerService($this->client, $this);
    }

    /**
     * @return array<string, mixed>
     */
    public function deviceTabPayload(Device $device, Request $request): array
    {
        return $this->deviceLogs->deviceTabPayload($device, $request);
    }

    /**
     * @return array<string, mixed>
     */
    public function searchForDevice(Device $device, Request $request, bool $includeHistogram = true): array
    {
        return $this->deviceLogs->searchForDevice($device, $request, $includeHistogram);
    }

    /**
     * @return array<int, array{device_id: int, hostname: string, os: string}>
     */
    public function deviceNeighbors(Device $device, ?User $user): array
    {
        return $this->deviceLogs->deviceNeighbors($device, $user);
    }

    /**
     * @return array{ok: bool, error: string|null, events: array<int, array<string, mixed>>, counts: array<string, int>}
     */
    public function deviceTimeline(Device $device, Request $request): array
    {
        return $this->timelines->deviceTimeline($device, $request);
    }

    /**
     * @return array<string, mixed>
     */
    public function fleetOverview(?User $user, int $rangeSeconds = 3600, bool $refresh = false): array
    {
        return $this->fleetAudit->fleetOverview($user, $rangeSeconds, $refresh);
    }

    /**
     * @param array<int, string> $candidates
     * @param array<int, string> $streamsFilter
     * @return array{sources: array<string, array{source: string, count: int}>, errors: array<string, int>, api_errors: array<int, string>, truncated: bool}
     */
    public function aggregateCandidatesInBatches(
        array $candidates,
        int $range,
        string $sourceField,
        array $streamsFilter = [],
        int $chunkSize = self::BATCH_CANDIDATE_CHUNK,
        bool $includeRemoteIp = false
    ): array {
        return $this->fleetAudit->aggregateCandidatesInBatches($candidates, $range, $sourceField, $streamsFilter, $chunkSize, $includeRemoteIp);
    }

    /**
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
        return $this->fleetAudit->syncSourceInventory($rangeSeconds, $globalLimit, $storePath, $baselinePath, $now, $silenceStatePath, $resetSilence);
    }

    /**
     * @return array<string, mixed>
     */
    public function explorerFacets(?User $user): array
    {
        return $this->fleetExplorer->explorerFacets($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function searchFleet(?User $user, Request $request): array
    {
        return $this->fleetExplorer->searchFleet($user, $request);
    }

    /**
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
        return FleetAuditService::classifyDeviceAuditState($messages, $candidates, $sourceCollectionFailed, $incompleteResults, $suppressedAliases);
    }

    /**
     * @param array<int, string> $candidates
     * @return array<int, array<int, string>>
     */
    public static function chunkCandidates(array $candidates, int $chunkSize = self::BATCH_CANDIDATE_CHUNK): array
    {
        return FleetAuditService::chunkCandidates($candidates, $chunkSize);
    }

    /**
     * @param array<int, string> $streamsFilter
     */
    public static function cacheFingerprint(string $baseUrl, array $streamsFilter = [], string $sourceField = 'source'): string
    {
        return HistogramBuilder::cacheFingerprint($baseUrl, $streamsFilter, $sourceField);
    }

    /**
     * @return array{ok: bool, from: string, to: string, duration: int, error: string|null}
     */
    public static function validateAbsoluteTimerange(string $fromIso, string $toIso, int $maxDurationSeconds = self::MAX_WINDOW_SECONDS): array
    {
        return HistogramBuilder::validateAbsoluteTimerange($fromIso, $toIso, $maxDurationSeconds);
    }

    /**
     * @param array<string, array{source: string, count: int, variants?: array<int, string>}> $sourceCounts
     */
    public static function mergeSourceCount(array &$sourceCounts, string $src, int $count): void
    {
        FleetAuditService::mergeSourceCount($sourceCounts, $src, $count);
    }

    /**
     * @param array<string, int> $errorCounts
     */
    public static function mergeErrorCount(array &$errorCounts, string $src, int $count): void
    {
        FleetAuditService::mergeErrorCount($errorCounts, $src, $count);
    }

    /**
     * @param array<string, mixed> $timerange
     * @param array<int, string> $streams
     */
    public static function buildDeepLink(string $publicBaseUrl, string $query, array $timerange, array $streams = []): string
    {
        return HistogramBuilder::buildDeepLink($publicBaseUrl, $query, $timerange, $streams);
    }

    /**
     * @param array<int, array<string, mixed>> $aggRows
     * @param array<string, mixed> $effectiveTimerange
     * @return array{buckets: array<int, array<string, mixed>>, severity_totals: array<string, int>, bucket_seconds: int}
     */
    public static function buildHistogramFromAggregate(
        array $aggRows,
        array $effectiveTimerange = [],
        int $rangeSeconds = 3600,
        ?int $nowTs = null
    ): array {
        return HistogramBuilder::buildFromAggregate($aggRows, $effectiveTimerange, $rangeSeconds, $nowTs);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function buildHistogramFromRows(array $rows, int $rangeSeconds = 3600): array
    {
        return HistogramBuilder::buildFromRows($rows, $rangeSeconds);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{name: string, count: int, errors: int, warnings: int}>
     */
    public static function summarizeSubsystems(array $rows): array
    {
        return HistogramBuilder::summarizeSubsystems($rows);
    }

    /**
     * @param array<int, array<string, mixed>> $aggRows
     * @return array{error: int, warning: int, info: int, unknown: int, total: int}
     */
    public static function summarizeSeverityAggregate(array $aggRows): array
    {
        return HistogramBuilder::summarizeSeverityAggregate($aggRows);
    }

    /**
     * @return array<int, string>
     */
    public static function parseStreamList(string $csv): array
    {
        return HistogramBuilder::parseStreamList($csv);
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
            return [];
        }
    }
}
