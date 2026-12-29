<?php
/** /federacion — panel de la federación de comentarios por ONCF (migra-240, lib/oncf.php y lib/oncf-out.php). Solo administradores.
 *  Aquí se decide con quién se federa Deltha y en qué condiciones; el protocolo no deja que nada de eso ocurra solo.
 *    POST act=pedir       dominio                       pide federarse con otro sitio (federation.request); el cron sondea la respuesta
 *    POST act=confirmar   id + reglas                   el otro sitio aceptó: se guardan las reglas habladas y se confirma con su agreement_id
 *    POST act=cancelar    id                            retira una solicitud propia sin confirmar
 *    POST act=aceptar     id + reglas [+ agreement_id]  acepta una solicitud recibida (provisional hasta que el otro confirme)
 *    POST act=rechazar    id                            rechaza una solicitud recibida
 *    POST act=amano       dominio, rel, agr + reglas    relación acordada sin el flujo automático: los dos identificadores se pasan a mano
 *    POST act=reglas      peer + reglas                 cambia las reglas guardadas de un par (y su premoderación, migra-243)
 *    POST act=pausar | reanudar   peer                  pausa o reanuda los envíos de Deltha a ese par (y se lo anuncia)
 *    POST act=entrada     peer, on                      abre o cierra la entrada de operaciones nuevas de ese par (los borrados entran siempre)
 *    POST act=salud       peer                          pregunta ahora la salud al par
 *    POST act=revocar     peer                          rompe la relación: ni entra ni sale nada más
 *    POST act=bloquear    rc | act=desbloquear dominio, autor     bloqueo de un autor ajeno (dominio + author_id)
 *    POST act=reintentar  out                           vuelve a intentar una operación de salida que se dio por fallida */
require __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/moderacion.php';
require_once __DIR__ . '/../lib/oncf-out.php';
$u = user();
if (!$u) redirect('/login');
if (!is_admin()) { http_response_code(403); page_header('Federación'); echo "<p class=\"end\">Solo administradores.</p>"; page_footer(); exit; }
header('Cache-Control: no-store');
if (!oncf_migrada()) { page_header('Federación'); echo "<div class=\"admin\"><h1>Federación de comentarios</h1><p class=\"end\">Falta aplicar la migración 240.</p></div>"; page_footer(); exit; }

$reglas = fn() => ['link_comment' => post('link_comment'), 'link_site' => post('link_site'), 'link_profile' => post('link_profile'), 'profile_tpl' => post('profile_tpl'),
                   'cross_replies' => post('cross_replies'), 'avatar_ext' => post('avatar_ext'), 'ip_allow' => post('ip_allow'), 'notes' => post('notes'), 'premod' => post('premod')];
