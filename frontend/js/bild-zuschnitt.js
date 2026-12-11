/**
 * Bild zuschneiden (gemeinsam für Stolperstein- und Verlegeort-Fotos).
 *
 * Aufruf:  Alpine.store('bildZuschnitt').oeffnen({
 *              url, titel,
 *              speichern: async ({ x, y, breite, hoehe }) => { … }   // Anteile 0–1, wirft bei Fehler
 *          })
 *
 * Der Ausschnitt wird als Rechteck über dem Bild gezogen (verschieben, an Ecken/Kanten ziehen),
 * optional mit festem Seitenverhältnis. Gespeichert wird relativ zur angezeigten Ausrichtung;
 * das Backend wendet die EXIF-Orientierung genauso an wie der Browser.
 */
document.addEventListener('alpine:init', () => {
    const MIN = 0.02;   // kleinste Kantenlänge als Anteil

    const klemmen = (v, a, b) => Math.min(Math.max(v, a), b);

    Alpine.store('bildZuschnitt', {
        offen: false,
        url: null,
        titel: '',
        rahmen: { x: 0, y: 0, w: 1, h: 1 },
        verhaeltnis: null,       // Breite:Höhe in Pixeln, null = frei
        natur: { w: 0, h: 0 },   // Pixelmaße des Bildes (angezeigte Ausrichtung)
        laeuft: false,
        fehler: null,
        _speichern: null,
        _drag: null,

        verhaeltnisse: [
            { label: 'Frei', wert: null },
            { label: '1:1',  wert: 1 },
            { label: '4:3',  wert: 4 / 3 },
            { label: '3:4',  wert: 3 / 4 },
            { label: '3:2',  wert: 3 / 2 },
            { label: '16:9', wert: 16 / 9 },
        ],

        oeffnen({ url, titel = '', speichern }) {
            this.url = url;
            this.titel = titel;
            this.rahmen = { x: 0.05, y: 0.05, w: 0.9, h: 0.9 };
            this.verhaeltnis = null;
            this.natur = { w: 0, h: 0 };
            this.laeuft = false;
            this.fehler = null;
            this._speichern = speichern;
            this.offen = true;
        },

        schliessen() {
            if (this.laeuft) return;
            this._dragEnde();
            this.offen = false;
        },

        geladen(img) {
            this.natur = { w: img.naturalWidth, h: img.naturalHeight };
            if (this.verhaeltnis) this.verhaeltnisSetzen(this.verhaeltnis);
        },

        // Pixelmaße des aktuellen Ausschnitts (zur Anzeige)
        get pixel() {
            return { w: Math.round(this.rahmen.w * this.natur.w), h: Math.round(this.rahmen.h * this.natur.h) };
        },

        get ganzesBild() {
            const r = this.rahmen;
            return r.x <= 0.001 && r.y <= 0.001 && r.w >= 0.999 && r.h >= 0.999;
        },

        // Seitenverhältnis in Anteilen: w_anteil / h_anteil
        _rf() {
            return this.verhaeltnis && this.natur.w ? this.verhaeltnis * this.natur.h / this.natur.w : null;
        },

        verhaeltnisSetzen(wert) {
            this.verhaeltnis = wert;
            const rf = this._rf();
            if (!rf) return;
            const r = this.rahmen;
            const cx = r.x + r.w / 2, cy = r.y + r.h / 2;
            let w = r.w, h = w / rf;
            if (h > 1) { h = 1; w = h * rf; }
            if (w > 1) { w = 1; h = w / rf; }
            this.rahmen = { x: klemmen(cx - w / 2, 0, 1 - w), y: klemmen(cy - h / 2, 0, 1 - h), w, h };
        },

        ganz() {
            this.verhaeltnis = null;
            this.rahmen = { x: 0, y: 0, w: 1, h: 1 };
        },

        // ----- Ziehen ------------------------------------------------------
        // art: 'move' oder Griff aus n/s/e/w-Kombination ('nw', 'e', …)
        start(e, art, el) {
            if (e.button !== 0 || this.laeuft) return;
            const bild = el.closest('.bz-flaeche').getBoundingClientRect();
            this._drag = { art, sx: e.clientX, sy: e.clientY, bw: bild.width, bh: bild.height, r0: { ...this.rahmen } };
            this._bewegen = ev => this._dragBewegen(ev);
            this._ende = () => this._dragEnde();
            window.addEventListener('pointermove', this._bewegen);
            window.addEventListener('pointerup', this._ende);
            window.addEventListener('pointercancel', this._ende);
            e.preventDefault();
        },

        _dragEnde() {
            if (!this._drag) return;
            window.removeEventListener('pointermove', this._bewegen);
            window.removeEventListener('pointerup', this._ende);
            window.removeEventListener('pointercancel', this._ende);
            this._drag = null;
        },

        _dragBewegen(e) {
            const d = this._drag;
            if (!d) return;
            const dx = (e.clientX - d.sx) / d.bw, dy = (e.clientY - d.sy) / d.bh;
            const r0 = d.r0;
            if (d.art === 'move') {
                this.rahmen = { ...r0, x: klemmen(r0.x + dx, 0, 1 - r0.w), y: klemmen(r0.y + dy, 0, 1 - r0.h) };
                return;
            }
            let l = r0.x, t = r0.y, r = r0.x + r0.w, b = r0.y + r0.h;
            if (d.art.includes('w')) l = klemmen(l + dx, 0, r - MIN);
            if (d.art.includes('e')) r = klemmen(r + dx, l + MIN, 1);
            if (d.art.includes('n')) t = klemmen(t + dy, 0, b - MIN);
            if (d.art.includes('s')) b = klemmen(b + dy, t + MIN, 1);

            const rf = this._rf();
            if (rf && d.art.length === 2) {
                // Festes Verhältnis (nur Eckgriffe): Höhe folgt der Breite, die feste Ecke bleibt stehen
                let w = r - l, h = w / rf;
                const maxH = d.art.includes('n') ? b : 1 - t;
                if (h > maxH) { h = maxH; w = h * rf; }
                if (d.art.includes('w')) l = r - w; else r = l + w;
                if (d.art.includes('n')) t = b - h; else b = t + h;
            }
            this.rahmen = { x: l, y: t, w: r - l, h: b - t };
        },

        // ----- Speichern ---------------------------------------------------
        async zuschneiden() {
            if (!this._speichern || this.ganzesBild) return;
            this.laeuft = true;
            this.fehler = null;
            const r = this.rahmen;
            try {
                await this._speichern({
                    x: +r.x.toFixed(5), y: +r.y.toFixed(5),
                    breite: +r.w.toFixed(5), hoehe: +r.h.toFixed(5),
                });
                this.laeuft = false;
                this.schliessen();
            } catch (e) {
                this.fehler = e.message || 'Zuschneiden fehlgeschlagen.';
                this.laeuft = false;
            }
        },
    });
});
