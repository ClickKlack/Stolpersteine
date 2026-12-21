<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\TemplateRepository;
use Stolpersteine\Website\Konfig;

/**
 * Wikidata-Abgleich in alle Richtungen (Export → Wikidata):
 *
 *  - Stein mit QID: Feldvergleich nach den Templates „wikidata_felder“ / „wikidata_felder_schwelle“.
 *    Je Feld legt das Template fest, wer führt (db / pruefen / anlage) und wie verglichen wird.
 *    Unterschiede ergeben QuickStatements (→ Wikidata) oder eine Übernahme in die DB.
 *  - Stein ohne QID: Kandidatensuche unter den nicht verknüpften Objekten der Stadt (OSM-Knoten,
 *    Personen-QID, Name, Inschrift, Nähe). Nur ohne Kandidat wird ein CREATE-Block angeboten.
 *  - Objekt nur in Wikidata: Zuordnungsvorschläge oder akzeptieren.
 *
 * Akzeptierte Unterschiede (Tabelle wikidata_akzeptiert) gelten nur, solange beide Werte gleich bleiben.
 * Geschrieben wird hier nichts – nur gelesen (Wikidata über den WikidataClient, Stand zwischengespeichert).
 */
class WikidataAbgleichService
{
    /** Ziele einer Übernahme Wikidata → DB (Template-Feld „uebernahme“) */
    public const UEBERNAHME = [
        'STEIN.WIKIMEDIA_COMMONS',
        'STEIN.OSM_ID',
        'STEIN.VERLEGEDATUM',
        'STEIN.INSCHRIFT',
        'PERSON.WIKIDATA_ID',
    ];
    public const TYPEN      = ['label', 'beschreibung', 'alias', 'item', 'monotext', 'string', 'url', 'commons', 'koordinate'];
    public const QUAL_TYPEN = ['item', 'string', 'datum'];
    public const FUEHREND   = ['db', 'pruefen', 'anlage'];
    public const MODI       = ['ersetzen', 'enthaelt', 'menge', 'entfernen'];   // entfernen: Eigenschaft soll nicht am Objekt stehen
    public const MENGEN     = ['listen'];
    public const VERGLEICHE = ['', 'inschrift', 'adresse'];
    /** Typen ohne Eigenschaft: Feld = Buchstabe + Sprache (Lde, Dde, Ade) */
    public const TEXT_TYPEN = ['label', 'beschreibung', 'alias'];

    /** Felder mit Status, die als Unterschied zählen */
    private const UNTERSCHIED = ['fehlt', 'abweichend', 'nur_wd'];

    private const KANDIDAT_NAEHE_M = 30.0;

    /** Labels der Verweise (Straßen, Klassen …) werden so lange aus dem letzten Stand übernommen */
    private const LABELS_MAX_ALTER_TAGE = 30;

    /** Wikidata-Suche nach neuen Objekten: mindestens so weit zurück (der SPARQL-Dienst hängt zeitweise Stunden hinterher) */
    private const SUCHE_TAGE = 14;
    /** Vorgaben, falls das SPARQL-Template keine Klassen (VALUES ?klasse) bzw. keinen Radius nennt */
    private const KLASSEN_VORGABE = ['Q26703203', 'Q43638585'];
    private const RADIUS_VORGABE_KM = 15;

    private PDO $pdo;
    private ExportService $export;
    private WikidataClient $client;
    private string $cacheDatei;

    public function __construct(?ExportService $export = null, ?WikidataClient $client = null, ?string $cacheDatei = null)
    {
        $this->pdo        = Database::connection();
        $this->export     = $export ?? new ExportService();
        $this->client     = $client ?? new WikidataClient();
        $this->cacheDatei = $cacheDatei ?? Konfig::cacheDir() . '/wikidata/stand.json';
    }

    // =========================================================================
    // Templates
    // =========================================================================

    /**
     * Feldliste eines Typs (stein / schwelle) aus dem aktiven Template, geprüft und mit Vorgaben ergänzt.
     * Fehlt das Schwellen-Template, gibt es für Schwellen keine Felder (null).
     */
    public function felder(string $typ): ?array
    {
        $name = $typ === 'schwelle' ? 'wikidata_felder_schwelle' : 'wikidata_felder';
        $tpl  = (new TemplateRepository())->findAktiv('wikidata', $name);
        if ($tpl === null) {
            if ($typ === 'schwelle') {
                return null;
            }
            throw new \RuntimeException('Kein aktives Wikidata-Template „wikidata_felder“ gefunden.');
        }
        $liste = json_decode((string) $tpl['inhalt'], true);
        $fehler = self::pruefeFelder($liste);
        if ($fehler !== []) {
            throw new \RuntimeException('Template „' . $name . '“: ' . implode(' ', $fehler));
        }
        return array_map([self::class, 'feldVorgaben'], $liste);
    }

    /**
     * Prüft eine Feldliste (auch beim Speichern im Template-Editor).
     *
     * @return list<string> Fehlermeldungen, leer = in Ordnung
     */
    public static function pruefeFelder(mixed $liste): array
    {
        if (!is_array($liste) || !array_is_list($liste)) {
            return ['Inhalt muss eine JSON-Liste von Feldern sein.'];
        }
        $fehler = [];
        $schluessel = [];
        foreach ($liste as $i => $f) {
            $nr = 'Feld ' . ($i + 1);
            if (!is_array($f)) {
                $fehler[] = "$nr ist kein Objekt.";
                continue;
            }
            $feld = (string) ($f['feld'] ?? '');
            $s    = (string) ($f['schluessel'] ?? $feld);
            $nr  .= $s !== '' ? " ($s)" : '';
            if (!preg_match('/^(P\d+|[LDA][a-z]{2,3})$/', $feld)) {
                $fehler[] = "$nr: „feld“ muss eine Eigenschaft (P123) oder Lde/Dde/Ade … sein.";
            }
            if ($s === '' || isset($schluessel[$s])) {
                $fehler[] = "$nr: „schluessel“ fehlt oder ist doppelt.";
            }
            $schluessel[$s] = true;
            $typ = (string) ($f['typ'] ?? '');
            if (!in_array($typ, self::TYPEN, true)) {
                $fehler[] = "$nr: unbekannter Typ „{$typ}“.";
            }
            if (($typ === 'label' && $feld[0] !== 'L') || ($typ === 'beschreibung' && $feld[0] !== 'D') || ($typ === 'alias' && $feld[0] !== 'A')
                || (!in_array($typ, self::TEXT_TYPEN, true) && $feld[0] !== 'P')) {
                $fehler[] = "$nr: Typ „{$typ}“ passt nicht zu „{$feld}“.";
            }
            if ($typ === 'monotext' && !preg_match('/^[a-z]{2,3}$/', (string) ($f['sprache'] ?? ''))) {
                $fehler[] = "$nr: einsprachiger Text braucht „sprache“ (z. B. de).";
            }
            if (!in_array($f['fuehrend'] ?? 'db', self::FUEHREND, true)) {
                $fehler[] = "$nr: „fuehrend“ muss db, pruefen oder anlage sein.";
            }
            $modus = $f['modus'] ?? 'ersetzen';
            if (!in_array($modus, self::MODI, true)) {
                $fehler[] = "$nr: „modus“ muss ersetzen, enthaelt, menge oder entfernen sein.";
            }
            if ($modus === 'menge') {
                $menge  = $f['menge'] ?? null;
                $muster = $f['muster'] ?? null;
                if ($menge === null && $muster === null) {
                    $fehler[] = "$nr: Modus „menge“ braucht „menge“ (listen) oder „muster“ (regulärer Ausdruck).";
                }
                if ($menge !== null && !in_array($menge, self::MENGEN, true)) {
                    $fehler[] = "$nr: unbekannte Menge „{$menge}“.";
                }
                if ($muster !== null && @preg_match('~' . str_replace('~', '\~', (string) $muster) . '~u', '') === false) {
                    $fehler[] = "$nr: „muster“ ist kein gültiger regulärer Ausdruck.";
                }
            }
            $ue = $f['uebernahme'] ?? null;
            if ($ue !== null && !in_array($ue, self::UEBERNAHME, true)) {
                $fehler[] = "$nr: Übernahme „{$ue}“ ist nicht erlaubt (" . implode(', ', self::UEBERNAHME) . ').';
            }
            if (!in_array((string) ($f['vergleich'] ?? ''), self::VERGLEICHE, true)) {
                $fehler[] = "$nr: Vergleich „{$f['vergleich']}“ ist unbekannt (" . implode(', ', array_filter(self::VERGLEICHE)) . ').';
            }
            if (isset($f['toleranz_m']) && !is_numeric($f['toleranz_m'])) {
                $fehler[] = "$nr: „toleranz_m“ muss eine Zahl sein.";
            }
            foreach ($f['qualifikatoren'] ?? [] as $q) {
                if (!is_array($q) || !preg_match('/^P\d+$/', (string) ($q['feld'] ?? ''))
                    || !in_array($q['typ'] ?? '', self::QUAL_TYPEN, true)) {
                    $fehler[] = "$nr: Qualifikator braucht „feld“ (P123) und „typ“ (" . implode(', ', self::QUAL_TYPEN) . ').';
                }
            }
            if ($modus !== 'entfernen' && !is_string($f['wert'] ?? null)) {
                $fehler[] = "$nr: „wert“ fehlt.";
            }
        }
        return $fehler;
    }

