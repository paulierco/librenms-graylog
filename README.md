# LibreNMS Graylog

A native LibreNMS plugin for **Graylog 7.x** log investigation, structured field inspection, severity-stacked volume histograms, fleet silent-logger audits, and configurable **Read-Only / Read-Write** controls.

## Features

### Graylog 7.x Engine & Access Control
- **Native Graylog 7.x REST API Client:** Uses the modern Graylog Search Scripting API (`POST /api/search/messages`, `GET /api/search/aggregate`), Events API (`POST /api/events/search`), Streams & Inputs APIs, and Graylog API Access Tokens (`<token>:token`) stored encrypted at rest in LibreNMS (`plugins.settings`).
- **Configurable Read-Only / Read-Write Access Mode:**
  - **Read-Only (default):** Strictly blocks all write endpoints server-side; enables log search, histograms, exports, and fleet audits.
  - **Read-Write (opt-in):** Unlocks admin-only **Pause/Resume Streams**, **Start/Stop Inputs**, and **Route Device to Stream** (exact-match stream rules) with LibreNMS **Eventlog** audit logging.
- **Zero Route Conflicts:** Uses a dedicated device tab route (`/device/{device}/graylog7`, labeled **Graylog**) so it coexists cleanly with LibreNMS's built-in `Logs → Graylog` subtab.

### Native Device `Graylog` Tab
- **Streamlined 2-Row Layout & `More ▾` Menu:** Keeps **Lucene Search**, **Time Range** (`15m`, `1h`, `6h`, `24h`, `7d`, `Custom`), **Severity**, **View Mode**, **Refresh**, and **OS-Aware Quick Filter Pills** immediately visible, while tucking secondary controls (Port filter, Stream selector, Page Size, Auto-Refresh, Quick Diagnosis / AI Investigation, UTC/Local TZ toggle, plain-HTTP-safe Share Link, Bookmarks, CSV/JSON Export, Open in Graylog, Neighbor Logs, and Companion Plugin Links) into a compact **`More ▾`** menu with an active-filter badge.
- **`Raw` vs `Grouped` vs `Timeline` Views:** Toggle between chronological logs, deduplicated patterns with `×N` badges, and a **Unified Incident Timeline** correlating Graylog syslog, LibreNMS Alerts, LibreNMS Eventlog (interface changes, reboots, Oxidized config changes), and post-change alert correlation.
- **Port-Level Filtering & Neighbor Logs:** Filter logs to any LibreNMS port using vendor-smart interface variants (`GigabitEthernet1/0/48`/`Gi1/0/48`/`1/0/48`, `Ethernet1/48`, OmniSwitch/Aruba `1/1/48`, Fortinet `port12`, Juniper `ge-0/0/1`), and jump directly to authorized LLDP/CDP **Neighbor Logs** or sibling plugins (**Oxidized**, **Akvorado**, **Semaphore**, **WebSSH**, **Nautobot**, **MTR**, **AI**).
- **Read-Only AI Investigation:** Built-in **Investigate with AI** panel producing bounded, secret-redacted evidence bundles with timestamped **Evidence**, **Hypotheses**, and **Recommended Read-Only Checks** (supports local Ollama/OpenAI-compatible LLMs or deterministic offline mode).
- **Vendor Event Normalization & Subsystem Chips:** Classifies multi-vendor logs into canonical events (`interface.down`, `routing.bgp.down`, `security.mac.flap`, `security.loop.detected`, `vpn.tunnel.down`, `system.config.changed`, etc.) with clickable filter/exclude subsystem chips and optional Graylog 7 pipeline rules (`docs/graylog-pipeline-rules.txt`).
- **Full-Window Server-Side Severity Histogram & Totals:** Inline SVG chart (zero external CDNs) built from Graylog's server-side `timestamp × level` time-bucket aggregation across the entire selected window (independent of pagination, with empty buckets for quiet periods and separate `unknown` severity).
- **Clean Structured Field Inspector, Exports & Deep Links:** 2-row field inspector stripping Graylog `"-"` placeholders with `+Filter`/`-Exclude`, CSV/JSON exports, and **Open in Graylog ↗** deep links.

### Fleet Overview, Explorer, Identity, Health & MCP API
- **Fleet Overview (`/plugin/graylog`):** Strict fail-closed RBAC (`Device::hasAccess($user)`), **Fleet Logging Compliance** progress bar, **Logging Coverage by Location**, **Detected Log Anomalies** (`PatternAnalyzer`), outage-safe explicit audit states, vendor syslog remediation hints, and large-fleet cached inventory (`php artisan graylog:sync-inventory`).
- **Global Network Log Explorer (`/plugin/graylog/explorer`):** Cross-device search across authorized devices filtered by **Location**, **Vendor/OS**, **Device Group**, **Normalized Event**, **Severity**, and validated **Lucene Query**.
- **Device Identity Management UI (`/plugin/graylog/identity`):** Searchable source mapping audit (`Explicit`, `Exact`, `IP Match`, `Ambiguous`, `Unmatched`), inline alias editor, live Graylog **Test**, and **CSV Import/Export**.
- **Graylog Infrastructure Health (`/plugin/graylog/health` & `/plugin/graylog/health/metrics`):** Cluster nodes, msg/s throughput, journal & buffer utilization, OpenSearch/Elasticsearch status, and indexing failures.
- **Event Ingestion & Webhook:** Idempotent `php artisan graylog:ingest-events` and fail-closed `POST /plugin/graylog/webhook/events` (`GRAYLOG_PLUGIN_WEBHOOK_SECRET`).
- **Read-Only MCP / Internal Tool API (`/plugin/graylog/mcp/tools` & `/plugin/graylog/mcp/call`):** 8 RBAC-enforced, secret-redacted read-only tools complementing `librenms-mcp`.

