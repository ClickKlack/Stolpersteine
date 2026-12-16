<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use PDO;
use Stolpersteine\Config\Database;

class VerlegeortFotoRepository
{
    public const TYPEN = ['steine', 'lage', 'umgebung', 'sonstig'];

    private const FELDER = [
        'typ', 'beschreibung', 'reihenfolge', 'hauptbild',
        'foto_pfad', 'hash', 'wikimedia_commons', 'commons_sha1',
        'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url', 'foto_eigenes',
        'aufnahme_datum', 'lat', 'lon',
    ];

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    public function findByVerlegeort(int $verlegeortId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT f.*,
                    (SELECT COUNT(*) FROM verlegeort_foto_zuschnitte z WHERE z.verlegeort_foto_id = f.id) AS zuschnitte_anzahl
             FROM verlegeort_fotos f
             WHERE f.verlegeort_id = ?
             ORDER BY f.hauptbild DESC, f.reihenfolge, f.id'
        );
        $stmt->execute([$verlegeortId]);
        return $stmt->fetchAll();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM verlegeort_fotos WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Nächste freie Reihenfolge-Nummer am Verlegeort */
    public function naechsteReihenfolge(int $verlegeortId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(reihenfolge), 0) + 1 FROM verlegeort_fotos WHERE verlegeort_id = ?');
        $stmt->execute([$verlegeortId]);
        return (int) $stmt->fetchColumn();
    }

    public function hatHauptbild(int $verlegeortId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM verlegeort_fotos WHERE verlegeort_id = ? AND hauptbild = 1 LIMIT 1');
        $stmt->execute([$verlegeortId]);
        return $stmt->fetchColumn() !== false;
    }

    public function create(int $verlegeortId, array $data, string $benutzer): int
    {
        $spalten = ['verlegeort_id', 'erstellt_von', 'geaendert_von'];
        $werte   = [$verlegeortId, $benutzer, $benutzer];

        foreach (self::FELDER as $feld) {
            if (array_key_exists($feld, $data)) {
                $spalten[] = $feld;
                $werte[]   = $data[$feld];
            }
        }

        $sql = 'INSERT INTO verlegeort_fotos (' . implode(', ', $spalten) . ')
                VALUES (' . implode(', ', array_fill(0, count($spalten), '?')) . ')';
        $this->pdo->prepare($sql)->execute($werte);
        $id = (int) $this->pdo->lastInsertId();
        if (!empty($data['foto_pfad'])) {
            $this->benutzt([$id]);   // Frist für das Löschen des Vollbilds (Seite „Speicher“) beginnt
        }
        if (!empty($data['commons_sha1'])) {
            $this->pdo->prepare('UPDATE verlegeort_fotos SET commons_geprueft_am = NOW(), geaendert_am = geaendert_am WHERE id = ?')
                ->execute([$id]);
        }
        return $id;
    }

    /** Aktualisiert nur die übergebenen Felder */
    public function update(int $id, array $data, string $benutzer): void
    {
        $sets   = ['geaendert_von = ?'];
        $params = [$benutzer];

        foreach (self::FELDER as $feld) {
            if (array_key_exists($feld, $data)) {
                $sets[]   = "$feld = ?";
                $params[] = $data[$feld];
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
            // Neue oder zurückgeholte Datei: Frist beginnt neu, das Vollbild ist wieder da
            $sets[] = 'zuletzt_benutzt_am = NOW()';
            $sets[] = 'vollbild_entfernt_am = NULL';
        }

        $params[] = $id;
        $this->pdo->prepare('UPDATE verlegeort_fotos SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($params);
    }

    /**
     * Merkt die Benutzung von Fotos mit lokaler Datei vor (Steineditor geöffnet, Zuschnitte gespeichert):
     * Die Frist bis zum Löschen des Vollbilds beginnt neu. Zählt nicht als Änderung (geaendert_am bleibt).
     */
    public function benutzt(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return;
        }
        $this->pdo->prepare(
            'UPDATE verlegeort_fotos SET zuletzt_benutzt_am = NOW(), geaendert_am = geaendert_am
             WHERE foto_pfad IS NOT NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        )->execute($ids);
    }

    /** Macht ein Foto zum einzigen Hauptbild seines Verlegeorts */
    public function setHauptbild(int $verlegeortId, int $fotoId, string $benutzer): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE verlegeort_fotos SET hauptbild = 0, geaendert_von = ? WHERE verlegeort_id = ? AND hauptbild = 1 AND id <> ?')
                ->execute([$benutzer, $verlegeortId, $fotoId]);
            $this->pdo->prepare('UPDATE verlegeort_fotos SET hauptbild = 1, geaendert_von = ? WHERE id = ?')
                ->execute([$benutzer, $fotoId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Erstes verbleibendes Foto zum Hauptbild machen, falls keines mehr markiert ist */
    public function hauptbildNachruecken(int $verlegeortId, string $benutzer): void
    {
        if ($this->hatHauptbild($verlegeortId)) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM verlegeort_fotos WHERE verlegeort_id = ? ORDER BY reihenfolge, id LIMIT 1');
        $stmt->execute([$verlegeortId]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $this->setHauptbild($verlegeortId, (int) $id, $benutzer);
        }
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM verlegeort_fotos WHERE id = ?')->execute([$id]);
    }

    /** Alle lokalen Dateipfade (Fotos und Zuschnitte) eines Verlegeorts – zum Aufräumen beim Löschen */
    public function allePfadeFuerVerlegeort(int $verlegeortId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT foto_pfad FROM verlegeort_fotos WHERE verlegeort_id = ? AND foto_pfad IS NOT NULL
             UNION ALL
             SELECT z.dateipfad FROM verlegeort_foto_zuschnitte z
             JOIN verlegeort_fotos f ON f.id = z.verlegeort_foto_id
             WHERE f.verlegeort_id = ?'
        );
        $stmt->execute([$verlegeortId, $verlegeortId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Rechnet die Ecken aller Zuschnitte eines Fotos mit einer Punkt-Funktion um
     * (z. B. nach dem Drehen des Originals). Gibt die Anzahl der Zuschnitte zurück.
     */
    public function zuschnittEckenUmrechnen(int $fotoId, callable $punkt): int
    {
        $stmt = $this->pdo->prepare('SELECT id, ecken FROM verlegeort_foto_zuschnitte WHERE verlegeort_foto_id = ?');
        $stmt->execute([$fotoId]);
        $zeilen = $stmt->fetchAll();

        $update = $this->pdo->prepare('UPDATE verlegeort_foto_zuschnitte SET ecken = ? WHERE id = ?');
        foreach ($zeilen as $z) {
            $ecken = json_decode((string) $z['ecken'], true) ?: [];
            $neu   = array_map(fn(array $p) => array_map(fn($v) => round($v, 1), $punkt((float) $p[0], (float) $p[1])), $ecken);
            $update->execute([json_encode($neu), $z['id']]);
        }
        return count($zeilen);
    }

    /** Dateipfade aller Zuschnitte eines Fotos (zum Aufräumen beim Löschen) */
    public function zuschnittPfade(int $fotoId): array
    {
        $stmt = $this->pdo->prepare('SELECT dateipfad FROM verlegeort_foto_zuschnitte WHERE verlegeort_foto_id = ?');
        $stmt->execute([$fotoId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
