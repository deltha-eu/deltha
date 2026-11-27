<?php
/** /mi-columna — «Barra lateral y menús» como página propia (migra-179, 06/11/2026): cajas de la columna derecha (users.side_order),
 *  menús personalizables (user_menu, migra-216) y menú de la izquierda (users.rail_order, migra-213). El editor vive en
 *  lib/editor-lateral.php desde el 27/11/2026, porque la pestaña «Aspecto» del perfil lo enseña dentro de un desplegable; esta
 *  página se queda para los enlaces de siempre y para quien prefiera la dirección suelta. */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/editor-lateral.php';
$u = user();
if (!$u) redirect('/login');

editor_lateral_post('/mi-columna');

page_header(t('Barra lateral y menús'));
echo "<div class=\"profile\">" . avatar((float)$u['aura'], $u['login'], $u['avatar']) . "<div><h1>" . h($u['login']) . "</h1>";
if ($u['bio']) echo "<p class=\"bio\">" . h($u['bio']) . "</p>";
echo "<p class=\"meta\">" . t('aura') . " " . number_format((float)$u['aura'], 1, ',', '') . " · <a href=\"/u/" . rawurlencode($u['login']) . "\">" . t('ver perfil público') . "</a> · <a href=\"/salir\">" . t('salir') . "</a></p></div></div>";
profile_tabs('micolumna');

editor_lateral_html('/mi-columna');
echo "<script src=\"/app/columna.js?v=" . DDD_CSS_VER . "\" defer></script>";
page_footer();
