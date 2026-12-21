# Stolperstein‑Verwaltungssystem Magdeburg
## Umsetzungskonzept (überarbeitet)

## 1. Projektdefinition
Internes Verwaltungssystem zur Pflege von Personen, Stolpersteinen, Verlegeorten und Dokumenten, mit Export- und Vergleichsfunktionen für Wikipedia, OSM und Wikidata.
Plattform: PHP 8.x, MariaDB, Shared Hosting.
Architektur: REST‑API zwischen Backend und Frontend.
Rollen: `editor` (Datenpflege), `admin` (Sync, Benutzerverwaltung).

### 1.1 Zusätzliche Festlegung
Das Projekt ist für die Stadt Magdeburg erstellt, soll aber grundsätzlich auch für andere Städte nutzbar sein. Das bedeutet, die Stadt muss konfigurierbar sein (Tabelle `konfiguration`).

### 1.2 Entwicklungskonventionen
- Alle Bezeichner (Klassen, Methoden, Variablen) in **Englisch**
- Ausnahme: Datenbankspaltennamen und API-Feldnamen (Domänensprache bleibt Deutsch, z. B. `nachname`, `stadtteil`)
- Handler-Methoden folgen REST-Konvention: `index`, `show`, `create`, `update`, `delete`

---

## 2. Datenmodell

Alle Tabellen enthalten:
- `erstellt_am` DATETIME
- `erstellt_von` VARCHAR(100)
- `geaendert_am` DATETIME
- `geaendert_von` VARCHAR(100)

### 2.1 Personen (`personen`)
- `id` INT PK AI
- `vorname` VARCHAR(255)
- `nachname` VARCHAR(255)
- `geburtsname` VARCHAR(255)
- `geburtsdatum` DATE
- `geburtsdatum_genauigkeit` ENUM('tag','monat','jahr')
- `sterbedatum` DATE
- `sterbedatum_genauigkeit` ENUM('tag','monat','jahr')
- `biografie_kurz` TEXT
- `wikipedia_name` VARCHAR(255) — Artikelname auf Wikipedia
- `wikidata_id_person` VARCHAR(50)

### 2.2 Verlegeorte (`verlegeorte`)
- `id` INT PK AI
- `adress_lokation_id` INT FK → `adress_lokationen.id` (nullable)
- `hausnummer_aktuell` VARCHAR(50)
- `beschreibung` TEXT
- `lat` DECIMAL(10,8)
- `lon` DECIMAL(11,8)
- ~~`geo_point` POINT~~ → entfernt (SPATIAL INDEX nicht nullable auf Shared Hosting)
- `adresse_alt` JSON
- `bemerkung_historisch` TEXT
- `grid_n` INT
- `grid_m` INT
- `raster_beschreibung` TEXT
  - Raster ist **1/1-basiert**, Ursprung **links oben**

Straße, PLZ, Stadtteil und Stadt werden normalisiert in eigenen Tabellen geführt (→ 2.7).
Die API-Antworten liefern diese Felder als JOIN-Aliase (`strasse_aktuell`, `plz_aktuell`, `stadtteil`,
`stadt`, `wikidata_id_strasse`, `wikidata_id_stadtteil`, `wikidata_id_ort`) — abwärtskompatibel benannt.

### 2.3 Stolpersteine (`stolpersteine`)
- `id` INT PK AI
- `person_id` INT FK → personen.id
- `verlegeort_id` INT FK → verlegeorte.id
- `verlegedatum` DATE
- `inschrift` TEXT
- `hinweis` TEXT (öffentlich, personenbezogen; im Wikipedia-Export ersetzt er bei `kein_stein` die Ortsangabe, sonst folgt er nach `<br /><br />`; Wikitext erlaubt)
- `pos_x` INT (Spalte, 1-basiert)
- `pos_y` INT (Zeile, 1-basiert)
- ~~`geo_override` POINT~~ → ersetzt durch `lat_override` DECIMAL(10,8) / `lon_override` DECIMAL(11,8)
- `foto_pfad` VARCHAR(255)
- `foto_eigenes` TINYINT(1) (1 = eigenes Foto, 0 = fremdes)
- `foto_lizenz_autor` VARCHAR(255)
- `foto_lizenz_name` VARCHAR(100)
- `foto_lizenz_url` VARCHAR(255)
- `wikimedia_commons` VARCHAR(255) (Dateiname, z. B. `Stolperstein_Berlin.jpg`)
- `wikidata_id_stein` VARCHAR(50)
- `osm_id` BIGINT
- `status` ENUM('neu', 'validierung', 'freigegeben', 'archiviert', 'fehlerhaft', 'abgleich_wikipedia', 'abgleich_osm', 'abgleich_wikidata')
- `zustand` ENUM('verfuegbar', 'stein_fehlend', 'kein_stein', 'beschaedigt', 'unleserlich')

### 2.4 Dokumente (`dokumente`)
- `id` INT PK AI
- `person_id` INT FK nullable
- `stolperstein_id` INT FK nullable
- `titel` VARCHAR(255)
- `beschreibung_kurz` TEXT
- `typ` VARCHAR(20)
- `dateiname` VARCHAR(255)
- `dateipfad` VARCHAR(255)
- `quelle_url` VARCHAR(255)
- `hash` CHAR(64) UNIQUE
- `groesse_bytes` INT

### 2.5 Suchindex (`suchindex`)
Volltextindex getrennt von Kerntabellen.

- `id` INT PK AI
- `stolperstein_id` INT FK
- `personen_anteil` TEXT
- `lage_anteil` TEXT
- `dokumente_anteil` LONGTEXT
- FULLTEXT-Index auf allen drei Feldern

### 2.6 Weitere Tabellen
- `benutzer` — Login, Rollen (editor/admin); enthält Reset-Felder `passwort_reset_token` und `passwort_reset_ablauf`
- `konfiguration` — Stadtname und externe IDs konfigurierbar
- `templates` — Exportvorlagen mit Versionierung
- `audit_log` — Lückenlose Protokollierung aller Änderungen (inkl. LOGIN/LOGOUT)
- `validierungen` — Ergebnisse der Wikidata/OSM-Checks

### 2.7 Adress-Normalisierung
Straßen, Stadtteile, PLZ und Städte werden in eigenen Tabellen verwaltet und über eine
Bridge-Entität `adress_lokationen` verknüpft. `verlegeorte` hält nur eine FK darauf.

- `staedte` – `id`, `name` (UNIQUE), `wikidata_id`
- `stadtteile` – `id`, `name`, `wikidata_id`, `wikipedia_stadtteil`, `wikipedia_stolpersteine`, `stadt_id` FK
- `strassen` – `id`, `name`, `wikipedia_name`, `wikidata_id`, `stadt_id` FK (UNIQUE `name + stadt_id`)
- `plz` – `id`, `plz`, `stadt_id` FK (UNIQUE `plz + stadt_id`)
- `adress_lokationen` – `id`, `strasse_id` FK, `stadtteil_id` FK (nullable), `plz_id` FK (nullable)

