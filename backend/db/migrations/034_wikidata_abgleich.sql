-- Migration 034: Wikidata-Abgleich (Export → Wikidata)
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/034_wikidata_abgleich.sql
--
--   * templates.zielsystem um „wikidata“ erweitern. Die Template-Namen sind tabellenweit eindeutig
--     (UNIQUE name, version) und tragen deshalb den Vorsatz „wikidata_“.
--   * stadtteile.wikidata_liste: QID des Listenobjekts der Wikipedia-Stolpersteinliste (für P361),
--     vorbelegt aus wikidata_abgleich.md (Stand 15.12.2026, Zuordnung über das Lemma).
--   * wikidata_akzeptiert: bewusst akzeptierte Unterschiede. Gebunden an die Werte beider Seiten –
--     ändert sich einer, meldet der Abgleich den Unterschied wieder.
--   * Templates „wikidata_felder“ (Steine), „wikidata_felder_schwelle“ (Stolperschwellen):
--     JSON-Liste der Eigenschaften mit Soll-Wert (Platzhalter wie im OSM-Export), Führung und Vergleich.
--     „wikidata_abfrage“: SPARQL für alle Stein-Objekte der Stadt.
-- Idempotent.

ALTER TABLE templates
    MODIFY zielsystem ENUM('wikipedia', 'osm', 'wikidata', 'json', 'csv') NOT NULL;

ALTER TABLE stadtteile
    ADD COLUMN IF NOT EXISTS wikidata_liste VARCHAR(50) NULL
        COMMENT 'Wikidata-QID der Stolpersteinliste des Stadtteils (P361 am Stein-Objekt)'
        AFTER wikipedia_stolpersteine;

UPDATE stadtteile s
JOIN (
    SELECT 'Alte Neustadt' AS teil, 'Q88065913' AS qid UNION ALL
    SELECT 'Altstadt',         'Q88065897'  UNION ALL
    SELECT 'Brückfeld',        'Q88065946'  UNION ALL
    SELECT 'Buckau',           'Q88065963'  UNION ALL
    SELECT 'Cracau',           'Q88065977'  UNION ALL
    SELECT 'Fermersleben',     'Q88065998'  UNION ALL
    SELECT 'Herrenkrug',       'Q142554986' UNION ALL
    SELECT 'Leipziger Straße', 'Q88066020'  UNION ALL
    SELECT 'Neue Neustadt',    'Q88066037'  UNION ALL
    SELECT 'Nordwest',         'Q88066053'  UNION ALL
    SELECT 'Ottersleben',      'Q88066073'  UNION ALL
    SELECT 'Reform',           'Q104559484' UNION ALL
    SELECT 'Rothensee',        'Q88066086'  UNION ALL
    SELECT 'Stadtfeld Ost',    'Q88066102'  UNION ALL
    SELECT 'Stadtfeld West',   'Q112484451' UNION ALL
    SELECT 'Sudenburg',        'Q88066123'  UNION ALL
    SELECT 'Werder',           'Q88066141'
) l ON s.wikipedia_stolpersteine = CONCAT('Liste der Stolpersteine in Magdeburg-', l.teil)
SET s.wikidata_liste = l.qid
WHERE s.wikidata_liste IS NULL;

