<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Persists Graylog plugin settings in LibreNMS's `plugins.settings` JSON column
 * (no custom DB migrations needed), encrypts the Graylog 7 API token at rest,
 * and falls back to `.env` / `config('graylog_plugin.*')`.
 */
final class SettingsStore
{
    public const PLUGIN_NAME = 'graylog';
    public const CONFIG_KEY = 'graylog_plugin';
    public const MODE_READ_ONLY = 'read_only';
    public const MODE_READ_WRITE = 'read_write';

    /** @var array<string, mixed>|null */
    private static ?array $memo = null;

    /**
     * @return array<string, mixed>
     */
    public static function all(bool $fresh = false): array
    {
        if (! $fresh && self::$memo !== null) {
            return self::$memo;
        }

        $cfgKey = self::CONFIG_KEY;
        $defaults = [
            'url' => rtrim((string) self::cfg($cfgKey.'.url', ''), '/'),
            'public_url' => rtrim((string) self::cfg($cfgKey.'.public_url', ''), '/'),
            'token' => trim((string) self::cfg($cfgKey.'.token', '')),
            'access_mode' => self::normalizeAccessMode((string) self::cfg($cfgKey.'.access_mode', self::MODE_READ_ONLY)),
            'verify_ssl' => (bool) self::cfg($cfgKey.'.verify_ssl', true),
            'timeout' => self::clampInt((int) self::cfg($cfgKey.'.timeout', 10), 2, 30),
            'cache_ttl' => self::clampInt((int) self::cfg($cfgKey.'.cache_ttl', 30), 0, 3600),
            'default_range' => self::clampInt((int) self::cfg($cfgKey.'.default_range', 3600), 300, 2592000),
            'default_limit' => self::clampInt((int) self::cfg($cfgKey.'.default_limit', 50), 10, 250),
            'source_field' => self::sanitizeField((string) self::cfg($cfgKey.'.source_field', 'source')),
            'match_any_address' => (bool) self::cfg($cfgKey.'.match_any_address', false),
            'default_streams' => trim((string) self::cfg($cfgKey.'.default_streams', '')),
            'device_map' => (string) self::cfg($cfgKey.'.device_map', '{}'),
            'show_builtin_filters' => (bool) self::cfg($cfgKey.'.show_builtin_filters', true),
            'custom_filters' => [],
            'has_db_token' => false,
        ];

        $stored = self::readRawDbSettings();
        if ($stored === []) {
            return self::$memo = $defaults;
        }

        if (! empty($stored['url']) && is_string($stored['url'])) {
            $defaults['url'] = rtrim(trim($stored['url']), '/');
        }
        if (isset($stored['public_url']) && is_string($stored['public_url'])) {
            $defaults['public_url'] = rtrim(trim($stored['public_url']), '/');
        }
        if (! empty($stored['token_encrypted']) && is_string($stored['token_encrypted'])) {
            $decrypted = self::decryptToken($stored['token_encrypted']);
            if ($decrypted !== '') {
                $defaults['token'] = $decrypted;
                $defaults['has_db_token'] = true;
            }
        }
        if (isset($stored['access_mode']) && is_string($stored['access_mode'])) {
            $defaults['access_mode'] = self::normalizeAccessMode($stored['access_mode']);
        }
        foreach (['verify_ssl', 'match_any_address', 'show_builtin_filters'] as $boolKey) {
            if (array_key_exists($boolKey, $stored)) {
                $defaults[$boolKey] = (bool) $stored[$boolKey];
            }
        }
        if (isset($stored['timeout']) && is_numeric($stored['timeout'])) {
            $defaults['timeout'] = self::clampInt((int) $stored['timeout'], 2, 30);
        }
        if (isset($stored['cache_ttl']) && is_numeric($stored['cache_ttl'])) {
            $defaults['cache_ttl'] = self::clampInt((int) $stored['cache_ttl'], 0, 3600);
        }
        if (isset($stored['default_range']) && is_numeric($stored['default_range'])) {
            $defaults['default_range'] = self::clampInt((int) $stored['default_range'], 300, 2592000);
        }
        if (isset($stored['default_limit']) && is_numeric($stored['default_limit'])) {
            $defaults['default_limit'] = self::clampInt((int) $stored['default_limit'], 10, 250);
        }
        if (isset($stored['source_field']) && is_string($stored['source_field'])) {
            $defaults['source_field'] = self::sanitizeField($stored['source_field']);
        }
        if (isset($stored['default_streams']) && is_string($stored['default_streams'])) {
            $defaults['default_streams'] = trim($stored['default_streams']);
        }
        if (isset($stored['device_map']) && is_string($stored['device_map'])) {
            $defaults['device_map'] = $stored['device_map'];
        }
        if (isset($stored['custom_filters']) && is_array($stored['custom_filters'])) {
            $defaults['custom_filters'] = self::sanitizeCustomFilters($stored['custom_filters']);
        }

        return self::$memo = $defaults;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        return $all[$key] ?? $default;
    }

