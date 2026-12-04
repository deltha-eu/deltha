-- migra-224 (04/12/2026): etiquetas de los favoritos (lib/etiquetas.php).
--  · fav_tags: el vocabulario, COMÚN a todos los lectores. La primera persona que escribe una etiqueta la deja (name, tal cual);
--    slug es la clave que decide si dos escritas distinto son la misma (minúsculas, sin tildes; etq_slug()). Va en utf8mb4_bin
--    para que «año» y «ano» no choquen. Los moderadores corrigen el nombre en /moderacion?t=etiquetas.
--  · fav_story_tags: qué etiquetas ha puesto cada lector a cada favorito suyo. Cuelga de favorites: al quitar el favorito, o al
--    borrar la etiqueta, la fila se va sola.
--  Idempotente.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS fav_tags (
  `tag_id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'como la escribió el primero, o como la corrigió un moderador',
  `slug` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'clave: minúsculas, sin tildes (etq_slug)',
  `created_by` int unsigned DEFAULT NULL COMMENT 'quien la escribió primero',
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`tag_id`),
  UNIQUE KEY `uk_fav_tags_slug` (`slug`),
  KEY `k_fav_tags_created_by` (`created_by`),
  CONSTRAINT `fk_fav_tags_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fav_story_tags (
  `user_id` int unsigned NOT NULL,
  `story_id` int unsigned NOT NULL,
  `tag_id` int unsigned NOT NULL,
  PRIMARY KEY (`user_id`,`story_id`,`tag_id`),
  KEY `k_fav_story_tags_tag` (`tag_id`,`user_id`),
  CONSTRAINT `fk_fav_story_tags_favorite` FOREIGN KEY (`user_id`,`story_id`) REFERENCES `favorites` (`user_id`,`story_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_fav_story_tags_tag_id` FOREIGN KEY (`tag_id`) REFERENCES `fav_tags` (`tag_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
