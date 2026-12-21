<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Logger;

/**
 * Lesender Zugriff auf Wikidata: SPARQL-Abfragen und wbgetentities in Blöcken zu 50 IDs.
 *
 * Objekte werden auf eine kompakte Form gebracht (Labels, Beschreibungen, dewiki-Sitelink,
 * Aussagen mit Wert und Qualifikatoren), damit der Stand als JSON zwischengespeichert werden kann.
 * Blöcke werden nacheinander ohne feste Pause abgerufen (Wikimedia-Etikette: seriell statt parallel);
 * bei Last bremst maxlag bzw. 429/503 mit Retry-After. Tests überschreiben httpGet() bzw. warten().
 */
class WikidataClient
{
    public const API    = 'https://www.wikidata.org/w/api.php';
    public const SPARQL = 'https://query.wikidata.org/sparql';

    private const BLOCK       = 50;
    private const VERSUCHE    = 4;
    /** Versuche bei Verbindungsfehlern (Status 0: Zeitüberschreitung, DNS, TLS …) */
    private const VERSUCHE_VERBINDUNG = 2;
    private const SPRACHEN    = 'de|en|fr';

    /**
     * QIDs aus einer SPARQL-Abfrage (erste Variable, deren Werte Wikidata-Entitäten sind).
     *
     * @return list<string>
     */
    public function sparqlQids(string $abfrage): array
    {
        $url  = self::SPARQL . '?' . http_build_query(['query' => $abfrage, 'format' => 'json']);
        $body = $this->abrufen($url, ['Accept: application/sparql-results+json'], 90);
        $daten = json_decode($body, true);
        if (!is_array($daten) || !isset($daten['results']['bindings'])) {
            throw new \RuntimeException('SPARQL-Antwort ist kein gültiges JSON.');
        }
        $qids = [];
        foreach ($daten['results']['bindings'] as $zeile) {
            foreach ($zeile as $wert) {
                if (($wert['type'] ?? '') === 'uri'
                    && preg_match('~^https?://www\.wikidata\.org/entity/(Q\d+)$~', (string) $wert['value'], $m)) {
                    $qids[$m[1]] = true;
                    break;
                }
            }
        }
        Logger::get()->debug('Wikidata: SPARQL abgefragt', ['treffer' => count($qids)]);
        return array_keys($qids);
    }

    /**
     * Neueste Objekte über die Wikidata-Suche (CirrusSearch), absteigend nach Anlagezeit; nur seit $seit geänderte.
     * Der Suchindex ist praktisch aktuell – im Gegensatz zum SPARQL-Dienst, der zeitweise Stunden zurückliegt.
     *
     * @param  string $suche z. B. „haswbstatement:P31=Q26703203 nearcoord:15km,52.13,11.63“
     * @param  int    $seit  Unix-Zeit: ältere Objekte werden nicht mehr gelesen
     * @return list<string>
     */
    public function neuesteObjekte(string $suche, int $seit, int $maxSeiten = 5): array
    {
        $qids   = [];
        $offset = 0;
        for ($seite = 1; $seite <= $maxSeiten; $seite++) {
            $url = self::API . '?' . http_build_query([
                'action'   => 'query',
                'list'     => 'search',
                'srsearch' => $suche,
                'srsort'   => 'create_timestamp_desc',
                'srprop'   => 'timestamp',
                'srlimit'  => 100,
                'sroffset' => $offset,
                'maxlag'   => 5,
                'format'   => 'json',
            ]);
            $daten = json_decode($this->abrufen($url), true);
            if (!is_array($daten) || !isset($daten['query']['search'])) {
                $fehler = is_array($daten) ? ($daten['error']['info'] ?? 'unbekannt') : 'kein JSON';
                throw new \RuntimeException('Wikidata-Suche fehlgeschlagen: ' . $fehler);
            }
            // Sortiert nach Anlagezeit; „timestamp“ ist die letzte Änderung (≥ Anlage). Was seit $seit angelegt
            // wurde, ist also auch seitdem geändert – ältere, unveränderte Objekte fallen weg. Ein Treffer
            // mit Änderung vor $seit wurde vor $seit angelegt, alle folgenden ebenso: dann nicht weiterblättern.
            $fertig = false;
            foreach ($daten['query']['search'] as $t) {
                $zeit = strtotime((string) ($t['timestamp'] ?? ''));
                if ($zeit !== false && $zeit < $seit) {
                    $fertig = true;
                }
                if (preg_match('/^Q\d+$/', (string) ($t['title'] ?? '')) && $zeit !== false && $zeit >= $seit) {
                    $qids[] = (string) $t['title'];
                }
            }
            $offset = $daten['continue']['sroffset'] ?? null;
            if ($fertig || $offset === null || $daten['query']['search'] === []) {
                break;
            }
        }
        Logger::get()->debug('Wikidata: Suche nach neuen Objekten', ['treffer' => count($qids), 'seiten' => $seite]);
        return $qids;
    }

