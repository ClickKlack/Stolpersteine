# Umsetzungsplan Entwicklungspaket: Tests, Stolperschwellen, Mehrfoto-Editor, Fotospeicher, Website mobil

## Kontext

Das Paket umfasst fünf Teile:
1. Die Anwendung durchgängig mit Tests absichern. Heute gibt es keine Tests, kein CI und kein Node.
2. Stolperschwellen in Verwaltung, Website und Exporten abbilden. Heute gilt überall „ein Stein = eine Person“: `stolpersteine.person_id` ist NOT NULL, und fast alle Abfragen nutzen einen inneren `JOIN personen`.
3. Den Steineditor (`#erfassung/{fotoId}`) auf mehrere Fotos eines Verlegeorts erweitern, damit eine einzige ZIP/Manifest-Datei entsteht.
4. Den Speicherplatz der Fotos senken. Originale, die auf Commons liegen, müssen jederzeit in voller Auflösung zurückholbar sein, vor allem für den Steineditor. `uploads/` hat lokal ~1 GB bei Ø 2 MB pro Original, die Verwaltung lädt immer Originale, und `storage/spiegel` hat 381 MB.
5. Die Website am Handy verbessern. Das Hauptmenü scrollt horizontal mit verstecktem Scrollbalken und wird auf breiten Smartphones abgeschnitten.

Die Reihenfolge ist bewusst gewählt: Zuerst kommen die Tests als Sicherheitsnetz (Golden-Master für Exporte und Website), dann die großen Umbauten.

## Arbeitsweise: Commit-Tor

Jeder Schritt (Teilschritte wie 2a, 2b … siehe Smoke-Tests) läuft so ab:
1. Umsetzen, ohne zu committen.
2. Unittests laufen grün: `./test.sh` mit PHPUnit und Vitest. Das gilt ab dem Zeitpunkt, an dem Phase 1 steht.
3. Claude übergibt eine Smoke-Test-Liste für den Schritt: was geändert wurde, URLs, Klickpfade, erwartetes Ergebnis.
4. Der Nutzer testet von Hand und gibt ausdrücklich frei.
5. Erst danach wird committet. Kein Commit ohne grüne Tests und ohne Freigabe nach dem Smoke-Test.

- Technisch abgesichert durch einen Git-`pre-commit`-Hook (`.githooks/pre-commit` → `./test.sh`), aktiviert über `git config core.hooksPath .githooks`. Beides liegt versioniert außerhalb von `scripts/`, weil dieses in `.gitignore` steht.
- Migrationen werden lokal erst nach der Freigabe des Schritts eingespielt, wenn sie Daten umbauen. Vorher gibt es eine Sicherung per `mysqldump` nach `backups/`.

## Phase 0 – Branch und Plan

- `git switch -c feature/entwicklungspaket-2027` von `main`.
- Diesen Plan als `umsetzungsplan_entwicklungspaket.md` ins Repo legen. Committet wird er erst, wenn der Nutzer ihn freigibt. Dabei keinen Wikipedia-Benutzernamen nennen, weil das Repo öffentlich ist.
- Jede Phase endet mit eigenen Commits, jeweils nach dem Commit-Tor. Phasen, die fertig sind, werden einzeln nach `main` gemergt (Merge-Commit), damit weiter deployt werden kann. Danach geht es auf dem Branch weiter.
- Bei Schemaänderungen gilt die bekannte Reihenfolge: Commit → Push → `migrate-prod.sh` → `deploy.sh`.

## Phase 1 – Testinfrastruktur und Absicherung des Bestands

