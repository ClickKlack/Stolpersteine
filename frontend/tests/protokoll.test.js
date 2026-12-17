import { describe, it, expect, beforeAll } from 'vitest';
import { laden } from './laden.js';

let seite;
let verlauf;
beforeAll(() => {
    const g = laden(['frontend/js/protokoll-hilfen.js', 'frontend/js/verlauf.js', 'frontend/js/pages/protokoll.js']);
    seite = g.komponente('protokollPage');
    verlauf = g.stores.verlauf;
});

const e = (id, zeit, benutzer = 'anna', tabelle = 'stolpersteine', aktion = 'UPDATE') =>
    ({ id, zeitpunkt: zeit, benutzer, tabelle, aktion, felder: [] });

describe('Seite Protokoll', () => {
    it('bündelt Massenläufe ab 5 Einträgen, Einzelnes bleibt einzeln', () => {
        const lauf = [10, 9, 8, 7, 6].map((id, i) => e(id, `2026-12-17 10:00:${String(50 - i * 10).padStart(2, '0')}`, 'migration-008'));
        const z = seite.zeilen([e(11, '2026-12-17 12:00:00'), ...lauf, e(5, '2026-12-17 09:00:00')]);
        expect(z.map(x => x.art)).toEqual(['eintrag', 'gruppe', 'eintrag']);
        expect(z[1].anzahl).toBe(5);
        expect(z[1].erster.id).toBe(10);
        expect(z[1].letzter.id).toBe(6);
    });

    it('bündelt nicht über Pausen, andere Tabellen oder Benutzer hinweg', () => {
        const z = seite.zeilen([
            e(5, '2026-12-17 10:00:00'), e(4, '2026-12-17 09:59:00'), e(3, '2026-12-17 09:58:00', 'bert'),
            e(2, '2026-12-17 09:57:00', 'anna', 'personen'), e(1, '2026-12-17 08:00:00'),
        ], 2);
        expect(z.map(x => x.art)).toEqual(['gruppe', 'eintrag', 'eintrag', 'eintrag']);
    });

    it('Zeitraum: Tagesbeginn in Ortszeit als UTC, „von … bis“ schließt den Endtag ein', () => {
        const jetzt = new Date(2026, 11, 17, 15, 30);
        seite.filter.zeitraum = 'heute';
        expect(seite.zeitgrenzen(jetzt)).toEqual({ von: seite.utc(new Date(2026, 11, 17)), bis: null });
        seite.filter.zeitraum = '7';
        expect(seite.zeitgrenzen(jetzt).von).toBe(seite.utc(new Date(2026, 11, 11)));
        seite.filter.zeitraum = 'eigen';
        seite.filter.von = '2026-12-01';
        seite.filter.bis = '2026-12-02';
        expect(seite.zeitgrenzen(jetzt)).toEqual({ von: seite.utc(new Date(2026, 11, 1)), bis: seite.utc(new Date(2026, 11, 3)) });
        seite.filter.zeitraum = 'alle';
        expect(seite.zeitgrenzen(jetzt)).toEqual({ von: null, bis: null });
    });

    it('Abfrage enthält nur gesetzte Filter', () => {
        Object.assign(seite.filter, { zeitraum: 'alle', benutzer: ['anna', 'bert'], typ: ['stein'], aktion: 'UPDATE', technisch: false, id: ' 42 ', q: '' });
        expect(seite.abfrage(2)).toBe('/audit?benutzer=anna%2Cbert&typ=stein&aktion=UPDATE&id=42&seite=2&pro_seite=100');
        Object.assign(seite.filter, { benutzer: [], typ: [], aktion: '', id: '', stadtteil: '7', feld: 'status', wert: ' freigegeben ' });
        expect(seite.abfrage(1)).toBe('/audit?stadtteil=7&feld=status&wert=freigegeben&seite=1&pro_seite=100');
        Object.assign(seite.filter, { stadtteil: '', feld: '', wert: 'x' });
        expect(seite.abfrage(1)).toBe('/audit?seite=1&pro_seite=100');
    });

    it('Kurzfassung: kurze Werte mit Pfeil, lange nur Feldname', () => {
        expect(seite.kurz({ felder: [
            { label: 'Status', alt: 'validierung', neu: 'freigegeben' },
            { label: 'Inschrift', alt: 'HIER WOHNTE\nA', neu: 'HIER WOHNTE\nB' },
            { label: 'Titel', alt: null, neu: 'Dr.' },
        ] })).toBe('Status: validierung → freigegeben · Inschrift · Titel: (leer) → Dr.');
        expect(seite.kurz({ aktion: 'UPDATE', felder: [], daten: null })).toBe('keine fachliche Änderung (nur Zeitstempel)');
        expect(seite.kurz({ aktion: 'INSERT', felder: [], daten: { id: 1 } })).toBe('');
    });

    it('Werte lesbar', () => {
        expect(seite.wert(null)).toBe('(leer)');
        expect(seite.wert('')).toBe('(leer)');
        expect(seite.wert(0)).toBe('0');
        expect(seite.wert([1])).toBe('[\n 1\n]');
    });

    it('Block: Zeitspanne nur bei verschiedenen Minuten, häufigste Felder zuerst', () => {
        const f = (...l) => l.map(label => ({ label }));
        const g = { erster: e(3, '2026-12-17 10:05:00'), letzter: e(1, '2026-12-17 10:00:00'), eintraege: [
            { felder: f('Foto', 'Prüfsumme') }, { felder: f('Foto') }, { felder: f('Status') },
        ] };
        expect(seite.spanne(g)).toMatch(/^ab \d\d:\d\d$/);
        expect(seite.spanne({ erster: g.erster, letzter: g.erster })).toBe('');
        expect(seite.blockFelder(g)).toBe('Foto, Prüfsumme, Status');
    });

    it('Ältere laden hängt an und überspringt Doppelte', async () => {
        const antworten = [{ eintraege: [e(2, '2026-12-17 09:00:00'), e(1, '2026-12-17 08:00:00')], gesamt: 3, seite: 2, pro_seite: 2 }];
        globalThis.api = { get: async () => antworten.shift() };
        seite.daten = { eintraege: [e(3, '2026-12-17 10:00:00'), e(2, '2026-12-17 09:00:00')], gesamt: 3, seite: 1, pro_seite: 2 };
        expect(seite.weitere).toBe(1);
        await seite.aeltereLaden();
        expect(seite.daten.eintraege.map(x => x.id)).toEqual([3, 2, 1]);
        expect(seite.weitere).toBe(0);
    });

    it('Zeitraum „seit letztem Wikipedia-Upload“ nutzt den Stichtag des Stadtteils', () => {
        seite.stichtage = { stadtteile: [{ stadtteil_id: 3, zuletzt: '2026-12-15 20:00:00' }] };
        Object.assign(seite.filter, { stadtteil: '3', zeitraum: 'wikipedia' });
        expect(seite.stichtag).toBe('2026-12-15 20:00:00');
        expect(seite.zeitgrenzen()).toEqual({ von: '2026-12-15 20:00:00', bis: null });
        seite.filter.stadtteil = '4';
        expect(seite.stichtag).toBeNull();
    });
});

