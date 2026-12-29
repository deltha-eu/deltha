<?php
/**
 * lib/oncf-out.php — lo que Deltha ENVIA por ONCF (migra-240): la salud de los pares, la negociacion que inicia Deltha
 * (federation.request → accepted → federation.confirm), las pausas (control) y la cola de salida de comentarios.
 * Lo comun y lo que se recibe esta en lib/oncf.php. Todo lo mueve el cron: oncf_tick() en scripts/promocionar.php.
 *
 * Que sale: comentarios de registrados (nunca anonimos ni federados) publicados en envios de tipo enlace con URL https, pasados
 * oncf_out_delay_min minutos, y solo los escritos despues de activar la relacion con cada par (no hay envio retroactivo).
 * Una respuesta a un comentario de otro sitio sale solo hacia ese sitio y solo si se acordo con el (cross_replies).
 * Las ediciones salen como update y lo borrado u oculto como delete, que es para siempre: un comentario que la moderacion
 * oculta y luego repone no vuelve a los otros sitios (el protocolo no deja reutilizar un identificador).
 */
declare(strict_types=1);
require_once __DIR__ . '/oncf.php';

/* ---- pares ----------------------------------------------------------------------------------------------------------------- */
function oncf_peer_id(PDO $pdo, int $id): ?array { $q = $pdo->prepare("SELECT * FROM oncf_peers WHERE peer_id = ?"); $q->execute([$id]); return $q->fetch() ?: null; }
/** Crea la fila del par si no existe (con su documento de descubrimiento recien leido) y la devuelve. */
function oncf_peer_alta(PDO $pdo, string $domain, array $disc): array {
    $pdo->prepare("INSERT INTO oncf_peers (domain, discovery, discovery_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE discovery = VALUES(discovery), discovery_at = NOW()")->execute([$domain, oncf_json($disc)]);
    return oncf_peer($pdo, $domain);
}
/** Capacidades del par: las efectivas que dio en su ultima salud y, si aun no hay, las de su documento. */
function oncf_peer_caps(array $peer): array {
    $h = json_decode((string)($peer['health'] ?? ''), true);
    if (is_array($h['capabilities'] ?? null)) return $h['capabilities'];
    return (array)(oncf_peer_disc($peer)['capabilities'] ?? []);
}
/** Pregunta la salud al par (15) y apunta si la relacion sigue en pie: autorizado y con los mismos identificadores. */
function oncf_health_poll(PDO $pdo, array $peer): bool {
    $disc = oncf_discovery_de($pdo, (string)$peer['domain']);
    $url = $disc['endpoints']['health'] ?? null;
    if (!$url) { $pdo->prepare("UPDATE oncf_peers SET health_at = NOW(), health_ok = 0, health_err = ? WHERE peer_id = ?")->execute(['sin documento de descubrimiento', $peer['peer_id']]); return false; }
    $r = oncf_post($pdo, (string)$peer['domain'], $disc, $url, oncf_json(['protocol_version' => ONCF_VER, 'requesting_domain' => oncf_domain()]));
    $ok = false; $err = $r['err'];
    if ($r['ok'] && $r['http'] === 200) {
        $j = $r['json'];
        if (empty($j['authorized'])) $err = 'el par dice que Deltha no esta autorizada';
        elseif (($j['relationship_id'] ?? null) !== $peer['relationship_id'] || ($j['agreement_id'] ?? null) !== $peer['agreement_id']) $err = 'el par tiene otros identificadores de relacion o de acuerdo';
        else { $ok = true; $err = ''; }
        $pdo->prepare("UPDATE oncf_peers SET health = ?, health_at = NOW(), health_ok = ?, health_err = ? WHERE peer_id = ?")->execute([oncf_json($j), (int)$ok, $err !== '' ? $err : null, $peer['peer_id']]);
    } else {
        if ($err === '') $err = 'HTTP ' . $r['http'] . ' ' . (string)($r['json']['code'] ?? '');
        $pdo->prepare("UPDATE oncf_peers SET health_at = NOW(), health_ok = 0, health_err = ? WHERE peer_id = ?")->execute([mb_substr($err, 0, 255), $peer['peer_id']]);
    }
    if (!$ok) oncf_log($pdo, 'out', (string)$peer['domain'], 'health', $r['http'], (string)($r['json']['code'] ?? ''), '', $err);
    return $ok;
}
/** Anuncia al par que Deltha pausa o reanuda sus envios (16) y lo apunta. La pausa local vale aunque el aviso no llegue. */
function oncf_control_envia(PDO $pdo, array $peer, bool $pausa, string $motivo = ''): string {
    $pdo->prepare("UPDATE oncf_peers SET out_paused = ?, ctl_seq_out = ctl_seq_out + 1 WHERE peer_id = ?")->execute([(int)$pausa, $peer['peer_id']]);
    $seq = (int)$peer['ctl_seq_out'] + 1;
    if ($peer['status'] !== 'activa') return '';
    $disc = oncf_discovery_de($pdo, (string)$peer['domain']);
    if (empty($disc['endpoints']['control'])) return 'no se pudo avisar: sin documento de descubrimiento';
    $body = oncf_json(['protocol_version' => ONCF_VER, 'operation' => $pausa ? 'federation.pause' : 'federation.resume', 'operation_id' => oncf_uuid(),
                       'control_sequence' => $seq, 'reason' => $motivo !== '' ? mb_substr($motivo, 0, 300) : ($pausa ? 'paused by administrator' : 'resumed by administrator'), 'timestamp' => oncf_ts()]);
    $r = oncf_post($pdo, (string)$peer['domain'], $disc, $disc['endpoints']['control'], $body);
    oncf_log($pdo, 'out', (string)$peer['domain'], $pausa ? 'federation.pause' : 'federation.resume', $r['http'], (string)($r['json']['code'] ?? ''), '', $r['err']);
    if ($r['ok'] && $r['http'] === 200 && ($r['json']['code'] ?? '') === 'stale_operation') {   // el par ya tenia un numero de control mayor: se le alcanza y se repite una vez
        $q = $pdo->prepare("UPDATE oncf_peers SET ctl_seq_out = ctl_seq_out + 1000 WHERE peer_id = ?"); $q->execute([$peer['peer_id']]);
        return 'el par ignoro el aviso por llegar con un numero de control atrasado; vuelve a pulsar el boton';
    }
    return $r['ok'] && $r['http'] === 200 ? '' : 'no se pudo avisar al par: ' . ($r['err'] !== '' ? $r['err'] : 'HTTP ' . $r['http'] . ' ' . (string)($r['json']['code'] ?? ''));
}