**PHP (PHPUnit 11)**
- `backend/composer.json`: `require-dev` mit `phpunit/phpunit`. Dazu `autoload-dev` mit `Stolpersteine\Tests\` → `backend/tests/` und `backend/phpunit.xml` mit drei Suites:
  - `Unit`: ohne DB.
  - `Integration`: Repositories, Services, Website.
  - `Api`: HTTP.
- `backend/tests/bootstrap.php` lädt `tests/config.test.php` (eigene DB `Stolpersteine_test` über den Unix-Socket, `upload_dir` und `log_dir` im Temp-Verzeichnis). Danach baut sie die DB aus `db/schema.sql` neu auf und setzt Template-Seeds aus `db/templates.sql` und den Migrationen ein.
  - Prüfen, ob `schema.sql` alle Migrationen bis 025 enthält. Sonst wird `schema.sql` nachgezogen. Ein Test vergleicht das Schema aus schema.sql mit dem Schema aus schema-alt + Migrationen.
- `tests/Fixtures/Fabrik.php`: kleine Builder (`stadtteil()`, `strasse()`, `lokation()`, `verlegeort()`, `person()`, `stein()`, `foto()`). Jede Testklasse leert ihre Tabellen vorher (TRUNCATE in FK-Reihenfolge). Rollback pro Test funktioniert nicht, weil Code wie `ZuschnittHandler::zuordnen` eigene Transaktionen öffnet.
- **Unit:**
  - `Service/Wikitext`
  - `Website/Format`, `Links`, `Bildnachweis`, `Formularschutz`
  - `FotoService::punktDrehen`, `istEigeneDatei`
  - `CommonsBeschreibungService::dateinameBereinigen`
  - `ZuordnungService` (Namensvergleich)
  - `ExportService`-Rendering (`renderZeile`, Platzhalter)
- **Integration:**
  - Repositories (CRUD, Filter, Statuslogik).
  - `SuchindexService`.
  - `OeffentlichRepository` (nur `freigegeben` ist sichtbar).
  - **Golden-Master für Exporte**: Wikipedia-Stadtteilliste, Übersicht und OSM-JSON aus einem festen Fixture-Datensatz. Die Ausgaben liegen unter `tests/golden/`, eine Aktualisierung geht über die Umgebungsvariable `GOLDEN_UPDATE=1`.
  - Website-Seiten über `Website/App` (gibt `Antwort`-Objekte zurück): Status, Kerninhalte, keine Nicht-Freigegebenen.
- **API:** HTTP-Tests gegen `php -S` mit `backend/public/router.php`. Dafür liest `index.php` den Konfigurationspfad optional aus der Umgebungsvariable `STST_CONFIG`; das ist eine kleine, rückwärtskompatible Änderung. Ein Helfer im Test-Basisobjekt übernimmt Login und Session-Cookie. Abgedeckt werden:
  - Auth und Rollen (editor/admin, 401/403)
  - CRUD für Personen, Steine und Verlegeorte
  - Pflichtfelder (422)
  - Freigabe-Regel
  - Import
  - Zuschnitte (Speichern, ZIP-Manifest, Inschriften-Import, Zuordnen)
  - Export-Endpunkte
- Den Bruno-Ordner als manuelle Sammlung belassen.

**JavaScript (Node + Vitest + jsdom)**
- `package.json` im Wurzelverzeichnis, nur als devDependencies (`vitest`, `jsdom`). `node_modules/` kommt in `.gitignore`. Es gibt keinen Build; die Verwaltung bleibt ohne Bundler.
- Reine Logik wird aus den Alpine-Komponenten in testbare Funktionen gezogen. Die Dateien bleiben klassische Skripte und hängen ihre Funktionen an `window`. Tests laden die Datei per `vm`/jsdom.
  - `frontend/js/wikitext.js`
  - Geometrie aus `erfassung.js`: `_zeilen`/Reihenfolge, `_rasterPositionen`, Zuschnitt-Ecken
  - `lageplan.js`: Maße und Raster
  - `ungespeichert.js`
  - Platzhalter-Legende in `export.js`: Abgleich mit `ExportService`, damit keine Platzhalter fehlen
  - Website `site.js`: Suchvorschläge
- Optional später: Playwright-Rauchtest für die mobile Website (siehe Phase 5).

**CI und Werkzeuge**
- `.github/workflows/tests.yml` mit PHP 8.3 und 8.4 (die Produktionsabhängigkeiten im Lockfile verlangen PHP ≥ 8.3), MariaDB-Service-Container, `composer install`, `phpunit`, `npm ci`, `npx vitest run`.
- `./test.sh` startet lokal alles in einem Lauf.
- In `CLAUDE.local.md` und README einen Abschnitt „Tests“ anlegen. Arbeitsregel: Jede neue Funktion und jeder Bugfix bringt einen Test mit.

## Phase 2 – Stolperschwellen

**Konzept.** Eine Stolperschwelle (Demnig, ca. 100 × 10 cm) erinnert an eine Gruppe am Ort einer Institution, etwa eine Anstalt, ein Heim oder eine Firma. Meist nennt sie keine Einzelnamen. In Magdeburg ist derzeit nur die Schwelle am Landgericht bekannt; sie und die neuen Steine dort werden neu erfasst. Die Gruppen-Einträge 238 (Haus Bethanien), 239 (Pfeiffersche Stiftungen) und 270 (Zirkus Blumenfeld) sind physisch Steine und bleiben unverändert.

**Datenmodell (Migration 026)**
- `stolpersteine.typ ENUM('stein','schwelle') NOT NULL DEFAULT 'stein'`.
- `stolpersteine.person_id` wird NULLable. Eine CHECK- bzw. Anwendungsregel verlangt: `typ='stein'` ⇒ `person_id` ist gesetzt.
- Die Details einer Schwelle stehen direkt am Datensatz, analog zur Biografie einer Person:
  - `bezeichnung VARCHAR(255)`: Name der Schwelle bzw. Gruppe, z. B. „Pfeiffersche Stiftungen – Haus Bethanien“. Pflicht bei Schwellen.
  - `beschreibung TEXT`: Geschichte der Institution und der Gruppe. Wikilinks und Zeilenumbrüche sind erlaubt, wie bei `verlegeorte.beschreibung`, und laufen über `Service\Wikitext`.
  - `wikipedia_name`: Artikel zur Institution, im Export als `[[Lemma|Bezeichnung]]`.
  - `wikidata_id`.
  - `anzahl_opfer INT NULL`: Zahl auf der Schwelle bzw. bekannte Zahl, z. B. „30 Familienmitglieder“.
- `inschrift` (TEXT), `hinweis`, Fotos, Zuschnitte und Dokumente (`dokumente.stolperstein_id`) funktionieren unverändert.
- Neue Tabelle `stolperstein_personen` (`stolperstein_id`, `person_id`, `reihenfolge`, `bemerkung`, Audit-Spalten, UNIQUE auf dem Paar). Sie listet die Personen, an die die Schwelle erinnert. Solche Personen brauchen keinen eigenen Stein; die Tabelle ist n:m, weil eine Person auch einen eigenen Stein haben kann.
- Keine Datenmigration bestehender Einträge. Die Schwelle am Landgericht wird nach der Umsetzung über die Verwaltung bzw. den Steineditor neu angelegt.
- Nachtrag (Migration 027): `raster_breite` = Breite in Stolpersteinen/Rasterzellen (1–12, leer = 8 ≈ 1 m), Höhe immer
  eine Steinhöhe. Damit lassen sich auch die Platte am Landgericht (2) und Gruppen-Steine in Steingröße (1) abbilden.
  Die Pseudo-Personen 238 (Haus Bethanien), 239 (Pfeiffersche Stiftungen) und 270 (Zirkus Blumenfeld) können in 2e
  als Schwellen mit Breite 1 umgestellt werden – erst nach 2d, weil sich der Wikipedia-Export dadurch ändert.

**Backend**
- Alle inneren `JOIN personen` auf Steine werden zu `LEFT JOIN`. Anzeige- und Sortiername wird `COALESCE(s.bezeichnung, p.nachname…)`.
  - Zentraler Helfer für SQL-Ausdrücke: ein `SteinName`-Ausdruck, damit die Logik nicht in ~25 Abfragen verstreut ist.
  - Betroffene Dateien: `StolpersteinRepository`, `ExportService::loadSteineQuery`, `OeffentlichRepository` (~15 Abfragen), `SuchindexService`, `CommonsBeschreibungService`, `CommonsService`, `WikipediaLinkService`, `PublicHandler`, `SucheHandler`, `WebsiteHandler`, `ZuschnittRepository`.
- `StolpersteineHandler`:
  - Validierung je nach Typ.
  - Freigabe-Regel: bei Schwellen prüft sie nur den Ort, die verknüpften Personen dagegen nicht.
  - Neue Endpunkte für `stolperstein_personen` (Personen hinzufügen, entfernen, sortieren), mit Logging nach dem Muster von `BenutzerHandler`.
- `SuchindexService`: Schwellen werden mit Bezeichnung, Beschreibung und den Namen verknüpfter Personen indiziert.
- `PersonRepository`: zeigt „erinnert auf Schwelle …“ an. Die Löschsperre berücksichtigt auch Verknüpfungen.
- `ZuordnungService` und `ZuschnittHandler::zuordnen`: Ein Zuschnitt kann einer Schwelle zugeordnet werden. Abgleich über die Bezeichnung; es wird keine Person angelegt.
- `API.md` wird nachgezogen.

**Verwaltung**
- Steinformular: Umschalter „Stolperstein / Stolperschwelle“.
  - Bei Schwelle: Bezeichnung, Beschreibung, Wikipedia, Wikidata, Anzahl.
  - Statt des Personen-Felds eine Liste „erinnert an“ mit Personensuche und der Möglichkeit, Personen neu anzulegen.
- Steinliste: Spalte „Person/Bezeichnung“, Typfilter.
- Personenmaske: Abschnitt „Verknüpfte Stolperschwellen“.
- Dashboard: Zählung nach Typ.
- Lageplan (`lageplan.js`, `Website/Lageplan.php`): Die Schwelle wird als breites Rechteck (100 × 10 cm) über die Rasterbreite gezeichnet. Optional kommt ein Feld `raster_breite` hinzu.

**Website**
- Steinseite für Schwellen:
  - Titel „Stolperschwelle: Bezeichnung“
  - Inschrift-Darstellung im Querformat
  - Beschreibung
  - Liste der genannten Personen mit Links
  - JSON-LD `@type: LandmarksOrHistoricalBuildings`/`Place` statt `Person`
- Personenregister: Namen, die nur auf einer Schwelle stehen, werden mit Verweis auf die Schwelle gezeigt.
- Statistik: Steine und Schwellen getrennt zählen, Personen aus beiden Quellen.
- Karte: Marker-Namen einschließlich Bezeichnung.
- Verlegeort-Seite, Kacheln, Suche und Sitemap.

**Exporte (mit Rechercheschritt vorab)**
- Vor der Umsetzung wird die gelebte Praxis geprüft und als kurze Notiz im Plan-Dokument festgehalten:
  - Wie stellen andere de.wikipedia-Stolpersteinlisten Schwellen dar, z. B. Hamburg und Berlin? Gibt es dafür ein Feld in `{{Stolpersteinliste Tabellenzeile}}`?
  - OSM-Tagging für Stolperschwellen (Wiki/taginfo, `memorial=stolperstein` + Zusatz-Tag oder eigener Wert).
  - Wikidata-Klasse für Stolperschwellen.
  - Commons-Kategorien („Stolperschwellen in …“).
- **Ergebnis der Recherche (16.12.2026):**
  - Wikipedia: `{{Stolpersteinliste Tabellenzeile}}` hat **keinen** Typ-Parameter. Listen mit Schwellen
    (Wipperfürth, Leipzig, Dresden, Görlitz, Regensburg, Hamburg-Altstadt) führen sie in einem **eigenen Abschnitt**
    mit kleiner Wikitable (Bild, Adresse + `{{Coordinate|…|name=Stolperschwelle <Institution>}}`, `{{DatumZelle}}`,
    Inschrift mit fetter, ggf. verlinkter Institution, Anmerkungen). Nur Flensburg mischt sie in die Tabelle
    („Name“ = „Stolperschwelle“). Zusätzlich `[[Kategorie:Stolperschwellen in Deutschland|<Ort>]]`.
  - OSM: `historic=memorial` + `memorial=stolperschwelle` (60 Nodes, „in use“). `name` = Institution/Ereignis,
    `inscription`, `memorial:addr`/`object:*`, `artist_name`, `material`, `start_date`, `wikidata`, `wikimedia_commons`;
    keine Personen-Tags.
  - Wikidata: Klasse **Q43638585** „Stolperschwelle“ (44 Items), Label „Stolperschwelle <Institution>“;
    Eigenschaften wie beim Stein, P547 kaum genutzt.
  - Commons: „Category:Stolperschwelle“ (Umbenennung in Plural „Stolperschwellen“ läuft seit 09/2026);
    Stadtkategorien „Stolperschwellen in <Stadt>“, pro Schwelle „Stolperschwelle <Institution>“. Für Magdeburg und
    Sachsen-Anhalt gibt es noch nichts.
  - Folge für 2d: Wikipedia eigener Abschnitt statt Zeilenvorlage (Templates `schwellen_abschnitt`/`zeile_schwelle`),
    OSM-Vorlage je Typ, Wikidata-Klasse je Typ, Commons-Kategorie „Stolperschwellen in Magdeburg“.
- Wikipedia:
  - eigene Zeilenvorlage `zeile_schwelle` (neue Template-Version per Migration, alte `aktiv=0`)
  - Platzhalter `STEIN.TYP`, `SCHWELLE.BEZEICHNUNG`, `SCHWELLE.BEZEICHNUNG_LINK`, `SCHWELLE.BESCHREIBUNG`, `SCHWELLE.PERSONEN`, `SCHWELLE.ANZAHL`
  - getrennte Zähler in Seite und Übersicht („N Stolpersteine und M Stolperschwellen“)
  - Sortierung nach Bezeichnung
  - Register-Behandlung
  - `tplPlatzhalter` in `export.js` mitpflegen
- OSM:
  - Overpass-Abfrage und Tag-Vorlage je Typ
  - keine `person:*`/`subject:wikidata` bei Schwellen
  - Abgleich über `name`/Bezeichnung
- Commons: Beschreibung, Dateiname „Stolperschwelle {bezeichnung}“, Kategorien.
- Skripte `wiki-vergleich.py`, `wiki-listen-pruefung.py` und Skill `wikipedia-listen`: Zeilen von Schwellen erkennen.
- Golden-Master-Tests aus Phase 1 bekommen Schwellen-Fixtures. Für Steine bleiben die bestehenden Ausgaben byte-gleich.

## Phase 3 – Steineditor mit mehreren Fotos

„Lokale Fotos“ sind hier die Fotos eines Verlegeorts mit Datei auf dem Server (`verlegeort_fotos.foto_pfad` gesetzt).

- Neue Route `#erfassung/ort/{verlegeortId}[/{fotoId}]`. Die alte Route `#erfassung/{fotoId}` leitet dorthin weiter und wählt das Foto vor.
- In `frontend/js/pages/erfassung.js` + `index.html` (ab ~Z. 2783):
  - Fotoleiste mit allen Fotos des Orts (Typ `steine` zuerst). Fotos, die nur auf Commons liegen, lädt der Editor beim Auswählen automatisch als Arbeitskopie in voller Auflösung. Das ist wichtig nach der Löschregel aus Phase 4.
  - Rahmen, Ungespeichert-Status und Bitmap werden pro Foto gehalten. Die modulweiten `_erfBild`/`_erfCanvas` kommen in eine Map nach Foto-ID; Bitmaps werden beim Fotowechsel freigegeben (`close()`).
  - Nummerierung: durchgehend über alle Fotos, nach Fotoreihenfolge und dann zeilenweise. Die Anzeige ist z. B. „2·07“.
  - Rasterpositionen kommen nur aus dem als „Übersichtsfoto“ markierten Foto, sonst werden sie manuell gesetzt.
