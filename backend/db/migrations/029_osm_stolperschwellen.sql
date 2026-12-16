-- Migration 029: Stolperschwellen im OSM-Export
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/029_osm_stolperschwellen.sql
--
-- Stolperschwellen werden in OSM als memorial=stolperschwelle erfasst (OSM-Wiki „DE:Stolpersteine“, taginfo).
--   * Neues Tag-Template „tags_schwelle“: wie „tags“, aber name = Bezeichnung, ohne person:* und
--     subject:wikidata (die Schwelle erinnert an eine Gruppe, nicht an eine Person); subject:wikipedia
--     verweist auf den Artikel zur Institution, falls gepflegt.
--   * Die Overpass-Abfrage holt beide Werte: aus ["memorial"="stolperstein"] wird
--     ["memorial"~"^stolper(stein|schwelle)$"] – abgeleitet aus der aktiven Version (REPLACE),
--     damit eigene Anpassungen erhalten bleiben; neue Version, ältere aktiv = 0.
-- Idempotent.

-- ----------------------------------------------------------------------------
-- Tag-Template für Stolperschwellen
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'tags_schwelle', 1, 'osm', '{
  "historic": "memorial",
  "memorial": "stolperschwelle",
  "name": "[[SCHWELLE.BEZEICHNUNG]]",
  "inscription": "[[STEIN.INSCHRIFT_OSM]]",
  "start_date": "[[STEIN.VERLEGEDATUM_ISO]]",
  "wikidata": "[[STEIN.WIKIDATA_ID]]",
  "subject:wikipedia": "de:[[SCHWELLE.WIKIPEDIA_NAME]]",
  "image": "[[STEIN.WIKIMEDIA_COMMONS_URL]]",
  "wikimedia_commons": "File:[[STEIN.WIKIMEDIA_COMMONS]]",
  "memorial:addr": "[[ORT.ADRESSE_KURZ]]",
  "object:street": "[[ORT.STRASSE]]",
  "object:housenumber": "[[ORT.HAUSNUMMER]]",
  "object:postcode": "[[ORT.PLZ]]",
  "object:suburb": "[[ORT.STADTTEIL]]",
  "object:city": "[[ORT.STADT]]",
  "object:country": "DE",
  "network": "Stolpersteine [[ORT.STADT]]"
}', 1, 'migration', 'migration'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM templates WHERE zielsystem = 'osm' AND name = 'tags_schwelle');

-- ----------------------------------------------------------------------------
-- Overpass-Abfrage: Steine und Schwellen
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(t.inhalt, '["memorial"="stolperstein"]', '["memorial"~"^stolper(stein|schwelle)$"]'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' AND name = 'abfrage') m
WHERE t.zielsystem = 'osm' AND t.name = 'abfrage' AND t.aktiv = 1
  AND t.inhalt LIKE '%["memorial"="stolperstein"]%';

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' AND name = 'abfrage') m
SET t.aktiv = 0
WHERE t.zielsystem = 'osm' AND t.name = 'abfrage' AND t.version < m.mv;
