<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Integration;

use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\FotoService;
use Stolpersteine\Tests\Support\DbTestCase;
use Stolpersteine\Tests\Support\Fabrik;
use Stolpersteine\Website\Konfig;

/**
 * Vollbild zurückholen (4c): Der Download von Commons wird gegen den gemeldeten SHA-1 geprüft,
 * der SHA-1 wird gemerkt und bei einem anderen Commons-Namen verworfen. Commons gestubbt (kein Netz).
 */
final class VollbildZurueckTest extends DbTestCase
{
    private function fotoService(string $inhalt, ?string $commonsSha1): FotoService
    {
        return new class ($inhalt, $commonsSha1) extends FotoService {
            public function __construct(private string $inhalt, private ?string $sha1)
            {
                parent::__construct();
            }

            public function fetchCommonsInfo(string $dateiname): array
            {
                return ['url' => 'https://example.org/' . $dateiname, 'sha1' => $this->sha1, 'autor' => 'Jemand',
                        'lizenz_name' => 'CC BY-SA 4.0', 'lizenz_url' => null, 'hochgeladen_von' => 'Jemand'];
            }

            public function downloadBild(string $sourceUrl, string $dateiname): array
            {
                $pfad = 'vollbild_zurueck_' . getmypid() . '/' . bin2hex(random_bytes(4)) . '_' . $dateiname;
                @mkdir(dirname(Konfig::uploadDir() . '/' . $pfad), 0775, true);
                file_put_contents(Konfig::uploadDir() . '/' . $pfad, $this->inhalt);
                return ['dateipfad' => $pfad, 'hash' => hash('sha256', $this->inhalt)];
            }
        };
    }

    public function testDownloadMitPassendemSha1(): void
    {
        $import = $this->fotoService('bild', sha1('bild'))->commonsImport('Bild.jpg');
        $this->assertSame(sha1('bild'), $import['commons_sha1']);
        $this->assertFileExists(Konfig::uploadDir() . '/' . $import['foto_pfad']);
    }

    public function testDownloadMitAbweichendemSha1WirdVerworfen(): void
    {
        $vorher = glob(Konfig::uploadDir() . '/vollbild_zurueck_' . getmypid() . '/*') ?: [];
        try {
            $this->fotoService('halb', sha1('ganz'))->commonsImport('Kaputt.jpg');
            $this->fail('FotoException erwartet');
        } catch (FotoException $e) {
            $this->assertSame(502, $e->getCode());
        }
        $this->assertSame($vorher, glob(Konfig::uploadDir() . '/vollbild_zurueck_' . getmypid() . '/*') ?: [], 'Datei wieder entfernt');
    }

    public function testSha1WirdGemerktUndBeiAnderemNamenVerworfen(): void
    {
        $repo = new VerlegeortFotoRepository();
        $foto = Fabrik::ortFoto(['wikimedia_commons' => 'A.jpg']);

        $repo->update($foto, ['foto_pfad' => 'x/a.jpg', 'commons_sha1' => sha1('a')], 'test');
        $z = $this->zeile('SELECT commons_sha1, commons_geprueft_am FROM verlegeort_fotos WHERE id = ?', [$foto]);
        $this->assertSame(sha1('a'), $z['commons_sha1']);
        $this->assertNotNull($z['commons_geprueft_am']);

        $repo->update($foto, ['wikimedia_commons' => 'A.jpg', 'beschreibung' => 'x'], 'test');
        $this->assertSame(sha1('a'), $this->wert('SELECT commons_sha1 FROM verlegeort_fotos WHERE id = ?', [$foto]), 'gleicher Name: bleibt');

        $repo->update($foto, ['wikimedia_commons' => 'B.jpg'], 'test');
        $this->assertNull($this->wert('SELECT commons_sha1 FROM verlegeort_fotos WHERE id = ?', [$foto]), 'anderer Name: verworfen');

        // Steine: Foto-Endpunkte und allgemeines Formular
        $steine = new StolpersteinRepository();
        $stein  = Fabrik::stein(['wikimedia_commons' => 'S.jpg']);
        $steine->updateFoto($stein, ['foto_pfad' => 'x/s.jpg', 'commons_sha1' => sha1('s')], 'test');
        $this->assertSame(sha1('s'), $this->wert('SELECT commons_sha1 FROM stolpersteine WHERE id = ?', [$stein]));
        $steine->updateFoto($stein, ['wikimedia_commons' => 'T.jpg'], 'test');
        $this->assertNull($this->wert('SELECT commons_sha1 FROM stolpersteine WHERE id = ?', [$stein]));

        $steine->updateFoto($stein, ['commons_sha1' => sha1('t')], 'test');
        $daten = $this->zeile('SELECT * FROM stolpersteine WHERE id = ?', [$stein]);
        $steine->update($stein, $daten, 'test');
        $this->assertSame(sha1('t'), $this->wert('SELECT commons_sha1 FROM stolpersteine WHERE id = ?', [$stein]), 'Formular mit gleichem Namen');
        $steine->update($stein, ['wikimedia_commons' => 'U.jpg'] + $daten, 'test');
        $this->assertNull($this->wert('SELECT commons_sha1 FROM stolpersteine WHERE id = ?', [$stein]));
    }
}
