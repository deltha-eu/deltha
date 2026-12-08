-- migra-228 (07/12/2026): aviso al autor de un envío cuando alguien lo comenta (notifications.kind = reply_story, lib/avisos.php).
--  Hasta ahora el autor solo se enteraba si seguía el hilo («Seguir hilos propios», migra-192, apagada de fábrica).
--  Idempotente.
SET NAMES utf8mb4;

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'kind' AND COLUMN_TYPE LIKE '%reply_story%');
SET @sql = IF(@ya = 0, "ALTER TABLE notifications MODIFY kind ENUM('mention_comment','reply_comment','mention_chat','reply_chat','dm','mention_story','thread_comment','mod_message','reply_story') NOT NULL", "SELECT 'notifications.kind ya admite reply_story'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
