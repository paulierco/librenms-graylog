<?php

declare(strict_types=1);

$lnmsPath = rtrim((string) (getenv('LIBRENMS_PATH') ?: '/opt/librenms'), '/');
$composerDir = $lnmsPath.'/vendor/composer';

if (is_dir($composerDir)) {
    $loader = new \Composer\Autoload\ClassLoader($lnmsPath.'/vendor');

    $psr4File = $composerDir.'/autoload_psr4.php';
    if (is_file($psr4File)) {
        foreach ((array) require $psr4File as $prefix => $paths) {
            if ($prefix === 'LibreNMS\\Plugins\\Graylog\\') {
                continue;
            }
            $loader->setPsr4((string) $prefix, $paths);
        }
    }

    $psr0File = $composerDir.'/autoload_namespaces.php';
    if (is_file($psr0File)) {
        foreach ((array) require $psr0File as $prefix => $paths) {
            $loader->set((string) $prefix, $paths);
        }
    }

    $classmapFile = $composerDir.'/autoload_classmap.php';
    if (is_file($classmapFile)) {
        $filtered = [];
        foreach ((array) require $classmapFile as $class => $file) {
            if (str_starts_with((string) $class, 'LibreNMS\\Plugins\\Graylog\\')) {
                continue;
            }
            $filtered[$class] = $file;
        }
        $loader->addClassMap($filtered);
    }

    $loader->register(false);

    $filesFile = $composerDir.'/autoload_files.php';
    if (is_file($filesFile)) {
        foreach ((array) require $filesFile as $fileIdentifier => $file) {
            if (is_file((string) $file) && empty($GLOBALS['__composer_autoload_files'][$fileIdentifier])) {
                $GLOBALS['__composer_autoload_files'][$fileIdentifier] = true;
                require_once (string) $file;
            }
        }
    }
}
