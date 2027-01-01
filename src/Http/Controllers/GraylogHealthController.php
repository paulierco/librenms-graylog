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
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

/**
 * Graylog 7 "Graylog server" page: infrastructure health monitoring, streams,
 * inputs, and exact-match stream rules. Restricted to admin / global-read users;
 * mutating controls remain admin-only and read-write gated.
 */
final class GraylogHealthController extends Controller
{
    public function index(Request $request, GraylogClient $client): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);
        abort_unless(PluginAuthorizer::canViewHealth($request->user()), 403, 'Infrastructure health read privileges required.');

        $configured = $client->isConfigured();
        $health = $client->clusterHealth();
        $streamsRes = $configured ? $client->listStreams() : ['streams' => [], 'error' => null];
        $inputsRes = $configured ? $client->listInputs() : ['inputs' => [], 'error' => null];
        $settings = SettingsStore::all();

        return view(GraylogServiceProvider::CONFIG_KEY.'::health.index', [
            'configured' => $configured,
            'health' => $health,
            'streams' => $streamsRes['streams'] ?? [],
            'streamsError' => $streamsRes['error'] ?? null,
            'inputs' => $inputsRes['inputs'] ?? [],
            'inputsError' => $inputsRes['error'] ?? null,
            'isReadWrite' => $client->isReadWrite(),
            'isAdmin' => PluginAuthorizer::isAdmin($request->user()),
            'sourceField' => (string) ($settings['source_field'] ?? 'source'),
        ]);
    }

    public function metrics(Request $request, GraylogClient $client): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);
        abort_unless(PluginAuthorizer::canViewHealth($request->user()), 403, 'Infrastructure health read privileges required.');

        $health = $client->clusterHealth();

        return response()->json($health, ! empty($health['ok']) ? 200 : 503);
    }
}
