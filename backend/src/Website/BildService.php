<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\OeffentlichRepository;
use Stolpersteine\Service\HttpClient;

/**
 * Liefert Bilder der Website aus: eigene Fotos, Zuschnitte und Commons-Fotos.
 *
 * - Nur Bilder freigegebener Datensätze mit gültigem Nachweis (sonst 404).
 * - Commons-Bilder werden einmal serverseitig geholt und zwischengespeichert:
 *   Besucher laden nichts direkt von Wikimedia.
 */
final class BildService
{
    public const GROESSEN = [320, 800, 1600];
    private const QUALITAET_JPEG = 82;
    private const QUALITAET_WEBP = 80;

    /** Sendet das Bild oder einen Fehlerstatus und beendet die Anfrage */
    public function ausliefern(string $typ, int $id, int $groesse): void
    {
        if (!in_array($groesse, self::GROESSEN, true)) {
            $this->fehler(404, 'Ungültige Bildgröße');
        }
        $quelle = $this->quelle($typ, $id);
        if ($quelle === null) {
            Logger::get()->debug('Bild nicht öffentlich oder unbekannt', ['typ' => $typ, 'id' => $id]);
            $this->fehler(404, 'Bild nicht gefunden');
        }

        $webp   = function_exists('imagewebp') && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'image/webp');
        $endung = $webp ? 'webp' : 'jpg';
        $datei  = $this->cachePfad($typ, $id, $groesse, $quelle['schluessel'], $endung);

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
        header('Cache-Control: public, max-age=2592000');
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

    /**
     * Ermittelt die Bildquelle, wenn das Bild öffentlich gezeigt werden darf.
     * @return array{lokal: ?string, commons: ?string, schluessel: string}|null
     */
    private function quelle(string $typ, int $id): ?array
    {
        $pdo  = Database::connection();
        $frei = OeffentlichRepository::FREI;

        switch ($typ) {
            case 'stein':
                $stmt = $pdo->prepare(
                    "SELECT s.foto_pfad, s.wikimedia_commons, s.foto_eigenes, s.foto_lizenz_name FROM stolpersteine s WHERE s.id = ? AND $frei"
                );
                $stmt->execute([$id]);
                $row = $stmt->fetch();
                if (!$row || !Bildnachweis::erlaubt($row)) {
                    return null;
                }
                return $this->quellDaten($row['foto_pfad'], $row['wikimedia_commons']);

            case 'zuschnitt':
                $stmt = $pdo->prepare(
                    "SELECT z.dateipfad, f.foto_pfad, f.wikimedia_commons, f.foto_eigenes, f.foto_lizenz_name
                     FROM verlegeort_foto_zuschnitte z
                     JOIN verlegeort_fotos f ON f.id = z.verlegeort_foto_id
                     JOIN stolpersteine s ON s.id = z.stolperstein_id
                     WHERE z.id = ? AND $frei"
                );
                $stmt->execute([$id]);
                $row = $stmt->fetch();
                if (!$row || !Bildnachweis::erlaubt($row)) {
                    return null;
                }
                return $this->quellDaten($row['dateipfad'], null);

            case 'ortfoto':
                $stmt = $pdo->prepare(
                    "SELECT f.foto_pfad, f.wikimedia_commons, f.foto_eigenes, f.foto_lizenz_name
                     FROM verlegeort_fotos f
                     WHERE f.id = ? AND EXISTS (SELECT 1 FROM stolpersteine s WHERE s.verlegeort_id = f.verlegeort_id AND $frei)"
                );
                $stmt->execute([$id]);
                $row = $stmt->fetch();
                if (!$row || !Bildnachweis::erlaubt($row)) {
                    return null;
                }
                return $this->quellDaten($row['foto_pfad'], $row['wikimedia_commons']);
        }
        return null;
    }

    private function quellDaten(?string $lokal, ?string $commons): ?array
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

    private function cachePfad(string $typ, int $id, int $groesse, string $schluessel, string $endung): string
    {
        return Konfig::cacheDir() . "/bilder/$typ/{$id}_{$groesse}_{$schluessel}.$endung";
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
