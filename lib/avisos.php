<?php
/** lib/avisos.php — avisos (la campanita): una sola tabla, `notifications`, y una sola burbuja con el numero de no leidos
 *  delante del avatar (cabecera en movil, rail en escritorio). Tipos:
 *    mention_comment  alguien escribe @tunick en un comentario      → /hilo/S#cN
 *    mention_story    alguien escribe @tunick en un hilo de foro     → /hilo/S          (migra-169, 25/10/2026)
 *    reply_comment    alguien responde a un comentario tuyo         → /hilo/S#cN
 *    reply_story      alguien comenta un envío tuyo                 → /hilo/S#cN       (migra-228, 07/12/2026)
 *    thread_comment   alguien comenta en un hilo que sigues          → /hilo/S#cN       (migra-192, 11/11/2026)
 *    mod_message      otro moderador escribe en la conversación de un
 *                     elemento pendiente de /moderacion               → ventana de la charla (migra-195, 12/11/2026)
 *    mention_chat     alguien escribe @tunick en el Chat            → /chat?m=N#mN
 *    reply_chat       alguien cita (#N) un mensaje tuyo del Chat    → /chat?m=N#mN
 *    dm               alguien te manda un privado                   → /mensajes?u=nick
 *    sanction         te han impuesto una sancion (migra-239)      → /sanciones#sN
 *    appeal_response  han resuelto tu apelacion (migra-239)        → /sanciones#sN
 *    appeal_new       alguien ha apelado una sancion (staff)       → /moderacion?t=apelaciones&id=N
 *    appeal_message   mensaje en el debate de una apelacion (staff)→ /moderacion?t=apelaciones&id=N
 *  Se enganchan donde se guarda cada cosa (comentar.php, editar-comentario.php, chat.php, mensajes.php). En la fila se guarda
 *  el tipo y el id del origen (no la URL, que se construye al pintar) y un trozo del texto de entonces. La lista (/avisos)
 *  es el historico: nada se borra, solo cambia read_at. Un aviso pasa a leido al pulsarlo (o con «marcar todo como leido»);
 *  los privados, ademas, al abrir la conversacion; los de un hilo (menciones, respuestas, comentarios nuevos), al abrir el hilo
 *  (28/12/2026: antes, con dos avisos del mismo hilo, entrar por uno dejaba el otro sin leer). Los privados seguidos de la misma persona se agrupan en un aviso
 *  mientras este sin leer; leido, el siguiente crea aviso nuevo.
 *  En los comentarios el que avisa firma con su alias del hilo (Ghost): el aviso guarda ese alias y solo enseña el nick
 *  cuando ya han pasado los ghost_minutes del comentario, igual que el hilo. sql/migra-068-avisos.sql */
declare(strict_types=1);

const DDD_NICK_RE = '/(?<![\w@])@([A-Za-z0-9_\-]{3,32})\b/';

/** Avisos activos (config.notif_enabled y tabla creada). */
function avisos_on(): bool {
    static $on = null; global $pdo;
    if ($on !== null) return $on;
    if ((string)cfg('notif_enabled', '1') !== '1') return $on = false;
    try { $pdo->query("SELECT 1 FROM notifications LIMIT 1"); return $on = true; } catch (Throwable $e) { return $on = false; }
}

/** Nicks mencionados con @ en un texto, en minusculas y sin repetir (misma regla que el Chat y que los nicks al registrarse). */
function avisos_nicks(string $text): array {
    preg_match_all(DDD_NICK_RE, $text, $m);
    return array_values(array_unique(array_map('strtolower', $m[1])));
}
/** De una lista de nicks (minusculas) a los usuarios que existen: [nick_min => ['user_id' => n, 'login' => 'Nick']]. */
function avisos_users_by_nick(PDO $pdo, array $nicks): array {
    if (!$nicks) return [];
    $q = $pdo->prepare("SELECT user_id, login FROM users WHERE LOWER(login) IN (" . implode(',', array_fill(0, count($nicks), '?')) . ")");
    $q->execute(array_values($nicks));
    $out = [];
    foreach ($q->fetchAll() as $r) $out[strtolower($r['login'])] = ['user_id' => (int)$r['user_id'], 'login' => $r['login']];
    return $out;
}
function aviso_snippet(string $text): string { return mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $text)), 0, 80, '…'); }
/** Solo lo que escribe el autor: fuera las lineas de cita (empiezan por >). Asi un @nick dentro de una cita no avisa
 *  y el trozo del aviso no empieza por el texto citado (multicita, 02/12/2026). */
