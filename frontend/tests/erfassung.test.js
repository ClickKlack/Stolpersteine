import { describe, it, expect, beforeAll } from 'vitest';
import { laden } from './laden.js';

let seite;
beforeAll(() => { seite = laden(['frontend/js/pages/erfassung.js']).komponente('erfassungPage'); });

// Rahmen 100×100 an Position (x, y) (linke obere Ecke)
const r = (id, x, y, w = 100, h = 100) => ({ id, r: { x0: x, y0: y, x1: x + w, y1: y + h } });
const ids = (zeilen) => zeilen.map(z => z.map(e => e.id));

describe('_zeilen / _reihenfolge', () => {
    it('leere und einelementige Listen', () => {
        expect(seite._zeilen([])).toEqual([]);
        expect(ids(seite._zeilen([r(1, 0, 0)]))).toEqual([[1]]);
    });
    it('Zeilen oben nach unten, je Zeile links nach rechts', () => {
        const liste = [r(4, 220, 250), r(2, 120, 10), r(1, 0, 0), r(3, 0, 240), r(5, 240, 5)];
        expect(ids(seite._zeilen(liste))).toEqual([[1, 2, 5], [3, 4]]);
        expect(seite._reihenfolge(liste).map(e => e.id)).toEqual([1, 2, 5, 3, 4]);
    });
    it('schief fotografierte Reihe (Versatz unter halber Steinhöhe) bleibt eine Zeile', () => {
        const liste = [r(1, 0, 0), r(2, 110, 20), r(3, 220, 40)];
        expect(ids(seite._zeilen(liste))).toEqual([[1, 2, 3]]);
    });
    it('Versatz über halber Steinhöhe ergibt neue Zeile', () => {
        const liste = [r(1, 0, 0), r(2, 110, 60)];
        expect(ids(seite._zeilen(liste))).toEqual([[1], [2]]);
    });
    it('ändert die Eingabeliste nicht', () => {
        const liste = [r(2, 120, 0), r(1, 0, 0)];
        seite._zeilen(liste);
        expect(liste.map(e => e.id)).toEqual([2, 1]);
    });
});

describe('_rasterPositionen', () => {
    const ecken = (x, y, w = 100, h = 100) => [[x, y], [x + w, y], [x + w, y + h], [x, y + h]];

    it('Spalte/Zeile ab 1 aus der Lage auf dem Foto', () => {
        const pos = seite._rasterPositionen([
            { id: 11, ecken: ecken(0, 0) }, { id: 12, ecken: ecken(110, 5) },
            { id: 13, ecken: ecken(5, 115) },
        ]);
        expect(pos).toEqual({ 11: { x: 1, y: 1 }, 12: { x: 2, y: 1 }, 13: { x: 1, y: 2 } });
    });
    it('Ecken in beliebiger Reihenfolge (gedrehtes Foto)', () => {
        const pos = seite._rasterPositionen([
            { id: 1, ecken: [[200, 100], [100, 100], [100, 0], [200, 0]] },
            { id: 2, ecken: [[0, 0], [90, 0], [90, 100], [0, 100]] },
        ]);
        expect(pos).toEqual({ 2: { x: 1, y: 1 }, 1: { x: 2, y: 1 } });
    });
});

