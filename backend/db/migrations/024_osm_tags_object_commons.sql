-- Migration 024: OSM-Tags-Template nach dem Tagging-Standard für Stolpersteine
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/024_osm_tags_object_commons.sql
--
-- Siehe https://wiki.openstreetmap.org/wiki/DE:Tag:memorial%3Dstolperstein
--   * Adresse des Hauses als object:street/housenumber/postcode/city statt addr:*
--     (ein Stolperstein hat keine eigene Adresse; addr:* machte ihn zum Adresspunkt)
--   * addr:suburb entfällt ersatzlos
--   * wikimedia_commons im Format „File:<Dateiname>“ (das Tag entfällt ohne Foto,
--     weil alle Platzhalter leer sind – siehe ExportService::renderOsmWert)
--   * image weiterhin als Link auf die Commons-Dateiseite (Geschichtskarten zeigen
--     das Foto nur mit image)
--   * inscription mit „|“ als Zeilenumbruch ([[STEIN.INSCHRIFT_OSM]]), siehe
--     https://wiki.openstreetmap.org/wiki/DE:Stolpersteine
--   * name ohne „(geb. …)“ – [[PERSON.NAME_OSM]] liefert Titel Vorname Nachname
--
-- Wie beim Speichern in der App (TemplateRepository::update) wird eine neue
-- Version angelegt und alle älteren Versionen werden deaktiviert.
-- Idempotent: Ist der Inhalt bereits aktiv, passiert nichts.

SET @inhalt = '{
  "historic": "memorial",
  "memorial": "stolperstein",
  "name": "[[PERSON.NAME_OSM]]",
  "inscription": "[[STEIN.INSCHRIFT_OSM]]",
  "start_date": "[[STEIN.VERLEGEDATUM_ISO]]",
  "wikidata": "[[STEIN.WIKIDATA_ID]]",
  "subject:wikidata": "[[PERSON.WIKIDATA_ID]]",
  "image": "[[STEIN.WIKIMEDIA_COMMONS_URL]]",
  "wikimedia_commons": "File:[[STEIN.WIKIMEDIA_COMMONS]]",
  "object:street": "[[ORT.STRASSE]]",
  "object:housenumber": "[[ORT.HAUSNUMMER]]",
  "object:postcode": "[[ORT.PLZ]]",
  "object:city": "[[ORT.STADT]]",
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
