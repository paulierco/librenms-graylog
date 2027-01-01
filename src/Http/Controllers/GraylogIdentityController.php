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
                ! empty($m['suppressed_aliases']) && $m['candidates'] === [] => 'ambiguous',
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

        $perPage = 50;
        $totalFiltered = count($rows);
        $lastPage = max(1, (int) ceil($totalFiltered / $perPage));
        $page = max(1, min($lastPage, (int) $request->query('page', 1)));
        $pagedRows = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return view(GraylogServiceProvider::CONFIG_KEY.'::identity.index', [
            'rows' => $pagedRows,
            'totalFiltered' => $totalFiltered,
            'page' => $page,
            'lastPage' => $lastPage,
            'perPage' => $perPage,
            'counts' => $counts,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'sourceField' => (string) ($settings['source_field'] ?? 'source'),
        ]);
    }

    /**
     * Find other LibreNMS devices that already claim any of the given source aliases
     * (by hostname, short hostname, sysName, primary IP, interface IP if match_any_address
     * is enabled, or explicit device_map entry).
     *
     * @param array<int, string> $aliases
     * @param array<int, Device> $devices
     * @param array<string, mixed> $deviceMap
     * @param array<int, array<int, string>> $extraIpsByDevice
     * @return array<int, array{alias: string, device_id: int, hostname: string, reason: string}>
     */
    public static function findAliasConflicts(
        int $targetDeviceId,
        array $aliases,
        array $devices,
        array $deviceMap,
        bool $matchAny = false,
        array $extraIpsByDevice = []
    ): array {
        if ($aliases === []) {
            return [];
        }

        $aliasSet = [];
        foreach ($aliases as $a) {
            $normIp = DeviceMatcher::normalizeIp($a);
            $k = strtolower($normIp ?? trim($a));
            if ($k !== '') {
                $aliasSet[$k] = trim($a);
            }
        }

        $conflicts = [];
        $seen = [];
        $addConflict = static function (string $key, int $otherId, string $otherHost, string $reason) use (&$conflicts, &$seen, $aliasSet, $targetDeviceId): void {
            if ($otherId === $targetDeviceId || ! isset($aliasSet[$key])) {
                return;
            }
            $sig = "{$key}|{$otherId}";
            if (isset($seen[$sig])) {
                return;
            }
            $seen[$sig] = true;
            $conflicts[] = [
                'alias' => $aliasSet[$key],
                'device_id' => $otherId,
                'hostname' => $otherHost,
                'reason' => $reason,
            ];
        };

        foreach ($devices as $dev) {
            $devId = (int) $dev->device_id;
            $host = trim((string) ($dev->hostname ?? ''));
            $sys = trim((string) ($dev->sysName ?? ''));
            $ip = trim((string) ($dev->ip ?? ''));

            if ($host !== '') {
                $addConflict(strtolower($host), $devId, $host, 'hostname');
                if (filter_var($host, FILTER_VALIDATE_IP) === false && str_contains($host, '.')) {
                    $addConflict(strtolower(explode('.', $host, 2)[0]), $devId, $host, 'short hostname');
                }
            }
            if ($sys !== '') {
                $addConflict(strtolower($sys), $devId, $host, 'sysName');
                if (filter_var($sys, FILTER_VALIDATE_IP) === false && str_contains($sys, '.')) {
                    $addConflict(strtolower(explode('.', $sys, 2)[0]), $devId, $host, 'short sysName');
                }
            }
            if ($ip !== '') {
                $normIp = DeviceMatcher::normalizeIp($ip);
                $addConflict(strtolower($normIp ?? $ip), $devId, $host, 'primary IP');
            }
            if ($matchAny && isset($extraIpsByDevice[$devId])) {
                foreach ($extraIpsByDevice[$devId] as $eip) {
                    $normIp = DeviceMatcher::normalizeIp((string) $eip);
                    if ($normIp !== null) {
                        $addConflict(strtolower($normIp), $devId, $host, 'interface IP');
                    }
                }
            }
            $explicit = $deviceMap[(string) $devId] ?? ($host !== '' ? ($deviceMap[$host] ?? null) : null);
            $expList = is_array($explicit) ? $explicit : (is_string($explicit) ? [$explicit] : []);
            foreach ($expList as $ev) {
                $evStr = trim((string) $ev);
                if ($evStr !== '') {
                    $normIp = DeviceMatcher::normalizeIp($evStr);
                    $addConflict(strtolower($normIp ?? $evStr), $devId, $host, 'manual mapping');
                }
            }
        }

        return $conflicts;
    }

    /**
     * Strip a leading apostrophe only when it was added by `PluginAuthorizer::csvSafeCell()`
     * to neutralize spreadsheet formulas (`=`, `+`, `-`, `@`, `\t`, `\r`).
     */
    public static function unescapeCsvSafeCell(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === "'" && str_contains("=+-@\t\r", $value[1])) {
            return substr($value, 1);
        }

        return $value;
    }

    public function save(Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(self::isAdmin($request), 403, 'Admin privileges required.');

        $validated = $request->validate([
            'device_id' => ['required', 'integer', 'min:1'],
            'sources' => ['nullable', 'string', 'max:500'],
            'confirm_conflict' => ['nullable', 'boolean'],
        ]);

        $deviceId = (int) $validated['device_id'];
        $deviceKey = (string) $deviceId;
        $rawSources = trim((string) ($validated['sources'] ?? ''));
        $confirmConflict = $request->boolean('confirm_conflict');

        $targetDevice = Device::query()->where('device_id', $deviceId)->first(['device_id', 'hostname']);
        if ($targetDevice === null) {
            return response()->json(['ok' => false, 'error' => 'Device not found in LibreNMS.'], 404);
        }

        $settings = SettingsStore::all(true);
        /** @var array<int|string, string|array<int, string>> $map */
        $map = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $conflicts = [];

        if ($rawSources === '') {
            unset($map[$deviceKey], $map[(string) $targetDevice->hostname]);
        } else {
            $parts = array_values(array_unique(array_filter(
                array_map('trim', explode(',', $rawSources)),
                static fn (string $s): bool => $s !== ''
            )));
            if ($parts === []) {
                unset($map[$deviceKey], $map[(string) $targetDevice->hostname]);
            } else {
                $allDevices = Device::query()
                    ->where('disabled', 0)
                    ->select(['device_id', 'hostname', 'sysName', 'ip'])
                    ->get()
                    ->all();
                $extraIps = [];
                if ($matchAny && $allDevices !== []) {
                    $ids = array_map(static fn (Device $d): int => (int) $d->device_id, $allDevices);
                    $extraIps = DeviceMatcher::bulkExtraIps($ids) ?? [];
                }
                $conflicts = self::findAliasConflicts($deviceId, $parts, $allDevices, $map, $matchAny, $extraIps);
                if ($conflicts !== [] && ! $confirmConflict) {
                    $summary = implode('; ', array_map(
                        static fn (array $c): string => sprintf('"%s" is used by %s (#%d, %s)', $c['alias'], $c['hostname'], $c['device_id'], $c['reason']),
                        $conflicts
                    ));

                    return response()->json([
                        'ok' => false,
                        'conflict' => true,
                        'conflicts' => $conflicts,
                        'error' => "Source name already belongs to another device: {$summary}. Confirm to override.",
                    ], 409);
                }

                // Clear any legacy hostname-keyed entry when saving under device_id.
                unset($map[(string) $targetDevice->hostname]);
                $map[$deviceKey] = count($parts) === 1 ? $parts[0] : $parts;
            }
        }

        $json = $map === [] ? '{}' : (json_encode($map, JSON_UNESCAPED_SLASHES) ?: '{}');
        $ok = SettingsStore::save(['device_map' => $json]);
        if ($ok) {
            CacheManager::invalidateAll();
        }
        $conflictNote = ($conflicts !== [] && $confirmConflict)
            ? ' confirmed_conflicts='.implode(',', array_map(static fn (array $c): string => $c['alias'].'@#'.$c['device_id'], $conflicts))
            : '';
        PluginAuthorizer::audit($request->user(), 'identity.save', $ok, "device_id={$deviceKey} sources=".($rawSources !== '' ? $rawSources : '(auto)').$conflictNote);

        return response()->json(['ok' => $ok, 'device_id' => $deviceKey, 'mapped' => $map[$deviceKey] ?? null]);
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
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $confirmConflicts = $request->boolean('confirm_conflicts');

        $allDevices = Device::query()
            ->where('disabled', 0)
            ->select(['device_id', 'hostname', 'sysName', 'ip'])
            ->get()
            ->all();
        $validDevicesById = [];
        foreach ($allDevices as $dev) {
            $validDevicesById[(int) $dev->device_id] = $dev;
        }
        $extraIps = [];
        if ($matchAny && $allDevices !== []) {
            $ids = array_keys($validDevicesById);
            $extraIps = DeviceMatcher::bulkExtraIps($ids) ?? [];
        }

        $imported = 0;
        $skippedMissing = 0;
        $skippedFormat = 0;
        $skippedConflicts = [];
        $confirmedConflicts = [];

        $fh = fopen($path, 'r');
        if ($fh !== false) {
            $lineNo = 0;
            while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
                $lineNo++;
                if ($lineNo === 1 && strtolower(trim((string) ($row[0] ?? ''))) === 'device_id') {
                    continue;
                }
                $colCount = count($row);
                // Accept only the 4-column exported format (device_id,hostname,ip,explicit_sources)
                // or a simple 2-column format (device_id,source). Never treat a 3-col hostname as source.
                if ($colCount === 2) {
                    $rawSrcCell = (string) ($row[1] ?? '');
                } elseif ($colCount >= 4) {
                    $rawSrcCell = (string) ($row[3] ?? '');
                } else {
                    if ($colCount > 0 && trim((string) ($row[0] ?? '')) !== '') {
                        $skippedFormat++;
                    }
                    continue;
                }

                $id = trim((string) ($row[0] ?? ''));
                $rawSrc = trim(self::unescapeCsvSafeCell($rawSrcCell));
                if ($id === '' || ! ctype_digit($id) || $rawSrc === '') {
                    continue;
                }
                $devIdInt = (int) $id;
                if (! isset($validDevicesById[$devIdInt])) {
                    $skippedMissing++;
                    continue;
                }
                $parts = array_values(array_unique(array_filter(
                    array_map(static fn (string $s): string => trim(self::unescapeCsvSafeCell($s)), preg_split('/[|,]/', $rawSrc) ?: []),
                    static fn (string $s): bool => $s !== ''
                )));
                if ($parts === []) {
                    continue;
                }

                $conflicts = self::findAliasConflicts($devIdInt, $parts, $allDevices, $map, $matchAny, $extraIps);
                if ($conflicts !== [] && ! $confirmConflicts) {
                    $desc = implode(', ', array_map(
                        static fn (array $c): string => "{$c['alias']} (used by {$c['hostname']} #{$c['device_id']})",
                        $conflicts
                    ));
                    $skippedConflicts[] = "device #{$devIdInt}: {$desc}";
                    continue;
                }
                if ($conflicts !== [] && $confirmConflicts) {
                    foreach ($conflicts as $c) {
                        $confirmedConflicts[] = "{$c['alias']}@#{$c['device_id']}->#{$devIdInt}";
                    }
                }

                unset($map[(string) $validDevicesById[$devIdInt]->hostname]);
                $map[$id] = count($parts) === 1 ? $parts[0] : $parts;
                $imported++;
            }
            fclose($fh);
        }

        $saved = $imported === 0 || SettingsStore::save(['device_map' => json_encode($map, JSON_UNESCAPED_SLASHES) ?: '{}']);
        if ($saved && $imported > 0) {
            CacheManager::invalidateAll();
        }
        $auditDetail = "imported={$imported} skipped_missing={$skippedMissing} skipped_format={$skippedFormat} skipped_conflicts=".count($skippedConflicts);
        if ($confirmedConflicts !== []) {
            $auditDetail .= ' confirmed_conflicts='.implode(',', $confirmedConflicts);
        }
        PluginAuthorizer::audit($request->user(), 'identity.import_csv', $saved, $auditDetail);

        if (! $saved) {
            return redirect()
                ->route('graylog_plugin.identity')
                ->withErrors(['csv_file' => 'Failed to save imported device identity mappings to the database.']);
        }

        $msg = "Imported {$imported} explicit device identity mapping(s).";
        if ($skippedMissing > 0) {
            $msg .= " Skipped {$skippedMissing} unknown device ID(s).";
        }
        if ($skippedFormat > 0) {
            $msg .= " Skipped {$skippedFormat} row(s) with invalid column count (use 2-column device_id,source or 4-column export format).";
        }
        $redir = redirect()->route('graylog_plugin.identity')->with('status', $msg);
        if ($skippedConflicts !== []) {
            $redir = $redir->withErrors(['csv_conflicts' => 'Skipped conflicting row(s) (check "Confirm overriding conflicting names" to import): '.implode('; ', $skippedConflicts)]);
        }

        return $redir;
    }

    private static function isAdmin(Request $request): bool
    {
        return PluginAuthorizer::canManageIdentity($request->user());
    }
}
