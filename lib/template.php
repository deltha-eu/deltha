<?php
/** Templates (laboratorio, 31/12/2026, pedido por Ángel): una skin cambia la piel de la misma página; un template cambia la página.
 *  La portada deja de ser una lista de tarjetas iguales y se monta como la de un medio de comunicación: una pieza que abre, dos
 *  secundarias con foto y dos de texto, «lo último» en una columna de texto, una tira con lo más votado, bloques por tema, lo que sube en el radar y el resto.
 *
 *  Nació solo para admins (PR #257) y el mismo día Ángel lo abrió a todo el mundo: cualquiera, con cuenta o sin ella, lo enciende con
 *  /?tpl=medio y lo apaga con /?tpl= (se elige como las skins: en Perfil → Aspecto → Template, en /plantilla y en el desplegable «Aspecto» de la
 *  columna; la franja de arriba del propio template lo apaga). No es la portada de nadie mientras no lo pida. La elección va en la cookie ddd_tpl del navegador (un año), como el modo
 *  «sin distracciones»: solo existe porque la persona la ha pedido, y está en el inventario de /cookies (migra-245).
 *
 *  El template trae su propia página entera (cabecera, pie y CSS en /css/tpl-medio.css): no carga ddd.css ni depende de la skin, de
 *  modo que las skins no se enteran. El resto de páginas (hilo, radar, foros, perfil…) las sigue pintando el motor de siempre, pero
 *  vestidas del template (01/01/2027: Ángel vio que al entrar en una noticia «se pierde el template»): page_header() les pone la
 *  cabecera del template (tpl_cromo), una skin de acompañamiento (DDD_TPL_SKIN) y /css/tpl-<clave>-cromo.css detrás de ddd.css.
 *  En esta versión no se vota desde aquí: cada pieza enseña sus votos y comentarios y lleva al hilo, que es donde se vota. */

// Nombres (31/12/2026, Ángel): «Future» y «Elegant» (antes «Medio» y «Revista») y «Retro». Las claves no cambian: son las que van
// en la cookie, en las direcciones y en los nombres de fichero.
const DDD_TEMPLATES = ['medio' => 'Future', 'revista' => 'Elegant', 'retro' => 'Retro'];   // cada uno: tpl_<clave>_portada() aquí y /css/tpl-<clave>.css
const DDD_TPL_VER = 6;   // subir al cambiar tpl-medio.css

const DDD_TPL_COOKIE = 'ddd_tpl';
/** La skin que acompaña a cada template en el resto de páginas (hilo, radar, foros, perfil…): las pinta el motor de siempre con
 *  ddd.css, y esta skin es la que más se le parece; la cabecera y la letra las pone /css/tpl-<clave>-cromo.css. */
const DDD_TPL_SKIN = ['medio' => 'editorial', 'revista' => 'editorial', 'retro' => 'www1998'];

/** El template que viste las páginas que no son la portada ('' = ninguno): el guardado en este navegador. No entra en admin ni en
 *  moderación (tablas anchas, herramientas), ni en el Chat (su pantalla va ajustada al alto), ni cuando se prueba una skin (?skin=). */
function tpl_dentro(): string {
    static $t = null;
    if ($t !== null) return $t;
    if (isset($_GET['skin']) || preg_match('~/(admin|moderacion|chat)(\\.php)?$~', (string)($_SERVER['SCRIPT_NAME'] ?? ''))) return $t = '';
    return $t = tpl_guardado();
}

/** El template en vigor para quien mira ('' = ninguno): el de la cookie ddd_tpl de su navegador. /?tplver=clave lo enseña solo en
 *  esa página, sin guardar nada (es el «ver» del selector, como /?skin= con las skins). */
