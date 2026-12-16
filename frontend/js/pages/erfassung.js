/**
 * Stein-Extraktion: Zuschnitt-Editor für die Fotos eines Verlegeorts
 * (#erfassung/ort/{verlegeortId}[/{fotoId}]; die alte Adresse #erfassung/{fotoId} wird umgeleitet).
 *
 * - Fotoleiste mit allen Fotos des Orts (Steinfotos zuerst); bearbeitet wird je ein Foto,
 *   beim Wechsel mit ungespeicherten Rahmen wird vorher gespeichert (oder nicht gewechselt)
 * - Nummern laufen über alle Fotos durch (Fotoreihenfolge, dann zeilenweise)
 *
 * - Ein Rahmen je Stein, immer ein gerades (achsenparalleles) Rechteck:
 *   auf freier Fläche aufziehen, Ecken/Kanten ziehen, im Inneren verschieben
 * - Automatische Vorschläge per opencv.js (wird erst bei Bedarf geladen), mit Rand um den Stein
 * - Einzelbild = Ausschnitt des Rechtecks in Originalauflösung (keine Verzerrung)
 * - Speichern als Zuschnitte, ZIP-Download (Einzelbilder + manifest.json) für den Inschrift-Skill
 *
 * Koordinaten beziehen sich auf das Bild in angezeigter Ausrichtung (EXIF angewendet).
 * Gespeichert werden die 4 Ecken des Rechtecks (oben links, oben rechts, unten rechts, unten links).
 */

// Große Bilddaten außerhalb von Alpine halten (nicht reaktiv)
let _erfBild      = null;   // ImageBitmap des Originals
let _erfCanvas    = null;
let _erfDrag      = null;   // { art: 'griff'|'rahmen'|'neu', key, kanten, start, ursprung }
let _opencvLaden  = null;   // Promise, damit opencv.js nur einmal geladen wird

const ERF_MAX_SEITE = 1600;  // Längste Seite der gespeicherten Einzelbilder (kleiner bleibt Original)
const ERF_VORSCHAU  = 160;   // Längste Seite der Vorschaubilder
const ERF_GRIFF     = 9;     // Trefferradius der Griffe (CSS-Pixel)
const ERF_RAND      = 0.04;  // Rand um automatisch erkannte Steine (Anteil der Steingröße je Seite)
const ERF_MIN_SEITE = 20;    // Mindestgröße eines Rahmens (Bildpixel)

