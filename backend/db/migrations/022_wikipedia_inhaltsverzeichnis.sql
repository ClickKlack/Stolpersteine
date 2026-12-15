-- Migration 022: Wikipedia-Export – Buchstaben-Inhaltsverzeichnis (A–Z) wie in den Berliner Listen
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/022_wikipedia_inhaltsverzeichnis.sql
--
-- Seite:  [[SEITE.INHALTSVERZEICHNIS]] vor {{Stolpersteinliste Tabellenkopf}} →
--         {{Anker|…}} für fehlende Buchstaben + {{TOC}} + Leerzeile (leer bei < 50 Einträgen)
-- Zeile:  Anker = [[STEIN.ANKER]] → „A“, „B“, … an der ersten Zeile eines Anfangsbuchstabens,
--         sonst leer (dann bildet die Vorlage den Anker wie bisher aus der Inschrift)
--
-- Wie beim Speichern in der App (TemplateRepository::update) wird je Template eine neue
-- Version angelegt und alle älteren Versionen werden deaktiviert.
-- Idempotent: Ist der Inhalt bereits aktiv, passiert nichts.

-- ---------------------------------------------------------------- seite
SET @inhalt = 'Die \'\'\'[[SEITE.STOLPERSTEINE_WIKIPEDIA]]\'\'\' enthält die [[Stolpersteine]] im [[Magdeburg]]er Stadtteil [[SEITE.STADTTEIL_WIKIPEDIA_LINK]], die an das Schicksal der Menschen erinnern, die im Nationalsozialismus ermordet, deportiert, vertrieben oder in den Suizid getrieben wurden.<ref>{{Internetquelle | url=https://www.magdeburg.de/Start/B%c3%bcrger-Stadt/Stadt/Ehrungen-Preise/Stolpersteine/index.php?La=1&NavID=37.701&object=tx,698.5844.1&kat=&kuo=1&sub=0 | titel=Verlegte Stolpersteine | hrsg=Stadt Magdeburg | abruf=2019-07-22}}</ref> Die Tabelle erfasst insgesamt [[SEITE.ANZAHL_STOLPERSTEINE]][[WENN_MEHRERE]] und ist teilweise sortierbar; die Grundsortierung erfolgt alphabetisch nach dem Familiennamen[[/WENN_MEHRERE]].

[[SEITE.INHALTSVERZEICHNIS]]{{Stolpersteinliste Tabellenkopf}}
[[SEITE.ZEILEN]]
|}

[[SEITE.WEBLINKS]]== Einzelnachweise ==
<references />

{{Hinweis Seiten-Koordinaten}}

{{Navigationsleiste Stolpersteine Magdeburg}}

[[Kategorie:Liste (Stolpersteine in Magdeburg)|[[SEITE.STADTTEIL]]]]
[[Kategorie:Wikipedia:Liste|Stolpersteine Magdeburg [[SEITE.STADTTEIL]]]]';

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'seite', m.mv + 1, 'wikipedia', @inhalt, 1, 'migration', 'migration'
FROM (SELECT COALESCE(MAX(version), 0) AS mv FROM templates
      WHERE zielsystem = 'wikipedia' AND name = 'seite') AS m
WHERE NOT EXISTS (
      SELECT 1 FROM (SELECT inhalt FROM templates
                     WHERE zielsystem = 'wikipedia' AND name = 'seite' AND aktiv = 1) AS a
      WHERE a.inhalt = @inhalt
  );

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates
      WHERE zielsystem = 'wikipedia' AND name = 'seite') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'seite' AND t.version < m.mv;

-- ---------------------------------------------------------------- zeile
SET @inhalt = '{{Stolpersteinliste Tabellenzeile |
Anker        = [[STEIN.ANKER]] |
Bild         = [[STEIN.WIKIMEDIA_COMMONS]] |
Inschrift    = [[STEIN.INSCHRIFT_BR]] |
NS           = [[STEIN.LAT]] |
EW           = [[STEIN.LON]] |
Region       = DE-ST |
Name         = [[PERSON.NACHNAME]] |
NameTitel    = [[PERSON.TITEL]] |
NameArtikel  = [[PERSON.WIKIPEDIA_NAME]] |
Vorname      = [[PERSON.VORNAME]] |
Ort          = [[ORT.ADRESSE_WIKIPEDIA]] |
Verlegedatum = [[STEIN.VERLEGEDATUM]] |
Anmerkungen  = [[PERSON.BIOGRAFIE_LANG]]
}}';

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT 'zeile', m.mv + 1, 'wikipedia', @inhalt, 1, 'migration', 'migration'
FROM (SELECT COALESCE(MAX(version), 0) AS mv FROM templates
      WHERE zielsystem = 'wikipedia' AND name = 'zeile') AS m
WHERE NOT EXISTS (
      SELECT 1 FROM (SELECT inhalt FROM templates
                     WHERE zielsystem = 'wikipedia' AND name = 'zeile' AND aktiv = 1) AS a
      WHERE a.inhalt = @inhalt
  );

UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates
      WHERE zielsystem = 'wikipedia' AND name = 'zeile') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'zeile' AND t.version < m.mv;
