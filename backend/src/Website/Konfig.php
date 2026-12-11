<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;

/**
 * Konfigurationswerte der Website aus der Tabelle konfiguration (einmal je Anfrage geladen).
 */
final class Konfig
{
    private static ?array $werte = null;

    public static function get(string $schluessel, ?string $standard = null): ?string
    {
        if (self::$werte === null) {
            self::$werte = Database::connection()
                ->query('SELECT schluessel, wert FROM konfiguration')
                ->fetchAll(\PDO::FETCH_KEY_PAIR);
        }
        $wert = self::$werte[$schluessel] ?? null;
        return ($wert === null || trim((string) $wert) === '') ? $standard : (string) $wert;
    }

    public static function stadt(): string
    {
        return self::get('stadt_name', 'Magdeburg');
    }

    public static function titel(): string
    {
        return self::get('website_titel', 'Stolpersteine in ' . self::stadt());
    }

    /** Verzeichnis für Zwischenspeicher (Bilder, Seiten, Ratenbegrenzung) */
    public static function cacheDir(): string
    {
        $app = Config::get('app', []);
        if (!empty($app['cache_dir'])) {
            return rtrim((string) $app['cache_dir'], '/');
        }
        $spiegel = (string) ($app['spiegel_dir'] ?? '');
        $basis   = $spiegel !== '' ? dirname($spiegel) : dirname((string) ($app['upload_dir'] ?? sys_get_temp_dir())) . '/storage';
        return $basis . '/cache';
    }

    public static function uploadDir(): string
    {
        return rtrim((string) (Config::get('app', [])['upload_dir'] ?? ''), '/');
    }
}
