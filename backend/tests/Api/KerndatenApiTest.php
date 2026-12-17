<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Personen, Stolpersteine und Verlegeorte über die REST-API:
 * Pflichtfelder, Freigabe-Regel, Rechte, Löschsperren, Audit-Log, Suchindex, Raster und Lageplan.
 */
final class KerndatenApiTest extends ApiTestCase
{
    // ── Personen ─────────────────────────────────────────────────────────

    public function testPersonAnlegenAendernMitAudit(): void
    {
        $c = $this->editor();
        $this->assertSame(422, $c->post('/personen', ['vorname' => 'Ohne'])['status'], 'Nachname ist Pflicht');

        $p = $this->daten($c->post('/personen', ['vorname' => 'Erna', 'nachname' => 'Neu', 'titel' => 'Dr.']), 201);
        $this->assertSame('Neu', $p['nachname']);
        $this->assertSame('validierung', $p['status'], 'neue Personen starten in Validierung');

        $neu = $this->daten($c->put('/personen/' . $p['id'], ['vorname' => 'Erna', 'nachname' => 'Neumann', 'status' => 'ok']));
        $this->assertSame('Neumann', $neu['nachname']);

        $audit = $this->zeile("SELECT altwert, neuwert FROM audit_log WHERE tabelle = 'personen' AND aktion = 'UPDATE' AND datensatz_id = ?", [$p['id']]);
        $this->assertNotNull($audit);
        $this->assertSame('Neu', json_decode($audit['altwert'], true)['nachname']);
        $this->assertSame('Neumann', json_decode($audit['neuwert'], true)['nachname']);
        $this->assertEqualsCanonicalizing(['nachname', 'status', 'titel'], array_keys(json_decode($audit['neuwert'], true)),
            'UPDATE speichert nur die geänderten fachlichen Felder');

        // Erneutes Speichern ohne Änderung erzeugt keinen Eintrag
        $this->daten($c->put('/personen/' . $p['id'], ['vorname' => 'Erna', 'nachname' => 'Neumann', 'status' => 'ok']));
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'personen' AND aktion = 'UPDATE' AND datensatz_id = ?", [$p['id']]));

        $this->assertSame(404, $c->get('/personen/999999')['status']);
    }

    public function testPersonLoeschen(): void
    {
        $mitStein = Fabrik::person();
        Fabrik::stein(['person_id' => $mitStein]);
        $ohneStein = Fabrik::person();

        $this->assertSame(403, $this->editor()->delete('/personen/' . $ohneStein)['status'], 'nur Admin darf löschen');
        $admin = $this->admin();
        $this->assertSame(409, $admin->delete('/personen/' . $mitStein)['status'], 'Person mit Stein ist geschützt');
        $this->assertSame(204, $admin->delete('/personen/' . $ohneStein)['status']);
        $this->assertFalse($this->wert('SELECT id FROM personen WHERE id = ?', [$ohneStein]));
    }

    // ── Stolpersteine ────────────────────────────────────────────────────

    public function testSteinAnlegenPflichtfelderUndSuchindex(): void
    {
        $c   = $this->editor();
        $ort = Fabrik::verlegeort();
        $person = Fabrik::person(['nachname' => 'Suchbar']);

        $this->assertSame(422, $c->post('/stolpersteine', ['verlegeort_id' => $ort])['status']);
        $this->assertSame(422, $c->post('/stolpersteine', ['person_id' => $person])['status']);

        $s = $this->daten($c->post('/stolpersteine', [
            'person_id' => $person, 'verlegeort_id' => $ort, 'inschrift' => "HIER WOHNTE\nX SUCHBAR",
        ]), 201);
        $this->assertSame('neu', $s['status']);
        $this->assertStringContainsString('Suchbar', (string) $this->wert('SELECT personen_anteil FROM suchindex WHERE stolperstein_id = ?', [$s['id']]));
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'stolpersteine' AND aktion = 'INSERT' AND datensatz_id = ?", [$s['id']]));

        // INSERT: vollständige eigene Zeile, aber keine mitgeladenen Werte anderer Tabellen
        $insert = json_decode((string) $this->wert("SELECT neuwert FROM audit_log WHERE tabelle = 'stolpersteine' AND aktion = 'INSERT' AND datensatz_id = ?", [$s['id']]), true);
        $this->assertSame("HIER WOHNTE\nX SUCHBAR", $insert['inschrift']);
        $this->assertArrayHasKey('geaendert_am', $insert);
        foreach (['nachname', 'vorname', 'strasse_aktuell', 'stadtteil', 'personen'] as $fremd) {
            $this->assertArrayNotHasKey($fremd, $insert);
        }

        // UPDATE: nur die Inschrift; unverändertes Speichern bleibt ohne Eintrag
        $body = ['person_id' => $person, 'verlegeort_id' => $ort, 'inschrift' => "HIER WOHNTE\nX SUCHBAR\nJG. 1900"];
        $this->daten($c->put('/stolpersteine/' . $s['id'], $body));
        $this->daten($c->put('/stolpersteine/' . $s['id'], $body));
        $updates = $this->zeilen("SELECT altwert, neuwert FROM audit_log WHERE tabelle = 'stolpersteine' AND aktion = 'UPDATE' AND datensatz_id = ?", [$s['id']]);
        $this->assertCount(1, $updates);
        $this->assertSame(['inschrift' => "HIER WOHNTE\nX SUCHBAR"], json_decode($updates[0]['altwert'], true));
        $this->assertSame(['inschrift' => "HIER WOHNTE\nX SUCHBAR\nJG. 1900"], json_decode($updates[0]['neuwert'], true));
    }

