<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Service\WikidataAbgleichService as W;
use Stolpersteine\Service\WikidataClient;

/**
 * Wikidata-Abgleich: Normalisierung, Feld-Templates, QuickStatements-Formate und der Client (ohne Netz).
 */
final class WikidataTest extends TestCase
{
    public function testNormalisierung(): void
    {
        $this->assertSame('Q123', W::qid(' q123 '));
        $this->assertSame('', W::qid('P31'));
        $this->assertSame('', W::qid(null));

        // Inschrift: Umbrüche, doppelte Leerzeichen, typografische Zeichen, Groß/klein
        $this->assertSame(
            W::inschrift("HIER WOHNTE\nMOSES BAER\n´SCHUTZHAFT´  1938"),
            W::inschrift("Hier wohnte Moses Baer 'Schutzhaft' 1938")
        );
        $this->assertNotSame(W::inschrift('Jg. 1885'), W::inschrift('Jg. 1895'));

        $this->assertSame('Stolperstein Max Cohn.jpg', W::commons('File:stolperstein_Max_Cohn.jpg'));
        $this->assertSame('Stolperstein Max Cohn.jpg', W::commons('https://commons.wikimedia.org/wiki/File:Stolperstein_Max_Cohn.jpg'));
        $this->assertSame(W::url('https://de.wikipedia.org/wiki/Liste_der_Stolpersteine_in_Magdeburg-Br%C3%BCckfeld'),
            W::url('http://de.wikipedia.org/wiki/Liste der Stolpersteine in Magdeburg-Brückfeld'));
        // Stadt-PDFs: zwei Schreibweisen derselben Datei
        $this->assertSame(W::url('https://www.magdeburg.de/PDF/Wei%C3%9Fler_Friedrich.PDF?ObjSvrID=698&ObjID=25141&ObjLa=1&Ext=PDF'),
            W::url('https://www.magdeburg.de/loadDocument.phtml?FID=698.25141.1&Ext=PDF'));
        $this->assertNotSame(W::url('https://www.magdeburg.de/PDF/X.PDF?ObjSvrID=698&ObjID=25141&ObjLa=1&Ext=PDF'),
            W::url('https://www.magdeburg.de/PDF/X.PDF?ObjSvrID=698&ObjID=26491&ObjLa=1&Ext=PDF'));
    }

    public function testAdresseEnthalten(): void
    {
        $this->assertTrue(W::adresseEnthalten('Breiter Weg 115 a, Vorderseite', 'Breiter Weg 115a'));
        $this->assertTrue(W::adresseEnthalten('Leipziger Str. 67, 39112 Magdeburg', 'Leipziger Straße 67'));
        $this->assertTrue(W::adresseEnthalten('Große Diesdorfer Straße 6 / gegenüber Große Diesdorfer Straße 248', 'Große Diesdorfer Straße 6'));
        $this->assertTrue(W::adresseEnthalten('Gustav-Adolf-Strasse 22', 'Gustav - Adolf - Straße 22'));
        $this->assertTrue(W::adresseEnthalten('Pfeifferstraße 3–7, Haltestelle', 'Pfeifferstraße 3-7'));
        $this->assertFalse(W::adresseEnthalten('Breiter Weg 115', 'Breiter Weg 11'), 'andere Hausnummer');
        $this->assertFalse(W::adresseEnthalten('Breiter Weg 115a', 'Breiter Weg 115'), 'Zusatzbuchstabe fehlt im Soll');
        $this->assertFalse(W::adresseEnthalten('Hellestraße, gegenüber Nr. 16', 'Hellestraße 16'));
        $this->assertFalse(W::adresseEnthalten('Am Breiter Weg 5', ''));
    }

    public function testSollWerte(): void
    {
        $this->assertSame(['lat' => 52.13, 'lon' => 11.6], W::normSoll('koordinate', '52.13/11.6'));
        $this->assertNull(W::normSoll('koordinate', '/'));
        $this->assertNull(W::normSoll('item', 'Stolperstein'));
        $this->assertSame('1942-11', W::normSoll('datum', '1942-11'));
        $this->assertNull(W::normSoll('datum', '25.11.1942'));
        $this->assertNull(W::normSoll('string', '   '));
    }

