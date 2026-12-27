-- migra-237 (21/12/2026): Deltha publica en su canal de Telegram lo que llega a portada. Pedido por Angel. Mismo patron que Bluesky (migra-236).
--
-- telegram_posts: un envio por fila desde que el ciclo lo sube a portada; el cron lo manda al canal (lib/telegram.php, telegram_tick).
--   status: pendiente → publicado | error (agoto telegram_max_tries) | caducado (paso telegram_max_hours sin salir) | omitido (ya no estaba en portada).
-- El token del bot NO va aqui: seccion [telegram] de /etc/deltha/config.ini.
-- Arranca apagado (telegram_on = 0). Se puede ejecutar mas de una vez.

CREATE TABLE IF NOT EXISTS telegram_posts (
  story_id   INT UNSIGNED NOT NULL,
  status     ENUM('pendiente','publicado','error','caducado','omitido') NOT NULL DEFAULT 'pendiente',
  message_id BIGINT NOT NULL DEFAULT 0 COMMENT 'id del mensaje en el canal',
  error      VARCHAR(255) DEFAULT NULL COMMENT 'ultimo fallo de la API',
  tries      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  tried_at   DATETIME DEFAULT NULL,
  posted_at  DATETIME DEFAULT NULL,
  PRIMARY KEY (story_id),
  KEY idx_status_created (status, created),
  CONSTRAINT fk_telegram_posts_story FOREIGN KEY (story_id) REFERENCES stories (story_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('telegram_on',        '0',          'Telegram (migra-237): 1 = lo que llega a portada se manda al canal con el bot de [telegram] de config.ini; 0 = apagado'),
('telegram_chat',      '@deltha_eu', 'Telegram: canal donde se publica, @nombre o su numero (-100...). El bot tiene que ser administrador con permiso para publicar'),
('telegram_portadas',  '',           'Telegram: portadas que se publican, separadas por comas (medios,substacks,canales); vacio = todas'),
('telegram_link',      'hilo',       'Telegram: a donde lleva el titular. hilo = al hilo de Deltha; medio = al articulo del medio (con utm), y el hilo aparte'),
('telegram_lead',      '280',        'Telegram: caracteres de entradilla bajo el titular (0 = sin entradilla)'),
('telegram_per_tick',  '2',          'Telegram: mensajes como mucho en cada pasada del cron (cada minuto)'),
('telegram_max_tries', '3',          'Telegram: intentos antes de dar un envio por fallido'),
('telegram_max_hours', '6',          'Telegram: horas que un envio puede esperar a publicarse; pasadas, se deja'),
('telegram_timeout',   '20',         'Telegram: segundos de espera por llamada a la API');
