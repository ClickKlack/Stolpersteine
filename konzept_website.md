# Öffentliche Website – Gesamtkonzept

Stand: 11.12.2026 · ergänzt [projekt_solptersteine.md](projekt_solptersteine.md) · umgesetzt im Branch `feature/website-neu` (Abschnitt 13)

## 0. Ausgangslage

Die heutige Website (`website/`) ist eine Hash-SPA mit drei Ansichten: Karte, Personenliste, Stein-Detail.
Sie nutzt vier öffentliche Endpunkte (`/public/statistiken|stolpersteine|stolpersteine/{id}|suche`).

Was fehlt bzw. nicht stimmt:

| Befund | Folge |
|---|---|
| Kein Verlegeort als eigene Seite, obwohl Raster, Lageplan, Ortsfotos und Zuschnitte gepflegt werden | Die wertvollste Arbeit der Verwaltung ist öffentlich unsichtbar |
| Hash-URLs (`#stein/42`) | Suchmaschinen indexieren die Seiten kaum, Angehörige finden Namen nicht über Google |
| `foto_pfad` wird als `/api/uploads/…` geladen, diese Route gibt es nicht | Lokale Fotos werden öffentlich nicht angezeigt |
| 788 Steinfotos liegen auf Commons, nur bei 1 sind Autor/Lizenz gespeichert | Bildnachweis nach CC-Lizenz derzeit nicht möglich |
| Suchindex enthält von Dokumenten nur Titel und Kurzbeschreibung | Volltextsuche in den Biografien ist nicht möglich |
| Biografie-Link ohne Quellenangabe, Emojis als Icons, Footer „tbd" | Wirkt unfertig, Quelle (magdeburg.de) wird nicht genannt |
| Alpine, Leaflet über unpkg.com, Bilder direkt von Wikimedia | Datenübertragung an Dritte ohne Hinweis (DSGVO) |

Datenbestand (lokal): 801 Personen, 801 Steine (478 freigegeben), 258 Verlegeorte (180 mit freigegebenen Steinen, max. 32 Steine an einem Ort), 40 Stadtteile, 426 Biografie-PDFs (425 von magdeburg.de, alle gespiegelt), 493 Steine mit Rasterposition.

---

## 1. Leitlinien

1. **Der Mensch steht im Mittelpunkt.** Jede Seite führt zum Namen und zur Geschichte eines Menschen. Statistik ist Einstieg, nicht Selbstzweck.
2. **Der Ort ist der Rahmen.** Stolpersteine liegen vor dem letzten frei gewählten Wohnort. Wer vor dem Ort steht, sieht eine Gruppe von Steinen, meist eine Familie. Darum gehört jeder Stein zu einer **Verlegeort-Seite**.
3. **Jede Quelle wird genannt.** Kein Bild ohne Bildnachweis, keine Biografie ohne Herkunft. Was nicht belegt werden kann, wird nicht gezeigt.
4. **Fremde Dokumente werden nur verlinkt.** Gespiegelte PDFs dienen nur der Sicherung und dem Suchindex. Sie werden nie ausgeliefert, eingebettet oder angezeigt.
5. **Würdevoll und ruhig.** Keine Effekthascherei, keine Emojis, kein Tracking, keine Werbung, keine Gamification.
6. **Für alle nutzbar.** Mobil zuerst (Menschen stehen mit dem Handy vor dem Stein), barrierefrei nach WCAG 2.1 AA, druckbar.
7. **Nur Freigegebenes.** Öffentlich ist ausschließlich, was `status = 'freigegeben'` hat. Das gilt auch für Zählungen, Suchtreffer und Dokumententexte.
8. **Stadtneutral.** Stadtname, Texte, Quellen-Bezeichnungen und Bildnachweis für eigene Fotos kommen aus `konfiguration`.

---

## 2. Informationsarchitektur

### 2.1 Hierarchie

```
Stadt
 └─ Stadtteil                      /stadtteil/{slug}
     └─ Straße (Gruppierung)       (Abschnitt auf der Stadtteilseite)
         └─ Verlegeort             /ort/{id}-{slug}
             └─ Stolperstein       /stein/{id}-{slug}   ← zugleich die Seite der Person
```

**Person und Stein:** Fast jede Person hat genau einen Stein. Eigene Personenseiten würden nur doppeln.
Die Steinseite ist darum zugleich die Personenseite. Gibt es zu einer Person mehrere Steine (z. B. Wohnort und Arbeitsort),
nennt jede Steinseite die anderen Steine unter „Weitere Stolpersteine für …“. `/person/{id}` leitet auf den ersten Stein weiter.

