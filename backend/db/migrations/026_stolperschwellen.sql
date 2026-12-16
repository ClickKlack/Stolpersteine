-- Migration 026: Stolperschwellen
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/026_stolperschwellen.sql
--
-- Eine Stolperschwelle (ca. 100 × 10 cm) erinnert an eine Gruppe am Ort einer Institution.
-- Sie ist ein Datensatz in „stolpersteine“ mit typ = 'schwelle':
--   - person_id ist leer; die Gruppe heißt „bezeichnung“ (Pflicht), Geschichte in „beschreibung“
--     (Wikitext wie verlegeorte.beschreibung), Artikel zur Institution in „wikipedia_name“,
--     „anzahl_personen“ = Zahl der Menschen, an die sie erinnert (falls bekannt).
--   - Personen, die genannt werden, stehen in „stolperstein_personen“ (n:m, sortiert).
-- Inschrift, Hinweis, Fotos, Zuschnitte, Dokumente, Wikidata (wikidata_id_stein) und OSM bleiben wie beim Stein.
-- Bestehende Einträge bleiben Steine (typ = 'stein'). Idempotent.

ALTER TABLE stolpersteine
    ADD COLUMN IF NOT EXISTS typ ENUM('stein', 'schwelle') NOT NULL DEFAULT 'stein'
        COMMENT 'stein = eine Person; schwelle = Gruppe, Personen über stolperstein_personen'
        AFTER id,
    ADD COLUMN IF NOT EXISTS bezeichnung VARCHAR(255) NULL
        COMMENT 'Nur Schwelle: Name der Gruppe/Institution'
        AFTER verlegeort_id,
    ADD COLUMN IF NOT EXISTS beschreibung TEXT NULL
        COMMENT 'Nur Schwelle: Geschichte der Institution und Gruppe (Wikitext erlaubt)'
        AFTER bezeichnung,
    ADD COLUMN IF NOT EXISTS wikipedia_name VARCHAR(255) NULL
        COMMENT 'Nur Schwelle: Wikipedia-Artikel zur Institution'
        AFTER beschreibung,
    ADD COLUMN IF NOT EXISTS anzahl_personen INT NULL
        COMMENT 'Nur Schwelle: Zahl der Menschen, an die sie erinnert (falls bekannt)'
        AFTER wikipedia_name,
    MODIFY COLUMN person_id INT NULL COMMENT 'Pflicht bei typ = stein, leer bei schwelle';

ALTER TABLE stolpersteine
    ADD INDEX IF NOT EXISTS idx_stein_typ (typ);

-- Personen, an die eine Schwelle erinnert (eine Person kann zusätzlich einen eigenen Stein haben)
CREATE TABLE IF NOT EXISTS stolperstein_personen (
    id              INT             NOT NULL AUTO_INCREMENT,
    stolperstein_id INT             NOT NULL,
    person_id       INT             NOT NULL,
    reihenfolge     INT             NOT NULL DEFAULT 0,
    bemerkung       VARCHAR(255)                COMMENT 'z. B. Funktion in der Institution',
    erstellt_am     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von    VARCHAR(100)    NOT NULL,
    geaendert_am    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von   VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sp_stein_person (stolperstein_id, person_id),
    CONSTRAINT fk_sp_stein  FOREIGN KEY (stolperstein_id) REFERENCES stolpersteine(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_sp_person FOREIGN KEY (person_id)       REFERENCES personen(id)      ON UPDATE CASCADE,
    INDEX idx_sp_person (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
