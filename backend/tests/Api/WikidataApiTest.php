<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Website\Konfig;
use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\WikidataBeispiel;

/**
 * Wikidata-Abgleich über die API: nur Admins, Übernahme in die DB mit Audit, Akzeptieren.
 * Der Wikidata-Stand liegt fest im Zwischenspeicher – kein Netzzugriff.
 */
final class WikidataApiTest extends ApiTestCase
{
    private array $ids;
    private string $cache;

    protected function setUp(): void
    {
        parent::setUp();
        ['ids' => $this->ids, 'stand' => $stand] = WikidataBeispiel::anlegen();
        $this->cache = Konfig::cacheDir() . '/wikidata/stand.json';
        @mkdir(dirname($this->cache), 0775, true);
        file_put_contents($this->cache, json_encode($stand));
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
        parent::tearDown();
    }

    public function testNurAdmins(): void
    {
        $anfragen = [
            ['get', '/wikidata/abgleich', null],
            ['get', '/wikidata/akzeptiert', null],
            ['post', '/wikidata/uebernehmen', ['eintraege' => []]],
            ['post', '/wikidata/akzeptieren', []],
            ['delete', '/wikidata/akzeptiert/1', null],
        ];
        $editor = $this->editor();
        foreach ($anfragen as [$m, $pfad, $body]) {
            $this->assertSame(401, ($m === 'get' || $m === 'delete' ? $this->client()->$m($pfad) : $this->client()->$m($pfad, $body))['status'], "$pfad ohne Anmeldung");
            $this->assertSame(403, ($m === 'get' || $m === 'delete' ? $editor->$m($pfad) : $editor->$m($pfad, $body))['status'], "$pfad als Editor");
        }
    }

    public function testAbgleichAusZwischenspeicher(): void
    {
        $d = $this->daten($this->admin()->get('/wikidata/abgleich'));
        $this->assertSame(10, $d['zusammenfassung']['gesamt']);
        $this->assertSame('2026-12-17T12:00:00+01:00', $d['stand']['geladen_am']);
    }

    public function testUebernehmenMitAuditUndPruefungDesAltwerts(): void
    {
        $admin = $this->admin();
        $r = $this->daten($admin->post('/wikidata/uebernehmen', ['eintraege' => [
            ['stein_id' => $this->ids['diff'], 'ziel' => 'STEIN.OSM_ID', 'wert' => '333', 'alt' => ''],
            ['stein_id' => $this->ids['diff'], 'ziel' => 'STEIN.VERLEGEDATUM', 'wert' => '2019-05-02', 'alt' => ''],
            ['stein_id' => $this->ids['kandidat'], 'ziel' => 'STEIN.WIKIDATA_ID', 'wert' => 'q200', 'alt' => null],
            ['stein_id' => $this->ids['ok'], 'ziel' => 'STEIN.OSM_ID', 'wert' => '444', 'alt' => ''],          // DB hat 111
            ['stein_id' => $this->ids['neu'], 'ziel' => 'STEIN.WIKIDATA_ID', 'wert' => 'Q100', 'alt' => ''],  // schon bei „ok“
            ['stein_id' => $this->ids['diff'], 'ziel' => 'STEIN.STATUS', 'wert' => 'neu'],
            ['stein_id' => $this->ids['diff'], 'ziel' => 'PERSON.WIKIDATA_ID', 'wert' => 'Q777', 'alt' => ''],
        ]]));
        $this->assertSame(4, $r['uebernommen']);
        $this->assertSame([true, true, true, false, false, false, true], array_column($r['ergebnis'], 'ok'));
        $this->assertStringContainsString('inzwischen geändert', $r['ergebnis'][3]['fehler']);
        $this->assertStringContainsString('schon bei Stein', $r['ergebnis'][4]['fehler']);

        $stein = $this->zeile('SELECT osm_id, verlegedatum, geaendert_von FROM stolpersteine WHERE id = ?', [$this->ids['diff']]);
        $this->assertSame(333, (int) $stein['osm_id']);
        $this->assertSame('2019-05-02', $stein['verlegedatum']);
        $this->assertSame('Q200', $this->wert('SELECT wikidata_id_stein FROM stolpersteine WHERE id = ?', [$this->ids['kandidat']]));
        $this->assertSame('Q777', $this->wert('SELECT wikidata_id_person FROM personen WHERE id = ?', [$this->ids['p_diff']]));
        $this->assertSame(111, (int) $this->wert('SELECT osm_id FROM stolpersteine WHERE id = ?', [$this->ids['ok']]));

        $audit = $this->zeilen("SELECT tabelle, altwert, neuwert FROM audit_log WHERE aktion = 'UPDATE' ORDER BY id");
        $this->assertSame(['stolpersteine', 'stolpersteine', 'stolpersteine', 'personen'], array_column($audit, 'tabelle'));
        $this->assertSame(['osm_id' => 333], array_intersect_key(json_decode($audit[0]['neuwert'], true), ['osm_id' => 1]));
    }

