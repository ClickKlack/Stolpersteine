<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Database;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Repository\VerlegeortRepository;

/**
 * Vorschlag für einen Commons-Upload: Dateiname, Beschreibungsseite (Wikitext) und Kategorien,
 * im Stil der vorhandenen Stolperstein-Dateien der Stadt:
 *   {{Information}} mit {{own}}, Objekt-Koordinaten, {{self|cc-by-sa-4.0}},
 *   Ausschnitte: {{Extracted from|Gesamtbild}} in source, Gesamtbild: {{Image extracted|…}} in other versions,
 *   Kategorien „Stolpersteine in Stadt-Stadtteil“, „Jahr in Stadt“, Straße (von Nachbardateien), „Nachname (surname)“.
 * Kategorien werden nur vorgeschlagen, wenn es sie auf Commons gibt.
 */
class CommonsBeschreibungService
{
    private const TYP_TEXT = ['steine' => '', 'lage' => 'Lage', 'umgebung' => 'Umgebung', 'sonstig' => ''];

    private CommonsUploadService $commons;
    private FotoService $fotoService;
    private string $stadt;
    private array $cfg;

    public function __construct(CommonsUploadService $commons, string $stadt)
    {
        $this->commons     = $commons;
        $this->fotoService = new FotoService();
        $this->stadt       = $stadt;
        $this->cfg         = CommonsUploadService::konfiguration();
    }

