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
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;

/**
 * Global Network Log Explorer controller — cross-device log search
 * strictly scoped to the viewer's authorized LibreNMS devices.
 */
final class GraylogExplorerController extends Controller
{
    public function index(Request $request, GraylogDataService $service): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $facets = $service->explorerFacets($request->user());

        return view(GraylogServiceProvider::CONFIG_KEY.'::explorer.index', $facets);
    }

    public function search(Request $request, GraylogDataService $service): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        Gate::authorize('viewAny', Device::class);

        $payload = $service->searchFleet($request->user(), $request);

        return response()->json($payload, $payload['ok'] ? 200 : 422);
    }
}
