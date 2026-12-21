<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration\Wikidata;

use Stolpersteine\Service\WikidataAbgleichService;
use Stolpersteine\Service\WikidataClient;
use Stolpersteine\Tests\Support\DbTestCase;
use Stolpersteine\Tests\Support\GoldenMaster;
use Stolpersteine\Tests\Support\WikidataBeispiel;

/**
 * Wikidata-Abgleich gegen einen festen, zwischengespeicherten Wikidata-Stand (ohne Netz).
 */
final class WikidataAbgleichTest extends DbTestCase
{
    use GoldenMaster;

    private string $datei;
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        ['ids' => $this->ids, 'stand' => $stand] = WikidataBeispiel::anlegen();
        $this->datei = sys_get_temp_dir() . '/wd-stand-' . getmypid() . '.json';
        file_put_contents($this->datei, json_encode($stand));
    }

    protected function tearDown(): void
    {
        @unlink($this->datei);
        parent::tearDown();
    }

    private function abgleich(): array
    {
        $client = new class extends WikidataClient {
            protected function httpGet(string $url, array $header, int $timeout): array
            {
                throw new \LogicException('Kein Netz im Test: ' . $url);
            }
        };
        return (new WikidataAbgleichService(null, $client, $this->datei))->abgleich(false);
    }

    private function stein(array $r, string $k): array
    {
        foreach ($r['steine'] as $s) {
            if ($s['id'] === $this->ids[$k]) {
                return $s;
            }
        }
        $this->fail("Stein $k fehlt");
    }

    private function feld(array $stein, string $s): array
    {
        foreach ($stein['felder'] as $f) {
            if ($f['s'] === $s) {
                return $f;
            }
        }
        $this->fail("Feld $s fehlt");
    }

    public function testGoldenMaster(): void
    {
        $r = $this->abgleich();
        // Laufabhängige Werte (IDs, Zeitstempel) durch Schlüssel bzw. # ersetzen
        $namen = array_flip(array_filter($this->ids, fn($k) => !str_starts_with($k, 'p_'), ARRAY_FILTER_USE_KEY));
        $json = self::json($r);
        $json = preg_replace('/"am": "[^"]*"/', '"am": "#"', $json);
        $json = preg_replace('/("akzeptiert": \{\s*"id": )\d+/', '$1"#"', $json);
        foreach ($namen as $id => $k) {
            $json = preg_replace('/"(id|stein_id)": ' . $id . '\b/', '"$1": "' . $k . '"', $json);
            $json = str_replace(['bei Stein ' . $id . ' ', '"steine": [' . "\n" . '                        ' . $id], ['bei Stein ' . $k . ' ', '"steine": [' . "\n" . '                        "' . $k . '"'], $json);
        }
        $json = preg_replace('/"(id|person_id|verlegeort_id|stadtteil_id)": \d+/', '"$1": "#"', $json);
        $this->assertGolden('wikidata_abgleich.json', $json);
    }

    public function testZusammenfassung(): void
    {
        $z = $this->abgleich()['zusammenfassung'];
        $this->assertSame(2, $z['ok'], '„ok“ und „akzeptiert“');
        $this->assertSame(1, $z['unterschiede'], 'nur „diff“');
        $this->assertSame(3, $z['probleme'], 'Redirect + zweimal doppelt');
        $this->assertSame(4, $z['fehlt']);
        $this->assertSame(1, $z['fehlt_sicher']);
        $this->assertSame(2, $z['anlegbar'], '„neu“ und Schwelle, nicht der Entwurf');
        $this->assertSame(1, $z['nur_wikidata']);
        $this->assertSame(1, $z['akzeptiert']);
    }

    public function testFeldvergleich(): void
    {
        $r = $this->abgleich();
        $ok = $this->stein($r, 'ok');
        $this->assertSame('ok', $ok['kategorie']);
        $this->assertSame([], array_values(array_filter($ok['felder'], fn($f) => !in_array($f['status'], ['gleich', 'leer'], true))));

        $d = $this->stein($r, 'diff');
        $p625 = $this->feld($d, 'P625');
        $this->assertSame('abweichend', $p625['status']);
        $this->assertGreaterThan(400, $p625['abstand_m']);
        $this->assertSame(['-Q101|P625|@52.1355/11.631', 'Q101|P625|@52.131/11.631'], $p625['qs']);

        $this->assertSame(['Q101|Lde|"Stolperstein für Rosa Blum"'], $this->feld($d, 'Lde')['qs']);
        // Stadtteilliste: alte Liste (Buckau) raus, Altstadt rein; das Projekt bleibt
        $this->assertSame(['-Q101|P361|' . WikidataBeispiel::LISTE_BUCKAU, 'Q101|P361|' . WikidataBeispiel::LISTE_ALTSTADT],
            $this->feld($d, 'P361_liste')['qs']);
        $this->assertSame('gleich', $this->feld($d, 'P361_projekt')['status']);
        // Wikipedia-URL fehlt, Biografie-PDF bleibt unberührt
        $this->assertSame(['Q101|P973|"https://de.wikipedia.org/wiki/Liste_der_Stolpersteine_in_Magdeburg-Altstadt"'],
            $this->feld($d, 'P973_liste')['qs']);
        // Biografie der Stadt fehlt: ergänzen (mit Sprache), fremdes PDF bleibt stehen
        $this->assertSame(['Q101|P973|"https://www.magdeburg.de/PDF/Blum_Rosa.PDF?ObjSvrID=698&ObjID=25141&ObjLa=1&Ext=PDF"|P407|Q188'],
            $this->feld($d, 'P973_biografie')['qs']);
        // „ok“: dieselbe Datei als loadDocument.phtml?FID=37.41474.1 gilt als vorhanden
        $this->assertSame('gleich', $this->feld($ok, 'P973_biografie')['status']);
        // Bild: „prüfen“ – beide Richtungen; Unterstriche gelten als Leerzeichen
        $p18 = $this->feld($d, 'P18');
        $this->assertSame('abweichend', $p18['status']);
        $this->assertSame(['ziel' => 'STEIN.WIKIMEDIA_COMMONS', 'wert' => 'Rosa Blum Wikidata.jpg'], $p18['uebernahme']);
        // OSM-Knoten und Verlegedatum nur in Wikidata → Übernahme in die DB
        $this->assertSame(['ziel' => 'STEIN.OSM_ID', 'wert' => '333'], $this->feld($d, 'P11693')['uebernahme']);
        $p793 = $this->feld($d, 'P793');
        $this->assertSame('nur_wd', $p793['status']);
        $this->assertSame(['ziel' => 'STEIN.VERLEGEDATUM', 'wert' => '2019-05-02'], $p793['uebernahme']);
    }

    public function testAkzeptiertNurBeiGleichenWerten(): void
    {
        $a = $this->stein($this->abgleich(), 'akzeptiert');
        $this->assertSame('akzeptiert', $this->feld($a, 'P18')['status']);
        $this->assertSame('ok', $a['kategorie']);

        $this->pdo->exec("UPDATE stolpersteine SET wikimedia_commons = 'Abel neu.jpg' WHERE id = " . $this->ids['akzeptiert']);
        $f = $this->feld($this->stein($this->abgleich(), 'akzeptiert'), 'P18');
        $this->assertSame('abweichend', $f['status'], 'DB-Wert geändert → wieder gemeldet');
        $this->assertArrayHasKey('akzeptanz_veraltet', $f);
    }

    public function testQidProblemeUndKandidaten(): void
    {
        $r = $this->abgleich();
        $red = $this->stein($r, 'redirect');
        $this->assertSame('redirect', $red['probleme'][0]['art']);
        $this->assertSame('Q104', $red['probleme'][0]['ziel']);
        $this->assertSame('doppelt', $this->stein($r, 'doppelt_b')['probleme'][0]['art'], 'q105 mit Leerzeichen = Q105');

        $k = $this->stein($r, 'kandidat');
        $this->assertSame('sicher', $k['fehlt_art']);
        $this->assertSame('Q200', $k['kandidaten'][0]['qid']);
        $this->assertSame(['osm', 'name', 'inschrift'], $k['kandidaten'][0]['merkmale']);

        $neu = $this->stein($r, 'neu');
        $this->assertSame('ohne', $neu['fehlt_art']);
        $this->assertSame('CREATE', $neu['anlage_qs'][0]);
        $this->assertContains('LAST|P793|Q3010369|P585|+2026-10-20T00:00:00Z/11', $neu['anlage_qs']);
        $this->assertContains('LAST|P361|' . WikidataBeispiel::LISTE_ALTSTADT, $neu['anlage_qs']);
        $this->assertContains('LAST|P973|"https://www.magdeburg.de/PDF/Brandt_Paul.PDF?ObjSvrID=698&ObjID=30000&ObjLa=1&Ext=PDF"|P407|Q188', $neu['anlage_qs']);
        $this->assertNull($this->stein($r, 'entwurf')['anlage_qs'], 'nicht freigegeben → keine Anlage');
        $this->assertContains('LAST|P31|Q43638585', $this->stein($r, 'schwelle')['anlage_qs']);

        $this->assertSame(['Q900'], array_column($r['nur_wikidata'], 'qid'));
        $this->assertSame(['Max Cohn'], array_column($r['personen'], 'label'));
        $this->assertCount(1, $r['hinweise'], 'Listenobjekt Buckau verlinkt eine andere Seite');
    }

    public function testKandidatAblehnen(): void
    {
        $this->pdo->prepare("INSERT INTO wikidata_akzeptiert (stolperstein_id, qid, feld, erstellt_von) VALUES (?, 'Q200', '_kandidat', 'test')")
            ->execute([$this->ids['kandidat']]);
        $k = $this->stein($this->abgleich(), 'kandidat');
        $this->assertSame([], $k['kandidaten']);
        $this->assertSame('ohne', $k['fehlt_art']);
    }

    /**
     * Client ohne Netz: liefert Objekte aus $stand, Labels als „Name von Q…“; SPARQL wahlweise mit Fehler.
     * Die Stadt Q1733 hat Koordinaten; die Wikidata-Suche liefert $suchtreffer (Objekte dazu in $stand).
     */
    private function ladeClient(array $stand, bool $sparqlFehler = false, array $suchtreffer = []): WikidataClient
    {
        return new class ($stand, $sparqlFehler, $suchtreffer) extends WikidataClient {
            public array $labelAnfragen = [];
            public array $suchen = [];
            public function __construct(private array $stand, private bool $sparqlFehler, private array $suchtreffer) {}
            public function neuesteObjekte(string $suche, int $seit, int $maxSeiten = 5): array
            {
                $this->suchen[] = ['suche' => $suche, 'seit' => $seit];
                return $this->suchtreffer;
            }
            public function sparqlQids(string $abfrage): array
            {
                if ($this->sparqlFehler) {
                    throw new \RuntimeException('Wikidata nicht erreichbar (HTTP 0).');
                }
                return $this->stand['abfrage'];
            }
            public function entities(array $ids, string $props = 'labels|descriptions|claims|sitelinks'): array
            {
                if ($props === 'claims' && $ids === ['Q1733']) {
                    return ['entities' => ['Q1733' => ['id' => 'Q1733', 'aussagen' => ['P625' => [['t' => 'coord', 'lat' => 52.131667, 'lon' => 11.639167]]]]],
                        'redirects' => [], 'fehlend' => []];
                }
                if ($props === 'labels') {
                    $this->labelAnfragen = array_merge($this->labelAnfragen, $ids);
                    $e = [];
                    foreach ($ids as $q) {
                        $e[$q] = ['id' => $q, 'labels' => ['de' => 'Name von ' . $q], 'aussagen' => []];
                    }
                    return ['entities' => $e, 'redirects' => [], 'fehlend' => []];
                }
                return [
                    'entities'  => array_intersect_key($this->stand['entities'], array_flip($ids)),
                    'redirects' => array_intersect_key($this->stand['redirects'], array_flip($ids)),
                    'fehlend'   => array_values(array_intersect($this->stand['fehlend'], $ids)),
                ];
            }
        };
    }

    private function gespeicherterStand(): array
    {
        return json_decode((string) file_get_contents($this->datei), true);
    }

    public function testNeuLadenHoltLabelsDerVerweiseNach(): void
    {
        $client = $this->ladeClient($this->gespeicherterStand());
        $r = (new WikidataAbgleichService(null, $client, $this->datei))->abgleich(true);

        // Verweise ohne eigenes Objekt (Straße, Stadtteil, Klassen) werden nur mit Label geholt …
        $this->assertContains('Q15108008', $client->labelAnfragen);
        $this->assertContains('Q26703203', $client->labelAnfragen);
        $this->assertNotContains('Q500', $client->labelAnfragen, 'Person ist schon vollständig geladen');
        $gespeichert = json_decode((string) file_get_contents($this->datei), true);
        $this->assertSame('Name von Q15108008', $gespeichert['labels']['Q15108008']);
        // … die DB-Namen gehen in der Anzeige aber vor
        $this->assertSame('Breiter Weg', $r['bezeichnungen']['Q15108008']);
        $this->assertSame('Name von Q26703203', $r['bezeichnungen']['Q26703203']);
    }

    public function testNeuLadenUebernimmtJungeLabelsDesLetztenStands(): void
    {
        $stand = $this->gespeicherterStand();
        $stand['labels']    = ['Q15108008' => 'Alter Name', 'Q999999' => 'nicht mehr verwiesen'];
        $stand['labels_am'] = date('c', time() - 5 * 86400);
        file_put_contents($this->datei, json_encode($stand));

        $client = $this->ladeClient($stand);
        (new WikidataAbgleichService(null, $client, $this->datei))->abgleich(true);

        $this->assertNotContains('Q15108008', $client->labelAnfragen, 'Label aus dem letzten Stand');
        $this->assertContains('Q26703203', $client->labelAnfragen, 'neuer Verweis wird nachgeladen');
        $neu = $this->gespeicherterStand();
        $this->assertSame('Alter Name', $neu['labels']['Q15108008']);
        $this->assertSame('Name von Q26703203', $neu['labels']['Q26703203']);
        $this->assertArrayNotHasKey('Q999999', $neu['labels'], 'nicht mehr verwiesene Labels fallen weg');
        $this->assertSame($stand['labels_am'], $neu['labels_am'], 'Alter der übernommenen Labels bleibt');
    }

    public function testNeuLadenErneuertAlteLabels(): void
    {
        $stand = $this->gespeicherterStand();
        $stand['labels']    = ['Q15108008' => 'Alter Name'];
        $stand['labels_am'] = date('c', time() - 40 * 86400);
        file_put_contents($this->datei, json_encode($stand));

        $client = $this->ladeClient($stand);
        (new WikidataAbgleichService(null, $client, $this->datei))->abgleich(true);

        $this->assertContains('Q15108008', $client->labelAnfragen);
        $neu = $this->gespeicherterStand();
        $this->assertSame('Name von Q15108008', $neu['labels']['Q15108008']);
        $this->assertGreaterThan(time() - 60, strtotime($neu['labels_am']));
    }

    public function testSparqlFehlerNutztTrefferlisteDesLetztenStands(): void
    {
        $stand = $this->gespeicherterStand();
        $r = (new WikidataAbgleichService(null, $this->ladeClient($stand, true), $this->datei))->abgleich(true);

        $this->assertStringContainsString('SPARQL-Abfrage bei Wikidata ist fehlgeschlagen (Wikidata nicht erreichbar (HTTP 0).)', $r['hinweise'][0]);
        $this->assertStringContainsString('17.12.2026', $r['hinweise'][0]);
        $neu = $this->gespeicherterStand();
        $this->assertSame($stand['abfrage'], $neu['abfrage']);
        $this->assertSame($stand['geladen_am'], $neu['abfrage_am'], 'Alter der Trefferliste bleibt erhalten');
        $this->assertGreaterThan(time() - 60, strtotime($neu['geladen_am']), 'Objekte sind trotzdem frisch');

        // Hinweis bleibt am gespeicherten Stand, bis erfolgreich neu geladen wird
        $this->assertSame($r['hinweise'][0], $this->abgleich()['hinweise'][0]);
        $r = (new WikidataAbgleichService(null, $this->ladeClient($stand), $this->datei))->abgleich(true);
        $this->assertSame([], array_filter($r['hinweise'], fn($h) => str_contains($h, 'SPARQL')));
    }

    public function testSparqlFehlerOhneLetztenStandBrichtAb(): void
    {
        $stand = $this->gespeicherterStand();
        unlink($this->datei);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Wikidata nicht erreichbar (HTTP 0).');
        (new WikidataAbgleichService(null, $this->ladeClient($stand, true), $this->datei))->abgleich(true);
    }

    public function testSucheErgaenztNeueObjekteDieSparqlNochNichtKennt(): void
    {
        $stand = $this->gespeicherterStand();
        $stein = fn(string $q, array $aussagen) => ['id' => $q, 'labels' => ['de' => 'Stolperstein ' . $q], 'beschreibungen' => [],
            'aliase' => [], 'dewiki' => null, 'aussagen' => ['P31' => [['t' => 'item', 'v' => 'Q26703203']]] + $aussagen];
        $item  = fn(string $q) => [['t' => 'item', 'v' => $q]];
        $stand['entities']['Q7001'] = $stein('Q7001', ['P131' => $item('Q445520')]);   // Ort wie ein bekannter Treffer
        $stand['entities']['Q7002'] = $stein('Q7002', ['P131' => $item('Q1733')]);     // direkt die Stadt
        $stand['entities']['Q7003'] = $stein('Q7003', []);                             // ohne P131 im Umkreis
        $stand['entities']['Q7004'] = $stein('Q7004', ['P131' => $item('Q14937')]);    // Nachbarort im Umkreis
        $alteAbfrage = $stand['abfrage'];

        $client = $this->ladeClient($stand, false, ['Q7001', 'Q7002', 'Q7003', 'Q7004', 'Q100']);
        $r = (new WikidataAbgleichService(null, $client, $this->datei))->abgleich(true);

        $this->assertCount(1, $client->suchen);
        $this->assertSame('haswbstatement:P31=Q26703203|P31=Q43638585 nearcoord:15km,52.13167,11.63917', $client->suchen[0]['suche']);
        $this->assertLessThanOrEqual(time() - 14 * 86400, $client->suchen[0]['seit']);

        $neu = $this->gespeicherterStand();
        $this->assertSame(array_merge($alteAbfrage, ['Q7001', 'Q7002', 'Q7003']), $neu['abfrage']);
        $this->assertArrayNotHasKey('Q7004', $neu['entities'], 'Nachbarort wird verworfen');
        $nurWd = array_column($r['nur_wikidata'], 'qid');
        $this->assertContains('Q7001', $nurWd);
        $this->assertNotContains('Q7004', $nurWd);
    }

    public function testSucheMitFehlerLaesstSparqlTrefferStehen(): void
    {
        $stand  = $this->gespeicherterStand();
        $client = new class ($stand) extends WikidataClient {
            public function __construct(private array $stand) {}
            public function sparqlQids(string $abfrage): array { return $this->stand['abfrage']; }
            public function neuesteObjekte(string $suche, int $seit, int $maxSeiten = 5): array
            {
                throw new \RuntimeException('Wikidata nicht erreichbar (HTTP 0).');
            }
            public function entities(array $ids, string $props = 'labels|descriptions|claims|sitelinks'): array
            {
                if ($props === 'claims') {
                    return ['entities' => ['Q1733' => ['id' => 'Q1733', 'aussagen' => ['P625' => [['t' => 'coord', 'lat' => 52.1, 'lon' => 11.6]]]]],
                        'redirects' => [], 'fehlend' => []];
                }
                return ['entities' => array_intersect_key($this->stand['entities'], array_flip($ids)), 'redirects' => [], 'fehlend' => []];
            }
        };
        (new WikidataAbgleichService(null, $client, $this->datei))->abgleich(true);
        $this->assertSame($stand['abfrage'], $this->gespeicherterStand()['abfrage']);
    }

    public function testWegbeschreibungAlsKlartextNurWennVorhanden(): void
    {
        $r = $this->abgleich();
        $neu = $this->stein($r, 'neu');
        $this->assertContains('LAST|P2795|de:"vor dem Hundertwasserhaus – links vom Eingang"', $neu['anlage_qs']);
        $this->assertSame([], array_values(array_filter($this->stein($r, 'kandidat')['anlage_qs'], fn($z) => str_contains($z, 'P2795'))),
            'ohne Beschreibung kein P2795');
        $this->assertSame('leer', $this->feld($this->stein($r, 'ok'), 'P2795')['status']);
    }

    public function testAliasMitGeburtsname(): void
    {
        $r = $this->abgleich();
        $alias = $this->feld($this->stein($r, 'diff'), 'Ade_geburtsname');
        $this->assertSame('fehlt', $alias['status']);
        $this->assertSame(['Q101|Ade|"Stolperstein für Rosa Rose"'], $alias['qs']);
        $this->assertSame('leer', $this->feld($this->stein($r, 'ok'), 'Ade_geburtsname')['status'], 'ohne Geburtsname kein Alias');

        // Vorhandener Alias (neben anderen) zählt als gleich
        $stand = json_decode((string) file_get_contents($this->datei), true);
        $stand['entities']['Q101']['aliase'] = ['de' => ['Rosa Blum', 'Stolperstein für Rosa Rose']];
        file_put_contents($this->datei, json_encode($stand));
        $this->assertSame('gleich', $this->feld($this->stein($this->abgleich(), 'diff'), 'Ade_geburtsname')['status']);
    }

    public function testBeschreibungMitStadtteilUndZusatzBeiMehrerenSteinen(): void
    {
        $r = $this->abgleich();
        $ok = $this->stein($r, 'ok');
        $this->assertSame('Stolperstein in Magdeburg-Altstadt', $this->feld($ok, 'Dde')['soll']);
        $this->assertSame('Stolperstein à Magdebourg-Altstadt, Allemagne', $this->feld($ok, 'Dfr')['soll']);
        $this->assertSame('Stolperstein à la mémoire de Max Cohn', $this->feld($ok, 'Lfr')['soll']);

        // Zweiter Stein derselben Person im selben Stadtteil und in derselben Straße → Straße mit Nr.
        $ort = (int) $this->wert('SELECT verlegeort_id FROM stolpersteine WHERE id = ?', [$this->ids['neu']]);
        \Stolpersteine\Tests\Support\Fabrik::stein(['person_id' => $this->ids['p_ok'], 'verlegeort_id' => $ort, 'inschrift' => 'HIER ARBEITETE MAX COHN']);
        $ok = $this->stein($this->abgleich(), 'ok');
        $this->assertSame('Stolperstein in Magdeburg-Altstadt, Breiter Weg 10', $this->feld($ok, 'Dde')['soll']);
        $this->assertSame('Stolperstein für Max Cohn', $this->feld($ok, 'Lde')['soll'], 'Label bleibt der reine Name');
    }

    public function testQuickStatementsSetzenBeschreibungVorLabel(): void
    {
        $qs = $this->stein($this->abgleich(), 'neu')['anlage_qs'];
        $d = array_key_first(array_filter($qs, fn($z) => str_starts_with($z, 'LAST|Dde')));
        $l = array_key_first(array_filter($qs, fn($z) => str_starts_with($z, 'LAST|Lde')));
        $this->assertLessThan($l, $d);
    }

    public function testUnerwuenschteEigenschaftWirdEntfernt(): void
    {
        $r = $this->abgleich();
        $p571 = $this->feld($this->stein($r, 'diff'), 'P571');
        $this->assertSame('abweichend', $p571['status']);
        $this->assertSame(['2019-05-01'], $p571['ist']);
        $this->assertSame(['-Q101|P571|+2019-05-01T00:00:00Z/11'], $p571['qs']);
        $this->assertSame('gleich', $this->feld($this->stein($r, 'ok'), 'P571')['status']);
        foreach (['neu', 'kandidat'] as $k) {
            $this->assertSame([], array_values(array_filter($this->stein($r, $k)['anlage_qs'], fn($z) => str_contains($z, 'P571'))));
        }
    }

    public function testFeldTemplatesDerMigrationSindGueltig(): void
    {
        $svc = new WikidataAbgleichService(null, null, $this->datei);
        $this->assertGreaterThan(15, count($svc->felder('stein')));
        $this->assertGreaterThan(15, count($svc->felder('schwelle')));
    }
}
