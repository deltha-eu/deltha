<?php
/** lib/render.php — posts estilo timeline, comentarios, paginacion */
declare(strict_types=1);

/** ¿Se enseña el nombre real de esta fila? Revelado (ghost_minutes) y sin velo de ghosteo entre el autor y quien mira (lib/ghost.php). */
function shown(array $row, bool $revealed): bool {
    return $revealed && !empty($row['login']) && !ghost_veiled($row['user_id'] ?? 0);
}
function display_name(array $row, bool $revealed): string {
    if (shown($row, $revealed)) return $row['login'];
    if (!empty($row['alias'])) return $row['alias'];
    // registrado velado sin alias de hilo (Chat, avisos): alias estable por pareja
    if (!empty($row['login']) && !empty($row['user_id']) && ghost_veiled($row['user_id'])) return ghost_alias((int)$row['user_id']);
    return t('anónimo');
}
/** Para moderadores y admin (08/10/2026): junto al alias de un registrado aun en modo Ghost, su nick real con enlace a la ficha
 *  (para avisarle por mensaje). Nadie mas lo ve. '' si ya se ve el nombre, si es anonimo o si quien mira no modera. */
function mod_real(array $row, bool $revealed): string {
    if (!is_mod() || empty($row['login']) || shown($row, $revealed)) return '';
    return " <a class=\"real\" href=\"/u/" . rawurlencode((string)$row['login']) . "\" title=\"" . h(t('nombre real: solo lo ven moderadores y admin')) . "\">" . icon('eye') . h((string)$row['login']) . "</a>";
}

/** $from permite entrar por otra tabla (p. ej. story_communities sc JOIN stories s ...) manteniendo el alias s. */
function story_query_base(string $from = 'FROM stories s'): string {
    // my_vote: el voto (1 | -1 | NULL) del usuario actual a cada envio, para pintar su flecha en negrita (vote_widget)
    $my = user() ? "(SELECT mv.value FROM votes mv WHERE mv.story_id = s.story_id AND mv.user_id = " . (int)user()['user_id'] . ")" : "NULL";
    $myAt = user() ? "(SELECT mv2.created FROM votes mv2 WHERE mv2.story_id = s.story_id AND mv2.user_id = " . (int)user()['user_id'] . ")" : "NULL";   // cuando se voto: para saber si aun se puede anular (vote_undo_minutes)
    return "SELECT s.*, t.name AS topic, t.bonus, t.color, u.login, u.aura AS author_aura, u.avatar, co.name AS comm_name, co.slug AS comm_slug, co.skin AS comm_skin, $my AS my_vote, $myAt AS my_vote_at,
                   (SELECT GROUP_CONCAT(CONCAT(c2.slug, '|', c2.name) ORDER BY (c2.community_id = s.community_id) DESC, c2.name SEPARATOR '\\n')
                      FROM story_communities sc2 JOIN communities c2 ON c2.community_id = sc2.community_id AND c2.status = 'ok' WHERE sc2.story_id = s.story_id) AS comm_list
              $from
              JOIN topics t ON t.topic_id = s.topic_id
         LEFT JOIN users  u ON u.user_id  = s.user_id
         LEFT JOIN communities co ON co.community_id = s.community_id AND co.status = 'ok'";
}

/** Avatar = halo de aura (sin foto: la identidad es el aura) */
function avatar(float $aura, string $initial = '', ?string $photo = null, ?string $link = null): string {
    $max = (float)cfg('aura_max', 50);
    $t = max(0.0, min(1.0, ($aura - 5) / max(1, $max - 5)));
    $ring = number_format(0.2 + 0.8 * $t, 2, '.', '');
    $glow = (int)round(8 * $t);
    $bg = $photo ? ";background-image:url('/media/avatars/" . h($photo) . "')" : '';
    $inner = $photo ? '' : h(mb_substr($initial, 0, 1));
    $html = "<span class=\"av" . ($photo ? ' photo' : '') . "\" style=\"--ring:$ring;--glow:{$glow}px$bg\">$inner</span>";
    return $link ? "<a href=\"" . h($link) . "\" class=\"avl\">$html</a>" : $html;
}
/** Foto y enlace de perfil solo si el nombre esta revelado */
function who_avatar(array $row, bool $revealed, float $aura, string $name): string {
    if (shown($row, $revealed)) return avatar($aura, $name, $row['avatar'] ?? null, '/u/' . rawurlencode($row['login']));
    return avatar($aura, $name);
}

function media_block(array $s, string $cls = 'media', ?string $href = null): void {
    if ($s['image']) {
        $href = $href ?? "/hilo/{$s['story_id']}";
        $ext = (str_starts_with($href, 'http') || str_starts_with($href, '/ir?')) ? ' rel="noopener nofollow"' : '';
        $esYt = ($s['portada'] ?? '') === 'canales' || youtube_video_id($s['url'] ?? '') !== '';   // video: triangulo de reproducir y, con youtube_embed, se ve aqui mismo
        echo "<div class=\"$cls" . ($esYt ? ' yt' : '') . "\"><a class=\"pic\" href=\"" . h($href) . "\"$ext" . youtube_attr($s['url'] ?? '') . " style=\"background-image:url('/media/" . h($s['image']) . "')\"></a>";
        echo topic_tag($s) . "</div>";
    }
}
/** Etiqueta del tema, con su color, enlazada al feed del tema */
function topic_tag(array $s): string {
    return "<a class=\"tag\" href=\"/tema/" . (int)$s['topic_id'] . "\">" . h($s['topic']) . "</a>";
}
function topic_link(array $s): string {
    return "<a href=\"/tema/" . (int)$s['topic_id'] . "\">" . h($s['topic']) . "</a>";
}
/** El medio (dominio de la fuente), enlazado a todo lo enviado de ese medio */
function source_link(array $s): string {
    return "<a href=\"/medio/" . rawurlencode((string)$s['source']) . "\">" . h($s['source']) . "</a>";
}

/** Post de timeline. $mode: full (portadas, originales) | compact (radar) */
/** Un envío (o un hilo de foro) en una lista. $mode: 'full' | 'compact'. $votos = false deja fuera las flechas: en los foros
 *  no se vota, así que en «Mi selección» los hilos van sin ellas (02/12/2026). */