    /** @return array{dateiname, text, kommentar, kategorien: array, hinweise: array} */
    public function stein(int $id): array
    {
        $s = (new StolpersteinRepository())->findById($id);
        $pdo = Database::connection();
        // Stolperschwelle: keine Person, benannt nach der Bezeichnung
        $schwelle = ($s['typ'] ?? 'stein') === 'schwelle';
        $person   = [];
        if (!$schwelle) {
            $p = $pdo->prepare('SELECT titel, vorname, nachname, geburtsname FROM personen WHERE id = ?');
            $p->execute([$s['person_id']]);
            $person = $p->fetch() ?: [];
        }

        // Herkunft: Zuschnitt aus einem Verlegeort-Foto? Nur wenn das Steinfoto genau dieser Zuschnitt ist –
        // ein später selbst hochgeladenes Steinfoto hat mit dem Gesamtbild nichts zu tun
        $q = $pdo->prepare(
            'SELECT f.aufnahme_datum, f.wikimedia_commons, z.dateipfad FROM verlegeort_foto_zuschnitte z
             JOIN verlegeort_fotos f ON f.id = z.verlegeort_foto_id
             WHERE z.stolperstein_id = ? AND z.dateipfad IS NOT NULL ORDER BY z.geaendert_am DESC LIMIT 1'
        );
        $q->execute([$id]);
        $quelle = $q->fetch() ?: null;
        if ($quelle !== null) {
            $sha = $this->fotoService->sha1Lokal($s['foto_pfad'] ?: null);
            if ($sha === null || $sha !== $this->fotoService->sha1Lokal($quelle['dateipfad'])) {
                $quelle = null;
            }
        }

        $hinweise = [];
        $datum = $s['foto_aufnahme_datum'] ?? $quelle['aufnahme_datum'] ?? null;
        if ($datum === null && $s['foto_pfad']) {
            $datum = $this->fotoService->exifLesen($s['foto_pfad'])['aufnahme_datum'] ?? null;
        }
        if ($datum === null) {
            $hinweise[] = 'Aufnahmedatum unbekannt – bitte in der Beschreibung bei „date“ eintragen.';
        }

        $name    = trim(implode(' ', array_filter([$person['titel'] ?? null, $person['vorname'] ?? null, $person['nachname'] ?? null])));
        $adresse = trim(($s['strasse_aktuell'] ?? '') . ' ' . ($s['hausnummer_aktuell'] ?? ''));
        $ort     = $this->ortText($s['stadtteil'] ?? null);
        $geb     = !empty($person['geburtsname']) ? ', geb. ' . $person['geburtsname'] : '';

        $inschrift = trim((string) ($s['inschrift'] ?? ''));
        $inschriftText = $inschrift !== '' ? '<br>Inschrift: ' . $this->wiki(implode(' – ', array_map('trim', explode("\n", $inschrift)))) : '';
        if ($schwelle) {
            $name = trim((string) ($s['bezeichnung'] ?? ''));
            $de = "Stolperschwelle {$name}, {$adresse}, {$ort}" . $inschriftText;
            $en = "Stolperschwelle (memorial threshold) {$name}, {$adresse}, {$this->stadt}, Germany";
        } else {
            $de = "Stolperstein für {$name}{$geb}, {$adresse}, {$ort}" . $inschriftText;
            $en = "Stolperstein for {$name}, {$adresse}, {$this->stadt}, Germany";
        }

        $lat = $s['lat_override'] ?? $s['lat'] ?? null;
        $lon = $s['lon_override'] ?? $s['lon'] ?? null;

        $kategorien = $this->kategorien(
            $s['stadtteil'] ?? null, $datum, $this->strasseId((int) $s['verlegeort_id']), $s['strasse_aktuell'] ?? '',
            $person['nachname'] ?? null, $schwelle ? null : $name, $schwelle
        );

        $text = $this->seite([
            'de'      => $de,
            'en'      => $en,
            'datum'   => $datum,
            // Ausschnitt aus einem Gesamtbild auf Commons: Herkunft mit {{Extracted from}} in |source=
            'herkunft' => !empty($quelle['wikimedia_commons']) ? '{{Extracted from|' . str_replace('_', ' ', $quelle['wikimedia_commons']) . '}}' : null,
            'andere'  => '',
            'osm'     => $s['osm_id'] ?? null,
            'objekt'  => [$lat, $lon],
            'kamera'  => null,
        ], $kategorien);

        $muster = $schwelle
            ? ($this->cfg['dateiname_schwelle'] ?? 'Stolperschwelle {stadt} {strasse} {hausnummer} {name}')
            : ($this->cfg['dateiname_stein'] ?? 'Stolperstein {stadt} {strasse} {hausnummer} {name}');
        $dateiname = $this->dateiname($muster, [
            'stadt' => $this->stadt, 'stadtteil' => $s['stadtteil'] ?? '', 'strasse' => $s['strasse_aktuell'] ?? '',
            'hausnummer' => $s['hausnummer_aktuell'] ?? '',
            'name' => $schwelle ? $name : trim(($person['vorname'] ?? '') . ' ' . ($person['nachname'] ?? '')),
            'vorname' => $person['vorname'] ?? '', 'nachname' => $person['nachname'] ?? '',
        ], $s['foto_pfad']);

        return [
            'dateiname'  => $dateiname,
            'text'       => $text,
            'kommentar'  => ($schwelle ? "Stolperschwelle {$name}" : "Stolperstein für {$name}") . ", {$adresse}, {$this->stadt}",
            'kategorien' => $kategorien,
            'hinweise'   => $hinweise,
        ];
    }

