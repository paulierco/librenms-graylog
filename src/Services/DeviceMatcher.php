<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Resolves LibreNMS devices to Graylog 7 Lucene source queries and provides
 * OS-aware quick filters for NOC investigations.
 */
final class DeviceMatcher
{
    /**
     * Validate raw device_map JSON strictly, returning a clear error for malformed JSON,
     * non-object roots, or invalid entry values.
     *
     * @return array{ok: bool, map: array<string, string|array<int, string>>, error: string|null}
     */
    public static function validateDeviceMapJson(string $rawJson): array
    {
        $trimmed = trim($rawJson);
        if ($trimmed === '' || $trimmed === '{}') {
            return ['ok' => true, 'map' => [], 'error' => null];
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['ok' => false, 'map' => [], 'error' => 'Device map JSON syntax error: '.json_last_error_msg()];
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            return ['ok' => false, 'map' => [], 'error' => 'Device map must be a JSON object mapping device_id or hostname to source string(s), e.g. {"42":"core-sw01"}.'];
        }

        $out = [];
        foreach ($decoded as $key => $val) {
            $k = trim((string) $key);
            if ($k === '') {
                return ['ok' => false, 'map' => [], 'error' => 'Device map keys must be non-empty device IDs or hostnames.'];
            }
            if (is_string($val)) {
                if (trim($val) === '') {
                    return ['ok' => false, 'map' => [], 'error' => "Device map entry for \"{$k}\" must not be empty."];
                }
                $out[$k] = trim($val);
            } elseif (is_array($val) && array_is_list($val)) {
                $items = [];
                foreach ($val as $v) {
                    if (! is_string($v) || trim($v) === '') {
                        return ['ok' => false, 'map' => [], 'error' => "Device map array for \"{$k}\" must contain only non-empty strings."];
                    }
                    $items[] = trim($v);
                }
                if ($items === []) {
                    return ['ok' => false, 'map' => [], 'error' => "Device map array for \"{$k}\" must not be empty."];
                }
                $out[$k] = array_values(array_unique($items));
            } else {
                return ['ok' => false, 'map' => [], 'error' => "Device map value for \"{$k}\" must be a string or list of strings."];
            }
        }

        return ['ok' => true, 'map' => $out, 'error' => null];
    }

    /**
     * Parse the configured JSON device map (device_id or hostname => source string or string[]).
     *
     * @return array<string, string|array<int, string>>
     */
    public static function parseDeviceMap(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (! is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $key => $val) {
            $k = trim((string) $key);
            if ($k === '') {
                continue;
            }
            if (is_string($val) && trim($val) !== '') {
                $out[$k] = trim($val);
            } elseif (is_array($val)) {
                $items = array_values(array_filter(array_map(
                    static fn (mixed $v): string => is_string($v) ? trim($v) : '',
                    $val
                ), static fn (string $v): bool => $v !== ''));
                if ($items !== []) {
                    $out[$k] = $items;
                }
            }
        }

        return $out;
    }

