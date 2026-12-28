<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

/**
 * Pure statistical, timerange, histogram, subsystem, and URL helpers
 * shared across Device, Fleet, and Explorer views.
 */
final class HistogramBuilder
{
    public const MAX_WINDOW_SECONDS = 2592000; // 30 days

    /**
     * Build a deterministic cache key fingerprint covering the Graylog server URL,
     * configured default stream filters, and source field name.
     *
     * @param array<int, string> $streamsFilter
     */
    public static function cacheFingerprint(string $baseUrl, array $streamsFilter = [], string $sourceField = 'source'): string
    {
        $sortedStreams = array_values(array_unique(array_filter(array_map('trim', $streamsFilter), static fn (string $s): bool => $s !== '')));
        sort($sortedStreams);

        return substr(hash('sha256', GraylogClient::normalizeBaseUrl($baseUrl).'|'.implode(',', $sortedStreams).'|'.trim($sourceField)), 0, 12);
    }

    /**
     * Validate and bound an absolute time window (`from`..`to`), rejecting malformed dates,
     * inverted windows, or spans exceeding $maxDurationSeconds.
     *
     * @return array{ok: bool, from: string, to: string, duration: int, error: string|null}
     */
    public static function validateAbsoluteTimerange(string $fromIso, string $toIso, int $maxDurationSeconds = self::MAX_WINDOW_SECONDS): array
    {
        if (trim($fromIso) === '' || trim($toIso) === '') {
            return ['ok' => false, 'from' => '', 'to' => '', 'duration' => 0, 'error' => 'Both "from" and "to" timestamps are required for an absolute time range.'];
        }

        $fromTs = strtotime($fromIso);
        $toTs = strtotime($toIso);
        if ($fromTs === false || $toTs === false) {
            return ['ok' => false, 'from' => '', 'to' => '', 'duration' => 0, 'error' => 'Invalid ISO-8601 timestamp in absolute time range.'];
        }

        $duration = $toTs - $fromTs;
        if ($duration <= 0) {
            return ['ok' => false, 'from' => '', 'to' => '', 'duration' => 0, 'error' => 'Absolute time range "to" must be after "from".'];
        }

        if ($duration > $maxDurationSeconds) {
            return [
                'ok' => false,
                'from' => '',
                'to' => '',
                'duration' => $duration,
                'error' => sprintf('Absolute time range exceeds the maximum allowed window of %d days.', (int) floor($maxDurationSeconds / 86400)),
            ];
        }

        return [
            'ok' => true,
            'from' => gmdate('Y-m-d\TH:i:s.000\Z', $fromTs),
            'to' => gmdate('Y-m-d\TH:i:s.000\Z', $toTs),
            'duration' => $duration,
            'error' => null,
        ];
    }

    /**
     * Build a Graylog 7 web UI deep link preserving query, timerange, and stream.
     *
     * @param array<string, mixed> $timerange
     * @param array<int, string> $streams
     */
    public static function buildDeepLink(string $publicBaseUrl, string $query, array $timerange, array $streams = []): string
    {
        $base = GraylogClient::normalizeBaseUrl($publicBaseUrl);
        if ($base === '') {
            return '';
        }

        $params = [
            'q' => trim($query) !== '' ? trim($query) : '*',
        ];

        if (($timerange['type'] ?? '') === 'absolute' && ! empty($timerange['from']) && ! empty($timerange['to'])) {
            $params['rangetype'] = 'absolute';
            $params['from'] = (string) $timerange['from'];
            $params['to'] = (string) $timerange['to'];
        } else {
            $params['rangetype'] = 'relative';
            $params['relative'] = (string) ($timerange['from'] ?? 3600);
        }

        $cleanStreams = array_values(array_filter(array_map('trim', $streams), static fn (string $s): bool => $s !== ''));
        if ($cleanStreams !== []) {
            $params['streams'] = implode(',', $cleanStreams);
        }

        return $base.'/search?'.http_build_query($params);
    }