function avisos_propio(string $text): string {
    return trim(preg_replace('/^>.*(?:\R|$)/mu', '', $text));
}

/** Inserta un aviso. Nunca lanza: si algo falla, la accion original (comentar, escribir) no se resiente. */
function aviso_insert(PDO $pdo, int $to, ?int $from, string $fromName, string $kind, int $ref, ?int $story, string $text): void {
    if (!avisos_on() || $to <= 0 || ($from !== null && $from === $to)) return;
    if (ghost_pair($pdo, $from, $to)) return;   // ghosteo entre ambos (en cualquier sentido): no se avisan (lib/ghost.php)
    try {
        $pdo->prepare("INSERT INTO notifications (user_id, from_id, from_name, kind, ref_id, story_id, snippet) VALUES (?,?,?,?,?,?,?)")
            ->execute([$to, $from, mb_substr($fromName, 0, 64), $kind, $ref, $story, aviso_snippet($text)]);
    } catch (Throwable $e) { error_log('aviso: ' . $e->getMessage()); }
}

/** Comentario nuevo: avisa a los @mencionados, si responde a un comentario de un registrado a su autor (una vez, aunque
 *  tambien lo mencione) y a quienes siguen el hilo (migra-192), salvo los que ya se llevaron la mencion o la respuesta.
 *  $c = fila del comentario (comment_id, story_id, user_id, alias, content, parent_id); $parent = fila del comentario padre o null;
 *  $skip = nicks (minusculas) ya avisados en una version anterior del texto (edicion); $followers = false al editar (no es un comentario nuevo). */
function avisos_comment(PDO $pdo, array $c, ?array $parent = null, array $skip = [], bool $followers = true): void {
    if (!avisos_on()) return;
    $from = !empty($c['user_id']) ? (int)$c['user_id'] : null;
    $name = (string)$c['alias'];   // el alias del hilo: el nick solo se enseña cuando el hilo tambien lo revela
    $propio = avisos_propio((string)$c['content']);   // lo citado no avisa: solo el texto propio
    $done = [];
    foreach (avisos_users_by_nick($pdo, array_diff(avisos_nicks($propio), $skip)) as $u) {
        aviso_insert($pdo, $u['user_id'], $from, $name, 'mention_comment', (int)$c['comment_id'], (int)$c['story_id'], $propio);
        $done[$u['user_id']] = true;
    }
    if ($parent && !empty($parent['user_id']) && !isset($done[(int)$parent['user_id']])) {
        aviso_insert($pdo, (int)$parent['user_id'], $from, $name, 'reply_comment', (int)$c['comment_id'], (int)$c['story_id'], $propio);
        $done[(int)$parent['user_id']] = true;
    }
    // comentario directo a un envío (no es respuesta a otro comentario): aviso a su autor (migra-228, 07/12/2026, pedido por Ángel).
    // Solo al publicarlo ($followers = false es una edición). Si además sigue el hilo, se lleva este aviso y no el de «hilo que sigues».
    if ($followers && !$parent && empty($c['parent_id'])) {
        try {
            $q = $pdo->prepare("SELECT user_id FROM stories WHERE story_id = ?"); $q->execute([(int)$c['story_id']]);
            $autor = (int)$q->fetchColumn();
        } catch (Throwable $e) { $autor = 0; }
        if ($autor > 0 && !isset($done[$autor])) {
            aviso_insert($pdo, $autor, $from, $name, 'reply_story', (int)$c['comment_id'], (int)$c['story_id'], $propio);
            $done[$autor] = true;
        }
    }
    if ($followers) avisos_thread($pdo, (int)$c['story_id'], $from, $name, (int)$c['comment_id'], $propio, $done);
}
/** Hilo seguido (migra-192): un aviso por cada persona que lo sigue, sin repetir a quien ya se avisó por mención o respuesta.
 *  Se llama solo al publicar un comentario nuevo (no al editarlo). */