### 2.2 Seiten und URLs

| Seite | URL | Inhalt |
|---|---|---|
| Startseite (Dashboard) | `/` | Kennzahlen mit Links, Suche, Karten-Teaser, Einstiege |
| Stadtteile | `/stadtteile` | Alle Stadtteile als Kacheln |
| Stadtteil | `/stadtteil/{slug}` | Verlegeorte nach Straßen, Karte, Wikipedia-Links |
| Personen | `/personen` | Namensregister A–Z |
| Verlegeorte | `/orte` | Alle Orte, nach Stadtteil oder Straße gruppiert |
| Stolpersteine | `/steine` | Tabellenansicht mit Filtern (Verlegejahr, Zustand, mit Foto) |
| Verlegeort | `/ort/{id}-{slug}` | **Zentrale Seite**, siehe Abschnitt 4 |
| Stolperstein | `/stein/{id}-{slug}` | **Detailseite**, siehe Abschnitt 5 |
| Karte | `/karte` | Vollbildkarte, Cluster, „In meiner Nähe“ |
| Suche | `/suche?q=…` | Einfache, erweiterte und Dokumentensuche, siehe Abschnitt 6 |
| Über das Projekt | `/ueber` | Was sind Stolpersteine, wer pflegt die Daten, Mitmachen |
| Quellen & Bildnachweise | `/quellen` | Alle Quellen und alle Bildurheber gesammelt |
| Impressum, Datenschutz | `/impressum`, `/datenschutz` | Pflichtseiten |

Slugs sind nur Beiwerk: Maßgeblich ist die ID. `/stein/412` und `/stein/412-falscher-name` leiten per 301 auf die kanonische URL um.
Namensänderungen brechen so keine Links (wichtig für QR-Codes, Wikipedia-Verweise, geteilte Links).

### 2.3 Navigation

- **Kopfzeile:** Logo/Name · Stadtteile · Personen · Karte · Suche (Lupe, auf Mobil immer sichtbar)
- **Brotkrumen** auf allen Detailseiten: `Start › Sudenburg › Halberstädter Straße 12 › Martin Benno Segall`
- **Fußzeile:** Über · Quellen & Bildnachweise · Fehler melden · Impressum · Datenschutz · Datenstand (Datum der letzten Änderung)

---

## 3. Startseite (Dashboard)

```
┌──────────────────────────────────────────────────────────────┐
│  Stolpersteine in Magdeburg                                  │
│  Erinnerung an Menschen, die im Nationalsozialismus          │
│  verfolgt, deportiert, ermordet wurden.                      │
│  ┌────────────────────────────────────────────┐ [Suchen]     │
│  │ Name, Straße oder Stichwort …              │              │
│  └────────────────────────────────────────────┘              │
├──────────────┬──────────────┬──────────────┬─────────────────┤
│     40       │     478      │     180      │      478        │
│  Stadtteile  │   Personen   │  Verlegeorte │  Stolpersteine  │
│      ›       │      ›       │      ›       │       ›         │
├──────────────┴──────────────┴──────────────┴─────────────────┤
│  [ Karte mit allen Verlegeorten – Klick öffnet /karte ]      │
├──────────────────────────────┬───────────────────────────────┤
│  Zuletzt verlegt             │  An diesem Tag                │
│  Foto · Name · Ort · Datum   │  „Heute vor 84 Jahren wurde   │
│  Foto · Name · Ort · Datum   │   … deportiert/ist gestorben“ │
├──────────────────────────────┴───────────────────────────────┤
│  Stadtteile (Kacheln mit Bild und Anzahl)                    │
├──────────────────────────────────────────────────────────────┤
│  Was ist ein Stolperstein? (Kurztext, Link /ueber)           │
└──────────────────────────────────────────────────────────────┘
```

**Kennzahlen:** Vier große Kacheln, jede verlinkt auf ihre Liste. Gezählt wird nur Freigegebenes:

| Kachel | Zählung | Ziel |
|---|---|---|
| Stadtteile | Stadtteile mit ≥ 1 freigegebenem Stein | `/stadtteile` |
| Personen | Personen mit ≥ 1 freigegebenem Stein | `/personen` |
| Verlegeorte | Orte mit ≥ 1 freigegebenem Stein | `/orte` |
| Stolpersteine | freigegebene Steine (Zustand `kein_stein` nicht mitzählen) | `/steine` |

Darunter klein: Zeitraum der Verlegungen (erste bis letzte) und Anzahl Biografien.

**Zuletzt verlegt:** die letzten 3–6 Verlegungen nach `verlegedatum`, je mit Steinfoto.