describe('Verlauf (Feldhistorie)', () => {
    const eintraege = [   // neueste zuerst, wie von der API
        { id: 4, aktion: 'UPDATE', tabelle: 'stolpersteine', datensatz_id: 9, zeitpunkt: '2026-12-03 10:00:00', benutzer: 'b',
          felder: [{ feld: 'inschrift', alt: 'B', neu: 'C' }] },
        { id: 3, aktion: 'UPDATE', tabelle: 'personen', datensatz_id: 5, zeitpunkt: '2026-12-02 10:00:00', benutzer: 'b',
          felder: [{ feld: 'inschrift', alt: 'x', neu: 'y' }] },
        { id: 2, aktion: 'UPDATE', tabelle: 'stolpersteine', datensatz_id: 9, zeitpunkt: '2026-12-02 09:00:00', benutzer: 'a',
          felder: [{ feld: 'status', alt: 'neu', neu: 'ok' }, { feld: 'inschrift', alt: 'A', neu: 'B' }] },
        { id: 1, aktion: 'INSERT', tabelle: 'stolpersteine', datensatz_id: 9, zeitpunkt: '2026-12-01 09:00:00', benutzer: 'a',
          felder: [], daten: { inschrift: 'A', status: 'neu' } },
    ];

    it('Wertefolge eines Felds: Anlage, dann Änderungen; fremde Objekte zählen nicht', () => {
        expect(verlauf.feldVerlauf(eintraege, 'stolpersteine', 9, 'inschrift').map(w => [w.art, w.wert]))
            .toEqual([['angelegt', 'A'], ['geaendert', 'B'], ['geaendert', 'C']]);
    });

    it('ohne Anlage-Eintrag beginnt die Folge mit dem Wert davor', () => {
        expect(verlauf.feldVerlauf(eintraege.slice(0, 3), 'stolpersteine', 9, 'inschrift').map(w => [w.art, w.wert]))
            .toEqual([['vorher', 'A'], ['geaendert', 'B'], ['geaendert', 'C']]);
    });

    it('Store: aktueller Wert zuerst, fremde Einträge erkannt', () => {
        Object.assign(verlauf, { typ: 'stein', id: 9, feld: 'status', daten: { eintraege } });
        expect(verlauf.werte.map(w => w.wert)).toEqual(['ok', 'neu']);
        expect(verlauf.fremd(eintraege[1])).toBe(true);
        expect(verlauf.fremd(eintraege[0])).toBe(false);
    });
});
