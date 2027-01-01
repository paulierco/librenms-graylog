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
     * Build an O(N) conflict lookup index mapping normalized alias -> list of owning devices.
     *
     * @param array<int, Device> $devices
     * @param array<int|string, mixed> $deviceMap
     * @param array<int, array<int, string>> $extraIpsByDevice
     * @return array<string, array<int, array{device_id: int, hostname: string, reason: string}>>
     */
    public static function buildConflictIndex(
        array $devices,
        array $deviceMap,
        bool $matchAny = false,
        array $extraIpsByDevice = []
    ): array {
        $index = [];
        $seen = [];
        $add = static function (string $raw, int $devId, string $host, string $reason) use (&$index, &$seen): void {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return;
            }
            $normIp = DeviceMatcher::normalizeIp($trimmed);
            $key = strtolower($normIp ?? $trimmed);
            if ($key === '') {
                return;
            }
            $sig = "{$key}|{$devId}";
            if (isset($seen[$sig])) {
                return;
            }
            $seen[$sig] = true;
            $index[$key][] = [
                'device_id' => $devId,
                'hostname' => $host,
                'reason' => $reason,
            ];
        };

        foreach ($devices as $dev) {
            $devId = (int) $dev->device_id;
            $host = trim((string) ($dev->hostname ?? ''));
            $sys = trim((string) ($dev->sysName ?? ''));
            $ip = trim((string) ($dev->ip ?? ''));

            if ($host !== '') {
                $add($host, $devId, $host, 'hostname');
                if (filter_var($host, FILTER_VALIDATE_IP) === false && str_contains($host, '.')) {
                    $add(explode('.', $host, 2)[0], $devId, $host, 'short hostname');
                }
            }
            if ($sys !== '') {
                $add($sys, $devId, $host, 'sysName');
                if (filter_var($sys, FILTER_VALIDATE_IP) === false && str_contains($sys, '.')) {
                    $add(explode('.', $sys, 2)[0], $devId, $host, 'short sysName');
                }
            }
            if ($ip !== '') {
                $add($ip, $devId, $host, 'primary IP');
            }
            if ($matchAny && isset($extraIpsByDevice[$devId])) {
                foreach ($extraIpsByDevice[$devId] as $eip) {
                    $normIp = DeviceMatcher::normalizeIp((string) $eip);
                    if ($normIp !== null) {
                        $add($normIp, $devId, $host, 'interface IP');
                    }
                }
            }
            $explicit = $deviceMap[(string) $devId] ?? ($host !== '' ? ($deviceMap[$host] ?? null) : null);
            $expList = is_array($explicit) ? $explicit : (is_string($explicit) ? [$explicit] : []);
            foreach ($expList as $ev) {
                $add((string) $ev, $devId, $host, 'manual mapping');
            }
        }

        return $index;
    }

    /**
     * Look up conflicts for a target device's aliases inside a pre-built conflict index.
     *
     * @param array<string, array<int, array{device_id: int, hostname: string, reason: string}>> $index
     * @param array<int, string> $aliases
     * @return array<int, array{alias: string, device_id: int, hostname: string, reason: string}>
     */
    public static function findConflictsInIndex(array $index, int $targetDeviceId, array $aliases): array
    {
        if ($aliases === [] || $index === []) {
            return [];
        }

        $conflicts = [];
        $seen = [];
        foreach ($aliases as $a) {
            $trimmed = trim($a);
            if ($trimmed === '') {
                continue;
            }
            $normIp = DeviceMatcher::normalizeIp($trimmed);
            $key = strtolower($normIp ?? $trimmed);
            if ($key === '' || ! isset($index[$key])) {
                continue;
            }
            foreach ($index[$key] as $owner) {
                $otherId = (int) $owner['device_id'];
                if ($otherId === $targetDeviceId) {
                    continue;
                }
                $sig = "{$key}|{$otherId}";
                if (isset($seen[$sig])) {
                    continue;
                }
                $seen[$sig] = true;
                $conflicts[] = [
                    'alias' => $trimmed,
                    'device_id' => $otherId,
                    'hostname' => $owner['hostname'],
                    'reason' => $owner['reason'],
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Incrementally register newly accepted manual aliases into a pre-built conflict index
     * so subsequent rows in the same CSV import detect collisions immediately.
     *
     * @param array<string, array<int, array{device_id: int, hostname: string, reason: string}>> $index
     * @param array<int, string> $aliases
     */
    public static function addAliasesToConflictIndex(
        array &$index,
        int $deviceId,
        string $hostname,
        array $aliases,
        string $reason = 'manual mapping'
    ): void {
        foreach ($aliases as $a) {
            $trimmed = trim($a);
            if ($trimmed === '') {
                continue;
            }
            $normIp = DeviceMatcher::normalizeIp($trimmed);
            $key = strtolower($normIp ?? $trimmed);
            if ($key === '') {
                continue;
            }
            $exists = false;
            foreach ($index[$key] ?? [] as $owner) {
                if ((int) $owner['device_id'] === $deviceId) {
                    $exists = true;
                    break;
                }
            }
            if (! $exists) {
                $index[$key][] = [
                    'device_id' => $deviceId,
                    'hostname' => $hostname,
                    'reason' => $reason,
                ];
            }
        }
    }

    /**
     * Find other LibreNMS devices that already claim any of the given source aliases
     * (by hostname, short hostname, sysName, primary IP, interface IP if match_any_address
     * is enabled, or explicit device_map entry).
     *
     * @param array<int, string> $aliases
     * @param array<int, Device> $devices
     * @param array<int|string, mixed> $deviceMap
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

        $index = self::buildConflictIndex($devices, $deviceMap, $matchAny, $extraIpsByDevice);

        return self::findConflictsInIndex($index, $targetDeviceId, $aliases);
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
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $parts = $rawSources === ''
            ? []
            : array_values(array_unique(array_filter(
                array_map('trim', explode(',', $rawSources)),
                static fn (string $s): bool => $s !== ''
            )));

        // Load devices and extra IPs before acquiring the row lock so the transaction stays short.
        $allDevices = [];
        $extraIps = [];
        if ($parts !== []) {
            $allDevices = Device::query()
                ->where('disabled', 0)
                ->select(['device_id', 'hostname', 'sysName', 'ip'])
                ->get()
                ->all();
            if ($matchAny && $allDevices !== []) {
                $ids = array_map(static fn (Device $d): int => (int) $d->device_id, $allDevices);
                $extraIps = DeviceMatcher::bulkExtraIps($ids) ?? [];
            }
        }

        $conflicts = [];
        $conflictRejected = false;
        $savedValue = null;
        $targetHostname = (string) $targetDevice->hostname;

        $ok = SettingsStore::updateDeviceMap(static function (array $currentMap) use (
            $deviceId,
            $deviceKey,
            $targetHostname,
            $parts,
            $allDevices,
            $matchAny,
            $extraIps,
            $confirmConflict,
            &$conflicts,
            &$conflictRejected,
            &$savedValue
        ): ?array {
            $conflicts = [];
            $conflictRejected = false;
            $savedValue = null;

            if ($parts === []) {
                unset($currentMap[$deviceKey], $currentMap[$targetHostname]);

                return $currentMap;
            }

            $conflicts = self::findAliasConflicts($deviceId, $parts, $allDevices, $currentMap, $matchAny, $extraIps);
            if ($conflicts !== [] && ! $confirmConflict) {
                $conflictRejected = true;

                return null;
            }

            // Clear any legacy hostname-keyed entry when saving under device_id.
            unset($currentMap[$targetHostname]);
            $savedValue = count($parts) === 1 ? $parts[0] : $parts;
            $currentMap[$deviceKey] = $savedValue;

            return $currentMap;
        });

        if ($conflictRejected) {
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

        if ($ok) {
            CacheManager::invalidateAll();
        }
        $conflictNote = ($conflicts !== [] && $confirmConflict)
            ? ' confirmed_conflicts='.implode(',', array_map(static fn (array $c): string => $c['alias'].'@#'.$c['device_id'], $conflicts))
            : '';
        PluginAuthorizer::audit($request->user(), 'identity.save', $ok, "device_id={$deviceKey} sources=".($rawSources !== '' ? $rawSources : '(auto)').$conflictNote);

        return response()->json(['ok' => $ok, 'device_id' => $deviceKey, 'mapped' => $savedValue]);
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
        $matchAny = (bool) ($settings['match_any_address'] ?? false);
        $confirmConflicts = $request->boolean('confirm_conflicts');

        // Load devices and extra IPs before acquiring the row lock so the transaction stays short.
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

        $pendingRows = [];
        $skippedMissing = 0;
        $skippedFormat = 0;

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

                $pendingRows[] = [$devIdInt, $id, $parts];
            }
            fclose($fh);
        }

        $imported = 0;
        $skippedConflicts = [];
        $confirmedConflicts = [];
        $saved = true;

        if ($pendingRows !== []) {
            $updated = SettingsStore::updateDeviceMap(static function (array $currentMap) use (
                $pendingRows,
                $allDevices,
                $validDevicesById,
                $matchAny,
                $extraIps,
                $confirmConflicts,
                &$imported,
                &$skippedConflicts,
                &$confirmedConflicts
            ): ?array {
                $imported = 0;
                $skippedConflicts = [];
                $confirmedConflicts = [];
                $index = self::buildConflictIndex($allDevices, $currentMap, $matchAny, $extraIps);

                foreach ($pendingRows as [$devIdInt, $id, $parts]) {
                    $conflicts = self::findConflictsInIndex($index, $devIdInt, $parts);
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

                    $hostname = (string) $validDevicesById[$devIdInt]->hostname;
                    unset($currentMap[$hostname]);
                    $currentMap[$id] = count($parts) === 1 ? $parts[0] : $parts;
                    self::addAliasesToConflictIndex($index, $devIdInt, $hostname, $parts, 'manual mapping');
                    $imported++;
                }

                if ($imported === 0) {
                    return null;
                }

                return $currentMap;
            });

            $saved = $imported === 0 || $updated;
        }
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
