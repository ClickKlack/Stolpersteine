-- Migration 013: Bild je Stadtteil für die öffentliche Website wählbar
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/013_stadtteil_website_foto.sql
--
-- Ohne Auswahl (NULL) wählt die Website automatisch ein Foto eines Verlegeorts im Stadtteil.
-- Wird das Foto gelöscht, fällt die Auswahl automatisch weg.

ALTER TABLE stadtteile
    ADD COLUMN IF NOT EXISTS website_foto_id INT NULL
        COMMENT 'Gewähltes Verlegeort-Foto für die Stadtteil-Kachel der Website (NULL = automatisch)'
        AFTER wikipedia_stolpersteine;

SET @fk := (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_stadtteil_website_foto');
SET @sql := IF(@fk = 0,
    'ALTER TABLE stadtteile ADD CONSTRAINT fk_stadtteil_website_foto FOREIGN KEY (website_foto_id) REFERENCES verlegeort_fotos(id) ON DELETE SET NULL',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