    public static function isReadWrite(): bool
    {
        return self::get('access_mode', self::MODE_READ_ONLY) === self::MODE_READ_WRITE;
    }

    /**
     * Merge only explicitly supplied keys into existing stored settings so partial
     * updates (such as saving `device_map` from the Identity page) never reset
     * `url`, `verify_ssl`, `access_mode`, `default_streams`, or other fields.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function mergeSettings(array $existing, array $input): array
    {
        $next = $existing;

        if (array_key_exists('url', $input)) {
            $next['url'] = rtrim(trim((string) $input['url']), '/');
        }
        if (array_key_exists('public_url', $input)) {
            $next['public_url'] = rtrim(trim((string) $input['public_url']), '/');
        }
        if (array_key_exists('access_mode', $input)) {
            $next['access_mode'] = self::normalizeAccessMode((string) $input['access_mode']);
        }
        if (array_key_exists('verify_ssl', $input)) {
            $next['verify_ssl'] = ! empty($input['verify_ssl']);
        }
        if (array_key_exists('match_any_address', $input)) {
            $next['match_any_address'] = ! empty($input['match_any_address']);
        }
        if (array_key_exists('timeout', $input)) {
            $next['timeout'] = self::clampInt((int) $input['timeout'], 2, 30);
        }
        if (array_key_exists('cache_ttl', $input)) {
            $next['cache_ttl'] = self::clampInt((int) $input['cache_ttl'], 0, 3600);
        }
        if (array_key_exists('default_range', $input)) {
            $next['default_range'] = self::clampInt((int) $input['default_range'], 300, 2592000);
        }
        if (array_key_exists('default_limit', $input)) {
            $next['default_limit'] = self::clampInt((int) $input['default_limit'], 10, 250);
        }
        if (array_key_exists('source_field', $input)) {
            $next['source_field'] = self::sanitizeField((string) $input['source_field']);
        }
        if (array_key_exists('default_streams', $input)) {
            $next['default_streams'] = trim((string) $input['default_streams']);
        }
        if (array_key_exists('device_map', $input)) {
            $next['device_map'] = trim((string) $input['device_map']) ?: '{}';
        }
        if (array_key_exists('show_builtin_filters', $input)) {
            $next['show_builtin_filters'] = ! empty($input['show_builtin_filters']);
        }
        if (array_key_exists('custom_filters', $input) && is_array($input['custom_filters'])) {
            $next['custom_filters'] = self::sanitizeCustomFilters($input['custom_filters']);
        }

        if (! empty($input['clear_token'])) {
            unset($next['token_encrypted']);
        } elseif (array_key_exists('token', $input) && trim((string) $input['token']) !== '') {
            $next['token_encrypted'] = self::encryptToken(trim((string) $input['token']));
        }

        return $next;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(array $input): bool
    {
        if (! class_exists(Plugin::class)) {
            return false;
        }

        try {
            $saveFn = static function () use ($input): bool {
                /** @var Plugin|null $plugin */
                $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->lockForUpdate()->first();
                if (! $plugin instanceof Plugin) {
                    return false;
                }

                $existing = is_array($plugin->settings) ? $plugin->settings : [];
                $plugin->settings = self::mergeSettings($existing, $input);
                $plugin->save();
                self::$memo = null;

