-- migra-242 (28/12/2026): premoderacion de los comentarios que llegan de un sitio federado (ONCF). Pedido por Angel.
--
-- Hasta ahora todo comentario ajeno se publicaba al llegar y la IA local lo revisaba despues, como a cualquiera. Con
-- oncf_peers.premod = 1, lo que llega de ese sitio entra como pending_mod: no se ve, no cuenta en el hilo ni avisa a nadie, y espera
-- en /moderacion (pestaña IA, «pendiente de aprobar») a que un moderador lo apruebe o lo retire, igual que lo de los anonimos
-- (migra-183). Se marca en /federacion, en las reglas de cada sitio o al aceptar su solicitud. Es una decision de Deltha: no forma
-- parte del acuerdo ni se le comunica al otro sitio, que recibe la misma respuesta de siempre. Lo ya publicado no cambia.
-- Se puede ejecutar mas de una vez.

SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oncf_peers' AND COLUMN_NAME = 'premod');
SET @sql = IF(@ya = 0, "ALTER TABLE oncf_peers ADD COLUMN premod TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = sus comentarios esperan a un moderador antes de publicarse (migra-242); no es parte del acuerdo' AFTER in_accepting", "SELECT 'oncf_peers.premod ya presente'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
