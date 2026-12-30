<?php

declare(strict_types=1);

/**
 * Standalone pure-logic & persistence tests for LogSilenceMonitor (PR B / v1.5.0).
 * Runs without LibreNMS or Graylog using a deterministic fake clock and temp files.
 */

require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/AiEvidenceService.php';
require_once __DIR__.'/../src/Services/LogSilenceMonitor.php';

use LibreNMS\Plugins\Graylog\Services\LogSilenceMonitor;

$passed = 0;
function slCheck(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

$baseCtx = [
    'config_fingerprint' => LogSilenceMonitor::configFingerprint('https://gl.example.test:9000', 'source', [], false, 3600),
    'range_seconds' => 3600,
    'min_hours' => 2,
];

$mkObs = static function (int $id, bool $active, bool $eligible = true, string $cands = ''): array {
    $list = $cands !== '' ? explode(',', $cands) : ["dev-{$id}.example.test"];

    return [
        'device_id' => $id,
        'hostname' => "dev-{$id}.example.test",
        'active' => $active,
        'eligible' => $eligible,
        'candidates_hash' => LogSilenceMonitor::candidatesHash($list),
    ];
};

$step = static function (array $state, array $obs, int $now, ?array $ctx = null) use ($baseCtx): array {
    $res = LogSilenceMonitor::evaluate($state, $obs, $now, $ctx ?? $baseCtx);
    $nextState = $res['state'];
    foreach ($res['events'] as $ev) {
        $nextState = LogSilenceMonitor::markEventWritten($nextState, $ev);
    }

    return ['state' => $nextState, 'events' => $res['events'], 'stats' => $res['stats']];
};

$t0 = 1700000000;

// ---------------------------------------------------------------------------
// 1. Busy device goes quiet: 1 silent event, no repeats, then 1 recovery.
// ---------------------------------------------------------------------------
$state = [];
// Learn over 3 days (hourly active runs -> 73 runs, >= 3 days and >= 10 runs)
$learningEvents = 0;
for ($h = 0; $h <= 72; $h++) {
    $r = $step($state, [$mkObs(1, true)], $t0 + $h * 3600);
    $state = $r['state'];
    $learningEvents += count($r['events']);
}
slCheck($learningEvents === 0, 'Busy device emits 0 events across 73 hourly learning runs (3 days)');

// Goes quiet for 1h and 2h -> not over 2h limit yet
$r1 = $step($state, [$mkObs(1, false)], $t0 + 73 * 3600);
$state = $r1['state'];
$r2 = $step($state, [$mkObs(1, false)], $t0 + 74 * 3600);
$state = $r2['state'];
slCheck($r1['events'] === [] && $r2['events'] === [], 'Busy device quiet for 1h and 2h (at limit, not over) emits 0 events');

// Quiet for 3h -> over 2h limit -> exactly 1 Warning event
$r3 = $step($state, [$mkObs(1, false)], $t0 + 75 * 3600);
$state = $r3['state'];
slCheck(
    count($r3['events']) === 1
        && $r3['events'][0]['kind'] === 'silent'
        && $r3['events'][0]['device_id'] === 1
        && $r3['events'][0]['severity'] === 'warning'
        && $r3['events'][0]['message'] === 'Stopped sending logs to Graylog. Last logs seen about 3 hours ago.',
    'Busy device emits 1 Warning silent event once quiet time exceeds limit'
);

// Stays quiet for 4h, 5h, 6h -> NO repeat events
$repeats = 0;
for ($h = 76; $h <= 78; $h++) {
    $rr = $step($state, [$mkObs(1, false)], $t0 + $h * 3600);
    $state = $rr['state'];
    $repeats += count($rr['events']);
}
slCheck($repeats === 0, 'Silent device emits 0 repeat events on subsequent quiet runs');

// Active again at h=81 (total quiet 9h: from h=72 to h=81) -> exactly 1 Ok recovery event
$rRec = $step($state, [$mkObs(1, true)], $t0 + 81 * 3600);
$state = $rRec['state'];
slCheck(
    count($rRec['events']) === 1
        && $rRec['events'][0]['kind'] === 'recovered'
        && $rRec['events'][0]['device_id'] === 1
        && $rRec['events'][0]['severity'] === 'ok'
        && str_starts_with($rRec['events'][0]['message'], 'Sending logs to Graylog again after about '),
    'Silent device emits 1 Ok recovery event when logs resume'
);

// Still active on next run -> 0 events
$rAfterRec = $step($state, [$mkObs(1, true)], $t0 + 82 * 3600);
slCheck($rAfterRec['events'] === [], 'Recovered device emits 0 events when remaining active');

// ---------------------------------------------------------------------------
// 2. Device that normally logs every 6 hours is NOT reported at 7 hours.
// ---------------------------------------------------------------------------
$state6 = [];
// Run hourly for 4 days (96 hours); device is active every 6 hours (0, 6, 12, ..., 96 -> 17 active runs, 16 gaps of 6h)
$evDuring6 = 0;
for ($h = 0; $h <= 96; $h++) {
    $isActive = ($h % 6) === 0;
    $r = $step($state6, [$mkObs(2, $isActive)], $t0 + $h * 3600);
    $state6 = $r['state'];
    $evDuring6 += count($r['events']);
}
// Now stays quiet for 7 hours (h=97..103)
$evAt7h = 0;
for ($h = 97; $h <= 103; $h++) {
    $r = $step($state6, [$mkObs(2, false)], $t0 + $h * 3600);
    $state6 = $r['state'];
    $evAt7h += count($r['events']);
}
$limit6 = LogSilenceMonitor::computeLimitSeconds($state6['devices']['2']['recent_gaps'], $t0 + 103 * 3600, 2);
slCheck(
    $evDuring6 === 0 && $evAt7h === 0 && $limit6 === 18 * 3600,
    'Device logging every 6 hours learns 18h limit (3x 6h) and is not reported at 7 hours'
);

// ---------------------------------------------------------------------------
// 3. One long outage does NOT raise its limit (second-longest gap rule).
// ---------------------------------------------------------------------------
$stateOut = [];
for ($h = 0; $h <= 72; $h++) {
    $r = $step($stateOut, [$mkObs(3, true)], $t0 + $h * 3600);
    $stateOut = $r['state'];
}
// Single 10-hour real outage (h=73..82 quiet, h=83 active again)
for ($h = 73; $h <= 82; $h++) {
    $r = $step($stateOut, [$mkObs(3, false)], $t0 + $h * 3600);
    $stateOut = $r['state'];
}
$rOutRec = $step($stateOut, [$mkObs(3, true)], $t0 + 83 * 3600);
$stateOut = $rOutRec['state'];
$limitAfterOneOutage = LogSilenceMonitor::computeLimitSeconds($stateOut['devices']['3']['recent_gaps'], $t0 + 83 * 3600, 2);
slCheck(
    count($stateOut['devices']['3']['recent_gaps']) === 1 && $limitAfterOneOutage === 2 * 3600,
    'One 10-hour outage is recorded in recent_gaps but does not raise the 2-hour limit'
);
// Goes quiet again for 3h -> MUST still be reported (limit was NOT raised to 30h)
$rOut1 = $step($stateOut, [$mkObs(3, false)], $t0 + 84 * 3600);
$stateOut = $rOut1['state'];
$rOut2 = $step($stateOut, [$mkObs(3, false)], $t0 + 85 * 3600);
$stateOut = $rOut2['state'];
$rOut3 = $step($stateOut, [$mkObs(3, false)], $t0 + 86 * 3600);
slCheck(
    count($rOut3['events']) === 1 && $rOut3['events'][0]['kind'] === 'silent',
    'After one long outage, device is still reported when quiet exceeds 2h again'
);

// ---------------------------------------------------------------------------
// 4. No event for: new device, never-logged device, down/ineligible device,
//    ambiguous device, or device on another Graylog server.
// ---------------------------------------------------------------------------
$stateInelig = [];
$ineligEv = 0;
// Device 10: new device (only 2 days, 48 active runs -> < 3 days)
// Device 11: tracked 5 days, never logged (active=false always)
// Device 12: learned for 3 days, then goes down (eligible=false) for 10h
// Device 13: ambiguous / other server (eligible=false always)
for ($h = 0; $h <= 120; $h++) {
    $obs = [];
    if ($h >= 72) {
        // Device 10 joins at h=72, active 20h then quiet 28h (total tracked 48h < 72h)
        $obs[] = $mkObs(10, $h < 92, true);
    }
    $obs[] = $mkObs(11, false, true);
    $obs[] = $mkObs(12, $h <= 72, $h <= 72); // up & active through h=72, then DOWN (eligible=false) for h=73..120
    $obs[] = $mkObs(13, false, false); // ambiguous or non-primary server
    $r = $step($stateInelig, $obs, $t0 + $h * 3600);
    $stateInelig = $r['state'];
    $ineligEv += count($r['events']);
}
slCheck(
    $ineligEv === 0,
    'No events for new device (<3d), never-logged device, down device, or ineligible (ambiguous/other-server) device'
);
// Device 12 comes back UP at h=121 (still quiet) -> down time must NOT have counted as quiet time
$rBackUp = $step($stateInelig, [$mkObs(12, false, true)], $t0 + 121 * 3600);
slCheck(
    $rBackUp['events'] === [] && ($rBackUp['state']['devices']['12']['quiet_seconds'] ?? -1) === 0,
    'Downtime is not counted as quiet time when device comes back up'
);

// ---------------------------------------------------------------------------
// 5. Sync stops for 12 hours and starts again: no false events.
// ---------------------------------------------------------------------------
$statePause = [];
for ($h = 0; $h <= 72; $h++) {
    $r = $step($statePause, [$mkObs(20, true)], $t0 + $h * 3600);
    $statePause = $r['state'];
}
// Sync pauses for 12 hours (t0 + 72h -> t0 + 84h); range is 1h, device inactive in that 1h
$rResume = $step($statePause, [$mkObs(20, false)], $t0 + 84 * 3600);
slCheck(
    $rResume['events'] === [] && ($rResume['state']['devices']['20']['quiet_seconds'] ?? -1) === 3600,
    '12-hour sync gap counts only the 1-hour covered sync window and produces no false silent event'
);

// ---------------------------------------------------------------------------
// 6. Flood protection: 40% of devices (6 of 15) go quiet together -> exactly 1 event, no repeats, clears on recovery.
// ---------------------------------------------------------------------------
$stateFlood = [];
for ($h = 0; $h <= 72; $h++) {
    $obs = [];
    for ($id = 1; $id <= 15; $id++) {
        $obs[] = $mkObs($id, true);
    }
    $r = $step($stateFlood, $obs, $t0 + $h * 3600);
    $stateFlood = $r['state'];
}
// Devices 1..6 (6/15 = 40% >= 30% and >= 5) stop logging for 3 hours
$floodEvents = [];
for ($h = 73; $h <= 77; $h++) {
    $obs = [];
    for ($id = 1; $id <= 15; $id++) {
        $obs[] = $mkObs($id, $id > 6);
    }
    $r = $step($stateFlood, $obs, $t0 + $h * 3600);
    $stateFlood = $r['state'];
    foreach ($r['events'] as $ev) {
        $floodEvents[] = $ev;
    }
}
$anyMarkedSilent = false;
for ($id = 1; $id <= 6; $id++) {
    if (! empty($stateFlood['devices'][(string) $id]['silent'])) {
        $anyMarkedSilent = true;
    }
}
slCheck(
    count($floodEvents) === 1
        && $floodEvents[0]['kind'] === 'flood'
        && $floodEvents[0]['device_id'] === null
        && $floodEvents[0]['severity'] === 'warning'
        && $floodEvents[0]['message'] === 'Graylog: 6 devices stopped sending logs at the same time. Check the Graylog input.'
        && ! $anyMarkedSilent
        && ! empty($stateFlood['flood_active']),
    '40% of learned devices (6/15) going quiet together writes exactly 1 flood event, no repeats, and does not mark devices silent'
);

// 5 of the 6 recover, leaving only device 1 still quiet -> flood ends, resets quiet_seconds=0, writes NO silent event yet
$obsAfterFlood = [];
for ($id = 1; $id <= 15; $id++) {
    $obsAfterFlood[] = $mkObs($id, $id !== 1);
}
$rFloodClear = $step($stateFlood, $obsAfterFlood, $t0 + 78 * 3600);
$stateFlood = $rFloodClear['state'];
slCheck(
    empty($rFloodClear['state']['flood_active'])
        && $rFloodClear['events'] === []
        && ($rFloodClear['state']['devices']['1']['quiet_seconds'] ?? -1) === 0
        && empty($rFloodClear['state']['devices']['2']['recent_gaps']),
    'When flood ends, quiet_seconds resets to 0, flood quiet period is excluded from recent_gaps, and 0 silent events fire in that run'
);

// Device 1 stays dead for a new full quiet period (> 2h: h=79, h=80, h=81) -> now reported individually
$rPost1 = $step($stateFlood, $obsAfterFlood, $t0 + 79 * 3600);
$stateFlood = $rPost1['state'];
$rPost2 = $step($stateFlood, $obsAfterFlood, $t0 + 80 * 3600);
$stateFlood = $rPost2['state'];
$rPost3 = $step($stateFlood, $obsAfterFlood, $t0 + 81 * 3600);
slCheck(
    $rPost1['events'] === []
        && $rPost2['events'] === []
        && count($rPost3['events']) === 1
        && $rPost3['events'][0]['kind'] === 'silent'
        && $rPost3['events'][0]['device_id'] === 1,
    'After flood ends, a still-dead device is reported only after a new full quiet period'
);

// ---------------------------------------------------------------------------
// 7. Candidate change restarts learning for 1 device; config change restarts all;
//    deleted device is removed from state file.
// ---------------------------------------------------------------------------
$stateReset = [];
for ($h = 0; $h <= 72; $h++) {
    $r = $step($stateReset, [$mkObs(30, true, true, 'old-name.test'), $mkObs(31, true), $mkObs(32, true)], $t0 + $h * 3600);
    $stateReset = $r['state'];
}
// Device 30 changes candidates, device 32 is deleted, device 31 unchanged
$rCandChange = $step($stateReset, [$mkObs(30, true, true, 'new-name.test'), $mkObs(31, true)], $t0 + 73 * 3600);
slCheck(
    ($rCandChange['state']['devices']['30']['active_runs'] ?? 0) === 1
        && ($rCandChange['state']['devices']['31']['active_runs'] ?? 0) === 74
        && ! isset($rCandChange['state']['devices']['32']),
    'Candidate change restarts learning for that device only, and deleted device is removed from state'
);

$newCtx = $baseCtx;
$newCtx['config_fingerprint'] = LogSilenceMonitor::configFingerprint('https://gl-new.example.test:9000', 'source', [], false, 3600);
$rCfgChange = $step($rCandChange['state'], [$mkObs(31, true)], $t0 + 74 * 3600, $newCtx);
slCheck(
    ($rCfgChange['state']['devices']['31']['active_runs'] ?? 0) === 1,
    'Config fingerprint change (URL/source_field/streams/match_any/range) restarts learning for all devices'
);

// ---------------------------------------------------------------------------
// 8. Safe order: state file not writable -> 0 events written (even when an event is ready to fire!).
// ---------------------------------------------------------------------------
$tmpDir = sys_get_temp_dir().'/librenms-graylog-sl-test-'.getmypid().'-'.bin2hex(random_bytes(3));
@mkdir($tmpDir, 0775, true);

// Seed a learned busy device state at h=74 (quiet 2h; next run at h=75 WOULD emit a silent event)
$seedState = [];
for ($h = 0; $h <= 72; $h++) {
    $r = $step($seedState, [$mkObs(40, true)], $t0 + $h * 3600);
    $seedState = $r['state'];
}
$r = $step($seedState, [$mkObs(40, false)], $t0 + 73 * 3600);
$seedState = $r['state'];
$r = $step($seedState, [$mkObs(40, false)], $t0 + 74 * 3600);
$seedState = $r['state'];

$roDir = $tmpDir.'/readonly-dir';
@mkdir($roDir, 0755, true);
$roPath = $roDir.'/log-silence.json';
LogSilenceMonitor::saveState($seedState, $roPath);
$blockingFile = $tmpDir.'/not-a-dir';
file_put_contents($blockingFile, 'x');

$writerCalls = 0;
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    // Root bypasses chmod 0555; test unwritable path via file-as-directory fallback
    $unwritableRes = LogSilenceMonitor::run(
        [$mkObs(40, false)],
        $t0 + 75 * 3600,
        $baseCtx,
        $blockingFile.'/log-silence.json',
        [],
        static function () use (&$writerCalls): void {
            $writerCalls++;
        }
    );
} else {
    chmod($roDir, 0555);
    try {
        $unwritableRes = LogSilenceMonitor::run(
            [$mkObs(40, false)],
            $t0 + 75 * 3600,
            $baseCtx,
            $roPath,
            [],
            static function () use (&$writerCalls): void {
                $writerCalls++;
            }
        );
    } finally {
        chmod($roDir, 0755);
    }
}
slCheck(
    $writerCalls === 0 && $unwritableRes['events_written'] === 0 && ! empty($unwritableRes['warning']),
    'Unwritable state file writes 0 events even when a silent event is due, and returns a warning'
);

