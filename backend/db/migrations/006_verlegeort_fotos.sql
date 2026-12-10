-- Migration 006: Mehrere Fotos je Verlegeort + extrahierte Einzelbilder (Zuschnitte)
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 006_verlegeort_fotos.sql

-- ------------------------------------------------------------
-- Fotos am Verlegeort (mehrere je Ort: Gesamtbild, Lage, Umgebung …)
-- Ein Foto liegt lokal (foto_pfad), nur auf Commons (wikimedia_commons) oder beides.
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS verlegeort_fotos (
    id                  INT             NOT NULL AUTO_INCREMENT,
    verlegeort_id       INT             NOT NULL,
    typ                 ENUM('steine', 'lage', 'umgebung', 'sonstig') NOT NULL DEFAULT 'steine'
                                        COMMENT 'Nur Beschriftung: steine = Gesamtbild der Steingruppe',
    beschreibung        TEXT,
    reihenfolge         INT             NOT NULL DEFAULT 0,
    hauptbild           TINYINT(1)      NOT NULL DEFAULT 0,
    foto_pfad           VARCHAR(255)                COMMENT 'Relativer Pfad unter upload_dir, NULL = nur Commons',
    hash                CHAR(64)                    COMMENT 'SHA-256 der lokalen Datei',
    wikimedia_commons   VARCHAR(255)                COMMENT 'Dateiname auf Wikimedia Commons',
    foto_lizenz_autor   VARCHAR(255),
    foto_lizenz_name    VARCHAR(100),
    foto_lizenz_url     VARCHAR(255),
    foto_eigenes        TINYINT(1)      NOT NULL DEFAULT 0,
    aufnahme_datum      DATETIME                    COMMENT 'Aus EXIF',
    lat                 DECIMAL(10,8)               COMMENT 'Aus EXIF',
    lon                 DECIMAL(11,8)               COMMENT 'Aus EXIF',
    erstellt_am         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von        VARCHAR(100)    NOT NULL,
    geaendert_am        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von       VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_vfoto_verlegeort FOREIGN KEY (verlegeort_id) REFERENCES verlegeorte(id) ON UPDATE CASCADE ON DELETE CASCADE,
    INDEX idx_vfoto_verlegeort (verlegeort_id, reihenfolge),
    INDEX idx_vfoto_commons (wikimedia_commons)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aus einem Verlegeort-Foto extrahierte, entzerrte Einzelbilder je Stein
CREATE TABLE IF NOT EXISTS verlegeort_foto_zuschnitte (
    id                  INT             NOT NULL AUTO_INCREMENT,
    verlegeort_foto_id  INT             NOT NULL,
    dateipfad           VARCHAR(255)    NOT NULL,
    ecken               JSON            NOT NULL    COMMENT '4 Punkte [[x,y],…] im Originalbild',
    reihenfolge         INT             NOT NULL DEFAULT 0,
    stolperstein_id     INT                         COMMENT 'NULL bis zur Zuordnung',
    erkennung           JSON                        COMMENT 'Ergebnis des Inschrift-Skills',
    erstellt_am         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von        VARCHAR(100)    NOT NULL,
    geaendert_am        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von       VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_zuschnitt_foto  FOREIGN KEY (verlegeort_foto_id) REFERENCES verlegeort_fotos(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_zuschnitt_stein FOREIGN KEY (stolperstein_id)    REFERENCES stolpersteine(id)    ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_zuschnitt_foto (verlegeort_foto_id, reihenfolge)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
