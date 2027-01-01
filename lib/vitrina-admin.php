<?php
/** lib/vitrina-admin.php — admin → Publicidad (migra-246): conexión con el gestor de anuncios de Jot Down, huecos, anuncios
 *  recibidos y estadísticas. Lo carga public/admin.php; la parte pública está en lib/vitrina.php. */
declare(strict_types=1);
require_once __DIR__ . '/vitrina.php';

/** Acciones de la pestaña (act = vit_cfg | vit_leer | vit_huecos). Añade a $out lo que haya que contar. */
function vit_admin_post(PDO $pdo, string $act, array &$out): void {
    if ($act === 'vit_cfg') {
        $url = trim((string)($_POST['vitrina_url'] ?? ''));
        if ($url !== '' && !preg_match('~^https://[^\s"\'<>]+$~i', $url)) { $out[] = 'La dirección tiene que empezar por https:// (es la de red.php, tal como sale en Jot Down → Anuncios → Ajustes).'; return; }
        $cab = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim((string)($_POST['vitrina_cabecera'] ?? '')))) ?: 'deltha';
        vit_cfg_set($pdo, 'vitrina_url', $url);
        vit_cfg_set($pdo, 'vitrina_cabecera', mb_substr($cab, 0, 36));
        vit_cfg_set($pdo, 'vitrina_cada_min', (string)max(1, min(120, (int)($_POST['vitrina_cada_min'] ?? 5))));
        vit_cfg_set($pdo, 'vitrina_on', ($_POST['vitrina_on'] ?? '0') === '1' ? '1' : '0');
        $out[] = 'Publicidad: ajustes guardados.' . (vit_on() && !vit_configurado() ? ' Está encendida pero falta ' . (vit_url() === '' ? 'la dirección' : 'la clave en [vitrina] de config.ini') . ': no se leerá nada.' : '');
    } elseif ($act === 'vit_leer') {
        $l = vitrina_tick($pdo, true);
        $out[] = $l ? implode("\n", $l) : 'Publicidad: nada que leer.';
    } elseif ($act === 'vit_huecos') {
        $grupos = array_map('intval', $pdo->query("SELECT grupo_id FROM vit_grupos")->fetchAll(PDO::FETCH_COLUMN));
        $piezas = array_map('intval', $pdo->query("SELECT pieza_id FROM vit_piezas")->fetchAll(PDO::FETCH_COLUMN));
        $up = $pdo->prepare("UPDATE vit_huecos SET activo = ?, tipo = ?, ref = ?, tras = ? WHERE hueco_id = ?");
        foreach ($pdo->query("SELECT hueco_id, zona FROM vit_huecos")->fetchAll() as $h) {
            $id = (int)$h['hueco_id'];
            if (!isset($_POST['que'][$id])) continue;
            if ($h['zona'] === 'lateral' && (string)($_POST['quitar'] ?? '') === (string)$id) { $pdo->prepare("DELETE FROM vit_huecos WHERE hueco_id = ?")->execute([$id]); continue; }
            $tipo = 'grupo'; $ref = 0;
            if (preg_match('/^([gp]):(\d+)$/', (string)$_POST['que'][$id], $m)) {
                if ($m[1] === 'g' && in_array((int)$m[2], $grupos, true)) { $tipo = 'grupo'; $ref = (int)$m[2]; }
                if ($m[1] === 'p' && in_array((int)$m[2], $piezas, true)) { $tipo = 'pieza'; $ref = (int)$m[2]; }
            }
            $activo = !empty($_POST['on'][$id]) && $ref > 0 ? 1 : 0;
            $up->execute([$activo, $tipo, $ref, $h['zona'] === 'lateral' ? max(0, min(30, (int)($_POST['tras'][$id] ?? 0))) : 0, $id]);
        }
        if (isset($_POST['nuevo'])) {
            if ((int)$pdo->query("SELECT COUNT(*) FROM vit_huecos WHERE zona = 'lateral'")->fetchColumn() >= 10) $out[] = 'Publicidad: diez huecos en el lateral son el tope.';
            else $pdo->exec("INSERT INTO vit_huecos (zona, activo, tipo, ref, tras) VALUES ('lateral', 0, 'grupo', 0, 0)");
        }
        $out[] = 'Publicidad: huecos guardados.';
    }
}