function avisos_thread(PDO $pdo, int $sid, ?int $from, string $name, int $cid, string $content, array $skip = []): void {
    if (!avisos_on() || $sid <= 0 || !function_exists('hilo_seguidores')) return;
    foreach (hilo_seguidores($pdo, $sid) as $uid) {
        if (isset($skip[$uid])) continue;
        aviso_insert($pdo, $uid, $from, $name, 'thread_comment', $cid, $sid, $content);
    }
}
/** Hilo de foro nuevo o editado (migra-169): avisa a los @mencionados en el texto. $who = alias del autor en el hilo;
 *  $skip = nicks (minusculas) ya avisados por una version anterior del texto (edicion). */
function avisos_story(PDO $pdo, int $sid, ?int $uid, string $who, string $content, array $skip = []): void {
    if (!avisos_on()) return;
    foreach (avisos_users_by_nick($pdo, array_diff(avisos_nicks($content), $skip)) as $u) {
        aviso_insert($pdo, $u['user_id'], $uid, $who, 'mention_story', $sid, $sid, $content);
    }
}
/** Mensaje nuevo del Chat: @mencionados y, si cita #N de un registrado, su autor. $who = nick o alias anonimo de quien escribe. */
function avisos_chat(PDO $pdo, int $mid, ?int $uid, string $who, string $content, ?int $replyTo): void {
    if (!avisos_on()) return;
    $propio = avisos_propio($content);   // lo citado no avisa
    $done = [];
    foreach (avisos_users_by_nick($pdo, avisos_nicks($propio)) as $u) {
        aviso_insert($pdo, $u['user_id'], $uid, $who, 'mention_chat', $mid, null, $propio);
        $done[$u['user_id']] = true;
    }
    if ($replyTo) {
        $q = $pdo->prepare("SELECT user_id FROM chat WHERE msg_id = ?"); $q->execute([$replyTo]);
        $to = (int)$q->fetchColumn();
        if ($to && !isset($done[$to])) aviso_insert($pdo, $to, $uid, $who, 'reply_chat', $mid, null, $propio);
    }
}
/** Privado nuevo: un aviso por persona mientras no se lea (se actualiza con el ultimo mensaje); leido, el siguiente crea otro. */
function aviso_dm(PDO $pdo, int $from, string $fromLogin, int $to, int $msgId, string $content): void {
    if (!avisos_on()) return;
    try {
        $st = $pdo->prepare("UPDATE notifications SET ref_id = ?, snippet = ?, created = NOW() WHERE user_id = ? AND from_id = ? AND kind = 'dm' AND read_at IS NULL");
        $st->execute([$msgId, aviso_snippet($content), $to, $from]);
        if ($st->rowCount() === 0) aviso_insert($pdo, $to, $from, $fromLogin, 'dm', $msgId, null, $content);
    } catch (Throwable $e) { error_log('aviso dm: ' . $e->getMessage()); }
}
/** Al abrir un hilo, los avisos de ese hilo quedan leidos: ya se ha visto lo que anunciaban, se haya entrado por uno de
 *  ellos o por cualquier otro sitio. Solo los que apuntan al hilo o a sus comentarios; los del chat, privados y sanciones, no. */
