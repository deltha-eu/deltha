-- migra-234 (11/12/2026): el buscador del perfil (/u/<nick>?q=, PR #224) solo enseña los mensajes del Chat de otra persona a
--  registrados con aura mayor de 10, pedido por Ángel. El Chat es público, pero listarlo por persona y sin límite de antigüedad
--  no es para cualquiera que pase: sin sesión no salen nunca; el dueño del perfil, los moderadores y el admin los ven siempre.
--  El umbral es la clave perfil_busca_chat_aura (estricto: mayor que). Sin tablas ni columnas nuevas.
--  Se puede ejecutar más de una vez (INSERT IGNORE: no pisa lo ya guardado).
SET NAMES utf8mb4;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('perfil_busca_chat_aura', '10', 'Buscador del perfil (migra-234): aura por encima de la cual un registrado ve tambien los mensajes del Chat de otra persona al buscar en su perfil; el dueño, moderadores y admin, siempre; sin sesion, nunca');
