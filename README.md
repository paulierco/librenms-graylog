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
- **Search, Time Windows & Live Refresh:** Quick time-range preset pills (`15m`, `1h`, `6h`, `24h`, `7d`), stream & severity selectors, full Lucene query bar with one-click clear (`×`), pagination, and opt-in auto-refresh (`15s` / `30s` / `60s`).
- **`Raw` vs `Grouped` (Deduplicated) View:** Instantly toggle between chronological logs and a grouped summary that collapses repetitive log patterns (normalizing temp suffixes, PIDs, `msg_id`, and repeat counts) into single rows with **`×N`** occurrence badges, first/last seen spans, and expandable occurrences.
- **Subsystem Auto-Detection & Clickable Filter/Exclude Chips:** Automatically extracts daemon/subsystem tags from live messages — supporting Alcatel-Lucent OmniSwitch RFC3164 (`swlogd <app> <subapp>`) and RFC5424 (`swlog - - - <app> <subapp>`), FortiGate (`type/subtype`), Cisco/NX-OS/EOS mnemonics, and Linux daemons — and renders clickable chips above the table to **focus** on a subsystem or one-click **hide (`×`)** noisy subsystems (`NOT "<subsystem>"`).
- **OS-Aware Built-In & Custom Quick Filter Pills:**
  - Universal presets (*Errors & Critical*, *Warnings+*, *Link Up/Down*, *Auth / Login*, *Config Changes*).
  - **OmniSwitch (`aos6`/`aos7`/`aos8`)** presets: *Customer Events (`CUSTLOG`)*, *Hide Flash/MIP Noise*, *DoS Alerts*, *ARP Changes*, *BGP / OSPF*.
  - **Firewall** (*Firewall Denies*, *VPN / IPsec*), **Routing** (*BGP / OSPF*), and **Linux** (*SSH / Sudo*, *Kernel / OOM*) presets.
  - **Custom Quick Filter Pills:** Create your own filter pills in `/plugin/graylog/settings` with Label, Lucene Query, optional Max Severity, and optional OS Scope (`*` or comma-separated OS names), plus an option to show/hide built-in pills.
- **Adaptive Severity-Stacked Histogram & Full-Window Totals:** Inline SVG chart (zero external CDNs) that automatically adapts bucket widths to the message time span (so high-volume bursts remain readable), paired with full-window **Error (`≤3`) / Warning (`4`) / Info (`5–7`)** totals via `/api/search/aggregate`.
- **Clean Structured Field Inspector:** Click any message row to inspect all populated Graylog fields in a clean 2-row card layout (automatically stripping Graylog 7's empty `"-"` placeholder fields) with one-click **`+Filter`** and **`-Exclude`** drill-downs.
- **Exports & Deep Links:** Download filtered results as **CSV** (including extracted `subsystem` and cleaned `fields_json`) or **JSON**, or jump directly into Graylog 7 via **Open in Graylog ↗** preserving the exact query, stream, and time window.

### Fleet Overview (`Overview → Plugins → Graylog — Overview`)
- Strictly scoped to the viewer's authorized LibreNMS devices.
- **KPI Strip & Top Noisy Devices:** Authorized devices, actively logging count, silent devices, shadow sources, matched message totals, and error (`level <= 3`) leaderboard linking directly to each device's **Graylog** tab.
- **Silent Devices Audit:** Identifies active LibreNMS devices sending `0` logs in the selected window.
- **Shadow Sources:** Identifies active Graylog sources that do not match any LibreNMS device.
- **Streams, Inputs & Recent Events / Alerts:** Live status of Graylog streams, inputs (with admin Pause/Resume and Start/Stop controls in `read_write` mode), and recent Graylog 7 Events/Alerts.

### In-Browser Settings UI (`/plugin/graylog/settings`)
- Configure Graylog 7 server URL, optional public browser URL, encrypted API token, **Read-Only / Read-Write** access mode, TLS verification, timeout, cache TTL, default window/page size, source field, `match_any_address` (`gl2_remote_ip` + discovered device IPs), default stream IDs, JSON `device_map` overrides, and **Custom Quick Filter Pills** — with a live **Test Connection** button.

## Screenshots

### Native Device `Graylog` Tab
![Device Graylog Tab](docs/screenshots/device-tab.jpg)

### Plugin Settings & Custom Quick Filters
![Graylog 7 Plugin Settings](docs/screenshots/settings.jpg)

## Installation

Requires LibreNMS 26.x+ with Composer plugins and PHP 8.2+. Run as the `librenms` user from `/opt/librenms`:

```bash
composer config --global repositories.librenms-graylog '{"type":"vcs","url":"https://github.com/paulierco/librenms-graylog.git","no-api":true}'
./lnms plugin:add community/librenms-graylog 0.3.1
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

Enable **graylog** in LibreNMS under **Plugins → Plugin Admin**, then configure it at **Overview → Plugins → Graylog — Overview → Settings** (or via `/opt/librenms/.env`).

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
# GRAYLOG_PLUGIN_MATCH_ANY_ADDRESS=true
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
