<?php

declare(strict_types=1);

$viewsDir = realpath(__DIR__.'/../resources/views');
if ($viewsDir === false) {
    fwrite(STDERR, "Views directory not found\n");
    exit(1);
}

$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir));
$files = [];
foreach ($rii as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.blade.php')) {
        $files[] = $f->getPathname();
    }
}
sort($files);

foreach ($files as $file) {
    $src = (string) file_get_contents($file);
    $rel = str_replace(dirname($viewsDir, 2).'/', '', $file);
    if (preg_match('/@php\s*\([^)]*\([^)]*\)/', $src)) {
        fwrite(STDERR, "FAIL nested parentheses in inline @php(...) in {$rel}\n");
        exit(1);
    }
    echo "PASS no nested parens in inline @php(...) in {$rel}\n";
}

// Verify each device tab partial is included cleanly once in graylog7.blade.php and never inside <script> tags.
$deviceTabFile = $viewsDir.'/device/tabs/graylog7.blade.php';
$deviceTabSrc = (string) file_get_contents($deviceTabFile);
foreach (['toolbar', 'panels', 'scripts'] as $partial) {
    $needle = "@include('graylog_plugin::device.tabs.partials.{$partial}')";
    $count = substr_count($deviceTabSrc, $needle);
    if ($count !== 1) {
        fwrite(STDERR, "FAIL expected exactly 1 occurrence of {$needle} in graylog7.blade.php (found {$count})\n");
        exit(1);
    }
    echo "PASS partial included once: {$partial}\n";
}
if (preg_match('/<script\b[^>]*>.*?@include\(/is', $deviceTabSrc)) {
    fwrite(STDERR, "FAIL @include found inside <script> tag in graylog7.blade.php\n");
    exit(1);
}
echo "PASS no @include inside <script> blocks in graylog7.blade.php\n";

// Every page must include the shared stylesheet exactly once and use its .gl-wrap scope.
foreach (['device/tabs/graylog7', 'overview/index', 'explorer/index', 'health/index', 'identity/index', 'settings/index'] as $page) {
    $pageSrc = (string) file_get_contents($viewsDir.'/'.$page.'.blade.php');
    if (substr_count($pageSrc, "@include('graylog_plugin::hooks.styles')") !== 1 || ! str_contains($pageSrc, 'gl-wrap')) {
        fwrite(STDERR, "FAIL {$page} must include the shared stylesheet once and use .gl-wrap\n");
        exit(1);
    }
    echo "PASS shared stylesheet used once: {$page}\n";
}

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$lnmsAutoload = $lnmsPath.'/vendor/autoload.php';
$lnmsBootstrap = $lnmsPath.'/bootstrap/app.php';
if (is_file($lnmsAutoload) && is_file($lnmsBootstrap)) {
    require_once $lnmsAutoload;
    $app = require $lnmsBootstrap;
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    $compiler = $app->make('blade.compiler');

    foreach ($files as $file) {
        $rel = str_replace(dirname($viewsDir, 2).'/', '', $file);
        $compiled = $compiler->compileString((string) file_get_contents($file));
        $tmp = tempnam(sys_get_temp_dir(), 'gl-blade-');
        file_put_contents($tmp, $compiled);
        $out = [];
        $rc = 0;
        exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $rc);
        @unlink($tmp);
        if ($rc !== 0) {
            fwrite(STDERR, "FAIL Blade compile error in {$rel}:\n".implode("\n", $out)."\n");
            exit(1);
        }
        echo "PASS Blade compiles cleanly: {$rel}\n";
    }
}

echo "All Blade checks passed.\n";