// ---------------------------------------------------------------------------
// 9. Event write fails -> stays pending, retried on next run, no duplicate.
// ---------------------------------------------------------------------------
$retryPath = $tmpDir.'/retry-silence.json';
LogSilenceMonitor::saveState($seedState, $retryPath);

// Run at h=75 (quiet 3h > 2h) with a FAILING writer
$writtenLog = [];
$failRun = LogSilenceMonitor::run(
    [$mkObs(40, false)],
    $t0 + 75 * 3600,
    $baseCtx,
    $retryPath,
    [],
    static function (): void {
        throw new RuntimeException('Simulated Eventlog failure');
    }
);
$afterFailState = LogSilenceMonitor::loadState($retryPath);
slCheck(
    $failRun['events_written'] === 0
        && $failRun['events_failed'] === 1
        && ! empty($failRun['warning'])
        && empty($afterFailState['devices']['40']['silent'])
        && ($afterFailState['devices']['40']['pending']['type'] ?? '') === 'silent',
    'Failed event write leaves silent=false with pending=silent in state file'
);

// Next run at h=76 with working writer -> retries and writes exactly 1 event, clears pending, sets silent=true
$okRun = LogSilenceMonitor::run(
    [$mkObs(40, false)],
    $t0 + 76 * 3600,
    $baseCtx,
    $retryPath,
    [],
    static function (array $ev) use (&$writtenLog): void {
        $writtenLog[] = $ev;
    }
);
$afterOkState = LogSilenceMonitor::loadState($retryPath);
slCheck(
    $okRun['events_written'] === 1
        && $okRun['events_failed'] === 0
        && count($writtenLog) === 1
        && ! empty($afterOkState['devices']['40']['silent'])
        && ($afterOkState['devices']['40']['pending'] ?? null) === null,
    'Retry run writes pending silent event once, sets silent=true, and clears pending'
);

