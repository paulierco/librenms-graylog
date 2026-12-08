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
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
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
        $maxRows = max(10, min(1000, (int) env('GRAYLOG_PLUGIN_MAX_EXPORT_ROWS', 250)));
        $payload = $service->searchForDevice($device, $request);
        $rows = array_slice((array) ($payload['rows'] ?? []), 0, $maxRows);

        if ($format === 'json') {
            $safeRows = array_map(static function (array $row): array {
                $row['message'] = AiEvidenceService::redactSensitiveText((string) ($row['message'] ?? ''));
                $row['fields'] = AiEvidenceService::redactFields(is_array($row['fields'] ?? null) ? $row['fields'] : []);

                return $row;
            }, $rows);

            return response()->json([
                'device' => $device->hostname,
                'query' => $payload['query'] ?? '',
                'total' => $payload['total'] ?? 0,
                'messages' => $safeRows,
            ], 200, [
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

        if (! SettingsStore::isReadWrite()) {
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

        $client = new GraylogClient();
        $res = $client->createStreamRule(
            (string) $validated['stream_id'],
            (string) $validated['field'],
            (string) $validated['value'],
            1,
            (string) ($validated['description'] ?? "LibreNMS device {$device->hostname}")
        );

        if ($res['ok']) {
            $user = $request->user()?->username ?? 'admin';
            $this->logEvent($device, "[Graylog:{$user}] Added stream rule ({$validated['field']}={$validated['value']}) to stream {$validated['stream_id']}");
        }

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
