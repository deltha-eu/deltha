<?php
/** Buscador del perfil (/u/<login>, 10/12/2026): todo lo que ha escrito una persona, sin límite de antigüedad —envíos
 *  (radar, portadas, foros, comunidades y artículos), comentarios en hilos, comentarios en hilos de Usenet y mensajes del
 *  Chat—. Los privados **no** entran aquí: se buscan en `/mensajes`, donde solo los ve su dueño (10/12/2026).
 *
 *  Se monta una UNION de (tipo, id, fecha…) y se pagina sobre ella, como en /mi-contenido; después se piden las filas
 *  enteras de la página para dibujarlas con lo de siempre (`story_post()` y `buscar_pinta_comentario()`). Las piezas de
 *  texto son las de `lib/buscar.php`: FULLTEXT donde lo hay (stories, comments) y LIKE en el resto (chat, usenet_comments),
 *  siempre filtrando primero por `user_id`, que es lo que acota el trabajo.
 *
 *  Las reglas de la casa, iguales que en las pestañas del perfil: lo que aún no se ha revelado (ghost_minutes) y lo
 *  retirado solo lo ve su dueño, y Usenet solo entra si quien mira puede verlo (`usenet_on` o admin). Además (11/12/2026):
 *  los hilos y comentarios de los foros de aura mínima solo salen para quien puede entrar en ellos (`foros_cerrados_sql()`),
 *  y los mensajes del Chat de otra persona, solo para registrados con más aura que `perfil_busca_chat_aura` (migra-234). */

require_once __DIR__ . '/buscar.php';   // trocear la consulta, MATCH/LIKE, resaltado y extracto

/** La caja del buscador, debajo de las pestañas del perfil. */
function perfil_busca_form(string $base, bool $own, string $login, string $q): void {
    echo "<form class=\"buscar\" action=\"" . h($base) . "\" method=\"get\" role=\"search\">";
    echo "<input type=\"search\" name=\"q\" value=\"" . h($q) . "\" placeholder=\""
       . h($own ? t('Buscar en lo que has escrito') : t('Buscar en lo que ha escrito %s', $login))
       . "\" aria-label=\"" . t('Buscar') . "\" maxlength=\"80\">";
    echo "<button type=\"submit\" aria-label=\"" . t('Buscar') . "\">" . icon('search') . "</button></form>";
}

/** ¿Entran los mensajes del Chat en la búsqueda de este perfil? El dueño, moderadores y admin, siempre; los demás, solo
 *  registrados con más aura que perfil_busca_chat_aura (10; migra-234). Sin sesión, nunca. */
function perfil_busca_chat(bool $own): bool {
    if ($own || is_mod()) return true;
    $u = user();
    return $u && (float)($u['aura'] ?? 0) > (float)cfg('perfil_busca_chat_aura', 10);
}