- Backend `ZuschnittHandler` und `ZuschnittRepository::findByVerlegeort`:
  - Speichern bleibt pro Foto (`POST /verlegeort-fotos/{id}/zuschnitte`).
  - Neue Endpunkte pro Verlegeort: `GET /verlegeorte/{id}/erfassung`, `zuschnitte.zip`, `POST …/inschriften`, `GET …/zuordnung`, `POST …/zuordnen`. Die Logik wird aus den Foto-Varianten in gemeinsame private Methoden gezogen; die alten Routen bleiben.
  - Lizenz kommt aus dem Ursprungsfoto des jeweiligen Zuschnitts, nicht aus dem Foto der URL.
- Manifest `stolpersteine-zuschnitte/2`:
  - `verlegeort_id` und `fotos:[{verlegeort_foto_id, typ, …}]` oben
  - `verlegeort_foto_id` an jedem Zuschnitt
  - Dateiname `zuschnitte_ort<ID>.zip`
- Import akzeptiert v1 und v2. Geprüft wird, dass jeder `zuschnitt_id` zu einem Foto des Verlegeorts gehört.
- Skill `.claude/skills/stolperstein-inschrift/SKILL.md`: Format v2, Dateimuster `zuschnitte_*.zip`, Regel zum Übernehmen der IDs.
- **Stolperschwellen im Editor und im Skill:**
  - Auto-Erkennung (`erfassung.js`, opencv): Neben annähernd quadratischen Flächen werden auch Rechtecke mit einem Seitenverhältnis von etwa 1,6:1 bis 12:1 erkannt und als Schwellen-Kandidat markiert; die vorgeschlagene `raster_breite` ist das gerundete Seitenverhältnis (Landgericht: doppelt breite Platte → 2). Die Rahmen sind ohnehin achsparallel. Die Schwelle wird über die Kante ausgerichtet; dafür gibt es eine Drehung um ±15° pro Rahmen.
  - Rahmen bekommen einen Typ, Stein oder Schwelle, umschaltbar in der Seitenleiste. Bei einer Schwelle gilt für den Zuschnitt eine größere Höchstbreite (3200 px statt 1600 px), damit der lange Text lesbar bleibt.
  - Manifest v2: `typ` je Zuschnitt. `bestand` enthält auch Schwellen (`typ`, `bezeichnung`, `inschrift`).
  - Skill `stolperstein-inschrift`:
    - erkennt Schwellen am Format (Querformat, lange Inschrift, typische Einleitung wie „Hier lebten …“, „Aus dieser Anstalt …“)
    - liest die ganze Inschrift zeilengetreu, auch bei mehrspaltigem Text
    - schlägt in `inschriften.json` (v2) `typ: "schwelle"` und eine `bezeichnung` vor
    - nennt Namen von Personen, falls sie auf der Schwelle stehen, als `personen_vorschlag`
    - Regel bleibt: Inschrift exakt wie auf dem Metall, „???“ und Abweichungen nicht korrigieren.
  - Import und Zuordnung (`ZuordnungService`, `ZuschnittHandler::zuordnen`):
    - Abgleich gegen bestehende Schwellen über Bezeichnung und Ähnlichkeit der Inschrift
    - neue Aktion „als Stolperschwelle anlegen“ (Bezeichnung und Inschrift aus der Erkennung, ohne Person)
    - optional die vorgeschlagenen Personen verknüpfen bzw. anlegen, jeweils nach Bestätigung in der Maske
