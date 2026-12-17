<?php

declare(strict_types=1);

namespace Stolpersteine\Repository;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Audit-Log: wer hat wann was geändert.
 *
 * Gespeichert wird sparsam, aber ohne fachlichen Verlust:
 * - INSERT/DELETE: die vollständige eigene Zeile (für Nachvollzug und Wiederherstellung).
 * - UPDATE: nur die geänderten Felder, jeweils alt und neu. Ein Speichern ohne fachliche Änderung
 *   (nur Zeitstempel o. Ä.) erzeugt keinen Eintrag.
 * - Bei INSERT/UPDATE/DELETE werden Zeilen aus Repositories (erkennbar am Schlüssel `id`) auf die echten Spalten der Tabelle
 *   beschränkt; mitgeladene Werte anderer Tabellen (Name der Person, Straße, Stadtteil …) fallen weg.
 *   Deren Änderungen protokolliert die jeweils eigene Tabelle.
 * - Geheimnisse (Passwort-Hash, Tokens) werden nie gespeichert.
 * Andere Aktionen (LIZENZ, SPIEGEL, URL_CHECK …) bleiben unverändert.
 */
class AuditRepository
{
    /** Felder, deren Änderung allein keinen UPDATE-Eintrag rechtfertigt und die im Diff nicht erscheinen */
    public const TECHNISCHE_FELDER = [
        'geaendert_am', 'geaendert_von', 'erstellt_am', 'erstellt_von',
        'zuletzt_benutzt_am', 'suchindex_aktualisiert_am', 'commons_geprueft_am', 'url_geprueft_am',
    ];

    /** @var array<string, list<string>|null> Spalten je Tabelle (null = keine echte Tabelle) */
    private static array $spalten = [];

    public static function findByBenutzer(string $benutzer, int $limit = 100): array
    {
        $pdo  = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT id, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt
             FROM audit_log
             WHERE benutzer = ?
             ORDER BY zeitpunkt DESC
             LIMIT ?'
        );
        $stmt->execute([$benutzer, $limit]);
        return $stmt->fetchAll();
    }

    public static function log(
        string  $benutzer,
        string  $aktion,
        string  $tabelle,
        int     $datensatzId,
        ?array  $altwert = null,
        ?array  $neuwert = null
    ): void {
        // Nur echte Datensatzänderungen auf die Spalten beschränken; andere Aktionen (LIZENZ …)
        // können `id` enthalten, sind aber Zusammenfassungen mit eigenen Feldern.
        $spalten = in_array($aktion, ['INSERT', 'UPDATE', 'DELETE'], true) ? self::spaltenVon($tabelle) : null;
        $altwert = self::bereinigen($altwert, $spalten);
        $neuwert = self::bereinigen($neuwert, $spalten);

        if ($aktion === 'UPDATE' && $altwert !== null && $neuwert !== null) {
            [$altwert, $neuwert] = self::diff($altwert, $neuwert);
            if ($neuwert === []) {
                Logger::get()->debug('Audit: Speichern ohne fachliche Änderung, kein Eintrag', [
                    'tabelle' => $tabelle, 'id' => $datensatzId, 'benutzer' => $benutzer,
                ]);
                return;
            }
        }

        $pdo = Database::connection();
        $pdo->prepare(
            'INSERT INTO audit_log (benutzer, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        )->execute([
            $benutzer,
            $aktion,
            $tabelle,
            $datensatzId,
            $altwert !== null ? json_encode($altwert, JSON_UNESCAPED_UNICODE) : null,
            $neuwert !== null ? json_encode($neuwert, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }

    /**
     * Nur die geänderten fachlichen Felder: Grundlage sind die Schlüssel des neuen Werts
     * (ein Teil-Update nennt nur, was gesetzt wurde). Technische Felder zählen nicht.
     *
     * @return array{0: array, 1: array} [alt, neu], beide leer, wenn sich nichts geändert hat
     */
    public static function diff(array $alt, array $neu): array
    {
        $a = [];
        $n = [];
        foreach ($neu as $feld => $wert) {
            if (in_array($feld, self::TECHNISCHE_FELDER, true)) {
                continue;
            }
            $vorher = $alt[$feld] ?? null;
            if (!self::gleich($vorher, $wert)) {
                $a[$feld] = $vorher;
                $n[$feld] = $wert;
            }
        }
        return [$a, $n];
    }

    /**
     * Werte gleich? Zahl gegen Zahl-als-Text ('1' und 1, '2.50' und 2.5) gilt als gleich,
     * zwei Texte werden exakt verglichen ('08' ≠ '8'), null und '' sind verschieden.
     */
    private static function gleich(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        if (is_array($a) || is_array($b)) {
            return json_encode($a) === json_encode($b);
        }
        if (is_bool($a) || is_bool($b)) {
            return (int) $a === (int) $b;
        }
        $zahl = static fn(mixed $x): bool => is_int($x) || is_float($x);
        if (($zahl($a) || $zahl($b)) && is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        return (string) $a === (string) $b;
    }

    /** Geheimnisse entfernen; Datensatzzeilen (mit `id`) auf die eigenen Spalten beschränken */
    public static function bereinigen(?array $wert, ?array $spalten): ?array
    {
        if ($wert === null) {
            return null;
        }
        $istZeile = $spalten !== null && array_key_exists('id', $wert);
        foreach (array_keys($wert) as $feld) {
            $geheim = is_string($feld) && (str_contains($feld, 'passwort') || str_contains($feld, 'token'));
            if ($geheim || ($istZeile && !in_array($feld, $spalten, true))) {
                unset($wert[$feld]);
            }
        }
        return $wert;
    }

    /** @return list<string>|null Spalten der Tabelle, null wenn es keine solche Tabelle gibt */
    private static function spaltenVon(string $tabelle): ?array
    {
        if (!array_key_exists($tabelle, self::$spalten)) {
            $stmt = Database::connection()->prepare(
                'SELECT column_name FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ?'
            );
            $stmt->execute([$tabelle]);
            $liste = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            self::$spalten[$tabelle] = $liste === [] ? null : array_map('strval', $liste);
        }
        return self::$spalten[$tabelle];
    }
}