    /**
     * Lädt Objekte. Weitergeleitete IDs stehen in „redirects“ (von → nach), das Objekt unter dem Ziel;
     * gelöschte bzw. unbekannte IDs in „fehlend“.
     *
     * @param  list<string> $ids
     * @return array{entities: array<string, array>, redirects: array<string,string>, fehlend: list<string>}
     */
    public function entities(array $ids, string $props = 'labels|descriptions|claims|sitelinks'): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn($id) => preg_match('/^Q\d+$/', (string) $id))));
        $aus = ['entities' => [], 'redirects' => [], 'fehlend' => []];

        $bloecke = array_chunk($ids, self::BLOCK);
        for ($nr = 0; $nr < count($bloecke); $nr++) {
            $block = $bloecke[$nr];
            if ($block === []) {
                continue;
            }
            $url = self::API . '?' . http_build_query([
                'action'    => 'wbgetentities',
                'ids'       => implode('|', $block),
                'props'     => $props === 'labels|descriptions|claims|sitelinks' ? 'labels|descriptions|aliases|claims|sitelinks' : $props,
                'languages' => self::SPRACHEN,
                'sitefilter' => 'dewiki',
                'redirects' => 'yes',
                'maxlag'    => 5,
                'format'    => 'json',
            ]);
            $daten = json_decode($this->abrufen($url), true);
            // Eine unbekannte/gelöschte ID lässt den ganzen Block scheitern: merken, ohne sie wiederholen
            if (is_array($daten) && ($daten['error']['code'] ?? '') === 'no-such-entity' && isset($daten['error']['id'])) {
                $fehlt = (string) $daten['error']['id'];
                $aus['fehlend'][] = $fehlt;
                $bloecke[$nr] = array_values(array_diff($block, [$fehlt]));
                $nr--;
                continue;
            }
            if (!is_array($daten) || !isset($daten['entities'])) {
                $fehler = is_array($daten) ? ($daten['error']['info'] ?? 'unbekannt') : 'kein JSON';
                throw new \RuntimeException('wbgetentities fehlgeschlagen: ' . $fehler);
            }
            foreach ($daten['entities'] as $schluessel => $e) {
                if (isset($e['missing'])) {
                    $aus['fehlend'][] = (string) ($e['id'] ?? $schluessel);
                    continue;
                }
                $id = (string) $e['id'];
                if (isset($e['redirects']['from'], $e['redirects']['to'])) {
                    $aus['redirects'][(string) $e['redirects']['from']] = (string) $e['redirects']['to'];
                } elseif ($schluessel !== $id) {
                    $aus['redirects'][(string) $schluessel] = $id;
                }
                $aus['entities'][$id] = self::kompakt($e);
            }
        }
        Logger::get()->debug('Wikidata: Objekte geladen', [
            'angefragt' => count($ids),
            'geladen'   => count($aus['entities']),
            'redirects' => count($aus['redirects']),
            'fehlend'   => count($aus['fehlend']),
        ]);
        return $aus;
    }

    /**
     * Kompakte Form eines Objekts aus wbgetentities.
     * Aussagen mit Rang „deprecated“ fallen weg; „somevalue“/„novalue“ ebenfalls.
     */
    public static function kompakt(array $e): array
    {
        $aussagen = [];
        foreach ($e['claims'] ?? [] as $p => $liste) {
            foreach ($liste as $c) {
                if (($c['rank'] ?? 'normal') === 'deprecated') {
                    continue;
                }
                $wert = self::snakWert($c['mainsnak'] ?? []);
                if ($wert === null) {
                    continue;
                }
                $quals = [];
                foreach ($c['qualifiers'] ?? [] as $qp => $qsnaks) {
                    foreach ($qsnaks as $qs) {
                        $qw = self::snakWert($qs);
                        if ($qw !== null) {
                            $quals[$qp][] = $qw;
                        }
                    }
                }
                $aussage = $wert;
                if ($quals !== []) {
                    $aussage['q'] = $quals;
                }
                $aussagen[$p][] = $aussage;
            }
        }
        $texte = fn(array $l) => array_map(fn($x) => (string) $x['value'], $l);
        return [
            'id'            => (string) $e['id'],
            'labels'        => $texte($e['labels'] ?? []),
            'beschreibungen' => $texte($e['descriptions'] ?? []),
            'aliase'        => array_map($texte, $e['aliases'] ?? []),
            'dewiki'        => isset($e['sitelinks']['dewiki']['title']) ? (string) $e['sitelinks']['dewiki']['title'] : null,
            'aussagen'      => $aussagen,
        ];
    }

    /**
     * Wert eines Snaks: ['t' => Typ, 'v' => vergleichbarer Wert, …].
     * Typen: item, text (string/url/commons/external-id), mono (Text + Sprache), coord, time.
     */
    public static function snakWert(array $snak): ?array
    {
        if (($snak['snaktype'] ?? '') !== 'value' || !isset($snak['datavalue'])) {
            return null;
        }
        $dv = $snak['datavalue'];
        $v  = $dv['value'];
        return match ($dv['type'] ?? '') {
            'wikibase-entityid' => ['t' => 'item', 'v' => (string) ($v['id'] ?? ('Q' . ($v['numeric-id'] ?? '')))],
            'string'            => ['t' => 'text', 'v' => (string) $v],
            'monolingualtext'   => ['t' => 'mono', 'v' => (string) $v['text'], 'l' => (string) $v['language']],
            'globecoordinate'   => ['t' => 'coord', 'lat' => (float) $v['latitude'], 'lon' => (float) $v['longitude']],
            'time'              => ['t' => 'time', 'v' => (string) $v['time'], 'p' => (int) $v['precision']],
            default             => null,
        };
    }

    /** GET mit Wiederholung bei 429/503 (Retry-After bzw. steigende Wartezeit) */
    private function abrufen(string $url, array $header = [], int $timeout = 30): string
    {
        for ($versuch = 1; ; $versuch++) {
            $antwort = $this->httpGet($url, $header, $timeout);
            ['status' => $status, 'body' => $body, 'retry_after' => $retryAfter] = $antwort;
            if ($status === 200) {
                // maxlag: Wikidata antwortet mit 200 und Fehler „maxlag“
                if (str_contains($body, '"code":"maxlag"') && $versuch < self::VERSUCHE) {
                    Logger::get()->warning('Wikidata: maxlag, neuer Versuch', ['versuch' => $versuch]);
                    $this->warten(5 * $versuch);
                    continue;
                }
                return $body;
            }
            if (in_array($status, [429, 503], true) && $versuch < self::VERSUCHE) {
                $sek = $retryAfter > 0 ? min($retryAfter, 60) : 5 * $versuch;
                Logger::get()->warning('Wikidata: gedrosselt, neuer Versuch', ['status' => $status, 'warten_s' => $sek, 'versuch' => $versuch]);
                $this->warten($sek);
                continue;
            }
            if ($status === 0 && $versuch < self::VERSUCHE_VERBINDUNG) {
                Logger::get()->warning('Wikidata: keine Verbindung, neuer Versuch', [
                    'fehler' => $antwort['fehler'] ?? '', 'versuch' => $versuch, 'url' => mb_substr($url, 0, 200),
                ]);
                $this->warten(5);
                continue;
            }
            Logger::get()->error('Wikidata: Abruf fehlgeschlagen', [
                'status' => $status, 'fehler' => $antwort['fehler'] ?? '', 'versuch' => $versuch, 'url' => mb_substr($url, 0, 200),
            ]);
            throw new \RuntimeException('Wikidata nicht erreichbar (HTTP ' . $status . ').');
        }
    }

    /**
     * @return array{status: int, body: string, retry_after: int, fehler?: string}
     */
    protected function httpGet(string $url, array $header, int $timeout): array
    {
        $retryAfter = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => HttpClient::userAgent(),
            CURLOPT_HTTPHEADER     => $header,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING       => '',   // gzip/deflate annehmen: wbgetentities-Antworten schrumpfen auf ~1/8
            CURLOPT_HEADERFUNCTION => function ($ch, string $zeile) use (&$retryAfter): int {
                if (preg_match('/^Retry-After:\s*(\d+)/i', $zeile, $m)) {
                    $retryAfter = (int) $m[1];
                }
                return strlen($zeile);
            },
        ]);
        $body   = curl_exec($ch);
        $errno  = curl_errno($ch);
        $status = $errno === 0 ? (int) curl_getinfo($ch, CURLINFO_HTTP_CODE) : 0;
        return [
            'status'      => $status,
            'body'        => is_string($body) ? $body : '',
            'retry_after' => $retryAfter,
            'fehler'      => $errno === 0 ? '' : 'curl ' . $errno . ': ' . curl_error($ch),
        ];
    }

    protected function warten(int $sekunden): void
    {
        sleep($sekunden);
    }
}