/** La pestaña. $T: el campo oculto que devuelve a esta pestaña. */
function vit_admin_tab(PDO $pdo, string $T): void {
    try { $pdo->query("SELECT 1 FROM vit_huecos LIMIT 1"); }
    catch (Throwable $e) { echo "<h3>Publicidad</h3><p class=\"error\">Falta la migra-246 (<code>sql/migra-246-vitrina.sql</code>).</p>"; return; }
    // los dos huecos de arriba existen siempre (uno por zona); del lateral, los que se quieran
    foreach (['superior', 'superior-movil'] as $z) {
        $q = $pdo->prepare("SELECT COUNT(*) FROM vit_huecos WHERE zona = ?"); $q->execute([$z]);
        if (!(int)$q->fetchColumn()) $pdo->prepare("INSERT INTO vit_huecos (zona) VALUES (?)")->execute([$z]);
    }
    $piezas = $pdo->query("SELECT * FROM vit_piezas ORDER BY viva DESC, titulo")->fetchAll();
    $grupos = $pdo->query("SELECT * FROM vit_grupos WHERE vivo = 1 ORDER BY nombre")->fetchAll();
    $huecos = $pdo->query("SELECT * FROM vit_huecos ORDER BY FIELD(zona, 'superior', 'superior-movil', 'lateral'), tras, hueco_id")->fetchAll();
    $now = time();

    echo "<h3>Publicidad</h3><p><small>Los anuncios se crean y se llevan en <b>Jot Down → Anuncios</b>, como los de las demás cabeceras: allí se marca cuáles salen en Deltha (cabecera «" . h(vit_cabecera()) . "») y allí están sus estadísticas y los informes de anunciante. Aquí solo se decide <b>en qué huecos</b> se pintan. Deltha lee los anuncios cada pocos minutos, copia las imágenes a su servidor y devuelve las impresiones y los clics. Solo valen los anuncios de <b>imagen con enlace</b>: el HTML propio y el código de terceros no se pintan en Deltha.</small></p>";

    // --- conexión ---
    $clave = vit_cred()['clave'] !== '';
    echo "<h4>Conexión con el gestor</h4><form method=\"post\">$T<input type=\"hidden\" name=\"act\" value=\"vit_cfg\"><table>";
    echo "<tr><td><b>Publicidad</b><br><small>Apagada no se pinta ningún hueco ni se lee nada.</small></td><td style=\"width:55%\"><select name=\"vitrina_on\"><option value=\"1\"" . (vit_on() ? ' selected' : '') . ">encendida</option><option value=\"0\"" . (vit_on() ? '' : ' selected') . ">apagada</option></select></td></tr>";
    echo "<tr><td><b>Dirección</b><br><small>La de <code>red.php</code>: Jot Down → Anuncios → Ajustes → «Cabeceras de fuera».</small></td><td><input type=\"text\" name=\"vitrina_url\" value=\"" . h((string)cfg('vitrina_url', '')) . "\" placeholder=\"https://www.jotdown.es/wp-content/plugins/jd-vitrina/red.php\" style=\"width:100%\"></td></tr>";
    echo "<tr><td><b>Cabecera</b><br><small>La clave con la que Deltha está dada de alta allí.</small></td><td><input type=\"text\" name=\"vitrina_cabecera\" value=\"" . h(vit_cabecera()) . "\" style=\"width:140px\"></td></tr>";
    echo "<tr><td><b>Clave</b><br><small>No se guarda aquí: va en <code>/etc/deltha/config.ini</code>, sección <code>[vitrina]</code>, línea <code>clave = \"…\"</code>.</small></td><td>" . ($clave ? 'puesta' : '<b>falta</b>') . "</td></tr>";
    echo "<tr><td><b>Leer cada</b></td><td><input type=\"number\" name=\"vitrina_cada_min\" min=\"1\" max=\"120\" value=\"" . max(1, (int)cfg('vitrina_cada_min', 5)) . "\" style=\"width:70px\"> minutos</td></tr>";
    echo "<tr><td><b>Última lectura</b></td><td>" . ((string)cfg('vitrina_estado', '') !== '' ? h((string)cfg('vitrina_estado')) : 'todavía ninguna') . "</td></tr>";
    echo "</table><p><button class=\"btn\">Guardar</button></p></form>";
    echo "<form method=\"post\">$T<input type=\"hidden\" name=\"act\" value=\"vit_leer\"><p><button class=\"btn\">Leer los anuncios ahora</button> <small>Lo hace solo el cron; esto es para no esperar tras un cambio en Jot Down.</small></p></form>";

    // --- huecos ---
    $cuenta = function (array $h, string $zona) use ($piezas, $now): array {   // [los que se pintarían ahora, los del grupo que no son de la medida]
        $si = 0; $no = 0;
        foreach ($piezas as $p) {
            if ($h['tipo'] === 'pieza') { if ((int)$p['pieza_id'] === (int)$h['ref']) { vit_en_fecha($p, $now) ? $si++ : $no++; } continue; }
            if (!str_contains((string)$p['grupos'], ',' . (int)$h['ref'] . ',') || !vit_en_fecha($p, $now)) continue;
            vit_cabe($p, $zona) ? $si++ : $no++;
        }
        return [$si, $no];
    };
    echo "<h4>Huecos</h4><p><small>Cada hueco enseña <b>un anuncio</b> fijo o <b>un grupo</b>, del que rota los anuncios según su peso. De un grupo solo entran los de la medida del hueco (arriba, los de 700 px de ancho o más; en móvil y en el lateral, los de hasta 500), así que el mismo grupo puede llevar la pieza de 1200 y la de 350. Un hueco sin nada que pintar no ocupa sitio.</small></p>";
    echo "<form method=\"post\">$T<input type=\"hidden\" name=\"act\" value=\"vit_huecos\"><table><tr><th>Hueco</th><th>Activo</th><th>Qué enseña</th><th>Ahora</th><th></th></tr>";
    foreach ($huecos as $h) {
        $id = (int)$h['hueco_id']; $z = (string)$h['zona']; [$nom, $medida, $donde] = VIT_ZONAS[$z];
        $sel = (int)$h['ref'] ? ($h['tipo'] === 'pieza' ? 'p:' : 'g:') . (int)$h['ref'] : '';
        echo "<tr><td><b>" . h($nom) . "</b> · $medida<br><small>" . h($donde) . "</small></td>";
        echo "<td><input type=\"checkbox\" name=\"on[$id]\" value=\"1\"" . ((int)$h['activo'] ? ' checked' : '') . "></td>";
        echo "<td><select name=\"que[$id]\" style=\"max-width:340px\"><option value=\"\">— nada —</option><optgroup label=\"Un grupo\">";
        foreach ($grupos as $g) echo "<option value=\"g:" . (int)$g['grupo_id'] . "\"" . ($sel === 'g:' . (int)$g['grupo_id'] ? ' selected' : '') . ">" . h((string)$g['nombre']) . "</option>";
        echo "</optgroup><optgroup label=\"Un anuncio\">";
        foreach ($piezas as $p) {
            if (!(int)$p['viva'] && $sel !== 'p:' . (int)$p['pieza_id']) continue;
            echo "<option value=\"p:" . (int)$p['pieza_id'] . "\"" . ($sel === 'p:' . (int)$p['pieza_id'] ? ' selected' : '') . ">" . h((string)$p['titulo']) . " · " . (int)$p['ancho'] . "×" . (int)$p['alto'] . ((int)$p['viva'] ? '' : ' (retirado)') . "</option>";
        }
        echo "</optgroup></select>";
        if ($z === 'lateral') echo "<br><small>detrás de <input type=\"number\" name=\"tras[$id]\" min=\"0\" max=\"30\" value=\"" . (int)$h['tras'] . "\" style=\"width:56px\"> cajas de la columna (0 = arriba del todo)</small>";
        echo "</td><td>";
        if (!(int)$h['ref']) echo "<small>sin elegir</small>";
        else {
            [$si, $no] = $cuenta($h, $z);
            echo $si ? "$si " . ($si === 1 ? 'anuncio' : 'anuncios') : "<b>nada que pintar</b>";
            if ($h['tipo'] === 'grupo' && $no) echo "<br><small>$no del grupo no son de esta medida</small>";
            if ($h['tipo'] === 'pieza') foreach ($piezas as $p) if ((int)$p['pieza_id'] === (int)$h['ref'] && (int)$p['ancho'] && !vit_cabe($p, $z)) echo "<br><small><b>ojo:</b> mide " . (int)$p['ancho'] . "×" . (int)$p['alto'] . ", no $medida</small>";
        }
        echo "</td><td>" . ($z === 'lateral' ? "<button class=\"btn sm\" name=\"quitar\" value=\"$id\" title=\"quitar este hueco\">quitar</button>" : '') . "</td></tr>";
    }
    echo "</table><p><button class=\"btn\">Guardar huecos</button> <button class=\"btn\" name=\"nuevo\" value=\"1\">Guardar y añadir un hueco en el lateral</button></p></form>";

    // --- anuncios recibidos ---
    $gn = []; foreach ($pdo->query("SELECT grupo_id, nombre FROM vit_grupos") as $g) $gn[(int)$g['grupo_id']] = (string)$g['nombre'];
    $vivas = array_filter($piezas, fn($p) => (int)$p['viva'] === 1);
    echo "<h4>Anuncios recibidos (" . count($vivas) . ")</h4>";
    if (!$vivas) echo "<p><small>Ninguno todavía. En Jot Down → Anuncios, marca para la cabecera «" . h(vit_cabecera()) . "» los que deban salir aquí y pulsa «Leer los anuncios ahora».</small></p>";
    else {
        echo "<table><tr><th></th><th>Anuncio</th><th>Medida</th><th>Grupos</th><th>Fechas</th><th>Peso</th></tr>";
        foreach ($vivas as $p) {
            $gs = []; foreach (array_filter(explode(',', (string)$p['grupos'])) as $g) $gs[] = $gn[(int)$g] ?? "#$g";
            $f = ((int)$p['inicio'] ? date('d/m/y', (int)$p['inicio']) : '…') . ' – ' . ((int)$p['fin'] ? date('d/m/y', (int)$p['fin']) : '…');
            $estado = (string)$p['fichero'] === '' ? '<b>sin imagen</b>: ' . h((string)$p['error']) : (vit_en_fecha($p, $now) ? '' : 'fuera de fecha');
            echo "<tr><td>" . ((string)$p['fichero'] !== '' ? "<img src=\"/media/vt/" . h((string)$p['fichero']) . "\" alt=\"\" style=\"max-height:48px;max-width:150px;display:block\" loading=\"lazy\">" : '') . "</td>"
               . "<td><b>" . h((string)$p['titulo']) . "</b> <small>#" . (int)$p['pieza_id'] . "</small><br><small>" . h(mb_strimwidth((string)$p['enlace'], 0, 70, '…')) . ($estado !== '' ? "<br>$estado" : '') . "</small></td>"
               . "<td>" . ((int)$p['ancho'] ? (int)$p['ancho'] . "×" . (int)$p['alto'] : '—') . "</td><td><small>" . h(implode(', ', $gs)) . "</small></td><td><small>$f</small></td><td>" . (int)$p['peso'] . "</td></tr>";
        }
        echo "</table>";
    }

    // --- estadísticas ---
    $dias = max(1, min(365, (int)($_GET['d'] ?? 30)));
    $st = $pdo->prepare("SELECT d.pieza_id, d.zona, SUM(d.vistas) v, SUM(d.clics) c, p.titulo FROM vit_dia d LEFT JOIN vit_piezas p ON p.pieza_id = d.pieza_id
                         WHERE d.dia > CURDATE() - INTERVAL ? DAY GROUP BY d.pieza_id, d.zona, p.titulo ORDER BY v DESC");
    $st->execute([$dias]); $filas = $st->fetchAll();
    echo "<h4>Impresiones y clics en Deltha</h4><p><small>";
    foreach ([7 => '7 días', 30 => '30 días', 90 => '90 días', 365 => 'un año'] as $n => $l) echo $n === $dias ? "<b>$l</b> · " : "<a href=\"/admin?t=publicidad&amp;d=$n\">$l</a> · ";
    echo "Impresión = al menos medio anuncio ha entrado en pantalla, una vez por página. Las mismas cifras llegan al panel de Jot Down, que es donde están los informes y el CSV.</small></p>";
    if (!$filas) echo "<p><small>Sin datos en ese periodo.</small></p>";
    else {
        echo "<table><tr><th>Anuncio</th><th>Hueco</th><th>Impresiones</th><th>Clics</th><th>CTR</th></tr>"; $tv = 0; $tc = 0;
        foreach ($filas as $r) {
            $tv += (int)$r['v']; $tc += (int)$r['c'];
            echo "<tr><td>" . h((string)($r['titulo'] ?? '#' . $r['pieza_id'])) . "</td><td>" . h(VIT_ZONAS[$r['zona']][0] ?? (string)$r['zona']) . "</td><td>" . number_format((int)$r['v'], 0, ',', '.') . "</td><td>" . number_format((int)$r['c'], 0, ',', '.') . "</td><td>" . ((int)$r['v'] ? number_format(100 * (int)$r['c'] / (int)$r['v'], 2, ',', '.') . ' %' : '—') . "</td></tr>";
        }
        echo "<tr><td><b>Total</b></td><td></td><td><b>" . number_format($tv, 0, ',', '.') . "</b></td><td><b>" . number_format($tc, 0, ',', '.') . "</b></td><td><b>" . ($tv ? number_format(100 * $tc / $tv, 2, ',', '.') . ' %' : '—') . "</b></td></tr></table>";
    }
}
