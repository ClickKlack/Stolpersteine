<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

use Stolpersteine\Config\Database;

/**
 * Legt Testdaten mit sinnvollen Standardwerten an. Jede Methode gibt die neue ID zurück;
 * fehlende Abhängigkeiten (Stadt, Straße, Ort …) werden bei Bedarf automatisch erzeugt.
 */
final class Fabrik
{
    private static int $zaehler = 0;

    public static function einfuegen(string $tabelle, array $daten): int
    {
        $spalten = array_keys($daten);
        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $tabelle,
            implode('`, `', $spalten),
            implode(', ', array_fill(0, count($spalten), '?'))
        );
        $pdo = Database::connection();
        $pdo->prepare($sql)->execute(array_values($daten));
        return (int) $pdo->lastInsertId();
    }

    private static function nr(): int
    {
        return ++self::$zaehler;
    }

    /** Vorhandenen Datensatz mit genau diesen Werten finden, sonst anlegen (für eindeutige Stammdaten) */
    private static function findenOderEinfuegen(string $tabelle, array $daten): int
    {
        $bedingung = implode(' AND ', array_map(fn($k) => "`{$k}` = ?", array_keys($daten)));
        $st = Database::connection()->prepare("SELECT id FROM `{$tabelle}` WHERE {$bedingung} LIMIT 1");
        $st->execute(array_values($daten));
        $id = $st->fetchColumn();
        return $id !== false ? (int) $id : self::einfuegen($tabelle, $daten);
    }

    public static function stadt(array $d = []): int
    {
        return self::findenOderEinfuegen('staedte', $d + ['name' => 'Magdeburg']);
    }

    public static function stadtteil(array $d = []): int
    {
        $d += ['name' => 'Altstadt'];
        $d['stadt_id'] ??= self::stadt();
        return self::findenOderEinfuegen('stadtteile', $d);
    }

    public static function plz(array $d = []): int
    {
        $d += ['plz' => '39104'];
        $d['stadt_id'] ??= self::stadt();
        return self::findenOderEinfuegen('plz', $d);
    }

    public static function strasse(array $d = []): int
    {
        $d += ['name' => 'Teststraße ' . self::nr()];
        $d['stadt_id'] ??= self::stadt();
        return self::einfuegen('strassen', $d);
    }

    public static function lokation(array $d = []): int
    {
        $d['strasse_id']  ??= self::strasse();
        $d['stadtteil_id'] ??= self::stadtteil();
        return self::einfuegen('adress_lokationen', $d);
    }

    public static function verlegeort(array $d = []): int
    {
        $d += [
            'hausnummer_aktuell' => (string) self::nr(),
            'lat'                => 52.1300000,
            'lon'                => 11.6300000,
            'status'             => 'ok',
            'erstellt_von'       => 'test',
            'geaendert_von'      => 'test',
        ];
        $d['adress_lokation_id'] ??= self::lokation();
        return self::einfuegen('verlegeorte', $d);
    }

    public static function person(array $d = []): int
    {
        $d += [
            'vorname'       => 'Erika',
            'nachname'      => 'Muster' . self::nr(),
            'status'        => 'ok',
            'erstellt_von'  => 'test',
            'geaendert_von' => 'test',
        ];
        return self::einfuegen('personen', $d);
    }

    public static function stein(array $d = []): int
    {
        $d += [
            'inschrift'     => "HIER WOHNTE\nERIKA MUSTER\nJG. 1900\nDEPORTIERT 1942\nERMORDET",
            'status'        => 'freigegeben',
            'zustand'       => 'verfuegbar',
            'erstellt_von'  => 'test',
            'geaendert_von' => 'test',
        ];
        $d['person_id']     ??= self::person();
        $d['verlegeort_id'] ??= self::verlegeort();
        return self::einfuegen('stolpersteine', $d);
    }

    /** Stolperschwelle (typ = schwelle, ohne person_id) und die Personen, die sie nennt */
    public static function schwelle(array $d = [], array $personIds = []): int
    {
        $d += [
            'typ'           => 'schwelle',
            'bezeichnung'   => 'Testanstalt ' . self::nr(),
            'inschrift'     => "AUS DIESER ANSTALT\nWURDEN 1940 MENSCHEN\nDEPORTIERT",
            'status'        => 'freigegeben',
            'zustand'       => 'verfuegbar',
            'erstellt_von'  => 'test',
            'geaendert_von' => 'test',
        ];
        $d['verlegeort_id'] ??= self::verlegeort();
        $id = self::einfuegen('stolpersteine', $d);
        foreach (array_values($personIds) as $i => $personId) {
            self::einfuegen('stolperstein_personen', [
                'stolperstein_id' => $id, 'person_id' => $personId, 'reihenfolge' => $i + 1,
                'erstellt_von' => 'test', 'geaendert_von' => 'test',
            ]);
        }
        return $id;
    }

    public static function ortFoto(array $d = []): int
    {
        $d += ['typ' => 'steine', 'erstellt_von' => 'test', 'geaendert_von' => 'test'];
        $d['verlegeort_id'] ??= self::verlegeort();
        return self::einfuegen('verlegeort_fotos', $d);
    }

    public static function dokument(array $d = []): int
    {
        $d += ['titel' => 'Testdokument ' . self::nr(), 'erstellt_von' => 'test', 'geaendert_von' => 'test'];
        return self::einfuegen('dokumente', $d);
    }

    /** @var array<string, string> Passwort → Hash (niedrige Kosten: Tests sollen schnell sein, password_verify kann jede Stufe) */
    private static array $hashes = [];

    public static function benutzer(string $name, string $passwort, string $rolle = 'editor', array $d = []): int
    {
        self::$hashes[$passwort] ??= password_hash($passwort, PASSWORD_BCRYPT, ['cost' => 4]);
        return self::einfuegen('benutzer', $d + [
            'benutzername'  => $name,
            'passwort_hash' => self::$hashes[$passwort],
            'email'         => $name . '@example.org',
            'rolle'         => $rolle,
            'aktiv'         => 1,
        ]);
    }

    public static function konfiguration(string $schluessel, ?string $wert): void
    {
        Database::connection()
            ->prepare('INSERT INTO konfiguration (schluessel, wert) VALUES (?, ?) ON DUPLICATE KEY UPDATE wert = VALUES(wert)')
            ->execute([$schluessel, $wert]);
    }
}
