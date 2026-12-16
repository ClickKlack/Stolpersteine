import { describe, it, expect, beforeAll, vi } from 'vitest';
import { laden } from './laden.js';

let store;
beforeAll(() => {
    globalThis.CONFIG = { apiBase: '/api' };
    store = laden(['frontend/js/api.js', 'frontend/js/commons-abgleich.js']).stores.commonsAbgleich;
});

describe('Commons-Abgleich: Upload im Browser', () => {
    it('Foto herunterladen speichert unter dem Commons-Dateinamen, nicht unter dem Namen der Bild-API', async () => {
        store.ziel = { typ: 'verlegeort-foto', id: 87 };
        store.daten = { ziel: { foto_pfad: 'verlegeorte/297/a.jpg' } };
        store.upload = { dateiname: ' Stolpersteine Magdeburg Johannisbergstraße 5 ', v: { endung: 'jpg' } };

        globalThis.fetch = vi.fn(async () => new Response(new Blob(['x']), {
            status: 200, headers: { 'Content-Disposition': 'inline; filename="ortfoto_87.jpg"' },
        }));
        URL.createObjectURL = vi.fn(() => 'blob:test');
        URL.revokeObjectURL = vi.fn();
        let name = null;
        const klick = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () { name = this.download; });

        await store.fotoHerunterladen();

        expect(fetch).toHaveBeenCalledWith('/api/bilder/ortfoto/87/original?v=verlegeorte%2F297%2Fa.jpg', { credentials: 'include' });
        expect(name).toBe('Stolpersteine Magdeburg Johannisbergstraße 5.jpg');
        expect(store.upload.laedt).toBe(false);
        expect(store.upload.fehler).toBe(null);
        klick.mockRestore();
    });

    it('meldet einen Fehler, wenn das Foto nicht geladen werden kann', async () => {
        store.upload = { dateiname: 'X', v: { endung: 'jpg' } };
        globalThis.fetch = vi.fn(async () => new Response('', { status: 403 }));
        await store.fotoHerunterladen();
        expect(store.upload.fehler).toContain('403');
    });
});
