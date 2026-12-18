/**
 * Export → Wikidata: Abgleich in alle Richtungen, Feld-Templates, akzeptierte Unterschiede.
 *
 * Nach Wikidata schreibt die App nicht selbst: Ausgewählte Unterschiede und Neuanlagen werden
 * zu QuickStatements zusammengestellt (Ausführung mit dem eigenen Konto auf quickstatements.toolforge.org).
 * Übernahmen in die DB laufen über /wikidata/uebernehmen bzw. den Commons-Abgleich (Bilder mit Lizenz).
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('wikidataAbgleich', () => ({
        tab: 'abgleich',

        // ── Abgleich ──
        daten: null,
        laden: false,
        neuLaden: false,
        fehler: null,
        stadtteilFilter: '',
        ansicht: 'unterschiede',
        feldFilter: '',
        suche: '',
        alleFelder: false,
        aufgeklappt: {},
        auswahl: {},        // „steinId|schluessel“ → true (QuickStatements)
        anlageAuswahl: {},  // steinId → true (CREATE-Block)
        busy: {},
        limit: 100,
        qsBlock: '',        // leer = alles in einem Block (QuickStatements verträgt beim Einfügen auch Tausende Zeilen)
        qsBlockNr: 0,

        // ── Akzeptiert ──
        akzeptiert: [],
        akzLaden: false,
        akzFehler: null,

        // ── Felder ──
        templates: [],
        feldTplLaden: false,
        feldTplFehler: null,
        tplRoh: {},

        KATEGORIEN: [
            { v: 'unterschiede', l: 'Mit Unterschieden' },
            { v: 'problem',      l: 'QID-Probleme' },
            { v: 'fehlt',        l: 'Fehlt in Wikidata' },
            { v: 'nur_wd',       l: 'Nur in Wikidata' },
            { v: 'ok',           l: 'In Ordnung' },
            { v: 'alle',         l: 'Alle' },
        ],
        STATUS_TEXT: {
            gleich: 'gleich', leer: '–', fehlt: 'fehlt in Wikidata', abweichend: 'abweichend',
            nur_wd: 'nur in Wikidata', akzeptiert: 'akzeptiert', uebernommen: 'übernommen',
        },
        MERKMAL_TEXT: {
            osm: 'OSM-Knoten', person: 'Person (P547)', name: 'Name', inschrift: 'Inschrift',
            naehe: 'Nähe ≤ 30 m', mehrdeutig: 'mehrdeutig',
        },
        FEHLT_TEXT: { sicher: 'sicherer Kandidat', moeglich: 'möglicher Kandidat', ohne: 'kein Objekt gefunden' },

        // =====================================================================
        // Laden
        // =====================================================================

        async init() {
            await this.abgleichLaden(false);
        },

        async abgleichLaden(neu) {
            this.laden    = true;
            this.neuLaden = !!neu;
            this.fehler   = null;
            try {
                this.daten = await api.get('/wikidata/abgleich' + (neu ? '?neu=1' : ''));
                this.auswahl = {};
                this.anlageAuswahl = {};
                this.aufgeklappt = {};
            } catch (e) {
                this.fehler = e.message || 'Abgleich fehlgeschlagen.';
            } finally {
                this.laden    = false;
                this.neuLaden = false;
            }
        },

        standText() {
            const am = this.daten?.stand?.geladen_am;
            if (!am) return 'noch kein Stand';
            const d = new Date(am);
            const min = Math.round((Date.now() - d.getTime()) / 60000);
            const alter = min < 60 ? min + ' min' : min < 2880 ? Math.round(min / 60) + ' h' : Math.round(min / 1440) + ' Tage';
            return 'Stand ' + d.toLocaleString('de-DE') + ' (vor ' + alter + '), ' + this.daten.stand.objekte + ' Objekte';
        },

        // =====================================================================
        // Filter und Anzeige
        // =====================================================================

        stadtteilOptionen() {
            if (!this.daten) return [];
            const m = new Map();
            for (const s of this.daten.steine) if (s.stadtteil_id) m.set(s.stadtteil_id, s.stadtteil);
            return [...m.entries()].map(([id, name]) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name, 'de'));
        },

        feldMeta(typ, schluessel) {
            return (this.daten?.felder?.[typ] || []).find(f => f.schluessel === schluessel)
                || (this.daten?.felder?.stein || []).find(f => f.schluessel === schluessel)
                || { schluessel, feld: schluessel, name: schluessel, fuehrend: 'db' };
        },

        /** Alle Feldschlüssel mit Unterschieden (für den Feldfilter) */
        feldOptionen() {
            if (!this.daten) return [];
            return Object.entries(this.daten.feld_zaehler).map(([s, n]) => {
                const m = this.feldMeta('stein', s);
                return { s, n, label: m.feld + (m.feld !== s ? ' (' + s + ')' : '') + ' ' + m.name };
            });
        },

        istUnterschied(f) {
            return ['fehlt', 'abweichend', 'nur_wd'].includes(f.status);
        },

        gefilterteSteine() {
            if (!this.daten) return [];
            const q = this.suche.trim().toLowerCase();
            return this.daten.steine.filter(s => {
                if (this.stadtteilFilter && String(s.stadtteil_id) !== String(this.stadtteilFilter)) return false;
                if (this.ansicht !== 'alle' && s.kategorie !== this.ansicht) return false;
                if (this.feldFilter && !s.felder.some(f => f.s === this.feldFilter && this.istUnterschied(f))) return false;
                if (q && !(s.name + ' ' + s.adresse + ' ' + (s.qid || '') + ' S' + s.id).toLowerCase().includes(q)) return false;
                return true;
            });
        },

        sichtbareSteine() {
            return this.gefilterteSteine().slice(0, this.limit);
        },

        gefilterteObjekte() {
            if (!this.daten) return [];
            const q = this.suche.trim().toLowerCase();
            return this.daten.nur_wikidata.filter(o => !q || ((o.label || '') + ' ' + o.qid).toLowerCase().includes(q));
        },

        sichtbareFelder(stein) {
            return stein.felder.filter(f => {
                if (this.feldFilter && f.s !== this.feldFilter) return false;
                if (this.alleFelder) return true;
                return this.istUnterschied(f) || f.status === 'akzeptiert' || f.status === 'uebernommen' || !!f.akzeptanz_veraltet;
            });
        },

        zaehlerUnterschiede(stein) {
            return stein.felder.filter(f => this.istUnterschied(f)).length;
        },

        statusFarbe(status) {
            return {
                gleich: 'wd-gleich', leer: 'wd-leer', fehlt: 'wd-fehlt', abweichend: 'wd-abweichend',
                nur_wd: 'wd-nurwd', akzeptiert: 'wd-akzeptiert', uebernommen: 'wd-gleich',
            }[status] || '';
        },

        personText(qid) {
            const p = this.daten?.personen?.[qid];
            if (!p) return '';
            return [p.label, [p.geboren, p.gestorben].filter(Boolean).join(' – ')].filter(Boolean).join(', ');
        },

        // Qualifikatoren in Klartext (Soll/Ist zeigen „Q87740213 (P670: 3)“)
        EIGENSCHAFTEN: { P670: 'Hausnummer', P585: 'Zeitpunkt', P281: 'PLZ', P580: 'Beginn', P582: 'Ende' },

        /** Lesbare Fassung eines Soll-/Ist-Werts, '' wenn es nichts zu übersetzen gibt */
        lesbar(text) {
            if (!text || typeof text !== 'string') return '';
            const namen = this.daten?.bezeichnungen || {};
            let geaendert = false;
            const t = text
                .replace(/\bQ\d+\b/g, q => (namen[q] ? (geaendert = true, namen[q]) : q))
                .replace(/\((P\d+): /g, (m, p) => (this.EIGENSCHAFTEN[p] ? (geaendert = true, '(' + this.EIGENSCHAFTEN[p] + ': ') : m));
            return geaendert ? t : '';
        },

        wikidataUrl(q) { return 'https://www.wikidata.org/wiki/' + q; },
        commonsUrl(datei) { return 'https://commons.wikimedia.org/wiki/File:' + encodeURIComponent(String(datei).replaceAll(' ', '_')); },
        commonsBild(datei) {
            return 'https://commons.wikimedia.org/wiki/Special:FilePath/' + encodeURIComponent(String(datei).replaceAll(' ', '_')) + '?width=160';
        },
        osmUrl(id) { return 'https://www.openstreetmap.org/node/' + id; },
        steinOeffnen(id) { navigateTo('stolpersteine', { openEditId: id }); },

        // =====================================================================
        // QuickStatements
        // =====================================================================

        auswahlSchluessel(stein, f) { return stein.id + '|' + f.s; },

        istGewaehlt(stein, f) { return !!this.auswahl[this.auswahlSchluessel(stein, f)]; },

        umschalten(stein, f) {
            const k = this.auswahlSchluessel(stein, f);
            if (this.auswahl[k]) delete this.auswahl[k]; else this.auswahl[k] = true;
        },

        /**
         * Muss der Unterschied geprüft werden? Nur bei „prüfen“-Feldern, wenn beide Seiten einen Wert haben.
         * Fehlt der Wert in Wikidata, wird er wie bei „DB führt“ ergänzt; fehlt er in der DB, gibt es „→ DB“.
         */
        brauchtPruefung(stein, f) {
            return this.feldMeta(stein.typ, f.s).fuehrend === 'pruefen' && f.status === 'abweichend';
        },

        /**
         * Alle sichtbaren Unterschiede mit QuickStatements wählen (Filter beachten).
         * Ohne mitPruefen bleiben echte Prüffälle (beide Seiten mit Wert) außen vor.
         */
        alleWaehlen(mitPruefen = false) {
            for (const s of this.gefilterteSteine()) {
                for (const f of s.felder) {
                    const fuehrend = this.feldMeta(s.typ, f.s).fuehrend;
                    const waehlbar = fuehrend === 'db' || (fuehrend === 'pruefen' && (mitPruefen || !this.brauchtPruefung(s, f)));
                    if (this.istUnterschied(f) && f.qs?.length && (!this.feldFilter || f.s === this.feldFilter) && waehlbar) {
                        this.auswahl[this.auswahlSchluessel(s, f)] = true;
                    }
                }
                if (s.kategorie === 'fehlt' && s.fehlt_art === 'ohne' && s.anlage_qs && !this.feldFilter) {
                    this.anlageAuswahl[s.id] = true;
                }
            }
        },

        auswahlLeeren() {
            this.auswahl = {};
            this.anlageAuswahl = {};
            this.qsBlockNr = 0;
        },

        anzahlAuswahl() {
            return Object.keys(this.auswahl).length + Object.keys(this.anlageAuswahl).length;
        },

        /** Gruppen von Zeilen (je Stein bzw. Neuanlage) – ein Block wird nie mitten in einer Gruppe geteilt */
        qsGruppen() {
            if (!this.daten) return [];
            const gruppen = [];
            for (const s of this.daten.steine) {
                const zeilen = [];
                for (const f of s.felder) {
                    if (this.auswahl[this.auswahlSchluessel(s, f)] && f.qs) zeilen.push(...f.qs);
                }
                if (zeilen.length) gruppen.push(zeilen);
                if (this.anlageAuswahl[s.id] && s.anlage_qs) gruppen.push(s.anlage_qs);
            }
            return gruppen;
        },

        qsBloecke() {
            const max = Math.max(1, parseInt(this.qsBlock, 10) || Infinity);
            const bloecke = [];
            let akt = [];
            for (const g of this.qsGruppen()) {
                if (akt.length && akt.length + g.length > max) {
                    bloecke.push(akt);
                    akt = [];
                }
                akt.push(...g);
            }
            if (akt.length) bloecke.push(akt);
            return bloecke;
        },

        qsText() {
            const b = this.qsBloecke();
            return (b[Math.min(this.qsBlockNr, b.length - 1)] || []).join('\n');
        },

        qsLink() {
            const text = this.qsText();
            if (!text) return null;
            const url = 'https://quickstatements.toolforge.org/#/v1=' + encodeURIComponent(text.split('\n').join('||'));
            return url.length <= 7000 ? url : null;
        },

        async qsKopieren() {
            try {
                await navigator.clipboard.writeText(this.qsText());
                this.$store.notify.success('QuickStatements kopiert.');
            } catch (e) {
                this.$store.notify.error('Kopieren nicht möglich – bitte im Textfeld markieren.');
            }
        },

        qsZusammenfassung() {
            const felder = new Set();
            for (const k of Object.keys(this.auswahl)) felder.add(k.split('|')[1]);
            const teile = [];
            if (felder.size) teile.push('Abgleich mit der Datenbank der Stolpersteine Magdeburg: ' + [...felder].sort().join(', '));
            const neu = Object.keys(this.anlageAuswahl).length;
            if (neu) teile.push(neu + ' neue Stolperstein-Objekte');
            return teile.join('; ');
        },

        // =====================================================================
        // Übernehmen (Wikidata → DB)
        // =====================================================================

        /** Wert, den die DB laut Abgleich hat (für die Prüfung „inzwischen geändert“) */
        altWert(stein, f) {
            if (f.uebernahme?.ziel === 'PERSON.WIKIDATA_ID') return stein.person_qid || '';
            if (f.uebernahme?.ziel === 'STEIN.VERLEGEDATUM') return '';
            return (f.soll || '').replace(/ \(P\d+: [^)]*\)/g, '');
        },

        async uebernehmen(stein, f) {
            const ue = f.uebernahme;
            if (!ue) return;
            if (ue.editor) {
                this.$store.notify.show('Inschrift laut Wikidata: ' + ue.wert + ' – im Stein-Editor übernehmen (Zeilenumbrüche setzen).', 'info');
                this.steinOeffnen(stein.id);
                return;
            }
            const k = 'ue|' + stein.id + '|' + f.s;
            this.busy[k] = true;
            try {
                if (ue.ziel === 'STEIN.WIKIMEDIA_COMMONS') {
                    if (!confirm('Bild „' + ue.wert + '“ aus Wikidata für Stein ' + stein.id + ' übernehmen? Die Lizenz wird von Commons geholt.')) return;
                    await api.post('/commons-abgleich/stein/' + stein.id, { datei: ue.wert });
                } else {
                    const res = await api.post('/wikidata/uebernehmen', {
                        eintraege: [{ stein_id: stein.id, ziel: ue.ziel, wert: ue.wert, alt: this.altWert(stein, f) }],
                    });
                    const r = res.ergebnis[0];
                    if (!r.ok) throw { message: r.fehler };
                    if (ue.ziel === 'PERSON.WIKIDATA_ID') stein.person_qid = r.wert;
                }
                f.status = 'uebernommen';
                this.$store.notify.success('Übernommen: ' + ue.wert);
            } catch (e) {
                this.$store.notify.error(e.message || 'Übernahme fehlgeschlagen.');
            } finally {
                delete this.busy[k];
            }
        },

        /** QID eines Kandidaten, Redirect-Ziels oder Vorschlags in die DB übernehmen */
        async qidSetzen(steinId, qid, alt) {
            const res = await api.post('/wikidata/uebernehmen', {
                eintraege: [{ stein_id: steinId, ziel: 'STEIN.WIKIDATA_ID', wert: qid, alt: alt || '' }],
            });
            const r = res.ergebnis[0];
            if (!r.ok) throw { message: r.fehler };
            const s = this.daten.steine.find(x => x.id === steinId);
            if (s) {
                s.qid = r.wert;
                s.kategorie = 'uebernommen';
                s.probleme = [];
            }
            return r;
        },

        async kandidatUebernehmen(stein, k) {
            if (k.bewertung !== 'sicher' && !confirm(k.qid + ' (' + (k.label || '') + ') als Objekt von ' + stein.name + ' übernehmen?')) return;
            await this.mitBusy('qid|' + stein.id, async () => {
                await this.qidSetzen(stein.id, k.qid, '');
                this.$store.notify.success(k.qid + ' übernommen – bitte neu abgleichen.');
            });
        },

        async redirectUebernehmen(stein, p) {
            await this.mitBusy('qid|' + stein.id, async () => {
                await this.qidSetzen(stein.id, p.ziel, stein.qid);
                this.$store.notify.success('QID auf ' + p.ziel + ' umgestellt.');
            });
        },

        sichereKandidaten() {
            if (!this.daten) return [];
            return this.daten.steine.filter(s => s.kategorie === 'fehlt' && s.fehlt_art === 'sicher');
        },

        async alleSicherenUebernehmen() {
            const liste = this.sichereKandidaten();
            if (!liste.length || !confirm(liste.length + ' sichere Zuordnung(en) übernehmen (mindestens zwei Merkmale passen)?')) return;
            await this.mitBusy('alle-sicheren', async () => {
                const res = await api.post('/wikidata/uebernehmen', {
                    eintraege: liste.map(s => ({ stein_id: s.id, ziel: 'STEIN.WIKIDATA_ID', wert: s.kandidaten[0].qid, alt: '' })),
                });
                for (const r of res.ergebnis) {
                    const s = this.daten.steine.find(x => x.id === r.stein_id);
                    if (s && r.ok) { s.qid = r.wert; s.kategorie = 'uebernommen'; }
                }
                const fehler = res.ergebnis.filter(r => !r.ok);
                this.$store.notify.success(res.uebernommen + ' QID(s) übernommen' + (fehler.length ? ', ' + fehler.length + ' abgelehnt' : '') + '.');
            });
        },

        async vorschlagZuordnen(o, v) {
            const frage = v.stein_qid
                ? 'Stein ' + v.stein_id + ' hat schon ' + v.stein_qid + '. Wirklich auf ' + o.qid + ' umstellen? (Dublette: besser zusammenführen)'
                : o.qid + ' dem Stein ' + v.stein_id + ' (' + v.name + ') zuordnen?';
            if (!confirm(frage)) return;
            await this.mitBusy('obj|' + o.qid, async () => {
                await this.qidSetzen(v.stein_id, o.qid, v.stein_qid || '');
                o.zugeordnet = v.stein_id;
                this.$store.notify.success(o.qid + ' zugeordnet.');
            });
        },

        // =====================================================================
        // Akzeptieren
        // =====================================================================

        async akzeptieren(stein, f) {
            const begr = prompt('Unterschied bei ' + this.feldMeta(stein.typ, f.s).name + ' akzeptieren – Begründung (optional):', '');
            if (begr === null) return;
            await this.mitBusy('akz|' + stein.id + '|' + f.s, async () => {
                const a = await api.post('/wikidata/akzeptieren', {
                    stein_id: stein.id, qid: stein.qid_ziel || stein.qid, feld: f.s,
                    soll: f.soll, ist: f.ist, begruendung: begr,
                });
                f.status_vorher = f.status;
                f.status = 'akzeptiert';
                f.akzeptiert = { id: a.id, begruendung: a.begruendung, von: a.erstellt_von, am: a.erstellt_am };
                delete this.auswahl[this.auswahlSchluessel(stein, f)];
            });
        },

        async kandidatAblehnen(stein, k) {
            const begr = prompt(k.qid + ' gehört nicht zu ' + stein.name + ' – Begründung (optional):', '');
            if (begr === null) return;
            await this.mitBusy('qid|' + stein.id, async () => {
                await api.post('/wikidata/akzeptieren', { stein_id: stein.id, qid: k.qid, feld: '_kandidat', begruendung: begr });
                stein.kandidaten = stein.kandidaten.filter(x => x.qid !== k.qid);
                if (!stein.kandidaten.length) stein.fehlt_art = 'ohne';
            });
        },

        async objektAkzeptieren(o) {
            const begr = prompt(o.qid + ' als „kein Stein der Datenbank“ akzeptieren – Begründung (z. B. Stein entfernt, andere Stadt):', '');
            if (begr === null) return;
            await this.mitBusy('obj|' + o.qid, async () => {
                const a = await api.post('/wikidata/akzeptieren', { stein_id: null, qid: o.qid, feld: '_objekt', begruendung: begr });
                o.akzeptiert = { id: a.id, begruendung: a.begruendung, von: a.erstellt_von, am: a.erstellt_am };
            });
        },

        async akzeptanzAufheben(id, danach) {
            if (!confirm('Akzeptanz aufheben? Der Unterschied erscheint beim nächsten Abgleich wieder.')) return;
            await this.mitBusy('aufheben|' + id, async () => {
                await api.delete('/wikidata/akzeptiert/' + id);
                if (danach) danach();
            });
        },

        async ladeAkzeptiert() {
            this.akzLaden  = true;
            this.akzFehler = null;
            try {
                this.akzeptiert = await api.get('/wikidata/akzeptiert');
            } catch (e) {
                this.akzFehler = e.message || 'Laden fehlgeschlagen.';
            } finally {
                this.akzLaden = false;
            }
        },

        async mitBusy(k, fn) {
            this.busy[k] = true;
            try {
                await fn();
            } catch (e) {
                this.$store.notify.error(e.message || 'Aktion fehlgeschlagen.');
            } finally {
                delete this.busy[k];
            }
        },

        // =====================================================================
        // Felder (Template-Editor)
        // =====================================================================

        TYPEN: ['label', 'beschreibung', 'alias', 'item', 'monotext', 'string', 'url', 'commons', 'koordinate'],
        QUAL_TYPEN: ['item', 'string', 'datum'],
        FUEHREND: [
            { v: 'db',      l: 'DB führt' },
            { v: 'pruefen', l: 'prüfen (beide Richtungen)' },
            { v: 'anlage',  l: 'nur bei Anlage' },
        ],
        MODI: [
            { v: 'ersetzen', l: 'ersetzen' },
            { v: 'enthaelt', l: 'enthält' },
            { v: 'menge',    l: 'Menge' },
            { v: 'entfernen', l: 'entfernen (darf nicht gesetzt sein)' },
        ],
        UEBERNAHMEN: ['', 'STEIN.WIKIMEDIA_COMMONS', 'STEIN.OSM_ID', 'STEIN.VERLEGEDATUM', 'STEIN.INSCHRIFT', 'PERSON.WIKIDATA_ID'],

        async tabWaehlen(tab) {
            this.tab = tab;
            if (tab === 'felder' && !this.templates.length) await this.ladeTemplates();
            if (tab === 'akzeptiert') await this.ladeAkzeptiert();
        },

        async ladeTemplates() {
            this.feldTplLaden  = true;
            this.feldTplFehler = null;
            try {
                const liste = await api.get('/templates?zielsystem=wikidata');
                this.templates = liste.map(t => this.templateVorbereiten(t));
            } catch (e) {
                this.feldTplFehler = e.message || 'Templates konnten nicht geladen werden.';
            } finally {
                this.feldTplLaden = false;
            }
        },

        templateVorbereiten(t) {
            const tpl = { ...t, _saving: false, _fehler: null, _ok: false, _roh: false, zeilen: null };
            if (String(t.name).startsWith('wikidata_felder')) {
                try {
                    tpl.zeilen = JSON.parse(t.inhalt).map(z => this.zeileNormalisieren(z));
                } catch (e) {
                    tpl._roh = true;
                    tpl._fehler = 'JSON ungültig – bitte im Rohformat korrigieren.';
                }
            }
            return tpl;
        },

        zeileNormalisieren(z) {
            return {
                schluessel: z.schluessel ?? z.feld ?? '', feld: z.feld ?? '', name: z.name ?? '',
                typ: z.typ ?? 'item', sprache: z.sprache ?? '', wert: z.wert ?? '',
                qualifikatoren: (z.qualifikatoren || []).map(q => ({ feld: q.feld ?? '', typ: q.typ ?? 'string', wert: q.wert ?? '' })),
                fuehrend: z.fuehrend ?? 'db', modus: z.modus ?? 'ersetzen', menge: z.menge ?? '', muster: z.muster ?? '',
                vergleich: z.vergleich ?? '', toleranz_m: z.toleranz_m ?? '', uebernahme: z.uebernahme ?? '',
                anlage: z.anlage !== false,
            };
        },

        /** Zeilen → JSON wie in der Migration (leere optionale Angaben fallen weg) */
        zeilenAlsJson(zeilen) {
            const aus = zeilen.map(z => {
                const o = { schluessel: z.schluessel || z.feld, feld: z.feld, name: z.name, typ: z.typ };
                if (z.typ === 'monotext' && z.sprache) o.sprache = z.sprache;
                o.wert = z.wert;
                const q = z.qualifikatoren.filter(x => x.feld);
                if (q.length) o.qualifikatoren = q.map(x => ({ feld: x.feld, typ: x.typ, wert: x.wert }));
                o.fuehrend = z.fuehrend;
                if (z.fuehrend !== 'anlage') o.modus = z.modus;
                if (z.modus === 'menge' && z.menge) o.menge = z.menge;
                if (z.modus === 'menge' && z.muster) o.muster = z.muster;
                if (z.vergleich) o.vergleich = z.vergleich;
                if (z.toleranz_m !== '' && z.toleranz_m !== null) o.toleranz_m = Number(z.toleranz_m);
                if (z.uebernahme) o.uebernahme = z.uebernahme;
                o.anlage = !!z.anlage;
                return o;
            });
            return '[\n' + aus.map(o => '  ' + JSON.stringify(o)).join(',\n') + '\n]';
        },

        zeileHinzu(tpl) {
            tpl.zeilen.push(this.zeileNormalisieren({ feld: 'P', typ: 'item', fuehrend: 'db', modus: 'ersetzen' }));
        },

        zeileLoeschen(tpl, i) {
            if (confirm('Feld „' + (tpl.zeilen[i].name || tpl.zeilen[i].feld) + '“ entfernen?')) tpl.zeilen.splice(i, 1);
        },

        zeileVerschieben(tpl, i, richtung) {
            const j = i + richtung;
            if (j < 0 || j >= tpl.zeilen.length) return;
            const [z] = tpl.zeilen.splice(i, 1);
            tpl.zeilen.splice(j, 0, z);
        },

        rohUmschalten(tpl) {
            if (tpl._roh) {
                try {
                    tpl.zeilen = JSON.parse(tpl.inhalt).map(z => this.zeileNormalisieren(z));
                    tpl._roh = false;
                    tpl._fehler = null;
                } catch (e) {
                    tpl._fehler = 'Ungültiges JSON: ' + e.message;
                }
            } else {
                tpl.inhalt = this.zeilenAlsJson(tpl.zeilen);
                tpl._roh = true;
            }
        },

        async wdTemplateSpeichern(tpl) {
            tpl._fehler = null;
            tpl._ok = false;
            if (tpl.zeilen && !tpl._roh) tpl.inhalt = this.zeilenAlsJson(tpl.zeilen);
            tpl._saving = true;
            try {
                const neu = await api.put('/templates/' + tpl.id, { inhalt: tpl.inhalt });
                const neueVersion = neu.id !== tpl.id;
                Object.assign(tpl, { id: neu.id, version: neu.version, geaendert_am: neu.geaendert_am, inhalt: neu.inhalt });
                tpl._ok = neueVersion ? '✓ Gespeichert als Version ' + neu.version : '✓ Keine Änderung';
                setTimeout(() => { tpl._ok = false; }, 3000);
            } catch (e) {
                tpl._fehler = e.details?.fehler ? e.details.fehler.join(' ') : (e.message || 'Speichern fehlgeschlagen.');
            } finally {
                tpl._saving = false;
            }
        },

        wdTemplateTitel(name) {
            return {
                wikidata_felder: 'Felder: Stolpersteine',
                wikidata_felder_schwelle: 'Felder: Stolperschwellen',
                wikidata_abfrage: 'SPARQL-Abfrage (alle Objekte der Stadt)',
            }[name] || name;
        },

        wdPlatzhalter: {
            wikidata_abfrage: [
                { gruppe: 'Stadt', items: [
                    { key: '[[STADT.WIKIDATA]]', info: 'Wikidata-ID der Stadt (Konfiguration „wikidata_city_id“), z. B. Q1733' },
                ]},
            ],
            wikidata_felder: [
                { gruppe: 'Person', items: [
                    { key: '[[PERSON.NAME_OSM]]',    info: 'Titel Vorname Nachname, ohne Geburtsname (Label, P1476)' },
                    { key: '[[PERSON.WIKIDATA_ID]]', info: 'Wikidata-ID der Person (P547 erinnert an)' },
                    { key: '[[PERSON.VORNAME]]',     info: 'Vorname' },
                    { key: '[[PERSON.NACHNAME]]',    info: 'Nachname' },
                    { key: '[[PERSON.NAME_GEBURT]]', info: 'Titel Vorname Geburtsname (Alias Ade); leer ohne Geburtsname = Feld entfällt' },
                    { key: '[[DOK.URL]]',            info: 'Quell-URL des Biografie-Dokuments der Person, z. B. PDF der Stadt (P973); leer = Feld entfällt' },
                ]},
                { gruppe: 'Ort', items: [
                    { key: '[[ORT.STRASSE]]',                 info: 'Straßenname (P6375 Anschrift)' },
                    { key: '[[ORT.HAUSNUMMER]]',              info: 'Hausnummer (P6375, Qualifikator P670)' },
                    { key: '[[ORT.PLZ]]',                     info: 'Postleitzahl (P281)' },
                    { key: '[[ORT.STADT]]',                   info: 'Stadtname' },
                    { key: '[[ORT.STADT_STADTTEIL]]',         info: 'Stadt-Stadtteil wie in den Listen, z. B. „Magdeburg-Altstadt“ (Beschreibung)' },
                    { key: '[[ORT.STADTTEIL]]',               info: 'Stadtteil (z. B. französische Beschreibung „Magdebourg-…“)' },
                    { key: '[[ORT.BESCHREIBUNG]]',            info: 'Lagebeschreibung des Verlegeorts als reiner Text (P2795 Wegbeschreibung); leer = Feld entfällt' },
                    { key: '[[ORT.STRASSE_WIKIDATA]]',        info: 'Wikidata-ID der Straße (P669); leer = Feld entfällt' },
                    { key: '[[ORT.STADTTEIL_WIKIDATA]]',      info: 'Wikidata-ID des Stadtteils der Adresse (P131)' },
                    { key: '[[ORT.STADT_WIKIDATA]]',          info: 'Wikidata-ID der Stadt' },
                    { key: '[[ORT.STADTTEIL_LISTE_WIKIDATA]]', info: 'Wikidata-ID der Wikipedia-Stolpersteinliste des Stadtteils (P361), gepflegt unter Adressen → Stadtteile' },
                    { key: '[[ORT.STADTTEIL_LISTE_URL]]',     info: 'Lemma der Stadtteilliste als URL-Pfad mit „_“ (P973: https://de.wikipedia.org/wiki/…)' },
                ]},
                { gruppe: 'Stein', items: [
                    { key: '[[STEIN.ORTSZUSATZ]]',        info: '„, Straße“ nur bei Personen mit mehreren Steinen im selben Stadtteil, sonst leer – hält Label + Beschreibung eindeutig' },
                    { key: '[[STEIN.INSCHRIFT_OSM]]',     info: 'Inschrift fortlaufend, Zeilen mit Leerzeichen (P1684)' },
                    { key: '[[STEIN.LAT]]',               info: 'Breitengrad (P625: [[STEIN.LAT]]/[[STEIN.LON]])' },
                    { key: '[[STEIN.LON]]',               info: 'Längengrad' },
                    { key: '[[STEIN.VERLEGEDATUM_ISO]]',  info: 'Verlegedatum JJJJ-MM-TT (Qualifikator P585 an P793)' },
                    { key: '[[STEIN.WIKIMEDIA_COMMONS]]', info: 'Commons-Dateiname (P18)' },
                    { key: '[[STEIN.OSM_ID]]',            info: 'OSM-Knoten (P11693)' },
                ]},
            ],
            wikidata_felder_schwelle: [
                { gruppe: 'Stolperschwelle', items: [
                    { key: '[[SCHWELLE.BEZEICHNUNG]]', info: 'Bezeichnung der Schwelle (Label)' },
                ]},
                { gruppe: 'Ort und Stein', items: [
                    { key: '[[ORT.STADT_STADTTEIL]]',          info: 'Stadt-Stadtteil, z. B. „Magdeburg-Sudenburg“ (Beschreibung)' },
                    { key: '[[ORT.STADTTEIL_WIKIDATA]]',       info: 'Wikidata-ID des Stadtteils (P131)' },
                    { key: '[[ORT.STADTTEIL_LISTE_WIKIDATA]]', info: 'Wikidata-ID der Stadtteilliste (P361)' },
                    { key: '[[ORT.STADTTEIL_LISTE_URL]]',      info: 'Lemma der Stadtteilliste als URL-Pfad (P973)' },
                    { key: '[[ORT.STRASSE_WIKIDATA]]',         info: 'Wikidata-ID der Straße (P669)' },
                    { key: '[[ORT.BESCHREIBUNG]]',             info: 'Lagebeschreibung des Verlegeorts (P2795)' },
                    { key: '[[STEIN.INSCHRIFT_OSM]]',          info: 'Inschrift fortlaufend (P1684)' },
                    { key: '[[STEIN.VERLEGEDATUM_ISO]]',       info: 'Verlegedatum (P585)' },
                ]},
            ],
        },
    }));
});
