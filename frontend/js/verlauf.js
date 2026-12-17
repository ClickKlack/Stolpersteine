/**
 * Verlauf-Dialog (nur Admin): Änderungen eines Steins, einer Person oder eines Verlegeorts aus dem Audit-Log.
 * Öffnen: $store.verlauf.oeffnen({ typ: 'stein'|'person'|'verlegeort', id, titel, feld?, feldLabel? })
 *  – mit feld: Feldhistorie (Wertefolge dieses Felds), sonst alle Einträge.
 * Daten: GET /audit/objekt/{typ}/{id}[?verbundene=1]. Anzeige-Helfer: protokollHilfen.
 */
document.addEventListener('alpine:init', () => {
    Alpine.store('verlauf', {
        ...protokollHilfen,

        TABELLE: { stein: 'stolpersteine', person: 'personen', verlegeort: 'verlegeorte' },

        offen: false,
        typ: null,
        id: null,
        titel: '',
        feld: null,
        feldLabel: '',
        verbundene: false,
        laden: false,
        fehler: null,
        daten: null,
        aufgeklappt: {},

        async oeffnen({ typ, id, titel = '', feld = null, feldLabel = '' }) {
            Object.assign(this, { typ, id: Number(id), titel, feld, feldLabel, verbundene: false, daten: null, aufgeklappt: {}, offen: true });
            await this.ladeDaten();
        },

        schliessen() { this.offen = false; },

        async ladeDaten() {
            this.laden = true;
            this.fehler = null;
            try {
                this.daten = await api.get(`/audit/objekt/${this.typ}/${this.id}` + (this.verbundene ? '?verbundene=1' : ''));
            } catch (e) {
                this.fehler = e.message || 'Verlauf konnte nicht geladen werden.';
            } finally {
                this.laden = false;
            }
        },

        async verbundeneUmschalten() {
            this.verbundene = !this.verbundene;
            await this.ladeDaten();
        },

        alleAenderungen() { this.feld = null; this.feldLabel = ''; },

        /** Wertefolge des gewählten Felds, neueste zuerst */
        get werte() {
            if (!this.feld || !this.daten) return [];
            return this.feldVerlauf(this.daten.eintraege, this.TABELLE[this.typ], this.id, this.feld).reverse();
        },

        /** Eintrag gehört zu einem anderen Objekt als dem geöffneten (bei „inkl. zugehöriger“) */
        fremd(e) {
            return !(e.tabelle === this.TABELLE[this.typ] && e.datensatz_id === this.id);
        },
    });
});