$err = ''; $ok = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    mod_log_post($pdo, 'federacion', $err);
    $act = post('act'); $id = (int)post('id'); $pid = (int)post('peer'); $uid = (int)$u['user_id'];
    $peer = $pid ? oncf_peer_id($pdo, $pid) : null;
    try {
        if (!oncf_keys()) $err = 'Falta la clave: php scripts/oncf.php --clave y pegar lo que diga en /etc/deltha/config.ini.';
        elseif ($act === 'pedir') { $err = oncf_pedir($pdo, post('dominio')); if ($err === '') $ok = 'Solicitud enviada. Cuando el otro sitio la acepte aparecerá aquí para confirmarla.'; }
        elseif ($act === 'confirmar') {
            $q = $pdo->prepare("SELECT peer_domain FROM oncf_requests WHERE req_id = ? AND direction = 'out'"); $q->execute([$id]);
            if (($p = oncf_peer($pdo, (string)$q->fetchColumn()))) oncf_peer_reglas($pdo, (int)$p['peer_id'], $reglas());
            $err = oncf_confirmar($pdo, $id); if ($err === '') $ok = 'Relación confirmada. Deltha empieza a enviar en cuanto el otro sitio responda bien a la comprobación de salud.';
        }
        elseif ($act === 'cancelar') { $err = oncf_cancelar($pdo, $id); if ($err === '') $ok = 'Solicitud cancelada.'; }
        elseif ($act === 'aceptar') { $err = oncf_req_aceptar($pdo, $id, $reglas(), post('agreement_id')); if ($err === '') $ok = 'Solicitud aceptada. La relación empieza cuando el otro sitio la confirme.'; }
        elseif ($act === 'rechazar') { $err = oncf_req_rechazar($pdo, $id); if ($err === '') $ok = 'Solicitud rechazada.'; }
        elseif ($act === 'amano') { $err = oncf_activar_a_mano($pdo, post('dominio'), post('rel'), post('agr'), $reglas()); if ($err === '') $ok = 'Relación activada a mano.'; }
        elseif (!$peer && in_array($act, ['reglas', 'pausar', 'reanudar', 'entrada', 'salud', 'revocar'], true)) $err = 'Ese par no existe.';
        elseif ($act === 'reglas') {
            // la premoderacion se dice en el mensaje: si no se guarda (falta la migra-243) se ve aqui y no pasa por guardada
            if (oncf_peer_reglas($pdo, $pid, $reglas())) $ok = 'Reglas guardadas. Premoderación de ' . $peer['domain'] . ': ' . (post('premod') === '1' ? 'activada, sus comentarios esperan a un moderador.' : 'desactivada, sus comentarios se publican al llegar.');
            else $err = 'Las reglas pactadas se han guardado, pero la premoderación no: falta la columna oncf_peers.premod (migración 243, sql/migra-243-oncf-premod.sql).';
        }
        elseif ($act === 'pausar' || $act === 'reanudar') { $err = oncf_control_envia($pdo, $peer, $act === 'pausar'); if ($err === '') $ok = $act === 'pausar' ? 'Envíos en pausa.' : 'Envíos reanudados.'; }
        elseif ($act === 'entrada') { $pdo->prepare("UPDATE oncf_peers SET in_accepting = ? WHERE peer_id = ?")->execute([post('on') === '1' ? 1 : 0, $pid]); $ok = post('on') === '1' ? 'Entrada abierta.' : 'Entrada cerrada: sus operaciones nuevas reciben «en pausa» y las reintentará.'; }
        elseif ($act === 'salud') { $bien = oncf_health_poll($pdo, $peer); $p = oncf_peer_id($pdo, $pid); if ($bien) $ok = 'El par responde bien y confirma la relación.'; else $err = 'Salud: ' . (string)$p['health_err']; }
        elseif ($act === 'revocar') { oncf_revocar($pdo, $pid); $ok = 'Relación revocada. Para volver a federar con ese sitio hace falta una negociación nueva.'; }
        elseif ($act === 'bloquear') {
            $q = $pdo->prepare("SELECT domain, author_id, author_name FROM oncf_comments WHERE rc_id = ?"); $q->execute([(int)post('rc')]);
            if ($r = $q->fetch()) { oncf_bloquear($pdo, (string)$r['domain'], (string)$r['author_id'], (string)$r['author_name'], $uid); $ok = 'Autor bloqueado: sus comentarios nuevos ya no se guardan. Los que ya están se retiran desde el hilo.'; }
        }
        elseif ($act === 'desbloquear') { $pdo->prepare("DELETE FROM oncf_blocks WHERE domain = ? AND author_id = ?")->execute([post('dominio'), post('autor')]); $ok = 'Autor desbloqueado.'; }
        elseif ($act === 'reintentar') { $pdo->prepare("UPDATE oncf_outbox SET state = 'enviada', next_try = NOW(), first_sent = NOW() WHERE out_id = ? AND state = 'fallida' AND body IS NOT NULL")->execute([(int)post('out')]); $ok = 'Se reintentará en la próxima pasada.'; }
    } catch (Throwable $e) { $err = 'Error: ' . $e->getMessage(); }
    $_SESSION['fed_msg'] = [$err, $ok];
    redirect('/federacion');
}
[$err, $ok] = $_SESSION['fed_msg'] ?? ['', '']; unset($_SESSION['fed_msg']);

