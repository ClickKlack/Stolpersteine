<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Lesender Zugriff auf Wikimedia Commons für den Abgleich vor einem Upload:
 *  - exakt:      gleiche Datei (SHA-1) schon auf Commons?
 *  - inhaltlich: Dateien zur Person / Adresse in der Stolperstein-Kategorie der Stadt
 *
 * Kandidaten kommen immer mit Vorschaubild, Lizenz und Autor (eine API-Abfrage je Suche).
 */
class CommonsService
{
    private const API          = 'https://commons.wikimedia.org/w/api.php';
    private const VORSCHAU     = 320;
    private const MAX_JE_SUCHE = 20;

    private ?string $stadt = null;

    /** Dateien auf Commons mit genau diesem Inhalt */
    public function sha1Suche(string $sha1): array
    {
        if (!preg_match('/^[0-9a-f]{40}$/', $sha1)) {
            return [];
        }
        return $this->abfrage([
            'generator' => 'allimages',
            'gaisha1'   => $sha1,
            'gailimit'  => 10,
        ]);
    }

    /** Bestimmte Dateien (Dateinamen wie in der DB); nicht vorhandene fehlen im Ergebnis */
    public function dateien(array $dateien): array
    {
        $titel = array_map(fn($d) => 'File:' . str_replace('_', ' ', rawurldecode($d)), array_filter($dateien));
        return $titel === [] ? [] : $this->abfrage(['titles' => implode('|', $titel)]);
    }

    /** Volltextsuche im Datei-Namensraum, Ergebnisse in Trefferreihenfolge */
    public function suche(string $suchbegriff, int $limit = self::MAX_JE_SUCHE): array
    {
        $suchbegriff = trim($suchbegriff);
        if ($suchbegriff === '') {
            return [];
        }
        return $this->abfrage([
            'generator'    => 'search',
            'gsrsearch'    => $suchbegriff,
            'gsrnamespace' => 6,
            'gsrlimit'     => $limit,
        ]);
    }

    /** Kategorie der Stolpersteine der Stadt, für deepcat-Suchen */
    public function kategorie(): string
    {
        return 'Stolpersteine in ' . $this->stadt();
    }

    public function stadt(): string
    {
        if ($this->stadt === null) {
            $stmt = Database::connection()->prepare("SELECT wert FROM konfiguration WHERE schluessel = 'stadt_name' LIMIT 1");
            $stmt->execute();
            $this->stadt = (string) ($stmt->fetchColumn() ?: 'Magdeburg');
        }
        return $this->stadt;
    }

    /** Commons-Titel "File:Foo bar.jpg" → Dateiname wie in der DB gespeichert ("Foo_bar.jpg") */
    public static function dateiname(string $titel): string
    {
        return str_replace(' ', '_', preg_replace('/^(File|Datei):/i', '', $titel));
    }

    /** Vergleichsform für Dateinamen (Leerzeichen/Unterstrich, erster Buchstabe groß wie bei MediaWiki) */
    public static function vergleichsname(string $datei): string
    {
        $n = trim(str_replace('_', ' ', rawurldecode($datei)));
        return mb_strtoupper(mb_substr($n, 0, 1)) . mb_substr($n, 1);
    }

