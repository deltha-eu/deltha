<?php
/** lib/editor-lateral.php — el editor de «Barra lateral y menús», sacado de /mi-columna para poder enseñarlo también dentro de
 *  la pestaña «Aspecto» del perfil (27/11/2026) sin cargar otra página, que es hoy el único sitio donde se pinta (la página
 *  /mi-columna se retiró el 02/12/2026 y redirige allí). Guarda en users.side_order (cajas de la derecha), en user_menu
 *  (piezas de los menús, migra-218) y en users.rail_order (menú de la izquierda, migra-213). Los campos van dentro del único
 *  formulario de la pestaña: aquí no se pintan formularios ni botones de guardar, solo los campos.
 *  $volver = a dónde vuelven los POST, con ?ok=N y su ancla: '/perfil?tab=aspecto'. */
declare(strict_types=1);

require_once __DIR__ . '/lateral.php';

/** ¿Puede esta cuenta personalizar las cajas y los menús? Misma regla que las cajas de la derecha. */
function editor_lateral_puede(?array $u = null): bool { return side_user_can($u ?? user()); }

/** Una URL de vuelta con un parámetro más, con ? o con & según ya los tenga. */
function editor_lateral_url(string $volver, string $extra): string {
    return $volver . (str_contains($volver, '?') ? '&' : '?') . $extra;
}

/** ¿Menús personalizables (migra-218) o el menú de la izquierda de migra-213? Los menús propios solo existen donde la
 *  skin declara posiciones (`DDD_SKIN_MENUS`) y el interruptor está encendido; en las demás skins se sigue editando el
 *  menú de la izquierda de siempre. Sin esto, con el interruptor de fábrica encendido, 42 skins se quedaban sin editor
 *  (02/12/2026). */
function editor_lateral_menus(): bool { return (string)cfg('menu_nuevo', '1') === '1' && menu_layout() !== null; }

/** Guarda las cajas de la derecha (users.side_order): w[] en el orden del DOM y on[k] las marcadas. */
function editor_lateral_guardar_cajas(): void {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return;
    $mods = side_modules();   // las cajas que se pueden marcar
    // orden que llega del formulario + lo que falte, por si el HTML venía incompleto
    $orden = [];
    foreach ((array)($_POST['w'] ?? []) as $k) { $k = (string)$k; if (isset($mods[$k]) && !in_array($k, $orden, true)) $orden[] = $k; }
    foreach ($mods as $k => $m) if (!in_array($k, $orden, true)) $orden[] = $k;
    // ↑ / ↓ sin JS: mueve una posición y guarda
    if (preg_match('/^(up|down):([a-z_]+)$/', post('mv'), $m) && isset($mods[$m[2]])) {
        $i = array_search($m[2], $orden, true); $j = $m[1] === 'up' ? $i - 1 : $i + 1;
        if ($i !== false && $j >= 0 && $j < count($orden)) { [$orden[$i], $orden[$j]] = [$orden[$j], $orden[$i]]; }
    }
    $on = array_values(array_filter($orden, fn($k) => !empty($_POST['on'][$k])));
    try { $pdo->prepare("UPDATE users SET side_order = ? WHERE user_id = ?")->execute([implode(',', $on), (int)$u['user_id']]); } catch (Throwable $e) { /* migra-179 sin aplicar */ }
}

/** Guarda el menú de la izquierda (users.rail_order, migra-213): rw[] en el orden del DOM y ron[k] las marcadas. Los campos llevan
 *  nombre propio (rw/ron, rup/rdown) para que en el «Guardar» único de la pestaña «Aspecto» no se mezclen con los de las
 *  cajas y los menús, que se envían en el mismo POST y tienen claves parecidas (27/11/2026). */
function editor_lateral_guardar_rail(): void {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return;
    $pz = rail_piezas();
    $orden = [];
    foreach ((array)($_POST['rw'] ?? []) as $k) { $k = (string)$k; if (isset($pz[$k]) && !in_array($k, $orden, true)) $orden[] = $k; }
    foreach ($pz as $k => $x) if (!in_array($k, $orden, true)) $orden[] = $k;
    if (preg_match('/^(rup|rdown):([a-z_]+)$/', post('mv'), $m) && isset($pz[$m[2]])) {
        $i = array_search($m[2], $orden, true); $j = $m[1] === 'rup' ? $i - 1 : $i + 1;
        if ($i !== false && $j >= 0 && $j < count($orden)) { [$orden[$i], $orden[$j]] = [$orden[$j], $orden[$i]]; }
    }
    $csv = implode(',', array_map(fn($k) => (!empty($_POST['ron'][$k]) || menu_pieza_fija($k) ? '' : '-') . $k, $orden));   // las fijas no se ocultan
    try { $pdo->prepare("UPDATE users SET rail_order = ? WHERE user_id = ?")->execute([$csv, (int)$u['user_id']]); } catch (Throwable $e) { /* migra-213 sin aplicar */ }
}

