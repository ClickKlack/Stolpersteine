// Website: Orientierung beim Scrollen (website/assets/js/site.js)
// Kopf am Handy aus-/einblenden, aktueller Abschnitt in der Sprungleiste, „Nach oben“-Knopf.
import { describe, it, expect, beforeAll, beforeEach, vi } from 'vitest';
import { laden } from './laden.js';

let y = 0;
let schmal = true;
const wurzel = document.documentElement;

function scrollen(nach) {
    y = nach;
    window.dispatchEvent(new Event('scroll'));
}

beforeAll(() => {
    document.body.innerHTML = `
        <header class="kopf"><input id="kopf-feld"></header>
        <main>
            <nav class="sprungleiste"><ul>
                <li><a href="#buchstabe-A" data-sprung="A">A</a></li>
                <li><a href="#buchstabe-B" data-sprung="B">B</a></li>
            </ul></nav>
            <section id="buchstabe-A" data-sprung="A"></section>
            <section id="buchstabe-B" data-sprung="B"></section>
        </main>
        <a class="nach-oben" href="#" hidden></a>`;

    vi.useFakeTimers({ toFake: ['Date'] });
    vi.stubGlobal('requestAnimationFrame', (cb) => { cb(); return 0; });
    vi.stubGlobal('matchMedia', (q) => ({ get matches() { return q.includes('max-width') && schmal; }, addEventListener() {} }));
    Object.defineProperty(window, 'scrollY', { configurable: true, get: () => y });
    Object.defineProperty(window, 'innerHeight', { configurable: true, value: 600 });
    Object.defineProperty(wurzel, 'scrollHeight', { configurable: true, value: 5000 });
    Object.defineProperty(document.querySelector('.kopf'), 'offsetHeight', { configurable: true, value: 100 });

    // Layout: Leiste klebt bei 50 px, Abschnitt A beginnt bei 300, B bei 1500 (Dokumentkoordinaten)
    document.querySelector('.sprungleiste').getBoundingClientRect = () => ({ top: 0, bottom: 50, left: 0, right: 300, width: 300 });
    // Leiste 300 px breit; A liegt sichtbar, B rechts außerhalb (seitlich gescrollt)
    const ul = document.querySelector('.sprungleiste ul');
    ul.getBoundingClientRect = () => ({ top: 0, bottom: 50, left: 0, right: 300, width: 300 });
    ul.scrollBy = vi.fn();
    const lage = { A: 20, B: 400 };
    document.querySelectorAll('.sprungleiste a').forEach((a) => {
        a.getBoundingClientRect = () => ({ left: lage[a.dataset.sprung], right: lage[a.dataset.sprung] + 30, width: 30 });
    });
    const anfang = { A: 300, B: 1500 };
    document.querySelectorAll('section[data-sprung]').forEach((s) => {
        s.getBoundingClientRect = () => ({ top: anfang[s.dataset.sprung] - y });
    });

    laden(['website/assets/js/site.js']);
});

beforeEach(() => {
    // Sperren nach Klicks in der Leiste (400 ms) aus vorherigen Tests ablaufen lassen
    vi.setSystemTime(Date.now() + 1000);
    schmal = true;
    document.activeElement?.blur?.();
    scrollen(0);
});

const aktiv = () => document.querySelector('.sprungleiste a[aria-current]')?.dataset.sprung ?? null;
const kopfWeg = () => wurzel.classList.contains('kopf-weg');

describe('Kopf am Handy', () => {
    it('markiert die Seite als JavaScript-fähig', () => {
        expect(wurzel.classList.contains('js')).toBe(true);
    });

    it('verschwindet beim Herunter- und kommt beim Hochscrollen zurück', () => {
        scrollen(400);
        expect(kopfWeg()).toBe(true);
        scrollen(380);
        expect(kopfWeg()).toBe(false);
        scrollen(800);
        expect(kopfWeg()).toBe(true);
    });

    it('ignoriert kleine Bewegungen, zählt sie aber zusammen', () => {
        scrollen(400);
        scrollen(395);
        expect(kopfWeg()).toBe(true);
        scrollen(390);
        expect(kopfWeg()).toBe(false);
    });

    it('ist ganz oben immer sichtbar', () => {
        scrollen(400);
        scrollen(500);
        scrollen(90);
        expect(kopfWeg()).toBe(false);
    });

    it('bleibt sichtbar, solange im Kopf getippt wird', () => {
        document.getElementById('kopf-feld').focus();
        scrollen(400);
        expect(kopfWeg()).toBe(false);
    });

    it('bleibt auf breiten Fenstern immer stehen', () => {
        schmal = false;
        scrollen(400);
        scrollen(900);
        expect(kopfWeg()).toBe(false);
    });
});

describe('Sprungleiste', () => {
    it('markiert den Abschnitt, der gerade unter der Leiste liegt', () => {
        expect(aktiv()).toBe(null);
        scrollen(260);              // A beginnt bei 40 < 50 + 16
        expect(aktiv()).toBe('A');
        scrollen(1460);
        expect(aktiv()).toBe('B');
        expect(document.querySelector('[data-sprung="B"]').getAttribute('aria-current')).toBe('location');
        scrollen(1000);
        expect(aktiv()).toBe('A');
    });

    it('scrollt die Leiste seitlich, damit der markierte Eintrag sichtbar ist', () => {
        const ul = document.querySelector('.sprungleiste ul');
        scrollen(260);
        ul.scrollBy.mockClear();
        scrollen(1460);
        expect(ul.scrollBy).toHaveBeenCalledOnce();
        expect(ul.scrollBy.mock.calls[0][0].left).toBe(400 - (300 - 30) / 2);
        ul.scrollBy.mockClear();
        scrollen(1000);             // A ist sichtbar: nichts tun
        expect(ul.scrollBy).not.toHaveBeenCalled();
    });

    it('markiert am Seitenende den letzten Abschnitt', () => {
        scrollen(4400);             // 4400 + 600 = scrollHeight
        expect(aktiv()).toBe('B');
    });

    it('Klick markiert sofort und blendet am Handy den Kopf aus', () => {
        scrollen(260);
        document.querySelector('.sprungleiste a[data-sprung="B"]').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        expect(aktiv()).toBe('B');
        expect(kopfWeg()).toBe(true);
    });
});

describe('Nach oben', () => {
    it('erscheint erst nach anderthalb Bildschirmhöhen', () => {
        schmal = false;
        const knopf = document.querySelector('.nach-oben');
        scrollen(800);
        expect(knopf.hidden).toBe(true);
        scrollen(1000);
        expect(knopf.hidden).toBe(false);
        scrollen(100);
        expect(knopf.hidden).toBe(true);
    });

    it('zeigt sich am Handy nur mit dem Kopf (beim Hochscrollen)', () => {
        const knopf = document.querySelector('.nach-oben');
        scrollen(2000);
        expect(knopf.hidden).toBe(true);
        scrollen(1900);
        expect(knopf.hidden).toBe(false);
        scrollen(2100);
        expect(knopf.hidden).toBe(true);
    });
});