function story_post(PDO $pdo, array $s, string $mode = "full", bool $votos = true): void {
    $rev = (int)$s['revealed'] === 1 || $s['content_type'] === 'article' || ghost_over($s['sent_date']);   // los hilos de foro, sin velo (20/10/2026)
    $author = display_name(['login' => $s['login'], 'alias' => $s['author_alias'], 'user_id' => $s['user_id']], $rev);
    $aura = $s['user_id'] ? (float)($s['author_aura'] ?? cfg('aura_start', 5)) : (float)cfg('aura_anon', 5);
    $href = "/hilo/{$s['story_id']}";
    $hrefC = $href . '#comentarios';                       // el hilo, ya bajado a los comentarios
    $when = $s['status'] === 'destacadas' && $s['published_date'] ? hace($s['published_date']) : hace($s['sent_date']);

    $pin = pin_grupo_story($s) ? pin_de($pdo, 'story', (int)$s['story_id']) : null;   // destacada (migra-111): halo, etiqueta y la primera de su portada
    $halo = ($pin && pin_activo($pin)) || pin_halo_primera();   // sin destacadas en la portada, la primera tarjeta lleva el halo igualmente (sin etiqueta); en cola no lleva halo
    echo "<article class=\"post $mode" . ($halo ? ' pinned' : '') . "\" id=\"s{$s['story_id']}\">";
    echo who_avatar($s, $rev, $aura, $author);
    echo "<div class=\"pc\">";
    $srcLbl = ($s['content_type'] === 'article' ? ' · ' . t('original') : ($s['source'] ? " · " . source_link($s) : '')) . lang_tag($s);   // + idioma si no es el de la interfaz (08/10/2026)
    // En el móvil (20/12/2026, pedido por Ángel: «no se ve cuándo se publicó una noticia porque se sale de la pantalla») la cabecera va en
    // dos líneas: arriba autor, tema, comunidades y la hora, que ya no se corta; debajo, el medio. Por eso el medio sale dos veces: en su
    // sitio de siempre (.src, lo que se ve en escritorio) y en .l1src (oculto salvo en móvil); la hora va en su propio .meta.cuando para
    // que no encoja. .l1a envuelve la primera línea. El separador del medio va sin span.sep: las skins pintan la categoría con «.sep + a».
    $src2 = (string)preg_replace('/^ · /u', '', $srcLbl);
    // La etiqueta de destacada («destacada por X (0,5 de aura) · 17 min») es larga y en el móvil ensanchaba la página (30/12/2026): allí baja
    // a la segunda línea, detrás del medio (.pin2); en escritorio sigue tras la hora (.pin1).
    $pinLbl = $pin ? (string)pin_tag($pin) : '';
    echo "<div class=\"l1\"><span class=\"l1a\"><b>" . h($author) . "</b>" . mod_real(['login' => $s['login'], 'user_id' => $s['user_id']], $rev) . "<span class=\"meta\"><span class=\"sep\"> · </span>" . topic_link($s) . community_links($s) . "<span class=\"src\">" . $srcLbl . "</span></span>"
       . "<span class=\"meta cuando\"> · " . h($when) . (!empty($s['edited_at']) ? " · " . t('editado') : "") . "</span>"
       . ($pinLbl !== '' ? "<span class=\"meta pin1\"> · " . $pinLbl . "</span>" : '') . "</span>"
       . ($src2 !== '' || $pinLbl !== '' ? "<span class=\"meta l1src\">" . $src2 . ($pinLbl !== '' ? "<span class=\"pin2\">" . ($src2 !== '' ? ' · ' : '') . $pinLbl . "</span>" : '') . "</span>" : '') . "</div>";
    echo "<span class=\"dval\" title=\"" . t('delta en vivo') . "\">δ " . number_format(delta_live($s), 1, ',', '') . "</span>";   // solo lo pinta la plantilla Delta
    if (foco()) media_block($s, $mode === 'full' ? 'media' : 'media sm');   // sin distracciones: la foto va antes del titular para flotar a su derecha
    echo "<h2><a href=\"" . ((int)$s['comments'] > 0 ? $hrefC : $href) . "\">" . titulo_html($s['title']) . "</a></h2>";
    if ($s['content']) echo "<p class=\"lead\">" . h(mb_strimwidth(md_plano((string)$s['content']), 0, $mode === 'full' ? 240 : 210, '…')) . "</p>";   // tambien en el radar (compact), algo mas corto: unas tres lineas (antes 140, dos; 13/11/2026)
    if (!foco()) media_block($s, $mode === 'full' ? 'media' : 'media sm');
    if ($s['status'] === 'destacadas' && $s['published_date']) {
        echo "<div class=\"life\" title=\"" . h(queda($s['published_date'])) . "\"><span style=\"width:" . vida_pct($s['published_date']) . "%\"></span></div>";
    }
    if ((int)$s['comments'] > 0) {   // en todos los feeds (portadas, originales y radar)
        // asomo: el comentario mas puntuado del hilo (mas soles; a igualdad, el mas antiguo), solo uno; los borrados no cuentan
        // los comentarios de quien he ghosteado no asoman (a mi; al resto si)
        $fold = array_keys(ghost_sets()['mine']);
        $notIn = $fold ? " AND (c.user_id IS NULL OR c.user_id NOT IN (" . implode(',', array_map('intval', $fold)) . "))" : '';
        $st = $pdo->prepare("SELECT c.comment_id, c.user_id, c.alias, c.aura, c.content, c.created, c.likes, u.login, u.avatar FROM comments c LEFT JOIN users u ON u.user_id = c.user_id
                             WHERE c.story_id = ? AND c.status = 'ok' AND c.deleted = 0$notIn ORDER BY c.likes DESC, c.created ASC LIMIT 1");
        $st->execute([$s['story_id']]);
        if ($c = $st->fetch()) {
            $rc = ghost_over_comment($c['created']);
            $n = display_name($c, $rc);
            $suns = (int)$c['likes'] > 0 ? " <a class=\"suns\" href=\"$href#c{$c['comment_id']}\" title=\"" . h(t('me gusta') . " · " . (int)$c['likes']) . "\">" . icon('sun') . "<span>" . (int)$c['likes'] . "</span></a>" : '';
            echo "<div class=\"peek\"><div class=\"pk\">" . who_avatar($c, $rc, (float)$c['aura'], $n) . "<div><b>" . h($n) . "</b> " . h(mb_strimwidth($c['content'], 0, 150, '…')) . $suns . "</div></div></div>";
        }
    }
    if ($mode === 'compact') {
        if ($s['status'] === 'nuevas' && $s['content_type'] !== 'article') {   // en el radar: formula, portada de destino y estimacion
            require_once __DIR__ . '/cola.php';
            global $DDD_ETA;   // la pagina puede dejar calculadas las estimaciones (cola_eta) para no repetirlas por envio
            $p = portada_de($pdo, $s);
            $st = isset($DDD_ETA[(int)$s['story_id']]) ? eta_txt($DDD_ETA[(int)$s['story_id']], $p) : t('hacia %s', t(DDD_PORTADAS[$p])) . ' · ' . radar_falta($s);
            echo delta_linea($s, $st);   // valor y estado a la vista; la cuenta, tras «ver cálculo»
        }
    }
    echo "<div class=\"actions\">";
    echo "<a href=\"$hrefC\">" . icon('reply') . "<span>{$s['comments']}</span></a>";
    if ($votos) vote_widget($s);
    echo story_contadores($s);   // lecturas y clics al medio (migra-120)
    echo mod_edit_link($s) . own_edit_link($s);   // mods y admin: «editar» a un clic; el autor, en plazo, tambien
    echo fav_link($s);   // guardar desde el propio listado (24/11/2026, propuesta de un usuario): sin guardar, solo el icono; guardado, icono relleno y «guardado»
    echo share_link($s);
    if (function_exists('ocu_boton')) echo ocu_boton($s);   // «ocultar» en el radar y las portadas, «mostrar de nuevo» en /ocultos (migra-230)
    echo pin_form($pdo, 'story', (int)$s['story_id'], pin_grupo_story($s), pin_en_portada($s));   // «Destacar» (migra-111)
    echo "</div>";
    echo "</div></article>";
}

function vote_widget(array $s): void {
    $id = (int)$s['story_id'];
    $can = user() && in_array($s['status'], ['nuevas','destacadas'], true) && (int)$s['user_id'] !== (int)user()['user_id'];
    $my = (int)($s['my_vote'] ?? 0);   // el voto propio se marca con .on (flecha y numero en negrita)
    $undo = max(0, (int)cfg('vote_undo_minutes', 5));   // la misma flecha otra vez anula el voto durante estos minutos (migra-121)
    $puede = $my !== 0 && $undo > 0 && !empty($s['my_vote_at']) && time() - strtotime((string)$s['my_vote_at']) < $undo * 60;
    $mio = $puede ? t('tu voto · pulsa otra vez para anularlo (%d min)', $undo) : t('tu voto');
    if ($can) {
        echo "<form class=\"vote\" method=\"post\" action=\"/votar\"><input type=\"hidden\" name=\"id\" value=\"$id\">";
        echo "<button name=\"v\" value=\"1\"" . ($my === 1 ? ' class="on"' : '') . " title=\"" . t('positivo') . ($my === 1 ? ' · ' . h($mio) : '') . "\">" . icon('up') . "<span>{$s['votes_pos']}</span></button>";
        echo "<button name=\"v\" value=\"-1\"" . ($my === -1 ? ' class="on"' : '') . " title=\"" . t('negativo') . ($my === -1 ? ' · ' . h($mio) : '') . "\">" . icon('down') . "<span>{$s['votes_neg']}</span></button></form>";
    } else {
        echo "<span class=\"vote\"><span>" . icon('up') . "<span>{$s['votes_pos']}</span></span><span>" . icon('down') . "<span>{$s['votes_neg']}</span></span></span>";
    }
}

/** Sol (me gusta) y lagrima (no me gusta) de un comentario (o de un mensaje del Chat: $action = '/votar-chat', $idKey = 'msg_id').
 *  $c trae likes, dislikes y my_vote (1|-1|null, del usuario actual). Botones solo para registrados sobre lo ajeno y no borrado;
 *  si no, contadores. Repetir la propia reaccion la retira; la contraria la cambia. */
function comment_vote_widget(array $c, bool $can_vote, string $action = '/votar-comentario', string $idKey = 'comment_id'): void {
    $id = (int)$c[$idKey];
    $my = (int)($c['my_vote'] ?? 0);
    $nl = (int)($c['likes'] ?? 0); $nd = (int)($c['dislikes'] ?? 0);
    // icono y, si hay alguna, el numero como texto pequeño al lado (sin caja)
    $sl = $nl ? "<span>$nl</span>" : ''; $sd = $nd ? "<span>$nd</span>" : '';
    if ($can_vote) {
        echo "<form class=\"cvote\" method=\"post\" action=\"$action\"><input type=\"hidden\" name=\"id\" value=\"$id\">";
        echo "<button name=\"v\" value=\"1\" class=\"sun" . ($my === 1 ? ' on' : '') . "\" title=\"" . t('me gusta') . "\" aria-label=\"" . t('me gusta') . "\">" . icon('sun') . $sl . "</button>";
        echo "<button name=\"v\" value=\"-1\" class=\"tear" . ($my === -1 ? ' on' : '') . "\" title=\"" . t('no me gusta') . "\" aria-label=\"" . t('no me gusta') . "\">" . icon('tear') . $sd . "</button></form>";
    } else {
        echo "<span class=\"cvote\"><span class=\"sun\" title=\"" . t('me gusta') . "\">" . icon('sun') . $sl . "</span><span class=\"tear\" title=\"" . t('no me gusta') . "\">" . icon('tear') . $sd . "</span></span>";
    }
}

/** Un comentario. $nivel > 0: vista en arbol, sangrado ese numero de niveles (--lv). $reto: «en respuesta a X» tambien cuando responde
 *  al comentario raiz (vistas por tiempo y por votos, donde la respuesta no queda debajo de lo que contesta). La vista viaja en
 *  $GLOBALS['DDD_HILO_V'] ('tiempo' | 'votos' | '') para que «Responder» y «cancelar» la conserven. */
/** Comentario federado (migra-240, lib/oncf.php): lo escribió alguien en otro sitio y llega por ONCF. Firma «nombre@dominio», enlazada
 *  según lo pactado con ese sitio y por este orden: al comentario original, al perfil del autor o al sitio. El texto es texto plano
 *  (ni marcas ni HTML), los enlaces que trae van aparte y las fotos y vídeos se ofrecen como enlaces: la CSP no carga nada de terceros.
 *  No tiene sol ni lágrima ni aura (no es de nadie de aquí). «Responder» solo sale si con ese sitio se acordaron las respuestas cruzadas:
 *  si no, la respuesta se quedaría aquí y su autor nunca la vería. */
function comment_block_fed(array $c, bool $has_next, ?array $parent, bool $can_reply, int $nivel, bool $reto): void {
    $del = !empty($c['deleted']);
    $dom = (string)($c['f_domain'] ?? '');
    $n = $dom !== '' ? (string)$c['f_name'] . ' (' . $dom . ')' : (string)$c['alias'];   // «nombre (dominio)», migra-244
    $href = '';
    if (!$del && $dom !== '') {
        if (!empty($c['f_lc']) && !empty($c['f_url'])) $href = (string)$c['f_url'];
        elseif (!empty($c['f_lp']) && !empty($c['f_tpl'])) $href = strtr((string)$c['f_tpl'], ['{author_id}' => rawurlencode((string)$c['f_author']), '{author_name}' => rawurlencode((string)$c['f_name'])]);
        elseif (!empty($c['f_ls'])) $href = 'https://' . $dom;
    }
    $ext = ' rel="noopener nofollow ugc"' . (ext_blank() ? ' target="_blank"' : '');
    $cls = 'post reply fed' . ($has_next ? ' has-next' : '') . (empty($c['root_id']) ? ' root' : ' child') . ($del ? ' deleted' : '');
    echo "<article class=\"$cls\" id=\"c{$c['comment_id']}\" data-cid=\"{$c['comment_id']}\"" . ($nivel > 0 ? " style=\"--lv:$nivel\"" : '') . ">" . avatar((float)$c['aura'], $del ? '' : $n) . "<div class=\"pc\">";
    $tit = $dom !== '' ? h(t('Comentario federado: se escribió en %s', $dom)) : '';
    $nameHtml = $del ? h((string)$c['alias']) : ($href !== '' ? "<a href=\"" . h($href) . "\"$ext title=\"$tit\">" . h($n) . "</a>" : "<span title=\"$tit\">" . h($n) . "</span>");
    echo "<div class=\"l1\"><b>$nameHtml</b><span class=\"meta\">" . (!$del && !empty($c['f_bot']) ? " · bot" : "") . " · " . h(hace($c['created'])) . (!empty($c['edited_at']) && !$del ? " · " . t('editado') : "") . "</span></div>";
    if ($parent && !empty($c['root_id']) && ($reto || (int)$c['parent_id'] !== (int)$c['root_id'])) {
        $pn = display_name($parent, ghost_over_comment($parent['created']));
        echo "<div class=\"meta reto\">" . t('en respuesta a %s', h($pn)) . "</div>";
    } elseif (!$del && !empty($c['f_gone'])) echo "<div class=\"meta reto\">" . t('en respuesta a %s', '<i>' . h(t('Comentario original eliminado')) . '</i>') . "</div>";
    if ($del) echo "<p class=\"delmsg\"><i>" . h(t('Comentario original eliminado')) . "</i></p>";
    else {
        foreach (preg_split('/\R{2,}/u', trim((string)$c['content'])) ?: [] as $para) if (trim($para) !== '') echo '<p>' . nl2br(h(trim($para)), false) . '</p>';
        $m = json_decode((string)($c['f_media'] ?? ''), true);
        if (is_array($m)) {
            $out = [];
            foreach (['links' => '', 'images' => t('Imagen'), 'videos' => 'Vídeo'] as $k => $rot) foreach ((array)($m[$k] ?? []) as $it) {
                if (!is_array($it) || !preg_match('~^https://~i', (string)($it['url'] ?? ''))) continue;
                $txt = trim((string)($it['title'] ?? '')) ?: (string)(parse_url((string)$it['url'], PHP_URL_HOST) ?: $it['url']);
                $out[] = ($rot !== '' ? h($rot) . ': ' : '') . "<a href=\"" . h((string)$it['url']) . "\"$ext>" . h(mb_strimwidth($txt, 0, 80, '…')) . "</a>";
            }
            if ($out) echo "<p class=\"meta\">" . implode(' · ', $out) . "</p>";
        }
    }
    $acts = [];
    if ($can_reply && !$del && !empty($c['f_cross']) && ($c['f_rel'] ?? '') === 'activa') $acts[] = "<a class=\"replylink\" href=\"/hilo/{$c['story_id']}?" . (($hv = (string)($GLOBALS['DDD_HILO_V'] ?? '')) !== '' ? "v=$hv&amp;" : '') . "r={$c['comment_id']}#responder\" data-parent=\"{$c['comment_id']}\" data-parent-who=\"" . h($n) . "\">" . icon('reply') . "<span>" . t('Responder') . "</span></a>";
    if (!$del) $acts[] = "<a class=\"share\" href=\"" . h(abs_url("/hilo/{$c['story_id']}#c{$c['comment_id']}")) . "\" data-share data-copied=\"" . h(t('enlace copiado')) . "\" title=\"" . h(t('copiar el enlace a este comentario')) . "\">" . icon('share') . "<span>" . t('compartir') . "</span></a>";
    if (!$del && user()) $acts[] = "<a class=\"replink\" href=\"/reportar?id={$c['comment_id']}\" rel=\"nofollow\" title=\"" . t('avisar a los moderadores') . "\">" . t('reportar') . "</a>";
    if (is_mod() && !$del) $acts[] = "<a class=\"modlink\" href=\"/editar-comentario?id={$c['comment_id']}\">" . t('editar · eliminar') . "</a>";
    if ($acts) echo "<div class=\"actions\">" . implode('', $acts) . "</div>";
    echo "</div></article>";
}
function comment_block(array $c, bool $has_next = false, ?array $parent = null, bool $can_reply = false, bool $can_vote = false, int $nivel = 0, bool $reto = false): void {
    if (!empty($c['oncf'])) { comment_block_fed($c, $has_next, $parent, $can_reply, $nivel, $reto); return; }
    $revealed = ghost_over_comment($c['created']);
    $n = display_name($c, $revealed);
    $del = !empty($c['deleted']);
    $fold = !$del && ghost_folded($c['user_id'] ?? 0);   // comentario de alguien a quien he ghosteado: plegado (details), por si quiero leerlo
    $cls = 'post reply' . ($has_next ? ' has-next' : '') . (empty($c['root_id']) ? ' root' : ' child') . ($del ? ' deleted' : '') . ($fold ? ' ghosted' : '');
    echo "<article class=\"$cls\" id=\"c{$c['comment_id']}\" data-cid=\"{$c['comment_id']}\"" . ($nivel > 0 ? " style=\"--lv:$nivel\"" : '') . ">" . who_avatar($c, $revealed, (float)$c['aura'], $n) . "<div class=\"pc\">";
    $nameHtml = shown($c, $revealed) ? "<a href=\"/u/" . rawurlencode($c['login']) . "\">" . h($n) . "</a>" : h($n);
    echo "<div class=\"l1\"><b>$nameHtml</b>" . mod_real($c, $revealed) . "<span class=\"meta\"> · " . h(hace($c['created'])) . (!empty($c['edited_at']) && !$del ? " · " . t('editado') : "") . "</span></div>";
    if ($parent && !empty($c['root_id']) && ($reto || (int)$c['parent_id'] !== (int)$c['root_id'])) {
        $pn = display_name($parent, ghost_over_comment($parent['created']));
        echo "<div class=\"meta reto\">" . t('en respuesta a %s', h($pn)) . "</div>";
    }
    if ($fold) echo "<details class=\"gfold\"><summary>" . t('Comentario de alguien a quien has silenciado') . " · <a href=\"/perfil?tab=lectura#ghost\">" . t('deshacer') . "</a></summary>";
    if ($del) echo "<p class=\"delmsg\"><i>" . h(t(DDD_DELETED_TXT)) . "</i> · <a href=\"/normas\">" . t('normas') . "</a></p>";
    else {
        echo md_comentario_citable($c, $can_reply);   // **negrita**, *cursiva*, > cita, [texto](url) y parrafos; boton «citar» por parrafo (02/12/2026)
        if (!empty($c['image'])) echo "<a class=\"cimg\" href=\"/media/" . h($c['image']) . "\" target=\"_blank\" rel=\"noopener\"><img src=\"/media/" . h($c['image']) . "\" alt=\"\" loading=\"lazy\"></a>";   // imagen adjunta (migra-166): miniatura dentro de la sangria, a tamaño completo en otra pestaña
    }
    if ($fold) echo "</details>";
    $acts = [];
    if ($can_reply && !$del) $acts[] = "<a class=\"replylink\" href=\"/hilo/{$c['story_id']}?" . (($hv = (string)($GLOBALS['DDD_HILO_V'] ?? '')) !== '' ? "v=$hv&amp;" : '') . "r={$c['comment_id']}#responder\" data-parent=\"{$c['comment_id']}\" data-parent-who=\"" . h($n) . "\">" . icon('reply') . "<span>" . t('Responder') . "</span></a>";   // app/citar.js la convierte en «Respondiendo a…» sin recargar
    if (!$del && !is_mod() && can_edit_own_comment($c)) $acts[] = "<a class=\"modlink\" href=\"/editar-comentario?id={$c['comment_id']}\" title=\"" . t('puedes corregirlo durante %d min', (int)cfg('comment_edit_minutes', 10)) . "\">" . t('editar') . "</a>";
    if (!$del) $acts[] = "<a class=\"share\" href=\"" . h(abs_url("/hilo/{$c['story_id']}#c{$c['comment_id']}")) . "\" data-share data-copied=\"" . h(t('enlace copiado')) . "\" title=\"" . h(t('copiar el enlace a este comentario')) . "\">" . icon('share') . "<span>" . t('compartir') . "</span></a>";   // enlace directo al comentario (02/11/2026): con JS copia o abre el menu nativo
    if (!$del && user()) $acts[] = "<a class=\"replink\" href=\"/reportar?id={$c['comment_id']}\" rel=\"nofollow\" title=\"" . t('avisar a los moderadores') . "\">" . t('reportar') . "</a>";
    if (!$del && ($gl = ghost_link((int)($c['user_id'] ?? 0), $c['login'] ?? null, shown($c, $revealed))) !== '') $acts[] = $gl;   // solo con el nombre ya revelado
    if (is_mod() && !$del) $acts[] = "<a class=\"modlink\" href=\"/editar-comentario?id={$c['comment_id']}\">" . t('editar · eliminar') . "</a>";
    if ($acts || !$del) {
        echo "<div class=\"actions\">" . implode('', $acts);
        // sol / lagrima: el propio autor (y quien no puede votar) ve solo los contadores
        if (!$del) comment_vote_widget($c, $can_vote && user() && (int)$c['user_id'] !== (int)user()['user_id']);
        echo "</div>";
    }
    echo "</div></article>";
}

/** Cuadro de comentario. $parent = comentario al que responde (null = raiz). $prefill = texto ya puesto (cita de ?q=).
 *  $cites = filas de los comentarios citados (para los chips y los campos ocultos cites[]). */
function composer(int $story_id, ?array $parent = null, bool $has_next = false, string $prefill = '', array $cites = [], array $parts = []): void {
    $u = user();
    $cls = 'composer' . ($parent ? ' inreply' : '') . ($has_next ? ' has-next' : '');
    $conImg = function_exists('comment_image_can') && comment_image_can();   // imagen adjunta (migra-166): con cuenta y aura
    $vt = (string)($GLOBALS['DDD_HILO_V'] ?? '');   // vista por tiempo o por votos ('tiempo' | 'votos' | ''): se conserva al publicar y al cancelar
    $pn = $parent ? display_name($parent, ghost_over_comment((string)$parent['created'])) : '';
    echo "<form class=\"$cls\" id=\"responder\" method=\"post\" action=\"/comentar\"" . ($conImg ? ' enctype="multipart/form-data"' : '') . "><input type=\"hidden\" name=\"id\" value=\"$story_id\">";
    if ($vt !== '') echo "<input type=\"hidden\" name=\"v\" value=\"$vt\">";
    echo "<input type=\"hidden\" name=\"parent\" id=\"composer-parent-id\" value=\"" . ($parent ? (int)$parent['comment_id'] : '') . "\">";
    echo avatar($u ? (float)$u['aura'] : (float)cfg('aura_anon', 5), $u ? $u['login'] : '');
    echo "<div class=\"cbox\">";
    echo "<div class=\"meta replying\" id=\"composer-parent\"" . ($parent ? '' : ' hidden') . ">" . t('Respondiendo a') . " <b id=\"composer-parent-name\">" . h($pn) . "</b> · <a href=\"/hilo/$story_id" . ($vt !== '' ? "?v=$vt" : '') . "#responder\" id=\"composer-parent-x\">" . t('cancelar') . "</a></div>";
    // citas acumuladas (multicita): chips + un campo oculto por comentario citado
    echo "<div class=\"citebar\" id=\"composer-cites\"" . ($cites ? '' : ' hidden') . " data-one=\"" . h(t('%d cita')) . "\" data-many=\"" . h(t('%d citas')) . "\" data-quitar=\"" . h(t('quitar esta cita')) . "\"><span class=\"citecount\" id=\"composer-citecount\" aria-live=\"polite\">";
    echo $cites ? h(t(count($cites) === 1 ? '%d cita' : '%d citas', count($cites))) : '';
    echo "</span><span class=\"citechips\" id=\"composer-citechips\">";
    foreach ($cites as $cc) {
        $cn = display_name($cc, ghost_over_comment((string)$cc['created']));
        echo "<span class=\"citechip\" data-cite-chip=\"" . (int)$cc['comment_id'] . "\">" . h($cn) . "<button type=\"button\" class=\"x\" data-cite-off=\"" . (int)$cc['comment_id'] . "\" title=\"" . h(t('quitar esta cita')) . "\" aria-label=\"" . h(t('quitar esta cita')) . "\">×</button></span>";
        echo "<input type=\"hidden\" name=\"cites[]\" value=\"" . (int)$cc['comment_id'] . "\" data-cite-input=\"" . (int)$cc['comment_id']
            . "\" data-cite-p=\"" . (int)($cc['p'] ?? 0) . "\" data-cite-who=\"" . h($cn) . "\" data-cite-head=\"" . h(cita_cabecera($cc)) . "\" data-cite-block=\"" . h((string)($cc['block'] ?? '')) . "\">";
    }
    echo "</span></div>";
    $ph = $u ? t('Escribe como %s', (string)$u['login']) : t('Escribe como anónimo');   // sin velo en comentarios (20/10/2026): se firma con el nombre desde el principio
    echo "<textarea name=\"content\" maxlength=\"4000\" placeholder=\"" . h($ph) . "\" required" . (($parent || $prefill !== '') ? " autofocus" : "") . ">" . h($prefill) . "</textarea>";
    echo md_ayuda();
    // selector de @ (multicita): participantes del hilo, con búsqueda; los anónimos salen marcados «sin aviso»
    if ($parts) {
        echo "<div class=\"atpick\" id=\"composer-atpick\" hidden><input type=\"search\" id=\"composer-atsearch\" placeholder=\"" . h(t('Buscar')) . "\" aria-label=\"" . h(t('Buscar')) . "\" autocomplete=\"off\"><div class=\"atlist\" id=\"composer-atlist\">";
        foreach ($parts as $p) {
            $isAnon = !empty($p['anon']);
            $sub = $isAnon ? t('sin aviso') : (!empty($p['op']) ? t('autor del envío') : t((int)$p['n'] === 1 ? '%d comentario' : '%d comentarios', (int)$p['n']));
            echo "<button type=\"button\" class=\"atitem" . ($isAnon ? ' anon' : '') . "\" data-at=\"" . h((string)$p['login']) . "\"" . ($isAnon ? ' disabled' : '') . "><b>@" . h((string)$p['login']) . "</b><small>" . h($sub) . "</small></button>";
        }
        echo "</div><button type=\"button\" class=\"atclose\" id=\"composer-atclose\">" . t('cancelar') . "</button></div>";
    }
    if (!empty($_SESSION['flash_err'])) { echo "<p class=\"error\">" . h((string)$_SESSION['flash_err']) . "</p>"; unset($_SESSION['flash_err']); }
    echo "<div class=\"crow\">";
    if ($parts) echo "<button type=\"button\" class=\"atbtn\" id=\"composer-at\" aria-expanded=\"false\" aria-controls=\"composer-atpick\" title=\"" . h(t('Mencionar a alguien')) . "\" aria-label=\"" . h(t('Mencionar a alguien')) . "\">@</button>";
    if ($conImg) echo "<label class=\"cimgpick\" title=\"" . h(t('Adjuntar una imagen (JPG, PNG, WebP); se guarda reducida. También puedes pegarla con Ctrl+V o arrastrarla al cuadro.')) . "\" data-quitar=\"" . h(t('quitar la imagen')) . "\">" . icon('image') . "<span>" . t('Imagen') . "</span><input type=\"file\" name=\"photo\" accept=\"image/*\"></label>";
    echo "<button>" . ($parent ? t('Responder') : t('Comentar')) . "</button></div></div></form>";
}

/* ---- flujo de actividad: /procesos y el registro de cada envio (/hilo/N?v=registro, 18/11/2026) ----------------------------
 * Un evento = fila con kind (envio | comentario | voto | portada), story_id, ref, ts, user_id, alias, value, title, status,
 * revealed, sent_date, delta y txt (el SELECT de cada tipo esta en flujo_sql_envio). Quien envia, comenta o vota sale con su alias
 * Ghost del hilo hasta que pasa el plazo; despues, con su nombre. */
/** user_id => [login, avatar, aura] de los usuarios de una tanda de eventos (una consulta). */
function flujo_usuarios(PDO $pdo, array $ev): array {
    $ids = array_values(array_unique(array_filter(array_map(fn($e) => (int)$e['user_id'], $ev))));
    $U = [];
    if ($ids) foreach ($pdo->query("SELECT user_id, login, avatar, aura FROM users WHERE user_id IN (" . implode(',', $ids) . ")") as $r) $U[(int)$r['user_id']] = $r;
    return $U;
}
/** La fila de un evento. $TOPE: story_id => [publicador, n] de los envios que pasan del tope diario (solo /procesos).
 *  $enHilo: la fila se pinta dentro de su propio hilo, asi que no repite el titulo en votos, comentarios y portadas. */
function flujo_fila(PDO $pdo, array $e, array $U, array $TOPE = [], bool $enHilo = false): string {
    $sid = (int)$e['story_id'];
    $href = "/hilo/$sid";
    $title = "<a class=\"t\" href=\"$href\">" . titulo_html($e['title']) . "</a>";
    $u = $e['user_id'] ? ($U[(int)$e['user_id']] ?? null) : null;
    $aura = $u ? (float)$u['aura'] : (float)cfg('aura_anon', 5);
    $row = ['login' => $u['login'] ?? null, 'avatar' => $u['avatar'] ?? null];

    switch ($e['kind']) {
        case 'envio':
            $rev = (int)$e['revealed'] === 1 || ghost_over($e['sent_date']);
            $name = display_name(['login' => $row['login'], 'alias' => $e['alias']], $rev);
            $lead = who_avatar($row, $rev, $aura, $name);
            $txt = "<b>" . h($name) . "</b> " . t('envía') . " $title";
            if (isset($TOPE[$sid])) $txt .= " <span class=\"tope\" title=\"" . h(t('este publicador ha llegado al máximo diario de envíos')) . "\">" . h(t('%d hoy de %s', $TOPE[$sid][1], str_starts_with($TOPE[$sid][0], 'yt:') ? t('ese canal de YouTube') : $TOPE[$sid][0])) . "</span>";
            $ic = 'new'; break;
        case 'comentario':
            $rev = ghost_over_comment($e['ts']);
            $name = display_name(['login' => $row['login'], 'alias' => $e['alias']], $rev);
            $lead = who_avatar($row, $rev, $aura, $name);
            // el comentario (recortado) y, debajo, el hilo (11/10/2026; antes solo «comenta en <hilo>»); en su hilo, un «ver» que baja hasta el
            $frag = trim(preg_replace('/\s+/', ' ', (string)($e['txt'] ?? '')));
            $txt = "<b>" . h($name) . "</b>" . ($frag !== '' ? ": <span class=\"ctxt\">" . h(mb_strimwidth($frag, 0, 220, '…')) . "</span>" : ' ' . t('comenta'))
                 . ($enHilo ? " <small class=\"enhilo\"><a class=\"t\" href=\"$href#c{$e['ref']}\">" . t('ver') . "</a></small>"
                            : "<br><small class=\"enhilo\">" . t('en') . " <a class=\"t\" href=\"$href#c{$e['ref']}\">" . titulo_html($e['title']) . "</a></small>");
            $ic = 'reply'; break;
        case 'voto':
            $rev = ghost_over($e['ts']);
            $alias = $e['alias'] ?: alias_user($pdo, $sid, (int)$e['user_id']);   // voto anterior a los alias: se le asigna ahora
            $name = display_name(['login' => $row['login'], 'alias' => $alias], $rev);
            $lead = who_avatar($row, $rev, $aura, $name);
            $pos = (int)$e['value'] > 0;
            $txt = "<b>" . h($name) . "</b> " . t('vota') . " <span class=\"" . ($pos ? 'pos' : 'neg') . "\">" . ($pos ? '+1' : '−1') . "</span>" . ($enHilo ? '' : " " . t('a') . " $title");
            $ic = $pos ? 'up' : 'down'; break;
        default: // portada
            $lead = "<span class=\"av sys\">" . icon('home') . "</span>";
            $txt = ($enHilo ? '' : "$title ") . (isset(DDD_PORTADAS[(string)$e['value']]) ? t('llega a <b>%s</b>', t(DDD_PORTADAS[$e['value']])) : t('llega a <b>portada</b>')) . " <span class=\"delta\">δ " . number_format((float)$e['delta'], 1, ',', '') . "</span>";
            $ic = 'home';
    }
    return "<div class=\"fz k-{$e['kind']}\">$lead<div class=\"fzt\">$txt<span class=\"meta\"> · " . h(hace($e['ts'])) . "</span></div>" . icon($ic) . "</div>";
}
/** Todo lo que ha pasado con un envio, lo mas reciente arriba: [eventos de la pagina, total]. Mismos tipos y columnas que el flujo de
 *  /procesos, sin ventana de dias: el envio, sus comentarios visibles, sus votos y sus llegadas a portada. */
function flujo_de_envio(PDO $pdo, int $sid, int $page, int $per): array {
    $sql = "SELECT 'envio' AS kind, s.story_id, s.story_id AS ref, s.sent_date AS ts, s.user_id, s.author_alias AS alias, NULL AS value,
                   s.title, s.status, s.revealed, s.sent_date, s.delta, NULL AS txt
              FROM stories s WHERE s.story_id = :a
            UNION ALL
            SELECT 'comentario', c.story_id, c.comment_id, c.created, c.user_id, c.alias, NULL,
                   s.title, s.status, s.revealed, s.sent_date, s.delta, IF(c.deleted = 1, NULL, c.content)
              FROM comments c JOIN stories s ON s.story_id = c.story_id WHERE c.story_id = :b AND c.status = 'ok'
            UNION ALL
            SELECT 'voto', vt.story_id, vt.story_id, vt.created, vt.user_id, ta.alias, vt.value,
                   s.title, s.status, s.revealed, s.sent_date, s.delta, NULL
              FROM votes vt JOIN stories s ON s.story_id = vt.story_id
         LEFT JOIN thread_aliases ta ON ta.story_id = vt.story_id AND ta.user_id = vt.user_id WHERE vt.story_id = :c
            UNION ALL
            SELECT 'portada', p.story_id, p.id, p.created, NULL, NULL, p.portada,
                   s.title, s.status, s.revealed, s.sent_date, p.delta, NULL
              FROM promo_log p JOIN stories s ON s.story_id = p.story_id WHERE p.story_id = :d";
    $ids = [':a' => $sid, ':b' => $sid, ':c' => $sid, ':d' => $sid];
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM ($sql) x"); $cnt->execute($ids); $total = (int)$cnt->fetchColumn();
    $st = $pdo->prepare("$sql ORDER BY ts DESC, kind DESC, ref DESC LIMIT " . max(1, $per) . " OFFSET " . max(0, ($page - 1) * $per));
    $st->execute($ids);
    return [$st->fetchAll(), $total];
}
function paginate(string $base, int $page, int $total, ?int $per = null): void {
    $per = $per ?: (int)cfg('per_page', 20);
    $pages = max(1, (int)ceil($total / $per));
    if ($pages <= 1) { echo "<p class=\"end\">" . t('Esto es todo lo que hay ahora.') . "</p>"; return; }
    $sep = str_contains($base, '?') ? '&amp;' : '?';   // /procesos?v=votos&p=2
    echo "<nav class=\"pages\">";
    if ($page > 1)      echo "<a href=\"$base{$sep}p=" . ($page - 1) . "\">← " . t('anterior') . "</a>";
    echo "<span>$page / $pages</span>";
    if ($page < $pages) echo "<a href=\"$base{$sep}p=" . ($page + 1) . "\">" . t('siguiente') . " →</a>";
    echo "</nav>";
}
function page_num(): int { return max(1, (int)($_GET['p'] ?? 1)); }
function page_offset(int $page): int { return ($page - 1) * (int)cfg('per_page', 20); }

/** Descripcion corta de cada skin (perfil, /plantilla, comunidades). '' = la del sitio. */
function skin_descs(): array {
    return ['' => t('La del sitio (%s)', DDD_SKINS[cfg('skin_default', 'editorial')]),
        'editorial' => t('Editorial — limpia, aire de revista'), 'comunidad' => t('Comunidad — foro clásico: barras azules, mensajes con columna de autor, las respuestas por delante'), 'delta' => t('Delta — la identidad gráfica de Deltha, δ a la vista'), 'flujo' => t('Flujo — fotos al lado, más noticias en pantalla'), 'retro' => t('Retrocomputer — ordenador clásico, crema y verde, monoespaciada'), 'manga' => t('Manga — blanco y negro de página impresa, bordes gruesos'), 'punk' => t('Punk — fanzine fotocopiado: negro, fucsia, amarillo ácido'), 'popart' => t('Pop Art — revista gráfica de los sesenta: amarillo, rojo, bordes negros'), 'zen' => t('Zen — agua, flor y silencio; casi un lector'), 'orange' => t('Orange — guiño a Menéame: densa, naranja, votos grandes'), 'foro' => t('Foro — tarjetas sobre gris y pastillas de votos, comentarios y compartir'),
        'hyperpop' => t('Hyperpop / Y2K — nostalgia y futuro: brillante, irreverente, optimista'), 'neobrutal' => t('Neo-Brutal — directo, sin florituras: la información al grano'), 'stickerbomb' => t('Stickerbomb — tu Deltha, tu estilo: pegatinas, personalizable y único'), 'riso' => t('Riso / Zine — estética independiente: cultura en estado puro'), 'aero' => t('Frutiger Aero — optimismo tecnológico: un internet más limpio'), 'hud' => t('Game HUD — información en modo misión'), 'acid' => t('Acid Web — energía, contraste, actitud: para mentes inquietas'), 'pixel' => t('Pixel / 16-bit — espíritu gamer: clásico y atemporal'), 'dopamine' => t('Dopamine — color, energía y claridad: noticias que inspiran'), 'www1998' => t('WWW 1998 — la web antes de los algoritmos: pura esencia'), 'solarpunk' => t('Solarpunk — tecnología con propósito: un futuro más verde'),
        'galactica' => t('Galáctica — puente de mando: acero, ámbar y papel con las esquinas cortadas'), 'impresionismo' => t('Impresionismo — luz de tarde y pinceladas sueltas sobre el lienzo'),
        'grotesque' => t('Grotesque — agregador oscuro y denso, carbón y grotesca, la caja de votos al lado del titular'), 'phantom' => t('Phantom — tarjetas blancas sobre gris, azul eléctrico, miniatura al lado'), 'bw' => t('B/W — Editorial sin un solo color: fotos, avatares y laterales en blanco y negro'), 'surrealismo' => t('Surrealismo — cielo con nubes, cartas que flotan, marcos que se derriten y manzanas verdes'),
        'marino' => t('Marino — foro en azul marino: barra oscura, cabeceras celestes y titulares en azul tinta'), 'acero' => t('Acero — foro clásico de tablas: gris acero, barras azul pizarra y letra pequeña'), 'sendero' => t('Sendero — foro de la vieja escuela: azul, pestañas redondeadas y franjas color arena'), 'pildora' => t('Píldora — foro actual: cajas lavanda redondeadas, tinta oscura y botones naranja en píldora'),
        'brasa' => t('Brasa — foro carbón y naranja: barra oscura, tarjetas claras, titulares en negrita y botones en brasa'),
        'greyssue' => t('Greyssue — la Orange en gama de grises: carbón, plata y ceniza, sin un solo color'), 'greensue' => t('Greensue — la Orange en los verdes de Game HUD: botones verde terminal, paneles menta'), 'bluessue' => t('Bluessue — la Orange en azules: botones azul cobalto, paneles celeste'), 'betico' => t('Bético — verdiblanca: rayas verdes y blancas, votos en verde, para la afición'), 'heroica' => t('Heroica — pantalla de película de superhéroes: azul noche, rojo neón y cian, esquinas recortadas'), 'merengue' => t('Merengue — blanco impoluto, oro y una línea morada, para la afición'), 'cule' => t('Culé — rayas azulgrana y senyera, para la afición'), 'blanquiazul' => t('Blanquiazul — rayas azules y blancas, para la afición deportivista'), 'artbrut' => t('Art Brut — guarida de superhéroes adolescentes: papel, rotulador, rayos y garabatos sobre azul eléctrico'), 'johnsmith' => t('John Smith\'s Special — edición especial: menú en la barra superior (o en la columna, tú eliges), papel y tinta, titulares de periódico y el naranja de Orange')];
}
/** Enlaces «ver antes de elegir»: cada plantilla con ?skin= (solo esa pagina, no se guarda). */
function skin_preview_links(): string {
    $a = [];
    foreach (DDD_SKINS as $k => $v) $a[] = "<a href=\"/?skin=$k\">" . h($v) . "</a>";
    return implode(' · ', $a);
}

/** Selector de skin de una comunidad ('' = ninguna: cada cual ve la suya). Lo usan comunidades.php y comunidad.php. */
function skin_select(string $cur): string {
    $h = "<label>" . t('Skin de la comunidad') . "</label><select name=\"skin\"><option value=\"\">" . t('Ninguna: cada cual ve la suya') . "</option>";
    foreach (DDD_SKINS as $k => $v) $h .= "<option value=\"$k\"" . ($cur === $k ? ' selected' : '') . ">" . h($v) . "</option>";
    return $h . "</select><small class=\"hint\">" . t('Se aplica a la página de la comunidad y a sus hilos, por encima de la skin de cada usuario. Para verlas: ') . skin_preview_links() . "</small>";
}

/** «Compartir»: enlace absoluto al hilo. Con JS (/app/share.js) copia el enlace al portapapeles o abre el menu nativo de compartir; sin JS, lleva al hilo. */
function share_link(array $s): string {
    $url = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/hilo/' . (int)$s['story_id'];
    return "<a class=\"share\" href=\"" . h($url) . "\" data-share data-title=\"" . h(titulo_plano($s['title'])) . "\" data-copied=\"" . h(t('enlace copiado')) . "\" title=\"" . h(t('copiar el enlace')) . "\">" . icon('share') . "<span>" . t('compartir') . "</span></a>";
}

/* ---- favoritos --------------------------------------------------- */
/** Ids de los envios guardados por el usuario actual (una consulta por pagina, cacheada). */
function fav_ids(): array {
    static $ids = null; global $pdo;
    if ($ids !== null) return $ids;
    $ids = [];
    if (user()) {
        try { $st = $pdo->prepare("SELECT story_id FROM favorites WHERE user_id = ?"); $st->execute([user()['user_id']]); $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)); }
        catch (Throwable $e) { /* tabla aun sin crear */ }
    }
    return $ids;
}
function is_fav(int $story_id): bool { return in_array($story_id, fav_ids(), true); }

