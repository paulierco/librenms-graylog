<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;

/**
 * Multi-server Graylog registry supporting independent credentials, stream filters,
 * and site/location routing via `GRAYLOG_PLUGIN_SERVERS` JSON in `.env`.
 *
 * Falls back transparently to the primary configured Graylog server when no
 * multi-server profiles are defined.
 */
final class ServerRegistry
{
    /**
     * Parse and normalize configured Graylog server profiles.
     *
     * Example `GRAYLOG_PLUGIN_SERVERS`:
     * `[{"id":"eu","name":"EU Graylog","url":"https://gl-eu:9000","token":"...","location_ids":[1,2]}]`
     *
     * @return array<int, array<string, mixed>>
     */
    public static function profiles(?string $rawJson = null): array
    {
        $raw = $rawJson ?? trim((string) SettingsStore::cfg('graylog_plugin.servers', ''));
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $idx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = GraylogClient::normalizeBaseUrl((string) ($item['url'] ?? ''));
            $token = trim((string) ($item['token'] ?? ''));
            if ($url === '' || $token === '') {
                continue;
            }
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($item['id'] ?? 'srv_'.$idx)) ?: 'srv_'.$idx;
            $locIds = array_values(array_filter(array_map('intval', (array) ($item['location_ids'] ?? [])), static fn (int $v): bool => $v > 0));

            $out[] = [
                'id' => $id,
                'name' => trim((string) ($item['name'] ?? $id)),
                'url' => $url,
                'public_url' => GraylogClient::normalizeBaseUrl((string) ($item['public_url'] ?? $url)),
                'token' => $token,
                'access_mode' => SettingsStore::normalizeAccessMode((string) ($item['access_mode'] ?? SettingsStore::MODE_READ_ONLY)),
                'verify_ssl' => isset($item['verify_ssl']) ? (bool) $item['verify_ssl'] : true,
                'timeout' => max(2, min(30, (int) ($item['timeout'] ?? 10))),
                'source_field' => SettingsStore::sanitizeField((string) ($item['source_field'] ?? 'source')),
                'default_streams' => trim((string) ($item['default_streams'] ?? '')),
                'location_ids' => $locIds,
            ];
        }

        return $out;
    }

    /**
     * Resolve the matching regional server profile for a LibreNMS Device, or null if using primary server.
     *
     * @return array<string, mixed>|null
     */
    public static function profileForDevice(Device $device, ?string $rawJson = null): ?array
    {
        $locId = (int) ($device->location_id ?? 0);
        if ($locId > 0) {
            foreach (self::profiles($rawJson) as $prof) {
                if (in_array($locId, $prof['location_ids'], true)) {
                    return $prof;
                }
            }
        }

        return null;
    }

    /**
     * Resolve the best GraylogClient for a specific LibreNMS Device
     * (routing by location_id when multi-server profiles are configured, or default client).
     */
    public static function clientForDevice(Device $device, ?string $rawJson = null): GraylogClient
    {
        $prof = self::profileForDevice($device, $rawJson);

        return $prof !== null ? new GraylogClient($prof) : new GraylogClient();
    }

    /**
     * Find a specific Graylog server profile by ID.
     *
     * @return array<string, mixed>|null
     */
    public static function findById(string $serverId, ?string $rawJson = null): ?array
    {
        foreach (self::profiles($rawJson) as $prof) {
            if ($prof['id'] === $serverId) {
                return $prof;
            }
        }

        return null;
    }
}