    public function testQuickStatementsFormate(): void
    {
        $this->assertSame('+2022-09-26T00:00:00Z/11', W::qsDatum('2022-09-26'));
        $this->assertSame('+1942-11-00T00:00:00Z/10', W::qsDatum('1942-11'));
        $this->assertSame('+1942-00-00T00:00:00Z/9', W::qsDatum('1942'));
        $this->assertSame('de:"Hier wohnte "Max""', W::qsSoll('monotext', 'de', 'Hier wohnte "Max"'));
        $this->assertSame('"Ruth Miriam ("Jackie") Lerner.jpg"', W::qsSoll('commons', '', 'Ruth Miriam ("Jackie") Lerner.jpg'), 'Dateiname unverändert');
        $this->assertSame('@52.1117244/11.5982734', W::qsSoll('koordinate', '', ['lat' => 52.1117244, 'lon' => 11.5982734]));
        // Entfernen: Wert so, wie die API ihn liefert
        $this->assertSame('@52.1117244/11.5982734', W::qsIst(['t' => 'coord', 'lat' => 52.1117244, 'lon' => 11.5982734]));
        $this->assertSame('+2023-06-08T00:00:00Z/11', W::qsIst(['t' => 'time', 'v' => '+2023-06-08T00:00:00Z', 'p' => 11]));
        $this->assertSame('de:"Text"', W::qsIst(['t' => 'mono', 'v' => 'Text', 'l' => 'de']));
        $this->assertSame('"9676801538"', W::qsIst(['t' => 'text', 'v' => '9676801538']));
    }

    public function testDatumAusZeit(): void
    {
        $this->assertSame('1942-11-25', W::datumAusZeit('+1942-11-25T00:00:00Z', 11, 11));
        $this->assertSame('1942-11', W::datumAusZeit('+1942-11-25T00:00:00Z', 11, 10));
        $this->assertSame('1940', W::datumAusZeit('+1940-00-00T00:00:00Z', 8, 11), 'Jahrzehnt → Jahr');
    }

    public function testHaversine(): void
    {
        $this->assertEqualsWithDelta(111195, W::haversine(52.0, 11.0, 53.0, 11.0), 50);
        $this->assertSame(0.0, W::haversine(52.1, 11.6, 52.1, 11.6));
    }

    public function testFeldPruefung(): void
    {
        $gut = [['schluessel' => 'P625', 'feld' => 'P625', 'typ' => 'koordinate', 'wert' => '[[STEIN.LAT]]/[[STEIN.LON]]', 'toleranz_m' => 5]];
        $this->assertSame([], W::pruefeFelder($gut));
        $this->assertSame([], W::pruefeFelder([['feld' => 'Ade', 'typ' => 'alias', 'wert' => 'x', 'modus' => 'enthaelt']]));
        $this->assertNotEmpty(W::pruefeFelder([['feld' => 'Lde', 'typ' => 'alias', 'wert' => 'x']]));
        $this->assertSame([], W::pruefeFelder([['feld' => 'P571', 'typ' => 'string', 'modus' => 'entfernen']]), 'entfernen braucht keinen Wert');

        $this->assertNotEmpty(W::pruefeFelder(['P625' => 'x']), 'keine Liste');
        $fehler = W::pruefeFelder([
            ['feld' => 'P1684', 'typ' => 'monotext', 'wert' => 'x'],                             // Sprache fehlt
            ['feld' => 'P1684', 'typ' => 'item', 'wert' => 'x'],                                 // Schlüssel doppelt
            ['feld' => 'Lde', 'typ' => 'item', 'wert' => 'x'],                                   // Typ passt nicht
            ['feld' => 'P18', 'typ' => 'commons', 'wert' => 'x', 'uebernahme' => 'STEIN.STATUS'], // nicht erlaubt
            ['feld' => 'P973', 'typ' => 'url', 'wert' => 'x', 'modus' => 'menge'],               // Menge ohne Angabe
            ['feld' => 'P793', 'typ' => 'item', 'wert' => 'Q1', 'qualifikatoren' => [['feld' => 'X', 'typ' => 'datum']]],
            ['feld' => 'P31', 'typ' => 'item'],                                                   // Wert fehlt
            ['feld' => 'P6375', 'typ' => 'monotext', 'sprache' => 'de', 'wert' => 'x', 'vergleich' => 'ungefaehr'],
        ]);
        $this->assertCount(8, $fehler, implode("\n", $fehler));
    }

