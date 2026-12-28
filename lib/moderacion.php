<?php
/**
 * Moderacion con IA local (posmoderacion) — sql/migra-062-moderacion-ia-local.sql
 *
 * Todo se publica al momento. Si config.mod_enabled = 1, cada comentario, mensaje del chat y envio
 * nuevo entra en mod_queue; el worker que corre en el PC de la redaccion (local/moderador/) los pide
 * a /api/moderacion.php, los pasa por el modelo y devuelve el veredicto. Lo reportado pasa delante.
 *
 * Estados de mod_queue:
 *   queued -> processing (reservado por el worker hasta leased_until) -> ok | flag | hidden | needs_human
 *   flag / hidden / needs_human -> human_ok | human_removed   (lo cierra un moderador en /moderacion#ia)
 *
 * La IA nunca borra: como mucho oculta provisionalmente (mod_auto_hide) y siempre decide una persona.
 */

/** Categorias que devuelve el modelo: las mismas claves que report_reasons(). */
const MOD_CATS = ['insulto', 'odio', 'acoso', 'datos', 'ilegal', 'spam', 'otro'];
const MOD_OPEN = ['flag', 'hidden', 'needs_human'];   // esperan a un moderador

function mod_on(): bool { return cfg('mod_enabled') === '1'; }

/** Lo que espera a un moderador, por pestaña de /moderacion: señalado por la IA, reportes abiertos, propuestas de fuentes
 *  y fuentes con error (las del feed antiguo no cuentan: tienen su vista y no son una avería, 30/10/2026). Los contadores de
 *  las pestañas salen de aquí y la burbuja del menú suma los cuatro (28/11/2026), así no se descuadran. Una vez por página. */
function mod_pendientes(): array {
    static $n = null; global $pdo;
    if ($n !== null) return $n;
    require_once __DIR__ . '/fuentes.php';   // DDD_ERROR_FEED_ANTIGUO
    $n = ['ia' => 0, 'reportes' => 0, 'fuentes' => 0, 'errores' => 0, 'apelaciones' => 0];
    $cuenta = function (string $sql) use ($pdo): int { try { return (int)$pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; } };   // sin la migración, 0
    $n['ia'] = $cuenta("SELECT COUNT(*) FROM mod_queue WHERE status IN ('hidden','flag','needs_human')");
    $n['reportes'] = $cuenta("SELECT (SELECT COUNT(DISTINCT r.comment_id) FROM comment_reports r JOIN comments c ON c.comment_id = r.comment_id WHERE r.status = 'open' AND c.status = 'ok' AND c.deleted = 0) + (SELECT COUNT(DISTINCT r.msg_id) FROM chat_reports r JOIN chat c ON c.msg_id = r.msg_id WHERE r.status = 'open' AND c.status = 'ok' AND c.deleted = 0)");
    $n['fuentes'] = $cuenta("SELECT COUNT(*) FROM source_proposals WHERE status = 'pending'");
    $n['errores'] = $cuenta("SELECT COUNT(*) FROM sources WHERE status = 'ok' AND last_error IS NOT NULL AND last_error <> '' AND last_error NOT LIKE '%" . DDD_ERROR_FEED_ANTIGUO . "%'");
    $n['apelaciones'] = (function_exists('sancion_es_staff') && sancion_es_staff(user())) ? $cuenta("SELECT COUNT(*) FROM sanction_appeals WHERE resolved_at IS NULL") : 0;
    return $n;
}

/** Suma de mod_pendientes(): lo que se anuncia en la burbuja de «Moderación» del menú. */
function mod_pendientes_total(): int { return array_sum(mod_pendientes()); }

/* ---- premoderacion de anonimos (migra-183, 09/11/2026) ------------------------------------------------------------------
 * Con premod_anon = 1, lo que escribe quien no tiene cuenta (comentarios, mensajes del chat, hilos abiertos en los foros) no se
 * publica al momento: entra como pending_mod y queda en la pestaña IA de /moderacion como un elemento «oculto», con el motivo
 * «premoderación: anónimo». El moderador lo aprueba («se queda»: mod_unhide lo publica) o lo retira, igual que lo que oculta la IA.
 * No depende de mod_enabled: es moderacion humana, la IA no interviene. */
function premod_anon(): bool { return cfg('premod_anon', '1') === '1'; }

/** Deja constancia en mod_queue de un elemento que ha entrado ya oculto (pending_mod) a la espera de un moderador.
 *  $prev = estado al que vuelve si se aprueba ('ok' para comentario y chat, 'nuevas' para un hilo). */
function mod_premod(PDO $pdo, string $type, int $id, string $prev, string $motivo = '', string $oncf = ''): void {
    if (!in_array($type, ['story', 'comment', 'chat'], true) || $id <= 0) return;
    // $oncf = dominio del sitio federado del que llega (premoderacion de un par, migra-243); vacio = escrito aqui sin cuenta
    $verdict = json_encode(['motivo' => $motivo !== '' ? $motivo : 'premoderación: escrito sin cuenta, pendiente de que lo apruebe un moderador'] + ($oncf !== '' ? ['oncf' => $oncf] : []), JSON_UNESCAPED_UNICODE);
    try {
        $pdo->prepare("INSERT INTO mod_queue (item_type, ref_id, priority, status, prev_status, verdict, reason, processed) VALUES (?,?,1,'hidden',?,?,'premod',NOW())")
            ->execute([$type, $id, $prev, $verdict]);
    } catch (Throwable $e) { /* sin la migracion 062 no hay cola: el elemento queda pending_mod y solo lo ve el admin */ }
}

/** Encola un elemento para la IA. $prio = 1 para lo reportado (pasa delante). No duplica: si ya esta en cola, como mucho sube la prioridad. */
function mod_enqueue(PDO $pdo, string $type, int $id, int $prio = 0): void {
    if (!mod_on() || !in_array($type, ['story', 'comment', 'chat'], true) || $id <= 0) return;
    try {
        $q = $pdo->prepare("SELECT item_id, status, priority FROM mod_queue WHERE item_type = ? AND ref_id = ? ORDER BY item_id DESC LIMIT 1");
        $q->execute([$type, $id]);
        if ($row = $q->fetch()) {
            if ($prio > (int)$row['priority'] && in_array($row['status'], ['queued', 'processing'], true))
                $pdo->prepare("UPDATE mod_queue SET priority = ? WHERE item_id = ?")->execute([$prio, $row['item_id']]);
            return;
        }
        $pdo->prepare("INSERT INTO mod_queue (item_type, ref_id, priority) VALUES (?,?,?)")->execute([$type, $id, $prio]);
    } catch (Throwable $e) { /* sin la migracion 062 no se encola nada: la web sigue funcionando */ }
}

/** Vuelve a pasar por la IA algo ya revisado (p. ej. un comentario que su autor ha editado). */
function mod_requeue(PDO $pdo, string $type, int $id): void {
    if (!mod_on()) return;
    try {
        $st = $pdo->prepare("UPDATE mod_queue SET status = 'queued', attempts = 0, leased_until = NULL WHERE item_type = ? AND ref_id = ? AND status = 'ok'");
        $st->execute([$type, $id]);
        if (!$st->rowCount()) mod_enqueue($pdo, $type, $id);
    } catch (Throwable $e) {}
}

/** ¿Lleva algun enlace? (http/https, www. o dominio.tld de los habituales). Con mod_hide_links_only = 1 la IA solo oculta lo que lo lleve:
 *  el spam que importa es el que mete un enlace; un insulto o una tonteria sin enlace se señala y lo decide una persona (27/10/2026). */
function mod_has_link(string $t): bool {
    return (bool)preg_match('~https?://|www\.|\b[a-z0-9-]+\.(com|net|org|es|eu|info|io|co|me|app|xyz|win|site|online|shop|store|top|club|biz|ru|cn|uk|de|fr|it|pt|mx|ar|cl|br|link|click|live|vip|pro|cc|tv)\b~i', $t);
}

