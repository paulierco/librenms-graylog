<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;
use Throwable;

/**
 * Adaptive per-device Graylog log-silence detector.
 *
 * Runs at the end of `graylog:sync-inventory` using the source counts already
 * collected (zero extra Graylog queries). The core decision function
 * {@see self::evaluate()} is pure so it can be unit-tested without LibreNMS
 * or Graylog using a controlled clock.
 */
final class LogSilenceMonitor
{
    public const STATE_VERSION = 2;
    public const LEARNING_MIN_SECONDS = 259200; // 3 days
    public const LEARNING_MIN_ACTIVE_RUNS = 10;
    public const GAP_RETENTION_SECONDS = 2592000; // 30 days
    public const GAP_MAX_STORED = 5;
    public const MAX_LIMIT_SECONDS = 604800; // 7 days
    public const DEFAULT_MIN_HOURS = 2;
    public const FLOOD_MIN_DEVICES = 5;
    public const FLOOD_MIN_RATIO = 0.30;

    public static function defaultStatePath(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/graylog-plugin/log-silence.json');
            } catch (Throwable) {
                // Fall back below
            }
        }

        return sys_get_temp_dir().'/librenms-graylog-log-silence.json';
    }

    public static function isEnabled(): bool
    {
        return (bool) SettingsStore::cfg('graylog_plugin.silence_events', false);
    }

    public static function minHours(): int
    {
        return max(1, (int) SettingsStore::cfg('graylog_plugin.silence_min_hours', self::DEFAULT_MIN_HOURS));
    }

    /**
     * Stable hash of a device's match candidates so candidate changes restart learning for that device.
     *
     * @param array<int, string> $candidates
     */
    public static function candidatesHash(array $candidates): string
    {
        $norm = [];
        foreach ($candidates as $c) {
            $clean = strtolower(trim($c));
            if ($clean !== '') {
                $norm[$clean] = true;
            }
        }
        $keys = array_keys($norm);
        sort($keys, SORT_STRING);

        return hash('sha256', (string) json_encode($keys, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Stable fingerprint of sync settings so changing any of them restarts learning for all devices.
     *
     * @param array<int, string> $defaultStreams
     */
    public static function configFingerprint(
        string $graylogUrl,
        string $sourceField,
        array $defaultStreams,
        bool $matchAnyAddress,
        int $rangeSeconds
    ): string {
        $streams = array_values(array_unique(array_filter(array_map(
            static fn (string $s): string => trim($s),
            $defaultStreams
        ), static fn (string $s): bool => $s !== '')));
        sort($streams, SORT_STRING);

        return hash('sha256', (string) json_encode([
            'url' => rtrim(trim($graylogUrl), '/'),
            'source_field' => trim($sourceField),
            'default_streams' => $streams,
            'match_any_address' => $matchAnyAddress,
            'range' => $rangeSeconds,
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * Load persisted silence-monitor state, returning [] if missing or unreadable.
     *
     * @return array<string, mixed>
     */
    public static function loadState(?string $path = null): array
    {
        $file = $path ?? self::defaultStatePath();
        if (! is_file($file) || ! is_readable($file)) {
            return [];
        }

        $raw = @file_get_contents($file);
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Atomically persist silence-monitor state (temp file + rename).
     *
     * @param array<string, mixed> $state
     */
    public static function saveState(array $state, ?string $path = null): bool
    {
        $file = $path ?? self::defaultStatePath();
        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        $json = json_encode($state, JSON_UNESCAPED_SLASHES);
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
     * Pure decision engine: given previous state, current device observations,
     * current unix timestamp, and sync context, compute the next state (with any
     * new transitions marked pending) and the list of events to emit.
     *
     * @param array<string, mixed> $prevState
     * @param array<int, array{
     *     device_id: int,
     *     active: bool,
     *     eligible: bool,
     *     candidates_hash: string,
     *     disabled?: bool,
     *     hostname?: string
     * }> $observations
     * @param array{
     *     config_fingerprint?: string,
     *     range_seconds?: int,
     *     min_hours?: int
     * } $context
     * @return array{
     *     state: array<string, mixed>,
     *     events: array<int, array{kind: string, device_id: int|null, severity: string, message: string}>,
     *     stats: array{tracked: int, learning: int, silent: int, not_monitored: int, flood_active: bool}
     * }
     */
    public static function evaluate(array $prevState, array $observations, int $now, array $context = []): array
    {
        $configFp = (string) ($context['config_fingerprint'] ?? '');
        $rangeSeconds = max(60, (int) ($context['range_seconds'] ?? 3600));
        $minHours = max(1, (int) ($context['min_hours'] ?? self::DEFAULT_MIN_HOURS));

        $prevFp = isset($prevState['config_fingerprint']) && is_string($prevState['config_fingerprint'])
            ? $prevState['config_fingerprint']
            : '';
        $configChanged = $prevFp !== '' && $configFp !== '' && $prevFp !== $configFp;
        $versionMismatch = $prevState !== [] && (int) ($prevState['version'] ?? 0) !== self::STATE_VERSION;

        if ($configChanged || $versionMismatch || $prevState === []) {
            $prevDevices = [];
            $prevLastSyncAt = null;
            $prevFloodActive = false;
            $prevFloodPending = null;
        } else {
            $prevDevices = is_array($prevState['devices'] ?? null) ? $prevState['devices'] : [];
            $prevLastSyncAt = isset($prevState['last_sync_at']) && is_numeric($prevState['last_sync_at'])
                ? (int) $prevState['last_sync_at']
                : null;
            $prevFloodActive = ! empty($prevState['flood_active']);
            $prevFloodPending = is_array($prevState['flood_pending'] ?? null) ? $prevState['flood_pending'] : null;
        }

        // Only time covered by the sync window counts toward quiet time.
        $wallDelta = $prevLastSyncAt !== null ? max(0, $now - $prevLastSyncAt) : 0;
        $coveredDelta = $prevLastSyncAt !== null ? min($wallDelta, $rangeSeconds) : 0;

        $nextDevices = [];
        $healthyCount = 0;
        $unusuallyQuietCount = 0;
        $trackedCount = 0;
        $learningCount = 0;
        $notMonitoredCount = 0;

        /** @var array<int, array{message: string, silent_since: int}> $wouldBecomeSilent */
        $wouldBecomeSilent = [];
        /** @var array<int, string> $pendingRecoveries */
        $pendingRecoveries = [];

        foreach ($observations as $obs) {
            $devId = (int) ($obs['device_id'] ?? 0);
            if ($devId <= 0) {
                continue;
            }
            $devKey = (string) $devId;
            $active = ! empty($obs['active']);
            $eligible = ! empty($obs['eligible']) && empty($obs['disabled']);
            $candHash = (string) ($obs['candidates_hash'] ?? '');

            $prev = is_array($prevDevices[$devKey] ?? null) ? $prevDevices[$devKey] : null;
            // Restart learning for a device if its match candidates changed.
            if ($prev !== null && (string) ($prev['candidates_hash'] ?? '') !== $candHash) {
                $prev = null;
            }

            $rec = [
                'first_seen' => $prev !== null && is_numeric($prev['first_seen'] ?? null) ? (int) $prev['first_seen'] : $now,
                'last_active' => $prev !== null && is_numeric($prev['last_active'] ?? null) ? (int) $prev['last_active'] : null,
                'active_runs' => $prev !== null && is_numeric($prev['active_runs'] ?? null) ? (int) $prev['active_runs'] : 0,
                'quiet_seconds' => $prev !== null && is_numeric($prev['quiet_seconds'] ?? null) ? (int) $prev['quiet_seconds'] : 0,
                'was_ineligible' => $prev !== null && ! empty($prev['was_ineligible']),
                'recent_gaps' => self::pruneGaps(is_array($prev['recent_gaps'] ?? null) ? $prev['recent_gaps'] : [], $now),
                'silent' => $prev !== null && ! empty($prev['silent']),
                'silent_since' => $prev !== null && is_numeric($prev['silent_since'] ?? null) ? (int) $prev['silent_since'] : null,
                'candidates_hash' => $candHash,
                'pending' => is_array($prev['pending'] ?? null) ? $prev['pending'] : null,
            ];

            if (! $eligible) {
                // Down, ignored, disabled, ambiguous, unmapped, or non-primary server:
                // never report and do not count this interval as quiet time.
                $notMonitoredCount++;
                $rec['was_ineligible'] = true;
                if (is_array($rec['pending']) && (($rec['pending']['type'] ?? '') === 'silent')) {
                    $rec['pending'] = null;
                }
                $nextDevices[$devKey] = $rec;
                continue;
            }

            $trackedCount++;
            $wasIneligible = (bool) $rec['was_ineligible'];
            $rec['was_ineligible'] = false;

            if ($active) {
                if ($rec['last_active'] !== null && $rec['quiet_seconds'] > 0) {
                    $gapRecorded = (int) $rec['quiet_seconds'] + ($wasIneligible ? 0 : $coveredDelta);
                    // Do not pollute recent_gaps with a flood quiet period unless already silent before the flood.
                    if (! $prevFloodActive || $rec['silent']) {
                        $rec['recent_gaps'] = self::recordGap($rec['recent_gaps'], $gapRecorded, $now);
                    }
                }

                if ($rec['silent']) {
                    if (is_array($rec['pending']) && (($rec['pending']['type'] ?? '') === 'recovered') && ! empty($rec['pending']['message'])) {
                        $recMsg = (string) $rec['pending']['message'];
                    } else {
                        // Use real wall-clock time since last_active in user-facing recovery message.
                        $wallRecoverySeconds = $rec['last_active'] !== null
                            ? max(0, $now - (int) $rec['last_active'])
                            : ($rec['silent_since'] !== null ? max(0, $now - (int) $rec['silent_since']) : 3600);
                        $recMsg = 'Sending logs to Graylog again after '.self::formatHours($wallRecoverySeconds).'.';
                        $rec['pending'] = [
                            'type' => 'recovered',
                            'message' => $recMsg,
                        ];
                    }
                    $pendingRecoveries[$devId] = $recMsg;
                } elseif (is_array($rec['pending']) && (($rec['pending']['type'] ?? '') === 'silent')) {
                    // Logs returned before a pending silent event was written: drop stale pending alert.
                    $rec['pending'] = null;
                }

                $rec['last_active'] = $now;
                $rec['active_runs'] = (int) $rec['active_runs'] + 1;
                $rec['quiet_seconds'] = 0;
            } else {
                if ($rec['last_active'] !== null && $prev !== null && ! $wasIneligible) {
                    $rec['quiet_seconds'] = (int) $rec['quiet_seconds'] + $coveredDelta;
                }
                if ($rec['silent'] && is_array($rec['pending']) && (($rec['pending']['type'] ?? '') === 'recovered') && ! empty($rec['pending']['message'])) {
                    $pendingRecoveries[$devId] = (string) $rec['pending']['message'];
                }
            }

            $isLearned = $rec['last_active'] !== null
                && ($now - (int) $rec['first_seen']) >= self::LEARNING_MIN_SECONDS
                && (int) $rec['active_runs'] >= self::LEARNING_MIN_ACTIVE_RUNS;

            if (! $isLearned) {
                $learningCount++;
            } elseif (! $rec['silent']) {
                // Healthy = learned, eligible device that is not already marked silent.
                $healthyCount++;

                if (! $active) {
                    $secondLongest = self::secondLongestGapSeconds($rec['recent_gaps'], $now);
                    if ((int) $rec['quiet_seconds'] > 0 && (int) $rec['quiet_seconds'] > $secondLongest) {
                        $unusuallyQuietCount++;
                    }

                    $limitSeconds = self::computeLimitSeconds($rec['recent_gaps'], $now, $minHours);
                    $hasPendingSilent = is_array($rec['pending']) && (($rec['pending']['type'] ?? '') === 'silent');
                    if ((int) $rec['quiet_seconds'] > $limitSeconds || $hasPendingSilent) {
                        // Use real wall-clock time since last_active in user-facing silent message.
                        $wallElapsed = max(0, $now - (int) $rec['last_active']);
                        $msg = ($hasPendingSilent && ! empty($rec['pending']['message']))
                            ? (string) $rec['pending']['message']
                            : 'Stopped sending logs to Graylog. Last logs seen '.self::formatHours($wallElapsed).' ago.';
                        $silentSince = ($hasPendingSilent && is_numeric($rec['pending']['silent_since'] ?? null))
                            ? (int) $rec['pending']['silent_since']
                            : $now;
                        $wouldBecomeSilent[$devId] = [
                            'message' => $msg,
                            'silent_since' => $silentSince,
                        ];
                    }
                }
            }

            $nextDevices[$devKey] = $rec;
        }

        $events = [];
        foreach ($pendingRecoveries as $devId => $msg) {
            $events[] = [
                'kind' => 'recovered',
                'device_id' => $devId,
                'severity' => 'ok',
                'message' => $msg,
            ];
        }

        $floodRatioMet = $unusuallyQuietCount >= self::FLOOD_MIN_DEVICES
            && $healthyCount > 0
            && ($unusuallyQuietCount / $healthyCount) >= self::FLOOD_MIN_RATIO;

        $floodStarts = ! $prevFloodActive && $wouldBecomeSilent !== [] && $floodRatioMet;
        $floodContinues = $prevFloodActive && $floodRatioMet;
        $floodEnded = $prevFloodActive && ! $floodRatioMet;

        $nextFloodActive = false;
        $nextFloodPending = null;

        if ($floodStarts || $floodContinues) {
            // During a flood, write no individual "silent" events and clear any pending silent markers.
            foreach ($wouldBecomeSilent as $devId => $_info) {
                $devKey = (string) $devId;
                if (isset($nextDevices[$devKey]['pending']) && (($nextDevices[$devKey]['pending']['type'] ?? '') === 'silent')) {
                    $nextDevices[$devKey]['pending'] = null;
                }
            }

            $nextFloodActive = true;
            if ($floodStarts) {
                $floodMsg = sprintf(
                    'Graylog: %d devices stopped sending logs at the same time. Check the Graylog input.',
                    $unusuallyQuietCount
                );
                $nextFloodPending = ['count' => $unusuallyQuietCount, 'message' => $floodMsg];
                $events[] = [
                    'kind' => 'flood',
                    'device_id' => null,
                    'severity' => 'warning',
                    'message' => $floodMsg,
                ];
            } elseif ($prevFloodPending !== null) {
                $floodMsg = (string) ($prevFloodPending['message'] ?? sprintf(
                    'Graylog: %d devices stopped sending logs at the same time. Check the Graylog input.',
                    $unusuallyQuietCount
                ));
                $nextFloodPending = $prevFloodPending;
                $events[] = [
                    'kind' => 'flood',
                    'device_id' => null,
                    'severity' => 'warning',
                    'message' => $floodMsg,
                ];
            }
        } elseif ($floodEnded) {
            // In the run where a flood ends, reset quiet_seconds and clear pending silent changes
            // for all non-silent devices; write no individual silent events in this run.
            foreach ($nextDevices as $devKey => $rec) {
                if (empty($rec['silent'])) {
                    $nextDevices[$devKey]['quiet_seconds'] = 0;
                    if (is_array($rec['pending'] ?? null) && (($rec['pending']['type'] ?? '') === 'silent')) {
                        $nextDevices[$devKey]['pending'] = null;
                    }
                }
            }
        } else {
            foreach ($wouldBecomeSilent as $devId => $info) {
                $devKey = (string) $devId;
                $nextDevices[$devKey]['pending'] = [
                    'type' => 'silent',
                    'message' => $info['message'],
                    'silent_since' => $info['silent_since'],
                ];
                $events[] = [
                    'kind' => 'silent',
                    'device_id' => $devId,
                    'severity' => 'warning',
                    'message' => $info['message'],
                ];
            }
        }

        $silentCount = self::countSilentDevices($nextDevices);

        return [
            'state' => [
                'version' => self::STATE_VERSION,
                'config_fingerprint' => $configFp,
                'range_seconds' => $rangeSeconds,
                'last_sync_at' => $now,
                'flood_active' => $nextFloodActive,
                'flood_pending' => $nextFloodPending,
                'devices' => $nextDevices,
            ],
            'events' => $events,
            'stats' => [
                'tracked' => $trackedCount,
                'learning' => $learningCount,
                'silent' => $silentCount,
                'not_monitored' => $notMonitoredCount,
                'flood_active' => $nextFloodActive,
            ],
        ];
    }

    /**
     * Mark a single emitted event as written in the state array.
     *
     * @param array<string, mixed> $state
     * @param array{kind: string, device_id: int|null, severity: string, message: string} $event
     * @return array<string, mixed>
     */
    public static function markEventWritten(array $state, array $event): array
    {
        $kind = (string) ($event['kind'] ?? '');
        if ($kind === 'flood') {
            $state['flood_active'] = true;
            $state['flood_pending'] = null;

            return $state;
        }

        $devId = $event['device_id'] ?? null;
        if ($devId === null) {
            return $state;
        }
        $devKey = (string) $devId;
        if (! isset($state['devices'][$devKey]) || ! is_array($state['devices'][$devKey])) {
            return $state;
        }

        if ($kind === 'silent') {
            $pendingSince = $state['devices'][$devKey]['pending']['silent_since'] ?? ($state['last_sync_at'] ?? time());
            $state['devices'][$devKey]['silent'] = true;
            $state['devices'][$devKey]['silent_since'] = (int) $pendingSince;
            $state['devices'][$devKey]['pending'] = null;
        } elseif ($kind === 'recovered') {
            $state['devices'][$devKey]['silent'] = false;
            $state['devices'][$devKey]['silent_since'] = null;
            $state['devices'][$devKey]['pending'] = null;
        }

        return $state;
    }

    /**
     * Execute the full safe-order silence check:
     *  1. Evaluate new observations -> state with pending changes + events.
     *  2. Persist state first; if saving fails, write NO events.
     *  3. Write each event and mark done + persist only after each successful write.
     *
     * @param array<int, array{
     *     device_id: int,
     *     active: bool,
     *     eligible: bool,
     *     candidates_hash: string,
     *     disabled?: bool,
     *     hostname?: string
     * }> $observations
     * @param array{
     *     config_fingerprint?: string,
     *     range_seconds?: int,
     *     min_hours?: int
     * } $context
     * @param array<int, Device> $devicesById Optional Device models keyed by device_id
     * @param callable|null $eventWriter Optional custom writer `fn(array $event, ?Device $device): void` (throws on failure)
     * @return array{
     *     enabled: bool,
     *     skipped: bool,
     *     tracked: int,
     *     learning: int,
     *     silent: int,
     *     not_monitored: int,
     *     events_written: int,
     *     events_failed: int,
     *     flood_active: bool,
     *     warning: string|null
     * }
     */
    public static function run(
        array $observations,
        int $now,
        array $context,
        ?string $statePath = null,
        array $devicesById = [],
        ?callable $eventWriter = null
    ): array {
        $prevState = self::loadState($statePath);
        $eval = self::evaluate($prevState, $observations, $now, $context);
        $state = $eval['state'];
        $events = $eval['events'];
        $stats = $eval['stats'];

        if (! self::saveState($state, $statePath)) {
            $pathLabel = $statePath ?? self::defaultStatePath();
            $warning = "Failed to save log silence state file ({$pathLabel}); skipped writing silence events.";
            self::logError($warning);

            return [
                'enabled' => true,
                'skipped' => false,
                'tracked' => $stats['tracked'],
                'learning' => $stats['learning'],
                'silent' => $stats['silent'],
                'not_monitored' => $stats['not_monitored'],
                'events_written' => 0,
                'events_failed' => 0,
                'flood_active' => $stats['flood_active'],
                'warning' => $warning,
            ];
        }

        $writer = $eventWriter ?? static function (array $ev, ?Device $device): void {
            if (! class_exists(Eventlog::class)) {
                return;
            }
            $sev = ($ev['severity'] ?? 'warning') === 'ok' ? Severity::Ok : Severity::Warning;
            $target = $ev['device_id'] === null ? null : ($device ?? (int) $ev['device_id']);
            Eventlog::log((string) $ev['message'], $target, 'graylog', $sev);
        };

        $written = 0;
        $failed = 0;
        $warnings = [];

        foreach ($events as $ev) {
            $devId = $ev['device_id'];
            $devObj = ($devId !== null && isset($devicesById[$devId])) ? $devicesById[$devId] : null;
            try {
                $writer($ev, $devObj);
                $state = self::markEventWritten($state, $ev);
                $written++;
                if (! self::saveState($state, $statePath)) {
                    $warn = 'Failed to update log silence state after writing event.';
                    $warnings[] = $warn;
                    self::logError($warn);
                }
            } catch (Throwable $e) {
                $failed++;
                $safeMsg = class_exists(AiEvidenceService::class)
                    ? AiEvidenceService::redactSensitiveText($e->getMessage())
                    : $e->getMessage();
                $warn = sprintf(
                    'Failed to write %s silence event%s: %s',
                    (string) $ev['kind'],
                    $devId !== null ? " for device #{$devId}" : '',
                    $safeMsg
                );
                $warnings[] = $warn;
                self::logError($warn, $e);
            }
        }

        $finalSilent = self::countSilentDevices(is_array($state['devices'] ?? null) ? $state['devices'] : []);

        return [
            'enabled' => true,
            'skipped' => false,
            'tracked' => $stats['tracked'],
            'learning' => $stats['learning'],
            'silent' => $finalSilent,
            'not_monitored' => $stats['not_monitored'],
            'events_written' => $written,
            'events_failed' => $failed,
            'flood_active' => ! empty($state['flood_active']),
            'warning' => $warnings !== [] ? implode(' | ', $warnings) : null,
        ];
    }

    /**
     * Return the second-longest quiet gap (in seconds) within the last 30 days, or 0 if fewer than 2 gaps exist.
     *
     * @param array<int, array{seconds: int, at: int}> $recentGaps
     */
    public static function secondLongestGapSeconds(array $recentGaps, int $now): int
    {
        $pruned = self::pruneGaps($recentGaps, $now);

        return count($pruned) >= 2 ? (int) $pruned[1]['seconds'] : 0;
    }

    /**
     * Compute the silence limit in seconds:
     * max(SILENCE_MIN_HOURS, 3 * second-longest gap in last 30 days), capped at 7 days.
     *
     * @param array<int, array{seconds: int, at: int}> $recentGaps
     */
    public static function computeLimitSeconds(array $recentGaps, int $now, int $minHours = self::DEFAULT_MIN_HOURS): int
    {
        $minSeconds = max(1, $minHours) * 3600;
        $secondLongest = self::secondLongestGapSeconds($recentGaps, $now);
        $rhythmLimit = $secondLongest * 3;

        return min(self::MAX_LIMIT_SECONDS, max($minSeconds, $rhythmLimit));
    }

    public static function formatHours(int $seconds): string
    {
        $hours = max(1, (int) round($seconds / 3600));

        return $hours === 1 ? 'about 1 hour' : "about {$hours} hours";
    }

    /**
     * @param array<int, mixed> $gaps
     * @return array<int, array{seconds: int, at: int}>
     */
    private static function pruneGaps(array $gaps, int $now): array
    {
        $cutoff = $now - self::GAP_RETENTION_SECONDS;
        $clean = [];
        foreach ($gaps as $g) {
            if (! is_array($g)) {
                continue;
            }
            $sec = isset($g['seconds']) && is_numeric($g['seconds']) ? (int) $g['seconds'] : 0;
            $at = isset($g['at']) && is_numeric($g['at']) ? (int) $g['at'] : 0;
            if ($sec > 0 && $at >= $cutoff) {
                $clean[] = ['seconds' => $sec, 'at' => $at];
            }
        }

        usort($clean, static fn (array $a, array $b): int => ($b['seconds'] <=> $a['seconds']) ?: ($b['at'] <=> $a['at']));

        return array_slice($clean, 0, self::GAP_MAX_STORED);
    }

    /**
     * @param array<int, array{seconds: int, at: int}> $gaps
     * @return array<int, array{seconds: int, at: int}>
     */
    private static function recordGap(array $gaps, int $gapSeconds, int $now): array
    {
        if ($gapSeconds <= 0) {
            return self::pruneGaps($gaps, $now);
        }
        $gaps[] = ['seconds' => $gapSeconds, 'at' => $now];

        return self::pruneGaps($gaps, $now);
    }

    /**
     * @param array<string, mixed> $devices
     */
    private static function countSilentDevices(array $devices): int
    {
        $count = 0;
        foreach ($devices as $rec) {
            if (is_array($rec) && ! empty($rec['silent'])) {
                $count++;
            }
        }

        return $count;
    }

    private static function logError(string $message, ?Throwable $e = null): void
    {
        if (! class_exists(Log::class)) {
            return;
        }
        try {
            $ctx = $e !== null ? ['exception' => $e::class] : [];
            Log::error('Graylog LogSilenceMonitor: '.$message, $ctx);
        } catch (Throwable) {
            // Never propagate logging errors
        }
    }
}
