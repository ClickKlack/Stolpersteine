<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use PDO;
use Stolpersteine\Config\Database;

class VerlegeortRepository
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    public function findAll(array $filter = []): array
    {
        $where  = [];
        $params = [];

        $sql = 'SELECT v.id, v.hausnummer_aktuell, v.beschreibung, v.lat, v.lon,
                       v.adress_lokation_id,
                       v.bemerkung_historisch, v.bemerkung, v.adresse_alt, v.raster_beschreibung,
                       s.name  AS strasse_aktuell,  s.wikidata_id  AS wikidata_id_strasse,
                       st.name AS stadtteil,        st.wikidata_id AS wikidata_id_stadtteil,
                       p.plz   AS plz_aktuell,
                       sta.name AS stadt,           sta.wikidata_id AS wikidata_id_ort,
                       v.grid_n, v.grid_m, v.lageplan_drehung,
                       v.status, v.erstellt_am, v.geaendert_am,
                       COALESCE(sc.anzahl, 0) AS stolpersteine_anzahl
                FROM verlegeorte v
                LEFT JOIN adress_lokationen al ON al.id  = v.adress_lokation_id
                LEFT JOIN strassen s            ON s.id  = al.strasse_id
                LEFT JOIN stadtteile st         ON st.id = al.stadtteil_id
                LEFT JOIN plz p                 ON p.id  = al.plz_id
                LEFT JOIN staedte sta           ON sta.id = s.stadt_id
                LEFT JOIN (SELECT verlegeort_id, COUNT(*) AS anzahl FROM stolpersteine GROUP BY verlegeort_id) sc
                    ON sc.verlegeort_id = v.id';

        if (!empty($filter['stadtteil'])) {
            $where[]  = 'st.name LIKE ?';
            $params[] = '%' . $filter['stadtteil'] . '%';
        }

        if (!empty($filter['strasse'])) {
            $where[]  = 's.name LIKE ?';
            $params[] = '%' . $filter['strasse'] . '%';
        }

        // Kombinierte Suche über Straße, Hausnummer, Beschreibung und historische Bemerkung,
        // z. B. "Jakobstraße 7b", "jakobstr. 7" oder "Jakobstraße Kirche".
        // Jedes Suchwort muss in mindestens einem der Felder vorkommen.
        if (!empty($filter['q'])) {
            foreach (self::suchbegriffeZerlegen((string) $filter['q']) as $wort) {
                $like = '%' . $wort . '%';
                if (preg_match('/^\d/u', $wort)) {
                    // Hausnummer: als Präfix, damit "7" auch "7b" findet, "7b" aber nicht "17b"
                    $where[]  = "(REPLACE(v.hausnummer_aktuell, ' ', '') LIKE ? OR s.name LIKE ?"
                              . ' OR v.beschreibung LIKE ? OR v.bemerkung_historisch LIKE ?)';
                    array_push($params, $wort . '%', $like, $like, $like);
                } else {
                    $where[]  = '(s.name LIKE ? OR v.beschreibung LIKE ? OR v.bemerkung_historisch LIKE ?)';
                    array_push($params, $like, $like, $like);
                }
            }
        }

        if (!empty($filter['plz'])) {
            $where[]  = 'p.plz = ?';
            $params[] = $filter['plz'];
        }

        if (!empty($filter['status'])) {
            $where[]  = 'v.status = ?';
            $params[] = $filter['status'];
        }

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        // Hausnummern natürlich sortieren (2, 7, 7b, 10 statt 10, 2, 7, 7b)
        $sql .= ' ORDER BY st.name, s.name, CAST(v.hausnummer_aktuell AS UNSIGNED), v.hausnummer_aktuell';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Zerlegt eine Sucheingabe in einzelne Suchwörter.
     * "Jakobstraße 7 b" → ["Jakobstraße", "7b"], "jakobstr., Kirche" → ["jakobstr", "Kirche"]
     *
     * @return list<string>
     */
    private static function suchbegriffeZerlegen(string $eingabe): array
    {
        // Hausnummernzusatz zusammenziehen: "7 b" → "7b", "3 - 5" → "3-5"
        $eingabe = preg_replace('/(\d)\s+([a-zA-Z])(?![\p{L}])/u', '$1$2', $eingabe) ?? $eingabe;
        $eingabe = preg_replace('/(\d)\s*([-\/])\s*(\d)/u', '$1$2$3', $eingabe) ?? $eingabe;

        $woerter = [];
        foreach (preg_split('/[\s,;]+/u', $eingabe, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $wort) {
            // "Str." als Abkürzung zulassen, LIKE-Platzhalter neutralisieren
            $wort = addcslashes(rtrim($wort, '.'), '%_\\');
            if ($wort !== '') {
                $woerter[] = $wort;
            }
        }
        return $woerter;
    }

    /**
     * Sucht einen Verlegeort, der in Straße, Hausnummer, Beschreibung und
     * historischer Adresse exakt übereinstimmt. Leere Werte zählen als NULL
     * und passen nur auf Orte, bei denen das Feld ebenfalls leer ist – sonst
     * würden alle Steine einer Straße ohne Hausnummer zusammenfallen.
     */
    public function findByAddress(
        string $strasse,
        ?string $hausnummer,
        ?string $beschreibung = null,
        ?string $bemerkungHistorisch = null
    ): ?array {
        $leerAlsNull = static function (?string $wert): ?string {
            $wert = $wert !== null ? trim($wert) : null;
            return ($wert === null || $wert === '') ? null : $wert;
        };

        $stmt = $this->pdo->prepare(
            "SELECT v.id, s.name AS strasse_aktuell, v.hausnummer_aktuell,
                    st.name AS stadtteil, p.plz AS plz_aktuell, v.lat, v.lon
             FROM verlegeorte v
             LEFT JOIN adress_lokationen al ON al.id  = v.adress_lokation_id
             LEFT JOIN strassen s            ON s.id  = al.strasse_id
             LEFT JOIN stadtteile st         ON st.id = al.stadtteil_id
             LEFT JOIN plz p                 ON p.id  = al.plz_id
             WHERE LOWER(s.name) = LOWER(:strasse)
               AND LOWER(NULLIF(TRIM(v.hausnummer_aktuell), ''))   <=> LOWER(:hausnummer)
               AND LOWER(NULLIF(TRIM(v.beschreibung), ''))         <=> LOWER(:beschreibung)
               AND LOWER(NULLIF(TRIM(v.bemerkung_historisch), '')) <=> LOWER(:bemerkung_historisch)
             ORDER BY v.id
             LIMIT 1"
        );
        $stmt->execute([
            'strasse'              => trim($strasse),
            'hausnummer'           => $leerAlsNull($hausnummer),
            'beschreibung'         => $leerAlsNull($beschreibung),
            'bemerkung_historisch' => $leerAlsNull($bemerkungHistorisch),
        ]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT v.id, v.hausnummer_aktuell, v.beschreibung, v.lat, v.lon,
                    v.adress_lokation_id, v.adresse_alt, v.bemerkung_historisch, v.bemerkung,
                    s.name  AS strasse_aktuell,  s.wikidata_id  AS wikidata_id_strasse,
                    st.name AS stadtteil,        st.wikidata_id AS wikidata_id_stadtteil,
                    p.plz   AS plz_aktuell,
                    sta.name AS stadt,           sta.wikidata_id AS wikidata_id_ort,
                    v.grid_n, v.grid_m, v.raster_beschreibung, v.lageplan_drehung,
                    v.status, v.erstellt_am, v.erstellt_von, v.geaendert_am, v.geaendert_von
             FROM verlegeorte v
             LEFT JOIN adress_lokationen al ON al.id  = v.adress_lokation_id
             LEFT JOIN strassen s            ON s.id  = al.strasse_id
             LEFT JOIN stadtteile st         ON st.id = al.stadtteil_id
             LEFT JOIN plz p                 ON p.id  = al.plz_id
             LEFT JOIN staedte sta           ON sta.id = s.stadt_id
             WHERE v.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        if ($row['adresse_alt'] !== null) {
            $row['adresse_alt'] = json_decode($row['adresse_alt'], true);
        }

        return $row;
    }

    public function create(array $data, string $benutzer): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO verlegeorte
                (adress_lokation_id, hausnummer_aktuell, beschreibung, lat, lon,
                 adresse_alt, bemerkung_historisch, bemerkung,
                 grid_n, grid_m, raster_beschreibung,
                 status, erstellt_von, geaendert_von)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            isset($data['adress_lokation_id']) ? (int) $data['adress_lokation_id'] : null,
            $data['hausnummer_aktuell']   ?? null,
            $data['beschreibung']         ?? null,
            $data['lat']                  ?? null,
            $data['lon']                  ?? null,
            isset($data['adresse_alt']) ? json_encode($data['adresse_alt'], JSON_UNESCAPED_UNICODE) : null,
            $data['bemerkung_historisch'] ?? null,
            $data['bemerkung']            ?? null,
            isset($data['grid_n']) ? (int) $data['grid_n'] : null,
            isset($data['grid_m']) ? (int) $data['grid_m'] : null,
            $data['raster_beschreibung']  ?? null,
            $data['status']               ?? 'validierung',
            $benutzer,
            $benutzer,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, array $data, string $benutzer): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE verlegeorte SET
                adress_lokation_id   = ?,
                hausnummer_aktuell   = ?,
                beschreibung         = ?,
                lat                  = ?,
                lon                  = ?,
                adresse_alt          = ?,
                bemerkung_historisch = ?,
                bemerkung            = ?,
                grid_n               = ?,
                grid_m               = ?,
                raster_beschreibung  = ?,
                status               = ?,
                geaendert_von        = ?
             WHERE id = ?'
        );

        $stmt->execute([
            isset($data['adress_lokation_id']) ? (int) $data['adress_lokation_id'] : null,
            $data['hausnummer_aktuell']   ?? null,
            $data['beschreibung']         ?? null,
            $data['lat']                  ?? null,
            $data['lon']                  ?? null,
            isset($data['adresse_alt']) ? json_encode($data['adresse_alt'], JSON_UNESCAPED_UNICODE) : null,
            $data['bemerkung_historisch'] ?? null,
            $data['bemerkung']            ?? null,
            isset($data['grid_n']) ? (int) $data['grid_n'] : null,
            isset($data['grid_m']) ? (int) $data['grid_m'] : null,
            $data['raster_beschreibung']  ?? null,
            in_array($data['status'] ?? '', ['neu', 'validierung', 'ok'], true) ? $data['status'] : 'validierung',
            $benutzer,
            $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    /** Setzt nur die Rastergröße (Spalten × Zeilen). */
    public function setRastergroesse(int $id, int $gridN, int $gridM, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE verlegeorte SET grid_n = ?, grid_m = ?, geaendert_von = ? WHERE id = ?')
            ->execute([$gridN, $gridM, $benutzer, $id]);
    }

    /** Setzt nur die Ausrichtung des Lageplans (Grad ab Norden, null = unbekannt). */
    public function setLageplanDrehung(int $id, ?float $drehung, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE verlegeorte SET lageplan_drehung = ?, geaendert_von = ? WHERE id = ?')
            ->execute([$drehung, $benutzer, $id]);
    }

    public function delete(int $id): bool
    {
        $check = $this->pdo->prepare(
            'SELECT COUNT(*) FROM stolpersteine WHERE verlegeort_id = ?'
        );
        $check->execute([$id]);
        if ((int) $check->fetchColumn() > 0) {
            throw new \RuntimeException('Verlegeort hat zugeordnete Stolpersteine und kann nicht gelöscht werden.');
        }

        $stmt = $this->pdo->prepare('DELETE FROM verlegeorte WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }
}
