<?php

declare(strict_types=1);

return [
    // Base Graylog 7.x server URL (e.g. https://graylog.example.com:9000)
    'url' => rtrim((string) env('GRAYLOG_PLUGIN_URL', ''), '/'),

    // Optional external browser URL for "Open in Graylog" deep links (defaults to url)
    'public_url' => rtrim((string) env('GRAYLOG_PLUGIN_PUBLIC_URL', ''), '/'),

    // Graylog 7 API Access Token (sent as HTTP Basic Auth "<token>:token")
    'token' => (string) env('GRAYLOG_PLUGIN_TOKEN', ''),

    // Access mode: 'read_only' (default) or 'read_write'
    'access_mode' => (string) env('GRAYLOG_PLUGIN_ACCESS_MODE', 'read_only'),

    // TLS certificate verification
    'verify_ssl' => filter_var(env('GRAYLOG_PLUGIN_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),

    // HTTP timeout in seconds
    'timeout' => (int) env('GRAYLOG_PLUGIN_TIMEOUT', 10),

    // Cache TTL in seconds for fleet aggregations & stream metadata (0 disables)
    'cache_ttl' => (int) env('GRAYLOG_PLUGIN_CACHE_TTL', 30),

    // Default relative search window in seconds (e.g. 3600 = 1 hour)
    'default_range' => (int) env('GRAYLOG_PLUGIN_DEFAULT_RANGE', 3600),

    // Default page size for log tables
    'default_limit' => (int) env('GRAYLOG_PLUGIN_DEFAULT_LIMIT', 50),

    // Graylog field used to match a LibreNMS device (default: source)
    'source_field' => (string) env('GRAYLOG_PLUGIN_SOURCE_FIELD', 'source'),

    // Also match gl2_remote_ip and any discovered device IP addresses
    'match_any_address' => filter_var(env('GRAYLOG_PLUGIN_MATCH_ANY_ADDRESS', true), FILTER_VALIDATE_BOOL),

    // Default Graylog stream IDs (comma-separated) to scope searches when unset
    'default_streams' => (string) env('GRAYLOG_PLUGIN_DEFAULT_STREAMS', ''),

    // JSON map of LibreNMS device_id or hostname => Graylog source override
    'device_map' => (string) env('GRAYLOG_PLUGIN_DEVICE_MAP', '{}'),

    // Enable the native LibreNMS device tab
    'device_tab' => filter_var(env('GRAYLOG_PLUGIN_DEVICE_TAB', true), FILTER_VALIDATE_BOOL),
];
