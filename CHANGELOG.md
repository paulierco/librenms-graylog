# Changelog

## 1.9.0 - 2027-01-01

- Fixed Device tab live refresh: page-2 polling compares against page 1's newest message (`lastPage1TopKey`) so "New messages - show" only appears when a genuinely new message arrives, and open-row tracking counts only rows visible in the current list while resetting on search, filter, time range, or page changes.
- Extracted shared log-table, chart, timezone/DST, highlighting, hide-pattern, port-matching (including top-level `row.interface`), flat-query (`composeFlatQuery`/`parseFlatQuery`), severity badges/counts, row-actions, fields-grid, and expandable-row JavaScript into `resources/views/partials/log-helpers.blade.php` used by both the Device tab and Log Explorer (no duplicate copies).
- Redesigned Log Explorer with all filters in one row, active filter chips with `×` and "Clear all" (individual red chips for shared-link hides without nested brackets), accurate result summary titles separating total messages from page-scoped devices (noting `Includes sources not in LibreNMS` for global searches), updated paging after exact counts arrive (omitting `of N or more` and disabling `Older` at 10,000 rows), a left "Which devices" panel (collapsed below 768 px, sorted by who reported first, showing `Name not clear` once with tooltip instead of on rows), interactive concurrency limiting (`Graylog is busy, try again`), `GRAYLOG_PLUGIN_DEVICE_TAB=false` safe links, and full shareable URLs.
- Raised Log Explorer scope limit to `500` names (`MAX_SCOPE_NAMES`, verified live on Graylog `7.0` and `7.2`) filled device by device with at most `20` names per device (`MAX_NAMES_PER_DEVICE`: manual name, hostname, sysName, short names, primary IP, other IPs), showing a clear yellow banner and JSON export fields when devices are omitted, and filtering `ports_by_device` to only ports referenced in loaded rows (skipped on export).
- Added RBAC-scoped CSV/JSON export (`graylog_plugin.explorer.export`) with secret redaction, CSV formula protection, and explicit PHP 8.4 `fputcsv` escape handling.
- Reorganized Settings into three sections (`Connection`, `Devices and streams`, `Saved searches`), moved timeout/cache/range/page size under collapsible `Advanced` (auto-opened on server error AND browser `invalid` event focusing the invalid field), added a stream checklist loaded with a 3 s timeout (keeping missing saved streams as `Not found in Graylog`, keeping unchecked streams unchecked on validation error, and falling back to the text field if Graylog is unreachable), and kept the API token blank and hidden so leaving it empty keeps the saved token.

## 1.8.0 - 2027-01-01

- Redesigned the Device Graylog tab around a single search row (search, time range, Live on/off, Export CSV/JSON dropdown, and Share link) with no "More" menu, active filter chips with `×` and "Clear all", and a "Saved searches" menu combining Settings filters with existing browser bookmarks.
- Added the left "Narrow down" panel (collapsed behind a button with active filter count below 768 px) with full-window cumulative Severity counts (`Error or worse`, `Warning or worse`, `All`, plus plain-text `Without severity`) loaded after the messages (showing "Numbers not available" on failure, never `0`), plus page-scoped counts marked "on this page" for What happened, Port (with port search and dropdown), Part of the device (with `×` to hide), and Stream.
- Replaced the chart with a 90 px unstretched bar chart showing hover tooltips, click-to-zoom, a "Zoom out" button (restoring the exact previous window, shown only after a zoom), "Reset to Last hour", and browser local time by default with a remembered UTC switch (custom date inputs follow the active timezone while requests stay in UTC).
- Renamed views to "Messages", "Group repeats", and "With alerts and changes", added expanded row actions ("Show 5 min around it", "Hide messages like this" using the longest real consecutive phrase in the message or disabled with "No fixed text to hide", "Open port" using LibreNMS `url()` when matched, and "Copy"), kept dark-mode contrast >= 4.5:1 across footers and field buttons, and moved source identity and related tools into a collapsible "Device info & related tools" footer section.
- Fixed live refresh to pause when the tab is hidden, defer updates with a "New messages - show" banner (checking only the newest message via `id`) when a row is open, page > 1, or scrolled down, and avoid flickering or clearing charts/numbers; fixed `highlightMsg` to match plain text safely without highlighting `NOT` words; added event-label chips, custom Settings range/limit dropdown options (`limit` clamped to 10–250 in PHP and preserved in URLs when non-default), unsaved search preservation across every filter click, and clearing old counts after failed requests.

## 1.7.0 - 2027-01-01

Streams, Inputs, and stream rules moved from Fleet Overview to the **Graylog server** page. Since v1.6.0, at most 8 interactive Graylog requests run at the same time (`GRAYLOG_PLUGIN_MAX_INTERACTIVE_CONCURRENCY`, now documented in `docs/configuration.md`).

- Added one shared navigation menu across Overview, Log Explorer, Identity, Graylog server, and Settings, showing only pages the user may open.
- Reorganized Fleet Overview to show problems first: singular-aware status sentence, one stacked bar and legend summing to the total, one filterable "Needs attention" table (showing "Stopped logging" only when a fresh silence-monitor timestamp exists and "No logs" otherwise, with syslog setup Copy, `<GRAYLOG_IP>` replacement hint, and Identity links), "Most messages" and "New or unusual messages" (with human-readable event labels), expandable sections at the bottom with local browser times, and "Show all" pagination on every list.
- Stacked "Needs attention" and "New or unusual messages" cleanly below 600 px while keeping ARIA table roles for screen readers.
- Removed unused `listStreams()` and `listInputs()` calls from Fleet Overview and formatted Port tab timestamps in browser local time with UTC in `title`.
- Moved Streams, Inputs, and stream rules to the **Graylog server** page (keeping the same admin read-write checks and existing routes).
- Replaced technical labels with plain language and improved light-mode text contrast (including warning text) to at least 4.5:1.

