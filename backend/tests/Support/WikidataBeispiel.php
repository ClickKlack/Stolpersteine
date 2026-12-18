<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

/**
 * Fester Datensatz für den Wikidata-Abgleich: Steine in der DB und ein passender, zwischengespeicherter
 * Wikidata-Stand (Format von WikidataClient::kompakt). Jeder Fall kommt einmal vor:
 *
 *  ok          Stein, dessen Objekt in allen Feldern passt (Biografie-PDF in anderer URL-Schreibweise)
 *  diff        Koordinate 500 m daneben, Label anders, anderes Bild, Wikipedia-URL und Biografie-PDF fehlen, alte Stadtteilliste,
 *              OSM-Knoten nur in Wikidata, Verlegedatum nur in Wikidata
 *  akzeptiert  wie ok, aber anderes Bild – der Unterschied ist akzeptiert
 *  redirect    QID ist eine Weiterleitung
 *  doppelt_a/b zwei Steine mit derselben QID
 *  kandidat    keine QID, ein freies Objekt passt über OSM-Knoten und Name (sicher)
 *  neu         keine QID, kein Objekt → Anlage
 *  entwurf     keine QID, Status „neu“ → keine Anlage
 *  schwelle    Stolperschwelle ohne QID → Anlage mit eigenem Template
 *  Q900        Objekt nur in Wikidata, ohne passenden Stein
 */
final class WikidataBeispiel
{
    public const LISTE_ALTSTADT = 'Q88065897';
    public const LISTE_BUCKAU   = 'Q88065963';