CREATE TABLE IF NOT EXISTS wikidata_akzeptiert (
    id                  INT             NOT NULL AUTO_INCREMENT,
    stolperstein_id     INT             NULL COMMENT 'NULL bei Objekten, die nur in Wikidata stehen',
    qid                 VARCHAR(50)     NOT NULL DEFAULT '' COMMENT 'leer bei Steinen ohne Objekt',
    feld                VARCHAR(100)    NOT NULL COMMENT 'Schlüssel aus dem Feld-Template oder _objekt / _anlage',
    wert_db             TEXT            NULL,
    wert_wikidata       TEXT            NULL,
    begruendung         VARCHAR(500)    NULL,
    erstellt_am         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von        VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wd_akzeptiert (stolperstein_id, qid, feld),
    INDEX idx_wd_akzeptiert_qid (qid),
    CONSTRAINT fk_wd_akzeptiert_stein FOREIGN KEY (stolperstein_id) REFERENCES stolpersteine(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Feld-Template Steine
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'wikidata_felder', 1, 'wikidata', '[
  {"schluessel": "Dde", "feld": "Dde", "name": "Beschreibung (de)", "typ": "beschreibung", "wert": "Stolperstein in [[ORT.STADT_STADTTEIL]][[STEIN.ORTSZUSATZ]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Den", "feld": "Den", "name": "Beschreibung (en)", "typ": "beschreibung", "wert": "Stolperstein in [[ORT.STADT_STADTTEIL]][[STEIN.ORTSZUSATZ]], Germany", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Dfr", "feld": "Dfr", "name": "Beschreibung (fr)", "typ": "beschreibung", "wert": "Stolperstein à Magdebourg-[[ORT.STADTTEIL]][[STEIN.ORTSZUSATZ]], Allemagne", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Lde", "feld": "Lde", "name": "Label (de)", "typ": "label", "wert": "Stolperstein für [[PERSON.NAME_OSM]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Len", "feld": "Len", "name": "Label (en)", "typ": "label", "wert": "Stolperstein dedicated to [[PERSON.NAME_OSM]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Lfr", "feld": "Lfr", "name": "Label (fr)", "typ": "label", "wert": "Stolperstein à la mémoire de [[PERSON.NAME_OSM]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Ade_geburtsname", "feld": "Ade", "name": "Alias (de): Geburtsname", "typ": "alias", "wert": "Stolperstein für [[PERSON.NAME_GEBURT]]", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P31", "feld": "P31", "name": "ist ein(e)", "typ": "item", "wert": "Q26703203", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P17", "feld": "P17", "name": "Staat", "typ": "item", "wert": "Q183", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P131", "feld": "P131", "name": "Verwaltungseinheit (Stadtteil)", "typ": "item", "wert": "[[ORT.STADTTEIL_WIKIDATA]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P361_projekt", "feld": "P361", "name": "Teil von: Stolpersteine-Projekt", "typ": "item", "wert": "Q314003", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P361_liste", "feld": "P361", "name": "Teil von: Stadtteilliste", "typ": "item", "wert": "[[ORT.STADTTEIL_LISTE_WIKIDATA]]", "fuehrend": "db", "modus": "menge", "menge": "listen", "anlage": true},
  {"schluessel": "P973_liste", "feld": "P973", "name": "beschrieben in URL: Wikipedia-Liste", "typ": "url", "wert": "https://de.wikipedia.org/wiki/[[ORT.STADTTEIL_LISTE_URL]]", "fuehrend": "db", "modus": "menge", "muster": "^https?://de\\\\.wikipedia\\\\.org/wiki/Liste_der_Stolpersteine_in_", "anlage": true},
  {"schluessel": "P170", "feld": "P170", "name": "Urheber", "typ": "item", "wert": "Q195796", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P186", "feld": "P186", "name": "Material", "typ": "item", "wert": "Q39782", "fuehrend": "anlage", "anlage": true},
  {"schluessel": "P1476", "feld": "P1476", "name": "Titel", "typ": "monotext", "sprache": "de", "wert": "Stolperstein für [[PERSON.NAME_OSM]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P1684", "feld": "P1684", "name": "Inschrift", "typ": "monotext", "sprache": "de", "wert": "[[STEIN.INSCHRIFT_OSM]]", "fuehrend": "pruefen", "modus": "ersetzen", "vergleich": "inschrift", "uebernahme": "STEIN.INSCHRIFT", "anlage": true},
  {"schluessel": "P625", "feld": "P625", "name": "Koordinaten", "typ": "koordinate", "wert": "[[STEIN.LAT]]/[[STEIN.LON]]", "fuehrend": "db", "modus": "ersetzen", "toleranz_m": 5, "anlage": true},
  {"schluessel": "P6375", "feld": "P6375", "name": "Anschrift", "typ": "monotext", "sprache": "de", "wert": "[[ORT.STRASSE]] [[ORT.HAUSNUMMER]]", "qualifikatoren": [{"feld": "P281", "typ": "string", "wert": "[[ORT.PLZ]]"}], "fuehrend": "pruefen", "modus": "ersetzen", "vergleich": "adresse", "anlage": true},
  {"schluessel": "P2795", "feld": "P2795", "name": "Wegbeschreibung", "typ": "monotext", "sprache": "de", "wert": "[[ORT.BESCHREIBUNG]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P571", "feld": "P571", "name": "Gründungsdatum (Verlegung gehört in P793/P585)", "typ": "string", "fuehrend": "db", "modus": "entfernen", "anlage": false},
  {"schluessel": "P281", "feld": "P281", "name": "Postleitzahl", "typ": "string", "wert": "[[ORT.PLZ]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P669", "feld": "P669", "name": "Straße", "typ": "item", "wert": "[[ORT.STRASSE_WIKIDATA]]", "qualifikatoren": [{"feld": "P670", "typ": "string", "wert": "[[ORT.HAUSNUMMER]]"}], "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P793", "feld": "P793", "name": "Verlegung (Einweihungsfeier)", "typ": "item", "wert": "Q3010369", "qualifikatoren": [{"feld": "P585", "typ": "datum", "wert": "[[STEIN.VERLEGEDATUM_ISO]]"}], "fuehrend": "db", "modus": "enthaelt", "uebernahme": "STEIN.VERLEGEDATUM", "anlage": true},
  {"schluessel": "P18", "feld": "P18", "name": "Bild", "typ": "commons", "wert": "[[STEIN.WIKIMEDIA_COMMONS]]", "fuehrend": "pruefen", "modus": "ersetzen", "uebernahme": "STEIN.WIKIMEDIA_COMMONS", "anlage": true},
  {"schluessel": "P11693", "feld": "P11693", "name": "OSM-Knoten", "typ": "string", "wert": "[[STEIN.OSM_ID]]", "fuehrend": "pruefen", "modus": "ersetzen", "uebernahme": "STEIN.OSM_ID", "anlage": true},
  {"schluessel": "P547", "feld": "P547", "name": "erinnert an", "typ": "item", "wert": "[[PERSON.WIKIDATA_ID]]", "fuehrend": "db", "modus": "ersetzen", "uebernahme": "PERSON.WIKIDATA_ID", "anlage": true}
]', 1, 'migration', 'migration'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM templates WHERE name = 'wikidata_felder');

-- ----------------------------------------------------------------------------
-- Feld-Template Stolperschwellen (keine Person, eigene Klasse Q43638585)
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'wikidata_felder_schwelle', 1, 'wikidata', '[
  {"schluessel": "Dde", "feld": "Dde", "name": "Beschreibung (de)", "typ": "beschreibung", "wert": "Stolperschwelle in [[ORT.STADT_STADTTEIL]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Den", "feld": "Den", "name": "Beschreibung (en)", "typ": "beschreibung", "wert": "Stolperschwelle in [[ORT.STADT_STADTTEIL]], Germany", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Dfr", "feld": "Dfr", "name": "Beschreibung (fr)", "typ": "beschreibung", "wert": "Stolperschwelle à Magdebourg-[[ORT.STADTTEIL]], Allemagne", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Lde", "feld": "Lde", "name": "Label (de)", "typ": "label", "wert": "Stolperschwelle [[SCHWELLE.BEZEICHNUNG]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Len", "feld": "Len", "name": "Label (en)", "typ": "label", "wert": "Stolperschwelle [[SCHWELLE.BEZEICHNUNG]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "Lfr", "feld": "Lfr", "name": "Label (fr)", "typ": "label", "wert": "Stolperschwelle [[SCHWELLE.BEZEICHNUNG]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P31", "feld": "P31", "name": "ist ein(e)", "typ": "item", "wert": "Q43638585", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P17", "feld": "P17", "name": "Staat", "typ": "item", "wert": "Q183", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P131", "feld": "P131", "name": "Verwaltungseinheit (Stadtteil)", "typ": "item", "wert": "[[ORT.STADTTEIL_WIKIDATA]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P361_projekt", "feld": "P361", "name": "Teil von: Stolpersteine-Projekt", "typ": "item", "wert": "Q314003", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P361_liste", "feld": "P361", "name": "Teil von: Stadtteilliste", "typ": "item", "wert": "[[ORT.STADTTEIL_LISTE_WIKIDATA]]", "fuehrend": "db", "modus": "menge", "menge": "listen", "anlage": true},
  {"schluessel": "P973_liste", "feld": "P973", "name": "beschrieben in URL: Wikipedia-Liste", "typ": "url", "wert": "https://de.wikipedia.org/wiki/[[ORT.STADTTEIL_LISTE_URL]]", "fuehrend": "db", "modus": "menge", "muster": "^https?://de\\\\.wikipedia\\\\.org/wiki/Liste_der_Stolpersteine_in_", "anlage": true},
  {"schluessel": "P170", "feld": "P170", "name": "Urheber", "typ": "item", "wert": "Q195796", "fuehrend": "db", "modus": "enthaelt", "anlage": true},
  {"schluessel": "P1684", "feld": "P1684", "name": "Inschrift", "typ": "monotext", "sprache": "de", "wert": "[[STEIN.INSCHRIFT_OSM]]", "fuehrend": "pruefen", "modus": "ersetzen", "vergleich": "inschrift", "uebernahme": "STEIN.INSCHRIFT", "anlage": true},
  {"schluessel": "P625", "feld": "P625", "name": "Koordinaten", "typ": "koordinate", "wert": "[[STEIN.LAT]]/[[STEIN.LON]]", "fuehrend": "db", "modus": "ersetzen", "toleranz_m": 5, "anlage": true},
  {"schluessel": "P6375", "feld": "P6375", "name": "Anschrift", "typ": "monotext", "sprache": "de", "wert": "[[ORT.STRASSE]] [[ORT.HAUSNUMMER]]", "qualifikatoren": [{"feld": "P281", "typ": "string", "wert": "[[ORT.PLZ]]"}], "fuehrend": "pruefen", "modus": "ersetzen", "vergleich": "adresse", "anlage": true},
  {"schluessel": "P2795", "feld": "P2795", "name": "Wegbeschreibung", "typ": "monotext", "sprache": "de", "wert": "[[ORT.BESCHREIBUNG]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P571", "feld": "P571", "name": "Gründungsdatum (Verlegung gehört in P793/P585)", "typ": "string", "fuehrend": "db", "modus": "entfernen", "anlage": false},
  {"schluessel": "P281", "feld": "P281", "name": "Postleitzahl", "typ": "string", "wert": "[[ORT.PLZ]]", "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P669", "feld": "P669", "name": "Straße", "typ": "item", "wert": "[[ORT.STRASSE_WIKIDATA]]", "qualifikatoren": [{"feld": "P670", "typ": "string", "wert": "[[ORT.HAUSNUMMER]]"}], "fuehrend": "db", "modus": "ersetzen", "anlage": true},
  {"schluessel": "P793", "feld": "P793", "name": "Verlegung (Einweihungsfeier)", "typ": "item", "wert": "Q3010369", "qualifikatoren": [{"feld": "P585", "typ": "datum", "wert": "[[STEIN.VERLEGEDATUM_ISO]]"}], "fuehrend": "db", "modus": "enthaelt", "uebernahme": "STEIN.VERLEGEDATUM", "anlage": true},
  {"schluessel": "P18", "feld": "P18", "name": "Bild", "typ": "commons", "wert": "[[STEIN.WIKIMEDIA_COMMONS]]", "fuehrend": "pruefen", "modus": "ersetzen", "uebernahme": "STEIN.WIKIMEDIA_COMMONS", "anlage": true},
  {"schluessel": "P11693", "feld": "P11693", "name": "OSM-Knoten", "typ": "string", "wert": "[[STEIN.OSM_ID]]", "fuehrend": "pruefen", "modus": "ersetzen", "uebernahme": "STEIN.OSM_ID", "anlage": true}
]', 1, 'migration', 'migration'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM templates WHERE name = 'wikidata_felder_schwelle');

-- ----------------------------------------------------------------------------
-- SPARQL: alle Stein-/Schwellen-Objekte der Stadt
--   1. über P131 (Stadtteil → Stadt) oder P276 in der Stadt
--   2. im Umkreis von 15 km ohne jede P131-Angabe (sonst fielen Objekte ohne Verwaltungseinheit heraus)
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'wikidata_abfrage', 1, 'wikidata', 'SELECT DISTINCT ?item WHERE {
  VALUES ?klasse { wd:Q26703203 wd:Q43638585 }
  {
    ?item wdt:P31 ?klasse ; wdt:P131/wdt:P131* wd:[[STADT.WIKIDATA]] .
  } UNION {
    ?item wdt:P31 ?klasse ; wdt:P276/wdt:P131* wd:[[STADT.WIKIDATA]] .
  } UNION {
    wd:[[STADT.WIKIDATA]] wdt:P625 ?mitte .
    SERVICE wikibase:around {
      ?item wdt:P625 ?ort .
      bd:serviceParam wikibase:center ?mitte ; wikibase:radius "15" .
    }
    ?item wdt:P31 ?klasse .
    FILTER NOT EXISTS { ?item wdt:P131 [] }
  }
}', 1, 'migration', 'migration'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM templates WHERE name = 'wikidata_abfrage');
