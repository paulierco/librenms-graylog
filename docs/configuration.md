# Configuration

Most settings are on the plugin's **Settings** page. You only need this page for `.env` setup or optional features.

Add options to `/opt/librenms/.env`, then run `php artisan config:clear`. Values saved on the Settings page override `.env`.

## Connection

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_URL` | empty | Graylog address, for example `https://graylog.example.com:9000` |
| `GRAYLOG_PLUGIN_TOKEN` | empty | Graylog API token |
| `GRAYLOG_PLUGIN_PUBLIC_URL` | same as URL | Address used for "Open in Graylog" links |
| `GRAYLOG_PLUGIN_VERIFY_SSL` | `true` | Check the TLS certificate. Keep this on |
| `GRAYLOG_PLUGIN_CA_BUNDLE` | empty | Path to your own CA file, for internal certificates |
| `GRAYLOG_PLUGIN_TIMEOUT` | `10` | Request timeout in seconds |

If you keep the token in `.env`, keep the URL there too. The plugin won't send a saved token to a different server.

### Health page permissions

These Graylog permissions are checked by the Health page (verified against Graylog `7.2.3` source):

| Health value | Graylog endpoint | Required permission | Required for overall status? | In built-in `Reader` role? |
|---|---|---|---|---|
| Cluster nodes | `GET /api/cluster` | `system:read:<nodeId>` | Yes (`unknown` if missing) | Yes |
| Indexer cluster health | `GET /api/system/indexer/cluster/health` | `indexercluster:read` | Yes (`unknown` if missing) | Yes |
| Throughput (msg/s) | `GET /api/system/throughput` | `throughput:read` | No (403 keeps status) | Yes |
| Message journal | `GET /api/cluster/{nodeId}/journal` (fallback `GET /api/system/journal`) | `journal:read` | No (403 keeps status) | Yes |
| Buffer utilization | `POST /api/cluster/metrics/multiple` | `metrics:read:<metricName>` | No (403 keeps status) | Yes |
| Indexing failures (last 24h) | `GET /api/system/indexer/failures/count?since=...` | `indices:failures` | No (403 keeps status) | **No** |

When a read-only token receives HTTP `403` on an optional value (such as indexing failures with the default `Reader` role), the page shows `Not available: this Graylog user has no permission` and does not degrade the overall status. Non-403 failures (timeout, HTTP `500`, invalid response) still mark the status `unknown`.

## Write access

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_ACCESS_MODE` | `read_only` | Set to `read_write` to let admins manage streams and inputs |
| `GRAYLOG_PLUGIN_WRITE_TOKEN` | empty | Separate token used only for changes. If empty, the main token is used |

## Matching devices

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_SOURCE_FIELD` | `source` | Graylog field that holds the device name |
| `GRAYLOG_PLUGIN_DEVICE_MAP` | `{}` | Manual names, for example `{"42":"fw-edge-01"}`, where 42 is the LibreNMS device ID |
| `GRAYLOG_PLUGIN_MATCH_ANY_ADDRESS` | `false` | Also match interface IPs and the sender's IP |
| `GRAYLOG_PLUGIN_DEFAULT_STREAMS` | empty | Search only these stream IDs, separated by commas |

If two devices share a name or IP, the plugin ignores it for both, so neither shows the other's logs. Set the correct name on the **Identity** page.

## Display

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_DEVICE_TAB` | `true` | Show the Graylog tab on device pages |
| `GRAYLOG_PLUGIN_DEVICE_CARD` | `true` | Show the async "Graylog, last 24 hours" card on the device Overview page |
| `GRAYLOG_PLUGIN_PORT_TAB` | `true` | Show the async Graylog logs panel under each port's Plugins tab |
| `GRAYLOG_PLUGIN_DEFAULT_RANGE` | `3600` | Default time range in seconds |
| `GRAYLOG_PLUGIN_DEFAULT_LIMIT` | `50` | Default rows per page |
| `GRAYLOG_PLUGIN_CACHE_TTL` | `30` | Cache time in seconds. `0` turns it off |

## Limits

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_ALLOW_NOC_EXPORT` | `true` | Let non-admin users export logs |
| `GRAYLOG_PLUGIN_MAX_EXPORT_ROWS` | `250` | Rows per export, up to 1000 |
| `GRAYLOG_PLUGIN_MAX_QUERY_CLAUSES` | `20` | Most AND, OR and NOT operators in one search |
| `GRAYLOG_PLUGIN_MAX_INTERACTIVE_CONCURRENCY` | `8` | Most interactive Graylog requests allowed at the same time (introduced in v1.6.0) |

Exports hide common password and token formats, but can't catch every secret. Check a file before sharing it.

## Graylog alerts in the LibreNMS event log

Choose one method:

