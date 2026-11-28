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
    // lo que está en el menú de la cuenta no va al espejo de la columna: si no, seguía saliendo en el rail (28/11/2026)
    $enUsuario = array_flip(array_map('strval', $rows['usuario'] ?? []));
    foreach (DDD_RAIL_ORDEN as $c) if (!in_array($c, $flat, true) && !isset($enUsuario[$c])) $flat[] = $c;
    $csv = implode(',', array_map(fn($c) => (($vis[$c] ?? ($actual[$c] ?? true)) ? '' : '-') . $c, $flat));
    $pdo->prepare("UPDATE users SET rail_order = ? WHERE user_id = ?")->execute([$csv, $uid]);
}

/** Un cambio del editor de menús: una sola pieza. `menu` + `pos` la mueven (de menú y de sitio), `ver` la marca o la
 *  oculta. La lista buena es la de la base: se lee entera, se aplica el cambio y se vuelve a escribir entera, así que
 *  ninguna pestaña puede reenviar un estado viejo ni pisar lo que no ha tocado. */
function editor_lateral_menu_pieza(): bool {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return true;
    $k = trim((string)post('k'));
    if ($k === '' || !menu_pieza_ubicable($k)) return true;
    $grupos = ['principal', 'herramientas', 'usuario'];
    $destino = trim((string)post('menu'));
    $pos = trim((string)post('pos'));
    $ver = trim((string)post('ver'));
    try {
        $uid = (int)$u['user_id'];
        $pdo->beginTransaction();
        [$rows, $vis] = editor_lateral_menu_filas($uid);
        $movida = false;
        if (in_array($destino, $grupos, true) && $pos !== '' && is_numeric($pos)) {
            foreach ($grupos as $g) $rows[$g] = array_values(array_filter($rows[$g], fn($x) => $x !== $k));
            $i = max(0, min((int)$pos, count($rows[$destino])));
            array_splice($rows[$destino], $i, 0, [$k]);
            $movida = true;
        }
        if ($ver !== '') $vis[$k] = $ver === '1';
        if ($movida) $vis[$k] = $vis[$k] ?? true;      // una pieza que se mueve no se oculta sola
        if (menu_pieza_fija($k)) $vis[$k] = true;      // «Perfil» y compañía: se mueven, pero no se ocultan
        if (!$movida && $ver === '') { $pdo->rollBack(); return true; }   // nada que hacer
        editor_lateral_menu_guarda($uid, $rows, $vis);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('editor-lateral menu_pieza: ' . $e->getMessage());
        return false;
    }
    return true;
}

/** Añadir o quitar un separador en un menú (28/11/2026). Van como filas más en `user_menu` (`sep1`, `sep2`, …), con la misma
 *  regla: se lee la lista buena, se cambia y se reescribe entera. Sin tope: la clave del nuevo sale de
 *  `menu_sep_libre()`, así que se pueden poner tantos como se quiera. */
function editor_lateral_menu_sep(): bool {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return true;
    $menu = trim((string)post('menu'));
    $op = (string)post('op');
    $k = trim((string)post('k'));
    if ($op !== 'del' && !in_array($menu, ['principal', 'herramientas', 'usuario'], true)) return true;   // al quitar solo hace falta la clave
    try {
        $uid = (int)$u['user_id'];
        $pdo->beginTransaction();
        [$rows, $vis] = editor_lateral_menu_filas($uid);
        if ($op === 'del') {
            // se pueden quitar los separadores y los iconos sueltos (campana, sobre): son las piezas que se añaden de un clic
            $tipo = menu_piezas()[$k]['tipo'] ?? '';
            if (!menu_es_sep($k) && $tipo !== 'icono') { $pdo->rollBack(); return true; }
            foreach ($rows as $g => $cs) $rows[$g] = array_values(array_filter($cs, fn($x) => $x !== $k));
            unset($vis[$k]);
        } else {
            $todas = [];
            foreach ($rows as $cs) foreach ($cs as $c) $todas[] = (string)$c;
            $libre = menu_sep_libre($todas);
            $rows[$menu][] = $libre;   // entra al final del menú: luego se arrastra donde se quiera
            $vis[$libre] = true;
        }
        editor_lateral_menu_guarda($uid, $rows, $vis);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('editor-lateral menu_sep: ' . $e->getMessage());
        return false;
    }
    return true;
}

