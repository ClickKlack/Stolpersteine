-- ============================================================
-- Stolpersteine-Verwaltungssystem
-- Schema v1.0
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ============================================================
-- Hilfsmakro: Audit-Felder werden in jeder Tabelle verwendet
-- (Als Kommentar dokumentiert, manuell eingefügt)
-- erstellt_am, erstellt_von, geaendert_am, geaendert_von
-- ============================================================

-- ------------------------------------------------------------
-- Benutzer & Rollen
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS benutzer (
    id                      INT             NOT NULL AUTO_INCREMENT,
    benutzername            VARCHAR(100)    NOT NULL UNIQUE,
    passwort_hash           VARCHAR(255)    NOT NULL,
    email                   VARCHAR(255),
    rolle                   ENUM('editor', 'admin') NOT NULL DEFAULT 'editor',
    aktiv                   TINYINT(1)      NOT NULL DEFAULT 1,
    passwort_reset_token    VARCHAR(64)     NULL     COMMENT 'Einmaliger Reset-Token',
    passwort_reset_ablauf   DATETIME        NULL     COMMENT 'Ablaufzeitpunkt des Reset-Tokens',
    erstellt_am             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von            VARCHAR(100)    NOT NULL DEFAULT 'system',
    geaendert_am            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von           VARCHAR(100)    NOT NULL DEFAULT 'system',
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Persistentes Login („angemeldet bleiben“): ein Datensatz pro Gerät (Migration 003)
CREATE TABLE IF NOT EXISTS remember_tokens (
    id          INT          NOT NULL AUTO_INCREMENT,
    benutzer_id INT          NOT NULL,
    token_hash  VARCHAR(64)  NOT NULL  COMMENT 'SHA-256-Hash des Raw-Tokens (nie Klartext)',
    ablauf      DATETIME     NOT NULL,
    erstellt_am DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE  KEY uq_token_hash (token_hash),
    INDEX   idx_benutzer    (benutzer_id),
    FOREIGN KEY (benutzer_id) REFERENCES benutzer(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Konfiguration (städteübergreifend konfigurierbar)
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS konfiguration (
    schluessel      VARCHAR(100)    NOT NULL,
    wert            TEXT,
    beschreibung    VARCHAR(255),
    PRIMARY KEY (schluessel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Standardwerte
INSERT INTO konfiguration (schluessel, wert, beschreibung) VALUES
    ('stadt_name',      'Magdeburg',    'Name der Stadt'),
    ('stadt_land',      'Deutschland',  'Land'),
    ('osm_city_id',     NULL,           'OSM-Relation-ID der Stadt'),
    ('wikidata_city_id',NULL,           'Wikidata-ID der Stadt (z.B. Q1733)'),
    ('wikipedia_seite', NULL,           'Titel der Wikipedia-Listenseite'),
    ('wikipedia_verzeichnis_ab',      '50', 'Wikipedia-Export: Buchstaben-Inhaltsverzeichnis (A–Z) ab so vielen Einträgen (leer oder 0 = nie)'),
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
    ('vollbild_frist_tage',           '30', 'Speicher: lokale Vollbilder, die auf Commons liegen, frühestens so viele Tage nach der letzten Benutzung löschen'),
    ('vollbild_auto',                 '1',  'Speicher: Vollbilder täglich automatisch löschen (1 = an, 0 = aus; Lauf beim Benutzen der Verwaltung durch einen Admin)');


-- ------------------------------------------------------------
-- Personen
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS personen (
    id                  INT             NOT NULL AUTO_INCREMENT,
    titel               VARCHAR(50)     COMMENT 'Akademischer Titel, z. B. Dr.',
    vorname             VARCHAR(255),
    nachname            VARCHAR(255)    NOT NULL,
    geburtsname         VARCHAR(255),
    geburtsdatum                DATE,
    geburtsdatum_genauigkeit    ENUM('tag', 'monat', 'jahr'),
    sterbedatum                 DATE,
    sterbedatum_genauigkeit     ENUM('tag', 'monat', 'jahr'),
    biografie_kurz          TEXT,
    biografie_quelle        VARCHAR(255)    COMMENT 'Quellenangabe zur Kurzbiografie',
    bemerkung               TEXT            COMMENT 'Freies internes Bemerkungsfeld',
    biografie_dokument_id   INT NULL    COMMENT 'Biografie-Dokument (max. 1 je Person)',
    wikipedia_name          VARCHAR(255),
    wikidata_id_person      VARCHAR(50),
    status              ENUM('ok', 'validierung') NOT NULL DEFAULT 'validierung',
    erstellt_am         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von        VARCHAR(100)    NOT NULL,
    geaendert_am        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von       VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_nachname (nachname),
    INDEX idx_wikidata (wikidata_id_person)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Adress-Normalisierung
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS staedte (
    id              INT             NOT NULL AUTO_INCREMENT,
    name            VARCHAR(255)    NOT NULL,
    wikidata_id     VARCHAR(50),
    PRIMARY KEY (id),
    UNIQUE KEY uq_stadt_name (name),
    INDEX idx_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stadtteile (
    id              INT             NOT NULL AUTO_INCREMENT,
    name            VARCHAR(100)    NOT NULL,
    wikidata_id             VARCHAR(50),
    wikipedia_stadtteil     VARCHAR(255)        COMMENT 'Titel des Wikipedia-Artikels über diesen Stadtteil',
    wikipedia_stolpersteine VARCHAR(255)        COMMENT 'Titel der Wikipedia-Stolperstein-Listenseite für diesen Stadtteil',
    wikidata_liste          VARCHAR(50)         COMMENT 'Wikidata-QID der Stolpersteinliste des Stadtteils (P361 am Stein-Objekt)',
    stadt_id        INT             NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_stadtteil_stadt FOREIGN KEY (stadt_id) REFERENCES staedte(id) ON UPDATE CASCADE,
    UNIQUE KEY uq_stadtteil_name_stadt (name, stadt_id),
    INDEX idx_name   (name),
    INDEX idx_stadt  (stadt_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS strassen (
    id              INT             NOT NULL AUTO_INCREMENT,
    name            VARCHAR(255)    NOT NULL,
    wikipedia_name  VARCHAR(255),
    wikidata_id     VARCHAR(50),
    stadt_id        INT             NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_strasse_stadt FOREIGN KEY (stadt_id) REFERENCES staedte(id) ON UPDATE CASCADE,
    UNIQUE KEY uq_strasse_name_stadt (name, stadt_id),
    INDEX idx_name   (name),
    INDEX idx_stadt  (stadt_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plz (
    id              INT             NOT NULL AUTO_INCREMENT,
    plz             VARCHAR(10)     NOT NULL,
    stadt_id        INT             NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_plz_stadt FOREIGN KEY (stadt_id) REFERENCES staedte(id) ON UPDATE CASCADE,
    UNIQUE KEY uq_plz_stadt (plz, stadt_id),
    INDEX idx_plz (plz)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS adress_lokationen (
    id              INT             NOT NULL AUTO_INCREMENT,
    strasse_id      INT             NOT NULL,
    stadtteil_id    INT,
    plz_id          INT,
    PRIMARY KEY (id),
    CONSTRAINT fk_lokation_strasse   FOREIGN KEY (strasse_id)   REFERENCES strassen(id)   ON UPDATE CASCADE,
    CONSTRAINT fk_lokation_stadtteil FOREIGN KEY (stadtteil_id) REFERENCES stadtteile(id) ON UPDATE CASCADE,
    CONSTRAINT fk_lokation_plz       FOREIGN KEY (plz_id)       REFERENCES plz(id)        ON UPDATE CASCADE,
    INDEX idx_strasse   (strasse_id),
    INDEX idx_stadtteil (stadtteil_id),
    INDEX idx_plz       (plz_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Verlegeorte
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS verlegeorte (
    id                      INT             NOT NULL AUTO_INCREMENT,
    adress_lokation_id      INT,
    hausnummer_aktuell      VARCHAR(50),
    beschreibung            TEXT,
    lat                     DECIMAL(10,8),
    lon                     DECIMAL(11,8),
    adresse_alt             JSON,
    bemerkung_historisch    TEXT,
    bemerkung               TEXT            COMMENT 'Freies internes Bemerkungsfeld (Änderungen vor Ort, Baustellen …)',
    grid_n                  INT             COMMENT 'Rasterspalte, 1-basiert, Ursprung links oben',
    grid_m                  INT             COMMENT 'Rasterzeile, 1-basiert, Ursprung links oben',
    raster_beschreibung     TEXT,
    lageplan_drehung        DECIMAL(5,2)    COMMENT 'Ausrichtung des Rasters, Grad im Uhrzeigersinn ab Norden',
    status              ENUM('neu', 'validierung', 'ok') NOT NULL DEFAULT 'validierung'
                        COMMENT 'neu = per Import angelegt, noch nicht gesichtet',
    erstellt_am             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von            VARCHAR(100)    NOT NULL,
    geaendert_am            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von           VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_verlegeort_lokation FOREIGN KEY (adress_lokation_id) REFERENCES adress_lokationen(id) ON UPDATE CASCADE,
    INDEX idx_lokation (adress_lokation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Stolpersteine
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS stolpersteine (
    id              INT             NOT NULL AUTO_INCREMENT,
    typ             ENUM('stein', 'schwelle') NOT NULL DEFAULT 'stein'
                                    COMMENT 'stein = eine Person; schwelle = Gruppe, Personen über stolperstein_personen',
    person_id       INT                         COMMENT 'Pflicht bei typ = stein, leer bei schwelle',
    verlegeort_id   INT             NOT NULL,
    bezeichnung     VARCHAR(255)                COMMENT 'Nur Schwelle: Name der Gruppe/Institution',
    beschreibung    TEXT                        COMMENT 'Nur Schwelle: Geschichte der Institution und Gruppe (Wikitext erlaubt)',
    wikipedia_name  VARCHAR(255)                COMMENT 'Nur Schwelle: Wikipedia-Artikel zur Institution',
    anzahl_personen INT                         COMMENT 'Nur Schwelle: Zahl der Menschen, an die sie erinnert (falls bekannt)',
    raster_breite   TINYINT UNSIGNED            COMMENT 'Nur Schwelle: Breite in Stolpersteinen/Rasterzellen (leer = 8)',
    verlegedatum    DATE,
    inschrift       TEXT,
    hinweis         TEXT            COMMENT 'Öffentlicher Hinweis zur Person; Wikipedia-Ort: ersetzt bei kein_stein, sonst angehängt (Wikitext erlaubt)',
    pos_x           INT             COMMENT 'Spalte am Verlegeort, 1-basiert',
    pos_y           INT             COMMENT 'Zeile am Verlegeort, 1-basiert',
    lat_override    DECIMAL(10,8)   COMMENT 'Überschreibt lat des Verlegeorts',
    lon_override    DECIMAL(11,8)   COMMENT 'Überschreibt lon des Verlegeorts',
    foto_pfad           VARCHAR(255),
    wikimedia_commons   VARCHAR(255)                COMMENT 'Dateiname auf Wikimedia Commons, z.B. Stolperstein_Berlin.jpg',
    commons_sha1        CHAR(40)                    COMMENT 'SHA-1, den Commons für die Datei meldet (beim Löschen des Vollbilds geprüft)',
    commons_geprueft_am DATETIME                    COMMENT 'Letzter erfolgreicher SHA-1-Vergleich mit Commons',
    zuletzt_benutzt_am  DATETIME                    COMMENT 'Upload bzw. Übernahme eines Fotos',
    vollbild_entfernt_am DATETIME                   COMMENT 'Lokales Vollbild gelöscht (liegt auf Commons)',
    foto_lizenz_autor   VARCHAR(255)                COMMENT 'Urheber/Fotograf, automatisch aus Commons befüllt',
    foto_lizenz_name    VARCHAR(100)                COMMENT 'Lizenz-Kürzel, z.B. CC BY-SA 4.0',
    foto_lizenz_url     VARCHAR(255)                COMMENT 'URL zur Lizenz',
    foto_eigenes        TINYINT(1)  NOT NULL DEFAULT 0  COMMENT '1 = eigenes Foto, Lizenzhinweis wird nicht angezeigt',
    foto_aufnahme_datum DATETIME                    COMMENT 'Aufnahmedatum des Fotos (aus EXIF beim Hochladen)',
    wikidata_id_stein   VARCHAR(50),
    osm_id              BIGINT,
    status          ENUM(
                        'neu',
                        'validierung',
                        'freigegeben',
                        'archiviert',
                        'fehlerhaft'
                    ) NOT NULL DEFAULT 'neu',
    zustand         ENUM(
                        'verfuegbar',
                        'stein_fehlend',
                        'kein_stein',
                        'beschaedigt',
                        'unleserlich'
                    ) NOT NULL DEFAULT 'verfuegbar',
    erstellt_am     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von    VARCHAR(100)    NOT NULL,
    geaendert_am    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von   VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_stein_person      FOREIGN KEY (person_id)     REFERENCES personen(id)     ON UPDATE CASCADE,
    CONSTRAINT fk_stein_verlegeort  FOREIGN KEY (verlegeort_id) REFERENCES verlegeorte(id)  ON UPDATE CASCADE,
    INDEX idx_status    (status),
    INDEX idx_zustand   (zustand),
    INDEX idx_wikidata  (wikidata_id_stein),
    INDEX idx_osm       (osm_id),
    INDEX idx_stein_typ (typ)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Personen, an die eine Stolperschwelle erinnert (n:m, sortiert)
-- Eine Person kann zusätzlich einen eigenen Stein haben.
-- ------------------------------------------------------------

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
    commons_sha1        CHAR(40)                    COMMENT 'SHA-1, den Commons für die Datei meldet (beim Löschen des Vollbilds geprüft)',
    commons_geprueft_am DATETIME                    COMMENT 'Letzter erfolgreicher SHA-1-Vergleich mit Commons',
    zuletzt_benutzt_am  DATETIME                    COMMENT 'Upload, Arbeitskopie, Öffnen im Steineditor, Speichern von Zuschnitten',
    vollbild_entfernt_am DATETIME                   COMMENT 'Lokales Vollbild gelöscht (liegt auf Commons)',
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
    ecken               JSON            NOT NULL    COMMENT '4 Punkte [[x,y],…] im Originalbild (oben links, oben rechts, unten rechts, unten links; gedreht möglich)',
    reihenfolge         INT             NOT NULL DEFAULT 0,
    typ                 ENUM('stein','schwelle') NOT NULL DEFAULT 'stein' COMMENT 'Was der Rahmen zeigt: Stolperstein oder Stolperschwelle',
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


-- ------------------------------------------------------------
-- Dokumente
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS dokumente (
    id                      INT             NOT NULL AUTO_INCREMENT,
    stolperstein_id         INT,
    titel                   VARCHAR(255)    NOT NULL,
    beschreibung_kurz       TEXT,
    typ                     VARCHAR(20)     COMMENT 'z.B. foto, pdf, scan, url',
    dateiname               VARCHAR(255),
    dateipfad               VARCHAR(255),
    quelle_url              VARCHAR(255),
    hash                    CHAR(64)        UNIQUE COMMENT 'SHA-256 zur Duplikaterkennung',
    groesse_bytes           INT,
    quelle                  VARCHAR(255)    COMMENT 'Quellenhinweis oder Lizenz, Default: Domain aus quelle_url',
    spiegel_pfad            VARCHAR(255)    COMMENT 'Lokaler Spiegel-Pfad (nicht web-zugänglich)',
    spiegel_groesse_bytes   INT,
    url_geprueft_am         DATETIME        COMMENT 'Zeitpunkt der letzten URL-Prüfung',
    url_status              SMALLINT        COMMENT 'HTTP-Statuscode der letzten URL-Prüfung',
    erstellt_am             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von            VARCHAR(100)    NOT NULL,
    geaendert_am            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von           VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_dok_stein FOREIGN KEY (stolperstein_id) REFERENCES stolpersteine(id) ON DELETE SET NULL ON UPDATE CASCADE,
    UNIQUE KEY uq_quelle_url (quelle_url(191)),
    INDEX idx_stein (stolperstein_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Dokument-Personen-Zuordnung (m:n)
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS dokument_personen (
    id              INT NOT NULL AUTO_INCREMENT,
    dokument_id     INT NOT NULL,
    person_id       INT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dok_person (dokument_id, person_id),
    CONSTRAINT fk_dp_dokument FOREIGN KEY (dokument_id) REFERENCES dokumente(id)  ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_dp_person   FOREIGN KEY (person_id)   REFERENCES personen(id)   ON DELETE CASCADE ON UPDATE CASCADE,
    INDEX idx_dokument (dokument_id),
    INDEX idx_person   (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FK personen → dokumente (nachträglich, da dokumente nach personen definiert)
ALTER TABLE personen
    ADD CONSTRAINT fk_person_biografie_dok
        FOREIGN KEY (biografie_dokument_id) REFERENCES dokumente(id)
        ON DELETE SET NULL ON UPDATE CASCADE;


-- ------------------------------------------------------------
-- Suchindex (Volltext)
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS suchindex (
    id                  INT         NOT NULL AUTO_INCREMENT,
    stolperstein_id     INT         NOT NULL UNIQUE,
    personen_anteil     TEXT,
    lage_anteil         TEXT,
    dokumente_anteil    LONGTEXT,
    aktualisiert_am     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_such_stein FOREIGN KEY (stolperstein_id) REFERENCES stolpersteine(id) ON DELETE CASCADE ON UPDATE CASCADE,
    FULLTEXT INDEX ft_suche (personen_anteil, lage_anteil, dokumente_anteil)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Templates
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS templates (
    id          INT             NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100)    NOT NULL,
    version     INT             NOT NULL DEFAULT 1,
    zielsystem  ENUM('wikipedia', 'osm', 'wikidata', 'json', 'csv') NOT NULL,
    inhalt      LONGTEXT        NOT NULL,
    aktiv       TINYINT(1)      NOT NULL DEFAULT 1,
    erstellt_am     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von    VARCHAR(100) NOT NULL,
    geaendert_am    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    geaendert_von   VARCHAR(100) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_name_version (name, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Audit-Log
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS audit_log (
    id              INT             NOT NULL AUTO_INCREMENT,
    benutzer        VARCHAR(100)    NOT NULL,
    aktion          VARCHAR(50)     NOT NULL COMMENT 'z.B. INSERT, UPDATE, DELETE, LOGIN',
    tabelle         VARCHAR(50),
    datensatz_id    INT,
    altwert         JSON,
    neuwert         JSON,
    zeitpunkt       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_tabelle       (tabelle, datensatz_id),
    INDEX idx_benutzer      (benutzer),
    INDEX idx_zeitpunkt     (zeitpunkt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Externe Validierungen (Wikidata / OSM)
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS validierungen (
    id                  INT         NOT NULL AUTO_INCREMENT,
    stolperstein_id     INT         NOT NULL,
    system              ENUM('wikidata', 'osm') NOT NULL,
    syntax_ok           TINYINT(1),
    existenz_ok         TINYINT(1),
    semantik_ok         TINYINT(1),
    meldung             TEXT,
    geprueft_am         DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_val_stein FOREIGN KEY (stolperstein_id) REFERENCES stolpersteine(id) ON DELETE CASCADE ON UPDATE CASCADE,
    INDEX idx_stein_system (stolperstein_id, system)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Wikidata-Abgleich: bewusst akzeptierte Unterschiede
-- (an die Werte beider Seiten gebunden; ändert sich einer, wird wieder gemeldet)
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS wikidata_akzeptiert (
    id                  INT             NOT NULL AUTO_INCREMENT,
    stolperstein_id     INT             NULL COMMENT 'NULL bei Objekten, die nur in Wikidata stehen',
    qid                 VARCHAR(50)     NOT NULL DEFAULT '' COMMENT 'leer bei Steinen ohne Objekt',
    feld                VARCHAR(100)    NOT NULL COMMENT 'Schlüssel aus dem Feld-Template oder _objekt / _anlage',
    wert_db             TEXT            NULL,
    wert_wikidata       TEXT            NULL,
    begruendung         VARCHAR(500)    NULL,
    erstellt_am         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    erstellt_von        VARCHAR(100)    NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wd_akzeptiert (stolperstein_id, qid, feld),
    INDEX idx_wd_akzeptiert_qid (qid),
    CONSTRAINT fk_wd_akzeptiert_stein FOREIGN KEY (stolperstein_id) REFERENCES stolpersteine(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------
-- Quellen (Anzeigenamen für Dokument-Domains, öffentliche Website)
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS quellen (
    id              INT             NOT NULL AUTO_INCREMENT,
    domain          VARCHAR(191)    NOT NULL COMMENT 'z. B. magdeburg.de (ohne www.)',
    anzeigename     VARCHAR(255)    NOT NULL,
    url             VARCHAR(255)    NULL COMMENT 'Startseite des Anbieters',
    url_muster      VARCHAR(255)    NULL COMMENT 'Link je Kennung, {id} wird ersetzt',
    nutzungshinweis TEXT            NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_quellen_domain (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO quellen (domain, anzeigename, url, url_muster) VALUES
    ('magdeburg.de',          'Landeshauptstadt Magdeburg',         'https://www.magdeburg.de', NULL),
    ('bundesarchiv.de',       'Bundesarchiv, Gedenkbuch',           'https://www.bundesarchiv.de/gedenkbuch/', 'https://www.bundesarchiv.de/gedenkbuch/de{id}'),
    ('arolsen-archives.org',  'Arolsen Archives',                   'https://collections.arolsen-archives.org/', 'https://collections.arolsen-archives.org/de/document/{id}'),
    ('holocaust.cz',          'holocaust.cz – Datenbank der Opfer', 'https://www.holocaust.cz/databaze-obeti/', 'https://www.holocaust.cz/databaze-obeti/obet/{id}/'),
    ('yadvashem.org',         'Yad Vashem',                         'https://collections.yadvashem.org/', NULL);


-- ------------------------------------------------------------
-- Nachweise zu Personen in externen Archiven und Datenbanken (nur Verweise)
-- ------------------------------------------------------------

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


-- ------------------------------------------------------------
-- Extrahierter Dokumenttext (Volltextsuche, wird nie vollständig ausgeliefert)
-- ------------------------------------------------------------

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


-- ------------------------------------------------------------
-- Hinweise von Besuchern der öffentlichen Website
-- ------------------------------------------------------------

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


-- ------------------------------------------------------------
-- Bild je Stadtteil für die öffentliche Website (Migration 013)
-- Steht hier, weil verlegeort_fotos erst nach stadtteile angelegt wird.
-- ------------------------------------------------------------

ALTER TABLE stadtteile
    ADD COLUMN IF NOT EXISTS website_foto_id INT NULL
        COMMENT 'Gewähltes Verlegeort-Foto für die Stadtteil-Kachel der Website (NULL = automatisch)'
        AFTER wikipedia_stolpersteine,
    ADD CONSTRAINT fk_stadtteil_website_foto FOREIGN KEY IF NOT EXISTS (website_foto_id) REFERENCES verlegeort_fotos(id) ON DELETE SET NULL;

-- ------------------------------------------------------------
-- Verlauf des belegten Speichers (Seite „Speicher“, ein Messpunkt je Tag; Migration 031)
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS speicher_statistik (
    datum           DATE            NOT NULL,
    gesamt_bytes    BIGINT UNSIGNED NOT NULL,
    bereiche        JSON            NOT NULL COMMENT 'Bytes je Bereich, z. B. {"ortfotos": 123, "spiegel": 456}',
    erstellt_am     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    geaendert_am    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (datum)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Standard-Templates werden über backend/db/templates.sql eingespielt.
