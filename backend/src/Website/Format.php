<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Service\Wikitext;

/**
 * Formatierung für die öffentliche Website: Namen, Daten nach Genauigkeit, Adressen, Slugs.
 */
final class Format
{
    private const MONATE = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    /** „9. August 1939“ / „August 1939“ / „1939“ je nach Genauigkeit (tag|monat|jahr) */
    public static function datum(?string $iso, ?string $genauigkeit = 'tag'): ?string
    {
        if ($iso === null || $iso === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) {
            return null;
        }
        [$jahr, $monat, $tag] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        return match ($genauigkeit ?: 'tag') {
            'jahr'  => (string) $jahr,
            'monat' => self::MONATE[$monat] . ' ' . $jahr,
            default => $tag . '. ' . self::MONATE[$monat] . ' ' . $jahr,
        };
    }

    /** ISO-Datum für schema.org, gekürzt nach Genauigkeit (1939 / 1939-08 / 1939-08-09) */
    public static function isoDatum(?string $iso, ?string $genauigkeit = 'tag'): ?string
    {
        if ($iso === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) {
            return null;
        }
        return match ($genauigkeit ?: 'tag') {
            'jahr'  => $m[1],
            'monat' => $m[1] . '-' . $m[2],
            default => $m[1] . '-' . $m[2] . '-' . $m[3],
        };
    }

    public static function jahr(?string $iso): ?string
    {
        return ($iso !== null && preg_match('/^(\d{4})/', $iso, $m)) ? $m[1] : null;
    }

    /** Kurze Lebensdaten: „1872–1939“, „geb. 1872“, „gest. 1942“ */
    public static function lebensdaten(array $p): string
    {
        if (self::istSchwelle($p)) {
            return 'Stolperschwelle';
        }
        $g = self::jahr($p['geburtsdatum'] ?? null);
        $s = self::jahr($p['sterbedatum'] ?? null);
        if ($g && $s) {
            return $g . '–' . $s;
        }
        if ($g) {
            return 'geb. ' . $g;
        }
        return $s ? 'gest. ' . $s : '';
    }

    /** Zeile einer Stolperschwelle (typ = schwelle)? */
    public static function istSchwelle(array $s): bool
    {
        return ($s['typ'] ?? 'stein') === 'schwelle';
    }

    /** Titel Vorname Nachname; bei einer Stolperschwelle ihre Bezeichnung */
    public static function name(array $p): string
    {
        if (self::istSchwelle($p)) {
            return trim((string) ($p['bezeichnung'] ?? '')) ?: 'Stolperschwelle';
        }
        return trim(implode(' ', array_filter([
            $p['titel'] ?? null, $p['vorname'] ?? null, $p['nachname'] ?? null,
        ], fn($t) => $t !== null && trim((string) $t) !== '')));
    }

    /** Nachname, Vorname (für Register) */
    public static function nameRegister(array $p): string
    {
        $vorne = trim(implode(' ', array_filter([$p['titel'] ?? null, $p['vorname'] ?? null])));
        return trim((string) ($p['nachname'] ?? '')) . ($vorne !== '' ? ', ' . $vorne : '');
    }

    /** „Breiter Weg 12“ */
    public static function adresse(array $o): string
    {
        $text = trim(($o['strasse'] ?? '') . ' ' . ($o['hausnummer'] ?? ''));
        return $text !== '' ? $text : 'Verlegeort ' . ($o['verlegeort_id'] ?? $o['id'] ?? '');
    }

    /** URL-Slug: Kleinbuchstaben, Umlaute umschreiben, nur a–z, 0–9 und Bindestrich */
    public static function slug(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'ó' => 'o', 'ç' => 'c', 'ñ' => 'n']);
        if (function_exists('iconv')) {
            $umschrift = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if ($umschrift !== false) {
                $text = $umschrift;
            }
        }
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
        return trim($text, '-');
    }

    /** Suchnormalisierung: Umlaute und ß gleichwertig zu ae/oe/ue/ss */
    public static function umschrift(string $text): string
    {
        return strtr(mb_strtolower($text), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    }

    public static function groesse(?int $bytes): ?string
    {
        if (!$bytes) {
            return null;
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 0, ',', '.') . ' KB';
        }
        return number_format($bytes / 1024 / 1024, 1, ',', '.') . ' MB';
    }

    /** Lesbarer Dokumenttitel aus Dateinamen-Titeln („Abolnik_Emanuel.PDF“ → „Abolnik Emanuel“) */
    public static function dokumentTitel(?string $titel): string
    {
        $titel = trim((string) $titel);
        $titel = preg_replace('/\.(pdf|docx?|html?)$/i', '', $titel) ?? $titel;
        return trim(str_replace('_', ' ', $titel));
    }

    /** Domain ohne www. */
    public static function domain(?string $url): ?string
    {
        $host = $url ? parse_url($url, PHP_URL_HOST) : null;
        return $host ? preg_replace('/^www\./i', '', strtolower($host)) : null;
    }

    /** Zahl mit Tausenderpunkt */
    public static function zahl(int|float|null $n): string
    {
        return number_format((float) ($n ?? 0), 0, ',', '.');
    }

    /** Entfernung in m / km */
    public static function entfernung(?float $meter): string
    {
        if ($meter === null) {
            return '';
        }
        return $meter < 1000 ? (string) (round($meter / 10) * 10) . ' m' : number_format($meter / 1000, 1, ',', '.') . ' km';
    }

    /** Zahlwort für kleine Mengen (für Alternativtexte) */
    public static function anzahlWort(int $n): string
    {
        $w = [1 => 'einem', 2 => 'zwei', 3 => 'drei', 4 => 'vier', 5 => 'fünf', 6 => 'sechs', 7 => 'sieben', 8 => 'acht', 9 => 'neun', 10 => 'zehn', 11 => 'elf', 12 => 'zwölf'];
        return $w[$n] ?? (string) $n;
    }

    /**
     * Wikitext aus Feldern, die auch in den Wikipedia-Export gehen (Verlegeort-Beschreibung,
     * Hinweis), als sicheres HTML: Wikilinks als Links auf de.wikipedia, <br /> als Umbruch.
     */
    public static function wikitext(?string $text): string
    {
        return Wikitext::html($text);
    }

    /** Text kürzen an Wortgrenze */
    public static function kuerzen(?string $text, int $laenge): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
        if (mb_strlen($text) <= $laenge) {
            return $text;
        }
        $kurz = mb_substr($text, 0, $laenge);
        $pos  = mb_strrpos($kurz, ' ');
        return rtrim($pos !== false && $pos > $laenge * 0.6 ? mb_substr($kurz, 0, $pos) : $kurz, ' ,.;:') . ' …';
    }
}
