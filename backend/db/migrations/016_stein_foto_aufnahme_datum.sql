-- Migration 016: Aufnahmedatum des Stein-Fotos
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/016_stein_foto_aufnahme_datum.sql
--
-- Beim Drehen/Zuschneiden wird das Foto neu kodiert, die EXIF-Daten gehen verloren.
-- Das Datum wird deshalb beim Hochladen (bzw. aus dem Verlegeort-Foto beim Zuschnitt) gespeichert,
-- damit es z. B. für die Commons-Beschreibung erhalten bleibt.

ALTER TABLE stolpersteine
    ADD COLUMN foto_aufnahme_datum DATETIME NULL COMMENT 'Aufnahmedatum des Fotos (aus EXIF beim Hochladen)' AFTER foto_eigenes;
