<?php
/** /moderacion — moderadores y admin, por pestañas (?t=, como /admin; 09/10/2026): IA (lo señalado por la IA local, lib/moderacion.php),
 *  Reportes (comentarios y chat), Fuentes (propuestas, alta y edición del catálogo), Votos (cuentas que votan juntas), Temas,
 *  Correos (listas negra y blanca de dominios) y Medios bloqueados. Los formularios sin action vuelven solos a su pestaña (POST a la misma URL). */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/chat.php';
require __DIR__ . '/../lib/propuestas.php';
require __DIR__ . '/../lib/moderacion.php';
require_once __DIR__ . '/../lib/mail.php';   // listas de dominios de correo (email_domain_normalize)
if (!user()) redirect('/login');
if (!is_mod()) { http_response_code(403); page_header('Moderación'); echo "<p class=\"end\">Solo moderadores.</p>"; page_footer(); exit; }

/* ---- la conversación de un elemento en una ventana aparte (migra-191): se abre desde el registro, en solo lectura ---- */
if ((string)($_GET['t'] ?? '') === 'charla') {
    $ctype = (string)($_GET['type'] ?? ''); $cref = (int)($_GET['ref'] ?? 0);
    if (!in_array($ctype, ['story', 'comment', 'chat'], true) || $cref <= 0) redirect('/moderacion');
    $cmsgs = mod_talk_map($pdo, [[$ctype, $cref]])[$ctype . ':' . $cref] ?? [];
    $TY = ['story' => 'envío', 'comment' => 'comentario', 'chat' => 'chat'];
    $el = null; $clink = '';
    try {
        if ($ctype === 'comment') {
            $cq = $pdo->prepare("SELECT c.story_id, c.content, c.status, COALESCE(u.login, c.alias) AS autor FROM comments c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.comment_id = ?");
            $cq->execute([$cref]);
            if ($el = $cq->fetch()) $clink = "/hilo/" . (int)$el['story_id'] . "#c$cref";
        } elseif ($ctype === 'chat') {
            $cq = $pdo->prepare("SELECT c.content, c.status, COALESCE(u.login, c.alias) AS autor FROM chat c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.msg_id = ?");
            $cq->execute([$cref]);
            if ($el = $cq->fetch()) $clink = "/chat?m=$cref#m$cref";
        } else {
            $cq = $pdo->prepare("SELECT s.title AS content, s.status, COALESCE(u.login, s.author_alias) AS autor FROM stories s LEFT JOIN users u ON u.user_id = s.user_id WHERE s.story_id = ?");
            $cq->execute([$cref]);
            if ($el = $cq->fetch()) $clink = "/hilo/$cref";
        }
    } catch (Throwable $e) { $el = null; }
    $abierto = mod_talk_abierta($pdo, $ctype, $cref);
    $creporters = $ctype === 'story' ? '' : mod_reporters_html(mod_reporters_map($pdo, $ctype, [$cref])[$cref] ?? []);
    page_header(t('Conversación de los moderadores sobre este elemento'));
    echo "<div class=\"admin\"><h1>" . icon('chat') . " " . h(t('Conversación (%d)', count($cmsgs))) . " · " . h($TY[$ctype]) . " #$cref</h1>";
    if ($el) {
        echo "<p class=\"meta\">" . h(t('Lo escribió')) . " <b>" . h((string)$el['autor']) . "</b> · <a href=\"" . h($clink) . "\">" . h(t('ver')) . "</a>"
           . ($creporters !== '' ? " · " . t('Reportado por %s', $creporters) : '')
           . (in_array((string)$el['status'], ['ok', 'nuevas'], true) ? '' : " · <i>" . h((string)$el['status']) . "</i>") . "</p>";
        echo "<blockquote class=\"quote\">" . saltos(h(mb_strimwidth((string)$el['content'], 0, 500, '…'))) . "</blockquote>";
    }
    echo "<div class=\"modtalk-thread\">" . mod_talk_msgs_html($cmsgs) . "</div>";
    echo "<p class=\"meta\">" . ($abierto
        ? "<a href=\"/moderacion?t=ia\">" . h(t('Escribir en la conversación')) . "</a>"
        : h(t('Solo lectura: la decisión ya está tomada y la conversación no se puede editar.'))) . "</p>";
    echo "</div>";
    page_footer();
    exit;
}

$out = [];
mod_log_post($pdo, 'moderacion', $out, '', ['talk']);   // registro de acciones (migra-134): apunta accion, campos y resultado al terminar. Escribir en la conversación no se apunta (migra-191)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'registro_deshacer') {   // deshacer una acción del registro (migra-176)
    $e = mod_log_revert($pdo, (int)post('log_id'), (int)user()['user_id']);
    $out[] = $e === null ? 'Hecho: la acción se ha deshecho.' : 'No se ha podido deshacer: ' . $e;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'tema') {
    $name = mb_strtolower(trim(post('name')));
    if (!preg_match('/^[\\p{L}\\p{N} \\-]{2,32}$/u', $name)) $out[] = 'Nombre de tema no válido (2-32 letras).';
    else {
        try {
            $pdo->prepare("INSERT INTO topics (name, bonus) VALUES (?, 0)")->execute([$name]);
            mod_undo_created('topics', $pdo->lastInsertId());
            $out[] = "Tema «{$name}» creado.";
        } catch (PDOException $e) { $out[] = 'Ese tema ya existe.'; }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'tema_editar') {   // renombrar y cambiar el color (el bonus sigue siendo del admin)
    $tid = (int)post('topic_id');
    mod_undo_row($pdo, 'topics', $tid, ['name', 'color']);
    $e = topic_rename($pdo, $tid, post('name'));
    if (!$e && preg_match('/^#[0-9a-fA-F]{6}$/', post('color'))) $pdo->prepare("UPDATE topics SET color = ? WHERE topic_id = ?")->execute([post('color'), $tid]);
    $out[] = $e ?: 'Tema guardado.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'tema_borrar') {
    if (post('seguro') !== '1') $out[] = 'Marca la casilla de confirmación para borrar el tema.';
    else { $e = topic_delete($pdo, (int)post('topic_id'), (int)post('to')); $out[] = $e ?: 'Tema borrado; sus envíos han pasado al tema elegido.'; }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'dominio') {
    $d = email_domain_normalize(post('domain'));   // admite pegar un correo entero
    if ($d === null) $out[] = 'Dominio no válido.';
    else {
        mod_undo_row($pdo, 'banned_domains', $d); mod_undo_row($pdo, 'allowed_domains', $d);   // vetar quita de la blanca (migra-176)
        $pdo->prepare("INSERT IGNORE INTO banned_domains (domain, reason, added_by) VALUES (?,?,?)")->execute([$d, mb_substr(post('reason'), 0, 120) ?: null, user()['user_id']]);
        try { $pdo->prepare("DELETE FROM allowed_domains WHERE domain = ?")->execute([$d]); } catch (Throwable $e) {}
        $out[] = "Dominio $d vetado (y quitado de la lista blanca si estaba).";
    }
}
// lista blanca de dominios de correo: proveedores reconocidos y revisiones manuales (se admiten sin comprobar su web)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('act'), ['blanca', 'dominio_a_blanca'], true)) {
    $d = email_domain_normalize(post('domain'));
    if ($d === null) $out[] = 'Dominio no válido.';
    else {
        mod_undo_row($pdo, 'allowed_domains', $d); mod_undo_row($pdo, 'banned_domains', $d);   // migra-176
        $motivo = mb_substr(post('reason'), 0, 120) ?: (post('act') === 'dominio_a_blanca' ? 'revisado a mano' : null);
        $pdo->prepare("INSERT INTO allowed_domains (domain, reason, added_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE reason = VALUES(reason), added_by = VALUES(added_by)")->execute([$d, $motivo, user()['user_id']]);
        $pdo->prepare("DELETE FROM banned_domains WHERE domain = ?")->execute([$d]);
        $out[] = "Dominio $d en la lista blanca: ya se puede registrar una cuenta con él (pídele a la persona que lo intente de nuevo).";
    }
}
// probar un dominio: lo que ve el servidor al comprobar su web (no cambia ninguna lista)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'dominio_probar') {
    $d = email_domain_normalize(post('domain'));
    if ($d === null) $out[] = 'Dominio no válido.';
    else {
        $t0 = microtime(true);
        [$okw, $info] = email_web_check($d);
        $lista = email_domain_listed($pdo, 'banned_domains', $d) ? 'está en la lista negra' : (email_domain_listed($pdo, 'allowed_domains', $d) ? 'está en la lista blanca' : 'no está en ninguna lista');
        $dns = function_exists('checkdnsrr') ? ((checkdnsrr($d . '.', 'MX') ? 'MX sí' : 'MX no') . ', ' . (checkdnsrr($d . '.', 'A') ? 'A sí' : 'A no')) : 'DNS sin comprobar';
        $probado = "$d: $lista · $dns · web " . ($okw ? 'RESPONDE' : 'NO RESPONDE') . " (" . round(microtime(true) - $t0, 1) . " s) — $info";   // se pinta bajo el propio formulario
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'blanca_quitar') {
    mod_undo_row($pdo, 'allowed_domains', post('domain'));   // migra-176
    $pdo->prepare("DELETE FROM allowed_domains WHERE domain = ?")->execute([post('domain')]);
    $out[] = 'Dominio retirado de la lista blanca (vuelve a pasar la comprobación normal).';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'dominio_quitar') {
    mod_undo_row($pdo, 'banned_domains', post('domain'));   // migra-176
    $pdo->prepare("DELETE FROM banned_domains WHERE domain = ?")->execute([post('domain')]);
    $out[] = 'Dominio retirado de la lista.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'medio') {
    $md = source_domain_normalize(post('domain'));
    if ($md !== null) mod_undo_row($pdo, 'banned_sources', $md);   // migra-176
    $d = source_block_add($pdo, post('domain'), post('reason'), (int)user()['user_id']);   // admite pegar el enlace entero
    $out[] = $d ? "Medio $d bloqueado (y todos sus subdominios)." : 'Dominio o enlace no válido.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'medio_quitar') {
    $md = source_domain_normalize(post('domain'));
    if ($md !== null) mod_undo_row($pdo, 'banned_sources', $md);   // migra-176
    source_block_remove($pdo, post('domain'));
    $out[] = 'Medio retirado de la lista de bloqueados.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('act'), ['rep_borrar', 'rep_descartar'], true)) {
    $cid = (int)post('cid');
    $GLOBALS['DDD_LOG_ITEM'] = ['comment', $cid];   // enlaza la acción con la conversación de ese comentario (migra-191)
    mod_undo_comment($pdo, $cid);   // texto, estado y reportes, para poder deshacerlo (migra-176)
    if (post('act') === 'rep_borrar') { comment_delete($pdo, $cid); $out[] = "Comentario #$cid eliminado (texto sustituido por el aviso)."; }
    else { $pdo->prepare("UPDATE comment_reports SET status = 'dismissed', decided_by = ?, decided = NOW() WHERE comment_id = ? AND status = 'open'")->execute([user()['user_id'], $cid]); $out[] = "Reportes del comentario #$cid descartados."; }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('act'), ['chat_borrar', 'chat_descartar'], true)) {
    $mid = (int)post('mid');
    $GLOBALS['DDD_LOG_ITEM'] = ['chat', $mid];   // enlaza la acción con la conversación de ese mensaje (migra-191)
    mod_undo_chat($pdo, $mid);   // texto, estado y reportes (migra-176)
    if (post('act') === 'chat_borrar') { chat_delete_mod($pdo, $mid); $out[] = "Mensaje #$mid del chat eliminado (texto sustituido por el aviso)."; }
    else { $pdo->prepare("UPDATE chat_reports SET status = 'dismissed', decided_by = ?, decided = NOW() WHERE msg_id = ? AND status = 'open'")->execute([user()['user_id'], $mid]); $out[] = "Reportes del mensaje #$mid descartados."; }
    if (post('back') === '1') redirect("/chat?m=$mid#m$mid");   // «eliminar» desde el propio chat
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'talk') {   // conversación de moderadores sobre un elemento pendiente (migra-191)
    $type = (string)post('type'); $ref = (int)post('ref');
    $e = mod_talk_add($pdo, $type, $ref, (int)user()['user_id'], post('talk'));
    if ($e) $out[] = $e;
    else { $out[] = t('Mensaje guardado.'); $GLOBALS['DDD_TALK_OPEN'] = $type . ':' . $ref; }   // se deja abierta la conversación que se acaba de escribir
}
/* ---- sanciones y apelaciones (migra-239, 14/12/2026): imponer, debatir y resolver ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'sancion_crear') {
    $tid = (int)post('user_id');
    if ($tid <= 0) {
        $lg = trim(post('login'));
        if ($lg !== '') { $q = $pdo->prepare("SELECT user_id FROM users WHERE login = ?"); $q->execute([$lg]); $tid = (int)($q->fetchColumn() ?: 0); }
    }
    [$sid, $er] = sancion_crear($pdo, user(), $tid, post('level'), post('reason'));
    if ($er !== '') $out[] = $er;
    else {
        $out[] = "Sanción #$sid guardada.";
        if (post('volver') === 'u' && post('login') !== '') redirect('/u/' . rawurlencode(post('login')) . '?sancion=' . $sid . '#sanciones');
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'apelacion_escribir') {
    $e = sancion_apelacion_add($pdo, user(), (int)post('appeal_id'), post('body'));
    $out[] = $e ?: 'Mensaje guardado.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'apelacion_resolver') {   // una sola elección: mantener | retirar | nivel:<nivel>
    $res = post('resultado');
    $modo = 'mantener'; $lvl = '';
    if ($res === 'retirar') $modo = 'retirar';
    elseif (str_starts_with($res, 'nivel:')) { $modo = 'cambiar'; $lvl = substr($res, 6); }
    elseif ($res !== 'mantener') $modo = '';
    $e = $modo === '' ? 'Decisión no válida.' : sancion_resolver($pdo, user(), (int)post('appeal_id'), $modo, $lvl, post('response'));
    $out[] = $e ?: 'Apelación resuelta.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'ia') {   // decision humana sobre lo que ha señalado u ocultado la IA
    $item = (int)post('item');
    if ($it = mod_item_of($pdo, $item)) $GLOBALS['DDD_LOG_ITEM'] = [$it['item_type'], (int)$it['ref_id']];   // el registro podrá enseñar la conversación (migra-191)
    mod_undo_human($pdo, $item);   // cola, elemento, reportes y contador del hilo (migra-176)
    $r = mod_human($pdo, $item, post('dec') === 'remove' ? 'remove' : 'keep', (int)user()['user_id']);
    $out[] = $r ? "#$item: $r." : "#$item ya estaba resuelto.";
}

/* ---- alta directa de una fuente por un moderador (09/10/2026): mismos campos que al aprobar una propuesta, sin propuesta de por medio.
 *      Sin RSS se busca en la web (fprop_probar); si no se lee nada, no se crea y se enseña el error. ---- */
