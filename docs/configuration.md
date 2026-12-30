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
| `GRAYLOG_PLUGIN_DEFAULT_RANGE` | `3600` | Default time range in seconds |
| `GRAYLOG_PLUGIN_DEFAULT_LIMIT` | `50` | Default rows per page |
| `GRAYLOG_PLUGIN_CACHE_TTL` | `30` | Cache time in seconds. `0` turns it off |

## Limits

| Option | Default | Purpose |
|---|---|---|
| `GRAYLOG_PLUGIN_ALLOW_NOC_EXPORT` | `true` | Let non-admin users export logs |
| `GRAYLOG_PLUGIN_MAX_EXPORT_ROWS` | `250` | Rows per export, up to 1000 |
| `GRAYLOG_PLUGIN_MAX_QUERY_CLAUSES` | `20` | Most AND, OR and NOT operators in one search |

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

### Learning period

Each device is tracked for at least **3 days** and **10 active sync runs** before any silence event can fire. Devices that have never logged, are down/ignored/disabled in LibreNMS, have ambiguous names, or route to a regional Graylog server are never reported.

After learning, a device's quiet limit is the larger of `GRAYLOG_PLUGIN_SILENCE_MIN_HOURS` and `3 ×` its second-longest quiet gap from the last 30 days (capped at 7 days), so quiet-by-nature devices adapt automatically while a single outage does not raise the limit. If 5 or more devices (and at least 30% of learned devices) go quiet together, one cluster-level warning event is written instead of per-device alerts.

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
