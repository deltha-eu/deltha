<?php
/** /mi-contenido — «Mi contenido» (28/11/2026): todo lo que publican las fuentes, las comunidades y los foros que sigue el
 *  usuario, mezclado y con lo más nuevo arriba; se puede buscar por texto, quedarse con un tipo (medios, substacks, canales,
 *  agregadores, comunidades o foros) y ordenar por fecha o alfabéticamente por el titular. Solo con sesión: a quien no ha
 *  entrado se le manda a /login, como en /mis-fuentes.
 *
 *  Los hilos de los foros que sigue entran desde el 02/12/2026 (`user_forums`, los mismos de la burbuja de /foros): son envíos
 *  con `content_type = 'article'`, así que viajan en la misma mitad que los de las comunidades.
 *
 *  Las dos mitades salen de sitios distintos —las noticias de las fuentes son `source_items` y los envíos de las
 *  comunidades son `stories`—, así que se pagina sobre una UNION de (tipo, id, título, fecha) y luego se piden las filas
 *  enteras de la página para pintarlas con los dibujos de siempre (`fuente_post()` y `story_post()`).
 */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/fuentes.php';   // comunidades_seguidas() vive en app.php

if (!user()) redirect('/login');
$u = user();

// lo que sigue: fuentes de los tipos encendidos (mis_medios ya respeta el catálogo y el idioma) y comunidades públicas
$tipos = fuentes_tipos($pdo);                         // ['medio' => [...], 'newsletter' => ..., ...] de lo que haya
$mias = [];                                           // source_id => fila de la fuente
foreach (array_keys($tipos) as $k) foreach (mis_medios($pdo, $u, $k) as $m) $mias[(int)$m['source_id']] = $m;
$misCom = comunidades_seguidas($pdo, $u);             // filas de communities
$comIds = array_map(fn($c) => (int)$c['community_id'], $misCom);
// foros que sigue y puede ver (ni apagados ni con aura mínima por encima de la suya): sus hilos van también aquí (02/12/2026)
$sigFor = foros_seguidos();
$forIds = [];
foreach (foros() as $f) if (isset($sigFor[(int)$f['forum_id']])) $forIds[] = (int)$f['forum_id'];

$ETIQUETAS = ['medio' => t('Medios'), 'newsletter' => t('Substacks'), 'youtube' => t('Canales'), 'agregador' => t('Agregadores'), 'comunidad' => t('Comunidades'), 'foro' => t('Foros')];
// solo se ofrecen los tipos en los que sigue algo (y en el orden del catálogo), no todo el catálogo
$kindsMios = [];
foreach (array_keys($tipos) as $k) foreach ($mias as $m) if ((string)$m['kind'] === $k) { $kindsMios[] = $k; break; }
$q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
$t = (string)($_GET['t'] ?? '');
if ($t !== '' && !isset($ETIQUETAS[$t])) $t = '';
$o = (string)($_GET['o'] ?? '') === 'alfa' ? 'alfa' : 'fecha';
$p = page_num();

// enlaces que conservan los otros filtros (la vista mira ?q, ?t y ?o)
$url = function (string $t2, string $o2, string $q2 = ''): string {
    $a = [];
    if ($q2 !== '') $a[] = 'q=' . rawurlencode($q2);
    if ($t2 !== '') $a[] = 't=' . rawurlencode($t2);
    if ($o2 !== 'fecha') $a[] = 'o=' . $o2;
    return '/mi-contenido' . ($a ? '?' . implode('&amp;', $a) : '');
};

page_header(t('Mi selección'), 'misfuentes');   // la pieza del menú (antes «Mis fuentes») queda encendida aquí
if (!$mias && !$comIds && !$forIds) {
    echo "<p class=\"end\">" . t('Todavía no sigues ninguna fuente, comunidad ni foro: <a href="/fuentes">elige fuentes</a>, <a href="/comunidades">comunidades</a> o <a href="/foros">foros</a>.') . "</p>";
    page_footer();
    exit;
}