/** Siembra `user_menu` con lo que se ve ahora mismo, la primera vez que se toca un menú: a partir de ahí todas las
 *  piezas tienen fila y el orden no depende de los valores de fábrica (refactor 27/11/2026). */
function editor_lateral_menu_seed(int $uid): void {
    global $pdo;
    $st = $pdo->prepare("SELECT COUNT(*) FROM user_menu WHERE user_id = ?");
    $st->execute([$uid]);
    if ((int)$st->fetchColumn() > 0) return;
    $ins = $pdo->prepare("INSERT IGNORE INTO user_menu (user_id, menu, clave, orden, visible) VALUES (?,?,?,?,?)");
    foreach (['principal', 'herramientas', 'usuario'] as $m) {
        $i = 0;
        foreach (menu_claves($m) as $k => $ver) $ins->execute([$uid, $m, (string)$k, ++$i, $ver ? 1 : 0]);
    }
}

/** Filas guardadas de los tres menús del editor, ya sembradas: [menú => [claves en orden], clave => se ve]. */
function editor_lateral_menu_filas(int $uid): array {
    global $pdo;
    editor_lateral_menu_seed($uid);
    $rows = ['principal' => [], 'herramientas' => [], 'usuario' => []];
    $vis = [];
    $st = $pdo->prepare("SELECT menu, clave, visible FROM user_menu WHERE user_id = ? ORDER BY menu, orden, clave");
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!isset($rows[$r['menu']])) continue;
        $rows[$r['menu']][] = (string)$r['clave'];
        $vis[(string)$r['clave']] = (int)$r['visible'] === 1;
    }
    return [$rows, $vis];
}

/** Escribe los tres menús del usuario y su espejo en rail_order (la columna de las skins con menú). Los separadores van
 *  también en el espejo: así el rail los pinta donde toca (28/11/2026). */
function editor_lateral_menu_guarda(int $uid, array $rows, array $vis): void {
    global $pdo;
    $grupos = ['principal', 'herramientas', 'usuario'];
    $pdo->prepare("DELETE FROM user_menu WHERE user_id = ? AND menu IN (?,?,?)")->execute(array_merge([$uid], $grupos));
    $ins = $pdo->prepare("INSERT INTO user_menu (user_id, menu, clave, orden, visible) VALUES (?,?,?,?,?)");
    foreach ($grupos as $g) { $n = 0; foreach ($rows[$g] ?? [] as $c) { if (!menu_pieza_ubicable((string)$c)) continue; $ins->execute([$uid, $g, $c, ++$n, !empty($vis[$c]) ? 1 : 0]); } }   // las claves que ya no existen en el catálogo (p. ej. cuenta_ajustes) se caen al guardar
    $actual = rail_orden_actual();
    $flat = array_merge($rows['principal'] ?? [], $rows['herramientas'] ?? []);
    // solo lo que sigue existiendo: una clave retirada del catálogo no debe quedarse en el espejo (28/11/2026)
    $flat = array_values(array_filter(array_map('strval', $flat), fn($c) => menu_pieza_ubicable($c)));
    // lo que está en el menú de la cuenta no va al espejo de la columna: si no, seguía saliendo en el rail (28/11/2026)
    $enUsuario = array_flip(array_map('strval', $rows['usuario'] ?? []));
    foreach (DDD_RAIL_ORDEN as $c) if (!in_array($c, $flat, true) && !isset($enUsuario[$c])) $flat[] = $c;
    $csv = implode(',', array_map(fn($c) => (($vis[$c] ?? ($actual[$c] ?? true)) ? '' : '-') . $c, $flat));
    $pdo->prepare("UPDATE users SET rail_order = ? WHERE user_id = ?")->execute([$csv, $uid]);
}