- Tests: API-Tests für v2-ZIP, Import und Zuordnen über zwei Fotos; Vitest für die Nummerierung über mehrere Fotos.

## Phase 4 – Fotospeicher

**Grundsatz:** Es wird nie verkleinert. Ein Vollbild wird lokal nur gelöscht, wenn dasselbe Original nachweislich auf Commons liegt (SHA-1 identisch) und eine Aufbewahrungsfrist abgelaufen ist. Bei Bedarf, vor allem für den Steineditor, wird es jederzeit wieder in voller Auflösung von Commons geholt. Für diesen Rückweg gibt es schon `POST /verlegeort-fotos/{id}/arbeitskopie`. Die Pixelkoordinaten (`ecken`) bleiben gültig, weil das Commons-Original dieselben Pixel hat.

- Migration 027 für `verlegeort_fotos` und `stolpersteine`:
  - `commons_sha1 CHAR(40)`: SHA-1, den Commons für die Datei meldet.
  - `commons_geprueft_am DATETIME`: Zeitpunkt des letzten erfolgreichen SHA-1-Vergleichs.
  - `zuletzt_benutzt_am DATETIME`: wird gesetzt bei Upload, Arbeitskopie, Öffnen im Editor und Speichern von Zuschnitten.
  - `vollbild_entfernt_am DATETIME`.