**An diesem Tag:** Geburts- oder Sterbetage (nur Genauigkeit `tag`), die auf das heutige Datum fallen. Zurückhaltend formuliert,
ohne Hervorhebungseffekte. Ist kein Treffer da, entfällt der Block.

**Stadtteilkacheln:** Name, Anzahl Steine, Bild (siehe 7.2).

---

## 4. Verlegeort-Seite (zentral)

Die Verlegeort-Seite bildet ab, was man vor Ort sieht: eine Gruppe von Steinen an einer Adresse.

```
Start › Altstadt › Breiter Weg 12

┌─────────────────────────────────────────────────────────────┐
│  [ Hauptbild des Verlegeorts: alle Steine ]                 │
│  Foto: Max Muster, CC BY-SA 4.0, via Wikimedia Commons      │
└─────────────────────────────────────────────────────────────┘
Breiter Weg 12 · 39104 Magdeburg-Altstadt
Historische Adresse: Breiter Weg 145 (bis 1945)
5 Stolpersteine · verlegt am 12.05.2012 und 03.10.2018

┌──── Lageplan (so liegen die Steine) ─────┐  ┌── Karte ───────┐
│  ↑ Hauswand                              │  │                │
│  ┌──────┐ ┌──────┐ ┌──────┐              │  │      ●         │
│  │ HIER │ │ HIER │ │ HIER │              │  │                │
│  │WOHNTE│ │WOHNTE│ │WOHNTE│              │  └────────────────┘
│  └──────┘ └──────┘ └──────┘              │  Route planen ↗
│  ┌──────┐ ┌──────┐                       │
│  │ …    │ │ …    │                       │
│  └──────┘ └──────┘                       │
│  ↓ Fahrbahn                              │
└──────────────────────────────────────────┘

Die Menschen
┌───────┬───────────────────────────────────────────────┐
│ Foto  │ Dr. Martin Benno Segall                       │
│       │ geb. 1872 · gest. 9.8.1939                    │
│       │ Kurzbiografie, erste zwei Zeilen …       ›    │
├───────┼───────────────────────────────────────────────┤
│ …     │ …                                             │
└───────┴───────────────────────────────────────────────┘

Zum Ort                (bemerkung_historisch, beschreibung)
Weitere Fotos          (Lage, Umgebung – Galerie mit Bildnachweisen)
In der Nähe            (3–5 nächste Verlegeorte mit Entfernung)
Weiter in dieser Straße  ‹ Breiter Weg 8 · Breiter Weg 20 ›
```

**Lageplan:** Aus `grid_n`, `grid_m`, `pos_x`, `pos_y` wird das Raster gezeichnet. Jede Zelle zeigt den Zuschnitt (das entzerrte Einzelbild
aus `verlegeort_foto_zuschnitte`), sonst eine Inschrift-Kachel (siehe 7.3). Klick oder Tippen führt zur Steinseite. Mit `lageplan_drehung`
wird angezeigt, wo die Hauswand liegt, damit man sich vor Ort zurechtfindet. Ohne Rasterdaten wird stattdessen eine einfache Reihe gezeigt.
Die Kacheln sind Links mit Alternativtext; der Lageplan ist also auch ohne Bilder bedienbar.

**Nicht freigegebene Steine am selben Ort:** Sie werden **ganz ausgeblendet** (Entscheidung 11.12.2026). Der Lageplan wird dabei verdichtet:
Zeilen und Spalten, in denen danach kein freigegebener Stein mehr liegt, entfallen; die relative Anordnung der übrigen Steine bleibt erhalten.
Ein Ort ohne freigegebenen Stein ist öffentlich nicht vorhanden (404).

**Ausrichtung:** `lageplan_drehung` ist die Peilung (Grad) der Oberkante des Rasters. Daraus werden ein Nordpfeil und ein Satz
wie „Oben im Plan ist Nordosten“ abgeleitet.

**Reihenfolge der Personen:** nach Rasterposition (Zeile, Spalte), sonst nach Geburtsdatum. Familien erscheinen so zusammen, wie sie verlegt wurden.

---

## 5. Stolperstein-Seite (Detail)

