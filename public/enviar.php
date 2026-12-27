<?php
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/imagen.php';
require_once __DIR__ . '/../lib/aura.php';
require __DIR__ . '/../lib/moderacion.php';
require __DIR__ . '/../lib/topes.php';   // topes de ritmo: por persona y por publicador (15/10/2026)

if (!user() && cfg('anon_can_submit') !== '1') redirect('/login');

$topics = $pdo->query("SELECT topic_id, name FROM topics ORDER BY name")->fetchAll();   // alfabetico, como en el resto de selectores
$comms  = $pdo->query("SELECT community_id, name FROM communities WHERE status = 'ok' ORDER BY name")->fetchAll();
$err = null; $aviso = null;
$step = post('step') ?: '1';
$anonKey = user() ? null : envio_anon_key();
$f = ['url' => '', 'title' => '', 'content' => '', 'topic' => 0, 'community' => 0, 'image' => null, 'lang' => '', 'pub' => null, 'cand' => '', 'pics' => [], 'pic' => 0];   // lang: '' = detectar al guardar; pub: publicador (tope diario); cand/pics/pic: galeria de fotos de la pagina (24/11/2026)

// Prerrelleno por GET (boton «enviar al radar» de un medio en /fuente, o un marcador): ?url=…&title=…&content=…&topic=ID
// equivale a haber pasado el paso 1 con esa URL; titular y entradilla del feed mandan sobre los de la pagina si vienen.
$pre = null; $preX = 0;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['url'])) {
    $pre = ['title' => mb_substr(trim((string)($_GET['title'] ?? '')), 0, 200), 'content' => mb_substr(trim((string)($_GET['content'] ?? '')), 0, 2000), 'topic' => (int)($_GET['topic'] ?? 0), 'image' => null];
    // ?x=item_id: la foto que el lector ya saco del RSS del medio (la que se ve en /fuente). Muchos medios la dan en el feed
    // pero la pagina no deja leer su og:image desde el servidor (CDN, tamaño…). Se copia con nombre nuevo: la del item
    // se borra cuando el item caduca (sources_keep_days) y el envio no puede quedarse sin foto.
    $preX = (int)($_GET['x'] ?? 0);
    $_POST = ['step' => '1', 'url' => trim((string)$_GET['url'])];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $step = '1';
}