// ---- consulta: dos mitades que se juntan, filtradas por tipo y por texto
// Ventana de tiempo (migra-219, 03/12/2026): sin ella la página contaba y ordenaba en cada visita todo lo publicado por lo que
// se sigue (con 200.000 noticias, entre 1 y 2 s por página). Solo entra lo de los últimos `mi_contenido_days` días (30); 0 = todo.
$dias = max(0, (int)cfg('mi_contenido_days', 30));
$desdeI = $dias > 0 ? " AND i.pub_date >= NOW() - INTERVAL $dias DAY" : '';
$desdeS = $dias > 0 ? " AND s.sent_date >= NOW() - INTERVAL $dias DAY" : '';
// El titular solo viaja en la UNION cuando se ordena por él: por fecha basta (tipo, id, fecha), que en `source_items` sale entero
// del índice idx_source_date (migra-219) sin leer las filas.
$colI = $o === 'alfa' ? 'i.title' : 'NULL';
$colS = $o === 'alfa' ? 's.title' : 'NULL';
$partes = []; $args = [];
$verF = $t === '' || in_array($t, $kindsMios, true);
if ($verF && $mias) {
    $ids = array_keys($mias);
    if ($t !== '') $ids = array_keys(array_filter($mias, fn($m) => (string)$m['kind'] === $t));
    if ($ids) {
        $w = "i.source_id IN (" . implode(',', array_map('intval', $ids)) . ")" . $desdeI;
        if ($q !== '') { $w .= " AND (i.title LIKE ? OR i.content LIKE ?)"; $args[] = '%' . $q . '%'; $args[] = '%' . $q . '%'; }
        $partes[] = "SELECT 'f' AS tipo, i.item_id AS id, $colI AS titulo, i.pub_date AS fecha FROM source_items i WHERE $w";
    }
}
$verC = ($t === '' || $t === 'comunidad') && $comIds;
if ($verC) {
    $w = "s.status IN " . DDD_COMM_PUBLIC . " AND EXISTS (SELECT 1 FROM story_communities sc WHERE sc.story_id = s.story_id AND sc.community_id IN (" . implode(',', $comIds) . "))" . $desdeS;
    if ($q !== '') { $w .= " AND (s.title LIKE ? OR s.content LIKE ?)"; $args[] = '%' . $q . '%'; $args[] = '%' . $q . '%'; }
    $partes[] = "SELECT 'c' AS tipo, s.story_id AS id, $colS AS titulo, s.sent_date AS fecha FROM stories s WHERE $w";
}
// los hilos de los foros que sigue (migra-170): mismos envíos de siempre, content_type = article (02/12/2026)
$verFor = ($t === '' || $t === 'foro') && $forIds;
if ($verFor) {
    $w = "s.content_type = 'article' AND s.status IN " . DDD_COMM_PUBLIC . " AND s.forum_id IN (" . implode(',', $forIds) . ")" . $desdeS;
    if ($q !== '') { $w .= " AND (s.title LIKE ? OR s.content LIKE ?)"; $args[] = '%' . $q . '%'; $args[] = '%' . $q . '%'; }
    $partes[] = "SELECT 'h' AS tipo, s.story_id AS id, $colS AS titulo, s.sent_date AS fecha FROM stories s WHERE $w";
}
if (!$partes) {
    echo "<p class=\"end\">" . t('No hay nada de ese tipo entre lo que sigues.') . "</p>";
    page_footer();
    exit;
}
$union = implode(' UNION ALL ', $partes);
$tot = $pdo->prepare("SELECT COUNT(*) FROM ($union) x");
$tot->execute($args);
$total = (int)$tot->fetchColumn();

$per = max(1, (int)cfg('per_page', 20));
$st = $pdo->prepare("SELECT * FROM ($union) x ORDER BY " . ($o === 'alfa' ? "titulo ASC, fecha DESC" : "fecha DESC") . " LIMIT ? OFFSET ?");
$iArg = 1;
foreach ($args as $a) $st->bindValue($iArg++, $a);
$st->bindValue($iArg++, $per, PDO::PARAM_INT);
$st->bindValue($iArg, page_offset($p), PDO::PARAM_INT);
$st->execute();
$claves = $st->fetchAll();

// filas enteras de la pagina, para los dibujos de siempre
$fId = []; $cId = [];
foreach ($claves as $c) { if ($c['tipo'] === 'f') $fId[] = (int)$c['id']; else $cId[] = (int)$c['id']; }
$items = []; $stories = [];
if ($fId) {
    $in = implode(',', $fId);
    foreach ($pdo->query("SELECT * FROM source_items WHERE item_id IN ($in)") as $r) $items[(int)$r['item_id']] = $r;
}
if ($cId) {
    $in = implode(',', $cId);
    foreach ($pdo->query(story_query_base() . " WHERE s.story_id IN ($in)") as $r) $stories[(int)$r['story_id']] = $r;
}
$sent = fuente_ya_enviadas($pdo, array_map(fn($i) => (string)($i['url'] ?? ''), $items));

