# API-Dokumentation

**Base URL:** `/api`
**Format:** Alle Anfragen und Antworten sind JSON, außer bei Datei-Uploads (multipart/form-data).
**Auth:** Session-Cookie (`stolpersteine_sess`) nach erfolgreichem Login.

---

## Antwortformat

Alle Endpunkte antworten einheitlich:

```json
{ "success": true, "data": { ... } }
{ "success": false, "error": "Fehlermeldung.", "details": { ... } }
```

| HTTP-Code | Bedeutung |
|---|---|
| `200` | OK |
| `201` | Ressource erstellt |
| `204` | Erfolg, kein Body |
| `400` | Ungültige Anfrage (z. B. kein gültiger JSON-Body) |
| `401` | Nicht eingeloggt |
| `403` | Keine Berechtigung (nur Admin) |
| `404` | Nicht gefunden |
| `409` | Konflikt (z. B. Duplikat) |
| `422` | Validierungsfehler |
| `500` | Interner Fehler |

---

## Auth

### `POST /api/auth/login`
Einloggen und Session starten.

**Body (JSON):**
```json
{ "benutzername": "admin", "passwort": "geheim" }
```

**Antwort `200`:**
```json
{ "success": true, "data": { "benutzername": "admin", "rolle": "admin" } }
```

**Fehler:**
- `422` – Benutzername oder Passwort fehlt
- `401` – Ungültige Anmeldedaten

---

### `POST /api/auth/logout`
Session beenden.

**Antwort:** `204 No Content`

---

### `GET /api/auth/me`
Gibt den aktuell eingeloggten Benutzer zurück.

**Antwort `200`:**
```json
{ "success": true, "data": { "benutzername": "admin", "rolle": "admin" } }
```

**Fehler:** `401` – nicht eingeloggt

---

### `GET /api/auth/profil`
Gibt das eigene Benutzerprofil zurück (inkl. E-Mail).

**Antwort `200`:**
```json
{ "success": true, "data": { "id": 1, "benutzername": "admin", "email": "admin@example.com", "rolle": "admin", "aktiv": 1 } }
```

**Fehler:** `401` – nicht eingeloggt

---

### `PUT /api/auth/profil`
Aktualisiert E-Mail und/oder Passwort des eigenen Kontos.

**Body (JSON):** Felder einzeln oder kombiniert:
```json
{ "email": "neu@example.com" }
{ "aktuelles_passwort": "altesGeheimnis", "neues_passwort": "neuesGeheimnis!" }
```

**Fehler:**
- `401` – nicht eingeloggt oder aktuelles Passwort falsch
- `422` – neues Passwort < 8 Zeichen

---

### `POST /api/auth/passwort-vergessen`
Initiiert den Passwort-Reset-Prozess. Sendet eine E-Mail mit einem Einmal-Link (30 Minuten gültig), wenn die Adresse bekannt ist.

**Body (JSON):**
```json
{ "benutzername_oder_email": "admin" }
```

**Antwort `200`:** Immer gleich (Enumeration-Schutz):
```json
{ "success": true, "data": { "message": "Falls die Adresse bekannt ist, wurde eine E-Mail versandt." } }
```

**Fehler:**
- `422` – Feld fehlt

---

### `POST /api/auth/passwort-reset`
Setzt das Passwort anhand eines gültigen Reset-Tokens zurück. Das Token wird nach einmaliger Nutzung gelöscht.

**Body (JSON):**
```json
{ "token": "abc123...", "neues_passwort": "neuesGeheimnis!" }
```

**Antwort `200`:**
```json
{ "success": true, "data": { "message": "Passwort erfolgreich geändert." } }
```

**Fehler:**
- `400` – Token ungültig oder abgelaufen
- `422` – Felder fehlen oder Passwort < 8 Zeichen

---

## Benutzer (nur Admin)

Alle Endpunkte erfordern die Rolle `admin`.

### `GET /api/benutzer`
Liste aller Benutzer.

**Query-Parameter:**
| Parameter | Typ | Beschreibung |
|---|---|---|
| `benutzername` | string | Teilsuche (LIKE) |
| `rolle` | string | `editor` oder `admin` |
| `aktiv` | int | `1` (aktiv) oder `0` (inaktiv) |

**Antwort `200`:** Array von Benutzer-Objekten (ohne `passwort_hash`).

**Fehler:** `403` – keine Admin-Rolle

---

### `GET /api/benutzer/{id}`
Einzelner Benutzer (ohne `passwort_hash`).

**Fehler:** `403`, `404`

---

### `POST /api/benutzer`
Neuen Benutzer anlegen. Der Admin vergibt **kein Passwort** — nach der Anlage wird automatisch eine Einladungsmail mit Reset-Link verschickt.

**Body (JSON):**
```json
{
  "benutzername": "neuerUser",
  "email":        "user@example.com",
  "rolle":        "editor",
  "aktiv":        true
}
```

**Antwort `201`:** Neu erstellter Benutzer.

**Fehler:** `403`, `409` (Benutzername vergeben), `422` (Benutzername oder E-Mail fehlt)

---

### `PUT /api/benutzer/{id}`
Benutzer aktualisieren. Eigenen Account nicht deaktivierbar.

**Body (JSON):**
```json
{
  "email":   "neu@example.com",
  "rolle":   "admin",
  "aktiv":   false
}
```

`email` ist Pflichtfeld. Der Admin kann das Passwort des Benutzers **nicht setzen** — stattdessen Reset-Mail über `POST /api/benutzer/{id}/passwort-reset` auslösen.

**Antwort `200`:** Aktualisierter Benutzer.

**Fehler:** `403`, `404`, `422` (E-Mail fehlt)

---

### `DELETE /api/benutzer/{id}`
Benutzer löschen. Eigenen Account nicht löschbar.

**Antwort:** `204 No Content`

**Fehler:** `403`, `404`

---

### `POST /api/benutzer/{id}/passwort-reset`
Sendet dem Benutzer eine Passwort-Reset-Mail (30 Minuten gültig). Nur ausführbar, wenn der Benutzer eine E-Mail-Adresse hinterlegt hat.

**Antwort `200`:**
```json
{ "success": true, "data": { "message": "Passwort-Reset-Mail wurde gesendet." } }
```

**Fehler:** `403`, `404`, `422` (keine E-Mail-Adresse hinterlegt)

---

### `GET /api/benutzer/{id}/audit`
Audit-Log-Einträge für den Benutzer (max. 100, neueste zuerst).

**Antwort `200`:**
```json
{ "success": true, "data": [
  { "id": 1, "aktion": "LOGIN", "tabelle": null, "datensatz_id": null, "zeitpunkt": "2025-01-01 10:00:00" },
  ...
]}
```

**Fehler:** `403`, `404`

---

## Personen

### `GET /api/personen`
Liste aller Personen. Optional filterbar.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `name` | Teilsuche (LIKE) in Vorname, Nachname und Geburtsname (OR) |
| `geburtsjahr` | Exakt (Jahr als Zahl) |

**Antwort `200`:**
```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "vorname": "Anna",
      "nachname": "Schmidt",
      "geburtsname": null,
      "geburtsdatum": "1898-05-12",
      "sterbedatum": "1942-03-15",
      "biografie_kurz": null,
      "wikipedia_name": null,
      "wikidata_id_person": null,
      "erstellt_am": "2025-01-01 10:00:00",
      "geaendert_am": "2025-01-01 10:00:00"
    }
  ]
}
```

---

### `POST /api/personen`
Neue Person anlegen. Erfordert Login.

**Body (JSON):**
```json
{
  "nachname": "Schmidt",
  "vorname": "Anna",
  "geburtsname": null,
  "geburtsdatum": "1898-05-12",
  "geburtsdatum_genauigkeit": "tag",
  "sterbedatum": "1942-03-15",
  "sterbedatum_genauigkeit": "tag",
  "biografie_kurz": "Kurze Biografie.",
  "wikipedia_name": null,
  "wikidata_id_person": "Q12345"
}
```

**Pflichtfelder:** `nachname`

**Antwort `201`:** vollständiger Datensatz

**Fehler:** `422` – Nachname fehlt

---

### `GET /api/personen/{id}`
Eine Person per ID abrufen.

**Antwort `200`:** vollständiger Datensatz inkl. `erstellt_von`, `geaendert_von`

**Fehler:** `404` – nicht gefunden

---

### `PUT /api/personen/{id}`
Person aktualisieren. Erfordert Login.

**Body:** wie `POST`, alle Felder werden ersetzt.