    public function testFreigabeNurWennPersonUndOrtOk(): void
    {
        $c      = $this->editor();
        $ort    = Fabrik::verlegeort(['status' => 'ok']);
        $person = Fabrik::person(['status' => 'validierung']);
        $stein  = Fabrik::stein(['person_id' => $person, 'verlegeort_id' => $ort, 'status' => 'validierung']);

        $body = ['person_id' => $person, 'verlegeort_id' => $ort, 'status' => 'freigegeben'];
        $r = $c->put('/stolpersteine/' . $stein, $body);
        $this->assertSame(422, $r['status'], 'Person noch in Validierung');
        $this->assertSame('validierung', $this->wert('SELECT status FROM stolpersteine WHERE id = ?', [$stein]));

        $this->pdo->exec("UPDATE personen SET status = 'ok' WHERE id = {$person}");
        $neu = $this->daten($c->put('/stolpersteine/' . $stein, $body));
        $this->assertSame('freigegeben', $neu['status']);

        // Zurück in Validierung geht immer
        $this->pdo->exec("UPDATE verlegeorte SET status = 'validierung' WHERE id = {$ort}");
        $this->daten($c->put('/stolpersteine/' . $stein, ['status' => 'validierung'] + $body));
    }

    public function testSteinLoeschenNurAdmin(): void
    {
        $stein = Fabrik::stein();
        $this->assertSame(403, $this->editor()->delete('/stolpersteine/' . $stein)['status']);
        $this->assertSame(204, $this->admin()->delete('/stolpersteine/' . $stein)['status']);
        $this->assertSame(404, $this->admin()->get('/stolpersteine/' . $stein)['status']);
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE aktion = 'DELETE' AND tabelle = 'stolpersteine'"));
    }

    public function testSteinlisteFiltert(): void
    {
        $ort = Fabrik::verlegeort();
        Fabrik::stein(['verlegeort_id' => $ort, 'status' => 'freigegeben']);
        Fabrik::stein(['verlegeort_id' => $ort, 'status' => 'validierung']);
        Fabrik::stein(['status' => 'validierung']);

        $c = $this->editor();
        $this->assertCount(3, $this->daten($c->get('/stolpersteine')));
        $this->assertCount(2, $this->daten($c->get('/stolpersteine?status=validierung')));
        $this->assertCount(2, $this->daten($c->get('/stolpersteine?verlegeort_id=' . $ort)));
    }

    // ── Verlegeorte ──────────────────────────────────────────────────────

