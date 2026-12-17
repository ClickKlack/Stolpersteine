// Export → Wikidata: Filter, Auswahl für QuickStatements, Blockbildung, Feld-Editor ↔ JSON
import { describe, it, expect, beforeEach } from 'vitest';
import { laden, lesen } from './laden.js';

let seite;

const feld = (s, status, qs = []) => ({ s, status, soll: 'soll', ist: ['ist'], qs });

function daten() {
    return {
        stand: { geladen_am: '2026-12-17T12:00:00+01:00', objekte: 3 },
        felder: {
            stein: [
                { schluessel: 'P625', feld: 'P625', name: 'Koordinaten', typ: 'koordinate', fuehrend: 'db' },
                { schluessel: 'P18', feld: 'P18', name: 'Bild', typ: 'commons', fuehrend: 'pruefen' },
                { schluessel: 'Lde', feld: 'Lde', name: 'Label', typ: 'label', fuehrend: 'db' },
            ],
            schwelle: [],
        },
        feld_zaehler: { P625: 2, P18: 1 },
        steine: [
            { id: 1, typ: 'stein', name: 'Cohn, Max', adresse: 'Breiter Weg 1', stadtteil: 'Altstadt', stadtteil_id: 3, qid: 'Q1',
              kategorie: 'unterschiede', felder: [feld('P625', 'abweichend', ['-Q1|P625|@1/1', 'Q1|P625|@2/2']), feld('P18', 'abweichend', ['-Q1|P18|"a"', 'Q1|P18|"b"']), feld('Lde', 'gleich')] },
            { id: 2, typ: 'stein', name: 'Blum, Rosa', adresse: 'Breiter Weg 2', stadtteil: 'Buckau', stadtteil_id: 9, qid: 'Q2',
              kategorie: 'unterschiede', felder: [feld('P625', 'fehlt', ['Q2|P625|@3/3'])] },
            { id: 3, typ: 'stein', name: 'Neu, Paul', adresse: 'Breiter Weg 3', stadtteil: 'Altstadt', stadtteil_id: 3, qid: null,
              kategorie: 'fehlt', fehlt_art: 'ohne', kandidaten: [], felder: [], anlage_qs: ['CREATE', 'LAST|P31|Q26703203', 'LAST|Lde|"x"'] },
            { id: 4, typ: 'stein', name: 'Abel, Kurt', adresse: 'Breiter Weg 4', stadtteil: 'Altstadt', stadtteil_id: 3, qid: 'Q4',
              kategorie: 'ok', felder: [feld('P625', 'gleich')] },
        ],
        nur_wikidata: [],
        personen: {},
        hinweise: [],
        zusammenfassung: {},
    };
}

beforeEach(() => {
    seite = laden(['frontend/js/pages/wikidata.js']).komponente('wikidataAbgleich');
    seite.daten = daten();
});

describe('Wikidata-Abgleich: Filter', () => {
    it('filtert nach Ansicht, Stadtteil, Feld und Suche', () => {
        expect(seite.gefilterteSteine().map(s => s.id)).toEqual([1, 2]);
        seite.stadtteilFilter = '3';
        expect(seite.gefilterteSteine().map(s => s.id)).toEqual([1]);
        seite.stadtteilFilter = '';
        seite.feldFilter = 'P18';
        expect(seite.gefilterteSteine().map(s => s.id)).toEqual([1]);
        seite.feldFilter = '';
        seite.ansicht = 'alle';
        seite.suche = 'q4';
        expect(seite.gefilterteSteine().map(s => s.id)).toEqual([4]);
    });

    it('zeigt nur Unterschiede, mit „alle Felder“ auch gleiche', () => {
        const s = seite.daten.steine[0];
        expect(seite.sichtbareFelder(s).map(f => f.s)).toEqual(['P625', 'P18']);
        seite.alleFelder = true;
        expect(seite.sichtbareFelder(s).map(f => f.s)).toEqual(['P625', 'P18', 'Lde']);
    });
});

