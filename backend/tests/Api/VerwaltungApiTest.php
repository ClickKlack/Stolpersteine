<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Beispieldaten;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Templates, Konfiguration, Benutzer, Adressen, Website-Pflege und Export-Endpunkt.
 */
final class VerwaltungApiTest extends ApiTestCase
{
    public function testTemplateAenderungErzeugtNeueVersion(): void
    {
        $alt = $this->zeile("SELECT id, version FROM templates WHERE zielsystem = 'wikipedia' AND name = 'zeile' AND aktiv = 1");
        $this->assertSame(403, $this->editor()->put('/templates/' . $alt['id'], ['inhalt' => 'x'])['status']);
        $admin = $this->admin();
        $this->assertSame(422, $admin->put('/templates/' . $alt['id'], [])['status']);

        $neu = $this->daten($admin->put('/templates/' . $alt['id'], ['inhalt' => '{{Zeile [[PERSON.NACHNAME]]}}']));
        $this->assertSame((int) $alt['version'] + 1, (int) $neu['version']);
        $aktiv = $this->pdo->query("SELECT id FROM templates WHERE zielsystem = 'wikipedia' AND name = 'zeile' AND aktiv = 1")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([(int) $neu['id']], array_map('intval', $aktiv), 'genau eine aktive Version');

        // Audit: schlanker Verweis auf die neue Version (Inhalt steht versioniert in templates);
        // unveränderter Inhalt erzeugt keinen Eintrag
        $insert = $this->zeile("SELECT neuwert FROM audit_log WHERE tabelle = 'templates' AND aktion = 'INSERT' AND datensatz_id = ?", [$neu['id']]);
        $this->assertSame(
            ['name' => 'zeile', 'zielsystem' => 'wikipedia', 'version' => (int) $neu['version'], 'vorgaenger_id' => (int) $alt['id']],
            json_decode($insert['neuwert'], true)
        );
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'templates'"));
        $vorher = (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'templates'");
        $this->daten($admin->put('/templates/' . $neu['id'], ['inhalt' => '{{Zeile [[PERSON.NACHNAME]]}}']));
        $this->assertSame($vorher, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'templates'"));
    }

    public function testKonfiguration(): void
    {
        $this->assertSame(403, $this->editor()->put('/konfiguration', ['website_titel' => 'X'])['status']);
        $admin = $this->admin();
        $this->assertSame(422, $admin->put('/konfiguration', ['gibt_es_nicht' => '1'])['status']);
        $this->assertSame(422, $admin->put('/konfiguration', [])['status']);
        $this->daten($admin->put('/konfiguration', ['website_titel' => '  Neuer Titel  ', 'osm_city_id' => '']));
        $this->assertSame('Neuer Titel', $this->wert("SELECT wert FROM konfiguration WHERE schluessel = 'website_titel'"));
        $this->assertNull($this->wert("SELECT wert FROM konfiguration WHERE schluessel = 'osm_city_id'"));
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'konfiguration'"));
    }

    public function testBenutzerverwaltung(): void
    {
        $admin = $this->angemeldet('admin', 'chefin');
        $this->assertSame(422, $admin->post('/benutzer', ['benutzername' => 'neu'])['status'], 'E-Mail fehlt');

        $r = $admin->post('/benutzer', ['benutzername' => 'neu', 'email' => 'neu@example.org', 'rolle' => 'editor']);
        $this->assertContains($r['status'], [200, 201], $r['body']);
        $this->assertSame(409, $admin->post('/benutzer', ['benutzername' => 'neu', 'email' => 'x@example.org'])['status'], 'doppelt');

        $eigeneId = (int) $this->wert("SELECT id FROM benutzer WHERE benutzername = 'chefin'");
        $this->assertSame(403, $admin->delete('/benutzer/' . $eigeneId)['status'], 'sich selbst löschen geht nicht');
        $neuId = (int) $this->wert("SELECT id FROM benutzer WHERE benutzername = 'neu'");
        $this->assertSame(204, $admin->delete('/benutzer/' . $neuId)['status']);
    }

    public function testAdressenLokationWirdAufgeloestOderAngelegt(): void
    {
        $c = $this->editor();
        $this->assertSame(422, $c->post('/adressen/lokationen', ['stadt_name' => 'Magdeburg'])['status']);
        $body = ['strasse_name' => 'Breiter Weg', 'stadt_name' => 'Magdeburg', 'stadtteil_name' => 'Altstadt', 'plz' => '39104'];
        $a = $this->daten($c->post('/adressen/lokationen', $body));
        $b = $this->daten($c->post('/adressen/lokationen', $body));
        $this->assertSame($a['lokation_id'], $b['lokation_id'], 'gleiche Adresse → gleiche Lokation');

        // Gleiche Straße in anderem Stadtteil = eigene Lokation (Gustav-Adolf-Straße-Fall)
        $c2 = $this->daten($c->post('/adressen/lokationen', ['stadtteil_name' => 'Alte Neustadt'] + $body));
        $this->assertNotSame($a['lokation_id'], $c2['lokation_id']);
        $this->assertSame('Alte Neustadt', $c2['stadtteil_name']);
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM strassen WHERE name = 'Breiter Weg'"));
    }

    public function testStammdatenLoeschenNurAdminUndNurUnbenutzt(): void
    {
        $id = Beispieldaten::anlegen();
        $this->assertSame(403, $this->editor()->delete('/adressen/alle-stadtteile/' . $id['buckau'])['status']);
        $admin = $this->admin();
        $this->assertSame(409, $admin->delete('/adressen/alle-stadtteile/' . $id['buckau'])['status'], 'Stadtteil in Benutzung');
        $leer = Fabrik::stadtteil(['name' => 'Leerer Stadtteil']);
        $this->assertSame(200, $admin->delete('/adressen/alle-stadtteile/' . $leer)['status']);
        $this->assertFalse($this->wert('SELECT id FROM stadtteile WHERE id = ?', [$leer]));
    }

    public function testWebsiteQuellenUndHinweise(): void
    {
        $c = $this->editor();
        $q = $this->daten($c->post('/website/quellen', ['domain' => 'magdeburg.de', 'anzeigename' => 'Landeshauptstadt Magdeburg']), 201);
        $this->assertSame(409, $c->post('/website/quellen', ['domain' => 'magdeburg.de', 'anzeigename' => 'doppelt'])['status']);
        $this->assertNotEmpty($q);

        $hinweis = Fabrik::einfuegen('hinweise', ['text' => 'Tippfehler in der Inschrift']);
        $this->assertSame(422, $c->put('/website/hinweise/' . $hinweis, ['status' => 'kaputt'])['status']);
        $this->daten($c->put('/website/hinweise/' . $hinweis, ['status' => 'erledigt']));
        $this->assertSame('erledigt', $this->wert('SELECT status FROM hinweise WHERE id = ?', [$hinweis]));
    }

    public function testExportEndpunkt(): void
    {
        $id = Beispieldaten::anlegen();
        $this->assertSame(403, $this->editor()->get('/export/wikipedia?stadtteil_id=' . $id['altstadt'])['status']);
        $admin = $this->admin();
        $this->assertSame(422, $admin->get('/export/wikipedia')['status']);
        $this->assertSame(404, $admin->get('/export/wikipedia?stadtteil_id=999999')['status']);

        $r = $this->daten($admin->get('/export/wikipedia?stadtteil_id=' . $id['altstadt']));
        $this->assertSame(4, $r['anzahl']);
        $roh = $admin->get('/export/wikipedia?stadtteil_id=' . $id['altstadt'] . '&raw=1');
        $this->assertStringStartsWith('text/plain', $roh['header']['content-type'] ?? '');
        $this->assertStringContainsString('{{Stolpersteinliste Tabellenzeile', $roh['body']);

        $u = $this->daten($admin->get('/export/wikipedia?uebersicht=1'));
        $this->assertSame(5, $u['anzahl']);
    }

    public function testImportOhneDateiWirdAbgelehnt(): void
    {
        $c = $this->editor();
        foreach (['analyze', 'preview', 'execute'] as $schritt) {
            $this->assertSame(422, $c->anfrage('POST', '/import/' . $schritt, null, ['x' => '1'])['status'], $schritt);
        }
    }

    public function testDashboardZaehlt(): void
    {
        Beispieldaten::anlegen();
        $d = $this->daten($this->editor()->get('/dashboard/statistiken'));
        $this->assertNotEmpty($d);
        $this->assertStringContainsString('freigegeben', json_encode($d));
    }

    public function testOeffentlicheApiZeigtNurFreigegebene(): void
    {
        $id = Beispieldaten::anlegen();
        $c = $this->client();
        $liste = $c->get('/public/stolpersteine');
        $this->assertSame(200, $liste['status']);
        $this->assertStringNotContainsString('Verborgen', $liste['body']);
        $this->assertSame(404, $c->get('/public/stolpersteine/' . $id['s_verborgen'])['status']);
        $this->assertSame(200, $c->get('/public/stolpersteine/' . $id['s_cohn_max'])['status']);
    }
}
