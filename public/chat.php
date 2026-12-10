<?php
/** /chat — pestaña Chat: un solo flujo de mensajes cortos, el mas reciente arriba, sin anidar (tipo Nótame).
 *  Cuadro arriba; «responder» bajo cada mensaje abre el cuadro con el destino en reply_to (sin escribir #N): la
 *  respuesta enseña arriba el chip «≫ autor: extracto» y el mensaje citado no lista sus respuestas. @nick enlaza al perfil.
 *  Sin avatares: solo el nombre.
 *  Registrados con su nick; anonimos con alias estable por IP si chat_anon = 1. Borrado propio durante
 *  chat_delete_minutes; reportar → /reportar?chat=N; borrado de moderacion desde /moderacion; los administradores
 *  ademas pueden editar el texto (/editar-chat, queda «editado»).
 *  Un mensaje puede llevar una imagen (migra-203, 15/11/2026): con cuenta y aura (chat_image_can), desde el boton «Imagen» del cuadro
 *  o pegandola con Ctrl+V / arrastrandola al cuadro (/app/foto.js); se guarda reducida, como las de los comentarios.
 *  ?m=N lleva a la pagina donde esta el mensaje N (ancla #mN). Se refresca sola cada chat_refresh_sec (60; 0 = nunca).
 *  Con JS lo lleva /app/escribir.js (07/10/2026): pide esta misma pagina con fetch (auto=1) y cambia solo el bloque .chat, sin
 *  recargar: no se mueve el scroll ni se pierde lo escrito, y lo nuevo llega con un realce; por eso con JS se refresca tambien
 *  mientras se escribe. Sin JS, el <noscript><meta refresh> de siempre, que no se pone mientras se escribe (?r=N, ok=1, error)
 *  para no perder el texto a medias.
 *  Dos vistas (subpestañas «Por hilos» / «Por tiempo»): por hilos, la de por defecto, agrupa cada mensaje con sus respuestas
 *  (reply_to: el mensaje al que se responde; si se escribe #N a mano, el primero), el hilo con actividad mas reciente arriba y, dentro, del mas antiguo al mas nuevo con las respuestas
 *  sangradas segun a quien responden (sin rayas entre mensajes); ?v=tiempo es el flujo cronologico de antes, el mas reciente arriba. La vista viaja en la URL (no hay cookie): responder, publicar, borrar, paginar y el refresco la conservan. */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/chat.php';
require __DIR__ . '/../lib/moderacion.php';
require __DIR__ . '/../lib/sigfrid.php';   // Sigfrid, el ayudante del Chat (migra-182)
require __DIR__ . '/../lib/imagen.php';    // imagen adjunta (migra-203)
require __DIR__ . '/../lib/encuesta.php';  // encuestas en los mensajes (migra-204)
if ((string)cfg('chat_enabled', '1') !== '1') redirect('/');

$u = user();
[$anonAlias, $anonKey] = chat_anon();
$canWrite = $u || (string)cfg('chat_anon', '1') === '1';
$maxLen = min(1000, max(50, (int)cfg('chat_max_len', 500)));
$err = null;
$hilos = (string)($_GET['v'] ?? '') !== 'tiempo';   // por hilos es la vista por defecto; ?v=tiempo, el flujo cronologico (?v=hilos de enlaces antiguos sigue valiendo)
$base = '/chat' . ($hilos ? '' : '?v=tiempo');   // la vista elegida va en todos los enlaces y redirecciones
$amp = $hilos ? '?' : '&';
$conImg = chat_image_can();   // imagen adjunta (migra-203): con cuenta y aura