**find-or-create-Muster:** `POST /api/adressen/lokationen` löst eine vollständige Adresse auf —
legt alle fehlenden Einträge an und gibt die Lokation zurück. Wikidata-IDs werden beim ersten
Vorkommen gesetzt und danach nie überschrieben. NULL-sichere Eindeutigkeit via MySQL `<=>` Operator.

---

## Projektstruktur
```
Stolpersteine/
├── backend/
│   ├── public/              # Document Root des Webservers
│   │   ├── index.php        # Einziger Einstiegspunkt (Router)
│   │   └── .htaccess        # Alle Requests → index.php; schützt src/, vendor/, config.php
│   ├── src/
│   │   ├── Api/
│   │   │   ├── BaseHandler.php       # Basisklasse (jsonBody, intParam, queryParam)
│   │   │   ├── Router.php            # URL-Matching mit {id}-Parametern
│   │   │   ├── Response.php          # Einheitliche JSON-Antworten
│   │   │   ├── AuthHandler.php       # POST /auth/login|logout, GET /auth/me, GET/PUT /auth/profil, POST /auth/passwort-vergessen|passwort-reset
│   │   │   ├── BenutzerHandler.php   # CRUD /api/benutzer (nur Admin) + POST /benutzer/{id}/passwort-reset + GET /benutzer/{id}/audit
│   │   │   ├── PersonenHandler.php   # CRUD /api/personen
│   │   │   ├── VerlegeorteHandler.php
│   │   │   ├── StolpersteineHandler.php
│   │   │   ├── DokumenteHandler.php  # CRUD + URL-Check + Spiegelung + Biografie
│   │   │   ├── AdressenHandler.php   # GET /adressen/strassen|stadtteile, POST /adressen/lokationen
│   │   │   ├── FotoHandler.php       # Upload, Commons-Import, Löschen, Vergleich
│   │   │   ├── KonfigurationHandler.php  # GET /konfiguration
│   │   │   ├── SucheHandler.php
│   │   │   ├── ImportHandler.php     # POST /api/import/analyze|preview|execute
│   │   │   ├── ExportHandler.php     # Wikipedia + OSM Export & Diff
│   │   │   ├── TemplateHandler.php   # GET/PUT /templates, GET /templates/{id}
│   │   │   └── PublicHandler.php     # GET /public/* (kein Auth, nur freigegeben)
│   │   ├── Repository/
│   │   │   ├── AuditRepository.php   # Zentrales Audit-Log (log() + findByBenutzer())
│   │   │   ├── BenutzerRepository.php # CRUD Benutzer + Reset-Token-Verwaltung
│   │   │   ├── PersonRepository.php
│   │   │   ├── VerlegeortRepository.php  # JOINs auf adress_lokationen
│   │   │   ├── AdresseRepository.php     # find-or-create für Adress-Normalisierung
│   │   │   ├── StolpersteinRepository.php
│   │   │   ├── DokumentRepository.php
│   │   │   ├── TemplateRepository.php    # Templates mit Versionierung
│   │   │   └── OeffentlichRepository.php # Alle öffentlichen Abfragen (nur freigegebene Steine)
│   │   ├── Website/                  # Öffentliche Website: App (Routing, Cache, CSP), Seiten, Suche, Daten,
│   │   │                             # BildService, Bilder, Bildnachweis, Lageplan, Format, Links, SeitenCache
│   │   ├── Service/
│   │   │   ├── DateiService.php      # Datei-Upload, Duplikat-Check via SHA-256
│   │   │   ├── MailService.php       # PHPMailer/SMTP-Wrapper, HTML+Text-E-Mails (Passwort-Reset)
│   │   │   ├── DokumentService.php   # URL-Check, PDF-Mirroring, Metadaten, Biografie-Zuweisung
│   │   │   ├── ImportService.php     # Excel/CSV-Import, Dry-Run, Duplikat-Erkennung
│   │   │   ├── SuchindexService.php  # Suchindex aufbauen/aktualisieren
│   │   │   └── ExportService.php     # Wikitext + OSM-Export, MediaWiki-API-Diff
│   │   ├── Auth/
│   │   │   └── Auth.php     # Session, Login, Rollen-Guards
│   │   └── Config/
│   │       ├── Config.php   # Konfigurationslader
│   │       ├── Logger.php   # Monolog-Singleton (log_dir aus Config, rotierende Logs)
│   │       └── Database.php # PDO-Singleton, setzt UTC + utf8mb4
│   ├── storage/             # Persistenter Dateispeicher (nicht web-zugänglich)
│   │   ├── .htaccess        # Zugriff verweigert (Apache 2.2 kompatibel)
│   │   ├── logs/            # App-Logs (app-*.log) + PHP-Fehlerlog – nicht im Git
│   │   └── spiegel/         # Gespiegelte externe PDFs – nicht im Git
│   ├── db/
│   │   ├── schema.sql       # Vollständiges DB-Schema v1.0
│   │   └── migrations/      # Schema-Änderungen
│   ├── composer.json        # PSR-4 Autoloading (Stolpersteine\)
│   └── config.example.php  # Vorlage für config.php (nicht im Git)
│
├── frontend/                # Verwaltungsoberfläche – Alpine.js + Pico CSS (kein Build-Schritt)
│   ├── index.html           # App-Shell: Login, Navigation, Router-Outlet
│   ├── css/
│   │   └── app.css          # Custom Styles (ergänzt Pico CSS)
│   └── js/
│       ├── config.js        # API-Basis-URL
│       ├── api.js           # fetch-Client (get/post/put/delete/upload)
│       ├── app.js           # Stores (auth, notify, router) + Haupt-Komponente
│       └── pages/
│           ├── login.js             # Login + Passwort-Vergessen + Passwort-Reset (Token-Link)
│           ├── benutzerverwaltung.js # Benutzer-CRUD (Liste, Filter, Modal mit Tabs, Audit-Log)
│           ├── dashboard.js     # Übersichts-Statistiken (klickbare Stat-Karten)
│           ├── personen.js      # Personen-CRUD (Liste, Filter, Modal, Löschen)
│           ├── verlegeorte.js   # Verlegeorte-CRUD + Adress-Lookup + Karte + Grid-Konfig
│           ├── stolpersteine.js # Stolpersteine-CRUD + Grid-Picker + Foto + Karte
│           ├── adressen.js      # Adress-CRUD (Städte, Stadtteile, Straßen, PLZ, Lokationen)
│           ├── dokumente.js     # Dokument-Verwaltung (Upload, URL, Spiegelung, Biografie)
│           └── export.js        # Export-Seite: Wikipedia + OSM, Templates, Diff-Ansicht
│
├── website/                 # Öffentliche Website – serverseitig in PHP gerendert (kein Build-Schritt)
│   ├── index.php            # Einstieg: lädt Backend (./api bzw. ../backend) und startet Website\App
│   ├── router.php           # Router für den PHP-Dev-Server (nicht deployt)
│   ├── .htaccess            # HTTPS, alle Pfade → index.php (außer api/, verwaltung/, uploads/, storage/)
│   ├── templates/           # PHP-Templates (layout.php, seiten/, teile/) – per .htaccess gesperrt
│   └── assets/              # site.css, site.js, icons.svg, fonts/ (Source Serif 4), vendor/ (Leaflet, Markercluster, Alpine)
│
├── bruno/                   # Bruno API-Collection (versioniert)
│   ├── bruno.json
│   ├── environments/
│   │   └── local.bru        # Lokale Umgebungsvariablen (baseUrl etc.)
│   ├── auth/
│   ├── personen/
│   ├── verlegeorte/
│   ├── stolpersteine/
│   │   └── foto/            # Upload, Commons-Import, Löschen, Vergleich
│   ├── dokumente/
│   ├── suche/
│   ├── import/
│   ├── export/
│   ├── templates/
│   ├── website/             # Verwaltung der Website (Prüflisten, Lizenzen, Quellen, Hinweise, QR)
│   └── public/              # Öffentliche Endpunkte (kein Login)
│
├── scripts/
│   ├── deploy.sh            # rsync-Deployment auf Shared Hosting per SSH (nicht im Git)
│   └── check-website.sh     # Rauchtest der öffentlichen Website per curl
│
├── uploads/                 # Fotos, PDFs (außerhalb public/, nicht im Git)
├── backend/API.md           # Vollständige Endpunkt-Dokumentation
├── projekt_solptersteine.md
├── .gitignore
└── README.md
```

