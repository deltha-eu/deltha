<?php
/** lib/editor-lateral.php — el editor de «Barra lateral y menús», sacado de /mi-columna para poder enseñarlo también dentro de
 *  la pestaña «Aspecto» del perfil (27/11/2026) sin cargar otra página. Guarda en users.side_order (cajas de la derecha),
 *  en user_menu (piezas de los menús, migra-216) y en users.rail_order (menú de la izquierda, migra-213). Lo usan /mi-columna
 *  (la página propia sigue existiendo, con un formulario por bloque) y /perfil?tab=aspecto (los campos van dentro del único
 *  formulario de la pestaña: allí no se pintan formularios ni botones de guardar, solo los campos).
 *  $volver = a dónde vuelven los POST, con ?ok=N y su ancla: '/mi-columna' o '/perfil?tab=aspecto'. */
declare(strict_types=1);

require_once __DIR__ . '/lateral.php';

/** ¿Puede esta cuenta personalizar las cajas y los menús? Misma regla que las cajas de la derecha. */
function editor_lateral_puede(?array $u = null): bool { return side_user_can($u ?? user()); }

/** Una URL de vuelta con un parámetro más, con ? o con & según ya los tenga. */
function editor_lateral_url(string $volver, string $extra): string {
    return $volver . (str_contains($volver, '?') ? '&' : '?') . $extra;
}

/** ¿Menús personalizables (interruptor menu_nuevo) o el menú de la izquierda de migra-213? */
function editor_lateral_menus(): bool { return (string)cfg('menu_nuevo', '0') === '1'; }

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

/** Guarda los menús personalizables (migra-216): piezas en mw[grupo][], casillas en ver[k] y destino en menu[k].
 *  Devuelve false solo si la transacción falló (para no decir «guardado» cuando no lo está). */
