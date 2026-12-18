<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Service\CommonsBeschreibungService;
use Stolpersteine\Service\ExportService;
use Stolpersteine\Service\FotoService;
use Stolpersteine\Service\ZuordnungService;

/**
 * Reine Hilfsfunktionen aus Diensten: Namensabgleich (Steineditor), Foto-Geometrie, Commons-Dateinamen.
 */
final class HilfsfunktionenTest extends TestCase
{
    public function testNormalisieren(): void
    {
        $this->assertSame('MUELLERLUEDENSCHEIDT', ZuordnungService::normalisieren('Müller-Lüdenscheidt'));
        $this->assertSame('STRASSE', ZuordnungService::normalisieren('Straße'));
        $this->assertSame('RENE', ZuordnungService::normalisieren('René'));
        $this->assertSame('', ZuordnungService::normalisieren(null));
    }

    public function testVergleichenSicherNurMitJahrgang(): void
    {
        $person = ['vorname' => 'Max Moritz', 'nachname' => 'Cohn', 'jahrgang' => 1880];
        $this->assertSame('sicher', ZuordnungService::vergleichen(['vorname' => 'Max', 'nachname' => 'COHN', 'jahrgang' => 1880], $person)['stufe']);
        $this->assertSame('unsicher', ZuordnungService::vergleichen(['vorname' => 'Max', 'nachname' => 'Cohn', 'jahrgang' => 1881], $person)['stufe']);
        $this->assertSame('unsicher', ZuordnungService::vergleichen(['vorname' => 'Max', 'nachname' => 'Kohn'], $person)['stufe'], 'Lesefehler, Abstand 1');
        $this->assertNull(ZuordnungService::vergleichen(['vorname' => 'Erika', 'nachname' => 'Schulz'], $person)['stufe']);
        $this->assertNull(ZuordnungService::vergleichen(['vorname' => 'Max'], $person)['stufe'], 'ohne Nachname kein Vorschlag');
    }

    public function testVergleichenUmlautSchreibweisen(): void
    {
        $person = ['vorname' => 'Ännchen', 'nachname' => 'Ölze', 'jahrgang' => 1892];
        $this->assertSame('sicher', ZuordnungService::vergleichen(['vorname' => 'AENNCHEN', 'nachname' => 'OELZE', 'jahrgang' => '1892'], $person)['stufe']);
    }

    public function testSchwelleVergleichen(): void
    {
        $schwelle = ['bezeichnung' => 'Landgericht Magdeburg', 'inschrift' => "In diesem Gebäude\nwurden Menschen\nverurteilt und entrechtet"];
        $this->assertSame('sicher', ZuordnungService::schwelleVergleichen(['bezeichnung' => 'Landgericht', 'inschrift' => null], $schwelle)['stufe'],
            'Bezeichnung enthalten, keine Inschrift erkannt');
        $this->assertSame('sicher', ZuordnungService::schwelleVergleichen(['bezeichnung' => 'Justizgebäude',
            'inschrift' => "IN DIESEM GEBÄUDE\nWURDEN MENSCHEN\nVERURTEILT UND ENTRECHTET"], $schwelle)['stufe'], 'Inschrift fast gleich');
        $this->assertSame('unsicher', ZuordnungService::schwelleVergleichen(['bezeichnung' => 'Landgericht Magdeburg',
            'inschrift' => 'Hier lebten Kinder des Waisenhauses'], $schwelle)['stufe'], 'gleiche Bezeichnung, andere Inschrift');
        $this->assertNull(ZuordnungService::schwelleVergleichen(['bezeichnung' => 'Waisenhaus',
            'inschrift' => 'Hier lebten Kinder des Waisenhauses'], $schwelle)['stufe']);
    }

    public function testPunktDrehen(): void
    {
        // Bild 400×300, Punkt (10, 20)
        $this->assertSame([10.0, 20.0], FotoService::punktDrehen(10, 20, 0, 400, 300));
        $this->assertSame([280.0, 10.0], FotoService::punktDrehen(10, 20, 90, 400, 300));
        $this->assertSame([390.0, 280.0], FotoService::punktDrehen(10, 20, 180, 400, 300));
        $this->assertSame([20.0, 390.0], FotoService::punktDrehen(10, 20, 270, 400, 300));
    }

    public function testIstEigeneDatei(): void
    {
        $this->assertTrue(FotoService::istEigeneDatei('Max_Muster', 'irgendwer', 'Max Muster', null), 'Hochlader = eigener Benutzer');
        $this->assertTrue(FotoService::istEigeneDatei('Fremd', 'Jörg Beispiel', null, '[[User:Jb|Jörg Beispiel]]'), 'Urheber = konfigurierter Autor');
        $this->assertFalse(FotoService::istEigeneDatei('Fremd', 'Andere Person', 'Max Muster', '[[User:Jb|Jörg Beispiel]]'));
        $this->assertFalse(FotoService::istEigeneDatei(null, '', '', ''));
    }

    public function testCommonsDateiname(): void
    {
        $this->assertSame('Stolperstein Magdeburg Breiter Weg 12 Max Cohn.jpg', CommonsBeschreibungService::dateinameBereinigen(' Stolperstein Magdeburg Breiter Weg 12 Max Cohn.JPEG ', 'jpg'));
        $this->assertSame('A B C.jpg', CommonsBeschreibungService::dateinameBereinigen('A [B] / C', 'jpg'));
        $this->assertSame('', CommonsBeschreibungService::dateinameBereinigen('  ', 'jpg'));
        $this->assertSame('jpg', CommonsBeschreibungService::endung('x.jpeg'));
        $this->assertSame('png', CommonsBeschreibungService::endung('x.PNG'));
        $this->assertSame('jpg', CommonsBeschreibungService::endung(null));
    }

    /** Wikipedia-Export: Dateiname wie auf der Commons-Dateiseite */
    public function testExportCommonsDateiname(): void
    {
        $this->assertSame('Stolperstein Magdeburg Max Cohn.jpg', ExportService::commonsDateiname('Stolperstein_Magdeburg_Max_Cohn.jpg'));
        $this->assertSame('Stolpersteine Magdeburg Wilhelm Krüger.jpg', ExportService::commonsDateiname('Stolpersteine_Magdeburg_Wilhelm_Kr%C3%BCger.jpg'));
        $this->assertSame('Stolperstein Magdeburg.jpg', ExportService::commonsDateiname(' File:stolperstein_Magdeburg.jpg '));
        $this->assertSame('Übersicht a b.jpg', ExportService::commonsDateiname('Datei:übersicht__a _b.jpg'));
        $this->assertSame('Stolperstein - MD - Halberstädter Strasse 8.jpg', ExportService::commonsDateiname('Stolperstein - MD - Halberstädter Strasse 8.jpg'));
        $this->assertSame('100% Stein.jpg', ExportService::commonsDateiname('100%_Stein.jpg'));
        $this->assertSame('', ExportService::commonsDateiname(''));
    }

    /** Sortierschlüssel für Kategorien nach Hilfe:Kategorien */
    public function testSortierschluessel(): void
    {
        $this->assertSame('Bruckfeld', ExportService::sortierschluessel('Brückfeld'));
        $this->assertSame('Leipziger Strasse', ExportService::sortierschluessel('Leipziger Straße'));
        $this->assertSame('Westerhusen', ExportService::sortierschluessel('Westerhüsen'));
        $this->assertSame('Magdeburg-Alte Neustadt', ExportService::sortierschluessel('Magdeburg-Alte Neustadt'));
        $this->assertSame('Oeuvre Cafe', ExportService::sortierschluessel('Oeuvre Café'));
    }
}