    private static function feldVorgaben(array $f): array
    {
        return [
            'schluessel'     => (string) ($f['schluessel'] ?? $f['feld']),
            'feld'           => (string) $f['feld'],
            'name'           => (string) ($f['name'] ?? $f['feld']),
            'typ'            => (string) $f['typ'],
            'sprache'        => (string) ($f['sprache'] ?? (in_array($f['typ'], self::TEXT_TYPEN, true) ? substr((string) $f['feld'], 1) : '')),
            'wert'           => ($f['modus'] ?? '') === 'entfernen' ? '' : (string) $f['wert'],
            'qualifikatoren' => array_values($f['qualifikatoren'] ?? []),
            'fuehrend'       => (string) ($f['fuehrend'] ?? 'db'),
            'modus'          => (string) ($f['modus'] ?? 'ersetzen'),
            'menge'          => $f['menge'] ?? null,
            'muster'         => $f['muster'] ?? null,
            'vergleich'      => (string) ($f['vergleich'] ?? ''),
            'toleranz_m'     => isset($f['toleranz_m']) ? (float) $f['toleranz_m'] : 0.5,
            'uebernahme'     => $f['uebernahme'] ?? null,
            'anlage'         => ($f['modus'] ?? '') !== 'entfernen' && (bool) ($f['anlage'] ?? true),
        ];
    }

    // =========================================================================
    // Stand von Wikidata (zwischengespeichert)
    // =========================================================================

    /**
     * Stand aus dem Zwischenspeicher, mit $neu (oder ohne Speicher) frisch von Wikidata.
     */
    public function stand(bool $neu, array $steine): array
    {
        $alt = $this->standAusDatei();
        if (!$neu && $alt !== null) {
            return $alt;
        }
        return $this->standLaden($steine, $alt);
    }

    /** Gespeicherter Stand oder null */
    private function standAusDatei(): ?array
    {
        if (!is_file($this->cacheDatei)) {
            return null;
        }
        $stand = json_decode((string) file_get_contents($this->cacheDatei), true);
        return is_array($stand) && isset($stand['entities']) ? $stand : null;
    }

    /** Alter des gespeicherten Stands (für die Oberfläche), null = keiner vorhanden */
    public function standVorhanden(): bool
    {
        return is_file($this->cacheDatei);
    }

    /**
     * Lädt den Stand frisch. Aus dem bisherigen Stand ($alt) werden übernommen:
     *  - die Trefferliste der SPARQL-Abfrage, falls der Abfragedienst nicht antwortet (mit Hinweis),
     *  - die Labels der Verweise, solange sie jünger als LABELS_MAX_ALTER_TAGE sind (nur neue nachladen).
     */
    private function standLaden(array $steine, ?array $alt = null): array
    {
        $beginn = microtime(true);
        $stadt  = $this->stadtQid();
        $tpl    = (new TemplateRepository())->findAktiv('wikidata', 'wikidata_abfrage');
        if ($tpl === null) {
            throw new \RuntimeException('Kein aktives Wikidata-Template „wikidata_abfrage“ gefunden.');
        }
        if ($stadt === null) {
            throw new \RuntimeException('Keine Wikidata-ID der Stadt (Konfiguration „wikidata_city_id“).');
        }
        $hinweise  = [];
        $abfrageAm = date('c');
        try {
            $abfrage = $this->client->sparqlQids(strtr((string) $tpl['inhalt'], ['[[STADT.WIKIDATA]]' => $stadt]));
        } catch (\RuntimeException $ex) {
            if (!isset($alt['abfrage']) || $alt['abfrage'] === []) {
                throw $ex;
            }
            $abfrage   = $alt['abfrage'];
            $abfrageAm = (string) ($alt['abfrage_am'] ?? $alt['geladen_am'] ?? '');
            $hinweise[] = 'Die SPARQL-Abfrage bei Wikidata ist fehlgeschlagen (' . $ex->getMessage() . '). '
                . 'Verwendet wird die Trefferliste vom ' . self::datumAnzeige($abfrageAm) . ' (' . count($abfrage) . ' Objekte, '
                . 'alle frisch geladen); seitdem in Wikidata neu angelegte Objekte fehlen. Später erneut laden.';
            Logger::get()->warning('Wikidata: SPARQL fehlgeschlagen, Trefferliste aus dem letzten Stand', [
                'fehler' => $ex->getMessage(), 'abfrage_am' => $abfrageAm, 'treffer' => count($abfrage),
            ]);
        }

        // Neue Objekte, die der SPARQL-Dienst noch nicht kennt, über die (aktuelle) Wikidata-Suche
        $suchKandidaten = $this->sucheNeueObjekte((string) $tpl['inhalt'], $stadt, $abfrage, $abfrageAm);

        $verknuepft = $this->listenQids();
        foreach ($steine as ['stein' => $s]) {
            $verknuepft[] = self::qid($s['wikidata_id_stein'] ?? null);
            $verknuepft[] = self::qid($s['wikidata_id_person'] ?? null);
        }
        $r = $this->client->entities(array_values(array_filter(array_merge($abfrage, $suchKandidaten, $verknuepft))));
        $neuGefunden = $this->suchtrefferFiltern($suchKandidaten, $abfrage, $r['entities'], $stadt);
        // Abgelehnte Suchtreffer (z. B. Nachbarorte im Umkreis) nicht im Stand behalten, sofern nichts anderes auf sie zeigt
        foreach (array_diff($suchKandidaten, $neuGefunden, $verknuepft) as $q) {
            unset($r['entities'][$q]);
        }
        $abfrage = array_values(array_unique(array_merge($abfrage, $neuGefunden)));

        // Zweite Runde: Personen, auf die Stein-Objekte per P547 verweisen (Gegenprobe bei der Übernahme)
        $nach = [];
        foreach ($r['entities'] as $e) {
            foreach ($e['aussagen']['P547'] ?? [] as $a) {
                if (($a['t'] ?? '') === 'item' && !isset($r['entities'][$a['v']])) {
                    $nach[$a['v']] = true;
                }
            }
        }
        if ($nach !== []) {
            $r2 = $this->client->entities(array_keys($nach));
            $r['entities'] += $r2['entities'];
            $r['redirects'] += $r2['redirects'];
            $r['fehlend']    = array_values(array_unique(array_merge($r['fehlend'], $r2['fehlend'])));
        }

        // Dritte Runde: nur Labels der Objekte, auf die verwiesen wird (Straßen, Stadtteile, Klassen …) – für die Anzeige
        $labels = [];
        $verweise = [];
        foreach ($r['entities'] as $e) {
            foreach ($e['aussagen'] ?? [] as $werte) {
                foreach ($werte as $a) {
                    if (($a['t'] ?? '') === 'item') {
                        $verweise[$a['v']] = true;
                    }
                    foreach ($a['q'] ?? [] as $qw) {
                        foreach ($qw as $w) {
                            if (($w['t'] ?? '') === 'item') {
                                $verweise[$w['v']] = true;
                            }
                        }
                    }
                }
            }
        }
        $verweise = array_keys(array_diff_key($verweise, $r['entities']));

        // Labels aus dem letzten Stand übernehmen, solange sie nicht zu alt sind; nur neue Verweise nachladen
        $labelsAm  = date('c');
        $altAm     = (string) ($alt['labels_am'] ?? $alt['geladen_am'] ?? '');
        $altZeit   = $altAm !== '' ? strtotime($altAm) : false;
        if ($altZeit !== false && isset($alt['labels']) && is_array($alt['labels'])
            && $altZeit > time() - self::LABELS_MAX_ALTER_TAGE * 86400) {
            $labels   = array_intersect_key($alt['labels'], array_flip($verweise));
            $labelsAm = $altAm;
        }
        $nachladen = array_values(array_diff($verweise, array_keys($labels)));
        if ($nachladen !== []) {
            try {
                foreach ($this->client->entities($nachladen, 'labels')['entities'] as $q => $e) {
                    $l = self::label($e);
                    if ($l !== null) {
                        $labels[$q] = $l;
                    }
                }
            } catch (\Throwable $ex) {
                Logger::get()->warning('Wikidata: Labels der Verweise nicht geladen', ['fehler' => $ex->getMessage()]);
            }
        }

        $stand = [
            'geladen_am' => date('c'),
            'abfrage_am' => $abfrageAm,
            'labels_am'  => $labelsAm,
            'hinweise'   => $hinweise,
            'labels'     => $labels,
            'abfrage'    => $abfrage,
            'entities'   => $r['entities'],
            'redirects'  => $r['redirects'],
            'fehlend'    => $r['fehlend'],
        ];
        $dir = dirname($this->cacheDatei);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (@file_put_contents($this->cacheDatei, json_encode($stand, JSON_UNESCAPED_UNICODE)) === false) {
            Logger::get()->warning('Wikidata-Stand konnte nicht gespeichert werden', ['datei' => $this->cacheDatei]);
        }
        Logger::get()->info('Wikidata-Stand geladen', [
            'objekte'  => count($stand['entities']),
            'abfrage'  => count($abfrage),
            'fehlend'  => count($stand['fehlend']),
            'labels_nachgeladen' => count($nachladen),
            'suche_neu' => count($neuGefunden),
            'sparql_ersatz' => $hinweise !== [],
            'dauer_s'  => round(microtime(true) - $beginn, 1),
        ]);
        return $stand;
    }

