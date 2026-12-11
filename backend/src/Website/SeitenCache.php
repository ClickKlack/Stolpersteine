<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Logger;

/**
 * Datei-Cache für fertige Seiten.
 *
 * Der Schlüssel enthält den Datenstand (letzte Änderung an öffentlich relevanten Daten)
 * und eine Prüfsumme über Konfiguration und Quellen: Jede Änderung erzeugt neue Einträge,
 * ein ausdrückliches Leeren ist nicht nötig. Alte Dateien werden gelegentlich aufgeräumt.
 */
final class SeitenCache
{
    private const LEBENSDAUER = 86400;
    public const VERSION = '1';

    private string $verzeichnis;

    public function __construct(private string $stand)
    {
        $this->verzeichnis = Konfig::cacheDir() . '/seiten';
    }

    private function datei(string $uri): string
    {
        // Die Basis-URL gehört in den Schlüssel: Ohne app.website_url stammt sie aus dem Host-Header,
        // und eine Anfrage mit gefälschtem Host darf keine Seite mit fremden Links für alle cachen.
        $schluessel = md5(self::VERSION . '|' . $this->stand . '|' . Links::basis() . '|' . $uri);
        return $this->verzeichnis . '/' . substr($schluessel, 0, 2) . '/' . $schluessel . '.json';
    }

    public function lesen(string $uri): ?Antwort
    {
        $datei = $this->datei($uri);
        if (!is_file($datei) || filemtime($datei) < time() - self::LEBENSDAUER) {
            return null;
        }
        $daten = json_decode((string) file_get_contents($datei), true);
        if (!is_array($daten) || !isset($daten['inhalt'])) {
            return null;
        }
        return new Antwort((int) $daten['status'], (string) $daten['inhalt'], (array) $daten['kopf'], true);
    }

    public function schreiben(string $uri, Antwort $antwort): void
    {
        $datei = $this->datei($uri);
        $ordner = dirname($datei);
        if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
            Logger::get()->warning('Seiten-Cache nicht beschreibbar', ['pfad' => $ordner]);
            return;
        }
        $json = json_encode(['status' => $antwort->status, 'kopf' => $antwort->kopf, 'inhalt' => $antwort->inhalt], JSON_UNESCAPED_UNICODE);
        $tmp  = $datei . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $datei);
        }
        if (random_int(1, 200) === 1) {
            $this->aufraeumen();
        }
    }

    /** Einträge älter als die Lebensdauer löschen */
    private function aufraeumen(): void
    {
        $grenze  = time() - self::LEBENSDAUER;
        $geloescht = 0;
        foreach (glob($this->verzeichnis . '/*/*.json') ?: [] as $datei) {
            if (filemtime($datei) < $grenze && @unlink($datei)) {
                $geloescht++;
            }
        }
        Logger::get()->info('Seiten-Cache aufgeräumt', ['geloescht' => $geloescht]);
    }
}
