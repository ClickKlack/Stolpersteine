<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Audit-Log für Adressdaten: Anlegen (auch implizit über die Verlegeort-Maske), Ändern, Löschen.
 */
final class AdressenAuditApiTest extends ApiTestCase
{
    /** @return list<array{aktion: string, tabelle: string, datensatz_id: int}> */
    private function eintraege(): array
    {
        return array_map(
            static fn(array $z): array => ['aktion' => $z['aktion'], 'tabelle' => $z['tabelle'], 'datensatz_id' => (int) $z['datensatz_id']],
            $this->zeilen("SELECT aktion, tabelle, datensatz_id FROM audit_log WHERE tabelle IN
                ('staedte', 'stadtteile', 'strassen', 'plz', 'adress_lokationen') ORDER BY id")
        );
    }

    public function testEditorLegtAdresseImplizitAn(): void
    {
        Fabrik::stadt();
        $lok = $this->daten($this->editor()->post('/adressen/lokationen', [
            'strasse_name' => 'Neue Straße', 'stadt_name' => 'Magdeburg', 'stadtteil_name' => 'Buckau', 'plz' => '39104',
        ]));
        $tabellen = array_column(array_filter($this->eintraege(), fn($e) => $e['aktion'] === 'INSERT'), 'tabelle');
        $this->assertEqualsCanonicalizing(['strassen', 'stadtteile', 'plz', 'adress_lokationen'], $tabellen, 'Stadt existierte schon');
        $this->assertSame((int) $lok['lokation_id'],
            (int) $this->wert("SELECT datensatz_id FROM audit_log WHERE tabelle = 'adress_lokationen' AND aktion = 'INSERT'"));
        $this->assertStringStartsWith('editor', (string) $this->wert("SELECT benutzer FROM audit_log WHERE tabelle = 'strassen'"));

        // Dieselbe Adresse noch einmal: nichts Neues
        $this->daten($this->editor()->post('/adressen/lokationen', [
            'strasse_name' => 'Neue Straße', 'stadt_name' => 'Magdeburg', 'stadtteil_name' => 'Buckau', 'plz' => '39104',
        ]));
        $this->assertCount(4, $this->eintraege());
    }

    public function testStadtteilwechselEinerLokationWirdProtokolliert(): void
    {
        $alt = Fabrik::stadtteil(['name' => 'Altstadt']);
        $neu = Fabrik::stadtteil(['name' => 'Alte Neustadt']);
        $strasse = Fabrik::strasse();
        $lok = Fabrik::lokation(['strasse_id' => $strasse, 'stadtteil_id' => $alt]);

        $this->daten($this->admin()->put('/adressen/alle-lokationen/' . $lok, ['strasse_id' => $strasse, 'stadtteil_id' => $neu]));
        $this->assertSame([['aktion' => 'UPDATE', 'tabelle' => 'adress_lokationen', 'datensatz_id' => $lok]], $this->eintraege());
        $z = $this->zeile("SELECT altwert, neuwert FROM audit_log WHERE tabelle = 'adress_lokationen'");
        $this->assertSame(['stadtteil_id' => $alt], json_decode($z['altwert'], true));
        $this->assertSame(['stadtteil_id' => $neu], json_decode($z['neuwert'], true));
    }

    public function testStrasseAendernUndLoeschen(): void
    {
        $stadt   = Fabrik::stadt();
        $strasse = Fabrik::strasse(['name' => 'Breiter Weg', 'stadt_id' => $stadt]);
        $admin   = $this->admin();

        $this->daten($admin->put('/adressen/alle-strassen/' . $strasse, [
            'name' => 'Breiter Weg', 'stadt_id' => $stadt, 'wikipedia_name' => 'Breiter Weg (Magdeburg)',
        ]));
        $z = $this->zeile("SELECT neuwert FROM audit_log WHERE tabelle = 'strassen' AND aktion = 'UPDATE'");
        $this->assertSame(['wikipedia_name' => 'Breiter Weg (Magdeburg)'], json_decode($z['neuwert'], true));

        // Löschen verweigert (Lokation hängt daran): kein Eintrag
        $lok = Fabrik::lokation(['strasse_id' => $strasse]);
        $this->assertSame(409, $admin->delete('/adressen/alle-strassen/' . $strasse)['status']);
        $this->assertSame(0, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE aktion = 'DELETE'"));

        $this->daten($admin->delete('/adressen/alle-lokationen/' . $lok));
        $this->daten($admin->delete('/adressen/alle-strassen/' . $strasse));
        $geloescht = $this->zeile("SELECT altwert FROM audit_log WHERE tabelle = 'strassen' AND aktion = 'DELETE'");
        $this->assertSame('Breiter Weg', json_decode($geloescht['altwert'], true)['name']);
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE tabelle = 'adress_lokationen' AND aktion = 'DELETE'"));
    }
}
