<?php
/** /proponer-fuente — proponer un medio o un substack/newsletter con RSS para el catálogo. Solo cuentas con aura >= source_propose_aura
 *  (moderadores y admin, siempre). No se publica: se prueba el RSS y queda pendiente en /moderacion#fuentes, donde un moderador
 *  lo aprueba o lo rechaza; quien lo propuso recibe un mensaje privado. Abajo, las propuestas propias y su estado.
 *  El cuerpo lo comparte con la pestaña «Mis fuentes» del perfil: lib/proponer-fuente.php (28/11/2026). */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/propuestas.php';
require_once __DIR__ . '/../lib/fuentes.php';   // fuente_kind_visible(), youtube_feed_de()
require_once __DIR__ . '/../lib/proponer-fuente.php';

$u = user();
if (!$u) redirect('/login');

proponer_fuente_pre($pdo, $u, '/mis-fuentes?k=propuestas');   // si viene un POST, guarda y acaba en «Mis propuestas», con el aviso (28/11/2026)

page_header(t('Proponer un medio'));
proponer_fuente_cuerpo($pdo, $u);
page_footer();