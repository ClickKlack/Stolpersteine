<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\OeffentlichRepository;

/**
 * Front-Controller der öffentlichen Website (serverseitig gerenderte Seiten).
 */
final class App
{
    private View $view;

    public function __construct(private string $templateVerzeichnis)
    {
        $this->view = new View($templateVerzeichnis);
    }

    /** Routen: [Methode, Muster, Ziel] – Ziel ist [Klasse, Methode] */
    private function routen(): array
    {
        return [
            ['GET',  '#^/$#',                                   [Seiten::class, 'start']],
            ['GET',  '#^/stadtteile$#',                         [Seiten::class, 'stadtteile']],
            ['GET',  '#^/stadtteil/(?P<slug>[a-z0-9\-]+)$#',    [Seiten::class, 'stadtteil']],
            ['GET',  '#^/personen$#',                           [Seiten::class, 'personen']],
            ['GET',  '#^/orte$#',                               [Seiten::class, 'orte']],
            ['GET',  '#^/steine$#',                             [Seiten::class, 'steine']],
            ['GET',  '#^/ort/(?P<id>\d+)(?:-(?P<slug>[a-z0-9\-]*))?$#',   [Seiten::class, 'ort']],
            ['GET',  '#^/stein/(?P<id>\d+)(?:-(?P<slug>[a-z0-9\-]*))?$#', [Seiten::class, 'stein']],
            ['GET',  '#^/person/(?P<id>\d+)(?:-[^/]*)?$#',                 [Seiten::class, 'person']],
            ['GET',  '#^/suche$#',                              [Seiten::class, 'suche']],
            ['GET',  '#^/karte$#',                              [Seiten::class, 'karte']],
            ['GET',  '#^/ueber$#',                              [Seiten::class, 'ueber']],
            ['GET',  '#^/quellen$#',                            [Seiten::class, 'quellen']],
            ['GET',  '#^/impressum$#',                          [Seiten::class, 'impressum']],
            ['GET',  '#^/datenschutz$#',                        [Seiten::class, 'datenschutz']],
            ['GET',  '#^/hinweis$#',                            [Seiten::class, 'hinweis']],
            ['POST', '#^/hinweis$#',                            [Seiten::class, 'hinweisSenden']],
            ['GET',  '#^/bild/(?P<typ>stein|zuschnitt|ortfoto)/(?P<id>\d+)/(?P<groesse>\d+)$#', [Daten::class, 'bild']],
            ['GET',  '#^/daten/karte\.json$#',                  [Daten::class, 'karte']],
            ['GET',  '#^/daten/vorschlaege$#',                  [Daten::class, 'vorschlaege']],
            // POST: Standort nicht in der URL, damit er nicht in Zugriffsprotokollen des Webservers landet
            ['POST', '#^/daten/naehe$#',                        [Daten::class, 'naehe']],
            ['GET',  '#^/sitemap\.xml$#',                       [Daten::class, 'sitemap']],
            ['GET',  '#^/robots\.txt$#',                        [Daten::class, 'robots']],
            ['GET',  '#^/qr/ort/(?P<id>\d+)\.svg$#',            [Daten::class, 'qrOrt']],
        ];
    }

    public function run(): void
    {
        $methode = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($methode === 'HEAD') {
            $methode = 'GET';
        }
        $uri  = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $pfad = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        if ($pfad !== '/' && str_ends_with($pfad, '/')) {
            $this->senden(Antwort::weiter(rtrim($pfad, '/') . (($q = parse_url($uri, PHP_URL_QUERY)) ? '?' . $q : '')));
            return;
        }

        try {
            $antwort = $this->bearbeiten($methode, $pfad, $uri);
        } catch (NichtGefunden $e) {
            Logger::get()->info('Seite nicht gefunden', ['pfad' => $pfad, 'grund' => $e->getMessage()]);
            $antwort = $this->fehlerseite(404);
        } catch (\Throwable $e) {
            Logger::get()->error('Fehler auf der Website', ['pfad' => $pfad, 'fehler' => $e->getMessage(), 'datei' => $e->getFile() . ':' . $e->getLine()]);
            $antwort = $this->fehlerseite(500);
        }
        $this->senden($antwort);
    }

