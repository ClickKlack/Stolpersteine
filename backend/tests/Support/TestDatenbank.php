<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

use Stolpersteine\Config\Config;

/**
 * Baut die Test-Datenbank aus schema.sql, templates.sql und allen Migrationen auf
 * und leert sie zwischen den Testklassen.
 *
 * Migrationen, die eine Spalte/einen Index anlegen, den schema.sql schon enthält,
 * schlagen erwartbar mit „doppelt vorhanden“ fehl – diese Fehler werden ignoriert.
 */
final class TestDatenbank
{
    /** MariaDB-Fehler, die beim erneuten Anwenden einer bereits in schema.sql enthaltenen Migration entstehen */
    private const ERWARTBARE_FEHLER = [
        1050, // Tabelle existiert schon
        1060, // Spalte doppelt
        1061, // Index doppelt
        1091, // DROP auf nicht vorhandene Spalte/Index
        1826, // Fremdschlüssel doppelt
    ];

    /** Tabellen, die beim Leeren erhalten bleiben (Stammdaten aus Schema/Seeds) */
    private const STAMMDATEN = ['templates', 'konfiguration'];

    private static array $stammdatenSicherung = [];

    public static function name(): string
    {
        $name = (string) Config::get('db')['name'];
        if (!str_ends_with($name, '_test')) {
            throw new \RuntimeException("Test-Datenbank muss auf _test enden, ist aber „{$name}“ – Abbruch zum Schutz echter Daten.");
        }
        return $name;
    }

    public static function verbinden(?string $datenbank = null): \mysqli
    {
        $db = Config::get('db');
        mysqli_report(MYSQLI_REPORT_OFF);
        $m = new \mysqli($db['host'], $db['user'], $db['password'], $datenbank ?? '', (int) ($db['port'] ?? 3306));
        if ($m->connect_errno) {
            throw new \RuntimeException('Keine Verbindung zur Test-Datenbank: ' . $m->connect_error);
        }
        $m->set_charset('utf8mb4');
        return $m;
    }

    /** Datenbank löschen und vollständig neu aufbauen */
    public static function aufbauen(): void
    {
        $name = self::name();
        self::leerAnlegen($name);
        $m = self::verbinden($name);
        $dbDir = dirname(__DIR__, 2) . '/db';

        self::dateiAusfuehren($m, $dbDir . '/schema.sql', false);
        self::dateiAusfuehren($m, $dbDir . '/templates.sql', false);
        $migrationen = glob($dbDir . '/migrations/*.sql') ?: [];
        sort($migrationen, SORT_STRING);
        foreach ($migrationen as $datei) {
            self::dateiAusfuehren($m, $datei, true);
        }
        $m->close();

        self::stammdatenSichern();
    }

    /** Leere Datenbank anlegen (für Schema-Vergleiche auch unter anderem Namen) */
    public static function leerAnlegen(string $name): void
    {
        if (!str_ends_with($name, '_test')) {
            throw new \RuntimeException("Datenbankname muss auf _test enden: {$name}");
        }
        $m = self::verbinden();
        $m->query("DROP DATABASE IF EXISTS `{$name}`");
        $m->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $m->close();
    }

    /**
     * SQL-Datei Anweisung für Anweisung ausführen. Bei Migrationen werden „schon vorhanden“-Fehler
     * pro Anweisung übergangen, damit die übrigen Anweisungen derselben Datei trotzdem laufen.
     */
    public static function dateiAusfuehren(\mysqli $m, string $datei, bool $fehlerToleriert): void
    {
        foreach (self::anweisungen((string) file_get_contents($datei)) as $sql) {
            $r = $m->query($sql);
            if ($r instanceof \mysqli_result) {
                $r->free();
            }
            if ($r === false) {
                if ($fehlerToleriert && in_array($m->errno, self::ERWARTBARE_FEHLER, true)) {
                    continue;
                }
                throw new \RuntimeException(sprintf(
                    "%s: SQL-Fehler %d: %s\n%s",
                    basename($datei), $m->errno, $m->error, mb_substr($sql, 0, 300)
                ));
            }
        }
    }

    /**
     * Zerlegt ein SQL-Skript an Semikolons außerhalb von Zeichenketten und Kommentaren.
     *
     * @return list<string>
     */
    public static function anweisungen(string $sql): array
    {
        $ergebnis = [];
        $aktuell  = '';
        $laenge   = strlen($sql);
        $quote    = null;

        for ($i = 0; $i < $laenge; $i++) {
            $c = $sql[$i];
            $n = $sql[$i + 1] ?? '';

            if ($quote !== null) {
                $aktuell .= $c;
                if ($c === '\\' && $quote !== '`') {
                    $aktuell .= $n;
                    $i++;
                } elseif ($c === $quote) {
                    if ($n === $quote) {          // verdoppeltes Anführungszeichen
                        $aktuell .= $n;
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            if ($c === '-' && $n === '-' && (($sql[$i + 2] ?? ' ') === ' ' || ($sql[$i + 2] ?? '') === "\n" || ($sql[$i + 2] ?? '') === "\t")) {
                $ende = strpos($sql, "\n", $i);
                $i = $ende === false ? $laenge : $ende;
                $aktuell .= "\n";
                continue;
            }
            if ($c === '#') {
                $ende = strpos($sql, "\n", $i);
                $i = $ende === false ? $laenge : $ende;
                $aktuell .= "\n";
                continue;
            }
            if ($c === '/' && $n === '*') {
                $ende = strpos($sql, '*/', $i + 2);
                $i = $ende === false ? $laenge : $ende + 1;
                $aktuell .= ' ';
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
                $aktuell .= $c;
                continue;
            }
            if ($c === ';') {
                if (trim($aktuell) !== '') {
                    $ergebnis[] = trim($aktuell);
                }
                $aktuell = '';
                continue;
            }
            $aktuell .= $c;
        }
        if (trim($aktuell) !== '') {
            $ergebnis[] = trim($aktuell);
        }
        return $ergebnis;
    }

    private static function stammdatenSichern(): void
    {
        $pdo = \Stolpersteine\Config\Database::connection();
        foreach (self::STAMMDATEN as $tabelle) {
            self::$stammdatenSicherung[$tabelle] = $pdo->query("SELECT * FROM {$tabelle}")->fetchAll(\PDO::FETCH_ASSOC);
        }
    }

    /** Alle Tabellen leeren, Stammdaten auf den Stand nach dem Aufbau zurücksetzen */
    public static function leeren(): void
    {
        $pdo = \Stolpersteine\Config\Database::connection();
        $tabellen = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tabellen as $tabelle) {
            $pdo->exec("TRUNCATE TABLE `{$tabelle}`");
        }
        foreach (self::$stammdatenSicherung as $tabelle => $zeilen) {
            foreach ($zeilen as $zeile) {
                $spalten = array_keys($zeile);
                $sql = sprintf(
                    'INSERT INTO `%s` (`%s`) VALUES (%s)',
                    $tabelle,
                    implode('`, `', $spalten),
                    implode(', ', array_fill(0, count($spalten), '?'))
                );
                $pdo->prepare($sql)->execute(array_values($zeile));
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}
