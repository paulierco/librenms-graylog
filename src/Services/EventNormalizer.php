<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

/**
 * Vendor-agnostic network event normalizer and interface extractor.
 *
 * Maps raw syslog messages from Cisco, Alcatel-Lucent OmniSwitch (ALE), Aruba,
 * Juniper, Fortinet, Palo Alto, and Linux into canonical network event types
 * (e.g. `interface.down`, `routing.bgp.down`, `security.mac.flap`) and extracts
 * normalized interface identifiers for port-level log correlation.
 */
final class EventNormalizer
{
    /**
     * Canonical normalized event definitions with human labels, severity hints,
     * and cross-vendor Lucene query expressions for Graylog search.
     *
     * @return array<string, array{label: string, category: string, lucene: string}>
     */
    public static function catalog(): array
    {
        return [
            'interface.down' => [
                'label' => 'Interface Down',
                'category' => 'interface',
                'lucene' => '(("changed state to down" OR "LINK-3-UPDOWN" OR "LINEPROTO-5-UPDOWN" OR "link down" OR "link-down" OR "SNMP_TRAP_LINK_DOWN" OR "port down" OR "operational status down") AND down)',
            ],
            'interface.up' => [
                'label' => 'Interface Up',
                'category' => 'interface',
                'lucene' => '(("changed state to up" OR "LINK-3-UPDOWN" OR "LINEPROTO-5-UPDOWN" OR "link up" OR "link-up" OR "SNMP_TRAP_LINK_UP" OR "port up" OR "operational status up") AND up)',
            ],
            'routing.bgp.down' => [
                'label' => 'BGP Session Down',
                'category' => 'routing',
                'lucene' => '(bgp AND (down OR reset OR idle OR "ADJCHANGE" OR "peer disconnected" OR "notification" OR "hold timer"))',
            ],
            'routing.ospf.down' => [
                'label' => 'OSPF Adjacency Down',
                'category' => 'routing',
                'lucene' => '(ospf AND (down OR "FULL to" OR "EXSTART" OR "DEAD" OR "adjacency lost" OR "neighbor down" OR "state changed"))',
            ],
            'security.auth.failure' => [
                'label' => 'Auth Failure',
                'category' => 'security',
                'lucene' => '(("authentication failed" OR "auth failed" OR "login failed" OR "Failed password" OR "Invalid user" OR "RADIUS" OR "TACACS" OR "802.1x" OR "dot1x") AND (fail OR failed OR reject OR denied OR timeout))',
            ],
            'security.mac.flap' => [
                'label' => 'MAC Flap',
                'category' => 'security',
                'lucene' => '("MACFLAP" OR "mac flap" OR "flapping between" OR "MAC address moved" OR "mac-move" OR "hostflapping")',
            ],
            'security.loop.detected' => [
                'label' => 'Loop / STP Event',
                'category' => 'security',
                'lucene' => '("loopback-detection" OR "loop detected" OR "loop-guard" OR "BPDU" OR "STP" OR "root-guard" OR "topology change")',
            ],
            'system.config.changed' => [
                'label' => 'Config Changed',
                'category' => 'system',
                'lucene' => '("SYS-5-CONFIG_I" OR "UI_COMMIT" OR "configuration changed" OR "config changed" OR "write memory" OR "copy running-config" OR "configured from")',
            ],
            'system.stack.member.lost' => [
                'label' => 'Stack Member Lost',
                'category' => 'system',
                'lucene' => '("STACKMGR" OR "stack member" OR "chassis" OR "virtual-chassis" OR "VC" OR "emp" OR "stack link") AND (down OR lost OR removed OR failed)',
            ],
            'system.power.failure' => [
                'label' => 'Power / PSU Failure',
                'category' => 'system',
                'lucene' => '(("power supply" OR "PSU" OR "FAN" OR "temperature" OR "thermal" OR "overtemp") AND (fail OR failed OR fault OR down OR critical OR removed))',
            ],
            'vpn.tunnel.down' => [
                'label' => 'VPN Tunnel Down',
                'category' => 'vpn',
                'lucene' => '((vpn OR ipsec OR ike OR tunnel) AND (down OR failed OR deleted OR "phase1" OR "phase2" OR "peer-dead" OR "negotiate"))',
            ],
        ];
    }

