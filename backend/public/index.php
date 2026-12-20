<?php

declare(strict_types=1);

// Fehler nur im Debug-Modus ausgeben
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once file_exists(__DIR__ . '/vendor/autoload.php')
    ? __DIR__ . '/vendor/autoload.php'
    : __DIR__ . '/../vendor/autoload.php';

use Stolpersteine\Config\Config;
use Stolpersteine\Config\Logger;
use Stolpersteine\Api\Router;
use Stolpersteine\Api\Response;

// Konfiguration laden (STST_CONFIG: abweichende Datei, nur für die automatisierten Tests)
Config::load(getenv('STST_CONFIG') ?: (file_exists(__DIR__ . '/config.php')
    ? __DIR__ . '/config.php'
    : __DIR__ . '/../config.php'));

// Nur JSON-Antworten
header('Content-Type: application/json; charset=utf-8');

// CORS für lokale Entwicklung
// Credentials (Cookies) erfordern eine explizite Origin statt Wildcard '*'
if (Config::get('app')['debug'] ?? false) {
    $allowedOrigins = Config::get('app')['cors_origins'] ?? [];
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (in_array($origin, $allowedOrigins, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
    }
}

// OPTIONS-Preflight sofort beantworten
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Pfad ermitteln (ohne Query-String)
$uri    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

// Führenden /api-Prefix entfernen
$path = preg_replace('#^/api#', '', $uri) ?: '/';

Logger::get()->debug('Eingehende Anfrage', ['method' => $method, 'path' => $path]);

// Routing
$router = new Router();

// Öffentliche API (kein Auth erforderlich) – vor allen anderen Routen registrieren
$router->add('GET', '/public/statistiken',       'Stolpersteine\Api\PublicHandler', 'statistiken');
$router->add('GET', '/public/stolpersteine',     'Stolpersteine\Api\PublicHandler', 'liste');
$router->add('GET', '/public/stolpersteine/{id}','Stolpersteine\Api\PublicHandler', 'detail');
$router->add('GET', '/public/suche',             'Stolpersteine\Api\PublicHandler', 'suche');

// Personen
$router->add('GET',    '/personen',        'Stolpersteine\Api\PersonenHandler', 'index');
$router->add('POST',   '/personen',        'Stolpersteine\Api\PersonenHandler', 'create');
$router->add('GET',    '/personen/{id}',   'Stolpersteine\Api\PersonenHandler', 'show');
$router->add('PUT',    '/personen/{id}',   'Stolpersteine\Api\PersonenHandler', 'update');
$router->add('DELETE', '/personen/{id}',   'Stolpersteine\Api\PersonenHandler', 'delete');
$router->add('POST',   '/personen/{id}/nachweise',       'Stolpersteine\Api\PersonenHandler', 'nachweisAnlegen');
$router->add('PUT',    '/personen/{id}/nachweise/{nid}', 'Stolpersteine\Api\PersonenHandler', 'nachweisAendern');
$router->add('DELETE', '/personen/{id}/nachweise/{nid}', 'Stolpersteine\Api\PersonenHandler', 'nachweisLoeschen');

// Verlegeorte
$router->add('GET',    '/verlegeorte',      'Stolpersteine\Api\VerlegeorteHandler', 'index');
$router->add('POST',   '/verlegeorte',      'Stolpersteine\Api\VerlegeorteHandler', 'create');
$router->add('GET',    '/verlegeorte/{id}', 'Stolpersteine\Api\VerlegeorteHandler', 'show');
$router->add('PUT',    '/verlegeorte/{id}', 'Stolpersteine\Api\VerlegeorteHandler', 'update');
$router->add('DELETE', '/verlegeorte/{id}', 'Stolpersteine\Api\VerlegeorteHandler', 'delete');
$router->add('PUT',    '/verlegeorte/{id}/lageplan', 'Stolpersteine\Api\VerlegeorteHandler', 'lageplan');
$router->add('PUT',    '/verlegeorte/{id}/raster',   'Stolpersteine\Api\VerlegeorteHandler', 'raster');

// Fotos am Verlegeort
$router->add('GET',    '/verlegeorte/{id}/fotos',              'Stolpersteine\Api\VerlegeortFotoHandler', 'index');
$router->add('POST',   '/verlegeorte/{id}/fotos',              'Stolpersteine\Api\VerlegeortFotoHandler', 'upload');
$router->add('POST',   '/verlegeorte/{id}/fotos/commons',      'Stolpersteine\Api\VerlegeortFotoHandler', 'createCommons');
$router->add('PUT',    '/verlegeort-fotos/{id}',               'Stolpersteine\Api\VerlegeortFotoHandler', 'update');
$router->add('DELETE', '/verlegeort-fotos/{id}',               'Stolpersteine\Api\VerlegeortFotoHandler', 'delete');
$router->add('POST',   '/verlegeort-fotos/{id}/upload',        'Stolpersteine\Api\VerlegeortFotoHandler', 'dateiHochladen');
$router->add('DELETE', '/verlegeort-fotos/{id}/datei',         'Stolpersteine\Api\VerlegeortFotoHandler', 'dateiLoeschen');
$router->add('POST',   '/verlegeort-fotos/{id}/commons-import','Stolpersteine\Api\VerlegeortFotoHandler', 'commonsImport');
$router->add('GET',    '/verlegeort-fotos/{id}/vergleich',     'Stolpersteine\Api\VerlegeortFotoHandler', 'vergleich');
$router->add('POST',   '/verlegeort-fotos/{id}/drehen',        'Stolpersteine\Api\VerlegeortFotoHandler', 'drehen');
$router->add('POST',   '/verlegeort-fotos/{id}/zuschneiden',   'Stolpersteine\Api\VerlegeortFotoHandler', 'zuschneiden');

// Stein-Extraktion aus einem Verlegeort-Foto
$router->add('GET',    '/verlegeorte/{id}/erfassung',           'Stolpersteine\Api\ZuschnittHandler', 'erfassungOrt');
$router->add('GET',    '/verlegeorte/{id}/zuschnitte.zip',      'Stolpersteine\Api\ZuschnittHandler', 'zipOrt');
$router->add('POST',   '/verlegeorte/{id}/inschriften',         'Stolpersteine\Api\ZuschnittHandler', 'inschriftenImportOrt');
$router->add('GET',    '/verlegeorte/{id}/zuordnung',           'Stolpersteine\Api\ZuschnittHandler', 'zuordnungOrt');
$router->add('POST',   '/verlegeorte/{id}/zuordnen',            'Stolpersteine\Api\ZuschnittHandler', 'zuordnenOrt');
$router->add('GET',    '/verlegeort-fotos/{id}/erfassung',      'Stolpersteine\Api\ZuschnittHandler', 'erfassung');
$router->add('GET',    '/verlegeort-fotos/{id}/bild',           'Stolpersteine\Api\ZuschnittHandler', 'bild');
$router->add('GET',    '/bilder/{typ}/{id}/{groesse}',          'Stolpersteine\Api\BildHandler', 'ausliefern');
$router->add('GET',    '/speicher',                             'Stolpersteine\Api\SpeicherHandler', 'uebersicht');
$router->add('GET',    '/speicher/vollbilder',                  'Stolpersteine\Api\SpeicherHandler', 'vollbilderPruefen');
$router->add('POST',   '/speicher/vollbilder/loeschen',         'Stolpersteine\Api\SpeicherHandler', 'vollbilderLoeschen');
$router->add('POST',   '/speicher/taeglich',                    'Stolpersteine\Api\SpeicherHandler', 'taeglich');
$router->add('GET',    '/speicher/spiegel',                     'Stolpersteine\Api\SpeicherHandler', 'spiegelPruefen');
$router->add('POST',   '/speicher/spiegel/loeschen',            'Stolpersteine\Api\SpeicherHandler', 'spiegelLoeschen');
$router->add('POST',   '/verlegeort-fotos/{id}/arbeitskopie',   'Stolpersteine\Api\ZuschnittHandler', 'arbeitskopie');
$router->add('POST',   '/verlegeort-fotos/{id}/zuschnitte',     'Stolpersteine\Api\ZuschnittHandler', 'speichern');
$router->add('GET',    '/verlegeort-fotos/{id}/zuschnitte.zip', 'Stolpersteine\Api\ZuschnittHandler', 'zip');
$router->add('POST',   '/verlegeort-fotos/{id}/inschriften',    'Stolpersteine\Api\ZuschnittHandler', 'inschriftenImport');
$router->add('GET',    '/verlegeort-fotos/{id}/zuordnung',      'Stolpersteine\Api\ZuschnittHandler', 'zuordnung');
$router->add('POST',   '/verlegeort-fotos/{id}/zuordnen',       'Stolpersteine\Api\ZuschnittHandler', 'zuordnen');
$router->add('POST',   '/verlegeort-fotos/{id}/zuschnitte/{zid}/foto-uebernehmen', 'Stolpersteine\Api\ZuschnittHandler', 'fotoUebernehmen');

// Stolpersteine
$router->add('GET',    '/stolpersteine',                          'Stolpersteine\Api\StolpersteineHandler', 'index');
$router->add('POST',   '/stolpersteine',                          'Stolpersteine\Api\StolpersteineHandler', 'create');
$router->add('GET',    '/stolpersteine/{id}',                     'Stolpersteine\Api\StolpersteineHandler', 'show');
$router->add('PUT',    '/stolpersteine/{id}',                     'Stolpersteine\Api\StolpersteineHandler', 'update');
$router->add('DELETE', '/stolpersteine/{id}',                     'Stolpersteine\Api\StolpersteineHandler', 'delete');
$router->add('POST',   '/stolpersteine/{id}/personen',            'Stolpersteine\Api\StolpersteineHandler', 'personVerknuepfen');
$router->add('PUT',    '/stolpersteine/{id}/personen/reihenfolge','Stolpersteine\Api\StolpersteineHandler', 'personenSortieren');
$router->add('DELETE', '/stolpersteine/{id}/personen/{personId}', 'Stolpersteine\Api\StolpersteineHandler', 'personLoesen');

// Fotos
// Commons-Abgleich (Stolperstein- und Verlegeort-Fotos), nur lesend bei Commons
$router->add('GET',    '/commons-abgleich/{ziel}/{id}',          'Stolpersteine\Api\CommonsHandler', 'abgleich');
$router->add('POST',   '/commons-abgleich/{ziel}/{id}',          'Stolpersteine\Api\CommonsHandler', 'uebernehmen');
$router->add('GET',    '/commons-upload/{ziel}/{id}',            'Stolpersteine\Api\CommonsHandler', 'uploadVorschau');
$router->add('POST',   '/commons-upload/{ziel}/{id}',            'Stolpersteine\Api\CommonsHandler', 'hochladen');
$router->add('POST',   '/commons-verweise/{id}',                 'Stolpersteine\Api\CommonsHandler', 'verweise');

$router->add('GET',    '/stolpersteine/{id}/foto/vergleich',      'Stolpersteine\Api\FotoHandler', 'vergleich');
$router->add('POST',   '/stolpersteine/{id}/foto/upload',         'Stolpersteine\Api\FotoHandler', 'upload');
$router->add('POST',   '/stolpersteine/{id}/foto/commons-import', 'Stolpersteine\Api\FotoHandler', 'commonsImport');
$router->add('DELETE', '/stolpersteine/{id}/foto',                'Stolpersteine\Api\FotoHandler', 'delete');
$router->add('POST',   '/stolpersteine/{id}/foto/drehen',         'Stolpersteine\Api\FotoHandler', 'drehen');
$router->add('POST',   '/stolpersteine/{id}/foto/zuschneiden',    'Stolpersteine\Api\FotoHandler', 'zuschneiden');

// Dokumente (Literal-Pfade vor {id} registrieren)
$router->add('GET',    '/dokumente',              'Stolpersteine\Api\DokumenteHandler', 'index');
$router->add('POST',   '/dokumente',              'Stolpersteine\Api\DokumenteHandler', 'create');
$router->add('GET',    '/dokumente/url-pruefung', 'Stolpersteine\Api\DokumenteHandler', 'urlPruefung');
$router->add('POST',   '/dokumente/url-check',         'Stolpersteine\Api\DokumenteHandler', 'urlCheck');
$router->add('POST',   '/dokumente/url-info',          'Stolpersteine\Api\DokumenteHandler', 'urlInfo');
$router->add('POST',   '/dokumente/refresh-dateinamen','Stolpersteine\Api\DokumenteHandler', 'refreshDateinamen');
$router->add('GET',    '/dokumente/{id}',         'Stolpersteine\Api\DokumenteHandler', 'show');
$router->add('PUT',    '/dokumente/{id}',         'Stolpersteine\Api\DokumenteHandler', 'update');
$router->add('GET',    '/dokumente/{id}/spiegel',   'Stolpersteine\Api\DokumenteHandler', 'spiegelDownload');
$router->add('POST',   '/dokumente/{id}/spiegel',   'Stolpersteine\Api\DokumenteHandler', 'spiegel');
$router->add('POST',   '/dokumente/{id}/text',      'Stolpersteine\Api\DokumenteHandler', 'text');
$router->add('POST',   '/dokumente/{id}/biografie', 'Stolpersteine\Api\DokumenteHandler', 'setBiografie');
$router->add('DELETE', '/dokumente/{id}',         'Stolpersteine\Api\DokumenteHandler', 'delete');

// Suche
$router->add('GET', '/suche', 'Stolpersteine\Api\SucheHandler', 'search');

// Wikipedia-Prüfung (Wikitext-Felder, Lemmata)
$router->add('POST', '/wikipedia/pruefen',        'Stolpersteine\Api\WikipediaHandler', 'pruefen');
$router->add('GET',  '/wikipedia/pruefen-bestand', 'Stolpersteine\Api\WikipediaHandler', 'pruefenBestand');

// Export
$router->add('GET', '/export/wikipedia/diff', 'Stolpersteine\Api\ExportHandler', 'diff');
$router->add('GET', '/export/osm/diff',       'Stolpersteine\Api\ExportHandler', 'osmDiff');
$router->add('GET', '/export/osm/datei',      'Stolpersteine\Api\ExportHandler', 'osmDatei');
$router->add('POST', '/export/osm/datei',     'Stolpersteine\Api\ExportHandler', 'osmDateiAuswahl');
$router->add('POST', '/export/osm/ids',       'Stolpersteine\Api\ExportHandler', 'osmIdsUebernehmen');
$router->add('GET', '/export/{format}',       'Stolpersteine\Api\ExportHandler', 'export');

// Wikidata-Abgleich (nur Admin)
$router->add('GET',    '/wikidata/abgleich',       'Stolpersteine\Api\WikidataHandler', 'abgleich');
$router->add('POST',   '/wikidata/uebernehmen',    'Stolpersteine\Api\WikidataHandler', 'uebernehmen');
$router->add('GET',    '/wikidata/akzeptiert',     'Stolpersteine\Api\WikidataHandler', 'akzeptiertListe');
$router->add('POST',   '/wikidata/akzeptieren',    'Stolpersteine\Api\WikidataHandler', 'akzeptieren');
$router->add('DELETE', '/wikidata/akzeptiert/{id}', 'Stolpersteine\Api\WikidataHandler', 'akzeptanzAufheben');

// Templates
// Änderungsprotokoll (nur Admin)
$router->add('GET', '/audit',          'Stolpersteine\Api\AuditHandler', 'index');
$router->add('GET', '/audit/optionen', 'Stolpersteine\Api\AuditHandler', 'optionen');
$router->add('GET', '/audit/wikipedia-stichtage', 'Stolpersteine\Api\AuditHandler', 'wikipediaStichtage');
$router->add('GET', '/audit/objekt/{typ}/{id}', 'Stolpersteine\Api\AuditHandler', 'objekt');

$router->add('GET', '/templates',      'Stolpersteine\Api\TemplateHandler', 'index');
$router->add('GET', '/templates/{id}', 'Stolpersteine\Api\TemplateHandler', 'show');
$router->add('PUT', '/templates/{id}', 'Stolpersteine\Api\TemplateHandler', 'update');

// Import
$router->add('POST', '/import/analyze', 'Stolpersteine\Api\ImportHandler', 'analyze');
$router->add('POST', '/import/preview', 'Stolpersteine\Api\ImportHandler', 'preview');
$router->add('POST', '/import/execute', 'Stolpersteine\Api\ImportHandler', 'execute');

// Adressen (Lookup für Autocomplete)
$router->add('GET',  '/adressen/strassen',   'Stolpersteine\Api\AdressenHandler', 'strassen');
$router->add('GET',  '/adressen/stadtteile', 'Stolpersteine\Api\AdressenHandler', 'stadtteile');
$router->add('POST', '/adressen/lokationen', 'Stolpersteine\Api\AdressenHandler', 'createLokation');

// Adressen (Verwaltung)
$router->add('GET',    '/adressen/staedte',              'Stolpersteine\Api\AdressenHandler', 'staedte');
$router->add('POST',   '/adressen/staedte',              'Stolpersteine\Api\AdressenHandler', 'createStadt');
$router->add('GET',    '/adressen/staedte/{id}',         'Stolpersteine\Api\AdressenHandler', 'showStadt');
$router->add('PUT',    '/adressen/staedte/{id}',         'Stolpersteine\Api\AdressenHandler', 'updateStadt');
$router->add('DELETE', '/adressen/staedte/{id}',         'Stolpersteine\Api\AdressenHandler', 'deleteStadt');

$router->add('GET',    '/adressen/alle-stadtteile',      'Stolpersteine\Api\AdressenHandler', 'alleStadtteile');
$router->add('POST',   '/adressen/alle-stadtteile',      'Stolpersteine\Api\AdressenHandler', 'createStadtteil');
$router->add('GET',    '/adressen/alle-stadtteile/{id}', 'Stolpersteine\Api\AdressenHandler', 'showStadtteil');
$router->add('PUT',    '/adressen/alle-stadtteile/{id}', 'Stolpersteine\Api\AdressenHandler', 'updateStadtteil');
$router->add('DELETE', '/adressen/alle-stadtteile/{id}', 'Stolpersteine\Api\AdressenHandler', 'deleteStadtteil');

$router->add('GET',    '/adressen/alle-strassen',        'Stolpersteine\Api\AdressenHandler', 'alleStrassen');
$router->add('POST',   '/adressen/alle-strassen',        'Stolpersteine\Api\AdressenHandler', 'createStrasse');
$router->add('GET',    '/adressen/alle-strassen/{id}',   'Stolpersteine\Api\AdressenHandler', 'showStrasse');
$router->add('PUT',    '/adressen/alle-strassen/{id}',   'Stolpersteine\Api\AdressenHandler', 'updateStrasse');
$router->add('DELETE', '/adressen/alle-strassen/{id}',   'Stolpersteine\Api\AdressenHandler', 'deleteStrasse');

$router->add('GET',    '/adressen/alle-plz',             'Stolpersteine\Api\AdressenHandler', 'allePlz');
$router->add('POST',   '/adressen/alle-plz',             'Stolpersteine\Api\AdressenHandler', 'createPlz');
$router->add('GET',    '/adressen/alle-plz/{id}',        'Stolpersteine\Api\AdressenHandler', 'showPlz');
$router->add('PUT',    '/adressen/alle-plz/{id}',        'Stolpersteine\Api\AdressenHandler', 'updatePlz');
$router->add('DELETE', '/adressen/alle-plz/{id}',        'Stolpersteine\Api\AdressenHandler', 'deletePlz');

$router->add('GET',    '/adressen/alle-lokationen',      'Stolpersteine\Api\AdressenHandler', 'alleLokationen');
$router->add('POST',   '/adressen/alle-lokationen',      'Stolpersteine\Api\AdressenHandler', 'createLokationDirect');
$router->add('PUT',    '/adressen/alle-lokationen/{id}', 'Stolpersteine\Api\AdressenHandler', 'updateLokation');
$router->add('DELETE', '/adressen/alle-lokationen/{id}', 'Stolpersteine\Api\AdressenHandler', 'deleteLokation');

// Dashboard
$router->add('GET', '/dashboard/statistiken', 'Stolpersteine\Api\DashboardHandler', 'statistiken');

// Konfiguration
$router->add('GET', '/konfiguration', 'Stolpersteine\Api\KonfigurationHandler', 'index');
$router->add('GET', '/konfiguration/details', 'Stolpersteine\Api\KonfigurationHandler', 'details');
$router->add('PUT', '/konfiguration', 'Stolpersteine\Api\KonfigurationHandler', 'update');

// Verwaltung der öffentlichen Website
$router->add('GET',    '/website/pruefliste',    'Stolpersteine\Api\WebsiteHandler', 'pruefliste');
$router->add('GET',    '/website/lizenzen',      'Stolpersteine\Api\WebsiteHandler', 'lizenzenOffen');
$router->add('POST',   '/website/lizenzen',      'Stolpersteine\Api\WebsiteHandler', 'lizenzenNachladen');
$router->add('GET',    '/website/quellen',       'Stolpersteine\Api\WebsiteHandler', 'quellen');
$router->add('POST',   '/website/quellen',       'Stolpersteine\Api\WebsiteHandler', 'quelleAnlegen');
$router->add('PUT',    '/website/quellen/{id}',  'Stolpersteine\Api\WebsiteHandler', 'quelleAendern');
$router->add('DELETE', '/website/quellen/{id}',  'Stolpersteine\Api\WebsiteHandler', 'quelleLoeschen');
$router->add('GET',    '/website/hinweise',      'Stolpersteine\Api\WebsiteHandler', 'hinweise');
$router->add('PUT',    '/website/hinweise/{id}', 'Stolpersteine\Api\WebsiteHandler', 'hinweisStatus');
$router->add('GET',    '/website/qrcode/{id}',   'Stolpersteine\Api\WebsiteHandler', 'qrcode');
$router->add('GET',    '/website/bilder',                'Stolpersteine\Api\WebsiteHandler', 'bilder');
$router->add('PUT',    '/website/startbild',             'Stolpersteine\Api\WebsiteHandler', 'startbildSetzen');
$router->add('PUT',    '/website/stadtteile/{id}/foto',  'Stolpersteine\Api\WebsiteHandler', 'stadtteilFotoSetzen');

// Auth
$router->add('POST', '/auth/login',              'Stolpersteine\Api\AuthHandler', 'login');
$router->add('POST', '/auth/logout',             'Stolpersteine\Api\AuthHandler', 'logout');
$router->add('GET',  '/auth/me',                 'Stolpersteine\Api\AuthHandler', 'me');
$router->add('GET',  '/auth/profil',            'Stolpersteine\Api\AuthHandler', 'profil');
$router->add('PUT',  '/auth/profil',            'Stolpersteine\Api\AuthHandler', 'profilAktualisieren');
$router->add('POST', '/auth/passwort-vergessen', 'Stolpersteine\Api\AuthHandler', 'passwortVergessen');
$router->add('POST', '/auth/passwort-reset',     'Stolpersteine\Api\AuthHandler', 'passwortReset');

// Benutzer (nur Admin)
$router->add('GET',    '/benutzer',             'Stolpersteine\Api\BenutzerHandler', 'index');
$router->add('POST',   '/benutzer',                     'Stolpersteine\Api\BenutzerHandler', 'create');
$router->add('GET',    '/benutzer/{id}/audit',          'Stolpersteine\Api\BenutzerHandler', 'audit');
$router->add('POST',   '/benutzer/{id}/passwort-reset', 'Stolpersteine\Api\BenutzerHandler', 'passwortResetSenden');
$router->add('GET',    '/benutzer/{id}',        'Stolpersteine\Api\BenutzerHandler', 'show');
$router->add('PUT',    '/benutzer/{id}',        'Stolpersteine\Api\BenutzerHandler', 'update');
$router->add('DELETE', '/benutzer/{id}',        'Stolpersteine\Api\BenutzerHandler', 'delete');

// Request dispatchen
try {
    $router->dispatch($method, $path);
} catch (\Throwable $e) {
    Logger::get()->error('Unbehandelter Ausnahmefehler', [
        'exception' => get_class($e),
        'message'   => $e->getMessage(),
        'file'      => $e->getFile(),
        'line'      => $e->getLine(),
    ]);
    $debug = Config::get('app')['debug'] ?? false;
    Response::error(
        'Interner Serverfehler.',
        500,
        $debug ? ['message' => $e->getMessage(), 'trace' => $e->getTraceAsString()] : []
    );
}
