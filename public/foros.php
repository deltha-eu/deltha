<?php
/** /foros — la seccion Foros (migra-159, 16/10/2026; antes /originales). /foros es la lista de foros (02/12/2026), con los que
 *  sigo los primeros y su «Seguir»; dentro de un foro (/foros?f=slug) va la lista de hilos, con una pestaña por foro (tabla forums,
 *  admin > Foros): Originales (lo que era Originales: cada original es un hilo), Deltha (hablar del sitio) y los que se creen
 *  (Areopago, apagado hasta su importacion). Los foros apagados solo los ve (y abre) el admin.
 *  Lista de hilos al estilo foro: titulo, autor, tema, respuestas y ultima actividad; se pulsa y se abre el hilo (/hilo/N, el de siempre).
 *  Orden segun el foro: 'fecha' (hilo mas reciente arriba) o 'actividad' (ultimo mensaje arriba). Las destacadas (pins, grupo = slug
 *  del foro) van las primeras en la pagina 1. Los hilos no pasan por el radar ni van a las portadas: se leen, se votan y se comentan aqui. */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/usenet.php';   // pestaña Usenet (migra-206)
foco_por_defecto();   // los foros se leen en modo sin distracciones salvo que el lector lo haya quitado (lib/app.php)
$GLOBALS['DDD_SIN_GHOST'] = true;   // en los foros no hay velo Ghost: el autor del hilo sale con su nombre desde el primer minuto (20/10/2026)

$visibles = foros(is_admin());
$slug = (string)($_GET['f'] ?? '');
if ($slug === '') { foros_lista($visibles); exit; }   // sin ?f=, la lista de foros (02/12/2026)
$f = foro($slug);
if ($f && $f['status'] !== 'on' && !is_admin()) $f = null;   // apagado: para la gente no existe
if (!$f) { http_response_code(404); page_header(t('Foros'), 'foros'); echo "<p class=\"end\">" . t('Ese foro no existe.') . ' <a href="/foros">' . t('Volver a los foros') . "</a></p>"; page_footer(); exit; }
if (!foro_abierto($f)) { http_response_code(403); page_header(t('Foros'), 'foros'); echo "<p class=\"end\">" . h(foro_cerrado_txt($f)) . ' <a href="/foros">' . t('Volver a los foros') . "</a></p>"; page_footer(); exit; }   // aura minima (migra-165)
$fid = (int)$f['forum_id'];
$page = page_num();
$ml = stories_mylang_sql();
// destacadas (migra-125): las primeras en la pagina 1, con halo; aqui no hay halo automatico en la primera
$pins = pins_stories($pdo, (string)$f['slug']);
$np = $pins ? " AND s.story_id NOT IN (" . implode(',', array_map(fn($x) => (int)$x['story_id'], $pins)) . ")" : '';
$where = "s.content_type='article' AND s.forum_id = ? AND s.status IN ('nuevas','destacadas','archived')$ml$np";
$cnt = $pdo->prepare("SELECT COUNT(*) FROM stories s WHERE $where"); $cnt->execute([$fid]); $total = (int)$cnt->fetchColumn();
// ultima actividad = stories.last_activity (migra-170; antes una subconsulta sobre comments por fila), con la subconsulta de respaldo si falta
$act = "COALESCE(s.last_activity, GREATEST(s.sent_date, COALESCE((SELECT MAX(c.created) FROM comments c WHERE c.story_id = s.story_id AND c.status = 'ok'), s.sent_date)))";
$orden = $f['orden'] === 'actividad' ? "last_act DESC, s.story_id DESC" : "s.sent_date DESC";
$st = $pdo->prepare(str_replace('SELECT s.*,', "SELECT s.*, $act AS last_act,", story_query_base()) . " WHERE $where ORDER BY $orden LIMIT ? OFFSET ?");
$st->bindValue(1, $fid, PDO::PARAM_INT);
$st->bindValue(2, (int)cfg('per_page', 20), PDO::PARAM_INT);
$st->bindValue(3, page_offset($page), PDO::PARAM_INT);
$st->execute();
$filas = $st->fetchAll();
// hilos sin leer (migra-170): solo si se sigue este foro; suelo = desde cuando se sigue
$pend = foro_seguido($fid) ? story_reads_pendientes($pdo, array_merge($page === 1 ? $pins : [], $filas), foros_seguidos()[$fid]) : [];
$nuevo = $pend ? hilos_primer_nuevo($pdo, array_keys($pend)) : [];   // primer mensaje sin leer de cada uno: el titulo lleva a el (18/11/2026)

/** La lista de foros (/foros, 02/12/2026): los activos, cada uno con su «Seguir», y **los que sigo los primeros** (se nota por
 *  el «Siguiendo» y por la burbuja de hilos sin leer). Cada fila lleva a la lista de hilos del foro (/foros?f=slug). Sin sesión,
 *  los mismos foros sin botón de seguir. (Antes eran dos pestañas, «Mis foros» y «Todos los foros»; se quedó el contenido de
 *  «Todos», con los seguidos delante.) */
