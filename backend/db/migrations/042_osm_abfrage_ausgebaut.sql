-- Migration 042: Overpass-Abfrage lädt auch vorübergehend ausgebaute Steine und Schwellen
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/042_osm_abfrage_ausgebaut.sql
--
--   * Ausgebaute Steine (Zustand „stein_fehlend“, z. B. wegen einer Baustelle) tragen in OSM
--     disused:memorial=stolperstein statt memorial=stolperstein. Die bisherige Abfrage fand diese
--     Knoten nicht, der Abgleich meldete sie als „fehlend“.
--   * Neu: Vereinigung aus memorial und disused:memorial.
--   * Neue Version per REPLACE aus der aktiven, ältere aktiv = 0. Nur wenn die alte Zeile noch drinsteht.
-- Idempotent.

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(t.inhalt,
               'node(area.a)["memorial"~"^stolper(stein|schwelle)$"];',
               '(\n  node(area.a)["memorial"~"^stolper(stein|schwelle)$"];\n  node(area.a)["disused:memorial"~"^stolper(stein|schwelle)$"];\n);'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' AND name = 'abfrage') m
WHERE t.zielsystem = 'osm' AND t.name = 'abfrage' AND t.aktiv = 1
  AND t.inhalt LIKE '%node(area.a)["memorial"~"^stolper(stein|schwelle)$"];%'
  AND t.inhalt NOT LIKE '%disused:memorial%';

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' AND name = 'abfrage') m
SET t.aktiv = 0
WHERE t.zielsystem = 'osm' AND t.name = 'abfrage' AND t.version < m.mv;
