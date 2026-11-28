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

/** Clave para ordenar por nombre «de diccionario»: sin mayúsculas ni tildes (así «Ácido» cae donde toca y no detrás de la Z). */
function mis_fuentes_alfa(string $s): string {
    return strtr(mb_strtolower($s), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n','à'=>'a','è'=>'e','ì'=>'i','ò'=>'o','ù'=>'u','ç'=>'c']);
}

function mis_fuentes_cuerpo(PDO $pdo, ?array $u, string $k, string $base = '/mis-fuentes', string $v = '', string $errCom = ''): void {
    if ($k === '') { echo "<p class=\"end\">" . t('Todavía no hay medios en el catálogo.') . "</p>"; return; }
    // las comunidades del usuario van en la misma fila de tipos que medios, substacks, canales y agregadores (28/11/2026)
    $misCom = $u ? comunidades_seguidas($pdo, $u) : [];
    $mas = $u ? ['comunidad' => [t('Mis comunidades'), count($misCom)]] : [];   // sale siempre que haya sesión, como los demás tipos
    if ($u && fprop_puede($u)) {   // «Mis propuestas» (28/11/2026): las fuentes que ha propuesto y cómo van
        try { $nPro = (int)$pdo->query("SELECT COUNT(*) FROM source_proposals WHERE user_id = " . (int)$u['user_id'])->fetchColumn(); } catch (Throwable $e) { $nPro = 0; }
        $mas['propuestas'] = [t('Mis propuestas'), $nPro];
    }
    // el enlace «Todas las fuentes» solo en la página suelta (/mis-fuentes): dentro del perfil no pinta nada (28/11/2026)
    $todasF = str_contains($base, '?') ? '' : "<a class=\"todas\" href=\"/fuentes?k=$k\">" . t('Todas las fuentes') . "</a>";
    if ($v === 'proponer' && $k !== 'comunidad' && $k !== 'propuestas') {   // el globo «Propón…» abre el formulario aquí dentro, sin salir del perfil (28/11/2026)
        echo fuentes_subnav($pdo, $base, $k, true, $todasF, $mas);
        require_once __DIR__ . '/proponer-fuente.php';
        if ($u) proponer_fuente_cuerpo($pdo, $u);
        if ($u && in_array((string)($_GET['ok'] ?? ''), ['1', '2'], true)) echo "<p class=\"end\"><a href=\"" . h($base . (str_contains($base, '?') ? '&' : '?') . 'k=propuestas') . "\">" . t('Ver mis propuestas') . "</a></p>";
        return;
    }
    if ($k === 'propuestas') {   // «Mis propuestas» (28/11/2026): su propia pestaña, ya no colgando del formulario
        echo fuentes_subnav($pdo, $base, $k, true, $todasF, $mas);
        // el globo para proponer vive AQUÍ, en la pestaña de propuestas (28/11/2026): en los tipos ya no sale
        if ($u && fprop_puede($u)) {
            $prop = str_contains($base, '?') ? $base . '&amp;v=proponer' : '/proponer-fuente';   // &amp; porque va dentro de un atributo sin escapar
            echo '<p class="fprop-cta" id="anadir">' . t('¿Falta alguno? <a href="%s">Propón un medio o un substack</a>.', $prop) . '</p>';
        }
        require_once __DIR__ . '/proponer-fuente.php';
        $lista = $u ? proponer_fuente_lista($pdo, $u) : '';
        if ($lista === '') echo "<p class=\"end\">" . t('Todavía no has propuesto ninguna fuente.') . "</p>";
        else echo $lista;
        return;
    }
    if ($k === 'comunidad') {
        echo fuentes_subnav($pdo, $base, $k, true, '', $mas);   // sin el enlace «Todas las comunidades» (28/11/2026: aquí no pinta nada, como el de «Mis fuentes» en /fuentes)
        // el formulario de crear una comunidad (28/11/2026): plegado, y se envía a esta misma página para que el resultado —creada
        // o el error— se vea aquí dentro. `comunidad_crear_form()` ya no pinta nada si no hay sesión o no queda cupo, pero sí el error.
        $accionCom = $base . (str_contains($base, '?') ? '&' : '?') . 'k=comunidad';
        echo comunidad_crear_form($u, community_quota($pdo, $u), $errCom, $accionCom);
        mis_fuentes_comunidades($pdo);
        return;
    }
    $ult = fuentes_ultima_noticia($pdo);
    $mias = $u ? mis_medios($pdo, $u, $k) : [];   // las que sigue de este tipo: van las primeras
    echo fuentes_subnav($pdo, $base, $k, true, $todasF, $mas);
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
    // una sola lista con todo el catálogo del tipo: las que ya sigues salen con el globo «Siguiendo» y el resto con «Seguir»
    $lista = fuentes_visibles($pdo, $k);
    usort($lista, fn($a, $b) => strcmp(mis_fuentes_alfa((string)$a['name']), mis_fuentes_alfa((string)$b['name'])));   // todo por orden alfabético
    // y las que ya sigues, delante (el usort es estable: dentro de cada grupo se queda el alfabético de arriba, 29/11/2026)
    if ($mias) {
        $sig = array_map(fn($m) => (int)$m['source_id'], $mias);
        $mis = []; $resto = [];
        foreach ($lista as $m) { if (in_array((int)$m['source_id'], $sig, true)) $mis[] = $m; else $resto[] = $m; }
        $lista = array_merge($mis, $resto);
    }
    // el globo de proponer está en la pestaña «Mis propuestas» (28/11/2026): en los tipos ya no se pinta
    if (!$lista) echo "<p class=\"end\">" . t('Todavía no hay medios en el catálogo.') . "</p>";
    foreach ($lista as $m) echo $fila($m);
}

/** Tipo que se está viendo en «Mis fuentes»: uno del catálogo o «comunidad» (28/11/2026). Se calcula antes de pintar nada
 *  porque fuentes_tipo_actual() guarda en cookie el último tipo abierto y después ya no puede. */
function mis_fuentes_k(PDO $pdo): string {
    $k = (string)($_GET['k'] ?? '');
    if (user() && $k === 'comunidad') return 'comunidad';
    if (user() && $k === 'propuestas') {   // 28/11/2026: si puede proponer, o si ya propuso algo antes (para poder ver cómo quedó)
        if (fprop_puede(user())) return 'propuestas';
        try { $st = $pdo->prepare("SELECT 1 FROM source_proposals WHERE user_id = ? LIMIT 1"); $st->execute([(int)user()['user_id']]); if ($st->fetchColumn()) return 'propuestas'; } catch (Throwable $e) {}
    }
    return fuentes_tipo_actual($pdo);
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
    usort($todas, fn($a, $b) => strcmp(mis_fuentes_alfa((string)$a['name']), mis_fuentes_alfa((string)$b['name'])));   // todo por orden alfabético
    // y las que ya sigues, delante (el usort es estable: dentro de cada grupo se queda el alfabético de arriba, 29/11/2026)
    $sig = array_map(fn($c) => (int)$c['community_id'], comunidades_seguidas($pdo, user()));
    if ($sig) {
        $mis = []; $resto = [];
        foreach ($todas as $c) { if (in_array((int)$c['community_id'], $sig, true)) $mis[] = $c; else $resto[] = $c; }
        $todas = array_merge($mis, $resto);
    }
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