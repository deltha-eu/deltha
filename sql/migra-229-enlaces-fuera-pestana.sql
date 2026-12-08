-- migra-229 (08/12/2026): «Abrir en una pestaña nueva los enlaces que salen de Deltha», casilla del perfil (Lectura), pedida por Ángel.
-- users.ext_blank, por defecto 0: nada cambia para quien no la marque. Con ella, /app/fuera.js abre aparte los enlaces a otras webs
-- y las salidas /ir e /ir-fuente. Se puede ejecutar más de una vez.

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'ext_blank');
SET @sql = IF(@ya = 0, "ALTER TABLE users ADD COLUMN ext_blank TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = los enlaces que salen de Deltha se abren en una pestaña nueva (migra-229)' AFTER fuentes_orden", "SELECT 'users.ext_blank ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
