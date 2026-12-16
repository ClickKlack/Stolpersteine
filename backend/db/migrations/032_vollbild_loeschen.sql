-- Migration 032: Vollbilder löschen, deren Original nachweislich auf Commons liegt (Seite „Speicher“)
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/032_vollbild_loeschen.sql
--
-- Ein lokales Vollbild darf weg, wenn die Datei mit gleichem SHA-1 auf Commons liegt, sie länger als die
-- Frist nicht benutzt wurde und keine offenen Zuschnitte daran hängen. Der Steineditor holt es bei Bedarf
-- wieder von Commons (gleiche Pixel, die Zuschnitt-Ecken bleiben gültig).
-- Bestand: zuletzt_benutzt_am = geaendert_am (geaendert_am selbst bleibt unverändert). Idempotent.

ALTER TABLE verlegeort_fotos
    ADD COLUMN IF NOT EXISTS commons_sha1 CHAR(40) COMMENT 'SHA-1, den Commons für die Datei meldet (beim Löschen des Vollbilds geprüft)' AFTER wikimedia_commons,
    ADD COLUMN IF NOT EXISTS commons_geprueft_am DATETIME COMMENT 'Letzter erfolgreicher SHA-1-Vergleich mit Commons' AFTER commons_sha1,
    ADD COLUMN IF NOT EXISTS zuletzt_benutzt_am DATETIME COMMENT 'Upload, Arbeitskopie, Öffnen im Steineditor, Speichern von Zuschnitten' AFTER commons_geprueft_am,
    ADD COLUMN IF NOT EXISTS vollbild_entfernt_am DATETIME COMMENT 'Lokales Vollbild gelöscht (liegt auf Commons)' AFTER zuletzt_benutzt_am;

ALTER TABLE stolpersteine
    ADD COLUMN IF NOT EXISTS commons_sha1 CHAR(40) COMMENT 'SHA-1, den Commons für die Datei meldet (beim Löschen des Vollbilds geprüft)' AFTER wikimedia_commons,
    ADD COLUMN IF NOT EXISTS commons_geprueft_am DATETIME COMMENT 'Letzter erfolgreicher SHA-1-Vergleich mit Commons' AFTER commons_sha1,
    ADD COLUMN IF NOT EXISTS zuletzt_benutzt_am DATETIME COMMENT 'Upload bzw. Übernahme eines Fotos' AFTER commons_geprueft_am,
    ADD COLUMN IF NOT EXISTS vollbild_entfernt_am DATETIME COMMENT 'Lokales Vollbild gelöscht (liegt auf Commons)' AFTER zuletzt_benutzt_am;

UPDATE verlegeort_fotos SET zuletzt_benutzt_am = geaendert_am, geaendert_am = geaendert_am
 WHERE foto_pfad IS NOT NULL AND zuletzt_benutzt_am IS NULL;
UPDATE stolpersteine SET zuletzt_benutzt_am = geaendert_am, geaendert_am = geaendert_am
 WHERE foto_pfad IS NOT NULL AND zuletzt_benutzt_am IS NULL;

INSERT IGNORE INTO konfiguration (schluessel, wert, beschreibung) VALUES
    ('vollbild_frist_tage', '30', 'Speicher: lokale Vollbilder, die auf Commons liegen, frühestens so viele Tage nach der letzten Benutzung löschen'),
    ('vollbild_auto',       '1',  'Speicher: Vollbilder täglich automatisch löschen (1 = an, 0 = aus; Lauf beim Benutzen der Verwaltung durch einen Admin)');
