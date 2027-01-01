<?php

declare(strict_types=1);

return [
    // Base Graylog 7.x server URL (e.g. https://graylog.example.com:9000)
    'url' => rtrim((string) env('GRAYLOG_PLUGIN_URL', ''), '/'),

    // Optional external browser URL for "Open in Graylog" deep links (defaults to url)
    'public_url' => rtrim((string) env('GRAYLOG_PLUGIN_PUBLIC_URL', ''), '/'),

    // Graylog 7 API Access Token (sent as HTTP Basic Auth "<token>:token")
    'token' => (string) env('GRAYLOG_PLUGIN_TOKEN', ''),

    // Optional dedicated write-only API token for stream/input/rule mutations
    'write_token' => (string) env('GRAYLOG_PLUGIN_WRITE_TOKEN', ''),

    // Access mode: 'read_only' (default) or 'read_write'
    'access_mode' => (string) env('GRAYLOG_PLUGIN_ACCESS_MODE', 'read_only'),

    // TLS certificate verification & optional custom enterprise CA bundle path
    'verify_ssl' => filter_var(env('GRAYLOG_PLUGIN_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
    'ca_bundle' => (string) env('GRAYLOG_PLUGIN_CA_BUNDLE', ''),

    // HTTP timeout in seconds
    'timeout' => (int) env('GRAYLOG_PLUGIN_TIMEOUT', 10),

    // Cache store (e.g. 'redis') and TTL in seconds (0 disables)
    'cache_store' => (string) env('GRAYLOG_PLUGIN_CACHE_STORE', ''),
    'cache_ttl' => (int) env('GRAYLOG_PLUGIN_CACHE_TTL', 30),

    // Default relative search window in seconds (e.g. 3600 = 1 hour)
    'default_range' => (int) env('GRAYLOG_PLUGIN_DEFAULT_RANGE', 3600),

    // Default page size for log tables
    'default_limit' => (int) env('GRAYLOG_PLUGIN_DEFAULT_LIMIT', 50),

    // Graylog field used to match a LibreNMS device (default: source)
    'source_field' => (string) env('GRAYLOG_PLUGIN_SOURCE_FIELD', 'source'),

    // Match gl2_remote_ip and extra discovered interface IPs (off by default to prevent shared IP/relay cross-matching)
    'match_any_address' => filter_var(env('GRAYLOG_PLUGIN_MATCH_ANY_ADDRESS', false), FILTER_VALIDATE_BOOL),

    // Default Graylog stream IDs (comma-separated) to scope searches when unset
    'default_streams' => (string) env('GRAYLOG_PLUGIN_DEFAULT_STREAMS', ''),

    // JSON map of LibreNMS device_id or hostname => Graylog source override
    'device_map' => (string) env('GRAYLOG_PLUGIN_DEVICE_MAP', '{}'),

    // Enable the native LibreNMS device tab
    'device_tab' => filter_var(env('GRAYLOG_PLUGIN_DEVICE_TAB', true), FILTER_VALIDATE_BOOL),

    // Enable the Graylog summary card on the device Overview page
    'device_card' => filter_var(env('GRAYLOG_PLUGIN_DEVICE_CARD', true), FILTER_VALIDATE_BOOL),

    // Enable the Graylog logs panel on the port Plugins tab
    'port_tab' => filter_var(env('GRAYLOG_PLUGIN_PORT_TAB', true), FILTER_VALIDATE_BOOL),

    // Security & governance limits
    'allow_noc_export' => filter_var(env('GRAYLOG_PLUGIN_ALLOW_NOC_EXPORT', true), FILTER_VALIDATE_BOOL),
    'max_export_rows' => (int) env('GRAYLOG_PLUGIN_MAX_EXPORT_ROWS', 250),
    'max_query_clauses' => (int) env('GRAYLOG_PLUGIN_MAX_QUERY_CLAUSES', 20),
    'max_interactive_concurrency' => (int) env('GRAYLOG_PLUGIN_MAX_INTERACTIVE_CONCURRENCY', 8),
    'max_scheduled_concurrency' => (int) env('GRAYLOG_PLUGIN_MAX_SCHEDULED_CONCURRENCY', 2),

    // Authenticated Graylog HTTP Notification webhook secret (disabled when empty)
    'webhook_secret' => (string) env('GRAYLOG_PLUGIN_WEBHOOK_SECRET', ''),

    // Optional local LLM endpoint (Ollama / OpenAI-compatible) for AI investigation
    'ai_url' => (string) env('GRAYLOG_PLUGIN_AI_URL', ''),
    'ai_model' => (string) env('GRAYLOG_PLUGIN_AI_MODEL', 'llama3.1'),
    'ai_key' => (string) env('GRAYLOG_PLUGIN_AI_KEY', ''),

    // Optional JSON array of regional Graylog server profiles
    'servers' => (string) env('GRAYLOG_PLUGIN_SERVERS', ''),

    // Optional syslog target host/port shown in remediation hints for silent devices
    'syslog_host' => (string) env('GRAYLOG_PLUGIN_SYSLOG_HOST', ''),
    'syslog_port' => (int) env('GRAYLOG_PLUGIN_SYSLOG_PORT', 514),

    // Log-silence monitoring during graylog:sync-inventory (off by default)
    'silence_events' => filter_var(env('GRAYLOG_PLUGIN_SILENCE_EVENTS', false), FILTER_VALIDATE_BOOL),
    'silence_min_hours' => (int) env('GRAYLOG_PLUGIN_SILENCE_MIN_HOURS', 2),
];