$altaF = ['name' => '', 'kind' => 'medio', 'home' => '', 'feed' => '', 'descr' => '', 'lang' => '', 'interval_min' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'fuente_alta') {
    require_once __DIR__ . '/../lib/fuentes.php';
    foreach ($altaF as $k => $v) $altaF[$k] = trim(post($k));
    // «Rellenar desde la web» o nombre vacio (13/10/2026): se leen nombre, RSS, descripcion e idioma de la web y se devuelve el formulario relleno, sin crear
    if (post('rellenar') !== '' || $altaF['name'] === '') {
        $rf = fprop_rellenar($altaF);
        $altaF = array_intersect_key($rf, $altaF) + $altaF;
        $out[] = $rf['error'] !== '' ? $rf['error'] : 'Datos tomados de la web (RSS: ' . h($rf['feed']) . ', ' . (int)$rf['items'] . ' noticias). Revísalos y pulsa «Dar de alta».';
        goto alta_fin;
    }
    $name = mb_substr($altaF['name'], 0, 48);
    $kind = in_array($altaF['kind'], ['medio', 'newsletter', 'youtube', 'agregador'], true) ? $altaF['kind'] : 'medio';
    $home = $altaF['home']; $feed = $altaF['feed'];
    foreach (['home', 'feed'] as $k) if ($$k !== '' && !preg_match('#^https?://#i', $$k)) $$k = 'https://' . $$k;
    $slang = preg_match('/^[a-z]{2}$/', $altaF['lang']) ? $altaF['lang'] : '';
    $iv = max(1, min(1440, (int)($altaF['interval_min'] ?: ($kind === 'newsletter' ? 1440 : ($kind === 'youtube' ? 180 : 60)))));
    if ($name === '') $out[] = 'Falta el nombre.';
    elseif (!preg_match('#^https?://[^\s]+$#i', $home)) $out[] = 'La web debe ser una URL http(s).';
    elseif (($ya = fprop_existe($pdo, $feed, $home)) !== null) $out[] = "Ya está en el catálogo o pendiente: $ya.";
    else {
        if ($kind === 'youtube' && $feed === '') { $e = null; $feed = (string)(youtube_feed_de($home, $e) ?? ''); }
        $r = fprop_probar($feed, $home);
        if (!$r['items'] && !in_array($kind, ['agregador'], true)) $out[] = 'No se ha podido leer ningún RSS de esa fuente: ' . (string)$r['error'] . ' Pon la dirección del RSS a mano si la conoces.';
        else {
            $feed = $r['feed'] !== '' ? (string)$r['feed'] : ($feed !== '' ? $feed : $home);
            if ($slang === '' && preg_match('/^[a-z]{2}$/', (string)$r['lang'])) $slang = (string)$r['lang'];
            $slug = fprop_slug($pdo, $name);
            try {
                $pdo->prepare("INSERT INTO sources (slug, kind, name, home, descr, lang, skin, topic_id, feed_portada, feed_nuevas, interval_min, status, featured) VALUES (?,?,?,?,?,?,'',NULL,?,'',?,'ok',0)")
                    ->execute([$slug, $kind, $name, mb_substr($home, 0, 200), mb_substr($altaF['descr'], 0, 200) ?: null, $slang, mb_substr($feed, 0, 300), $iv]);
                fuente_alta_marca($pdo, $slug);   // fecha de alta en el catálogo (migra-196)
                $out[] = "«{$name}» añadida al catálogo (/fuente/{$slug})" . ($r['items'] ? ", RSS leído: {$r['items']} noticias" : '') . "; el lector la leerá en los próximos minutos. Los detalles (tema, destacada, skin) se afinan en admin → Fuentes.";
                $altaF = ['name' => '', 'kind' => 'medio', 'home' => '', 'feed' => '', 'descr' => '', 'lang' => '', 'interval_min' => ''];
            } catch (PDOException $e) { $out[] = 'No se ha podido crear la fuente: ' . $e->getMessage(); }
        }
    }
    alta_fin:
}

/* ---- editar una fuente del catalogo (09/10/2026): lo basico (nombre, tipo, web, RSS, descripcion, idioma, intervalo, encendida);
 *      slug, tema, skin, destacada y lector local se quedan en admin → Fuentes. ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'fuente_editar') {
    $sid = (int)post('source_id');
    $name = mb_substr(trim(post('name')), 0, 48);
    $kind = in_array(post('kind'), ['medio', 'newsletter', 'youtube', 'agregador'], true) ? post('kind') : 'medio';
    $home = trim(post('home')); $feed = trim(post('feed'));
    foreach (['home', 'feed'] as $k) if ($$k !== '' && !preg_match('#^https?://#i', $$k)) $$k = 'https://' . $$k;
    $slang = preg_match('/^[a-z]{2,5}$/', post('lang')) ? post('lang') : '';
    $iv = max(1, min(1440, (int)post('interval_min') ?: 60));
    $status = post('status') === 'off' ? 'off' : 'ok';
    if ($name === '') $out[] = 'Falta el nombre.';
    elseif (!preg_match('#^https?://[^\s]+$#i', $home)) $out[] = 'La web debe ser una URL http(s).';
    else {
        mod_undo_row($pdo, 'sources', $sid, ['name', 'kind', 'home', 'feed_portada', 'descr', 'lang', 'interval_min', 'status']);   // migra-176
        $pdo->prepare("UPDATE sources SET name = ?, kind = ?, home = ?, feed_portada = ?, descr = ?, lang = ?, interval_min = ?, status = ? WHERE source_id = ?")
            ->execute([$name, $kind, mb_substr($home, 0, 200), mb_substr($feed, 0, 300), mb_substr(trim(post('descr')), 0, 200) ?: null, $slang, $iv, $status, $sid]);
        $out[] = "«{$name}» guardada.";
    }
}

/* ---- etiquetas de los favoritos (migra-224, 04/12/2026): el vocabulario es común; aquí se corrige (mayúsculas, erratas), se funde y se borra.
 *      lib/etiquetas.php, etq_mod_renombrar() y etq_mod_borrar(). ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('act'), ['etiqueta_editar', 'etiqueta_borrar'], true)) {
    require_once __DIR__ . '/../lib/etiquetas.php';
    try {
        if (!etq_on($pdo)) $out[] = 'Falta la migración 224 (tabla fav_tags).';
        elseif (post('act') === 'etiqueta_editar') $out[] = etq_mod_renombrar($pdo, (int)post('tag_id'), post('name'));
        elseif (post('seguro') !== '1') $out[] = 'Para borrar una etiqueta marca «seguro»: desaparece de los favoritos de todos los que la usan.';
        else $out[] = etq_mod_borrar($pdo, (int)post('tag_id'));
    } catch (Throwable $e) { $out[] = 'No se ha podido: ' . $e->getMessage(); }
}

/* ---- reclasificar envios de portada (12/11/2026): lo ya enviado desde un dominio que despues entro en el catalogo como substack
 *      (o cambio de tipo) pasa a la portada que le toca hoy. lib/moderacion.php, mod_portada_reclasifica(). ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'portada_reclasificar') {
    $dom = strtolower(trim(mb_substr(post('dominio'), 0, 120)));
    if ($dom === '' && post('todos') !== '1') $out[] = 'Falta el dominio.';
    else {
        $n = mod_portada_reclasifica($pdo, $dom);
        $out[] = $n ? "$n envíos reclasificados" . ($dom !== '' ? " de $dom" : '') . '.' : 'No había nada que reclasificar' . ($dom !== '' ? " en $dom" : '') . '.';
    }
}

/* ---- fuentes con error (11/10/2026, /moderacion -> Errores): apagar, volver a encender o releer ahora ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('act'), ['fuente_apagar', 'fuente_encender', 'fuente_releer', 'fuente_resuelto', 'fuente_feed', 'fuente_pegar', 'fuente_borrar'], true)) {
    require_once __DIR__ . '/../lib/fuentes.php';
    $q = $pdo->prepare("SELECT * FROM sources WHERE source_id = ?"); $q->execute([(int)post('source_id')]);
    if (!($fsrc = $q->fetch())) $out[] = 'Esa fuente no existe.';
    elseif (post('act') === 'fuente_apagar') { mod_undo_row($pdo, 'sources', (int)$fsrc['source_id'], ['status', 'last_error']); $pdo->prepare("UPDATE sources SET status = 'off' WHERE source_id = ?")->execute([(int)$fsrc['source_id']]); $out[] = "«{$fsrc['name']}» apagada: no se lee ni sale en el catálogo. Se vuelve a encender desde aquí o desde admin → Fuentes."; }
    elseif (post('act') === 'fuente_feed') {   // 29/10/2026: cambiar el feed a mano desde Errores (feed congelado, URL con basura invisible...) y releer
        $limpia = fn(string $u) => preg_replace('/^[\s\p{Z}\p{C}]+|[\s\p{Z}\p{C}]+$/u', '', $u);   // trim() no quita U+2060, U+200B, nbsp...
        $fp = mb_substr($limpia(post('feed_portada')), 0, 300); $fn = mb_substr($limpia(post('feed_nuevas')), 0, 300);
        if ($fp === '') $out[] = 'El feed de portada no puede quedar vacío.';
        elseif (!fprop_url_ok($fp) || ($fn !== '' && !fprop_url_ok($fn))) $out[] = 'Dirección no válida (https://… pública).';
        else {
            $pdo->prepare("UPDATE sources SET feed_portada = ?, feed_nuevas = ?, last_error = NULL WHERE source_id = ?")->execute([$fp, $fn, (int)$fsrc['source_id']]);
            $fsrc['feed_portada'] = $fp; $fsrc['feed_nuevas'] = $fn;
            try { $out = array_merge($out, fuente_actualizar($pdo, $fsrc)); $out[] = "«{$fsrc['name']}»: feed cambiado y releída."; } catch (Throwable $e) { $out[] = "«{$fsrc['name']}»: feed cambiado; ERROR al releer: " . $e->getMessage(); }
        }
    }
    elseif (post('act') === 'fuente_pegar') {   // 29/10/2026: pegar (o subir) el XML del feed a mano y procesarlo como si se hubiera descargado
        $xml = (string)($_POST['xml'] ?? '');
        if ($xml === '' && !empty($_FILES['xmlfile']['tmp_name']) && is_uploaded_file($_FILES['xmlfile']['tmp_name'])) $xml = (string)file_get_contents($_FILES['xmlfile']['tmp_name']);
        $xml = preg_replace('/^\xEF\xBB\xBF|^[\s\p{Z}\p{C}]+/u', '', $xml);   // BOM y basura invisible delante del <?xml
        $phase = post('phase') === 'nuevas' ? 'nuevas' : 'portada';
        if (trim($xml) === '') $out[] = 'No has pegado ni subido nada.';
        elseif (strlen($xml) > 4000000) $out[] = 'El feed pegado pasa de 4 MB.';
        else { try { $out = array_merge($out, fuente_actualizar($pdo, $fsrc, [$phase => $xml], true)); $out[] = "«{$fsrc['name']}»: feed pegado procesado como «{$phase}»."; } catch (Throwable $e) { $out[] = "«{$fsrc['name']}»: ERROR " . $e->getMessage(); } }
    }
    elseif (post('act') === 'fuente_borrar') {   // 29/10/2026: como en admin -> Fuentes; items, seguidores y errores caen en cascada (source_errors a mano, por si no tiene FK)
        foreach ($pdo->query("SELECT image FROM source_items WHERE source_id = " . (int)$fsrc['source_id'] . " AND image IS NOT NULL") as $r) @unlink(DDD_MEDIA_DIR . '/' . $r['image']);
        try { $pdo->prepare("DELETE FROM source_errors WHERE source_id = ?")->execute([(int)$fsrc['source_id']]); } catch (Throwable $e) { /* sin la migra 137 */ }
        $pdo->prepare("DELETE FROM sources WHERE source_id = ?")->execute([(int)$fsrc['source_id']]);
        $out[] = "Fuente «{$fsrc['name']}» borrada con sus noticias.";
    }
    elseif (post('act') === 'fuente_resuelto') {   // 29/10/2026: dar el error por resuelto a mano (p. ej. URL corregida): fuera de la lista y de su historial
        $pdo->prepare("UPDATE sources SET last_error = NULL WHERE source_id = ?")->execute([(int)$fsrc['source_id']]);
        try { $pdo->prepare("DELETE FROM source_errors WHERE source_id = ?")->execute([(int)$fsrc['source_id']]); } catch (Throwable $e) { /* sin la migra 137 */ }
        $out[] = "«{$fsrc['name']}»: error dado por resuelto. Si vuelve a fallar, reaparecerá aquí en su próxima lectura.";
    }
    elseif (post('act') === 'fuente_encender') { mod_undo_row($pdo, 'sources', (int)$fsrc['source_id'], ['status', 'last_error']); $pdo->prepare("UPDATE sources SET status = 'ok', last_error = NULL WHERE source_id = ?")->execute([(int)$fsrc['source_id']]); $out[] = "«{$fsrc['name']}» encendida; el lector la leerá en los próximos minutos."; }
    else { try { $out = array_merge($out, fuente_actualizar($pdo, $fsrc)); $out[] = "«{$fsrc['name']}» releída."; } catch (Throwable $e) { $out[] = "«{$fsrc['name']}»: ERROR " . $e->getMessage(); } }
}

/* ---- historial de errores (29/10/2026, /moderacion -> Errores -> Resueltos): borrar una fila o todas las ya resueltas.
 *  Un error esta resuelto cuando ya no es el ultimo de su fuente (una lectura posterior salio bien o falla por otra cosa),
 *  o la fuente esta apagada; las filas no se borran solas para que se vea si una fuente falla a ratos. ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('act'), ['error_borrar', 'errores_borrar_resueltos'], true)) {
    try {
        if (post('act') === 'error_borrar') {
            $st = $pdo->prepare("DELETE FROM source_errors WHERE err_id = ?"); $st->execute([(int)post('err_id')]);
            $out[] = $st->rowCount() ? 'Error borrado del historial.' : 'Ese error ya no estaba.';
        } else {
            $n = $pdo->exec("DELETE e FROM source_errors e JOIN sources s ON s.source_id = e.source_id
                             WHERE s.status <> 'ok' OR s.last_error IS NULL OR s.last_error = '' OR e.errhash <> MD5(s.last_error)");
            $out[] = "$n " . ($n === 1 ? 'error resuelto borrado' : 'errores resueltos borrados') . ' del historial.';
        }
    } catch (Throwable $e) { $out[] = 'ERROR ' . $e->getMessage(); }
}

/* ---- fuentes propuestas por los usuarios (lib/propuestas.php) ---- */
$fprop_test = [];   // valores recién probados: el formulario los conserva aunque no todos sean columnas de source_proposals
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('act'), ['fprop_probar', 'fprop_ok', 'fprop_no'], true)) {
    $q = $pdo->prepare("SELECT * FROM source_proposals WHERE prop_id = ? AND status = 'pending'"); $q->execute([(int)post('pid')]);
    if (!($p = $q->fetch())) $out[] = 'Esa propuesta ya no está pendiente.';
    elseif (post('act') === 'fprop_probar') {
        // Se prueba con lo escrito en el formulario (no con la fila antigua): «probar» no debe deshacer los cambios.
        $home = array_key_exists('home', $_POST) ? mb_substr(trim(post('home')), 0, 200) : $p['home'];
        $feed = array_key_exists('feed', $_POST) ? mb_substr(trim(post('feed')), 0, 300) : $p['feed'];
        $name = mb_substr(trim(post('name')), 0, 48) ?: $p['name'];
        $kind = in_array(post('kind'), ['medio', 'newsletter', 'youtube', 'agregador'], true) ? post('kind') : $p['kind'];
        $descr = array_key_exists('descr', $_POST) ? (mb_substr(trim(post('descr')), 0, 200) ?: null) : $p['descr'];
        $slang = preg_match('/^[a-z]{2}$/', post('lang')) ? post('lang') : '';
        $r = fprop_probar($feed, $home);
        $effFeed = $r['feed'] !== '' ? $r['feed'] : $feed;   // si la web anuncia otro RSS, se guarda el que funciona
        $effLang = $slang !== '' ? $slang : $r['lang'];
        $pdo->prepare("UPDATE source_proposals SET name = ?, kind = ?, home = ?, feed = ?, descr = ?, lang = ?, test_items = ?, test_info = ? WHERE prop_id = ?")
            ->execute([$name, $kind, $home, $effFeed, $descr, $effLang, $r['items'], fprop_info($r), $p['prop_id']]);
        $fprop_test[(int)$p['prop_id']] = [
            'name' => $name, 'kind' => $kind, 'home' => $home, 'feed' => $effFeed, 'descr' => $descr, 'lang' => $effLang,
            'topic_id' => (int)post('topic_id'),
            'interval_min' => max(1, min(1440, (int)post('interval_min'))),
        ];
        if (array_key_exists('slug', $_POST)) $fprop_test[(int)$p['prop_id']]['slug'] = mb_substr(strtolower(trim(post('slug'))), 0, 24);
        $out[] = "«{$name}»: " . ($r['items'] ? "{$r['items']} noticias en el RSS, idioma detectado " . ($r['lang'] ?: '?') . ", la última de {$r['last']}." : "el RSS no se lee — {$r['error']}");
    } elseif (post('act') === 'fprop_no') {
        $motivo = mb_substr(trim(post('reply')), 0, 300);
        $pdo->prepare("UPDATE source_proposals SET status = 'rejected', reply = ?, reviewed_by = ?, reviewed = NOW() WHERE prop_id = ?")->execute([$motivo ?: null, user()['user_id'], $p['prop_id']]);
        // la fuente ya existia (se la añadio el desde «Mis medios», migra-108): sigue siendo solo suya salvo que se marque «retirar»
        $retirada = $p['source_id'] && post('retirar') === '1';
        if ($retirada) $pdo->prepare("UPDATE sources SET status = 'off' WHERE source_id = ? AND listed = 0")->execute([(int)$p['source_id']]);
        fprop_avisar($pdo, (int)user()['user_id'], (int)$p['user_id'], "Hola. Tu propuesta de fuente «{$p['name']}» ({$p['home']}) no se ha añadido al catálogo" . ($p['source_id'] ? ($retirada ? ' y se ha retirado de tus medios' : '; la sigues teniendo en tus medios') : '') . "." . ($motivo !== '' ? " Motivo: $motivo" : '') . " Gracias por proponerla.");
        $out[] = "«{$p['name']}» rechazada; se le ha avisado por mensaje.";
    } else {
        $slug = strtolower(trim(post('slug')));
        $kind = in_array(post('kind'), ['newsletter', 'youtube', 'agregador'], true) ? post('kind') : 'medio';
        $name = mb_substr(trim(post('name')), 0, 48);
        $home = trim(post('home')); $feed = trim(post('feed'));
        $descr = mb_substr(trim(post('descr')), 0, 200) ?: null;
        $slang = preg_match('/^[a-z]{2}$/', post('lang')) ? post('lang') : '';
        $topic = (int)post('topic_id') ?: null;
        $iv = max(1, min(1440, (int)(post('interval_min') ?: ($kind === 'newsletter' ? 1440 : 60))));
        if (!preg_match('/^[a-z0-9\-]{2,24}$/', $slug)) $out[] = 'Slug no válido (2–24 letras minúsculas, números o guion).';
        elseif ($name === '') $out[] = 'Falta el nombre.';
        elseif (!preg_match('#^https?://[^\s]+$#i', $home) || !preg_match('#^https?://[^\s]+$#i', $feed)) $out[] = 'Web y RSS deben ser URLs http(s).';
        else {
            try {
                if ($p['source_id']) {   // ya creada por quien se la añadio (migra-108): se corrigen sus datos y pasa al catalogo publico
                    $sid = (int)$p['source_id'];
                    $pdo->prepare("UPDATE sources SET slug = ?, kind = ?, name = ?, home = ?, descr = ?, lang = ?, topic_id = ?, feed_portada = ?, interval_min = ?, status = 'ok', listed = 1 WHERE source_id = ?")
                        ->execute([$slug, $kind, $name, $home, $descr, $slang, $topic, $feed, $iv, $sid]);
                } else {
                    $pdo->prepare("INSERT INTO sources (slug, kind, name, home, descr, lang, skin, topic_id, feed_portada, feed_nuevas, interval_min, status, featured) VALUES (?,?,?,?,?,?,'',?,?,'',?,'ok',0)")
                        ->execute([$slug, $kind, $name, $home, $descr, $slang, $topic, $feed, $iv]);
                    $sid = (int)$pdo->lastInsertId();
                }
                require_once __DIR__ . '/../lib/fuentes.php';
                fuente_alta_marca($pdo, $slug);   // fecha de alta en el catálogo: nueva o recién publicada (migra-196)
                $pdo->prepare("UPDATE source_proposals SET status = 'ok', source_id = ?, reviewed_by = ?, reviewed = NOW() WHERE prop_id = ?")->execute([$sid, user()['user_id'], $p['prop_id']]);
                fprop_avisar($pdo, (int)user()['user_id'], (int)$p['user_id'], "Hola. Tu propuesta «{$name}» ya está en el catálogo: /fuente/{$slug} — puedes elegirla en tu perfil, en «" . ($kind === 'newsletter' ? 'Mis substacks' : ($kind === 'youtube' ? 'Mis canales' : 'Mis medios')) . "». Gracias por proponerla.");
                $out[] = "«{$name}» añadida al catálogo (/fuente/{$slug}); el lector la leerá en los próximos minutos. Se le ha avisado por mensaje.";
            } catch (PDOException $e) { $out[] = 'Ese slug ya existe: elige otro.'; }
        }
    }
}

