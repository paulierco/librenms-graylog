<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Enum\Severity;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Throwable;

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
        $data['isAdmin'] = self::isAdmin($request);

        return view(GraylogServiceProvider::CONFIG_KEY.'::overview.index', $data);
    }

    public function toggleStream(string $streamId, Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        if (! SettingsStore::isReadWrite()) {
            return response()->json([
                'ok' => false,
                'error' => 'Graylog plugin is in read-only mode. Switch to read-write mode in Settings to manage streams.',
            ], 403);
        }

        $action = strtolower((string) $request->input('action', ''));
        if (! in_array($action, ['pause', 'resume'], true)) {
            return response()->json(['ok' => false, 'error' => 'Invalid action (expected pause or resume).'], 422);
        }

        $client = new GraylogClient();
        $res = $action === 'pause' ? $client->pauseStream($streamId) : $client->resumeStream($streamId);

        if ($res['ok']) {
            Cache::forget('graylog_plugin:streams');
            $user = $request->user()?->username ?? 'admin';
            $this->logSystemEvent("[Graylog:{$user}] Stream {$streamId} {$action}d");
        }

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    public function toggleInput(string $inputId, Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        if (! SettingsStore::isReadWrite()) {
            return response()->json([
                'ok' => false,
                'error' => 'Graylog plugin is in read-only mode. Switch to read-write mode in Settings to manage inputs.',
            ], 403);
        }

        $action = strtolower((string) $request->input('action', ''));
        if (! in_array($action, ['start', 'stop'], true)) {
            return response()->json(['ok' => false, 'error' => 'Invalid action (expected start or stop).'], 422);
        }

        $client = new GraylogClient();
        $res = $action === 'start' ? $client->startInput($inputId) : $client->stopInput($inputId);

        if ($res['ok']) {
            Cache::forget('graylog_plugin:inputs');
            $user = $request->user()?->username ?? 'admin';
            $this->logSystemEvent("[Graylog:{$user}] Input {$inputId} {$action}ped");
        }

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    private static function isAdmin(Request $request): bool
    {
        $user = $request->user();
        if ($user === null) {
            return false;
        }
        if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
            return true;
        }
        if (method_exists($user, 'can') && $user->can('global-admin')) {
            return true;
        }
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return true;
        }
        if (method_exists($user, 'hasGlobalAdmin') && $user->hasGlobalAdmin()) {
            return true;
        }

        return (int) ($user->level ?? 0) >= 10;
    }

    private function logSystemEvent(string $message): void
    {
        try {
            if (class_exists(Eventlog::class)) {
                Eventlog::log($message, null, 'graylog', class_exists(Severity::class) ? Severity::Info : 2);
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }
}
