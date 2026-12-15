<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

/**
 * Einfacher Wikitext in Freitextfeldern, die unverändert in den Wikipedia-Export gehen
 * (verlegeorte.beschreibung, stolpersteine.hinweis). Dort pflegen auch andere
 * Wikipedia-Bearbeiter Links ein, z. B. [[Knochenhauerufer]] oder [[Lemma|Text]].
 *
 * Für alle anderen Ausgaben (Website, Suche, OSM, öffentliche API) wird der Text
 * hier bereinigt: Wikilinks → Linktext, <br /> → Zeilenumbruch bzw. „ – “,
 * ''kursiv''/'''fett''' → Text, &nbsp; → Leerzeichen.
 */
final class Wikitext
{
    /** Zerlegt in Text, Wikilinks und <br /> */
    private const MUSTER = '/(\[\[[^\[\]]+\]\]|<br\s*\/?>)/i';

    /** Reiner Text in einer Zeile (Suche, OSM, JSON); Umbrüche werden zu „ – “ */
    public static function klartext(?string $text): string
    {
        $aus = '';
        foreach (self::teile($text) as [$art, $wert, $ziel]) {
            $aus .= $art === 'br' ? "\n" : $wert;
        }
        $aus = preg_replace('/[ \t]*\n[\s]*/u', ' – ', trim($aus)) ?? $aus;
        return trim(preg_replace('/\s+/u', ' ', $aus) ?? $aus);
    }

    /**
     * HTML für die Website: Text maskiert, <br /> als <br>, Wikilinks als Links
     * auf die deutschsprachige Wikipedia (mit Abschnitt).
     */
    public static function html(?string $text): string
    {
        $html = '';
        foreach (self::teile($text) as [$art, $wert, $ziel]) {
            $html .= match ($art) {
                'br'   => '<br>',
                'link' => '<a href="' . htmlspecialchars(self::wikipediaUrl($ziel), ENT_QUOTES) . '" target="_blank" rel="noopener">'
                          . htmlspecialchars($wert, ENT_QUOTES) . '</a>',
                default => htmlspecialchars($wert, ENT_QUOTES),
            };
        }
        return trim($html);
    }

    /** true, wenn der Text Wikilinks oder <br /> enthält */
    public static function hatMarkup(?string $text): bool
    {
        return (bool) preg_match(self::MUSTER, (string) $text);
    }

    /**
     * @return list<array{0:string,1:string,2:string}> [art (text|link|br), anzeigetext, linkziel]
     */
    private static function teile(?string $text): array
    {
        $text  = str_replace(['&nbsp;', "\u{00A0}"], ' ', (string) $text);
        $text  = preg_replace("/'{2,}/", '', $text) ?? $text;
        $teile = preg_split(self::MUSTER, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $aus   = [];
        foreach ($teile as $teil) {
            if (preg_match('/^<br\s*\/?>$/i', $teil)) {
                $aus[] = ['br', '', ''];
            } elseif (preg_match('/^\[\[([^|\]]+)(?:\|([^\]]*))?\]\]$/', $teil, $m)) {
                $ziel  = trim($m[1]);
                $anzeige = trim($m[2] ?? '') !== '' ? trim($m[2]) : $ziel;
                $aus[] = ['link', $anzeige, $ziel];
            } else {
                $aus[] = ['text', $teil, ''];
            }
        }
        return $aus;
    }

    private static function wikipediaUrl(string $ziel): string
    {
        [$seite, $abschnitt] = array_pad(explode('#', ltrim($ziel, ':'), 2), 2, '');
        return 'https://de.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', trim($seite)))
            . ($abschnitt !== '' ? '#' . rawurlencode(str_replace(' ', '_', trim($abschnitt))) : '');
    }
}
