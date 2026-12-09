-- Migration 005b: Titel "Dr." aus dem Vornamen in das Feld personen.titel verschieben
-- Voraussetzung: 005_person_titel.sql ist ausgeführt.
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 005b_person_titel_bereinigung.sql
--
-- Erfasst beide Schreibweisen im Vornamen: "Dr. Hans" und "Hans Dr.".
-- Personen, bei denen titel schon gesetzt ist, werden nicht angefasst.
-- Jede Änderung wird im audit_log protokolliert (benutzer = 'migration-005').
-- Mehrfaches Ausführen ist unschädlich.

START TRANSACTION;

CREATE TEMPORARY TABLE titel_kandidaten AS
    SELECT id,
           vorname AS vorname_alt,
           TRIM(REGEXP_REPLACE(
               REGEXP_REPLACE(vorname, '(^|[[:space:]])Dr\\.([[:space:]]|$)', ' '),
               '[[:space:]]+', ' '
           )) AS vorname_neu
    FROM personen
    WHERE titel IS NULL
      AND vorname REGEXP '(^|[[:space:]])Dr\\.([[:space:]]|$)'
    FOR UPDATE;

INSERT INTO audit_log (benutzer, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt)
    SELECT 'migration-005', 'UPDATE', 'personen', k.id,
           JSON_OBJECT('titel', NULL,  'vorname', k.vorname_alt),
           JSON_OBJECT('titel', 'Dr.', 'vorname', NULLIF(k.vorname_neu, '')),
           NOW()
    FROM titel_kandidaten k;

UPDATE personen p
    JOIN titel_kandidaten k ON k.id = p.id
    SET p.titel         = 'Dr.',
        p.vorname       = NULLIF(k.vorname_neu, ''),
        p.geaendert_von = 'migration-005';

SELECT k.id, k.vorname_alt, p.titel, p.vorname, p.nachname
    FROM titel_kandidaten k JOIN personen p ON p.id = k.id
    ORDER BY p.nachname;

COMMIT;