$fecha = fn($d) => $d ? h(date('d/m H:i', strtotime((string)$d))) : '—';
$fechaUtc = fn($d) => $d ? h(date('d/m/Y H:i', strtotime((string)$d . ' UTC'))) : '—';
$chk = fn(string $n, $v, string $rot) => "<label style=\"margin-right:12px;white-space:nowrap\"><input type=\"checkbox\" name=\"$n\" value=\"1\"" . ($v ? ' checked' : '') . "> $rot</label>";
/** Campos de las reglas pactadas con un par (los mismos al aceptar, al confirmar, al activar a mano y al editarlas). */
$campos = fn(array $p) => "<p style=\"margin:4px 0\">Deltha enseña, de sus comentarios: " . $chk('link_comment', $p['link_comment'] ?? 1, 'enlace al comentario original') . $chk('link_site', $p['link_site'] ?? 1, 'enlace al sitio')
    . $chk('link_profile', $p['link_profile'] ?? 0, 'enlace al perfil del autor') . "</p>"
    . "<p style=\"margin:4px 0\"><label>URL de perfil acordada <input name=\"profile_tpl\" size=\"44\" value=\"" . h((string)($p['profile_tpl'] ?? '')) . "\" placeholder=\"https://sitio/usuario/{author_name}\"></label> <small class=\"meta\">con {author_id} o {author_name}; sin ella no hay enlace al perfil</small></p>"
    . "<p style=\"margin:4px 0\">" . $chk('cross_replies', $p['cross_replies'] ?? 0, 'respuestas a comentarios del otro sitio, en los dos sentidos') . $chk('avatar_ext', $p['avatar_ext'] ?? 0, 'enviarle el avatar del autor (extensión de KillBait)') . "</p>"
    // esta etiqueta es larga: sin el nowrap de $chk, para que parta linea y no se salga de la columna
    . "<p style=\"margin:4px 0\"><label><input type=\"checkbox\" name=\"premod\" value=\"1\"" . (!empty($p['premod']) ? ' checked' : '') . "> <b>premoderación</b>: sus comentarios esperan a un moderador</label> <small class=\"meta\">decisión de Deltha, no forma parte del acuerdo ni se le comunica</small></p>"
    . "<p style=\"margin:4px 0\"><label>IPs desde las que puede enviar <input name=\"ip_allow\" size=\"34\" value=\"" . h((string)($p['ip_allow'] ?? '')) . "\" placeholder=\"vacío = cualquiera\"></label> "
    . "<label>Notas <input name=\"notes\" size=\"34\" value=\"" . h((string)($p['notes'] ?? '')) . "\" placeholder=\"con quién se habló, cuándo…\"></label></p>";
$caja = 'border:1px solid var(--line,#ccc);padding:10px 12px;margin:0 0 12px';

page_header('Federación');
$k = oncf_keys();
echo "<div class=\"admin\"><nav class=\"tabs\"><a href=\"/admin\">← Admin</a><a href=\"/federacion\" class=\"on\">Federación</a></nav><h1>Federación de comentarios (ONCF)</h1>";
echo "<p><small>Deltha intercambia comentarios con otros sitios que enlazan la misma noticia, por el protocolo <a href=\"https://github.com/rafapedroche/oncf-protocol\" rel=\"noopener\">ONCF</a> " . ONCF_VER . ". "
   . "Salen los comentarios de registrados en envíos con enlace (nunca los anónimos); los que llegan se publican en el hilo del envío que enlaza esa noticia y los revisa después la IA, como a cualquiera. "
   . "Cada relación se acuerda a mano con el otro administrador: aquí se pide o se acepta, se apuntan las reglas habladas y se confirma.</small></p>";
if ($err !== '') echo "<p class=\"end\" style=\"color:var(--neg)\">" . h($err) . "</p>";
if ($ok !== '') echo "<p class=\"end\">" . h($ok) . "</p>";

