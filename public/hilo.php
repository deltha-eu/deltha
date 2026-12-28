<?php
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/encuesta.php';   // encuesta del hilo (migra-204)
require __DIR__ . '/../lib/render.php';

$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare(story_query_base() . " WHERE s.story_id = ?");
$st->execute([$id]);
$s = $st->fetch();
if (!$s || (in_array($s['status'], ['pending_mod', 'rejected', 'discard'], true) && !is_mod())) {   // los mods tambien lo abren: han de leer lo que esta pendiente de aprobar (migra-183)
    http_response_code(404);
    page_header(t('No existe'));
    echo "<p class=\"end\">" . t('Ese hilo no existe.') . "</p>";
    page_footer();
    exit;
}
if (user()) avisos_hilo_read($pdo, (int)user()['user_id'], $id);   // los avisos de este hilo quedan leidos al abrirlo, no solo el que se pulso
if ($s['content_type'] === 'article' && ($fo = foro_de($s)) && !foro_abierto($fo)) { http_response_code(403); page_header(t('Foros'), 'foros'); echo "<p class=\"end\">" . h(foro_cerrado_txt($fo)) . ' <a href="/foros">' . t('Volver a los foros') . "</a></p>"; page_footer(); exit; }   // foro con aura minima (migra-165)
if ($s['content_type'] === 'article') $GLOBALS['DDD_SIN_GHOST'] = true;
if ($s['content_type'] === 'article') story_read_mark($pdo, $s);   // hilo leido: deja de contar como pendiente (migra-170)   // en los foros no hay velo Ghost: nombres desde el primer minuto (20/10/2026)
if ($s['content_type'] === 'article') { foco_por_defecto(); $fo = foro_de($s); page_crumb($fo ? foro_url($fo) : '/foros', $fo ? (string)$fo['name'] : t('Foros')); }   // cabecera «Originales › Hilo» (el foro del hilo, migra-159): se vuelve a la lista con un clic; un texto propio se abre en modo sin distracciones salvo que el lector lo haya quitado
if (!empty($s['comm_skin'])) community_skin($s['comm_skin']);   // el hilo se ve con la plantilla de su comunidad
$rev = (int)$s['revealed'] === 1 || ghost_over($s['sent_date']);
$author = display_name(['login' => $s['login'], 'alias' => $s['author_alias'], 'user_id' => $s['user_id']], $rev);
$aura = $s['user_id'] ? (float)($s['author_aura'] ?? 5) : (float)cfg('aura_anon', 5);
$open = in_array($s['status'], ['nuevas', 'destacadas'], true);
$cerrados = !empty($s['comments_closed']);   // comentarios cerrados por moderacion (migra-183): se lee y se vota, no se comenta
$can_comment = $open && !$cerrados && (user() || cfg('anon_can_comment') === '1');
$tab = $s['content_type'] === 'article' ? 'foros' : (['destacadas' => (string)$s['portada'], 'nuevas' => 'radar'][$s['status']] ?? '');

