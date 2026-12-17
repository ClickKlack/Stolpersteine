// Die Platzhalter-Legende der Export-Seite muss zu den Platzhaltern im ExportService passen.
import { describe, it, expect, beforeAll } from 'vitest';
import { laden, lesen } from './laden.js';

const PUNKT = /\[\[([A-Z_]+\.[A-Z_0-9]+)\]\]/g;
let legende, php;

beforeAll(() => {
    const seite = laden(['frontend/js/pages/export.js']).komponente('exportPage');
    const wikidata = laden(['frontend/js/pages/wikidata.js']).komponente('wikidataAbgleich');
    legende = new Set();
    for (const gruppen of [...Object.values(seite.tplPlatzhalter), ...Object.values(seite.osmPlatzhalter),
                           ...Object.values(wikidata.wdPlatzhalter)]) {
        for (const g of gruppen) {
            expect(g.gruppe).toBeTruthy();
            for (const item of g.items) {
                expect(item.info, item.key).toBeTruthy();
                for (const m of item.key.matchAll(PUNKT)) legende.add(m[1]);
            }
        }
    }
    // Platzhalter des ExportService und der Wikidata-Abfrage ([[STADT.WIKIDATA]])
    php = new Set([...lesen('backend/src/Service/ExportService.php').matchAll(PUNKT),
                   ...lesen('backend/src/Service/WikidataAbgleichService.php').matchAll(PUNKT)].map(m => m[1]));
});

describe('Platzhalter-Legende (export.js, wikidata.js) ↔ ExportService.php', () => {
    it('jeder Platzhalter des ExportService steht in der Legende', () => {
        expect([...php].filter(p => !legende.has(p))).toEqual([]);
    });
    it('die Legende nennt keine Platzhalter, die es nicht gibt', () => {
        expect([...legende].filter(p => !php.has(p))).toEqual([]);
    });
    it('findet überhaupt Platzhalter (Schutz gegen leere Mengen)', () => {
        expect(php.size).toBeGreaterThan(40);
    });
});