```
Start › Altstadt › Breiter Weg 12 › Martin Benno Segall

┌──────────────────────┐  Dr. Martin Benno Segall
│                      │  Landgerichtsrat
│  [ Foto des Steins ] │
│                      │  ┌─ Inschrift ──────────────────┐
└──────────────────────┘  │ LANDGERICHTSRAT              │
Foto: …, CC BY-SA 4.0     │ MARTIN BENNO SEGALL          │
                          │ JG. 1872                     │
                          │ ZWANGSPENSIONIERT 1936       │
                          │ FLUCHT IN DEN TOD            │
                          │ 9. AUG. 1939                 │
                          └──────────────────────────────┘

Fakten
  Geboren          1872
  Gestorben        9. August 1939
  Geburtsname      –
  Verlegeort       Breiter Weg 12, Altstadt  ›
  Lage am Ort      obere Reihe, 2. Stein von links
  Verlegt am       12. Mai 2012
  Zustand          (nur angezeigt, wenn nicht „verfügbar“)

Biografie
  Kurzbiografie (biografie_kurz) …
  Quelle: Landeshauptstadt Magdeburg

  ┌─────────────────────────────────────────────────────────┐
  │ Ausführliche Biografie                                  │
  │ „Martin Benno Segall“ · PDF, 230 KB                     │
  │ Quelle: Landeshauptstadt Magdeburg (magdeburg.de)   ↗   │
  └─────────────────────────────────────────────────────────┘

Weitere Dokumente        (dokument_personen, nur als Links mit Quelle)
Ebenfalls an diesem Ort  (Miniaturen der anderen Steine → Steinseiten)
Weiterführend            Wikipedia ↗ · Wikidata ↗ · Wikimedia Commons ↗ · OpenStreetMap ↗
Etwas falsch oder fehlt? Hinweis senden ›
```

**Datumsangaben** folgen der Genauigkeit (`tag` → „9. August 1939“, `monat` → „August 1939“, `jahr` → „1939“).

**Zustand:** `beschaedigt`, `unleserlich`, `stein_fehlend` erzeugen einen sachlichen Hinweis („Der Stein ist derzeit nicht vorhanden.“).
`kein_stein` bedeutet: Person ist dokumentiert, ein Stein liegt (noch) nicht – die Seite heißt dann „Gedenkeintrag“ statt „Stolperstein“.
Gedenkeinträge hängen an einem echten Verlegeort: an der Gedenktafel o. Ä. oder, wenn es in der Stadt keinen Ort gibt, am Ort eines
Angehörigen (z. B. Margarethe Goldschmidt bei Herbert Goldschmidt). Der öffentliche `hinweis` („Kein Stein in Magdeburg …“) erscheint
auf der Detailseite (Wikilinks werden zu Links) und ersetzt im Wikipedia-Export die Ortsangabe. Bei Einträgen mit Stein
steht ein Hinweis im Wikipedia-Export hinter der Ortsangabe (z. B. „Ein Stolperstein … liegt auch in Berlin“).
Wikitext in Beschreibungen und Hinweisen (`[[Lemma|Text]]`, `<br />`) wird auf der Website als Link bzw. Umbruch dargestellt. Gedenkeinträge zählen nie als Steine
(Statistik, Karte, Wikipedia „verlegte Steine“) und gehen nicht in den OSM-Export.

**Inschrift** wird immer als Text gezeigt, auch wenn ein Foto vorhanden ist: für Screenreader, für die Suche und weil Fotos oft schwer lesbar sind.

**Teilen und Drucken:** Druckansicht ohne Navigation, mit URL und QR-Code. Open-Graph-Bild = Steinfoto.

---

## 6. Suche

### 6.1 Aufbau

```
┌──────────────────────────────────────────────────┐ [Suchen]
│ Segall                                           │
└──────────────────────────────────────────────────┘
☑ Auch in Biografie-Dokumenten suchen

▸ Erweiterte Suche
  ┌───────────────────────────────────────────────────────────┐
  │ Nachname [        ]   Vorname [        ]  Geburtsname [  ]│
  │ Geboren   von [____] bis [____]   Gestorben von [__] bis []│
  │ Stadtteil [ alle ▾ ]  Straße [ Autovervollständigung ]    │
  │ Verlegt   von [____] bis [____]                           │
  │ Inschrift enthält [            ]  (z. B. „Theresienstadt“) │
  │ ☐ nur mit Foto   ☐ nur mit ausführlicher Biografie        │
  └───────────────────────────────────────────────────────────┘

23 Treffer
  Personen (5)        Name · Lebensdaten · Ort                    ›
  Verlegeorte (2)     Adresse · Anzahl Steine                     ›
  In Dokumenten (16)  Name · „… wurde 1942 nach ‹Theresienstadt›
                      deportiert …“ · Quelle: magdeburg.de        ›
```

### 6.2 Verhalten

