<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/**
 * Lageplan eines Verlegeorts aus den Rasterpositionen der freigegebenen Steine.
 *
 * Nicht freigegebene Steine sind ausgeblendet; Zeilen und Spalten, in denen nur sie lagen,
 * fallen weg. Zeilen und Spalten, in denen überhaupt kein Stein liegt, sind dagegen echte
 * Lücken vor Ort (mehrere Steingruppen in einer Flucht) und bleiben als schmaler Abstand
 * erhalten. Mehrere Leerspalten hintereinander werden zu einer Lücke zusammengefasst.
 */
final class Lageplan
{
    /** Breite einer Stolperschwelle ohne Angabe (Rasterzellen, wie in der Verwaltung) */
    public const SCHWELLE_BREITE = 8;

    /** @var array<int, array{zeile: int, spalte: int, breite: int}> Stein-ID → Position im dargestellten Raster */
    public array $positionen = [];
    /** Anzahl der Rasterspalten/-zeilen einschließlich Lücken (für CSS-Grid) */
    public int $zeilen = 0;
    public int $spalten = 0;
    /** @var array Steine ohne Rasterposition */
    public array $ohnePosition = [];

    /** @var list<bool> je dargestellter Spalte/Zeile: true = Lücke */
    private array $spaltenLuecke = [];
    private array $zeilenLuecke = [];

    private const RICHTUNGEN = ['Norden', 'Nordosten', 'Osten', 'Südosten', 'Süden', 'Südwesten', 'Westen', 'Nordwesten'];

    /**
     * @param array $steine       freigegebene Steine mit id, pos_x (Spalte), pos_y (Zeile)
     * @param array $ausgeblendet Positionen (pos_x, pos_y) nicht freigegebener Steine am selben Ort
     */
    public function __construct(array $steine, public ?float $drehung = null, array $ausgeblendet = [])
    {
        $mitPos = array_filter($steine, fn($s) => $s['pos_x'] !== null && $s['pos_y'] !== null);
        $this->ohnePosition = array_values(array_filter($steine, fn($s) => $s['pos_x'] === null || $s['pos_y'] === null));
        if ($mitPos === []) {
            return;
        }

        $versteckt = array_filter($ausgeblendet, fn($s) => $s['pos_x'] !== null && $s['pos_y'] !== null);
        // Eine Schwelle belegt die Spalten pos_x … pos_x + Breite − 1
        $spalten = fn(array $liste) => array_merge([], ...array_map(
            fn($s) => range((int) $s['pos_x'], (int) $s['pos_x'] + self::zellen($s) - 1),
            array_values($liste)
        ));
        [$sIndex, $this->spaltenLuecke] = self::achse($spalten($mitPos), $spalten($versteckt));
        [$zIndex, $this->zeilenLuecke] = self::achse(
            array_map(fn($s) => (int) $s['pos_y'], $mitPos),
            array_map(fn($s) => (int) $s['pos_y'], $versteckt),
        );

        foreach ($mitPos as $s) {
            $x = (int) $s['pos_x'];
            $this->positionen[(int) $s['id']] = [
                'zeile'    => $zIndex[(int) $s['pos_y']],
                'spalte'   => $sIndex[$x],
                'breite'   => $sIndex[$x + self::zellen($s) - 1] - $sIndex[$x] + 1,
                'schwelle' => ($s['typ'] ?? 'stein') === 'schwelle',
            ];
        }
        $this->zeilen  = count($this->zeilenLuecke);
        $this->spalten = count($this->spaltenLuecke);
    }

    /** Anzahl Rasterzellen eines Eintrags: Stein 1, Schwelle raster_breite (leer = 8) */
    public static function zellen(array $s): int
    {
        if (($s['typ'] ?? 'stein') !== 'schwelle') {
            return 1;
        }
        $b = (int) ($s['raster_breite'] ?? 0);
        return $b > 0 ? $b : self::SCHWELLE_BREITE;
    }

