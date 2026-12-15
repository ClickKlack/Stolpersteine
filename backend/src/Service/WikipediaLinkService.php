<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Prüft Wikilinks und Lemmata gegen die deutschsprachige Wikipedia:
 * Artikel vorhanden, Weiterleitung, Begriffsklärung, Abschnitt (Anker) vorhanden.
 * Dazu die Syntax der Freitextfelder (Wikitext::syntaxProbleme) und der Hinweis,
 * wenn ein Link eine Straße betrifft, die der Wikipedia-Export ohnehin verlinkt.
 *
 * Ergebnis je Link: status ok | weiterleitung | bkl | anker_fehlt | fehlt | ungueltig | fehler
 */
final class WikipediaLinkService
{
    private const API = 'https://de.wikipedia.org/w/api.php';
    private const USER_AGENT = 'Stolpersteine-Verwaltung/1.0 (https://github.com/stolpersteine)';
    /** Höchstens so viele Seiten für Ankerprüfungen laden (Listen sind groß) */
    private const MAX_ANKERSEITEN = 25;

    private PDO $pdo;
    /** @var array<string, string>|null Lemma → Straßenname (Straßen mit Lemma) */
    private ?array $strassenLemma = null;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /**
     * Prüft ein Freitextfeld (Syntax und Links).
     *
     * @return array{syntax: list<array>, links: list<array>}
     */
    public function pruefeText(string $text): array
    {
        $links    = Wikitext::links($text);
        $ergebnis = $this->pruefeZiele(array_column($links, 'ziel'));
        $aus      = [];
        foreach ($links as $l) {
            $aus[] = $this->mitStrassenhinweis(['text' => $l['text']] + $ergebnis[$l['ziel']], $l['text']);
        }
        Logger::get()->debug('Wikitext geprüft', ['links' => count($links)]);
        return ['syntax' => Wikitext::syntaxProbleme($text), 'links' => $aus];
    }

    /**
     * Prüft ein Lemma-Feld (z. B. strassen.wikipedia_name).
     *
     * @return array{syntax: list<array>, links: list<array>}
     */
    public function pruefeLemma(string $lemma): array
    {
        $lemma  = trim($lemma);
        $syntax = Wikitext::lemmaProbleme($lemma);
        if ($lemma === '' || $syntax !== []) {
            return ['syntax' => $syntax, 'links' => []];
        }
        $erg = $this->pruefeZiele([$lemma]);
        return ['syntax' => [], 'links' => [['text' => $lemma] + $erg[$lemma]]];
    }

