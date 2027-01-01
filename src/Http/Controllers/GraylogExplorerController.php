<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Global Network Log Explorer controller — cross-device log search & export
 * strictly scoped to the viewer's authorized LibreNMS devices.
 */
final class GraylogExplorerController extends Controller
{
    public function index(Request $request, GraylogDataService $service): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $facets = $service->explorerFacets($request->user());
        $facets['initialQuery'] = trim((string) $request->query('q', ''));
        $facets['initialLocationId'] = (int) $request->query('location_id', 0);
        $facets['initialOs'] = trim((string) $request->query('os', ''));
        $facets['initialGroupId'] = (int) $request->query('group_id', 0);
        $facets['initialEventType'] = trim((string) $request->query('event_type', ''));
        $facets['initialLevel'] = trim((string) $request->query('level', ''));
        $facets['initialDeviceId'] = (int) $request->query('device_id', 0);
        $facets['initialRange'] = max(300, min(2592000, (int) $request->query('range', (int) ($facets['defaultRange'] ?? 3600))));
        $facets['initialFrom'] = trim((string) $request->query('from', ''));
        $facets['initialTo'] = trim((string) $request->query('to', ''));
        $facets['initialLimit'] = max(10, min(250, (int) $request->query('limit', (int) ($facets['defaultLimit'] ?? 50))));

        return view(GraylogServiceProvider::CONFIG_KEY.'::explorer.index', $facets);
    }

    public function search(Request $request, GraylogDataService $service): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $payload = $service->searchFleet($request->user(), $request);
        $status = $payload['ok'] ? 200 : (! empty($payload['busy']) ? 503 : 422);

        return response()->json($payload, $status);
    }

    public function export(Request $request, GraylogDataService $service): StreamedResponse|JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);
        abort_unless(PluginAuthorizer::canExportLogs($request->user()), 403, 'Log export permission required.');

        $format = strtolower((string) $request->query('format', 'csv'));
        $maxRows = max(10, min(1000, (int) SettingsStore::cfg('graylog_plugin.max_export_rows', 250)));

        $baseQuery = $request->query();
        $fromIso = trim((string) ($baseQuery['from'] ?? ''));
        $toIso = trim((string) ($baseQuery['to'] ?? ''));
        if ($fromIso === '' && $toIso === '') {
            // Freeze relative window once before page 1 so paginated exports never drift.
            $defaultRange = (int) SettingsStore::get('default_range', 3600);
            $rangeSec = max(300, min(GraylogDataService::MAX_WINDOW_SECONDS, (int) ($baseQuery['range'] ?? $defaultRange)));
            $nowTs = time();
            $baseQuery['from'] = gmdate('Y-m-d\TH:i:s.000\Z', $nowTs - $rangeSec);
            $baseQuery['to'] = gmdate('Y-m-d\TH:i:s.000\Z', $nowTs);
            unset($baseQuery['range']);
        }

        $pageSize = 250;
        $rows = [];
        $payload = ['query' => '', 'total' => 0];
        $maxPages = (int) ceil($maxRows / $pageSize);
        for ($page = 1; $page <= $maxPages; $page++) {
            $subReq = Request::create('/explorer/export', 'GET', array_merge($baseQuery, [
                'limit' => $pageSize,
                'page' => $page,
                'defer_facets' => '1',
                'skip_ports' => '1',
            ]));
            $subReq->setUserResolver(static fn () => $request->user());
            $pagePayload = $service->searchFleet($request->user(), $subReq);
            if (empty($pagePayload['ok'])) {
                return response()->json([
                    'ok' => false,
                    'error' => (string) ($pagePayload['error'] ?? "Graylog explorer export failed on page {$page}."),
                ], 502);
            }
            if ($page === 1) {
                $payload = $pagePayload;
            }
            $batch = is_array($pagePayload['rows'] ?? null) ? $pagePayload['rows'] : [];
            foreach ($batch as $r) {
                $rows[] = $r;
            }
            if (count($batch) < $pageSize || count($rows) >= $maxRows) {
                break;
            }
        }
        $rows = array_slice($rows, 0, $maxRows);

        if ($format === 'json') {
            $safeRows = array_map(static function (array $row): array {
                $row['message'] = AiEvidenceService::redactSensitiveText((string) ($row['message'] ?? ''));
                $row['fields'] = AiEvidenceService::redactFields(is_array($row['fields'] ?? null) ? $row['fields'] : []);

                return $row;
            }, $rows);

            return response()->json([
                'query' => $payload['query'] ?? '',
                'total' => count($safeRows),
                'searched_devices_count' => $payload['searched_devices_count'] ?? 0,
                'matched_devices_count' => $payload['matched_devices_count'] ?? 0,
                'truncated_scope' => ! empty($payload['truncated_scope']),
                'scope_warning' => $payload['scope_warning'] ?? null,
                'messages' => $safeRows,
            ], 200, [
                'Content-Disposition' => 'attachment; filename="graylog-explorer.json"',
            ]);
        }

        return response()->streamDownload(static function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['timestamp', 'device', 'source', 'gl2_remote_ip', 'level', 'level_name', 'event', 'subsystem', 'facility', 'message', 'fields_json'], ',', '"', '\\');
            foreach ($rows as $row) {
                $safeMsg = AiEvidenceService::redactSensitiveText((string) ($row['message'] ?? ''));
                $safeFields = AiEvidenceService::redactFields(is_array($row['fields'] ?? null) ? $row['fields'] : []);
                fputcsv($out, [
                    PluginAuthorizer::csvSafeCell($row['timestamp'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['device_hostname'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['source'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['gl2_remote_ip'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['level'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['level_name'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['normalized_event'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['subsystem'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['facility'] ?? ''),
                    PluginAuthorizer::csvSafeCell($safeMsg),
                    PluginAuthorizer::csvSafeCell(json_encode($safeFields, JSON_UNESCAPED_SLASHES) ?: '{}'),
                ], ',', '"', '\\');
            }
            fclose($out);
        }, 'graylog-explorer.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