/** Boton «guardar» / «guardado» (favoritos), solo para registrados; sin JS: un POST a /favorito que vuelve a la misma pagina. */
function fav_link(array $s): string {
    if (!user()) return '';
    $id = (int)$s['story_id'];
    $on = is_fav($id);
    return "<form class=\"fav" . ($on ? ' on' : '') . "\" method=\"post\" action=\"/favorito\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"act\" value=\"" . ($on ? 'quitar' : 'guardar') . "\">"
         . "<button title=\"" . h($on ? t('quitar de favoritos') : t('guardar en favoritos')) . "\" aria-label=\"" . h($on ? t('quitar de favoritos') : t('guardar en favoritos')) . "\">" . icon('fav') . "<span>" . ($on ? t('guardado') : t('guardar')) . "</span></button></form>";
}

/** Pestañas del perfil propio (perfil.php, favoritos.php): datos, envios guardados y «Mis fuentes» (/mis-fuentes, que ya es pagina propia). */
function profile_tabs(string $on): void {
    global $pdo;
    // una pestaña por formulario (27/11/2026): identidad y acceso, aspecto, lectura, y las dos listas
    $tabs = ['perfil' => ['/perfil', t('Mi perfil')], 'aspecto' => ['/perfil?tab=aspecto', t('Aspecto')], 'lectura' => ['/perfil?tab=lectura', t('Lectura')], 'sanciones' => ['/perfil?tab=sanciones', t('Sanciones')], 'favoritos' => ['/favoritos', t('Favoritos')]];
    require_once __DIR__ . '/fuentes.php';
    if (fuentes_on() && fuentes_tipos($pdo)) $tabs['fuentes'] = ['/perfil?tab=fuentes', t('Mi selección')];   // dentro del perfil (28/11/2026)
    echo "<nav class=\"sub\">";
    foreach ($tabs as $k => [$href, $label]) echo "<a href=\"$href\"" . ($k === $on ? ' class="on"' : '') . ">" . h($label) . "</a>";
    echo "</nav>";
}

