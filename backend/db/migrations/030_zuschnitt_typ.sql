-- Migration 030: Zuschnitte können Stolpersteine oder Stolperschwellen zeigen
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/030_zuschnitt_typ.sql
--
-- Im Steineditor bekommt jeder Rahmen einen Typ. Schwellen werden als lange Rechtecke erkannt,
-- größer ausgeschnitten (bis 3200 px) und im Manifest für den Inschrift-Skill gekennzeichnet.
-- Ein gedrehter Rahmen braucht keine eigene Spalte: Die 4 Ecken in „ecken“ beschreiben ihn bereits.
-- Idempotent.

ALTER TABLE verlegeort_foto_zuschnitte
    ADD COLUMN IF NOT EXISTS typ ENUM('stein','schwelle') NOT NULL DEFAULT 'stein'
        COMMENT 'Was der Rahmen zeigt: Stolperstein oder Stolperschwelle'
        AFTER reihenfolge;