/* ---- negociacion que inicia Deltha (13.3, lado A) -------------------------------------------------------------------------- */
/** Pide federarse con un dominio. Devuelve '' o el motivo por el que no se pudo. La solicitud queda guardada y el cron la sondea. */
function oncf_pedir(PDO $pdo, string $domain): string {
    $domain = strtolower(trim($domain));
    if (!oncf_es_dominio($domain) || $domain === oncf_domain()) return 'Ese dominio no es valido.';
    try { $disc = oncf_discovery_fetch($domain); } catch (Throwable $e) { return "No se pudo leer https://$domain/.well-known/oncf.json: " . $e->getMessage(); }
    $ep = $disc['endpoints']['federation_requests'] ?? null;
    if (empty($disc['supports_automatic_federation']) || !is_string($ep) || !preg_match('~^https://[^?#\s]+$~', $ep)) return "$domain no admite solicitudes automaticas: hay que acordarlo a mano y usar «activar a mano».";
    $peer = oncf_peer_alta($pdo, $domain, $disc);
    if (in_array($peer['status'], ['activa', 'preparada'], true)) return "Ya hay una relacion con $domain. Para cambiarla, revocala antes.";
    $q = $pdo->prepare("SELECT COUNT(*) FROM oncf_requests WHERE peer_domain = ? AND state IN ('pending','accepted')"); $q->execute([$domain]);
    if ((int)$q->fetchColumn() > 0) return "Ya hay una negociacion abierta con $domain.";
    $opid = oncf_uuid();
    $msg = ['protocol_version' => ONCF_VER, 'operation' => 'federation.request', 'operation_id' => $opid, 'requesting_domain' => oncf_domain(), 'target_domain' => $domain];
    if ($c = oncf_contactos()) $msg['contact_emails'] = $c;
    $pdo->prepare("INSERT INTO oncf_requests (direction, peer_domain, operation_id, state, body, endpoint, next_poll) VALUES ('out', ?, ?, 'pending', ?, ?, NOW())")->execute([$domain, $opid, oncf_json($msg), $ep]);
    $q = $pdo->prepare("SELECT * FROM oncf_requests WHERE direction = 'out' AND operation_id = ?"); $q->execute([$opid]);
    return oncf_req_sondea($pdo, $q->fetch());
}
/** Reenvia la solicitud original (mismo cuerpo, mismo id) para saber en que estado esta en el otro lado. '' o el error. */
function oncf_req_sondea(PDO $pdo, array $req): string {
    $domain = (string)$req['peer_domain'];
    $disc = oncf_discovery_de($pdo, $domain);
    $r = oncf_post($pdo, $domain, (array)$disc, (string)$req['endpoint'], (string)$req['body']);
    $j = $r['json'];
    oncf_log($pdo, 'out', $domain, 'federation.request', $r['http'], (string)($j['code'] ?? ''), (string)$req['operation_id'], $r['err']);
    if (!$r['ok']) { $pdo->prepare("UPDATE oncf_requests SET last_code = ?, next_poll = NOW() + INTERVAL 10 MINUTE WHERE req_id = ?")->execute([mb_substr('sin respuesta valida: ' . $r['err'], 0, 60), $req['req_id']]); return $r['err']; }
    $code = (string)($j['code'] ?? '');
    $st = $j['request_state'] ?? null;
    if (!in_array($st, ['pending', 'accepted', 'confirmed', 'rejected', 'expired', 'cancelled'], true) || ($j['operation_id'] ?? null) !== $req['operation_id']) {
        // sin estado: conflicto, relacion ya existente, solicitudes cerradas…
        $fin = $r['http'] === 409 ? 'rejected' : $req['state'];
        $pdo->prepare("UPDATE oncf_requests SET state = ?, last_code = ?, decided_at = IF(? = 'rejected', UTC_TIMESTAMP(), decided_at), next_poll = IF(? = 'rejected', NULL, NOW() + INTERVAL 1 HOUR) WHERE req_id = ?")
            ->execute([$fin, mb_substr($code !== '' ? $code : 'HTTP ' . $r['http'], 0, 60), $fin, $fin, $req['req_id']]);
        return "$domain respondio «" . ($code !== '' ? $code : 'HTTP ' . $r['http']) . '»';
    }
    if ($st === 'accepted' && !oncf_es_uuid($j['agreement_id'] ?? null)) return "$domain acepto sin agreement_id";
    $utc = fn($k) => ($t = oncf_ts_parse($j[$k] ?? null)) !== null ? gmdate('Y-m-d H:i:s', $t) : null;
    if ($req['confirm_done'] && $st !== 'confirmed') $st = 'confirmed';   // ya verificamos la confirmacion: un sondeo viejo no la deshace
    $espera = in_array($st, ['pending', 'accepted'], true) ? max(60, (int)($j['retry_after'] ?? 300)) : null;
    $pdo->prepare("UPDATE oncf_requests SET state = ?, agreement_id = COALESCE(?, agreement_id), approved_at = COALESCE(?, approved_at), decided_at = COALESCE(?, decided_at), expires_at = COALESCE(?, expires_at),
                          contact_emails = COALESCE(?, contact_emails), last_code = ?, next_poll = " . ($espera ? "NOW() + INTERVAL $espera SECOND" : 'NULL') . " WHERE req_id = ?")
        ->execute([$st, in_array($st, ['accepted', 'confirmed'], true) ? ($j['agreement_id'] ?? null) : null, $utc('approved_at'), $utc('decided_at'), $utc('expires_at'),
                   is_array($j['contact_emails'] ?? null) ? mb_substr(implode(', ', array_filter($j['contact_emails'], 'is_string')), 0, 1400) : null, mb_substr($code, 0, 60), $req['req_id']]);
    return '';
}
/** El administrador ha aprobado las mismas reglas que acepto el otro sitio: se prepara la entrada (Deltha ya admite lo suyo,
 *  aun no envia) y se manda federation.confirm. '' o el error. */
function oncf_confirmar(PDO $pdo, int $req_id): string {
    $q = $pdo->prepare("SELECT * FROM oncf_requests WHERE req_id = ? AND direction = 'out'"); $q->execute([$req_id]);
    if (!($req = $q->fetch())) return 'Esa solicitud no existe.';
    if ($req['state'] !== 'accepted' || !oncf_es_uuid($req['agreement_id'])) return 'La solicitud aun no esta aceptada por el otro sitio.';
    if ($req['expires_at'] !== null && strtotime($req['expires_at'] . ' UTC') <= time()) return 'La solicitud ha caducado.';
    $peer = oncf_peer($pdo, (string)$req['peer_domain']);
    if (!$peer) return 'No hay ficha de ese par.';
    if ($peer['status'] === 'activa') return 'Ya hay una relacion activa con ese par.';
    $pdo->prepare("UPDATE oncf_peers SET status = 'preparada', relationship_id = ?, agreement_id = ?, prepared_until = ?, out_paused = 1, in_accepting = 1, health_ok = 0 WHERE peer_id = ?")
        ->execute([$req['operation_id'], $req['agreement_id'], $req['expires_at'], $peer['peer_id']]);
    if (!$req['confirm_id']) {
        $cid = oncf_uuid();
        $body = oncf_json(['protocol_version' => ONCF_VER, 'operation' => 'federation.confirm', 'operation_id' => $cid, 'requesting_domain' => oncf_domain(), 'target_domain' => $req['peer_domain'],
                           'request_operation_id' => $req['operation_id'], 'agreement_id' => $req['agreement_id']]);
        $pdo->prepare("UPDATE oncf_requests SET confirm_id = ?, confirm_body = ? WHERE req_id = ?")->execute([$cid, $body, $req_id]);
        $req['confirm_id'] = $cid; $req['confirm_body'] = $body;
    }
    return oncf_confirm_envia($pdo, $req);
}
/** Manda (o reintenta, con el mismo id y el mismo cuerpo) la confirmacion. Verificada la respuesta, la relacion queda activa;
 *  Deltha no envia nada hasta que el par, preguntado por su salud, devuelva los mismos identificadores. */
function oncf_confirm_envia(PDO $pdo, array $req): string {
    $domain = (string)$req['peer_domain'];
    $disc = oncf_discovery_de($pdo, $domain);
    $r = oncf_post($pdo, $domain, (array)$disc, (string)$req['endpoint'], (string)$req['confirm_body']);
    $j = $r['json']; $code = (string)($j['code'] ?? '');
    oncf_log($pdo, 'out', $domain, 'federation.confirm', $r['http'], $code, (string)$req['operation_id'], $r['err']);
    if (!$r['ok']) return 'La confirmacion no ha recibido una respuesta valida (' . $r['err'] . '); se reintentara sola.';
    if ($r['http'] === 200 && $code === 'federation_confirmed' && ($j['relationship_id'] ?? null) === $req['operation_id'] && ($j['agreement_id'] ?? null) === $req['agreement_id']) {
        $pdo->prepare("UPDATE oncf_requests SET state = 'confirmed', confirm_done = 1, decided_at = UTC_TIMESTAMP(), last_code = ?, next_poll = NULL WHERE req_id = ?")->execute([$code, $req['req_id']]);
        $pdo->prepare("UPDATE oncf_peers SET status = 'activa', prepared_until = NULL, out_paused = 0, active_since = COALESCE(active_since, NOW()), health_at = NULL, health_ok = 0 WHERE domain = ?")->execute([$domain]);
        if ($peer = oncf_peer($pdo, $domain)) oncf_health_poll($pdo, $peer);
        return '';
    }
    if ($r['http'] === 409 || $r['http'] === 404 || $r['http'] === 400) {   // definitivo para este id: se deshace la preparacion; otra confirmacion llevara otro id
        $pdo->prepare("UPDATE oncf_requests SET confirm_id = NULL, confirm_body = NULL, last_code = ? WHERE req_id = ?")->execute([mb_substr($code, 0, 60), $req['req_id']]);
        $pdo->prepare("UPDATE oncf_peers SET status = 'ninguna', relationship_id = NULL, prepared_until = NULL WHERE domain = ? AND status = 'preparada'")->execute([$domain]);
        return "$domain rechazo la confirmacion: «{$code}».";
    }
    return "$domain respondio HTTP {$r['http']} «{$code}»; se reintentara sola.";
}
/** Retira una solicitud propia aun sin confirmar. */
function oncf_cancelar(PDO $pdo, int $req_id): string {
    $q = $pdo->prepare("SELECT * FROM oncf_requests WHERE req_id = ? AND direction = 'out'"); $q->execute([$req_id]);
    if (!($req = $q->fetch()) || !in_array($req['state'], ['pending', 'accepted'], true)) return 'Esa solicitud ya no se puede cancelar.';
    if ($req['confirm_id'] && !$req['confirm_done']) return 'Hay una confirmacion en curso: espera a que se resuelva.';
    if (!$req['cancel_id']) {
        $cid = oncf_uuid();
        $body = oncf_json(['protocol_version' => ONCF_VER, 'operation' => 'federation.cancel', 'operation_id' => $cid, 'requesting_domain' => oncf_domain(), 'target_domain' => $req['peer_domain'], 'request_operation_id' => $req['operation_id']]);
        $pdo->prepare("UPDATE oncf_requests SET cancel_id = ?, cancel_body = ? WHERE req_id = ?")->execute([$cid, $body, $req_id]);
        $req['cancel_body'] = $body;
    }
    $pdo->prepare("UPDATE oncf_peers SET status = 'ninguna', relationship_id = NULL, prepared_until = NULL WHERE domain = ? AND status = 'preparada'")->execute([$req['peer_domain']]);
    $r = oncf_post($pdo, (string)$req['peer_domain'], (array)oncf_discovery_de($pdo, (string)$req['peer_domain']), (string)$req['endpoint'], (string)$req['cancel_body']);
    $code = (string)($r['json']['code'] ?? '');
    oncf_log($pdo, 'out', (string)$req['peer_domain'], 'federation.cancel', $r['http'], $code, (string)$req['operation_id'], $r['err']);
    if (!$r['ok']) return 'La cancelacion no ha recibido una respuesta valida (' . $r['err'] . '). Vuelve a pulsar «cancelar» mas tarde.';
    if ($r['http'] === 200 || $r['http'] === 404) { $pdo->prepare("UPDATE oncf_requests SET state = 'cancelled', decided_at = UTC_TIMESTAMP(), last_code = ?, next_poll = NULL WHERE req_id = ?")->execute([$code, $req_id]); return ''; }
    return oncf_req_sondea($pdo, $req) ?: "El otro sitio respondio «{$code}».";
}

/* ---- el comentario que sale ------------------------------------------------------------------------------------------------ */
/** Identificador opaco y estable del autor (4.4): no es el nick ni el numero de cuenta, y no se puede deshacer sin el secreto. */
function oncf_author_id(int $uid): string { global $DDD_SECRET; return substr(hash_hmac('sha256', 'oncf-autor|' . $uid, $DDD_SECRET), 0, 32); }
/** Texto de un comentario de Deltha en texto plano (4.5): fuera las marcas de negrita y cursiva; los enlaces [texto](url) quedan
 *  como «texto (url)» y ademas se devuelven aparte para el campo links. Las citas (>) y los @nick se dejan como estan. */
function oncf_plano(string $content): array {
    $links = [];
    $t = str_replace(["\r\n", "\r"], "\n", $content);
    $t = preg_replace_callback('~\[([^\[\]]{1,200})\]\((https?://[^\s()<>]+)\)~u', function ($m) use (&$links) {
        if (str_starts_with($m[2], 'https://') && strlen($m[2]) <= 2048 && count($links) < 10) $links[] = ['url' => $m[2], 'title' => $m[1]];
        return $m[1] === $m[2] ? $m[2] : $m[1] . ' (' . $m[2] . ')';
    }, $t);
    $t = preg_replace('~\*\*(?=\S)(.+?)(?<=\S)\*\*~su', '$1', (string)$t);
    $t = preg_replace('~(?<![\w*])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\w*])~u', '$1', (string)$t);
    return [trim((string)$t), $links];
}
/** Objeto comment de un comentario de Deltha para un par. $c = fila de comments con login, avatar y s_lang; $l = fila de oncf_local. */
function oncf_comment_json(array $c, array $l, array $peer, ?string $reply_to, bool $update = false): array {
    $caps = oncf_peer_caps($peer);
    [$txt, $links] = oncf_plano((string)$c['content']);
    $lang = 'und';   // idioma del comentario; si no esta claro, el del envio; si tampoco, «und» (4.6)
    foreach ([lang_detect($txt), (string)($c['s_lang'] ?? '')] as $cand) if (preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $cand)) { $lang = $cand; break; }
    $id = $l['uuid'] . '@' . oncf_domain();
    $imgs = [];
    if (!empty($c['image']) && !empty($caps['supports_images'])) {
        $ext = strtolower(pathinfo((string)$c['image'], PATHINFO_EXTENSION));
        $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif'][$ext] ?? null;
        if ($mime) $imgs[] = ['url' => oncf_base() . '/media/' . str_replace('%2F', '/', rawurlencode((string)$c['image'])), 'mime_type' => $mime];
    }
    if (empty($caps['supports_links'])) $links = [];
    $edit = !empty($c['edited_at']) ? gmdate('Y-m-d\TH:i:s\Z', max(strtotime((string)$c['edited_at']), strtotime((string)$c['created']))) : null;
    if ($update) {
        $o = ['id' => $id, 'content' => $txt, 'language' => $lang, 'updated_at' => $edit ?? oncf_ts(), 'links' => $links];
        if (!empty($caps['supports_images'])) $o['images'] = $imgs;
    } else {
        $o = ['id' => $id, 'original_domain' => oncf_domain(), 'news_url' => $l['news_url'], 'author_id' => oncf_author_id((int)$c['user_id']), 'author_name' => (string)$c['login'],
              'content' => $txt, 'published_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime((string)$c['created'])), 'language' => $lang,
              'comment_url' => oncf_base() . '/hilo/' . (int)$c['story_id'] . '#c' . (int)$c['comment_id']];
        if ($reply_to !== null) $o['in_reply_to'] = $reply_to;
        if ($edit !== null) $o['updated_at'] = $edit;
        if ($imgs) $o['images'] = $imgs;
        if ($links) $o['links'] = $links;
    }
    if (!empty($peer['avatar_ext']) && !empty($c['avatar'])) $o['x_ext'] = ['author_avatar_url' => oncf_base() . '/media/avatars/' . rawurlencode((string)$c['avatar'])];
    return $o;
}
function oncf_comment_row(PDO $pdo, int $cid): ?array {
    $q = $pdo->prepare("SELECT c.*, s.url, s.content_type, s.status AS s_status, s.lang AS s_lang, u.login, u.avatar FROM comments c JOIN stories s ON s.story_id = c.story_id LEFT JOIN users u ON u.user_id = c.user_id WHERE c.comment_id = ?");
    $q->execute([$cid]);
    return $q->fetch() ?: null;
}
function oncf_encola(PDO $pdo, int $peer_id, int $cid, string $kind, ?array $data): void {
    $pdo->prepare("INSERT INTO oncf_outbox (peer_id, comment_id, operation_id, kind, data) VALUES (?,?,?,?,?)")->execute([$peer_id, $cid, oncf_uuid(), $kind, $data !== null ? oncf_json($data) : null]);
}

