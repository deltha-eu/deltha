-- migra-233 (11/12/2026): Usenet se ordena en la lista de /foros como un foro más, pedido por Ángel («Usenet también tiene que
--  ser ordenable»). Desde el 10/12/2026 su fila iba siempre la primera. Ahora lleva un orden propio (config usenet_position),
--  que se edita en admin → Foros, en la misma columna «orden» que los foros: 0 = arriba de todo, por delante también de los foros
--  que cada uno sigue (lo que había, y el valor de partida); 1–250 = entre los foros que no se siguen, delante del primero cuyo
--  orden no sea menor. Sin tablas ni columnas nuevas. Se puede ejecutar más de una vez (INSERT IGNORE: no pisa lo ya guardado).
SET NAMES utf8mb4;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('usenet_position', '0', 'Usenet (migra-233): orden de su fila en /foros. 0 = arriba de todo; 1-250 = entre los foros. Se edita en admin → Foros');
