<?php
/** lib/menu.php — catálogo de piezas de los menús (26/11/2026).
 *
 *  Primer paso de los menús personalizados: las piezas del menú lateral dejan de estar incrustadas en
 *  rail_piezas() y se describen aquí (clave, rótulo, grupo, tipo, zonas y cómo se pinta). De momento solo
 *  lo consume el rail; las pestañas siguen en nav_tabs_def() para no cambiar el HTML ni una coma.
 *
 *  Las claves son las de siempre: no renombrar ninguna (users.rail_order las guarda desde migra-213).
 */
declare(strict_types=1);

/** Reparto de los menús por skin (26/11/2026). Sin entrada = camino de siempre, sin tocar el HTML.
 *  Menu: principal | herramientas | pie. Ubicación: top (barra), rail (columna), cuenta (desplegable de la barra),
 *  bottom (menú del pie), footer (enlaces del pie). `ubicaciones` = lo que esa skin sabe pintar. */
const DDD_SKIN_MENUS = [
    'johnsmith' => ['ubicaciones' => ['top', 'rail', 'usuario'], 'defecto' => ['principal' => 'top', 'herramientas' => 'cuenta', 'usuario' => 'usuario', 'pie' => 'footer']],
];

/** Menú superior en el resto de skins (03/12/2026, pedido por Ángel): cualquier skin sin reparto propio puede llevar la barra
 *  superior si el usuario lo elige en «Aspecto» (users.menu_lugar, clave `clasicas=top`). De fábrica no sale: sin elegirlo,
 *  menu_layout() sigue devolviendo null y el HTML es el de siempre. Solo en pantallas de ordenador (desde 1300 px, donde esas
 *  skins pintan la columna izquierda): por debajo se queda el diseño de móvil y tableta de la skin, sin tocar. Con la barra
 *  puesta, la columna izquierda, las pestañas y el muelle no se pintan en el ordenador: nada sale repetido. */
const DDD_MENU_TOP_CLASICAS = ['principal' => 'top', 'herramientas' => 'cuenta', 'usuario' => 'usuario', 'pie' => 'footer'];

/** ¿La skin en vigor es de las «clásicas» (sin reparto propio en DDD_SKIN_MENUS)? */
function menu_skin_clasica(): bool { return !isset(DDD_SKIN_MENUS[skin()]); }

/** ¿Quien mira ha elegido el menú superior para las skins clásicas? (lo guarda «Aspecto» en users.menu_lugar) */
function menu_top_clasicas_elegido(): bool { return (menu_lugar_pref()['clasicas'] ?? '') === 'top'; }

/** ¿La página lleva el menú superior? Entonces la barra solo vale en el ordenador, en todas las skins (03/12/2026, pedido por
 *  Ángel: «la versión mobile mantiene el menú superior»; hasta la v331 «John Smith's Special» la llevaba también en el móvil).
 *  La página trae la barra y, además, la cabecera, las pestañas y el muelle de siempre, y app/menu-pc.js pone data-menu="top"
 *  en <html> cuando la ventana llega a menu_top_pc_desde() px. Por debajo, el diseño de móvil y tableta de la skin. */
function menu_top_solo_pc(): bool { $l = menu_layout(); return $l !== null && ($l['principal'] ?? '') === 'top'; }

/** Ancho de ventana desde el que se enseña la barra: 1300 px en las skins clásicas (donde pintan la columna izquierda, a la que
 *  la barra sustituye) y 1000 px en las de reparto propio, que desde ahí tienen sus dos columnas; por debajo el contenido es una
 *  columna de 600 px y una barra con ocho piezas no se ajusta a esa caja. */
function menu_top_pc_desde(): int { return menu_skin_clasica() ? 1300 : 1000; }

/** Piezas de cada menú lógico, en el orden de Deltha (las que no estén en el catálogo se ignoran).
 *  `usuario` = el desplegable del icono de la cuenta (26/11/2026): esto es lo que sale marcado de fábrica; el resto
 *  de piezas de ese menú (avisos, ajustes, administración) están en el catálogo y se pueden marcar desde el editor de «Aspecto».
 *  «Ajustes» (/plantilla) solo de fábrica para quien no tiene cuenta: con cuenta, la skin, el tema y el idioma están en el
 *  perfil (pestaña «Aspecto»), y tenerlo también aquí era un enlace de más (27/11/2026). */
