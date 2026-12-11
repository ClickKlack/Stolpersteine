-- Migration 009: Ausrichtung des Lageplans am Verlegeort
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 009_lageplan_drehung.sql
--
-- Winkel in Grad (0–359,99, im Uhrzeigersinn ab Norden), in den die Rasterzeile 1
-- ("oben") zeigt. Wird vom Lageplan-Editor gesetzt; die Koordinaten der Steine
-- selbst stehen weiterhin in stolpersteine.lat_override / lon_override.

ALTER TABLE verlegeorte
    ADD COLUMN lageplan_drehung DECIMAL(5,2) NULL
        COMMENT 'Ausrichtung des Rasters, Grad im Uhrzeigersinn ab Norden'
        AFTER raster_beschreibung;
