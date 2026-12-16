<?php

declare(strict_types=1);

/**
 * Öffentliche Website – Einstieg für alle Seiten (serverseitig gerendert).
 *
 * Produktion: stst/index.php, Backend unter stst/api/ (vendor, src, config.php)
 * Entwicklung: website/index.php, Backend unter ../backend/
 */

$kandidaten = [
    __DIR__ . '/api',          // Produktion
    __DIR__ . '/../backend',   // Entwicklung
];
// STST_CONFIG: abweichende Konfigurationsdatei, nur für die automatisierten Tests
$config  = getenv('STST_CONFIG') ?: null;
$backend = null;
foreach ($kandidaten as $pfad) {
    if (is_file($pfad . '/vendor/autoload.php') && ($config !== null || is_file($pfad . '/config.php'))) {
        $backend = $pfad;
        break;
    }
}
if ($backend === null) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Die Website ist gerade nicht verfügbar.';
    exit;
}

require $backend . '/vendor/autoload.php';
\Stolpersteine\Config\Config::load($config ?? $backend . '/config.php');
date_default_timezone_set('Europe/Berlin');

(new \Stolpersteine\Website\App(__DIR__ . '/templates'))->run();
