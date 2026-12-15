<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

/**
 * Einfacher Wikitext in Freitextfeldern, die in den Wikipedia-Export gehen
 * (verlegeorte.beschreibung, verlegeorte.bemerkung_historisch, stolpersteine.hinweis).
 * Dort pflegen auch andere Wikipedia-Bearbeiter Links ein, z. B. [[Knochenhauerufer]] oder [[Lemma|Text]].
 *
 * Erlaubt sind Wikilinks und Zeilenumbrüche. Umbrüche werden als echte Zeilenumbrüche
 * gespeichert; erst der Wikipedia-Export macht <br /> daraus (wikipedia()). Älteres <br />
 * im Text wird überall wie ein Umbruch behandelt.
 *
 * Für alle anderen Ausgaben wird der Text hier umgewandelt:
 *  - html():     Website – Links auf de.wikipedia, Umbrüche als <br>, sonst maskiert
 *  - klartext(): Suche, OSM, öffentliche API – Linktext, Umbrüche als „ – “
 * ''kursiv''/'''fett''' → Text, &nbsp; → Leerzeichen.
 *
 * syntaxProbleme() prüft, ob der Text nur diese einfache Syntax nutzt (gleiche Regeln wie
 * frontend/js/wikitext.js → wikiSyntax()).
 */
final class Wikitext
{
    /** Zerlegt in Text, Wikilinks, <br /> und Zeilenumbrüche (Links enthalten keinen Umbruch) */
    private const MUSTER = '/(\[\[[^\[\]\n]+\]\]|<br\s*\/?>|\r?\n)/i';

    /** Namensräume, deren Links nicht in eine Ortsangabe gehören (Kategorie/Datei wirken sogar auf die Seite) */
    private const NAMENSRAEUME = ['Datei', 'File', 'Bild', 'Image', 'Kategorie', 'Category', 'Vorlage', 'Template',
                                  'Wikipedia', 'WP', 'Benutzer', 'User', 'Hilfe', 'Help', 'Portal', 'Spezial', 'Special'];

    /** Wikitext für den Wikipedia-Export: Zeilenumbrüche → <br /> */
    public static function wikipedia(?string $text): string
    {
        $text = trim(str_replace("\r", '', (string) $text));
        return preg_replace('/[ \t]*\n[ \t]*/', '<br />', $text) ?? $text;
    }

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
     * HTML für die Website: Text maskiert, Umbrüche als <br>, Wikilinks als Links
     * auf die deutschsprachige Wikipedia (mit Abschnitt).
     */
    public static function html(?string $text): string
    {
        $teile = self::teile($text);
        // Umbrüche am Anfang und Ende weglassen
        while ($teile !== [] && $teile[0][0] === 'br') {
            array_shift($teile);
        }
        while ($teile !== [] && $teile[count($teile) - 1][0] === 'br') {
            array_pop($teile);
        }
        $html = '';
        foreach ($teile as [$art, $wert, $ziel]) {
            $html .= match ($art) {
                'br'   => '<br>',
                'link' => '<a href="' . htmlspecialchars(self::wikipediaUrl($ziel), ENT_QUOTES) . '" target="_blank" rel="noopener">'
                          . htmlspecialchars($wert, ENT_QUOTES) . '</a>',
                default => htmlspecialchars($wert, ENT_QUOTES),
            };
        }
        return trim($html);
    }

    /** true, wenn der Text Wikilinks oder Umbrüche enthält */
    public static function hatMarkup(?string $text): bool
    {
        return (bool) preg_match(self::MUSTER, (string) $text);
    }

    /**
     * Wikilinks im Text.
     *
     * @return list<array{ziel: string, text: string}>
     */
    public static function links(?string $text): array
    {
        $aus = [];
        foreach (self::teile($text) as [$art, $wert, $ziel]) {
            if ($art === 'link') {
                $aus[] = ['ziel' => $ziel, 'text' => $wert];
            }
        }
        return $aus;
    }