    public function testVerlegeortInValidierungSetztSteineZurueck(): void
    {
        $ort = Fabrik::verlegeort(['status' => 'ok']);
        $a = Fabrik::stein(['verlegeort_id' => $ort, 'status' => 'freigegeben']);
        $b = Fabrik::stein(['verlegeort_id' => $ort, 'status' => 'freigegeben']);
        $fremd = Fabrik::stein(['status' => 'freigegeben']);

        $this->daten($this->editor()->put('/verlegeorte/' . $ort, ['hausnummer_aktuell' => '1', 'status' => 'validierung']));
        $this->assertSame(['validierung', 'validierung'], $this->pdo->query("SELECT status FROM stolpersteine WHERE id IN ({$a}, {$b})")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame('freigegeben', $this->wert('SELECT status FROM stolpersteine WHERE id = ?', [$fremd]));
    }

    public function testVerlegeortSucheKombiniertStrasseHausnummerBeschreibung(): void
    {
        $lok = Fabrik::lokation(['strasse_id' => Fabrik::strasse(['name' => 'Otto-von-Guericke-Straße'])]);
        $kirche = Fabrik::verlegeort(['adress_lokation_id' => $lok, 'hausnummer_aktuell' => '12', 'beschreibung' => 'vor der Kirche']);
        $schule = Fabrik::verlegeort(['adress_lokation_id' => $lok, 'hausnummer_aktuell' => '7b', 'bemerkung_historisch' => 'ehemals Schule']);
        Fabrik::verlegeort(['adress_lokation_id' => $lok, 'hausnummer_aktuell' => '17']);
        Fabrik::verlegeort(['beschreibung' => 'Kirche an anderer Straße']);

        $c = $this->editor();
        $ids = fn(string $q) => array_column($this->daten($c->get('/verlegeorte?q=' . rawurlencode($q))), 'id');
        $this->assertCount(3, $ids('Guericke'));
        $this->assertSame([$kirche], $ids('Guericke Kirche'));
        $this->assertSame([$schule], $ids('guericke 7'));
        $this->assertSame([$schule], $ids('Guericke Schule'));
    }

    public function testVerlegeortLoeschen(): void
    {
        $mitStein = Fabrik::verlegeort();
        Fabrik::stein(['verlegeort_id' => $mitStein]);
        $leer = Fabrik::verlegeort();

        $this->assertSame(403, $this->editor()->delete('/verlegeorte/' . $leer)['status']);
        $admin = $this->admin();
        $this->assertSame(409, $admin->delete('/verlegeorte/' . $mitStein)['status']);
        $this->assertSame(204, $admin->delete('/verlegeorte/' . $leer)['status']);
    }

    public function testRasterPruefung(): void
    {
        $ort = Fabrik::verlegeort(['grid_n' => 2, 'grid_m' => 1]);
        $a = Fabrik::stein(['verlegeort_id' => $ort]);
        $b = Fabrik::stein(['verlegeort_id' => $ort]);
        $fremd = Fabrik::stein();
        $c = $this->editor();

        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/raster", ['steine' => [['id' => $fremd, 'pos_x' => 1, 'pos_y' => 1]]])['status'], 'fremder Stein');
        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/raster", ['steine' => [['id' => $a, 'pos_x' => 3, 'pos_y' => 1]]])['status'], 'außerhalb');
        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/raster", ['steine' => [
            ['id' => $a, 'pos_x' => 1, 'pos_y' => 1], ['id' => $b, 'pos_x' => 1, 'pos_y' => 1],
        ]])['status'], 'doppelt belegt');
        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/raster", ['steine' => [['id' => $a, 'pos_x' => 1]]])['status'], 'nur x');

        $this->daten($c->put("/verlegeorte/{$ort}/raster", ['steine' => [
            ['id' => $a, 'pos_x' => 2, 'pos_y' => 1], ['id' => $b, 'pos_x' => 1, 'pos_y' => 1],
        ]]));
        $this->assertSame(['2/1', '1/1'], $this->pdo->query("SELECT CONCAT(pos_x, '/', pos_y) FROM stolpersteine WHERE id IN ({$a}, {$b}) ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testLageplanPrueftAbstand(): void
    {
        $ort = Fabrik::verlegeort(['lat' => 52.13, 'lon' => 11.63]);
        $a = Fabrik::stein(['verlegeort_id' => $ort]);
        $c = $this->editor();

        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/lageplan", ['steine' => [['id' => $a, 'lat' => 52.14, 'lon' => 11.63]]])['status'], '1 km weg');
        $this->assertSame(422, $c->put("/verlegeorte/{$ort}/lageplan", ['drehung' => 'x', 'steine' => []])['status']);

        $this->daten($c->put("/verlegeorte/{$ort}/lageplan", ['drehung' => 370, 'steine' => [['id' => $a, 'lat' => 52.13001, 'lon' => 11.63001]]]));
        $this->assertEqualsWithDelta(52.13001, (float) $this->wert('SELECT lat_override FROM stolpersteine WHERE id = ?', [$a]), 1e-7);
        $this->assertEqualsWithDelta(10.0, (float) $this->wert('SELECT lageplan_drehung FROM verlegeorte WHERE id = ?', [$ort]), 1e-6, 'Drehung wird auf 0–360° normiert');
    }
}
