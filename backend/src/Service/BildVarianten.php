<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Logger;
use Stolpersteine\Website\Konfig;

/**
 * Verkleinerte Bildvarianten (320/800/1600 px Breite) für Website und Verwaltung.
 *
 * - Quelle ist die lokale Datei; fehlt sie, das Commons-Foto (einmal serverseitig geholt,
 *   in passender Breite über Special:FilePath).
 * - Ergebnis liegt im Cache (storage/cache/bilder/<typ>/…); der Schlüssel enthält Pfad und
 *   Änderungszeit der Quelle, ein ersetztes Foto erzeugt also eine neue Variante.
 * - WebP, wenn der Browser es annimmt, sonst JPEG. EXIF-Ausrichtung wird angewendet.
 *
 * Wer das Bild sehen darf, prüft der Aufrufer (Website: nur freigegeben; Verwaltung: angemeldet).
 */
final class BildVarianten
{
    // 160: Mini-Vorschau (Listen); 480: Kacheln am Handy; 1200: Hauptbild am Handy mit 3-fach-Display (statt 1600)
    public const GROESSEN = [160, 320, 480, 800, 1200, 1600];
    private const QUALITAET_JPEG = 82;
    private const QUALITAET_WEBP = 80;

    /**
     * Sendet die Variante oder einen Fehlerstatus und beendet die Anfrage.
     *
     * @param string      $typ          Cache-Bereich (stein, ortfoto, zuschnitt)
     * @param string|null $lokal        Pfad relativ zum Upload-Verzeichnis
     * @param string|null $commons      Commons-Dateiname (genutzt, wenn keine lokale Datei da ist)
     * @param string      $cacheControl Cache-Control-Header für den Browser
     */
    public function ausliefern(string $typ, int $id, int $groesse, ?string $lokal, ?string $commons, string $cacheControl): never
    {
        if (!in_array($groesse, self::GROESSEN, true)) {
            $this->fehler(404, 'Ungültige Bildgröße');
        }
        $quelle = $this->quelle($lokal, $commons);
        if ($quelle === null) {
            Logger::get()->debug('Bildvariante: keine Quelle', ['typ' => $typ, 'id' => $id]);
            $this->fehler(404, 'Bilddatei nicht verfügbar');
        }

        $webp   = function_exists('imagewebp') && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'image/webp');
        $endung = $webp ? 'webp' : 'jpg';
        $datei  = Konfig::cacheDir() . "/bilder/$typ/{$id}_{$groesse}_{$quelle['schluessel']}.$endung";

        if (!is_file($datei)) {
            $original = $this->original($quelle, $groesse);
            if ($original === null) {
                $this->fehler(404, 'Bilddatei nicht verfügbar');
            }
            if (!$this->skalieren($original, $datei, $groesse, $webp)) {
                $this->fehler(500, 'Bild konnte nicht erzeugt werden');
            }
        }

