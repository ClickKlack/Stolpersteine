/**
 * Gemeinsame Anzeige-Helfer für Audit-Einträge (Seite „Protokoll“ und Verlauf-Dialog an Stein/Person/Verlegeort).
 * Einträge kommen aufbereitet von der API (AuditService::aufbereiten): felder [{feld, label, alt, neu}], daten, objekt.
 * Wird per Spread in Alpine-Komponenten/Stores übernommen (Methoden nutzen `this`).
 */
const protokollHilfen = {
    AKTIONEN: {
        INSERT: 'Angelegt', UPDATE: 'Geändert', DELETE: 'Gelöscht', LIZENZ: 'Lizenz geladen',
        SPIEGEL: 'Gespiegelt', URL_CHECK: 'Link geprüft', REFRESH_DATEINAME: 'Dateiname erneuert',
        LOGIN: 'Anmeldung', LOGOUT: 'Abmeldung',
    },

    aktionLabel(a) { return this.AKTIONEN[a] || a; },

    zeit(z) {
        if (!z) return '–';
        return new Date(z.replace(' ', 'T') + 'Z').toLocaleString('de-DE', {
            day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
        });
    },

    /** Wert lesbar: leer, Ja/Nein, Listen/Objekte als JSON */
    wert(v) {
        if (v === null || v === undefined || v === '') return '(leer)';
        if (typeof v === 'boolean') return v ? 'ja' : 'nein';
        if (typeof v === 'object') return JSON.stringify(v, null, 1);
        return String(v);
    },

    /** Kurzfassung der Änderung für die geschlossene Zeile */
    kurz(e) {
        if (e.felder.length) {
            return e.felder.map(f => {
                const a = this.wert(f.alt), n = this.wert(f.neu);
                const kurzWert = a.length <= 30 && n.length <= 30 && !a.includes('\n') && !n.includes('\n');
                return kurzWert ? `${f.label}: ${a} → ${n}` : f.label;
            }).join(' · ');
        }
        if (this.ohneAenderung(e)) return 'keine fachliche Änderung (nur Zeitstempel)';
        return '';
    },

    /** Altbestand: Speichern ohne fachliche Änderung (seit Dezember 2026 nicht mehr protokolliert) */
    ohneAenderung(e) {
        return e.aktion === 'UPDATE' && !e.felder.length && !e.daten;
    },

    /** Wortweiser Unterschied langer Texte: [{ text, art: 'gleich' | 'weg' | 'neu' }] (ohne Diff-Bibliothek: null) */
    wortDiff(alt, neu) {
        if (typeof Diff === 'undefined' || typeof alt !== 'string' || typeof neu !== 'string') return null;
        if (alt.length < 40 && neu.length < 40 && !alt.includes('\n') && !neu.includes('\n')) return null;
        return Diff.diffWordsWithSpace(alt, neu).map(t => ({ text: t.value, art: t.added ? 'neu' : t.removed ? 'weg' : 'gleich' }));
    },

    /** Felder eines angelegten/gelöschten Datensatzes (ohne leere Werte) */
    datenFelder(e) {
        if (!e.daten || typeof e.daten !== 'object') return [];
        return Object.entries(e.daten)
            .filter(([, v]) => v !== null && v !== '')
            .map(([k, v]) => ({ feld: k, wert: this.wert(v) }));
    },

    /**
     * Wertefolge eines Felds für ein Objekt (älteste zuerst): Anfangswert beim Anlegen, dann jede Änderung.
     * @returns {{zeitpunkt, benutzer, wert, art: 'angelegt'|'geaendert'|'vorher'}[]}
     */
    feldVerlauf(eintraege, tabelle, id, feld) {
        const eigene = eintraege.filter(e => e.tabelle === tabelle && e.datensatz_id === id).slice().reverse();
        const aus = [];
        for (const e of eigene) {
            if (e.aktion === 'INSERT' && e.daten && feld in e.daten) {
                aus.push({ zeitpunkt: e.zeitpunkt, benutzer: e.benutzer, wert: e.daten[feld], art: 'angelegt' });
            }
            const f = e.felder.find(x => x.feld === feld);
            if (e.aktion === 'UPDATE' && f) {
                // Ohne Anlage-Eintrag: Wert vor der ersten bekannten Änderung zeigen
                if (!aus.length) aus.push({ zeitpunkt: null, benutzer: null, wert: f.alt, art: 'vorher' });
                aus.push({ zeitpunkt: e.zeitpunkt, benutzer: e.benutzer, wert: f.neu, art: 'geaendert' });
            }
        }
        return aus;
    },
};
