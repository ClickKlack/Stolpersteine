<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Website\Konfig;

/**
 * Täglicher Lauf ohne Cron: Die Verwaltung stößt ihn an, sobald ein Admin sie benutzt
 * (POST /speicher/taeglich, höchstens einmal je Tag wirksam).
 *
 * 1. Vollbilder löschen (wenn vollbild_auto = 1): Regel wie beim Probelauf, höchstens MAX_JE_LAUF Dateien.
 * 2. Messpunkt des Tages für den Verlauf (Speicherübersicht neu berechnen).
 *
 * War Commons nicht erreichbar, gilt der Tag nicht als erledigt (der nächste Aufruf versucht es erneut).
 * Ergebnis und Datum stehen in cacheDir/speicher/taeglich.json und erscheinen auf der Seite „Speicher“.
 */
final class SpeicherTaeglich
{
    public const MAX_JE_LAUF = 50;

    public function __construct(
        private ?VollbildService $vollbild = null,
        private ?SpeicherService $speicher = null,
    ) {
        $this->vollbild ??= new VollbildService();
        $this->speicher ??= new SpeicherService();
    }

    /** Letzter Lauf (für die Seite „Speicher“) oder null */
    public static function letzter(): ?array
    {
        $datei = self::datei();
        if (!is_file($datei)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($datei), true);
        return is_array($d) ? $d : null;
    }

    public static function automatischAn(): bool
    {
        $st = Database::connection()->prepare('SELECT wert FROM konfiguration WHERE schluessel = ?');
        $st->execute(['vollbild_auto']);
        return in_array((string) $st->fetchColumn(), ['1', 'ja', 'true'], true);
    }

    /**
     * @return array{gelaufen: bool, grund?: string, datum?: string, ...}
     */
    public function ausfuehren(string $benutzer): array
    {
        $heute = $this->heute();
        $letzter = self::letzter();
        if (($letzter['erledigt_am'] ?? null) === $heute) {
            return ['gelaufen' => false, 'grund' => 'heute schon erledigt'];
        }

        if (!is_dir(dirname(self::datei()))) {
            @mkdir(dirname(self::datei()), 0775, true);
        }
        $sperre = fopen(self::datei() . '.lock', 'c');
        if ($sperre === false || !flock($sperre, LOCK_EX | LOCK_NB)) {
            Logger::get()->debug('Täglicher Speicherlauf läuft bereits');
            return ['gelaufen' => false, 'grund' => 'läuft bereits'];
        }

        try {
            $start    = microtime(true);
            $ergebnis = ['gelaufen' => true, 'datum' => date('c'), 'von' => $benutzer, 'automatisch' => self::automatischAn(),
                         'geloescht' => [], 'bytes' => 0, 'uebersprungen' => [], 'commons_fehler' => false];

            if ($ergebnis['automatisch']) {
                $pruef = $this->vollbild->pruefen();
                $ergebnis['commons_fehler'] = in_array('commons_fehler', array_column($pruef['gruende'], 'code'), true);
                $pfade = array_slice(array_column($pruef['loeschbar'], 'pfad'), 0, self::MAX_JE_LAUF);
                $ergebnis['weitere'] = max(0, count($pruef['loeschbar']) - count($pfade));
                if ($pfade) {
                    $l = $this->vollbild->loeschen($pfade, $benutzer);
                    $ergebnis['geloescht'] = array_map(static fn(array $d): array => [
                        'pfad' => $d['pfad'], 'bytes' => $d['bytes'], 'datensaetze' => $d['datensaetze'],
                    ], $l['geloescht']);
                    $ergebnis['bytes'] = $l['bytes'];
                    $ergebnis['uebersprungen'] = $l['uebersprungen'];
                    foreach ($l['uebersprungen'] as $u) {
                        if (in_array('commons_fehler', array_column($u['gruende'], 'code'), true)) {
                            $ergebnis['commons_fehler'] = true;
                        }
                    }
                }
            }

            // Messpunkt des Tages (nach dem Löschen, damit der Verlauf die Wirkung zeigt)
            $this->speicher->uebersicht(true);

            $ergebnis['dauer_ms'] = (int) round((microtime(true) - $start) * 1000);
            // Commons nicht erreichbar: Tag bleibt offen, der nächste Aufruf versucht es erneut
            $ergebnis['erledigt_am'] = $ergebnis['commons_fehler'] ? ($letzter['erledigt_am'] ?? null) : $heute;
            file_put_contents(self::datei(), json_encode($ergebnis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

            Logger::get()->info('Täglicher Speicherlauf', [
                'automatisch' => $ergebnis['automatisch'], 'geloescht' => count($ergebnis['geloescht']), 'bytes' => $ergebnis['bytes'],
                'weitere' => $ergebnis['weitere'] ?? 0, 'commons_fehler' => $ergebnis['commons_fehler'],
                'dauer_ms' => $ergebnis['dauer_ms'], 'von' => $benutzer,
            ]);
            return $ergebnis;
        } finally {
            flock($sperre, LOCK_UN);
            fclose($sperre);
        }
    }

    /** Datum laut Datenbank (wie die übrigen Zeiten des Speichers) */
    private function heute(): string
    {
        return (string) Database::connection()->query('SELECT CURDATE()')->fetchColumn();
    }

    private static function datei(): string
    {
        return Konfig::cacheDir() . '/speicher/taeglich.json';
    }
}