function editor_lateral_guardar_menus(): bool {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return true;
    $grupos = ['principal', 'herramientas', 'usuario'];
    $vis = []; $orden = ['principal' => [], 'herramientas' => [], 'usuario' => []];
    foreach ($grupos as $m) {
        foreach ((array)($_POST['mw'][$m] ?? []) as $k) {
            $k = (string)$k;
            if (!menu_pieza_ubicable($k) || isset($vis[$k])) continue;
            $t = (string)($_POST['menu'][$k] ?? $m);
            if (!in_array($t, $grupos, true)) $t = $m;
            $vis[$k] = !empty($_POST['ver'][$k]);
            if (menu_pieza_fija($k)) $vis[$k] = true;   // las «fijas» no se ocultan ni con un POST manipulado (27/11/2026)
            $orden[$t][] = $k;
        }
    }
    if (preg_match('/^(up|down):(principal|herramientas|usuario):([a-z_]+)$/', post('mv'), $mm)) {
        $m = $mm[2]; $k = $mm[3];
        $i = array_search($k, $orden[$m], true);
        $j = $mm[1] === 'up' ? (int)$i - 1 : (int)$i + 1;
        if ($i !== false && $j >= 0 && $j < count($orden[$m])) { [$orden[$m][$i], $orden[$m][$j]] = [$orden[$m][$j], $orden[$m][$i]]; }
    }
    try {
        $uid = (int)$u['user_id'];
        $pdo->beginTransaction();
        // Lo que no ha llegado en el POST se conserva: hay piezas que ese día no se pintan (solo las ve el admin, o la
        // skin no tiene sitio para ese menú) y borrarlas hacía desaparecer ítems «solos» al mover otra cosa (27/11/2026).
        $antes = $pdo->prepare("SELECT menu, clave, visible FROM user_menu WHERE user_id = ? ORDER BY menu, orden");
        $antes->execute([$uid]);
        $resto = [];
        foreach ($antes->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($vis[$r['clave']]) && in_array($r['menu'], $grupos, true)) $resto[$r['menu']][] = $r;
        }
        // borrar los mismos menús que se van a insertar: si no, la segunda vez choca con la clave primaria
        // de los grupos que no estaban en la lista (pasó con el menú de la cuenta, 26/11/2026)
        $in = implode(',', array_fill(0, count($grupos), '?'));
        $pdo->prepare("DELETE FROM user_menu WHERE user_id = ? AND menu IN ($in)")->execute(array_merge([$uid], $grupos));
        $ins = $pdo->prepare("INSERT INTO user_menu (user_id, menu, clave, orden, visible) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE orden = VALUES(orden), visible = VALUES(visible)");
        foreach ($orden as $m => $ks) {
            $i = 0;
            foreach ($ks as $k) { $ins->execute([$uid, $m, $k, ++$i, $vis[$k] ? 1 : 0]); }
            foreach ($resto[$m] ?? [] as $r) { $ins->execute([$uid, $m, $r['clave'], ++$i, (int)$r['visible']]); }
        }
        // espejo en rail_order para la vista lateral (migra-213): el mismo orden, principal primero. Solo si ha llegado
        // algo de menús: si no, se quedaría con el orden de fábrica (27/11/2026).
        if ($vis) {
            $actual = rail_orden_actual();
            $flat = array_merge($orden['principal'], $orden['herramientas']);
            foreach (DDD_RAIL_ORDEN as $k) if (!in_array($k, $flat, true)) $flat[] = $k;
            $csv = implode(',', array_map(fn($k) => (($vis[$k] ?? ($actual[$k] ?? true)) ? '' : '-') . $k, $flat));
            $pdo->prepare("UPDATE users SET rail_order = ? WHERE user_id = ?")->execute([$csv, $uid]);
        }
        $lugar = (string)post('lugar');
        $map = $lugar === 'top' ? 'principal=top,herramientas=cuenta,pie=footer' : ($lugar === 'rail' ? 'principal=rail,herramientas=rail,pie=footer' : null);
        if ($map !== null) $pdo->prepare("UPDATE users SET menu_lugar = ? WHERE user_id = ?")->execute([$map, $uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('editor-lateral menu_guardar: ' . $e->getMessage());   // sin esto, un fallo se veía como «Menús guardados»
        return false;
    }
    return true;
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

/** El «Guardar» único de la pestaña «Aspecto»: las cajas y los menús (o el menú de la izquierda) de una vez.
 *  Devuelve true si los menús no se pudieron guardar. */
function editor_lateral_guardar_todo(): bool {
    if (!editor_lateral_puede()) return false;
    editor_lateral_guardar_cajas();
    if (editor_lateral_menus()) return !editor_lateral_guardar_menus();
    editor_lateral_guardar_rail();
    return false;
}

/** /mi-columna: cada bloque de la página tiene su propio formulario y su propio act. Sin POST o sin permiso, nada. */
function editor_lateral_post(string $volver): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !editor_lateral_puede()) return;
    $act = post('act');
    if ($act === 'guardar')          { editor_lateral_guardar_cajas(); redirect(editor_lateral_url($volver, 'ok=1')); }
    if ($act === 'rail_guardar')     { editor_lateral_guardar_rail(); redirect(editor_lateral_url($volver, 'ok=3#menu')); }
    if ($act === 'menu_guardar')     redirect(editor_lateral_url($volver, 'ok=' . (editor_lateral_guardar_menus() ? '5' : '7') . '#menu'));
    if ($act === 'restablecer')      editor_lateral_restablecer('cajas', $volver);
    if ($act === 'rail_restablecer') editor_lateral_restablecer('rail', $volver);
    if ($act === 'menu_restablecer') editor_lateral_restablecer('menus', $volver);
}

/** «Sin distracciones» y «modo hacker»: preferencias del navegador (cookie), no de la cuenta, porque dependen de la pantalla;
 *  aquí se ofrecen porque con el menú en la barra superior no hay rail donde estén (26/11/2026). Se cambian al pulsar (enlaces
 *  a /cambiar-skin, que vuelve a la página): no hacen falta más botones de guardar. Lo pintan el final del editor (/mi-columna)
 *  y la pestaña «Aspecto», encima de las skins, que es donde se buscan (27/11/2026). */
