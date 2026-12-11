<?php

declare(strict_types=1);

/**
 * Hilfsfunktionen für die Templates der öffentlichen Website (globaler Namensraum).
 */

use Stolpersteine\Website\Bildnachweis;
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;

if (!function_exists('e')) {
    /** HTML-Maskierung */
    function e(mixed $text): string
    {
        return htmlspecialchars((string) ($text ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Mehrzeiligen Text mit Zeilenumbrüchen ausgeben */
    function e_nl(?string $text): string
    {
        return nl2br(e(trim((string) $text)), false);
    }

    /** SVG-Icon aus dem Sprite (assets/icons.svg) */
    function icon(string $name, string $label = ''): string
    {
        $aria = $label !== '' ? ' role="img" aria-label="' . e($label) . '"' : ' aria-hidden="true"';
        return '<svg class="icon icon-' . e($name) . '"' . $aria . ' focusable="false"><use href="/assets/icons.svg#' . e($name) . '"></use></svg>';
    }

    /** Externer Link mit Hinweis für Screenreader */
    function extern(string $url, string $text, string $klasse = ''): string
    {
        return '<a href="' . e($url) . '" target="_blank" rel="noopener"' . ($klasse !== '' ? ' class="' . e($klasse) . '"' : '') . '>'
            . e($text) . icon('extern') . '<span class="visually-hidden"> (öffnet externe Seite)</span></a>';
    }

    /** Bildnachweis-HTML */
    function nachweis(array $bild): string
    {
        return Bildnachweis::html($bild['nachweis']);
    }

    function datum(?string $iso, ?string $genauigkeit = 'tag'): string
    {
        return e(Format::datum($iso, $genauigkeit));
    }

    function zahl(int|float|null $n): string
    {
        return Format::zahl($n);
    }

    /** Einzahl/Mehrzahl: mz(1, 'Stein', 'Steine') → „1 Stein“ */
    function mz(int $n, string $einzahl, string $mehrzahl): string
    {
        return Format::zahl($n) . ' ' . ($n === 1 ? $einzahl : $mehrzahl);
    }

    function link_stein(array $s): string
    {
        return Links::stein($s);
    }

    function link_ort(array $o, string $idFeld = 'id'): string
    {
        return Links::ort($o, $idFeld);
    }
}
