# Large-Scale Architecture & Deployment Guide (1,000–10,000+ Devices)

Graylog remains the single source of truth for raw syslog messages. The LibreNMS Graylog plugin stores **only aggregated metadata** locally (source counts, pattern baselines, and event deduplication IDs).

## 1. Recommended Background Collection Schedule

Place in `/etc/cron.d/librenms-graylog` (protected by Redis/cache distributed locks so multi-poller LibreNMS clusters never overlap runs):

```cron
# Source inventory & fleet silent-device audit (every 5 minutes)
*/5 * * * * librenms /usr/bin/php /opt/librenms/artisan graylog:sync-inventory --range=3600 --limit=5000 >/dev/null 2>&1

# Idempotent Graylog Event -> LibreNMS Eventlog ingestion (every 5 minutes)
*/5 * * * * librenms /usr/bin/php /opt/librenms/artisan graylog:ingest-events --range=900 --limit=50 >/dev/null 2>&1
```

## 2. Redis Caching, Distributed Locking & Concurrency Budgets

Add to `/opt/librenms/.env`:

```dotenv
# Use Redis cache store for epoch-based invalidation & distributed locks
GRAYLOG_PLUGIN_CACHE_STORE=redis

# Separate concurrency budgets for interactive users vs scheduled collectors
GRAYLOG_PLUGIN_MAX_INTERACTIVE_CONCURRENCY=8
GRAYLOG_PLUGIN_MAX_SCHEDULED_CONCURRENCY=2
```

- Saving Settings or Device Identity mappings automatically bumps the cache epoch (`CacheManager::invalidateAll()`), instantly invalidating stale plugin caches across all web and poller nodes without flushing unrelated LibreNMS caches.
- Auto-refresh in the Device Graylog tab uses `AbortController` + an in-flight guard so slow responses never pile up concurrent requests.

## 3. Multiple Graylog Servers (Experimental — Regional / Site Routing)

> **Experimental:** Multi-server routing via `GRAYLOG_PLUGIN_SERVERS` currently applies to per-device log views (Device tab search, Timeline, Export, and device stream-rule endpoint). **Fleet Overview, Network Log Explorer, Infrastructure Health, and the Overview stream rule form use only the primary Graylog server.**

To route LibreNMS devices to regional Graylog servers with independent credentials and stream filters, set `GRAYLOG_PLUGIN_SERVERS` in `/opt/librenms/.env`:

```dotenv
GRAYLOG_PLUGIN_SERVERS='[
  {"id":"eu","name":"EU Graylog","url":"https://graylog-eu.example.com:9000","token":"<eu-token>","location_ids":[1,2,3],"source_field":"source"},
  {"id":"us","name":"US Graylog","url":"https://graylog-us.example.com:9000","token":"<us-token>","location_ids":[4,5],"source_field":"source"}
]'
```

Devices whose `location_id` does not match a regional profile fall back automatically to the primary Graylog server configured in Settings.
