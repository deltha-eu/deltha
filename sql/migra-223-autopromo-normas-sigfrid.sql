-- migra-223 (03/12/2026), decidido por Ángel: la autopublicidad abierta está permitida dentro de los topes de envío; lo único que
--  se prohíbe es la publicidad encubierta. Hasta ahora las normas solo nombraban «publicidad encubierta» (en «Hacer trampas») y
--  Sigfrid contestaba «no» a «¿puedo enviar publicidad de mi empresa?» estirando esa frase.
--  1) Normas de uso («normas» y sus nueve traducciones): un párrafo <p id="autopromo"> detrás del que lleva {sendsrcday}
--     (apartado «Cuánto se puede enviar», migra-217). Si una página ya no lleva {sendsrcday} (editada en admin → Páginas),
--     no se toca: añadir el párrafo a mano. Idempotente: una página que ya lleva id="autopromo" no se vuelve a tocar.
--  2) Prompt de la tarea «sigfrid», tras la batería con Gemma del 03/12 (52 de 53): una duda sobre si algo está permitido no es
--     FUERA_DE_DELTHA aunque nombre un negocio de fuera; no se enseñan nombres internos del paquete; no se mezclan idiomas.
--     Solo toca el prompt si conserva la frase de migra-222 y aún no lleva el añadido. Idempotente.
--  No cambia ninguna tabla.
SET NAMES utf8mb4;

SET @t = '<p id="autopromo">Enviar lo propio —tu medio, tu blog, tu empresa o tus servicios— está permitido si se hace a cara descubierta y dentro de estos topes. Lo que no cabe es la publicidad encubierta: la que se hace pasar por otra cosa o esconde quién está detrás.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Enviar el que és propi —el teu mitjà, el teu blog, la teva empresa o els teus serveis— està permès si es fa a cara descoberta i dins d''aquests límits. El que no hi cap és la publicitat encoberta: la que es fa passar per una altra cosa o amaga qui hi ha al darrere.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.ca' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Enviar o propio —o teu medio, o teu blog, a túa empresa ou os teus servizos— está permitido se se fai a cara descuberta e dentro destes topes. O que non cabe é a publicidade encuberta: a que se fai pasar por outra cousa ou agocha quen está detrás.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.gl' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Norberarena bidaltzea —zure hedabidea, zure bloga, zure enpresa edo zure zerbitzuak— zilegi da, argi eta garbi egiten bada eta muga hauen barruan. Lekurik ez duena ezkutuko publizitatea da: beste zerbaiten itxura hartzen duena edo atzean nor dagoen ezkutatzen duena.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.eu' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Submitting your own work — your outlet, your blog, your company or your services — is allowed as long as you do it openly and within these limits. What has no place here is covert advertising: the kind that passes itself off as something else or hides who is behind it.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.en' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Envoyer ce qui est à soi — son média, son blog, son entreprise ou ses services — est permis si on le fait à visage découvert et dans ces limites. Ce qui n''a pas sa place, c''est la publicité déguisée : celle qui se fait passer pour autre chose ou cache qui est derrière.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.fr' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Eigenes einzusenden – das eigene Medium, den eigenen Blog, die eigene Firma oder die eigenen Dienstleistungen – ist erlaubt, wenn es offen und innerhalb dieser Grenzen geschieht. Keinen Platz hat Schleichwerbung: Werbung, die sich als etwas anderes ausgibt oder verbirgt, wer dahintersteht.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.de' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Inviare ciò che è proprio — la tua testata, il tuo blog, la tua azienda o i tuoi servizi — è permesso se lo si fa a viso aperto e dentro questi limiti. Ciò che non trova posto è la pubblicità occulta: quella che si fa passare per altro o nasconde chi c''è dietro.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.it' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Enviar o que é seu — o seu meio, o seu blogue, a sua empresa ou os seus serviços — é permitido se for feito às claras e dentro destes limites. O que não cabe é a publicidade encoberta: a que se faz passar por outra coisa ou esconde quem está por trás.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.pt' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

SET @t = '<p id="autopromo">Kendi işinizi göndermek — yayınınızı, blogunuzu, şirketinizi veya hizmetlerinizi — açıkça ve bu sınırlar içinde yapıldığı sürece serbesttir. Burada yeri olmayan şey gizli reklamdır: kendini başka bir şeymiş gibi gösteren ya da arkasında kimin olduğunu saklayan reklam.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) + 4))
 WHERE slug = 'normas.tr' AND body NOT LIKE '%id="autopromo"%' AND LOCATE('{sendsrcday}', body) > 0 AND LOCATE('</p>', body, LOCATE('{sendsrcday}', body)) > 0;

UPDATE ia_tasks SET system_prompt = REPLACE(system_prompt, 'NO es FUERA_DE_DELTHA: contéstala como se dice a continuación.', 'NO es FUERA_DE_DELTHA: contéstala como se dice a continuación.
Tampoco es FUERA_DE_DELTHA una duda sobre si algo está permitido aquí (publicidad, autopromoción, enlaces, insultos, qué se puede enviar o comentar), aunque nombre un negocio o un asunto de fuera: contéstala con lo que digan [normas] y [reglas]. La publicidad propia hecha a cara descubierta está permitida dentro de los topes de envío; la prohibida es la encubierta.
No enseñes nombres internos del paquete (etiquetas entre corchetes como [reglas] o [normas], claves como eff_pos): di lo mismo con palabras corrientes. No mezcles idiomas: los términos del paquete también se traducen al idioma de la respuesta.')
 WHERE task_key = 'sigfrid' AND system_prompt LIKE '%NO es FUERA_DE_DELTHA: contéstala como se dice a continuación.%' AND system_prompt NOT LIKE '%Tampoco es FUERA_DE_DELTHA%';