// Third run at h=77 -> NO duplicate event
$thirdRun = LogSilenceMonitor::run(
    [$mkObs(40, false)],
    $t0 + 77 * 3600,
    $baseCtx,
    $retryPath,
    [],
    static function (array $ev) use (&$writtenLog): void {
        $writtenLog[] = $ev;
    }
);
slCheck(
    $thirdRun['events_written'] === 0 && count($writtenLog) === 1,
    'Subsequent run after successful retry writes 0 duplicate events'
);

// Cleanup temp files
@unlink($roPath);
@rmdir($roDir);
@unlink($blockingFile);
@unlink($retryPath);
@rmdir($tmpDir);

// ---------------------------------------------------------------------------
// 10. Realistic 10-minute sync simulations (range 1h, 5 days learning first)
// ---------------------------------------------------------------------------
/**
 * O(1) check whether a periodic log emitter (offset + k * period) emitted at least one
 * log within (winStart, winEnd] outside [outageStart, outageEnd) and strictly before deadAt.
 */
$hasLogInWindow = static function (
    int $winStart,
    int $winEnd,
    int $period,
    int $offset,
    ?int $outageStart,
    ?int $outageEnd,
    ?int $deadAt
): bool {
    $effectiveEnd = $deadAt !== null ? min($winEnd, $deadAt - 1) : $winEnd;
    if ($effectiveEnd <= $winStart) {
        return false;
    }

    $segments = [];
    if ($outageStart === null || $outageEnd === null || $outageEnd <= $winStart || $outageStart > $effectiveEnd) {
        $segments[] = [$winStart, $effectiveEnd];
    } else {
        $leftEnd = min($effectiveEnd, $outageStart - 1);
        if ($leftEnd > $winStart) {
            $segments[] = [$winStart, $leftEnd];
        }
        $rightStart = max($winStart, $outageEnd - 1);
        if ($effectiveEnd > $rightStart) {
            $segments[] = [$rightStart, $effectiveEnd];
        }
    }

    foreach ($segments as [$a, $b]) {
        $kMax = (int) floor(($b - $offset) / $period);
        $cand = $offset + $kMax * $period;
        if ($cand > $a && $cand <= $b) {
            return true;
        }
    }

    return false;
};