describe('Rahmen-Geometrie', () => {
    it('_normal sortiert Ecken und begrenzt auf ≥ 0', () => {
        expect(seite._normal({ x0: 50, y0: 80, x1: -10, y1: 20 })).toEqual({ x0: 0, y0: 20, x1: 50, y1: 80 });
    });
    it('_zuEcken / _ausEcken sind umkehrbar, gerundet auf 0,1 px', () => {
        const e = seite._zuEcken({ x0: 1.234, y0: 2, x1: 10.06, y1: 20 });
        expect(e).toEqual([[1.2, 2], [10.1, 2], [10.1, 20], [1.2, 20]]);
        expect(seite._ausEcken(e)).toEqual({ x0: 1.2, y0: 2, x1: 10.1, y1: 20 });
    });
    it('_zuEcken dreht um die Mitte, _eckenGeometrie liefert Rechteck und Winkel zurück', () => {
        const r = { x0: 0, y0: 40, x1: 200, y1: 60 };
        const e = seite._zuEcken(r, 10);
        // Mitte bleibt, oben rechts liegt tiefer als oben links (im Uhrzeigersinn, y nach unten)
        expect((e[0][0] + e[2][0]) / 2).toBeCloseTo(100, 1);
        expect((e[0][1] + e[2][1]) / 2).toBeCloseTo(50, 1);
        expect(e[1][1]).toBeGreaterThan(e[0][1]);
        const g = seite._eckenGeometrie(e);
        expect(g.winkel).toBeCloseTo(10, 1);
        expect(g.r.x1 - g.r.x0).toBeCloseTo(200, 0);
        expect(g.r.y1 - g.r.y0).toBeCloseTo(20, 0);
    });
    it('_eckenGeometrie: achsparallele Altdaten bleiben unverändert, auch in anderer Eckenreihenfolge', () => {
        expect(seite._eckenGeometrie([[10, 20], [50, 20], [50, 30], [10, 30]])).toEqual({ r: { x0: 10, y0: 20, x1: 50, y1: 30 }, winkel: 0 });
        // nach Drehen des Fotos um 90°: Ecken beginnen an anderer Stelle
        expect(seite._eckenGeometrie([[50, 20], [50, 30], [10, 30], [10, 20]])).toEqual({ r: { x0: 10, y0: 20, x1: 50, y1: 30 }, winkel: 0 });
    });
    it('_eckenGeometrie bringt den Winkel auf ±45° und tauscht dann Breite/Höhe', () => {
        // Rechteck 200×20, um 5° gedreht, Ecken um eine Position verschoben (Start oben rechts)
        const e = seite._zuEcken({ x0: 0, y0: 40, x1: 200, y1: 60 }, 5);
        const g = seite._eckenGeometrie([e[1], e[2], e[3], e[0]]);
        expect(g.winkel).toBeCloseTo(5, 1);
        expect(g.r.x1 - g.r.x0).toBeCloseTo(200, 0);
    });
    it('_schwellenRahmen: lange, flache Fläche → Schwelle mit Winkel; zu steil oder kurz → null', () => {
        const rr = (w, h, angle) => ({ center: { x: 500, y: 300 }, size: { width: w, height: h }, angle });
        const s = seite._schwellenRahmen(rr(800, 80, 3), 10, 0.9);
        expect(s.winkel).toBe(3);
        expect(s.r.x1 - s.r.x0).toBeGreaterThan(800);
        // opencv meldet Hochkant-Breite mit 90° Winkel: wird zu −2°
        expect(seite._schwellenRahmen(rr(80, 800, 88), 10, 0.9).winkel).toBe(-2);
        expect(seite._schwellenRahmen(rr(800, 80, 30), 10, 0.9)).toBeNull();
        expect(seite._schwellenRahmen(rr(300, 100, 0), 3, 0.9)).toBeNull();
        expect(seite._schwellenRahmen(rr(800, 80, 0), 10, 0.4)).toBeNull();
    });
    it('_innerhalb schließt den Rand ein', () => {
        const q = { x0: 0, y0: 0, x1: 10, y1: 10 };
        expect(seite._innerhalb([10, 10], q)).toBe(true);
        expect(seite._innerhalb([10.1, 5], q)).toBe(false);
    });
});

describe('_versatzFuer (durchgehende Nummern über alle Fotos)', () => {
    const fotos = [{ id: 5, zuschnitte: 3 }, { id: 7, zuschnitte: 4 }, { id: 9, zuschnitte: 2 }];
    it('zählt die Zuschnitte der Fotos davor', () => {
        expect(seite._versatzFuer(fotos, 5, 5, 3)).toBe(0);
        expect(seite._versatzFuer(fotos, 7, 5, 3)).toBe(3);
        expect(seite._versatzFuer(fotos, 9, 5, 3)).toBe(7);
    });
    it('gewähltes Foto zählt mit seiner aktuellen (ungespeicherten) Rahmenzahl', () => {
        expect(seite._versatzFuer(fotos, 9, 7, 6)).toBe(9);
        expect(seite._versatzFuer(fotos, 7, 7, 6)).toBe(3);
    });
});

describe('_positionsFoto (Übersichtsfoto für Rasterpositionen)', () => {
    const z = (foto) => ({ verlegeort_foto_id: foto });
    it('Foto mit den meisten Zuschnitten, bei Gleichstand das erste', () => {
        expect(seite._positionsFoto([z(3), z(5), z(5), z(7)], null)).toBe(5);
        expect(seite._positionsFoto([z(3), z(3), z(5), z(5)], null)).toBe(3);
        expect(seite._positionsFoto([], null)).toBe(null);
    });
    it('behält die bisherige Wahl, solange das Foto Zuschnitte hat', () => {
        expect(seite._positionsFoto([z(3), z(5), z(5)], 3)).toBe(3);
        expect(seite._positionsFoto([z(5), z(5)], 3)).toBe(5);
    });
});

