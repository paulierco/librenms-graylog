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

// 5 of the 6 recover, leaving only device 1 still quiet -> flood clears and device 1 goes back to normal silent check
$obsAfterFlood = [];
for ($id = 1; $id <= 15; $id++) {
    $obsAfterFlood[] = $mkObs($id, $id !== 1);
}
$rFloodClear = $step($stateFlood, $obsAfterFlood, $t0 + 78 * 3600);
slCheck(
    empty($rFloodClear['state']['flood_active'])
        && count($rFloodClear['events']) === 1
        && $rFloodClear['events'][0]['kind'] === 'silent'
        && $rFloodClear['events'][0]['device_id'] === 1,
    'When quiet count falls below flood threshold, flood clears and remaining silent device reports normally'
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

echo "\nAll {$passed} LogSilenceMonitor pure assertions passed.\n";
