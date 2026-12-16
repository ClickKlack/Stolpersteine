<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration;

use Stolpersteine\Service\VollbildService;
use Stolpersteine\Tests\Support\DbTestCase;
use Stolpersteine\Tests\Support\Fabrik;
use Stolpersteine\Website\Konfig;

/**
 * Löschregel „Vollbilder löschen“ (Seite „Speicher“): Commons wird gestubbt (kein Netz in Tests).
 * Jede Datei liegt in einem eigenen Unterordner des gemeinsamen Upload-Verzeichnisses.
 */
final class VollbildServiceTest extends DbTestCase
{
    private string $ordner;
    /** @var array<string, array{sha1: ?string, fehler: ?string}> */
    private array $commons = [];
    /** @var list<list<string>> */
    private array $abfragen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ordner = 'vollbild_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $this->commons = [];
        $this->abfragen = [];
        Fabrik::konfiguration('vollbild_frist_tage', '30');
    }

    private function service(): VollbildService
    {
        $test = $this;
        return new class ($test) extends VollbildService {
            public function __construct(private VollbildServiceTest $test)
            {
                parent::__construct();
            }

            protected function commonsSha1(array $namen): array
            {
                return $this->test->commonsAntwort($namen);
            }
        };
    }

    /** @internal vom Stub aufgerufen */
    public function commonsAntwort(array $namen): array
    {
        $this->abfragen[] = $namen;
        $r = [];
        foreach ($namen as $n) {
            $r[$n] = $this->commons[$n] ?? ['sha1' => null, 'fehler' => 'fehlt'];
        }
        return $r;
    }

    /** Legt eine Datei an und meldet sie (optional) mit gleichem Inhalt auf Commons */
    private function datei(string $name, string $inhalt, ?string $commons = null): string
    {
        $dir = Konfig::uploadDir() . '/' . $this->ordner;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir . '/' . $name, $inhalt);
        if ($commons !== null) {
            $this->commons[$commons] = ['sha1' => sha1($inhalt), 'fehler' => null];
        }
        return $this->ordner . '/' . $name;
    }

    private function alt(): string
    {
        return (string) $this->wert('SELECT NOW() - INTERVAL 40 DAY');
    }

    private function pfade(array $liste): array
    {
        return array_column($liste, 'pfad');
    }

    private function grundCodes(array $ergebnis, string $pfad): array
    {
        foreach ($ergebnis['behalten'] as $b) {
            if ($b['pfad'] === $pfad) {
                return array_column($b['gruende'], 'code');
            }
        }
        return [];
    }

    public function testRegelUndProbelaufAendertNichts(): void
    {
        $ort = Fabrik::verlegeort();
        $ok      = $this->datei('a_ok.jpg', 'inhalt-ok', 'Ok.jpg');
        $frisch  = $this->datei('b_frisch.jpg', 'inhalt-frisch', 'Frisch.jpg');
        $anders  = $this->datei('c_anders.jpg', 'lokal-anders');
        $this->commons['Anders.jpg'] = ['sha1' => sha1('auf-commons-anders'), 'fehler' => null];
        $offen   = $this->datei('d_offen.jpg', 'inhalt-offen', 'Offen.jpg');
        $fehlt   = $this->datei('e_fehlt.jpg', 'inhalt-fehlt');
        $ohne    = $this->datei('f_ohne.jpg', 'inhalt-ohne');

        $fOk     = Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $ok, 'wikimedia_commons' => 'Ok.jpg', 'zuletzt_benutzt_am' => $this->alt()]);
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $frisch, 'wikimedia_commons' => 'Frisch.jpg', 'zuletzt_benutzt_am' => $this->wert('SELECT NOW() - INTERVAL 5 DAY')]);
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $anders, 'wikimedia_commons' => 'Anders.jpg', 'zuletzt_benutzt_am' => $this->alt()]);
        $fOffen  = Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $offen, 'wikimedia_commons' => 'Offen.jpg', 'zuletzt_benutzt_am' => $this->alt()]);
        Fabrik::einfuegen('verlegeort_foto_zuschnitte', ['verlegeort_foto_id' => $fOffen, 'dateipfad' => $this->ordner . '/z1.jpg',
            'ecken' => '[[0,0],[1,0],[1,1],[0,1]]', 'erstellt_von' => 'test', 'geaendert_von' => 'test']);
        Fabrik::stein(['verlegeort_id' => $ort, 'foto_pfad' => $fehlt, 'wikimedia_commons' => 'Gibtsnicht.jpg', 'zuletzt_benutzt_am' => $this->alt()]);
        Fabrik::stein(['verlegeort_id' => $ort, 'foto_pfad' => $ohne, 'zuletzt_benutzt_am' => $this->alt()]);

        $vorher = $this->zeilen('SELECT * FROM verlegeort_fotos ORDER BY id');
        $r = $this->service()->pruefen();

        $this->assertSame([$ok], $this->pfade($r['loeschbar']));
        $this->assertSame(strlen('inhalt-ok'), $r['loeschbar_bytes']);
        $this->assertSame(['frist'], $this->grundCodes($r, $frisch));
        $this->assertSame(['sha1'], $this->grundCodes($r, $anders));
        $this->assertSame(['zuschnitte'], $this->grundCodes($r, $offen));
        $this->assertSame(['commons_fehlt'], $this->grundCodes($r, $fehlt));
        $this->assertSame(['anzahl' => 1, 'bytes' => strlen('inhalt-ohne')], $r['ohne_commons']);
        // Commons nur für Dateien gefragt, die alle anderen Bedingungen erfüllen – gebündelt in einer Abfrage
        $this->assertCount(1, $this->abfragen);
        $this->assertEqualsCanonicalizing(['Ok.jpg', 'Anders.jpg', 'Gibtsnicht.jpg'], $this->abfragen[0]);

        // Probelauf ändert nichts
        $this->assertFileExists(Konfig::uploadDir() . '/' . $ok);
        $this->assertSame($vorher, $this->zeilen('SELECT * FROM verlegeort_fotos ORDER BY id'));
        $this->assertSame('0', (string) $this->wert('SELECT COUNT(*) FROM audit_log'));
        $this->assertNotNull($fOk);
    }

    public function testFristNullUndZugeordneteZuschnitteBlockierenNicht(): void
    {
        Fabrik::konfiguration('vollbild_frist_tage', '0');
        $ort   = Fabrik::verlegeort();
        $stein = Fabrik::stein(['verlegeort_id' => $ort]);
        $pfad  = $this->datei('g_heute.jpg', 'inhalt-heute', 'Heute.jpg');
        $foto  = Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'wikimedia_commons' => 'Heute.jpg',
            'zuletzt_benutzt_am' => $this->wert('SELECT NOW() - INTERVAL 1 MINUTE')]);
        Fabrik::einfuegen('verlegeort_foto_zuschnitte', ['verlegeort_foto_id' => $foto, 'dateipfad' => $this->ordner . '/z2.jpg',
            'ecken' => '[[0,0],[1,0],[1,1],[0,1]]', 'stolperstein_id' => $stein, 'erstellt_von' => 'test', 'geaendert_von' => 'test']);

        $r = $this->service()->pruefen();
        $this->assertSame(0, $r['frist_tage']);
        $this->assertSame([$pfad], $this->pfade($r['loeschbar']));
    }

    public function testGeteilteDateiNurWennAlleDatensaetzeErfuellen(): void
    {
        $ort  = Fabrik::verlegeort();
        $pfad = $this->datei('h_geteilt.jpg', 'inhalt-geteilt', 'Geteilt.jpg');
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'wikimedia_commons' => 'Geteilt.jpg', 'zuletzt_benutzt_am' => $this->alt()]);
        $stein = Fabrik::stein(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'zuletzt_benutzt_am' => $this->alt()]);

        $r = $this->service()->pruefen();
        $this->assertSame([], $r['loeschbar']);
        $this->assertSame(['ohne_commons'], $this->grundCodes($r, $pfad), 'Stein ohne Commons-Link nutzt die Datei mit');

        // Hat auch der Stein den Commons-Link, darf die Datei weg – beide Datensätze werden umgestellt
        $this->pdo->prepare('UPDATE stolpersteine SET wikimedia_commons = ? WHERE id = ?')->execute(['Geteilt.jpg', $stein]);
        $r = $this->service()->pruefen();
        $this->assertSame([$pfad], $this->pfade($r['loeschbar']));
        $this->assertCount(2, $r['loeschbar'][0]['datensaetze']);

        $e = $this->service()->loeschen([$pfad], 'admin');
        $this->assertSame([$pfad], $this->pfade($e['geloescht']));
        $this->assertNull($this->wert('SELECT foto_pfad FROM stolpersteine WHERE id = ?', [$stein]));
        $this->assertSame('0', (string) $this->wert('SELECT COUNT(*) FROM verlegeort_fotos WHERE foto_pfad IS NOT NULL'));
        $this->assertSame('2', (string) $this->wert('SELECT COUNT(*) FROM audit_log'));
    }

    public function testLoeschenSetztFelderUndPrueftErneut(): void
    {
        $ort  = Fabrik::verlegeort();
        $pfad = $this->datei('i_weg.jpg', 'inhalt-weg', 'Weg.jpg');
        $pfad2 = $this->datei('j_zwischendurch.jpg', 'inhalt-zwischendurch', 'Zwischendurch.jpg');
        $foto = Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'hash' => str_repeat('a', 64),
            'wikimedia_commons' => 'Weg.jpg', 'zuletzt_benutzt_am' => $this->alt()]);
        $foto2 = Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad2, 'wikimedia_commons' => 'Zwischendurch.jpg',
            'zuletzt_benutzt_am' => $this->alt()]);

        $this->assertSame([$pfad, $pfad2], array_values(array_intersect([$pfad, $pfad2], $this->pfade($this->service()->pruefen()['loeschbar']))));

        // Zwischen Probelauf und Ausführen wird Foto 2 im Editor geöffnet; dazu ein fremder Pfad
        (new \Stolpersteine\Repository\VerlegeortFotoRepository())->benutzt([$foto2]);
        $e = $this->service()->loeschen([$pfad, $pfad2, '../config.php'], 'admin');

        $this->assertSame([$pfad], $this->pfade($e['geloescht']));
        $this->assertSame(strlen('inhalt-weg'), $e['bytes']);
        $this->assertEqualsCanonicalizing([$pfad2, '../config.php'], array_column($e['uebersprungen'], 'pfad'));
        $this->assertFileDoesNotExist(Konfig::uploadDir() . '/' . $pfad);
        $this->assertFileExists(Konfig::uploadDir() . '/' . $pfad2);

        $z = $this->zeile('SELECT * FROM verlegeort_fotos WHERE id = ?', [$foto]);
        $this->assertNull($z['foto_pfad']);
        $this->assertNull($z['hash']);
        $this->assertSame(sha1('inhalt-weg'), $z['commons_sha1']);
        $this->assertNotNull($z['commons_geprueft_am']);
        $this->assertNotNull($z['vollbild_entfernt_am']);
        $this->assertSame('admin', $z['geaendert_von']);
        $audit = $this->zeile("SELECT * FROM audit_log WHERE tabelle = 'verlegeort_fotos' AND datensatz_id = ?", [$foto]);
        $this->assertSame($pfad, json_decode($audit['altwert'], true)['foto_pfad']);
        $this->assertNull(json_decode($audit['neuwert'], true)['foto_pfad']);
    }

    public function testCommonsNichtErreichbarLoeschtNichts(): void
    {
        $ort  = Fabrik::verlegeort();
        $pfad = $this->datei('k_netz.jpg', 'inhalt-netz');
        $this->commons['Netz.jpg'] = ['sha1' => null, 'fehler' => 'nicht_erreichbar'];
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'wikimedia_commons' => 'Netz.jpg', 'zuletzt_benutzt_am' => $this->alt()]);

        $e = $this->service()->loeschen([$pfad], 'admin');
        $this->assertSame([], $e['geloescht']);
        $this->assertSame(['commons_fehler'], array_column($e['uebersprungen'][0]['gruende'], 'code'));
        $this->assertFileExists(Konfig::uploadDir() . '/' . $pfad);
    }

    public function testNeueDateiSetztBenutzungZurueck(): void
    {
        $ort  = Fabrik::verlegeort();
        $foto = Fabrik::ortFoto(['verlegeort_id' => $ort, 'wikimedia_commons' => 'Zurueck.jpg',
            'zuletzt_benutzt_am' => $this->alt(), 'vollbild_entfernt_am' => $this->alt()]);
        (new \Stolpersteine\Repository\VerlegeortFotoRepository())->update($foto, ['foto_pfad' => $this->ordner . '/neu.jpg'], 'test');

        $z = $this->zeile('SELECT * FROM verlegeort_fotos WHERE id = ?', [$foto]);
        $this->assertNull($z['vollbild_entfernt_am']);
        $this->assertSame('1', (string) $this->wert('SELECT ? > NOW() - INTERVAL 2 MINUTE', [$z['zuletzt_benutzt_am']]));

        $stein = Fabrik::stein(['verlegeort_id' => $ort, 'vollbild_entfernt_am' => $this->alt()]);
        (new \Stolpersteine\Repository\StolpersteinRepository())->updateFoto($stein, ['foto_pfad' => $this->ordner . '/neu2.jpg'], 'test');
        $z = $this->zeile('SELECT * FROM stolpersteine WHERE id = ?', [$stein]);
        $this->assertNull($z['vollbild_entfernt_am']);
        $this->assertNotNull($z['zuletzt_benutzt_am']);
    }

    // ----- Täglicher Lauf ohne Cron ------------------------------------------------------

    private function taeglich(): \Stolpersteine\Service\SpeicherTaeglich
    {
        @unlink(Konfig::cacheDir() . '/speicher/taeglich.json');
        return new \Stolpersteine\Service\SpeicherTaeglich($this->service());
    }

    public function testTaeglicherLaufLoeschtUndNurEinmalJeTag(): void
    {
        Fabrik::konfiguration('vollbild_auto', '1');
        $ort  = Fabrik::verlegeort();
        $pfad = $this->datei('t_auto.jpg', 'inhalt-auto', 'Auto.jpg');
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'wikimedia_commons' => 'Auto.jpg', 'zuletzt_benutzt_am' => $this->alt()]);

        $lauf = $this->taeglich();
        $r = $lauf->ausfuehren('admin');
        $this->assertTrue($r['gelaufen']);
        $this->assertSame([$pfad], array_column($r['geloescht'], 'pfad'));
        $this->assertFileDoesNotExist(Konfig::uploadDir() . '/' . $pfad);
        $this->assertSame((string) $this->wert('SELECT CURDATE()'), $r['erledigt_am']);
        $this->assertSame('1', (string) $this->wert('SELECT COUNT(*) FROM speicher_statistik WHERE datum = CURDATE()'), 'Messpunkt geschrieben');
        $this->assertSame($r['datum'], \Stolpersteine\Service\SpeicherTaeglich::letzter()['datum']);

        $this->assertSame(['gelaufen' => false, 'grund' => 'heute schon erledigt'], $lauf->ausfuehren('admin'));
    }

    public function testTaeglicherLaufCommonsFehlerBleibtOffen(): void
    {
        Fabrik::konfiguration('vollbild_auto', '1');
        $ort  = Fabrik::verlegeort();
        $pfad = $this->datei('u_netz.jpg', 'inhalt-netz2');
        $this->commons['Netz2.jpg'] = ['sha1' => null, 'fehler' => 'nicht_erreichbar'];
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'wikimedia_commons' => 'Netz2.jpg', 'zuletzt_benutzt_am' => $this->alt()]);

        $lauf = $this->taeglich();
        $r = $lauf->ausfuehren('admin');
        $this->assertTrue($r['commons_fehler']);
        $this->assertNull($r['erledigt_am']);
        $this->assertTrue($lauf->ausfuehren('admin')['gelaufen'], 'nächster Aufruf versucht es erneut');
        $this->assertFileExists(Konfig::uploadDir() . '/' . $pfad);
    }

    public function testTaeglicherLaufOhneAutomatikLoeschtNichts(): void
    {
        Fabrik::konfiguration('vollbild_auto', '0');
        $ort  = Fabrik::verlegeort();
        $pfad = $this->datei('v_aus.jpg', 'inhalt-aus', 'Aus.jpg');
        Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad, 'wikimedia_commons' => 'Aus.jpg', 'zuletzt_benutzt_am' => $this->alt()]);

        $r = $this->taeglich()->ausfuehren('admin');
        $this->assertFalse($r['automatisch']);
        $this->assertSame([], $r['geloescht']);
        $this->assertSame([], $this->abfragen, 'Commons gar nicht gefragt');
        $this->assertFileExists(Konfig::uploadDir() . '/' . $pfad);
        $this->assertSame('1', (string) $this->wert('SELECT COUNT(*) FROM speicher_statistik WHERE datum = CURDATE()'));
    }
}

