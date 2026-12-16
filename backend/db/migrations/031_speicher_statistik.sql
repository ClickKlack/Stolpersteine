-- Migration 031: Verlauf des belegten Speichers (Seite „Speicher“, ein Messpunkt je Tag)
CREATE TABLE IF NOT EXISTS speicher_statistik (
    datum           DATE            NOT NULL,
    gesamt_bytes    BIGINT UNSIGNED NOT NULL,
    bereiche        JSON            NOT NULL COMMENT 'Bytes je Bereich, z. B. {"ortfotos": 123, "spiegel": 456}',
    erstellt_am     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    geaendert_am    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (datum)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
