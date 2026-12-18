# Wikidata-Abgleich Stolpersteine Magdeburg

Arbeitsgrundlage für den Abgleich zwischen der Verwaltungs-DB und Wikidata.
Stand der Prüfung: 15.12.2026 (Produktiv-DB, 1015 gespeicherte QIDs, 718 Stein- und 155 Personenobjekte).

## 1. Was in der DB mit Wikidata verknüpft ist

| Tabelle.Spalte | Wikidata-Objekt | Bemerkung |
|---|---|---|
| `stolpersteine.wikidata_id_stein` | Stein-Objekt (`P31` = Q26703203 Stolperstein) | eines je Stein, nie geteilt |
| `personen.wikidata_id_person` | Person (`P31` = Q5 Mensch) | Ausnahme: Einrichtungen bewusst als Objekt (P239 Pfeiffersche Stiftungen, P270 Circus Blumenfeld) |
| `strassen.wikidata_id` | Straße | am 15.12.2026 vollständig geprüft und korrigiert |
| `stadtteile.wikidata_id` | Stadtteil (z. B. Q445520 Magdeburg-Altstadt) | |
| `staedte.wikidata_id` | Q1733 Magdeburg | |
| `stadtteile.wikipedia_stolpersteine` | Lemma der Liste, deren Objekt z. B. Q88065897 ist | Zuordnung Lemma → QID über die Sitelinks |

Die QIDs der Listen (für `P361`):

| Liste | QID | Liste | QID |
|---|---|---|---|
| Alte Neustadt | Q88065913 | Neue Neustadt | Q88066037 |
| Altstadt | Q88065897 | Nordwest | Q88066053 |
| Brückfeld | Q88065946 | Ottersleben | Q88066073 |
| Buckau | Q88065963 | Reform | Q104559484 |
| Cracau | Q88065977 | Rothensee | Q88066086 |
| Fermersleben | Q88065998 | Stadtfeld Ost | Q88066102 |
| Herrenkrug | Q142554986 | Stadtfeld West | Q112484451 |
| Leipziger Straße | Q88066020 | Sudenburg | Q88066123 |
| | | Werder | Q88066141 |

Westerhüsen hat noch keine Liste und damit kein Listenobjekt.

## 2. Stein-Objekte: Aufbau und relevante Eigenschaften

So sind die Magdeburger Stein-Objekte heute aufgebaut. Die meisten wurden 2022 aus der App per QuickStatements angelegt
(QIDs Q1126…, Q1205…), ältere stammen von 2017 (MB-one, Q43…) und 2021 (Q104…).

| Eigenschaft | Inhalt | DB-Quelle | Abdeckung (von 718) |
|---|---|---|---|
| Label de / en | „Stolperstein für <Name>“ / „Stolperstein dedicated to <Name>“ | Person | alle |
| Beschreibung de | „Stolperstein in Magdeburg“ oder „… , Sachsen-Anhalt“ | – | alle |
| `P31` ist ein(e) | Q26703203 Stolperstein | – | 718 |
| `P547` erinnert an | Personenobjekt | `personen.wikidata_id_person` | **nur 120** |
| `P1684` Inschrift | einsprachiger Text `de`, Zeilen mit Leerzeichen verbunden | `stolpersteine.inschrift` (`\n` → Leerzeichen) | 711, davon 45 abweichend |
| `P1476` Titel | wie Label | – | 709 |
| `P625` Koordinaten | Breite/Länge | `COALESCE(s.lat_override, v.lat)` / `lon` | 718, **~500 falsch** (siehe 4.1) |
| `P18` Bild | Commons-Datei | `stolpersteine.wikimedia_commons` (Unterstrich = Leerzeichen) | 716, 69 anders als DB |
| `P11693` OSM-Knoten | Node-ID als Zeichenkette | `stolpersteine.osm_id` | 681 |
| `P131` Verwaltungseinheit | Stadtteil-QID | `stadtteile.wikidata_id` über die Adress-Lokation | 644 Stadtteil, 75 nur Q1733 Magdeburg |
| `P361` ist Teil von | Q314003 Stolpersteine-Projekt **und** das Listenobjekt des Stadtteils | Tabelle oben | Projekt 716, Liste 643 |
| `P6375` Adresse | „Straße Nr“, Qualifikator `P281` PLZ | Straße + `hausnummer_aktuell` + PLZ | 717 |
| `P281` Postleitzahl | | `plz` | 716 |
| `P669` Straße | Straßen-QID, Qualifikator `P670` Hausnummer | `strassen.wikidata_id` | nur 60 (alle stimmen) |
| `P276` Ort | meist Q1733, teils Stadtteil | – | 716, uneinheitlich |
| `P793` Schlüsselereignis | Q3010369 Einweihungsfeier, Qualifikator `P585` = **Verlegedatum** | `stolpersteine.verlegedatum` | 713 |
| `P170` Urheber | Q195796 Gunter Demnig | – | 716 |
| `P186` Material | Q39782 Messing (+ Q22657 Beton) | – | 716 |
| `P17` Staat | Q183 | – | 718 |
| `P973` beschrieben in URL | Biografie-PDF magdeburg.de, Gedenkbuch | Dokumente | 27 |
| `P373` Commons-Kategorie | | – | 30 |

