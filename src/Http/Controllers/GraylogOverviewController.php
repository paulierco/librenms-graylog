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
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

final class GraylogOverviewController extends Controller
{
    public function index(Request $request, GraylogDataService $service): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless($request->user() !== null, 403);
        Gate::authorize('viewAny', Device::class);

        $range = max(300, min(604800, (int) $request->query('range', (int) SettingsStore::get('default_range', 3600))));
        $refresh = $request->query('refresh') === '1';
        $data = $service->fleetOverview($request->user(), $range, $refresh);
        $data['isAdmin'] = PluginAuthorizer::isAdmin($request->user());

        return view(GraylogServiceProvider::CONFIG_KEY.'::overview.index', $data);
    }

    public function toggleStream(string $streamId, Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        if (! PluginAuthorizer::isAdmin($request->user())) {
            PluginAuthorizer::audit($request->user(), 'stream.toggle', false, "Forbidden: stream={$streamId}");
            abort(403, 'Admin privileges required.');
        }

        if (! SettingsStore::isReadWrite()) {
            PluginAuthorizer::audit($request->user(), 'stream.toggle', false, "Blocked in read_only mode: stream={$streamId}");

            return response()->json([
                'ok' => false,
                'error' => 'Graylog plugin is in read-only mode. Switch to read-write mode in Settings to manage streams.',
            ], 403);
        }

        $action = strtolower((string) $request->input('action', ''));
        if (! in_array($action, ['pause', 'resume'], true)) {
            PluginAuthorizer::audit($request->user(), 'stream.toggle', false, "Invalid action={$action} stream={$streamId}");

            return response()->json(['ok' => false, 'error' => 'Invalid action (expected pause or resume).'], 422);
        }

        $client = new GraylogClient();
        $res = $action === 'pause' ? $client->pauseStream($streamId) : $client->resumeStream($streamId);

        if ($res['ok']) {
            CacheManager::invalidateAll();
        }
        $verb = $action === 'pause' ? 'paused' : 'resumed';
        PluginAuthorizer::audit(
            $request->user(),
            "stream.{$action}",
            (bool) $res['ok'],
            "Stream {$streamId} {$verb}".(! empty($res['error']) ? ' err='.$res['error'] : '')
        );

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    public function toggleInput(string $inputId, Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        if (! PluginAuthorizer::isAdmin($request->user())) {
            PluginAuthorizer::audit($request->user(), 'input.toggle', false, "Forbidden: input={$inputId}");
            abort(403, 'Admin privileges required.');
        }

        if (! SettingsStore::isReadWrite()) {
            PluginAuthorizer::audit($request->user(), 'input.toggle', false, "Blocked in read_only mode: input={$inputId}");

            return response()->json([
                'ok' => false,
                'error' => 'Graylog plugin is in read-only mode. Switch to read-write mode in Settings to manage inputs.',
            ], 403);
        }

        $action = strtolower((string) $request->input('action', ''));
        if (! in_array($action, ['start', 'stop'], true)) {
            PluginAuthorizer::audit($request->user(), 'input.toggle', false, "Invalid action={$action} input={$inputId}");

            return response()->json(['ok' => false, 'error' => 'Invalid action (expected start or stop).'], 422);
        }

        $client = new GraylogClient();
        $res = $action === 'start' ? $client->startInput($inputId) : $client->stopInput($inputId);

        if ($res['ok']) {
            CacheManager::invalidateAll();
        }
        $verb = $action === 'start' ? 'started' : 'stopped';
        PluginAuthorizer::audit(
            $request->user(),
            "input.{$action}",
            (bool) $res['ok'],
            "Input {$inputId} {$verb}".(! empty($res['error']) ? ' err='.$res['error'] : '')
        );

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    public function addStreamRule(Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        if (! PluginAuthorizer::isAdmin($request->user())) {
            PluginAuthorizer::audit($request->user(), 'stream.add_rule', false, 'Forbidden: non-admin attempt');
            abort(403, 'Admin privileges required.');
        }

        if (! SettingsStore::isReadWrite()) {
            PluginAuthorizer::audit($request->user(), 'stream.add_rule', false, 'Blocked in read_only mode');

            return response()->json([
                'ok' => false,
                'error' => 'Graylog plugin is in read-only mode. Switch to read-write mode in Settings to add stream rules.',
            ], 403);
        }

        $streamId = trim((string) $request->input('stream_id', ''));
        $field = trim((string) $request->input('field', (string) SettingsStore::get('source_field', 'source')));
        $value = trim((string) $request->input('value', ''));

        if (
            ! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $streamId)
            || ! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $field)
            || $value === ''
            || mb_strlen($value, 'UTF-8') > 255
        ) {
            PluginAuthorizer::audit($request->user(), 'stream.add_rule', false, "Invalid params stream={$streamId} field={$field}");

            return response()->json(['ok' => false, 'error' => 'Valid stream_id, field, and value (max 255 chars) are required.'], 422);
        }

        $client = new GraylogClient();
        $res = $client->createStreamRule($streamId, $field, $value, 1, 'Added via LibreNMS Graylog Overview');
        if ($res['ok']) {
            CacheManager::invalidateAll();
        }
        PluginAuthorizer::audit(
            $request->user(),
            'stream.add_rule',
            (bool) $res['ok'],
            "stream={$streamId} {$field}={$value}".(! empty($res['error']) ? ' err='.$res['error'] : '')
        );

        return response()->json($res, $res['ok'] ? 200 : 502);
    }
}
