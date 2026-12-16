-- Migration 028: Stolperschwellen im Wikipedia-Export
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/028_wikipedia_stolperschwellen.sql
--
-- Stolperschwellen stehen in der Stadtteilliste in einem eigenen Abschnitt „Stolperschwellen“
-- mit eigener Tabelle (die Vorlage {{Stolpersteinliste Tabellenzeile}} kennt keinen Typ):
--   [[SEITE.SCHWELLEN]]            → Abschnitt aus dem Template „schwellen_abschnitt“; leer ohne Schwelle
--   [[SEITE.SCHWELLEN_KATEGORIE]]  → Zeilenumbruch + [[Kategorie:Stolperschwellen in Deutschland|…]]; leer ohne Schwelle
-- Ohne Schwellen bleibt die Stadtteilliste damit byte-gleich.
--
-- Übersicht: neue Spalte „Stolperschwellen“ in der Stadtteiltabelle
--   [[STADTTEIL.ANZAHL_SCHWELLEN]]  → Anzahl als Link auf den Abschnitt der Stadtteilliste; leer bei 0
--   [[UEBERSICHT.ANZAHL_SCHWELLEN]] → Summe; leer bei 0
--
-- Die Seiten- und Übersichts-Templates werden aus der jeweils aktiven Version abgeleitet (REPLACE),
-- damit eigene Anpassungen erhalten bleiben; neue Version, ältere aktiv = 0.
-- Idempotent: Enthält die aktive Version den Platzhalter schon, passiert nichts.

-- ----------------------------------------------------------------------------
-- Seite (Stadtteil): Abschnitt nach der Tabelle, Kategorie am Ende
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       CONCAT(REPLACE(t.inhalt, '|}\n\n[[SEITE.WEBLINKS]]', '|}\n\n[[SEITE.SCHWELLEN]][[SEITE.WEBLINKS]]'), '[[SEITE.SCHWELLEN_KATEGORIE]]'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'seite') m
WHERE t.zielsystem = 'wikipedia' AND t.name = 'seite' AND t.aktiv = 1
  AND t.inhalt NOT LIKE '%[[SEITE.SCHWELLEN]]%';

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'seite') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'seite' AND t.version < m.mv;

-- ----------------------------------------------------------------------------
-- Übersicht: Spalte „Stolperschwellen“ (Kopf, Summe) und Tabellenzeile
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(REPLACE(t.inhalt,
           '! Erinnerungen ohne Stein\n[[UEBERSICHT.STADTTEIL_ZEILEN]]',
           '! Erinnerungen ohne Stein\n! Stolperschwellen\n[[UEBERSICHT.STADTTEIL_ZEILEN]]'),
           '! [[UEBERSICHT.ANZAHL_OHNE_STEIN]]\n|}',
           '! [[UEBERSICHT.ANZAHL_OHNE_STEIN]]\n! [[UEBERSICHT.ANZAHL_SCHWELLEN]]\n|}'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'uebersicht') m
WHERE t.zielsystem = 'wikipedia' AND t.name = 'uebersicht' AND t.aktiv = 1
  AND t.inhalt NOT LIKE '%[[UEBERSICHT.ANZAHL_SCHWELLEN]]%';

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'uebersicht') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'uebersicht' AND t.version < m.mv;

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem, CONCAT(t.inhalt, '\n| [[STADTTEIL.ANZAHL_SCHWELLEN]]'), 1, 'migration', 'migration'
FROM templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'uebersicht_zeile') m
WHERE t.zielsystem = 'wikipedia' AND t.name = 'uebersicht_zeile' AND t.aktiv = 1
  AND t.inhalt NOT LIKE '%[[STADTTEIL.ANZAHL_SCHWELLEN]]%';

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' AND name = 'uebersicht_zeile') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'uebersicht_zeile' AND t.version < m.mv;

-- ----------------------------------------------------------------------------
-- Neu: Abschnitt „Stolperschwellen“ und Tabellenzeile einer Schwelle
-- ----------------------------------------------------------------------------
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'schwellen_abschnitt', 1, 'wikipedia', '== Stolperschwellen ==
[[SCHWELLEN.EINLEITUNG]]

{{Stolpersteinliste Tabellenkopf}}
[[SCHWELLEN.ZEILEN]]
|}

', 1, 'migration', 'migration'
WHERE NOT EXISTS (SELECT 1 FROM templates WHERE zielsystem = 'wikipedia' AND name = 'schwellen_abschnitt');

-- Gleiche Zeilenvorlage wie bei den Steinen: Bilderwunsch bei leerem Bild, Kartenlink „(Karte)“;
-- ohne Vorname zeigt die Vorlage den Namen (hier die Bezeichnung) als Text.
INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'zeile_schwelle', 1, 'wikipedia', '{{Stolpersteinliste Tabellenzeile |
Bild         = [[STEIN.WIKIMEDIA_COMMONS]] |
Inschrift    = [[STEIN.INSCHRIFT_BR]] |
NS           = [[STEIN.LAT]] |
EW           = [[STEIN.LON]] |
Region       = DE-ST |
Name         = [[SCHWELLE.BEZEICHNUNG]] |
Beschriftung = Stolperschwelle [[SCHWELLE.BEZEICHNUNG]] |
Ort          = [[ORT.ADRESSE_WIKIPEDIA]] |
Verlegedatum = [[STEIN.VERLEGEDATUM]] |
Anmerkungen  = [[SCHWELLE.ANMERKUNGEN]]
}}', 1, 'migration', 'migration'
WHERE NOT EXISTS (SELECT 1 FROM templates WHERE zielsystem = 'wikipedia' AND name = 'zeile_schwelle');
