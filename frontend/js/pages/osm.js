/**
 * Export → OpenStreetMap: Abgleich mit dem gespeicherten OSM-Stand (Overpass, stadtweit),
 * Filter nach neuen, fehlenden und geänderten Steinen (mit Attributauswahl) und .osm-Datei
 * für die ausgewählten Steine (Upload in JOSM mit dem eigenen Konto).
 *
 * „Fremde Tags“ = in OSM gesetzt, unser Export hat keinen Wert dafür. Behalten: bleiben in der
 * Datei stehen und machen einen Stein nicht zu „geändert“. Entfernen: fallen weg und zählen mit.
 *
 * „Ausgebaut“ = Zustand „stein_fehlend“: in OSM als disused:memorial erwartet, nie als neuer Knoten.
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('osmAbgleich', () => ({
        daten: null,
        laden: false,
        neuLaden: false,
        fehler: null,
        ansicht: 'geaendert',
        attributFilter: [],       // gewählte Attribute (Stein weicht bei mindestens einem ab)
        stadtteilFilter: '',
        suche: '',
        nurUnterschiede: true,
        fremdeTags: 'behalten',   // 'behalten' | 'entfernen' (gemerkt im Browser)
        aufgeklappt: {},
        auswahl: {},              // Stein-ID → true
        busy: {},
        limit: 100,
        downloadHinweis: null,
        downloadFehler: null,

        KATEGORIEN: [
            { v: 'neu',               l: 'Neu (nicht in OSM)' },
            { v: 'fehlend',           l: 'Fehlend (Knoten weg)' },
            { v: 'zuordnen',          l: 'OSM-ID zuordnen' },
            { v: 'geaendert',         l: 'Geändert' },
            { v: 'ok',                l: 'In Ordnung' },
            { v: 'nur_osm',           l: 'Nur in OSM' },
            { v: 'nicht_freigegeben', l: 'In OSM, nicht freigegeben' },
            { v: 'alle',              l: 'Alle Steine' },
        ],
        MATCH_TEXT: { osm_id: 'ID', wikidata: 'Wikidata', name: 'Name + Ort', koordinaten: 'Nähe – unsicher' },
        SPEICHER: 'osm-fremde-tags',

        // =====================================================================
        // Laden
        // =====================================================================

        async init() {
            try {
                const gemerkt = localStorage.getItem(this.SPEICHER);
                if (gemerkt === 'behalten' || gemerkt === 'entfernen') this.fremdeTags = gemerkt;
            } catch (e) { /* ohne localStorage: Standard */ }
            await this.abgleichLaden(false);
        },

        async abgleichLaden(neu) {
            this.laden    = true;
            this.neuLaden = !!neu;
            this.fehler   = null;
            try {
                this.daten = await api.get('/export/osm/diff' + (neu ? '?neu=1' : ''));
                this.auswahl = {};
                this.aufgeklappt = {};
                this.downloadHinweis = null;
            } catch (e) {
                this.fehler = e.message || 'OSM-Abgleich fehlgeschlagen.';
            } finally {
                this.laden    = false;
                this.neuLaden = false;
            }
        },

        standText() {
            const am = this.daten?.stand?.geladen_am;
            if (!am) return 'noch kein Stand';
            const d = new Date(am);
            const min = Math.round((Date.now() - d.getTime()) / 60000);
            const alter = min < 60 ? min + ' min' : min < 2880 ? Math.round(min / 60) + ' h' : Math.round(min / 1440) + ' Tage';
            return 'Stand ' + d.toLocaleString('de-DE') + ' (vor ' + alter + '), ' + this.daten.stand.knoten + ' Knoten';
        },

        fremdeTagsSetzen(wert) {
            this.fremdeTags = wert;
            try { localStorage.setItem(this.SPEICHER, wert); } catch (e) { /* egal */ }
        },

        // =====================================================================
        // Kategorien und Filter
        // =====================================================================

        /** Abweichende Attribute je nach Umgang mit fremden Tags */
        attribute(s) {
            const a = s.geaenderte_attribute || [];
            return this.fremdeTags === 'entfernen' ? a.concat(s.fremde_attribute || []) : a;
        },

        kategorie(s) {
            if (s.kategorie !== 'abgleich') return s.kategorie;
            return this.attribute(s).length ? 'geaendert' : 'ok';
        },

        stadtteilOptionen() {
            if (!this.daten) return [];
            const m = new Map();
            for (const s of this.daten.steine) if (s.stadtteil_id) m.set(s.stadtteil_id, s.stadtteil);
            return [...m.entries()].map(([id, name]) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name, 'de'));
        },

        imStadtteil(s) {
            return !this.stadtteilFilter || String(s.stadtteil_id) === String(this.stadtteilFilter);
        },

        /** Steine im gewählten Stadtteil (Grundlage für Zähler und Attributauswahl) */
        basisSteine() {
            return this.daten ? this.daten.steine.filter(s => this.imStadtteil(s)) : [];
        },

        zaehler() {
            const z = { neu: 0, fehlend: 0, zuordnen: 0, geaendert: 0, ok: 0, alle: 0 };
            for (const s of this.basisSteine()) {
                z[this.kategorie(s)]++;
                z.alle++;
            }
            z.nur_osm = this.daten?.nur_osm?.length || 0;
            z.nicht_freigegeben = (this.daten?.nicht_freigegeben || []).filter(s => this.imStadtteil(s)).length;
            return z;
        },

        /** Attribute mit Anzahl geänderter Steine, häufigste zuerst */
        attributOptionen() {
            const n = {};
            for (const s of this.basisSteine()) {
                if (this.kategorie(s) !== 'geaendert') continue;
                for (const a of this.attribute(s)) n[a] = (n[a] || 0) + 1;
            }
            // gewählte Attribute bleiben in der Liste, auch wenn sie (z. B. im Stadtteil) gerade nicht vorkommen
            for (const a of this.attributFilter) if (!(a in n)) n[a] = 0;
            return Object.entries(n)
                .map(([a, anzahl]) => ({ a, n: anzahl, label: this.attributLabel(a) }))
                .sort((x, y) => y.n - x.n || x.a.localeCompare(y.a));
        },

        attributLabel(a) {
            return a === 'position' ? 'Position (lat/lon)' : a;
        },

        attributGewaehlt(a) {
            return this.attributFilter.includes(a);
        },

        /** Attribut an- bzw. abwählen; Attribute gibt es nur bei geänderten Steinen: Ansicht mitziehen */
        attributUmschalten(a) {
            this.attributFilter = this.attributGewaehlt(a)
                ? this.attributFilter.filter(x => x !== a)
                : [...this.attributFilter, a];
            if (this.attributFilter.length && this.ansicht !== 'alle') this.ansicht = 'geaendert';
        },

        attributeLeeren() {
            this.attributFilter = [];
        },

        attributText() {
            const f = this.attributFilter;
            if (!f.length) return 'Alle Attribute';
            return f.length <= 2 ? f.map(a => this.attributLabel(a)).join(', ') : f.length + ' Attribute';
        },

        ansichtWaehlen(v) {
            this.ansicht = v;
            if (v !== 'geaendert' && v !== 'alle') this.attributFilter = [];
        },

        trifftSuche(text) {
            const q = this.suche.trim().toLowerCase();
            return !q || text.toLowerCase().includes(q);
        },

        gefilterteSteine() {
            if (!this.daten || this.ansicht === 'nur_osm' || this.ansicht === 'nicht_freigegeben') return [];
            return this.daten.steine.filter(s => {
                if (!this.imStadtteil(s)) return false;
                if (this.ansicht !== 'alle' && this.kategorie(s) !== this.ansicht) return false;
                if (this.attributFilter.length && !this.attribute(s).some(a => this.attributGewaehlt(a))) return false;
                return this.trifftSuche(s.person + ' ' + s.adresse + ' ' + (s.osm_id || '') + ' ' + (s.osm_id_lokal || '') + ' S' + s.lokal_id);
            });
        },

        sichtbareSteine() {
            return this.gefilterteSteine().slice(0, this.limit);
        },

        gefilterteNurOsm() {
            if (!this.daten) return [];
            return this.daten.nur_osm.filter(n => this.trifftSuche((n.tags.name || '') + ' ' + (n.tags.inscription || '') + ' ' + n.id));
        },

        gefilterteNichtFreigegeben() {
            if (!this.daten) return [];
            return this.daten.nicht_freigegeben.filter(s => this.imStadtteil(s)
                && this.trifftSuche(s.person + ' ' + s.adresse + ' ' + s.osm_id + ' S' + s.lokal_id));
        },

        /**
         * Tag-Zeilen eines Steins: alles, was die .osm-Datei an diesem Knoten ändert (Position, abweichende
         * Tags, bei „entfernen“ auch fremde Tags) – oder mit „nur Unterschiede“ aus alle Tags.
         * Der Attributfilter wählt nur die Steine aus; seine Attribute werden hervorgehoben (tagGefiltert).
         */
        sichtbareTags(s) {
            const diffs = s.tag_diffs || [];
            if (!this.nurUnterschiede) return diffs;
            const pos = this.attribute(s).includes('position');
            return diffs.filter(d => {
                if (d.tag === 'lat' || d.tag === 'lon') return pos;
                if (d.gleich || d.ignoriert) return false;
                if (d.fremd) return this.fremdeTags === 'entfernen';
                return true;
            });
        },

        /** Gehört die Zeile zu einem Attribut aus dem Filter? */
        tagGefiltert(d) {
            if (!this.attributFilter.length) return false;
            return this.attributGewaehlt(d.tag === 'lat' || d.tag === 'lon' ? 'position' : d.tag);
        },

        /** Was mit einem Tag in der Datei passiert */
        tagHinweis(d) {
            if (d.ignoriert) return 'ignoriert – bleibt wie in OSM';
            if (d.fremd) return this.fremdeTags === 'behalten' ? 'fremd – bleibt' : 'fremd – wird entfernt';
            return '';
        },

        tagKlasse(d) {
            const markiert = this.tagGefiltert(d) ? ' osm-gefiltert' : '';
            if (d.ignoriert || (d.fremd && this.fremdeTags === 'behalten')) return 'wd-leer' + markiert;
            if (d.gleich) return markiert.trim();
            if (d.fremd) return 'wd-abweichend' + markiert;
            return (d.in_osm ? 'wd-abweichend' : 'wd-fehlt') + markiert;
        },

        abstandText(s) {
            const a = s.koordinaten?.abstand_m;
            return a === null || a === undefined ? '' : a + ' m';
        },

        steinOeffnen(id) { navigateTo('stolpersteine', { openEditId: id }); },

        // =====================================================================
        // Auswahl für die .osm-Datei
        // =====================================================================

        waehlbar(s) {
            const k = this.kategorie(s);
            if (k === 'geaendert') return true;
            // Ausgebaute Steine ohne Knoten: nichts anlegen, was es vor Ort nicht gibt
            return (k === 'neu' || k === 'fehlend') && !s.ohne_koordinaten && !s.ausgebaut;
        },

        umschalten(s) {
            if (this.auswahl[s.lokal_id]) delete this.auswahl[s.lokal_id];
            else this.auswahl[s.lokal_id] = true;
        },

        alleWaehlen() {
            for (const s of this.gefilterteSteine()) {
                if (this.waehlbar(s)) this.auswahl[s.lokal_id] = true;
            }
        },

        auswahlLeeren() {
            this.auswahl = {};
        },

        anzahlAuswahl() {
            return Object.keys(this.auswahl).length;
        },

        /** Ausgewählte Steine nach aktueller Kategorie */
        korbZaehler() {
            const z = { neu: 0, fehlend: 0, geaendert: 0, sonst: 0 };
            if (!this.daten) return z;
            for (const s of this.daten.steine) {
                if (!this.auswahl[s.lokal_id]) continue;
                const k = this.kategorie(s);
                z[k in z ? k : 'sonst']++;
            }
            return z;
        },

        korbText() {
            const z = this.korbZaehler();
            const teile = [];
            if (z.neu) teile.push(z.neu + ' neu');
            if (z.fehlend) teile.push(z.fehlend + ' fehlend');
            if (z.geaendert) teile.push(z.geaendert + ' geändert');
            if (z.sonst) teile.push(z.sonst + ' ohne Änderung');
            return this.anzahlAuswahl() + ' Stein(e) ausgewählt' + (teile.length ? ' (' + teile.join(', ') + ')' : '');
        },

        /** Ausgewählte Steine (für die Liste im Korb), sortiert nach Stadtteil und Name */
        ausgewaehlteSteine() {
            if (!this.daten) return [];
            return this.daten.steine.filter(s => this.auswahl[s.lokal_id])
                .sort((a, b) => (a.stadtteil || '').localeCompare(b.stadtteil || '', 'de') || a.person.localeCompare(b.person, 'de'));
        },

        /** Ausgewählte Steine, die der aktuelle Filter nicht zeigt (z. B. aus einem anderen Stadtteil) */
        ausgeblendeteAuswahl() {
            const sichtbar = new Set(this.gefilterteSteine().map(s => s.lokal_id));
            return this.ausgewaehlteSteine().filter(s => !sichtbar.has(s.lokal_id));
        },

        ausgeblendeteAbwaehlen() {
            for (const s of this.ausgeblendeteAuswahl()) delete this.auswahl[s.lokal_id];
        },

        async auswahlHerunterladen() {
            const ids = Object.keys(this.auswahl).map(Number);
            if (!ids.length || this.busy.datei) return;
            this.busy.datei = true;
            this.downloadFehler = null;
            this.downloadHinweis = null;
            try {
                const res = await fetch(CONFIG.apiBase + '/export/osm/datei', {
                    method: 'POST',
                    credentials: 'include',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ stein_ids: ids, fremde_tags: this.fremdeTags }),
                });
                if (!res.ok) {
                    const j = await res.json().catch(() => ({}));
                    throw new Error(j.error || res.statusText);
                }
                this.dateiSpeichern(await res.blob(), 'stolpersteine-auswahl.osm');
                this.downloadHinweis = this.hinweisAusHeadern(res.headers);
            } catch (e) {
                this.downloadFehler = 'Datei konnte nicht erzeugt werden: ' + (e.message || 'Unbekannter Fehler');
            } finally {
                this.busy.datei = false;
            }
        },

        hinweisAusHeadern(h) {
            const zahl = n => parseInt(h.get(n) || '0', 10);
            let text = zahl('X-Osm-Neu') + ' neu, ' + zahl('X-Osm-Geaendert') + ' geändert, '
                + zahl('X-Osm-Unveraendert') + ' unverändert';
            if (zahl('X-Osm-Ohne-Koordinaten')) text += ', ' + zahl('X-Osm-Ohne-Koordinaten') + ' ohne Koordinaten übersprungen';
            if (zahl('X-Osm-Ausgebaut')) text += ', ' + zahl('X-Osm-Ausgebaut') + ' ausgebaut ohne Knoten übersprungen';
            const veraltet = zahl('X-Osm-Veraltet');
            if (veraltet) text += '. ⚠ ' + veraltet + ' Knoten wurden seit dem gespeicherten Stand in OSM geändert – neu laden und prüfen empfohlen';
            return text + '.';
        },

        dateiSpeichern(blob, name) {
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = name;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        },

        gesamtUrl() {
            return CONFIG.apiBase + '/export/osm/datei?fremde_tags=' + this.fremdeTags;
        },

        // =====================================================================
        // OSM-IDs übernehmen (zuordnen, Kandidat bei fehlendem Knoten)
        // =====================================================================

        sichereZuordnungen() {
            return this.basisSteine().filter(s => s.kategorie === 'zuordnen' && s.sicher);
        },

        async idsSpeichern(paare) {
            if (!paare.length || this.busy.ids) return;
            this.busy.ids = true;
            try {
                const res = await api.post('/export/osm/ids', {
                    zuordnungen: paare.map(p => ({ lokal_id: p.lokal_id, osm_id: p.osm_id })),
                });
                const ok = new Map((res.ergebnis || []).filter(r => r.ok).map(r => [r.lokal_id, r.osm_id]));
                for (const s of this.daten?.steine || []) {
                    if (!ok.has(s.lokal_id)) continue;
                    if (s.kandidat) {
                        Object.assign(s, s.kandidat);
                        delete s.kandidat;
                    }
                    s.kategorie    = 'abgleich';
                    s.match_typ    = 'osm_id';
                    s.sicher       = false;
                    s.osm_id_lokal = ok.get(s.lokal_id);
                }
                const fehler = (res.ergebnis || []).filter(r => !r.ok);
                if (fehler.length) {
                    alert('Nicht übernommen: ' + fehler.map(f => 'Stein ' + f.lokal_id + ' (' + f.fehler + ')').join(', '));
                }
            } catch (e) {
                alert('Fehler beim Übernehmen der OSM-IDs: ' + (e.message || 'Unbekannter Fehler'));
            } finally {
                this.busy.ids = false;
            }
        },

        idUebernehmen(s) {
            const osmId = s.kandidat ? s.kandidat.osm_id : s.osm_id;
            return this.idsSpeichern([{ lokal_id: s.lokal_id, osm_id: osmId }]);
        },

        alleSicherenUebernehmen() {
            const paare = this.sichereZuordnungen();
            if (!confirm(paare.length + ' OSM-ID(s) übernehmen (Zuordnung über Wikidata bzw. Name + Ort)?')) return;
            return this.idsSpeichern(paare);
        },
    }));
});
