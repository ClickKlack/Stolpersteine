-- Migration 041: Übersichtstabelle – Zahlen rechtsbündig, Summenzeile unten fixiert
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/041_wikipedia_uebersicht_zahlen_rechts.sql
--
-- Zahlen in Wikipedia-Tabellen stehen üblicherweise rechtsbündig (Hilfe:Tabellen); Wikitext kennt keine
-- Spaltenausrichtung, daher style="text-align:right" an jeder Zahlenzelle:
--   | style="text-align:right" | [[STADTTEIL.ANZAHL_STEINE]]
-- Die Summenzeile wird als |- class="sortbottom" gekennzeichnet, damit sie beim Sortieren unten bleibt,
-- und ist ebenfalls rechtsbündig.
--
-- Die neuen Versionen werden aus der jeweils aktiven Version abgeleitet (REPLACE), damit eigene
-- Anpassungen erhalten bleiben; ältere Versionen aktiv = 0.
-- Idempotent: Ist die aktive Version schon umgestellt, passiert nichts.

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(REPLACE(REPLACE(t.inhalt,
           '| [[STADTTEIL.ANZAHL_STEINE]]',    '| style="text-align:right" | [[STADTTEIL.ANZAHL_STEINE]]'),
           '| [[STADTTEIL.ANZAHL_OHNE_STEIN]]', '| style="text-align:right" | [[STADTTEIL.ANZAHL_OHNE_STEIN]]'),
           '| [[STADTTEIL.ANZAHL_SCHWELLEN]]', '| style="text-align:right" | [[STADTTEIL.ANZAHL_SCHWELLEN]]'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' GROUP BY name) m ON m.name = t.name
WHERE t.zielsystem = 'wikipedia' AND t.name = 'uebersicht_zeile' AND t.aktiv = 1
  AND t.inhalt NOT LIKE '%text-align:right%';

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(REPLACE(REPLACE(REPLACE(t.inhalt,
           '|-\n! Summe',                        '|- class="sortbottom"\n! Summe'),
           '! [[UEBERSICHT.ANZAHL_STEINE]]',    '! style="text-align:right" | [[UEBERSICHT.ANZAHL_STEINE]]'),
           '! [[UEBERSICHT.ANZAHL_OHNE_STEIN]]', '! style="text-align:right" | [[UEBERSICHT.ANZAHL_OHNE_STEIN]]'),
           '! [[UEBERSICHT.ANZAHL_SCHWELLEN]]', '! style="text-align:right" | [[UEBERSICHT.ANZAHL_SCHWELLEN]]'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' GROUP BY name) m ON m.name = t.name
WHERE t.zielsystem = 'wikipedia' AND t.name = 'uebersicht' AND t.aktiv = 1
  AND t.inhalt NOT LIKE '%text-align:right%';

UPDATE templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' GROUP BY name) m ON m.name = t.name
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name IN ('uebersicht', 'uebersicht_zeile') AND t.version < m.mv;