        $etag = '"' . md5(basename($datei) . filemtime($datei)) . '"';
        header('Cache-Control: ' . $cacheControl);
        header('ETag: ' . $etag);
        header('Vary: Accept');
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
        header('Content-Type: ' . ($webp ? 'image/webp' : 'image/jpeg'));
        header('Content-Length: ' . filesize($datei));
        readfile($datei);
        exit;
    }

    /** @return array{lokal: ?string, commons: ?string, schluessel: string}|null */
    public function quelle(?string $lokal, ?string $commons): ?array
    {
        $lokalPfad = null;
        if ($lokal !== null && $lokal !== '') {
            $basis = realpath(Konfig::uploadDir());
            $pfad  = $basis !== false ? realpath($basis . '/' . ltrim($lokal, '/')) : false;
            // nur Dateien innerhalb des Upload-Verzeichnisses
            if ($pfad !== false && str_starts_with($pfad, $basis . DIRECTORY_SEPARATOR) && is_file($pfad)) {
                $lokalPfad = $pfad;
            }
        }
        $commons = ($commons !== null && $commons !== '') ? $commons : null;
        if ($lokalPfad === null && $commons === null) {
            return null;
        }
        return [
            'lokal'      => $lokalPfad,
            'commons'    => $lokalPfad === null ? $commons : null,
            'schluessel' => substr(md5(($lokalPfad ? 'l:' . $lokal . ':' . filemtime($lokalPfad) : 'c:' . $commons)), 0, 10),
        ];
    }

    /** Pfad einer lesbaren Originaldatei (Commons: zwischengespeicherte Vorschau in passender Breite) */
    private function original(array $quelle, int $groesse): ?string
    {
        if ($quelle['lokal'] !== null) {
            return $quelle['lokal'];
        }

        $roh = Konfig::cacheDir() . '/bilder/commons/' . $quelle['schluessel'] . '_' . $groesse . '.bin';
        if (is_file($roh) && filesize($roh) > 0) {
            return $roh;
        }

        $name = str_replace(' ', '_', (string) $quelle['commons']);
        $url  = 'https://commons.wikimedia.org/wiki/Special:FilePath/' . rawurlencode($name) . '?width=' . $groesse;
        [$status, $daten, $typ] = $this->laden($url);
        if ($status !== 200 || $daten === '' || !str_starts_with((string) $typ, 'image/')) {
            Logger::get()->warning('Commons-Bild konnte nicht geladen werden', ['datei' => $name, 'status' => $status, 'typ' => $typ]);
            return null;
        }
        $this->verzeichnis(dirname($roh));
        file_put_contents($roh, $daten, LOCK_EX);
        Logger::get()->info('Commons-Bild zwischengespeichert', ['datei' => $name, 'breite' => $groesse, 'bytes' => strlen($daten)]);
        return $roh;
    }

    /** @return array{0: int, 1: string, 2: ?string} Status, Inhalt, Content-Type */
    private function laden(string $url): array
    {
        if (!function_exists('curl_init')) {
            $daten = HttpClient::get($url, 20);
            return [$daten === false ? 0 : 200, (string) $daten, 'image/jpeg'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_USERAGENT      => HttpClient::userAgent(),
        ]);
        $daten  = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $typ    = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: null;
        return [$status, is_string($daten) ? $daten : '', $typ];
    }

    private function skalieren(string $original, string $ziel, int $breite, bool $webp): bool
    {
        $info = @getimagesize($original);
        if ($info === false) {
            Logger::get()->warning('Bilddatei nicht lesbar', ['datei' => basename($original)]);
            return false;
        }
        $bild = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($original),
            IMAGETYPE_PNG  => @imagecreatefrompng($original),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($original) : false,
            IMAGETYPE_GIF  => @imagecreatefromgif($original),
            default        => false,
        };
        if ($bild === false) {
            Logger::get()->warning('Bildformat nicht unterstützt', ['datei' => basename($original), 'typ' => $info['mime'] ?? null]);
            return false;
        }

        $bild = $this->exifDrehen($bild, $original, $info[2]);
        $w = imagesx($bild);
        $h = imagesy($bild);
        if ($w > $breite) {
            $hoehe = max(1, (int) round($h * $breite / $w));
            $neu   = imagecreatetruecolor($breite, $hoehe);
            if ($neu !== false && imagecopyresampled($neu, $bild, 0, 0, 0, 0, $breite, $hoehe, $w, $h)) {
                $bild = $neu;
            }
        }

        $this->verzeichnis(dirname($ziel));
        $tmp = $ziel . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok  = $webp ? imagewebp($bild, $tmp, self::QUALITAET_WEBP) : imagejpeg($bild, $tmp, self::QUALITAET_JPEG);
        if (!$ok || !rename($tmp, $ziel)) {
            @unlink($tmp);
            Logger::get()->error('Bild konnte nicht gespeichert werden', ['ziel' => $ziel]);
            return false;
        }
        Logger::get()->debug('Bild erzeugt', ['ziel' => basename($ziel)]);
        return true;
    }

    /** JPEG-Ausrichtung aus EXIF anwenden (Handyfotos) */
    private function exifDrehen(\GdImage $bild, string $datei, int $typ): \GdImage
    {
        if ($typ !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
            return $bild;
        }
        $exif = @exif_read_data($datei);
        $winkel = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180, 6 => -90, 8 => 90, default => 0,
        };
        if ($winkel === 0) {
            return $bild;
        }
        $gedreht = imagerotate($bild, $winkel, 0);
        if ($gedreht === false) {
            return $bild;
        }
        return $gedreht;
    }

    private function verzeichnis(string $pfad): void
    {
        if (!is_dir($pfad) && !@mkdir($pfad, 0775, true) && !is_dir($pfad)) {
            Logger::get()->error('Cache-Verzeichnis kann nicht angelegt werden', ['pfad' => $pfad]);
        }
    }

    private function fehler(int $status, string $meldung): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $meldung;
        exit;
    }
}
