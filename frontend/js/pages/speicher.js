/**
 * Seite „Speicher“ (nur Admin): belegter Speicher nach Bereichen, Herkunft und Status der Fotos,
 * Mehrfachbezüge, Stadtteile, Dokumente/Spiegel, größte Dateien, Inkonsistenzen und Verlauf.
 * Daten: GET /speicher (serverseitig 10 Minuten zwischengespeichert, „Neu berechnen“ erzwingt).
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

        async init() {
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