    /**
     * Wo wird die Datei in der App schon verwendet? (Stolpersteine und Verlegeort-Fotos)
     * @param string[] $dateien
     * @return array<string, array> Vergleichsname → [{typ, id, name}]
     */
    public function verwendungen(array $dateien): array
    {
        if ($dateien === []) {
            return [];
        }
        $namen = array_values(array_unique(array_map([self::class, 'vergleichsname'], $dateien)));
        $platz = implode(',', array_fill(0, count($namen), '?'));
        $pdo   = Database::connection();

        $ergebnis = [];
        $stmt = $pdo->prepare(
            "SELECT s.id, s.wikimedia_commons,
                    IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), CONCAT_WS(' ', p.vorname, p.nachname)) AS name
             FROM stolpersteine s LEFT JOIN personen p ON p.id = s.person_id
             WHERE REPLACE(s.wikimedia_commons, '_', ' ') IN ($platz)"
        );
        $stmt->execute($namen);
        foreach ($stmt->fetchAll() as $r) {
            $ergebnis[self::vergleichsname($r['wikimedia_commons'])][] = ['typ' => 'stein', 'id' => (int) $r['id'], 'name' => $r['name']];
        }

        $stmt = $pdo->prepare(
            "SELECT f.id, f.verlegeort_id, f.wikimedia_commons, CONCAT_WS(' ', str.name, v.hausnummer_aktuell) AS name
             FROM verlegeort_fotos f
             JOIN verlegeorte v ON v.id = f.verlegeort_id
             LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             LEFT JOIN strassen str ON str.id = al.strasse_id
             WHERE REPLACE(f.wikimedia_commons, '_', ' ') IN ($platz)"
        );
        $stmt->execute($namen);
        foreach ($stmt->fetchAll() as $r) {
            $ergebnis[self::vergleichsname($r['wikimedia_commons'])][] = [
                'typ' => 'verlegeort_foto', 'id' => (int) $r['id'], 'verlegeort_id' => (int) $r['verlegeort_id'], 'name' => $r['name'],
            ];
        }
        return $ergebnis;
    }

    /** Eine Abfrage mit Generator + imageinfo; liefert Kandidaten in der Reihenfolge des Generators */
    private function abfrage(array $generator): array
    {
        $url = self::API . '?' . http_build_query($generator + [
            'action'                => 'query',
            'format'                => 'json',
            'formatversion'         => 2,
            'prop'                  => 'imageinfo',
            'iiprop'                => 'url|sha1|size|extmetadata|timestamp|user',
            'iiurlwidth'            => self::VORSCHAU,
            'iiextmetadatafilter'   => 'Artist|LicenseShortName|LicenseUrl|DateTimeOriginal|ImageDescription',
            'iiextmetadatalanguage' => 'de',
            // Das Wikimedia-CDN liefert gleiche Adressen bis zu 1 h aus dem Cache (maxage=0 allein
            // reicht nicht) – eine eben hochgeladene Datei wäre in der SHA-1-Suche dann unsichtbar.
            // requestid ist ein offizieller API-Parameter; ein eindeutiger Wert erzwingt eine frische Antwort.
            'maxage'                => 0,
            'smaxage'               => 0,
            'requestid'             => bin2hex(random_bytes(6)),
        ]);

        $json = HttpClient::get($url, 15);
        if ($json === false) {
            Logger::get()->error('Commons-API nicht erreichbar', ['abfrage' => $generator]);
            throw new FotoException('Wikimedia Commons ist nicht erreichbar.', 502);
        }
        $daten = json_decode($json, true);
        if (!is_array($daten)) {
            // z. B. "You are making too many requests to the API" (Drosselung) – nicht still als "keine Treffer" werten
            Logger::get()->warning('Commons-API: keine gültige Antwort', ['abfrage' => $generator, 'antwort' => mb_substr(trim($json), 0, 200)]);
            throw new FotoException(stripos($json, 'too many requests') !== false
                ? 'Commons drosselt gerade die Anfragen dieses Servers – bitte in einer Minute noch einmal versuchen.'
                : 'Unerwartete Antwort von Commons – bitte gleich noch einmal versuchen.', 503);
        }
        if (isset($daten['error'])) {
            Logger::get()->warning('Commons-API meldet Fehler', ['abfrage' => $generator, 'fehler' => $daten['error']]);
            throw new FotoException('Commons-Suche fehlgeschlagen: ' . ($daten['error']['info'] ?? 'unbekannter Fehler'), 502);
        }

        $seiten = $daten['query']['pages'] ?? [];
        usort($seiten, fn($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

        $kandidaten = [];
        foreach ($seiten as $seite) {
            $info = $seite['imageinfo'][0] ?? null;
            if ($info === null || ($seite['ns'] ?? 6) !== 6) {
                continue;
            }
            $meta = $info['extmetadata'] ?? [];
            $text = fn(string $k) => ($v = trim(html_entity_decode(strip_tags((string) ($meta[$k]['value'] ?? ''))))) !== '' ? $v : null;
            $kandidaten[] = [
                'datei'        => self::dateiname($seite['title']),
                'titel'        => preg_replace('/^File:/', '', $seite['title']),
                'seite'        => $info['descriptionurl'] ?? null,
                'vorschau'     => $info['thumburl'] ?? $info['url'] ?? null,
                'breite'       => $info['width'] ?? null,
                'hoehe'        => $info['height'] ?? null,
                'sha1'         => $info['sha1'] ?? null,
                'hochgeladen'  => $info['timestamp'] ?? null,
                'aufgenommen'  => $text('DateTimeOriginal'),
                'beschreibung' => ($b = $text('ImageDescription')) !== null ? mb_substr($b, 0, 300) : null,
                'autor'        => $text('Artist'),
                'lizenz_name'  => $text('LicenseShortName'),
                'lizenz_url'   => $text('LicenseUrl'),
                'hochgeladen_von' => $info['user'] ?? null,
            ];
        }
        Logger::get()->debug('Commons-Abfrage', ['abfrage' => $generator, 'treffer' => count($kandidaten)]);
        return $kandidaten;
    }
}
