-- migra-230 (08/12/2026): envíos ocultos por usuario (lib/ocultos.php), pedido por Ángel.
--  Cada fila es un envío que ese usuario ha ocultado con el botón «ocultar» de las tarjetas del radar y de las portadas: deja de
--  salirle en esas listas. Solo le afecta a él: no toca los votos, el δ ni lo que ven los demás. Se deshace en /ocultos.
--  (La 229 es users.ext_blank, en la PR #216.) Idempotente.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_hidden_stories (
  `user_id` int unsigned NOT NULL,
  `story_id` int unsigned NOT NULL,
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`story_id`),
  KEY `idx_user_hidden_stories_story` (`story_id`),
  CONSTRAINT `fk_user_hidden_stories_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_user_hidden_stories_story_id` FOREIGN KEY (`story_id`) REFERENCES `stories` (`story_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
