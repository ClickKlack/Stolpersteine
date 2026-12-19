<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Service\CommonsUploadService;
use Stolpersteine\Service\CommonsVerweisService as V;

/**
 * Verweise Gesamtbild ↔ Ausschnitte auf Commons: {{Image extracted}} / {{Extracted from}}.
 */
class CommonsVerweisTest extends TestCase
{
    private function seite(string $parameter): string
    {
        return "=={{int:filedesc}}==\n{{Information\n|description={{de|1=X}}\n|date=2026-01-01\n"
            . "|source={{own}}\n|author=[[User:A|A]]\n{$parameter}}}\n\n[[Category:X]]\n";
    }

    public function testGesamtbildNeueVorlage(): void
    {
        $neu = V::gesamtbildVerweise($this->seite("|other versions=\n"), ['A_b.jpg', 'File:C.jpg']);
        $this->assertStringContainsString("|other versions={{Image extracted|A b.jpg|C.jpg}}\n}}", $neu);
    }

    public function testGesamtbildAlteLinksWerdenErsetzt(): void
    {
        $alt = $this->seite("|other versions=[[:File:A.jpg]]<br>[[:File:Fremd.jpg]]<br>[[:File:B.jpg]]\n");
        $neu = V::gesamtbildVerweise($alt, ['A.jpg', 'B.jpg']);
        $this->assertStringContainsString("|other versions=[[:File:Fremd.jpg]]\n{{Image extracted|A.jpg|B.jpg}}\n}}", $neu);
        $this->assertStringNotContainsString('[[:File:A.jpg]]', $neu);
        // Zweiter Lauf: nichts zu tun
        $this->assertSame($neu, V::gesamtbildVerweise($neu, ['A.jpg', 'B.jpg']));
    }

    public function testGesamtbildOhneParameter(): void
    {
        $neu = V::gesamtbildVerweise($this->seite(''), ['A.jpg']);
        $this->assertStringContainsString("|author=[[User:A|A]]\n|other versions={{Image extracted|A.jpg}}\n", $neu);
    }

    public function testGesamtbildVorhandeneVorlageMehrzeilig(): void
    {
        $alt = $this->seite("|other versions=\n{{Image extracted\n|StolpersteinA.jpg\n|StolpersteinB.jpg}}\n");
        $neu = V::gesamtbildVerweise($alt, ['StolpersteinB.jpg', 'Stolperstein_C.jpg']);
        $this->assertStringContainsString("{{Image extracted\n|StolpersteinA.jpg\n|StolpersteinB.jpg\n|Stolperstein C.jpg}}", $neu);
        $this->assertSame($alt, V::gesamtbildVerweise($alt, ['StolpersteinA.jpg']));
    }

    public function testGesamtbildKurzformUndGalerie(): void
    {
        $alt = $this->seite("|other versions={{IE|A.jpg}}\n");
        $this->assertStringContainsString('{{IE|A.jpg|B.jpg}}', V::gesamtbildVerweise($alt, ['A.jpg', 'B.jpg']));
        $this->assertNull(V::gesamtbildVerweise($this->seite("|other versions=<gallery>\nX.jpg\n</gallery>\n"), ['A.jpg']));
    }

    public function testEinzelbildExtractedFrom(): void
    {
        $alt = $this->seite("|other versions=[[:File:Gesamt_bild.jpg]] (Gesamtbild)\n");
        $neu = V::einzelbildVerweis($alt, 'Gesamt_bild.jpg');
        $this->assertStringContainsString("|source={{own}}<br>{{Extracted from|Gesamt bild.jpg}}\n", $neu);
        $this->assertStringContainsString("|other versions=\n}}", $neu);
        $this->assertSame($neu, V::einzelbildVerweis($neu, 'Gesamt bild.jpg'));
    }

    public function testEinzelbildFremdeQuelleBleibt(): void
    {
        $alt = $this->seite('') ;
        $alt = str_replace('|source={{own}}', '|source={{Extracted from|Anderes.jpg}}', $alt);
        $this->assertNull(V::einzelbildVerweis($alt, 'Gesamt.jpg'));
    }

    public function testGeaenderteZeilen(): void
    {
        $alt = $this->seite("|other versions=\n");
        $neu = V::gesamtbildVerweise($alt, ['A.jpg']);
        $this->assertSame(['|other versions={{Image extracted|A.jpg}}'], V::geaenderteZeilen($alt, $neu));
    }

    /** Ablauf mit Commons-Attrappe: Übersicht je Seite, auch wenn nichts zu tun ist; Vorschau speichert nichts */
    public function testSynchronisierenUebersicht(): void
    {
        $seiten = [
            'File:G.jpg' => $this->seite("|other versions={{Image extracted|A.jpg}}\n"),
            'File:A.jpg' => str_replace('|source={{own}}', '|source={{own}}<br>{{Extracted from|G.jpg}}', $this->seite('')),
            'File:B.jpg' => $this->seite("|other versions=[[:File:G.jpg]] (Gesamtbild)\n"),
        ];
        $commons = new class ($seiten) extends CommonsUploadService {
            public array $gespeichert = [];
            public function __construct(private array $seiten) { parent::__construct(['api_url' => 'https://commons.example/w/api.php']); }
            public function seiteLesen(string $titel): ?array { return isset($this->seiten[$titel]) ? ['text' => $this->seiten[$titel]] : null; }
            public function bearbeiten(string $titel, string $text, string $zusammenfassung, array $stand): void { $this->gespeichert[] = $titel; }
        };
        $vs = new class ($commons) extends V {
            protected function paareWo(string $bedingung, array $werte): array
            {
                return [['foto_id' => 1, 'gesamt' => 'G.jpg', 'einzel' => 'A.jpg'], ['foto_id' => 1, 'gesamt' => 'G.jpg', 'einzel' => 'B.jpg']];
            }
        };

        $erg = $vs->synchronisieren(1, true);
        $this->assertSame([], $commons->gespeichert, 'Vorschau speichert nichts');
        $this->assertSame(['würde eingetragen', 'schon vorhanden', 'würde eingetragen'], array_column($erg['seiten'], 'status'));
        $this->assertSame(['Gesamtbild', 'Ausschnitt', 'Ausschnitt'], array_column($erg['seiten'], 'rolle'));
        $this->assertSame('https://commons.example/wiki/File:G.jpg', $erg['seiten'][0]['url']);
        $this->assertSame(['G.jpg', 'B.jpg'], array_column($erg['manuell'], 'datei'));

        $erg = $vs->synchronisieren(1);
        $this->assertSame(['File:G.jpg', 'File:B.jpg'], $commons->gespeichert);
        $this->assertSame(['eingetragen', 'schon vorhanden', 'eingetragen'], array_column($erg['seiten'], 'status'));
    }
}
