<?php
/** Templates (laboratorio, 31/12/2026, pedido por Ángel): una skin cambia la piel de la misma página; un template cambia la página.
 *  La portada deja de ser una lista de tarjetas iguales y se monta como la de un medio de comunicación: una pieza que abre, dos
 *  secundarias con foto y dos de texto, «lo último» en una columna de texto, una tira con lo más votado, bloques por tema, lo que sube en el radar y el resto.
 *
 *  Nació solo para admins (PR #257) y el mismo día Ángel lo abrió a todo el mundo: cualquiera, con cuenta o sin ella, lo enciende con
 *  /?tpl=medio y lo apaga con /?tpl= (enlaces en /plantilla, en el desplegable «Skin» de la columna y en la franja de arriba del propio
 *  template). No es la portada de nadie mientras no lo pida. La elección va en la cookie ddd_tpl del navegador (un año), como el modo
 *  «sin distracciones»: solo existe porque la persona la ha pedido, y está en el inventario de /cookies (migra-245).
 *
 *  El template trae su propia página entera (cabecera, pie y CSS en /css/tpl-medio.css): no carga ddd.css ni depende de la skin, de
 *  modo que las skins no se enteran. Solo cambia la portada; el hilo, el radar y lo demás siguen con la skin de cada cual.
 *  En esta versión no se vota desde aquí: cada pieza enseña sus votos y comentarios y lleva al hilo, que es donde se vota. */

const DDD_TEMPLATES = ['medio' => 'Medio'];
const DDD_TPL_VER = 2;   // subir al cambiar tpl-medio.css

const DDD_TPL_COOKIE = 'ddd_tpl';

/** El template en vigor para quien mira ('' = ninguno): el de la cookie ddd_tpl de su navegador. */
function tpl(): string {
    static $t = null;
    if ($t !== null) return $t;
    $c = (string)($_COOKIE[DDD_TPL_COOKIE] ?? '');
    return $t = isset(DDD_TEMPLATES[$c]) ? $c : '';
}
/** /?tpl=clave enciende el template y /?tpl= (vacío u otra cosa) lo apaga: guarda o borra la cookie y vuelve a la misma dirección
 *  sin el parámetro, para que no queden enlaces con ?tpl= dando vueltas (ni en buscadores). Se llama antes de pintar nada. */
function tpl_cambia(): void {
    if (!isset($_GET['tpl']) || headers_sent()) return;
    $q = (string)$_GET['tpl'];
    pref_cookie(DDD_TPL_COOKIE, isset(DDD_TEMPLATES[$q]) ? $q : '');
    $g = $_GET; unset($g['tpl']);
    header('Cache-Control: no-store');
    redirect('/' . ($g ? '?' . http_build_query($g) : ''));
}

/** Enlaces para encender y apagar el template; van al final de /plantilla. */
function tpl_enlaces(): string {
    $o = "<h3 class=\"sec\">" . t('Laboratorio') . " · templates</h3><p>" . t('Un template cambia la portada entera, no solo la piel. Está en pruebas.') . "<br>";
    foreach (DDD_TEMPLATES as $k => $n) $o .= (tpl() === $k ? "<b>" . h($n) . "</b>" : "<a href=\"/?tpl=$k\">" . h($n) . "</a>") . " · ";
    return $o . (tpl() === '' ? "<b>" . t('Ninguno') . "</b>" : "<a href=\"/?tpl=\">" . t('Ninguno') . "</a>") . "</p>";
}

/* ---- piezas ---------------------------------------------------------------------------------------------------------------- */

