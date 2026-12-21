<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\OeffentlichRepository;

/**
 * Seiten der öffentlichen Website.
 */
final class Seiten
{
    private OeffentlichRepository $repo;

    public function __construct(private View $view)
    {
        $this->repo = new OeffentlichRepository();
    }

    /** Gemeinsame Daten für das Layout */
    private function seite(string $template, array $daten): Antwort
    {
        $daten += [
            'beschreibung' => '',
            'kanonisch'    => null,
            'brotkrumen'   => [],
            'og_bild'      => null,
            'jsonld'       => null,
            'karte'        => false,
            'noindex'      => false,
            'datenstand'   => $this->repo->datenstand(),
            'website_titel'=> Konfig::titel(),
        ];
        // Vorschaubild beim Teilen: Seiten ohne eigenes Bild zeigen das Startseitenfoto
        if ($daten['og_bild'] === null && empty($daten['noindex'])) {
            $daten['og_bild'] = $this->standardBild();
        }
        return Antwort::html($this->view->seite($template, $daten));
    }

    /** Startseitenfoto (Konfiguration startseite_ortfoto_id) als Standard-Vorschaubild, sonst null */
    private function standardBild(): ?string
    {
        $fid = (int) Konfig::get('startseite_ortfoto_id', '0');
        return $fid > 0 ? ($this->startfoto($fid)['gross'] ?? null) : null;
    }

    // =========================================================================
    // Startseite
    // =========================================================================