## 1.6.0 - 2027-01-01

Clear the route cache after the update (`php artisan route:clear`). You can disable the new views with `GRAYLOG_PLUGIN_DEVICE_CARD=false` and `GRAYLOG_PLUGIN_PORT_TAB=false`.

- Added an async "Graylog, last 24 hours" summary card on the device Overview page (`GRAYLOG_PLUGIN_DEVICE_CARD`, on by default), showing errors, warnings, last log time, and the latest 3 errors with links to the Graylog tab (hidden when `GRAYLOG_PLUGIN_DEVICE_TAB=false`).
- Added an async Graylog logs panel on the port Plugins tab (`GRAYLOG_PLUGIN_PORT_TAB`, on by default), showing link-down, MAC-move, and error counts for the loaded rows plus the latest 25 messages (expandable on click or Enter) and a link to the Graylog tab filtered to that port.
- Improved safety and reliability: digits-only port names search `"port N"` / `"interface N"` instead of bare digits or `ifIndex`, ports without a usable name show `"This port has no name to search for"`, hook `authorize()` checks `Route::has()` and never throws, both endpoints use `CacheManager::withConcurrencyLimit('interactive', ...)` without caching busy replies, and `CacheManager` now properly resolves Laravel's `LockProvider` through `Repository::getStore()`.

## 1.5.2 - 2027-01-01

After the update, run `graylog:sync-inventory` once. The device map field moved from Settings to the Identity page.

