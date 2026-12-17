<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;

/**
 * Audit-Log für Adressdaten (Städte, Stadtteile, Straßen, PLZ, Adress-Lokationen).
 *
 * Die Repository-Methoden legen teils implizit an oder ergänzen (findOrCreate, Wikidata-ID nachtragen).
 * Statt jede Stelle einzeln zu verfolgen, wird der Stand der – kleinen – Tabellen vor und nach dem
 * Schreibvorgang verglichen: neue Zeilen → INSERT, geänderte → UPDATE, verschwundene → DELETE.
 * Nur für einzelne Bearbeitungen gedacht, nicht für Massenimporte.
 */
final class AdressProtokoll
{
    public const TABELLEN = ['staedte', 'stadtteile', 'strassen', 'plz', 'adress_lokationen'];

    /** Führt $aktion aus und protokolliert alle Änderungen an den Adresstabellen */
    public static function ausfuehren(string $benutzer, callable $aktion): mixed
    {
        $vorher   = self::stand();
        $ergebnis = $aktion();
        self::protokollieren($benutzer, $vorher, self::stand());
        return $ergebnis;
    }

    /** @return array<string, array<int, array>> je Tabelle die Zeilen nach id */
    private static function stand(): array
    {
        $pdo   = Database::connection();
        $stand = [];
        foreach (self::TABELLEN as $tabelle) {
            $stand[$tabelle] = [];
            foreach ($pdo->query("SELECT * FROM `{$tabelle}`")->fetchAll(\PDO::FETCH_ASSOC) as $zeile) {
                $stand[$tabelle][(int) $zeile['id']] = $zeile;
            }
        }
        return $stand;
    }

    private static function protokollieren(string $benutzer, array $vorher, array $nachher): void
    {
        foreach (self::TABELLEN as $tabelle) {
            $alt = $vorher[$tabelle];
            $neu = $nachher[$tabelle];
            foreach ($neu as $id => $zeile) {
                if (!isset($alt[$id])) {
                    AuditRepository::log($benutzer, 'INSERT', $tabelle, $id, null, $zeile);
                    Logger::get()->info('Adressdaten angelegt', ['tabelle' => $tabelle, 'id' => $id, 'von' => $benutzer]);
                } elseif ($alt[$id] !== $zeile) {
                    AuditRepository::log($benutzer, 'UPDATE', $tabelle, $id, $alt[$id], $zeile);
                    Logger::get()->info('Adressdaten geändert', ['tabelle' => $tabelle, 'id' => $id, 'von' => $benutzer]);
                }
            }
            foreach (array_diff_key($alt, $neu) as $id => $zeile) {
                AuditRepository::log($benutzer, 'DELETE', $tabelle, $id, $zeile, null);
                Logger::get()->warning('Adressdaten gelöscht', ['tabelle' => $tabelle, 'id' => $id, 'von' => $benutzer]);
            }
        }
    }
}
