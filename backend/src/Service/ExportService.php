<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\TemplateRepository;
use Stolpersteine\Website\Konfig;

class ExportService
{
    private PDO $pdo;
    private TemplateRepository $templateRepo;
    /** @var array{muster: string, lemma: array<string, string>}|null Straßennamen für strassenVerlinken() */
    private ?array $strassen = null;

    // Deutsche Monatsnamen für Datumsformatierung
    private const MONATE = [
        1  => 'Januar',   2  => 'Februar',  3  => 'März',
        4  => 'April',    5  => 'Mai',      6  => 'Juni',
        7  => 'Juli',     8  => 'August',   9  => 'September',
        10 => 'Oktober',  11 => 'November', 12 => 'Dezember',
    ];

    /** Gespeicherter Overpass-Stand (alle OSM-Knoten der Stadt), siehe osmStand() */
    private string $osmStandDatei;

    public function __construct(?string $osmStandDatei = null)
    {
        $this->pdo           = Database::connection();
        $this->templateRepo  = new TemplateRepository();
        $this->osmStandDatei = $osmStandDatei ?? Konfig::cacheDir() . '/osm/stand.json';
    }

    /**
     * Erzeugt den vollständigen Wikitext für eine Wikipedia-Seite eines Stadtteils.
     *
     * @return array{wikitext: string, stadtteil: string, wikipedia_name: string|null, anzahl: int}
     * @throws \InvalidArgumentException wenn kein Template oder Stadtteil gefunden
     */
    public function wikipedia(int $stadtteilId): array
    {
        // Stadtteil laden
        $stadtteil = $this->loadStadtteil($stadtteilId);
        if ($stadtteil === null) {
            throw new \InvalidArgumentException('Stadtteil nicht gefunden.');
        }

        // Templates laden
        $seitenTemplate = $this->templateRepo->findAktiv('wikipedia', 'seite');
        $zeilenTemplate = $this->templateRepo->findAktiv('wikipedia', 'zeile');

        if ($seitenTemplate === null) {
            Logger::get()->error('Wikipedia-Export fehlgeschlagen: Seitentemplate fehlt', [
                'stadtteil_id' => $stadtteilId,
            ]);
            throw new \RuntimeException('Kein aktives Wikipedia-Seitentemplate gefunden (name="seite", zielsystem="wikipedia").');
        }
        if ($zeilenTemplate === null) {
            Logger::get()->error('Wikipedia-Export fehlgeschlagen: Zeilentemplate fehlt', [
                'stadtteil_id' => $stadtteilId,
            ]);
            throw new \RuntimeException('Kein aktives Wikipedia-Zeilentemplate gefunden (name="zeile", zielsystem="wikipedia").');
        }

        // Alle Stolpersteine des Stadtteils laden (sortiert nach Nachname, Vorname)
        $steine = $this->loadSteineForStadtteil($stadtteilId);

        // Buchstaben-Inhaltsverzeichnis (wie in den Berliner Listen): Die erste Zeile je
        // Anfangsbuchstabe bekommt Anker=A, B, …; fehlende Buchstaben als {{Anker|…}} davor.
        [$zeilenAnker, $inhaltsverzeichnis] = $this->buchstabenVerzeichnis($steine);

        // Jede Zeile rendern
        $zeilen = [];
        foreach ($steine as $i => $stein) {
            $zeilen[] = $this->renderZeile($zeilenTemplate['inhalt'], $stein, $zeilenAnker[$i] ?? '');
        }
        $zeilenWikitext = implode("\n", $zeilen);

        // Stolperschwellen: eigener Abschnitt (leer ohne Schwelle → Export byte-gleich)
        $schwellen        = $this->loadSchwellenForStadtteil($stadtteilId);
        $schwellenWikitext = $this->renderSchwellenAbschnitt($schwellen);

        // Commons-Kategorie nur verwenden, wenn sie auf Commons existiert
        $commonsKategorie = $this->ermittleCommonsKategorie($stadtteil);

        // Seite rendern
        $wpStadtteil = $stadtteil['wikipedia_stadtteil'] ?? '';
        $seitenVars = [
            '[[SEITE.STADTTEIL]]'                   => $stadtteil['name'],
            '[[SEITE.STADTTEIL_SORTIERUNG]]'        => self::sortierschluessel($stadtteil['name']),
            '[[SEITE.STADTTEIL_WIKIDATA]]'          => $stadtteil['wikidata_id']              ?? '',
            '[[SEITE.STADTTEIL_WIKIPEDIA]]'         => $wpStadtteil,
            '[[SEITE.STADTTEIL_WIKIPEDIA_LINK]]'    => $wpStadtteil !== ''
                ? ($wpStadtteil === $stadtteil['name']
                    ? '[[' . $wpStadtteil . ']]'
                    : '[[' . $wpStadtteil . '|' . $stadtteil['name'] . ']]')
                : $stadtteil['name'],
            '[[SEITE.STOLPERSTEINE_WIKIPEDIA]]'     => $stadtteil['wikipedia_stolpersteine'] ?? '',
            '[[SEITE.ZEILEN]]'                      => $zeilenWikitext,
            '[[SEITE.ANZAHL_ZEILEN]]'               => (string) count($steine),
            '[[SEITE.INHALTSVERZEICHNIS]]'          => $inhaltsverzeichnis,
            '[[SEITE.ANZAHL_STOLPERSTEINE]]'        => count($steine) === 1
                ? 'einen Stolperstein'
                : count($steine) . ' Stolpersteine',
            '[[SEITE.COMMONS_KATEGORIE]]'           => $commonsKategorie ?? '',
            '[[SEITE.WEBLINKS]]'                    => $commonsKategorie !== null
                ? "== Weblinks ==\n{{Commonscat|" . $commonsKategorie . "}}\n\n"
                : '',
            '[[SEITE.SCHWELLEN]]'                   => $schwellenWikitext,
            '[[SEITE.SCHWELLEN_KATEGORIE]]'         => $schwellen !== []
                ? "\n[[Kategorie:Stolperschwellen in Deutschland|" . self::sortierschluessel(($stadtteil['stadt'] ?? 'Magdeburg') . '-' . $stadtteil['name']) . ']]'
                : '',
        ];
        $inhalt   = $this->wendeBedingungAn($seitenTemplate['inhalt'], 'WENN_MEHRERE', count($steine) > 1);
        $wikitext = strtr($inhalt, $seitenVars);

        Logger::get()->info('Wikipedia-Export erzeugt', [
            'stadtteil_id' => $stadtteilId,
            'stadtteil'    => $stadtteil['name'],
            'anzahl'       => count($steine),
            'schwellen'    => count($schwellen),
            'verzeichnis'  => $inhaltsverzeichnis !== '',
        ]);

        return [
            'wikitext'       => $wikitext,
            'stadtteil'      => $stadtteil['name'],
            'wikipedia_name' => $stadtteil['wikipedia_stolpersteine'],
            'anzahl'         => count($steine),
        ];
    }

    /**
     * Erzeugt lokalen Wikitext und holt den Live-Wikitext von Wikipedia zum Vergleich.
     *
     * @return array{lokal: string, live: string|null, seitenname: string, anzahl: int}
     */
    public function wikipediaDiff(int $stadtteilId): array
    {
        $result = $this->wikipedia($stadtteilId);
        $live   = $result['wikipedia_name']
            ? $this->fetchWikipediaLive($result['wikipedia_name'])
            : null;

        return [
            'lokal'      => $result['wikitext'],
            'live'       => $live,
            'seitenname' => $result['wikipedia_name'] ?? '',
            'anzahl'     => $result['anzahl'],
        ];
    }

    /**
     * Wertet einen Bedingungsblock [[NAME]]…[[/NAME]] im Template aus:
     * Ist die Bedingung erfüllt, bleibt der Inhalt stehen (nur die Markierungen
     * entfallen), sonst wird der ganze Block entfernt.
     */
    /**
     * Buchstaben-Inhaltsverzeichnis für eine nach Familienname sortierte Liste.
     *
     * Liefert je Zeilenindex den Anker (nur die erste Zeile eines Anfangsbuchstabens: „A“, „B“, …)
     * und den Wikitext für [[SEITE.INHALTSVERZEICHNIS]]: {{TOC}} (A–Z), davor {{Anker|…}} für
     * Buchstaben ohne Eintrag, damit jeder Link ein Ziel hat (Q, X, Y blendet {{TOC}} selbst aus),
     * gefolgt von einer Leerzeile.
     * Ab wie vielen Einträgen, steht in der Konfiguration „wikipedia_verzeichnis_ab“ (Verwaltung:
     * Website → Konfiguration). Darunter, oder wenn der Wert leer/0 ist, bleibt beides leer.
     *
     * @param list<array<string, mixed>> $steine
     * @return array{0: array<int, string>, 1: string}
     */
    private function buchstabenVerzeichnis(array $steine): array
    {
        $ab = (int) ($this->loadKonfigurationswert('wikipedia_verzeichnis_ab') ?? 0);
        if ($ab <= 0 || count($steine) < $ab) {
            return [[], ''];
        }

        $anker = [];
        foreach ($steine as $i => $stein) {
            $b = $this->anfangsbuchstabe((string) ($stein['nachname'] ?? ''));
            if ($b !== '' && !in_array($b, $anker, true)) {
                $anker[$i] = $b;
            }
        }

        $fehlend = array_values(array_diff(range('A', 'Z'), $anker));
        $toc     = '{{TOC';
        $anderen = [];
        foreach ($fehlend as $b) {
            if (in_array($b, ['Q', 'X', 'Y'], true)) {
                $toc .= ' |-' . $b . '=1';      // Vorlage:TOC kann diese drei ausblenden
            } else {
                $anderen[] = $b;
            }
        }
        $toc .= '}}';

        // Mit Leerzeile dahinter, damit das Template ohne Verzeichnis keine Leerzeilen erzeugt
        $wikitext = ($anderen !== [] ? '{{Anker|' . implode('|', $anderen) . "}}\n" : '') . $toc . "\n\n";
        return [$anker, $wikitext];
    }

    /** Erster Buchstabe A–Z eines Familiennamens, Umlaute/Akzente aufgelöst (Ä → A); sonst ''. */
    private function anfangsbuchstabe(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        $erster = mb_substr(\Normalizer::normalize($name, \Normalizer::FORM_D) ?: $name, 0, 1);
        $erster = strtoupper($erster);
        return preg_match('/^[A-Z]$/', $erster) ? $erster : '';
    }

    private function wendeBedingungAn(string $text, string $name, bool $bedingung): string
    {
        $muster = '/\[\[' . preg_quote($name, '/') . '\]\](.*?)\[\[\/' . preg_quote($name, '/') . '\]\]/s';
        return preg_replace($muster, $bedingung ? '$1' : '', $text) ?? $text;
    }

    /**
     * Abschnitt „Stolperschwellen“ der Stadtteilliste (Templates „schwellen_abschnitt“, „zeile_schwelle“).
     * Leer, wenn der Stadtteil keine freigegebene Schwelle hat.
     */
    private function renderSchwellenAbschnitt(array $schwellen): string
    {
        if ($schwellen === []) {
            return '';
        }
        $abschnitt = $this->templateRepo->findAktiv('wikipedia', 'schwellen_abschnitt');
        $zeile     = $this->templateRepo->findAktiv('wikipedia', 'zeile_schwelle');
        if ($abschnitt === null || $zeile === null) {
            Logger::get()->error('Wikipedia-Export: Schwellen-Templates fehlen', ['anzahl' => count($schwellen)]);
            throw new \RuntimeException('Kein aktives Wikipedia-Template „schwellen_abschnitt“ bzw. „zeile_schwelle“ gefunden.');
        }
        $zeilen = array_map(fn($s) => $this->renderZeile($zeile['inhalt'], $s), $schwellen);
        return strtr($abschnitt['inhalt'], [
            '[[SCHWELLEN.EINLEITUNG]]' => count($schwellen) === 1
                ? 'Neben den Stolpersteinen erinnert im Stadtteil eine [[Stolperschwelle]] an eine Gruppe von Menschen.'
                : 'Neben den Stolpersteinen erinnern im Stadtteil ' . count($schwellen) . ' [[Stolperschwelle|Stolperschwellen]] an Gruppen von Menschen.',
            '[[SCHWELLEN.ZEILEN]]'     => implode("\n", $zeilen),
            '[[SCHWELLEN.ANZAHL]]'     => (string) count($schwellen),
        ]);
    }

    /** Wikilink auf einen Artikel: [[Lemma]] bzw. [[Lemma|Text]]; ohne Lemma der Text */
    private static function wikilink(?string $lemma, string $text): string
    {
        $lemma = trim((string) $lemma);
        if ($lemma === '') {
            return $text;
        }
        return $lemma === $text ? '[[' . $text . ']]' : '[[' . $lemma . '|' . $text . ']]';
    }

    /** Platzhalter SCHWELLE.* einer Stolperschwelle (Wikipedia) */
    private function schwellenVars(array $s): array
    {
        $bezeichnung = trim((string) ($s['bezeichnung'] ?? ''));
        $personen    = array_map(function (array $p): string {
            $name = trim(($p['titel'] ? $p['titel'] . ' ' : '') . ($p['vorname'] ?? '') . ' ' . ($p['nachname'] ?? ''));
            return self::wikilink($p['wikipedia_name'] ?? null, $name) . (trim((string) $p['bemerkung']) !== '' ? ' (' . trim($p['bemerkung']) . ')' : '');
        }, $this->loadSchwellenPersonen((int) $s['id']));
        $beschreibung = trim((string) ($s['schwelle_beschreibung'] ?? ''));
        $beschreibung = $beschreibung !== '' ? $this->strassenVerlinken(Wikitext::wikipedia($beschreibung)) : '';
        $anzahl = (int) ($s['anzahl_personen'] ?? 0);
        $artikel = trim((string) ($s['schwelle_wikipedia_name'] ?? ''));

        // Anmerkungen-Spalte: Anzahl, Beschreibung, genannte Personen, Artikel zur Institution
        $anmerkungen = array_filter([
            $anzahl > 0 ? 'Erinnert an ' . $anzahl . ' Menschen.' : '',
            $beschreibung,
            $personen !== [] ? 'Genannt: ' . implode(', ', $personen) . '.' : '',
            $artikel !== '' ? 'Siehe auch: ' . self::wikilink($artikel, $bezeichnung) . '.' : '',
        ], fn($t) => $t !== '');

        return [
            '[[SCHWELLE.BEZEICHNUNG]]'      => $bezeichnung,
            '[[SCHWELLE.BEZEICHNUNG_LINK]]' => self::wikilink($artikel, $bezeichnung),
            '[[SCHWELLE.WIKIPEDIA_NAME]]'   => $artikel,
            '[[SCHWELLE.BESCHREIBUNG]]'     => $beschreibung,
            '[[SCHWELLE.ANZAHL]]'           => $anzahl > 0 ? (string) $anzahl : '',
            '[[SCHWELLE.PERSONEN]]'         => implode(', ', $personen),
            '[[SCHWELLE.ANMERKUNGEN]]'      => implode('<br />', $anmerkungen),
        ];
    }

