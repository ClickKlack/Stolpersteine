<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Änderungsprotokoll GET /audit: nur Admins, Filter, feldweise Aufbereitung, sprechende Namen.
 */
final class AuditApiTest extends ApiTestCase
{
    public function testNurAdminsDuerfenDasProtokollSehen(): void
    {
        foreach (['/audit', '/audit/optionen'] as $pfad) {
            $this->assertSame(401, $this->client()->get($pfad)['status'], "$pfad ohne Anmeldung");
            $this->assertSame(403, $this->editor()->get($pfad)['status'], "$pfad als Editor");
            $this->assertSame(200, $this->admin()->get($pfad)['status'], "$pfad als Admin");
        }
    }

    public function testAenderungFeldweiseMitObjektname(): void
    {
        $person = Fabrik::person(['vorname' => 'Erna', 'nachname' => 'Neumann']);
        $stein  = Fabrik::stein(['person_id' => $person, 'status' => 'neu', 'inschrift' => "HIER WOHNTE\nERNA NEUMANN"]);
        $this->daten($this->editor()->put('/stolpersteine/' . $stein, [
            'person_id' => $person, 'verlegeort_id' => (int) $this->wert('SELECT verlegeort_id FROM stolpersteine WHERE id = ?', [$stein]),
            'inschrift' => "HIER WOHNTE\nERNA NEUMANN\nJG. 1901",
        ]));

        $r = $this->daten($this->admin()->get('/audit?typ=stein'));
        $this->assertSame(1, $r['gesamt']);
        $e = $r['eintraege'][0];
        $this->assertSame('UPDATE', $e['aktion']);
        $this->assertSame('Stolperstein', $e['typ_label']);
        $this->assertStringStartsWith('Erna Neumann', $e['objekt']['name']);
        $this->assertSame(['seite' => 'stolpersteine', 'id' => $stein], $e['objekt']['ziel']);
        $this->assertSame([['feld' => 'inschrift', 'label' => 'Inschrift',
            'alt' => "HIER WOHNTE\nERNA NEUMANN", 'neu' => "HIER WOHNTE\nERNA NEUMANN\nJG. 1901"]], $e['felder']);
    }

    public function testAlteVollzeilenWerdenAufAenderungenReduziert(): void
    {
        // Altbestand: ganze Zeile inkl. Join-Werten und Zeitstempeln
        $this->pdo->prepare("INSERT INTO audit_log (benutzer, aktion, tabelle, datensatz_id, altwert, neuwert) VALUES ('alt', 'UPDATE', 'personen', 9, ?, ?)")
            ->execute([
                json_encode(['id' => 9, 'nachname' => 'Kohn', 'vorname' => 'Max', 'geaendert_am' => '2026-01-01', 'stadtteil' => 'A']),
                json_encode(['id' => 9, 'nachname' => 'Cohn', 'vorname' => 'Max', 'geaendert_am' => '2026-02-01', 'stadtteil' => 'B']),
            ]);
        $e = $this->daten($this->admin()->get('/audit'))['eintraege'][0];
        $this->assertSame(['nachname'], array_column($e['felder'], 'feld'));
        $this->assertSame('Max Kohn', $e['objekt']['name'], 'gelöschte Person: Name aus dem gespeicherten Wert');
        $this->assertFalse($e['objekt']['vorhanden']);
    }

    public function testFilter(): void
    {
        AuditRepository::log('anna', 'INSERT', 'personen', 1, null, ['id' => 1, 'nachname' => 'A']);
        AuditRepository::log('migration-099', 'UPDATE', 'stolpersteine', 2, ['inschrift' => 'X'], ['inschrift' => 'Y']);
        AuditRepository::log('anna', 'URL_CHECK', 'dokumente', 3, null, ['url_status' => 200]);
        AuditRepository::log('anna', 'LOGIN', '', 0);
        $this->pdo->exec("UPDATE audit_log SET tabelle = NULL, datensatz_id = NULL WHERE aktion = 'LOGIN'");
        $this->pdo->exec("UPDATE audit_log SET zeitpunkt = '2026-01-05 10:00:00' WHERE benutzer = 'migration-099'");
        $admin = $this->admin();
        $ids = fn(string $q): array => array_column($this->daten($admin->get('/audit' . $q))['eintraege'], 'aktion');

        $this->assertEqualsCanonicalizing(['INSERT', 'UPDATE'], $ids(''), 'Technisches standardmäßig aus');
        $this->assertCount(3, $ids('?technisch=1&benutzer=anna'), 'die Anmeldung des Test-Admins nicht mitzählen');
        $this->assertSame(['UPDATE'], $ids('?benutzer=migration-099'));
        $this->assertSame(['INSERT'], $ids('?typ=person'));
        $this->assertSame(['URL_CHECK'], $ids('?aktion=url_check'));
        $this->assertSame(['INSERT'], $ids('?von=2026-02-01'));
        $this->assertSame(['UPDATE'], $ids('?bis=2026-01-06'));
        $this->assertSame(['UPDATE'], $ids('?id=2'));
        $this->assertSame(['UPDATE'], $ids('?q=Y'));
        $this->assertSame(['LOGIN'], $ids('?typ=benutzer&technisch=1&benutzer=anna'));
        $this->assertSame(422, $admin->get('/audit?typ=unsinn')['status']);
        $this->assertSame(422, $admin->get('/audit?von=gestern')['status']);

        $optionen = $this->daten($admin->get('/audit/optionen'));
        $system = array_column($optionen['benutzer'], 'system', 'name');
        $this->assertTrue($system['migration-099']);
        $this->assertFalse($system['anna']);
    }

