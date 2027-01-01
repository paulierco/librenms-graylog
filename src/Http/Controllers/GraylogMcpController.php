<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PatternAnalyzer;

/**
 * Strictly read-only, RBAC-enforced MCP / Internal Tool API complementing `librenms-mcp`.
 *
 * Exposes bounded, secret-redacted evidence tools:
 * - search_device_logs
 * - search_site_logs
 * - get_log_patterns
 * - get_device_last_seen
 * - get_log_anomalies
 * - get_graylog_health
 * - get_related_network_events
 * - get_incident_timeline
 */
final class GraylogMcpController extends Controller
{
    public function tools(Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        return response()->json([
            'ok' => true,
            'read_only' => true,
            'tools' => [
                ['name' => 'search_device_logs', 'args' => ['device_id', 'range?', 'q?', 'level?', 'port_id?', 'limit?'], 'description' => 'Search bounded, secret-redacted Graylog logs for an authorized device.'],
                ['name' => 'search_site_logs', 'args' => ['location_id?', 'os?', 'group_id?', 'event_type?', 'range?', 'q?', 'limit?'], 'description' => 'Search bounded, secret-redacted Graylog logs across authorized devices in a site/group/OS.'],
                ['name' => 'get_log_patterns', 'args' => ['device_id', 'range?'], 'description' => 'Return fingerprinted recurring log patterns for an authorized device.'],
                ['name' => 'get_device_last_seen', 'args' => ['device_id', 'range?'], 'description' => 'Return the latest log timestamp and message count for an authorized device.'],
                ['name' => 'get_log_anomalies', 'args' => ['range?'], 'description' => 'Return statistically detected log anomalies across authorized devices.'],
                ['name' => 'get_graylog_health', 'args' => [], 'description' => 'Return Graylog cluster health, throughput, journal, buffer, and indexer status (admin/global-read).'],
                ['name' => 'get_related_network_events', 'args' => ['device_id', 'range?'], 'description' => 'Return normalized network events (interface.down, routing.bgp.down, etc.) for an authorized device.'],
                ['name' => 'get_incident_timeline', 'args' => ['device_id', 'range?'], 'description' => 'Return correlated Graylog + LibreNMS Alerts + Eventlog incident timeline for an authorized device.'],
            ],
        ]);
    }

    public function call(Request $request, GraylogDataService $dataService, GraylogClient $client): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $tool = trim((string) $request->input('tool', $request->query('tool', '')));
        $args = is_array($request->input('arguments')) ? $request->input('arguments') : $request->all();
        $range = max(300, min(86400, (int) ($args['range'] ?? 3600)));

