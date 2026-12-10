<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Config;
use Stolpersteine\Config\Logger;

/**
 * Kennung dieser Installation (lokal, Produktion, …).
 *
 * Wird in Exporte geschrieben, die später wieder importiert werden (z. B. Zuschnitt-ZIP → inschriften.json),
 * damit eine Datei nicht versehentlich in ein anderes System mit zufällig gleichen IDs importiert wird.
 * Die ID hängt an der Installation, nicht an der Datenbank: Auch eine lokal eingespielte Kopie der
 * Produktionsdatenbank bekommt eine eigene Kennung.
 *
 * Quelle: config app.instanz_id, sonst eine beim ersten Aufruf erzeugte Datei storage/instanz-id.
 */
class InstanzService
{
    private const DATEI = __DIR__ . '/../../../storage/instanz-id';

    public static function id(): string
    {
        $app = Config::get('app', []);
        if (!empty($app['instanz_id'])) {
            return (string) $app['instanz_id'];
        }
        if (is_file(self::DATEI)) {
            $id = trim((string) file_get_contents(self::DATEI));
            if ($id !== '') {
                return $id;
            }
        }
        $id  = bin2hex(random_bytes(16));
        $dir = dirname(self::DATEI);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Verzeichnis für die Instanz-Kennung kann nicht angelegt werden: ' . $dir);
        }
        if (file_put_contents(self::DATEI, $id . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Instanz-Kennung kann nicht gespeichert werden: ' . self::DATEI);
        }
        Logger::get()->info('Instanz-Kennung erzeugt', ['id' => $id]);
        return $id;
    }

    /** Lesbarer Name für Meldungen: config app.instanz_name, sonst Host aus base_url, sonst Rechnername */
    public static function name(): string
    {
        $app = Config::get('app', []);
        return (string) ($app['instanz_name']
            ?? (parse_url((string) ($app['base_url'] ?? ''), PHP_URL_HOST) ?: null)
            ?? gethostname());
    }

    public static function kennung(): array
    {
        return ['id' => self::id(), 'name' => self::name()];
    }
}
