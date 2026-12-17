<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration;

use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Tests\Support\DbTestCase;

/**
 * AuditRepository::log gegen die Datenbank: Spaltenfilter nur bei Datensatzänderungen.
 */
final class AuditLogTest extends DbTestCase
{
    public function testAndereAktionenBehaltenIhreFelderTrotzId(): void
    {
        $e = ['typ' => 'stein', 'id' => 7, 'ergebnis' => 'aktualisiert', 'lizenz' => 'CC BY-SA 4.0', 'autor' => 'X'];
        AuditRepository::log('test', 'LIZENZ', 'stolpersteine', 7, null, $e);
        $neu = json_decode((string) $this->wert("SELECT neuwert FROM audit_log WHERE aktion = 'LIZENZ'"), true);
        $this->assertSame($e, $neu);
    }

    public function testDatensatzzeilenOhneFremdfelder(): void
    {
        AuditRepository::log('test', 'DELETE', 'stolpersteine', 7, ['id' => 7, 'inschrift' => 'X', 'nachname' => 'Cohn'], null);
        $alt = json_decode((string) $this->wert("SELECT altwert FROM audit_log WHERE aktion = 'DELETE'"), true);
        $this->assertSame(['id' => 7, 'inschrift' => 'X'], $alt);
    }
}