    // =========================================================================
    // Wikipedia-Übersichtsseite (ganze Stadt) mit Stadtteiltabelle und Register
    // =========================================================================

    /**
     * Erzeugt den Wikitext der Übersichtsseite „Liste der Stolpersteine in <Stadt>“:
     * Stadtteiltabelle mit Zählung und Personenregister A–Z.
     * Gezählt und ins Register aufgenommen werden nur freigegebene Steine in
     * Stadtteilen mit eigener Wikipedia-Liste (nur dort gibt es Sprungziele).
     *
     * @return array{wikitext: string, wikipedia_name: string|null, anzahl: int, register_links: list<array>}
     */
    public function wikipediaUebersicht(): array
    {
        $tpl = [];
        foreach (['uebersicht', 'uebersicht_zeile', 'register_abschnitt', 'register_eintrag'] as $name) {
            $t = $this->templateRepo->findAktiv('wikipedia', $name);
            if ($t === null) {
                Logger::get()->error('Übersichts-Export fehlgeschlagen: Template fehlt', ['template' => $name]);
                throw new \RuntimeException('Kein aktives Wikipedia-Template „' . $name . '“ gefunden.');
            }
            $tpl[$name] = $t['inhalt'];
        }

        $seitenname = $this->loadKonfigurationswert('wikipedia_seite');
        $stadtteile = $this->loadStadtteileMitListe();
        $steine     = $this->loadAlleSteineFreigegeben();

        // Steine nach Stadtteil zählen; Steine ohne Stadtteil-Liste fallen heraus
        $zaehler = [];
        foreach ($stadtteile as $st) {
            $zaehler[(int) $st['id']] = ['steine' => 0, 'ohne_stein' => 0, 'schwellen' => 0];
        }
        foreach ($this->loadAlleSchwellenFreigegeben() as $schwelle) {
            if (isset($zaehler[(int) $schwelle['stadtteil_id']])) {
                $zaehler[(int) $schwelle['stadtteil_id']]['schwellen']++;
            }
        }
        $registerSteine = [];
        $ohneListe      = 0;
        foreach ($steine as $stein) {
            $stId = $stein['stadtteil_id'] !== null ? (int) $stein['stadtteil_id'] : null;
            if ($stId === null || !isset($zaehler[$stId])) {
                $ohneListe++;
                continue;
            }
            if (($stein['zustand'] ?? '') === 'kein_stein') {
                $zaehler[$stId]['ohne_stein']++;
            } else {
                $zaehler[$stId]['steine']++;
            }
            $registerSteine[] = $stein;
        }
        if ($ohneListe > 0) {
            Logger::get()->warning('Übersichts-Export: freigegebene Steine ohne Stadtteil-Liste nicht berücksichtigt', [
                'anzahl' => $ohneListe,
            ]);
        }

        // Stadtteiltabelle
        $zeilen     = [];
        $summeSteine = 0;
        $summeOhne   = 0;
        $summeSchwellen = 0;
        $listeVon    = [];
        foreach ($stadtteile as $st) {
            $z = $zaehler[(int) $st['id']];
            $summeSteine += $z['steine'];
            $summeOhne   += $z['ohne_stein'];
            $summeSchwellen += $z['schwellen'];
            $listeVon[(int) $st['id']] = $st['wikipedia_stolpersteine'];
            $zeilen[] = strtr($tpl['uebersicht_zeile'], [
                '[[STADTTEIL.NAME]]'              => $st['name'],
                '[[STADTTEIL.LISTE]]'             => $st['wikipedia_stolpersteine'],
                '[[STADTTEIL.LINK]]'              => '[[' . $st['wikipedia_stolpersteine'] . '|' . $st['name'] . ']]',
                '[[STADTTEIL.ANZAHL_STEINE]]'     => $this->zahlOderLeer($z['steine']),
                '[[STADTTEIL.ANZAHL_OHNE_STEIN]]' => $this->zahlOderLeer($z['ohne_stein']),
                // Link auf den Abschnitt „Stolperschwellen“ der Stadtteilliste
                '[[STADTTEIL.ANZAHL_SCHWELLEN]]'  => $z['schwellen'] > 0
                    ? '[[' . $st['wikipedia_stolpersteine'] . '#Stolperschwellen|' . $z['schwellen'] . ']]'
                    : '',
            ]);
        }

        // Register
        [$navigation, $register, $registerLinks] = $this->renderRegister(
            $registerSteine, $listeVon, $tpl['register_abschnitt'], $tpl['register_eintrag']
        );

        $wikitext = strtr($tpl['uebersicht'], [
            '[[UEBERSICHT.STADTTEIL_ZEILEN]]'     => implode("\n", $zeilen),
            '[[UEBERSICHT.ANZAHL_STEINE]]'        => (string) $summeSteine,
            '[[UEBERSICHT.ANZAHL_OHNE_STEIN]]'    => $this->zahlOderLeer($summeOhne),
            '[[UEBERSICHT.ANZAHL_SCHWELLEN]]'     => $this->zahlOderLeer($summeSchwellen),
            '[[UEBERSICHT.ANZAHL_PERSONEN]]'      => (string) count($registerSteine),
            '[[UEBERSICHT.REGISTER_NAVIGATION]]'  => $navigation,
            '[[UEBERSICHT.REGISTER]]'             => $register,
            '[[UEBERSICHT.SEITE]]'                => $seitenname ?? '',
            '[[UEBERSICHT.DATUM]]'                => $this->formatDatum(date('Y-m-d'), 'tag'),
        ]);

        Logger::get()->info('Wikipedia-Übersicht erzeugt', [
            'stadtteile' => count($stadtteile),
            'steine'     => $summeSteine,
            'ohne_stein' => $summeOhne,
            'schwellen'  => $summeSchwellen,
            'register'   => count($registerSteine),
        ]);

        return [
            'wikitext'       => $wikitext,
            'wikipedia_name' => $seitenname,
            'anzahl'         => count($registerSteine),
            'register_links' => $registerLinks,
        ];
    }

    /**
     * Lokal erzeugte Übersichtsseite und Live-Wikitext zum Vergleich.
     *
     * @return array{lokal: string, live: string|null, seitenname: string, anzahl: int}
     */
    public function wikipediaUebersichtDiff(): array
    {
        $result = $this->wikipediaUebersicht();
        $live   = $result['wikipedia_name']
            ? $this->fetchWikipediaLive($result['wikipedia_name'])
            : null;

        if ($live === null) {
            Logger::get()->warning('Übersichts-Diff: Live-Seite nicht abrufbar', [
                'seite' => $result['wikipedia_name'],
            ]);
        }

        return [
            'lokal'        => $result['wikitext'],
            'live'         => $live,
            'seitenname'   => $result['wikipedia_name'] ?? '',
            'anzahl'       => $result['anzahl'],
            'linkpruefung' => $this->pruefeRegisterLinks($result['register_links']),
        ];
    }

    /**
     * Prüft, ob die Register-Links auf den Live-Stadtteillisten ein Sprungziel finden.
     * Die Sprungziele werden aus dem Live-Wikitext berechnet, wie die Zeilenvorlage
     * sie setzt: Koordinaten-Beschriftung (Beschriftung bzw. „NameTitel Vorname Name“)
     * und Parameter Anker.
     *
     * @return array{gesamt: int, ok: int, fehlend: list<array>, seiten_fehlend: list<string>}
     */
    private function pruefeRegisterLinks(array $links): array
    {
        $listen = array_values(array_unique(array_column($links, 'liste')));
        $texte  = $this->fetchWikipediaLiveMehrere($listen);

        $anker = [];
        foreach ($texte as $titel => $text) {
            $anker[$titel] = $this->sprungzieleAusWikitext($text);
        }

        $fehlend = [];
        $ok      = 0;
        foreach ($links as $link) {
            $ziele = $anker[$link['liste']] ?? null;
            if ($ziele !== null && isset($ziele[$this->normalisiereAnker($link['anker'])])) {
                $ok++;
            } else {
                $fehlend[] = $link;
            }
        }
        $seitenFehlend = array_values(array_diff($listen, array_keys($texte)));

        Logger::get()->info('Register-Links geprüft', [
            'gesamt'         => count($links),
            'ok'             => $ok,
            'fehlend'        => count($fehlend),
            'seiten_fehlend' => $seitenFehlend,
        ]);

        return [
            'gesamt'         => count($links),
            'ok'             => $ok,
            'fehlend'        => $fehlend,
            'seiten_fehlend' => $seitenFehlend,
        ];
    }

    /**
     * Sammelt die Sprungziele aller {{Stolpersteinliste Tabellenzeile}} eines Wikitexts.
     *
     * @return array<string, true>  normalisierter Anker → true
     */
    private function sprungzieleAusWikitext(string $text): array
    {
        $ziele = [];
        $teile = preg_split('/\{\{\s*Stolpersteinliste[ _]Tabellenzeile\b/u', $text);
        array_shift($teile);
        foreach ($teile as $teil) {
            // Parameter bis zum Ende der Einbindung lesen; verschachtelte Vorlagen/Links mitzählen
            $tiefe = 0;
            $ende  = strlen($teil);
            for ($i = 0, $n = strlen($teil) - 1; $i < $n; $i++) {
                $zwei = $teil[$i] . $teil[$i + 1];
                if ($zwei === '{{' || $zwei === '[[') { $tiefe++; $i++; continue; }
                if ($zwei === '}}' || $zwei === ']]') {
                    if ($tiefe === 0 && $zwei === '}}') { $ende = $i; break; }
                    $tiefe--; $i++; continue;
                }
            }
            $inhalt = substr($teil, 0, $ende);
            // Verschachtelte Inhalte ausblenden, damit deren „|“ nicht als Trenner zählen
            $flach = preg_replace_callback('/\{\{.*?\}\}|\[\[.*?\]\]/su', fn($m) => str_repeat('x', strlen($m[0])), $inhalt);

            $param = [];
            $pos   = 0;
            foreach (explode('|', $flach) as $stueck) {
                $original = substr($inhalt, $pos, strlen($stueck));
                $pos     += strlen($stueck) + 1;
                if (preg_match('/^\s*([A-Za-zÄÖÜäöü]+)\s*=(.*)$/su', $original, $m)) {
                    $param[$m[1]] = trim($m[2]);
                }
            }

            $beschriftung = ($param['Beschriftung'] ?? '') !== ''
                ? $param['Beschriftung']
                : ($param['NameTitel'] ?? '') . ' ' . ($param['Vorname'] ?? '') . ' ' . ($param['Name'] ?? '');
            $ziele[$this->normalisiereAnker($beschriftung)] = true;
            if (($param['Anker'] ?? '') !== '') {
                $ziele[$this->normalisiereAnker($param['Anker'])] = true;
            }
        }
        return $ziele;
    }

    /** Anker vergleichbar machen: Unterstriche/Leerraum zu einem Leerzeichen, &nbsp; auflösen. */
    private function normalisiereAnker(string $anker): string
    {
        $anker = html_entity_decode($anker, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s_\x{00A0}]+/u', ' ', $anker));
    }