    /**
     * Normalize IPv4/IPv6 strings (compressing LibreNMS's expanded IPv6 addresses
     * via inet_ntop(inet_pton(...))) and reject loopback/unspecified addresses.
     */
    public static function normalizeIp(?string $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $clean = trim($val);
        if ($clean === '' || filter_var($clean, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = @inet_pton($clean);
        if ($packed === false) {
            return null;
        }
        $canonical = @inet_ntop($packed);
        if (! is_string($canonical) || $canonical === '') {
            return null;
        }
        if ($canonical === '::1' || $canonical === '::' || $canonical === '0.0.0.0' || str_starts_with($canonical, '127.')) {
            return null;
        }

        return $canonical;
    }

    /**
     * Detect ANY identifier (full hostname, short hostname, sysName, primary IP, or
     * discovered extra interface IP) shared by 2+ devices across the fleet so shared
     * RFC1918/VRRP IPs, sysName/hostname collisions, and duplicate short hostnames
     * never leak logs between devices.
     *
     * @param array<int, Device|array<string, mixed>> $devices
     * @param array<int, array<int, string>> $extraIpsByDevice
     * @return array<string, int> Lowercase identifier => device count (>= 2)
     */
    public static function detectAmbiguousAliases(array $devices, array $extraIpsByDevice = []): array
    {
        $aliasToDevices = [];

        $record = static function (string $idVal, string $devId) use (&$aliasToDevices): void {
            $clean = trim($idVal);
            if ($clean === '') {
                return;
            }
            $normIp = self::normalizeIp($clean);
            $key = strtolower($normIp ?? $clean);
            if ($key !== '') {
                $aliasToDevices[$key][$devId] = true;
            }
        };

        foreach ($devices as $idx => $dev) {
            if (is_array($dev)) {
                $rawId = $dev['device_id'] ?? $idx;
                $devId = (string) $rawId;
                $hostname = trim((string) ($dev['hostname'] ?? ''));
                $sysName = trim((string) ($dev['sysName'] ?? ''));
                $ip = trim((string) ($dev['ip'] ?? ''));
                $extraIps = is_array($dev['extra_ips'] ?? null) ? $dev['extra_ips'] : ($extraIpsByDevice[(int) $rawId] ?? []);
            } else {
                $rawId = $dev->device_id ?? $idx;
                $devId = (string) $rawId;
                $hostname = trim((string) ($dev->hostname ?? ''));
                $sysName = trim((string) ($dev->sysName ?? ''));
                $ip = trim((string) ($dev->ip ?? ''));
                $extraIps = $extraIpsByDevice[(int) $rawId] ?? [];
            }

            if ($hostname !== '') {
                $record($hostname, $devId);
                if (filter_var($hostname, FILTER_VALIDATE_IP) === false && str_contains($hostname, '.')) {
                    $short = trim(explode('.', $hostname, 2)[0]);
                    if ($short !== '') {
                        $record($short, $devId);
                    }
                }
            }

            if ($sysName !== '') {
                $record($sysName, $devId);
                if (filter_var($sysName, FILTER_VALIDATE_IP) === false && str_contains($sysName, '.')) {
                    $sysShort = trim(explode('.', $sysName, 2)[0]);
                    if ($sysShort !== '') {
                        $record($sysShort, $devId);
                    }
                }
            }

            if ($ip !== '') {
                $record($ip, $devId);
            }

            foreach ($extraIps as $extraIp) {
                if (is_string($extraIp) && trim($extraIp) !== '') {
                    $record($extraIp, $devId);
                }
            }
        }

        $ambiguous = [];
        foreach ($aliasToDevices as $alias => $ids) {
            if (count($ids) >= 2) {
                $ambiguous[$alias] = count($ids);
            }
        }

        return $ambiguous;
    }

    /**
     * Fetch fleet-wide ambiguous identifiers from LibreNMS (cached 60s).
     * Returns `null` on DB failure so callers fail closed instead of assuming "no duplicates".
     *
     * @return array<string, int>|null
     */
    public static function fleetAmbiguousAliases(bool $includeExtraIps = false): ?array
    {
        if (! class_exists(Device::class)) {
            return [];
        }

        $compute = static function () use ($includeExtraIps): ?array {
            try {
                $rows = Device::query()
                    ->where('disabled', 0)
                    ->select(['device_id', 'hostname', 'sysName', 'ip'])
                    ->get()
                    ->all();

                $extraIps = [];
                if ($includeExtraIps && $rows !== []) {
                    $ids = array_map(static fn (Device $d): int => (int) $d->device_id, $rows);
                    $extraIps = self::bulkExtraIps($ids);
                    if ($extraIps === null) {
                        return null;
                    }
                }

                return self::detectAmbiguousAliases($rows, $extraIps);
            } catch (Throwable) {
                // Fail closed: signal lookup failure to callers instead of claiming zero duplicates.
                return null;
            }
        };

        $cacheKey = 'ambiguous_aliases:'.($includeExtraIps ? 'with_ips' : 'base');
        if (class_exists(CacheManager::class)) {
            $res = CacheManager::remember($cacheKey, 60, $compute);

            return is_array($res) ? $res : null;
        }

        return $compute();
    }

    /**
     * Bulk-load discovered IPv4 and IPv6 addresses for a set of LibreNMS device IDs
     * in two batched SQL queries (zero N+1 queries).
     * Returns `null` on database failure so callers fail closed.
     *
     * @param array<int, int> $deviceIds
     * @return array<int, array<int, string>>|null device_id => list of IPs, or null on DB error
     */
    public static function bulkExtraIps(array $deviceIds): ?array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || ! class_exists(DB::class)) {
            return [];
        }

        $out = [];
        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $v4Rows = DB::table('ipv4_addresses')
                    ->join('ports', 'ports.port_id', '=', 'ipv4_addresses.port_id')
                    ->whereIn('ports.device_id', $chunk)
                    ->select(['ports.device_id', 'ipv4_addresses.ipv4_address'])
                    ->get();
                foreach ($v4Rows as $r) {
                    $ip = trim((string) ($r->ipv4_address ?? ''));
                    if ($ip !== '') {
                        $out[(int) $r->device_id][] = $ip;
                    }
                }

                $v6Rows = DB::table('ipv6_addresses')
                    ->join('ports', 'ports.port_id', '=', 'ipv6_addresses.port_id')
                    ->whereIn('ports.device_id', $chunk)
                    ->select(['ports.device_id', 'ipv6_addresses.ipv6_address'])
                    ->get();
                foreach ($v6Rows as $r) {
                    $ip = trim((string) ($r->ipv6_address ?? ''));
                    if ($ip !== '') {
                        $out[(int) $r->device_id][] = $ip;
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }

        return $out;
    }

    /**
     * Canonical device matcher returning source candidates, suppressed ambiguous aliases,
     * match method, and confidence level.
     *
     * When `$ambiguousAliases` is `null` (database collision lookup failed), fails safely
     * by suppressing short hostnames, sysNames, and extra IPs.
     *
     * @param array<string, mixed> $deviceInfo Keys: device_id, hostname, sysName, ip, extra_ips
     * @param array<string, string|array<int, string>> $deviceMap
     * @param array<string, int>|null $ambiguousAliases Lowercase identifiers shared by 2+ devices, or null if lookup failed
     * @return array{candidates: array<int, string>, suppressed_aliases: array<int, string>, method: string, confidence: string}
     */
    public static function matchDeviceArray(
        array $deviceInfo,
        array $deviceMap = [],
        bool $matchAnyAddress = false,
        ?array $ambiguousAliases = []
    ): array {
        $idKey = isset($deviceInfo['device_id']) ? (string) $deviceInfo['device_id'] : '';
        $hostname = trim((string) ($deviceInfo['hostname'] ?? ''));

        // 1. Explicit device_map override always takes highest priority.
        foreach ([$idKey, $hostname] as $lookup) {
            if ($lookup !== '' && isset($deviceMap[$lookup])) {
                $mapped = $deviceMap[$lookup];
                $cands = is_array($mapped) ? array_values(array_unique($mapped)) : [$mapped];

                return [
                    'candidates' => $cands,
                    'suppressed_aliases' => [],
                    'method' => 'device_map',
                    'confidence' => $cands !== [] ? 'explicit' : 'none',
                ];
            }
        }

        $lookupFailed = $ambiguousAliases === null;
        $ambig = $ambiguousAliases ?? [];

        $candidates = [];
        $suppressed = [];
        $hasFqdnOrHost = false;
        $hasIp = false;

        $pushChecked = static function (?string $val, bool $isIpField = false) use (&$candidates, &$suppressed, $ambig): bool {
            if ($val === null) {
                return false;
            }
            $clean = trim($val);
            if ($clean === '') {
                return false;
            }
            if ($isIpField || filter_var($clean, FILTER_VALIDATE_IP) !== false) {
                $canonicalIp = self::normalizeIp($clean);
                if ($canonicalIp === null) {
                    return false;
                }
                $clean = $canonicalIp;
            }
            if (isset($ambig[strtolower($clean)])) {
                $suppressed[] = $clean;

                return false;
            }
            $candidates[] = $clean;

            return true;
        };

        if ($hostname !== '') {
            $isHostIp = filter_var($hostname, FILTER_VALIDATE_IP) !== false;
            if ($pushChecked($hostname, $isHostIp)) {
                if ($isHostIp) {
                    $hasIp = true;
                } else {
                    $hasFqdnOrHost = true;
                }
            }
        }

        // Only add short hostname if ambiguity check succeeded and it is NOT shared across devices.
        if (! $lookupFailed && $hostname !== '' && filter_var($hostname, FILTER_VALIDATE_IP) === false && str_contains($hostname, '.')) {
            $short = trim(explode('.', $hostname, 2)[0]);
            if ($short !== '') {
                $pushChecked($short, false);
            }
        }

        // Only add sysName if ambiguity check succeeded and it is NOT shared across devices.
        $sysName = isset($deviceInfo['sysName']) ? trim((string) $deviceInfo['sysName']) : '';
        if (! $lookupFailed && $sysName !== '') {
            $pushChecked($sysName, false);
        }

        // Primary management IP (normalized for IPv6 compression & checked for fleet duplication)
        $primaryIp = isset($deviceInfo['ip']) ? trim((string) $deviceInfo['ip']) : '';
        if (! $lookupFailed && $primaryIp !== '' && $pushChecked($primaryIp, true)) {
            $hasIp = true;
        }

        // Extra discovered interface IPs (opt-in via match_any_address, compressed & checked for duplication)
        if (! $lookupFailed && $matchAnyAddress && ! empty($deviceInfo['extra_ips']) && is_array($deviceInfo['extra_ips'])) {
            foreach ($deviceInfo['extra_ips'] as $extraIp) {
                if (is_string($extraIp) && $pushChecked($extraIp, true)) {
                    $hasIp = true;
                }
            }
        }

        $uniqueCandidates = array_values(array_unique($candidates));
        $uniqueSuppressed = array_values(array_unique($suppressed));

        $method = match (true) {
            $uniqueCandidates === [] => 'none',
            $hasFqdnOrHost && $hasIp => 'fqdn+ip',
            $hasFqdnOrHost => 'fqdn',
            $hasIp => 'ip',
            default => 'alias',
        };

        $confidence = match (true) {
            $uniqueCandidates === [] => 'none',
            $hasFqdnOrHost || $hasIp => 'high',
            default => 'medium',
        };

        return [
            'candidates' => $uniqueCandidates,
            'suppressed_aliases' => $uniqueSuppressed,
            'method' => $method,
            'confidence' => $confidence,
        ];
    }

    /**
     * Collect candidate Graylog source identifiers for a LibreNMS Device.
     *
     * @param array<string, mixed> $deviceInfo Keys: device_id, hostname, sysName, ip, display_name, extra_ips
     * @param array<string, string|array<int, string>> $deviceMap
     * @param array<string, int>|null $ambiguousAliases
     * @return array<int, string>
     */
    public static function candidatesFromArray(
        array $deviceInfo,
        array $deviceMap = [],
        bool $matchAnyAddress = false,
        ?array $ambiguousAliases = []
    ): array {
        return self::matchDeviceArray($deviceInfo, $deviceMap, $matchAnyAddress, $ambiguousAliases)['candidates'];
    }

    /**
     * Canonical single-device matcher (Device Tab) using discovered IPs and fleet-wide ambiguous alias detection.
     *
     * @param array<string, int>|null $ambiguousAliases
     * @return array{candidates: array<int, string>, suppressed_aliases: array<int, string>, method: string, confidence: string}
     */
    public static function matchDevice(
        Device $device,
        ?string $deviceMapJson = null,
        ?bool $matchAnyAddress = null,
        ?array $ambiguousAliases = null
    ): array {
        $map = self::parseDeviceMap($deviceMapJson ?? (string) SettingsStore::get('device_map', '{}'));
        $matchAny = $matchAnyAddress ?? (bool) SettingsStore::get('match_any_address', false);
        $ambiguous = $ambiguousAliases ?? self::fleetAmbiguousAliases($matchAny);

        $extraIps = [];
        if ($matchAny && $ambiguous !== null) {
            try {
                if ($device->relationLoaded('ipv4') || method_exists($device, 'ipv4')) {
                    foreach ($device->ipv4()->pluck('ipv4_address')->all() as $ip) {
                        if (is_string($ip)) {
                            $extraIps[] = $ip;
                        }
                    }
                }
                if ($device->relationLoaded('ipv6') || method_exists($device, 'ipv6')) {
                    foreach ($device->ipv6()->pluck('ipv6_address')->all() as $ip) {
                        if (is_string($ip)) {
                            $extraIps[] = $ip;
                        }
                    }
                }
            } catch (Throwable) {
                // Ignore if relations are unavailable.
            }
        }

        return self::matchDeviceArray([
            'device_id' => $device->device_id,
            'hostname' => (string) $device->hostname,
            'sysName' => (string) ($device->sysName ?? ''),
            'ip' => (string) ($device->ip ?? ''),
            'extra_ips' => $extraIps,
        ], $map, $matchAny, $ambiguous);
    }

    /**
     * Collect candidate source identifiers directly from a LibreNMS Device model.
     *
     * @return array<int, string>
     */
    public static function candidatesForDevice(Device $device, ?string $deviceMapJson = null, ?bool $matchAnyAddress = null): array
    {
        return self::matchDevice($device, $deviceMapJson, $matchAnyAddress)['candidates'];
    }

    /**
     * Canonical bulk matcher for Fleet Overview and `graylog:sync-inventory`,
     * ensuring identical matching behavior (including compressed IPv6 addresses
     * and fleet-wide duplicate identifier suppression) as the single-device tab.
     *
     * @param array<int, Device> $devices
     * @param array<string, string|array<int, string>> $deviceMap
     * @param array<string, int>|null $ambiguousAliases
     * @return array<int, array{candidates: array<int, string>, suppressed_aliases: array<int, string>, method: string, confidence: string}>
     */
    public static function matchDevicesBulk(
        array $devices,
        array $deviceMap = [],
        bool $matchAnyAddress = false,
        ?array $ambiguousAliases = null
    ): array {
        $ambiguous = $ambiguousAliases ?? self::fleetAmbiguousAliases($matchAnyAddress);
        $deviceIds = array_map(static fn (Device $d): int => (int) $d->device_id, $devices);
        $extraIpsByDevice = [];
        if ($matchAnyAddress && $ambiguous !== null) {
            $loaded = self::bulkExtraIps($deviceIds);
            if ($loaded === null) {
                $ambiguous = null;
            } else {
                $extraIpsByDevice = $loaded;
            }
        }

        $out = [];
        foreach ($devices as $device) {
            $id = (int) $device->device_id;
            $out[$id] = self::matchDeviceArray([
                'device_id' => $id,
                'hostname' => (string) $device->hostname,
                'sysName' => (string) ($device->sysName ?? ''),
                'ip' => (string) ($device->ip ?? ''),
                'extra_ips' => $extraIpsByDevice[$id] ?? [],
            ], $deviceMap, $matchAnyAddress, $ambiguous);
        }

        return $out;
    }

    /**
     * Build a safe Graylog Lucene clause matching any of the device's identifiers.
     *
     * @param array<int, string> $candidates
     */
    public static function buildDeviceQuery(array $candidates, string $sourceField = 'source', bool $includeRemoteIp = true): string
    {
        $field = SettingsStore::sanitizeField($sourceField);
        $clean = array_values(array_unique(array_filter(array_map('trim', $candidates), static fn (string $v): bool => $v !== '')));

        if ($clean === []) {
            return '';
        }

        $quoted = array_map(static fn (string $v): string => '"'.self::escapeLucenePhrase($v).'"', $clean);
        $sourceClause = $field.':('.implode(' OR ', $quoted).')';

        if (! $includeRemoteIp || $field === 'gl2_remote_ip') {
            return $sourceClause;
        }

        $ips = array_values(array_filter($clean, static fn (string $v): bool => filter_var($v, FILTER_VALIDATE_IP) !== false));
        if ($ips === []) {
            return $sourceClause;
        }

        $quotedIps = array_map(static fn (string $v): string => '"'.self::escapeLucenePhrase($v).'"', $ips);

        return '('.$sourceClause.' OR gl2_remote_ip:('.implode(' OR ', $quotedIps).'))';
    }

    /**
     * Validate a user-supplied Lucene query expression to prevent parenthesis/quote breakout
     * from the mandatory device authorization scope.
     *
     * @return array{ok: bool, query: string, error: string|null}
     */
    public static function validateUserQuery(?string $userQuery): array
    {
        $q = trim((string) $userQuery);
        if ($q === '' || $q === '*') {
            return ['ok' => true, 'query' => '', 'error' => null];
        }

        if (strlen($q) > 2000) {
            return ['ok' => false, 'query' => '', 'error' => 'Search query exceeds maximum length of 2000 characters.'];
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $q) === 1) {
            return ['ok' => false, 'query' => '', 'error' => 'Search query contains invalid control characters.'];
        }

        $len = strlen($q);
        $inQuote = false;
        $escaped = false;
        $parenDepth = 0;
        $bracketDepth = 0;
        $braceDepth = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $q[$i];

            if ($escaped) {
                $escaped = false;
                continue;
            }

            if ($ch === '\\') {
                $escaped = true;
                continue;
            }

            if ($ch === '"') {
                if (! $inQuote && $i > 0 && ! in_array($q[$i - 1], [' ', "\t", ':', '(', '+', '-', '!'], true)) {
                    return ['ok' => false, 'query' => '', 'error' => 'Invalid quote placement in search query.'];
                }
                $inQuote = ! $inQuote;
                continue;
            }

            if ($inQuote) {
                continue;
            }

            if ($ch === '/') {
                // Reject unquoted Lucene regex literals (/.../) to prevent regex-delimiter parser discrepancies.
                $prev = $i > 0 ? $q[$i - 1] : '';
                if ($prev === '' || in_array($prev, [' ', "\t", ':', '(', '+', '-', '!'], true)) {
                    return ['ok' => false, 'query' => '', 'error' => 'Unquoted regex literals (/.../) are not permitted; quote literal paths such as "1/1/48".'];
                }
            }

            if ($ch === '(') {
                $parenDepth++;
                if ($parenDepth > 6) {
                    return ['ok' => false, 'query' => '', 'error' => 'Search query exceeds maximum parenthesis nesting depth (6).'];
                }
            } elseif ($ch === ')') {
                $parenDepth--;
                if ($parenDepth < 0) {
                    return ['ok' => false, 'query' => '', 'error' => 'Unbalanced closing parenthesis in search query.'];
                }
            } elseif ($ch === '[') {
                $bracketDepth++;
            } elseif ($ch === ']') {
                $bracketDepth--;
                if ($bracketDepth < 0) {
                    return ['ok' => false, 'query' => '', 'error' => 'Unbalanced closing bracket in search query.'];
                }
            } elseif ($ch === '{') {
                $braceDepth++;
            } elseif ($ch === '}') {
                $braceDepth--;
                if ($braceDepth < 0) {
                    return ['ok' => false, 'query' => '', 'error' => 'Unbalanced closing brace in search query.'];
                }
            }
        }

