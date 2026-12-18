-- Migration 037: Wikipedia-Export im Block-Format der Vorlage
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/037_wikipedia_blockformat.sql
--
-- Die Stadtteillisten wurden auf Wikipedia (Dezember 2026) in das Block-Format umformatiert, das die
-- TemplateData von {{Stolpersteinliste Tabellenzeile}} vorgeben. Damit ein Upload diese Formatierung
-- nicht zurückdreht, schreibt der Export sie selbst:
--
--   * Zeilen („zeile“, „zeile_schwelle“): Parameter als „|Name = Wert“ am Zeilenanfang,
--       {{Stolpersteinliste Tabellenzeile |Anker        = …
--       |Bild         = …
--       …
--       }}
--     und Bild = [[STEIN.COMMONS_DATEI]] (Dateiname wie auf der Commons-Dateiseite: Leerzeichen statt „_“,
--     Umlaute statt Prozentkodierung) statt des gespeicherten [[STEIN.WIKIMEDIA_COMMONS]].
--   * Seite: {{Internetquelle |url=… |titel=… |hrsg=… |abruf=…}} ohne Leerzeichen nach „|“, und
--     Sortierschlüssel der Kategorien nach Hilfe:Kategorien ohne Umlaute/ß:
--       [[Kategorie:Liste (Stolpersteine in Magdeburg)|[[SEITE.STADTTEIL_SORTIERUNG]]]]  („Bruckfeld“)
--
-- Die neuen Versionen werden aus der jeweils aktiven Version abgeleitet (REPLACE), damit eigene
-- Anpassungen erhalten bleiben; ältere Versionen aktiv = 0.
-- Idempotent: Ist die aktive Version schon umgestellt, passiert nichts.

-- ----------------------------------------------------------------------------
-- Tabellenzeilen (Steine und Schwellen)
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(REPLACE(REPLACE(t.inhalt,
           ' |\n', '\n|'),
           'Tabellenzeile\n|', 'Tabellenzeile |'),
           '[[STEIN.WIKIMEDIA_COMMONS]]', '[[STEIN.COMMONS_DATEI]]'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' GROUP BY name) m ON m.name = t.name
WHERE t.zielsystem = 'wikipedia' AND t.name IN ('zeile', 'zeile_schwelle') AND t.aktiv = 1
  AND t.inhalt LIKE '%Tabellenzeile |\n%';

UPDATE templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' GROUP BY name) m ON m.name = t.name
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name IN ('zeile', 'zeile_schwelle') AND t.version < m.mv;

-- ----------------------------------------------------------------------------
-- Seite: Einzelnachweis {{Internetquelle}}, Sortierschlüssel der Kategorien
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(t.inhalt,
           '|[[SEITE.STADTTEIL]]]]', '|[[SEITE.STADTTEIL_SORTIERUNG]]]]'),
           'Stolpersteine Magdeburg [[SEITE.STADTTEIL]]]]', 'Stolpersteine Magdeburg [[SEITE.STADTTEIL_SORTIERUNG]]]]'),
           '{{Internetquelle | url=', '{{Internetquelle |url='),
           ' | titel=', ' |titel='),
           ' | hrsg=', ' |hrsg='),
           ' | abruf=', ' |abruf='),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'seite') m
WHERE t.zielsystem = 'wikipedia' AND t.name = 'seite' AND t.aktiv = 1
  AND (t.inhalt LIKE '%{{Internetquelle | url=%' OR t.inhalt LIKE '%[[SEITE.STADTTEIL]]]]%');

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'seite') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'seite' AND t.version < m.mv;
