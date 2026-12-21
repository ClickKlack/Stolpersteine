<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Lesezugriffe für die öffentliche Website und die öffentliche API.
 *
 * Grundregel: Öffentlich ist nur, was an einem Stein mit status = 'freigegeben' hängt.
 * Orte, Stadtteile, Personen, Dokumente und Fotos ohne freigegebenen Stein bleiben unsichtbar.
 *
 * Stolperschwellen (typ = schwelle) haben keine Person. Abfragen mit innerem JOIN auf personen
 * schließen sie von selbst aus; Listen von Stolpersteinen nutzen FREI_STEIN.
 */
class OeffentlichRepository
{
    /** Bedingung für sichtbare Steine und Schwellen (Alias s) */
    public const FREI = "s.status = 'freigegeben'";
    /** Nur Stolpersteine (Steinliste, Kennzahlen, „zuletzt verlegt“) */
    public const FREI_STEIN = "s.status = 'freigegeben' AND s.typ = 'stein'";
    /** Zählt echte Stolpersteine (ohne Gedenkeinträge und Schwellen) */
    private const ZAEHLT_STEIN = "s.typ = 'stein' AND s.zustand <> 'kein_stein'";
    /** Name eines Eintrags für Listen: Familienname bzw. „Stolperschwelle Bezeichnung“ */
    private const KURZNAME = "IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), p.nachname)";

    /** Bedingung für zeigbare Fotos (Alias als Parameter): eigenes Foto oder Lizenzangabe */
    public static function fotoErlaubt(string $a): string
    {
        return "(($a.foto_pfad IS NOT NULL AND $a.foto_pfad <> '') OR ($a.wikimedia_commons IS NOT NULL AND $a.wikimedia_commons <> ''))
                AND ($a.foto_eigenes = 1 OR COALESCE($a.foto_lizenz_name, '') <> '')";
    }

    /** Adress-Joins ab Verlegeort v */
    private const ADRESSE_JOINS = '
        LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
        LEFT JOIN strassen str        ON str.id = al.strasse_id
        LEFT JOIN stadtteile st       ON st.id = al.stadtteil_id
        LEFT JOIN plz                 ON plz.id = al.plz_id';

    private \PDO $pdo;
    /** @var array<int, true>|null Zwischenspeicher für personenMitSeite() (je Anfrage) */
    private ?array $mitSeite = null;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** Felder eines Steins mit Person und bestem Zuschnitt (für Listen und Kacheln) */
    private function steinSelect(): string
    {
        $erlaubt = self::fotoErlaubt('f2');
        return "SELECT s.id, s.typ, s.bezeichnung, s.raster_breite, s.anzahl_personen,
                       s.person_id, s.verlegeort_id, s.verlegedatum, s.inschrift, s.hinweis, s.zustand, s.pos_x, s.pos_y,
                       s.foto_pfad, s.wikimedia_commons, s.foto_eigenes, s.foto_lizenz_autor, s.foto_lizenz_name, s.foto_lizenz_url,
                       p.titel, p.vorname, p.nachname, p.geburtsname,
                       p.geburtsdatum, p.geburtsdatum_genauigkeit, p.sterbedatum, p.sterbedatum_genauigkeit,
                       p.biografie_kurz, p.biografie_dokument_id,
                       z.id AS zuschnitt_id,
                       zf.foto_pfad AS z_foto_pfad, zf.wikimedia_commons AS z_wikimedia_commons, zf.foto_eigenes AS z_foto_eigenes,
                       zf.foto_lizenz_autor AS z_foto_lizenz_autor, zf.foto_lizenz_name AS z_foto_lizenz_name, zf.foto_lizenz_url AS z_foto_lizenz_url,
                       str.name AS strasse, v.hausnummer_aktuell AS hausnummer, st.name AS stadtteil, st.id AS stadtteil_id
                FROM stolpersteine s
                LEFT JOIN personen p ON p.id = s.person_id
                JOIN verlegeorte v ON v.id = s.verlegeort_id
                " . self::ADRESSE_JOINS . "
                LEFT JOIN verlegeort_foto_zuschnitte z ON z.id = (
                    SELECT MIN(z2.id) FROM verlegeort_foto_zuschnitte z2
                    JOIN verlegeort_fotos f2 ON f2.id = z2.verlegeort_foto_id
                    WHERE z2.stolperstein_id = s.id AND $erlaubt)
                LEFT JOIN verlegeort_fotos zf ON zf.id = z.verlegeort_foto_id";
    }

    // =========================================================================
    // Kennzahlen, Datenstand
    // =========================================================================

    public function statistik(): array
    {
        $frei   = self::FREI;
        $zaehlt = self::ZAEHLT_STEIN;
        $row = $this->pdo->query(
            "SELECT
                COUNT(DISTINCT CASE WHEN $zaehlt THEN s.id END) AS steine,
                COUNT(DISTINCT CASE WHEN s.typ = 'schwelle' THEN s.id END) AS schwellen,
                COUNT(DISTINCT s.verlegeort_id) AS verlegeorte,
                COUNT(DISTINCT al.stadtteil_id) AS stadtteile,
                COUNT(DISTINCT al.strasse_id)   AS strassen,
                MIN(s.verlegedatum)             AS erste_verlegung,
                MAX(s.verlegedatum)             AS letzte_verlegung
             FROM stolpersteine s
             JOIN verlegeorte v ON v.id = s.verlegeort_id
             LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             WHERE $frei"
        )->fetch();

        // Personen mit eigenem Stein und Personen, die nur auf einer Schwelle genannt sind
        $row['personen'] = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM (
                SELECT s.person_id FROM stolpersteine s WHERE $frei AND s.person_id IS NOT NULL
                UNION
                SELECT sp.person_id FROM stolperstein_personen sp JOIN stolpersteine s ON s.id = sp.stolperstein_id WHERE $frei
             ) t"
        )->fetchColumn();

        $row['biografien'] = (int) $this->pdo->query(
            "SELECT COUNT(DISTINCT p.id) FROM personen p
             JOIN stolpersteine s ON s.person_id = p.id AND $frei
             WHERE p.biografie_dokument_id IS NOT NULL
                OR EXISTS (SELECT 1 FROM dokument_personen dp JOIN dokumente d ON d.id = dp.dokument_id
                           WHERE dp.person_id = p.id AND d.quelle_url IS NOT NULL)"
        )->fetchColumn();

