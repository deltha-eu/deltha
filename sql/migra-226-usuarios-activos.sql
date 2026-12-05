-- migra-226 (05/12/2026): usuarios activos por día en la analítica (lib/analitica.php).
--  · ana_daily.active_users: navegadores distintos que ese día vieron alguna página con la sesión iniciada (huellas de hits con
--    logged = 1). No guarda qué usuario fue: la analítica sigue sin saber quién es quién. Quien entra desde dos aparatos cuenta dos veces.
--  · Rellena los días ya cerrados desde hits, mientras el detalle siga ahí (analytics_keep_days). Solo toca los que están a 0,
--    para que pasarla otra vez no baje un día cuyo detalle ya se haya podado.
--  Idempotente.
SET NAMES utf8mb4;

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ana_daily' AND COLUMN_NAME = 'active_users');
SET @sql = IF(@ya = 0, "ALTER TABLE ana_daily ADD COLUMN active_users INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'navegadores distintos con la sesión iniciada ese día (migra-226)' AFTER logged", "SELECT 'ana_daily.active_users ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

UPDATE ana_daily d
  JOIN (SELECT DATE(ts) AS day, COUNT(DISTINCT CASE WHEN logged = 1 THEN fp END) AS c FROM hits GROUP BY DATE(ts)) h ON h.day = d.day
   SET d.active_users = h.c
 WHERE d.active_users = 0 AND h.c > 0;
