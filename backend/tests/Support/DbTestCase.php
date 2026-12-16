<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Config\Database;

/**
 * Basis für Tests mit Datenbank: Vor jedem Test werden alle Tabellen geleert
 * (Stammdaten wie Templates und Konfiguration bleiben erhalten).
 *
 * Kein Rollback pro Test: Der getestete Code öffnet teilweise selbst Transaktionen.
 */
abstract class DbTestCase extends TestCase
{
    protected \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        TestDatenbank::leeren();
        $this->pdo = Database::connection();
    }

    protected function zeile(string $sql, array $params = []): ?array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $z = $st->fetch(\PDO::FETCH_ASSOC);
        return $z === false ? null : $z;
    }

    protected function zeilen(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    protected function wert(string $sql, array $params = []): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchColumn();
    }
}