/** Guarda los menús del editor: piezas en `mw[grupo][]` (orden de cada lista), casillas en `ver[k]` y destino en
 *  `menu[k]`; `mv` = `up|down:grupo:clave` para las flechas sin JS. Se escribe entero con editor_lateral_menu_guarda().
 *  Devuelve false solo si la transacción falló (para no decir «guardado» cuando no lo está).
 *  Vuelve el formulario con el «Guardar» de la pestaña (02/12/2026: fuera el guardado automático por piezas). */
function editor_lateral_guardar_menus(): bool {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return true;
    $grupos = ['principal', 'herramientas', 'usuario'];
    $vis = []; $rows = ['principal' => [], 'herramientas' => [], 'usuario' => []];
    foreach ($grupos as $m) {
        foreach ((array)($_POST['mw'][$m] ?? []) as $k) {
            $k = (string)$k;
            if (!menu_pieza_ubicable($k) || isset($vis[$k])) continue;   // separadores incluidos; claves retiradas del catálogo, fuera
            $d = (string)($_POST['menu'][$k] ?? $m);
            if (!in_array($d, $grupos, true)) $d = $m;
            $vis[$k] = !empty($_POST['ver'][$k]);
            if (menu_pieza_fija($k) || menu_es_sep($k)) $vis[$k] = true;   // ni las «fijas» ni los separadores se ocultan (no tienen casilla)
            $rows[$d][] = $k;
        }
    }
    if (preg_match('/^(up|down):(principal|herramientas|usuario):([a-z0-9_]+)$/', post('mv'), $mm)) {
        $i = array_search($mm[3], $rows[$mm[2]], true);
        $j = $mm[1] === 'up' ? (int)$i - 1 : (int)$i + 1;
        if ($i !== false && $j >= 0 && $j < count($rows[$mm[2]])) { [$rows[$mm[2]][$i], $rows[$mm[2]][$j]] = [$rows[$mm[2]][$j], $rows[$mm[2]][$i]]; }
    }
    try {
        $pdo->beginTransaction();
        editor_lateral_menu_guarda((int)$u['user_id'], $rows, $vis);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return false;
    }
}

/** «Colocación del menú» (columna o barra): va con el guardado de la pestaña, no con las piezas.
 *  users.menu_lugar guarda dos cosas: el reparto de las skins con menús propios (principal=…, herramientas=…, pie=…) y, desde
 *  el 03/12/2026, `clasicas=top|rail`, lo elegido para el resto de skins. Cada una se escribe sin pisar la otra. El campo
 *  oculto `lugar_de` dice para cuál era el formulario: así, si en el mismo «Guardar» se cambia de skin, lo elegido no salta
 *  de un tipo de skin al otro. */
function editor_lateral_guardar_lugar(): void {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return;
    $lugar = (string)post('lugar');
    if ($lugar !== 'top' && $lugar !== 'rail') return;
    $de = (string)post('lugar_de');
    $pref = menu_lugar_pref();
    $clasicas = (string)($pref['clasicas'] ?? '');
    unset($pref['clasicas']);
    if ($de === 'clasicas') $clasicas = $lugar;
    else $pref = $lugar === 'top' ? ['principal' => 'top', 'herramientas' => 'cuenta', 'pie' => 'footer'] : ['principal' => 'rail', 'herramientas' => 'rail', 'pie' => 'footer'];
    $x = [];
    foreach ($pref as $m => $z) $x[] = $m . '=' . $z;
    if ($clasicas === 'top') $x[] = 'clasicas=top';   // «rail» es lo de fábrica: no hace falta guardarlo
    try { $pdo->prepare("UPDATE users SET menu_lugar = ? WHERE user_id = ?")->execute([$x ? implode(',', $x) : null, (int)$u['user_id']]); } catch (Throwable $e) {}
}

/** Enciende o apaga el menú superior de las skins clásicas (`clasicas=top` en users.menu_lugar) sin tocar el reparto de las
 *  skins con menús propios. Lo llama /cambiar-skin?ms=1|0 desde el interruptor «Menú superior» de «Aspecto». */
function editor_lateral_top_clasicas(bool $on): void {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u) || (string)cfg('menu_nuevo', '1') !== '1') return;
    $pref = menu_lugar_pref();
    unset($pref['clasicas']);
    $x = [];
    foreach ($pref as $m => $z) $x[] = $m . '=' . $z;
    if ($on) $x[] = 'clasicas=top';
    try { $pdo->prepare("UPDATE users SET menu_lugar = ? WHERE user_id = ?")->execute([$x ? implode(',', $x) : null, (int)$u['user_id']]); } catch (Throwable $e) {}
}

