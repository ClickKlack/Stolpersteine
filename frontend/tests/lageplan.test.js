import { describe, it, expect, beforeAll } from 'vitest';
import { laden } from './laden.js';

let L;
beforeAll(() => { laden(['frontend/js/lageplan.js'], ['Lageplan']); L = globalThis.Lageplan; });

describe('Lageplan: Koordinaten', () => {
    const lat0 = 52.1205, lon0 = 11.6276;

    it('Ursprung ist 0/0', () => {
        const p = L.zuLokal(lat0, lon0, lat0, lon0);
        expect(p.x).toBeCloseTo(0, 9);
        expect(p.y).toBeCloseTo(0, 9);
    });
    it('zuWgs ist die Umkehrung von zuLokal (Zentimetergenauigkeit)', () => {
        for (const [x, y] of [[0.12, -0.24], [-3.5, 7.25], [0, 0.096]]) {
            const g = L.zuWgs(x, y, lat0, lon0);
            const p = L.zuLokal(g.lat, g.lon, lat0, lon0);
            expect(p.x).toBeCloseTo(x, 6);
            expect(p.y).toBeCloseTo(y, 6);
        }
    });
    it('rechnet ungefähr 111 km je Breitengrad', () => {
        expect(L.zuLokal(lat0 + 0.001, lon0, lat0, lon0).y).toBeCloseTo(111.32, 2);
    });
    it('Längengrade schrumpfen mit cos(Breite)', () => {
        const x = L.zuLokal(lat0, lon0 + 0.001, lat0, lon0).x;
        expect(x).toBeCloseTo(111.32 * Math.cos(lat0 * Math.PI / 180), 2);
    });
});

describe('Lageplan: Maße', () => {
    it('Stein 9,6 cm, Raster 12 cm', () => {
        expect(L.STEIN).toBe(0.096);
        expect(L.RASTER).toBe(0.12);
    });
});

describe('Lageplan.rasterPositionen', () => {
    const R = 0.12;
    const pos = (map, id) => { const p = map.get(id); return [+(p.x / R).toFixed(3), +(p.y / R).toFixed(3)]; };

    it('2×2-Raster um die Mitte, Zeile 1 oben', () => {
        const m = L.rasterPositionen([
            { id: 1, pos_x: 1, pos_y: 1 }, { id: 2, pos_x: 2, pos_y: 1 },
            { id: 3, pos_x: 1, pos_y: 2 }, { id: 4, pos_x: 2, pos_y: 2 },
        ], 2, 2);
        expect(pos(m, 1)).toEqual([-0.5, 0.5]);
        expect(pos(m, 2)).toEqual([0.5, 0.5]);
        expect(pos(m, 3)).toEqual([-0.5, -0.5]);
        expect(pos(m, 4)).toEqual([0.5, -0.5]);
    });
    it('ohne Raster: eine Reihe, zentriert', () => {
        const m = L.rasterPositionen([{ id: 1 }, { id: 2 }, { id: 3 }], 0, 0);
        expect([1, 2, 3].map(id => pos(m, id))).toEqual([[-1, 0], [0, 0], [1, 0]]);
    });
    it('Steine ohne oder mit doppelter Zelle füllen freie Zellen zeilenweise', () => {
        const m = L.rasterPositionen([
            { id: 1, pos_x: 1, pos_y: 1 },
            { id: 2, pos_x: 1, pos_y: 1 },   // doppelt → nächste freie Zelle (2/1)
            { id: 3 },                        // → (1/2)
        ], 2, 2);
        expect(pos(m, 2)).toEqual([0.5, 0.5]);
        expect(pos(m, 3)).toEqual([-0.5, -0.5]);
    });
    it('Raster wächst mit Positionen außerhalb der Vorgabe', () => {
        const m = L.rasterPositionen([{ id: 1, pos_x: 3, pos_y: 1 }], 2, 1);
        expect(pos(m, 1)).toEqual([1, 0]);
    });
});