Hinweise:
- Das Verlegedatum steht **nicht** in `P580`/`P571` (nur 8 Objekte), sondern als `P585` am `P793`-Statement.
- Bei `P131` und `P361` gibt es keine widersprüchlichen Zuordnungen, nur fehlende (75 Objekte nur mit „Magdeburg“,
  z. B. Brückfeld). Nach einem Stadtteilwechsel in der DB (z. B. Gustav-Adolf-Straße) müssen `P131` und `P361`
  auf Wikidata mitgezogen werden.
- Inschrift-Vergleich: Zeilenumbrüche, doppelte Leerzeichen und typografische Zeichen (´ ' „ “) vor dem Vergleich
  normalisieren. „???“ steht so auf den Steinen.

## 3. Personen-Objekte: Aufbau und Zuordnungsregeln

Die meisten Personenobjekte stammen aus Importen der Gedenkstätten-Datenbanken, nicht aus unseren Daten.
Häufigste Eigenschaften (von 155):

| Eigenschaft | Abdeckung | Nutzen beim Abgleich |
|---|---|---|
| `P569` Geburtsdatum / `P570` Sterbedatum | 152 / 150 | Hauptmerkmal; Sterbedatum oft nur Jahrzehnt (Genauigkeit 8) |
| `P734` Familienname / `P735` Vorname | 144 / 142 | Schreibweisen weichen oft ab (Rywka/Ryfka, Siegmund/Sigmund) |
| `P2632` Haftort, `P793` Ereignis (Transporte, z. B. Q76357416 Magdeburg → Theresienstadt 25.11.1942) | 138 / 128 | sehr gutes Merkmal: passt zu „deportiert … Theresienstadt“ auf dem Stein |
| `P9300` Gedenkstätte-Theresienstadt-Kennung | 125 | z. B. `te-lippmann-pauline` = https://www.pamatnik-terezin.cz/vezen/te-lippmann-pauline |
| `P7571` Gedenkbuch Bundesarchiv ID | 123 | entspricht Links `bundesarchiv.de/gedenkbuch/de<ID>` in den Dokumenten |
| `P9109` Holocaust.cz-Personenkennung | 120 | |
| `P19` / `P20` Geburts- / Sterbeort | 73 / 123 | Geburtsort aus Biografie ist ein starkes Merkmal |
| `P551` Wohnsitz | 105 | |
| Sitelink `dewiki` | 21 | = `personen.wikipedia_name` |

**Regeln für eine sichere Zuordnung** (alle aus Fällen dieser Prüfung abgeleitet):
1. Name allein reicht nie. Gleichnamige gibt es oft (z. B. „Hermann Rosenthal“ in Wikipedia: 1837–1896, eine andere Person).
2. Mindestens zwei unabhängige Merkmale müssen passen: vollständiges Geburtsdatum + Geburtsort, Beruf oder Deportationsweg.
   Bei den 3 Ergänzungen vom 15.12.2026 waren das jeweils Geburtsort, -datum und Beruf/Todesort aus der lokalen Biografie.
3. Ein abweichendes Geburtsjahr heißt nicht automatisch „falsches Objekt“: Pauline Lippmann hat auf Stein und in der DB
   1872, in Terezín und auf Wikidata 1883. Tag und Monat, Gedenkstätten-ID und die Transporte passen aber → richtiges
   Objekt, das Jahr ist klärungsbedürftig. Die Inschrift bleibt so, wie sie auf dem Stein steht.
4. Gegenprobe über den Stein: verweist das Stein-Objekt per `P547` schon auf eine Person, muss es dieselbe sein.
5. Lokale Dokumente (Biografie-PDFs der Stadt, `dokumente`) zuerst lesen; Gedenkbuch- und Terezín-Kennungen darin
   lassen sich direkt mit `P7571`/`P9300` vergleichen.
6. Kein `wikipedia_name` ohne existierenden de-Artikel (Fall Esther Orner: Rotlink im Export).

## 4. Bekannte Befunde (Stand 15.12.2026)

### 4.1 Koordinaten (`P625`) verschoben – offen

Abstand Wikidata ↔ DB je Stein:

| Abstand | Steine |
|---|---|
| bis 5 m | 207 |
| 5–100 m | 12 |
| 100–500 m | 84 |
| über 500 m | 415 |

Rund 500 Objekte tragen die Koordinaten eines anderen Steins, um etwa 8 QIDs verschoben (Importfehler von 2022).
Die DB ist richtig (vor Ort am Alten Markt nachgeprüft). Die Personenzuordnung (`P547`) ist davon nicht betroffen.
→ Korrektur per QuickStatements aus DB-Koordinaten (siehe 6.2).

### 4.2 Fehlende Stein-Objekte – offen

220 Steine in der DB haben kein Wikidata-Objekt (auch keins ohne Verknüpfung: alle 718 Magdeburger Objekte sind
verknüpft). Nur Steine mit Status `freigegeben` anlegen. Anlage siehe 6.3.

### 4.3 Fehlende `P547` – offen

598 Stein-Objekte haben kein „erinnert an“. Für jede Person mit `wikidata_id_person` lässt sich `P547` am Stein
direkt aus der DB erzeugen (z. B. Pauline Lippmann: Q120598627 `P547` Q106470624).

### 4.4 Buchhalter, Breiter Weg 111 – zwei Steine in einem Objekt – erledigt 15.12.2026 (Q112656313 wiederhergestellt, Werte getrennt, Koordinaten korrigiert, DB S314 umgestellt)

- Q112656312 enthält beide Steine: zwei Bilder, zwei Inschriften, zwei Titel, zwei Koordinaten.
- Ursache: Im QuickStatements-Lauf vom 20.06.2022 wurde Q112656313 versehentlich in Q112656312 zusammengeführt.
- Die Objekte sind fortlaufend nummeriert (S309 → Q112656308 … S315 → Q112656314). Danach gehört:
  - **Q112656312** zu **S313** Rifka Laya Buchhalter, geb. Schönschneider, Jg. 1911 (OSM 9676801538)
  - **Q112656313** zu **S314** Ryfka Buchhalter, geb. Stromwasser, Jg. 1885 (OSM 9676801539)
- Korrektur siehe 6.4, danach S314 in der DB auf Q112656313 setzen.

### 4.5 Otto Schlein – erledigt

- Q112663313 (2022) wurde am 08.12.2024 von Cookroach in Q43675109 (2017) zusammengeführt und ist jetzt ein Redirect.
- DB S836 am 15.12.2026 auf **Q43675109** umgestellt. Das war der einzige Redirect unter allen 1015 QIDs.
- Fehler auf Wikidata: Die Inschrift `P1684` sagt „Jg. 1885“, auf dem Stein steht „Jg. 1895“
  (Person Q2039401 hat geboren 19.06.1895). Die Koordinate stimmt.

### 4.6 Sonstiges

- Veraltete Labels: Hanselova steht als „Alice Haas“, Wincelberg als „Cäcilie Überleb. Kreisel“.
- 52 Personenobjekte weichen nur in Schreibweise oder Datum ab (meist Wikidata-Importe, nicht anfassen ohne Quelle).
- Pauline Lippmann (P661): Geburtsjahr 1872 (Stein/DB) oder 1883 (Terezín) bei der AG klären.

## 5. Daten lesen

### Wikidata

- `wbgetentities`: bis 50 IDs je Abfrage, `props=labels|descriptions|claims|sitelinks`, eigener User-Agent.
  Redirects erkennt man am Feld `redirects: {from, to}`, gelöschte Objekte an `missing`.
- SPARQL (https://query.wikidata.org/sparql): bei großen Abfragen Zeitüberschreitung → in Blöcken mit `VALUES` fragen.
  Alle Magdeburger Steine:

  ```sparql
  SELECT ?stein ?person ?coord ?inschrift WHERE {
    ?stein wdt:P31 wd:Q26703203; wdt:P131/wdt:P131* wd:Q1733.
    OPTIONAL { ?stein wdt:P547 ?person }
    OPTIONAL { ?stein wdt:P625 ?coord }
    OPTIONAL { ?stein wdt:P1684 ?inschrift }
  }
  ```
- Bei HTTP 429 warten und wiederholen; zwischen Blöcken eine Sekunde Pause.
- Versionsgeschichte eines Objekts (zeigt Merges und Redirects):
  `https://www.wikidata.org/w/api.php?action=query&prop=revisions&titles=Q…&rvprop=ids|timestamp|user|comment&rvlimit=500&format=json`

### Produktiv-DB

`bash scripts/prod-sql.sh read "…"` (nur lesend). Steine mit allem, was für den Abgleich nötig ist:

```sql
SELECT s.id, s.status, s.wikidata_id_stein, p.id AS person_id, p.vorname, p.nachname,
       p.geburtsdatum, p.wikidata_id_person, s.inschrift, s.verlegedatum,
       COALESCE(s.lat_override, v.lat) AS lat, COALESCE(s.lon_override, v.lon) AS lon,
       s.wikimedia_commons, s.osm_id, st.name AS strasse, st.wikidata_id AS strasse_qid,
       v.hausnummer_aktuell, t.name AS stadtteil, t.wikidata_id AS stadtteil_qid, t.wikipedia_stolpersteine
FROM stolpersteine s
JOIN personen p ON p.id = s.person_id
JOIN verlegeorte v ON v.id = s.verlegeort_id
JOIN adress_lokationen a ON a.id = v.adress_lokation_id
JOIN strassen st ON st.id = a.strasse_id
LEFT JOIN stadtteile t ON t.id = a.stadtteil_id
```

## 6. Daten aktualisieren

### 6.1 Richtung Wikidata → DB

Über `scripts/prod-sql.sh plan` mit einer Änderungsdatei, `apply` nur nach Freigabe. Beispiel:

```json
{ "beschreibung": "Wikidata: Redirect Schlein, Buchhalter getrennt",
  "aenderungen": [
    { "tabelle": "stolpersteine", "id": 836, "setzen": { "wikidata_id_stein": "Q43675109" } },
    { "tabelle": "stolpersteine", "id": 314, "setzen": { "wikidata_id_stein": "Q112656313" } } ] }
```

Manuell geht es auch in der Verwaltung (Stein- bzw. Personenmaske, Feld Wikidata-ID).
Nur übernehmen, was belegt ist; Wikidata-Daten aus Massenimporten sind keine bessere Quelle als die AG.

### 6.2 Richtung DB → Wikidata mit QuickStatements

Werkzeug: https://quickstatements.toolforge.org (mit dem eigenen Wikimedia-Konto angemeldet). Erst einen kleinen Testlauf (5–10 Zeilen),
Ergebnis prüfen, dann den Rest. Bei größeren Läufen „Run in background“ und eine aussagekräftige Zusammenfassung angeben.

Syntax (V1, Felder durch Tabulator oder `|` getrennt):

```text
Q120598627|P547|Q106470624                                  erinnert an
Q120598627|P1684|de:"Hier wohnte Pauline Lippmann Jg. 1872 …"   Inschrift
Q120598627|P11693|"9676801538"                              OSM-Knoten
Q120598627|P18|"Datei Name.jpg"                             Bild (ohne „File:“, Leerzeichen statt _)
Q120598627|P361|Q88065913                                   Liste Alte Neustadt
Q120598627|P131|Q445520                                     Stadtteil
Q120598627|Lde|"Stolperstein für Pauline Lippmann"          Label ändern
```

**Koordinaten ersetzen:** QuickStatements fügt Werte nur hinzu. Den alten Wert erst entfernen, dann den neuen setzen:

```text
-Q…|P625|@<alte Breite>/<alte Länge>
Q…|P625|@<Breite aus DB>/<Länge aus DB>
```

Das Entfernen klappt nur, wenn der alte Wert exakt passt. Werte so übernehmen, wie die API sie liefert – so hat es
im Fall Buchhalter (15.12.2026) für Koordinaten, Bild, Titel und Inschrift zuverlässig funktioniert.
Schlägt es fehl, stehen danach zwei Koordinaten am Objekt → nach dem Lauf per SPARQL auf Objekte mit mehreren `P625`
prüfen. Die Batches dafür lassen sich aus DB- und Wikidata-Daten erzeugen (je Stein: alter Wert, neuer Wert, Abstand).

### 6.3 Neues Stein-Objekt anlegen

Nach dem Muster der bestehenden Objekte, nur für Steine mit Status `freigegeben`:

```text
CREATE
LAST|Lde|"Stolperstein für Vorname Nachname"
LAST|Len|"Stolperstein dedicated to Vorname Nachname"
LAST|Dde|"Stolperstein in Magdeburg"
LAST|Den|"Stolperstein in Magdeburg, Germany"
LAST|P31|Q26703203
LAST|P17|Q183
LAST|P131|<Stadtteil-QID>
LAST|P276|Q1733
LAST|P361|Q314003
LAST|P361|<Listen-QID>
LAST|P170|Q195796
LAST|P186|Q39782
LAST|P1476|de:"Stolperstein für Vorname Nachname"
LAST|P1684|de:"<Inschrift, Zeilen mit Leerzeichen>"
LAST|P625|@<lat>/<lon>
LAST|P6375|de:"<Straße Nr>"|P281|"<PLZ>"
LAST|P669|<Straßen-QID>|P670|"<Nr>"
LAST|P793|Q3010369|P585|+2022-09-26T00:00:00Z/11
LAST|P18|"<Commons-Datei>"
LAST|P11693|"<OSM-ID>"
LAST|P547|<Personen-QID>
```

Die neuen QIDs stehen nach dem Lauf im QuickStatements-Protokoll. Von dort per `prod-sql.sh plan` in
`stolpersteine.wikidata_id_stein` übernehmen. Vorher sicherstellen, dass es kein Objekt gibt (SPARQL nach Inschrift
oder `P11693`), sonst entstehen Dubletten wie bei Schlein.

Neue Personenobjekte legen wir nicht an. Die meisten Opfer haben schon eins aus den Gedenkstätten-Importen,
die Zuordnung folgt den Regeln in Abschnitt 3.

### 6.4 Zwei vermischte Objekte trennen (Fall Buchhalter)

1. Versionsgeschichte von Q112656313 öffnen und die letzte Version vor dem Redirect (20.06.2022, 19:16) wiederherstellen.
   Das hebt den Redirect auf und stellt den ursprünglichen Inhalt wieder her (Rywka/Ryfka, geb. Stromwasser, Jg. 1885,
   Bild „Buchhalter Ryfka …“, Verlegung 30.11.2018). Q112656313 hat selbst nur 3 Versionen; alle späteren Bearbeitungen
   (Labels in pt/es/tr/nl/it/eo, OSM-Knoten, Material-Beleg, Bildsortierung) liegen auf Q112656312 und bleiben erhalten.
   Danach an Q112656313 `P11693` 9676801539 ergänzen (der vorhandene Knoten 9676801538 gehört zu S313).
2. Aus Q112656312 die Werte entfernen, die zu S314 gehören (Bild „Buchhalter Ryfka …“, Inschrift „geb. Stromwasser …“,
   Titel „Rywka (Rifka)“, die zweite Koordinate), und die übrigen Werte prüfen.
3. Labels anpassen: Q112656312 „Stolperstein für Rifka Laya Buchhalter“, Q112656313 „Stolperstein für Ryfka Buchhalter“.
4. Koordinaten beider Objekte aus der DB setzen (beide Werte sind derzeit falsch).
5. DB: S314 → Q112656313 (siehe 6.1).

### 6.5 Dubletten zusammenführen

Spezialseite https://www.wikidata.org/wiki/Special:MergeItems (oder das Merge-Gadget unter „Mehr“).
Das jüngere Objekt in das ältere führen, danach in der DB auf das verbleibende umstellen. Vorher immer
die Inhalte beider Objekte vergleichen; Konflikte (z. B. verschiedene Sitelinks) muss man zuerst auflösen.

## 7. Reihenfolge für den Abgleich

Die Schritte laufen inzwischen in der Verwaltung (Abschnitt 8); die Handarbeit aus Abschnitt 5 und 6 bleibt für Sonderfälle.

1. Frischer Stand: Wikidata-Daten aller Magdeburger Steine und Personen holen, DB per `prod-sql.sh read`.
2. Redirects und gelöschte QIDs in der DB korrigieren (6.1).
3. Einzelfälle trennen bzw. zusammenführen (4.4, Dubletten).
4. Koordinaten korrigieren (4.1), in Blöcken.
5. Fehlende `P547`, `P131`, `P361` aus der DB ergänzen.
6. Abweichende Inschriften, Bilder und Labels prüfen: was auf dem Stein steht, gilt (Foto als Beleg).
7. Fehlende Stein-Objekte anlegen (4.2) und QIDs in die DB übernehmen.
8. Abschließend erneut prüfen: keine geteilten QIDs, keine Redirects, Abstand DB ↔ Wikidata ≤ 5 m, `P547` = Personen-QID der DB.

## 8. Abgleich in der Verwaltung (Export → Wikidata, nur Admin)

**Stand laden.** „Neu von Wikidata laden“ holt per SPARQL (Template `wikidata_abfrage`: Stolpersteine und -schwellen
in Magdeburg über `P131`/`P276` oder ohne `P131` im Umkreis von 15 km) plus alle QIDs der DB die Objekte und speichert sie
zwischen. Danach rechnet der Abgleich aus dem Zwischenspeicher; Übernahmen in die DB wirken sofort.

**Felder.** Unter „Felder“ steht der Feldplan als Tabelle (Template `wikidata_felder`, für Schwellen `wikidata_felder_schwelle`).
Je Zeile: Eigenschaft, Soll-Wert mit Platzhaltern, Typ, Qualifikatoren, wer führt und wie verglichen wird:

| Führend | Bedeutung |
|---|---|
| `db` | Abweichung → QuickStatements (DB → Wikidata) |
| `pruefen` | beide Richtungen angeboten (Inschrift, Bild, OSM-ID) |
| `anlage` | nur beim Anlegen (Beschreibung, Material) |

| Modus | Bedeutung |
|---|---|
| `ersetzen` | andere Werte der Eigenschaft werden entfernt (`P131`, `P625`, `P669`, …) |
| `enthaelt` | Wert muss vorhanden sein, andere bleiben (`P31`, `P361` Projekt, `P793`, `P973` Biografie) |
| `menge` | nur Werte aus einer bekannten Menge werden verwaltet (`P361` Stadtteillisten, `P973` Listen-URLs; Biografie-Links bleiben) |

Ein Feld, dessen Platzhalter alle leer sind, wird weder gesetzt noch angemahnt. `P276` steht nicht im Plan und wird ignoriert.
Die Anschrift `P6375` setzt die App beim Anlegen als reine Adresse („Straße Nr“, PLZ als Qualifikator `P281`); im Abgleich
ist sie ein Prüffeld mit Vergleich `adresse`: gleich, wenn „Straße Nr“ im Wikidata-Text steht (Zusätze wie „, Vorderseite“
erlaubt). Die Lagebeschreibung des Verlegeorts geht als reiner Text nach `P2795` (Wegbeschreibung, DB führend).
Die Biografie der Person (`personen.biografie_dokument_id`, Platzhalter `[[DOK.URL]]`, meist das PDF der Stadt) steht als
`P973` mit Sprache `P407` Deutsch (Feld `P973_biografie`, Modus `enthaelt`, seit Migration 035). Dokumente der Stadt gelten
unabhängig von der URL-Schreibweise als gleich (`/PDF/…?ObjSvrID=37&ObjID=41474` = `loadDocument.phtml?FID=37.41474.1`);
weitere `P973`-Werte (z. B. Gedenkbuch des Bundesarchivs) bleiben stehen.

**Labels, Beschreibungen, Aliasse** (de, en, fr; DB führend). Das Label ist der reine Name („Stolperstein für Dr. Max Kaufmann“,
en „Stolperstein dedicated to …“, fr „Stolperstein à la mémoire de …“). Unterschieden wird über die Beschreibung mit Stadtteil wie in
anderen Städten („Stolperstein in Magdeburg-Sudenburg“, en „…, Germany“, fr „Stolperstein à Magdebourg-Sudenburg, Allemagne“) –
Wikidata verlangt, dass Label + Beschreibung je Sprache eindeutig sind. Liegen zwei Steine derselben Person im selben Stadtteil,
hängt `[[STEIN.ORTSZUSATZ]]` die Straße (bei gleicher Straße mit Nr.) an. Beschreibungen stehen im Feldplan vor den Labels, damit
QuickStatements sie zuerst setzt. Alias de „Stolperstein für Vorname Geburtsname“ (Modus `enthaelt`), nur mit Geburtsname.
`P571` (Gründung) gehört nicht an Steine – Modus `entfernen`; das Verlegedatum steht in `P793`/`P585`.
Das Verlegedatum (`P793`/`P585`) ist DB-führend; fehlt es in der DB, wird der Wikidata-Wert zur Übernahme angeboten.

**Ergebnis je Stein.**
- *Problem:* Redirect (Ziel übernehmbar), gelöscht, falscher `P31`, QID an mehreren Steinen.
- *Unterschiede:* Feldtabelle Soll ↔ Ist. Haken setzt die QuickStatements in den Korb, „→ DB“ übernimmt den Wikidata-Wert,
  „akzeptieren“ speichert den Unterschied mit Begründung. Die Akzeptanz gilt nur für genau diese beiden Werte; ändert sich
  eine Seite, erscheint der Unterschied wieder („Akzeptanz veraltet“).
- *Fehlt in Wikidata:* Kandidaten aus nicht zugeordneten Objekten (starke Merkmale: OSM-ID, `P547`, Name, Inschrift;
  schwach: Abstand ≤ 30 m). „Sicher“ = mindestens zwei starke Merkmale → QID übernehmen, auch gesammelt. Sonst einzeln
  prüfen oder Kandidat ablehnen. Nur ohne Kandidat und bei Status `freigegeben` gibt es einen `CREATE`-Block.
- *Nur in Wikidata:* Objekte ohne Stein in der DB, mit Vorschlag; zuordnen oder akzeptieren (z. B. „gehört nicht zu Magdeburg“).

**QuickStatements.** Der Korb rechts teilt die Zeilen in Blöcke (Größe einstellbar, die Zeilen eines Steins bleiben zusammen),
mit Kopieren und Link nach quickstatements.toolforge.org. Ersetzungen entfernen erst den alten Wert in voller Genauigkeit.
Nach dem Lauf neu laden: neu angelegte Objekte erscheinen als sichere Kandidaten und werden per „alle sicheren übernehmen“ verknüpft.

**Stadtteillisten.** `stadtteile.wikidata_liste` (Adressen → Stadtteile) ist das Listenobjekt für `P361`; der Abgleich meldet,
wenn dessen deutscher Sitelink nicht zur gepflegten Liste passt.
