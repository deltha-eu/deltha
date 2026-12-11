<?php
/** /buscar?q=texto[&en=hilos|foros|comentarios|fuentes|usuarios][&p=N] — buscador interno (migra-085).
 *  FULLTEXT de InnoDB en modo booleano sobre stories (title, content), comments (content) y source_items (title, content);
 *  usuarios por LIKE en el nick. Sin ?en= sale un resumen con los primeros de cada grupo y su total; con ?en= la lista
 *  paginada del grupo. Las palabras de menos de 3 letras (el minimo del indice: innodb_ft_min_token_size) se buscan con
 *  LIKE; una frase entre comillas se busca tal cual. La relevancia la da MATCH ... AGAINST; a igualdad, lo mas reciente.
 *  Solo lo visible: hilos en el radar, portadas o archivo (no pendientes ni rechazados), comentarios ok y no borrados,
 *  fuentes activas (y, si la persona filtra por idioma, solo esas). Usuarios: solo para quien tiene cuenta, como /usuarios.
 *  Los foros van en su propio grupo desde el 10/12/2026 (antes caian en «Hilos», donde se perdian entre las noticias):
 *  «Hilos» es lo del radar, las portadas y las comunidades, y «Foros» los hilos de los foros (stories.forum_id). */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/fuentes.php';
require_once __DIR__ . '/../lib/buscar.php';   // trocear la consulta, MATCH/LIKE, resaltado y extracto (compartido con el perfil, 10/12/2026)

if ((string)cfg('search_enabled', '1') !== '1') redirect('/');

const BUSCAR_RESUMEN = 5;      // resultados por grupo en el resumen

$q  = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($_GET['q'] ?? '')), 0, 80));
$en = (string)($_GET['en'] ?? '');
$GRUPOS = ['hilos' => t('Hilos'), 'foros' => t('Foros'), 'comentarios' => t('Comentarios'), 'fuentes' => t('Fuentes')];
if (user()) $GRUPOS['usuarios'] = t('Usuarios');
if (!isset($GRUPOS[$en])) $en = '';
if (!fuentes_on()) unset($GRUPOS['fuentes']);
$page = page_num();
$per  = (int)cfg('per_page', 20);

function buscar_url(string $q, string $en = ''): string { return '/buscar?q=' . rawurlencode($q) . ($en !== '' ? "&en=$en" : ''); }