**Scheduled:** run this every few minutes from cron.

```bash
php /opt/librenms/artisan graylog:ingest-events
```

**Webhook:** set `GRAYLOG_PLUGIN_WEBHOOK_SECRET` to a long random value. In Graylog, create an HTTP notification that sends to:

```
https://<your-librenms>/plugin/graylog/webhook/events
```

Send the secret in the `X-Graylog-Webhook-Secret` header. The webhook is off until a secret is set.

**Linking Graylog alerts to LibreNMS devices:** in Graylog, `event.source` is always the Graylog server hostname, not the network device. To let LibreNMS link alerts to the right device (and show them to restricted users), configure each Graylog event definition to **group by `source`** (or your configured source field), or add a custom field named `source` (or `librenms_device_id`). For HTTP webhooks, if no field is present and every backlog message comes from the same `source`, that source is used. Otherwise the alert is logged under `Graylog` with no device attached.

## Alerts when a device stops sending logs

The plugin can write a LibreNMS event log entry when a device that normally logs goes quiet, and a recovery entry when its logs return. It runs inside the existing `graylog:sync-inventory` job using the source counts already collected (no extra Graylog queries).

### Turn it on

Add to `/opt/librenms/.env` and run `php artisan config:clear`:

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_SILENCE_EVENTS` | `false` | Enable silence and recovery events during `graylog:sync-inventory` |
| `GRAYLOG_PLUGIN_SILENCE_MIN_HOURS` | `2` | Shortest quiet period (in hours) before a device can be reported silent |

Schedule `graylog:sync-inventory` from cron (for example, every 10 minutes):

```cron
*/10 * * * * librenms php /opt/librenms/artisan graylog:sync-inventory >/dev/null 2>&1
```

Always use the same `--range` (default `3600`, 1 hour). Running `graylog:sync-inventory` with a different `--range` restarts learning for all devices.

### Learning period

Each device is tracked for at least **3 days** and **10 active sync runs** before any silence event can fire. Devices that have never logged, are down/ignored/disabled in LibreNMS, have no match candidates, or route to a regional Graylog server are never reported. Devices with an ambiguous name (shared short hostname or IP) are not monitored until they are mapped in **Settings** (`device_map`) or on the **Identity** page.

After learning, a device's quiet limit is the larger of `GRAYLOG_PLUGIN_SILENCE_MIN_HOURS` and `3 ×` its second-longest quiet gap from the last 30 days (capped at 7 days), so quiet-by-nature devices adapt automatically while a single outage does not raise the limit. With the default 1-hour `--range`, a device stays active in the sync window for up to 1 hour after its last log, so it is reported about 1 hour later than its limit (for example, around 3 hours after its last log when `GRAYLOG_PLUGIN_SILENCE_MIN_HOURS=2`).

### Flood protection

If at least one device crosses its silence limit while 5 or more healthy learned devices (and at least 30% of healthy learned devices) are unusually quiet — quiet longer than their own second-longest gap — the plugin writes one cluster-level warning event instead of individual device alerts. The flood state stays active while at least 5 devices and 30% of healthy learned devices remain unusually quiet, suppressing per-device silence alerts and excluding flood gaps from learning. When the flood ends, non-silent devices reset their quiet timer so slower devices have a full normal period to log again before any individual alert fires.

### LibreNMS alert rule

Create a normal alert rule under **Alerts → Alert Rules → Create new alert rule** with **Match All (AND)** and these three conditions:

1. `eventlog.type` **equal** `graylog`
2. `eventlog.message` **begins_with** `Stopped sending logs`
3. `eventlog.datetime` **greater_or_equal** `` `macros.past_60m` `` *(select `macros.past_60m` from the dropdown or keep the backticks so LibreNMS expands it as a macro)*

> **Note:** Because the rule checks `macros.past_60m` and the silence event is written once when a device goes quiet, this alert clears by itself after 60 minutes even if the device is still silent. Check **Overview → Plugins → Graylog — Overview** to see devices that remain silent.

## AI investigation

Without setup, **Quick Diagnosis** on the device tab uses built-in rules and sends nothing outside LibreNMS. To use a language model instead:

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_AI_URL` | empty | Full chat address, for example `http://localhost:11434/v1/chat/completions` |
| `GRAYLOG_PLUGIN_AI_MODEL` | `llama3.1` | Model name |
| `GRAYLOG_PLUGIN_AI_KEY` | empty | API key, if the service needs one |

The plugin sends log samples to this address. Common secrets are removed first, but use a server you trust.

## JSON endpoints for tools

`/plugin/graylog/mcp/tools` lists eight read-only tools, and `/plugin/graylog/mcp/call` runs them. They need a logged-in LibreNMS session and follow the same permissions as the pages.
