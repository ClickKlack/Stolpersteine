<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Stolperschwellen über die REST-API: Typ-Validierung, Freigabe nur über den Ort,
 * genannte Personen (verknüpfen, sortieren, lösen), Löschsperre, Liste/Filter, Suche, Dashboard.
 */
final class SchwellenApiTest extends ApiTestCase
{
    private function schwelleAnlegen(array $felder = []): array
    {
        return $this->daten($this->editor()->post('/stolpersteine', $felder + [
            'typ'           => 'schwelle',
            'verlegeort_id' => Fabrik::verlegeort(),
            'bezeichnung'   => 'Israelitisches Altenheim',
            'beschreibung'  => "Altenheim der [[Synagogengemeinde]]\r\nbis 1942",
            'anzahl_personen' => '30',
            'raster_breite' => 2,
            'inschrift'     => "AUS DIESEM HAUS\nWURDEN 30 MENSCHEN DEPORTIERT",
        ]), 201);
    }

    public function testSchwelleAnlegenOhnePerson(): void
    {
        $c   = $this->editor();
        $ort = Fabrik::verlegeort();
        $this->assertSame(422, $c->post('/stolpersteine', ['typ' => 'schwelle', 'verlegeort_id' => $ort])['status'], 'Bezeichnung ist Pflicht');
        $this->assertSame(422, $c->post('/stolpersteine', ['typ' => 'schwelle', 'verlegeort_id' => $ort, 'bezeichnung' => 'X', 'anzahl_personen' => 'viele'])['status']);
        $this->assertSame(422, $c->post('/stolpersteine', ['typ' => 'tafel', 'verlegeort_id' => $ort, 'person_id' => Fabrik::person()])['status']);

        $s = $this->schwelleAnlegen(['person_id' => Fabrik::person()]);
        $this->assertSame('schwelle', $s['typ']);
        $this->assertNull($s['person_id'], 'eine Schwelle hat keine Hauptperson');
        $this->assertSame('Israelitisches Altenheim', $s['bezeichnung']);
        $this->assertSame("Altenheim der [[Synagogengemeinde]]\nbis 1942", $s['beschreibung']);
        $this->assertSame(30, (int) $s['anzahl_personen']);
        $this->assertSame(2, (int) $s['raster_breite']);
        $this->assertSame(422, $c->post('/stolpersteine', ['typ' => 'schwelle', 'verlegeort_id' => $ort, 'bezeichnung' => 'X', 'raster_breite' => 13])['status']);
        $this->assertSame(422, $c->post('/stolpersteine', ['typ' => 'schwelle', 'verlegeort_id' => $ort, 'bezeichnung' => 'X', 'raster_breite' => 0])['status']);
        $this->assertSame([], $s['personen']);
        $this->assertSame('neu', $s['status']);
    }

    public function testSteinBleibtSteinUndBrauchtPerson(): void
    {
        $c = $this->editor();
        $this->assertSame(422, $c->post('/stolpersteine', ['verlegeort_id' => Fabrik::verlegeort()])['status']);
        $s = $this->daten($c->post('/stolpersteine', [
            'person_id' => Fabrik::person(), 'verlegeort_id' => Fabrik::verlegeort(), 'bezeichnung' => 'wird ignoriert', 'raster_breite' => 3,
        ]), 201);
        $this->assertSame('stein', $s['typ']);
        $this->assertNull($s['bezeichnung'], 'Schwellenfelder bleiben bei Steinen leer');
        $this->assertNull($s['raster_breite']);
    }