    public function testKompakt(): void
    {
        $e = WikidataClient::kompakt([
            'id' => 'Q1',
            'labels' => ['de' => ['language' => 'de', 'value' => 'Stolperstein für X']],
            'aliases' => ['de' => [['language' => 'de', 'value' => 'A1'], ['language' => 'de', 'value' => 'A2']]],
            'sitelinks' => ['dewiki' => ['title' => 'Liste X']],
            'claims' => [
                'P625' => [['rank' => 'normal', 'mainsnak' => ['snaktype' => 'value', 'datavalue' => ['type' => 'globecoordinate',
                    'value' => ['latitude' => 52.1, 'longitude' => 11.6, 'precision' => 1e-6]]]]],
                'P18'  => [['rank' => 'deprecated', 'mainsnak' => ['snaktype' => 'value', 'datavalue' => ['type' => 'string', 'value' => 'alt.jpg']]]],
                'P547' => [['rank' => 'normal', 'mainsnak' => ['snaktype' => 'somevalue']]],
                'P793' => [['rank' => 'normal',
                    'mainsnak' => ['snaktype' => 'value', 'datavalue' => ['type' => 'wikibase-entityid', 'value' => ['id' => 'Q3010369']]],
                    'qualifiers' => ['P585' => [['snaktype' => 'value', 'datavalue' => ['type' => 'time',
                        'value' => ['time' => '+2022-09-26T00:00:00Z', 'precision' => 11]]]]]]],
            ],
        ]);
        $this->assertSame('Liste X', $e['dewiki']);
        $this->assertSame(['de' => 'Stolperstein für X'], $e['labels']);
        $this->assertSame(['de' => ['A1', 'A2']], $e['aliase']);
        $this->assertSame([['t' => 'coord', 'lat' => 52.1, 'lon' => 11.6]], $e['aussagen']['P625']);
        $this->assertArrayNotHasKey('P18', $e['aussagen'], 'deprecated fällt weg');
        $this->assertArrayNotHasKey('P547', $e['aussagen'], 'somevalue fällt weg');
        $this->assertSame(['t' => 'item', 'v' => 'Q3010369', 'q' => ['P585' => [['t' => 'time', 'v' => '+2022-09-26T00:00:00Z', 'p' => 11]]]],
            $e['aussagen']['P793'][0]);
    }

    public function testClientBloeckeRedirectsGeloeschteUndDrosselung(): void
    {
        $client = new class extends WikidataClient {
            public array $urls = [];
            public int $gedrosselt = 1;
            protected function httpGet(string $url, array $header, int $timeout): array
            {
                $this->urls[] = $url;
                if ($this->gedrosselt-- > 0) {
                    return ['status' => 429, 'body' => '', 'retry_after' => 1];
                }
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $ids = explode('|', $q['ids']);
                if (in_array('Q999', $ids, true)) {
                    return ['status' => 200, 'retry_after' => 0,
                        'body' => json_encode(['error' => ['code' => 'no-such-entity', 'id' => 'Q999']])];
                }
                $ents = [];
                foreach ($ids as $id) {
                    $ents[$id] = $id === 'Q3'
                        ? ['id' => 'Q4', 'redirects' => ['from' => 'Q3', 'to' => 'Q4'], 'claims' => []]
                        : ['id' => $id, 'claims' => []];
                }
                return ['status' => 200, 'retry_after' => 0, 'body' => json_encode(['entities' => $ents])];
            }
            protected function warten(int $sekunden): void {}
        };

        $ids = array_map(fn($i) => 'Q' . $i, range(10, 69));   // 60 IDs → zwei Blöcke
        $r = $client->entities(array_merge(['Q3', 'Q999', 'P31'], $ids));
        $this->assertSame(['Q999'], $r['fehlend']);
        $this->assertSame(['Q3' => 'Q4'], $r['redirects']);
        $this->assertArrayHasKey('Q4', $r['entities']);
        $this->assertCount(61, $r['entities']);
        $this->assertCount(4, $client->urls, '1× gedrosselt, Block 1 mit Q999, Block 1 ohne, Block 2');
    }

