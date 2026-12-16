// Gleiche Regeln wie backend/src/Service/Wikitext.php (siehe backend/tests/Unit/Service/WikitextTest.php)
import { describe, it, expect, beforeAll, vi } from 'vitest';
import { laden } from './laden.js';

beforeAll(() => laden(['frontend/js/wikitext.js']));

describe('wikiKlartext', () => {
    it('löst Links auf und macht aus Umbrüchen Gedankenstriche', () => {
        expect(wikiKlartext("vor dem Haus [[Breiter Weg (Magdeburg)|Breiter Weg]]\nHof<br />links"))
            .toBe('vor dem Haus Breiter Weg – Hof – links');
    });
    it('entfernt Fett/Kursiv und &nbsp;', () => {
        expect(wikiKlartext("'''fett''' und ''kursiv''")).toBe('fett und kursiv');
        expect(wikiKlartext('a&nbsp;b')).toBe('a b');
    });
    it('nimmt das Ziel bei leerem Anzeigetext', () => {
        expect(wikiKlartext('[[Ziel| ]]')).toBe('Ziel');
    });
    it('liefert leeren Text für null/undefined', () => {
        expect(wikiKlartext(null)).toBe('');
        expect(wikiKlartext(undefined)).toBe('');
    });
});

describe('kuerzen', () => {
    it('kürzt nur lange Texte', () => {
        expect(kuerzen('abcdef', 3)).toBe('abc …');
        expect(kuerzen('abc', 3)).toBe('abc');
        expect(kuerzen(null, 3)).toBe('');
    });
});

describe('wikiSyntax', () => {
    const faelle = {
        'sauber':          ["Hof\n[[Breiter Weg]]", []],
        'br':              ['a<br />b', ['br']],
        'html':            ['<span>x</span>', ['html']],
        'vorlage':         ['{{Coordinate}}', ['vorlage']],
        'extern':          ['[https://example.org Text]', ['extern']],
        'klammer offen':   ['[[Breiter Weg', ['klammer']],
        'klammer umbruch': ["[[Breiter\nWeg]]", ['klammer']],
        'leer':            ['[[ ]]', ['leer']],
        'leerer Text':     ['[[Ziel| ]]', ['leer']],
        'namensraum':      ['[[Kategorie:Magdeburg]]', ['namensraum']],
        'datei':           ['[[:Datei:X.jpg]]', ['namensraum']],
        'anker':           ['[[#A]]', ['anker']],
    };
    for (const [name, [text, codes]] of Object.entries(faelle)) {
        it(name, () => expect(wikiSyntax(text).map(p => p.code)).toEqual(codes));
    }
    it('bietet für <br /> eine Korrektur an', () => {
        expect(wikiSyntax('a<br>b')[0].fix).toBeTruthy();
    });
});

describe('wikiLemmaSyntax / wikiHatLinks', () => {
    it('prüft Lemmata', () => {
        expect(wikiLemmaSyntax('Breiter Weg (Magdeburg)')).toEqual([]);
        expect(wikiLemmaSyntax('')).toEqual([]);
        expect(wikiLemmaSyntax('[[Breiter Weg]]')[0].code).toBe('lemma');
        expect(wikiLemmaSyntax('https://de.wikipedia.org/wiki/X')[0].code).toBe('lemma');
    });
    it('erkennt Links', () => {
        expect(wikiHatLinks('a [[B]] c')).toBe(true);
        expect(wikiHatLinks('a [[B')).toBe(false);
        expect(wikiHatLinks(null)).toBe(false);
    });
});

describe('wikiStatus / wikiOeffnen', () => {
    it('ordnet Status zu, Unbekanntes als Fehler', () => {
        expect(wikiStatus({ status: 'ok' }).klasse).toBe('wp-ok');
        expect(wikiStatus({ status: 'ok', automatisch: true }).klasse).toBe('wp-info');
        expect(wikiStatus({ status: 'gibtsnicht' })).toBe(WIKI_STATUS.fehler);
    });
    it('baut die Adresse mit Abschnitt', () => {
        const open = vi.spyOn(window, 'open').mockImplementation(() => null);
        wikiOeffnen('Breiter Weg (Magdeburg)#Geschichte und Gegenwart');
        expect(open).toHaveBeenCalledWith(
            'https://de.wikipedia.org/wiki/Breiter_Weg_(Magdeburg)#Geschichte_und_Gegenwart', '_blank', 'noopener');
        open.mockRestore();
    });
});
