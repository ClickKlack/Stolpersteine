-- Migration 017: Wikipedia-Zeilen-Template auf neue Namensparameter umstellen
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/017_wikipedia_zeile_namensfelder.sql
--
-- Die Vorlage "Stolpersteinliste Tabellenzeile" hat getrennte Parameter
-- Name (Familienname), NameTitel, NameArtikel (Lemma) und Vorname bekommen
-- (Umstellung auf de.wikipedia durch Mhandschug). Der Name wird darüber per
-- PersonZelle sortierbar dargestellt; der Link auf den Personenartikel kommt
-- aus NameArtikel statt aus einem Link im Feld Name.
-- Der Geburtsname entfällt in der Namensspalte (steht in der Inschrift).
--
-- Wie beim Speichern in der App (TemplateRepository::update) wird eine neue
-- Version angelegt und alle älteren Versionen werden deaktiviert.
-- Idempotent: Ist der Inhalt bereits aktiv, passiert nichts.

SET @inhalt = '{{Stolpersteinliste Tabellenzeile |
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

-- Ältere Versionen deaktivieren (nur die höchste Version bleibt aktiv)
UPDATE templates t
JOIN (SELECT MAX(version) AS mv FROM templates
      WHERE zielsystem = 'wikipedia' AND name = 'zeile') m
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name = 'zeile' AND t.version < m.mv;
