-- Migration 014: Internes Bemerkungsfeld am Verlegeort
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/014_verlegeort_bemerkung.sql
--
-- Für Änderungen der Situation vor Ort (z. B. „am … Stein hinzugekommen“, „derzeit Baustelle“).
-- Nur in der Verwaltung sichtbar, nicht auf der öffentlichen Website.

ALTER TABLE verlegeorte
    ADD COLUMN IF NOT EXISTS bemerkung TEXT NULL
        COMMENT 'Freies internes Bemerkungsfeld (Änderungen vor Ort, Baustellen …)'
        AFTER bemerkung_historisch;