function avisos_hilo_read(PDO $pdo, int $me, int $story_id): void {
    if ($me <= 0 || $story_id <= 0 || !avisos_on()) return;
    try { $pdo->prepare("UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL AND story_id = ? AND kind IN ('mention_comment','reply_comment','thread_comment','reply_story','mention_story')")->execute([$me, $story_id]); } catch (Throwable $e) {}
}
/** Al abrir la conversacion con alguien, sus avisos de privado quedan leidos. */
function avisos_dm_read(PDO $pdo, int $me, int $other): void {
    if (!avisos_on()) return;
    try { $pdo->prepare("UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND from_id = ? AND kind = 'dm' AND read_at IS NULL")->execute([$me, $other]); } catch (Throwable $e) {}
}

/** Avisos sin leer del usuario actual (una consulta por pagina, cacheada). */
function avisos_unread(): int {
    static $n = null; global $pdo;
    if ($n !== null) return $n;
    $n = 0;
    if (user() && avisos_on()) {
        try { $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL"); $st->execute([user()['user_id']]); $n = (int)$st->fetchColumn(); }
        catch (Throwable $e) {}
    }
    return $n;
}
/** La campanita: enlace a /avisos con la burbuja de no leidos (vacia si no hay). Solo para registrados. */
function avisos_bell(string $cls = ''): string {
    if (!user() || !avisos_on()) return '';
    $n = avisos_unread();
    return "<a class=\"bell" . ($cls !== '' ? " $cls" : '') . ($n ? ' has' : '') . "\" href=\"/avisos\" title=\"" . t('Avisos') . "\" data-bell>" . icon('bell')
        . "<i class=\"badge\"" . ($n ? '' : ' hidden') . ">" . ($n > 99 ? '99+' : $n) . "</i><span>" . t('Avisos') . "</span></a>";
}

/** Adonde lleva un aviso. */
function aviso_href(array $n): string {
    switch ($n['kind']) {
        case 'mention_comment': case 'reply_comment': case 'thread_comment': case 'reply_story': return "/hilo/" . (int)$n['story_id'] . "#c" . (int)$n['ref_id'];
        case 'mention_story': return "/hilo/" . (int)$n['story_id'];
        case 'mention_chat':    case 'reply_chat':    return "/chat?m=" . (int)$n['ref_id'] . "#m" . (int)$n['ref_id'];
        case 'dm': return !empty($n['login']) ? "/mensajes?u=" . rawurlencode($n['login']) : "/mensajes";
        case 'mod_message':   // el ref_id es el mensaje: lleva a la ventana con la charla de su elemento (migra-195)
            if (!function_exists('mod_talk_target')) require_once __DIR__ . '/moderacion.php';   // /avisos no la carga siempre
            $g = $GLOBALS['pdo'] ?? null;
            $tg = ($g instanceof PDO) ? mod_talk_target($g, (int)$n['ref_id']) : null;
            return $tg ? "/moderacion?t=charla&type=" . rawurlencode($tg['item_type']) . "&ref=" . (int)$tg['ref_id'] : '/moderacion?t=ia';
        case 'sanction': case 'appeal_response': return '/sanciones#s' . (int)$n['ref_id'];
        case 'appeal_new': case 'appeal_message': return '/moderacion?t=apelaciones&id=' . (int)$n['ref_id'];
    }
    return '/avisos';
}
/** Como se llama quien avisa, ahora: en comentarios el alias hasta que el hilo revela el nick; en el Chat y privados, el nick (o el alias anonimo). */
function aviso_who(array $n): string {
    // sanciones y resoluciones: si la identidad esta oculta el aviso se guardo sin from_id ni from_name, y no se dice «anónimo»
    if (in_array($n['kind'], ['sanction', 'appeal_response'], true)) return !empty($n['login']) ? (string)$n['login'] : (string)($n['from_name'] ?? '');
    if (!empty($n['login']) && ghost_veiled($n['from_id'] ?? 0)) {   // velado por ghosteo (avisos anteriores al ghosteo): nunca el nick
        return in_array($n['kind'], ['mention_comment', 'reply_comment', 'thread_comment', 'reply_story'], true) && $n['from_name'] !== '' ? $n['from_name'] : ghost_alias((int)$n['from_id']);
    }
    if (in_array($n['kind'], ['mention_comment', 'reply_comment', 'thread_comment', 'reply_story'], true)) return (!empty($n['login']) && ghost_over_comment($n['created'])) ? $n['login'] : ($n['from_name'] ?: t('anónimo'));
    return $n['login'] ?: ($n['from_name'] ?: t('anónimo'));
}
/** Texto corto de la linea («Fulano te ha mencionado en un comentario»). $who ya escapado. */
function aviso_text(array $n, string $who): string {
    return match ($n['kind']) {
        'mention_comment' => t('<b>%s</b> te ha mencionado en un comentario', $who),
        'mention_story'   => t('<b>%s</b> te ha mencionado en un hilo', $who),
        'reply_comment'   => t('<b>%s</b> ha respondido a tu comentario', $who),
        'reply_story'     => t('<b>%s</b> ha comentado tu envío', $who),
        'thread_comment'  => t('<b>%s</b> ha comentado en un hilo que sigues', $who),
        'mention_chat'    => t('<b>%s</b> te ha mencionado en el Chat', $who),
        'reply_chat'      => t('<b>%s</b> ha citado tu mensaje del Chat', $who),
        'dm'              => t('<b>%s</b> te ha enviado un mensaje', $who),
        'mod_message'     => t('<b>%s</b> ha escrito en la conversación de moderación', $who),
        'sanction'        => $who !== '' ? t('<b>%s</b> te ha impuesto una sanción', $who) : t('Has recibido una sanción'),
        'appeal_response' => $who !== '' ? t('<b>%s</b> ha resuelto tu apelación', $who) : t('Tu apelación ha sido resuelta'),
        'appeal_new'      => t('<b>%s</b> ha apelado una sanción', $who),
        'appeal_message'  => t('<b>%s</b> ha escrito en la conversación de una apelación', $who),
        default           => $who,
    };
}
/** Icono por tipo (el mismo que la pestaña de origen). */
function aviso_icon(array $n): string {
    return icon(match ($n['kind']) { 'mention_chat', 'reply_chat' => 'chat', 'dm' => 'msg', 'mod_message', 'sanction', 'appeal_response', 'appeal_new', 'appeal_message' => 'shield', default => 'reply' });
}

/* ---- @nick en los comentarios: enlace al perfil si el usuario existe ----------------------------------------------
 * Los nicks se buscan de una vez por pagina (avisos_preload_nicks con todos los textos) y comment_block() los enlaza. */
$DDD_NICKS = [];
function avisos_preload_nicks(PDO $pdo, array $texts): void {
    global $DDD_NICKS;
    $all = [];
    foreach ($texts as $t) foreach (avisos_nicks((string)$t) as $n) $all[$n] = true;
    // velados por ghosteo: la mencion sale con el alias de pareja y sin enlace (el nombre no se ve en las menciones)
    foreach (avisos_users_by_nick($pdo, array_keys($all)) as $k => $u) $DDD_NICKS[$k] = ghost_veiled($u['user_id']) ? ['alias' => ghost_alias($u['user_id'])] : $u['login'];
}
/** HTML (ya escapado) → cada @nick existente enlazado a /u (los velados por ghosteo, con su alias y sin enlace). */
function nicks_format(string $html): string {
    global $DDD_NICKS;
    if (!$DDD_NICKS || !str_contains($html, '@')) return $html;
    return preg_replace_callback(DDD_NICK_RE, function ($m) use ($DDD_NICKS) {
        $k = strtolower($m[1]);
        if (!isset($DDD_NICKS[$k])) return $m[0];
        if (is_array($DDD_NICKS[$k])) return "<span class=\"at\">@" . h($DDD_NICKS[$k]['alias']) . "</span>";
        return "<a class=\"at\" href=\"/u/" . rawurlencode($DDD_NICKS[$k]) . "\">@" . h($DDD_NICKS[$k]) . "</a>";
    }, $html);
}