    public function testAkzeptierenUndAufheben(): void
    {
        $admin = $this->admin();
        $a = $this->daten($admin->post('/wikidata/akzeptieren', [
            'stein_id' => $this->ids['diff'], 'qid' => 'Q101', 'feld' => 'P625',
            'soll' => '52.131/11.631', 'ist' => ['52.1355/11.631'], 'begruendung' => 'Stein liegt gegenüber',
        ]), 201);
        $this->assertSame('52.1355/11.631', $a['wert_wikidata']);

        // erneut akzeptieren ersetzt den Eintrag
        $b = $this->daten($admin->post('/wikidata/akzeptieren', [
            'stein_id' => $this->ids['diff'], 'qid' => 'Q101', 'feld' => 'P625', 'soll' => '52.131/11.631', 'ist' => ['52.1355/11.631'],
        ]), 201);
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM wikidata_akzeptiert WHERE feld = 'P625'"));

        $d = $this->daten($admin->get('/wikidata/abgleich'));
        foreach ($d['steine'] as $s) {
            if ($s['id'] === $this->ids['diff']) {
                $p625 = array_values(array_filter($s['felder'], fn($f) => $f['s'] === 'P625'))[0];
                $this->assertSame('akzeptiert', $p625['status']);
            }
        }

        $liste = $this->daten($admin->get('/wikidata/akzeptiert'));
        $this->assertContains('Blum, Rosa', array_column($liste, 'name'));

        $this->assertSame(204, $admin->delete('/wikidata/akzeptiert/' . $b['id'])['status']);
        $this->assertSame(0, (int) $this->wert("SELECT COUNT(*) FROM wikidata_akzeptiert WHERE feld = 'P625'"));
        $this->assertSame(['INSERT', 'DELETE', 'INSERT', 'DELETE'],
            array_column($this->zeilen("SELECT aktion FROM audit_log WHERE tabelle = 'wikidata_akzeptiert' ORDER BY id"), 'aktion'));

        // Objekt nur in Wikidata
        $this->daten($admin->post('/wikidata/akzeptieren', ['stein_id' => null, 'qid' => 'Q900', 'feld' => '_objekt', 'begruendung' => 'andere Stadt']), 201);
        $this->assertSame(422, $admin->post('/wikidata/akzeptieren', ['stein_id' => null, 'qid' => 'Q900', 'feld' => 'P625'])['status']);
    }

    public function testFeldTemplateWirdGeprueft(): void
    {
        $id = (int) $this->wert("SELECT id FROM templates WHERE name = 'wikidata_felder' AND aktiv = 1");
        $r = $this->admin()->put('/templates/' . $id, ['inhalt' => '[{"feld": "P18", "typ": "bild", "wert": "x"}]']);
        $this->assertSame(422, $r['status']);
        $this->assertStringContainsString('unbekannter Typ', $r['body']);
    }
}
