<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Api\WebsiteHandler;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\OeffentlichRepository;

/**
 * Bilder, JSON für die interaktiven Teile (Karte, Vorschläge, Nähe), Sitemap, robots.txt, QR-Codes.
 */
final class Daten
{
    private OeffentlichRepository $repo;

    public function __construct(private View $view)
    {
        $this->repo = new OeffentlichRepository();
    }

    public function bild(array $p): never
    {
        (new BildService())->ausliefern($p['typ'], (int) $p['id'], (int) $p['groesse']);
    }

    /** Alle Orte für die Karte (kompakt) */
    public function karte(array $p): Antwort
    {
        $orte = array_map(fn($o) => [
            'id'    => (int) $o['id'],
            'lat'   => (float) $o['lat'],
            'lon'   => (float) $o['lon'],
            'titel' => Format::adresse($o),
            'teil'  => $o['stadtteil'],
            'n'     => (int) $o['steine'],
            's'     => (int) $o['schwellen'],
            'namen' => $o['namen'],
            'url'   => Links::ort($o),
        ], $this->repo->karte());
        Logger::get()->debug('Kartendaten', ['orte' => count($orte)]);
        return Antwort::json($orte, true, 600);
    }

    /** Vorschläge beim Tippen in der Suche */
    public function vorschlaege(array $p): Antwort
    {
        if (!Formularschutz::rate('vorschlag', 60)) {
            Logger::get()->warning('Vorschläge: Ratenbegrenzung erreicht');
            return new Antwort(429, '{"fehler":"Zu viele Anfragen"}', ['Content-Type' => 'application/json; charset=utf-8', 'Retry-After' => '60'], false);
        }
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
        if (mb_strlen($q) < 2) {
            return Antwort::json([]);
        }
        $daten = $this->repo->vorschlaege($q);
        $liste = [];
        foreach ($daten['personen'] as $s) {
            $url = isset($this->repo->personenMitSeite()[(int) $s['person_id']]) ? Links::person($s) : Links::stein($s);
            $liste[] = ['typ' => 'Person', 'text' => Format::name($s), 'zusatz' => Format::lebensdaten($s), 'url' => $url];
        }
        foreach ($daten['schwellen'] as $s) {
            $liste[] = ['typ' => 'Stolperschwelle', 'text' => $s['bezeichnung'], 'zusatz' => Format::adresse($s), 'url' => Links::stein($s)];
        }
        foreach ($daten['strassen'] as $s) {
            $liste[] = [
                'typ' => 'Straße', 'text' => $s['strasse'], 'zusatz' => mz((int) $s['orte'], 'Verlegeort', 'Verlegeorte'),
                'url' => (int) $s['orte'] === 1 ? '/ort/' . (int) $s['ort_id'] : '/suche?q=' . rawurlencode($s['strasse']),
            ];
        }
        foreach ($daten['stadtteile'] as $s) {
            $liste[] = ['typ' => 'Stadtteil', 'text' => $s['name'], 'zusatz' => '', 'url' => Links::stadtteil($s['name'])];
        }
        return Antwort::json($liste, false);
    }

    /** Nächstgelegene Orte zu einem Standort (wird nicht gespeichert oder protokolliert) */
    public function naehe(array $p): Antwort
    {
        if (!Formularschutz::rate('naehe', 30)) {
            return new Antwort(429, '{"fehler":"Zu viele Anfragen"}', ['Content-Type' => 'application/json; charset=utf-8', 'Retry-After' => '60'], false);
        }
        // Standort kommt per POST und wird weder gespeichert noch protokolliert
        $lat = filter_var($_POST['lat'] ?? null, FILTER_VALIDATE_FLOAT);
        $lon = filter_var($_POST['lon'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lon === false || abs($lat) > 90 || abs($lon) > 180) {
            return new Antwort(422, '{"fehler":"Ungültige Koordinaten"}', ['Content-Type' => 'application/json; charset=utf-8'], false);
        }
        $orte = array_map(fn($o) => [
            'titel'      => Format::adresse($o),
            'teil'       => $o['stadtteil'],
            'n'          => (int) $o['steine'],
            'familien'   => $o['familien'],
            'entfernung' => Format::entfernung((float) $o['entfernung']),
            'url'        => Links::ort($o),
        ], $this->repo->naehe((float) $lat, (float) $lon, 10, null, 20000));
        Logger::get()->debug('Nähe-Abfrage', ['treffer' => count($orte)]);
        return Antwort::json($orte, false);
    }

    public function sitemap(array $p): Antwort
    {
        $daten = $this->repo->sitemap();
        // [Pfad, geändert, Bild-Adresse]
        $urls  = [['/', null], ['/stadtteile', null], ['/personen', null], ['/orte', null], ['/steine', null], ['/karte', null], ['/quellen', null], ['/ueber', null]];
        foreach ($this->repo->stadtteile() as $st) {
            $urls[] = [Links::stadtteil($st['name']), null];
        }
        foreach ($daten['orte'] as $o) {
            $urls[] = [Links::ort($o), $o['geaendert']];
        }
        foreach ($daten['steine'] as $s) {
            $urls[] = [Links::stein($s), $s['geaendert'], Bilder::fuerStein($s)['gross'] ?? null];
        }
        foreach ($daten['personen'] as $p) {
            $urls[] = [Links::person($p), $p['geaendert']];
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        $bilder = 0;
        foreach ($urls as $u) {
            [$pfad, $geaendert] = $u;
            $bild = $u[2] ?? null;
            $bilder += $bild !== null ? 1 : 0;
            $xml .= '  <url><loc>' . htmlspecialchars(Links::absolut($pfad), ENT_XML1) . '</loc>'
                . ($geaendert ? '<lastmod>' . substr((string) $geaendert, 0, 10) . '</lastmod>' : '')
                . ($bild !== null ? '<image:image><image:loc>' . htmlspecialchars(Links::absolut($bild), ENT_XML1) . '</image:loc></image:image>' : '')
                . "</url>\n";
        }
        $xml .= "</urlset>\n";
        Logger::get()->info('Sitemap erzeugt', ['urls' => count($urls), 'bilder' => $bilder]);
        return Antwort::text($xml, 'application/xml');
    }

    public function robots(array $p): Antwort
    {
        return Antwort::text("User-agent: *\nDisallow: /suche\nDisallow: /hinweis\nDisallow: /daten/\nDisallow: /api/\nDisallow: /verwaltung/\n\nSitemap: " . Links::absolut('/sitemap.xml') . "\n");
    }

    /** QR-Code (SVG) mit Link auf die Ortsseite – für die Druckansicht */
    public function qrOrt(array $p): Antwort
    {
        $id = (int) $p['id'];
        if ($this->repo->ort($id) === null) {
            throw new NichtGefunden('Ort ' . $id);
        }
        $antwort = Antwort::text(WebsiteHandler::qrSvg(Links::absolut('/ort/' . $id)), 'image/svg+xml');
        $antwort->kopf['Cache-Control'] = 'public, max-age=86400';
        return $antwort;
    }
}
