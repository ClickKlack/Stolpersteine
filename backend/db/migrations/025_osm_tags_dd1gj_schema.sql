-- Migration 025: OSM-Tags-Template erweitert (Schema wie bei aktuellen Stolperstein-Bearbeitungen,
-- z. B. Konstanz/Gengenbach): memorial:addr, object:suburb, object:country, sorting_name,
-- person:date_of_birth / person:date_of_death (ISO nach Genauigkeit).
-- inscription wieder fortlaufend mit Leerzeichen statt „|“ (wie bisher in OSM Magdeburg).
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/025_osm_tags_dd1gj_schema.sql
--
-- Wie beim Speichern in der App (TemplateRepository::update) wird eine neue
-- Version angelegt und alle älteren Versionen werden deaktiviert.
-- Idempotent: Ist der Inhalt bereits aktiv, passiert nichts.

SET @inhalt = '{
  "historic": "memorial",
  "memorial": "stolperstein",
  "name": "[[PERSON.NAME_OSM]]",
  "sorting_name": "[[PERSON.SORTIERNAME]]",
  "inscription": "[[STEIN.INSCHRIFT_OSM]]",
  "person:date_of_birth": "[[PERSON.GEBURTSDATUM_ISO]]",
  "person:date_of_death": "[[PERSON.STERBEDATUM_ISO]]",
  "start_date": "[[STEIN.VERLEGEDATUM_ISO]]",
  "wikidata": "[[STEIN.WIKIDATA_ID]]",
  "subject:wikidata": "[[PERSON.WIKIDATA_ID]]",
  "image": "[[STEIN.WIKIMEDIA_COMMONS_URL]]",
  "wikimedia_commons": "File:[[STEIN.WIKIMEDIA_COMMONS]]",
  "memorial:addr": "[[ORT.ADRESSE_KURZ]]",
  "object:street": "[[ORT.STRASSE]]",
  "object:housenumber": "[[ORT.HAUSNUMMER]]",
  "object:postcode": "[[ORT.PLZ]]",
  "object:suburb": "[[ORT.STADTTEIL]]",
  "object:city": "[[ORT.STADT]]",
  "object:country": "DE",
  "network": "Stolpersteine [[ORT.STADT]]",
  "website": "[[DOK.URL]]"
}';

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'tags', m.mv + 1, 'osm', @inhalt, 1, 'migration', 'migration'
FROM (SELECT COALESCE(MAX(version), 0) AS mv FROM templates
      WHERE zielsystem = 'osm' AND name = 'tags') AS m
WHERE NOT EXISTS (
      SELECT 1 FROM (SELECT inhalt FROM templates
                     WHERE zielsystem = 'osm' AND name = 'tags' AND aktiv = 1) AS a
      WHERE a.inhalt = @inhalt
  );

-- Ältere Versionen deaktivieren (nur die höchste Version bleibt aktiv)
UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates
      WHERE zielsystem = 'osm' AND name = 'tags') m
SET t.aktiv = 0
WHERE t.zielsystem = 'osm' AND t.name = 'tags' AND t.version < m.mv;