function editor_lateral_prefs(bool $campos = false): void {
    $fz = foco_pref();
    $hk = hacker();
    // En la pestaña «Aspecto» los títulos van como los demás del formulario —una <label>, igual que «Tema»— y sin envoltorio,
    // para que la separación sea la del formulario; en /mi-columna, como el resto de los títulos del editor (27/11/2026).
    if (!$campos) echo '<div>';
    echo ($campos ? '<label>' : '<h3 class="sec grupo" id="lectura">') . t('Sin distracciones') . ($campos ? '</label>' : '</h3>');
    // el aviso va como las demás descripciones del formulario (<small class="hint">), no como un recuadro aparte (27/11/2026)
    $av = $campos ? ['<small class="hint">', '</small>'] : ['<p class="notice ayuda">', '</p>'];
    echo $av[0] . t('Oculta la columna derecha y deja el texto a lo ancho. Se guarda en este navegador, no en la cuenta: depende de la pantalla.') . $av[1];
    echo '<p class="prefseg">';
    foreach ([['', t('Solo en Foros')], ['1', t('Siempre')], ['0', t('Nunca')]] as [$v, $lbl]) {   // pares y no claves: PHP convierte '1' y '0' en enteros
        echo $v === $fz ? '<b>' . h($lbl) . '</b>' : '<a href="/cambiar-skin?z=' . $v . '">' . h($lbl) . '</a>';
    }
    echo '</p>';
    if ($hk) echo $av[0] . t('Con el modo hacker activo la columna sigue oculta aunque elijas «Nunca»: apaga el modo hacker para verla.') . $av[1];
    echo ($campos ? '<label>' : '<h4>') . t('Modo hacker') . ($campos ? '</label>' : '</h4>')
       . $av[0] . t('Para pantallas de 2400 px o más: la columna de texto se ensancha y la de la derecha se desdobla en dos, con todas las cajas a la vista sin bajar. En pantallas menores no cambia nada; se guarda en este navegador, no en la cuenta.') . $av[1]
       . '<p class="prefseg">';
    foreach ([['1', t('Activo')], ['0', t('Apagado')]] as [$v, $lbl]) {
        echo ($v === '1') === $hk ? '<b>' . h($lbl) . '</b>' : '<a href="/cambiar-skin?k=' . $v . '">' . h($lbl) . '</a>';
    }
    echo '</p>';
    if (!$campos) echo '</div>';
}

/** Pinta el editor: avisos de «sin distracciones», cajas de la derecha y menús (o el menú de la izquierda). Si la cuenta no
 *  puede personalizar, enseña cómo están las cajas y deja los ajustes de lectura.
 *  $parte: 'todo' (una sola tirada, como en /mi-columna), 'cajas' (la columna derecha) o 'menus', que en el perfil van en dos
 *  desplegables distintos (27/11/2026). */
