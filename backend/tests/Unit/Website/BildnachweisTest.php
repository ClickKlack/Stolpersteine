<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Website;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Website\Bildnachweis;

final class BildnachweisTest extends TestCase
{
    public function testErlaubtNurMitQuelleUndEigenOderLizenz(): void
    {
        $this->assertFalse(Bildnachweis::erlaubt([]));
        $this->assertFalse(Bildnachweis::erlaubt(['foto_pfad' => 'a.jpg']), 'fremd ohne Lizenz');
        $this->assertFalse(Bildnachweis::erlaubt(['foto_eigenes' => 1]), 'eigen, aber ohne Datei');
        $this->assertTrue(Bildnachweis::erlaubt(['foto_pfad' => 'a.jpg', 'foto_eigenes' => 1]));
        $this->assertTrue(Bildnachweis::erlaubt(['wikimedia_commons' => 'X.jpg', 'foto_lizenz_name' => 'CC BY 4.0']));
        $this->assertFalse(Bildnachweis::erlaubt(['wikimedia_commons' => 'X.jpg', 'foto_lizenz_name' => '  ']));
    }

    public function testFremdesFotoBereinigtAngaben(): void
    {
        $t = Bildnachweis::teile([
            'wikimedia_commons' => 'Stolperstein Magdeburg X.jpg',
            'foto_lizenz_autor' => '<a href="//commons">Max &amp; Moritz</a>',
            'foto_lizenz_name'  => 'CC BY-SA 4.0',
            'foto_lizenz_url'   => '//creativecommons.org/licenses/by-sa/4.0',
        ], true);
        $this->assertSame('Max & Moritz', $t['autor']);
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0', $t['lizenz_url']);
        $this->assertSame('https://commons.wikimedia.org/wiki/File:Stolperstein_Magdeburg_X.jpg', $t['quelle_url']);
        $this->assertFalse($t['eigen']);
        $this->assertSame('Foto: Max & Moritz, CC BY-SA 4.0, via Wikimedia Commons (Ausschnitt)', Bildnachweis::text($t));
    }

    public function testUnsichereLizenzUrlWirdVerworfen(): void
    {
        $t = Bildnachweis::teile(['foto_lizenz_name' => 'X', 'foto_lizenz_url' => 'javascript:alert(1)']);
        $this->assertNull($t['lizenz_url']);
    }

    public function testHtmlMaskiert(): void
    {
        $html = Bildnachweis::html(['autor' => '<b>A</b>', 'lizenz' => 'L', 'lizenz_url' => 'https://l.example/"x']);
        $this->assertSame('Foto: &lt;b&gt;A&lt;/b&gt;, <a href="https://l.example/&quot;x" rel="noopener license" target="_blank">L</a>', $html);
        $this->assertSame('Foto: unbekannt', Bildnachweis::html([]));
    }
}