if (post_descartado()) $err = t('El envío era demasiado grande (la foto, seguramente) y el servidor lo ha descartado entero. El máximo por foto es %d MB.', imagen_max_mb());
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f['url'] = url_limpia(post('url'));   // sin utm ni codigos de seguimiento (lib/app.php)
    if ($f['url'] !== '' && !preg_match('#^https?://[^\s]+$#i', $f['url'])) { $err = t('La URL no es válida.'); $step = '1'; }
    // el servidor es quien la descarga: solo webs públicas (nada de 127.0.0.1, 10.x, 169.254.169.254 ni puertos raros), ver url_publica_ok()
    if (!$err && $f['url'] !== '' && !url_publica_ok($f['url'])) { $err = t('Esa dirección no es una web pública.'); $step = '1'; }
    if (!$err && $f['url'] !== '' && ($bloq = source_blocked($pdo, $f['url']))) { $err = t('Ese medio está bloqueado en este sitio (%s): no se admiten sus enlaces.', h($bloq)); $step = '1'; }

    if (!$err && $f['url'] !== '' && $step === '1') $f['url'] = url_resolver($f['url']);   // acortadores y redirecciones (migra-168): se envia el enlace final
    if (!$err && $f['url'] !== '') {   // duplicado: por clave canonica (migra-168), no por el texto exacto del enlace
        $d = $pdo->prepare("SELECT story_id FROM stories WHERE (url_key = ? OR url = ?) AND status NOT IN ('rejected','discard') AND sent_date > NOW() - INTERVAL 30 DAY");
        $d->execute([url_key($f['url']), $f['url']]);
        if ($dup = $d->fetchColumn()) { $err = t('Ese enlace ya está enviado: <a href="/hilo/%d">verlo</a>.', $dup); $step = '1'; }
    }
    // tope por persona (anonimo por huella, cuenta por user_id): se avisa ya en el paso 1, antes de rellenar nada
    if (!$err && $f['url'] !== '' && ($tp = envio_tope_persona($pdo, user(), (string)$anonKey))) { $err = $tp; $step = '1'; }
    // tope diario por persona (migra-214): 15 al dia, y no mas de 10 a Medios ni de 10 a Substacks; tambien en el paso 1 y al guardar
    if (!$err && $f['url'] !== '' && ($td = envio_tope_dia($pdo, user(), (string)$anonKey, $f['url']))) { $err = $td; $step = '1'; }

    if (!$err && $step === '1') {
        if ($f['url'] === '') redirect('/articulo');
        // paso 1 -> leer la pagina y pasar al paso 2 con todo prerrellenado
        if ($f['url'] !== '') {
            if ($preX > 0) {
                $q = $pdo->prepare("SELECT image FROM source_items WHERE item_id = ? AND url = ?");
                $q->execute([$preX, $f['url']]);
                $img = (string)$q->fetchColumn();
                if ($copia = imagen_copiar($img)) $pre['image'] = $copia;
            }
            $m = extraer_meta($f['url'], empty($pre['image']), user() !== null);   // con cuenta, ademas las fotos de la pagina para elegir (24/11/2026)
            if (!empty($m['canonical']) && ($uc = url_resolver($f['url'], $m['canonical'])) !== $f['url']) {   // la pagina declara su URL canonica (sin ?m=1, sin /amp): se envia esa (migra-168)
                $f['url'] = $uc;
                $d = $pdo->prepare("SELECT story_id FROM stories WHERE (url_key = ? OR url = ?) AND status NOT IN ('rejected','discard') AND sent_date > NOW() - INTERVAL 30 DAY");
                $d->execute([url_key($f['url']), $f['url']]);
                if ($dup = $d->fetchColumn()) { $err = t('Ese enlace ya está enviado: <a href="/hilo/%d">verlo</a>.', $dup); $step = '1'; }
            }
            $f['title'] = texto_plano($m['title']); $f['content'] = texto_plano($m['description']);
            $f['image'] = !empty($pre['image']) ? $pre['image'] : $m['image'];
            // video de YouTube: manda el propio video, no la pagina. Leida desde el servidor, la pagina del video a veces llega
            // vacia, con la de consentimiento o con la de «no eres un bot» (17/10/2026), y su og:title puede venir recortado
            // («PSY» en vez de «PSY - GANGNAM STYLE»); og:description, ademas, la corta YouTube a ~160 caracteres. El oEmbed
            // publico (sin clave) da el titular exacto y el canal; la entradilla entera y la miniatura, extraer_meta() (29/10/2026).
            if (($yid = youtube_video_id($f['url'])) !== '') {
                $oe = json_decode((string)http_get('https://www.youtube.com/oembed?format=json&url=' . rawurlencode('https://www.youtube.com/watch?v=' . $yid), 5, 200000), true);
                $oe = is_array($oe) ? $oe : [];
                if (!empty($oe['title'])) $f['title'] = mb_substr(texto_plano((string)$oe['title']), 0, 200);   // el titulo del video, tal cual
                if ($f['content'] === '' && !empty($oe['author_name'])) $f['content'] = mb_substr(texto_plano((string)$oe['author_name']) . ' · YouTube', 0, 2000);   // sin descripcion: al menos el canal
                if (empty($f['image'])) $f['image'] = imagen_youtube($yid);   // si la pagina no dio la miniatura
                if (empty($m['channel']) && !empty($oe['author_url']) && preg_match('~youtube\.com/(@[\w.-]+)~', (string)$oe['author_url'], $au)) $m['channel'] = $au[1];   // sin channelId: el handle del canal vale como clave del publicador
            }
            // (17/10/2026) si la noticia esta en el catalogo (RSS de un medio), manda lo del item: titular, entradilla y foto (copiada: la del
            // item caduca). Es lo que publica el propio medio y vale aunque su web no de nada (solo JavaScript, como Killbait: la pagina
            // devuelve el titulo y la descripcion genericos del sitio, que antes se colaban como si fueran los del articulo).
            $uu = rtrim($f['url'], '/');
            $q = $pdo->prepare("SELECT i.item_id, i.title, i.content, i.image FROM source_items i JOIN sources s ON s.source_id = i.source_id WHERE i.url IN (?, ?) AND s.status = 'ok' ORDER BY i.pub_date DESC LIMIT 1");
            $q->execute([$uu, $uu . '/']);
            if ($it = $q->fetch()) {
                if ((string)$it['title'] !== '') $f['title'] = texto_plano((string)$it['title']);
                if ((string)$it['content'] !== '') $f['content'] = texto_plano((string)$it['content']);
                if ($it['image'] && ($copia = imagen_copiar((string)$it['image']))) $f['image'] = $copia;
            }
            if ($pre) {
                if ($pre['title'] !== '') $f['title'] = $pre['title'];
                if ($pre['content'] !== '') $f['content'] = $pre['content'];
                if ($pre['topic'] && in_array($pre['topic'], array_column($topics, 'topic_id'), false)) $f['topic'] = $pre['topic'];
            }
            // galeria de fotos de la pagina (24/11/2026, solo con cuenta): miniaturas a /media/cand/<token>/ y el paso 2 enseña una
            // rejilla para elegir. La elegida se descarga a tamaño completo al enviar; la carpeta se borra (y el cron barre las que queden).
            if (user() !== null && count($m['imgs']) > 1) {
                $tok = bin2hex(random_bytes(8)); $dir = DDD_MEDIA_DIR . '/cand/' . $tok;
                $th = imagen_miniaturas($m['imgs'], $dir);
                if (count($th) > 1) {
                    $urls = [];
                    foreach (array_keys($th) as $i) $urls[$i] = $m['imgs'][$i - 1];
                    @file_put_contents($dir . '/map.json', json_encode(['urls' => $urls], JSON_UNESCAPED_SLASHES));
                    $f['cand'] = $tok; $f['pics'] = array_keys($th);
                } else imagen_cand_borrar($tok);
            }
            // tope diario del publicador (dominio o canal de YouTube): si ya esta lleno, se dice aqui y no se pasa al paso 2
            $f['pub'] = envio_pub_key($f['url'], $m['channel'] ?? null);
            if ($te = envio_tope_publicador($pdo, $f['pub'])) { $err = $te; $step = '1'; }
            elseif ($tf = envio_tope_persona_fuente($pdo, user(), (string)$anonKey, $f['pub'])) { $err = $tf; $step = '1'; }   // misma persona y misma fuente: una por hora, tres al dia (migra-217)
            else $aviso = envio_aviso_publicador($pdo, $f['pub']);
        }
        if (!$err) { $step = '2'; $f['title'] = titulo_sin_emojis((string)$f['title']); }   // el titular propuesto ya sale sin emojis (08/12/2026)
    } elseif (!$err) {
        // paso 2 -> guardar
        // publicador: el dominio sale de la URL (no del formulario); el canal de YouTube viene del paso 1 (campo oculto) y, si no
        // viene, se vuelve a leer la pagina: asi no se salta el tope quien llame al paso 2 directamente
        $f['pub'] = envio_pub_key($f['url']);
        if ($f['pub'] === null && preg_match('/(^|\.)(youtube\.com|youtu\.be)$/', preg_replace('/^m\./', '', (string)source_of($f['url'])))) {
            $pubForm = envio_pub_key_valida((string)post('pub'));
            if ($pubForm !== null && str_starts_with($pubForm, 'yt:')) $f['pub'] = $pubForm;
            else { $mm = extraer_meta($f['url'], false); $f['pub'] = envio_pub_key($f['url'], $mm['channel'] ?? null); }
        }
        if ($te = envio_tope_publicador($pdo, $f['pub'])) $err = $te;
        elseif ($tf = envio_tope_persona_fuente($pdo, user(), (string)$anonKey, $f['pub'])) $err = $tf;
        $f['lang'] = lang_post();   // idioma elegido ('' = detectar)
        $f['title']   = mb_substr(titulo_normalizar(titulo_sin_emojis(texto_plano(post('title')))), 0, 200);     // sin etiquetas HTML (08/10/2026); sin gritos (16/11/2026); sin emojis (08/12/2026)
        $f['content'] = mb_substr(texto_plano(post('content')), 0, 2000);
        $f['topic']   = (int)post('topic');
        $f['community'] = (int)post('community');
        if ($f['community'] && !in_array($f['community'], array_column($comms, 'community_id'), false)) $f['community'] = 0;
        $f['image']   = post('image') ?: null;
        if ($f['image'] && (!preg_match('/^[a-f0-9]{24}\.jpg$/', $f['image']) || !is_file(DDD_MEDIA_DIR . '/' . $f['image']))) $f['image'] = null;
        // foto elegida en la rejilla (24/11/2026): se descarga la candidata y se procesa como cualquier foto de pagina; si falla, se
        // queda la de por defecto del paso 1
        $candTok = (string)post('cand'); $candPic = (int)post('pic');
        if ($candTok !== '' && $candPic > 0 && preg_match('/^[a-f0-9]{16}$/', $candTok) && user() !== null) {
            $map = json_decode((string)@file_get_contents(DDD_MEDIA_DIR . '/cand/' . $candTok . '/map.json'), true);
            $cu  = is_array($map) ? (string)($map['urls'][$candPic] ?? '') : '';
            if ($cu !== '' && preg_match('#^https?://#i', $cu) && url_publica_ok($cu)) {
                $cb = http_get($cu, (int)cfg('og_timeout_sec', 3));
                // el poster de un video de YouTube se guarda entero y con su 16:9, igual que cuando lo pone extraer_meta() (02/12/2026)
                $cf = $cb ? (es_poster_youtube($cu) ? imagen_desde_bytes($cb, false) : imagen_de_pagina($cb, $f['url'], $cu)) : null;
                if ($cf) $f['image'] = $cf;
            }
            // si el formulario vuelve con un error (titular corto, tema…), la rejilla sigue ahi: la carpeta solo se borra al publicar
            $ps = [];
            foreach (glob(DDD_MEDIA_DIR . '/cand/' . $candTok . '/*.jpg') ?: [] as $g) $ps[] = (int)basename($g, '.jpg');
            sort($ps);
            if (count($ps) > 1) { $f['cand'] = $candTok; $f['pics'] = $ps; $f['pic'] = $candPic; }
        }
        if (post('quitar') === '1') $f['image'] = null;
        if ($up = imagen_desde_subida($_FILES['photo'] ?? [])) $f['image'] = $up;
        elseif (($ie = imagen_subida_error($_FILES['photo'] ?? [])) !== null) $err = $ie;   // la foto no entra: se avisa antes de publicar (12/10/2026)

        if ($err) {}
        elseif (mb_strlen($f['title']) < 8) $err = t('El titular es demasiado corto.');
        elseif (!in_array($f['topic'], array_column($topics, 'topic_id'), false)) $err = t('Elige un tema.');

        if (!$err) {
            $u = user();
            $status = 'nuevas';   // posmoderacion: la IA local lo revisa despues (lib/moderacion.php)
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO stories (content_type, user_id, anon_key, topic_id, community_id, title, url, url_key, source, pub_key, lang, content, image, status, sent_act)
                           VALUES ('link', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, (SELECT CAST(cvalue AS UNSIGNED) FROM config WHERE ckey = 'act_counter'))")
                ->execute([$u['user_id'] ?? null, $u ? null : $anonKey, $f['topic'], $f['community'] ?: null, $f['title'], $f['url'] ?: null, $f['url'] !== '' ? url_key($f['url']) : null, source_of($f['url']), $f['pub'], $f['lang'] ?: lang_for_story($pdo, $f['url'], $f['title'], $f['content']), $f['content'] ?: null, $f['image'], $status]);
            $sid = (int)$pdo->lastInsertId();
            hilo_seguir_propio($pdo, $u['user_id'] ?? null, $sid);   // «Seguir hilos propios»: el hilo nace seguido (migra-192)
            ip_log_add($pdo, 'story', isset($u['user_id']) ? (int)$u['user_id'] : null, $sid);   // registro de IP con caducidad (migra-193)
            $pdo->prepare("UPDATE stories SET portada = ? WHERE story_id = ?")->execute([portada_de($pdo, ['url' => $f['url'], 'source' => source_of($f['url'])]), $sid]);   // Medios o Substacks (el ciclo lo recalcula)
            if ($f['community']) $pdo->prepare("INSERT IGNORE INTO story_communities (story_id, community_id, added_by) VALUES (?,?,?)")->execute([$sid, $f['community'], $u['user_id'] ?? null]);
            $alias = $u ? alias_user($pdo, $sid, (int)$u['user_id']) : alias_anon($sid)[0];
            $pdo->prepare("UPDATE stories SET author_alias = ? WHERE story_id = ?")->execute([$alias, $sid]);
            mod_enqueue($pdo, 'story', $sid);
            if ($u) aura_add($pdo, (int)$u['user_id'], (float)cfg('aura_envio', 0.1), 'envio', $sid);
            $pdo->commit();
            if ($candTok !== '') imagen_cand_borrar($candTok);   // ya no hace falta la galeria (24/11/2026)
            story_relacionadas_calcular($pdo, $sid);   // vector del titular y «Relacionadas» del hilo (lib/vectores.php, migra-175); si el servicio no esta, lo rellena el ciclo
            redirect("/hilo/$sid");
        }
    }
}

