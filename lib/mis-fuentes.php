<?php
/** Cuerpo de «Mis fuentes», compartido por /mis-fuentes y por la pestaña «Mis fuentes» del perfil (28/11/2026): así la misma
 *  página se puede ver suelta o dentro de /perfil sin duplicar el código. `$base` es la dirección a la que vuelven la
 *  subnavegación de tipos y la paginación («/mis-fuentes» o «/perfil?tab=fuentes»); `$k` lo calcula la página antes de pintar
 *  nada, para que la cookie del último tipo (ddd_fk) se pueda seguir guardando.
 *  Con $u a null (anónimo) la página sigue funcionando: enseña las fuentes destacadas y la invitación a entrar. */
require_once __DIR__ . '/app.php';
require_once __DIR__ . '/render.php';      // hace(), avatar()
require_once __DIR__ . '/fuentes.php';
require_once __DIR__ . '/propuestas.php';  // fadd_puede(), fprop_puede()

function mis_fuentes_cuerpo(PDO $pdo, ?array $u, string $k, string $base = '/mis-fuentes'): void {
    if ($k === '') { echo "<p class=\"end\">" . t('Todavía no hay medios en el catálogo.') . "</p>"; return; }
    // las comunidades del usuario van en la misma fila de tipos que medios, substacks, canales y agregadores (28/11/2026)
    $misCom = $u ? comunidades_seguidas($pdo, $u) : [];
    $mas = $u ? ['comunidad' => [t('Mis comunidades'), count($misCom)]] : [];   // sale siempre que haya sesión, como los demás tipos
    if ($k === 'comunidad') {
        echo fuentes_subnav($pdo, $base, $k, true, '<a class="todas" href="/comunidades">' . t('Todas las comunidades') . '</a>', $mas);
        mis_fuentes_comunidades($pdo);
        return;
    }
    $ult = fuentes_ultima_noticia($pdo);
    echo fuentes_subnav($pdo, $base, $k, true, "<a class=\"todas\" href=\"/fuentes?k=$k\">" . t('Todas las fuentes') . "</a>", $mas);
    if (!$u) {
        echo "<p class=\"notice ayuda\" data-k=\"mis-fuentes\">" . t('<a href="/login">Entra</a> para elegir tus medios.') . "</p>";
        echo fuentes_casilla_idioma();   // sin cuenta es la única forma de filtrar por idioma (28/11/2026)
    }
    if (!fuentes_on()) return;
    // la fila de una fuente: nombre, de qué va y el globo de seguir/dejar de seguir (lo pone fuente_fav_form)
    $fila = function (array $m) use ($ult): string {
        $descr = h((string)$m['descr'] ?: source_of($m['home']));
        if (($m['lang'] ?? '') !== '' && $m['lang'] !== lang()) $descr = "<b>" . h(strtoupper($m['lang'])) . "</b> · " . $descr;
        return "<div class=\"fz medio\"><a class=\"fzl\" href=\"" . h(fuente_url($m)) . "\">" . avatar((float)cfg('aura_anon', 5), $m['name']) . "<span class=\"fzt\"><span class=\"t\">" . h($m['name']) . "</span><br><span class=\"meta\">" . $descr
             . (isset($ult[$m['source_id']]) ? " · " . h(hace($ult[$m['source_id']])) : '') . "</span></span></a>" . fuente_fav_form($m) . "</div>";
    };
    $txt = $k === 'newsletter' ? t('Añadir substack') : ($k === 'agregador' ? t('Añadir agregador') : ($k === 'youtube' ? t('Añadir canal') : t('Añadir medio')));
    // una sola lista con todo el catálogo del tipo: las que ya sigues salen con el globo «Siguiendo» y el resto con «Seguir»
    $lista = fuentes_visibles($pdo, $k);
    usort($lista, fn($a, $b) => strcmp((string)($ult[$b['source_id']] ?? ''), (string)($ult[$a['source_id']] ?? '')));   // la que publicó hace menos, primero
    if (!$lista) echo "<p class=\"end\">" . t('Todavía no hay medios en el catálogo.') . "</p>";
    foreach ($lista as $m) echo $fila($m);
    echo '<div id="anadir">';    // añadirse una fuente que no esta en el catalogo pegando su direccion (migra-108, /anadir-fuente); arriba, el resultado del ultimo intento
    if ($u && $k !== 'agregador') {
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

    if ($u && fprop_puede($u)) echo '<p class="fprop-cta">' . t('¿Falta alguno? <a href="%s">Propón un medio o un substack</a>.', "/proponer-fuente?k=$k") . '</p>';
    echo '</div>';
}

/** Tipo que se está viendo en «Mis fuentes»: uno del catálogo o «comunidad» (28/11/2026). Se calcula antes de pintar nada
 *  porque fuentes_tipo_actual() guarda en cookie el último tipo abierto y después ya no puede. */
function mis_fuentes_k(PDO $pdo): string {
    return ((string)($_GET['k'] ?? '') === 'comunidad' && user()) ? 'comunidad' : fuentes_tipo_actual($pdo);
}

/** Pestaña «Mis comunidades» de «Mis fuentes» (28/11/2026): solo seguir y dejar de seguir, con el mismo dibujo que las
 *  fuentes —una lista con todas las comunidades públicas y el globo «Seguir» o «Siguiendo» en cada una—, sin publicaciones. */
function mis_fuentes_comunidades(PDO $pdo): void {
    // todas las públicas, con lo que han publicado y cuándo se movió cada una por última vez
    $todas = $pdo->query("SELECT c.*,
            (SELECT COUNT(*) FROM story_communities sc JOIN stories s ON s.story_id = sc.story_id
              WHERE sc.community_id = c.community_id AND s.status IN " . DDD_COMM_PUBLIC . ") AS n,
            (SELECT MAX(sc.created) FROM story_communities sc WHERE sc.community_id = c.community_id) AS last
        FROM communities c WHERE c.status = 'ok' ORDER BY c.name")->fetchAll();
    if (!$todas) { echo '<p class="end">' . t('Todavía no hay comunidades.') . '</p>'; return; }
    usort($todas, fn($a, $b) => strcmp((string)($b['last'] ?? ''), (string)($a['last'] ?? '')));   // las que se movieron hace menos, primero
    foreach ($todas as $c) {
        $descr = trim((string)($c['descr'] ?? ''));
        echo '<div class="fz medio"><a class="fzl" href="/comunidad/' . rawurlencode((string)$c['slug']) . '">'
           . avatar((float)cfg('aura_anon', 5), (string)$c['name'])
           . '<span class="fzt"><span class="t">' . h((string)$c['name']) . '</span><br><span class="meta">'
           . ($descr !== '' ? h($descr) . ' · ' : '') . h(t('%d envíos', (int)($c['n'] ?? 0)))
           . (!empty($c['last']) ? ' · ' . h(hace((string)$c['last'])) : '')
           . '</span></span></a>' . comunidad_seguir_form($c) . '</div>';
    }
}