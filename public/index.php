<?php
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';

require_once __DIR__ . '/../lib/template.php';
tpl_cambia();   // /?tpl=medio enciende el template y /?tpl= lo apaga (cookie del navegador); vuelve sin el parámetro

// Aterrizaje: si el usuario eligio un tema o comunidad como entrada, se le lleva alli cuando llega
// desde fuera (sin referer del propio sitio). Navegando por dentro, las portadas son las portadas.
if (user() && (user()['landing'] ?? '') !== '' && empty($_GET) && !preg_match('~^https?://' . preg_quote($_SERVER['HTTP_HOST'] ?? '', '~') . '/~i', (string)($_SERVER['HTTP_REFERER'] ?? ''))) {
    $to = landing_url($pdo, user());
    if ($to !== '/') redirect($to);
}
// Portadas: Medios, Substacks y Canales (YouTube): /?portada=medios | substacks | canales. Sin ?portada= se abre la ultima que se eligio (cookie ddd_portada), o la de config.portada_default (Medios de serie).
// /?portada=todo (03/12/2026): las tres mezcladas por orden de publicación; es la pestaña «Portada» del móvil.
$mez = portada_mezcla();
$p = portada_actual();
$ps = $mez ? array_keys(portadas()) : [$p];
$in = implode(',', array_map([$pdo, 'quote'], $ps));
$page = page_num();
$ml = stories_mylang_sql();   // filtro de idiomas: fuera los envios en otro idioma (migra-092/164)
require_once __DIR__ . '/../lib/ignorados.php';
$ml .= ign_sql();              // dominios ignorados por el usuario (migra-225): fuera sus envíos, también los destacados
require_once __DIR__ . '/../lib/ocultos.php';
$ml .= ocu_sql();              // envíos que el usuario ha ocultado (migra-230): fuera, también los destacados
ocu_modo('ocultar');           // y el botón «ocultar» en cada tarjeta
// destacadas (migra-111): las primeras en la pagina 1, con halo; mientras lo esten no salen tambien en su sitio por fecha (al quitarlas vuelven a el)
$pins = [];
foreach ($ps as $k) foreach (pins_stories($pdo, $k) as $x) $pins[(int)$x['story_id']] = $x;
$pins = array_values(array_filter($pins, fn($x) => !ign_match($x['source'] ?? '')));
$ocu = ocu_de($pdo, array_map(fn($x) => (int)$x['story_id'], $pins));
if ($ocu) $pins = array_values(array_filter($pins, fn($x) => !in_array((int)$x['story_id'], $ocu, true)));
$np = $pins ? " AND s.story_id NOT IN (" . implode(',', array_map(fn($x) => (int)$x['story_id'], $pins)) . ")" : '';
$cnt = $pdo->prepare("SELECT COUNT(*) FROM stories s WHERE s.status='destacadas' AND s.portada IN ($in)$ml$np");
$cnt->execute();
$total = (int)$cnt->fetchColumn();
$st = $pdo->prepare(story_query_base() . " WHERE s.status='destacadas' AND s.portada IN ($in)$ml$np ORDER BY s.published_date DESC LIMIT ? OFFSET ?");
$st->bindValue(1, (int)cfg('per_page', 20), PDO::PARAM_INT);
$st->bindValue(2, page_offset($page), PDO::PARAM_INT);
$st->execute();

// autodescubrimiento del RSS de cada portada (/rss?portada=…), la actual primero: los lectores de feeds lo cogen de aqui
$rss = '';
foreach (array_unique(array_merge([$p], array_keys(portadas()))) as $k) $rss .= "<link rel=\"alternate\" type=\"application/rss+xml\" title=\"" . h(cfg('site_name', 'Deltha') . ' · ' . t(DDD_PORTADAS[$k])) . "\" href=\"/rss?portada=$k\">";
// Templates (31/12/2026): quien ha encendido uno (cookie ddd_tpl) ve la portada montada de otra manera —«Medio», «Revista»—, con su
// propia página (lib/template.php: tpl_<clave>_portada); los demás, la de siempre.
if (tpl() !== '' && function_exists($tplFn = 'tpl_' . tpl() . '_portada')) {
    $tplFn($pdo, $pins, $st->fetchAll(), ['in' => $in, 'ml' => $ml, 'p' => $p, 'mez' => $mez, 'page' => $page, 'total' => $total, 'head' => $rss]);
    exit;
}
page_header($mez ? t('Portada') : t(DDD_PORTADAS[$p]), $mez ? 'portada' : $p, $rss);
echo portadas_sub($mez ? '' : $p);
if (isset($_GET['baja'])) echo "<p class=\"notice\">" . t('Tu cuenta se ha borrado. Gracias por haber estado aquí.') . "</p>";   // viene de /baja
if (isset($_GET['bienvenida']) && user()) {
    echo "<p class=\"notice\">" . t('Bienvenido, <b>') . "" . h(user()['login']) . "</b>: " . t('tu cuenta está creada y ya has entrado. Publicas en modo Ghost (alias durante %d min) y puedes votar. En <a href="/perfil">tu perfil</a> puedes poner foto, una frase y elegir tema claro u oscuro.', (int)cfg('ghost_minutes', 30)) . "</p>";
}
$n = 0;
pin_halo_primera($page === 1 && !$pins);   // sin destacadas: la primera tarjeta lleva el halo igualmente
if ($page === 1) foreach ($pins as $s) { story_post($pdo, $s, "full"); $n++; }   // destacadas, las primeras
foreach ($st as $s) { story_post($pdo, $s, "full"); $n++; }
pin_halo_primera(false);
if ($n === 0) echo "<p class=\"end\">" . ($mez ? t('Nada en portada todavía.') : ($p === 'canales' ? t('Nada en Canales todavía. Aquí se publica el vídeo del radar con mayor δ cuando llega al mínimo.') : ($p === 'substacks'
    ? t('Nada en Substacks todavía. Cada dos ciclos se publica aquí el Substack del radar con mayor δ, si llega al mínimo.')
    : t('Nada en Medios todavía. Cada dos ciclos se publica aquí la noticia del radar con mayor δ, si llega al mínimo.')))) . "</p>";
paginate('/?portada=' . ($mez ? DDD_PORTADA_MEZCLA : $p), $page, $total);
page_footer();
