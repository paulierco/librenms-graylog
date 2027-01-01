<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use Throwable;

/**
 * Statistical log-pattern fingerprinting and anomaly detection (no LLM required).
 *
 * Normalizes variable tokens (IPs, MACs, ports, PIDs, hex, timestamps, numbers)
 * into stable pattern templates, compares current counts against a rolling local
 * baseline, and flags first-seen patterns, volume spikes, and multi-device outbreaks.
 */
final class PatternAnalyzer
{
    public const FIRST_SEEN_WINDOW_SECONDS = 86400;

    public static function defaultBaselinePath(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/graylog-plugin/pattern-baseline.json');
            } catch (Throwable) {
                // Fall through
            }
        }

        return sys_get_temp_dir().'/librenms-graylog-pattern-baseline.json';
    }

    /**
     * Normalize a raw syslog message into a stable pattern template.
     */
    public static function fingerprint(string $message): string
    {
        $s = trim($message);
        if ($s === '') {
            return '';
        }

        // ISO timestamps
        $s = preg_replace('/\b\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?\b/', '<ts>', $s) ?? $s;
        // MAC addresses
        $s = preg_replace('/\b(?:[0-9a-fA-F]{2}[:-]){5}[0-9a-fA-F]{2}\b/', '<mac>', $s) ?? $s;
        // IPv4 addresses
        $s = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '<ip>', $s) ?? $s;
        // IPv6 addresses
        $s = preg_replace('/\b(?:[0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}\b/', '<ipv6>', $s) ?? $s;
        // Chassis/slot/port numbers (e.g. 1/1/48, 2/1/23)
        $s = preg_replace('/\b\d+\/\d+\/\d+\b/', '<port>', $s) ?? $s;
        // Hex literals
        $s = preg_replace('/\b0x[0-9a-fA-F]+\b/', '<hex>', $s) ?? $s;
        // PIDs in brackets
        $s = preg_replace('/\[\d+\]/', '[<pid>]', $s) ?? $s;
        // Standalone integers
        $s = preg_replace('/\b\d+\b/', '<n>', $s) ?? $s;
        // Collapse whitespace
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;

        return trim($s);
    }

    public static function hash(string $template): string
    {
        return substr(sha1(strtolower($template)), 0, 12);
    }

    /**
     * Detect anomalous log patterns (first-seen patterns, volume spikes, multi-device outbreaks).
     *
     * @param array<int, array<string, mixed>> $rows Normalized Graylog message rows
     * @param array<int|string, int|array{count: int, first_seen?: int}> $baselineCounts Map of pattern hash => baseline count or {count, first_seen}
     * @param array<int, string> $ignoredHashes Pattern hashes muted by the operator
     * @param int|null $now Optional UNIX timestamp (for deterministic clock testing)
     * @return array<int, array{
     *     hash: string,
     *     template: string,
     *     sample: string,
     *     count: int,
     *     baseline: int,
     *     change_pct: int|null,
     *     is_new: bool,
     *     affected_sources: int,
     *     sources: array<int, string>,
     *     normalized_event: string|null,
     *     first_seen: string,
     *     last_seen: string,
     *     severity: int|null
     * }>
     */
    public static function analyze(array $rows, array $baselineCounts = [], array $ignoredHashes = [], ?int $now = null): array
    {
        $ignoredSet = array_flip($ignoredHashes);
        $groups = [];

        foreach ($rows as $row) {
            $msg = trim((string) ($row['message'] ?? ''));
            if ($msg === '') {
                continue;
            }
            $tpl = self::fingerprint($msg);
            $h = self::hash($tpl);
            if (isset($ignoredSet[$h])) {
                continue;
            }

            $src = trim((string) ($row['source'] ?? $row['gl2_remote_ip'] ?? ''));
            $ts = (string) ($row['timestamp'] ?? '');
            $lvl = isset($row['level']) && is_int($row['level']) ? $row['level'] : null;

            if (! isset($groups[$h])) {
                $groups[$h] = [
                    'hash' => $h,
                    'template' => $tpl,
                    'sample' => $msg,
                    'count' => 0,
                    'sources' => [],
                    'normalized_event' => $row['normalized_event'] ?? null,
                    'first_seen' => $ts,
                    'last_seen' => $ts,
                    'severity' => $lvl,
                ];
            }

            $groups[$h]['count']++;
            if ($src !== '') {
                $groups[$h]['sources'][$src] = true;
            }
            if ($ts !== '' && ($groups[$h]['first_seen'] === '' || $ts < $groups[$h]['first_seen'])) {
                $groups[$h]['first_seen'] = $ts;
            }
            if ($ts !== '' && ($groups[$h]['last_seen'] === '' || $ts > $groups[$h]['last_seen'])) {
                $groups[$h]['last_seen'] = $ts;
            }
            if ($lvl !== null && ($groups[$h]['severity'] === null || $lvl < $groups[$h]['severity'])) {
                $groups[$h]['severity'] = $lvl;
            }
        }

        $anomalies = [];
        $hasBaseline = $baselineCounts !== [];
        $nowTs = $now ?? time();

        foreach ($groups as $h => $g) {
            $entry = $baselineCounts[$h] ?? null;
            if (is_array($entry)) {
                $base = max(0, (int) ($entry['count'] ?? 0));
                $entryFirstSeen = isset($entry['first_seen']) && is_numeric($entry['first_seen'])
                    ? (int) $entry['first_seen']
                    : null;
            } elseif (is_numeric($entry)) {
                $base = max(0, (int) $entry);
                $entryFirstSeen = null;
            } else {
                $base = 0;
                $entryFirstSeen = null;
            }

            $withinFirstSeenWindow = $entryFirstSeen !== null && ($nowTs - $entryFirstSeen) < self::FIRST_SEEN_WINDOW_SECONDS;
            $isNew = $hasBaseline && (($base === 0 && $entryFirstSeen === null) || $withinFirstSeenWindow);
            $changePct = $base > 0 ? (int) round((($g['count'] - $base) / $base) * 100) : null;
            $srcList = array_keys($g['sources']);
            $affected = count($srcList);

            // Surface anomalies that are: new patterns, >=100% spike over baseline, multi-device errors/warnings, or high-frequency recurring errors.
            $isSpike = $changePct !== null && $changePct >= 100 && $g['count'] >= 3;
            $isMultiDevice = $affected >= 2 && $g['severity'] !== null && $g['severity'] <= 4;
            $isNotableNew = $isNew && ($g['count'] >= 2 || ($g['severity'] !== null && $g['severity'] <= 4));
            $isRecurringError = ! $hasBaseline && $g['count'] >= 3 && ($g['severity'] !== null && $g['severity'] <= 4);

            if (! $isSpike && ! $isNotableNew && ! $isMultiDevice && ! $isRecurringError) {
                continue;
            }

            $anomalies[] = [
                'hash' => $h,
                'template' => $g['template'],
                'sample' => $g['sample'],
                'count' => $g['count'],
                'baseline' => $base,
                'change_pct' => $changePct,
                'is_new' => $isNew,
                'affected_sources' => $affected,
                'sources' => array_slice($srcList, 0, 10),
                'normalized_event' => $g['normalized_event'],
                'first_seen' => $g['first_seen'],
                'last_seen' => $g['last_seen'],
                'severity' => $g['severity'],
            ];
        }

        usort($anomalies, static function (array $a, array $b): int {
            $scoreA = ($a['is_new'] ? 1000 : 0) + ($a['change_pct'] ?? 0) + ($a['affected_sources'] * 50) + $a['count'];
            $scoreB = ($b['is_new'] ? 1000 : 0) + ($b['change_pct'] ?? 0) + ($b['affected_sources'] * 50) + $b['count'];

            return $scoreB <=> $scoreA;
        });

        return array_slice($anomalies, 0, 15);
    }

    /**
     * Load rolling pattern baseline entries. When $expectedRangeSeconds is provided,
     * returns [] unless the persisted baseline was recorded for that exact range.
     * Legacy v1.3.1 integer entries without `first_seen` are converted as already known.
     *
     * @return array<int|string, array{count: int, first_seen: int}>
     */
    public static function loadBaseline(?string $path = null, ?int $expectedRangeSeconds = null, ?int $now = null): array
    {
        $file = $path ?? self::defaultBaselinePath();
        if (! is_file($file) || ! is_readable($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }
        if ($expectedRangeSeconds !== null) {
            if (! isset($decoded['range']) || ! is_int($decoded['range']) || $decoded['range'] !== $expectedRangeSeconds) {
                return [];
            }
        }
        if (! is_array($decoded['patterns'] ?? null)) {
            return [];
        }

        $knownTs = ($now ?? time()) - self::FIRST_SEEN_WINDOW_SECONDS - 1;
        $out = [];
        foreach ($decoded['patterns'] as $h => $val) {
            if (is_array($val)) {
                $cnt = max(1, (int) ($val['count'] ?? 1));
                $fs = isset($val['first_seen']) && is_numeric($val['first_seen'])
                    ? (int) $val['first_seen']
                    : $knownTs;
                $out[$h] = ['count' => $cnt, 'first_seen' => $fs];
            } elseif (is_numeric($val)) {
                $out[$h] = ['count' => max(1, (int) $val), 'first_seen' => $knownTs];
            }
        }

        return $out;
    }

    /**
     * Update a rolling baseline from redacted rows, recording `first_seen` once per pattern
     * and never overwriting it. On initial baseline creation ($prevBase === []), all initially
     * seen patterns are marked already known so everything is not flagged as "First seen".
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int|string, int|array{count: int, first_seen?: int}> $prevBase
     * @return array<int|string, array{count: int, first_seen: int}>
     */
    public static function updateBaseline(array $rows, array $prevBase, ?int $now = null): array
    {
        $nowTs = $now ?? time();
        $knownTs = $nowTs - self::FIRST_SEEN_WINDOW_SECONDS - 1;
        $isInitial = $prevBase === [];

        $next = [];
        foreach ($prevBase as $h => $val) {
            if (is_array($val)) {
                $next[$h] = [
                    'count' => max(1, (int) ($val['count'] ?? 1)),
                    'first_seen' => isset($val['first_seen']) && is_numeric($val['first_seen']) ? (int) $val['first_seen'] : $knownTs,
                ];
            } elseif (is_numeric($val)) {
                $next[$h] = ['count' => max(1, (int) $val), 'first_seen' => $knownTs];
            }
        }

        $curCounts = [];
        foreach ($rows as $row) {
            $tpl = self::fingerprint((string) ($row['message'] ?? ''));
            if ($tpl === '') {
                continue;
            }
            $h = self::hash($tpl);
            $curCounts[$h] = ($curCounts[$h] ?? 0) + 1;
        }

        foreach ($curCounts as $h => $cnt) {
            if (isset($next[$h])) {
                $oldCount = $next[$h]['count'];
                $firstSeen = $next[$h]['first_seen'];
                $updatedCount = max(1, (int) round(($oldCount * 0.7) + ($cnt * 0.3)));
                unset($next[$h]);
                $next[$h] = ['count' => $updatedCount, 'first_seen' => $firstSeen];
            } else {
                $next[$h] = [
                    'count' => $cnt,
                    'first_seen' => $isInitial ? $knownTs : $nowTs,
                ];
            }
        }

        return $next;
    }

    /**
     * Atomically persist rolling pattern baseline entries (keeping the 2,000 most
     * recently seen patterns while preserving string and numeric hash keys).
     *
     * @param array<int|string, int|array{count: int, first_seen?: int}> $patterns
     */
    public static function saveBaseline(array $patterns, ?string $path = null, ?int $rangeSeconds = null, ?int $now = null): bool
    {
        $file = $path ?? self::defaultBaselinePath();
        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        $nowTs = $now ?? time();
        $knownTs = $nowTs - self::FIRST_SEEN_WINDOW_SECONDS - 1;
        $normalized = [];
        foreach ($patterns as $h => $val) {
            if (is_array($val)) {
                $normalized[$h] = [
                    'count' => max(1, (int) ($val['count'] ?? 1)),
                    'first_seen' => isset($val['first_seen']) && is_numeric($val['first_seen']) ? (int) $val['first_seen'] : $knownTs,
                ];
            } elseif (is_numeric($val)) {
                $normalized[$h] = ['count' => max(1, (int) $val), 'first_seen' => $knownTs];
            }
        }

        $trimmed = count($normalized) > 2000 ? array_slice($normalized, -2000, 2000, true) : $normalized;
        $payload = [
            'version' => 2,
            'updated_at' => $nowTs,
            'range' => $rangeSeconds,
            'patterns' => (object) $trimmed,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            return false;
        }
        $tmp = $file.'.tmp.'.getmypid();
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }

        return @rename($tmp, $file);
    }
}