function foros_lista(array $visibles): void {
    global $pdo;
    $seg = foros_seguidos();
    $rows = [];
    foreach ($visibles as $k => $x) if (isset($seg[(int)$x['forum_id']])) $rows[$k] = $x;   // primero los que sigo, en el orden de siempre
    foreach ($visibles as $k => $x) if (!isset($rows[$k])) $rows[$k] = $x;
    // hilos y última actividad por foro, y cuántos lo siguen (dos consultas: son un puñado de foros)
    $nh = $ns = [];
    try {
        foreach ($pdo->query("SELECT forum_id, COUNT(*) n, MAX(last_activity) last FROM stories WHERE content_type = 'article' AND forum_id IS NOT NULL AND status IN ('nuevas','destacadas','archived') GROUP BY forum_id") as $r) $nh[(int)$r['forum_id']] = [(int)$r['n'], (string)($r['last'] ?? '')];
    } catch (Throwable $e) {}
    try {
        foreach ($pdo->query("SELECT forum_id, COUNT(*) n FROM user_forums GROUP BY forum_id") as $r) $ns[(int)$r['forum_id']] = (int)$r['n'];
    } catch (Throwable $e) {}
    $nl = foros_sin_leer();   // hilos sin leer por foro seguido: burbuja en la fila

    page_header(t('Foros'), 'foros');
    // Usenet se ordena como un foro más (migra-233, 11/12/2026; admin → Foros, columna «orden»): 0 = arriba de todo, por delante
    // también de los que sigo (como nació, el 10/12/2026); 1–250 = entre los foros que no sigo, delante del primero cuyo orden
    // no sea menor que el suyo (los que sigo van siempre antes, y Usenet no se sigue). Si no le toca antes de ninguno, el último.
    $upos = max(0, min(250, (int)cfg('usenet_position', 0)));
    $upuesto = false;
    if ($upos === 0) { usenet_fila($pdo); $upuesto = true; }
    if (!$rows) echo "<p class=\"end\">" . t('Todavía no hay foros.') . "</p>";
    foreach ($rows as $x) {
        $fid = (int)$x['forum_id'];
        if (!$upuesto && !isset($seg[$fid]) && (int)$x['position'] >= $upos) { usenet_fila($pdo); $upuesto = true; }
        [$n, $last] = $nh[$fid] ?? [0, ''];
        $cuerpo = "<span class=\"av sys\">" . icon('chat') . "</span><div class=\"fzt\"><b>" . h($x['name']) . "</b>"
                . ($x['status'] !== 'on' ? " <small>(" . t('apagado') . ")</small>" : '')
                . (!empty($nl[$fid]) ? " <i class=\"badge\" title=\"" . h(t('%d hilos sin leer', $nl[$fid])) . "\">" . ($nl[$fid] > 99 ? '99+' : $nl[$fid]) . "</i>" : '')
                . "<span class=\"meta\"> · " . t('%d hilos', $n) . (!empty($ns[$fid]) ? " · " . t('%d siguen', $ns[$fid]) : '') . ($last !== '' ? " · " . h(hace($last)) : '') . "</span>"
                . ((string)$x['descr'] !== '' ? "<div class=\"prev\">" . h($x['descr']) . "</div>" : '') . "</div>";
        if ($fav = foro_seguir_form($x)) echo "<div class=\"fz comm\"><a class=\"fzl\" href=\"" . h(foro_url($x)) . "\">$cuerpo</a>$fav</div>";
        else echo "<a class=\"fz comm\" href=\"" . h(foro_url($x)) . "\">$cuerpo</a>";
    }
    if (!$upuesto) usenet_fila($pdo);
    page_footer();
}

/** La fila de Usenet en la lista de foros (10/12/2026; desde la migra-233 en el sitio que diga usenet_position): el mismo formato que la de un foro, con el icono en el color
 *  de acento, la etiqueta «solo lectura» y una línea más marcada debajo, para que se vea que es otra cosa. Sin «Seguir»: los
 *  grupos no se siguen. Cuenta los grupos marcados y sus hilos. */
function usenet_fila(PDO $pdo): void {
    if (!usenet_pestana($pdo)) return;
    $gs = usenet_grupos_activos($pdo);
    $hilos = 0; $last = '';
    foreach ($gs as $g) { $hilos += (int)$g['threads']; if ((string)($g['last_msg'] ?? '') > $last) $last = (string)$g['last_msg']; }
    echo "<a class=\"fz comm unet\" href=\"/usenet\"><span class=\"av sys\">" . icon('news') . "</span><div class=\"fzt\"><b>Usenet</b>"
       . ((string)cfg('usenet_on', '0') !== '1' ? " <small>(" . t('apagado') . ")</small>" : '')
       . " <span class=\"unet-tag\">" . t('solo lectura') . "</span>"
       . "<span class=\"meta\"> · " . t('%d grupos', count($gs)) . " · " . t('%d hilos', $hilos) . ($last !== '' ? " · " . h(hace($last)) : '') . "</span>"
       . "<div class=\"prev\">" . t('Grupos de noticias de Usenet, en solo lectura: lo que se lee aquí se escribe fuera de Deltha.') . "</div></div></a>";
}

