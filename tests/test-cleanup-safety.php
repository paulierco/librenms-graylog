<?php

declare(strict_types=1);

/**
 * Task 5 regression test: forces a failure inside tests/regression-1.3.1.php
 * during the anomaly tests and verifies:
 *  1. Exit code is 1.
 *  2. Real LibreNMS storage files (pattern-baseline.json, source-inventory.json,
 *     ingested-events.json) remain byte-identical (never modified or created).
 *  3. Database transaction is rolled back (no test users/devices persisted).
 */

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';

if (! is_file($lnmsAutoload) || ! is_file($lnmsBootstrap)) {
    if (getenv('REQUIRE_LIBRENMS') === '1') {
        fwrite(STDERR, "FAIL: LIBRENMS_PATH ({$lnmsPath}) not present and REQUIRE_LIBRENMS=1.\n");
        exit(1);
    }
    echo "SKIP: {$lnmsPath} not present; skipping Task 5 cleanup-safety test.\n";
    exit(0);
}

require_once $lnmsAutoload;
$app = require $lnmsBootstrap;
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$storagePluginDir = $lnmsPath.'/storage/app/graylog-plugin';
$watchedFiles = [
    $storagePluginDir.'/pattern-baseline.json',
    $storagePluginDir.'/source-inventory.json',
    $storagePluginDir.'/ingested-events.json',
];

$snapshot = static function (array $paths): array {
    $snap = [];
    foreach ($paths as $p) {
        $snap[$p] = is_file($p) ? file_get_contents($p) : null;
    }

    return $snap;
};

$beforeFiles = $snapshot($watchedFiles);
$beforeUsers = DB::table('users')->where('username', 'like', 'gl_reg_%')->count();
$beforeDevs = DB::table('devices')->where('hostname', 'export-sw-01.example.test')->count();

// Create a temporary copy of tests/regression-1.3.1.php injecting a forced assertion failure
// right during the anomaly tests (immediately after PatternAnalyzer::saveBaseline() in Task 4b).
$origScriptPath = __DIR__.'/regression-1.3.1.php';
$origSrc = (string) file_get_contents($origScriptPath);
$needle = 'PatternAnalyzer::saveBaseline([$knownHash => 1], null, 3600);';
if (! str_contains($origSrc, $needle)) {
    fwrite(STDERR, "FAIL: could not locate anomaly baseline save line in tests/regression-1.3.1.php\n");
    exit(1);
}
$injectedSrc = str_replace(
    $needle,
    $needle."\n        regCheck(false, 'Task 5 forced failure during anomaly tests');",
    $origSrc
);
$tmpScript = __DIR__.'/.tmp-forced-fail-'.bin2hex(random_bytes(4)).'.php';
file_put_contents($tmpScript, $injectedSrc);

$exitCode = 0;
try {
    $cmd = 'LIBRENMS_PATH='.escapeshellarg($lnmsPath).' REQUIRE_LIBRENMS=1 php -d zend.assertions=1 -d assert.exception=1 '.escapeshellarg($tmpScript).' 2>&1';
    $outLines = [];
    $rc = 0;
    exec($cmd, $outLines, $rc);

    $afterFiles = $snapshot($watchedFiles);
    $afterUsers = DB::table('users')->where('username', 'like', 'gl_reg_%')->count();
    $afterDevs = DB::table('devices')->where('hostname', 'export-sw-01.example.test')->count();

    if ($rc !== 1) {
        throw new RuntimeException("FAIL: Task 5: expected exit code 1 on forced failure, got {$rc}");
    }
    echo "PASS: Task 5: forced failure during anomaly tests exits with code 1\n";

    foreach ($watchedFiles as $wf) {
        if ($beforeFiles[$wf] !== $afterFiles[$wf]) {
            throw new RuntimeException("FAIL: Task 5: real storage file was modified or created on forced failure: {$wf}");
        }
    }
    echo "PASS: Task 5: all real storage files (baseline, inventory, events) remain byte-identical\n";

    if ($afterUsers !== $beforeUsers || $afterDevs !== $beforeDevs) {
        throw new RuntimeException("FAIL: Task 5: database was not rolled back (users {$beforeUsers}->{$afterUsers}, devices {$beforeDevs}->{$afterDevs})");
    }
    echo "PASS: Task 5: database transaction rolled back cleanly (0 leaked test rows)\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    $exitCode = 1;
} finally {
    @unlink($tmpScript);
    // Safety net: restore real files if running against an unfixed version
    foreach ($watchedFiles as $wf) {
        if ($beforeFiles[$wf] === null) {
            if (is_file($wf)) {
                @unlink($wf);
            }
        } else {
            @file_put_contents($wf, $beforeFiles[$wf]);
        }
    }
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "\nAll Task 5 cleanup-safety assertions passed.\n";