try {
    $q = $pdo->query("SELECT m.*, u.login AS decider,
                             CASE m.item_type WHEN 'story' THEN CONCAT(s.title, IF(s.content IS NULL OR s.content = '', '', CONCAT('\n\n', s.content))) WHEN 'comment' THEN c.content ELSE ch.content END AS txt,
                             CASE m.item_type WHEN 'story' THEN s.story_id WHEN 'comment' THEN c.story_id ELSE NULL END AS sid,
                             cs.title AS stitle, cs.status AS sstatus, COALESCE(au.login, c.alias, ch.alias) AS autor,
                             pc.comment_id AS pid, COALESCE(pu.login, pc.alias) AS pautor, pc.content AS ptxt, pc.status AS pstatus,
                             chr.msg_id AS rid, COALESCE(ru.login, chr.alias) AS rautor, chr.content AS rtxt
                        FROM mod_queue m
                        LEFT JOIN stories s  ON m.item_type = 'story'   AND s.story_id  = m.ref_id
                        LEFT JOIN comments c ON m.item_type = 'comment' AND c.comment_id = m.ref_id
                        LEFT JOIN chat ch    ON m.item_type = 'chat'    AND ch.msg_id   = m.ref_id
                        LEFT JOIN stories cs ON cs.story_id = c.story_id
                        LEFT JOIN users au   ON au.user_id = COALESCE(c.user_id, ch.user_id)
                        LEFT JOIN comments pc ON pc.comment_id = c.parent_id
                        LEFT JOIN users pu   ON pu.user_id = pc.user_id
                        LEFT JOIN chat chr   ON chr.msg_id = ch.reply_to
                        LEFT JOIN users ru   ON ru.user_id = chr.user_id
                        LEFT JOIN users u    ON u.user_id = m.decided_by
                       WHERE m.status IN ('hidden','flag','needs_human')
                       ORDER BY FIELD(m.status, 'hidden', 'flag', 'needs_human'), m.score DESC, m.item_id LIMIT 100")->fetchAll();
    $qstats = $pdo->query("SELECT SUM(status IN ('queued','processing')) cola, SUM(status = 'ok' AND processed > NOW() - INTERVAL 1 DAY) ok24,
                                  SUM(category IS NOT NULL AND processed > NOW() - INTERVAL 1 DAY) sen24 FROM mod_queue")->fetch();
} catch (Throwable $e) { $q = []; $qstats = null; }   // sin la migracion 062

$TABS = ['ia' => 'IA', 'reportes' => 'Reportes'];
if (sancion_es_staff(user())) { $TABS['sanciones'] = 'Sanciones'; $TABS['apelaciones'] = 'Apelaciones'; }   // solo nivel mod/admin (migra-239)
$TABS += ['fuentes' => 'Fuentes', 'errores' => 'Errores', 'votos' => 'Votos', 'temas' => 'Temas', 'etiquetas' => 'Etiquetas', 'dominios' => 'Correos', 'medios' => 'Medios bloqueados', 'registro' => 'Registro'];
$tab = (string)($_GET['t'] ?? $_POST['t'] ?? 'ia');
if (!isset($TABS[$tab])) $tab = 'ia';
// pendientes en la pestaña: lo que espera decision (señalado por la IA, reportes abiertos, propuestas de fuentes, fuentes con error)
$pend = mod_pendientes();
$pend['ia'] = count($q);   // la lista de arriba va limitada a 100: el contador de la pestaña es el de lo que se ve
page_header('Moderación');
echo "<div class=\"admin\"><h1>Moderación</h1>";
echo "<nav class=\"tabs\">";
foreach ($TABS as $k => $v) echo "<a href=\"/moderacion?t=$k\"" . ($k === $tab ? ' class="on"' : '') . ">$v" . (!empty($pend[$k]) ? " <small>{$pend[$k]}</small>" : '') . "</a>";
echo "</nav>";
if ($tab === 'ia') {
    try { $pm = $pdo->query("SELECT domain FROM oncf_peers WHERE premod = 1 AND status IN ('activa','preparada') ORDER BY domain")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { $pm = []; }   // migra-243
    if ($pm) echo "<p class=\"notice\">Los comentarios que llegan de <b>" . h(implode(', ', $pm)) . "</b> (sitios federados) no se publican hasta que los apruebe aquí un moderador. Se cambia en <a href=\"/federacion\">Federación</a>, en las reglas de cada sitio.</p>";
    if (premod_anon()) echo "<p class=\"notice\">Lo que escriben los <b>anónimos</b> (comentarios, chat, hilos en los foros) no se publica hasta que lo apruebe aquí un moderador (<code>premod_anon = 1</code>, migra-183).</p>";
if (!mod_on()) echo "<p class=\"notice\">La IA moderadora está apagada (<code>mod_enabled = 0</code>): todo se publica y nada pasa por ella. Los reportes siguen llegando aquí.</p>";
else echo "<p class=\"notice\">Todo se publica al momento. La IA local (en el PC de la redacción) lo revisa después con el criterio de las <a href=\"/normas\">normas de uso</a> y señala aquí lo dudoso" . (cfg('mod_auto_hide') === '1' ? "; lo muy claro" . (($hc = trim((string)cfg('mod_hide_cats', 'spam'))) !== '' ? " (" . h($hc) . ")" : "") . (($ht = trim((string)cfg('mod_hide_types', 'comment'))) !== '' ? " en " . h(str_replace(['comment', 'story', 'chat'], ['comentarios', 'envíos', 'chat'], $ht)) : "") . (cfg('mod_hide_links_only', '1') === '1' ? ", y solo con enlace," : "") . (cfg('mod_hide_registered', '0') === '1' ? "" : " y solo si es de un anónimo,") . " lo oculta hasta que lo veáis" : "; no oculta nada (<code>mod_auto_hide = 0</code>)") . ". Decidís vosotros. " . h(mod_worker_line()) . "</p>";
}
if ($out) echo "<pre>" . h(implode("\n", $out)) . "</pre>";

if ($tab === 'ia') {
/* ---- revision de la IA local ---- */
$TY = ['story' => 'envío', 'comment' => 'comentario', 'chat' => 'chat'];
$talk = mod_talk_map($pdo, array_map(fn($m) => [$m['item_type'], (int)$m['ref_id']], $q));   // conversación de cada elemento (migra-191)
echo "<h3 id=\"ia\">Señalado por la IA (" . count($q) . ")</h3>";
echo "<p class=\"meta\">" . h(t('Cada elemento tiene su conversación: dejad ahí los mensajes para poneros de acuerdo antes de decidir. Cuando la decisión pase al registro, la conversación se leerá allí y ya no se podrá editar.')) . "</p>";
if ($qstats) echo "<p><small>En cola: " . (int)$qstats['cola'] . " · últimas 24 h: " . (int)$qstats['ok24'] . " sin problemas, " . (int)$qstats['sen24'] . " señalados.</small></p>";
if (!$q) echo "<p>Nada pendiente.</p>";
$qrep = [
    'comment' => mod_reporters_map($pdo, 'comment', array_map(fn($m) => $m['item_type'] === 'comment' ? (int)$m['ref_id'] : 0, $q)),
    'chat' => mod_reporters_map($pdo, 'chat', array_map(fn($m) => $m['item_type'] === 'chat' ? (int)$m['ref_id'] : 0, $q)),
];
foreach ($q as $m) {
    $link = $m['item_type'] === 'chat' ? "/chat?m={$m['ref_id']}#m{$m['ref_id']}" : ($m['item_type'] === 'comment' ? "/hilo/{$m['sid']}#c{$m['ref_id']}" : "/hilo/{$m['ref_id']}");
    $v = json_decode((string)$m['verdict'], true) ?: [];
    $premod = ($m['reason'] ?? '') === 'premod';   // escrito sin cuenta, pendiente de aprobar (migra-183): nunca ha estado a la vista
    $estado = $premod ? '<b>pendiente de aprobar</b> (premoderación)' : ['hidden' => '<b>oculto provisionalmente</b>', 'flag' => 'visible, señalado', 'needs_human' => 'la IA no ha podido decidir'][$m['status']];
    $repnames = in_array($m['item_type'], ['comment', 'chat'], true) ? mod_reporters_html($qrep[$m['item_type']][(int)$m['ref_id']] ?? []) : '';
    echo "<div class=\"repitem\"><div class=\"rephead\"><b>" . $TY[$m['item_type']] . " #{$m['ref_id']}</b> " . ($m['status'] !== 'hidden' || $m['item_type'] === 'story' ? "<a href=\"$link\">ver</a>" : "") . "<span class=\"meta\"> · $estado · " . h(hace($m['created'])) . ($repnames !== '' ? " · " . t('Reportado por %s', $repnames) : ($m['priority'] && !$premod ? " · reportado" : "")) . "</span></div>";
    echo "<p class=\"meta\">" . h(mod_note_line($m)) . "</p>";
    // donde esta (28/10/2026): hilo al que pertenece el comentario y de que cuelga; en el chat, a que mensaje responde
    if ($m['item_type'] === 'comment') {
        $ctx = "Por <b>" . h((string)$m['autor']) . "</b> en el hilo <a href=\"/hilo/{$m['sid']}\">«" . h(mb_strimwidth((string)$m['stitle'], 0, 90, '…')) . "»</a>"
             . (in_array($m['sstatus'], ['pending_mod', 'rejected', 'discard'], true) ? " <i>(hilo no visible: {$m['sstatus']})</i>" : "");
        if ($m['pid']) $ctx .= " · responde a <a href=\"/hilo/{$m['sid']}#c{$m['pid']}\">#{$m['pid']}</a> de <b>" . h((string)$m['pautor']) . "</b>: «" . h(mb_strimwidth(preg_replace('/\s+/', ' ', (string)$m['ptxt']), 0, 120, '…')) . "»" . ($m['pstatus'] !== 'ok' ? " <i>(no visible)</i>" : "");
        else $ctx .= " · comentario raíz";
        echo "<p class=\"meta\">$ctx</p>";
    } elseif ($m['item_type'] === 'chat') {
        echo "<p class=\"meta\">Por <b>" . h((string)$m['autor']) . "</b>" . ($m['rid'] ? " · responde a <a href=\"/chat?m={$m['rid']}#m{$m['rid']}\">#{$m['rid']}</a> de <b>" . h((string)$m['rautor']) . "</b>: «" . h(mb_strimwidth(preg_replace('/\s+/', ' ', (string)$m['rtxt']), 0, 120, '…')) . "»" : "") . "</p>";
    }
    echo "<blockquote class=\"quote\">" . saltos(h(mb_strimwidth((string)$m['txt'], 0, $premod && $m['item_type'] === 'story' ? 6000 : 600, '…'))) . "</blockquote>";   // un hilo premoderado se lee entero aqui
    if (!empty($v['cita'])) echo "<p class=\"meta\">Fragmento: «" . h($v['cita']) . "»</p>";
    echo "<div class=\"repacts\"><form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"ia\"><input type=\"hidden\" name=\"item\" value=\"{$m['item_id']}\">";
    echo "<button class=\"btn danger\" name=\"dec\" value=\"remove\" title=\"" . ($m['item_type'] === 'story' ? 'el envío se rechaza' : ($m['status'] === 'hidden' ? 'desaparece sin dejar rastro (estaba oculto)' : 'se queda con el texto sustituido por el aviso')) . "\">" . ($m['status'] === 'hidden' && $m['item_type'] !== 'story' ? 'Eliminar' : 'Retirar') . "</button> ";
    echo "<button class=\"btn\" name=\"dec\" value=\"keep\" title=\"" . ($premod ? 'se publica' : ($m['status'] === 'hidden' ? 'vuelve a verse' : 'se queda como está')) . "\">" . ($premod ? 'Aprobar' : ($m['status'] === 'hidden' ? 'Restaurar' : 'Se queda')) . "</button></form></div>";   // la conversación va debajo de los botones, no en su misma fila
    $kk = $m['item_type'] . ':' . (int)$m['ref_id'];
    echo mod_talk_html($m['item_type'], (int)$m['ref_id'], $talk[$kk] ?? [], ($GLOBALS['DDD_TALK_OPEN'] ?? '') === $kk) . "</div>";
}

} elseif ($tab === 'reportes') {
/* ---- comentarios reportados ---- */
$reps = $pdo->query("SELECT c.comment_id, c.story_id, c.content, c.alias, c.created, c.user_id, u.login, s.title,
                            COUNT(*) n, MIN(r.created) first_rep, GROUP_CONCAT(DISTINCT r.reason ORDER BY r.reason) reasons
                       FROM comment_reports r JOIN comments c ON c.comment_id = r.comment_id JOIN stories s ON s.story_id = c.story_id
                       LEFT JOIN users u ON u.user_id = c.user_id
                      WHERE r.status = 'open' AND c.status = 'ok' AND c.deleted = 0
                      GROUP BY c.comment_id ORDER BY n DESC, first_rep ASC LIMIT 100")->fetchAll();
$RZ = report_reasons();
$notes = mod_notes($pdo, 'comment', array_column($reps, 'comment_id'));
$rnames = mod_reporters_map($pdo, 'comment', array_column($reps, 'comment_id'));
/* ---- mensajes del chat reportados (se consultan aquí para tener la conversación de los dos tipos de una vez) ---- */
try {
    $creps = $pdo->query("SELECT c.msg_id, c.content, c.alias, c.created, c.user_id, u.login,
                                 COUNT(*) n, MIN(r.created) first_rep, GROUP_CONCAT(DISTINCT r.reason ORDER BY r.reason) reasons
                            FROM chat_reports r JOIN chat c ON c.msg_id = r.msg_id LEFT JOIN users u ON u.user_id = c.user_id
                           WHERE r.status = 'open' AND c.status = 'ok' AND c.deleted = 0
                           GROUP BY c.msg_id ORDER BY n DESC, first_rep ASC LIMIT 100")->fetchAll();
} catch (Throwable $e) { $creps = []; }
$cnotes = mod_notes($pdo, 'chat', array_column($creps, 'msg_id'));
$crnames = mod_reporters_map($pdo, 'chat', array_column($creps, 'msg_id'));
/* conversación de los moderadores sobre lo reportado (13/11/2026): la misma de la pestaña IA, por comentario y por mensaje del chat */
$talk = mod_talk_map($pdo, array_merge(
    array_map(fn($r) => ['comment', (int)$r['comment_id']], $reps),
    array_map(fn($r) => ['chat', (int)$r['msg_id']], $creps)
));
echo "<h3 id=\"reportes\">Comentarios reportados (" . count($reps) . ")</h3>";
echo "<p class=\"meta\">" . h(t('Cada comentario reportado tiene su conversación: dejad ahí los mensajes para poneros de acuerdo antes de decidir.')) . "</p>";
if (!$reps) echo "<p>No hay reportes pendientes.</p>";
foreach ($reps as $r) {
    $who = ($r['login'] && ghost_over_comment($r['created'])) ? $r['login'] : $r['alias'];
    $motivos = implode(', ', array_map(fn($k) => $RZ[$k] ?? $k, explode(',', $r['reasons'])));
    $repnames = mod_reporters_html($rnames[(int)$r['comment_id']] ?? []);
    echo "<div class=\"repitem\"><div class=\"rephead\"><b>" . h($who) . "</b> en <a href=\"/hilo/{$r['story_id']}#c{$r['comment_id']}\">" . h(mb_strimwidth(titulo_plano($r['title']), 0, 70, '…')) . "</a>";
    echo "<span class=\"meta\"> · " . h(hace($r['created'])) . " · <b>{$r['n']}</b> " . ($r['n'] == 1 ? 'reporte' : 'reportes') . ($repnames !== '' ? " · " . t('Reportado por %s', $repnames) : '') . " · " . h($motivos) . "</span></div>";
    echo "<blockquote class=\"quote\">" . saltos(h(mb_strimwidth($r['content'], 0, 600, '…'))) . "</blockquote>";
    if ($nl = mod_note_line($notes[(int)$r['comment_id']] ?? null)) echo "<p class=\"meta\">" . h($nl) . "</p>";
    echo "<div class=\"repacts\"><form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"rep_borrar\"><input type=\"hidden\" name=\"cid\" value=\"{$r['comment_id']}\"><button class=\"btn danger\" title=\"sustituye el texto por el aviso\">Borrar comentario</button></form>";
    echo "<form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"rep_descartar\"><input type=\"hidden\" name=\"cid\" value=\"{$r['comment_id']}\"><button class=\"btn\" title=\"el comentario se queda; los reportes se cierran\">Descartar reporte</button></form>";
    echo "<a class=\"btn\" href=\"/editar-comentario?id={$r['comment_id']}\">editar</a></div>";
    $kk = 'comment:' . (int)$r['comment_id'];
    echo mod_talk_html('comment', (int)$r['comment_id'], $talk[$kk] ?? [], ($GLOBALS['DDD_TALK_OPEN'] ?? '') === $kk) . "</div>";   // conversación de los moderadores (13/11/2026)
}
/* ---- mensajes del chat reportados ---- */
echo "<h3 id=\"chat\">Mensajes del chat reportados (" . count($creps) . ")</h3>";
if (!$creps) echo "<p>No hay reportes pendientes.</p>";
foreach ($creps as $r) {
    $motivos = implode(', ', array_map(fn($k) => $RZ[$k] ?? $k, explode(',', $r['reasons'])));
    $repnames = mod_reporters_html($crnames[(int)$r['msg_id']] ?? []);
    echo "<div class=\"repitem\"><div class=\"rephead\"><b>" . h(chat_who($r)) . "</b> <a href=\"/chat?m={$r['msg_id']}#m{$r['msg_id']}\">#{$r['msg_id']}</a>";
    echo "<span class=\"meta\"> · " . h(hace($r['created'])) . " · <b>{$r['n']}</b> " . ($r['n'] == 1 ? 'reporte' : 'reportes') . ($repnames !== '' ? " · " . t('Reportado por %s', $repnames) : '') . " · " . h($motivos) . "</span></div>";
    echo "<blockquote class=\"quote\">" . saltos(h(mb_strimwidth($r['content'], 0, 600, '…'))) . "</blockquote>";
    if ($nl = mod_note_line($cnotes[(int)$r['msg_id']] ?? null)) echo "<p class=\"meta\">" . h($nl) . "</p>";
    echo "<div class=\"repacts\"><form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"chat_borrar\"><input type=\"hidden\" name=\"mid\" value=\"{$r['msg_id']}\"><button class=\"btn danger\" title=\"sustituye el texto por el aviso\">Borrar mensaje</button></form>";
    echo "<form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"chat_descartar\"><input type=\"hidden\" name=\"mid\" value=\"{$r['msg_id']}\"><button class=\"btn\" title=\"el mensaje se queda; los reportes se cierran\">Descartar reporte</button></form></div>";
    $kk = 'chat:' . (int)$r['msg_id'];
    echo mod_talk_html('chat', (int)$r['msg_id'], $talk[$kk] ?? [], ($GLOBALS['DDD_TALK_OPEN'] ?? '') === $kk) . "</div>";   // conversación de los moderadores (13/11/2026)
}
} elseif ($tab === 'sanciones') {
/* ---- sanciones (migra-239): imponer y ver las ultimas; el expediente completo de cada persona esta en su perfil ---- */
echo "<h3 id=\"sanciones\">Sanciones</h3>";
echo "<p><small>Impón una sanción argumentada. El nivel lo elige quien sanciona; las cifras salen de Admin → Config y quedan congeladas en cada sanción. El historial completo de cada persona está en su perfil, en el bloque «Sanciones y expediente».</small></p>";
echo "<details class=\"editbox\" id=\"sancionar\"" . (isset($_GET['nueva']) ? ' open' : '') . "><summary>Imponer una sanción</summary>";
echo "<form class=\"plain\" method=\"post\"><input type=\"hidden\" name=\"act\" value=\"sancion_crear\">"
   . "<label>Usuario (nick)</label><input type=\"text\" name=\"login\" required maxlength=\"32\" autocomplete=\"off\">"
   . "<label>Nivel</label><select name=\"level\">";
foreach (SANCION_NIVELES as $k => $lbl) echo "<option value=\"$k\">" . h(sancion_tarifa_linea($k)) . "</option>";
echo "</select><small class=\"hint\">Tarifa en vigor: ";
$tarLines = [];
foreach (SANCION_NIVELES as $k => $lbl) $tarLines[] = sancion_tarifa_linea($k);
echo h(implode(' · ', $tarLines)) . "</small>";
echo "<label>Motivo (argumentado, obligatorio)</label><textarea name=\"reason\" rows=\"3\" maxlength=\"" . SANCION_MAX_MOTIVO . "\" required placeholder=\"Qué ha pasado y por qué se sanciona\"></textarea>";
echo "<button class=\"btn danger\">Imponer sanción</button></form>";
echo "<p><small>También puedes sancionar desde el perfil del usuario, en el bloque «Sanciones y expediente». El autor de una sanción puede escribir en el debate de su apelación, pero no resolverla.</small></p></details>";
$srows = sancion_ultimas($pdo, 100);
if (!$srows) echo "<p class=\"end\">No hay sanciones todavía.</p>";
else {
    echo "<h4>Últimas sanciones</h4><table class=\"modlog\"><tr><th>fecha</th><th>usuario</th><th>nivel</th><th>aura</th><th>baneo hasta</th><th>estado</th><th>quién</th><th>apelación</th></tr>";
    foreach ($srows as $r) {
        $est = sancion_estado($r);
        echo "<tr><td style=\"white-space:nowrap\">" . h(date('d/m/Y H:i', strtotime((string)$r['created']))) . "</td>";
        echo "<td><a href=\"/u/" . rawurlencode((string)$r['login']) . "?sancion=" . (int)$r['sanction_id'] . "#sanciones\">" . h((string)$r['login']) . "</a></td>";
        echo "<td>" . h(SANCION_NIVELES[(string)$r['level']] ?? (string)$r['level']) . ((string)$r['level'] !== (string)$r['original_level'] ? " <small>(era " . h(SANCION_NIVELES[(string)$r['original_level']] ?? '') . ")</small>" : '') . "</td>";
        echo "<td>−" . h(num_es((float)$r['aura_net'])) . "</td>";
        echo "<td>" . (!empty($r['ends_at']) ? h(date('d/m/Y H:i', strtotime((string)$r['ends_at']))) : '—') . "</td>";
        echo "<td>" . h($est) . "</td>";
        echo "<td>" . h(($r['by_login'] ?? '') ?: '—') . "</td>";
        echo "<td>" . (!empty($r['appeal_id']) ? "<a href=\"/moderacion?t=apelaciones&amp;id=" . (int)$r['appeal_id'] . "\">" . (!empty($r['appeal_resolved']) ? 'resuelta' : 'pendiente') . "</a>" : '—') . "</td></tr>";
    }
    echo "</table>";
}
} elseif ($tab === 'apelaciones') {
/* ---- apelaciones (migra-239): una por sancion, con debate privado del staff y resolucion con cambio de nivel ---- */
$aid = (int)($_GET['id'] ?? 0);
echo "<h3 id=\"apelaciones\">Apelaciones</h3>";
if ($aid > 0) {
    $ap = sancion_apelacion($pdo, $aid);
    if (!$ap) echo "<p class=\"end\">Esa apelación no existe. <a href=\"/moderacion?t=apelaciones\">Volver</a></p>";
    else {
        echo "<p><a href=\"/moderacion?t=apelaciones\">← todas las apelaciones</a></p>";
        $sanct = ['by_id' => $ap['by_id'], 'by_level' => $ap['by_level'], 'show_author' => $ap['show_author'], 'level' => $ap['level'], 'original_level' => $ap['original_level'], 'created' => $ap['sanction_created'], 'ends_at' => $ap['ends_at'], 'revoked_at' => $ap['revoked_at'], 'aura_net' => $ap['aura_net'], 'aura_penalty' => $ap['aura_penalty'], 'reason' => $ap['reason'], 'show_resolver' => $ap['show_resolver']];
        echo "<div class=\"repitem\"><div class=\"rephead\"><b>Apelación #$aid</b><span class=\"meta\"> · presentada " . h(date('d/m/Y H:i', strtotime((string)$ap['created']))) . "</span></div>";
        echo "<p class=\"meta\">Sancionado: <a href=\"/u/" . rawurlencode((string)$ap['login']) . "?sancion=" . (int)$ap['sanction_id'] . "#sanciones\">" . h((string)$ap['login']) . "</a> · Sanción #" . (int)$ap['sanction_id'] . " · " . h(SANCION_NIVELES[(string)$ap['original_level']] ?? '') . ((string)$ap['original_level'] !== (string)$ap['level'] ? ' → ' . h(SANCION_NIVELES[(string)$ap['level']] ?? '') : '') . " · aura −" . h(num_es((float)$ap['aura_net'])) . (!empty($ap['ends_at']) ? ' · fin de baneo ' . h(date('d/m/Y H:i', strtotime((string)$ap['ends_at']))) : '') . "</p>";
        echo "<p class=\"meta\">Impuesta por <b>" . h(($ap['by_login'] ?? '') ?: 'moderación') . "</b>" . ($ap['by_id'] ? ' (' . h((string)$ap['by_level']) . ')' : '') . " el " . h(date('d/m/Y H:i', strtotime((string)$ap['sanction_created']))) . "</p>";
        echo "<p class=\"meta\">Motivo de la sanción:</p><blockquote class=\"quote\">" . saltos(h((string)$ap['reason'])) . "</blockquote>";
        echo "<p class=\"meta\"><b>Apelación del usuario:</b></p><blockquote class=\"quote\">" . saltos(h((string)$ap['body'])) . "</blockquote>";
        $hist = sancion_lista_usuario($pdo, (int)$ap['sanctioned_id']);
        if ($hist) {
            echo "<details class=\"modtalk\"><summary>Expediente del usuario (" . count($hist) . ")</summary><div class=\"modtalk-body\"><table>";
            foreach ($hist as $hs) {
                echo "<tr><td>#" . (int)$hs['sanction_id'] . "</td><td>" . h(date('d/m/Y', strtotime((string)$hs['created']))) . "</td><td>" . h(SANCION_NIVELES[(string)$hs['level']] ?? '') . "</td><td>−" . h(num_es((float)$hs['aura_net'])) . "</td><td>" . h(sancion_estado($hs)) . "</td><td>" . h((string)$hs['reason']) . "</td></tr>";
            }
            echo "</table></div></details>";
        }
        $msgs = sancion_mensajes($pdo, $aid);
        echo "<p class=\"meta\"><b>Conversación privada de moderadores</b> (el usuario sancionado no la ve):</p>";
        echo "<div class=\"modtalk-thread\">";
        if (!$msgs) echo "<p class=\"meta\">Sin mensajes todavía.</p>";
        foreach ($msgs as $m) echo "<div class=\"modtalk-msg\"><b>" . h((string)$m['login']) . "</b> <span class=\"meta\">· " . h(hace((string)$m['created'])) . "</span><p>" . saltos(h((string)$m['body'])) . "</p></div>";
        echo "</div>";
        if (empty($ap['resolved_at'])) {
            echo "<form method=\"post\" class=\"modtalk-form\"><input type=\"hidden\" name=\"act\" value=\"apelacion_escribir\"><input type=\"hidden\" name=\"appeal_id\" value=\"$aid\"><textarea name=\"body\" rows=\"2\" maxlength=\"" . SANCION_MAX_MENSAJE . "\" placeholder=\"Escribe a los demás moderadores…\" required></textarea><button class=\"btn sm\">Enviar mensaje</button></form>";
        } else {
            echo "<p class=\"meta\">Solo lectura: la apelación ya está resuelta.</p>";
        }
        if (!empty($ap['resolved_at'])) {
            $res = (string)$ap['resolution'];
            echo "<div class=\"notice\"><p><b>Resuelta el " . h(date('d/m/Y H:i', strtotime((string)$ap['resolved_at']))) . " por " . h(($ap['resolved_login'] ?? '') ?: 'moderación') . "</b></p>";
            $resTxt = ['retirada' => 'Retirada', 'mantenida' => 'Mantenida', 'modificada' => 'Modificada de ' . (SANCION_NIVELES[(string)$ap['level_before']] ?? '') . ' a ' . (SANCION_NIVELES[(string)$ap['level_after']] ?? '')][$res] ?? $res;
            echo "<p>Decisión: <b>" . h($resTxt) . "</b>. Aura devuelta: " . h(num_es((float)$ap['aura_returned'])) . "; aura cobrada: " . h(num_es((float)$ap['aura_charged'])) . ". Baneo: " . (!empty($ap['ban_before']) ? h(date('d/m/Y H:i', strtotime((string)$ap['ban_before']))) : '—') . " → " . (!empty($ap['ban_after']) ? h(date('d/m/Y H:i', strtotime((string)$ap['ban_after']))) : '—') . ".</p>";
            echo "<p>Respuesta al usuario:</p><blockquote class=\"quote\">" . saltos(h((string)$ap['response'])) . "</blockquote></div>";
        } else {
            echo "<h4>Resolver la apelación</h4>";
            if (sancion_puede_resolver(user(), $sanct)) {
                $curNivel = (string)$ap['level'];
                $frozen = sancion_tarifa_de($sanct);
                echo "<form class=\"plain\" method=\"post\"><input type=\"hidden\" name=\"act\" value=\"apelacion_resolver\"><input type=\"hidden\" name=\"appeal_id\" value=\"$aid\">";
                echo "<label>Resultado de la apelación</label><select name=\"resultado\" required>";
                echo "<optgroup label=\"Mantener\"><option value=\"mantener\">Mantener la sanción — sigue en " . h(SANCION_NIVELES[$curNivel] ?? $curNivel) . "</option></optgroup>";
                echo "<optgroup label=\"Retirar\"><option value=\"retirar\">Retirar la sanción — devuelve " . h(num_es((float)$ap['aura_net'])) . " de aura y anula el baneo</option></optgroup>";
                echo "<optgroup label=\"Cambiar de nivel\">";
                foreach (SANCION_NIVELES as $k => $lbl) {
                    if ($k === $curNivel) continue;
                    $c = $frozen[$k];
                    echo "<option value=\"nivel:$k\">" . h(SANCION_NIVELES[$k]) . " — −" . h(num_es($c['aura'])) . " aura" . ($k === 'advertencia' ? ', sin baneo' : ', ' . (int)$c['dias'] . ' ' . ((int)$c['dias'] === 1 ? 'día' : 'días') . ' de baneo') . "</option>";
                }
                echo "</optgroup></select><small class=\"hint\">Recalcula con la tarifa congelada de esta sanción: devuelve o cobra la diferencia de aura y fija el baneo como imposición + días del nuevo nivel (si ya pasó, se levanta; si sube y aún no ha pasado, sigue).</small>";
                echo "<label>Respuesta para el usuario (obligatoria)</label><textarea name=\"response\" rows=\"3\" maxlength=\"" . SANCION_MAX_RESPUESTA . "\" required></textarea><button class=\"btn\">Resolver apelación</button></form>";
            } else {
                echo "<p class=\"notice\">" . (sancion_es_autor(user(), $sanct) ? 'Tú impusiste esta sanción: puedes participar en el debate, pero no resolver la apelación (solo otro moderador o, si la impuso un admin, otro admin).' : 'No puedes resolver esta apelación.') . "</p>";
            }
        }
        echo "</div>";
    }
} else {
    $aps = sancion_apelaciones_lista($pdo, 200);
    if (!$aps) echo "<p class=\"end\">No hay apelaciones todavía.</p>";
    else {
        echo "<table class=\"modlog\"><tr><th>id</th><th>fecha</th><th>usuario</th><th>sanción</th><th>estado</th><th></th></tr>";
        foreach ($aps as $a) {
            echo "<tr><td>#" . (int)$a['appeal_id'] . "</td><td>" . h(date('d/m/Y H:i', strtotime((string)$a['created']))) . "</td>";
            echo "<td><a href=\"/u/" . rawurlencode((string)$a['sanctioned_login']) . "?sancion=" . (int)$a['sanction_id'] . "#sanciones\">" . h((string)$a['sanctioned_login']) . "</a></td>";
            echo "<td>" . h(SANCION_NIVELES[(string)$a['original_level']] ?? '') . ((string)$a['level'] !== (string)$a['original_level'] ? ' → ' . h(SANCION_NIVELES[(string)$a['level']] ?? '') : '') . "</td>";
            echo "<td>" . (empty($a['resolved_at']) ? '<b>pendiente</b>' : 'resuelta') . "</td>";
            echo "<td><a href=\"/moderacion?t=apelaciones&amp;id=" . (int)$a['appeal_id'] . "\">" . (empty($a['resolved_at']) ? 'ver / debatir' : 'ver') . "</a></td></tr>";
        }
        echo "</table>";
    }
}
} elseif ($tab === 'fuentes') {
/* ---- fuentes propuestas ---- */
try { $props = $pdo->query("SELECT p.*, u.login, u.aura FROM source_proposals p JOIN users u ON u.user_id = p.user_id WHERE p.status = 'pending' ORDER BY p.created LIMIT 50")->fetchAll(); } catch (Throwable $e) { $props = []; }
echo "<h3 id=\"fuentes\">Fuentes propuestas (" . count($props) . ")</h3>";
echo "<p><small>Medios, substacks y canales propuestos (aura " . h((string)cfg('source_propose_aura', 6)) . " o más) o añadidos por su cuenta desde «Mis medios» (aura " . h((string)cfg('source_add_aura', 5)) . " o más): estos últimos ya funcionan para quien los añadió, pero no salen en el catálogo público hasta que los apruebes. Al proponerlos se prueba el RSS; compruébalo (títulos recientes, idioma, que sea el medio que dice) y apruébalo o recházalo. Al aprobar entra activo y sin destacar; en los dos casos quien lo propuso recibe un mensaje tuyo.</small></p>";
// alta directa (09/10/2026): un moderador da de alta una fuente sin esperar a que alguien la proponga
echo "<details class=\"editbox\" id=\"alta\"" . ($altaF['name'] !== '' || $altaF['home'] !== '' || post('act') === 'fuente_alta' ? ' open' : '') . "><summary><b>Dar de alta una fuente</b> · basta la web: «Rellenar desde la web» busca el RSS y saca nombre, descripción e idioma</summary>";
echo "<form method=\"post\" action=\"/moderacion?t=fuentes#alta\" class=\"fprop-ok\"><input type=\"hidden\" name=\"act\" value=\"fuente_alta\"><table>";   // vuelve aqui mismo, abierto, por si hay otra que dar de alta (13/10/2026)
echo "<tr><td>nombre</td><td><input type=\"text\" name=\"name\" maxlength=\"48\" value=\"" . h($altaF['name']) . "\" placeholder=\"vacío = tomarlo de la web\"></td></tr>";
echo "<tr><td>tipo</td><td><select name=\"kind\">"; foreach (['medio' => 'medio', 'newsletter' => 'substack/newsletter', 'youtube' => 'canal de YouTube', 'agregador' => 'agregador/foro'] as $ak => $al) echo "<option value=\"$ak\"" . ($altaF['kind'] === $ak ? ' selected' : '') . ">$al</option>"; echo "</select></td></tr>";
echo "<tr><td>web</td><td><input type=\"url\" name=\"home\" required value=\"" . h($altaF['home']) . "\" placeholder=\"https://…\"> <small>en un canal de YouTube, la dirección del canal</small></td></tr>";
echo "<tr><td>RSS</td><td><input type=\"url\" name=\"feed\" value=\"" . h($altaF['feed']) . "\" placeholder=\"vacío = buscarlo en la web\"></td></tr>";
echo "<tr><td>descripción</td><td><input type=\"text\" name=\"descr\" maxlength=\"200\" value=\"" . h($altaF['descr']) . "\"></td></tr>";
echo "<tr><td>idioma</td><td><select name=\"lang\"><option value=\"\">— detectar del RSS —</option>"; foreach (DDD_LANGS as $lc => $ln) echo "<option value=\"$lc\"" . ($altaF['lang'] === $lc ? ' selected' : '') . ">" . h($ln) . " ($lc)</option>"; echo "</select></td></tr>";
echo "<tr><td>leer cada</td><td><input type=\"number\" name=\"interval_min\" min=\"1\" max=\"1440\" value=\"" . h($altaF['interval_min']) . "\" placeholder=\"60\"> minutos (vacío: 60; substack 1440; YouTube 180)</td></tr>";
echo "<tr><td></td><td><button class=\"btn\">Dar de alta</button> <button class=\"btn sm\" name=\"rellenar\" value=\"1\" formnovalidate title=\"con solo la web: busca el RSS y saca nombre, descripción e idioma; luego revisas y das de alta\">Rellenar desde la web</button></td></tr></table></form></details>";
// buscar y editar fuentes del catalogo (09/10/2026): ?fq= por nombre, slug, descripcion, web o RSS, sin mayusculas ni tildes, en todos los tipos
$fq = trim(mb_substr((string)($_GET['fq'] ?? ''), 0, 64));
echo "<details class=\"editbox\"" . ($fq !== '' ? ' open' : '') . "><summary><b>Buscar y editar una fuente</b> · nombre, tipo, web, RSS, descripción, idioma, intervalo y encendida/apagada</summary>";
echo "<form method=\"get\" action=\"/moderacion\" class=\"buscar-u\"><input type=\"hidden\" name=\"t\" value=\"fuentes\"><input type=\"search\" name=\"fq\" value=\"" . h($fq) . "\" maxlength=\"64\" placeholder=\"nombre, slug, descripción, web o RSS\"><button class=\"btn sm\">Buscar</button>" . ($fq !== '' ? " <a href=\"/moderacion?t=fuentes\">cerrar</a>" : '') . "</form>";
if ($fq !== '') {
    $llano = fn(string $t): string => strtr(mb_strtolower($t), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'â' => 'a', 'ê' => 'e', 'î' => 'i', 'ô' => 'o', 'û' => 'u', 'ã' => 'a', 'õ' => 'o', 'ç' => 'c', 'ä' => 'a', 'ö' => 'o', 'ß' => 'ss']);
    $fqn = $llano($fq);
    $hall = array_values(array_filter($pdo->query("SELECT s.*, (SELECT COUNT(*) FROM source_items i WHERE i.source_id = s.source_id) n FROM sources s ORDER BY s.kind, s.name")->fetchAll(),
        fn($f) => str_contains($llano(implode(' ', [$f['name'], $f['slug'], (string)$f['descr'], (string)$f['home'], (string)$f['feed_portada']])), $fqn)));
    echo "<p class=\"meta\">" . count($hall) . " coinciden con «" . h($fq) . "»" . (count($hall) > 30 ? ' (se enseñan 30: afina la búsqueda)' : '') . ".</p>";
    foreach (array_slice($hall, 0, 30) as $f) {
        $sid = (int)$f['source_id'];
        echo "<details class=\"editbox\"><summary><b>" . h($f['name']) . "</b> · " . h($f['kind']) . ($f['status'] === 'off' ? ' · <i>apagada</i>' : '') . ' · ' . (($f['lang'] ?? '') !== '' ? h($f['lang']) : '<i>idioma ?</i>') . " · {$f['n']} noticias" . ($f['last_fetch'] ? ' · leída ' . h(hace($f['last_fetch'])) : ' · sin leer') . ($f['last_error'] ? " · <span style=\"color:var(--neg)\">" . h($f['last_error']) . "</span>" : '') . " · <a href=\"/fuente/" . h($f['slug']) . "\">ver</a></summary>";
        echo "<form method=\"post\" action=\"/moderacion?t=fuentes&amp;fq=" . rawurlencode($fq) . "\" class=\"fprop-ok\"><input type=\"hidden\" name=\"act\" value=\"fuente_editar\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\"><table>";
        echo "<tr><td>nombre</td><td><input type=\"text\" name=\"name\" maxlength=\"48\" required value=\"" . h($f['name']) . "\"> <small>/fuente/" . h($f['slug']) . "</small></td></tr>";
        echo "<tr><td>tipo</td><td><select name=\"kind\">"; foreach (['medio' => 'medio', 'newsletter' => 'substack/newsletter', 'youtube' => 'canal de YouTube', 'agregador' => 'agregador/foro'] as $ak => $al) echo "<option value=\"$ak\"" . ($f['kind'] === $ak ? ' selected' : '') . ">$al</option>"; echo "</select></td></tr>";
        echo "<tr><td>web</td><td><input type=\"url\" name=\"home\" required value=\"" . h($f['home']) . "\"></td></tr>";
        echo "<tr><td>RSS</td><td><input type=\"url\" name=\"feed\" value=\"" . h((string)$f['feed_portada']) . "\"></td></tr>";
        echo "<tr><td>descripción</td><td><input type=\"text\" name=\"descr\" maxlength=\"200\" value=\"" . h((string)$f['descr']) . "\"></td></tr>";
        $fl = (string)($f['lang'] ?? '');
        echo "<tr><td>idioma</td><td><select name=\"lang\"><option value=\"\">— detectar del RSS —</option>"; foreach (DDD_LANGS + ($fl !== '' && !isset(DDD_LANGS[$fl]) ? [$fl => $fl] : []) as $lc => $ln) echo "<option value=\"$lc\"" . ($fl === $lc ? ' selected' : '') . ">" . h($ln) . " ($lc)</option>"; echo "</select></td></tr>";
        echo "<tr><td>leer cada</td><td><input type=\"number\" name=\"interval_min\" min=\"1\" max=\"1440\" value=\"" . (int)$f['interval_min'] . "\"> minutos</td></tr>";
        echo "<tr><td>estado</td><td><select name=\"status\"><option value=\"ok\">activa</option><option value=\"off\"" . ($f['status'] === 'off' ? ' selected' : '') . ">apagada</option></select></td></tr>";
        echo "<tr><td></td><td><button class=\"btn\">Guardar</button> <small>slug, tema, skin, destacada y lector local: admin → Fuentes</small></td></tr></table></form></details>";
    }
}
echo "</details>";
// reclasificar envios (12/11/2026): lo que llego a portada o al archivo desde un dominio antes de que su fuente estuviera en el catalogo
try { $desf = mod_portada_desfases($pdo); } catch (Throwable $e) { $desf = []; }
$ndesf = array_sum(array_column($desf, 'n'));
echo "<details class=\"editbox\" id=\"reclasificar\"" . ($desf && post('act') === 'portada_reclasificar' ? ' open' : '') . "><summary><b>Reclasificar envíos</b> · " . ($ndesf ? "$ndesf envíos de " . count($desf) . " dominios están en una portada que ya no les toca" : 'todo está en su portada') . "</summary>";
echo "<p><small>La portada de un envío (Medios, Substacks o Canales) se decide al enviarlo, con el catálogo de ese momento, y el ciclo solo la revisa mientras está en el radar. Si un substack o newsletter se dio de alta después, lo que ya había llegado a portada o al archivo desde su dominio se quedó en Medios. Aquí salen esos envíos, por dominio, con la portada que les tocaría hoy. No cambia votos, δ ni fechas: solo en qué portada y archivo aparecen.</small></p>";
if (!$desf) echo "<p class=\"end\">Nada que reclasificar.</p>";
else {
    $pn = fn(string $k): string => h(t(DDD_PORTADAS[$k] ?? $k));
    echo "<table class=\"modlog\"><tr><th>dominio</th><th>fuente del catálogo</th><th>envíos</th><th>está en</th><th>le toca</th><th></th></tr>";
    foreach (array_slice($desf, 0, 200) as $d) {
        echo "<tr><td><code>" . h($d['source']) . "</code></td><td>" . ($d['fuente'] !== '' ? h($d['fuente']) : '<small class="meta">—</small>') . "</td><td>" . (int)$d['n'] . "</td><td>" . $pn($d['de']) . "</td><td><b>" . $pn($d['a']) . "</b></td>"
           . "<td><form method=\"post\" action=\"/moderacion?t=fuentes#reclasificar\"><input type=\"hidden\" name=\"act\" value=\"portada_reclasificar\"><input type=\"hidden\" name=\"dominio\" value=\"" . h($d['source']) . "\"><button class=\"btn sm\">Reclasificar</button></form></td></tr>";
    }
    echo "</table>";
    if (count($desf) > 200) echo "<p class=\"meta\">Se enseñan 200 dominios de " . count($desf) . ".</p>";
    echo "<form method=\"post\" action=\"/moderacion?t=fuentes#reclasificar\"><input type=\"hidden\" name=\"act\" value=\"portada_reclasificar\"><input type=\"hidden\" name=\"todos\" value=\"1\"><button class=\"btn\">Reclasificar los $ndesf envíos</button></form>";
}
echo "</details>";
if (!$props) echo "<p>No hay propuestas pendientes.</p>";
else $ptopics = $pdo->query("SELECT topic_id, name FROM topics ORDER BY name")->fetchAll();
foreach ($props as $p) {
    $pid = (int)$p['prop_id']; $ok = (int)$p['test_items'] > 0;
    if (isset($fprop_test[$pid])) $p = array_merge($p, $fprop_test[$pid]);   // lo recién probado manda sobre la fila de la BD
    $pslug = '';
    if ($p['source_id']) { $qs = $pdo->prepare("SELECT slug FROM sources WHERE source_id = ?"); $qs->execute([(int)$p['source_id']]); $pslug = (string)$qs->fetchColumn(); }
    echo "<div class=\"repitem fprop\"><div class=\"rephead\"><b>" . h($p['name']) . "</b> · " . ($p['kind'] === 'newsletter' ? 'substack/newsletter' : ($p['kind'] === 'youtube' ? 'canal de YouTube' : 'medio')) . ($pslug !== '' ? " · <a href=\"/fuente/" . h($pslug) . "\">ya activa, fuera del catálogo</a>" : '');
    echo "<span class=\"meta\"> · propuesta por <a href=\"/u/" . rawurlencode($p['login']) . "\">" . h($p['login']) . "</a> (aura " . h(num_es(round((float)$p['aura'], 1))) . ") · " . h(hace($p['created'])) . "</span></div>";
    echo "<p class=\"meta\">web: <a href=\"" . h($p['home']) . "\" rel=\"nofollow noopener\" target=\"_blank\">" . h($p['home']) . "</a><br>RSS: <a href=\"" . h($p['feed']) . "\" rel=\"nofollow noopener\" target=\"_blank\">" . h($p['feed']) . "</a>" . ($p['descr'] ? "<br>" . h($p['descr']) : '') . "</p>";
    if ($p['note']) echo "<blockquote class=\"quote\">" . saltos(h($p['note'])) . "</blockquote>";
    echo "<pre class=\"ftest " . ($ok ? 'ok' : 'err') . "\">" . ($ok ? "RSS leído: {$p['test_items']} noticias · " : '') . h((string)$p['test_info']) . "</pre>";
    // aprobar: datos editables, como en admin > Fuentes
    echo "<form method=\"post\" class=\"fprop-ok\"><input type=\"hidden\" name=\"act\" value=\"fprop_ok\"><input type=\"hidden\" name=\"pid\" value=\"$pid\"><table>";
    echo "<tr><td>nombre</td><td><input type=\"text\" name=\"name\" maxlength=\"48\" required value=\"" . h($p['name']) . "\"></td></tr>";
    $slugv = array_key_exists('slug', $p) ? (string)$p['slug'] : ($pslug !== '' ? $pslug : fprop_slug($pdo, $p['name']));
    echo "<tr><td>slug</td><td><input type=\"text\" name=\"slug\" maxlength=\"24\" required pattern=\"[a-z0-9\\-]{2,24}\" value=\"" . h($slugv) . "\"></td></tr>";
    echo "<tr><td>tipo</td><td><select name=\"kind\"><option value=\"medio\"" . ($p['kind'] === 'medio' ? ' selected' : '') . ">medio</option><option value=\"newsletter\"" . ($p['kind'] === 'newsletter' ? ' selected' : '') . ">substack/newsletter</option><option value=\"youtube\"" . ($p['kind'] === 'youtube' ? ' selected' : '') . ">canal de YouTube</option><option value=\"agregador\"" . ($p['kind'] === 'agregador' ? ' selected' : '') . ">agregador/foro</option></select></td></tr>";
    echo "<tr><td>web</td><td><input type=\"url\" name=\"home\" required value=\"" . h($p['home']) . "\"></td></tr>";
    echo "<tr><td>RSS</td><td><input type=\"url\" name=\"feed\" required value=\"" . h($p['feed']) . "\"> <button class=\"btn sm\" name=\"act\" value=\"fprop_probar\" formnovalidate title=\"probar con esta web y este RSS; se guardan los cambios\">probar</button></td></tr>";
    echo "<tr><td>descripción</td><td><input type=\"text\" name=\"descr\" maxlength=\"200\" value=\"" . h((string)$p['descr']) . "\"></td></tr>";
    echo "<tr><td>idioma</td><td><select name=\"lang\"><option value=\"\">— detectar del RSS —</option>";
    foreach (DDD_LANGS as $lc => $ln) echo "<option value=\"$lc\"" . ($p['lang'] === $lc ? ' selected' : '') . ">" . h($ln) . " ($lc)</option>";
    $topicv = (int)($p['topic_id'] ?? 0);
    echo "</select></td></tr><tr><td>tema al enviar</td><td><select name=\"topic_id\"><option value=\"0\"" . ($topicv === 0 ? ' selected' : '') . ">— el que elija quien envía —</option>";
    foreach ($ptopics as $tp) echo "<option value=\"{$tp['topic_id']}\"" . ($topicv === (int)$tp['topic_id'] ? ' selected' : '') . ">" . h($tp['name']) . "</option>";
    $ivv = (int)($p['interval_min'] ?? 0);
    if ($ivv < 1) $ivv = $p['kind'] === 'newsletter' ? 1440 : ($p['kind'] === 'youtube' ? 180 : 60);
    echo "</select></td></tr><tr><td>leer cada</td><td><input type=\"number\" name=\"interval_min\" min=\"1\" max=\"1440\" value=\"$ivv\"> minutos</td></tr>";
    echo "<tr><td></td><td><button class=\"btn\">Aprobar y añadir al catálogo</button></td></tr></table></form>";
    echo "<form method=\"post\" class=\"repacts\"><input type=\"hidden\" name=\"act\" value=\"fprop_no\"><input type=\"hidden\" name=\"pid\" value=\"$pid\"><input type=\"text\" name=\"reply\" maxlength=\"300\" placeholder=\"motivo (se le envía)\" style=\"flex:1;min-width:180px\"> " . ($pslug !== '' ? "<label><input type=\"checkbox\" name=\"retirar\" value=\"1\"> retirarla también de sus medios</label> " : '') . "<button class=\"btn danger\">" . ($pslug !== '' ? 'No al catálogo' : 'Rechazar') . "</button></form></div>";
}
} elseif ($tab === 'errores') {
/* ---- fuentes que dan error (11/10/2026): las que fallaron en su ultima lectura, con el error, y el historial (source_errors, migra-137).
 *  Vistas (29/10/2026, ?eh=): «fuentes» = las que fallaron en su ultima lectura, con apagar/releer; «antiguas» (30/10/2026) = las que
 *  fallan por la antiguedad del feed (su error menciona sources_max_age_days), que no se arreglan releyendo; «activos», «resueltos» y
 *  «todos» = el historial. Un error del historial esta activo mientras siga siendo el ultimo de una fuente encendida; resuelto cuando
 *  una lectura posterior salio bien (o falla por otra cosa) o la fuente esta apagada. Los resueltos no se borran solos: se borran desde aqui. ---- */
$eh = in_array((string)($_GET['eh'] ?? ''), ['fuentes', 'antiguas', 'apagadas', 'activos', 'resueltos', 'todos'], true) ? (string)$_GET['eh'] : 'fuentes';
// se compara por errhash (md5 del texto) y no por texto: sources y source_errors tienen collation distinta y MySQL no deja compararlas
$resuelto = "(s.status <> 'ok' OR s.last_error IS NULL OR s.last_error = '' OR e.errhash <> MD5(s.last_error))";
// las encendidas con error se leen de una vez y se reparten: feed antiguo (solo por antiguedad) y el resto
try { $errSrc = $pdo->query("SELECT s.*, (SELECT COUNT(*) FROM source_items i WHERE i.source_id = s.source_id) n, (SELECT MAX(pub_date) FROM source_items i WHERE i.source_id = s.source_id) ult
                               FROM sources s WHERE s.status = 'ok' AND s.last_error IS NOT NULL AND s.last_error <> '' ORDER BY s.last_fetch DESC")->fetchAll(); }
catch (Throwable $e) { $errSrc = []; }
$fOld = array_values(array_filter($errSrc, fn($f) => str_contains((string)$f['last_error'], DDD_ERROR_FEED_ANTIGUO)));
$fErr = array_values(array_filter($errSrc, fn($f) => !str_contains((string)$f['last_error'], DDD_ERROR_FEED_ANTIGUO)));
$nFe = count($fErr); $nOld = count($fOld);
$nOff = (int)$pdo->query("SELECT COUNT(*) FROM sources WHERE status = 'off'")->fetchColumn();
try { $cnt = $pdo->query("SELECT SUM(NOT $resuelto) act, SUM($resuelto) res FROM source_errors e JOIN sources s ON s.source_id = e.source_id")->fetch(); $hayHist = true; }
catch (Throwable $e) { $cnt = []; $hayHist = false; $histErr = $e->getMessage(); }
$nAct = (int)($cnt['act'] ?? 0); $nRes = (int)($cnt['res'] ?? 0);
echo "<nav class=\"sub\" style=\"padding-left:0;margin:-8px 0 16px\">";
foreach (['fuentes' => "Con error ($nFe)", 'antiguas' => "Feed antiguo ($nOld)", 'apagadas' => "Apagadas ($nOff)", 'activos' => "Historial activos ($nAct)", 'resueltos' => "Resueltos ($nRes)", 'todos' => 'Todo el historial (' . ($nAct + $nRes) . ')'] as $k => $v)
    echo "<a href=\"/moderacion?t=errores&amp;eh=$k\"" . ($k === $eh ? ' class="on"' : '') . ">$v</a>";
echo "</nav>";
if ($eh === 'fuentes' || $eh === 'antiguas' || $eh === 'apagadas') {
// «Con error»: solo las encendidas (29/10/2026; las apagadas tienen su propia vista, con las que se apagaron por error o a mano)
if ($eh === 'apagadas') {
    $fe = $pdo->query("SELECT s.*, (SELECT COUNT(*) FROM source_items i WHERE i.source_id = s.source_id) n, (SELECT MAX(pub_date) FROM source_items i WHERE i.source_id = s.source_id) ult
                         FROM sources s WHERE s.status = 'off' ORDER BY s.last_fetch DESC")->fetchAll();
    echo "<h3>Fuentes apagadas (" . count($fe) . ")</h3>";
    echo "<p><small>No se leen ni salen en el catálogo. Las que se apagaron por un error conservan su último error, por si el medio arregla el feed. <b>Encender</b> la vuelve a poner en el lector (y borra el error).</small></p>";
    if (!$fe) echo "<p>Ninguna fuente apagada.</p>";
} elseif ($eh === 'antiguas') {
    $fe = $fOld;
    echo "<h3>Fuentes con el feed antiguo (" . count($fe) . ")</h3>";
    echo "<p><small>El feed responde, pero todo lo que trae tiene más de <b>" . (int)cfg('sources_max_age_days', 45) . " días</b> (<code>sources_max_age_days</code>): el medio está congelado, ha cambiado de feed o publica en otro sitio. <b>Releer no lo arregla</b>, porque el problema es lo que trae el feed. Lo normal: <b>cambiar el feed</b> por uno que sí publique (una sección, otro formato…), <b>apagarla</b> si el medio sigue vivo pero su feed no, o <b>borrarla</b> si ha cerrado. Están aquí en vez de en «Con error» para no tapar las averías de verdad. Si además falla por otra cosa, el error completo sale en su ficha.</small></p>";
    if (!$fe) echo "<p>Ninguna fuente con el feed antiguo. 🙂</p>";
} else {
    $fe = $fErr;
    echo "<h3>Fuentes que dan error (" . count($fe) . ")</h3>";
    echo "<p><small>Fuentes encendidas cuya última lectura falló (RSS caído, 403, HTML que ya no se entiende, error de base de datos…). El error desaparece de aquí en cuanto una lectura sale bien. <b>Apagar</b> la deja fuera del catálogo y del lector hasta que alguien la encienda; <b>releer</b> la intenta ahora mismo; <b>resuelto</b> quita el error de aquí y del historial sin releer (si vuelve a fallar, reaparece); <b>borrar</b> elimina la fuente con sus noticias y seguidores (pide confirmación, no se deshace); <b>cambiar el feed</b> permite pegar otra dirección (p. ej. el feed de una sección cuando el general está congelado) y releer al momento; <b>pegar el feed a mano</b> procesa el XML que pegues o subas como si lo hubiera descargado el lector (para comprobar si el problema es el feed o la descarga desde el servidor). Si el error es 403 o certificado, suele arreglarse con «lector local» (ficha de la fuente en admin → Fuentes)." . ($nOld ? " Las que solo fallan porque su feed es antiguo están en <a href=\"/moderacion?t=errores&amp;eh=antiguas\">Feed antiguo</a> ($nOld)." : '') . "</small></p>";
    if (!$fe) echo "<p>Ninguna fuente con error. 🙂</p>";
}
foreach ($fe as $f) {
    $sid = (int)$f['source_id']; $off = $f['status'] === 'off';
    echo "<div class=\"repitem\"><div class=\"rephead\"><b>" . h($f['name']) . "</b> · " . h($f['kind']) . ($off ? ' · <i>apagada</i>' : '') . (!empty($f['relay']) ? ' · lector local' : '') . " · <a href=\"/fuente/" . h($f['slug']) . "\">ver</a> · <a href=\"" . h($f['home']) . "\" rel=\"noopener nofollow\" target=\"_blank\">web</a>"
       . "<span class=\"meta\"> · {$f['n']} noticias" . ($f['ult'] ? ', la última ' . h(hace($f['ult'])) : ', ninguna') . " · intentado " . ($f['last_fetch'] ? h(hace($f['last_fetch'])) : 'nunca') . "</span></div>";
    if ((string)$f['last_error'] !== '') echo "<pre class=\"ftest err\">" . h((string)$f['last_error']) . "</pre>";
    echo "<div class=\"repacts\">";
    if (!$off) echo "<form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"fuente_apagar\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\"><button class=\"btn danger\" title=\"deja de leerse y de salir en el catálogo\">Apagar</button></form>";
    else echo "<form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"fuente_encender\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\"><button class=\"btn\">Encender</button></form>";
    if (!$off) echo "<form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"fuente_releer\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\"><button class=\"btn\" title=\"intentar leerla ahora\">Releer</button></form>";
    if (!$off) echo "<form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"fuente_resuelto\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\"><button class=\"btn\" title=\"quitar el error de aquí y del historial sin releer; si vuelve a fallar, reaparece\">Resuelto</button></form>";
    echo "<a class=\"btn\" href=\"/moderacion?t=fuentes&amp;fq=" . rawurlencode($f['slug']) . "\">editar</a>";
    echo "<form method=\"post\" onsubmit=\"return confirm('¿Borrar «" . h(addslashes($f['name'])) . "» con todas sus noticias? No se puede deshacer.')\"><input type=\"hidden\" name=\"act\" value=\"fuente_borrar\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\"><button class=\"btn danger\" title=\"borrar la fuente, sus noticias y sus seguidores\">Borrar</button></form>";
    if (!$off) echo "<details style=\"flex-basis:100%\"><summary style=\"cursor:pointer;font-size:14px;color:var(--muted)\">cambiar el feed</summary><form method=\"post\" class=\"repacts\" style=\"display:flex;margin-top:6px\"><input type=\"hidden\" name=\"act\" value=\"fuente_feed\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\">"
       . "<input type=\"url\" name=\"feed_portada\" value=\"" . h((string)$f['feed_portada']) . "\" placeholder=\"RSS de portada\" style=\"flex:1;min-width:220px\" required> <input type=\"url\" name=\"feed_nuevas\" value=\"" . h((string)$f['feed_nuevas']) . "\" placeholder=\"RSS de nuevas (opcional)\" style=\"flex:1;min-width:220px\"> <button class=\"btn\" title=\"guardar y releer ahora\">Guardar y releer</button></form></details>";
    if (!$off) echo "<details style=\"flex-basis:100%\"><summary style=\"cursor:pointer;font-size:14px;color:var(--muted)\">pegar el feed a mano</summary><form method=\"post\" enctype=\"multipart/form-data\" class=\"repacts\" style=\"display:flex;margin-top:6px\"><input type=\"hidden\" name=\"act\" value=\"fuente_pegar\"><input type=\"hidden\" name=\"source_id\" value=\"$sid\">"
       . "<textarea name=\"xml\" rows=\"5\" placeholder=\"Pega aquí el XML del feed (RSS o Atom) tal como lo ves en tu navegador\" style=\"flex-basis:100%;font-family:monospace;font-size:12px\"></textarea>"
       . "<label>o sube el archivo <input type=\"file\" name=\"xmlfile\" accept=\".xml,.rss,.atom,text/xml,application/xml,application/rss+xml,application/atom+xml\"></label> "
       . "<label>como <select name=\"phase\"><option value=\"portada\">portada</option><option value=\"nuevas\">nuevas</option></select></label> "
       . "<button class=\"btn\" title=\"procesarlo como si lo hubiera descargado el lector\">Procesar</button></form></details>";
    echo "</div></div>";
}
} elseif (!$hayHist) echo "<p class=\"error\">No se puede leer el historial (source_errors, migra-137): " . h($histErr) . "</p>";
else {
    $hist = $pdo->query("SELECT e.*, s.name, s.slug, s.status, $resuelto res FROM source_errors e JOIN sources s ON s.source_id = e.source_id"
                      . ($eh === 'activos' ? " WHERE NOT $resuelto" : ($eh === 'resueltos' ? " WHERE $resuelto" : '')) . " ORDER BY e.last_seen DESC LIMIT 300")->fetchAll();
    echo "<h3>" . ['activos' => "Errores activos ($nAct)", 'resueltos' => "Errores resueltos ($nRes)", 'todos' => 'Todo el historial (' . ($nAct + $nRes) . ')'][$eh] . "</h3>";
    echo "<p><small>Cada error distinto de cada fuente, con cuántas veces se ha repetido y cuándo fue la primera y la última. Sirve para ver si una fuente falla a ratos o lleva días caída. Un error queda <b>resuelto</b> cuando una lectura posterior sale bien (o falla por otra cosa) o la fuente se apaga; los resueltos no se borran solos, se borran desde aquí.</small></p>";
    if ($eh !== 'activos' && $nRes) echo "<form method=\"post\" class=\"repacts\" onsubmit=\"return confirm('¿Borrar del historial los $nRes errores resueltos?')\"><input type=\"hidden\" name=\"act\" value=\"errores_borrar_resueltos\"><button class=\"btn danger\">Borrar los $nRes resueltos</button></form>";
    if (!$hist) echo "<p>" . ($eh === 'activos' ? 'Ningún error activo.' : ($eh === 'resueltos' ? 'Ningún error resuelto pendiente de borrar.' : 'Sin errores registrados todavía.')) . "</p>";
    else {
        echo "<table class=\"modlog\"><tr><th>fuente</th><th>error</th><th>veces</th><th>primera</th><th>última</th>" . ($eh !== 'activos' ? '<th></th>' : '') . "</tr>";
        foreach ($hist as $e) {
            echo "<tr><td><a href=\"/fuente/" . h($e['slug']) . "\">" . h($e['name']) . "</a>" . ($e['status'] === 'off' ? ' <i>(apagada)</i>' : '') . ($eh === 'todos' && $e['res'] ? ' <i>(resuelto)</i>' : '') . "</td><td><small>" . h($e['error']) . "</small></td><td class=\"num\">{$e['times']}</td><td style=\"white-space:nowrap\">" . h(hace($e['first_seen'])) . "</td><td style=\"white-space:nowrap\">" . h(hace($e['last_seen'])) . "</td>";
            if ($eh !== 'activos') echo "<td>" . ($e['res'] ? "<form method=\"post\"><input type=\"hidden\" name=\"act\" value=\"error_borrar\"><input type=\"hidden\" name=\"err_id\" value=\"{$e['err_id']}\"><button class=\"btn\" title=\"quitar del historial\">borrar</button></form>" : '') . "</td>";
            echo "</tr>";
        }
        echo "</table>";
    }
}
} elseif ($tab === 'votos') {
/* ---- voto coordinado ---- */
try { $vc = votos_coordinados($pdo); } catch (Throwable $e) { $vc = ['pares' => [], 'conexion' => []]; }   // sin la migracion 080
echo "<h3 id=\"votos\">Cuentas que votan juntas (" . count($vc['pares']) . " parejas · " . count($vc['conexion']) . " envíos con varias cuentas desde una conexión)</h3>";
echo "<p><small>Última semana. Parejas de cuentas que coinciden en cuatro o más envíos, en el mismo sentido y con menos de 10 minutos de diferencia; y envíos votados por más de una cuenta desde la misma conexión (en el δ esos votos ya cuentan como uno). El δ no resta nada por esto: solo se enseña. Dos amigos que leen lo mismo también salen aquí; mirad antes de actuar.</small></p>";
if (!$vc['pares']) echo "<p>Ninguna pareja llamativa.</p>";
else {
    echo "<table><tr><th>cuentas</th><th>coincidencias</th><th>sentido</th><th>votos de cada una (7 d)</th><th>última</th></tr>";
    foreach ($vc['pares'] as $r) echo "<tr><td><a href=\"/u/" . rawurlencode($r['la']) . "\">" . h($r['la']) . "</a> · <a href=\"/u/" . rawurlencode($r['lb']) . "\">" . h($r['lb']) . "</a></td><td class=\"num\"><b>{$r['n']}</b></td><td>{$r['pos']} ↑ · " . ($r['n'] - $r['pos']) . " ↓</td><td>{$r['na']} · {$r['nb']}</td><td>" . h(hace($r['hasta'])) . "</td></tr>";
    echo "</table>";
}
if ($vc['conexion']) {
    echo "<table><tr><th>envío</th><th>cuentas desde la misma conexión</th><th>último voto</th></tr>";
    foreach ($vc['conexion'] as $r) echo "<tr><td><a href=\"/hilo/{$r['story_id']}\">" . h(mb_strimwidth(titulo_plano($r['title']), 0, 60, '…')) . "</a></td><td><b>{$r['cuentas']}</b>: " . h($r['logins']) . "</td><td>" . h(hace($r['ultimo'])) . "</td></tr>";
    echo "</table>";
}

} elseif ($tab === 'etiquetas') {
require_once __DIR__ . '/../lib/etiquetas.php';
$eq = trim((string)($_GET['eq'] ?? ''));
echo "<h3 id=\"etiquetas\">Etiquetas de los favoritos</h3>";
echo "<p class=\"meta\">Las escriben los lectores al guardar un envío y son comunes a todos: la primera persona que escribe una la deja tal cual. Corregid aquí mayúsculas y erratas; si el nombre corregido coincide con otra etiqueta (sin mirar mayúsculas ni tildes), las dos se funden. Qué envíos ha etiquetado cada lector no se ve: es privado, como sus favoritos.</p>";
if (!etq_on($pdo)) echo "<p class=\"notice\">Falta la migración 224 (tabla <code>fav_tags</code>).</p>";
else {
    $ets = etq_mod_lista($pdo, $eq);
    echo "<form method=\"get\" action=\"/moderacion\" class=\"buscar-u\"><input type=\"hidden\" name=\"t\" value=\"etiquetas\"><input type=\"search\" name=\"eq\" value=\"" . h($eq) . "\" maxlength=\"32\" placeholder=\"buscar una etiqueta\"><button class=\"btn\">Buscar</button></form>";
    if (!$ets) echo "<p class=\"end\">" . ($eq !== '' ? 'Ninguna etiqueta con ese texto.' : 'Todavía no hay etiquetas.') . "</p>";
    else {
        $accion = "/moderacion?t=etiquetas" . ($eq !== '' ? "&amp;eq=" . rawurlencode($eq) : '');
        echo "<table><tr><th>etiqueta</th><th></th><th>favoritos</th><th>lectores</th><th>la escribió</th><th>borrar</th></tr>";
        foreach ($ets as $et) {
            $tid = (int)$et['tag_id'];
            echo "<tr><td><form method=\"post\" action=\"$accion\" id=\"et$tid\"><input type=\"hidden\" name=\"act\" value=\"etiqueta_editar\"><input type=\"hidden\" name=\"tag_id\" value=\"$tid\">";
            echo "<input type=\"text\" name=\"name\" value=\"" . h($et['name']) . "\" maxlength=\"" . ETQ_MAX_LARGO . "\" required style=\"width:200px\"></form></td>";
            echo "<td><button class=\"btn\" form=\"et$tid\">Guardar</button></td><td class=\"num\">" . (int)$et['usos'] . "</td><td class=\"num\">" . (int)$et['lectores'] . "</td>";
            echo "<td>" . ($et['login'] !== null ? "<a href=\"/u/" . rawurlencode($et['login']) . "\">" . h($et['login']) . "</a>" : '—') . " <small>" . h(substr((string)$et['created'], 0, 10)) . "</small></td>";
            echo "<td><form method=\"post\" action=\"$accion\" style=\"display:flex;gap:6px;align-items:center\"><input type=\"hidden\" name=\"act\" value=\"etiqueta_borrar\"><input type=\"hidden\" name=\"tag_id\" value=\"$tid\"><label><input type=\"checkbox\" name=\"seguro\" value=\"1\"> seguro</label><button class=\"btn danger\">Borrar</button></form></td></tr>";
        }
        echo "</table>";
        if (count($ets) >= 300) echo "<p class=\"meta\">Se muestran las 300 más recientes: usa el buscador para llegar a las demás.</p>";
    }
}

} elseif ($tab === 'temas') {
$topics = $pdo->query("SELECT t.*, (SELECT COUNT(*) FROM stories s WHERE s.topic_id = t.topic_id) n FROM topics t ORDER BY t.name")->fetchAll();
echo "<h3 id=\"temas\">Temas (" . count($topics) . ")</h3>";
echo "<table><tr><th>tema</th><th>envíos</th><th>color</th><th></th><th>borrar (moviendo sus envíos a…)</th></tr>";
foreach ($topics as $t) {
    echo "<tr><td><form method=\"post\" id=\"te{$t['topic_id']}\" style=\"display:flex;gap:6px;align-items:center\"><input type=\"hidden\" name=\"act\" value=\"tema_editar\"><input type=\"hidden\" name=\"topic_id\" value=\"{$t['topic_id']}\">";
    echo "<input type=\"text\" name=\"name\" value=\"" . h($t['name']) . "\" maxlength=\"32\" required style=\"width:150px\"></form></td>";
    echo "<td class=\"num\"><a href=\"/tema/{$t['topic_id']}\">{$t['n']}</a></td>";
    echo "<td><input type=\"color\" name=\"color\" form=\"te{$t['topic_id']}\" value=\"" . h($t['color']) . "\"></td><td><button class=\"btn\" form=\"te{$t['topic_id']}\">Guardar</button></td>";
    if (count($topics) > 1) {
        echo "<td><form method=\"post\" style=\"display:flex;gap:6px;align-items:center;flex-wrap:wrap\"><input type=\"hidden\" name=\"act\" value=\"tema_borrar\"><input type=\"hidden\" name=\"topic_id\" value=\"{$t['topic_id']}\"><select name=\"to\">";
        foreach ($topics as $o) if ((int)$o['topic_id'] !== (int)$t['topic_id']) echo "<option value=\"{$o['topic_id']}\">" . h($o['name']) . "</option>";
        echo "</select><label><input type=\"checkbox\" name=\"seguro\" value=\"1\"> seguro</label><button class=\"btn danger\">Borrar</button></form></td>";
    } else echo "<td></td>";
    echo "</tr>";
}
echo "</table>";
echo "<form method=\"post\" style=\"display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:8px\"><input type=\"hidden\" name=\"act\" value=\"tema\">";
echo "<input type=\"text\" name=\"name\" placeholder=\"nuevo tema\" maxlength=\"32\" required style=\"flex:1;min-width:140px\"> <button class=\"btn\">Añadir tema</button></form>";
echo "<p><small>Renombrar cambia el nombre en todos sus envíos. Borrar un tema mueve sus envíos (y los medios que lo proponían, y quien lo tenía como página de entrada) al tema elegido; no se pierde nada. El tema de cada envío se cambia desde su hilo (desplegable bajo los votos). El bonus del δ lo ajusta el admin.</small></p>";
} elseif ($tab === 'dominios') {
$bd = $pdo->query("SELECT b.*, u.login FROM banned_domains b LEFT JOIN users u ON u.user_id = b.added_by ORDER BY b.domain")->fetchAll();
$nauto = count(array_filter($bd, fn($b) => str_starts_with((string)$b['reason'], 'auto:')));
echo "<h3 id=\"dominios\">Dominios de correo no válidos — lista negra (" . count($bd) . ($nauto ? ", $nauto automáticos" : "") . ")</h3>";
echo "<p><small>No se aceptan registros con correos de estos dominios ni de sus subdominios (desechables, de spam…). Al registrarse, si el dominio no está en la lista blanca, se comprueba que su web responde (" . ((string)cfg('email_web_check', '1') === '1' ? 'activado' : '<b>desactivado</b>') . ": <code>email_web_check</code>); si no responde, entra aquí solo con el motivo «auto: …» y la persona ve el aviso de email temporal. Si alguien escribe diciendo que es un error, pasa su dominio a la lista blanca y que se registre de nuevo. Además se rechazan los dominios sin registros MX.</small></p>";
echo "<form method=\"post\" style=\"display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:8px\"><input type=\"hidden\" name=\"act\" value=\"dominio\">";
echo "<input type=\"text\" name=\"domain\" placeholder=\"dominio.com\" required style=\"flex:1;min-width:140px\"> <input type=\"text\" name=\"reason\" placeholder=\"motivo (opcional)\" style=\"flex:1;min-width:140px\"> <button class=\"btn\">Vetar dominio</button></form>";
if ($bd) {
    echo "<details><summary>Ver lista</summary><table>";
    foreach ($bd as $b) {
        echo "<tr><td><code>" . h($b['domain']) . "</code></td><td>" . h((string)$b['reason']) . "</td><td><small>" . h($b['login'] ?: 'sistema') . " · " . h(hace($b['created'])) . "</small></td>";
        echo "<td style=\"white-space:nowrap\"><form method=\"post\" style=\"display:inline\"><input type=\"hidden\" name=\"act\" value=\"dominio_quitar\"><input type=\"hidden\" name=\"domain\" value=\"" . h($b['domain']) . "\"><button class=\"btn\">quitar</button></form> ";
        echo "<form method=\"post\" style=\"display:inline\"><input type=\"hidden\" name=\"act\" value=\"dominio_a_blanca\"><input type=\"hidden\" name=\"domain\" value=\"" . h($b['domain']) . "\"><button class=\"btn\" title=\"quitar de aquí y admitirlo siempre\">a la lista blanca</button></form></td></tr>";
    }
    echo "</table></details>";
}
try { $wd = $pdo->query("SELECT w.*, u.login FROM allowed_domains w LEFT JOIN users u ON u.user_id = w.added_by ORDER BY w.domain")->fetchAll(); } catch (Throwable $e) { $wd = []; }
echo "<form method=\"post\" action=\"/moderacion?t=dominios#probado\" style=\"display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:8px 0\"><input type=\"hidden\" name=\"act\" value=\"dominio_probar\"><input type=\"text\" name=\"domain\" placeholder=\"probar un dominio: iol.ie\" required style=\"flex:1;min-width:140px\"> <button class=\"btn\" title=\"ver qué contesta su web desde el servidor, sin tocar las listas\">Probar</button></form>";
if (!empty($probado)) echo "<pre id=\"probado\">" . h($probado) . "</pre>";
echo "<h3 id=\"dominios-ok\">Dominios de correo admitidos — lista blanca (" . count($wd) . ")</h3>";
echo "<p><small>Proveedores reconocidos (Gmail, Outlook, Yahoo, iCloud, Proton…) y dominios revisados a mano: se admiten, con sus subdominios, sin comprobar su web. La lista negra manda sobre esta.</small></p>";
echo "<form method=\"post\" style=\"display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:8px\"><input type=\"hidden\" name=\"act\" value=\"blanca\">";
echo "<input type=\"text\" name=\"domain\" placeholder=\"dominio.com o correo entero\" required style=\"flex:1;min-width:140px\"> <input type=\"text\" name=\"reason\" placeholder=\"motivo (opcional)\" maxlength=\"120\" style=\"flex:1;min-width:140px\"> <button class=\"btn\">Admitir dominio</button></form>";
if ($wd) {
    echo "<details><summary>Ver lista</summary><table>";
    foreach ($wd as $w) {
        echo "<tr><td><code>" . h($w['domain']) . "</code></td><td>" . h((string)$w['reason']) . "</td><td><small>" . h($w['login'] ?: 'sistema') . " · " . h(hace($w['created'])) . "</small></td>";
        echo "<td><form method=\"post\" style=\"display:inline\"><input type=\"hidden\" name=\"act\" value=\"blanca_quitar\"><input type=\"hidden\" name=\"domain\" value=\"" . h($w['domain']) . "\"><button class=\"btn\">quitar</button></form></td></tr>";
    }
    echo "</table></details>";
}
} elseif ($tab === 'medios') {
try { $bs = $pdo->query("SELECT b.*, u.login FROM banned_sources b LEFT JOIN users u ON u.user_id = b.added_by ORDER BY b.domain")->fetchAll(); } catch (Throwable $e) { $bs = []; }
echo "<h3 id=\"medios\">Medios bloqueados (" . count($bs) . ")</h3>";
echo "<p><small>No se admiten enlaces a estos medios (por ejemplo, los sancionados por la UE como RT o Sputnik). Se bloquea el dominio y todos sus subdominios; vale pegar el enlace entero. Se comprueba al enviar y al editar un envío.</small></p>";
echo "<form method=\"post\" style=\"display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:8px\"><input type=\"hidden\" name=\"act\" value=\"medio\">";
echo "<input type=\"text\" name=\"domain\" placeholder=\"https://medio.com/… o medio.com\" required style=\"flex:2;min-width:200px\"> <input type=\"text\" name=\"reason\" placeholder=\"motivo (opcional)\" maxlength=\"120\" style=\"flex:1;min-width:140px\"> <button class=\"btn\">Bloquear medio</button></form>";
if ($bs) {
    echo "<details><summary>Ver lista</summary><table>";
    foreach ($bs as $b) {
        echo "<tr><td><code>" . h($b['domain']) . "</code></td><td>" . h((string)$b['reason']) . "</td><td><small>" . h($b['login'] ?: 'sistema') . " · " . h(hace($b['created'])) . "</small></td>";
        echo "<td><form method=\"post\" style=\"display:inline\"><input type=\"hidden\" name=\"act\" value=\"medio_quitar\"><input type=\"hidden\" name=\"domain\" value=\"" . h($b['domain']) . "\"><button class=\"btn\">quitar</button></form></td></tr>";
    }
    echo "</table></details>";
}
} elseif ($tab === 'registro') {
/* ---- registro de moderación (migra-176; mejora visual 14/12/2026): fichas legibles, filtros de quién, tipo y fecha,
 *      y ventanas emergentes para ver el detalle, los cambios de una edición o el elemento de una decisión de la IA. ---- */
$ru = trim(mb_substr((string)($_GET['u'] ?? ''), 0, 32));
$rtipo = (string)($_GET['tipo'] ?? '');
$rantes = trim((string)($_GET['antes'] ?? ''));
if ($rantes !== '') { $dt = DateTime::createFromFormat('Y-m-d', $rantes); if (!$dt || $dt->format('Y-m-d') !== $rantes) $rantes = ''; }
$rp = max(1, (int)($_GET['p'] ?? 1)); $rper = 60;
$ritipos = [
    'a:item_ia' => "l.action = 'moderacion:ia'",
    'a:editar-envio' => "(l.action = 'editar-envio' OR l.action LIKE 'editar-envio:%')",
    'a:fuente_releer' => "l.action = 'moderacion:fuente_releer'",
    'a:ips:consulta' => "l.action = 'ips:consulta'",
    'i:story' => "l.item_type = 'story'",
    'i:comment' => "l.item_type = 'comment'",
    'i:chat' => "l.item_type = 'chat'",
];
if (!isset($ritipos[$rtipo])) $rtipo = '';
echo "<h3 id=\"registro\">" . h(t('Registro de moderación')) . "</h3>";
echo "<details class=\"help\"><summary>" . h(t('¿Qué es este registro y cómo funciona Deshacer?')) . "</summary><p><small>Qué se ha hecho, cuándo y quién: /moderacion, /admin, la ficha de usuario, el chat, los destacados y las ediciones de envíos, comentarios, mensajes y comunidades ajenos hechas por un moderador. Se apunta la acción, los campos enviados (sin contraseñas) y el resultado que se vio en pantalla. Cuando varios moderadores han hablado de un elemento antes de decidir, la <b>conversación</b> se lee aquí y ya no se puede editar. <b>Deshacer</b> devuelve el dato a como estaba justo antes (texto, estado y reportes); si algo ha cambiado después, no se toca nada y se dice por qué. Lo que hizo un administrador solo lo deshace un administrador. Las acciones sin vuelta atrás (borrar o releer una fuente, borrar un tema, avisar a quien propuso una fuente) salen sin botón.</small></p></details>";
try {
    $sug = [];
    try {
        $sug = $pdo->query("SELECT DISTINCT login FROM (
            SELECT u.login FROM users u WHERE u.level IN ('mod','admin')
            UNION
            SELECT u.login FROM mod_log l JOIN users u ON u.user_id = l.user_id WHERE l.created >= NOW() - INTERVAL 90 DAY
        ) x ORDER BY login LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { $sug = []; }
    $hay_filtro = ($ru !== '' || $rtipo !== '' || $rantes !== '');
    echo "<form method=\"get\" action=\"/moderacion\" class=\"filtros-reg\"><input type=\"hidden\" name=\"t\" value=\"registro\">";
    echo "<input type=\"search\" name=\"u\" id=\"quienFiltro\" list=\"quienList\" value=\"" . h($ru) . "\" maxlength=\"32\" placeholder=\"" . h(t('quién (nick)')) . "\" aria-label=\"" . h(t('Quién')) . "\" autocomplete=\"off\"><datalist id=\"quienList\">";
    foreach ($sug as $sl) echo "<option value=\"" . h((string)$sl) . "\"></option>";
    echo "</datalist>";
    echo "<select name=\"tipo\" id=\"tipoFiltro\" aria-label=\"" . h(t('Tipo')) . "\"><option value=\"\">" . h(t('— todos los tipos —')) . "</option><optgroup label=\"" . h(t('Por acción')) . "\">";
    foreach (['a:item_ia' => t('Decisión de la IA (item_ia)'), 'a:editar-envio' => t('Editar envío'), 'a:fuente_releer' => t('Releer fuente'), 'a:ips:consulta' => t('Consulta de IPs')] as $tv => $tl)
        echo "<option value=\"" . h($tv) . "\"" . ($rtipo === $tv ? ' selected' : '') . ">" . h($tl) . "</option>";
    echo "</optgroup><optgroup label=\"" . h(t('Por elemento')) . "\">";
    foreach (['i:story' => t('Envíos'), 'i:comment' => t('Comentarios'), 'i:chat' => t('Mensajes del chat')] as $tv => $tl)
        echo "<option value=\"" . h($tv) . "\"" . ($rtipo === $tv ? ' selected' : '') . ">" . h($tl) . "</option>";
    echo "</optgroup></select>";
    echo "<label class=\"filtro-fecha\"><span>" . h(t('anteriores a')) . "</span><input type=\"date\" name=\"antes\" id=\"fechaFiltro\" value=\"" . h($rantes) . "\" aria-label=\"" . h(t('anteriores a')) . "\"></label>";
    if ($hay_filtro) echo " <a href=\"/moderacion?t=registro\">" . h(t('todo')) . "</a>";
    echo "</form>";
    $w = []; $args = [];
    if ($ru !== '') { $w[] = "LOCATE(?, u.login) > 0"; $args[] = $ru; }
    if ($rtipo !== '') $w[] = $ritipos[$rtipo];
    if ($rantes !== '') { $w[] = "l.created < ?"; $args[] = $rantes . ' 00:00:00'; }
    $ws = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $cn = $pdo->prepare("SELECT COUNT(*) FROM mod_log l JOIN users u ON u.user_id = l.user_id$ws"); $cn->execute($args); $rtotal = (int)$cn->fetchColumn();
    $st = $pdo->prepare("SELECT l.*, u.login, d.login AS undone_login FROM mod_log l JOIN users u ON u.user_id = l.user_id LEFT JOIN users d ON d.user_id = l.undone_by$ws ORDER BY l.log_id DESC LIMIT $rper OFFSET " . (($rp - 1) * $rper)); $st->execute($args); $rl = $st->fetchAll();
    echo "<p class=\"count\">" . h($rtotal . ' ' . ($rtotal === 1 ? 'acción' : 'acciones') . ($hay_filtro ? ' que coinciden' : '') . '.') . "</p>";
    if (!$rl) echo "<p class=\"end\">" . h(t('Nada registrado todavía.')) . "</p>";
    else {
        echo '<div class="modlist">';
        $yo = user();
        $rtalk = mod_talk_map($pdo, array_map(fn($r) => [(string)($r['item_type'] ?? ''), (int)($r['ref_id'] ?? 0)], $rl));   // charla previa de cada elemento (migra-191)
        $dlgs = '';
        foreach ($rl as $r) {
            $puede = mod_revert_puede($pdo, $r, $yo);
            $lid = (int)$r['log_id'];
            $action = (string)$r['action'];
            $accion_html = modlog_accion_html($action);
            $ref = (int)($r['ref_id'] ?? 0);
            $is_ia = ($action === 'moderacion:ia');
            $is_ips = ($action === 'ips:consulta');
            $is_edit = ($action === 'editar-envio' || str_starts_with($action, 'editar-envio:'));
            $detail = trim((string)($r['detail'] ?? ''));
            $result_h = modlog_resultado_humano($r);
            $detail_show = $detail; $result_show = ''; $ver_dialog = ''; $ver_en_result = false; $story_id = 0; $edit = ['story_id' => 0, 'fields' => []];
            if ($is_ia) {
                $detail_show = $ref > 0 ? modlog_tipo_item($r['item_type'] ?? null) . ' #' . $ref : $detail;
                $result_show = $result_h;
                if ($ref > 0) { $it = modlog_item_info($pdo, (string)($r['item_type'] ?? ''), $ref); $dlgs .= modlog_dlg_item($pdo, $r, $it, $puede, $accion_html); $ver_dialog = 'mlog' . $lid; }
            } elseif ($is_ips) {
                $detail_show = modlog_ips_detalle($detail);
                $result_show = $result_h;
            } elseif ($is_edit) {
                $edit = modlog_edit_cambios($pdo, $r);
                $story_id = (int)$edit['story_id'];
                if ($story_id <= 0 && preg_match('/\bid=(\d+)/', $detail, $mm)) $story_id = (int)$mm[1];
                $detail_show = $edit['fields'] ? 'id=' . $story_id . ' · ' . implode(', ', array_map(fn($f) => (string)$f['label'], $edit['fields'])) : modlog_resumen($detail, 120);
                $result_show = $result_h;
                $dlgs .= modlog_dlg_edit($pdo, $r, $edit, $accion_html, $puede, $story_id);
                $ver_dialog = 'mlog' . $lid;
            } else {
                $raw_res = (string)($r['result'] ?? '');
                $detail_largo = mb_strlen($detail) > 140 || str_contains($detail, "\n");
                $res_largo = mb_strlen($raw_res) > 140 || str_contains($raw_res, "\n");
                if ($detail_largo) $detail_show = modlog_resumen($detail, 140);
                $result_show = modlog_resumen($raw_res, 140);
                if ($detail_largo || $res_largo) { $dlgs .= modlog_dlg_text($r, $accion_html); $ver_dialog = 'mlog' . $lid; $ver_en_result = ($result_show !== ''); }
            }
            echo '<article class="modcard"><div class="modtop"><div class="modmeta"><time>' . h(date('d/m/Y H:i', strtotime((string)$r['created']))) . '</time><span class="sep">·</span><span>' . h(hace((string)$r['created'])) . '</span><span class="sep">·</span><a class="who" href="/u/' . rawurlencode((string)$r['login']) . '">' . h((string)$r['login']) . '</a></div><div class="modact">';
            if (!empty($r['undone'])) echo '<span class="undone">deshecho' . ($r['undone_login'] ? ' por <a href="/u/' . rawurlencode((string)$r['undone_login']) . '">' . h((string)$r['undone_login']) . '</a>' : '') . ' ' . h(hace((string)$r['undone'])) . '</span>';
            elseif ($puede) echo '<form method="post" style="display:inline"><input type="hidden" name="act" value="registro_deshacer"><input type="hidden" name="t" value="registro"><input type="hidden" name="log_id" value="' . $lid . '"><button class="btn sm" title="' . h(t('devolver el dato a como estaba antes de esta acción')) . '">' . h(t('Deshacer')) . '</button></form>';
            elseif (!empty($r['undo_ops'])) echo '<span class="undone" title="' . h(t('la hizo un administrador: solo un administrador puede deshacerla')) . '">—</span>';
            else echo '<span class="undone" title="' . h(t('no hay vuelta atrás')) . '">—</span>';
            echo '</div></div><div class="actline">' . $accion_html;
            if ($detail_show !== '') echo ' <span class="detailshort">' . h($detail_show) . '</span>';
            $kk = (string)($r['item_type'] ?? '') . ':' . $ref;
            if (!empty($rtalk[$kk]) && $ref > 0) echo ' <a class="talk" href="/moderacion?t=charla&amp;type=' . h((string)$r['item_type']) . '&amp;ref=' . $ref . '" target="_blank" rel="noopener" title="' . h(t('Conversación de los moderadores sobre este elemento')) . '">' . icon('chat') . ' ' . count($rtalk[$kk]) . '</a>';
            $ver_action = ($ver_dialog !== '' && !$ver_en_result && (!$is_ia || $result_show === ''));
            if ($ver_action) echo ' <button class="ver modlog-ver" type="button" data-dialog="' . $ver_dialog . '">' . h($is_ia ? t('Ver elemento') : t('Ver')) . '</button>';
            echo '</div>';
            if ($result_show !== '') {
                echo '<div class="resultline"><span class="reslabel">' . h(t('Resultado')) . '</span><span class="resume ok">' . h($result_show) . '</span>';
                if ($is_ia && $ver_dialog !== '') echo '<button class="ver modlog-ver" type="button" data-dialog="' . $ver_dialog . '">' . h(t('Ver elemento')) . '</button>';
                elseif (!$is_ia && !$is_edit && $ver_en_result) echo '<button class="ver modlog-ver" type="button" data-dialog="' . $ver_dialog . '">' . h(t('Ver')) . '</button>';
                echo '</div>';
            }
            echo '</article>';
        }
        echo '</div>' . $dlgs;
        if ($rtotal > $rper) {
            $base = '/moderacion?t=registro' . ($ru !== '' ? '&amp;u=' . rawurlencode($ru) : '') . ($rtipo !== '' ? '&amp;tipo=' . rawurlencode($rtipo) : '') . ($rantes !== '' ? '&amp;antes=' . rawurlencode($rantes) : '');
            echo "<p>" . ($rp > 1 ? "<a class=\"btn\" href=\"$base&amp;p=" . ($rp - 1) . "\">← más recientes</a> " : '') . ($rp * $rper < $rtotal ? "<a class=\"btn\" href=\"$base&amp;p=" . ($rp + 1) . "\">anteriores →</a>" : '') . "</p>";
        }
    }
} catch (Throwable $e) { echo "<p class=\"error\">Falta la tabla mod_log (migra-134): " . h($e->getMessage()) . "</p>"; }
echo '<script src="/app/registro.js?v=' . DDD_CSS_VER . '" defer></script>';   // fichero externo: la CSP (script-src 'self') bloquea los scripts en línea
}
echo "</div>";
page_footer();
