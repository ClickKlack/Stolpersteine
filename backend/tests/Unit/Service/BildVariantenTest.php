<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Stolpersteine\Service\BildVarianten;

/**
 * Vollständigkeitsprüfung der Commons-Rohdaten: GD liest abgeschnittene Dateien ohne Fehler
 * und füllt den Rest grau auf – solche Dateien dürfen nicht in den Cache.
 */
final class BildVariantenTest extends TestCase
{
    private static function jpeg(): string
    {
        $bild = imagecreatetruecolor(40, 30);
        imagefill($bild, 0, 0, imagecolorallocate($bild, 120, 90, 40));
        ob_start();
        imagejpeg($bild, null, 80);
        return (string) ob_get_clean();
    }

    public function testVollstaendigesJpeg(): void
    {
        $this->assertTrue(BildVarianten::vollstaendig(self::jpeg()));
        $this->assertTrue(BildVarianten::vollstaendig(self::jpeg() . "\x00\x00"), 'Nullen nach der Endmarke');
    }

    public function testAbgeschnittenesJpeg(): void
    {
        $daten = self::jpeg();
        $halb  = substr($daten, 0, intdiv(strlen($daten), 2));
        $this->assertFalse(BildVarianten::vollstaendig($halb));
        $this->assertFalse(BildVarianten::vollstaendig(substr($daten, 0, -1)));
        $this->assertFalse(BildVarianten::vollstaendig(''));
    }

    public function testPngUndWebp(): void
    {
        $bild = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($bild);
        $png = (string) ob_get_clean();
        $this->assertTrue(BildVarianten::vollstaendig($png));
        $this->assertFalse(BildVarianten::vollstaendig(substr($png, 0, -20)));

        if (function_exists('imagewebp')) {
            ob_start();
            imagewebp($bild, null, 80);
            $webp = (string) ob_get_clean();
            $this->assertTrue(BildVarianten::vollstaendig($webp));
            $this->assertFalse(BildVarianten::vollstaendig(substr($webp, 0, -10)));
        }
    }

    public function testCacheSchluesselEnthaeltVersion(): void
    {
        // Gleiche Quelle → gleicher Schlüssel (mehrere Steine teilen sich ein Commons-Foto);
        // die Version im Schlüssel verwirft beim Erhöhen alle alten (evtl. defekten) Varianten.
        $a = (new BildVarianten())->quelle(null, 'Stolpersteine_Magdeburg_Paul_Moosbach_Antonie_Moosbach.jpg');
        $b = (new BildVarianten())->quelle(null, 'Stolpersteine_Magdeburg_Paul_Moosbach_Antonie_Moosbach.jpg');
        $this->assertSame($a['schluessel'], $b['schluessel']);
        $alt = substr(md5('c:Stolpersteine_Magdeburg_Paul_Moosbach_Antonie_Moosbach.jpg'), 0, 10);
        $this->assertNotSame($alt, $a['schluessel'], 'Schlüssel ohne Version (vor Dezember 2026) wird nicht mehr verwendet');
    }
}
