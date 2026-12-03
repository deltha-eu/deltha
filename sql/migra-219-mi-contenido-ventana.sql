-- migra-219 (03/12/2026): ventana de tiempo en «Mi selección» (/mi-contenido, PR #188).
--  La página contaba y ordenaba en cada visita todo lo publicado por lo que sigue el usuario: con 200.000 filas en
--  source_items, entre 1 y 2 s por página. Ahora solo entra lo de los últimos mi_contenido_days días (30; 0 = todo), y el
--  índice idx_source_date (source_id, pub_date) deja contar y ordenar por fecha sin leer las filas (idx_phase_date lleva
--  `phase` en medio y no sirve para acotar por fecha). Con eso la vista por defecto baja a ~0,07 s con los mismos datos.
--  Idempotente: el índice solo se crea si no existe.
SET NAMES utf8mb4;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('mi_contenido_days', '30', 'Mi seleccion (/mi-contenido, migra-219): solo entra lo publicado en los ultimos N dias por las fuentes, comunidades y foros que se siguen; 0 = todo (lento con muchas noticias)');

SET @ya = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'source_items' AND INDEX_NAME = 'idx_source_date');
SET @sql = IF(@ya = 0, 'ALTER TABLE source_items ADD KEY idx_source_date (source_id, pub_date)', 'SELECT ''idx_source_date ya presente''');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
