document.addEventListener('alpine:init', () => {
    Alpine.data('personenPage', () => ({
        ...ungespeichertMixin(),

        // ----- Liste -------------------------------------------------------
        personen: [],
        loading: false,
        error: null,

        // ----- Filter ------------------------------------------------------
        filter: filterSpeicher.laden('personen', { name: '', status: '' }),

        // ----- Modal -------------------------------------------------------
        modalOpen: false,
        modalMode: 'create',   // 'create' | 'edit'
        saving: false,
        formError: null,
        editId: null,

        form: {
            titel:           '',
            vorname:         '',
            nachname:        '',
            geburtsname:     '',
            // Geburtsdatum – zusammengesetzt aus Hilfsfeldern beim Speichern
            geburtsdatum_genauigkeit: '',   // '' | 'tag' | 'monat' | 'jahr'
            geburtsdatum_voll:        '',   // bei genauigkeit 'tag'
            geburtsdatum_jahr:        '',   // bei 'monat' und 'jahr'
            geburtsdatum_monat:       '',   // bei 'monat'
            // Sterbedatum
            sterbedatum_genauigkeit:  '',
            sterbedatum_voll:         '',
            sterbedatum_jahr:         '',
            sterbedatum_monat:        '',
            // Weitere Felder
            biografie_kurz:           '',
            biografie_quelle:         '',
            bemerkung:                '',
            wikipedia_name:           '',
            wikidata_id_person:       '',
        },

        // ----- Verknüpfte Stolpersteine ------------------------------------
        linkedSteine: [],
        linkedSteineLoading: false,
        linkedSchwellen: [],      // Stolperschwellen, auf denen die Person genannt ist

        // ----- Nachweise in Archiven/Datenbanken (sofort gespeichert) -------
        nachweise: [],
        nachweisQuellen: [],      // Quellen aus der Website-Verwaltung
        nachweisForm: null,       // null = Formular zu
        nachweisBusy: false,
        nachweisFehler: null,

        // ----- Löschen -----------------------------------------------------
        deleteId: null,
        deleteConfirmOpen: false,
        deletePersonName: '',
        deleting: false,

        // ----- Initialisierung ---------------------------------------------
        async init() {
            this.$watch('filter', f => filterSpeicher.speichern('personen', f));
            await this.load();
            const nf = Alpine.store('navFilter');
            if (nf.page === 'personen' && nf.openEditId) {
                const { openEditId } = nf.consume();
                let person = this.personen.find(p => p.id === openEditId);
                if (!person && filterSpeicher.aktiv(this.filter, { name: '', status: '' })) {
                    // Gemerkter Filter blendet das Ziel aus → Filter aufheben
                    this.filter = { name: '', status: '' };
                    await this.load();
                    person = this.personen.find(p => p.id === openEditId);
                }
                if (person) this.openEdit(person);
            }
        },

        // ----- Liste laden -------------------------------------------------
        async load() {
            this.loading = true;
            this.error   = null;
            try {
                const params = new URLSearchParams();
                if (this.filter.name)   params.set('name',   this.filter.name);
                if (this.filter.status) params.set('status', this.filter.status);
                const qs = params.toString() ? '?' + params.toString() : '';
                this.personen = await api.get('/personen' + qs);
            } catch (e) {
                this.error = e.message || 'Personen konnten nicht geladen werden.';
            } finally {
                this.loading = false;
            }
        },

        resetFilter() {
            this.filter = { name: '', status: '' };
            this.load();
        },

        // ----- Modal öffnen ------------------------------------------------
        openCreate() {
            this.formError = null;
            this.modalMode = 'create';
            this.editId    = null;
            this.form = {
                titel: '', vorname: '', nachname: '', geburtsname: '',
                geburtsdatum_genauigkeit: 'tag', geburtsdatum_voll: '',
                geburtsdatum_jahr: '', geburtsdatum_monat: '',
                sterbedatum_genauigkeit: 'tag', sterbedatum_voll: '',
                sterbedatum_jahr: '', sterbedatum_monat: '',
                biografie_kurz: '', biografie_quelle: '', bemerkung: '', wikipedia_name: '', wikidata_id_person: '',
                biografie_dok_url: null, biografie_dok_titel: null,
                status: 'validierung',
            };
            this.ausgangsstandMerken();
            this.modalOpen = true;
            this.$nextTick(() => document.getElementById('p-nachname')?.focus());
        },

        openEdit(person) {
            this.formError = null;
            this.modalMode = 'edit';
            this.editId    = person.id;
            this.linkedSteine = [];
            this.linkedSchwellen = [];
            this.nachweise = [];
            this.nachweisForm = null;
            this.nachweisFehler = null;

            const geb  = this._decompose(person.geburtsdatum, person.geburtsdatum_genauigkeit);
            const ster = this._decompose(person.sterbedatum,  person.sterbedatum_genauigkeit);

            this.form = {
                titel:              person.titel              ?? '',
                vorname:            person.vorname            ?? '',
                nachname:           person.nachname           ?? '',
                geburtsname:        person.geburtsname        ?? '',
                geburtsdatum_genauigkeit: person.geburtsdatum_genauigkeit ?? '',
                geburtsdatum_voll:   geb.voll,
                geburtsdatum_jahr:   geb.jahr,
                geburtsdatum_monat:  geb.monat,
                sterbedatum_genauigkeit:  person.sterbedatum_genauigkeit ?? '',
                sterbedatum_voll:    ster.voll,
                sterbedatum_jahr:    ster.jahr,
                sterbedatum_monat:   ster.monat,
                biografie_kurz:      person.biografie_kurz      ?? '',
                biografie_quelle:    person.biografie_quelle    ?? '',
                bemerkung:           person.bemerkung           ?? '',
                wikipedia_name:      person.wikipedia_name      ?? '',
                wikidata_id_person:  person.wikidata_id_person  ?? '',
                biografie_dok_url:   person.biografie_dok_url   ?? null,
                biografie_dok_titel: person.biografie_dok_titel ?? null,
                status:              person.status              ?? 'validierung',
            };
            this.ausgangsstandMerken();
            this.modalOpen = true;
            this.$nextTick(() => document.getElementById('p-nachname')?.focus());

            // Verknüpfte Stolpersteine laden
            this.linkedSteineLoading = true;
            api.get('/stolpersteine?person_id=' + person.id)
                .then(data => { this.linkedSteine = data; })
                .catch(() => { this.linkedSteine = []; })
                .finally(() => { this.linkedSteineLoading = false; });
            api.get('/personen/' + person.id)
                .then(data => {
                    if (this.editId !== person.id) return;
                    this.linkedSchwellen = data.schwellen || [];
                    this.nachweise = data.nachweise || [];
                })
                .catch(() => { this.linkedSchwellen = []; this.nachweise = []; });
        },

        closeModal() {
            this.modalOpen = false;
        },

        // ----- Speichern ---------------------------------------------------
        async save() {
            if (!this.form.nachname.trim()) {
                this.formError = 'Nachname ist erforderlich.';
                return;
            }
            this.saving    = true;
            this.formError = null;
            try {
                const payload = {
                    titel:              this.form.titel?.trim()      || null,
                    vorname:            this.form.vorname            || null,
                    nachname:           this.form.nachname,
                    geburtsname:        this.form.geburtsname        || null,
                    geburtsdatum:       this._compose('geburtsdatum'),
                    geburtsdatum_genauigkeit: this.form.geburtsdatum_genauigkeit || null,
                    sterbedatum:        this._compose('sterbedatum'),
                    sterbedatum_genauigkeit:  this.form.sterbedatum_genauigkeit  || null,
                    biografie_kurz:     this.form.biografie_kurz     || null,
                    biografie_quelle:   this.form.biografie_quelle   || null,
                    bemerkung:          this.form.bemerkung           || null,
                    wikipedia_name:     this.form.wikipedia_name      || null,
                    wikidata_id_person: this.form.wikidata_id_person  || null,
                    status:             this.form.status || 'validierung',
                };

                if (this.modalMode === 'create') {
                    await api.post('/personen', payload);
                    Alpine.store('notify').success('Person angelegt.');
                } else {
                    await api.put('/personen/' + this.editId, payload);
                    Alpine.store('notify').success('Person gespeichert.');
                }
                this.modalOpen = false;
                await this.load();
            } catch (e) {
                this.formError = e.message || 'Speichern fehlgeschlagen.';
            } finally {
                this.saving = false;
            }
        },

        // ----- Nachweise ---------------------------------------------------
        async nachweisQuellenLaden() {
            if (this.nachweisQuellen.length) return;
            try {
                const d = await api.get('/website/quellen');
                this.nachweisQuellen = d.quellen || [];
            } catch (e) {
                this.nachweisFehler = e.message || 'Quellen konnten nicht geladen werden.';
            }
        },

        nachweisQuelle() {
            const f = this.nachweisForm;
            return f ? this.nachweisQuellen.find(q => String(q.id) === String(f.quelle_id)) || null : null;
        },

        // Vorschau des Links wie im Backend (Muster + Kennung, sonst eigene URL)
        nachweisLink() {
            const f = this.nachweisForm, q = this.nachweisQuelle();
            if (!f) return '';
            if (q?.url_muster && f.kennung.trim()) return q.url_muster.replace('{id}', encodeURIComponent(f.kennung.trim()));
            return f.url.trim();
        },

        async nachweisNeu() {
            this.nachweisFehler = null;
            await this.nachweisQuellenLaden();
            const erste = this.nachweisQuellen.find(q => q.url_muster);
            this.nachweisForm = { id: null, quelle_id: erste ? String(erste.id) : '', kennung: '', url: '', angabe: '', oeffentlich: true, notiz: '' };
        },

        async nachweisBearbeiten(n) {
            this.nachweisFehler = null;
            await this.nachweisQuellenLaden();
            this.nachweisForm = {
                id: n.id, quelle_id: String(n.quelle_id), kennung: n.kennung ?? '', url: n.url ?? '',
                angabe: n.angabe ?? '', oeffentlich: !!n.oeffentlich, notiz: n.notiz ?? '',
            };
        },

        async nachweisSpeichern() {
            const f = this.nachweisForm;
            this.nachweisBusy = true;
            this.nachweisFehler = null;
            try {
                const daten = { quelle_id: f.quelle_id, kennung: f.kennung, url: f.url, angabe: f.angabe, oeffentlich: f.oeffentlich, notiz: f.notiz };
                const basis = '/personen/' + this.editId + '/nachweise';
                const neu = f.id ? await api.put(basis + '/' + f.id, daten) : await api.post(basis, daten);
                this.nachweise = f.id ? this.nachweise.map(n => n.id === neu.id ? neu : n) : [...this.nachweise, neu];
                this.nachweisForm = null;
                Alpine.store('notify').success('Nachweis gespeichert.');
            } catch (e) {
                this.nachweisFehler = e.message || 'Speichern fehlgeschlagen.';
            } finally {
                this.nachweisBusy = false;
            }
        },

        async nachweisLoeschen(n) {
            if (!confirm('Nachweis „' + n.quelle_name + (n.kennung ? ' ' + n.kennung : '') + '“ löschen?')) return;
            this.nachweisBusy = true;
            try {
                await api.delete('/personen/' + this.editId + '/nachweise/' + n.id);
                this.nachweise = this.nachweise.filter(x => x.id !== n.id);
                if (this.nachweisForm?.id === n.id) this.nachweisForm = null;
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Löschen fehlgeschlagen.');
            } finally {
                this.nachweisBusy = false;
            }
        },

        // ----- Löschen -----------------------------------------------------
        openDelete(person) {
            this.deleteId          = person.id;
            this.deletePersonName  = [person.titel, person.vorname, person.nachname].filter(Boolean).join(' ');
            this.deleteConfirmOpen = true;
        },

        closeDelete() {
            this.deleteConfirmOpen = false;
        },

        async doDelete() {
            this.deleting = true;
            try {
                await api.delete('/personen/' + this.deleteId);
                Alpine.store('notify').success('Person gelöscht.');
                this.deleteConfirmOpen = false;
                await this.load();
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Löschen fehlgeschlagen.');
            } finally {
                this.deleting = false;
            }
        },

        // ----- Hilfsfunktionen ---------------------------------------------

        statusLabel(s) {
            return { ok: 'Ok', validierung: 'Validierung' }[s] ?? s;
        },

        // ISO-Datum anzeigen je nach Genauigkeit
        formatDate(iso, genauigkeit) {
            if (!iso) return '–';
            const [y, m, d] = iso.split('-');
            if (genauigkeit === 'jahr')  return y;
            if (genauigkeit === 'monat') return `${m}/${y}`;
            return d ? `${d}.${m}.${y}` : iso;   // 'tag' oder null
        },

        // ISO-Datum aus Formular-Hilfsfeldern zusammensetzen
        _compose(prefix) {
            const g = this.form[prefix + '_genauigkeit'];
            if (!g || g === 'tag') {
                return this.form[prefix + '_voll'] || null;
            }
            const jahr  = (this.form[prefix + '_jahr'] || '').trim();
            if (!jahr) return null;
            if (g === 'jahr')  return `${jahr}-01-01`;
            const monat = (this.form[prefix + '_monat'] || '01').toString().padStart(2, '0');
            return `${jahr}-${monat}-01`;   // 'monat'
        },

        // ISO-Datum in Formular-Hilfsfelder zerlegen
        _decompose(iso, genauigkeit) {
            if (!iso) return { voll: '', jahr: '', monat: '' };
            const [y, m] = iso.split('-');
            if (!genauigkeit || genauigkeit === 'tag') return { voll: iso, jahr: '', monat: '' };
            if (genauigkeit === 'monat') return { voll: '', jahr: y, monat: m };
            return { voll: '', jahr: y, monat: '' };   // 'jahr'
        },
    }));
});