    public function testFreigabePrueftNurDenOrt(): void
    {
        $c   = $this->editor();
        $ort = Fabrik::verlegeort(['status' => 'validierung']);
        $s   = $this->schwelleAnlegen(['verlegeort_id' => $ort]);
        // genannte Person in Validierung blockiert nicht
        $c->post("/stolpersteine/{$s['id']}/personen", ['person_id' => Fabrik::person(['status' => 'validierung'])]);

        // „Neu“ und „In Validierung“ lassen sich immer speichern
        foreach (['neu', 'validierung'] as $status) {
            $this->assertSame($status, $this->daten($c->put("/stolpersteine/{$s['id']}",
                ['typ' => 'schwelle', 'verlegeort_id' => $ort, 'bezeichnung' => $s['bezeichnung'], 'status' => $status]))['status']);
        }

        $body = ['typ' => 'schwelle', 'verlegeort_id' => $ort, 'bezeichnung' => $s['bezeichnung'], 'status' => 'freigegeben'];
        $r = $c->put("/stolpersteine/{$s['id']}", $body);
        $this->assertSame(422, $r['status']);
        $this->assertStringContainsString('Verlegeort', $r['json']['error'] ?? $r['body']);

        $this->pdo->prepare("UPDATE verlegeorte SET status = 'ok' WHERE id = ?")->execute([$ort]);
        $this->assertSame('freigegeben', $this->daten($c->put("/stolpersteine/{$s['id']}", $body))['status']);
    }

    public function testPersonenVerknuepfenSortierenLoesen(): void
    {
        $c = $this->editor();
        $s = $this->schwelleAnlegen();
        $a = Fabrik::person(['nachname' => 'Anders']);
        $b = Fabrik::person(['nachname' => 'Berg']);

        $this->assertSame(422, $c->post("/stolpersteine/{$s['id']}/personen", ['person_id' => 999999])['status']);
        $c->post("/stolpersteine/{$s['id']}/personen", ['person_id' => $a]);
        $liste = $this->daten($c->post("/stolpersteine/{$s['id']}/personen", ['person_id' => $b, 'bemerkung' => 'Heimleiter']));
        $this->assertSame([$a, $b], array_map('intval', array_column($liste, 'person_id')));

        // erneut verknüpfen = Bemerkung ändern, keine Dublette
        $liste = $this->daten($c->post("/stolpersteine/{$s['id']}/personen", ['person_id' => $a, 'bemerkung' => 'Köchin']));
        $this->assertCount(2, $liste);
        $this->assertSame('Köchin', $liste[0]['bemerkung']);

        $liste = $this->daten($c->put("/stolpersteine/{$s['id']}/personen/reihenfolge", ['person_ids' => [$b]]));
        $this->assertSame([$b, $a], array_map('intval', array_column($liste, 'person_id')), 'nicht genannte rücken nach hinten');

        $voll = $this->daten($c->get("/stolpersteine/{$s['id']}"));
        $this->assertSame('Berg', $voll['personen'][0]['nachname']);

        $this->assertSame(404, $c->delete("/stolpersteine/{$s['id']}/personen/999999")['status']);
        $liste = $this->daten($c->delete("/stolpersteine/{$s['id']}/personen/{$b}"));
        $this->assertSame([$a], array_map('intval', array_column($liste, 'person_id')));

        $audit = $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'stolperstein_personen' AND datensatz_id = ?", [$s['id']]);
        $this->assertSame(5, (int) $audit);
    }

    public function testPersonenNurBeiSchwellen(): void
    {
        $stein = Fabrik::stein();
        $this->assertSame(422, $this->editor()->post("/stolpersteine/{$stein}/personen", ['person_id' => Fabrik::person()])['status']);
        $this->assertSame(404, $this->editor()->post('/stolpersteine/999999/personen', ['person_id' => Fabrik::person()])['status']);
    }

    public function testTypwechselMitPersonenAbgelehnt(): void
    {
        $c = $this->editor();
        $s = $this->schwelleAnlegen();
        $p = Fabrik::person();
        $c->post("/stolpersteine/{$s['id']}/personen", ['person_id' => $p]);
        $r = $c->put("/stolpersteine/{$s['id']}", ['typ' => 'stein', 'person_id' => $p, 'verlegeort_id' => $s['verlegeort_id']]);
        $this->assertSame(422, $r['status']);
    }

    public function testPersonAufSchwelleIstGeschuetztUndSiehtIhreSchwellen(): void
    {
        $p = Fabrik::person();
        $s = Fabrik::schwelle(['bezeichnung' => 'Jüdisches Krankenhaus'], [$p]);

        $person = $this->daten($this->editor()->get("/personen/{$p}"));
        $this->assertSame('Jüdisches Krankenhaus', $person['schwellen'][0]['bezeichnung']);
        $this->assertSame($s, (int) $person['schwellen'][0]['id']);

        $liste = $this->daten($this->editor()->get('/personen'));
        $zeile = array_values(array_filter($liste, fn($z) => (int) $z['id'] === $p))[0];
        $this->assertSame(1, (int) $zeile['schwellen_anzahl']);
        $this->assertSame(0, (int) $zeile['stolpersteine_anzahl']);

        $r = $this->admin()->delete("/personen/{$p}");
        $this->assertSame(409, $r['status']);
    }

