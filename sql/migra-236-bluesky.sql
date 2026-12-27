-- migra-236 (20/12/2026): Deltha publica en Bluesky lo que llega a portada. Pedido por Ángel.
--
-- bluesky_posts: un envío por fila desde que el ciclo lo sube a portada; el cron lo publica (lib/bluesky.php, bluesky_tick).
--   status: pendiente → publicado | error (agotó bluesky_max_tries) | caducado (pasó bluesky_max_hours sin salir) | omitido (ya no estaba en portada).
-- bluesky_session: los tokens de la sesión (una sola fila) para no abrir una por publicación; createSession tiene un tope diario bajo.
-- La cuenta y su contraseña de aplicación NO van aquí: sección [bluesky] de /etc/deltha/config.ini.
-- Arranca apagado (bluesky_on = 0). Se puede ejecutar más de una vez.

CREATE TABLE IF NOT EXISTS bluesky_posts (
  story_id  INT UNSIGNED NOT NULL,
  status    ENUM('pendiente','publicado','error','caducado','omitido') NOT NULL DEFAULT 'pendiente',
  uri       VARCHAR(255) DEFAULT NULL COMMENT 'at://... de la publicacion',
  error     VARCHAR(255) DEFAULT NULL COMMENT 'ultimo fallo de la API',
  tries     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  tried_at  DATETIME DEFAULT NULL,
  posted_at DATETIME DEFAULT NULL,
  PRIMARY KEY (story_id),
  KEY idx_status_created (status, created),
  CONSTRAINT fk_bluesky_posts_story FOREIGN KEY (story_id) REFERENCES stories (story_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bluesky_session (
  id          TINYINT UNSIGNED NOT NULL DEFAULT 1,
  ident       VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'la cuenta de config.ini con la que se abrio (si cambia, sesion nueva)',
  did         VARCHAR(190) NOT NULL,
  handle      VARCHAR(190) NOT NULL DEFAULT '',
  access_jwt  TEXT NOT NULL,
  refresh_jwt TEXT NOT NULL,
  updated     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('bluesky_on',        '0',    'Bluesky (migra-236): 1 = lo que llega a portada se publica en la cuenta de [bluesky] de config.ini; 0 = apagado'),
('bluesky_portadas',  '',     'Bluesky: portadas que se publican, separadas por comas (medios,substacks,canales); vacio = todas'),
('bluesky_link',      'hilo', 'Bluesky: a donde lleva la tarjeta. hilo = al hilo de Deltha; medio = al articulo del medio (con utm)'),
('bluesky_per_tick',  '2',    'Bluesky: publicaciones como mucho en cada pasada del cron (cada minuto)'),
('bluesky_max_tries', '3',    'Bluesky: intentos antes de dar un envio por fallido'),
('bluesky_max_hours', '6',    'Bluesky: horas que un envio puede esperar a publicarse; pasadas, se deja (una portada vieja no se publica)'),
('bluesky_timeout',   '15',   'Bluesky: segundos de espera por llamada a la API');