// el POST entero supero post_max_size (una imagen enorme) y PHP lo descarto: se avisa en vez de no hacer nada
if (post_descartado()) $err = t('El envío era demasiado grande (la foto, seguramente) y el servidor lo ha descartado entero. El máximo por foto es %d MB.', imagen_max_mb());
elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('act') === 'borrar_total' && is_admin()) {   // admin: desaparece sin dejar aviso (status gone, como el borrado propio); queda en el registro y se puede deshacer desde moderacion (migra-176)
        $id = (int)post('id');
        mod_log_post($pdo, 'chat');
        if (function_exists('mod_undo_chat')) mod_undo_chat($pdo, $id);
        chat_image_drop($pdo, $id);   // la imagen adjunta se va con el mensaje (migra-203); deshacer devuelve el texto, no la imagen
        $pdo->prepare("UPDATE chat SET status = 'gone' WHERE msg_id = ?")->execute([$id]);
        redirect($base . $amp . 'ok=1');
    }
    if (post('act') === 'borrar') {
        $id = (int)post('id');
        $st = $pdo->prepare("SELECT * FROM chat WHERE msg_id = ?"); $st->execute([$id]);
        if (($m = $st->fetch()) && chat_can_delete_own($m, $u, $u ? null : $anonKey)) { chat_image_drop($pdo, $id); $pdo->prepare("UPDATE chat SET status = 'gone' WHERE msg_id = ?")->execute([$id]); }
        redirect($base);
    }
    if (post('act') === 'anuncio') {   // admin/mod: marcar o quitar «mensaje a la comunidad» (migra-121)
        $id = (int)post('id');
        if (is_mod()) {
            $q = $pdo->prepare("SELECT anuncio, user_id FROM chat WHERE msg_id = ? AND status = 'ok' AND deleted = 0"); $q->execute([$id]);
            if ($row = $q->fetch()) {
                // marcar un mensaje AJENO pide confirmacion (migra-186): el megafono esta al lado de editar/eliminar y se pulsaba sin querer;
                // el propio, y quitar la marca, siguen siendo un clic. Se guarda quien marca (anuncio_by) para enseñarlo en la franja.
                if (!(int)$row['anuncio'] && (int)$row['user_id'] !== (int)$u['user_id'] && post('seguro') !== '1') redirect($base . $amp . "anun=$id#m$id");
                mod_log_post($pdo, 'chat');   // registro (migra-134)
                $pdo->prepare("UPDATE chat SET anuncio_by = IF(anuncio = 1, NULL, ?), anuncio = 1 - anuncio WHERE msg_id = ?")->execute([(int)$u["user_id"], $id]);   // anuncio_by antes: MySQL evalua el SET de izquierda a derecha con el valor ya cambiado
            }
        }
        if (post('back') === 'franja') redirect($base);   // quitado desde la franja de arriba (10/10/2026): se vuelve al chat, no al mensaje
        redirect($base . $amp . "m=$id" . (isset($_POST['js']) ? '' : "#m$id"));
    }
    if (!$canWrite) redirect('/login');
    $content = trim(preg_replace("/\r\n?/", "\n", post('content')));
    $content = mb_substr($content, 0, $maxLen);
    if (mb_strlen($content) < 1) redirect($base);
    $limit = (int)cfg($u ? 'chat_per_hour' : 'chat_anon_per_hour', $u ? 30 : 10);
    $encuesta = $u ? encuesta_desde_post($content) : null;   // encuesta en el mensaje (migra-204): solo con cuenta
    if (chat_recent_count($pdo, $u, $u ? null : $anonKey) >= $limit) $err = t('Demasiados mensajes seguidos: espera un rato.');
    elseif (is_string($encuesta)) $err = $encuesta;
    else {
        $ref = (int)post('reply_to');   // «responder» deja de escribir #N: el destino viaja en un campo oculto (02/12/2026)
        if (!$ref) $ref = chat_first_ref($content);   // compatibilidad: un #N escrito a mano sigue valiendo
        if ($ref) { $q = $pdo->prepare("SELECT 1 FROM chat WHERE msg_id = ? AND status = 'ok' AND deleted = 0"); $q->execute([$ref]); if (!$q->fetchColumn()) $ref = null; }
        $anuncio = is_mod() && post('anuncio') === '1' ? 1 : 0;   // mensaje a la comunidad: solo admin/mod (migra-121)
        $premod = !$u && premod_anon();   // anonimo con premod_anon = 1 (migra-183): entra oculto y lo aprueba un moderador en /moderacion
        // imagen adjunta (migra-203): solo con cuenta y aura; si falla, el mensaje se publica igual sin ella y se dice por que
        $image = null;
        if ($conImg && !empty($_FILES['photo'])) {
            $image = imagen_comentario_desde_subida($_FILES['photo'], $ierr);
            if ($ierr) $_SESSION['flash_err'] = $ierr;
        }
        $pdo->prepare("INSERT INTO chat (user_id, alias, anon_key, reply_to, content, anuncio, status) VALUES (?,?,?,?,?,?,?)")
            ->execute([$u ? $u['user_id'] : null, $u ? '' : $anonAlias, $u ? null : $anonKey, $ref, $content, $anuncio, $premod ? 'pending_mod' : 'ok']);
        $mid = (int)$pdo->lastInsertId();
        if ($image) $pdo->prepare("UPDATE chat SET image = ? WHERE msg_id = ?")->execute([$image, $mid]);   // aparte del INSERT: sin la migra-203 aplicada fallaria solo esto, no el mensaje
        if ($encuesta) { try { encuesta_crear($pdo, $encuesta, (int)$u['user_id'], null, $mid); } catch (Throwable $e) { $_SESSION['flash_err'] = t('No se ha podido crear la encuesta.'); } }   // migra-204
        ip_log_add($pdo, 'chat', $u ? (int)$u['user_id'] : null, $mid);   // registro de IP con caducidad (migra-193)
        if ($premod) { mod_premod($pdo, 'chat', $mid, 'ok'); redirect($base . $amp . 'premod=1'); }
        mod_enqueue($pdo, 'chat', $mid);   // posmoderacion: la IA local lo revisa despues
        avisos_chat($pdo, $mid, $u ? (int)$u['user_id'] : null, $u ? (string)$u['login'] : $anonAlias, $content, $ref);   // @mencionados y autor del mensaje respondido
        sigfrid_contestar($pdo, $mid, $content, $u, $u ? '' : $anonAlias);   // Sigfrid, el ayudante (migra-182): si le hablan, responde citando este mensaje
        redirect($base . $amp . 'ok=1' . (isset($_POST['js']) ? '' : '#m' . $mid));   // con JS (app/scroll.js) sin ancla: el script restaura el scroll
    }
}

