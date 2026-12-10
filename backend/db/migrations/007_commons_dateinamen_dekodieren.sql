-- Migration 007: URL-kodierte Commons-Dateinamen dekodieren (Stra%C3%9Fe → Straße)
-- Ausführen auf Produktion: mysql -u USER -p DBNAME < 007_commons_dateinamen_dekodieren.sql
--
-- Betrifft stolpersteine.wikimedia_commons und verlegeort_fotos.wikimedia_commons.
-- Nur Namen, in denen jedes % von zwei Hex-Ziffern gefolgt wird. Dekodiert wird byteweise (UNHEX)
-- und erst am Ende als UTF-8 gelesen, damit Mehrbyte-Zeichen (ß, ä, …) stimmen; ungültiges UTF-8
-- wird nicht übernommen. Entspricht PHP rawurldecode().
-- Jede Änderung wird im audit_log protokolliert (benutzer = 'migration-007').
-- Mehrfaches Ausführen ist unschädlich. Ohne rekursive CTE (Fehler 1932 in MariaDB 12.2).

START TRANSACTION;

-- ── Stolpersteine ────────────────────────────────────────────
CREATE TEMPORARY TABLE commons_dekodiert_st (id INT PRIMARY KEY, alt VARCHAR(255), s VARBINARY(1020), p INT NOT NULL DEFAULT 1, neu VARCHAR(255) NULL);

INSERT INTO commons_dekodiert_st (id, alt, s)
    SELECT id, wikimedia_commons, CAST(wikimedia_commons AS BINARY)
    FROM stolpersteine
    WHERE wikimedia_commons LIKE '%\%%'
      AND wikimedia_commons NOT REGEXP '%([^0-9A-Fa-f]|[0-9A-Fa-f][^0-9A-Fa-f]|[0-9A-Fa-f]?$)';

-- Je Schritt das nächste %XX links→rechts durch sein Byte ersetzen (40 Schritte; ein dekodiertes % wird nicht erneut gelesen)
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_st SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;

-- Nur vollständig dekodierte Namen mit gültigem UTF-8 übernehmen
UPDATE commons_dekodiert_st SET neu = CONVERT(s USING utf8mb4)
    WHERE LOCATE(_binary'%', s, p) = 0 AND CONVERT(CONVERT(s USING utf8mb4) USING binary) = s;
DELETE FROM commons_dekodiert_st WHERE neu IS NULL OR neu = alt;

INSERT INTO audit_log (benutzer, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt)
    SELECT 'migration-007', 'UPDATE', 'stolpersteine', k.id,
           JSON_OBJECT('wikimedia_commons', k.alt),
           JSON_OBJECT('wikimedia_commons', k.neu),
           NOW()
    FROM commons_dekodiert_st k;

UPDATE stolpersteine t
JOIN commons_dekodiert_st k ON k.id = t.id
SET t.wikimedia_commons = k.neu;

-- ── Verlegeort-Fotos ─────────────────────────────────────────
CREATE TEMPORARY TABLE commons_dekodiert_vf (id INT PRIMARY KEY, alt VARCHAR(255), s VARBINARY(1020), p INT NOT NULL DEFAULT 1, neu VARCHAR(255) NULL);

INSERT INTO commons_dekodiert_vf (id, alt, s)
    SELECT id, wikimedia_commons, CAST(wikimedia_commons AS BINARY)
    FROM verlegeort_fotos
    WHERE wikimedia_commons LIKE '%\%%'
      AND wikimedia_commons NOT REGEXP '%([^0-9A-Fa-f]|[0-9A-Fa-f][^0-9A-Fa-f]|[0-9A-Fa-f]?$)';

-- Je Schritt das nächste %XX links→rechts durch sein Byte ersetzen (40 Schritte; ein dekodiertes % wird nicht erneut gelesen)
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;
UPDATE commons_dekodiert_vf SET p = LOCATE(_binary'%', s, p), s = CONCAT(LEFT(s, p - 1), UNHEX(SUBSTRING(s, p + 1, 2)), SUBSTRING(s, p + 3)), p = p + 1 WHERE LOCATE(_binary'%', s, p) > 0;

-- Nur vollständig dekodierte Namen mit gültigem UTF-8 übernehmen
UPDATE commons_dekodiert_vf SET neu = CONVERT(s USING utf8mb4)
    WHERE LOCATE(_binary'%', s, p) = 0 AND CONVERT(CONVERT(s USING utf8mb4) USING binary) = s;
DELETE FROM commons_dekodiert_vf WHERE neu IS NULL OR neu = alt;

INSERT INTO audit_log (benutzer, aktion, tabelle, datensatz_id, altwert, neuwert, zeitpunkt)
    SELECT 'migration-007', 'UPDATE', 'verlegeort_fotos', k.id,
           JSON_OBJECT('wikimedia_commons', k.alt),
           JSON_OBJECT('wikimedia_commons', k.neu),
           NOW()
    FROM commons_dekodiert_vf k;

UPDATE verlegeort_fotos t
JOIN commons_dekodiert_vf k ON k.id = t.id
SET t.wikimedia_commons = k.neu;

SELECT (SELECT COUNT(*) FROM commons_dekodiert_st) AS stolpersteine_dekodiert,
       (SELECT COUNT(*) FROM commons_dekodiert_vf) AS verlegeort_fotos_dekodiert,
       (SELECT COUNT(*) FROM stolpersteine WHERE wikimedia_commons LIKE '%\%%') AS stolpersteine_mit_prozent_uebrig;

COMMIT;
