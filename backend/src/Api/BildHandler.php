<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Service\BildVarianten;

/**
 * Vorschaubilder für die Verwaltung: verkleinerte Varianten statt der Originale
 * (Galerien, Listen, Commons-Abgleich). Anders als die Website ohne Freigabeprüfung,
 * aber nur für angemeldete Benutzer.
 */
class BildHandler extends BaseHandler
{
    private const TABELLEN = [
        'stein'     => 'SELECT foto_pfad AS lokal, wikimedia_commons AS commons FROM stolpersteine WHERE id = ?',
        'ortfoto'   => 'SELECT foto_pfad AS lokal, wikimedia_commons AS commons FROM verlegeort_fotos WHERE id = ?',
        'zuschnitt' => 'SELECT dateipfad AS lokal, NULL AS commons FROM verlegeort_foto_zuschnitte WHERE id = ?',
    ];

    // GET /bilder/{typ}/{id}/{groesse}   typ: stein|ortfoto|zuschnitt, groesse: 320|800|1600|original
    // Die Adresse kann ?v=<Dateipfad> tragen: ein ersetztes Foto bekommt so eine neue Adresse
    // und darf daher lange im Browser liegen. „original“ liefert die lokale Datei unverändert
    // (unter neutralem Namen; /uploads/ ist nicht öffentlich).
    public function ausliefern(array $params): void
    {
        Auth::required();
        // Viele Bilder je Seite: Sitzung nicht blockieren
        session_write_close();

        $typ      = (string) ($params['typ'] ?? '');
        $id       = $this->intParam($params, 'id');
        $original = ($params['groesse'] ?? '') === 'original';
        $groesse  = $original ? 0 : $this->intParam($params, 'groesse');
        if (!isset(self::TABELLEN[$typ])) {
            Response::error('Unbekannter Bildtyp.', 404);
        }
        $stmt = Database::connection()->prepare(self::TABELLEN[$typ]);
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Logger::get()->debug('Vorschaubild: Datensatz fehlt', ['typ' => $typ, 'id' => $id]);
            Response::error('Bild nicht gefunden.', 404);
        }
        if ($original) {
            $this->originalAusliefern($typ, $id, $row['lokal']);
        }
        (new BildVarianten())->ausliefern($typ, $id, $groesse, $row['lokal'], $row['commons'], 'private, max-age=2592000');
    }

    private function originalAusliefern(string $typ, int $id, ?string $lokal): never
    {
        $pfad = (new BildVarianten())->quelle($lokal, null)['lokal'] ?? null;
        if ($pfad === null) {
            Logger::get()->debug('Original: keine lokale Datei', ['typ' => $typ, 'id' => $id]);
            Response::error('Keine lokale Datei vorhanden.', 404);
        }
        $endung = strtolower(pathinfo($pfad, PATHINFO_EXTENSION)) ?: 'jpg';
        header('Content-Type: ' . (mime_content_type($pfad) ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($pfad));
        header('Content-Disposition: inline; filename="' . $typ . '_' . $id . '.' . $endung . '"');
        header('Cache-Control: private, max-age=2592000');
        readfile($pfad);
        exit;
    }
}
