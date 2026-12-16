// Website: Suchvorschläge (website/assets/js/site.js)
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { laden } from './laden.js';

let v;
const treffer = [{ titel: 'Cohn, Max', url: '/person/1' }, { titel: 'Cohn, Rosa', url: '/person/2' }];

beforeEach(() => {
    v = laden(['website/assets/js/site.js']).komponente('vorschlaege');
    globalThis.fetch = vi.fn(async () => ({ ok: true, json: async () => treffer }));
});
afterEach(() => { delete globalThis.fetch; });

describe('vorschlaege', () => {
    it('fragt erst ab 3 Zeichen', async () => {
        v.q = 'Co ';
        await v.laden();
        expect(fetch).not.toHaveBeenCalled();
        expect(v.offen).toBe(false);
    });
    it('lädt Vorschläge mit kodierter Suche', async () => {
        v.q = ' Cohn & Söhne ';
        await v.laden();
        expect(fetch.mock.calls[0][0]).toBe('/daten/vorschlaege?q=Cohn%20%26%20S%C3%B6hne');
        expect(v.liste).toEqual(treffer);
        expect(v.offen).toBe(true);
        expect(v.aktiv).toBe(-1);
    });
    it('schließt bei Serverfehler und leerer Liste', async () => {
        v.q = 'Cohn';
        fetch.mockResolvedValueOnce({ ok: false });
        await v.laden();
        expect(v.offen).toBe(false);
        fetch.mockResolvedValueOnce({ ok: true, json: async () => [] });
        await v.laden();
        expect(v.offen).toBe(false);
    });
    it('Pfeiltasten laufen ringsum über das Eingabefeld (-1)', async () => {
        v.q = 'Cohn';
        await v.laden();
        v.weiter(1); expect(v.aktiv).toBe(0);
        v.weiter(1); expect(v.aktiv).toBe(1);
        v.weiter(1); expect(v.aktiv).toBe(-1);
        v.weiter(-1); expect(v.aktiv).toBe(1);
    });
    it('Enter ohne Auswahl schickt das Formular normal ab', async () => {
        v.q = 'Cohn';
        await v.laden();
        const ereignis = { preventDefault: vi.fn() };
        v.waehlen(ereignis);
        expect(ereignis.preventDefault).not.toHaveBeenCalled();
    });
    it('Escape/schliessen setzt die Auswahl zurück', async () => {
        v.q = 'Cohn';
        await v.laden();
        v.weiter(1);
        v.schliessen();
        expect(v.offen).toBe(false);
        expect(v.aktiv).toBe(-1);
    });
});
