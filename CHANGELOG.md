# Changelog

## 0.1.3 - 2026-12-06

- Fix Device `Graylog` tab redirecting to LibreNMS's built-in `Logs → Graylog` subtab by using a dedicated `graylog7` tab slug and `device.graylog7` route (`/device/{device}/graylog7`) wrapped in `<x-device.page>`.

## 0.1.2 - 2026-12-06

- Fix Graylog 7 `POST /api/events/search` payload (`sort_by` string + `sort_direction: "desc"` + `timerange.from`).
- Fix admin role detection in LibreNMS 26.x (`hasRole('admin')` / `can('global-admin')`) so the **Settings** button and read-write controls appear properly for admin users.

## 0.1.1 - 2026-12-06

- Fix `No hint path defined for [graylog]` error in LibreNMS's menu layout by registering the `graylog` view namespace required by `MenuEntryHook`.

## 0.1.0 - 2026-12-06

- Initial release for Graylog 7.x Search Scripting API (`/api/search/messages`, `/api/search/aggregate`), Events API (`/api/events/search`), Streams, and Inputs.
- Configurable **Read-Only / Read-Write** access mode in plugin settings (default `read_only`).
- Native LibreNMS Device `Graylog` tab with severity-stacked SVG histogram, OS-aware quick filters, expandable structured field inspector (`+Filter` / `-Exclude`), auto-refresh, CSV/JSON export, and Graylog deep links.
- Fleet Overview (`Overview → Plugins → Graylog — Overview`) with Top Noisy Devices, Silent Devices Audit, Shadow Sources, Streams, Inputs, and Recent Events.
- In-browser admin Settings UI (`/plugin/graylog/settings`) with encrypted API token storage and live Test Connection.
