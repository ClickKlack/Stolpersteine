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

    protected function setUp(): void
    {
        parent::setUp();
        $this->id     = Beispieldaten::anlegen();
        $this->export = new ExportServiceOhneNetz();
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
        $xml = $this->export->osmDatei(null);
        $this->assertStringContainsString("<node id='900000001' action='modify' version='7'", $xml);
        $this->assertSame(['osm:900000001'], $this->export->aufrufe);
        $this->assertGolden('osm_datei.osm', $xml);
    }

    public function testOsmDiff(): void
    {
        $this->export->overpass = [
            ['id' => 900000001, 'lat' => 52.1301234, 'lon' => 11.6391234, 'tags' => ['memorial' => 'stolperstein', 'name' => 'Max Cohn']],
            ['id' => 900000002, 'lat' => 52.1350001, 'lon' => 11.6400001, 'tags' => ['memorial' => 'stolperstein', 'name' => 'Ännchen Ölze']],
            ['id' => 900000003, 'lat' => 52.2000000, 'lon' => 11.7000000, 'tags' => ['memorial' => 'stolperstein', 'name' => 'Unbekannt']],
        ];
        $r = $this->export->osmDiff($this->id['altstadt']);
        $this->assertGolden('osm_diff_altstadt.json', self::json($r));
    }
}
