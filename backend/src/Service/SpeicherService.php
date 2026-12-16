<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Website\Konfig;

/**
 * Übersicht über den belegten Speicher (Seite „Speicher“, nur Admin).
 *
 * Wertet Dateisystem (uploads/, Spiegel, Cache, Logs) aus und gleicht es mit der Datenbank ab:
 * Bereiche, Herkunft und Status der Fotos, Stadtteile, größte Dateien, Mehrfachbezüge
 * (eine Datei an mehreren Datensätzen, ein Commons-Foto mehrfach lokal, gleicher Inhalt),
 * verwaiste und fehlende Dateien, Spiegelkopien der Dokumente.
 *
 * Jede physische Datei zählt genau einmal. Das Ergebnis wird einige Minuten zwischengespeichert
 * (Durchlaufen und Hashen dauert); jede neue Berechnung schreibt den Messpunkt des Tages.
 */
final class SpeicherService
{
    public const CACHE_SEKUNDEN = 600;
    private const GROESSTE      = 50;

    /** Reihenfolge = Vorrang, wenn eine Datei an mehreren Arten von Datensätzen hängt */
    private const BEREICHE = [
        'ortfotos'   => 'Vollbilder Verlegeort-Fotos',
        'steinfotos' => 'Steinfotos',
        'zuschnitte' => 'Zuschnitte',
        'dokumente'  => 'Dokumente (Originale)',
        'verwaist'   => 'Verwaiste Dateien in uploads/',
        'spiegel'    => 'Spiegelkopien der Dokumente',
        'cache'      => 'Website-Cache',
        'logs'       => 'Logs',
    ];

    private const HERKUNFT = [
        'upload'    => 'Eigene Aufnahme / Upload',
        'commons'   => 'Arbeitskopie von Commons',
        'zuschnitt' => 'Aus Zuschnitt übernommen',
    ];

