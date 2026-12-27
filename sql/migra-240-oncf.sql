-- migra-240 (27/12/2026): federacion de comentarios con otros sitios por el protocolo ONCF 1.0.0-draft.3
-- (github.com/rafapedroche/oncf-protocol). Pedido por Angel. Codigo en lib/oncf.php, lib/oncf-out.php, public/oncf.php y /federacion.
--
--  oncf_peers      un sitio con el que se habla: su documento de descubrimiento, el acuerdo (relationship_id, agreement_id),
--                  las reglas pactadas a mano (que enlaces se le ensenan, respuestas cruzadas, avatar, IPs) y las pausas.
--  oncf_requests   negociaciones (federation.request): las que llegan (in) y las que inicia Deltha (out).
--  oncf_ops        idempotencia de todo lo que llega: una fila por (remitente, operation_id) con su huella y su resultado.
--  oncf_streams    por comentario ajeno: hasta que secuencia se ha consumido y si esta borrado (lapida permanente).
--  oncf_comments   el comentario ajeno tal como llego; comment_id = su copia en comments cuando hay envio con esa noticia.
--  oncf_local      comentarios de Deltha que salen: su UUID publico y la URL de la noticia, fijados al exportarlo.
--  oncf_exports    a que par se ha mandado cada uno y con que secuencia va.
--  oncf_outbox     cola de salida (create, update, delete, skip) con reintentos.
--  oncf_blocks     autores ajenos bloqueados (dominio + author_id).
--  oncf_nonces     nonces ya vistos (proteccion contra repeticiones, 10 minutos como minimo).
--  oncf_log        registro de lo que entra y sale, para el panel.
--  comments.oncf   1 = el comentario viene de otro sitio (no es de nadie de Deltha: ni aura, ni votos, ni cuenta para el ciclo).
--
-- La clave privada NO va aqui: seccion [oncf] de /etc/deltha/config.ini (php scripts/oncf.php --clave la genera).
-- Arranca apagado (oncf_on = 0). Se puede ejecutar mas de una vez.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS oncf_peers (
  peer_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  domain          VARCHAR(190) CHARACTER SET ascii NOT NULL,
  status          ENUM('ninguna','preparada','activa','revocada') NOT NULL DEFAULT 'ninguna' COMMENT 'preparada = Deltha ya acepta lo suyo pero aun no envia (espera la confirmacion)',
  relationship_id CHAR(36) CHARACTER SET ascii DEFAULT NULL,
  agreement_id    CHAR(36) CHARACTER SET ascii DEFAULT NULL,
  link_comment    TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'acordado: Deltha enlaza al comentario original',
  link_site       TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'acordado: Deltha enlaza al sitio de origen',
  link_profile    TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'acordado: Deltha enlaza al perfil del autor (hace falta profile_tpl)',
  profile_tpl     VARCHAR(255) DEFAULT NULL COMMENT 'URL del perfil acordada, con {author_id} o {author_name}',
  cross_replies   TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'acordado: respuestas a comentarios del otro sitio (OEP-cross-origin-replies)',
  avatar_ext      TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'acordado: se manda x_ext.author_avatar_url',
  ip_allow        VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'IPs o rangos desde los que puede enviar (vacio = sin restriccion)',
  out_paused      TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = Deltha no le envia nada nuevo (los borrados salen igual)',
  in_accepting    TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = Deltha no le acepta operaciones nuevas (los borrados entran igual)',
  prepared_until  DATETIME DEFAULT NULL,
  active_since    DATETIME DEFAULT NULL COMMENT 'solo salen los comentarios escritos desde aqui',
  peer_out_status ENUM('active','paused') NOT NULL DEFAULT 'active' COMMENT 'lo que el par ha anunciado con federation.pause / resume',
  ctl_seq_in      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ctl_seq_out     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  discovery       MEDIUMTEXT,
  discovery_at    DATETIME DEFAULT NULL,
  health          TEXT,
  health_at       DATETIME DEFAULT NULL,
  health_ok       TINYINT(1) NOT NULL DEFAULT 0,
  health_err      VARCHAR(255) DEFAULT NULL,
  notes           VARCHAR(500) DEFAULT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (peer_id),
  UNIQUE KEY uq_oncf_peers_domain (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_requests (
  req_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  direction      ENUM('in','out') NOT NULL,
  peer_domain    VARCHAR(190) CHARACTER SET ascii NOT NULL,
  operation_id   CHAR(36) CHARACTER SET ascii NOT NULL,
  state          ENUM('pending','accepted','confirmed','rejected','expired','cancelled') NOT NULL DEFAULT 'pending',
  agreement_id   CHAR(36) CHARACTER SET ascii DEFAULT NULL,
  approved_at    DATETIME DEFAULT NULL COMMENT 'UTC',
  decided_at     DATETIME DEFAULT NULL COMMENT 'UTC',
  expires_at     DATETIME DEFAULT NULL COMMENT 'UTC',
  body           MEDIUMTEXT COMMENT 'out: el cuerpo exacto de la solicitud, que se reenvia tal cual al sondear',
  endpoint       VARCHAR(500) DEFAULT NULL,
  contact_emails VARCHAR(1400) DEFAULT NULL,
  confirm_id     CHAR(36) CHARACTER SET ascii DEFAULT NULL,
  confirm_body   TEXT,
  confirm_done   TINYINT(1) NOT NULL DEFAULT 0,
  cancel_id      CHAR(36) CHARACTER SET ascii DEFAULT NULL,
  cancel_body    TEXT,
  last_code      VARCHAR(60) DEFAULT NULL,
  next_poll      DATETIME DEFAULT NULL,
  created        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (req_id),
  UNIQUE KEY uq_oncf_requests_op (direction, peer_domain, operation_id),
  KEY idx_oncf_requests_state (state, next_poll)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_ops (
  sender       VARCHAR(190) CHARACTER SET ascii NOT NULL,
  operation_id CHAR(36) CHARACTER SET ascii NOT NULL,
  fingerprint  CHAR(64) CHARACTER SET ascii NOT NULL,
  kind         VARCHAR(24) CHARACTER SET ascii NOT NULL,
  oncf_id      VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  seq          BIGINT UNSIGNED DEFAULT NULL COMMENT 'secuencia reservada; NULL si se rechazo antes de admitirla',
  state        ENUM('pendiente','final','caducada') NOT NULL DEFAULT 'final',
  http         SMALLINT UNSIGNED NOT NULL DEFAULT 200,
  status       VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT '',
  code         VARCHAR(40) CHARACTER SET ascii NOT NULL DEFAULT '',
  details      TEXT,
  payload      MEDIUMTEXT COMMENT 'la operacion en espera de un hueco de secuencia; se vacia al procesarla o a los 7 dias',
  admitted     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed    DATETIME DEFAULT NULL,
  PRIMARY KEY (sender, operation_id),
  UNIQUE KEY uq_oncf_ops_seq (sender, oncf_id, seq),
  KEY idx_oncf_ops_state (state, admitted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_streams (
  oncf_id    VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  sender     VARCHAR(190) CHARACTER SET ascii NOT NULL,
  watermark  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  deleted    TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'lapida: borrado para siempre',
  delete_seq BIGINT UNSIGNED DEFAULT NULL,
  suppressed TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'el create se consumio sin guardar nada (autor bloqueado o padre desconocido)',
  PRIMARY KEY (oncf_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_comments (
  rc_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  oncf_id      VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  domain       VARCHAR(190) CHARACTER SET ascii NOT NULL,
  author_id    VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  author_name  VARCHAR(200) NOT NULL,
  content      MEDIUMTEXT NOT NULL,
  language     VARCHAR(35) CHARACTER SET ascii NOT NULL DEFAULT 'und',
  published_at VARCHAR(40) CHARACTER SET ascii NOT NULL COMMENT 'tal como llego (UTC, con Z)',
  published    DATETIME NOT NULL COMMENT 'la misma, en la hora del servidor',
  updated_at   VARCHAR(40) CHARACTER SET ascii DEFAULT NULL,
  comment_url  VARCHAR(2048) DEFAULT NULL,
  in_reply_to  VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  parent_gone  TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'respondia a un comentario ya borrado',
  bot          TINYINT(1) NOT NULL DEFAULT 0,
  avatar_url   VARCHAR(2048) DEFAULT NULL,
  media        MEDIUMTEXT COMMENT 'JSON: images, videos, links',
  upvotes      INT UNSIGNED DEFAULT NULL,
  downvotes    INT UNSIGNED DEFAULT NULL,
  news_url     VARCHAR(2048) NOT NULL,
  news_key     VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'url_key() de news_url, para casarla con stories.url_key',
  comment_id   INT UNSIGNED DEFAULT NULL COMMENT 'su copia en comments; NULL = aun no hay envio con esa noticia',
  received     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (rc_id),
  UNIQUE KEY uq_oncf_comments_id (oncf_id),
  KEY idx_oncf_comments_key (news_key, comment_id),
  KEY idx_oncf_comments_comment (comment_id),
  KEY idx_oncf_comments_author (domain, author_id(120)),
  CONSTRAINT fk_oncf_comments_comment_id FOREIGN KEY (comment_id) REFERENCES comments (comment_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_local (
  comment_id  INT UNSIGNED NOT NULL COMMENT 'sin clave foranea: si el comentario se purga, aun hay que mandar su borrado',
  uuid        CHAR(36) CHARACTER SET ascii NOT NULL,
  story_id    INT UNSIGNED NOT NULL,
  news_url    VARCHAR(700) NOT NULL,
  synced_edit DATETIME DEFAULT NULL,
  deleted     TINYINT(1) NOT NULL DEFAULT 0,
  created     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (comment_id),
  UNIQUE KEY uq_oncf_local_uuid (uuid),
  KEY idx_oncf_local_deleted (deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_exports (
  comment_id INT UNSIGNED NOT NULL,
  peer_id    INT UNSIGNED NOT NULL,
  state      ENUM('activo','omitido','borrado') NOT NULL DEFAULT 'activo' COMMENT 'omitido = no se le manda (respuesta a otro sitio, o el alta fue rechazada)',
  next_seq   BIGINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (comment_id, peer_id),
  KEY idx_oncf_exports_peer (peer_id),
  CONSTRAINT fk_oncf_exports_peer_id FOREIGN KEY (peer_id) REFERENCES oncf_peers (peer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_outbox (
  out_id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  peer_id      INT UNSIGNED NOT NULL,
  comment_id   INT UNSIGNED NOT NULL,
  operation_id CHAR(36) CHARACTER SET ascii NOT NULL,
  kind         ENUM('create','update','delete','skip') NOT NULL,
  seq          BIGINT UNSIGNED DEFAULT NULL COMMENT 'se asigna al enviarla por primera vez y ya no cambia',
  data         MEDIUMTEXT COMMENT 'JSON del comentario (create, update) antes de enviarla',
  body         MEDIUMTEXT COMMENT 'el cuerpo exacto enviado: los reintentos mandan lo mismo',
  state        ENUM('cola','enviada','hecha','fallida','anulada') NOT NULL DEFAULT 'cola',
  tries        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_try     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  first_sent   DATETIME DEFAULT NULL,
  http         SMALLINT UNSIGNED DEFAULT NULL,
  code         VARCHAR(60) DEFAULT NULL,
  created      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (out_id),
  UNIQUE KEY uq_oncf_outbox_op (operation_id),
  KEY idx_oncf_outbox_cola (peer_id, state, next_try),
  KEY idx_oncf_outbox_comment (comment_id, peer_id, out_id),
  CONSTRAINT fk_oncf_outbox_peer_id FOREIGN KEY (peer_id) REFERENCES oncf_peers (peer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_blocks (
  domain    VARCHAR(190) CHARACTER SET ascii NOT NULL,
  author_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  name      VARCHAR(200) DEFAULT NULL,
  by_user   INT UNSIGNED DEFAULT NULL,
  created   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (domain, author_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_nonces (
  sender VARCHAR(190) CHARACTER SET ascii NOT NULL,
  nonce  VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  seen   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (sender, nonce),
  KEY idx_oncf_nonces_seen (seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oncf_log (
  log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dir    ENUM('in','out') NOT NULL,
  peer   VARCHAR(190) NOT NULL DEFAULT '',
  kind   VARCHAR(40) NOT NULL DEFAULT '',
  http   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  code   VARCHAR(60) NOT NULL DEFAULT '',
  ref    VARCHAR(255) NOT NULL DEFAULT '',
  detail VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (log_id),
  KEY idx_oncf_log_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comments' AND COLUMN_NAME = 'oncf');
SET @sql = IF(@ya = 0, "ALTER TABLE comments ADD COLUMN oncf TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'comentario federado: viene de otro sitio por ONCF (migra-240)' AFTER deleted", "SELECT 'comments.oncf ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('oncf_on',            '0',         'ONCF (migra-240): 1 = Deltha federa comentarios con los sitios acordados en /federacion; 0 = apagado (ni publica el documento de descubrimiento)'),
('oncf_domain',        'deltha.eu', 'ONCF: dominio con el que Deltha se identifica (sin https ni barras). No cambiarlo con relaciones activas'),
('oncf_auto_requests', '1',         'ONCF: 1 = se admiten solicitudes de federacion firmadas (la aprobacion sigue siendo a mano en /federacion); 0 = solo acuerdos a mano'),
('oncf_contact',       'info@deltha.eu', 'ONCF: correos de contacto que se publican en el documento de descubrimiento, separados por comas (5 como mucho)'),
('oncf_languages',     'es,en,ca,gl,eu,pt,fr,de,it', 'ONCF: idiomas de comentarios que se anuncian (orientativo; no se rechaza por idioma)'),
('oncf_out_delay_min', '5',         'ONCF: minutos que espera un comentario antes de salir hacia los otros sitios'),
('oncf_per_tick',      '20',        'ONCF: operaciones que se envian como mucho a cada sitio en cada pasada del cron'),
('oncf_rate_per_min',  '600',       'ONCF: peticiones por minuto que se admiten de cada sitio'),
('oncf_match_key',     '1',         'ONCF: 1 = si la URL de la noticia no coincide letra por letra, se casa por la clave de duplicados de Deltha (www, barra final, /amp); 0 = solo URL exacta, con o sin barra final'),
('oncf_timeout',       '15',        'ONCF: segundos de espera por llamada a otro sitio'),
('oncf_key_created',   '',          'ONCF: fecha (UTC) de la clave publicada; la apunta scripts/oncf.php'),
('oncf_extra_keys',    '',          'ONCF: JSON con claves publicas adicionales (rotacion o revocadas) que se publican junto a la activa');
INSERT IGNORE INTO config (ckey, cvalue, descr)
SELECT 'oncf_scan_id', COALESCE(MAX(comment_id), 0), 'ONCF: ultimo comentario ya revisado para exportar (lo mueve el cron)' FROM comments;