echo "<h2>Estado</h2><p>";
if (!$k) echo "<b style=\"color:var(--neg)\">Falta la clave.</b> En el servidor: <code>php scripts/oncf.php --clave</code> y pegar lo que diga en la sección <code>[oncf]</code> de <code>/etc/deltha/config.ini</code>.";
else {
    echo (cfg('oncf_on', '0') === '1' ? "<b>Encendido</b>" : "<b style=\"color:var(--neg)\">Apagado</b> (<code>oncf_on</code> = 0 en Config: ni se publica el documento ni entra o sale nada)")
       . " · dominio <b>" . h(oncf_domain()) . "</b> · clave <code>" . h($k['key_id']) . "</code> <small class=\"meta\">" . h(oncf_b64u($k['public'])) . "</small>"
       . " · <a href=\"/.well-known/oncf.json\" target=\"_blank\" rel=\"noopener\">documento de descubrimiento</a>"
       . " · solicitudes automáticas: " . (cfg('oncf_auto_requests', '1') === '1' ? 'sí' : 'no');
}
echo "</p>";

/* ---- pares ---- */
$peers = $pdo->query("SELECT * FROM oncf_peers ORDER BY (status = 'activa') DESC, domain")->fetchAll();
echo "<h2>Sitios</h2>";
if (!$peers) echo "<p class=\"end\">Todavía no hay ninguno.</p>";
$est = ['ninguna' => 'sin relación', 'preparada' => 'preparada (esperando la confirmación)', 'activa' => 'activa', 'revocada' => 'revocada'];
foreach ($peers as $p) {
    $pid = (int)$p['peer_id'];
    $h = json_decode((string)$p['health'], true);
    $caps = oncf_peer_caps($p);
    $n = $pdo->prepare("SELECT (SELECT COUNT(*) FROM oncf_comments WHERE domain = ?) AS entran, (SELECT COUNT(*) FROM oncf_outbox WHERE peer_id = ? AND state = 'hecha') AS salen, (SELECT COUNT(*) FROM oncf_outbox WHERE peer_id = ? AND state IN ('cola','enviada')) AS cola, (SELECT COUNT(*) FROM oncf_outbox WHERE peer_id = ? AND state = 'fallida') AS mal");
    $n->execute([$p['domain'], $pid, $pid, $pid]); $n = $n->fetch();
    echo "<div style=\"$caja\"><p style=\"margin:0 0 6px\"><b><a href=\"https://" . h($p['domain']) . "\" rel=\"noopener\" target=\"_blank\">" . h($p['domain']) . "</a></b> · " . $est[$p['status']];
    if (!empty($p['premod']) && $p['status'] !== 'activa') echo ' · <b>premoderación</b>';
    if ($p['status'] === 'activa') {
        echo " · salud: " . ($p['health_ok'] ? 'bien' : "<b style=\"color:var(--neg)\">" . h((string)($p['health_err'] ?: 'sin comprobar')) . "</b>") . " <small class=\"meta\">(" . $fecha($p['health_at']) . ")</small>"
           . " · envíos de Deltha: " . ($p['out_paused'] ? '<b>en pausa</b>' : 'activos') . " · entrada: " . ($p['in_accepting'] ? 'abierta' : '<b>cerrada</b>') . (!empty($p['premod']) ? ' · <b>premoderación</b>' : '')
           . " · sus envíos: " . ($p['peer_out_status'] === 'paused' ? 'los ha pausado' : 'activos') . (is_array($h) && ($h['accepting_operations'] ?? true) === false ? ' · <b>no acepta operaciones ahora</b>' : '');
    }
    echo "</p><p style=\"margin:0 0 6px\"><small class=\"meta\">han llegado {$n['entran']} comentarios · enviadas {$n['salen']} operaciones, {$n['cola']} en cola" . ((int)$n['mal'] ? ", <b style=\"color:var(--neg)\">{$n['mal']} fallidas</b>" : '')
       . ($p['relationship_id'] ? " · relación <code>" . h($p['relationship_id']) . "</code>" : '') . ($p['agreement_id'] ? " · acuerdo <code>" . h($p['agreement_id']) . "</code>" : '')
       . ($caps ? " · admite: " . h(implode(', ', array_keys(array_filter(['ediciones' => $caps['supports_edits'] ?? 0, 'imágenes' => $caps['supports_images'] ?? 0, 'vídeos' => $caps['supports_videos'] ?? 0, 'enlaces' => $caps['supports_links'] ?? 0, 'votos' => $caps['supports_vote_updates'] ?? 0, 'respuestas cruzadas' => $caps['supports_cross_origin_replies'] ?? 0]))) ?: 'lo obligatorio') : '') . "</small></p>";
    echo "<details><summary>reglas pactadas</summary><form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"peer\" value=\"$pid\">" . $campos($p)
       . "<p style=\"margin:4px 0\"><button name=\"act\" value=\"reglas\">Guardar reglas</button> <small class=\"meta\">Cambiar lo pactado es una modificación del acuerdo: háblalo antes con el otro administrador.</small></p></form></details>";
    echo "<form method=\"post\" action=\"/federacion\" style=\"margin-top:6px\"><input type=\"hidden\" name=\"peer\" value=\"$pid\">";
    if ($p['status'] === 'activa') {
        echo "<button name=\"act\" value=\"salud\">Comprobar salud</button> "
           . ($p['out_paused'] ? "<button name=\"act\" value=\"reanudar\">Reanudar envíos</button> " : "<button name=\"act\" value=\"pausar\">Pausar envíos</button> ")
           . "<input type=\"hidden\" name=\"on\" value=\"" . ($p['in_accepting'] ? '0' : '1') . "\"><button name=\"act\" value=\"entrada\">" . ($p['in_accepting'] ? 'Cerrar entrada' : 'Abrir entrada') . "</button> ";
    }
    if (in_array($p['status'], ['activa', 'preparada'], true)) echo "<button name=\"act\" value=\"revocar\" title=\"rompe la relación: ni entra ni sale nada más\">Revocar</button>";
    echo "</form></div>";
}

