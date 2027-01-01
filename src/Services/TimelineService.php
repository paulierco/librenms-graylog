<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Unified Incident Timeline service correlating Graylog syslog messages with
 * LibreNMS alerts, eventlog entries, Oxidized/interface events, and post-change alerts.
 */
final class TimelineService
{
    public function __construct(private readonly ?GraylogClient $client = null)
    {
    }

    private function api(?Device $device = null): GraylogClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        if ($device !== null && class_exists(ServerRegistry::class)) {
            return ServerRegistry::clientForDevice($device);
        }

        return new GraylogClient();
    }

    /**
     * Build a Unified Incident Timeline for a single authorized LibreNMS device.
     *
     * @return array{ok: bool, error: string|null, events: array<int, array<string, mixed>>, counts: array<string, int>, graylog_truncated: bool}
     */
    public function deviceTimeline(Device $device, Request $request): array
    {
        $fromIso = trim((string) $request->query('from', ''));
        $toIso = trim((string) $request->query('to', ''));
        $range = max(300, min(GraylogDataService::MAX_WINDOW_SECONDS, (int) $request->query('range', 3600)));
        $untilDb = null;

        if ($fromIso !== '' || $toIso !== '') {
            $absCheck = HistogramBuilder::validateAbsoluteTimerange($fromIso, $toIso, GraylogDataService::MAX_WINDOW_SECONDS);
            if (! $absCheck['ok']) {
                return [
                    'ok' => false,
                    'error' => (string) ($absCheck['error'] ?? 'Invalid absolute time range.'),
                    'events' => [],
                    'counts' => ['graylog' => 0, 'alert' => 0, 'eventlog' => 0],
                    'graylog_truncated' => false,
                ];
            }
            $timerange = ['type' => 'absolute', 'from' => $absCheck['from'], 'to' => $absCheck['to']];
            // LibreNMS alert_log.time_logged and eventlog.datetime use local/app timezone, not forced UTC.
            $fromTs = strtotime((string) $absCheck['from']) ?: (time() - $range);
            $toTs = strtotime((string) $absCheck['to']) ?: time();
            $sinceDb = date('Y-m-d H:i:s', $fromTs);
            $untilDb = date('Y-m-d H:i:s', $toTs);
        } else {
            $timerange = ['type' => 'relative', 'from' => $range];
            $sinceDb = date('Y-m-d H:i:s', time() - $range);
        }

        $timeline = [];
        $counts = ['graylog' => 0, 'alert' => 0, 'eventlog' => 0];
        $graylogTruncated = false;
        $error = null;

        // 1. Graylog syslog messages (uses regional ServerRegistry client + profile settings when configured)
        $profile = ($this->client === null && class_exists(ServerRegistry::class))
            ? ServerRegistry::profileForDevice($device)
            : null;
        $api = $this->api($device);
        if ($api->isConfigured()) {
            $settings = SettingsStore::all();
            $matchInfo = DeviceMatcher::matchDevice($device);
            $sourceField = $profile !== null
                ? (string) ($profile['source_field'] ?? 'source')
                : (string) ($settings['source_field'] ?? 'source');
            $matchAny = (bool) ($settings['match_any_address'] ?? false);
            $deviceClause = DeviceMatcher::buildDeviceQuery($matchInfo['candidates'], $sourceField, $matchAny);
            $streams = $profile !== null
                ? HistogramBuilder::parseStreamList((string) ($profile['default_streams'] ?? ''))
                : HistogramBuilder::parseStreamList((string) ($settings['default_streams'] ?? ''));

            if ($deviceClause !== '') {
                $onlyNotable = $request->boolean('notable', true);
                $maxLvl = $onlyNotable ? 4 : null;
                $query = DeviceMatcher::composeQuery($deviceClause, '', $maxLvl);
                if ($query !== '') {
                    $glRes = $api->searchMessages($query, $timerange, 100, 0, $streams);
                    if ($glRes['error'] !== null) {
                        $error = $glRes['error'];
                    }
                    if (count($glRes['rows']) >= 100) {
                        $graylogTruncated = true;
                    }
                    foreach ($glRes['rows'] as $row) {
                        $ts = strtotime((string) ($row['timestamp'] ?? '')) ?: 0;
                        $lvl = $row['level'] ?? null;
                        $sev = (is_int($lvl) && $lvl <= 3) ? 'danger' : ((is_int($lvl) && $lvl === 4) ? 'warning' : 'info');
                        $normEv = $row['normalized_event'] ?? null;
                        $actor = ($normEv === 'system.config.changed')
                            ? EventNormalizer::extractConfigChangeActor((string) ($row['message'] ?? ''), is_array($row['fields'] ?? null) ? $row['fields'] : [])
                            : null;
                        $timeline[] = [
                            'ts' => $ts,
                            'timestamp' => (string) ($row['timestamp'] ?? ''),
                            'source_type' => 'graylog',
                            'source_label' => 'Graylog',
                            'severity' => $sev,
                            'title' => $normEv
                                ? (EventNormalizer::catalog()[$normEv]['label'] ?? $normEv)
                                : ($row['subsystem'] !== '' ? $row['subsystem'] : ($row['level_name'] ?? 'Syslog')),
                            'badge' => $normEv ?: ($row['subsystem'] ?: null),
                            'interface' => $row['interface'] ?? null,
                            'actor' => $actor,
                            'message' => (string) ($row['message'] ?? ''),
                        ];
                        $counts['graylog']++;
                    }
                }
            }
        }

        // 2. LibreNMS Alert Log (`alert_log` + `alert_rules`)
        if (class_exists(DB::class)) {
            try {
                $alertsQ = DB::table('alert_log')
                    ->leftJoin('alert_rules', 'alert_rules.id', '=', 'alert_log.rule_id')
                    ->where('alert_log.device_id', $device->device_id)
                    ->where('alert_log.time_logged', '>=', $sinceDb);
                if ($untilDb !== null) {
                    $alertsQ->where('alert_log.time_logged', '<=', $untilDb);
                }
                $alerts = $alertsQ
                    ->orderByDesc('alert_log.time_logged')
                    ->limit(50)
                    ->select(['alert_log.time_logged', 'alert_log.state', 'alert_rules.name', 'alert_rules.severity'])
                    ->get();

                foreach ($alerts as $al) {
                    $stateInt = (int) ($al->state ?? 0);
                    $stateLabel = match ($stateInt) {
                        1 => 'Alert Raised',
                        0 => 'Alert Recovered',
                        2 => 'Alert Acknowledged',
                        default => 'Alert State '.$stateInt,
                    };
                    $sev = $stateInt === 0 ? 'success' : ($stateInt === 1 ? 'danger' : 'warning');
                    $ts = strtotime((string) $al->time_logged) ?: 0;
                    $timeline[] = [
                        'ts' => $ts,
                        'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $ts),
                        'source_type' => 'alert',
                        'source_label' => 'LibreNMS Alert',
                        'severity' => $sev,
                        'title' => (string) ($al->name ?? 'LibreNMS Alert'),
                        'badge' => $stateLabel,
                        'interface' => null,
                        'message' => $stateLabel.': '.(string) ($al->name ?? 'Alert rule'),
                    ];
                    $counts['alert']++;
                }
            } catch (Throwable) {
                // Ignore if alert_log schema differs
            }

            // 3. LibreNMS Eventlog (`eventlog` — interface up/down, reboots, Oxidized, config/plugin events)
            try {
                $evLogsQ = DB::table('eventlog')
                    ->where('device_id', $device->device_id)
                    ->where('datetime', '>=', $sinceDb);
                if ($untilDb !== null) {
                    $evLogsQ->where('datetime', '<=', $untilDb);
                }
                $evLogs = $evLogsQ
                    ->orderByDesc('datetime')
                    ->limit(80)
                    ->select(['datetime', 'type', 'severity', 'message'])
                    ->get();

                foreach ($evLogs as $ev) {
                    $ts = strtotime((string) $ev->datetime) ?: 0;
                    $type = (string) ($ev->type ?? 'system');
                    $evSev = (int) ($ev->severity ?? 1);
                    $sev = match ($evSev) {
                        5 => 'danger',
                        4 => 'warning',
                        default => 'info',
                    };
                    $srcLabel = match (strtolower($type)) {
                        'oxidized' => 'Oxidized',
                        'interface' => 'LibreNMS Interface',
                        'reboot' => 'LibreNMS Reboot',
                        default => 'LibreNMS Eventlog',
                    };
                    $timeline[] = [
                        'ts' => $ts,
                        'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $ts),
                        'source_type' => 'eventlog',
                        'source_label' => $srcLabel,
                        'severity' => $sev,
                        'title' => ucfirst($type),
                        'badge' => $type,
                        'interface' => EventNormalizer::extractInterface((string) ($ev->message ?? '')),
                        'message' => (string) ($ev->message ?? ''),
                    ];
                    $counts['eventlog']++;
                }
            } catch (Throwable) {
                // Ignore if eventlog table unavailable
            }
        }

        // Correlate subsequent LibreNMS alerts within +30m of any configuration change event.
        $alertTimestamps = [];
        foreach ($timeline as $ev) {
            if (($ev['source_type'] ?? '') === 'alert' && ($ev['severity'] ?? '') === 'danger') {
                $alertTimestamps[] = (int) $ev['ts'];
            }
        }
        foreach ($timeline as &$ev) {
            if (($ev['badge'] ?? '') === 'system.config.changed') {
                $cfgTs = (int) $ev['ts'];
                $followed = 0;
                foreach ($alertTimestamps as $aTs) {
                    if ($aTs >= $cfgTs && $aTs <= ($cfgTs + 1800)) {
                        $followed++;
                    }
                }
                $ev['alerts_after'] = $followed;
            }
        }
        unset($ev);

        usort($timeline, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);

        return [
            'ok' => true,
            'error' => $error,
            'events' => array_slice($timeline, 0, 150),
            'counts' => $counts,
            'graylog_truncated' => $graylogTruncated,
        ];
    }
}
