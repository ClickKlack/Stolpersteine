<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use PDO;
use Stolpersteine\Config\Database;

class StolpersteinRepository
{
    private PDO $pdo;

    public const TYPEN = ['stein', 'schwelle'];

    /** Breite einer Schwelle in Rasterzellen: Standard und erlaubter Bereich */
    public const SCHWELLE_BREITE_STANDARD = 8;
    public const SCHWELLE_BREITE_MAX      = 12;

    /** Sortiername für Listen: Nachname bzw. Bezeichnung der Schwelle (Alias p = personen, s = stolpersteine) */
    public const SORTIERNAME = 'COALESCE(p.nachname, s.bezeichnung), p.vorname';

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    public function findAll(array $filter = []): array
    {
        $where  = [];
        $params = [];

        if (!empty($filter['status'])) {
            $where[]  = 's.status = ?';
            $params[] = $filter['status'];
        }

        if (!empty($filter['zustand'])) {
            $where[]  = 's.zustand = ?';
            $params[] = $filter['zustand'];
        }

        if (!empty($filter['stadtteil'])) {
            $where[]  = 'st.name LIKE ?';
            $params[] = '%' . $filter['stadtteil'] . '%';
        }

        if (!empty($filter['strasse'])) {
            $where[]  = 'str.name LIKE ?';
            $params[] = '%' . $filter['strasse'] . '%';
        }

        // ort: Freitext über die Verlegeort-Angaben; jedes Wort muss irgendwo vorkommen
        // ("bremer 2b", "hinterhof"); Groß-/Kleinschreibung egal
        if (!empty($filter['ort'])) {
            foreach (preg_split('/\s+/u', trim((string) $filter['ort']), -1, PREG_SPLIT_NO_EMPTY) as $wort) {
                $where[]  = "CONCAT_WS(' ', str.name, v.hausnummer_aktuell, v.beschreibung, v.bemerkung_historisch) LIKE ?";
                $params[] = '%' . $wort . '%';
            }
        }

        if (!empty($filter['person_id'])) {
            $where[]  = 's.person_id = ?';
            $params[] = (int) $filter['person_id'];
        }

        if (!empty($filter['verlegeort_id'])) {
            $where[]  = 's.verlegeort_id = ?';
            $params[] = (int) $filter['verlegeort_id'];
        }

        if (!empty($filter['typ']) && in_array($filter['typ'], self::TYPEN, true)) {
            $where[]  = 's.typ = ?';
            $params[] = $filter['typ'];
        }

        if (!empty($filter['name'])) {
            $term     = '%' . $filter['name'] . '%';
            // Schwellen: Bezeichnung und die Namen der genannten Personen
            $where[]  = '(p.vorname LIKE ? OR p.nachname LIKE ? OR p.geburtsname LIKE ?'
                      . ' OR CONCAT(p.vorname, \' \', p.nachname) LIKE ?'
                      . ' OR CONCAT(p.nachname, \' \', p.vorname) LIKE ?'
                      . ' OR s.bezeichnung LIKE ?'
                      . ' OR EXISTS (SELECT 1 FROM stolperstein_personen sp JOIN personen pp ON pp.id = sp.person_id'
                      . '            WHERE sp.stolperstein_id = s.id AND (pp.vorname LIKE ? OR pp.nachname LIKE ?'
                      . '            OR CONCAT(pp.vorname, \' \', pp.nachname) LIKE ?)))';
            array_push($params, ...array_fill(0, 9, $term));
        }

        if (!empty($filter['ohne_wikidata'])) {
            $where[] = 's.wikidata_id_stein IS NULL';
        }

        // foto_status: 'ohne_foto' | 'ohne_commons' | 'foto_ohne_commons'
        if (!empty($filter['foto_status'])) {
            match($filter['foto_status']) {
                'ohne_foto'         => $where[] = 's.foto_pfad IS NULL',
                'ohne_commons'      => $where[] = '(s.wikimedia_commons IS NULL OR s.wikimedia_commons = \'\')',
                'foto_ohne_commons' => $where[] = '(s.foto_pfad IS NOT NULL AND (s.wikimedia_commons IS NULL OR s.wikimedia_commons = \'\'))',
                default             => null,
            };
        }

        $sql = 'SELECT s.id, s.typ, s.person_id, s.verlegeort_id,
                       s.bezeichnung, s.anzahl_personen, s.raster_breite,
                       (SELECT COUNT(*) FROM stolperstein_personen sp WHERE sp.stolperstein_id = s.id) AS personen_anzahl,
                       p.titel, p.vorname, p.nachname, p.geburtsname, p.status AS person_status,
                       str.name AS strasse_aktuell, v.hausnummer_aktuell,
                       st.name  AS stadtteil, v.status AS verlegeort_status,
                       s.inschrift, s.verlegedatum, s.status, s.zustand,
                       s.wikidata_id_stein, s.osm_id,
                       s.foto_pfad, s.wikimedia_commons,
                       s.foto_lizenz_autor, s.foto_lizenz_name, s.foto_lizenz_url,
                       s.foto_eigenes,
                       s.pos_x, s.pos_y,
                       v.grid_n, v.grid_m,
                       s.lat_override, s.lon_override,
                       v.lat AS verlegeort_lat, v.lon AS verlegeort_lon,
                       s.erstellt_am, s.geaendert_am
                FROM stolpersteine s
                LEFT JOIN personen p  ON p.id  = s.person_id
                JOIN verlegeorte  v   ON v.id  = s.verlegeort_id
                LEFT JOIN adress_lokationen al  ON al.id  = v.adress_lokation_id
                LEFT JOIN strassen          str ON str.id = al.strasse_id
                LEFT JOIN stadtteile        st  ON st.id  = al.stadtteil_id';

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= ' ORDER BY st.name, str.name, ' . self::SORTIERNAME;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.*,
                    p.titel, p.vorname, p.nachname, p.geburtsdatum, p.sterbedatum,
                    p.status  AS person_status,
                    str.name AS strasse_aktuell, v.hausnummer_aktuell,
                    v.beschreibung AS verlegeort_beschreibung,
                    st.name  AS stadtteil,
                    v.lat, v.lon,
                    v.lat AS verlegeort_lat, v.lon AS verlegeort_lon,
                    v.grid_n, v.grid_m,
                    v.status  AS verlegeort_status,
                    si.aktualisiert_am AS suchindex_aktualisiert_am
             FROM stolpersteine s
             LEFT JOIN personen p ON p.id  = s.person_id
             JOIN verlegeorte v   ON v.id  = s.verlegeort_id
             LEFT JOIN adress_lokationen al  ON al.id  = v.adress_lokation_id
             LEFT JOIN strassen          str ON str.id = al.strasse_id
             LEFT JOIN stadtteile        st  ON st.id  = al.stadtteil_id
             LEFT JOIN suchindex si ON si.stolperstein_id = s.id
             WHERE s.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['personen'] = $row['typ'] === 'schwelle' ? $this->personenFuer($id) : [];
        return $row;
    }