/** Quién firma el envío, con el velo del modo Ghost igual que en las tarjetas (story_post). */
function tpl_autor(array $s): string {
    $rev = (int)$s['revealed'] === 1 || $s['content_type'] === 'article' || ghost_over($s['sent_date']);
    return display_name(['login' => $s['login'], 'alias' => $s['author_alias'], 'user_id' => $s['user_id']], $rev);
}
function tpl_cuando(array $s): string {
    return $s['status'] === 'destacadas' && $s['published_date'] ? hace($s['published_date']) : hace($s['sent_date']);
}
/** Antetítulo: el tema, enlazado a su página. */
function tpl_kicker(array $s): string {
    return "<a class=\"kicker\" href=\"/tema/" . (int)$s['topic_id'] . "\">" . h($s['topic']) . "</a>";
}
/** Firma: medio (o «original»), quién lo envía y cuándo; detrás, votos y comentarios en pequeño, que llevan al hilo. */
function tpl_firma(array $s, bool $cifras = true): string {
    $src = $s['content_type'] === 'article' ? t('original') : ($s['source'] ? source_link($s) : '');
    $o = "<p class=\"firma\">" . ($src !== '' ? "<span class=\"src\">$src</span> · " : '') . "<b>" . h(tpl_autor($s)) . "</b> · " . h(tpl_cuando($s));
    if ($cifras) {
        $n = (int)$s['votes_pos'] - (int)$s['votes_neg'];
        $o .= "<a class=\"cifras\" href=\"/hilo/{$s['story_id']}\" title=\"" . h(t('votos') . ' · ' . t('comentarios')) . "\"><span>▲ " . ($n > 0 ? '+' : '') . $n . "</span><span>✎ " . (int)$s['comments'] . "</span></a>";
    }
    return $o . "</p>";
}
function tpl_foto(array $s, string $cls = ''): string {
    if (!$s['image']) return '';
    return "<a class=\"foto $cls\" href=\"/hilo/{$s['story_id']}\" tabindex=\"-1\" aria-hidden=\"true\"><img src=\"/media/" . h($s['image']) . "\" alt=\"\" loading=\"lazy\"></a>";
}
function tpl_titular(array $s, string $tag = 'h3'): string {
    return "<$tag class=\"tit\"><a href=\"/hilo/{$s['story_id']}\">" . titulo_html($s['title']) . "</a></$tag>";
}
function tpl_entradilla(array $s, int $max = 200): string {
    return $s['content'] ? "<p class=\"dek\">" . h(mb_strimwidth(md_plano((string)$s['content']), 0, $max, '…')) . "</p>" : '';
}
/** Una pieza. $forma: abre (la principal) | sec (secundaria, con foto) | txt (solo texto) | card (tarjeta de tira) | fila (foto pequeña a un lado). */
function tpl_pieza(array $s, string $forma): string {
    $o = "<article class=\"pz $forma" . ($s['image'] ? '' : ' sinfoto') . "\">";
    switch ($forma) {
        case 'abre':
            $o .= tpl_foto($s) . "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s, 'h2') . tpl_entradilla($s, 220) . tpl_firma($s) . "</div>"; break;
        case 'sec':
            $o .= "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s) . tpl_firma($s) . "</div>" . tpl_foto($s); break;
        case 'card':
            $o .= tpl_foto($s) . "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s) . tpl_firma($s, false) . "</div><a class=\"ir\" href=\"/hilo/{$s['story_id']}\" aria-hidden=\"true\" tabindex=\"-1\">→</a>"; break;
        case 'fila':
            $o .= tpl_foto($s) . "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s) . tpl_entradilla($s, 160) . tpl_firma($s) . "</div>"; break;
        default:
            $o .= "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s) . tpl_firma($s) . "</div>";
    }
    return $o . "</article>";
}

/* ---- la página ------------------------------------------------------------------------------------------------------------- */

