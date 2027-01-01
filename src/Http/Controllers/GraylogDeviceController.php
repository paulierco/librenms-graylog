<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Enum\Severity;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\HistogramBuilder;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\ServerRegistry;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use LibreNMS\Plugins\Graylog\Tabs\GraylogTab;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class GraylogDeviceController extends Controller
{
    public function show(Device $device, Request $request, GraylogTab $tab): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);
        abort_unless($tab->visible($device), 403);

        return view('device.tabs.graylog7', $tab->data($device, $request));
    }

    public function search(Device $device, Request $request, GraylogDataService $service): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        return response()->json($service->searchForDevice($device, $request));
    }

    public function timeline(Device $device, Request $request, GraylogDataService $service): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        return response()->json($service->deviceTimeline($device, $request));
    }

    public function export(Device $device, Request $request, GraylogDataService $service): StreamedResponse|JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);
        abort_unless(PluginAuthorizer::canExportLogs($request->user()), 403, 'Log export permission required.');

        $format = strtolower((string) $request->query('format', 'csv'));
        $maxRows = max(10, min(1000, (int) SettingsStore::cfg('graylog_plugin.max_export_rows', 250)));

        $baseQuery = $request->query();
        $fromIso = trim((string) ($baseQuery['from'] ?? ''));
        $toIso = trim((string) ($baseQuery['to'] ?? ''));
        if ($fromIso === '' && $toIso === '') {
            // Freeze relative range to a single absolute window once before page 1 so pagination never drifts.
            $defaultRange = (int) SettingsStore::get('default_range', 3600);
            $rangeSec = max(300, min(GraylogDataService::MAX_WINDOW_SECONDS, (int) ($baseQuery['range'] ?? $defaultRange)));
            $nowTs = time();
            $baseQuery['from'] = gmdate('Y-m-d\TH:i:s.000\Z', $nowTs - $rangeSec);
            $baseQuery['to'] = gmdate('Y-m-d\TH:i:s.000\Z', $nowTs);
            unset($baseQuery['range']);
        }

        // Always fetch fixed 250-row pages so offsets ((page - 1) * 250) never overlap or skip rows, then trim.
        $pageSize = 250;
        $rows = [];
        $payload = ['query' => '', 'total' => 0];
        $maxPages = (int) ceil($maxRows / $pageSize);
        for ($page = 1; $page <= $maxPages; $page++) {
            $subReq = Request::create('/export', 'GET', array_merge($baseQuery, [
                'limit' => $pageSize,
                'page' => $page,
            ]));
            $subReq->setUserResolver(static fn () => $request->user());
            $pagePayload = $service->searchForDevice($device, $subReq, false);
            if (empty($pagePayload['ok'])) {
                return response()->json([
                    'ok' => false,
                    'error' => (string) ($pagePayload['error'] ?? "Graylog export failed on page {$page}."),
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

            $exportTotal = $payload['total'] ?? null;
            $exportTotalExact = is_int($exportTotal);
            $exportTotalLabel = null;
            if (! $exportTotalExact && ($payload['query'] ?? '') !== '') {
                $profile = class_exists(ServerRegistry::class) ? ServerRegistry::profileForDevice($device) : null;
                $defaultStreams = $profile !== null
                    ? HistogramBuilder::parseStreamList((string) ($profile['default_streams'] ?? ''))
                    : HistogramBuilder::parseStreamList((string) SettingsStore::get('default_streams', ''));
                $streamParam = trim((string) ($baseQuery['stream'] ?? ''));
                $streams = $streamParam !== '' ? [$streamParam] : $defaultStreams;
                $exportTimerange = ! empty($payload['effective_timerange']) && is_array($payload['effective_timerange'])
                    ? array_merge(['type' => 'absolute'], $payload['effective_timerange'])
                    : ['type' => 'absolute', 'from' => (string) ($baseQuery['from'] ?? ''), 'to' => (string) ($baseQuery['to'] ?? '')];
                $countClient = class_exists(ServerRegistry::class) ? ServerRegistry::clientForDevice($device) : new \LibreNMS\Plugins\Graylog\Services\GraylogClient();
                $countRes = $countClient->countMessages((string) $payload['query'], $exportTimerange, $streams);
                if ($countRes['error'] === null && $countRes['count'] !== null) {
                    $exportTotal = $countRes['count'];
                    $exportTotalExact = true;
                } elseif (count($safeRows) === 0) {
                    $exportTotal = 0;
                    $exportTotalExact = true;
                } else {
                    $exportTotal = null;
                    $exportTotalExact = false;
                    $exportTotalLabel = count($safeRows).' or more';
                }
            }

            $jsonBody = [
                'device' => $device->hostname,
                'query' => $payload['query'] ?? '',
                'total' => $exportTotal,
                'total_exact' => $exportTotalExact,
                'messages' => $safeRows,
            ];
            if ($exportTotalLabel !== null) {
                $jsonBody['total_label'] = $exportTotalLabel;
            }

            return response()->json($jsonBody, 200, [
                'Content-Disposition' => 'attachment; filename="graylog-'.preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $device->hostname).'.json"',
            ]);
        }

        $filename = 'graylog-'.preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $device->hostname).'.csv';

        return response()->streamDownload(static function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['timestamp', 'source', 'gl2_remote_ip', 'level', 'level_name', 'subsystem', 'facility', 'message', 'fields_json']);
            foreach ($rows as $row) {
                $safeMsg = AiEvidenceService::redactSensitiveText((string) ($row['message'] ?? ''));
                $safeFields = AiEvidenceService::redactFields(is_array($row['fields'] ?? null) ? $row['fields'] : []);
                fputcsv($out, [
                    PluginAuthorizer::csvSafeCell($row['timestamp'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['source'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['gl2_remote_ip'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['level'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['level_name'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['subsystem'] ?? ''),
                    PluginAuthorizer::csvSafeCell($row['facility'] ?? ''),
                    PluginAuthorizer::csvSafeCell($safeMsg),
                    PluginAuthorizer::csvSafeCell(json_encode($safeFields, JSON_UNESCAPED_SLASHES) ?: '{}'),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function addStreamRule(Device $device, Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('update', $device);
        if (! PluginAuthorizer::isAdmin($request->user())) {
            PluginAuthorizer::audit($request->user(), 'stream_rule.add', false, 'Forbidden: admin required', $device);
            abort(403, 'Admin privileges required to modify Graylog stream rules.');
        }

        if (! SettingsStore::isReadWrite()) {
            PluginAuthorizer::audit($request->user(), 'stream_rule.add', false, 'Blocked in read_only mode', $device);

            return response()->json([
                'ok' => false,
                'error' => 'Graylog plugin is in read-only mode. Enable read-write mode in Settings first.',
            ], 403);
        }

        $validated = $request->validate([
            'stream_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
            'field' => ['required', 'string', 'regex:/^[A-Za-z0-9_.-]{1,64}$/'],
            'value' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $client = ServerRegistry::clientForDevice($device);
        $res = $client->createStreamRule(
            (string) $validated['stream_id'],
            (string) $validated['field'],
            (string) $validated['value'],
            1,
            (string) ($validated['description'] ?? "LibreNMS device {$device->hostname}")
        );

        PluginAuthorizer::audit(
            $request->user(),
            'stream_rule.add',
            (bool) ($res['ok'] ?? false),
            "stream={$validated['stream_id']} {$validated['field']}={$validated['value']}".(! empty($res['error']) ? ' err='.$res['error'] : ''),
            $device
        );

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    private function logEvent(Device $device, string $message): void
    {
        try {
            if (class_exists(Eventlog::class)) {
                Eventlog::log($message, $device, 'graylog', class_exists(Severity::class) ? Severity::Info : 2);
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }
}
