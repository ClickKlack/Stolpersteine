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

    public function testHauptmenueLeisteUndAufklappmenue(): void
    {
        $html = $this->seite('/stadtteile');
        $this->assertSame(1, substr_count($html, 'class="menue menue-leiste"'));
        $this->assertSame(1, substr_count($html, '<details class="menue-aufklapp">'), 'Handy-Menü ohne JavaScript (details/summary)');
        $this->assertSame(2, substr_count($html, '<a href="/stadtteile" aria-current="page">'), 'aktiver Punkt in beiden Menüs');
        $this->assertSame(2, substr_count($html, '<a href="/personen">'));
        $this->assertStringContainsString('<a href="/stadtteile" aria-current="page">', $this->seite('/stadtteil/altstadt'), 'Unterseiten markieren ihren Bereich');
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

    public function testSprungleistenUeberLangenListen(): void
    {
        // Personen: festes Alphabet A–Z, Buchstaben ohne Namen ausgegraut, Abschnitte mit Sprungschlüssel
        $html = $this->seite('/personen');
        $this->assertSame(1, substr_count($html, '<nav class="sprungleiste sprungleiste-alphabet" aria-label="Namen nach Anfangsbuchstaben">'));
        $this->assertStringContainsString('<a href="#buchstabe-C" data-sprung="C">C</a>', $html);
        $this->assertStringContainsString('<section class="register" id="buchstabe-C" data-sprung="C">', $html);
        $this->assertStringContainsString('<li class="leer" aria-hidden="true"><span>Q</span></li>', $html);
        $this->assertSame(26, preg_match_all('/<li(?: class="leer"[^>]*)?>\s*<(?:a|span)[^>]*>[A-Z]</', $html));

        // Verlegeorte nach Stadtteil: Stadtteilnamen; nach Straße: Buchstaben
        $orte = $this->seite('/orte');
        $this->assertStringContainsString('<a href="#stadtteil-altstadt" data-sprung="altstadt">Altstadt</a>', $orte);
        $this->assertStringContainsString('<section class="strasse" id="stadtteil-altstadt" data-sprung="altstadt">', $orte);
        $this->assertStringContainsString('<a href="#buchstabe-B" data-sprung="B">B</a>', $this->seite('/orte?nach=strasse'));

        // Stadtteil mit wenigen Straßen: keine Leiste, aber Sprungziele je Straße
        $altstadt = $this->seite('/stadtteil/altstadt');
        $this->assertStringNotContainsString('class="sprungleiste', $altstadt);
        $this->assertStringContainsString('id="strasse-breiter-weg" data-sprung="B"', $altstadt);

        // „Nach oben“ auf jeder Seite, ohne JavaScript verborgen
        $this->assertStringContainsString('<a class="nach-oben" href="#" hidden>', $html);
    }

    public function testListenOrteUndSteine(): void
    {
        $this->assertStringContainsString('Breiter Weg', $this->seite('/orte'));
        $steine = $this->seite('/steine');
        $this->assertStringContainsString('Cohn', $steine);
        $this->assertStringContainsString('<form class="filterleiste" action="/steine" method="get" data-sofort>', $steine, 'Filter wirken sofort');
        $this->assertStringContainsString('<button type="submit" class="nur-ohne-js">Anzeigen</button>', $steine);
        $this->assertStringNotContainsString('Verborgen', $steine);
    }

    private function schwellenPfad(): string
    {
        return '/stein/' . $this->id['s_schwelle'] . '-israelitisches-altenheim';
    }

    public function testSchwellenseite(): void
    {
        $html = $this->seite($this->schwellenPfad());
        $this->assertStringContainsString('<p class="dachzeile">Stolperschwelle</p>', $html);
        $this->assertStringContainsString('AUS DIESEM ALTENHEIM', $html);
        $this->assertStringContainsString('erinnert an 30 Menschen', $html);
        // Beschreibung als Wikitext: Link auf Wikipedia
        $this->assertStringContainsString('Synagogengemeinde</a>', $html);
        // Genannte Personen: beide haben mehrere Einträge bzw. nur die Schwelle → Personenseite
        $this->assertStringContainsString('href="/person/' . $this->id['p_cohn_rosa'] . '-rosa-cohn"', $html);
        $this->assertStringContainsString('href="/person/' . $this->id['p_schwelle'] . '-hans-schwelle">Schwelle, Hans', $html);
        // Am selben Ort: Stein von Ännchen Ölze
        $this->assertStringContainsString('Am selben Ort', $html);
        $this->assertStringContainsString('Ännchen Ölze', $html);
        $this->assertStringContainsString('"@type":"LandmarksOrHistoricalBuildings"', $html);
        $this->assertStringContainsString('wiki/Israelitisches_Altenheim_%28Magdeburg%29', $html);

        $r = $this->web->get('/stein/' . $this->id['s_schwelle'] . '-falsch');
        $this->assertSame(301, $r['status']);
        $this->assertStringEndsWith($this->schwellenPfad(), $r['header']['location'] ?? '');
    }

    public function testNichtFreigegebeneSchwelleIst404(): void
    {
        $this->pdo->exec("UPDATE stolpersteine SET status = 'validierung', geaendert_am = NOW() + INTERVAL 1 SECOND WHERE id = " . $this->id['s_schwelle']);
        $this->seite($this->schwellenPfad(), 404);
        $this->assertStringNotContainsString('Altenheim', $this->seite('/ort/' . $this->id['ort_kroekentor'] . '-kroekentorstrasse-3a'));
        $this->assertStringNotContainsString('Hans', $this->seite('/personen'));
    }

    public function testSchwelleAufOrtsseiteUndSteinseite(): void
    {
        $ort = $this->seite('/ort/' . $this->id['ort_kroekentor'] . '-kroekentorstrasse-3a');
        $this->assertStringContainsString('1 Stolperstein und 1 Stolperschwelle', $ort);
        $this->assertStringContainsString('id="schwellen-titel">Stolperschwelle</h2>', $ort);
        $this->assertStringContainsString($this->schwellenPfad(), $ort);

        // Rosa Cohn ist auf der Schwelle genannt
        $rosa = $this->seite('/stein/' . $this->id['s_cohn_rosa'] . '-rosa-cohn');
        $this->assertStringContainsString('Auch genannt auf', $rosa);
        $this->assertStringContainsString($this->schwellenPfad(), $rosa);
        $this->assertStringNotContainsString('Auch genannt auf', $this->seite('/stein/' . $this->id['s_cohn_max'] . '-dr-max-cohn'));
    }

    public function testSchwelleInRegisterSucheKarteUndZahlen(): void
    {
        // Register: Hans Schwelle (nur auf der Schwelle) führt zu seiner Personenseite, Rosa Cohn nur einmal
        $register = $this->seite('/personen');
        $this->assertStringContainsString('href="/person/' . $this->id['p_schwelle'] . '-hans-schwelle">Schwelle, Hans', $register);
        $this->assertStringContainsString('Stolperschwelle Israelitisches Altenheim', $register);
        $this->assertSame(1, substr_count($register, 'Cohn, Rosa'));

        // Suche über Bezeichnung und über genannte Person
        $this->assertStringContainsString($this->schwellenPfad(), $this->seite('/suche?q=Altenheim'));
        $this->assertStringContainsString($this->schwellenPfad(), $this->seite('/suche?q=Hans+Schwelle'));

        // Vorschläge beim Tippen: Rosa Cohn hat einen eigenen Stein und ist auf der Schwelle genannt → beides
        $vorschlaege = $this->web->get('/daten/vorschlaege?q=' . rawurlencode('Rosa Cohn'))['body'];
        $this->assertStringContainsString('"Person"', $vorschlaege);
        $this->assertStringContainsString('"Stolperschwelle"', $vorschlaege);
        $this->assertStringContainsString('Israelitisches Altenheim', $vorschlaege);
        $this->assertStringContainsString($this->schwellenPfad(), $this->seite('/suche?q=Rosa+Cohn'));

        // Steinliste: Schwellen als eigener Abschnitt oben, nicht in der Tabelle
        $steine = $this->seite('/steine');
        $this->assertStringContainsString('<details class="schwellen-uebersicht">', $steine, 'zugeklappt');
        $this->assertStringContainsString('1 Stolperschwelle anzeigen', $steine);
        $this->assertSame(1, substr_count($steine, 'href="' . $this->schwellenPfad() . '"'));

        $karte = $this->web->get('/daten/karte.json')['body'];
        $this->assertStringContainsString('Stolperschwelle Israelitisches Altenheim', $karte);
        $this->assertStringContainsString('"s":1', $karte);

        $this->assertStringContainsString('1 Stolperschwelle', $this->seite('/'));
        $this->assertStringContainsString('1 Schwelle', $this->seite('/stadtteile'));
        $this->assertStringContainsString($this->schwellenPfad(), $this->seite('/sitemap.xml'));
    }

    public function testSteinseite(): void
    {
        $id   = $this->id['s_cohn_max'];
        $html = $this->seite("/stein/{$id}-dr-max-cohn");
        $this->assertStringContainsString('THERESIENSTADT', $html);
        // Externe Biografie: deutlicher Hinweis, dass der Link die Website verlässt
        $this->assertStringContainsString('<strong>Externes Angebot:</strong>', $html);
        $this->assertStringContainsString('zur Webseite von Landeshauptstadt Magdeburg (example.org) – Sie verlassen damit dieses Angebot', $html);
        $this->assertStringContainsString('Breiter Weg', $html);
        // Damalige Adresse des Verlegeorts steht auch auf der Steinseite, nicht nur auf der Ortsseite
        $this->assertStringContainsString('<dt>Damalige Adresse</dt><dd>Breiter Weg 140</dd>', $html);
        $this->assertStringContainsString('<h2>Damalige Adresse</h2>', $this->seite('/ort/' . $this->id['ort_breiter_weg'] . '-breiter-weg-12'), 'Ortsseite: gleiche Bezeichnung');
        $ohne = $this->seite("/stein/{$this->id['s_abel']}-kurt-abel");
        $this->assertStringNotContainsString('Damalige Adresse', $ohne, 'Ort ohne Angabe: keine leere Zeile');
    }

    public function testNachweiseInArchivenNurOeffentliche(): void
    {
        $q = \Stolpersteine\Tests\Support\Fabrik::einfuegen('quellen', [
            'domain' => 'gedenkbuch.example', 'anzeigename' => 'Gedenkbuch Beispiel', 'url' => 'https://gedenkbuch.example/',
            'url_muster' => 'https://gedenkbuch.example/de{id}',
        ]);
        $neu = fn(array $d) => \Stolpersteine\Tests\Support\Fabrik::einfuegen('personen_nachweise', $d + [
            'person_id' => $this->id['p_cohn_max'], 'quelle_id' => $q, 'erstellt_von' => 'test', 'geaendert_von' => 'test',
        ]);
        $neu(['kennung' => '4711', 'angabe' => 'Deportationsliste Berlin', 'oeffentlich' => 1]);
        $neu(['kennung' => '4712', 'angabe' => 'Haftakte', 'oeffentlich' => 0, 'notiz' => 'Geheime Notiz']);
        $neu(['person_id' => $this->id['p_verborgen'], 'kennung' => '9999', 'oeffentlich' => 1]);
        self::cacheLeeren();

        $html = $this->seite("/stein/{$this->id['s_cohn_max']}-dr-max-cohn");
        $this->assertStringContainsString('Nachweise in Archiven', $html);
        $this->assertStringContainsString('href="https://gedenkbuch.example/de4711"', $html);
        $this->assertStringContainsString('Deportationsliste Berlin', $html);
        $this->assertStringNotContainsString('de4712', $html, 'interne Nachweise bleiben verborgen');
        $this->assertStringNotContainsString('Geheime Notiz', $html);
        $this->assertStringNotContainsString('Nachweise in Archiven', $this->seite("/stein/{$this->id['s_cohn_rosa']}-rosa-cohn"));

        $quellen = $this->seite('/quellen');
        $this->assertStringContainsString('Gedenkbuch Beispiel', $quellen);
        $this->assertStringContainsString('1 Nachweis', $quellen, 'nur öffentliche Nachweise freigegebener Personen');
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

    public function testPersonMitEinemSteinLeitetAufStein(): void
    {
        $r = $this->web->get('/person/' . $this->id['p_brandt']);
        $this->assertContains($r['status'], [301, 302]);
        $this->assertStringContainsString('/stein/' . $this->id['s_brandt'], $r['header']['location'] ?? '');
        $this->assertStringContainsString('href="/stein/' . $this->id['s_brandt'] . '-paul-brandt"', $this->seite('/personen'));
        $this->seite('/person/' . $this->id['p_verborgen'], 404);
        $this->seite('/person/999999', 404);
    }

    public function testPersonenseiteBeiMehrerenEintraegen(): void
    {
        // Rosa Cohn: eigener Stein und auf der Schwelle genannt
        $pfad = '/person/' . $this->id['p_cohn_rosa'] . '-rosa-cohn';
        $r = $this->web->get('/person/' . $this->id['p_cohn_rosa']);
        $this->assertSame(301, $r['status']);
        $this->assertStringEndsWith($pfad, $r['header']['location'] ?? '');

        $html = $this->seite($pfad);
        $this->assertStringContainsString('<p class="dachzeile">Person</p>', $html);
        $this->assertStringContainsString('geb. Levi', $html);
        $this->assertStringContainsString('href="/stein/' . $this->id['s_cohn_rosa'] . '-rosa-cohn"', $html);
        $this->assertStringContainsString('href="' . $this->schwellenPfad() . '"', $html);
        $this->assertStringContainsString('1 Stolperstein und Nennung auf 1 Stolperschwelle', $html);
        $this->assertStringContainsString('"@type":"Person"', $html);

        // Steinseite verweist auf die Personenseite, Biografie bleibt auf der Steinseite
        $this->assertStringContainsString('href="' . $pfad . '"', $this->seite('/stein/' . $this->id['s_cohn_rosa'] . '-rosa-cohn'));
        $this->assertStringNotContainsString('class="personenseite-link"', $this->seite('/stein/' . $this->id['s_cohn_max'] . '-dr-max-cohn'));

        // Zweiter Stein für Max Cohn: Personenseite mit Biografie, Suche fasst zusammen
        \Stolpersteine\Tests\Support\Fabrik::stein([
            'person_id' => $this->id['p_cohn_max'], 'verlegeort_id' => $this->id['ort_buckau'], 'inschrift' => "HIER LEHRTE\nDR. MAX COHN",
        ]);
        $max = $this->seite('/person/' . $this->id['p_cohn_max'] . '-dr-max-cohn');
        $this->assertStringContainsString('2 Stolpersteine', $max);
        $this->assertStringContainsString('Arzt in der Altstadt.', $max);
        $this->assertStringContainsString('Ausführliche Biografie', $max);
        $this->assertStringContainsString('Arzt in der Altstadt.', $this->seite('/stein/' . $this->id['s_cohn_max'] . '-dr-max-cohn'), 'Biografie auch auf jedem Stein');
        $suche = $this->seite('/suche?q=Max+Cohn&dok=0');
        $this->assertSame(1, substr_count($suche, 'href="/person/' . $this->id['p_cohn_max'] . '-dr-max-cohn" class="treffer-titel"'));
        $this->assertStringContainsString('/person/' . $this->id['p_cohn_max'] . '-dr-max-cohn', $this->web->get('/daten/vorschlaege?q=Max')['body']);
        $this->assertStringContainsString('/person/' . $this->id['p_cohn_max'] . '-dr-max-cohn', $this->seite('/sitemap.xml'));
    }

    public function testOrtseite(): void
    {
        $html = $this->seite('/ort/' . $this->id['ort_breiter_weg'] . '-breiter-weg-12');
        $this->assertStringContainsString('Cohn', $html);
        $this->assertStringNotContainsString('Verborgen', $html);
    }

    public function testLageplanZuschnittHatEigenenBildnachweis(): void
    {
        // Max Cohn: eigenes Steinfoto (Menschenliste) und Zuschnitt aus dem Ortsfoto (Lageplan)
        $z = \Stolpersteine\Tests\Support\Fabrik::einfuegen('verlegeort_foto_zuschnitte', [
            'verlegeort_foto_id' => $this->id['foto_breiter_weg'], 'stolperstein_id' => $this->id['s_cohn_max'],
            'ecken' => '[[0,0],[100,0],[100,100],[0,100]]', 'reihenfolge' => 1, 'dateipfad' => 'test/z_lageplan.jpg',
            'erstellt_von' => 'test', 'geaendert_von' => 'test',
        ]);
        self::cacheLeeren();

        $html = $this->seite('/ort/' . $this->id['ort_breiter_weg'] . '-breiter-weg-12');
        $this->assertStringContainsString('src="/bild/zuschnitt/' . $z . '/320"', $html);
        $this->assertStringContainsString('src="/bild/stein/' . $this->id['s_cohn_max'] . '/320"', $html);
        $this->assertStringContainsString('Dr. Max Cohn (Lageplan):', $html);
        $this->assertStringContainsString('Stolpersteine_Magdeburg_Breiter_Weg_12.jpg', $html);
        $bilder = count(array_unique(preg_match_all('#src="/bild/[a-z]+/\d+#', $html, $m) ? $m[0] : []));
        $this->assertGreaterThanOrEqual($bilder, preg_match_all('/class="nachweis(-klapp)?"/', $html), 'jedes Bild mit Nachweis');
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

    public function testSitemapMitBildern(): void
    {
        $xml = $this->seite('/sitemap.xml');
        $this->assertStringContainsString('xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"', $xml);
        // Stein mit Commons-Foto: dasselbe Bild wie auf der Steinseite, große Variante
        $this->assertMatchesRegularExpression(
            '#<loc>[^<]*/stein/' . $this->id['s_cohn_max'] . '-dr-max-cohn</loc><lastmod>[0-9-]+</lastmod><image:image><image:loc>[^<]*/bild/stein/' . $this->id['s_cohn_max'] . '/1600</image:loc></image:image></url>#',
            $xml
        );
        // Stein ohne Foto: kein Bild-Eintrag
        $this->assertMatchesRegularExpression('#/stein/' . $this->id['s_abel'] . '-kurt-abel</loc><lastmod>[0-9-]+</lastmod></url>#', $xml);
    }

    public function testSeitentitelUndSuchmaschinenDaten(): void
    {
        $titel = fn(string $html) => preg_match('#<title>([^<]*)</title>#', $html, $m) ? html_entity_decode($m[1]) : null;

        // Ortsseite: Website-Name nicht doppelt
        $ort = $this->seite('/ort/' . $this->id['ort_breiter_weg'] . '-breiter-weg-12');
        $this->assertSame('Breiter Weg 12 – Stolpersteine in Magdeburg', $titel($ort));

        // Stadtteil mit Stadt; Vorschaubild = Stadtteilfoto
        $altstadt = $this->seite('/stadtteil/altstadt');
        $this->assertSame('Stolpersteine in Magdeburg-Altstadt', $titel($altstadt));
        $this->assertStringContainsString('<meta property="og:image" content="https://', $altstadt);
        $this->assertStringContainsString('/bild/ortfoto/' . $this->id['foto_breiter_weg'] . '/1600"', $altstadt);

        // Personen: sprechender Titel, Überschrift bleibt kurz
        $personen = $this->seite('/personen');
        $this->assertSame('Namensregister – Stolpersteine in Magdeburg', $titel($personen));
        $this->assertStringContainsString('<h1>Personen</h1>', $personen);

        // Seiten ohne Stadtnamen im Titel behalten den Website-Namen
        $this->assertSame('Stadtteile · Stolpersteine in Magdeburg', $titel($this->seite('/stadtteile')));

        // Brotkrumen als strukturierte Daten; letzter Eintrag = kanonische Adresse
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $ort, $m);
        $listen = array_values(array_filter(array_map(fn($j) => json_decode($j, true), $m[1]), fn($d) => ($d['@type'] ?? '') === 'BreadcrumbList'));
        $this->assertCount(1, $listen);
        $punkte = $listen[0]['itemListElement'];
        $this->assertSame('Start', $punkte[0]['name']);
        $this->assertSame([1, 2, 3], array_column($punkte, 'position'));
        $this->assertStringEndsWith('/stadtteil/altstadt', $punkte[1]['item']);
        $this->assertStringEndsWith('/ort/' . $this->id['ort_breiter_weg'] . '-breiter-weg-12', end($punkte)['item']);
        $this->assertStringNotContainsString('BreadcrumbList', $this->seite('/'), 'Startseite hat keine Brotkrumen');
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