document.addEventListener('alpine:init', () => {
    Alpine.data('erfassungPage', () => ({
        ortId: null,
        fotos: [],             // alle bearbeitbaren Fotos des Verlegeorts (Übersicht, Anzahl Zuschnitte)
        fotoWechselLaeuft: false,
        fotoId: null,
        foto: null,
        verlegeort: null,
        bestand: [],
        laden: true,
        fehler: null,
        bildLaden: false,

        rahmen: [],            // [{ key, id, r: {x0,y0,x1,y1}, geaendert, vorschau, stein }]
        auswahl: null,         // key des gewählten Rahmens
        naechsterKey: 1,
        ungespeichert: false,
        speichern_laeuft: false,
        erkennung_laeuft: false,
        erkennungInfo: null,
        zipLaden: false,

        // Zuordnung (nach Import von inschriften.json) – über alle Fotos des Verlegeorts
        zuordnung: [],         // je Zuschnitt: Erkennung, Vorschlag und gewählte Aktion
        positionsFotoId: null, // Rasterpositionen neuer Steine kommen nur aus diesem Foto (Übersichtsfoto)
        _zuordnungZuschnitte: [],
        importLaeuft: false,
        importHinweise: [],
        uebernehmenLaeuft: false,
        fotoUebernahmeLaeuft: null,     // Zuschnitt-ID, deren Foto gerade übernommen wird

        async init() {
            const pfad = Alpine.store('router').pfad || [];
            if (pfad[0] === 'ort') {
                this.ortId  = parseInt(pfad[1], 10) || null;
                this.fotoId = parseInt(pfad[2], 10) || null;
            } else {
                this.fotoId = parseInt(pfad[0], 10) || null;   // alte Adresse #erfassung/{fotoId}
            }
            if (!this.ortId && !this.fotoId) {
                this.fehler = 'Kein Verlegeort angegeben.';
                this.laden = false;
                return;
            }
            this._tastatur = (e) => this.taste(e);
            window.addEventListener('keydown', this._tastatur);
            this._resize = () => this.zeichnen();
            window.addEventListener('resize', this._resize);
            this._verlassen = (e) => { if (this.ungespeichert) { e.preventDefault(); e.returnValue = ''; } };
            window.addEventListener('beforeunload', this._verlassen);
            try {
                if (!this.ortId) {
                    const d = await api.get('/verlegeort-fotos/' + this.fotoId + '/erfassung');
                    this.ortId = Number(d.foto.verlegeort_id);
                }
                await this.ladeOrt();
            } catch (e) {
                this.fehler = e.message || 'Verlegeort konnte nicht geladen werden.';
                this.laden = false;
                return;
            }
            if (!this.fotos.some(f => f.id === this.fotoId)) {
                const start = this.fotos.find(f => f.foto_pfad && f.typ === 'steine') || this.fotos.find(f => f.foto_pfad) || this.fotos[0];
                this.fotoId = start ? start.id : null;
            }
            if (!this.fotoId) {
                this.fehler = 'Dieser Verlegeort hat noch keine Fotos.';
                this.laden = false;
                return;
            }
            this._adresseSetzen();
            await this.ladeDaten();
        },

        // Übersicht aller Fotos des Verlegeorts (auch nach Speichern/Zuordnen: Anzahl Zuschnitte)
        async ladeOrt() {
            const d = await api.get('/verlegeorte/' + this.ortId + '/erfassung');
            this.verlegeort = d.verlegeort;
            this.fotos      = d.fotos || [];
        },

        // Adresszeile auf das gewählte Foto setzen, ohne die Seite neu aufzubauen
        _adresseSetzen() {
            history.replaceState(null, '', '#erfassung/ort/' + this.ortId + '/' + this.fotoId);
        },

        async fotoWaehlen(id) {
            if (id === this.fotoId || this.fotoWechselLaeuft || this.speichern_laeuft) return;
            if (this.ungespeichert) {
                if (!window.confirm('Die Rahmen auf diesem Foto sind noch nicht gespeichert.\n\nJetzt speichern und das Foto wechseln?')) return;
                await this.speichern();
                if (this.ungespeichert) return;   // Speichern fehlgeschlagen: bleiben
            }
            this.fotoWechselLaeuft = true;
            if (_erfBild && typeof _erfBild.close === 'function') _erfBild.close();
            _erfBild = null; _erfDrag = null;
            for (const r of this.rahmen) if (r.vorschau?.startsWith('blob:')) URL.revokeObjectURL(r.vorschau);
            this.fotoId = id;
            this.foto = null;
            this.rahmen = [];
            this.auswahl = null;
            this.erkennungInfo = null;
            this.importHinweise = [];
            this.zuordnung = [];
            this._adresseSetzen();
            try {
                await this.ladeDaten();
            } finally {
                this.fotoWechselLaeuft = false;
            }
        },

        // Fotoleiste: Vorschaubild (lokal oder Commons)
        fotoVorschau(f) {
            if (f.foto_pfad) return this.dateiUrl(f.foto_pfad);
            if (f.wikimedia_commons) return 'https://commons.wikimedia.org/wiki/Special:FilePath/' + encodeURIComponent(this.commonsName(f.wikimedia_commons)) + '?width=200';
            return null;
        },

        // Nummernbereich eines Fotos in der durchgehenden Zählung, z. B. „Nr. 8–14“
        fotoBereich(f) {
            const n = f.id === this.fotoId ? this.rahmen.length : f.zuschnitte;
            if (!n) return 'keine Zuschnitte';
            const start = this._versatzFuer(this.fotos, f.id, this.fotoId, this.rahmen.length) + 1;
            return n === 1 ? 'Nr. ' + start : 'Nr. ' + start + '–' + (start + n - 1);
        },

        fotoTypText(typ) {
            return { steine: 'Steine', lage: 'Lage', umgebung: 'Umgebung', sonstig: 'Sonstiges' }[typ] || typ;
        },

        // Anzahl Zuschnitte auf den Fotos vor fotoId (gewähltes Foto zählt mit seiner aktuellen Rahmenzahl)
        _versatzFuer(fotos, fotoId, aktivId, aktivAnzahl) {
            let n = 0;
            for (const f of fotos) {
                if (f.id === fotoId) break;
                n += f.id === aktivId ? aktivAnzahl : (f.zuschnitte || 0);
            }
            return n;
        },

        // Durchgehende Nummer des ersten Zuschnitts auf dem gewählten Foto − 1
        get versatz() {
            return this._versatzFuer(this.fotos, this.fotoId, this.fotoId, this.rahmen.length);
        },

        // Zuschnitte aller Fotos (gewähltes Foto mit aktueller Rahmenzahl) – für ZIP/Import
        get zuschnitteGesamt() {
            return this._versatzFuer(this.fotos, null, this.fotoId, this.rahmen.length);
        },

        fotoNummer(fotoId) {
            return this.fotos.findIndex(f => f.id === Number(fotoId)) + 1;
        },

        destroy() {
            window.removeEventListener('keydown', this._tastatur);
            window.removeEventListener('resize', this._resize);
            window.removeEventListener('beforeunload', this._verlassen);
            _erfBild = null; _erfCanvas = null; _erfDrag = null;
        },

        // ----- Laden -------------------------------------------------------
        // erstesMal: Ladeanzeige + Bild laden; danach (z. B. nach dem Speichern) nur die Daten
        async ladeDaten(erstesMal = true) {
            if (erstesMal) this.laden = true;
            this.fehler = null;
            try {
                const d = await api.get('/verlegeort-fotos/' + this.fotoId + '/erfassung');
                this.foto       = d.foto;
                this.verlegeort = d.verlegeort;
                this.bestand    = d.bestand || [];
                this.rahmen     = (d.zuschnitte || []).map(z => ({
                    key: this.naechsterKey++, id: z.id, r: this._ausEcken(z.ecken), geaendert: false,
                    vorschau: this.dateiUrl(z.dateipfad),
                    stein: z.nachname ? [z.vorname, z.nachname].filter(Boolean).join(' ') : null,
                }));
                this.ungespeichert = false;
            } catch (e) {
                this.fehler = e.message || 'Foto konnte nicht geladen werden.';
            } finally {
                this.laden = false;
            }
            if (!this.fehler) await this.ladeZuordnung();
            // Erst nach "laden = false" existiert die Leinwand im DOM
            if (erstesMal && this.foto?.foto_pfad) await this.ladeBild();
        },

        async ladeBild() {
            this.bildLaden = true;
            try {
                const res = await fetch(CONFIG.apiBase + '/verlegeort-fotos/' + this.fotoId + '/bild', { credentials: 'include' });
                if (!res.ok) throw new Error('Bild konnte nicht geladen werden (' + res.status + ').');
                const blob = await res.blob();
                _erfBild = await createImageBitmap(blob, { imageOrientation: 'from-image' });
                await this.$nextTick();
                _erfCanvas = this.$refs.leinwand;
                this.zeichnen();
            } catch (e) {
                this.fehler = e.message;
            } finally {
                this.bildLaden = false;
            }
        },

        async arbeitskopieLaden() {
            this.bildLaden = true;
            try {
                this.foto = await api.post('/verlegeort-fotos/' + this.fotoId + '/arbeitskopie', {});
                await this.ladeOrt().catch(() => {});
                await this.ladeBild();
            } catch (e) {
                this.fehler = e.message || 'Arbeitskopie konnte nicht geladen werden.';
                this.bildLaden = false;
            }
        },

        // ----- Anzeige -----------------------------------------------------
        get adresse() {
            const o = this.verlegeort;
            if (!o) return '';
            return [[o.strasse_aktuell, o.hausnummer_aktuell].filter(Boolean).join(' '), o.stadtteil].filter(Boolean).join(', ');
        },

        get sortiert() {
            return this._reihenfolge(this.rahmen);
        },

        nummer(key) {
            return this.versatz + this.sortiert.findIndex(r => r.key === key) + 1;
        },

        dateiUrl(pfad) {
            return pfad ? CONFIG.apiBase.replace(/\/api$/, '') + '/uploads/' + pfad : null;
        },

        _massstab() {
            return _erfCanvas && _erfBild ? _erfCanvas.clientWidth / _erfBild.width : 1;
        },

        zeichnen(lupe = null) {
            const cv = _erfCanvas;
            if (!cv || !_erfBild) return;
            const dpr    = window.devicePixelRatio || 1;
            const breite = cv.parentElement.clientWidth;
            const hoehe  = Math.round(breite * _erfBild.height / _erfBild.width);
            if (cv.width !== Math.round(breite * dpr) || cv.height !== Math.round(hoehe * dpr)) {
                cv.width  = Math.round(breite * dpr);
                cv.height = Math.round(hoehe * dpr);
                cv.style.height = hoehe + 'px';
            }
            const ctx = cv.getContext('2d');
            const s   = cv.width / _erfBild.width;
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.drawImage(_erfBild, 0, 0, cv.width, cv.height);

            const sortiert = this.sortiert;
            const versatz  = this.versatz;
            for (const rah of this.rahmen) {
                const gewaehlt = rah.key === this.auswahl;
                const { x0, y0, x1, y1 } = rah.r;
                const [a, b, c, d] = [x0 * s, y0 * s, (x1 - x0) * s, (y1 - y0) * s];
                ctx.fillStyle = gewaehlt ? 'rgba(0, 120, 255, 0.15)' : 'rgba(255, 200, 0, 0.08)';
                ctx.fillRect(a, b, c, d);
                ctx.lineWidth   = (gewaehlt ? 3 : 2) * dpr;
                ctx.strokeStyle = gewaehlt ? '#0a74ff' : '#ffcc00';
                ctx.strokeRect(a, b, c, d);
                // Nummer
                const nr = String(versatz + sortiert.findIndex(x => x.key === rah.key) + 1);
                ctx.font = `bold ${14 * dpr}px sans-serif`;
                ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                ctx.fillStyle = 'rgba(0,0,0,0.6)';
                ctx.beginPath(); ctx.arc(a + c / 2, b + d / 2, 12 * dpr, 0, Math.PI * 2); ctx.fill();
                ctx.fillStyle = '#fff';
                ctx.fillText(nr, a + c / 2, b + d / 2);
                // Griffe: Ecken und Kantenmitten
                for (const [gx, gy] of this._griffe(rah.r)) {
                    ctx.beginPath();
                    ctx.arc(gx * s, gy * s, (gewaehlt ? 6 : 4) * dpr, 0, Math.PI * 2);
                    ctx.fillStyle = '#fff'; ctx.fill();
                    ctx.lineWidth = 2 * dpr; ctx.strokeStyle = gewaehlt ? '#0a74ff' : '#ff8c00'; ctx.stroke();
                }
            }

            // Lupe beim Ziehen eines Griffs: Originalauflösung um den Punkt
            if (lupe) {
                const r = 70 * dpr, zoom = 2.5;
                const [qx, qy] = lupe;
                const ziel = [qx * s < cv.width / 2 ? cv.width - r - 10 * dpr : r + 10 * dpr, r + 10 * dpr];
                const qr = r / (s * zoom);
                ctx.save();
                ctx.beginPath(); ctx.arc(ziel[0], ziel[1], r, 0, Math.PI * 2); ctx.clip();
                ctx.drawImage(_erfBild, qx - qr, qy - qr, qr * 2, qr * 2, ziel[0] - r, ziel[1] - r, r * 2, r * 2);
                ctx.strokeStyle = '#ff0040'; ctx.lineWidth = 1 * dpr;
                ctx.beginPath();
                ctx.moveTo(ziel[0] - r, ziel[1]); ctx.lineTo(ziel[0] + r, ziel[1]);
                ctx.moveTo(ziel[0], ziel[1] - r); ctx.lineTo(ziel[0], ziel[1] + r);
                ctx.stroke();
                ctx.restore();
                ctx.beginPath(); ctx.arc(ziel[0], ziel[1], r, 0, Math.PI * 2);
                ctx.lineWidth = 2 * dpr; ctx.strokeStyle = '#fff'; ctx.stroke();
            }
        },

        // Griffpositionen: 4 Ecken + 4 Kantenmitten, jeweils mit den Kanten, die sie bewegen
        _griffe({ x0, y0, x1, y1 }) {
            const mx = (x0 + x1) / 2, my = (y0 + y1) / 2;
            return [
                [x0, y0, 'x0', 'y0'], [x1, y0, 'x1', 'y0'], [x1, y1, 'x1', 'y1'], [x0, y1, 'x0', 'y1'],
                [mx, y0, null, 'y0'], [x1, my, 'x1', null], [mx, y1, null, 'y1'], [x0, my, 'x0', null],
            ];
        },

        // ----- Maus/Touch --------------------------------------------------
        _bildPunkt(e) {
            const rect = _erfCanvas.getBoundingClientRect();
            const s = this._massstab();
            return [
                Math.min(Math.max((e.clientX - rect.left) / s, 0), _erfBild.width),
                Math.min(Math.max((e.clientY - rect.top) / s, 0), _erfBild.height),
            ];
        },

        zeigerRunter(e) {
            if (!_erfBild) return;
            e.preventDefault();
            _erfCanvas.setPointerCapture(e.pointerId);
            const p = this._bildPunkt(e);
            const toleranz = ERF_GRIFF / this._massstab();

            // 1. Griff (gewählter Rahmen zuerst)
            const kandidaten = [...this.rahmen].sort((a, b) => (b.key === this.auswahl) - (a.key === this.auswahl));
            for (const rah of kandidaten) {
                const griff = this._griffe(rah.r).find(([gx, gy]) => Math.hypot(gx - p[0], gy - p[1]) <= toleranz);
                if (griff) {
                    this.auswahl = rah.key;
                    _erfDrag = { art: 'griff', key: rah.key, kanten: [griff[2], griff[3]], ursprung: { ...rah.r } };
                    this.zeichnen(p);
                    return;
                }
            }
            // 2. Innerhalb eines Rahmens: verschieben
            const innen = [...this.rahmen].reverse().find(rah => this._innerhalb(p, rah.r));
            if (innen) {
                this.auswahl = innen.key;
                _erfDrag = { art: 'rahmen', key: innen.key, start: p, ursprung: { ...innen.r } };
                this.zeichnen();
                return;
            }
            // 3. Freie Fläche: neuen Rahmen aufziehen
            this.auswahl = null;
            _erfDrag = { art: 'neu', start: p, key: null };
            this.zeichnen();
        },

        zeigerBewegen(e) {
            if (!_erfDrag || !_erfBild) return;
            const p = this._bildPunkt(e);
            const d = _erfDrag;

            if (d.art === 'neu') {
                if (!d.key && Math.max(Math.abs(p[0] - d.start[0]), Math.abs(p[1] - d.start[1])) * this._massstab() < 8) return;  // nur Klick
                if (!d.key) {
                    const rah = { key: this.naechsterKey++, id: null, r: null, geaendert: true, vorschau: null, stein: null };
                    this.rahmen.push(rah);
                    d.key = rah.key;
                    this.auswahl = rah.key;
                }
                this._rahmen(d.key).r = this._normal({ x0: d.start[0], y0: d.start[1], x1: p[0], y1: p[1] });
                this.zeichnen();
                return;
            }

            const rah = this._rahmen(d.key);
            if (!rah) return;
            if (d.art === 'griff') {
                const neu = { ...d.ursprung };
                const [kx, ky] = d.kanten;
                if (kx) neu[kx] = p[0];
                if (ky) neu[ky] = p[1];
                rah.r = this._normal(neu);
                this.zeichnen(p);
            } else if (d.art === 'rahmen') {
                const u = d.ursprung, w = u.x1 - u.x0, h = u.y1 - u.y0;
                const dx = Math.min(Math.max(p[0] - d.start[0], -u.x0), _erfBild.width - u.x1);
                const dy = Math.min(Math.max(p[1] - d.start[1], -u.y0), _erfBild.height - u.y1);
                rah.r = { x0: u.x0 + dx, y0: u.y0 + dy, x1: u.x0 + dx + w, y1: u.y0 + dy + h };
                this.zeichnen();
            }
        },

        zeigerHoch() {
            const d = _erfDrag;
            _erfDrag = null;
            if (!d) return;
            if (d.key) {
                const rah = this._rahmen(d.key);
                if (rah) {
                    const zuKlein = rah.r.x1 - rah.r.x0 < ERF_MIN_SEITE || rah.r.y1 - rah.r.y0 < ERF_MIN_SEITE;
                    if (d.art === 'neu' && zuKlein) {
                        this.rahmen = this.rahmen.filter(x => x.key !== d.key);
                        this.auswahl = null;
                    } else if (!d.ursprung || ['x0', 'y0', 'x1', 'y1'].some(k => rah.r[k] !== d.ursprung[k])) {
                        rah.geaendert = true;
                        this.ungespeichert = true;
                        this.vorschauAktualisieren(rah);
                    }
                }
            }
            this.zeichnen();
        },

        taste(e) {
            if (!this.auswahl || ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) return;
            if (e.key === 'Delete' || e.key === 'Backspace') {
                e.preventDefault();
                this.rahmenLoeschen(this.auswahl);
            } else if (e.key === 'Escape') {
                this.auswahl = null;
                this.zeichnen();
            }
        },

        // ----- Rahmen-Aktionen ---------------------------------------------
        _rahmen(key) {
            return this.rahmen.find(r => r.key === key);
        },

        waehlen(key) {
            this.auswahl = key;
            this.zeichnen();
        },

        rahmenLoeschen(key) {
            this.rahmen = this.rahmen.filter(r => r.key !== key);
            if (this.auswahl === key) this.auswahl = null;
            this.ungespeichert = true;
            this.zeichnen();
        },

        // Rand um den gewählten Rahmen vergrößern/verkleinern (Anteil der kürzeren Seite)
        randAendern(key, anteil) {
            const rah = this._rahmen(key);
            if (!rah) return;
            const { x0, y0, x1, y1 } = rah.r;
            const delta = Math.min(x1 - x0, y1 - y0) * anteil;
            const neu = this._begrenzen({ x0: x0 - delta, y0: y0 - delta, x1: x1 + delta, y1: y1 + delta });
            if (neu.x1 - neu.x0 < ERF_MIN_SEITE || neu.y1 - neu.y0 < ERF_MIN_SEITE) return;
            rah.r = neu;
            rah.geaendert = true;
            this.ungespeichert = true;
            this.vorschauAktualisieren(rah);
            this.zeichnen();
        },

        alleLoeschen() {
            this.rahmen = [];
            this.auswahl = null;
            this.ungespeichert = true;
            this.zeichnen();
        },

        // ----- Geometrie ---------------------------------------------------
        _normal({ x0, y0, x1, y1 }) {
            return this._begrenzen({ x0: Math.min(x0, x1), y0: Math.min(y0, y1), x1: Math.max(x0, x1), y1: Math.max(y0, y1) });
        },

        _begrenzen({ x0, y0, x1, y1 }) {
            const W = _erfBild ? _erfBild.width : Infinity, H = _erfBild ? _erfBild.height : Infinity;
            return { x0: Math.max(0, x0), y0: Math.max(0, y0), x1: Math.min(W, x1), y1: Math.min(H, y1) };
        },

        // Gespeicherte Ecken (auch nach Drehen des Fotos in beliebiger Reihenfolge) → Rechteck
        _ausEcken(ecken) {
            const xs = ecken.map(p => p[0]), ys = ecken.map(p => p[1]);
            return { x0: Math.min(...xs), y0: Math.min(...ys), x1: Math.max(...xs), y1: Math.max(...ys) };
        },

        _zuEcken({ x0, y0, x1, y1 }) {
            const r = (v) => Math.round(v * 10) / 10;
            return [[r(x0), r(y0)], [r(x1), r(y0)], [r(x1), r(y1)], [r(x0), r(y1)]];
        },

        _innerhalb([px, py], { x0, y0, x1, y1 }) {
            return px >= x0 && px <= x1 && py >= y0 && py <= y1;
        },

        // Zeilenweise Reihenfolge wie auf dem Foto: oben nach unten, links nach rechts
        _reihenfolge(liste) {
            return this._zeilen(liste).flat();
        },

        // Zeilen (oben nach unten), je Zeile links nach rechts; Einträge brauchen .r
        _zeilen(liste) {
            if (liste.length < 2) return liste.length ? [[...liste]] : [];
            const mitten = liste.map(rah => ({ rah, mx: (rah.r.x0 + rah.r.x1) / 2, my: (rah.r.y0 + rah.r.y1) / 2, h: rah.r.y1 - rah.r.y0 }));
            const hoehen = mitten.map(x => x.h).sort((a, b) => a - b);
            const toleranz = hoehen[Math.floor(hoehen.length / 2)] * 0.5;
            mitten.sort((a, b) => a.my - b.my);
            const zeilen = [];
            for (const x of mitten) {
                const zeile = zeilen.find(z => Math.abs(z.y - x.my) <= toleranz);
                if (zeile) { zeile.eintraege.push(x); zeile.y = zeile.eintraege.reduce((a, e) => a + e.my, 0) / zeile.eintraege.length; }
                else zeilen.push({ y: x.my, eintraege: [x] });
            }
            zeilen.sort((a, b) => a.y - b.y);
            return zeilen.map(z => z.eintraege.sort((a, b) => a.mx - b.mx).map(e => e.rah));
        },

        // ----- Ausschnitt --------------------------------------------------
        // Rechteck aus dem Original ausschneiden; längste Seite höchstens maxSeite (nie vergrößern)
        _ausschneiden({ x0, y0, x1, y1 }, maxSeite) {
            const w = x1 - x0, h = y1 - y0;
            const f = Math.min(1, maxSeite / Math.max(w, h));
            const oc = new OffscreenCanvas(Math.max(1, Math.round(w * f)), Math.max(1, Math.round(h * f)));
            const ctx = oc.getContext('2d');
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(_erfBild, x0, y0, w, h, 0, 0, oc.width, oc.height);
            return oc;
        },

        async vorschauAktualisieren(rah) {
            if (!_erfBild || !rah.r) return;
            const blob = await this._ausschneiden(rah.r, ERF_VORSCHAU).convertToBlob({ type: 'image/jpeg', quality: 0.85 });
            if (rah.vorschau?.startsWith('blob:')) URL.revokeObjectURL(rah.vorschau);
            rah.vorschau = URL.createObjectURL(blob);
        },

        // ----- Automatische Erkennung (opencv.js) --------------------------
        // Achtung: window.cv ist ein Emscripten-Modul mit eigener then()-Methode. Ein Promise mit
        // so einem Objekt aufzulösen, ruft then() endlos erneut auf und blockiert die Seite –
        // deshalb then() vor dem Auflösen entfernen und das Ergebnis in ein Objekt verpacken.
        _opencv() {
            if (!_opencvLaden) {
                _opencvLaden = new Promise((resolve, reject) => {
                    const fertig = (c) => { delete c.then; window.cv = c; resolve({ cv: c }); };
                    if (window.cv && window.cv.Mat) { fertig(window.cv); return; }
                    const s = document.createElement('script');
                    s.src = 'https://docs.opencv.org/4.10.0/opencv.js';
                    s.async = true;
                    s.onload = () => {
                        const c = window.cv;
                        if (c && c.Mat) fertig(c);
                        else if (c && typeof c.then === 'function') c.then(fertig);
                        else if (c) c.onRuntimeInitialized = () => fertig(c);
                        else reject(new Error('opencv.js nicht verfügbar.'));
                    };
                    s.onerror = () => { _opencvLaden = null; reject(new Error('opencv.js konnte nicht geladen werden.')); };
                    document.head.appendChild(s);
                });
            }
            return _opencvLaden;
        },

        async automatischErkennen() {
            if (!_erfBild) return;
            this.erkennung_laeuft = true;
            this.erkennungInfo = null;
            try {
                const { cv } = await this._opencv();
                const gefunden = this._steineFinden(cv);
                let neu = 0;
                for (const r of gefunden) {
                    const mitte = [(r.x0 + r.x1) / 2, (r.y0 + r.y1) / 2];
                    if (this.rahmen.some(rah => this._innerhalb(mitte, rah.r))) continue;   // schon vorhanden
                    this.rahmen.push({ key: this.naechsterKey++, id: null, r, geaendert: true, vorschau: null, stein: null });
                    // Die reaktive Kopie aus dem Array verwenden – sonst bemerkt Alpine die Vorschau nicht
                    this.vorschauAktualisieren(this.rahmen[this.rahmen.length - 1]);
                    neu++;
                }
                if (neu) this.ungespeichert = true;
                this.erkennungInfo = neu
                    ? neu + ' Stein' + (neu === 1 ? '' : 'e') + ' erkannt – bitte Rahmen prüfen.'
                    : 'Keine (weiteren) Steine erkannt. Rahmen bitte von Hand aufziehen.';
                this.zeichnen();
            } catch (e) {
                this.erkennungInfo = 'Erkennung fehlgeschlagen: ' + (e.message || e);
            } finally {
                this.erkennung_laeuft = false;
            }
        },

        // Messingfarbene, annähernd quadratische Flächen finden → gerade Rechtecke mit Rand.
        // Messing ist gelblich, Pflaster grau/bläulich – auch bei mattem, blassem Messing
        // trennt der b*-Kanal (Gelb–Blau) im Lab-Farbraum beides zuverlässig (Schwelle per Otsu).
        _steineFinden(cv) {
            const f = Math.min(1, 1600 / Math.max(_erfBild.width, _erfBild.height));
            const w = Math.round(_erfBild.width * f), h = Math.round(_erfBild.height * f);
            const oc = new OffscreenCanvas(w, h);
            const octx = oc.getContext('2d', { willReadFrequently: true });
            octx.drawImage(_erfBild, 0, 0, w, h);

            const mats = [];
            const neu = (m) => { mats.push(m); return m; };
            const rgba  = neu(cv.matFromImageData(octx.getImageData(0, 0, w, h)));
            const rgb   = neu(new cv.Mat()), lab = neu(new cv.Mat()), maske = neu(new cv.Mat());
            const kanaele = neu(new cv.MatVector());
            cv.cvtColor(rgba, rgb, cv.COLOR_RGBA2RGB);
            cv.cvtColor(rgb, lab, cv.COLOR_RGB2Lab);
            cv.split(lab, kanaele);
            const gelb = neu(kanaele.get(2));
            cv.GaussianBlur(gelb, gelb, new cv.Size(7, 7), 0);
            cv.threshold(gelb, maske, 0, 255, cv.THRESH_BINARY + cv.THRESH_OTSU);

            // Gravur-Lücken schließen, schmale Stege zwischen Nachbarsteinen kappen
            const ungerade = (x) => Math.max(3, Math.round(x) | 1);
            const kZu  = neu(cv.getStructuringElement(cv.MORPH_RECT, new cv.Size(5, 5)));
            const kAuf = neu(cv.getStructuringElement(cv.MORPH_RECT, new cv.Size(ungerade(w / 107), ungerade(w / 107))));
            cv.morphologyEx(maske, maske, cv.MORPH_CLOSE, kZu);
            cv.morphologyEx(maske, maske, cv.MORPH_OPEN, kAuf);

            const konturen = neu(new cv.MatVector()), hier = neu(new cv.Mat());
            cv.findContours(maske, konturen, hier, cv.RETR_EXTERNAL, cv.CHAIN_APPROX_SIMPLE);

            const flaeche = w * h, kandidaten = [];
            for (let i = 0; i < konturen.size(); i++) {
                const c = konturen.get(i);
                const a = cv.contourArea(c);
                if (a >= flaeche * 0.002 && a <= flaeche * 0.5) {
                    const br = cv.boundingRect(c);
                    const lang = Math.max(br.width, br.height), kurz = Math.max(1, Math.min(br.width, br.height));
                    kandidaten.push({
                        r: { x0: br.x, y0: br.y, x1: br.x + br.width, y1: br.y + br.height },
                        a, verh: lang / kurz, fuellung: a / Math.max(1, br.width * br.height),
                    });
                }
                c.delete();
            }
            mats.forEach(m => m.delete());

            // Typische Steingröße = Median der annähernd quadratischen Flächen
            const quadratisch = kandidaten.filter(k => k.verh <= 1.4 && k.fuellung >= 0.7).map(k => k.a).sort((x, y) => x - y);
            const median = quadratisch[Math.floor(quadratisch.length / 2)];
            if (!median) return [];

            const steine = [];
            for (const k of kandidaten) {
                if (k.fuellung < 0.6) continue;
                const anzahl = Math.round(k.a / median);
                if (k.verh <= 1.4 && k.a >= median * 0.5 && k.a <= median * 1.6) {
                    steine.push(k.r);
                } else if (anzahl >= 2 && anzahl <= 4 && Math.abs(k.verh - anzahl) <= 0.5) {
                    steine.push(...this._rechteckTeilen(k.r, anzahl));   // zusammengewachsene Nachbarsteine
                }
            }

            // Zurück in Originalkoordinaten, mit Rand um den Stein
            return steine.map(({ x0, y0, x1, y1 }) => {
                const rand = Math.max(x1 - x0, y1 - y0) * ERF_RAND;
                return this._begrenzen({ x0: x0 / f - rand / f, y0: y0 / f - rand / f, x1: x1 / f + rand / f, y1: y1 / f + rand / f });
            });
        },

        // Teilt ein Rechteck entlang seiner längeren Seite in n gleich große Rechtecke
        _rechteckTeilen({ x0, y0, x1, y1 }, n) {
            const teile = [];
            const quer = x1 - x0 >= y1 - y0;
            for (let i = 0; i < n; i++) {
                teile.push(quer
                    ? { x0: x0 + (x1 - x0) * i / n, y0, x1: x0 + (x1 - x0) * (i + 1) / n, y1 }
                    : { x0, y0: y0 + (y1 - y0) * i / n, x1, y1: y0 + (y1 - y0) * (i + 1) / n });
            }
            return teile;
        },

        // ----- Zuordnung: inschriften.json importieren und übernehmen ---------
        async ladeZuordnung() {
            try {
                this._zuordnungAufbauen(await api.get('/verlegeorte/' + this.ortId + '/zuordnung'));
            } catch (e) {
                this.fehler = e.message || 'Zuordnung konnte nicht geladen werden.';
            }
        },

        async inschriftenImportieren(ev) {
            const datei = ev.target.files?.[0];
            ev.target.value = '';
            if (!datei) return;
            this.importLaeuft = true;
            this.fehler = null;
            this.importHinweise = [];
            try {
                let inhalt;
                try { inhalt = JSON.parse(await datei.text()); }
                catch { throw new Error('Die Datei ist kein gültiges JSON.'); }
                const d = await api.post('/verlegeorte/' + this.ortId + '/inschriften', inhalt);
                this.importHinweise = d.hinweise || [];
                this._zuordnungAufbauen(d);
                Alpine.store('notify').success(d.importiert + ' Inschrift' + (d.importiert === 1 ? '' : 'en') + ' importiert.');
            } catch (e) {
                this.fehler = e.message || 'Import fehlgeschlagen.';
            } finally {
                this.importLaeuft = false;
            }
        },

        _zuordnungAufbauen(d) {
            this.bestand = d.bestand || [];
            this._zuordnungZuschnitte = d.zuschnitte || [];
            this.positionsFotoId = this._positionsFoto(this._zuordnungZuschnitte, this.positionsFotoId);
            const positionen = this._rasterPositionen(this._zuordnungZuschnitte.filter(z => Number(z.verlegeort_foto_id) === this.positionsFotoId));
            const belegt = new Set(this.bestand.filter(b => b.pos_x != null && b.pos_y != null).map(b => b.pos_x + '/' + b.pos_y));
            const startAktion = { bestand_sicher: 'bestand', bestand_unsicher: '', person: 'person', neu: 'neu', ohne_erkennung: 'ueberspringen' };

            this.zuordnung = (d.zuschnitte || []).map(z => {
                const v   = d.vorschlaege?.[z.id] || { art: 'ohne_erkennung' };
                const erk = z.erkennung || null;
                const f   = erk?.felder || {};
                const pos = positionen[z.id];
                const e = {
                    id: z.id,
                    foto_id: Number(z.verlegeort_foto_id),
                    bild: this.dateiUrl(z.dateipfad),
                    erk,
                    art: v.art,
                    konflikt: !!v.konflikt,
                    kandidaten: v.kandidaten || [],
                    personen: v.personen || [],
                    zugeordnet: z.stolperstein_id ? { stein_id: z.stolperstein_id, name: [z.vorname, z.nachname].filter(Boolean).join(' '),
                                                 hat_foto: !!z.stein_foto_pfad, foto_ist_zuschnitt: !!z.foto_ist_zuschnitt } : null,
                    aktion: z.stolperstein_id ? null : (startAktion[v.art] ?? 'ueberspringen'),
                    stein_id: v.stein_id ?? null,
                    person_id: v.person_id ?? null,
                    foto: true,
                    inschrift: !!erk?.inschrift,
                    inschrift_text: erk?.inschrift || '',
                    person: {
                        titel: f.titel || '', vorname: f.vorname || '', nachname: f.nachname || '',
                        geburtsname: f.geburtsname || '', jahrgang: f.jahrgang ?? '',
                    },
                    pos: pos && !belegt.has(pos.x + '/' + pos.y) ? pos : null,
                };
                if (e.stein_id) this._bestandVorgaben(e);
                return e;
            });
            // Derselbe Bestandsstein auf mehreren Fotos: Foto/Inschrift nur beim ersten vorschlagen
            const mitFoto = new Set(), mitInschrift = new Set();
            for (const e of this.zuordnung) {
                if (e.zugeordnet || e.aktion !== 'bestand' || !e.stein_id) continue;
                if (e.foto) { if (mitFoto.has(e.stein_id)) e.foto = false; else mitFoto.add(e.stein_id); }
                if (e.inschrift) { if (mitInschrift.has(e.stein_id)) e.inschrift = false; else mitInschrift.add(e.stein_id); }
            }
        },

        // Übersichtsfoto für die Rasterpositionen: gewähltes, wenn es noch Zuschnitte hat, sonst das mit den meisten
        _positionsFoto(zuschnitte, bisher) {
            const anzahl = new Map();
            for (const z of zuschnitte) {
                const f = Number(z.verlegeort_foto_id);
                anzahl.set(f, (anzahl.get(f) || 0) + 1);
            }
            if (bisher != null && anzahl.has(Number(bisher))) return Number(bisher);
            let best = null;
            for (const [f, n] of anzahl) if (best === null || n > anzahl.get(best)) best = f;   // Map behält die Reihenfolge: bei Gleichstand das erste Foto
            return best;
        },

        // Anderes Foto als Übersichtsfoto: Positionen neu berechnen (gewählte Aktionen bleiben)
        positionsFotoWaehlen(id) {
            this.positionsFotoId = Number(id);
            const positionen = this._rasterPositionen(this._zuordnungZuschnitte.filter(z => Number(z.verlegeort_foto_id) === this.positionsFotoId));
            const belegt = new Set(this.bestand.filter(b => b.pos_x != null && b.pos_y != null).map(b => b.pos_x + '/' + b.pos_y));
            for (const e of this.zuordnung) {
                const pos = positionen[e.id];
                e.pos = pos && !belegt.has(pos.x + '/' + pos.y) ? pos : null;
            }
        },

        // Fotos, die Zuschnitte in der Zuordnung haben (für die Auswahl des Übersichtsfotos)
        get zuordnungFotos() {
            const ids = [...new Set(this.zuordnung.map(e => e.foto_id))];
            return ids.map(id => ({ id, nummer: this.fotoNummer(id), anzahl: this.zuordnung.filter(e => e.foto_id === id).length }));
        },

        // Rasterposition (Spalte/Zeile, ab 1) aus der Lage der Zuschnitte auf dem Foto
        _rasterPositionen(zuschnitte) {
            const liste = zuschnitte.map(z => ({ id: z.id, r: this._ausEcken(z.ecken) }));
            const pos = {};
            this._zeilen(liste).forEach((zeile, y) => zeile.forEach((x, i) => { pos[x.id] = { x: i + 1, y: y + 1 }; }));
            return pos;
        },

        // Bestandssteine nicht stillschweigend ändern: Foto/Inschrift nur, wenn dort noch nichts ist
        _bestandVorgaben(e) {
            const b = this.bestandStein(e.stein_id);
            if (!b) return;
            e.foto      = !Number(b.hat_foto);
            e.inschrift = !!e.inschrift_text && !(b.inschrift || '').trim();
        },

        bestandWaehlen(e, wert) {
            e.stein_id = wert ? parseInt(wert, 10) : null;
            this._bestandVorgaben(e);
        },

        aktionWaehlen(e, aktion) {
            e.aktion = aktion;
            if (aktion === 'bestand') {
                if (!e.stein_id) e.stein_id = e.kandidaten[0]?.stein_id ?? null;
                this._bestandVorgaben(e);
            } else if (aktion === 'person' || aktion === 'neu') {
                e.foto = true;
                e.inschrift = !!e.inschrift_text;
                if (aktion === 'person' && !e.person_id) e.person_id = e.personen[0]?.id ?? null;
            }
        },

        bestandStein(id) {
            return this.bestand.find(b => Number(b.stein_id) === Number(id)) || null;
        },

        personName(p) {
            if (!p) return '';
            return [p.titel, p.vorname, p.nachname].filter(Boolean).join(' ')
                + (p.geburtsname ? ' geb. ' + p.geburtsname : '')
                + (p.jahrgang ? ' (Jg. ' + p.jahrgang + ')' : '');
        },

        kandidatStufe(e, steinId) {
            return e.kandidaten.find(k => k.stein_id === Number(steinId))?.stufe || null;
        },

        artText(art) {
            return {
                bestand_sicher: 'Bestand', bestand_unsicher: 'Bestand?', person: 'Person bekannt',
                neu: 'Neu', zugeordnet: 'Zugeordnet', ohne_erkennung: 'Ohne Erkennung',
            }[art] || art;
        },

        // Für den Vergleich: Anführungszeichen-Varianten (´ ' ‘ ’ ` „ " “) und Leerraum gleichsetzen
        _vergleichsform(text) {
            // Leerraum am Zeilenrand und Leerzeilen am Ende zählen nicht als Abweichung
            return (text || '').replace(/[´'‘’`]/g, '´').replace(/[„“”"]/g, '"')
                .replace(/\r/g, '').replace(/[ \t ]+/g, ' ')
                .split('\n').map(z => z.trim()).join('\n').trim();
        },

        // Zeilenweiser Vergleich der Inschriften (für die Anzeige)
        inschriftZeilen(alt, neu) {
            const a = (alt || '').split('\n'), n = (neu || '').split('\n');
            return Array.from({ length: Math.max(a.length, n.length) }, (_, i) => ({
                alt: a[i] ?? '', neu: n[i] ?? '', gleich: this._vergleichsform(a[i]) === this._vergleichsform(n[i]),
            }));
        },

        inschriftWeichtAb(e) {
            const b = this.bestandStein(e.stein_id);
            return !!b && !!(b.inschrift || '').trim() && this._vergleichsform(b.inschrift) !== this._vergleichsform(e.inschrift_text);
        },

        // Vorhandenes Foto eines Bestandssteins (lokal oder Commons) für die Anzeige
        bestandFotoUrl(b) {
            if (!b) return null;
            if (b.foto_pfad) return this.dateiUrl(b.foto_pfad);
            if (b.wikimedia_commons) return 'https://commons.wikimedia.org/wiki/Special:FilePath/' + encodeURIComponent(this.commonsName(b.wikimedia_commons)) + '?width=300';
            return null;
        },

        // Manche Dateinamen sind URL-kodiert gespeichert (Stra%C3%9Fe) – für Anzeige und Links dekodieren
        commonsName(datei) {
            try { return decodeURIComponent(datei || ''); } catch { return datei || ''; }
        },

        eintragFehler(e) {
            if (e.zugeordnet || e.aktion === 'ueberspringen') return null;
            if (!e.aktion) return 'Bitte entscheiden.';
            if (e.aktion === 'bestand') {
                if (!e.stein_id) return 'Bitte einen Stein wählen.';
                // Derselbe Stein auf mehreren Fotos ist erlaubt – Foto und Inschrift aber nur aus einem Zuschnitt
                const andere = this.zuordnung.filter(x => x !== e && !x.zugeordnet && x.aktion === 'bestand' && Number(x.stein_id) === Number(e.stein_id));
                if (e.foto && andere.some(x => x.foto)) return 'Foto für diesen Stein mehrfach gewählt – nur bei einem Zuschnitt.';
                if (e.inschrift && e.inschrift_text && andere.some(x => x.inschrift && x.inschrift_text)) return 'Inschrift für diesen Stein mehrfach gewählt – nur bei einem Zuschnitt.';
            }
            if (e.aktion === 'person' && !e.person_id) return 'Bitte eine Person wählen.';
            if (e.aktion === 'neu' && !e.person.nachname.trim()) return 'Nachname fehlt.';
            if (e.aktion === 'neu' && e.person.jahrgang !== '' && !/^\d{4}$/.test(String(e.person.jahrgang))) return 'Jahrgang bitte vierstellig.';
            return null;
        },

        get zuordnungOffen() {
            return this.zuordnung.filter(e => !e.zugeordnet);
        },

        get zuordnungUebersicht() {
            const offen = this.zuordnungOffen;
            const z = (a) => offen.filter(e => e.aktion === a);
            const bestand = z('bestand');
            const teile = [];
            if (bestand.length) {
                const extra = [];
                const fotos = bestand.filter(e => e.foto).length;
                const inschr = bestand.filter(e => e.inschrift && e.inschrift_text).length;
                if (fotos) extra.push(fotos + ' Foto');
                if (inschr) extra.push(inschr + ' Inschrift');
                teile.push(bestand.length + ' Bestand' + (extra.length ? ' (' + extra.join(', ') + ' ergänzt)' : ''));
            }
            if (z('person').length) teile.push(z('person').length + ' neuer Stein für vorhandene Person');
            if (z('neu').length) teile.push(z('neu').length + ' neu');
            if (z('ueberspringen').length) teile.push(z('ueberspringen').length + ' übersprungen');
            const fehler = offen.filter(e => this.eintragFehler(e)).length;
            if (fehler) teile.push(fehler + ' noch zu klären');
            const fertig = this.zuordnung.length - offen.length;
            if (fertig) teile.push(fertig + ' bereits zugeordnet');
            return teile.join(' · ');
        },

        get kannUebernehmen() {
            const offen = this.zuordnungOffen;
            return offen.some(e => e.aktion && e.aktion !== 'ueberspringen') && !offen.some(e => this.eintragFehler(e));
        },

        async uebernehmen() {
            if (!this.kannUebernehmen) return;
            const eintraege = this.zuordnungOffen
                .filter(e => e.aktion && e.aktion !== 'ueberspringen')
                .map(e => ({
                    zuschnitt_id: e.id,
                    aktion: e.aktion,
                    stein_id: e.aktion === 'bestand' ? e.stein_id : null,
                    person_id: e.aktion === 'person' ? e.person_id : null,
                    foto: !!e.foto,
                    inschrift: !!e.inschrift,
                    inschrift_text: e.inschrift_text,
                    person: e.aktion === 'neu' ? { ...e.person, jahrgang: e.person.jahrgang === '' ? null : parseInt(e.person.jahrgang, 10) } : null,
                    pos_x: e.aktion !== 'bestand' ? e.pos?.x ?? null : null,
                    pos_y: e.aktion !== 'bestand' ? e.pos?.y ?? null : null,
                }));
            this.uebernehmenLaeuft = true;
            this.fehler = null;
            try {
                const d = await api.post('/verlegeorte/' + this.ortId + '/zuordnen', { eintraege });
                const n = d.zaehler || {};
                Alpine.store('notify').success(
                    'Übernommen: ' + (n.bestand || 0) + ' Bestand, ' + ((n.neu || 0) + (n.person || 0)) + ' neue Steine'
                    + ((n.neu || 0) ? ' (' + n.neu + ' neue Personen)' : '') + '.');
                await this.ladeDaten(false);
                await this.ladeOrt().catch(() => {});
                this.zeichnen();
            } catch (e) {
                this.fehler = e.message || 'Übernehmen fehlgeschlagen.';
            } finally {
                this.uebernehmenLaeuft = false;
            }
        },

        // Bereits zugeordneten Zuschnitt nachträglich als Steinfoto übernehmen (ersetzt das vorhandene Foto)
        async fotoUebernehmen(e) {
            if (!e.zugeordnet || this.fotoUebernahmeLaeuft) return;
            if (e.zugeordnet.hat_foto && !window.confirm('Das vorhandene Foto von „' + (e.zugeordnet.name || 'Stein ' + e.zugeordnet.stein_id)
                + '“ durch diesen Zuschnitt ersetzen?')) return;
            this.fotoUebernahmeLaeuft = e.id;
            this.fehler = null;
            try {
                await api.post('/verlegeort-fotos/' + e.foto_id + '/zuschnitte/' + e.id + '/foto-uebernehmen', {});
                Alpine.store('notify').success('Foto für ' + (e.zugeordnet.name || 'Stein ' + e.zugeordnet.stein_id) + ' übernommen.');
                await this.ladeZuordnung();
            } catch (err) {
                this.fehler = err.message || 'Foto konnte nicht übernommen werden.';
            } finally {
                this.fotoUebernahmeLaeuft = null;
            }
        },

        // ----- Speichern / ZIP ---------------------------------------------
        async speichern() {
            if (!_erfBild) return;
            this.speichern_laeuft = true;
            this.fehler = null;
            try {
                const fd = new FormData();
                const liste = [];
                const sortiert = this.sortiert;
                for (let i = 0; i < sortiert.length; i++) {
                    const rah = sortiert[i];
                    const eintrag = { id: rah.id, ecken: this._zuEcken(rah.r), reihenfolge: i + 1, datei: null };
                    if (rah.geaendert || !rah.id) {
                        const blob = await this._ausschneiden(rah.r, ERF_MAX_SEITE).convertToBlob({ type: 'image/jpeg', quality: 0.92 });
                        const feld = 'datei_' + i;
                        fd.append(feld, blob, 'zuschnitt_' + this.fotoId + '_' + (i + 1) + '.jpg');
                        eintrag.datei = feld;
                    }
                    liste.push(eintrag);
                }
                fd.append('zuschnitte', JSON.stringify(liste));
                await api.upload('/verlegeort-fotos/' + this.fotoId + '/zuschnitte', fd);
                Alpine.store('notify').success(liste.length + ' Zuschnitt' + (liste.length === 1 ? '' : 'e') + ' gespeichert.');
                const auswahlNr = this.auswahl ? this.sortiert.findIndex(r => r.key === this.auswahl) + 1 : null;
                await this.ladeDaten(false);
                await this.ladeOrt().catch(() => {});
                this.auswahl = auswahlNr ? this.sortiert[auswahlNr - 1]?.key ?? null : null;
                this.zeichnen();
            } catch (e) {
                this.fehler = e.message || 'Speichern fehlgeschlagen.';
            } finally {
                this.speichern_laeuft = false;
            }
        },

        async zipHerunterladen() {
            this.zipLaden = true;
            try {
                const res = await fetch(CONFIG.apiBase + '/verlegeorte/' + this.ortId + '/zuschnitte.zip', { credentials: 'include' });
                if (!res.ok) {
                    const j = await res.json().catch(() => ({}));
                    throw new Error(j.error || 'ZIP konnte nicht erstellt werden.');
                }
                const url = URL.createObjectURL(await res.blob());
                const a = document.createElement('a');
                a.href = url;
                a.download = 'zuschnitte_ort' + this.ortId + '.zip';
                a.click();
                setTimeout(() => URL.revokeObjectURL(url), 2000);
            } catch (e) {
                this.fehler = e.message;
            } finally {
                this.zipLaden = false;
            }
        },

        zurueck() {
            if (this.ungespeichert && !window.confirm('Ungespeicherte Änderungen verwerfen?')) return;
            this.ungespeichert = false;
            navigateTo('verlegeorte', { openEditId: this.ortId || this.foto?.verlegeort_id });
        },
    }));
});
