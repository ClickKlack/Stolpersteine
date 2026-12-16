<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Config\Config;
use Stolpersteine\Tests\Support\TestDatenbank;

/**
 * schema.sql muss dem Stand „schema.sql + alle Migrationen“ entsprechen.
 * Wer eine Migration schreibt, muss schema.sql mitziehen – sonst schlägt dieser Test fehl.
 */
final class SchemaTest extends TestCase
{
    public function testSchemaSqlEnthaeltAlleMigrationen(): void
    {
        $nurSchema = TestDatenbank::name() . '_schema_test';
        $nurSchema = preg_replace('/_test_schema_test$/', '_schema_test', $nurSchema);
        TestDatenbank::leerAnlegen($nurSchema);
        $m = TestDatenbank::verbinden($nurSchema);
        TestDatenbank::dateiAusfuehren($m, dirname(__DIR__, 2) . '/db/schema.sql', false);
        $m->close();

        try {
            $erwartet = $this->struktur(TestDatenbank::name());
            $ist      = $this->struktur($nurSchema);
            $this->assertSame([], array_values(array_diff($erwartet, $ist)), 'Fehlt in schema.sql (nur per Migration vorhanden)');
            $this->assertSame([], array_values(array_diff($ist, $erwartet)), 'Nur in schema.sql, durch Migrationen nicht erreichbar');
        } finally {
            $m = TestDatenbank::verbinden();
            $m->query("DROP DATABASE IF EXISTS `{$nurSchema}`");
            $m->close();
        }
    }

    /** Spalten (ohne Reihenfolge und Kommentare) und Indizes einer Datenbank als vergleichbare Zeilen */
    private function struktur(string $db): array
    {
        $m = TestDatenbank::verbinden();
        $zeilen = [];
        $r = $m->query(sprintf(
            "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COALESCE(COLUMN_DEFAULT, '∅'), EXTRA
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '%s'",
            $m->real_escape_string($db)
        ));
        foreach ($r->fetch_all() as $z) {
            $zeilen[] = 'Spalte ' . implode(' | ', $z);
        }
        $r = $m->query(sprintf(
            "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
             FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '%s'
             GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE",
            $m->real_escape_string($db)
        ));
        foreach ($r->fetch_all() as $z) {
            $zeilen[] = 'Index ' . implode(' | ', $z);
        }
        $m->close();
        sort($zeilen);
        return $zeilen;
    }
}
