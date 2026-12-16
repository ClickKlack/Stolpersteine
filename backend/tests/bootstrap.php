<?php

declare(strict_types=1);

/**
 * PHPUnit-Bootstrap: Test-Konfiguration laden, Arbeitsverzeichnis anlegen,
 * Test-Datenbank einmal pro Lauf neu aufbauen.
 *
 * Unit-Tests brauchen keine Datenbank. Läuft nur die Unit-Suite
 * (STST_TEST_OHNE_DB=1, setzt test.sh für --unit), wird der DB-Aufbau übersprungen.
 */

require __DIR__ . '/../vendor/autoload.php';

use Stolpersteine\Config\Config;
use Stolpersteine\Tests\Support\TestDatenbank;

date_default_timezone_set('Europe/Berlin');

$tmp = getenv('STST_TEST_TMP') ?: sys_get_temp_dir() . '/stst-test-' . getmypid();
putenv('STST_TEST_TMP=' . $tmp);
$_ENV['STST_TEST_TMP'] = $tmp;
foreach (['uploads', 'logs', 'spiegel', 'cache'] as $d) {
    if (!is_dir("$tmp/$d")) {
        mkdir("$tmp/$d", 0775, true);
    }
}
register_shutdown_function(static function () use ($tmp): void {
    if (getenv('STST_TEST_BEHALTEN')) {
        fwrite(STDERR, "\nTestdateien behalten: {$tmp}\n");
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($tmp);
});

Config::load(__DIR__ . '/config.test.php');

// Kein Netz: externe Zugriffe (Commons, Wikipedia, OSM) laufen gegen einen toten Proxy
foreach (\Stolpersteine\Tests\Support\TestServer::ohneNetz() as $k => $v) {
    putenv("{$k}={$v}");
}

if (!getenv('STST_TEST_OHNE_DB')) {
    TestDatenbank::aufbauen();
}
