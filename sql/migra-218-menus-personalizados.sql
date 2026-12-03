-- migra-218 (26/11/2026, renumerada el 02/12/2026: main ya tenia la 216 y la 217), rama feature/menus-personalizados: menus personalizables.
--  · user_menu: qué piezas tiene cada menú lógico (principal | herramientas | pie) y en qué orden, por usuario.
--    Sin filas = lo que salga de rail_order (migra-213) o del orden de Deltha.
--  · users.menu_lugar: en qué ubicación va cada menú ('principal=top,herramientas=cuenta,pie=footer').
--    Solo lo usan las skins que declaran reparto en DDD_SKIN_MENUS; el resto sigue con el rail de siempre.
--  · config.menu_nuevo: interruptor general (1 = encendido de fabrica; 0 = camino de siempre). config.menu_user_aura: umbral de aura.
--  Idempotente.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_menu (
  `user_id` int unsigned NOT NULL,
  `menu` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'principal | herramientas | pie',
  `clave` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'clave del catálogo (lib/menu.php)',
  `orden` smallint NOT NULL DEFAULT 0,
  `visible` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = oculta (bandeja «sin usar»)',
  PRIMARY KEY (`user_id`,`menu`,`clave`),
  KEY `k_user_menu_orden` (`user_id`,`menu`,`orden`),
  CONSTRAINT `fk_user_menu_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'menu_lugar');
SET @sql = IF(@ya = 0, "ALTER TABLE users ADD COLUMN menu_lugar VARCHAR(160) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL COMMENT 'reparto de menus elegido por el usuario: principal=top,herramientas=cuenta,pie=footer (migra-218); NULL = el de la skin' AFTER rail_order", "SELECT 'users.menu_lugar ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('menu_nuevo',      '1',  'Menus personalizados (migra-218): 1 = reparto por skin y preferencias del usuario; 0 = camino de siempre (rail)'),
('menu_user_aura',  '10', 'Aura desde la que cada usuario elige y ordena los menus (0 = nadie; moderadores y admin, siempre)');