// ---- filtros y buscador (misma vista, otros parámetros): tipos como pestañas, orden como segunda fila, buscador debajo
echo "<nav class=\"sub\">";
echo "<a href=\"" . $url('', $o, $q) . "\"" . ($t === '' ? ' class="on"' : '') . ">" . t('Todo') . "</a>";
// las tres últimas, siempre en este orden: Comunidades · Foros · Agregadores (02/12/2026)
foreach ($kindsMios as $k) if ($k !== 'agregador' && isset($ETIQUETAS[$k])) echo "<a href=\"" . $url($k, $o, $q) . "\"" . ($k === $t ? ' class="on"' : '') . ">" . h($ETIQUETAS[$k]) . "</a>";
if ($comIds) echo "<a href=\"" . $url('comunidad', $o, $q) . "\"" . ($t === 'comunidad' ? ' class="on"' : '') . ">" . h($ETIQUETAS['comunidad']) . "</a>";
if ($forIds) echo "<a href=\"" . $url('foro', $o, $q) . "\"" . ($t === 'foro' ? ' class="on"' : '') . ">" . h($ETIQUETAS['foro']) . "</a>";
if (in_array('agregador', $kindsMios, true)) echo "<a href=\"" . $url('agregador', $o, $q) . "\"" . ($t === 'agregador' ? ' class="on"' : '') . ">" . h($ETIQUETAS['agregador']) . "</a>";
echo "</nav>";
echo "<nav class=\"sub fecha\"><span class=\"meta\">" . t('ordenar por') . "</span>";
echo "<a href=\"" . $url($t, 'fecha', $q) . "\"" . ($o === 'fecha' ? ' class="on"' : '') . ">" . t('Último publicado') . "</a>";
echo "<a href=\"" . $url($t, 'alfa', $q) . "\"" . ($o === 'alfa' ? ' class="on"' : '') . ">" . t('Alfabético') . "</a>";
echo "</nav>";
echo "<form class=\"buscar-u\" method=\"get\" action=\"/mi-contenido\">"
   . ($t !== '' ? "<input type=\"hidden\" name=\"t\" value=\"" . h($t) . "\">" : '')
   . ($o !== 'fecha' ? "<input type=\"hidden\" name=\"o\" value=\"" . h($o) . "\">" : '')
   . "<input type=\"search\" name=\"q\" value=\"" . h($q) . "\" maxlength=\"80\" placeholder=\"" . h(t('Buscar en lo que sigo')) . "\"><button>" . t('Buscar') . "</button>"
   . ($q !== '' ? " <a href=\"" . $url($t, $o) . "\">" . t('todos') . "</a>" : '') . "</form>";
echo "<p class=\"notice\">" . ($q !== ''
    ? t('%d coinciden con «%s».', $total, h($q))
    : ($o === 'alfa'
        ? t('Lo que publican las fuentes, comunidades y foros que sigues, por orden alfabético del titular: %d en total.', $total)
        : t('Lo que publican las fuentes, comunidades y foros que sigues, del más nuevo al más viejo: %d en total.', $total))) . ($dias > 0 ? ' ' . t('Se cuenta lo de los últimos %d días.', $dias) : '') . "</p>";

// ---- la lista, en el orden que ha devuelto la consulta
$n = 0;
foreach ($claves as $c) {
    if ($c['tipo'] === 'f') {
        $it = $items[(int)$c['id']] ?? null; $src = $mias[(int)($it['source_id'] ?? 0)] ?? null;
        if (!$it || !$src) continue;
        fuente_post($src, $it, 'compact', $sent);
    } else {
        $s = $stories[(int)$c['id']] ?? null;
        if (!$s) continue;
        story_post($pdo, $s, 'compact', $c['tipo'] !== 'h');   // los hilos de foro, sin flechas: en los foros no se vota
    }
    $n++;
}
if ($n === 0) echo "<p class=\"end\">" . t('No hay nada que coincida con la búsqueda.') . "</p>";
else paginate($url($t, $o, $q), $p, $total, $per);
page_footer();