    /**
     * Build a full-window severity-stacked histogram (including empty time buckets for quiet periods)
     * and matching severity totals directly from Graylog's server-side `groups=[timestamp, level]`
     * aggregation. Independent of pagination.
     *
     * @param array<int, array<string, mixed>> $aggRows
     * @param array<string, mixed> $effectiveTimerange
     * @return array{
     *     buckets: array<int, array{bucket: string, start_iso: string, end_iso: string, error: int, warning: int, info: int, unknown: int, total: int}>,
     *     severity_totals: array{error: int, warning: int, info: int, unknown: int, total: int},
     *     bucket_seconds: int
     * }
     */
    public static function buildFromAggregate(
        array $aggRows,
        array $effectiveTimerange = [],
        int $rangeSeconds = 3600,
        ?int $nowTs = null
    ): array {
        $now = $nowTs ?? time();
        $fromTs = ! empty($effectiveTimerange['from']) ? strtotime((string) $effectiveTimerange['from']) : false;
        $toTs = ! empty($effectiveTimerange['to']) ? strtotime((string) $effectiveTimerange['to']) : false;

        if ($fromTs === false || $toTs === false || $toTs <= $fromTs) {
            $toTs = $now;
            $fromTs = $now - max(60, $rangeSeconds);
        }

        $windowSpan = max(60, $toTs - $fromTs);

        $parsed = [];
        $uniqueTs = [];
        foreach ($aggRows as $row) {
            $rawTs = $row['timestamp'] ?? null;
            $ts = is_numeric($rawTs)
                ? (int) $rawTs
                : strtotime((string) $rawTs);
            if ($ts === false || $ts <= 0) {
                continue;
            }
            $cnt = max(0, (int) ($row['count'] ?? 0));
            $lvlRaw = $row['level'] ?? null;
            $lvl = (is_numeric($lvlRaw) && (int) $lvlRaw >= 0 && (int) $lvlRaw <= 7) ? (int) $lvlRaw : null;
            $parsed[] = ['ts' => $ts, 'level' => $lvl, 'count' => $cnt];
            $uniqueTs[$ts] = true;
        }

        $defaultBucket = match (true) {
            $windowSpan <= 900 => 60,
            $windowSpan <= 3600 => 120,
            $windowSpan <= 21600 => 600,
            $windowSpan <= 86400 => 1800,
            $windowSpan <= 604800 => 14400,
            default => 86400,
        };

        $bucketSeconds = $defaultBucket;
        if (count($uniqueTs) >= 2) {
            $sortedTs = array_keys($uniqueTs);
            sort($sortedTs);
            $minDelta = null;
            for ($i = 1, $n = count($sortedTs); $i < $n; $i++) {
                $delta = $sortedTs[$i] - $sortedTs[$i - 1];
                if ($delta > 0 && ($minDelta === null || $delta < $minDelta)) {
                    $minDelta = $delta;
                }
            }
            if ($minDelta !== null && $minDelta >= 60 && $minDelta <= $defaultBucket) {
                $estimatedBuckets = (int) ceil($windowSpan / $minDelta);
                if ($estimatedBuckets >= 2 && $estimatedBuckets <= 72) {
                    $bucketSeconds = $minDelta;
                }
            }
        }

        $dateFmt = match (true) {
            $bucketSeconds < 60 => 'H:i:s',
            $windowSpan > 86400 => 'm-d H:i',
            default => 'H:i',
        };

        $startSlot = (int) (floor($fromTs / $bucketSeconds) * $bucketSeconds);
        $endSlot = (int) (floor($toTs / $bucketSeconds) * $bucketSeconds);

        $buckets = [];
        for ($slot = $startSlot; $slot <= $endSlot; $slot += $bucketSeconds) {
            $buckets[$slot] = [
                'bucket' => gmdate($dateFmt, $slot),
                'start_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot),
                'end_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot + $bucketSeconds),
                'error' => 0,
                'warning' => 0,
                'info' => 0,
                'unknown' => 0,
                'total' => 0,
            ];
        }

        $totals = ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0];

        foreach ($parsed as $item) {
            $slot = (int) (floor($item['ts'] / $bucketSeconds) * $bucketSeconds);
            if (! isset($buckets[$slot])) {
                $buckets[$slot] = [
                    'bucket' => gmdate($dateFmt, $slot),
                    'start_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot),
                    'end_iso' => gmdate('Y-m-d\TH:i:s\Z', $slot + $bucketSeconds),
                    'error' => 0,
                    'warning' => 0,
                    'info' => 0,
                    'unknown' => 0,
                    'total' => 0,
                ];
            }

            $cnt = $item['count'];
            $lvl = $item['level'];
            if ($lvl === null) {
                $buckets[$slot]['unknown'] += $cnt;
                $totals['unknown'] += $cnt;
            } elseif ($lvl <= 3) {
                $buckets[$slot]['error'] += $cnt;
                $totals['error'] += $cnt;
            } elseif ($lvl === 4) {
                $buckets[$slot]['warning'] += $cnt;
                $totals['warning'] += $cnt;
            } else {
                $buckets[$slot]['info'] += $cnt;
                $totals['info'] += $cnt;
            }
            $buckets[$slot]['total'] += $cnt;
            $totals['total'] += $cnt;
        }

        ksort($buckets);

