<?php

/**
 * Router für den PHP-Entwicklungsserver:
 *   php -S localhost:8002 -t website website/router.php
 * Vorhandene Dateien unter assets/ direkt ausliefern, alles andere an index.php.
 */

$pfad = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($pfad) && str_starts_with($pfad, '/assets/') && is_file(__DIR__ . $pfad)) {
    return false;
}
if ($pfad === '/favicon.ico' && is_file(__DIR__ . '/favicon.ico')) {
    return false;
}
require __DIR__ . '/index.php';
