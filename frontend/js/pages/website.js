/**
 * Verwaltung der öffentlichen Website:
 * Prüflisten, Lizenzen nachladen, Quellen, Hinweise von Besuchern, Bilder, Konfiguration.
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('websitePage', () => ({
        tab: 'pruefliste',   // pruefliste | quellen | hinweise | bilder | konfiguration

        // ----- Prüfliste ---------------------------------------------------
        pruef: null,
        pruefLaden: false,
        pruefFehler: null,
        offeneListe: null,

        // ----- Lizenzen ----------------------------------------------------
        lizenzLaeuft: false,
        lizenzFortschritt: { done: 0, total: 0, aktualisiert: 0, eigen: 0, fehler: 0 },

        // ----- Quellen -----------------------------------------------------
        quellen: [],
        quellenOhne: [],
        quelleForm: { id: null, domain: '', anzeigename: '', url: '', url_muster: '', nutzungshinweis: '' },
        quelleSpeichert: false,

        // ----- Hinweise ----------------------------------------------------
        hinweise: [],
        hinweisFilter: 'neu',
        hinweiseLaden: false,

        // ----- Bilder (Startbild, Bild je Stadtteil) ------------------------
        bilder: null,            // { startbild_id, stadtteile: [...], fotos: [...] }
        bilderLaden: false,
        bildAuswahl: null,       // 'start' oder Stadtteil-ID, deren Auswahl offen ist
        bildSpeichert: false,

        // ----- Konfiguration -----------------------------------------------
        konfig: [],
        konfigWerte: {},
        konfigSpeichert: false,

        get isAdmin() { return Alpine.store('auth').isAdmin; },
        get websiteBase() { return (typeof CONFIG !== 'undefined' && CONFIG.websiteBase) || ''; },

        async init() {
            await this.ladePruefliste();
        },

        wechsle(tab) {
            this.tab = tab;
            if (tab === 'quellen') this.ladeQuellen();
            if (tab === 'hinweise') this.ladeHinweise();
            if (tab === 'konfiguration') this.ladeKonfig();
            if (tab === 'bilder') this.ladeBilder();
            if (tab === 'pruefliste') this.ladePruefliste();
        },

        // ===== Prüfliste =====================================================
        async ladePruefliste() {
            this.pruefLaden = true;
            this.pruefFehler = null;
            try {
                this.pruef = await api.get('/website/pruefliste');
            } catch (e) {
                this.pruefFehler = e.message || 'Prüfliste konnte nicht geladen werden.';
            } finally {
                this.pruefLaden = false;
            }
        },

        toggleListe(name) {
            this.offeneListe = this.offeneListe === name ? null : name;
        },

        // ===== Lizenzen nachladen (Blöcke à 50, eine Commons-Abfrage je Block) =====
        async lizenzenNachladen() {
            let offen;
            try {
                offen = await api.get('/website/lizenzen');
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Liste konnte nicht geladen werden.');
                return;
            }
            if (offen.length === 0) {
                Alpine.store('notify').success('Alle Commons-Fotos haben bereits Lizenzangaben.');
                return;
            }
            this.lizenzLaeuft = true;
            this.lizenzFortschritt = { done: 0, total: offen.length, aktualisiert: 0, eigen: 0, fehler: 0 };
            let abbruch = null;
            for (let i = 0; i < offen.length; i += 50) {
                const block = offen.slice(i, i + 50).map(e => ({ typ: e.typ, id: e.id }));
                try {
                    const ergebnis = await api.post('/website/lizenzen', { eintraege: block });
                    for (const e of ergebnis) {
                        if (e.ergebnis === 'aktualisiert') this.lizenzFortschritt.aktualisiert++;
                        else if (e.ergebnis === 'eigen') this.lizenzFortschritt.eigen++;
                        else this.lizenzFortschritt.fehler++;
                    }
                    this.lizenzFortschritt.fehler += block.length - ergebnis.length;
                } catch (e) {
                    // Drosselung durch Commons: sauber abbrechen, später erneut starten
                    abbruch = e.message || 'Commons-Abfrage fehlgeschlagen.';
                    break;
                } finally {
                    this.lizenzFortschritt.done = Math.min(i + 50, offen.length);
                }
                await new Promise(r => setTimeout(r, 500));
            }
            this.lizenzLaeuft = false;
            const f = this.lizenzFortschritt;
            if (abbruch) {
                Alpine.store('notify').error(`Abgebrochen nach ${f.done} von ${f.total}: ${abbruch}`);
            } else if (f.fehler > 0) {
                Alpine.store('notify').error(`${f.aktualisiert} Lizenzen ergänzt, ${f.eigen} eigene Fotos, ${f.fehler} nicht gefunden oder ohne Lizenz.`);
            } else {
                Alpine.store('notify').success(`${f.aktualisiert} Lizenzen ergänzt, ${f.eigen} eigene Fotos erkannt.`);
            }
            this.ladePruefliste();
        },

        // ===== Bilder =======================================================
        async ladeBilder() {
            this.bilderLaden = true;
            try {
                this.bilder = await api.get('/website/bilder');
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Bilder konnten nicht geladen werden.');
            } finally {
                this.bilderLaden = false;
            }
        },

        bildUrl(id, groesse = 320) {
            return this.websiteBase + '/bild/ortfoto/' + id + '/' + groesse;
        },

        foto(id) {
            return this.bilder?.fotos.find(f => f.id === id) || null;
        },

        fotoText(id) {
            const f = this.foto(id);
            if (!f) return 'Foto ' + id + ' (nicht mehr zeigbar)';
            const typ = { steine: 'Steine', lage: 'Lage', umgebung: 'Umgebung', sonstig: 'Sonstiges' }[f.typ] || f.typ;
            return f.ort + ' · ' + typ + (f.hauptbild ? ' · Hauptbild' : '') + ' · Foto ' + f.id;
        },

        fotosFuer(stadtteilId) {
            if (!this.bilder) return [];
            return stadtteilId === 'start' ? this.bilder.fotos : this.bilder.fotos.filter(f => f.stadtteil_id === stadtteilId);
        },

        auswahlUmschalten(schluessel) {
            this.bildAuswahl = this.bildAuswahl === schluessel ? null : schluessel;
        },

        async startbildSetzen(fotoId) {
            this.bildSpeichert = true;
            try {
                await api.put('/website/startbild', { foto_id: fotoId });
                this.bilder.startbild_id = fotoId;
                this.bildAuswahl = null;
                Alpine.store('notify').success(fotoId ? 'Startbild gesetzt.' : 'Startbild entfernt.');
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Speichern fehlgeschlagen.');
            } finally {
                this.bildSpeichert = false;
            }
        },

        async stadtteilFotoSetzen(st, fotoId) {
            this.bildSpeichert = true;
            try {
                await api.put('/website/stadtteile/' + st.id + '/foto', { foto_id: fotoId });
                st.website_foto_id = fotoId;
                this.bildAuswahl = null;
                Alpine.store('notify').success(fotoId ? 'Bild für ' + st.name + ' gesetzt.' : st.name + ': Bild wird wieder automatisch gewählt.');
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Speichern fehlgeschlagen.');
            } finally {
                this.bildSpeichert = false;
            }
        },

        // ===== Quellen ======================================================
        async ladeQuellen() {
            try {
                const d = await api.get('/website/quellen');
                this.quellen = d.quellen;
                this.quellenOhne = d.ohne_anzeigename;
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Quellen konnten nicht geladen werden.');
            }
        },

        quelleNeu(domain = '') {
            this.quelleForm = { id: null, domain, anzeigename: '', url: domain ? 'https://' + domain : '', url_muster: '', nutzungshinweis: '' };
        },

        quelleBearbeiten(q) {
            this.quelleForm = { id: q.id, domain: q.domain, anzeigename: q.anzeigename, url: q.url || '', url_muster: q.url_muster || '', nutzungshinweis: q.nutzungshinweis || '' };
        },

        async quelleSpeichern() {
            this.quelleSpeichert = true;
            try {
                const daten = { ...this.quelleForm };
                delete daten.id;
                if (this.quelleForm.id) {
                    await api.put('/website/quellen/' + this.quelleForm.id, daten);
                } else {
                    await api.post('/website/quellen', daten);
                }
                Alpine.store('notify').success('Quelle gespeichert.');
                this.quelleNeu();
                await this.ladeQuellen();
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Speichern fehlgeschlagen.');
            } finally {
                this.quelleSpeichert = false;
            }
        },

        async quelleLoeschen(q) {
            if (!confirm(`Quelle „${q.anzeigename}“ (${q.domain}) löschen?`)) return;
            try {
                await api.delete('/website/quellen/' + q.id);
                Alpine.store('notify').success('Quelle gelöscht.');
                await this.ladeQuellen();
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Löschen fehlgeschlagen.');
            }
        },

        // ===== Hinweise =====================================================
        async ladeHinweise() {
            this.hinweiseLaden = true;
            try {
                this.hinweise = await api.get('/website/hinweise' + (this.hinweisFilter ? '?status=' + this.hinweisFilter : ''));
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Hinweise konnten nicht geladen werden.');
            } finally {
                this.hinweiseLaden = false;
            }
        },

        async hinweisStatus(h, status) {
            try {
                await api.put('/website/hinweise/' + h.id, { status });
                h.status = status;
                if (this.hinweisFilter && this.hinweisFilter !== status) {
                    this.hinweise = this.hinweise.filter(x => x.id !== h.id);
                }
                if (this.pruef) this.pruef.hinweise_neu += status === 'neu' ? 1 : -1;
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Status konnte nicht geändert werden.');
            }
        },

        // ===== Konfiguration ================================================
        async ladeKonfig() {
            if (!this.isAdmin) return;
            try {
                this.konfig = await api.get('/konfiguration/details');
                this.konfigWerte = Object.fromEntries(this.konfig.map(k => [k.schluessel, k.wert ?? '']));
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Konfiguration konnte nicht geladen werden.');
            }
        },

        istLangtext(schluessel) {
            return schluessel.endsWith('_html') || schluessel === 'website_untertitel';
        },

        async konfigSpeichern() {
            this.konfigSpeichert = true;
            try {
                const r = await api.put('/konfiguration', this.konfigWerte);
                Alpine.store('notify').success(r.geaendert.length ? `${r.geaendert.length} Wert(e) gespeichert.` : 'Keine Änderungen.');
                await this.ladeKonfig();
            } catch (e) {
                Alpine.store('notify').error(e.message || 'Speichern fehlgeschlagen.');
            } finally {
                this.konfigSpeichert = false;
            }
        },

        // ===== Hilfen =======================================================
        steinLink(id) { return this.websiteBase + '/stein/' + id; },
        ortLink(id)   { return this.websiteBase + '/ort/' + id; },

        formatDatum(iso) {
            if (!iso) return '–';
            const d = new Date(iso.replace(' ', 'T') + 'Z');
            return isNaN(d) ? iso : d.toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' });
        },
    }));
});
