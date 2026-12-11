<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Config;

/**
 * Einfacher Spamschutz ohne Cookies und ohne Captcha:
 * signierte Zeitmarke (Formular frühestens nach 3 s, spätestens nach 2 h abgeschickt)
 * und gehashte IP-Adresse für die Begrenzung je Stunde.
 */
final class Formularschutz
{
    private const MIN_SEKUNDEN = 3;
    private const MAX_SEKUNDEN = 7200;

    private static function geheimnis(): string
    {
        $db = Config::get('db', []);
        return hash('sha256', 'stolpersteine-formular|' . ($db['password'] ?? '') . '|' . ($db['name'] ?? '') . '|' . __DIR__);
    }

    public static function zeitmarke(): string
    {
        $t = (string) time();
        return $t . '.' . substr(hash_hmac('sha256', $t, self::geheimnis()), 0, 32);
    }

    public static function pruefen(string $marke): bool
    {
        if (!preg_match('/^(\d+)\.([0-9a-f]{32})$/', $marke, $m)) {
            return false;
        }
        if (!hash_equals(substr(hash_hmac('sha256', $m[1], self::geheimnis()), 0, 32), $m[2])) {
            return false;
        }
        $alter = time() - (int) $m[1];
        return $alter >= self::MIN_SEKUNDEN && $alter <= self::MAX_SEKUNDEN;
    }

    /** Gehashte IP-Adresse (nicht umkehrbar ohne das Geheimnis) */
    public static function ipHash(): string
    {
        return hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), self::geheimnis());
    }

    /**
     * Ratenbegrenzung über Dateien: höchstens $max Anfragen je Minute und IP.
     * @return bool true, wenn die Anfrage erlaubt ist
     */
    public static function rate(string $bereich, int $max): bool
    {
        $ordner = Konfig::cacheDir() . '/rate';
        if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
            return true;
        }
        $datei = $ordner . '/' . $bereich . '_' . substr(self::ipHash(), 0, 24) . '_' . date('YmdHi');
        $anzahl = (int) @file_get_contents($datei) + 1;
        @file_put_contents($datei, (string) $anzahl, LOCK_EX);
        if (random_int(1, 100) === 1) {
            foreach (glob($ordner . '/*') ?: [] as $alt) {
                if (filemtime($alt) < time() - 300) {
                    @unlink($alt);
                }
            }
        }
        return $anzahl <= $max;
    }

    /**
     * Speicherfristen der Hinweise (Datenschutzerklärung):
     * IP-Hash nach 24 Stunden entfernen (nur für den Spamschutz innerhalb einer Stunde nötig),
     * erledigte Hinweise nach 12 Monaten löschen.
     * Läuft beim Absenden eines Hinweises und beim Öffnen der Hinweise in der Verwaltung.
     */
    public static function hinweiseAufraeumen(\PDO $pdo): void
    {
        $ohneHash = $pdo->exec('UPDATE hinweise SET ip_hash = NULL WHERE ip_hash IS NOT NULL AND erstellt_am < NOW() - INTERVAL 1 DAY');
        $geloescht = $pdo->exec("DELETE FROM hinweise WHERE status = 'erledigt' AND erledigt_am < NOW() - INTERVAL 12 MONTH");
        if ($ohneHash || $geloescht) {
            \Stolpersteine\Config\Logger::get()->info('Hinweise aufgeräumt', ['ip_hash_entfernt' => $ohneHash, 'geloescht' => $geloescht]);
        }
    }
}