    /**
     * Return the cross-vendor Lucene query for a canonical event type, or '' if unknown.
     */
    public static function luceneForEvent(string $eventType): string
    {
        $cat = self::catalog();

        return $cat[$eventType]['lucene'] ?? '';
    }

    /**
     * Classify a raw syslog message + optional structured fields into a canonical
     * normalized event type (or null if no canonical pattern matches).
     *
     * @param array<string, mixed> $fields
     */
    public static function classify(string $message, array $fields = []): ?string
    {
        // Respect pre-normalized Graylog pipeline field if present.
        $existing = trim((string) ($fields['network_event'] ?? $fields['event_type'] ?? ''));
        if ($existing !== '' && isset(self::catalog()[$existing])) {
            return $existing;
        }

        $msg = trim($message);
        if ($msg === '') {
            return null;
        }

        // Order matters: check specific security/routing/hardware/VPN patterns before generic link up/down.
        if (preg_match('/\b(MACFLAP|mac[\s_-]?flap|flapping\s+between|MAC\s+address\s+moved|hostflapping|mac-move)\b/i', $msg) === 1) {
            return 'security.mac.flap';
        }

        if (preg_match('/\b(loop\s+detected|loopback[-_\s]?detect|loop[-_\s]?guard|bpdu[\s_-]?guard|root[-_\s]?guard|stp\s+topology\s+change|topology\s+change\s+detected)\b/i', $msg) === 1) {
            return 'security.loop.detected';
        }

        // BGP: decide by final state transition first ("from X to Y", "old state X ... new state Y", "X -> Y").
        // A two-state transition counts as down only when old state was Established (to non-Established) or new state is down.
        $bgpDownTransition = preg_match('/\bbgp\b.*\b(?:from\s+established\s+to\s+(?:idle|down|active|connect|opensent|openconfirm)|old\s+state\s+established\b.*\bnew\s+state\s+(?:idle|down|active|connect|opensent|openconfirm)|established\s*->\s*(?:idle|down|active|connect|opensent|openconfirm)|(?:from\s+\S+\s+to|old\s+state\s+\S+\b.*\bnew\s+state|\S+\s*->)\s*down)\b/i', $msg) === 1;
        $bgpAnyTransition = preg_match('/\bbgp\b.*\b(?:from\s+\S+\s+to|old\s+state\s+\S+\b.*\bnew\s+state|\S+\s*->)\s*\S+\b/i', $msg) === 1;
        if ($bgpDownTransition) {
            return 'routing.bgp.down';
        }
        if (! $bgpAnyTransition
            && (preg_match('/\bbgp\b.*\b(?:from\s+\S+\s+to\s+established|new\s+state\s+established|->\s*established|\bestablished\b)/i', $msg) !== 1
                || preg_match('/\bbgp\b.*\blast\s+state\s+established\b/i', $msg) === 1)
            && preg_match('/\b(bgp\b.*(down|reset|notification|hold\s+timer|peer\s+disconnected)|bgp\b.*\bstate\b.*\bidle\b|BGP-\d-ADJCHANGE.*\bDown\b)/i', $msg) === 1) {
            return 'routing.bgp.down';
        }

        if (preg_match('/\b(ospf\b.*(down|full\s+to|adjacency\s+lost|neighbor\s+down|dead\s+timer)|OSPF-\d-ADJCHG.*\bDown\b)/i', $msg) === 1) {
            return 'routing.ospf.down';
        }

        // VPN/IPsec/IKE/tunnel: decide by final state transition ("from X to Y", "old state X ... new state Y", "X -> Y")
        // or explicit outage phrases; do not treat "SA deleted" as down when the tunnel is up/established.
        if (preg_match('/\b(vpn|ipsec|ike|tunnel)\b.*\b(?:from\s+\S+\s+to|old\s+state\s+\S+\b.*\bnew\s+state|\S+\s*->)\s*down\b/i', $msg) === 1) {
            return 'vpn.tunnel.down';
        }
        if (preg_match('/\b(vpn|ipsec|ike|tunnel)\b.*\b(?:from\s+\S+\s+to|old\s+state\s+\S+\b.*\bnew\s+state|\S+\s*->)\s*(?:up|established)\b/i', $msg) !== 1) {
            if (preg_match('/\b(vpn|ipsec|ike|tunnel)\b.*\b(?:is\s+down|went\s+down|negotiation\s+failed|failed\s+to|could\s+not\s+set\s+up)\b/i', $msg) === 1) {
                return 'vpn.tunnel.down';
            }
            if (preg_match('/\b(vpn|ipsec|ike|tunnel)\b.*\b(down|failed|deleted|peer[-_\s]?dead|expired|error)\b/i', $msg) === 1
                && preg_match('/\b(?:no\s+error|without\s+error|0\s+errors?)\b/i', $msg) !== 1
                && preg_match('/\b(vpn|ipsec|ike|tunnel)\b.*\b(?:up|established)\b/i', $msg) !== 1) {
                return 'vpn.tunnel.down';
            }
        }

        if (preg_match('/\b(power\s+supply|psu|fan\s+tray|fan\s+\d+|overtemp|thermal)\b.*\b(fail|failed|fault|down|removed|critical|alarm)\b/i', $msg) === 1) {
            return 'system.power.failure';
        }

        if (preg_match('/\b(stackmgr|stack\s+member|virtual[-_\s]?chassis|stack\s+link|chassis\s+\d+)\b.*\b(down|lost|removed|failed|disconnected)\b/i', $msg) === 1) {
            return 'system.stack.member.lost';
        }

        if (preg_match('/(SYS-5-CONFIG_I|UI_COMMIT|configuration\s+changed|config\s+changed|configured\s+from|write\s+memory|running-config\s+saved)/i', $msg) === 1) {
            return 'system.config.changed';
        }

        if (preg_match('/\b(authentication\s+failed|auth\s+failed|login\s+fail(?:ed|ure)|failed\s+password|invalid\s+user|access[\s_-]?reject|radius.*timeout|tacacs.*fail|dot1x.*fail|802\.1x.*fail)\b/i', $msg) === 1) {
            return 'security.auth.failure';
        }

        if (preg_match('/\b(changed\s+state\s+to\s+down|link[\s_-]?down|port\s+[\w\/-]+\s+(?:is\s+)?down|operational\s+status\s+down|interface\s+[\w\/-]+\s+(?:lost\s+connectivity|went\s+down|is\s+down)|SNMP_TRAP_LINK_DOWN)\b/i', $msg) === 1) {
            return 'interface.down';
        }

        if (preg_match('/\b(changed\s+state\s+to\s+up|link[\s_-]?up|port\s+[\w\/-]+\s+(?:is\s+)?up|operational\s+status\s+up|interface\s+[\w\/-]+\s+(?:came\s+up|is\s+up)|SNMP_TRAP_LINK_UP)\b/i', $msg) === 1) {
            return 'interface.up';
        }

        return null;
    }

