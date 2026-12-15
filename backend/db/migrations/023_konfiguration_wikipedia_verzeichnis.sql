-- Migration 023: Grenze für das Buchstaben-Inhaltsverzeichnis im Wikipedia-Export als Konfiguration
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/023_konfiguration_wikipedia_verzeichnis.sql
--
-- Bisher fest im Code (50). Jetzt änderbar unter Verwaltung → Website → Konfiguration (nur Admins).
-- Leer oder 0 = kein Verzeichnis. Idempotent: Ein vorhandener Wert bleibt erhalten.

INSERT IGNORE INTO konfiguration (schluessel, wert, beschreibung) VALUES
    ('wikipedia_verzeichnis_ab', '50',
     'Wikipedia-Export: Buchstaben-Inhaltsverzeichnis (A–Z) ab so vielen Einträgen (leer oder 0 = nie)');
