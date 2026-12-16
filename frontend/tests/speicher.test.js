import { describe, it, expect, beforeAll } from 'vitest';
import { laden } from './laden.js';

let seite;
beforeAll(() => { seite = laden(['frontend/js/pages/speicher.js']).komponente('speicherPage'); });

describe('Seite Speicher', () => {
    it('groesse formatiert in B, kB, MB, GB', () => {
        expect(seite.groesse(512)).toBe('512 B');
        expect(seite.groesse(2048)).toBe('2 kB');
        expect(seite.groesse(381_000_000)).toBe('381 MB');
        expect(seite.groesse(1_234_000_000)).toBe('1,23 GB');
    });
    it('balken: absteigend, ohne leere, Breite relativ zum größten', () => {
        const b = seite.balken([{ name: 'a', bytes: 50 }, { name: 'b', bytes: 0 }, { name: 'c', bytes: 200 }]);
        expect(b.map(x => x.name)).toEqual(['c', 'a']);
        expect(b.map(x => x.breite)).toEqual([100, 25]);
    });
    it('Verlauf: Punkte über die Breite verteilt, größter Wert oben', () => {
        seite.daten = { verlauf: [{ datum: '2026-12-15', gesamt_bytes: 100 }, { datum: '2026-12-16', gesamt_bytes: 300 }] };
        const p = seite.verlaufPunkte;
        expect(p[0].x).toBe(8);
        expect(p[1].x).toBe(592);
        expect(p[1].y).toBeLessThan(p[0].y);
        expect(seite.verlaufLinie.startsWith('M8.0 ')).toBe(true);
    });
    it('Vollbilder: Auswahl, Summe und Fristprüfung', () => {
        seite.vbDaten = { loeschbar: [{ pfad: 'a.jpg', bytes: 100 }, { pfad: 'b.jpg', bytes: 300 }] };
        seite.vbAlleWaehlen(false);
        expect(seite.vbGewaehlt).toEqual([]);
        seite.vbAuswahl = { 'b.jpg': true, 'weg.jpg': true };
        expect(seite.vbGewaehlt.map(d => d.pfad)).toEqual(['b.jpg']);
        seite.vbAlleWaehlen(true);
        expect(seite.vbGewaehltBytes).toBe(400);
        seite.vbFristNeu = '0';
        expect(seite.vbFristGueltig).toBe(true);
        seite.vbFristNeu = '-3';
        expect(seite.vbFristGueltig).toBe(false);
        expect(seite.vbGrundName('sha1')).toContain('SHA-1');
    });
});

