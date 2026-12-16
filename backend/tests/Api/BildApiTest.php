<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

/**
 * Vorschaubilder der Verwaltung (GET /bilder/{typ}/{id}/{groesse}): verkleinerte Varianten statt Originale,
 * nur angemeldet, auch für nicht freigegebene Datensätze.
 */
final class BildApiTest extends ApiTestCase
{
    private string $uploadDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uploadDir = (getenv('STST_TEST_TMP') ?: sys_get_temp_dir()) . '/uploads';
    }

    /** Breite des gelieferten Bildes (JPEG oder WebP) */
    private static function breite(array $antwort): int
    {
        $info = getimagesizefromstring($antwort['body']);
        return $info === false ? 0 : (int) $info[0];
    }

    public function testVorschauEinesNichtFreigegebenenSteins(): void
    {
        $pfad = 'test/bild_stein_' . getmypid() . '.jpg';
        ZuschnittApiTest::jpeg($this->uploadDir . '/' . $pfad, 1200, 600);
        $stein = Fabrik::stein(['foto_pfad' => $pfad, 'status' => 'neu']);

        $this->assertSame(401, $this->client()->get("/bilder/stein/$stein/320")['status'], 'nur angemeldet');

        $c = $this->editor();
        $r = $c->get("/bilder/stein/$stein/320?v=" . rawurlencode($pfad));
        $this->assertSame(200, $r['status']);
        $this->assertStringStartsWith('image/', $r['header']['content-type'] ?? '');
        $this->assertStringContainsString('private', $r['header']['cache-control'] ?? '');
        $this->assertSame(320, self::breite($r));
        $this->assertSame(800, self::breite($c->get("/bilder/stein/$stein/800")));

        // Original: unverändert, neutraler Dateiname, nur angemeldet
        $o = $c->get("/bilder/stein/$stein/original");
        $this->assertSame(200, $o['status']);
        $this->assertSame(file_get_contents($this->uploadDir . '/' . $pfad), $o['body']);
        $this->assertStringContainsString('filename="stein_' . $stein . '.jpg"', $o['header']['content-disposition'] ?? '');
        $this->assertSame(401, $this->client()->get("/bilder/stein/$stein/original")['status']);

        $this->assertSame(404, $c->get("/bilder/stein/$stein/500")['status'], 'unbekannte Größe');
        $this->assertSame(404, $c->get("/bilder/person/$stein/320")['status'], 'unbekannter Typ');
        $this->assertSame(404, $c->get('/bilder/stein/999999/320')['status'], 'unbekannter Datensatz');
        $this->assertSame(404, $c->get('/bilder/stein/' . Fabrik::stein() . '/320')['status'], 'Stein ohne Foto');
    }

    public function testUploadsNichtDirektErreichbar(): void
    {
        $direkt = new \Stolpersteine\Tests\Support\HttpClient(\Stolpersteine\Tests\Support\TestServer::api());
        $this->assertSame(404, $direkt->get('/uploads/test/irgendwas.jpg')['status'], 'Dev-Router liefert uploads/ nicht aus');
        // Produktion: Schutzdatei, die deploy.sh nach uploads/ kopiert
        $htaccess = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/uploads.htaccess');
        $this->assertStringContainsString('Require all denied', $htaccess);
        $this->assertStringContainsString('Deny from all', $htaccess);
    }

    public function testOrtfotoUndZuschnittKleinerAlsVorschau(): void
    {
        $ort  = Fabrik::verlegeort();
        $pfad = 'test/bild_ort_' . getmypid() . '.jpg';
        ZuschnittApiTest::jpeg($this->uploadDir . '/' . $pfad, 1000, 800);
        $foto = Fabrik::ortFoto(['verlegeort_id' => $ort, 'foto_pfad' => $pfad]);
        $zPfad = 'test/bild_z_' . getmypid() . '.jpg';
        ZuschnittApiTest::jpeg($this->uploadDir . '/' . $zPfad, 200, 200);
        $z = Fabrik::einfuegen('verlegeort_foto_zuschnitte', [
            'verlegeort_foto_id' => $foto, 'ecken' => '[[0,0],[200,0],[200,200],[0,200]]', 'reihenfolge' => 1,
            'dateipfad' => $zPfad, 'erstellt_von' => 'test', 'geaendert_von' => 'test',
        ]);

        $c = $this->editor();
        $this->assertSame(320, self::breite($c->get("/bilder/ortfoto/$foto/320")));
        $this->assertSame(200, self::breite($c->get("/bilder/zuschnitt/$z/320")), 'nie vergrößern');
    }
}
