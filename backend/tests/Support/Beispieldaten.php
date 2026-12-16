<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

/**
 * Fester, erfundener Beispieldatensatz für Golden-Master-Tests (Exporte) und Website-Tests.
 *
 * Deckt die Sonderfälle ab, die in den Exporten unterschiedlich behandelt werden:
 * Titel, Geburtsname, Datumsgenauigkeiten, Wikilinks und Umbrüche in Ortsangaben,
 * verlinkte Straßen und Personen, Gedenkeintrag ohne Stein, nicht freigegebene Steine,
 * Biografie-Dokument, Fotos auf Commons, OSM-ID, zweiter Stadtteil, Stein ohne Stadtteil-Liste.
 *
 * Achtung: Änderungen hier ändern die Golden-Master-Dateien (tests/golden/). Nur ergänzen,
 * wenn nötig, und die Dateien dann bewusst mit GOLDEN_UPDATE=1 neu schreiben und prüfen.
 */
final class Beispieldaten
{
    /** @return array<string, int> IDs nach sprechenden Schlüsseln */
    public static function anlegen(): array
    {
        $id = [];
        $id['stadt'] = Fabrik::stadt(['name' => 'Magdeburg', 'wikidata_id' => 'Q1733']);

        $id['altstadt'] = Fabrik::stadtteil([
            'stadt_id' => $id['stadt'], 'name' => 'Altstadt', 'wikidata_id' => 'Q1000001',
            'wikipedia_stadtteil' => 'Altstadt (Magdeburg)',
            'wikipedia_stolpersteine' => 'Liste der Stolpersteine in Magdeburg-Altstadt',
        ]);
        $id['buckau'] = Fabrik::stadtteil([
            'stadt_id' => $id['stadt'], 'name' => 'Buckau', 'wikipedia_stadtteil' => 'Buckau',
            'wikipedia_stolpersteine' => 'Liste der Stolpersteine in Magdeburg-Buckau',
        ]);
        // Stadtteil ohne eigene Wikipedia-Liste
        $id['ohneliste'] = Fabrik::stadtteil(['stadt_id' => $id['stadt'], 'name' => 'Westerhüsen']);

        $id['plz'] = Fabrik::plz(['stadt_id' => $id['stadt'], 'plz' => '39104']);

        $breiterWeg = Fabrik::strasse(['stadt_id' => $id['stadt'], 'name' => 'Breiter Weg', 'wikipedia_name' => 'Breiter Weg (Magdeburg)']);
        $kroekentor = Fabrik::strasse(['stadt_id' => $id['stadt'], 'name' => 'Krökentorstraße']);
        $schoenebecker = Fabrik::strasse(['stadt_id' => $id['stadt'], 'name' => 'Schönebecker Straße', 'wikipedia_name' => 'Schönebecker Straße']);
        $alt = Fabrik::strasse(['stadt_id' => $id['stadt'], 'name' => 'Alt Westerhüsen']);

        $lokBreiterWeg = Fabrik::lokation(['strasse_id' => $breiterWeg, 'stadtteil_id' => $id['altstadt'], 'plz_id' => $id['plz']]);
        $lokKroekentor = Fabrik::lokation(['strasse_id' => $kroekentor, 'stadtteil_id' => $id['altstadt'], 'plz_id' => $id['plz']]);
        $lokBuckau     = Fabrik::lokation(['strasse_id' => $schoenebecker, 'stadtteil_id' => $id['buckau']]);
        $lokOhne       = Fabrik::lokation(['strasse_id' => $alt, 'stadtteil_id' => $id['ohneliste']]);

        $id['ort_breiter_weg'] = Fabrik::verlegeort([
            'adress_lokation_id' => $lokBreiterWeg, 'hausnummer_aktuell' => '12',
            'beschreibung' => "vor dem Eingang\nzwischen [[Breiter Weg (Magdeburg)|Breitem Weg]] und Hof",
            'bemerkung_historisch' => 'früher Breiter Weg 140',
            'lat' => 52.1301234, 'lon' => 11.6391234,
        ]);
        $id['ort_kroekentor'] = Fabrik::verlegeort([
            'adress_lokation_id' => $lokKroekentor, 'hausnummer_aktuell' => '3a',
            'lat' => 52.1350000, 'lon' => 11.6400000,
        ]);
        $id['ort_buckau'] = Fabrik::verlegeort([
            'adress_lokation_id' => $lokBuckau, 'hausnummer_aktuell' => '50',
            'lat' => 52.1100000, 'lon' => 11.6350000,
        ]);
        $id['ort_ohne_liste'] = Fabrik::verlegeort([
            'adress_lokation_id' => $lokOhne, 'hausnummer_aktuell' => '1',
            'lat' => 52.0800000, 'lon' => 11.6800000,
        ]);

        $id['dok_bio'] = Fabrik::dokument([
            'titel' => 'Biografie Cohn', 'typ' => 'pdf', 'dateiname' => 'Cohn_Max.pdf',
            'quelle_url' => 'https://www.example.org/stolpersteine/Cohn_Max.pdf',
            'quelle' => 'Landeshauptstadt Magdeburg', 'groesse_bytes' => 245760,
        ]);

        // Altstadt, Breiter Weg 12: Ehepaar mit Titel, Geburtsname, Personenartikel
        $id['p_cohn_max'] = Fabrik::person([
            'titel' => 'Dr.', 'vorname' => 'Max', 'nachname' => 'Cohn',
            'geburtsdatum' => '1880-03-15', 'geburtsdatum_genauigkeit' => 'tag',
            'sterbedatum' => '1942-01-01', 'sterbedatum_genauigkeit' => 'jahr',
            'wikipedia_name' => 'Max Cohn (Mediziner)', 'wikidata_id_person' => 'Q2000001',
            'biografie_kurz' => 'Arzt in der Altstadt.', 'biografie_dokument_id' => $id['dok_bio'],
        ]);
        $id['s_cohn_max'] = Fabrik::stein([
            'person_id' => $id['p_cohn_max'], 'verlegeort_id' => $id['ort_breiter_weg'],
            'inschrift' => "HIER WOHNTE\nDR. MAX COHN\nJG. 1880\nDEPORTIERT 1942\nTHERESIENSTADT\nERMORDET", 'pos_x' => 1, 'pos_y' => 1,
            'verlegedatum' => '2012-05-10', 'wikimedia_commons' => 'Stolperstein Magdeburg Breiter Weg 12 Max Cohn.jpg',
            'foto_lizenz_autor' => 'Erika Fotografin', 'foto_lizenz_name' => 'CC BY-SA 4.0',
            'foto_lizenz_url' => 'https://creativecommons.org/licenses/by-sa/4.0', 'osm_id' => 900000001,
            'wikidata_id_stein' => 'Q3000001',
        ]);
        $id['p_cohn_rosa'] = Fabrik::person([
            'vorname' => 'Rosa', 'nachname' => 'Cohn', 'geburtsname' => 'Levi',
            'geburtsdatum' => '1885-06-01', 'geburtsdatum_genauigkeit' => 'monat',
        ]);
        $id['s_cohn_rosa'] = Fabrik::stein([
            'person_id' => $id['p_cohn_rosa'], 'verlegeort_id' => $id['ort_breiter_weg'],
            'inschrift' => "HIER WOHNTE\nROSA COHN\nGEB. LEVI\nJG. 1885\nDEPORTIERT 1942\nSCHICKSAL ???", 'pos_x' => 2, 'pos_y' => 1,
            'verlegedatum' => '2012-05-10', 'hinweis' => "Stein 2019 erneuert\nsiehe [[Stolpersteine]]",
        ]);

        // Altstadt, Krökentorstraße: Umlaut im Namen (Sortierung), Gedenkeintrag ohne Stein
        $id['p_oelze'] = Fabrik::person(['vorname' => 'Ännchen', 'nachname' => 'Ölze', 'sterbedatum' => '1943-02-20']);
        $id['s_oelze'] = Fabrik::stein([
            'person_id' => $id['p_oelze'], 'verlegeort_id' => $id['ort_kroekentor'],
            'inschrift' => "HIER LEBTE\nÄNNCHEN ÖLZE\nJG 1892\nFLUCHT 1939\nHOLLAND", 'zustand' => 'beschaedigt',
        ]);
        $id['p_abel'] = Fabrik::person(['vorname' => 'Kurt', 'nachname' => 'Abel']);
        $id['s_abel'] = Fabrik::stein([
            'person_id' => $id['p_abel'], 'verlegeort_id' => $id['ort_kroekentor'], 'inschrift' => null,
            'zustand' => 'kein_stein', 'hinweis' => 'Kein Stein in Magdeburg, Gedenken auf der Tafel am Hauptbahnhof',
        ]);

        // Nicht freigegeben: darf nirgends öffentlich erscheinen
        $id['p_verborgen'] = Fabrik::person(['vorname' => 'Vera', 'nachname' => 'Verborgen']);
        $id['s_verborgen'] = Fabrik::stein([
            'person_id' => $id['p_verborgen'], 'verlegeort_id' => $id['ort_breiter_weg'],
            'inschrift' => "HIER WOHNTE\nVERA VERBORGEN", 'status' => 'validierung',
        ]);

        // Buckau: einzelner Stein (Einzahl im Seitentext)
        $id['p_brandt'] = Fabrik::person(['vorname' => 'Paul', 'nachname' => 'Brandt', 'geburtsdatum' => '1901-01-01', 'geburtsdatum_genauigkeit' => 'jahr']);
        $id['s_brandt'] = Fabrik::stein([
            'person_id' => $id['p_brandt'], 'verlegeort_id' => $id['ort_buckau'],
            'inschrift' => "HIER WOHNTE\nPAUL BRANDT\nJG. 1901\nVERHAFTET 1938\nBUCHENWALD\nTOT 1940",
            'lat_override' => 52.1100500, 'lon_override' => 11.6350500,
        ]);

        // Stadtteil ohne Liste (fällt aus der Wikipedia-Übersicht, erscheint aber auf der Website)
        $id['p_west'] = Fabrik::person(['vorname' => 'Ida', 'nachname' => 'West']);
        $id['s_west'] = Fabrik::stein(['person_id' => $id['p_west'], 'verlegeort_id' => $id['ort_ohne_liste'], 'inschrift' => "HIER WOHNTE\nIDA WEST"]);

        // Verlegeort-Foto auf Commons (ORT.FOTO*)
        $id['foto_breiter_weg'] = Fabrik::ortFoto([
            'verlegeort_id' => $id['ort_breiter_weg'], 'typ' => 'steine', 'hauptbild' => 1,
            'wikimedia_commons' => 'Stolpersteine Magdeburg Breiter Weg 12.jpg',
            'foto_lizenz_autor' => 'Erika Fotografin', 'foto_lizenz_name' => 'CC BY-SA 4.0',
            'foto_lizenz_url' => 'https://creativecommons.org/licenses/by-sa/4.0',
        ]);

        // Stolperschwelle (freigegeben) am Krökentor: nennt Rosa Cohn (hat auch einen Stein)
        // und Hans Schwelle (nur auf der Schwelle). Am Ende angelegt, damit die IDs oben gleich bleiben.
        $id['p_schwelle'] = Fabrik::person(['vorname' => 'Hans', 'nachname' => 'Schwelle', 'geburtsdatum' => '1880-05-01']);
        $id['s_schwelle'] = Fabrik::schwelle([
            'verlegeort_id' => $id['ort_kroekentor'],
            'bezeichnung'   => 'Israelitisches Altenheim',
            'beschreibung'  => "Das Altenheim der [[Synagogengemeinde zu Magdeburg|Synagogengemeinde]] bestand bis 1942.",
            'wikipedia_name' => 'Israelitisches Altenheim (Magdeburg)',
            'anzahl_personen' => 30,
            'inschrift'     => "AUS DIESEM ALTENHEIM\nWURDEN 1942 30 MENSCHEN\nDEPORTIERT UND ERMORDET",
        ], [$id['p_cohn_rosa'], $id['p_schwelle']]);

        return $id;
    }
}
