<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration;

use Stolpersteine\Config\Config;
use Stolpersteine\Service\SpiegelAufraeumen;
use Stolpersteine\Tests\Support\DbTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Spiegelkopien bereinigen (4d): je Dokument und Inhalt bleibt eine Kopie (die aktuelle, sonst die jüngste).
 */
final class SpiegelAufraeumenTest extends DbTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = rtrim((string) Config::get('app')['spiegel_dir'], '/');
        @mkdir($this->dir, 0775, true);
    }

    /** @var list<int> */
    private array $ids = [];

    protected function tearDown(): void
    {
        // Dokument-IDs beginnen in jedem Test neu: eigene Kopien entfernen, damit andere Tests sie nicht sehen
        foreach ($this->ids as $id) {
            foreach (glob($this->dir . "/dok_{$id}_*") ?: [] as $datei) {
                unlink($datei);
            }
        }
        $this->ids = [];
        parent::tearDown();
    }

    /** Dokument mit Kopien; Reste früherer Tests mit gleicher ID werden entfernt */
    private function dokument(array $kopien, ?string $aktuell): int
    {
        $id = Fabrik::dokument(['typ' => 'pdf']);
        $this->ids[] = $id;
        foreach (glob($this->dir . "/dok_{$id}_*") ?: [] as $alt) {
            unlink($alt);
        }
        foreach ($kopien as $datum => $inhalt) {
            file_put_contents($this->dir . "/dok_{$id}_{$datum}.pdf", $inhalt);
        }
        if ($aktuell !== null) {
            $this->pdo->prepare('UPDATE dokumente SET spiegel_pfad = ? WHERE id = ?')->execute(["dok_{$id}_{$aktuell}.pdf", $id]);
        }
        return $id;
    }

    public function testDoppelteKopienUndFassungen(): void
    {
        // A: drei gleiche Kopien, aktuell ist die mittlere → die anderen beiden gehen
        $a = $this->dokument(['20260101' => 'x', '20260601' => 'x', '20261201' => 'x'], '20260601');
        // B: alte Fassung (zweimal gespiegelt) und neue Fassung → von der alten bleibt die jüngste
        $b = $this->dokument(['20250101' => 'alt', '20250301' => 'alt', '20261212' => 'neu'], '20261212');
        // C: nur eine Kopie, D: ohne spiegel_pfad, zwei gleiche → jüngste bleibt
        $this->dokument(['20261212' => 'einzeln'], '20261212');
        $d = $this->dokument(['20260101' => 'd', '20260202' => 'd'], null);

        $r = (new SpiegelAufraeumen())->pruefen();
        $this->assertSame([
            "dok_{$a}_20260101.pdf", "dok_{$a}_20261201.pdf",
            "dok_{$b}_20250101.pdf",
            "dok_{$d}_20260101.pdf",
        ], array_column($r['loeschbar'], 'datei'));
        $bleibt = array_column($r['loeschbar'], 'bleibt', 'datei');
        $this->assertSame("dok_{$a}_20260601.pdf", $bleibt["dok_{$a}_20261201.pdf"], 'aktuelle Kopie bleibt, auch wenn jüngere da sind');
        $this->assertSame("dok_{$b}_20250301.pdf", $bleibt["dok_{$b}_20250101.pdf"]);
        $this->assertSame(3, $r['dokumente']);
        $this->assertSame(['anzahl' => 1, 'bytes' => 3], $r['fassungen']);
        $this->assertFileExists($this->dir . "/dok_{$a}_20260101.pdf", 'Probelauf ändert nichts');
    }

    public function testAusfuehrenPrueftErneut(): void
    {
        $a = $this->dokument(['20260101' => 'x', '20261201' => 'x'], '20261201');
        $b = $this->dokument(['20260101' => 'y', '20261201' => 'y'], '20261201');
        // Zwischen Probelauf und Ausführen ändert sich der Inhalt von B (nicht mehr doppelt)
        file_put_contents($this->dir . "/dok_{$b}_20260101.pdf", 'anders');

        $e = (new SpiegelAufraeumen())->ausfuehren(["dok_{$a}_20260101.pdf", "dok_{$b}_20260101.pdf", '../config.php', "dok_{$a}_20261201.pdf"], 'admin');
        $this->assertSame(["dok_{$a}_20260101.pdf"], array_column($e['geloescht'], 'datei'));
        $this->assertSame(1, $e['bytes']);
        $this->assertFileDoesNotExist($this->dir . "/dok_{$a}_20260101.pdf");
        $this->assertFileExists($this->dir . "/dok_{$a}_20261201.pdf", 'aktuelle Kopie bleibt, auch wenn angefragt');
        $this->assertFileExists($this->dir . "/dok_{$b}_20260101.pdf");
        $this->assertEqualsCanonicalizing(["dok_{$b}_20260101.pdf", 'config.php', "dok_{$a}_20261201.pdf"], $e['uebersprungen']);
        $this->assertSame('1', (string) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'spiegelkopien'"));
    }
}