$per = max(10, (int)cfg('chat_per_page', 50));
$page = page_num();
$goto = (int)($_GET['m'] ?? $_GET['anun'] ?? 0);   // ?anun=N (migra-186): confirmar la marca de aviso sobre el mensaje N, en su pagina
sigfrid_caducar($pdo);   // esperas vencidas del Sigfrid conversacional (migra-187), antes de leer los mensajes
$sel = "SELECT c.*, u.login, cv.value AS my_vote FROM chat c LEFT JOIN users u ON u.user_id = c.user_id
        LEFT JOIN chat_votes cv ON cv.msg_id = c.msg_id AND cv.user_id = ?";   // my_vote: sol (1) o lagrima (-1) del usuario actual (NULL si ninguno o anonimo); migra-074
$uid = (int)($u['user_id'] ?? 0);
$sangria = [];   // vista por hilos: msg_id => nivel de sangria de una respuesta (1 = responde al que abre el hilo, 2 = a una respuesta... tope 6); $cabeza: msg_id => true si abre hilo
$cabeza = [];
if ($hilos) {
    // Hilos de los ultimos mensajes visibles (tope: 3000, de sobra para el Chat): la raiz de cada mensaje se saca subiendo por reply_to
    // mientras el citado siga visible; los hilos se ordenan por su mensaje mas reciente y se paginan por hilos (20 por pagina).
    $padre = $pdo->query("SELECT msg_id, reply_to FROM chat WHERE " . chat_visible_sql() . " ORDER BY msg_id DESC LIMIT 3000")->fetchAll(PDO::FETCH_KEY_PAIR);
    $raiz = function (int $id) use ($padre): int {
        for ($n = 0; $n < 200 && !empty($padre[$id]) && array_key_exists((int)$padre[$id], $padre) && (int)$padre[$id] < $id; $n++) $id = (int)$padre[$id];
        return $id;
    };
    $nivel = function (int $id) use ($padre): int {   // pasos hasta la raiz: cuanto se sangra
        for ($n = 0; $n < 200 && !empty($padre[$id]) && array_key_exists((int)$padre[$id], $padre) && (int)$padre[$id] < $id; $n++) $id = (int)$padre[$id];
        return $n;
    };
    $grupos = [];   // raiz => [msg_id...]; las claves quedan ya por actividad mas reciente (la consulta viene del mas nuevo al mas viejo)
    foreach ($padre as $id => $p) $grupos[$raiz((int)$id)][] = (int)$id;
    $porPag = 20;
    $total = count($grupos);
    $pages = max(1, (int)ceil($total / $porPag));
    if ($goto > 0 && array_key_exists($goto, $padre)) $page = intdiv((int)array_search($raiz($goto), array_keys($grupos), true), $porPag) + 1;
    $page = min($page, $pages);
    $trozo = array_slice($grupos, ($page - 1) * $porPag, $porPag, true);
    $rows = [];
    if ($trozo) {
        $todos = array_merge(...array_values($trozo));
        $st = $pdo->prepare("$sel WHERE c.msg_id IN (" . implode(',', array_map('intval', $todos)) . ")");
        $st->execute([$uid]);
        $porId = array_column($st->fetchAll(), null, 'msg_id');
        foreach ($trozo as $r => $lista) {
            // dentro del hilo, en arbol: cada respuesta justo debajo del mensaje al que responde (y entre hermanas, la mas antigua primero)
            sort($lista);
            $hijos = [];
            foreach ($lista as $id) if ($id !== (int)$r) $hijos[(int)$padre[$id]][] = $id;
            $orden = []; $pila = [(int)$r];
            while ($pila) { $id = array_pop($pila); $orden[] = $id; foreach (array_reverse($hijos[$id] ?? []) as $h) $pila[] = $h; }
            foreach ($orden as $id) if (isset($porId[$id])) { $rows[] = $porId[$id]; if ($id === (int)$r) $cabeza[$id] = true; else $sangria[$id] = min(6, max(1, $nivel($id))); }
        }
    }
} else {
    if ($goto > 0) $page = chat_page_of($pdo, $goto);
    $total = (int)$pdo->query("SELECT COUNT(*) FROM chat WHERE " . chat_visible_sql())->fetchColumn();   // los avisos de borrado caducan (chat_deleted_minutes)
    $pages = max(1, (int)ceil($total / $per));
    $page = min($page, $pages);
    $st = $pdo->prepare("$sel WHERE " . chat_visible_sql('c') . " ORDER BY c.msg_id DESC LIMIT ? OFFSET ?");
    $st->bindValue(1, $uid, PDO::PARAM_INT); $st->bindValue(2, $per, PDO::PARAM_INT); $st->bindValue(3, ($page - 1) * $per, PDO::PARAM_INT); $st->execute();
    $rows = $st->fetchAll();
}
// mensajes a los que responden los de esta pagina: autor y extracto para el chip de arriba (02/12/2026)
$rtRows = []; $rtIds = [];
foreach ($rows as $m) if (!empty($m['reply_to'])) $rtIds[(int)$m['reply_to']] = true;
if ($rtIds) {
    $in = implode(',', array_map('intval', array_keys($rtIds)));
    foreach ($pdo->query("SELECT c.msg_id, c.user_id, c.alias, c.content, c.deleted, u.login FROM chat c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.msg_id IN ($in) AND c.status = 'ok'") as $r) $rtRows[(int)$r['msg_id']] = $r;   // nunca el texto de un mensaje oculto
}
$ids = []; $mentions = [];
foreach ($rows as $m) { $ids[(int)$m['msg_id']] = true; foreach (chat_mentions($m['content']) as $n) $mentions[$n] = true; }
$logins = [];
if ($mentions) {
    $q = $pdo->prepare("SELECT user_id, login FROM users WHERE LOWER(login) IN (" . implode(',', array_fill(0, count($mentions), '?')) . ")");
    $q->execute(array_keys($mentions));
    foreach ($q->fetchAll() as $r) $logins[strtolower($r['login'])] = ghost_veiled($r['user_id']) ? ['alias' => ghost_alias((int)$r['user_id'])] : $r['login'];   // velados por ghosteo: alias, sin enlace
}
// vista previa del mensaje citado (#N): al pasar el ratón por el enlace sale el texto del mensaje, sin click (CSS, sin JS)
$previews = [];
foreach ($rows as $m) $previews[(int)$m['msg_id']] = chat_preview($m, $logins, $ids);
$encuestas = encuestas_de_chat($pdo, array_keys($ids));   // encuestas de los mensajes de esta pagina (migra-204)
// a quién se responde: ?r=N («responder») o ?q=N&p=P («citar un párrafo», 10/12/2026; el mismo sistema que en los comentarios)
$replyTo = (int)($_GET['r'] ?? 0);
$citePar = max(1, (int)($_GET['p'] ?? 1));
$citeTo = (int)($_GET['q'] ?? 0);
$targetId = $replyTo > 0 ? $replyTo : $citeTo;
$replyWho = '';
$replyRow = null;
if ($targetId > 0) {
    $q = $pdo->prepare("SELECT c.msg_id, c.user_id, c.alias, c.content, c.deleted, u.login FROM chat c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.msg_id = ? AND c.status = 'ok' AND c.deleted = 0");
    $q->execute([$targetId]);
    if ($r = $q->fetch()) { $replyRow = $r; $replyTo = (int)$r['msg_id']; $replyWho = chat_who($r); }
    else { $replyTo = 0; $citeTo = 0; }
}
$prefill = ($citeTo > 0 && $replyRow) ? chat_cita_bloque($replyRow, $citePar) : '';   // la cita de ese párrafo, ya con los >
$writing = $replyTo > 0 || $prefill !== '' || isset($_GET['ok']) || isset($_GET['premod']) || isset($_GET['anun']) || $err;

