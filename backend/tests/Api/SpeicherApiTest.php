<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Service\SpeicherService;
use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Seite „Speicher“ (GET /speicher): Bereiche, Herkunft/Status, Mehrfachbezüge, verwaiste/fehlende
 * Dateien, Spiegelkopien und Verlauf. Das Upload-Verzeichnis teilen sich alle Tests: Prüfungen
 * beziehen sich nur auf die Dateien dieses Tests (eigener Unterordner).
 */
final class SpeicherApiTest extends ApiTestCase
{
    private string $tmp;
    private string $ordner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp    = getenv('STST_TEST_TMP') ?: sys_get_temp_dir();
        $this->ordner = 'speicher_' . getmypid() . '_' . bin2hex(random_bytes(3));
    }

    private function datei(string $name, int $bytes, string $fuellung = 'x'): string
    {
        $pfad = $this->ordner . '/' . $name;
        if (!is_dir($this->tmp . '/uploads/' . $this->ordner)) {
            mkdir($this->tmp . '/uploads/' . $this->ordner, 0775, true);
        }
        file_put_contents($this->tmp . '/uploads/' . $pfad, str_repeat($fuellung, $bytes));
        return $pfad;
    }

    public function testHerkunftAusDemDateinamen(): void
    {
        $this->assertSame('commons', SpeicherService::herkunft('2026/12/abcd1234_Stolpersteine_Magdeburg_Kruse.jpg', 'Stolpersteine_Magdeburg_Kruse.jpg', true));
        $this->assertSame('commons', SpeicherService::herkunft('2026/12/abcd1234_Stolperstein_Magdeburg_Badestra__e_2.jpg', 'Stolperstein_Magdeburg_Badestraße_2.jpg', false),
            'Umlaute wie in FotoService bereinigt (je Byte ein _)');
        $this->assertSame('zuschnitt', SpeicherService::herkunft('2026/12/abcd1234_Stolperstein_Max_Cohn.jpg', null, true));
        $this->assertSame('upload', SpeicherService::herkunft('2026/12/abcd1234_Stolperstein_Max_Cohn.jpg', null, false), 'Zuschnitt-Kopien gibt es nur bei Steinen');
        $this->assertSame('upload', SpeicherService::herkunft('2026/12/abcd1234_PXL_20261212_111514143.jpg', 'Anderer_Name.jpg', false));
    }

    public function testUebersicht(): void
    {
        $ort = Fabrik::verlegeort();
        // Upload am Verlegeort, zugleich Steinfoto (eine Datei, zwei Verweise)
        $geteilt  = $this->datei('aaaa1111_PXL_1.jpg', 1000);
        $ortfoto  = Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $geteilt, 'foto_eigenes' => 1]);
        $stein1   = Fabrik::stein(['verlegeort_id' => $ort, 'foto_pfad' => $geteilt]);
        // Gruppenfoto auf Commons, zwei Steine mit je eigener (gleicher) Arbeitskopie
        $kopieA   = $this->datei('bbbb2222_Gruppe.jpg', 3000, 'g');
        $kopieB   = $this->datei('cccc3333_Gruppe.jpg', 3000, 'g');
        $stein2   = Fabrik::stein(['verlegeort_id' => $ort, 'foto_pfad' => $kopieA, 'wikimedia_commons' => 'Gruppe.jpg']);
        $stein3   = Fabrik::stein(['verlegeort_id' => $ort, 'foto_pfad' => $kopieB, 'wikimedia_commons' => 'Gruppe.jpg']);
        // Nur Commons, fehlende Datei, verwaiste Datei
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'wikimedia_commons' => 'Nur_Commons.jpg']);
        $fehlt    = Fabrik::stein(['verlegeort_id' => $ort, 'foto_pfad' => $this->ordner . '/weg.jpg']);
        $verwaist = $this->datei('dddd4444_alt.jpg', 500);
        // Dokument mit aktueller und zwei älteren Spiegelkopien (eine davon inhaltsgleich)
        $dok = Fabrik::dokument(['typ' => 'pdf', 'spiegel_pfad' => "dok_{$this->ordner}_neu.pdf"]);
        @mkdir($this->tmp . '/spiegel', 0775, true);
        $spiegel = fn($n, $inhalt) => file_put_contents($this->tmp . "/spiegel/dok_{$dok}_$n.pdf", $inhalt);
        $this->pdo->prepare('UPDATE dokumente SET spiegel_pfad = ? WHERE id = ?')->execute(["dok_{$dok}_neu.pdf", $dok]);
        $spiegel('neu', str_repeat('p', 200));
        $spiegel('alt1', str_repeat('p', 200));
        $spiegel('alt2', str_repeat('q', 150));

        $this->assertSame(403, $this->editor()->get('/speicher')['status'], 'nur Admin');

        $c = $this->admin();
        $u = $this->daten($c->get('/speicher?neu=1'));
        $bereiche = array_column($u['bereiche'], null, 'schluessel');
        $this->assertSame($u['gesamt_bytes'], array_sum(array_column($u['bereiche'], 'bytes')), 'Summe der Bereiche = gesamt');

        // Geteilte Datei zählt einmal (als Verlegeort-Foto) und steht unter Mehrfachbezügen
        $geteiltListe = array_values(array_filter($u['mehrfach']['dateien'], fn($d) => $d['datei'] === $geteilt));
        $this->assertCount(1, $geteiltListe);
        $this->assertEqualsCanonicalizing([['ortfoto', $ortfoto], ['stein', $stein1]],
            array_map(fn($v) => [$v['typ'], $v['id']], $geteiltListe[0]['verweise']));

        // Commons-Foto mit zwei lokalen Kopien: 3000 Bytes überflüssig; gleicher Inhalt erkannt
        $gruppe = array_values(array_filter($u['mehrfach']['commons'], fn($g) => $g['commons'] === 'Gruppe.jpg'))[0];
        $this->assertSame([2, 3000], [$gruppe['kopien'], $gruppe['bytes_extra']]);
        $gleich = array_values(array_filter($u['mehrfach']['inhalt'], fn($g) => in_array($kopieA, array_column($g['dateien'], 'datei'), true)))[0];
        $this->assertEqualsCanonicalizing([$kopieA, $kopieB], array_column($gleich['dateien'], 'datei'));

        // Herkunft und Status (nur die Datensätze dieses Tests existieren in der DB)
        $herkunft = array_column($u['herkunft'], null, 'schluessel');
        $this->assertSame([2, 1000], [$herkunft['upload']['anzahl'], $herkunft['upload']['bytes']], 'zwei Datensätze, eine Datei: Bytes einmal');
        $this->assertSame([2, 6000], [$herkunft['commons']['anzahl'], $herkunft['commons']['bytes']]);
        $status = array_column($u['status'], null, 'schluessel');
        $this->assertSame(2, $status['lokal']['anzahl']);
        $this->assertSame(2, $status['lokal_commons']['anzahl']);
        $this->assertSame(1, $status['nur_commons']['anzahl']);
        $this->assertSame(1, $status['fehlt']['anzahl']);

        // Verwaist und fehlend
        $this->assertContains($verwaist, array_column($u['verwaist'], 'datei'));
        $this->assertNotContains($geteilt, array_column($u['verwaist'], 'datei'));
        $this->assertSame([['stein', $fehlt]], array_map(fn($f) => [$f['typ'], $f['id']], $u['fehlend']));

        // Spiegel: zwei ältere Kopien, eine davon inhaltsgleich
        $this->assertSame(['anzahl' => 2, 'bytes' => 350], $u['dokumente']['aeltere']);
        $this->assertSame(['anzahl' => 1, 'bytes' => 200], $u['dokumente']['doppelt']);
        $this->assertSame([['kopien' => 3, 'dokumente' => 1]], $u['dokumente']['kopien']);

        // Stadtteil und größte Dateien
        $this->assertGreaterThanOrEqual(1, count($u['stadtteile']));
        $this->assertSame(range(0, count($u['groesste']) - 1), array_keys($u['groesste']));
        $this->assertGreaterThanOrEqual($u['groesste'][count($u['groesste']) - 1]['bytes'], $u['groesste'][0]['bytes']);

        // Verlauf: Messpunkt von heute; zweiter Aufruf aus dem Zwischenspeicher
        $this->assertSame(date('Y-m-d'), end($u['verlauf'])['datum']);
        $this->assertSame($u['gesamt_bytes'], end($u['verlauf'])['gesamt_bytes']);
        $this->assertSame($u['erzeugt_am'], $this->daten($c->get('/speicher'))['erzeugt_am']);
    }

    /** Vollbilder löschen über die API – nur Fälle ohne Commons-Abfrage (Netz ist in Tests gesperrt) */
    public function testVollbilderProbelaufUndRechte(): void
    {
        Fabrik::konfiguration('vollbild_frist_tage', '30');
        $ort    = Fabrik::verlegeort();
        $ohne   = $this->datei('dddd4444_Ohne.jpg', 500);
        $frisch = $this->datei('eeee5555_Frisch.jpg', 700);
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $ohne, 'zuletzt_benutzt_am' => '2020-01-01 00:00:00']);
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $frisch, 'wikimedia_commons' => 'Frisch.jpg',
            'zuletzt_benutzt_am' => '2099-01-01 00:00:00']);

        $this->assertSame(403, $this->editor()->get('/speicher/vollbilder')['status'], 'nur Admin');
        $this->assertSame(403, $this->editor()->post('/speicher/vollbilder/loeschen', ['pfade' => [$frisch]])['status']);

        $c = $this->admin();
        $r = $this->daten($c->get('/speicher/vollbilder'));
        $this->assertSame(30, $r['frist_tage']);
        $this->assertSame([], $r['loeschbar']);
        $this->assertSame(['anzahl' => 1, 'bytes' => 500], $r['ohne_commons']);
        $this->assertSame($frisch, $r['behalten'][0]['pfad']);
        $this->assertSame('frist', $r['behalten'][0]['gruende'][0]['code']);

        $this->assertSame(422, $c->post('/speicher/vollbilder/loeschen', ['pfade' => []])['status']);
        $e = $this->daten($c->post('/speicher/vollbilder/loeschen', ['pfade' => [$frisch, $ohne]]));
        $this->assertSame([], $e['geloescht']);
        $this->assertCount(2, $e['uebersprungen']);
        $this->assertFileExists($this->tmp . '/uploads/' . $frisch);
        $this->assertFileExists($this->tmp . '/uploads/' . $ohne);
    }

    public function testTaeglicherLaufNurAdmin(): void
    {
        $this->assertSame(403, $this->editor()->post('/speicher/taeglich', [])['status']);
        $r = $this->admin()->post('/speicher/taeglich', []);
        $this->assertSame(200, $r['status']);
        $this->assertArrayHasKey('gelaufen', $this->daten($r));
        $this->assertArrayHasKey('taeglich', $this->daten($this->admin()->get('/speicher')));
    }

    public function testSpiegelNurAdmin(): void
    {
        $this->assertSame(403, $this->editor()->get('/speicher/spiegel')['status']);
        $this->assertSame(403, $this->editor()->post('/speicher/spiegel/loeschen', ['dateien' => ['x']])['status']);
        $this->assertSame(422, $this->admin()->post('/speicher/spiegel/loeschen', ['dateien' => []])['status']);
        $this->assertArrayHasKey('loeschbar', $this->daten($this->admin()->get('/speicher/spiegel')));
    }
}