/** Una fila de la lista de hilos: avatar del autor, titulo, y debajo autor · tema · respuestas · ultima actividad. */
function hilo_fila(PDO $pdo, array $s, bool $pin = false, bool $unread = false, int $nuevo = 0): void {
    $rev = (int)$s['revealed'] === 1 || ghost_over($s['sent_date']);
    $author = display_name(['login' => $s['login'], 'alias' => $s['author_alias'], 'user_id' => $s['user_id']], $rev);
    $aura = $s['user_id'] ? (float)($s['author_aura'] ?? cfg('aura_start', 5)) : (float)cfg('aura_anon', 5);
    $href = "/hilo/{$s['story_id']}";
    $n = (int)$s['comments'];
    $last = $s['last_act'] ?? $s['sent_date'];
    $p = $pin ? pin_de($pdo, 'story', (int)$s['story_id']) : null;
    // toda la fila es pulsable: el enlace del titulo se extiende a la fila con ::after (CSS); el avatar, por encima, sigue llevando al perfil
    echo "<article class=\"trow" . ($pin ? ' pinned' : '') . ($s['status'] === 'archived' ? ' closed' : '') . ($unread ? ' unread' : '') . "\" id=\"s{$s['story_id']}\"" . ($unread ? " title=\"" . t('sin leer') . "\"" : '') . ">";
    echo who_avatar($s, $rev, $aura, $author);
    echo "<div class=\"tc\"><h2>" . ($pin ? icon('pin') : '') . "<a href=\"" . ($nuevo ? "$href#c$nuevo" : ($n > 0 && !$unread ? "$href#comentarios" : $href)) . "\">" . titulo_html($s['title']) . "</a></h2>";
    echo "<div class=\"meta\"><b>" . h($author) . "</b> · " . h($s['topic']) . lang_tag($s) . " · " . h(hace($s['sent_date']))
       . ($s['status'] === 'archived' ? " · " . t('cerrado') : '')
       . ($p && pin_tag($p) !== '' ? " · " . pin_tag($p) : '') . "</div></div>";
    echo "<div class=\"tn\"><span class=\"n\" title=\"" . t('respuestas') . "\">" . icon('reply') . "<span>$n</span></span>"
       . ($n > 0 ? "<span class=\"last\" title=\"" . t('última respuesta') . "\">" . h(hace($last)) . "</span>" : '') . "</div>";
    echo "</article>";
}

page_header(t('Foros') . ' · ' . $f['name'], 'foros');
// cabecera: solo la vuelta a la lista (02/12/2026: fuera las pestañas de los demás foros, el título ya dice en cuál estás);
// a la derecha, «Seguir» y «Nuevo hilo»
echo "<nav class=\"sub foros\">";
echo "<a href=\"/foros\">" . t('Volver a los foros') . "</a>";
echo "<span class=\"acts\">" . foro_seguir_form($f) . "<a class=\"ayuda\" href=\"/articulo?f=" . h($f['slug']) . "\">" . icon('plus') . t('Nuevo hilo') . "</a></span>";
echo "</nav>";
if (isset($_GET['premod'])) echo "<p class=\"notice\">" . t('Como no estás registrado, tu envío al foro tiene que ser aprobado por un moderador antes de publicarse.') . "</p>";   // premoderacion de anonimos (migra-183)
if ($f['status'] !== 'on') echo "<p class=\"notice keep\">" . t('Este foro está apagado: solo lo ves tú (admin). Se enciende en admin → Foros.') . "</p>";
if ((string)$f['descr'] !== '') echo "<p class=\"notice keep\">" . h($f['descr']) . ' <a href="/articulo?f=' . h($f['slug']) . '">' . t('Abre un hilo') . '</a>.</p>';
echo "<div class=\"hilos\">";
$n = 0;
if ($page === 1) foreach ($pins as $s) { hilo_fila($pdo, $s, true, isset($pend[(int)$s['story_id']]), $nuevo[(int)$s['story_id']] ?? 0); $n++; }   // destacadas, las primeras
foreach ($filas as $s) { hilo_fila($pdo, $s, false, isset($pend[(int)$s['story_id']]), $nuevo[(int)$s['story_id']] ?? 0); $n++; }
echo "</div>";
if ($n === 0) echo "<p class=\"end\">" . t('Todavía no hay hilos en este foro.') . ' <a href="/articulo?f=' . h($f['slug']) . '">' . t('Abre el primero') . '</a>.</p>';
paginate(foro_url($f), $page, $total);
page_footer();