        return match ($tool) {
            'search_device_logs' => $this->searchDeviceLogs($args, $range, $dataService),
            'search_site_logs' => $this->searchSiteLogs($request, $args, $range, $dataService),
            'get_log_patterns' => $this->getLogPatterns($args, $range, $dataService),
            'get_device_last_seen' => $this->getDeviceLastSeen($args, $range, $dataService),
            'get_log_anomalies' => $this->getLogAnomalies($request, $range, $dataService),
            'get_graylog_health' => $this->getGraylogHealth($request, $client),
            'get_related_network_events' => $this->getRelatedNetworkEvents($args, $range, $dataService),
            'get_incident_timeline' => $this->getIncidentTimeline($args, $range, $dataService),
            default => response()->json(['ok' => false, 'error' => "Unknown read-only tool: {$tool}"], 400),
        };
    }

    public function investigateDevice(Device $device, Request $request, AiEvidenceService $ai): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $range = max(300, min(86400, (int) $request->input('range', $request->query('range', 3600))));
        $question = trim((string) $request->input('question', $request->query('question', '')));
        $fromIso = trim((string) $request->input('from', $request->query('from', '')));
        $toIso = trim((string) $request->input('to', $request->query('to', '')));

        return response()->json($ai->investigateDevice($device, $question, $range, $fromIso, $toIso));
    }

    /** @param array<string, mixed> $args */
    private function authorizeDeviceArg(array $args): ?Device
    {
        $id = (int) ($args['device_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $device = Device::query()->where('device_id', $id)->first();
        if ($device === null) {
            return null;
        }
        Gate::authorize('view', $device);

        return $device;
    }

    /** @param array<string, mixed> $args */
    private function searchDeviceLogs(array $args, int $range, GraylogDataService $dataService): JsonResponse
    {
        $device = $this->authorizeDeviceArg($args);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Valid authorized device_id is required.'], 422);
        }

        $limit = max(1, min(50, (int) ($args['limit'] ?? 25)));
        $subReq = Request::create('/mcp', 'GET', [
            'range' => $range,
            'limit' => $limit,
            'q' => (string) ($args['q'] ?? ''),
            'level' => isset($args['level']) ? (string) $args['level'] : '',
            'port_id' => isset($args['port_id']) ? (string) $args['port_id'] : '',
        ]);
        $res = $dataService->searchForDevice($device, $subReq);

        return response()->json([
            'ok' => $res['ok'],
            'read_only' => true,
            'error' => $res['error'],
            'total' => $res['total'],
            'severity_totals' => $res['severity_totals'],
            'rows' => AiEvidenceService::sanitizeRowsForEvidence((array) ($res['rows'] ?? []), $limit),
        ]);
    }

    /** @param array<string, mixed> $args */
    private function searchSiteLogs(Request $request, array $args, int $range, GraylogDataService $dataService): JsonResponse
    {
        $limit = max(1, min(50, (int) ($args['limit'] ?? 25)));
        $subReq = Request::create('/mcp', 'GET', [
            'range' => $range,
            'limit' => $limit,
            'location_id' => (string) ($args['location_id'] ?? ''),
            'os' => (string) ($args['os'] ?? ''),
            'group_id' => (string) ($args['group_id'] ?? ''),
            'event_type' => (string) ($args['event_type'] ?? ''),
            'level' => isset($args['level']) ? (string) $args['level'] : '',
            'q' => (string) ($args['q'] ?? ''),
        ]);
        $res = $dataService->searchFleet($request->user(), $subReq);

        return response()->json([
            'ok' => $res['ok'],
            'read_only' => true,
            'error' => $res['error'],
            'matched_devices_count' => $res['matched_devices_count'],
            'total' => $res['total'],
            'rows' => AiEvidenceService::sanitizeRowsForEvidence((array) ($res['rows'] ?? []), $limit),
        ]);
    }

    /** @param array<string, mixed> $args */
    private function getLogPatterns(array $args, int $range, GraylogDataService $dataService): JsonResponse
    {
        $device = $this->authorizeDeviceArg($args);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Valid authorized device_id is required.'], 422);
        }

        $res = $dataService->searchForDevice($device, Request::create('/mcp', 'GET', ['range' => $range, 'limit' => 100]));
        $sanitized = AiEvidenceService::sanitizeRowsForEvidence((array) ($res['rows'] ?? []), 50);

        return response()->json([
            'ok' => $res['ok'],
            'read_only' => true,
            'patterns' => PatternAnalyzer::analyze($sanitized, []),
        ]);
    }

    /** @param array<string, mixed> $args */
    private function getDeviceLastSeen(array $args, int $range, GraylogDataService $dataService): JsonResponse
    {
        $device = $this->authorizeDeviceArg($args);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Valid authorized device_id is required.'], 422);
        }

        $res = $dataService->searchForDevice($device, Request::create('/mcp', 'GET', ['range' => $range, 'limit' => 1]));
        $first = $res['rows'][0] ?? null;

        return response()->json([
            'ok' => $res['ok'],
            'read_only' => true,
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'total_in_window' => is_int($res['total'] ?? null) ? $res['total'] : null,
            'last_seen_timestamp' => is_array($first) ? (string) ($first['timestamp'] ?? '') : null,
            'last_source' => is_array($first) ? (string) ($first['source'] ?? '') : null,
        ]);
    }

    private function getLogAnomalies(Request $request, int $range, GraylogDataService $dataService): JsonResponse
    {
        $overview = $dataService->fleetOverview($request->user(), $range);

        return response()->json([
            'ok' => ($overview['auditStatus'] ?? '') !== GraylogDataService::AUDIT_GRAYLOG_UNAVAILABLE,
            'read_only' => true,
            'audit_status' => $overview['auditStatus'] ?? 'ok',
            'anomalies' => $overview['anomalies'] ?? [],
        ]);
    }

    private function getGraylogHealth(Request $request, GraylogClient $client): JsonResponse
    {
        abort_unless(GraylogDataService::canViewGlobalFleet($request->user()), 403, 'Global fleet read privileges required.');

        return response()->json(array_merge(['read_only' => true], $client->clusterHealth()));
    }

    /** @param array<string, mixed> $args */
    private function getRelatedNetworkEvents(array $args, int $range, GraylogDataService $dataService): JsonResponse
    {
        $device = $this->authorizeDeviceArg($args);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Valid authorized device_id is required.'], 422);
        }

        $res = $dataService->searchForDevice($device, Request::create('/mcp', 'GET', ['range' => $range, 'limit' => 50]));
        $events = array_values(array_filter(
            AiEvidenceService::sanitizeRowsForEvidence((array) ($res['rows'] ?? []), 50),
            static fn (array $r): bool => ! empty($r['normalized_event'])
        ));

        return response()->json([
            'ok' => $res['ok'],
            'read_only' => true,
            'events' => $events,
        ]);
    }

    /** @param array<string, mixed> $args */
    private function getIncidentTimeline(array $args, int $range, GraylogDataService $dataService): JsonResponse
    {
        $device = $this->authorizeDeviceArg($args);
        if ($device === null) {
            return response()->json(['ok' => false, 'error' => 'Valid authorized device_id is required.'], 422);
        }

        $tl = $dataService->deviceTimeline($device, Request::create('/mcp', 'GET', ['range' => $range]));
        foreach ($tl['events'] as &$ev) {
            $ev['message'] = AiEvidenceService::redactSensitiveText((string) ($ev['message'] ?? ''));
        }
        unset($ev);

        return response()->json(array_merge(['read_only' => true], $tl));
    }
}
