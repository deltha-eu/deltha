-- migra-221 (03/12/2026): arreglos de Sigfrid tras tres respuestas malas en el Chat (#676, #678 y #681).
--  En el código (lib/sigfrid.php, lib/chat.php, lib/i18n.php): contesta en el idioma de la pregunta y no en el de la interfaz de quien
--  pregunta; el «#39» de un apóstrofo ya no sale como cita de mensaje; la respuesta directa con la config exige que el parámetro
--  explique al menos el 40 % de la pregunta; y el modelo del PC recibe también las normas de uso (/normas).
--  Aquí: 1) sigfrid_normas_max, cuánto texto de las normas va en el paquete; 2) dos retoques al prompt de la tarea «sigfrid»:
--  las dudas sobre normas y moderación SON de Deltha (el modelo contestó FUERA_DE_DELTHA a «¿puede haber sido moderado por llevar
--  un enlace?»), y «no hables de moderación» pasa a ser «no juzgues decisiones concretas». Solo toca el prompt si conserva esas
--  frases tal cual (si se ha editado en admin → IA, no hace nada). Idempotente.
SET NAMES utf8mb4;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('sigfrid_normas_max',  '4000', 'Caracteres de las normas de uso (/normas) que Sigfrid pasa al modelo del PC junto con las reglas, para poder contestar que se puede enviar o comentar; 0 = no se incluyen');

UPDATE ia_tasks SET system_prompt = REPLACE(system_prompt, 'medios, usuarios, aura y su funcionamiento.', 'medios, usuarios, aura, normas de uso, moderación (qué se publica, qué se oculta y por qué) y su funcionamiento.')
 WHERE task_key = 'sigfrid' AND system_prompt LIKE '%medios, usuarios, aura y su funcionamiento.%';

UPDATE ia_tasks SET system_prompt = REPLACE(system_prompt, 'no hables de moderación.', 'no juzgues decisiones de moderación sobre personas o mensajes concretos (cómo funciona la moderación y qué dicen las normas sí lo explicas, con lo que haya en [reglas] y [normas] del paquete).')
 WHERE task_key = 'sigfrid' AND system_prompt LIKE '%no hables de moderación.%';
