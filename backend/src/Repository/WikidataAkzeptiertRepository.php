<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use PDO;
use Stolpersteine\Config\Database;

/**
 * Im Wikidata-Abgleich bewusst akzeptierte Unterschiede.
 * Ein Eintrag gilt nur, solange DB- und Wikidata-Wert den gespeicherten Werten entsprechen.
 */
class WikidataAkzeptiertRepository
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wikidata_akzeptiert WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Alle Einträge mit Name und Adresse des Steins (für die Liste „Akzeptiert“) */
    public function alle(): array
    {
        return $this->pdo->query(
            "SELECT a.*, s.typ,
                    COALESCE(CONCAT(p.nachname, ', ', p.vorname), CONCAT('Stolperschwelle ', s.bezeichnung)) AS name,
                    TRIM(CONCAT(COALESCE(str.name, ''), ' ', COALESCE(v.hausnummer_aktuell, ''))) AS adresse
             FROM wikidata_akzeptiert a
             LEFT JOIN stolpersteine s ON s.id = a.stolperstein_id
             LEFT JOIN personen p ON p.id = s.person_id
             LEFT JOIN verlegeorte v ON v.id = s.verlegeort_id
             LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             LEFT JOIN strassen str ON str.id = al.strasse_id
             ORDER BY a.erstellt_am DESC, a.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Legt einen Eintrag an bzw. ersetzt den bestehenden für (Stein, QID, Feld).
     *
     * @return array{neu: array, alt: ?array}
     */
    public function speichern(?int $steinId, string $qid, string $feld, ?string $wertDb, ?string $wertWd, ?string $begruendung, string $benutzer): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM wikidata_akzeptiert WHERE stolperstein_id <=> ? AND qid = ? AND feld = ?'
        );
        $stmt->execute([$steinId, $qid, $feld]);
        $alt = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($alt !== null) {
            $this->pdo->prepare('DELETE FROM wikidata_akzeptiert WHERE id = ?')->execute([$alt['id']]);
        }
        $this->pdo->prepare(
            'INSERT INTO wikidata_akzeptiert (stolperstein_id, qid, feld, wert_db, wert_wikidata, begruendung, erstellt_von)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$steinId, $qid, $feld, $wertDb, $wertWd, $begruendung, $benutzer]);
        return ['neu' => $this->findById((int) $this->pdo->lastInsertId()), 'alt' => $alt];
    }

    public function loeschen(int $id): void
    {
        $this->pdo->prepare('DELETE FROM wikidata_akzeptiert WHERE id = ?')->execute([$id]);
    }
}
