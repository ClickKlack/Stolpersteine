/**
 * Wikitext in Freitextfeldern (Verlegeort-Beschreibung, Hinweis) als lesbarer Text für Anzeigen.
 * Gleiche Regeln wie backend/src/Service/Wikitext.php (klartext):
 * [[Lemma|Text]] → Text, [[Lemma]] → Lemma, <br /> → „ – “, ''kursiv''/'''fett''' → Text, &nbsp; → Leerzeichen.
 * Eingabefelder zeigen weiter den Wikitext, weil er so in den Wikipedia-Export geht.
 */
window.wikiKlartext = function (text) {
    if (!text) return '';
    return String(text)
        .replace(/&nbsp;|\u00A0/g, ' ')
        .replace(/'{2,}/g, '')
        .replace(/\[\[([^|\[\]]+)(?:\|([^\[\]]*))?\]\]/g, (_, ziel, anzeige) => (anzeige && anzeige.trim()) || ziel.trim())
        .replace(/\s*(<br\s*\/?>\s*)+/gi, ' – ')
        .replace(/\s+/g, ' ')
        .replace(/^ – | – $/g, '')
        .trim();
};

/** Text auf n Zeichen kürzen, mit „ …“ */
window.kuerzen = function (text, n) {
    text = text || '';
    return text.length > n ? text.substring(0, n) + ' …' : text;
};
