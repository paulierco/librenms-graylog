<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;
use Throwable;

/**
 * Idempotent Graylog Event -> LibreNMS Eventlog ingestion service.
 *
 * Powers both scheduled ingestion (`php artisan graylog:ingest-events`) and the
 * authenticated webhook receiver (`POST /plugin/graylog/webhook/events`), deduplicating
 * strictly by Graylog event ID so the same event never creates duplicate entries.
 */
final class EventIngestionService
{
    public const DEDUP_TTL_SECONDS = 604800; // 7 days
    public const LOCK_TIMEOUT_SECONDS = 5.0;

    public function __construct(
        private readonly ?GraylogClient $client = null
    ) {
    }

    public static function defaultLockPath(?string $dedupPath = null): string
    {
        return ($dedupPath ?? self::defaultDedupPath()).'.lock';
    }

    public static function defaultDedupPath(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/graylog-plugin/ingested-events.json');
            } catch (Throwable) {
                // Fall through
            }
        }

        return sys_get_temp_dir().'/librenms-graylog-ingested-events.json';
    }

    /**
     * Check whether a Graylog event ID has already been ingested.
     *
     * @param array<string, int> $seen
     */
    public static function isDuplicate(string $eventId, array $seen): bool
    {
        return $eventId !== '' && isset($seen[$eventId]);
    }

    /**
     * Load deduplication map (`event_id => unix_timestamp`), pruning expired entries.
     *
     * @return array<string, int>
     */
    public static function loadDedupMap(?string $path = null, ?int $now = null): array
    {
        $file = $path ?? self::defaultDedupPath();
        if (! is_file($file) || ! is_readable($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $cutoff = ($now ?? time()) - self::DEDUP_TTL_SECONDS;
        $pruned = [];
        foreach ($decoded as $id => $ts) {
            $idStr = (string) $id;
            if ($idStr !== '' && is_numeric($ts) && (int) $ts >= $cutoff) {
                $pruned[$idStr] = (int) $ts;
            }
        }

        return $pruned;
    }

    /**
     * Atomically persist deduplication map.
     *
     * @param array<string, int> $seen
     */
    public static function saveDedupMap(array $seen, ?string $path = null): bool
    {
        $file = $path ?? self::defaultDedupPath();
        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }
        $json = json_encode(array_slice($seen, -10000, null, true), JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            return false;
        }
        $tmp = $file.'.tmp.'.getmypid().'.'.bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }

        if (! @rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * Map Graylog EventDefinition priority (0..4+) to LibreNMS Severity and display label.
     * Verified against Graylog `EventDefinitionPriorityEnum.ts`:
     * 0=Info, 1=Low, 2=Medium, 3=High, 4=Critical.
     *
     * @return array{severity: Severity|int, label: string}
     */
    public static function mapPriority(int $priority): array
    {
        return match (true) {
            $priority === 4 => ['severity' => class_exists(Severity::class) ? Severity::Error : 5, 'label' => 'Critical'],
            $priority === 3 => ['severity' => class_exists(Severity::class) ? Severity::Error : 5, 'label' => 'High'],
            $priority > 4 => ['severity' => class_exists(Severity::class) ? Severity::Error : 5, 'label' => 'Priority '.$priority],
            $priority === 2 => ['severity' => class_exists(Severity::class) ? Severity::Warning : 4, 'label' => 'Medium'],
            $priority === 1 => ['severity' => class_exists(Severity::class) ? Severity::Notice : 3, 'label' => 'Low'],
            default => ['severity' => class_exists(Severity::class) ? Severity::Info : 2, 'label' => 'Info'],
        };
    }

    /**
     * Extract device-matching hints from a Graylog event/alert or webhook payload.
     *
     * NEVER uses `event.source` (which in Graylog's `EventProcessorEventFactory` is
     * the hostname of the Graylog server node, never the network device).
     *
     * Priority order:
     * 1. `librenms_device_id` in `fields` or `group_by_fields`
     * 2. Configured source field (default `source`) in `group_by_fields`, then `fields`
     * 3. `source` in `group_by_fields`, then `fields`
     * 4. Webhook `backlog[]` sources, only if every backlog message has the same source
     * 5. Otherwise: no device hint (`device_id => null, source => ''`)
     *
     * @param array<string, mixed> $payload
     * @return array{device_id: int|null, source: string, source_origin: string}
     */
    public static function extractEventDeviceHints(array $payload, string $configuredSourceField = 'source'): array
    {
        $ev = is_array($payload['event'] ?? null) ? $payload['event'] : $payload;
        $fields = is_array($ev['fields'] ?? null) ? $ev['fields'] : [];
        $groupBy = is_array($ev['group_by_fields'] ?? null) ? $ev['group_by_fields'] : [];

        $rawDevId = $fields['librenms_device_id'] ?? $groupBy['librenms_device_id'] ?? $ev['librenms_device_id'] ?? null;
        $deviceId = is_numeric($rawDevId) && (int) $rawDevId > 0 ? (int) $rawDevId : null;

        $srcField = trim($configuredSourceField) !== '' ? trim($configuredSourceField) : 'source';
        $source = '';
        $origin = 'none';

        if ($srcField !== 'source') {
            $cand = self::scalarString($groupBy[$srcField] ?? null);
            if ($cand !== '') {
                $source = $cand;
                $origin = 'group_by_fields.'.$srcField;
            } else {
                $cand = self::scalarString($fields[$srcField] ?? null);
                if ($cand !== '') {
                    $source = $cand;
                    $origin = 'fields.'.$srcField;
                }
            }
        }

        if ($source === '') {
            $cand = self::scalarString($groupBy['source'] ?? null);
            if ($cand !== '') {
                $source = $cand;
                $origin = 'group_by_fields.source';
            } else {
                $cand = self::scalarString($fields['source'] ?? null);
                if ($cand !== '') {
                    $source = $cand;
                    $origin = 'fields.source';
                }
            }
        }

        if ($source === '' && is_array($payload['backlog'] ?? null) && $payload['backlog'] !== []) {
            $backlogSources = [];
            $allHaveSource = true;
            foreach ($payload['backlog'] as $item) {
                if (! is_array($item)) {
                    $allHaveSource = false;
                    break;
                }
                $bSrc = self::scalarString($item['source'] ?? ($item['message']['source'] ?? null));
                if ($bSrc === '') {
                    $allHaveSource = false;
                    break;
                }
                $lk = strtolower($bSrc);
                if (! isset($backlogSources[$lk])) {
                    $backlogSources[$lk] = $bSrc;
                }
            }
            if ($allHaveSource && count($backlogSources) === 1) {
                $source = (string) reset($backlogSources);
                $origin = 'backlog';
            }
        }

        return [
            'device_id' => $deviceId,
            'source' => $source,
            'source_origin' => $origin,
        ];
    }

    /**
     * Resolve a Graylog event/alert payload to an unambiguous LibreNMS Device.
     *
     * Shared by both EventIngestionService and FleetAuditService (restricted overview).
     * Shared/ambiguous names are never present in the lookup map and therefore return null.
     *
     * @param array<string, mixed> $payload
     * @param array<string, Device> $sourceLookup Lowercase unambiguous candidate => Device
     * @param array<int, Device>|null $devicesById Optional allowlist of device_id => Device
     */
    public static function resolveEventDeviceFromMap(
        array $payload,
        array $sourceLookup,
        ?string $configuredSourceField = null,
        ?array $devicesById = null
    ): ?Device {
        $srcField = $configuredSourceField ?? (class_exists(SettingsStore::class) ? (string) SettingsStore::get('source_field', 'source') : 'source');
        $hints = self::extractEventDeviceHints($payload, $srcField);

        if ($hints['device_id'] !== null && $hints['device_id'] > 0) {
            if ($devicesById !== null) {
                return $devicesById[$hints['device_id']] ?? null;
            }
            if (class_exists(Device::class)) {
                return Device::query()->where('device_id', $hints['device_id'])->first();
            }

            return null;
        }

        $key = strtolower(trim($hints['source']));
        if ($key === '') {
            return null;
        }

        return $sourceLookup[$key] ?? null;
    }

    private static function scalarString(mixed $val): string
    {
        if (is_string($val) || is_int($val) || is_float($val)) {
            return trim((string) $val);
        }

        return '';
    }

    /**
     * Extract normalized fields from either a Graylog HTTP Notification webhook payload
     * or a `/api/events/search` event record.
     *
     * @param array<string, mixed> $payload
     * @return array{event_id: string, source: string, source_origin: string, message: string, title: string, priority: int, priority_label: string, device_id: int|null}
     */
    public static function normalizeWebhookEvent(array $payload, ?string $configuredSourceField = null): array
    {
        $ev = is_array($payload['event'] ?? null) ? $payload['event'] : $payload;
        $srcField = $configuredSourceField ?? (class_exists(SettingsStore::class) ? (string) SettingsStore::get('source_field', 'source') : 'source');
        $hints = self::extractEventDeviceHints($payload, $srcField);

        $eventId = trim((string) ($ev['id'] ?? $payload['event_id'] ?? ''));
        $source = $hints['source'];
        $title = trim((string) ($payload['event_definition_title'] ?? $ev['event_definition_title'] ?? 'Graylog Event'));
        $message = trim((string) ($ev['message'] ?? $payload['message'] ?? $title));
        $priority = (int) ($ev['priority'] ?? 2);
        $prioMeta = self::mapPriority($priority);

        if ($eventId === '' && ($source !== '' || $message !== '')) {
            $eventId = 'hash_'.substr(sha1($source.'|'.$message.'|'.(string) ($ev['timestamp'] ?? '')), 0, 16);
        }

        return [
            'event_id' => $eventId,
            'source' => $source,
            'source_origin' => $hints['source_origin'],
            'message' => $message,
            'title' => $title,
            'priority' => $priority,
            'priority_label' => $prioMeta['label'],
            'device_id' => $hints['device_id'],
        ];
    }

    /**
     * Ingest a single Graylog event into LibreNMS Eventlog idempotently.
     *
     * Holds one exclusive file lock (`flock`) across loading seen IDs, duplicate
     * detection, Eventlog insertion, and saving seen IDs so concurrent webhook
     * and cron runs cannot overwrite each other or create duplicate entries.
     *
     * @param array<string, mixed> $payload
     * @param array<string, Device>|null $sourceLookup Optional precomputed lowercase source => Device map
     * @return array{ok: bool, status: string, event_id: string, device_id: int|null}
     */
    public function ingestSingleEvent(
        array $payload,
        ?array $sourceLookup = null,
        ?string $dedupPath = null,
        float $lockTimeoutSeconds = self::LOCK_TIMEOUT_SECONDS
    ): array {
        $norm = self::normalizeWebhookEvent($payload);
        if ($norm['event_id'] === '') {
            return ['ok' => false, 'status' => 'invalid_payload', 'event_id' => '', 'device_id' => null];
        }

        $lock = self::acquireFileLock(self::defaultLockPath($dedupPath), $lockTimeoutSeconds);
        if ($lock['handle'] === null) {
            return [
                'ok' => false,
                'status' => $lock['status'],
                'event_id' => $norm['event_id'],
                'device_id' => $norm['device_id'],
            ];
        }
        $lockHandle = $lock['handle'];

        try {
            $seen = self::loadDedupMap($dedupPath);
            if (self::isDuplicate($norm['event_id'], $seen)) {
                return ['ok' => true, 'status' => 'duplicate_skipped', 'event_id' => $norm['event_id'], 'device_id' => $norm['device_id']];
            }

            $device = $this->resolveDevice($norm['device_id'], $norm['source'], $sourceLookup);
            $deviceId = $device !== null ? (int) $device->device_id : null;

            if (class_exists(Eventlog::class)) {
                try {
                    $prioMeta = self::mapPriority($norm['priority']);
                    $displaySource = $device !== null ? (string) $device->hostname : 'Graylog';
                    $logMsg = sprintf(
                        '[Graylog %s] [%s] %s (%s)',
                        $norm['event_id'],
                        $prioMeta['label'],
                        $norm['message'],
                        $displaySource
                    );
                    Eventlog::log($logMsg, $device ?? $deviceId, 'graylog', $prioMeta['severity']);
                } catch (Throwable $e) {
                    self::logWriteError($norm['event_id'], $e);

                    return [
                        'ok' => false,
                        'status' => 'write_failed',
                        'event_id' => $norm['event_id'],
                        'device_id' => $deviceId,
                    ];
                }
            }

            $seen[$norm['event_id']] = time();
            self::saveDedupMap($seen, $dedupPath);

            return ['ok' => true, 'status' => 'ingested', 'event_id' => $norm['event_id'], 'device_id' => $deviceId];
        } finally {
            self::releaseFileLock($lockHandle);
        }
    }

    /**
     * Pull recent Graylog Events/Alerts and ingest new ones into LibreNMS Eventlog.
     *
     * @return array{ok: bool, ingested: int, duplicates: int, failed: int, total: int, error: string|null}
     */
    public function ingestRecentFromGraylog(
        int $rangeSeconds = 900,
        int $limit = 50,
        ?string $dedupPath = null,
        float $lockTimeoutSeconds = self::LOCK_TIMEOUT_SECONDS
    ): array {
        $client = $this->client ?? new GraylogClient();
        if (! $client->isConfigured()) {
            return ['ok' => false, 'ingested' => 0, 'duplicates' => 0, 'failed' => 0, 'total' => 0, 'error' => 'Graylog 7 plugin is not configured.'];
        }

        $res = $client->searchEvents(max(60, min(86400, $rangeSeconds)), max(1, min(100, $limit)));
        if (! empty($res['error'])) {
            return ['ok' => false, 'ingested' => 0, 'duplicates' => 0, 'failed' => 0, 'total' => 0, 'error' => $res['error']];
        }

        $sourceLookup = $this->buildSourceLookup();
        $ingested = 0;
        $duplicates = 0;
        $failed = 0;
        $events = array_values(array_filter($res['events'] ?? [], static fn (mixed $e): bool => is_array($e)));
        $total = count($events);

        foreach ($events as $idx => $evWrap) {
            $r = $this->ingestSingleEvent($evWrap, $sourceLookup, $dedupPath, $lockTimeoutSeconds);
            if ($r['status'] === 'ingested') {
                $ingested++;
            } elseif ($r['status'] === 'duplicate_skipped') {
                $duplicates++;
            } elseif ($r['status'] === 'busy' || $r['status'] === 'lock_unavailable') {
                $failed += ($total - $idx);
                break;
            } else {
                $failed++;
            }
        }

        $ok = $failed === 0;
        $error = $failed > 0
            ? sprintf('%d of %d Graylog event(s) failed to ingest into LibreNMS Eventlog.', $failed, $total)
            : null;

        return [
            'ok' => $ok,
            'ingested' => $ingested,
            'duplicates' => $duplicates,
            'failed' => $failed,
            'total' => $total,
            'error' => $error,
        ];
    }

    /**
     * Acquire an exclusive advisory file lock, polling until $timeoutSeconds elapses.
     *
     * Falls back to opening an existing lock file read-only (`r`) when `c+` fails
     * (e.g. 0644 file owned by another user), since Linux `flock(LOCK_EX)` works on
     * read-only descriptors.
     *
     * @return array{handle: resource|null, status: 'acquired'|'busy'|'lock_unavailable'}
     */
    private static function acquireFileLock(string $lockPath, float $timeoutSeconds): array
    {
        $dir = dirname($lockPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            self::logLockError($lockPath, 'Unable to create lock directory.');

            return ['handle' => null, 'status' => 'lock_unavailable'];
        }

        $existedBefore = is_file($lockPath);
        $fp = @fopen($lockPath, 'c+');
        if (is_resource($fp)) {
            if (! $existedBefore) {
                @chmod($lockPath, 0664);
            }
        } elseif (is_file($lockPath)) {
            $fp = @fopen($lockPath, 'r');
        }

        if (! is_resource($fp)) {
            self::logLockError($lockPath, 'Unable to open lock file.');

            return ['handle' => null, 'status' => 'lock_unavailable'];
        }

        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (true) {
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                return ['handle' => $fp, 'status' => 'acquired'];
            }
            if (microtime(true) >= $deadline) {
                @fclose($fp);

                return ['handle' => null, 'status' => 'busy'];
            }
            usleep(20000);
        }
    }

    /**
     * @param resource $fp
     */
    private static function releaseFileLock($fp): void
    {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }

    private static function logLockError(string $lockPath, string $reason): void
    {
        if (! class_exists(Log::class)) {
            return;
        }

        try {
            Log::error(sprintf('Graylog event ingestion lock unavailable (%s): %s', $lockPath, $reason), [
                'lock_path' => $lockPath,
            ]);
        } catch (Throwable) {
            // Never mask lock_unavailable if logging subsystem is unavailable
        }
    }

    private static function logWriteError(string $eventId, Throwable $e): void
    {
        if (! class_exists(Log::class)) {
            return;
        }

        try {
            $rawMsg = $e->getMessage();
            $safeMsg = class_exists(AiEvidenceService::class)
                ? AiEvidenceService::redactSensitiveText($rawMsg)
                : $rawMsg;
            Log::error('Graylog event ingestion failed to write LibreNMS Eventlog entry', [
                'event_id' => $eventId,
                'exception' => $e::class,
                'message' => $safeMsg,
            ]);
        } catch (Throwable) {
            // Never mask write_failed if logging subsystem is unavailable
        }
    }

    /**
     * Build a lowercase unambiguous candidate => Device lookup map across devices.
     * Relies on `DeviceMatcher::matchDevicesBulk()` so shared/ambiguous names and IPs
     * are excluded for all colliding devices.
     *
     * @param array<int, Device> $devices
     * @param array<string, mixed> $deviceMap
     * @return array<string, Device>
     */
    public static function buildSourceLookupForDevices(array $devices, array $deviceMap, bool $matchAny): array
    {
        if ($devices === []) {
            return [];
        }
        $matches = DeviceMatcher::matchDevicesBulk($devices, $deviceMap, $matchAny);
        $lookup = [];
        foreach ($devices as $dev) {
            foreach ($matches[(int) $dev->device_id]['candidates'] ?? [] as $cand) {
                $k = strtolower($cand);
                if (! isset($lookup[$k])) {
                    $lookup[$k] = $dev;
                }
            }
        }

        return $lookup;
    }

    /**
     * @return array<string, Device>
     */
    private function buildSourceLookup(): array
    {
        if (! class_exists(Device::class)) {
            return [];
        }

        $settings = SettingsStore::all();
        $deviceMap = DeviceMatcher::parseDeviceMap((string) ($settings['device_map'] ?? '{}'));
        $matchAny = (bool) ($settings['match_any_address'] ?? false);

        $devices = Device::query()
            ->where('disabled', 0)
            ->select(['device_id', 'hostname', 'sysName', 'ip'])
            ->get()
            ->all();

        return self::buildSourceLookupForDevices($devices, $deviceMap, $matchAny);
    }

    /**
     * @param array<string, Device>|null $sourceLookup
     */
    private function resolveDevice(?int $deviceId, string $source, ?array $sourceLookup): ?Device
    {
        if (! class_exists(Device::class)) {
            return null;
        }
        if ($deviceId !== null && $deviceId > 0) {
            return Device::query()->where('device_id', $deviceId)->first();
        }
        $key = strtolower(trim($source));
        if ($key === '') {
            return null;
        }
        $map = $sourceLookup ?? $this->buildSourceLookup();

        return $map[$key] ?? null;
    }
}
