<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Database;
use Stolpersteine\Repository\AuditRepository;

/**
 * Änderungsprotokoll (nur Admin): Audit-Log filtern, Änderungen feldweise aufbereiten,
 * betroffene Objekte mit sprechendem Namen und Sprungziel versehen.
 */
final class AuditService
{
    /** Fachliche Objekttypen → Tabellen im Audit-Log */
    public const TYPEN = [
        'stein'      => ['label' => 'Stolperstein',  'tabellen' => ['stolpersteine', 'stolperstein_personen']],
        'person'     => ['label' => 'Person',        'tabellen' => ['personen', 'personen_nachweise']],
        'verlegeort' => ['label' => 'Verlegeort',    'tabellen' => ['verlegeorte']],
        'foto'       => ['label' => 'Foto',          'tabellen' => ['verlegeort_fotos', 'verlegeort_foto_zuschnitte']],
        'dokument'   => ['label' => 'Dokument',      'tabellen' => ['dokumente', 'spiegelkopien']],
        'adresse'    => ['label' => 'Adresse',       'tabellen' => ['staedte', 'stadtteile', 'strassen', 'plz', 'adress_lokationen']],
        'website'    => ['label' => 'Website',       'tabellen' => ['konfiguration', 'quellen', 'hinweise']],
        'template'   => ['label' => 'Template',      'tabellen' => ['templates']],
        'wikidata'   => ['label' => 'Wikidata-Abgleich', 'tabellen' => ['wikidata_akzeptiert']],
        'benutzer'   => ['label' => 'Benutzer',      'tabellen' => ['benutzer']],
    ];

    /** Aktionen von Technikläufen und Anmeldungen – standardmäßig ausgeblendet */
    public const TECHNISCHE_AKTIONEN = ['URL_CHECK', 'REFRESH_DATEINAME', 'SPIEGEL', 'LIZENZ', 'LOGIN', 'LOGOUT'];

    /** Bezeichnung je Tabelle (Untertyp innerhalb des fachlichen Typs) */
    private const TABELLEN_LABEL = [
        'stolpersteine' => 'Stolperstein', 'stolperstein_personen' => 'Personen auf Schwelle',
        'personen' => 'Person', 'personen_nachweise' => 'Nachweis', 'verlegeorte' => 'Verlegeort',
        'verlegeort_fotos' => 'Foto', 'verlegeort_foto_zuschnitte' => 'Zuschnitte',
        'dokumente' => 'Dokument', 'spiegelkopien' => 'Spiegelkopien',
        'staedte' => 'Stadt', 'stadtteile' => 'Stadtteil', 'strassen' => 'Straße', 'plz' => 'PLZ',
        'adress_lokationen' => 'Adresse', 'konfiguration' => 'Konfiguration', 'quellen' => 'Quelle',
        'hinweise' => 'Hinweis', 'templates' => 'Template', 'benutzer' => 'Benutzer',
        'wikidata_akzeptiert' => 'Akzeptierter Unterschied',
    ];