    /**
     * Extract a normalized network interface name from a syslog message
     * (Cisco, Nexus, ALE OmniSwitch, Fortinet, Aruba CX, Juniper, Linux).
     *
     * @param array<string, mixed> $fields
     */
    public static function extractInterface(string $message, array $fields = []): ?string
    {
        foreach (['interface', 'ifname', 'srcintf', 'dstintf', 'devname_port', 'port'] as $f) {
            $val = trim((string) ($fields[$f] ?? ''));
            if ($val !== '' && $val !== '-' && ! ctype_digit($val)) {
                return $val;
            }
        }

        // Cisco IOS / IOS-XE / IOS-XR / NX-OS / Arista EOS long & short names
        // (covers TenGigE0/0/0/1, TwentyFiveGigE1/0/5, HundredGigE1/0/49, Ethernet1, Port-channel10, Vlan100)
        if (preg_match('/\b((?:Ten|TwentyFive|Forty|Hundred)?GigabitEthernet|(?:Ten|TwentyFive|Forty|Hundred)?GigE|FastEthernet|Ethernet|Port-channel|Loopback|Vlan|Gi|Te|Fa|Eth|Po|Twe|Hu)\s*(\d+(?:\/\d+){0,3}(?:\.\d+)?)\b/i', $message, $m) === 1) {
            return $m[1].$m[2];
        }

        // Juniper ge-0/0/1, xe-0/0/0, et-0/0/0, ae0
        if (preg_match('/\b((?:ge|xe|et|fe)-\d+\/\d+\/\d+(?:\.\d+)?|ae\d+(?:\.\d+)?)\b/', $message, $m) === 1) {
            return $m[1];
        }

        // MikroTik RouterOS ether5, sfp-sfpplus1, bridge1, wlan1
        if (preg_match('/\b(ether\d+|sfp(?:-sfpplus)?\d+|bridge\d+|wlan\d+|bonding\d+)\b/i', $message, $m) === 1) {
            return strtolower($m[1]);
        }

        // Fortinet port12, wan1, lan1, internal1
        if (preg_match('/\b(port\d+|wan\d+|lan\d+|dmz\d*|internal\d*)\b/i', $message, $m) === 1) {
            return strtolower($m[1]);
        }

        // Alcatel-Lucent OmniSwitch / Aruba CX chassis/slot/port: "port 1/1/48", "interface 2/1/23", AOS6 "port 1/24", "1/1/24"
        if (preg_match('/\b(?:port|interface|intf|ni)\s+(\d+\/\d+\/\d+)\b/i', $message, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/\b(?:port|interface|intf)\s+(\d+\/\d+)\b/i', $message, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/\b(\d{1,2}\/\d{1,2}\/\d{1,3})\b/', $message, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Generate Lucene search variants for a LibreNMS port (`ifName` / `ifDescr`)
     * so vendor logs using short or long interface names all match.
     *
     * @return array<int, string>
     */
    public static function portSearchVariants(string $ifName, string $ifDescr = ''): array
    {
        $variants = [];
        $push = static function (string $val) use (&$variants): void {
            $clean = trim($val);
            if ($clean === '' || preg_match('/^ifindex\b/i', $clean) === 1) {
                return;
            }
            // Bare numeric port names (e.g. "1") would match almost every message;
            // require a word before the number instead.
            if (ctype_digit($clean)) {
                $variants[] = "port {$clean}";
                $variants[] = "interface {$clean}";

                return;
            }
            $variants[] = $clean;
        };

        $push($ifName);
        if ($ifDescr !== '' && strcasecmp($ifDescr, $ifName) !== 0) {
            // Avoid overly verbose vendor prefixes like "Alcatel-Lucent OS6900 1/1/48" as the only term
            if (preg_match('/\b(\d+\/\d+\/\d+)\b/', $ifDescr, $m) === 1) {
                $push($m[1]);
            } elseif (strlen($ifDescr) <= 32) {
                $push($ifDescr);
            }
        }

        $shortMap = [
            'GigabitEthernet' => 'Gi',
            'TenGigabitEthernet' => 'Te',
            'TwentyFiveGigE' => 'Twe',
            'FortyGigabitEthernet' => 'Fo',
            'HundredGigE' => 'Hu',
            'FastEthernet' => 'Fa',
            'Ethernet' => 'Eth',
            'Port-channel' => 'Po',
        ];

        foreach ([$ifName, $ifDescr] as $raw) {
            $raw = trim($raw);
            if ($raw === '') {
                continue;
            }
            foreach ($shortMap as $long => $short) {
                if (stripos($raw, $long) === 0) {
                    $suffix = substr($raw, strlen($long));
                    $push($short.$suffix);
                    if (preg_match('/^\d+(?:\/\d+){1,2}$/', $suffix) === 1) {
                        $push($suffix);
                    }
                } elseif (stripos($raw, $short) === 0 && preg_match('/^\d+(?:\/\d+){1,2}/', substr($raw, strlen($short))) === 1) {
                    $suffix = substr($raw, strlen($short));
                    $push($long.$suffix);
                }
            }
            if (preg_match('/\b(\d+\/\d+\/\d+)\b/', $raw, $m) === 1) {
                $push($m[1]);
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * Build a safe Graylog Lucene clause matching any variant of a LibreNMS port.
     */
    public static function buildPortLuceneClause(string $ifName, string $ifDescr = ''): string
    {
        $variants = self::portSearchVariants($ifName, $ifDescr);
        if ($variants === []) {
            return '';
        }

        $quoted = array_map(
            static fn (string $v): string => '"'.DeviceMatcher::escapeLucenePhrase($v).'"',
            $variants
        );

        return '('.implode(' OR ', $quoted).')';
    }

    /**
     * Return a concise vendor-specific syslog onboarding/remediation snippet
     * for silent LibreNMS devices.
     */
    public static function syslogRemediationHint(?string $os, ?string $syslogHost = null, ?int $syslogPort = null): string
    {
        $osLower = strtolower(trim((string) $os));
        $host = trim((string) ($syslogHost ?? (class_exists(SettingsStore::class) ? SettingsStore::cfg('graylog_plugin.syslog_host', '') : '')));
        if ($host === '') {
            $host = '<GRAYLOG_IP>';
        }
        $port = $syslogPort ?? (class_exists(SettingsStore::class) ? (int) SettingsStore::cfg('graylog_plugin.syslog_port', 514) : 514);
        $port = max(1, min(65535, $port));

        return match (true) {
            in_array($osLower, ['aos', 'aos6', 'aos7', 'aos8'], true) => "swlog output socket {$host} {$port} && swlog advanced enable && write memory",
            in_array($osLower, ['ios', 'iosxe', 'iosxr', 'nxos'], true) => "logging host {$host} transport udp port {$port} && logging trap informational",
            in_array($osLower, ['fortigate', 'fortios'], true) => "config log syslogd setting -> set status enable; set server {$host}; set port {$port}; end",
            in_array($osLower, ['junos'], true) => "set system syslog host {$host} any info",
            in_array($osLower, ['arubaos-cx', 'arubaos', 'procurve'], true) => "logging {$host} udp {$port}",
            in_array($osLower, ['routeros'], true) => "/system logging action add name=graylog target=remote remote={$host} remote-port={$port}",
            in_array($osLower, ['linux', 'ubuntu', 'debian', 'centos', 'rhel', 'rocky', 'proxmox'], true) => "echo \"*.* @{$host}:{$port}\" > /etc/rsyslog.d/90-graylog.conf && systemctl restart rsyslog",
            default => "Configure UDP/TCP {$port} syslog forwarding to {$host} and verify source hostname/IP matches LibreNMS.",
        };
    }

    /**
     * Extract administrator username, access method, and source IP from a
     * configuration-change syslog message (Cisco, Juniper, ALE, Fortinet, Aruba, Linux).
     *
     * @param array<string, mixed> $fields
     * @return array{user: string|null, method: string|null, source_ip: string|null}
     */
    public static function extractConfigChangeActor(string $message, array $fields = []): array
    {
        $user = null;
        foreach (['user', 'username', 'admin', 'actor'] as $f) {
            $v = trim((string) ($fields[$f] ?? ''));
            if ($v !== '' && $v !== '-') {
                $user = $v;
                break;
            }
        }
        if ($user === null) {
            if (preg_match('/\b(?:by|user|username|admin|from\s+user)\s+["\']?([A-Za-z0-9._@-]{2,48})["\']?/i', $message, $m) === 1) {
                $candidate = $m[1];
                if (! in_array(strtolower($candidate), ['console', 'vty0', 'vty1', 'ssh', 'https', 'http', 'snmp', 'system', 'unknown'], true)) {
                    $user = $candidate;
                }
            }
        }

        $method = null;
        if (preg_match('/\b(ssh|https|http|netconf|restconf|console|vty\d*|telnet|snmp|gui|web|api)\b/i', $message, $m) === 1) {
            $rawM = strtoupper($m[1]);
            $method = str_starts_with($rawM, 'VTY') ? 'SSH/VTY' : $rawM;
        }

        $sourceIp = null;
        foreach (['srcip', 'client_ip', 'remote_ip', 'source_ip'] as $f) {
            $v = trim((string) ($fields[$f] ?? ''));
            if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP) !== false) {
                $sourceIp = $v;
                break;
            }
        }
        if ($sourceIp === null && preg_match('/\b((?:\d{1,3}\.){3}\d{1,3})\b/', $message, $m) === 1) {
            if (filter_var($m[1], FILTER_VALIDATE_IP) !== false) {
                $sourceIp = $m[1];
            }
        }

        return [
            'user' => $user,
            'method' => $method,
            'source_ip' => $sourceIp,
        ];
    }
}