        if ($escaped) {
            return ['ok' => false, 'query' => '', 'error' => 'Trailing escape character in search query.'];
        }
        if ($inQuote) {
            return ['ok' => false, 'query' => '', 'error' => 'Unclosed double quote in search query.'];
        }
        if ($parenDepth !== 0) {
            return ['ok' => false, 'query' => '', 'error' => 'Unbalanced opening parenthesis in search query.'];
        }
        if ($bracketDepth !== 0 || $braceDepth !== 0) {
            return ['ok' => false, 'query' => '', 'error' => 'Unbalanced range brackets in search query.'];
        }

        // Reject leading/trailing binary boolean operators that could alter outer clause binding.
        if (preg_match('/^(?:AND|OR|&&|\|\|)(?:\s|$)/i', $q) === 1
            || preg_match('/(?:\s|^)(?:AND|OR|NOT|&&|\|\|)$/i', $q) === 1
        ) {
            return ['ok' => false, 'query' => '', 'error' => 'Invalid leading or trailing boolean operator in search query.'];
        }

        // Configurable query complexity limit on boolean operators.
        $maxClauses = max(5, min(100, (int) SettingsStore::cfg('graylog_plugin.max_query_clauses', 20)));
        if (preg_match_all('/\b(?:AND|OR|NOT)\b|&&|\|\|/i', $q) > $maxClauses) {
            return ['ok' => false, 'query' => '', 'error' => "Search query exceeds maximum boolean complexity limit ({$maxClauses} operators)."];
        }

