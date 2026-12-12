-- Migration 015: Status "neu" für Verlegeorte
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/015_verlegeort_status_neu.sql
--
-- Der Import legt neue Verlegeorte ab jetzt mit Status "neu" an (noch nicht gesichtet).
-- Manuell angelegte Verlegeorte starten weiter mit "validierung".

ALTER TABLE verlegeorte
    MODIFY COLUMN status ENUM('neu', 'validierung', 'ok') NOT NULL DEFAULT 'validierung'
        COMMENT 'neu = per Import angelegt, noch nicht gesichtet';
