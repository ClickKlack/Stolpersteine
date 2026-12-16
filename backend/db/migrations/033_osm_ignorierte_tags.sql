-- Migration 033: OSM-Adress-Tags raus, ignorierte Tags
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/033_osm_ignorierte_tags.sql
--
--   * memorial:addr und object:* (street, housenumber, postcode, suburb, city, country) sind in der
--     OSM-Community umstritten: Sie fallen aus den Tag-Templates „tags“ und „tags_schwelle“ heraus
--     (neue Version, ältere aktiv = 0; nur wenn das Ergebnis gültiges JSON ist).
--   * Neues Template „ignorieren“: JSON-Liste von Tag-Namen („*“ als Platzhalter), die der Export nicht
--     verwaltet. Die OSM-Werte dieser Tags bleiben in der .osm-Datei unverändert erhalten und zählen im
--     Abgleich nicht als Unterschied. Vorbelegt mit den oben entfernten Tags, damit sie in OSM bleiben.
-- Idempotent.

-- ----------------------------------------------------------------------------
-- Adress-Tags aus den Tag-Templates entfernen
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem, n.neu, 1, 'migration', 'migration'
FROM templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' GROUP BY name) m ON m.name = t.name
JOIN (
    SELECT id, REGEXP_REPLACE(inhalt, '(?m)^[ \\t]*"(memorial:addr|object:[a-z_]+)"[ \\t]*:[ \\t]*"[^"\\n]*"[ \\t]*,?[ \\t]*\\r?\\n', '') AS neu
    FROM templates
) n ON n.id = t.id
WHERE t.zielsystem = 'osm' AND t.name IN ('tags', 'tags_schwelle') AND t.aktiv = 1
  AND n.neu <> t.inhalt
  AND JSON_VALID(n.neu);

UPDATE templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' GROUP BY name) m ON m.name = t.name
SET t.aktiv = 0
WHERE t.zielsystem = 'osm' AND t.name IN ('tags', 'tags_schwelle') AND t.version < m.mv;

-- ----------------------------------------------------------------------------
-- Ignorierte Tags
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'ignorieren', 1, 'osm', '[
  "memorial:addr",
  "object:*"
]', 1, 'migration', 'migration'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM templates WHERE zielsystem = 'osm' AND name = 'ignorieren');