    private function bearbeiten(string $methode, string $pfad, string $uri): Antwort
    {
        $methodeErlaubt = false;
        foreach ($this->routen() as [$m, $muster, $ziel]) {
            if (!preg_match($muster, $pfad, $treffer)) {
                continue;
            }
            if ($m !== $methode) {
                $methodeErlaubt = true;
                continue;
            }
            $params = array_filter($treffer, 'is_string', ARRAY_FILTER_USE_KEY);
            [$klasse, $aktion] = $ziel;

            // Bilder und Formulare laufen am Seiten-Cache vorbei
            $cachePruefen = $methode === 'GET' && $klasse === Seiten::class && !in_array($aktion, ['suche', 'hinweis'], true);
            $cache = null;
            if ($cachePruefen || ($klasse === Daten::class && in_array($aktion, ['karte', 'sitemap'], true))) {
                $repo  = new OeffentlichRepository();
                $cache = new SeitenCache($repo->datenstand() . '|' . $repo->konfigStand() . '|' . $this->codeStand());
                $treffer = $cache->lesen($uri);
                if ($treffer !== null) {
                    Logger::get()->debug('Seite aus Cache', ['uri' => $uri]);
                    $treffer->kopf['X-Cache'] = 'HIT';
                    return $treffer;
                }
            }

            $controller = new $klasse($this->view);
            $antwort    = $controller->$aktion($params);

            if ($cache !== null && $antwort->cachebar && $antwort->status === 200) {
                $cache->schreiben($uri, $antwort);
            }
            return $antwort;
        }
        if ($methodeErlaubt) {
            return new Antwort(405, 'Methode nicht erlaubt', ['Content-Type' => 'text/plain; charset=utf-8', 'Allow' => 'GET, POST'], false);
        }
        throw new NichtGefunden('Keine Route');
    }

    /** Änderungen an Templates oder Website-Code machen den Seiten-Cache ungültig */
    private function codeStand(): string
    {
        $dateien = array_merge(
            glob($this->templateVerzeichnis . '/*.php') ?: [],
            glob($this->templateVerzeichnis . '/*/*.php') ?: [],
            glob(__DIR__ . '/*.php') ?: [],
            [dirname(__DIR__) . '/Repository/OeffentlichRepository.php'],
        );
        $stand = 0;
        foreach ($dateien as $datei) {
            $stand = max($stand, (int) @filemtime($datei));
        }
        return (string) $stand;
    }

    private function fehlerseite(int $status): Antwort
    {
        try {
            $html = $this->view->seite('seiten/fehler', [
                'status'       => $status,
                'titel'        => $status === 404 ? 'Seite nicht gefunden' : 'Fehler',
                'beschreibung' => '',
                'kanonisch'    => null,
                'noindex'      => true,
            ]);
        } catch (\Throwable $e) {
            Logger::get()->error('Fehlerseite konnte nicht erzeugt werden', ['fehler' => $e->getMessage()]);
            $html = '<!DOCTYPE html><html lang="de"><meta charset="utf-8"><title>Fehler</title><p>Die Seite ist gerade nicht verfügbar.</p></html>';
        }
        return Antwort::html($html, $status, false);
    }

    private function senden(Antwort $antwort): void
    {
        http_response_code($antwort->status);
        $kopf = $antwort->kopf + [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy'        => 'strict-origin-when-cross-origin',
            'Permissions-Policy'     => 'geolocation=(self), camera=(), microphone=()',
            'X-Frame-Options'        => 'SAMEORIGIN',
        ];
        if (str_starts_with($kopf['Content-Type'] ?? '', 'text/html')) {
            // Alpine.js wertet Ausdrücke mit new Function aus → 'unsafe-eval'
            $kopf['Content-Security-Policy'] = "default-src 'self'; script-src 'self' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data: https://tile.openstreetmap.org https://*.tile.openstreetmap.org; connect-src 'self'; "
                . "font-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'";
            $kopf['Cache-Control'] ??= $antwort->cachebar ? 'public, max-age=300' : 'no-cache';
        }
        foreach ($kopf as $name => $wert) {
            header($name . ': ' . $wert);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $antwort->inhalt;
        }
    }
}
