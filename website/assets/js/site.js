/**
 * Interaktive Teile der öffentlichen Website (Alpine.js).
 * Die Seiten funktionieren auch ohne JavaScript; hier kommen nur Komfortfunktionen dazu.
 */
// ----- Aufklappbares Hauptmenü (schmale Fenster) ------------------------------
// Geht ohne JavaScript (details/summary); hier nur: mit Escape oder Klick daneben schließen.
document.addEventListener('keydown', (ev) => {
    if (ev.key !== 'Escape') return;
    const menue = document.querySelector('.menue-aufklapp[open]');
    if (menue) { menue.open = false; menue.querySelector('summary')?.focus(); }
});
document.addEventListener('click', (ev) => {
    const menue = document.querySelector('.menue-aufklapp[open]');
    if (menue && !menue.contains(ev.target)) menue.open = false;
});

document.addEventListener('alpine:init', () => {

    // ----- Live-Vorschläge im Suchfeld (Combobox) ------------------------------
    Alpine.data('vorschlaege', () => ({
        q: '',
        liste: [],
        offen: false,
        aktiv: -1,
        _abbruch: null,

        async laden() {
            const q = this.q.trim();
            if (q.length < 3) { this.schliessen(); return; }
            this._abbruch?.abort();
            this._abbruch = new AbortController();
            try {
                const res = await fetch('/daten/vorschlaege?q=' + encodeURIComponent(q), { signal: this._abbruch.signal });
                if (!res.ok) { this.schliessen(); return; }
                this.liste = await res.json();
                this.aktiv = -1;
                this.offen = this.liste.length > 0;
            } catch (e) {
                if (e.name !== 'AbortError') this.schliessen();
            }
        },

        weiter(schritt) {
            if (!this.offen) return;
            // -1 = Eingabefeld, 0 … n-1 = Vorschläge; am Ende wieder zum Feld
            const n = this.liste.length;
            let i = this.aktiv + schritt;
            if (i < -1) i = n - 1;
            if (i >= n) i = -1;
            this.aktiv = i;
        },

        waehlen(ereignis) {
            if (this.offen && this.aktiv >= 0 && this.liste[this.aktiv]) {
                ereignis.preventDefault();
                window.location.href = this.liste[this.aktiv].url;
            }
        },

        schliessen() {
            this.offen = false;
            this.aktiv = -1;
        },
    }));

    // ----- Karte (Leaflet) -----------------------------------------------------
    // optionen: { orte: [{lat, lon, titel, n, url}], quelle: '/daten/karte.json', cluster: bool, zoom: number }
    Alpine.data('karte', (optionen = {}) => ({
        async start() {
            if (typeof L === 'undefined') {
                this.$el.classList.add('karte-fehlt');
                this.$el.textContent = 'Die Karte konnte nicht geladen werden.';
                return;
            }
            let orte = optionen.orte || [];
            if (optionen.quelle) {
                try {
                    const res = await fetch(optionen.quelle);
                    orte = await res.json();
                } catch (e) {
                    this.$el.textContent = 'Die Kartendaten konnten nicht geladen werden.';
                    return;
                }
            }
            const karte = L.map(this.$el, { scrollWheelZoom: false });
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>-Mitwirkende',
                maxZoom: 19,
            }).addTo(karte);
            // Mausrad-Zoom erst nach Klick in die Karte (sonst bleibt man beim Scrollen hängen)
            karte.on('click', () => karte.scrollWheelZoom.enable());

            // Touch: Ein Finger scrollt die Seite; die Karte lässt sich erst nach Antippen verschieben
            // (Zoomen mit zwei Fingern geht immer). Tippen außerhalb sperrt sie wieder.
            if (window.matchMedia('(pointer: coarse)').matches) {
                const el = this.$el;
                karte.dragging.disable();
                const hinweis = document.createElement('div');
                hinweis.className = 'karte-hinweis';
                hinweis.textContent = 'Zum Verschieben antippen';
                el.appendChild(hinweis);
                karte.on('click', () => {
                    if (karte.dragging.enabled()) return;
                    karte.dragging.enable();
                    el.classList.add('karte-aktiv');
                });
                document.addEventListener('touchstart', (ev) => {
                    if (el.contains(ev.target) || !karte.dragging.enabled()) return;
                    karte.dragging.disable();
                    el.classList.remove('karte-aktiv');
                }, { passive: true });
            }
            // Popups an schmale Karten anpassen
            const popupBreite = Math.max(180, Math.min(280, this.$el.clientWidth - 70));

            const gruppe = optionen.cluster && L.markerClusterGroup
                ? L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 40 })
                : L.featureGroup();

            const symbol = L.divIcon({ className: 'kartenpunkt', html: '<span></span>', iconSize: [18, 18], iconAnchor: [9, 9] });
            orte.forEach(o => {
                if (!o.lat || !o.lon) return;
                const m = L.marker([o.lat, o.lon], { icon: symbol, title: o.titel, alt: o.titel });
                const div = document.createElement('div');
                div.className = 'karten-popup';
                const titel = document.createElement(o.url ? 'a' : 'strong');
                if (o.url) titel.href = o.url;
                titel.textContent = o.titel;
                div.appendChild(titel);
                const info = document.createElement('span');
                // n zählt nur echte Steine, s die Stolperschwellen; ein Ort nur mit Gedenkeinträgen (Zustand „kein Stein“) hat n = s = 0
                const teile = [];
                if (o.n > 0) teile.push(o.n + (o.n === 1 ? ' Stein' : ' Steine'));
                if (o.s > 0) teile.push(o.s + (o.s === 1 ? ' Stolperschwelle' : ' Stolperschwellen'));
                info.textContent = (o.teil ? o.teil + ' · ' : '') + (teile.length ? teile.join(', ') : 'Gedenkeintrag ohne Stein');
                div.appendChild(info);
                if (o.namen) {
                    const namen = document.createElement('small');
                    namen.textContent = o.namen.length > 140 ? o.namen.slice(0, 140) + ' …' : o.namen;
                    div.appendChild(namen);
                }
                m.bindPopup(div, { maxWidth: popupBreite, autoPanPadding: [16, 16] });
                gruppe.addLayer(m);
            });
            karte.addLayer(gruppe);

            if (orte.length === 1) {
                karte.setView([orte[0].lat, orte[0].lon], optionen.zoom || 17);
            } else if (orte.length > 1) {
                karte.fitBounds(gruppe.getBounds(), { padding: [24, 24], maxZoom: 17 });
            } else {
                karte.setView([52.1205, 11.6276], 13);
            }
        },
    }));

    // ----- In meiner Nähe ------------------------------------------------------
    Alpine.data('naehe', () => ({
        laedt: false,
        fehler: '',
        orte: [],

        suchen() {
            if (!navigator.geolocation) {
                this.fehler = 'Ihr Browser kann den Standort nicht ermitteln.';
                return;
            }
            this.laedt = true;
            this.fehler = '';
            navigator.geolocation.getCurrentPosition(async pos => {
                try {
                    const { latitude, longitude } = pos.coords;
                    // POST, damit der Standort nicht in der URL (und damit in Server-Protokollen) steht
                    const res = await fetch('/daten/naehe', {
                        method: 'POST',
                        body: new URLSearchParams({ lat: latitude.toFixed(4), lon: longitude.toFixed(4) }),
                    });
                    if (!res.ok) throw new Error();
                    this.orte = await res.json();
                    if (!this.orte.length) this.fehler = 'In Ihrer Nähe (20 km) liegen keine Stolpersteine.';
                } catch (e) {
                    this.fehler = 'Die Orte in der Nähe konnten nicht geladen werden.';
                } finally {
                    this.laedt = false;
                }
            }, () => {
                this.laedt = false;
                this.fehler = 'Der Standort wurde nicht freigegeben.';
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 });
        },
    }));
});
