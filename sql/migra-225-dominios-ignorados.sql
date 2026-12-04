-- migra-225 (04/12/2026): dominios ignorados por usuario (lib/ignorados.php).
--  Cada fila es un dominio o subdominio cuyos envíos ese usuario no quiere ver en el radar ni en las portadas. Se compara con
--  stories.source (host del enlace sin «www.»); un dominio incluye sus subdominios. La lista solo afecta a su dueño.
--  Idempotente.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_ignored_domains (
  `user_id` int unsigned NOT NULL,
  `domain` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'como stories.source: minúsculas, sin www.',
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`domain`),
  CONSTRAINT `fk_user_ignored_domains_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
