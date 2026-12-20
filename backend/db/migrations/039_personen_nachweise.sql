-- Migration 039: Nachweise zu Personen in externen Archiven und Datenbanken
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/039_personen_nachweise.sql
--
--   * quellen.url_muster: Link je Kennung, „{id}“ wird durch die Kennung ersetzt
--     (z. B. Gedenkbuch: https://www.bundesarchiv.de/gedenkbuch/de{id}).
--   * personen_nachweise: je Person beliebig viele Einträge (Quelle + Kennung oder eigene URL,
--     kurze Angabe wie Signatur/Bestand, öffentlich ja/nein, interne Notiz).
--     Es werden nur Verweise gespeichert – keine Texte oder Scans der Anbieter.
--   * Quellen Gedenkbuch, Arolsen Archives, holocaust.cz, Yad Vashem anlegen bzw. Muster ergänzen.
-- Idempotent.

ALTER TABLE quellen
    ADD COLUMN IF NOT EXISTS url_muster VARCHAR(255) NULL COMMENT 'Link je Kennung, {id} wird ersetzt' AFTER url;

CREATE TABLE IF NOT EXISTS personen_nachweise (
    id              INT             NOT NULL AUTO_INCREMENT,
    person_id       INT             NOT NULL,
    quelle_id       INT             NOT NULL,
    kennung         VARCHAR(100)    NULL COMMENT 'ID beim Anbieter, ergibt mit quellen.url_muster den Link',
    url             VARCHAR(500)    NULL COMMENT 'Eigener Link, falls die Quelle kein Muster hat',
    angabe          VARCHAR(255)    NULL COMMENT 'Kurzangabe, z. B. Signatur oder Bestand (öffentlich)',
    oeffentlich     TINYINT(1)      NOT NULL DEFAULT 1,
    notiz           TEXT            NULL COMMENT 'Intern',
    erstellt_am     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von    VARCHAR(100)    NOT NULL,
    geaendert_am    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von   VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_nachweis_person FOREIGN KEY (person_id) REFERENCES personen(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_nachweis_quelle FOREIGN KEY (quelle_id) REFERENCES quellen(id) ON DELETE RESTRICT ON UPDATE CASCADE,
    UNIQUE KEY uq_nachweis (person_id, quelle_id, kennung),
    INDEX idx_nachweis_quelle (quelle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO quellen (domain, anzeigename, url) VALUES
    ('bundesarchiv.de',       'Bundesarchiv, Gedenkbuch',        'https://www.bundesarchiv.de/gedenkbuch/'),
    ('arolsen-archives.org',  'Arolsen Archives',                'https://collections.arolsen-archives.org/'),
    ('holocaust.cz',          'holocaust.cz – Datenbank der Opfer', 'https://www.holocaust.cz/databaze-obeti/'),
    ('yadvashem.org',         'Yad Vashem',                      'https://collections.yadvashem.org/');

UPDATE quellen SET url_muster = 'https://www.bundesarchiv.de/gedenkbuch/de{id}'
    WHERE domain = 'bundesarchiv.de' AND url_muster IS NULL;
UPDATE quellen SET url_muster = 'https://collections.arolsen-archives.org/de/document/{id}'
    WHERE domain = 'arolsen-archives.org' AND url_muster IS NULL;
UPDATE quellen SET url_muster = 'https://www.holocaust.cz/databaze-obeti/obet/{id}/'
    WHERE domain = 'holocaust.cz' AND url_muster IS NULL;
