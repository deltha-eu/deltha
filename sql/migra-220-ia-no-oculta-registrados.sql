-- migra-220 (03/12/2026), pedido por Ángel: la IA moderadora ocultó provisionalmente el comentario de un usuario registrado
--  (un enlace normal de YouTube que tomó por afiliación) y «solo es de los anónimos». Desde ahora mod_auto_hide solo oculta lo
--  que escribe quien no tiene cuenta; lo de los usuarios registrados se señala en /moderacion y lo decide una persona
--  (mod_apply_verdict, lib/moderacion.php). mod_hide_registered = 1 lo devuelve a como estaba. No cambia ninguna tabla ni
--  restaura lo que ya esté oculto: eso se hace con «Restaurar» en /moderacion.
SET NAMES utf8mb4;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('mod_hide_registered', '0',    '1 = la IA puede ocultar provisionalmente (mod_auto_hide) tambien lo que escriben los usuarios registrados; 0 = solo lo de los anonimos: lo de quien tiene cuenta se señala y lo decide un moderador');
