<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use Throwable;

/**
 * Local cached Graylog source inventory (JSON file under storage/app/graylog-plugin/).
 *
 * Populated periodically via `php artisan graylog:sync-inventory` so large fleets
 * (1,000-10,000+ devices) get instant, exhaustive Fleet Overview audits without
 * hitting Graylog's per-request aggregation bucket cap.
 */
final class SourceInventoryStore
{
    public const INVENTORY_VERSION = 2;
    public const DEFAULT_MAX_AGE_SECONDS = 900;

    public static function defaultPath(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/graylog-plugin/source-inventory.json');
            } catch (Throwable) {
                // Fall back below
            }
        }

        return sys_get_temp_dir().'/librenms-graylog-source-inventory.json';
    }

    /**
     * Load a cached inventory snapshot if it exists, matches the requested window
     * and config context (URL, source_field, default_streams, match_any_address),
     * and is fresher than $maxAgeSeconds.
     *
     * @param array<string, mixed> $expectedContext
     * @return array<string, mixed>|null
     */
    public static function read(
        ?int $rangeSeconds = null,
        int $maxAgeSeconds = self::DEFAULT_MAX_AGE_SECONDS,
        ?string $path = null,
        array $expectedContext = []
    ): ?array {
        $file = $path ?? self::defaultPath();
        if (! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $raw = @file_get_contents($file);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || empty($decoded['synced_at']) || ! is_array($decoded['sources'] ?? null)) {
            return null;
        }

        if ((int) ($decoded['version'] ?? 0) !== self::INVENTORY_VERSION) {
            return null;
        }

        $age = time() - (int) $decoded['synced_at'];
        if ($age < 0 || $age > $maxAgeSeconds) {
            return null;
        }

        if ($rangeSeconds !== null && isset($decoded['range']) && (int) $decoded['range'] !== $rangeSeconds) {
            return null;
        }

        if (isset($expectedContext['url']) && array_key_exists('url', $decoded) && (string) $decoded['url'] !== (string) $expectedContext['url']) {
            return null;
        }
        if (isset($expectedContext['source_field']) && (string) ($decoded['source_field'] ?? 'source') !== (string) $expectedContext['source_field']) {
            return null;
        }
        if (isset($expectedContext['default_streams']) && array_key_exists('default_streams', $decoded)) {
            $wantStreams = array_values(array_map('strval', (array) $expectedContext['default_streams']));
            $haveStreams = array_values(array_map('strval', (array) $decoded['default_streams']));
            sort($wantStreams);
            sort($haveStreams);
            if ($wantStreams !== $haveStreams) {
                return null;
            }
        }
        if (isset($expectedContext['match_any_address']) && array_key_exists('match_any_address', $decoded) && (bool) $decoded['match_any_address'] !== (bool) $expectedContext['match_any_address']) {
            return null;
        }
        if (! empty($expectedContext['require_complete']) && array_key_exists('complete', $decoded) && empty($decoded['complete'])) {
            return null;
        }

        $decoded['age_seconds'] = $age;

        return $decoded;
    }

    /**
     * Atomically write a source inventory snapshot to disk.
     *
     * @param array<string, array{source: string, count: int}> $sourceCounts
     * @param array<string, int> $errorCounts
     * @param array<string, mixed> $meta Optional keys: complete, failed_batches, url, default_streams, match_any_address
     */
    public static function write(
        int $rangeSeconds,
        string $sourceField,
        array $sourceCounts,
        array $errorCounts,
        bool $truncated = false,
        ?string $path = null,
        array $meta = []
    ): bool {
        $file = $path ?? self::defaultPath();
        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        $payload = [
            'version' => self::INVENTORY_VERSION,
            'synced_at' => time(),
            'synced_at_iso' => gmdate('Y-m-d\TH:i:s\Z'),
            'range' => $rangeSeconds,
            'source_field' => $sourceField,
            'truncated' => $truncated,
            'complete' => array_key_exists('complete', $meta) ? (bool) $meta['complete'] : ! $truncated,
            'errors_available' => array_key_exists('errors_available', $meta) ? (bool) $meta['errors_available'] : true,
            'failed_batches' => max(0, (int) ($meta['failed_batches'] ?? 0)),
            'sources_count' => count($sourceCounts),
            'sources' => $sourceCounts,
            'errors' => $errorCounts,
        ];
        if (array_key_exists('url', $meta)) {
            $payload['url'] = (string) $meta['url'];
        }
        if (array_key_exists('default_streams', $meta)) {
            $streams = array_values(array_map('strval', (array) $meta['default_streams']));
            sort($streams);
            $payload['default_streams'] = $streams;
        }
        if (array_key_exists('match_any_address', $meta)) {
            $payload['match_any_address'] = (bool) $meta['match_any_address'];
        }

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