// my_vote: sol (1) o lagrima (-1) que el usuario actual ya puso a cada comentario (NULL si ninguno o anonimo)
// comentarios federados (migra-240, lib/oncf.php): los que llegan de otros sitios traen su firma, su enlace de origen y las reglas pactadas con ese sitio
$fed = cfg('oncf_on') !== null;   // la migración crea la clave: sin ella no existen las tablas
$cs = $pdo->prepare("SELECT c.*, u.login, u.avatar, cv.value AS my_vote" . ($fed ? ", oc.domain AS f_domain, oc.author_name AS f_name, oc.author_id AS f_author, oc.comment_url AS f_url, oc.media AS f_media, oc.bot AS f_bot, oc.parent_gone AS f_gone,
                            op.link_comment AS f_lc, op.link_site AS f_ls, op.link_profile AS f_lp, op.profile_tpl AS f_tpl, op.cross_replies AS f_cross, op.status AS f_rel" : '') . "
                     FROM comments c LEFT JOIN users u ON u.user_id = c.user_id
                     LEFT JOIN comment_votes cv ON cv.comment_id = c.comment_id AND cv.user_id = ?"
                     . ($fed ? " LEFT JOIN oncf_comments oc ON oc.comment_id = c.comment_id LEFT JOIN oncf_peers op ON op.domain = oc.domain" : '') . "
                     WHERE c.story_id = ? AND c.status='ok' ORDER BY c.created ASC");
$cs->execute([(int)(user()['user_id'] ?? 0), $id]);
$can_vote = $open && (bool)user();   // sol / lagrima: registrados, hilo abierto (el comentario propio se excluye en comment_block)
$all = []; $byId = [];
foreach ($cs as $c) { $all[] = $c; $byId[$c['comment_id']] = $c; }
// participantes para el selector de @ (multicita): autor del envío y quienes comentan. Los velados por ghost no salen
// (no se les puede avisar) y los anónimos van marcados «sin aviso» (su alias no es un login).
$parts = []; $anons = []; $meId = (int)(user()['user_id'] ?? 0);
$addPart = function (int $uid, string $login, bool $op, bool $revealed) use (&$parts, $meId): void {
    if ($uid <= 0 || $login === '' || $uid === $meId || !$revealed || ghost_veiled($uid)) return;   // el nick antes de ghost_minutes no se enseña ni en la lista
    if (!isset($parts[$uid])) $parts[$uid] = ['login' => $login, 'n' => 0, 'op' => false, 'anon' => false];
    if ($op) $parts[$uid]['op'] = true;
    $parts[$uid]['n']++;
};
if (!empty($s['user_id']) && !empty($s['login'])) $addPart((int)$s['user_id'], (string)$s['login'], true, $rev);
foreach ($all as $c) {
    if (!empty($c['user_id']) && !empty($c['login'])) $addPart((int)$c['user_id'], (string)$c['login'], false, ghost_over_comment((string)$c['created']));
    elseif (empty($c['user_id']) && !empty($c['alias']) && empty($c['oncf'])) $anons[(string)$c['alias']] = true;   // los federados no son anónimos de aquí
}
$parts = array_values($parts);
usort($parts, fn($a, $b) => ($b['op'] <=> $a['op']) ?: ($b['n'] <=> $a['n']) ?: strcasecmp($a['login'], $b['login']));
$parts = array_slice($parts, 0, 40);
foreach (array_slice(array_keys($anons), 0, 10) as $al) $parts[] = ['login' => $al, 'n' => 0, 'op' => false, 'anon' => true];
avisos_preload_nicks($pdo, array_merge($s['content_type'] === 'article' ? [(string)$s['content']] : [], array_column($all, 'content')));   // @nick → enlace al perfil en comment_block() y en el texto del hilo (25/10/2026)
// Dos vistas de los comentarios (subpestañas «Por hilos» / «Por tiempo» bajo la barra del envio):
//  · por hilos (la de siempre, ahora en arbol): cada conversacion = comentario raiz + sus respuestas, cada respuesta justo debajo
//    del comentario al que contesta y sangrada segun su nivel (tope 6), sin rayas;
//  · por tiempo (?v=tiempo): todos seguidos del mas antiguo al mas nuevo, con «en respuesta a X» en los que contestan a otro;
//  · por votos (?v=votos): todos seguidos, el mejor valorado primero (soles menos lagrimas); a igualdad, el mas antiguo primero.
//  · registro (?v=registro, migra-205): no son comentarios sino todo lo que ha pasado con el envio (quien lo envia, votos, comentarios,
//    llegadas a portada), como en /procesos; solo para quien pasa de story_log_aura (registro_envio_ve()).
$vista = (string)($_GET['v'] ?? '');
$veReg = registro_envio_ve();
$enReg = $veReg && $vista === 'registro';
if (!in_array($vista, ['tiempo', 'votos'], true)) $vista = '';
$porTiempo = $vista !== '';   // lista plana (por tiempo o por votos), no arbol
$GLOBALS['DDD_HILO_V'] = $vista;
$threads = []; $nivel = [];
if ($porTiempo) {
    $plana = $all;   // ya viene por fecha
    if ($vista === 'votos') usort($plana, fn($a, $b) => (((int)$b['likes'] - (int)$b['dislikes']) <=> ((int)$a['likes'] - (int)$a['dislikes'])) ?: (strcmp((string)$a['created'], (string)$b['created']) ?: ((int)$a['comment_id'] <=> (int)$b['comment_id'])));
    foreach ($plana as $c) $threads[] = [$c];
} else {
    $grupos = [];
    foreach ($all as $c) { $k = $c['root_id'] ?: $c['comment_id']; $grupos[$k][] = $c; }
    foreach ($grupos as $k => $list) {
        $enGrupo = array_column($list, null, 'comment_id');
        $raiz = isset($enGrupo[$k]) ? (int)$k : (int)$list[0]['comment_id'];   // si la raiz ya no esta visible, abre el primero
        $hijos = [];
        foreach ($list as $c) {
            $cid = (int)$c['comment_id'];
            if ($cid === $raiz) continue;
            $p = (int)$c['parent_id'];
            $hijos[(isset($enGrupo[$p]) && $p !== $cid) ? $p : $raiz][] = $cid;   // padre no visible: cuelga de la raiz
        }
        $orden = []; $pila = [[$raiz, 0]];
        while ($pila) {
            [$cid, $lv] = array_pop($pila);
            $orden[] = $enGrupo[$cid]; $nivel[$cid] = min(6, $lv);
            foreach (array_reverse($hijos[$cid] ?? []) as $h) $pila[] = [$h, $lv + 1];
        }
        $threads[] = $orden;
    }
}
$replyTo = (int)($_GET['r'] ?? 0);
$replyTo = ($replyTo && isset($byId[$replyTo]) && $can_comment) ? $byId[$replyTo] : null;
// multicita (02/12/2026): ?q=ID&p=N llega del boton «citar» de un parrafo (sin JS) y abre la caja con la cita puesta.
$citePar = max(1, (int)($_GET['p'] ?? 1));
$citeTo = (int)($_GET['q'] ?? 0);
$citeRow = ($citeTo && isset($byId[$citeTo]) && $can_comment && empty($byId[$citeTo]['deleted'])) ? $byId[$citeTo] : null;
$prefill = $citeRow ? cita_bloque($citeRow, $citePar) : '';
$citesIni = ($citeRow && $prefill !== '') ? [array_merge($citeRow, ['block' => $prefill, 'p' => $citePar])] : [];
if ($citeRow && $prefill !== '' && !$replyTo) $replyTo = $citeRow;   // ?q=ID: la caja se abre bajo el comentario citado y ese es el destino (03/12/2026)

robots_index(story_indexable($s));   // solo articulos abiertos a buscadores por su autor; lo demas, noindex
// Open Graph del hilo: titular, entradilla y la foto del envio (o el icono del sitio si no hay)
// llegada desde la caja «Relacionadas» de otro hilo (?rel=N, migra-200): se apunta el clic y se sigue a la dirección limpia
if (isset($_GET['rel'])) {
    if (($de = (int)$_GET['rel']) > 0 && $de !== $id) rel_cuenta($pdo, 'clicks', $de);
    header('X-Robots-Tag: noindex, nofollow');
    redirect("/hilo/$id");
}
page_header(t('Hilo'), $tab, og_tags(titulo_plano($s['title']), md_plano((string)$s['content']), $s['image'] ? '/media/' . $s['image'] : '', abs_url('/hilo/' . $id)), titulo_plano($s['title']));
echo "<div class=\"hilo " . ($porTiempo ? 'plana' : 'arbol') . "\">";
if ($s['status'] === 'pending_mod') echo "<p class=\"notice keep\">" . t('Hilo pendiente de aprobación: solo lo veis moderadores y admin. Se aprueba o se retira en <a href="/moderacion">Moderación</a>.') . "</p>";   // premoderacion u oculto por la IA (migra-183)
echo "<article class=\"post main\" id=\"s$id\">" . who_avatar($s, $rev, $aura, $author) . "<div class=\"pc\">";
echo "<div class=\"l1\"><b>" . h($author) . "</b>" . mod_real(['login' => $s['login'], 'user_id' => $s['user_id']], $rev) . "<span class=\"meta\"><span class=\"sep\"> · </span>" . topic_link($s) . community_links($s) . ($s['content_type'] === 'article' ? ' · ' . t('artículo') : ($s['source'] ? ' · ' . source_link($s) : '')) . lang_tag($s) . " · " . h(hace($s['sent_date'])) . (!empty($s['edited_at']) ? " · " . t('editado') : "") . "</span>" . (($el = mod_edit_link($s) . own_edit_link($s)) !== '' ? " · " . $el : '') . "</div>";
story_cuenta($pdo, $s, 'views');   // una lectura por persona y dia (lib/contadores.php)
$dest = $s['url'] ? ir_url($s) : null;   // la salida al medio pasa por /ir, que cuenta el clic
if (foco()) media_block($s, 'media', $s['content_type'] === 'article' ? null : $dest);   // sin distracciones: la foto, antes del titular, flota a su derecha
echo $dest ? "<h2><a href=\"" . h($dest) . "\" rel=\"noopener nofollow\">" . titulo_html($s['title']) . "</a></h2>" : "<h2>" . titulo_html($s['title']) . "</h2>";
if ($s['content_type'] === 'article') {
    if (!foco()) media_block($s, 'media', null);
    // cada parrafo con su aire (.para): la separacion la da el CSS, no los <br>
    echo md_articulo((string)$s['content']);   // **negrita** *cursiva* > cita [enlace](url), parrafo a parrafo (.para)
    if ($enc = encuesta_de_hilo($pdo, $id)) echo encuesta_html($pdo, $enc, user(), "/hilo/$id#poll{$enc['poll_id']}");   // encuesta del hilo (migra-204)
} else {
    if ($s['content']) echo "<p class=\"lead\">" . saltos(md_inline(h($s['content']))) . "</p>";   // **negrita**, *cursiva* y [texto](url) tambien en la entradilla (02/11/2026)
    if (!foco()) media_block($s, 'media', $dest);
}
if ($s['url']) echo "<a class=\"source\" href=\"" . h($dest) . "\" rel=\"noopener nofollow\">" . icon('link') . h($s['source']) . "</a>";
if ($s['url'] && user()) { require_once __DIR__ . '/../lib/ignorados.php'; echo ign_boton($pdo, (string)$s['source'], "/hilo/$id"); }   // «ignorar dominio» (migra-225)
if ($s['status'] === 'destacadas') echo "<div class=\"life\"><span style=\"width:" . vida_pct($s['published_date']) . "%\"></span></div>";
if ($s['status'] === 'nuevas' && $s['content_type'] !== 'article') echo delta_linea($s, t('en el radar, hacia %s', t(DDD_PORTADAS[portada_de($pdo, $s)])));
echo "</div></article>";

// noticias relacionadas (story_related): las ponen los vectores al publicar (migra-175) y las afina la IA del PC con su nota (tarea «relacionadas», migra-177)
if ($rel = story_relacionadas($pdo, $id)) {
    rel_cuenta($pdo, 'shown', $id);   // cuantas veces se enseña la caja, para saber si se usa (migra-200; /analitica)
    echo "<div class=\"related\"><b>" . t('Relacionadas') . "</b><ul>";
    foreach ($rel as $r) echo "<li><a href=\"/hilo/{$r['story_id']}?rel=$id\" rel=\"nofollow\">" . titulo_html($r['title']) . "</a><small>" . ($r['source'] ? h($r['source']) . ' · ' : '') . h(hace($r['sent_date'])) . ($r['note'] ? ' · ' . h($r['note']) : '') . "</small></li>";
    echo "</ul></div>";
}

echo "<div class=\"stats\" id=\"comentarios\"><span class=\"cmt\" title=\"" . count($all) . " " . t('comentarios') . "\">" . icon('reply') . "<b>" . count($all) . "</b></span>" . story_contadores($s);   // icono + cifra, como en el feed: la palabra partia la barra en dos lineas
if ($s['status'] === 'destacadas') echo "<span>" . h(queda($s['published_date'])) . "</span>";
if ($s['status'] === 'archived')   echo "<span>" . t('archivado') . "</span>";
echo "<span style=\"margin-left:auto\">"; vote_widget($s); echo "</span>";
// «+ Seguir <medio>»: el medio o substack del envio (solo si su dominio es de una fuente del catalogo)
if (user() && $s['content_type'] !== 'article' && $s['source']) { require_once __DIR__ . '/../lib/fuentes.php'; if (fuentes_on() && ($fsrc = fuente_por_dominio($pdo, (string)$s['source']))) echo fuente_fav_form($fsrc, true); }
echo fav_link($s) . share_link($s) . hilo_seguir_form($s) . pin_form($pdo, 'story', (int)$s['story_id'], pin_grupo_story($s), pin_en_portada($s)) . "</div>";   // «Destacar» (migra-111)
// etiquetas del favorito (migra-224): bajo la barra, para etiquetar al guardar. Va pintado aunque aún no esté guardado, escondido:
// app/scroll.js lo enseña, abierto, cuando «guardar» responde sin recargar (sin JS, la recarga lo trae ya visible, plegado).
if (user()) {
    require_once __DIR__ . '/../lib/etiquetas.php';
    if (etq_on($pdo)) {
        $esFav = is_fav((int)$s['story_id']);
        $misEtq = $esFav ? (etq_de($pdo, (int)user()['user_id'], [(int)$s['story_id']])[(int)$s['story_id']] ?? []) : [];
        echo etq_editor($pdo, (int)$s['story_id'], $misEtq, !$esFav);
        echo '<script src="/app/etiquetas.js?v=' . DDD_CSS_VER . '" defer></script>';
    }
}
// Herramientas del envio (05/10/2026): una sola caja plegada bajo la barra, en vez de dos barras con todo seguido. Moderadores y admin:
// tema, comunidad principal y «editar · eliminar»; dueños de comunidad (y moderadores): en que comunidades esta el envio. Cada cosa en su fila.
$u = user();
$rows = [];
if (is_mod()) {
    $f = "<form class=\"inl\" method=\"post\" action=\"/cambiar-tema\"><input type=\"hidden\" name=\"id\" value=\"$id\"><select name=\"topic\" title=\"" . h(t('Tema')) . "\">";
    foreach ($pdo->query("SELECT topic_id, name FROM topics ORDER BY name") as $t) $f .= "<option value=\"{$t['topic_id']}\"" . ((int)$t['topic_id'] === (int)$s['topic_id'] ? ' selected' : '') . ">" . h($t['name']) . "</option>";
    $f .= "</select><select name=\"community\" title=\"" . h(t('Comunidad principal')) . "\"><option value=\"0\">" . t('sin comunidad principal') . "</option>";
    foreach ($pdo->query("SELECT community_id, name FROM communities WHERE status = 'ok' ORDER BY name") as $co) $f .= "<option value=\"{$co['community_id']}\"" . ((int)$co['community_id'] === (int)$s['community_id'] ? ' selected' : '') . ">" . h($co['name']) . "</option>";
    $f .= "</select><button class=\"btn\">" . t('Guardar') . "</button></form>";
    $rows[] = [t('Tema'), $f];
    // cerrar o abrir los comentarios del hilo (migra-183)
    $rows[] = [t('Comentarios'), "<form class=\"inl\" method=\"post\" action=\"/cerrar-comentarios\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"act\" value=\"" . ($cerrados ? 'abrir' : 'cerrar') . "\"><button class=\"btn\">" . ($cerrados ? t('Abrir comentarios') : t('Cerrar comentarios')) . "</button></form>"
        . ($cerrados ? " <small>" . t('Cerrados: nadie puede comentar hasta que se abran.') . "</small>" : '')];
}
// comunidades del envio: cualquier dueño de comunidad puede añadir aqui un envio publico (radar, portada o archivado)
// a la suya y quitarlo; los moderadores arbitran (añaden y quitan en cualquiera). El autor no interviene.
// Quien tiene aura mayor que comm_add_min_aura (migra-178) añade a cualquiera y puede quitar lo que el mismo añadio.
if ($u && in_array($s['status'], ['nuevas', 'destacadas', 'archived'], true)) {
    $inComms = story_communities($pdo, $id);
    $mine = my_communities($pdo, $u);
    $inIds = array_map('intval', array_column($inComms, 'community_id'));
    $addable = array_values(array_filter($mine, fn($c) => !in_array((int)$c['community_id'], $inIds, true)));
    $max = max(1, (int)cfg('comm_max_per_story', 3));
    $canRemoveAny = false;
    $puedeQuitar = fn($c) => is_mod() || (int)$c['owner_id'] === (int)$u['user_id'] || (!$c['main'] && (int)$c['added_by'] === (int)$u['user_id']);
    foreach ($inComms as $c) if ($puedeQuitar($c)) $canRemoveAny = true;
    if ($canRemoveAny || ($addable && count($inComms) < $max)) {
        $f = '';
        foreach ($inComms as $c) {
            $f .= "<span class=\"chip\" style=\"--cc:" . h($c['color']) . "\"><i class=\"dot\"></i><a href=\"/comunidad/" . rawurlencode($c['slug']) . "\">" . h($c['name']) . "</a>";
            if ($c['main']) $f .= " <small>(" . t('principal') . ")</small>";
            if ($puedeQuitar($c))
                $f .= "<form class=\"inl\" method=\"post\" action=\"/comunidad-envio\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"community\" value=\"{$c['community_id']}\"><input type=\"hidden\" name=\"act\" value=\"quitar\"><button class=\"x\" title=\"" . t('quitar de esta comunidad') . "\">×</button></form>";
            $f .= "</span>";
        }
        if ($addable && count($inComms) < $max) {
            $f .= "<form class=\"inl\" method=\"post\" action=\"/comunidad-envio\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"act\" value=\"añadir\"><select name=\"community\">";
            foreach ($addable as $c) $f .= "<option value=\"{$c['community_id']}\">" . h($c['name']) . "</option>";
            $f .= "</select><button class=\"btn\">" . t('Añadir a la comunidad') . "</button></form>";
        } elseif ($addable) $f .= "<small>" . t('Un envío puede estar como mucho en %d comunidades.', $max) . "</small>";
        $rows[] = [t('Comunidades'), $f];
    }
}
if ($rows) {
    // abierta si se acaba de guardar algo (?comm=), para ver el aviso; si no, plegada
    echo "<details class=\"modtools\"" . (isset($_GET['comm']) ? ' open' : '') . "><summary>" . icon('edit') . "<span>" . (is_mod() ? t('Editar envío') : t('Comunidades')) . "</span>"
       . (is_mod() ? "<a href=\"/editar?id=$id\">" . t('editar · eliminar') . "</a>" : '') . "</summary>";
    foreach ($rows as [$lbl, $html]) echo "<div class=\"row\"><label>" . h($lbl) . "</label><div>$html</div></div>";
    echo "</details>";
}
if (isset($_GET['comm'])) echo "<p class=\"" . ($_GET['comm'] === 'ok' ? 'notice' : 'error') . "\">" . h((string)$_GET['comm'] === 'ok' ? t('Guardado.') : (string)$_GET['comm']) . "</p>";

if (isset($_GET['reportado'])) echo "<p class=\"notice\">" . t('Gracias: el comentario queda avisado a los moderadores.') . "</p>";
if (isset($_GET['premod'])) echo "<p class=\"notice\">" . t('Como no estás registrado, tu comentario tiene que ser aprobado por un moderador antes de publicarse.') . "</p>";   // premoderacion de anonimos (migra-183)

if (count($all) > 1 || $veReg) echo "<nav class=\"sub cvista\"><a href=\"/hilo/$id#comentarios\"" . ($porTiempo || $enReg ? '' : ' class="on"') . ">" . t('Por hilos') . "</a><a href=\"/hilo/$id?v=tiempo#comentarios\"" . ($vista === 'tiempo' ? ' class="on"' : '') . ">" . t('Por tiempo') . "</a><a href=\"/hilo/$id?v=votos#comentarios\"" . ($vista === 'votos' ? ' class="on"' : '') . ">" . t('Por votos') . "</a>"
    . ($veReg ? "<a href=\"/hilo/$id?v=registro#comentarios\"" . ($enReg ? ' class="on"' : '') . ">" . t('Registro') . "</a>" : '') . "</nav>";
if ($enReg) {   // el registro del envio en lugar de los comentarios (migra-205); para comentar se vuelve a cualquiera de las otras vistas
    [$ev, $evTotal] = flujo_de_envio($pdo, $id, page_num(), (int)cfg('per_page', 20));
    echo "<p class=\"notice\">" . t('Todo lo que ha pasado con este envío, lo más reciente arriba: quién lo envió, votos, comentarios y llegadas a portada.')
       . ((float)cfg('story_log_aura', 50) > 0 ? ' ' . t('Lo ve quien tiene aura por encima de %s.', rtrim(rtrim(number_format((float)cfg('story_log_aura', 50), 1, ',', ''), '0'), ',')) : '') . "</p>";
    $evU = flujo_usuarios($pdo, $ev);
    foreach ($ev as $e) echo flujo_fila($pdo, $e, $evU, [], true);
    paginate("/hilo/$id?v=registro", page_num(), $evTotal);
    echo "</div>";
    page_footer();
    exit;
}
foreach ($threads as $list) {
    echo "<div class=\"thread\">";
    foreach ($list as $c) {
        $isTarget = $replyTo && (int)$replyTo['comment_id'] === (int)$c['comment_id'];
        $padre = $c['parent_id'] ? ($byId[$c['parent_id']] ?? null) : null;
        // en arbol no hay raya de union ni «en respuesta a» (la sangria ya lo dice); por tiempo, el rotulo sale siempre que responde a otro
        if ($porTiempo) comment_block($c, $isTarget, $padre, $can_comment, $can_vote, 0, true);
        else            comment_block($c, false, null, $can_comment, $can_vote, $nivel[(int)$c['comment_id']] ?? 0, false);
        if ($isTarget) composer($id, $c, false, $prefill, $citesIni, $parts);   // «responder»: el cuadro se abre bajo ese comentario (como siempre)
    }
    echo "</div>";
}
// sin «responder», la caja va al final; sigue siendo una sola para poder acumular citas (multicita)
if ($can_comment && !$replyTo) composer($id, null, false, $prefill, $citesIni, $parts);
elseif (!$open) echo "<p class=\"end\">" . t('Hilo cerrado.') . "</p>";
elseif ($cerrados) echo "<p class=\"end\">" . t('Comentarios cerrados.') . "</p>";
elseif (!$can_comment) echo "<p class=\"end\">" . t('<a href="/login">Entra</a> para comentar.') . "</p>";
echo "</div>";
page_footer();
