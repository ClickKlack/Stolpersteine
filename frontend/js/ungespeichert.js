/**
 * Ungespeicherte Änderungen in Bearbeitungsmasken (Personen, Stolpersteine, Verlegeorte).
 *
 * Einbindung in eine Seite:
 *     Alpine.data('xyPage', () => ({ ...ungespeichertMixin(), … }))
 *
 * Die Seite braucht: form, modalOpen, save() (schließt das Modal bei Erfolg), closeModal().
 * Sie ruft ausgangsstandMerken() beim Öffnen des Formulars auf und, nach Aktionen, die sofort
 * auf dem Server speichern (z. B. Foto hochladen), ausgangsstandUebernehmen('feld', …).
 * Optional: _verlassenVorpruefung() – liefert false, wenn das Verlassen gar nicht möglich ist.
 *
 * Abbrechen-Knopf und Escape rufen schliessenAnfragen() auf, Sprünge auf andere Seiten
 * modalVerlassen(() => navigateTo(…)). Bei Änderungen erscheint der gemeinsame Dialog
 * „Ungespeicherte Änderungen“ (Store 'ungespeichert', Markup in index.html).
 */
function _ungespeichertWert(v) {
    if (v == null) return '';
    return typeof v === 'object' ? JSON.stringify(v) : String(v);
}

function ungespeichertMixin() {
    return {
        formAusgangsstand: null,   // { feld: normalisierter Wert } beim Öffnen

        ausgangsstandMerken() {
            const stand = {};
            for (const [k, v] of Object.entries(this.form)) stand[k] = _ungespeichertWert(v);
            this.formAusgangsstand = stand;
        },

        // Felder, die bereits auf dem Server gespeichert sind, als unverändert betrachten
        ausgangsstandUebernehmen(...felder) {
            if (!this.formAusgangsstand) return;
            for (const k of felder) this.formAusgangsstand[k] = _ungespeichertWert(this.form[k]);
        },

        formGeaendert() {
            const stand = this.formAusgangsstand;
            if (!stand || !this.modalOpen) return false;
            const felder = new Set([...Object.keys(stand), ...Object.keys(this.form)]);
            for (const k of felder) {
                if ((stand[k] ?? '') !== _ungespeichertWert(this.form[k])) return true;
            }
            return false;
        },

        // Abbrechen-Knopf und Escape
        schliessenAnfragen() {
            const dialog = Alpine.store('ungespeichert');
            if (dialog.offen) { dialog.antworten('abbrechen'); return; }   // Escape schließt nur die Rückfrage
            this.modalVerlassen();
        },

        // Modal verlassen und danach aktion() ausführen; bei Änderungen erst nachfragen
        async modalVerlassen(aktion = () => {}) {
            const dialog = Alpine.store('ungespeichert');
            if (dialog.offen) return;
            if (this._verlassenVorpruefung && this._verlassenVorpruefung() === false) return;
            if (this.formGeaendert()) {
                const antwort = await dialog.fragen();
                if (antwort === 'abbrechen') return;
                if (antwort === 'speichern') {
                    await this.save();
                    if (!this.modalOpen) aktion();   // Speichern fehlgeschlagen → Formular bleibt mit Fehler offen
                    return;
                }
            }
            this.closeModal();
            if (!this.modalOpen) aktion();
        },
    };
}

document.addEventListener('alpine:init', () => {
    Alpine.store('ungespeichert', {
        offen: false,
        _antwort: null,

        // Liefert 'speichern' | 'verwerfen' | 'abbrechen'
        fragen() {
            return new Promise(resolve => {
                this._antwort = resolve;
                this.offen = true;
            });
        },

        antworten(wahl) {
            const resolve = this._antwort;
            this._antwort = null;
            this.offen = false;
            resolve?.(wahl);
        },
    });
});