/* ---- negociaciones ---- */
$reqs = $pdo->query("SELECT * FROM oncf_requests ORDER BY (state IN ('pending','accepted')) DESC, req_id DESC LIMIT 40")->fetchAll();
echo "<h2>Solicitudes</h2>";
echo "<form method=\"post\" action=\"/federacion\" style=\"margin:0 0 12px\"><input type=\"hidden\" name=\"act\" value=\"pedir\"><label>Pedir federación a <input name=\"dominio\" placeholder=\"killbait.com\" size=\"26\" required></label> <button>Enviar solicitud</button> "
   . "<small class=\"meta\">Se lee su documento de descubrimiento y se le manda la solicitud firmada. Las condiciones se hablan aparte con su administrador.</small></form>";
$estr = ['pending' => 'pendiente', 'accepted' => 'aceptada', 'confirmed' => 'confirmada', 'rejected' => 'rechazada', 'expired' => 'caducada', 'cancelled' => 'cancelada'];
foreach ($reqs as $r) {
    $rid = (int)$r['req_id'];
    $abierta = in_array($r['state'], ['pending', 'accepted'], true);
    $p = oncf_peer($pdo, (string)$r['peer_domain']) ?: [];
    echo "<div style=\"$caja\"><p style=\"margin:0 0 6px\">" . ($r['direction'] === 'in' ? "<b>" . h($r['peer_domain']) . "</b> pide federarse con Deltha" : "Deltha pide federarse con <b>" . h($r['peer_domain']) . "</b>")
       . " · <b>" . $estr[$r['state']] . "</b> <small class=\"meta\">" . $fecha($r['created']) . ($abierta && $r['expires_at'] ? " · caduca el " . $fechaUtc($r['expires_at']) : '')
       . ($r['agreement_id'] ? " · acuerdo <code>" . h($r['agreement_id']) . "</code>" : '') . ($r['contact_emails'] ? " · contacto: " . h($r['contact_emails']) : '') . ($r['last_code'] ? " · última respuesta: " . h($r['last_code']) : '') . "</small></p>";
    if ($r['direction'] === 'in' && $r['state'] === 'pending') {
        echo "<form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"id\" value=\"$rid\">" . $campos($p)
           . "<p style=\"margin:4px 0\"><label>Identificador de acuerdo <input name=\"agreement_id\" size=\"38\" placeholder=\"vacío = se genera uno\"></label> <small class=\"meta\">si ya lo habéis fijado entre los dos, pégalo</small></p>"
           . "<p style=\"margin:4px 0\"><button name=\"act\" value=\"aceptar\">Aceptar con estas reglas</button> <button name=\"act\" value=\"rechazar\" formnovalidate>Rechazar</button></p></form>";
    } elseif ($r['direction'] === 'in' && $r['state'] === 'accepted') {
        echo "<form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"id\" value=\"$rid\"><small class=\"meta\">Esperando a que " . h($r['peer_domain']) . " confirme con ese identificador.</small> <button name=\"act\" value=\"rechazar\">Retirar la aceptación</button></form>";
    } elseif ($r['direction'] === 'out' && $r['state'] === 'accepted') {
        echo "<form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"id\" value=\"$rid\"><p style=\"margin:4px 0\"><small>" . h($r['peer_domain']) . " ha aceptado. Apunta aquí las reglas que habéis hablado y confirma: se guardan con su identificador de acuerdo.</small></p>" . $campos($p)
           . "<p style=\"margin:4px 0\"><button name=\"act\" value=\"confirmar\">Confirmar la relación</button> <button name=\"act\" value=\"cancelar\" formnovalidate>Cancelar</button></p></form>";
    } elseif ($r['direction'] === 'out' && $r['state'] === 'pending') {
        echo "<form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"id\" value=\"$rid\"><small class=\"meta\">Esperando a que su administrador la revise; se sondea sola.</small> <button name=\"act\" value=\"cancelar\">Cancelar</button></form>";
    }
    echo "</div>";
}
echo "<details style=\"margin:0 0 12px\"><summary>activar a mano una relación acordada fuera del flujo automático</summary><form method=\"post\" action=\"/federacion\" style=\"$caja\"><input type=\"hidden\" name=\"act\" value=\"amano\">"
   . "<p style=\"margin:4px 0\"><label>Dominio <input name=\"dominio\" size=\"24\" required></label> <label>relationship_id <input name=\"rel\" size=\"38\" required></label> <label>agreement_id <input name=\"agr\" size=\"38\" required></label></p>"
   . $campos([]) . "<p style=\"margin:4px 0\"><button>Activar</button> <small class=\"meta\">Los dos identificadores (UUID v4) tienen que ser los mismos en los dos sitios.</small></p></form></details>";