    public function start(array $p): Antwort
    {
        $statistik = $this->repo->statistik();
        $heute     = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));
        $startfoto = null;
        if (($fid = (int) Konfig::get('startseite_ortfoto_id', '0')) > 0) {
            $startfoto = $this->startfoto($fid);
        }

        Logger::get()->debug('Startseite erzeugt');
        return $this->seite('seiten/start', [
            'titel'        => Konfig::titel(),
            'beschreibung' => Konfig::get('website_untertitel', 'Erinnerung an Menschen, die im Nationalsozialismus verfolgt wurden.')
                . ' ' . $statistik['steine'] . ' Stolpersteine an ' . $statistik['verlegeorte'] . ' Orten in ' . Konfig::stadt() . '.',
            'kanonisch'    => '/',
            'statistik'    => $statistik,
            'zuletzt'      => $this->repo->zuletztVerlegt(6),
            'an_diesem_tag'=> $this->repo->anDiesemTag((int) $heute->format('n'), (int) $heute->format('j')),
            'heute'        => $heute,
            'stadtteile'   => $this->repo->stadtteile(),
            'startfoto'    => $startfoto,
            'jsonld'       => [
                '@context' => 'https://schema.org',
                '@type'    => 'WebSite',
                'name'     => Konfig::titel(),
                'url'      => Links::absolut('/'),
                'potentialAction' => [
                    '@type'       => 'SearchAction',
                    'target'      => Links::absolut('/suche') . '?q={search_term_string}',
                    'query-input' => 'required name=search_term_string',
                ],
            ],
        ]);
    }

    private function startfoto(int $fotoId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT f.*, str.name AS strasse, v.hausnummer_aktuell AS hausnummer FROM verlegeort_fotos f
             JOIN verlegeorte v ON v.id = f.verlegeort_id
             LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
             LEFT JOIN strassen str ON str.id = al.strasse_id
             WHERE f.id = ? AND EXISTS (SELECT 1 FROM stolpersteine s WHERE s.verlegeort_id = v.id AND ' . OeffentlichRepository::FREI . ')'
        );
        $stmt->execute([$fotoId]);
        $f = $stmt->fetch();
        if (!$f) {
            return null;
        }
        $bild = Bilder::fuerOrtfoto($f, 'Stolpersteine ' . Format::adresse($f));
        return $bild ? $bild + ['ort' => Links::ort($f, 'verlegeort_id'), 'adresse' => Format::adresse($f)] : null;
    }

    // =========================================================================
    // Listen
    // =========================================================================

    public function stadtteile(array $p): Antwort
    {
        return $this->seite('seiten/stadtteile', [
            'titel'        => 'Stadtteile',
            'beschreibung' => 'Stolpersteine in ' . Konfig::stadt() . ' nach Stadtteilen.',
            'kanonisch'    => '/stadtteile',
            'brotkrumen'   => [['Stadtteile', null]],
            'stadtteile'   => $this->repo->stadtteile(),
        ]);
    }

    public function stadtteil(array $p): Antwort
    {
        $stadtteil = null;
        foreach ($this->repo->stadtteile() as $st) {
            if (Format::slug($st['name']) === $p['slug']) {
                $stadtteil = $st;
                break;
            }
        }
        if ($stadtteil === null) {
            throw new NichtGefunden('Stadtteil ' . $p['slug']);
        }
        $orte = $this->repo->orte((int) $stadtteil['id']);
        $strassen = [];
        foreach ($orte as $o) {
            $strassen[$o['strasse'] ?? 'Ohne Straße'][] = $o;
        }

        Logger::get()->debug('Stadtteilseite', ['stadtteil' => $stadtteil['name']]);
        return $this->seite('seiten/stadtteil', [
            'titel'        => 'Stolpersteine in ' . Konfig::stadt() . '-' . $stadtteil['name'],
            'beschreibung' => mz((int) $stadtteil['steine'], 'Stolperstein', 'Stolpersteine') . ' an ' . mz((int) $stadtteil['orte'], 'Ort', 'Orten')
                . ' in ' . Konfig::stadt() . '-' . $stadtteil['name'] . '.',
            'kanonisch'    => Links::stadtteil($stadtteil['name']),
            'og_bild'      => $stadtteil['ortfoto'] ? (Bilder::fuerOrtfoto($stadtteil['ortfoto'], '')['gross'] ?? null) : null,
            'brotkrumen'   => [['Stadtteile', '/stadtteile'], [$stadtteil['name'], null]],
            'stadtteil'    => $stadtteil,
            'strassen'     => $strassen,
            'orte'         => $orte,
            'karte'        => true,
        ]);
    }

    public function personen(array $p): Antwort
    {
        $personen = $this->repo->personen();
        $gruppen  = [];
        foreach ($personen as $person) {
            $person['link'] = $this->personLink($person);
            $buchstabe = mb_strtoupper(mb_substr(Format::umschrift(trim((string) $person['nachname'])), 0, 1)) ?: '#';
            if (!preg_match('/[A-Z]/', $buchstabe)) {
                $buchstabe = '#';
            }
            $gruppen[$buchstabe][] = $person;
        }
        ksort($gruppen);
        return $this->seite('seiten/personen', [
            'titel'        => 'Namensregister – Stolpersteine in ' . Konfig::stadt(),
            'beschreibung' => 'Namensregister: ' . count($personen) . ' Menschen, an die Stolpersteine in ' . Konfig::stadt() . ' erinnern.',
            'kanonisch'    => '/personen',
            'brotkrumen'   => [['Personen', null]],
            'gruppen'      => $gruppen,
            'anzahl'       => count($personen),
        ]);
    }

    public function orte(array $p): Antwort
    {
        $orte  = $this->repo->orte();
        $nach  = ($_GET['nach'] ?? '') === 'strasse' ? 'strasse' : 'stadtteil';
        $gruppen = [];
        foreach ($orte as $o) {
            $schluessel = $nach === 'strasse'
                ? (mb_strtoupper(mb_substr(Format::umschrift((string) $o['strasse']), 0, 1)) ?: '#')
                : ($o['stadtteil'] ?? 'Ohne Stadtteil');
            $gruppen[$schluessel][] = $o;
        }
        ksort($gruppen);
        return $this->seite('seiten/orte', [
            'titel'        => 'Verlegeorte',
            'beschreibung' => count($orte) . ' Verlegeorte von Stolpersteinen in ' . Konfig::stadt() . '.',
            'kanonisch'    => '/orte' . ($nach === 'strasse' ? '?nach=strasse' : ''),
            'brotkrumen'   => [['Verlegeorte', null]],
            'gruppen'      => $gruppen,
            'nach'         => $nach,
            'anzahl'       => count($orte),
        ]);
    }

    public function steine(array $p): Antwort
    {
        $filter = [
            'verlegejahr' => $_GET['verlegejahr'] ?? null,
            'zustand'     => $_GET['zustand'] ?? null,
            'mit_foto'    => !empty($_GET['mit_foto']),
            'sort'        => $_GET['sort'] ?? 'name',
        ];
        $seite     = max(1, (int) ($_GET['seite'] ?? 1));
        $proSeite  = 50;
        $ergebnis  = $this->repo->steine($filter, $seite, $proSeite);
        $seiten    = max(1, (int) ceil($ergebnis['gesamt'] / $proSeite));
        if ($seite > $seiten) {
            throw new NichtGefunden('Seite ' . $seite);
        }
        return $this->seite('seiten/steine', [
            'titel'        => 'Stolpersteine' . ($seite > 1 ? ' – Seite ' . $seite : ''),
            'beschreibung' => 'Alle Stolpersteine in ' . Konfig::stadt() . ' als Liste, filterbar nach Verlegejahr und Zustand.',
            'kanonisch'    => '/steine' . ($seite > 1 ? '?seite=' . $seite : ''),
            'brotkrumen'   => [['Stolpersteine', null]],
            'steine'       => $ergebnis['zeilen'],
            'gesamt'       => $ergebnis['gesamt'],
            'seite'        => $seite,
            'seiten'       => $seiten,
            'filter'       => $filter,
            'jahre'        => $this->repo->verlegejahre(),
            // Schwellen nur auf der ersten Seite, unabhängig von den Steinfiltern
            'schwellen'    => $seite === 1 ? $this->repo->schwellen() : [],
        ]);
    }

    // =========================================================================
    // Verlegeort
    // =========================================================================

    public function ort(array $p): Antwort
    {
        $id  = (int) $p['id'];
        $ort = $this->repo->ort($id);
        if ($ort === null) {
            throw new NichtGefunden('Ort ' . $id);
        }
        $kanonisch = Links::ort($ort);
        if (rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)) !== $kanonisch) {
            return Antwort::weiter($kanonisch . (($q = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY)) ? '?' . $q : ''));
        }

        $steine   = $this->repo->steineAmOrt($id);
        $lageplan = new Lageplan($steine, $ort['lageplan_drehung'] !== null ? (float) $ort['lageplan_drehung'] : null, $this->repo->ausgeblendetePositionen($id));
        $fotos    = $this->repo->ortFotos($id);
        $adresse  = Format::adresse($ort);
        $anzahl   = count(array_filter($steine, fn($s) => !Format::istSchwelle($s) && $s['zustand'] !== 'kein_stein'));
        $schwellen = count(array_filter($steine, fn($s) => Format::istSchwelle($s)));

        $bilder = [];
        foreach ($fotos as $f) {
            $alt = $f['typ'] === 'steine'
                ? 'Verlegeort ' . $adresse . ' mit ' . Format::anzahlWort($anzahl) . ' ' . ($anzahl === 1 ? 'Stolperstein' : 'Stolpersteinen')
                : 'Verlegeort ' . $adresse . ($f['beschreibung'] ? ': ' . Format::kuerzen($f['beschreibung'], 80) : '');
            if ($b = Bilder::fuerOrtfoto($f, $alt)) {
                $bilder[] = $b + ['beschreibung' => $f['beschreibung'], 'foto_typ' => $f['typ']];
            }
        }
        $hauptbild = $bilder !== [] && in_array($bilder[0]['foto_typ'], ['steine', 'lage'], true) ? array_shift($bilder) : null;

        $verlegedaten = array_values(array_unique(array_filter(array_map(fn($s) => $s['verlegedatum'], $steine))));
        sort($verlegedaten);

        $naehe = ($ort['lat'] !== null && $ort['lon'] !== null)
            ? $this->repo->naehe((float) $ort['lat'], (float) $ort['lon'], 5, $id, 3000)
            : [];
        $namen = array_map(fn($s) => Format::name($s), $steine);

        Logger::get()->debug('Ortsseite', ['ort' => $id, 'steine' => count($steine)]);
        return $this->seite('seiten/ort', [
            'titel'        => $adresse . ' – ' . ($anzahl === 0 && $schwellen > 0 ? 'Stolperschwelle' : 'Stolpersteine') . ' in ' . Konfig::stadt(),
            'beschreibung' => ($anzahl === 0 && $schwellen > 0 ? 'Stolperschwelle ' : 'Stolpersteine ') . $adresse . ($ort['stadtteil'] ? ' (' . $ort['stadtteil'] . ')' : '') . ' für '
                . Format::kuerzen(implode(', ', $namen), 140) . '.',
            'kanonisch'    => $kanonisch,
            'brotkrumen'   => array_values(array_filter([
                $ort['stadtteil'] ? [$ort['stadtteil'], Links::stadtteil($ort['stadtteil'])] : null,
                [$adresse, null],
            ])),
            'ort'          => $ort,
            'adresse'      => $adresse,
            'steine'       => $steine,
            'anzahl'       => $anzahl,
            'schwellen'    => $schwellen,
            'lageplan'     => $lageplan,
            'hauptbild'    => $hauptbild,
            'galerie'      => $bilder,
            'verlegedaten' => $verlegedaten,
            'naehe'        => $naehe,
            'strasse'      => $this->repo->strassenNachbarn($ort),
            'adresse_alt'  => $this->adresseAlt($ort['adresse_alt']),
            'karte'        => $ort['lat'] !== null,
            'og_bild'      => $hauptbild['src'] ?? (isset($steine[0]) && ($b = Bilder::fuerStein($steine[0])) ? $b['src'] : null),
            'jsonld'       => $this->ortJsonLd($ort, $adresse, $kanonisch),
        ]);
    }

    /** adresse_alt (JSON) als lesbare Liste */
    private function adresseAlt(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }
        $daten = json_decode($json, true);
        if (is_string($daten)) {
            return [$daten];
        }
        if (!is_array($daten)) {
            return [trim($json)];
        }
        $liste = [];
        foreach ($daten as $eintrag) {
            if (is_string($eintrag)) {
                $liste[] = $eintrag;
            } elseif (is_array($eintrag)) {
                $text = trim(($eintrag['strasse'] ?? '') . ' ' . ($eintrag['hausnummer'] ?? ''));
                $zeit = trim((string) ($eintrag['zeitraum'] ?? $eintrag['bis'] ?? ''));
                if ($text !== '') {
                    $liste[] = $text . ($zeit !== '' ? ' (' . $zeit . ')' : '');
                }
            }
        }
        return $liste;
    }

    private function ortJsonLd(array $ort, string $adresse, string $kanonisch): array
    {
        $daten = [
            '@context' => 'https://schema.org',
            '@type'    => 'Place',
            'name'     => 'Stolpersteine ' . $adresse,
            'url'      => Links::absolut($kanonisch),
            'address'  => array_filter([
                '@type'           => 'PostalAddress',
                'streetAddress'   => $adresse,
                'postalCode'      => $ort['plz'] ?? null,
                'addressLocality' => Konfig::stadt(),
                'addressCountry'  => 'DE',
            ]),
        ];
        if ($ort['lat'] !== null && $ort['lon'] !== null) {
            $daten['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $ort['lat'], 'longitude' => (float) $ort['lon']];
        }
        return $daten;
    }

    // =========================================================================
    // Stolperstein
    // =========================================================================

    public function stein(array $p): Antwort
    {
        $id    = (int) $p['id'];
        $stein = $this->repo->stein($id);
        if ($stein === null) {
            throw new NichtGefunden('Stein ' . $id);
        }
        $kanonisch = Links::stein($stein);
        if (rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)) !== $kanonisch) {
            return Antwort::weiter($kanonisch);
        }

        $ortId    = (int) $stein['verlegeort_id'];
        $ort      = $this->repo->ort($ortId);
        $amOrt    = $this->repo->steineAmOrt($ortId);
        if (Format::istSchwelle($stein)) {
            return $this->schwelle($stein, $ort, $amOrt, $kanonisch);
        }
        $lageplan = new Lageplan($amOrt, $ort['lageplan_drehung'] !== null ? (float) $ort['lageplan_drehung'] : null, $this->repo->ausgeblendetePositionen($ortId));
        $name     = Format::name($stein);
        $adresse  = Format::adresse($stein);
        $bild     = Bilder::fuerStein($stein);

        [$biografie, $dokumente] = $this->biografie($stein);

        $lat = $stein['lat_override'] ?? $stein['lat'];
        $lon = $stein['lon_override'] ?? $stein['lon'];
        $commonsDatei = $stein['wikimedia_commons'] ?: null;

        $ueberschrift = $stein['zustand'] === 'kein_stein' ? 'Gedenkeintrag' : 'Stolperstein';
        $lebensdaten  = Format::lebensdaten($stein);

        Logger::get()->debug('Steinseite', ['stein' => $id]);
        return $this->seite('seiten/stein', [
            'titel'        => $name . ' – ' . $ueberschrift . ' in ' . Konfig::stadt() . ', ' . $adresse,
            'beschreibung' => $ueberschrift . ' für ' . $name . ($lebensdaten !== '' ? ' (' . $lebensdaten . ')' : '') . ', ' . $adresse . ', ' . Konfig::stadt()
                . '. ' . Format::kuerzen(str_replace("\n", ' ', (string) $stein['inschrift']), 120),
            'kanonisch'    => $kanonisch,
            'brotkrumen'   => array_values(array_filter([
                $stein['stadtteil'] ? [$stein['stadtteil'], Links::stadtteil($stein['stadtteil'])] : null,
                [$adresse, Links::ort($ort)],
                [$name, null],
            ])),
            'stein'        => $stein,
            'name'         => $name,
            'ueberschrift' => $ueberschrift,
            'adresse'      => $adresse,
            'ort'          => $ort,
            'bild'         => $bild,
            'lage'         => $lageplan->lageText($id),
            'am_ort'       => array_values(array_filter($amOrt, fn($s) => (int) $s['id'] !== $id)),
            'weitere'      => $this->repo->weitereSteineDerPerson((int) $stein['person_id'], $id),
            'schwellen'    => $this->repo->schwellenDerPerson((int) $stein['person_id']),
            'personenseite'=> isset($this->repo->personenMitSeite()[(int) $stein['person_id']]) ? Links::person($stein) : null,
            'biografie'    => $biografie,
            'dokumente'    => $dokumente,
            'nachweise'    => $this->repo->nachweiseDerPerson((int) $stein['person_id']),
            'bio_quelle'   => $stein['biografie_quelle'] ?: Konfig::get('biografie_quelle_standard'),
            'links'        => array_filter([
                'Wikipedia (Person)'    => Links::wikipedia($stein['person_wikipedia'] ?? null),
                'Wikipedia (Liste)'     => Links::wikipedia($ort['wikipedia_stolpersteine'] ?? null),
                'Wikidata (Person)'     => Links::wikidata($stein['wikidata_id_person'] ?? null),
                'Wikidata (Stein)'      => Links::wikidata($stein['wikidata_id_stein'] ?? null),
                'Wikimedia Commons'     => $commonsDatei ? 'https://commons.wikimedia.org/wiki/File:' . rawurlencode(str_replace(' ', '_', $commonsDatei)) : null,
                'OpenStreetMap'         => Links::osm($lat !== null ? (float) $lat : null, $lon !== null ? (float) $lon : null),
            ]),
            'qr'           => Links::absolut('/ort/' . $ortId),
            'og_bild'      => $bild['src'] ?? null,
            'jsonld'       => $this->steinJsonLd($stein, $name, $kanonisch, $adresse),
        ]);
    }

    /** Seite einer Stolperschwelle: Inschrift, Beschreibung, genannte Personen, Steine am selben Ort */
    private function schwelle(array $schwelle, array $ort, array $amOrt, string $kanonisch): Antwort
    {
        $id       = (int) $schwelle['id'];
        $name     = Format::name($schwelle);
        $adresse  = Format::adresse($schwelle);
        $bild     = Bilder::fuerStein($schwelle);
        $personen = array_map(fn($p) => $p + [
            'link' => $p['stein_id'] !== null || isset($this->repo->personenMitSeite()[(int) $p['person_id']])
                ? $this->personLink($p, 'stein_id') : null,
        ], $this->repo->personenDerSchwelle($id));
        $lat = $schwelle['lat_override'] ?? $schwelle['lat'];
        $lon = $schwelle['lon_override'] ?? $schwelle['lon'];
        $commonsDatei = $schwelle['wikimedia_commons'] ?: null;

        Logger::get()->debug('Schwellenseite', ['stein' => $id, 'personen' => count($personen)]);
        return $this->seite('seiten/schwelle', [
            'titel'        => 'Stolperschwelle ' . $name . ' in ' . Konfig::stadt() . ', ' . $adresse,
            'beschreibung' => 'Stolperschwelle ' . $name . ', ' . $adresse . ', ' . Konfig::stadt()
                . '. ' . Format::kuerzen(str_replace("\n", ' ', (string) $schwelle['inschrift']), 120),
            'kanonisch'    => $kanonisch,
            'brotkrumen'   => array_values(array_filter([
                $schwelle['stadtteil'] ? [$schwelle['stadtteil'], Links::stadtteil($schwelle['stadtteil'])] : null,
                [$adresse, Links::ort($ort)],
                [$name, null],
            ])),
            'stein'        => $schwelle,
            'name'         => $name,
            'adresse'      => $adresse,
            'ort'          => $ort,
            'bild'         => $bild,
            'personen'     => $personen,
            'am_ort'       => array_values(array_filter($amOrt, fn($s) => (int) $s['id'] !== $id)),
            'links'        => array_filter([
                'Wikipedia (Artikel)' => Links::wikipedia($schwelle['schwelle_wikipedia'] ?? null),
                'Wikipedia (Liste)'   => Links::wikipedia($ort['wikipedia_stolpersteine'] ?? null),
                'Wikidata'            => Links::wikidata($schwelle['wikidata_id_stein'] ?? null),
                'Wikimedia Commons'   => $commonsDatei ? 'https://commons.wikimedia.org/wiki/File:' . rawurlencode(str_replace(' ', '_', $commonsDatei)) : null,
                'OpenStreetMap'       => Links::osm($lat !== null ? (float) $lat : null, $lon !== null ? (float) $lon : null),
            ]),
            'og_bild'      => $bild['src'] ?? null,
            'jsonld'       => $this->schwelleJsonLd($schwelle, $name, $kanonisch, $adresse, $lat, $lon),
        ]);
    }

    private function schwelleJsonLd(array $s, string $name, string $kanonisch, string $adresse, mixed $lat, mixed $lon): array
    {
        $daten = array_filter([
            '@context'    => 'https://schema.org',
            '@type'       => 'LandmarksOrHistoricalBuildings',
            'name'        => 'Stolperschwelle ' . $name,
            'description' => trim(str_replace("\n", ' ', (string) $s['inschrift'])) ?: null,
            'url'         => Links::absolut($kanonisch),
            'address'     => ['@type' => 'PostalAddress', 'streetAddress' => $adresse, 'addressLocality' => Konfig::stadt(), 'addressCountry' => 'DE'],
        ]);
        if ($lat !== null && $lon !== null) {
            $daten['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $lat, 'longitude' => (float) $lon];
        }
        return $daten;
    }

    private function steinJsonLd(array $s, string $name, string $kanonisch, string $adresse): array
    {
        return array_filter([
            '@context'    => 'https://schema.org',
            '@type'       => 'Person',
            'name'        => $name,
            'givenName'   => $s['vorname'] ?: null,
            'familyName'  => $s['nachname'] ?: null,
            'birthDate'   => Format::isoDatum($s['geburtsdatum'], $s['geburtsdatum_genauigkeit']),
            'deathDate'   => Format::isoDatum($s['sterbedatum'], $s['sterbedatum_genauigkeit']),
            'url'         => Links::absolut($kanonisch),
            'subjectOf'   => [
                '@type'   => 'Landmark',
                'name'    => 'Stolperstein für ' . $name,
                'address' => ['@type' => 'PostalAddress', 'streetAddress' => $adresse, 'addressLocality' => Konfig::stadt(), 'addressCountry' => 'DE'],
            ],
        ]);
    }

    /** Biografie-Dokument und weitere Dokumente einer Person (Zeile mit person_id, biografie_dokument_id) */
    private function biografie(array $person): array
    {
        $bioId     = $person['biografie_dokument_id'] !== null ? (int) $person['biografie_dokument_id'] : null;
        $dokumente = $this->repo->dokumenteDerPerson((int) $person['person_id'], $bioId);
        $biografie = null;
        if ($dokumente !== [] && (int) $dokumente[0]['id'] === $bioId) {
            $biografie = array_shift($dokumente);
        }
        return [$biografie, $dokumente];
    }

    /**
     * /person/{id}: eigene Seite bei mehreren Einträgen (Steine, Schwellen) oder nur auf Schwellen genannt,
     * sonst Weiterleitung auf den einzigen Stein.
     */
    public function person(array $p): Antwort
    {
        $id     = (int) $p['id'];
        $person = $this->repo->person($id);
        if ($person === null) {
            $steinId = $this->repo->ersterSteinDerPerson($id);
            if ($steinId === null) {
                throw new NichtGefunden('Person ' . $id);
            }
            return Antwort::weiter(Links::stein($this->repo->stein($steinId)));
        }
        $kanonisch = Links::person($person);
        if (rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)) !== $kanonisch) {
            return Antwort::weiter($kanonisch);
        }

        $steine    = $this->repo->steineDerPerson($id);
        $schwellen = $this->repo->schwellenDerPerson($id);
        [$biografie, $dokumente] = $this->biografie($person);
        $name        = Format::name($person);
        $lebensdaten = Format::lebensdaten($person);
        $orte        = array_values(array_unique(array_map(fn($s) => Format::adresse($s), array_merge($steine, $schwellen))));

        Logger::get()->debug('Personenseite', ['person' => $id, 'steine' => count($steine), 'schwellen' => count($schwellen)]);
        return $this->seite('seiten/person', [
            'titel'        => $name . ' – Stolpersteine in ' . Konfig::stadt(),
            'beschreibung' => 'Erinnerung an ' . $name . ($lebensdaten !== '' ? ' (' . $lebensdaten . ')' : '') . ': '
                . Format::kuerzen(implode(', ', $orte), 120) . ', ' . Konfig::stadt() . '.',
            'kanonisch'    => $kanonisch,
            'brotkrumen'   => [['Personen', '/personen'], [$name, null]],
            'person'       => $person,
            'name'         => $name,
            'steine'       => $steine,
            'schwellen'    => $schwellen,
            'biografie'    => $biografie,
            'dokumente'    => $dokumente,
            'nachweise'    => $this->repo->nachweiseDerPerson($id),
            'bio_quelle'   => $person['biografie_quelle'] ?: Konfig::get('biografie_quelle_standard'),
            'links'        => array_filter([
                'Wikipedia' => Links::wikipedia($person['person_wikipedia'] ?? null),
                'Wikidata'  => Links::wikidata($person['wikidata_id_person'] ?? null),
            ]),
            'og_bild'      => isset($steine[0]) && ($b = Bilder::fuerStein($steine[0])) ? $b['src'] : null,
            'jsonld'       => array_filter([
                '@context'   => 'https://schema.org',
                '@type'      => 'Person',
                'name'       => $name,
                'givenName'  => $person['vorname'] ?: null,
                'familyName' => $person['nachname'] ?: null,
                'birthDate'  => Format::isoDatum($person['geburtsdatum'], $person['geburtsdatum_genauigkeit']),
                'deathDate'  => Format::isoDatum($person['sterbedatum'], $person['sterbedatum_genauigkeit']),
                'url'        => Links::absolut($kanonisch),
                'sameAs'     => array_values(array_filter([Links::wikipedia($person['person_wikipedia'] ?? null), Links::wikidata($person['wikidata_id_person'] ?? null)])) ?: null,
                'subjectOf'  => array_map(fn($s) => [
                    '@type' => 'Landmark',
                    'name'  => Format::istSchwelle($s) ? 'Stolperschwelle ' . Format::name($s) : 'Stolperstein für ' . $name,
                    'url'   => Links::absolut(Links::stein($s)),
                ], array_merge($steine, $schwellen)),
            ]),
        ]);
    }

    /** Link eines Personeneintrags: Personenseite, sonst der Stein (Zeile mit person_id und Stein-ID in $steinFeld) */
    private function personLink(array $zeile, string $steinFeld = 'id'): string
    {
        return isset($this->repo->personenMitSeite()[(int) ($zeile['person_id'] ?? 0)])
            ? Links::person($zeile)
            : Links::stein(['id' => $zeile[$steinFeld]] + $zeile);
    }

    // =========================================================================
    // Suche
    // =========================================================================

    public function suche(array $p): Antwort
    {
        $suche    = new Suche($this->repo);
        $anfrage  = $suche->anfrage($_GET);
        $ergebnis = $anfrage['aktiv'] ? $suche->ausfuehren($anfrage) : null;

        return $this->seite('seiten/suche', [
            'titel'        => $anfrage['q'] !== '' ? 'Suche: ' . $anfrage['q'] : 'Suche',
            'beschreibung' => 'Suche nach Namen, Adressen und Stichworten in den Stolpersteinen und Biografien.',
            'kanonisch'    => '/suche',
            'noindex'      => $anfrage['aktiv'],
            'brotkrumen'   => [['Suche', null]],
            'anfrage'      => $anfrage,
            'ergebnis'     => $ergebnis,
            'stadtteile'   => $this->repo->stadtteile(),
        ]);
    }

    // =========================================================================
    // Karte, Infoseiten
    // =========================================================================

    public function karte(array $p): Antwort
    {
        return $this->seite('seiten/karte', [
            'titel'        => 'Karte',
            'beschreibung' => 'Karte aller Verlegeorte von Stolpersteinen in ' . Konfig::stadt() . '.',
            'kanonisch'    => '/karte',
            'brotkrumen'   => [['Karte', null]],
            'karte'        => true,
            'orte'         => $this->repo->orte(),
        ]);
    }

    public function ueber(array $p): Antwort
    {
        return $this->infoSeite('ueber', 'Über diese Webseite', 'ueber_html');
    }

    public function impressum(array $p): Antwort
    {
        return $this->infoSeite('impressum', 'Impressum', 'impressum_html');
    }

    public function datenschutz(array $p): Antwort
    {
        return $this->infoSeite('datenschutz', 'Datenschutz', 'datenschutz_html');
    }

    private function infoSeite(string $pfad, string $titel, string $schluessel): Antwort
    {
        return $this->seite('seiten/info', [
            'titel'      => $titel,
            'kanonisch'  => '/' . $pfad,
            'brotkrumen' => [[$titel, null]],
            'seite'      => $pfad,
            'html'       => Konfig::get($schluessel),
            'statistik'  => $pfad === 'ueber' ? $this->repo->statistik() : null,
        ]);
    }

    public function quellen(array $p): Antwort
    {
        $nachweise = $this->repo->bildnachweise();
        $gruppen   = [];
        $eigene    = 0;
        foreach ($nachweise as $n) {
            if (!empty($n['foto_eigenes'])) {
                $eigene++;
                continue;
            }
            $autor  = trim(strip_tags((string) $n['foto_lizenz_autor'])) ?: 'unbekannt';
            $lizenz = (string) $n['foto_lizenz_name'];
            $key    = $autor . '|' . $lizenz;
            $gruppen[$key] ??= ['autor' => $autor, 'lizenz' => $lizenz, 'lizenz_url' => $n['foto_lizenz_url'], 'bilder' => []];
            $gruppen[$key]['bilder'][] = $n;
        }
        uasort($gruppen, fn($a, $b) => count($b['bilder']) <=> count($a['bilder']) ?: strcmp($a['autor'], $b['autor']));

        return $this->seite('seiten/quellen', [
            'titel'        => 'Quellen und Bildnachweise',
            'beschreibung' => 'Herkunft der Biografien, Dokumente und Fotos auf dieser Webseite.',
            'kanonisch'    => '/quellen',
            'brotkrumen'   => [['Quellen und Bildnachweise', null]],
            'dok_quellen'  => $this->repo->dokumentQuellen(),
            'nachweis_quellen' => $this->repo->nachweisQuellen(),
            'gruppen'      => $gruppen,
            'eigene'       => $eigene,
            'eigen_name'   => Konfig::get('bildnachweis_eigen', Konfig::titel()),
            'eigen_lizenz' => Konfig::get('bildnachweis_eigen_lizenz'),
            'eigen_lizenz_url' => Konfig::get('bildnachweis_eigen_lizenz_url'),
            'bio_quelle'   => Konfig::get('biografie_quelle_standard'),
        ]);
    }

    // =========================================================================
    // Hinweis-Formular
    // =========================================================================

    public function hinweis(array $p, array $fehler = [], array $werte = [], bool $gesendet = false): Antwort
    {
        $steinId = (int) ($werte['stein'] ?? $_GET['stein'] ?? 0);
        $ortId   = (int) ($werte['ort'] ?? $_GET['ort'] ?? 0);
        $bezug   = null;
        if ($steinId > 0 && ($s = $this->repo->stein($steinId))) {
            $bezug = ['text' => Format::name($s) . ', ' . Format::adresse($s), 'url' => Links::stein($s)];
            $ortId = 0;
        } elseif ($ortId > 0 && ($o = $this->repo->ort($ortId))) {
            $bezug = ['text' => Format::adresse($o), 'url' => Links::ort($o)];
            $steinId = 0;
        } else {
            $steinId = $ortId = 0;
        }

        $antwort = $this->seite('seiten/hinweis', [
            'titel'      => 'Hinweis senden',
            'kanonisch'  => '/hinweis',
            'noindex'    => true,
            'brotkrumen' => [['Hinweis senden', null]],
            'bezug'      => $bezug,
            'stein_id'   => $steinId,
            'ort_id'     => $ortId,
            'fehler'     => $fehler,
            'werte'      => $werte,
            'gesendet'   => $gesendet,
            'zeitmarke'  => Formularschutz::zeitmarke(),
        ]);
        $antwort->cachebar = false;
        if ($fehler !== []) {
            $antwort->status = 422;
        }
        return $antwort;
    }

    public function hinweisSenden(array $p): Antwort
    {
        $werte = [
            'stein' => (int) ($_POST['stein'] ?? 0),
            'ort'   => (int) ($_POST['ort'] ?? 0),
            'text'  => trim((string) ($_POST['text'] ?? '')),
            'name'  => trim((string) ($_POST['name'] ?? '')),
            'email' => trim((string) ($_POST['email'] ?? '')),
        ];

        // Spamschutz: verstecktes Feld muss leer bleiben, Formular frühestens nach 3 s abgeschickt
        if (trim((string) ($_POST['webseite'] ?? '')) !== '' || !Formularschutz::pruefen((string) ($_POST['zeitmarke'] ?? ''))) {
            Logger::get()->warning('Hinweis abgewiesen (Spamschutz)');
            return $this->hinweis($p, [], [], true); // still „danke“ zeigen
        }

        $fehler = [];
        if (mb_strlen($werte['text']) < 10) {
            $fehler['text'] = 'Bitte beschreiben Sie Ihren Hinweis in mindestens einem Satz.';
        } elseif (mb_strlen($werte['text']) > 5000) {
            $fehler['text'] = 'Der Text ist zu lang (höchstens 5000 Zeichen).';
        }
        if ($werte['email'] !== '' && !filter_var($werte['email'], FILTER_VALIDATE_EMAIL)) {
            $fehler['email'] = 'Die E-Mail-Adresse ist ungültig.';
        }
        if ($fehler !== []) {
            return $this->hinweis($p, $fehler, $werte);
        }

        $ipHash = Formularschutz::ipHash();
        $pdo    = Database::connection();
        Formularschutz::hinweiseAufraeumen($pdo);
        $stmt   = $pdo->prepare("SELECT COUNT(*) FROM hinweise WHERE ip_hash = ? AND erstellt_am > NOW() - INTERVAL 1 HOUR");
        $stmt->execute([$ipHash]);
        if ((int) $stmt->fetchColumn() >= 5) {
            Logger::get()->warning('Hinweis abgewiesen (zu viele Hinweise)', ['ip_hash' => substr($ipHash, 0, 12)]);
            return $this->hinweis($p, ['text' => 'Sie haben in der letzten Stunde schon mehrere Hinweise gesendet. Bitte versuchen Sie es später erneut.'], $werte);
        }

        // Bezug nur speichern, wenn öffentlich
        $steinId = $werte['stein'] > 0 && $this->repo->stein($werte['stein']) ? $werte['stein'] : null;
        $ortId   = $steinId === null && $werte['ort'] > 0 && $this->repo->ort($werte['ort']) ? $werte['ort'] : null;

        $pdo->prepare('INSERT INTO hinweise (stolperstein_id, verlegeort_id, seite, text, name, email, ip_hash) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $steinId, $ortId,
                mb_substr((string) ($_SERVER['HTTP_REFERER'] ?? ''), 0, 255) ?: null,
                $werte['text'],
                $werte['name'] !== '' ? mb_substr($werte['name'], 0, 255) : null,
                $werte['email'] !== '' ? mb_substr($werte['email'], 0, 255) : null,
                $ipHash,
            ]);
        Logger::get()->info('Hinweis von der Website eingegangen', ['id' => (int) $pdo->lastInsertId(), 'stein' => $steinId, 'ort' => $ortId]);

        return $this->hinweis($p, [], ['stein' => $steinId, 'ort' => $ortId], true);
    }
}
