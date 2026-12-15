/**
 * Wikitext in Freitextfeldern (Verlegeort-Beschreibung, historische Bemerkung, Hinweis am Stein).
 * Erlaubt: Wikilinks [[Lemma]] / [[Lemma|Text]] und echte Zeilenumbrüche (der Wikipedia-Export macht <br /> daraus).
 * Gleiche Regeln wie backend/src/Service/Wikitext.php.
 */

/** Lesbarer Text für Anzeigen: [[Lemma|Text]] → Text, Umbrüche → „ – “ */
window.wikiKlartext = function (text) {
    if (!text) return '';
    return String(text)
        .replace(/&nbsp;| /g, ' ')
        .replace(/'{2,}/g, '')
        .replace(/\[\[([^|\[\]\n]+)(?:\|([^\[\]\n]*))?\]\]/g, (_, ziel, anzeige) => (anzeige && anzeige.trim()) || ziel.trim())
        .replace(/[ \t]*(<br\s*\/?>|\r?\n)[\s]*/gi, '\n')
        .trim()
        .replace(/\n+/g, ' – ')
        .replace(/\s+/g, ' ');
};

/** Text auf n Zeichen kürzen, mit „ …“ */
window.kuerzen = function (text, n) {
    text = text || '';
    return text.length > n ? text.substring(0, n) + ' …' : text;
};

const WIKI_NAMENSRAEUME = ['datei', 'file', 'bild', 'image', 'kategorie', 'category', 'vorlage', 'template',
    'wikipedia', 'wp', 'benutzer', 'user', 'hilfe', 'help', 'portal', 'spezial', 'special'];

/** Syntaxprüfung eines Freitextfelds → [{code, meldung, fix?}] */
window.wikiSyntax = function (text) {
    text = text || '';
    const p = {};
    if (/<br\s*\/?>/i.test(text)) {
        p.br = { meldung: 'HTML-Umbruch „<br />“: bitte echte Zeilenumbrüche (Enter) verwenden, der Wikipedia-Export setzt <br /> selbst.',
                 fix: 'In Zeilenumbrüche umwandeln' };
    }
    const html = text.match(/<(?!br\s*\/?>)\/?([a-z][a-z0-9]*)[^>]*>/i);
    if (html) p.html = { meldung: 'HTML „<' + html[1] + '>“ wird nicht unterstützt (Website und Exporte zeigen es als Text).' };
    if (text.includes('{{') || text.includes('}}')) p.vorlage = { meldung: 'Vorlagen „{{…}}“ werden nicht unterstützt.' };
    if (/(^|[^\[])\[(https?:)?\/\//i.test(text)) p.extern = { meldung: 'Externe Links „[http…]“ werden nicht unterstützt – nur Wikilinks „[[…]]“.' };
    const ohneLinks = text.replace(/\[\[[^\[\]\n]+\]\]/g, '');
    if (ohneLinks.includes('[[') || ohneLinks.includes(']]')) {
        p.klammer = { meldung: 'Link-Klammern unvollständig: „[[“ und „]]“ müssen paarweise in einer Zeile stehen.' };
    }
    for (const m of text.matchAll(/\[\[([^\[\]\n|]*)(?:\|([^\[\]\n]*))?\]\]/g)) {
        const ziel = m[1], anzeige = m[2];
        const ns = (ziel.match(/^\s*:?\s*([^:]+?)\s*:/) || [])[1];
        if (!ziel.trim() || (anzeige !== undefined && !anzeige.trim())) {
            p.leer = { meldung: 'Leerer Link „' + m[0] + '“.' };
        } else if (ns && WIKI_NAMENSRAEUME.includes(ns.toLowerCase())) {
            p.namensraum = { meldung: 'Link in den Namensraum „' + ns + ':“ gehört nicht in die Ortsangabe.' };
        } else if (ziel.trim().startsWith('#')) {
            p.anker = { meldung: 'Link „' + m[0] + '“ zeigt nur auf einen Abschnitt der Liste selbst.' };
        }
    }
    return Object.entries(p).map(([code, v]) => ({ code, ...v }));
};

/** Syntaxprüfung eines Lemma-Felds (nur Artikelname) */
window.wikiLemmaSyntax = function (lemma) {
    lemma = (lemma || '').trim();
    if (!lemma) return [];
    if (/[\[\]{}|<>]/.test(lemma)) return [{ code: 'lemma', meldung: 'Nur den Artikelnamen eintragen, ohne [[ ]], | oder Vorlagen.' }];
    if (/^https?:\/\//i.test(lemma)) return [{ code: 'lemma', meldung: 'Bitte den Artikelnamen eintragen, nicht die Adresse der Seite.' }];
    return [];
};

/** Hat der Text Wikilinks? (sonst ist keine Abfrage bei Wikipedia nötig) */
window.wikiHatLinks = function (text) {
    return /\[\[[^\[\]\n]+\]\]/.test(text || '');
};

/** Symbol und CSS-Klasse je Status der Linkprüfung */
window.WIKI_STATUS = {
    ok:            { symbol: '✓', klasse: 'wp-ok' },
    weiterleitung: { symbol: '↪', klasse: 'wp-info' },
    automatisch:   { symbol: 'ℹ', klasse: 'wp-info' },
    bkl:           { symbol: '⚠', klasse: 'wp-warn' },
    anker_fehlt:   { symbol: '⚠', klasse: 'wp-warn' },
    fehlt:         { symbol: '✗', klasse: 'wp-fehler' },
    ungueltig:     { symbol: '✗', klasse: 'wp-fehler' },
    fehler:        { symbol: '?', klasse: 'wp-warn' },
    syntax:        { symbol: '⚠', klasse: 'wp-warn' },
};
window.wikiStatus = function (l) {
    return WIKI_STATUS[l.automatisch ? 'automatisch' : l.status] || WIKI_STATUS.fehler;
};

/** Wikipedia-Seite (mit Abschnitt) in neuem Tab öffnen */
window.wikiOeffnen = function (ziel) {
    const [seite, anker] = String(ziel).split('#');
    window.open('https://de.wikipedia.org/wiki/' + encodeURIComponent(seite.trim().replace(/ /g, '_'))
        + (anker ? '#' + encodeURIComponent(anker.trim().replace(/ /g, '_')) : ''), '_blank', 'noopener');
};

/**
 * Prüfanzeige unter einem Feld. Nutzung (innerhalb einer Seitenkomponente):
 *   <div x-data="wikiPruefer(() => form.beschreibung, v => form.beschreibung = v)" @focusout="pruefen(true)">
 *   <div x-data="wikiPruefer(() => editObj.wikipedia_name, null, 'lemma')" @focusout="pruefen(true)">
 * lesen/schreiben greifen auf das Feld der umgebenden Seitenkomponente zu.
 * Syntax wird beim Tippen geprüft, die Links beim Verlassen des Felds oder per Knopf.
 * Speichern wird nie verhindert.
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('wikiPruefer', (lesen, schreiben = null, art = 'text') => ({
        art,
        links: [],
        geprueft: null,      // Text, für den „links“ gilt
        laeuft: false,
        fehler: null,

        get wert() {
            try { return lesen() ?? ''; } catch { return ''; }   // Maske noch nicht geöffnet
        },
        set wert(v) {
            if (schreiben) schreiben(v);
        },
        get syntax() {
            return art === 'lemma' ? wikiLemmaSyntax(this.wert) : wikiSyntax(this.wert);
        },
        get pruefbar() {
            const w = String(this.wert || '').trim();
            return art === 'lemma' ? (w !== '' && this.syntax.length === 0) : wikiHatLinks(w);
        },
        get aktuell() {
            return this.geprueft !== null && this.geprueft === this.wert;
        },
        get sichtbareLinks() {
            return this.aktuell ? this.links : [];
        },

        fix(code) {
            if (code === 'br') {
                this.wert = String(this.wert).replace(/[ \t]*<br\s*\/?>[ \t]*/gi, '\n');
            }
        },

        async pruefen(stumm = false) {
            if (!this.pruefbar || this.aktuell || this.laeuft) return;
            const text = this.wert;
            this.laeuft = true;
            this.fehler = null;
            try {
                const res = await api.post('/wikipedia/pruefen', art === 'lemma' ? { lemma: text } : { text });
                this.links    = res.links || [];
                this.geprueft = text;
            } catch (e) {
                if (!stumm) this.fehler = 'Prüfung bei Wikipedia fehlgeschlagen: ' + (e.message || e);
            } finally {
                this.laeuft = false;
            }
        },
    }));
});