    /**
     * Bildet eine Rasterachse (Spalten oder Zeilen) auf die Darstellung ab.
     *
     * @param list<int> $belegt    Koordinaten freigegebener Steine
     * @param list<int> $versteckt Koordinaten ausgeblendeter Steine
     * @return array{0: array<int, int>, 1: list<bool>} Originalkoordinate → 1-basierte Darstellungs-
     *         position; je Darstellungsposition, ob sie eine Lücke ist
     */
    private static function achse(array $belegt, array $versteckt): array
    {
        $belegtSet    = array_flip($belegt);
        $verstecktSet = array_flip($versteckt);
        $index  = [];
        $luecke = [];
        for ($k = min($belegt); $k <= max($belegt); $k++) {
            if (isset($belegtSet[$k])) {
                $luecke[] = false;
                $index[$k] = count($luecke);
            } elseif (!isset($verstecktSet[$k]) && end($luecke) === false) {
                $luecke[] = true;   // echte Lücke, aufeinanderfolgende zusammengefasst
            }
            // nur ausgeblendete Steine: Zeile/Spalte fällt weg
        }
        return [$index, $luecke];
    }

    /** Lohnt sich ein Raster (mehr als ein Stein mit Position)? */
    public function hatRaster(): bool
    {
        return count($this->positionen) > 1;
    }

    /** Hat der Plan Lücken, d. h. mehrere Steingruppen? */
    public function hatLuecken(): bool
    {
        return in_array(true, $this->spaltenLuecke, true) || in_array(true, $this->zeilenLuecke, true);
    }

    /** Wert für grid-template-columns: Steinspalten breit, Lücken schmal */
    public function spaltenVorlage(): string
    {
        return implode(' ', array_map(fn($l) => $l ? 'minmax(0, 0.35fr)' : 'minmax(0, 1fr)', $this->spaltenLuecke));
    }

    /** Wert für grid-template-rows: Lückenzeilen schmal */
    public function zeilenVorlage(): string
    {
        return implode(' ', array_map(fn($l) => $l ? '1.5rem' : 'auto', $this->zeilenLuecke));
    }

    /** Breite des Plans in Steinbreiten (Lücken anteilig) */
    public function breite(): float
    {
        return array_sum(array_map(fn($l) => $l ? 0.35 : 1.0, $this->spaltenLuecke));
    }

    /**
     * „Reihe 1 von 2, 3. Stein von links“, „3. Stein von links (von 5)“ bzw. bei mehreren Gruppen
     * „2. Gruppe von links (von 3), 1. Stein von links“. Gezählt werden Steinspalten, keine Lücken.
     */
    public function lageText(int $steinId): ?string
    {
        if (!$this->hatRaster() || !isset($this->positionen[$steinId]) || $this->positionen[$steinId]['schwelle']) {
            return null;
        }
        $p = $this->positionen[$steinId];

        // Spalten in Gruppen (durch Lückenspalten getrennt) einteilen
        $gruppen = [[]];
        foreach ($this->spaltenLuecke as $i => $luecke) {
            if ($luecke) {
                $gruppen[] = [];
            } else {
                $gruppen[count($gruppen) - 1][] = $i + 1;
            }
        }
        foreach ($gruppen as $g => $spalten) {
            $platz = array_search($p['spalte'], $spalten, true);
            if ($platz !== false) {
                break;
            }
        }

        if (count($gruppen) > 1) {
            $teile = [($g + 1) . '. Gruppe von links (von ' . count($gruppen) . ')'];
            if (count($spalten) > 1) {
                $teile[] = ($platz + 1) . '. Stein von links';
            }
        } else {
            $teile = [($platz + 1) . '. Stein von links' . ($this->steinZeilen() <= 1 ? ' (von ' . count($spalten) . ')' : '')];
        }

        if ($this->steinZeilen() > 1) {
            $zeile = count(array_filter(array_slice($this->zeilenLuecke, 0, $p['zeile']), fn($l) => !$l));
            array_unshift($teile, 'Reihe ' . $zeile . ' von ' . $this->steinZeilen());
        }
        return implode(', ', $teile);
    }

    private function steinZeilen(): int
    {
        return count(array_filter($this->zeilenLuecke, fn($l) => !$l));
    }

    /** Himmelsrichtung, in die die obere Rasterkante zeigt */
    public function obenRichtung(): ?string
    {
        if ($this->drehung === null) {
            return null;
        }
        $winkel = fmod(fmod($this->drehung, 360) + 360, 360);
        return self::RICHTUNGEN[(int) round($winkel / 45) % 8];
    }
}