/* ---- que sale: comentarios nuevos ------------------------------------------------------------------------------------------ */
/** Revisa los comentarios publicados desde la ultima pasada y encola el alta de los que salen, par por par. */
function oncf_out_scan(PDO $pdo): int {
    $desde = (int)cfg('oncf_scan_id', 0);
    $delay = max(0, (int)cfg('oncf_out_delay_min', 5));
    $peers = $pdo->query("SELECT * FROM oncf_peers WHERE status = 'activa' AND active_since IS NOT NULL")->fetchAll();
    $q = $pdo->prepare("SELECT c.*, s.url, s.content_type, s.status AS s_status, s.lang AS s_lang, u.login, u.avatar FROM comments c JOIN stories s ON s.story_id = c.story_id
                        LEFT JOIN users u ON u.user_id = c.user_id WHERE c.comment_id > ? ORDER BY c.comment_id LIMIT 300");
    $q->execute([$desde]);
    $n = 0; $hasta = $desde;
    foreach ($q->fetchAll() as $c) {
        if (strtotime((string)$c['created']) > time() - $delay * 60 && empty($c['oncf'])) break;   // aun en su margen: se mira en la proxima pasada
        $hasta = (int)$c['comment_id'];
        if (!$peers || !empty($c['oncf']) || empty($c['user_id']) || empty($c['login']) || $c['status'] !== 'ok' || !empty($c['deleted']) || $c['content_type'] !== 'link'
            || !in_array($c['s_status'], ['nuevas', 'destacadas', 'archived'], true)) continue;
        $news = oncf_news_url(url_limpia((string)$c['url']));
        // a quien responde decide a quien va: [tipo, id publico del padre, dominio al que se limita, URL de la noticia heredada]
        $pad = ['raiz', null, null, null];
        if (!empty($c['parent_id'])) {
            $qp = $pdo->prepare("SELECT c.oncf, oc.oncf_id, oc.domain, oc.news_url AS rnews, l.uuid, l.news_url AS lnews FROM comments c LEFT JOIN oncf_comments oc ON oc.comment_id = c.comment_id LEFT JOIN oncf_local l ON l.comment_id = c.comment_id WHERE c.comment_id = ?");
            $qp->execute([(int)$c['parent_id']]);
            $p = $qp->fetch();
            if ($p && !empty($p['oncf'])) $pad = $p['oncf_id'] ? ['ajeno', $p['oncf_id'], $p['domain'], $p['rnews']] : ['nada', null, null, null];   // padre ajeno ya borrado: no sale
            elseif ($p && $p['uuid']) $pad = ['local', $p['uuid'] . '@' . oncf_domain(), null, $p['lnews']];
        }
        if ($pad[0] === 'nada') continue;
        if ($pad[3]) $news = (string)$pad[3];   // una respuesta lleva la noticia de su padre
        if ($news === '') continue;
        $uuid = oncf_uuid();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT IGNORE INTO oncf_local (comment_id, uuid, story_id, news_url, synced_edit) VALUES (?,?,?,?,?)")->execute([$c['comment_id'], $uuid, $c['story_id'], mb_substr($news, 0, 700), $c['edited_at']]);
            $ql = $pdo->prepare("SELECT * FROM oncf_local WHERE comment_id = ?"); $ql->execute([$c['comment_id']]);
            $l = $ql->fetch();
            foreach ($peers as $peer) {
                if (strtotime((string)$c['created']) < strtotime((string)$peer['active_since'])) continue;
                $reply = null; $sale = true;
                if ($pad[0] === 'ajeno') { $sale = $pad[2] === $peer['domain'] && !empty($peer['cross_replies']); $reply = $pad[1]; }
                elseif ($pad[0] === 'local') {
                    $qe = $pdo->prepare("SELECT state FROM oncf_exports WHERE comment_id = ? AND peer_id = ?"); $qe->execute([(int)$c['parent_id'], $peer['peer_id']]);
                    $est = $qe->fetchColumn();
                    if ($est === 'activo') $reply = $pad[1]; elseif ($est !== false) $sale = false;   // el padre no fue a ese sitio a proposito (o ya esta borrado alli)
                }
                $pdo->prepare("INSERT IGNORE INTO oncf_exports (comment_id, peer_id, state) VALUES (?,?,?)")->execute([$c['comment_id'], $peer['peer_id'], $sale ? 'activo' : 'omitido']);
                if ($sale) { oncf_encola($pdo, (int)$peer['peer_id'], (int)$c['comment_id'], 'create', oncf_comment_json($c, $l, $peer, $reply)); $n++; }
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    }
    if ($hasta > $desde) $pdo->prepare("UPDATE config SET cvalue = ? WHERE ckey = 'oncf_scan_id'")->execute([(string)$hasta]);
    return $n;
}
/** Comentarios ya exportados que han cambiado: lo borrado, oculto o purgado sale como delete; lo editado, como update. */
function oncf_out_cambios(PDO $pdo): int {
    $n = 0;
    $rows = $pdo->query("SELECT l.comment_id AS lid, l.uuid, l.news_url, l.synced_edit, c.comment_id AS vivo, c.deleted AS c_deleted, c.status AS c_status, c.edited_at AS c_edited
                           FROM oncf_local l LEFT JOIN comments c ON c.comment_id = l.comment_id
                          WHERE l.deleted = 0 AND (c.comment_id IS NULL OR c.deleted = 1 OR c.status <> 'ok' OR (c.edited_at IS NOT NULL AND (l.synced_edit IS NULL OR c.edited_at > l.synced_edit))) LIMIT 300")->fetchAll();
    foreach ($rows as $r) {
        $cid = (int)$r['lid'];
        $fuera = $r['vivo'] === null || (int)$r['c_deleted'] === 1 || $r['c_status'] !== 'ok';
        $qe = $pdo->prepare("SELECT e.peer_id, p.* FROM oncf_exports e JOIN oncf_peers p ON p.peer_id = e.peer_id WHERE e.comment_id = ? AND e.state = 'activo'"); $qe->execute([$cid]);
        $exps = $qe->fetchAll();
        $pdo->beginTransaction();
        try {
            if ($fuera) {
                foreach ($exps as $p) {
                    // lo que aun no se habia enviado se anula; si entre ello estaba el alta, el otro sitio nunca lo tuvo y no hay nada que borrar
                    $qa = $pdo->prepare("SELECT COUNT(*) FROM oncf_outbox WHERE comment_id = ? AND peer_id = ? AND kind = 'create' AND state = 'cola' AND seq IS NULL"); $qa->execute([$cid, $p['peer_id']]);
                    $sinAlta = (int)$qa->fetchColumn() > 0;
                    $pdo->prepare("UPDATE oncf_outbox SET state = 'anulada' WHERE comment_id = ? AND peer_id = ? AND state = 'cola' AND seq IS NULL")->execute([$cid, $p['peer_id']]);
                    if (!$sinAlta) { oncf_encola($pdo, (int)$p['peer_id'], $cid, 'delete', null); $n++; }
                    $pdo->prepare("UPDATE oncf_exports SET state = 'borrado' WHERE comment_id = ? AND peer_id = ?")->execute([$cid, $p['peer_id']]);
                }
                $pdo->prepare("UPDATE oncf_local SET deleted = 1 WHERE comment_id = ?")->execute([$cid]);
            } else {
                $c = oncf_comment_row($pdo, $cid);
                $l = ['uuid' => $r['uuid'], 'news_url' => $r['news_url']];
                foreach ($exps as $p) {
                    $qa = $pdo->prepare("SELECT out_id, data FROM oncf_outbox WHERE comment_id = ? AND peer_id = ? AND kind = 'create' AND state = 'cola' AND seq IS NULL"); $qa->execute([$cid, $p['peer_id']]);
                    if ($alta = $qa->fetch()) {   // el alta aun no ha salido: sale ya con el texto corregido
                        $viejo = (array)json_decode((string)$alta['data'], true);
                        $pdo->prepare("UPDATE oncf_outbox SET data = ? WHERE out_id = ?")->execute([oncf_json(oncf_comment_json($c, $l, $p, $viejo['in_reply_to'] ?? null)), $alta['out_id']]);
                    } elseif (!empty(oncf_peer_caps($p)['supports_edits'])) { oncf_encola($pdo, (int)$p['peer_id'], $cid, 'update', oncf_comment_json($c, $l, $p, null, true)); $n++; }
                }
                $pdo->prepare("UPDATE oncf_local SET synced_edit = ? WHERE comment_id = ?")->execute([$r['c_edited'], $cid]);
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    }
    return $n;
}

/* ---- la cola de salida ----------------------------------------------------------------------------------------------------- */
/** Envia a un par lo que tenga pendiente, en orden por comentario. Devuelve cuantas operaciones ha movido. */
function oncf_out_envia(PDO $pdo, array $peer): int {
    if ($peer['status'] !== 'activa') return 0;
    $disc = oncf_discovery_de($pdo, (string)$peer['domain']);
    if (!$disc) return 0;
    $h = json_decode((string)($peer['health'] ?? ''), true);
    $todo = empty($peer['out_paused']) && !empty($peer['health_ok']) && ($h['accepting_operations'] ?? true) !== false;   // si no, solo salen los borrados
    $max = max(1, (int)cfg('oncf_per_tick', 20));
    $q = $pdo->prepare("SELECT * FROM oncf_outbox WHERE peer_id = ? AND state IN ('cola','enviada') ORDER BY out_id LIMIT 600"); $q->execute([$peer['peer_id']]);
    $visto = []; $n = 0;
    foreach ($q->fetchAll() as $o) {
        $cid = (int)$o['comment_id'];
        if (isset($visto[$cid])) continue;   // solo la primera de cada comentario: las demas esperan a que esa termine
        $visto[$cid] = true;
        if (strtotime((string)$o['next_try']) > time()) continue;
        if (!$todo && $o['kind'] !== 'delete') continue;
        if ($n >= $max) break;
        $n++;
        if ($o['seq'] === null) {   // primer envio: se le da secuencia y cuerpo, y ya no cambian
            $pdo->beginTransaction();
            $qe = $pdo->prepare("SELECT next_seq FROM oncf_exports WHERE comment_id = ? AND peer_id = ? FOR UPDATE"); $qe->execute([$cid, $peer['peer_id']]);
            $seq = (int)$qe->fetchColumn();
            if ($seq < 1 || ($o['kind'] === 'create' && $seq !== 1)) { $pdo->prepare("UPDATE oncf_outbox SET state = 'fallida', code = 'secuencia' WHERE out_id = ?")->execute([$o['out_id']]); $pdo->commit(); continue; }
            $ql = $pdo->prepare("SELECT uuid FROM oncf_local WHERE comment_id = ?"); $ql->execute([$cid]);
            $msg = ['protocol_version' => ONCF_VER, 'operation' => $o['kind'], 'operation_id' => $o['operation_id'], 'sequence' => $seq, 'comment_id' => $ql->fetchColumn() . '@' . oncf_domain()];
            if ($o['kind'] === 'update') $msg['update_type'] = 'content';
            if ($o['kind'] === 'create' || $o['kind'] === 'update') $msg['comment'] = json_decode((string)$o['data'], true);
            $o['body'] = oncf_json($msg); $o['seq'] = $seq;
            $pdo->prepare("UPDATE oncf_exports SET next_seq = next_seq + 1 WHERE comment_id = ? AND peer_id = ?")->execute([$cid, $peer['peer_id']]);
            $pdo->prepare("UPDATE oncf_outbox SET seq = ?, body = ?, state = 'enviada', first_sent = NOW() WHERE out_id = ?")->execute([$seq, $o['body'], $o['out_id']]);
            $pdo->commit();
            $o['first_sent'] = date('Y-m-d H:i:s');
        }
        $url = $disc['endpoints'][['create' => 'federation', 'update' => 'updates', 'delete' => 'deletions', 'skip' => 'skips'][$o['kind']]];
        $r = oncf_post($pdo, (string)$peer['domain'], $disc, $url, (string)$o['body']);
        $code = (string)($r['json']['code'] ?? ''); $http = $r['http'];
        $tries = (int)$o['tries'] + 1;
        $espera = min(3600, 60 * (2 ** min($tries, 6)));   // 2, 4, 8… minutos, hasta una hora
        $pone = fn(string $state, ?int $wait, string $c) => $pdo->prepare("UPDATE oncf_outbox SET state = ?, tries = ?, http = ?, code = ?, next_try = NOW() + INTERVAL ? SECOND WHERE out_id = ?")->execute([$state, $tries, $http, mb_substr($c, 0, 60), (int)$wait, $o['out_id']]);
        $viejo = strtotime((string)$o['first_sent']) < time() - 7 * 86400;
        if (!$r['ok']) { $pone($viejo ? 'fallida' : 'enviada', $espera, $viejo ? 'sin_entrega_7d' : 'sin respuesta: ' . $r['err']); }
        elseif ($http === 200) {
            $pone('hecha', 0, $code);
            if ($o['kind'] === 'delete') $pdo->prepare("UPDATE oncf_exports SET state = 'borrado' WHERE comment_id = ? AND peer_id = ?")->execute([$cid, $peer['peer_id']]);
        } elseif ($http === 202) $pone('enviada', max(60, (int)($r['json']['retry_after'] ?? 60)), $code);
        elseif (in_array($http, [401, 403, 429, 500, 502, 503, 504], true)) {
            if ($http === 403 || $http === 401) $pdo->prepare("UPDATE oncf_peers SET health_at = NULL WHERE peer_id = ?")->execute([$peer['peer_id']]);   // que la proxima pasada vuelva a preguntar la salud
            $pone($viejo ? 'fallida' : 'enviada', $http === 429 ? max(60, (int)($r['json']['retry_after'] ?? 60)) : $espera, $viejo ? 'sin_entrega_7d' : $code);
            if ($http === 403 || $http === 503) { oncf_log($pdo, 'out', (string)$peer['domain'], (string)$o['kind'], $http, $code, (string)$cid); break; }   // no autorizado o en pausa: no tiene sentido seguir con el resto
        } else {   // rechazo definitivo
            $pone('fallida', 0, $code);
            $pdo->beginTransaction();
            if (in_array($code, ['invalid_request', 'unsupported_capability', 'payload_too_large', 'unsupported_version', 'recovery_requires_create', 'not_found'], true))   // no reservo la secuencia: la siguiente operacion la reutiliza
                $pdo->prepare("UPDATE oncf_exports SET next_seq = ? WHERE comment_id = ? AND peer_id = ? AND next_seq = ?")->execute([(int)$o['seq'], $cid, $peer['peer_id'], (int)$o['seq'] + 1]);
            if ($o['kind'] === 'create') {
                $pdo->prepare("UPDATE oncf_exports SET state = 'omitido' WHERE comment_id = ? AND peer_id = ?")->execute([$cid, $peer['peer_id']]);
                $pdo->prepare("UPDATE oncf_outbox SET state = 'anulada' WHERE comment_id = ? AND peer_id = ? AND state = 'cola'")->execute([$cid, $peer['peer_id']]);
            }
            $pdo->commit();
        }
        oncf_log($pdo, 'out', (string)$peer['domain'], (string)$o['kind'], $http, $code !== '' ? $code : ($r['err'] !== '' ? 'error' : ''), (string)$cid, $r['err']);
    }
    return $n;
}

/* ---- cron ------------------------------------------------------------------------------------------------------------------ */
/** Una pasada (cada minuto, scripts/promocionar.php). Devuelve las lineas que merece la pena dejar en el log. */
function oncf_tick(PDO $pdo): array {
    if (!oncf_migrada() || !oncf_on()) return [];
    $log = [];
    // limpieza: nonces viejos, operaciones que llevan 7 dias esperando un hueco, solicitudes recibidas que caducan, registro antiguo
    $pdo->exec("DELETE FROM oncf_nonces WHERE seen < NOW() - INTERVAL 15 MINUTE");
    $pdo->exec("UPDATE oncf_ops SET state = 'caducada', payload = NULL, http = 503, status = 'pending', code = 'pending_expired' WHERE state = 'pendiente' AND admitted < NOW() - INTERVAL 7 DAY");
    $pdo->exec("UPDATE oncf_requests SET state = 'expired', decided_at = expires_at WHERE direction = 'in' AND state IN ('pending','accepted') AND expires_at <= UTC_TIMESTAMP()");
    $pdo->exec("UPDATE oncf_peers SET status = 'ninguna', relationship_id = NULL, prepared_until = NULL WHERE status = 'preparada' AND prepared_until IS NOT NULL AND prepared_until <= UTC_TIMESTAMP()");
    if ((int)date('i') === 7) { $pdo->exec("DELETE FROM oncf_log WHERE at < NOW() - INTERVAL 60 DAY"); $pdo->exec("DELETE FROM oncf_outbox WHERE state IN ('hecha','anulada') AND created < NOW() - INTERVAL 60 DAY"); }
    // negociaciones propias: sondeo y confirmaciones que se quedaron sin respuesta
    foreach ($pdo->query("SELECT * FROM oncf_requests WHERE direction = 'out' AND state IN ('pending','accepted') AND next_poll IS NOT NULL AND next_poll <= NOW() LIMIT 10")->fetchAll() as $req) {
        if ($req['confirm_body'] && !$req['confirm_done']) { $e = oncf_confirm_envia($pdo, $req); $log[] = "oncf: confirmacion con {$req['peer_domain']}: " . ($e === '' ? 'hecha' : $e); if ($e !== '') $pdo->prepare("UPDATE oncf_requests SET next_poll = NOW() + INTERVAL 5 MINUTE WHERE req_id = ?")->execute([$req['req_id']]); continue; }
        $antes = $req['state'];
        oncf_req_sondea($pdo, $req);
        $q = $pdo->prepare("SELECT state FROM oncf_requests WHERE req_id = ?"); $q->execute([$req['req_id']]);
        if (($st = (string)$q->fetchColumn()) !== $antes) $log[] = "oncf: la solicitud a {$req['peer_domain']} pasa a «{$st}»" . ($st === 'accepted' ? ' (falta confirmarla en /federacion)' : '');
    }
    // salud de los pares cada 15 minutos
    foreach ($pdo->query("SELECT * FROM oncf_peers WHERE status = 'activa' AND (health_at IS NULL OR health_at < NOW() - INTERVAL 15 MINUTE)")->fetchAll() as $peer) {
        $antes = !empty($peer['health_ok']);
        $ok = oncf_health_poll($pdo, $peer);
        if ($ok !== $antes) $log[] = "oncf: {$peer['domain']} " . ($ok ? 'responde bien: se le envia' : 'no confirma la relacion: no se le envia nada hasta que lo haga');
    }
    // lo que entro sin noticia en Deltha, por si ya la hay
    if ($n = oncf_proyecta_pendientes($pdo)) $log[] = "oncf: $n comentarios de otros sitios colocados en su hilo";
    // lo que sale
    $n = oncf_out_scan($pdo) + oncf_out_cambios($pdo);
    $env = 0;
    foreach ($pdo->query("SELECT * FROM oncf_peers WHERE status = 'activa'")->fetchAll() as $peer) $env += oncf_out_envia($pdo, $peer);
    if ($n || $env) $log[] = "oncf: $n operaciones nuevas en cola, $env enviadas";
    return $log;
}

/* ---- lo que decide el administrador en /federacion -------------------------------------------------------------------------- */
/** Guarda las reglas pactadas con un par: que enlaces ensena Deltha de sus comentarios, respuestas cruzadas, avatar e IPs. */
/** Devuelve false si la premoderacion no se ha podido guardar (falta la columna de la migra-243); las reglas pactadas se guardan igual. */
function oncf_peer_reglas(PDO $pdo, int $peer_id, array $r): bool {
    $tpl = trim((string)($r['profile_tpl'] ?? ''));
    if ($tpl !== '' && !preg_match('~^https://[^\s<>"]+$~', $tpl)) $tpl = '';
    $ips = implode(' ', array_filter(preg_split('/[\s,]+/', (string)($r['ip_allow'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), fn($x) => ip_in_cidr(explode('/', $x)[0], $x)));
    $pdo->prepare("UPDATE oncf_peers SET link_comment = ?, link_site = ?, link_profile = ?, profile_tpl = ?, cross_replies = ?, avatar_ext = ?, ip_allow = ?, notes = ? WHERE peer_id = ?")
        ->execute([(int)!empty($r['link_comment']), (int)!empty($r['link_site']), (int)(!empty($r['link_profile']) && $tpl !== ''), $tpl !== '' ? mb_substr($tpl, 0, 255) : null,
                   (int)!empty($r['cross_replies']), (int)!empty($r['avatar_ext']), mb_substr($ips, 0, 500), mb_substr(trim((string)($r['notes'] ?? '')), 0, 500) ?: null, $peer_id]);
    // premoderacion (migra-243): no es una regla pactada, pero se decide en el mismo formulario. Sin la migracion, no hay columna y se sigue.
    try { $pdo->prepare("UPDATE oncf_peers SET premod = ? WHERE peer_id = ?")->execute([(int)!empty($r['premod']), $peer_id]); return true; }
    catch (Throwable $e) { error_log('oncf premod: ' . $e->getMessage()); return false; }
}
/** Acepta una solicitud recibida con las reglas ya habladas con el otro administrador. La aceptacion es provisional: la relacion
 *  no existe hasta que el otro sitio confirme con el mismo agreement_id. $agreement vacio = se genera uno. */
function oncf_req_aceptar(PDO $pdo, int $req_id, array $reglas, string $agreement = ''): string {
    $q = $pdo->prepare("SELECT * FROM oncf_requests WHERE req_id = ? AND direction = 'in'"); $q->execute([$req_id]);
    if (!($r = $q->fetch())) return 'Esa solicitud no existe.';
    $r = oncf_req_caduca($pdo, $r);
    if ($r['state'] !== 'pending') return 'Esa solicitud ya no esta pendiente (' . $r['state'] . ').';
    $agreement = strtolower(trim($agreement)) ?: oncf_uuid();
    if (!oncf_es_uuid($agreement)) return 'El identificador de acuerdo debe ser un UUID v4.';
    try { $disc = oncf_discovery_fetch((string)$r['peer_domain']); } catch (Throwable $e) { return 'No se puede leer el documento de descubrimiento de ' . $r['peer_domain'] . ': ' . $e->getMessage(); }
    $peer = oncf_peer_alta($pdo, (string)$r['peer_domain'], $disc);
    if (in_array($peer['status'], ['activa', 'preparada'], true)) return 'Ya hay una relacion con ese par.';
    oncf_peer_reglas($pdo, (int)$peer['peer_id'], $reglas);
    $pdo->prepare("UPDATE oncf_peers SET agreement_id = ?, status = 'ninguna', relationship_id = NULL WHERE peer_id = ?")->execute([$agreement, $peer['peer_id']]);
    $pdo->prepare("UPDATE oncf_requests SET state = 'accepted', agreement_id = ?, approved_at = UTC_TIMESTAMP() WHERE req_id = ? AND state = 'pending'")->execute([$agreement, $req_id]);
    return '';
}
function oncf_req_rechazar(PDO $pdo, int $req_id): string {
    $n = $pdo->prepare("UPDATE oncf_requests SET state = 'rejected', decided_at = UTC_TIMESTAMP() WHERE req_id = ? AND direction = 'in' AND state IN ('pending','accepted')");
    $n->execute([$req_id]);
    return $n->rowCount() ? '' : 'Esa solicitud ya estaba cerrada.';
}
/** Relacion acordada sin el flujo automatico (13.1): los dos administradores se han pasado los dos identificadores. */
function oncf_activar_a_mano(PDO $pdo, string $domain, string $rel, string $agr, array $reglas): string {
    $domain = strtolower(trim($domain)); $rel = strtolower(trim($rel)); $agr = strtolower(trim($agr));
    if (!oncf_es_dominio($domain) || $domain === oncf_domain()) return 'Ese dominio no es valido.';
    if (!oncf_es_uuid($rel) || !oncf_es_uuid($agr)) return 'Los dos identificadores deben ser UUID v4.';
    $q = $pdo->prepare("SELECT COUNT(*) FROM oncf_requests WHERE peer_domain = ? AND state IN ('pending','accepted')"); $q->execute([$domain]);
    if ((int)$q->fetchColumn() > 0) return 'Hay una negociacion abierta con ese dominio: cierrala antes.';
    try { $disc = oncf_discovery_fetch($domain); } catch (Throwable $e) { return "No se pudo leer https://$domain/.well-known/oncf.json: " . $e->getMessage(); }
    $peer = oncf_peer_alta($pdo, $domain, $disc);
    if (in_array($peer['status'], ['activa', 'preparada'], true)) return 'Ya hay una relacion con ese par: revocala antes.';
    oncf_peer_reglas($pdo, (int)$peer['peer_id'], $reglas);
    $pdo->prepare("UPDATE oncf_peers SET status = 'activa', relationship_id = ?, agreement_id = ?, out_paused = 0, in_accepting = 1, prepared_until = NULL, active_since = NOW(), health_at = NULL, health_ok = 0 WHERE peer_id = ?")->execute([$rel, $agr, $peer['peer_id']]);
    return '';
}
/** Revoca la relacion: desde ya no se le acepta ni se le envia nada. Lo recibido se queda; lo que estaba en cola sin enviar se anula. */
function oncf_revocar(PDO $pdo, int $peer_id): void {
    $pdo->prepare("UPDATE oncf_peers SET status = 'revocada', out_paused = 1, health_ok = 0, prepared_until = NULL WHERE peer_id = ?")->execute([$peer_id]);
    $pdo->prepare("UPDATE oncf_outbox SET state = 'anulada' WHERE peer_id = ? AND state IN ('cola','enviada')")->execute([$peer_id]);
}
/** Bloquea a un autor ajeno (dominio + author_id): sus comentarios nuevos se aceptan en silencio y no se guardan (10). Lo ya
 *  publicado se queda donde esta; retirarlo es cosa de la moderacion de siempre. */
function oncf_bloquear(PDO $pdo, string $domain, string $author_id, string $name, ?int $by): void {
    $pdo->prepare("INSERT IGNORE INTO oncf_blocks (domain, author_id, name, by_user) VALUES (?,?,?,?)")->execute([$domain, $author_id, mb_substr($name, 0, 200), $by]);
}
