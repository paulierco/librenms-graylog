# LibreNMS Graylog

A native LibreNMS plugin for **Graylog 7.x** log investigation, structured field inspection, severity-stacked volume histograms, fleet silent-logger audits, and configurable **Read-Only / Read-Write** controls.

## Features

- **Native Graylog 7.x REST API Client:** Uses the modern Graylog Search Scripting API (`POST /api/search/messages`, `GET /api/search/aggregate`), Events API (`POST /api/events/search`), Streams & Inputs APIs, and Graylog API Access Tokens (`<token>:token`) stored encrypted at rest in LibreNMS (`plugins.settings`).
- **Configurable Read-Only / Read-Write Access Mode:**
  - **Read-Only (default):** Strictly blocks all write endpoints server-side; enables search, histograms, exports, and fleet audits.
  - **Read-Write (opt-in):** Unlocks admin-only **Pause/Resume Streams**, **Start/Stop Inputs**, and **Add Device Stream Rule** actions with LibreNMS **Eventlog** audit logging.
- **Native Device `Graylog` Tab:**
  - Quick time-range preset pills (`15m`, `1h`, `6h`, `24h`, `7d`), stream & severity selectors, full Lucene query bar, and opt-in auto-refresh (`15s` / `30s` / `60s`).
  - **OS-Aware Quick Filter Pills:** Universal filters (*Errors & Critical*, *Warnings+*, *Link Up/Down*, *Auth / Login*, *Config Changes*) plus OS-specific presets (*Firewall Denies*, *VPN / IPsec*, *BGP / OSPF*, *SSH / Sudo*, *Kernel / OOM*).
  - **Severity-Stacked Log Volume Histogram:** Inline SVG chart with zero external CDN dependencies.
  - **Expandable Structured Field Inspector:** Click any message row to inspect all parsed Graylog fields with one-click **`+Filter`** and **`-Exclude`** drill-downs.
  - **CSV & JSON Export** and **Open in Graylog ↗** deep links preserving the exact query, stream, and time window.
- **Fleet Overview (`Overview → Plugins → Graylog — Overview`):**
  - Strictly scoped to the viewer's authorized LibreNMS devices.
  - **Top Noisy Devices** & error leaderboard (`level <= 3`).
  - **Silent Devices Audit:** Identifies active LibreNMS devices sending `0` logs in the selected window.
  - **Shadow Sources:** Identifies active Graylog sources that do not match any LibreNMS device.
  - **Streams, Inputs & Recent Graylog Events / Alerts** views.
- **In-Browser Settings UI (`/plugin/graylog/settings`):** Configure URL, public URL, encrypted API token, access mode (`read_only` / `read_write`), custom quick filter pills, device map overrides, and run a live **Test Connection** check.

## Screenshots

### Native Device `Graylog` Tab
![Device Graylog Tab](docs/screenshots/device-tab.jpg)

### Plugin Settings & Custom Quick Filters
![Graylog 7 Plugin Settings](docs/screenshots/settings.jpg)

## Installation

Requires LibreNMS 26.x+ with Composer plugins and PHP 8.2+. Run as the `librenms` user from `/opt/librenms`:

```bash
composer config --global repositories.librenms-graylog '{"type":"vcs","url":"https://github.com/paulierco/librenms-graylog.git","no-api":true}'
./lnms plugin:add community/librenms-graylog 0.3.0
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
