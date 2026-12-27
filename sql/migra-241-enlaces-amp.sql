-- migra-241 (27/12/2026): envios guardados con el enlace de una cache de AMP. Pedido por Angel.
--
-- Llegaban envios como https://www-eldiario-es.cdn.ampproject.org/c/s/www.eldiario.es/x.amp.html (o https://www.google.com/amp/s/…):
-- el enlace es de la cache de AMP de Google, no del medio, y el envio quedaba a nombre de «www-eldiario-es.cdn.ampproject.org»: sin
-- casar con la fuente, sin su tope y sin detectarse como duplicado de la noticia normal. Desde hoy url_limpia() (lib/app.php) los
-- desenvuelve al entrar (url_sin_cache_amp). Esto arregla los que ya estan guardados:
--   · stories.url     → la direccion del medio que va dentro de la ruta («s/» = https; sin ella, http).
--   · stories.source  → el dominio del medio, como source_of().
--   · stories.pub_key → el dominio del medio, si era el de la cache (los canales de YouTube y las claves vacias no se tocan).
--   · stories.url_key → NULL: la recalcula url_key_tick() (scripts/promocionar.php) en la siguiente pasada del cron.
-- De paso: url_key() dejaba «noticia.amp.html» sin el .html y no casaba con «noticia.html»; se vacia la clave de esos envios para
-- que se recalcule. stories.portada no se toca: Moderacion → Fuentes → «Reclasificar envios» los pasa a su portada si hace falta.
-- Se puede ejecutar mas de una vez: lo ya arreglado no vuelve a coincidir.

-- cdn.ampproject.org y bing-amp.com, con https dentro (…/c/s/dominio/…)
UPDATE stories
   SET url     = REGEXP_REPLACE(url, '^https?://[^/?#]+\\.(cdn\\.ampproject\\.org|bing-amp\\.com)/([a-z]{1,3}/)?s/(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))', 'https://', 1, 1, 'i'),
       pub_key = IF(pub_key <=> source, LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 120), pub_key),
       source  = LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 100),
       url_key = NULL
 WHERE url REGEXP '^https?://[^/?#]+\\.(cdn\\.ampproject\\.org|bing-amp\\.com)/([a-z]{1,3}/)?s/(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))';

-- lo mismo, con http dentro (…/c/dominio/…)
UPDATE stories
   SET url     = REGEXP_REPLACE(url, '^https?://[^/?#]+\\.(cdn\\.ampproject\\.org|bing-amp\\.com)/([a-z]{1,3}/)?(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))', 'http://', 1, 1, 'i'),
       pub_key = IF(pub_key <=> source, LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 120), pub_key),
       source  = LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 100),
       url_key = NULL
 WHERE url REGEXP '^https?://[^/?#]+\\.(cdn\\.ampproject\\.org|bing-amp\\.com)/([a-z]{1,3}/)?(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))';

-- el visor de Google: google.com/amp/s/dominio/… (https) y google.com/amp/dominio/… (http)
UPDATE stories
   SET url     = REGEXP_REPLACE(url, '^https?://(www\\.)?google\\.[a-z.]{2,6}/amp/s/(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))', 'https://', 1, 1, 'i'),
       pub_key = IF(pub_key <=> source, LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 120), pub_key),
       source  = LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 100),
       url_key = NULL
 WHERE url REGEXP '^https?://(www\\.)?google\\.[a-z.]{2,6}/amp/s/(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))';

UPDATE stories
   SET url     = REGEXP_REPLACE(url, '^https?://(www\\.)?google\\.[a-z.]{2,6}/amp/(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))', 'http://', 1, 1, 'i'),
       pub_key = IF(pub_key <=> source, LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 120), pub_key),
       source  = LEFT(TRIM(LEADING 'www.' FROM LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/', 3), '/', -1), '?', 1))), 100),
       url_key = NULL
 WHERE url REGEXP '^https?://(www\\.)?google\\.[a-z.]{2,6}/amp/(?=[a-z0-9.-]+\\.[a-z]{2,}(/|$))';

-- noticia.amp.html: la clave antigua perdia el .html
UPDATE stories SET url_key = NULL
 WHERE url LIKE '%.amp.htm%' AND url_key IS NOT NULL AND url_key NOT LIKE '%.htm%';