    public function verlegeortFoto(int $id): array
    {
        $f   = (new VerlegeortFotoRepository())->findById($id);
        $ort = (new VerlegeortRepository())->findById((int) $f['verlegeort_id']) ?? [];
        $pdo = Database::connection();

        // Personen: aus den Zuschnitten dieses Fotos, sonst alle Steine am Ort
        $q = $pdo->prepare(
            "SELECT DISTINCT IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), CONCAT_WS(' ', p.titel, p.vorname, p.nachname)) AS name,
                    -- nur eigene Zuschnitte dieses Fotos, die schon auf Commons liegen, sind „andere Versionen“
                    IF(s.foto_eigenes = 1 AND s.foto_pfad IS NOT NULL, s.wikimedia_commons, NULL) AS wikimedia_commons
             FROM verlegeort_foto_zuschnitte z JOIN stolpersteine s ON s.id = z.stolperstein_id LEFT JOIN personen p ON p.id = s.person_id
             WHERE z.verlegeort_foto_id = ? ORDER BY z.reihenfolge"
        );
        $q->execute([$id]);
        $steine = $q->fetchAll();
        if ($steine === []) {
            $q = $pdo->prepare(
                "SELECT IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), CONCAT_WS(' ', p.titel, p.vorname, p.nachname)) AS name, NULL AS wikimedia_commons
                 FROM stolpersteine s LEFT JOIN personen p ON p.id = s.person_id WHERE s.verlegeort_id = ? ORDER BY s.pos_y, s.pos_x, p.nachname"
            );
            $q->execute([(int) $f['verlegeort_id']]);
            $steine = $q->fetchAll();
        }
        $namen = array_column($steine, 'name');

        $hinweise = [];
        $datum = $f['aufnahme_datum'] ?? null;
        if ($datum === null) {
            $hinweise[] = 'Aufnahmedatum unbekannt – bitte in der Beschreibung bei „date“ eintragen.';
        }

        $adresse = trim(($ort['strasse_aktuell'] ?? '') . ' ' . ($ort['hausnummer_aktuell'] ?? ''));
        $ortText = $this->ortText($ort['stadtteil'] ?? null);
        $art     = ($f['typ'] ?? 'steine') === 'lage' ? 'Lage der Stolpersteine' : 'Stolpersteine';
        $fuer    = $namen !== [] ? ' für ' . $this->aufzaehlung($namen) : '';
        $zusatz  = !empty($f['beschreibung']) ? '<br>' . $this->wiki($f['beschreibung']) : '';
        $de = "{$art}{$fuer}, {$adresse}, {$ortText}{$zusatz}";
        $en = 'Stolpersteine' . ($namen !== [] ? ' for ' . $this->aufzaehlung($namen, 'and') : '') . ", {$adresse}, {$this->stadt}, Germany";

        // Einzelbilder (Zuschnitte), die schon auf Commons sind, mit {{Image extracted}} in „other versions“
        $einzel = array_values(array_unique(array_map(fn($d) => str_replace('_', ' ', $d), array_filter(array_column($steine, 'wikimedia_commons')))));
        $andere = $einzel !== [] ? ['{{Image extracted|' . implode('|', $einzel) . '}}'] : [];

        $kategorien = $this->kategorien($ort['stadtteil'] ?? null, $datum, $this->strasseId((int) $f['verlegeort_id']), $ort['strasse_aktuell'] ?? '', null, null);

        $text = $this->seite([
            'de'     => $de,
            'en'     => $en,
            'datum'  => $datum,
            'andere' => implode('<br>', $andere),
            'osm'    => null,
            'objekt' => [$ort['lat'] ?? null, $ort['lon'] ?? null],
            'kamera' => $f['lat'] !== null && $f['lon'] !== null ? [$f['lat'], $f['lon']] : null,
        ], $kategorien);

        $typText   = self::TYP_TEXT[$f['typ'] ?? 'steine'] ?? '';
        $dateiname = $this->dateiname($this->cfg['dateiname_ort'] ?? 'Stolpersteine {stadt} {strasse} {hausnummer} {typ}', [
            'stadt' => $this->stadt, 'stadtteil' => $ort['stadtteil'] ?? '', 'strasse' => $ort['strasse_aktuell'] ?? '',
            'hausnummer' => $ort['hausnummer_aktuell'] ?? '', 'typ' => $typText,
        ], $f['foto_pfad']);

        return [
            'dateiname'  => $dateiname,
            'text'       => $text,
            'kommentar'  => "{$art}, {$adresse}, {$this->stadt}",
            'kategorien' => $kategorien,
            'hinweise'   => $hinweise,
        ];
    }

    /** Dateiname bereinigen (für Eingaben des Nutzers) */
    public static function dateinameBereinigen(string $name, string $endung): string
    {
        $name = preg_replace('/\.(jpe?g|png|webp|tiff?)$/i', '', trim($name));
        $name = preg_replace('/[#<>\[\]|{}\/:\\\\]+/u', ' ', $name);
        $name = trim(preg_replace('/\s+/u', ' ', $name), " .-_");
        return $name === '' ? '' : $name . '.' . $endung;
    }

    public static function endung(?string $pfad): string
    {
        $e = strtolower(pathinfo((string) $pfad, PATHINFO_EXTENSION));
        return $e === 'jpeg' || $e === '' ? 'jpg' : $e;
    }

