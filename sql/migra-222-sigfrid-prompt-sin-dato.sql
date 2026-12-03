-- migra-222 (03/12/2026): un retoque más al prompt de la tarea «sigfrid» tras la batería con Gemma en producción.
--  A «¿quién fundó Deltha y en qué año?» y «¿cuál es el comentario más reciente?» el modelo contestó FUERA_DE_DELTHA: van de Deltha,
--  solo que el paquete no trae el dato. Se le dice expresamente que eso no es «fuera» y que conteste «Eso no lo sé mirar».
--  Solo toca el prompt si conserva la frase original y aún no lleva el añadido. Idempotente.
SET NAMES utf8mb4;

UPDATE ia_tasks SET system_prompt = REPLACE(system_prompt, 'responde EXACTAMENTE con esta palabra y nada más: FUERA_DE_DELTHA', 'responde EXACTAMENTE con esta palabra y nada más: FUERA_DE_DELTHA
Una pregunta que sí va de Deltha pero cuyo dato no está en el paquete (quién lo fundó, cuántas cuentas hay en total, cuál es el último comentario…) NO es FUERA_DE_DELTHA: contéstala como se dice a continuación.')
 WHERE task_key = 'sigfrid' AND system_prompt LIKE '%responde EXACTAMENTE con esta palabra y nada más: FUERA_DE_DELTHA%' AND system_prompt NOT LIKE '%NO es FUERA_DE_DELTHA%';
