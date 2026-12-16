---
name: stolperstein-inschrift
description: Liest die Inschriften von Stolpersteinen (und Stolperschwellen) aus den Einzelbildern (Zuschnitte), die die Stolpersteine-App als ZIP exportiert ("ZIP für den Skill herunterladen", Datei zuschnitte_ort<ID>.zip oder älter zuschnitte_foto<ID>.zip, jeweils mit manifest.json), und schreibt inschriften.json für den Import in der App. Verwenden, wenn der Nutzer ein solches ZIP oder einen entpackten Ordner mit manifest.json übergibt oder Stolperstein-Inschriften aus Fotos erkennen lassen will.
---

# Stolperstein-Inschriften erkennen

Die App exportiert pro Verlegeort ein ZIP (`zuschnitte_ort<ID>.zip`) mit den Zuschnitten **aller Fotos** des Orts:

- `z<ID>.jpg`: ein Einzelbild je Stein bzw. Stolperschwelle (gerader Ausschnitt, etwas Rand ums Messing)
- `manifest.json` mit diesen Schlüsseln:
  - `format`: `stolpersteine-zuschnitte/2`
  - `instanz`: Kennung des Systems, aus dem das ZIP stammt (`id`, `name`, z. B. lokal oder Produktion)
  - `verlegeort_id`
  - `verlegeort` (Adresse, Stadtteil, Stadt)
  - `fotos`: `[{verlegeort_foto_id, nummer, typ, beschreibung, zuschnitte}]`, `nummer` = „Foto 1, 2, …“ wie in der App
  - `zuschnitte`: `[{zuschnitt_id, verlegeort_foto_id, nummer, datei, reihenfolge, typ, stolperstein_id}]`,
    `nummer` läuft über alle Fotos durch (so zeigt die App die Zuschnitte an); `typ` ist `stein` oder `schwelle`,
    wie der Nutzer den Rahmen im Editor markiert hat
  - `bestand`: die Steine und Schwellen, die am Verlegeort schon in der Datenbank sind. Felder: `stein_id`, `typ`,
    `titel`, `vorname`, `nachname`, `geburtsname`, `jahrgang` (bei Steinen), `bezeichnung` und `personen`
    (bei Schwellen: genannte Personen, kommagetrennt), `inschrift`, `hat_foto`

Ältere ZIPs ohne `typ` enthalten nur Steine.

Ältere ZIPs (`zuschnitte_foto<ID>.zip`, `format` `stolpersteine-zuschnitte/1`) enthalten nur ein Foto: statt
`verlegeort_id`/`fotos` gibt es `verlegeort_foto_id`, die Zuschnitte haben keine `verlegeort_foto_id` und keine `nummer`.

**Mehrere Fotos:** Derselbe Stein kann auf mehreren Fotos zu sehen sein (Übersicht und Nahaufnahme). Lies jedes
Einzelbild für sich; erkennst du denselben Stein mehrfach, bekommt jeder Zuschnitt seinen eigenen Eintrag mit derselben
`bestand_stein_id` (hier ausnahmsweise mehrfach erlaubt) bzw. denselben Feldern. Liest sich die Nahaufnahme besser,
übernimm ihre Lesart auch für die Übersicht und vermerke das in `unsicher` der Übersicht („wie Nr. 7 gelesen“).

Ergebnis ist `inschriften.json`. Der Nutzer importiert sie in der App unter „Steine extrahieren → Inschriften importieren“ und prüft dort jeden Eintrag. Du schreibst nichts in die Datenbank und rufst keine API auf.

## Ablauf