    /**
     * Kandidaten aus der Wikidata-Suche: Objekte der Klassen aus dem SPARQL-Template im Umkreis der Stadt,
     * neu angelegt seit SUCHE_TAGE (bzw. seit der verwendeten Trefferliste), die die Abfrage nicht kennt.
     * Fehler sind nicht schlimm (Warnung im Log) – dann bleibt es bei der SPARQL-Trefferliste.
     *
     * @return list<string>
     */
    private function sucheNeueObjekte(string $sparql, string $stadt, array $abfrage, string $abfrageAm): array
    {
        try {
            $mitte = $this->client->entities([$stadt], 'claims')['entities'][$stadt]['aussagen']['P625'][0] ?? null;
            if (!isset($mitte['lat'], $mitte['lon'])) {
                Logger::get()->warning('Wikidata: Stadt ohne Koordinaten, keine Suche nach neuen Objekten', ['stadt' => $stadt]);
                return [];
            }
            $klassen = self::KLASSEN_VORGABE;
            if (preg_match('/VALUES\s+\?klasse\s*\{([^}]*)\}/i', $sparql, $m)
                && preg_match_all('/wd:(Q\d+)/', $m[1], $k) && $k[1] !== []) {
                $klassen = $k[1];
            }
            $radius = preg_match('/wikibase:radius\s+"(\d+(?:\.\d+)?)"/', $sparql, $m) ? $m[1] : (string) self::RADIUS_VORGABE_KM;
            $suche  = 'haswbstatement:' . implode('|', array_map(fn($q) => 'P31=' . $q, $klassen))
                . ' nearcoord:' . $radius . 'km,' . round((float) $mitte['lat'], 5) . ',' . round((float) $mitte['lon'], 5);

            $seit = time() - self::SUCHE_TAGE * 86400;
            $am   = $abfrageAm !== '' ? strtotime($abfrageAm) : false;
            if ($am !== false) {
                $seit = min($seit, $am - 86400);
            }
            return array_values(array_diff($this->client->neuesteObjekte($suche, $seit), $abfrage));
        } catch (\Throwable $ex) {
            Logger::get()->warning('Wikidata: Suche nach neuen Objekten fehlgeschlagen', ['fehler' => $ex->getMessage()]);
            return [];
        }
    }

    /**
     * Suchtreffer wie die SPARQL-Abfrage eingrenzen (die Suche kennt nur den Umkreis, nicht P131*):
     * übernommen wird, was P131 oder P276 auf die Stadt oder einen Ort zeigt, auf den schon ein Treffer der
     * Abfrage per P131/P276 zeigt (Stadtteile, Straßen …), oder was ohne P131 im Umkreis liegt.
     *
     * @return list<string>
     */
    private function suchtrefferFiltern(array $kandidaten, array $abfrage, array $entities, string $stadt): array
    {
        if ($kandidaten === []) {
            return [];
        }
        $orte = [$stadt => true];
        foreach ($this->pdo->query("SELECT wikidata_id FROM stadtteile WHERE wikidata_id IS NOT NULL AND wikidata_id <> ''")->fetchAll(PDO::FETCH_COLUMN) as $q) {
            $orte[self::qid((string) $q)] = true;
        }
        foreach ($abfrage as $q) {
            foreach (['P131', 'P276'] as $p) {
                foreach ($entities[$q]['aussagen'][$p] ?? [] as $a) {
                    if (($a['t'] ?? '') === 'item') {
                        $orte[$a['v']] = true;
                    }
                }
            }
        }
        $aus = [];
        $abgelehnt = [];
        foreach ($kandidaten as $q) {
            $e = $entities[$q] ?? null;
            if ($e === null) {
                continue;
            }
            $werte = fn(string $p) => array_map(fn($a) => $a['v'] ?? null, $e['aussagen'][$p] ?? []);
            $p131  = $werte('P131');
            if ($p131 === [] || array_intersect_key(array_flip(array_filter(array_merge($p131, $werte('P276')))), $orte) !== []) {
                $aus[] = $q;
            } else {
                $abgelehnt[] = $q;
            }
        }
        if ($aus !== [] || $abgelehnt !== []) {
            Logger::get()->info('Wikidata: neue Objekte über die Suche', ['uebernommen' => $aus, 'abgelehnt' => count($abgelehnt)]);
        }
        return $aus;
    }

    private function stadtQid(): ?string
    {
        $q = $this->pdo->query("SELECT wert FROM konfiguration WHERE schluessel = 'wikidata_city_id'")->fetchColumn();
        $q = self::qid(is_string($q) ? $q : null);
        if ($q === '') {
            $q = self::qid((string) $this->pdo->query('SELECT wikidata_id FROM staedte ORDER BY id LIMIT 1')->fetchColumn());
        }
        return $q !== '' ? $q : null;
    }

