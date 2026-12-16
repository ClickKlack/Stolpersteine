<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Website;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Website\Format;

final class FormatTest extends TestCase
{
    public function testDatumNachGenauigkeit(): void
    {
        $this->assertSame('9. August 1939', Format::datum('1939-08-09'));
        $this->assertSame('9. August 1939', Format::datum('1939-08-09', null));
        $this->assertSame('August 1939', Format::datum('1939-08-01', 'monat'));
        $this->assertSame('1939', Format::datum('1939-01-01', 'jahr'));
        $this->assertNull(Format::datum(null));
        $this->assertNull(Format::datum(''));
        $this->assertNull(Format::datum('unbekannt'));
    }

    public function testIsoDatum(): void
    {
        $this->assertSame('1939-08-09', Format::isoDatum('1939-08-09 00:00:00'));
        $this->assertSame('1939-08', Format::isoDatum('1939-08-09', 'monat'));
        $this->assertSame('1939', Format::isoDatum('1939-08-09', 'jahr'));
        $this->assertNull(Format::isoDatum(null));
    }

    public function testLebensdaten(): void
    {
        $this->assertSame('1872–1939', Format::lebensdaten(['geburtsdatum' => '1872-01-01', 'sterbedatum' => '1939-05-02']));
        $this->assertSame('geb. 1872', Format::lebensdaten(['geburtsdatum' => '1872-01-01']));
        $this->assertSame('gest. 1942', Format::lebensdaten(['sterbedatum' => '1942-01-01']));
        $this->assertSame('', Format::lebensdaten([]));
    }

    public function testNamen(): void
    {
        $p = ['titel' => 'Dr.', 'vorname' => 'Max', 'nachname' => 'Cohn'];
        $this->assertSame('Dr. Max Cohn', Format::name($p));
        $this->assertSame('Cohn, Dr. Max', Format::nameRegister($p));
        $this->assertSame('Cohn', Format::name(['vorname' => ' ', 'nachname' => 'Cohn']));
        $this->assertSame('Cohn', Format::nameRegister(['nachname' => 'Cohn']));
    }

    public function testAdresse(): void
    {
        $this->assertSame('Breiter Weg 12', Format::adresse(['strasse' => 'Breiter Weg', 'hausnummer' => '12']));
        $this->assertSame('Verlegeort 7', Format::adresse(['verlegeort_id' => 7]));
    }

    public function testSlug(): void
    {
        $this->assertSame('max-koenigsberger', Format::slug('Max Königsberger'));
        $this->assertSame('strasse-des-friedens-3a', Format::slug(' Straße des Friedens 3a '));
        $this->assertSame('rene-garcon', Format::slug('René Garçon'));
        $this->assertSame('', Format::slug('???'));
    }

    public function testUmschrift(): void
    {
        $this->assertSame('mueller strasse', Format::umschrift('Müller Straße'));
    }

    public function testGroesse(): void
    {
        $this->assertNull(Format::groesse(null));
        $this->assertNull(Format::groesse(0));
        $this->assertSame('2 KB', Format::groesse(2048));
        $this->assertSame('1,5 MB', Format::groesse(1572864));
    }

    public function testDokumentTitelUndDomain(): void
    {
        $this->assertSame('Abolnik Emanuel', Format::dokumentTitel('Abolnik_Emanuel.PDF'));
        $this->assertSame('magdeburg.de', Format::domain('https://www.Magdeburg.de/x'));
        $this->assertNull(Format::domain(null));
    }

    public function testZahlEntfernungAnzahlWort(): void
    {
        $this->assertSame('1.234', Format::zahl(1234));
        $this->assertSame('0', Format::zahl(null));
        $this->assertSame('120 m', Format::entfernung(123.0));
        $this->assertSame('1,5 km', Format::entfernung(1500.0));
        $this->assertSame('', Format::entfernung(null));
        $this->assertSame('einem', Format::anzahlWort(1));
        $this->assertSame('13', Format::anzahlWort(13));
    }

    public function testKuerzen(): void
    {
        $this->assertSame('kurz', Format::kuerzen("  kurz \n", 10));
        $this->assertSame('Ein langer Text …', Format::kuerzen('Ein langer Text mit vielen Wörtern', 18));
    }
}
