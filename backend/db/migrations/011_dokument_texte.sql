-- Migration 011: Extrahierter Text der gespiegelten Dokumente (Volltextsuche)
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 011_dokument_texte.sql
--
-- Der Text dient nur der Suche. Er wird öffentlich nie vollständig ausgeliefert,
-- sondern nur als kurzer Ausschnitt um die Fundstelle.

CREATE TABLE IF NOT EXISTS dokument_texte (
    dokument_id     INT             NOT NULL,
    text            LONGTEXT        NULL,
    seiten          INT             NULL,
    zeichen         INT             NOT NULL DEFAULT 0,
    methode         VARCHAR(20)     NOT NULL COMMENT 'pdfparser | leer | fehler',
    meldung         VARCHAR(255)    NULL,
    quell_hash      CHAR(64)        NULL COMMENT 'SHA-256 der gespiegelten Datei',
    extrahiert_am   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (dokument_id),
    CONSTRAINT fk_dt_dokument FOREIGN KEY (dokument_id) REFERENCES dokumente(id) ON DELETE CASCADE,
    FULLTEXT INDEX ft_dokument_text (text)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
