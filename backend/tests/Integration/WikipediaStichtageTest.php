<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration;

use Stolpersteine\Service\WikipediaStichtage;
use Stolpersteine\Tests\Support\DbTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Letzte eigene Bearbeitung je Stadtteilliste aus den Benutzerbeiträgen (API ersetzt).
 */
final class WikipediaStichtageTest extends DbTestCase
{
    public function testNeuesteBearbeitungJeListeUeberMehrereAbrufe(): void
    {
        $alt = Fabrik::stadtteil(['name' => 'Altstadt', 'wikipedia_stolpersteine' => 'Liste der Stolpersteine in Magdeburg-Altstadt']);
        $bu  = Fabrik::stadtteil(['name' => 'Buckau', 'wikipedia_stolpersteine' => 'Liste der Stolpersteine in Magdeburg-Buckau']);
        Fabrik::stadtteil(['name' => 'Ohne Liste']);
        $aufrufe = [];
        $antworten = [
            ['query' => ['usercontribs' => [
                ['title' => 'Irgendwas', 'timestamp' => '2026-12-16T10:00:00Z'],
                ['title' => 'Liste der Stolpersteine in Magdeburg-Altstadt', 'timestamp' => '2026-12-15T20:00:00Z'],
                ['title' => 'Liste der Stolpersteine in Magdeburg-Altstadt', 'timestamp' => '2026-12-01T09:00:00Z'],
            ]], 'continue' => ['uccontinue' => 'X', 'continue' => '-||']],
            ['query' => ['usercontribs' => [
                ['title' => 'Liste der Stolpersteine in Magdeburg-Buckau', 'timestamp' => '2026-11-02T08:30:00Z'],
            ]]],
        ];
        $api = function (array $p) use (&$aufrufe, &$antworten): ?array {
            $aufrufe[] = $p;
            return array_shift($antworten);
        };

        $d = (new WikipediaStichtage($api, 'Testkonto'))->ermitteln(true);
        $this->assertNull($d['fehler']);
        $zuletzt = array_column($d['stadtteile'], 'zuletzt', 'stadtteil_id');
        $this->assertSame(['2026-12-15 20:00:00', '2026-11-02 08:30:00'], [$zuletzt[$alt], $zuletzt[$bu]]);
        $this->assertCount(2, $d['stadtteile'], 'nur Stadtteile mit Liste');
        $this->assertSame('Testkonto', $aufrufe[0]['ucuser']);
        $this->assertSame('X', $aufrufe[1]['uccontinue'], 'Fortsetzung');
    }

    public function testWikipediaNichtErreichbar(): void
    {
        Fabrik::stadtteil(['name' => 'Altstadt', 'wikipedia_stolpersteine' => 'Liste A']);
        $d = (new WikipediaStichtage(fn(array $p): ?array => null, 'Testkonto'))->ermitteln(true);
        $this->assertSame('Wikipedia nicht erreichbar.', $d['fehler']);
        $this->assertNull($d['stadtteile'][0]['zuletzt']);
    }
}
