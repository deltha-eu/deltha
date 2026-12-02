<?php
/** /agregadores — los agregadores de enlaces (Menéame, Mediatize, Burbuja, Areópago…) con el esquema de /foros y /comunidades
 *  (02/12/2026): dos pestañas, «Mis agregadores» (los que sigo) y «Todos los agregadores» (los del catálogo, cada uno con su
 *  «Seguir»), y cada fila abre la fuente (/fuente/slug) con su portada, lo más votado y lo último. Se abre la última pestaña
 *  usada (cookie ddd_av). Solo existe para quien llega a config.fuentes_nivel_aura (mods y admin siempre) y con los agregadores
 *  encendidos (config.sources_agregadores): sin eso, 404, igual que no salen en el catálogo ni en la columna. */
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/fuentes.php';

if (!fuentes_on() || !fuente_kind_visible('agregador')) {
    http_response_code(404);
    page_header(t('Agregadores'));
    echo "<p class=\"end\">" . t('Los agregadores no están disponibles. <a href="/fuentes">Todas las fuentes</a>.') . "</p>";
    page_footer();
    exit;
}
$u = user();
$v = agregadores_vista($pdo, $u);
$mios = $u ? mis_medios($pdo, $u, 'agregador') : [];
$todos = fuentes_visibles($pdo, 'agregador');
$rows = $v === 'mios' && $u ? $mios : $todos;
$segs = fuentes_seguidores($pdo);   // quiénes siguen cada uno (caché de 60 s)
$ult = fuentes_ultima_noticia($pdo);   // última noticia de cada fuente (caché de 60 s)
$cnt = [];
try { foreach ($pdo->query("SELECT source_id, COUNT(*) AS n FROM source_items GROUP BY source_id") as $r) $cnt[(int)$r['source_id']] = (int)$r['n']; } catch (Throwable $e) {}

page_header(t('Agregadores'), 'agregadores');
echo "<nav class=\"sub tipos\">" . ($u ? "<a href=\"/agregadores?v=mios\"" . ($v === 'mios' ? ' class="on"' : '') . ">" . t('Mis agregadores') . (count($mios) ? " <small>" . count($mios) . "</small>" : '') . "</a>" : '')
   . "<a href=\"/agregadores?v=todos\"" . ($v === 'todos' ? ' class="on"' : '') . ">" . t('Todos los agregadores') . " <small>" . count($todos) . "</small></a></nav>";
echo "<h3 style=\"padding:20px 16px 0\">" . ($v === 'mios' && $u ? t('Mis agregadores') : t('Todos los agregadores')) . "</h3>";
if (!$rows) echo "<p class=\"end\">" . ($v === 'mios' && $u ? t('Todavía no sigues ningún agregador: pulsa «Seguir» en los que te interesen de <a href="/agregadores?v=todos">Todos los agregadores</a>.') : t('Todavía no hay agregadores.')) . "</p>";
foreach ($rows as $m) {
    $id = (int)$m['source_id'];
    $descr = trim((string)($m['descr'] ?? '')) !== '' ? (string)$m['descr'] : source_of((string)($m['home'] ?? ''));
    $cuerpo = "<span class=\"av sys\">" . icon('agg') . "</span><div class=\"fzt\"><b>" . h($m['name']) . "</b>"
            . "<span class=\"meta\"> · " . t('%d noticias', $cnt[$id] ?? 0) . (!empty($segs[$id]) ? " · " . t('%d siguen', $segs[$id]) : '')
            . (!empty($ult[$id]) ? " · " . h(hace((string)$ult[$id])) : '') . "</span>"
            . ($descr !== '' ? "<div class=\"prev\">" . h($descr) . "</div>" : '') . "</div>";
    if ($fav = fuente_fav_form($m)) echo "<div class=\"fz comm\"><a class=\"fzl\" href=\"" . h(fuente_url($m)) . "\">$cuerpo</a>$fav</div>";
    else echo "<a class=\"fz comm\" href=\"" . h(fuente_url($m)) . "\">$cuerpo</a>";
}
page_footer();
