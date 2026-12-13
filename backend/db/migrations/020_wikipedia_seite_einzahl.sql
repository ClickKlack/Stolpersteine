-- Migration 020: Wikipedia-Seiten-Template – Einzahl bei genau einem Stolperstein
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/020_wikipedia_seite_einzahl.sql
--
-- Bisher hieß es bei einem einzigen Stein „insgesamt 1 Stolpersteine und ist
-- teilweise sortierbar; …“. Neu:
--   [[SEITE.ANZAHL_STOLPERSTEINE]]  → „einen Stolperstein“ bzw. „12 Stolpersteine“
--   [[WENN_MEHRERE]]…[[/WENN_MEHRERE]] → Inhalt nur bei mehr als einem Stein
-- Der Sortierhinweis steht deshalb nur noch bei mehreren Steinen.
--
-- Wie beim Speichern in der App (TemplateRepository::update) wird eine neue
-- Version angelegt und alle älteren Versionen werden deaktiviert.
-- Idempotent: Ist der Inhalt bereits aktiv, passiert nichts.

SET @inhalt = 'Die \'\'\'[[SEITE.STOLPERSTEINE_WIKIPEDIA]]\'\'\' enthält die [[Stolpersteine]] im [[Magdeburg]]er Stadtteil [[SEITE.STADTTEIL_WIKIPEDIA_LINK]], die an das Schicksal der Menschen erinnern, die im Nationalsozialismus ermordet, deportiert, vertrieben oder in den Suizid getrieben wurden.<ref>{{Internetquelle | url=https://www.magdeburg.de/Start/B%c3%bcrger-Stadt/Stadt/Ehrungen-Preise/Stolpersteine/index.php?La=1&NavID=37.701&object=tx,698.5844.1&kat=&kuo=1&sub=0 | titel=Verlegte Stolpersteine | hrsg=Stadt Magdeburg | abruf=2019-07-22}}</ref> Die Tabelle erfasst insgesamt [[SEITE.ANZAHL_STOLPERSTEINE]][[WENN_MEHRERE]] und ist teilweise sortierbar; die Grundsortierung erfolgt alphabetisch nach dem Familiennamen[[/WENN_MEHRERE]].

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
