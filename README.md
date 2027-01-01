# LibreNMS Graylog

See your Graylog logs inside LibreNMS, matched to the right device.

![Graylog tab on a device page, with made-up devices](docs/screenshots/device-tab.jpg)

## What it does

- **Device logs:** search, filter and export a device's logs from its own **Graylog** tab.
- **Timeline:** see logs, LibreNMS alerts and device events in one list.
- **Log Explorer:** search and export (CSV/JSON) across authorized devices by location, system, device group, event, severity, or device, with a "Which devices" panel sorted by first reporter and shareable URLs.
- **Fleet Overview:** see which devices need attention first, with one status bar, syslog setup commands, and expandable lists for sources not in LibreNMS, location coverage, and recent alerts.
- **Graylog server:** check nodes, journal, buffers, indexing errors, streams, inputs, and stream rules.
- **Settings:** grouped into Connection (with collapsible Advanced options), Devices and streams (pick streams by name, preserving missing saved streams), and Saved searches.
- **Device Overview card & Port tab:** lightweight async summaries on LibreNMS device and port pages.

Users only see logs for devices they can already view in LibreNMS.

## Requirements

- LibreNMS 26.x or newer
- PHP 8.2 or newer (your LibreNMS version may need a newer one)
- Graylog 7.x and an API token

## Install

Run as the `librenms` user:

```bash
cd /opt/librenms
composer config --global repositories.librenms-graylog '{"type":"vcs","url":"https://github.com/paulierco/librenms-graylog.git","no-api":true}'
./lnms plugin:add community/librenms-graylog 1.9.0 && php artisan config:clear && php artisan view:clear && php artisan route:clear
```

Then enable **graylog** in LibreNMS under **Plugins → Plugin Admin**.

## Set up

1. In Graylog, create a user with **read-only** access and generate an API token for it.
2. In LibreNMS, open **Overview → Plugins → Graylog — Overview → Settings**.
3. Enter the Graylog URL and token, then click **Test Connection**.
4. Save, and open any device's **Graylog** tab.

**No logs for a device?** Its name in Graylog probably differs from its name in LibreNMS. Open **Identity** from the Fleet Overview page and enter the name Graylog uses.

## Who can do what

| Action | Who |
|---|---|
| View a device's logs | Anyone who can view that device |
| Export logs | Same, unless you [turn it off](docs/configuration.md#limits) |
| View Graylog health | Admins and global read-only users |
| Change settings and device names | Admins |
| Pause streams, stop inputs, add stream rules | Admins, only in read-write mode |

The plugin starts in **read-only** mode and can't change anything in Graylog until an admin switches it to read-write.

> **Keep "Match any discovered address" off** unless you need it. If LibreNMS monitors your syslog relay, turning it on can show relayed logs from other devices to anyone who can view the relay.

## Upgrade

Run the `plugin:add` command again with the new version, then the three `clear` commands. Check the [changelog](CHANGELOG.md) first.

Coming from 1.2.1 or older? Check **Verify TLS**, the server URL, default streams and access mode in Settings. Those versions could reset them.

## More

- [Configuration](docs/configuration.md): all `.env` options, alerts from Graylog, AI
- [Large networks](docs/architecture-scaling.md): scheduled sync, Redis, several Graylog servers
- [Pipeline rules](docs/graylog-pipeline-rules.txt): optional event tagging in Graylog
- [Report a problem](https://github.com/paulierco/librenms-graylog/issues)

## License

[MIT](LICENSE)
