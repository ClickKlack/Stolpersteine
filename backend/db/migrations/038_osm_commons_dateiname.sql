-- Migration 038: OSM-Tag wikimedia_commons als Seitentitel („File:Name mit Leerzeichen.jpg“)
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/038_osm_commons_dateiname.sql
--
--   * Bisher: "wikimedia_commons": "File:[[STEIN.WIKIMEDIA_COMMONS]]" – der Dateiname roh aus der DB,
--     meist in URL-Schreibweise mit Unterstrichen. OSM erwartet den Seitentitel (Leerzeichen, wie iD/JOSM).
--   * Neu: "File:[[STEIN.COMMONS_DATEI]]" (Unterstriche → Leerzeichen, Prozentkodierung aufgelöst,
--     erster Buchstabe groß). „image“ bleibt eine URL mit Unterstrichen.
--   * Betrifft die Tag-Templates „tags“ (Steine) und „tags_schwelle“: neue Version per REPLACE aus der
--     aktiven, ältere aktiv = 0. Nur wenn der alte Platzhalter noch drinsteht und das Ergebnis gültiges JSON ist.
-- Idempotent.

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(t.inhalt, 'File:[[STEIN.WIKIMEDIA_COMMONS]]', 'File:[[STEIN.COMMONS_DATEI]]'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' GROUP BY name) m ON m.name = t.name
WHERE t.zielsystem = 'osm' AND t.name IN ('tags', 'tags_schwelle') AND t.aktiv = 1
  AND t.inhalt LIKE '%File:[[STEIN.WIKIMEDIA\_COMMONS]]%'
  AND JSON_VALID(REPLACE(t.inhalt, 'File:[[STEIN.WIKIMEDIA_COMMONS]]', 'File:[[STEIN.COMMONS_DATEI]]'));

UPDATE templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' GROUP BY name) m ON m.name = t.name
SET t.aktiv = 0
WHERE t.zielsystem = 'osm' AND t.name IN ('tags', 'tags_schwelle') AND t.version < m.mv;