1. **Eingabe finden.** Übergibt der Nutzer keine Datei, liegt sie im Projektordner `downloads/` (gitignored, Ablage für diesen Skill): dort das neueste `zuschnitte_*.zip` nehmen (`ls -t downloads/zuschnitte_*.zip | head -1`); gibt es mehrere neue, kurz nachfragen. Bei einem ZIP: in ein neues, leeres Verzeichnis im Scratchpad entpacken (`unzip -q <zip> -d <ziel>`). Bei einem Ordner: direkt verwenden. Dann `manifest.json` lesen und `format` prüfen.
2. **Jedes Einzelbild ansehen** (Read-Tool auf `z<ID>.jpg`), in der Reihenfolge der `zuschnitte` im Manifest (Format 1: nach `reihenfolge`). Bei mehr als etwa 12 Bildern in Blöcken arbeiten; das Ergebnis je Stein sofort notieren.
3. **Inschrift zeilengetreu übertragen**, in natürlicher deutscher Groß- und Kleinschreibung (so steht sie in der Datenbank), **nicht** in Großbuchstaben wie eingraviert. Beispiel:
   ```
   Hier wohnte
   Lydia Hamlet
   geb. Sternberg
   Jg. 1883
   deportiert 1942
   Ghetto Warschau
   ermordet Juli 1942
   Treblinka
   ```
   - Eine Zeile im Stein ist eine Zeile im Text.
   - Substantive, Namen und Orte groß; Verben und Partizipien klein (`deportiert`, `ermordet`, `interniert`, `entrechtet`, `gedemütigt`, `befreit`).
   - `Hier wohnte`, `Hier lebte` und `Hier wirkte` am Zeilenanfang groß. Abkürzungen so: `Jg.`, `geb.`, `verh.`, `Dr.`, `KZ`.
   - Satzzeichen übernehmen. Anführungszeichen auf dem Stein schreibst du **immer als Akut `´`** (so steht es in der Datenbank), z. B. `´Polenaktion´ 1938`, `´Schutzhaft´ 1938`, `´eingewiesen´ 1939`. Weichen die Inschriften im `bestand` davon ab, richte dich nach ihnen.
   - Ortsnamen so, wie sie auf dem Stein stehen; sonst nichts ergänzen und nichts „korrigieren“. Ein unlesbares Zeichen wird `?`.
   - Ist eine Stelle unsicher, kommt sie in `unsicher`, zum Beispiel `"Zeile 3: 1902 oder 1907"`.
   - Ist der Stein insgesamt nicht lesbar (verdreckt, beschädigt, kein Stolperstein), setze `"lesbar": false` und lass `inschrift` so vollständig wie möglich.
4. **Keine Großbuchstaben-Fassung.** Es gibt nur das Feld `inschrift`, in der Schreibweise von Schritt 3.
5. **Felder zerlegen** (`felder`), wie in der Inschrift (`Frieda`, nicht `FRIEDA`):
   - `einleitung`: erste Zeile, z. B. `Hier wohnte`
   - `titel`: z. B. `Dr.`, sonst `null`
   - `vorname`: alle Vornamen, z. B. `Szygmund Siegmund`
   - `nachname`
   - `geburtsname`: aus `GEB. …`, sonst `null`
   - `jahrgang`: Zahl aus `JG. 1902`, sonst `null`
   - `schicksal`: die übrigen Zeilen ab dem Jahrgang
6. **Abgleich mit `bestand`.** Steht die Person schon im Bestand, trage deren `stein_id` als `bestand_stein_id` ein. Kriterien:
   - Nachname und Vorname stimmen überein; kleine Lesefehler sind erlaubt.
   - Der Jahrgang passt oder ist unbekannt.
   - Im Zweifel `null` und einen Hinweis in `unsicher`.
   - Jede `stein_id` höchstens einmal vergeben – außer derselbe Stein ist auf mehreren Fotos zu sehen (siehe oben).

   Die App prüft das noch einmal und entscheidet nicht allein. Der Nutzer bestätigt.
7. **Stolperschwellen** (siehe eigener Abschnitt unten) gesondert behandeln.
8. **`inschriften.json` schreiben**, neben das ZIP bzw. in den übergebenen Ordner (bei ZIPs aus `downloads/` also nach `downloads/`). Danach kurz berichten:
   - wie viele Steine (und Schwellen) gelesen wurden, davon wie viele im Bestand und wie viele neu,
   - welche Stellen unsicher sind,
   - und den Hinweis, die Datei in der App zu importieren.

## Stolperschwellen

Eine Stolperschwelle ist ein langes Messingband (etwa 100 × 10 cm) und erinnert an eine Gruppe am Ort einer Institution
(Gericht, Anstalt, Heim, Firma). Erkennungszeichen:
- `typ: "schwelle"` am Zuschnitt im Manifest, oder ein deutlich querformatiges Bild (etwa 6:1 bis 12:1),
- lange, oft mehrspaltige Inschrift mit Einleitungen wie „Hier lebten …“, „Aus dieser Anstalt …“, „In diesem Gebäude …“.