$runSim = static function (
    array $deviceSpecs,
    int $startTs,
    int $totalHours,
    ?int $outageStart = null,
    ?int $outageEnd = null
) use ($baseCtx, $hasLogInWindow): array {
    $simState = [];
    $allEvents = [];
    $endTs = $startTs + $totalHours * 3600;
    for ($t = $startTs; $t <= $endTs; $t += 600) {
        $obs = [];
        foreach ($deviceSpecs as $spec) {
            $id = (int) $spec['id'];
            $downStart = $spec['down_start'] ?? null;
            $downEnd = $spec['down_end'] ?? null;
            $isDown = $downStart !== null && $downEnd !== null && $t >= $downStart && $t < $downEnd;
            $active = $isDown
                ? false
                : $hasLogInWindow($t - 3600, $t, (int) $spec['period'], (int) $spec['offset'], $outageStart, $outageEnd, $spec['dead_at'] ?? null);
            $obs[] = [
                'device_id' => $id,
                'hostname' => "sim-{$id}.example.test",
                'active' => $active,
                'eligible' => ! $isDown,
                'candidates_hash' => $spec['hash'],
            ];
        }
        $res = LogSilenceMonitor::evaluate($simState, $obs, $t, $baseCtx);
        $simState = $res['state'];
        foreach ($res['events'] as $ev) {
            $simState = LogSilenceMonitor::markEventWritten($simState, $ev);
            $allEvents[] = $ev;
        }
    }

    return ['state' => $simState, 'events' => $allEvents];
};