    /** @return array<string, array{id:int, name:string, lemma:?string}> Listen-QID → Stadtteil */
    private function listen(): array
    {
        $aus = [];
        $rows = $this->pdo->query(
            "SELECT id, name, wikipedia_stolpersteine, wikidata_liste FROM stadtteile
             WHERE wikidata_liste IS NOT NULL AND wikidata_liste <> ''"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $q = self::qid($r['wikidata_liste']);
            if ($q !== '') {
                $aus[$q] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'lemma' => $r['wikipedia_stolpersteine']];
            }
        }
        return $aus;
    }

    private function listenQids(): array
    {
        return array_keys($this->listen());
    }

    /** @return array<string, array> Schlüssel „stein|qid|feld“ */
    private function akzeptiert(): array
    {
        $aus = [];
        foreach ($this->pdo->query('SELECT * FROM wikidata_akzeptiert')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $aus[self::akzSchluessel($r['stolperstein_id'], (string) $r['qid'], (string) $r['feld'])] = $r;
        }
        return $aus;
    }

    public static function akzSchluessel(mixed $steinId, string $qid, string $feld): string
    {
        return ($steinId === null ? '' : (int) $steinId) . '|' . $qid . '|' . $feld;
    }

    // =========================================================================
    // Abgleich
    // =========================================================================

    /**
     * Vollständiger Abgleich aller Steine und Schwellen (die Oberfläche filtert nach Stadtteil).
     */
    public function abgleich(bool $neu = false): array
    {
        $felder = ['stein' => $this->felder('stein'), 'schwelle' => $this->felder('schwelle')];
        $steine = $this->export->steineFuerAbgleich();
        $stand  = $this->stand($neu, $steine);
        $akz    = $this->akzeptiert();
        $listen = $this->listen();

        $entities  = $stand['entities'];
        $redirects = $stand['redirects'];
        $fehlend   = array_flip($stand['fehlend']);

        // QIDs der DB (aufgelöst) und Mehrfachverwendung
        $qidSteine = [];
        foreach ($steine as ['stein' => $s]) {
            $q = self::qid($s['wikidata_id_stein'] ?? null);
            if ($q !== '') {
                $qidSteine[$q][] = (int) $s['id'];
            }
        }
        $verknuepft = [];
        foreach (array_keys($qidSteine) as $q) {
            $verknuepft[$redirects[$q] ?? $q] = true;
        }

        // Objekte der Stadt ohne Verknüpfung: Kandidaten für Steine ohne QID und „nur in Wikidata“
        $frei = [];
        foreach ($stand['abfrage'] as $q) {
            $ziel = $redirects[$q] ?? $q;
            if (!isset($verknuepft[$ziel]) && isset($entities[$ziel])) {
                $frei[$ziel] = $entities[$ziel];
            }
        }

        $ergebnis = [];
        $ohneQid  = [];
        foreach ($steine as ['stein' => $s, 'vars' => $vars]) {
            $typ   = ($s['typ'] ?? 'stein') === 'schwelle' ? 'schwelle' : 'stein';
            $liste = $felder[$typ] ?? [];
            $e     = $this->basis($s, $vars);
            $qid   = self::qid($s['wikidata_id_stein'] ?? null);
            $roh   = trim((string) ($s['wikidata_id_stein'] ?? ''));

            if ($roh === '') {
                $e['kategorie'] = 'fehlt';
                $ergebnis[] = $e;
                $ohneQid[]  = [count($ergebnis) - 1, $s, $vars, $liste];
                continue;
            }

            if ($qid === '') {
                $e['probleme'][] = ['art' => 'ungueltig', 'text' => 'Keine gültige QID: „' . $roh . '“'];
            } elseif (isset($fehlend[$qid])) {
                $e['probleme'][] = ['art' => 'geloescht', 'text' => $qid . ' existiert nicht (gelöscht?)'];
            } else {
                $ziel = $redirects[$qid] ?? $qid;
                if ($ziel !== $qid) {
                    $e['probleme'][] = ['art' => 'redirect', 'text' => $qid . ' ist eine Weiterleitung auf ' . $ziel, 'ziel' => $ziel];
                    $e['qid_ziel'] = $ziel;
                }
                $entity = $entities[$ziel] ?? null;
                if ($entity === null) {
                    $e['probleme'][] = ['art' => 'nicht_geladen', 'text' => $ziel . ' wurde nicht geladen – Stand neu laden'];
                } else {
                    $e['label_wd'] = $entity['labels']['de'] ?? ($entity['labels']['en'] ?? null);
                    $klasse = $this->sollKlasse($liste, $vars);
                    if ($klasse !== null && !in_array($klasse, self::istWerte($entity, 'P31'), true)) {
                        $e['probleme'][] = ['art' => 'falscher_typ', 'text' => 'P31 enthält nicht ' . $klasse];
                    }
                    foreach ($liste as $f) {
                        if ($f['fuehrend'] === 'anlage') {
                            continue;
                        }
                        $e['felder'][] = $this->vergleicheFeld($f, $s, $vars, $entity, $ziel, $akz, $listen, $entities);
                    }
                }
            }
            if ($qid !== '' && count($qidSteine[$qid] ?? []) > 1) {
                $andere = array_values(array_diff($qidSteine[$qid], [(int) $s['id']]));
                $e['probleme'][] = ['art' => 'doppelt', 'text' => $qid . ' ist auch bei Stein ' . implode(', ', $andere) . ' eingetragen', 'steine' => $andere];
            }
            $e['kategorie'] = $e['probleme'] !== [] ? 'problem'
                : ($this->hatUnterschied($e['felder']) ? 'unterschiede' : 'ok');
            $ergebnis[] = $e;
        }

        // Steine ohne QID: Kandidaten, sonst Anlage
        $kandidatenJeObjekt = [];
        foreach ($ohneQid as [$idx, $s, $vars, $liste]) {
            $k = $this->kandidatenFuerStein($s, $vars, $frei, $akz);
            $ergebnis[$idx]['kandidaten'] = $k;
            foreach ($k as $kand) {
                if ($kand['bewertung'] === 'sicher') {
                    $kandidatenJeObjekt[$kand['qid']][] = $idx;
                }
            }
        }
        // Ein Objekt, das für mehrere Steine „sicher“ wäre, ist nicht eindeutig
        foreach ($kandidatenJeObjekt as $q => $idxe) {
            if (count($idxe) > 1) {
                foreach ($idxe as $idx) {
                    foreach ($ergebnis[$idx]['kandidaten'] as &$kand) {
                        if ($kand['qid'] === $q) {
                            $kand['bewertung'] = 'moeglich';
                            $kand['merkmale'][] = 'mehrdeutig';
                        }
                    }
                    unset($kand);
                }
            }
        }
        foreach ($ohneQid as [$idx, $s, $vars, $liste]) {
            $k = $ergebnis[$idx]['kandidaten'];
            $ergebnis[$idx]['fehlt_art'] = $k === [] ? 'ohne' : ($k[0]['bewertung'] === 'sicher' ? 'sicher' : 'moeglich');
            if (($s['status'] ?? '') === 'freigegeben' && $liste !== []) {
                $ergebnis[$idx]['anlage_qs'] = $this->anlageQs($liste, $vars, $listen);
            }
        }

        // Objekte, die schon als Kandidat eines Steins ohne QID erscheinen, stehen dort – nicht noch einmal unter „nur Wikidata“
        $alsKandidat = [];
        foreach ($ohneQid as [$idx]) {
            foreach ($ergebnis[$idx]['kandidaten'] as $kand) {
                $alsKandidat[$kand['qid']] = true;
            }
        }
        $nurWikidata = $this->nurWikidata(array_diff_key($frei, $alsKandidat), $steine, $akz);
        $zusammenfassung = $this->zusammenfassung($ergebnis, $nurWikidata);

        Logger::get()->info('Wikidata-Abgleich erstellt', $zusammenfassung + ['neu_geladen' => $neu]);

        return [
            'stand'           => ['geladen_am' => $stand['geladen_am'] ?? null, 'objekte' => count($entities)],
            'zusammenfassung' => $zusammenfassung,
            'feld_zaehler'    => $this->feldZaehler($ergebnis),
            'felder'          => array_map(fn($l) => $l === null ? [] : array_map(fn($f) => [
                'schluessel' => $f['schluessel'], 'feld' => $f['feld'], 'name' => $f['name'], 'typ' => $f['typ'],
                'fuehrend'   => $f['fuehrend'],
            ], $l), $felder),
            'steine'          => $ergebnis,
            'nur_wikidata'    => $nurWikidata,
            'personen'        => $this->personenInfo($ergebnis, $entities),
            'bezeichnungen'   => $this->bezeichnungen($ergebnis, $nurWikidata, $entities, $stand['labels'] ?? [], $listen),
            'hinweise'        => array_merge($stand['hinweise'] ?? [], $this->listenHinweise($listen, $entities, $redirects)),
        ];
    }

    private function basis(array $s, array $vars): array
    {
        $istSchwelle = ($s['typ'] ?? 'stein') === 'schwelle';
        return [
            'id'            => (int) $s['id'],
            'typ'           => $istSchwelle ? 'schwelle' : 'stein',
            'status'        => (string) ($s['status'] ?? ''),
            'name'          => $istSchwelle
                ? 'Stolperschwelle ' . trim((string) ($s['bezeichnung'] ?? ''))
                : trim(($s['nachname'] ?? '') . ', ' . trim(($s['titel'] ?? '') . ' ' . ($s['vorname'] ?? '')), ', '),
            'adresse'       => trim(($s['strasse'] ?? '') . ' ' . ($s['hausnummer'] ?? '')),
            'stadtteil'     => $s['stadtteil'] ?? null,
            'stadtteil_id'  => isset($s['stadtteil_id']) ? (int) $s['stadtteil_id'] : null,
            'verlegeort_id' => isset($s['verlegeort_id']) ? (int) $s['verlegeort_id'] : null,
            'person_id'     => isset($s['person_id']) ? (int) $s['person_id'] : null,
            'person_qid'    => self::qid($s['wikidata_id_person'] ?? null) ?: null,
            'qid'           => trim((string) ($s['wikidata_id_stein'] ?? '')) ?: null,
            'qid_ziel'      => null,
            'label_wd'      => null,
            'liste_url'     => ($vars['[[ORT.STADTTEIL_LISTE_URL]]'] ?? '') !== ''
                ? 'https://de.wikipedia.org/wiki/' . $vars['[[ORT.STADTTEIL_LISTE_URL]]'] : null,
            'kategorie'     => 'ok',
            'probleme'      => [],
            'felder'        => [],
            'kandidaten'    => [],
            'fehlt_art'     => null,
            'anlage_qs'     => null,
        ];
    }

    private function sollKlasse(array $liste, array $vars): ?string
    {
        foreach ($liste as $f) {
            if ($f['feld'] === 'P31') {
                $q = self::qid(ExportService::renderVorlage($f['wert'], $vars));
                return $q !== '' ? $q : null;
            }
        }
        return null;
    }

    private function hatUnterschied(array $felder): bool
    {
        foreach ($felder as $f) {
            if (in_array($f['status'], self::UNTERSCHIED, true)) {
                return true;
            }
        }
        return false;
    }

    // -------------------------------------------------------------------------
    // Feldvergleich
    // -------------------------------------------------------------------------

    /**
     * Vergleicht ein Template-Feld mit dem Objekt.
     * Status: gleich, fehlt (Wikidata hat keinen Wert), abweichend, nur_wd (DB leer, Wikidata hat einen
     * übernehmbaren Wert), leer (keine Angabe auf beiden Seiten bzw. nichts zu tun), akzeptiert.
     */
    public function vergleicheFeld(array $f, array $s, array $vars, array $entity, string $qid, array $akz, array $listen, array $entities = []): array
    {
        $soll  = $this->sollWert($f, $vars);
        $quals = $this->sollQuals($f, $vars);
        $ist   = $this->istAussagen($f, $entity, $listen);
        // Ein Ereignis ohne Datum (z. B. Verlegung ohne Verlegedatum) ist keine sinnvolle Angabe
        if (self::datumFehlt($quals)) {
            $soll = null;
        }

        // Beim Adressvergleich zählt nur der Text; die PLZ hat ein eigenes Feld (P281)
        $qualsVergleich = $f['vergleich'] === 'adresse' ? [] : $quals;
        $passt = fn(array $a) => $this->gleich($f, $soll, $a) && $this->qualsGleich($qualsVergleich, $a);
        $passend = array_values(array_filter($ist, $passt));
        $haupt   = array_values(array_filter($ist, fn($a) => $this->gleich($f, $soll, $a)));

        // Name, Eigenschaft und Führung stehen einmal je Schlüssel in „felder“ der Antwort
        $erg = [
            's'        => $f['schluessel'],
            'status'   => 'gleich',
            'soll'     => $this->anzeigeSoll($f, $soll, $quals),
            'ist'      => array_map(fn($a) => $this->anzeigeIst($a), $ist),
            'qs'       => [],
        ];
        if ($f['typ'] === 'koordinate' && $soll !== null && $ist !== []) {
            $erg['abstand_m'] = round(min(array_map(
                fn($a) => self::haversine($soll['lat'], $soll['lon'], $a['lat'], $a['lon']), $ist
            )), 1);
        }

        $ue = $this->uebernahmeWert($f, $s, $soll, $quals, $ist);

        if ($f['modus'] === 'entfernen') {
            // Eigenschaft gehört nicht an das Objekt (z. B. P571 statt P793 Einweihung): jeden Wert entfernen
            $erg['status'] = $ist === [] ? 'gleich' : 'abweichend';
            foreach ($ist as $a) {
                $erg['qs'][] = '-' . $qid . '|' . $f['feld'] . '|' . self::qsIst($a);
            }
        } elseif ($soll === null) {
            $erg['status'] = $ue !== null ? 'nur_wd' : 'leer';
        } elseif ($f['modus'] === 'enthaelt') {
            if ($passend !== []) {
                $erg['status'] = 'gleich';
            } else {
                $erg['status'] = $haupt !== [] ? 'abweichend' : 'fehlt';
                foreach (array_slice($haupt, 0, 1) as $a) {
                    $erg['qs'][] = '-' . $qid . '|' . $f['feld'] . '|' . self::qsIst($a);
                }
                $erg['qs'][] = $this->qsSetzen($qid, $f, $soll, $quals);
            }
        } else { // ersetzen, menge
            if (count($passend) === 1 && count($ist) === 1) {
                $erg['status'] = 'gleich';
            } elseif ($ist === []) {
                $erg['status'] = 'fehlt';
                $erg['qs'][]   = $this->qsSetzen($qid, $f, $soll, $quals);
            } else {
                $erg['status'] = 'abweichend';
                $behalten = $passend[0] ?? null;
                if (in_array($f['typ'], ['label', 'beschreibung'], true)) {
                    $erg['qs'][] = $this->qsSetzen($qid, $f, $soll, $quals);
                } else {
                    foreach ($ist as $a) {
                        if ($a !== $behalten) {
                            $erg['qs'][] = '-' . $qid . '|' . $f['feld'] . '|' . self::qsIst($a);
                        }
                    }
                    if ($behalten === null) {
                        $erg['qs'][] = $this->qsSetzen($qid, $f, $soll, $quals);
                    }
                }
            }
        }
        // Ein leerer Soll-Qualifikator (z. B. kein Verlegedatum in der DB) mit Wert in Wikidata → übernehmbar
        if ($erg['status'] === 'gleich' && $ue !== null && $ue['ziel'] === 'STEIN.VERLEGEDATUM') {
            $erg['status'] = 'nur_wd';
        }

        // Richtung → DB: nur_wd immer; bei „pruefen“ auch bei Abweichung
        if ($ue !== null && ($erg['status'] === 'nur_wd'
                || ($f['fuehrend'] === 'pruefen' && in_array($erg['status'], ['abweichend'], true)))) {
            $erg['uebernahme'] = $ue;
            if ($ue['ziel'] === 'PERSON.WIKIDATA_ID' && isset($entities[$ue['wert']])) {
                $erg['uebernahme']['info'] = self::personKurz($entities[$ue['wert']]);
            }
        }
        if ($f['fuehrend'] === 'pruefen' && $erg['status'] === 'abweichend' && $f['uebernahme'] === 'STEIN.INSCHRIFT') {
            $erg['uebernahme'] = ['ziel' => 'STEIN.INSCHRIFT', 'wert' => $ist[0]['v'] ?? '', 'editor' => true];
        }

        // Akzeptiert: an beide Werte gebunden (Soll-Anzeige und sortierte Ist-Anzeige)
        if (in_array($erg['status'], self::UNTERSCHIED, true)) {
            $k = self::akzSchluessel((int) $s['id'], $qid, $f['schluessel']);
            if (isset($akz[$k])) {
                if ((string) $akz[$k]['wert_db'] === $erg['soll'] && (string) $akz[$k]['wert_wikidata'] === self::istRepr($erg['ist'])) {
                    $erg['status_vorher'] = $erg['status'];
                    $erg['status']        = 'akzeptiert';
                    $erg['akzeptiert']    = [
                        'id' => (int) $akz[$k]['id'], 'begruendung' => $akz[$k]['begruendung'],
                        'von' => $akz[$k]['erstellt_von'], 'am' => $akz[$k]['erstellt_am'],
                    ];
                } else {
                    $erg['akzeptanz_veraltet'] = (int) $akz[$k]['id'];
                }
            }
        }
        // Ohne Unterschied genügt der Soll-Wert (hält die Antwort klein)
        if ($erg['status'] === 'gleich' || $erg['status'] === 'leer') {
            return array_intersect_key($erg, array_flip(['s', 'status', 'soll', 'abstand_m']));
        }
        return $erg;
    }

    /** Soll-Wert normalisiert: string, ['lat','lon'] oder null (leer/ungültig) */
    private function sollWert(array $f, array $vars): mixed
    {
        $w = ExportService::renderVorlage($f['wert'], $vars);
        return self::normSoll($f['typ'], $w);
    }

    public static function normSoll(string $typ, string $w): mixed
    {
        $w = self::text($w);
        if ($w === '') {
            return null;
        }
        switch ($typ) {
            case 'item':
                $q = self::qid($w);
                return $q !== '' ? $q : null;
            case 'koordinate':
                if (!preg_match('~^(-?\d+(?:\.\d+)?)\s*/\s*(-?\d+(?:\.\d+)?)$~', $w, $m)) {
                    return null;
                }
                return ['lat' => (float) $m[1], 'lon' => (float) $m[2]];
            case 'commons':
                return self::commons($w);
            case 'datum':
                return preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $w) ? $w : null;
            default:
                return $w;
        }
    }

    /** Hat das Feld einen Datums-Qualifikator ohne Wert? */
    private static function datumFehlt(array $quals): bool
    {
        foreach ($quals as $q) {
            if ($q['typ'] === 'datum' && $q['wert'] === null) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{feld:string, typ:string, wert:mixed}> */
    private function sollQuals(array $f, array $vars): array
    {
        $aus = [];
        foreach ($f['qualifikatoren'] as $q) {
            $w = self::normSoll($q['typ'], ExportService::renderVorlage((string) $q['wert'], $vars));
            $aus[] = ['feld' => (string) $q['feld'], 'typ' => (string) $q['typ'], 'wert' => $w];
        }
        return $aus;
    }

    /** Ist-Aussagen eines Felds (Labels als Pseudo-Aussage, einsprachige Texte nur in der Sprache, Mengen gefiltert) */
    private function istAussagen(array $f, array $entity, array $listen): array
    {
        $feld = $f['feld'];
        if ($f['typ'] === 'label' || $f['typ'] === 'beschreibung') {
            $quelle = $f['typ'] === 'label' ? ($entity['labels'] ?? []) : ($entity['beschreibungen'] ?? []);
            return isset($quelle[$f['sprache']]) ? [['t' => 'text', 'v' => (string) $quelle[$f['sprache']]]] : [];
        }
        if ($f['typ'] === 'alias') {
            return array_map(fn($t) => ['t' => 'text', 'v' => (string) $t], $entity['aliase'][$f['sprache']] ?? []);
        }
        $ist = $entity['aussagen'][$feld] ?? [];
        if ($f['typ'] === 'monotext') {
            $ist = array_values(array_filter($ist, fn($a) => ($a['l'] ?? '') === $f['sprache']));
        }
        if ($f['modus'] === 'menge') {
            if ($f['menge'] === 'listen') {
                $ist = array_values(array_filter($ist, fn($a) => isset($listen[$a['v'] ?? ''])));
            } elseif ($f['muster'] !== null) {
                $re  = '~' . str_replace('~', '\~', (string) $f['muster']) . '~u';
                $ist = array_values(array_filter($ist, fn($a) => preg_match($re, (string) ($a['v'] ?? '')) === 1));
            }
        }
        return $ist;
    }

    /** Hauptwert gleich? */
    private function gleich(array $f, mixed $soll, array $a): bool
    {
        if ($soll === null) {
            return false;
        }
        return match ($f['typ']) {
            'koordinate' => ($a['t'] ?? '') === 'coord'
                && self::haversine($soll['lat'], $soll['lon'], $a['lat'], $a['lon']) <= $f['toleranz_m'],
            'item'     => ($a['v'] ?? '') === $soll,
            'commons'  => self::commons((string) ($a['v'] ?? '')) === $soll,
            'url'      => self::url((string) ($a['v'] ?? '')) === self::url($soll),
            default    => match ($f['vergleich']) {
                'inschrift' => self::inschrift((string) ($a['v'] ?? '')) === self::inschrift($soll),
                'adresse'   => self::adresseEnthalten((string) ($a['v'] ?? ''), $soll),
                default     => self::text((string) ($a['v'] ?? '')) === $soll,
            },
        };
    }

    /** Alle Soll-Qualifikatoren mit Wert müssen an der Aussage stehen */
    private function qualsGleich(array $quals, array $a): bool
    {
        foreach ($quals as $q) {
            if ($q['wert'] === null) {
                continue;
            }
            $treffer = false;
            foreach ($a['q'][$q['feld']] ?? [] as $w) {
                $treffer = match ($q['typ']) {
                    'datum'  => ($w['t'] ?? '') === 'time' && self::datumAusZeit($w['v'], $w['p'], self::datumGenauigkeit($q['wert'])) === $q['wert'],
                    'item'   => ($w['v'] ?? '') === $q['wert'],
                    default  => self::text((string) ($w['v'] ?? '')) === $q['wert'],
                };
                if ($treffer) {
                    break;
                }
            }
            if (!$treffer) {
                return false;
            }
        }
        return true;
    }

    /**
     * Wert für eine Übernahme Wikidata → DB, wenn die DB leer ist (bzw. bei „pruefen“ abweicht).
     *
     * @return array{ziel:string, wert:string}|null
     */
    private function uebernahmeWert(array $f, array $s, mixed $soll, array $quals, array $ist): ?array
    {
        $ziel = $f['uebernahme'];
        if ($ziel === null || $ist === [] || $ziel === 'STEIN.INSCHRIFT') {
            return null;
        }
        if ($ziel === 'STEIN.VERLEGEDATUM') {
            $q = null;
            foreach ($quals as $x) {
                if ($x['typ'] === 'datum') {
                    $q = $x;
                }
            }
            if ($q === null || $q['wert'] !== null) {
                return null; // DB hat ein Datum → DB führt
            }
            foreach ($ist as $a) {
                foreach ($a['q'][$q['feld']] ?? [] as $w) {
                    if (($w['t'] ?? '') === 'time' && (int) $w['p'] >= 11) {
                        return ['ziel' => $ziel, 'wert' => self::datumAusZeit($w['v'], $w['p'], 11)];
                    }
                }
            }
            return null;
        }
        if ($ziel === 'PERSON.WIKIDATA_ID' && empty($s['person_id'])) {
            return null;
        }
        // Bei „db“ nur, wenn die DB leer ist; bei „pruefen“ auch bei Abweichung
        if ($soll !== null && $f['fuehrend'] !== 'pruefen') {
            return null;
        }
        $wert = (string) ($ist[0]['v'] ?? '');
        if ($ziel === 'STEIN.OSM_ID' && !preg_match('/^\d+$/', $wert)) {
            return null;
        }
        if ($ziel === 'PERSON.WIKIDATA_ID' && self::qid($wert) === '') {
            return null;
        }
        return $wert !== '' ? ['ziel' => $ziel, 'wert' => $wert] : null;
    }

    // -------------------------------------------------------------------------
    // QuickStatements
    // -------------------------------------------------------------------------

    /** Zeile, die den Soll-Wert setzt (Label/Beschreibung oder Aussage mit Qualifikatoren) */
    private function qsSetzen(string $ziel, array $f, mixed $soll, array $quals): string
    {
        if (in_array($f['typ'], self::TEXT_TYPEN, true)) {   // Lde / Dde / Ade (Alias wird ergänzt)
            return $ziel . '|' . $f['feld'] . '|' . self::qsText((string) $soll);
        }
        $zeile = $ziel . '|' . $f['feld'] . '|' . self::qsSoll($f['typ'], $f['sprache'], $soll);
        foreach ($quals as $q) {
            if ($q['wert'] !== null) {
                $zeile .= '|' . $q['feld'] . '|' . self::qsSoll($q['typ'], '', $q['wert']);
            }
        }
        return $zeile;
    }

    public static function qsSoll(string $typ, string $sprache, mixed $w): string
    {
        return match ($typ) {
            'item'       => (string) $w,
            'koordinate' => '@' . self::zahl($w['lat']) . '/' . self::zahl($w['lon']),
            'monotext'   => $sprache . ':' . self::qsText((string) $w),
            'datum'      => self::qsDatum((string) $w),
            default      => self::qsText((string) $w),
        };
    }

    /** Vorhandener Wert so, wie die API ihn liefert (Voraussetzung für das Entfernen) */
    public static function qsIst(array $a): string
    {
        return match ($a['t'] ?? '') {
            'item'  => (string) $a['v'],
            'mono'  => $a['l'] . ':' . self::qsText((string) $a['v']),
            'coord' => '@' . self::zahl($a['lat']) . '/' . self::zahl($a['lon']),
            'time'  => $a['v'] . '/' . $a['p'],
            default => self::qsText((string) $a['v']),
        };
    }

    private static function qsText(string $t): string
    {
        // QuickStatements nimmt alles zwischen erstem und letztem " – innere " bleiben unverändert
        // (sonst stimmen z. B. Commons-Dateinamen wie „… ("Jackie") ….jpg“ nicht mehr). Tabs/Umbrüche → Leerzeichen.
        return '"' . preg_replace('/[\t\r\n]+/u', ' ', $t) . '"';
    }

    public static function qsDatum(string $iso): string
    {
        return match (strlen($iso)) {
            4       => '+' . $iso . '-00-00T00:00:00Z/9',
            7       => '+' . $iso . '-00T00:00:00Z/10',
            default => '+' . $iso . 'T00:00:00Z/11',
        };
    }

    private static function zahl(float $f): string
    {
        return (string) json_encode($f);
    }

    /** CREATE-Block mit allen Feldern, die bei der Anlage gesetzt werden */
    private function anlageQs(array $liste, array $vars, array $listen): array
    {
        $zeilen = ['CREATE'];
        foreach ($liste as $f) {
            if (!$f['anlage']) {
                continue;
            }
            $soll  = $this->sollWert($f, $vars);
            $quals = $this->sollQuals($f, $vars);
            if ($soll === null || self::datumFehlt($quals)) {
                continue;
            }
            $zeilen[] = $this->qsSetzen('LAST', $f, $soll, $quals);
        }
        return $zeilen;
    }

    // -------------------------------------------------------------------------
    // Kandidaten
    // -------------------------------------------------------------------------

    /**
     * Mögliche Objekte für einen Stein ohne QID.
     * Merkmale: osm, person, name, inschrift (stark), naehe (schwach).
     * sicher = mindestens zwei starke Merkmale; moeglich = eines oder nur Nähe.
     */
    private function kandidatenFuerStein(array $s, array $vars, array $frei, array $akz): array
    {
        $aus = [];
        foreach ($frei as $q => $entity) {
            if (isset($akz[self::akzSchluessel((int) $s['id'], $q, '_kandidat')])) {
                continue; // als „passt nicht“ akzeptiert
            }
            $m = self::merkmale($s, $vars, $entity);
            if ($m === []) {
                continue;
            }
            $aus[] = self::kandidat($m) + ['qid' => $q, 'label' => self::label($entity)];
        }
        usort($aus, fn($a, $b) => $b['punkte'] <=> $a['punkte'] ?: strcmp($a['qid'], $b['qid']));
        return array_slice($aus, 0, 3);
    }

    /** @return list<string> */
    public static function merkmale(array $s, array $vars, array $entity): array
    {
        $m = [];
        $osm = (string) ($s['osm_id'] ?? '');
        if ($osm !== '' && in_array($osm, self::istWerte($entity, 'P11693'), true)) {
            $m[] = 'osm';
        }
        $pq = self::qid($s['wikidata_id_person'] ?? null);
        if ($pq !== '' && in_array($pq, self::istWerte($entity, 'P547'), true)) {
            $m[] = 'person';
        }
        $texte = self::suchText(implode(' ', array_merge(
            array_values($entity['labels'] ?? []),
            self::istWerte($entity, 'P1476')
        )));
        if (($s['typ'] ?? 'stein') === 'schwelle') {
            $bez = self::suchText((string) ($s['bezeichnung'] ?? ''));
            if ($bez !== '' && str_contains($texte, $bez)) {
                $m[] = 'name';
            }
        } else {
            $nach = self::suchText((string) ($s['nachname'] ?? ''));
            $vor  = explode(' ', self::suchText((string) ($s['vorname'] ?? '')))[0];
            if ($nach !== '' && $vor !== '' && preg_match('/\b' . preg_quote($nach, '/') . '\b/u', $texte)
                && preg_match('/\b' . preg_quote($vor, '/') . '\b/u', $texte)) {
                $m[] = 'name';
            }
        }
        $insch = self::inschrift((string) ($vars['[[STEIN.INSCHRIFT_OSM]]'] ?? ''));
        if ($insch !== '') {
            foreach (self::istWerte($entity, 'P1684') as $t) {
                $t = self::inschrift($t);
                similar_text($insch, $t, $prozent);
                if ($t === $insch || $prozent >= 90) {
                    $m[] = 'inschrift';
                    break;
                }
            }
        }
        if (isset($s['lat'], $s['lon']) && $s['lat'] !== null && $s['lon'] !== null) {
            foreach ($entity['aussagen']['P625'] ?? [] as $a) {
                if (self::haversine((float) $s['lat'], (float) $s['lon'], $a['lat'], $a['lon']) <= self::KANDIDAT_NAEHE_M) {
                    $m[] = 'naehe';
                    break;
                }
            }
        }
        return $m;
    }

    private static function kandidat(array $merkmale): array
    {
        $stark = count(array_intersect($merkmale, ['osm', 'person', 'name', 'inschrift']));
        return [
            'merkmale'  => $merkmale,
            'bewertung' => $stark >= 2 ? 'sicher' : 'moeglich',
            'punkte'    => $stark * 10 + (in_array('naehe', $merkmale, true) ? 1 : 0),
        ];
    }

    /** Objekte der Stadt, auf die kein Stein verweist – mit Zuordnungsvorschlägen */
    private function nurWikidata(array $frei, array $steine, array $akz): array
    {
        $aus = [];
        foreach ($frei as $q => $entity) {
            $vorschlaege = [];
            foreach ($steine as ['stein' => $s, 'vars' => $vars]) {
                $m = self::merkmale($s, $vars, $entity);
                $stark = count(array_intersect($m, ['osm', 'person', 'name', 'inschrift']));
                if ($stark === 0) {
                    continue;
                }
                $vorschlaege[] = self::kandidat($m) + [
                    'stein_id'  => (int) $s['id'],
                    'name'      => ($s['typ'] ?? 'stein') === 'schwelle'
                        ? 'Stolperschwelle ' . $s['bezeichnung']
                        : trim(($s['nachname'] ?? '') . ', ' . ($s['vorname'] ?? ''), ', '),
                    'adresse'   => trim(($s['strasse'] ?? '') . ' ' . ($s['hausnummer'] ?? '')),
                    'stein_qid' => trim((string) ($s['wikidata_id_stein'] ?? '')) ?: null,
                ];
            }
            usort($vorschlaege, fn($a, $b) => $b['punkte'] <=> $a['punkte'] ?: $a['stein_id'] <=> $b['stein_id']);
            $k = $akz[self::akzSchluessel(null, $q, '_objekt')] ?? null;
            $koord = $entity['aussagen']['P625'][0] ?? null;
            $aus[] = [
                'qid'         => $q,
                'label'       => self::label($entity),
                'beschreibung' => $entity['beschreibungen']['de'] ?? null,
                'inschrift'   => self::istWerte($entity, 'P1684')[0] ?? null,
                'p131'        => self::istWerte($entity, 'P131'),
                'koordinaten' => $koord ? ['lat' => $koord['lat'], 'lon' => $koord['lon']] : null,
                'vorschlaege' => array_slice($vorschlaege, 0, 3),
                'akzeptiert'  => $k ? ['id' => (int) $k['id'], 'begruendung' => $k['begruendung'], 'von' => $k['erstellt_von'], 'am' => $k['erstellt_am']] : null,
            ];
        }
        usort($aus, fn($a, $b) => strcmp($a['qid'], $b['qid']));
        return $aus;
    }

    // -------------------------------------------------------------------------
    // Zusammenfassung, Hinweise
    // -------------------------------------------------------------------------

    private function zusammenfassung(array $steine, array $nurWd): array
    {
        $z = [
            'gesamt' => count($steine), 'verknuepft' => 0, 'ok' => 0, 'unterschiede' => 0, 'probleme' => 0,
            'fehlt' => 0, 'fehlt_sicher' => 0, 'fehlt_moeglich' => 0, 'fehlt_ohne' => 0, 'anlegbar' => 0,
            'nur_wikidata' => 0, 'nur_wikidata_offen' => 0, 'akzeptiert' => 0,
        ];
        foreach ($steine as $s) {
            match ($s['kategorie']) {
                'ok'           => $z['ok']++,
                'unterschiede' => $z['unterschiede']++,
                'problem'      => $z['probleme']++,
                default        => null,
            };
            if ($s['kategorie'] === 'fehlt') {
                $z['fehlt']++;
                $z['fehlt_' . $s['fehlt_art']]++;
                if ($s['fehlt_art'] === 'ohne' && $s['anlage_qs'] !== null) {
                    $z['anlegbar']++;
                }
            } else {
                $z['verknuepft']++;
            }
            foreach ($s['felder'] as $f) {
                if ($f['status'] === 'akzeptiert') {
                    $z['akzeptiert']++;
                }
            }
        }
        $z['nur_wikidata']       = count($nurWd);
        $z['nur_wikidata_offen'] = count(array_filter($nurWd, fn($o) => $o['akzeptiert'] === null));
        return $z;
    }

    /** Anzahl Steine mit Unterschied je Feldschlüssel (für den Feldfilter) */
    private function feldZaehler(array $steine): array
    {
        $z = [];
        foreach ($steine as $s) {
            foreach ($s['felder'] as $f) {
                if (in_array($f['status'], self::UNTERSCHIED, true)) {
                    $z[$f['s']] = ($z[$f['s']] ?? 0) + 1;
                }
            }
        }
        ksort($z);
        return $z;
    }

    /** Bekannte Objekte, falls Wikidata (noch) kein Label geliefert hat */
    private const BEKANNT = [
        'Q183'      => 'Deutschland',
        'Q26703203' => 'Stolperstein',
        'Q43638585' => 'Stolperschwelle',
        'Q314003'   => 'Stolpersteine (Projekt)',
        'Q195796'   => 'Gunter Demnig',
        'Q39782'    => 'Messing',
        'Q3010369'  => 'Einweihung',
    ];

    /**
     * Lesbare Namen aller QIDs, die in Soll/Ist der Felder vorkommen (für Tooltip/Hinweis in der Oberfläche).
     * Reihenfolge: DB (Straße, Stadtteil, Liste, Stadt) → geladene Objekte → Labels der Verweise → feste Liste.
     *
     * @return array<string, string>
     */
    private function bezeichnungen(array $steine, array $nurWd, array $entities, array $labels, array $listen): array
    {
        $gesucht = [];
        $sammeln = function (mixed $w) use (&$gesucht): void {
            if (is_string($w) && preg_match_all('/\bQ\d+\b/', $w, $m)) {
                foreach ($m[0] as $q) {
                    $gesucht[$q] = true;
                }
            }
        };
        foreach ($steine as $s) {
            foreach ($s['felder'] as $f) {
                $sammeln($f['soll'] ?? null);
                foreach ($f['ist'] ?? [] as $w) {
                    $sammeln($w);
                }
            }
        }
        foreach ($nurWd as $o) {
            foreach ($o['p131'] ?? [] as $q) {
                $sammeln($q);
            }
        }

        $db = [];
        foreach ($this->pdo->query("SELECT wikidata_id, name FROM strassen WHERE wikidata_id IS NOT NULL AND wikidata_id <> ''") as $r) {
            $db[self::qid($r['wikidata_id'])] = $r['name'];
        }
        foreach ($this->pdo->query("SELECT wikidata_id, name FROM staedte WHERE wikidata_id IS NOT NULL AND wikidata_id <> ''") as $r) {
            $db[self::qid($r['wikidata_id'])] = $r['name'];
        }
        foreach ($this->pdo->query("SELECT wikidata_id, name FROM stadtteile WHERE wikidata_id IS NOT NULL AND wikidata_id <> ''") as $r) {
            $db[self::qid($r['wikidata_id'])] = $r['name'];
        }
        foreach ($listen as $q => $l) {
            $db[$q] = $l['lemma'] ?: ('Stolpersteinliste ' . $l['name']);
        }
        unset($db['']);

        $aus = [];
        foreach (array_keys($gesucht) as $q) {
            $name = $db[$q] ?? (isset($entities[$q]) ? self::label($entities[$q]) : null) ?? $labels[$q] ?? self::BEKANNT[$q] ?? null;
            if ($name !== null && $name !== '') {
                $aus[$q] = $name;
            }
        }
        ksort($aus);
        return $aus;
    }

    /** Personen-QIDs (aus DB und P547) mit Label und Lebensdaten für die Anzeige */
    private function personenInfo(array $steine, array $entities): array
    {
        $aus = [];
        foreach ($steine as $s) {
            $qids = [$s['person_qid']];
            foreach ($s['felder'] as $f) {
                if ($f['s'] === 'P547') {
                    foreach ($f['ist'] ?? [] as $w) {
                        $qids[] = $w;
                    }
                }
            }
            foreach (array_filter($qids) as $q) {
                if (isset($entities[$q]) && !isset($aus[$q])) {
                    $aus[$q] = self::personKurz($entities[$q]);
                }
            }
        }
        ksort($aus);
        return $aus;
    }

    private static function personKurz(array $e): array
    {
        $datum = function (string $p) use ($e): ?string {
            $a = $e['aussagen'][$p][0] ?? null;
            return $a && $a['t'] === 'time' ? self::datumAusZeit($a['v'], $a['p'], min(11, (int) $a['p'])) : null;
        };
        return ['label' => self::label($e), 'geboren' => $datum('P569'), 'gestorben' => $datum('P570')];
    }

    /** Listen-QIDs gegen den dewiki-Sitelink prüfen */
    private function listenHinweise(array $listen, array $entities, array $redirects): array
    {
        $aus = [];
        foreach ($listen as $q => $l) {
            $e = $entities[$redirects[$q] ?? $q] ?? null;
            if ($e === null) {
                $aus[] = "Stadtteil {$l['name']}: Listenobjekt {$q} nicht gefunden.";
            } elseif (($redirects[$q] ?? $q) !== $q) {
                $aus[] = "Stadtteil {$l['name']}: Listenobjekt {$q} ist eine Weiterleitung auf {$redirects[$q]}.";
            } elseif (($e['dewiki'] ?? null) !== $l['lemma']) {
                $aus[] = "Stadtteil {$l['name']}: Listenobjekt {$q} verlinkt „" . ($e['dewiki'] ?? '–') . "“, gepflegt ist „" . ($l['lemma'] ?? '–') . '“.';
            }
        }
        return $aus;
    }

    // =========================================================================
    // Hilfsfunktionen (Normalisierung, Anzeige)
    // =========================================================================

    /** QID normalisiert („q123 “ → „Q123“), ungültig → '' */
    public static function qid(?string $q): string
    {
        $q = strtoupper(trim((string) $q));
        return preg_match('/^Q\d+$/', $q) ? $q : '';
    }

    /** Leerraum vereinheitlichen */
    public static function text(string $t): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $t)));
    }

    /** Adresse vergleichbar: klein, „Str.“/„Strasse“ = „Straße“, „115 a“ = „115a“, Leerraum vereinheitlicht */
    public static function adresse(string $t): string
    {
        $t = mb_strtolower(self::text(strtr($t, ['–' => '-', '—' => '-'])), 'UTF-8');
        $t = (string) preg_replace('/str(\.|asse\b)/u', 'straße', $t);
        $t = (string) preg_replace('/(\d)\s+(\p{L})\b/u', '$1$2', $t);
        return (string) preg_replace('/\s*-\s*/u', '-', $t);
    }

    /**
     * Steht die Adresse (Straße Nr) im Text, mit Wortgrenzen? Erlaubt Zusätze wie „, Vorderseite“ oder
     * „, 39104 Magdeburg“; „Breiter Weg 11“ passt nicht zu „Breiter Weg 115“.
     */
    public static function adresseEnthalten(string $text, string $adresse): bool
    {
        $a = self::adresse($adresse);
        if ($a === '') {
            return false;
        }
        return (bool) preg_match('/(?<![\p{L}\p{N}])' . preg_quote($a, '/') . '(?![\p{L}\p{N}])/u', self::adresse($text));
    }

    /** Inschrift vergleichbar: Umbrüche, Leerzeichen, typografische Zeichen, Groß-/Kleinschreibung */
    public static function inschrift(string $t): string
    {
        $t = strtr($t, [
            '´' => "'", '`' => "'", '‘' => "'", '’' => "'", '‚' => "'",
            '„' => '"', '“' => '"', '”' => '"', '″' => '"', '–' => '-', '—' => '-',
        ]);
        return mb_strtolower(self::text($t), 'UTF-8');
    }

    /** Commons-Dateiname: ohne „File:“, „_“ = Leerzeichen, erster Buchstabe groß */
    public static function commons(string $t): string
    {
        $t = self::text(str_replace('_', ' ', rawurldecode($t)));
        $t = (string) preg_replace('/^(File|Datei|Image|Bild):/iu', '', $t);
        $t = (string) preg_replace('~^https?://commons\.wikimedia\.org/wiki/~i', '', $t);
        $t = (string) preg_replace('/^(File|Datei):/iu', '', $t);
        return $t === '' ? '' : mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
    }

    public static function url(string $t): string
    {
        $t = rawurldecode(trim($t));
        // Dokumente der Stadt Magdeburg: /PDF/Name.PDF?ObjSvrID=37&ObjID=41474… und
        // loadDocument.phtml?FID=37.41474.1 sind dieselbe Datei → Server- und Objektnummer zählen
        if (preg_match('~^https?://(www\.)?magdeburg\.de/~i', $t)) {
            if (preg_match('~[?&]FID=(\d+)\.(\d+)~i', $t, $m)
                || (preg_match('~[?&]ObjSvrID=(\d+)~i', $t, $s) && preg_match('~[?&]ObjID=(\d+)~i', $t, $o) && ($m = [0, $s[1], $o[1]]))) {
                return 'https://www.magdeburg.de/dokument/' . $m[1] . '.' . $m[2];
            }
        }
        $t = (string) preg_replace('~^http://~i', 'https://', $t);
        return str_replace(' ', '_', $t);
    }

    /** Suchtext für Namensvergleiche: klein, ohne Satzzeichen */
    private static function suchText(string $t): string
    {
        $t = mb_strtolower($t, 'UTF-8');
        $t = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
        return trim($t);
    }

    /** Werte einer Eigenschaft als Strings (Objekte als QID, Texte als Text) */
    public static function istWerte(array $entity, string $p): array
    {
        return array_values(array_map(fn($a) => (string) ($a['v'] ?? ''), $entity['aussagen'][$p] ?? []));
    }

    /** ISO-Zeitpunkt → „21.12.2026, 10:08“ (leer → „unbekannt“) */
    private static function datumAnzeige(string $iso): string
    {
        $t = $iso !== '' ? strtotime($iso) : false;
        return $t === false ? 'unbekannt' : date('d.m.Y, H:i', $t);
    }

    private static function label(array $e): ?string
    {
        return $e['labels']['de'] ?? ($e['labels']['en'] ?? null);
    }

    /** Wikidata-Zeit „+1942-11-25T00:00:00Z“ → ISO nach Genauigkeit (9 Jahr, 10 Monat, 11 Tag) */
    public static function datumAusZeit(string $zeit, int $praezision, int $ziel): ?string
    {
        if (!preg_match('/^[+-]?(\d{4,})-(\d{2})-(\d{2})/', $zeit, $m)) {
            return null;
        }
        $p = min($praezision, $ziel);
        return match (true) {
            $p >= 11 => "{$m[1]}-{$m[2]}-{$m[3]}",
            $p === 10 => "{$m[1]}-{$m[2]}",
            default   => $m[1],
        };
    }

    private static function datumGenauigkeit(string $iso): int
    {
        return match (strlen($iso)) {
            4 => 9,
            7 => 10,
            default => 11,
        };
    }

    private function anzeigeSoll(array $f, mixed $soll, array $quals): string
    {
        if ($soll === null) {
            return '';
        }
        $t = is_array($soll) ? self::zahl($soll['lat']) . '/' . self::zahl($soll['lon']) : (string) $soll;
        foreach ($quals as $q) {
            if ($q['wert'] !== null) {
                $t .= ' (' . $q['feld'] . ': ' . $q['wert'] . ')';
            }
        }
        return $t;
    }

    private function anzeigeIst(array $a): string
    {
        $t = match ($a['t'] ?? '') {
            'coord' => self::zahl($a['lat']) . '/' . self::zahl($a['lon']),
            'time'  => (string) self::datumAusZeit($a['v'], $a['p'], 11),
            default => (string) ($a['v'] ?? ''),
        };
        foreach ($a['q'] ?? [] as $p => $werte) {
            foreach ($werte as $w) {
                $wt = ($w['t'] ?? '') === 'time' ? self::datumAusZeit($w['v'], $w['p'], 11) : ($w['v'] ?? '');
                $t .= ' (' . $p . ': ' . $wt . ')';
            }
        }
        return $t;
    }

    /** Ist-Werte als ein String (sortiert) – so wird ein akzeptierter Unterschied gespeichert */
    public static function istRepr(array $ist): string
    {
        sort($ist);
        return implode(' ‖ ', $ist);
    }

    public static function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r  = 6371000;
        $dl = deg2rad($lat2 - $lat1);
        $dn = deg2rad($lon2 - $lon1);
        $a  = sin($dl / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dn / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
