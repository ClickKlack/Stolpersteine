<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration\Website;

use Stolpersteine\Tests\Support\WebsiteTestCase;

/**
 * Öffentliche Website: Seiten antworten, zeigen nur freigegebene Steine und
 * leiten auf kanonische Adressen um.
 */
final class WebsiteSeitenTest extends WebsiteTestCase
{
    public function testStartseite(): void
    {
        $html = $this->seite('/');
        $this->assertStringContainsString('Stolpersteine in Magdeburg', $html);
        $this->assertStringNotContainsString('Verborgen', $html);
    }

    public function testStadtteile(): void
    {
        $html = $this->seite('/stadtteile');
        foreach (['Altstadt', 'Buckau', 'Westerhüsen'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        $altstadt = $this->seite('/stadtteil/altstadt');
        $this->assertStringContainsString('Cohn', $altstadt);
        $this->assertStringNotContainsString('Verborgen', $altstadt);
        $this->seite('/stadtteil/gibt-es-nicht', 404);
    }

    public function testPersonenregisterNurFreigegebene(): void
    {
        $html = $this->seite('/personen');
        foreach (['Abel', 'Brandt', 'Cohn', 'Ölze', 'West'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        $this->assertStringNotContainsString('Verborgen', $html);
    }

    public function testListenOrteUndSteine(): void
    {
        $this->assertStringContainsString('Breiter Weg', $this->seite('/orte'));
        $steine = $this->seite('/steine');
        $this->assertStringContainsString('Cohn', $steine);
        $this->assertStringNotContainsString('Verborgen', $steine);
    }

    public function testStolperschwelleBisPhase2cUnsichtbar(): void
    {
        $this->seite('/stein/' . $this->id['s_schwelle'] . '-israelitisches-altenheim', 404);
        foreach (['/', '/steine', '/personen', '/stadtteil/altstadt'] as $pfad) {
            $this->assertStringNotContainsString('Altenheim', $this->seite($pfad), $pfad);
        }
        $this->assertStringNotContainsString('Hans', $this->seite('/personen'), 'nur auf der Schwelle genannt');
    }

    public function testSteinseite(): void
    {
        $id   = $this->id['s_cohn_max'];
        $html = $this->seite("/stein/{$id}-dr-max-cohn");
        $this->assertStringContainsString('THERESIENSTADT', $html);
        $this->assertStringContainsString('Breiter Weg', $html);
    }

    public function testSteinseiteLeitetAufKanonischenSlugUm(): void
    {
        $id = $this->id['s_cohn_max'];
        $r  = $this->web->get("/stein/{$id}-falscher-name");
        $this->assertSame(301, $r['status']);
        $this->assertStringEndsWith("/stein/{$id}-dr-max-cohn", $r['header']['location'] ?? '');
    }

    public function testNichtFreigegebenerSteinIst404(): void
    {
        $this->seite('/stein/' . $this->id['s_verborgen'], 404);

        // Gegenprobe: nach Freigabe sichtbar (Cache wird über den Datenstand ungültig)
        $this->pdo->exec("UPDATE stolpersteine SET status = 'freigegeben', geaendert_am = NOW() + INTERVAL 1 SECOND WHERE id = " . $this->id['s_verborgen']);
        $this->assertStringContainsString('VERA VERBORGEN', $this->seite('/stein/' . $this->id['s_verborgen'] . '-vera-verborgen'));
        $this->assertStringContainsString('Verborgen', $this->seite('/personen'));
    }

    public function testPersonLeitetAufStein(): void
    {
        $r = $this->web->get('/person/' . $this->id['p_cohn_rosa']);
        $this->assertContains($r['status'], [301, 302]);
        $this->assertStringContainsString('/stein/' . $this->id['s_cohn_rosa'], $r['header']['location'] ?? '');
    }

    public function testOrtseite(): void
    {
        $html = $this->seite('/ort/' . $this->id['ort_breiter_weg'] . '-breiter-weg-12');
        $this->assertStringContainsString('Cohn', $html);
        $this->assertStringNotContainsString('Verborgen', $html);
    }

    public function testSuche(): void
    {
        $this->assertStringContainsString('Cohn', $this->seite('/suche?q=Cohn'));
        $this->assertStringNotContainsString('/stein/' . $this->id['s_verborgen'], $this->seite('/suche?q=Verborgen'));
    }

    public function testKartenDatenNurFreigegeben(): void
    {
        $r = $this->web->get('/daten/karte.json');
        $this->assertSame(200, $r['status']);
        $this->assertIsArray($r['json']);
        $this->assertStringNotContainsString('Verborgen', $r['body']);
        $this->assertStringContainsString('Cohn', $r['body']);
    }

    public function testSitemap(): void
    {
        $xml = $this->seite('/sitemap.xml');
        $this->assertStringContainsString('/stein/' . $this->id['s_cohn_max'], $xml);
        $this->assertStringNotContainsString('/stein/' . $this->id['s_verborgen'] . '-', $xml);
    }

    public function testInfoSeiten(): void
    {
        foreach (['/karte', '/quellen', '/ueber', '/impressum', '/datenschutz', '/hinweis', '/robots.txt'] as $pfad) {
            $this->seite($pfad);
        }
    }

    public function testUnbekannteSeiteUndSchraegstrich(): void
    {
        $this->seite('/gibt-es-nicht', 404);
        $r = $this->web->get('/personen/');
        $this->assertSame(301, $r['status']);
        $this->assertStringEndsWith('/personen', $r['header']['location'] ?? '');
    }

    public function testSeitenCache(): void
    {
        $this->seite('/stadtteile');
        $r = $this->web->get('/stadtteile');
        $this->assertSame('HIT', $r['header']['x-cache'] ?? null);
    }

    public function testHinweisOhneGueltigeZeitmarkeWirdNichtGespeichert(): void
    {
        $r = $this->web->anfrage('POST', '/hinweis', 'text=Testhinweis+mit+genug+Text&zeitmarke=kaputt', null, ['Content-Type: application/x-www-form-urlencoded']);
        $this->assertContains($r['status'], [200, 400, 422, 429]);
        $this->assertSame(0, (int) $this->wert('SELECT COUNT(*) FROM hinweise'));
    }
}