function tpl_cabecera(string $titulo, string $on, string $head = ''): void {
    $robots = robots_meta();   // antes del primer echo: también manda la cabecera X-Robots-Tag
    ana_hit();                 // la visita cuenta en la analítica propia, como en cualquier página
    $u = user(); $theme = theme();
    echo "<!doctype html><html lang=\"" . lang() . "\"" . ($theme ? " data-theme=\"$theme\"" : "") . " data-tpl=\"" . tpl() . "\"><head><meta charset=\"utf-8\">";
    echo "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\"><meta name=\"color-scheme\" content=\"" . ($theme ?: 'light dark') . "\">";
    echo "<link rel=\"icon\" href=\"" . icon_src(64) . "\"><link rel=\"apple-touch-icon\" href=\"" . icon_src(180) . "\"><link rel=\"manifest\" href=\"/app/manifest.php\">";
    echo "<title>" . h($titulo) . " · " . h(cfg('site_name')) . "</title>" . $robots;
    if (!str_contains($head, 'og:image')) $head = og_tags($titulo) . $head;
    echo "<link rel=\"stylesheet\" href=\"/css/tpl-" . tpl() . ".css?v=" . DDD_CSS_VER . "." . DDD_TPL_VER . "\">" . $head . "</head><body>";
    echo "<p class=\"lab\">" . t('Laboratorio') . " · template «" . h(DDD_TEMPLATES[tpl()]) . "» <a href=\"/?tpl=\">" . t('Volver a la skin') . "</a></p>";
    echo "<header class=\"cab\"><div class=\"caja\"><div class=\"marca\"><a class=\"logo\" href=\"/\" aria-label=\"" . h(cfg('site_name')) . "\"><img src=\"" . logo_src('light') . "\" alt=\"\" class=\"l\"><img src=\"" . logo_src('dark') . "\" alt=\"\" class=\"d\"></a><span class=\"herr\">";
    if (buscar_on()) echo "<a href=\"/buscar\">" . t('Buscar') . "</a>";
    echo "<a class=\"env\" href=\"/enviar\">" . t('Enviar') . "</a>";
    if ($u) {   // avisos y mensajes sin leer: aquí no hay campanita ni muelle, así que van como enlaces con su cuenta
        require_once __DIR__ . '/avisos.php';
        if (avisos_on() && ($n = avisos_unread()) > 0) echo "<a class=\"num\" href=\"/avisos\">" . t('Avisos') . " <b>" . ($n > 99 ? '99+' : $n) . "</b></a>";
        if (($n = unread_msgs()) > 0) echo "<a class=\"num\" href=\"/mensajes\">" . t('Mensajes') . " <b>" . ($n > 99 ? '99+' : $n) . "</b></a>";
    }
    echo $u ? "<a href=\"/perfil\">" . h($u['login']) . "</a>" : "<a href=\"/login\">" . t('entrar') . "</a>";
    echo "</span></div><nav class=\"secc\">";
    // secciones: las portadas, lo que está encendido del menú de arriba y los temas
    $mt = menu_tabs();
    foreach (portadas() as $k => $lbl) echo "<a href=\"/?portada=$k\"" . ($on === $k ? ' class="on"' : '') . ">" . h(t($lbl)) . "</a>";
    foreach (['agregadores', 'radar', 'foros', 'chat', 'temas', 'comunidades'] as $k) if (isset($mt[$k]) && $mt[$k][0] !== null) echo "<a href=\"" . h($mt[$k][0]) . "\">" . h($mt[$k][1]) . "</a>";
    echo "</nav></div></header><main class=\"caja\">" . aviso_comunidad();   // el aviso a la comunidad, si lo hay, también aquí
}
function tpl_pie(): void {
    echo "</main><footer class=\"pie\"><div class=\"caja\"><p>" . footer_links() . "</p></div></footer></body></html>";
}
function tpl_bloque(string $rotulo, string $href = ''): string {
    return "<h2 class=\"rot\">" . ($href !== '' ? "<a href=\"" . h($href) . "\">" . h($rotulo) . "</a>" : h($rotulo)) . "</h2>";
}

/** Portada con aspecto de medio. $pins: destacadas (van las primeras, como en la portada de siempre); $rows: los envíos de la página,
 *  ya filtrados y por fecha de publicación; $in y $ml: las portadas y los filtros del usuario (idiomas, dominios ignorados, ocultos),
 *  tal como los usa public/index.php, para las consultas de los bloques. */
