-- =============================================================
--  008 – Überflüssigen Leerraum in Inschriften entfernen
-- =============================================================
-- Leerzeichen am Zeilenanfang/-ende (z. B. "\n ???"), doppelte Leerzeichen,
-- Tabs, geschützte Leerzeichen und Leerzeilen am Ende stammen meist aus dem
-- Wikipedia-Import. Zeilenumbrüche innerhalb der Inschrift bleiben erhalten.
-- Jede Änderung wird im audit_log protokolliert (benutzer = 'migration-008').
-- Mehrfaches Ausführen ist unschädlich.

START TRANSACTION;

CREATE TEMPORARY TABLE inschrift_leerraum (id INT PRIMARY KEY, alt TEXT, neu TEXT);

INSERT INTO inschrift_leerraum (id, alt, neu)
    SELECT id, inschrift,
           TRIM(BOTH '\n' FROM TRIM(
               REGEXP_REPLACE(                                   -- Rand jeder Zeile
                   REGEXP_REPLACE(REPLACE(inschrift, '\r', ''), '[ \\t\\x{00A0}]+', ' '),
                   ' *\n *', '\n')))
    FROM stolpersteine
    WHERE inschrift IS NOT NULL;

DELETE FROM inschrift_leerraum WHERE neu = alt;

INSERT INTO audit_log (benutzer, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt)
    SELECT 'migration-008', 'UPDATE', 'stolpersteine', k.id,
           JSON_OBJECT('inschrift', k.alt),
           JSON_OBJECT('inschrift', k.neu),
           NOW()
    FROM inschrift_leerraum k;

UPDATE stolpersteine t
JOIN inschrift_leerraum k ON k.id = t.id
SET t.inschrift = k.neu;

SELECT COUNT(*) AS inschriften_bereinigt FROM inschrift_leerraum;

DROP TEMPORARY TABLE inschrift_leerraum;

COMMIT;