**Deployment-Struktur beim Hoster** (`stst/`):
```
stst/
├── storage/          ← Persistenter Speicher (nie per rsync gelöscht)
│   ├── logs/         ← PHP-Fehlerlog (php.log) + App-Logs (app-*.log)
│   ├── spiegel/      ← Gespiegelte PDFs
│   └── cache/        ← Website-Cache: seiten/, bilder/ (Commons), rate/
├── api/              ← PHP-Backend (public/ + src/ + vendor/)
│   └── config.php    ← Produktionskonfiguration (nicht deployt)
├── verwaltung/       ← Verwaltungsoberfläche (frontend/)
└── (root)            ← Öffentliche Website (website/)
```

---

## 3. Suche & Filterung

### 3.1 Einfache Filter
- Personen: Nachname, Geburtsname, Geburtsjahr
- Steine: Status, Zustand, Verlegedatum, Ort, Verlegeort, Foto-Status, ohne_wikidata
- Orte: Stadtteil, Straße, PLZ

Beispiele:
- „Steine ohne Wikidata-ID"
- „Steine im Stadtteil Sudenburg"
- „Steine mit Zustand ≠ verfügbar"

### 3.2 Volltextsuche
- Durchsucht `suchindex`
- Kombination aus Volltext + Filtern
- Relevanzsortierung
- Inhalte: Personen, Lage, Dokumente

---

## 4. Externe Systeme & Synchronisation

### 4.1 Wikipedia-Export und Abgleich

**Grundprinzip:** Das interne System ist die „Source of Truth". Wikipedia ist das Ausgabemedium. Der Abgleich dient dazu, externe Änderungen in Wikipedia zu erkennen und selektiv zu übernehmen — nicht umgekehrt.

#### Export
- Für jeden **Stadtteil** wird eine eigene Wikipedia-Seite erzeugt
- Innerhalb der Seite sind die Einträge nach **Nachname, Vorname** sortiert
- Das Ausgabeformat orientiert sich an der Wikipedia-Vorlage für Stolpersteine (wikitable)
- Ein konfigurierbares Template (gespeichert in der Tabelle `templates`, `zielsystem = 'wikipedia'`) besteht aus zwei Teilen:
  - **Seitenvorlage**: umschließender Wikitext der gesamten Seite (Einleitung, Tabellenrahmen, Abschluss) mit Platzhaltern
  - **Zeilenvorlage**: Markup für genau eine Datenzeile (eine Person / ein Stein) mit Platzhaltern
- Der Export erzeugt vollständigen Wikitext, der direkt in eine Wikipedia-Seite übernommen werden kann

#### Abgleich (Diff-Funktion)
Ziel: Erkennen, ob seit dem letzten Export sinnvolle Änderungen in Wikipedia stattgefunden haben (z. B. neue Fotos, korrigierte Daten, ergänzte Wikidata-IDs), die in die internen Daten übernommen werden sollten.

Ablauf:
1. Die aktuelle Wikipedia-Seite wird per **MediaWiki API** eingelesen und geparst
2. Die exportierten Daten aus dem internen System werden mit dem Wikipedia-Ist-Stand **zeilenweise verglichen**
3. Unterschiede werden **feldweise hervorgehoben** (ähnlich einem Diff-Tool: alt/neu nebeneinander)
4. Der Benutzer entscheidet pro Unterschied, ob er den Wikipedia-Wert ins System übernimmt, verwirft oder ignoriert

Technische Randbedingungen:
- Wikipedia-Tabellen haben keine stabilen IDs; die Zuordnung erfolgt über **Nachname + Vorname** der Person
- Felder, die im internen System als „kanonisch" gelten (z. B. Koordinaten, Status), werden beim Abgleich nur angezeigt, nicht automatisch überschrieben
- Der Abgleich ist rein lesend; Schreibzugriffe auf Wikipedia sind nicht vorgesehen

#### Konfiguration
- Der Wikipedia-Seitenname für den Abgleich wird am Stadtteil-Datensatz (`stadtteile.wikipedia_stolpersteine`) hinterlegt; der allgemeine Stadtteil-Artikel unter `wikipedia_stadtteil`

### 4.2 Wikidata/OSM-Validierung
*(Vorgesehen, noch nicht implementiert)*

Mehrstufig:

- **Syntax-Check** (Format korrekt?)
- **Existenz-Check** (Item/Node existiert?)
- **Semantik-Check** (Typ passend?)

Ergebnisse werden in `validierungen` gespeichert.

---

## 5. Template-System

### 5.1 Templates (`templates`)
- `id` INT PK AI
- `name` VARCHAR(100) — `seite` oder `zeile`
- `version` INT
- `zielsystem` ENUM('wikipedia','osm','json','csv')
- `inhalt` LONGTEXT
- `aktiv` TINYINT(1) — 1 = aktuelle Version
- `erstellt_von`, `geaendert_von` VARCHAR(100)

