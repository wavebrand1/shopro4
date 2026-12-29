<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// Functional tests run against an installed application. Installer tests
// temporarily remove this marker when exercising the first-run flow.
$testInstallLock = dirname(__DIR__).'/var/install.lock';
$previousInstallLock = is_file($testInstallLock) ? file_get_contents($testInstallLock) : null;
if (!is_dir(dirname($testInstallLock))) mkdir(dirname($testInstallLock), 0775, true);
file_put_contents($testInstallLock, '{}');
register_shutdown_function(static function () use ($testInstallLock, $previousInstallLock): void {
    if ($previousInstallLock !== null) file_put_contents($testInstallLock, $previousInstallLock);
    elseif (is_file($testInstallLock)) unlink($testInstallLock);
});