    // ----- Stolperschwellen: genannte Personen (stolperstein_personen) ---------

    /** Personen einer Schwelle in ihrer Reihenfolge */
    public function personenFuer(int $steinId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT sp.person_id, sp.reihenfolge, sp.bemerkung,
                    p.titel, p.vorname, p.nachname, p.geburtsname, p.geburtsdatum, p.sterbedatum, p.status
             FROM stolperstein_personen sp
             JOIN personen p ON p.id = sp.person_id
             WHERE sp.stolperstein_id = ?
             ORDER BY sp.reihenfolge, p.nachname, p.vorname'
        );
        $stmt->execute([$steinId]);
        return $stmt->fetchAll();
    }

    /** Person hinzufügen (am Ende) oder, falls schon genannt, nur die Bemerkung ändern */
    public function personVerknuepfen(int $steinId, int $personId, ?string $bemerkung, string $benutzer): void
    {
        $max = $this->pdo->prepare('SELECT COALESCE(MAX(reihenfolge), 0) FROM stolperstein_personen WHERE stolperstein_id = ?');
        $max->execute([$steinId]);
        $this->pdo->prepare(
            'INSERT INTO stolperstein_personen (stolperstein_id, person_id, reihenfolge, bemerkung, erstellt_von, geaendert_von)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE bemerkung = VALUES(bemerkung), geaendert_von = VALUES(geaendert_von)'
        )->execute([$steinId, $personId, (int) $max->fetchColumn() + 1, self::leerZuNull($bemerkung), $benutzer, $benutzer]);
    }

    public function personLoesen(int $steinId, int $personId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM stolperstein_personen WHERE stolperstein_id = ? AND person_id = ?');
        $stmt->execute([$steinId, $personId]);
        return $stmt->rowCount() > 0;
    }

    /** Reihenfolge setzen; nicht genannte Personen bleiben dahinter in ihrer bisherigen Folge */
    public function personenSortieren(int $steinId, array $personIds, string $benutzer): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE stolperstein_personen SET reihenfolge = ?, geaendert_von = ? WHERE stolperstein_id = ? AND person_id = ?'
        );
        $i = 0;
        foreach ($personIds as $pid) {
            $stmt->execute([++$i, $benutzer, $steinId, (int) $pid]);
        }
        $rest = $this->pdo->prepare(
            'SELECT person_id FROM stolperstein_personen WHERE stolperstein_id = ? ORDER BY reihenfolge, id'
        );
        $rest->execute([$steinId]);
        $genannt = array_map('intval', $personIds);
        foreach ($rest->fetchAll(\PDO::FETCH_COLUMN) as $pid) {
            if (!in_array((int) $pid, $genannt, true)) {
                $stmt->execute([++$i, $benutzer, $steinId, (int) $pid]);
            }
        }
    }

    /** Schwellen, auf denen eine Person genannt ist (für die Personenmaske) */
    public function schwellenFuerPerson(int $personId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.bezeichnung, s.status, sp.bemerkung,
                    str.name AS strasse_aktuell, v.hausnummer_aktuell, st.name AS stadtteil
             FROM stolperstein_personen sp
             JOIN stolpersteine s ON s.id = sp.stolperstein_id
             JOIN verlegeorte v   ON v.id = s.verlegeort_id
             LEFT JOIN adress_lokationen al  ON al.id  = v.adress_lokation_id
             LEFT JOIN strassen          str ON str.id = al.strasse_id
             LEFT JOIN stadtteile        st  ON st.id  = al.stadtteil_id
             WHERE sp.person_id = ?
             ORDER BY s.bezeichnung'
        );
        $stmt->execute([$personId]);
        return $stmt->fetchAll();
    }

    private static function leerZuNull(?string $wert): ?string
    {
        $wert = $wert !== null ? trim($wert) : null;
        return $wert === '' ? null : $wert;
    }

    /** Typ-abhängige Felder: Stein → Person, Schwelle → Bezeichnung usw. (das jeweils andere wird geleert) */
    private static function typFelder(array $data): array
    {
        $typ = ($data['typ'] ?? 'stein') === 'schwelle' ? 'schwelle' : 'stein';
        if ($typ === 'stein') {
            return [$typ, (int) $data['person_id'], null, null, null, null, null];
        }
        $anzahl = $data['anzahl_personen'] ?? null;
        $breite = $data['raster_breite'] ?? null;
        return [
            $typ,
            null,
            self::leerZuNull($data['bezeichnung'] ?? null),
            self::hinweisNormalisieren($data['beschreibung'] ?? null),
            self::leerZuNull($data['wikipedia_name'] ?? null),
            ($anzahl === null || $anzahl === '') ? null : (int) $anzahl,
            ($breite === null || $breite === '') ? null : (int) $breite,
        ];
    }

    public function create(array $data, string $benutzer): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO stolpersteine
                (typ, person_id, bezeichnung, beschreibung, wikipedia_name, anzahl_personen, raster_breite,
                 verlegeort_id, verlegedatum, inschrift, hinweis,
                 pos_x, pos_y, lat_override, lon_override,
                 foto_pfad, wikimedia_commons,
                 foto_lizenz_autor, foto_lizenz_name, foto_lizenz_url, foto_eigenes, foto_aufnahme_datum,
                 wikidata_id_stein, osm_id,
                 status, zustand, erstellt_von, geaendert_von)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            ...self::typFelder($data),
            (int) $data['verlegeort_id'],
            $data['verlegedatum']        ?? null,
            self::inschriftNormalisieren($data['inschrift'] ?? null),
            self::hinweisNormalisieren($data['hinweis'] ?? null),
            isset($data['pos_x'])        ? (int) $data['pos_x'] : null,
            isset($data['pos_y'])        ? (int) $data['pos_y'] : null,
            $data['lat_override']        ?? null,
            $data['lon_override']        ?? null,
            $data['foto_pfad']              ?? null,
            $data['wikimedia_commons']      ?? null,
            $data['foto_lizenz_autor']      ?? null,
            $data['foto_lizenz_name']       ?? null,
            $data['foto_lizenz_url']        ?? null,
            isset($data['foto_eigenes'])    ? (int) $data['foto_eigenes']    : 0,
            $data['foto_aufnahme_datum']    ?? null,
            $data['wikidata_id_stein']      ?? null,
            isset($data['osm_id'])          ? (int) $data['osm_id'] : null,
            $data['status']                 ?? 'neu',
            $data['zustand']                ?? 'verfuegbar',
            $benutzer,
            $benutzer,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        if (!empty($data['foto_pfad'])) {
            // Frist für das Löschen des Vollbilds (Seite „Speicher“) beginnt
            $this->pdo->prepare('UPDATE stolpersteine SET zuletzt_benutzt_am = NOW(), geaendert_am = geaendert_am WHERE id = ?')
                ->execute([$id]);
        }
        return $id;
    }

    public function update(int $id, array $data, string $benutzer): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE stolpersteine SET
                typ               = ?,
                person_id         = ?,
                bezeichnung       = ?,
                beschreibung      = ?,
                wikipedia_name    = ?,
                anzahl_personen   = ?,
                raster_breite     = ?,
                verlegeort_id     = ?,
                verlegedatum      = ?,
                inschrift         = ?,
                hinweis           = ?,
                pos_x             = ?,
                pos_y             = ?,
                lat_override      = ?,
                lon_override      = ?,
                zuletzt_benutzt_am = IF(foto_pfad <=> ? OR ? IS NULL, zuletzt_benutzt_am, NOW()),
                foto_pfad         = ?,
                commons_sha1      = IF(wikimedia_commons <=> ?, commons_sha1, NULL),
                wikimedia_commons = ?,
                foto_eigenes      = ?,
                wikidata_id_stein = ?,
                osm_id            = ?,
                status            = ?,
                zustand           = ?,
                geaendert_von     = ?
             WHERE id = ?'
        );

        $stmt->execute([
            ...self::typFelder($data),
            (int) $data['verlegeort_id'],
            $data['verlegedatum']        ?? null,
            self::inschriftNormalisieren($data['inschrift'] ?? null),
            self::hinweisNormalisieren($data['hinweis'] ?? null),
            isset($data['pos_x'])        ? (int) $data['pos_x'] : null,
            isset($data['pos_y'])        ? (int) $data['pos_y'] : null,
            $data['lat_override']        ?? null,
            $data['lon_override']        ?? null,
            $data['foto_pfad']               ?? null,
            $data['foto_pfad']               ?? null,
            $data['foto_pfad']               ?? null,
            $data['wikimedia_commons']       ?? null,
            $data['wikimedia_commons']       ?? null,
            isset($data['foto_eigenes'])     ? (int) $data['foto_eigenes']     : 0,
            $data['wikidata_id_stein']       ?? null,
            isset($data['osm_id'])       ? (int) $data['osm_id'] : null,
            $data['status']              ?? 'neu',
            $data['zustand']             ?? 'verfuegbar',
            $benutzer,
            $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    /** Setzt nur die Rasterposition eines Steins (null/null = ohne Position). */
    public function setRasterPosition(int $id, ?int $posX, ?int $posY, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE stolpersteine SET pos_x = ?, pos_y = ?, geaendert_von = ? WHERE id = ?')
            ->execute([$posX, $posY, $benutzer, $id]);
    }

    /** Setzt nur die eigenen Koordinaten eines Steins (Lageplan am Verlegeort). */
    public function setKoordinaten(int $id, ?float $lat, ?float $lon, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE stolpersteine SET lat_override = ?, lon_override = ?, geaendert_von = ? WHERE id = ?')
            ->execute([$lat, $lon, $benutzer, $id]);
    }

    /** Setzt nur die OSM-ID (Übernahme aus dem OSM-Abgleich). */
    public function setOsmId(int $id, ?int $osmId, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE stolpersteine SET osm_id = ?, geaendert_von = ? WHERE id = ?')
            ->execute([$osmId, $benutzer, $id]);
    }

    /** Spalten, die der Wikidata-Abgleich setzen darf (Übernahme Wikidata → DB) */
    public const WIKIDATA_SPALTEN = ['wikidata_id_stein', 'osm_id', 'verlegedatum'];

    /** IDs anderer Steine mit dieser Wikidata-ID (Groß-/Kleinschreibung egal) */
    public function findIdsByWikidataId(string $qid, int $ausser = 0): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM stolpersteine WHERE UPPER(TRIM(wikidata_id_stein)) = ? AND id <> ? ORDER BY id');
        $stmt->execute([strtoupper($qid), $ausser]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Setzt eine Spalte aus dem Wikidata-Abgleich (nur WIKIDATA_SPALTEN). */
    public function setWikidataFeld(int $id, string $spalte, string|int|null $wert, string $benutzer): void
    {
        if (!in_array($spalte, self::WIKIDATA_SPALTEN, true)) {
            throw new \InvalidArgumentException('Spalte nicht erlaubt: ' . $spalte);
        }
        $this->pdo->prepare("UPDATE stolpersteine SET $spalte = ?, geaendert_von = ? WHERE id = ?")
            ->execute([$wert, $benutzer, $id]);
    }

    /** Setzt nur die Inschrift (Übernahme aus der Foto-Erfassung). */
    public function updateInschrift(int $id, ?string $inschrift, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE stolpersteine SET inschrift = ?, geaendert_von = ? WHERE id = ?')
            ->execute([self::inschriftNormalisieren($inschrift), $benutzer, $id]);
    }

    /**
     * Überflüssigen Leerraum entfernen (wie Migration 008): Ränder jeder Zeile,
     * mehrfache/geschützte Leerzeichen, Tabs, \r und Leerzeilen am Ende.
     * Zeilenumbrüche innerhalb der Inschrift bleiben erhalten; leer → null.
     */
    /** Hinweis trimmen; leer → null */
    public static function hinweisNormalisieren(?string $hinweis): ?string
    {
        $text = trim(str_replace("\r", '', (string) $hinweis));
        return $text === '' ? null : $text;
    }

    public static function inschriftNormalisieren(?string $inschrift): ?string
    {
        if ($inschrift === null) {
            return null;
        }
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', str_replace("\r", '', $inschrift)) ?? $inschrift;
        $text = trim(implode("\n", array_map('trim', explode("\n", $text))), " \n");
        return $text === '' ? null : $text;
    }

    /**
     * Aktualisiert nur die Foto-bezogenen Felder eines Stolpersteins.
     * Felder die nicht im $data-Array enthalten sind, bleiben unverändert.
     */
    public function updateFoto(int $id, array $data, string $benutzer): bool
    {
        $sets   = ['geaendert_von = ?'];
        $params = [$benutzer];

        $fotoFelder = [
            'foto_pfad', 'wikimedia_commons',
            'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url',
            'foto_eigenes', 'foto_aufnahme_datum', 'commons_sha1',
        ];

        foreach ($fotoFelder as $feld) {
            if (array_key_exists($feld, $data)) {
                $sets[]   = "$feld = ?";
                $params[] = $feld === 'foto_eigenes' && $data[$feld] !== null
                    ? (int) $data[$feld]
                    : $data[$feld];
            }
        }

        if (array_key_exists('commons_sha1', $data)) {
            $sets[] = 'commons_geprueft_am = ' . ($data['commons_sha1'] !== null ? 'NOW()' : 'NULL');
        } elseif (array_key_exists('wikimedia_commons', $data)) {
            // Anderer Commons-Name: gemerkter SHA-1 gehört zur alten Datei (vor der Zuweisung auswerten)
            array_unshift($sets, 'commons_sha1 = IF(wikimedia_commons <=> ?, commons_sha1, NULL)');
            array_unshift($params, $data['wikimedia_commons']);
        }
        if (!empty($data['foto_pfad'])) {
            // Neue Datei: Frist für das Löschen des Vollbilds beginnt neu
            $sets[] = 'zuletzt_benutzt_am = NOW()';
            $sets[] = 'vollbild_entfernt_am = NULL';
        }

        $params[] = $id;
        $sql      = 'UPDATE stolpersteine SET ' . implode(', ', $sets) . ' WHERE id = ?';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    // Setzt den Status aller Stolpersteine einer Person
    public function setStatusForPerson(int $personId, string $status): void
    {
        $this->pdo->prepare(
            'UPDATE stolpersteine SET status = ? WHERE person_id = ?'
        )->execute([$status, $personId]);
    }

    // Setzt den Status aller Stolpersteine eines Verlegeorts
    public function setStatusForVerlegeort(int $verlegeortId, string $status): void
    {
        $this->pdo->prepare(
            'UPDATE stolpersteine SET status = ? WHERE verlegeort_id = ?'
        )->execute([$status, $verlegeortId]);
    }

    public function delete(int $id): bool
    {
        // Suchindex wird via ON DELETE CASCADE automatisch entfernt
        $stmt = $this->pdo->prepare('DELETE FROM stolpersteine WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }
}
