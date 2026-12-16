// Leaflet-Instanzen außerhalb von Alpine (nicht reaktiv)
let _listMap   = null;
let _editMap   = null;
let _editMarker = null;
// Lageplan-Editor (SVG, siehe js/lageplan.js) – ebenfalls nicht reaktiv
let _lageplan  = null;

document.addEventListener('alpine:init', () => {
    Alpine.data('verlegeortePage', () => ({
        ...ungespeichertMixin(),

        // ----- Liste -------------------------------------------------------
        orte: [],
        loading: false,
        error: null,

        // ----- Filter ------------------------------------------------------
        filter: filterSpeicher.laden('verlegeorte', { adresse: '', stadtteil: '', status: '' }),

        // ----- Modal -------------------------------------------------------
        modalOpen: false,
        modalMode: 'create',   // 'create' | 'edit'
        saving: false,
        formError: null,
        editId: null,

        form: {
            adress_lokation_id:   null,
            hausnummer_aktuell:   '',
            beschreibung:         '',
            lat:                  '',
            lon:                  '',
            bemerkung_historisch: '',
            bemerkung:            '',
            grid_n:               '',
            grid_m:               '',
            raster_beschreibung:  '',
        },

        // Anzeige-Objekt für die gewählte Adresse
        adresse: null,   // { lokation_id, strasse_name, wikidata_id_strasse, stadtteil_name,
                         //   wikidata_id_stadtteil, plz, stadt_name, wikidata_id_ort }

        // ----- Adress-Lookup -----------------------------------------------
        lookup: {
            query:     '',
            loading:   false,
            ergebnisse: [],
            offen:     false,
        },

        // ----- Neue Adresse (Inline-Formular) ------------------------------
        neueAdresse: {
            aktiv:               false,
            strasse_name:        '',
            wikidata_id_strasse: '',
            stadtteil_name:      '',
            wikidata_id_stadtteil: '',
            plz:                 '',
            stadt_name:          '',
            wikidata_id_ort:     '',
            saving:              false,
            error:               null,
        },

        // ----- Kartenvorschau (Liste) --------------------------------------
        mapPreview: { open: false, lat: null, lon: null, adresse: '' },

        // ----- Verknüpfte Stolpersteine ------------------------------------
        linkedSteine: [],
        linkedSteineLoading: false,

        // ----- Raster-Editor (Steine den Rasterzellen zuordnen) ------------
        // pos: { [steinId]: [x, y] | null } – Arbeitsstand; auswahl: { typ: 'zelle', x, y } | { typ: 'stein', id }
        rasterEditor: { offen: false, pos: {}, auswahl: null, saving: false, fehler: null },

        // ----- Lageplan der Steine -----------------------------------------
        lageplan: { offen: false, drehung: 0, gespeicherteDrehung: null, dirty: false, saving: false, fehler: null, steine: [] },

        // ----- Fotos am Verlegeort -----------------------------------------
        fotos: [],
        fotosLaden: false,
        fotoFehler: null,
        fotoNeu: { typ: 'steine', beschreibung: '', foto_eigenes: true, laufend: false },
        commonsNeu: { eingabe: '', herunterladen: false, laufend: false },
        fotoBusy: {},          // { [fotoId]: true } während einer Aktion
        fotoVergleich: {},     // { [fotoId]: { laden, ergebnis, fehler } }
        fotoLoeschenId: null,  // Inline-Bestätigung
        fotoTypen: [
            { wert: 'steine',   label: 'Gesamtbild Steine' },
            { wert: 'lage',     label: 'Lage vor Ort' },
            { wert: 'umgebung', label: 'Umgebung' },
            { wert: 'sonstig',  label: 'Sonstiges' },
        ],

        // ----- Löschen -----------------------------------------------------
        deleteId: null,
        deleteConfirmOpen: false,
        deleteOrtName: '',
        deleting: false,

        // ----- Initialisierung ---------------------------------------------
        async init() {
            this.$watch('filter', f => filterSpeicher.speichern('verlegeorte', f));
            await this.load();
            const nf = Alpine.store('navFilter');
            if (nf.page === 'verlegeorte' && nf.openEditId) {
                const { openEditId, filter: navZiel } = nf.consume();
                let ort = this.orte.find(o => o.id === openEditId);
                if (!ort && filterSpeicher.aktiv(this.filter, { adresse: '', stadtteil: '', status: '' })) {
                    // Gemerkter Filter blendet das Ziel aus → Filter aufheben
                    this.filter = { adresse: '', stadtteil: '', status: '' };
                    await this.load();
                    ort = this.orte.find(o => o.id === openEditId);
                }
                if (ort) this.openEdit(ort, { lageplan: !!navZiel?.lageplan });
            }
        },

        // ----- Liste laden -------------------------------------------------
        async load() {
            this.loading = true;
            this.error   = null;
            try {
                const params = new URLSearchParams();
                if (this.filter.adresse)   params.set('strasse',   this.filter.adresse);
                if (this.filter.stadtteil) params.set('stadtteil', this.filter.stadtteil);
                if (this.filter.status)    params.set('status',    this.filter.status);
                const qs = params.toString() ? '?' + params.toString() : '';
                this.orte = await api.get('/verlegeorte' + qs);
            } catch (e) {
                this.error = e.message || 'Verlegeorte konnten nicht geladen werden.';
            } finally {
                this.loading = false;
            }
        },

        resetFilter() {
            this.filter = { adresse: '', stadtteil: '', status: '' };
            this.load();
        },

        // ----- Modal öffnen ------------------------------------------------
        openCreate() {
            this.formError = null;
            this.modalMode = 'create';
            this.editId    = null;
            const cfg = Alpine.store('config');
            this.form = {
                adress_lokation_id:   null,
                hausnummer_aktuell:   '',
                beschreibung:         '',
                lat:                  '',
                lon:                  '',
                bemerkung_historisch: '',
                bemerkung:            '',
                grid_n:               '',
                grid_m:               '',
                raster_beschreibung:  '',
                status:               'validierung',
            };
            this.adresse = null;
            this._resetLookup();
            this.neueAdresse = {
                aktiv:                false,
                strasse_name:         '',
                wikidata_id_strasse:  '',
                stadtteil_name:       '',
                wikidata_id_stadtteil: '',
                plz:                  '',
                stadt_name:           cfg.stadt_name        || '',
                wikidata_id_ort:      cfg.wikidata_city_id  || '',
                saving:               false,
                error:                null,
            };
            this.ausgangsstandMerken();
            this.modalOpen = true;
            this.$nextTick(() => {
                document.getElementById('v-lookup')?.focus();
                this.initEditMap();
            });
        },

        openEdit(ort, opts = {}) {
            this.formError    = null;
            this._lageplanBeenden();
            this.lageplan.gespeicherteDrehung = ort.lageplan_drehung != null ? parseFloat(ort.lageplan_drehung) : null;
            this.modalMode    = 'edit';
            this.editId       = ort.id;
            this.linkedSteine = [];
            this.form = {
                adress_lokation_id:   ort.adress_lokation_id  ?? null,
                hausnummer_aktuell:   ort.hausnummer_aktuell   ?? '',
                beschreibung:         ort.beschreibung         ?? '',
                lat:                  ort.lat                  ?? '',
                lon:                  ort.lon                  ?? '',
                bemerkung_historisch: ort.bemerkung_historisch ?? '',
                bemerkung:            ort.bemerkung            ?? '',
                grid_n:               ort.grid_n               ?? '',
                grid_m:               ort.grid_m               ?? '',
                raster_beschreibung:  ort.raster_beschreibung  ?? '',
                status:               ort.status               ?? 'validierung',
            };
            // Adress-Anzeige aus den JOIN-Feldern des Listeneintrags befüllen
            if (ort.adress_lokation_id) {
                this.adresse = {
                    lokation_id:          ort.adress_lokation_id,
                    strasse_name:         ort.strasse_aktuell         || '',
                    wikidata_id_strasse:  ort.wikidata_id_strasse     || '',
                    stadtteil_name:       ort.stadtteil               || '',
                    wikidata_id_stadtteil: ort.wikidata_id_stadtteil  || '',
                    plz:                  ort.plz_aktuell             || '',
                    stadt_name:           ort.stadt                   || '',
                    wikidata_id_ort:      ort.wikidata_id_ort         || '',
                };
            } else {
                this.adresse = null;
            }
            this._resetLookup();
            this.neueAdresse = {
                aktiv: false, strasse_name: '', wikidata_id_strasse: '',
                stadtteil_name: '', wikidata_id_stadtteil: '', plz: '',
                stadt_name: '', wikidata_id_ort: '', saving: false, error: null,
            };
            this.ausgangsstandMerken();
            this.modalOpen = true;
            this.$nextTick(() => this.initEditMap());

            // Fotos laden
            this.fotos = [];
            this.fotoVergleich = {};
            this.fotoLoeschenId = null;
            this.fotoFehler = null;
            this.ladeFotos();

            // Verknüpfte Stolpersteine laden
            this.linkedSteineLoading = true;
            api.get('/stolpersteine?verlegeort_id=' + ort.id)
                .then(data => { this.linkedSteine = data; })
                .catch(() => { this.linkedSteine = []; })
                .finally(() => {
                    this.linkedSteineLoading = false;
                    if (opts.lageplan && this.linkedSteine.length > 0) {
                        this.lageplanOeffnen();
                        this.$nextTick(() => document.getElementById('lageplan-abschnitt')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
                    }
                });
        },

        closeModal() {
            // Escape im Raster-Editor: erst Auswahl aufheben, dann den Editor schließen
            if (this.rasterEditor.offen) {
                if (this.rasterEditor.auswahl) this.rasterEditor.auswahl = null;
                else this.rasterEditorSchliessen();
                return;
            }
            if (this.neueAdresse.aktiv) {
                this.formError = 'Bitte zuerst die neue Adresse speichern oder abbrechen.';
                return;
            }
            if (this.lageplan.dirty && !confirm('Der Lageplan ist nicht gespeichert. Änderungen verwerfen?')) {
                return;
            }
            this._lageplanBeenden();
            this.modalOpen = false;
            if (_editMap) { _editMap.remove(); _editMap = null; _editMarker = null; }
        },

        // ----- Ungespeicherte Änderungen (siehe js/ungespeichert.js) --------
        _verlassenVorpruefung() {
            // Escape im Raster-Editor: erst Auswahl aufheben, dann den Editor schließen
            if (this.rasterEditor.offen) { this.closeModal(); return false; }
            if (this.neueAdresse.aktiv) {
                this.formError = 'Bitte zuerst die neue Adresse speichern oder abbrechen.';
                return false;
            }
            return true;
        },

        // ----- Raster-Editor -----------------------------------------------
        get rasterGroesse() {
            const n = parseInt(this.form.grid_n), m = parseInt(this.form.grid_m);
            return { n: n > 0 ? n : 0, m: m > 0 ? m : 0 };
        },

        // Raster im Formular weicht vom gespeicherten Verlegeort ab → erst speichern
        get rasterUngespeichert() {
            const ort = this.orte.find(o => o.id === this.editId);
            if (!ort) return false;
            const g = this.rasterGroesse;
            return (parseInt(ort.grid_n) || 0) !== g.n || (parseInt(ort.grid_m) || 0) !== g.m;
        },

        _steinPos(stein) {
            return stein.pos_x != null && stein.pos_y != null ? [+stein.pos_x, +stein.pos_y] : null;
        },

        _rePos(stein) {
            return stein.id in this.rasterEditor.pos ? this.rasterEditor.pos[stein.id] : this._steinPos(stein);
        },

        steinName(stein) {
            return window.steinName(stein, { geburtsname: true });
        },

        steinFotoUrl(stein, breite = 240) {
            if (stein.foto_pfad) return bildVorschau('stein', stein.id, stein.foto_pfad, 320);
            if (stein.wikimedia_commons) {
                return 'https://commons.wikimedia.org/wiki/Special:FilePath/'
                    + encodeURIComponent(this._commonsDekodiert(stein.wikimedia_commons)) + '?width=' + breite;
            }
            return null;
        },

        // Breite in Rasterzellen (Stein 1, Schwelle raster_breite bzw. 8)
        _breite(stein) {
            return Lageplan.zellen({ schwelle: istSchwelle(stein), breite: stein.raster_breite });
        },

        // Breite in der Ablage wie im Raster: n Zellen samt Lücken (6px); höchstens so breit wie das Raster
        ablageBreite(stein) {
            const b = Math.min(this._breite(stein), Math.max(this.rasterGroesse.n, 1));
            return b > 1 ? 'width: calc(' + b + ' * var(--re-zelle) + ' + (b - 1) * 6 + 'px)' : '';
        },

        // Zellen des Rasters (zeilenweise) mit den Steinen, die dort beginnen. Eine Schwelle reicht über
        // `span` Zellen; die von ihr überdeckten Zellen entfallen, außer dort liegt zusätzlich ein Stein.
        get rasterZellen() {
            const { n, m } = this.rasterGroesse;
            const zellen = [];
            for (let y = 1; y <= m; y++) {
                for (let x = 1; x <= n; x++) zellen.push({ x, y, steine: [], span: 1, verdeckt: false });
            }
            for (const s of this.linkedSteine) {
                const p = this._rePos(s);
                if (!p || p[0] < 1 || p[0] > n || p[1] < 1 || p[1] > m) continue;
                const z = zellen[(p[1] - 1) * n + p[0] - 1];
                z.steine.push(s);
                z.span = Math.max(z.span, Math.min(this._breite(s), n - p[0] + 1));
            }
            for (const z of zellen) {
                for (let i = 1; i < z.span; i++) zellen[(z.y - 1) * n + z.x - 1 + i].verdeckt = true;
            }
            return zellen.filter(z => !z.verdeckt || z.steine.length > 0);
        },

        // Steine ohne Position oder außerhalb des Rasters
        get rasterAblage() {
            const { n, m } = this.rasterGroesse;
            return this.linkedSteine.filter(s => {
                const p = this._rePos(s);
                return !p || p[0] < 1 || p[0] > n || p[1] < 1 || p[1] > m;
            });
        },

        get rasterGeaendert() {
            return this.linkedSteine.filter(s => {
                if (!(s.id in this.rasterEditor.pos)) return false;
                return JSON.stringify(this.rasterEditor.pos[s.id]) !== JSON.stringify(this._steinPos(s));
            }).length;
        },

        steinUmgesetzt(stein) {
            return stein.id in this.rasterEditor.pos
                && JSON.stringify(this.rasterEditor.pos[stein.id]) !== JSON.stringify(this._steinPos(stein));
        },

        rasterEditorOeffnen() {
            this.rasterEditor = { offen: true, pos: {}, auswahl: null, saving: false, fehler: null };
            if (this.fotos.length === 0 && !this.fotosLaden) this.ladeFotos();
        },

        rasterEditorSchliessen() {
            if (this.rasterGeaendert > 0 && !confirm('Die Änderungen im Raster sind nicht gespeichert. Verwerfen?')) return;
            this.rasterEditor = { offen: false, pos: {}, auswahl: null, saving: false, fehler: null };
        },

        rasterZuruecksetzen() {
            this.rasterEditor.pos = {};
            this.rasterEditor.auswahl = null;
        },

        istAusgewaehlt(typ, a, b) {
            const w = this.rasterEditor.auswahl;
            if (!w || w.typ !== typ) return false;
            return typ === 'zelle' ? w.x === a && w.y === b : w.id === a;
        },

        _setzePos(steinId, p) {
            this.rasterEditor.pos = { ...this.rasterEditor.pos, [steinId]: p };
        },

        _steineIn(x, y) {
            return this.linkedSteine.filter(s => { const p = this._rePos(s); return p && p[0] === x && p[1] === y; });
        },

        // Klick auf eine Zelle: auswählen, mit gewählter Zelle tauschen oder gewählten Ablage-Stein hineinsetzen
        rasterZelleKlick(x, y) {
            const w = this.rasterEditor.auswahl;
            if (!w) {
                this.rasterEditor.auswahl = { typ: 'zelle', x, y };
                return;
            }
            if (w.typ === 'zelle') {
                if (w.x !== x || w.y !== y) {
                    const a = this._steineIn(w.x, w.y), b = this._steineIn(x, y);
                    a.forEach(s => this._setzePos(s.id, [x, y]));
                    b.forEach(s => this._setzePos(s.id, [w.x, w.y]));
                }
            } else {
                // bisherige Belegung der Zelle(n) → Ablage; eine Schwelle räumt alle Zellen, die sie überdeckt
                const neu = this.linkedSteine.find(s => s.id === w.id);
                const b = neu ? this._breite(neu) : 1;
                for (let i = 0; i < b; i++) {
                    this._steineIn(x + i, y).filter(s => s.id !== w.id).forEach(s => this._setzePos(s.id, null));
                }
                this._setzePos(w.id, [x, y]);
            }
            this.rasterEditor.auswahl = null;
        },

        // Klick auf einen Stein in der Ablage: auswählen oder in die gewählte Zelle setzen
        rasterAblageSteinKlick(stein) {
            const w = this.rasterEditor.auswahl;
            if (w && w.typ === 'zelle') {
                // Stein in die gewählte Zelle setzen (deren bisherige Belegung kommt in die Ablage)
                this.rasterEditor.auswahl = { typ: 'stein', id: stein.id };
                this.rasterZelleKlick(w.x, w.y);
                return;
            }
            this.rasterEditor.auswahl = this.istAusgewaehlt('stein', stein.id) ? null : { typ: 'stein', id: stein.id };
        },

        // Klick auf die Ablage-Fläche: Steine der gewählten Zelle aus dem Raster nehmen
        rasterAblageKlick() {
            const w = this.rasterEditor.auswahl;
            if (!w || w.typ !== 'zelle') return;
            this._steineIn(w.x, w.y).forEach(s => this._setzePos(s.id, null));
            this.rasterEditor.auswahl = null;
        },

        async rasterSpeichern() {
            this.rasterEditor.saving = true;
            this.rasterEditor.fehler = null;
            try {
                const steine = this.linkedSteine
                    .filter(s => this.steinUmgesetzt(s))
                    .map(s => {
                        const p = this.rasterEditor.pos[s.id];
                        return { id: s.id, pos_x: p ? p[0] : null, pos_y: p ? p[1] : null };
                    });
                const { n, m } = this.rasterGroesse;
                const res = await api.put('/verlegeorte/' + this.editId + '/raster', { grid_n: n, grid_m: m, steine });
                this.linkedSteine = res.steine;
                // Rastergröße ist jetzt gespeichert → Listeneintrag nachziehen
                const ort = this.orte.find(o => o.id === this.editId);
                if (ort) { ort.grid_n = res.grid_n; ort.grid_m = res.grid_m; }
                this.rasterEditor.pos = {};
                this.rasterEditor.auswahl = null;
                Alpine.store('notify').success(res.geaendert > 0
                    ? 'Raster gespeichert (' + res.geaendert + ' Stein' + (res.geaendert === 1 ? '' : 'e') + ' umgesetzt).'
                    : 'Raster gespeichert.');
                // Lageplan auf die neue Belegung bringen, sofern dort nichts Ungespeichertes liegt
                if (_lageplan && !this.lageplan.dirty) this._lageplanStarten();
            } catch (e) {
                this.rasterEditor.fehler = e.message || 'Raster konnte nicht gespeichert werden.';
            } finally {
                this.rasterEditor.saving = false;
            }
        },

        // ----- Lageplan der Steine -----------------------------------------
        // Steine in Lageplan-Reihenfolge: Rasterzeile, -spalte, Name (ohne Zelle zuletzt)
        _lageplanSteine() {
            const z = v => (v == null || v === '' ? Infinity : +v);
            return [...this.linkedSteine].sort((a, b) =>
                z(a.pos_y) - z(b.pos_y) || z(a.pos_x) - z(b.pos_x)
                || (a.nachname || a.bezeichnung || '').localeCompare(b.nachname || b.bezeichnung || '', 'de')
                || (a.vorname || '').localeCompare(b.vorname || '', 'de'));
        },

        lageplanOeffnen() {
            this.lageplan.fehler = null;
            if (this.form.lat === '' || this.form.lon === '' || this.form.lat == null || this.form.lon == null) {
                this.lageplan.fehler = 'Der Verlegeort braucht zuerst Koordinaten – sie bilden die Mitte des Lageplans.';
                return;
            }
            this.lageplan.offen = true;
            this.$nextTick(() => this._lageplanStarten());
        },

        _lageplanStarten() {
            const svg = document.getElementById('lageplan-svg');
            if (!svg) return;
            if (_lageplan) { _lageplan.destroy(); _lageplan = null; }
            const steine = this._lageplanSteine().map((s, i) => ({
                id:    s.id,
                nr:    i + 1,
                name:  window.steinName(s),
                schwelle: istSchwelle(s),
                breite:   s.raster_breite ? +s.raster_breite : null,
                pos_x: s.pos_x ? +s.pos_x : null,
                pos_y: s.pos_y ? +s.pos_y : null,
                lat:   s.lat_override != null && s.lon_override != null ? +s.lat_override : null,
                lon:   s.lat_override != null && s.lon_override != null ? +s.lon_override : null,
            }));
            _lageplan = new Lageplan.Editor(svg, {
                lat0:    parseFloat(this.form.lat),
                lon0:    parseFloat(this.form.lon),
                gridN:   this.form.grid_n !== '' ? parseInt(this.form.grid_n) : null,
                gridM:   this.form.grid_m !== '' ? parseInt(this.form.grid_m) : null,
                drehung: this.lageplan.gespeicherteDrehung ?? 0,
                steine,
            }, () => {
                this.lageplan.drehung = _lageplan.drehung;
                this.lageplan.dirty   = true;
            });
            this.lageplan.drehung = _lageplan.drehung;
            this.lageplan.dirty   = false;
            this.lageplan.steine  = steine.map(s => ({
                nr: s.nr, name: s.name,
                zelle: s.pos_x && s.pos_y ? 'Sp. ' + s.pos_x + ' / Z. ' + s.pos_y : '–',
                neu: s.lat == null,
            }));
            // Steine ohne gespeicherte Koordinate gelten als Änderung
            if (steine.some(s => s.lat == null)) this.lageplan.dirty = true;
        },

        _lageplanBeenden() {
            if (_lageplan) { _lageplan.destroy(); _lageplan = null; }
            this.lageplan.offen  = false;
            this.lageplan.dirty  = false;
            this.lageplan.fehler = null;
            this.lageplan.steine = [];
        },

        lageplanSchliessen() {
            if (this.lageplan.dirty && !confirm('Der Lageplan ist nicht gespeichert. Änderungen verwerfen?')) return;
            this._lageplanBeenden();
        },

        lageplanDrehen(grad) {
            if (!_lageplan) return;
            const g = parseFloat(grad);
            if (!isNaN(g)) _lageplan.setDrehung(g);
            this.lageplan.drehung = _lageplan.drehung;
        },

        lageplanAusRaster() {
            if (!_lageplan) return;
            _lageplan.ausRaster(
                this.form.grid_n !== '' ? parseInt(this.form.grid_n) : null,
                this.form.grid_m !== '' ? parseInt(this.form.grid_m) : null);
        },

        lageplanZentrieren() { _lageplan?.zentrieren(); },
        lageplanEinpassen()  { _lageplan?.einpassen(); },
        lageplanZoom(f)      { _lageplan?.zoom(f); },

        lageplanZuruecksetzen() {
            if (this.lageplan.dirty && !confirm('Alle ungespeicherten Änderungen im Lageplan verwerfen?')) return;
            this._lageplanStarten();
        },

        async lageplanSpeichern() {
            if (!_lageplan) return;
            this.lageplan.saving = true;
            this.lageplan.fehler = null;
            try {
                const res = await api.put('/verlegeorte/' + this.editId + '/lageplan', {
                    drehung: _lageplan.drehung,
                    steine:  _lageplan.ergebnis(),
                });
                this.linkedSteine = res.steine;
                this.lageplan.gespeicherteDrehung = res.drehung;
                const ort = this.orte.find(o => o.id === this.editId);
                if (ort) ort.lageplan_drehung = res.drehung;
                Alpine.store('notify').success(res.geaendert > 0
                    ? 'Lageplan gespeichert (' + res.geaendert + ' Stein' + (res.geaendert === 1 ? '' : 'e') + ' geändert).'
                    : 'Lageplan gespeichert.');
                this._lageplanStarten();
            } catch (e) {
                this.lageplan.fehler = e.message || 'Lageplan konnte nicht gespeichert werden.';
            } finally {
                this.lageplan.saving = false;
            }
        },

        // ----- Adress-Lookup -----------------------------------------------
        _resetLookup() {
            this.lookup = { query: '', loading: false, ergebnisse: [], offen: false };
        },

        async strasseSuchen() {
            const q = this.lookup.query.trim();
            if (q.length < 2) {
                this.lookup.ergebnisse = [];
                this.lookup.offen      = false;
                return;
            }
            this.lookup.loading = true;
            try {
                this.lookup.ergebnisse = await api.get('/adressen/strassen?q=' + encodeURIComponent(q));
                this.lookup.offen = true;
            } catch {
                this.lookup.ergebnisse = [];
            } finally {
                this.lookup.loading = false;
            }
        },

        lokationWaehlen(strasse, lok) {
            this.form.adress_lokation_id = lok.id;
            this.adresse = {
                lokation_id:           lok.id,
                strasse_name:          strasse.name,
                wikidata_id_strasse:   strasse.wikidata_id      || '',
                stadtteil_name:        lok.stadtteil_name       || '',
                wikidata_id_stadtteil: lok.wikidata_id_stadtteil || '',
                plz:                   lok.plz                  || '',
                stadt_name:            strasse.stadt_name       || '',
                wikidata_id_ort:       strasse.wikidata_id_ort  || '',
            };
            this._resetLookup();
            this.neueAdresse.aktiv = false;
        },

        adresseZuruecksetzen() {
            this.adresse = null;
            this.form.adress_lokation_id = null;
            this._resetLookup();
            this.neueAdresse.aktiv = false;
            this.$nextTick(() => document.getElementById('v-lookup')?.focus());
        },

        neueAdresseStarten() {
            const cfg = Alpine.store('config');
            this.neueAdresse = {
                aktiv:                 true,
                strasse_name:          this.lookup.query.trim(),
                wikidata_id_strasse:   '',
                stadtteil_name:        '',
                wikidata_id_stadtteil: '',
                plz:                   '',
                stadt_name:            cfg.stadt_name       || '',
                wikidata_id_ort:       cfg.wikidata_city_id || '',
                saving:                false,
                error:                 null,
            };
            this.lookup.offen = false;
        },

        async neueAdresseSpeichern() {
            if (!this.neueAdresse.strasse_name.trim()) {
                this.neueAdresse.error = 'Straße ist erforderlich.';
                return;
            }
            if (!this.neueAdresse.stadt_name.trim()) {
                this.neueAdresse.error = 'Stadt ist erforderlich.';
                return;
            }
            this.neueAdresse.saving = true;
            this.neueAdresse.error  = null;
            try {
                const lok = await api.post('/adressen/lokationen', {
                    strasse_name:          this.neueAdresse.strasse_name.trim(),
                    wikidata_id_strasse:   this.neueAdresse.wikidata_id_strasse  || null,
                    stadtteil_name:        this.neueAdresse.stadtteil_name.trim() || null,
                    wikidata_id_stadtteil: this.neueAdresse.wikidata_id_stadtteil || null,
                    plz:                   this.neueAdresse.plz.trim()           || null,
                    stadt_name:            this.neueAdresse.stadt_name.trim(),
                    wikidata_id_ort:       this.neueAdresse.wikidata_id_ort      || null,
                });
                this.form.adress_lokation_id = lok.lokation_id;
                this.adresse = {
                    lokation_id:           lok.lokation_id,
                    strasse_name:          lok.strasse_name          || '',
                    wikidata_id_strasse:   lok.wikidata_id_strasse   || '',
                    stadtteil_name:        lok.stadtteil_name        || '',
                    wikidata_id_stadtteil: lok.wikidata_id_stadtteil || '',
                    plz:                   lok.plz                   || '',
                    stadt_name:            lok.stadt_name            || '',
                    wikidata_id_ort:       lok.wikidata_id_ort       || '',
                };
                this.neueAdresse.aktiv = false;
                this._resetLookup();
            } catch (e) {
                this.neueAdresse.error = e.message || 'Adresse konnte nicht gespeichert werden.';
            } finally {
                this.neueAdresse.saving = false;
            }
        },

        // ----- Speichern ---------------------------------------------------
        async save() {
            if (this.lageplan.dirty && !confirm('Der Lageplan ist nicht gespeichert. Trotzdem nur den Verlegeort speichern und die Lageplan-Änderungen verwerfen?')) {
                return;
            }
            this.saving    = true;
            this.formError = null;
            try {
                const payload = {
                    adress_lokation_id:   this.form.adress_lokation_id  || null,
                    hausnummer_aktuell:   this.form.hausnummer_aktuell   || null,
                    beschreibung:         this.form.beschreibung         || null,
                    lat:                  this.form.lat !== '' ? parseFloat(this.form.lat) : null,
                    lon:                  this.form.lon !== '' ? parseFloat(this.form.lon) : null,
                    bemerkung_historisch: this.form.bemerkung_historisch || null,
                    bemerkung:            this.form.bemerkung            || null,
                    grid_n:               this.form.grid_n !== '' ? parseInt(this.form.grid_n) : null,
                    grid_m:               this.form.grid_m !== '' ? parseInt(this.form.grid_m) : null,
                    raster_beschreibung:  this.form.raster_beschreibung  || null,
                    status:               this.form.status || 'validierung',
                };

                if (this.modalMode === 'create') {
                    await api.post('/verlegeorte', payload);
                    Alpine.store('notify').success('Verlegeort angelegt.');
                } else {
                    await api.put('/verlegeorte/' + this.editId, payload);
                    Alpine.store('notify').success('Verlegeort gespeichert.');
                }
                this._lageplanBeenden();
                this.modalOpen = false;
                if (_editMap) { _editMap.remove(); _editMap = null; _editMarker = null; }
                await this.load();
            } catch (e) {
                this.formError = e.message || 'Speichern fehlgeschlagen.';
            } finally {
                this.saving = false;
            }
        },

        // ----- Löschen -----------------------------------------------------
        openDelete(ort) {
            this.deleteId      = ort.id;
            this.deleteOrtName = [ort.strasse_aktuell, ort.hausnummer_aktuell].filter(Boolean).join(' ');
            this.deleteConfirmOpen = true;
        },

        closeDelete() {
            this.deleteConfirmOpen = false;
        },

        async doDelete() {
            this.deleting = true;
            try {
                await api.delete('/verlegeorte/' + this.deleteId);
                Alpine.store('notify').success('Verlegeort gelöscht.');
                this.deleteConfirmOpen = false;
                await this.load();
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Löschen fehlgeschlagen.');
            } finally {
                this.deleting = false;
            }
        },

        statusLabel(s) {
            return { neu: 'Neu', ok: 'Ok', validierung: 'Validierung' }[s] ?? s;
        },

        // ----- Hilfsfunktionen ---------------------------------------------
        adresseAnzeige(ort) {
            const adresse = [ort.strasse_aktuell, ort.hausnummer_aktuell].filter(Boolean).join(' ');
            return ort.beschreibung ? adresse + ' (' + wikiKlartext(ort.beschreibung) + ')' : adresse;
        },

        koordinatenAnzeige(ort) {
            if (!ort.lat || !ort.lon) return '–';
            return parseFloat(ort.lat).toFixed(5) + ', ' + parseFloat(ort.lon).toFixed(5);
        },

        // ----- Karten-Methoden ---------------------------------------------

        _mapCenter() {
            // Mittelpunkt aus vorhandenen Orten berechnen, sonst Fallback
            const mitKoords = this.orte.filter(o => o.lat && o.lon);
            if (mitKoords.length > 0) {
                const lat = mitKoords.reduce((s, o) => s + parseFloat(o.lat), 0) / mitKoords.length;
                const lon = mitKoords.reduce((s, o) => s + parseFloat(o.lon), 0) / mitKoords.length;
                return [lat, lon];
            }
            return [52.13, 11.62]; // Fallback
        },

        openMapPreview(ort) {
            if (!ort.lat || !ort.lon) return;
            this.mapPreview = {
                open:    true,
                lat:     ort.lat,
                lon:     ort.lon,
                adresse: this.adresseAnzeige(ort) || 'Standort',
            };
            this.$nextTick(() => {
                if (_listMap) { _listMap.remove(); _listMap = null; }
                _listMap = L.map('map-preview').setView([ort.lat, ort.lon], 17);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
                }).addTo(_listMap);
                L.marker([ort.lat, ort.lon]).addTo(_listMap);
            });
        },

        closeMapPreview() {
            this.mapPreview.open = false;
            if (_listMap) { _listMap.remove(); _listMap = null; }
        },

        // ----- Fotos am Verlegeort -----------------------------------------
        async ladeFotos() {
            if (!this.editId) return;
            this.fotosLaden = true;
            try {
                this.fotos = await api.get('/verlegeorte/' + this.editId + '/fotos');
            } catch (e) {
                this.fotoFehler = e.message || 'Fotos konnten nicht geladen werden.';
            } finally {
                this.fotosLaden = false;
            }
        },

        // Mehrere Dateien auf einmal möglich
        async fotosHochladen(event) {
            const dateien = Array.from(event.target.files || []);
            if (!dateien.length) return;
            this.fotoNeu.laufend = true;
            this.fotoFehler = null;
            let ok = 0;
            for (const datei of dateien) {
                try {
                    const fd = new FormData();
                    fd.append('foto', datei);
                    fd.append('typ', this.fotoNeu.typ);
                    fd.append('beschreibung', this.fotoNeu.beschreibung);
                    fd.append('foto_eigenes', this.fotoNeu.foto_eigenes ? '1' : '0');
                    await api.upload('/verlegeorte/' + this.editId + '/fotos', fd);
                    ok++;
                } catch (e) {
                    this.fotoFehler = datei.name + ': ' + (e.message || 'Upload fehlgeschlagen.');
                }
            }
            event.target.value = '';
            this.fotoNeu.laufend = false;
            this.fotoNeu.beschreibung = '';
            if (ok) Alpine.store('notify').success(ok === 1 ? 'Foto hochgeladen.' : ok + ' Fotos hochgeladen.');
            await this.ladeFotos();
        },

        async fotoAusCommons() {
            const eingabe = this.commonsNeu.eingabe.trim();
            if (!eingabe) return;
            this.commonsNeu.laufend = true;
            this.fotoFehler = null;
            try {
                await api.post('/verlegeorte/' + this.editId + '/fotos/commons', {
                    commons_datei: eingabe,
                    typ:           this.fotoNeu.typ,
                    beschreibung:  this.fotoNeu.beschreibung,
                    herunterladen: this.commonsNeu.herunterladen,
                });
                this.commonsNeu.eingabe = '';
                this.fotoNeu.beschreibung = '';
                Alpine.store('notify').success('Commons-Foto hinzugefügt.');
                await this.ladeFotos();
            } catch (e) {
                this.fotoFehler = e.message || 'Commons-Foto konnte nicht hinzugefügt werden.';
            } finally {
                this.commonsNeu.laufend = false;
            }
        },

        // Führt eine Aktion für ein Foto aus und ersetzt es in der Liste durch die Antwort
        async _fotoAktion(foto, aufruf, meldung) {
            this.fotoBusy = { ...this.fotoBusy, [foto.id]: true };
            this.fotoFehler = null;
            try {
                const neu = await aufruf();
                if (neu && neu.id) {
                    this.fotos = this.fotos.map(f => f.id === neu.id ? { ...f, ...neu } : f);
                }
                if (meldung) Alpine.store('notify').success(meldung);
                // z. B. „Rahmen von N Zuschnitten passen nicht mehr …“ nach dem Ersetzen der Datei: stehen lassen
                if (neu && neu.hinweis) this.fotoFehler = neu.hinweis;
                return neu;
            } catch (e) {
                this.fotoFehler = e.message || 'Aktion fehlgeschlagen.';
                return null;
            } finally {
                const busy = { ...this.fotoBusy };
                delete busy[foto.id];
                this.fotoBusy = busy;
            }
        },

        fotoFeldSpeichern(foto, feld, wert) {
            return this._fotoAktion(foto, () => api.put('/verlegeort-fotos/' + foto.id, { [feld]: wert }));
        },

        async fotoCommonsSpeichern(foto, eingabe) {
            const neu = await this.fotoFeldSpeichern(foto, 'wikimedia_commons', eingabe);
            const v = { ...this.fotoVergleich };
            delete v[foto.id];
            this.fotoVergleich = v;
            if (!neu) await this.ladeFotos();   // Eingabe auf gespeicherten Stand zurücksetzen
        },

        async fotoHauptbild(foto) {
            await this._fotoAktion(foto, () => api.put('/verlegeort-fotos/' + foto.id, { hauptbild: true }), 'Hauptbild gesetzt.');
            await this.ladeFotos();
        },

        async fotoDateiHochladen(foto, event) {
            const datei = event.target.files?.[0];
            if (!datei) return;
            const fd = new FormData();
            fd.append('foto', datei);
            await this._fotoAktion(foto, () => api.upload('/verlegeort-fotos/' + foto.id + '/upload', fd), 'Datei hochgeladen.');
            event.target.value = '';
            if (foto.wikimedia_commons) this.fotoVergleichen(foto);
        },

        // Zuschnitt-Editor des Verlegeorts öffnen, dieses Foto vorgewählt
        steineExtrahieren(foto) {
            this.modalVerlassen(() => { location.hash = 'erfassung/ort/' + foto.verlegeort_id + '/' + foto.id; });
        },

        async fotoDrehen(foto, grad) {
            const neu = await this._fotoAktion(foto, () => api.post('/verlegeort-fotos/' + foto.id + '/drehen', { grad }));
            if (neu && foto.wikimedia_commons && this.fotoVergleich[foto.id]) this.fotoVergleichen(neu);
        },

        // Zuschnitt-Dialog für die lokale Datei; ersetzt sie durch den Ausschnitt
        fotoZuschneiden(foto) {
            if (!foto.foto_pfad) return;
            const typ = this.fotoTypen.find(t => t.wert === foto.typ)?.label || '';
            Alpine.store('bildZuschnitt').oeffnen({
                url: this.fotoBildUrl(foto),
                titel: [typ, foto.beschreibung].filter(Boolean).join(' – '),
                speichern: async (ausschnitt) => {
                    const neu = await api.post('/verlegeort-fotos/' + foto.id + '/zuschneiden', ausschnitt);
                    this.fotos = this.fotos.map(f => f.id === neu.id ? { ...f, ...neu } : f);
                    Alpine.store('notify').success('Foto zugeschnitten.');
                    if (neu.wikimedia_commons && this.fotoVergleich[neu.id]) this.fotoVergleichen(neu);
                },
            });
        },

        async fotoCommonsImport(foto) {
            const neu = await this._fotoAktion(foto, () => api.post('/verlegeort-fotos/' + foto.id + '/commons-import', {}), 'Bild von Commons heruntergeladen.');
            if (neu) this.fotoVergleichen(neu);
        },

        // Vollbild von Commons zurückholen (nur Commons → lokal, Lizenz und Rahmen bleiben; Frist beginnt neu)
        async fotoVollbildHolen(foto) {
            const neu = await this._fotoAktion(foto, () => api.post('/verlegeort-fotos/' + foto.id + '/arbeitskopie', {}),
                'Vollbild von Commons geholt.');
            if (neu && this.fotoVergleich[neu.id]) this.fotoVergleichen(neu);
        },

        fotoDateiLoeschen(foto) {
            return this._fotoAktion(foto, () => api.delete('/verlegeort-fotos/' + foto.id + '/datei'), 'Lokale Datei entfernt.');
        },

        async fotoLoeschen(foto) {
            const ok = await this._fotoAktion(foto, async () => { await api.delete('/verlegeort-fotos/' + foto.id); return true; }, 'Foto gelöscht.');
            this.fotoLoeschenId = null;
            if (ok) await this.ladeFotos();
        },

        async fotoVergleichen(foto) {
            this.fotoVergleich = { ...this.fotoVergleich, [foto.id]: { laden: true, ergebnis: null, fehler: null } };
            let eintrag;
            try {
                eintrag = { laden: false, ergebnis: await api.get('/verlegeort-fotos/' + foto.id + '/vergleich'), fehler: null };
            } catch (e) {
                eintrag = { laden: false, ergebnis: null, fehler: e.message || 'Vergleich fehlgeschlagen.' };
            }
            this.fotoVergleich = { ...this.fotoVergleich, [foto.id]: eintrag };
        },

        // Ohne groesse: Original (Link, Zuschnitt); mit groesse: Vorschaubild (320/800)
        fotoBildUrl(foto, groesse = null) {
            if (foto.foto_pfad) {
                return bildVorschau('ortfoto', foto.id, foto.foto_pfad, groesse || 'original');
            }
            if (foto.wikimedia_commons) {
                return 'https://commons.wikimedia.org/wiki/Special:FilePath/' + encodeURIComponent(this._commonsDekodiert(foto.wikimedia_commons)) + '?width=400';
            }
            return null;
        },

        commonsAbgleichOeffnen(foto) {
            Alpine.store('commonsAbgleich').oeffnen('verlegeort-foto', foto.id, {
                nachUebernahme: () => this.ladeFotos(),
            });
        },

        // Ziel beim Klick aufs Galeriebild: lokales Original, sonst die Dateiseite auf Commons
        fotoLinkUrl(foto) {
            if (foto.foto_pfad) return this.fotoBildUrl(foto);
            return foto.wikimedia_commons ? this.commonsSeite(foto.wikimedia_commons) : null;
        },

        commonsSeite(datei) {
            return 'https://commons.wikimedia.org/wiki/File:' + encodeURIComponent(this._commonsDekodiert(datei));
        },

        // Manche Dateinamen sind URL-kodiert gespeichert (Stra%C3%9Fe) – vor dem Kodieren dekodieren
        _commonsDekodiert(datei) {
            try { return decodeURIComponent(datei || ''); } catch { return datei || ''; }
        },

        // Abstand der EXIF-Position zum Verlegeort in Metern (null, wenn unbekannt)
        fotoGpsAbstand(foto) {
            const lat1 = parseFloat(foto.lat), lon1 = parseFloat(foto.lon);
            const lat2 = parseFloat(this.form.lat), lon2 = parseFloat(this.form.lon);
            if ([lat1, lon1, lat2, lon2].some(isNaN)) return null;
            const r = 6371000, rad = Math.PI / 180;
            const dLat = (lat2 - lat1) * rad, dLon = (lon2 - lon1) * rad;
            const a = Math.sin(dLat / 2) ** 2 + Math.cos(lat1 * rad) * Math.cos(lat2 * rad) * Math.sin(dLon / 2) ** 2;
            return Math.round(2 * r * Math.asin(Math.sqrt(a)));
        },

        fotoDatum(foto) {
            if (!foto.aufnahme_datum) return null;
            const d = new Date(foto.aufnahme_datum.replace(' ', 'T'));
            return isNaN(d) ? foto.aufnahme_datum : d.toLocaleDateString('de-DE');
        },

        initEditMap() {
            if (_editMap) { _editMap.remove(); _editMap = null; _editMarker = null; }
            const hasCoords = this.form.lat !== '' && this.form.lon !== '';
            const lat  = hasCoords ? parseFloat(this.form.lat) : this._mapCenter()[0];
            const lon  = hasCoords ? parseFloat(this.form.lon) : this._mapCenter()[1];
            const zoom = hasCoords ? 17 : 13;

            _editMap = L.map('map-edit').setView([lat, lon], zoom);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            }).addTo(_editMap);

            if (hasCoords) {
                _editMarker = L.marker([lat, lon], { draggable: true }).addTo(_editMap);
                _editMarker.on('dragend', (e) => {
                    const pos = e.target.getLatLng();
                    this.form.lat = pos.lat.toFixed(8);
                    this.form.lon = pos.lng.toFixed(8);
                });
            }

            _editMap.on('click', (e) => {
                this.form.lat = e.latlng.lat.toFixed(8);
                this.form.lon = e.latlng.lng.toFixed(8);
                if (_editMarker) {
                    _editMarker.setLatLng(e.latlng);
                } else {
                    _editMarker = L.marker(e.latlng, { draggable: true }).addTo(_editMap);
                    _editMarker.on('dragend', (ev) => {
                        const pos = ev.target.getLatLng();
                        this.form.lat = pos.lat.toFixed(8);
                        this.form.lon = pos.lng.toFixed(8);
                    });
                }
            });
        },

        updateEditMapMarker() {
            if (!_editMap) return;
            const lat = parseFloat(this.form.lat);
            const lon = parseFloat(this.form.lon);
            if (isNaN(lat) || isNaN(lon)) return;
            if (_editMarker) {
                _editMarker.setLatLng([lat, lon]);
            } else {
                _editMarker = L.marker([lat, lon], { draggable: true }).addTo(_editMap);
                _editMarker.on('dragend', (e) => {
                    const pos = e.target.getLatLng();
                    this.form.lat = pos.lat.toFixed(8);
                    this.form.lon = pos.lng.toFixed(8);
                });
            }
            _editMap.setView([lat, lon], 17);
        },
    }));
});