/** Resultados de la búsqueda en el perfil, paginados. */
function perfil_busca(PDO $pdo, int $uid, bool $own, string $q, string $base): void {
    $T = buscar_terminos($q);
    if (mb_strlen(implode('', $T['all'])) < BUSCAR_MIN) {
        echo "<p class=\"end\">" . t('Escribe al menos %d letras.', BUSCAR_MIN) . "</p>";
        return;
    }
    $gm = max(0, (int)cfg('ghost_minutes', 30));
    $partes = []; $args = [];

    // envíos: lo del radar y las portadas y los hilos de foros y comunidades (todo son `stories`)
    [$w, $p] = buscar_where($T, 's.title, s.content', ['s.title', 's.content']);
    $vis = $own ? "s.status NOT IN ('rejected','discard')"
                : "s.status NOT IN ('rejected','discard') AND (s.revealed = 1 OR s.sent_date <= NOW() - INTERVAL $gm MINUTE)";
    $fc = foros_cerrados_sql();   // fuera los hilos de los foros que quien mira no puede ver (aura mínima), como en /buscar (11/12/2026)
    $partes[] = "SELECT 'e' AS tipo, s.story_id AS id, s.sent_date AS fecha, s.title AS titulo, s.content AS texto, 0 AS ref, '' AS extra
                 FROM stories s WHERE s.user_id = ? AND $vis$fc AND $w";
    $args[] = $uid; foreach ($p as $x) $args[] = $x;

    // comentarios en hilos (los de foros y comunidades cuelgan de su hilo, igual que los de las noticias)
    [$w, $p] = buscar_where($T, 'c.content', ['c.content']);
    $vis = "c.status = 'ok'" . ($own ? '' : " AND c.created <= NOW() - INTERVAL $gm MINUTE") . " AND s.status NOT IN ('pending_mod','rejected','discard')";
    $partes[] = "SELECT 'c' AS tipo, c.comment_id AS id, c.created AS fecha, s.title AS titulo, c.content AS texto, s.story_id AS ref, '' AS extra
                 FROM comments c JOIN stories s ON s.story_id = c.story_id WHERE c.user_id = ? AND $vis$fc AND $w";
    $args[] = $uid; foreach ($p as $x) $args[] = $x;

    // comentarios en hilos de Usenet (migra-212), solo para quien puede ver /usenet
    if ((string)cfg('usenet_on', '0') === '1' || is_admin()) {
        [$w, $p] = buscar_like($T, ['uc.content']);
        $partes[] = "SELECT 'u' AS tipo, uc.ucomment_id AS id, uc.created AS fecha, COALESCE(m.subject, '') AS titulo, uc.content AS texto, uc.root_id AS ref, COALESCE(g.name, '') AS extra
                     FROM usenet_comments uc LEFT JOIN usenet_msgs m ON m.msg_id = uc.root_id LEFT JOIN usenet_groups g ON g.group_id = uc.group_id
                     WHERE uc.user_id = ? AND uc.status = 'ok' AND $w";
        $args[] = $uid; foreach ($p as $x) $args[] = $x;
    }

    // mensajes del Chat (los borrados dejan de contar cuando caduca su aviso, como en /chat). Los de otra persona solo los
    // busca un registrado con más aura que perfil_busca_chat_aura (10; migra-234, 11/12/2026, pedido por Ángel): el Chat es
    // público, pero listarlo por persona y sin límite de antigüedad no es para cualquiera que pase. Dueño, mods y admin, siempre.
    if (perfil_busca_chat($own)) {
        [$w, $p] = buscar_like($T, ['ch.content']);
        $min = (int)cfg('chat_deleted_minutes', 30);
        $vis = "ch.status = 'ok'" . ($min > 0 ? " AND (ch.deleted = 0 OR ch.deleted_at IS NULL OR ch.deleted_at > NOW() - INTERVAL $min MINUTE)" : '');
        $partes[] = "SELECT 'h' AS tipo, ch.msg_id AS id, ch.created AS fecha, '' AS titulo, ch.content AS texto, 0 AS ref, '' AS extra
                     FROM chat ch WHERE ch.user_id = ? AND $vis AND $w";
        $args[] = $uid; foreach ($p as $x) $args[] = $x;
    }

    $per = max(1, (int)cfg('per_page', 20)); $page = page_num();
    $union = implode(' UNION ALL ', $partes);
    $st = $pdo->prepare("SELECT COUNT(*) FROM ($union) x"); $st->execute($args);
    $total = (int)$st->fetchColumn();
    if ($total === 0) { echo "<p class=\"end\">" . t('Nada encontrado para «%s».', h($q)) . "</p>"; return; }
    echo "<p class=\"notice\">" . h(t('%d resultados', $total)) . " · «" . h($q) . "»</p>";

    $st = $pdo->prepare("SELECT * FROM ($union) x ORDER BY fecha DESC, id DESC LIMIT ? OFFSET ?");
    $i = 1; foreach ($args as $a) $st->bindValue($i++, $a);
    $st->bindValue($i++, $per, PDO::PARAM_INT); $st->bindValue($i, ($page - 1) * $per, PDO::PARAM_INT);
    $st->execute(); $filas = $st->fetchAll();

    // filas enteras de la página, para los dibujos de siempre
    $eIds = []; $cIds = [];
    foreach ($filas as $r) { if ($r['tipo'] === 'e') $eIds[] = (int)$r['id']; elseif ($r['tipo'] === 'c') $cIds[] = (int)$r['id']; }
    $stories = []; $coms = [];
    if ($eIds) {
        $in = implode(',', $eIds);
        foreach ($pdo->query(story_query_base() . " WHERE s.story_id IN ($in)") as $s) $stories[(int)$s['story_id']] = $s;
    }
    if ($cIds) {
        $in = implode(',', $cIds);
        $q2 = $pdo->query("SELECT c.*, u.login, u.avatar, u.aura, s.title AS story_title
                           FROM comments c LEFT JOIN users u ON u.user_id = c.user_id JOIN stories s ON s.story_id = c.story_id
                           WHERE c.comment_id IN ($in)");
        foreach ($q2 as $c) $coms[(int)$c['comment_id']] = $c;
    }

    echo "<div class=\"ucoms\">";
    foreach ($filas as $r) {
        $id = (int)$r['id'];
        if ($r['tipo'] === 'e' && isset($stories[$id])) { story_post($pdo, $stories[$id], 'compact'); continue; }
        if ($r['tipo'] === 'c' && isset($coms[$id])) { buscar_pinta_comentario($coms[$id], $T); continue; }
        // Usenet y Chat: la misma fila que un comentario encontrado, sin avatar (es el mismo autor en todas)
        $tipo = t('Comentario en Usenet'); $donde = (string)$r['extra'];
        if ((string)$r['titulo'] !== '') $donde .= ' · ' . mb_strimwidth((string)$r['titulo'], 0, 70, '…');
        $href = '/usenet?g=' . rawurlencode((string)$r['extra']) . '&h=' . (int)$r['ref'] . '#uc' . $id;
        if ($r['tipo'] === 'h') { $tipo = t('Mensaje del Chat'); $donde = t('Chat'); $href = '/chat?m=' . $id . '#m' . $id; }
        echo "<div class=\"ucom\"><article class=\"post reply root found\"><div class=\"pc\">";
        echo "<div class=\"l1\"><b>" . h($tipo) . "</b><span class=\"meta\"> · " . h(hace((string)$r['fecha'])) . "</span></div>";
        echo "<p>" . buscar_extracto((string)$r['texto'], $T) . "</p>";
        echo "<div class=\"actions\"><a href=\"" . h($href) . "\">" . icon('link') . "<span>" . h($donde) . "</span></a></div></div></article></div>";
    }
    echo "</div>";
    paginate($base . '?q=' . rawurlencode($q), $page, $total);
}