                return true;
            };

            if (class_exists(\Illuminate\Support\Facades\DB::class)) {
                return (bool) \Illuminate\Support\Facades\DB::transaction($saveFn);
            }

            return $saveFn();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Atomically lock the plugin settings row, read the CURRENT `device_map`
     * (falling back to `GRAYLOG_PLUGIN_DEVICE_MAP` if none is stored yet),
     * invoke `$change($currentMap)`, and persist only if `$change` returns an array.
     * Returning `null` or `false` aborts without writing and releases the lock.
     *
     * @param callable(array<int|string, string|array<int, string>>): (array<int|string, string|array<int, string>>|false|null) $change
     */
    public static function updateDeviceMap(callable $change): bool
    {
        if (! class_exists(Plugin::class)) {
            return false;
        }

        try {
            $fn = static function () use ($change): bool {
                /** @var Plugin|null $plugin */
                $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->lockForUpdate()->first();
                if (! $plugin instanceof Plugin) {
                    return false;
                }

                $existing = is_array($plugin->settings) ? $plugin->settings : [];
                $rawMap = (isset($existing['device_map']) && is_string($existing['device_map']))
                    ? $existing['device_map']
                    : (string) self::cfg(self::CONFIG_KEY.'.device_map', '{}');
                /** @var array<int|string, string|array<int, string>> $currentMap */
                $currentMap = DeviceMatcher::parseDeviceMap($rawMap);

                $nextMap = $change($currentMap);
                if (! is_array($nextMap)) {
                    return false;
                }

                $encoded = $nextMap === [] ? '{}' : (json_encode($nextMap, JSON_UNESCAPED_SLASHES) ?: '{}');
                $existing['device_map'] = $encoded;
                $plugin->settings = $existing;
                $plugin->save();
                self::$memo = null;

                return true;
            };

            if (class_exists(\Illuminate\Support\Facades\DB::class)) {
                return (bool) \Illuminate\Support\Facades\DB::transaction($fn);
            }

            return $fn();
        } catch (Throwable) {
            return false;
        }
    }

    public static function clearMemo(): void
    {
        self::$memo = null;
    }

    public static function normalizeAccessMode(string $mode): string
    {
        return strtolower(trim($mode)) === self::MODE_READ_WRITE
            ? self::MODE_READ_WRITE
            : self::MODE_READ_ONLY;
    }

    public static function sanitizeField(string $field): string
    {
        $clean = trim($field);
        if ($clean === '' || ! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $clean)) {
            return 'source';
        }

        return $clean;
    }

    /**
     * Sanitize user-defined custom quick filters from the Settings UI.
     *
     * @param array<int|string, mixed> $rawFilters
     * @return array<int, array{id: string, label: string, query: string, level: int|null, os: string}>
     */
    public static function sanitizeCustomFilters(array $rawFilters): array
    {
        $clean = [];
        $idx = 0;
        foreach ($rawFilters as $item) {
            if (! is_array($item)) {
                continue;
            }
            $label = trim((string) ($item['label'] ?? ''));
            $query = trim((string) ($item['query'] ?? ''));
            $lvlRaw = $item['level'] ?? '';
            $level = ($lvlRaw !== '' && $lvlRaw !== null && is_numeric($lvlRaw))
                ? max(0, min(7, (int) $lvlRaw))
                : null;
            $os = trim((string) ($item['os'] ?? ''));

            if ($label === '' || ($query === '' && $level === null)) {
                continue;
            }

            $clean[] = [
                'id' => 'custom_'.(++$idx),
                'label' => substr($label, 0, 60),
                'query' => substr($query, 0, 500),
                'level' => $level,
                'os' => substr($os, 0, 120),
            ];
            if (count($clean) >= 30) {
                break;
            }
        }

        return $clean;
    }

    private static function clampInt(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    public static function cfg(string $key, mixed $default = null): mixed
    {
        if (function_exists('config')) {
            try {
                return config($key, $default);
            } catch (Throwable) {
                return $default;
            }
        }

        return $default;
    }

    /** @return array<string, mixed> */
    private static function readRawDbSettings(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }
        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first(['settings']);
            if ($plugin !== null && is_array($plugin->settings)) {
                return $plugin->settings;
            }
        } catch (Throwable) {
            // Fall back to .env/defaults outside Laravel/DB.
        }

        return [];
    }

    private static function encryptToken(string $plain): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::encryptString($plain);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }

    private static function decryptToken(string $cipher): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::decryptString($cipher);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }
}