    /**
     * Prüft Linkziele (Seite, optional „#Abschnitt“) gesammelt gegen die Wikipedia-API.
     *
     * @param list<string> $ziele
     * @return array<string, array{ziel: string, status: string, lemma: ?string, meldung: string}>
     */
    public function pruefeZiele(array $ziele): array
    {
        $ziele    = array_values(array_unique(array_filter(array_map('trim', $ziele), fn($z) => $z !== '')));
        $ergebnis = [];
        $seiten   = [];
        foreach ($ziele as $ziel) {
            if (($ns = Wikitext::namensraum($ziel)) !== null) {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'ungueltig', null, 'Namensraum „' . $ns . ':“ gehört nicht in die Ortsangabe.');
                continue;
            }
            [$seite] = $this->zerlege($ziel);
            if ($seite === '') {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'ungueltig', null, 'Link ohne Artikel, nur ein Abschnitt.');
                continue;
            }
            $seiten[$seite] = true;
        }

        $info = $this->seitenInfo(array_keys($seiten));

        // Anker sammeln, je Zielseite einmal laden
        $ankerSeiten = [];
        foreach ($ziele as $ziel) {
            if (isset($ergebnis[$ziel])) {
                continue;
            }
            [$seite, $anker] = $this->zerlege($ziel);
            $i = $info[$seite] ?? null;
            if ($anker !== '' && $i !== null && $i['status'] === 'vorhanden') {
                $ankerSeiten[$i['titel']] = true;
            }
        }
        $ids = $this->ankerVon(array_slice(array_keys($ankerSeiten), 0, self::MAX_ANKERSEITEN));

        foreach ($ziele as $ziel) {
            if (isset($ergebnis[$ziel])) {
                continue;
            }
            [$seite, $anker] = $this->zerlege($ziel);
            $i = $info[$seite] ?? null;
            if ($i === null) {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'fehler', null, 'Wikipedia war nicht erreichbar.');
            } elseif ($i['status'] === 'ungueltig') {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'ungueltig', null, 'Ungültiger Artikelname.');
            } elseif ($i['status'] === 'fehlt') {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'fehlt', null, 'Artikel „' . $seite . '“ gibt es nicht (Rotlink).');
            } elseif ($i['bkl']) {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'bkl', $i['titel'], 'Begriffsklärungsseite – bitte den gemeinten Artikel verlinken.');
            } elseif ($anker !== '' && isset($ids[$i['titel']]) && !isset($ids[$i['titel']][$this->normAnker($anker)])) {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'anker_fehlt', $i['titel'], 'Abschnitt „' . $anker . '“ gibt es in „' . $i['titel'] . '“ nicht.');
            } elseif ($i['weiterleitung']) {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'weiterleitung', $i['titel'], 'Weiterleitung auf „' . $i['titel'] . ($i['fragment'] !== '' ? '#' . $i['fragment'] : '') . '“.');
            } else {
                $ergebnis[$ziel] = $this->ergebnis($ziel, 'ok', $i['titel'], $anker !== '' && !isset($ids[$i['titel']])
                    ? 'Artikel vorhanden (Abschnitt nicht geprüft).'
                    : 'Artikel vorhanden.');
            }
        }

        Logger::get()->info('Wikipedia-Links geprüft', [
            'ziele'   => count($ziele),
            'probleme' => count(array_filter($ergebnis, fn($e) => !in_array($e['status'], ['ok', 'weiterleitung'], true))),
        ]);
        return $ergebnis;
    }

    /**
     * Prüft alle Felder im Bestand: Freitexte (Syntax + Links) und Lemmata.
     * Gibt nur Einträge mit Befund zurück.
     *
     * @return array{eintraege: list<array>, geprueft: array<string, int>}
     */
    public function pruefeBestand(): array
    {
        $texte = [];   // [typ, id, bezeichnung, feld, text]
        foreach ($this->pdo->query(
            "SELECT v.id, CONCAT_WS(' ', str.name, v.hausnummer_aktuell) AS bez, v.beschreibung, v.bemerkung_historisch
             FROM verlegeorte v
             LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             LEFT JOIN strassen str ON str.id = al.strasse_id
             WHERE COALESCE(v.beschreibung, '') <> '' OR COALESCE(v.bemerkung_historisch, '') <> ''"
        ) as $r) {
            foreach (['beschreibung' => 'Beschreibung', 'bemerkung_historisch' => 'Historische Bemerkung'] as $feld => $name) {
                if (trim((string) $r[$feld]) !== '') {
                    $texte[] = ['verlegeort', (int) $r['id'], $r['bez'], $name, $r[$feld]];
                }
            }
        }
        foreach ($this->pdo->query(
            "SELECT s.id, CONCAT_WS(' ', p.vorname, p.nachname) AS bez, s.hinweis
             FROM stolpersteine s JOIN personen p ON p.id = s.person_id
             WHERE COALESCE(s.hinweis, '') <> ''"
        ) as $r) {
            $texte[] = ['stein', (int) $r['id'], $r['bez'], 'Hinweis', $r['hinweis']];
        }

        $lemmata = []; // [typ, id, bezeichnung, feld, lemma]
        foreach ($this->pdo->query("SELECT id, name, wikipedia_name FROM strassen WHERE COALESCE(wikipedia_name, '') <> ''") as $r) {
            $lemmata[] = ['strasse', (int) $r['id'], $r['name'], 'Wikipedia-Artikel', $r['wikipedia_name']];
        }
        foreach ($this->pdo->query("SELECT id, CONCAT_WS(' ', vorname, nachname) AS bez, wikipedia_name FROM personen WHERE COALESCE(wikipedia_name, '') <> ''") as $r) {
            $lemmata[] = ['person', (int) $r['id'], $r['bez'], 'Wikipedia-Artikel', $r['wikipedia_name']];
        }
        foreach ($this->pdo->query("SELECT id, name, wikipedia_stadtteil, wikipedia_stolpersteine FROM stadtteile") as $r) {
            foreach (['wikipedia_stadtteil' => 'Wikipedia-Artikel', 'wikipedia_stolpersteine' => 'Stolpersteinliste'] as $feld => $name) {
                if (trim((string) $r[$feld]) !== '') {
                    $lemmata[] = ['stadtteil', (int) $r['id'], $r['name'], $name, $r[$feld]];
                }
            }
        }

        // Alle Linkziele auf einmal prüfen
        $ziele = [];
        foreach ($texte as $t) {
            foreach (Wikitext::links($t[4]) as $l) {
                $ziele[] = $l['ziel'];
            }
        }
        foreach ($lemmata as $l) {
            if (Wikitext::lemmaProbleme($l[4]) === []) {
                $ziele[] = trim($l[4]);
            }
        }
        $erg = $this->pruefeZiele($ziele);

        $eintraege = [];
        foreach ($texte as [$typ, $id, $bez, $feld, $text]) {
            $befunde = array_map(fn($p) => ['art' => 'syntax', 'status' => 'syntax', 'meldung' => $p['meldung']], Wikitext::syntaxProbleme($text));
            foreach (Wikitext::links($text) as $l) {
                $e = $this->mitStrassenhinweis(['text' => $l['text']] + $erg[$l['ziel']], $l['text']);
                if ($e['status'] !== 'ok' || !empty($e['automatisch'])) {
                    $befunde[] = ['art' => 'link'] + $e;
                }
            }
            if ($befunde !== []) {
                $eintraege[] = compact('typ', 'id', 'bez', 'feld', 'text', 'befunde');
            }
        }
        foreach ($lemmata as [$typ, $id, $bez, $feld, $lemma]) {
            $befunde = array_map(fn($p) => ['art' => 'syntax', 'status' => 'syntax', 'meldung' => $p['meldung']], Wikitext::lemmaProbleme($lemma));
            if ($befunde === [] && ($e = $erg[trim($lemma)] ?? null) && $e['status'] !== 'ok') {
                $befunde[] = ['art' => 'link', 'text' => $lemma] + $e;
            }
            if ($befunde !== []) {
                $eintraege[] = ['typ' => $typ, 'id' => $id, 'bez' => $bez, 'feld' => $feld, 'text' => $lemma, 'befunde' => $befunde];
            }
        }

        $geprueft = ['texte' => count($texte), 'lemmata' => count($lemmata), 'links' => count(array_unique($ziele))];
        Logger::get()->info('Wikipedia-Bestandsprüfung', $geprueft + ['befunde' => count($eintraege)]);
        return ['eintraege' => $eintraege, 'geprueft' => $geprueft];
    }

    // ── intern ────────────────────────────────────────────────────────────────

    /** Hinweis, wenn der Link eine Straße betrifft, die der Export ohnehin verlinkt */
    private function mitStrassenhinweis(array $e, string $anzeige): array
    {
        if ($this->strassenLemma === null) {
            $this->strassenLemma = [];
            foreach ($this->pdo->query("SELECT name, wikipedia_name FROM strassen WHERE COALESCE(wikipedia_name, '') <> ''") as $r) {
                $this->strassenLemma[$this->normTitel($r['wikipedia_name'])] = $r['name'];
            }
        }
        [$seite] = $this->zerlege($e['ziel']);
        $name = $this->strassenLemma[$this->normTitel($seite)] ?? null;
        if ($name !== null && $name === $anzeige && in_array($e['status'], ['ok', 'weiterleitung'], true)) {
            $e['automatisch'] = true;
            $e['meldung']     = 'Straße „' . $name . '“ verlinkt der Wikipedia-Export ohnehin – der Link kann entfallen.';
        }
        return $e;
    }

    private function ergebnis(string $ziel, string $status, ?string $lemma, string $meldung): array
    {
        return ['ziel' => $ziel, 'status' => $status, 'lemma' => $lemma, 'meldung' => $meldung];
    }

    /** @return array{0: string, 1: string} [Seite, Abschnitt] */
    private function zerlege(string $ziel): array
    {
        [$seite, $anker] = array_pad(explode('#', ltrim(trim($ziel), ':'), 2), 2, '');
        return [trim($seite), trim($anker)];
    }

    private function normTitel(string $t): string
    {
        $t = trim(preg_replace('/[\s_]+/u', ' ', $t) ?? $t);
        return mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
    }

    private function normAnker(string $a): string
    {
        $a = html_entity_decode($a, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s_\x{00A0}]+/u', ' ', $a) ?? $a);
    }

    /**
     * Seiteninformationen je angefragtem Titel (Weiterleitungen aufgelöst).
     * Fehlt ein Titel im Ergebnis, war die API nicht erreichbar.
     *
     * @return array<string, array{status: string, titel: string, weiterleitung: bool, fragment: string, bkl: bool}>
     */
    private function seitenInfo(array $titel): array
    {
        $aus = [];
        foreach (array_chunk($titel, 50) as $teil) {
            $data = $this->api([
                'action' => 'query', 'titles' => implode('|', $teil), 'redirects' => 1,
                'prop' => 'pageprops', 'ppprop' => 'disambiguation', 'formatversion' => 2,
            ]);
            if ($data === null) {
                continue;
            }
            $q = $data['query'] ?? [];
            $norm = [];
            foreach ($q['normalized'] ?? [] as $n) {
                $norm[$n['from']] = $n['to'];
            }
            $weiter = [];
            foreach ($q['redirects'] ?? [] as $r) {
                $weiter[$r['from']] = ['to' => $r['to'], 'fragment' => $r['tofragment'] ?? ''];
            }
            $seiten = [];
            foreach ($q['pages'] ?? [] as $p) {
                $seiten[$p['title']] = $p;
            }
            foreach ($q['interwiki'] ?? [] as $iw) {
                $aus[$iw['title']] = ['status' => 'vorhanden', 'titel' => $iw['title'], 'weiterleitung' => false, 'fragment' => '', 'bkl' => false];
            }
            foreach ($teil as $t) {
                if (isset($aus[$t])) {
                    continue;
                }
                $n = $norm[$t] ?? $t;
                $w = $weiter[$n] ?? null;
                $z = $w['to'] ?? $n;
                $p = $seiten[$z] ?? $seiten[$n] ?? null;
                if ($p === null || !empty($p['invalid'])) {
                    $aus[$t] = ['status' => 'ungueltig', 'titel' => $t, 'weiterleitung' => false, 'fragment' => '', 'bkl' => false];
                } elseif (!empty($p['missing'])) {
                    $aus[$t] = ['status' => 'fehlt', 'titel' => $t, 'weiterleitung' => false, 'fragment' => '', 'bkl' => false];
                } else {
                    $aus[$t] = [
                        'status'        => 'vorhanden',
                        'titel'         => $p['title'],
                        'weiterleitung' => $w !== null,
                        'fragment'      => $w['fragment'] ?? '',
                        'bkl'           => isset($p['pageprops']['disambiguation']),
                    ];
                }
            }
        }
        return $aus;
    }

    /**
     * Sprungziele (HTML-IDs: Überschriften, {{Anker}}, Tabellenzeilen) je Seite.
     *
     * @return array<string, array<string, true>> Titel → normalisierte Anker
     */
    private function ankerVon(array $titel): array
    {
        $aus = [];
        foreach ($titel as $t) {
            $data = $this->api(['action' => 'parse', 'page' => $t, 'prop' => 'text', 'formatversion' => 2], 60);
            $html = $data['parse']['text'] ?? null;
            if (!is_string($html)) {
                continue;
            }
            preg_match_all('/\sid="([^"]+)"/', $html, $m);
            $ids = [];
            foreach ($m[1] as $id) {
                $ids[$this->normAnker($id)] = true;
            }
            $aus[$t] = $ids;
        }
        return $aus;
    }

    private function api(array $parameter, int $timeout = 20): ?array
    {
        $ch = curl_init(self::API . '?' . http_build_query($parameter + ['format' => 'json']));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => ['User-Agent: ' . self::USER_AGENT, 'Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false || $http !== 200) {
            Logger::get()->warning('Wikipedia-API nicht erreichbar', ['http' => $http, 'aktion' => $parameter['action'] ?? '']);
            return null;
        }
        $data = json_decode((string) $body, true);
        return is_array($data) ? $data : null;
    }
}