- **Einfache Suche** (wie heute): ein Feld, durchsucht alle Datenfelder über `suchindex` (`personen_anteil`, `lage_anteil`).
- **Erweiterte Suche** (aufklappbar, Zustand in der URL): einzelne Felder, alle mit UND verknüpft, kombinierbar mit dem Suchbegriff.
  Ist ein Feld der erweiterten Suche gefüllt, bleibt der Bereich beim Laden der Seite geöffnet.
- **Dokumentensuche** (Haken, standardmäßig an): durchsucht zusätzlich den extrahierten Text der Biografie-PDFs.
  Treffer zeigen einen kurzen Textausschnitt (≤ 200 Zeichen) mit hervorgehobenem Suchwort, den Namen der Person und die Quelle.
  Der Treffer führt zur **Steinseite**, dort steht der Link zum Original. Kein Treffer führt direkt ins PDF.
- **Ergebnisse gruppiert:** Personen/Steine · Verlegeorte · Dokumententreffer. Sortierung nach Relevanz, alternativ Name.
- **Teilbare URLs:** `/suche?q=segall&stadtteil=altstadt&geboren_von=1870&dok=1`
- **Live-Vorschläge** beim Tippen (ab 3 Zeichen): Namen, Straßen, Stadtteile. Enter führt zur vollen Ergebnisseite.
- **Nachsicht bei Schreibweisen:** Umlaute und ß gleichwertig (ü = ue, ß = ss), Präfixsuche (`Seg*`) automatisch.
- **Keine Treffer:** Vorschläge (ähnliche Namen per `SOUNDEX`/Levenshtein auf Nachnamen), Hinweis auf die erweiterte Suche.

### 6.3 Volltext in Dokumenten – technisch

| Schritt | Umsetzung |
|---|---|
| Textextraktion | Aus `storage/spiegel/…` mit `smalot/pdfparser` (reines PHP, läuft auf Shared Hosting); bei Bedarf lokal `pdftotext` und Ergebnis übertragen |
| Speicherung | Neue Tabelle `dokument_texte` (`dokument_id` PK/FK, `text` LONGTEXT, `seiten`, `methode`, `extrahiert_am`, `hash` der Quelldatei), FULLTEXT auf `text` |
| Auslöser | nach Spiegelung bzw. Neu-Spiegelung; Stapellauf in der Verwaltung für den Bestand |
| Leere PDFs (Scans) | als „kein Text“ markieren, in der Verwaltung anzeigen; OCR ist optional für später |
| Öffentlichkeit | Nur Dokumente, die einer Person mit freigegebenem Stein zugeordnet sind |
| Ausschnitte | Werden in PHP aus dem Text um die Fundstelle geschnitten. Der Volltext selbst wird nie ausgeliefert |

Hinweis zu MariaDB FULLTEXT: Wörter unter 3 Zeichen (`innodb_ft_min_token_size`) und Stoppwörter werden nicht gefunden; auf Shared Hosting
ist das nicht änderbar. Für kurze Namen (z. B. „Ott“) ergänzt eine `LIKE`-Suche auf den Namensfeldern.

Rechtlich: Der Text dient der Auffindbarkeit. Gezeigt werden nur kurze Ausschnitte mit Quellenangabe und Link zum Original.

---

## 7. Bilder

### 7.1 Bildquellen je Seitentyp (Rangfolge)

| Seite | 1. Wahl | 2. Wahl | 3. Wahl |
|---|---|---|---|
| Stein | Zuschnitt aus Verlegeort-Foto | eigenes Steinfoto (`foto_pfad`/Commons) | Inschrift-Kachel |
| Verlegeort | Hauptbild (`hauptbild = 1`) | erstes Foto vom Typ `steine` | Collage der Steinfotos, sonst Kartenausschnitt |
| Stadtteil | Bild aus Wikidata (P18) des Stadtteils | Hauptbild eines Verlegeorts im Stadtteil | Stadtteil-Umriss/Karte |
| Startseite | Ausgewähltes Verlegeort-Foto (konfigurierbar) | – | – |

### 7.2 Bildnachweis – Pflicht und Regel

Jedes Bild bekommt einen Nachweis direkt am Bild (Bildunterschrift, bei Kacheln per Info-Symbol mit Ausklapptext).
Für Creative-Commons-Bilder nach dem Schema **Titel · Urheber · Quelle · Lizenz** (TASL):