/** El interruptor «Menú superior» de la pestaña «Aspecto», a la vista y no dentro de un desplegable (03/12/2026: dentro de
 *  «Menú de la izquierda» no se encontraba). Solo en las skins sin reparto propio; se cambia al pulsar, como el tema o el
 *  modo hacker, y vale para todas esas skins. */
function editor_lateral_top_interruptor(): void {
    if (!editor_lateral_puede() || (string)cfg('menu_nuevo', '1') !== '1' || !menu_skin_clasica()) return;
    $on = menu_top_clasicas_elegido();
    echo '<label id="menu-superior">' . t('Menú superior') . '</label>'
       . '<small class="hint">' . t('La barra superior solo se ve en pantallas de ordenador y sustituye a la columna izquierda. En el móvil y la tableta todo sigue igual.') . '</small>'
       . '<p class="prefseg">';
    foreach ([['1', t('Activo')], ['0', t('Apagado')]] as [$v, $lbl]) {
        echo ($v === '1') === $on ? '<b>' . h($lbl) . '</b>' : '<a href="/cambiar-skin?ms=' . $v . '">' . h($lbl) . '</a>';
    }
    echo '</p>';
}

/** Las pastillas «Columna izquierda / Barra superior» de la pestaña «Aspecto». $de = 'clasicas' en las skins sin reparto
 *  propio (apagado de fábrica, solo en el ordenador) o 'propia' en las que lo declaran en DDD_SKIN_MENUS. */
function editor_lateral_lugar_pastillas(string $lugar, string $de): void {
    echo "<label>" . t('Colocación del menú') . "</label><div class=\"prefpick\"><input type=\"hidden\" name=\"lugar_de\" value=\"" . $de . "\">";
    foreach (['rail' => t('Columna izquierda'), 'top' => t('Barra superior')] as $v => $lbl) {
        echo '<label><input type="radio" name="lugar" value="' . $v . '"' . ($lugar === $v ? ' checked' : '') . '><span>' . h($lbl) . '</span></label>';
    }
    // la barra va solo en el ordenador en todas las skins (v332): la pista es la misma que en el interruptor «Menú superior»
    echo "</div><small class=\"hint\">" . t('La barra superior solo se ve en pantallas de ordenador y sustituye a la columna izquierda. En el móvil y la tableta todo sigue igual.') . "</small>";
}

/** «Volver al orden de Deltha» de lo que se pida: 'cajas', 'rail' o 'menus'. Vuelve a $volver con su aviso. */
function editor_lateral_restablecer(string $que, string $volver): void {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return;
    if ($que === 'cajas') {
        try { $pdo->prepare("UPDATE users SET side_order = NULL WHERE user_id = ?")->execute([(int)$u['user_id']]); } catch (Throwable $e) {}
        redirect(editor_lateral_url($volver, 'ok=2'));
    }
    if ($que === 'rail') {
        try { $pdo->prepare("UPDATE users SET rail_order = NULL WHERE user_id = ?")->execute([(int)$u['user_id']]); } catch (Throwable $e) {}
        redirect(editor_lateral_url($volver, 'ok=4#menu'));
    }
    if ($que === 'menus') {
        try {
            $pdo->prepare("DELETE FROM user_menu WHERE user_id = ?")->execute([(int)$u['user_id']]);
            $pdo->prepare("UPDATE users SET menu_lugar = NULL WHERE user_id = ?")->execute([(int)$u['user_id']]);
        } catch (Throwable $e) {}
        redirect(editor_lateral_url($volver, 'ok=6#menu'));
    }
}

/** El «Guardar» de la pestaña «Aspecto»: las cajas, los menús (o el menú de la izquierda) y la colocación del menú, todo
 *  en un POST (02/12/2026: fuera el guardado automático, que recargaba la página a media interacción).
 *  Devuelve true si algo no se pudo guardar. */
function editor_lateral_guardar_todo(): bool {
    if (!editor_lateral_puede()) return false;
    editor_lateral_guardar_cajas();
    editor_lateral_guardar_lugar();   // también en las skins clásicas, que pueden elegir la barra superior (03/12/2026)
    if (editor_lateral_menus()) return !editor_lateral_guardar_menus();
    editor_lateral_guardar_rail();
    return false;
}

/** POST del editor: cada bloque manda su propio act (`guardar`, `rail_guardar`, los tres «restablecer»). Sin POST o sin
 *  permiso, nada. Lo llama la pestaña «Aspecto» del perfil. */
