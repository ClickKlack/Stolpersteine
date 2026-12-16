<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Website;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Website\Lageplan;

/** Lageplan der Website: Raster, Lücken, Breite von Stolperschwellen */
final class LageplanTest extends TestCase
{
    private static function stein(int $id, int $x, int $y): array
    {
        return ['id' => $id, 'pos_x' => $x, 'pos_y' => $y, 'typ' => 'stein'];
    }

    public function testSchwelleBelegtIhreBreite(): void
    {
        // Landgericht-Fall: Schwelle (Breite 2) in Zeile 1 ab Spalte 3, Steine in Zeile 1 und 2
        $steine = [
            self::stein(1, 1, 1), self::stein(2, 2, 1),
            ['id' => 9, 'pos_x' => 3, 'pos_y' => 1, 'typ' => 'schwelle', 'raster_breite' => 2],
            self::stein(3, 5, 1), self::stein(4, 1, 2),
        ];
        $plan = new Lageplan($steine);
        $this->assertSame(5, $plan->spalten, 'keine Lücke unter der Schwelle');
        $this->assertSame(['zeile' => 1, 'spalte' => 3, 'breite' => 2, 'schwelle' => true], $plan->positionen[9]);
        $this->assertSame(5, $plan->positionen[3]['spalte']);
        $this->assertSame(1, $plan->positionen[1]['breite']);
        $this->assertFalse($plan->hatLuecken());
        $this->assertNull($plan->lageText(9), 'keine Steinzählung für die Schwelle');
    }

    public function testSchwelleOhneBreiteIstAchtZellen(): void
    {
        $this->assertSame(8, Lageplan::zellen(['typ' => 'schwelle', 'raster_breite' => null]));
        $this->assertSame(1, Lageplan::zellen(['typ' => 'schwelle', 'raster_breite' => 1]));
        $this->assertSame(1, Lageplan::zellen(['pos_x' => 1]));
    }

    public function testAusgeblendeteSchwelleLaesstKeineLuecke(): void
    {
        // Nicht freigegebene Schwelle über Spalten 2–3 zwischen zwei Steinen: Spalten fallen weg
        $plan = new Lageplan([self::stein(1, 1, 1), self::stein(2, 4, 1)], null,
            [['pos_x' => 2, 'pos_y' => 1, 'typ' => 'schwelle', 'raster_breite' => 2]]);
        $this->assertSame(2, $plan->spalten);
        $this->assertFalse($plan->hatLuecken());
    }

    public function testLueckeZwischenGruppen(): void
    {
        $plan = new Lageplan([self::stein(1, 1, 1), self::stein(2, 4, 1)]);
        $this->assertTrue($plan->hatLuecken());
        $this->assertSame(3, $plan->spalten, 'zwei Leerspalten zu einer Lücke zusammengefasst');
    }
}
