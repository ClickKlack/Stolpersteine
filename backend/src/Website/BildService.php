<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\OeffentlichRepository;
use Stolpersteine\Service\BildVarianten;

/**
 * Liefert Bilder der Website aus: eigene Fotos, Zuschnitte und Commons-Fotos.
 *
 * - Nur Bilder freigegebener Datensätze mit gültigem Nachweis (sonst 404).
 * - Commons-Bilder werden einmal serverseitig geholt und zwischengespeichert:
 *   Besucher laden nichts direkt von Wikimedia (Varianten: Service\BildVarianten).
 */
final class BildService
{
    public const GROESSEN = BildVarianten::GROESSEN;

    /** Sendet das Bild oder einen Fehlerstatus und beendet die Anfrage */
    public function ausliefern(string $typ, int $id, int $groesse): void
    {
        $quelle = in_array($groesse, self::GROESSEN, true) ? $this->quelle($typ, $id) : null;
        if ($quelle === null) {
            Logger::get()->debug('Bild nicht öffentlich oder unbekannt', ['typ' => $typ, 'id' => $id, 'groesse' => $groesse]);
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo 'Bild nicht gefunden';
            exit;
        }
        (new BildVarianten())->ausliefern($typ, $id, $groesse, $quelle[0], $quelle[1], 'public, max-age=2592000');
    }

    /**
     * Bildquelle, wenn das Bild öffentlich gezeigt werden darf: [lokaler Pfad, Commons-Datei].
     * @return array{0: ?string, 1: ?string}|null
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
                return $row && Bildnachweis::erlaubt($row) ? [$row['foto_pfad'], $row['wikimedia_commons']] : null;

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
                return $row && Bildnachweis::erlaubt($row) ? [$row['dateipfad'], null] : null;

            case 'ortfoto':
                $stmt = $pdo->prepare(
                    "SELECT f.foto_pfad, f.wikimedia_commons, f.foto_eigenes, f.foto_lizenz_name
                     FROM verlegeort_fotos f
                     WHERE f.id = ? AND EXISTS (SELECT 1 FROM stolpersteine s WHERE s.verlegeort_id = f.verlegeort_id AND $frei)"
                );
                $stmt->execute([$id]);
                $row = $stmt->fetch();
                return $row && Bildnachweis::erlaubt($row) ? [$row['foto_pfad'], $row['wikimedia_commons']] : null;
        }
        return null;
    }
}
