-- Migration 005: Eigenes Feld für akademische Titel (z. B. "Dr.")
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 005_person_titel.sql
--
-- Danach Datenbereinigung: Titel aus dem Vornamen in das neue Feld verschieben
-- (siehe 005b_person_titel_bereinigung.sql).

ALTER TABLE personen
    ADD COLUMN titel VARCHAR(50) NULL COMMENT 'Akademischer Titel, z. B. Dr.'
        AFTER id;
