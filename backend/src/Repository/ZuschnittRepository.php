<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use PDO;
use Stolpersteine\Config\Database;

/**
 * Aus einem Verlegeort-Foto extrahierte, entzerrte Einzelbilder je Stein.
 */
class ZuschnittRepository
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    public function findByFoto(int $fotoId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT z.id, z.verlegeort_foto_id, z.dateipfad, z.ecken, z.reihenfolge,
                    z.stolperstein_id, z.erkennung, z.erstellt_am, z.geaendert_am,
                    p.vorname, p.nachname, s.foto_pfad AS stein_foto_pfad
             FROM verlegeort_foto_zuschnitte z
             LEFT JOIN stolpersteine s ON s.id = z.stolperstein_id
             LEFT JOIN personen p      ON p.id = s.person_id
             WHERE z.verlegeort_foto_id = ?
             ORDER BY z.reihenfolge, z.id'
        );
        $stmt->execute([$fotoId]);
        return array_map([$this, 'dekodieren'], $stmt->fetchAll());
    }

    /** Reihenfolge der Fotos im Steineditor: Steinfotos zuerst, darin das Hauptbild, dann wie in der Galerie */
    public const FOTO_REIHENFOLGE = "(f.typ <> 'steine'), f.hauptbild DESC, f.reihenfolge, f.id";

    /**
     * Alle Zuschnitte aller Fotos eines Verlegeorts in durchgehender Reihenfolge
     * (Fotoreihenfolge wie im Editor, dann Reihenfolge auf dem Foto).
     */
    public function findByVerlegeort(int $verlegeortId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT z.id, z.verlegeort_foto_id, z.dateipfad, z.ecken, z.reihenfolge,
                    z.stolperstein_id, z.erkennung, z.erstellt_am, z.geaendert_am,
                    p.vorname, p.nachname, s.foto_pfad AS stein_foto_pfad
             FROM verlegeort_foto_zuschnitte z
             JOIN verlegeort_fotos f        ON f.id = z.verlegeort_foto_id
             LEFT JOIN stolpersteine s      ON s.id = z.stolperstein_id
             LEFT JOIN personen p           ON p.id = s.person_id
             WHERE f.verlegeort_id = ?
             ORDER BY ' . self::FOTO_REIHENFOLGE . ', z.reihenfolge, z.id'
        );
        $stmt->execute([$verlegeortId]);
        return array_map([$this, 'dekodieren'], $stmt->fetchAll());
    }

    /** Anzahl Zuschnitte (gesamt, zugeordnet) je Foto eines Verlegeorts: [foto_id => [gesamt, zugeordnet]] */
    public function anzahlJeFoto(int $verlegeortId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT f.id, COUNT(z.id) AS gesamt, COUNT(z.stolperstein_id) AS zugeordnet
             FROM verlegeort_fotos f
             LEFT JOIN verlegeort_foto_zuschnitte z ON z.verlegeort_foto_id = f.id
             WHERE f.verlegeort_id = ?
             GROUP BY f.id'
        );
        $stmt->execute([$verlegeortId]);
        $erg = [];
        foreach ($stmt->fetchAll() as $r) {
            $erg[(int) $r['id']] = ['gesamt' => (int) $r['gesamt'], 'zugeordnet' => (int) $r['zugeordnet']];
        }
        return $erg;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM verlegeort_foto_zuschnitte WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->dekodieren($row);
    }

    public function create(int $fotoId, string $dateipfad, array $ecken, int $reihenfolge, string $benutzer): int
    {
        $this->pdo->prepare(
            'INSERT INTO verlegeort_foto_zuschnitte
                (verlegeort_foto_id, dateipfad, ecken, reihenfolge, erstellt_von, geaendert_von)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$fotoId, $dateipfad, json_encode($ecken), $reihenfolge, $benutzer, $benutzer]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Ecken/Reihenfolge und optional die Datei aktualisieren */
    public function update(int $id, array $ecken, int $reihenfolge, ?string $dateipfad, string $benutzer): void
    {
        $sets   = ['ecken = ?', 'reihenfolge = ?', 'geaendert_von = ?'];
        $params = [json_encode($ecken), $reihenfolge, $benutzer];
        if ($dateipfad !== null) {
            $sets[]   = 'dateipfad = ?';
            $params[] = $dateipfad;
        }
        $params[] = $id;
        $this->pdo->prepare('UPDATE verlegeort_foto_zuschnitte SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($params);
    }

    public function setErkennung(int $id, array $erkennung, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE verlegeort_foto_zuschnitte SET erkennung = ?, geaendert_von = ? WHERE id = ?')
            ->execute([json_encode($erkennung, JSON_UNESCAPED_UNICODE), $benutzer, $id]);
    }

    public function setStein(int $id, int $steinId, string $benutzer): void
    {
        $this->pdo->prepare('UPDATE verlegeort_foto_zuschnitte SET stolperstein_id = ?, geaendert_von = ? WHERE id = ?')
            ->execute([$steinId, $benutzer, $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM verlegeort_foto_zuschnitte WHERE id = ?')->execute([$id]);
    }

    /**
     * Vorhandene Steine am Verlegeort – für den Bestandsabgleich (Manifest des Skills, Zuordnung).
     */
    public function bestandFuerVerlegeort(int $verlegeortId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id AS stein_id, s.person_id, s.inschrift, s.pos_x, s.pos_y,
                    (s.foto_pfad IS NOT NULL OR s.wikimedia_commons IS NOT NULL) AS hat_foto,
                    s.foto_pfad, s.wikimedia_commons, s.status,
                    p.titel, p.vorname, p.nachname, p.geburtsname,
                    YEAR(p.geburtsdatum) AS jahrgang
             FROM stolpersteine s
             JOIN personen p ON p.id = s.person_id
             WHERE s.verlegeort_id = ?
             ORDER BY s.pos_y, s.pos_x, p.nachname, p.vorname'
        );
        $stmt->execute([$verlegeortId]);
        return array_map(static function (array $r): array {
            $r['hat_foto'] = (bool) $r['hat_foto'];
            $r['jahrgang'] = $r['jahrgang'] !== null ? (int) $r['jahrgang'] : null;
            return $r;
        }, $stmt->fetchAll());
    }

    private function dekodieren(array $row): array
    {
        $row['ecken']     = json_decode((string) $row['ecken'], true) ?: [];
        $row['erkennung'] = $row['erkennung'] !== null ? json_decode((string) $row['erkennung'], true) : null;
        return $row;
    }
}