**Antwort `200`:** aktualisierter Datensatz

---

### `DELETE /api/personen/{id}`
Person löschen. Erfordert **Admin**.

**Antwort:** `204 No Content`

**Fehler:** `409` – Person hat zugeordnete Stolpersteine

---

## Verlegeorte

Adressdaten sind normalisiert: Straße, Stadtteil, PLZ und Stadt werden in eigenen Tabellen
geführt und über eine `adress_lokation_id` referenziert. Die Antwortfelder (`strasse_aktuell`,
`stadtteil`, `plz_aktuell`, `stadt`, `wikidata_id_*`) werden per JOIN befüllt und sind
abwärtskompatibel benannt.

### `GET /api/verlegeorte`
Liste aller Verlegeorte. Optional filterbar.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `q` | Wortweise Suche über Straße, Hausnummer und Beschreibung, z. B. `Jakobstraße 7b`, `jakobstr. 7` oder `Jakobstraße Kirche`. Jedes Wort muss in `strassen.name` oder `verlegeorte.beschreibung` vorkommen (Teilsuche); Wörter, die mit einer Ziffer beginnen, treffen zusätzlich `verlegeorte.hausnummer_aktuell` als Präfix |
| `stadtteil` | Teilsuche (LIKE) auf `stadtteile.name` |
| `strasse` | Teilsuche (LIKE) auf `strassen.name` |
| `plz` | Exakt auf `plz.plz` |

**Antwort `200`:**
```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "adress_lokation_id": 3,
      "hausnummer_aktuell": "42",
      "beschreibung": null,
      "lat": 52.12345678,
      "lon": 11.12345678,
      "strasse_aktuell": "Hegelstraße",
      "wikidata_id_strasse": "Q12345",
      "stadtteil": "Altstadt",
      "wikidata_id_stadtteil": null,
      "plz_aktuell": "39104",
      "stadt": "Magdeburg",
      "wikidata_id_ort": "Q1733",
      "bemerkung_historisch": null,
      "adresse_alt": null,
      "raster_beschreibung": null,
      "grid_n": null,
      "grid_m": null,
      "erstellt_am": "2025-01-01 10:00:00",
      "geaendert_am": "2025-01-01 10:00:00"
    }
  ]
}
```

---

### `POST /api/verlegeorte`
Neuen Verlegeort anlegen. Erfordert Login.

Die Adresse wird vorab über `POST /api/adressen/lokationen` aufgelöst (find-or-create).
Die zurückgegebene `lokation_id` wird als `adress_lokation_id` übergeben.

**Body (JSON):**
```json
{
  "adress_lokation_id": 3,
  "hausnummer_aktuell": "42",
  "lat": 52.12345678,
  "lon": 11.12345678,
  "beschreibung": null,
  "bemerkung_historisch": null,
  "adresse_alt": null,
  "grid_n": null,
  "grid_m": null,
  "raster_beschreibung": null
}
```

**Antwort `201`:** vollständiger Datensatz (wie `GET /api/verlegeorte`)

---

### `GET /api/verlegeorte/{id}`
Einen Verlegeort per ID abrufen.

**Antwort `200`:** vollständiger Datensatz inkl. `adresse_alt` (JSON), `bemerkung_historisch`,
`raster_beschreibung`, `erstellt_von`, `geaendert_von`

**Fehler:** `404` – nicht gefunden

---

### `PUT /api/verlegeorte/{id}`
Verlegeort aktualisieren. Erfordert Login. Body wie `POST`.

**Antwort `200`:** aktualisierter Datensatz

---

### `DELETE /api/verlegeorte/{id}`
Verlegeort löschen. Erfordert **Admin**.

**Antwort:** `204 No Content`

**Fehler:** `409` – Verlegeort hat zugeordnete Stolpersteine

---

## Adressen (Lookup & Normalisierung)

Hilfendpunkte zur Auflösung normalisierter Adressdaten. Werden vom Frontend beim Anlegen /
Bearbeiten eines Verlegeorts genutzt.

### `GET /api/adressen/strassen?q=`
Straßen nach Name suchen (mindestens 2 Zeichen). Erfordert Login.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `q` | Suchbegriff, Teilsuche (LIKE), min. 2 Zeichen |

**Antwort `200`:**
```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "name": "Hegelstraße",
      "wikidata_id": "Q12345",
      "stadt_id": 1,
      "stadt_name": "Magdeburg",
      "wikidata_id_ort": "Q1733",
      "lokationen": [
        {
          "id": 3,
          "strasse_id": 1,
          "stadtteil_name": "Altstadt",
          "wikidata_id_stadtteil": null,
          "plz": "39104"
        }
      ]
    }
  ]
}
```

---

### `GET /api/adressen/stadtteile?q=`
Stadtteile nach Name suchen. Erfordert Login.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `q` | Suchbegriff, Teilsuche (LIKE), min. 2 Zeichen |

**Antwort `200`:** Array von Stadtteil-Namen (Strings)

---

### `POST /api/adressen/lokationen`
Adresslokation auflösen oder anlegen (find-or-create). Erfordert Login.

Legt bei Bedarf Stadt, Straße, Stadtteil, PLZ und die Lokation an. Gibt immer eine bestehende
oder neu angelegte Lokation zurück.

**Body (JSON):**
```json
{
  "strasse_name": "Hegelstraße",
  "wikidata_id_strasse": "Q12345",
  "stadtteil_name": "Altstadt",
  "wikidata_id_stadtteil": null,
  "plz": "39104",
  "stadt_name": "Magdeburg",
  "wikidata_id_ort": "Q1733"
}
```