        return [
            'buckets' => array_values($buckets),
            'severity_totals' => $totals,
            'bucket_seconds' => $bucketSeconds,
        ];
    }

    /**
     * Bucket retrieved messages into a severity-stacked histogram (Emergency..Error, Warning, Info..Debug).
     * Fallback helper when server-side time-bucket aggregation is unavailable.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{bucket: string, error: int, warning: int, info: int, unknown: int, total: int}>
     */
    public static function buildFromRows(array $rows, int $rangeSeconds = 3600): array
    {
        if ($rows === []) {
            return [];
        }

        $timestamps = [];
        foreach ($rows as $idx => $row) {
            $ts = strtotime((string) ($row['timestamp'] ?? ''));
            if ($ts !== false) {
                $timestamps[$idx] = $ts;
            }
        }

        if ($timestamps === []) {
            return [];
        }

        $minTs = min($timestamps);
        $maxTs = max($timestamps);
        $span = max(1, $maxTs - $minTs);

        $bucketSeconds = match (true) {
            $span <= 60 => 5,
            $span <= 180 => 10,
            $span <= 600 => 30,
            $span <= 1800 => 60,
            $span <= 7200 => 300,
            $span <= 21600 => 900,
            $span <= 86400 => 3600,
            default => 21600,
        };

        $dateFmt = match (true) {
            $bucketSeconds < 60 => 'H:i:s',
            $span > 86400 => 'm-d H:i',
            default => 'H:i',
        };

        $buckets = [];
        foreach ($timestamps as $idx => $ts) {
            $row = $rows[$idx];
            $slot = (int) (floor($ts / $bucketSeconds) * $bucketSeconds);
            $label = gmdate($dateFmt, $slot);

            if (! isset($buckets[$slot])) {
                $buckets[$slot] = ['bucket' => $label, 'error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0];
            }

            $lvl = $row['level'] ?? null;
            if (! is_int($lvl) || $lvl < 0 || $lvl > 7) {
                $buckets[$slot]['unknown']++;
            } elseif ($lvl <= 3) {
                $buckets[$slot]['error']++;
            } elseif ($lvl === 4) {
                $buckets[$slot]['warning']++;
            } else {
                $buckets[$slot]['info']++;
            }
            $buckets[$slot]['total']++;
        }

        ksort($buckets);

        return array_values($buckets);
    }

    /**
     * Summarize extracted subsystems across returned rows for clickable filter/exclude chips.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{name: string, count: int, errors: int, warnings: int}>
     */
    public static function summarizeSubsystems(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['subsystem'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (! isset($counts[$name])) {
                $counts[$name] = ['name' => $name, 'count' => 0, 'errors' => 0, 'warnings' => 0];
            }
            $counts[$name]['count']++;
            $lvl = $row['level'] ?? null;
            if (is_int($lvl) && $lvl <= 3) {
                $counts[$name]['errors']++;
            } elseif (is_int($lvl) && $lvl === 4) {
                $counts[$name]['warnings']++;
            }
        }

        usort($counts, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_slice($counts, 0, 14);
    }

    /**
     * Aggregate Graylog `groups=level` rows into Error/Warning/Info/Unknown/Total window counts.
     *
     * @param array<int, array<string, mixed>> $aggRows
     * @return array{error: int, warning: int, info: int, unknown: int, total: int}
     */
    public static function summarizeSeverityAggregate(array $aggRows): array
    {
        $out = ['error' => 0, 'warning' => 0, 'info' => 0, 'unknown' => 0, 'total' => 0];
        foreach ($aggRows as $row) {
            $cnt = (int) ($row['count'] ?? 0);
            $lvlRaw = $row['level'] ?? null;
            $lvl = (is_numeric($lvlRaw) && (int) $lvlRaw >= 0 && (int) $lvlRaw <= 7) ? (int) $lvlRaw : null;

            if ($lvl === null) {
                $out['unknown'] += $cnt;
            } elseif ($lvl <= 3) {
                $out['error'] += $cnt;
            } elseif ($lvl === 4) {
                $out['warning'] += $cnt;
            } else {
                $out['info'] += $cnt;
            }
            $out['total'] += $cnt;
        }

        return $out;
    }

    /**
     * Parse a comma-separated list of Graylog stream IDs.
     *
     * @return array<int, string>
     */
    public static function parseStreamList(string $csv): array
    {
        if (trim($csv) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $csv)), static fn (string $s): bool => $s !== ''));
    }

    /**
     * Return the normalized public Graylog web UI base URL (falling back to API URL).
     */
    public static function publicBaseUrl(): string
    {
        $public = trim((string) SettingsStore::get('public_url', ''));
        if ($public !== '') {
            return GraylogClient::normalizeBaseUrl($public);
        }

        return GraylogClient::normalizeBaseUrl((string) SettingsStore::get('url', ''));
    }
}
