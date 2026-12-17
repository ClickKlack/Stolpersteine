document.addEventListener('alpine:init', () => {
    Alpine.data('dashboardPage', () => ({
        stats: null,
        loading: false,
        error: null,

        async init() {
            this.loading = true;
            this.error   = null;
            try {
                this.stats = await api.get('/dashboard/statistiken');
            } catch (e) {
                this.error = e.message || 'Statistiken konnten nicht geladen werden.';
            } finally {
                this.loading = false;
            }
        },

        // Prozentwert 0–100, NaN-sicher
        pct(n, total) {
            return total > 0 ? Math.round((n / total) * 100) : 0;
        },

        // Feste Segment-Reihenfolge: "in Ordnung" (grün) immer links, dann von
        // "in Arbeit" über "neu" bis zu den Problemfällen. Die API liefert die
        // Schlüssel je nach Tabelle/Stadtteil in wechselnder Reihenfolge.
        SEGMENT_REIHENFOLGE: [
            'ok', 'freigegeben', 'verfuegbar',
            'umleitung', 'validierung', 'ungeprueft', 'neu',
            'unleserlich', 'beschaedigt', 'kein_stein',
            'archiviert', 'ohne_url',
            'fehlerhaft', 'stein_fehlend', 'fehler',
            'stein', 'schwelle',
        ],

        // Balken-Segmente aus einem { key: count }-Objekt erzeugen
        segmente(obj, total) {
            if (!obj) return [];
            const rang = k => {
                const i = this.SEGMENT_REIHENFOLGE.indexOf(k);
                return i < 0 ? this.SEGMENT_REIHENFOLGE.length : i;
            };
            return Object.entries(obj)
                .filter(([, n]) => n > 0)
                .sort(([a], [b]) => rang(a) - rang(b))
                .map(([key, n]) => ({ key, n, pct: this.pct(n, total) }));
        },

        // Zahl mit Tausenderpunkt
        zahl(n) {
            return Number(n ?? 0).toLocaleString('de-DE');
        },

        begruessung() {
            const h = new Date().getHours();
            const gruss = h < 11 ? 'Guten Morgen' : h < 18 ? 'Guten Tag' : 'Guten Abend';
            const name = Alpine.store('auth').user?.benutzername;
            return name ? `${gruss}, ${name}` : gruss;
        },

        heute() {
            return new Date().toLocaleDateString('de-DE', {
                weekday: 'long', day: 'numeric', month: 'long', year: 'numeric',
            });
        },

        // Konfiguration der Dashboard-Karten (KPI + Detail)
        get karten() {
            const s = this.stats;
            if (!s) return [];
            return [
                {
                    key: 'personen', titel: 'Personen', icon: 'dashPerson',
                    gesamt: s.personen.gesamt, okText: 'validiert',
                    charts: [{ label: 'Status', feld: 'status', data: s.personen.status }],
                },
                {
                    key: 'stolpersteine', titel: 'Stolpersteine', icon: 'dashStein',
                    gesamt: s.stolpersteine.gesamt, okText: 'freigegeben',
                    charts: [
                        { label: 'Status',  feld: 'status',  data: s.stolpersteine.status },
                        { label: 'Zustand', feld: 'zustand', data: s.stolpersteine.zustand },
                        { label: 'Typ',     feld: 'typ',     data: s.stolpersteine.typ || {} },
                    ],
                    stadtteile: s.stolpersteine.stadtteile,
                },
                {
                    key: 'verlegeorte', titel: 'Verlegeorte', icon: 'dashOrt',
                    gesamt: s.verlegeorte.gesamt, okText: 'freigegeben',
                    charts: [{ label: 'Status', feld: 'status', data: s.verlegeorte.status }],
                    stadtteile: s.verlegeorte.stadtteile,
                },
                {
                    key: 'dokumente', titel: 'Dokumente', icon: 'dashDokument',
                    gesamt: s.dokumente.gesamt, okText: 'erreichbar',
                    charts: [{ label: 'URL-Status', feld: 'url_status', data: s.dokumente.url_status }],
                },
            ];
        },

        // Anteil "in Ordnung" (grüne Schlüssel) im ersten Diagramm der Karte
        okQuote(k) {
            const data = k.charts[0]?.data || {};
            const ok = ['ok', 'freigegeben', 'verfuegbar']
                .reduce((sum, key) => sum + (data[key] || 0), 0);
            return this.pct(ok, k.gesamt);
        },

        // Farbe je Status/Zustand/URL-Status
        statusColor(key) {
            const map = {
                ok:            '#22c55e',
                freigegeben:   '#22c55e',
                verfuegbar:    '#22c55e',
                validierung:   '#f59e0b',
                ungeprueft:    '#f59e0b',
                neu:           '#3b82f6',
                umleitung:     '#3b82f6',
                archiviert:    '#94a3b8',
                ohne_url:      '#94a3b8',
                kein_stein:    '#ec4899',
                fehlerhaft:    '#ef4444',
                stein_fehlend: '#ef4444',
                fehler:        '#ef4444',
                beschaedigt:   '#f97316',
                unleserlich:   '#eab308',
                stein:         '#c9a75a',
                schwelle:      '#6b5520',
            };
            return map[key] ?? '#cbd5e1';
        },

        // Lesbares Label je Schlüssel
        statusLabel(key) {
            const map = {
                ok:            'Ok',
                freigegeben:   'Freigegeben',
                verfuegbar:    'Verfügbar',
                validierung:   'Validierung',
                neu:           'Neu',
                archiviert:    'Archiviert',
                fehlerhaft:    'Fehlerhaft',
                stein_fehlend: 'Fehlend',
                kein_stein:    'Kein Stein',
                beschaedigt:   'Beschädigt',
                unleserlich:   'Unleserlich',
                ohne_url:      'Kein URL',
                ungeprueft:    'Ungeprüft',
                umleitung:     'Umleitung',
                fehler:        'Fehler',
                stein:         'Stolpersteine',
                schwelle:      'Stolperschwellen',
            };
            return map[key] ?? key;
        },
    }));
});