**Pflichtfelder:** `strasse_name`, `stadt_name`

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "lokation_id": 3,
    "strasse_id": 1,
    "strasse_name": "Hegelstraße",
    "wikidata_id_strasse": "Q12345",
    "stadtteil_id": 2,
    "stadtteil_name": "Altstadt",
    "wikidata_id_stadtteil": null,
    "plz_id": 5,
    "plz": "39104",
    "stadt_id": 1,
    "stadt_name": "Magdeburg",
    "wikidata_id_ort": "Q1733"
  }
}
```

**Fehler:** `422` – `strasse_name` oder `stadt_name` fehlt

---

### `GET /api/adressen/staedte`
Liste aller Städte. Erfordert Login.

**Antwort `200`:** Array mit `{ id, name, wikidata_id }`

---

### `POST /api/adressen/staedte`  ·  `GET /api/adressen/staedte/{id}`  ·  `PUT /api/adressen/staedte/{id}`  ·  `DELETE /api/adressen/staedte/{id}`
CRUD für Städte. Anlegen/Ändern/Löschen erfordert **Admin**.

**Body (JSON):**
```json
{ "name": "Magdeburg", "wikidata_id": "Q1733" }
```

**Fehler DELETE:** `409` – Stadt hat verknüpfte Straßen/Stadtteile/PLZ

---

### `GET /api/adressen/alle-stadtteile?stadt_id=`
Liste aller Stadtteile, optional nach `stadt_id` gefiltert. Erfordert Login.

**Antwort `200`:** Array mit `{ id, name, wikidata_id, stadt_id, stadt_name }`

---

### `POST /api/adressen/alle-stadtteile`  ·  `GET /api/adressen/alle-stadtteile/{id}`  ·  `PUT /api/adressen/alle-stadtteile/{id}`  ·  `DELETE /api/adressen/alle-stadtteile/{id}`
CRUD für Stadtteile. Anlegen/Ändern/Löschen erfordert **Admin**.

**Body (JSON):**
```json
{
  "name": "Altstadt",
  "stadt_id": 1,
  "wikidata_id": "Q445520",
  "wikipedia_stadtteil": "Altstadt (Magdeburg)",
  "wikipedia_stolpersteine": "Liste der Stolpersteine in Magdeburg-Altstadt",
  "wikidata_liste": "Q88065897"
}
```

**Pflichtfelder:** `name`, `stadt_id`. `wikidata_liste` (QID des Wikidata-Objekts der Stolpersteinliste) ist optional
und wird nur geändert, wenn es im Body steht.

---

### `GET /api/adressen/alle-strassen?stadt_id=&q=`
Liste aller Straßen. Optional nach `stadt_id` und Suchbegriff `q` filterbar. Erfordert Login.

**Antwort `200`:** Array mit `{ id, name, wikipedia_name, wikidata_id, stadt_id, stadt_name }`

---

### `POST /api/adressen/alle-strassen`  ·  `GET /api/adressen/alle-strassen/{id}`  ·  `PUT /api/adressen/alle-strassen/{id}`  ·  `DELETE /api/adressen/alle-strassen/{id}`
CRUD für Straßen. Anlegen/Ändern/Löschen erfordert **Admin**.

**Body (JSON):**
```json
{ "name": "Hegelstraße", "stadt_id": 1, "wikidata_id": "Q12345", "wikipedia_name": "Hegelstraße (Magdeburg)" }
```

**Pflichtfelder:** `name`, `stadt_id`

---

### `GET /api/adressen/alle-plz?stadt_id=`
Liste aller PLZ-Einträge, optional nach `stadt_id` gefiltert. Erfordert Login.

**Antwort `200`:** Array mit `{ id, plz, stadt_id, stadt_name }`

---

### `POST /api/adressen/alle-plz`  ·  `GET /api/adressen/alle-plz/{id}`  ·  `PUT /api/adressen/alle-plz/{id}`  ·  `DELETE /api/adressen/alle-plz/{id}`
CRUD für PLZ. Anlegen/Ändern/Löschen erfordert **Admin**.

**Body (JSON):**
```json
{ "plz": "39104", "stadt_id": 1 }
```

**Pflichtfelder:** `plz`, `stadt_id`

---

### `GET /api/adressen/alle-lokationen?strasse_id=&stadtteil_id=&plz_id=`
Liste aller Adress-Lokationen (Verknüpfung Straße + Stadtteil + PLZ). Erfordert Login.

---

### `POST /api/adressen/alle-lokationen`  ·  `PUT /api/adressen/alle-lokationen/{id}`  ·  `DELETE /api/adressen/alle-lokationen/{id}`
CRUD für Lokationen. Erfordert **Admin**.

**Body (JSON):**
```json
{ "strasse_id": 1, "stadtteil_id": 2, "plz_id": 5 }
```

**Pflichtfelder:** `strasse_id`

**Fehler DELETE:** `409` – Lokation wird von einem Verlegeort referenziert

---

## Stolpersteine

Ein Datensatz ist entweder ein **Stolperstein** (`typ = "stein"`, genau eine Person über `person_id`)
oder eine **Stolperschwelle** (`typ = "schwelle"`): Erinnerung an eine Gruppe am Ort einer Institution,
`person_id` ist `null`, Pflichtfeld `bezeichnung`; dazu `beschreibung` (Wikitext), `wikipedia_name`
(Artikel zur Institution), `anzahl_personen` und `raster_breite` (Breite in Stolpersteinen/Rasterzellen, 1–12,
leer = 8 ≈ 1 m; die Schwelle belegt im Raster die Zellen `pos_x` … `pos_x + raster_breite − 1`). Die Personen, die eine Schwelle nennt, stehen in `personen`
(siehe [Genannte Personen](#post-apistolpersteineidpersonen)). Alle übrigen Felder gelten für beide Typen.
Öffentliche Website und Exporte zeigen Schwellen erst nach Phase 2c/2d des Entwicklungspakets.

### `GET /api/stolpersteine`
Liste aller Stolpersteine. Optional filterbar.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `name` | Teilsuche (LIKE) in Vorname, Nachname und Geburtsname der verknüpften Person (OR); bei Schwellen auch Bezeichnung und genannte Personen |
| `typ` | `stein` oder `schwelle` |
| `status` | Exakt: `neu`, `validierung`, `freigegeben`, `archiviert`, `fehlerhaft`, `abgleich_wikipedia`, `abgleich_osm`, `abgleich_wikidata` |
| `zustand` | Exakt: `verfuegbar`, `stein_fehlend`, `kein_stein`, `beschaedigt`, `unleserlich` |
| `stadtteil` | Teilsuche (LIKE) |
| `strasse` | Teilsuche (LIKE) |
| `person_id` | Exakt |
| `ohne_wikidata` | `1` = nur Steine ohne Wikidata-ID |
| `verlegeort_id` | Exakt – nur Steine an diesem Verlegeort |
| `foto_status` | `ohne_foto`, `ohne_commons`, `foto_ohne_commons` |

**Antwort `200`:**
```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "typ": "stein",
      "person_id": 1,
      "verlegeort_id": 1,
      "bezeichnung": null,
      "anzahl_personen": null,
      "personen_anzahl": 0,
      "vorname": "Anna",
      "nachname": "Schmidt",
      "strasse_aktuell": "Hegelstraße",
      "hausnummer_aktuell": "42",
      "stadtteil": "Altstadt",
      "verlegedatum": "2005-11-10",
      "status": "freigegeben",
      "zustand": "verfuegbar",
      "wikidata_id_stein": null,
      "osm_id": null,
      "inschrift": "HIER WOHNTE ...",
      "foto_pfad": null,
      "wikimedia_commons": null,
      "foto_lizenz_autor": null,
      "foto_lizenz_name": null,
      "foto_lizenz_url": null,
      "foto_eigenes": 0,
      "pos_x": null,
      "pos_y": null,
      "grid_n": null,
      "grid_m": null,
      "lat_override": null,
      "lon_override": null,
      "verlegeort_lat": 52.12345678,
      "verlegeort_lon": 11.12345678,
      "erstellt_am": "2025-01-01 10:00:00",
      "geaendert_am": "2025-01-01 10:00:00"
    }
  ]
}
```

---

### `POST /api/stolpersteine`
Neuen Stolperstein anlegen. Erfordert Login.

**Body (JSON):**
```json
{
  "person_id": 1,
  "verlegeort_id": 1,
  "verlegedatum": "2005-11-10",
  "inschrift": "HIER WOHNTE ...",
  "hinweis": null,
  "status": "neu",
  "zustand": "verfuegbar",
  "pos_x": null,
  "pos_y": null,
  "lat_override": null,
  "lon_override": null,
  "wikidata_id_stein": null,
  "osm_id": null
}
```

**Pflichtfelder:** `person_id`, `verlegeort_id`

**Antwort `201`:** vollständiger Datensatz. Suchindex wird automatisch aufgebaut.

---

### `GET /api/stolpersteine/{id}`
Einen Stolperstein per ID abrufen.

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "id": 1,
    "person_id": 1,
    "verlegeort_id": 1,
    "vorname": "Anna",
    "nachname": "Schmidt",
    "geburtsdatum": "1898-05-12",
    "sterbedatum": "1942-03-15",
    "strasse_aktuell": "Hegelstraße",
    "hausnummer_aktuell": "42",
    "stadtteil": "Altstadt",
    "lat": 52.12345678,
    "lon": 11.12345678,
    "verlegedatum": "2005-11-10",
    "inschrift": null,
    "status": "freigegeben",
    "zustand": "verfuegbar",
    "pos_x": null,
    "pos_y": null,
    "lat_override": null,
    "lon_override": null,
    "wikidata_id_stein": null,
    "osm_id": null,
    "suchindex_aktualisiert_am": "2025-01-01 10:05:00",
    "erstellt_am": "2025-01-01 10:00:00",
    "erstellt_von": "admin",
    "geaendert_am": "2025-01-01 10:00:00",
    "geaendert_von": "admin"
  }
}
```

> `suchindex_aktualisiert_am` ist `null`, wenn kein Suchindexeintrag existiert.
> Bei Schwellen enthält `personen` die genannten Personen in ihrer Reihenfolge
> (`person_id`, `reihenfolge`, `bemerkung`, `titel`, `vorname`, `nachname`, …), bei Steinen ist es `[]`.

---

### `PUT /api/stolpersteine/{id}`
Stolperstein aktualisieren. Erfordert Login.

**Antwort `200`:** aktualisierter Datensatz. Suchindex wird automatisch aktualisiert.

**Validierung (POST und PUT):** `typ` (Standard `stein`) muss `stein` oder `schwelle` sein. Stein: `person_id`
ist Pflicht, Schwellenfelder werden geleert. Schwelle: `bezeichnung` ist Pflicht, `anzahl_personen` eine Zahl ≥ 0,
`person_id` wird geleert. Freigabe (Status außer `neu` und `validierung`): beim Stein müssen Person und Verlegeort `ok` sein,
bei der Schwelle nur der Verlegeort. Eine Schwelle, die noch Personen nennt, kann nicht zum Stein werden (`422`).

---

### `POST /api/stolpersteine/{id}/personen`
Person auf einer Stolperschwelle nennen (am Ende der Liste); ist sie schon genannt, wird nur `bemerkung` geändert.
Erfordert Login. Body: `{ "person_id": 12, "bemerkung": "Heimleiter" }`.
**Antwort `200`:** die Personenliste der Schwelle. `404` Schwelle fehlt, `422` kein Schwellen-Datensatz oder Person unbekannt.