    /** Deutsche Feldnamen; nicht genannte Felder erscheinen mit ihrem Spaltennamen */
    public const FELDNAMEN = [
        'inschrift' => 'Inschrift', 'status' => 'Status', 'zustand' => 'Zustand', 'hinweis' => 'Hinweis',
        'vorname' => 'Vorname', 'nachname' => 'Nachname', 'geburtsname' => 'Geburtsname', 'titel' => 'Titel',
        'geburtsdatum' => 'Geburtsdatum', 'sterbedatum' => 'Sterbedatum',
        'geburtsdatum_genauigkeit' => 'Genauigkeit Geburtsdatum', 'sterbedatum_genauigkeit' => 'Genauigkeit Sterbedatum',
        'biografie_kurz' => 'Kurzbiografie', 'bemerkung' => 'Bemerkung', 'wikipedia_name' => 'Wikipedia-Artikel',
        'wikidata_id_person' => 'Wikidata (Person)', 'wikidata_id_stein' => 'Wikidata (Stein)', 'wikidata_id' => 'Wikidata',
        'person_id' => 'Person', 'verlegeort_id' => 'Verlegeort', 'bezeichnung' => 'Bezeichnung',
        'beschreibung' => 'Beschreibung', 'verlegedatum' => 'Verlegedatum', 'typ' => 'Typ',
        'pos_x' => 'Position Spalte', 'pos_y' => 'Position Zeile', 'lat_override' => 'Breite (eigen)',
        'lon_override' => 'Länge (eigen)', 'lat' => 'Breite', 'lon' => 'Länge',
        'foto_pfad' => 'Foto', 'wikimedia_commons' => 'Commons-Datei', 'osm_id' => 'OSM-ID',
        'foto_lizenz_autor' => 'Lizenz Autor', 'foto_lizenz_name' => 'Lizenz', 'foto_lizenz_url' => 'Lizenz-URL',
        'foto_eigenes' => 'Eigenes Foto', 'foto_aufnahme_datum' => 'Aufnahmedatum', 'aufnahme_datum' => 'Aufnahmedatum',
        'adress_lokation_id' => 'Adresse', 'hausnummer_aktuell' => 'Hausnummer', 'bemerkung_historisch' => 'Damalige Wohnadresse',
        'adresse_alt' => 'Historische Adresse', 'grid_n' => 'Raster Spalten', 'grid_m' => 'Raster Zeilen',
        'raster_beschreibung' => 'Raster-Beschreibung', 'lageplan_drehung' => 'Lageplan-Drehung',
        'name' => 'Name', 'stadt_id' => 'Stadt', 'stadtteil_id' => 'Stadtteil', 'strasse_id' => 'Straße', 'plz_id' => 'PLZ',
        'wikipedia_stadtteil' => 'Wikipedia (Stadtteil)', 'wikipedia_stolpersteine' => 'Wikipedia-Liste',
        'quelle_url' => 'Quell-URL', 'dateiname' => 'Dateiname', 'personen' => 'Personen', 'hauptbild' => 'Hauptbild',
        'reihenfolge' => 'Reihenfolge', 'inhalt' => 'Inhalt', 'aktiv' => 'Aktiv', 'version' => 'Version',
        'benutzername' => 'Benutzername', 'email' => 'E-Mail', 'rolle' => 'Rolle',
        'hash' => 'Prüfsumme', 'commons_sha1' => 'Commons-Prüfsumme', 'vollbild_entfernt_am' => 'Vollbild entfernt am',
        'beschreibung_kurz' => 'Kurzbeschreibung', 'url_status' => 'Link-Status', 'spiegel_pfad' => 'Spiegelkopie',
        'groesse_bytes' => 'Größe', 'stolperstein_id' => 'Stolperstein', 'anzahl_personen' => 'Anzahl Personen',
        'raster_breite' => 'Rasterbreite', 'biografie_quelle' => 'Biografie-Quelle', 'biografie_dokument_id' => 'Biografie-Dokument',
        'domain' => 'Domain', 'anzeigename' => 'Anzeigename', 'url' => 'URL', 'nutzungshinweis' => 'Nutzungshinweis',
        'website_foto_id' => 'Website-Bild', 'aktiv_seit' => 'Aktiv seit', 'vorgaenger_id' => 'Vorgängerversion',
        'wikidata_liste' => 'Wikidata (Liste)', 'qid' => 'Wikidata-Objekt', 'feld' => 'Feld',
        'wert_db' => 'Wert DB', 'wert_wikidata' => 'Wert Wikidata', 'begruendung' => 'Begründung',
    ];

