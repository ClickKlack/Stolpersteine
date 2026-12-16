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
