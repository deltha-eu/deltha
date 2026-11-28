<?php
/** Cuerpo de «Mis fuentes», compartido por /mis-fuentes y por la pestaña «Mis fuentes» del perfil (28/11/2026): así la misma
 *  página se puede ver suelta o dentro de /perfil sin duplicar el código. `$base` es la dirección a la que vuelven la
 *  subnavegación de tipos y la paginación («/mis-fuentes» o «/perfil?tab=fuentes»); `$k` lo calcula la página antes de pintar
 *  nada, para que la cookie del último tipo (ddd_fk) se pueda seguir guardando.
 *  Con $u a null (anónimo) la página sigue funcionando: enseña las fuentes destacadas y la invitación a entrar. */
require_once __DIR__ . '/app.php';
require_once __DIR__ . '/render.php';      // fuente_post(), paginate()
require_once __DIR__ . '/fuentes.php';
require_once __DIR__ . '/propuestas.php';  // fadd_puede(), fprop_puede()

function mis_fuentes_cuerpo(PDO $pdo, ?array $u, string $k, string $base = '/mis-fuentes'): void {
    if ($k === '') { echo "<p class=\"end\">" . t('Todavía no hay medios en el catálogo.') . "</p>"; return; }
    $sep = str_contains($base, '?') ? '&' : '?';   // «/perfil?tab=fuentes» ya trae «?»
    $url = $base . $sep . 'k=' . $k;
    // las comunidades del usuario van en la misma fila de tipos que medios, substacks, canales y agregadores (28/11/2026)
    $misCom = $u ? comunidades_seguidas($pdo, $u) : [];
    $mas = $u ? ['comunidad' => [t('Mis comunidades'), count($misCom)]] : [];   // sale siempre que haya sesión, como los demás tipos
    if ($k === 'comunidad') {
        echo fuentes_subnav($pdo, $base, $k, true, '<a class="todas" href="/comunidades">' . t('Todas las comunidades') . '</a>', $mas);
        mis_fuentes_comunidades($pdo, $u, $misCom, $base . $sep . 'k=comunidad');
        return;
    }
$label = t(DDD_ULTIMO_KINDS[$k][0]);
$add = !empty($_GET['add']);

$mias = $u ? mis_medios($pdo, $u, $k) : [];      // todas las que sigue de este tipo, tambien en otro idioma (aqui se gestionan)
$fuentes = ultimo_fuentes($pdo, $u, $k);          // de donde salen las noticias: las suyas (en su idioma) o las destacadas / recientes
$porId = array_column($fuentes, null, 'source_id');
$ult = fuentes_ultima_noticia($pdo);
$rows = []; $total = 0;
$DIAS = max(1, (int)cfg('ultimo_days', 7)); $per = (int)cfg('per_page', 20); $page = page_num();
if ($porId) {
    $in = implode(',', array_fill(0, count($porId), '?'));
    $w = "i.source_id IN ($in)" . ($k === 'agregador' ? " AND i.phase = 'portada'" : "");
    $cn = $pdo->prepare("SELECT COUNT(*) FROM source_items i WHERE $w AND i.pub_date >= NOW() - INTERVAL $DIAS DAY");
    $cn->execute(array_keys($porId));
    $total = (int)$cn->fetchColumn();
    // con algo en la ultima semana: todo lo de esa semana, paginado; sin nada (fuentes que publican poco): las diez ultimas
    $st = $pdo->prepare("SELECT i.* FROM source_items i WHERE $w" . ($total ? " AND i.pub_date >= NOW() - INTERVAL $DIAS DAY" : '') . " ORDER BY i.pub_date DESC LIMIT " . ($total ? "$per OFFSET " . page_offset($page) : '10'));
    $st->execute(array_keys($porId));
    $rows = $st->fetchAll();
}
$sent = $k === 'agregador' ? [] : fuente_ya_enviadas($pdo, array_column($rows, 'url'));

echo fuentes_subnav($pdo, $base, $k, true, "<a class=\"todas\" href=\"/fuentes?k=$k\">" . t('Todas las fuentes') . "</a>", $mas);

// --- cabecera del tipo: a quien sigue (o que se le enseña) y el desplegable de gestion
$fila = function (array $m) use ($ult): string {
    $descr = h((string)$m['descr'] ?: source_of($m['home']));
    if (($m['lang'] ?? '') !== '' && $m['lang'] !== lang()) $descr = "<b>" . h(strtoupper($m['lang'])) . "</b> · " . $descr;
    return "<div class=\"fz medio\"><a class=\"fzl\" href=\"" . h(fuente_url($m)) . "\">" . avatar((float)cfg('aura_anon', 5), $m['name']) . "<span class=\"fzt\"><span class=\"t\">" . h($m['name']) . "</span><br><span class=\"meta\">" . $descr
         . (isset($ult[$m['source_id']]) ? " · " . h(hace($ult[$m['source_id']])) : '') . "</span></span></a>" . fuente_fav_form($m) . "</div>";
};
$nombres = implode(', ', array_map(fn($m) => "<a href=\"" . h(fuente_url($m)) . "\">" . h($m['name']) . "</a>", array_slice($fuentes, 0, 8))) . (count($fuentes) > 8 ? '…' : '');
if (!$fuentes) $intro = t('Todavía no hay medios en el catálogo.');
elseif ($mias) $intro = t('Sigues %d: %s.', count($mias), $nombres);
elseif ($u) $intro = t('Todavía no sigues ninguno aquí; te enseñamos %s. Pulsa «Seguir» en los que quieras tener aquí.', $nombres);
else $intro = t('Lo último de %s.', $nombres) . ' ' . t('<a href="/login">Entra</a> para elegir tus medios.');
echo "<p class=\"notice ayuda\" data-k=\"mis-fuentes\">$intro</p>";
// con pocas fuentes seguidas (cinco o menos, de todos los tipos), una ayuda breve en gris de como añadirlas
if ($u) { $ns = 0; foreach (fuentes_tipos($pdo) as $kk => $v) $ns += count(mis_medios($pdo, $u, $kk)); if ($ns <= 5) echo "<p class=\"end ayuda-fuentes\">" . t('Para tener aquí lo que lees: entra en <a href="/fuentes">Todas las fuentes</a> y pulsa «Seguir» en los medios y substacks que te interesen; también puedes seguirlos desde cualquier noticia suya. Si falta alguno, abre «Seguir y dejar de seguir» aquí abajo y pega su dirección.') . "</p>"; }
if (!$u) echo fuentes_casilla_idioma();   // con cuenta se elige en «Lectura» del perfil (28/11/2026); sin cuenta es la única forma

if ($u && fuentes_on()) {
    $txt = $k === 'newsletter' ? t('Añadir substack') : ($k === 'agregador' ? t('Añadir agregador') : ($k === 'youtube' ? t('Añadir canal') : t('Añadir medio')));
    echo "<details class=\"editbox gestion\" id=\"anadir\"" . ($add ? ' open' : '') . "><summary>" . t('Seguir y dejar de seguir') . "</summary>";
    if ($mias) {
        echo "<h3 class=\"sec\">" . t('Los que sigues') . " · " . count($mias) . "</h3>";
        // orden alfabetico por nombre, sin mayusculas ni tildes (24/11/2026): es una lista para gestionar, no un feed de novedades
        $llano = fn(string $t): string => strtr(mb_strtolower($t), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'â' => 'a', 'ê' => 'e', 'î' => 'i', 'ô' => 'o', 'û' => 'u', 'ã' => 'a', 'õ' => 'o', 'ç' => 'c', 'ä' => 'a', 'ö' => 'o', 'ß' => 'ss']);
        $lst = $mias; usort($lst, fn($a, $b) => strcmp($llano((string)$a['name']), $llano((string)$b['name'])));
        foreach ($lst as $m) echo $fila($m);
    }
    // los del catalogo que aun no sigue (respeta el filtro de idiomas), el que ha publicado mas recientemente primero
    $ids = array_column($mias, 'source_id');
    $resto = array_values(array_filter(fuentes_visibles($pdo, $k), fn($m) => !in_array($m['source_id'], $ids)));
    usort($resto, fn($a, $b) => strcmp((string)($ult[$b['source_id']] ?? ''), (string)($ult[$a['source_id']] ?? '')));
    echo "<h3 class=\"sec\">" . h($txt) . "</h3>";
    // añadirse una fuente que no esta en el catalogo pegando su direccion (migra-108, /anadir-fuente); arriba, el resultado del ultimo intento
    if ($k !== 'agregador') {
        $rn = h((string)($_GET['n'] ?? ''));
        $R = ['ok'     => t('Añadido: ya sigues %s. Lo leeremos en unos minutos; al catálogo público entrará cuando lo revise un moderador.', "<b>$rn</b>"),
              'ya'     => t('Ya estaba en Deltha: ahora sigues %s.', "<b>$rn</b>"),
              'manual' => t('Ha habido un problema al incorporar esa fuente. Queda apuntada y un moderador la añadirá a mano; te avisará por mensaje.'),
              'pend'   => t('Esa fuente ya está pendiente de que un moderador la añada.'),
              'url'    => t('Esa dirección no es válida.'),
              'bloq'   => t('Ese medio está bloqueado en este sitio (%s): no se admiten sus enlaces.', $rn),
              'noyt'   => t('Eso no es un canal de YouTube.'),
              'tope'   => t('Has propuesto muchas fuentes hoy; vuelve mañana.'),
              'off'    => t('Esa fuente está desactivada en este sitio.')];
        $r = (string)($_GET['r'] ?? '');
        if (isset($R[$r])) echo "<p class=\"" . (in_array($r, ['ok', 'ya', 'manual', 'pend'], true) ? 'notice' : 'error') . "\">" . $R[$r] . "</p>";
        if (fadd_puede($u)) {
            echo "<form class=\"plain\" method=\"post\" action=\"/anadir-fuente\"><input type=\"hidden\" name=\"k\" value=\"$k\"><input type=\"hidden\" name=\"volver\" value=\"$base\">"
               . "<label>" . ($k === 'youtube' ? t('¿No está en el catálogo? Pega la dirección del canal y lo añadimos a los tuyos.') : t('¿No está en el catálogo? Pega la dirección de su web o de su RSS y lo añadimos a los tuyos.')) . "</label>"
               . "<input type=\"url\" name=\"url\" required maxlength=\"200\" placeholder=\"https://…\"><button>" . h($txt) . "</button></form>";
        } else echo "<p class=\"notice ayuda\" data-k=\"mis-fuentes-aura\">" . t('Con aura %s o más podrás añadir aquí fuentes que no estén en el catálogo; la tuya es %s.', num_pg(lang(), cfg('source_add_aura', 5)), num_pg(lang(), round((float)$u['aura'], 1))) . "</p>";
    }
    if (!$resto) echo "<p class=\"end\">" . t('Ya sigues todos los del catálogo.') . "</p>";
    foreach ($resto as $m) echo $fila($m);
    if (fprop_puede($u)) echo "<p class=\"fprop-cta\">" . t('¿Falta alguno? <a href="%s">Propón un medio o un substack</a>.', "/proponer-fuente?k=$k") . "</p>";
    echo "</details>";
}

