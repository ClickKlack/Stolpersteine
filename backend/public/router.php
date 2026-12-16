<?php

$uri  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Uploads werden nicht direkt ausgeliefert (wie in der Produktion, uploads/.htaccess):
// Fotos nur angemeldet über GET /api/bilder/{typ}/{id}/{groesse|original}, öffentlich über die Website (/bild/…)
if (str_starts_with($uri, '/uploads/')) {
    http_response_code(404);
    exit;
}

// Statische Dateien aus public/ direkt ausliefern
if (is_file(__DIR__ . $uri)) {
    return false;
}

// Alles andere → index.php (API-Router)
require __DIR__ . '/index.php';