    /** @return array{ids: array<string,int>, stand: array} */
    public static function anlegen(): array
    {
        Fabrik::konfiguration('wikidata_city_id', 'Q1733');
        $stadt = Fabrik::stadt(['wikidata_id' => 'Q1733']);
        $alt   = Fabrik::stadtteil(['stadt_id' => $stadt, 'name' => 'Altstadt', 'wikidata_id' => 'Q445520',
            'wikipedia_stolpersteine' => 'Liste der Stolpersteine in Magdeburg-Altstadt', 'wikidata_liste' => self::LISTE_ALTSTADT]);
        Fabrik::stadtteil(['stadt_id' => $stadt, 'name' => 'Buckau', 'wikidata_id' => 'Q999376',
            'wikipedia_stolpersteine' => 'Liste der Stolpersteine in Magdeburg-Buckau', 'wikidata_liste' => self::LISTE_BUCKAU]);
        $plz    = Fabrik::plz(['stadt_id' => $stadt, 'plz' => '39104']);
        $strasse = Fabrik::strasse(['stadt_id' => $stadt, 'name' => 'Breiter Weg', 'wikidata_id' => 'Q15108008']);
        $ort = fn(string $nr, float $lat, float $lon, ?string $beschreibung = null) => Fabrik::verlegeort([
            'adress_lokation_id' => Fabrik::lokation(['strasse_id' => $strasse, 'stadtteil_id' => $alt, 'plz_id' => $plz]),
            'hausnummer_aktuell' => $nr, 'lat' => $lat, 'lon' => $lon, 'beschreibung' => $beschreibung,
        ]);

        $ids = [];
        $stein = function (string $k, string $vor, string $nach, array $d, ?string $personQid = null) use (&$ids): void {
            $bio = isset($d['_bio']) ? Fabrik::dokument(['titel' => $nach . '.PDF', 'typ' => 'pdf', 'quelle_url' => $d['_bio']]) : null;
            $p = Fabrik::person(['vorname' => $vor, 'nachname' => $nach, 'wikidata_id_person' => $personQid,
                'geburtsname' => $d['_geburtsname'] ?? null, 'biografie_dokument_id' => $bio]);
            unset($d['_geburtsname'], $d['_bio']);
            $ids['p_' . $k] = $p;
            $ids[$k] = Fabrik::stein($d + ['person_id' => $p]);
        };

        $stein('ok', 'Max', 'Cohn', [
            'verlegeort_id' => $ort('10', 52.1300000, 11.6300000), 'wikidata_id_stein' => 'Q100',
            'inschrift' => "HIER WOHNTE\nMAX COHN\nJG. 1890", 'verlegedatum' => '2022-09-26',
            'wikimedia_commons' => 'Stolperstein Max Cohn.jpg', 'osm_id' => 111,
            '_bio' => 'https://www.magdeburg.de/PDF/Cohn_Max.PDF?ObjSvrID=37&ObjID=41474&ObjLa=1&Ext=PDF',
        ], 'Q500');
        $stein('diff', 'Rosa', 'Blum', [
            'verlegeort_id' => $ort('11', 52.1310000, 11.6310000), 'wikidata_id_stein' => 'Q101', '_geburtsname' => 'Rose',
            '_bio' => 'https://www.magdeburg.de/PDF/Blum_Rosa.PDF?ObjSvrID=698&ObjID=25141&ObjLa=1&Ext=PDF',
            'inschrift' => "HIER WOHNTE\nROSA BLUM", 'wikimedia_commons' => 'Stolperstein_Rosa_Blum.jpg',
        ]);
        $stein('akzeptiert', 'Kurt', 'Abel', [
            'verlegeort_id' => $ort('12', 52.1320000, 11.6320000), 'wikidata_id_stein' => 'Q102',
            'inschrift' => "HIER WOHNTE\nKURT ABEL", 'wikimedia_commons' => 'Abel DB.jpg',
        ]);
        $stein('redirect', 'Otto', 'Schlein', [
            'verlegeort_id' => $ort('13', 52.1330000, 11.6330000), 'wikidata_id_stein' => 'Q103', 'inschrift' => 'HIER WOHNTE OTTO SCHLEIN',
        ]);
        $stein('doppelt_a', 'Rifka', 'Buchhalter', ['verlegeort_id' => $ort('14', 52.134, 11.634), 'wikidata_id_stein' => 'Q105', 'inschrift' => 'A']);
        $stein('doppelt_b', 'Ryfka', 'Buchhalter', ['verlegeort_id' => $ort('14', 52.134, 11.634), 'wikidata_id_stein' => 'q105 ', 'inschrift' => 'B']);
        $stein('kandidat', 'Ida', 'West', [
            'verlegeort_id' => $ort('15', 52.1350000, 11.6350000), 'osm_id' => 222, 'inschrift' => "HIER WOHNTE\nIDA WEST",
        ]);
        $stein('neu', 'Paul', 'Brandt', [
            'verlegeort_id' => $ort('16', 52.1360000, 11.6360000, "vor dem [[Hundertwasserhaus Magdeburg|Hundertwasserhaus]]\nlinks vom Eingang"), 'inschrift' => "HIER WOHNTE\nPAUL BRANDT", 'verlegedatum' => '2026-10-20',
            '_bio' => 'https://www.magdeburg.de/PDF/Brandt_Paul.PDF?ObjSvrID=698&ObjID=30000&ObjLa=1&Ext=PDF',
        ]);
        $stein('entwurf', 'Vera', 'Neu', ['verlegeort_id' => $ort('17', 52.137, 11.637), 'status' => 'neu', 'inschrift' => 'HIER WOHNTE VERA NEU']);
        $ids['schwelle'] = Fabrik::schwelle(['bezeichnung' => 'Landgericht Magdeburg', 'verlegeort_id' => $ort('18', 52.138, 11.638)]);

        // Akzeptierter Unterschied (Bild) bei „akzeptiert“
        Fabrik::einfuegen('wikidata_akzeptiert', [
            'stolperstein_id' => $ids['akzeptiert'], 'qid' => 'Q102', 'feld' => 'P18',
            'wert_db' => 'Abel DB.jpg', 'wert_wikidata' => 'Abel Wikidata.jpg', 'begruendung' => 'beide Fotos richtig',
            'erstellt_von' => 'test',
        ]);

        return ['ids' => $ids, 'stand' => self::stand()];
    }

