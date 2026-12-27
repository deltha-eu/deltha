-- migra-242 (27/12/2026): acuse de lectura en los mensajes privados (pedido por Ángel).
--  · config.msg_read_receipts (1): 1 = en la conversación, cada mensaje propio dice «no leído» o «leído <fecha y hora>»
--    según messages.read_at (se rellena al abrir el destinatario la conversación, migra-014); 0 = no se muestra.
-- Idempotente.
SET NAMES utf8mb4;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('msg_read_receipts', '1', 'Mostrar en los mensajes privados propios si el destinatario ya los ha leido (1 = si; 0 = no)');
