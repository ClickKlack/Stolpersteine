-- Migration 036: OSM-Tag subject:wikipedia für Steine von Personen mit Wikipedia-Artikel
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/036_osm_subject_wikipedia.sql
--
--   * Neue Version des Tag-Templates „tags“ (Steine) mit
--       "subject:wikipedia": "de:[[PERSON.WIKIPEDIA_NAME]]"
--     direkt hinter subject:wikidata. Ohne Artikel ist der Platzhalter leer – dann entsteht kein Tag.
--   * Der Artikel beschreibt die Person, nicht den Stein: deshalb subject:wikipedia, nicht wikipedia.
--   * Ältere Versionen aktiv = 0. Nur wenn das Ergebnis gültiges JSON ist und das Tag noch fehlt.
-- Idempotent.

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem, n.neu, 1, 'migration', 'migration'
FROM templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' GROUP BY name) m ON m.name = t.name
JOIN (
    SELECT id,
           CASE
               -- bevorzugt als eigene Zeile hinter subject:wikidata (Formatierung bleibt erhalten)
               WHEN inhalt REGEXP '"subject:wikidata"[ \\t]*:[ \\t]*"[^"\\n]*",[ \\t]*\\r?\\n'
               THEN REGEXP_REPLACE(inhalt,
                        '("subject:wikidata"[ \\t]*:[ \\t]*"[^"\\n]*",)([ \\t]*\\r?\\n)([ \\t]*)',
                        '\\1\\2\\3"subject:wikipedia": "de:[[PERSON.WIKIPEDIA_NAME]]",\\2\\3')
               ELSE JSON_INSERT(inhalt, '$."subject:wikipedia"', 'de:[[PERSON.WIKIPEDIA_NAME]]')
           END AS neu
    FROM templates
) n ON n.id = t.id
WHERE t.zielsystem = 'osm' AND t.name = 'tags' AND t.aktiv = 1
  AND JSON_VALID(t.inhalt)
  AND JSON_EXTRACT(t.inhalt, '$."subject:wikipedia"') IS NULL
  AND JSON_VALID(n.neu)
  AND JSON_UNQUOTE(JSON_EXTRACT(n.neu, '$."subject:wikipedia"')) = 'de:[[PERSON.WIKIPEDIA_NAME]]';

UPDATE templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'osm' GROUP BY name) m ON m.name = t.name
SET t.aktiv = 0
WHERE t.zielsystem = 'osm' AND t.name = 'tags' AND t.version < m.mv;
