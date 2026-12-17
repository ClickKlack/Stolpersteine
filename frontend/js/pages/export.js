document.addEventListener('alpine:init', () => {
    Alpine.data('exportPage', () => ({

        // ----- Aktive Kategorie ----------------------------------------------
        kategorie: 'wikipedia',

        // ----- Wikipedia Sub-Tab ---------------------------------------------
        wpTab:       'export',
        wpTemplates: [],
        tplLaden:    false,
        tplFehler:   null,

        // ----- Linkprüfung (Bestand) -----------------------------------------
        lpLaden:       false,
        lpFehler:      null,
        lpErgebnis:    null,
        lpNurProbleme: false,
        lpTypName:     { verlegeort: 'Verlegeort', stein: 'Stein', person: 'Person', strasse: 'Straße', stadtteil: 'Stadtteil' },

        // ----- Stadtteile mit Wikipedia-Stolpersteinliste --------------------
        stadtteile:    [],
        loading:       false,
        error:         null,

        // ----- Auswahl -------------------------------------------------------
        gewaehlterStadtteil: null,

        // ----- Export-Ergebnis -----------------------------------------------
        exportLaden:   false,
        exportFehler:  null,
        wikitext:      null,
        anzahl:        0,
        wikiseiteName: null,

        // ----- Kopierstatus --------------------------------------------------
        kopiert: false,

        // ----- Wikipedia live (Vergleich) ------------------------------------
        diffLaden:    false,
        diffFehler:   null,
        wikitextLive: null,

        // ----- Diff-Ergebnis -------------------------------------------------
        diffPaare:          null,
        diffNurAenderungen: true,
        diffFormatIgnorieren: true,   // Leerraum/Dateinamen-Schreibweise nicht als Änderung werten
        diffNurFormat:      0,        // Zeilen, die sich nur in der Formatierung unterscheiden

        // ----- Linkprüfung Personenregister (nur Übersichtsseite) ------------
        linkpruefung:          null,
        linkpruefungOffen:     false,

        // ----- OSM -----------------------------------------------------------
        osmTab:              'diff',       // 'diff' | 'templates'
        osmScopes:           [],           // [{id: null, name: 'Gesamte Stadt'}, ...Stadtteile]
        osmGewaehlterScope:  null,         // null = Gesamte Stadt, sonst {id, name}
        osmLaden:            false,
        osmIdsBusy:          false,
        osmFehler:           null,
        osmDiffDaten:        null,
        osmFilter:           'unterschiede', // 'alle' | 'unterschiede' | 'nur_lokal' | 'nur_osm' | 'nicht_freigegeben'
        osmAufgeklappt:      {},
        osmTemplates:        [],
        osmTplLaden:         false,
        osmTplFehler:        null,

        // ----- Verfügbare Platzhalter je Template-Name ----------------------
        tplPlatzhalter: {
            seite: [
                { gruppe: 'Seite', items: [
                    { key: '[[SEITE.STADTTEIL]]',                info: 'Name des Stadtteils' },
                    { key: '[[SEITE.STADTTEIL_WIKIDATA]]',       info: 'Wikidata-ID des Stadtteils' },
                    { key: '[[SEITE.STADTTEIL_WIKIPEDIA]]',      info: 'Wikipedia-Artikel des Stadtteils (Seitentitel)' },
                    { key: '[[SEITE.STADTTEIL_WIKIPEDIA_LINK]]', info: 'Wikipedia-Link des Stadtteils: [[Titel|Name]] oder [[Titel]] wenn identisch' },
                    { key: '[[SEITE.STOLPERSTEINE_WIKIPEDIA]]',  info: 'Wikipedia-Seite der Stolpersteinliste' },
                    { key: '[[SEITE.ZEILEN]]',              info: 'Alle generierten Tabellenzeilen' },
                    { key: '[[SEITE.ANZAHL_ZEILEN]]',       info: 'Anzahl der Stolpersteine' },
                    { key: '[[SEITE.INHALTSVERZEICHNIS]]',  info: 'Buchstaben-Inhaltsverzeichnis {{TOC}} (A–Z) samt {{Anker|…}} für fehlende Buchstaben und Leerzeile danach; leer unter der Grenze aus Website → Konfiguration „wikipedia_verzeichnis_ab“ (Standard 50; leer/0 = nie). Gehört direkt vor {{Stolpersteinliste Tabellenkopf}}' },
                    { key: '[[SEITE.ANZAHL_STOLPERSTEINE]]', info: 'Anzahl mit passendem Wort: „einen Stolperstein“ bzw. „12 Stolpersteine“' },
                    { key: '[[WENN_MEHRERE]]…[[/WENN_MEHRERE]]', info: 'Text dazwischen erscheint nur bei mehr als einem Stolperstein' },
                    { key: '[[SEITE.COMMONS_KATEGORIE]]',   info: 'Commons-Kategorie „Stolpersteine in Stadt-Stadtteil“; leer, wenn sie auf Commons nicht existiert' },
                    { key: '[[SEITE.WEBLINKS]]',            info: 'Abschnitt „== Weblinks ==“ mit {{Commonscat|…}} samt Leerzeile; leer, wenn die Commons-Kategorie nicht existiert' },
                    { key: '[[SEITE.SCHWELLEN]]',           info: 'Abschnitt „== Stolperschwellen ==“ (Template „Stolperschwellen: Abschnitt“) samt Leerzeile; leer, wenn der Stadtteil keine freigegebene Schwelle hat' },
                    { key: '[[SEITE.SCHWELLEN_KATEGORIE]]', info: 'Zeilenumbruch + [[Kategorie:Stolperschwellen in Deutschland|Stadt-Stadtteil]]; leer ohne Schwelle. Gehört direkt hinter die letzte Kategorie' },
                ]},
            ],
            schwellen_abschnitt: [
                { gruppe: 'Stolperschwellen', items: [
                    { key: '[[SCHWELLEN.EINLEITUNG]]', info: 'Einleitungssatz: „Neben den Stolpersteinen erinnert im Stadtteil eine [[Stolperschwelle]] …“ (Einzahl/Mehrzahl)' },
                    { key: '[[SCHWELLEN.ZEILEN]]',     info: 'Alle Tabellenzeilen (Template „Stolperschwellen: Tabellenzeile“), nach Bezeichnung sortiert' },
                    { key: '[[SCHWELLEN.ANZAHL]]',     info: 'Anzahl der Schwellen im Stadtteil' },
                ]},
            ],
            zeile_schwelle: [
                { gruppe: 'Stolperschwelle', items: [
                    { key: '[[SCHWELLE.BEZEICHNUNG]]',      info: 'Bezeichnung, z. B. „Landgericht Magdeburg“ (für Name = … der Zeilenvorlage)' },
                    { key: '[[SCHWELLE.BEZEICHNUNG_LINK]]', info: 'Bezeichnung als Wikipedia-Link [[Artikel|Bezeichnung]], ohne Artikel nur der Text' },
                    { key: '[[SCHWELLE.WIKIPEDIA_NAME]]',   info: 'Wikipedia-Artikel zur Institution' },
                    { key: '[[SCHWELLE.BESCHREIBUNG]]',     info: 'Beschreibung (Wikitext, Straßen mit Lemma verlinkt)' },
                    { key: '[[SCHWELLE.ANZAHL]]',           info: 'Anzahl der Menschen, an die die Schwelle erinnert; leer, wenn unbekannt' },
                    { key: '[[SCHWELLE.PERSONEN]]',         info: 'Genannte Personen „Vorname Nachname (Bemerkung)“, mit Personenartikel verlinkt, durch Komma getrennt' },
                    { key: '[[SCHWELLE.ANMERKUNGEN]]',      info: 'Für die Spalte Anmerkungen, mit <br /> getrennt: „Erinnert an N Menschen.“, Beschreibung, „Genannt: …“, „Siehe auch: [[Artikel|Bezeichnung]].“ – jeweils nur, wenn vorhanden' },
                ]},
                { gruppe: 'Ort und Stein (wie im Zeilen-Template)', items: [
                    { key: '[[ORT.ADRESSE_WIKIPEDIA]]', info: 'Straße als Wikipedia-Link + Hausnummer + Beschreibung; Hinweis zum Eintrag folgt nach <br /><br />' },
                    { key: '[[STEIN.INSCHRIFT_BR]]',    info: 'Inschrift in Großbuchstaben, Zeilenumbrüche als <br />' },
                    { key: '[[STEIN.VERLEGEDATUM]]',    info: 'Verlegedatum (DD.MM.YYYY)' },
                    { key: '[[STEIN.LAT]]',             info: 'Breitengrad' },
                    { key: '[[STEIN.LON]]',             info: 'Längengrad' },
                    { key: '[[STEIN.WIKIMEDIA_COMMONS]]', info: 'Commons-Dateiname (leer → Bilderwunsch der Vorlage)' },
                ]},
            ],
            uebersicht: [
                { gruppe: 'Übersicht', items: [
                    { key: '[[UEBERSICHT.STADTTEIL_ZEILEN]]',    info: 'Alle Zeilen der Stadtteiltabelle (aus dem Template „Übersicht: Tabellenzeile“)' },
                    { key: '[[UEBERSICHT.ANZAHL_STEINE]]',       info: 'Summe der freigegebenen Steine (ohne Zustand „kein Stein“)' },
                    { key: '[[UEBERSICHT.ANZAHL_OHNE_STEIN]]',   info: 'Summe der Erinnerungen ohne Stein (Zustand „kein Stein“); leer bei 0' },
                    { key: '[[UEBERSICHT.ANZAHL_PERSONEN]]',     info: 'Anzahl der Einträge im Personenregister' },
                    { key: '[[UEBERSICHT.REGISTER_NAVIGATION]]', info: 'Buchstabenleiste [[#A|A]] · [[#B|B]] … (nur vorhandene Buchstaben)' },
                    { key: '[[UEBERSICHT.REGISTER]]',            info: 'Alle Register-Abschnitte (aus dem Template „Register: Abschnitt“)' },
                    { key: '[[UEBERSICHT.SEITE]]',               info: 'Titel der Übersichtsseite (Konfiguration „wikipedia_seite“)' },
                    { key: '[[UEBERSICHT.DATUM]]',               info: 'Heutiges Datum, z. B. 13. Dezember 2026' },
                    { key: '[[UEBERSICHT.ANZAHL_SCHWELLEN]]',    info: 'Summe der freigegebenen Stolperschwellen; leer bei 0' },
                ]},
            ],
            uebersicht_zeile: [
                { gruppe: 'Stadtteil', items: [
                    { key: '[[STADTTEIL.LINK]]',              info: 'Link auf die Stadtteilliste: [[Liste…|Stadtteil]]' },
                    { key: '[[STADTTEIL.NAME]]',              info: 'Name des Stadtteils' },
                    { key: '[[STADTTEIL.LISTE]]',             info: 'Titel der Stadtteilliste auf Wikipedia' },
                    { key: '[[STADTTEIL.ANZAHL_STEINE]]',     info: 'Freigegebene Steine (ohne Zustand „kein Stein“); leer bei 0' },
                    { key: '[[STADTTEIL.ANZAHL_OHNE_STEIN]]', info: 'Erinnerungen ohne Stein (Zustand „kein Stein“); leer bei 0' },
                    { key: '[[STADTTEIL.ANZAHL_SCHWELLEN]]',  info: 'Freigegebene Stolperschwellen als Link auf den Abschnitt der Stadtteilliste: [[Liste…#Stolperschwellen|1]]; leer bei 0' },
                ]},
            ],
            register_abschnitt: [
                { gruppe: 'Register', items: [
                    { key: '[[REGISTER.BUCHSTABE]]', info: 'Anfangsbuchstabe A–Z (Umlaute wie Grundbuchstabe), sonst #' },
                    { key: '[[REGISTER.EINTRAEGE]]', info: 'Alle Einträge dieses Buchstabens (aus dem Template „Register: Eintrag“)' },
                    { key: '[[REGISTER.ANZAHL]]',    info: 'Anzahl der Einträge dieses Buchstabens' },
                ]},
            ],
            register_eintrag: [
                { gruppe: 'Register', items: [
                    { key: '[[REGISTER.LINK]]',  info: 'Link auf die Zeile in der Stadtteilliste: [[Liste…#Titel Vorname Nachname|Nachname, Titel Vorname]]' },
                    { key: '[[REGISTER.ANKER]]', info: 'Sprungziel „Titel Vorname Nachname“ (Koordinaten-Beschriftung der Zeilenvorlage)' },
                    { key: '[[REGISTER.NAME]]',  info: 'Anzeigename „Nachname, Titel Vorname“' },
                ]},
                { gruppe: 'Person', items: [
                    { key: '[[PERSON.NACHNAME]]',    info: 'Nachname' },
                    { key: '[[PERSON.VORNAME]]',     info: 'Vorname' },
                    { key: '[[PERSON.TITEL]]',       info: 'Akademischer Titel' },
                    { key: '[[PERSON.GEBURTSNAME]]', info: 'Geburtsname' },
                ]},
                { gruppe: 'Stadtteil', items: [
                    { key: '[[STADTTEIL.NAME]]',  info: 'Name des Stadtteils' },
                    { key: '[[STADTTEIL.LISTE]]', info: 'Titel der Stadtteilliste auf Wikipedia' },
                ]},
            ],
            zeile: [
                { gruppe: 'Person', items: [
                    { key: '[[PERSON.NAME_VOLL]]',           info: 'Nachname, Titel Vorname (geb. Geburtsname)' },
                    { key: '[[PERSON.NAME_VOLL_WIKIPEDIA]]', info: 'Wie NAME_VOLL, aber als Wikipedia-Link: [[Artikelname|Nachname, Titel Vorname]]' },
                    { key: '[[PERSON.TITEL]]',          info: 'Akademischer Titel, z. B. Dr.' },
                    { key: '[[PERSON.VORNAME]]',        info: 'Vorname' },
                    { key: '[[PERSON.NACHNAME]]',       info: 'Nachname' },
                    { key: '[[PERSON.GEBURTSNAME]]',    info: 'Geburtsname' },
                    { key: '[[PERSON.GEBURTSDATUM]]',   info: 'Geburtsdatum (deutsch formatiert)' },
                    { key: '[[PERSON.STERBEDATUM]]',    info: 'Sterbedatum (deutsch formatiert)' },
                    { key: '[[PERSON.BIOGRAFIE_KURZ]]', info: 'Kurzbiografie' },
                    { key: '[[PERSON.BIOGRAFIE_LANG]]', info: 'Biografie: Kurztext + Link zum Biografie-Dokument (kombiniert)' },
                    { key: '[[PERSON.WIKIPEDIA_NAME]]', info: 'Wikipedia-Artikel der Person' },
                    { key: '[[PERSON.WIKIDATA_ID]]',    info: 'Wikidata-ID der Person' },
                ]},
                { gruppe: 'Ort', items: [
                    { key: '[[ORT.ADRESSE]]',              info: 'Straße + Hausnummer + Beschreibung (kombiniert). Im Wikipedia-Export: Hinweis zum Eintrag ersetzt sie bei Zustand „kein Stein“, sonst folgt er nach <br /><br />. Wikitext der Beschreibung nur im Wikipedia-Export, sonst als reiner Text' },
                    { key: '[[ORT.ADRESSE_WIKIPEDIA]]',    info: 'Wie ADRESSE, aber Straßenname als Wikipedia-Link: [[Artikelname|Straße]] Hausnummer; weitere Straßen mit Lemma in der Beschreibung werden ebenfalls verlinkt (je Straße einmal). Hinweis zum Eintrag wie bei ADRESSE' },
                    { key: '[[ORT.STRASSE]]',              info: 'Straßenname' },
                    { key: '[[ORT.HAUSNUMMER]]',           info: 'Hausnummer (optional)' },
                    { key: '[[ORT.STRASSE_WIKIPEDIA]]',    info: 'Wikipedia-Artikel der Straße' },
                    { key: '[[ORT.STADTTEIL]]',            info: 'Stadtteil' },
                    { key: '[[ORT.STADT_STADTTEIL]]', info: 'Stadt-Stadtteil, z. B. „Magdeburg-Altstadt“' },
                    { key: '[[ORT.PLZ]]',                  info: 'Postleitzahl' },
                    { key: '[[ORT.BESCHREIBUNG]]',         info: 'Beschreibung des Verlegeorts (Wikilinks/<br /> nur im Wikipedia-Export, sonst als reiner Text). Im Wikipedia-Export werden Straßen mit Lemma automatisch verlinkt' },
                    { key: '[[ORT.BEMERKUNG_HISTORISCH]]', info: 'Historische Bemerkung' },
                    { key: '[[ORT.FOTO]]',                 info: 'Commons-Dateiname des Verlegeort-Fotos (Hauptbild, sonst erstes Foto mit Commons-Datei); leer, wenn keins auf Commons liegt' },
                    { key: '[[ORT.FOTO_AUTOR]]',           info: 'Autor des Verlegeort-Fotos (leer bei eigenen Fotos)' },
                    { key: '[[ORT.FOTO_LIZENZ]]',          info: 'Lizenzname des Verlegeort-Fotos' },
                    { key: '[[ORT.FOTO_LIZENZ_URL]]',      info: 'Lizenz-URL des Verlegeort-Fotos' },
                ]},
                { gruppe: 'Stein', items: [
                    { key: '[[STEIN.INSCHRIFT_BR]]',      info: 'Inschrift in Großbuchstaben, Zeilenumbrüche als <br />' },
                    { key: '[[STEIN.INSCHRIFT]]',         info: 'Inschrift in Großbuchstaben' },
                    { key: '[[STEIN.VERLEGEDATUM]]',      info: 'Verlegedatum (DD.MM.YYYY)' },
                    { key: '[[STEIN.ANKER]]',             info: 'Nur Wikipedia: Buchstabe (A, B, …) bei der ersten Zeile eines Anfangsbuchstabens, sonst leer – für Anker = … (Sprungziel des Inhaltsverzeichnisses)' },
                    { key: '[[STEIN.HINWEIS]]',           info: 'Öffentlicher Hinweis zum Eintrag (z. B. „Kein Stein in Magdeburg …“); Wikitext nur im Wikipedia-Export, sonst als reiner Text' },
                    { key: '[[STEIN.LAT]]',               info: 'Breitengrad' },
                    { key: '[[STEIN.LON]]',               info: 'Längengrad' },
                    { key: '[[STEIN.WIKIMEDIA_COMMONS]]', info: 'Wikimedia-Commons-Dateiname' },
                    { key: '[[STEIN.FOTO_AUTOR]]',        info: 'Foto-Autor' },
                    { key: '[[STEIN.FOTO_LIZENZ]]',       info: 'Foto-Lizenzname' },
                    { key: '[[STEIN.FOTO_LIZENZ_URL]]',   info: 'Foto-Lizenz-URL' },
                    { key: '[[STEIN.WIKIDATA_ID]]',       info: 'Wikidata-ID des Steins' },
                    { key: '[[STEIN.OSM_ID]]',            info: 'OpenStreetMap-ID' },
                    { key: '[[STEIN.STATUS]]',            info: 'Status' },
                    { key: '[[STEIN.ZUSTAND]]',           info: 'Zustand' },
                ]},
                { gruppe: 'Dokument (Biografie)', items: [
                    { key: '[[DOK.URL]]',         info: 'URL des Biografie-Dokuments' },
                    { key: '[[DOK.DATEINAME]]',   info: 'Dateiname des Dokuments' },
                    { key: '[[DOK.LIZENZ]]',      info: 'Quellenangabe (Domain)' },
                    { key: '[[DOK.TYP_GROESSE]]', info: 'Typ und Größe, z.B. (PDF; 173,1 kB)' },
                    { key: '[[DOK.GROESSE_KB]]',  info: 'Dateigröße, z.B. 173,1 kB' },
                ]},
            ],
        },

        async init() {
            this.loading = true;
            this.error   = null;
            try {
                const [alle, mitSteinen] = await Promise.all([
                    api.get('/adressen/alle-stadtteile'),
                    api.get('/adressen/alle-stadtteile?mit_freigegebenen_steinen=1'),
                ]);
                this.stadtteile = alle.filter(st => st.wikipedia_stolpersteine);
                // OSM-Scopes: Gesamte Stadt + nur Stadtteile mit freigegebenen Steinen
                this.osmScopes = [
                    { id: null, name: 'Gesamte Stadt' },
                    ...mitSteinen.map(st => ({ id: st.id, name: st.name })),
                ];
                this.osmGewaehlterScope = this.osmScopes[0];
            } catch (e) {
                this.error = e.message || 'Stadtteile konnten nicht geladen werden.';
            } finally {
                this.loading = false;
            }
        },

        kategorieWaehlen(kat) {
            this.kategorie           = kat;
            this.wikitext            = null;
            this.exportFehler        = null;
            this.kopiert             = false;
            this.gewaehlterStadtteil = null;
            if (kat === 'openstreetmap' && this.osmScopes.length === 0) {
                this.osmGewaehlterScope = { id: null, name: 'Gesamte Stadt' };
            }
        },

        // ----- Linkprüfung (Bestand) -----------------------------------------
        get lpGefiltert() {
            if (!this.lpErgebnis) return [];
            if (!this.lpNurProbleme) return this.lpErgebnis.eintraege;
            const hinweis = b => b.art === 'link' && (b.status === 'weiterleitung' || b.automatisch);
            return this.lpErgebnis.eintraege
                .map(e => ({ ...e, befunde: e.befunde.filter(b => !hinweis(b)) }))
                .filter(e => e.befunde.length > 0);
        },

        async linkpruefung() {
            this.lpLaden  = true;
            this.lpFehler = null;
            try {
                this.lpErgebnis = await api.get('/wikipedia/pruefen-bestand');
            } catch (e) {
                this.lpFehler = 'Prüfung fehlgeschlagen: ' + (e.message || e);
            } finally {
                this.lpLaden = false;
            }
        },

        lpOeffnen(e) {
            const ziel = { verlegeort: 'verlegeorte', stein: 'stolpersteine', person: 'personen', strasse: 'adressen', stadtteil: 'adressen' }[e.typ];
            navigateTo(ziel, ['verlegeort', 'stein', 'person'].includes(e.typ) ? { openEditId: e.id } : {});
        },

        async wpTabWaehlen(tab) {
            this.wpTab = tab;
            if (tab === 'templates' && this.wpTemplates.length === 0) {
                await this.ladeWpTemplates();
            }
        },

        async ladeWpTemplates() {
            this.tplLaden  = true;
            this.tplFehler = null;
            try {
                const liste = await api.get('/templates?zielsystem=wikipedia');
                this.wpTemplates = liste.map(t => ({ ...t, _saving: false, _fehler: null, _ok: false }));
            } catch (e) {
                this.tplFehler = e.message || 'Templates konnten nicht geladen werden.';
            } finally {
                this.tplLaden = false;
            }
        },

        async templateSpeichern(tpl) {
            tpl._saving = true;
            tpl._fehler = null;
            tpl._ok     = false;
            try {
                const updated = await api.put('/templates/' + tpl.id, { inhalt: tpl.inhalt });
                const neueVersion = updated.id !== tpl.id;
                tpl.id           = updated.id;
                tpl.version      = updated.version;
                tpl.geaendert_am = updated.geaendert_am;
                tpl._ok      = neueVersion ? '✓ Gespeichert als Version ' + updated.version : '✓ Keine Änderung – Version unverändert';
                setTimeout(() => { tpl._ok = false; }, 3000);
            } catch (e) {
                tpl._fehler = e.message || 'Speichern fehlgeschlagen.';
            } finally {
                tpl._saving = false;
            }
        },

        async vergleichen() {
            if (!this.gewaehlterStadtteil) return;
            this.diffLaden    = true;
            this.diffFehler   = null;
            this.wikitextLive = null;
            this.diffPaare    = null;
            this.linkpruefung = null;
            try {
                const result = await api.get('/export/wikipedia/diff' + this.exportQuery());
                this.linkpruefung      = result.linkpruefung ?? null;
                this.linkpruefungOffen = false;
                if (this.istUebersicht()) this.gewaehlterStadtteil.wikipedia_stolpersteine = result.seitenname;
                this.wikiseiteName = result.seitenname || this.wikiseiteName;
                if (!result.live) {
                    this.diffFehler = 'Wikipedia-Seite "' + result.seitenname + '" konnte nicht abgerufen werden.';
                    return;
                }
                this.wikitextLive = result.live;
                if (this.wikitext) this.berechneDiffPaare();
            } catch (e) {
                this.diffFehler = e.message || 'Vergleich fehlgeschlagen.';
            } finally {
                this.diffLaden = false;
            }
        },

        berechneDiffPaare() {
            const esc     = s => s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
            const toLines = s => {
                const lines = (s || '')
                    .replace(/\r\n/g, '\n').replace(/\r/g, '\n')
                    .normalize('NFC')
                    .split('\n');
                if (lines.length && lines[lines.length - 1] === '') lines.pop();
                return lines;
            };
            const charHtml = (liveStr, lokalStr) => {
                let lh = '', kh = '';
                for (const c of Diff.diffChars(liveStr, lokalStr)) {
                    const v = esc(c.value);
                    if      (c.added)   kh += `<mark style="background:rgba(0,160,100,0.3);border-radius:2px;padding:0 1px;">${v}</mark>`;
                    else if (c.removed) lh += `<mark style="background:rgba(210,100,0,0.3);border-radius:2px;padding:0 1px;">${v}</mark>`;
                    else { kh += v; lh += v; }
                }
                return { lokalHtml: kh, liveHtml: lh };
            };

            const liveLines  = toLines(this.wikitextLive);
            const lokalLines = toLines(this.wikitext);
            if (!liveLines.length || !lokalLines.length) { this.diffPaare = null; return; }

            const ignorieren = this.diffFormatIgnorieren;
            const norm = l => this.diffNormalisieren(l);
            const changes = Diff.diffArrays(liveLines, lokalLines,
                ignorieren ? { comparator: (a, b) => a === b || norm(a) === norm(b) } : {});
            const paare = [];
            let nurFormat = 0;
            let iLive = 0, iLokal = 0;   // Positionen in den Originalzeilen
            let i = 0;
            while (i < changes.length) {
                const block = changes[i];
                if (!block.added && !block.removed) {
                    // Originalzeilen beider Seiten zeigen; können sich in der Formatierung unterscheiden
                    for (let k = 0; k < block.count; k++) {
                        const live  = liveLines[iLive++];
                        const lokal = lokalLines[iLokal++];
                        if (live === lokal) {
                            paare.push({ lokal, live, lokalHtml: esc(lokal), liveHtml: esc(live), typ: 'gleich' });
                        } else {
                            nurFormat++;
                            paare.push({ lokal, live, ...charHtml(live, lokal), typ: 'format' });
                        }
                    }
                    i++;
                } else {
                    const removedLines = [];
                    const addedLines   = [];
                    while (i < changes.length && (changes[i].added || changes[i].removed)) {
                        if (changes[i].removed) { removedLines.push(...changes[i].value); iLive  += changes[i].count; }
                        else                    { addedLines.push(...changes[i].value);   iLokal += changes[i].count; }
                        i++;
                    }
                    const max = Math.max(removedLines.length, addedLines.length);
                    for (let j = 0; j < max; j++) {
                        const lokal = j < addedLines.length   ? addedLines[j]   : null;
                        const live  = j < removedLines.length ? removedLines[j] : null;
                        const html  = (lokal !== null && live !== null)
                            ? charHtml(live, lokal)
                            : { lokalHtml: lokal !== null ? esc(lokal) : null,
                                liveHtml:  live  !== null ? esc(live)  : null };
                        paare.push({ lokal, live, ...html, typ: 'geaendert' });
                    }
                }
            }
            this.diffPaare   = paare;
            this.diffNurFormat = nurFormat;
        },

        // Zeile für „Formatierung ignorieren“ vereinheitlichen:
        // Leerraum (auch um = und |, vor <br />), Dateinamen mit _ bzw. %-Kodierung,
        // Großschreibung des ersten Buchstabens bei Vorlagennamen.
        diffNormalisieren(zeile) {
            let z = zeile.normalize('NFC');
            // Datei-Parameter (Bild, BildHaus) und [[Datei:…]]: _ → Leerzeichen, %XX dekodieren
            const datei = s => { try { s = decodeURIComponent(s); } catch { /* ungültige Kodierung: so lassen */ } return s.replace(/_/g, ' '); };
            z = z.replace(/^(\s*\|?\s*Bild(?:Haus)?\s*=)(.*)$/, (m, k, v) => k + datei(v));
            z = z.replace(/\[\[(Datei|File|Bild):([^|\]]+)/gi, (m, ns, name) => '[[' + ns + ':' + datei(name));
            // Vorlagenname: erster Buchstabe groß ({{commonscat|…}} = {{Commonscat|…}})
            z = z.replace(/\{\{\s*([a-zäöü])/g, (m, c) => '{{' + c.toUpperCase());
            return z
                .replace(/\s+/g, ' ')
                .replace(/\s*=\s*/g, '=')
                .replace(/\s*\|\s*/g, '|')
                .replace(/\s*(<br\s*\/?>)\s*/gi, '<br />')
                .trim();
        },

        // =====================================================================
        // OSM-Methoden
        // =====================================================================

        async osmTabWaehlen(tab) {
            this.osmTab = tab;
            if (tab === 'templates' && this.osmTemplates.length === 0) {
                await this.ladeOsmTemplates();
            }
        },

        async ladeOsmTemplates() {
            this.osmTplLaden  = true;
            this.osmTplFehler = null;
            try {
                const liste = await api.get('/templates?zielsystem=osm');
                this.osmTemplates = liste.map(t => ({ ...t, _saving: false, _fehler: null, _ok: false }));
            } catch (e) {
                this.osmTplFehler = e.message || 'OSM-Templates konnten nicht geladen werden.';
            } finally {
                this.osmTplLaden = false;
            }
        },

        async osmTemplateSpeichern(tpl) {
            tpl._fehler = null;
            tpl._ok     = false;

            // JSON-Validierung für Tags-Template
            if (tpl.name === 'tags' || tpl.name === 'tags_schwelle') {
                try {
                    const parsed = JSON.parse(tpl.inhalt);
                    if (typeof parsed !== 'object' || Array.isArray(parsed)) {
                        tpl._fehler = 'Ungültiges JSON: Muss ein Objekt sein.';
                        return;
                    }
                } catch (e) {
                    tpl._fehler = 'Ungültiges JSON: ' + e.message;
                    return;
                }
            }
            if (tpl.name === 'ignorieren') {
                try {
                    const parsed = JSON.parse(tpl.inhalt);
                    if (!Array.isArray(parsed) || parsed.some(t => typeof t !== 'string')) {
                        tpl._fehler = 'Ungültiges JSON: Muss eine Liste von Tag-Namen sein, z. B. ["object:*"].';
                        return;
                    }
                } catch (e) {
                    tpl._fehler = 'Ungültiges JSON: ' + e.message;
                    return;
                }
            }

            tpl._saving = true;
            try {
                const updated = await api.put('/templates/' + tpl.id, { inhalt: tpl.inhalt });
                const neueVersion = updated.id !== tpl.id;
                tpl.id           = updated.id;
                tpl.version      = updated.version;
                tpl.geaendert_am = updated.geaendert_am;
                tpl._ok = neueVersion ? '✓ Gespeichert als Version ' + updated.version : '✓ Keine Änderung – Version unverändert';
                setTimeout(() => { tpl._ok = false; }, 3000);
            } catch (e) {
                tpl._fehler = e.message || 'Speichern fehlgeschlagen.';
            } finally {
                tpl._saving = false;
            }
        },

        osmScopeWaehlen(scope) {
            this.osmGewaehlterScope = scope;
            this.osmDiffDaten = null;
            this.osmFehler    = null;
        },

        async osmAbgleichen() {
            this.osmLaden    = true;
            this.osmFehler   = null;
            this.osmDiffDaten = null;
            this.osmAufgeklappt = {};
            try {
                const scopeId = this.osmGewaehlterScope?.id;
                const url = scopeId !== null && scopeId !== undefined
                    ? '/export/osm/diff?stadtteil_id=' + scopeId
                    : '/export/osm/diff';
                this.osmDiffDaten = await api.get(url);
            } catch (e) {
                this.osmFehler = e.message || 'OSM-Abgleich fehlgeschlagen.';
            } finally {
                this.osmLaden = false;
            }
        },

        osmHerunterladen() {
            const scopeId = this.osmGewaehlterScope?.id;
            const url = CONFIG.apiBase + '/export/osm/datei'
                + (scopeId !== null && scopeId !== undefined ? '?stadtteil_id=' + scopeId : '');
            const a = document.createElement('a');
            a.href     = url;
            a.download = scopeId ? 'stolpersteine-stadtteil-' + scopeId + '.osm' : 'stolpersteine-gesamt.osm';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        },

        osmToggleZeile(lokalId) {
            this.osmAufgeklappt[lokalId] = !this.osmAufgeklappt[lokalId];
        },

        osmGefilterteGematchte() {
            if (!this.osmDiffDaten) return [];
            const alle = this.osmDiffDaten.gematchte;
            if (this.osmFilter === 'alle' || this.osmFilter === 'unterschiede') {
                return this.osmFilter === 'unterschiede'
                    ? alle.filter(g => g.hat_unterschiede)
                    : alle;
            }
            return alle;
        },

        osmMatchLabel(typ) {
            return { osm_id: 'ID', wikidata: 'Wikidata', name: 'Name + Ort', koordinaten: 'Koord. – unsicher' }[typ] || typ;
        },

        osmSichereZuordnungen() {
            if (!this.osmDiffDaten) return [];
            return this.osmDiffDaten.gematchte.filter(g => g.sicher && g.match_typ !== 'osm_id');
        },

        // Übernimmt OSM-IDs (nur das Feld osm_id) und markiert die Zeilen im Diff als ID-Match.
        async osmIdsSpeichern(paare) {
            if (paare.length === 0 || this.osmIdsBusy) return;
            this.osmIdsBusy = true;
            try {
                const res = await api.post('/export/osm/ids', {
                    zuordnungen: paare.map(p => ({ lokal_id: p.lokal_id, osm_id: p.osm_id })),
                });
                const ok = new Set((res.ergebnis || []).filter(r => r.ok).map(r => r.lokal_id));
                for (const g of this.osmDiffDaten?.gematchte || []) {
                    if (!ok.has(g.lokal_id)) continue;
                    const z = this.osmDiffDaten.zusammenfassung;
                    const feld = { wikidata: 'gematched_wikidata', name: 'gematched_name', koordinaten: 'gematched_koordinaten' }[g.match_typ];
                    if (feld && z[feld] > 0) z[feld]--;
                    if (g.sicher && z.uebernehmbar > 0) z.uebernehmbar--;
                    z.gematched_osm_id++;
                    g.match_typ    = 'osm_id';
                    g.sicher       = false;
                    g.osm_id_lokal = g.osm_id;
                }
                const fehler = (res.ergebnis || []).filter(r => !r.ok);
                if (fehler.length) {
                    alert('Nicht übernommen: ' + fehler.map(f => 'Stein ' + f.lokal_id + ' (' + f.fehler + ')').join(', '));
                }
            } catch (e) {
                alert('Fehler beim Übernehmen der OSM-IDs: ' + (e.message || 'Unbekannter Fehler'));
            } finally {
                this.osmIdsBusy = false;
            }
        },

        osmIdUebernehmen(lokalId, osmId) {
            return this.osmIdsSpeichern([{ lokal_id: lokalId, osm_id: osmId }]);
        },

        osmAlleSicherenUebernehmen() {
            const paare = this.osmSichereZuordnungen();
            if (!confirm(paare.length + ' OSM-ID(s) übernehmen (Zuordnung über Wikidata bzw. Name + Ort)?')) return;
            return this.osmIdsSpeichern(paare);
        },

        osmTagFarbe(diff) {
            if (diff.ignoriert) return 'color:var(--pico-muted-color); font-style:italic;';
            if (diff.gleich) return 'color:var(--pico-color-green-500,#2d9c55)';
            if (diff.in_lokal && diff.in_osm) return 'color:var(--pico-color-orange-500,#d97706)';
            if (diff.in_lokal && !diff.in_osm) return 'color:var(--pico-color-red-500,#dc2626)';
            return 'color:var(--pico-color-blue-500,#2563eb)';
        },

        osmKoordFarbe(abstandM) {
            if (abstandM === null) return '';
            if (abstandM > 15) return 'color:var(--pico-color-red-500,#dc2626)';
            if (abstandM > 5)  return 'color:var(--pico-color-orange-500,#d97706)';
            return '';
        },

        osmPlatzhalter: {
            abfrage: [
                { gruppe: 'Stadt', items: [
                    { key: '[[STADT.NAME]]', info: 'Stadtname aus der Konfiguration' },
                ]},
            ],
            tags: [
                { gruppe: 'Person', items: [
                    { key: '[[PERSON.NAME_OSM]]',    info: 'Titel Vorname Nachname, ohne Geburtsname – OSM-Format (für name)' },
                    { key: '[[PERSON.NAME_GEBURT]]', info: 'Titel Vorname Geburtsname; leer ohne Geburtsname' },
                    { key: '[[PERSON.NAME_VOLL]]',   info: 'Nachname, Titel Vorname geb. Geburtsname – Wikipedia-Format' },
                    { key: '[[PERSON.TITEL]]',       info: 'Akademischer Titel, z. B. Dr.' },
                    { key: '[[PERSON.VORNAME]]',     info: 'Vorname' },
                    { key: '[[PERSON.NACHNAME]]',    info: 'Nachname' },
                    { key: '[[PERSON.WIKIDATA_ID]]', info: 'Wikidata-ID der Person (für subject:wikidata)' },
                    { key: '[[PERSON.SORTIERNAME]]', info: 'Nachname, Vorname (für sorting_name)' },
                    { key: '[[PERSON.GEBURTSDATUM_ISO]]', info: 'Geburtsdatum ISO nach Genauigkeit: 1908 / 1908-03 / 1908-03-15 (für person:date_of_birth)' },
                    { key: '[[PERSON.STERBEDATUM_ISO]]',  info: 'Sterbedatum ISO nach Genauigkeit (für person:date_of_death)' },
                ]},
                { gruppe: 'Ort', items: [
                    { key: '[[ORT.STRASSE]]',    info: 'Straßenname (für object:street)' },
                    { key: '[[ORT.HAUSNUMMER]]', info: 'Hausnummer (für object:housenumber)' },
                    { key: '[[ORT.PLZ]]',        info: 'Postleitzahl (für object:postcode)' },
                    { key: '[[ORT.STADTTEIL]]',  info: 'Stadtteil (für object:suburb)' },
                    { key: '[[ORT.ADRESSE_KURZ]]', info: 'Straße Hausnummer, Stadt (für memorial:addr)' },
                    { key: '[[ORT.STADT]]',      info: 'Stadtname (für object:city)' },
                ]},
                { gruppe: 'Stein', items: [
                    { key: '[[STEIN.INSCHRIFT_OSM]]',      info: 'Inschrift fortlaufend, Zeilenumbrüche als Leerzeichen (für inscription)' },
                    { key: '[[STEIN.INSCHRIFT_ORIGINAL]]', info: 'Inschrift wie in der DB, Zeilenumbrüche als " | "' },
                    { key: '[[STEIN.INSCHRIFT]]',          info: 'Inschrift in Großbuchstaben' },
                    { key: '[[STEIN.VERLEGEDATUM_ISO]]',   info: 'Verlegedatum ISO YYYY-MM-DD (für start_date)' },
                    { key: '[[STEIN.WIKIDATA_ID]]',        info: 'Wikidata-ID des Steins (für wikidata)' },
                    { key: '[[STEIN.OSM_ID]]',             info: 'OSM-ID' },
                    { key: '[[STEIN.WIKIMEDIA_COMMONS_URL]]', info: 'Link auf die Commons-Dateiseite (für image)' },
                    { key: '[[STEIN.WIKIMEDIA_COMMONS]]',  info: 'Wikimedia-Commons-Dateiname ohne „File:“ (für wikimedia_commons: "File:[[STEIN.WIKIMEDIA_COMMONS]]"; Tag entfällt, wenn alle Platzhalter leer sind)' },
                ]},
                { gruppe: 'Dokument', items: [
                    { key: '[[DOK.URL]]', info: 'URL des Biografie-Dokuments der Person (für website); leer = Tag wird weggelassen' },
                ]},
            ],
            tags_schwelle: [
                { gruppe: 'Stolperschwelle', items: [
                    { key: '[[SCHWELLE.BEZEICHNUNG]]',    info: 'Bezeichnung der Schwelle (für name)' },
                    { key: '[[SCHWELLE.WIKIPEDIA_NAME]]', info: 'Wikipedia-Artikel zur Institution (für subject:wikipedia: "de:[[SCHWELLE.WIKIPEDIA_NAME]]"; Tag entfällt, wenn leer)' },
                ]},
                { gruppe: 'Ort', items: [
                    { key: '[[ORT.STRASSE]]',    info: 'Straßenname (für object:street)' },
                    { key: '[[ORT.HAUSNUMMER]]', info: 'Hausnummer (für object:housenumber)' },
                    { key: '[[ORT.PLZ]]',        info: 'Postleitzahl (für object:postcode)' },
                    { key: '[[ORT.STADTTEIL]]',  info: 'Stadtteil (für object:suburb)' },
                    { key: '[[ORT.ADRESSE_KURZ]]', info: 'Straße Hausnummer, Stadt (für memorial:addr)' },
                    { key: '[[ORT.STADT]]',      info: 'Stadtname (für object:city)' },
                ]},
                { gruppe: 'Schwelle (Datensatz)', items: [
                    { key: '[[STEIN.INSCHRIFT_OSM]]',      info: 'Inschrift fortlaufend, Zeilenumbrüche als Leerzeichen (für inscription)' },
                    { key: '[[STEIN.VERLEGEDATUM_ISO]]',   info: 'Verlegedatum ISO YYYY-MM-DD (für start_date)' },
                    { key: '[[STEIN.WIKIDATA_ID]]',        info: 'Wikidata-ID der Schwelle (für wikidata)' },
                    { key: '[[STEIN.OSM_ID]]',             info: 'OSM-ID' },
                    { key: '[[STEIN.WIKIMEDIA_COMMONS_URL]]', info: 'Link auf die Commons-Dateiseite (für image)' },
                    { key: '[[STEIN.WIKIMEDIA_COMMONS]]',  info: 'Wikimedia-Commons-Dateiname ohne „File:“ (für wikimedia_commons)' },
                ]},
            ],
        },

        osmPlatzhalterEinfuegen(tpl, placeholder) {
            const ta = document.getElementById('osm-tpl-textarea-' + tpl.id);
            if (ta) {
                ta.focus();
                document.execCommand('insertText', false, placeholder);
            } else {
                tpl.inhalt += placeholder;
            }
        },

        // =====================================================================
        // Ende OSM-Methoden
        // =====================================================================

        platzhalterEinfuegen(tpl, placeholder) {
            const ta = document.getElementById('tpl-textarea-' + tpl.id);
            // Block-Platzhalter „[[X]]…[[/X]]“ umschließen den markierten Text
            if (placeholder.includes('…')) {
                const [anfang, ende] = placeholder.split('…');
                const markiert = ta ? ta.value.substring(ta.selectionStart, ta.selectionEnd) : '';
                placeholder = anfang + markiert + ende;
            }
            if (ta) {
                ta.focus();
                document.execCommand('insertText', false, placeholder);
                // tpl.inhalt wird via 'input'-Event durch x-model automatisch aktualisiert
            } else {
                tpl.inhalt += placeholder;
            }
        },

        // Pseudo-Eintrag für die Übersichtsseite der ganzen Stadt
        UEBERSICHT: { id: 'uebersicht', name: 'Übersichtsseite (ganze Stadt)', wikipedia_stolpersteine: null },

        istUebersicht() {
            return this.gewaehlterStadtteil?.id === 'uebersicht';
        },

        // Query-String für Export- und Diff-Aufrufe
        exportQuery() {
            return this.istUebersicht()
                ? '?uebersicht=1'
                : '?stadtteil_id=' + this.gewaehlterStadtteil.id;
        },

        osmTemplateTitel(name) {
            return {
                abfrage:       'Overpass-Abfrage (abfrage)',
                tags:          'Tag-Mapping Stolpersteine (tags)',
                tags_schwelle: 'Tag-Mapping Stolperschwellen (tags_schwelle)',
                ignorieren:    'Ignorierte Tags (ignorieren)',
            }[name] || name;
        },

        templateTitel(name) {
            return {
                seite:              'Seiten-Template (Stadtteil)',
                zeile:              'Zeilen-Template (Stadtteil)',
                uebersicht:         'Übersicht: Seite',
                uebersicht_zeile:   'Übersicht: Tabellenzeile',
                register_abschnitt: 'Register: Abschnitt',
                register_eintrag:   'Register: Eintrag',
                schwellen_abschnitt: 'Stolperschwellen: Abschnitt',
                zeile_schwelle:     'Stolperschwellen: Tabellenzeile',
            }[name] || name;
        },

        stadttteilWaehlen(st) {
            this.gewaehlterStadtteil = st;
            this.wikitext            = null;
            this.exportFehler        = null;
            this.kopiert             = false;
            this.wikitextLive        = null;
            this.diffFehler          = null;
            this.diffPaare           = null;
            this.linkpruefung        = null;
        },

        // Fehlende Register-Links nach Stadtteil gruppiert
        linkpruefungGruppen() {
            const gruppen = {};
            for (const f of (this.linkpruefung?.fehlend || [])) {
                (gruppen[f.stadtteil] ||= { stadtteil: f.stadtteil, liste: f.liste, eintraege: [] }).eintraege.push(f);
            }
            return Object.values(gruppen).sort((a, b) => a.stadtteil.localeCompare(b.stadtteil, 'de'));
        },

        async exportieren() {
            if (!this.gewaehlterStadtteil) return;

            this.exportLaden  = true;
            this.exportFehler = null;
            this.wikitext     = null;
            this.kopiert      = false;
            this.diffPaare    = null;

            try {
                const result = await api.get('/export/wikipedia' + this.exportQuery());
                this.wikitext      = result.wikitext;
                this.anzahl        = result.anzahl;
                this.wikiseiteName = result.wikipedia_name;
                if (this.istUebersicht()) this.gewaehlterStadtteil.wikipedia_stolpersteine = result.wikipedia_name;
                if (this.wikitextLive) this.berechneDiffPaare();
            } catch (e) {
                this.exportFehler = e.message || 'Export fehlgeschlagen.';
            } finally {
                this.exportLaden = false;
            }
        },

        async kopieren() {
            if (!this.wikitext) return;
            try {
                await navigator.clipboard.writeText(this.wikitext);
                this.kopiert = true;
                setTimeout(() => { this.kopiert = false; }, 2500);
            } catch {
                // Fallback: Textarea-Select für Browser ohne Clipboard-API
                const ta = document.getElementById('wikitext-output');
                if (ta) { ta.select(); document.execCommand('copy'); }
            }
        },
    }));
});