$countByKind = static function (array $events): array {
    $counts = ['flood' => 0, 'silent' => 0, 'recovered' => 0];
    foreach ($events as $ev) {
        $k = (string) ($ev['kind'] ?? '');
        $counts[$k] = ($counts[$k] ?? 0) + 1;
    }

    return $counts;
};

$makeMix100 = static function (?int $deadDeviceId = null, ?int $deadAt = null): array {
    $specs = [];
    for ($i = 1; $i <= 100; $i++) {
        if ($i <= 25) {
            $period = 60;
        } elseif ($i <= 50) {
            $period = 1200;
        } else {
            $period = 3000;
        }
        $specs[] = [
            'id' => $i,
            'period' => $period,
            'offset' => ($i * 197) % $period,
            'hash' => LogSilenceMonitor::candidatesHash(["sim-{$i}.example.test"]),
            'dead_at' => ($deadDeviceId === $i) ? $deadAt : null,
        ];
    }

    return $specs;
};

// 10a. 100 devices (25x 1m, 25x 20m, 50x 50m, staggered starts); 5d learning; Graylog input dead 6h then returns -> 1 flood, 0 silent, 0 recovered
$outageStart10a = $t0 + 5 * 86400;
$outageEnd10a = $outageStart10a + 6 * 3600;
$sim10a = $runSim($makeMix100(), $t0, 5 * 24 + 18, $outageStart10a, $outageEnd10a);
$c10a = $countByKind($sim10a['events']);
slCheck(
    $c10a['flood'] === 1 && $c10a['silent'] === 0 && $c10a['recovered'] === 0,
    sprintf('100 mixed devices (25x1m, 25x20m, 50x50m) + 6h input outage -> exactly 1 flood, 0 silent, 0 recovered (got f=%d s=%d r=%d)', $c10a['flood'], $c10a['silent'], $c10a['recovered'])
);