// ---- marcas de los articulos (Originales): un Markdown minimo, sin HTML ----
// **negrita**  *cursiva*  > cita (parrafo que empieza por >)  [texto](https://enlace)
// Se aplica sobre el texto ya escapado con h(), asi que ninguna etiqueta del autor llega al HTML.
function md_inline(string $t): string {   // $t ya escapado
    $t = preg_replace_callback('~\[([^\[\]]{1,200})\]\((https?://[^\s()<>]+)\)~u', fn($m) => '<a href="' . $m[2] . '" rel="noopener nofollow">' . $m[1] . '</a>', $t);
    $t = preg_replace('~\*\*(?=\S)(.+?)(?<=\S)\*\*~su', '<b>$1</b>', $t);
    $t = preg_replace('~(?<![\w*])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\w*])~u', '<i>$1</i>', $t);
    return $t;
}
/** Bloques con las mismas marcas que los articulos: parrafos por linea en blanco y citas (>). $inline recibe cada bloque. */
function md_bloques(string $content, callable $inline): string {
    $out = '';
    foreach (preg_split('/\R{2,}/', trim($content)) as $para) {
        $para = trim($para);
        if ($para === '') continue;
        if (preg_match('/^>\s?/u', $para)) {
            $para = preg_replace('/^>\s?/mu', '', $para);
            $out .= '<blockquote class="cita">' . $inline(trim($para)) . '</blockquote>';
        } else $out .= '<p>' . $inline($para) . '</p>';
    }
    return $out;
}
/** Una linea de comentario ya formateada (mismas marcas que md_comentario()). */
function md_comentario_inline(string $t): string {
    return saltos(enlaces(function_exists('nicks_format') ? nicks_format(md_inline(h($t))) : md_inline(h($t))));
}
/** Texto de un comentario (hilo, foro, comunidad o mensaje privado): parrafos y citas, con **negrita**, *cursiva*, [texto](url), @nick y URLs. */
function md_comentario(string $content): string {
    return md_bloques($content, fn(string $t): string => md_comentario_inline($t));
}
/** Bloques del texto de un comentario, en el mismo orden en que se pintan (1..n). 'raw' sin los > de una cita del propio autor. */
function comentario_bloques(string $content): array {
    $out = [];
    foreach (preg_split('/\R{2,}/', trim($content)) as $para) {
        $para = trim($para);
        if ($para === '') continue;
        $quote = (bool)preg_match('/^>\s?/u', $para);
        $out[] = ['raw' => $quote ? trim(preg_replace('/^>\s?/mu', '', $para)) : $para, 'quote' => $quote];
    }
    return $out;
}
/** Cabecera de una cita (multicita, 02/12/2026): «@Ana escribió:» o «Ana-Lugo escribió:» (anonimo o velado, sin @). */
function cita_cabecera(array $c): string {
    $rev = ghost_over_comment((string)($c['created'] ?? ''));
    $who = display_name($c, $rev);
    return t('%s escribió:', (shown($c, $rev) && !empty($c['login'])) ? '@' . $c['login'] : $who);
}
/** Bloque de cita listo para el cuadro de texto (lineas con >), a partir del parrafo $p (1..n) del comentario $c. */
function cita_bloque(array $c, int $p, int $max = 1000): string {
    $bs = comentario_bloques((string)($c['content'] ?? ''));
    if (!isset($bs[$p - 1]) || $bs[$p - 1]['quote']) return '';   // una cita no se vuelve a citar (03/12/2026)
    $raw = $bs[$p - 1]['raw'];
    if (mb_strlen($raw) > $max) $raw = mb_substr($raw, 0, $max) . '…';
    $lineas = [];
    foreach (preg_split('/\R/', $raw) as $l) $lineas[] = '> ' . rtrim($l);
    return '> ' . cita_cabecera($c) . "\n" . implode("\n", $lineas) . "\n\n";
}
/** Boton «citar» de un parrafo (multicita). El mismo HTML en los comentarios y en el Chat: app/citar.js lo intercepta
 *  y, sin JS, el enlace ?q=ID&p=N recarga con la cita puesta. data-cite es el id del comentario o del mensaje. */
