-- Migration 012: Hinweise von Besuchern der öffentlichen Website
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 012_hinweise.sql

CREATE TABLE IF NOT EXISTS hinweise (
    id              INT             NOT NULL AUTO_INCREMENT,
    stolperstein_id INT             NULL,
    verlegeort_id   INT             NULL,
    seite           VARCHAR(255)    NULL COMMENT 'URL, von der aus der Hinweis gesendet wurde',
    text            TEXT            NOT NULL,
    name            VARCHAR(255)    NULL,
    email           VARCHAR(255)    NULL,
    status          ENUM('neu','erledigt') NOT NULL DEFAULT 'neu',
    ip_hash         CHAR(64)        NULL,
    erstellt_am     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erledigt_am     DATETIME        NULL,
    erledigt_von    VARCHAR(100)    NULL,
    PRIMARY KEY (id),
    INDEX idx_hinweise_status (status),
    CONSTRAINT fk_hw_stein FOREIGN KEY (stolperstein_id) REFERENCES stolpersteine(id) ON DELETE SET NULL,
    CONSTRAINT fk_hw_ort   FOREIGN KEY (verlegeort_id)   REFERENCES verlegeorte(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
