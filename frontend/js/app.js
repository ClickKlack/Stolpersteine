/**
 * Alpine.js Stores & Haupt-App-Komponente
 *
 * Reihenfolge:
 *   1. Stores werden per Alpine.store() registriert
 *   2. Haupt-Komponente 'app' bindet sich an <body x-data="app">
 */

// ---------------------------------------------------------------------------
// Auth-Store – eingeloggter Benutzer
// ---------------------------------------------------------------------------
document.addEventListener('alpine:init', () => {
    // -----------------------------------------------------------------------
    // navFilter-Store – seitenübergreifende Navigation mit Filter/Edit-Zielen
    // -----------------------------------------------------------------------
    Alpine.store('navFilter', {
        page:       null,
        filter:     {},
        openEditId: null,

        consume() {
            const r = { filter: this.filter, openEditId: this.openEditId };
            this.page       = null;
            this.filter     = {};
            this.openEditId = null;
            return r;
        },
    });

    // -----------------------------------------------------------------------
    // Filterspeicher – Listenfilter überstehen Reload und Vor/Zurück
    // (sessionStorage: gilt je Browser-Tab, ein neuer Tab startet ungefiltert)
    // -----------------------------------------------------------------------
    window.filterSpeicher = {
        laden(seite, standard) {
            try {
                const gespeichert = JSON.parse(sessionStorage.getItem('filter:' + seite) || 'null');
                if (gespeichert && typeof gespeichert === 'object') {
                    // Nur bekannte Felder übernehmen – alte/fremde Schlüssel ignorieren
                    const f = { ...standard };
                    for (const k of Object.keys(standard)) {
                        if (k in gespeichert) f[k] = gespeichert[k];
                    }
                    return f;
                }
            } catch { /* defekter Eintrag → Standard */ }
            return { ...standard };
        },
        speichern(seite, filter) {
            try { sessionStorage.setItem('filter:' + seite, JSON.stringify(filter)); } catch { /* voll/gesperrt */ }
        },
        aktiv(filter, standard) {
            return Object.keys(standard).some(k => (filter[k] ?? '') !== (standard[k] ?? '') && filter[k] !== null && filter[k] !== '');
        },
    };

    Alpine.store('auth', {
        user: null,       // { benutzername, rolle } | null
        ready: false,     // true sobald /auth/me geprüft wurde

        async check() {
            try {
                this.user = await api.get('/auth/me');
            } catch {
                this.user = null;
            } finally {
                this.ready = true;
            }
            this.taeglich();
        },

        // Täglicher Speicherlauf ohne Cron (Messpunkt, ggf. Vollbilder löschen): bei Admins im Hintergrund
        // anstoßen, je Browser höchstens einmal am Tag; der Server drosselt zusätzlich selbst.
        taeglich() {
            if (!this.isAdmin) return;
            const heute = new Date().toISOString().slice(0, 10);
            try {
                if (localStorage.getItem('speicher-taeglich') === heute) return;
                localStorage.setItem('speicher-taeglich', heute);
            } catch { /* ohne Speicher: Server drosselt */ }
            api.post('/speicher/taeglich', {}).catch(() => { /* still: nächster Tag bzw. anderer Admin */ });
        },

        get isAdmin() {
            return this.user?.rolle === 'admin';
        },

        async logout() {
            try {
                await api.post('/auth/logout');
            } finally {
                this.user = null;
                Alpine.store('router').go('login');
            }
        },
    });

    // -----------------------------------------------------------------------
    // Notification-Store – kurze Toast-Meldungen
    // -----------------------------------------------------------------------
    Alpine.store('notify', {
        message: null,
        type: 'info',     // 'info' | 'success' | 'error'
        _timer: null,

        show(message, type = 'info') {
            clearTimeout(this._timer);
            this.message = message;
            this.type    = type;
            this._timer  = setTimeout(() => { this.message = null; }, 4500);
        },

        success(message) { this.show(message, 'success'); },
        error(message)   { this.show(message, 'error'); },
        dismiss()        { clearTimeout(this._timer); this.message = null; },
    });

    // -----------------------------------------------------------------------
    // Router-Store – Hash-basiertes Routing
    // -----------------------------------------------------------------------
    // Erkennt, wenn auf dem Server eine neuere Version liegt als die geladene Seite
    // (lange offene Tabs würden sonst mit altem JavaScript weiterarbeiten).
    Alpine.store('version', {
        geladen: document.querySelector('meta[name="app-version"]')?.content || 'dev',
        neu: false,

        init() {
            if (this.geladen === 'dev') return;   // lokal: keine Prüfung
            setInterval(() => this.pruefen(), 5 * 60 * 1000);
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') this.pruefen();
            });
        },

        async pruefen() {
            if (this.neu) return;
            try {
                const r = await fetch('version.json', { cache: 'no-store' });
                if (!r.ok) return;
                const { version } = await r.json();
                if (version && version !== this.geladen) this.neu = true;
            } catch (_) { /* offline o. Ä.: beim nächsten Mal wieder */ }
        },

        neuLaden() { location.reload(); },
    });

    Alpine.store('router', {
        current: 'dashboard',
        sub: null,
        pfad: [],   // alle Teile nach der Seite, z. B. #erfassung/ort/218/163 → ['ort', '218', '163']

        // Alle bekannten Seiten
        pages: ['dashboard', 'personen', 'stolpersteine', 'verlegeorte', 'erfassung', 'dokumente', 'import', 'export', 'adressen', 'benutzerverwaltung', 'speicher', 'protokoll', 'profil', 'website'],

        init() {
            this._sync();
            window.addEventListener('hashchange', () => this._sync());
        },

        _sync() {
            const raw  = location.hash.replace(/^#\/?/, '') || 'dashboard';
            const [page, ...rest] = raw.split('/');
            this.current = this.pages.includes(page) ? page : 'dashboard';
            this.sub     = rest[0] || null;
            this.pfad    = rest;
        },

        go(page) {
            location.hash = page;
        },

        is(page) {
            return this.current === page;
        },
    });

    // -----------------------------------------------------------------------
    // Config-Store – Systemkonfiguration (stadt_name etc.)
    // -----------------------------------------------------------------------
    Alpine.store('config', {
        stadt_name: null,
        wikidata_city_id: null,

        async load() {
            try {
                const data = await api.get('/konfiguration');
                this.stadt_name      = data.stadt_name      ?? null;
                this.wikidata_city_id = data.wikidata_city_id ?? null;
            } catch {
                // Konfiguration optional
            }
        },
    });

    // -----------------------------------------------------------------------
    // Haupt-App-Komponente
    // -----------------------------------------------------------------------
    // Globale Hilfsfunktion – von überall in Templates aufrufbar (kein $root nötig)
    window.navigateTo = function(page, opts = {}) {
        const nf    = Alpine.store('navFilter');
        nf.page       = page;
        nf.filter     = opts.filter     || {};
        nf.openEditId = opts.openEditId || null;
        Alpine.store('router').go(page);
    };

    Alpine.data('app', () => ({
        get auth()   { return Alpine.store('auth'); },
        get router() { return Alpine.store('router'); },
        get notify() { return Alpine.store('notify'); },
        get config() { return Alpine.store('config'); },

        async init() {
            // Passwort-Reset-Links vor Router-Initialisierung erkennen,
            // damit der Hash nicht überschrieben wird bevor loginPage ihn liest
            const isResetLink = /^#passwort-reset\?token=/i.test(location.hash);

            // Zentraler Handler für abgelaufene Sessions:
            // Jeder API-Aufruf mit 401 (außer Login/Passwort) löst diesen aus.
            window.addEventListener('auth:session-expired', () => {
                Alpine.store('auth').user = null;
                Alpine.store('router').go('login');
            });

            Alpine.store('router').init();
            await Alpine.store('auth').check();

            if (isResetLink && Alpine.store('auth').user) {
                // Aktive Session beenden, damit die Login-Sektion sichtbar wird
                // und loginPage.init() den Reset-Token verarbeiten kann
                try { await api.post('/auth/logout'); } catch (_) {}
                Alpine.store('auth').user = null;
            }

            if (!Alpine.store('auth').user) {
                Alpine.store('router').go('login');
            } else {
                await Alpine.store('config').load();
            }
        },
    }));
});

