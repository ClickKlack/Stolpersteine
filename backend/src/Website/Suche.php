<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\OeffentlichRepository;

/**
 * Suche der Website: einfache Suche, erweiterte Suche und Volltext in Dokumenten.
 */
final class Suche
{
    /** Felder der erweiterten Suche */
    public const ERWEITERT = [
        'nachname', 'vorname', 'geburtsname', 'geboren_von', 'geboren_bis', 'gestorben_von', 'gestorben_bis',
        'stadtteil', 'strasse', 'verlegt_von', 'verlegt_bis', 'inschrift', 'mit_foto', 'mit_biografie',
    ];

    /** MariaDB-Standard: kürzere Wörter sind nicht im FULLTEXT-Index */
    private const MIN_WORTLAENGE = 3;
    private const AUSSCHNITT = 200;

    public function __construct(private OeffentlichRepository $repo)
    {
    }

    /** Anfrage aus GET-Parametern normalisieren */
    public function anfrage(array $get): array
    {
        $text = static fn($k) => mb_substr(trim((string) ($get[$k] ?? '')), 0, 100);
        $a = ['q' => $text('q')];
        foreach (self::ERWEITERT as $feld) {
            $a[$feld] = in_array($feld, ['mit_foto', 'mit_biografie'], true) ? !empty($get[$feld]) : $text($feld);
        }
        // Dokumentensuche ist Standard; ausgeschaltet nur mit dok=0 aus dem Formular
        $a['dok'] = !isset($get['dok']) || $get['dok'] === '1';
        if (isset($get['gesendet']) && !isset($get['dok'])) {
            $a['dok'] = false;
        }
        $a['erweitert_aktiv'] = false;
        foreach (self::ERWEITERT as $feld) {
            if (!empty($a[$feld])) {
                $a['erweitert_aktiv'] = true;
            }
        }
        $a['aktiv'] = $a['q'] !== '' || $a['erweitert_aktiv'];
        return $a;
    }

    /**
     * @return array{steine: array, orte: array, dokumente: array, aehnlich: array, gesamt: int}
     */
    public function ausfuehren(array $a): array
    {
        $start = microtime(true);
        [$boolean, $kurz, $woerter] = self::begriffe($a['q']);

        $filter = $a;
        if ($a['stadtteil'] !== '') {
            foreach ($this->repo->stadtteile() as $st) {
                if (Format::slug($st['name']) === $a['stadtteil']) {
                    $filter['stadtteil_id'] = (int) $st['id'];
                }
            }
        }
        foreach (['geboren', 'gestorben', 'verlegt'] as $f) {
            $filter[$f . '_von'] = $a[$f . '_von'];
            $filter[$f . '_bis'] = $a[$f . '_bis'];
        }

        $steine = ($boolean !== '' || $kurz !== [] || $a['erweitert_aktiv'])
            ? $this->personenZusammenfassen($this->repo->sucheSteine($boolean, $kurz, $filter))
            : [];

        $orte = [];
        if ($a['q'] !== '' && !$a['erweitert_aktiv']) {
            $orte = $this->repo->sucheOrte($a['q']);
        }

        $dokumente = [];
        if ($a['dok'] && $boolean !== '' && !$a['erweitert_aktiv']) {
            $gefundeneSteine = array_flip(array_map(fn($s) => (int) $s['id'], $steine));
            foreach ($this->repo->sucheDokumente($boolean) as $d) {
                $ausschnitt = self::ausschnitt((string) $d['text'], $woerter);
                if ($ausschnitt === null) {
                    continue;
                }
                $stein = $this->repo->stein((int) $d['stein_id']);
                if ($stein === null) {
                    continue;
                }
                $dokumente[] = [
                    'stein'       => $stein,
                    'link'        => $this->link($stein),
                    'titel'       => Format::dokumentTitel($d['titel']),
                    'quelle'      => $d['quelle_name'] ?: $d['quelle'],
                    'ausschnitt'  => $ausschnitt,
                    'auch_person' => isset($gefundeneSteine[(int) $d['stein_id']]),
                ];
                unset($d['text']);
            }
        }

        $gesamt   = count($steine) + count($orte) + count($dokumente);
        $aehnlich = $gesamt === 0 && $woerter !== [] ? $this->repo->aehnlicheNamen($woerter[0]) : [];

        Logger::get()->info('Suche', [
            'q' => $a['q'], 'erweitert' => $a['erweitert_aktiv'], 'dok' => $a['dok'],
            'steine' => count($steine), 'orte' => count($orte), 'dokumente' => count($dokumente),
            'ms' => (int) ((microtime(true) - $start) * 1000),
        ]);
        return compact('steine', 'orte', 'dokumente', 'aehnlich', 'gesamt');
    }

