<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Beispieldaten;
use Stolpersteine\Website\Konfig;

/**
 * OSM-Abgleich über die API: nur Admins, Abgleich aus dem gespeicherten Stand,
 * .osm-Datei für ausgewählte Steine. Kein Netzzugriff.
 */
final class OsmApiTest extends ApiTestCase
{
    private array $id;
    private string $stand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id    = Beispieldaten::anlegen();
        $this->stand = Konfig::cacheDir() . '/osm/stand.json';
        @mkdir(dirname($this->stand), 0775, true);
        file_put_contents($this->stand, json_encode([
            'geladen_am' => '2026-12-18T10:00:00+01:00', 'abfrage' => 'test',
            'knoten'     => [['id' => 900000001, 'version' => 2, 'lat' => 52.1301234, 'lon' => 11.6391234,
                              'tags' => ['memorial' => 'stolperstein', 'name' => 'Max Cohn']]],
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->stand);
        parent::tearDown();
    }

    public function testNurAdmins(): void
    {
        $editor = $this->editor();
        $this->assertSame(401, $this->client()->get('/export/osm/diff')['status']);
        $this->assertSame(403, $editor->get('/export/osm/diff')['status']);
        $this->assertSame(401, $this->client()->post('/export/osm/datei', ['stein_ids' => [1]])['status']);
        $this->assertSame(403, $editor->post('/export/osm/datei', ['stein_ids' => [1]])['status']);
    }

    public function testAbgleichAusGespeichertemStand(): void
    {
        $d = $this->daten($this->admin()->get('/export/osm/diff'));
        $this->assertSame(['geladen_am' => '2026-12-18T10:00:00+01:00', 'knoten' => 1], $d['stand']);
        $this->assertSame(1, $d['zusammenfassung']['abgleich']);
        $kategorien = array_column($d['steine'], 'kategorie', 'lokal_id');
        $this->assertSame('abgleich', $kategorien[$this->id['s_cohn_max']]);
        $this->assertSame('neu', $kategorien[$this->id['s_cohn_rosa']]);
    }

    public function testDateiFuerAuswahl(): void
    {
        $r = $this->admin()->post('/export/osm/datei', ['stein_ids' => [$this->id['s_cohn_rosa'], $this->id['s_oelze']], 'fremde_tags' => 'entfernen']);
        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertStringStartsWith('application/xml', $r['header']['content-type']);
        $this->assertStringContainsString('stolpersteine-auswahl.osm', $r['header']['content-disposition']);
        $this->assertSame('2', $r['header']['x-osm-neu']);
        $this->assertSame('0', $r['header']['x-osm-veraltet']);
        $this->assertSame(2, substr_count($r['body'], '<node '));
        $this->assertStringContainsString('Rosa', $r['body']);
    }

    public function testDateiUngueltigeEingaben(): void
    {
        $admin = $this->admin();
        foreach ([[], ['stein_ids' => []], ['stein_ids' => ['1']], ['stein_ids' => [0]], ['stein_ids' => [1], 'fremde_tags' => 'egal']] as $body) {
            $this->assertSame(422, $admin->post('/export/osm/datei', $body)['status'], json_encode($body));
        }
        $this->assertSame(422, $admin->get('/export/osm/datei?fremde_tags=egal')['status']);
    }
}