### 5.2 Platzhalter

**Seite (Seitenebene)**
- `[[SEITE.STADTTEIL]]` – Stadtteilname
- `[[SEITE.STADTTEIL_WIKIDATA]]` – Wikidata-ID des Stadtteils
- `[[SEITE.STADTTEIL_WIKIPEDIA]]` – Wikipedia-Artikeltitel des Stadtteils
- `[[SEITE.STADTTEIL_WIKIPEDIA_LINK]]` – Wikipedia-Markup-Link: `[[Titel|Name]]` wenn Titel ≠ Name, `[[Titel]]` wenn gleich
- `[[SEITE.STOLPERSTEINE_WIKIPEDIA]]` – Wikipedia-Seite der Stolpersteinliste
- `[[SEITE.ZEILEN]]` – alle gerenderten Tabellenzeilen
- `[[SEITE.ANZAHL_ZEILEN]]` – Anzahl der Stolpersteine

**Person (Zeilenebene)**
- `[[PERSON.NAME_VOLL]]` – Nachname, Vorname (geb. Geburtsname)
- `[[PERSON.VORNAME]]`
- `[[PERSON.NACHNAME]]`
- `[[PERSON.GEBURTSNAME]]`
- `[[PERSON.GEBURTSDATUM]]` – auf Deutsch formatiert (z. B. „15. März 1910"), respektiert Genauigkeit (tag/monat/jahr)
- `[[PERSON.STERBEDATUM]]` – wie Geburtsdatum
- `[[PERSON.BIOGRAFIE_KURZ]]`
- `[[PERSON.WIKIPEDIA_NAME]]`, `[[PERSON.WIKIDATA_ID]]`

**Ort (Zeilenebene)**
- `[[ORT.ADRESSE]]` – Straße + Hausnummer + Beschreibung (kombiniert)
- `[[ORT.STRASSE]]`, `[[ORT.HAUSNUMMER]]`, `[[ORT.STRASSE_WIKIPEDIA]]`
- `[[ORT.STADTTEIL]]`, `[[ORT.PLZ]]`
- `[[ORT.BESCHREIBUNG]]`, `[[ORT.BEMERKUNG_HISTORISCH]]`
- `[[ORT.FOTO]]`, `[[ORT.FOTO_AUTOR]]`, `[[ORT.FOTO_LIZENZ]]`, `[[ORT.FOTO_LIZENZ_URL]]` – Foto des Verlegeorts (Hauptbild, sonst erstes Foto mit Commons-Datei)

**Stein (Zeilenebene)**
- `[[STEIN.INSCHRIFT_BR]]` – Inschrift Großschrift, Zeilenumbrüche als `<br />`
- `[[STEIN.INSCHRIFT]]` – Inschrift Großschrift
- `[[STEIN.VERLEGEDATUM]]` – Format DD.MM.YYYY
- `[[STEIN.LAT]]`, `[[STEIN.LON]]`
- `[[STEIN.WIKIMEDIA_COMMONS]]`, `[[STEIN.COMMONS_DATEI]]` (Dateiname wie auf der Commons-Dateiseite, für den Wikipedia-Export), `[[STEIN.FOTO_AUTOR]]`, `[[STEIN.FOTO_LIZENZ]]`, `[[STEIN.FOTO_LIZENZ_URL]]`
- `[[STEIN.WIKIDATA_ID]]`, `[[STEIN.OSM_ID]]`, `[[STEIN.STATUS]]`, `[[STEIN.ZUSTAND]]`

---

## 6. Technische Architektur

### 6.1 Schichtenmodell
- **Repository-Schicht**: Datenzugriff (PDO, prepared statements)
- **Service-Schicht**: Import, Sync, Export, Suche
- **REST-API**: `/api/personen`, `/api/stolpersteine`, `/api/verlegeorte`, `/api/dokumente`, `/api/suche`, `/api/export`, `/api/konfiguration`
- **Frontend**: nutzt ausschließlich REST-API

### 6.2 Dateisystem statt BLOB
- Alle Dateien (Fotos, PDFs) im Dateisystem (`uploads/`)
- DB speichert nur Pfade
- SHA-256-Hash zur Duplikaterkennung
- Erlaubte MIME-Typen: `image/jpeg`, `image/png`, `image/webp`, `image/tiff`, `application/pdf`
- Max. Dateigröße: 20 MB
- Verzeichnisstruktur nach Jahr/Monat: `uploads/2025/03/`

### 6.3 Rollen & Rechte
- **editor**: Datenpflege (CRUD), Exporte
- **admin**: zusätzlich Löschen, Sync, Benutzerverwaltung, Template-Verwaltung, Änderungsprotokoll (Audit-Log)
- Das Audit-Log sehen **ausschließlich Admins** – Editoren weder in der Oberfläche noch über die API (siehe Phase 11)

### 6.4 Technische Entscheidungen
- Zeitzone: `SET time_zone = '+00:00'` bei jedem DB-Connect → alle DATETIME-Felder in UTC
- Kein SPATIAL INDEX (Shared Hosting, nullable POINT nicht erlaubt) → lat/lon als DECIMAL
- Session-basierte Auth mit `session_regenerate_id()` nach Login
- Secure-Cookie-Flag: wird automatisch deaktiviert für `localhost` und `127.*` (inkl. Port-Erkennung)
- Fehlerdetails nur im Debug-Modus (`app.debug = true`) nach außen
- Logging: Monolog mit `RotatingFileHandler` (7 Tage), Log-Pfad per `app.log_dir` in config.php konfigurierbar
- Deployment: `storage/` liegt eine Ebene über `api/` auf dem Server (`stst/storage/`), wird nie per rsync gelöscht; `vendor/` und `src/` liegen direkt unter `api/`

---

## 7. Import

### 7.1 Manueller Import
- Excel-Upload
- Spalten-Mapping
- Keine automatischen Jobs

### 7.2 Dry-Run
- Analyse ohne Speicherung
- Anzeige:
  - neue Personen
  - neue Steine
  - Konflikte
  - fehlerhafte Zeilen
- Erst nach Bestätigung wird importiert

---

## 8. Roadmap

### ✅ Phase 1: Fundament
- DB-Schema (`backend/db/schema.sql`)
- Composer / PSR-4 Autoloading
- Config-Klasse + PDO-Singleton (UTC, utf8mb4)
- Router + Response-Klassen
- Auth: Login, Logout, Session, Rollen-Guards
- CRUD für Personen, Verlegeorte, Stolpersteine
- Audit-Log (zentral via AuditRepository)

### ✅ Phase 2: Dateien & Dokumente
- `DateiService`: Upload, SHA-256-Duplikatprüfung, Verzeichnisstruktur nach Jahr/Monat
- `DokumentRepository` + `DokumenteHandler`: CRUD `/api/dokumente`
- Unterstützt Datei-Upload (multipart) und URL-Dokumente (JSON)
- URL-Prüfung: `GET /dokumente/url-pruefung` (Batch-Status aller Dokument-URLs), `POST /dokumente/url-check`, `POST /dokumente/url-info`
- PDF-Spiegelung: `POST /dokumente/{id}/spiegel` (lokal cachen), `GET /dokumente/{id}/spiegel` (Download)
- Biografie-Zuweisung: `POST /dokumente/{id}/biografie` – verknüpft Dokument als Biografie einer Person

### ✅ Phase 3: Suche
- `SuchindexService`: Index aufbauen, bei Personen-/Verlegeort-Updates automatisch aktualisieren
- `SucheHandler`: Volltextsuche + einfache Filter kombinierbar (`/api/suche`)
- Relevanzsortierung bei Volltextsuche
- Filter `ohne_wikidata=1` in `/api/stolpersteine` implementiert und getestet
- `GET /api/stolpersteine/{id}` liefert `suchindex_aktualisiert_am` (null = kein Indexeintrag)

### ✅ Phase 4: Import
- `ImportService`: Excel/XLSX/ODS/CSV einlesen via PhpSpreadsheet
- `POST /api/import/analyze` – Spaltenvorschau für Mapping-UI (erste 5 Zeilen + Feldliste)
- `POST /api/import/preview` – Dry-Run mit Mapping: zeigt neue/vorhandene Personen & Orte, Fehlerzeilen
- `POST /api/import/execute` – tatsächlicher Import in einer DB-Transaktion mit Audit-Log
- Duplikat-Erkennung: Person per Nachname+Vorname, Verlegeort per Straße+Hausnummer
- Innerhalb einer Datei werden mehrere Steine am selben Ort korrekt zusammengeführt
- `PersonRepository::findByName()` und `VerlegeortRepository::findByAddress()` als Lookup-Methoden
- PhpSpreadsheet `RichText`-Objekte werden per `getPlainText()` entladen
- HTML-Tags werden aus Freitextfeldern (`biografie_kurz`, `bemerkung_historisch`, `beschreibung`) entfernt
- Wikidata-IDs für Straße und Stadtteil werden beim Import direkt in die normalisierten Tabellen geschrieben

### ✅ Phase 5: Wikipedia-Export & Abgleich
- `stadtteile.wikipedia_name` aufgeteilt in `wikipedia_stadtteil` (Stadtteil-Artikel) und `wikipedia_stolpersteine` (Stolpersteinliste für Export/Diff)
- Template-System: Tabelle `templates` mit Versionierung (neue Version nur bei Inhaltsänderung, ältere Versionen werden deaktiviert)
- Zwei Templates je Format: `name="seite"` (Seitenrahmen) + `name="zeile"` (eine Tabellenzeile)
- Vollständiger Platzhalter-Satz für Person, Ort, Stein und Seitenkontext
- `ExportService::wikipedia()` – generiert vollständigen Wikitext per `strtr()` mit Platzhaltern
- `ExportService::wikipediaDiff()` – lädt Live-Wikitext per MediaWiki Action-API (`action=query&prop=revisions`)
- `ExportHandler` / `TemplateHandler` – `/api/export/wikipedia`, `/api/export/wikipedia/diff`, `/api/templates`
- Frontend Export-Seite: Kategorie-Tabs (Wikipedia / OSM / Wikidata), Wikipedia Sub-Tabs (Export / Templates)
- Export-Tab: Stadtteil-Auswahl, zwei Textfelder nebeneinander (lokal ↔ live), zeilenweiser Diff mit Zeichen-Hervorhebung (jsdiff)
- Template-Editor: Platzhalter-Sidebar zum Anklicken (mit Undo-Unterstützung via execCommand), Versionsnummer-Anzeige
- Alle Export- und Template-Endpunkte nur für Admins zugänglich

### ✅ Phase 5b: OSM-Export
- `ExportService::osmDiff()` – vergleicht interne Daten mit OSM-Ist-Stand
- `ExportService::osmDatei()` – erzeugt OSM-kompatible Exportdatei
- `GET /export/osm/diff` und `GET /export/osm/datei` (nur Admin)
- Frontend Export-Seite: OSM-Tab mit Diff-Ansicht und Download

### Phase 6: Externe Validierung (Wikidata/OSM)
- OSM-Abgleich: siehe Phase 5 (Diff-Ansicht, OSM-IDs übernehmen).
- **Wikidata-Abgleich** (Export → Wikidata, nur Admin; Ablauf in `wikidata_abgleich.md` §8):
  - Feldplan als versionierte Templates `wikidata_felder` / `wikidata_felder_schwelle` (Tabellen-Editor), Suchabfrage `wikidata_abfrage`.
  - Drei Richtungen: Stein fehlt in Wikidata (Kandidatensuche sicher/möglich, sonst `CREATE`), Stein auf beiden Seiten
    (Feldvergleich, je Feld DB führend oder „prüfen“), Objekt nur in Wikidata (zuordnen oder akzeptieren).
  - Schreiben nach Wikidata nur über erzeugte QuickStatements (blockweise); Übernahme nach DB für QID, OSM-ID,
    Verlegedatum, Bild, Personen-QID mit Audit.
  - Akzeptierte Unterschiede in `wikidata_akzeptiert`, an beide Werte gebunden.
  - `stadtteile.wikidata_liste`: Wikidata-Objekt der Stolpersteinliste (P361), Liste zusätzlich als URL (P973).
- Offen: generische Checks mit Speicherung in `validierungen`.

### ✅ Phase 7: Frontend
- **Alpine.js** (kein Build-Schritt, CDN), **Pico CSS** für Basis-Styling
- Hash-basiertes Routing via `Alpine.store('router')`
- `js/api.js` als zentraler HTTP-Client (fetch-basiert, Cookie-Auth)
- `js/app.js` mit Stores: `auth`, `notify`, `router`, `config` (lädt Stadtkonfiguration nach Login)
- Jede Seite ist eine eigene `Alpine.data()`-Komponente in `js/pages/`

Implementiert:
- ✅ Login-Seite + Session-Handling
- ✅ Dashboard mit Statistiken
- ✅ Personen-Verwaltung (Liste mit Name-Filter, Modal Anlegen/Bearbeiten, Lösch-Bestätigung, `wikipedia_name`)
- ✅ Verlegeorte-Verwaltung:
  - Normalisierte Adress-Eingabe mit Autocomplete-Lookup
  - Inline-Formular „Neue Adresse" (`POST /adressen/lokationen`)
  - Anzeige gewählter Adresse mit Wikidata-Buttons
  - Leaflet-Karte zur Koordinateneingabe
  - Grid-Konfiguration (Rasterbreite/-höhe + Beschreibung)
- ✅ Stolpersteine-Verwaltung:
  - Namenssuche (Vorname/Nachname/Geburtsname), Straße, Stadtteil, Status, Zustand, Foto-Filter
  - Verlegedatum einheitlich als DD.MM.YYYY formatiert
  - Personen-Lookup mit `Vorname Nachname (geb. Geburtsname)` + Geburtsdatum
  - Verlegeort-Lookup mit Beschreibung
  - Visueller Grid-Picker mit Anzeige belegter Positionen
  - Foto-Upload (lokal) und Wikimedia-Commons-Import
  - SHA1-Vergleich lokal ↔ Commons mit Lizenzanzeige
  - Koordinaten-Overrides (lat/lon) mit Leaflet-Karte
  - Einfüge-Handler: entfernt umschließende Anführungszeichen in Inschrift-Feld
- ✅ Adress-Verwaltung (`adressen.js`):
  - Unterseiten: Städte, Stadtteile, Straßen, PLZ, Lokationen
  - Vollständiges CRUD für alle Adressentitäten
  - Straßen mit `wikipedia_name` und `wikidata_id`
  - Stadtteile mit `wikidata_id` (Magdeburg: 40 Stadtteile vorgeseedet)
- ✅ Import-Wizard:
  - Datei-Upload → Spaltenvorschau → Feld-Mapping → Dry-Run → Ausführen
  - Fortschrittsanzeige, Zeilen-Status-Tabelle
- ✅ Klickbare Tabellenzeilen in allen Listen (Klick = Bearbeiten, dezenter Hover-Effekt)
- ✅ Export-Seite: Wikipedia-Export, Template-Verwaltung, Diff-Ansicht (nur Admin)

- ✅ Dokument-Verwaltung: Upload, URL-Dokumente, Spiegelung, Biografie-Zuweisung, URL-Prüfung

- ✅ Benutzerverwaltung (`benutzerverwaltung.js`): Liste, Filter, Modal mit Tabs (Stammdaten + Audit-Log), Reset-Mail-Button
- ✅ Profil-Seite (`profil.js`): E-Mail und Passwort ändern
- ✅ Login: Passwort-Vergessen-Flow + Token-basiertes Reset-Formular

Ausstehend: –

### ✅ Phase 8: Öffentliche Website

- Neue Backend-Endpunkte `/public/*` (kein Auth, nur `freigegeben`)
  - `GET /public/statistiken`
  - `GET /public/stolpersteine` (Liste für Karte + Suche)
  - `GET /public/stolpersteine/{id}` (Detailansicht)
  - `GET /public/suche?q=` (Volltext-Suche)
- Neues Frontend-Verzeichnis `website/` (eigenständig, kein Pico CSS)
  - Leaflet-Karte mit MarkerCluster-Unterstützung und Popup-Links
  - Paginierte Personenliste mit clientseitiger Filterung
  - Detailansicht: Foto (lokal oder Wikimedia Commons), Biografie, Dokument-Link, externe Links (Wikidata, Wikipedia, OpenStreetMap)
  - Hash-Routing: `#karte`, `#liste`, `#stein/{id}`
- Deployment-Skript `scripts/deploy.sh` (rsync über SSH)
- CORS-Konfiguration für Entwicklung (`localhost:8002`)

### ✅ Phase 8b: Neue öffentliche Website (Konzept: [konzept_website.md](konzept_website.md))

- Die Hash-SPA ist durch serverseitig gerenderte PHP-Seiten ersetzt (`backend/src/Website/`, `website/templates/`)
- Startseite mit Kennzahlen, Stadtteile, Personenregister, Verlegeorte, Steinliste, Karte, „In meiner Nähe“
- Verlegeort-Seite mit Lageplan (nur Freigegebenes, Raster verdichtet), Stein-Detailseite mit Fakten und Biografie-Quelle
- Suche: einfach, erweitert, Volltext in Dokumenttexten (`dokument_texte`); PDFs werden nur verlinkt, nie ausgeliefert
- Bilder über `/bild/…` mit Bildnachweis; Commons-Bilder ohne Lizenzdaten werden nicht gezeigt
- Verwaltungsseite *Website*: Prüflisten, Lizenzen nachladen, Quellen, Hinweise, Konfiguration, QR-Codes
- Verwaltung → Website → Bilder: Startbild und Bild je Stadtteil wählbar (sonst automatisch)
- Migrationen 010 (Quellen, Konfiguration), 011 (Dokumenttexte), 012 (Hinweise), 013 (Bild je Stadtteil)

### ✅ Phase 9: Benutzerverwaltung & Passwort-Reset
- Admin-CRUD für Benutzer: Liste (Filter), Anlegen, Bearbeiten, Löschen
- Admin vergibt kein Passwort — zufälliger unbrauchbarer Hash bei Anlage, Einladungsmail automatisch
- `POST /benutzer/{id}/passwort-reset` — Admin löst Reset-Mail für beliebigen Benutzer aus
- Audit-Log-Tab im Bearbeitungs-Modal (Aktionen des Benutzers)
- E-Mail als Pflichtfeld bei Anlage und Bearbeitung
- `MailService` (PHPMailer/SMTP): HTML+Plaintext-Mails im App-Design, lokaler Mailcatcher unterstützt
- Token-basierter Passwort-Reset: `bin2hex(random_bytes(32))`, 30 Minuten gültig, einmalig verwendbar
- Login-Seite: „Passwort vergessen"-Flow mit Enumeration-Schutz + Reset-Formular (Token per URL)
- Profil-Seite: eigene E-Mail und Passwort ändern (`GET/PUT /auth/profil`)

### Phase 10: Feinschliff & Erweiterungen
- Wikidata/OSM-Validierung (Phase 6)
- Optimierungen und erweiterte Filter
- ✅ **Wikilinks in Verlegeort-Beschreibungen** (`verlegeorte.beschreibung`, `bemerkung_historisch`,
  `stolpersteine.hinweis`): Der Wikipedia-Export übernimmt sie unverändert. Alle anderen Ausgaben gehen über
  `Service\Wikitext`: Website `html()` (Wikilinks → Links auf de.wikipedia, `<br />` → Umbruch),
  Suchindex, öffentliche API und OSM `klartext()` (Linktext, Umbruch → „ – “).
  Straßennamen in Beschreibungen verlinkt der Wikipedia-Export selbst über `strassen.wikipedia_name`
  (ganze Namen, längster zuerst, je Zeile einmal, nicht doppelt zur Hauptstraße, vorhandene Links bleiben).
  Straßenlinks gehören deshalb nicht von Hand in die Beschreibung, sondern als Lemma an die Straße.
  Stand Dezember 2026: alle Straßen mit eigenem Artikel haben ein Lemma, die übrigen führen nur zu Begriffsklärungen.
  Links anderer Bearbeiter aus den Listen übernommen (Dezember 2026): Otto-von-Guericke-Denkmal (VO 347),
  Knochenhauerufer (VO 297, 378), Berliner Stein Herbert Goldschmidt als `hinweis`. Bewusst nicht übernommen:
  „Mehr Infos zu Johann Schellheimer“ (doppelt zu NameArtikel).
- ✅ **Wikipedia-Prüfung** (`Service\WikipediaLinkService`, `js/wikitext.js`): In Wikitext-Feldern echte
  Zeilenumbrüche statt `<br />` (Export wandelt um). Syntaxprüfung beim Tippen und Linkprüfung (Artikel,
  Weiterleitung, Begriffsklärung, Abschnitt, „Straße verlinkt der Export ohnehin“) unter Beschreibung,
  historischer Bemerkung, Hinweis und den Lemma-Feldern; Gesamtprüfung unter Export → Wikipedia → Linkprüfung.

### Phase 11: Änderungsprotokoll (Audit-Log sichtbar machen)

Ziel: Der Datenverantwortliche kann nachvollziehen, wer wann was geändert hat – zentral über alle Objekte und
direkt am einzelnen Objekt. Grundlage ist `audit_log` (INSERT/DELETE mit voller Zeile, UPDATE mit den
geänderten Feldern alt/neu – siehe Schritt 0).

**Berechtigung – explizit nur Admins:**
- Alle Audit-Endpunkte rufen `Auth::requireAdmin()` auf (Prüfung auf `rolle === 'admin'`, nicht „nicht editor“).
- Editoren sehen weder Menüpunkt, Verlauf-Tab noch Feldhistorie; das Ausblenden im Frontend ist nur Komfort,
  geschützt wird im Backend. Je Endpunkt ein Test: Editor → 403.
- Audit-Daten tauchen in keiner anderen Antwort auf (Dashboard, Suche, öffentliche API, Website).
- Sensible Felder (`passwort_hash`, Tokens) werden in der Anzeige grundsätzlich unterdrückt.
- Zugriffe werden über `Logger::get()` protokolliert (Lesen debug, Wiederherstellen info).

**Leitfragen:** Was hat sich seit Datum X geändert (z. B. freigegebene Steine eines Stadtteils seit dem letzten
Wikipedia-Upload)? Wer hat ein Feld (Inschrift, Status) wann geändert und was stand vorher da? Was hat ein
Benutzer in einem Zeitraum getan? Wer hat was freigegeben? Was wurde gelöscht? Was haben Skripte/Migrationen geändert?

**Zentrale Seite „Änderungsprotokoll“ (Admin-Menü):**
- Filter: Zeitraum (Vorgaben + „seit Datum“), Benutzer (gruppiert Menschen / Systeme wie `migration-*`,
  `korrektur*`, `claude`, `wiederherstellung`), Objekttyp (fachliche Namen statt Tabellen), Aktion,
  **Feld** (optional mit Zielwert, z. B. `status → freigegeben`), Stadtteil, Freitext in alt/neu, Datensatz-ID.
- Voreinstellung: letzte 7 Tage, nur fachliche Änderungen. Technische Aktionen (`URL_CHECK`, `SPIEGEL`,
  `LIZENZ`, `REFRESH_DATEINAME`, `LOGIN`/`LOGOUT`, zusammen gut ein Viertel der Einträge) standardmäßig ausgeblendet.
- Zeile: Zeit, Benutzer, Objekt mit sprechendem Namen und Link, Kurzdiff der geänderten Felder.
  Aufgeklappt: nur geänderte Felder alt ↔ neu, bei langen Texten Wort-Diff; `geaendert_am/_von` ausgeblendet.
- Massenläufe (gleicher Benutzer, viele Objekte, kurzer Zeitraum) als einklappbarer Block.
- Gelöschte Objekte: Name aus dem Altwert, deutlich markiert.

**Am Objekt (Stein, Person, Verlegeort):**
- Tab „Verlauf“ mit allen Einträgen des Objekts, Schalter „inkl. zugehöriger“
  (Stein: Personenzuordnung, Fotos, Zuschnitte; Verlegeort: seine Steine und Fotos).
- Feldhistorie: Uhr-Symbol an wichtigen Feldern (Inschrift, Status, Name, Adresse) → Wertefolge mit Zeit und Benutzer.
- Link „Im Protokoll öffnen“ → zentrale Seite mit vorbelegtem Filter.

**API/Backend:**
- `GET /audit` (Filter wie oben, seitenweise), `GET /audit/objekt/{typ}/{id}?verbundene=1`,
  `GET /audit/feld/{typ}/{id}/{feld}`, später `POST /audit/{eintrag}/wiederherstellen`.
- `AuditService`: Anzeigename je Objekt, deutsche Feldnamen je Tabelle (nicht abgebildete Felder
  ausblenden), Kennzeichnung System-Benutzer. Feldfilter per `JSON_EXTRACT` (Datenmenge klein, keine neuen Indizes nötig).

**Schritte:**
0. ✅ **Sparsam protokollieren** (`AuditRepository::log`, gilt für alle Aufrufer; ebenso `prod-sql-runner.php`):
   INSERT/DELETE speichern die vollständige eigene Zeile, UPDATE nur die geänderten fachlichen Felder (alt/neu).
   Speichern ohne fachliche Änderung erzeugt keinen Eintrag; technische Felder (`geaendert_*`, `erstellt_*`,
   `zuletzt_benutzt_am`, `suchindex_aktualisiert_am`, `commons_geprueft_am`, `url_geprueft_am`) zählen nicht.
   Mitgeladene Werte anderer Tabellen (Personenname, Straße, Stadtteil am Stein) werden nicht mehr gespeichert,
   Passwörter/Tokens nie. Hintergrund (Produktion, Dezember 2026): 13,4 MB, davon nur 0,8 MB echte Änderungen;
   446 Einträge ohne jede Änderung.
   ✅ Bestand am 17.12.2026 einmalig bereinigt (nach Sicherung): Leer-Updates, `URL_CHECK` und
   `REFRESH_DATEINAME` gelöscht, Vollzeilen auf Änderungen bzw. eigene Spalten verkleinert –
   11.201 → 9.365 Einträge, 13,4 → 4,1 MB; Anzahl fachlicher Änderungen vorher/nachher identisch geprüft.
   `SPIEGEL`, `LIZENZ`, LOGIN bleiben. Keine zeitliche Löschfrist – Änderungen an Namen, Inschriften usw.
   bleiben dauerhaft nachvollziehbar.
1. ✅ **Lücken geschlossen:** Adressdaten (Städte, Stadtteile, Straßen, PLZ, Adress-Lokationen) über
   `Service\AdressProtokoll` – Stand der kleinen Tabellen vor/nach jedem Schreibvorgang, Unterschiede als
   INSERT/UPDATE/DELETE; erfasst auch implizites Anlegen über die Verlegeort-Maske und nachgetragene Wikidata-IDs.
   Templates: nur schlanker Verweis je neuer Version (INSERT mit name, zielsystem, version, vorgaenger_id) –
   Inhalt und Verlauf stehen ohnehin versioniert in `templates`; Phase 11 zeigt den Diff aus der Tabelle.
   Quellen: `CREATE` → `INSERT`. Nicht erfasst: Adressen, die der Massenimport anlegt (`ImportService`).
2. ✅ **Zentrale Seite „Protokoll“** (`#protokoll`, Menü nur für Admins; `GET /audit`, `GET /audit/optionen`,
   `AuditHandler` + `Service\AuditService`): Filter Zeitraum (Ortszeit → UTC), Objekttyp, Benutzer (Menschen/Systeme),
   Aktion, Objekt-ID, Freitext in Werten, „Technisches zeigen“; Einträge mit sprechendem Namen und Sprung zum Objekt,
   aufgeklappt Feld-Diff (Wort-Diff bei langen Texten), Massenläufe ab 5 Einträgen gebündelt, 50 je Seite.
   Altbestand mit Vollzeilen wird bei der Anzeige auf die Änderungen reduziert. Editor → 403 (Test).
3. ✅ **Verlauf am Objekt und weitere Filter:** Knopf „🕘 Verlauf“ im Kopf der Masken Stein, Person, Verlegeort
   (nur Admins) öffnet einen gemeinsamen Dialog (`js/verlauf.js`, `GET /audit/objekt/{typ}/{id}?verbundene=1`,
   „inkl. zugehöriger“: Stein → Personen, Person → Steine, Verlegeort → Steine, Fotos, Adresse). Uhr-Symbole an
   Nachname, Vorname, Status, Inschrift, Hinweis, Hausnummer, Beschreibung zeigen die Wertefolge des Felds.
   Protokollseite: Filter Stadtteil (Objekte, die heute dort liegen), Feld (+ neuer Wert) und Zeitraum
   „seit letztem Wikipedia-Upload“ (`Service\WikipediaStichtage`: letzte eigene Bearbeitung der Stadtteilliste
   per `list=usercontribs`; Benutzer aus config.php `wikipedia.benutzer`, sonst `commons.bot_user` vor dem „@“;
   15 Minuten Cache). Gemeinsame Anzeige-Helfer in `js/protokoll-hilfen.js`.
4. Feldwert wiederherstellen (über den normalen Speicherweg, erzeugt selbst einen Audit-Eintrag), CSV-Export.
   Wiederherstellen gelöschter Objekte erst danach (Fremdschlüssel).

### Phase 12: Ideen aus dem Austausch mit der AG Stolpersteine (Dezember 2026, noch offen)

**Verlegeort:**
- **Verlegenummer der Stadt** (`verlegeorte.verlegenummer`, `VARCHAR` statt `INT` wegen möglicher Präfixe/führender
  Nullen, eindeutig, wenn gesetzt). Wird von der Stadt vergeben, u. a. im offiziellen Gedenkbuch verwendet.
  Pflegbar in der Verwaltung, sichtbar auf der Website, eigene Suche (exakte Nummer → direkt zum Ort).
  Laut AG genau eine Nummer je Verlegeort; Grundlage war immer die historische Anschrift.
- **Fototyp „historisch“** (historische Aufnahme des Wohnhauses) in `verlegeort_fotos.typ`. Fotos stellt die AG.
  Quelle/Urheber, Aufnahmejahr (ungefähr) und Nutzungsrecht erfassen; nicht Hauptbild, nicht nach Commons und
  nicht in Zuschnitte/Steineditor, solange keine freie Lizenz vorliegt. Website: eigener Abschnitt „Damals“.
- **Historische Anschrift:** steht heute als Freitext in `bemerkung_historisch` (185 von 295 Orten, Stand 21.12.2026) und erscheint auf
  der Orts- und (seit Dezember 2026) der Steinseite als „Damalige Adresse“. `adresse_alt` (JSON, Zeile unter der
  Überschrift) ist ungenutzt. In der Produktion sauber; bewusst Gebäudenamen statt Anschrift bei VO 83, 208
  (Pfeiffersche Stiftungen) und 215 (Gemeindehaus St. Ambrosius). VO 342 („vor dem Eingang“) am 21.12.2026 in die Beschreibung verschoben.
  Zusammen mit der Verlegenummer umstellen.

**Person** (Begriffe Verfolgungsgrund, Schicksal, Sterbeort mit dem Nutzer abgestimmt):
- **Verfolgungsgrund** (Mehrfachauswahl, eigene Tabelle `verfolgungsgruende` + `personen_verfolgungsgruende`):
  jüdisch (verfolgt als Jüdin/Jude), Sinti und Roma, politisch/Widerstand, Zeugen Jehovas, Homosexualität,
  „Euthanasie“-Opfer (Krankenmorde), als „asozial“/„Berufsverbrecher“ verfolgt, Fahnenflucht/Wehrkraftzersetzung, sonstige.
  NS-Begriffe auf der Website in Anführungszeichen.
- **Schicksal** (`personen.schicksal`), am Wortschatz der Inschriften ausgerichtet: ermordet, hingerichtet, tot (an Haftfolgen u. Ä.),
  Flucht in den Tod, überlebt, Flucht/Emigration (überlebt), unbekannt. Ersetzt ein reines „überlebt ja/nein“.
- **Sterbeort** (`personen.sterbeort_id` → Ortstabelle mit Wikidata-ID, z. B. Auschwitz, Theresienstadt, Riga,
  Bernburg), passend zum vorhandenen `sterbedatum`. Bei Flucht in den Tod der tatsächliche Ort (z. B. Magdeburg).
  Später evtl. Deportation (Datum, Ziel) als eigene Stationen.
- Vorbelegung: Prüfliste an die AG (Dezember 2026, Excel mit Vorschlägen aus der Recherche); deren Rücklauf
  (Verlegenummern, Verfolgungsgrund, Schicksal, Sterbeort, fehlende Orte/Steine) per `prod-sql.sh plan` einspielen.
- Website: Anzeige + Filter; Wikidata-Abgleich: Sterbeort (P20); Export-Platzhalter + Legende in `export.js`.