### `PUT /api/stolpersteine/{id}/personen/reihenfolge`
Reihenfolge setzen. Body: `{ "person_ids": [12, 7] }`; nicht genannte Personen folgen in bisheriger Reihenfolge.
**Antwort `200`:** die Personenliste.

### `DELETE /api/stolpersteine/{id}/personen/{personId}`
Person von der Schwelle lösen. **Antwort `200`:** die Personenliste; `404`, wenn sie nicht genannt war.

> Alle drei schreiben einen Audit-Eintrag (`stolperstein_personen`, alte und neue Liste) und aktualisieren den Suchindex.
> Personen, die auf einer Schwelle stehen, lassen sich nicht löschen (`409`); `GET /api/personen/{id}` liefert
> sie unter `schwellen`, `GET /api/personen` zählt sie als `schwellen_anzahl`.

---

### `DELETE /api/stolpersteine/{id}`
Stolperstein löschen. Erfordert **Admin**.

**Antwort:** `204 No Content`

---

## Fotos

### `GET /api/stolpersteine/{id}/foto/vergleich`
Vergleicht lokales Foto und Commons-Foto per SHA1-Hash. Gibt immer Commons-Metadaten zurück, auch ohne lokales Foto. Erfordert Login.

**Voraussetzung:** `wikimedia_commons` muss am Stolperstein gesetzt sein.

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "identisch": true,
    "hash_lokal": "a1b2c3d4e5f6...",
    "hash_commons": "a1b2c3d4e5f6...",
    "commons_autor": "Max Mustermann",
    "commons_lizenz": "CC BY-SA 4.0",
    "commons_lizenz_url": "https://creativecommons.org/licenses/by-sa/4.0/"
  }
}
```

> `identisch` ist `null` wenn kein lokales Foto vorhanden (nur Commons-Metadaten).
> `hash_lokal` ist `null` wenn keine lokale Datei gefunden.

**Fehler:**
- `422` – kein Commons-Link gesetzt
- `404` – Commons-Datei nicht gefunden
- `502` – Wikimedia Commons API nicht erreichbar

---

### `POST /api/stolpersteine/{id}/foto/upload`
Lädt ein Foto für einen Stolperstein hoch. Erfordert Login.

**Request (multipart/form-data):**

| Feld | Beschreibung |
|---|---|
| `foto` | Bilddatei (JPEG, PNG, WEBP, TIFF; max. 20 MB) |
| `foto_eigenes` | `1` = eigenes Foto (kein Lizenzhinweis nötig), `0` = Fremdmaterial |

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "foto_pfad": "2025/01/abc12345.jpg",
    "foto_lizenz_autor": null,
    "foto_lizenz_name": null,
    "foto_lizenz_url": null
  }
}
```

**Fehler:** `422` – keine Datei übermittelt, `400` – ungültiger Dateityp

---

### `POST /api/stolpersteine/{id}/foto/commons-import`
Lädt ein Bild von Wikimedia Commons herunter und speichert es lokal. Lizenzmetadaten werden automatisch von der Commons-API übernommen. Erfordert **Admin**.

**Body (JSON):**
```json
{ "commons_datei": "Stolperstein_Anna_Schmidt.jpg" }
```

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "foto_pfad": "2025/01/abc12345.jpg",
    "wikimedia_commons": "Stolperstein_Anna_Schmidt.jpg",
    "foto_lizenz_autor": "Max Mustermann",
    "foto_lizenz_name": "CC BY-SA 4.0",
    "foto_lizenz_url": "https://creativecommons.org/licenses/by-sa/4.0/"
  }
}
```

**Fehler:** `422` – `commons_datei` fehlt, `404` – Datei nicht auf Commons, `502` – Download fehlgeschlagen

---

### `DELETE /api/stolpersteine/{id}/foto`
Löscht das lokale Foto eines Stolpersteins (Datei + DB-Felder). Erfordert Login.

**Antwort:** `204 No Content`

---

## Dokumente

### `GET /api/dokumente`
Liste der Dokumente. Optional filterbar.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `person_id` | Exakt |
| `stolperstein_id` | Exakt |
| `typ` | Exakt: `foto`, `pdf`, `scan`, `url`, `sonstig` |

**Antwort `200`:**
```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "person_id": 1,
      "stolperstein_id": null,
      "titel": "Deportationsliste",
      "beschreibung_kurz": null,
      "typ": "pdf",
      "dateiname": "abc12345_deportation.pdf",
      "dateipfad": "2025/01/abc12345_deportation.pdf",
      "quelle_url": null,
      "groesse_bytes": 204800,
      "erstellt_am": "2025-01-01 10:00:00",
      "erstellt_von": "admin"
    }
  ]
}
```

---

### `POST /api/dokumente`
Neues Dokument anlegen. Erfordert Login. Zwei Varianten:

**Variante A – Datei-Upload (multipart/form-data):**

| Feld | Beschreibung |
|---|---|
| `datei` | Datei (JPEG, PNG, WEBP, TIFF, PDF; max. 20 MB) |
| `titel` | Pflicht |
| `beschreibung_kurz` | Optional |
| `person_id` | Optional |
| `stolperstein_id` | Optional |

**Variante B – URL-Dokument (JSON):**
```json
{
  "titel": "Wikipedia-Artikel",
  "quelle_url": "https://de.wikipedia.org/...",
  "typ": "url",
  "beschreibung_kurz": null,
  "person_id": 1,
  "stolperstein_id": null
}
```

**Antwort `201`:** vollständiger Datensatz

**Fehler:**
- `409` – Datei bereits vorhanden (SHA-256-Duplikat), gibt `vorhandenes_dokument_id` zurück
- `422` – Titel fehlt oder weder Datei noch URL

---

### `GET /api/dokumente/{id}`
Ein Dokument per ID abrufen.

**Antwort `200`:** vollständiger Datensatz inkl. `hash`, `erstellt_von`, `geaendert_von`

---

### `DELETE /api/dokumente/{id}`
Dokument löschen. Erfordert Login. Datei wird vom Dateisystem entfernt.

**Antwort:** `204 No Content`

---

### `POST /api/dokumente/{id}/text`
Extrahiert den Text des gespiegelten PDFs für die Volltextsuche der Website und speichert ihn in `dokument_texte`.
Verwendet `pdftotext` (falls auf dem Server vorhanden), sonst `smalot/pdfparser`. Läuft nach einer Spiegelung automatisch.
Der Text wird nie vollständig öffentlich ausgegeben, nur als Ausschnitt um die Fundstelle.

**Antwort `200`:** `{ "dokument_id": 12, "methode": "pdftotext", "zeichen": 8421, "seiten": 3, "meldung": null }`
(`methode`: `pdftotext`, `pdfparser`, `leer` oder `fehler`)

**Fehler:** `404` – Dokument oder Spiegel nicht vorhanden · `422` – kein PDF

---

## Suche

### `GET /api/suche`
Volltext- und Filtersuche über Stolpersteine. Erfordert Login.

Mindestens ein Parameter muss angegeben sein.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `q` | Volltext-Suchbegriff (BOOLEAN MODE) |
| `status` | Filter: Status-Wert |
| `zustand` | Filter: Zustand-Wert |
| `stadtteil` | Filter: Teilsuche |
| `strasse` | Filter: Teilsuche |
| `ohne_wikidata` | `1` = nur Steine ohne Wikidata-ID |

Volltext und Filter können kombiniert werden. Bei Volltextsuche wird nach Relevanz sortiert, sonst nach Stadtteil + Nachname.

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "treffer": 2,
    "daten": [
      {
        "id": 1,
        "status": "freigegeben",
        "zustand": "verfuegbar",
        "verlegedatum": "2005-11-10",
        "wikidata_id_stein": null,
        "osm_id": null,
        "vorname": "Anna",
        "nachname": "Schmidt",
        "strasse_aktuell": "Hegelstraße",
        "hausnummer_aktuell": "42",
        "stadtteil": "Altstadt",
        "relevanz": 0.91
      }
    ]
  }
}
```

> `relevanz` ist nur bei Volltextsuche (`q`) vorhanden. Max. 200 Treffer.

**Fehler:** `422` – kein Suchbegriff und kein Filter angegeben

---

## Import

