<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Repository;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Repository\AuditRepository;

/**
 * Sparsames Audit-Log: nur geänderte fachliche Felder, nur eigene Spalten, keine Geheimnisse.
 */
final class AuditDiffTest extends TestCase
{
    public function testDiffNurGeaenderteFelder(): void
    {
        [$alt, $neu] = AuditRepository::diff(
            ['id' => 1, 'inschrift' => 'HIER WOHNTE', 'status' => 'neu', 'pos_x' => 1],
            ['id' => 1, 'inschrift' => 'HIER WOHNTE', 'status' => 'freigegeben', 'pos_x' => 1]
        );
        $this->assertSame(['status' => 'neu'], $alt);
        $this->assertSame(['status' => 'freigegeben'], $neu);
    }

    public function testTechnischeFelderAlleinSindKeineAenderung(): void
    {
        [$alt, $neu] = AuditRepository::diff(
            ['id' => 1, 'geaendert_am' => '2026-12-01 10:00:00', 'zuletzt_benutzt_am' => null, 'geaendert_von' => 'a'],
            ['id' => 1, 'geaendert_am' => '2026-12-17 10:00:00', 'zuletzt_benutzt_am' => '2026-12-17', 'geaendert_von' => 'b']
        );
        $this->assertSame([], $alt);
        $this->assertSame([], $neu);
    }

    public function testVergleichDerWerte(): void
    {
        $this->assertSame([], AuditRepository::diff(['n' => '1', 'lat' => '52.10'], ['n' => 1, 'lat' => 52.1])[1], 'Zahl gegen Zahl-als-Text');
        $this->assertSame(['nr' => '8'], AuditRepository::diff(['nr' => '08'], ['nr' => '8'])[1], 'Texte exakt');
        $this->assertSame(['x' => ''], AuditRepository::diff(['x' => null], ['x' => ''])[1], 'null ≠ leer');
        $this->assertSame(['neu' => 'a'], AuditRepository::diff([], ['neu' => 'a'])[1], 'fehlt im Altwert = vorher null');
        $this->assertSame([], AuditRepository::diff(['nur_alt' => 'a'], [])[1], 'Teil-Update nennt nur Gesetztes');
        $this->assertSame([], AuditRepository::diff(['p' => [['id' => 1]]], ['p' => [['id' => 1]]])[1]);
        $this->assertSame(['p' => [['id' => 2]]], AuditRepository::diff(['p' => [['id' => 1]]], ['p' => [['id' => 2]]])[1]);
    }

    public function testBereinigenBeschraenktZeilenAufEigeneSpalten(): void
    {
        $spalten = ['id', 'person_id', 'inschrift'];
        $this->assertSame(
            ['id' => 3, 'person_id' => 7, 'inschrift' => 'X'],
            AuditRepository::bereinigen(['id' => 3, 'person_id' => 7, 'inschrift' => 'X', 'nachname' => 'Cohn', 'stadtteil' => 'Altstadt'], $spalten)
        );
        // Ohne `id` ist es keine Datensatzzeile (z. B. Zusammenfassung) – bleibt unverändert
        $this->assertSame(['anzahl' => 2], AuditRepository::bereinigen(['anzahl' => 2], $spalten));
        // Keine echte Tabelle: nichts filtern
        $this->assertSame(['id' => 1, 'frei' => 'x'], AuditRepository::bereinigen(['id' => 1, 'frei' => 'x'], null));
        $this->assertNull(AuditRepository::bereinigen(null, $spalten));
    }

    public function testGeheimnisseWerdenNieGespeichert(): void
    {
        $this->assertSame(
            ['id' => 1, 'benutzername' => 'erika'],
            AuditRepository::bereinigen(['id' => 1, 'benutzername' => 'erika', 'passwort_hash' => 'x', 'passwort_reset_token' => 'y'], null)
        );
    }
}
