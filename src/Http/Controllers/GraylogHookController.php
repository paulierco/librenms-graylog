<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\AiEvidenceService;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\EventNormalizer;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\HistogramBuilder;
use LibreNMS\Plugins\Graylog\Services\ServerRegistry;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

/**
 * Async JSON endpoints backing the Device Overview card (`DeviceOverviewHook`)
 * and Port Plugins tab (`PortTabHook`).
 *
 * Security invariants:
 *  - Authorization (`Gate::authorize('view', $device)`) runs BEFORE any cache read.
 *  - Cache keys include the viewer's user ID and config fingerprint (60s TTL).
 *  - Port endpoint verifies the port belongs to the authorized device.
 *  - Graylog calls use a 3-second timeout and never return `0` for a failed call.
 */
final class GraylogHookController extends Controller
{
    public const HOOK_TIMEOUT_SECONDS = 3;
    public const HOOK_CACHE_TTL_SECONDS = 60;
    public const HOOK_RANGE_SECONDS = 86400;
    public const PORT_ROW_LIMIT = 25;

    public function __construct(private readonly ?GraylogClient $client = null)
    {
    }

    public function overviewCard(Device $device, Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless((bool) SettingsStore::cfg(GraylogServiceProvider::CONFIG_KEY.'.device_card', true), 404);
        Gate::authorize('view', $device);

        $user = $request->user();
        $userId = (int) ($user?->user_id ?? $user?->getKey() ?? 0);
        [$api, $sourceField, $streams, $matchAny] = $this->resolveDeviceContext($device);

        if (! $api->isConfigured()) {
            return response()->json([
                'ok' => false,
                'status' => 'not_configured',
                'message' => 'Graylog is not available',
                'errors' => null,
                'warnings' => null,
                'last_log_iso' => null,
                'last_log_human' => null,
                'recent_errors' => [],
            ]);
        }

        $deviceTabEnabled = (bool) SettingsStore::cfg(GraylogServiceProvider::CONFIG_KEY.'.device_tab', true)
            && Route::has('device.graylog7');
        $fp = HistogramBuilder::cacheFingerprint($api->baseUrl(), $streams, $sourceField);
        $cacheKey = "{$fp}:hook:overview:d{$device->device_id}:u{$userId}:dt".($deviceTabEnabled ? '1' : '0');

        $payload = $this->rememberUnlessBusy($cacheKey, function () use ($device, $api, $sourceField, $streams, $matchAny, $deviceTabEnabled): array {
            $matchInfo = DeviceMatcher::matchDevice($device);
            $candidates = (array) ($matchInfo['candidates'] ?? []);
            $suppressed = (array) ($matchInfo['suppressed_aliases'] ?? []);

            if ($candidates === [] && $suppressed !== []) {
                return [
                    'ok' => true,
                    'status' => 'ambiguous',
                    'message' => 'Name not clear',
                    'suppressed_aliases' => $suppressed,
                    'errors' => null,
                    'warnings' => null,
                    'last_log_iso' => null,
                    'last_log_human' => null,
                    'recent_errors' => [],
                ];
            }

            $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);
            if ($deviceClause === '') {
                return [
                    'ok' => true,
                    'status' => 'no_logs',
                    'message' => 'No logs in the last 24 hours',
                    'errors' => 0,
                    'warnings' => 0,
                    'last_log_iso' => null,
                    'last_log_human' => null,
                    'recent_errors' => [],
                ];
            }

            $exec = CacheManager::withConcurrencyLimit('interactive', static function () use ($api, $deviceClause, $streams, $device, $deviceTabEnabled, $suppressed): array {
                $timerange = ['type' => 'relative', 'from' => self::HOOK_RANGE_SECONDS];
                $sevAgg = $api->aggregate($deviceClause, $timerange, ['level'], ['count'], $streams, 20);
                if (! empty($sevAgg['error'])) {
                    return self::unavailablePayload((string) $sevAgg['error']);
                }

                $errors = 0;
                $warnings = 0;
                $total = 0;
                foreach ((array) ($sevAgg['rows'] ?? []) as $row) {
                    $cnt = (int) ($row['count'] ?? 0);
                    $total += $cnt;
                    $lvlRaw = $row['level'] ?? null;
                    if ($lvlRaw !== null && $lvlRaw !== '' && is_numeric($lvlRaw)) {
                        $lvl = (int) $lvlRaw;
                        if ($lvl <= 3) {
                            $errors += $cnt;
                        } elseif ($lvl === 4) {
                            $warnings += $cnt;
                        }
                    }
                }

                if ($total === 0) {
                    if ($suppressed !== []) {
                        return [
                            'ok' => true,
                            'status' => 'ambiguous',
                            'message' => 'Name not clear',
                            'suppressed_aliases' => $suppressed,
                            'errors' => null,
                            'warnings' => null,
                            'last_log_iso' => null,
                            'last_log_human' => null,
                            'recent_errors' => [],
                        ];
                    }

                    return [
                        'ok' => true,
                        'status' => 'no_logs',
                        'message' => 'No logs in the last 24 hours',
                        'errors' => 0,
                        'warnings' => 0,
                        'last_log_iso' => null,
                        'last_log_human' => null,
                        'recent_errors' => [],
                    ];
                }

                $latestRes = $api->searchMessages($deviceClause, $timerange, 1, 0, $streams);
                if (! empty($latestRes['error'])) {
                    return self::unavailablePayload((string) $latestRes['error']);
                }
                $latestIso = isset($latestRes['rows'][0]['timestamp']) ? (string) $latestRes['rows'][0]['timestamp'] : '';
                $latestHuman = $latestIso !== '' ? self::humanAge($latestIso) : null;

                $recentErrors = [];
                if ($errors > 0) {
                    $errRes = $api->searchMessages("({$deviceClause}) AND level:<=3", $timerange, 3, 0, $streams);
                    if (! empty($errRes['error'])) {
                        return self::unavailablePayload((string) $errRes['error']);
                    }
                    foreach ((array) ($errRes['rows'] ?? []) as $row) {
                        $ts = (string) ($row['timestamp'] ?? '');
                        $parsedTs = $ts !== '' ? strtotime($ts) : false;
                        $errUrl = null;
                        if ($deviceTabEnabled) {
                            $linkParams = ['device' => $device->device_id, 'level' => '3'];
                            if ($parsedTs !== false && $parsedTs > 0) {
                                $linkParams['from'] = gmdate('Y-m-d\TH:i:s.000\Z', $parsedTs - 300);
                                $linkParams['to'] = gmdate('Y-m-d\TH:i:s.000\Z', $parsedTs + 300);
                            } else {
                                $linkParams['range'] = self::HOOK_RANGE_SECONDS;
                            }
                            $errUrl = route('device.graylog7', $linkParams);
                        }
                        $recentErrors[] = [
                            'timestamp' => $ts,
                            'age' => $ts !== '' ? self::humanAge($ts) : '',
                            'level' => $row['level'] ?? null,
                            'level_name' => (string) ($row['level_name'] ?? 'Error'),
                            'message' => AiEvidenceService::redactSensitiveText((string) ($row['message'] ?? '')),
                            'url' => $errUrl,
                        ];
                    }
                }

                return [
                    'ok' => true,
                    'status' => 'ok',
                    'message' => null,
                    'errors' => $errors,
                    'warnings' => $warnings,
                    'total' => $total,
                    'last_log_iso' => $latestIso !== '' ? $latestIso : null,
                    'last_log_human' => $latestHuman,
                    'recent_errors' => $recentErrors,
                ];
            });

            if (! $exec['acquired']) {
                return [
                    'ok' => false,
                    'status' => 'busy',
                    'message' => 'Graylog is busy, try again',
                    'errors' => null,
                    'warnings' => null,
                    'last_log_iso' => null,
                    'last_log_human' => null,
                    'recent_errors' => [],
                ];
            }

            return (array) $exec['result'];
        });