    public function testObjektverlaufNurAdminUndMitZugehoerigen(): void
    {
        $ort    = Fabrik::verlegeort();
        $person = Fabrik::person();
        $stein  = Fabrik::stein(['person_id' => $person, 'verlegeort_id' => $ort]);
        AuditRepository::log('anna', 'UPDATE', 'stolpersteine', $stein, ['inschrift' => 'A'], ['inschrift' => 'B']);
        AuditRepository::log('anna', 'UPDATE', 'personen', $person, ['vorname' => 'A'], ['vorname' => 'B']);
        AuditRepository::log('anna', 'UPDATE', 'verlegeorte', $ort, ['beschreibung' => 'A'], ['beschreibung' => 'B']);
        AuditRepository::log('anna', 'UPDATE', 'personen', $person + 1000, ['vorname' => 'X'], ['vorname' => 'Y']);

        $this->assertSame(403, $this->editor()->get("/audit/objekt/stein/$stein")['status']);
        $this->assertSame(422, $this->admin()->get("/audit/objekt/dokument/1")['status']);
        $admin = $this->admin();
        $tabellen = fn(string $pfad): array => array_column($this->daten($admin->get($pfad))['eintraege'], 'tabelle');
        $this->assertSame(['stolpersteine'], $tabellen("/audit/objekt/stein/$stein"));
        $this->assertSame(['personen', 'stolpersteine'], $tabellen("/audit/objekt/stein/$stein?verbundene=1"));
        $this->assertSame(['personen', 'stolpersteine'], $tabellen("/audit/objekt/person/$person?verbundene=1"), 'neueste zuerst');
        $this->assertSame(['verlegeorte', 'stolpersteine'], $tabellen("/audit/objekt/verlegeort/$ort?verbundene=1"));
    }

    public function testFeldUndStadtteilFilter(): void
    {
        $alt  = Fabrik::stadtteil(['name' => 'Altstadt']);
        $bu   = Fabrik::stadtteil(['name' => 'Buckau']);
        $ortA = Fabrik::verlegeort(['adress_lokation_id' => Fabrik::lokation(['stadtteil_id' => $alt])]);
        $ortB = Fabrik::verlegeort(['adress_lokation_id' => Fabrik::lokation(['stadtteil_id' => $bu])]);
        $pA   = Fabrik::person();
        $sA   = Fabrik::stein(['verlegeort_id' => $ortA, 'person_id' => $pA]);
        $sB   = Fabrik::stein(['verlegeort_id' => $ortB]);
        AuditRepository::log('anna', 'UPDATE', 'stolpersteine', $sA, ['status' => 'validierung'], ['status' => 'freigegeben']);
        AuditRepository::log('anna', 'UPDATE', 'stolpersteine', $sB, ['status' => 'neu'], ['status' => 'validierung']);
        AuditRepository::log('anna', 'UPDATE', 'stolpersteine', $sB, ['inschrift' => 'A'], ['inschrift' => 'B']);
        AuditRepository::log('anna', 'UPDATE', 'personen', $pA, ['vorname' => 'A'], ['vorname' => 'B']);
        // Altbestand: Vollzeile, Status unverändert
        $this->pdo->prepare("INSERT INTO audit_log (benutzer, aktion, tabelle, datensatz_id, altwert, neuwert) VALUES ('alt', 'UPDATE', 'stolpersteine', ?, ?, ?)")
            ->execute([$sA, json_encode(['id' => $sA, 'status' => 'neu', 'pos_x' => 1]), json_encode(['id' => $sA, 'status' => 'neu', 'pos_x' => 2])]);

        $admin = $this->admin();
        $treffer = fn(string $q): array => array_map(
            static fn(array $e): string => $e['tabelle'] . '#' . $e['datensatz_id'],
            $this->daten($admin->get('/audit' . $q))['eintraege']
        );
        $this->assertSame(["stolpersteine#$sB", "stolpersteine#$sA"], $treffer('?feld=status'));
        $this->assertSame(["stolpersteine#$sA"], $treffer('?feld=status&wert=freigegeben'));
        $this->assertSame(["stolpersteine#$sA", "personen#$pA", "stolpersteine#$sA"], $treffer("?stadtteil=$alt"), 'neueste zuerst');
        $this->assertSame(["stolpersteine#$sA"], $treffer("?stadtteil=$alt&feld=status"));
        $this->assertSame(422, $admin->get('/audit?feld=status;DROP')['status']);
        $this->assertNotEmpty($this->daten($admin->get('/audit/optionen'))['felder']);
    }

    public function testWikipediaStichtageNurAdmin(): void
    {
        $this->assertSame(403, $this->editor()->get('/audit/wikipedia-stichtage')['status']);
    }

    public function testSeitenweise(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            AuditRepository::log('anna', 'INSERT', 'personen', $i, null, ['id' => $i]);
        }
        $r = $this->daten($this->admin()->get('/audit?pro_seite=10&seite=2'));
        $this->assertSame(12, $r['gesamt']);
        $this->assertSame([2, 1], array_column($r['eintraege'], 'datensatz_id'));
    }
}
