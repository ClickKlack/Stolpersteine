import { describe, it, expect, beforeAll } from 'vitest';
import { laden } from './laden.js';

beforeAll(() => laden(['frontend/js/stein.js']));

describe('steinName / istSchwelle / personName', () => {
    const stein = { typ: 'stein', titel: 'Dr.', vorname: 'Max', nachname: 'Cohn', geburtsname: 'Levi' };
    const schwelle = { typ: 'schwelle', bezeichnung: 'Israelitisches Altenheim', vorname: null, nachname: null };

    it('Stein: Titel Vorname Nachname, auf Wunsch mit Geburtsname', () => {
        expect(steinName(stein)).toBe('Dr. Max Cohn');
        expect(steinName(stein, { geburtsname: true })).toBe('Dr. Max Cohn (geb. Levi)');
    });
    it('Datensätze ohne typ (alte Antworten) gelten als Stein', () => {
        expect(istSchwelle({ nachname: 'Cohn' })).toBe(false);
        expect(steinName({ vorname: 'Ida', nachname: 'West' })).toBe('Ida West');
    });
    it('Schwelle: Bezeichnung, lang mit Vorsatz', () => {
        expect(istSchwelle(schwelle)).toBe(true);
        expect(steinName(schwelle)).toBe('Stolperschwelle: Israelitisches Altenheim');
        expect(steinName(schwelle, { kurz: true })).toBe('Israelitisches Altenheim');
        expect(steinName({ typ: 'schwelle', bezeichnung: '  ' })).toBe('Stolperschwelle: (ohne Bezeichnung)');
    });
    it('leere Eingaben', () => {
        expect(steinName(null)).toBe('');
        expect(istSchwelle(undefined)).toBe(false);
        expect(personName(null)).toBe('');
    });
    it('personName mit Geburtsname', () => {
        expect(personName({ vorname: 'Rosa', nachname: 'Cohn', geburtsname: 'Levi' })).toBe('Rosa Cohn geb. Levi');
    });
});
