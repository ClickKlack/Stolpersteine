<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Website;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Website\Links;

final class LinksTest extends TestCase
{
    public function testSteinUndOrt(): void
    {
        $this->assertSame('/stein/5-dr-max-cohn', Links::stein(['id' => 5, 'titel' => 'Dr.', 'vorname' => 'Max', 'nachname' => 'Cohn']));
        $this->assertSame('/ort/9-breiter-weg-12', Links::ort(['id' => 9, 'strasse' => 'Breiter Weg', 'hausnummer' => '12']));
        $this->assertSame('/ort/9', Links::ort(['verlegeort_id' => 9], 'verlegeort_id'));
        $this->assertSame('/stadtteil/alte-neustadt', Links::stadtteil('Alte Neustadt'));
        $this->assertSame('/bild/stein/3/320', Links::bild('stein', 3, 320));
    }

    public function testAbsolutNutztWebsiteUrlAusKonfiguration(): void
    {
        $this->assertSame('https://stolpersteine.test/karte', Links::absolut('/karte'));
    }

    public function testExterneLinks(): void
    {
        $this->assertSame('https://de.wikipedia.org/wiki/Breiter_Weg_%28Magdeburg%29', Links::wikipedia('Breiter Weg (Magdeburg)'));
        $this->assertNull(Links::wikipedia(' '));
        $this->assertSame('https://www.wikidata.org/wiki/Q42', Links::wikidata('Q42'));
        $this->assertNull(Links::wikidata('42'));
        $this->assertNull(Links::osm(null, 11.6));
        $this->assertStringContainsString('mlat=52.130000', (string) Links::osm(52.13, 11.63));
        $this->assertStringContainsString('52.130000%2C11.630000', (string) Links::route(52.13, 11.63));
    }
}