### `POST /api/import/analyze`
Lädt eine Datei hoch und gibt eine Spaltenvorschau zurück, um das Mapping-UI zu befüllen. Erfordert Login.

**Request (multipart/form-data):**

| Feld | Beschreibung |
|---|---|
| `datei` | Excel-Datei (XLSX, XLS, ODS, CSV) |

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "zeilenanzahl": 150,
    "spaltenanzahl": 9,
    "vorschau": [
      { "zeile": 1, "spalten": { "A": "Nachname", "B": "Vorname", "C": "Geburtsdatum" } },
      { "zeile": 2, "spalten": { "A": "Schmidt",  "B": "Anna",   "C": "1898-05-12"   } }
    ],
    "felder": {
      "person":     ["nachname", "vorname", "geburtsname", "geburtsdatum", "sterbedatum", "biografie_kurz", "wikidata_id_person"],
      "verlegeort": ["strasse_aktuell", "hausnummer_aktuell", "stadtteil", "plz_aktuell", "wikidata_id_strasse", "wikidata_id_stadtteil", "lat", "lon", "beschreibung", "bemerkung_historisch", "grid_n", "grid_m"],
      "stein":      ["verlegedatum", "inschrift", "wikidata_id_stein", "osm_id", "pos_x", "pos_y", "lat_override", "lon_override", "wikimedia_commons", "foto_lizenz_autor", "foto_lizenz_name", "foto_lizenz_url", "status", "zustand"]
    }
  }
}
```

---

### `POST /api/import/preview`
Dry-Run: analysiert alle Zeilen ohne DB-Schreibzugriffe. Erfordert Login.

**Request (multipart/form-data):**

| Feld | Beschreibung |
|---|---|
| `datei` | Excel-Datei (XLSX, XLS, ODS, CSV) |
| `mapping` | JSON-String: Feldname → Spaltenbuchstabe |
| `startzeile` | Erste Datenzeile, Standard: `2` (Zeile 1 = Kopfzeile) |

**Mapping-Beispiel:**
```json
{
  "nachname":          "A",
  "vorname":           "B",
  "geburtsdatum":      "C",
  "sterbedatum":       "D",
  "strasse_aktuell":   "E",
  "hausnummer_aktuell":"F",
  "stadtteil":         "G",
  "plz_aktuell":       "H",
  "verlegedatum":      "I"
}
```

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "gesamt": 50,
    "neue_personen": 10,
    "neue_verlegeorte": 8,
    "neue_steine": 50,
    "fehler": 2,
    "zeilen": [
      {
        "zeile": 2,
        "status": "ok",
        "person_status": "neu",
        "ort_status": "neu",
        "person":     { "nachname": "Schmidt", "vorname": "Anna", ... },
        "verlegeort": { "strasse_aktuell": "Hegelstraße", ... },
        "stein":      { "verlegedatum": "2005-11-10", ... },
        "meldungen":  []
      },
      {
        "zeile": 3,
        "status": "ok",
        "person_status": "neu",
        "ort_status": "neu_in_import",
        "meldungen": []
      },
      {
        "zeile": 7,
        "status": "fehler",
        "meldungen": ["Straße (strasse_aktuell) fehlt."]
      }
    ]
  }
}
```

**`person_status` / `ort_status`-Werte:**

| Wert | Bedeutung |
|---|---|
| `neu` | Wird neu angelegt |
| `vorhanden` | Existiert bereits in der DB (wird wiederverwendet) |
| `neu_in_import` | Wird neu angelegt, aber Adresse/Name taucht in dieser Datei mehrfach auf |

---

### `POST /api/import/execute`
Führt den Import in einer DB-Transaktion durch. Erfordert Login.

**Request:** identisch mit `/import/preview`

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "gesamt": 50,
    "neue_personen": 10,
    "neue_verlegeorte": 8,
    "neue_steine": 50,
    "fehler": 2,
    "zeilen": [
      {
        "zeile": 2,
        "status": "importiert",
        "person_id": 12,
        "verlegeort_id": 5,
        "stolperstein_id": 42,
        "meldungen": []
      },
      {
        "zeile": 7,
        "status": "fehler",
        "meldungen": ["Straße (strasse_aktuell) fehlt."]
      }
    ]
  }
}
```

Bei einem Datenbankfehler wird die gesamte Transaktion zurückgerollt. Fehlerzeilen werden übersprungen (kein Rollback). Nach dem Import wird der Suchindex für jeden neuen Stein automatisch aufgebaut.

---

## Export

Alle Export-Endpunkte erfordern **Admin**-Rolle.

### `GET /api/export/wikipedia?stadtteil_id={id}`
Erzeugt den vollständigen Wikitext für die Wikipedia-Stolpersteinliste eines Stadtteils.

**Query-Parameter:**

| Parameter | Pflicht | Beschreibung |
|---|---|---|
| `stadtteil_id` | ✅* | ID des Stadtteils |
| `uebersicht` | ✅* | `1` → Übersichtsseite der Stadt (Konfiguration `wikipedia_seite`) mit Stadtteiltabelle und Personenregister; Templates `uebersicht`, `uebersicht_zeile`, `register_abschnitt`, `register_eintrag`. `anzahl` = Einträge im Register |
| `raw` | – | `1` → Antwort als `text/plain` (Wikitext direkt, kein JSON-Wrapper) |

\* `stadtteil_id` oder `uebersicht=1` ist erforderlich.

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "wikitext": "Die '''Liste der Stolpersteine...",
    "stadtteil": "Neue Neustadt",
    "wikipedia_name": "Liste der Stolpersteine in Magdeburg-Neue Neustadt",
    "anzahl": 16
  }
}
```

**Fehler:**
- `404` – Stadtteil nicht gefunden
- `409` – Kein aktives Template vorhanden

---

### `GET /api/export/wikipedia/diff?stadtteil_id={id}`
Gibt lokal generierten Wikitext und den aktuellen Live-Wikitext von Wikipedia zurück (für Diff-Anzeige im Frontend).

**Query-Parameter:**

| Parameter | Pflicht | Beschreibung |
|---|---|---|
| `stadtteil_id` | ✅* | ID des Stadtteils |
| `uebersicht` | ✅* | `1` → Übersichtsseite der Stadt statt Stadtteilliste |

\* `stadtteil_id` oder `uebersicht=1` ist erforderlich.

Bei `uebersicht=1` enthält die Antwort zusätzlich `linkpruefung`: ob die Links des Personenregisters auf den Live-Stadtteillisten ein Sprungziel finden. Die Sprungziele werden aus dem Live-Wikitext berechnet (Koordinaten-Beschriftung „NameTitel Vorname Name“ bzw. `Beschriftung`, dazu `Anker`).

