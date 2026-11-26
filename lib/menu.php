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

/** Pestañas de contenido, en una sola definición para las cuatro zonas (tabs-top, rail-top, tabs-bottom,
 *  rail-bottom): clave => [href, rótulo, icono, zonas, rótulo en el rail].
 *  El orden es el de siempre en cada zona; las condiciones (features y sesión) se evalúan aquí. */
function menu_tabs(): array {
    static $t = null;
    if ($t !== null) return $t;
    $t = [
        'medios'       => ['/?portada=medios', t('Medios'), 'news', ['tabs-top', 'rail-top']],
        'substacks'    => ['/?portada=substacks', t('Substacks'), 'letter', ['tabs-top', 'rail-top']],
        'canales'      => ['/?portada=canales', t('Canales'), 'play', ['tabs-top', 'rail-top']],
        'radar'        => ['/radar', t('Radar'), 'radar', ['tabs-top', 'rail-top']],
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
    if ((string)cfg('chat_enabled', '1') !== '1') unset($t['chat']);
    if (!(user() && ana_on())) unset($t['analitica']);
    return $t;
}

/** Piezas del menú, en el orden en que las declara Deltha:
 *  clave => [tipo, rótulo, grupo del rail, zonas admitidas, datos de pintado].
 *  tipo: tab (pestaña con enlace y burbuja) | publicar | dd (desplegable) | medios (bloque de fuentes). */
function menu_piezas(): array {
    global $pdo;
    static $p = null;
    if ($p !== null) return $p;

    $p = [];
    foreach (nav_tabs_def('rail-top') as $k => $d) {
        $p[$k] = ['tipo' => 'tab', 'label' => $d[1], 'grupo' => 'top', 'zonas' => ['rail', 'top'], 'def' => $d];
    }
    // (20/10/2026) bajo las pestañas de contenido, a la vista sin bajar
    $p['publicar'] = ['tipo' => 'publicar', 'label' => t('Publicar'), 'grupo' => '', 'zonas' => ['rail', 'top', 'bottom']];
    foreach (nav_tabs_def('rail-bottom') as $k => $d) {
        $p[$k] = ['tipo' => 'tab', 'label' => $d[1], 'grupo' => 'bottom', 'zonas' => ['rail', 'top', 'bottom'], 'def' => $d];
    }
    foreach (['skin' => t('Skin'), 'aspecto' => t('Aspecto'), 'foco' => t('Sin distracciones'), 'hacker' => t('Modo hacker'), 'idioma' => t('Idioma')] as $k => $n) {
        $p[$k] = ['tipo' => 'dd', 'label' => $n, 'grupo' => '', 'zonas' => ['rail', 'top']];
    }
    require_once __DIR__ . '/fuentes.php';
    if (fuentes_on() && fuentes_tipos($pdo)) {
        $p['misfuentes'] = ['tipo' => 'medios', 'label' => t('Mis fuentes'), 'grupo' => '', 'zonas' => ['rail', 'top'], 'solo' => 'mis'];
        $p['fuentes'] = ['tipo' => 'medios', 'label' => t('Todas las fuentes'), 'grupo' => '', 'zonas' => ['rail', 'top'], 'solo' => 'todas'];
    }
    return $p;
}

/** Pinta una pieza en el rail. Replica exactamente el HTML de rail_piezas() de antes del catálogo. */
function menu_rail_pieza(string $k, array $d, string $tab): void {
    switch ($d['tipo']) {
        case 'tab':
            echo nav_tab_a($k, $d['def'], $tab);
            break;
        case 'publicar':
            echo "<a class=\"pub\" href=\"/enviar\">" . icon('plus') . "<span>" . t('Publicar') . "</span></a>";
            break;
        case 'dd':
            rail_dd_pieza($k);
            break;
        case 'medios':
            rail_medios($d['solo']);
            break;
    }
}
