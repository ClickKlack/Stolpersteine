/**
 * Gemeinsame Helfer für Stolpersteine und Stolperschwellen (stolpersteine.typ = 'stein' | 'schwelle').
 * Eine Schwelle hat keine Hauptperson, sondern eine Bezeichnung (Gruppe/Institution);
 * die Personen, an die sie erinnert, stehen in stein.personen bzw. zählen in stein.personen_anzahl.
 */

window.istSchwelle = function (stein) {
    return !!stein && stein.typ === 'schwelle';
};

/** Anzeigename: Person („Dr. Max Cohn“) bzw. „Stolperschwelle: Bezeichnung“ */
window.steinName = function (stein, { geburtsname = false, kurz = false } = {}) {
    if (!stein) return '';
    if (istSchwelle(stein)) {
        const b = (stein.bezeichnung || '').trim() || '(ohne Bezeichnung)';
        return kurz ? b : 'Stolperschwelle: ' + b;
    }
    let name = [stein.titel, stein.vorname, stein.nachname].filter(Boolean).join(' ');
    if (geburtsname && stein.geburtsname) name += ' (geb. ' + stein.geburtsname + ')';
    return name;
};

/** Name einer Person für Listen: „Titel Vorname Nachname geb. X“ */
window.personName = function (p) {
    if (!p) return '';
    return [p.titel, p.vorname, p.nachname].filter(Boolean).join(' ') + (p.geburtsname ? ' geb. ' + p.geburtsname : '');
};