    public function testRasterBelegtSchwellenbreite(): void
    {
        // Landgericht: 7 Steine in Zeile 2, Platte (Breite 2) in Zeile 1 ab Spalte 3
        $ort = Fabrik::verlegeort(['grid_n' => 7, 'grid_m' => 2]);
        $sw  = Fabrik::schwelle(['verlegeort_id' => $ort, 'raster_breite' => 2]);
        $st  = Fabrik::stein(['verlegeort_id' => $ort]);
        $c   = $this->editor();

        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/raster", ['steine' => [
            ['id' => $sw, 'pos_x' => 3, 'pos_y' => 1], ['id' => $st, 'pos_x' => 4, 'pos_y' => 1],
        ]])['status'], 'Spalte 4 ist von der Schwelle überdeckt');
        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/raster", ['steine' => [['id' => $sw, 'pos_x' => 7, 'pos_y' => 1]]])['status'],
            'ragt über das Raster hinaus');

        $this->daten($c->put("/verlegeorte/{$ort}/raster", ['steine' => [
            ['id' => $sw, 'pos_x' => 3, 'pos_y' => 1], ['id' => $st, 'pos_x' => 5, 'pos_y' => 1],
        ]]));
        $this->assertSame('3/1', $this->wert("SELECT CONCAT(pos_x, '/', pos_y) FROM stolpersteine WHERE id = ?", [$sw]));

        // ohne Breite gilt der Standard (8) – passt nicht in 7 Spalten
        $breit = Fabrik::schwelle(['verlegeort_id' => $ort]);
        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/raster", ['steine' => [['id' => $breit, 'pos_x' => 1, 'pos_y' => 2]]])['status']);
    }

    public function testListeFilterSucheUndDashboard(): void
    {
        $c = $this->editor();
        Fabrik::stein(['person_id' => Fabrik::person(['nachname' => 'Aaron'])]);
        $s = Fabrik::schwelle(['bezeichnung' => 'Zentralheim'], [Fabrik::person(['vorname' => 'Lotte', 'nachname' => 'Genannt'])]);

        $alle = $this->daten($c->get('/stolpersteine'));
        $this->assertCount(2, $alle);
        $schwellen = $this->daten($c->get('/stolpersteine?typ=schwelle'));
        $this->assertSame([$s], array_map('intval', array_column($schwellen, 'id')));
        $this->assertSame(1, (int) $schwellen[0]['personen_anzahl']);
        $this->assertCount(1, $this->daten($c->get('/stolpersteine?typ=stein')));

        // Namenssuche: Bezeichnung und genannte Personen
        $this->assertSame([$s], array_map('intval', array_column($this->daten($c->get('/stolpersteine?name=Zentral')), 'id')));
        $this->assertSame([$s], array_map('intval', array_column($this->daten($c->get('/stolpersteine?name=Lotte%20Genannt')), 'id')));

        // Volltextsuche über den Suchindex (Index wird beim Speichern über die API aufgebaut)
        $c->put("/stolpersteine/{$s}", ['typ' => 'schwelle', 'bezeichnung' => 'Zentralheim', 'verlegeort_id' => $this->wert('SELECT verlegeort_id FROM stolpersteine WHERE id = ?', [$s])]);
        $treffer = $this->daten($c->get('/suche?q=Genannt'));
        $this->assertContains($s, array_map('intval', array_column($treffer["daten"], 'id')));

        $dash = $this->daten($c->get("/dashboard/statistiken"));
        $this->assertSame(['stein' => 1, 'schwelle' => 1], $dash['stolpersteine']['typ']);
        $stadtteile = $dash['stolpersteine']['stadtteile'];
        $this->assertNotEmpty($stadtteile);
        $this->assertSame(2, array_sum(array_map(fn($st) => array_sum($st['typ']), $stadtteile)), 'Typ auch je Stadtteil');
    }
}