    /**
     * Treffer mit Link versehen; Personen mit eigener Seite (mehrere Steine) nur einmal, mit Link auf die Personenseite.
     */
    private function personenZusammenfassen(array $steine): array
    {
        $ergebnis = [];
        $gesehen  = [];
        foreach ($steine as $s) {
            $pid = (int) ($s['person_id'] ?? 0);
            if ($pid > 0 && isset($this->repo->personenMitSeite()[$pid])) {
                if (isset($gesehen[$pid])) {
                    continue;
                }
                $gesehen[$pid] = true;
            }
            $s['link'] = $this->link($s);
            $ergebnis[] = $s;
        }
        return $ergebnis;
    }

    private function link(array $s): string
    {
        $pid = (int) ($s['person_id'] ?? 0);
        return $pid > 0 && isset($this->repo->personenMitSeite()[$pid]) ? Links::person($s) : Links::stein($s);
    }

    /**
     * Suchbegriff → BOOLEAN-MODE-Ausdruck (+wort* je Wort), kurze Wörter für LIKE, Wörter für Ausschnitte.
     * Umlaute: zusätzlich die Umschrift (ü ↔ ue) als Alternative.
     * @return array{0: string, 1: string[], 2: string[]}
     */
    public static function begriffe(string $q): array
    {
        $q = trim(preg_replace('/[^\p{L}\p{N}\s\-\']/u', ' ', $q) ?? '');
        $woerter = array_values(array_filter(preg_split('/[\s\-]+/u', $q) ?: [], fn($w) => $w !== ''));
        $teile = [];
        $kurz  = [];
        foreach (array_slice($woerter, 0, 8) as $wort) {
            $wort = str_replace("'", '', $wort);
            if (mb_strlen($wort) < self::MIN_WORTLAENGE) {
                $kurz[] = $wort;
                continue;
            }
            $varianten = array_unique([$wort, Format::umschrift($wort), self::rueckUmschrift($wort)]);
            $teile[] = count($varianten) > 1
                ? '+(' . implode(' ', array_map(fn($v) => $v . '*', $varianten)) . ')'
                : '+' . $wort . '*';
        }
        return [implode(' ', $teile), $kurz, $woerter];
    }

    /** ue → ü usw. (für Eingaben ohne Umlaute) */
    private static function rueckUmschrift(string $wort): string
    {
        return str_ireplace(['ae', 'oe', 'ue'], ['ä', 'ö', 'ü'], $wort);
    }

    /**
     * Kurzer Textausschnitt um die erste Fundstelle, Suchwörter mit <mark> (HTML, bereits maskiert).
     * Gibt null zurück, wenn keines der Wörter im Text vorkommt.
     */
    public static function ausschnitt(string $text, array $woerter): ?string
    {
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $muster = [];
        foreach ($woerter as $w) {
            if (mb_strlen($w) < 2) {
                continue;
            }
            foreach (array_unique([$w, Format::umschrift($w), self::rueckUmschrift($w)]) as $v) {
                $muster[] = preg_quote($v, '/');
            }
        }
        if ($muster === []) {
            return null;
        }
        $regex = '/(?<![\p{L}\p{N}])(' . implode('|', $muster) . ')[\p{L}\p{N}]*/iu';
        if (!preg_match($regex, $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $posByte = $m[0][1];
        $pos     = mb_strlen(substr($text, 0, $posByte));
        $start   = max(0, $pos - (int) (self::AUSSCHNITT * 0.4));
        $teil    = mb_substr($text, $start, self::AUSSCHNITT);
        // an Wortgrenzen beginnen und enden
        if ($start > 0 && ($leer = mb_strpos($teil, ' ')) !== false && $leer < 25) {
            $teil = mb_substr($teil, $leer + 1);
        }
        if ($start + self::AUSSCHNITT < mb_strlen($text) && ($leer = mb_strrpos($teil, ' ')) !== false && $leer > self::AUSSCHNITT - 30) {
            $teil = mb_substr($teil, 0, $leer);
        }
        $html = htmlspecialchars($teil, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = preg_replace($regex, '<mark>$0</mark>', $html) ?? $html;
        return ($start > 0 ? '… ' : '') . $html . ($start + self::AUSSCHNITT < mb_strlen($text) ? ' …' : '');
    }
}