function tpl(): string {
    static $t = null;
    if ($t !== null) return $t;
    $v = (string)($_GET['tplver'] ?? '');
    if (isset(DDD_TEMPLATES[$v])) return $t = $v;
    $c = (string)($_COOKIE[DDD_TPL_COOKIE] ?? '');
    return $t = isset(DDD_TEMPLATES[$c]) ? $c : '';
}
/** El template guardado en este navegador ('' = ninguno), sin contar la vista previa. */
function tpl_guardado(): string { $c = (string)($_COOKIE[DDD_TPL_COOKIE] ?? ''); return isset(DDD_TEMPLATES[$c]) ? $c : ''; }
/** Guarda el template elegido ('' u otra cosa = ninguno) en la cookie del navegador. */
function tpl_guardar(string $k): void { if (!headers_sent()) pref_cookie(DDD_TPL_COOKIE, isset(DDD_TEMPLATES[$k]) ? $k : ''); }
/** Qué es cada template, para el selector: clave => descripción ('' = ninguno). */
function tpl_descs(): array {
    return ['' => t('La portada de siempre, con tu skin'),
            'medio' => t('Periódico digital: una noticia que abre, titulares condensados y bloques por tema'),
            'revista' => t('Revista de divulgación: blanca y calmada, tríptico de arranque y una sección por tema'),
            'retro' => t('Web de los noventa: fondo gris, enlaces azules subrayados, tablas con relieve y la ventana del navegador alrededor')];
}
/** El selector de templates, como el de skins: una lista de casillas `tpl` con muestra, nombre, descripción y «ver». Va dentro del
 *  formulario de quien lo pinta (Perfil → Aspecto y /plantilla), que al guardar llama a tpl_guardar(post('tpl')). */
function tpl_selector(): string {
    $cur = tpl_guardado();
    $o = "<small class=\"hint\">" . t('Una skin cambia la piel; un template cambia la portada entera. El enlace «ver» lo enseña antes de decidir. Se guarda en este navegador, no en la cuenta.') . "</small><div class=\"skinlist\">";
    foreach (tpl_descs() as $k => $d) {
        if ($k !== '' && !isset(DDD_TEMPLATES[$k])) continue;
        $o .= "<div class=\"sk\"><label><input type=\"radio\" name=\"tpl\" value=\"$k\"" . ($cur === $k ? ' checked' : '') . ">";
        $o .= "<i class=\"sw sw-" . ($k === '' ? h(skin()) : "tpl-$k") . "\"></i>";
        $o .= "<span><b>" . h($k === '' ? t('Ninguno') : DDD_TEMPLATES[$k]) . "</b><small>" . h($d) . "</small></span></label>";
        if ($k !== '') $o .= "<a class=\"ver\" href=\"/?tplver=$k\">" . t('ver') . "</a>";
        $o .= "</div>";
    }
    return $o . "</div>";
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
/** Una pieza. $forma: abre (la principal) | sec (secundaria, con foto) | txt (solo texto) | card (tarjeta de tira) | fila (foto pequeña a un lado) | col (foto arriba) | txd (texto con entradilla). */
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
        case 'col':   // columna: foto arriba y debajo antetítulo, titular, entradilla y firma (template Revista)
            $o .= tpl_foto($s) . "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s) . tpl_entradilla($s, 150) . tpl_firma($s) . "</div>"; break;
        case 'txd':   // solo texto, con entradilla
            $o .= "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s) . tpl_entradilla($s, 150) . tpl_firma($s) . "</div>"; break;
        default:
            $o .= "<div class=\"tx\">" . tpl_kicker($s) . tpl_titular($s) . tpl_firma($s) . "</div>";
    }
    return $o . "</article>";
}

/* ---- la página ------------------------------------------------------------------------------------------------------------- */

/** La cabecera del template (franja del laboratorio y barra con logo, herramientas, secciones y temas), tal cual va tras <body>:
 *  en la portada del template y, desde page_header(), en el resto de páginas. $tpl: la clave; $on: la pestaña marcada. */