- Löschregel in einem neuen `Service/SpeicherService`. Ein Vollbild ist löschbar, wenn alle Bedingungen gelten:
  - `wikimedia_commons` ist gesetzt.
  - Die Datei-Info von Commons wird **unmittelbar vor dem Löschen** abgefragt; ihr SHA-1 ist gleich dem SHA-1 der lokalen Datei (`FotoService::sha1Lokal`).
  - `zuletzt_benutzt_am` ist älter als die Frist, Standard 30 Tage. Die Frist ist in der Konfiguration einstellbar (Seite Konfiguration).
  - Das Foto ist im Editor nicht in Arbeit, d. h. kein Zuschnitt dieses Fotos ist ohne Zuordnung zu einem Stein.
  - **Mehrfachbezüge:** Hängt dieselbe Datei an mehreren Datensätzen (z. B. Verlegeort-Foto und Steinfoto, Stand 16.12.: 7 Fälle),
    wird sie nur gelöscht, wenn *alle* beteiligten Datensätze die Bedingungen erfüllen; dann werden alle gemeinsam auf
    „nur Commons“ gesetzt. Liegt dasselbe Commons-Foto an mehreren Datensätzen mit je eigener lokaler Kopie (z. B. Gruppenfoto
    an mehreren Steinen), wird jede Kopie für sich geprüft; die Seite „Speicher“ zeigt solche Fälle unter „Mehrfachbezüge“.

  Gelöscht wird die Datei. `foto_pfad` wird NULL, `vollbild_entfernt_am` und `commons_sha1` werden gesetzt, alles mit Audit-Log und Logger auf Stufe warning. Der Datensatz bleibt; das Foto gilt danach als „nur Commons“, wie es das System schon kennt.

  *Umsetzung 4b (Migration 032):* Regel in `Service/VollbildService` statt `SpeicherService`; Frist als Konfiguration
  `vollbild_frist_tage`, einstellbar direkt auf der Seite „Speicher“. Commons wird gebündelt (50 Dateien je Anfrage, frisch)
  und nur für Dateien gefragt, die alle übrigen Bedingungen erfüllen. Eine Datei, die zugleich als Zuschnitt benutzt wird, bleibt.
  Zeiten werden in der Datenbank gerechnet (`NOW()`), weil die Zeitzonen von PHP und DB abweichen können. Ein noch offenes
  Steinformular schreibt einen inzwischen gelöschten Pfad nicht zurück. Von Hand: Probelauf, Auswahl, Ausführen.

  *Umsetzung 4b2 (ohne Cron):* Öffnet ein Admin die Verwaltung, stößt sie im Hintergrund `POST /speicher/taeglich` an
  (`Service/SpeicherTaeglich`, je Browser und serverseitig höchstens einmal am Tag, Sperrdatei gegen parallele Läufe).
  Bei `vollbild_auto = 1` (Standard, auf der Seite „Speicher“ umschaltbar) werden bis zu 50 Vollbilder nach derselben Regel
  gelöscht, danach wird der Messpunkt geschrieben. War Commons nicht erreichbar, bleibt der Tag offen. Das Ergebnis des
  letzten Laufs zeigt die Seite „Speicher“.
- Ausgelöst wird das Löschen:
  - automatisch, gedrosselt höchstens einmal täglich, beim Aufruf des Dashboards durch einen Admin oder per Cron (`backend/bin/speicher-aufraeumen.php`), falls der Hoster Cron erlaubt
  - von Hand über die Admin-Seite „Speicher aufräumen“: Probelauf mit Liste und eingesparten MB, dann Ausführen
  - Beides läuft auch in der Produktion, wo direktes ssh gesperrt ist. Vor dem ersten Lauf werden die Dateien nach dem bekannten rsync-Ablauf gesichert; das Backup auf dem Mac behält die Vollbilder.
- Vollbild zurückholen:
  - Der Mehrfoto-Editor (Phase 3) lädt für Fotos, die nur auf Commons liegen, automatisch eine Arbeitskopie in voller Auflösung über die vorhandene Arbeitskopie-Logik in `ZuschnittHandler`. `zuletzt_benutzt_am` wird dabei neu gesetzt, damit die Frist neu beginnt.
  - In der Galerie gibt es zusätzlich den Knopf „Vollbild von Commons holen“.
  - Nach dem Herunterladen wird der SHA-1 gegen `commons_sha1` geprüft.
  - *Umsetzung 4c:* Jeder Download von Commons wird gegen den von Commons gemeldeten SHA-1 geprüft (sonst verworfen, 502)
    und als `commons_sha1` gemerkt; ein anderer Commons-Name verwirft den gemerkten Wert. Weicht die zurückgeholte Datei vom
    gemerkten SHA-1 ab (Datei auf Commons überschrieben), meldet die Arbeitskopie einen Hinweis, die Rahmen zu prüfen.
    Galerie: „↓ Vollbild“ bei Fotos ohne lokale Datei (alle Rollen, Lizenz und Rahmen bleiben), Plakette „Vollbild entfernt“;
    „↓ Commons“ (Admin, ersetzt Datei und Lizenz) nur noch bei Fotos mit lokaler Datei.
- Die Zuschnitt-Dateien (≤ 1600 px) bleiben immer lokal. Steinfotos (`stolpersteine.foto_pfad`) folgen derselben Regel.
- `storage/spiegel`: Ältere Spiegelkopien mit identischem Inhalt werden entfernt; pro Dokument bleibt die jeweils jüngste mit gleichem Hash. Teil von „Speicher aufräumen“, mit Probelauf.
  *Umsetzung 4d:* `Service/SpiegelAufraeumen`; je Dokument und Inhalt bleibt die Kopie aus `spiegel_pfad`, sonst die jüngste;
  frühere Fassungen mit anderem Inhalt und Kopien gelöschter Dokumente bleiben. Nur von Hand (Probelauf, Ausführen mit
  erneuter Prüfung), ein Audit-Eintrag je Lauf. Lokal (16.12.): 427 doppelte Kopien, 181 MB von 381 MB.

**Eigene Verwaltungsseite „Speicher“ (nur Admin, `#speicher`, neue `frontend/js/pages/speicher.js`)**
- Backend `SpeicherHandler` + `SpeicherService::uebersicht()`: Das Dateisystem wird ausgewertet und mit der DB abgeglichen. Das Ergebnis wird einige Minuten gecacht, weil das Durchlaufen dauert.
- Kopfzeile: belegter Speicher gesamt und Aufteilung nach Bereichen:
  - Vollbilder Verlegeort-Fotos
  - Steinfotos
  - Zuschnitte
  - Dokumente (Originale in `uploads/`)
  - Spiegelkopien
  - Website-Cache (Bilder und Seiten)
  - Logs
