-- Migration 027: Breite einer Stolperschwelle in Stolpersteinen (Rasterzellen)
-- Ausführen auf Produktion: bash scripts/migrate-prod.sh backend/db/migrations/027_schwelle_breite.sql
--
-- Nicht jede Schwelle ist 100 × 10 cm: Am Landgericht liegt eine Platte in doppelter Steinbreite,
-- Gruppen-Steine (z. B. Zirkus Blumenfeld) haben Steinbreite. Gemessen wird in Rasterzellen:
-- 1 = Stein (9,6 cm), 2 ≈ 21,6 cm, 8 ≈ 93,6 cm (übliche Schwelle). Die Höhe ist immer die eines Steins.
-- Eine Schwelle belegt im Raster die Zellen pos_x … pos_x + raster_breite − 1 der Zeile pos_y.
-- Leer: Stein = 1, Schwelle = 8. Idempotent.

ALTER TABLE stolpersteine
    ADD COLUMN IF NOT EXISTS raster_breite TINYINT UNSIGNED NULL
        COMMENT 'Nur Schwelle: Breite in Stolpersteinen/Rasterzellen (leer = 8)'
        AFTER anzahl_personen;