// ---------------------------------------------------------------------------
// Filter-Textfelder: Inhalt beim Hineinklicken markieren, Lösch-X rechts
// (gilt automatisch für jedes Textfeld in einer .filter-bar, auch später gerenderte)
// ---------------------------------------------------------------------------
(() => {
    const SELEKTOR = '.filter-bar input:not([type]), .filter-bar input[type="text"], .filter-bar input[type="search"]';

    // Beim (neuen) Fokussieren alles markieren. Das folgende mouseup würde die
    // Markierung in manchen Browsern (Safari) wieder aufheben – einmal unterdrücken.
    let mouseupSchlucken = null;
    document.addEventListener('focusin', e => {
        const el = e.target;
        if (!(el instanceof HTMLInputElement) || !el.matches(SELEKTOR)) return;
        el.select();
        mouseupSchlucken = el;
        setTimeout(() => { if (mouseupSchlucken === el) mouseupSchlucken = null; }, 500);
    });
    document.addEventListener('mouseup', e => {
        if (mouseupSchlucken && e.target === mouseupSchlucken) {
            e.preventDefault();
            mouseupSchlucken = null;
        }
    }, true);

    function ausstatten(input) {
        if (input.dataset.loeschbar) return;
        input.dataset.loeschbar = '1';
        if (!input.hasAttribute('placeholder')) input.setAttribute('placeholder', ' '); // für :placeholder-shown

        const huelle = document.createElement('span');
        huelle.className = 'filter-eingabe';
        input.parentNode.insertBefore(huelle, input);
        huelle.appendChild(input);

        const knopf = document.createElement('button');
        knopf.type = 'button';
        knopf.className = 'filter-loeschen';
        knopf.textContent = '×';
        knopf.title = 'Feld leeren';
        knopf.setAttribute('aria-label', 'Feld leeren');
        knopf.tabIndex = -1;
        knopf.addEventListener('mousedown', e => e.preventDefault());   // Fokus bleibt, kein Label-Klick
        knopf.addEventListener('click', e => {
            e.preventDefault();
            e.stopPropagation();
            input.value = '';
            // x-model und @input-Handler (Suche/Laden) wie bei einer Eingabe auslösen
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            input.focus();
        });
        huelle.appendChild(knopf);
    }

    function alleAusstatten(wurzel) {
        if (wurzel.matches?.(SELEKTOR)) ausstatten(wurzel);
        wurzel.querySelectorAll?.(SELEKTOR).forEach(ausstatten);
    }

    const start = () => {
        alleAusstatten(document);
        new MutationObserver(mutationen => {
            for (const m of mutationen) {
                m.addedNodes.forEach(n => { if (n.nodeType === 1) alleAusstatten(n); });
            }
        }).observe(document.body, { childList: true, subtree: true });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
