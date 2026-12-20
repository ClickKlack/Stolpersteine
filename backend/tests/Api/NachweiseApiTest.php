<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Nachweise zu Personen in externen Archiven/Datenbanken: anlegen (Kennung + Linkmuster oder eigene URL),
 * Prüfungen, ändern, löschen, Zugehörigkeit zur Person, Audit-Log, Quellen mit Linkmuster.
 */
final class NachweiseApiTest extends ApiTestCase
{
    private function quelle(?string $muster, string $domain = 'archiv.example'): int
    {
        return Fabrik::einfuegen('quellen', ['domain' => $domain, 'anzeigename' => 'Archiv ' . $domain, 'url_muster' => $muster]);
    }

    public function testAnlegenMitKennungUndMuster(): void
    {
        $c      = $this->editor();
        $person = Fabrik::person();
        $q      = $this->quelle('https://archiv.example/person/de{id}');

        $n = $this->daten($c->post("/personen/{$person}/nachweise", [
            'quelle_id' => $q, 'kennung' => ' 1190427 ', 'angabe' => '1.2.1.1 Deportationsliste', 'oeffentlich' => true, 'notiz' => 'intern',
        ]), 201);
        $this->assertSame('1190427', $n['kennung']);
        $this->assertSame('https://archiv.example/person/de1190427', $n['link']);
        $this->assertSame(1, $n['oeffentlich']);
        $this->assertSame('Archiv archiv.example', $n['quelle_name']);

        $p = $this->daten($c->get("/personen/{$person}"));
        $this->assertCount(1, $p['nachweise']);
        $this->assertSame($n['id'], $p['nachweise'][0]['id']);

        $this->assertSame(409, $c->post("/personen/{$person}/nachweise", ['quelle_id' => $q, 'kennung' => '1190427'])['status'], 'doppelt');
    }

    public function testPruefungen(): void
    {
        $c        = $this->editor();
        $person   = Fabrik::person();
        $mitMuster = $this->quelle('https://archiv.example/{id}');
        $ohne      = $this->quelle(null, 'yad.example');

        $this->assertSame(422, $c->post("/personen/{$person}/nachweise", ['kennung' => '1'])['status'], 'Quelle fehlt');
        $this->assertSame(422, $c->post("/personen/{$person}/nachweise", ['quelle_id' => 99999, 'kennung' => '1'])['status'], 'Quelle unbekannt');
        $this->assertSame(422, $c->post("/personen/{$person}/nachweise", ['quelle_id' => $mitMuster])['status'], 'Kennung fehlt');
        $this->assertSame(422, $c->post("/personen/{$person}/nachweise", ['quelle_id' => $ohne, 'kennung' => '5'])['status'], 'ohne Muster braucht es einen Link');
        $this->assertSame(422, $c->post("/personen/{$person}/nachweise", ['quelle_id' => $ohne, 'url' => 'javascript:alert(1)'])['status']);
        $this->assertSame(404, $c->post('/personen/999999/nachweise', ['quelle_id' => $mitMuster, 'kennung' => '1'])['status']);

        $n = $this->daten($c->post("/personen/{$person}/nachweise", ['quelle_id' => $ohne, 'url' => 'https://yad.example/names/123']), 201);
        $this->assertSame('https://yad.example/names/123', $n['link']);
        $this->assertSame(0, $n['oeffentlich'], 'ohne Angabe nicht öffentlich');
    }

    public function testAendernLoeschenUndAudit(): void
    {
        $c      = $this->editor();
        $person = Fabrik::person();
        $andere = Fabrik::person();
        $q      = $this->quelle('https://archiv.example/{id}');
        $n      = $this->daten($c->post("/personen/{$person}/nachweise", ['quelle_id' => $q, 'kennung' => 'A1', 'oeffentlich' => true]), 201);

        $this->assertSame(404, $c->put("/personen/{$andere}/nachweise/{$n['id']}", ['quelle_id' => $q, 'kennung' => 'X'])['status'], 'fremde Person');

        $neu = $this->daten($c->put("/personen/{$person}/nachweise/{$n['id']}", ['quelle_id' => $q, 'kennung' => 'A2', 'angabe' => 'Kartei', 'oeffentlich' => false]));
        $this->assertSame('https://archiv.example/A2', $neu['link']);
        $this->assertSame(0, $neu['oeffentlich']);

        $audit = $this->pdo->query("SELECT aktion, altwert, neuwert FROM audit_log WHERE tabelle = 'personen_nachweise' ORDER BY id")->fetchAll();
        $this->assertSame(['INSERT', 'UPDATE'], array_column($audit, 'aktion'));
        $diff = json_decode($audit[1]['neuwert'], true);
        $this->assertSame(['kennung', 'angabe', 'oeffentlich'], array_keys($diff), 'nur geänderte Felder, keine mitgeladenen Quellenfelder');

        $this->assertSame(404, $c->delete("/personen/{$andere}/nachweise/{$n['id']}")['status']);
        $this->assertSame(204, $c->delete("/personen/{$person}/nachweise/{$n['id']}")['status']);
        $this->assertSame([], $this->daten($c->get("/personen/{$person}"))['nachweise']);

        // Personenverlauf zeigt auch gelöschte Nachweise
        $verlauf = $this->daten($this->admin()->get("/audit/objekt/person/{$person}"));
        $this->assertSame(3, count(array_filter($verlauf['eintraege'], fn($e) => $e['tabelle'] === 'personen_nachweise')));
    }

    public function testQuelleMitLinkmusterUndLoeschsperre(): void
    {
        $c = $this->editor();
        $this->assertSame(422, $c->post('/website/quellen', ['domain' => 'x.example', 'anzeigename' => 'X', 'url_muster' => 'https://x.example/ohne-platzhalter'])['status']);
        $q = $this->daten($c->post('/website/quellen', ['domain' => 'x.example', 'anzeigename' => 'X', 'url_muster' => 'https://x.example/{id}']), 201);
        $this->assertSame('https://x.example/{id}', $q['url_muster']);

        $this->daten($c->post('/personen/' . Fabrik::person() . '/nachweise', ['quelle_id' => $q['id'], 'kennung' => '7']), 201);
        $liste = $this->daten($c->get('/website/quellen'))['quellen'];
        $this->assertSame(1, (int) array_column($liste, 'nachweise', 'domain')['x.example']);
        $this->assertSame(409, $c->delete('/website/quellen/' . $q['id'])['status'], 'Quelle mit Nachweisen bleibt');
    }
}