function editor_lateral_html(string $volver, bool $campos = false, bool $prefs = true, string $parte = 'todo'): void {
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

    if (foco()) {   // «sin distracciones» (y el modo hacker, que lo implica) oculta la columna derecha a cualquier ancho; con el menú en la barra superior no hay rail donde cambiarlo (26/11/2026)
        echo '<p class="notice">' . h(t('Sin distracciones')) . ' · <a href="/cambiar-skin?' . (hacker() ? 'k=0' : 'z=0') . '">' . h(t('Desactivarlo')) . '</a></p>';
    }

    if ($parte !== 'menus') {   // ---- la columna derecha (cajas) ----
    $propio = side_user_order();            // null = sin elegir
    $admin  = side_order();
    $min = (float)cfg('side_user_aura', 10);
    // el aviso de la columna, como las demás descripciones en el perfil (recuadro con × en /mi-columna) (27/11/2026)
    $avc = $campos ? ['<small class="hint">', '</small>'] : ["<p class=\"notice ayuda\" data-k=\"mi-columna\">", '</p>'];
    echo $avc[0] . t('Las cajas de la columna derecha (solo en pantallas anchas) enseñan lo mismo a todo el mundo; aquí eliges cuáles ves y en qué orden. Las que no marques, no salen.') . $avc[1];
    if (!$puede) {
        echo "<p class=\"notice\">" . h($min > 0 ? t('Podrás elegirlas cuando llegues a %s de aura. Mientras tanto se ven así:', num_es($min)) : t('Por ahora las cajas las elige la redacción. Se ven así:')) . "</p><ol class=\"colsel ro\">";
        foreach ($admin as $k) echo "<li><b>" . h($mods[$k][0]) . "</b><small>" . h($descr[$k] ?? '') . "</small></li>";
        echo "</ol>";
        if ($prefs && $parte === 'todo') editor_lateral_prefs($campos);
        return;
    }
    if ($ok) echo "<p class=\"notice\">" . h($ok) . "</p>";

    $sel = $propio ?? $admin;
    $max = side_max();
    if ($max > 0 && count($sel) > $max) echo "<p class=\"notice\">" . h(t('Has marcado %d cajas y solo se pintan las %d primeras: las demás no salen hasta que las subas o quites otras.', count($sel), $max)) . "</p>";               // lo marcado, en orden; debajo el resto sin marcar
    $lista = $sel; foreach ($mods as $k => $m) if (!in_array($k, $lista, true)) $lista[] = $k;
    // En /mi-columna cada bloque tiene su formulario; dentro de «Aspecto» no hay ninguno: los campos van en el de la pestaña,
    // que tiene un solo «Guardar» al final (27/11/2026).
    echo $campos ? '<div class="colform colsolo">' : "<form class=\"plain colform\" method=\"post\"><input type=\"hidden\" name=\"act\" value=\"guardar\">";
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
    echo "<p class=\"colbtns\">" . ($campos ? '' : "<button>" . t('Guardar') . "</button>") . ($propio !== null ? " <button class=\"link\" name=\"" . ($campos ? 'reset' : 'act') . "\" value=\"restablecer\">" . t('Volver al orden de Deltha') . "</button>" : '') . "</p>" . ($campos ? '</div>' : '</form>');
    if ($parte === 'cajas') return;
    }   // ---- fin de la columna derecha ----

    if (!$puede) return;   // los menús solo se tocan si se pueden personalizar (en el perfil van en su propio desplegable)
    // ---- menús personalizables (migra-216) o, si el interruptor está apagado, el menú de la izquierda de migra-213.
    // Con el interruptor encendido pero una skin sin posiciones para los menús no hay nada que colocar: no se pinta (27/11/2026).
    $menuNuevo = editor_lateral_menus();
    if ($menuNuevo && menu_layout() === null) return;
    if ($menuNuevo) {
        $pz = menu_piezas();
        $lay = menu_layout() ?? [];
        $skinLay = DDD_SKIN_MENUS[skin()] ?? null;
        $ubic = $skinLay['ubicaciones'] ?? [];
        // el título ya lo lleva el desplegable en el perfil ($campos): allí no se repite (27/11/2026)
        if (!$campos) echo "<h3 class=\"sec grupo\" id=\"menu\">" . t('Menús') . "</h3>";
        echo $campos ? '<div class="colform colsolo" id="menu">' : "<form class=\"plain colform\" method=\"post\"><input type=\"hidden\" name=\"act\" value=\"menu_guardar\">";
        // dónde se dibuja el menú: lo primero de la sección, con las mismas pastillas que el tema (27/11/2026)
        $lugar = (string)($lay['principal'] ?? 'rail');
        if (in_array('top', $ubic, true) && in_array('rail', $ubic, true)) {
            echo "<label>" . t('Colocación del menú') . "</label><div class=\"prefpick\">";
            foreach (['rail' => t('Columna izquierda'), 'top' => t('Barra superior')] as $v => $lbl) {
                echo '<label><input type="radio" name="lugar" value="' . $v . '"' . ($lugar === $v ? ' checked' : '') . '><span>' . h($lbl) . '</span></label>';
            }
            echo "</div><small class=\"hint\">" . t('En pantallas anchas. En el móvil el menú va siempre arriba.') . "</small>";
        }
        echo $campos ? '<small class="hint">' . t('Elige qué piezas hay en cada menú y en qué orden, y dónde se dibuja el menú. Las que desmarques no salen. En el móvil manda el diseño de la plantilla.') . '</small>'
                     : "<p class=\"notice ayuda\" data-k=\"mi-menu-nuevo\">" . t('Elige qué piezas hay en cada menú y en qué orden, y dónde se dibuja el menú. Las que desmarques no salen. En el móvil manda el diseño de la plantilla.') . "</p>";
        if ($okMenu) echo "<p class=\"notice\">" . h($okMenu) . "</p>";
        $destinos = ['principal' => t('Principal'), 'herramientas' => t('Herramientas'), 'usuario' => t('Usuario')];   // a dónde se puede mover cada pieza
        // casilla de la pieza: las «fijas» se pueden mover pero no ocultar (27/11/2026). Va deshabilitada y con un campo oculto
        // detrás, porque un checkbox deshabilitado no se envía y «Guardar» guardaría la pieza como oculta.
        $casilla = function (string $k, bool $ver) use ($pz): string {
            $fija = menu_pieza_fija($k);
            return "<label" . ($fija ? " title=\"" . h(t('Esta pieza no se puede ocultar; sí mover.')) . "\"" : '') . "><input type=\"checkbox\" name=\"ver[$k]\" value=\"1\""
                 . ($fija ? ' checked disabled' : ($ver ? ' checked' : '')) . "> <span><b>" . h($pz[$k]['label']) . "</b></span></label>"
                 . ($fija ? "<input type=\"hidden\" name=\"ver[$k]\" value=\"1\">" : '');
        };
        echo "<small class=\"hint\">" . t('Arrastra una pieza por el asa para ordenarla o para pasarla a otro menú.') . "</small>";
        foreach (['principal' => t('Principal'), 'herramientas' => t('Herramientas')] as $m => $mn) {
            $cl = menu_claves($m);
            echo "<h4>" . h($mn) . "</h4><ol class=\"colsel menulist\" data-grupo=\"$m\">";
            $i = 0; $n = count($cl);
            foreach ($cl as $k => $ver) {
                if (!isset($pz[$k])) continue;
                $i++;
                echo "<li draggable=\"true\" data-k=\"$k\"><input type=\"hidden\" name=\"mw[$m][]\" value=\"$k\">"
                   . "<span class=\"grip\" aria-hidden=\"true\" title=\"" . h(t('arrastra para ordenar')) . "\">⋮⋮</span>"
                   . $casilla($k, $ver)
                   . "<select name=\"menu[$k]\" aria-label=\"" . h(t('Menú')) . "\">";
                foreach ($destinos as $mm => $lv) {
                    echo "<option value=\"$mm\"" . ($m === $mm ? ' selected' : '') . ">" . h($lv) . "</option>";
                }
                echo "</select>"
                   . "<span class=\"mv\"><button name=\"mv\" value=\"up:$m:$k\" title=\"" . h(t('subir')) . "\"" . ($i === 1 ? ' disabled' : '') . ">" . icon('up') . "</button>"
                   . "<button name=\"mv\" value=\"down:$m:$k\" title=\"" . h(t('bajar')) . "\"" . ($i === $n ? ' disabled' : '') . ">" . icon('down') . "</button></span></li>";
            }
            echo "</ol>";
        }
        echo "<small class=\"hint\">" . t('El pie de página lleva los enlaces fijos del sitio.') . "</small>";
        if (($lay['usuario'] ?? '') === 'usuario') {   // menú del icono de usuario (26/11/2026)
            $cl = menu_claves('usuario');
            echo "<h4>" . t('Menú de usuario') . "</h4><ol class=\"colsel menulist\" data-grupo=\"usuario\">";
            $i = 0; $n = count($cl);
            foreach ($cl as $k => $ver) {
                if (!isset($pz[$k])) continue;
                $i++;
                echo "<li draggable=\"true\" data-k=\"$k\"><input type=\"hidden\" name=\"mw[usuario][]\" value=\"$k\">"
                   . "<span class=\"grip\" aria-hidden=\"true\" title=\"" . h(t('arrastra para ordenar')) . "\">⋮⋮</span>"
                   . $casilla($k, $ver)
                   . "<select name=\"menu[$k]\" aria-label=\"" . h(t('Menú')) . "\">";
                foreach ($destinos as $mm => $lv) {
                    echo "<option value=\"$mm\"" . ('usuario' === $mm ? ' selected' : '') . ">" . h($lv) . "</option>";
                }
                echo "</select>"
                   . "<span class=\"mv\"><button name=\"mv\" value=\"up:usuario:$k\" title=\"" . h(t('subir')) . "\"" . ($i === 1 ? ' disabled' : '') . ">" . icon('up') . "</button>"
                   . "<button name=\"mv\" value=\"down:usuario:$k\" title=\"" . h(t('bajar')) . "\"" . ($i === $n ? ' disabled' : '') . ">" . icon('down') . "</button></span></li>";
            }
            echo "</ol><small class=\"hint\">" . t('Es lo que sale al pulsar el icono de tu cuenta, en la barra de arriba.') . "</small>";
        }
        echo "<p class=\"colbtns\">" . ($campos ? '' : "<button>" . t('Guardar') . "</button> ") . "<button class=\"link\" name=\"" . ($campos ? 'reset' : 'act') . "\" value=\"menu_restablecer\">" . t('Volver al orden de Deltha') . "</button></p>" . ($campos ? '</div>' : '</form>');
    } else {
    $pz = rail_piezas();
    $rpropio = rail_user_order();
    $rord = array_intersect_key($rpropio ?? rail_orden_actual(), $pz);   // solo lo que hoy puede ver
    if (!$campos) echo "<h3 class=\"sec grupo\" id=\"menu\">" . t('Menú de la izquierda') . "</h3>";
    // en el perfil el aviso va como las demás descripciones; en /mi-columna, con su × (27/11/2026)
    echo $campos ? '<small class="hint">' . t('El menú de la izquierda (solo en pantallas anchas) se ordena igual: arrastra o usa las flechas, y desmarca lo que no quieras ver. En el móvil no cambia nada.') . '</small>'
                 : "<p class=\"notice ayuda\" data-k=\"mi-menu\">" . t('El menú de la izquierda (solo en pantallas anchas) se ordena igual: arrastra o usa las flechas, y desmarca lo que no quieras ver. En el móvil no cambia nada.') . "</p>";
    if ($okMenu) echo "<p class=\"notice\">" . h($okMenu) . "</p>";
    echo $campos ? '<div class="colform colsolo" id="menu">' : "<form class=\"plain colform\" method=\"post\"><input type=\"hidden\" name=\"act\" value=\"rail_guardar\">";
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
    echo "<p class=\"colbtns\">" . ($campos ? '' : "<button>" . t('Guardar') . "</button>") . ($rpropio !== null ? " <button class=\"link\" name=\"" . ($campos ? 'reset' : 'act') . "\" value=\"rail_restablecer\">" . t('Volver al orden de Deltha') . "</button>" : '') . "</p>" . ($campos ? '</div>' : '</form>');
    }
    // «Sin distracciones» y «modo hacker»: al final y para todo el mundo (también quien puede personalizar), porque con el menú
    // en la barra superior no hay rail donde estén. En la pestaña «Aspecto» los pinta la página encima de las skins, así que ahí
    // se pide con $prefs = false (27/11/2026).
    if ($prefs && $parte === 'todo') editor_lateral_prefs($campos);
}