/** Texto que ve el modelo: el contenido y, aparte, algo de contexto (titular del hilo, mensaje al que responde). Null si ya no existe o ya lo retiro un moderador. */
function mod_item_text(PDO $pdo, string $type, int $id): ?array {
    if ($type === 'story') {
        $q = $pdo->prepare("SELECT content_type, title, url, content, status FROM stories WHERE story_id = ?"); $q->execute([$id]);
        $s = $q->fetch();
        if (!$s || in_array($s['status'], ['rejected', 'discard'], true)) return null;
        $txt = "TITULAR: {$s['title']}\n" . ($s['url'] ? "ENLACE: {$s['url']}\n" : '') . ($s['content'] ? "TEXTO: " . mb_substr((string)$s['content'], 0, 6000) : '');
        return ['text' => $txt, 'context' => $s['content_type'] === 'article' ? 'Artículo escrito por un usuario.' : 'Enlace enviado por un usuario.'];
    }
    if ($type === 'comment') {
        $q = $pdo->prepare("SELECT c.content, c.deleted, c.status, s.title, p.content AS parent
                              FROM comments c JOIN stories s ON s.story_id = c.story_id LEFT JOIN comments p ON p.comment_id = c.parent_id
                             WHERE c.comment_id = ?"); $q->execute([$id]);
        $c = $q->fetch();
        if (!$c || (int)$c['deleted'] || $c['status'] === 'rejected') return null;
        $ctx = "Comentario en el hilo «" . mb_substr((string)$c['title'], 0, 200) . "».";
        if ($c['parent']) $ctx .= "\nResponde a este comentario: «" . mb_substr((string)$c['parent'], 0, 600) . "»";
        return ['text' => (string)$c['content'], 'context' => $ctx];
    }
    if ($type === 'chat') {
        $q = $pdo->prepare("SELECT c.content, c.deleted, c.status, r.content AS parent FROM chat c LEFT JOIN chat r ON r.msg_id = c.reply_to WHERE c.msg_id = ?"); $q->execute([$id]);
        $c = $q->fetch();
        if (!$c || (int)$c['deleted'] || $c['status'] === 'gone') return null;
        $ctx = 'Mensaje del chat general del sitio.';
        if ($c['parent']) $ctx .= "\nResponde a este mensaje: «" . mb_substr((string)$c['parent'], 0, 400) . "»";
        return ['text' => (string)$c['content'], 'context' => $ctx];
    }
    return null;
}

/** Reserva hasta $n elementos de mod_queue para un worker (status processing hasta mod_lease_sec) y devuelve lo que el modelo
 *  tiene que ver. Lo usan /api/moderacion.php (moderador.py) y /api/ia.php (worker generico, tarea «moderacion», migra-173). */
function mod_lease(PDO $pdo, int $n): array {
    $n = max(1, min(20, $n));
    $lease = max(60, (int)cfg('mod_lease_sec', 300));
    $items = [];
    $pdo->beginTransaction();
    $q = $pdo->prepare("SELECT item_id, item_type, ref_id, attempts FROM mod_queue
                         WHERE status = 'queued' OR (status = 'processing' AND leased_until < NOW())
                         ORDER BY priority DESC, item_id ASC LIMIT $n FOR UPDATE");
    $q->execute();
    foreach ($q->fetchAll() as $it) {
        $t = mod_item_text($pdo, $it['item_type'], (int)$it['ref_id']);
        if ($t === null) {   // ya no existe o ya lo retiro un moderador: nada que revisar
            $pdo->prepare("UPDATE mod_queue SET status = 'ok', verdict = '{\"motivo\":\"ya no existe o ya estaba retirado\"}', leased_until = NULL, processed = NOW() WHERE item_id = ?")->execute([$it['item_id']]);
            continue;
        }
        $pdo->prepare("UPDATE mod_queue SET status = 'processing', leased_until = NOW() + INTERVAL $lease SECOND WHERE item_id = ?")->execute([$it['item_id']]);
        $items[] = ['id' => (int)$it['item_id'], 'type' => $it['item_type'], 'ref' => (int)$it['ref_id'], 'text' => $t['text'], 'context' => $t['context']];
    }
    $pdo->commit();
    return $items;
}

/** El worker no pudo con un elemento reservado: vuelve a la cola o, tras mod_max_retries, a needs_human. Devuelve el estado o null si no estaba reservado. */
function mod_fail(PDO $pdo, int $itemId, string $error): ?string {
    $q = $pdo->prepare("SELECT item_id, attempts FROM mod_queue WHERE item_id = ? AND status = 'processing'"); $q->execute([$itemId]);
    if (!($it = $q->fetch())) return null;
    $at = (int)$it['attempts'] + 1;
    $ns = $at >= (int)cfg('mod_max_retries', 3) ? 'needs_human' : 'queued';
    $err = json_encode(['motivo' => 'fallo del modelo: ' . mb_substr($error, 0, 300)], JSON_UNESCAPED_UNICODE);
    $pdo->prepare("UPDATE mod_queue SET status = ?, attempts = ?, leased_until = NULL, verdict = ? WHERE item_id = ?")->execute([$ns, $at, $err, $itemId]);
    return $ns;
}

/** last_activity del hilo de un comentario (migra-170), al ocultarlo o reponerlo. */
function mod_touch_story(PDO $pdo, int $cid): void {
    if (!function_exists('story_touch')) return;
    $q = $pdo->prepare("SELECT story_id FROM comments WHERE comment_id = ?"); $q->execute([$cid]);
    if ($sid = (int)$q->fetchColumn()) story_touch($pdo, $sid);
}
/** Oculta provisionalmente (status pending_mod). Devuelve el estado previo (para restaurarlo) o null si no se pudo. */
function mod_hide(PDO $pdo, string $type, int $id): ?string {
    if ($type === 'comment') {
        $st = $pdo->prepare("UPDATE comments SET status = 'pending_mod' WHERE comment_id = ? AND status = 'ok' AND deleted = 0"); $st->execute([$id]);
        if (!$st->rowCount()) return null;
        $pdo->prepare("UPDATE stories s JOIN comments c ON c.story_id = s.story_id SET s.comments = GREATEST(s.comments - 1, 0) WHERE c.comment_id = ?")->execute([$id]);
        mod_touch_story($pdo, $id);
        return 'ok';
    }
    if ($type === 'chat') {
        $st = $pdo->prepare("UPDATE chat SET status = 'pending_mod' WHERE msg_id = ? AND status = 'ok' AND deleted = 0"); $st->execute([$id]);
        return $st->rowCount() ? 'ok' : null;
    }
    $q = $pdo->prepare("SELECT status FROM stories WHERE story_id = ?"); $q->execute([$id]);
    $prev = $q->fetchColumn();
    if (!in_array($prev, ['nuevas', 'destacadas'], true)) return null;   // archivado o ya retirado: solo se señala
    $pdo->prepare("UPDATE stories SET status = 'pending_mod' WHERE story_id = ? AND status = ?")->execute([$id, $prev]);
    return (string)$prev;
}

/** Deshace mod_hide(). */
function mod_unhide(PDO $pdo, string $type, int $id, ?string $prev): void {
    if ($type === 'comment') {
        $st = $pdo->prepare("UPDATE comments SET status = 'ok' WHERE comment_id = ? AND status = 'pending_mod'"); $st->execute([$id]);
        if ($st->rowCount()) { $pdo->prepare("UPDATE stories s JOIN comments c ON c.story_id = s.story_id SET s.comments = s.comments + 1 WHERE c.comment_id = ?")->execute([$id]); mod_touch_story($pdo, $id); }
    } elseif ($type === 'chat') {
        $pdo->prepare("UPDATE chat SET status = 'ok' WHERE msg_id = ? AND status = 'pending_mod'")->execute([$id]);
    } else {
        $to = in_array($prev, ['nuevas', 'destacadas'], true) ? $prev : 'nuevas';
        $pdo->prepare("UPDATE stories SET status = ? WHERE story_id = ? AND status = 'pending_mod'")->execute([$to, $id]);
    }
}

/**
 * Aplica el veredicto del modelo. $v = [categoria, confianza, motivo, cita, modelo].
 * La politica (umbrales, ocultar o no, solo con enlace) se decide aqui, no en el PC: se cambia desde admin → Config.
 * Devuelve el estado final del elemento en la cola.
 */
/** ¿Lo escribió alguien con cuenta? (comentario, mensaje del chat o envío con user_id). Si no se puede saber, se da por
 *  registrado: ante la duda la IA señala y no oculta. */
function mod_item_registrado(PDO $pdo, string $type, int $id): bool {
    $sql = ['comment' => "SELECT user_id FROM comments WHERE comment_id = ?", 'chat' => "SELECT user_id FROM chat WHERE msg_id = ?", 'story' => "SELECT user_id FROM stories WHERE story_id = ?"][$type] ?? null;
    if ($sql === null) return true;
    try { $q = $pdo->prepare($sql); $q->execute([$id]); $r = $q->fetch(PDO::FETCH_NUM); return !$r || $r[0] !== null; } catch (Throwable $e) { return true; }
}

function mod_apply_verdict(PDO $pdo, array $item, array $v): string {
    $cat = in_array($v['categoria'] ?? '', MOD_CATS, true) ? $v['categoria'] : null;   // 'ninguna' o algo raro -> null
    $score = max(0.0, min(1.0, (float)($v['confianza'] ?? 0)));
    $flagAt = (float)cfg('mod_flag_score', 0.6);
    $hideAt = (float)cfg('mod_hide_score', 0.9);
    $status = 'ok'; $prev = null;
    if ($cat !== null && $score >= $flagAt) {
        $status = 'flag';
        // Que se oculta (28/10/2026): solo los tipos de mod_hide_types (comment) y las categorias de mod_hide_cats (spam), y con
        // enlace si mod_hide_links_only = 1. Todo lo demas (envios, chat, insultos...) se señala y se decide a posteriori.
        $tipos = array_filter(array_map('trim', explode(',', (string)cfg('mod_hide_types', 'comment'))));
        $cats  = array_filter(array_map('trim', explode(',', (string)cfg('mod_hide_cats', 'spam'))));
        $ocultable = ($tipos === [] || in_array($item['item_type'], $tipos, true)) && ($cats === [] || in_array($cat, $cats, true));
        $conEnlace = cfg('mod_hide_links_only', '1') !== '1'
            || mod_has_link((string)(mod_item_text($pdo, $item['item_type'], (int)$item['ref_id'])['text'] ?? ''));   // solo se oculta lo que lleva enlace (27/10/2026)
        // Lo de los usuarios registrados no se oculta nunca solo: se señala y lo decide una persona (migra-220, 03/12/2026, pedido por
        // Ángel tras ocultarse un comentario con un enlace normal de YouTube: «solo es de los anónimos»). mod_hide_registered = 1 lo
        // devuelve a como estaba.
        $porAutor = cfg('mod_hide_registered', '0') === '1' || !mod_item_registrado($pdo, (string)$item['item_type'], (int)$item['ref_id']);
        if (cfg('mod_auto_hide') === '1' && $score >= $hideAt && $cat !== 'otro' && $ocultable && $conEnlace && $porAutor) {
            $prev = mod_hide($pdo, $item['item_type'], (int)$item['ref_id']);
            if ($prev !== null) $status = 'hidden';
        }
    }
    $verdict = json_encode(['motivo' => mb_substr((string)($v['motivo'] ?? ''), 0, 400), 'cita' => mb_substr((string)($v['cita'] ?? ''), 0, 300)], JSON_UNESCAPED_UNICODE);
    $pdo->prepare("UPDATE mod_queue SET status = ?, category = ?, score = ?, prev_status = ?, verdict = ?, reason = ?, model = ?, leased_until = NULL, processed = NOW() WHERE item_id = ?")
        ->execute([$status, $cat, $score, $prev, $verdict, $cat, mb_substr((string)($v['modelo'] ?? ''), 0, 80) ?: null, $item['item_id']]);
    return $status;
}

/** Retira sin rastro un comentario o mensaje de chat que estaba oculto provisionalmente (pending_mod): comentario → status
 *  'rejected' (como los rechazados desde admin), chat → 'gone'. En los dos, deleted = 1 y el original en content_orig; se cierran
 *  sus reportes y se borra la imagen adjunta si la hay. No pasa por mod_unhide(), asi que el contador del hilo no se toca. */
function mod_remove_hidden(PDO $pdo, string $type, int $id, int $by): void {
    if ($type === 'comment') {
        try { $qi = $pdo->prepare("SELECT image FROM comments WHERE comment_id = ?"); $qi->execute([$id]); if (($img = $qi->fetchColumn()) && function_exists('imagen_comentario_borrar')) { imagen_comentario_borrar((string)$img); $pdo->prepare("UPDATE comments SET image = NULL WHERE comment_id = ?")->execute([$id]); } } catch (Throwable $e) {}
        $pdo->prepare("UPDATE comments SET content_orig = IF(deleted = 1, content_orig, content), deleted = 1, status = 'rejected' WHERE comment_id = ? AND status = 'pending_mod'")->execute([$id]);
        try { $pdo->prepare("UPDATE comment_reports SET status = 'deleted', decided_by = ?, decided = NOW() WHERE comment_id = ? AND status = 'open'")->execute([$by, $id]); } catch (Throwable $e) {}
    } else {
        if (function_exists('chat_image_drop')) chat_image_drop($pdo, $id);   // migra-203
        $pdo->prepare("UPDATE chat SET content_orig = IF(deleted = 1, content_orig, content), deleted_at = IF(deleted = 1, deleted_at, NOW()), deleted = 1, status = 'gone' WHERE msg_id = ? AND status = 'pending_mod'")->execute([$id]);
        try { $pdo->prepare("UPDATE chat_reports SET status = 'deleted', decided_by = ?, decided = NOW() WHERE msg_id = ? AND status = 'open'")->execute([$by, $id]); } catch (Throwable $e) {}
    }
}

/** Estado previo de todo lo que va a tocar mod_human() (migra-176), para poder deshacer la decisión. */
function mod_undo_human(PDO $pdo, int $itemId): void {
    $q = $pdo->prepare("SELECT * FROM mod_queue WHERE item_id = ?"); $q->execute([$itemId]);
    if (!($it = $q->fetch())) return;
    mod_undo_row($pdo, 'mod_queue', $itemId);
    $id = (int)$it['ref_id'];
    if ($it['item_type'] === 'comment') {
        mod_undo_comment($pdo, $id);
        $s = $pdo->prepare("SELECT story_id FROM comments WHERE comment_id = ?"); $s->execute([$id]);
        if ($sid = (int)$s->fetchColumn()) mod_undo_row($pdo, 'stories', $sid, ['status', 'comments']);   // mod_hide/mod_unhide mueven el contador del hilo
    } elseif ($it['item_type'] === 'chat') mod_undo_chat($pdo, $id);
    else mod_undo_row($pdo, 'stories', $id, ['status', 'comments']);
}

/** Decision humana sobre un elemento señalado u oculto: 'keep' (se queda / vuelve a verse) o 'remove' (se retira como cualquier borrado de moderacion). */
function mod_human(PDO $pdo, int $itemId, string $dec, int $by): ?string {
    $q = $pdo->prepare("SELECT * FROM mod_queue WHERE item_id = ?"); $q->execute([$itemId]);
    $it = $q->fetch();
    if (!$it || !in_array($it['status'], array_merge(MOD_OPEN, ['queued', 'processing', 'ok']), true)) return null;
    $type = $it['item_type']; $id = (int)$it['ref_id'];
    $pdo->beginTransaction();
    if ($dec === 'remove' && $it['status'] === 'hidden' && in_array($type, ['comment', 'chat'], true)) {
        // Oculto provisionalmente y retirado: no vuelve a la vista ni con el aviso de «eliminado», desaparece sin dejar marca (27/10/2026).
        // El texto se conserva en content_orig por si hace falta ante un requerimiento; el contador del hilo ya lo bajo mod_hide().
        mod_remove_hidden($pdo, $type, $id, $by);
    } else {
        mod_unhide($pdo, $type, $id, $it['prev_status']);   // lo que estaba a la vista: retirar = texto sustituido a la vista, no desaparecer
        if ($dec === 'remove') {
            if ($type === 'comment') comment_delete($pdo, $id);
            elseif ($type === 'chat') chat_delete_mod($pdo, $id);
            else $pdo->prepare("UPDATE stories SET status = 'rejected' WHERE story_id = ?")->execute([$id]);
        }
    }
    $pdo->prepare("UPDATE mod_queue SET status = ?, decided_by = ?, processed = NOW() WHERE item_id = ?")->execute([$dec === 'remove' ? 'human_removed' : 'human_ok', $by, $itemId]);
    $pdo->commit();
    return $dec === 'remove' ? 'retirado' : 'se queda';
}

/** Lo que espera a un moderador (para el contador del pie). */
function mod_open_count(PDO $pdo): int {
    try { return (int)$pdo->query("SELECT COUNT(*) FROM mod_queue WHERE status IN ('flag','hidden','needs_human')")->fetchColumn(); } catch (Throwable $e) { return 0; }
}

/** Opinion de la IA sobre una lista de elementos (para los reportes): [ref_id => fila de mod_queue]. */
function mod_notes(PDO $pdo, string $type, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $q = $pdo->prepare("SELECT * FROM mod_queue WHERE item_type = ? AND ref_id IN ($in) ORDER BY item_id");
        $q->execute(array_merge([$type], $ids));
        $out = [];
        foreach ($q as $r) $out[(int)$r['ref_id']] = $r;   // la ultima revision manda
        return $out;
    } catch (Throwable $e) { return []; }
}

/** Una linea legible con la opinion de la IA. */
function mod_note_line(?array $m): string {
    if (!$m) return mod_on() ? 'IA: sin revisar' : '';
    if (($m['reason'] ?? '') === 'premod') return 'Premoderación: ' . (($de = (string)((json_decode((string)($m['verdict'] ?? ''), true) ?: [])['oncf'] ?? '')) !== '' ? "llega de $de (sitio federado)" : 'escrito sin cuenta') . ', pendiente de aprobar' . (in_array($m['status'], ['human_ok', 'human_removed'], true) ? ' (ya decidido)' : '');   // migra-183
    if (in_array($m['status'], ['queued', 'processing'], true)) return 'IA: en cola';
    if ($m['status'] === 'needs_human') return 'IA: no ha podido decidir';
    if ($m['category'] === null) return 'IA: sin problemas' . ($m['score'] !== null ? ' (' . num_es(round((float)$m['score'], 2)) . ')' : '');
    $RZ = report_reasons();
    $v = json_decode((string)$m['verdict'], true) ?: [];
    return 'IA: ' . ($RZ[$m['category']] ?? $m['category']) . ' · confianza ' . num_es(round((float)$m['score'], 2))
         . (!empty($v['motivo']) ? ' — ' . $v['motivo'] : '');
}

/* ---- conversación de los moderadores (migra-191, 10/11/2026) ----------------------------------------------
 * Antes de decidir, varios moderadores dejan mensajes en el propio elemento de la cola para ponerse de acuerdo. Se guarda
 * por elemento (item_type + ref_id), así que sigue disponible en el registro cuando la decisión ya está tomada; allí se
 * lee en solo lectura y no se puede editar. La cola manda: solo se escribe mientras el elemento espera decisión. */
const MOD_TALK_MAX = 1000;

/** Fila de la cola que sigue esperando decisión para ese elemento, o null. */
function mod_pendiente(PDO $pdo, string $type, int $id): ?array {
    if (!in_array($type, ['story', 'comment', 'chat'], true) || $id <= 0) return null;
    try {
        $q = $pdo->prepare("SELECT item_id, status FROM mod_queue WHERE item_type = ? AND ref_id = ? AND status IN ('flag','hidden','needs_human') ORDER BY item_id DESC LIMIT 1");
        $q->execute([$type, $id]);
        return $q->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}

/** ¿Tiene algún reporte de usuario abierto? (pestaña Reportes de /moderacion, migra-193 → `mod_reports`). */
function mod_report_open(PDO $pdo, string $type, int $id): bool {
    if (!in_array($type, ['comment', 'chat'], true) || $id <= 0) return false;
    try {
        $tab = $type === 'comment' ? 'comment_reports' : 'chat_reports';
        $col = $type === 'comment' ? 'comment_id' : 'msg_id';
        $q = $pdo->prepare("SELECT 1 FROM $tab WHERE $col = ? AND status = 'open' LIMIT 1");
        $q->execute([$id]);
        return (bool)$q->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** Reportes abiertos de varios comentarios o mensajes del chat, con quien los hizo: [id => [fila, …]]. */
function mod_reporters_map(PDO $pdo, string $type, array $ids): array {
    if (!in_array($type, ['comment', 'chat'], true)) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $tab = $type === 'comment' ? 'comment_reports' : 'chat_reports';
    $col = $type === 'comment' ? 'comment_id' : 'msg_id';
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $q = $pdo->prepare("SELECT r.$col AS ref_id, r.report_id, r.created, r.reason, u.login
                              FROM $tab r LEFT JOIN users u ON u.user_id = r.user_id
                             WHERE r.status = 'open' AND r.$col IN ($in)
                             ORDER BY r.created, r.report_id");
        $q->execute($ids);
        $out = [];
        foreach ($q as $row) $out[(int)$row['ref_id']][] = $row;
        return $out;
    } catch (Throwable $e) { return []; }
}

/** Nombres en negrita de las filas de mod_reporters_map(): «<b>quien1</b>, <b>quien2</b>». Un reporte sin cuenta (o de una cuenta borrada) sale como Anónimo. */
function mod_reporters_html(array $rows): string {
    $names = []; $anon = 0;
    foreach ($rows as $row) {
        $login = trim((string)($row['login'] ?? ''));
        if ($login === '') $anon++;
        else $names[] = $login;
    }
    $names = array_values(array_unique($names));
    $out = array_map(fn($n) => '<b>' . h($n) . '</b>', $names);
    if ($anon > 0) $out[] = '<b>' . h(t('Anónimo') . ($anon > 1 ? " ×$anon" : '')) . '</b>';
    return implode(', ', $out);
}

/** ¿Se puede escribir en la conversación de este elemento? Mientras espera algo de un moderador: la decisión de la IA
 *  (cola) o el reporte de un usuario (pestaña Reportes). Cerrado lo uno y lo otro, la conversación es de solo lectura. */
function mod_talk_abierta(PDO $pdo, string $type, int $id): bool {
    return mod_pendiente($pdo, $type, $id) !== null || mod_report_open($pdo, $type, $id);
}

/** Elemento (tipo e id) de un item de la cola, para enlazar el registro con su conversación. */
function mod_item_of(PDO $pdo, int $itemId): ?array {
    try {
        $q = $pdo->prepare("SELECT item_type, ref_id FROM mod_queue WHERE item_id = ?");
        $q->execute([$itemId]);
        return $q->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}

/** Conversaciones de varios elementos a la vez: ['comment:13' => [mensajes…], …]. */
function mod_talk_map(PDO $pdo, array $refs): array {
    $cond = []; $args = [];
    foreach ($refs as $r) {
        $t = (string)($r[0] ?? ''); $i = (int)($r[1] ?? 0);
        if (!in_array($t, ['story', 'comment', 'chat'], true) || $i <= 0) continue;
        $cond[] = '(mc.item_type = ? AND mc.ref_id = ?)'; $args[] = $t; $args[] = $i;
    }
    if (!$cond) return [];
    try {
        $q = $pdo->prepare("SELECT mc.comment_id, mc.item_type, mc.ref_id, mc.user_id, mc.body, mc.created, COALESCE(u.login, '—') AS login
                              FROM mod_comments mc LEFT JOIN users u ON u.user_id = mc.user_id
                             WHERE " . implode(' OR ', $cond) . " ORDER BY mc.comment_id");
        $q->execute($args);
        $out = [];
        foreach ($q as $r) $out[$r['item_type'] . ':' . (int)$r['ref_id']][] = $r;
        return $out;
    } catch (Throwable $e) { return []; }   // sin la migración 191 no hay conversación que enseñar
}

/** Añade un mensaje a la conversación. Devuelve el aviso para el moderador, o null si se ha guardado. */
function mod_talk_add(PDO $pdo, string $type, int $id, int $uid, string $body): ?string {
    if (!mod_talk_abierta($pdo, $type, $id)) return t('Ese elemento ya está decidido: la conversación es de solo lectura.');
    $body = trim((string)$body);
    if (mb_strlen($body) < 2) return t('Escribe el mensaje antes de enviarlo.');
    try {
        $pdo->prepare("INSERT INTO mod_comments (item_type, ref_id, user_id, body) VALUES (?,?,?,?)")
            ->execute([$type, $id, $uid, mb_substr($body, 0, MOD_TALK_MAX)]);
    } catch (Throwable $e) { return t('No se ha podido guardar el mensaje.'); }
    mod_talk_notify($pdo, (int)$pdo->lastInsertId(), $uid, mb_substr($body, 0, MOD_TALK_MAX));   // fuera del try: un fallo al avisar no invalida el mensaje
    return null;
}

/** Quiénes moderan ahora mismo: nivel mod/admin o aura >= mod_aura, la misma regla que user_is_mod(). Fuera los agentes
 *  (bots): sus avisos no los lee nadie. */
function mod_staff_ids(PDO $pdo): array {
    $min = (float)cfg('mod_aura', 20);
    $base = "SELECT u.user_id FROM users u WHERE (u.level IN ('mod','admin')" . ($min > 0 ? " OR u.aura >= ?" : '') . ")";
    $args = $min > 0 ? [$min] : [];
    try {
        $q = $pdo->prepare($base . " AND NOT EXISTS (SELECT 1 FROM agents a WHERE a.user_id = u.user_id)");
        $q->execute($args);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {   // sin la tabla agents (migra-089) se avisa a todos los que moderan
        try {
            $q = $pdo->prepare($base);
            $q->execute($args);
            return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e2) { return []; }
    }
}

/** Avisa del mensaje nuevo a todos los que moderan menos a quien lo escribió (migra-195). No lanza nunca: si los avisos
 *  están apagados o falta la migración, el mensaje se guarda igual. */
function mod_talk_notify(PDO $pdo, int $msgId, int $from, string $body): void {
    if (!function_exists('aviso_insert') || $msgId <= 0) return;
    try {
        $q = $pdo->prepare("SELECT login FROM users WHERE user_id = ?"); $q->execute([$from]);
        $login = (string)($q->fetchColumn() ?: '');
        foreach (mod_staff_ids($pdo) as $uid) {
            if ($uid !== $from) aviso_insert($pdo, $uid, $from, $login, 'mod_message', $msgId, null, $body);
        }
    } catch (Throwable $e) { error_log('aviso mod_message: ' . $e->getMessage()); }
}

/** Elemento (tipo y id) de un mensaje de la conversación, para que el aviso abra la ventana correcta. Cachea: si algún
 *  día lo piden varios avisos de la misma fila, se consulta una sola vez. */
function mod_talk_target(PDO $pdo, int $msgId): ?array {
    static $cache = [];
    if ($msgId <= 0) return null;
    if (array_key_exists($msgId, $cache)) return $cache[$msgId];
    try {
        $q = $pdo->prepare("SELECT item_type, ref_id FROM mod_comments WHERE comment_id = ?");
        $q->execute([$msgId]);
        $r = $q->fetch();
        $cache[$msgId] = $r ? ['item_type' => (string)$r['item_type'], 'ref_id' => (int)$r['ref_id']] : null;
    } catch (Throwable $e) { $cache[$msgId] = null; }
    return $cache[$msgId];
}

/** Los mensajes de la conversación en HTML (sin el bloque desplegable). */
function mod_talk_msgs_html(array $msgs): string {
    if (!$msgs) return '<p class="meta">' . h(t('Sin mensajes todavía.')) . '</p>';
    $out = '';
    foreach ($msgs as $m) {
        $out .= '<div class="modtalk-msg"><b>' . h((string)$m['login']) . '</b> <span class="meta">· ' . h(hace((string)$m['created'])) . '</span>'
              . '<p>' . saltos(h((string)$m['body'])) . '</p></div>';
    }
    return $out;
}

/** La conversación en la cola: bloque desplegable con los mensajes y el formulario para escribir. */
function mod_talk_html(string $type, int $id, array $msgs, bool $open = false): string {
    return '<details class="modtalk"' . ($open ? ' open' : '') . '><summary title="' . h(t('Conversación de los moderadores sobre este elemento')) . '">' . icon('chat') . ' '
         . h(t('Conversación (%d)', count($msgs))) . '</summary><div class="modtalk-body">' . mod_talk_msgs_html($msgs)
         . '<form method="post" class="modtalk-form"><input type="hidden" name="act" value="talk"><input type="hidden" name="type" value="' . h($type) . '"><input type="hidden" name="ref" value="' . (int)$id . '">'
         . '<textarea name="talk" rows="2" maxlength="' . MOD_TALK_MAX . '" placeholder="' . h(t('Escribe a los demás moderadores…')) . '" required></textarea>'
         . '<button class="btn sm">' . h(t('Enviar mensaje')) . '</button></form></div></details>';
}

/** Estado del worker para la cabecera de moderacion. */
function mod_worker_line(): string {
    $seen = (string)cfg('mod_worker_seen', '');
    if ($seen === '') return 'La IA local no se ha conectado nunca.';
    $ago = time() - strtotime($seen);
    return ($ago < 180 ? 'IA local conectada' : 'IA local desconectada') . ' (último contacto ' . hace($seen) . ').';
}

/* ---- voto coordinado: cuentas que votan juntas (2026-09-26) ----------------------------------------
 * El δ no pondera por aura (democracia de un voto por persona), asi que una camarilla se combate haciendola visible, no
 * restandole votos: aqui se listan las parejas de cuentas que coinciden en los mismos envios, en el mismo sentido y con pocos
 * minutos de diferencia, y las cuentas que votan un mismo envio desde la misma conexion (votes.fp; en el δ ya cuentan como una).
 * Solo informa; decidir es cosa de los moderadores. */
function votos_coordinados(PDO $pdo, int $dias = 7, int $ventanaMin = 10, int $minCoinc = 4): array {
    $pares = $pdo->prepare("SELECT a.user_id ua, b.user_id ub, ua.login la, ub.login lb, COUNT(*) n,
                                   SUM(a.value = 1) pos, MIN(a.created) desde, MAX(a.created) hasta,
                                   (SELECT COUNT(*) FROM votes x WHERE x.user_id = a.user_id AND x.created >= NOW() - INTERVAL ? DAY) na,
                                   (SELECT COUNT(*) FROM votes y WHERE y.user_id = b.user_id AND y.created >= NOW() - INTERVAL ? DAY) nb
                              FROM votes a JOIN votes b ON b.story_id = a.story_id AND b.user_id > a.user_id AND b.value = a.value
                                   AND ABS(TIMESTAMPDIFF(MINUTE, a.created, b.created)) <= ?
                              JOIN users ua ON ua.user_id = a.user_id JOIN users ub ON ub.user_id = b.user_id
                             WHERE a.created >= NOW() - INTERVAL ? DAY
                             GROUP BY a.user_id, b.user_id HAVING n >= ? ORDER BY n DESC, hasta DESC LIMIT 40");
    $pares->execute([$dias, $dias, $ventanaMin, $dias, $minCoinc]);
    $mismaConexion = $pdo->prepare("SELECT v.story_id, s.title, COUNT(DISTINCT v.user_id) cuentas, GROUP_CONCAT(DISTINCT u.login ORDER BY u.login SEPARATOR ', ') logins, MAX(v.created) ultimo
                                      FROM votes v JOIN users u ON u.user_id = v.user_id JOIN stories s ON s.story_id = v.story_id
                                     WHERE v.fp IS NOT NULL AND v.created >= NOW() - INTERVAL ? DAY
                                     GROUP BY v.story_id, v.fp HAVING cuentas > 1 ORDER BY cuentas DESC, ultimo DESC LIMIT 40");
    $mismaConexion->execute([$dias]);
    return ['pares' => $pares->fetchAll(), 'conexion' => $mismaConexion->fetchAll()];
}

/* ---- reclasificar envios de portada (12/11/2026, /moderacion -> Fuentes) ----
 * stories.portada se fija al enviar con el catalogo de ese momento (portada_de()) y el ciclo solo la recalcula mientras el envio esta
 * en el radar. Si un substack se da de alta como fuente despues, lo que ya habia llegado a portada o al archivo desde su dominio se
 * queda en «Medios». Esto compara lo guardado con lo que diria hoy el catalogo y deja corregirlo, dominio a dominio o todo de una vez. */
/** Dominios con envios (enlaces en portada o archivados) cuya portada guardada no es la que les daria hoy el catalogo:
 *  [['source' => dominio, 'de' => portada guardada, 'a' => la que toca, 'n' => envios, 'fuente' => nombre en el catalogo o '']]. */
function mod_portada_desfases(PDO $pdo): array {
    $rows = $pdo->query("SELECT LOWER(source) AS source, portada, COUNT(*) AS n FROM stories
                          WHERE content_type = 'link' AND status IN ('destacadas','archived') AND source IS NOT NULL AND source <> '' AND portada IS NOT NULL
                          GROUP BY LOWER(source), portada")->fetchAll();
    $nombres = [];
    try { foreach ($pdo->query("SELECT name, home FROM sources") as $f) if (($d = (string)source_of((string)$f['home'])) !== '' && !isset($nombres[$d])) $nombres[$d] = (string)$f['name']; }
    catch (Throwable $e) { /* sin catalogo */ }
    $out = [];
    foreach ($rows as $r) {
        $a = portada_de($pdo, ['content_type' => 'link', 'source' => (string)$r['source']]);
        if ($a === null || $a === $r['portada']) continue;
        $out[] = ['source' => (string)$r['source'], 'de' => (string)$r['portada'], 'a' => $a, 'n' => (int)$r['n'], 'fuente' => $nombres[(string)$r['source']] ?? ''];
    }
    usort($out, fn($x, $y) => [$y['n'], $x['source']] <=> [$x['n'], $y['source']]);
    return $out;
}
/** Pasa a su portada de hoy los envios desfasados de un dominio ('' = todos los dominios). Devuelve cuantos envios ha movido. */
function mod_portada_reclasifica(PDO $pdo, string $dom = ''): int {
    $n = 0;
    $up = $pdo->prepare("UPDATE stories SET portada = ? WHERE content_type = 'link' AND status IN ('destacadas','archived') AND LOWER(source) = ? AND portada = ?");
    foreach (mod_portada_desfases($pdo) as $d) {
        if ($dom !== '' && $d['source'] !== $dom) continue;
        $up->execute([$d['a'], $d['source'], $d['de']]);
        $n += $up->rowCount();
    }
    return $n;
}

/* ---- registro de moderación: textos legibles y ventanas emergentes (14/12/2026) --------------------------------- */

/** Partes visibles de una acción del registro: [página o '', acción]. */
function modlog_accion_partes(string $action): array {
    if ($action === 'moderacion:ia') return [t('Moderación'), 'item_ia'];
    if ($action === 'ips:consulta') return ['IPs', 'consulta'];
    if ($action === 'editar-envio') return ['', 'editar-envio'];
    if (str_starts_with($action, 'editar-envio:')) return ['', $action];
    $p = strpos($action, ':');
    if ($p === false) return ['', $action];
    $pag = substr($action, 0, $p);
    if ($pag === 'moderacion') $pag = t('Moderación');
    return [$pag, substr($action, $p + 1)];
}

function modlog_accion_html(string $action): string {
    [$pag, $act] = modlog_accion_partes($action);
    return ($pag !== '' ? '<span class="actpage">' . h($pag) . '</span><span class="actsep">›</span>' : '')
         . '<code class="actname" title="' . h($action) . '">' . h($act) . '</code>';
}

function modlog_tipo_item(?string $type): string {
    return ['story' => t('Envío'), 'comment' => t('Comentario'), 'chat' => t('Mensaje del chat')][(string)$type] ?? t('Elemento');
}

function modlog_resumen(string $txt, int $max = 140): string {
    $txt = trim((string)preg_replace('/\s+/u', ' ', $txt));
    return mb_strlen($txt) > $max ? rtrim(mb_substr($txt, 0, $max - 1)) . '…' : $txt;
}

function modlog_ips_detalle(string $detail): string {
    $d = trim($detail);
    if ($d === '') return '';
    if (preg_match('/^usuario #(\d+) (.+)$/u', $d, $m)) return t('Consultó las IPs de la cuenta %s (#%d)', $m[2], (int)$m[1]);
    if (preg_match('/^ip (.+)$/iu', $d, $m)) return t('Consultó la IP %s', $m[1]);
    if (preg_match('/^(.+) #(\d+)$/u', $d, $m)) return t('Consultó las IPs del %s #%d', $m[1], (int)$m[2]);
    return t('Consultó las IPs: %s', $d);
}

function modlog_resultado_humano(array $row): string {
    $action = (string)($row['action'] ?? '');
    $res = trim((string)($row['result'] ?? ''));
    $ref = (int)($row['ref_id'] ?? 0);
    $tipo = mb_strtolower(modlog_tipo_item($row['item_type'] ?? null), 'UTF-8');
    if ($action === 'moderacion:ia' && $ref > 0) {
        if ($res !== '' && preg_match('/^#(\d+):\s*(se queda|retirado)\.?$/u', $res, $m)) {
            if ($m[2] === 'se queda') return t('Se queda publicado: el %s #%d sigue visible.', $tipo, $ref);
            return !empty($row['undone']) ? t('Se retiró el %s #%d.', $tipo, $ref) : t('Se retira: el %s #%d deja de verse.', $tipo, $ref);
        }
        return $res;
    }
    if ($action === 'ips:consulta') return t('Solo consulta: no modifica nada.');
    if ($action === 'editar-envio' || str_starts_with($action, 'editar-envio:')) {
        if (str_contains($res, ' | ')) { $e = trim(explode(' | ', $res, 2)[1] ?? ''); if ($e !== '') return t('No se guardó: %s', $e); }
        return '';
    }
    return $res;
}

function modlog_campo_label(string $k, string $content_type = ''): string {
    $map = [
        'id' => t('ID'), 'title' => t('Titular'),
        'content' => ($content_type === 'article' ? t('Texto del artículo') : t('Entradilla')),
        'url' => t('Enlace'), 'source' => t('Medio'), 'topic' => t('Tema'), 'topic_id' => t('Tema'),
        'lang' => t('Idioma'), 'community' => t('Comunidad'), 'community_id' => t('Comunidad'),
        'forum' => t('Foro'), 'forum_id' => t('Foro'), 'motivo' => t('Motivo'), 'photo' => t('Foto'), 'image' => t('Foto'),
        'indexable' => t('Indexación'), 'status' => t('Estado'),
    ];
    return $map[$k] ?? $k;
}

function modlog_estado_envio(string $st): string {
    $m = ['nuevas' => t('en el radar'), 'destacadas' => t('en portada'), 'archived' => t('archivado'),
          'rejected' => t('retirado'), 'pending_mod' => t('pendiente'), 'discard' => t('eliminado')];
    return $m[$st] ?? $st;
}

function modlog_nombre_tema(PDO $pdo, $id): string {
    static $m = null;
    if ($m === null) { $m = []; try { foreach ($pdo->query("SELECT topic_id, name FROM topics") as $r) $m[(int)$r['topic_id']] = (string)$r['name']; } catch (Throwable $e) {} }
    $id = (int)$id;
    return $id > 0 ? ($m[$id] ?? "#$id") : '—';
}

function modlog_nombre_comunidad(PDO $pdo, $id): string {
    static $m = null;
    if ($m === null) { $m = []; try { foreach ($pdo->query("SELECT community_id, name FROM communities") as $r) $m[(int)$r['community_id']] = (string)$r['name']; } catch (Throwable $e) {} }
    $id = (int)$id;
    return $id > 0 ? ($m[$id] ?? "#$id") : t('— ninguna —');
}

function modlog_valor_campo(PDO $pdo, string $k, $v, string $content_type = ''): string {
    $s = (string)($v ?? '');
    if ($k === 'topic_id' || $k === 'topic') return modlog_nombre_tema($pdo, $s);
    if ($k === 'community_id' || $k === 'community') return modlog_nombre_comunidad($pdo, $s);
    if ($k === 'status') return modlog_estado_envio($s);
    if ($k === 'image' || $k === 'photo') return $s !== '' ? $s : t('(sin foto)');
    if ($k === 'content' && $s === '') return t('(vacía)');
    return $s;
}

/** Cambios de una edición a partir del snapshot de undo_ops: [story_id, fields => [[label, before, after], ...]]. */
function modlog_edit_cambios(PDO $pdo, array $row): array {
    $out = ['story_id' => 0, 'fields' => []];
    $data = json_decode((string)($row['undo_ops'] ?? ''), true);
    if (!is_array($data)) return $out;
    $op = null;
    foreach ((array)($data['ops'] ?? []) as $o) {
        if (($o['table'] ?? '') === 'stories' && ($o['t'] ?? '') === 'set' && !empty($o['set'])) { $op = $o; break; }
    }
    if (!$op) return $out;
    $sid = (int)($op['id'] ?? 0); $out['story_id'] = $sid;
    $ct = '';
    try { $q = $pdo->prepare("SELECT content_type FROM stories WHERE story_id = ?"); $q->execute([$sid]); $ct = (string)$q->fetchColumn(); } catch (Throwable $e) {}
    $set = (array)$op['set']; $was = (array)($op['was'] ?? []);
    foreach (['title', 'content', 'url', 'source', 'topic_id', 'community_id', 'lang', 'image', 'forum_id', 'indexable', 'status'] as $col) {
        if (!array_key_exists($col, $set) || !array_key_exists($col, $was)) continue;
        $a = (string)($set[$col] ?? ''); $b = (string)($was[$col] ?? '');
        if ($a === $b) continue;
        $out['fields'][] = ['label' => modlog_campo_label($col, $ct), 'before' => modlog_valor_campo($pdo, $col, $a, $ct), 'after' => modlog_valor_campo($pdo, $col, $b, $ct)];
    }
    return $out;
}

/** Trocea un detail con formato campo=valor · campo=valor (ediciones antiguas). */
function modlog_campos_de_detalle(PDO $pdo, string $detail, string $content_type = ''): array {
    $out = [];
    if (trim($detail) === '') return $out;
    $parts = preg_split('/\s+·\s+(?=[A-Za-z_][A-Za-z0-9_]*=)/u', trim($detail)) ?: [$detail];
    foreach ($parts as $p) {
        $pos = strpos($p, '=');
        if ($pos === false) { $out[] = ['label' => '', 'value' => $p]; continue; }
        $k = substr($p, 0, $pos); $v = substr($p, $pos + 1);
        $out[] = ['label' => modlog_campo_label($k, $content_type), 'value' => modlog_valor_campo($pdo, $k, $v, $content_type)];
    }
    return $out;
}

/** Datos del elemento de un item_ia para la ventana «Ver elemento». */
function modlog_item_info(PDO $pdo, string $type, int $id): ?array {
    try {
        if ($type === 'story') {
            $q = $pdo->prepare("SELECT s.story_id, s.title, s.url, s.content, s.content_type, s.status, s.sent_date, u.login, s.author_alias
                                  FROM stories s LEFT JOIN users u ON u.user_id = s.user_id WHERE s.story_id = ?");
            $q->execute([$id]); $r = $q->fetch(); if (!$r) return null;
            $login = (string)($r['login'] ?? '');
            $alias = trim((string)($r['author_alias'] ?? ''));
            return ['id' => $id, 'kind' => ($r['content_type'] === 'article' ? t('Artículo') : t('Envío')),
                    'autor' => $login !== '' ? $login : ($alias !== '' ? $alias : t('Anónimo')), 'autor_login' => $login,
                    'title' => (string)$r['title'], 'url' => (string)($r['url'] ?? ''), 'text' => (string)($r['content'] ?? ''),
                    'text_label' => ($r['content_type'] === 'article' ? t('Texto del artículo') : t('Entradilla')),
                    'when' => date('d/m/Y H:i', strtotime((string)$r['sent_date'])), 'link' => "/hilo/$id", 'status' => (string)$r['status']];
        }
        if ($type === 'comment') {
            $q = $pdo->prepare("SELECT c.comment_id, c.content, c.content_orig, c.deleted, c.status, c.created, c.story_id, s.title AS story_title, u.login, c.alias
                                  FROM comments c JOIN stories s ON s.story_id = c.story_id LEFT JOIN users u ON u.user_id = c.user_id WHERE c.comment_id = ?");
            $q->execute([$id]); $r = $q->fetch(); if (!$r) return null;
            $txt = (string)($r['content'] ?? ''); $orig = trim((string)($r['content_orig'] ?? ''));
            if ($orig !== '' && ((int)$r['deleted'] === 1 || $txt === '' || $txt === DDD_DELETED_TXT)) $txt = $orig;
            $login = (string)($r['login'] ?? ''); $alias = trim((string)($r['alias'] ?? ''));
            return ['id' => $id, 'kind' => t('Comentario'), 'autor' => $login !== '' ? $login : ($alias !== '' ? $alias : t('Anónimo')), 'autor_login' => $login,
                    'story_title' => (string)$r['story_title'], 'text' => $txt, 'text_label' => t('Texto del comentario'),
                    'when' => date('d/m/Y H:i', strtotime((string)$r['created'])), 'link' => "/hilo/" . (int)$r['story_id'] . "#c$id", 'status' => (string)$r['status']];
        }
        if ($type === 'chat') {
            $q = $pdo->prepare("SELECT c.msg_id, c.content, c.content_orig, c.deleted, c.status, c.created, u.login, c.alias
                                  FROM chat c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.msg_id = ?");
            $q->execute([$id]); $r = $q->fetch(); if (!$r) return null;
            $txt = (string)($r['content'] ?? ''); $orig = trim((string)($r['content_orig'] ?? ''));
            if ($orig !== '' && ((int)$r['deleted'] === 1 || $txt === '')) $txt = $orig;
            $login = (string)($r['login'] ?? ''); $alias = trim((string)($r['alias'] ?? ''));
            return ['id' => $id, 'kind' => t('Mensaje del chat'), 'autor' => $login !== '' ? $login : ($alias !== '' ? $alias : t('Anónimo')), 'autor_login' => $login,
                    'text' => $txt, 'text_label' => t('Texto'), 'when' => date('d/m/Y H:i', strtotime((string)$r['created'])),
                    'link' => "/chat?m=$id#m$id", 'status' => (string)$r['status']];
        }
    } catch (Throwable $e) {}
    return null;
}

/** La opinión de la IA que llevó al elemento hasta esta decisión (del snapshot de mod_queue o de la cola). */
function modlog_ia_motivo(PDO $pdo, array $r): string {
    $mq = null;
    $data = json_decode((string)($r['undo_ops'] ?? ''), true);
    foreach ((array)($data['ops'] ?? []) as $op) if (($op['table'] ?? '') === 'mod_queue' && ($op['t'] ?? '') === 'set' && !empty($op['set'])) { $mq = (array)$op['set']; break; }
    if (!$mq) {
        try { $q = $pdo->prepare("SELECT * FROM mod_queue WHERE item_type = ? AND ref_id = ? ORDER BY item_id DESC LIMIT 1"); $q->execute([(string)($r['item_type'] ?? ''), (int)($r['ref_id'] ?? 0)]); $mq = $q->fetch() ?: null; } catch (Throwable $e) { $mq = null; }
    }
    return $mq ? (string)mod_note_line($mq) : '';
}

function modlog_dlg_head(array $r, string $mid): string {
    return '<div class="modmodal-head"><div class="mm-date">' . h(date('d/m/Y H:i', strtotime((string)$r['created']))) . ' · ' . h(hace((string)$r['created'])) . ' · ' . h((string)$r['login'])
         . '</div><div class="mm-act">' . $mid . '</div></div>';
}

function modlog_dlg_item(PDO $pdo, array $r, ?array $it, bool $puede, string $accion_html): string {
    $lid = (int)$r['log_id']; $res = (string)($r['result'] ?? ''); $undone = !empty($r['undone']);
    $retirado = (bool)preg_match('/retirad/i', $res) && !preg_match('/se queda/i', $res);
    $badge = $retirado ? '<span class="retbadge">' . h(t('Elemento retirado')) . '</span>' : '<span class="keepbadge">' . h(t('Se queda')) . '</span>';
    $o = '<dialog class="modmodal" id="mlog' . $lid . '"><div class="modmodal-wrap"><button class="modmodal-close" type="button" data-close aria-label="' . h(t('Cerrar')) . '">×</button>'
       . modlog_dlg_head($r, $accion_html . $badge) . '<div class="modmodal-body">';
    if ($it) {
        $o .= '<section class="mm-sec"><div class="mm-sec-title"><h4>' . h(t('Elemento')) . ' #' . (int)$it['id'] . '</h4></div><dl class="mm-kv">';
        $o .= '<dt>' . h(t('Tipo')) . '</dt><dd>' . h((string)$it['kind']) . '</dd>';
        $autor = $it['autor_login'] !== '' ? '<a href="/u/' . rawurlencode((string)$it['autor_login']) . '">' . h((string)$it['autor']) . '</a>' : h((string)$it['autor']);
        $o .= '<dt>' . h(t('Autor')) . '</dt><dd>' . $autor . '</dd>';
        if (!empty($it['title'])) $o .= '<dt>' . h(t('Título')) . '</dt><dd>' . h((string)$it['title']) . '</dd>';
        if (!empty($it['story_title'])) $o .= '<dt>' . h(t('Hilo')) . '</dt><dd>' . h((string)$it['story_title']) . '</dd>';
        if (!empty($it['url'])) $o .= '<dt>' . h(t('Enlace')) . '</dt><dd><a href="' . h((string)$it['url']) . '" target="_blank" rel="noopener nofollow">' . h((string)$it['url']) . '</a></dd>';
        if (!empty($it['when'])) $o .= '<dt>' . h(t('Cuándo')) . '</dt><dd>' . h((string)$it['when']) . '</dd>';
        $o .= '</dl></section>';
        if (trim((string)$it['text']) !== '') $o .= '<section class="mm-sec"><div class="mm-sec-title"><h4>' . h((string)$it['text_label']) . '</h4></div><p class="mm-content plain">' . h((string)$it['text']) . '</p></section>';
    } else {
        $o .= '<p class="mm-note">' . h(t('No se ha podido leer el elemento.')) . '</p>';
    }
    $mot = modlog_ia_motivo($pdo, $r);
    if ($mot !== '') $o .= '<section class="mm-sec"><div class="mm-sec-title"><h4>' . h(t('Por qué se señaló')) . '</h4></div><p class="mm-content plain">' . h($mot) . '</p></section>';
    if ($retirado) $o .= '<p class="mm-note">' . h($undone ? t('La retirada ya se deshizo.') : t('Este contenido está retirado y ya no se ve en el sitio. Aquí lo ves tal como estaba antes de la retirada.')) . '</p>';
    else $o .= '<p class="mm-note">' . h(t('Este contenido sigue publicado y visible en el sitio.')) . '</p>';
    if ($retirado && !$undone && !$puede && !empty($r['undo_ops'])) $o .= '<p class="mm-note">' . h(t('Solo un administrador puede deshacer esta retirada.')) . '</p>';
    $o .= '<div class="mm-foot"><button class="btn" type="button" data-close>' . h(t('Cerrar')) . '</button>';
    if ($it && (!$retirado || $undone) && !empty($it['link'])) $o .= '<a class="btn" href="' . h((string)$it['link']) . '" target="_blank" rel="noopener">' . h(t('Ver en el sitio')) . '</a>';
    if ($retirado && !$undone && $puede) $o .= '<form method="post" style="display:inline"><input type="hidden" name="act" value="registro_deshacer"><input type="hidden" name="t" value="registro"><input type="hidden" name="log_id" value="' . $lid . '"><button class="btn danger">' . h(t('Deshacer retirada')) . '</button></form>';
    $o .= '</div></div></div></dialog>';
    return $o;
}

function modlog_dlg_edit(PDO $pdo, array $r, array $edit, string $accion_html, bool $puede, int $story_id): string {
    $lid = (int)$r['log_id']; $fields = (array)($edit['fields'] ?? []);
    $o = '<dialog class="modmodal" id="mlog' . $lid . '"><div class="modmodal-wrap"><button class="modmodal-close" type="button" data-close aria-label="' . h(t('Cerrar')) . '">×</button>'
       . modlog_dlg_head($r, $accion_html) . '<div class="modmodal-body">';
    if ($fields) {
        $o .= '<section class="mm-sec"><div class="mm-sec-title"><h4>' . h(t('Campos modificados')) . '</h4></div><dl class="mm-kv changes">';
        foreach ($fields as $f) {
            $o .= '<dt>' . h((string)$f['label']) . '</dt><dd><div class="mm-diff">'
                . '<div class="diff-row old"><span class="diff-tag">' . h(t('Antes')) . '</span><span>' . h((string)$f['before']) . '</span></div>'
                . '<div class="diff-row new"><span class="diff-tag">' . h(t('ahora')) . '</span><span>' . h((string)$f['after']) . '</span></div>'
                . '</div></dd>';
        }
        $o .= '</dl></section><p class="mm-note">' . h(t('Solo se muestran los campos que cambiaron, con su valor anterior y el nuevo.')) . '</p>';
    } else {
        $ct = '';
        if ($story_id > 0) { try { $q = $pdo->prepare("SELECT content_type FROM stories WHERE story_id = ?"); $q->execute([$story_id]); $ct = (string)$q->fetchColumn(); } catch (Throwable $e) {} }
        $campos = modlog_campos_de_detalle($pdo, (string)($r['detail'] ?? ''), $ct);
        if ($campos) {
            $o .= '<section class="mm-sec"><div class="mm-sec-title"><h4>' . h(t('Campos enviados')) . '</h4></div><dl class="mm-kv">';
            foreach ($campos as $c) $o .= '<dt>' . h((string)$c['label']) . '</dt><dd>' . h((string)$c['value']) . '</dd>';
            $o .= '</dl></section>';
        }
        $o .= '<p class="mm-note">' . h(t('Este registro es anterior: no se guardó el valor anterior de esta edición.')) . '</p>';
    }
    $o .= '<div class="mm-foot"><button class="btn" type="button" data-close>' . h(t('Cerrar')) . '</button>';
    if ($story_id > 0) $o .= '<a class="btn" href="/hilo/' . $story_id . '">' . h(t('Ir al hilo #%d', $story_id)) . '</a>';
    if ($puede) $o .= '<form method="post" style="display:inline"><input type="hidden" name="act" value="registro_deshacer"><input type="hidden" name="t" value="registro"><input type="hidden" name="log_id" value="' . $lid . '"><button class="btn danger">' . h(($r['action'] ?? '') === 'editar-envio' ? t('Deshacer edición') : t('Deshacer')) . '</button></form>';
    $o .= '</div></div></div></dialog>';
    return $o;
}

function modlog_dlg_text(array $r, string $accion_html): string {
    $lid = (int)$r['log_id']; $d = (string)($r['detail'] ?? ''); $res = (string)($r['result'] ?? '');
    $o = '<dialog class="modmodal" id="mlog' . $lid . '"><div class="modmodal-wrap"><button class="modmodal-close" type="button" data-close aria-label="' . h(t('Cerrar')) . '">×</button>'
       . modlog_dlg_head($r, $accion_html) . '<div class="modmodal-body">';
    if ($d !== '') $o .= '<section class="mm-sec"><div class="mm-sec-title"><h4>' . h(t('Detalle')) . '</h4><button class="mm-copy" type="button" data-copy="mlog' . $lid . 'd" data-copied="' . h(t('Copiado')) . '">' . h(t('Copiar')) . '</button></div><pre class="mm-content" id="mlog' . $lid . 'd">' . h($d) . '</pre></section>';
    if ($res !== '') $o .= '<section class="mm-sec"><div class="mm-sec-title"><h4>' . h(t('Resultado')) . '</h4><button class="mm-copy" type="button" data-copy="mlog' . $lid . 'r" data-copied="' . h(t('Copiado')) . '">' . h(t('Copiar')) . '</button></div><pre class="mm-content" id="mlog' . $lid . 'r">' . h($res) . '</pre></section>';
    $o .= '<div class="mm-foot"><button class="btn" type="button" data-close>' . h(t('Cerrar')) . '</button></div></div></div></dialog>';
    return $o;
}