- **Fotos nach Quelle:** Herkunft eigene Aufnahme/Upload, Arbeitskopie von Commons, aus einem Zuschnitt übernommen. *Umgesetzt (4a2) ohne eigene Spalte:* Die Dateinamen werden deterministisch gebildet (`<hash8>_<Name>`; Commons-Arbeitskopien tragen den bereinigten Commons-Namen, Zuschnitt-Kopien `Stolperstein_…`), daraus leitet `SpeicherService::herkunft()` die Herkunft auch für den Bestand exakt ab. Zusätzlich der Status lokal / lokal + Commons / nur Commons. Pro Gruppe gibt es Anzahl und MB, dazu Diagramme (Anteile als Balken oder Kreis).
- **Dokumente:** nach Typ, Original oder Spiegel, Anzahl der Spiegelkopien pro Dokument, doppelte Kopien.
- **Aufschlüsselung nach Stadtteil:** Fotos und MB pro Stadtteil.
- **Größte Dateien:** die Top 50 mit Link auf den Datensatz.
- **Inkonsistenzen:**
  - Dateien in `uploads/`, die kein Datensatz referenziert (verwaiste Dateien)
  - Datensätze, deren Datei fehlt
  Beides kann nach Rückfrage und Probelauf bereinigt werden.
- **Verlauf:** Tabelle `speicher_statistik`, ein Messpunkt pro Tag, geschrieben beim gedrosselten Täglich-Lauf. Ein Liniendiagramm zeigt die Entwicklung und die Wirkung des Aufräumens.
- **Aktionen auf derselben Seite:**
  - Frist für das Löschen von Vollbildern einstellen
  - Probelauf bzw. Ausführen von „Vollbilder löschen“ und „Spiegelkopien bereinigen“
  - Website-Cache leeren
  - Jede Aktion zeigt erst die Liste mit der Ersparnis und braucht dann eine Bestätigung.
- Website: `Website/BildService` kann Fotos, die nur auf Commons liegen, schon heute ausliefern (über `Special:FilePath?width=` mit Cache). Hier ist nichts nötig außer einem Test. Die Varianten-Erzeugung wird in einen gemeinsamen `Service/BildVarianten` gezogen.
- Verwaltung: neuer Endpunkt `GET /bilder/{stein|ortfoto|zuschnitt}/{id}/{320|800}`, der `BildVarianten` nutzt (lokal oder Commons) und Zugriffsrechte prüft. Galerien, Listen und Commons-Abgleich nutzen Vorschaubilder statt `/uploads/…`; das Vollbild gibt es auf Klick bzw. im Editor.
- Tests:
  - Unit: Löschregel mit allen Bedingungen und Grenzfällen (Frist, SHA-1 ungleich, offene Zuschnitte).
  - Integration mit gemocktem Commons-Client (`HttpClient`): Probelauf ändert nichts, Löschen setzt die Felder, Arbeitskopie holt das Vollbild zurück und prüft den SHA-1.

## Phase 5 – Öffentliche Website am Handy

- Hauptmenü (`website/templates/layout.php:82`, `website/assets/css/site.css:140-148`): Auf schmalen Breiten bleibt kein verdeckter horizontaler Scroller.
  - Unter ~40rem: Menü-Knopf (Button mit `aria-expanded`, Fallback ohne JS über `<details>`), der die sechs Punkte als Liste bzw. 2×3-Raster aufklappt.
  - Ab ~40rem bleibt das Menü wie heute.
- Kopfbereich mit Suchfeld und Menü auf 360–430 px Breite ordnen. Brotkrumen kürzen.
  *Umsetzung 5a:* Zwei Varianten derselben Liste: Leiste (ab 40rem; 40–56rem umbrechend statt Querscroll) und
  `<details>`-Menü unter 40rem (geht ohne JavaScript, CSP verbietet Inline-Skripte; `site.js` schließt nur per Escape bzw. Klick
  daneben). Aufgeklappt: Fläche unter dem Kopf, 2×3 Felder à 44 px. Aktiver Bereich mit `aria-current` (auch Einzelseiten
  `/stadtteil/…`, `/person/…`, `/ort/…`, `/stein/…`). Brotkrumen am Handy: nur „‹ übergeordnete Seite“.
- Klickflächen mindestens 44 px (Menü, Filter, Paginierung, Kacheln).
- Karte:
  - Ziehen mit einem Finger lässt die Seite scrollen; die Karte bewegt sich erst nach Antippen oder mit zwei Fingern (`dragging` erst nach Antippen aktivieren).
  - Marker-Popups an Mobilbreite anpassen.
- Tabellen und Listen (`steine.php`, `personen.php`): auf schmalen Breiten als Karten statt mit Querscroll.
  *Umsetzung 5b:* Steintabelle unter 40rem per CSS als Karten (Foto links, Name, Lebensdaten, Ort, „verlegt …“);
  das Personenregister ist schon eine Liste. Karte bei Touch (`pointer: coarse`): Ziehen erst nach Antippen, Hinweis
  „Zum Verschieben antippen“, Tippen außerhalb sperrt wieder; Popups an die Kartenbreite angepasst. Blätterleiste 44 px,
  Schwellen-Inschrift am Handy kleiner. Asset-Version 3.
- Inschrift-Darstellung (auch der neuen Schwelle) und Lageplan im Hochformat prüfen.
- Bildgrößen: `sizes`-Attribute prüfen, damit am Handy 320/800 statt 1600 geladen werden.
  *Umsetzung 5c:* Varianten 160, 320, 480, 800, 1200, 1600. Hauptbilder/Galerie `srcset` 320–1600 (Handy mit
  3-fach-Display: 1200 statt 1600), Mini-Vorschauen 160/320 mit festen `sizes` (56/72 px, Lageplan 8rem), Stadtteil-Kacheln
  320/480 (am Handy volle Breite, vorher unscharf). Gemessen bei 390 px: Ortsseite 1087 → 755 kB (DPR 3) bzw. 398 kB (DPR 2),
  Steinliste DPR 2: 320er → 160er, Startseite 898 → 622 kB (DPR 3); Stadtteile 163 → 359 kB (schärfere Kacheln).
  `sizes` rechnen den Seitenrand ab (`calc(100vw - 2rem)`), sonst wählt ein 402-px-Handy mit DPR 2 knapp die 1200er.