    /**
     * Holt den Live-Wikitext mehrerer Seiten in einer Abfrage (max. 50 Titel je Anfrage).
     *
     * @return array<string, string>  Titel → Wikitext (nur gefundene Seiten)
     */
    protected function fetchWikipediaLiveMehrere(array $titel): array
    {
        $ergebnis = [];
        foreach (array_chunk($titel, 50) as $teil) {
            $url = 'https://de.wikipedia.org/w/api.php?' . http_build_query([
                'action'        => 'query',
                'prop'          => 'revisions',
                'titles'        => implode('|', $teil),
                'rvprop'        => 'content',
                'rvslots'       => 'main',
                'format'        => 'json',
                'formatversion' => 2,
                'maxage'        => 0,
                'smaxage'       => 0,
                'requestid'     => bin2hex(random_bytes(6)),
            ]);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_HTTPHEADER     => [
                    'User-Agent: Stolpersteine-Verwaltung/1.0 (https://github.com/stolpersteine)',
                    'Accept: application/json',
                ],
            ]);
            $body = curl_exec($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($body === false || $http !== 200) {
                Logger::get()->warning('Live-Wikitext mehrerer Seiten nicht abrufbar', [
                    'http'   => $http,
                    'seiten' => count($teil),
                ]);
                continue;
            }

            $data = json_decode($body, true);
            // Titel-Normalisierungen der API (z. B. Unterstriche) zurückübersetzen
            $zurueck = [];
            foreach ($data['query']['normalized'] ?? [] as $n) {
                $zurueck[$n['to']] = $n['from'];
            }
            foreach ($data['query']['pages'] ?? [] as $page) {
                if (isset($page['missing'])) {
                    continue;
                }
                $inhalt = $page['revisions'][0]['slots']['main']['content'] ?? null;
                if ($inhalt !== null) {
                    $ergebnis[$zurueck[$page['title']] ?? $page['title']] = $inhalt;
                }
            }
        }
        Logger::get()->debug('Live-Wikitext mehrerer Seiten geladen', [
            'angefragt' => count($titel),
            'gefunden'  => count($ergebnis),
        ]);
        return $ergebnis;
    }

    /**
     * Baut Buchstaben-Navigation und Register-Abschnitte.
     * Sprungziel ist die Koordinaten-Beschriftung der Zeilenvorlage
     * („NameTitel Vorname Name“), die Wikipedia als Anker setzt.
     *
     * @return array{0: string, 1: string, 2: list<array{name: string, stadtteil: string, liste: string, anker: string}>}
     */
    private function renderRegister(array $steine, array $listeVon, string $abschnittTpl, string $eintragTpl): array
    {
        $collator = new \Collator('de_DE');
        usort($steine, fn($a, $b) =>
            $collator->compare($a['nachname'] ?? '', $b['nachname'] ?? '')
            ?: $collator->compare($this->vornameMitTitel($a), $this->vornameMitTitel($b))
        );

        $gruppen = [];
        $links   = [];
        foreach ($steine as $stein) {
            $nachname = $stein['nachname'] ?? '';
            $anker    = trim(preg_replace('/\s+/u', ' ',
                ($stein['titel'] ?? '') . ' ' . ($stein['vorname'] ?? '') . ' ' . $nachname
            ));
            $anzeige  = trim($nachname . ', ' . $this->vornameMitTitel($stein), ', ');
            $liste    = $listeVon[(int) $stein['stadtteil_id']];

            $eintrag = strtr($eintragTpl, [
                '[[REGISTER.LINK]]'       => '[[' . $liste . '#' . $anker . '|' . $anzeige . ']]',
                '[[REGISTER.ANKER]]'      => $anker,
                '[[REGISTER.NAME]]'       => $anzeige,
                '[[PERSON.NACHNAME]]'     => $nachname,
                '[[PERSON.VORNAME]]'      => $stein['vorname']     ?? '',
                '[[PERSON.TITEL]]'        => $stein['titel']       ?? '',
                '[[PERSON.GEBURTSNAME]]'  => $stein['geburtsname'] ?? '',
                '[[STADTTEIL.NAME]]'      => $stein['stadtteil']   ?? '',
                '[[STADTTEIL.LISTE]]'     => $liste,
            ]);
            $gruppen[$this->registerBuchstabe($nachname)][] = $eintrag;
            $links[] = [
                'name'      => $anzeige,
                'stadtteil' => $stein['stadtteil'] ?? '',
                'liste'     => $liste,
                'anker'     => $anker,
            ];
        }

        // A–Z zuerst, Sonstiges („#“) am Ende
        uksort($gruppen, fn($a, $b) => ($a === '#') <=> ($b === '#') ?: strcmp($a, $b));

        $navigation = implode(' · ', array_map(
            fn($b) => '[[#' . $b . '|' . $b . ']]',
            array_keys($gruppen)
        ));
        $abschnitte = [];
        foreach ($gruppen as $buchstabe => $eintraege) {
            $abschnitte[] = strtr($abschnittTpl, [
                '[[REGISTER.BUCHSTABE]]' => $buchstabe,
                '[[REGISTER.EINTRAEGE]]' => implode("\n", $eintraege),
                '[[REGISTER.ANZAHL]]'    => (string) count($eintraege),
            ]);
        }

        return [$navigation, implode("\n\n", $abschnitte), $links];
    }

    /**
     * Anfangsbuchstabe für das Register: Umlaute/Akzente auf A–Z abgebildet, sonst „#“.
     */
    private function registerBuchstabe(string $nachname): string
    {
        $erstes = mb_substr(trim($nachname), 0, 1, 'UTF-8');
        $ascii  = \Transliterator::create('Any-Latin; Latin-ASCII; Upper()')?->transliterate($erstes) ?? $erstes;
        $b      = substr($ascii, 0, 1);
        return preg_match('/^[A-Z]$/', $b) ? $b : '#';
    }

    /**
     * Verlinkt im Wikitext einer Beschreibung die Straßen, die in der Straßentabelle ein
     * Wikipedia-Lemma haben („östlich Peterstraße 1“ → „östlich [[Peterstraße (Magdeburg)|Peterstraße]] 1“).
     * So muss niemand Straßenlinks in Beschreibungen von Hand pflegen.
     *  - nur ganze Namen; längere Namen haben Vorrang („Große Klosterstraße“ vor „Klosterstraße“)
     *  - vorhandene Links bleiben unangetastet und zählen als „schon verlinkt“
     *  - jede Straße höchstens einmal je Text (Wikipedia: einmal verlinken)
     *
     * @param list<string> $schonVerlinkt Straßennamen, die davor in derselben Zeile schon verlinkt sind
     */
    private function strassenVerlinken(string $text, array $schonVerlinkt = []): string
    {
        if ($text === '') {
            return $text;
        }
        if ($this->strassen === null) {
            $zeilen = $this->pdo->query('SELECT name, wikipedia_name FROM strassen WHERE name <> \'\'')->fetchAll();
            $namen  = array_unique(array_map(fn($z) => $z['name'], $zeilen));
            usort($namen, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $lemma = [];
            foreach ($zeilen as $z) {
                if (trim((string) $z['wikipedia_name']) !== '') {
                    $lemma[$z['name']] = trim($z['wikipedia_name']);
                }
            }
            $this->strassen = [
                'muster' => $namen === [] ? '' : '/(?<![\p{L}\p{N}-])(' . implode('|', array_map(fn($n) => preg_quote($n, '/'), $namen)) . ')(?![\p{L}\p{N}-])/u',
                'lemma'  => $lemma,
            ];
        }
        if ($this->strassen['muster'] === '' || $this->strassen['lemma'] === []) {
            return $text;
        }

        $verlinkt = array_fill_keys($schonVerlinkt, true);
        $teile    = preg_split('/(\[\[[^\[\]]+\]\])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        // Vorhandene Links: verlinkte Straßen merken, damit sie nicht doppelt verlinkt werden
        foreach ($teile as $teil) {
            if (str_starts_with($teil, '[[') && preg_match('/^\[\[([^|\]]+)(?:\|([^\]]*))?\]\]$/u', $teil, $m)) {
                $verlinkt[trim($m[2] ?? '') !== '' ? trim($m[2]) : trim($m[1])] = true;
                foreach ($this->strassen['lemma'] as $name => $lemma) {
                    if ($lemma === trim($m[1])) {
                        $verlinkt[$name] = true;
                    }
                }
            }
        }
        foreach ($teile as $i => $teil) {
            if (str_starts_with($teil, '[[')) {
                continue;
            }
            $teile[$i] = preg_replace_callback($this->strassen['muster'], function ($m) use (&$verlinkt) {
                $name  = $m[1];
                $lemma = $this->strassen['lemma'][$name] ?? null;
                if ($lemma === null || isset($verlinkt[$name])) {
                    return $name;
                }
                $verlinkt[$name] = true;
                return $lemma === $name ? '[[' . $name . ']]' : '[[' . $lemma . '|' . $name . ']]';
            }, $teil) ?? $teil;
        }
        return implode('', $teile);
    }

    /** Bindestrich zwischen zwei Zahlen („3-7“, „28 - 32“) durch Halbgeviertstrich ersetzen („3–7“). */
    private function bisStrich(string $text): string
    {
        return preg_replace('/(?<=\d)\s*-\s*(?=\d)/u', '–', $text);
    }

    /** Zahl als Text, 0 als leere Zelle. */
    private function zahlOderLeer(int $n): string
    {
        return $n > 0 ? (string) $n : '';
    }

    /**
     * Stadtteile mit eigener Wikipedia-Stolpersteinliste, alphabetisch.
     */
    private function loadStadtteileMitListe(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, name, wikipedia_stolpersteine
               FROM stadtteile
              WHERE COALESCE(wikipedia_stolpersteine, '') <> ''"
        );
        $rows = $stmt->fetchAll();
        $collator = new \Collator('de_DE');
        usort($rows, fn($a, $b) => $collator->compare($a['name'], $b['name']));
        return $rows;
    }

    // =========================================================================
    // OSM-Export & Diff
    // =========================================================================

    /**
     * Rendert pro Stein ein Tag-Set aus dem aktiven Tag-Mapping-Template.
     * Lädt nur freigegeben-Steine des Stadtteils (oder aller Stadtteile bei null).
     *
     * @return array{steine: list<array>, stadtteil: string|null, anzahl: int}
     */
    public function osmExport(?int $stadtteilId): array
    {
        $mappings = $this->osmMappings('OSM-Export');

        // Steine, danach Stolperschwellen (memorial=stolperschwelle, eigenes Tag-Template)
        $steine = array_merge(
            $this->ohneGedenkeintraege($stadtteilId !== null
                ? $this->loadSteineForStadtteil($stadtteilId)
                : $this->loadAlleSteineFreigegeben()),
            $stadtteilId !== null
                ? $this->loadSchwellenForStadtteil($stadtteilId)
                : $this->loadAlleSchwellenFreigegeben()
        );

        $stadtteilName = null;
        if ($stadtteilId !== null) {
            $st = $this->loadStadtteil($stadtteilId);
            $stadtteilName = $st['name'] ?? null;
        }

        $result = [];
        foreach ($steine as $stein) {
            $result[] = $this->osmEintrag($stein, $mappings);
        }

        Logger::get()->info('OSM-Export erzeugt', [
            'stadtteil_id' => $stadtteilId,
            'stadtteil'    => $stadtteilName,
            'anzahl'       => count($result),
        ]);

        return [
            'steine'    => $result,
            'stadtteil' => $stadtteilName,
            'anzahl'    => count($result),
        ];
    }

    /**
     * Gespeicherter OSM-Stand: alle Knoten der Overpass-Abfrage (stadtweit) mit Ladezeitpunkt.
     * Ohne $neu aus der Datei, sonst (oder wenn es noch keinen Stand gibt) neu von Overpass.
     *
     * @return array{geladen_am: string, abfrage: string, knoten: list<array>}
     * @throws \RuntimeException bei Overpass-Fehler oder fehlendem Abfrage-Template
     */
    public function osmStand(bool $neu = false): array
    {
        if (!$neu && is_file($this->osmStandDatei)) {
            $stand = json_decode((string) file_get_contents($this->osmStandDatei), true);
            if (is_array($stand) && isset($stand['knoten']) && is_array($stand['knoten'])) {
                Logger::get()->debug('OSM-Stand aus Datei', ['geladen_am' => $stand['geladen_am'] ?? null, 'knoten' => count($stand['knoten'])]);
                return $stand;
            }
            Logger::get()->warning('OSM-Stand unlesbar, wird neu geladen', ['datei' => $this->osmStandDatei]);
        }

        $tplAbfrage = $this->templateRepo->findAktiv('osm', 'abfrage');
        if ($tplAbfrage === null) {
            Logger::get()->error('OSM-Stand: Abfrage-Template fehlt');
            throw new \RuntimeException('Kein aktives OSM-Abfrage-Template gefunden (name="abfrage", zielsystem="osm").');
        }
        $stadtName = $this->loadKonfigurationswert('stadt_name') ?? '';
        $abfrage   = strtr($tplAbfrage['inhalt'], ['[[STADT.NAME]]' => $stadtName]);
        $stand = ['geladen_am' => date('c'), 'abfrage' => $abfrage, 'knoten' => $this->fetchOverpass($abfrage)];

        $verzeichnis = dirname($this->osmStandDatei);
        if (!is_dir($verzeichnis)) {
            @mkdir($verzeichnis, 0775, true);
        }
        if (@file_put_contents($this->osmStandDatei, json_encode($stand, JSON_UNESCAPED_UNICODE)) === false) {
            Logger::get()->warning('OSM-Stand konnte nicht gespeichert werden', ['datei' => $this->osmStandDatei]);
        }
        Logger::get()->info('OSM-Stand von Overpass geladen', ['knoten' => count($stand['knoten'])]);
        return $stand;
    }

    /**
     * Abgleich der freigegebenen Steine und Schwellen mit dem gespeicherten OSM-Stand (stadtweit;
     * Stadtteil-, Kategorie- und Attributfilter macht die Verwaltung).
     *
     * Kategorien je Stein:
     *   neu      – keine osm_id, kein passender Knoten
     *   fehlend  – osm_id gesetzt, Knoten nicht im Stand (ggf. mit kandidat aus der Zuordnung über Wikidata/Name/Nähe)
     *   zuordnen – passender Knoten gefunden, aber osm_id noch nicht (so) in der DB
     *   abgleich – Knoten über osm_id gefunden; ob „geändert“ oder „ok“, entscheidet die Verwaltung je nach
     *              Umgang mit fremden Tags (geaenderte_attribute bzw. zusätzlich fremde_attribute)
     *
     * Vorübergehend ausgebaute Steine (Zustand „stein_fehlend“, ausgebaut = true) erwarten in OSM
     * disused:memorial statt memorial; die jeweils andere Variante zählt als Änderung. Ohne osm_id
     * und ohne passenden Knoten erscheinen sie nicht als „neu“.
     *
     * @throws \RuntimeException bei Overpass-Fehler oder fehlenden Templates
     */
    public function osmDiff(bool $neu = false): array
    {
        $mappings = $this->osmMappings('OSM-Abgleich');
        $stand    = $this->osmStand($neu);
        $osmNodes = $stand['knoten'];

        // ALLE Steine und Schwellen laden (alle Status) und Tags für jeden rendern
        $rohdaten = array_merge(
            $this->ohneGedenkeintraege($this->loadSteineAlleStatus()),
            $this->loadSteineQuery('', [], allStatus: true, typ: 'schwelle')
        );

        $alleSteineVerarbeitet = [];
        foreach ($rohdaten as $stein) {
            $alleSteineVerarbeitet[] = $this->osmEintrag($stein, $mappings, mitStatus: true);
        }

        $matching = $this->matchOsmNodes($alleSteineVerarbeitet, $osmNodes);
        $ergebnis = $this->buildOsmDiff($matching, $osmNodes, $mappings['ignorieren']);
        $ergebnis['stand'] = ['geladen_am' => $stand['geladen_am'] ?? null, 'knoten' => count($osmNodes)];

        Logger::get()->debug('OSM-Abgleich berechnet', $ergebnis['zusammenfassung']);
        return $ergebnis;
    }

    /**
     * Aktive Tag-Templates: „tags“ für Steine, „tags_schwelle“ für Stolperschwellen.
     * Fehlt das Schwellen-Template, werden Schwellen nicht exportiert (Warnung im Log).
     *
     * @return array{stein: array<string,string>, schwelle: array<string,string>|null}
     */
    private function osmMappings(string $kontext): array
    {
        $tplTags = $this->templateRepo->findAktiv('osm', 'tags');
        if ($tplTags === null) {
            Logger::get()->error($kontext . ' fehlgeschlagen: Tags-Template fehlt');
            throw new \RuntimeException('Kein aktives OSM-Tags-Template gefunden (name="tags", zielsystem="osm").');
        }
        $stein = json_decode($tplTags['inhalt'], true);
        if (!is_array($stein)) {
            throw new \RuntimeException('OSM-Tags-Template enthält kein gültiges JSON.');
        }
        $schwelle = null;
        $tplSchwelle = $this->templateRepo->findAktiv('osm', 'tags_schwelle');
        if ($tplSchwelle !== null) {
            $schwelle = json_decode($tplSchwelle['inhalt'], true);
            if (!is_array($schwelle)) {
                throw new \RuntimeException('OSM-Tags-Template „tags_schwelle“ enthält kein gültiges JSON.');
            }
        }
        return ['stein' => $stein, 'schwelle' => $schwelle, 'ignorieren' => $this->osmIgnorierMuster()];
    }

    /**
     * Tags, die der Export nicht verwaltet (Template „ignorieren“: JSON-Liste, „*“ als Platzhalter,
     * z. B. "object:*"). Sie werden nie erzeugt, ihre OSM-Werte bleiben in der .osm-Datei erhalten
     * und zählen im Abgleich nicht als Unterschied. Ohne Template: keine.
     *
     * @return list<string> reguläre Ausdrücke
     */
    private function osmIgnorierMuster(): array
    {
        $tpl = $this->templateRepo->findAktiv('osm', 'ignorieren');
        if ($tpl === null) {
            return [];
        }
        $liste = json_decode($tpl['inhalt'], true);
        if (!is_array($liste) || !array_is_list($liste)) {
            throw new \RuntimeException('OSM-Template „ignorieren“ muss eine JSON-Liste von Tag-Namen sein.');
        }
        $muster = [];
        foreach ($liste as $eintrag) {
            $eintrag = trim((string) $eintrag);
            if ($eintrag !== '') {
                $muster[] = '/^' . str_replace('\\*', '.*', preg_quote($eintrag, '/')) . '$/u';
            }
        }
        return $muster;
    }

    /**
     * Gleicher Tag-Wert für den OSM-Abgleich. wikimedia_commons: „_“ und Leerzeichen sind für MediaWiki
     * gleich – ein Knoten wird nicht nur wegen der Schreibweise des Dateinamens geändert.
     */
    private static function osmWertGleich(string $tag, ?string $lokal, ?string $osm): bool
    {
        if ($lokal === $osm) {
            return true;
        }
        if ($tag !== 'wikimedia_commons' || $lokal === null || $osm === null) {
            return false;
        }
        $norm = fn(string $w): string => trim(preg_replace('/[_\s]+/u', ' ', $w));
        return $norm($lokal) === $norm($osm);
    }

    private function osmIgnoriert(string $tag, array $muster): bool
    {
        foreach ($muster as $m) {
            if (preg_match($m, $tag)) {
                return true;
            }
        }
        return false;
    }

    /** Ein Eintrag des OSM-Exports bzw. -Diffs: Tags aus dem Template passend zum Typ */
    private function osmEintrag(array $stein, array $mappings, bool $mitStatus = false): array
    {
        $istSchwelle = ($stein['typ'] ?? 'stein') === 'schwelle';
        $mapping     = $istSchwelle ? $mappings['schwelle'] : $mappings['stein'];
        if ($mapping === null) {
            Logger::get()->warning('OSM: Template „tags_schwelle“ fehlt, Schwelle ohne Tags', ['stein_id' => (int) $stein['id']]);
            $mapping = [];
        }
        $tags = [];
        foreach ($mapping as $tag => $platzhalter) {
            if ($this->osmIgnoriert((string) $tag, $mappings['ignorieren'] ?? [])) {
                continue;
            }
            $wert = $this->renderOsmWert((string) $platzhalter, $stein);
            if ($wert !== '') {
                $tags[$tag] = $wert;
            }
        }
        // Vorübergehend ausgebaut (Zustand „stein_fehlend“): in OSM mit Lebenszyklus-Präfix
        // (disused:memorial=…), damit Karten ihn nicht als vorhanden zeigen; historic bleibt
        if (($stein['zustand'] ?? '') === 'stein_fehlend' && isset($tags['memorial'])) {
            $umbenannt = [];
            foreach ($tags as $k => $v) {
                $umbenannt[$k === 'memorial' ? 'disused:memorial' : $k] = $v;
            }
            $tags = $umbenannt;
        }
        $eintrag = [
            'lokal_id'    => (int) $stein['id'],
            'person'      => $istSchwelle
                ? 'Stolperschwelle ' . trim((string) ($stein['bezeichnung'] ?? ''))
                : trim(($stein['nachname'] ?? '') . ', ' . $this->vornameMitTitel($stein)),
            'adresse'     => trim(($stein['strasse'] ?? '') . ' ' . ($stein['hausnummer'] ?? '')),
            'osm_id'      => $stein['osm_id'] ? (int) $stein['osm_id'] : null,
            'stadtteil'   => $stein['stadtteil'] ?? null,
        ];
        if ($mitStatus) {
            $eintrag['status']       = $stein['status'] ?? '';
            $eintrag['typ']          = $istSchwelle ? 'schwelle' : 'stein';
            $eintrag['stadtteil_id'] = isset($stein['stadtteil_id']) ? (int) $stein['stadtteil_id'] : null;
        }
        $eintrag['koordinaten'] = [
            'lat' => $stein['lat'] !== null ? (float) $stein['lat'] : null,
            'lon' => $stein['lon'] !== null ? (float) $stein['lon'] : null,
        ];
        $eintrag['tags'] = $tags;
        return $eintrag;
    }

    /** memorial-Tag mit und ohne Lebenszyklus-Präfix (vorhanden bzw. vorübergehend ausgebaut) */
    private const OSM_LEBENSZYKLUS = ['memorial', 'disused:memorial'];

    /** Art des Gedenkzeichens eines Tag-Satzes, auch bei ausgebauten (disused:memorial) */
    private static function osmMemorialTyp(array $tags): string
    {
        return (string) ($tags['memorial'] ?? $tags['disused:memorial'] ?? 'stolperstein');
    }

    /** Stein ist (laut Export-Tags) vorübergehend ausgebaut */
    private static function osmAusgebaut(array $eintrag): bool
    {
        return isset($eintrag['tags']['disused:memorial']) && !isset($eintrag['tags']['memorial']);
    }

    /**
     * OSM-Tags ohne die memorial-Varianten, die unser Export ersetzt: Setzen wir memorial, fällt
     * disused:memorial weg und umgekehrt (Wiederverlegung bzw. Ausbau).
     */
    private static function osmOhneErsetztenLebenszyklus(array $osmTags, array $unsere): array
    {
        if (!array_intersect_key($unsere, array_flip(self::OSM_LEBENSZYKLUS))) {
            return $osmTags;
        }
        foreach (self::OSM_LEBENSZYKLUS as $k) {
            if (!isset($unsere[$k])) {
                unset($osmTags[$k]);
            }
        }
        return $osmTags;
    }

    /**
     * Entfernt Gedenkeinträge (Zustand „kein_stein“): Ohne Stein gibt es nichts,
     * was in OSM als memorial=stolperstein erfasst werden dürfte.
     */
    private function ohneGedenkeintraege(array $steine): array
    {
        $gefiltert = array_values(array_filter($steine, fn($s) => ($s['zustand'] ?? '') !== 'kein_stein'));
        $anzahl    = count($steine) - count($gefiltert);
        if ($anzahl > 0) {
            Logger::get()->debug('OSM: Gedenkeinträge ohne Stein übersprungen', ['anzahl' => $anzahl]);
        }
        return $gefiltert;
    }

    /**
     * Generiert eine .osm XML-Datei (JOSM-kompatibel).
     *
     * $steinIds = null → alle freigegebenen Steine und Schwellen (Gesamtdatei), sonst nur diese
     * (nicht freigegebene und Gedenkeinträge werden übersprungen).
     *
     * Vorhandene Knoten (osm_id) werden vorher über die OSM-API geladen: JOSM braucht
     * deren aktuelle Version. Unsere Tags und Koordinaten ersetzen die OSM-Werte – entschieden wird
     * im Diff in JOSM. Fremde Tags (in OSM gesetzt, unser Export hat keinen Wert dafür) bleiben bei
     * $fremdeBehalten stehen, sonst fallen sie weg. Tags aus dem Template „ignorieren“ bleiben immer.
     * Ohne eigene Koordinaten bleibt die OSM-Position. action='modify' nur bei Änderung.
     * Gelöschte oder nicht vorhandene Knoten werden als neue Knoten ausgegeben.
     * Ausnahme: vorübergehend ausgebaute Steine (Zustand „stein_fehlend“) – ohne Knoten nichts anlegen.
     * Mit Knoten setzt die Datei disused:memorial und entfernt memorial (bei Wiederverlegung umgekehrt).
     *
     * @param list<int>|null $steinIds
     * @return array{xml: string, zaehler: array<string,int>, veraltet: int}
     *         veraltet = Knoten, deren aktuelle Version neuer ist als im gespeicherten OSM-Stand
     */
    public function osmDatei(?array $steinIds = null, bool $fremdeBehalten = true): array
    {
        $steine = $this->osmExport(null)['steine'];
        if ($steinIds !== null) {
            $gewuenscht = array_flip(array_map('intval', $steinIds));
            $steine = array_values(array_filter($steine, fn($s) => isset($gewuenscht[$s['lokal_id']])));
            $fehlen = array_values(array_diff(array_keys($gewuenscht), array_column($steine, 'lokal_id')));
            if ($fehlen) {
                Logger::get()->warning('OSM-Datei: Steine nicht freigegeben oder ohne Stein, übersprungen', ['stein_ids' => $fehlen]);
            }
        }
        $ignorieren = $this->osmIgnorierMuster();

        $osmIds = array_values(array_unique(array_filter(array_column($steine, 'osm_id'))));
        $vorhanden = $osmIds ? $this->fetchOsmNodes($osmIds) : [];
        $standVersionen = $this->osmStandVersionen();

        $xml  = "<?xml version='1.0' encoding='UTF-8'?>\n";
        $xml .= "<osm version='0.6' upload='true' generator='Stolpersteine-Verwaltungssystem'>\n";

        $negId = -1;
        $veraltet = 0;
        $zaehler = ['neu' => 0, 'geaendert' => 0, 'unveraendert' => 0, 'osm_fehlt' => 0, 'ohne_koordinaten' => 0, 'ausgebaut' => 0];
        foreach ($steine as $stein) {
            $osmNode = $stein['osm_id'] !== null ? ($vorhanden[$stein['osm_id']] ?? null) : null;

            if ($osmNode !== null) {
                if (isset($standVersionen[$osmNode['id']]) && $osmNode['version'] > $standVersionen[$osmNode['id']]) {
                    $veraltet++;
                }
                // Nur in der Schreibweise abweichende Werte (wikimedia_commons): OSM-Wert behalten
                foreach ($stein['tags'] as $k => $v) {
                    $osmV = $osmNode['tags'][$k] ?? null;
                    if ($osmV !== null && $osmV !== $v && self::osmWertGleich((string) $k, $v, $osmV)) {
                        $stein['tags'][$k] = $osmV;
                    }
                }
                $osmBasis = self::osmOhneErsetztenLebenszyklus($osmNode['tags'], $stein['tags']);
                if ($fremdeBehalten) {
                    $tags = $stein['tags'] + $osmBasis; // unsere Werte gewinnen, alles andere bleibt
                } else {
                    $tags = $stein['tags'];
                    foreach ($osmBasis as $k => $v) {
                        if ($this->osmIgnoriert((string) $k, $ignorieren)) {
                            $tags[$k] = $v;
                        }
                    }
                }
                $lat  = $stein['koordinaten']['lat'] ?? $osmNode['lat'];
                $lon  = $stein['koordinaten']['lon'] ?? $osmNode['lon'];
                ksort($tags);
                $osmTags = $osmNode['tags'];
                ksort($osmTags);
                $geaendert = $tags !== $osmTags
                    || sprintf('%.7f %.7f', $lat, $lon) !== sprintf('%.7f %.7f', $osmNode['lat'], $osmNode['lon']);
                $kopf = sprintf(
                    "  <node id='%d'%s version='%d' visible='true' lat='%.7f' lon='%.7f'>\n",
                    $osmNode['id'], $geaendert ? " action='modify'" : '', $osmNode['version'], $lat, $lon
                );
                $zaehler[$geaendert ? 'geaendert' : 'unveraendert']++;
            } else {
                $lat = $stein['koordinaten']['lat'];
                $lon = $stein['koordinaten']['lon'];
                if (self::osmAusgebaut($stein)) {
                    // Ausgebauter Stein ohne Knoten: nichts anzulegen, was es vor Ort nicht gibt
                    $zaehler['ausgebaut']++;
                    Logger::get()->info('OSM-Datei: ausgebauter Stein ohne Knoten übersprungen', [
                        'stein_id' => $stein['lokal_id'], 'osm_id' => $stein['osm_id'],
                    ]);
                    continue;
                }
                if ($lat === null || $lon === null) {
                    $zaehler['ohne_koordinaten']++;
                    continue; // Keine Koordinaten → überspringen
                }
                if ($stein['osm_id'] !== null) {
                    $zaehler['osm_fehlt']++;
                    Logger::get()->warning('OSM-Datei: Knoten in OSM nicht (mehr) vorhanden, wird neu angelegt', [
                        'stein_id' => $stein['lokal_id'], 'osm_id' => $stein['osm_id'],
                    ]);
                }
                $tags = $stein['tags'];
                $kopf = sprintf(
                    "  <node id='%d' action='modify' visible='true' lat='%.7f' lon='%.7f'>\n",
                    $negId--, $lat, $lon
                );
                $zaehler['neu']++;
            }

            $xml .= $kopf;
            foreach ($tags as $k => $v) {
                $xml .= sprintf(
                    "    <tag k='%s' v='%s'/>\n",
                    htmlspecialchars((string) $k, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                );
            }
            $xml .= "  </node>\n";
        }
        $xml .= "</osm>\n";

        Logger::get()->info('OSM-Datei erzeugt', [
            'auswahl'        => $steinIds !== null ? count($steinIds) : 'gesamt',
            'fremde_tags'    => $fremdeBehalten ? 'behalten' : 'entfernen',
            'veraltet'       => $veraltet,
        ] + $zaehler);

        return ['xml' => $xml, 'zaehler' => $zaehler, 'veraltet' => $veraltet];
    }

    /**
     * Knotenversionen aus dem gespeicherten OSM-Stand (ohne Netz; leer, wenn es keinen Stand gibt
     * oder er keine Versionen kennt).
     *
     * @return array<int, int>
     */
    private function osmStandVersionen(): array
    {
        if (!is_file($this->osmStandDatei)) {
            return [];
        }
        $stand = json_decode((string) file_get_contents($this->osmStandDatei), true);
        $versionen = [];
        foreach ((is_array($stand) ? ($stand['knoten'] ?? []) : []) as $k) {
            if (!empty($k['version'])) {
                $versionen[(int) $k['id']] = (int) $k['version'];
            }
        }
        return $versionen;
    }

    /**
     * Lädt Knoten über die OSM-API (aktuelle Version, Position, Tags).
     * Gelöschte Knoten fehlen im Ergebnis.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, version: int, lat: float, lon: float, tags: array<string,string>}>
     * @throws \RuntimeException bei Netzwerkfehler oder ungültiger Antwort
     */
    protected function fetchOsmNodes(array $ids): array
    {
        $ergebnis = [];
        foreach (array_chunk($ids, 200) as $teil) {
            [$http, $body] = $this->osmApiGet('nodes.json?nodes=' . implode(',', $teil));
            if ($http === 404) {
                // Mindestens eine ID existiert nicht → einzeln abrufen
                foreach ($teil as $id) {
                    [$h, $b] = $this->osmApiGet('node/' . $id . '.json');
                    if ($h === 404 || $h === 410) continue;
                    if ($h !== 200) {
                        throw new \RuntimeException("OSM-API antwortete mit HTTP $h (Knoten $id).");
                    }
                    $ergebnis += $this->parseOsmNodes($b);
                }
                continue;
            }
            if ($http !== 200) {
                throw new \RuntimeException("OSM-API antwortete mit HTTP $http.");
            }
            $ergebnis += $this->parseOsmNodes($body);
        }
        Logger::get()->debug('OSM-API: Knoten geladen', ['angefragt' => count($ids), 'gefunden' => count($ergebnis)]);
        return $ergebnis;
    }

    /** @return array{0: int, 1: string} HTTP-Status und Antwort */
    private function osmApiGet(string $pfad): array
    {
        $ch = curl_init('https://api.openstreetmap.org/api/0.6/' . $pfad);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => [
                'User-Agent: Stolpersteine-Verwaltung/1.0 (https://github.com/stolpersteine)',
                'Accept: application/json',
            ],
        ]);
        $body  = curl_exec($ch);
        $http  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno || $body === false) {
            Logger::get()->error('OSM-API nicht erreichbar', ['pfad' => $pfad, 'errno' => $errno]);
            throw new \RuntimeException('OSM-API nicht erreichbar (cURL-Fehler).');
        }
        return [(int) $http, (string) $body];
    }

    /** @return array<int, array{id: int, version: int, lat: float, lon: float, tags: array<string,string>}> */
    private function parseOsmNodes(string $body): array
    {
        $data = json_decode($body, true);
        if (!isset($data['elements']) || !is_array($data['elements'])) {
            throw new \RuntimeException('OSM-API-Antwort enthält kein "elements"-Feld.');
        }
        $nodes = [];
        foreach ($data['elements'] as $el) {
            if (($el['type'] ?? '') !== 'node' || ($el['visible'] ?? true) === false || !isset($el['lat'])) {
                continue; // gelöscht
            }
            $nodes[(int) $el['id']] = [
                'id'      => (int) $el['id'],
                'version' => (int) $el['version'],
                'lat'     => (float) $el['lat'],
                'lon'     => (float) $el['lon'],
                'tags'    => $el['tags'] ?? [],
            ];
        }
        return $nodes;
    }

    /** Overpass-Server in Reihenfolge; bei Störung (HTTP-Fehler, Laufzeitfehler, kein JSON) der nächste. */
    private const OVERPASS_SERVER = [
        'https://overpass-api.de/api/interpreter',
        'https://maps.mail.ru/osm/tools/overpass/api/interpreter',
    ];

    /**
     * POST an Overpass API, gibt Array von Nodes zurück.
     *
     * @return list<array{id: int, lat: float, lon: float, tags: array<string,string>}>
     * @throws \RuntimeException wenn kein Server eine gültige Antwort liefert
     */
    protected function fetchOverpass(string $query): array
    {
        // Overpass braucht für die Stadt oft 30–60 s: Ohne eigenes Limit bricht PHP bei
        // max_execution_time (Standard 30 s) mitten im Abruf ab – im Entwicklungsserver endet
        // dabei der ganze Prozess. Reicht für alle Server samt Timeout plus Auswertung.
        set_time_limit(count(self::OVERPASS_SERVER) * 90 + 30);
        $fehler = [];
        foreach (self::OVERPASS_SERVER as $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => 'data=' . urlencode($query),
                CURLOPT_TIMEOUT        => 90,
                CURLOPT_HTTPHEADER     => [
                    'User-Agent: Stolpersteine-Verwaltung/1.0 (https://github.com/stolpersteine)',
                ],
            ]);
            $body  = curl_exec($ch);
            $http  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            curl_close($ch);

            $host = parse_url($url, PHP_URL_HOST);
            $data = is_string($body) ? json_decode($body, true) : null;
            $remark = is_array($data) ? (string) ($data['remark'] ?? '') : '';
            if ($errno || $body === false) {
                $fehler[] = "$host: nicht erreichbar";
            } elseif ($http !== 200) {
                $fehler[] = "$host: HTTP $http";
            } elseif (!isset($data['elements']) || !is_array($data['elements'])) {
                $fehler[] = "$host: keine gültige Antwort";
            } elseif (stripos($remark, 'error') !== false) {
                $fehler[] = "$host: $remark";
            } else {
                if ($fehler) {
                    Logger::get()->warning('Overpass: Ausweichserver genutzt', ['server' => $host, 'fehler' => $fehler]);
                }
                $nodes = [];
                foreach ($data['elements'] as $el) {
                    if ($el['type'] !== 'node') continue;
                    $nodes[] = [
                        'id'      => (int) $el['id'],
                        'version' => (int) ($el['version'] ?? 0), // „out meta“; zeigt beim Download veraltete Stände
                        'lat'     => (float) $el['lat'],
                        'lon'     => (float) $el['lon'],
                        'tags'    => $el['tags'] ?? [],
                    ];
                }
                return $nodes;
            }
        }

        Logger::get()->error('Overpass: kein Server lieferte eine gültige Antwort', ['fehler' => $fehler]);
        throw new \RuntimeException('Overpass API nicht verfügbar (' . implode('; ', $fehler) . '). Bitte später erneut versuchen.');
    }

    /**
     * Matched lokale Steine gegen OSM-Nodes.
     * Pass 1: OSM-ID-Match (alle Status); danach für freigegebene Steine
     * Wikidata, Name+Ort und zuletzt der nächste Knoten (siehe unten)
     *
     * @param array $alleSteineVerarbeitet Vereinheitlichtes Array mit lokal_id, status, koordinaten, tags, …
     */
    private function matchOsmNodes(array $alleSteineVerarbeitet, array $osmNodes): array
    {
        $osmById = [];
        foreach ($osmNodes as $node) {
            $osmById[$node['id']] = $node;
        }
        $gematchteOsmIds   = [];
        $gematchteLokalIds = [];

        $gematchte             = [];
        $inOsmNichtFreigegeben = [];

        // Pass 1: OSM-ID-Match für alle Status
        foreach ($alleSteineVerarbeitet as $stein) {
            if (empty($stein['osm_id'])) continue;
            $osmId = (int) $stein['osm_id'];
            if (!isset($osmById[$osmId])) continue;

            $gematchteOsmIds[$osmId]               = true;
            $gematchteLokalIds[$stein['lokal_id']] = true;
            $osmNode = $osmById[$osmId];

            if ($stein['status'] !== 'freigegeben') {
                $inOsmNichtFreigegeben[] = [
                    'lokal'     => $stein,
                    'osm'       => $osmNode,
                    'match_typ' => 'osm_id',
                ];
            } else {
                $gematchte[] = [
                    'lokal'     => $stein,
                    'osm'       => $osmNode,
                    'match_typ' => 'osm_id',
                ];
            }
        }

        // Pass 2–4 nur für freigegebene Steine ohne bisherigen Match. Reihenfolge:
        //   2. wikidata-Tag gleich (sicher)
        //   3. name-Tag gleich und ≤ 15 m (sicher, wenn genau ein solcher Knoten)
        //   4. nächster Knoten ≤ 15 m (unsicher, nur einzeln übernehmen)
        $offen = function (array $stein) use (&$gematchteLokalIds): bool {
            return $stein['status'] === 'freigegeben' && !isset($gematchteLokalIds[$stein['lokal_id']]);
        };
        // Pass 2–4 ordnen nur Knoten desselben Typs zu (memorial=stolperstein bzw. stolperschwelle):
        // sonst „fände“ eine Schwelle den Stein daneben und umgekehrt
        // (mit oder ohne Präfix disused: – ein ausgebauter Stein findet auch seinen umgebauten Knoten)
        $gleicherTyp = fn(array $stein, array $node): bool =>
            self::osmMemorialTyp($node['tags']) === self::osmMemorialTyp($stein['tags']);
        $zuordnen = function (array $stein, array $node, string $typ) use (&$gematchte, &$gematchteOsmIds, &$gematchteLokalIds): void {
            $gematchteOsmIds[$node['id']]         = true;
            $gematchteLokalIds[$stein['lokal_id']] = true;
            $gematchte[] = ['lokal' => $stein, 'osm' => $node, 'match_typ' => $typ];
        };

        // Pass 2: Wikidata – nur wenn genau ein freier OSM-Knoten das Item trägt
        $osmByWikidata = [];
        foreach ($osmNodes as $node) {
            $qid = $node['tags']['wikidata'] ?? '';
            if ($qid !== '' && !isset($gematchteOsmIds[$node['id']])) {
                $osmByWikidata[$qid][] = $node;
            }
        }
        foreach ($alleSteineVerarbeitet as $stein) {
            if (!$offen($stein)) continue;
            $qid = $stein['tags']['wikidata'] ?? '';
            $kandidaten = $qid !== '' ? ($osmByWikidata[$qid] ?? []) : [];
            $kandidaten = array_values(array_filter($kandidaten, fn($n) => !isset($gematchteOsmIds[$n['id']]) && $gleicherTyp($stein, $n)));
            if (count($kandidaten) === 1) {
                $zuordnen($stein, $kandidaten[0], 'wikidata');
            }
        }

        // Pass 3: gleicher Name in der Nähe
        foreach ($alleSteineVerarbeitet as $stein) {
            if (!$offen($stein)) continue;
            $name = $stein['tags']['name'] ?? '';
            $lat  = $stein['koordinaten']['lat'];
            $lon  = $stein['koordinaten']['lon'];
            if ($name === '' || $lat === null || $lon === null) continue;

            $kandidaten = [];
            foreach ($osmNodes as $node) {
                if (isset($gematchteOsmIds[$node['id']])) continue;
                if (($node['tags']['name'] ?? '') !== $name || !$gleicherTyp($stein, $node)) continue;
                if ($this->haversine($lat, $lon, $node['lat'], $node['lon']) <= 15.0) {
                    $kandidaten[] = $node;
                }
            }
            if (count($kandidaten) === 1) {
                $zuordnen($stein, $kandidaten[0], 'name');
            }
        }

        // Pass 4: nächster freier Knoten im Umkreis (unsicher)
        foreach ($alleSteineVerarbeitet as $stein) {
            if (!$offen($stein)) continue;
            $lat = $stein['koordinaten']['lat'];
            $lon = $stein['koordinaten']['lon'];
            if ($lat === null || $lon === null) continue;

            $naechsterNode    = null;
            $naechsterAbstand = PHP_FLOAT_MAX;
            foreach ($osmNodes as $node) {
                if (isset($gematchteOsmIds[$node['id']]) || !$gleicherTyp($stein, $node)) continue;
                $abstand = $this->haversine($lat, $lon, $node['lat'], $node['lon']);
                if ($abstand < $naechsterAbstand) {
                    $naechsterAbstand = $abstand;
                    $naechsterNode    = $node;
                }
            }
            if ($naechsterNode !== null && $naechsterAbstand <= 15.0) {
                $zuordnen($stein, $naechsterNode, 'koordinaten');
            }
        }

        // Nur-lokal: freigegeben ohne Match
        $nurLokal = [];
        foreach ($alleSteineVerarbeitet as $stein) {
            if ($stein['status'] !== 'freigegeben') continue;
            if (!isset($gematchteLokalIds[$stein['lokal_id']])) {
                $nurLokal[] = $stein;
            }
        }

        // Nur-OSM: OSM-Nodes ohne Match
        $nurOsm = [];
        foreach ($osmNodes as $node) {
            if (!isset($gematchteOsmIds[$node['id']])) {
                $nurOsm[] = $node;
            }
        }

        return compact('gematchte', 'nurLokal', 'nurOsm', 'inOsmNichtFreigegeben');
    }

    /**
     * Baut die Abgleich-Struktur: je freigegebenem Stein ein Eintrag mit Kategorie, Tag-Vergleich
     * und den abweichenden bzw. fremden Attributen, dazu Knoten nur in OSM und Knoten an nicht
     * freigegebenen Steinen.
     */
    private function buildOsmDiff(array $matching, array $osmNodes, array $ignorieren = []): array
    {
        // Vergleich eines Steins mit einem Knoten (Tags, Position)
        $vergleich = function (array $lokalStein, array $osmNode) use ($ignorieren): array {
            $lokalLat = $lokalStein['koordinaten']['lat'];
            $lokalLon = $lokalStein['koordinaten']['lon'];
            $osmLat   = (float) $osmNode['lat'];
            $osmLon   = (float) $osmNode['lon'];
            $abstand  = ($lokalLat !== null && $lokalLon !== null)
                ? round($this->haversine($lokalLat, $lokalLon, $osmLat, $osmLon), 1)
                : null;

            // Position wie in der .osm-Datei: gleich auf 7 Nachkommastellen (ohne eigene: OSM bleibt)
            $lokalLatStr = $lokalLat !== null ? sprintf('%.7f', $lokalLat) : null;
            $lokalLonStr = $lokalLon !== null ? sprintf('%.7f', $lokalLon) : null;
            $osmLatStr   = sprintf('%.7f', $osmLat);
            $osmLonStr   = sprintf('%.7f', $osmLon);
            $latGleich   = $lokalLatStr === null || $lokalLatStr === $osmLatStr;
            $lonGleich   = $lokalLonStr === null || $lokalLonStr === $osmLonStr;

            $tagDiffs = [
                ['tag' => 'lat', 'lokal' => $lokalLatStr, 'osm' => $osmLatStr, 'in_lokal' => $lokalLatStr !== null,
                 'in_osm' => true, 'gleich' => $latGleich, 'abstand_m' => $abstand],
                ['tag' => 'lon', 'lokal' => $lokalLonStr, 'osm' => $osmLonStr, 'in_lokal' => $lokalLonStr !== null,
                 'in_osm' => true, 'gleich' => $lonGleich, 'abstand_m' => $abstand],
            ];
            $geaendert = (!$latGleich || !$lonGleich) ? ['position'] : [];
            $fremd     = [];

            $alleTags = array_unique(array_merge(array_keys($lokalStein['tags']), array_keys($osmNode['tags'])));
            sort($alleTags);
            foreach ($alleTags as $tag) {
                $tag       = (string) $tag;
                $lokalWert = $lokalStein['tags'][$tag] ?? null;
                $osmWert   = $osmNode['tags'][$tag] ?? null;
                $ignoriert = $this->osmIgnoriert($tag, $ignorieren);
                $gleich    = self::osmWertGleich($tag, $lokalWert, $osmWert);
                // fremd: in OSM gesetzt, unser Export hat keinen Wert dafür – außer der memorial-Variante,
                // die unser Export ersetzt (memorial ↔ disused:memorial): die ist eine echte Änderung
                $ersetzt   = in_array($tag, self::OSM_LEBENSZYKLUS, true)
                    && array_intersect_key($lokalStein['tags'], array_flip(self::OSM_LEBENSZYKLUS)) !== [];
                $istFremd  = !$ignoriert && $lokalWert === null && $osmWert !== null && !$ersetzt;
                if (!$gleich && !$ignoriert) {
                    if ($istFremd) {
                        $fremd[] = $tag;
                    } else {
                        $geaendert[] = $tag;
                    }
                }
                $tagDiffs[] = [
                    'tag'       => $tag,
                    'lokal'     => $lokalWert,
                    'osm'       => $osmWert,
                    'in_lokal'  => $lokalWert !== null,
                    'in_osm'    => $osmWert !== null,
                    'gleich'    => $gleich,
                    'ignoriert' => $ignoriert,
                    'fremd'     => $istFremd,
                ];
            }

            return [
                'koordinaten' => [
                    'lokal'     => ['lat' => $lokalLat, 'lon' => $lokalLon],
                    'osm'       => ['lat' => $osmLat,   'lon' => $osmLon],
                    'abstand_m' => $abstand,
                ],
                'tag_diffs'            => $tagDiffs,
                'geaenderte_attribute' => $geaendert,
                'fremde_attribute'     => $fremd,
            ];
        };

        // Grunddaten eines Steins (gleich für alle Kategorien)
        $basis = fn(array $stein, string $kategorie): array => [
            'lokal_id'     => $stein['lokal_id'],
            'typ'          => $stein['typ'] ?? 'stein',
            'person'       => $stein['person'],
            'adresse'      => $stein['adresse'],
            'stadtteil'    => $stein['stadtteil'],
            'stadtteil_id' => $stein['stadtteil_id'] ?? null,
            'status'       => $stein['status'],
            'osm_id_lokal' => $stein['osm_id'],
            'kategorie'    => $kategorie,
            'ohne_koordinaten' => $stein['koordinaten']['lat'] === null || $stein['koordinaten']['lon'] === null,
            'ausgebaut'    => self::osmAusgebaut($stein),
        ];

        $steine = [];
        $zaehler = ['neu' => 0, 'fehlend' => 0, 'zuordnen' => 0, 'abgleich' => 0];
        $treffer = ['osm_id' => 0, 'wikidata' => 0, 'name' => 0, 'koordinaten' => 0];
        $uebernehmbar = 0;

        foreach ($matching['gematchte'] as $paar) {
            $stein = $paar['lokal'];
            $typ   = $paar['match_typ'];
            $treffer[$typ] = ($treffer[$typ] ?? 0) + 1;
            $knoten = [
                'osm_id'    => $paar['osm']['id'],
                'match_typ' => $typ,
                // Zuordnung über Wikidata oder Name+Ort: sammelweise übernehmbar –
                // aber nicht, wenn der Stein schon eine (in OSM nicht gefundene) OSM-ID hat
                'sicher'    => in_array($typ, ['wikidata', 'name'], true) && $stein['osm_id'] === null,
            ] + $vergleich($stein, $paar['osm']);

            if ($typ === 'osm_id') {
                $eintrag = $basis($stein, 'abgleich') + $knoten;
            } elseif ($stein['osm_id'] !== null) {
                // Knoten der eigenen osm_id fehlt, an seiner Stelle wurde ein anderer gefunden
                $eintrag = $basis($stein, 'fehlend') + ['osm_id' => null, 'kandidat' => $knoten]
                    + ['koordinaten' => ['lokal' => $stein['koordinaten'], 'osm' => null, 'abstand_m' => null]];
            } else {
                $eintrag = $basis($stein, 'zuordnen') + $knoten;
                if ($knoten['sicher']) {
                    $uebernehmbar++;
                }
            }
            $zaehler[$eintrag['kategorie']]++;
            $steine[] = $eintrag;
        }

        foreach ($matching['nurLokal'] as $stein) {
            if ($stein['osm_id'] === null && self::osmAusgebaut($stein)) {
                continue; // ausgebaut und nie in OSM: gehört dort derzeit nicht hin
            }
            $kategorie = $stein['osm_id'] !== null ? 'fehlend' : 'neu';
            $zaehler[$kategorie]++;
            $steine[] = $basis($stein, $kategorie) + [
                'osm_id'      => null,
                'koordinaten' => ['lokal' => $stein['koordinaten'], 'osm' => null, 'abstand_m' => null],
                'tags'        => $stein['tags'],
            ];
        }

        // Stabile Reihenfolge: nach Name, dann ID
        usort($steine, fn($a, $b) => [mb_strtolower($a['person']), $a['lokal_id']] <=> [mb_strtolower($b['person']), $b['lokal_id']]);

        $nichtFreigegeben = [];
        foreach ($matching['inOsmNichtFreigegeben'] as $paar) {
            $nichtFreigegeben[] = $basis($paar['lokal'], 'nicht_freigegeben')
                + ['osm_id' => $paar['osm']['id'], 'match_typ' => $paar['match_typ']]
                + $vergleich($paar['lokal'], $paar['osm']);
        }

        return [
            'zusammenfassung' => [
                'gesamt'            => count($steine),
                'osm_knoten'        => count($osmNodes),
                'neu'               => $zaehler['neu'],
                'neu_ohne_koordinaten' => count(array_filter($steine, fn($s) => $s['kategorie'] === 'neu' && $s['ohne_koordinaten'])),
                'fehlend'           => $zaehler['fehlend'],
                'zuordnen'          => $zaehler['zuordnen'],
                'abgleich'          => $zaehler['abgleich'],
                'uebernehmbar'      => $uebernehmbar,
                'treffer'           => $treffer,
                'nur_osm'           => count($matching['nurOsm']),
                'nicht_freigegeben' => count($nichtFreigegeben),
            ],
            'steine'            => $steine,
            'nur_osm'           => $matching['nurOsm'],
            'nicht_freigegeben' => $nichtFreigegeben,
        ];
    }

    /**
     * Haversine-Distanz in Metern zwischen zwei Koordinaten.
     */
    private function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r  = 6371000; // Erdradius in Metern
        $p  = M_PI / 180;
        $a  = 0.5 - cos(($lat2 - $lat1) * $p) / 2
            + cos($lat1 * $p) * cos($lat2 * $p) * (1 - cos(($lon2 - $lon1) * $p)) / 2;
        return 2 * $r * asin(sqrt($a));
    }

    /**
     * Rendert einen einzelnen OSM-Tag-Wert mit Platzhaltern.
     */
    /** ISO-Datum nach Genauigkeit: „jahr“ → 1908, „monat“ → 1942-03, sonst 1942-03-15. */
    private static function datumIso(?string $iso, ?string $genauigkeit): string
    {
        if ($iso === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) || $m[1] === '0000') {
            return '';
        }
        return match ($genauigkeit) {
            'jahr'  => $m[1],
            'monat' => $m[1] . '-' . $m[2],
            default => $m[1] . '-' . $m[2] . '-' . $m[3],
        };
    }

    /**
     * Sortierschlüssel für Kategorien nach Hilfe:Kategorien (de.wikipedia): nur Grundbuchstaben,
     * ä/ö/ü → a/o/u, ß → ss, andere diakritische Zeichen entfernt („Brückfeld“ → „Bruckfeld“).
     */
    public static function sortierschluessel(string $text): string
    {
        $text = strtr($text, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ß' => 'ss', 'ẞ' => 'SS']);
        $zerlegt = \Normalizer::normalize($text, \Normalizer::FORM_D);
        return $zerlegt === false ? $text : (string) preg_replace('/\p{Mn}+/u', '', $zerlegt);
    }

    /**
     * Commons-Dateiname in der Schreibweise der Dateiseite (für den Wikipedia-Export):
     * ohne „File:“/„Datei:“, Prozentkodierung aufgelöst, „_“ → Leerzeichen, erster Buchstabe groß.
     * MediaWiki behandelt „_“ und Leerzeichen gleich, die Umwandlung verliert also nichts.
     */
    public static function commonsDateiname(string $datei): string
    {
        $datei = trim(preg_replace('/^(File|Datei):/i', '', trim($datei)));
        if (preg_match('/%[0-9A-Fa-f]{2}/', $datei)) {
            $dekodiert = rawurldecode($datei);
            if (mb_check_encoding($dekodiert, 'UTF-8')) {
                $datei = $dekodiert;
            }
        }
        $datei = trim(preg_replace('/[_\s]+/u', ' ', $datei));
        if ($datei === '') {
            return '';
        }
        return mb_strtoupper(mb_substr($datei, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($datei, 1, null, 'UTF-8');
    }

    /**
     * Link auf die Commons-Dateiseite, kodiert wie MediaWiki (wfUrlencode):
     * Leerzeichen → „_“, Sonderzeichen prozentkodiert, ( ) , : ; usw. bleiben stehen.
     */
    private static function commonsDateiUrl(string $datei): string
    {
        $datei = trim(preg_replace('/^(File|Datei):/i', '', trim($datei)));
        if ($datei === '') {
            return '';
        }
        $kodiert = str_ireplace(
            ['%3B', '%40', '%24', '%21', '%2A', '%28', '%29', '%2C', '%2F', '%7E', '%3A'],
            [';', '@', '$', '!', '*', '(', ')', ',', '/', '~', ':'],
            rawurlencode(str_replace(' ', '_', $datei))
        );
        return 'https://commons.wikimedia.org/wiki/File:' . $kodiert;
    }

    private function renderOsmWert(string $vorlage, array $stein): string
    {
        return self::renderVorlage($vorlage, $this->buildRenderVars($stein));
    }

    /**
     * Setzt Platzhalter ein (OSM-Tags, Wikidata-Felder). Enthält die Vorlage Platzhalter und sind
     * alle leer, ist das Ergebnis leer – sonst bliebe ein fester Vorsatz wie „File:“ allein stehen.
     */
    public static function renderVorlage(string $vorlage, array $vars): string
    {
        if (preg_match_all('/\[\[[A-Z0-9_.]+\]\]/', $vorlage, $m)) {
            $gefuellt = array_filter($m[0], fn($p) => trim((string) ($vars[$p] ?? '')) !== '');
            if ($gefuellt === []) {
                return '';
            }
        }
        return trim(strtr($vorlage, $vars));
    }

    /**
     * Alle Steine und Stolperschwellen (alle Status, ohne Gedenkeinträge „kein_stein“) mit den
     * Platzhalter-Variablen – Grundlage des Wikidata-Abgleichs.
     *
     * @return list<array{stein: array, vars: array<string,string>}>
     */
    public function steineFuerAbgleich(): array
    {
        $steine = array_merge(
            $this->ohneGedenkeintraege($this->loadSteineAlleStatus()),
            $this->loadSteineQuery('', [], allStatus: true, typ: 'schwelle')
        );
        // Personen mit mehreren Steinen im selben Stadtteil: Straße (ggf. mit Nr.) in die Beschreibung,
        // damit Label + Beschreibung je Sprache eindeutig bleiben (Wikidata-Regel)
        $gruppen = [];
        foreach ($steine as $s) {
            if (!empty($s['person_id'])) {
                $gruppen[$s['person_id'] . '|' . ($s['stadtteil'] ?? '')][] = $s;
            }
        }
        return array_map(function (array $s) use ($gruppen): array {
            $vars = $this->buildRenderVars($s);
            $zusatz = '';
            $gruppe = !empty($s['person_id']) ? $gruppen[$s['person_id'] . '|' . ($s['stadtteil'] ?? '')] : [];
            if (count($gruppe) > 1) {
                $strassen = array_count_values(array_map(fn($g) => (string) ($g['strasse'] ?? ''), $gruppe));
                $zusatz = ', ' . trim(($s['strasse'] ?? '')
                    . (($strassen[(string) ($s['strasse'] ?? '')] ?? 0) > 1 ? ' ' . ($s['hausnummer'] ?? '') : ''));
            }
            $vars['[[STEIN.ORTSZUSATZ]]'] = $zusatz;
            return ['stein' => $s, 'vars' => $vars];
        }, $steine);
    }

    /** Freitextfelder, in denen Wikitext (Wikilinks, <br />) stehen darf – nur Wikipedia bekommt ihn roh */
    private const WIKITEXT_FELDER = ['verlegeort_beschreibung', 'bemerkung_historisch', 'hinweis'];

    /**
     * Baut das vollständige Variablen-Array für Platzhalter-Substitution.
     * Wird von renderZeile() (Wikipedia, $wikitext = true) und renderOsmWert() genutzt.
     * Mit $wikitext werden Zeilenumbrüche in Freitextfeldern zu <br />, ohne zu reinem Text.
     */
    private function buildRenderVars(array $stein, bool $wikitext = false): array
    {
        // Wikipedia: Zeilenumbrüche → <br />; alle anderen Exporte: reiner Text
        foreach (self::WIKITEXT_FELDER as $feld) {
            if (isset($stein[$feld]) && $stein[$feld] !== '') {
                $stein[$feld] = $wikitext ? Wikitext::wikipedia($stein[$feld]) : Wikitext::klartext($stein[$feld]);
            }
        }

        return [
            '[[PERSON.TITEL]]'            => $stein['titel']                ?? '',
            '[[PERSON.VORNAME]]'          => $stein['vorname']              ?? '',
            '[[PERSON.NACHNAME]]'         => $stein['nachname']             ?? '',
            '[[PERSON.GEBURTSNAME]]'      => $stein['geburtsname']          ?? '',
            '[[PERSON.GEBURTSDATUM]]'     => $this->formatDatum($stein['geburtsdatum'], $stein['geburtsdatum_genauigkeit']),
            '[[PERSON.STERBEDATUM]]'      => $this->formatDatum($stein['sterbedatum'],  $stein['sterbedatum_genauigkeit']),
            // ISO nach Genauigkeit: 1908 / 1942-03 / 1942-03-15 (OSM person:date_of_*)
            '[[PERSON.GEBURTSDATUM_ISO]]' => self::datumIso($stein['geburtsdatum'] ?? null, $stein['geburtsdatum_genauigkeit'] ?? null),
            '[[PERSON.STERBEDATUM_ISO]]'  => self::datumIso($stein['sterbedatum'] ?? null,  $stein['sterbedatum_genauigkeit'] ?? null),
            // „Nachname, Vorname“ (OSM sorting_name)
            '[[PERSON.SORTIERNAME]]'      => implode(', ', array_filter(
                [trim((string) ($stein['nachname'] ?? '')), trim((string) ($stein['vorname'] ?? ''))],
                fn($t) => $t !== ''
            )),
            '[[PERSON.WIKIPEDIA_NAME]]'   => $stein['person_wikipedia_name'] ?? '',
            '[[PERSON.WIKIDATA_ID]]'      => $stein['wikidata_id_person']   ?? '',
            '[[PERSON.BIOGRAFIE_KURZ]]'   => $stein['biografie_kurz']       ?? '',
            '[[PERSON.NAME_VOLL]]'        => trim(
                ($stein['nachname'] ?? '') . ', ' . $this->vornameMitTitel($stein)
                . (($stein['geburtsname'] ?? '') !== '' ? ' geb. ' . $stein['geburtsname'] : '')
            ),
            '[[PERSON.NAME_VOLL_WIKIPEDIA]]' => (function() use ($stein): string {
                $nameVoll = trim(
                    ($stein['nachname'] ?? '') . ', ' . $this->vornameMitTitel($stein)
                    . (($stein['geburtsname'] ?? '') !== '' ? ' geb. ' . $stein['geburtsname'] : '')
                );
                $wpName = $stein['person_wikipedia_name'] ?? '';
                if ($wpName === '') return $nameVoll;
                if ($wpName === $nameVoll) return '[[' . $nameVoll . ']]';
                return '[[' . $wpName . '|' . $nameVoll . ']]';
            })(),
            // OSM-spezifisch: Titel Vorname Nachname – ohne Geburtsname, der steht in der Inschrift
            // (https://wiki.openstreetmap.org/wiki/DE:Stolpersteine: name = Name der Person)
            '[[PERSON.NAME_OSM]]'         => trim(
                $this->vornameMitTitel($stein) . ' ' . ($stein['nachname'] ?? '')
            ),
            // Titel Vorname Geburtsname – leer ohne Geburtsname (Wikidata-Alias)
            '[[PERSON.NAME_GEBURT]]'      => trim((string) ($stein['geburtsname'] ?? '')) === '' ? ''
                : trim($this->vornameMitTitel($stein) . ' ' . trim((string) $stein['geburtsname'])),

            '[[ORT.STRASSE]]'              => $stein['strasse']              ?? '',
            '[[ORT.STRASSE_WIKIPEDIA]]'    => $stein['strasse_wikipedia_name'] ?? '',
            '[[ORT.HAUSNUMMER]]'           => $stein['hausnummer']           ?? '',
            '[[ORT.STADTTEIL]]'            => $stein['stadtteil']            ?? '',
            // „Magdeburg-Altstadt“ wie in den Stadtteillisten; ohne Stadtteil nur die Stadt
            '[[ORT.STADT_STADTTEIL]]'      => implode('-', array_filter([trim((string) ($stein['stadt'] ?? '')), trim((string) ($stein['stadtteil'] ?? ''))], fn($t) => $t !== '')),
            // „Straße Hausnummer, Stadt“ (OSM memorial:addr), ohne Ortsbeschreibung
            '[[ORT.ADRESSE_KURZ]]'         => implode(', ', array_filter([
                trim(($stein['strasse'] ?? '') . ' ' . ($stein['hausnummer'] ?? '')),
                trim((string) ($stein['stadt'] ?? '')),
            ], fn($t) => $t !== '')),
            '[[ORT.STADT]]'               => $stein['stadt']               ?? '',
            // Wikidata-Objekte der Adresse und die Stolpersteinliste des Stadtteils (Wikidata-Abgleich)
            '[[ORT.STRASSE_WIKIDATA]]'          => $stein['strasse_wikidata']         ?? '',
            '[[ORT.STADTTEIL_WIKIDATA]]'        => $stein['stadtteil_wikidata']       ?? '',
            '[[ORT.STADT_WIKIDATA]]'            => $stein['stadt_wikidata']           ?? '',
            '[[ORT.STADTTEIL_LISTE_WIKIDATA]]'  => $stein['stadtteil_liste_wikidata'] ?? '',
            // Lemma der Liste als URL-Pfad: Leerzeichen → „_“, Umlaute bleiben (wie in der Adresszeile)
            '[[ORT.STADTTEIL_LISTE_URL]]'       => str_replace(' ', '_', trim((string) ($stein['stadtteil_liste'] ?? ''))),
            '[[ORT.PLZ]]'                  => $stein['plz']                  ?? '',
            '[[ORT.BEMERKUNG_HISTORISCH]]' => $stein['bemerkung_historisch'] ?? '',
            '[[ORT.BESCHREIBUNG]]'         => $wikitext
                ? $this->strassenVerlinken($stein['verlegeort_beschreibung'] ?? '')
                : ($stein['verlegeort_beschreibung'] ?? ''),
            // Foto des Verlegeorts (Hauptbild bzw. erstes Foto mit Commons-Datei)
            '[[ORT.FOTO]]'                 => $stein['ort_foto']            ?? '',
            '[[ORT.FOTO_AUTOR]]'           => $stein['ort_foto_autor']      ?? '',
            '[[ORT.FOTO_LIZENZ]]'          => $stein['ort_foto_lizenz']     ?? '',
            '[[ORT.FOTO_LIZENZ_URL]]'      => $stein['ort_foto_lizenz_url'] ?? '',
            '[[ORT.ADRESSE]]'              => trim(
                ($stein['strasse'] ?? '')
                . (($stein['hausnummer'] ?? '') !== '' ? ' ' . $stein['hausnummer'] : '')
                . (($stein['verlegeort_beschreibung'] ?? '') !== '' ? ', ' . $stein['verlegeort_beschreibung'] : '')
            ),
            '[[ORT.ADRESSE_WIKIPEDIA]]'    => (function() use ($stein, $wikitext): string {
                $strasse   = $stein['strasse'] ?? '';
                $wpName    = $stein['strasse_wikipedia_name'] ?? '';
                $hausnr    = ($stein['hausnummer'] ?? '') !== '' ? ' ' . $stein['hausnummer'] : '';
                $beschr    = $stein['verlegeort_beschreibung'] ?? '';
                if ($wikitext && $beschr !== '') {
                    // Hauptstraße ist schon verlinkt (falls Lemma) – in der Beschreibung nicht noch einmal
                    $beschr = $this->strassenVerlinken($beschr, $wpName !== '' ? [$strasse] : []);
                }
                $beschr    = $beschr !== '' ? ', ' . $beschr : '';
                if ($wpName === '') {
                    $strasseLink = $strasse;
                } elseif ($wpName === $strasse) {
                    $strasseLink = '[[' . $strasse . ']]';
                } else {
                    $strasseLink = '[[' . $wpName . '|' . $strasse . ']]';
                }
                return trim($strasseLink . $hausnr . $beschr);
            })(),

            '[[STEIN.HINWEIS]]'               => $stein['hinweis']              ?? '',
            '[[STEIN.VERLEGEDATUM]]'          => $this->formatDatumKurz($stein['verlegedatum']),
            '[[STEIN.VERLEGEDATUM_ISO]]'      => $stein['verlegedatum'] ?? '',
            '[[STEIN.INSCHRIFT]]'             => mb_strtoupper($stein['inschrift']  ?? '', 'UTF-8'),
            '[[STEIN.INSCHRIFT_BR]]'          => str_replace("\n", "<br />", mb_strtoupper($stein['inschrift'] ?? '', 'UTF-8')),
            // OSM-spezifisch: Inschrift wie in der DB, Zeilenumbrüche als " | "
            '[[STEIN.INSCHRIFT_ORIGINAL]]'    => str_replace("\n", ' | ', $stein['inschrift'] ?? ''),
            // OSM: Inschrift fortlaufend, Zeilen durch Leerzeichen getrennt
            '[[STEIN.INSCHRIFT_OSM]]'         => implode(' ', array_filter(
                array_map('trim', preg_split('/\R/u', (string) ($stein['inschrift'] ?? ''))),
                fn($z) => $z !== ''
            )),
            '[[STEIN.LAT]]'               => $stein['lat'] !== null ? rtrim(rtrim((string)$stein['lat'], '0'), '.') : '',
            '[[STEIN.LON]]'               => $stein['lon'] !== null ? rtrim(rtrim((string)$stein['lon'], '0'), '.') : '',
            '[[STEIN.WIKIMEDIA_COMMONS]]' => $stein['wikimedia_commons']    ?? '',
            '[[STEIN.WIKIMEDIA_COMMONS_URL]]' => self::commonsDateiUrl($stein['wikimedia_commons'] ?? ''),
            '[[STEIN.COMMONS_DATEI]]'     => self::commonsDateiname($stein['wikimedia_commons'] ?? ''),
            '[[STEIN.FOTO_AUTOR]]'        => $stein['foto_lizenz_autor']    ?? '',
            '[[STEIN.FOTO_LIZENZ]]'       => $stein['foto_lizenz_name']     ?? '',
            '[[STEIN.FOTO_LIZENZ_URL]]'   => $stein['foto_lizenz_url']      ?? '',
            '[[STEIN.WIKIDATA_ID]]'       => $stein['wikidata_id_stein']    ?? '',
            '[[STEIN.OSM_ID]]'            => $stein['osm_id'] !== null ? (string)$stein['osm_id'] : '',
            '[[STEIN.STATUS]]'            => $stein['status']               ?? '',
            '[[STEIN.ZUSTAND]]'           => $stein['zustand']              ?? '',

            // Stolperschwelle (OSM; im Wikipedia-Export ergänzt schwellenVars() weitere SCHWELLE.*)
            '[[SCHWELLE.BEZEICHNUNG]]'    => trim((string) ($stein['bezeichnung'] ?? '')),
            '[[SCHWELLE.WIKIPEDIA_NAME]]' => trim((string) ($stein['schwelle_wikipedia_name'] ?? '')),

            '[[DOK.URL]]'         => $stein['dok_url']                      ?? '',
            '[[DOK.DATEINAME]]'   => $stein['dok_dateiname']                ?? '',
            '[[DOK.LIZENZ]]'      => $stein['dok_lizenz']                   ?? '',
            '[[DOK.TYP_GROESSE]]' => $this->formatDokTypGroesse(
                $stein['dok_url']           ?? null,
                isset($stein['dok_groesse_bytes']) ? (int) $stein['dok_groesse_bytes'] : null
            ),
            '[[DOK.GROESSE_KB]]'  => $this->formatGroesseKb(
                isset($stein['dok_groesse_bytes']) ? (int) $stein['dok_groesse_bytes'] : null
            ),
        ];
    }

    /**
     * Ermittelt die Commons-Kategorie „Stolpersteine in <Stadt>-<Stadtteil>“
     * und prüft per Commons-API, ob sie existiert.
     * Gibt null zurück, wenn sie nicht existiert oder Commons nicht erreichbar ist.
     */
    protected function ermittleCommonsKategorie(array $stadtteil): ?string
    {
        $stadt = $stadtteil['stadt'] ?? '';
        if ($stadt === '') {
            Logger::get()->debug('Commons-Kategorie: Stadtteil ohne Stadt', ['stadtteil_id' => $stadtteil['id']]);
            return null;
        }
        $kategorie = 'Stolpersteine in ' . $stadt . '-' . $stadtteil['name'];

        $url = 'https://commons.wikimedia.org/w/api.php?' . http_build_query([
            'action' => 'query',
            'titles' => 'Category:' . $kategorie,
            'format' => 'json',
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => [
                'User-Agent: Stolpersteine-Verwaltung/1.0 (https://github.com/stolpersteine)',
                'Accept: application/json',
            ],
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($body === false || $http !== 200) {
            Logger::get()->warning('Commons-Kategorie konnte nicht geprüft werden', [
                'kategorie' => $kategorie,
                'http'      => $http,
            ]);
            return null;
        }

        $pages = json_decode($body, true)['query']['pages'] ?? [];
        $page  = reset($pages);
        $existiert = $page && !isset($page['missing']) && !isset($page['invalid']);

        Logger::get()->debug('Commons-Kategorie geprüft', [
            'kategorie' => $kategorie,
            'existiert' => $existiert,
        ]);

        return $existiert ? $kategorie : null;
    }

    /**
     * Holt den aktuellen Wikitext einer Wikipedia-Seite via REST-API.
     * Gibt null zurück wenn die Seite nicht gefunden wird oder ein Fehler auftritt.
     */
    protected function fetchWikipediaLive(string $seitenname): ?string
    {
        $url = 'https://de.wikipedia.org/w/api.php?' . http_build_query([
            'action'  => 'query',
            'prop'    => 'revisions',
            'titles'  => $seitenname,
            'rvprop'  => 'content',
            'rvslots' => 'main',
            'format'  => 'json',
            // Aktuellen Stand erzwingen: das Wikimedia-CDN hält gleiche Adressen sonst bis zu 1 h
            'maxage'    => 0,
            'smaxage'   => 0,
            'requestid' => bin2hex(random_bytes(6)),
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'User-Agent: Stolpersteine-Verwaltung/1.0 (https://github.com/stolpersteine)',
                'Accept: application/json',
            ],
        ]);
        $body = curl_exec($ch);
        $http  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $http !== 200) {
            return null;
        }

        $data  = json_decode($body, true);
        $pages = $data['query']['pages'] ?? [];
        $page  = reset($pages);

        if (!$page || isset($page['missing'])) {
            return null;
        }

        return $page['revisions'][0]['slots']['main']['*'] ?? null;
    }

    // -------------------------------------------------------------------------
    // Private Hilfsmethoden
    // -------------------------------------------------------------------------

    private function loadStadtteil(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT st.id, st.name, st.wikidata_id, st.wikipedia_stadtteil, st.wikipedia_stolpersteine,
                    sd.name AS stadt
               FROM stadtteile st
               LEFT JOIN staedte sd ON sd.id = st.stadt_id
              WHERE st.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function loadSteineForStadtteil(int $stadtteilId): array
    {
        return $this->loadSteineQuery('WHERE st.id = ? AND s.status = ?', [$stadtteilId, 'freigegeben']);
    }

    private function loadAlleSteineFreigegeben(): array
    {
        return $this->loadSteineQuery('WHERE s.status = ?', ['freigegeben']);
    }

    private function loadSchwellenForStadtteil(int $stadtteilId): array
    {
        return $this->loadSteineQuery('WHERE st.id = ? AND s.status = ?', [$stadtteilId, 'freigegeben'], typ: 'schwelle');
    }

    private function loadAlleSchwellenFreigegeben(): array
    {
        return $this->loadSteineQuery('WHERE s.status = ?', ['freigegeben'], typ: 'schwelle');
    }

    /** Personen, an die eine Schwelle erinnert (Reihenfolge wie in der Verwaltung) */
    private function loadSchwellenPersonen(int $schwelleId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.titel, p.vorname, p.nachname, p.wikipedia_name, sp.bemerkung
             FROM stolperstein_personen sp JOIN personen p ON p.id = sp.person_id
             WHERE sp.stolperstein_id = ? ORDER BY sp.reihenfolge, p.nachname, p.vorname'
        );
        $stmt->execute([$schwelleId]);
        return $stmt->fetchAll();
    }

    /**
     * Alle Steine (alle Status) der gesamten Stadt – für OSM-ID-Matching.
     */
    private function loadSteineAlleStatus(): array
    {
        return $this->loadSteineQuery('', [], allStatus: true);
    }

    /**
     * Steine (typ = stein, Standard) bzw. Stolperschwellen (typ = schwelle) mit allen Exportfeldern.
     * Schwellen haben keine Person: die Personenfelder sind dann leer, sortiert wird nach der Bezeichnung.
     */
    private function loadSteineQuery(string $where, array $params, bool $allStatus = false, string $typ = 'stein'): array
    {
        $where   = ($where === '' ? 'WHERE ' : $where . ' AND ') . 's.typ = ?';
        $params[] = $typ;
        $stmt = $this->pdo->prepare(
            'SELECT
                s.id,
                s.typ,
                s.bezeichnung,
                s.beschreibung                  AS schwelle_beschreibung,
                s.wikipedia_name                AS schwelle_wikipedia_name,
                s.anzahl_personen,
                s.person_id,
                p.titel,
                p.vorname,                      p.nachname,             p.geburtsname,
                p.geburtsdatum,                 p.geburtsdatum_genauigkeit,
                p.sterbedatum,                  p.sterbedatum_genauigkeit,
                p.wikipedia_name                AS person_wikipedia_name,
                p.wikidata_id_person,
                p.biografie_kurz,
                str.name                        AS strasse,
                str.wikipedia_name              AS strasse_wikipedia_name,
                str.wikidata_id                 AS strasse_wikidata,
                v.hausnummer_aktuell            AS hausnummer,
                s.verlegeort_id,
                st.id                           AS stadtteil_id,
                st.name                         AS stadtteil,
                st.wikidata_id                  AS stadtteil_wikidata,
                st.wikipedia_stolpersteine      AS stadtteil_liste,
                st.wikidata_liste               AS stadtteil_liste_wikidata,
                sta.name                        AS stadt,
                sta.wikidata_id                 AS stadt_wikidata,
                plz.plz,
                v.bemerkung_historisch,
                v.beschreibung          AS verlegeort_beschreibung,
                s.verlegedatum,
                s.inschrift,
                s.hinweis,
                COALESCE(s.lat_override, v.lat) AS lat,
                COALESCE(s.lon_override, v.lon) AS lon,
                s.wikimedia_commons,
                s.foto_lizenz_autor,
                s.foto_lizenz_name,
                s.foto_lizenz_url,
                s.wikidata_id_stein,
                s.osm_id,
                s.status,
                s.zustand,
                vf.wikimedia_commons    AS ort_foto,
                vf.foto_lizenz_autor    AS ort_foto_autor,
                vf.foto_lizenz_name     AS ort_foto_lizenz,
                vf.foto_lizenz_url      AS ort_foto_lizenz_url,
                dok.quelle_url          AS dok_url,
                dok.titel               AS dok_titel,
                dok.dateiname           AS dok_dateiname,
                dok.quelle              AS dok_lizenz,
                dok.typ                 AS dok_typ,
                dok.groesse_bytes       AS dok_groesse_bytes
             FROM stolpersteine s
             LEFT JOIN personen p  ON p.id  = s.person_id
             JOIN verlegeorte  v   ON v.id  = s.verlegeort_id
             LEFT JOIN adress_lokationen al  ON al.id  = v.adress_lokation_id
             LEFT JOIN strassen          str ON str.id = al.strasse_id
             LEFT JOIN stadtteile        st  ON st.id  = al.stadtteil_id
             LEFT JOIN staedte           sta ON sta.id = st.stadt_id
             LEFT JOIN plz                   ON plz.id = al.plz_id
             LEFT JOIN dokumente dok         ON dok.id = p.biografie_dokument_id
             -- Foto des Verlegeorts für [[ORT.FOTO*]]: Hauptbild, sonst erstes Foto – nur mit Commons-Datei
             LEFT JOIN verlegeort_fotos vf   ON vf.id = (
                 SELECT f2.id FROM verlegeort_fotos f2
                 WHERE f2.verlegeort_id = v.id AND f2.wikimedia_commons IS NOT NULL
                 ORDER BY f2.hauptbild DESC, f2.reihenfolge, f2.id
                 LIMIT 1)
             ' . $where . '
             ORDER BY p.nachname, p.vorname, s.bezeichnung'
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function loadKonfigurationswert(string $schluessel): ?string
    {
        $stmt = $this->pdo->prepare('SELECT wert FROM konfiguration WHERE schluessel = ?');
        $stmt->execute([$schluessel]);
        $row = $stmt->fetch();
        return $row ? $row['wert'] : null;
    }

    private function renderZeile(string $vorlage, array $stein, string $anker = ''): string
    {
        $vars = $this->buildRenderVars($stein, wikitext: true);
        $vars['[[STEIN.ANKER]]'] = $anker;
        if (($stein['typ'] ?? 'stein') === 'schwelle') {
            $vars += $this->schwellenVars($stein);
        }

        // Wikipedia-Typografie: Nummernbereiche im Ort mit Halbgeviertstrich („3–7“).
        // Nur hier, nicht in buildRenderVars(): OSM erwartet addr:housenumber=3-7.
        foreach (['[[ORT.ADRESSE]]', '[[ORT.ADRESSE_WIKIPEDIA]]', '[[ORT.HAUSNUMMER]]', '[[ORT.BESCHREIBUNG]]'] as $key) {
            $vars[$key] = $this->bisStrich($vars[$key]);
        }

        // Damalige Wohnadresse klein unter der Ortsangabe (Wunsch der AG Stolpersteine), vor dem Hinweis.
        // Beim Gedenkeintrag ohne Stein ersetzt der Hinweis sie mit der Ortsangabe (dort wäre es die
        // Adresse des Angehörigen).
        $damals = $this->bisStrich(trim($vars['[[ORT.BEMERKUNG_HISTORISCH]]']));
        $vars['[[ORT.ADRESSE_WIKIPEDIA_DAMALS]]'] = $vars['[[ORT.ADRESSE_WIKIPEDIA]]']
            . ($damals !== '' ? '<br /><small>damals ' . $damals . '</small>' : '');

        // Hinweis zum Eintrag (Wikitext): Beim Gedenkeintrag ohne Stein, der am Ort eines
        // Angehörigen geführt wird, ersetzt er die Ortsangabe („Kein Stein in Magdeburg …“),
        // sonst steht er nach einer Leerzeile dahinter (z. B. „Ein Stolperstein … liegt auch in Berlin“).
        $hinweis = Wikitext::wikipedia($stein['hinweis'] ?? null);
        if ($hinweis !== '') {
            foreach (['[[ORT.ADRESSE]]', '[[ORT.ADRESSE_WIKIPEDIA]]', '[[ORT.ADRESSE_WIKIPEDIA_DAMALS]]'] as $key) {
                $vars[$key] = ($stein['zustand'] ?? '') === 'kein_stein'
                    ? $hinweis
                    : $vars[$key] . ' <br /><br />' . $hinweis;
            }
        }

        // [[PERSON.BIOGRAFIE_LANG]] nur im Wikipedia-Kontext (aufwändige Berechnung)
        $vars['[[PERSON.BIOGRAFIE_LANG]]'] = $this->formatBiografieLang(
            $stein['biografie_kurz']  ?? null,
            $stein['dok_url']         ?? null,
            $stein['dok_titel']       ?? null,
            $stein['dok_dateiname']   ?? null,
            $stein['dok_lizenz']      ?? null,
            $stein['dok_typ']         ?? null,
            isset($stein['dok_groesse_bytes']) ? (int) $stein['dok_groesse_bytes'] : null
        );

        return strtr($vorlage, $vars);
    }

    /**
     * Formatiert Typ und Größe eines Dokuments: "(PDF; 173,1 kB)" oder "(PDF)"
     */
    private function formatDokTypGroesse(?string $url, ?int $bytes): string
    {
        if ($url === null) {
            return '';
        }
        $ext = strtoupper(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
        $typ = $ext !== '' ? $ext : 'PDF';

        $groesse = $this->formatGroesseKb($bytes);
        return $groesse !== '' ? '(' . $typ . '; ' . $groesse . ')' : '(' . $typ . ')';
    }

    /**
     * Formatiert Bytes als "173,1 kB" (deutsches Dezimalzeichen).
     */
    private function formatGroesseKb(?int $bytes): string
    {
        if ($bytes === null || $bytes <= 0) {
            return '';
        }
        return number_format($bytes / 1024.0, 1, ',', '.') . ' kB';
    }

    /**
     * Baut [[PERSON.BIOGRAFIE_LANG]]:
     * "Biografie: " + kurz + <br/><br/> (nur wenn beide) + [URL ''Titel''] (Quelle; TYP; Größe)
     */
    private function formatBiografieLang(
        ?string $kurz,
        ?string $url,
        ?string $titel,
        ?string $dateiname,
        ?string $quelle,
        ?string $typ,
        ?int    $bytes
    ): string {
        $kurz = ($kurz !== null && $kurz !== '') ? $kurz : null;
        $url  = ($url  !== null && $url  !== '') ? $url  : null;

        if ($kurz === null && $url === null) {
            return '';
        }

        $parts = ['Biografie: '];

        if ($kurz !== null) {
            $parts[] = $kurz;
        }

        if ($kurz !== null && $url !== null) {
            $parts[] = '<br /><br />';
        }

        if ($url !== null) {
            $anzeige = $titel ?: $dateiname ?: $url;
            $link    = "[{$url} ''{$anzeige}'']";

            $suffix = [];
            if ($quelle !== null && $quelle !== '') {
                $suffix[] = $quelle;
            }
            if ($typ !== null && $typ !== '') {
                $suffix[] = strtoupper($typ);
            }
            if ($bytes !== null && $bytes > 0) {
                $suffix[] = number_format($bytes / 1024.0, 1, ',', '.') . '&nbsp;kB';
            }

            if ($suffix !== []) {
                $link .= ' (' . implode('; ', $suffix) . ')';
            }

            $parts[] = $link;
        }

        return implode('', $parts);
    }

    /**
     * Formatiert ein ISO-Datum (YYYY-MM-DD) als DD.MM.YYYY (für Wikipedia-Vorlagen).
     */
    private function formatDatumKurz(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }
        $parts = explode('-', $iso);
        if (count($parts) !== 3) {
            return $iso;
        }
        return sprintf('%02d.%02d.%04d', (int)$parts[2], (int)$parts[1], (int)$parts[0]);
    }

    /**
     * Formatiert ein ISO-Datum (YYYY-MM-DD) nach Genauigkeit auf Deutsch.
     * Genauigkeit: 'tag' → "15. März 1910", 'monat' → "März 1910", 'jahr' → "1910"
     */
    private function formatDatum(?string $iso, ?string $genauigkeit): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }

        $parts = explode('-', $iso);
        $year  = (int) ($parts[0] ?? 0);
        $month = (int) ($parts[1] ?? 0);
        $day   = (int) ($parts[2] ?? 0);

        if ($year === 0) {
            return $iso;
        }

        return match ($genauigkeit) {
            'jahr'  => (string) $year,
            'monat' => (self::MONATE[$month] ?? '') . ' ' . $year,
            default => $day . '. ' . (self::MONATE[$month] ?? '') . ' ' . $year,
        };
    }

    /**
     * Vorname mit vorangestelltem Titel, z. B. "Dr. Hans".
     * Fehlt eines von beiden, wird nur das vorhandene geliefert.
     */
    private function vornameMitTitel(array $stein): string
    {
        return trim(($stein['titel'] ?? '') . ' ' . ($stein['vorname'] ?? ''));
    }
}