    /** Felder für den Feldfilter der Protokollseite (fachlich wichtig) */
    public const FILTERFELDER = [
        ['feld' => 'inschrift', 'label' => 'Inschrift'], ['feld' => 'status', 'label' => 'Status'],
        ['feld' => 'zustand', 'label' => 'Zustand'], ['feld' => 'hinweis', 'label' => 'Hinweis'],
        ['feld' => 'nachname', 'label' => 'Nachname'], ['feld' => 'vorname', 'label' => 'Vorname'],
        ['feld' => 'geburtsname', 'label' => 'Geburtsname'], ['feld' => 'titel', 'label' => 'Titel'],
        ['feld' => 'geburtsdatum', 'label' => 'Geburtsdatum'], ['feld' => 'sterbedatum', 'label' => 'Sterbedatum'],
        ['feld' => 'wikipedia_name', 'label' => 'Wikipedia-Artikel'], ['feld' => 'verlegeort_id', 'label' => 'Verlegeort (Stein)'],
        ['feld' => 'person_id', 'label' => 'Person (Stein)'], ['feld' => 'adress_lokation_id', 'label' => 'Adresse (Verlegeort)'],
        ['feld' => 'hausnummer_aktuell', 'label' => 'Hausnummer'], ['feld' => 'beschreibung', 'label' => 'Beschreibung'],
        ['feld' => 'bemerkung_historisch', 'label' => 'Damalige Wohnadresse'], ['feld' => 'stadtteil_id', 'label' => 'Stadtteil (Adresse)'],
        ['feld' => 'verlegedatum', 'label' => 'Verlegedatum'], ['feld' => 'wikimedia_commons', 'label' => 'Commons-Datei'],
    ];

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** Ist die Kennung ein Skript/Systemlauf statt eines Menschen? */
    public static function istSystem(string $benutzer): bool
    {
        return (bool) preg_match('/^(migration-|korrektur|wiederherstellung$|claude$|system$|cron)/', $benutzer);
    }

