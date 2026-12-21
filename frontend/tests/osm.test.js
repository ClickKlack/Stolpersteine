// Export → OpenStreetMap: Kategorien, fremde Tags, Attributfilter, Auswahl für die .osm-Datei
import { describe, it, expect, beforeEach } from 'vitest';
import { laden, lesen } from './laden.js';

let seite;

const diff = (tag, lokal, osm, extra = {}) => ({
    tag, lokal, osm, in_lokal: lokal !== null, in_osm: osm !== null, gleich: lokal === osm, ignoriert: false, fremd: false, ...extra,
});

function daten() {
    return {
        stand: { geladen_am: '2026-12-18T10:00:00+01:00', knoten: 4 },
        zusammenfassung: {},
        steine: [
            { lokal_id: 1, person: 'Cohn, Max', adresse: 'Breiter Weg 1', stadtteil: 'Altstadt', stadtteil_id: 3,
              kategorie: 'abgleich', osm_id: 901, osm_id_lokal: 901, match_typ: 'osm_id', sicher: false, ohne_koordinaten: false,
              koordinaten: { abstand_m: 0 },
              geaenderte_attribute: ['wikidata'], fremde_attribute: [],
              tag_diffs: [diff('lat', '52.1', '52.1'), diff('lon', '11.6', '11.6'), diff('name', 'Max Cohn', 'Max Cohn'), diff('wikidata', 'Q1', 'Q9')] },
            { lokal_id: 2, person: 'Blum, Rosa', adresse: 'Breiter Weg 2', stadtteil: 'Buckau', stadtteil_id: 9,
              kategorie: 'abgleich', osm_id: 902, osm_id_lokal: 902, match_typ: 'osm_id', sicher: false, ohne_koordinaten: false,
              koordinaten: { abstand_m: 0 },
              geaenderte_attribute: [], fremde_attribute: ['fixme'],
              tag_diffs: [diff('lat', '52.1', '52.1'), diff('lon', '11.6', '11.6'), diff('fixme', null, 'x', { fremd: true })] },
            { lokal_id: 3, person: 'Neu, Paul', adresse: 'Breiter Weg 3', stadtteil: 'Altstadt', stadtteil_id: 3,
              kategorie: 'neu', osm_id: null, osm_id_lokal: null, ohne_koordinaten: false, tags: { name: 'Paul Neu' } },
            { lokal_id: 4, person: 'Ohne, Ort', adresse: 'Breiter Weg 4', stadtteil: 'Altstadt', stadtteil_id: 3,
              kategorie: 'neu', osm_id: null, osm_id_lokal: null, ohne_koordinaten: true, tags: {} },
            { lokal_id: 5, person: 'Weg, Knoten', adresse: 'Breiter Weg 5', stadtteil: 'Altstadt', stadtteil_id: 3,
              kategorie: 'fehlend', osm_id: null, osm_id_lokal: 905, ohne_koordinaten: false, tags: {} },
            { lokal_id: 6, person: 'Zu, Ordnen', adresse: 'Breiter Weg 6', stadtteil: 'Altstadt', stadtteil_id: 3,
              kategorie: 'zuordnen', osm_id: 906, osm_id_lokal: null, match_typ: 'name', sicher: true, ohne_koordinaten: false,
              koordinaten: { abstand_m: 2 }, geaenderte_attribute: ['position'], fremde_attribute: [], tag_diffs: [] },
        ],
        nur_osm: [{ id: 999, lat: 52.2, lon: 11.7, tags: { name: 'Unbekannt' } }],
        nicht_freigegeben: [],
    };
}

beforeEach(() => {
    globalThis.CONFIG = { apiBase: 'http://api' };
    localStorage.clear();
    seite = laden(['frontend/js/pages/osm.js']).komponente('osmAbgleich');
    seite.daten = daten();
});