### In-Browser Settings UI (`/plugin/graylog/settings`)
- Configure Graylog 7 server URL, optional public browser URL, encrypted API token, **Read-Only / Read-Write** access mode, TLS verification, timeout, cache TTL, default window/page size, source field, `match_any_address` (`gl2_remote_ip` + discovered device IPs), default stream IDs, JSON `device_map` overrides, and **Custom Quick Filter Pills** — with a live **Test Connection** button.
- **Multi-Server Routing (`GRAYLOG_PLUGIN_SERVERS`, experimental):** Optional regional server profiles route per-device searches and timelines using each profile's own `source_field` and `default_streams`. **Overview, Explorer, Health, and the stream rule form use only the primary server.** See [docs/architecture-scaling.md](docs/architecture-scaling.md).

## Screenshots

### Native Device `Graylog` Tab
![Device Graylog Tab](docs/screenshots/device-tab.jpg)

### Plugin Settings & Custom Quick Filters
![Graylog 7 Plugin Settings](docs/screenshots/settings.jpg)

## Installation

Requires LibreNMS 26.x+ with Composer plugins and PHP 8.2+. Run as the `librenms` user from `/opt/librenms`:

```bash
composer config --global repositories.librenms-graylog '{"type":"vcs","url":"https://github.com/paulierco/librenms-graylog.git","no-api":true}'
./lnms plugin:add community/librenms-graylog 1.3.1 && php artisan config:clear && php artisan view:clear && php artisan route:clear
```

> **Upgrade Notice (`1.3.1`):** Upgrading does not modify previously saved plugin settings. After upgrading from older versions, open **Plugins → Graylog → Settings** and verify **Verify TLS**, **Server URL**, **Default Streams**, **Access Mode** (which older versions could reset when a device identity was saved), and **Match any discovered address** (which stays on if previously saved as on).

Enable **graylog** in LibreNMS under **Plugins → Plugin Admin**, then configure it at **Overview → Plugins → Graylog — Overview → Settings** (or via `/opt/librenms/.env`).

### Large-Fleet Cached Source Inventory (Optional, Recommended for 1,000+ Devices)

For large deployments (1,000–10,000+ devices), schedule the background inventory sync so Fleet Overview loads instantaneously and exhaustively audits every enabled LibreNMS device without hitting Graylog's per-request aggregation bucket cap:

```cron
# /etc/cron.d/librenms-graylog (run as librenms user every 5 minutes)
*/5 * * * * librenms /usr/bin/php /opt/librenms/artisan graylog:sync-inventory --range=3600 --limit=5000 >/dev/null 2>&1
```

You can also run it manually at any time:

```bash
php /opt/librenms/artisan graylog:sync-inventory --range=3600
```

## Configuration (`/opt/librenms/.env`, optional fallback)

All settings can be configured in the UI (`/plugin/graylog/settings`), which overrides `.env` defaults:

```dotenv
GRAYLOG_PLUGIN_URL=https://graylog.example.com:9000
GRAYLOG_PLUGIN_TOKEN=<your-graylog-7-api-token>
GRAYLOG_PLUGIN_ACCESS_MODE=read_only   # read_only (default) or read_write

# Optional:
# GRAYLOG_PLUGIN_PUBLIC_URL=https://graylog.example.com
# GRAYLOG_PLUGIN_VERIFY_SSL=true
# GRAYLOG_PLUGIN_TIMEOUT=10
# GRAYLOG_PLUGIN_CACHE_TTL=30
# GRAYLOG_PLUGIN_DEFAULT_RANGE=3600
# GRAYLOG_PLUGIN_DEFAULT_LIMIT=50
# GRAYLOG_PLUGIN_SOURCE_FIELD=source
# GRAYLOG_PLUGIN_MATCH_ANY_ADDRESS=false
# GRAYLOG_PLUGIN_DEFAULT_STREAMS=
# GRAYLOG_PLUGIN_DEVICE_MAP='{"42":"fw-edge-01"}'
```

### Creating a Graylog 7 API Token

1. In Graylog 7, go to **System → Users and Teams**.
2. Open the menu for your dedicated LibreNMS user and click **Edit tokens**.
3. Create a token and paste it into `/plugin/graylog/settings`.
4. Use a read-only Graylog role for `read_only` mode, or grant stream/input permissions if enabling `read_write` mode.

## Development & Tests

```bash
find src config routes tests -name '*.php' -exec php -l {} +
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php
```