- Prüfung mit `scripts/check-website.sh`, dazu Playwright-Screenshots bei 360/390/430/768 px (nutzt das Node-Setup aus Phase 1) und Lighthouse-Mobile.

## Manuelle Smoke-Tests je Schritt (durch den Nutzer, vor jedem Commit)

Voraussetzung: `./dev.sh` läuft (API :8080, Verwaltung :8001, Website :8002) und die lokale DB ist auf aktuellem Stand. Claude liefert pro Schritt die konkrete Liste mit IDs und URLs aus den Testdaten. Der Rahmen:

**Phase 1 – Tests**
- 1a PHPUnit + Test-DB:
  - `./test.sh` lokal ausführen; die Ausgabe zeigt die Anzahl der Tests und grün.
  - Prüfen, dass die echte DB `Stolpersteine` unberührt ist (Zeilenzahl von `stolpersteine` vorher und nachher gleich).
- 1b Golden-Master: Wikipedia-Export eines Stadtteils in der Verwaltung (Export → Wikipedia) ist unverändert gegenüber vorher, per Diff im Vergleichstool.
- 1c `STST_CONFIG`-Änderung in `index.php`: Login in der Verwaltung, je eine Person und einen Stein öffnen und speichern, die Website-Startseite lädt.
- 1d Vitest + `package.json`: Verwaltung durchklicken (Export-Platzhalterlegende, Steineditor öffnen, Lageplan), damit klar ist, dass das Auslagern der Funktionen nichts kaputt gemacht hat. Die Browser-Konsole zeigt keine Fehler.
- 1e CI: Nach dem ersten Push ist der Lauf in GitHub Actions grün. Pre-commit-Hook: Ein absichtlich roter Test blockiert den Commit.

**Phase 2 – Stolperschwellen**
- 2a Migration + Backend:
  - Nach der Migration öffnen bestehende Steine in der Verwaltung unverändert.
  - Steinliste, Filter und Personenmaske funktionieren.
  - Website: Start, Stadtteil, Personenregister, Karte und Suche sehen aus wie vorher (Zahlen vergleichen).
- 2b Verwaltung:
  - Neue Schwelle anlegen: Bezeichnung und Inschrift sind Pflicht, eine Person ist nicht nötig.
  - Zwei Personen verknüpfen, eine davon neu anlegen. Reihenfolge ändern, Verknüpfung lösen.
  - Freigeben ist nur möglich, wenn der Ort `ok` ist.
  - Ein Editor darf keine Schwelle löschen.
  - Bei der Personenmaske einer verknüpften Person steht der Abschnitt „Verknüpfte Stolperschwellen“. Löschen der Person wird verhindert.
  - Im Dashboard werden Schwellen getrennt gezählt.
  - Der Lageplan des Verlegeorts zeigt die Schwelle als breites Rechteck.
- 2c Website:
  - Die freigegebene Schwelle erscheint auf der Steinseite mit Titel „Stolperschwelle …“, Inschrift im Querformat, Beschreibung mit Links und den Personen.
  - Verknüpfte Personen stehen im Register und führen zur Schwelle.
  - Schwelle in der Suche (Bezeichnung und Personenname), auf der Karte und auf der Verlegeort-Seite finden.
  - Eine nicht freigegebene Schwelle ist auf der Website unsichtbar (404).
  - Umgesetzt (Nachtrag): Eigene Seite `seiten/schwelle.php` unter `/stein/{id}-{bezeichnung}` mit „Die Stolperschwelle erinnert an“ und „Am selben Ort“; Steinseiten zeigen „Auch genannt auf“. Die Steinliste `/steine`, „zuletzt verlegt“ und „an diesem Tag“ bleiben reine Stolpersteine (`FREI_STEIN`), Kennzahlen zählen Schwellen getrennt. Lageplan der Website zeigt Schwellen über ihre Breite.
- 2d Exporte:
  - Wikipedia-Export des Stadtteils mit Schwelle: Zeile, Zähler, Sortierung und Übersicht prüfen.
  - Ein Stadtteil ohne Schwelle ist byte-gleich zu vorher.
  - Die OSM-Datei hat die richtigen Tags für die Schwelle und keine `person:*`-Tags.
  - Die Commons-Beschreibung lautet „Stolperschwelle …“.
  - In der Platzhalterlegende stehen die neuen Platzhalter.
- 2e Echtfall Landgericht: Die Schwelle (und die neuen Steine dort) lokal anlegen und freigeben. Steinseite, Verlegeort-Seite und Wikipedia-Export des Stadtteils prüfen.

**Phase 3 – Mehrfoto-Editor**
- 3a Editor:
  - Über „✂ Steine“ an einem Foto öffnet sich der Editor des Verlegeorts mit dem Foto vorgewählt; die alte URL leitet weiter.
  - Fotoleiste wechseln, auf zwei Fotos rahmen, speichern und neu laden: die Rahmen sind noch da.
  - Die Warnung „ungespeichert“ erscheint beim Wechsel bzw. Verlassen.
  - Die Nummerierung läuft über beide Fotos durch.
- 3b ZIP + Skill + Import:
  - „ZIP herunterladen“ liefert `zuschnitte_ort<ID>.zip` mit allen Zuschnitten beider Fotos.
  - Den Skill `stolperstein-inschrift` darauf laufen lassen und `inschriften.json` importieren.
  - Zuordnen: Steine bekommen das Foto und die Lizenz des jeweiligen Ursprungsfotos.
  - Ein altes v1-ZIP bzw. eine alte v1-JSON wird weiter angenommen.
- 3b2 Schwellen im Editor und Skill:
  - Ein Foto mit Schwelle öffnen: Die Auto-Erkennung schlägt einen langen Rahmen als Schwelle vor. Typ umschalten, leicht drehen, speichern.
  - Der Zuschnitt ist scharf und lesbar.
  - Der Skill liefert `typ: schwelle` mit der vollständigen, zeilengetreuen Inschrift und einem Vorschlag für die Bezeichnung.
  - Beim Zuordnen gibt es die Aktion „als Stolperschwelle anlegen“, oder eine bereits angelegte Schwelle (Landgericht) wird erkannt.
  - Ein gemischtes Foto mit Steinen und Schwelle wird korrekt getrennt.
- 3c Commons-only-Foto in der Leiste anklicken: Es wird automatisch in voller Auflösung geladen und ist danach in der Galerie wieder „Lokal“.