// 10b. 70 devices every 1m + 30 devices every 3h; 5d learning; input dead 12h then returns -> 1 flood, 0 silent, 0 recovered
$specs10b = [];
for ($i = 1; $i <= 100; $i++) {
    $period = $i <= 70 ? 60 : 10800;
    $specs10b[] = [
        'id' => $i,
        'period' => $period,
        'offset' => ($i * 353) % $period,
        'hash' => LogSilenceMonitor::candidatesHash(["sim-{$i}.example.test"]),
        'dead_at' => null,
    ];
}
$outageStart10b = $t0 + 5 * 86400;
$outageEnd10b = $outageStart10b + 12 * 3600;
$sim10b = $runSim($specs10b, $t0, 5 * 24 + 24, $outageStart10b, $outageEnd10b);
$c10b = $countByKind($sim10b['events']);
slCheck(
    $c10b['flood'] === 1 && $c10b['silent'] === 0 && $c10b['recovered'] === 0,
    sprintf('70x1m + 30x3h devices + 12h input outage -> exactly 1 flood, 0 silent, 0 recovered (got f=%d s=%d r=%d)', $c10b['flood'], $c10b['silent'], $c10b['recovered'])
);

// 10c. Same as 10a, except device #77 never returns -> 1 flood event, then 1 silent event for device #77 only
$sim10c = $runSim($makeMix100(77, $outageStart10a), $t0, 5 * 24 + 18, $outageStart10a, $outageEnd10a);
$c10c = $countByKind($sim10c['events']);
$silentDevs10c = array_values(array_map(
    static fn (array $e): ?int => $e['device_id'],
    array_filter($sim10c['events'], static fn (array $e): bool => $e['kind'] === 'silent')
));
slCheck(
    $c10c['flood'] === 1
        && $c10c['silent'] === 1
        && $c10c['recovered'] === 0
        && $silentDevs10c === [77],
    sprintf('100 mixed devices + 6h outage where device #77 never returns -> 1 flood + 1 silent for #77 only (got f=%d s=%d r=%d)', $c10c['flood'], $c10c['silent'], $c10c['recovered'])
);

