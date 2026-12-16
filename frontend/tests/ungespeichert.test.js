import { describe, it, expect, beforeEach, vi } from 'vitest';
import { laden } from './laden.js';

let stores;
beforeEach(() => { ({ stores } = laden(['frontend/js/ungespeichert.js'])); });

function seite(form) {
    return {
        ...ungespeichertMixin(),
        form: { ...form },
        modalOpen: true,
        save: vi.fn(async function () { this.modalOpen = false; }),
        closeModal: vi.fn(function () { this.modalOpen = false; }),
    };
}

describe('formGeaendert', () => {
    it('unverändert nach ausgangsstandMerken', () => {
        const s = seite({ name: 'Cohn', jahr: 1890, leer: null, liste: [1, 2] });
        s.ausgangsstandMerken();
        expect(s.formGeaendert()).toBe(false);
    });
    it('null, undefined und leerer Text gelten als gleich; Zahl und Text auch', () => {
        const s = seite({ a: null, b: 5 });
        s.ausgangsstandMerken();
        s.form.a = '';
        s.form.b = '5';
        s.form.neu = undefined;
        expect(s.formGeaendert()).toBe(false);
    });
    it('erkennt Änderungen, auch in Objekten und neuen Feldern', () => {
        const s = seite({ name: 'Cohn', liste: [1] });
        s.ausgangsstandMerken();
        s.form.liste = [1, 2];
        expect(s.formGeaendert()).toBe(true);
        s.form.liste = [1];
        s.form.zusatz = 'x';
        expect(s.formGeaendert()).toBe(true);
    });
    it('ausgangsstandUebernehmen nimmt bereits gespeicherte Felder heraus', () => {
        const s = seite({ foto: null, name: 'A' });
        s.ausgangsstandMerken();
        s.form.foto = 'x.jpg';
        s.ausgangsstandUebernehmen('foto');
        expect(s.formGeaendert()).toBe(false);
    });
    it('ohne offenes Modal oder Ausgangsstand nie geändert', () => {
        const s = seite({ a: 1 });
        expect(s.formGeaendert()).toBe(false);
        s.ausgangsstandMerken();
        s.form.a = 2;
        s.modalOpen = false;
        expect(s.formGeaendert()).toBe(false);
    });
});

describe('modalVerlassen', () => {
    it('ohne Änderungen: schließen und Aktion ausführen, ohne zu fragen', async () => {
        const s = seite({ a: 1 });
        s.ausgangsstandMerken();
        const aktion = vi.fn();
        await s.modalVerlassen(aktion);
        expect(s.closeModal).toHaveBeenCalled();
        expect(aktion).toHaveBeenCalled();
        expect(stores.ungespeichert.offen).toBe(false);
    });

    async function mitAntwort(antwort, saveSchliesst = true) {
        const s = seite({ a: 1 });
        if (!saveSchliesst) s.save = vi.fn(async () => {});
        s.ausgangsstandMerken();
        s.form.a = 2;
        const aktion = vi.fn();
        const lauf = s.modalVerlassen(aktion);
        expect(stores.ungespeichert.offen).toBe(true);
        stores.ungespeichert.antworten(antwort);
        await lauf;
        return { s, aktion };
    }

    it('„abbrechen“ lässt alles offen', async () => {
        const { s, aktion } = await mitAntwort('abbrechen');
        expect(s.modalOpen).toBe(true);
        expect(aktion).not.toHaveBeenCalled();
    });
    it('„verwerfen“ schließt ohne zu speichern', async () => {
        const { s, aktion } = await mitAntwort('verwerfen');
        expect(s.save).not.toHaveBeenCalled();
        expect(s.closeModal).toHaveBeenCalled();
        expect(aktion).toHaveBeenCalled();
    });
    it('„speichern“ speichert und führt die Aktion aus', async () => {
        const { s, aktion } = await mitAntwort('speichern');
        expect(s.save).toHaveBeenCalled();
        expect(aktion).toHaveBeenCalled();
    });
    it('fehlgeschlagenes Speichern: Formular bleibt offen, keine Aktion', async () => {
        const { s, aktion } = await mitAntwort('speichern', false);
        expect(s.modalOpen).toBe(true);
        expect(aktion).not.toHaveBeenCalled();
    });
    it('Vorprüfung false verhindert das Verlassen', async () => {
        const s = seite({ a: 1 });
        s._verlassenVorpruefung = () => false;
        await s.modalVerlassen();
        expect(s.closeModal).not.toHaveBeenCalled();
    });
    it('Escape bei offener Rückfrage schließt nur die Rückfrage', async () => {
        const s = seite({ a: 1 });
        s.ausgangsstandMerken();
        s.form.a = 2;
        const lauf = s.modalVerlassen();
        s.schliessenAnfragen();
        await lauf;
        expect(stores.ungespeichert.offen).toBe(false);
        expect(s.modalOpen).toBe(true);
    });
});