    private const STATUS = [
        'lokal'         => 'Nur lokal',
        'lokal_commons' => 'Lokal und auf Commons',
        'nur_commons'   => 'Nur auf Commons',
        'fehlt'         => 'Datei fehlt (ohne Commons)',
    ];

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** Übersicht (aus dem Zwischenspeicher, wenn jünger als CACHE_SEKUNDEN und nicht $neu) */
    public function uebersicht(bool $neu = false): array
    {
        $datei = Konfig::cacheDir() . '/speicher/uebersicht.json';
        if (!$neu && is_file($datei) && filemtime($datei) > time() - self::CACHE_SEKUNDEN) {
            $daten = json_decode((string) file_get_contents($datei), true);
            if (is_array($daten)) {
                Logger::get()->debug('Speicherübersicht aus Zwischenspeicher');
                return $daten;
            }
        }
        $start = microtime(true);
        $daten = $this->berechnen();
        $daten['dauer_ms'] = (int) round((microtime(true) - $start) * 1000);

        if (!is_dir(dirname($datei))) {
            @mkdir(dirname($datei), 0775, true);
        }
        file_put_contents($datei, json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        $this->messpunkt($daten);
        Logger::get()->info('Speicherübersicht berechnet', ['gesamt_bytes' => $daten['gesamt_bytes'], 'dauer_ms' => $daten['dauer_ms']]);
        return $daten;
    }

    /** Messpunkte (je Tag) für den Verlauf, älteste zuerst */
    public function verlauf(int $tage = 365): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT datum, gesamt_bytes, bereiche FROM speicher_statistik
             WHERE datum >= CURDATE() - INTERVAL ? DAY ORDER BY datum'
        );
        $stmt->execute([$tage]);
        return array_map(static fn(array $r): array => [
            'datum'        => $r['datum'],
            'gesamt_bytes' => (int) $r['gesamt_bytes'],
            'bereiche'     => json_decode((string) $r['bereiche'], true) ?: [],
        ], $stmt->fetchAll());
    }

    /**
     * Herkunft einer lokalen Fotodatei, abgeleitet aus dem Dateinamen (<hash8>_<Name>):
     * Commons-Arbeitskopien tragen den bereinigten Commons-Namen (FotoService::downloadBild),
     * Kopien aus Zuschnitten „Stolperstein_…“/„Stolperschwelle_…“ (FotoService::dateiKopieren),
     * alles andere ist ein Upload.
     */
    public static function herkunft(string $pfad, ?string $commons, bool $stein): string
    {
        $name = pathinfo(substr(basename($pfad), 9), PATHINFO_FILENAME);
        if ($commons !== null && $commons !== '') {
            $erwartet = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '_', pathinfo($commons, PATHINFO_FILENAME)) ?? '', 0, 50);
            if ($name === $erwartet) {
                return 'commons';
            }
        }
        if ($stein && preg_match('/^(Stolperstein|Stolperschwelle)_/', $name)) {
            return 'zuschnitt';
        }
        return 'upload';
    }

    // --------------------------------------------------------------------------------------

    private function berechnen(): array
    {
        $app     = Config::get('app', []);
        $uploads = $this->dateien(Konfig::uploadDir());

        // Alle Verweise auf Dateien in uploads/: Pfad → Liste der Datensätze
        $verweise = [];
        $datensaetze = [];
        foreach ($this->fotoDatensaetze() as $d) {
            $datensaetze[] = $d;
            if ($d['pfad'] !== null) {
                $verweise[$d['pfad']][] = $d;
            }
        }

        // --- Bereiche: jede Datei einmal, im Bereich ihres ersten Verweises (Vorrang wie BEREICHE)
        $bereiche = array_fill_keys(array_keys(self::BEREICHE), ['bytes' => 0, 'anzahl' => 0]);
        $vorrang  = ['ortfoto' => 0, 'stein' => 1, 'zuschnitt' => 2, 'dokument' => 3];
        $bereichVon = ['ortfoto' => 'ortfotos', 'stein' => 'steinfotos', 'zuschnitt' => 'zuschnitte', 'dokument' => 'dokumente'];
        $dateiBereich = [];
        foreach ($uploads as $pfad => $bytes) {
            if (isset($verweise[$pfad])) {
                $erste = $verweise[$pfad];
                usort($erste, fn($a, $b) => $vorrang[$a['typ']] <=> $vorrang[$b['typ']]);
                $b = $bereichVon[$erste[0]['typ']];
            } else {
                $b = 'verwaist';
            }
            $dateiBereich[$pfad] = $b;
            $bereiche[$b]['bytes'] += $bytes;
            $bereiche[$b]['anzahl']++;
        }

        // --- Fehlende Dateien und Herkunft/Status der Fotos (Verlegeort- und Steinfotos)
        $fehlend  = [];
        $herkunft = [];
        $status   = [];
        $gezaehlt = ['herkunft' => [], 'status' => []];
        foreach ($datensaetze as $d) {
            $vorhanden = $d['pfad'] !== null && isset($uploads[$d['pfad']]);
            if ($d['pfad'] !== null && !$vorhanden) {
                $fehlend[] = $this->kurz($d) + ['datei' => $d['pfad'], 'commons' => $d['commons']];
            }
            if (!in_array($d['typ'], ['ortfoto', 'stein'], true)) {
                continue;
            }
            $s = $vorhanden ? ($d['commons'] ? 'lokal_commons' : 'lokal') : ($d['commons'] ? 'nur_commons' : ($d['pfad'] ? 'fehlt' : null));
            if ($s !== null) {
                $this->zaehlen($status, $s, $vorhanden ? $d['pfad'] : null, $uploads, $gezaehlt['status']);
            }
            if ($vorhanden) {
                $h = self::herkunft($d['pfad'], $d['commons'], $d['typ'] === 'stein');
                $this->zaehlen($herkunft, $h, $d['pfad'], $uploads, $gezaehlt['herkunft']);
            }
        }

        // --- Stadtteile: Fotos und Zuschnitte, jede Datei einmal
        $stadtteile = [];
        foreach ($uploads as $pfad => $bytes) {
            if (!isset($verweise[$pfad]) || $dateiBereich[$pfad] === 'dokumente') {
                continue;
            }
            $name = $verweise[$pfad][0]['stadtteil'] ?? null;
            $name = $name ?: 'ohne Stadtteil';
            $stadtteile[$name] ??= ['name' => $name, 'anzahl' => 0, 'bytes' => 0];
            $stadtteile[$name]['anzahl']++;
            $stadtteile[$name]['bytes'] += $bytes;
        }
        usort($stadtteile, fn($a, $b) => $b['bytes'] <=> $a['bytes']);

        // --- Mehrfachbezüge
        $mehrfach = $this->mehrfach($verweise, $datensaetze, $uploads);

        // --- Spiegel, Cache, Logs
        $spiegel = $this->spiegel((string) ($app['spiegel_dir'] ?? ''));
        $bereiche['spiegel'] = ['bytes' => $spiegel['bytes'], 'anzahl' => $spiegel['anzahl']];
        $cache = [];
        $cacheDir = Konfig::cacheDir();
        foreach ($this->dateien($cacheDir) as $pfad => $bytes) {
            $teil = explode('/', $pfad)[0];
            $teil = str_contains($pfad, '/') ? $teil : '(sonstige)';
            $cache[$teil] ??= ['name' => $teil, 'anzahl' => 0, 'bytes' => 0];
            $cache[$teil]['anzahl']++;
            $cache[$teil]['bytes'] += $bytes;
            $bereiche['cache']['bytes'] += $bytes;
            $bereiche['cache']['anzahl']++;
        }
        usort($cache, fn($a, $b) => $b['bytes'] <=> $a['bytes']);
        $logDir = rtrim((string) ($app['log_dir'] ?? ''), '/');
        foreach ($this->dateien($logDir) as $bytes) {
            $bereiche['logs']['bytes'] += $bytes;
            $bereiche['logs']['anzahl']++;
        }

        // --- Größte Dateien (uploads und Spiegel)
        $liste = [];
        foreach ($uploads as $pfad => $bytes) {
            $liste[] = ['datei' => $pfad, 'bytes' => $bytes, 'bereich' => $dateiBereich[$pfad],
                        'verweise' => array_map(fn($d) => $this->kurz($d), $verweise[$pfad] ?? [])];
        }
        foreach ($spiegel['dateien'] as $s) {
            $liste[] = ['datei' => $s['datei'], 'bytes' => $s['bytes'], 'bereich' => 'spiegel', 'verweise' => $s['verweise']];
        }
        usort($liste, fn($a, $b) => $b['bytes'] <=> $a['bytes']);

        $bereichListe = [];
        foreach (self::BEREICHE as $k => $name) {
            $bereichListe[] = ['schluessel' => $k, 'name' => $name] + $bereiche[$k];
        }
        $verwaist = [];
        foreach ($uploads as $pfad => $bytes) {
            if ($dateiBereich[$pfad] === 'verwaist') {
                $verwaist[] = ['datei' => $pfad, 'bytes' => $bytes];
            }
        }
        usort($verwaist, fn($a, $b) => $b['bytes'] <=> $a['bytes']);

        return [
            'erzeugt_am'   => date('c'),
            'gesamt_bytes' => array_sum(array_column($bereichListe, 'bytes')),
            'bereiche'     => $bereichListe,
            'herkunft'     => $this->benennen($herkunft, self::HERKUNFT),
            'status'       => $this->benennen($status, self::STATUS),
            'stadtteile'   => array_values($stadtteile),
            'groesste'     => array_slice($liste, 0, self::GROESSTE),
            'mehrfach'     => $mehrfach,
            'verwaist'     => $verwaist,
            'fehlend'      => $fehlend,
            'dokumente'    => $spiegel['dokumente'],
            'cache'        => array_values($cache),
        ];
    }

    /**
     * Alle Datensätze, die auf eine Datei in uploads/ zeigen (können) – Fotos, Zuschnitte, Dokumente.
     * @return list<array{typ: string, id: int, pfad: ?string, commons: ?string, ort_id: ?int, name: string, stadtteil: ?string}>
     */
    private function fotoDatensaetze(): array
    {
        $ort = "CONCAT_WS(' ', st.name, v.hausnummer_aktuell)";
        $lok = 'JOIN adress_lokationen a ON a.id = v.adress_lokation_id
                JOIN strassen st ON st.id = a.strasse_id
                LEFT JOIN stadtteile t ON t.id = a.stadtteil_id';
        $sql = [
            "SELECT 'ortfoto' AS typ, f.id, f.foto_pfad AS pfad, f.wikimedia_commons AS commons, v.id AS ort_id,
                    CONCAT($ort, ' (Foto ', f.id, ')') AS name, t.name AS stadtteil
             FROM verlegeort_fotos f JOIN verlegeorte v ON v.id = f.verlegeort_id $lok
             WHERE f.foto_pfad IS NOT NULL OR f.wikimedia_commons IS NOT NULL",
            "SELECT 'stein', s.id, s.foto_pfad, s.wikimedia_commons, v.id,
                    IF(s.typ = 'schwelle', CONCAT('Schwelle ', s.bezeichnung), CONCAT_WS(' ', p.vorname, p.nachname)), t.name
             FROM stolpersteine s LEFT JOIN personen p ON p.id = s.person_id
             JOIN verlegeorte v ON v.id = s.verlegeort_id $lok
             WHERE s.foto_pfad IS NOT NULL OR s.wikimedia_commons IS NOT NULL",
            "SELECT 'zuschnitt', z.id, z.dateipfad, NULL, v.id, CONCAT($ort, ' (Zuschnitt ', z.id, ')'), t.name
             FROM verlegeort_foto_zuschnitte z JOIN verlegeort_fotos f ON f.id = z.verlegeort_foto_id
             JOIN verlegeorte v ON v.id = f.verlegeort_id $lok",
            "SELECT 'dokument', d.id, d.dateipfad, NULL, NULL, d.titel, NULL FROM dokumente d WHERE d.dateipfad IS NOT NULL",
        ];
        $ergebnis = [];
        foreach ($sql as $q) {
            foreach ($this->pdo->query($q)->fetchAll(PDO::FETCH_NUM) as [$typ, $id, $pfad, $commons, $ortId, $name, $stadtteil]) {
                $ergebnis[] = [
                    'typ' => $typ, 'id' => (int) $id, 'pfad' => $pfad ?: null,
                    'commons' => $commons ? str_replace(' ', '_', $commons) : null,
                    'ort_id' => $ortId !== null ? (int) $ortId : null, 'name' => (string) $name, 'stadtteil' => $stadtteil,
                ];
            }
        }
        return $ergebnis;
    }

    /**
     * Mehrfachbezüge:
     * - dateien: eine Datei hängt an mehreren Datensätzen (beim Löschen alle gemeinsam prüfen)
     * - commons: ein Commons-Foto mit mehreren lokalen Kopien (Sparpotenzial)
     * - inhalt:  verschiedene Dateien mit gleichem Inhalt (SHA-1)
     */
    private function mehrfach(array $verweise, array $datensaetze, array $uploads): array
    {
        $dateien = [];
        foreach ($verweise as $pfad => $liste) {
            if (count($liste) > 1 && isset($uploads[$pfad])) {
                $dateien[] = ['datei' => $pfad, 'bytes' => $uploads[$pfad], 'verweise' => array_map(fn($d) => $this->kurz($d), $liste)];
            }
        }

        $jeCommons = [];
        foreach ($datensaetze as $d) {
            if ($d['commons'] !== null) {
                $jeCommons[$d['commons']][] = $d;
            }
        }
        $commons = [];
        foreach ($jeCommons as $name => $liste) {
            if (count($liste) < 2) {
                continue;
            }
            $lokal = array_values(array_unique(array_filter(array_column($liste, 'pfad'), fn($p) => $p !== null && isset($uploads[$p]))));
            $bytes = array_sum(array_map(fn($p) => $uploads[$p], $lokal));
            $commons[] = [
                'commons'     => $name,
                'kopien'      => count($lokal),
                'bytes'       => $bytes,
                // Würde man nur eine Kopie behalten:
                'bytes_extra' => count($lokal) > 1 ? $bytes - min(array_map(fn($p) => $uploads[$p], $lokal)) : 0,
                'verweise'    => array_map(fn($d) => $this->kurz($d) + ['lokal' => $d['pfad'] !== null && isset($uploads[$d['pfad']])], $liste),
            ];
        }
        usort($commons, fn($a, $b) => [$b['bytes_extra'], count($b['verweise'])] <=> [$a['bytes_extra'], count($a['verweise'])]);

        // Gleicher Inhalt: nur Dateien gleicher Größe hashen
        $jeGroesse = [];
        foreach ($uploads as $pfad => $bytes) {
            $jeGroesse[$bytes][] = $pfad;
        }
        $inhalt = [];
        $basis  = Konfig::uploadDir();
        foreach ($jeGroesse as $bytes => $pfade) {
            if (count($pfade) < 2) {
                continue;
            }
            $jeHash = [];
            foreach ($pfade as $p) {
                $jeHash[(string) sha1_file($basis . '/' . $p)][] = $p;
            }
            foreach ($jeHash as $gleich) {
                if (count($gleich) > 1) {
                    $inhalt[] = [
                        'bytes'       => $bytes,
                        'bytes_extra' => $bytes * (count($gleich) - 1),
                        'dateien'     => array_map(fn($p) => ['datei' => $p, 'verweise' => array_map(fn($d) => $this->kurz($d), $verweise[$p] ?? [])], $gleich),
                    ];
                }
            }
        }
        usort($inhalt, fn($a, $b) => $b['bytes_extra'] <=> $a['bytes_extra']);

        return [
            'dateien'           => $dateien,
            'commons'           => $commons,
            'commons_extra'     => array_sum(array_column($commons, 'bytes_extra')),
            'inhalt'            => $inhalt,
            'inhalt_extra'      => array_sum(array_column($inhalt, 'bytes_extra')),
        ];
    }

    /**
     * Spiegelkopien der Dokumente (dok_<id>_<datum>.<endung>): aktuelle, ältere, davon inhaltsgleich
     * zur aktuellen, und Kopien gelöschter Dokumente.
     */
    private function spiegel(string $dir): array
    {
        $dateien = $this->dateien(rtrim($dir, '/'));
        $doks = [];
        foreach ($this->pdo->query('SELECT id, titel, typ, spiegel_pfad FROM dokumente')->fetchAll() as $d) {
            $doks[(int) $d['id']] = $d;
        }
        $jeDok = [];
        $liste = [];
        $verwaist = ['anzahl' => 0, 'bytes' => 0];
        foreach ($dateien as $pfad => $bytes) {
            if (!preg_match('/^dok_(\d+)_/', basename($pfad), $m)) {
                continue;
            }
            $id = (int) $m[1];
            $verweis = isset($doks[$id]) ? [['typ' => 'dokument', 'id' => $id, 'ort_id' => null, 'name' => (string) $doks[$id]['titel']]] : [];
            $liste[] = ['datei' => 'spiegel/' . $pfad, 'bytes' => $bytes, 'verweise' => $verweis];
            if (!isset($doks[$id])) {
                $verwaist['anzahl']++;
                $verwaist['bytes'] += $bytes;
                continue;
            }
            $jeDok[$id][$pfad] = $bytes;
        }

        $typen = [];
        $kopien = [];
        $doppelt = ['anzahl' => 0, 'bytes' => 0];
        $aeltere = ['anzahl' => 0, 'bytes' => 0];
        foreach ($doks as $id => $d) {
            $typ = $d['typ'] ?: 'unbekannt';
            $typen[$typ] ??= ['typ' => $typ, 'anzahl' => 0, 'bytes' => 0];
            $typen[$typ]['anzahl']++;
            $eigene = $jeDok[$id] ?? [];
            $typen[$typ]['bytes'] += array_sum($eigene);
            $n = count($eigene);
            $kopien[$n] = ($kopien[$n] ?? 0) + 1;
            $aktuell = $d['spiegel_pfad'];
            if ($aktuell === null || !isset($eigene[$aktuell])) {
                continue;
            }
            $hashAktuell = null;
            foreach ($eigene as $pfad => $bytes) {
                if ($pfad === $aktuell) {
                    continue;
                }
                $aeltere['anzahl']++;
                $aeltere['bytes'] += $bytes;
                if ($bytes === $eigene[$aktuell]) {
                    $hashAktuell ??= sha1_file(rtrim($dir, '/') . '/' . $aktuell);
                    if (sha1_file(rtrim($dir, '/') . '/' . $pfad) === $hashAktuell) {
                        $doppelt['anzahl']++;
                        $doppelt['bytes'] += $bytes;
                    }
                }
            }
        }
        ksort($kopien);
        usort($typen, fn($a, $b) => $b['bytes'] <=> $a['bytes']);

        return [
            'bytes'     => array_sum($dateien),
            'anzahl'    => count($dateien),
            'dateien'   => $liste,
            'dokumente' => [
                'anzahl'   => count($doks),
                'typen'    => array_values($typen),
                'kopien'   => array_map(fn($n, $anzahl) => ['kopien' => $n, 'dokumente' => $anzahl], array_keys($kopien), $kopien),
                'aeltere'  => $aeltere,
                'doppelt'  => $doppelt,
                'verwaist' => $verwaist,
            ],
        ];
    }

    /** Dateien eines Verzeichnisses (rekursiv, ohne versteckte): relativer Pfad → Bytes */
    private function dateien(string $dir): array
    {
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $ergebnis = [];
        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        $laenge = strlen(rtrim($dir, '/')) + 1;
        foreach ($iter as $datei) {
            if (!$datei->isFile() || str_starts_with($datei->getFilename(), '.')) {
                continue;
            }
            $ergebnis[substr($datei->getPathname(), $laenge)] = $datei->getSize();
        }
        ksort($ergebnis);
        return $ergebnis;
    }

    /** Zählt einen Datensatz in einer Gruppe; Bytes jeder Datei nur einmal je Gruppe */
    private function zaehlen(array &$gruppen, string $schluessel, ?string $pfad, array $uploads, array &$gesehen): void
    {
        $gruppen[$schluessel] ??= ['anzahl' => 0, 'bytes' => 0];
        $gruppen[$schluessel]['anzahl']++;
        if ($pfad !== null && !isset($gesehen[$schluessel][$pfad])) {
            $gesehen[$schluessel][$pfad] = true;
            $gruppen[$schluessel]['bytes'] += $uploads[$pfad];
        }
    }

    private function benennen(array $gruppen, array $namen): array
    {
        $liste = [];
        foreach ($namen as $k => $name) {
            if (isset($gruppen[$k])) {
                $liste[] = ['schluessel' => $k, 'name' => $name] + $gruppen[$k];
            }
        }
        return $liste;
    }

    /** Kurzform eines Datensatzes für Listen und Links */
    private function kurz(array $d): array
    {
        return ['typ' => $d['typ'], 'id' => $d['id'], 'ort_id' => $d['ort_id'], 'name' => $d['name']];
    }

    /** Messpunkt des Tages schreiben bzw. aktualisieren */
    private function messpunkt(array $daten): void
    {
        $bereiche = [];
        foreach ($daten['bereiche'] as $b) {
            $bereiche[$b['schluessel']] = $b['bytes'];
        }
        $this->pdo->prepare(
            'INSERT INTO speicher_statistik (datum, gesamt_bytes, bereiche) VALUES (CURDATE(), ?, ?)
             ON DUPLICATE KEY UPDATE gesamt_bytes = VALUES(gesamt_bytes), bereiche = VALUES(bereiche)'
        )->execute([$daten['gesamt_bytes'], json_encode($bereiche)]);
    }
}
