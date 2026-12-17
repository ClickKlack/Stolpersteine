/**
 * Seite „Protokoll“ (Änderungsprotokoll, nur Admin): Audit-Log filtern und lesen.
 * Daten: GET /audit (Filter, je 100 Einträge; „Ältere laden“ hängt an), GET /audit/optionen (Benutzer, Typen).
 * Zeitpunkte liefert die API in UTC; Anzeige und Zeitraumfilter in Ortszeit.
 * Massenläufe (gleicher Benutzer, gleiche Tabelle und Aktion, dicht hintereinander) werden zu Blöcken gebündelt.
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('protokollPage', () => ({
        filter: {
            zeitraum: '7',      // 'heute' | '7' | '30' | '365' | 'alle' | 'eigen'
            von: '',            // nur bei 'eigen' (JJJJ-MM-TT, Ortszeit)
            bis: '',
            benutzer: [],
            typ: [],
            aktion: '',         // '' | 'INSERT' | 'UPDATE' | 'DELETE'
            technisch: false,
            id: '',
            q: '',
        },
        optionen: { benutzer: [], typen: [] },
        daten: null,            // { eintraege, gesamt, seite, pro_seite } – eintraege wachsen mit „Ältere laden“
        mehrLaden: false,
        laden: false,
        fehler: null,
        offen: {},              // Eintrags-id → aufgeklappt
        gruppenOffen: {},       // Gruppenschlüssel → aufgeklappt

        AKTIONEN: {
            INSERT: 'Angelegt', UPDATE: 'Geändert', DELETE: 'Gelöscht', LIZENZ: 'Lizenz geladen',
            SPIEGEL: 'Gespiegelt', URL_CHECK: 'Link geprüft', REFRESH_DATEINAME: 'Dateiname erneuert',
            LOGIN: 'Anmeldung', LOGOUT: 'Abmeldung',
        },

        async init() {
            try {
                this.optionen = await api.get('/audit/optionen');
            } catch (e) {
                this.fehler = e.message || 'Filteroptionen konnten nicht geladen werden.';
            }
            await this.suchen();
        },

        get menschen() { return this.optionen.benutzer.filter(b => !b.system); },
        get systeme()  { return this.optionen.benutzer.filter(b => b.system); },

        /** Datum (Ortszeit, Tagesbeginn) → UTC-Zeitpunkt „JJJJ-MM-TT hh:mm:ss“ für die API */
        utc(d) {
            return d.toISOString().slice(0, 19).replace('T', ' ');
        },

        tagesbeginn(tageZurueck, basis = new Date()) {
            const d = new Date(basis);
            d.setHours(0, 0, 0, 0);
            d.setDate(d.getDate() - tageZurueck);
            return d;
        },

        /** Zeitraum → { von, bis } in UTC oder null */
        zeitgrenzen(jetzt = new Date()) {
            const f = this.filter;
            if (f.zeitraum === 'alle') return { von: null, bis: null };
            if (f.zeitraum === 'eigen') {
                const datum = s => { const [j, m, t] = s.split('-').map(Number); return new Date(j, m - 1, t); };
                const von = f.von ? this.utc(datum(f.von)) : null;
                let bis = null;
                if (f.bis) { const b = datum(f.bis); b.setDate(b.getDate() + 1); bis = this.utc(b); }   // bis einschließlich
                return { von, bis };
            }
            const tage = f.zeitraum === 'heute' ? 0 : parseInt(f.zeitraum, 10) - 1;
            return { von: this.utc(this.tagesbeginn(tage, jetzt)), bis: null };
        },

        abfrage(seite = 1) {
            const f = this.filter;
            const p = new URLSearchParams();
            const { von, bis } = this.zeitgrenzen();
            if (von) p.set('von', von);
            if (bis) p.set('bis', bis);
            if (f.benutzer.length) p.set('benutzer', f.benutzer.join(','));
            if (f.typ.length) p.set('typ', f.typ.join(','));
            if (f.aktion) p.set('aktion', f.aktion);
            if (f.technisch) p.set('technisch', '1');
            if (String(f.id).trim()) p.set('id', String(f.id).trim());
            if (f.q.trim()) p.set('q', f.q.trim());
            p.set('seite', String(seite));
            p.set('pro_seite', '100');
            return '/audit?' + p.toString();
        },

        /** Neue Suche ab den neuesten Einträgen */
        async suchen() {
            this.laden = true;
            this.fehler = null;
            try {
                this.daten = await api.get(this.abfrage(1));
                this.offen = {};
                this.gruppenOffen = {};
            } catch (e) {
                this.fehler = e.message || 'Änderungsprotokoll konnte nicht geladen werden.';
            } finally {
                this.laden = false;
            }
        },

        /** Nächste Seite anhängen; ein Massenlauf über die Seitengrenze wird so zu einem Block */
        async aeltereLaden() {
            if (!this.daten || !this.weitere) return;
            this.mehrLaden = true;
            this.fehler = null;
            try {
                const naechste = await api.get(this.abfrage(this.daten.seite + 1));
                const bekannt = new Set(this.daten.eintraege.map(e => e.id));
                this.daten = { ...naechste, eintraege: [...this.daten.eintraege, ...naechste.eintraege.filter(e => !bekannt.has(e.id))] };
            } catch (e) {
                this.fehler = e.message || 'Weitere Einträge konnten nicht geladen werden.';
            } finally {
                this.mehrLaden = false;
            }
        },

        get weitere() {
            return this.daten ? this.daten.gesamt - this.daten.eintraege.length : 0;
        },

        zuruecksetzen() {
            Object.assign(this.filter, { zeitraum: '7', von: '', bis: '', benutzer: [], typ: [], aktion: '', technisch: false, id: '', q: '' });
            this.suchen();
        },

        umschalten(liste, wert) {
            const i = this.filter[liste].indexOf(wert);
            if (i >= 0) this.filter[liste].splice(i, 1); else this.filter[liste].push(wert);
            this.suchen();
        },

        /**
         * Einträge (neueste zuerst) zu Anzeigezeilen: aufeinanderfolgende Einträge desselben Benutzers mit gleicher
         * Tabelle und Aktion, höchstens `abstandSek` auseinander, ab `mindestens` Stück als Gruppe.
         */
        zeilen(eintraege = this.daten?.eintraege || [], mindestens = 5, abstandSek = 120) {
            const ms = z => new Date(z.replace(' ', 'T') + 'Z').getTime();
            const laeufe = [];
            for (const e of eintraege) {
                const l = laeufe[laeufe.length - 1];
                const passt = l && l[0].benutzer === e.benutzer && l[0].tabelle === e.tabelle && l[0].aktion === e.aktion
                    && Math.abs(ms(l[l.length - 1].zeitpunkt) - ms(e.zeitpunkt)) <= abstandSek * 1000;
                if (passt) l.push(e); else laeufe.push([e]);
            }
            const aus = [];
            for (const l of laeufe) {
                if (l.length >= mindestens) {
                    aus.push({ art: 'gruppe', key: 'g' + l[0].id, eintraege: l, anzahl: l.length, erster: l[0], letzter: l[l.length - 1] });
                } else {
                    for (const e of l) aus.push({ art: 'eintrag', key: 'e' + e.id, eintrag: e });
                }
            }
            return aus;
        },

        /** Flache Liste zum Rendern: Gruppenkopf, darunter (aufgeklappt) seine Einträge eingerückt */
        get anzeige() {
            const aus = [];
            for (const z of this.zeilen()) {
                if (z.art === 'eintrag') { aus.push({ ...z, eingerueckt: false }); continue; }
                aus.push(z);
                if (this.gruppenOffen[z.key]) {
                    for (const e of z.eintraege) aus.push({ art: 'eintrag', key: 'e' + e.id, eintrag: e, eingerueckt: true });
                }
            }
            return aus;
        },

        aktionLabel(a) { return this.AKTIONEN[a] || a; },

        /** Zeitspanne eines Blocks: '' wenn in derselben Minute, sonst „ab <ältester Zeitpunkt>“ */
        spanne(g) {
            const a = this.zeit(g.letzter.zeitpunkt), b = this.zeit(g.erster.zeitpunkt);
            return a === b ? '' : 'ab ' + (a.slice(0, 10) === b.slice(0, 10) ? a.slice(12) : a);
        },

        /** Geänderte Felder eines Blocks, häufigste zuerst (höchstens 4) */
        blockFelder(g) {
            const n = {};
            for (const e of g.eintraege) for (const f of e.felder) n[f.label] = (n[f.label] || 0) + 1;
            const liste = Object.entries(n).sort((a, b) => b[1] - a[1]).map(([l]) => l);
            return liste.slice(0, 4).join(', ') + (liste.length > 4 ? ' …' : '');
        },

        zeit(z) {
            if (!z) return '–';
            return new Date(z.replace(' ', 'T') + 'Z').toLocaleString('de-DE', {
                day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
            });
        },

        /** Wert lesbar: leer, Ja/Nein, Listen/Objekte als JSON */
        wert(v) {
            if (v === null || v === undefined || v === '') return '(leer)';
            if (typeof v === 'boolean') return v ? 'ja' : 'nein';
            if (typeof v === 'object') return JSON.stringify(v, null, 1);
            return String(v);
        },

        /** Kurzfassung der Änderung für die geschlossene Zeile */
        kurz(e) {
            if (e.felder.length) {
                return e.felder.map(f => {
                    const a = this.wert(f.alt), n = this.wert(f.neu);
                    const kurzWert = a.length <= 30 && n.length <= 30 && !a.includes('\n') && !n.includes('\n');
                    return kurzWert ? `${f.label}: ${a} → ${n}` : f.label;
                }).join(' · ');
            }
            if (this.ohneAenderung(e)) return 'keine fachliche Änderung (nur Zeitstempel)';
            return '';
        },

        /** Altbestand: Speichern ohne fachliche Änderung (seit Dezember 2026 nicht mehr protokolliert) */
        ohneAenderung(e) {
            return e.aktion === 'UPDATE' && !e.felder.length && !e.daten;
        },

        /** Wortweiser Unterschied langer Texte: [{ text, art: 'gleich' | 'weg' | 'neu' }] (ohne Diff-Bibliothek: null) */
        wortDiff(alt, neu) {
            if (typeof Diff === 'undefined' || typeof alt !== 'string' || typeof neu !== 'string') return null;
            if (alt.length < 40 && neu.length < 40 && !alt.includes('\n') && !neu.includes('\n')) return null;
            return Diff.diffWordsWithSpace(alt, neu).map(t => ({ text: t.value, art: t.added ? 'neu' : t.removed ? 'weg' : 'gleich' }));
        },

        /** Felder eines angelegten/gelöschten Datensatzes (ohne leere Werte) */
        datenFelder(e) {
            if (!e.daten || typeof e.daten !== 'object') return [];
            return Object.entries(e.daten)
                .filter(([, v]) => v !== null && v !== '')
                .map(([k, v]) => ({ feld: k, wert: this.wert(v) }));
        },

        oeffnen(ziel) {
            if (ziel) navigateTo(ziel.seite, { openEditId: ziel.id });
        },
    }));
});
