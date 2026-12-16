/**
 * Lageplan der Stolpersteine eines Verlegeorts – maßstäblicher SVG-Editor.
 *
 * Intern wird in Metern gerechnet: x nach Osten, y nach Norden, Ursprung ist die
 * Koordinate des Verlegeorts. Auf Zentimeterebene ist die einfache Umrechnung
 * (Meter je Grad, Längengrad mit cos(Breite)) genau genug.
 *
 * Drehung = Richtung (Grad im Uhrzeigersinn ab Norden), in die Rasterzeile 1
 * („oben“) zeigt. Die Steine werden als 9,6-cm-Quadrate gezeichnet, Stolperschwellen
 * (schwelle: true) als Rechteck über `breite` Rasterzellen (Standard 8 ≈ 94 cm) in Steinhöhe.
 *
 * Bedienung:
 *  - Stein ziehen            → einzelnen Stein verschieben
 *  - Gruppenrahmen ziehen    → alle Steine verschieben
 *  - Drehgriff (Kreis) ziehen → alle Steine um ihren Schwerpunkt drehen
 *  - Hintergrund ziehen      → Ansicht verschieben, Mausrad → zoomen
 */
const Lageplan = (() => {
    const M_PRO_GRAD = 111320;
    const STEIN      = 0.096;   // Kantenlänge eines Stolpersteins in m
    const RASTER     = 0.12;    // Rastermaß (Stein + Fuge) in m
    const SCHWELLE_BREITE = 8;  // Standardbreite einer Schwelle in Rasterzellen (≈ 94 cm)

    /** Breite in Rasterzellen: Stein 1, Schwelle `breite` (Standard 8) */
    function zellen(s) {
        if (!s.schwelle) return 1;
        const b = parseInt(s.breite, 10);
        return b >= 1 ? b : SCHWELLE_BREITE;
    }

    /** Halbe Breite/Höhe in m (ungedreht): n Zellen = n Steine samt Fugen dazwischen */
    function halbmass(s) {
        const n = zellen(s);
        return { x: ((n - 1) * RASTER + STEIN) / 2, y: STEIN / 2 };
    }
    const NS         = 'http://www.w3.org/2000/svg';

    // ----- Geometrie ---------------------------------------------------------

    function zuLokal(lat, lon, lat0, lon0) {
        return {
            x: (lon - lon0) * M_PRO_GRAD * Math.cos(lat0 * Math.PI / 180),
            y: (lat - lat0) * M_PRO_GRAD,
        };
    }

    function zuWgs(x, y, lat0, lon0) {
        return {
            lat: lat0 + y / M_PRO_GRAD,
            lon: lon0 + x / (M_PRO_GRAD * Math.cos(lat0 * Math.PI / 180)),
        };
    }

    // Im Uhrzeigersinn (Kompassrichtung) um den Ursprung drehen
    function drehe(x, y, grad) {
        const r = grad * Math.PI / 180, c = Math.cos(r), s = Math.sin(r);
        return { x: x * c + y * s, y: -x * s + y * c };
    }

    function normGrad(g) {
        g = ((g % 360) + 360) % 360;
        return Math.round(g * 100) / 100 % 360;
    }

    function schwerpunkt(steine) {
        if (steine.length === 0) return { x: 0, y: 0 };
        const sx = steine.reduce((a, s) => a + s.x, 0);
        const sy = steine.reduce((a, s) => a + s.y, 0);
        return { x: sx / steine.length, y: sy / steine.length };
    }

    /**
     * Rasterposition (ungedreht, Mitte des Rasters = 0/0) für jeden Stein.
     * Steine ohne (oder mit doppelter) Rasterzelle füllen freie Zellen zeilenweise,
     * danach weitere Zeilen unterhalb. Ohne jedes Raster: eine Reihe.
     */
    function rasterPositionen(steine, gridN, gridM) {
        const maxX = Math.max(0, ...steine.map(s => (s.pos_x ? s.pos_x + zellen(s) - 1 : 0)));
        const maxY = Math.max(0, ...steine.map(s => s.pos_y || 0));
        let n = Math.max(gridN || 0, maxX);
        let m = Math.max(gridM || 0, maxY);
        if (n === 0 || m === 0) { n = Math.max(steine.reduce((a, s) => a + zellen(s), 0), 1); m = 1; }

        const belegt = new Set();
        const frei   = (c, r, b) => { for (let i = 0; i < b; i++) if (belegt.has((c + i) + '/' + r)) return false; return true; };
        const setzen = (c, r, b) => { for (let i = 0; i < b; i++) belegt.add((c + i) + '/' + r); };
        const zelle  = new Map();
        const ohne   = [];
        for (const s of steine) {
            const b = zellen(s);
            if (s.pos_x && s.pos_y && frei(s.pos_x, s.pos_y, b)) {
                setzen(s.pos_x, s.pos_y, b);
                zelle.set(s.id, { c: s.pos_x, r: s.pos_y, b });
            } else {
                ohne.push(s);
            }
        }
        // Ohne (freie) Zelle: zeilenweise die erste Lücke, die breit genug ist
        let c = 1, r = 1;
        for (const s of ohne) {
            const b = zellen(s);
            while (!frei(c, r, b) || (c + b - 1 > n && c > 1)) {
                c++;
                if (c + b - 1 > n && c > 1) { c = 1; r++; }
            }
            setzen(c, r, b);
            zelle.set(s.id, { c, r, b });
        }

        const pos = new Map();
        for (const [id, z] of zelle) {
            const mitte = z.c + (z.b - 1) / 2;
            pos.set(id, { x: (mitte - (n + 1) / 2) * RASTER, y: -(z.r - (m + 1) / 2) * RASTER });
        }
        return pos;
    }

    // ----- Editor ------------------------------------------------------------

    class Editor {
        /**
         * @param {SVGSVGElement} svg
         * @param {object} opt  { lat0, lon0, gridN, gridM, drehung,
         *                        steine: [{ id, nr, name, pos_x, pos_y, lat, lon, schwelle?, breite? }] }
         * @param {function} onChange  wird nach jeder Änderung durch den Nutzer aufgerufen
         */
        constructor(svg, opt, onChange) {
            this.svg      = svg;
            this.lat0     = opt.lat0;
            this.lon0     = opt.lon0;
            this.gridN    = opt.gridN;
            this.gridM    = opt.gridM;
            this.drehung  = normGrad(opt.drehung || 0);
            this.onChange = onChange || (() => {});
            this.steine   = opt.steine.map(s => ({ ...s, x: 0, y: 0, neu: !(s.lat && s.lon) }));
            this.ansicht  = { cx: 0, cy: 0, w: 1.5 };
            this.drag     = null;

            this._startaufstellung();
            this.einpassen();

            this._down = e => this._pointerDown(e);
            this._move = e => this._pointerMove(e);
            this._up   = e => this._pointerUp(e);
            this._rad  = e => this._wheel(e);
            this._resize = () => this.render();
            svg.addEventListener('pointerdown', this._down);
            svg.addEventListener('pointermove', this._move);
            svg.addEventListener('pointerup', this._up);
            svg.addEventListener('pointercancel', this._up);
            svg.addEventListener('wheel', this._rad, { passive: false });
            window.addEventListener('resize', this._resize);
            this.render();
        }

        destroy() {
            this.svg.removeEventListener('pointerdown', this._down);
            this.svg.removeEventListener('pointermove', this._move);
            this.svg.removeEventListener('pointerup', this._up);
            this.svg.removeEventListener('pointercancel', this._up);
            this.svg.removeEventListener('wheel', this._rad);
            window.removeEventListener('resize', this._resize);
            this.svg.replaceChildren();
        }

        // Gespeicherte Koordinaten übernehmen, fehlende Steine aus dem Raster ergänzen
        _startaufstellung() {
            const raster = rasterPositionen(this.steine, this.gridN, this.gridM);
            const platziert = this.steine.filter(s => !s.neu);
            for (const s of platziert) {
                Object.assign(s, zuLokal(+s.lat, +s.lon, this.lat0, this.lon0));
            }
            if (platziert.length === this.steine.length) return;

            // Verschiebung so wählen, dass das Raster zu den schon platzierten Steinen passt
            let t = { x: 0, y: 0 };
            const mitZelle = platziert.filter(s => s.pos_x && s.pos_y);
            if (mitZelle.length > 0) {
                for (const s of mitZelle) {
                    const r = raster.get(s.id), d = drehe(r.x, r.y, this.drehung);
                    t.x += (s.x - d.x) / mitZelle.length;
                    t.y += (s.y - d.y) / mitZelle.length;
                }
            } else if (platziert.length > 0) {
                t = schwerpunkt(platziert);
            }
            for (const s of this.steine.filter(s => s.neu)) {
                const r = raster.get(s.id), d = drehe(r.x, r.y, this.drehung);
                s.x = t.x + d.x;
                s.y = t.y + d.y;
            }
        }

        /** Alle Steine neu nach Rasterzelle anordnen (Drehung und Lage der Gruppe bleiben). */
        ausRaster(gridN, gridM) {
            if (gridN !== undefined) { this.gridN = gridN; this.gridM = gridM; }
            const raster = rasterPositionen(this.steine, this.gridN, this.gridM);
            const z = schwerpunkt(this.steine);
            for (const s of this.steine) {
                const r = raster.get(s.id), d = drehe(r.x, r.y, this.drehung);
                s.x = d.x; s.y = d.y;
            }
            const z2 = schwerpunkt(this.steine);
            for (const s of this.steine) { s.x += z.x - z2.x; s.y += z.y - z2.y; }
            this.render();
            this.onChange();
        }

        /** Gruppe auf den Verlegeort (Ursprung) zentrieren. */
        zentrieren() {
            const z = schwerpunkt(this.steine);
            for (const s of this.steine) { s.x -= z.x; s.y -= z.y; }
            this.einpassen();
            this.onChange();
        }

        /** Ganze Gruppe um ihren Schwerpunkt auf den Winkel `grad` drehen. */
        setDrehung(grad) {
            grad = normGrad(+grad || 0);
            const delta = grad - this.drehung;
            if (delta === 0) return;
            const z = schwerpunkt(this.steine);
            for (const s of this.steine) {
                const d = drehe(s.x - z.x, s.y - z.y, delta);
                s.x = z.x + d.x; s.y = z.y + d.y;
            }
            this.drehung = grad;
            this.render();
            this.onChange();
        }

        /** Ansicht so wählen, dass Verlegeort und alle Steine sichtbar sind. */
        einpassen() {
            const xs = [0, ...this.steine.map(s => s.x)];
            const ys = [0, ...this.steine.map(s => s.y)];
            const minX = Math.min(...xs), maxX = Math.max(...xs);
            const minY = Math.min(...ys), maxY = Math.max(...ys);
            const { w, h } = this._seitenverhaeltnis();
            const breite = Math.max(maxX - minX, (maxY - minY) * w / h) + 0.4;
            this.ansicht = { cx: (minX + maxX) / 2, cy: (minY + maxY) / 2, w: Math.max(breite, 0.6) };
            this.render();
        }

        zoom(faktor) {
            this.ansicht.w = Math.min(Math.max(this.ansicht.w / faktor, 0.25), 200);
            this.render();
        }

        /** Koordinaten aller Steine für das Speichern. */
        ergebnis() {
            return this.steine.map(s => {
                const k = zuWgs(s.x, s.y, this.lat0, this.lon0);
                return { id: s.id, lat: +k.lat.toFixed(8), lon: +k.lon.toFixed(8) };
            });
        }

        // ----- Koordinaten Bildschirm ↔ Plan ---------------------------------

        _seitenverhaeltnis() {
            const r = this.svg.getBoundingClientRect();
            return { w: r.width || 400, h: r.height || 300 };
        }

        _viewBox() {
            const { w, h } = this._seitenverhaeltnis();
            const vw = this.ansicht.w * 100;              // cm
            const vh = vw * h / w;
            return { x: this.ansicht.cx * 100 - vw / 2, y: -this.ansicht.cy * 100 - vh / 2, w: vw, h: vh };
        }

        _punkt(e) {
            const p = this.svg.createSVGPoint();
            p.x = e.clientX; p.y = e.clientY;
            const q = p.matrixTransform(this.svg.getScreenCTM().inverse());
            return { x: q.x / 100, y: -q.y / 100 };
        }

        // ----- Bedienung -----------------------------------------------------

        _pointerDown(e) {
            if (e.button !== 0) return;
            const p    = this._punkt(e);
            const ziel = e.target.closest('[data-rolle]');
            const rolle = ziel?.dataset.rolle || 'ansicht';
            if (rolle === 'stein') {
                const s = this.steine.find(x => String(x.id) === ziel.dataset.id);
                this.drag = { rolle, stein: s, dx: s.x - p.x, dy: s.y - p.y };
            } else if (rolle === 'gruppe') {
                this.drag = { rolle, x: p.x, y: p.y };
            } else if (rolle === 'dreh') {
                this.drag = { rolle };
            } else {
                this.drag = { rolle: 'ansicht', x: e.clientX, y: e.clientY, cx: this.ansicht.cx, cy: this.ansicht.cy };
            }
            this.svg.setPointerCapture(e.pointerId);
            e.preventDefault();
        }

        _pointerMove(e) {
            const d = this.drag;
            if (!d) return;
            if (d.rolle === 'ansicht') {
                const m = this.ansicht.w / this._seitenverhaeltnis().w;   // m pro Pixel
                this.ansicht.cx = d.cx - (e.clientX - d.x) * m;
                this.ansicht.cy = d.cy + (e.clientY - d.y) * m;
                this.render();
                return;
            }
            const p = this._punkt(e);
            if (d.rolle === 'stein') {
                d.stein.x = p.x + d.dx;
                d.stein.y = p.y + d.dy;
            } else if (d.rolle === 'gruppe') {
                for (const s of this.steine) { s.x += p.x - d.x; s.y += p.y - d.y; }
                d.x = p.x; d.y = p.y;
            } else if (d.rolle === 'dreh') {
                const z = schwerpunkt(this.steine);
                let g = Math.atan2(p.x - z.x, p.y - z.y) * 180 / Math.PI;
                if (!e.shiftKey) g = Math.round(g);           // ganze Grad, Shift = fein
                this.setDrehung(g);
                return;                                       // setDrehung meldet selbst
            }
            this.render();
            this.onChange();
        }

        _pointerUp(e) {
            if (!this.drag) return;
            this.drag = null;
            if (this.svg.hasPointerCapture(e.pointerId)) this.svg.releasePointerCapture(e.pointerId);
        }

        _wheel(e) {
            e.preventDefault();
            this.zoom(e.deltaY < 0 ? 1.15 : 1 / 1.15);
        }

        // ----- Zeichnen ------------------------------------------------------

        _el(name, attrs, eltern) {
            const el = document.createElementNS(NS, name);
            for (const [k, v] of Object.entries(attrs || {})) el.setAttribute(k, v);
            if (eltern) eltern.appendChild(el);
            return el;
        }

        render() {
            const svg = this.svg;
            const vb  = this._viewBox();
            svg.setAttribute('viewBox', `${vb.x} ${vb.y} ${vb.w} ${vb.h}`);
            svg.replaceChildren();
            const px = vb.w / this._seitenverhaeltnis().w;   // cm pro Bildschirmpixel

            // Hilfsgitter: 10 cm, jeder Meter kräftiger (bei kleinem Zoom nur Meter)
            const schritt = vb.w > 800 ? 100 : 10;
            const gitter = this._el('g', { class: 'lp-gitter' }, svg);
            for (let x = Math.floor(vb.x / schritt) * schritt; x <= vb.x + vb.w; x += schritt) {
                this._el('line', { x1: x, y1: vb.y, x2: x, y2: vb.y + vb.h, class: Math.round(x) % 100 === 0 ? 'lp-meter' : '', 'stroke-width': px }, gitter);
            }
            for (let y = Math.floor(vb.y / schritt) * schritt; y <= vb.y + vb.h; y += schritt) {
                this._el('line', { x1: vb.x, y1: y, x2: vb.x + vb.w, y2: y, class: Math.round(y) % 100 === 0 ? 'lp-meter' : '', 'stroke-width': px }, gitter);
            }

            // Verlegeort-Koordinate
            const k = 6 * px;
            const kreuz = this._el('g', { class: 'lp-ursprung' }, svg);
            this._el('line', { x1: -k * 2, y1: 0, x2: k * 2, y2: 0, 'stroke-width': 2 * px }, kreuz);
            this._el('line', { x1: 0, y1: -k * 2, x2: 0, y2: k * 2, 'stroke-width': 2 * px }, kreuz);
            this._el('title', {}, kreuz).textContent = 'Koordinate des Verlegeorts';

            // Gruppenrahmen (im gedrehten Rastersystem) mit Drehgriff
            if (this.steine.length > 0) {
                const z = schwerpunkt(this.steine);
                const lokal = this.steine.map(s => drehe(s.x - z.x, s.y - z.y, -this.drehung));
                const m = this.steine.map(halbmass), rand = 0.03;
                const x0 = Math.min(...lokal.map((p, i) => p.x - m[i].x)) - rand, x1 = Math.max(...lokal.map((p, i) => p.x + m[i].x)) + rand;
                const y0 = Math.min(...lokal.map((p, i) => p.y - m[i].y)) - rand, y1 = Math.max(...lokal.map((p, i) => p.y + m[i].y)) + rand;
                const g = this._el('g', { transform: `translate(${z.x * 100} ${-z.y * 100}) rotate(${this.drehung})` }, svg);
                const rahmen = this._el('rect', {
                    x: x0 * 100, y: -y1 * 100, width: (x1 - x0) * 100, height: (y1 - y0) * 100,
                    class: 'lp-gruppe', 'data-rolle': 'gruppe', 'stroke-width': 1.5 * px,
                    'stroke-dasharray': `${6 * px} ${4 * px}`,
                }, g);
                this._el('title', {}, rahmen).textContent = 'Ziehen: alle Steine verschieben';
                const griffY = -y1 * 100 - 28 * px, griffX = (x0 + x1) / 2 * 100;
                this._el('line', { x1: griffX, y1: -y1 * 100, x2: griffX, y2: griffY, class: 'lp-griff-linie', 'stroke-width': 1.5 * px }, g);
                const griff = this._el('circle', { cx: griffX, cy: griffY, r: 8 * px, class: 'lp-griff', 'data-rolle': 'dreh', 'stroke-width': 1.5 * px }, g);
                this._el('title', {}, griff).textContent = 'Ziehen: Steine drehen (Shift = feiner). Zeigt die Richtung „oben“ im Raster.';
            }

            // Steine
            for (const s of this.steine) {
                const g = this._el('g', {
                    transform: `translate(${s.x * 100} ${-s.y * 100}) rotate(${this.drehung})`,
                    class: 'lp-stein' + (s.neu ? ' lp-neu' : '') + (s.schwelle ? ' lp-schwelle' : ''), 'data-rolle': 'stein', 'data-id': s.id,
                }, svg);
                const hm = halbmass(s), hx = hm.x * 100, hy = hm.y * 100;
                this._el('rect', { x: -hx, y: -hy, width: 2 * hx, height: 2 * hy, rx: 0.4, 'stroke-width': px }, g);
                this._el('line', { x1: -hx, y1: -hy, x2: hx, y2: -hy, class: 'lp-oben', 'stroke-width': 3 * px }, g);
                const t = this._el('text', { x: 0, y: 0, transform: `rotate(${-this.drehung})`, 'font-size': Math.max(4, 12 * px), 'dominant-baseline': 'central', 'text-anchor': 'middle' }, g);
                t.textContent = s.nr;
                this._el('title', {}, g).textContent = s.nr + ': ' + s.name + (s.neu ? ' (noch ohne Koordinate)' : '');
            }

            // Nordpfeil oben rechts, Maßstab unten links (feste Bildschirmgröße)
            const nx = vb.x + vb.w - 22 * px, ny = vb.y + 14 * px;
            const nord = this._el('g', { class: 'lp-nord' }, svg);
            this._el('path', { d: `M ${nx} ${ny} l ${7 * px} ${22 * px} l ${-7 * px} ${-6 * px} l ${-7 * px} ${6 * px} z` }, nord);
            const n = this._el('text', { x: nx, y: ny + 36 * px, 'font-size': 12 * px, 'text-anchor': 'middle' }, nord);
            n.textContent = 'N';

            const ziel = vb.w / 5;                                       // etwa 1/5 der Breite
            const stufen = [5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000];
            const laenge = stufen.reduce((a, b) => (b <= ziel ? b : a), stufen[0]);
            const mx = vb.x + 12 * px, my = vb.y + vb.h - 12 * px;
            const mass = this._el('g', { class: 'lp-mass' }, svg);
            this._el('path', { d: `M ${mx} ${my - 5 * px} V ${my} H ${mx + laenge} V ${my - 5 * px}`, 'stroke-width': 2 * px, fill: 'none' }, mass);
            const mt = this._el('text', { x: mx + laenge / 2, y: my - 8 * px, 'font-size': 11 * px, 'text-anchor': 'middle' }, mass);
            mt.textContent = laenge >= 100 ? (laenge / 100) + ' m' : laenge + ' cm';
        }
    }

    return { Editor, zuLokal, zuWgs, rasterPositionen, halbmass, zellen, STEIN, RASTER, SCHWELLE_BREITE };
})();