function tpl_medio_portada(PDO $pdo, array $pins, array $rows, array $ctx): void {
    ['in' => $in, 'ml' => $ml, 'p' => $p, 'mez' => $mez, 'page' => $page, 'total' => $total, 'head' => $head] = $ctx;
    $base = '/?portada=' . ($mez ? DDD_PORTADA_MEZCLA : $p);
    tpl_cabecera($mez ? t('Portada') : t(DDD_PORTADAS[$p]), $mez ? '' : $p, $head);
    $todo = $page === 1 ? array_merge($pins, $rows) : $rows;
    if (!$todo) { echo "<p class=\"vacio\">" . t('Nada en portada todavía.') . "</p>"; tpl_pie(); return; }

    $usados = [];
    $saca = function (int $n, bool $conFoto = false) use (&$todo, &$usados): array {   // los siguientes $n sin usar (con foto, si se pide y los hay)
        $o = [];
        foreach ([$conFoto, false] as $exige) {
            foreach ($todo as $s) {
                if (count($o) >= $n) break 2;
                $id = (int)$s['story_id'];
                if (isset($usados[$id]) || ($exige && !$s['image'])) continue;
                $usados[$id] = true; $o[] = $s;
            }
            if (!$exige) break;
        }
        return $o;
    };

    if ($page === 1) {
        // 1 · arranque: la que abre (la destacada si la hay; si no, la última publicada), dos secundarias y «lo último»
        $abre = $saca(1, true); $sec = $saca(2, true); $bajo = $saca(2); $ult = $saca(5);
        echo "<section class=\"arranque\"><div class=\"a1\">" . tpl_pieza($abre[0], 'abre');
        if ($bajo) { echo "<div class=\"bajo\">"; foreach ($bajo as $s) echo tpl_pieza($s, 'txt'); echo "</div>"; }   // dos piezas de texto bajo la que abre: equilibran la columna con «lo último»
        echo "</div><div class=\"a2\">";
        foreach ($sec as $s) echo tpl_pieza($s, 'sec');
        echo "</div><aside class=\"a3\">" . tpl_bloque(t('Lo último'));
        foreach ($ult as $s) echo tpl_pieza($s, 'txt');
        echo "<a class=\"mas\" href=\"#resto\">" . t('Más noticias') . "</a></aside></section>";

        $no = function () use (&$usados): string { return $usados ? " AND s.story_id NOT IN (" . implode(',', array_keys($usados)) . ")" : ''; };   // lo ya colocado no se repite en otro bloque
        $q = function (string $where, string $order, int $n) use ($pdo, &$usados): array {
            $r = $pdo->query(story_query_base() . " WHERE $where ORDER BY $order LIMIT $n")->fetchAll();
            foreach ($r as $s) $usados[(int)$s['story_id']] = true;
            return $r;
        };

        // 2 · lo más votado de los últimos días en estas portadas
        $top = $q("s.status='destacadas' AND s.portada IN ($in)$ml AND s.published_date > NOW() - INTERVAL 3 DAY" . $no(), "(s.eff_pos - s.eff_neg) DESC, s.published_date DESC", 4);
        if (count($top) >= 2) {
            echo "<section class=\"banda\">" . tpl_bloque(t('Lo más votado')) . "<div class=\"tira\">";
            foreach ($top as $s) echo tpl_pieza($s, 'card');
            echo "</div></section>";
        }

        // 3 · los dos temas con más publicado esta semana, cada uno con tres piezas; al lado, lo que sube en el radar
        $temas = $pdo->query("SELECT s.topic_id, t.name, COUNT(*) n FROM stories s JOIN topics t ON t.topic_id = s.topic_id
                               WHERE s.status='destacadas' AND s.portada IN ($in)$ml AND s.published_date > NOW() - INTERVAL 7 DAY" . $no() . "
                               GROUP BY s.topic_id, t.name HAVING n >= 3 ORDER BY n DESC LIMIT 2")->fetchAll();
        $radar = $q("s.status='nuevas' AND s.content_type <> 'article'$ml AND s.sent_date > NOW() - INTERVAL 1 DAY", "(s.eff_pos - s.eff_neg) DESC, s.sent_date DESC", 4);
        if ($temas || $radar) {
            echo "<section class=\"temas\"><div class=\"t1\">";
            foreach ($temas as $tm) {
                $it = $q("s.status='destacadas' AND s.portada IN ($in)$ml AND s.topic_id = " . (int)$tm['topic_id'] . $no(), "s.published_date DESC", 3);
                if (!$it) continue;
                echo "<div class=\"tema\">" . tpl_bloque((string)$tm['name'], '/tema/' . (int)$tm['topic_id']);
                foreach ($it as $s) echo tpl_pieza($s, 'fila');
                echo "</div>";
            }
            echo "</div>";
            if ($radar) {
                echo "<aside class=\"t2\">" . tpl_bloque(t('En el radar'), '/radar');
                foreach ($radar as $s) echo tpl_pieza($s, 'txt');
                echo "<a class=\"mas\" href=\"/radar\">" . t('Radar') . " →</a></aside>";
            }
            echo "</section>";
        }
    }

    // 4 · el resto de la página, en lista
    $resto = $saca(PHP_INT_MAX);
    if ($resto) {
        echo "<section class=\"resto\" id=\"resto\">" . tpl_bloque($page === 1 ? t('Más noticias') : ($mez ? t('Portada') : t(DDD_PORTADAS[$p])));
        foreach ($resto as $s) echo tpl_pieza($s, 'fila');
        echo "</section>";
    }
    $per = (int)cfg('per_page', 20); $pages = (int)ceil($total / max(1, $per));
    if ($pages > 1) {
        echo "<nav class=\"pag\">" . ($page > 1 ? "<a href=\"" . h($base . '&p=' . ($page - 1)) . "\">← " . ($page - 1) . "</a>" : '') . "<span>" . $page . " / " . $pages . "</span>"
           . ($page < $pages ? "<a href=\"" . h($base . '&p=' . ($page + 1)) . "\">" . ($page + 1) . " →</a>" : '') . "</nav>";
    }
    tpl_pie();
}