// 10d. 1 dead device out of 100, and 4 dead devices out of 100 -> each reported individually, 0 flood
$deadTime = $t0 + 5 * 86400;
$sim1Dead = $runSim($makeMix100(12, $deadTime), $t0, 5 * 24 + 8);
$c1Dead = $countByKind($sim1Dead['events']);
slCheck(
    $c1Dead['flood'] === 0 && $c1Dead['silent'] === 1 && $c1Dead['recovered'] === 0 && $sim1Dead['events'][0]['device_id'] === 12,
    '1 dead device out of 100 is reported individually with 0 flood events'
);

$specs4Dead = $makeMix100();
foreach ([5, 30, 60, 95] as $did) {
    $specs4Dead[$did - 1]['dead_at'] = $deadTime;
}
$sim4Dead = $runSim($specs4Dead, $t0, 5 * 24 + 8);
$c4Dead = $countByKind($sim4Dead['events']);
$silentIds4 = array_map(static fn (array $e): ?int => $e['device_id'], $sim4Dead['events']);
sort($silentIds4);
slCheck(
    $c4Dead['flood'] === 0 && $c4Dead['silent'] === 4 && $c4Dead['recovered'] === 0 && $silentIds4 === [5, 30, 60, 95],
    '4 dead devices out of 100 are each reported individually with 0 flood events'
);

// 10e. Device down for 24h, comes back up and sends no logs -> message shows real wall-clock hours (~26h, not ~2h), and recovery shows real wall-clock hours too
$downStart = $t0 + 5 * 86400;
$downEnd = $downStart + 24 * 3600;
$specsDown24 = [[
    'id' => 501,
    'period' => 60,
    'offset' => 0,
    'hash' => LogSilenceMonitor::candidatesHash(['sim-501.example.test']),
    'dead_at' => $downStart,
    'down_start' => $downStart,
    'down_end' => $downEnd,
]];
$simDown24 = $runSim($specsDown24, $t0, 5 * 24 + 30);
$down24Events = $simDown24['events'];
$down24Msg = $down24Events[0]['message'] ?? '';
slCheck(
    count($down24Events) === 1
        && $down24Events[0]['kind'] === 'silent'
        && $down24Msg === 'Stopped sending logs to Graylog. Last logs seen about 26 hours ago.'
        && ! str_contains($down24Msg, 'about 2 hours ago'),
    'Device down 24h then up with no logs reports real wall-clock time ("about 26 hours ago"), not quiet_seconds ("about 2 hours ago")'
);
// Recovery 1h later (at 5d + 31h = ~31h since last_active) also reports real wall-clock hours
$recDown24 = $step($simDown24['state'], [[
    'device_id' => 501,
    'hostname' => 'sim-501.example.test',
    'active' => true,
    'eligible' => true,
    'candidates_hash' => LogSilenceMonitor::candidatesHash(['sim-501.example.test']),
]], $t0 + (5 * 24 + 30) * 3600 + 600);
slCheck(
    count($recDown24['events']) === 1
        && $recDown24['events'][0]['kind'] === 'recovered'
        && $recDown24['events'][0]['message'] === 'Sending logs to Graylog again after about 30 hours.',
    'Recovery after 24h downtime + silent period also reports real wall-clock hours ("about 30 hours")'
);

echo "\nAll {$passed} LogSilenceMonitor pure assertions passed.\n";
