<?php
/** /ocultos — los envíos que el usuario ha ocultado del radar y las portadas (migra-230, lib/ocultos.php), del más reciente al más
 *  antiguo, con «mostrar de nuevo» en cada uno. Privado: solo el dueño. Se llega desde Perfil → Lectura y desde el aviso de «deshacer». */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/ocultos.php';
$u = user();
if (!$u) redirect('/login');
$uid = (int)$u['user_id'];

page_header(t('Envíos ocultos'), 'perfil');
echo "<div class=\"profile\">" . avatar((float)$u['aura'], $u['login'], $u['avatar']) . "<div><h1>" . h($u['login']) . "</h1>";
echo "<p class=\"meta\">" . t('aura') . " " . number_format((float)$u['aura'], 1, ',', '') . " · <a href=\"/u/" . rawurlencode($u['login']) . "\">" . t('ver perfil público') . "</a> · <a href=\"/salir\">" . t('salir') . "</a></p></div></div>";
profile_tabs('lectura');
echo "<h3 class=\"sec\">" . t('Envíos ocultos') . "</h3><p class=\"meta\">" . t('Los has ocultado con el botón «ocultar» de las tarjetas: no te salen en el radar ni en las portadas. Los demás los siguen viendo.') . " <a href=\"/perfil?tab=lectura#ocultos\">" . t('volver a Lectura') . "</a></p>";

$total = ocu_cuantos($pdo, $uid);
$page = page_num(); $per = (int)cfg('per_page', 20);
if ($total > 0) {
    ocu_modo('mostrar');
    $q = $pdo->prepare(story_query_base('FROM user_hidden_stories uh JOIN stories s ON s.story_id = uh.story_id') . " WHERE uh.user_id = ? AND s.status NOT IN ('rejected','discard') ORDER BY uh.created DESC LIMIT $per OFFSET " . page_offset($page));
    $q->execute([$uid]);
    foreach ($q->fetchAll() as $s) story_post($pdo, $s, 'compact');
    paginate('/ocultos', $page, $total, $per);
} else echo "<p class=\"end\">" . t('No tienes envíos ocultos.') . "</p>";
page_footer();
