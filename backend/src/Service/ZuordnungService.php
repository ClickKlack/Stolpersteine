<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Bestandsabgleich für extrahierte Zuschnitte: Zu jedem erkannten Stein wird vorgeschlagen,
 * ob er schon am Verlegeort existiert (Bestand), die Person anderswo existiert oder neu ist.
 */
class ZuordnungService
{
    public const SICHER        = 'bestand_sicher';
    public const UNSICHER      = 'bestand_unsicher';
    public const PERSON        = 'person';
    public const NEU           = 'neu';
    public const SCHWELLE      = 'schwelle';   // neue Stolperschwelle anlegen
    public const ZUGEORDNET    = 'zugeordnet';
    public const OHNE_ERKENNUNG = 'ohne_erkennung';

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** Großschreibung, Umlaute ausschreiben, nur Buchstaben – "Müller-Lüdenscheidt" → "MUELLERLUEDENSCHEIDT" */
    public static function normalisieren(?string $text): string
    {
        $text = mb_strtoupper(trim((string) $text), 'UTF-8');
        $text = strtr($text, ['Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ß' => 'SS', 'ẞ' => 'SS']);
        // Akzente abtrennen (É → E + ´), falls intl verfügbar ist
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text;
        }
        return preg_replace('/[^A-Z]/', '', $text) ?? '';
    }

    /** Erster Vorname, normalisiert */
    private static function ersterVorname(?string $vorname): string
    {
        $teile = preg_split('/[\s\-]+/u', trim((string) $vorname)) ?: [];
        return self::normalisieren($teile[0] ?? '');
    }

    /**
     * Vergleicht erkannte Felder mit einer Person.
     * Liefert ['stufe' => 'sicher'|'unsicher'|null, 'abstand' => int]
     */
    public static function vergleichen(array $felder, array $person): array
    {
        $nachE = self::normalisieren($felder['nachname'] ?? '');
        $nachP = self::normalisieren($person['nachname'] ?? '');
        if ($nachE === '' || $nachP === '') {
            return ['stufe' => null, 'abstand' => 99];
        }
        $vorE  = self::ersterVorname($felder['vorname'] ?? '');
        $vorP  = self::ersterVorname($person['vorname'] ?? '');
        $vollE = self::normalisieren(($felder['vorname'] ?? '') . ($felder['nachname'] ?? ''));
        $vollP = self::normalisieren(($person['vorname'] ?? '') . ($person['nachname'] ?? ''));

        $nameGleich = $nachE === $nachP && ($vorE === $vorP || $vorE === '' || $vorP === ''
            || str_contains($vollE, $vorP) || str_contains($vollP, $vorE));
        $abstand = min(levenshtein($vollE, $vollP), levenshtein($vorE . $nachE, $vorP . $nachP));

        $jgE = isset($felder['jahrgang']) && $felder['jahrgang'] !== null ? (int) $felder['jahrgang'] : null;
        $jgP = isset($person['jahrgang']) && $person['jahrgang'] !== null ? (int) $person['jahrgang'] : null;
        $jahrPasst = $jgE !== null && $jgP !== null && $jgE === $jgP;

        if ($nameGleich && $jahrPasst) {
            return ['stufe' => 'sicher', 'abstand' => $abstand];
        }
        if ($nameGleich || $abstand <= 2) {
            return ['stufe' => 'unsicher', 'abstand' => $abstand];
        }
        return ['stufe' => null, 'abstand' => $abstand];
    }

    /**
     * Erkannte Schwelle mit einer vorhandenen vergleichen: Bezeichnung (gleich oder enthalten) bzw.
     * Ähnlichkeit der Inschrift. Liefert ['stufe' => 'sicher'|'unsicher'|null, 'abstand' => int]
     */
    public static function schwelleVergleichen(array $erkennung, array $schwelle): array
    {
        $bezE = self::normalisieren($erkennung['bezeichnung'] ?? '');
        $bezS = self::normalisieren($schwelle['bezeichnung'] ?? '');
        $insE = self::normalisieren($erkennung['inschrift'] ?? '');
        $insS = self::normalisieren($schwelle['inschrift'] ?? '');
        $prozent = 0.0;
        if ($insE !== '' && $insS !== '') {
            similar_text($insE, $insS, $prozent);
        }
        $abstand = (int) round(100 - $prozent);
        $bezGleich = $bezE !== '' && $bezS !== '' && ($bezE === $bezS || str_contains($bezE, $bezS) || str_contains($bezS, $bezE));
        if ($prozent >= 85 || ($bezGleich && ($prozent >= 50 || $insE === '' || $insS === ''))) {
            return ['stufe' => 'sicher', 'abstand' => $abstand];
        }
        if ($bezGleich || $prozent >= 60) {
            return ['stufe' => 'unsicher', 'abstand' => $abstand];
        }
        return ['stufe' => null, 'abstand' => $abstand];
    }

    /** Ist der Zuschnitt eine Schwelle? Erkennung des Skills vor dem Rahmentyp im Editor */
    private static function istSchwelle(array $z, array $erk): bool
    {
        return ($erk['typ'] ?? null) !== null ? $erk['typ'] === 'schwelle' : ($z['typ'] ?? 'stein') === 'schwelle';
    }

    /**
     * Vorschläge für alle Zuschnitte eines Fotos.
     *
     * @param array $zuschnitte aus ZuschnittRepository::findByFoto (mit 'erkennung')
     * @param array $bestand    aus ZuschnittRepository::bestandFuerVerlegeort
     * @return array<int, array> je zuschnitt_id: art, stein_id, person_id, kandidaten, konflikt
     */
    public function vorschlaege(array $zuschnitte, array $bestand, int $verlegeortId): array
    {
        $ergebnis = [];

        foreach ($zuschnitte as $z) {
            $zid = (int) $z['id'];
            if ($z['stolperstein_id'] !== null) {
                $ergebnis[$zid] = ['art' => self::ZUGEORDNET, 'stein_id' => (int) $z['stolperstein_id'], 'person_id' => null, 'kandidaten' => [], 'konflikt' => false];
                continue;
            }
            $erk = $z['erkennung'];
            if (!is_array($erk) || empty($erk['felder'])) {
                $ergebnis[$zid] = ['art' => self::OHNE_ERKENNUNG, 'stein_id' => null, 'person_id' => null, 'kandidaten' => [], 'konflikt' => false];
                continue;
            }

            $felder     = $erk['felder'];
            $schwelle   = self::istSchwelle($z, $erk);
            $kandidaten = [];
            foreach ($bestand as $b) {
                // Schwellen nur mit Schwellen vergleichen, Steine nur mit Steinen
                if ((($b['typ'] ?? 'stein') === 'schwelle') !== $schwelle) {
                    continue;
                }
                $v = $schwelle ? self::schwelleVergleichen($erk, $b) : self::vergleichen($felder, $b);
                // Vorschlag des Skills zählt mindestens als "unsicher"
                if ($v['stufe'] === null && (int) ($erk['bestand_stein_id'] ?? 0) === (int) $b['stein_id']) {
                    $v['stufe'] = 'unsicher';
                }
                if ($v['stufe'] !== null) {
                    $kandidaten[] = ['stein_id' => (int) $b['stein_id'], 'stufe' => $v['stufe'], 'abstand' => $v['abstand']];
                }
            }
            usort($kandidaten, fn($a, $b) => [$a['stufe'] !== 'sicher', $a['abstand']] <=> [$b['stufe'] !== 'sicher', $b['abstand']]);

            if ($kandidaten !== []) {
                $best = $kandidaten[0];
                $ergebnis[$zid] = [
                    'art'        => $best['stufe'] === 'sicher' ? self::SICHER : self::UNSICHER,
                    'stein_id'   => $best['stein_id'],
                    'person_id'  => null,
                    'kandidaten' => $kandidaten,
                    'konflikt'   => false,
                ] + ($schwelle ? ['personen_vorschlag' => $this->schwellenPersonen($erk, $best['stein_id'])] : []);
                continue;
            }

            if ($schwelle) {
                $ergebnis[$zid] = [
                    'art'                => self::SCHWELLE,
                    'stein_id'           => null,
                    'person_id'          => null,
                    'kandidaten'         => [],
                    'konflikt'           => false,
                    'personen_vorschlag' => $this->schwellenPersonen($erk, null),
                ];
                continue;
            }

            // Person existiert anderswo (ohne Stein an diesem Ort)?
            $personen = $this->personenSuchen($felder, $verlegeortId);
            $ergebnis[$zid] = [
                'art'        => $personen !== [] ? self::PERSON : self::NEU,
                'stein_id'   => null,
                'person_id'  => $personen[0]['id'] ?? null,
                'kandidaten' => [],
                'personen'   => $personen,
                'konflikt'   => false,
            ];
        }

        // Jeder Bestandsstein nur einmal: bei Mehrfachtreffern gewinnt der beste, die anderen werden unsicher
        $vergeben = [];
        foreach ($ergebnis as $zid => $e) {
            if (in_array($e['art'], [self::SICHER, self::UNSICHER], true)) {
                $vergeben[$e['stein_id']][] = $zid;
            }
        }
        foreach ($vergeben as $steinId => $zids) {
            if (count($zids) < 2) {
                continue;
            }
            usort($zids, function ($a, $b) use ($ergebnis) {
                $ka = $ergebnis[$a]['kandidaten'][0] ?? ['stufe' => 'unsicher', 'abstand' => 99];
                $kb = $ergebnis[$b]['kandidaten'][0] ?? ['stufe' => 'unsicher', 'abstand' => 99];
                return [$ka['stufe'] !== 'sicher', $ka['abstand']] <=> [$kb['stufe'] !== 'sicher', $kb['abstand']];
            });
            foreach (array_slice($zids, 1) as $zid) {
                $ergebnis[$zid]['art']      = self::UNSICHER;
                $ergebnis[$zid]['konflikt'] = true;
            }
            Logger::get()->info('Bestandsstein mehrfach vorgeschlagen', ['stein_id' => $steinId, 'zuschnitte' => $zids]);
        }

        return $ergebnis;
    }

    /**
     * Vom Skill auf der Schwelle gelesene Namen mit Treffern in der Datenbank. Personen, die schon mit
     * der Schwelle verknüpft sind, sind markiert (verknuepft_id) und werden nicht noch einmal vorgeschlagen.
     * @return list<array{vorschlag: array, treffer: list<array>, verknuepft_id: int|null}>
     */
    private function schwellenPersonen(array $erk, ?int $schwelleId): array
    {
        $verknuepft = [];
        if ($schwelleId !== null) {
            $stmt = $this->pdo->prepare('SELECT p.id, p.vorname, p.nachname, YEAR(p.geburtsdatum) AS jahrgang
                                         FROM stolperstein_personen sp JOIN personen p ON p.id = sp.person_id
                                         WHERE sp.stolperstein_id = ?');
            $stmt->execute([$schwelleId]);
            $verknuepft = $stmt->fetchAll();
        }
        $liste = [];
        foreach ($erk['personen_vorschlag'] ?? [] as $vorschlag) {
            $schon = null;
            foreach ($verknuepft as $p) {
                if (self::vergleichen($vorschlag, $p + ['jahrgang' => null])['stufe'] !== null) {
                    $schon = (int) $p['id'];
                    break;
                }
            }
            $liste[] = [
                'vorschlag'     => $vorschlag,
                'treffer'       => $schon === null ? $this->personenSuchen($vorschlag, null) : [],
                'verknuepft_id' => $schon,
            ];
        }
        return $liste;
    }

    /**
     * Personen mit gleichem (oder sehr ähnlichem) Namen, die am Verlegeort noch keinen Stein haben
     * (ohne Verlegeort: alle).
     */
    public function personenSuchen(array $felder, ?int $verlegeortId): array
    {
        $nachname = trim((string) ($felder['nachname'] ?? ''));
        if (mb_strlen($nachname) < 2) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT p.id, p.titel, p.vorname, p.nachname, p.geburtsname, YEAR(p.geburtsdatum) AS jahrgang,
                    GROUP_CONCAT(DISTINCT CONCAT_WS(' ', str.name, v.hausnummer_aktuell) SEPARATOR '; ') AS orte
             FROM personen p
             LEFT JOIN stolpersteine s       ON s.person_id = p.id
             LEFT JOIN verlegeorte v         ON v.id = s.verlegeort_id
             LEFT JOIN adress_lokationen al  ON al.id = v.adress_lokation_id
             LEFT JOIN strassen str          ON str.id = al.strasse_id
             WHERE (p.nachname LIKE ? OR p.geburtsname LIKE ?)
               AND (? IS NULL OR NOT EXISTS (SELECT 1 FROM stolpersteine s2 WHERE s2.person_id = p.id AND s2.verlegeort_id = ?))
             GROUP BY p.id
             LIMIT 50"
        );
        $praefix = mb_substr($nachname, 0, 3) . '%';
        $stmt->execute([$praefix, $praefix, $verlegeortId, $verlegeortId]);

        $treffer = [];
        foreach ($stmt->fetchAll() as $p) {
            $p['jahrgang'] = $p['jahrgang'] !== null ? (int) $p['jahrgang'] : null;
            $v = self::vergleichen($felder, $p);
            if ($v['stufe'] !== null) {
                $p['stufe']   = $v['stufe'];
                $p['abstand'] = $v['abstand'];
                $treffer[] = $p;
            }
        }
        usort($treffer, fn($a, $b) => [$a['stufe'] !== 'sicher', $a['abstand']] <=> [$b['stufe'] !== 'sicher', $b['abstand']]);
        return array_slice($treffer, 0, 5);
    }
}