/** «Colocación del menú» (columna o barra): va con el guardado de la pestaña, no con las piezas. */
function editor_lateral_guardar_lugar(): void {
    global $pdo; $u = user();
    if (!$u || !editor_lateral_puede($u)) return;
    $lugar = (string)post('lugar');
    $map = $lugar === 'top' ? 'principal=top,herramientas=cuenta,pie=footer' : ($lugar === 'rail' ? 'principal=rail,herramientas=rail,pie=footer' : null);
    if ($map === null) return;
    try { $pdo->prepare("UPDATE users SET menu_lugar = ? WHERE user_id = ?")->execute([$map, (int)$u['user_id']]); } catch (Throwable $e) {}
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

/** El «Guardar» único de la pestaña «Aspecto»: las cajas y la colocación del menú (las piezas de los menús van sueltas,
 *  con `menu_pieza`). Devuelve true si algo no se pudo guardar. */
function editor_lateral_guardar_todo(): bool {
    if (!editor_lateral_puede()) return false;
    editor_lateral_guardar_cajas();
    if (editor_lateral_menus()) { editor_lateral_guardar_lugar(); return false; }
    editor_lateral_guardar_rail();
    return false;
}

/** /mi-columna: cada bloque de la página tiene su propio formulario y su propio act. Sin POST o sin permiso, nada. */
function editor_lateral_post(string $volver): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !editor_lateral_puede()) return;
    $act = post('act');
    if ($act === 'guardar')          { editor_lateral_guardar_cajas(); redirect(editor_lateral_url($volver, 'ok=1')); }
    if ($act === 'rail_guardar')     { editor_lateral_guardar_rail(); redirect(editor_lateral_url($volver, 'ok=3#menu')); }
    if ($act === 'menu_pieza')       { redirect(editor_lateral_url($volver, 'ok=' . (editor_lateral_menu_pieza() ? '5' : '7') . '#menu')); }
    if ($act === 'menu_sep')         { redirect(editor_lateral_url($volver, 'ok=' . (editor_lateral_menu_sep() ? '5' : '7') . '#menu')); }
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
        echo '<div class="colform colsolo" id="menu">';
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
        /* Las listas no van dentro de ningún formulario: cada arrastre, cada flecha y cada casilla manda al servidor
         * UNA pieza (clave, menú y posición). Así la página no reenvía nunca el estado de los menús y no puede pisar
         * lo que se haya cambiado en otra pestaña (refactor 27/11/2026). */
        $casilla = function (string $k, bool $ver) use ($pz): string {
            $fija = menu_pieza_fija($k);
            $ico = ($pz[$k]['tipo'] ?? '') === 'icono' ? icon($pz[$k]['icon']) : '';   // icono suelto: se distingue del ítem con texto
            return "<label" . ($fija ? " title=\"" . h(t('Esta pieza no se puede ocultar; sí mover.')) . "\"" : '') . '>'
                 . '<input type="checkbox" data-ver value="' . h($k) . '"' . ($fija ? ' checked disabled' : ($ver ? ' checked' : '')) . '>'
                 . " <span>" . $ico . "<b>" . h($pz[$k]['label']) . "</b></span></label>";
        };
        $fila = function (string $k, bool $ver, int $i, int $n) use ($casilla, $pz): string {
            $flechas = '<span class="mv"><button type="button" data-mueve="up" title="' . h(t('subir')) . '"' . ($i === 1 ? ' disabled' : '') . '>' . icon('up') . '</button>'
                     . '<button type="button" data-mueve="down" title="' . h(t('bajar')) . '"' . ($i === $n ? ' disabled' : '') . '>' . icon('down') . '</button></span>';
            $esSep = menu_es_sep($k);
            // se quitan de la lista con una ×, igual que los separadores (28/11/2026): el separador y los iconos sueltos
            $esIco = !$esSep && (($pz[$k]['tipo'] ?? '') === 'icono');
            $acciones = '<span class="sepacts">' . $flechas
                      . (($esSep || $esIco) ? '<button type="button" class="sepdel" data-borra="' . h($k) . '" title="' . h($esSep ? t('Quitar separador') : t('Quitar')) . '">×</button>' : '')
                      . '</span>';
            if ($esSep) {   // separador: no se oculta, se quita de la lista
                return '<li draggable="true" data-k="' . h($k) . '" class="sep">'
                     . '<span class="grip" aria-hidden="true" title="' . h(t('arrastra para ordenar')) . '">⋮⋮</span>'
                     . '<span class="seplbl"><b>' . t('Separador') . '</b></span>'
                     . $acciones . '</li>';
            }
            return '<li draggable="true" data-k="' . h($k) . '">'
                 . '<span class="grip" aria-hidden="true" title="' . h(t('arrastra para ordenar')) . '">⋮⋮</span>'
                 . $casilla($k, $ver) . $acciones . '</li>';
        };
        echo '<div class="menu-edit" data-menu-edit data-url="' . h((string)($_SERVER['REQUEST_URI'] ?? '/perfil?tab=aspecto')) . '">';
        echo "<small class=\"hint\">" . t('Arrastra una pieza por el asa para ordenarla o para pasarla a otro menú.') . "</small>";
        $listas = ['principal' => t('Principal'), 'herramientas' => t('Herramientas')];
        if (($lay['usuario'] ?? '') === 'usuario') $listas['usuario'] = t('Menú de usuario');   // icono de la cuenta (26/11/2026)
        // piezas de un clic (28/11/2026): los **iconos sueltos** (campana de avisos, sobre de mensajes), sin texto, con su
        // burbuja. Las versiones con texto («Avisos», «Mensajes») siguen en las listas y se marcan o arrastran como cualquier
        // pieza. El botón sale en cada menú donde ese icono no esté ya a la vista.
        $sumar = [];
        foreach (['campana' => 'bell', 'sobre' => 'msg'] as $k2 => $ic2) if (isset($pz[$k2])) $sumar[$k2] = $ic2;
        foreach ($listas as $m => $mn) {
            $cl = array_filter(menu_claves($m), fn($k) => isset($pz[$k]) || menu_es_sep((string)$k), ARRAY_FILTER_USE_KEY);
            echo "<h4>" . h($mn) . "</h4><ol class=\"colsel menulist\" data-grupo=\"$m\">";
            $i = 0; $n = count($cl);
            foreach ($cl as $k => $ver) echo $fila((string)$k, (bool)$ver, ++$i, $n);
            echo "</ol>";
            echo '<p class="sepadd"><button type="button" class="link" data-sep="' . h($m) . '">' . t('Añadir separador') . '</button>';
            $todas = menu_claves($m);
            foreach ($sumar as $k2 => $ic2) if (empty($todas[$k2])) echo '<button type="button" class="link ico" data-pieza="' . h($k2) . '" data-menu="' . h($m) . '" title="' . h($pz[$k2]['label']) . '" aria-label="' . h($pz[$k2]['label']) . '">' . icon($ic2) . '</button>';
            echo '</p>';
            if ($m === 'usuario') echo "<small class=\"hint\">" . t('Es lo que sale al pulsar el icono de tu cuenta: en la barra de arriba o al final de la columna.') . "</small>";
        }
        echo "<small class=\"hint\">" . t('El pie de página lleva los enlaces fijos del sitio.') . "</small>";
        echo '<noscript><small class="hint">' . t('Los menús se cambian con el ratón: hace falta JavaScript.') . '</small></noscript>';
        echo '</div>';
        echo "<p class=\"colbtns\">" . ($campos
            ? "<button class=\"link\" name=\"reset\" value=\"menu_restablecer\">" . t('Volver al orden de Deltha') . "</button>"
            : "<form class=\"plain\" method=\"post\"><button class=\"link\" name=\"act\" value=\"menu_restablecer\">" . t('Volver al orden de Deltha') . "</button></form>") . "</p>";
        echo '</div>';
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