function menu_grupos(): array {
    return [
        'principal'    => ['portada', 'medios', 'substacks', 'canales', 'agregadores', 'radar', 'foros', 'chat', 'publicar'],
        'herramientas' => array_merge(['temas', 'comunidades', 'usuarios', 'procesos', 'estadisticas', 'analitica', 'mensajes', 'misfuentes', 'fuentes'], user() ? [] : ['ajustes']),
        'usuario'      => ['cuenta_perfil', 'cuenta_avisos', 'cuenta_moderacion', 'cuenta_admin', 'cuenta_salir'],
        'pie'          => [],
    ];
}

/** ¿Ese menú puede ir en esa ubicación? */
function menu_zona_valida(string $menu, string $zona): bool {
    $ok = [
        'principal'    => ['top', 'rail'],
        'herramientas' => ['rail', 'cuenta', 'bottom'],
        'usuario'      => ['usuario'],
        'pie'          => ['footer', 'bottom'],
    ];
    return in_array($zona, $ok[$menu] ?? [], true);
}

/** Lo elegido por el usuario en users.menu_lugar ('principal=top,herramientas=cuenta'), sin validar. */
function menu_lugar_pref(): array {
    static $p = null;
    if ($p !== null) return $p;
    $p = []; $u = user();
    if (!$u) return $p;
    try {
        $st = $GLOBALS['pdo']->prepare("SELECT menu_lugar FROM users WHERE user_id = ?");
        $st->execute([(int)$u['user_id']]);
        $v = (string)$st->fetchColumn();
    } catch (Throwable $e) { return $p; }   // migra-218 sin aplicar
    foreach (explode(',', $v) as $x) {
        [$m, $z] = array_pad(explode('=', trim($x), 2), 2, '');
        if ($m !== '' && $z !== '') $p[$m] = $z;
    }
    return $p;
}

/** Separadores de menú (28/11/2026): filas más en `user_menu` con claves `sep1`, `sep2`, `sep3`… **sin tope**, sin pieza en
 *  el catálogo. Se añaden y se quitan desde el editor y se pintan como una raya: horizontal en la columna y en los
 *  desplegables, vertical en la barra superior. La clave es `sep` + número (el número libre se calcula al añadir), así que
 *  cada separador es único en `user_menu` sin necesidad de una columna de identidad. */
function menu_es_sep(string $k): bool { return (bool)preg_match('/^sep[1-9][0-9]{0,5}$/', $k); }

/** Clave libre para un separador nuevo: la siguiente a la más alta que haya. */
function menu_sep_libre(array $claves): string {
    $max = 0;
    foreach ($claves as $c) if (preg_match('/^sep([1-9][0-9]{0,5})$/', (string)$c, $m)) $max = max($max, (int)$m[1]);
    return 'sep' . ($max + 1);
}

/** ¿Se puede mover entre menús? Las pestañas, Publicar, los bloques de fuentes, el buscador, las piezas del menú de la cuenta,
 *  y los separadores, sí; los desplegables de ajustes (skin, aspecto, idioma…) se quedan en la vista lateral. */
function menu_pieza_ubicable(string $k): bool {
    if (menu_es_sep($k)) return true;
    $p = menu_piezas()[$k] ?? null;
    return $p !== null && in_array($p['tipo'], ['tab', 'publicar', 'medios', 'cuenta', 'form'], true);
}

/** ¿Ese menú pinta esa pieza en la barra superior? Sirve para callar el elemento fijo equivalente: el buscador de la barra.
 *  Cuenta las tres zonas de barra: `top` (la tira de enlaces del menú principal), `cuenta` y `usuario` (los desplegables).
 *  Si la pieza está en un menú que va a la columna o al pie, aquí no cuenta: allí no hay barra (27/11/2026). */
function menu_pieza_en_barra(string $k): bool {
    $lay = menu_layout();
    if ($lay === null) return false;
    foreach ($lay as $m => $z) {
        if (!in_array($z, ['top', 'cuenta', 'usuario'], true)) continue;
        if (!empty(menu_claves($m)[$k])) return true;
    }
    return false;
}

