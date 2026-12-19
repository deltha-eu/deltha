-- migra-235 (19/12/2026): cambio de correo desde el perfil, con confirmación en la dirección nueva, y limpieza de la lista negra
-- automática de dominios de correo. Pedido por Ángel a raíz del Chat: Sigfrid no sabía decir cómo se cambia el correo (no se podía)
-- y «cualquier email que no sea hotmail, gmail… es temporal».
--
-- 1. users.email_new / email_token / email_sent: la dirección pedida, el token del enlace (/confirmar-correo) y cuándo se envió.
--    users.email no cambia hasta que se abre el enlace, que vale config.token_hours. Las tres a NULL = no hay cambio pendiente.
-- 2. banned_domains: fuera las entradas «auto: la web no responde…» (las que metía el registro, added_by NULL). Desde hoy el
--    registro no veta dominios por su cuenta (lib/mail.php, email_rejected): un dominio con MX se admite aunque su web no responda.
--    Lo que vetó moderación a mano no se toca.
-- Se puede ejecutar más de una vez.

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email_new');
SET @sql = IF(@ya = 0, "ALTER TABLE users ADD COLUMN email_new VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'correo nuevo pendiente de confirmar desde el perfil (migra-235); NULL = ninguno' AFTER reset_sent", "SELECT 'users.email_new ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email_token');
SET @sql = IF(@ya = 0, "ALTER TABLE users ADD COLUMN email_token CHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER email_new", "SELECT 'users.email_token ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email_sent');
SET @sql = IF(@ya = 0, "ALTER TABLE users ADD COLUMN email_sent DATETIME DEFAULT NULL AFTER email_token", "SELECT 'users.email_sent ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

DELETE FROM banned_domains WHERE added_by IS NULL AND reason LIKE 'auto:%';