// participantes del Chat para el selector de @ (quienes han escrito en esta pagina): mismos criterios que en el hilo
$parts = []; $anons = [];
$meId = (int)($u['user_id'] ?? 0);
foreach ($rows as $m) {
    if (!empty($m['user_id']) && !empty($m['login'])) {
        $uid = (int)$m['user_id'];
        if ($uid === $meId || ghost_veiled($uid)) continue;
        if (!isset($parts[$uid])) $parts[$uid] = ['login' => (string)$m['login'], 'n' => 0];
        $parts[$uid]['n']++;
    } elseif (empty($m['user_id']) && !empty($m['alias'])) $anons[(string)$m['alias']] = true;
}
$parts = array_values($parts);
usort($parts, fn($a, $b) => ($b['n'] <=> $a['n']) ?: strcasecmp($a['login'], $b['login']));
$parts = array_slice($parts, 0, 40);
foreach (array_slice(array_keys($anons), 0, 10) as $al) $parts[] = ['login' => $al, 'n' => 0, 'anon' => true];

$refrescoJs = max(0, (int)cfg('chat_refresh_sec', 60));   // con JS (fetch, sin recargar): siempre; 0 = nunca
// Sigfrid conversacional (migra-187): si en esta pagina hay un «un momento, que lo miro» esperando al PC, se refresca mas deprisa hasta que llegue
// (sigfrid_refresco_seg, 2 s desde la migra-208; antes 6 fijos). escribir.js vuelve al ritmo normal en cuanto la pagina deja de pedirlo.
$sigRef = max(1, (int)cfg('sigfrid_refresco_seg', 2));
if (sigfrid_pendientes($pdo, array_keys($ids))) $refrescoJs = $refrescoJs > 0 ? min($refrescoJs, $sigRef) : $sigRef;
$refresco = $writing ? 0 : $refrescoJs;                      // sin JS (meta refresh): no mientras se escribe
page_header(t('Chat'), 'chat', $refresco ? '<noscript>' . refresh_meta($refresco) . '</noscript>' : '');
echo "<nav class=\"sub\"><a href=\"/chat\"" . ($hilos ? ' class="on"' : '') . ">" . t('Por hilos') . "</a><a href=\"/chat?v=tiempo\"" . ($hilos ? '' : ' class="on"') . ">" . t('Por tiempo') . "</a><a class=\"ayuda\" href=\"/empezar\">" . icon('help') . "<span>" . t('Cómo empezar') . "</span></a></nav>";   // la FAQ de arranque (migra-122), a la derecha
echo "<div class=\"chat" . ($hilos ? ' hilos' : '') . "\"" . ($refrescoJs ? " data-refresh=\"$refrescoJs\" data-refresh-url=\"" . h(refresh_url()) . "\"" : '') . ">";
// quien es Sigfrid (09/11/2026): aviso de ayuda cerrable (migra-181), solo si esta encendido; con su nombre en vigor
if (sigfrid_on()) { $sl = h((string)cfg('sigfrid_login', 'Sigfrid')); echo "<p class=\"notice ayuda\" data-k=\"chat-sigfrid\">" . t('Aquí vive <b>%s</b>, el ayudante del Chat. Es un bot: menciónalo con <b>@%s</b> y pregúntale qué hay en el radar o en portada, quién va ganando el concurso de relatos, cuál es el medio más leído o cómo van tus envíos. Responde debajo de tu mensaje y solo lee datos públicos: no modera ni opina. Escribe «@%s ayuda» para ver todo lo que sabe hacer.', $sl, $sl, $sl) . "</p>"; }
// el cuadro de escribir: arriba; al responder (?r=N) o citar un párrafo (?q=N&p=P) sale justo debajo de ese mensaje si está en esta página.
// Un solo cuadro con los mismos ingredientes que en los hilos (multicita, 10/12/2026): caja «Respondiendo a…», chips de citas y selector de @.
$box = function (bool $reply) use ($u, $anonAlias, $maxLen, $replyTo, $replyWho, $base, $conImg, $prefill, $parts) {
    echo "<form class=\"chatbox" . ($reply ? ' reply' : '') . "\" method=\"post\" id=\"escribir\"" . ($conImg ? ' enctype="multipart/form-data"' : '') . ">";
    echo "<input type=\"hidden\" name=\"reply_to\" id=\"composer-parent-id\" value=\"" . ($reply ? (int)$replyTo : '') . "\">";
    echo "<div class=\"meta replying\" id=\"composer-parent\"" . ($reply ? '' : ' hidden') . ">" . t('Respondiendo a') . " <b id=\"composer-parent-name\">" . h($reply ? $replyWho : '') . "</b> · <a href=\"" . h($base) . "\" id=\"composer-parent-x\">" . t('cancelar') . "</a></div>";
    echo "<div class=\"citebar\" id=\"composer-cites\" hidden data-one=\"" . h(t('%d cita')) . "\" data-many=\"" . h(t('%d citas')) . "\" data-quitar=\"" . h(t('quitar esta cita')) . "\"><span class=\"citecount\" id=\"composer-citecount\" aria-live=\"polite\"></span><span class=\"citechips\" id=\"composer-citechips\"></span></div>";
    $ph = $u ? t('Escribe como %s', $u['login']) : t('Escribes como %s (anónimo). Con cuenta, con tu nombre.', $anonAlias);
    echo "<textarea name=\"content\" maxlength=\"$maxLen\" rows=\"2\" placeholder=\"" . h($ph) . "\" required" . (($reply || $prefill !== '') ? " autofocus" : "") . ">" . h($prefill) . "</textarea>";
    echo md_ayuda();
    if ($parts) {   // selector de @: quienes han escrito en esta página; los anónimos, sin aviso
        echo "<div class=\"atpick\" id=\"composer-atpick\" hidden><input type=\"search\" id=\"composer-atsearch\" placeholder=\"" . h(t('Buscar')) . "\" aria-label=\"" . h(t('Buscar')) . "\" autocomplete=\"off\"><div class=\"atlist\" id=\"composer-atlist\">";
        foreach ($parts as $pp) {
            $isAnon = !empty($pp['anon']);
            echo "<button type=\"button\" class=\"atitem" . ($isAnon ? ' anon' : '') . "\" data-at=\"" . h((string)$pp['login']) . "\"" . ($isAnon ? ' disabled' : '') . "><b>@" . h((string)$pp['login']) . "</b>" . ($isAnon ? "<small>" . h(t('sin aviso')) . "</small>" : '') . "</button>";
        }
        echo "</div><button type=\"button\" class=\"atclose\" id=\"composer-atclose\">" . t('cancelar') . "</button></div>";
    }
    if ($u && !$reply) echo encuesta_form_html($err ? $_POST : []);   // encuesta en el mensaje (migra-204): con cuenta, en el cuadro de arriba
    echo "<div class=\"row\"><small class=\"meta\">" . t('@nick menciona · hasta %d caracteres', $maxLen) . ($reply ? " · <a href=\"" . h($base) . "\">" . t('cancelar') . "</a>" : "") . "</small>";
    if ($parts) echo "<button type=\"button\" class=\"atbtn\" id=\"composer-at\" aria-expanded=\"false\" aria-controls=\"composer-atpick\" title=\"" . h(t('Mencionar a alguien')) . "\" aria-label=\"" . h(t('Mencionar a alguien')) . "\">@</button>";
    if (is_mod()) echo "<label class=\"anuncio\" title=\"" . h(t('marcar como mensaje a la comunidad')) . "\"><input type=\"checkbox\" name=\"anuncio\" value=\"1\">" . icon('mega') . "<span>" . t('Mensaje a la comunidad') . "</span></label>";   // admin/mod (migra-121)
    if ($conImg) echo "<label class=\"cimgpick\" title=\"" . h(t('Adjuntar una imagen (JPG, PNG, WebP); se guarda reducida. También puedes pegarla con Ctrl+V o arrastrarla al cuadro.')) . "\" data-quitar=\"" . h(t('quitar la imagen')) . "\">" . icon('image') . "<span>" . t('Imagen') . "</span><input type=\"file\" name=\"photo\" accept=\"image/*\"></label>";   // migra-203
    echo "<button>" . t('Enviar') . "</button></div></form>";
};
$replyHere = $replyTo > 0 && isset($ids[$replyTo]);   // el mensaje respondido esta en esta pagina: el cuadro va debajo de el
if ($canWrite) {
    if (!$replyHere) $box($replyTo > 0);
} else {
    echo "<p class=\"notice\">" . t('Para escribir en el Chat hace falta una cuenta.') . " <a href=\"/login\">" . t('entrar') . "</a></p>";
}
if ($err) echo "<p class=\"error\">" . h($err) . "</p>";
if (!empty($_SESSION['flash_err'])) { echo "<p class=\"error\">" . h((string)$_SESSION['flash_err']) . "</p>"; unset($_SESSION['flash_err']); }   // la imagen no valio: el mensaje salio sin ella (migra-203)
if (isset($_GET['premod'])) echo "<p class=\"notice\">" . t('Como no estás registrado, tu mensaje tiene que ser aprobado por un moderador antes de publicarse.') . "</p>";   // migra-183
if ($page === 1 && $goto === 0) {   // mensajes a la comunidad (admin/mod, migra-121): los tres ultimos, arriba del flujo, enlazados a su sitio
    // caducan en la franja a los chat_anuncio_dias (migra-186; 0 = nunca): la marca y el resaltado en su sitio se quedan
    $dias = max(0, (int)cfg('chat_anuncio_dias', 7));
    $an = $pdo->query("SELECT c.msg_id, c.content, c.user_id, c.alias, u.login, ub.login AS marcado_por FROM chat c LEFT JOIN users u ON u.user_id = c.user_id LEFT JOIN users ub ON ub.user_id = c.anuncio_by
                        WHERE c.anuncio = 1 AND c.deleted = 0 AND " . chat_visible_sql('c') . ($dias > 0 ? " AND c.created >= NOW() - INTERVAL $dias DAY" : '') . " ORDER BY c.msg_id DESC LIMIT 3")->fetchAll();
    // la franja sale siempre, tambien con el aviso a la vista en la pagina (17/11/2026): por hilos, otro hilo con respuesta mas reciente lo adelanta y el aviso dejaba de estar arriba
    // salvo el que ya es el primer mensaje de la lista: iria dos veces seguidas, resumen y mensaje entero
    $primero = $rows ? (int)$rows[0]['msg_id'] : 0;
    $an = array_filter($an, fn($a) => (int)$a['msg_id'] !== $primero);
    if ($an) {
        echo "<div class=\"anuncios\"><div class=\"ch\"><span class=\"anun\">" . icon('mega') . t('Mensajes a la comunidad') . "</span></div>";
        // moderadores: una x al final para quitar la marca sin ir al mensaje (10/10/2026); los demas solo ven el enlace
        foreach ($an as $a) echo "<div class=\"an\"><a class=\"num\" href=\"" . (isset($ids[(int)$a['msg_id']]) ? '' : "/chat?m={$a['msg_id']}") . "#m{$a['msg_id']}\">#{$a['msg_id']}</a> <b>" . h(chat_who($a)) . "</b> <span>" . h(mb_strimwidth(preg_replace('/\s+/', ' ', (string)$a['content']), 0, 160, '…')) . "</span>"
            . (is_mod() && !empty($a['marcado_por']) && $a['marcado_por'] !== ($a['login'] ?? null) ? " <small class=\"meta\">" . h(t('marcado por %s', (string)$a['marcado_por'])) . "</small>" : '')   // quien lo marco, si no es el autor (migra-186)
            . (is_mod() ? "<form method=\"post\" class=\"inline quitar\"><input type=\"hidden\" name=\"act\" value=\"anuncio\"><input type=\"hidden\" name=\"id\" value=\"{$a['msg_id']}\"><input type=\"hidden\" name=\"back\" value=\"franja\"><button class=\"link\" title=\"" . h(t('quitar la marca de mensaje a la comunidad')) . "\" aria-label=\"" . h(t('quitar la marca de mensaje a la comunidad')) . "\">×</button></form>" : '') . "</div>";   // div y no p: un <form> dentro de <p> lo cierra y la x caia a otra linea
        echo "</div>";
    }
}
if (isset($_GET['reportado'])) echo "<p class=\"notice\">" . t('Gracias: el mensaje queda avisado a los moderadores.') . "</p>";
if (!$rows) echo "<p class=\"end\">" . t('Nadie ha dicho nada todavía. Empieza tú.') . "</p>";
foreach ($rows as $m) {
    $id = (int)$m['msg_id'];
    $who = chat_who($m);
    $del = (int)$m['deleted'] === 1;
    $anun = !$del && (int)($m['anuncio'] ?? 0) === 1;   // mensaje a la comunidad (migra-121): resaltado y con etiqueta
    echo "<article class=\"cm" . ($anun ? ' anuncio' : '') . (isset($sangria[$id]) ? ' rep' : '') . (isset($cabeza[$id]) ? ' top' : '') . ($del ? ' deleted' : '') . ($u && !empty($m['user_id']) && (int)$m['user_id'] === (int)$u['user_id'] ? ' mine' : '') . ($id === $goto ? ' hl' : '') . "\" id=\"m$id\"" . (isset($sangria[$id]) ? " style=\"--lv:{$sangria[$id]}\"" : '') . ">";
    echo "<div class=\"ch\"><a class=\"num\" href=\"#m$id\">#$id</a> ";
    echo (!empty($m['login']) && !ghost_veiled($m['user_id'])) ? "<a class=\"who\" href=\"/u/" . rawurlencode($m['login']) . "\">" . h($who) . "</a>" : "<b class=\"who anon\">" . h($who) . "</b>";   // velado por ghosteo: como un anonimo mas
    echo "<span class=\"meta\"> · " . h(hace($m['created'])) . (!empty($m['edited_at']) && !$del ? " · " . t('editado') : "") . "</span>" . ($anun ? " <span class=\"anun\">" . icon('mega') . t('Mensaje a la comunidad') . "</span>" : "") . "</div>";
    if (!$del && !empty($m['reply_to']) && isset($rtRows[(int)$m['reply_to']]) && !preg_match('/^\s*>/u', (string)$m['content'])) {   // a quién responde; si el texto ya lleva la cita, sobra
        $rt = $rtRows[(int)$m['reply_to']];
        $rtTxt = (int)$rt['deleted'] === 1 ? t(DDD_CHAT_DELETED_TXT) : mb_strimwidth(preg_replace('/\s+/u', ' ', (string)$rt['content']), 0, 90, '…');
        $rtHref = isset($ids[(int)$rt['msg_id']]) ? '#m' . (int)$rt['msg_id'] : '/chat?m=' . (int)$rt['msg_id'] . '#m' . (int)$rt['msg_id'];
        echo '<a class="chatquote" href="' . h($rtHref) . '"><b>' . h(chat_who($rt)) . '</b> ' . h($rtTxt) . '</a>';
    }
    if ($del) echo "<p class=\"delmsg\"><i>" . h(t(DDD_CHAT_DELETED_TXT)) . "</i> · <a href=\"/normas\">" . t('normas') . "</a></p>";
    else {
        // botón «citar» por párrafo, el mismo que en los comentarios (10/12/2026)
        $cite = $canWrite ? ['id' => $id, 'who' => $who, 'head' => chat_cabecera($m), 'href' => $base . $amp . 'q=' . $id . '&amp;p=%d#escribir'] : null;
        echo chat_format($m['content'], $logins, $ids, $previews, $cite);
        if (!empty($encuestas[$id])) echo encuesta_html($pdo, $encuestas[$id], $u, $base . $amp . "m=$id#m$id");   // encuesta del mensaje (migra-204)
        if (!empty($m['image'])) echo "<a class=\"cimg\" href=\"/media/" . h($m['image']) . "\" target=\"_blank\" rel=\"noopener\"><img src=\"/media/" . h($m['image']) . "\" alt=\"\" loading=\"lazy\"></a>";   // imagen adjunta (migra-203): miniatura; a tamaño completo en otra pestaña
    }
    $acts = [];
    if (!$del && $canWrite) $acts[] = "<a class=\"replylink\" href=\"" . h($base . $amp) . "r=$id#escribir\" data-parent=\"$id\" data-parent-who=\"" . h($who) . "\">" . icon('reply') . "<span>" . t('responder') . "</span></a>";   // app/citar.js la maneja sin recargar
    if (!$del && chat_can_delete_own($m, $u, $u ? null : $anonKey)) $acts[] = "<form method=\"post\" class=\"inline\"><input type=\"hidden\" name=\"act\" value=\"borrar\"><input type=\"hidden\" name=\"id\" value=\"$id\"><button class=\"link\" title=\"" . h(t('solo durante %d min', (int)cfg('chat_delete_minutes', 5))) . "\">" . t('borrar') . "</button></form>";
    if (!$del && $u) $acts[] = "<a class=\"replink\" href=\"/reportar?chat=$id\" rel=\"nofollow\">" . t('reportar') . "</a>";
    if (is_admin() && !$del) $acts[] = "<a class=\"modlink\" href=\"/editar-chat?id=$id\">" . t('editar') . "</a>";   // solo administradores (migra-094); los moderadores, solo eliminar
    if (is_mod() && !$del) $acts[] = "<form method=\"post\" class=\"inline\"><input type=\"hidden\" name=\"act\" value=\"anuncio\"><input type=\"hidden\" name=\"id\" value=\"$id\"><button class=\"link anunbtn" . ($anun ? ' on' : '') . "\" title=\"" . h($anun ? t('quitar la marca de mensaje a la comunidad') : t('marcar como mensaje a la comunidad')) . "\" aria-label=\"" . h(t('Mensaje a la comunidad')) . "\">" . icon('mega') . "</button></form>";   // megafono: mensaje a la comunidad (migra-121)
    if (is_mod() && !$del) $acts[] = "<form method=\"post\" action=\"/moderacion\" class=\"inline\"><input type=\"hidden\" name=\"act\" value=\"chat_borrar\"><input type=\"hidden\" name=\"mid\" value=\"$id\"><input type=\"hidden\" name=\"back\" value=\"1\"><button class=\"link modlink\">" . t('eliminar') . "</button></form>";
    if (is_admin()) $acts[] = "<form method=\"post\" class=\"inline\"><input type=\"hidden\" name=\"act\" value=\"borrar_total\"><input type=\"hidden\" name=\"id\" value=\"$id\"><button class=\"link modlink\" title=\"" . h(t('desaparece del todo, sin dejar aviso')) . "\">" . t('borrar del todo') . "</button></form>";   // solo admin (09/11/2026)
    if ($acts || !$del) {
        echo "<div class=\"actions\">" . implode('', $acts);
        // sol / lagrima: registrados sobre mensajes ajenos; el resto (y el autor) ve solo los contadores
        if (!$del) comment_vote_widget($m, $u && (int)$m['user_id'] !== (int)$u['user_id'], '/votar-chat', 'msg_id');
        echo "</div>";
    }
    echo "</article>";
    // confirmacion para marcar como mensaje a la comunidad un mensaje ajeno (migra-186): ?anun=N tras el primer clic en el megafono
    if (is_mod() && !$del && (int)($_GET['anun'] ?? 0) === $id && !(int)($m['anuncio'] ?? 0))
        echo "<form method=\"post\" class=\"notice confirm-anun\"><input type=\"hidden\" name=\"act\" value=\"anuncio\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"seguro\" value=\"1\">"
           . h(($d = max(0, (int)cfg('chat_anuncio_dias', 7))) > 0 ? t('¿Marcar el mensaje #%d de %s como mensaje a la comunidad? Saldrá resaltado y en la franja de arriba durante %d días.', $id, chat_who($m), $d) : t('¿Marcar el mensaje #%d de %s como mensaje a la comunidad? Saldrá resaltado y en la franja de arriba.', $id, chat_who($m))) . " <button class=\"btn sm\">" . t('Sí, marcar') . "</button> <a href=\"" . h($base . $amp) . "m=$id#m$id\">" . t('No') . "</a></form>";
    if ($canWrite && $replyHere && $id === $replyTo) $box(true);
}
echo "</div>";
paginate($base, $page, $total, $hilos ? 20 : $per);
page_footer();
