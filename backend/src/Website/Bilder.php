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
     * Bild eines Steins: 1. Zuschnitt aus dem Verlegeort-Foto, 2. eigenes Steinfoto, sonst null (→ Inschrift-Kachel).
     */
    public static function fuerStein(array $s): ?array
    {
        $alt = 'Stolperstein für ' . Format::name($s) . (isset($s['strasse']) ? ', ' . Format::adresse($s) : '');

        if (!empty($s['zuschnitt_id'])) {
            $quelle = [
                'foto_pfad'         => $s['z_foto_pfad'] ?? null,
                'wikimedia_commons' => $s['z_wikimedia_commons'] ?? null,
                'foto_eigenes'      => $s['z_foto_eigenes'] ?? 0,
                'foto_lizenz_autor' => $s['z_foto_lizenz_autor'] ?? null,
                'foto_lizenz_name'  => $s['z_foto_lizenz_name'] ?? null,
                'foto_lizenz_url'   => $s['z_foto_lizenz_url'] ?? null,
            ];
            if (Bildnachweis::erlaubt($quelle)) {
                return self::bild('zuschnitt', (int) $s['zuschnitt_id'], $alt, Bildnachweis::teile($quelle, true), 1.0);
            }
        }
        if (Bildnachweis::erlaubt($s)) {
            return self::bild('stein', (int) $s['id'], $alt, Bildnachweis::teile($s), null);
        }
        return null;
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
        $srcset = implode(', ', array_map(fn($g) => Links::bild($typ, $id, $g) . ' ' . $g . 'w', BildService::GROESSEN));
        return [
            'typ'         => $typ,
            'id'          => $id,
            'src'         => Links::bild($typ, $id, 800),
            'klein'       => Links::bild($typ, $id, 320),
            'gross'       => Links::bild($typ, $id, 1600),
            'srcset'      => $srcset,
            'alt'         => $alt,
            'nachweis'    => $nachweis,
            'verhaeltnis' => $verhaeltnis,
        ];
    }
}
