<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stolpersteine\Service\Wikitext;

final class WikitextTest extends TestCase
{
    public function testWikipediaWandeltZeilenumbruecheInBr(): void
    {
        $this->assertSame('Ecke [[Breiter Weg]]<br />Hof', Wikitext::wikipedia("  Ecke [[Breiter Weg]] \r\n  Hof \n"));
        $this->assertSame('', Wikitext::wikipedia(null));
    }

    public function testKlartextNimmtLinktextUndVerbindetZeilen(): void
    {
        $this->assertSame(
            'vor dem Haus Breiter Weg – Hof – links',
            Wikitext::klartext("vor dem Haus [[Breiter Weg (Magdeburg)|Breiter Weg]]\nHof<br />links")
        );
        $this->assertSame('fett und kursiv', Wikitext::klartext("'''fett''' und ''kursiv''"));
        $this->assertSame('a b', Wikitext::klartext('a&nbsp;b'));
    }

    public function testHtmlMaskiertUndVerlinkt(): void
    {
        $html = Wikitext::html("<b>x</b> [[Knochenhauerufer]]\n[[Alter Markt (Magdeburg)#Geschichte|Markt]]\n");
        $this->assertSame(
            '&lt;b&gt;x&lt;/b&gt; <a href="https://de.wikipedia.org/wiki/Knochenhauerufer" target="_blank" rel="noopener">Knochenhauerufer</a>'
            . '<br><a href="https://de.wikipedia.org/wiki/Alter_Markt_%28Magdeburg%29#Geschichte" target="_blank" rel="noopener">Markt</a>',
            $html
        );
    }

    public function testHtmlOhneFuehrendeUndAbschliessendeUmbrueche(): void
    {
        $this->assertSame('a<br>b', Wikitext::html("\n\na\nb\n<br />"));
    }

    public function testLinks(): void
    {
        $this->assertSame(
            [['ziel' => 'A', 'text' => 'A'], ['ziel' => 'B (Magdeburg)', 'text' => 'B']],
            Wikitext::links('x [[A]] y [[B (Magdeburg)|B]]')
        );
        $this->assertSame([], Wikitext::links(null));
    }

    public function testHatMarkup(): void
    {
        $this->assertTrue(Wikitext::hatMarkup('[[A]]'));
        $this->assertTrue(Wikitext::hatMarkup("a\nb"));
        $this->assertFalse(Wikitext::hatMarkup('nur Text'));
    }

    public static function syntaxFaelle(): array
    {
        return [
            'sauber'          => ["Hof\n[[Breiter Weg]]", []],
            'br'              => ['a<br />b', ['br']],
            'html'            => ['<span>x</span>', ['html']],
            'vorlage'         => ['{{Coordinate}}', ['vorlage']],
            'extern'          => ['[https://example.org Text]', ['extern']],
            'klammer offen'   => ['[[Breiter Weg', ['klammer']],
            'klammer umbruch' => ["[[Breiter\nWeg]]", ['klammer']],
            'leer'            => ['[[ ]]', ['leer']],
            'leerer Text'     => ['[[Ziel| ]]', ['leer']],
            'namensraum'      => ['[[Kategorie:Magdeburg]]', ['namensraum']],
            'datei'           => ['[[:Datei:X.jpg]]', ['namensraum']],
            'anker'           => ['[[#A]]', ['anker']],
        ];
    }

    #[DataProvider('syntaxFaelle')]
    public function testSyntaxProbleme(string $text, array $codes): void
    {
        $this->assertSame($codes, array_column(Wikitext::syntaxProbleme($text), 'code'));
    }

    public function testLemmaProbleme(): void
    {
        $this->assertSame([], Wikitext::lemmaProbleme('Breiter Weg (Magdeburg)'));
        $this->assertSame([], Wikitext::lemmaProbleme(''));
        $this->assertSame('lemma', Wikitext::lemmaProbleme('[[Breiter Weg]]')[0]['code']);
        $this->assertSame('lemma', Wikitext::lemmaProbleme('https://de.wikipedia.org/wiki/X')[0]['code']);
    }

    public function testNamensraum(): void
    {
        $this->assertSame('Kategorie', Wikitext::namensraum('Kategorie:X'));
        $this->assertSame('file', Wikitext::namensraum(':file:X.jpg'));
        $this->assertNull(Wikitext::namensraum('Magdeburg: Altstadt'));
        $this->assertNull(Wikitext::namensraum('Breiter Weg'));
    }
}
