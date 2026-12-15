-- Migration 021: öffentlicher Hinweis am Stolperstein-Eintrag
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/021_stein_hinweis.sql
--
-- Personenbezogener Zusatz zur Ortsangabe, z. B. „Kein Stein in Magdeburg, da hier nie gelebt.“
-- (Gedenkeintrag ohne Stein am Ort eines Angehörigen) oder „Ein Stolperstein … liegt auch in Berlin“.
-- Im Wikipedia-Export ersetzt der Hinweis bei „kein_stein“ die Ortsangabe, sonst folgt er
-- nach <br /><br />. Die Website zeigt ihn auf der Detailseite. Wikilinks und Zeilenumbrüche sind erlaubt.

ALTER TABLE stolpersteine
    ADD COLUMN IF NOT EXISTS hinweis TEXT NULL
        COMMENT 'Öffentlicher Hinweis zur Person; Wikipedia-Ort: ersetzt bei kein_stein, sonst angehängt (Wikitext erlaubt)'
        AFTER inschrift;
