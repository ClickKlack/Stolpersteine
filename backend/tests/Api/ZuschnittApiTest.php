<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Steineditor-Strecke: Zuschnitte speichern → ZIP mit manifest.json → inschriften.json
 * importieren → Zuschnitte Steinen zuordnen (Bestand / neue Person).
 */
final class ZuschnittApiTest extends ApiTestCase
{
    private int $ort;
    private int $foto;
    private int $bestandStein;
    private string $uploadDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uploadDir = (getenv('STST_TEST_TMP') ?: sys_get_temp_dir()) . '/uploads';
        $this->ort = Fabrik::verlegeort();
        $person = Fabrik::person(['vorname' => 'Max', 'nachname' => 'Cohn']);
        $this->bestandStein = Fabrik::stein(['person_id' => $person, 'verlegeort_id' => $this->ort, 'inschrift' => 'HIER WOHNTE MAX COHN']);
        $pfad = 'test/ort_' . $this->ort . '.jpg';
        self::jpeg($this->uploadDir . '/' . $pfad, 400, 300);
        $this->foto = Fabrik::ortFoto(['verlegeort_id' => $this->ort, 'foto_pfad' => $pfad, 'foto_eigenes' => 1]);
    }

    /** Kleines JPEG erzeugen (GD) */
    public static function jpeg(string $ziel, int $b, int $h, int $farbe = 0x886644): string
    {
        if (!is_dir(dirname($ziel))) {
            mkdir(dirname($ziel), 0775, true);
        }
        $img = imagecreatetruecolor($b, $h);
        imagefill($img, 0, 0, $farbe);
        imagejpeg($img, $ziel, 80);
        return $ziel;
    }

    private function speichern(\Stolpersteine\Tests\Support\HttpClient $c, array $zuschnitte, array $dateien = [], ?int $foto = null): array
    {
        $felder = ['zuschnitte' => json_encode($zuschnitte)];
        foreach ($dateien as $feld => $pfad) {
            $felder[$feld] = new \CURLFile($pfad, 'image/jpeg', $feld . '.jpg');
        }
        return $c->anfrage('POST', '/verlegeort-fotos/' . ($foto ?? $this->foto) . '/zuschnitte', null, $felder);
    }

    /** Zweites Foto (fremde Lizenz) mit einem Zuschnitt; liefert [foto_id, zuschnitt_id] */
    private function zweitesFoto(\Stolpersteine\Tests\Support\HttpClient $c): array
    {
        $pfad = 'test/ort_' . $this->ort . '_b.jpg';
        self::jpeg($this->uploadDir . '/' . $pfad, 300, 200);
        $foto = Fabrik::ortFoto(['verlegeort_id' => $this->ort, 'foto_pfad' => $pfad, 'reihenfolge' => 9, 'foto_eigenes' => 0,
            'foto_lizenz_autor' => 'Fremd', 'foto_lizenz_name' => 'CC BY-SA 4.0', 'foto_lizenz_url' => 'https://creativecommons.org/licenses/by-sa/4.0/']);
        $tmp = sys_get_temp_dir() . '/stst-zweit-' . getmypid() . '.jpg';
        $liste = $this->daten($this->speichern($c, [
            ['id' => null, 'ecken' => [[5, 5], [95, 5], [95, 95], [5, 95]], 'reihenfolge' => 1, 'datei' => 'datei_0'],
        ], ['datei_0' => self::jpeg($tmp, 90, 90, 0x445566)], $foto));
        return [$foto, (int) $liste[0]['id']];
    }

    private static function zipManifest(array $antwort): array
    {
        $datei = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($datei, $antwort['body']);
        $zip = new \ZipArchive();
        $zip->open($datei);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $dateien = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $dateien[] = $zip->getNameIndex($i);
        }
        $zip->close();
        unlink($datei);
        return [$manifest, $dateien];
    }

    public function testZipDesVerlegeorts(): void
    {
        $c = $this->editor();
        $this->assertSame(422, $c->get("/verlegeorte/{$this->ort}/zuschnitte.zip")['status'], 'ohne Zuschnitte');
        [$a, $b] = $this->zweiZuschnitte($c);
        [$foto2, $z2] = $this->zweitesFoto($c);

        $r = $c->get("/verlegeorte/{$this->ort}/zuschnitte.zip");
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString("zuschnitte_ort{$this->ort}.zip", $r['header']['content-disposition'] ?? '');
        [$m, $dateien] = self::zipManifest($r);
        $this->assertSame('stolpersteine-zuschnitte/2', $m['format']);
        $this->assertSame($this->ort, $m['verlegeort_id']);
        $this->assertSame([$this->foto, $foto2], array_column($m['fotos'], 'verlegeort_foto_id'));
        $this->assertSame([1, 2], array_column($m['fotos'], 'nummer'));
        $this->assertSame([$a, $b, $z2], array_column($m['zuschnitte'], 'zuschnitt_id'), 'durchgehend: Foto 1, dann Foto 2');
        $this->assertSame([1, 2, 3], array_column($m['zuschnitte'], 'nummer'));
        $this->assertSame([$this->foto, $this->foto, $foto2], array_column($m['zuschnitte'], 'verlegeort_foto_id'));
        $this->assertContains("z{$z2}.jpg", $dateien);
        $this->assertSame(404, $c->get('/verlegeorte/999999/zuschnitte.zip')['status']);
    }

    public function testInschriftenImportDesVerlegeorts(): void
    {
        $c = $this->editor();
        [$a, $b] = $this->zweiZuschnitte($c);
        [$foto2, $z2] = $this->zweitesFoto($c);
        $url = "/verlegeorte/{$this->ort}/inschriften";
        $v2 = fn(array $x = []) => $x + ['format' => 'stolpersteine-inschriften/2', 'instanz' => ['id' => 'test-instanz', 'name' => 'Test'],
                                          'verlegeort_id' => $this->ort, 'zuschnitte' => []];

        $this->assertSame(422, $c->post($url, $v2(['verlegeort_id' => $this->ort + 1]))['status'], 'anderer Verlegeort');
        $this->assertSame(422, $c->post("/verlegeort-fotos/{$this->foto}/inschriften", $v2())['status'], 'Format 2 nicht beim Foto');

        $r = $this->daten($c->post($url, $v2(['zuschnitte' => [
            ['zuschnitt_id' => $a, 'inschrift' => "Hier wohnte\nMax Cohn", 'felder' => ['vorname' => 'Max', 'nachname' => 'Cohn']],
            ['zuschnitt_id' => $z2, 'inschrift' => "Hier wohnte\nRuth Neu", 'felder' => ['vorname' => 'Ruth', 'nachname' => 'Neu']],
        ]])));
        $this->assertSame(2, $r['importiert']);
        $this->assertSame(['1 Zuschnitt(e) ohne Eintrag in der Datei.'], $r['hinweise']);
        $this->assertCount(3, $r['zuschnitte'], 'Zuordnung über alle Fotos');

        // Format 1 eines Fotos des Orts geht auch; erwartet nur dessen Zuschnitte
        $r = $this->daten($c->post($url, ['format' => 'stolpersteine-inschriften/1', 'instanz' => ['id' => 'test-instanz', 'name' => 'Test'],
            'verlegeort_foto_id' => $foto2, 'zuschnitte' => [['zuschnitt_id' => $z2, 'inschrift' => 'x', 'felder' => ['nachname' => 'Neu']]]]));
        $this->assertSame(1, $r['importiert']);
        $this->assertSame([], $r['hinweise']);
        $this->assertSame(422, $c->post($url, ['format' => 'stolpersteine-inschriften/1', 'verlegeort_foto_id' => Fabrik::ortFoto(), 'zuschnitte' => []])['status'],
            'Foto eines anderen Orts');
    }

    public function testZuordnenUeberFotosMitLizenzDesUrsprungsfotos(): void
    {
        $c = $this->editor();
        [$a] = $this->zweiZuschnitte($c);
        [, $z2] = $this->zweitesFoto($c);
        $url = "/verlegeorte/{$this->ort}/zuordnen";

        // Derselbe Stein aus zwei Fotos: Foto aus beiden geht nicht …
        $doppelt = fn(bool $fotoA) => ['eintraege' => [
            ['zuschnitt_id' => $a,  'aktion' => 'bestand', 'stein_id' => $this->bestandStein, 'foto' => $fotoA],
            ['zuschnitt_id' => $z2, 'aktion' => 'bestand', 'stein_id' => $this->bestandStein, 'foto' => true],
        ]];
        $this->assertSame(422, $c->post($url, $doppelt(true))['status']);
        // … Foto aus der Nahaufnahme (Foto 2, fremde Lizenz), Übersicht nur verknüpfen: geht
        $d = $this->daten($c->post($url, $doppelt(false)));
        $this->assertSame(2, $d['zaehler']['bestand']);
        $this->assertSame(1, $d['zaehler']['foto']);

        $stein = $this->zeile('SELECT foto_eigenes, foto_lizenz_autor FROM stolpersteine WHERE id = ?', [$this->bestandStein]);
        $this->assertSame([0, 'Fremd'], [(int) $stein['foto_eigenes'], $stein['foto_lizenz_autor']], 'Lizenz vom Ursprungsfoto des Zuschnitts');
        $this->assertSame(2, (int) $this->wert('SELECT COUNT(*) FROM verlegeort_foto_zuschnitte WHERE stolperstein_id = ?', [$this->bestandStein]));
        $this->assertSame(422, $c->post($url, ['eintraege' => [['zuschnitt_id' => 999999, 'aktion' => 'ueberspringen']]])['status']);
    }

    private function zweiZuschnitte(\Stolpersteine\Tests\Support\HttpClient $c): array
    {
        $tmp = sys_get_temp_dir() . '/stst-zuschnitt-' . getmypid();
        $liste = $this->daten($this->speichern($c, [
            ['id' => null, 'ecken' => [[10, 10], [110, 10], [110, 110], [10, 110]], 'reihenfolge' => 1, 'datei' => 'datei_0'],
            ['id' => null, 'ecken' => [[120, 10], [220, 10], [220, 110], [120, 110]], 'reihenfolge' => 2, 'datei' => 'datei_1'],
        ], [
            'datei_0' => self::jpeg($tmp . '-0.jpg', 100, 100),
            'datei_1' => self::jpeg($tmp . '-1.jpg', 100, 100, 0x223344),
        ]));
        $this->assertCount(2, $liste);
        return array_map(fn($z) => (int) $z['id'], $liste);
    }

    public function testErfassungDesVerlegeorts(): void
    {
        $c = $this->editor();
        // Zweites Foto: Lage (nur Commons), drittes ohne Datei und ohne Commons (nicht bearbeitbar)
        $lage = Fabrik::ortFoto(['verlegeort_id' => $this->ort, 'typ' => 'lage', 'reihenfolge' => 0, 'wikimedia_commons' => 'Test.jpg']);
        Fabrik::ortFoto(['verlegeort_id' => $this->ort, 'typ' => 'sonstig']);
        $this->zweiZuschnitte($c);

        $d = $this->daten($c->get("/verlegeorte/{$this->ort}/erfassung"));
        $this->assertSame($this->ort, (int) $d['verlegeort']['id']);
        $this->assertSame([$this->foto, $lage], array_column($d['fotos'], 'id'), 'Steinfotos zuerst, Foto ohne Datei/Commons fehlt');
        $this->assertSame([2, 0], array_column($d['fotos'], 'zuschnitte'));
        $this->assertSame(404, $c->get('/verlegeorte/999999/erfassung')['status']);
    }

    public function testArbeitskopieFuerFotoNurAufCommons(): void
    {
        $c = $this->editor();
        $commons = Fabrik::ortFoto(['verlegeort_id' => $this->ort, 'wikimedia_commons' => 'Stolperstein Test.jpg', 'reihenfolge' => 5]);
        $ohne    = Fabrik::ortFoto(['verlegeort_id' => $this->ort, 'reihenfolge' => 6]);

        // Editor kennt das Commons-Foto (ohne Datei), das Foto ganz ohne Bild nicht
        $fotos = $this->daten($c->get("/verlegeorte/{$this->ort}/erfassung"))['fotos'];
        $this->assertContains($commons, array_column($fotos, 'id'));
        $this->assertNotContains($ohne, array_column($fotos, 'id'));

        // Lokale Datei vorhanden: nichts zu tun
        $this->assertSame('test/ort_' . $this->ort . '.jpg', $this->daten($c->post("/verlegeort-fotos/{$this->foto}/arbeitskopie", []))['foto_pfad']);
        $this->assertSame(422, $c->post("/verlegeort-fotos/{$ohne}/arbeitskopie", [])['status'], 'ohne Commons-Link');

        // Datei im Datensatz, aber nicht auf der Platte: gilt als „nur Commons“, Arbeitskopie lädt neu
        $weg = Fabrik::ortFoto(['verlegeort_id' => $this->ort, 'foto_pfad' => 'test/fehlt.jpg', 'wikimedia_commons' => 'Fehlt.jpg', 'reihenfolge' => 7]);
        $fotos = array_column($this->daten($c->get("/verlegeorte/{$this->ort}/erfassung"))['fotos'], 'datei_vorhanden', 'id');
        $this->assertTrue($fotos[$this->foto]);
        $this->assertFalse($fotos[$weg]);
        $this->assertFalse($this->daten($c->get("/verlegeort-fotos/{$weg}/erfassung"))['foto']['datei_vorhanden']);
        $this->assertGreaterThanOrEqual(500, $c->post("/verlegeort-fotos/{$weg}/arbeitskopie", [])['status'], 'versucht den Download statt „schon lokal“');

        // Commons nicht erreichbar (Netz im Test gesperrt): Fehler, Datensatz unverändert, Server läuft weiter
        $r = $c->post("/verlegeort-fotos/{$commons}/arbeitskopie", []);
        $this->assertGreaterThanOrEqual(500, $r['status']);
        $this->assertNull($this->wert('SELECT foto_pfad FROM verlegeort_fotos WHERE id = ?', [$commons]));
        $this->assertSame(200, $c->get("/verlegeorte/{$this->ort}/erfassung")['status']);
    }

    public function testDateiErsetzenPasstRahmenAn(): void
    {
        $c = $this->editor();
        [$a] = $this->zweiZuschnitte($c);   // Foto 400×300, Rahmen ab (10,10) bis (110,110)
        $tmp = sys_get_temp_dir() . '/stst-ersatz-' . getmypid();
        $hochladen = fn(int $b, int $h) => $c->anfrage('POST', "/verlegeort-fotos/{$this->foto}/upload", null,
            ['foto' => new \CURLFile(self::jpeg("$tmp-{$b}x{$h}.jpg", $b, $h, 0x101010 + $b), 'image/jpeg', "ersatz-$b.jpg")]);
        $ecken = function () use ($c, $a): array {
            $liste = $this->daten($c->get("/verlegeort-fotos/{$this->foto}/erfassung"))['zuschnitte'];
            return array_values(array_filter($liste, fn($z) => (int) $z['id'] === $a))[0]['ecken'];
        };

        // Halb so groß, gleiches Seitenverhältnis: Rahmen werden mitskaliert
        $d = $this->daten($hochladen(200, 150));
        $this->assertNull($d['hinweis']);
        $this->assertEquals([[5, 5], [55, 5], [55, 55], [5, 55]], $ecken());

        // Anderes Seitenverhältnis (beschnitten): Rahmen bleiben, Hinweis
        $d = $this->daten($hochladen(150, 150));
        $this->assertStringContainsString('2 Zuschnitten passen nicht mehr', (string) $d['hinweis']);
        $this->assertEquals([[5, 5], [55, 5], [55, 55], [5, 55]], $ecken());
    }

    public function testSpeichernPrueftEingaben(): void
    {
        $c = $this->editor();
        $this->assertSame(422, $this->speichern($c, [['id' => null, 'ecken' => [[0, 0]], 'datei' => null]])['status'], 'zu wenige Ecken');
        $this->assertSame(422, $this->speichern($c, [['id' => null, 'ecken' => [[0, 0], [1, 0], [1, 1], [0, 1]], 'datei' => null]])['status'], 'neue ohne Datei');
        $this->assertSame(422, $this->speichern($c, [['id' => 99999, 'ecken' => [[0, 0], [1, 0], [1, 1], [0, 1]]]])['status'], 'fremde ID');
        $this->assertSame(404, $c->anfrage('POST', '/verlegeort-fotos/99999/zuschnitte', null, ['zuschnitte' => '[]'])['status']);
    }

    public function testSpeichernMitTypUndGedrehtenEcken(): void
    {
        $c = $this->editor();
        $tmp = sys_get_temp_dir() . '/stst-schwelle-' . getmypid() . '.jpg';
        $ecken = [[20.5, 40], [300.2, 30.1], [301, 60.3], [21.3, 70.2]];
        $liste = $this->daten($this->speichern($c, [
            ['id' => null, 'ecken' => $ecken, 'reihenfolge' => 1, 'typ' => 'schwelle', 'datei' => 'datei_0'],
            ['id' => null, 'ecken' => [[5, 100], [55, 100], [55, 150], [5, 150]], 'reihenfolge' => 2, 'datei' => 'datei_1'],
        ], ['datei_0' => self::jpeg($tmp, 280, 30), 'datei_1' => self::jpeg($tmp . '2', 50, 50)]));
        $this->assertSame(['schwelle', 'stein'], array_column($liste, 'typ'), 'ohne Angabe: stein');
        $this->assertEquals($ecken, json_decode($this->wert('SELECT ecken FROM verlegeort_foto_zuschnitte WHERE id = ?', [$liste[0]['id']]), true));

        // Typ ändern beim Aktualisieren
        $liste = $this->daten($this->speichern($c, [
            ['id' => $liste[0]['id'], 'ecken' => $ecken, 'reihenfolge' => 1, 'typ' => 'stein'],
        ]));
        $this->assertSame('stein', $liste[0]['typ']);

        $this->assertSame(422, $this->speichern($c, [['id' => null, 'ecken' => $ecken, 'typ' => 'platte', 'datei' => 'datei_0']],
            ['datei_0' => $tmp])['status'], 'unbekannter Typ');
    }

    public function testSpeichernAktualisierenLoeschen(): void
    {
        $c = $this->editor();
        [$a, $b] = $this->zweiZuschnitte($c);
        $dateiB = $this->uploadDir . '/' . $this->wert('SELECT dateipfad FROM verlegeort_foto_zuschnitte WHERE id = ?', [$b]);
        $this->assertFileExists($dateiB);

        // a verschieben, b weglassen → b gelöscht samt Datei
        $liste = $this->daten($this->speichern($c, [['id' => $a, 'ecken' => [[11, 11], [111, 11], [111, 111], [11, 111]], 'reihenfolge' => 1]]));
        $this->assertCount(1, $liste);
        $this->assertSame([[11, 11], [111, 11], [111, 111], [11, 111]], json_decode($this->wert('SELECT ecken FROM verlegeort_foto_zuschnitte WHERE id = ?', [$a]), true));
        $this->assertFileDoesNotExist($dateiB);
    }

    public function testZipManifest(): void
    {
        $c = $this->editor();
        $this->assertSame(422, $c->get("/verlegeort-fotos/{$this->foto}/zuschnitte.zip")['status'], 'ohne Zuschnitte');
        [$a, $b] = $this->zweiZuschnitte($c);

        $r = $c->get("/verlegeort-fotos/{$this->foto}/zuschnitte.zip");
        $this->assertSame(200, $r['status']);
        $this->assertSame('application/zip', $r['header']['content-type'] ?? null);
        $this->assertStringContainsString("zuschnitte_foto{$this->foto}.zip", $r['header']['content-disposition'] ?? '');

        $datei = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($datei, $r['body']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($datei) === true);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $this->assertNotFalse($zip->getFromName("z{$a}.jpg"));
        $this->assertNotFalse($zip->getFromName("z{$b}.jpg"));
        $zip->close();
        unlink($datei);

        $this->assertSame('stolpersteine-zuschnitte/1', $manifest['format']);
        $this->assertSame($this->foto, $manifest['verlegeort_foto_id']);
        $this->assertSame('test-instanz', $manifest['instanz']['id']);
        $this->assertSame([$a, $b], array_column($manifest['zuschnitte'], 'zuschnitt_id'));
        $this->assertSame([$this->bestandStein], array_map('intval', array_column($manifest['bestand'], 'stein_id')));
    }

    private function inschriften(array $ueberschreiben = []): array
    {
        return $ueberschreiben + [
            'format'             => 'stolpersteine-inschriften/1',
            'instanz'            => ['id' => 'test-instanz', 'name' => 'Test'],
            'verlegeort_foto_id' => $this->foto,
            'zuschnitte'         => [],
        ];
    }

    public function testInschriftenImport(): void
    {
        $c = $this->editor();
        [$a, $b] = $this->zweiZuschnitte($c);
        $url = "/verlegeort-fotos/{$this->foto}/inschriften";

        $this->assertSame(422, $c->post($url, $this->inschriften(['format' => 'x']))['status']);
        $this->assertSame(422, $c->post($url, $this->inschriften(['instanz' => ['id' => 'fremd', 'name' => 'Prod']]))['status'], 'fremde Instanz');
        $this->assertSame(422, $c->post($url, $this->inschriften(['verlegeort_foto_id' => $this->foto + 1]))['status'], 'falsches Foto');

        $r = $this->daten($c->post($url, $this->inschriften(['zuschnitte' => [
            ['zuschnitt_id' => $a, 'inschrift' => "HIER WOHNTE\nMAX COHN\n'POLENAKTION'", 'felder' => ['vorname' => 'Max', 'nachname' => 'Cohn', 'jahrgang' => '1880'], 'bestand_stein_id' => $this->bestandStein],
            ['zuschnitt_id' => 99999, 'inschrift' => 'weg'],
        ]])));
        $this->assertSame(1, $r['importiert']);
        $this->assertCount(2, $r['hinweise'], 'unbekannte ID + Zuschnitt ohne Eintrag');
        $erkennung = json_decode((string) $this->wert('SELECT erkennung FROM verlegeort_foto_zuschnitte WHERE id = ?', [$a]), true);
        $this->assertSame("HIER WOHNTE\nMAX COHN\n´POLENAKTION´", $erkennung['inschrift'], 'Anführungszeichen als Akut');
        $this->assertSame(1880, $erkennung['felder']['jahrgang']);
    }

    public function testZuordnen(): void
    {
        $c = $this->editor();
        [$a, $b] = $this->zweiZuschnitte($c);
        $url = "/verlegeort-fotos/{$this->foto}/zuordnen";

        $this->assertSame(422, $c->post($url, ['eintraege' => [['zuschnitt_id' => $a, 'aktion' => 'neu', 'person' => ['vorname' => 'Ohne']]]])['status'], 'Nachname fehlt');
        $this->assertSame(422, $c->post($url, ['eintraege' => [['zuschnitt_id' => $a, 'aktion' => 'bestand', 'stein_id' => Fabrik::stein()]]])['status'], 'Stein an anderem Ort');
        $this->assertSame(0, (int) $this->wert('SELECT COUNT(*) FROM verlegeort_foto_zuschnitte WHERE stolperstein_id IS NOT NULL'), 'nichts geschrieben');

        $this->daten($c->post($url, ['eintraege' => [
            ['zuschnitt_id' => $a, 'aktion' => 'bestand', 'stein_id' => $this->bestandStein, 'foto' => true, 'inschrift' => true, 'inschrift_text' => "HIER WOHNTE\nMAX COHN\nJG. 1880"],
            ['zuschnitt_id' => $b, 'aktion' => 'neu', 'foto' => true, 'inschrift' => true, 'inschrift_text' => "HIER WOHNTE\nRUTH NEU",
             'person' => ['vorname' => 'Ruth', 'nachname' => 'Neu', 'jahrgang' => '1910'], 'pos_x' => 2, 'pos_y' => 1],
        ]]));

        $bestand = $this->zeile('SELECT inschrift, foto_pfad, foto_eigenes FROM stolpersteine WHERE id = ?', [$this->bestandStein]);
        $this->assertSame("HIER WOHNTE\nMAX COHN\nJG. 1880", $bestand['inschrift']);
        $this->assertNotNull($bestand['foto_pfad']);
        $this->assertFileExists($this->uploadDir . '/' . $bestand['foto_pfad']);
        $this->assertSame(1, (int) $bestand['foto_eigenes'], 'Lizenz vom Verlegeort-Foto übernommen');

        $neu = $this->zeile("SELECT s.*, p.nachname, p.geburtsdatum, p.status AS person_status FROM stolpersteine s JOIN personen p ON p.id = s.person_id WHERE p.nachname = 'Neu'");
        $this->assertSame('neu', $neu['status']);
        $this->assertSame('validierung', $neu['person_status']);
        $this->assertSame('1910-01-01', $neu['geburtsdatum']);
        $this->assertSame([2, 1], [(int) $neu['pos_x'], (int) $neu['pos_y']]);
        $this->assertSame((int) $neu['id'], (int) $this->wert('SELECT stolperstein_id FROM verlegeort_foto_zuschnitte WHERE id = ?', [$b]));

        $r = $c->post($url, ['eintraege' => [['zuschnitt_id' => $a, 'aktion' => 'bestand', 'stein_id' => $this->bestandStein]]]);
        $this->assertSame(422, $r['status'], 'Zuschnitt schon zugeordnet');
    }

    public function testSchwelleErkennenUndAnlegen(): void
    {
        $c = $this->editor();
        $tmp = sys_get_temp_dir() . '/stst-schw-' . getmypid() . '.jpg';
        [$a, $b] = array_column($this->daten($this->speichern($c, [
            ['id' => null, 'ecken' => [[5, 5], [305, 5], [305, 35], [5, 35]], 'reihenfolge' => 1, 'typ' => 'schwelle', 'datei' => 'datei_0'],
            ['id' => null, 'ecken' => [[5, 100], [65, 100], [65, 160], [5, 160]], 'reihenfolge' => 2, 'datei' => 'datei_1'],
        ], ['datei_0' => self::jpeg($tmp, 300, 30), 'datei_1' => self::jpeg($tmp . '2', 60, 60)])), 'id');
        $bekannt = Fabrik::person(['vorname' => 'Ida', 'nachname' => 'Rosenthal']);

        // Manifest: typ je Zuschnitt
        $manifest = self::zipManifest($c->get("/verlegeorte/{$this->ort}/zuschnitte.zip"))[0];
        $this->assertSame(['schwelle', 'stein'], array_column($manifest['zuschnitte'], 'typ'));

        // Erkennung mit Schwelle und genannten Personen importieren → Vorschlag „neue Schwelle“ mit Personentreffern
        $d = $this->daten($c->post("/verlegeorte/{$this->ort}/inschriften", [
            'format' => 'stolpersteine-inschriften/2', 'instanz' => ['id' => 'test-instanz', 'name' => 'Test'], 'verlegeort_id' => $this->ort,
            'zuschnitte' => [
                ['zuschnitt_id' => $a, 'typ' => 'schwelle', 'bezeichnung' => 'Israelitisches Altenheim', 'inschrift' => "Aus diesem Altenheim\nwurden 1942 deportiert",
                 'felder' => ['einleitung' => 'Aus diesem Altenheim'], 'personen_vorschlag' => [
                     ['vorname' => 'Ida', 'nachname' => 'Rosenthal'], ['vorname' => 'Kurt', 'nachname' => 'Unbekannt'], ['vorname' => 'ohne'],
                 ]],
                ['zuschnitt_id' => $b, 'typ' => 'stein', 'inschrift' => "Hier wohnte\nMax Cohn", 'felder' => ['vorname' => 'Max', 'nachname' => 'Cohn'], 'bestand_stein_id' => $this->bestandStein],
            ],
        ]));
        $v = $d['vorschlaege'][$a];
        $this->assertSame('schwelle', $v['art']);
        $this->assertCount(2, $v['personen_vorschlag'], 'Vorschlag ohne Nachnamen verworfen');
        $this->assertSame([$bekannt], array_map('intval', array_column($v['personen_vorschlag'][0]['treffer'], 'id')));
        $this->assertSame([], $v['personen_vorschlag'][1]['treffer']);
        $this->assertSame($this->bestandStein, $d['vorschlaege'][$b]['stein_id'], 'Stein wird nicht mit Schwellen verglichen');

        $url = "/verlegeorte/{$this->ort}/zuordnen";
        $this->assertSame(422, $c->post($url, ['eintraege' => [['zuschnitt_id' => $a, 'aktion' => 'schwelle', 'bezeichnung' => ' ']]])['status'], 'Bezeichnung fehlt');
        $this->assertSame(422, $c->post($url, ['eintraege' => [['zuschnitt_id' => $b, 'aktion' => 'bestand', 'stein_id' => $this->bestandStein,
            'personen' => [['person_id' => $bekannt]]]]])['status'], 'Personen nur an Schwellen');

        $this->daten($c->post($url, ['eintraege' => [
            ['zuschnitt_id' => $a, 'aktion' => 'schwelle', 'bezeichnung' => 'Israelitisches Altenheim', 'foto' => true, 'inschrift' => true,
             'inschrift_text' => "Aus diesem Altenheim\nwurden 1942 deportiert",
             'personen' => [['person_id' => $bekannt], ['neu' => ['vorname' => 'Kurt', 'nachname' => 'Unbekannt', 'jahrgang' => 1890]]]],
        ]]));
        $s = $this->zeile("SELECT * FROM stolpersteine WHERE typ = 'schwelle' AND verlegeort_id = ?", [$this->ort]);
        $this->assertSame('Israelitisches Altenheim', $s['bezeichnung']);
        $this->assertNull($s['person_id']);
        $this->assertSame('neu', $s['status']);
        $this->assertStringContainsString('Stolperschwelle', (string) $s['foto_pfad']);
        $this->assertSame(['Rosenthal', 'Unbekannt'], array_column(
            $this->zeilen('SELECT p.nachname FROM stolperstein_personen sp JOIN personen p ON p.id = sp.person_id WHERE sp.stolperstein_id = ? ORDER BY sp.reihenfolge', [$s['id']]), 'nachname'));

        // Zweites Foto derselben Schwelle: wird über die Bezeichnung als Bestand erkannt, verknüpfte Person ist markiert
        [$foto2, $z2] = $this->zweitesFoto($c);
        $d = $this->daten($c->post("/verlegeorte/{$this->ort}/inschriften", [
            'format' => 'stolpersteine-inschriften/2', 'instanz' => ['id' => 'test-instanz', 'name' => 'Test'], 'verlegeort_id' => $this->ort,
            'zuschnitte' => [['zuschnitt_id' => $z2, 'typ' => 'schwelle', 'bezeichnung' => 'Altenheim', 'inschrift' => null,
                              'felder' => [], 'personen_vorschlag' => [['vorname' => 'Ida', 'nachname' => 'Rosenthal']]]],
        ]));
        $v = $d['vorschlaege'][$z2];
        $this->assertSame('bestand_sicher', $v['art']);
        $this->assertSame((int) $s['id'], $v['stein_id']);
        $this->assertSame($bekannt, $v['personen_vorschlag'][0]['verknuepft_id']);
        $bestand = array_values(array_filter($d['bestand'], fn($x) => $x['typ'] === 'schwelle'));
        $this->assertSame('Ida Rosenthal, Kurt Unbekannt', $bestand[0]['personen']);
    }
}