> Foto: *Max Muster*, [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/), via [Wikimedia Commons](https://commons.wikimedia.org/wiki/File:…)

| Fall | Nachweis |
|---|---|
| Commons-Bild | Urheber, Lizenz mit Link, Link zur Dateiseite |
| Eigenes Foto (`foto_eigenes = 1`) | Kurzer Projekt-Nachweis aus `konfiguration` („Foto: Stolpersteine Magdeburg“), bei Commons-Upload zusätzlich Lizenz |
| Zuschnitt | erbt den Nachweis des Ursprungsfotos, Zusatz „Ausschnitt“ (bei CC BY-SA ist der Zuschnitt eine Bearbeitung und muss als solche erkennbar sein) |
| Wikidata-Bild (Stadtteil) | wie Commons-Bild |
| **Lizenzdaten fehlen** | **Bild wird nicht gezeigt**, stattdessen die Ersatzdarstellung. Die Verwaltung listet diese Fälle auf |

Die Seite `/quellen` führt alle Urheber, alle Lizenzen und alle Dokumentquellen auf.

**Voraussetzung (vor dem Start):** Autor, Lizenzname und Lizenz-URL für alle 788 Commons-Steinfotos und die Verlegeort-Fotos per
Commons-API (`imageinfo` → `extmetadata`: `Artist`, `LicenseShortName`, `LicenseUrl`, `Attribution`) nachladen. Das ist ein Stapellauf
in der Verwaltung, der den vorhandenen `CommonsService` nutzt und gedrosselt läuft. `Artist` enthält HTML: in Klartext plus Link umwandeln.

### 7.3 Inschrift-Kachel

Ohne Foto zeigt die Seite ein gezeichnetes Quadrat in Messing-Optik (CSS, kein Bild) mit der Inschrift in Versalien.
Das wirkt würdiger als ein Platzhalter-Symbol und kommt ohne Bildrechte aus.

### 7.4 Technik

- **Lokaler Bild-Cache:** Commons-Vorschaubilder (z. B. 320, 800, 1600 px) werden serverseitig abgerufen und unter `uploads/cache/` gespeichert.
  Das macht die Seite schneller, und es fließen keine Besucher-IP-Adressen zu Wikimedia. Die Lizenz erlaubt das, der Nachweis bleibt am Bild.
- **Öffentliche Bildroute:** `GET /public/bilder/{typ}/{id}/{groesse}` liefert eigene Fotos, Zuschnitte und gecachte Commons-Bilder aus,
  nur wenn das Bild zu einem freigegebenen Datensatz gehört. Das behebt auch die fehlende `/api/uploads/`-Route.
- `srcset`/`sizes`, `loading="lazy"`, WebP mit JPEG-Fallback, feste Seitenverhältnisse gegen Springen beim Laden.
- **Alternativtext** wird erzeugt: „Stolperstein für Martin Benno Segall, Breiter Weg 12“ bzw. „Verlegeort Breiter Weg 12 mit fünf Stolpersteinen“.

---

## 8. Dokumente und Biografien

Regel: **Gespiegelte Dateien werden nie öffentlich präsentiert.** `spiegel_pfad` liegt außerhalb des Webroots und bleibt dort.
Öffentlich ist nur der Link auf `quelle_url`.

**Darstellung eines Dokument-Links:**

```
Ausführliche Biografie
„{titel}“ · PDF, 230 KB
Quelle: {Anzeigename der Quelle} ({Domain})   ↗
```

- Link mit `target="_blank" rel="noopener"`, Hinweis „öffnet externe Seite“ für Screenreader.
- **Anzeigename der Quelle:** Heute enthält `dokumente.quelle` nur die Domain. Neue Tabelle `quellen`
  (`domain`, `anzeigename`, `url`, `nutzungshinweis`), z. B. `magdeburg.de` → „Landeshauptstadt Magdeburg“. Fällt auf die Domain zurück.
- **Link defekt** (`url_status` ≠ 200 bei der letzten Prüfung): Link bleibt, Zusatz „Das Dokument ist derzeit beim Anbieter nicht erreichbar“
  und ein Link auf die Archivfassung (`https://web.archive.org/web/*/{quelle_url}`). Die Verwaltung bekommt eine Liste dieser Fälle.
- **Kurzbiografie:** `personen.biografie_kurz` braucht eine eigene Quellenangabe. Neues Feld `personen.biografie_quelle`
  (Freitext, z. B. „nach: Landeshauptstadt Magdeburg, Biografie Segall“). Ohne Eintrag: „Redaktion Stolpersteine Magdeburg“.

---

## 9. Gestaltung

| Element | Festlegung |
|---|---|
| Farben | Pflastergrau/Anthrazit (`#2b2b2b`) für Text, warmes Off-White (`#f7f5f0`) als Grund, Messing (`#a8834a`) nur als Akzent (Linien, Links, Kacheln). Dunkelmodus nach Systemeinstellung |
| Schrift | Serifenschrift für Namen und Fließtext (z. B. Source Serif, selbst gehostet), serifenlose Versalien für Inschriften und Kennzahlen |
| Icons | Einfache SVG-Linien-Icons statt Emojis |
| Bilder | Volle Breite oben auf Ortsseiten, ruhige Rahmen, keine Filter, keine Sepia-Effekte |
| Bewegung | Keine Animationen außer dezentem Einblenden; `prefers-reduced-motion` respektieren |
| Barrierefreiheit | Kontrast ≥ 4,5:1, Tastaturbedienung, Fokusrahmen, Sprunglink „Zum Inhalt“, Lageplan und Karte mit gleichwertiger Listenalternative |
| Druck | Eigenes Druck-Stylesheet für Stein- und Ortsseiten |

---

## 10. Technische Architektur

### 10.1 Rendering

**Empfehlung: serverseitig gerendertes HTML in PHP, Alpine.js nur für interaktive Teile.**

Begründung: Gedenkseiten müssen über Suchmaschinen auffindbar sein. Angehörige und Forschende suchen nach Namen.
Eine Hash-SPA wird schlecht indexiert, lädt langsamer und funktioniert ohne JavaScript nicht. PHP-Templates passen zum vorhandenen Stack
(keine Build-Kette, Shared Hosting) und nutzen dieselben Repositories wie die API.

- `website/index.php` als Einstieg, `.htaccess` leitet alle Pfade dorthin.
- Templates als einfache PHP-Dateien (`website/templates/…`), konsequentes `htmlspecialchars`.
- Alpine.js für: Live-Vorschläge der Suche, Ausklappen der erweiterten Suche, Lageplan-Interaktion, Bildvergrößerung.
- Leaflet nur auf Karten-, Orts- und Stadtteilseiten.
- Alle Bibliotheken und Schriften **selbst gehostet** (kein unpkg, kein Google Fonts).
- Seiten-Cache als Datei (`storage/cache/seiten`). Der Schlüssel enthält Datenstand, Konfigurationsstand und Codestand, ein Leeren ist darum nie nötig. Suche und Formulare werden nicht gecacht.

Alternative: SPA behalten und auf History-Routing umstellen. Das braucht trotzdem serverseitige Meta-Daten für Vorschauen und Suchmaschinen
und spart darum kaum Aufwand.

### 10.2 Datenrouten der Website und öffentliche API

Die Website rendert alle Seiten selbst und liest direkt über `OeffentlichRepository`. Für die wenigen JavaScript-Teile liefert sie
eigene Datenrouten unter derselben Domain (kein CORS, gemeinsamer Cache):

| Route | Zweck |
|---|---|
| `GET /daten/karte.json` | kompakte Liste der Verlegeorte (id, lat, lon, Adresse, Anzahl) für Leaflet |
| `GET /daten/vorschlaege?q=` | Live-Vorschläge ab 3 Zeichen, max. 60 Anfragen/Minute je IP |
| `POST /daten/naehe` | nächstgelegene Verlegeorte, max. 30 Anfragen/Minute je IP; Standort im Body, nicht in der URL |
| `GET /bild/{typ}/{id}/{groesse}` | Bildauslieferung (siehe 7.4) |
| `GET /qr/ort/{id}.svg` | QR-Code für die Druckansicht |
| `GET /sitemap.xml`, `/robots.txt` | Auffindbarkeit |

Die JSON-API unter `/api/public/*` bleibt für Dritte unverändert erhalten; `statistiken` ist um `verlegeorte`, `biografien`,
`erste_verlegung` und `letzte_verlegung` erweitert.

### 10.3 Auffindbarkeit

- `<title>` und `meta description` je Seite („Martin Benno Segall – Stolperstein in Magdeburg, Breiter Weg 12“)
- Open Graph / Twitter Cards mit Steinfoto
- schema.org: `Person` (birthDate, deathDate), `Place`, `Landmark`
- `sitemap.xml` (automatisch, nur Freigegebenes), `robots.txt`, `canonical`
- Verweise von Wikipedia-Listen und Wikidata auf die Steinseiten (Wikidata-Eigenschaft für externe ID prüfen)

### 10.4 Vor Ort

- **QR-Code je Verlegeort** (`/ort/87`, kurze URL) für Infotafeln und Rundgangsflyer, in der Verwaltung als PNG/SVG herunterladbar
- **„In meiner Nähe“** auf Mobilgeräten: Standort einmalig abfragen, nächste Orte mit Entfernung, nichts wird gespeichert
- Link „Route planen“ an OpenStreetMap (bzw. Gerät)

### 10.5 Datenschutz

- Keine Cookies, kein Tracking. Optional serverseitige, anonyme Zugriffszahlen.
- Kartenkacheln: eigener Kachel-Proxy oder Hinweis in der Datenschutzerklärung (OSM-Server erhalten IP-Adressen).
- Fehlermeldeformular ohne Pflichtangabe von E-Mail; mit Honeypot und signierter Zeitmarke statt Captcha, höchstens 5 Hinweise pro Stunde je IP (nur als Hash gespeichert). Eingänge erscheinen in der Verwaltung (Seite *Website*), eine Mail-Benachrichtigung gibt es nicht.

---

## 11. Entscheidungen

Am 11.12.2026 entschieden:

| # | Frage | Entscheidung |
|---|---|---|
| 1 | Serverseitiges Rendering oder SPA beibehalten? | Serverseitig in PHP (10.1) |
| 2 | Nicht freigegebene Steine am Ort im Lageplan zeigen? | Nein, ganz ausblenden und Raster verdichten (4) |
| 3 | Eigene Fotos: Projekt-Nachweis zeigen? | Ja, kurz und einheitlich aus `konfiguration` |
| 4 | Commons-Fotos ohne Lizenzdaten? | Erst nachladen; ohne Lizenzdaten wird kein Bild gezeigt |
| 5 | Quelle der Kurzbiografien | Feld `biografie_quelle`, sonst `biografie_quelle_standard` |
| 6 | „An diesem Tag“ auf der Startseite? | Ja, zurückhaltend formuliert, nur bei tagesgenauen Daten |
| 7 | Fehlermeldung per Formular oder `mailto:`? | Formular, Eingänge in der Verwaltung, ohne Mail |
| 8 | Englische Fassung? | Später, nicht Teil dieses Umbaus |

---

## 12. Umsetzung in Phasen

**Phase 0 – Daten (Voraussetzung, in der Verwaltung)**
1. Commons-Lizenzdaten für alle Fotos nachladen (7.2)
2. Tabelle `quellen`, Feld `personen.biografie_quelle`, Slugs für Stadtteile
3. PDF-Textextraktion in `dokument_texte`, Stapellauf über den Bestand (6.3)
4. Prüflisten in der Verwaltung: Bilder ohne Lizenz, defekte Dokument-Links, Steine ohne Rasterposition

**Phase 1 – Grundgerüst**
5. PHP-Rendering, Layout, Navigation, Brotkrumen, Fußzeile, Pflichtseiten
6. Bildroute und Bild-Cache, Bildnachweis-Baustein, Inschrift-Kachel
7. Stein-Seite, Verlegeort-Seite mit Lageplan

**Phase 2 – Einstieg und Listen**
8. Startseite mit Kennzahlen, Stadtteile, Personenregister, Ortsliste, Steinliste

**Phase 3 – Suche**
9. Einfache und erweiterte Suche, Dokumentensuche mit Ausschnitten, Live-Vorschläge

**Phase 4 – Karte und vor Ort**
10. Kartenseite, „In meiner Nähe“, QR-Codes, Druckansichten

**Phase 5 – Feinschliff**
11. SEO (Sitemap, strukturierte Daten), Seiten-Cache, Barrierefreiheitsprüfung, `/quellen`, Fehlermeldeformular, „An diesem Tag“

---

## 13. Stand der Umsetzung

Alle Phasen 0–5 sind im Branch `feature/website-neu` umgesetzt.

- **Code:** `backend/src/Website/` (Front-Controller, Seiten, Bilder, Suche, Cache), `backend/src/Repository/OeffentlichRepository.php`
  (alle öffentlichen Abfragen), `website/index.php`, `website/templates/`, `website/assets/`.
- **Entwicklung:** `./dev.sh` startet die Website mit `website/router.php` auf `localhost:8002`.
- **Prüfung:** `scripts/check-website.sh [Basis-URL]` ruft alle Seitentypen auf und prüft Status, Slug-Umleitungen,
  404 für nicht Freigegebenes und dass keine Antwort auf gespiegelte PDFs verweist.
- **Produktion:** Migrationen 010–012 einspielen, `vendor/` mitdeployen, optional `website_url` in `config.php` setzen
  (sonst wird die Basis-URL aus der Anfrage abgeleitet). Fehlt `pdftotext` auf dem Server, extrahiert `smalot/pdfparser`;
  alternativ `dokument_texte` aus der lokalen Datenbank übertragen.