/* ---- consultas por grupo: [total, filas] ------------------------------------------------------------------- */
function buscar_hilos(PDO $pdo, array $T, int $limit, int $offset): array {
    [$w, $p] = buscar_where($T, 's.title, s.content', ['s.title', 's.content']);
    [$o, $po] = buscar_orden($T, 's.title, s.content', 's.sent_date');
    // «Hilos» es lo que no es de un foro (radar, portadas y comunidades); los hilos de los foros van en «Foros» (10/12/2026)
    $base = " WHERE s.status IN ('nuevas','destacadas','archived') AND s.forum_id IS NULL" . foros_cerrados_sql() . " AND $w";
    $st = $pdo->prepare("SELECT COUNT(*) FROM stories s$base"); $st->execute($p); $total = (int)$st->fetchColumn();
    $st = $pdo->prepare(story_query_base() . "$base ORDER BY $o LIMIT $limit OFFSET $offset"); $st->execute(array_merge($p, $po));
    return [$total, $st->fetchAll()];
}
/** Hilos de los foros (stories.forum_id), en solo lectura: los de los foros de aura mínima que no se pueden ver quedan fuera. */
function buscar_foros(PDO $pdo, array $T, int $limit, int $offset): array {
    [$w, $p] = buscar_where($T, 's.title, s.content', ['s.title', 's.content']);
    [$o, $po] = buscar_orden($T, 's.title, s.content', 's.sent_date');
    $base = " WHERE s.status IN ('nuevas','destacadas','archived') AND s.forum_id IS NOT NULL" . foros_cerrados_sql() . " AND $w";
    $st = $pdo->prepare("SELECT COUNT(*) FROM stories s$base"); $st->execute($p); $total = (int)$st->fetchColumn();
    $st = $pdo->prepare(story_query_base() . "$base ORDER BY $o LIMIT $limit OFFSET $offset"); $st->execute(array_merge($p, $po));
    return [$total, $st->fetchAll()];
}
function buscar_comentarios(PDO $pdo, array $T, int $limit, int $offset): array {
    [$w, $p] = buscar_where($T, 'c.content', ['c.content']);
    [$o, $po] = buscar_orden($T, 'c.content', 'c.created');
    $base = " FROM comments c JOIN stories s ON s.story_id = c.story_id AND s.status IN ('nuevas','destacadas','archived')" . foros_cerrados_sql() . "
              LEFT JOIN users u ON u.user_id = c.user_id
              WHERE c.status = 'ok' AND c.deleted = 0 AND $w";
    $st = $pdo->prepare("SELECT COUNT(*)$base"); $st->execute($p); $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT c.comment_id, c.story_id, c.user_id, c.alias, c.aura, c.content, c.created, c.likes, u.login, u.avatar, s.title AS story_title$base ORDER BY $o LIMIT $limit OFFSET $offset");
    $st->execute(array_merge($p, $po));
    return [$total, $st->fetchAll()];
}
function buscar_fuentes(PDO $pdo, array $T, int $limit, int $offset): array {
    $src = fuentes_visibles($pdo);   // activas y, si se filtra por idioma, solo esas (agregadores solo si estan encendidos)
    if (!$src) return [0, []];
    $ids = array_column($src, 'source_id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    [$w, $p] = buscar_where($T, 'i.title, i.content', ['i.title', 'i.content']);
    [$o, $po] = buscar_orden($T, 'i.title, i.content', 'i.pub_date');
    $base = " FROM source_items i WHERE i.source_id IN ($in) AND $w";
    $st = $pdo->prepare("SELECT COUNT(*)$base"); $st->execute(array_merge($ids, $p)); $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT i.*$base ORDER BY $o LIMIT $limit OFFSET $offset"); $st->execute(array_merge($ids, $p, $po));
    return [$total, $st->fetchAll()];
}
function buscar_usuarios(PDO $pdo, array $T, int $limit, int $offset): array {
    if (!user()) return [0, []];
    $w = []; $p = [];
    foreach ($T['all'] as $t) { $w[] = '(u.login LIKE ? OR u.bio LIKE ?)'; $p[] = '%' . addcslashes($t, '%_\\') . '%'; $p[] = $p[count($p) - 1]; }
    $base = " FROM users u WHERE u.verified = 1" . ghost_sql_not_in('u.user_id') . " AND " . ($w ? implode(' AND ', $w) : '0');   // sin los velados por ghosteo
    $st = $pdo->prepare("SELECT COUNT(*)$base"); $st->execute($p); $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT u.login, u.aura, u.avatar, u.bio, u.created, u.last_seen$base ORDER BY (u.login LIKE ?) DESC, u.aura DESC, u.created ASC LIMIT $limit OFFSET $offset");
    $st->execute(array_merge($p, [$T['all'] ? $T['all'][0] . '%' : '']));   // primero los que empiezan por lo buscado
    return [$total, $st->fetchAll()];
}

/* ---- pintado ----------------------------------------------------------------------------------------------- */
function buscar_pinta_usuario(array $r, array $T): void {
    echo "<div class=\"ulist\">" . avatar((float)$r['aura'], $r['login'], $r['avatar'], '/u/' . rawurlencode($r['login']));
    echo "<div><b><a href=\"/u/" . rawurlencode($r['login']) . "\">" . buscar_marca(h($r['login']), $T) . "</a></b>";
    echo "<span class=\"meta\"> · " . t('aura') . " " . number_format((float)$r['aura'], 1, ',', '') . " · " . h(t('registro %s', hace($r['created']))) . "</span>";
    if ($r['bio']) echo "<p class=\"bio\">" . buscar_marca(h($r['bio']), $T) . "</p>";
    echo "</div></div>";
}
function buscar_pinta(PDO $pdo, string $grupo, array $rows, array $T): void {
    global $srcPorId;
    foreach ($rows as $r) {
        if ($grupo === 'hilos' || $grupo === 'foros') story_post($pdo, $r, 'compact');
        elseif ($grupo === 'comentarios') buscar_pinta_comentario($r, $T);
        elseif ($grupo === 'fuentes') { if (isset($srcPorId[$r['source_id']])) fuente_post($srcPorId[$r['source_id']], $r, 'compact'); }
        else buscar_pinta_usuario($r, $T);
    }
}
$srcPorId = fuentes_on() ? array_column(fuentes_visibles($pdo), null, 'source_id') : [];
$BUSCA = ['hilos' => 'buscar_hilos', 'foros' => 'buscar_foros', 'comentarios' => 'buscar_comentarios', 'fuentes' => 'buscar_fuentes', 'usuarios' => 'buscar_usuarios'];

header('Cache-Control: private, no-cache');
page_header(t('Buscar'), 'buscar', '', $q !== '' ? t('Buscar') . ": $q" : '');
echo "<form class=\"buscar\" action=\"/buscar\" method=\"get\" role=\"search\">";
echo "<input type=\"search\" name=\"q\" value=\"" . h($q) . "\" placeholder=\"" . h(t('Buscar en %s', cfg('site_name'))) . "\" aria-label=\"" . t('Buscar') . "\" autofocus maxlength=\"80\">";
if ($en !== '') echo "<input type=\"hidden\" name=\"en\" value=\"$en\">";
echo "<button type=\"submit\" aria-label=\"" . t('Buscar') . "\">" . icon('search') . "</button></form>";

if ($q === '') {
    echo "<p class=\"notice ayuda\" data-k=\"buscar\">" . (user() ? t('Busca en los hilos, los comentarios, las noticias de los medios y substacks y la gente.') : t('Busca en los hilos, los comentarios y las noticias de los medios y substacks.')) . " " . t('Las palabras se buscan por su comienzo («vacuna» encuentra «vacunas»); una frase entre comillas, tal cual.') . "</p>";
    page_footer(); exit;
}
$T = buscar_terminos($q);
if (mb_strlen(implode('', $T['all'])) < BUSCAR_MIN) {
    echo "<p class=\"end\">" . t('Escribe al menos %d letras.', BUSCAR_MIN) . "</p>";
    page_footer(); exit;
}

// pestañas: Todo · Hilos · Foros · Comentarios · Fuentes · Usuarios
echo "<nav class=\"sub\"><a href=\"" . h(buscar_url($q)) . "\"" . ($en === '' ? ' class="on"' : '') . ">" . t('Todo') . "</a>";
foreach ($GRUPOS as $k => $label) echo "<a href=\"" . h(buscar_url($q, $k)) . "\"" . ($k === $en ? ' class="on"' : '') . ">" . h($label) . "</a>";
echo "</nav>";

if ($en === '') {
    $hay = false;
    foreach ($GRUPOS as $k => $label) {
        [$total, $rows] = $BUSCA[$k]($pdo, $T, BUSCAR_RESUMEN, 0);
        if ($total === 0) continue;
        $hay = true;
        echo "<h3 class=\"sec grupo\"><a href=\"" . h(buscar_url($q, $k)) . "\">" . h($label) . "</a> <span class=\"meta\">· " . h(t('%d resultados', $total)) . "</span></h3>";
        buscar_pinta($pdo, $k, $rows, $T);
        if ($total > BUSCAR_RESUMEN) echo "<p class=\"more\"><a href=\"" . h(buscar_url($q, $k)) . "\">" . t('ver todos') . " (" . $total . ")</a></p>";
    }
    if (!$hay) echo "<p class=\"end\">" . t('Nada encontrado para «%s».', h($q)) . "</p>";
} else {
    [$total, $rows] = $BUSCA[$en]($pdo, $T, $per, page_offset($page));
    echo "<p class=\"notice\">" . h(t('%d resultados', $total)) . " · " . h($GRUPOS[$en]) . " · «" . h($q) . "»</p>";
    buscar_pinta($pdo, $en, $rows, $T);
    if (!$rows) echo "<p class=\"end\">" . t('Nada encontrado para «%s».', h($q)) . "</p>";
    paginate(buscar_url($q, $en), $page, $total);
}
page_footer();