describe('OSM-Abgleich: Kategorien und fremde Tags', () => {
    it('zählt nach Kategorie; nur fremde Tags = in Ordnung, solange sie behalten werden', () => {
        expect(seite.kategorie(seite.daten.steine[1])).toBe('ok');
        expect(seite.zaehler()).toMatchObject({ neu: 2, fehlend: 1, zuordnen: 1, geaendert: 1, ok: 1, alle: 6, nur_osm: 1 });

        seite.fremdeTagsSetzen('entfernen');
        expect(seite.kategorie(seite.daten.steine[1])).toBe('geaendert');
        expect(seite.zaehler()).toMatchObject({ geaendert: 2, ok: 0 });
        expect(seite.attributOptionen().map(o => o.a)).toEqual(['fixme', 'wikidata']);
        expect(localStorage.getItem('osm-fremde-tags')).toBe('entfernen');
    });

    it('zeigt fremde Tags nur beim Entfernen als Unterschied', () => {
        const rosa = seite.daten.steine[1];
        expect(seite.sichtbareTags(rosa)).toEqual([]);
        expect(seite.tagHinweis(rosa.tag_diffs[2])).toBe('fremd – bleibt');
        seite.fremdeTags = 'entfernen';
        expect(seite.sichtbareTags(rosa).map(d => d.tag)).toEqual(['fixme']);
        expect(seite.tagHinweis(rosa.tag_diffs[2])).toBe('fremd – wird entfernt');
    });
});

describe('OSM-Abgleich: Filter', () => {
    it('filtert nach Ansicht, Attribut, Stadtteil und Suche', () => {
        expect(seite.gefilterteSteine().map(s => s.lokal_id)).toEqual([1]);
        seite.ansichtWaehlen('neu');
        expect(seite.gefilterteSteine().map(s => s.lokal_id)).toEqual([3, 4]);

        seite.attributUmschalten('wikidata');
        expect(seite.ansicht).toBe('geaendert');
        expect(seite.gefilterteSteine().map(s => s.lokal_id)).toEqual([1]);
        seite.attributUmschalten('wikidata');
        seite.attributUmschalten('position');
        expect(seite.gefilterteSteine()).toEqual([]);
        seite.attributUmschalten('wikidata');
        expect(seite.attributFilter).toEqual(['position', 'wikidata']);
        expect(seite.attributText()).toBe('Position (lat/lon), wikidata');
        expect(seite.gefilterteSteine().map(s => s.lokal_id)).toEqual([1]);

        seite.ansichtWaehlen('fehlend');
        expect(seite.attributFilter).toEqual([]);
        seite.ansichtWaehlen('alle');
        seite.stadtteilFilter = '9';
        expect(seite.gefilterteSteine().map(s => s.lokal_id)).toEqual([2]);
        seite.stadtteilFilter = '';
        seite.suche = '905';
        expect(seite.gefilterteSteine().map(s => s.lokal_id)).toEqual([5]);
    });

    it('zeigt alle Änderungen des Knotens, der Attributfilter wählt nur Steine und markiert', () => {
        const stein = seite.daten.steine[0];
        stein.geaenderte_attribute = ['wikidata', 'name'];
        stein.tag_diffs[2] = diff('name', 'Dr. Max Cohn', 'Max Cohn');
        seite.attributUmschalten('wikidata');
        expect(seite.sichtbareTags(stein).map(d => d.tag)).toEqual(['name', 'wikidata']);
        expect(seite.tagKlasse(stein.tag_diffs[3])).toBe('wd-abweichend osm-gefiltert');
        expect(seite.tagKlasse(stein.tag_diffs[2])).toBe('wd-abweichend');
        seite.nurUnterschiede = false;
        expect(seite.sichtbareTags(stein)).toHaveLength(4);
    });

    it('markiert bei „position“ die Koordinaten', () => {
        seite.attributUmschalten('position');
        expect(seite.tagGefiltert(diff('lat', '1', '2'))).toBe(true);
        expect(seite.tagGefiltert(diff('wikidata', 'Q1', 'Q2'))).toBe(false);
    });

    it('behält gewählte Attribute in der Liste', () => {
        seite.attributUmschalten('wikidata');
        seite.attributUmschalten('name');
        seite.stadtteilFilter = '9';
        expect(seite.attributOptionen().map(o => o.a)).toEqual(['name', 'wikidata']);
        seite.attributeLeeren();
        expect(seite.attributText()).toBe('Alle Attribute');
    });

    it('zeigt Tags, die entfernt werden, nur beim Entfernen', () => {
        const stein = seite.daten.steine[0];
        stein.tag_diffs.push(diff('wikipedia', null, 'de:Max Cohn', { fremd: true }));
        stein.fremde_attribute = ['wikipedia'];
        seite.attributUmschalten('wikidata');
        expect(seite.sichtbareTags(stein).map(d => d.tag)).toEqual(['wikidata']);
        seite.fremdeTagsSetzen('entfernen');
        expect(seite.sichtbareTags(stein).map(d => d.tag)).toEqual(['wikidata', 'wikipedia']);
    });
});

