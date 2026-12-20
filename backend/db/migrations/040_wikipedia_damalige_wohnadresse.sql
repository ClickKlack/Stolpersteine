-- Migration 040: Damalige Wohnadresse im Wikipedia-Export
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/040_wikipedia_damalige_wohnadresse.sql
--
-- Auf Wunsch der AG Stolpersteine steht in der Spalte „Ort“ der Stadtteillisten unter der heutigen
-- Adresse klein die damalige Wohnadresse (verlegeorte.bemerkung_historisch), z. B.
--   |Ort          = [[Breiter Weg (Magdeburg)|Breiter Weg]] 31<br /><small>damals Breiter Weg 82</small>
-- Die Zeilen-Templates („zeile“, „zeile_schwelle“) nutzen dafür [[ORT.ADRESSE_WIKIPEDIA_DAMALS]] statt
-- [[ORT.ADRESSE_WIKIPEDIA]]. Ohne damalige Adresse ist die Ausgabe unverändert.
--
-- Die neuen Versionen werden aus der jeweils aktiven Version abgeleitet (REPLACE), damit eigene
-- Anpassungen erhalten bleiben; ältere Versionen aktiv = 0.
-- Idempotent: Ist die aktive Version schon umgestellt, passiert nichts.

INSERT INTO templates (name, version, zielsystem, inhalt, aktiv, erstellt_von, geaendert_von)
SELECT t.name, m.mv + 1, t.zielsystem,
       REPLACE(t.inhalt, '[[ORT.ADRESSE_WIKIPEDIA]]', '[[ORT.ADRESSE_WIKIPEDIA_DAMALS]]'),
       1, 'migration', 'migration'
FROM templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' GROUP BY name) m ON m.name = t.name
WHERE t.zielsystem = 'wikipedia' AND t.name IN ('zeile', 'zeile_schwelle') AND t.aktiv = 1
  AND t.inhalt LIKE '%[[ORT.ADRESSE_WIKIPEDIA]]%';

UPDATE templates t
JOIN (SELECT name, MAX(version) AS mv FROM templates WHERE zielsystem = 'wikipedia' GROUP BY name) m ON m.name = t.name
SET t.aktiv = 0
WHERE t.zielsystem = 'wikipedia' AND t.name IN ('zeile', 'zeile_schwelle') AND t.version < m.mv;
