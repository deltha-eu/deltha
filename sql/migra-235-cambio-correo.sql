-- migra-235 (19/12/2026): cambio de correo desde el perfil, con confirmación en la dirección nueva. Pedido por Ángel a raíz del Chat:
-- preguntaron a Sigfrid cómo se cambia el correo y no había forma de hacerlo.
--
-- users.email_new / email_token / email_sent: la dirección pedida, el token del enlace (/confirmar-correo) y cuándo se envió.
-- users.email no cambia hasta que se abre el enlace, que vale config.token_hours. email_new a NULL = no hay cambio pendiente.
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
