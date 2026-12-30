<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\EventIngestionService;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

/**
 * Authenticated Graylog HTTP Notification webhook receiver.
 *
 * Requires `GRAYLOG_PLUGIN_WEBHOOK_SECRET` in `/opt/librenms/.env` and matching
 * `X-Graylog-Webhook-Secret` header or `Authorization: Bearer <secret>`.
 * Strictly fails closed (HTTP 403) when unconfigured or mismatched.
 */
final class GraylogWebhookController extends Controller
{
    public function receive(Request $request, EventIngestionService $service): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);

        $expected = trim((string) SettingsStore::cfg('graylog_plugin.webhook_secret', ''));
        if ($expected === '') {
            return response()->json(['ok' => false, 'error' => 'Webhook receiver is disabled (GRAYLOG_PLUGIN_WEBHOOK_SECRET not configured).'], 403);
        }

        $provided = trim((string) $request->header('X-Graylog-Webhook-Secret', ''));
        if ($provided === '') {
            $provided = trim((string) $request->bearerToken());
        }

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['ok' => false, 'error' => 'Invalid webhook secret.'], 403);
        }

        $payload = $request->json()->all();
        if (! is_array($payload) || $payload === []) {
            return response()->json(['ok' => false, 'error' => 'Empty or invalid JSON payload.'], 400);
        }

        $res = $service->ingestSingleEvent($payload);
        $httpStatus = match (true) {
            $res['ok'] => 200,
            in_array($res['status'], ['write_failed', 'busy', 'lock_unavailable'], true) => 503,
            default => 422,
        };

        return response()->json($res, $httpStatus);
    }
}
