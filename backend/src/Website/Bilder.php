<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/**
 * Wählt das Bild für einen Stein oder Ort und baut die Angaben für das Template
 * (Adresse, srcset, Alternativtext, Bildnachweis).
 */
final class Bilder
{
    /**
     * Bild eines Steins: 1. eigenes Steinfoto, 2. Zuschnitt aus dem Verlegeort-Foto, sonst null (→ Inschrift-Kachel).
     * Mit $zuschnittZuerst (Lageplan) kommt der Zuschnitt vor dem Steinfoto, damit alle Zellen aus demselben Foto stammen.
     */
    public static function fuerStein(array $s, bool $zuschnittZuerst = false): ?array
    {
        $alt = (Format::istSchwelle($s) ? 'Stolperschwelle ' : 'Stolperstein für ') . Format::name($s)
            . (isset($s['strasse']) ? ', ' . Format::adresse($s) : '');

        $zuschnitt = self::zuschnitt($s, $alt);
        if ($zuschnittZuerst && $zuschnitt !== null) {
            return $zuschnitt;
        }
        if (Bildnachweis::erlaubt($s)) {
            return self::bild('stein', (int) $s['id'], $alt, Bildnachweis::teile($s), null);
        }
        return $zuschnitt;
    }

    private static function zuschnitt(array $s, string $alt): ?array
    {
        if (empty($s['zuschnitt_id'])) {
            return null;
        }
        $quelle = [
            'foto_pfad'         => $s['z_foto_pfad'] ?? null,
            'wikimedia_commons' => $s['z_wikimedia_commons'] ?? null,
            'foto_eigenes'      => $s['z_foto_eigenes'] ?? 0,
            'foto_lizenz_autor' => $s['z_foto_lizenz_autor'] ?? null,
            'foto_lizenz_name'  => $s['z_foto_lizenz_name'] ?? null,
            'foto_lizenz_url'   => $s['z_foto_lizenz_url'] ?? null,
        ];
        if (!Bildnachweis::erlaubt($quelle)) {
            return null;
        }
        // Schwellen-Zuschnitte sind Querformat, Steine quadratisch
        return self::bild('zuschnitt', (int) $s['zuschnitt_id'], $alt, Bildnachweis::teile($quelle, true), Format::istSchwelle($s) ? null : 1.0);
    }

    /** Bild eines Verlegeort-Fotos */
    public static function fuerOrtfoto(array $f, string $alt): ?array
    {
        if (!Bildnachweis::erlaubt($f)) {
            return null;
        }
        return self::bild('ortfoto', (int) $f['id'], $alt, Bildnachweis::teile($f), null);
    }

    private static function bild(string $typ, int $id, string $alt, array $nachweis, ?float $verhaeltnis): array
    {
        $satz = static fn(array $groessen): string => implode(', ', array_map(fn($g) => Links::bild($typ, $id, $g) . ' ' . $g . 'w', $groessen));
        return [
            'typ'         => $typ,
            'id'          => $id,
            'src'         => Links::bild($typ, $id, 800),
            'klein'       => Links::bild($typ, $id, 320),
            'gross'       => Links::bild($typ, $id, 1600),
            // Hauptbilder/Galerie; Mini-Vorschau (56–130 px); Kacheln (am Handy volle Breite)
            'srcset'        => $satz([320, 800, 1200, 1600]),
            'srcset_klein'  => $satz([160, 320]),
            'srcset_kachel' => $satz([320, 480]),
            'alt'         => $alt,
            'nachweis'    => $nachweis,
            'verhaeltnis' => $verhaeltnis,
        ];
    }
}