**Phase 4 – Fotospeicher**
- 4a Vorschaubilder Verwaltung:
  - Galerien, Steinliste und Commons-Abgleich laden spürbar schneller; im Netzwerk-Tab der Entwicklerwerkzeuge sind es Bilder im kB-Bereich statt MB.
  - Klick auf ein Bild öffnet das Original.
  - Der Editor nutzt weiter die volle Auflösung.
- 4a2 Seite „Speicher“:
  - Als Admin sichtbar, als Editor nicht (auch per API: 403).
  - Die Gesamtsumme passt ungefähr zu `du -sh uploads storage`.
  - Die Summe der Bereiche ergibt die Gesamtsumme.
  - Die Anteile nach Quelle sind plausibel: eigene Aufnahmen gegenüber Commons-Arbeitskopien, Stichprobe von 2–3 Fotos.
  - Die Liste der größten Dateien verlinkt auf den richtigen Datensatz.
  - Eine absichtlich in `uploads/` gelegte Testdatei erscheint als „verwaist“.
  - Nach dem Aufräumen zeigt der Verlauf den neuen Messpunkt.
- 4b Löschen nach Frist (Testfoto, das auf Commons liegt; Frist zum Testen auf 0 Tage stellen):
  - Der Probelauf von „Speicher aufräumen“ listet das Foto und ändert nichts (`du -sh uploads storage` vorher und nachher gleich).
  - Ein Foto mit offenen Zuschnitten bzw. eines, dessen SHA-1 auf Commons abweicht, steht **nicht** auf der Liste.
  - Ausführen: Die Datei ist weg, die Galerie zeigt das Foto als „nur Commons“, die Website zeigt es weiter.
- 4c Vollbild zurückholen:
  - Den Steineditor mit dem Foto öffnen: Die Arbeitskopie wird automatisch in voller Auflösung geladen (gleiche Pixelmaße wie vorher), und die bestehenden Zuschnitt-Rahmen sitzen exakt auf den Steinen.
  - „Vollbild von Commons holen“ in der Galerie funktioniert.
  - Die Frist beginnt neu (Foto steht im nächsten Probelauf nicht mehr auf der Liste).
- 4d Spiegel-Aufräumen: Der Probelauf zeigt die doppelten Kopien. Nach dem Ausführen lässt sich jedes Spiegel-PDF der Dokumente weiter öffnen.
- Vor dem ersten produktiven Lauf werden die Dateien nach dem rsync-Ablauf gesichert, und die Frist wird wieder auf 30 Tage gestellt.

**Phase 5 – Website mobil**
- 5a Menü: Auf dem eigenen Smartphone (im WLAN `http://<Mac-IP>:8002`; Server dafür auf `0.0.0.0` starten) sind alle sechs Menüpunkte erreichbar. Auf- und Zuklappen funktioniert, ebenso Drehen ins Querformat. Der Desktop sieht aus wie vorher.
- 5b Bedienung:
  - Klickflächen sind gut treffbar.
  - Auf der Karte scrollt die Seite mit einem Finger, die Karte bewegt sich nach Antippen bzw. mit zwei Fingern.
  - Steinliste und Personenregister werden als Karten ohne Querscroll angezeigt.
  - Steinseite, Inschrift, Schwelle und Lageplan im Hochformat prüfen.
- 5c Ladeverhalten: Eine Ortsseite mit vielen Fotos lädt am Handy kleine Varianten (320/800).

## Kritische Dateien

- Schema/Migrationen: `backend/db/schema.sql`, `backend/db/migrations/026_…`, `027_…`
- Backend:
  - `backend/src/Service/ExportService.php`
  - `backend/src/Repository/OeffentlichRepository.php`
  - `backend/src/Repository/StolpersteinRepository.php`
  - `backend/src/Api/StolpersteineHandler.php`
  - `backend/src/Api/ZuschnittHandler.php`
  - `backend/src/Service/FotoService.php`
  - `backend/src/Website/BildService.php`
  - `backend/src/Website/Seiten.php`
  - `backend/src/Service/SuchindexService.php`
  - `backend/public/index.php`
- Frontend: `frontend/index.html`, `frontend/js/pages/stolpersteine.js`, `erfassung.js`, `export.js`, `verlegeorte.js`, `frontend/js/lageplan.js`
- Website: `website/templates/layout.php`, `seiten/stein.php`, `seiten/ort.php`, `teile/inschrift.php`, `website/assets/css/site.css`, `assets/js/site.js`
- Speicher: neu `backend/src/Service/SpeicherService.php`, `backend/src/Api/SpeicherHandler.php`, `frontend/js/pages/speicher.js`
- Skill: `.claude/skills/stolperstein-inschrift/SKILL.md`
- Neu: `backend/tests/**`, `backend/phpunit.xml`, `package.json`, `frontend/tests/**`, `.github/workflows/tests.yml`, `./test.sh`

## Verifikation

- Nach jeder Phase:
  - `./test.sh` läuft durch: PHPUnit (alle Suites) und Vitest. Auch CI ist grün.
  - Golden-Master: Exporte für reine Steine bleiben byte-gleich zum Stand vor der Phase.
  - Gegen eine frische Kopie der Produktiv-DB (`pull-prod-db.sh --import`, nur mit Zustimmung) läuft der Skill `wikipedia-listen` ohne neue Abweichungen.
- Phase 2: Schwelle anlegen, Personen verknüpfen, freigeben. Danach auf der Website (Steinseite, Register, Karte, Suche) und in den Wikipedia- und OSM-Exporten prüfen.
- Phase 3: Verlegeort mit zwei Fotos rahmen → eine ZIP → Skill → `inschriften.json` importieren → zuordnen. Prüfen, dass Lizenz und Steinfoto pro Ursprungsfoto stimmen.
- Phase 4: Probelauf „Speicher aufräumen“ lokal, Platzersparnis messen (`du -sh uploads storage`). Gelöschtes Vollbild über den Editor zurückholen; die Zuschnitt-Rahmen sitzen exakt, und die Pixelmaße sind gleich.
- Phase 5: `scripts/check-website.sh` und Screenshots auf 360–430 px. Danach mit dem eigenen Smartphone gegen localhost:8002 im WLAN bzw. nach dem Deploy testen.