- Fixed cache locks and `remember()` so a failing callback runs once and keeps its error instead of re-running without a lock.
- Fixed Quick Diagnosis to report when Graylog cannot be reached instead of claiming 0 logs, to label filtered severity results accurately, and to hide the confidence badge when confidence is empty.
- Improved inventory sync safety: tracks complete vs incomplete runs, keeps the last fresh complete snapshot when a run fails, checks URL/streams/match mode, marks runs complete when unmatched devices are checked cleanly in batches (even if the global list hits its limit), shows error counts as unknown instead of `0` when only the error query fails (without skipping silence checks), shows incomplete devices as "Not checked", and shows regional-server devices as "Not checked (other Graylog server)".
- Improved Identity & Settings: warns and asks confirmation before mapping a name already used by another device, locks concurrent identity saves and CSV imports atomically with `lockForUpdate()` so parallel edits do not overwrite each other, speeds up CSV conflict checks with a reusable lookup index, removed the `device_map` JSON field from Settings (so Settings saves never undo Identity edits), added pagination, fixed clearing hostname-keyed entries, fixed CSV export/import round-tripping and validation, and marked shared-only devices as "Ambiguous".
- Improved the Device tab: passes selected dates to Timeline and Diagnosis, keeps excluded filter chips flat so 7+ exclusions work, resets base query and extra filters consistently on saved searches and preserves unsaved typed text when filtering, stops Next at the real end/10,000-row limit, fills custom dates from shared links, detects expired login sessions accurately while showing the real HTTP status for non-JSON server errors (including on the Identity page), adds port list search (and keeps linked ports beyond 300), and notes when Timeline shows the latest 100 messages.
- Improved event normalization and password redaction (Arista/IOS-XR/AOS6/MikroTik interfaces, BGP/VPN state transitions using `from/to`, `old state/new state`, arrow `->`, and `last state` so only real drops trigger down events and rekeys/ups stay quiet, added MikroTik auth failure and pipeline rules verified against Graylog's parser, hid camelCase/joined/suffix secret keys, `radius-server host ... key` and `tacacs-server host ... key` with options between host and key, `key-string`, `pre-shared-key`, `user ... pass`, `community string`, and nested JSON secrets including spaced values, and kept `compass`/`bypass_reason`/`passive`/`ssh host ... key exchange failed` readable).
- Small fixes: optional `GRAYLOG_PLUGIN_SYSLOG_HOST`/`PORT` for remediation hints, multi-device anomalies limited to warning or worse, removed dead code/cache keys, cast numeric ingested event IDs to strings, and added `--reset-silence` so a one-off `--range` run does not wipe silence learning.

## 1.5.1 - 2027-01-01

After the update, run `graylog:sync-inventory` once. If you use the log-silence events, they start a new 3-day learning period.

- Fleet Overview and inventory sync used to stop at 15 Graylog sources, so many logging devices appeared silent. They now find all active sources.
- Graylog alerts were matched against the Graylog server name instead of the device, and Critical alerts showed up with low severity. Alerts now link to the right device (or show `Graylog` when unclear) and Critical alerts are marked as Error with their priority name.
- Starting an input did not work and only targeted one node. Starting and stopping inputs now work across all cluster nodes and report any node that fails.
- The Health page used to show `0` or green when data was missing, and ignored non-responding nodes. It now shows real indexing failures for the last 24 hours, real buffer utilization, non-responding nodes, and clear "Not available" messages without treating read-only permission errors as outages.
- Log Explorer, Identity Test, and JSON exports used to show the page size instead of the real message count. They now show the true total (or "50 or more" when unavailable), and Identity Test uses the device's configured streams and Graylog server.
- Added strict Graylog contract tests and a scheduled/manual live Graylog 7 CI workflow.

## 1.5.0 - 2026-12-30

- Fixed Graylog event ingestion losing events when writing to the LibreNMS event log fails; failed writes are now logged, retried later, counted by `graylog:ingest-events`, and returned as HTTP 503 by the webhook.
- Added an exclusive file lock around event deduplication and writing so concurrent webhook and cron runs cannot overwrite `ingested-events.json` or create duplicate entries.
- Added optional log-silence monitoring (`GRAYLOG_PLUGIN_SILENCE_EVENTS=true`) to `graylog:sync-inventory`: learns each device's logging rhythm over 3 days and writes Warning/Ok event log entries when a device stops or resumes sending logs, with flood protection when many devices go quiet together.
- Documented log-silence setup, learning period, cron schedule, and the LibreNMS alert rule in `docs/configuration.md`.

## 1.4.0 - 2026-12-28

- New look, matching the Semaphore plugin: shared stylesheet (`hooks/styles.blade.php`), coloured severity stripes, softer badges, clearer summary cards and empty states.
- Fixed dark mode for the More menu, alerts, code chips and form fields.
- Rewrote `README.md` for concise onboarding and moved detailed `.env`, alert, and AI configuration reference into `docs/configuration.md`.

## 1.3.2 - 2026-12-28

### Bug Fixes
- **Settings Token Origin Guard Hardening:** Closed empty-URL, `clear_token`, and `.env` token-reuse bypasses in `GraylogSettingsController::save()` and `testConnection()`. Effective URLs (DB value, or `.env` fallback when DB URL is empty) are compared before and after save, and the origin check evaluates the token that will actually be in effect after the save (submitted token, else kept DB token, else `.env` token). A non-empty submitted token always takes priority over `clear_token` and empty-URL clearing so it is stored rather than discarded; empty previous URL with an existing token is treated as a changed origin; saving an empty URL without a submitted token removes any stored DB token and allows returning cleanly to `.env` URL + `.env` token configuration; `clear_token` only satisfies an origin change when no `.env` token remains in effect and is rejected when clearing a stored DB token would hand the `.env` token over to a non-`.env` server origin (or when no `.env` URL is configured); `testConnection()` refuses to send stored tokens when the saved URL is empty.
- **Accurate Silent vs Ambiguous Classification:** Refined `FleetAuditService::fleetOverview()` so devices with suppressed aliases are only classified as `mapping_ambiguous` when at least one suppressed alias actually received logs in the current window (or when the viewer's data cannot observe suppressed sources, such as restricted users in live mode). Genuinely silent devices with unused duplicate short names now properly report as `silent` (or `mapping_missing` if no candidates remain).
- **Device Tab Ambiguous Notice Accuracy:** Updated `resources/views/device/tabs/partials/scripts.blade.php` to show `#gl-ambiguous-notice` only when query, severity, port, and stream filters are all empty, with clearer wording (`"No logs found. Some identifiers are shared with other devices and were skipped, so this device's logs may be hidden."`).
- **24-Hour `First seen` Pattern Baseline Window:** Updated `PatternAnalyzer` and `FleetAuditService::syncSourceInventory()` to store an immutable `first_seen` timestamp per pattern (preserving `"First seen"` for 24 hours across syncs, marking initial baseline and converted v1.3.1 patterns as already known, keeping the 2,000 most recently seen patterns, preserving numeric hash keys, and preserving range/global-fleet scoping).
- **Exception-Safe Integration Tests:** Updated `tests/regression-1.3.1.php` (and added `tests/regression-1.3.2.php` + `tests/test-cleanup-safety.php`) to throw exceptions instead of calling `exit(1)` and to use isolated temporary storage paths so failed tests always roll back DB transactions and never modify real LibreNMS storage files.

## 1.3.1 - 2026-12-28

### Upgrade Notice (Action Required for Existing Installations)
Upgrading to `1.3.1` does **not** automatically repair settings saved by earlier versions. After upgrading, open **Plugins → Graylog → Settings** and verify:
- **Verify TLS**, **Server URL**, **Default Streams**, and **Access Mode** — older versions (`<= 1.2.1`) could reset these fields when saving a device identity mapping.
- **Match any discovered address** — remains enabled if previously saved as on; disable it unless required (enabling it can expose relayed logs from other devices to anyone who can view a monitored syslog relay).

### Bug Fixes
- **Overview Stream Rule Crash:** Fixed `GraylogOverviewController::addStreamRule()` calling non-existent `GraylogClient::addExactStreamRule()` instead of `createStreamRule(..., 1, ...)`, and added strict `stream_id` regex (`/^[A-Za-z0-9_-]{8,64}$/`) and `value` max-255 validation returning `422`.
- **Ambiguous Device Names Not Marked Silent:** Added `mapping_ambiguous` (`Ambiguous name: mapping needed`) audit state for devices with 0 matched logs and suppressed ambiguous aliases (while keeping `graylog_unavailable` and `incomplete_results` higher priority, preserving duplicate suppression, counting them under `mapping_unresolved`, excluding them from location `reachable_silent`, and explaining 0-row suppressed searches on the Device tab with an admin link to Identity mapping).
- **Export Pagination & Window Drift:** Fixed `GraylogDeviceController::export()` to request fixed 250-row pages and trim to `max_export_rows`, freeze relative ranges to a single absolute window before page 1, return an error on any failed page instead of a partial file, and skip histogram aggregations during exports.
- **Anomaly Detection & Baselines:** Raised `AiEvidenceService::sanitizeRowsForEvidence()` hard cap to `250` (keeping AI evidence at `30` and MCP output at `50`); stored `range` with the pattern baseline and applied it only to global fleet overview queries with a matching range (empty baseline elsewhere); updated `PatternAnalyzer::saveBaseline()` to retain the 2,000 most recently seen patterns while preserving numeric hash keys.
- **Settings URL Origin Token Guard:** Required a new API token (or `clear_token`) in `GraylogSettingsController::save()` when changing the server URL origin (scheme, host, or port) while a DB or `.env` token is stored.
- **Duplicate-IP Fail-Closed & Identity Parity:** Made `DeviceMatcher::bulkExtraIps()` return `null` on DB errors so `fleetAmbiguousAliases(true)` fails closed to zero interface-IP candidates, and aligned `GraylogIdentityController::index()` and `FleetAuditService::syncSourceInventory()` with the device tab's fleet-wide IP ambiguity check.
- **Regional Server Profile Settings:** Applied each regional profile's own `source_field` and `default_streams` in `DeviceLogService` and `TimelineService` (sending no stream filter when a regional profile defines none, never falling back to primary stream IDs), and documented multi-server routing as experimental.
- **Small Fixes:** Fixed `TimelineService` LibreNMS eventlog severity mapping (`5=danger`, `4=warning`, other=`info`); added `"password/passphrase/secret is <value>"` redaction before the space-separated rule; changed the Settings UI `match_any_address` fallback to `false` with a syslog-relay exposure warning.
- **CI & Static Analysis:** Added PHPStan (`level 2`) configured with LibreNMS and Laravel classes, added a GitHub Actions `librenms-integration` job with MariaDB + `LIBRENMS_PATH` + `REQUIRE_LIBRENMS=1`, and extended `tests/integration-auth.php` with shared interface-IP isolation assertions.

## 1.3.0 - 2026-12-28

- **Modular Service Architecture:** Split the 2,175-line `GraylogDataService` into 5 focused, single-responsibility services while keeping `GraylogDataService` as a thin, 100% backwards-compatible facade (~306 lines):
  - `HistogramBuilder` — server-side & fallback severity histograms, absolute timerange validation, cache fingerprints, subsystem summaries, and Graylog deep links.
  - `DeviceLogService` — device tab payload, device-scoped search + concurrency limit + histogram orchestration, and RBAC-filtered LLDP/CDP neighbor discovery.
  - `TimelineService` — Unified Incident Timeline correlating Graylog syslog, LibreNMS alerts, eventlog, and post-change alert correlation.
  - `FleetAuditService` — fleet overview, logging compliance, location coverage, batched source aggregation, shadow sources, anomaly detection, and `graylog:sync-inventory`.
  - `FleetExplorerService` — Global Network Log Explorer facets and round-robin device-scoped search.
- **Modular Device Tab Blade Partials & Streamlined UX:**
  - Split the 1,273-line `resources/views/device/tabs/graylog7.blade.php` into a 39-line orchestrator with dedicated partials (`partials/styles.blade.php`, `partials/toolbar.blade.php`, `partials/panels.blade.php`, `partials/scripts.blade.php`).
  - Reduced the Device tab header from ~8 stacked rows down to a **2-row layout** keeping **Search**, **Time Range**, **Severity**, **View Mode**, **Refresh**, and **Quick Filter Pills** immediately visible, while tucking secondary controls (Port, Stream, Page Size, Auto-Refresh, Quick Diagnosis / AI Investigation, UTC/Local TZ, Share Link, Bookmark, CSV/JSON Export, Open in Graylog, Neighbor Logs, Companion Plugin Links, and Source Identity) into a clean **`More ▾`** popover with an active-filter badge.
  - Added plain-HTTP clipboard fallback (`<textarea>` + `document.execCommand('copy')`) for the Share button on internal HTTP LibreNMS deployments.
- **Admin Stream Routing Rules Moved to Fleet Overview:** Removed the stream-rule creation box from the bottom of every device's logs and added an admin-only **Add Exact-Match Stream Routing Rule** form (`POST /plugin/graylog/streams/rule`) inside the **Graylog Streams** panel on Fleet Overview (keeping the existing `/device/{device}/stream-rule` endpoint backwards-compatible).
- **Tests:** Added modular service & facade parity assertions (`153` unit assertions total) and Blade partial single-include & `<script>`-safety checks in `tests/blade-compile.php`.

## 1.2.2 - 2026-12-28

- **Critical Fix #1 — Settings Wipe & TLS Reset on Partial Save:** Refactored `SettingsStore::save()` around `SettingsStore::mergeSettings()` so partial saves (e.g. `device_map` edits or CSV imports from `/plugin/graylog/identity`) ONLY update explicitly supplied keys and never wipe `url`, `default_streams`, `access_mode`, or reset `verify_ssl` to `false`.
- **Critical Fix #2 — Cross-Device Log Matching Leaks:**
  - Changed `match_any_address` default to `false` (opt-in) to avoid shared interface IP / VRRP / syslog-relay log leaks.
  - Extended `DeviceMatcher::detectAmbiguousAliases()` to track ALL identifiers across the fleet — full hostnames, short hostnames, `sysName`s, primary IPs, AND extra interface IPs — dropping any identifier claimed by 2+ devices.
  - Made `fleetAmbiguousAliases()` fail safely (`null`) on DB errors, falling back to explicit `device_map` or FQDN-only instead of assuming zero duplicates.
  - Normalized expanded IPv6 addresses via `inet_ntop(inet_pton(...))` so LibreNMS's uncompressed IPv6 addresses match Graylog.
- **Critical Fix #3 — AI / MCP Redaction Leak & Extended Secret Patterns:** Fed already-redacted rows (`AiEvidenceService::sanitizeRowsForEvidence()`) to `PatternAnalyzer` in both `AiEvidenceService` and `GraylogDataService::fleetOverview()` (closing the `sample` field leak in AI/MCP `get_log_anomalies`), and extended redaction to cover Cisco `secret 8`/`secret 9`, `token: Bearer ...`, `pwd=...`, and FortiGate `psksecret ENC ...`.
- **Critical Fix #4 — Admin-Only Stream Rules:** Enforced `PluginAuthorizer::isAdmin()` on `GraylogDeviceController::addStreamRule()`, hid the stream-rule form from non-admins, routed through regional `ServerRegistry::clientForDevice()`, and added success/failure audit logging.
- **Additional Security & Correctness Fixes:**
  - **Test Connection token exfiltration guard:** Requires re-entering the API token when testing a different server origin (`scheme://host:port`).
  - **Stream boundary enforcement:** Restricted users no longer see global stream lists outside `default_streams`, and `?stream=` cannot escape `default_streams` when configured.
  - **Isolated regional write token:** Global `write_token` is no longer loaded into regional `ServerRegistry` clients.
  - **Zero `env()` outside `config/graylog_plugin.php`:** Safe under `lnms config:cache`.
  - **Wired `PatternAnalyzer::saveBaseline()`** in `graylog:sync-inventory`, **wired interactive concurrency limits** in `searchForDevice()`, **fixed Timeline local DB timezone alignment**, **fixed multi-page CSV/JSON export** up to `max_export_rows`, **fair round-robin Explorer scoping with explicit truncation warning**, **deduplicated `isAdmin()`**, fixed `"startped"` typo & stream/input cache invalidation, and improved Device tab accessibility & badge contrast.

## 1.2.1 - 2026-12-08

- **Cross-Location RBAC Integration Test (`tests/integration-auth.php`):** Added real LibreNMS DB-rolled-back regression tests proving a user authorized for one location (Romania) cannot view devices, Explorer location facets, search results, infrastructure health, or identity mappings from another location (Germany).
- **10,000-Device Scale & Contract Test Suite (`tests/scale-and-contract.php`):** Benchmarks 10,000 simulated devices across 50 sites (including duplicate short hostnames, batched chunking, and cached inventory round-trip), IPv4/IPv6 identity matching, XSS/CSV formula-injection fixtures, and malformed/outage Graylog API contracts.
- **Multi-Version CI Matrix (`.github/workflows/ci.yml`):** Expanded GitHub Actions CI to test PHP `8.2`, `8.3`, and `8.4`, plus `composer validate --strict` and the new scale & contract suite.

## 1.2.0 - 2026-12-08

- **Granular RBAC Permission Matrix & Audit Logging (`PluginAuthorizer`):** Fail-closed permission checks for log export (`GRAYLOG_PLUGIN_ALLOW_NOC_EXPORT` / `graylog.export`), infrastructure health (`graylog.health`), identity mapping (`graylog.identity`), write operations, and settings, plus LibreNMS Eventlog audit records for both successful and failed admin actions.
- **Separate Read & Write API Credentials (`GRAYLOG_PLUGIN_WRITE_TOKEN`):** Dedicated write token used exclusively for stream/input/rule mutations while read queries stay on the read-only token.
- **TLS CA Bundle, Redirect Blocking & Strict URL Validation:** Added `GRAYLOG_PLUGIN_CA_BUNDLE` support for enterprise internal CAs, disabled HTTP redirects (`allow_redirects => false`) to prevent Basic Auth token leakage, and added `GraylogClient::validateApiUrl()` rejecting non-HTTP(S) schemes and embedded credentials.
- **CSV Formula-Injection Protection, Export Caps & Secret Redaction:** Neutralizes leading `=`, `+`, `-`, `@`, `\t`, `\r` cells in CSV exports, caps exported rows (`GRAYLOG_PLUGIN_MAX_EXPORT_ROWS`), and redacts sensitive firewall/auth fields in CSV/JSON exports.
- **Configurable Query Complexity Limits:** Enforces max parenthesis nesting depth (`6`) and max boolean operator count (`GRAYLOG_PLUGIN_MAX_QUERY_CLAUSES`, default `20`).

## 1.1.0 - 2026-12-08

- **Redis-Aware Caching & Epoch Invalidation (`CacheManager`):** Added `CacheManager` supporting `GRAYLOG_PLUGIN_CACHE_STORE=redis`, epoch-based instant invalidation across all web/poller nodes on Settings or Identity saves, distributed locking (`withLock()`) for `graylog:sync-inventory` and `graylog:ingest-events`, and separate concurrency limits (`GRAYLOG_PLUGIN_MAX_INTERACTIVE_CONCURRENCY` / `GRAYLOG_PLUGIN_MAX_SCHEDULED_CONCURRENCY`).
- **Multiple Graylog Servers (`ServerRegistry`):** Added optional regional/site multi-server routing via `GRAYLOG_PLUGIN_SERVERS` JSON with independent credentials, URLs, TLS settings, and `location_ids`.
- **Auto-Refresh Concurrency Protection:** Added `AbortController` + in-flight request guard in the Device Graylog tab so auto-refresh ticks never stack concurrent queries.
- **Scaling Guide:** Added `docs/architecture-scaling.md` documenting Redis, distributed locking, concurrency limits, and multi-server setup.

## 1.0.0 - 2026-12-08

- **Absolute Date/Time Picker & Histogram Click-to-Zoom:** Added a custom `from` / `to` UTC date/time selector on the Device Graylog tab and made every histogram bar clickable to zoom directly into that bucket's exact `[start_iso, end_iso]` window.
- **Timezone-Aware Logs (`UTC` / `Local TZ`):** Added a 1-click toggle to render timestamps in either UTC or the engineer's local browser timezone.
- **Shareable Investigation URLs & Saved Bookmarks:** Automatically syncs active query/time/filter state into the browser URL (`history.replaceState`) with a **Share** copy-link button and per-user **Saved Search Bookmarks** (`localStorage`).
- **Search Term Highlighting:** Highlights matched Lucene search tokens directly inside log messages.
- **Neighbor-Device Log Correlation:** Discovers authorized LLDP/CDP neighboring LibreNMS devices (`links` table, strictly RBAC-filtered via `Device::hasAccess($user)`) and surfaces 1-click **Neighbor Logs** shortcuts on the Device Graylog tab.

## 0.9.0 - 2026-12-08

- **Read-Only AI-Powered Log Investigation (`AiEvidenceService` + Device Tab "Investigate with AI"):**
  - Builds bounded, secret-redacted evidence bundles (stripping passwords, tokens, Bearer headers, SNMP communities, private keys, and sensitive structured fields) and marks all log content as untrusted data.
  - Supports 100% local execution with zero internet dependency: optional local Ollama / OpenAI-compatible LLM (`GRAYLOG_PLUGIN_AI_URL` / `GRAYLOG_PLUGIN_AI_MODEL` / `GRAYLOG_PLUGIN_AI_KEY`), plus a built-in deterministic evidence synthesizer that separates timestamped **Evidence**, **Hypotheses**, and **Recommended Read-Only Checks**.
- **Read-Only MCP / Internal Tool API (`/plugin/graylog/mcp/tools` & `/plugin/graylog/mcp/call`):**
  - Exposes 8 strictly RBAC-enforced, bounded, secret-redacted read-only tools complementing `librenms-mcp`: `search_device_logs`, `search_site_logs`, `get_log_patterns`, `get_device_last_seen`, `get_log_anomalies`, `get_graylog_health`, `get_related_network_events`, and `get_incident_timeline`.

## 0.8.0 - 2026-12-08

- **Device Identity Management UI (`/plugin/graylog/identity`):** Dedicated admin UI replacing manual JSON edits for `device_map`, featuring match status audit (`Explicit`, `Exact`, `IP Match`, `Ambiguous`, `Unmatched`), inline alias editor, live Graylog **Test** button, and bulk **CSV Import/Export**.
- **Graylog Event & LibreNMS Alert Integration (`EventIngestionService`):**
  - Added idempotent Artisan command **`php artisan graylog:ingest-events [--range=900] [--limit=50]`** that ingests Graylog Events/Alerts into LibreNMS `Eventlog` deduplicated by Graylog event ID (`storage/app/graylog-plugin/ingested-events.json`).
  - Added fail-closed authenticated webhook receiver **`POST /plugin/graylog/webhook/events`** (requires `GRAYLOG_PLUGIN_WEBHOOK_SECRET` via `X-Graylog-Webhook-Secret` or `Authorization: Bearer`).
- **Graylog Infrastructure Health Dashboard (`/plugin/graylog/health` & `/plugin/graylog/health/metrics`):** Monitors cluster nodes, incoming msg/s throughput, message journal utilization, input/process/output buffers, OpenSearch/Elasticsearch cluster status, and indexing failures, plus a JSON metrics endpoint for LibreNMS/Prometheus scraping.
- **Configuration Change Investigation & Oxidized Correlation:** Extracts administrator username, access method (`SSH`/`Console`/`HTTPS`/`NETCONF`), and source IP from config-change logs and correlates subsequent LibreNMS alerts within +30m on the Unified Incident Timeline.
- **Cross-Plugin Ecosystem Bridge (`PluginBridge`):** Dynamically discovers installed sibling plugins (**Oxidized**, **Akvorado**, **Semaphore**, **WebSSH**, **Nautobot**, **MTR**, **AI**) and renders contextual **Investigate in…** shortcuts on the Device Graylog tab.

## 0.7.0 - 2026-12-08

- **Global Network Log Explorer (`/plugin/graylog/explorer`):** Cross-device log investigation strictly scoped to the viewer's authorized LibreNMS devices, with filters for **Location**, **Vendor / OS**, **Device Group**, **Normalized Network Event**, **Time Range**, **Severity**, and validated **Lucene Query**, mapping every result back to its LibreNMS device.
- **Unified Incident Timeline (`Timeline` tab on Device Graylog page):** Correlates Graylog syslog messages, LibreNMS Alerts (`alert_log`), and LibreNMS Eventlog (`eventlog` — interface state changes, reboots, Oxidized config changes) in one chronological timeline.
- **Port-Level Graylog Integration:** Added a **Port filter dropdown** on the Device Graylog tab using vendor-smart interface search variants (`GigabitEthernet1/0/48` / `Gi1/0/48` / `1/0/48`, `Ethernet1/48` / `Eth1/48`, OmniSwitch/Aruba `1/1/48`, Fortinet `port12`, Juniper `ge-0/0/1`), plus automatic interface extraction on every log row.
- **Vendor-Specific Event Normalization (`EventNormalizer` + `docs/graylog-pipeline-rules.txt`):** Classifies Cisco, ALE/OmniSwitch, Aruba, Juniper, Fortinet, and Palo Alto messages into canonical events (`interface.down`, `interface.up`, `routing.bgp.down`, `routing.ospf.down`, `security.auth.failure`, `security.mac.flap`, `security.loop.detected`, `system.config.changed`, `system.stack.member.lost`, `system.power.failure`, `vpn.tunnel.down`), respecting pre-normalized Graylog pipeline fields with PHP fallback.
- **Statistical Log-Pattern Anomaly Detection (`PatternAnalyzer`):** Fingerprints warning/error patterns (normalizing IPs, MACs, ports, PIDs, hex, timestamps) to surface **First seen** patterns, **+X% volume spikes**, and **Multi-device** outbreaks on Fleet Overview.
- **Fleet Logging Compliance & Onboarding Helper:** Added a **Fleet Logging Compliance** progress bar (Logging normally / Reachable but not logging / Unreachable / Mapping unresolved), **Logging Coverage by Location** table, and vendor-specific syslog remediation commands on silent devices.

## 0.6.0 - 2026-12-08

- **P1 — Cache Fingerprinting:** Included Graylog server URL, configured default stream filters, and `source_field` hash fingerprint in all cache keys (`GraylogDataService::cacheFingerprint()`).
- **P1 — Absolute Time-Range Bounds & Fallback Aggregation:** Added `GraylogDataService::validateAbsoluteTimerange()` to validate ISO-8601 timestamps, reject inverted ranges, and enforce a 30-day max duration; ensured absolute searches also fall back to `aggregatePost(..., ['level'], ...)` if 2-field aggregation fails.
- **P1 — Case-Insensitive Source Count Merging:** Merged mixed-case Graylog source counts (`RO-SW1` + `ro-sw1`) via `mergeSourceCount()` / `mergeErrorCount()` instead of overwriting existing buckets.
- **P1 — API Response Schema Validation:** Validated response schemas in `parseSearchMessagesResponse()`, `parseAggregateResponse()`, `listStreams()`, and `listInputs()` so malformed/non-JSON proxy responses return explicit errors instead of empty successful lists.
- **P2 — Separate `unknown` Severity Bucket:** Missing/non-numeric syslog levels are now classified as `unknown` (rendered in gray in the histogram and legend) instead of informational.
- **P2 — Bounded Retries & Operational Connection Test:** Added bounded retries (2 retries, 200ms) strictly for safe idempotent read requests (`ConnectionException` and HTTP 429/502/503/504), and updated `testConnection()` to distinguish `connected` from `operational` (Search API working).
- **P2 — Firewall Filter, Strict `device_map` Validation & Pagination Cap:** Removed `close` and unquoted `utmaction:blocked` in `fw_deny`; added strict `DeviceMatcher::validateDeviceMapJson()` validation on Settings save; capped search pagination offset at `10,000`.

## 0.5.1 - 2026-12-08

- **Reliability (P1 — Explicit Device Audit States):** Fleet Overview now strictly distinguishes **No logs received** (`silent`), **Graylog unavailable** (`graylog_unavailable`), **Incomplete search results** (`incomplete_results`), **Device mapping missing** (`mapping_missing`), **Permission denied** (`permission_denied`), and **Unknown state** (`unknown`).
- Devices are **never** classified as silent when the underlying Graylog source aggregation fails, results are truncated without exhaustive supplementation, or a device has no usable source candidates; they are surfaced separately under **Unclassified / Unknown State Devices** (and `graylog:sync-inventory` refuses to overwrite a valid cache during a Graylog outage).

## 0.5.0 - 2026-12-08

- **Security (P0 — Fail-Closed Empty Device Scope):** `DeviceMatcher::composeQuery()` and `GraylogDataService::searchForDevice()` now strictly fail closed (returning `''` / empty result set) when a device has no usable source candidates, preventing unresolved devices from ever executing `*` or unrestricted Graylog searches.
- **Security (P0 — Lucene Query Boundary Hardening):** Added `DeviceMatcher::validateUserQuery()` to reject unbalanced parentheses/brackets/braces, unclosed quotes, trailing escapes, control characters, and leading/trailing boolean operators (`AND`/`OR`/`&&`/`||`) before composing device-scoped queries, blocking parenthesis-breakout injection attempts (`) OR * OR (`). Added adversarial unit tests.
- **Security & Data Integrity (P1 — Duplicate Short Hostname Suppression):** Added fleet-wide `DeviceMatcher::detectAmbiguousAliases()` so short hostnames or `sysName`s shared by 2+ LibreNMS devices (e.g. `switch01.romania.*` vs `switch01.germany.*`) are automatically suppressed to prevent cross-site log mixing. Displays match method, confidence, and skipped ambiguous aliases in the Device tab.
- **Canonical Matching Parity (P1 — Fleet Overview vs Device Tab):** Unified Fleet Overview, `graylog:sync-inventory`, and Device Tab on `DeviceMatcher::matchDevicesBulk()` / `matchDevice()`, bulk-loading discovered IPv4/IPv6 addresses (2 SQL queries, zero N+1) and matching `gl2_remote_ip` in Fleet Overview when `match_any_address` is enabled.

## 0.4.1 - 2026-12-08

- **Bug Fix (P1 — Full-Window Server-Side Histogram):**
  - Replaced page-row histogram bucketing in `GraylogDataService::searchForDevice()` with a server-side Graylog 7 time-bucket aggregation (`groups=[timestamp, level]`, `metrics=[count]`) across the entire selected time window (relative or absolute via `POST /api/search/aggregate`), completely independent of pagination.
  - Derived both the stacked severity histogram and the full-window severity totals from the same server-side aggregation so they always match 100%.
  - Pre-populated empty time buckets (`total = 0`) across the full selected window so quiet periods are accurately represented on the chart timeline with hover tooltips.

## 0.4.0 - 2026-12-08

- **Scalability (P1 — 1,000–10,000+ Device Fleets):**
  - Added local cached source inventory (`SourceInventoryStore`, stored at `storage/app/graylog-plugin/source-inventory.json`) populated by a new Artisan command **`php artisan graylog:sync-inventory`** (`--range=3600 --limit=5000`) for instant, exhaustive Fleet Overview audits across thousands of devices.
  - Added **batched device-scoped aggregation** (`GraylogDataService::aggregateCandidatesInBatches()`) so devices outside Graylog's top-N bucket cap are queried in targeted batches and never falsely marked as silent.
  - Raised `GraylogClient::aggregate()` bucket cap from `500` to `10,000` (live admin overview defaults to `2,000` with automatic batched supplementation for unmatched devices).
  - Added a **Cached Inventory** freshness badge and a **Large-fleet truncation notice** to the Fleet Overview UI.
- **Security Hardening (P0):**
  - Restricted (non-admin / non-`global-read`) users now run device-scoped batched aggregations directly against their authorized devices instead of global `*` source aggregations, and the **Shadow Sources** KPI card and panel are hidden from restricted users.

## 0.3.1 - 2026-12-08

- **Security (P0):** Fix fail-open device authorization in `GraylogDataService::authorizedDevices()` by invoking LibreNMS's `Device::hasAccess($user)` Eloquent scope directly (instead of checking `method_exists($query, 'hasAccess')`, which returns `false` on dynamic Eloquent scopes) and strictly failing closed (`[]`) when `$user` is null or authorization fails.
- **Security:** Scope Fleet Overview (`GraylogOverviewController`) with `Gate::authorize('viewAny', Device::class)`, restrict global Shadow Sources / Streams / Inputs to `global-read` / `admin` (`viewAll`) users, and filter Graylog Events to authorized devices for restricted users.
- **Testing:** Add real LibreNMS integration regression test (`tests/integration-auth.php`) verifying restricted Device Group RBAC inside a rolled-back DB transaction.

## 0.3.0 - 2026-12-06

- **Custom Quick Filter Pills UI (`/plugin/graylog/settings`):** Add, edit, and remove custom filter pills (Label, Lucene Query, optional Max Severity, and optional OS Scope like `*`, `aos7,aos8`, `fortigate`) persisted in `plugins.settings` across upgrades, plus an option to show/hide built-in OS quick filters.
- **OmniSwitch AOS8 Manual Enhancements:**
  - Added **Customer Events (`CUSTLOG`)** quick filter pill for `aos`/`aos6`/`aos7`/`aos8` devices to isolate clean customer-readable switch events from internal daemon `INFO` chatter.
  - Added RFC5424 subsystem extraction (`swlog - - - <app> <subapp> <sev>(<n>)`) for OmniSwitch switches with `swlog advanced enable`.

## 0.2.1 - 2026-12-06

- Fix expanded Structured Field Inspector wrapping long field values into a 1-character vertical column by using a 2-row card layout (field name + `+Filter`/`-Exclude` header above full-width value).
- Dynamically switch the 4th table column header between `Facility` (`Raw` view) and `Count` (`Grouped` view).

## 0.2.0 - 2026-12-06

- **Subsystem Auto-Detection & Clickable Filter/Exclude Chips:** Automatically extracts daemon/subsystem tags (OmniSwitch `swlogd`, FortiGate `type/subtype`, Cisco/EOS mnemonics, Linux daemons) and displays clickable chips above the device log table to filter or one-click exclude (`×`) noisy subsystems.
- **Grouped / Deduplicated View (`Raw` vs `Grouped`):** Collapses repetitive log patterns with `×N` occurrence counts, first/last seen timestamps, and expandable occurrences.
- **Strip Graylog `"-"` Placeholder Fields:** Removes empty `"-"` sentinel fields returned by Graylog 7's tabular schema from the Structured Field Inspector and CSV/JSON exports.
- **Adaptive Burst Histogram & Full-Window Severity Totals:** Adapts histogram bucket widths to the actual message time span and displays full-window Error/Warning/Info totals via `/api/search/aggregate`.
- **OmniSwitch (`aos6`/`aos7`/`aos8`) Quick Filters:** Adds *Hide Flash/MIP Noise*, *DoS Alerts*, and *ARP Changes* pills.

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
