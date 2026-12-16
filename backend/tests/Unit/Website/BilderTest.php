<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Website;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Service\BildVarianten;
use Stolpersteine\Website\Bilder;

/**
 * Bildvarianten je Verwendung (5c): Hauptbilder bis 1600 mit 1200 für Handys, Mini-Vorschau 160/320,
 * Kacheln 320/480 – jede Größe im srcset muss die Website auch ausliefern.
 */
final class BilderTest extends TestCase
{
    public function testSrcsetJeVerwendung(): void
    {
        $b = Bilder::fuerOrtfoto(['id' => 7, 'foto_pfad' => 'x.jpg', 'foto_eigenes' => 1], 'Foto');
        $this->assertNotNull($b);
        $this->assertSame('/bild/ortfoto/7/320 320w, /bild/ortfoto/7/800 800w, /bild/ortfoto/7/1200 1200w, /bild/ortfoto/7/1600 1600w', $b['srcset']);
        $this->assertSame('/bild/ortfoto/7/160 160w, /bild/ortfoto/7/320 320w', $b['srcset_klein']);
        $this->assertSame('/bild/ortfoto/7/320 320w, /bild/ortfoto/7/480 480w', $b['srcset_kachel']);

        foreach (['srcset', 'srcset_klein', 'srcset_kachel'] as $feld) {
            preg_match_all('/ (\d+)w/', $b[$feld], $m);
            foreach ($m[1] as $g) {
                $this->assertContains((int) $g, BildVarianten::GROESSEN, "$feld: Größe $g wird ausgeliefert");
            }
        }
    }
}
