-- migra-227 (06/12/2026): para contar en Admin → Internas cuánta gente usa el modo hacker.
--  El modo hacker es una cookie del navegador (ddd_hacker), no un dato de la cuenta, así que hasta ahora no se podía contar.
--  users.ui_hacker guarda lo último visto en el navegador de cada usuario con cuenta (lib/app.php lo apunta al entrar, cuando cambia).
--  Empieza a 0 para todos: el recuento vale desde que cada uno vuelva a entrar.
--  Idempotente.
SET NAMES utf8mb4;

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'ui_hacker');
SET @sql = IF(@ya = 0, "ALTER TABLE users ADD COLUMN ui_hacker TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'modo hacker activo en su último navegador (cookie ddd_hacker), solo para el recuento de Admin > Internas (migra-227)' AFTER menu_lugar", "SELECT 'users.ui_hacker ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