/* ---- lo que ha llegado ---- */
$rec = $pdo->query("SELECT oc.rc_id, oc.domain, oc.author_id, oc.author_name, oc.content, oc.received, oc.comment_id, oc.news_url, c.story_id, c.deleted, c.status AS c_status
                      FROM oncf_comments oc LEFT JOIN comments c ON c.comment_id = oc.comment_id ORDER BY oc.rc_id DESC LIMIT 40")->fetchAll();
echo "<h2>Últimos comentarios recibidos</h2>";
if (!$rec) echo "<p class=\"end\">Aún no ha llegado ninguno.</p>";
else {
    echo "<table class=\"modlog\"><tr><th>cuándo</th><th>quién</th><th>comentario</th><th>dónde</th><th></th></tr>";
    foreach ($rec as $r) {
        echo "<tr><td style=\"white-space:nowrap\">" . $fecha($r['received']) . "</td><td>" . h($r['author_name'] . ' (' . $r['domain'] . ')') . "</td><td>" . h(mb_strimwidth((string)$r['content'], 0, 160, '…')) . "</td><td>"
           . ($r['comment_id'] ? "<a href=\"/hilo/{$r['story_id']}#c{$r['comment_id']}\">hilo {$r['story_id']}</a>" . ($r['deleted'] || $r['c_status'] !== 'ok' ? ' <small class="meta">(retirado aquí)</small>' : '')
                               : "<small class=\"meta\" title=\"" . h((string)$r['news_url']) . "\">sin esa noticia en Deltha</small>")
           . "</td><td><form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"rc\" value=\"{$r['rc_id']}\"><button name=\"act\" value=\"bloquear\" title=\"sus comentarios nuevos dejan de guardarse\">bloquear autor</button></form></td></tr>";
    }
    echo "</table><p><small>Un comentario se retira desde su hilo, como cualquier otro («editar · eliminar»). Bloquear a un autor no borra lo que ya está.</small></p>";
}
$bl = $pdo->query("SELECT * FROM oncf_blocks ORDER BY created DESC LIMIT 200")->fetchAll();
if ($bl) {
    echo "<h2>Autores bloqueados</h2><table class=\"modlog\"><tr><th>autor</th><th>desde</th><th></th></tr>";
    foreach ($bl as $b) echo "<tr><td>" . h(($b['name'] ?: $b['author_id']) . ' (' . $b['domain'] . ')') . "</td><td>" . $fecha($b['created']) . "</td><td><form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"dominio\" value=\"" . h($b['domain']) . "\"><input type=\"hidden\" name=\"autor\" value=\"" . h($b['author_id']) . "\"><button name=\"act\" value=\"desbloquear\">desbloquear</button></form></td></tr>";
    echo "</table>";
}

/* ---- cola de salida ---- */
$out = $pdo->query("SELECT o.*, p.domain, l.story_id FROM oncf_outbox o JOIN oncf_peers p ON p.peer_id = o.peer_id LEFT JOIN oncf_local l ON l.comment_id = o.comment_id
                     WHERE o.state IN ('cola','enviada','fallida') OR o.created > NOW() - INTERVAL 2 DAY ORDER BY (o.state = 'fallida') DESC, o.out_id DESC LIMIT 40")->fetchAll();
echo "<h2>Envíos</h2>";
if (!$out) echo "<p class=\"end\">No ha salido nada todavía.</p>";
else {
    $ek = ['create' => 'alta', 'update' => 'edición', 'delete' => 'borrado', 'skip' => 'salto'];
    $es = ['cola' => 'en cola', 'enviada' => 'reintentando', 'hecha' => 'hecha', 'fallida' => 'fallida', 'anulada' => 'anulada'];
    echo "<table class=\"modlog\"><tr><th>cuándo</th><th>a</th><th>qué</th><th>comentario</th><th>estado</th><th></th></tr>";
    foreach ($out as $o) {
        echo "<tr><td style=\"white-space:nowrap\">" . $fecha($o['created']) . "</td><td>" . h($o['domain']) . "</td><td>" . $ek[$o['kind']] . ($o['seq'] !== null ? " <small class=\"meta\">#{$o['seq']}</small>" : '') . "</td>"
           . "<td>" . ($o['story_id'] ? "<a href=\"/hilo/{$o['story_id']}#c{$o['comment_id']}\">{$o['comment_id']}</a>" : (int)$o['comment_id']) . "</td>"
           . "<td>" . ($o['state'] === 'fallida' ? "<b style=\"color:var(--neg)\">fallida</b>" : $es[$o['state']]) . ($o['code'] ? " <small class=\"meta\">" . h((string)$o['http']) . ' ' . h((string)$o['code']) . ($o['tries'] > 1 ? " · {$o['tries']} intentos" : '') . "</small>" : '') . "</td>"
           . "<td>" . ($o['state'] === 'fallida' && $o['body'] !== null ? "<form method=\"post\" action=\"/federacion\"><input type=\"hidden\" name=\"out\" value=\"{$o['out_id']}\"><button name=\"act\" value=\"reintentar\">reintentar</button></form>" : '') . "</td></tr>";
    }
    echo "</table>";
}

/* ---- registro ---- */
$lg = $pdo->query("SELECT * FROM oncf_log ORDER BY log_id DESC LIMIT 60")->fetchAll();
if ($lg) {
    echo "<details><summary>registro (últimas " . count($lg) . " líneas)</summary><table class=\"modlog\"><tr><th>cuándo</th><th></th><th>sitio</th><th>qué</th><th>respuesta</th><th>detalle</th></tr>";
    foreach ($lg as $l) echo "<tr><td style=\"white-space:nowrap\">" . h(date('d/m H:i:s', strtotime((string)$l['at']))) . "</td><td>" . ($l['dir'] === 'in' ? '← entra' : '→ sale') . "</td><td>" . h($l['peer']) . "</td><td>" . h($l['kind']) . "</td><td>" . ((int)$l['http'] ?: '') . ' ' . h($l['code']) . "</td><td><small class=\"meta\">" . h(trim($l['ref'] . ' ' . $l['detail'])) . "</small></td></tr>";
    echo "</table></details>";
}
echo "</div>";
page_footer();
