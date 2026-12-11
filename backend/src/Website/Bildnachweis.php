<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/**
 * Bildnachweis nach dem Schema Urheber · Lizenz · Quelle (TASL).
 *
 * Grundregel: Ein Foto darf nur gezeigt werden, wenn es ein eigenes Foto ist
 * oder Lizenzangaben vorliegen. Sonst zeigt die Website die Inschrift.
 */
final class Bildnachweis
{
    /** Darf das Foto (Stein oder Verlegeort-Foto) öffentlich gezeigt werden? */
    public static function erlaubt(array $foto): bool
    {
        $hatQuelle = !empty($foto['foto_pfad']) || !empty($foto['wikimedia_commons']);
        if (!$hatQuelle) {
            return false;
        }
        return !empty($foto['foto_eigenes']) || trim((string) ($foto['foto_lizenz_name'] ?? '')) !== '';
    }

    /**
     * Bestandteile des Nachweises.
     * @return array{autor: ?string, autor_url: ?string, lizenz: ?string, lizenz_url: ?string, quelle: ?string, quelle_url: ?string, ausschnitt: bool, eigen: bool}
     */
    public static function teile(array $foto, bool $ausschnitt = false): array
    {
        $commons = !empty($foto['wikimedia_commons'])
            ? 'https://commons.wikimedia.org/wiki/File:' . rawurlencode(str_replace(' ', '_', (string) $foto['wikimedia_commons']))
            : null;

        if (!empty($foto['foto_eigenes'])) {
            return [
                'autor'      => Konfig::get('bildnachweis_eigen', Konfig::titel()),
                'autor_url'  => null,
                'lizenz'     => Konfig::get('bildnachweis_eigen_lizenz'),
                'lizenz_url' => Konfig::get('bildnachweis_eigen_lizenz_url'),
                'quelle'     => $commons ? 'Wikimedia Commons' : null,
                'quelle_url' => $commons,
                'ausschnitt' => $ausschnitt,
                'eigen'      => true,
            ];
        }

        return [
            'autor'      => self::klartext($foto['foto_lizenz_autor'] ?? null),
            'autor_url'  => null,
            'lizenz'     => self::klartext($foto['foto_lizenz_name'] ?? null),
            'lizenz_url' => self::sichereUrl($foto['foto_lizenz_url'] ?? null),
            'quelle'     => $commons ? 'Wikimedia Commons' : null,
            'quelle_url' => $commons,
            'ausschnitt' => $ausschnitt,
            'eigen'      => false,
        ];
    }

    /** Nachweis als HTML-Zeile: „Foto: Max Muster, CC BY-SA 4.0, via Wikimedia Commons (Ausschnitt)“ */
    public static function html(array $teile): string
    {
        $e = static fn(?string $t) => htmlspecialchars((string) $t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = static fn(?string $text, ?string $url) => $url
            ? '<a href="' . $e($url) . '" rel="noopener license" target="_blank">' . $e($text) . '</a>'
            : $e($text);

        $stuecke = [];
        if (!empty($teile['autor'])) {
            $stuecke[] = $link($teile['autor'], $teile['autor_url'] ?? null);
        }
        if (!empty($teile['lizenz'])) {
            $stuecke[] = $link($teile['lizenz'], $teile['lizenz_url'] ?? null);
        }
        $text = 'Foto: ' . ($stuecke !== [] ? implode(', ', $stuecke) : 'unbekannt');
        if (!empty($teile['quelle'])) {
            $text .= ', via ' . $link($teile['quelle'], $teile['quelle_url'] ?? null);
        }
        if (!empty($teile['ausschnitt'])) {
            $text .= ' (Ausschnitt)';
        }
        return $text;
    }

    /** Nachweis als reiner Text (z. B. für Alternativtexte und die Quellenseite) */
    public static function text(array $teile): string
    {
        return trim(html_entity_decode(strip_tags(self::html($teile)), ENT_QUOTES, 'UTF-8'));
    }

    private static function klartext(?string $text): ?string
    {
        $text = trim(html_entity_decode(strip_tags((string) $text), ENT_QUOTES, 'UTF-8'));
        return $text !== '' ? $text : null;
    }

    private static function sichereUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        return preg_match('#^https?://#i', $url) ? $url : null;
    }
}