    /** Zwischengespeicherter Wikidata-Stand */
    public static function stand(): array
    {
        $entities = [
            'Q100' => self::stein('Q100', 'Max Cohn', 'Hier wohnte Max Cohn Jg. 1890', 52.13, 11.63, '10', [
                'P18'    => [self::text('Stolperstein_Max_Cohn.jpg')],
                'P11693' => [self::text('111')],
                'P547'   => [self::item('Q500')],
                // Biografie in anderer Schreibweise derselben Datei, mit Sprache Deutsch → gleich
                'P973'   => [self::text('https://de.wikipedia.org/wiki/Liste_der_Stolpersteine_in_Magdeburg-Altstadt'),
                             self::text('https://www.magdeburg.de/loadDocument.phtml?FID=37.41474.1&Ext=PDF') + ['q' => ['P407' => [self::item('Q188')]]]],
                'P793'   => [self::item('Q3010369', ['P585' => [self::zeit('+2022-09-26T00:00:00Z', 11)]])],
            ]),
            'Q101' => self::stein('Q101', 'Rosa Blum', 'Hier wohnte Rosa Blum', 52.1355, 11.6310, '11', [
                'P18'    => [self::text('Rosa Blum Wikidata.jpg')],
                'P11693' => [self::text('333')],
                'P793'   => [self::item('Q3010369', ['P585' => [self::zeit('+2019-05-02T00:00:00Z', 11)]])],
                'P361'   => [self::item('Q314003'), self::item(self::LISTE_BUCKAU)],
                'P973'   => [self::text('https://www.magdeburg.de/biografie-blum.pdf')],
                'P571'   => [self::zeit('+2019-05-01T00:00:00Z', 11)],
            ], label: 'Stolperstein für Rosa Blum, geb. Rose'),
            'Q102' => self::stein('Q102', 'Kurt Abel', 'Hier wohnte Kurt Abel', 52.132, 11.632, '12', [
                'P18' => [self::text('Abel Wikidata.jpg')],
            ]),
            'Q104' => self::stein('Q104', 'Otto Schlein', 'Hier wohnte Otto Schlein', 52.133, 11.633, '13', []),
            'Q105' => self::stein('Q105', 'Rifka Buchhalter', 'A', 52.134, 11.634, '14', []),
            // freies Objekt: passt zu „kandidat“ über OSM-Knoten und Name
            'Q200' => self::stein('Q200', 'Ida West', 'Hier wohnte Ida West', 52.9, 11.9, '15', ['P11693' => [self::text('222')]]),
            // nur in Wikidata, kein passender Stein
            'Q900' => self::stein('Q900', 'Gustav Fremd', 'Hier wohnte Gustav Fremd', 52.2, 11.7, '99', []),
            'Q500' => ['id' => 'Q500', 'labels' => ['de' => 'Max Cohn'], 'beschreibungen' => [], 'dewiki' => null,
                       'aussagen' => ['P569' => [self::zeit('+1890-03-01T00:00:00Z', 11)], 'P570' => [self::zeit('+1942-01-01T00:00:00Z', 9)]]],
            self::LISTE_ALTSTADT => ['id' => self::LISTE_ALTSTADT, 'labels' => [], 'beschreibungen' => [],
                       'dewiki' => 'Liste der Stolpersteine in Magdeburg-Altstadt', 'aussagen' => []],
            self::LISTE_BUCKAU => ['id' => self::LISTE_BUCKAU, 'labels' => [], 'beschreibungen' => [],
                       'dewiki' => 'Liste der Stolpersteine in Magdeburg-Neustadt', 'aussagen' => []],
        ];
        return [
            'geladen_am' => '2026-12-17T12:00:00+01:00',
            'abfrage'    => ['Q100', 'Q101', 'Q102', 'Q104', 'Q105', 'Q200', 'Q900'],
            'entities'   => $entities,
            'redirects'  => ['Q103' => 'Q104'],
            'fehlend'    => [],
        ];
    }

    private static function stein(string $q, string $name, string $inschrift, float $lat, float $lon, string $nr, array $mehr, ?string $label = null): array
    {
        $titel = 'Stolperstein für ' . $name;
        return [
            'id'             => $q,
            'labels'         => ['de' => $label ?? $titel, 'en' => 'Stolperstein dedicated to ' . $name,
                                 'fr' => 'Stolperstein à la mémoire de ' . $name],
            'beschreibungen' => ['de' => 'Stolperstein in Magdeburg-Altstadt', 'en' => 'Stolperstein in Magdeburg-Altstadt, Germany',
                                 'fr' => 'Stolperstein à Magdebourg-Altstadt, Allemagne'],
            'dewiki'         => null,
            'aussagen'       => $mehr + [
                'P31'   => [self::item('Q26703203')],
                'P17'   => [self::item('Q183')],
                'P131'  => [self::item('Q445520')],
                'P276'  => [self::item('Q1733')],
                'P361'  => [self::item('Q314003'), self::item(self::LISTE_ALTSTADT)],
                'P973'  => [self::text('https://de.wikipedia.org/wiki/Liste_der_Stolpersteine_in_Magdeburg-Altstadt')],
                'P170'  => [self::item('Q195796')],
                'P1476' => [['t' => 'mono', 'v' => $titel, 'l' => 'de']],
                'P1684' => [['t' => 'mono', 'v' => $inschrift, 'l' => 'de']],
                'P625'  => [['t' => 'coord', 'lat' => $lat, 'lon' => $lon]],
                'P6375' => [['t' => 'mono', 'v' => 'Breiter Weg ' . $nr, 'l' => 'de', 'q' => ['P281' => [self::text('39104')]]]],
                'P281'  => [self::text('39104')],
                'P669'  => [self::item('Q15108008', ['P670' => [self::text($nr)]])],
            ],
        ];
    }

    private static function item(string $q, array $quals = []): array
    {
        return ['t' => 'item', 'v' => $q] + ($quals ? ['q' => $quals] : []);
    }

    private static function text(string $t): array
    {
        return ['t' => 'text', 'v' => $t];
    }

    private static function zeit(string $t, int $p): array
    {
        return ['t' => 'time', 'v' => $t, 'p' => $p];
    }
}
