// Website: Filter wirken sofort (website/assets/js/site.js, form[data-sofort])
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { laden } from './laden.js';

const FORMULAR = `
    <form class="filterleiste" action="/steine" method="get" data-sofort>
        <select name="zustand"><option value="">alle</option><option value="beschaedigt">beschädigt</option></select>
        <input type="checkbox" name="mit_foto" value="1">
        <button type="submit" class="nur-ohne-js">Anzeigen</button>
    </form>
    <form action="/suche" method="get"><input name="q"></form>`;

beforeEach(() => {
    sessionStorage.clear();
    document.body.innerHTML = FORMULAR;
});

describe('Filter sofort anwenden', () => {
    it('schickt das Formular bei Änderung ab und merkt sich das Feld', () => {
        laden(['website/assets/js/site.js']);
        const form = document.querySelector('form[data-sofort]');
        form.requestSubmit = vi.fn();
        const zustand = form.querySelector('[name="zustand"]');
        zustand.value = 'beschaedigt';
        zustand.dispatchEvent(new Event('change', { bubbles: true }));
        expect(form.requestSubmit).toHaveBeenCalledOnce();
        expect(sessionStorage.getItem('sofort-fokus')).toBe('/steine|zustand');
    });

    it('lässt Formulare ohne data-sofort in Ruhe', () => {
        laden(['website/assets/js/site.js']);
        const suche = document.querySelector('form[action="/suche"]');
        suche.requestSubmit = vi.fn();
        suche.querySelector('input').dispatchEvent(new Event('change', { bubbles: true }));
        expect(suche.requestSubmit).not.toHaveBeenCalled();
    });

    it('setzt nach dem Neuladen den Fokus zurück auf das geänderte Feld (einmalig)', () => {
        sessionStorage.setItem('sofort-fokus', '/steine|mit_foto');
        laden(['website/assets/js/site.js']);
        expect(document.activeElement).toBe(document.querySelector('[name="mit_foto"]'));
        expect(sessionStorage.getItem('sofort-fokus')).toBe(null);
    });
});