    // ----- intern ------------------------------------------------------

    private function seite(array $d, array $kategorien): string
    {
        $autor  = $this->cfg['autor'] ?? (($u = CommonsUploadService::benutzer()) ? "[[User:{$u}|{$u}]]" : '');
        $lizenz = $this->cfg['lizenz'] ?? '{{self|cc-by-sa-4.0}}';
        $datum  = $d['datum'] ? '{{According to EXIF data|' . substr($d['datum'], 0, 10) . '}}' : '';

        $z   = [];
        $z[] = '=={{int:filedesc}}==';
        $z[] = '{{Information';
        $z[] = '|description={{de|1=' . $d['de'] . '}}';
        $z[] = '{{en|1=' . $d['en'] . '}}';
        $z[] = '|date=' . $datum;
        $z[] = '|source={{own}}' . (!empty($d['herkunft']) ? '<br>' . $d['herkunft'] : '');
        $z[] = '|author=' . $autor;
        $z[] = '|other versions=' . $d['andere'];
        if (!empty($d['osm'])) {
            $z[] = '|other fields={{OSMLink|type=node|OSM_ID=' . (int) $d['osm'] . '}}';
        }
        $z[] = '}}';
        [$lat, $lon] = $d['objekt'];
        if ($lat !== null && $lon !== null) {
            $z[] = '{{Object location|' . $this->koord($lat) . '|' . $this->koord($lon) . '}}';
        }
        if ($d['kamera']) {
            $z[] = '{{Location|' . $this->koord($d['kamera'][0]) . '|' . $this->koord($d['kamera'][1]) . '}}';
        }
        $z[] = '';
        $z[] = '=={{int:license-header}}==';
        $z[] = $lizenz;
        $z[] = '';
        foreach ($kategorien as $k) {
            if ($k['existiert']) {
                $z[] = '[[' . $k['titel'] . ']]';
            }
        }
        return implode("\n", $z) . "\n";
    }

    /** Kategorie-Vorschläge mit Existenzprüfung: [{titel, existiert, grund}] */
    private function kategorien(?string $stadtteil, ?string $datum, ?int $strasseId, string $strasse, ?string $nachname, ?string $name, bool $schwelle = false): array
    {
        $vorschlaege = [];
        if ($schwelle) {
            $vorschlaege[] = ['titel' => 'Category:Stolperschwellen in ' . $this->stadt, 'grund' => 'Stolperschwelle',
                              'ersatz' => 'Category:Stolperschwellen in Germany'];
        }
        $stadtKat = 'Category:Stolpersteine in ' . $this->stadt;
        if ($stadtteil) {
            $vorschlaege[] = ['titel' => $stadtKat . '-' . $stadtteil, 'grund' => 'Stadtteil', 'ersatz' => $stadtKat];
        } else {
            $vorschlaege[] = ['titel' => $stadtKat, 'grund' => 'Stadt'];
        }
        if ($datum) {
            $vorschlaege[] = ['titel' => 'Category:' . substr($datum, 0, 4) . ' in ' . $this->stadt, 'grund' => 'Aufnahmejahr'];
        }
        foreach ($this->strassenKategorien($strasseId, $strasse) as $k) {
            $vorschlaege[] = ['titel' => $k, 'grund' => 'Straße (wie bei anderen Fotos der Straße)'];
        }
        if ($nachname) {
            $vorschlaege[] = ['titel' => 'Category:' . $nachname . ' (surname)', 'grund' => 'Nachname'];
        }
        if ($name) {
            $vorschlaege[] = ['titel' => "Category:Stolperstein für {$name} ({$this->stadt})", 'grund' => 'Personen-Kategorie'];
        }

        $titel = array_merge(array_column($vorschlaege, 'titel'), array_filter(array_column($vorschlaege, 'ersatz')));
        $gibt  = $this->commons->seitenExistieren($titel);

        $ergebnis = [];
        foreach ($vorschlaege as $v) {
            $da = $gibt[$v['titel']] ?? false;
            if (!$da && !empty($v['ersatz'])) {
                $ergebnis[] = ['titel' => $v['titel'], 'existiert' => false, 'grund' => $v['grund']];
                $v = ['titel' => $v['ersatz'], 'grund' => 'Stadt (Stadtteil-Kategorie fehlt)'];
                $da = $gibt[$v['titel']] ?? false;
            }
            $ergebnis[] = ['titel' => $v['titel'], 'existiert' => $da, 'grund' => $v['grund']];
        }
        return $ergebnis;
    }

