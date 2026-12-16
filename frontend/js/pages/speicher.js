/**
 * Seite „Speicher“ (nur Admin): belegter Speicher nach Bereichen, Herkunft und Status der Fotos,
 * Mehrfachbezüge, Stadtteile, Dokumente/Spiegel, größte Dateien, Inkonsistenzen und Verlauf.
 * Daten: GET /speicher (serverseitig 10 Minuten zwischengespeichert, „Neu berechnen“ erzwingt).
 * Aufräumen: Vollbilder löschen, die auf Commons liegen (GET /speicher/vollbilder = Probelauf,
 * POST /speicher/vollbilder/loeschen = ausgewählte Dateien löschen; Frist = Konfiguration vollbild_frist_tage).
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('speicherPage', () => ({
        daten: null,
        laden: false,
        fehler: null,
        hover: null,          // Index des Messpunkts unter der Maus (Verlauf)
        alleCommons: false,   // Liste „Commons-Foto mehrfach lokal“ ganz zeigen
        alleInhalt: false,
        alleVerwaist: false,

        // Vollbilder löschen
        vbFrist: null,        // gespeicherte Frist (Tage)
        vbFristNeu: '',
        vbFristSpeichern: false,
        vbLaden: false,
        vbDaten: null,        // Probelauf
        vbAuswahl: {},        // pfad → true
        vbLoeschen: false,
        vbErgebnis: null,
        vbFehler: null,
        vbAlleBehalten: false,
        vbAutoSpeichern: false,

        // Spiegelkopien bereinigen
        spLaden: false,
        spDaten: null,
        spLoeschen: false,
        spErgebnis: null,
        spFehler: null,
        spAlle: false,

        async init() {
            this.vbFristLaden();
            await this.ladeDaten(false);
        },

        async ladeDaten(neu) {
            this.laden = true;
            this.fehler = null;
            try {
                this.daten = await api.get('/speicher' + (neu ? '?neu=1' : ''));
            } catch (e) {
                this.fehler = e.message || 'Speicherübersicht konnte nicht geladen werden.';
            } finally {
                this.laden = false;
            }
        },

        // ----- Vollbilder löschen ------------------------------------------
        async vbFristLaden() {
            try {
                const k = await api.get('/konfiguration');
                const f = parseInt(k.vollbild_frist_tage, 10);
                this.vbFrist = Number.isFinite(f) ? f : 30;
                this.vbFristNeu = String(this.vbFrist);
            } catch (e) { /* Anzeige ohne Frist */ }
        },

        get vbFristGueltig() {
            return /^\d{1,4}$/.test(String(this.vbFristNeu).trim());
        },

        async vbFristSichern() {
            if (!this.vbFristGueltig) return;
            this.vbFristSpeichern = true;
            this.vbFehler = null;
            try {
                await api.put('/konfiguration', { vollbild_frist_tage: String(parseInt(this.vbFristNeu, 10)) });
                this.vbFrist = parseInt(this.vbFristNeu, 10);
                this.vbDaten = null;        // alter Probelauf gilt nicht mehr
                this.vbAuswahl = {};
            } catch (e) {
                this.vbFehler = e.message || 'Frist konnte nicht gespeichert werden.';
            } finally {
                this.vbFristSpeichern = false;
            }
        },

        async vbAutoUmschalten(an) {
            this.vbAutoSpeichern = true;
            this.vbFehler = null;
            try {
                await api.put('/konfiguration', { vollbild_auto: an ? '1' : '0' });
                if (this.daten) this.daten.vollbild_auto = an;
            } catch (e) {
                this.vbFehler = e.message || 'Einstellung konnte nicht gespeichert werden.';
            } finally {
                this.vbAutoSpeichern = false;
            }
        },

        async vbProbelauf() {
            this.vbLaden = true;
            this.vbFehler = null;
            this.vbErgebnis = null;
            try {
                this.vbDaten = await api.get('/speicher/vollbilder');
                this.vbAuswahl = {};
                this.vbAlleBehalten = false;
            } catch (e) {
                this.vbFehler = e.message || 'Probelauf fehlgeschlagen.';
            } finally {
                this.vbLaden = false;
            }
        },

        get vbGewaehlt() {
            return (this.vbDaten?.loeschbar || []).filter(d => this.vbAuswahl[d.pfad]);
        },

        get vbGewaehltBytes() {
            return this.vbGewaehlt.reduce((s, d) => s + d.bytes, 0);
        },

        vbAlleWaehlen(an) {
            const a = {};
            if (an) (this.vbDaten?.loeschbar || []).forEach(d => { a[d.pfad] = true; });
            this.vbAuswahl = a;
        },

        async vbAusfuehren() {
            const liste = this.vbGewaehlt;
            if (!liste.length) return;
            if (!window.confirm(liste.length + ' Vollbild(er) mit ' + this.groesse(this.vbGewaehltBytes) + ' lokal löschen?\n\n'
                + 'Jede Datei wird vorher noch einmal mit Commons verglichen. Die Fotos bleiben als „nur Commons“ erhalten; '
                + 'der Steineditor holt das Vollbild bei Bedarf wieder.')) return;
            this.vbLoeschen = true;
            this.vbFehler = null;
            try {
                this.vbErgebnis = await api.post('/speicher/vollbilder/loeschen', { pfade: liste.map(d => d.pfad) });
                const weg = new Set(this.vbErgebnis.geloescht.map(d => d.pfad));
                this.vbDaten.loeschbar = this.vbDaten.loeschbar.filter(d => !weg.has(d.pfad));
                this.vbDaten.loeschbar_bytes = this.vbDaten.loeschbar.reduce((s, d) => s + d.bytes, 0);
                this.vbAuswahl = {};
                if (weg.size) await this.ladeDaten(true);
            } catch (e) {
                this.vbFehler = e.message || 'Löschen fehlgeschlagen.';
            } finally {
                this.vbLoeschen = false;
            }
        },

        async spProbelauf() {
            this.spLaden = true;
            this.spFehler = null;
            this.spErgebnis = null;
            try {
                this.spDaten = await api.get('/speicher/spiegel');
                this.spAlle = false;
            } catch (e) {
                this.spFehler = e.message || 'Probelauf fehlgeschlagen.';
            } finally {
                this.spLaden = false;
            }
        },

        async spAusfuehren() {
            const liste = this.spDaten?.loeschbar || [];
            if (!liste.length) return;
            if (!window.confirm(liste.length + ' doppelte Spiegelkopie(n) mit ' + this.groesse(this.spDaten.loeschbar_bytes) + ' löschen?\n\n'
                + 'Je Dokument bleibt die aktuelle Kopie bzw. je Inhalt die jüngste; frühere Fassungen mit anderem Inhalt bleiben.')) return;
            this.spLoeschen = true;
            this.spFehler = null;
            try {
                this.spErgebnis = await api.post('/speicher/spiegel/loeschen', { dateien: liste.map(d => d.datei) });
                this.spDaten = null;
                if (this.spErgebnis.geloescht.length) await this.ladeDaten(true);
            } catch (e) {
                this.spFehler = e.message || 'Löschen fehlgeschlagen.';
            } finally {
                this.spLoeschen = false;
            }
        },

        vbGrundName(code) {
            return {
                frist: 'Frist noch nicht abgelaufen',
                zuschnitte: 'Zuschnitte noch ohne Stein',
                ohne_commons: 'Mitbenutzt von Datensatz ohne Commons-Link',
                zuschnitt_datei: 'Datei auch als Zuschnitt benutzt',
                commons_fehlt: 'Auf Commons nicht gefunden',
                commons_fehler: 'Commons nicht erreichbar',
                sha1: 'Commons-Datei weicht ab (SHA-1)',
            }[code] || code;
        },

        // ----- Formatierung ------------------------------------------------
        groesse(bytes) {
            const b = Number(bytes) || 0;
            if (b >= 1e9) return (b / 1e9).toLocaleString('de-DE', { maximumFractionDigits: 2 }) + ' GB';
            if (b >= 1e6) return (b / 1e6).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' MB';
            if (b >= 1e3) return Math.round(b / 1e3).toLocaleString('de-DE') + ' kB';
            return b.toLocaleString('de-DE') + ' B';
        },

        zahl(n) {
            return (Number(n) || 0).toLocaleString('de-DE');
        },

        zeit(iso) {
            if (!iso) return '';
            return new Date(iso).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' });
        },

        anteil(bytes) {
            const g = this.daten?.gesamt_bytes || 0;
            return g ? (100 * bytes / g).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' %' : '';
        },

        // Balken: nach Bytes absteigend, ohne leere; Breite relativ zum größten
        balken(liste) {
            const l = (liste || []).filter(x => x.bytes > 0).sort((a, b) => b.bytes - a.bytes);
            const max = l.length ? l[0].bytes : 1;
            return l.map(x => ({ ...x, breite: Math.max(0.5, 100 * x.bytes / max) }));
        },

        // ----- Links zu Datensätzen ---------------------------------------
        verweisText(v) {
            const art = { ortfoto: 'Verlegeort-Foto', stein: 'Stein', zuschnitt: 'Zuschnitt', dokument: 'Dokument' }[v.typ] || v.typ;
            return art + ' ' + v.id + (v.name ? ' – ' + v.name : '');
        },

        verweisOeffnen(v) {
            if (v.typ === 'stein') navigateTo('stolpersteine', { openEditId: v.id });
            else if (v.typ === 'zuschnitt' && v.ort_id) location.hash = 'erfassung/ort/' + v.ort_id;
            else if (v.typ === 'ortfoto' && v.ort_id) navigateTo('verlegeorte', { openEditId: v.ort_id });
            else if (v.typ === 'dokument') navigateTo('dokumente');
        },

        bereichName(schluessel) {
            return this.daten?.bereiche.find(b => b.schluessel === schluessel)?.name || schluessel;
        },

        // ----- Verlauf (eine Linie, Gesamtbelegung je Tag) -----------------
        get verlaufPunkte() {
            const v = this.daten?.verlauf || [];
            if (!v.length) return [];
            const B = 600, H = 160, R = { l: 8, r: 8, o: 12, u: 12 };
            const werte = v.map(p => p.gesamt_bytes);
            const min = Math.min(...werte), max = Math.max(...werte);
            const spanne = max - min || max * 0.1 || 1;
            const unten = min - spanne * 0.1, oben = max + spanne * 0.1;
            return v.map((p, i) => ({
                ...p,
                x: v.length === 1 ? B / 2 : R.l + i * (B - R.l - R.r) / (v.length - 1),
                y: R.o + (1 - (p.gesamt_bytes - unten) / (oben - unten)) * (H - R.o - R.u),
            }));
        },

        get verlaufLinie() {
            return this.verlaufPunkte.map((p, i) => (i ? 'L' : 'M') + p.x.toFixed(1) + ' ' + p.y.toFixed(1)).join(' ');
        },

        verlaufHover(ev) {
            const pkt = this.verlaufPunkte;
            if (!pkt.length) return;
            const rect = ev.currentTarget.getBoundingClientRect();
            const x = (ev.clientX - rect.left) * 600 / rect.width;
            let best = 0;
            pkt.forEach((p, i) => { if (Math.abs(p.x - x) < Math.abs(pkt[best].x - x)) best = i; });
            this.hover = best;
        },

        datum(d) {
            return d ? new Date(d + 'T00:00:00').toLocaleDateString('de-DE') : '';
        },
    }));
});
