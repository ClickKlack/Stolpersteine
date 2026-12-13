-- Migration 018: Wikipedia-Seiten-Template um den Seitenabschluss ergänzen
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/018_wikipedia_seite_abschluss.sql
--
-- Bisher endete das Template nach der Tabelle („|}“). Beim Ersetzen der ganzen
-- Seite gingen so Weblinks, Einzelnachweise (<references />), der Hinweis auf
-- Seiten-Koordinaten, die Navigationsleiste und die Kategorien verloren.
-- [[SEITE.WEBLINKS]] liefert den Weblinks-Abschnitt mit {{Commonscat|…}} nur,
-- wenn die Commons-Kategorie existiert.
--
-- Wie beim Speichern in der App (TemplateRepository::update) wird eine neue
-- Version angelegt und alle älteren Versionen werden deaktiviert.
-- Idempotent: Ist der Inhalt bereits aktiv, passiert nichts.

SET @inhalt = 'Die \'\'\'[[SEITE.STOLPERSTEINE_WIKIPEDIA]]\'\'\' enthält die [[Stolpersteine]] im [[Magdeburg]]er Stadtteil [[SEITE.STADTTEIL_WIKIPEDIA_LINK]], die an das Schicksal der Menschen erinnern, die im Nationalsozialismus ermordet, deportiert, vertrieben oder in den Suizid getrieben wurden.<ref>{{Internetquelle | url=https://www.magdeburg.de/Start/B%c3%bcrger-Stadt/Stadt/Ehrungen-Preise/Stolpersteine/index.php?La=1&NavID=37.701&object=tx,698.5844.1&kat=&kuo=1&sub=0 | titel=Verlegte Stolpersteine | hrsg=Stadt Magdeburg | abruf=2019-07-22}}</ref> Die Tabelle erfasst insgesamt [[SEITE.ANZAHL_ZEILEN]] Stolpersteine und ist teilweise sortierbar; die Grundsortierung erfolgt alphabetisch nach dem Familiennamen.

{{Stolpersteinliste Tabellenkopf}}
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

-- Ältere Versionen deaktivieren (nur die höchste Version bleibt aktiv)
UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates
      WHERE zielsystem = 'wikipedia' AND name = 'seite') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'seite' AND t.version < m.mv;
