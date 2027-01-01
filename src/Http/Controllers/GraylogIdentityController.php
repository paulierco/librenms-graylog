<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\DeviceMatcher;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\HistogramBuilder;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\ServerRegistry;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dedicated Device Identity Management UI replacing manual JSON editing of `device_map`.
 * Supports inline alias editing, collision/ambiguity detection, live mapping tests, and CSV import/export.
 */
final class GraylogIdentityController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        $settings = SettingsStore::all(true);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);

        $devices = Device::query()
            ->where('disabled', 0)
            ->select(['device_id', 'hostname', 'sysName', 'ip', 'os', 'status'])
            ->orderBy('hostname')
            ->get()
            ->all();

        $matches = DeviceMatcher::matchDevicesBulk($devices, $deviceMap, $matchAny);

        $search = strtolower(trim((string) $request->query('q', '')));
        $statusFilter = strtolower(trim((string) $request->query('status', 'all')));

        $rows = [];
        $counts = ['all' => 0, 'explicit' => 0, 'exact' => 0, 'ip' => 0, 'ambiguous' => 0, 'unmatched' => 0];

        foreach ($devices as $dev) {
            $id = (int) $dev->device_id;
            $m = $matches[$id] ?? ['candidates' => [], 'suppressed_aliases' => [], 'method' => 'none', 'confidence' => 'none'];

            $explicitRaw = $deviceMap[(string) $id] ?? ($deviceMap[(string) $dev->hostname] ?? null);
            $explicitStr = is_array($explicitRaw) ? implode(', ', $explicitRaw) : (is_string($explicitRaw) ? $explicitRaw : '');

            $status = match (true) {
                $m['method'] === 'device_map' => 'explicit',
                $m['candidates'] === [] => 'unmatched',
                ! empty($m['suppressed_aliases']) => 'ambiguous',
                $m['method'] === 'ip' => 'ip',
                default => 'exact',
            };

            $counts['all']++;
            $counts[$status]++;

            if ($statusFilter !== 'all' && $statusFilter !== '' && $status !== $statusFilter) {
                continue;
            }

            if ($search !== '') {
                $hay = strtolower($dev->hostname.' '.($dev->ip ?? '').' '.($dev->os ?? '').' '.implode(' ', $m['candidates']).' '.$explicitStr);
                if (! str_contains($hay, $search)) {
                    continue;
                }
            }

            $rows[] = [
                'device' => $dev,
                'status' => $status,
                'method' => $m['method'],
                'confidence' => $m['confidence'],
                'candidates' => $m['candidates'],
                'suppressed_aliases' => $m['suppressed_aliases'],
                'explicit' => $explicitStr,
            ];
        }

        return view(GraylogServiceProvider::CONFIG_KEY.'::identity.index', [
            'rows' => array_slice($rows, 0, 200),
            'totalFiltered' => count($rows),
            'counts' => $counts,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'sourceField' => (string) ($settings['source_field'] ?? 'source'),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        $validated = $request->validate([
            'device_id' => ['required', 'integer', 'min:1'],
            'sources' => ['nullable', 'string', 'max:500'],
        ]);

        $deviceId = (string) $validated['device_id'];
        $rawSources = trim((string) ($validated['sources'] ?? ''));

        $settings = SettingsStore::all(true);
        $map = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));

        if ($rawSources === '') {
            unset($map[$deviceId]);
        } else {
            $parts = array_values(array_unique(array_filter(
                array_map('trim', explode(',', $rawSources)),
                static fn (string $s): bool => $s !== ''
            )));
            if ($parts === []) {
                unset($map[$deviceId]);
            } elseif (count($parts) === 1) {
                $map[$deviceId] = $parts[0];
            } else {
                $map[$deviceId] = $parts;
            }
        }

        $json = $map === [] ? '{}' : (json_encode($map, JSON_UNESCAPED_SLASHES) ?: '{}');
        $ok = SettingsStore::save(['device_map' => $json]);
        if ($ok) {
            CacheManager::invalidateAll();
        }
        PluginAuthorizer::audit($request->user(), 'identity.save', $ok, "device_id={$deviceId} sources=".($rawSources !== '' ? $rawSources : '(auto)'));

        return response()->json(['ok' => $ok, 'device_id' => $deviceId, 'mapped' => $map[$deviceId] ?? null]);
    }

    public function test(Request $request, GraylogClient $client): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        $rawSources = trim((string) $request->input('sources', ''));
        $parts = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $rawSources)),
            static fn (string $s): bool => $s !== ''
        )));

        if ($parts === []) {
            return response()->json(['ok' => false, 'count' => 0, 'error' => 'Enter at least one source alias to test.'], 422);
        }

        $deviceId = (int) $request->input('device_id', 0);
        $device = ($deviceId > 0 && class_exists(Device::class))
            ? Device::query()->where('device_id', $deviceId)->first()
            : null;
        $profile = ($device !== null && class_exists(ServerRegistry::class))
            ? ServerRegistry::profileForDevice($device)
            : null;
        $targetClient = ($device !== null && $profile !== null && class_exists(ServerRegistry::class))
            ? ServerRegistry::clientForDevice($device)
            : $client;

        $sourceField = $profile !== null
            ? (string) ($profile['source_field'] ?? 'source')
            : (string) SettingsStore::get('source_field', 'source');
        $defaultStreams = $profile !== null
            ? HistogramBuilder::parseStreamList((string) ($profile['default_streams'] ?? ''))
            : HistogramBuilder::parseStreamList((string) SettingsStore::get('default_streams', ''));
        $matchAny = (bool) SettingsStore::get('match_any_address', false);
        $clause = DeviceMatcher::buildDeviceQuery($parts, $sourceField, $matchAny);
        $res = $targetClient->countMessages($clause, ['type' => 'relative', 'from' => 3600], $defaultStreams);

        return response()->json([
            'ok' => $res['error'] === null,
            'count' => $res['count'],
            'count_exact' => $res['count'] !== null,
            'query' => $clause,
            'streams' => $defaultStreams,
            'error' => $res['error'],
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        $settings = SettingsStore::all(true);
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));

        $devices = Device::query()
            ->where('disabled', 0)
            ->select(['device_id', 'hostname', 'ip'])
            ->orderBy('hostname')
            ->get();

        return response()->streamDownload(static function () use ($devices, $deviceMap): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['device_id', 'hostname', 'ip', 'explicit_sources']);
            foreach ($devices as $d) {
                $raw = $deviceMap[(string) $d->device_id] ?? ($deviceMap[(string) $d->hostname] ?? '');
                $src = is_array($raw) ? implode('|', $raw) : (string) $raw;
                fputcsv($out, [
                    $d->device_id,
                    PluginAuthorizer::csvSafeCell($d->hostname),
                    PluginAuthorizer::csvSafeCell($d->ip ?? ''),
                    PluginAuthorizer::csvSafeCell($src),
                ]);
            }
            fclose($out);
        }, 'graylog-device-identities.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function importCsv(Request $request): RedirectResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        $request->validate([
            'csv_file' => ['required', 'file', 'max:2048'],
        ]);

        $path = $request->file('csv_file')?->getRealPath();
        if (! is_string($path) || ! is_readable($path)) {
            return back()->withErrors(['csv_file' => 'Could not read uploaded CSV file.']);
        }

        $settings = SettingsStore::all(true);
        $map = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $imported = 0;

        $fh = fopen($path, 'r');
        if ($fh !== false) {
            $lineNo = 0;
            while (($row = fgetcsv($fh)) !== false) {
                $lineNo++;
                if ($lineNo === 1 && strtolower(trim((string) ($row[0] ?? ''))) === 'device_id') {
                    continue;
                }
                $id = trim((string) ($row[0] ?? ''));
                $rawSrc = trim((string) ($row[3] ?? $row[1] ?? ''));
                if ($id === '' || ! ctype_digit($id) || $rawSrc === '') {
                    continue;
                }
                $parts = array_values(array_unique(array_filter(
                    array_map('trim', preg_split('/[|,]/', $rawSrc) ?: []),
                    static fn (string $s): bool => $s !== ''
                )));
                if ($parts !== []) {
                    $map[$id] = count($parts) === 1 ? $parts[0] : $parts;
                    $imported++;
                }
            }
            fclose($fh);
        }

        $saved = SettingsStore::save(['device_map' => json_encode($map, JSON_UNESCAPED_SLASHES) ?: '{}']);
        if ($saved) {
            CacheManager::invalidateAll();
        }
        PluginAuthorizer::audit($request->user(), 'identity.import_csv', $saved, "imported={$imported}");

        return redirect()
            ->route('graylog_plugin.identity')
            ->with('status', "Imported {$imported} explicit device identity mapping(s).");
    }

    private static function isAdmin(Request $request): bool
    {
        return PluginAuthorizer::canManageIdentity($request->user());
    }
}
