-- migra-217 (02/12/2026), pedido por Ángel: «no se pueden repetir envíos de la misma fuente hasta pasada una hora y nunca más de
--  tres en 24», contados por el mismo usuario. Tope por persona y fuente en /enviar (lib/topes.php, envio_tope_persona_fuente):
--  una misma persona (cuenta por user_id, anónimo por anon_key) tiene que dejar pasar send_person_source_gap_min (60) minutos entre
--  dos noticias de la misma fuente (stories.pub_key: dominio sin www o canal de YouTube) y no puede enviar más de
--  send_person_source_per_day (3) de esa fuente en 24 horas. Vale también para las fuentes del catálogo. No se aplica en las
--  plataformas compartidas (send_domain_platforms), al admin ni a los agentes. 0 = sin tope. No cambia ninguna tabla.
--  Además añade la regla a las normas de uso (página «normas» y sus nueve traducciones), en un párrafo detrás del que lleva
--  {senddom} (apartado «Cuánto se puede enviar», migra-215), con dos marcadores nuevos que page_body() sustituye por la config:
--    {sendsrcgap} = send_person_source_gap_min · {sendsrcday} = send_person_source_per_day
--  Si una página ya no lleva {senddom} (editada en admin → Páginas), no se toca: añadir el párrafo a mano.
--  Idempotente: una página que ya lleva {sendsrcday} no se vuelve a tocar.
SET NAMES utf8mb4;

INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('send_person_source_gap_min', '60', 'Tope por persona y fuente (migra-217): minutos que una misma persona tiene que dejar pasar entre dos envios de la misma fuente (dominio o canal de YouTube); 0 = sin tope'),
('send_person_source_per_day', '3',  'Tope por persona y fuente (migra-217): noticias de una misma fuente que una persona puede enviar en 24 horas, este o no en el catalogo; 0 = sin tope');

SET @t = '<p>Tampoco vale insistir con la misma fuente: cada persona tiene que dejar pasar {sendsrcgap} minutos entre dos noticias de un mismo medio y no puede enviar más de {sendsrcday} de ese medio en 24 horas, esté o no en el catálogo.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Tampoc no val insistir amb la mateixa font: cada persona ha de deixar passar {sendsrcgap} minuts entre dues notícies d''un mateix mitjà i no en pot enviar més de {sendsrcday} d''aquell mitjà en 24 hores, sigui o no al catàleg.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.ca' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Tampouco vale insistir coa mesma fonte: cada persoa ten que deixar pasar {sendsrcgap} minutos entre dúas novas dun mesmo medio e non pode enviar máis de {sendsrcday} dese medio en 24 horas, estea ou non no catálogo.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.gl' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Iturri berarekin tematzeak ere ez du balio: pertsona bakoitzak {sendsrcgap} minutu utzi behar ditu hedabide bereko bi albisteren artean, eta ezin ditu hedabide horretako {sendsrcday} albiste baino gehiago bidali 24 orduan, katalogoan egon ala ez.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.eu' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Nor can anyone keep pushing the same source: each person must leave {sendsrcgap} minutes between two stories from the same outlet and cannot submit more than {sendsrcday} from that outlet in 24 hours, whether or not it is in the catalogue.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.en' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Inutile non plus d''insister avec la même source : chaque personne doit laisser passer {sendsrcgap} minutes entre deux articles d''un même média et ne peut pas en envoyer plus de {sendsrcday} de ce média en 24 heures, qu''il figure ou non au catalogue.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.fr' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Auch dieselbe Quelle immer wieder einzusenden geht nicht: Jede Person muss zwischen zwei Nachrichten desselben Mediums {sendsrcgap} Minuten vergehen lassen und kann in 24 Stunden höchstens {sendsrcday} Nachrichten dieses Mediums einsenden, ob es im Katalog steht oder nicht.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.de' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Non vale nemmeno insistere con la stessa fonte: ogni persona deve lasciar passare {sendsrcgap} minuti tra due notizie della stessa testata e non può inviarne più di {sendsrcday} di quella testata in 24 ore, che sia o no nel catalogo.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.it' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Também não vale insistir com a mesma fonte: cada pessoa tem de deixar passar {sendsrcgap} minutos entre duas notícias de um mesmo meio e não pode enviar mais de {sendsrcday} desse meio em 24 horas, esteja ou não no catálogo.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.pt' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;

SET @t = '<p>Aynı kaynakta ısrar etmek de olmaz: herkes aynı yayından iki haber arasında {sendsrcgap} dakika beklemelidir ve 24 saatte o yayından en fazla {sendsrcday} haber gönderebilir; yayın katalogda olsa da olmasa da.</p>';
UPDATE pages SET body = CONCAT(LEFT(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 3), '\n', @t, SUBSTRING(body, LOCATE('</p>', body, LOCATE('{senddom}', body)) + 4))
 WHERE slug = 'normas.tr' AND body NOT LIKE '%{sendsrcday}%' AND LOCATE('{senddom}', body) > 0 AND LOCATE('</p>', body, LOCATE('{senddom}', body)) > 0;