function tpl_cromo(string $tpl, string $titulo, string $on): string {
    global $pdo;
    $u = user();
    $o = "<p class=\"lab\">" . t('Laboratorio') . " · template «" . h(DDD_TEMPLATES[$tpl]) . "» <a href=\"/?tpl=\">" . t('Volver a la skin') . "</a></p>";
    require_once __DIR__ . '/vitrina.php';
    $o .= vit_superior();   // publicidad (migra-246): el hueco de arriba, entre el aviso del lab y la cabecera; los templates no tienen lateral
    $retro = $tpl === 'retro';   // Retro dibuja la ventana del navegador: barra de título arriba y barra de dirección bajo los botones
    $o .= "<header class=\"cab\">" . ($retro ? "<div class=\"titulo\"><span>" . h($titulo) . " - " . h(cfg('site_name')) . "</span><i aria-hidden=\"true\">_</i><i aria-hidden=\"true\">□</i><i aria-hidden=\"true\">×</i></div>" : '');
    $o .= "<div class=\"caja\"><div class=\"marca\"><a class=\"logo\" href=\"/\" aria-label=\"" . h(cfg('site_name')) . "\"><img src=\"" . logo_src('light') . "\" alt=\"\" class=\"l\"><img src=\"" . logo_src('dark') . "\" alt=\"\" class=\"d\"></a><span class=\"herr\">";
    if (buscar_on()) $o .= "<a href=\"/buscar\">" . t('Buscar') . "</a>";
    $o .= "<a class=\"env\" href=\"/enviar\">" . t('Enviar') . "</a>";
    if ($u) {   // avisos y mensajes sin leer: aquí no hay campanita ni muelle, así que van como enlaces con su cuenta
        require_once __DIR__ . '/avisos.php';
        if (avisos_on() && ($n = avisos_unread()) > 0) $o .= "<a class=\"num\" href=\"/avisos\">" . t('Avisos') . " <b>" . ($n > 99 ? '99+' : $n) . "</b></a>";
        if (($n = unread_msgs()) > 0) $o .= "<a class=\"num\" href=\"/mensajes\">" . t('Mensajes') . " <b>" . ($n > 99 ? '99+' : $n) . "</b></a>";
    }
    $o .= $u ? "<a href=\"/perfil\">" . h($u['login']) . "</a>" : "<a href=\"/login\">" . t('entrar') . "</a>";
    $o .= "</span></div>";
    if ($retro) $o .= "<div class=\"url\"><b>URL:</b><span>" . h((es_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '#')) . "</span></div>";
    $o .= "<nav class=\"secc\">";
    // secciones: las portadas, lo que está encendido del menú de arriba y los temas
    $mt = menu_tabs();
    foreach (portadas() as $k => $lbl) $o .= "<a href=\"/?portada=$k\"" . ($on === $k ? ' class="on"' : '') . ">" . h(t($lbl)) . "</a>";
    foreach (['agregadores', 'radar', 'foros', 'chat', 'temas', 'comunidades'] as $k) if (isset($mt[$k]) && $mt[$k][0] !== null) $o .= "<a href=\"" . h($mt[$k][0]) . "\"" . ($on === $k ? ' class="on"' : '') . ">" . h($mt[$k][1]) . "</a>";
    $o .= "</nav><nav class=\"temasnav\">";   // los temas, en una segunda fila: Elegant y Retro la enseñan; Future no (CSS)
    foreach ($pdo->query("SELECT topic_id, name FROM topics ORDER BY topic_id")->fetchAll() as $tm) $o .= "<a href=\"/tema/" . (int)$tm['topic_id'] . "\">" . h($tm['name']) . "</a>";
    return $o . "</nav></div></header>";
}
/** Las hojas de un template: la cabecera (cromo) y, solo en su portada, la de la portada. */
function tpl_css(string $tpl, bool $portada): string {
    $v = DDD_CSS_VER . "." . DDD_TPL_VER;
    return "<link rel=\"stylesheet\" href=\"/css/tpl-$tpl-cromo.css?v=$v\">" . ($portada ? "<link rel=\"stylesheet\" href=\"/css/tpl-$tpl.css?v=$v\">" : '');
}
function tpl_cabecera(string $titulo, string $on, string $head = ''): void {
    $robots = robots_meta();   // antes del primer echo: también manda la cabecera X-Robots-Tag
    ana_hit();                 // la visita cuenta en la analítica propia, como en cualquier página
    $theme = theme();
    echo "<!doctype html><html lang=\"" . lang() . "\"" . ($theme ? " data-theme=\"$theme\"" : "") . " data-tpl=\"" . tpl() . "\"><head><meta charset=\"utf-8\">";
    echo "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\"><meta name=\"color-scheme\" content=\"" . ($theme ?: 'light dark') . "\">";
    echo "<link rel=\"icon\" href=\"" . icon_src(64) . "\"><link rel=\"apple-touch-icon\" href=\"" . icon_src(180) . "\"><link rel=\"manifest\" href=\"/app/manifest.php\">";
    echo "<title>" . h($titulo) . " · " . h(cfg('site_name')) . "</title>" . $robots;
    if (!str_contains($head, 'og:image')) $head = og_tags($titulo) . $head;
    require_once __DIR__ . '/vitrina.php';   // publicidad (migra-246): en los templates solo el hueco de arriba (no tienen columna derecha)
    echo tpl_css(tpl(), true) . vit_head() . $head . "</head><body>" . tpl_cromo(tpl(), $titulo, $on);
    echo "<main class=\"caja\">" . aviso_comunidad();   // el aviso a la comunidad, si lo hay, también aquí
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

/* ---- template «Revista» (31/12/2026, pedido por Ángel tras el Medio: «otro template tipo nautil.us») -------------------------------
 * Aire de revista de divulgación: página blanca y calmada, logo centrado, titulares en serif (EB Garamond, OFL, /fonts) y todo en
 * rejillas de tres columnas. Arranque en tríptico (dos piezas a cada lado y la que abre en el centro), «Lo último», «Lo más votado»,
 * una sección por tema (hasta cuatro, con tres piezas cada una), «En el radar» y «Seguir leyendo» en texto. Mismas reglas que Medio:
 * nada se repite entre bloques, se respetan los filtros de la portada y no se vota desde aquí. */

/** Lleva la cuenta de lo ya colocado para que ninguna pieza salga en dos bloques. */
final class TplColoca {
    public array $usados = [];
    public function __construct(private PDO $pdo, private array $todo) {}
    /** Los siguientes $n de la página sin usar; con $conFoto, primero los que traen foto. */
    public function saca(int $n, bool $conFoto = false): array {
        $o = [];
        foreach ($conFoto ? [true, false] : [false] as $exige) {
            foreach ($this->todo as $s) {
                if (count($o) >= $n) break 2;
                $id = (int)$s['story_id'];
                if (isset($this->usados[$id]) || ($exige && !$s['image'])) continue;
                $this->usados[$id] = true; $o[] = $s;
            }
        }
        return $o;
    }
    public function no(): string { return $this->usados ? " AND s.story_id NOT IN (" . implode(',', array_keys($this->usados)) . ")" : ''; }
    /** Consulta de un bloque; lo que devuelve queda marcado como usado. */
    public function q(string $where, string $order, int $n): array {
        $r = $this->pdo->query(story_query_base() . " WHERE $where" . $this->no() . " ORDER BY $order LIMIT $n")->fetchAll();
        foreach ($r as $s) $this->usados[(int)$s['story_id']] = true;
        return $r;
    }
}
function tpl_paginacion(string $base, int $page, int $total): string {
    $per = (int)cfg('per_page', 20); $pages = (int)ceil($total / max(1, $per));
    if ($pages <= 1) return '';
    return "<nav class=\"pag\">" . ($page > 1 ? "<a href=\"" . h($base . '&p=' . ($page - 1)) . "\">← " . ($page - 1) . "</a>" : '') . "<span>" . $page . " / " . $pages . "</span>"
         . ($page < $pages ? "<a href=\"" . h($base . '&p=' . ($page + 1)) . "\">" . ($page + 1) . " →</a>" : '') . "</nav>";
}

function tpl_revista_portada(PDO $pdo, array $pins, array $rows, array $ctx): void {
    ['in' => $in, 'ml' => $ml, 'p' => $p, 'mez' => $mez, 'page' => $page, 'total' => $total, 'head' => $head] = $ctx;
    $base = '/?portada=' . ($mez ? DDD_PORTADA_MEZCLA : $p);
    $rotulo = $mez ? t('Portada') : t(DDD_PORTADAS[$p]);
    tpl_cabecera($rotulo, $mez ? '' : $p, $head);
    $todo = $page === 1 ? array_merge($pins, $rows) : $rows;
    if (!$todo) { echo "<p class=\"vacio\">" . t('Nada en portada todavía.') . "</p>"; tpl_pie(); return; }
    $c = new TplColoca($pdo, $todo);
    $pub = "s.status='destacadas' AND s.portada IN ($in)$ml";

    if ($page === 1) {
        // 1 · tríptico: la que abre en el centro (la destacada si la hay; si no, la última publicada) y dos piezas a cada lado
        $abre = $c->saca(1, true); $izq = $c->saca(2, true); $der = $c->saca(2, true);
        echo "<section class=\"triptico\"><div class=\"lado\">";
        foreach ($izq as $s) echo tpl_pieza($s, 'col');
        echo "</div><div class=\"centro\">" . tpl_pieza($abre[0], 'abre') . "</div><div class=\"lado\">";
        foreach ($der as $s) echo tpl_pieza($s, 'col');
        echo "</div></section>";

        // 2 · lo último: las tres siguientes
        $ult = $c->saca(3);
        if ($ult) {
            echo "<section class=\"bloque\">" . tpl_bloque(t('Lo último')) . "<div class=\"tres\">";
            foreach ($ult as $s) echo tpl_pieza($s, 'col');
            echo "</div></section>";
        }

        // 3 · lo más votado de los últimos días, sobre fondo
        $top = $c->q("$pub AND s.published_date > NOW() - INTERVAL 3 DAY", "(s.eff_pos - s.eff_neg) DESC, s.published_date DESC", 3);
        if (count($top) >= 2) {
            echo "<section class=\"bloque banda\">" . tpl_bloque(t('Lo más votado')) . "<div class=\"tres\">";
            foreach ($top as $s) echo tpl_pieza($s, 'col');
            echo "</div></section>";
        }

        // 4 · una sección por tema: los temas con más publicado en el mes (hasta cuatro), tres piezas cada uno
        $temas = $pdo->query("SELECT s.topic_id, t.name, COUNT(*) n FROM stories s JOIN topics t ON t.topic_id = s.topic_id
                               WHERE $pub AND s.published_date > NOW() - INTERVAL 30 DAY" . $c->no() . "
                               GROUP BY s.topic_id, t.name HAVING n >= 3 ORDER BY n DESC LIMIT 4")->fetchAll();
        foreach ($temas as $tm) {
            $it = $c->q("$pub AND s.topic_id = " . (int)$tm['topic_id'], "s.published_date DESC", 3);
            if (count($it) < 3) continue;
            echo "<section class=\"bloque tema\"><div class=\"cabtema\">" . tpl_bloque((string)$tm['name'], '/tema/' . (int)$tm['topic_id']) . "<a class=\"vermas\" href=\"/tema/" . (int)$tm['topic_id'] . "\">" . t('Ver más') . " →</a></div><div class=\"tres\">";
            foreach ($it as $s) echo tpl_pieza($s, 'col');
            echo "</div></section>";
        }

        // 5 · lo que sube en el radar
        $radar = $c->q("s.status='nuevas' AND s.content_type <> 'article'$ml AND s.sent_date > NOW() - INTERVAL 1 DAY", "(s.eff_pos - s.eff_neg) DESC, s.sent_date DESC", 3);
        if ($radar) {
            echo "<section class=\"bloque radar\"><div class=\"cabtema\">" . tpl_bloque(t('En el radar'), '/radar') . "<a class=\"vermas\" href=\"/radar\">" . t('Radar') . " →</a></div><div class=\"tres\">";
            foreach ($radar as $s) echo tpl_pieza($s, 'txd');
            echo "</div></section>";
        }
    }

    // 6 · el resto de la página, en texto a tres columnas
    $resto = $c->saca(PHP_INT_MAX);
    if ($resto) {
        echo "<section class=\"bloque resto\" id=\"resto\">" . tpl_bloque($page === 1 ? t('Seguir leyendo') : $rotulo) . "<div class=\"tres\">";
        foreach ($resto as $s) echo tpl_pieza($s, 'txd');
        echo "</div></section>";
    }
    echo tpl_paginacion($base, $page, $total);
    tpl_pie();
}

/* ---- template «Retro» (31/12/2026, pedido por Ángel: «una nueva template que sea retrocomputer estilo netscape») -------------------
 * La portada como una página web de los noventa vista en un navegador de la época: barra de título, botones con relieve, barra de
 * dirección, fondo gris, Times, enlaces azules subrayados (morados los visitados), filetes hundidos y tablas con borde. Sin fuentes
 * propias: todo son letras del sistema. Bloques: la que abre en un marco, «Lo último» en lista y «Lo más votado» en tabla numerada,
 * los temas con más publicado en la semana, «En el radar» y el resto en lista. Mismas reglas que los otros: nada se repite, se
 * respetan los filtros de la portada y no se vota desde aquí. */
function tpl_retro_portada(PDO $pdo, array $pins, array $rows, array $ctx): void {
    ['in' => $in, 'ml' => $ml, 'p' => $p, 'mez' => $mez, 'page' => $page, 'total' => $total, 'head' => $head] = $ctx;
    $base = '/?portada=' . ($mez ? DDD_PORTADA_MEZCLA : $p);
    $rotulo = $mez ? t('Portada') : t(DDD_PORTADAS[$p]);
    tpl_cabecera($rotulo, $mez ? '' : $p, $head);
    $todo = $page === 1 ? array_merge($pins, $rows) : $rows;
    if (!$todo) { echo "<p class=\"vacio\">" . t('Nada en portada todavía.') . "</p>"; tpl_pie(); return; }
    $c = new TplColoca($pdo, $todo);
    $pub = "s.status='destacadas' AND s.portada IN ($in)$ml";
    echo "<div class=\"hoja\"><h1 class=\"cabe\">" . h(cfg('site_name')) . " <small>" . h($rotulo) . "</small></h1><hr>";

    if ($page === 1) {
        // 1 · la que abre, en un marco con relieve
        $abre = $c->saca(1, true);
        echo "<div class=\"marco abre\">" . tpl_pieza($abre[0], 'fila') . "</div>";

        // 2 · dos columnas: «Lo último» en lista y «Lo más votado» en tabla numerada
        $ult = $c->saca(8);
        $top = $c->q("$pub AND s.published_date > NOW() - INTERVAL 3 DAY", "(s.eff_pos - s.eff_neg) DESC, s.published_date DESC", 6);
        echo "<div class=\"dos\"><section>" . tpl_bloque(t('Lo último')) . "<div class=\"lista\">";
        foreach ($ult as $s) echo tpl_pieza($s, 'txt');
        echo "</div></section>";
        if (count($top) >= 2) {
            echo "<section>" . tpl_bloque(t('Lo más votado')) . "<table class=\"tabla\"><tr><th>#</th><th>" . t('votos') . "</th><th>" . t('Título') . "</th></tr>";
            foreach ($top as $i => $s) {
                $n = (int)$s['votes_pos'] - (int)$s['votes_neg'];
                echo "<tr><td class=\"n\">" . ($i + 1) . "</td><td class=\"n\">" . ($n > 0 ? '+' : '') . $n . "</td><td>" . tpl_titular($s, 'div') . tpl_firma($s, false) . "</td></tr>";
            }
            echo "</table></section>";
        }
        echo "</div>";

        // 3 · los temas con más publicado en la semana (hasta tres), cada uno con tres piezas con foto pequeña
        $temas = $pdo->query("SELECT s.topic_id, t.name, COUNT(*) n FROM stories s JOIN topics t ON t.topic_id = s.topic_id
                               WHERE $pub AND s.published_date > NOW() - INTERVAL 7 DAY" . $c->no() . "
                               GROUP BY s.topic_id, t.name HAVING n >= 3 ORDER BY n DESC LIMIT 3")->fetchAll();
        foreach ($temas as $tm) {
            $it = $c->q("$pub AND s.topic_id = " . (int)$tm['topic_id'], "s.published_date DESC", 3);
            if (!$it) continue;
            echo "<hr><section class=\"tema\">" . tpl_bloque((string)$tm['name'], '/tema/' . (int)$tm['topic_id']);
            foreach ($it as $s) echo tpl_pieza($s, 'fila');
            echo "</section>";
        }

        // 4 · lo que sube en el radar
        $radar = $c->q("s.status='nuevas' AND s.content_type <> 'article'$ml AND s.sent_date > NOW() - INTERVAL 1 DAY", "(s.eff_pos - s.eff_neg) DESC, s.sent_date DESC", 5);
        if ($radar) {
            echo "<hr><section class=\"radar\">" . tpl_bloque(t('En el radar'), '/radar') . "<div class=\"lista\">";
            foreach ($radar as $s) echo tpl_pieza($s, 'txt');
            echo "</div></section>";
        }
    }

    // 5 · el resto de la página, en lista
    $resto = $c->saca(PHP_INT_MAX);
    if ($resto) {
        echo "<hr><section class=\"resto\" id=\"resto\">" . tpl_bloque($page === 1 ? t('Más noticias') : $rotulo) . "<div class=\"lista\">";
        foreach ($resto as $s) echo tpl_pieza($s, 'txt');
        echo "</div></section>";
    }
    echo "<hr>" . tpl_paginacion($base, $page, $total) . "</div>";
    tpl_pie();
}