```json
"linkpruefung": {
  "gesamt": 623,
  "ok": 423,
  "fehlend": [
    { "name": "Abosch, Tonie (Tonia)", "stadtteil": "Altstadt",
      "liste": "Liste der Stolpersteine in Magdeburg-Altstadt", "anker": "Tonie (Tonia) Abosch" }
  ],
  "seiten_fehlend": []
}
```

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "lokal": "Die '''Liste der Stolpersteine...",
    "live": "Die '''Liste der Stolpersteine...",
    "seitenname": "Liste der Stolpersteine in Magdeburg-Neue Neustadt",
    "anzahl": 16
  }
}
```

`live` ist `null` wenn die Wikipedia-Seite nicht abgerufen werden konnte (Seite nicht vorhanden, Netzwerkfehler).

**Fehler:**
- `404` – Stadtteil nicht gefunden
- `409` – Kein aktives Template vorhanden

---

### `GET /api/export/osm/diff[?neu=1]`

**Rolle:** admin

Abgleich aller freigegebenen Steine und Schwellen mit dem gespeicherten OSM-Stand (Ergebnis der
Overpass-Abfrage aus Template `abfrage`, stadtweit, Datei `storage/cache/osm/stand.json`).
Ohne `neu` wird aus der Datei gerechnet (schnell); mit `neu=1` (oder wenn es noch keinen Stand gibt)
wird Overpass vorher neu abgefragt (bis zu einer Minute).

**Antwort `200`** (gekürzt):
```json
{
  "success": true,
  "data": {
    "stand": { "geladen_am": "2026-12-18T10:00:00+01:00", "knoten": 881 },
    "zusammenfassung": { "gesamt": 860, "osm_knoten": 881, "neu": 12, "neu_ohne_koordinaten": 1, "fehlend": 2,
                         "zuordnen": 3, "abgleich": 843, "uebernehmbar": 2,
                         "treffer": { "osm_id": 843, "wikidata": 1, "name": 1, "koordinaten": 1 },
                         "nur_osm": 20, "nicht_freigegeben": 4 },
    "steine": [{
      "lokal_id": 12, "typ": "stein", "person": "Cohn, Dr. Max", "adresse": "Breiter Weg 12",
      "stadtteil": "Altstadt", "stadtteil_id": 3, "status": "freigegeben", "osm_id_lokal": 900000001,
      "kategorie": "abgleich", "ohne_koordinaten": false,
      "osm_id": 900000001, "match_typ": "osm_id", "sicher": false,
      "koordinaten": { "lokal": {"lat": 52.13, "lon": 11.63}, "osm": {"lat": 52.13, "lon": 11.63}, "abstand_m": 0 },
      "tag_diffs": [{ "tag": "wikidata", "lokal": "Q1", "osm": "Q9", "in_lokal": true, "in_osm": true,
                      "gleich": false, "ignoriert": false, "fremd": false }],
      "geaenderte_attribute": ["wikidata"], "fremde_attribute": ["fixme"]
    }],
    "nur_osm": [{ "id": 900000003, "version": 2, "lat": 52.2, "lon": 11.7, "tags": {"name": "…"} }],
    "nicht_freigegeben": []
  }
}
```

Kategorien je Stein:
- `neu`: keine `osm_id`, kein passender Knoten; Einträge haben `tags` (Tags des neuen Knotens).
- `fehlend`: `osm_id` gesetzt, Knoten nicht im Stand; ggf. `kandidat` (Knoten aus der Zuordnung über Wikidata/Name/Nähe, mit `osm_id`, `match_typ`, Vergleich).
- `zuordnen`: passender Knoten gefunden (Wikidata, Name + Ort, Nähe), `osm_id` fehlt in der DB; `sicher` = sammelweise übernehmbar.
- `abgleich`: Knoten über die `osm_id` gefunden. Ob „geändert“ oder „in Ordnung“, entscheidet die Verwaltung:
  `geaenderte_attribute` (abweichende Tags, für die der Export einen Wert hat, sowie `position`) und
  `fremde_attribute` (nur in OSM gesetzt) – letztere zählen nur, wenn fremde Tags entfernt werden.

Ignorierte Tags (Template `ignorieren`) erscheinen in `tag_diffs` mit `ignoriert: true` und zählen nie.

**Fehler:**
- `409` – Kein aktives Template vorhanden
- `502` – Overpass nicht erreichbar (nur beim Neuladen)

---

### `GET /api/export/osm/datei[?fremde_tags=behalten|entfernen]`
### `POST /api/export/osm/datei`

**Rolle:** admin

JOSM-kompatible `.osm`-Datei: GET mit allen freigegebenen Steinen (`stolpersteine-gesamt.osm`),
POST mit den ausgewählten (`stolpersteine-auswahl.osm`).

```json
{ "stein_ids": [12, 13], "fremde_tags": "behalten" }
```

- `stein_ids`: 1–2000 positive Zahlen; nicht freigegebene Steine und Gedenkeinträge werden übersprungen.
- `fremde_tags`: `behalten` (Standard) lässt Tags, für die der Export keinen Wert hat, stehen; `entfernen` löscht sie.
  Ignorierte Tags bleiben immer.
- Vorhandene Knoten werden live über die OSM-API geladen (aktuelle Version); `action='modify'` nur bei Änderung.
  Steine ohne vorhandenen Knoten werden als neue Knoten (negative ID) ausgegeben, ohne Koordinaten übersprungen.

**Antwort `200`:** `application/xml` mit den Headern `X-Osm-Neu`, `X-Osm-Geaendert`, `X-Osm-Unveraendert`,
`X-Osm-Ohne-Koordinaten` und `X-Osm-Veraltet` (Knoten, die in OSM neuer sind als der gespeicherte Stand).

**Fehler:**
- `422` – ungültige `stein_ids` oder `fremde_tags`
- `409` – Kein aktives Template vorhanden
- `502` – OSM-API nicht erreichbar

---

### `POST /api/export/osm/ids`

**Rolle:** admin

Übernimmt OSM-IDs aus dem Abgleich (nur das Feld `osm_id`, mit Audit-Log und Suchindex).

```json
{ "zuordnungen": [{ "lokal_id": 12, "osm_id": 2118454901 }] }
```

**Antwort `200`:** `{ "uebernommen": 1, "ergebnis": [{ "lokal_id": 12, "osm_id": 2118454901, "ok": true }] }`

**Fehler:** `422` – fehlende, ungültige oder doppelte Zuordnungen

---

## Wikipedia-Prüfung

Prüft Wikitext-Felder (`verlegeorte.beschreibung`, `verlegeorte.bemerkung_historisch`, `stolpersteine.hinweis`)
und Lemma-Felder (`strassen.wikipedia_name`, `personen.wikipedia_name`, `stadtteile.wikipedia_*`) gegen die
deutschsprachige Wikipedia. In den Wikitext-Feldern sind nur Wikilinks und echte Zeilenumbrüche vorgesehen;
der Wikipedia-Export macht `<br />` aus den Umbrüchen. Gleiche Syntaxregeln im Frontend (`js/wikitext.js`).

Status je Link: `ok`, `weiterleitung`, `bkl` (Begriffsklärung), `anker_fehlt`, `fehlt` (Rotlink), `ungueltig`,
`fehler` (Wikipedia nicht erreichbar). `automatisch: true` = Straße mit Lemma, die der Export ohnehin verlinkt.

### `POST /api/wikipedia/pruefen`

Angemeldete Benutzer. Body `{"text": "…"}` (Freitext) oder `{"lemma": "…"}` (Artikelname).

```json
{ "syntax": [{ "code": "br", "meldung": "HTML-Umbruch „<br />“: …" }],
  "links":  [{ "text": "Knochenhauerufer", "ziel": "Knochenhauerufer", "status": "ok", "lemma": "Knochenhauerufer", "meldung": "Artikel vorhanden." }] }
```

Syntax-Codes: `br`, `html`, `vorlage`, `extern`, `klammer`, `leer`, `namensraum`, `anker`, `lemma`.

### `GET /api/wikipedia/pruefen-bestand`

Nur Admin. Prüft alle Felder im Bestand und liefert nur Einträge mit Befund:
`{"eintraege": [{"typ": "verlegeort|stein|person|strasse|stadtteil", "id", "bez", "feld", "text", "befunde": [...]}], "geprueft": {"texte", "lemmata", "links"}}`.
Befunde sind Syntaxmeldungen (`art: "syntax"`) oder Linkergebnisse (`art: "link"`, Felder wie oben).

## Templates

Alle Template-Endpunkte erfordern **Admin**-Rolle.

Templates steuern das Ausgabeformat des Exports. Pro Zielsystem gibt es zwei Templates:
- `name = "seite"` – Rahmen der gesamten Seite (Einleitung, Tabellenstart/-ende, Fußnoten)
- `name = "zeile"` – Markup für genau einen Datensatz (eine Tabellenzeile)

Jede Änderung erzeugt eine neue Versionszeile; ältere Versionen werden deaktiviert (`aktiv = 0`). Wenn der Inhalt unverändert ist, wird keine neue Version erstellt.

### `GET /api/templates?zielsystem={system}`
Gibt alle aktiven Templates für ein Zielsystem zurück.

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `zielsystem` | z. B. `wikipedia` |

**Antwort `200`:**
```json
{
  "success": true,
  "data": [
    {
      "id": 3,
      "name": "seite",
      "version": 2,
      "zielsystem": "wikipedia",
      "inhalt": "Die '''Liste...",
      "erstellt_am": "2025-03-01T10:00:00Z",
      "geaendert_am": "2025-03-10T14:30:00Z"
    },
    {
      "id": 5,
      "name": "zeile",
      "version": 1,
      "zielsystem": "wikipedia",
      "inhalt": "{{Stolpersteinliste Tabellenzeile |...",
      "erstellt_am": "2025-03-01T10:00:00Z",
      "geaendert_am": "2025-03-01T10:00:00Z"
    }
  ]
}
```

---

### `GET /api/templates/{id}`
Gibt ein einzelnes Template zurück.

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "id": 3,
    "name": "seite",
    "version": 2,
    "zielsystem": "wikipedia",
    "inhalt": "Die '''Liste...",
    "aktiv": 1,
    "erstellt_am": "2025-03-01T10:00:00Z",
    "geaendert_am": "2025-03-10T14:30:00Z"
  }
}
```