    private function clientMitVerbindungsfehlern(int $fehler): WikidataClient
    {
        return new class ($fehler) extends WikidataClient {
            public int $aufrufe = 0;
            public array $gewartet = [];
            public function __construct(private int $fehler) {}
            protected function httpGet(string $url, array $header, int $timeout): array
            {
                $this->aufrufe++;
                if ($this->fehler-- > 0) {
                    return ['status' => 0, 'body' => '', 'retry_after' => 0, 'fehler' => 'curl 28: Operation timed out'];
                }
                return ['status' => 200, 'retry_after' => 0,
                    'body' => json_encode(['results' => ['bindings' => [['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q1']]]]])];
            }
            protected function warten(int $sekunden): void { $this->gewartet[] = $sekunden; }
        };
    }

    public function testClientVerbindungsfehlerEinmalWiederholt(): void
    {
        $client = $this->clientMitVerbindungsfehlern(1);
        $this->assertSame(['Q1'], $client->sparqlQids('SELECT ?item {}'));
        $this->assertSame(2, $client->aufrufe);
        $this->assertSame([5], $client->gewartet);
    }

    public function testClientVerbindungsfehlerZweimalBrichtAb(): void
    {
        $client = $this->clientMitVerbindungsfehlern(2);
        try {
            $client->sparqlQids('SELECT ?item {}');
            $this->fail('Ausnahme erwartet');
        } catch (\RuntimeException $e) {
            $this->assertSame('Wikidata nicht erreichbar (HTTP 0).', $e->getMessage());
        }
        $this->assertSame(2, $client->aufrufe, 'nur ein neuer Versuch, kein minutenlanges Warten');
    }

    public function testNeuesteObjekteBlaettertBisSeit(): void
    {
        $client = new class extends WikidataClient {
            public array $urls = [];
            protected function httpGet(string $url, array $header, int $timeout): array
            {
                $this->urls[] = $url;
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $seite = $q['sroffset'] === '0'
                    ? ['search' => [['title' => 'Q3', 'timestamp' => '2026-12-21T11:00:00Z'], ['title' => 'Q2', 'timestamp' => '2026-12-20T11:00:00Z']], 'weiter' => 2]
                    : ['search' => [['title' => 'Q1', 'timestamp' => '2026-12-01T11:00:00Z'], ['title' => 'Lexeme:L1', 'timestamp' => '2026-12-21T11:00:00Z']], 'weiter' => 4];
                return ['status' => 200, 'retry_after' => 0,
                    'body' => json_encode(['continue' => ['sroffset' => $seite['weiter']], 'query' => ['search' => $seite['search']]])];
            }
        };
        $qids = $client->neuesteObjekte('haswbstatement:P31=Q26703203', strtotime('2026-12-10T00:00:00Z'));
        $this->assertSame(['Q3', 'Q2'], $qids, 'Q1 zu alt, Lexem kein Objekt');
        $this->assertCount(2, $client->urls, 'nach der Seite mit einem älteren Treffer wird nicht weitergeblättert');
        parse_str((string) parse_url($client->urls[0], PHP_URL_QUERY), $q);
        $this->assertSame('create_timestamp_desc', $q['srsort']);
    }
}
