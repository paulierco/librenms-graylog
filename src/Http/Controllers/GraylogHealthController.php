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

/**
 * Graylog 7 Infrastructure Health Monitoring Dashboard & JSON Metrics endpoint.
 * Restricted to admin / global-read users.
 */
final class GraylogHealthController extends Controller
{
    public function index(Request $request, GraylogClient $client): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);
        abort_unless(PluginAuthorizer::canViewHealth($request->user()), 403, 'Infrastructure health read privileges required.');

        $health = $client->clusterHealth();
        $inputsRes = $client->isConfigured() ? $client->listInputs() : ['inputs' => [], 'error' => null];

        return view(GraylogServiceProvider::CONFIG_KEY.'::health.index', [
            'configured' => $client->isConfigured(),
            'health' => $health,
            'inputs' => $inputsRes['inputs'] ?? [],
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
