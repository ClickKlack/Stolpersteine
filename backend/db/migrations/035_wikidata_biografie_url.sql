-- Migration 035: Wikidata-Feld-Template – Biografie der Stadt als P973 (beschrieben in URL)
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/035_wikidata_biografie_url.sql
--
-- Neues Feld „P973_biografie“ im Template wikidata_felder (Steine; Schwellen haben keine Person):
--   Wert [[DOK.URL]] = Quell-URL des Biografie-Dokuments der Person (personen.biografie_dokument_id),
--   Qualifikator P407 (Sprache) = Q188 (Deutsch), Modus „enthaelt“ – andere P973-Werte bleiben stehen.
--   Dieselbe Datei in anderer Schreibweise (loadDocument.phtml?FID=37.41474.1 ↔ /PDF/…?ObjSvrID=37&ObjID=41474)
--   gilt als vorhanden (WikidataAbgleichService::url).
--
-- Neue Version aus der aktiven (eigene Änderungen am Template bleiben erhalten), Feld direkt
-- hinter „P973_liste“ (sonst am Ende); ältere Versionen werden deaktiviert.
-- Idempotent: Enthält die aktive Version das Feld schon, passiert nichts.

SET @feld = JSON_OBJECT(
    'schluessel', 'P973_biografie',
    'feld', 'P973',
    'name', 'beschrieben in URL: Biografie der Stadt',
    'typ', 'url',
    'wert', '[[DOK.URL]]',
    'qualifikatoren', JSON_ARRAY(JSON_OBJECT('feld', 'P407', 'typ', 'item', 'wert', 'Q188')),
    'fuehrend', 'db',
    'modus', 'enthaelt',
    'anlage', TRUE
);

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT a.name, m.mv + 1, a.zielsystem,
       JSON_DETAILED(CASE
           WHEN a.pos IS NULL THEN JSON_ARRAY_APPEND(a.inhalt, '$', JSON_EXTRACT(@feld, '$'))
           ELSE JSON_ARRAY_INSERT(a.inhalt, CONCAT('$[', a.pos + 1, ']'), JSON_EXTRACT(@feld, '$'))
       END),
       1, 'migration', 'migration'
FROM (SELECT name, zielsystem, inhalt,
             CAST(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_SEARCH(inhalt, 'one', 'P973_liste', NULL, '$[*].schluessel')), '[0-9]+') AS UNSIGNED) AS pos
      FROM templates
      WHERE zielsystem = 'wikidata' AND name = 'wikidata_felder' AND aktiv = 1
      ORDER BY version DESC LIMIT 1) AS a
JOIN (SELECT COALESCE(MAX(version), 0) AS mv FROM templates
      WHERE zielsystem = 'wikidata' AND name = 'wikidata_felder') AS m
WHERE JSON_SEARCH(a.inhalt, 'one', 'P973_biografie', NULL, '$[*].schluessel') IS NULL;

-- Ältere Versionen deaktivieren (nur die höchste Version bleibt aktiv)
UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates
      WHERE zielsystem = 'wikidata' AND name = 'wikidata_felder') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikidata' AND t.name = 'wikidata_felder' AND t.version < m.mv;