    /**
     * @param array{von?: ?string, bis?: ?string, benutzer?: list<string>, typ?: list<string>, aktion?: list<string>,
     *              technisch?: bool, datensatz_id?: ?int, q?: ?string, seite?: int, pro_seite?: int} $f
     */
    public function suchen(array $f): array
    {
        [$where, $bind] = $this->bedingungen($f);
        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM audit_log $sqlWhere");
        $stmt->execute($bind);
        $gesamt = (int) $stmt->fetchColumn();

        $proSeite = max(10, min(200, (int) ($f['pro_seite'] ?? 50)));
        $seite    = max(1, (int) ($f['seite'] ?? 1));
        $offset   = ($seite - 1) * $proSeite;
        $stmt = $this->pdo->prepare(
            "SELECT id, benutzer, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt
             FROM audit_log $sqlWhere ORDER BY id DESC LIMIT $proSeite OFFSET $offset"
        );
        $stmt->execute($bind);
        $zeilen = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'eintraege' => $this->aufbereiten($zeilen),
            'gesamt'    => $gesamt,
            'seite'     => $seite,
            'pro_seite' => $proSeite,
        ];
    }

    /**
     * Alle Einträge zu einem Objekt (neueste zuerst), wahlweise samt zugehöriger Objekte:
     * Stein → Person(en); Person → ihre Steine; Verlegeort → Steine, Fotos, Adresse.
     */
    public function objektVerlauf(string $typ, int $id, bool $verbundene, int $limit = 500): array
    {
        $ziele = $this->objektTabellen($typ, $id, $verbundene);
        $teile = [];
        $bind  = [];
        foreach ($ziele as $tabelle => $ids) {
            $ids = array_values(array_unique(array_filter($ids)));
            if ($ids === []) {
                continue;
            }
            $teile[] = '(tabelle = ? AND datensatz_id IN (' . implode(',', array_fill(0, count($ids), '?')) . '))';
            array_push($bind, $tabelle, ...$ids);
        }
        if ($teile === []) {
            return ['eintraege' => [], 'gesamt' => 0];
        }
        $where = implode(' OR ', $teile);
        $stmt  = $this->pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE $where");
        $stmt->execute($bind);
        $gesamt = (int) $stmt->fetchColumn();
        $stmt = $this->pdo->prepare(
            "SELECT id, benutzer, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt
             FROM audit_log WHERE $where ORDER BY id DESC LIMIT $limit"
        );
        $stmt->execute($bind);
        return ['eintraege' => $this->aufbereiten($stmt->fetchAll(PDO::FETCH_ASSOC)), 'gesamt' => $gesamt];
    }

    /** @return array<string, list<int>> Tabelle → ids */
    private function objektTabellen(string $typ, int $id, bool $verbundene): array
    {
        $spalte = function (string $sql, array $p): array {
            $st = $this->pdo->prepare($sql);
            $st->execute($p);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        };
        switch ($typ) {
            case 'stein':
                $z = ['stolpersteine' => [$id], 'stolperstein_personen' => [$id]];
                if ($verbundene) {
                    $z['personen'] = $spalte('SELECT person_id FROM stolpersteine WHERE id = ? AND person_id IS NOT NULL
                                              UNION SELECT person_id FROM stolperstein_personen WHERE stolperstein_id = ?', [$id, $id]);
                }
                return $z;
            case 'person':
                // Nachweise der Person, auch gelöschte (person_id steht in der INSERT-/DELETE-Zeile)
                $z = ['personen' => [$id], 'personen_nachweise' => $spalte(
                    "SELECT id FROM personen_nachweise WHERE person_id = ?
                     UNION SELECT datensatz_id FROM audit_log WHERE tabelle = 'personen_nachweise'
                       AND (JSON_VALUE(neuwert, '$.person_id') = ? OR JSON_VALUE(altwert, '$.person_id') = ?)", [$id, $id, $id])];
                if ($verbundene) {
                    $steine = $spalte('SELECT id FROM stolpersteine WHERE person_id = ?
                                       UNION SELECT stolperstein_id FROM stolperstein_personen WHERE person_id = ?', [$id, $id]);
                    $z['stolpersteine'] = $steine;
                    $z['stolperstein_personen'] = $steine;
                }
                return $z;
            case 'verlegeort':
                $z = ['verlegeorte' => [$id]];
                if ($verbundene) {
                    $steine = $spalte('SELECT id FROM stolpersteine WHERE verlegeort_id = ?', [$id]);
                    $fotos  = $spalte('SELECT id FROM verlegeort_fotos WHERE verlegeort_id = ?', [$id]);
                    $z['stolpersteine'] = $steine;
                    $z['stolperstein_personen'] = $steine;
                    $z['verlegeort_fotos'] = $fotos;
                    $z['verlegeort_foto_zuschnitte'] = $fotos;
                    $z['adress_lokationen'] = $spalte('SELECT adress_lokation_id FROM verlegeorte WHERE id = ? AND adress_lokation_id IS NOT NULL', [$id]);
                }
                return $z;
        }
        throw new \InvalidArgumentException('Unbekannter Objekttyp: ' . $typ);
    }

    /** Auswahllisten für die Filter */
    public function optionen(): array
    {
        $benutzer = $this->pdo->query('SELECT benutzer, COUNT(*) AS anzahl FROM audit_log GROUP BY benutzer ORDER BY benutzer')
            ->fetchAll(PDO::FETCH_ASSOC);
        return [
            'benutzer' => array_map(static fn(array $b): array => [
                'name' => $b['benutzer'], 'anzahl' => (int) $b['anzahl'], 'system' => self::istSystem($b['benutzer']),
            ], $benutzer),
            'typen'    => array_map(static fn(string $k, array $t): array => ['wert' => $k, 'label' => $t['label']],
                array_keys(self::TYPEN), self::TYPEN),
            'technische_aktionen' => self::TECHNISCHE_AKTIONEN,
            'felder'   => self::FILTERFELDER,
        ];
    }

    private function bedingungen(array $f): array
    {
        $where = [];
        $bind  = [];
        if (!empty($f['von'])) {
            $where[] = 'zeitpunkt >= ?';
            $bind[]  = $f['von'];
        }
        if (!empty($f['bis'])) {
            $where[] = 'zeitpunkt < ?';
            $bind[]  = $f['bis'];
        }
        if (!empty($f['benutzer'])) {
            $where[] = 'benutzer IN (' . implode(',', array_fill(0, count($f['benutzer']), '?')) . ')';
            array_push($bind, ...$f['benutzer']);
        }
        if (!empty($f['typ'])) {
            $tabellen = [];
            foreach ($f['typ'] as $typ) {
                array_push($tabellen, ...(self::TYPEN[$typ]['tabellen'] ?? []));
            }
            $teile = [];
            if ($tabellen) {
                $teile[] = 'tabelle IN (' . implode(',', array_fill(0, count($tabellen), '?')) . ')';
                array_push($bind, ...$tabellen);
            }
            if (in_array('benutzer', $f['typ'], true)) {
                $teile[] = 'tabelle IS NULL';   // Anmeldungen
            }
            $where[] = $teile ? '(' . implode(' OR ', $teile) . ')' : '0';
        }
        if (!empty($f['aktion'])) {
            $where[] = 'aktion IN (' . implode(',', array_fill(0, count($f['aktion']), '?')) . ')';
            array_push($bind, ...$f['aktion']);
        } elseif (empty($f['technisch'])) {
            $where[] = 'aktion NOT IN (' . implode(',', array_fill(0, count(self::TECHNISCHE_AKTIONEN), '?')) . ')';
            array_push($bind, ...self::TECHNISCHE_AKTIONEN);
        }
        if (!empty($f['datensatz_id'])) {
            $where[] = 'datensatz_id = ?';
            $bind[]  = (int) $f['datensatz_id'];
        }
        if (!empty($f['feld'])) {
            // Nur Einträge, in denen sich das Feld wirklich ändert (auch im Altbestand mit Vollzeilen)
            $pfad    = '$.' . $f['feld'];
            $where[] = "aktion = 'UPDATE' AND JSON_CONTAINS_PATH(neuwert, 'one', ?)
                        AND NOT (JSON_UNQUOTE(JSON_EXTRACT(altwert, ?)) <=> JSON_UNQUOTE(JSON_EXTRACT(neuwert, ?)))";
            array_push($bind, $pfad, $pfad, $pfad);
            if (isset($f['wert']) && $f['wert'] !== '') {
                $where[] = 'JSON_UNQUOTE(JSON_EXTRACT(neuwert, ?)) = ?';
                array_push($bind, $pfad, $f['wert']);
            }
        }
        if (!empty($f['stadtteil_id'])) {
            // Objekte, die heute im Stadtteil liegen (Steine, Orte, Fotos, Personen an Steinen dort)
            $steine = 'SELECT s.id FROM stolpersteine s JOIN verlegeorte v ON v.id = s.verlegeort_id
                       JOIN adress_lokationen a ON a.id = v.adress_lokation_id WHERE a.stadtteil_id = ?';
            $orte   = 'SELECT v.id FROM verlegeorte v JOIN adress_lokationen a ON a.id = v.adress_lokation_id WHERE a.stadtteil_id = ?';
            $sqlStadtteil = "(
                (tabelle IN ('stolpersteine', 'stolperstein_personen') AND datensatz_id IN ($steine))
                OR (tabelle = 'verlegeorte' AND datensatz_id IN ($orte))
                OR (tabelle IN ('verlegeort_fotos', 'verlegeort_foto_zuschnitte')
                    AND datensatz_id IN (SELECT f.id FROM verlegeort_fotos f WHERE f.verlegeort_id IN ($orte)))
                OR (tabelle = 'personen' AND datensatz_id IN (
                    SELECT s.person_id FROM stolpersteine s WHERE s.person_id IS NOT NULL AND s.id IN ($steine)
                    UNION SELECT sp.person_id FROM stolperstein_personen sp WHERE sp.stolperstein_id IN ($steine)))
                OR (tabelle = 'adress_lokationen' AND datensatz_id IN (SELECT id FROM adress_lokationen WHERE stadtteil_id = ?))
                OR (tabelle = 'stadtteile' AND datensatz_id = ?)
            )";
            $where[] = $sqlStadtteil;
            array_push($bind, ...array_fill(0, substr_count($sqlStadtteil, '?'), (int) $f['stadtteil_id']));
        }
        if (isset($f['q']) && trim($f['q']) !== '') {
            $muster  = '%' . addcslashes(trim($f['q']), '%_\\') . '%';
            $where[] = '(altwert LIKE ? OR neuwert LIKE ?)';
            array_push($bind, $muster, $muster);
        }
        return [$where, $bind];
    }

    /** Einträge für die Anzeige: Felder alt/neu, Objekt mit Namen und Sprungziel */
    public function aufbereiten(array $zeilen): array
    {
        $objekte = $this->objekte($zeilen);
        $aus = [];
        foreach ($zeilen as $z) {
            $alt = $z['altwert'] !== null ? json_decode((string) $z['altwert'], true) : null;
            $neu = $z['neuwert'] !== null ? json_decode((string) $z['neuwert'], true) : null;
            $tabelle = $z['tabelle'];
            $id      = $z['datensatz_id'] !== null ? (int) $z['datensatz_id'] : null;

            $felder = [];
            $daten  = null;
            if ($z['aktion'] === 'UPDATE' && is_array($alt) && is_array($neu)) {
                // Ältere Einträge enthalten noch ganze Zeilen samt Join-Werten
                $spalten = $tabelle !== null ? AuditRepository::spaltenVon($tabelle) : null;
                [$a, $n] = AuditRepository::diff(
                    AuditRepository::bereinigen($alt, $spalten) ?? [],
                    AuditRepository::bereinigen($neu, $spalten) ?? []
                );
                foreach ($n as $feld => $wert) {
                    $felder[] = ['feld' => (string) $feld, 'label' => self::FELDNAMEN[$feld] ?? (string) $feld,
                        'alt' => $a[$feld] ?? null, 'neu' => $wert];
                }
            } else {
                $daten = is_array($neu) ? $neu : (is_array($alt) ? $alt : null);
            }

            $objekt = $objekte[$tabelle . '#' . $id] ?? null;
            if ($objekt === null && $tabelle !== null && $id) {   // id 0: Sammeleintrag (Konfiguration, Spiegelkopien)
                $objekt = ['name' => $this->nameAusWerten(is_array($alt) ? $alt : (is_array($neu) ? $neu : []), $id),
                    'ziel' => null, 'vorhanden' => false];
            }
            $aus[] = [
                'id'           => (int) $z['id'],
                'zeitpunkt'    => $z['zeitpunkt'],
                'benutzer'     => $z['benutzer'],
                'system'       => self::istSystem($z['benutzer']),
                'aktion'       => $z['aktion'],
                'tabelle'      => $tabelle,
                'typ_label'    => $tabelle !== null ? (self::TABELLEN_LABEL[$tabelle] ?? $tabelle) : 'Anmeldung',
                'datensatz_id' => $id,
                'objekt'       => $objekt,
                'felder'       => $felder,
                'daten'        => $daten,
            ];
        }
        return $aus;
    }

    /** Fallback-Name aus den gespeicherten Werten (gelöschte Objekte) */
    private function nameAusWerten(array $w, ?int $id): string
    {
        $person = trim(($w['vorname'] ?? '') . ' ' . ($w['nachname'] ?? ''));
        foreach ([$person, $w['name'] ?? null, $w['titel'] ?? null, $w['bezeichnung'] ?? null, $w['benutzername'] ?? null, $w['domain'] ?? null] as $kandidat) {
            if (is_string($kandidat) && trim($kandidat) !== '') {
                return trim($kandidat);
            }
        }
        if (!empty($w['inschrift']) && is_string($w['inschrift'])) {
            return trim(implode(' ', array_slice(explode("\n", $w['inschrift']), 1, 2))) ?: ('#' . $id);
        }
        return $id ? '#' . $id : '–';
    }

    /**
     * Aktuelle Namen der betroffenen Objekte, je Tabelle eine Abfrage.
     * @return array<string, array{name: string, ziel: ?array, vorhanden: bool}> Schlüssel "tabelle#id"
     */
    private function objekte(array $zeilen): array
    {
        $ids = [];
        foreach ($zeilen as $z) {
            if ($z['tabelle'] !== null && $z['datensatz_id'] !== null && (int) $z['datensatz_id'] > 0) {
                $ids[$z['tabelle']][(int) $z['datensatz_id']] = true;
            }
        }
        $aus = [];
        foreach ($ids as $tabelle => $liste) {
            $sql = self::NAMENSABFRAGEN[$tabelle] ?? null;
            if ($sql === null) {
                continue;
            }
            $liste = array_keys($liste);
            $stmt  = $this->pdo->prepare(sprintf($sql, implode(',', array_fill(0, count($liste), '?'))));
            $stmt->execute($liste);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $aus[$tabelle . '#' . $r['id']] = [
                    'name'      => trim(preg_replace('/\s+/', ' ', (string) $r['name'])) ?: '#' . $r['id'],
                    'ziel'      => self::ziel($tabelle, $r),
                    'vorhanden' => true,
                ];
            }
        }
        return $aus;
    }

    /** Sprungziel in der Verwaltung */
    private static function ziel(string $tabelle, array $r): ?array
    {
        return match ($tabelle) {
            'stolpersteine', 'stolperstein_personen' => ['seite' => 'stolpersteine', 'id' => (int) $r['id']],
            'personen'                               => ['seite' => 'personen', 'id' => (int) $r['id']],
            'personen_nachweise'                     => isset($r['person_id']) ? ['seite' => 'personen', 'id' => (int) $r['person_id']] : null,
            'verlegeorte'                            => ['seite' => 'verlegeorte', 'id' => (int) $r['id']],
            'verlegeort_fotos', 'verlegeort_foto_zuschnitte' => isset($r['ort_id']) ? ['seite' => 'verlegeorte', 'id' => (int) $r['ort_id']] : null,
            default                                  => null,
        };
    }

    private const ADRESSE = "CONCAT_WS(' ', st.name, v.hausnummer_aktuell)";

    /** Je Tabelle: id, name (und ggf. ort_id); %s = Platzhalterliste der ids */
    private const NAMENSABFRAGEN = [
        'stolpersteine' => "SELECT s.id, CONCAT(COALESCE(NULLIF(TRIM(CONCAT_WS(' ', p.vorname, p.nachname)), ''), s.bezeichnung, CONCAT('Stein #', s.id)),
                                   ' · ', COALESCE(" . self::ADRESSE . ", '')) AS name
                            FROM stolpersteine s LEFT JOIN personen p ON p.id = s.person_id
                            LEFT JOIN verlegeorte v ON v.id = s.verlegeort_id LEFT JOIN adress_lokationen a ON a.id = v.adress_lokation_id
                            LEFT JOIN strassen st ON st.id = a.strasse_id WHERE s.id IN (%s)",
        'stolperstein_personen' => "SELECT s.id, CONCAT(COALESCE(s.bezeichnung, CONCAT('Schwelle #', s.id)), ' · ', COALESCE(" . self::ADRESSE . ", '')) AS name
                            FROM stolpersteine s LEFT JOIN verlegeorte v ON v.id = s.verlegeort_id
                            LEFT JOIN adress_lokationen a ON a.id = v.adress_lokation_id LEFT JOIN strassen st ON st.id = a.strasse_id WHERE s.id IN (%s)",
        'personen'      => "SELECT id, CONCAT_WS(' ', titel, vorname, nachname) AS name FROM personen WHERE id IN (%s)",
        'verlegeorte'   => "SELECT v.id, CONCAT(" . self::ADRESSE . ", COALESCE(CONCAT(' (', t.name, ')'), '')) AS name
                            FROM verlegeorte v LEFT JOIN adress_lokationen a ON a.id = v.adress_lokation_id
                            LEFT JOIN strassen st ON st.id = a.strasse_id LEFT JOIN stadtteile t ON t.id = a.stadtteil_id WHERE v.id IN (%s)",
        'verlegeort_fotos' => "SELECT f.id, f.verlegeort_id AS ort_id, CONCAT('Foto #', f.id, ' · ', COALESCE(" . self::ADRESSE . ", '')) AS name
                            FROM verlegeort_fotos f LEFT JOIN verlegeorte v ON v.id = f.verlegeort_id
                            LEFT JOIN adress_lokationen a ON a.id = v.adress_lokation_id LEFT JOIN strassen st ON st.id = a.strasse_id WHERE f.id IN (%s)",
        'verlegeort_foto_zuschnitte' => "SELECT f.id, f.verlegeort_id AS ort_id, CONCAT('Foto #', f.id, ' · ', COALESCE(" . self::ADRESSE . ", '')) AS name
                            FROM verlegeort_fotos f LEFT JOIN verlegeorte v ON v.id = f.verlegeort_id
                            LEFT JOIN adress_lokationen a ON a.id = v.adress_lokation_id LEFT JOIN strassen st ON st.id = a.strasse_id WHERE f.id IN (%s)",
        'dokumente'     => "SELECT id, COALESCE(titel, dateiname, CONCAT('Dokument #', id)) AS name FROM dokumente WHERE id IN (%s)",
        'staedte'       => "SELECT id, name FROM staedte WHERE id IN (%s)",
        'stadtteile'    => "SELECT id, name FROM stadtteile WHERE id IN (%s)",
        'strassen'      => "SELECT id, name FROM strassen WHERE id IN (%s)",
        'plz'           => "SELECT id, plz AS name FROM plz WHERE id IN (%s)",
        'adress_lokationen' => "SELECT a.id, CONCAT(st.name, COALESCE(CONCAT(' (', t.name, ')'), '')) AS name
                            FROM adress_lokationen a LEFT JOIN strassen st ON st.id = a.strasse_id
                            LEFT JOIN stadtteile t ON t.id = a.stadtteil_id WHERE a.id IN (%s)",
        'quellen'       => "SELECT id, COALESCE(anzeigename, domain) AS name FROM quellen WHERE id IN (%s)",
        'personen_nachweise' => "SELECT n.id, n.person_id, CONCAT_WS(' · ', CONCAT_WS(' ', p.vorname, p.nachname), q.anzeigename, n.kennung) AS name
                            FROM personen_nachweise n LEFT JOIN personen p ON p.id = n.person_id LEFT JOIN quellen q ON q.id = n.quelle_id WHERE n.id IN (%s)",
        'hinweise'      => "SELECT id, CONCAT('Hinweis #', id) AS name FROM hinweise WHERE id IN (%s)",
        'templates'     => "SELECT id, CONCAT(zielsystem, ' · ', name, ' v', version) AS name FROM templates WHERE id IN (%s)",
        'wikidata_akzeptiert' => "SELECT id, CONCAT(feld, ' · ', COALESCE(NULLIF(qid, ''), '–'), COALESCE(CONCAT(' · Stein ', stolperstein_id), '')) AS name
                            FROM wikidata_akzeptiert WHERE id IN (%s)",
        'benutzer'      => "SELECT id, benutzername AS name FROM benutzer WHERE id IN (%s)",
    ];
}
