<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/**
 * Lageplan eines Verlegeorts aus den Rasterpositionen der freigegebenen Steine.
 *
 * Nicht freigegebene Steine sind ausgeblendet. Zeilen und Spalten, in denen danach
 * kein Stein mehr liegt, fallen weg; die Anordnung der übrigen Steine bleibt erhalten.
 */
final class Lageplan
{
    /** @var array<int, array{zeile: int, spalte: int}> Stein-ID → Position im verdichteten Raster */
    public array $positionen = [];
    public int $zeilen = 0;
    public int $spalten = 0;
    /** @var array Steine ohne Rasterposition */
    public array $ohnePosition = [];

    private const RICHTUNGEN = ['Norden', 'Nordosten', 'Osten', 'Südosten', 'Süden', 'Südwesten', 'Westen', 'Nordwesten'];

    /** @param array $steine freigegebene Steine mit id, pos_x (Spalte), pos_y (Zeile) */
    public function __construct(array $steine, public ?float $drehung = null)
    {
        $mitPos = array_filter($steine, fn($s) => $s['pos_x'] !== null && $s['pos_y'] !== null);
        $this->ohnePosition = array_values(array_filter($steine, fn($s) => $s['pos_x'] === null || $s['pos_y'] === null));

        $zeilen  = array_values(array_unique(array_map(fn($s) => (int) $s['pos_y'], $mitPos)));
        $spalten = array_values(array_unique(array_map(fn($s) => (int) $s['pos_x'], $mitPos)));
        sort($zeilen);
        sort($spalten);
        $zIndex = array_flip($zeilen);
        $sIndex = array_flip($spalten);

        foreach ($mitPos as $s) {
            $this->positionen[(int) $s['id']] = [
                'zeile'  => $zIndex[(int) $s['pos_y']] + 1,
                'spalte' => $sIndex[(int) $s['pos_x']] + 1,
            ];
        }
        $this->zeilen  = count($zeilen);
        $this->spalten = count($spalten);
    }

    /** Lohnt sich ein Raster (mehr als ein Stein mit Position)? */
    public function hatRaster(): bool
    {
        return count($this->positionen) > 1;
    }

    /** „Reihe 1 von 2, 3. Stein von links“ bzw. „3. Stein von links“ */
    public function lageText(int $steinId): ?string
    {
        if (!$this->hatRaster() || !isset($this->positionen[$steinId])) {
            return null;
        }
        $p = $this->positionen[$steinId];
        $platz = $p['spalte'] . '. Stein von links';
        if ($this->zeilen <= 1) {
            return $platz . ' (von ' . $this->spalten . ')';
        }
        return 'Reihe ' . $p['zeile'] . ' von ' . $this->zeilen . ', ' . $platz;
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