    /** Straßen-Kategorien, die Commons-Dateien anderer Steine derselben Straße schon tragen */
    private function strassenKategorien(?int $strasseId, string $strasse): array
    {
        if (!$strasseId || $strasse === '') {
            return [];
        }
        $q = Database::connection()->prepare(
            'SELECT s.wikimedia_commons FROM stolpersteine s
             JOIN verlegeorte v ON v.id = s.verlegeort_id JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             WHERE al.strasse_id = ? AND s.wikimedia_commons IS NOT NULL LIMIT 15'
        );
        $q->execute([$strasseId]);
        $dateien = array_map(fn($d) => 'File:' . str_replace('_', ' ', $d), $q->fetchAll(\PDO::FETCH_COLUMN));
        if ($dateien === []) {
            return [];
        }
        $norm  = fn(string $s) => preg_replace('/[^a-z0-9]/', '', strtr(mb_strtolower($s), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']));
        $suche = $norm(preg_replace('/(straße|strasse|str\.)$/iu', '', $strasse));
        $zaehler = [];
        foreach ($this->commons->kategorienVon($dateien) as $kats) {
            foreach ($kats as $k) {
                if (str_contains($norm($k), $suche) && !str_contains($k, 'Stolperstein')) {
                    $zaehler[$k] = ($zaehler[$k] ?? 0) + 1;
                }
            }
        }
        arsort($zaehler);
        return array_slice(array_keys($zaehler), 0, 2);
    }

    private function strasseId(int $verlegeortId): ?int
    {
        $q = Database::connection()->prepare(
            'SELECT al.strasse_id FROM verlegeorte v JOIN adress_lokationen al ON al.id = v.adress_lokation_id WHERE v.id = ?'
        );
        $q->execute([$verlegeortId]);
        $id = $q->fetchColumn();
        return $id !== false && $id !== null ? (int) $id : null;
    }

    /** Freier Dateiname nach Muster; bei Kollision „(2)“, „(3)“ … */
    private function dateiname(string $muster, array $werte, ?string $pfad): string
    {
        $basis = preg_replace_callback('/\{(\w+)\}/', fn($m) => (string) ($werte[$m[1]] ?? ''), $muster);
        $endung = self::endung($pfad);
        $kandidaten = [];
        foreach (range(1, 9) as $n) {
            $kandidaten[] = self::dateinameBereinigen($basis . ($n > 1 ? " ({$n})" : ''), $endung);
        }
        $gibt = $this->commons->seitenExistieren(array_map(fn($k) => 'File:' . $k, $kandidaten));
        foreach ($kandidaten as $k) {
            if (!($gibt['File:' . $k] ?? false)) {
                return $k;
            }
        }
        return $kandidaten[0];
    }

    private function ortText(?string $stadtteil): string
    {
        return $stadtteil ? "{$this->stadt}-{$stadtteil}" : $this->stadt;
    }

    private function aufzaehlung(array $namen, string $und = 'und'): string
    {
        if (count($namen) < 2) {
            return (string) ($namen[0] ?? '');
        }
        $letzter = array_pop($namen);
        return implode(', ', $namen) . " {$und} {$letzter}";
    }

    private function koord(mixed $wert): string
    {
        return rtrim(rtrim(number_format((float) $wert, 7, '.', ''), '0'), '.');
    }

    /** Text für Wikitext entschärfen (keine Vorlagen-/Link-Syntax aus Nutzerdaten) */
    private function wiki(string $text): string
    {
        return strtr($text, ['{' => '&#123;', '}' => '&#125;', '[' => '&#91;', ']' => '&#93;', '|' => '&#124;', '<' => '&lt;', '>' => '&gt;']);
    }
}
