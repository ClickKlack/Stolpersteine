-- Migration 010: Quellen, Biografie-Quelle und Website-Konfiguration
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 010_website_quellen.sql
--
-- quellen: Anzeigename je Domain für Dokument-Links auf der öffentlichen Website
-- (z. B. magdeburg.de → „Landeshauptstadt Magdeburg“). Fällt sonst auf die Domain zurück.

CREATE TABLE IF NOT EXISTS quellen (
    id              INT             NOT NULL AUTO_INCREMENT,
    domain          VARCHAR(191)    NOT NULL COMMENT 'z. B. magdeburg.de (ohne www.)',
    anzeigename     VARCHAR(255)    NOT NULL,
    url             VARCHAR(255)    NULL COMMENT 'Startseite des Anbieters',
    nutzungshinweis TEXT            NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_quellen_domain (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO quellen (domain, anzeigename, url) VALUES
    ('magdeburg.de', 'Landeshauptstadt Magdeburg', 'https://www.magdeburg.de');

ALTER TABLE personen
    ADD COLUMN IF NOT EXISTS biografie_quelle VARCHAR(255) NULL
        COMMENT 'Quellenangabe zur Kurzbiografie'
        AFTER biografie_kurz;

INSERT IGNORE INTO konfiguration (schluessel, wert, beschreibung) VALUES
    ('website_titel',                 'Stolpersteine in Magdeburg', 'Titel der öffentlichen Website'),
    ('website_untertitel',            'Erinnerung an Menschen, die im Nationalsozialismus verfolgt, deportiert und ermordet wurden.', 'Untertitel auf der Startseite'),
    ('bildnachweis_eigen',            'Stolpersteine Magdeburg', 'Bildnachweis für eigene Fotos'),
    ('bildnachweis_eigen_lizenz',     NULL, 'Lizenz eigener Fotos (z. B. CC BY-SA 4.0)'),
    ('bildnachweis_eigen_lizenz_url', NULL, 'Link zur Lizenz eigener Fotos'),
    ('biografie_quelle_standard',     'Redaktion Stolpersteine Magdeburg', 'Quelle für Kurzbiografien ohne eigene Angabe'),
    ('startseite_ortfoto_id',         NULL, 'ID eines Verlegeort-Fotos als Bild der Startseite'),
    ('ueber_html',                    NULL, 'Seite „Über das Projekt“ (HTML)'),
    ('impressum_html',                NULL, 'Impressum (HTML)'),
    ('datenschutz_html',              NULL, 'Datenschutzerklärung (HTML)'),
    ('hinweis_email',                 NULL, 'E-Mail-Adresse für Benachrichtigung über neue Hinweise');