describe('Wikidata-Abgleich: QuickStatements', () => {
    it('„Sichtbare auswählen“ nimmt nur Felder, bei denen die DB führt', () => {
        seite.alleWaehlen();
        expect(Object.keys(seite.auswahl).sort()).toEqual(['1|P625', '2|P625']);
        expect(seite.qsText()).toBe('-Q1|P625|@1/1\nQ1|P625|@2/2\nQ2|P625|@3/3');
    });

    it('Prüffelder: fehlender Wikidata-Wert wird mitgewählt, echte Abweichung nur mit „+ Prüffälle“', () => {
        seite.daten.steine[1].felder.push(feld('P18', 'fehlt', ['Q2|P18|"c.jpg"']));
        seite.alleWaehlen();
        expect(Object.keys(seite.auswahl).sort()).toEqual(['1|P625', '2|P18', '2|P625']);
        expect(seite.brauchtPruefung(seite.daten.steine[0], seite.daten.steine[0].felder[1])).toBe(true);
        expect(seite.brauchtPruefung(seite.daten.steine[1], seite.daten.steine[1].felder[1])).toBe(false);
        seite.auswahlLeeren();
        seite.feldFilter = 'P18';
        seite.alleWaehlen(true);
        expect(Object.keys(seite.auswahl).sort()).toEqual(['1|P18', '2|P18']);
    });

    it('Neuanlagen ohne Kandidat werden mit ausgewählt', () => {
        seite.ansicht = 'fehlt';
        seite.alleWaehlen();
        expect(seite.anlageAuswahl).toEqual({ 3: true });
        expect(seite.qsText()).toBe('CREATE\nLAST|P31|Q26703203\nLAST|Lde|"x"');
    });

    it('teilt in Blöcke, ohne die Zeilen eines Steins zu trennen', () => {
        seite.ansicht = 'alle';
        seite.alleWaehlen();
        expect(seite.qsBloecke().map(x => x.length)).toEqual([6], 'Vorgabe: alles in einem Block');
        seite.qsBlock = 3;
        expect(seite.qsBloecke().map(x => x.length)).toEqual([3, 3]);
        seite.qsBlock = 2;   // CREATE-Block (3 Zeilen) bleibt trotzdem ganz
        expect(seite.qsBloecke().map(x => x.length)).toEqual([2, 1, 3]);
        seite.qsBlockNr = 2;
        expect(seite.qsText().startsWith('CREATE')).toBe(true);
    });

    it('Link für QuickStatements: Zeilen mit ||, sonst |', () => {
        seite.auswahl = { '2|P625': true };
        expect(seite.qsLink()).toBe('https://quickstatements.toolforge.org/#/v1=' + encodeURIComponent('Q2|P625|@3/3'));
    });
});

describe('Wikidata-Abgleich: Feld-Editor', () => {
    it('Zeilen → JSON → Zeilen ist verlustfrei, leere Angaben entfallen', () => {
        const roh = [
            { schluessel: 'P793', feld: 'P793', name: 'Verlegung', typ: 'item', wert: 'Q3010369',
              qualifikatoren: [{ feld: 'P585', typ: 'datum', wert: '[[STEIN.VERLEGEDATUM_ISO]]' }],
              fuehrend: 'db', modus: 'enthaelt', uebernahme: 'STEIN.VERLEGEDATUM', anlage: true },
            { schluessel: 'P973_liste', feld: 'P973', name: 'URL', typ: 'url', wert: 'https://x/[[ORT.STADTTEIL_LISTE_URL]]',
              fuehrend: 'db', modus: 'menge', muster: '^https://x/', anlage: true },
            { schluessel: 'P186', feld: 'P186', name: 'Material', typ: 'item', wert: 'Q39782', fuehrend: 'anlage', anlage: true },
        ];
        const json = seite.zeilenAlsJson(roh.map(z => seite.zeileNormalisieren(z)));
        expect(JSON.parse(json)).toEqual(roh);
    });
});

describe('Wikidata-Abgleich: lesbare Werte', () => {
    it('ersetzt bekannte QIDs und Qualifikatoren, sonst leer', () => {
        seite.daten.bezeichnungen = { Q87740213: 'Hecklinger Straße', Q3010369: 'Einweihung' };
        expect(seite.lesbar('Q87740213 (P670: 3)')).toBe('Hecklinger Straße (Hausnummer: 3)');
        expect(seite.lesbar('Q3010369 (P585: 2008-05-14)')).toBe('Einweihung (Zeitpunkt: 2008-05-14)');
        expect(seite.lesbar('Q999 (P999: x)')).toBe('');
        expect(seite.lesbar('52.13/11.6')).toBe('');
        expect(seite.lesbar(null)).toBe('');
    });
});

describe('Wikidata-Abgleich: Einbindung in index.html', () => {
    it('steckt in der Export-Komponente (kein überzähliges </div> davor)', () => {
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
        expect(finde(exp, '[x-data="wikidataAbgleich"]')).not.toBeNull();
    });
});
