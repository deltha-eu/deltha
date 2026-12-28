-- migra-243 (28/12/2026): la firma de los comentarios federados pasa de «nombre@dominio» a «nombre (dominio)». Pedido por Angel.
--
-- nombre@dominio se leia como una direccion de correo o como una mencion. Desde hoy oncf_alias() (lib/oncf.php) y el hilo
-- (comment_block_fed, lib/render.php) escriben «nombre (dominio)». Esto rehace comments.alias de los que ya estan guardados, con
-- el mismo recorte que oncf_alias(): el nombre se corta para que todo quepa en los 48 caracteres de la columna.
-- Los puntos suspensivos del recorte van en hexadecimal para no depender del juego de caracteres con que se ejecute el fichero.
-- No toca los borrados (su firma es «—») ni nada que no sea federado. Se puede ejecutar mas de una vez: da el mismo resultado.

UPDATE comments c
  JOIN oncf_comments o ON o.comment_id = c.comment_id
   SET c.alias = CONCAT(
         IF(CHAR_LENGTH(TRIM(o.author_name)) > GREATEST(4, 45 - CHAR_LENGTH(o.domain)),
            CONCAT(LEFT(TRIM(o.author_name), GREATEST(4, 45 - CHAR_LENGTH(o.domain)) - 1), CONVERT(0xE280A6 USING utf8mb4)),
            IF(TRIM(o.author_name) = '', 'Anonymous', TRIM(o.author_name))),
         ' (', LEFT(o.domain, 41), ')')
 WHERE c.oncf = 1 AND c.deleted = 0;