function editor_lateral_post(string $volver): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !editor_lateral_puede()) return;
    $act = post('act');
    if ($act === 'guardar')          { editor_lateral_guardar_cajas(); redirect(editor_lateral_url($volver, 'ok=1')); }
    if ($act === 'rail_guardar')     { editor_lateral_guardar_rail(); redirect(editor_lateral_url($volver, 'ok=3#menu')); }
    if ($act === 'restablecer')      editor_lateral_restablecer('cajas', $volver);
    if ($act === 'rail_restablecer') editor_lateral_restablecer('rail', $volver);
    if ($act === 'menu_restablecer') editor_lateral_restablecer('menus', $volver);
}

/** «Sin distracciones» y «modo hacker»: preferencias del navegador (cookie), no de la cuenta, porque dependen de la pantalla;
 *  aquí se ofrecen porque con el menú en la barra superior no hay rail donde estén (26/11/2026). Se cambian al pulsar (enlaces
 *  a /cambiar-skin, que vuelve a la página): no hacen falta más botones de guardar. Lo pinta la pestaña «Aspecto», encima de
 *  las skins, que es donde se buscan (27/11/2026). */
function editor_lateral_prefs(): void {
    $fz = foco_pref();
    $hk = hacker();
    // los títulos van como los demás del formulario —una <label>, igual que «Tema»— y los avisos como el resto de las
    // descripciones (<small class="hint">), sin envoltorio, para que la separación sea la del formulario (27/11/2026).
    echo '<label>' . t('Sin distracciones') . '</label>';
    echo '<small class="hint">' . t('Oculta la columna derecha y deja el texto a lo ancho. Se guarda en este navegador, no en la cuenta: depende de la pantalla.') . '</small>';
    echo '<p class="prefseg">';
    foreach ([['', t('Solo en Foros')], ['1', t('Siempre')], ['0', t('Nunca')]] as [$v, $lbl]) {   // pares y no claves: PHP convierte '1' y '0' en enteros
        echo $v === $fz ? '<b>' . h($lbl) . '</b>' : '<a href="/cambiar-skin?z=' . $v . '">' . h($lbl) . '</a>';
    }
    echo '</p>';
    if ($hk) echo '<small class="hint">' . t('Con el modo hacker activo la columna sigue oculta aunque elijas «Nunca»: apaga el modo hacker para verla.') . '</small>';
    echo '<label>' . t('Modo hacker') . '</label>'
       . '<small class="hint">' . t('Para pantallas de 2400 px o más: la columna de texto se ensancha y la de la derecha se desdobla en dos, con todas las cajas a la vista sin bajar. En pantallas menores no cambia nada; se guarda en este navegador, no en la cuenta.') . '</small>'
       . '<p class="prefseg">';
    foreach ([['1', t('Activo')], ['0', t('Apagado')]] as [$v, $lbl]) {
        echo ($v === '1') === $hk ? '<b>' . h($lbl) . '</b>' : '<a href="/cambiar-skin?k=' . $v . '">' . h($lbl) . '</a>';
    }
    echo '</p>';
}

/** Pinta el editor: las cajas de la derecha (`$parte` = 'cajas') o los menús (`$parte` = 'menus'), que en la pestaña «Aspecto»
 *  del perfil van en dos desplegables distintos (27/11/2026). Si la cuenta no puede personalizar, enseña cómo están las cajas y
 *  deja los ajustes de lectura fuera. La página entera «Barra lateral y menús» (/mi-columna) se retiró el 02/12/2026: ahora
 *  solo se pinta dentro de la pestaña, así que lo de antes de los formularios propios de esa página ya no está. */
