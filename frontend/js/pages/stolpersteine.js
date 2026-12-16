// Leaflet-Instanz für den Koordinaten-Override-Editor (außerhalb von Alpine)
let _steinMap    = null;
let _steinMarker = null;

// Standardfilter der Liste (alle Felder, die gemerkt werden)
const STEIN_FILTER = { name: '', ort: '', stadtteil: '', status: '', zustand: '', foto_status: '', typ: '', person_id: null, verlegeort_id: null, navHinweis: '' };

// Leeres Formular (Stein und Schwelle teilen sich den Datensatz)
function steinFormLeer() {
    return {
        typ: 'stein', person_id: null, verlegeort_id: null, verlegedatum: '',
        bezeichnung: '', beschreibung: '', wikipedia_name: '', anzahl_personen: '', raster_breite: '',
        inschrift: '', hinweis: '', status: 'neu', zustand: 'verfuegbar',
        wikidata_id_stein: '', osm_id: '', foto_pfad: '',
        wikimedia_commons: '', wikimedia_commons_eingabe: '',
        foto_lizenz_autor: '', foto_lizenz_name: '', foto_lizenz_url: '',
        foto_eigenes: false, pos_x: null, pos_y: null,
        lat_override: '', lon_override: '',
    };
}

document.addEventListener('alpine:init', () => {
    Alpine.data('stolpersteinePage', () => ({
        ...ungespeichertMixin(),

        // ----- Liste -------------------------------------------------------
        steine: [],
        loading: false,
        error: null,

        // ----- Filter ------------------------------------------------------
        filter: filterSpeicher.laden('stolpersteine', STEIN_FILTER),

        // Filter-Lookups (ort: Freitext, schlägt Straßen vor)
        ortLookup:       { query: '', ergebnisse: [], offen: false, loading: false },
        stadtteilLookup: { query: '', ergebnisse: [], offen: false, loading: false },

        // ----- Modal -------------------------------------------------------
        modalOpen: false,
        modalMode: 'create',   // 'create' | 'edit'
        saving: false,
        formError: null,
        editId: null,

        form: steinFormLeer(),

        // ----- Stolperschwelle: Personen, an die sie erinnert -------------
        // Im Bearbeiten-Modus sofort auf dem Server gespeichert, beim Anlegen gepuffert
        schwellePersonen: [],          // [{ person_id, titel, vorname, nachname, geburtsname, status, bemerkung }]
        schwelleLookup: { query: '', loading: false, ergebnisse: [], offen: false },
        schwelleNeu: { offen: false, vorname: '', nachname: '', fehler: null },
        schwelleBusy: false,

        // Anzeige-Objekt für die gewählte Person
        personDisplay: null,      // { id, vorname, nachname }
        personLookup: { query: '', loading: false, ergebnisse: [], offen: false },

        // Anzeige-Objekt für den gewählten Verlegeort
        verlegeortDisplay: null,  // { id, strasse, hausnummer, stadtteil, plz }
        verlegeortLookup: { query: '', loading: false, ergebnisse: [], offen: false },

        // Raster des gewählten Verlegeorts
        verlegeortGrid: { n: null, m: null },   // Spalten × Zeilen
        rasterPositionen: [],                    // [{pos_x, pos_y, vorname, nachname, id}] der anderen Steine

        // ----- Foto --------------------------------------------------------
        fotoLaden: false,
        fotoFehler: null,
        fotoDateiAusstehend: null,        // File-Objekt im Create-Modus
        fotoPreviewUrl: null,             // lokale Objekt-URL für Preview
        commonsImportAusstehend: false,   // Commons-Import im Create-Modus angefordert
        fotoVergleich: null,              // null | { identisch, hash_lokal, hash_commons }
        fotoVergleichLaden: false,

        // ----- Löschen -----------------------------------------------------
        deleteId: null,
        deleteConfirmOpen: false,
        deleteSteinName: '',
        deleting: false,

        // ----- Initialisierung ---------------------------------------------
        async init() {
            const nf = Alpine.store('navFilter');
            const nav = nf.page === 'stolpersteine' ? nf.consume() : null;

            // Sprung von Person/Verlegeort: nur dieser Filter, gemerkte Filter verwerfen
            if (nav && (nav.filter.person_id || nav.filter.verlegeort_id)) {
                this.filter = { ...STEIN_FILTER,
                    person_id:     nav.filter.person_id     ?? null,
                    verlegeort_id: nav.filter.verlegeort_id ?? null,
                    navHinweis:    nav.filter.navHinweis    ?? '' };
            }
            this._lookupsAusFilter();
            this.$watch('filter', f => filterSpeicher.speichern('stolpersteine', f));
            await this.load();

            if (nav?.openEditId) {
                let stein = this.steine.find(s => s.id === nav.openEditId);
                if (!stein && filterSpeicher.aktiv(this.filter, STEIN_FILTER)) {
                    // Gemerkter Filter blendet das Ziel aus → Filter aufheben
                    this.filter = { ...STEIN_FILTER };
                    this._lookupsAusFilter();
                    await this.load();
                    stein = this.steine.find(s => s.id === nav.openEditId);
                }
                if (stein) this.openEdit(stein);
            }
        },

        // ----- Liste laden -------------------------------------------------
        async load() {
            this.loading = true;
            this.error   = null;
            try {
                const params = new URLSearchParams();
                if (this.filter.name)         params.set('name',          this.filter.name);
                if (this.filter.ort)          params.set('ort',           this.filter.ort);
                if (this.filter.stadtteil)    params.set('stadtteil',     this.filter.stadtteil);
                if (this.filter.status)       params.set('status',        this.filter.status);
                if (this.filter.zustand)      params.set('zustand',       this.filter.zustand);
                if (this.filter.foto_status)  params.set('foto_status',   this.filter.foto_status);
                if (this.filter.typ)          params.set('typ',           this.filter.typ);
                if (this.filter.person_id)    params.set('person_id',     this.filter.person_id);
                if (this.filter.verlegeort_id) params.set('verlegeort_id', this.filter.verlegeort_id);
                const qs = params.toString() ? '?' + params.toString() : '';
                this.steine = await api.get('/stolpersteine' + qs);
            } catch (e) {
                this.error = e.message || 'Stolpersteine konnten nicht geladen werden.';
            } finally {
                this.loading = false;
            }
        },

        resetFilter() {
            this.filter = { ...STEIN_FILTER };
            this._lookupsAusFilter();
            this.load();
        },

        // Eingabefelder der Lookups aus dem (gemerkten) Filter befüllen
        _lookupsAusFilter() {
            this.ortLookup       = { query: this.filter.ort       || '', ergebnisse: [], offen: false, loading: false };
            this.stadtteilLookup = { query: this.filter.stadtteil || '', ergebnisse: [], offen: false, loading: false };
        },

        // Verlegeort-Filter wieder lösen (nur der Sprung aus Person/Ort)
        navFilterAufheben() {
            this.filter.person_id     = null;
            this.filter.verlegeort_id = null;
            this.filter.navHinweis    = '';
            this.load();
        },

        // ----- Filter-Lookups ----------------------------------------------
        // Freitext über Straße, Hausnummer, Beschreibung, hist. Bemerkung – filtert sofort,
        // schlägt zusätzlich Straßennamen vor (nur solange ein einzelnes Wort/Straßenteil getippt wird)
        async ortFilterSuchen() {
            const q = this.ortLookup.query.trim();
            this.filter.ort = q;
            this.load();
            if (q.length < 2 || /\d/.test(q)) {
                this.ortLookup.ergebnisse = [];
                this.ortLookup.offen      = false;
                return;
            }
            this.ortLookup.loading = true;
            try {
                const result = await api.get('/adressen/strassen?q=' + encodeURIComponent(q));
                this.ortLookup.ergebnisse = result.map(s => s.name);
                this.ortLookup.offen = this.ortLookup.ergebnisse.length > 0;
            } catch {
                this.ortLookup.ergebnisse = [];
            } finally {
                this.ortLookup.loading = false;
            }
        },

        ortFilterWaehlen(name) {
            this.ortLookup.query = name;
            this.filter.ort      = name;
            this.ortLookup.offen = false;
            this.load();
        },

        async stadtteilFilterSuchen() {
            const q = this.stadtteilLookup.query.trim();
            this.filter.stadtteil = q;
            if (q.length < 2) {
                this.stadtteilLookup.ergebnisse = [];
                this.stadtteilLookup.offen      = false;
                this.load();
                return;
            }
            this.stadtteilLookup.loading = true;
            try {
                this.stadtteilLookup.ergebnisse = await api.get('/adressen/stadtteile?q=' + encodeURIComponent(q));
                this.stadtteilLookup.offen = this.stadtteilLookup.ergebnisse.length > 0;
            } catch {
                this.stadtteilLookup.ergebnisse = [];
            } finally {
                this.stadtteilLookup.loading = false;
            }
        },

        stadtteilFilterWaehlen(name) {
            this.stadtteilLookup.query  = name;
            this.filter.stadtteil       = name;
            this.stadtteilLookup.offen  = false;
            this.load();
        },

        // ----- Modal öffnen ------------------------------------------------
        openCreate() {
            this.formError                = null;
            this.fotoFehler               = null;
            this.fotoDateiAusstehend      = null;
            this.commonsImportAusstehend  = false;
            if (this.fotoPreviewUrl) { URL.revokeObjectURL(this.fotoPreviewUrl); }
            this.fotoPreviewUrl           = null;
            this.modalMode                = 'create';
            this.editId                   = null;
            this.form             = steinFormLeer();
            this.schwellePersonen  = [];
            this._schwelleLookupReset();
            this.personDisplay     = null;
            this.verlegeortDisplay = null;
            this.verlegeortGrid    = { n: null, m: null };
            this.rasterPositionen  = [];
            if (_steinMap) { _steinMap.remove(); _steinMap = null; _steinMarker = null; }
            this._resetPersonLookup();
            this._resetVerlegeortLookup();
            this.ausgangsstandMerken();
            this.modalOpen = true;
        },

        async openEdit(stein) {
            // Listendaten können veraltet sein (z. B. Raster in anderem Fenster geändert) → frisch laden
            try {
                const frisch = await api.get('/stolpersteine/' + stein.id);
                stein = { ...stein, ...frisch };
                const i = this.steine.findIndex(s => s.id === stein.id);
                if (i >= 0) this.steine[i] = { ...this.steine[i], ...frisch };
            } catch {
                // Fallback: mit den Listendaten weiterarbeiten
            }
            this.formError       = null;
            this.fotoFehler      = null;
            this.fotoVergleich   = null;
            this.modalMode       = 'edit';
            this.editId          = stein.id;
            this.form = {
                typ:                       stein.typ                   ?? 'stein',
                person_id:                 stein.person_id,
                bezeichnung:               stein.bezeichnung           ?? '',
                beschreibung:              stein.beschreibung          ?? '',
                wikipedia_name:            stein.wikipedia_name        ?? '',
                anzahl_personen:           stein.anzahl_personen       ?? '',
                raster_breite:             stein.raster_breite         ?? '',
                verlegeort_id:             stein.verlegeort_id,
                verlegedatum:              stein.verlegedatum          ?? '',
                inschrift:                 stein.inschrift             ?? '',
                hinweis:                   stein.hinweis               ?? '',
                status:                    stein.status                ?? 'neu',
                zustand:                   stein.zustand               ?? 'verfuegbar',
                wikidata_id_stein:         stein.wikidata_id_stein     ?? '',
                osm_id:                    stein.osm_id                ?? '',
                foto_pfad:                 stein.foto_pfad             ?? '',
                wikimedia_commons:         stein.wikimedia_commons     ?? '',
                wikimedia_commons_eingabe: stein.wikimedia_commons     ?? '',
                foto_lizenz_autor:         stein.foto_lizenz_autor     ?? '',
                foto_lizenz_name:          stein.foto_lizenz_name      ?? '',
                foto_lizenz_url:           stein.foto_lizenz_url       ?? '',
                foto_eigenes:              stein.foto_eigenes           == 1,
                pos_x:                     stein.pos_x                  ?? null,
                pos_y:                     stein.pos_y                  ?? null,
                lat_override:              stein.lat_override            ?? '',
                lon_override:              stein.lon_override            ?? '',
            };
            this._steinVerlegeortLat = stein.verlegeort_lat ?? null;
            this._steinVerlegeortLon = stein.verlegeort_lon ?? null;
            this.personDisplay = stein.person_id ? {
                id:       stein.person_id,
                vorname:  stein.vorname  || '',
                nachname: stein.nachname || '',
                status:   stein.person_status || '',
            } : null;
            this.schwellePersonen = [...(stein.personen || [])];
            this._schwelleLookupReset();
            this.verlegeortDisplay = {
                id:         stein.verlegeort_id,
                strasse:    stein.strasse_aktuell    || '',
                hausnummer: stein.hausnummer_aktuell || '',
                beschreibung: stein.verlegeort_beschreibung || '',
                stadtteil:  stein.stadtteil          || '',
                status:     stein.verlegeort_status  || '',
            };
            this.verlegeortGrid = {
                n: stein.grid_n ? parseInt(stein.grid_n) : null,
                m: stein.grid_m ? parseInt(stein.grid_m) : null,
            };
            if (this.verlegeortGrid.n && this.verlegeortGrid.m) {
                this._rasterPositionenLaden(stein.verlegeort_id, stein.id);
            }
            this._resetPersonLookup();
            this._resetVerlegeortLookup();
            this.ausgangsstandMerken();
            this.modalOpen = true;
            this.$nextTick(() => {
                this.initSteinMap();
                if (stein.wikimedia_commons) this.fotoVergleichen();
            });
        },

        closeModal() {
            this.modalOpen = false;
            if (_steinMap) { _steinMap.remove(); _steinMap = null; _steinMarker = null; }
        },

        // ----- Person-Lookup -----------------------------------------------
        _resetPersonLookup() {
            this.personLookup = { query: '', loading: false, ergebnisse: [], offen: false };
        },

        async personSuchen() {
            const q = this.personLookup.query.trim();
            if (q.length < 2) {
                this.personLookup.ergebnisse = [];
                this.personLookup.offen      = false;
                return;
            }
            this.personLookup.loading = true;
            try {
                this.personLookup.ergebnisse = await api.get('/personen?name=' + encodeURIComponent(q));
                this.personLookup.offen = true;
            } catch {
                this.personLookup.ergebnisse = [];
            } finally {
                this.personLookup.loading = false;
            }
        },

        personWaehlen(person) {
            this.form.person_id = person.id;
            this.personDisplay  = {
                id:       person.id,
                vorname:  person.vorname  || '',
                nachname: person.nachname || '',
                status:   person.status   || '',
            };
            this._resetPersonLookup();
        },

        personZuruecksetzen() {
            this.form.person_id = null;
            this.personDisplay  = null;
            this._resetPersonLookup();
            this.$nextTick(() => document.getElementById('st-person-lookup')?.focus());
        },

        // ----- Verlegeort-Lookup -------------------------------------------
        _resetVerlegeortLookup() {
            this.verlegeortLookup = { query: '', loading: false, ergebnisse: [], offen: false };
        },

        async verlegeortSuchen() {
            const q = this.verlegeortLookup.query.trim();
            if (q.length < 2) {
                this.verlegeortLookup.ergebnisse = [];
                this.verlegeortLookup.offen      = false;
                return;
            }
            this.verlegeortLookup.loading = true;
            try {
                this.verlegeortLookup.ergebnisse = await api.get('/verlegeorte?q=' + encodeURIComponent(q));
                this.verlegeortLookup.offen = true;
            } catch {
                this.verlegeortLookup.ergebnisse = [];
            } finally {
                this.verlegeortLookup.loading = false;
            }
        },

        verlegeortWaehlen(ort) {
            this.form.verlegeort_id  = ort.id;
            this.form.pos_x          = null;
            this.form.pos_y          = null;
            this.verlegeortDisplay   = {
                id:         ort.id,
                strasse:    ort.strasse_aktuell    || '',
                hausnummer: ort.hausnummer_aktuell || '',
                beschreibung: ort.beschreibung     || '',
                stadtteil:  ort.stadtteil          || '',
                plz:        ort.plz_aktuell        || '',
                status:     ort.status             || '',
            };
            this.verlegeortGrid = {
                n: ort.grid_n ? parseInt(ort.grid_n) : null,
                m: ort.grid_m ? parseInt(ort.grid_m) : null,
            };
            if (this.verlegeortGrid.n && this.verlegeortGrid.m) {
                this._rasterPositionenLaden(ort.id, this.editId);
            } else {
                this.rasterPositionen = [];
            }
            this._resetVerlegeortLookup();
        },

        verlegeortZuruecksetzen() {
            this.form.verlegeort_id = null;
            this.form.pos_x         = null;
            this.form.pos_y         = null;
            this.verlegeortDisplay  = null;
            this.verlegeortGrid     = { n: null, m: null };
            this.rasterPositionen   = [];
            this._resetVerlegeortLookup();
            this.$nextTick(() => document.getElementById('st-ort-lookup')?.focus());
        },

        // ----- Raster-Positionen laden -------------------------------------
        async _rasterPositionenLaden(verlegeortId, ausgeschlossenId) {
            try {
                const steine = await api.get('/stolpersteine?verlegeort_id=' + verlegeortId);
                this.rasterPositionen = steine
                    .filter(s => s.id !== ausgeschlossenId && s.pos_x != null && s.pos_y != null)
                    .map(s => ({
                        id:       s.id,
                        pos_x:    parseInt(s.pos_x),
                        pos_y:    parseInt(s.pos_y),
                        breite:   Lageplan.zellen({ schwelle: istSchwelle(s), breite: s.raster_breite }),
                        name:     steinName(s),
                    }));
            } catch {
                this.rasterPositionen = [];
            }
        },

        // Breite des bearbeiteten Eintrags in Rasterzellen (Schwelle: mehrere Zellen ab pos_x)
        eigeneBreite() {
            return Lageplan.zellen({ schwelle: this.form.typ === 'schwelle', breite: this.form.raster_breite });
        },

        zelleBelegt(z) {
            return this.rasterPositionen.find(p => p.pos_y == z.zeile && z.spalte >= p.pos_x && z.spalte < p.pos_x + (p.breite || 1)) || null;
        },

        zelleGewaehlt(z) {
            return this.form.pos_y == z.zeile && z.spalte >= this.form.pos_x && z.spalte < +this.form.pos_x + this.eigeneBreite();
        },

        rasterZelleWaehlen(x, y) {
            // Zweites Klicken auf die Auswahl hebt sie auf; eine Schwelle beginnt in der gewählten Spalte
            if (this.zelleGewaehlt({ spalte: x, zeile: y })) {
                this.form.pos_x = null;
                this.form.pos_y = null;
            } else {
                this.form.pos_x = x;
                this.form.pos_y = y;
            }
        },

        // ----- Speichern ---------------------------------------------------
        async save() {
            const schwelle = this.form.typ === 'schwelle';
            if (!schwelle && !this.form.person_id) {
                this.formError = 'Bitte eine Person auswählen.';
                return;
            }
            if (schwelle && !this.form.bezeichnung.trim()) {
                this.formError = 'Bitte eine Bezeichnung für die Stolperschwelle eingeben.';
                return;
            }
            if (!this.form.verlegeort_id) {
                this.formError = 'Bitte einen Verlegeort auswählen.';
                return;
            }
            this.saving    = true;
            this.formError = null;
            try {
                const payload = {
                    typ:               this.form.typ,
                    person_id:         schwelle ? null : this.form.person_id,
                    bezeichnung:       schwelle ? this.form.bezeichnung.trim() : null,
                    beschreibung:      schwelle ? (this.form.beschreibung || null) : null,
                    wikipedia_name:    schwelle ? (this.form.wikipedia_name.trim() || null) : null,
                    anzahl_personen:   schwelle && this.form.anzahl_personen !== '' && this.form.anzahl_personen != null
                                           ? parseInt(this.form.anzahl_personen) : null,
                    raster_breite:     schwelle && this.form.raster_breite !== '' && this.form.raster_breite != null
                                           ? parseInt(this.form.raster_breite) : null,
                    verlegeort_id:     this.form.verlegeort_id,
                    verlegedatum:      this.form.verlegedatum      || null,
                    inschrift:         this.form.inschrift          || null,
                    hinweis:           this.form.hinweis            || null,
                    status:            this.form.status,
                    zustand:           this.form.zustand,
                    wikidata_id_stein: this.form.wikidata_id_stein  || null,
                    osm_id:            this.form.osm_id             ? parseInt(this.form.osm_id) : null,
                    foto_pfad:         this.form.foto_pfad          || null,
                    wikimedia_commons: this.form.wikimedia_commons  || null,
                    foto_eigenes:      this.form.foto_eigenes        ? 1 : 0,
                    pos_x:             this.form.pos_x != null       ? parseInt(this.form.pos_x) : null,
                    pos_y:             this.form.pos_y != null       ? parseInt(this.form.pos_y) : null,
                    lat_override:      this.form.lat_override !== ''  ? parseFloat(this.form.lat_override) : null,
                    lon_override:      this.form.lon_override !== ''  ? parseFloat(this.form.lon_override) : null,
                };
                if (this.modalMode === 'create') {
                    const neu = await api.post('/stolpersteine', payload);
                    this.editId = neu.id;
                    if (schwelle) {
                        for (const p of this.schwellePersonen) {
                            await api.post('/stolpersteine/' + neu.id + '/personen', { person_id: p.person_id, bemerkung: p.bemerkung || null });
                        }
                    }
                    if (this.fotoDateiAusstehend) {
                        await this._uploadDatei(this.fotoDateiAusstehend);
                        this.fotoDateiAusstehend = null;
                        if (this.fotoPreviewUrl) { URL.revokeObjectURL(this.fotoPreviewUrl); this.fotoPreviewUrl = null; }
                    } else if (this.commonsImportAusstehend) {
                        this.commonsImportAusstehend = false;
                        await this.commonsImportieren();
                    }
                    Alpine.store('notify').success(schwelle ? 'Stolperschwelle angelegt.' : 'Stolperstein angelegt.');
                } else {
                    await api.put('/stolpersteine/' + this.editId, payload);
                    Alpine.store('notify').success(schwelle ? 'Stolperschwelle gespeichert.' : 'Stolperstein gespeichert.');
                }
                this.modalOpen = false;
                await this.load();
            } catch (e) {
                this.formError = e.message || 'Speichern fehlgeschlagen.';
            } finally {
                this.saving = false;
            }
        },

        // ----- Typ und Personen der Stolperschwelle ------------------------
        typWaehlen(typ) {
            if (typ === this.form.typ) return;
            if (typ === 'stein' && this.schwellePersonen.length > 0) {
                this.formError = 'Die Schwelle nennt noch Personen. Bitte zuerst die Verknüpfungen lösen.';
                return;
            }
            this.formError = null;
            this.form.typ  = typ;
        },

        _schwelleLookupReset() {
            this.schwelleLookup = { query: '', loading: false, ergebnisse: [], offen: false };
            this.schwelleNeu    = { offen: false, vorname: '', nachname: '', fehler: null };
        },

        async schwellePersonSuchen() {
            const q = this.schwelleLookup.query.trim();
            if (q.length < 2) { this.schwelleLookup.ergebnisse = []; this.schwelleLookup.offen = false; return; }
            this.schwelleLookup.loading = true;
            try {
                const genannt = new Set(this.schwellePersonen.map(p => Number(p.person_id)));
                this.schwelleLookup.ergebnisse = (await api.get('/personen?name=' + encodeURIComponent(q)))
                    .filter(p => !genannt.has(Number(p.id)));
                this.schwelleLookup.offen = true;
            } catch {
                this.schwelleLookup.ergebnisse = [];
            } finally {
                this.schwelleLookup.loading = false;
            }
        },

        // Server antwortet mit der vollständigen Liste; beim Anlegen wird lokal gepuffert
        async _schwelleAnfrage(anfrage, lokal) {
            if (this.editId === null) { lokal(); return; }
            this.schwelleBusy = true;
            this.formError    = null;
            try {
                this.schwellePersonen = await anfrage();
            } catch (e) {
                this.formError = e.message || 'Personen der Schwelle konnten nicht gespeichert werden.';
            } finally {
                this.schwelleBusy = false;
            }
        },

        async schwellePersonHinzufuegen(p) {
            const eintrag = { person_id: Number(p.id), titel: p.titel, vorname: p.vorname, nachname: p.nachname,
                              geburtsname: p.geburtsname, status: p.status, bemerkung: null };
            this._schwelleLookupReset();
            await this._schwelleAnfrage(
                () => api.post('/stolpersteine/' + this.editId + '/personen', { person_id: eintrag.person_id }),
                () => { this.schwellePersonen.push(eintrag); });
        },

        async schwellePersonNeu() {
            const vorname = this.schwelleNeu.vorname.trim(), nachname = this.schwelleNeu.nachname.trim();
            if (!nachname) { this.schwelleNeu.fehler = 'Nachname ist erforderlich.'; return; }
            try {
                const p = await api.post('/personen', { vorname: vorname || null, nachname });
                Alpine.store('notify').success('Person angelegt (Status „In Validierung“).');
                await this.schwellePersonHinzufuegen(p);
            } catch (e) {
                this.schwelleNeu.fehler = e.message || 'Person konnte nicht angelegt werden.';
            }
        },

        async schwellePersonEntfernen(p) {
            await this._schwelleAnfrage(
                () => api.delete('/stolpersteine/' + this.editId + '/personen/' + p.person_id),
                () => { this.schwellePersonen = this.schwellePersonen.filter(x => x.person_id !== p.person_id); });
        },

        async schwellePersonVerschieben(index, richtung) {
            const ziel = index + richtung;
            if (ziel < 0 || ziel >= this.schwellePersonen.length) return;
            const liste = [...this.schwellePersonen];
            [liste[index], liste[ziel]] = [liste[ziel], liste[index]];
            await this._schwelleAnfrage(
                () => api.put('/stolpersteine/' + this.editId + '/personen/reihenfolge', { person_ids: liste.map(x => x.person_id) }),
                () => { this.schwellePersonen = liste; });
        },

        async schwelleBemerkung(p, wert) {
            wert = (wert || '').trim() || null;
            if ((p.bemerkung || null) === wert) return;
            await this._schwelleAnfrage(
                () => api.post('/stolpersteine/' + this.editId + '/personen', { person_id: p.person_id, bemerkung: wert }),
                () => { p.bemerkung = wert; });
        },

        // ----- Foto-Upload -------------------------------------------------
        async fotoHochladen(event) {
            const file = event.target.files[0];
            if (!file) return;

            this.fotoFehler = null;
            // Ein selbst hochgeladenes Foto ist im Normalfall ein eigenes (wie beim Verlegeort-Foto);
            // sonst kann es später nicht auf Commons hochgeladen werden. Abwählbar über die Checkbox.
            this.form.foto_eigenes = true;

            // Create-Modus: Datei puffern, lokale Preview zeigen
            if (this.editId === null) {
                if (this.fotoPreviewUrl) URL.revokeObjectURL(this.fotoPreviewUrl);
                this.fotoDateiAusstehend = file;
                this.fotoPreviewUrl      = URL.createObjectURL(file);
                return;
            }

            // Edit-Modus: sofort hochladen
            await this._uploadDatei(file);
            event.target.value = '';
        },

        async _uploadDatei(file) {
            this.fotoLaden  = true;
            this.fotoFehler = null;
            try {
                const formData = new FormData();
                formData.append('foto', file);
                formData.append('foto_eigenes', this.form.foto_eigenes ? '1' : '0');

                const result = await api.upload('/stolpersteine/' + this.editId + '/foto/upload', formData);
                this.form.foto_pfad         = result.foto_pfad         ?? '';
                this.form.foto_lizenz_autor = result.foto_lizenz_autor ?? '';
                this.form.foto_lizenz_name  = result.foto_lizenz_name  ?? '';
                this.form.foto_lizenz_url   = result.foto_lizenz_url   ?? '';
                this.form.foto_eigenes      = result.foto_eigenes == 1;
                this.ausgangsstandUebernehmen('foto_pfad', 'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url', 'foto_eigenes');
                Alpine.store('notify').success('Foto hochgeladen.');
                // Vergleich neu durchführen falls Commons-Link gesetzt
                if (this.form.wikimedia_commons) this.fotoVergleichen();
            } catch (e) {
                this.fotoFehler = e.message || 'Upload fehlgeschlagen.';
            } finally {
                this.fotoLaden = false;
            }
        },

        async fotoLoeschen() {
            if (this.editId === null) {
                // Neu-Modus: gepufferte Datei verwerfen
                this.fotoDateiAusstehend = null;
                if (this.fotoPreviewUrl) { URL.revokeObjectURL(this.fotoPreviewUrl); this.fotoPreviewUrl = null; }
                return;
            }
            this.fotoLaden  = true;
            this.fotoFehler = null;
            try {
                const result = await api.delete('/stolpersteine/' + this.editId + '/foto');
                this.form.foto_pfad         = result.foto_pfad         ?? '';
                this.form.foto_lizenz_autor = result.foto_lizenz_autor ?? '';
                this.form.foto_lizenz_name  = result.foto_lizenz_name  ?? '';
                this.form.foto_lizenz_url   = result.foto_lizenz_url   ?? '';
                this.ausgangsstandUebernehmen('foto_pfad', 'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url');
                Alpine.store('notify').success('Foto entfernt.');
            } catch (e) {
                this.fotoFehler = e.message || 'Löschen fehlgeschlagen.';
            } finally {
                this.fotoLaden = false;
            }
        },

        async fotoDrehen(grad) {
            if (this.editId === null || !this.form.foto_pfad) return;
            this.fotoLaden  = true;
            this.fotoFehler = null;
            try {
                const result = await api.post('/stolpersteine/' + this.editId + '/foto/drehen', { grad });
                this.form.foto_pfad = result.foto_pfad ?? '';
                this.ausgangsstandUebernehmen('foto_pfad');
                if (this.form.wikimedia_commons) this.fotoVergleichen();
            } catch (e) {
                this.fotoFehler = e.message || 'Drehen fehlgeschlagen.';
            } finally {
                this.fotoLaden = false;
            }
        },

        // Zuschnitt-Dialog für das lokale Stein-Foto; ersetzt die Datei durch den Ausschnitt
        fotoZuschneiden() {
            if (this.editId === null || !this.form.foto_pfad) return;
            Alpine.store('bildZuschnitt').oeffnen({
                url: this.fotoUrl(this.form.foto_pfad),
                titel: [this.form.vorname, this.form.nachname].filter(Boolean).join(' '),
                speichern: async (ausschnitt) => {
                    const result = await api.post('/stolpersteine/' + this.editId + '/foto/zuschneiden', ausschnitt);
                    this.form.foto_pfad = result.foto_pfad ?? '';
                    this.ausgangsstandUebernehmen('foto_pfad');
                    Alpine.store('notify').success('Foto zugeschnitten.');
                    if (this.form.wikimedia_commons) this.fotoVergleichen();
                },
            });
        },

        // ----- Commons-Import ----------------------------------------------
        // Commons-Abgleich (Prüfsumme, Namenssuche) – setzt bei Übernahme Datei und Lizenz direkt am Stein
        commonsAbgleichOeffnen() {
            if (this.editId === null) return;
            const name = [this.form.vorname, this.form.nachname].filter(Boolean).join(' ');
            Alpine.store('commonsAbgleich').oeffnen('stein', this.editId, {
                titel: name || null,
                nachUebernahme: (neu) => {
                    this.form.wikimedia_commons         = neu.wikimedia_commons ?? '';
                    this.form.wikimedia_commons_eingabe = neu.wikimedia_commons ?? '';
                    this.form.foto_lizenz_autor = neu.foto_lizenz_autor ?? '';
                    this.form.foto_lizenz_name  = neu.foto_lizenz_name  ?? '';
                    this.form.foto_lizenz_url   = neu.foto_lizenz_url   ?? '';
                    this.ausgangsstandUebernehmen('wikimedia_commons', 'wikimedia_commons_eingabe', 'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url');
                    const s = this.steine.find(x => x.id === this.editId);
                    if (s) Object.assign(s, { wikimedia_commons: neu.wikimedia_commons });
                    if (this.form.wikimedia_commons) this.fotoVergleichen();
                },
            });
        },

        commonsEingabeNormalisieren() {
            let v = this.form.wikimedia_commons_eingabe.trim();
            if (!v) {
                this.form.wikimedia_commons = '';
                return;
            }
            // URL: letztes Segment extrahieren
            if (v.includes('/')) {
                try { v = decodeURIComponent(new URL(v).pathname.split('/').pop()); } catch { v = v.split('/').pop(); }
            }
            // "File:" / "Datei:" entfernen
            v = v.replace(/^(File|Datei):/i, '').trim();
            // Percent-Encoding auflösen, damit nie doppelt kodiert wird
            try { v = decodeURIComponent(v); } catch { /* bei ungültigem Encoding unverändernt lassen */ }
            this.form.wikimedia_commons = v;
        },

        async commonsImportieren() {
            if (!this.form.wikimedia_commons) return;
            // Create-Modus: Wunsch merken, wird nach dem Speichern ausgeführt
            if (this.editId === null) {
                this.commonsImportAusstehend = true;
                return;
            }
            this.fotoLaden  = true;
            this.fotoFehler = null;
            try {
                const result = await api.post(
                    '/stolpersteine/' + this.editId + '/foto/commons-import',
                    { commons_datei: this.form.wikimedia_commons }
                );
                this.form.foto_pfad         = result.foto_pfad         ?? '';
                this.form.wikimedia_commons = result.wikimedia_commons  ?? this.form.wikimedia_commons;
                this.form.wikimedia_commons_eingabe = this.form.wikimedia_commons;
                this.form.foto_lizenz_autor = result.foto_lizenz_autor  ?? '';
                this.form.foto_lizenz_name  = result.foto_lizenz_name   ?? '';
                this.form.foto_lizenz_url   = result.foto_lizenz_url    ?? '';
                this.form.foto_eigenes      = false;
                this.ausgangsstandUebernehmen('foto_pfad', 'wikimedia_commons', 'wikimedia_commons_eingabe', 'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url', 'foto_eigenes');
                Alpine.store('notify').success('Bild von Wikimedia Commons importiert.');
                // Nach Import: Vergleich ist bekannt identisch
                this.fotoVergleich = { identisch: true };
            } catch (e) {
                this.fotoFehler = e.message || 'Import fehlgeschlagen.';
            } finally {
                this.fotoLaden = false;
            }
        },

        // ----- Foto-Vergleich (SHA1) ----------------------------------------
        async fotoVergleichen() {
            if (!this.form.wikimedia_commons || !this.editId) return;
            this.fotoVergleichLaden = true;
            this.fotoVergleich      = null;
            try {
                this.fotoVergleich = await api.get('/stolpersteine/' + this.editId + '/foto/vergleich');
            } catch {
                // Vergleich optional – Fehler still ignorieren
            } finally {
                this.fotoVergleichLaden = false;
            }
        },

        // ----- Datum formatieren -------------------------------------------
        formatDate(iso, genauigkeit) {
            if (!iso) return '';
            const [y, m, d] = iso.split('-');
            if (genauigkeit === 'jahr')  return y;
            if (genauigkeit === 'monat') return `${m}/${y}`;
            return d ? `${d}.${m}.${y}` : iso;
        },

        // ----- Inschrift einfügen (Anführungszeichen entfernen + Großschrift konvertieren) ----
        inschriftEinfuegen(e) {
            e.preventDefault();
            let t = e.clipboardData.getData('text');
            // Führende/abschließende Anführungs- und Hochkommazeichen entfernen
            t = t.replace(/^[\u0022\u0027\u00AB\u00BB\u2018\u2019\u201A\u201B\u201C\u201D\u201E\u201F\u2039\u203A]+|[\u0022\u0027\u00AB\u00BB\u2018\u2019\u201C\u201D\u2039\u203A]+$/g, '');
            if (this._istGrossschrift(t)) {
                t = this._inschriftKonvertieren(t);
            }
            e.target.setRangeText(t, e.target.selectionStart, e.target.selectionEnd, 'end');
            this.form.inschrift = e.target.value;
        },

        // Erkennt ob Text überwiegend Großschrift ist (≥ 80 % der Buchstaben)
        _istGrossschrift(text) {
            const buchstaben = text.replace(/[^a-zA-ZäöüÄÖÜ]/g, '');
            if (buchstaben.length < 4) return false;
            const gross = buchstaben.replace(/[^A-ZÄÖÜ]/g, '').length;
            return (gross / buchstaben.length) >= 0.8;
        },

        // Konvertiert Großschrift-Inschrift in natürliche deutsche Schreibweise
        _inschriftKonvertieren(text) {
            const klein = new Set([
                'in','im','am','an','auf','aus','bei','bis','durch','für','gegen','mit',
                'nach','neben','ohne','seit','über','um','unter','von','vor','zu','zum',
                'zur','der','die','das','dem','den','des','ein','eine','einem','einen',
                'eines','und','oder','aber','auch','als','ab',
                'wohnte','lebte','arbeitete','wurde','war',
                'deportiert','ermordet','gestorben','umgekommen','geflüchtet','überlebt',
                'verhaftet','verschleppt','inhaftiert','erschossen','vergast','geflohen','emigriert',
            ]);
            // Abkürzungen, deren Punkt kein Satzende markiert
            const abkuerzungen = new Set(['geb.','ca.','jg.','nr.','str.','ges.']);

            let nachSatzEnde = true; // Textanfang gilt als Satzanfang
            return text.split('\n').map(zeile => {
                const teile = zeile.split(/(\s+)/);
                return teile.map(teil => {
                    if (/^\s+$/.test(teil)) return teil;
                    const wort = teil.toLowerCase()
                        .replace(/^geb\.$/, 'geb.')
                        .replace(/^ca\.$/, 'ca.');
                    const result = (nachSatzEnde || !klein.has(wort))
                        ? wort.charAt(0).toUpperCase() + wort.slice(1)
                        : wort;
                    // Satzende: ! oder ? immer; . nur wenn kein bekanntes Abkürzungswort
                    nachSatzEnde = /[!?]$/.test(teil) ||
                        (/\.$/.test(teil) && !abkuerzungen.has(wort));
                    return result;
                }).join('');
            }).join('\n');
        },

        // ----- Löschen -----------------------------------------------------
        openDelete(stein) {
            this.deleteId        = stein.id;
            this.deleteSteinName = steinName(stein)
                                 + ' – '
                                 + ([stein.strasse_aktuell, stein.hausnummer_aktuell].filter(Boolean).join(' ') || '?');
            this.deleteConfirmOpen = true;
        },

        closeDelete() {
            this.deleteConfirmOpen = false;
        },

        async doDelete() {
            this.deleting = true;
            try {
                await api.delete('/stolpersteine/' + this.deleteId);
                Alpine.store('notify').success('Stolperstein gelöscht.');
                this.deleteConfirmOpen = false;
                await this.load();
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Löschen fehlgeschlagen.');
            } finally {
                this.deleting = false;
            }
        },

        // ----- Hilfsfunktionen ---------------------------------------------
        personAnzeige(stein) {
            return steinName(stein) || '–';
        },

        adresseAnzeige(stein) {
            return [stein.strasse_aktuell, stein.hausnummer_aktuell].filter(Boolean).join(' ') || '–';
        },

        // Original des lokalen Steinfotos (angemeldet über die API, /uploads/ ist nicht öffentlich)
        fotoUrl(pfad) {
            return pfad && this.editId ? bildVorschau('stein', this.editId, pfad, 'original') : null;
        },

        // Vorschau des lokalen Steinfotos (Original über fotoUrl, z. B. per Klick)
        fotoVorschauUrl() {
            return this.form.foto_pfad && this.editId ? bildVorschau('stein', this.editId, this.form.foto_pfad, 800) : null;
        },

        statusLabel(s) {
            return {
                neu:         'Neu',
                validierung: 'Validierung',
                freigegeben: 'Freigegeben',
                archiviert:  'Archiviert',
                fehlerhaft:  'Fehlerhaft',
            }[s] || s;
        },

        zustandLabel(z) {
            return {
                verfuegbar:    'Verfügbar',
                stein_fehlend: 'Stein fehlend',
                kein_stein:    'Kein Stein',
                beschaedigt:   'Beschädigt',
                unleserlich:   'Unleserlich',
            }[z] || z;
        },

        // ----- Koordinaten-Override Karte ----------------------------------
        initSteinMap() {
            if (_steinMap) { _steinMap.remove(); _steinMap = null; _steinMarker = null; }
            const el = document.getElementById('map-stein-edit');
            if (!el) return;

            const hasOverride = this.form.lat_override !== '' && this.form.lon_override !== '';
            let lat, lon, zoom;
            if (hasOverride) {
                lat  = parseFloat(this.form.lat_override);
                lon  = parseFloat(this.form.lon_override);
                zoom = 18;
            } else if (this._steinVerlegeortLat && this._steinVerlegeortLon) {
                lat  = parseFloat(this._steinVerlegeortLat);
                lon  = parseFloat(this._steinVerlegeortLon);
                zoom = 18;
            } else {
                const cfg = Alpine.store('config');
                lat  = cfg.map_lat  ?? 51.5;
                lon  = cfg.map_lon  ?? 10.0;
                zoom = 13;
            }

            _steinMap = L.map('map-stein-edit').setView([lat, lon], zoom);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            }).addTo(_steinMap);

            if (hasOverride) {
                _steinMarker = L.marker([lat, lon], { draggable: true }).addTo(_steinMap);
                _steinMarker.on('dragend', (e) => {
                    const pos = e.target.getLatLng();
                    this.form.lat_override = pos.lat.toFixed(8);
                    this.form.lon_override = pos.lng.toFixed(8);
                });
            }

            _steinMap.on('click', (e) => {
                this.form.lat_override = e.latlng.lat.toFixed(8);
                this.form.lon_override = e.latlng.lng.toFixed(8);
                if (_steinMarker) {
                    _steinMarker.setLatLng(e.latlng);
                } else {
                    _steinMarker = L.marker(e.latlng, { draggable: true }).addTo(_steinMap);
                    _steinMarker.on('dragend', (ev) => {
                        const pos = ev.target.getLatLng();
                        this.form.lat_override = pos.lat.toFixed(8);
                        this.form.lon_override = pos.lng.toFixed(8);
                    });
                }
            });
        },

        updateSteinMapMarker() {
            if (!_steinMap) return;
            const lat = parseFloat(this.form.lat_override);
            const lon = parseFloat(this.form.lon_override);
            if (isNaN(lat) || isNaN(lon)) return;
            if (_steinMarker) {
                _steinMarker.setLatLng([lat, lon]);
            } else {
                _steinMarker = L.marker([lat, lon], { draggable: true }).addTo(_steinMap);
                _steinMarker.on('dragend', (e) => {
                    const pos = e.target.getLatLng();
                    this.form.lat_override = pos.lat.toFixed(8);
                    this.form.lon_override = pos.lng.toFixed(8);
                });
            }
            _steinMap.setView([lat, lon], 18);
        },

        steinOverrideLoeschen() {
            this.form.lat_override = '';
            this.form.lon_override = '';
            if (_steinMarker) { _steinMarker.remove(); _steinMarker = null; }
        },
    }));
});