function cita_boton(string $href, int $id, int $p, string $who, string $head, string $raw, string $marca = 'Citar este párrafo'): string {
    return '<a class="citebtn" href="' . h($href) . '" data-cite="' . $id . '" data-p="' . $p
        . '" data-who="' . h($who) . '" data-head="' . h($head) . '" data-txt="' . h($raw) . '"'
        . ' title="' . h(t($marca)) . '" aria-label="' . h(t($marca)) . '">' . icon('cite') . '</a>';
}
/** Comentario con un boton «citar» por parrafo (multicita). */
function md_comentario_citable(array $c, bool $citable = true): string {
    $out = ''; $i = 0;
    $rev = ghost_over_comment((string)$c['created']);
    $who = display_name($c, $rev);
    $head = cita_cabecera($c);
    $vt = (string)($GLOBALS['DDD_HILO_V'] ?? '');   // sin JS, la cita conserva la vista por tiempo/votos
    foreach (comentario_bloques((string)$c['content']) as $b) {
        $i++;
        $btn = '';
        if ($citable && !$b['quote']) {   // un párrafo que ya es una cita no se vuelve a citar (03/12/2026)
            $href = '/hilo/' . (int)$c['story_id'] . '?' . ($vt !== '' ? 'v=' . rawurlencode($vt) . '&' : '') . 'q=' . (int)$c['comment_id'] . '&p=' . $i . '#responder';
            $btn = cita_boton($href, (int)$c['comment_id'], $i, $who, $head, mb_strimwidth($b['raw'], 0, 1000, '…'));
        }
        $out .= ($b['quote'] ? '<blockquote class="cita">' : '<p>') . md_comentario_inline($b['raw']) . $btn . ($b['quote'] ? '</blockquote>' : '</p>');
    }
    return $out;
}
function md_articulo(string $content): string {   // parrafos separados por linea en blanco; cada uno .lead.para (o cita)
    $out = '';
    $nick = fn(string $h): string => function_exists('nicks_format') ? nicks_format($h) : $h;   // @nick → perfil, como en los comentarios (25/10/2026)
    foreach (preg_split('/\R{2,}/', trim($content)) as $para) {
        $para = trim($para);
        if ($para === '') continue;
        if (preg_match('/^>\s?/u', $para)) {
            $para = preg_replace('/^>\s?/mu', '', $para);
            $out .= "<blockquote class=\"lead para cita\">" . saltos($nick(md_inline(h(trim($para))))) . "</blockquote>";
        } else $out .= "<p class=\"lead para\">" . saltos($nick(md_inline(h($para)))) . "</p>";
    }
    return $out;
}
function md_plano(string $content): string {   // texto sin marcas: extractos de listas, Open Graph, RSS
    $t = preg_replace('~\[([^\[\]]{1,200})\]\((https?://[^\s()<>]+)\)~u', '$1', $content);
    $t = preg_replace('~\*\*(?=\S)(.+?)(?<=\S)\*\*~su', '$1', $t);
    $t = preg_replace('~(?<![\w*])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\w*])~u', '$1', $t);
    return preg_replace('/^>\s?/mu', '', $t);
}