function editor_lateral_html(string $volver, string $parte = 'cajas'): void {
    global $pdo;
    $u = user();
    $puede = editor_lateral_puede($u);
    $mods = side_modules(); $descr = side_modules_descr();

    $okMenu = null; $ok = null;   // solo los códigos del editor: en /perfil, ?ok=guardado es el aviso de la pestaña
    $code = (string)($_GET['ok'] ?? '');
    if (in_array($code, ['3', '4', '5', '6', '7'], true)) {
        $okMenu = ['3' => t('Menú guardado.'), '4' => t('Vuelves a ver el menú como lo tiene Deltha.'),
                   '5' => t('Menús guardados.'), '6' => t('Vuelves a ver los menús como los tiene Deltha.'),
                   '7' => t('No se han podido guardar los menús. Inténtalo otra vez.')][$code];
    }
    elseif ($code === '1' || $code === '2') $ok = $code === '2' ? t('Vuelves a ver la columna como la tiene Deltha.') : t('Columna guardada.');

    if ($parte !== 'menus') {   // ---- la columna derecha (cajas) ----
    $propio = side_user_order();            // null = sin elegir
    $admin  = side_order();
    $min = (float)cfg('side_user_aura', 10);
    echo '<small class="hint">' . t('Las cajas de la columna derecha (solo en pantallas anchas) enseñan lo mismo a todo el mundo; aquí eliges cuáles ves y en qué orden. Las que no marques, no salen.') . '</small>';
    if (!$puede) {
        echo "<p class=\"notice\">" . h($min > 0 ? t('Podrás elegirlas cuando llegues a %s de aura. Mientras tanto se ven así:', num_es($min)) : t('Por ahora las cajas las elige la redacción. Se ven así:')) . "</p><ol class=\"colsel ro\">";
        foreach ($admin as $k) echo "<li><b>" . h($mods[$k][0]) . "</b><small>" . h($descr[$k] ?? '') . "</small></li>";
        echo "</ol>";
        return;
    }
    if ($ok) echo "<p class=\"notice\">" . h($ok) . "</p>";

    $sel = $propio ?? $admin;
    $max = side_max();
    if ($max > 0 && count($sel) > $max) echo "<p class=\"notice\">" . h(t('Has marcado %d cajas y solo se pintan las %d primeras: las demás no salen hasta que las subas o quites otras.', count($sel), $max)) . "</p>";               // lo marcado, en orden; debajo el resto sin marcar
    $lista = $sel; foreach ($mods as $k => $m) if (!in_array($k, $lista, true)) $lista[] = $k;
    // sin formulario propio: los campos van en el de la pestaña «Aspecto», que tiene un solo «Guardar» al final (27/11/2026)
    echo '<div class="colform colsolo">';
    echo "<ol class=\"colsel\" id=\"colsel\">";
    $n = count($lista); $i = 0;
    foreach ($lista as $k) {
        $i++;
        echo "<li draggable=\"true\" data-k=\"$k\"><input type=\"hidden\" name=\"w[]\" value=\"$k\">"
           . "<span class=\"grip\" aria-hidden=\"true\" title=\"" . h(t('arrastra para ordenar')) . "\">⋮⋮</span>"
           . "<label><input type=\"checkbox\" name=\"on[$k]\" value=\"1\"" . (in_array($k, $sel, true) ? ' checked' : '') . "> <span><b>" . h($mods[$k][0]) . "</b><small>" . h($descr[$k] ?? '') . "</small></span></label>"
           . "<span class=\"mv\"><button name=\"mv\" value=\"up:$k\" title=\"" . h(t('subir')) . "\"" . ($i === 1 ? ' disabled' : '') . ">" . icon('up') . "</button><button name=\"mv\" value=\"down:$k\" title=\"" . h(t('bajar')) . "\"" . ($i === $n ? ' disabled' : '') . ">" . icon('down') . "</button></span></li>";
    }
    echo "</ol>";
    $pista = t('Marca las que quieras ver y ordénalas arrastrando (o con las flechas). La columna se pinta en pantallas anchas; ahora mismo la tuya mide %d px.');
    echo '<small class="hint"><span id="pista" data-t="' . h($pista) . '">' . h(str_replace('%d', '—', $pista)) . '</span>' . ($max > 0 ? " " . h(t('Se pintan como mucho %d cajas, las primeras de la lista.', $max)) : '') . '</small>';
    echo "<p class=\"colbtns\">" . ($propio !== null ? " <button class=\"link\" name=\"reset\" value=\"restablecer\">" . t('Volver al orden de Deltha') . "</button>" : '') . "</p>";
    echo '</div>';
    if ($parte === 'cajas') return;
    }   // ---- fin de la columna derecha ----

    if (!$puede) return;   // los menús solo se tocan si se pueden personalizar (en el perfil van en su propio desplegable)
    // ---- menús personalizables (migra-218) o, si el interruptor está apagado, el menú de la izquierda de migra-213.
    // Con el interruptor encendido pero una skin sin posiciones para los menús no hay nada que colocar: no se pinta (27/11/2026).
    $menuNuevo = editor_lateral_menus();
    if ($menuNuevo && menu_layout() === null) return;
    if ($menuNuevo) {
        $pz = menu_piezas();
        $lay = menu_layout() ?? [];
        $skinLay = DDD_SKIN_MENUS[skin()] ?? null;
        $ubic = $skinLay['ubicaciones'] ?? [];
        // el título ya lo lleva el desplegable del perfil: aquí no se repite (27/11/2026)
        echo '<div class="colform colsolo" id="menu">';
        // dónde se dibuja el menú: lo primero de la sección, con las mismas pastillas que el tema (27/11/2026)
        $lugar = (string)($lay['principal'] ?? 'rail');
        // en las skins clásicas la barra se enciende y se apaga con el interruptor «Menú superior», arriba en la pestaña
        if (!menu_skin_clasica() && in_array('top', $ubic, true) && in_array('rail', $ubic, true)) editor_lateral_lugar_pastillas($lugar, 'propia');
        echo '<small class="hint">' . t('Elige qué piezas hay en cada menú y en qué orden, y dónde se dibuja el menú. Las que desmarques no salen. En el móvil manda el diseño de la plantilla.') . '</small>';
        if ($okMenu) echo "<p class=\"notice\">" . h($okMenu) . "</p>";
        /* Los campos van en el formulario de la pestaña y se guardan con su «Guardar» (02/12/2026): arrastrar, las flechas y
         * los separadores solo mueven el DOM, y app/columna.js resincroniza los nombres (mw[grupo][], menu[k]) al mover una
         * fila de menú, porque puede cambiar de lista. */
        $casilla = function (string $k, bool $ver) use ($pz): string {
            $fija = menu_pieza_fija($k);
            return "<label" . ($fija ? " title=\"" . h(t('Esta pieza no se puede ocultar; sí mover.')) . "\"" : '') . '>'
                 . '<input type="checkbox" name="ver[' . h($k) . ']" value="1"' . ($fija ? ' checked disabled' : ($ver ? ' checked' : '')) . '>'
                 . " <span><b>" . h($pz[$k]['label']) . "</b></span></label>"
                 . ($fija ? '<input type="hidden" name="ver[' . h($k) . ']" value="1">' : '');   // un checkbox deshabilitado no se envía
        };
        $destinos = ['principal' => t('Principal'), 'herramientas' => t('Herramientas'), 'usuario' => t('Usuario')];
        $fila = function (string $k, bool $ver, int $i, int $n, string $m) use ($casilla, $destinos): string {
            $flechas = '<span class="mv"><button name="mv" value="up:' . h($m . ':' . $k) . '" title="' . h(t('subir')) . '"' . ($i === 1 ? ' disabled' : '') . '>' . icon('up') . '</button>'
                     . '<button name="mv" value="down:' . h($m . ':' . $k) . '" title="' . h(t('bajar')) . '"' . ($i === $n ? ' disabled' : '') . '>' . icon('down') . '</button></span>';
            if (menu_es_sep($k)) {   // separador (28/11/2026): no se oculta, se quita de la lista (la × lo saca del DOM)
                return '<li draggable="true" data-k="' . h($k) . '" class="sep">'
                     . '<input type="hidden" name="mw[' . h($m) . '][]" value="' . h($k) . '">'
                     . '<span class="grip" aria-hidden="true" title="' . h(t('arrastra para ordenar')) . '">⋮⋮</span>'
                     . '<span class="seplbl"><b>' . t('Separador') . '</b></span>'
                     . '<span class="sepacts">' . $flechas . '<button type="button" class="sepdel" title="' . h(t('Quitar separador')) . '">×</button></span></li>';
            }
            $sel = '<select name="menu[' . h($k) . ']" aria-label="' . h(t('Menú')) . '">';
            foreach ($destinos as $mm => $lv) $sel .= '<option value="' . $mm . '"' . ($m === $mm ? ' selected' : '') . '>' . h($lv) . '</option>';
            $sel .= '</select>';
            return '<li draggable="true" data-k="' . h($k) . '">'
                 . '<input type="hidden" name="mw[' . h($m) . '][]" value="' . h($k) . '">'
                 . '<span class="grip" aria-hidden="true" title="' . h(t('arrastra para ordenar')) . '">⋮⋮</span>'
                 . $casilla($k, $ver) . $sel . $flechas . '</li>';
        };
        echo "<small class=\"hint\">" . t('Arrastra una pieza por el asa para ordenarla o para pasarla a otro menú.') . "</small>";
        $listas = ['principal' => t('Principal'), 'herramientas' => t('Herramientas')];
        if (($lay['usuario'] ?? '') === 'usuario') $listas['usuario'] = t('Menú de usuario');   // icono de la cuenta (26/11/2026)
        foreach ($listas as $m => $mn) {
            $cl = array_filter(menu_claves($m), fn($k) => isset($pz[$k]) || menu_es_sep((string)$k), ARRAY_FILTER_USE_KEY);
            echo "<h4>" . h($mn) . "</h4><ol class=\"colsel menulist\" data-grupo=\"$m\">";
            $i = 0; $n = count($cl);
            foreach ($cl as $k => $ver) echo $fila((string)$k, (bool)$ver, ++$i, $n, $m);
            echo "</ol>";
            echo '<p class="sepadd"><button type="button" class="link" data-sep="' . h($m) . '">' . t('Añadir separador') . '</button></p>';
            if ($m === 'usuario') echo "<small class=\"hint\">" . t('Es lo que sale al pulsar el icono de tu cuenta: en la barra de arriba o al final de la columna.') . "</small>";
        }
        echo "<small class=\"hint\">" . t('El pie de página lleva los enlaces fijos del sitio.') . "</small>";
        // molde del separador: app/columna.js lo clona al pulsar «Añadir separador» (los textos van traducidos aquí).
        // La clave tiene que ser una de verdad (`sep1`, no `sep0`): `menu_es_sep()` no reconoce el cero y el molde
        // salía como una pieza normal, con casilla y desplegable y sin etiqueta (02/12/2026).
        echo '<template id="sepplantilla">' . $fila('sep1', true, 2, 1, 'principal') . '</template>';
        echo "<p class=\"colbtns\"><button class=\"link\" name=\"reset\" value=\"menu_restablecer\">" . t('Volver al orden de Deltha') . "</button></p>";
        echo '</div>';
    } else {
    $pz = rail_piezas();
    $rpropio = rail_user_order();
    $rord = array_intersect_key($rpropio ?? rail_orden_actual(), $pz);   // solo lo que hoy puede ver
    echo '<small class="hint">' . t('El menú de la izquierda (solo en pantallas anchas) se ordena igual: arrastra o usa las flechas, y desmarca lo que no quieras ver. En el móvil no cambia nada.') . '</small>';
    if ($okMenu) echo "<p class=\"notice\">" . h($okMenu) . "</p>";
    echo '<div class="colform colsolo" id="menu">';
    echo "<ol class=\"colsel\" id=\"railsel\">";
    $n = count($rord); $i = 0;
    foreach ($rord as $k => $ver) {
        $i++;
        // las piezas fijas van con la casilla bloqueada y un campo oculto detrás (un checkbox deshabilitado no se envía).
        // Los nombres (rw/ron, rup/rdown) son propios para no mezclarse con las cajas en el «Guardar» de la pestaña (27/11/2026).
        $fija = menu_pieza_fija($k);
        echo "<li draggable=\"true\" data-k=\"$k\"><input type=\"hidden\" name=\"rw[]\" value=\"$k\">"
           . "<span class=\"grip\" aria-hidden=\"true\" title=\"" . h(t('arrastra para ordenar')) . "\">⋮⋮</span>"
           . "<label" . ($fija ? " title=\"" . h(t('Esta pieza no se puede ocultar; sí mover.')) . "\"" : '') . "><input type=\"checkbox\" name=\"ron[$k]\" value=\"1\""
           . ($fija ? ' checked disabled' : ($ver ? ' checked' : '')) . "> <span><b>" . h($pz[$k][0]) . "</b></span></label>"
           . ($fija ? "<input type=\"hidden\" name=\"ron[$k]\" value=\"1\">" : '')
           . "<span class=\"mv\"><button name=\"mv\" value=\"rup:$k\" title=\"" . h(t('subir')) . "\"" . ($i === 1 ? ' disabled' : '') . ">" . icon('up') . "</button><button name=\"mv\" value=\"rdown:$k\" title=\"" . h(t('bajar')) . "\"" . ($i === $n ? ' disabled' : '') . ">" . icon('down') . "</button></span></li>";
    }
    echo "</ol>";
    echo "<p class=\"colbtns\">" . ($rpropio !== null ? " <button class=\"link\" name=\"reset\" value=\"rail_restablecer\">" . t('Volver al orden de Deltha') . "</button>" : '') . "</p>";
    echo '</div>';
    }
    // «Sin distracciones» y «modo hacker» los pinta la pestaña «Aspecto» encima de las skins (editor_lateral_prefs()).
}
