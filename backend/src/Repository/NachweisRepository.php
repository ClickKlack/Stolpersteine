<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use PDO;
use Stolpersteine\Config\Database;

/**
 * Nachweise zu Personen in externen Archiven und Datenbanken (Gedenkbuch, Arolsen, holocaust.cz …).
 * Gespeichert werden nur Verweise: Quelle + Kennung (Link über quellen.url_muster) oder eine eigene URL.
 */
class NachweisRepository
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** Link eines Nachweises: Muster der Quelle mit Kennung, sonst die eigene URL */
    public static function link(?string $muster, ?string $kennung, ?string $url): ?string
    {
        if ($muster && $kennung !== null && $kennung !== '') {
            return str_replace('{id}', rawurlencode($kennung), $muster);
        }
        return $url ?: null;
    }

    private const SELECT = 'SELECT n.id, n.person_id, n.quelle_id, n.kennung, n.url, n.angabe, n.oeffentlich, n.notiz,
                                   n.erstellt_am, n.erstellt_von, n.geaendert_am, n.geaendert_von,
                                   q.anzeigename AS quelle_name, q.domain AS quelle_domain, q.url_muster
                            FROM personen_nachweise n
                            JOIN quellen q ON q.id = n.quelle_id';

    private static function mitLink(array $z): array
    {
        $z['oeffentlich'] = (int) $z['oeffentlich'];
        $z['link'] = self::link($z['url_muster'], $z['kennung'], $z['url']);
        return $z;
    }

    /** Alle Nachweise einer Person (Verwaltung), nach Quelle und Kennung */
    public function fuerPerson(int $personId): array
    {
        $stmt = $this->pdo->prepare(self::SELECT . ' WHERE n.person_id = ? ORDER BY q.anzeigename, n.angabe, n.kennung, n.id');
        $stmt->execute([$personId]);
        return array_map([self::class, 'mitLink'], $stmt->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(self::SELECT . ' WHERE n.id = ?');
        $stmt->execute([$id]);
        $z = $stmt->fetch();
        return $z ? self::mitLink($z) : null;
    }

    public function quelle(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, domain, anzeigename, url_muster FROM quellen WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function create(int $personId, array $d, string $benutzer): int
    {
        $this->pdo->prepare(
            'INSERT INTO personen_nachweise (person_id, quelle_id, kennung, url, angabe, oeffentlich, notiz, erstellt_von, geaendert_von)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$personId, $d['quelle_id'], $d['kennung'], $d['url'], $d['angabe'], $d['oeffentlich'], $d['notiz'], $benutzer, $benutzer]);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, array $d, string $benutzer): void
    {
        $this->pdo->prepare(
            'UPDATE personen_nachweise SET quelle_id = ?, kennung = ?, url = ?, angabe = ?, oeffentlich = ?, notiz = ?, geaendert_von = ?
             WHERE id = ?'
        )->execute([$d['quelle_id'], $d['kennung'], $d['url'], $d['angabe'], $d['oeffentlich'], $d['notiz'], $benutzer, $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM personen_nachweise WHERE id = ?')->execute([$id]);
    }
}