    /**
     * Syntaxprüfung eines Freitextfelds. Nur Wikilinks und Zeilenumbrüche sind vorgesehen.
     *
     * @return list<array{code: string, meldung: string}>
     */
    public static function syntaxProbleme(?string $text): array
    {
        $text = (string) $text;
        $p    = [];
        if (preg_match('/<br\s*\/?>/i', $text)) {
            $p['br'] = 'HTML-Umbruch „<br />“: bitte echte Zeilenumbrüche (Enter) verwenden, der Wikipedia-Export setzt <br /> selbst.';
        }
        if (preg_match('/<(?!br\s*\/?>)\/?([a-z][a-z0-9]*)[^>]*>/i', $text, $m)) {
            $p['html'] = 'HTML „<' . $m[1] . '>“ wird nicht unterstützt (Website und Exporte zeigen es als Text).';
        }
        if (str_contains($text, '{{') || str_contains($text, '}}')) {
            $p['vorlage'] = 'Vorlagen „{{…}}“ werden nicht unterstützt.';
        }
        if (preg_match('/(?<!\[)\[(https?:)?\/\//i', $text)) {
            $p['extern'] = 'Externe Links „[http…]“ werden nicht unterstützt – nur Wikilinks „[[…]]“.';
        }
        $ohneLinks = preg_replace('/\[\[[^\[\]\n]+\]\]/', '', $text) ?? $text;
        if (str_contains($ohneLinks, '[[') || str_contains($ohneLinks, ']]')) {
            $p['klammer'] = 'Link-Klammern unvollständig: „[[“ und „]]“ müssen paarweise in einer Zeile stehen.';
        }
        foreach (self::rohLinks($text) as [$ziel, $anzeige]) {
            if (trim($ziel) === '' || ($anzeige !== null && trim($anzeige) === '')) {
                $p['leer'] = 'Leerer Link „[[' . $ziel . ($anzeige !== null ? '|' . $anzeige : '') . ']]“.';
            } elseif (($ns = self::namensraum($ziel)) !== null) {
                $p['namensraum'] = 'Link in den Namensraum „' . $ns . ':“ gehört nicht in die Ortsangabe.';
            } elseif (str_starts_with(trim($ziel), '#')) {
                $p['anker'] = 'Link „[[' . $ziel . ']]“ zeigt nur auf einen Abschnitt der Liste selbst.';
            }
        }
        $aus = [];
        foreach ($p as $code => $meldung) {
            $aus[] = ['code' => $code, 'meldung' => $meldung];
        }
        return $aus;
    }

    /**
     * Syntaxprüfung eines Lemma-Felds (nur der Artikelname, z. B. „Breiter Weg (Magdeburg)“).
     *
     * @return list<array{code: string, meldung: string}>
     */
    public static function lemmaProbleme(?string $lemma): array
    {
        $lemma = trim((string) $lemma);
        if ($lemma === '') {
            return [];
        }
        if (preg_match('/[\[\]{}|<>]/', $lemma)) {
            return [['code' => 'lemma', 'meldung' => 'Nur den Artikelnamen eintragen, ohne [[ ]], | oder Vorlagen.']];
        }
        if (preg_match('#^https?://#i', $lemma)) {
            return [['code' => 'lemma', 'meldung' => 'Bitte den Artikelnamen eintragen, nicht die Adresse der Seite.']];
        }
        return [];
    }

    /** Namensraum-Präfix eines Linkziels, falls er in Ortsangaben nicht vorkommen soll */
    public static function namensraum(string $ziel): ?string
    {
        if (preg_match('/^\s*:?\s*([^:]+?)\s*:/u', $ziel, $m)) {
            foreach (self::NAMENSRAEUME as $ns) {
                if (mb_strtolower($m[1]) === mb_strtolower($ns)) {
                    return $m[1];
                }
            }
        }
        return null;
    }

    /** @return list<array{0: string, 1: ?string}> [ziel, anzeigetext oder null] ohne Normalisierung */
    private static function rohLinks(string $text): array
    {
        preg_match_all('/\[\[([^\[\]\n|]*)(?:\|([^\[\]\n]*))?\]\]/', $text, $m, PREG_SET_ORDER);
        return array_map(fn($x) => [$x[1], array_key_exists(2, $x) ? $x[2] : null], $m);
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
            if (preg_match('/^(<br\s*\/?>|\r?\n)$/i', $teil)) {
                $aus[] = ['br', '', ''];
            } elseif (preg_match('/^\[\[([^|\]]+)(?:\|([^\]]*))?\]\]$/', $teil, $m)) {
                $ziel    = trim($m[1]);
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