/** ¿Se puede mover pero no ocultar? (27/11/2026) Las que son la única salida a una página: hoy «Perfil», porque en la
 *  barra superior el icono de la cuenta es el desplegable y no un enlace, así que sin ella no habría forma de llegar a
 *  /perfil. El editor pinta la casilla bloqueada y «Guardar» la fuerza aunque llegue desmarcada. */
function menu_pieza_fija(string $k): bool { return !empty(menu_piezas()[$k]['fijo']); }

/** ¿Puede esta cuenta personalizar los menús? Misma regla que las cajas de la derecha, con su propio umbral
 *  (config.menu_user_aura; si no está, el de las cajas). Moderadores y admin, siempre. */
function menu_user_can(?array $u = null): bool {
    $u = $u ?? user();
    if (!$u) return false;
    if (user_is_mod($u)) return true;
    $min = (float)cfg('menu_user_aura', cfg('side_user_aura', 10));
    return $min > 0 && (float)($u['aura'] ?? 0) >= $min;
}

/** Filas guardadas de un menú: [clave => visible] en orden, o null si no hay (o no puede). */
function menu_user_rows(string $menu): ?array {
    static $c = [];
    if (array_key_exists($menu, $c)) return $c[$menu];
    $c[$menu] = null;
    $u = user();
    if (!$u || !menu_user_can($u)) return null;
    try {
        $st = $GLOBALS['pdo']->prepare("SELECT clave, visible FROM user_menu WHERE user_id = ? AND menu = ? ORDER BY orden, clave");
        $st->execute([(int)$u['user_id'], $menu]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) { return null; }   // migra-218 sin aplicar
    if (!$rows) return null;
    $out = [];
    foreach ($rows as $r) $out[(string)$r['clave']] = (int)$r['visible'] === 1;
    return $c[$menu] = $out;
}

/** Reparto efectivo de quien mira, o null si esta skin va por el camino de siempre. */function menu_layout(): ?array {
    static $l = false;
    if ($l !== false) return $l;
    $l = null;
    if ((string)cfg('menu_nuevo', '1') !== '1') return $l;   // interruptor: apagado = como siempre
    $skin = skin();
    if (!isset(DDD_SKIN_MENUS[$skin])) return $l = menu_top_clasicas_elegido() ? DDD_MENU_TOP_CLASICAS : null;   // skins clásicas: solo si lo ha elegido
    $cfg = DDD_SKIN_MENUS[$skin];
    $lay = $cfg['defecto'] ?? [];
    foreach (menu_lugar_pref() as $m => $z) {
        if (!in_array($z, $cfg['ubicaciones'] ?? [], true)) continue;
        if (!menu_zona_valida($m, $z)) continue;
        $lay[$m] = $z;
    }
    return $l = $lay;
}

/** Cuántas cosas anuncia una pieza de menú (28/11/2026). Sirve para la burbuja de la propia pieza y, sumando, para la del
 *  menú de la cuenta. 0 = nada que anunciar. */
function menu_pieza_num(string $k): int {
    if (!user()) return 0;
    if ($k === 'cuenta_avisos') { require_once __DIR__ . '/avisos.php'; return avisos_unread(); }
    if ($k === 'mensajes') return unread_msgs();
    if ($k === 'cuenta_moderacion') { require_once __DIR__ . '/moderacion.php'; return mod_pendientes_total(); }
    return 0;
}

/** Suma de las burbujas que hay **dentro** del menú de la cuenta, para anunciarlas en la ficha del avatar (28/11/2026). Solo
 *  cuenta las piezas a la vista (`ver`), así que si una está desmarcada no suma. */
function menu_cuenta_pend(): int {
    if (!user()) return 0;
    $n = 0;
    foreach (menu_claves('usuario') as $k => $ver) if ($ver) $n += menu_pieza_num((string)$k);
    return $n;
}

/** Burbuja del menú de la cuenta: una campana con la suma de lo que lleva dentro (28/11/2026). Sin nada, no se pinta. */
function menu_cuenta_badge(): string {
    $n = menu_cuenta_pend();
    if ($n <= 0) return '';
    return "<i class=\"badge badge-cuenta\" title=\"" . h(t('%d sin leer', $n)) . "\">" . icon('bell') . ($n > 99 ? '99+' : $n) . "</i>";
}

/** Cuenta de lo que está pendiente, detrás del rótulo de una pieza del menú (28/11/2026). Hoy «Moderación» y «Avisos», con
 *  la suma de mod_pendientes() y los avisos sin leer. Sin nada pendiente no se pinta nada. Dentro de un menú
 *  (desplegable, columna) va como **burbuja** con el número, igual que los avisos y los mensajes; en el pie de texto de las
 *  skins clásicas (`menu_barra_links()`) va **entre paréntesis**, que es como se leía siempre ahí (19:20). */
function menu_pieza_pend(string $k, bool $badge = true): string {
    $n = menu_pieza_num($k);
    if ($n <= 0) return '';
    $num = $n > 99 ? '99+' : (string)$n;
    $title = h($k === 'cuenta_moderacion' ? t('%d pendientes de moderar', $n) : t('%d sin leer', $n));
    return $badge ? "<i class=\"badge\" title=\"$title\">$num</i>" : " <span class=\"modpend\" title=\"$title\">($num)</span>";
}

/** ¿Ese enlace de un menú es la página que se está viendo? Compara la ruta y, si el enlace lleva parámetros (`?tab=aspecto`),
 *  también esos, para que «Aspecto» no se marque estando en «Mi perfil» (01/12/2026). */
function menu_href_on(string $href): bool {
    $h = parse_url($href);
    $ruta = rtrim((string)($h['path'] ?? '/'), '/');
    if ($ruta === '') $ruta = '/';
    $aqui = rtrim((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
    if ($ruta !== ($aqui === '' ? '/' : $aqui)) return false;
    parse_str((string)($h['query'] ?? ''), $q);
    foreach ($q as $k => $v) if ((string)($_GET[$k] ?? '') !== (string)$v) return false;
    return true;
}

/** Enlaces de moderación, administración y salida de las skins **sin menús** (28/11/2026): antes iban en la ficha de /perfil,
 *  que ahora se queda con «ver perfil público» y «mi contenido», así que pasan al pie de la barra lateral —el único sitio
 *  que pintan las 42 skins clásicas y donde cada una ya tiene estilos—. Con menús (johnsmith) son piezas del menú de la
 *  cuenta y esto no pinta nada: ese menú sale en el desplegable de la barra superior o, si el menú va en la columna, al final
 *  de la columna (`rail()`), así que nunca se queda sin salida. */
function menu_barra_links(bool $siempre = false): string {   // $siempre: también con menús; lo pide la ficha de /perfil para el móvil, donde la barra superior no sale (03/12/2026)
    if ((!$siempre && menu_layout() !== null) || !user()) return '';
    $o = '';
    if (user_is_mod(user())) $o .= ' · <a href="/moderacion">' . t('moderación') . menu_pieza_pend('cuenta_moderacion', false) . '</a>';
    if (is_admin())          $o .= ' · <a href="/admin">admin</a>';
    return $o . ' · <a href="/salir">' . t('salir') . '</a>';
}

/** Pestañas de contenido, en una sola definición para las cuatro zonas (tabs-top, rail-top, tabs-bottom,
 *  rail-bottom): clave => [href, rótulo, icono, zonas, rótulo en el rail].
 *  El orden es el de siempre en cada zona; las condiciones (features y sesión) se evalúan aquí. */
function menu_tabs(): array {
    static $t = null;
    if ($t !== null) return $t;
    $t = [
        // En móvil y tablet (tabs-top) las portadas y los agregadores ya no son pestañas (03/12/2026): hay una sola, «Portada»,
        // con las tres portadas mezcladas, y Medios, Substacks, Canales y Agregadores van en la franja de debajo (portadas_sub()).
        'medios'       => ['/?portada=medios', t('Medios'), 'news', ['rail-top']],
        'substacks'    => ['/?portada=substacks', t('Substacks'), 'letter', ['rail-top']],
        'canales'      => ['/?portada=canales', t('Canales'), 'play', ['rail-top']],
        'agregadores'  => ['/agregadores', t('Agregadores'), 'agg', ['rail-top']],   // 02/12/2026: lista de agregadores con el esquema de /foros
        'favoritos'    => ['/favoritos', t('Favoritos'), 'fav', ['tabs-top']],   // solo en móvil (03/12/2026): la quinta pestaña, para que «Portada» quede en el centro con dos a cada lado; sin sesión lleva a /login
        'radar'        => ['/radar', t('Radar'), 'radar', ['tabs-top', 'rail-top']],
        'portada'      => ['/?portada=' . DDD_PORTADA_MEZCLA, t('Portada'), 'news', ['tabs-top', 'rail-top']],   // en móvil va en el centro, con Radar a su izquierda; en escritorio (19/12/2026) encabeza la columna, con Medios, Substacks, Canales y Agregadores colgando de ella
        'foros'        => ['/foros', t('Foros'), 'art', ['tabs-top', 'rail-top']],   // antes «Originales» (migra-159): dentro, una pestaña por foro
        'chat'         => ['/chat', t('Chat'), 'chat', ['tabs-top', 'rail-top'], t('Chat / Ayuda')],
        'temas'        => ['/temas', t('Temas'), 'tag', ['rail-bottom']],            // solo en el rail (01/10): en modo sin distracciones no hay columna derecha, que era donde se veian temas y comunidades
        'comunidades'  => ['/comunidades', t('Comunidades'), 'comm', ['rail-bottom']],   // en movil ya estan en la franja nav.tabs-fuentes
        'usuarios'     => ['/usuarios', t('Usuarios'), 'users', ['tabs-bottom', 'rail-bottom']],
        'plantilla'    => ['/plantilla', t('Skin'), 'skin', ['tabs-bottom']],   // solo en el muelle (movil): el rail ya tiene su desplegable
        'procesos'     => ['/procesos', t('Procesos'), 'proc', ['tabs-bottom', 'rail-bottom']],
        'estadisticas' => ['/estadisticas', t('Estadísticas'), 'stats', ['tabs-bottom', 'rail-bottom']],
        'analitica'    => ['/analitica', t('Analítica'), 'stats', ['rail-bottom']],   // solo registrados y solo en el rail (en movil, desde Estadisticas)
        'mensajes'     => ['/mensajes', t('Mensajes'), 'msg', ['tabs-bottom', 'rail-bottom']],
    ];
    if (!portada_canales_on()) unset($t['canales']);
    // los agregadores son para quien llega a fuentes_nivel_aura (mods y admin siempre) y con sources_agregadores encendido
    // (02/12/2026): fuera del menú, la página no existe. Se carga aquí porque menu_tabs() se llama antes que nav_fuentes().
    require_once __DIR__ . '/fuentes.php';
    if (!fuente_kind_visible('agregador')) unset($t['agregadores']);
    if ((string)cfg('chat_enabled', '1') !== '1') unset($t['chat']);
    if (!(user() && ana_on())) unset($t['analitica']);
    return $t;
}

/** Adónde lleva la pieza de las fuentes propias, y cómo se llama (28/11/2026). Con sesión es **«Mi contenido»**
 *  (`/mi-contenido`, lo que publican tus fuentes y comunidades); sin cuenta sigue siendo «Mis fuentes» (`/mis-fuentes`), que
 *  es el catálogo con el filtro de idiomas: sin perfil es la única forma de filtrarlo, así que a los anónimos no se les toca. */
function mis_fuentes_url(): string { return user() ? '/mi-contenido' : '/mis-fuentes'; }
function mis_fuentes_label(): string { return user() ? t('Mi selección') : t('Mis fuentes'); }
function mis_fuentes_title(): string { return user() ? t('lo que publican las fuentes, comunidades y foros que sigues') : t('lo último de las fuentes que sigues'); }

/** Piezas del menú, en el orden en que las declara Deltha:
 *  clave => [tipo, rótulo, grupo del rail, zonas admitidas, datos de pintado].
 *  tipo: tab (pestaña con enlace y burbuja) | publicar | dd (desplegable) | medios (bloque de fuentes) |
 *  cuenta (enlace del menú del icono de usuario, 26/11/2026). */
function menu_piezas(): array {
    global $pdo;
    static $p = null;
    if ($p !== null) return $p;

    $p = [];
    foreach (nav_tabs_def('rail-top') as $k => $d) {
        $p[$k] = ['tipo' => 'tab', 'label' => $d[1], 'grupo' => 'top', 'zonas' => ['rail', 'top'], 'def' => $d];
    }
    // (20/10/2026) bajo las pestañas de contenido, a la vista sin bajar
    $p['publicar'] = ['tipo' => 'publicar', 'label' => t('Publicar'), 'grupo' => '', 'zonas' => ['rail', 'top', 'bottom'], 'fijo' => true];
    foreach (nav_tabs_def('rail-bottom') as $k => $d) {
        $p[$k] = ['tipo' => 'tab', 'label' => $d[1], 'grupo' => 'bottom', 'zonas' => ['rail', 'top', 'bottom'], 'def' => $d];
    }
    foreach (['skin' => t('Skin'), 'aspecto' => t('Aspecto'), 'idioma' => t('Idioma')] as $k => $n) {   // «aspecto» lleva dentro tema, sin distracciones, modo hacker y menú superior (03/12/2026)
        $p[$k] = ['tipo' => 'dd', 'label' => $n, 'grupo' => '', 'zonas' => ['rail', 'top']];
    }
    require_once __DIR__ . '/fuentes.php';
    if (fuentes_on() && fuentes_tipos($pdo)) {
        $p['misfuentes'] = ['tipo' => 'medios', 'label' => mis_fuentes_label(), 'grupo' => '', 'zonas' => ['rail', 'top'], 'solo' => 'mis'];
        $p['fuentes'] = ['tipo' => 'medios', 'label' => t('Todas las fuentes'), 'grupo' => '', 'zonas' => ['rail', 'top'], 'solo' => 'todas'];
    }
    // El buscador como pieza (27/11/2026): opcional y oculto de fábrica. Se marca en el editor y se coloca donde se quiera
    // dentro de un menú desplegable (herramientas o cuenta); al estar visible ahí, el buscador fijo de la barra desaparece.
    // Con menús propios también vale para la columna (`rail`), y entonces se calla el buscador fijo del rail (28/11/2026).
    if (buscar_on()) $p['buscar'] = ['tipo' => 'form', 'label' => t('Buscar'), 'grupo' => '', 'zonas' => array_merge(['cuenta', 'usuario'], menu_layout() !== null ? ['rail'] : []), 'menu' => 'herramientas', 'icon' => 'search'];
    // «Ajustes» (/plantilla): era un enlace fijo al final del desplegable de herramientas. Sigue siendo la página donde
    // alguien **sin cuenta** elige skin, tema e idioma, así que se queda como pieza para quien no ha entrado; con cuenta
    // sobra, porque todo eso está en el perfil (27/11/2026).
    if (!user()) $p['ajustes'] = ['tipo' => 'cuenta', 'label' => t('Ajustes'), 'grupo' => '', 'zonas' => ['cuenta', 'top', 'bottom'], 'href' => '/plantilla', 'icon' => 'skin'];
    // menú de la cuenta (26/11/2026): lo que sale al pulsar el icono del usuario. Las claves llevan el prefijo `cuenta_`
    // porque son únicas en toda la tabla (hay piezas con el mismo nombre en otros menús, p. ej. «mensajes» en el rail).
    // `menu` marca que la pieza es de ese menú; por defecto solo se ven las de menu_grupos()['usuario'].
    // Sin «Mensajes»: era la misma página que la pieza `mensajes` del menú de herramientas, y con el reparto de la skin JSS
    // (herramientas dentro del desplegable de la cuenta) salía dos veces en la misma lista (27/11/2026).
    $u0 = user();
    // Sin «Barra lateral y menús» (/mi-columna): el editor está dentro de la pestaña «Aspecto» del perfil, así que la pieza
    // era una salida de más (28/11/2026, pedido por Ángel).
    $cuenta = [
        'cuenta_perfil'      => [t('Perfil'), 'user', '/perfil'],
        'cuenta_aspecto'     => [t('Aspecto'), 'theme', '/perfil?tab=aspecto'],
        'cuenta_avisos'      => [t('Avisos'), 'bell', '/avisos'],
        'cuenta_moderacion'  => [t('Moderación'), 'shield', '/moderacion'],
        'cuenta_admin'       => [t('Administración'), 'shield', '/admin'],
        'cuenta_salir'       => [t('Desconectar'), 'out', '/salir'],
    ];
    if (!avisos_on()) unset($cuenta['cuenta_avisos']);
    // moderación y administración (27/11/2026): eran dos enlaces fijos en /perfil; ahora son piezas y cada uno ve la suya
    if (!user_is_mod($u0)) unset($cuenta['cuenta_moderacion']);
    if (($u0['level'] ?? '') !== 'admin') unset($cuenta['cuenta_admin']);
    $fijas = ['cuenta_perfil', 'cuenta_moderacion', 'cuenta_admin', 'cuenta_salir'];   // se pueden mover, no ocultar
    foreach ($cuenta as $k => [$lbl, $ic, $href]) {
        // moderación y administración se pueden llevar a la barra, al desplegable o al pie desde el editor; «Avisos» y
        // «Aspecto» además a la columna (28/11/2026 y 01/12/2026); el resto, solo al menú del icono.
        $zonas = in_array($k, ['cuenta_moderacion', 'cuenta_admin'], true) ? ['usuario', 'cuenta', 'top', 'bottom']
               : (in_array($k, ['cuenta_avisos', 'cuenta_aspecto'], true) ? ['usuario', 'top', 'rail'] : ['usuario']);
        $top = in_array($k, ['cuenta_avisos', 'cuenta_aspecto'], true);   // en la columna van dentro del <nav>, como las pestañas
        $p[$k] = ['tipo' => 'cuenta', 'label' => $lbl, 'grupo' => $top ? 'top' : '', 'zonas' => $zonas, 'menu' => 'usuario', 'href' => $href, 'icon' => $ic, 'fijo' => in_array($k, $fijas, true)];
    }
    return $p;
}

/** Pinta una pieza en el rail. Replica exactamente el HTML de rail_piezas() de antes del catálogo. */
function menu_rail_pieza(string $k, array $d, string $tab): void {
    // Con menús propios la columna no lleva los desplegables de ajustes (Skin, Aspecto, Sin distracciones, Modo hacker,
    // Idioma): en la barra superior no existen y sus ajustes están en el perfil («Aspecto» y «Lectura») y en /plantilla
    // (28/11/2026). Las 42 skins clásicas no tienen reparto propio y siguen con los suyos.
    if ($d['tipo'] === 'dd' && menu_layout() !== null) return;
    if (menu_es_sep($k)) { echo '<span class="menu-sep" aria-hidden="true"></span>'; return; }   // raya horizontal: la columna es una lista
    switch ($d['tipo']) {
        case 'tab':
            echo nav_tab_a($k, $d['def'], $tab, !empty($GLOBALS['DDD_RAIL_SUB']) ? 'sub' : '');   // «sub»: Medios, Substacks, Canales y Agregadores bajo «Portada» (19/12/2026)
            break;
        case 'publicar':
            echo "<a class=\"pub\" href=\"/enviar\">" . icon('plus') . "<span>" . t('Publicar') . "</span></a>";
            break;
        case 'dd':
            rail_dd_pieza($k);
            break;
        case 'medios':
            // Con menús personalizados la pieza es un enlace suelto, como en la barra superior: sin la lista de fuentes de
            // debajo, que las otras zonas no tienen (28/11/2026). Las 42 skins clásicas siguen con su bloque de siempre.
            rail_medios($d['solo'], menu_layout() === null);
            break;
        case 'form':   // buscador en la columna (28/11/2026): mismo marcado que el buscador fijo, para heredar sus estilos
            echo "<form class=\"rail-search\" action=\"/buscar\" method=\"get\" role=\"search\"><input type=\"search\" name=\"q\" placeholder=\"" . t('Buscar') . "\" aria-label=\"" . t('Buscar') . "\" maxlength=\"80\"><button type=\"submit\" aria-label=\"" . t('Buscar') . "\">" . icon('search') . "</button></form>";
            break;
        case 'cuenta':   // enlace del menú de la cuenta puesto en la columna (avisos, 28/11/2026): como en el desplegable
            // va con grupo «top» en el catálogo, así el rail lo envuelve en su <nav> y hereda los estilos de cada skin
            echo "<a href=\"" . h($d['href']) . "\"" . (menu_href_on($d['href']) ? ' class="on"' : '') . ">" . icon($d['icon']) . "<span>" . h($d['label']) . "</span>" . menu_pieza_pend($k) . "</a>";
            break;
    }
}
