<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Config;
use Stolpersteine\Config\Logger;

/**
 * Tabellenneutrale Foto-Logik für Stolpersteine und Verlegeort-Fotos:
 * Commons-Infos, Download von Commons, SHA1-Vergleich, EXIF.
 *
 * Fehler werden als FotoException geworfen; der Code ist der passende HTTP-Status.
 */
class FotoService
{
    /** Zeitlimit (Sekunden) für den Download eines Bildes von Commons */
    public const DOWNLOAD_TIMEOUT = 90;

    private const COMMONS_API = 'https://commons.wikimedia.org/w/api.php';

    private const BILD_TYPEN = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/tiff' => 'tif',
    ];

    private string $uploadDir;

    public function __construct()
    {
        $this->uploadDir = Config::get('app')['upload_dir'];
    }

    /**
     * Normalisiert Commons-Eingaben auf reinen Dateinamen:
     *   "Stolperstein_Berlin.jpg"
     *   "File:Stolperstein_Berlin.jpg"
     *   "https://commons.wikimedia.org/wiki/File:Stolperstein_Berlin.jpg"
     */
    public function parseCommonsDateiname(string $eingabe): string
    {
        $eingabe = trim($eingabe);
        if ($eingabe === '') {
            return '';
        }

        // URL-Pfad: letztes Segment nach dem letzten /
        if (str_contains($eingabe, '/')) {
            $eingabe = basename(parse_url($eingabe, PHP_URL_PATH) ?? $eingabe);
        }

        // "File:" / "Datei:" Prefix entfernen
        $eingabe = preg_replace('/^(File|Datei):/i', '', $eingabe);

        // Aus der Adresszeile kopierte Namen sind URL-kodiert (Stra%C3%9Fe) – als echten Dateinamen speichern
        return trim(rawurldecode($eingabe));
    }

    /**
     * Fragt die Commons-API ab: Download-URL, SHA1 und Lizenzdaten.
     *
     * @return array{url: ?string, sha1: ?string, autor: string, lizenz_name: ?string, lizenz_url: ?string}
     */
    public function fetchCommonsInfo(string $dateiname): array
    {
        $url = self::COMMONS_API . '?' . http_build_query([
            'action'  => 'query',
            'titles'  => 'File:' . $dateiname,
            'prop'    => 'imageinfo',
            'iiprop'  => 'url|sha1|extmetadata|user',
            'iiextmetadatalanguage' => 'de',
            'format'  => 'json',
            // nicht aus dem Wikimedia-CDN-Cache (sonst bis zu 1 h veraltet; eindeutige requestid erzwingt frische Antwort)
            'maxage'    => 0,
            'smaxage'   => 0,
            'requestid' => bin2hex(random_bytes(6)),
        ]);

        $json = HttpClient::get($url);
        if ($json === false) {
            Logger::get()->error('Commons-API nicht erreichbar', ['datei' => $dateiname]);
            throw new FotoException('Wikimedia Commons API nicht erreichbar.', 502);
        }

        $data  = json_decode($json, true);
        if (!is_array($data)) {
            Logger::get()->warning('Commons-API: keine gültige Antwort', ['datei' => $dateiname, 'antwort' => mb_substr(trim($json), 0, 200)]);
            throw new FotoException(stripos($json, 'too many requests') !== false
                ? 'Commons drosselt gerade die Anfragen dieses Servers – bitte in einer Minute noch einmal versuchen.'
                : 'Unerwartete Antwort von Commons – bitte gleich noch einmal versuchen.', 503);
        }
        $pages = $data['query']['pages'] ?? [];
        $page  = reset($pages);

        if ($page === false || isset($page['missing'])) {
            Logger::get()->warning('Commons-Datei nicht gefunden', ['datei' => $dateiname]);
            throw new FotoException("Commons-Datei nicht gefunden: $dateiname", 404);
        }

        $info = $page['imageinfo'][0] ?? [];
        $meta = $info['extmetadata'] ?? [];

        return [
            'url'         => $info['url']  ?? null,
            'sha1'        => $info['sha1'] ?? null,
            'autor'       => trim(strip_tags($meta['Artist']['value'] ?? '')),
            'lizenz_name' => $meta['LicenseShortName']['value'] ?? null,
            'lizenz_url'  => $meta['LicenseUrl']['value']       ?? null,
            'hochgeladen_von' => $info['user'] ?? null,
        ];
    }

    /**
     * Lizenzfelder für eine Commons-Datei: Stammt sie vom eigenen Commons-Konto
     * (BotPassword-Benutzer bzw. konfigurierter Autor), gilt sie als eigenes Foto –
     * dann ohne fremde Lizenzangaben, wie bei lokal hochgeladenen eigenen Fotos.
     *
     * @return array{foto_eigenes: int, foto_lizenz_autor: ?string, foto_lizenz_name: ?string, foto_lizenz_url: ?string}
     */
    public function lizenzFelder(array $info): array
    {
        $cfg   = CommonsUploadService::konfiguration();
        $eigen = self::istEigeneDatei(
            $info['hochgeladen_von'] ?? null,
            (string) ($info['autor'] ?? ''),
            CommonsUploadService::benutzer(),
            isset($cfg['autor']) ? (string) $cfg['autor'] : null,
        );
        if ($eigen) {
            Logger::get()->debug('Commons-Datei stammt vom eigenen Konto', ['von' => $info['hochgeladen_von'] ?? null]);
            return ['foto_eigenes' => 1, 'foto_lizenz_autor' => null, 'foto_lizenz_name' => null, 'foto_lizenz_url' => null];
        }
        return [
            'foto_eigenes'      => 0,
            'foto_lizenz_autor' => ($info['autor'] ?? '') !== '' ? $info['autor'] : null,
            'foto_lizenz_name'  => $info['lizenz_name'] ?? null,
            'foto_lizenz_url'   => $info['lizenz_url'] ?? null,
        ];
    }

    /** Gehört die Datei dem eigenen Konto? Hochlader = Commons-Benutzer, sonst Urheber = konfigurierter Autor */
    public static function istEigeneDatei(?string $hochlader, string $urheber, ?string $benutzer, ?string $autorKonfig): bool
    {
        $norm = static fn(?string $n): string => mb_strtolower(trim(str_replace('_', ' ', (string) $n)));

        if ($benutzer !== null && $benutzer !== '' && $hochlader !== null && $norm($hochlader) === $norm($benutzer)) {
            return true;
        }
        if ($autorKonfig !== null && $autorKonfig !== '' && $urheber !== '') {
            // "[[User:X|Jörg Schönebaum]]" → "Jörg Schönebaum"
            $anzeige = preg_replace('/\[\[[^|\]]*\|([^\]]*)\]\]/', '$1', $autorKonfig);
            $anzeige = preg_replace('/\[\[(?:User:)?([^\]]*)\]\]/i', '$1', $anzeige);
            if ($norm(strip_tags($anzeige)) === $norm($urheber)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lädt ein Bild von einer URL herunter und speichert es in uploads/YYYY/MM/.
     *
     * @return array{dateipfad: string, hash: string}
     */
    public function downloadBild(string $sourceUrl, string $dateiname): array
    {
        // Originale auf Commons sind oft 5–20 MB groß
        $bildDaten = HttpClient::get($sourceUrl, self::DOWNLOAD_TIMEOUT);
        if ($bildDaten === false) {
            Logger::get()->error('Bild-Download von Commons fehlgeschlagen', ['url' => $sourceUrl]);
            throw new FotoException('Bild konnte nicht von Commons heruntergeladen werden.', 502);
        }

        // Temporäre Datei für MIME-Erkennung
        $tmpFile = tempnam(sys_get_temp_dir(), 'commons_');
        file_put_contents($tmpFile, $bildDaten);

        $mime = mime_content_type($tmpFile);
        if (!isset(self::BILD_TYPEN[$mime])) {
            unlink($tmpFile);
            throw new FotoException("Nicht erlaubter Bildtyp: $mime", 422);
        }

        $erweiterung = self::BILD_TYPEN[$mime];
        $hash        = hash_file('sha256', $tmpFile);

        $unterverz = date('Y') . '/' . date('m');
        $zielDir   = $this->uploadDir . '/' . $unterverz;
        if (!is_dir($zielDir)) {
            mkdir($zielDir, 0755, true);
        }

        $basisname   = preg_replace('/[^a-zA-Z0-9_\-]/', '_', pathinfo($dateiname, PATHINFO_FILENAME));
        $basisname   = substr($basisname, 0, 50);
        $zieldatei   = substr($hash, 0, 8) . '_' . $basisname . '.' . $erweiterung;
        $relativPfad = $unterverz . '/' . $zieldatei;

        if (!copy($tmpFile, $zielDir . '/' . $zieldatei)) {
            unlink($tmpFile);
            Logger::get()->error('Heruntergeladenes Bild konnte nicht gespeichert werden', ['ziel' => $relativPfad]);
            throw new FotoException('Bild konnte nicht gespeichert werden.', 500);
        }
        unlink($tmpFile);

        return ['dateipfad' => $relativPfad, 'hash' => $hash];
    }

    /**
     * Holt Lizenzdaten und Bild von Commons und speichert das Bild lokal.
     *
     * Prüft den SHA-1 der heruntergeladenen Datei gegen Commons (sonst FotoException 502).
     *
     * @return array{foto_pfad: string, hash: string, wikimedia_commons: string, commons_sha1: ?string,
     *               foto_lizenz_autor: string, foto_lizenz_name: ?string, foto_lizenz_url: ?string}
     */
    public function commonsImport(string $dateiname): array
    {
        $info = $this->fetchCommonsInfo($dateiname);
        if (empty($info['url'])) {
            throw new FotoException('Download-URL der Commons-Datei fehlt.', 502);
        }
        $datei = $this->downloadBild($info['url'], $dateiname);

        // Vollständig und unverändert angekommen? SHA-1 muss dem von Commons gemeldeten entsprechen
        $sha1 = $this->sha1Lokal($datei['dateipfad']);
        if (!empty($info['sha1']) && $sha1 !== strtolower((string) $info['sha1'])) {
            @unlink($this->uploadDir . '/' . $datei['dateipfad']);
            Logger::get()->error('Commons-Download: SHA-1 stimmt nicht', ['datei' => $dateiname, 'lokal' => $sha1, 'commons' => $info['sha1']]);
            throw new FotoException('Das heruntergeladene Bild stimmt nicht mit Commons überein (unvollständig?) – bitte noch einmal versuchen.', 502);
        }

        Logger::get()->info('Bild von Commons importiert', ['datei' => $dateiname, 'pfad' => $datei['dateipfad']]);

        return [
            'foto_pfad'         => $datei['dateipfad'],
            'hash'              => $datei['hash'],
            'wikimedia_commons' => $dateiname,
            'commons_sha1'      => $sha1,
        ] + $this->lizenzFelder($info);
    }

    /**
     * Vergleicht die lokale Datei per SHA1 mit der Commons-Datei.
     * identisch = null, wenn keine lokale Datei vorhanden ist.
     */
    /**
     * Breite und Höhe in angezeigter Ausrichtung (EXIF-Orientierung 5–8 vertauscht die Seiten) –
     * dasselbe Koordinatensystem wie die Zuschnitt-Ecken. null, wenn die Datei fehlt oder kein Bild ist.
     *
     * @return array{0: int, 1: int}|null
     */
    public function anzeigeGroesse(?string $fotoPfad): ?array
    {
        if (empty($fotoPfad)) {
            return null;
        }
        $datei = $this->uploadDir . '/' . $fotoPfad;
        $info  = is_file($datei) ? @getimagesize($datei) : false;
        if ($info === false || $info[0] <= 0 || $info[1] <= 0) {
            return null;
        }
        $orientierung = 1;
        if (($info[2] ?? null) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientierung = (int) ((@exif_read_data($datei))['Orientation'] ?? 1);
        }
        return $orientierung >= 5 && $orientierung <= 8 ? [$info[1], $info[0]] : [$info[0], $info[1]];
    }

    /** SHA-1 der lokalen Datei (wie Commons sie berechnet), null wenn keine Datei da ist */
    public function sha1Lokal(?string $fotoPfad): ?string
    {
        if (empty($fotoPfad)) {
            return null;
        }
        $pfad = $this->uploadDir . '/' . $fotoPfad;
        return is_file($pfad) ? (sha1_file($pfad) ?: null) : null;
    }

    public function vergleich(?string $fotoPfad, string $commonsDatei): array
    {
        $hashLokal = null;
        if (!empty($fotoPfad)) {
            $lokalPfad = $this->uploadDir . '/' . $fotoPfad;
            if (is_file($lokalPfad)) {
                $hashLokal = sha1_file($lokalPfad);
            }
        }

        $info        = $this->fetchCommonsInfo($commonsDatei);
        $hashCommons = $info['sha1'];

        if ($hashCommons === null) {
            throw new FotoException('Hash der Commons-Datei konnte nicht ermittelt werden.', 502);
        }

        $ergebnis = [
            'identisch'          => $hashLokal !== null ? ($hashLokal === $hashCommons) : null,
            'hash_lokal'         => $hashLokal,
            'hash_commons'       => $hashCommons,
            'commons_autor'      => $info['autor'],
            'commons_lizenz'     => $info['lizenz_name'],
            'commons_lizenz_url' => $info['lizenz_url'],
        ];

        Logger::get()->debug('Foto-Vergleich mit Commons', [
            'datei'     => $commonsDatei,
            'identisch' => $ergebnis['identisch'],
        ]);

        return $ergebnis;
    }

    /**
     * Kopiert eine lokale Datei unter neuem Namen (gleicher Ordner wie neue Uploads).
     * Gibt den relativen Pfad der Kopie zurück.
     */
    public function dateiKopieren(string $quellPfad, string $basisname): string
    {
        $quelle = $this->uploadDir . '/' . $quellPfad;
        if (!is_file($quelle)) {
            throw new FotoException('Quelldatei nicht gefunden: ' . $quellPfad, 404);
        }
        $hash      = hash_file('sha256', $quelle);
        $unterverz = date('Y') . '/' . date('m');
        if (!is_dir($this->uploadDir . '/' . $unterverz)) {
            mkdir($this->uploadDir . '/' . $unterverz, 0755, true);
        }
        $name  = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '_', $basisname) ?? 'foto', 0, 50);
        $ziel  = $unterverz . '/' . substr($hash, 0, 8) . '_' . $name . '.' . (pathinfo($quellPfad, PATHINFO_EXTENSION) ?: 'jpg');
        if (!copy($quelle, $this->uploadDir . '/' . $ziel)) {
            throw new FotoException('Datei konnte nicht kopiert werden.', 500);
        }
        return $ziel;
    }

    /**
     * Dreht eine lokale Bilddatei im Uhrzeigersinn um 90, 180 oder 270 Grad.
     *
     * Eine EXIF-Orientierung wird vorher angewendet, damit sich die Drehung auf das bezieht,
     * was der Browser anzeigt. Die gedrehte Datei bekommt einen neuen Namen (Hash-Präfix);
     * die alte wird gelöscht. EXIF-Daten gehen dabei verloren (Datum/GPS stehen in der DB).
     *
     * @return array{dateipfad: string, hash: string, breite: int, hoehe: int,
     *               alt_breite: int, alt_hoehe: int}  Maße vor/nach der Drehung (angezeigte Ausrichtung)
     */
    public function drehen(string $fotoPfad, int $grad): array
    {
        if (!in_array($grad, [90, 180, 270], true)) {
            throw new FotoException('Ungültiger Drehwinkel.', 422);
        }

        [$bild, $mime, $datei] = $this->bildLaden($fotoPfad, 'gedreht');
        $altBreite = imagesx($bild);
        $altHoehe  = imagesy($bild);

        // imagerotate dreht gegen den Uhrzeigersinn
        $gedreht = imagerotate($bild, 360 - $grad, 0);
        imagedestroy($bild);
        if ($gedreht === false) {
            throw new FotoException('Drehen fehlgeschlagen.', 500);
        }

        $ergebnis = $this->bildSpeichern($gedreht, $mime, $fotoPfad, $datei, 'Gedrehtes');
        Logger::get()->info('Bild gedreht', ['alt' => $fotoPfad, 'neu' => $ergebnis['dateipfad'], 'grad' => $grad]);

        return $ergebnis + ['alt_breite' => $altBreite, 'alt_hoehe' => $altHoehe];
    }

    /**
     * Schneidet eine lokale Bilddatei auf ein Rechteck zu.
     *
     * Das Rechteck wird relativ zur angezeigten Ausrichtung angegeben (EXIF-Orientierung
     * wird vorher angewendet), als Anteile 0–1 von Breite und Höhe. Die neue Datei bekommt
     * einen neuen Namen (Hash-Präfix); die alte wird gelöscht.
     *
     * @return array{dateipfad: string, hash: string, breite: int, hoehe: int,
     *               alt_breite: int, alt_hoehe: int, versatz_x: int, versatz_y: int}
     */
    public function zuschneiden(string $fotoPfad, float $x, float $y, float $b, float $h): array
    {
        foreach ([$x, $y, $b, $h] as $wert) {
            if (!is_finite($wert) || $wert < 0 || $wert > 1) {
                throw new FotoException('Ungültiger Ausschnitt.', 422);
            }
        }

        [$bild, $mime, $datei] = $this->bildLaden($fotoPfad, 'zugeschnitten');
        $altBreite = imagesx($bild);
        $altHoehe  = imagesy($bild);

        $px = (int) round($x * $altBreite);
        $py = (int) round($y * $altHoehe);
        $pb = (int) round(min($b, 1 - $x) * $altBreite);
        $ph = (int) round(min($h, 1 - $y) * $altHoehe);
        if ($pb < 20 || $ph < 20) {
            imagedestroy($bild);
            throw new FotoException('Der Ausschnitt ist zu klein.', 422);
        }
        if ($px === 0 && $py === 0 && $pb >= $altBreite && $ph >= $altHoehe) {
            imagedestroy($bild);
            throw new FotoException('Der Ausschnitt umfasst das ganze Bild – nichts zu tun.', 422);
        }

        $zugeschnitten = imagecrop($bild, ['x' => $px, 'y' => $py, 'width' => $pb, 'height' => $ph]);
        imagedestroy($bild);
        if ($zugeschnitten === false) {
            throw new FotoException('Zuschneiden fehlgeschlagen.', 500);
        }

        $ergebnis = $this->bildSpeichern($zugeschnitten, $mime, $fotoPfad, $datei, 'Zugeschnittenes');
        Logger::get()->info('Bild zugeschnitten', [
            'alt' => $fotoPfad, 'neu' => $ergebnis['dateipfad'],
            'ausschnitt' => [$px, $py, $pb, $ph], 'vorher' => [$altBreite, $altHoehe],
        ]);

        return $ergebnis + ['alt_breite' => $altBreite, 'alt_hoehe' => $altHoehe, 'versatz_x' => $px, 'versatz_y' => $py];
    }

    /**
     * Lädt eine lokale Bilddatei als GD-Bild, mit angewendeter EXIF-Orientierung.
     *
     * @return array{0: \GdImage, 1: string, 2: string}  Bild, MIME-Typ, absoluter Pfad
     */
    private function bildLaden(string $fotoPfad, string $wozu): array
    {
        $datei = $this->uploadDir . '/' . $fotoPfad;
        if (!is_file($datei)) {
            throw new FotoException('Lokale Datei nicht gefunden.', 404);
        }

        $mime = mime_content_type($datei);
        $laden = [
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png'  => 'imagecreatefrompng',
            'image/webp' => 'imagecreatefromwebp',
        ];
        if (!isset($laden[$mime])) {
            throw new FotoException("Dieses Bildformat kann nicht $wozu werden (nur JPEG, PNG, WebP).", 422);
        }

        // Große Handyfotos brauchen als GD-Bild mehrere hundert MB
        ini_set('memory_limit', '1024M');

        $bild = @$laden[$mime]($datei);
        if ($bild === false) {
            Logger::get()->error('Bild nicht lesbar', ['pfad' => $fotoPfad, 'wozu' => $wozu]);
            throw new FotoException('Bild konnte nicht gelesen werden.', 422);
        }

        // EXIF-Orientierung einbacken, damit sich alles auf die angezeigte Ausrichtung bezieht
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $orientierung = (int) ((@exif_read_data($datei))['Orientation'] ?? 1);
            $bild = $this->exifOrientierungAnwenden($bild, $orientierung);
        }
        return [$bild, $mime, $datei];
    }

    /**
     * Speichert ein bearbeitetes GD-Bild unter neuem Namen (Hash-Präfix, damit Browser-Caches
     * nicht das alte Bild zeigen) und löscht die alte Datei. Gibt das GD-Bild frei.
     *
     * @return array{dateipfad: string, hash: string, breite: int, hoehe: int}
     */
    private function bildSpeichern(\GdImage $bild, string $mime, string $fotoPfad, string $datei, string $was): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'bild_');
        $ok  = match ($mime) {
            'image/jpeg' => imagejpeg($bild, $tmp, 92),
            'image/png'  => imagepng($bild, $tmp, 6),
            'image/webp' => imagewebp($bild, $tmp, 90),
        };
        $breite = imagesx($bild);
        $hoehe  = imagesy($bild);
        imagedestroy($bild);

        if (!$ok) {
            @unlink($tmp);
            throw new FotoException("$was Bild konnte nicht gespeichert werden.", 500);
        }

        $hash      = hash_file('sha256', $tmp);
        $verz      = dirname($fotoPfad);
        $name      = preg_replace('/^[0-9a-f]{8}_/', '', basename($fotoPfad));
        $neuerPfad = ($verz !== '.' ? $verz . '/' : '') . substr($hash, 0, 8) . '_' . $name;

        if (!rename($tmp, $this->uploadDir . '/' . $neuerPfad)) {
            @unlink($tmp);
            throw new FotoException("$was Bild konnte nicht gespeichert werden.", 500);
        }
        chmod($this->uploadDir . '/' . $neuerPfad, 0644);
        if ($neuerPfad !== $fotoPfad) {
            @unlink($datei);
        }

        return ['dateipfad' => $neuerPfad, 'hash' => $hash, 'breite' => $breite, 'hoehe' => $hoehe];
    }

    /** Wendet einen EXIF-Orientation-Wert (1–8) auf ein GD-Bild an */
    private function exifOrientierungAnwenden(\GdImage $bild, int $orientierung): \GdImage
    {
        if (in_array($orientierung, [2, 4, 5, 7], true)) {
            imageflip($bild, IMG_FLIP_HORIZONTAL);
        }
        $winkel = match ($orientierung) {
            3, 4 => 180,
            6, 7 => 270,   // imagerotate dreht gegen den Uhrzeigersinn: 270 = 90° im Uhrzeigersinn
            5, 8 => 90,    // 90° gegen den Uhrzeigersinn
            default => 0,
        };
        if ($winkel === 0) {
            return $bild;
        }
        $gedreht = imagerotate($bild, $winkel, 0);
        imagedestroy($bild);
        return $gedreht;
    }

    /**
     * Rechnet einen Bildpunkt in die Koordinaten nach einer Drehung im Uhrzeigersinn um.
     * $breite/$hoehe sind die Maße VOR der Drehung.
     *
     * @return array{0: float, 1: float}
     */
    public static function punktDrehen(float $x, float $y, int $grad, int $breite, int $hoehe): array
    {
        return match ($grad) {
            90      => [$hoehe - $y, $x],
            180     => [$breite - $x, $hoehe - $y],
            270     => [$y, $breite - $x],
            default => [$x, $y],
        };
    }

    /**
     * Liest Aufnahmedatum und GPS-Position aus den EXIF-Daten einer lokalen Datei.
     *
     * @return array{aufnahme_datum: ?string, lat: ?float, lon: ?float}
     */
    public function exifLesen(string $fotoPfad): array
    {
        $leer  = ['aufnahme_datum' => null, 'lat' => null, 'lon' => null];
        $datei = $this->uploadDir . '/' . $fotoPfad;

        if (!function_exists('exif_read_data') || !is_file($datei)) {
            return $leer;
        }
        if (!in_array(mime_content_type($datei), ['image/jpeg', 'image/tiff'], true)) {
            return $leer;
        }

        $exif = @exif_read_data($datei);
        if (!is_array($exif)) {
            Logger::get()->debug('Keine EXIF-Daten lesbar', ['pfad' => $fotoPfad]);
            return $leer;
        }

        $datum = null;
        $roh   = $exif['DateTimeOriginal'] ?? $exif['DateTime'] ?? null;
        if (is_string($roh)) {
            $dt = \DateTime::createFromFormat('Y:m:d H:i:s', trim($roh));
            if ($dt !== false) {
                $datum = $dt->format('Y-m-d H:i:s');
            }
        }

        $lat = $this->gpsKoordinate($exif['GPSLatitude'] ?? null, $exif['GPSLatitudeRef'] ?? 'N');
        $lon = $this->gpsKoordinate($exif['GPSLongitude'] ?? null, $exif['GPSLongitudeRef'] ?? 'E');

        return ['aufnahme_datum' => $datum, 'lat' => $lat, 'lon' => $lon];
    }

    /** EXIF-GPS ([Grad, Minuten, Sekunden] als Brüche) in Dezimalgrad umrechnen. */
    private function gpsKoordinate(mixed $teile, mixed $ref): ?float
    {
        if (!is_array($teile) || count($teile) < 3) {
            return null;
        }
        $wert = function (mixed $bruch): float {
            if (is_string($bruch) && str_contains($bruch, '/')) {
                [$z, $n] = explode('/', $bruch, 2);
                return (float) $n !== 0.0 ? (float) $z / (float) $n : 0.0;
            }
            return (float) $bruch;
        };
        $dezimal = $wert($teile[0]) + $wert($teile[1]) / 60 + $wert($teile[2]) / 3600;
        if (in_array(strtoupper((string) $ref), ['S', 'W'], true)) {
            $dezimal = -$dezimal;
        }
        return $dezimal === 0.0 ? null : round($dezimal, 8);
    }
}