        return ['ok' => true, 'query' => $q, 'error' => null];
    }

    /**
     * Combine a mandatory device scope query with an optional validated user Lucene query
     * and max syslog severity level.
     *
     * Strictly fails closed: returns '' when $deviceClause is empty or $userQuery is invalid.
     */
    public static function composeQuery(string $deviceClause, ?string $userQuery = null, ?int $maxLevel = null): string
    {
        $scope = trim($deviceClause);
        if ($scope === '') {
            // Fail closed: never allow an empty device scope to become '*' or an unrestricted user query.
            return '';
        }

        $validated = self::validateUserQuery($userQuery);
        if (! $validated['ok']) {
            return '';
        }

        $parts = ['('.$scope.')'];

        if ($validated['query'] !== '') {
            $parts[] = '('.$validated['query'].')';
        }

        if ($maxLevel !== null && $maxLevel >= 0 && $maxLevel <= 7) {
            $parts[] = 'level:<='.$maxLevel;
        }

        return implode(' AND ', $parts);
    }

    public static function escapeLucenePhrase(string $value): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    /**
     * Return OS-aware quick filter presets merged with any user-defined custom filters.
     *
     * @param array<int, array{id?: string, label: string, query: string, level: int|null, os?: string}> $customFilters
     * @return array<int, array{id: string, label: string, query: string, level: int|null, custom?: bool}>
     */
    public static function quickFiltersForOs(?string $os, array $customFilters = [], bool $includeBuiltIn = true): array
    {
        $osLower = strtolower(trim((string) $os));
        $filters = [];

        if ($includeBuiltIn) {
            $filters = [
                ['id' => 'errors', 'label' => 'Errors & Critical', 'query' => '', 'level' => 3],
                ['id' => 'warnings', 'label' => 'Warnings+', 'query' => '', 'level' => 4],
                ['id' => 'link', 'label' => 'Link Up/Down', 'query' => '(link OR interface OR up/down OR LINK-3-UPDOWN OR LINEPROTO)', 'level' => null],
                ['id' => 'auth', 'label' => 'Auth / Login', 'query' => '(auth OR login OR failed OR authentication OR radius OR tacacs)', 'level' => null],
                ['id' => 'config', 'label' => 'Config Changes', 'query' => '(config OR commit OR SYS-5-CONFIG_I OR "configuration changed")', 'level' => null],
            ];

            $firewallOses = ['fortigate', 'fortios', 'panos', 'pfsense', 'opnsense', 'asa', 'ftd', 'sophos', 'checkpoint'];
            $routingOses = ['ios', 'iosxe', 'iosxr', 'nxos', 'junos', 'eos', 'routeros', 'aos', 'aos6', 'aos7', 'aos8', 'vyos', 'frr', 'fortigate', 'fortios', 'comware', 'vrp'];
            $aosOses = ['aos', 'aos6', 'aos7', 'aos8'];
            $linuxOses = ['linux', 'ubuntu', 'debian', 'centos', 'rhel', 'rocky', 'almalinux', 'freebsd', 'proxmox'];

            if (in_array($osLower, $aosOses, true)) {
                $filters[] = ['id' => 'aos_custlog', 'label' => 'Customer Events (CUSTLOG)', 'query' => '"CUSTLOG"', 'level' => null];
                $filters[] = ['id' => 'aos_no_noise', 'label' => 'Hide Flash/MIP Noise', 'query' => 'NOT "flashManager" AND NOT "MIP_GATEWAY"', 'level' => null];
                $filters[] = ['id' => 'aos_dos', 'label' => 'DoS Alerts', 'query' => '(dos OR "Denial of Service")', 'level' => null];
                $filters[] = ['id' => 'aos_arp', 'label' => 'ARP Changes', 'query' => '(arp OR overwritten)', 'level' => null];
            }

            if (in_array($osLower, $firewallOses, true)) {
                $filters[] = ['id' => 'fw_deny', 'label' => 'Firewall Denies', 'query' => '(action:(deny OR drop OR block) OR utmaction:blocked)', 'level' => null];
                $filters[] = ['id' => 'vpn', 'label' => 'VPN / IPsec', 'query' => '(vpn OR ipsec OR tunnel OR ike)', 'level' => null];
            }

            if (in_array($osLower, $routingOses, true)) {
                $filters[] = ['id' => 'routing', 'label' => 'BGP / OSPF', 'query' => '(bgp OR ospf OR isis OR neighbor OR adjacency)', 'level' => null];
            }

            if (in_array($osLower, $linuxOses, true)) {
                $filters[] = ['id' => 'ssh_sudo', 'label' => 'SSH / Sudo', 'query' => '(sshd OR sudo OR pam_unix)', 'level' => null];
                $filters[] = ['id' => 'kernel', 'label' => 'Kernel / OOM', 'query' => '(kernel OR "Out of memory" OR segfault OR systemd)', 'level' => null];
            }
        }

        foreach ($customFilters as $idx => $cf) {
            $scope = trim((string) ($cf['os'] ?? ''));
            if ($scope !== '' && $scope !== '*') {
                $allowed = array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $scope));
                if ($osLower === '' || ! in_array($osLower, $allowed, true)) {
                    continue;
                }
            }

            $filters[] = [
                'id' => (string) ($cf['id'] ?? 'custom_'.$idx),
                'label' => (string) $cf['label'],
                'query' => (string) ($cf['query'] ?? ''),
                'level' => $cf['level'] ?? null,
                'custom' => true,
            ];
        }

        return $filters;
    }
}
