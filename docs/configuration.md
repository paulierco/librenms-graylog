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
