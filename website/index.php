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
$backend = null;
foreach ($kandidaten as $pfad) {
    if (is_file($pfad . '/vendor/autoload.php') && is_file($pfad . '/config.php')) {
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
\Stolpersteine\Config\Config::load($backend . '/config.php');
date_default_timezone_set('Europe/Berlin');

(new \Stolpersteine\Website\App(__DIR__ . '/templates'))->run();
