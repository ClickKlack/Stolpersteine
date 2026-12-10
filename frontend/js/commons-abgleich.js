/**
 * Commons-Abgleich (gemeinsam für Stolperstein-Fotos und Verlegeort-Fotos).
 *
 * Aufruf:  Alpine.store('commonsAbgleich').oeffnen('stein', 344, { titel, nachUebernahme: (daten) => … })
 *          Ziel: 'stein' | 'verlegeort-foto'
 *
 * Zeigt in drei Stufen: verknüpfte Datei (SHA-1-Vergleich), identische Datei auf Commons (SHA-1-Suche),
 * inhaltliche Kandidaten (Name/Adresse in der Stolperstein-Kategorie der Stadt).
 * „Übernehmen“ setzt die Commons-Datei am Ziel (Lizenz nur, wenn das Foto nicht eigenes ist).
 */
document.addEventListener('alpine:init', () => {
    Alpine.store('commonsAbgleich', {
        offen: false,
        ziel: null,            // { typ, id }
        titel: '',
        laden: false,
        fehler: null,
        daten: null,
        suche: '',
        uebernehmenLaeuft: null,   // Dateiname, der gerade übernommen wird
        upload: null,              // { laden, v (Vorschau), dateiname, text, kommentar, laeuft, fehler, warnungen }
        _nachUebernahme: null,

        oeffnen(typ, id, { titel = '', nachUebernahme = null } = {}) {
            this.ziel = { typ, id };
            this.titel = titel;
            this.daten = null;
            this.fehler = null;
            this.suche = '';
            this.upload = null;
            this.verweisErgebnis = null;
            this._nachUebernahme = nachUebernahme;
            this.offen = true;
            this.laden_();
        },

        schliessen() {
            if (this.upload?.laeuft) return;
            this.offen = false;
            this.upload = null;
            this.daten = null;
            this._nachUebernahme = null;
        },

        async laden_(q = '') {
            this.laden = true;
            this.fehler = null;
            try {
                const pfad = '/commons-abgleich/' + this.ziel.typ + '/' + this.ziel.id + (q ? '?q=' + encodeURIComponent(q) : '');
                this.daten = await api.get(pfad);
                if (!this.titel) this.titel = this.daten.ziel.titel;
            } catch (e) {
                this.fehler = e.message || 'Abgleich fehlgeschlagen.';
            } finally {
                this.laden = false;
            }
        },

        suchen() {
            this.laden_(this.suche.trim());
        },

        standardsuche() {
            this.suche = '';
            this.laden_();
        },

        async uebernehmen(k) {
            const d = this.daten;
            if (d.ziel.wikimedia_commons && !k.aktuell
                && !window.confirm('Statt „' + d.ziel.wikimedia_commons + '“ künftig „' + k.titel + '“ verknüpfen?')) return;
            if (k.verwendet.length
                && !window.confirm('Diese Datei ist schon verknüpft mit: ' + k.verwendet.map(v => v.name).join(', ') + '. Trotzdem übernehmen?')) return;
            this.uebernehmenLaeuft = k.datei;
            try {
                const neu = await api.post('/commons-abgleich/' + this.ziel.typ + '/' + this.ziel.id, { datei: k.datei });
                Alpine.store('notify').success('Commons-Datei übernommen.');
                if (this._nachUebernahme) this._nachUebernahme(neu);
                await this.laden_(this.suche.trim());
            } catch (e) {
                this.fehler = e.message || 'Übernehmen fehlgeschlagen.';
            } finally {
                this.uebernehmenLaeuft = null;
            }
        },

        // ----- Upload ---------------------------------------------------
        get uploadMoeglich() {
            const d = this.daten;
            return !!d && !!d.ziel.foto_pfad && !d.ziel.wikimedia_commons && !(d.exakt && d.exakt.length);
        },

        async uploadVorbereiten() {
            this.upload = { laden: true, v: null, dateiname: '', text: '', kommentar: '', laeuft: false, fehler: null, warnungen: null };
            try {
                const v = await api.get('/commons-upload/' + this.ziel.typ + '/' + this.ziel.id);
                Object.assign(this.upload, {
                    v, dateiname: v.dateiname.replace(/\.[^.]+$/, ''), text: v.text, kommentar: v.kommentar,
                });
            } catch (e) {
                this.upload.fehler = e.message || 'Vorschau fehlgeschlagen.';
            } finally {
                this.upload.laden = false;
            }
        },

        get uploadAutorFehlt() {
            return !!this.upload?.text && /\|author=\s*\n/.test(this.upload.text);
        },

        async hochladen(ignorieren = []) {
            const u = this.upload;
            if (!u?.v || u.laeuft) return;
            const name = u.dateiname.trim() + '.' + u.v.endung;
            if (!ignorieren.length && !window.confirm(
                'Foto als „' + name + '“ auf Wikimedia Commons veröffentlichen?\n\n'
                + 'Es ist danach öffentlich unter der angegebenen Lizenz und lässt sich nicht einfach zurücknehmen.')) return;
            u.laeuft = true;
            u.fehler = null;
            u.warnungen = null;
            try {
                const erg = await api.post('/commons-upload/' + this.ziel.typ + '/' + this.ziel.id, {
                    dateiname: name, text: u.text, kommentar: u.kommentar, warnungen_ignorieren: ignorieren,
                });
                Alpine.store('notify').success('Auf Commons hochgeladen: ' + erg.wikimedia_commons + this._verweisText(erg.verweise));
                if (erg.verweise_fehler) this.fehler = 'Hochgeladen, aber Verweise nicht gesetzt: ' + erg.verweise_fehler;
                this.verweisErgebnis = erg.verweise;
                this.upload = null;
                if (this._nachUebernahme) this._nachUebernahme({ wikimedia_commons: erg.wikimedia_commons });
                await this.laden_();
            } catch (e) {
                u.fehler = e.message || 'Upload fehlgeschlagen.';
                u.warnungen = e.details?.warnungen ?? null;
            } finally {
                if (this.upload) this.upload.laeuft = false;
            }
        },

        get warnungenIgnorierbar() {
            const w = this.upload?.warnungen;
            return !!w && w.length > 0 && w.every(x => x.ignorierbar);
        },

        trotzdemHochladen() {
            const codes = this.upload.warnungen.map(w => w.code);
            if (!window.confirm('Trotz dieser Hinweise hochladen?\n\n' + this.upload.warnungen.map(w => '• ' + w.text).join('\n'))) return;
            this.hochladen(codes);
        },

        // ----- Verweise Gesamtbild ↔ Einzelbilder -----------------------
        verweisErgebnis: null,
        verweiseLaufen: false,

        get verweiseMoeglich() {
            const z = this.daten?.ziel;
            return !!z && z.typ === 'verlegeort-foto' && !!z.wikimedia_commons && z.foto_eigenes;
        },

        async verweiseAbgleichen() {
            if (!window.confirm('Auf Commons die Seiten des Gesamtbilds und der Einzelbilder gegenseitig verlinken („other versions“)?')) return;
            this.verweiseLaufen = true;
            this.fehler = null;
            try {
                this.verweisErgebnis = await api.post('/commons-verweise/' + this.ziel.id, {});
                Alpine.store('notify').success('Verweise abgeglichen' + this._verweisText(this.verweisErgebnis));
            } catch (e) {
                this.fehler = e.message || 'Verweise konnten nicht gesetzt werden.';
            } finally {
                this.verweiseLaufen = false;
            }
        },

        _verweisText(v) {
            if (!v) return '';
            const n = v.geaendert.length;
            return n ? ' · ' + n + ' Seite' + (n === 1 ? '' : 'n') + ' verlinkt' : (v.unveraendert.length ? ' · Verweise schon vollständig' : '');
        },

        // ----- Anzeige -------------------------------------------------
        get lokalUrl() {
            const p = this.daten?.ziel?.foto_pfad;
            return p ? CONFIG.apiBase.replace(/\/api$/, '') + '/uploads/' + p : null;
        },

        get status() {
            const d = this.daten;
            if (!d) return null;
            if (d.verknuepft_fehlt) return { art: 'fehler', text: 'Die eingetragene Commons-Datei „' + d.ziel.wikimedia_commons + '“ gibt es auf Commons nicht (mehr).' };
            if (d.verknuepft && d.verknuepft.identisch === true) return { art: 'ok', text: 'Verknüpft und identisch mit dem lokalen Foto.' };
            if (d.verknuepft && d.verknuepft.identisch === false) return { art: 'warnung', text: 'Verknüpft, aber die Commons-Datei weicht vom lokalen Foto ab.' };
            if (d.verknuepft) return { art: 'ok', text: 'Verknüpft (kein lokales Foto zum Vergleichen).' };
            if (d.exakt && d.exakt.length) return { art: 'warnung', text: 'Nicht verknüpft – aber genau dieses Foto liegt schon auf Commons.' };
            if (d.exakt) return { art: 'info', text: 'Nicht verknüpft. Das lokale Foto liegt noch nicht auf Commons.' };
            return { art: 'info', text: 'Nicht verknüpft, kein lokales Foto.' };
        },

        get abschnitte() {
            const d = this.daten;
            if (!d) return [];
            const a = [];
            if (d.verknuepft) a.push({ key: 'v', titel: 'Verknüpfte Datei', liste: [d.verknuepft] });
            if (d.exakt && d.exakt.length) a.push({ key: 'e', titel: 'Identisch auf Commons (gleiche Prüfsumme)', liste: d.exakt });
            a.push({ key: 'k', titel: 'Mögliche Treffer auf Commons', liste: d.kandidaten, leer: 'Keine passenden Dateien gefunden.' });
            return a;
        },

        datum(k) {
            const t = k.aufgenommen || k.hochgeladen;
            return t ? String(t).slice(0, 10) : '';
        },

        verwendetText(k) {
            return k.verwendet.map(v => (v.typ === 'stein' ? 'Stein: ' : 'Ort-Foto: ') + v.name).join(' · ');
        },
    });
});