        return response()->json($payload);
    }

    public function portLogs(Device $device, Port $port, Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless((bool) SettingsStore::cfg(GraylogServiceProvider::CONFIG_KEY.'.port_tab', true), 404);
        Gate::authorize('view', $device);
        abort_unless((int) $port->device_id === (int) $device->device_id, 404, 'Port does not belong to this device.');

        $user = $request->user();
        $userId = (int) ($user?->user_id ?? $user?->getKey() ?? 0);
        [$api, $sourceField, $streams, $matchAny] = $this->resolveDeviceContext($device);

        if (! $api->isConfigured()) {
            return response()->json([
                'ok' => false,
                'status' => 'not_configured',
                'message' => 'Graylog is not available',
                'summary' => null,
                'rows' => [],
            ]);
        }

        $fp = HistogramBuilder::cacheFingerprint($api->baseUrl(), $streams, $sourceField);
        $portId = (int) $port->getKey();
        $cacheKey = "{$fp}:hook:port:d{$device->device_id}:p{$portId}:u{$userId}";

        $payload = $this->rememberUnlessBusy($cacheKey, function () use ($device, $port, $api, $sourceField, $streams, $matchAny): array {
            $matchInfo = DeviceMatcher::matchDevice($device);
            $candidates = (array) ($matchInfo['candidates'] ?? []);
            $suppressed = (array) ($matchInfo['suppressed_aliases'] ?? []);

            if ($candidates === [] && $suppressed !== []) {
                return [
                    'ok' => true,
                    'status' => 'ambiguous',
                    'message' => 'Name not clear',
                    'suppressed_aliases' => $suppressed,
                    'summary' => null,
                    'rows' => [],
                ];
            }

            $deviceClause = DeviceMatcher::buildDeviceQuery($candidates, $sourceField, $matchAny);
            $portClause = EventNormalizer::buildPortLuceneClause(
                (string) ($port->ifName ?? ''),
                (string) ($port->ifDescr ?? '')
            );
            if ($portClause === '') {
                return [
                    'ok' => true,
                    'status' => 'no_port_name',
                    'message' => 'This port has no name to search for',
                    'summary' => null,
                    'rows' => [],
                ];
            }
            if ($deviceClause === '') {
                return [
                    'ok' => true,
                    'status' => 'no_logs',
                    'message' => 'No logs in the last 24 hours',
                    'summary' => ['link_down' => 0, 'mac_moves' => 0, 'errors' => 0, 'loaded_count' => 0, 'scope_label' => 'in the latest 0 messages'],
                    'rows' => [],
                ];
            }

            $query = "({$deviceClause}) AND {$portClause}";
            $exec = CacheManager::withConcurrencyLimit('interactive', static function () use ($api, $query, $streams, $suppressed): array {
                $timerange = ['type' => 'relative', 'from' => self::HOOK_RANGE_SECONDS];
                $res = $api->searchMessages($query, $timerange, self::PORT_ROW_LIMIT, 0, $streams);
                if (! empty($res['error'])) {
                    return [
                        'ok' => false,
                        'status' => 'unavailable',
                        'message' => 'Graylog is not available',
                        'error' => (string) $res['error'],
                        'summary' => null,
                        'rows' => [],
                    ];
                }

                $rawRows = (array) ($res['rows'] ?? []);
                if ($rawRows === []) {
                    if ($suppressed !== []) {
                        return [
                            'ok' => true,
                            'status' => 'ambiguous',
                            'message' => 'Name not clear',
                            'suppressed_aliases' => $suppressed,
                            'summary' => null,
                            'rows' => [],
                        ];
                    }

                    return [
                        'ok' => true,
                        'status' => 'no_logs',
                        'message' => 'No logs in the last 24 hours',
                        'summary' => ['link_down' => 0, 'mac_moves' => 0, 'errors' => 0, 'loaded_count' => 0, 'scope_label' => 'in the latest 0 messages'],
                        'rows' => [],
                    ];
                }

                $linkDown = 0;
                $macMoves = 0;
                $errors = 0;
                $rows = [];
                $catalog = EventNormalizer::catalog();
                foreach ($rawRows as $r) {
                    $rawMsg = (string) ($r['message'] ?? '');
                    $evType = (string) ($r['normalized_event'] ?? '');
                    if ($evType === '') {
                        $evType = (string) (EventNormalizer::classify($rawMsg, is_array($r['fields'] ?? null) ? $r['fields'] : []) ?? '');
                    }
                    if ($evType === 'interface.down') {
                        $linkDown++;
                    } elseif ($evType === 'security.mac.flap') {
                        $macMoves++;
                    }
                    $lvl = $r['level'] ?? null;
                    if ($lvl !== null && is_numeric($lvl) && (int) $lvl <= 3) {
                        $errors++;
                    }
                    $evLabel = $evType !== '' && isset($catalog[$evType]['label'])
                        ? (string) $catalog[$evType]['label']
                        : $evType;
                    $rows[] = [
                        'timestamp' => (string) ($r['timestamp'] ?? ''),
                        'level' => $lvl !== null && is_numeric($lvl) ? (int) $lvl : null,
                        'level_name' => (string) ($r['level_name'] ?? 'Unknown'),
                        'normalized_event' => $evType,
                        'event_label' => $evLabel,
                        'message' => AiEvidenceService::redactSensitiveText($rawMsg),
                    ];
                }

                $loaded = count($rows);

                return [
                    'ok' => true,
                    'status' => 'ok',
                    'message' => null,
                    'summary' => [
                        'link_down' => $linkDown,
                        'mac_moves' => $macMoves,
                        'errors' => $errors,
                        'loaded_count' => $loaded,
                        'scope_label' => "in the latest {$loaded} ".($loaded === 1 ? 'message' : 'messages'),
                    ],
                    'rows' => $rows,
                ];
            });

            if (! $exec['acquired']) {
                return [
                    'ok' => false,
                    'status' => 'busy',
                    'message' => 'Graylog is busy, try again',
                    'summary' => null,
                    'rows' => [],
                ];
            }

            return (array) $exec['result'];
        });

        return response()->json($payload);
    }

    /**
     * Format an ISO-8601 timestamp into a concise relative age string (e.g. "2 min ago").
     */
    public static function humanAge(string $iso, ?int $now = null): string
    {
        $ts = strtotime($iso);
        if ($ts === false || $ts <= 0) {
            return $iso;
        }
        $diff = max(0, ($now ?? time()) - $ts);
        if ($diff < 60) {
            return 'just now';
        }
        if ($diff < 3600) {
            return ((int) floor($diff / 60)).' min ago';
        }
        if ($diff < 86400) {
            return ((int) floor($diff / 3600)).' hr ago';
        }
        $days = (int) floor($diff / 86400);

        return $days.' '.($days === 1 ? 'day' : 'days').' ago';
    }

    /**
     * @return array{0: GraylogClient, 1: string, 2: array<int, string>, 3: bool}
     */
    private function resolveDeviceContext(Device $device): array
    {
        $settings = SettingsStore::all();
        $profile = ServerRegistry::profileForDevice($device);
        $sourceField = $profile !== null
            ? (string) ($profile['source_field'] ?? 'source')
            : (string) ($settings['source_field'] ?? 'source');
        $streams = $profile !== null
            ? HistogramBuilder::parseStreamList((string) ($profile['default_streams'] ?? ''))
            : HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);

        if ($this->client !== null) {
            return [$this->client, $sourceField, $streams, $matchAny];
        }

        $overrides = $profile !== null
            ? array_merge($profile, ['timeout' => self::HOOK_TIMEOUT_SECONDS])
            : ['timeout' => self::HOOK_TIMEOUT_SECONDS];

        return [new GraylogClient($overrides), $sourceField, $streams, $matchAny];
    }

    /**
     * Read from cache, compute on miss, and skip caching when the response status is `busy`.
     *
     * @param callable(): array<string, mixed> $fn
     * @return array<string, mixed>
     */
    private function rememberUnlessBusy(string $cacheKey, callable $fn): array
    {
        $store = CacheManager::store();
        $scoped = CacheManager::scopedKey($cacheKey);
        if ($store !== null) {
            try {
                $sentinel = new \stdClass();
                $val = $store->get($scoped, $sentinel);
                if ($val !== $sentinel && is_array($val)) {
                    return $val;
                }
            } catch (\Throwable) {
                // Fall through to fresh execution
            }
        }

        $result = $fn();
        if (($result['status'] ?? '') !== 'busy' && $store !== null) {
            try {
                $store->put($scoped, $result, self::HOOK_CACHE_TTL_SECONDS);
            } catch (\Throwable) {
                // Non-fatal
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function unavailablePayload(string $error): array
    {
        return [
            'ok' => false,
            'status' => 'unavailable',
            'message' => 'Graylog is not available',
            'error' => $error,
            'errors' => null,
            'warnings' => null,
            'last_log_iso' => null,
            'last_log_human' => null,
            'recent_errors' => [],
        ];
    }
}