page_header(t('Enviar'));
if (!user()) echo "<p class=\"notice ayuda\" data-k=\"enviar-anonimo\">" . t('Envías como anónimo. Si <a href="/login">entras</a>, publicarás con un alias temporal y tu nombre aparecerá a los %d minutos.', (int)cfg('ghost_minutes', 30))
    . ((int)cfg('send_anon_per_hour', 3) > 0 ? ' ' . t('Sin cuenta se pueden enviar %d noticias por hora.', (int)cfg('send_anon_per_hour', 3)) : '') . "</p>";
if ($err) echo "<p class=\"error\">$err</p>";
if (!$err && $aviso) echo "<p class=\"notice\">$aviso</p>";   // «de este medio ya van N de 5 hoy»: avisa, no impide

if ($step === '1') {
    echo "<form class=\"plain\" method=\"post\"><input type=\"hidden\" name=\"step\" value=\"1\">";
    echo "" . t('<label>Enlace a una noticia</label>') . "<input type=\"url\" name=\"url\" value=\"" . h($f['url']) . "\" placeholder=\"https://…\" autofocus>";
    echo "" . t('<button>Continuar</button>') . "</form>";
    echo "<p class=\"or\">" . t('— o —') . "</p>";
    echo "<a class=\"choice\" href=\"/articulo\">" . icon('art') . "<div>" . t('<b>Abre un hilo en los foros</b>') . "<span>" . t('Texto propio de hasta %d palabras, con foto si quieres. Abre un hilo en el foro que elijas, donde se lee, se vota y se comenta; no pasa por el radar ni va a las portadas.', (int)cfg('article_max_words', 1000)) . "</span></div></a>";
} else {
    echo "<form class=\"plain\" method=\"post\" enctype=\"multipart/form-data\"><input type=\"hidden\" name=\"step\" value=\"2\">";
    echo "<input type=\"hidden\" name=\"url\" value=\"" . h($f['url']) . "\">";
    if ($f['pub'] !== null && str_starts_with($f['pub'], 'yt:')) echo "<input type=\"hidden\" name=\"pub\" value=\"" . h($f['pub']) . "\">";   // canal de YouTube leido en el paso 1
    if ($f['url']) echo "<p class=\"meta\">" . h(source_of($f['url'])) . "" . t(' · <a href="/enviar">cambiar enlace</a>') . "</p>";
    // ¿ya esta enviada? Antes de publicar se enseñan las noticias ya enviadas que son casi seguro la misma (parecidas_al_enviar(), lib/vectores.php: vector del
    // titular contra los de los ultimos dias, en el droplet, al momento; si el servicio no responde en 300 ms, filtro de palabras), con enlace al hilo para votarla (30/10/2026).
    if (function_exists('parecidas_al_enviar') && $f['title'] !== '' && ($par = parecidas_al_enviar($pdo, $f['title'], $f['content']))) {   // vectores (o palabras si el servicio no responde); 3 como mucho; lo normal es que no salga nada
        echo "<div class=\"related parecidas\"><b>" . t('¿Es la misma noticia?') . "</b><p class=\"meta\" style=\"padding:0\">" . t('Estas ya están enviadas y se le parecen. Si es la misma, vota la que ya está en vez de enviarla otra vez.') . "</p><ul>";
        foreach ($par as $r) echo "<li><a href=\"/hilo/{$r['story_id']}\">" . h($r['title']) . "</a><small>" . ($r['source'] ? h($r['source']) . ' · ' : '') . h(hace($r['sent_date'])) . " · <a href=\"/hilo/{$r['story_id']}\">" . t('ver y votar') . "</a></small></li>";
        echo "</ul></div>";
    }
    echo "" . t('<label>Titular</label>') . "<input type=\"text\" name=\"title\" maxlength=\"200\" required value=\"" . h($f['title']) . "\">" . "<small class=\"hint\">" . t('Para poner algo en cursiva, escríbelo *entre asteriscos*.') . "</small>";
    echo "" . t('<label>Entradilla</label>') . "<textarea name=\"content\" maxlength=\"2000\">" . h($f['content']) . "</textarea>" . md_ayuda(true);   // **negrita**, *cursiva*, [texto](url) (02/11/2026)
    echo "" . t('<label>Tema</label>') . "<select name=\"topic\">";
    foreach ($topics as $t) {
        $sel = ((int)$f['topic'] === (int)$t['topic_id']) ? ' selected' : '';
        echo "<option value=\"{$t['topic_id']}\"$sel>" . h($t['name']) . "</option>";
    }
    echo "</select>";
    echo "<label>" . t('Idioma') . "</label>" . lang_select($f['lang'] ?: lang_for_story($pdo, $f['url'], $f['title'], $f['content']));   // propuesto por la fuente o la deteccion; se puede corregir (08/10/2026)
    echo "<p class=\"meta\" style=\"padding:0\">" . t('Solo sirve para quien filtra por idioma en su perfil.') . "</p>";
    if (!$comms && community_quota($pdo, user()) > 0) echo "<p class=\"meta\" style=\"padding:0\">" . t('Todavía no hay comunidades: <a href="/comunidades#crear">crea la primera</a>.') . "</p>";
    if ($comms) {
        echo "" . t('<label>Comunidad (opcional)</label>') . "<select name=\"community\"><option value=\"0\"" . t('>— ninguna —</option>') . "";
        foreach ($comms as $co) echo "<option value=\"{$co['community_id']}\"" . ((int)$f['community'] === (int)$co['community_id'] ? ' selected' : '') . ">" . h($co['name']) . "</option>";
        echo "</select>";
    }
    if ($f['pics'] && $f['image']) {
        echo "<input type=\"hidden\" name=\"image\" value=\"" . h($f['image']) . "\">";
        echo "<input type=\"hidden\" name=\"cand\" value=\"" . h($f['cand']) . "\">";
        echo "<label>" . t('Elige la foto') . "</label><div class=\"picks\">";
        $np = count($f['pics']); $sel = $f['pic'] ?: $f['pics'][0];
        foreach ($f['pics'] as $pi) echo "<input type=\"radio\" name=\"pic\" id=\"pic$pi\" value=\"$pi\"" . ($pi === $sel ? ' checked' : '') . ">"
            . "<label for=\"pic$pi\"><img src=\"/media/cand/" . h($f['cand'] . '/' . $pi . '.jpg') . "\" alt=\"" . h(t('Foto %d de %d', $pi, $np)) . "\" loading=\"lazy\"></label>";
        echo "</div>";
        echo "<label><input type=\"checkbox\" name=\"quitar\" value=\"1\"" . t('> no usar esta foto</label>') . "";
        echo "" . t('<label>O sube otra</label>') . "";
    } elseif ($f['image']) {
        echo "<input type=\"hidden\" name=\"image\" value=\"" . h($f['image']) . "\">";
        // video de YouTube (08/12/2026): la foto es la del video y se puede pulsar para verlo aqui antes de enviarlo, como en las
        // tarjetas (/app/video.js). Sin JS o con youtube_embed = 0, el enlace abre el video en YouTube en otra pestaña.
        if (youtube_video_id($f['url']) !== '') echo "" . t('<label>Foto encontrada en la página</label>') . "<div class=\"media sm yt\"><a class=\"pic\" href=\"" . h($f['url']) . "\" target=\"_blank\" rel=\"noopener nofollow\"" . youtube_attr($f['url']) . " style=\"background-image:url('/media/" . h($f['image']) . "')\"></a></div>";
        else echo "" . t('<label>Foto encontrada en la página</label>') . "<div class=\"media sm\" style=\"background-image:url('/media/" . h($f['image']) . "')\"></div>";
        echo "<label><input type=\"checkbox\" name=\"quitar\" value=\"1\"" . t('> no usar esta foto</label>') . "";
        echo "" . t('<label>O sube otra</label>') . "";
    } else {
        echo "<label>" . t('Foto') . ($f['url'] ? " " . t('(la página no ofrece ninguna usable)') : "") . "</label>";
    }
    echo "<input type=\"file\" name=\"photo\" accept=\"image/*\">";
    echo "" . t('<button>Enviar</button>') . "</form>";
}
page_footer();