describe('OSM-Abgleich: Auswahl', () => {
    it('wählt nur exportierbare Steine (neu mit Koordinaten, fehlend, geändert)', () => {
        seite.ansichtWaehlen('alle');
        seite.alleWaehlen();
        expect(Object.keys(seite.auswahl).map(Number).sort()).toEqual([1, 3, 5]);
        expect(seite.korbText()).toBe('3 Stein(e) ausgewählt (1 neu, 1 fehlend, 1 geändert)');
        seite.auswahlLeeren();
        expect(seite.anzahlAuswahl()).toBe(0);
    });

    it('zeigt ausgewählte Steine außerhalb des Filters und wählt sie auf Wunsch ab', () => {
        seite.ansichtWaehlen('alle');
        seite.alleWaehlen();
        seite.stadtteilFilter = '9';
        expect(seite.ausgeblendeteAuswahl().map(s => s.lokal_id)).toEqual([1, 3, 5]);
        seite.umschalten(seite.daten.steine[1]);
        expect(seite.ausgeblendeteAuswahl().map(s => s.lokal_id)).toEqual([1, 3, 5]);
        seite.ausgeblendeteAbwaehlen();
        expect(Object.keys(seite.auswahl).map(Number)).toEqual([2]);
        expect(seite.ausgewaehlteSteine().map(s => s.person)).toEqual(['Blum, Rosa']);
    });

    it('bietet ausgebaute Steine ohne Knoten nicht an, geänderte schon', () => {
        seite.daten.steine[4].ausgebaut = true;   // fehlend
        seite.daten.steine[0].ausgebaut = true;   // geändert (z. B. Präfix in OSM noch nicht gesetzt)
        expect(seite.waehlbar(seite.daten.steine[4])).toBe(false);
        expect(seite.waehlbar(seite.daten.steine[0])).toBe(true);
        const h = new Headers({ 'X-Osm-Neu': '0', 'X-Osm-Geaendert': '1', 'X-Osm-Unveraendert': '0', 'X-Osm-Ausgebaut': '2' });
        expect(seite.hinweisAusHeadern(h)).toContain('2 ausgebaut ohne Knoten übersprungen');
    });

    it('übernimmt die Wahl der fremden Tags in die Adresse der Gesamtdatei', () => {
        expect(seite.gesamtUrl()).toBe('http://api/export/osm/datei?fremde_tags=behalten');
    });

    it('liest den Hinweis aus den Antwort-Headern', () => {
        const h = new Headers({ 'X-Osm-Neu': '1', 'X-Osm-Geaendert': '2', 'X-Osm-Unveraendert': '0', 'X-Osm-Veraltet': '3' });
        expect(seite.hinweisAusHeadern(h)).toContain('1 neu, 2 geändert, 0 unverändert');
        expect(seite.hinweisAusHeadern(h)).toContain('3 Knoten wurden seit dem gespeicherten Stand');
    });
});

describe('OSM-Abgleich: Einbindung in index.html', () => {
    it('steckt in der Export-Komponente', () => {
        const doc = new DOMParser().parseFromString(lesen('frontend/index.html'), 'text/html');
        const finde = (wurzel, sel) => {
            for (const el of wurzel.querySelectorAll('*')) {
                if (el.matches(sel)) return el;
                if (el.tagName === 'TEMPLATE') { const t = finde(el.content, sel); if (t) return t; }
            }
            return null;
        };
        const exp = finde(doc, '[x-data="exportPage"]');
        expect(exp).not.toBeNull();
        expect(finde(exp, '[x-data="osmAbgleich"]')).not.toBeNull();
    });
});
