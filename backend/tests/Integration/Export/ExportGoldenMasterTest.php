<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration\Export;

use Stolpersteine\Tests\Support\Beispieldaten;
use Stolpersteine\Tests\Support\DbTestCase;
use Stolpersteine\Tests\Support\ExportServiceOhneNetz;
use Stolpersteine\Tests\Support\Fabrik;
use Stolpersteine\Tests\Support\GoldenMaster;

/**
 * Sichert die Exporte (Wikipedia-Stadtteilliste, Übersicht, OSM) gegen unbeabsichtigte Änderungen.
 * Die Referenzen in tests/golden/ entstehen aus dem festen Datensatz Support\Beispieldaten.
 */
final class ExportGoldenMasterTest extends DbTestCase
{
    use GoldenMaster;

    private array $id;
    private ExportServiceOhneNetz $export;
    private string $osmStand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id       = Beispieldaten::anlegen();
        $this->osmStand = sys_get_temp_dir() . '/osm-stand-' . bin2hex(random_bytes(4)) . '.json';
        $this->export   = new ExportServiceOhneNetz($this->osmStand);
    }

    protected function tearDown(): void
    {
        @unlink($this->osmStand);
        parent::tearDown();
    }

    /** Gespeicherten OSM-Stand schreiben (wie nach „Neu von OpenStreetMap laden“) */
    private function standSchreiben(array $knoten, string $geladen = '2026-12-18T10:00:00+01:00'): void
    {
        file_put_contents($this->osmStand, json_encode(['geladen_am' => $geladen, 'abfrage' => 'test', 'knoten' => $knoten]));
    }

    /** Eintrag eines Steins aus dem OSM-Abgleich */
    private static function steinImAbgleich(array $r, int $id): ?array
    {
        foreach ($r['steine'] as $s) {
            if ($s['lokal_id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    public function testWikipediaStadtteilliste(): void
    {
        $r = $this->export->wikipedia($this->id['altstadt']);
        $this->assertSame(4, $r['anzahl'], 'Cohn, Cohn, Abel (ohne Stein), Ölze – nicht der Stein in Validierung');
        $this->assertSame('Liste der Stolpersteine in Magdeburg-Altstadt', $r['wikipedia_name']);
        $this->assertStringNotContainsString('Verborgen', $r['wikitext']);
        $this->assertStringContainsString('Kein Stein in Magdeburg, Gedenken auf der Tafel am Hauptbahnhof', $r['wikitext']);
        $this->assertStringContainsString('{{Commonscat|Stolpersteine in Magdeburg-Altstadt}}', $r['wikitext']);
        $this->assertGolden('wikipedia_altstadt.wiki', $r['wikitext']);
    }

    public function testWikipediaEinzelnerSteinOhneCommonsKategorie(): void
    {
        $r = $this->export->wikipedia($this->id['buckau']);
        $this->assertSame(1, $r['anzahl']);
        $this->assertStringContainsString('einen Stolperstein', $r['wikitext']);
        $this->assertStringNotContainsString('Commonscat', $r['wikitext']);
        $this->assertGolden('wikipedia_buckau.wiki', $r['wikitext']);
    }

    public function testWikipediaMitBuchstabenverzeichnis(): void
    {
        Fabrik::konfiguration('wikipedia_verzeichnis_ab', '3');
        $r = $this->export->wikipedia($this->id['altstadt']);
        $this->assertStringContainsString('{{TOC |-Q=1 |-X=1 |-Y=1}}', $r['wikitext']);
        $this->assertGolden('wikipedia_altstadt_verzeichnis.wiki', $r['wikitext']);
    }

    public function testWikipediaUnbekannterStadtteil(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->export->wikipedia(999999);
    }

    public function testWikipediaUebersicht(): void
    {
        $r = $this->export->wikipediaUebersicht();
        $this->assertSame(5, $r['anzahl'], 'Register: alle freigegebenen in Stadtteilen mit Liste');
        $this->assertStringNotContainsString('Westerhüsen', $r['wikitext'], 'Stadtteil ohne Liste fehlt in der Übersicht');
        $heute = (new \ReflectionMethod($this->export, 'formatDatum'))->invoke($this->export, date('Y-m-d'), 'tag');
        $this->assertGolden('wikipedia_uebersicht.wiki', str_replace($heute, '[[HEUTE]]', $r['wikitext']));
        $this->assertGolden('wikipedia_uebersicht_registerlinks.json', self::json($r['register_links']));
    }

    public function testWikipediaDiffHoltLiveText(): void
    {
        $this->export->wikipediaLive['Liste der Stolpersteine in Magdeburg-Buckau'] = 'alter Stand';
        $r = $this->export->wikipediaDiff($this->id['buckau']);
        $this->assertSame('alter Stand', $r['live']);
        $this->assertContains('wikipedia:Liste der Stolpersteine in Magdeburg-Buckau', $this->export->aufrufe);
    }

    public function testOsmExportStadtweit(): void
    {
        $r = $this->export->osmExport(null);
        $ids = array_column($r['steine'], 'lokal_id');
        $this->assertNotContains($this->id['s_abel'], $ids, 'Gedenkeintrag ohne Stein gehört nicht nach OSM');
        $this->assertNotContains($this->id['s_verborgen'], $ids);
        $this->assertGolden('osm_export.json', self::json($r));
    }

    public function testOsmDateiMitVorhandenemKnoten(): void
    {
        $this->export->osmKnoten[900000001] = [
            'id' => 900000001, 'version' => 7, 'lat' => 52.1301, 'lon' => 11.6391,
            'tags' => ['historic' => 'memorial', 'memorial' => 'stolperstein', 'name' => 'Max Cohn'],
        ];
        $r = $this->export->osmDatei();
        $this->assertStringContainsString("<node id='900000001' action='modify' version='7'", $r['xml']);
        $this->assertSame(['osm:900000001'], $this->export->aufrufe);
        $this->assertSame(0, $r['veraltet'], 'Ohne gespeicherten Stand nichts zu vergleichen');
        $this->assertGolden('osm_datei.osm', $r['xml']);
    }

    public function testOsmIgnorierteUndFremdeTags(): void
    {
        $export = $this->export->osmExport(null);
        foreach ($export['steine'] as $s) {
            $this->assertEmpty(preg_grep('/^object:|^memorial:addr$/', array_keys($s['tags'])), 'Adress-Tags werden nicht erzeugt');
        }

        $this->export->osmKnoten[900000001] = [
            'id' => 900000001, 'version' => 7, 'lat' => 52.1301, 'lon' => 11.6391,
            'tags' => ['historic' => 'memorial', 'memorial' => 'stolperstein', 'name' => 'Max Cohn',
                       'object:street' => 'Fremde Straße', 'memorial:addr' => 'Irgendwo 1', 'fixme' => 'weg damit'],
        ];
        $entfernen = $this->export->osmDatei(fremdeBehalten: false)['xml'];
        $this->assertStringContainsString("<tag k='object:street' v='Fremde Straße'/>", $entfernen);
        $this->assertStringContainsString("<tag k='memorial:addr' v='Irgendwo 1'/>", $entfernen);
        $this->assertStringNotContainsString('fixme', $entfernen, 'Fremde Tags fallen beim Entfernen weg');

        $behalten = $this->export->osmDatei()['xml'];
        $this->assertStringContainsString("<tag k='fixme' v='weg damit'/>", $behalten, 'Standard: fremde Tags bleiben');
        $this->assertStringContainsString("<tag k='object:street' v='Fremde Straße'/>", $behalten);

        // Abgleich: ignorierte Tags werden angezeigt, zählen aber weder als Änderung noch als fremd
        $max = array_values(array_filter($export['steine'], fn($s) => $s['osm_id'] === 900000001))[0];
        $this->standSchreiben([[
            'id' => 900000001, 'version' => 7, 'lat' => $max['koordinaten']['lat'], 'lon' => $max['koordinaten']['lon'],
            'tags' => $max['tags'] + ['object:street' => 'Fremde Straße', 'fixme' => 'weg damit'],
        ]]);
        $g = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $diff = array_column($g['tag_diffs'], null, 'tag');
        $this->assertTrue($diff['object:street']['ignoriert']);
        $this->assertFalse($diff['object:street']['fremd']);
        $this->assertTrue($diff['fixme']['fremd']);
        $this->assertSame('abgleich', $g['kategorie']);
        $this->assertSame([], $g['geaenderte_attribute']);
        $this->assertSame(['fixme'], $g['fremde_attribute']);
    }

    public function testOsmDateiNurFremdeTagsUnveraendert(): void
    {
        $max = array_values(array_filter($this->export->osmExport(null)['steine'], fn($s) => $s['osm_id'] === 900000001))[0];
        $this->export->osmKnoten[900000001] = [
            'id' => 900000001, 'version' => 3, 'lat' => $max['koordinaten']['lat'], 'lon' => $max['koordinaten']['lon'],
            'tags' => $max['tags'] + ['note' => 'von jemand anderem'],
        ];
        $behalten = $this->export->osmDatei([$this->id['s_cohn_max']]);
        $this->assertStringContainsString("<node id='900000001' version='3'", $behalten['xml'], 'Nichts zu ändern: kein modify');
        $this->assertSame(1, $behalten['zaehler']['unveraendert']);

        $entfernen = $this->export->osmDatei([$this->id['s_cohn_max']], false);
        $this->assertStringContainsString("<node id='900000001' action='modify' version='3'", $entfernen['xml']);
        $this->assertStringNotContainsString("k='note'", $entfernen['xml']);
    }

    public function testOsmDateiAuswahl(): void
    {
        $this->standSchreiben([['id' => 900000001, 'version' => 7, 'lat' => 52.1301234, 'lon' => 11.6391234, 'tags' => []]]);
        $this->export->osmKnoten[900000001] = [
            'id' => 900000001, 'version' => 8, 'lat' => 52.1301234, 'lon' => 11.6391234, 'tags' => ['memorial' => 'stolperstein'],
        ];
        $r = $this->export->osmDatei([$this->id['s_cohn_max'], $this->id['s_oelze'], $this->id['s_verborgen'], $this->id['s_abel']]);

        $this->assertSame(2, substr_count($r['xml'], '<node '), 'Nur Max (vorhanden) und Ölze (neu); nicht freigegeben und Gedenkeintrag fehlen');
        $this->assertStringContainsString("<node id='900000001' action='modify' version='8'", $r['xml']);
        $this->assertStringContainsString("<node id='-1' action='modify'", $r['xml']);
        $this->assertStringContainsString('Ölze', $r['xml']);
        $this->assertStringNotContainsString('Rosa', $r['xml']);
        $this->assertSame(['neu' => 1, 'geaendert' => 1, 'unveraendert' => 0, 'osm_fehlt' => 0, 'ohne_koordinaten' => 0, 'ausgebaut' => 0], $r['zaehler']);
        $this->assertSame(1, $r['veraltet'], 'Version 8 ist neuer als der gespeicherte Stand (7)');
        $this->assertSame(['osm:900000001'], $this->export->aufrufe, 'Overpass wird für die Datei nicht gebraucht');
    }

    public function testOsmStandAusDateiOhneOverpass(): void
    {
        $this->standSchreiben([['id' => 900000001, 'version' => 1, 'lat' => 52.1301234, 'lon' => 11.6391234, 'tags' => ['memorial' => 'stolperstein']]]);
        $r = $this->export->osmDiff();
        $this->assertSame([], $this->export->aufrufe);
        $this->assertSame(['geladen_am' => '2026-12-18T10:00:00+01:00', 'knoten' => 1], $r['stand']);
    }

    public function testOsmStandNeuLaden(): void
    {
        $this->export->overpass = [['id' => 900000009, 'version' => 2, 'lat' => 52.2, 'lon' => 11.7, 'tags' => ['memorial' => 'stolperstein']]];
        $r = $this->export->osmDiff();
        $this->assertSame(['overpass'], $this->export->aufrufe, 'Ohne Stand wird er geholt');
        $this->assertFileExists($this->osmStand);
        $this->assertSame(1, $r['stand']['knoten']);
        $this->assertSame(900000009, json_decode((string) file_get_contents($this->osmStand), true)['knoten'][0]['id']);

        $this->export->osmDiff();
        $this->assertSame(['overpass'], $this->export->aufrufe, 'Danach aus der Datei');
        $this->export->osmDiff(true);
        $this->assertSame(['overpass', 'overpass'], $this->export->aufrufe, 'neu=true lädt immer');
    }

    public function testOsmDiff(): void
    {
        $this->standSchreiben([
            ['id' => 900000001, 'version' => 4, 'lat' => 52.1301234, 'lon' => 11.6391234, 'tags' => ['memorial' => 'stolperstein', 'name' => 'Max Cohn', 'fixme' => 'prüfen']],
            ['id' => 900000002, 'version' => 1, 'lat' => 52.1350001, 'lon' => 11.6400001, 'tags' => ['memorial' => 'stolperstein', 'name' => 'Ännchen Ölze']],
            ['id' => 900000003, 'version' => 1, 'lat' => 52.2000000, 'lon' => 11.7000000, 'tags' => ['memorial' => 'stolperstein', 'name' => 'Unbekannt']],
        ]);
        $r = $this->export->osmDiff();

        $kat = [];
        foreach ($r['steine'] as $s) {
            $kat[$s['lokal_id']] = $s['kategorie'];
        }
        $this->assertSame('abgleich', $kat[$this->id['s_cohn_max']]);
        $this->assertSame('zuordnen', $kat[$this->id['s_oelze']]);
        $this->assertSame('neu', $kat[$this->id['s_cohn_rosa']]);
        $this->assertSame('neu', $kat[$this->id['s_schwelle']]);
        $this->assertArrayNotHasKey($this->id['s_verborgen'], $kat, 'Nicht freigegeben gehört nicht in die Steinliste');
        $this->assertArrayNotHasKey($this->id['s_abel'], $kat, 'Gedenkeintrag ohne Stein');

        $max = self::steinImAbgleich($r, $this->id['s_cohn_max']);
        $this->assertContains('wikidata', $max['geaenderte_attribute']);
        $this->assertContains('name', $max['geaenderte_attribute'], 'Dr. Max Cohn ≠ Max Cohn');
        $this->assertNotContains('memorial', $max['geaenderte_attribute'], 'memorial ist gleich');
        $this->assertNotContains('position', $max['geaenderte_attribute']);
        $this->assertSame(['fixme'], $max['fremde_attribute']);
        $this->assertTrue(self::steinImAbgleich($r, $this->id['s_oelze'])['sicher']);
        $this->assertSame(1, $r['zusammenfassung']['nur_osm']);
        $this->assertSame(1, $r['zusammenfassung']['uebernehmbar']);

        $this->assertGolden('osm_diff.json', self::json($r));
    }

    public function testOsmFehlendMitUndOhneKandidat(): void
    {
        // Knoten der osm_id fehlt im Stand, kein anderer passt
        $this->standSchreiben([]);
        $max = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $this->assertSame('fehlend', $max['kategorie']);
        $this->assertArrayNotHasKey('kandidat', $max);

        // Ein anderer Knoten mit gleichem Wikidata-Tag: als Kandidat angeboten, Kategorie bleibt „fehlend“
        $this->standSchreiben([['id' => 900000077, 'version' => 1, 'lat' => 52.1301234, 'lon' => 11.6391234,
            'tags' => ['memorial' => 'stolperstein', 'wikidata' => 'Q3000001']]]);
        $max = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $this->assertSame('fehlend', $max['kategorie']);
        $this->assertSame(900000077, $max['kandidat']['osm_id']);
        $this->assertSame('wikidata', $max['kandidat']['match_typ']);
        $this->assertFalse($max['kandidat']['sicher'], 'Stein hat schon eine osm_id: nur einzeln übernehmen');
    }

    public function testOsmPositionAlsAttribut(): void
    {
        $this->standSchreiben([['id' => 900000001, 'version' => 1, 'lat' => 52.1302, 'lon' => 11.6391234, 'tags' => []]]);
        $max = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $this->assertSame('position', $max['geaenderte_attribute'][0]);
        $this->assertGreaterThan(5, $max['koordinaten']['abstand_m']);
    }

    public function testOsmSchwelleNurMitSchwellenknoten(): void
    {
        $schwelle = $this->id['s_schwelle'];
        $export   = $this->export->osmExport($this->id['altstadt']);
        $eintrag  = array_values(array_filter($export['steine'], fn($s) => $s['lokal_id'] === $schwelle))[0] ?? null;
        $this->assertNotNull($eintrag, 'Freigegebene Schwelle gehört in den OSM-Export');
        $this->assertSame('stolperschwelle', $eintrag['tags']['memorial']);
        $this->assertSame('Israelitisches Altenheim', $eintrag['tags']['name']);
        $this->assertEmpty(preg_grep('/^person:|^subject:wikidata$|^sorting_name$/', array_keys($eintrag['tags'])));

        // Jeder Stein hat seinen Knoten (Match über den Namen); übrig bleibt ein Stein-Knoten direkt
        // an der Schwelle: kein Match, weil der memorial-Typ nicht passt
        $lat = $eintrag['koordinaten']['lat'];
        $lon = $eintrag['koordinaten']['lon'];
        $knoten = [];
        $nr = 900000100;
        foreach ($export['steine'] as $s) {
            if ($s['lokal_id'] !== $schwelle && $s['koordinaten']['lat'] !== null) {
                $knoten[] = ['id' => $nr++, 'lat' => $s['koordinaten']['lat'], 'lon' => $s['koordinaten']['lon'], 'tags' => $s['tags']];
            }
        }
        $knoten[] = ['id' => 900000011, 'lat' => $lat, 'lon' => $lon, 'tags' => ['memorial' => 'stolperstein', 'name' => 'Irgendwer']];
        $this->standSchreiben($knoten);
        $this->assertSame('neu', self::steinImAbgleich($this->export->osmDiff(), $schwelle)['kategorie']);

        // Schwellen-Knoten in der Nähe: Match
        $knoten[] = ['id' => 900000012, 'lat' => $lat + 0.00005, 'lon' => $lon, 'tags' => ['memorial' => 'stolperschwelle']];
        $this->standSchreiben($knoten);
        $g = self::steinImAbgleich($this->export->osmDiff(), $schwelle);
        $this->assertSame('zuordnen', $g['kategorie']);
        $this->assertSame(900000012, $g['osm_id']);
    }

    // =========================================================================
    // Vorübergehend ausgebaute Steine (Zustand „stein_fehlend“, in OSM disused:memorial)
    // =========================================================================

    private function ausbauen(string $schluessel): void
    {
        $this->pdo->prepare("UPDATE stolpersteine SET zustand = 'stein_fehlend' WHERE id = ?")->execute([$this->id[$schluessel]]);
    }

    /** Export-Eintrag eines Steins (Tags und Koordinaten wie im OSM-Export) */
    private function exportEintrag(string $schluessel): array
    {
        $id = $this->id[$schluessel];
        return array_values(array_filter($this->export->osmExport(null)['steine'], fn($s) => $s['lokal_id'] === $id))[0];
    }

    public function testOsmAusgebautExportiertDisusedMemorial(): void
    {
        $this->ausbauen('s_cohn_max');
        $max = $this->exportEintrag('s_cohn_max');
        $this->assertSame('stolperstein', $max['tags']['disused:memorial']);
        $this->assertArrayNotHasKey('memorial', $max['tags']);
        $this->assertSame('memorial', $max['tags']['historic'], 'historic bleibt ohne Präfix');
    }

    public function testOsmAbgleichAusgebautPasstZumUmgebautenKnoten(): void
    {
        $this->ausbauen('s_cohn_max');
        $max = $this->exportEintrag('s_cohn_max');
        $this->standSchreiben([[
            'id' => 900000001, 'version' => 3, 'lat' => $max['koordinaten']['lat'], 'lon' => $max['koordinaten']['lon'],
            'tags' => $max['tags'] + ['note' => 'Baustelle', 'check_date' => '2026-12-21'],
        ]]);
        $g = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $this->assertSame('abgleich', $g['kategorie'], 'Knoten mit disused:memorial wird gefunden, nicht „fehlend“');
        $this->assertTrue($g['ausgebaut']);
        $this->assertSame([], $g['geaenderte_attribute']);
        $this->assertSame(['check_date', 'note'], $g['fremde_attribute']);
    }

    public function testOsmAbgleichAusgebautKnotenNochVorhanden(): void
    {
        $this->ausbauen('s_cohn_max');
        $max = $this->exportEintrag('s_cohn_max');
        $tags = $max['tags'];
        unset($tags['disused:memorial']);
        $this->standSchreiben([[
            'id' => 900000001, 'version' => 3, 'lat' => $max['koordinaten']['lat'], 'lon' => $max['koordinaten']['lon'],
            'tags' => $tags + ['memorial' => 'stolperstein'],
        ]]);
        $g = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $this->assertSame('abgleich', $g['kategorie']);
        $this->assertEqualsCanonicalizing(['disused:memorial', 'memorial'], $g['geaenderte_attribute']);
        $this->assertSame([], $g['fremde_attribute'], 'memorial ist kein fremder Tag, der Export ersetzt ihn');
    }

    public function testOsmAbgleichWiederverlegtKnotenNochAusgebaut(): void
    {
        $max = $this->exportEintrag('s_cohn_max');
        $tags = $max['tags'];
        unset($tags['memorial']);
        $this->standSchreiben([[
            'id' => 900000001, 'version' => 3, 'lat' => $max['koordinaten']['lat'], 'lon' => $max['koordinaten']['lon'],
            'tags' => $tags + ['disused:memorial' => 'stolperstein'],
        ]]);
        $g = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $this->assertSame('abgleich', $g['kategorie']);
        $this->assertFalse($g['ausgebaut']);
        $this->assertEqualsCanonicalizing(['disused:memorial', 'memorial'], $g['geaenderte_attribute']);
        $this->assertSame([], $g['fremde_attribute']);

        // .osm-Datei: memorial zurück, disused:memorial weg – auch wenn fremde Tags bleiben
        $this->export->osmKnoten[900000001] = [
            'id' => 900000001, 'version' => 3, 'lat' => $max['koordinaten']['lat'], 'lon' => $max['koordinaten']['lon'],
            'tags' => $tags + ['disused:memorial' => 'stolperstein', 'note' => 'Baustelle'],
        ];
        $xml = $this->export->osmDatei([$this->id['s_cohn_max']])['xml'];
        $this->assertStringContainsString("<tag k='memorial' v='stolperstein'/>", $xml);
        $this->assertStringNotContainsString('disused:memorial', $xml);
        $this->assertStringContainsString("<tag k='note' v='Baustelle'/>", $xml, 'Fremde Tags bleiben (Notiz von Hand entfernen)');
    }

    public function testOsmDateiAusgebaut(): void
    {
        $this->ausbauen('s_cohn_max');
        $max = $this->exportEintrag('s_cohn_max');
        $tags = $max['tags'];
        unset($tags['disused:memorial']);

        // Knoten noch mit memorial: Datei setzt das Präfix
        $this->export->osmKnoten[900000001] = [
            'id' => 900000001, 'version' => 3, 'lat' => $max['koordinaten']['lat'], 'lon' => $max['koordinaten']['lon'],
            'tags' => $tags + ['memorial' => 'stolperstein'],
        ];
        $r = $this->export->osmDatei([$this->id['s_cohn_max']]);
        $this->assertStringContainsString("<node id='900000001' action='modify' version='3'", $r['xml']);
        $this->assertStringContainsString("<tag k='disused:memorial' v='stolperstein'/>", $r['xml']);
        $this->assertStringNotContainsString("k='memorial'", $r['xml']);

        // Knoten schon umgebaut: nichts zu tun
        $this->export->osmKnoten[900000001]['tags'] = $max['tags'] + ['note' => 'Baustelle'];
        $this->assertSame(1, $this->export->osmDatei([$this->id['s_cohn_max']])['zaehler']['unveraendert']);

        // Knoten weg: kein neuer Knoten für einen Stein, der nicht da ist
        $this->export->osmKnoten = [];
        $r = $this->export->osmDatei([$this->id['s_cohn_max'], $this->id['s_oelze']]);
        $this->assertSame(1, $r['zaehler']['ausgebaut']);
        $this->assertSame(1, $r['zaehler']['neu'], 'nur Ölze');
        $this->assertStringNotContainsString('Max Cohn', $r['xml']);
    }

    public function testOsmAbgleichAusgebautOhneOsmIdNichtNeu(): void
    {
        $this->ausbauen('s_cohn_rosa');
        $this->standSchreiben([]);
        $r = $this->export->osmDiff();
        $this->assertNull(self::steinImAbgleich($r, $this->id['s_cohn_rosa']), 'Ausgebaut und nie in OSM: nicht als „neu“ anbieten');
        $max = self::steinImAbgleich($r, $this->id['s_cohn_max']);
        $this->assertSame('fehlend', $max['kategorie']);

        $this->ausbauen('s_cohn_max');
        $max = self::steinImAbgleich($this->export->osmDiff(), $this->id['s_cohn_max']);
        $this->assertSame('fehlend', $max['kategorie'], 'Mit osm_id: Hinweis, dass der Knoten weg ist');
        $this->assertTrue($max['ausgebaut']);
    }
}