**Fehler:** `404` – Template nicht gefunden

---

### `PUT /api/templates/{id}`
Aktualisiert den Inhalt eines Templates. Erstellt eine neue Version, wenn der Inhalt geändert wurde; andernfalls bleibt die Versionsnummer unverändert.

**Body (JSON):**
```json
{ "inhalt": "Die '''Liste der Stolpersteine..." }
```

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "id": 4,
    "version": 3,
    "geaendert_am": "2025-03-14T09:00:00Z"
  }
}
```

Wenn der Inhalt unverändert war, wird die bestehende `id` zurückgegeben und `version` bleibt gleich.

**Fehler:**
- `404` – Template nicht gefunden
- `422` – `inhalt` fehlt

---

## Wikidata-Abgleich (nur Admin)

Vergleicht die Steine und Stolperschwellen der DB (alle Status außer Gedenkeinträgen ohne Stein) mit Wikidata.
Welche Eigenschaften wohin gehören, steht in den Templates `wikidata_felder` und `wikidata_felder_schwelle`
(JSON-Liste, gepflegt unter Export → Wikidata → Felder); die Suchabfrage im Template `wikidata_abfrage` (SPARQL).
Die App schreibt nicht nach Wikidata, sie erzeugt QuickStatements.

### `GET /api/wikidata/abgleich[?neu=1]`
Ohne `neu` aus dem Zwischenspeicher (`storage/cache/wikidata/stand.json`), mit `neu=1` frisch von Wikidata
(SPARQL + `wbgetentities`, dauert gut eine Minute). Antwort (gzip):
`stand {geladen_am, objekte}`, `zusammenfassung`, `feld_zaehler`, `felder {stein, schwelle}`,
`steine[]` (je Stein `kategorie` ok/unterschiede/problem/fehlt, `probleme[]`, `felder[]` mit `status`
gleich/leer/fehlt/abweichend/nur_wd/akzeptiert/akzeptanz_veraltet, `soll`, `ist[]`, `qs[]`, `uebernahme`;
bei fehlender QID `kandidaten[]`, `fehlt_art` sicher/moeglich/ohne und `anlage_qs[]`), `nur_wikidata[]`,
`personen` (Label/Lebensdaten der per P547 referenzierten Personen), `hinweise[]`.

### `POST /api/wikidata/uebernehmen`
Werte aus Wikidata in die DB übernehmen. Body: `{"eintraege": [{"stein_id": 12, "ziel": "STEIN.OSM_ID", "wert": "333", "alt": ""}]}`.
Ziele: `STEIN.WIKIDATA_ID`, `STEIN.OSM_ID`, `STEIN.VERLEGEDATUM`, `PERSON.WIKIDATA_ID` (Person des Steins).
`alt` ist der Wert, den der Abgleich in der DB gesehen hat; hat er sich inzwischen geändert, wird der Eintrag abgelehnt.
Eine QID, die schon an einem anderen Stein hängt, wird abgelehnt. Jede Änderung landet im Audit-Log.
Antwort: `{uebernommen, ergebnis: [{ok, fehler?}]}`. Bilder übernimmt die Oberfläche über `POST /api/commons-abgleich/stein/{id}`.

### `GET /api/wikidata/akzeptiert`
Liste der akzeptierten Unterschiede mit Stein, Adresse, Begründung, Benutzer und Datum.

### `POST /api/wikidata/akzeptieren`
Body: `{"stein_id": 12, "qid": "Q101", "feld": "P625", "soll": "52.131/11.631", "ist": ["52.1355/11.631"], "begruendung": "…"}`.
`feld` ist der `schluessel` aus dem Feld-Template, `_kandidat` (Kandidat abgelehnt) oder `_objekt` (Objekt nur in Wikidata,
dann `stein_id: null`). Der Eintrag gilt nur, solange beide Werte gleich bleiben. Ein bestehender Eintrag für
Stein/QID/Feld wird ersetzt. Antwort 201 mit dem Eintrag.

### `DELETE /api/wikidata/akzeptiert/{id}`
Hebt die Akzeptanz auf (204).

## Konfiguration

### `GET /api/konfiguration`
Gibt öffentlich zugängliche Konfigurationswerte zurück (kein Login erforderlich).

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "stadt_name": "Magdeburg",
    "wikidata_city_id": "Q1733",
    "map_lat": 52.1317,
    "map_lon": 11.6292
  }
}
```

---

### `GET /api/konfiguration/details` *(nur Admin)*
Alle Konfigurationswerte mit Beschreibung: Array mit `schluessel`, `wert`, `beschreibung`.

### `PUT /api/konfiguration` *(nur Admin)*
Ändert vorhandene Schlüssel. Body: `{ "website_titel": "…", "ueber_html": "…" }`. Leere Werte werden zu `NULL`.

**Fehler:** `422` – keine Werte oder unbekannte Schlüssel

Für die Website relevante Schlüssel: `website_titel`, `website_untertitel`, `bildnachweis_eigen`, `bildnachweis_eigen_lizenz`,
`bildnachweis_eigen_lizenz_url`, `biografie_quelle_standard`, `startseite_ortfoto_id`, `ueber_html`, `impressum_html`, `datenschutz_html`.

---

## Website (Verwaltung)

Alle Endpunkte erfordern Login.

### `GET /api/website/pruefliste`
Prüflisten für die öffentliche Website: `bilder_ohne_lizenz`, `links_defekt`, `dokumente_ohne_text`, `steine_ohne_raster`,
`biografie_ohne_quelle` (jeweils Arrays) und `hinweise_neu` (Anzahl).

### `GET /api/website/lizenzen`
Commons-Fotos (Steine und Verlegeort-Fotos) ohne gespeicherte Lizenzdaten: Array mit `typ` (`stein`|`ortfoto`), `id`, `datei`.

### `POST /api/website/lizenzen`
Lädt Urheber und Lizenz bei Wikimedia Commons nach. Body: `{ "eintraege": [{ "typ": "stein", "id": 12 }, …] }`, höchstens 50 je Aufruf.
Eigene Dateien werden als eigene Fotos markiert.

**Antwort `200`:** Array je Eintrag mit `typ`, `id`, `ergebnis` (`aktualisiert`, `eigen`, `ohne_lizenz`, `nicht_gefunden`).

**Fehler:** `422` – keine oder zu viele Einträge · `502`/`503` – Commons nicht erreichbar oder drosselt

### `GET|POST /api/website/quellen` · `PUT|DELETE /api/website/quellen/{id}`
Anzeigenamen für Dokumentquellen je Domain. Felder: `domain` (eindeutig), `anzeigename` (Pflicht), `url`, `nutzungshinweis`.

**Fehler:** `409` – Domain schon vorhanden · `422` – Pflichtfeld fehlt oder URL ungültig · `404` – nicht gefunden

### `GET /api/website/hinweise?status=neu|erledigt`
Über das Formular der Website eingegangene Hinweise, neueste zuerst.

### `PUT /api/website/hinweise/{id}`
Body: `{ "status": "erledigt" }` bzw. `"neu"`.

### `GET /api/website/bilder`
Bildauswahl für die Website: `startbild_id`, `stadtteile` (je `id`, `name`, `website_foto_id` = gewählt, `automatisch_foto_id`)
und `fotos` (alle Verlegeort-Fotos, die die Website zeigen darf, mit `ort`, `stadtteil_id`, `typ`, `hauptbild`).

### `PUT /api/website/startbild` *(nur Admin)*
Body: `{ "foto_id": 14 }` oder `{ "foto_id": null }` (kein Startbild). Setzt `konfiguration.startseite_ortfoto_id`.

### `PUT /api/website/stadtteile/{id}/foto` *(nur Admin)*
Body: `{ "foto_id": 14 }` oder `{ "foto_id": null }` (wieder automatisch). Das Foto muss zu einem Verlegeort im Stadtteil gehören.

**Fehler (beide):** `422` – Foto nicht zeigbar (keine Lizenz, kein freigegebener Stein am Ort) oder nicht im Stadtteil · `404` – Stadtteil nicht gefunden

### `GET /api/website/qrcode/{id}`
QR-Code (SVG, Download) mit der Adresse `{website_url}/ort/{id}` des Verlegeorts.

**Fehler:** `404` – Verlegeort nicht gefunden · `500` – keine Website-Adresse ermittelbar

---

## Bilder & Speicher

