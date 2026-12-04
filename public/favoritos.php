<?php
/** /favoritos — pestaña Favoritos del perfil: los envios y articulos que el usuario guardo desde el hilo (privado, solo el dueño). */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
$u = user();
if (!$u) redirect('/login');

page_header(t('Favoritos'), 'favoritos');   // enciende su pestaña del móvil
echo "<div class=\"profile\">" . avatar((float)$u['aura'], $u['login'], $u['avatar']) . "<div><h1>" . h($u['login']) . "</h1>";
if ($u['bio']) echo "<p class=\"bio\">" . h($u['bio']) . "</p>";
echo "<p class=\"meta\">" . t('aura') . " " . number_format((float)$u['aura'], 1, ',', '') . " · <a href=\"/u/" . rawurlencode($u['login']) . "\">" . t('ver perfil público') . "</a> · <a href=\"/salir\">" . t('salir') . "</a></p></div></div>";
profile_tabs('favoritos');

// etiquetas (migra-224): las que usa el lector, como filtro (?e=clave), y el cuadro para etiquetar cada favorito
require_once __DIR__ . '/../lib/etiquetas.php';
$uid = (int)$u['user_id'];
$mias = etq_usuario($pdo, $uid);
$e = (string)($_GET['e'] ?? '');
$filtro = null;
foreach ($mias as $m) if ($m['slug'] === $e) { $filtro = $m; break; }
if ($mias) {
    echo "<nav class=\"etqs\"><a href=\"/favoritos\"" . ($filtro ? '' : ' class="on"') . ">" . h(t('todas')) . "</a>";
    foreach ($mias as $m) echo "<a href=\"/favoritos?e=" . rawurlencode($m['slug']) . "\"" . ($filtro && $filtro['slug'] === $m['slug'] ? ' class="on"' : '') . ">" . h($m['name']) . " <small>" . (int)$m['n'] . "</small></a>";
    echo "</nav>";
}
$join = $filtro ? " JOIN fav_story_tags x ON x.user_id = f.user_id AND x.story_id = f.story_id JOIN fav_tags ft ON ft.tag_id = x.tag_id AND ft.slug = ?" : '';
$args = $filtro ? [$filtro['slug'], $uid] : [$uid];

$total = 0;
try {
    $c = $pdo->prepare("SELECT COUNT(*) FROM favorites f JOIN stories s ON s.story_id = f.story_id$join WHERE f.user_id = ? AND s.status NOT IN ('rejected','discard')");
    $c->execute($args);
    $total = (int)$c->fetchColumn();
} catch (Throwable $e2) { /* tabla aun sin crear */ }
$page = page_num(); $per = (int)cfg('per_page', 20);
if ($total > 0) {
    $q = $pdo->prepare(story_query_base('FROM favorites f JOIN stories s ON s.story_id = f.story_id' . $join) . " WHERE f.user_id = ? AND s.status NOT IN ('rejected','discard') ORDER BY f.created DESC LIMIT $per OFFSET " . page_offset($page));
    $q->execute($args);
    $rows = $q->fetchAll();
    $etq = etq_de($pdo, $uid, array_column($rows, 'story_id'));
    foreach ($rows as $s) {
        story_post($pdo, $s, 'compact');
        echo etq_editor($pdo, (int)$s['story_id'], $etq[(int)$s['story_id']] ?? []);
    }
    paginate('/favoritos' . ($filtro ? '?e=' . rawurlencode($filtro['slug']) : ''), $page, $total, $per);
    if (etq_on($pdo)) echo '<script src="/app/etiquetas.js?v=' . DDD_CSS_VER . '" defer></script>';
} else {
    echo "<p class=\"notice ayuda\" data-k=\"favoritos\">" . t('Aquí verás lo que guardes con «guardar», junto a los votos, dentro de cualquier envío o artículo. Solo lo ves tú.') . "</p>";
    echo "<p class=\"end\">" . t('Todavía no has guardado nada.') . "</p>";
}
page_footer();
