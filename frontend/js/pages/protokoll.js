/**
 * Seite „Protokoll“ (Änderungsprotokoll, nur Admin): Audit-Log filtern und lesen.
 * Daten: GET /audit (Filter, je 100 Einträge; „Ältere laden“ hängt an), GET /audit/optionen (Benutzer, Typen).
 * Zeitpunkte liefert die API in UTC; Anzeige und Zeitraumfilter in Ortszeit.
 * Massenläufe (gleicher Benutzer, gleiche Tabelle und Aktion, dicht hintereinander) werden zu Blöcken gebündelt.
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('protokollPage', () => ({
        ...protokollHilfen,

        filter: {
            zeitraum: '7',      // 'heute' | '7' | '30' | '365' | 'alle' | 'eigen' | 'wikipedia' (seit letztem Upload der Stadtteilliste)
            von: '',            // nur bei 'eigen' (JJJJ-MM-TT, Ortszeit)
            bis: '',
            benutzer: [],
            typ: [],
            aktion: '',         // '' | 'INSERT' | 'UPDATE' | 'DELETE'
            technisch: false,
            id: '',
            q: '',
            stadtteil: '',      // id als Text ('' = alle)
            feld: '',
            wert: '',
        },
        stadtteile: [],
        stichtage: null,        // GET /audit/wikipedia-stichtage (einmal je Seitenaufruf)
        stichtageFehler: null,
        optionen: { benutzer: [], typen: [] },
        daten: null,            // { eintraege, gesamt, seite, pro_seite } – eintraege wachsen mit „Ältere laden“
        mehrLaden: false,
        laden: false,
        fehler: null,
        offen: {},              // Eintrags-id → aufgeklappt
        gruppenOffen: {},       // Gruppenschlüssel → aufgeklappt

        async init() {
            try {
                [this.optionen, this.stadtteile] = await Promise.all([api.get('/audit/optionen'), api.get('/adressen/alle-stadtteile')]);
            } catch (e) {
                this.fehler = e.message || 'Filteroptionen konnten nicht geladen werden.';
            }
            await this.suchen();
        },

        /** Letzter eigener Upload der Liste des gewählten Stadtteils (UTC) oder null */
        get stichtag() {
            if (!this.filter.stadtteil || !this.stichtage) return null;
            const t = (this.stichtage.stadtteile || []).find(x => String(x.stadtteil_id) === String(this.filter.stadtteil));
            return t?.zuletzt || null;
        },

        async stadtteilGewaehlt() {
            if (this.filter.stadtteil && this.stichtage === null) {
                try {
                    this.stichtage = await api.get('/audit/wikipedia-stichtage');
                    this.stichtageFehler = this.stichtage.fehler || null;
                } catch (e) {
                    this.stichtage = { stadtteile: [] };
                    this.stichtageFehler = e.message || 'Wikipedia nicht erreichbar.';
                }
            }
            if (this.filter.zeitraum === 'wikipedia' && !this.stichtag) this.filter.zeitraum = '7';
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
            if (f.zeitraum === 'wikipedia') return { von: this.stichtag, bis: null };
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
            if (f.stadtteil) p.set('stadtteil', String(f.stadtteil));
            if (f.feld) p.set('feld', f.feld);
            if (f.feld && f.wert.trim()) p.set('wert', f.wert.trim());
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
            Object.assign(this.filter, { zeitraum: '7', von: '', bis: '', benutzer: [], typ: [], aktion: '', technisch: false, id: '', q: '', stadtteil: '', feld: '', wert: '' });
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

        oeffnen(ziel) {
            if (ziel) navigateTo(ziel.seite, { openEditId: ziel.id });
        },
    }));
});
