<?php
/** /mis-fuentes?k=medio|newsletter|youtube|agregador — «Mis fuentes» (08/10/2026): una sola pagina para las fuentes externas que sigue
 *  el usuario, con el selector de tipo arriba (Mis medios · Mis substacks · Mis canales · Mis agregadores; se abre el ultimo que uso,
 *  cookie ddd_fk) y, debajo, lo ultimo que han publicado (antes /ultimo). Entre medias, los nombres de las que sigue y un desplegable
 *  «Seguir y dejar de seguir» con la lista completa (por orden alfabetico de nombre), el catalogo de las que aun no sigue y «añadir
 *  pegando la direccion» (migra-108).
 *  Sin favoritos en ese tipo (o sin cuenta): las destacadas en admin o, si no hay, las que han publicado mas recientemente, con la
 *  invitacion a elegir. Las noticias son lo publicado en los ultimos config.ultimo_days dias, paginado (si no hay nada, las diez ultimas).
 *  /ultimo?k= redirige aqui. El catalogo entero esta en /fuentes («Todas las fuentes»).
 *  El cuerpo se comparte con la pestaña «Mis fuentes» del perfil: lib/mis-fuentes.php (28/11/2026). */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/fuentes.php';
require __DIR__ . '/../lib/propuestas.php';
require_once __DIR__ . '/../lib/mis-fuentes.php';

$u = user();
header('Cache-Control: private, no-cache');   // depende de cookies (sesion, ddd_srclang, ddd_fk)
$k = mis_fuentes_k($pdo);                     // el tipo del catálogo o «comunidad», antes de pintar (guarda la cookie)

// crear una comunidad desde aquí: alta y vuelta a esta misma página, sin salir (28/11/2026)
$errCom = ''; $ok = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $u && post('act') === 'comunidad_crear') {
    $slug = '';
    $errCom = comunidad_crear($pdo, $u, community_quota($pdo, $u), $slug);
    if ($errCom === '') redirect('/mis-fuentes?k=comunidad&ok=creada&c=' . rawurlencode((string)$slug));
}
if (($_GET['ok'] ?? '') === 'creada') {
    $c = community_by_slug($pdo, (string)($_GET['c'] ?? ''));
    $ok = $c ? t('Comunidad «%s» creada: ya la sigues.', (string)$c['name']) : t('Comunidad creada: ya la sigues.');
}

page_header(mis_fuentes_label(), 'misfuentes');   // con sesión «Mi selección»; sin cuenta, «Mis fuentes» (como la franja y el rail)
if ($ok !== '') echo "<p class=\"notice\">" . h($ok) . "</p>";
mis_fuentes_cuerpo($pdo, $u, $k, '/mis-fuentes', '', $errCom);
page_footer();