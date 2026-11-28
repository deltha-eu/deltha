<?php
/** /comunidades — todas las comunidades y, para quien puede, el formulario de crear una.
 *  Puede crear: aura > comm_min_aura (config), hasta comm_max_per_user por usuario. El admin, siempre. */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/imagen.php';   // logo y fondo al crear (09/10/2026; antes solo al editar)
$u = user();
$quota = community_quota($pdo, $u);
$err = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $u) {
    $slug = ''; $err = comunidad_crear($pdo, $u, $quota, $slug);   // la validación y el alta, en un solo sitio (28/11/2026)
    if ($err === '') redirect('/comunidad/' . rawurlencode((string)$slug) . '?nueva=1');
}

// dos vistas (12/10/2026, migra-142): «Mis comunidades» (las que sigo) y «Todas»; se abre la ultima usada (cookie ddd_cv)
$v = comunidades_vista($pdo);
header('Cache-Control: private, no-cache');
$mias = comunidades_seguidas($pdo, $u); $idsMias = array_map(fn($c) => (int)$c['community_id'], $mias);
$rows = $pdo->query("SELECT c.*, u.login AS owner, (SELECT COUNT(*) FROM story_communities sc JOIN stories s ON s.story_id = sc.story_id WHERE sc.community_id = c.community_id AND s.status IN " . DDD_COMM_PUBLIC . ") n,
                            (SELECT MAX(sc.created) FROM story_communities sc WHERE sc.community_id = c.community_id) last,
                            (SELECT COUNT(*) FROM user_communities uc WHERE uc.community_id = c.community_id) nseg
                       FROM communities c JOIN users u ON u.user_id = c.owner_id WHERE c.status = 'ok' ORDER BY last DESC, c.created DESC")->fetchAll();
$todas = $rows;
if ($v === 'mias') $rows = array_values(array_filter($rows, fn($c) => in_array((int)$c['community_id'], $idsMias, true)));

page_header(t('Comunidades'), 'comunidades');
echo "<nav class=\"sub tipos\">" . ($u ? "<a href=\"/comunidades?v=mias\"" . ($v === 'mias' ? ' class="on"' : '') . ">" . t('Mis comunidades') . (count($mias) ? " <small>" . count($mias) . "</small>" : '') . "</a>" : '')
   . "<a href=\"/comunidades?v=todas\"" . ($v === 'todas' ? ' class="on"' : '') . ">" . t('Todas') . " <small>" . count($todas) . "</small></a></nav>";
echo "<p class=\"notice ayuda\" data-k=\"comunidades\">" . t('Los <b>temas</b> los pone %s; las <b>comunidades</b> las crea la gente. Un envío tiene siempre un tema y, si quiere, una comunidad; además, quien creó una comunidad puede añadir a ella cualquier envío ya publicado desde su hilo (hasta %d comunidades por envío). Puede crear comunidades quien tenga aura mayor que %s (los moderadores, sin requisito de aura), hasta %d cada uno. Puedes elegir una como página de entrada en <a href="/perfil">tu perfil</a>.', h(cfg('site_name')), (int)cfg('comm_max_per_story', 3), h(num_es(cfg('comm_min_aura', 10))), (int)cfg('comm_max_per_user', 3))
   . ((float)cfg('comm_more_min_aura', 20) > 0 && (int)cfg('comm_max_per_user_more', 6) > (int)cfg('comm_max_per_user', 3) ? ' ' . t('Con aura mayor que %s, hasta %d.', h(num_es(cfg('comm_more_min_aura', 20))), (int)cfg('comm_max_per_user_more', 6)) : '')
   . ((float)cfg('comm_add_min_aura', 20) > 0 ? ' ' . t('Con aura mayor que %s se pueden añadir envíos a cualquier comunidad.', h(num_es(cfg('comm_add_min_aura', 20)))) : '') . "</p>";
if ($u && $quota > 0) {
    echo comunidad_crear_form($u, $quota, (string)$err);   // el mismo formulario que la pestaña «Mis comunidades» del perfil (28/11/2026); el error lo pinta y abre el cajón
} elseif ($u) {
    if ($err) echo "<p class=\"error\">" . h($err) . "</p>";   // sin cupo ya no hay formulario, pero el motivo sí se dice
    echo "<p class=\"end\">" . ((float)$u['aura'] <= (float)cfg('comm_min_aura', 10) ? t('Para crear comunidades hace falta aura mayor que %s (tienes %s).', h(num_es(cfg('comm_min_aura', 10))), number_format((float)$u['aura'], 1, ',', '')) : t('Ya has creado tus %d comunidades.', community_max($u))) . "</p>";
}
echo "<h3 style=\"padding:20px 16px 0\">" . ($v === 'mias' ? t('Mis comunidades') : t('Todas las comunidades')) . "</h3>";
if (!$rows) echo "<p class=\"end\">" . ($v === 'mias' ? t('Todavía no sigues ninguna comunidad: pulsa «Seguir» en las que te interesen de <a href="/comunidades?v=todas">Todas</a>.') : t('Todavía no hay comunidades.')) . "</p>";
foreach ($rows as $c) {
    // la fila deja de ser un solo enlace cuando hay boton «Seguir» (un form no cabe dentro de un <a>), como en el catalogo de fuentes
    $cuerpo = (!empty($c['logo']) ? "<img class=\"dot logo\" src=\"/media/comunidades/" . h($c['logo']) . "\" alt=\"\">" : "<span class=\"dot\" style=\"background:" . h($c['color']) . "\"></span>") . "<div class=\"fzt\"><b>" . h($c['name']) . "</b>"
           . "<span class=\"meta\"> · " . t('%d envíos', $c['n']) . ((int)$c['nseg'] ? " · " . t('%d siguen', (int)$c['nseg']) : '') . " · " . t('de') . " " . h($c['owner']) . ($c['last'] ? " · " . h(hace($c['last'])) : '') . "</span>"
           . ($c['descr'] ? "<div class=\"prev\">" . h($c['descr']) . "</div>" : '') . "</div>";
    if ($fav = comunidad_seguir_form($c)) echo "<div class=\"fz comm\"><a class=\"fzl\" href=\"/comunidad/" . rawurlencode($c['slug']) . "\">$cuerpo</a>$fav</div>";
    else echo "<a class=\"fz comm\" href=\"/comunidad/" . rawurlencode($c['slug']) . "\">$cuerpo</a>";
}
page_footer();