// --- lo ultimo de esas fuentes
foreach ($rows as $i) fuente_post($porId[$i['source_id']], $i, 'full', $sent);
if ($fuentes && !$rows) echo "<p class=\"end\">" . t('El lector aún no ha pasado por esta fuente.') . "</p>";
if ($total) paginate($url, $page, $total);


}

/** Tipo que se está viendo en «Mis fuentes»: uno del catálogo o «comunidad» (28/11/2026). Se calcula antes de pintar nada
 *  porque fuentes_tipo_actual() guarda en cookie el último tipo abierto y después ya no puede. */
function mis_fuentes_k(PDO $pdo): string {
    return ((string)($_GET['k'] ?? '') === 'comunidad' && user()) ? 'comunidad' : fuentes_tipo_actual($pdo);
}

/** Pestaña «Mis comunidades» de «Mis fuentes» (28/11/2026): igual que los demás tipos —lista las que sigues, el desplegable
 *  para seguir y dejar de seguir, y debajo lo último publicado—, pero con comunidades en vez de fuentes. Si no sigue
 *  ninguna se enseñan las que tienen movimiento más reciente, como hace /mis-fuentes con los medios. */
function mis_fuentes_comunidades(PDO $pdo, ?array $u, array $misCom, string $url): void {
    $page = page_num(); $per = (int)cfg('per_page', 20); $total = 0; $rows = [];
    // todas las públicas, con lo que han publicado y cuándo se movió cada una por última vez
    $todas = $pdo->query("SELECT c.*,
            (SELECT COUNT(*) FROM story_communities sc JOIN stories s ON s.story_id = sc.story_id
              WHERE sc.community_id = c.community_id AND s.status IN " . DDD_COMM_PUBLIC . ") AS n,
            (SELECT MAX(sc.created) FROM story_communities sc WHERE sc.community_id = c.community_id) AS last
        FROM communities c WHERE c.status = 'ok' ORDER BY c.name")->fetchAll();
    if (!$todas) { echo '<p class="end">' . t('Todavía no hay comunidades.') . '</p>'; return; }
    $sig = array_map(fn($c) => (int)$c['community_id'], $misCom);
    $resto = array_values(array_filter($todas, fn($c) => !in_array((int)$c['community_id'], $sig, true)));
    usort($resto, fn($a, $b) => strcmp((string)($b['last'] ?? ''), (string)($a['last'] ?? '')));   // las que se movieron hace menos, primero
    $feed = $misCom ?: array_slice($resto, 0, 10);   // sin seguir ninguna, se enseña lo de las diez con más movimiento
    $enlace = fn(array $c): string => '<a href="/comunidad/' . rawurlencode((string)$c['slug']) . '">' . h((string)$c['name']) . '</a>';
    $nombres = implode(', ', array_map($enlace, array_slice($feed, 0, 8))) . (count($feed) > 8 ? '…' : '');
    $intro = $misCom ? t('Sigues %d: %s.', count($misCom), $nombres)
                     : t('Todavía no sigues ninguno aquí; te enseñamos %s. Pulsa «Seguir» en los que quieras tener aquí.', $nombres);
    echo '<p class="notice ayuda" data-k="mis-comunidades">' . $intro . '</p>';
    // la fila de una comunidad: lo mismo que la de una fuente, con su botón de seguir/dejar de seguir
    $fila = function (array $c) use ($enlace): string {
        $descr = trim((string)($c['descr'] ?? ''));
        return '<div class="fz medio"><a class="fzl" href="/comunidad/' . rawurlencode((string)$c['slug']) . '">'
             . avatar((float)cfg('aura_anon', 5), (string)$c['name'])
             . '<span class="fzt"><span class="t">' . h((string)$c['name']) . '</span><br><span class="meta">'
             . ($descr !== '' ? h($descr) . ' · ' : '') . h(t('%d envíos', (int)($c['n'] ?? 0)))
             . (!empty($c['last']) ? ' · ' . h(hace((string)$c['last'])) : '')
             . '</span></span></a>' . comunidad_seguir_form($c) . '</div>';
    };
    if ($u) {
        echo '<details class="editbox gestion" id="anadir"' . (!empty($_GET['add']) ? ' open' : '') . '><summary>' . t('Seguir y dejar de seguir') . '</summary>';
        if ($misCom) {
            echo '<h3 class="sec">' . t('Los que sigues') . ' · ' . count($misCom) . '</h3>';
            foreach ($misCom as $c) echo $fila($c);   // comunidades_seguidas() ya viene por nombre
        }
        if ($resto) {
            echo '<h3 class="sec">' . t('Todas las comunidades') . ' · ' . count($resto) . '</h3>';
            foreach ($resto as $c) echo $fila($c);
        }
        echo '</details>';
    }
    // lo último publicado en ellas: primero los identificadores (sin repetir los envíos que están en dos), luego los envíos
    $ids = array_map(fn($c) => (int)$c['community_id'], $feed);
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $cn = $pdo->prepare("SELECT COUNT(DISTINCT sc.story_id) FROM story_communities sc JOIN stories s ON s.story_id = sc.story_id WHERE sc.community_id IN ($in) AND s.status IN " . DDD_COMM_PUBLIC);
        $cn->execute($ids);
        $total = (int)$cn->fetchColumn();
        $st = $pdo->prepare("SELECT sc.story_id, MAX(s.sent_date) AS d FROM story_communities sc JOIN stories s ON s.story_id = sc.story_id WHERE sc.community_id IN ($in) AND s.status IN " . DDD_COMM_PUBLIC . " GROUP BY sc.story_id ORDER BY d DESC LIMIT $per OFFSET " . page_offset($page));
        $st->execute($ids);
        $pos = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i => $r) $pos[(int)$r['story_id']] = $i;
        if ($pos) {
            $ini = implode(',', array_fill(0, count($pos), '?'));
            $q = $pdo->prepare(story_query_base('FROM stories s') . " WHERE s.story_id IN ($ini)");
            $q->execute(array_keys($pos));
            $rows = $q->fetchAll();
            usort($rows, fn($a, $b) => $pos[(int)$a['story_id']] <=> $pos[(int)$b['story_id']]);
        }
    }
    foreach ($rows as $s) story_post($pdo, $s, 'compact');
    if (!$rows) echo '<p class="end">' . t('Todavía no hay envíos en tus comunidades.') . '</p>';
    if ($total) paginate($url, $page, $total);
}