        foreach (['steine', 'schwellen', 'personen', 'verlegeorte', 'stadtteile', 'strassen'] as $k) {
            $row[$k] = (int) $row[$k];
        }
        return $row;
    }

    /** Zeitpunkt der letzten Änderung an öffentlich relevanten Daten (für Seiten-Cache und Fußzeile) */
    public function datenstand(): string
    {
        $werte = $this->pdo->query(
            "SELECT GREATEST(
                COALESCE((SELECT MAX(geaendert_am) FROM stolpersteine), '1970-01-01'),
                COALESCE((SELECT MAX(geaendert_am) FROM personen), '1970-01-01'),
                COALESCE((SELECT MAX(geaendert_am) FROM verlegeorte), '1970-01-01'),
                COALESCE((SELECT MAX(geaendert_am) FROM dokumente), '1970-01-01'),
                COALESCE((SELECT MAX(geaendert_am) FROM verlegeort_fotos), '1970-01-01'),
                COALESCE((SELECT MAX(geaendert_am) FROM verlegeort_foto_zuschnitte), '1970-01-01'),
                COALESCE((SELECT MAX(geaendert_am) FROM stolperstein_personen), '1970-01-01'),
                COALESCE((SELECT MAX(geaendert_am) FROM personen_nachweise), '1970-01-01'),
                COALESCE((SELECT MAX(aktualisiert_am) FROM suchindex), '1970-01-01'),
                COALESCE((SELECT MAX(extrahiert_am) FROM dokument_texte), '1970-01-01')
             ) AS stand"
        )->fetchColumn();
        // Anzahlen erfassen Löschungen, die das Änderungsdatum nicht verschieben
        $anzahlen = $this->pdo->query(
            'SELECT CONCAT_WS(\',\',
                (SELECT COUNT(*) FROM stolpersteine), (SELECT COUNT(*) FROM personen), (SELECT COUNT(*) FROM verlegeorte),
                (SELECT COUNT(*) FROM dokumente), (SELECT COUNT(*) FROM dokument_personen), (SELECT COUNT(*) FROM verlegeort_fotos),
                (SELECT COUNT(*) FROM verlegeort_foto_zuschnitte), (SELECT COUNT(*) FROM stolperstein_personen))'
        )->fetchColumn();
        return (string) $werte . '#' . (string) $anzahlen;
    }

    /** Prüfsumme über Konfiguration und Quellen (ändern sich ohne geaendert_am) */
    public function konfigStand(): string
    {
        $k = $this->pdo->query("SELECT GROUP_CONCAT(CONCAT(schluessel, '=', COALESCE(wert, '')) ORDER BY schluessel SEPARATOR '|') FROM konfiguration")->fetchColumn();
        $q = $this->pdo->query("SELECT GROUP_CONCAT(CONCAT(domain, '=', anzeigename, '=', COALESCE(url, '')) ORDER BY domain SEPARATOR '|') FROM quellen")->fetchColumn();
        // Stadtteile haben kein Änderungsdatum; Name und gewähltes Bild direkt einbeziehen (wenige Zeilen)
        $st = $this->pdo->query("SELECT GROUP_CONCAT(CONCAT(id, '=', name, '=', COALESCE(website_foto_id, '')) ORDER BY id SEPARATOR '|') FROM stadtteile")->fetchColumn();
        return md5((string) $k . '#' . (string) $q . '#' . (string) $st);
    }

    // =========================================================================
    // Stadtteile
    // =========================================================================

    public function stadtteile(): array
    {
        $frei    = self::FREI;
        $zaehlt  = self::ZAEHLT_STEIN;
        $erlaubt = self::fotoErlaubt('f');
        $zeilen  = $this->pdo->query(
            "SELECT st.id, st.name, st.wikidata_id, st.wikipedia_stadtteil, st.wikipedia_stolpersteine,
                    COUNT(DISTINCT v.id) AS orte,
                    COUNT(DISTINCT CASE WHEN $zaehlt THEN s.id END) AS steine,
                    COUNT(DISTINCT CASE WHEN s.typ = 'schwelle' THEN s.id END) AS schwellen,
                    COUNT(DISTINCT s.person_id) AS personen,
                    -- Gewähltes Foto (Verwaltung → Website → Bilder), sonst automatisch
                    COALESCE(
                        (SELECT f.id FROM verlegeort_fotos f
                          WHERE f.id = st.website_foto_id AND $erlaubt
                            AND EXISTS (SELECT 1 FROM stolpersteine s3 WHERE s3.verlegeort_id = f.verlegeort_id AND s3.status = 'freigegeben')),
                        " . self::stadtteilFotoAutomatisch('st.id') . "
                    ) AS ortfoto_id
             FROM stadtteile st
             JOIN adress_lokationen al ON al.stadtteil_id = st.id
             JOIN verlegeorte v ON v.adress_lokation_id = al.id
             JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
             GROUP BY st.id
             ORDER BY st.name"
        )->fetchAll();

        // Fotodaten für den Bildnachweis der Kacheln (ein Foto je Stadtteil)
        $ids = array_values(array_filter(array_map(fn($r) => (int) $r['ortfoto_id'], $zeilen)));
        $fotos = [];
        if ($ids !== []) {
            $stmt = $this->pdo->prepare(
                'SELECT f.id, f.foto_pfad, f.wikimedia_commons, f.foto_eigenes, f.foto_lizenz_autor, f.foto_lizenz_name, f.foto_lizenz_url
                 FROM verlegeort_fotos f WHERE f.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            );
            $stmt->execute($ids);
            foreach ($stmt->fetchAll() as $f) {
                $fotos[(int) $f['id']] = $f;
            }
        }
        foreach ($zeilen as &$r) {
            $r['ortfoto'] = $fotos[(int) $r['ortfoto_id']] ?? null;
        }
        unset($r);
        return $zeilen;
    }

    /**
     * SQL-Ausdruck: automatisch gewähltes Foto eines Stadtteils.
     * Hauptbild vor Typ „steine“ vor ältestem Foto; nur zeigbare Fotos an Orten mit freigegebenem Stein.
     */
    public static function stadtteilFotoAutomatisch(string $stadtteilSpalte): string
    {
        $erlaubt = self::fotoErlaubt('fa');
        return "(SELECT fa.id FROM verlegeort_fotos fa
                   JOIN verlegeorte va ON va.id = fa.verlegeort_id
                   JOIN adress_lokationen ala ON ala.id = va.adress_lokation_id
                  WHERE ala.stadtteil_id = $stadtteilSpalte AND $erlaubt
                    AND EXISTS (SELECT 1 FROM stolpersteine sa WHERE sa.verlegeort_id = va.id AND sa.status = 'freigegeben')
                  ORDER BY fa.hauptbild DESC, fa.typ = 'steine' DESC, fa.id LIMIT 1)";
    }

    /** Alle Fotos, die die Website zeigen darf (Auswahl für Startbild und Stadtteilbilder) */
    public function zeigbareOrtfotos(): array
    {
        return $this->pdo->query(
            "SELECT f.id, f.typ, f.hauptbild, f.beschreibung, f.verlegeort_id,
                    CONCAT_WS(' ', str.name, v.hausnummer_aktuell) AS ort,
                    st.id AS stadtteil_id, st.name AS stadtteil
             FROM verlegeort_fotos f
             JOIN verlegeorte v ON v.id = f.verlegeort_id
             LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             LEFT JOIN strassen str ON str.id = al.strasse_id
             LEFT JOIN stadtteile st ON st.id = al.stadtteil_id
             WHERE " . self::fotoErlaubt('f') . "
               AND EXISTS (SELECT 1 FROM stolpersteine s WHERE s.verlegeort_id = v.id AND s.status = 'freigegeben')
             ORDER BY st.name, ort, f.hauptbild DESC, f.typ = 'steine' DESC, f.id"
        )->fetchAll();
    }

    /** Stadtteile mit freigegebenen Steinen: gewähltes und automatisches Foto */
    public function stadtteilBilder(): array
    {
        return $this->pdo->query(
            "SELECT st.id, st.name, st.website_foto_id,
                    " . self::stadtteilFotoAutomatisch('st.id') . " AS automatisch_foto_id
             FROM stadtteile st
             WHERE EXISTS (SELECT 1 FROM stolpersteine s
                             JOIN verlegeorte v ON v.id = s.verlegeort_id
                             JOIN adress_lokationen al ON al.id = v.adress_lokation_id
                            WHERE al.stadtteil_id = st.id AND s.status = 'freigegeben')
             ORDER BY st.name"
        )->fetchAll();
    }

    // =========================================================================
    // Verlegeorte
    // =========================================================================

    /** Alle Orte mit freigegebenen Steinen (optional nur eines Stadtteils) */
    public function orte(?int $stadtteilId = null): array
    {
        $frei = self::FREI;
        $erlaubt = self::fotoErlaubt('f');
        $zaehlt = self::ZAEHLT_STEIN;
        $name  = self::KURZNAME;
        $where = $stadtteilId !== null ? 'WHERE al.stadtteil_id = ?' : '';
        $stmt = $this->pdo->prepare(
            "SELECT v.id, v.lat, v.lon, v.beschreibung,
                    str.name AS strasse, v.hausnummer_aktuell AS hausnummer, st.name AS stadtteil, st.id AS stadtteil_id, plz.plz,
                    COUNT(DISTINCT CASE WHEN $zaehlt THEN s.id END) AS steine,
                    COUNT(DISTINCT CASE WHEN s.typ = 'schwelle' THEN s.id END) AS schwellen,
                    COUNT(DISTINCT s.id) AS eintraege,
                    GROUP_CONCAT(DISTINCT $name ORDER BY s.typ = 'schwelle', $name SEPARATOR ', ') AS familien,
                    MIN(s.verlegedatum) AS erste_verlegung,
                    (SELECT f.id FROM verlegeort_fotos f WHERE f.verlegeort_id = v.id AND $erlaubt
                      ORDER BY f.hauptbild DESC, f.typ = 'steine' DESC, f.reihenfolge, f.id LIMIT 1) AS ortfoto_id
             FROM verlegeorte v
             " . self::ADRESSE_JOINS . "
             JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
             LEFT JOIN personen p ON p.id = s.person_id
             $where
             GROUP BY v.id
             ORDER BY str.name, CAST(v.hausnummer_aktuell AS UNSIGNED), v.hausnummer_aktuell"
        );
        $stmt->execute($stadtteilId !== null ? [$stadtteilId] : []);
        return $stmt->fetchAll();
    }

    /** Ein Ort mit Adresse; null, wenn er keinen freigegebenen Stein hat */
    public function ort(int $id): ?array
    {
        $frei = self::FREI;
        $stmt = $this->pdo->prepare(
            "SELECT v.id, v.lat, v.lon, v.beschreibung, v.bemerkung_historisch, v.adresse_alt,
                    v.grid_n, v.grid_m, v.lageplan_drehung, v.raster_beschreibung,
                    str.name AS strasse, str.id AS strasse_id, str.wikipedia_name AS strasse_wikipedia,
                    v.hausnummer_aktuell AS hausnummer, st.name AS stadtteil, st.id AS stadtteil_id,
                    st.wikipedia_stolpersteine, plz.plz
             FROM verlegeorte v
             " . self::ADRESSE_JOINS . "
             WHERE v.id = ? AND EXISTS (SELECT 1 FROM stolpersteine s WHERE s.verlegeort_id = v.id AND $frei)"
        );
        $stmt->execute([$id]);
        $ort = $stmt->fetch();
        return $ort ?: null;
    }

    /** Freigegebene Steine eines Orts in Raster- bzw. Geburtsreihenfolge */
    public function steineAmOrt(int $ortId): array
    {
        $stmt = $this->pdo->prepare(
            $this->steinSelect() . ' WHERE s.verlegeort_id = ? AND ' . self::FREI . '
             ORDER BY s.pos_y IS NULL, s.pos_y, s.pos_x, p.geburtsdatum IS NULL, p.geburtsdatum, p.nachname, p.vorname'
        );
        $stmt->execute([$ortId]);
        return $stmt->fetchAll();
    }

    /**
     * Rasterpositionen der nicht freigegebenen Steine eines Orts (ohne Namen).
     * Der Lageplan braucht sie, um ausgeblendete Steine von echten Lücken zu unterscheiden.
     */
    public function ausgeblendetePositionen(int $ortId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.pos_x, s.pos_y, s.typ, s.raster_breite FROM stolpersteine s
             WHERE s.verlegeort_id = ? AND NOT (' . self::FREI . ') AND s.pos_x IS NOT NULL AND s.pos_y IS NOT NULL'
        );
        $stmt->execute([$ortId]);
        return $stmt->fetchAll();
    }

    /** Zeigbare Fotos eines Orts (Hauptbild zuerst) */
    public function ortFotos(int $ortId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT f.id, f.typ, f.beschreibung, f.hauptbild, f.foto_pfad, f.wikimedia_commons, f.foto_eigenes,
                    f.foto_lizenz_autor, f.foto_lizenz_name, f.foto_lizenz_url, f.aufnahme_datum
             FROM verlegeort_fotos f
             WHERE f.verlegeort_id = ? AND ' . self::fotoErlaubt('f') . '
             ORDER BY f.hauptbild DESC, f.typ = \'steine\' DESC, f.reihenfolge, f.id'
        );
        $stmt->execute([$ortId]);
        return $stmt->fetchAll();
    }

    /** Nächstgelegene Orte (Haversine), ohne den Ort selbst */
    public function naehe(float $lat, float $lon, int $limit = 5, ?int $ohneOrt = null, float $maxMeter = 5000): array
    {
        $frei = self::FREI;
        $name = self::KURZNAME;
        $stmt = $this->pdo->prepare(
            "SELECT * FROM (
                SELECT v.id, v.lat, v.lon, str.name AS strasse, v.hausnummer_aktuell AS hausnummer, st.name AS stadtteil,
                       COUNT(DISTINCT s.id) AS steine,
                       GROUP_CONCAT(DISTINCT $name ORDER BY s.typ = 'schwelle', $name SEPARATOR ', ') AS familien,
                       6371000 * 2 * ASIN(SQRT(
                           POWER(SIN(RADIANS(v.lat - ?) / 2), 2) +
                           COS(RADIANS(?)) * COS(RADIANS(v.lat)) * POWER(SIN(RADIANS(v.lon - ?) / 2), 2)
                       )) AS entfernung
                FROM verlegeorte v
                " . self::ADRESSE_JOINS . "
                JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
                LEFT JOIN personen p ON p.id = s.person_id
                WHERE v.lat IS NOT NULL AND v.lon IS NOT NULL AND v.id <> ?
                GROUP BY v.id
             ) t WHERE entfernung <= ? ORDER BY entfernung LIMIT " . max(1, min(50, $limit))
        );
        $stmt->execute([$lat, $lat, $lon, $ohneOrt ?? 0, $maxMeter]);
        return $stmt->fetchAll();
    }

    /** Vorheriger und nächster Ort in derselben Straße */
    public function strassenNachbarn(array $ort): array
    {
        if (empty($ort['strasse_id'])) {
            return ['vorher' => null, 'nachher' => null];
        }
        $liste = array_values(array_filter(
            $this->orteInStrasse((int) $ort['strasse_id']),
            fn($o) => true
        ));
        $index = null;
        foreach ($liste as $i => $o) {
            if ((int) $o['id'] === (int) $ort['id']) {
                $index = $i;
                break;
            }
        }
        return [
            'vorher'  => $index !== null && $index > 0 ? $liste[$index - 1] : null,
            'nachher' => $index !== null && $index < count($liste) - 1 ? $liste[$index + 1] : null,
        ];
    }

    private function orteInStrasse(int $strasseId): array
    {
        $frei = self::FREI;
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT v.id, str.name AS strasse, v.hausnummer_aktuell AS hausnummer
             FROM verlegeorte v
             JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             JOIN strassen str ON str.id = al.strasse_id
             JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
             WHERE al.strasse_id = ?
             ORDER BY CAST(v.hausnummer_aktuell AS UNSIGNED), v.hausnummer_aktuell, v.id"
        );
        $stmt->execute([$strasseId]);
        return $stmt->fetchAll();
    }

    /** Kartendaten: alle Orte mit Koordinaten */
    public function karte(): array
    {
        $frei   = self::FREI;
        $zaehlt = self::ZAEHLT_STEIN;
        $name   = "IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), CONCAT_WS(' ', p.vorname, p.nachname))";
        return $this->pdo->query(
            "SELECT v.id, ROUND(v.lat, 6) AS lat, ROUND(v.lon, 6) AS lon,
                    str.name AS strasse, v.hausnummer_aktuell AS hausnummer, st.name AS stadtteil,
                    COUNT(DISTINCT CASE WHEN $zaehlt THEN s.id END) AS steine,
                    COUNT(DISTINCT CASE WHEN s.typ = 'schwelle' THEN s.id END) AS schwellen,
                    GROUP_CONCAT(DISTINCT $name ORDER BY s.typ = 'schwelle', p.nachname, p.vorname SEPARATOR '; ') AS namen
             FROM verlegeorte v
             " . self::ADRESSE_JOINS . "
             JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
             LEFT JOIN personen p ON p.id = s.person_id
             WHERE v.lat IS NOT NULL AND v.lon IS NOT NULL
             GROUP BY v.id"
        )->fetchAll();
    }

    // =========================================================================
    // Steine und Personen
    // =========================================================================

    /** Ein freigegebener Stein mit allen Angaben für die Detailseite */
    public function stein(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            str_replace(
                'p.biografie_kurz, p.biografie_dokument_id,',
                'p.biografie_kurz, p.biografie_quelle, p.biografie_dokument_id, p.wikipedia_name AS person_wikipedia, p.wikidata_id_person,
                 s.wikidata_id_stein, s.osm_id, s.lat_override, s.lon_override, v.lat, v.lon, v.beschreibung AS ort_beschreibung, plz.plz,
                 s.beschreibung AS schwelle_beschreibung, s.wikipedia_name AS schwelle_wikipedia,
                 v.grid_n, v.grid_m,',
                $this->steinSelect()
            ) . ' WHERE s.id = ? AND ' . self::FREI
        );
        $stmt->execute([$id]);
        $stein = $stmt->fetch();
        return $stein ?: null;
    }

    /** Erster freigegebener Stein einer Person (für /person/{id}) */
    public function ersterSteinDerPerson(int $personId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT s.id FROM stolpersteine s WHERE s.person_id = ? AND ' . self::FREI . ' ORDER BY s.id LIMIT 1');
        $stmt->execute([$personId]);
        $id = $stmt->fetchColumn();
        if (!$id) {
            // Person nur auf einer Stolperschwelle genannt
            $stmt = $this->pdo->prepare(
                'SELECT s.id FROM stolperstein_personen sp JOIN stolpersteine s ON s.id = sp.stolperstein_id
                 WHERE sp.person_id = ? AND ' . self::FREI . ' ORDER BY s.id LIMIT 1'
            );
            $stmt->execute([$personId]);
            $id = $stmt->fetchColumn();
        }
        return $id ? (int) $id : null;
    }

    /**
     * Personen, an die eine Schwelle erinnert, in der gepflegten Reihenfolge.
     * stein_id: eigener freigegebener Stein der Person (für den Link), sonst null.
     */
    public function personenDerSchwelle(int $schwelleId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id AS person_id, p.titel, p.vorname, p.nachname, p.geburtsname,
                    p.geburtsdatum, p.geburtsdatum_genauigkeit, p.sterbedatum, p.sterbedatum_genauigkeit, sp.bemerkung,
                    (SELECT MIN(s.id) FROM stolpersteine s WHERE s.person_id = p.id AND ' . self::FREI . ') AS stein_id
             FROM stolperstein_personen sp
             JOIN personen p ON p.id = sp.person_id
             WHERE sp.stolperstein_id = ?
             ORDER BY sp.reihenfolge, p.nachname, p.vorname'
        );
        $stmt->execute([$schwelleId]);
        return $stmt->fetchAll();
    }

    /** Freigegebene Schwellen, auf denen eine Person genannt ist */
    public function schwellenDerPerson(int $personId): array
    {
        $stmt = $this->pdo->prepare(
            $this->steinSelect() . ' JOIN stolperstein_personen sp ON sp.stolperstein_id = s.id
             WHERE sp.person_id = ? AND ' . self::FREI . ' ORDER BY s.bezeichnung'
        );
        $stmt->execute([$personId]);
        return $stmt->fetchAll();
    }

    /**
     * Personen mit eigener Personenseite: mehr als ein freigegebener Eintrag (Steine und Nennungen
     * auf Schwellen) oder nur auf Schwellen genannt. Bei genau einem Stein bleibt die Steinseite maßgeblich.
     * @return array<int, true> Person-ID → true
     */
    public function personenMitSeite(): array
    {
        $frei = self::FREI;
        return $this->mitSeite ??= array_fill_keys(array_map('intval', $this->pdo->query(
            "SELECT person_id FROM (
                SELECT s.person_id, 1 AS stein FROM stolpersteine s WHERE $frei AND s.person_id IS NOT NULL
                UNION ALL
                SELECT sp.person_id, 0 FROM stolperstein_personen sp JOIN stolpersteine s ON s.id = sp.stolperstein_id WHERE $frei
             ) t GROUP BY person_id HAVING COUNT(*) > 1 OR SUM(stein) = 0"
        )->fetchAll(\PDO::FETCH_COLUMN)), true);
    }

    /** Person für die Personenseite (nur Personen mit Seite, siehe personenMitSeite) */
    public function person(int $personId): ?array
    {
        if (!isset($this->personenMitSeite()[$personId])) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT p.id AS person_id, p.titel, p.vorname, p.nachname, p.geburtsname,
                    p.geburtsdatum, p.geburtsdatum_genauigkeit, p.sterbedatum, p.sterbedatum_genauigkeit,
                    p.biografie_kurz, p.biografie_quelle, p.biografie_dokument_id,
                    p.wikipedia_name AS person_wikipedia, p.wikidata_id_person
             FROM personen p WHERE p.id = ?'
        );
        $stmt->execute([$personId]);
        return $stmt->fetch() ?: null;
    }

    /** Alle freigegebenen Steine einer Person */
    public function steineDerPerson(int $personId): array
    {
        $stmt = $this->pdo->prepare($this->steinSelect() . ' WHERE s.person_id = ? AND ' . self::FREI . ' ORDER BY s.verlegedatum IS NULL, s.verlegedatum, s.id');
        $stmt->execute([$personId]);
        return $stmt->fetchAll();
    }

    /** Weitere freigegebene Steine derselben Person */
    public function weitereSteineDerPerson(int $personId, int $ohneStein): array
    {
        $stmt = $this->pdo->prepare($this->steinSelect() . ' WHERE s.person_id = ? AND s.id <> ? AND ' . self::FREI . ' ORDER BY s.id');
        $stmt->execute([$personId, $ohneStein]);
        return $stmt->fetchAll();
    }

    /**
     * Dokumente einer Person (nur extern verlinkbare): Biografie zuerst.
     * Der lokale Spiegel (spiegel_pfad) wird bewusst nicht gelesen.
     */
    public function dokumenteDerPerson(int $personId, ?int $biografieId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT d.id, d.titel, d.beschreibung_kurz, d.typ, d.quelle_url, d.quelle, d.groesse_bytes, d.url_status, d.url_geprueft_am,
                    q.anzeigename AS quelle_name, q.url AS quelle_website
             FROM dokumente d
             LEFT JOIN quellen q ON q.domain = d.quelle
             WHERE d.quelle_url IS NOT NULL AND d.quelle_url <> \'\'
               AND (d.id = ? OR EXISTS (SELECT 1 FROM dokument_personen dp WHERE dp.dokument_id = d.id AND dp.person_id = ?))
             ORDER BY d.id = ? DESC, d.titel'
        );
        $stmt->execute([$biografieId ?? 0, $personId, $biografieId ?? 0]);
        return $stmt->fetchAll();
    }

    /** Öffentliche Nachweise einer Person in Archiven und Datenbanken (nur Verweise) */
    public function nachweiseDerPerson(int $personId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.kennung, n.url, n.angabe, q.anzeigename AS quelle_name, q.url_muster
             FROM personen_nachweise n JOIN quellen q ON q.id = n.quelle_id
             WHERE n.person_id = ? AND n.oeffentlich = 1
             ORDER BY q.anzeigename, n.angabe, n.kennung, n.id'
        );
        $stmt->execute([$personId]);
        $liste = [];
        foreach ($stmt->fetchAll() as $n) {
            $link = \Stolpersteine\Repository\NachweisRepository::link($n['url_muster'], $n['kennung'], $n['url']);
            if ($link !== null) {
                $liste[] = ['quelle' => $n['quelle_name'], 'angabe' => $n['angabe'], 'link' => $link];
            }
        }
        return $liste;
    }

    /** Quellen der öffentlichen Nachweise mit Anzahl (nur Personen mit freigegebenem Eintrag) */
    public function nachweisQuellen(): array
    {
        $frei = self::FREI;
        return $this->pdo->query(
            "SELECT q.anzeigename AS name, q.url, q.nutzungshinweis, COUNT(*) AS nachweise
             FROM personen_nachweise n JOIN quellen q ON q.id = n.quelle_id
             WHERE n.oeffentlich = 1
               AND (EXISTS (SELECT 1 FROM stolpersteine s WHERE s.person_id = n.person_id AND $frei)
                    OR EXISTS (SELECT 1 FROM stolperstein_personen sp JOIN stolpersteine s ON s.id = sp.stolperstein_id
                               WHERE sp.person_id = n.person_id AND $frei))
             GROUP BY q.id, q.anzeigename, q.url, q.nutzungshinweis
             ORDER BY nachweise DESC, q.anzeigename"
        )->fetchAll();
    }

    /** Personenregister: alle Personen mit freigegebenem Stein */
    public function personen(): array
    {
        $frei = self::FREI;
        return $this->pdo->query(
            "SELECT p.id AS person_id, MIN(s.id) AS id, p.titel, p.vorname, p.nachname, p.geburtsname,
                    p.geburtsdatum, p.geburtsdatum_genauigkeit, p.sterbedatum, p.sterbedatum_genauigkeit,
                    MIN(str.name) AS strasse, MIN(v.hausnummer_aktuell) AS hausnummer, MIN(st.name) AS stadtteil,
                    NULL AS schwelle
             FROM personen p
             JOIN stolpersteine s ON s.person_id = p.id AND $frei
             JOIN verlegeorte v ON v.id = s.verlegeort_id
             " . self::ADRESSE_JOINS . "
             GROUP BY p.id
             UNION ALL
             -- Personen ohne eigenen Stein, die auf einer Stolperschwelle genannt sind: Link auf die Schwelle
             SELECT p.id, MIN(s.id), p.titel, p.vorname, p.nachname, p.geburtsname,
                    p.geburtsdatum, p.geburtsdatum_genauigkeit, p.sterbedatum, p.sterbedatum_genauigkeit,
                    MIN(str.name), MIN(v.hausnummer_aktuell), MIN(st.name),
                    MIN(s.bezeichnung)
             FROM personen p
             JOIN stolperstein_personen sp ON sp.person_id = p.id
             JOIN stolpersteine s ON s.id = sp.stolperstein_id AND $frei
             JOIN verlegeorte v ON v.id = s.verlegeort_id
             " . self::ADRESSE_JOINS . "
             WHERE NOT EXISTS (SELECT 1 FROM stolpersteine s2 WHERE s2.person_id = p.id AND s2.status = 'freigegeben')
             GROUP BY p.id
             ORDER BY nachname, vorname, geburtsdatum"
        )->fetchAll();
    }

    /**
     * Steinliste mit Filtern und Seitenaufteilung.
     * @return array{zeilen: array, gesamt: int}
     */
    public function steine(array $filter, int $seite, int $proSeite): array
    {
        [$where, $werte] = $this->steinFilter($filter);
        $sortierung = match ($filter['sort'] ?? 'name') {
            'verlegt' => 's.verlegedatum DESC, p.nachname',
            'ort'     => 'str.name, CAST(v.hausnummer_aktuell AS UNSIGNED), p.nachname',
            'geboren' => 'p.geburtsdatum IS NULL, p.geburtsdatum, p.nachname',
            default   => 'p.nachname, p.vorname',
        };

        $zaehl = $this->pdo->prepare(
            'SELECT COUNT(*) FROM stolpersteine s JOIN personen p ON p.id = s.person_id JOIN verlegeorte v ON v.id = s.verlegeort_id '
            . self::ADRESSE_JOINS . ' WHERE ' . $where
        );
        $zaehl->execute($werte);
        $gesamt = (int) $zaehl->fetchColumn();

        $stmt = $this->pdo->prepare(
            $this->steinSelect() . ' WHERE ' . $where . ' ORDER BY ' . $sortierung
            . ' LIMIT ' . max(1, $proSeite) . ' OFFSET ' . max(0, ($seite - 1) * $proSeite)
        );
        $stmt->execute($werte);
        return ['zeilen' => $stmt->fetchAll(), 'gesamt' => $gesamt];
    }

    /** Alle freigegebenen Stolperschwellen (Übersicht über der Steinliste) */
    public function schwellen(): array
    {
        return $this->pdo->query(
            $this->steinSelect() . " WHERE " . self::FREI . " AND s.typ = 'schwelle' ORDER BY s.bezeichnung, s.id"
        )->fetchAll();
    }

    /** WHERE-Teil für Steinlisten und erweiterte Suche */
    public function steinFilter(array $f, bool $mitSchwellen = false): array
    {
        $where = [$mitSchwellen ? self::FREI : self::FREI_STEIN];
        $werte = [];
        $jahr  = static fn($v) => is_numeric($v) && (int) $v >= 1700 && (int) $v <= 2100 ? (int) $v : null;

        if (($j = $jahr($f['verlegejahr'] ?? null)) !== null) {
            $where[] = 'YEAR(s.verlegedatum) = ?';
            $werte[] = $j;
        }
        if (in_array($f['zustand'] ?? '', ['verfuegbar', 'stein_fehlend', 'kein_stein', 'beschaedigt', 'unleserlich'], true)) {
            $where[] = 's.zustand = ?';
            $werte[] = $f['zustand'];
        }
        if (!empty($f['mit_foto'])) {
            $where[] = '(' . self::fotoErlaubt('s') . ' OR EXISTS (SELECT 1 FROM verlegeort_foto_zuschnitte zz JOIN verlegeort_fotos ff ON ff.id = zz.verlegeort_foto_id
                         WHERE zz.stolperstein_id = s.id AND ' . self::fotoErlaubt('ff') . '))';
        }
        if (!empty($f['mit_biografie'])) {
            $where[] = '(p.biografie_dokument_id IS NOT NULL OR EXISTS (SELECT 1 FROM dokument_personen dp WHERE dp.person_id = p.id))';
        }
        if (!empty($f['stadtteil_id'])) {
            $where[] = 'al.stadtteil_id = ?';
            $werte[] = (int) $f['stadtteil_id'];
        }
        foreach (['nachname' => 'p.nachname', 'vorname' => 'p.vorname', 'geburtsname' => 'p.geburtsname', 'strasse' => 'str.name'] as $feld => $spalte) {
            $text = trim((string) ($f[$feld] ?? ''));
            if ($text !== '') {
                $where[] = "$spalte LIKE ?";
                $werte[] = '%' . addcslashes($text, '%_\\') . '%';
            }
        }
        $inschrift = trim((string) ($f['inschrift'] ?? ''));
        if ($inschrift !== '') {
            $where[] = 's.inschrift LIKE ?';
            $werte[] = '%' . addcslashes($inschrift, '%_\\') . '%';
        }
        foreach (['geboren' => 'p.geburtsdatum', 'gestorben' => 'p.sterbedatum', 'verlegt' => 's.verlegedatum'] as $feld => $spalte) {
            if (($von = $jahr($f[$feld . '_von'] ?? null)) !== null) {
                $where[] = "YEAR($spalte) >= ?";
                $werte[] = $von;
            }
            if (($bis = $jahr($f[$feld . '_bis'] ?? null)) !== null) {
                $where[] = "YEAR($spalte) <= ?";
                $werte[] = $bis;
            }
        }
        return [implode(' AND ', $where), $werte];
    }

    /** Verlegejahre (für Filter) */
    public function verlegejahre(): array
    {
        return array_map('intval', $this->pdo->query(
            'SELECT DISTINCT YEAR(s.verlegedatum) FROM stolpersteine s WHERE ' . self::FREI_STEIN . ' AND s.verlegedatum IS NOT NULL ORDER BY 1 DESC'
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Zuletzt verlegte Steine */
    public function zuletztVerlegt(int $anzahl = 6): array
    {
        $stmt = $this->pdo->prepare(
            $this->steinSelect() . " WHERE " . self::FREI_STEIN . " AND s.zustand <> 'kein_stein' AND s.verlegedatum IS NOT NULL
             ORDER BY s.verlegedatum DESC, s.id DESC LIMIT " . max(1, min(24, $anzahl))
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** Geburts- und Todestage (nur taggenaue Angaben) an einem Kalendertag */
    public function anDiesemTag(int $monat, int $tag): array
    {
        $stmt = $this->pdo->prepare(
            $this->steinSelect() . " WHERE " . self::FREI_STEIN . " AND (
                (p.geburtsdatum_genauigkeit = 'tag' AND MONTH(p.geburtsdatum) = ? AND DAY(p.geburtsdatum) = ?)
             OR (p.sterbedatum_genauigkeit  = 'tag' AND MONTH(p.sterbedatum)  = ? AND DAY(p.sterbedatum)  = ?))
             GROUP BY s.person_id
             ORDER BY p.nachname, p.vorname LIMIT 12"
        );
        $stmt->execute([$monat, $tag, $monat, $tag]);
        return $stmt->fetchAll();
    }

    // =========================================================================
    // Quellen- und Bildnachweisseite, Sitemap
    // =========================================================================

    /** Alle gezeigten Fremdfotos mit Urheber und Lizenz */
    public function bildnachweise(): array
    {
        $frei = self::FREI;
        return $this->pdo->query(
            "SELECT 'stein' AS typ, s.id, s.wikimedia_commons, s.foto_lizenz_autor, s.foto_lizenz_name, s.foto_lizenz_url, s.foto_eigenes,
                    IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), CONCAT_WS(' ', p.vorname, p.nachname)) AS bezug, s.id AS link_id
             FROM stolpersteine s LEFT JOIN personen p ON p.id = s.person_id
             WHERE $frei AND " . self::fotoErlaubt('s') . "
             UNION ALL
             SELECT 'ortfoto', f.id, f.wikimedia_commons, f.foto_lizenz_autor, f.foto_lizenz_name, f.foto_lizenz_url, f.foto_eigenes,
                    CONCAT_WS(' ', str.name, v.hausnummer_aktuell), v.id
             FROM verlegeort_fotos f
             JOIN verlegeorte v ON v.id = f.verlegeort_id
             LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             LEFT JOIN strassen str ON str.id = al.strasse_id
             WHERE " . self::fotoErlaubt('f') . "
               AND EXISTS (SELECT 1 FROM stolpersteine s WHERE s.verlegeort_id = v.id AND $frei)"
        )->fetchAll();
    }

    /** Dokumentquellen mit Anzahl verlinkter Dokumente (nur öffentliche Personen) */
    public function dokumentQuellen(): array
    {
        $frei = self::FREI;
        return $this->pdo->query(
            "SELECT COALESCE(q.anzeigename, d.quelle) AS name, d.quelle AS domain, q.url, q.nutzungshinweis, COUNT(DISTINCT d.id) AS dokumente
             FROM dokumente d
             LEFT JOIN quellen q ON q.domain = d.quelle
             WHERE d.quelle_url IS NOT NULL AND d.quelle IS NOT NULL AND d.quelle <> ''
               AND EXISTS (SELECT 1 FROM personen p JOIN stolpersteine s ON s.person_id = p.id AND $frei
                           WHERE p.biografie_dokument_id = d.id
                              OR EXISTS (SELECT 1 FROM dokument_personen dp WHERE dp.dokument_id = d.id AND dp.person_id = p.id))
             GROUP BY d.quelle, q.anzeigename, q.url, q.nutzungshinweis
             ORDER BY dokumente DESC"
        )->fetchAll();
    }

    /** IDs und Namen für die Sitemap */
    public function sitemap(): array
    {
        $frei = self::FREI;
        return [
            // Felder wie auf der Steinseite, damit die Sitemap dasselbe Bild nennt (Bilder::fuerStein)
            'steine' => $this->pdo->query(
                preg_replace('/^SELECT /', 'SELECT GREATEST(s.geaendert_am, COALESCE(p.geaendert_am, s.geaendert_am)) AS geaendert, ', $this->steinSelect())
                . " WHERE $frei"
            )->fetchAll(),
            'personen' => array_values(array_filter($this->pdo->query(
                'SELECT p.id AS person_id, p.titel, p.vorname, p.nachname, p.geaendert_am AS geaendert FROM personen p'
            )->fetchAll(), fn($p) => isset($this->personenMitSeite()[(int) $p['person_id']]))),
            'orte' => $this->pdo->query(
                "SELECT v.id, str.name AS strasse, v.hausnummer_aktuell AS hausnummer, MAX(GREATEST(v.geaendert_am, s.geaendert_am)) AS geaendert
                 FROM verlegeorte v
                 LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
                 LEFT JOIN strassen str ON str.id = al.strasse_id
                 JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
                 GROUP BY v.id"
            )->fetchAll(),
        ];
    }

    // =========================================================================
    // Suche
    // =========================================================================

    /**
     * Freitextsuche über den Suchindex (Personen- und Lagefelder), optional kombiniert mit Filtern.
     * @return array<int, array> Steine mit Relevanz
     */
    public function sucheSteine(string $boolean, array $kurzeWoerter, array $filter, int $limit = 200): array
    {
        // Platzhalter strikt in Textreihenfolge: SELECT-Relevanz, Filter, MATCH, LIKE
        [$where, $filterWerte] = $this->steinFilter($filter, true);
        $relevanz = '0';
        $werte    = [];
        if ($boolean !== '') {
            $relevanz = 'MATCH(si.personen_anteil, si.lage_anteil, si.dokumente_anteil) AGAINST (? IN BOOLEAN MODE)';
            $werte[]  = $boolean;
        }
        $werte = array_merge($werte, $filterWerte);
        if ($boolean !== '') {
            $where  .= ' AND ' . $relevanz;
            $werte[] = $boolean;
        }
        foreach ($kurzeWoerter as $wort) {
            // Wörter unter der FULLTEXT-Mindestlänge: LIKE auf Namen und Straße
            $where .= ' AND (p.nachname LIKE ? OR p.vorname LIKE ? OR p.geburtsname LIKE ? OR str.name LIKE ? OR s.bezeichnung LIKE ?)';
            $muster = addcslashes($wort, '%_\\') . '%';
            array_push($werte, $muster, $muster, $muster, $muster, $muster);
        }

        $sql = str_replace('SELECT s.id,', 'SELECT ' . $relevanz . ' AS relevanz, s.id,', $this->steinSelect())
            . ' LEFT JOIN suchindex si ON si.stolperstein_id = s.id'
            . ' WHERE ' . $where
            . ' ORDER BY relevanz DESC, COALESCE(p.nachname, s.bezeichnung), p.vorname LIMIT ' . max(1, min(500, $limit));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($werte);
        return $stmt->fetchAll();
    }

    /** Orte, deren Adresse oder Stadtteil passt */
    public function sucheOrte(string $text, int $limit = 20): array
    {
        $text = trim($text);
        if (mb_strlen($text) < 2) {
            return [];
        }
        $frei = self::FREI;
        // „Breiter Weg 12“: Hausnummer abtrennen
        $nummer = null;
        if (preg_match('/^(.*\D)\s+(\d+\s*[a-z]?)$/iu', $text, $m)) {
            $text   = trim($m[1]);
            $nummer = str_replace(' ', '', $m[2]);
        }
        $muster = '%' . addcslashes($text, '%_\\') . '%';
        $name = self::KURZNAME;
        $sql = "SELECT v.id, str.name AS strasse, v.hausnummer_aktuell AS hausnummer, st.name AS stadtteil,
                       COUNT(DISTINCT s.id) AS steine,
                       GROUP_CONCAT(DISTINCT $name ORDER BY s.typ = 'schwelle', $name SEPARATOR ', ') AS familien
                FROM verlegeorte v
                " . self::ADRESSE_JOINS . "
                JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
                LEFT JOIN personen p ON p.id = s.person_id
                WHERE (str.name LIKE ? OR st.name LIKE ?)";
        $werte = [$muster, $muster];
        if ($nummer !== null) {
            $sql    .= ' AND REPLACE(v.hausnummer_aktuell, \' \', \'\') = ?';
            $werte[] = $nummer;
        }
        $sql .= ' GROUP BY v.id ORDER BY str.name, CAST(v.hausnummer_aktuell AS UNSIGNED) LIMIT ' . max(1, $limit);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($werte);
        return $stmt->fetchAll();
    }

    /**
     * Volltextsuche in Dokumenttexten. Nur Dokumente öffentlicher Personen.
     * Liefert je Dokument den Text (nur für den Ausschnitt, nie zur Ausgabe) und einen Stein der Person.
     */
    public function sucheDokumente(string $boolean, int $limit = 50): array
    {
        if ($boolean === '') {
            return [];
        }
        $frei = self::FREI;
        $stmt = $this->pdo->prepare(
            "SELECT d.id AS dokument_id, d.titel, d.quelle, q.anzeigename AS quelle_name, dt.text,
                    MATCH(dt.text) AGAINST (? IN BOOLEAN MODE) AS relevanz,
                    (SELECT MIN(s.id) FROM stolpersteine s
                       JOIN personen p ON p.id = s.person_id
                      WHERE $frei AND (p.biografie_dokument_id = d.id
                         OR EXISTS (SELECT 1 FROM dokument_personen dp WHERE dp.dokument_id = d.id AND dp.person_id = p.id))) AS stein_id
             FROM dokument_texte dt
             JOIN dokumente d ON d.id = dt.dokument_id
             LEFT JOIN quellen q ON q.domain = d.quelle
             WHERE MATCH(dt.text) AGAINST (? IN BOOLEAN MODE)
             HAVING stein_id IS NOT NULL
             ORDER BY relevanz DESC
             LIMIT " . max(1, min(200, $limit))
        );
        $stmt->execute([$boolean, $boolean]);
        return $stmt->fetchAll();
    }

    /** Ähnlich klingende Nachnamen (bei null Treffern) */
    public function aehnlicheNamen(string $wort, int $limit = 6): array
    {
        $wort = trim($wort);
        if (mb_strlen($wort) < 3) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT p.nachname FROM personen p JOIN stolpersteine s ON s.person_id = p.id AND " . self::FREI . "
             WHERE SOUNDEX(p.nachname) = SOUNDEX(?) OR p.nachname LIKE ?
             ORDER BY p.nachname LIMIT " . max(1, $limit)
        );
        $stmt->execute([$wort, addcslashes(mb_substr($wort, 0, 3), '%_\\') . '%']);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** Vorschläge beim Tippen: Personen, Straßen, Stadtteile */
    public function vorschlaege(string $text, int $limit = 8): array
    {
        $text = trim($text);
        if (mb_strlen($text) < 2) {
            return [];
        }
        $frei   = self::FREI;
        $anfang = addcslashes($text, '%_\\') . '%';
        $wort   = '% ' . addcslashes($text, '%_\\') . '%';

        $personen = $this->pdo->prepare(
            "SELECT p.id AS person_id, (SELECT MIN(s.id) FROM stolpersteine s WHERE s.person_id = p.id AND $frei) AS id,
                    p.titel, p.vorname, p.nachname, p.geburtsdatum, p.sterbedatum
             FROM personen p
             WHERE (p.nachname LIKE ? OR p.vorname LIKE ? OR p.geburtsname LIKE ? OR CONCAT_WS(' ', p.vorname, p.nachname) LIKE ?)
               AND (EXISTS (SELECT 1 FROM stolpersteine s WHERE s.person_id = p.id AND $frei)
                    OR EXISTS (SELECT 1 FROM stolperstein_personen sp JOIN stolpersteine s ON s.id = sp.stolperstein_id WHERE sp.person_id = p.id AND $frei))
             ORDER BY p.nachname, p.vorname LIMIT " . max(1, $limit)
        );
        $personen->execute([$anfang, $anfang, $anfang, $anfang]);

        $strassen = $this->pdo->prepare(
            "SELECT str.name AS strasse, COUNT(DISTINCT v.id) AS orte, MIN(v.id) AS ort_id
             FROM strassen str
             JOIN adress_lokationen al ON al.strasse_id = str.id
             JOIN verlegeorte v ON v.adress_lokation_id = al.id
             JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
             WHERE str.name LIKE ? OR str.name LIKE ?
             GROUP BY str.id ORDER BY str.name LIMIT 5"
        );
        $strassen->execute([$anfang, $wort]);

        $schwellen = $this->pdo->prepare(
            "SELECT s.id, s.typ, s.bezeichnung, str.name AS strasse, v.hausnummer_aktuell AS hausnummer
             FROM stolpersteine s
             JOIN verlegeorte v ON v.id = s.verlegeort_id
             " . self::ADRESSE_JOINS . "
             WHERE $frei AND s.typ = 'schwelle' AND (s.bezeichnung LIKE ? OR s.bezeichnung LIKE ?
                OR EXISTS (SELECT 1 FROM stolperstein_personen sp JOIN personen pg ON pg.id = sp.person_id
                            WHERE sp.stolperstein_id = s.id
                              AND (pg.nachname LIKE ? OR pg.vorname LIKE ? OR pg.geburtsname LIKE ? OR CONCAT_WS(' ', pg.vorname, pg.nachname) LIKE ?)))
             ORDER BY s.bezeichnung LIMIT 3"
        );
        // Auch über die Namen der genannten Personen (die oft zusätzlich einen eigenen Stein haben)
        $schwellen->execute([$anfang, $wort, $anfang, $anfang, $anfang, $anfang]);

        $stadtteile = $this->pdo->prepare(
            "SELECT DISTINCT st.id, st.name
             FROM stadtteile st
             JOIN adress_lokationen al ON al.stadtteil_id = st.id
             JOIN verlegeorte v ON v.adress_lokation_id = al.id
             JOIN stolpersteine s ON s.verlegeort_id = v.id AND $frei
             WHERE st.name LIKE ? OR st.name LIKE ?
             ORDER BY st.name LIMIT 3"
        );
        $stadtteile->execute([$anfang, $wort]);

        $ergebnis = [
            'personen'   => $personen->fetchAll(),
            'schwellen'  => $schwellen->fetchAll(),
            'strassen'   => $strassen->fetchAll(),
            'stadtteile' => $stadtteile->fetchAll(),
        ];
        Logger::get()->debug('Vorschläge', ['text' => $text, 'treffer' => array_map('count', $ergebnis)]);
        return $ergebnis;
    }
}