Ist ein Zuschnitt eine Schwelle (auch wenn der Nutzer ihn im Editor als Stein markiert hat), dann:
- `"typ": "schwelle"` setzen.
- `inschrift`: den **ganzen** Text zeilengetreu, in der Schreibweise von Schritt 3. Bei mehrspaltigem Text erst die linke Spalte
  von oben nach unten, dann die nächste; Spaltenwechsel als Zeilenwechsel, keine Leerzeilen erfinden. Nichts kürzen.
  Ein `´` für Anführungszeichen und `???`/Abweichungen wie auf dem Metall gelten genauso.
- `bezeichnung`: kurzer Vorschlag für den Namen der Schwelle bzw. der Institution, z. B. `Landgericht Magdeburg` oder
  `Pfeiffersche Stiftungen – Haus Bethanien`. Ergibt er sich nicht aus der Inschrift, aus Adresse und Hinweis des Verlegeorts ableiten
  und in `unsicher` vermerken.
- `felder`: nur `einleitung` (erste Zeile) füllen, alle anderen Felder `null` bzw. `schicksal: []`.
- `personen_vorschlag`: Nennt die Schwelle einzelne Personen, je Person
  `{titel, vorname, nachname, geburtsname, jahrgang}` (wie in `felder`), in der Reihenfolge auf der Schwelle. Sonst `[]`.
  Die App verknüpft diese Personen erst, wenn der Nutzer es bestätigt.
- `bestand_stein_id`: die `stein_id` einer Schwelle im `bestand` mit gleicher Bezeichnung oder sehr ähnlicher Inschrift, sonst `null`.
  Schwellen nie einem Stein aus dem Bestand zuordnen und umgekehrt.

Steine bekommen `"typ": "stein"`; `bezeichnung` und `personen_vorschlag` lässt du bei ihnen weg.

## Ausgabeformat `inschriften.json`

Zum ZIP im Format 2 gehört `stolpersteine-inschriften/2` mit `verlegeort_id`:

```json
{
  "format": "stolpersteine-inschriften/2",
  "instanz": { "id": "3f9c…", "name": "stolpersteine.example.org" },
  "verlegeort_id": 116,
  "zuschnitte": [
    {
      "zuschnitt_id": 34,
      "lesbar": true,
      "inschrift": "Hier wohnte\nFrieda Spier\ngeb. Kaufmann\nJg. 1891\ndeportiert 1942\nGhetto Warschau\n???",
      "felder": {
        "einleitung": "Hier wohnte",
        "titel": null,
        "vorname": "Frieda",
        "nachname": "Spier",
        "geburtsname": "Kaufmann",
        "jahrgang": 1891,
        "schicksal": ["deportiert 1942", "Ghetto Warschau", "???"]
      },
      "unsicher": [],
      "typ": "stein",
      "bestand_stein_id": null
    },
    {
      "zuschnitt_id": 35,
      "lesbar": true,
      "typ": "schwelle",
      "inschrift": "In diesem Gebäude\nwurden …\n…",
      "bezeichnung": "Landgericht Magdeburg",
      "felder": { "einleitung": "In diesem Gebäude", "titel": null, "vorname": null, "nachname": null,
                  "geburtsname": null, "jahrgang": null, "schicksal": [] },
      "personen_vorschlag": [
        { "titel": "Dr.", "vorname": "Max", "nachname": "Muster", "geburtsname": null, "jahrgang": null }
      ],
      "unsicher": [],
      "bestand_stein_id": null
    }
  ]
}
```

Regeln:
- Für **jeden** Eintrag aus `manifest.zuschnitte` gibt es genau einen Eintrag, mit derselben `zuschnitt_id`.
- `instanz` und `verlegeort_id` werden unverändert aus dem Manifest übernommen.
  Zu einem älteren ZIP (Format 1) schreibst du `stolpersteine-inschriften/1` mit `verlegeort_foto_id` statt `verlegeort_id`. Die App lehnt eine Datei aus einem anderen System ab. Fehlt `instanz` im Manifest (älteres ZIP), lass das Feld weg.
- Die Datei ist gültiges JSON in UTF-8. Zeilenumbrüche stehen als `\n` im String.
- `???` auf Stolpersteinen (unbekanntes Schicksal) ist echter Inschrifttext, kein Lesefehler.