### `GET /api/bilder/{stein|ortfoto|zuschnitt}/{id}/{320|800|1600|original}`
Vorschaubild (WebP, Breite in px) bzw. Original eines Fotos für die Verwaltung; angemeldet. Liegt das Vollbild nicht
(mehr) lokal, kommt die Variante von Commons. `?v=<pfad>` dient nur der Versionierung im Browser-Cache.
Das Original wird mit neutralem Dateinamen (`typ_id.ext`) ausgeliefert; `/uploads/` ist nicht direkt erreichbar.

### `POST /api/verlegeort-fotos/{id}/arbeitskopie`
Holt das Vollbild eines Fotos, das nur auf Commons liegt (oder dessen Datei fehlt), in voller Auflösung zurück; angemeldet.
Lizenzdaten werden nur ergänzt, Zuschnitt-Rahmen bleiben (gleiche Pixel). Der Download wird gegen den SHA-1 von Commons geprüft
(sonst 502) und als `commons_sha1` gemerkt; die Löschfrist beginnt neu. Antwort: Foto + `datei_vorhanden`, `hinweis` (gesetzt,
wenn die Commons-Datei vom zuvor gemerkten SHA-1 abweicht – Rahmen prüfen).

### `GET /api/speicher[?neu=1]` *(nur Admin)*
Übersicht über den belegten Speicher (Bereiche, Herkunft und Status der Fotos, Mehrfachbezüge, Stadtteile, Dokumente/Spiegel,
größte Dateien, verwaiste/fehlende Dateien) und `verlauf` (ein Messpunkt je Tag). 10 Minuten zwischengespeichert, `neu=1` rechnet neu.

### `GET /api/speicher/vollbilder` *(nur Admin)*
Probelauf „Vollbilder löschen“, ändert nichts. Eine Datei ist löschbar, wenn jeder Datensatz (Verlegeort-Foto, Steinfoto), der auf sie
verweist, einen Commons-Link hat, Commons denselben SHA-1 meldet, die letzte Benutzung länger als `vollbild_frist_tage`
(Konfiguration, Standard 30) zurückliegt und kein Zuschnitt des Fotos ohne Stein ist.
Antwort: `frist_tage`, `grenze`, `loeschbar` [`pfad`, `bytes`, `sha1`, `datensaetze`], `loeschbar_bytes`,
`behalten` [`pfad`, `bytes`, `datensaetze`, `gruende` [`code`, `text`]], `gruende` (je Code Anzahl/Bytes), `ohne_commons` (Anzahl/Bytes).

### `POST /api/speicher/vollbilder/loeschen` *(nur Admin)*
`{"pfade": ["2026/12/…jpg", …]}` – prüft jede Datei erneut (Commons frisch abgefragt), löscht die Datei und setzt an allen
Datensätzen `foto_pfad = NULL`, `commons_sha1`, `commons_geprueft_am`, `vollbild_entfernt_am` (Audit-Log je Datensatz).
Antwort: `geloescht`, `bytes`, `uebersprungen` [`pfad`, `gruende`]. 422 ohne Auswahl.

### `POST /api/speicher/taeglich` *(nur Admin)*
Täglicher Lauf ohne Cron; die Verwaltung ruft ihn im Hintergrund auf, sobald ein Admin sie öffnet. Wirkt höchstens einmal je Tag
(`{"gelaufen": false, "grund": "heute schon erledigt"}`). Bei `vollbild_auto = 1` (Standard) werden bis zu 50 löschbare Vollbilder
nach obiger Regel gelöscht, danach wird der Messpunkt des Tages geschrieben. War Commons nicht erreichbar, bleibt der Tag offen.
Das Ergebnis steht in `GET /api/speicher` unter `taeglich`.

### `GET /api/speicher/spiegel` · `POST /api/speicher/spiegel/loeschen` *(nur Admin)*
Doppelte Spiegelkopien der Dokumente: Je Dokument werden die Kopien (`dok_<id>_<Datum>`) nach Inhalt gruppiert; je Gruppe bleibt
die Kopie aus `spiegel_pfad`, sonst die jüngste. Frühere Fassungen mit anderem Inhalt bleiben. Probelauf: `loeschbar`
[`datei`, `bytes`, `bleibt`, `aktuell`, `dokument`], `loeschbar_bytes`, `dokumente`, `fassungen`. Löschen mit
`{"dateien": [...]}` prüft erneut; Antwort `geloescht`, `bytes`, `uebersprungen`. 422 ohne Auswahl.

## Rollen & Berechtigungen

| Endpunkt | editor | admin |
|---|---|---|
| `GET` alle Ressourcen | ✅ | ✅ |
| `POST` (anlegen) | ✅ | ✅ |
| `PUT` (aktualisieren) | ✅ | ✅ |
| `DELETE` Personen/Verlegeorte/Stolpersteine | ❌ | ✅ |
| `DELETE` Dokumente | ✅ | ✅ |
| Import | ✅ | ✅ |
| Export (Wikitext erzeugen, Diff) | ❌ | ✅ |
| Templates lesen/bearbeiten | ❌ | ✅ |

---

## Öffentliche Endpunkte

Kein Login erforderlich. Liefern ausschließlich Daten mit `status = 'freigegeben'`.

---

### `GET /api/public/statistiken`
Aggregatzahlen. `steine` zählt alle freigegebenen Einträge (auch Gedenkeinträge ohne Stein), `biografien` die Personen mit verlinkter Biografie.

**Antwort `200`:**
```json
{
  "success": true,
  "data": {
    "steine": 512,
    "personen": 498,
    "strassen": 87,
    "stadtteile": 23,
    "verlegeorte": 180,
    "biografien": 478,
    "erste_verlegung": "2007-03-18",
    "letzte_verlegung": "2024-09-27"
  }
}
```

---

### `GET /api/public/stolpersteine`
Liste aller freigegebenen Stolpersteine für Karte und Listenansicht.

**Antwort `200`:** Array mit `id`, `nachname`, `vorname`, `geburtsname`, `geburtsdatum`, `sterbedatum`, `geburtsdatum_genauigkeit`, `sterbedatum_genauigkeit`, `strasse`, `hausnummer`, `stadtteil`, `lat`, `lon`, `foto_pfad`, `foto_eigenes`, `wikimedia_commons`, `zustand`.

---

### `GET /api/public/stolpersteine/{id}`
Detaildaten eines einzelnen freigegebenen Stolpersteins.

Zusätzliche Felder gegenüber der Liste: `biografie_kurz`, `person_wikipedia`, `wikidata_id_person`, `plz`, `foto_lizenz_autor`, `foto_lizenz_name`, `foto_lizenz_url`, `wikidata_id_stein`, `biografie_dok_url`, `biografie_dok_titel`, `biografie_dok_dateiname`, `biografie_dok_groesse_bytes`, `biografie_dok_quelle`.

**Fehler:** `404` – nicht gefunden oder nicht freigegeben

---

### `GET /api/public/suche?q=`
Volltext-Suche über freigegebene Stolpersteine (BOOLEAN MODE, max. 100 Treffer).

**Query-Parameter:**

| Parameter | Beschreibung |
|---|---|
| `q` | Suchbegriff |

**Antwort `200`:** Array mit `id`, `nachname`, `vorname`, `strasse`, `hausnummer`, `stadtteil`, `lat`, `lon`, `relevanz` — absteigend nach Relevanz.

**Fehler:** `422` – Suchbegriff fehlt

---

## Öffentliche Website (keine JSON-API)

Die Website (`website/index.php`, Code unter `backend/src/Website/`) rendert ihre Seiten serverseitig und liest direkt über
`OeffentlichRepository`. Für ihre JavaScript-Teile hat sie eigene Routen unter derselben Domain:

| Route | Inhalt |
|---|---|
| `GET /daten/karte.json` | Verlegeorte mit `id`, `lat`, `lon`, Adresse, Anzahl, Link |
| `GET /daten/vorschlaege?q=` | Live-Vorschläge (ab 3 Zeichen, max. 60/min je IP) |
| `POST /daten/naehe` (`lat`, `lon` als Formularfelder) | nächste Verlegeorte mit Entfernung (max. 30/min je IP); POST, damit der Standort nicht in Server-Protokollen steht |
| `GET /bild/{stein\|zuschnitt\|ortfoto}/{id}/{320\|800\|1600}` | Bild, nur freigegeben und mit Lizenz/eigenem Foto |
| `GET /qr/ort/{id}.svg` | QR-Code für die Druckansicht |
| `GET /sitemap.xml`, `/robots.txt` | |
