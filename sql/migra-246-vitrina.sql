-- migra-246 (31/12/2026): la publicidad que se lleva desde Jot Down, también en Deltha. Pedido por Angel.
--
-- Deltha es una cabecera más del gestor de anuncios de la red (plugin jd-vitrina, en el WordPress de Jot Down), pero vive en otra
-- máquina: no lee su base de datos. El cron (scripts/promocionar.php → vitrina_tick, lib/vitrina.php) pide cada pocos minutos los
-- anuncios marcados para «deltha», copia las imágenes a /media/vt y devuelve los totales de impresiones y clics.
--   vit_piezas: los anuncios recibidos (solo imagen con enlace). viva = 0: ya no viene del central; se conserva por las estadísticas.
--   vit_grupos: los grupos del central, para elegir «un grupo» en un hueco.
--   vit_huecos: dónde se pinta. Tres zonas: superior (1200×250, desde 721 px de ancho), superior-movil (350×350, hasta 720 px)
--               y lateral (350×350, columna derecha del escritorio). Cada hueco enseña un anuncio concreto o rota los de un grupo.
--               De lateral puede haber varios (admin → Publicidad); tras = detrás de cuántas cajas de la columna (0 = arriba).
--   vit_dia:    impresiones y clics por día, anuncio y zona. Sin cookies, sin IP, sin nada del lector.
-- La clave con la que Deltha firma sus peticiones NO va aquí: sección [vitrina] de /etc/deltha/config.ini.
-- Arranca apagado (vitrina_on = 0) y con los tres huecos sin activar. Se puede ejecutar más de una vez.

CREATE TABLE IF NOT EXISTS vit_piezas (
  pieza_id    INT UNSIGNED NOT NULL COMMENT 'id del anuncio en el central',
  titulo      VARCHAR(190) NOT NULL DEFAULT '',
  origen      VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'URL de la imagen en el central',
  fichero     VARCHAR(80)  NOT NULL DEFAULT '' COMMENT 'copia en /media/vt; vacio = sin copiar todavia',
  ancho       SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'px reales de la imagen',
  alto        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  enlace      VARCHAR(1000) NOT NULL DEFAULT '',
  alt         VARCHAR(255) NOT NULL DEFAULT '',
  peso        TINYINT UNSIGNED NOT NULL DEFAULT 5,
  inicio      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'reloj Unix; 0 = sin fecha',
  fin         INT UNSIGNED NOT NULL DEFAULT 0,
  pestana     TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 = el enlace abre pestana nueva',
  grupos      VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'ids de vit_grupos entre comas: ,3,7,',
  viva        TINYINT UNSIGNED NOT NULL DEFAULT 1,
  error       VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'por que no se pudo copiar la imagen',
  actualizada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (pieza_id),
  KEY idx_viva (viva)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vit_grupos (
  grupo_id INT UNSIGNED NOT NULL COMMENT 'id del grupo en el central',
  nombre   VARCHAR(190) NOT NULL DEFAULT '',
  vivo     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (grupo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vit_huecos (
  hueco_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  zona     ENUM('superior','superior-movil','lateral') NOT NULL,
  activo   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  tipo     ENUM('grupo','pieza') NOT NULL DEFAULT 'grupo',
  ref      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'vit_grupos.grupo_id o vit_piezas.pieza_id; 0 = sin elegir',
  tras     TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'lateral: detras de cuantas cajas de la columna (0 = arriba del todo)',
  PRIMARY KEY (hueco_id),
  KEY idx_zona (zona, activo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vit_dia (
  dia      DATE NOT NULL,
  pieza_id INT UNSIGNED NOT NULL,
  zona     VARCHAR(24) NOT NULL,
  vistas   INT UNSIGNED NOT NULL DEFAULT 0,
  clics    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (dia, pieza_id, zona),
  KEY idx_pieza_dia (pieza_id, dia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- los tres huecos de partida, sin activar (solo si la tabla esta vacia: una segunda pasada no los repite ni resucita los borrados)
INSERT INTO vit_huecos (zona, activo, tipo, ref, tras)
SELECT z.zona, 0, 'grupo', 0, 0
  FROM (SELECT 'superior' AS zona, 1 AS n UNION ALL SELECT 'superior-movil', 2 UNION ALL SELECT 'lateral', 3) z
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT hueco_id FROM vit_huecos LIMIT 1) h)
 ORDER BY z.n;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('vitrina_on',       '0',      'Publicidad (migra-246): 1 = se pintan los huecos activos de admin → Publicidad y el cron lee los anuncios del gestor de Jot Down; 0 = apagado'),
('vitrina_url',      '',       'Publicidad: direccion de red.php en el central (Jot Down → Anuncios → Ajustes → «Cabeceras de fuera»). La clave va en [vitrina] de config.ini'),
('vitrina_cabecera', 'deltha', 'Publicidad: clave de Deltha como cabecera en el gestor de anuncios'),
('vitrina_cada_min', '5',      'Publicidad: cada cuantos minutos lee el cron los anuncios y devuelve las estadisticas'),
('vitrina_leido',    '0',      'Publicidad: reloj Unix de la ultima lectura (lo escribe el cron)'),
('vitrina_estado',   '',       'Publicidad: resultado de la ultima lectura (lo escribe el cron)');
