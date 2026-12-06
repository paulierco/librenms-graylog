<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use Throwable;

/**
 * Resolves LibreNMS devices to Graylog 7 Lucene source queries and provides
 * OS-aware quick filters for NOC investigations.
 */
final class DeviceMatcher
{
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
     * Collect candidate Graylog source identifiers for a LibreNMS Device.
     *
     * @param array<string, mixed> $deviceInfo Keys: device_id, hostname, sysName, ip, display_name, extra_ips
     * @param array<string, string|array<int, string>> $deviceMap
     * @return array<int, string>
     */
    public static function candidatesFromArray(array $deviceInfo, array $deviceMap = [], bool $matchAnyAddress = true): array
    {
        $idKey = isset($deviceInfo['device_id']) ? (string) $deviceInfo['device_id'] : '';
        $hostname = trim((string) ($deviceInfo['hostname'] ?? ''));

        // 1. Explicit device_map override takes precedence.
        foreach ([$idKey, $hostname] as $lookup) {
            if ($lookup !== '' && isset($deviceMap[$lookup])) {
                $mapped = $deviceMap[$lookup];

                return is_array($mapped) ? array_values(array_unique($mapped)) : [$mapped];
            }
        }

        $candidates = [];
        $push = static function (?string $val) use (&$candidates): void {
            if ($val === null) {
                return;
            }
            $clean = trim($val);
            if ($clean === '' || $clean === '127.0.0.1' || $clean === '::1' || $clean === '0000:0000:0000:0000:0000:0000:0000:0001') {
                return;
            }
            $candidates[] = $clean;
        };

        $push($hostname);
        if ($hostname !== '' && ! filter_var($hostname, FILTER_VALIDATE_IP) && str_contains($hostname, '.')) {
            $short = explode('.', $hostname, 2)[0];
            if ($short !== '') {
                $push($short);
            }
        }

        $push(isset($deviceInfo['sysName']) ? (string) $deviceInfo['sysName'] : null);
        $push(isset($deviceInfo['ip']) ? (string) $deviceInfo['ip'] : null);

        if ($matchAnyAddress && ! empty($deviceInfo['extra_ips']) && is_array($deviceInfo['extra_ips'])) {
            foreach ($deviceInfo['extra_ips'] as $extraIp) {
                if (is_string($extraIp)) {
                    $push($extraIp);
                }
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * Collect candidate source identifiers directly from a LibreNMS Device model.
     *
     * @return array<int, string>
     */
    public static function candidatesForDevice(Device $device, ?string $deviceMapJson = null, ?bool $matchAnyAddress = null): array
    {
        $map = self::parseDeviceMap($deviceMapJson ?? (string) SettingsStore::get('device_map', '{}'));
        $matchAny = $matchAnyAddress ?? (bool) SettingsStore::get('match_any_address', true);

        $extraIps = [];
        if ($matchAny) {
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

        return self::candidatesFromArray([
            'device_id' => $device->device_id,
            'hostname' => (string) $device->hostname,
            'sysName' => (string) ($device->sysName ?? ''),
            'ip' => (string) ($device->ip ?? ''),
            'extra_ips' => $extraIps,
        ], $map, $matchAny);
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
     * Combine a device scope query with optional user Lucene query and max syslog severity level.
     */
    public static function composeQuery(string $deviceClause, ?string $userQuery = null, ?int $maxLevel = null): string
    {
        $parts = [];

        if (trim($deviceClause) !== '') {
            $parts[] = '('.trim($deviceClause).')';
        }

        $q = trim((string) $userQuery);
        if ($q !== '' && $q !== '*') {
            $parts[] = '('.$q.')';
        }

        if ($maxLevel !== null && $maxLevel >= 0 && $maxLevel <= 7) {
            $parts[] = 'level:<='.$maxLevel;
        }

        if ($parts === []) {
            return '*';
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
                $filters[] = ['id' => 'fw_deny', 'label' => 'Firewall Denies', 'query' => '(action:(deny OR drop OR block OR close) OR "utmaction:blocked")', 'level' => null];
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