describe('Stolperschwellen in der Zuordnung', () => {
    const vorschlag = [
        { vorschlag: { vorname: 'Ida', nachname: 'Rosenthal', jahrgang: null }, treffer: [{ id: 7 }], verknuepft_id: null, wahl: '7' },
        { vorschlag: { vorname: 'Kurt', nachname: 'Neu', jahrgang: 1890 }, treffer: [], verknuepft_id: null, wahl: 'neu' },
        { vorschlag: { vorname: 'Ohne', nachname: 'Wahl' }, treffer: [], verknuepft_id: null, wahl: '' },
        { vorschlag: { vorname: 'Schon', nachname: 'Da' }, treffer: [], verknuepft_id: 3, wahl: '3' },
    ];
    it('_schwellenPersonen schickt nur bestätigte, noch nicht verknüpfte Personen', () => {
        seite.bestand = [];
        expect(seite._schwellenPersonen({ aktion: 'schwelle', personenVorschlag: vorschlag })).toEqual([
            { person_id: 7 },
            { neu: { vorname: 'Kurt', nachname: 'Neu', jahrgang: 1890 } },
        ]);
    });
    it('Personen nur bei Schwellen (neu oder Bestandsschwelle)', () => {
        seite.bestand = [{ stein_id: 1, typ: 'stein' }, { stein_id: 2, typ: 'schwelle', bezeichnung: 'Landgericht' }];
        expect(seite._schwellenPersonen({ aktion: 'bestand', stein_id: 1, personenVorschlag: vorschlag })).toEqual([]);
        expect(seite._schwellenPersonen({ aktion: 'bestand', stein_id: 2, personenVorschlag: vorschlag })).toHaveLength(2);
        expect(seite.bestandName(seite.bestand[1])).toBe('Stolperschwelle: Landgericht');
    });
});

describe('Foto nur auf Commons (3c)', () => {
    it('beim Öffnen wird das Vollbild automatisch als Arbeitskopie geholt', async () => {
        const l = laden(['frontend/js/pages/erfassung.js']);
        Alpine.store('router', { pfad: ['ort', '232', '155'] });
        const aufrufe = [];
        globalThis.CONFIG = { apiBase: '' };
        globalThis.fetch = async () => ({ ok: false, status: 404 });   // Bild selbst wird hier nicht gebraucht
        globalThis.api = {
            get: async (u) => {
                aufrufe.push('GET ' + u);
                if (u === '/verlegeorte/232/erfassung') return { verlegeort: {}, fotos: [{ id: 153, foto_pfad: 'a.jpg' }, { id: 155, foto_pfad: null, wikimedia_commons: 'K.jpg' }] };
                if (u === '/verlegeort-fotos/155/erfassung') return { foto: { id: 155, foto_pfad: null, wikimedia_commons: 'K.jpg' }, verlegeort: {}, zuschnitte: [], bestand: [] };
                return { zuschnitte: [], bestand: [], vorschlaege: {} };
            },
            post: async (u) => { aufrufe.push('POST ' + u); return { id: 155, foto_pfad: 'neu.jpg', wikimedia_commons: 'K.jpg' }; },
        };
        const s = l.komponente('erfassungPage');
        s.$nextTick = async () => {};
        s.$refs = {};
        await s.init();
        s.destroy();
        expect(aufrufe.filter(a => a.startsWith('POST'))).toEqual(['POST /verlegeort-fotos/155/arbeitskopie']);
        expect(s.foto.foto_pfad).toBe('neu.jpg');
    });
});

describe('bildVorschau (api.js)', () => {
    it('Adresse mit Typ, Größe und Version aus dem Dateipfad', () => {
        laden(['frontend/js/api.js']);
        globalThis.CONFIG = { apiBase: '/api' };
        expect(window.bildVorschau('ortfoto', 12, '2026/12/a b.jpg', 800)).toBe('/api/bilder/ortfoto/12/800?v=2026%2F12%2Fa%20b.jpg');
        expect(window.bildVorschau('stein', 3)).toBe('/api/bilder/stein/3/320');
        expect(window.bildVorschau('stein', null, 'x.jpg')).toBeNull();
    });
});
