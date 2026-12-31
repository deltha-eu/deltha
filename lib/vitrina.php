<?php
/** lib/vitrina.php — la publicidad que se lleva desde Jot Down, también en Deltha (migra-246, 31/12/2026, pedido por Ángel).
 *
 *  Deltha es una cabecera más («deltha») del gestor de anuncios de la red (plugin jd-vitrina del WordPress de Jot Down), pero está en
 *  otra máquina y no lee su base de datos: el cron (scripts/promocionar.php → vitrina_tick) pide cada vitrina_cada_min minutos a
 *  red.php los anuncios marcados para Deltha, **copia las imágenes a /media/vt** y devuelve los totales de impresiones y clics, que
 *  salen en el panel de Jot Down como los de cualquier cabecera. Qué se pinta y dónde se decide aquí, en admin → Publicidad:
 *    superior        1200×250, sobre la página, desde 721 px de ancho
 *    superior-movil   350×350, en el mismo sitio, hasta 720 px
 *    lateral          350×350, en la columna derecha (solo existe desde 1300 px); puede haber varios
 *  Cada hueco enseña un anuncio concreto o rota por peso los de un grupo. De un grupo solo entran los de la medida de la zona
 *  (vit_cabe), así que el mismo grupo puede llevar la versión de 1200 y la de 350.
 *
 *  Por qué copiar las imágenes: la política de seguridad de Deltha solo deja cargar imágenes propias (img-src 'self'), la IP de quien
 *  lee no llega a otro servidor y el nombre del fichero no lleva nada que un bloqueador reconozca. Por lo mismo solo viajan los
 *  anuncios de imagen con enlace: el HTML propio y el código de terceros no se pintan aquí.
 *
 *  Nada de lo que sale a la web lleva palabras de las listas de filtros: cajas .vt, contador /vt.php, script /app/vt.js.
 *  La clave con la que se firman las peticiones va fuera del repo y de la base de datos: sección [vitrina] de /etc/deltha/config.ini
 *  (clave) o, si no está, la variable de entorno VITRINA_CLAVE. */
declare(strict_types=1);

/** zona => [rótulo, medida, dónde se ve] */
const VIT_ZONAS = [
    'superior'       => ['Superior', '1200×250', 'sobre la página, desde 721 px de ancho (ordenador y tableta)'],
    'superior-movil' => ['Superior, móvil', '350×350', 'sobre la página, hasta 720 px de ancho'],
    'lateral'        => ['Lateral', '350×350', 'columna derecha: solo existe en ventanas de 1300 px o más y no sale en «sin distracciones» ni en los templates'],
];
const VIT_MAX_BYTES = 4000000;   // tope de una imagen de anuncio

function vit_cred(): array {
    $b = $GLOBALS['ini']['vitrina'] ?? [];
    return ['clave' => trim((string)($b['clave'] ?? (getenv('VITRINA_CLAVE') ?: '')))];
}
function vit_url(): string { $u = trim((string)cfg('vitrina_url', '')); return preg_match('~^https?://[^\s"\'<>]+$~i', $u) ? $u : ''; }
function vit_cabecera(): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)cfg('vitrina_cabecera', 'deltha'))) ?: 'deltha'; }
function vit_configurado(): bool { return vit_cred()['clave'] !== '' && vit_url() !== ''; }
function vit_on(): bool { return cfg('vitrina_on', '0') === '1'; }

/** ¿Tiene el anuncio la medida de la zona? superior: los anchos (≥ 700 px); las otras dos: los de hasta 500 px. */
function vit_cabe(array $p, string $zona): bool {
    $w = (int)($p['ancho'] ?? 0);
    if ($w <= 0) return false;
    return $zona === 'superior' ? $w >= 700 : $w <= 500;
}
/** ¿Está el anuncio para pintarse ahora? (vivo en el central, con la imagen copiada y en fecha) */
function vit_en_fecha(array $p, ?int $now = null): bool {
    $now = $now ?? time();
    if (!(int)$p['viva'] || (string)$p['fichero'] === '') return false;
    return !((int)$p['inicio'] && (int)$p['inicio'] > $now) && !((int)$p['fin'] && (int)$p['fin'] < $now);
}
/** Firma corta que acompaña a cada anuncio pintado: el contador no acepta identificadores inventados. */
function vit_firma(int $id, string $zona): string {
    global $DDD_SECRET;
    return substr(hash_hmac('sha256', "vt|$id|$zona", (string)$DDD_SECRET), 0, 10);
}
/** En admin y moderación no hay anuncios. */
function vit_pagina_sin(): bool { return (bool)preg_match('~/(admin|moderacion)(\.php)?$~', (string)($_SERVER['SCRIPT_NAME'] ?? '')); }

/** Lo que esta página puede pintar: huecos activos por zona y anuncios vivos. Una lectura por petición; vacío si está apagado,
 *  si no hay ningún hueco activo o si falta la migra-246. */
function vit_datos(): array {
    static $d = null; global $pdo;
    if ($d !== null) return $d;
    $d = ['huecos' => [], 'piezas' => []];
    if (!vit_on() || PHP_SAPI === 'cli' || vit_pagina_sin()) return $d;
    try {
        foreach ($pdo->query("SELECT hueco_id, zona, tipo, ref, tras FROM vit_huecos WHERE activo = 1 AND ref > 0 ORDER BY tras, hueco_id") as $h) $d['huecos'][$h['zona']][] = $h;
        if ($d['huecos']) foreach ($pdo->query("SELECT * FROM vit_piezas WHERE viva = 1 AND fichero <> ''") as $p) $d['piezas'][(int)$p['pieza_id']] = $p;
    } catch (Throwable $e) { $d = ['huecos' => [], 'piezas' => []]; }
    return $d;
}
/** El anuncio que le toca a un hueco: el fijado o, de un grupo, uno al azar por peso entre los de la medida de la zona.
 *  Un anuncio ya pintado en la página no se repite si hay otro candidato. */
function vit_elegir(array $h): ?array {
    static $vistos = [];
    $d = vit_datos(); $zona = (string)$h['zona']; $cand = [];
    if ($h['tipo'] === 'pieza') {
        $p = $d['piezas'][(int)$h['ref']] ?? null;
        if ($p && vit_en_fecha($p)) $cand[(int)$p['pieza_id']] = $p;
    } else {
        $g = ',' . (int)$h['ref'] . ',';
        foreach ($d['piezas'] as $id => $p) if (str_contains((string)$p['grupos'], $g) && vit_en_fecha($p) && vit_cabe($p, $zona)) $cand[$id] = $p;
    }
    if (!$cand) return null;
    $bolsa = array_diff_key($cand, $vistos) ?: $cand;
    $total = 0; foreach ($bolsa as $p) $total += max(1, (int)$p['peso']);
    $r = random_int(1, $total); $el = null;
    foreach ($bolsa as $id => $p) { $el = $p; $r -= max(1, (int)$p['peso']); if ($r <= 0) break; }
    $vistos[(int)$el['pieza_id']] = 1;
    return $el;
}
/** HTML de un anuncio. loading="lazy" a propósito: la caja de la otra medida va oculta por CSS y así su imagen no se descarga;
 *  con el ancho y el alto puestos, la página no salta al llegar. */
function vit_pieza_html(array $p, string $zona): string {
    $GLOBALS['VIT_PINTADO'] = true;
    $id = (int)$p['pieza_id'];
    $img = "<img src=\"/media/vt/" . h((string)$p['fichero']) . "\" alt=\"" . h((string)$p['alt'] !== '' ? (string)$p['alt'] : (string)$p['titulo']) . "\""
         . ((int)$p['ancho'] && (int)$p['alto'] ? " width=\"" . (int)$p['ancho'] . "\" height=\"" . (int)$p['alto'] . "\"" : '') . " loading=\"lazy\" decoding=\"async\">";
    $url = (string)$p['enlace'];
    if (preg_match('~^https?://~i', $url)) $img = "<a href=\"" . h($url) . "\"" . ((int)$p['pestana'] ? " target=\"_blank\"" : '') . " rel=\"noopener\">$img</a>";
    return "<div class=\"vt-i\" data-vt=\"$id.$zona." . vit_firma($id, $zona) . "\">$img</div>";
}
/** Las dos cajas de arriba (la ancha y la de móvil; el CSS enseña la que toca). '' si no hay nada que pintar. */
function vit_superior(): string {
    $d = vit_datos(); $out = '';
    foreach (['superior' => 'vt-a', 'superior-movil' => 'vt-b'] as $zona => $cls) {
        $h = $d['huecos'][$zona][0] ?? null;
        $p = $h ? vit_elegir($h) : null;
        if ($p) $out .= "<div class=\"vt $cls\">" . vit_pieza_html($p, $zona) . "</div>";
    }
    return $out;
}
/** Los huecos del lateral que van detrás de $n cajas (0 = antes de la primera). $resto = true: también los de más allá (tras la última). */
function vit_lateral(int $n, bool $resto = false): string {
    $out = '';
    foreach (vit_datos()['huecos']['lateral'] ?? [] as $h) {
        $t = (int)$h['tras'];
        if ($t !== $n && !($resto && $t > $n)) continue;
        $p = vit_elegir($h);
        if ($p) $out .= "<div class=\"vt vt-c\">" . vit_pieza_html($p, 'lateral') . "</div>";
    }
    return $out;
}
/** Hoja de estilos y contador, para el <head>. Solo si hay algún hueco activo. */
function vit_head(): string {
    if (!vit_datos()['huecos']) return '';
    return "<link rel=\"stylesheet\" href=\"/css/vt.css?v=" . DDD_CSS_VER . "\"><script src=\"/app/vt.js?v=" . DDD_CSS_VER . "\" defer></script>";
}

/* ---- contador ------------------------------------------------------- */

/** Suma impresiones ($col = 'vistas') o clics ('clics') de una lista «id.zona.firma,…». Lo llama public/vt.php. */
function vit_contar(PDO $pdo, string $lista, string $col, int $tope): int {
    if ($col !== 'vistas' && $col !== 'clics') return 0;
    $st = $pdo->prepare("INSERT INTO vit_dia (dia, pieza_id, zona, $col) VALUES (CURDATE(), ?, ?, 1) ON DUPLICATE KEY UPDATE $col = $col + 1");
    $hechos = []; $n = 0;
    foreach (array_slice(explode(',', $lista), 0, $tope) as $tok) {
        if (isset($hechos[$tok]) || !preg_match('/^(\d{1,9})\.([a-z-]{1,24})\.([a-f0-9]{10})$/', $tok, $m) || !isset(VIT_ZONAS[$m[2]])) continue;
        $hechos[$tok] = 1;
        if (!hash_equals(vit_firma((int)$m[1], $m[2]), $m[3])) continue;
        $st->execute([(int)$m[1], $m[2]]); $n++;
    }
    return $n;
}

/* ---- lectura del central y envío de estadísticas (cron) -------------- */

/** Una petición firmada a red.php. Devuelve la respuesta decodificada (['ok' => bool, …]); si falla, ['ok' => false, 'error' => motivo]. */
function vit_llamar(string $metodo = 'GET', string $cuerpo = ''): array {
    $clave = vit_cred()['clave']; $url = vit_url(); $cab = vit_cabecera(); $t = time();
    if ($clave === '') return ['ok' => false, 'error' => 'falta la clave: sección [vitrina] de /etc/deltha/config.ini (clave = "…")'];
    if ($url === '') return ['ok' => false, 'error' => 'falta la dirección: vitrina_url en admin → Publicidad'];
    $f = hash_hmac('sha256', "$cab.$t" . ($metodo === 'POST' ? ".$cuerpo" : ''), $clave);
    $ch = curl_init($url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['c' => $cab, 't' => $t, 'f' => $f]));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'Deltha/1.0 (+https://deltha.eu)', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    if ($metodo === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $cuerpo); curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json', 'Content-Type: application/json']); }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) return ['ok' => false, 'error' => $err ?: 'sin respuesta'];
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) return ['ok' => false, 'error' => "HTTP $code, y la respuesta no es JSON (¿la dirección es la de red.php?, ¿un cortafuegos por delante?)"];
    if (empty($j['ok'])) return ['ok' => false, 'error' => "HTTP $code: " . (string)($j['error'] ?? 'rechazada')];
    return $j;
}
/** Descarga la imagen de un anuncio y la guarda en /media/vt. Devuelve [fichero, ancho, alto] o lanza RuntimeException con el motivo. */
function vit_copiar_imagen(string $url): array {
    require_once __DIR__ . '/imagen.php';
    if (!preg_match('~^https?://~i', $url)) throw new RuntimeException('la imagen no es una dirección http(s)');
    $bytes = http_get($url, 20, VIT_MAX_BYTES);
    if ($bytes === null || $bytes === '') throw new RuntimeException('no se pudo descargar la imagen');
    return vit_guardar_imagen($bytes);
}
/** Guarda los bytes tal cual llegan (JPEG, PNG, GIF o WebP; un GIF animado sigue animado): no se recomprime ni se recorta. */
function vit_guardar_imagen(string $bytes): array {
    $info = @getimagesizefromstring($bytes);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? '';
    if (!$info || $ext === '' || $info[0] < 20 || $info[1] < 20) throw new RuntimeException('no es una imagen JPEG, PNG, GIF o WebP');
    $dir = DDD_MEDIA_DIR . '/vt';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('no se puede crear /media/vt');
    $nombre = bin2hex(random_bytes(12)) . '.' . $ext;
    if (@file_put_contents("$dir/$nombre", $bytes) === false) throw new RuntimeException('no se puede escribir en /media/vt');
    return [$nombre, min(65535, (int)$info[0]), min(65535, (int)$info[1])];
}
function vit_borrar_imagen(string $f): void {
    if (preg_match('/^[a-f0-9]{24}\.(jpg|png|gif|webp)$/', $f)) @unlink(DDD_MEDIA_DIR . '/vt/' . $f);
}
/** Trae del central los anuncios y los grupos y deja vit_piezas y vit_grupos como están allí. Devuelve una línea de resumen;
 *  lanza RuntimeException si el central no responde (y entonces no se toca nada: se sigue pintando lo último que se leyó). */
function vit_sincronizar(PDO $pdo): string {
    $j = vit_llamar('GET');
    if (empty($j['ok'])) throw new RuntimeException((string)($j['error'] ?? 'error'));
    $act = []; foreach ($pdo->query("SELECT * FROM vit_piezas") as $p) $act[(int)$p['pieza_id']] = $p;
    $up = $pdo->prepare("INSERT INTO vit_piezas (pieza_id, titulo, origen, fichero, ancho, alto, enlace, alt, peso, inicio, fin, pestana, grupos, viva, error, actualizada)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,NOW()) ON DUPLICATE KEY UPDATE titulo = VALUES(titulo), origen = VALUES(origen), fichero = VALUES(fichero), ancho = VALUES(ancho),
        alto = VALUES(alto), enlace = VALUES(enlace), alt = VALUES(alt), peso = VALUES(peso), inicio = VALUES(inicio), fin = VALUES(fin), pestana = VALUES(pestana),
        grupos = VALUES(grupos), viva = 1, error = VALUES(error), actualizada = NOW()");
    $vistas = []; $nuevas = 0; $fallos = 0;
    foreach ((array)($j['piezas'] ?? []) as $a) {
        $id = (int)($a['id'] ?? 0); if ($id <= 0) continue;
        $vistas[$id] = 1;
        $origen = mb_substr(trim((string)($a['imagen'] ?? '')), 0, 500);
        $ya = $act[$id] ?? null;
        $fichero = (string)($ya['fichero'] ?? ''); $w = (int)($ya['ancho'] ?? 0); $hh = (int)($ya['alto'] ?? 0); $error = '';
        $falta = $fichero === '' || !is_file(DDD_MEDIA_DIR . '/vt/' . $fichero);
        if (!$ya || $ya['origen'] !== $origen || $falta) {
            try {
                [$nf, $w, $hh] = vit_copiar_imagen($origen);
                if ($fichero !== '') vit_borrar_imagen($fichero);
                $fichero = $nf; $nuevas++;
            } catch (Throwable $e) { $error = mb_substr($e->getMessage(), 0, 190); $fallos++; if ($falta) $fichero = ''; }
        }
        $gr = array_values(array_unique(array_filter(array_map('intval', (array)($a['grupos'] ?? [])))));
        $grupos = mb_substr($gr ? ',' . implode(',', $gr) . ',' : '', 0, 255);
        $up->execute([$id, mb_substr((string)($a['titulo'] ?? ''), 0, 190), $origen, $fichero, $w, $hh, mb_substr(trim((string)($a['enlace'] ?? '')), 0, 1000),
            mb_substr((string)($a['alt'] ?? ''), 0, 255), max(1, min(255, (int)($a['peso'] ?? 5))), max(0, (int)($a['inicio'] ?? 0)), max(0, (int)($a['fin'] ?? 0)),
            empty($a['pestana']) ? 0 : 1, $grupos, $error]);
    }
    // lo que ya no viene: se deja de pintar y se borra su imagen; la fila queda para que las estadísticas tengan nombre
    $fuera = 0;
    foreach ($act as $id => $p) {
        if (isset($vistas[$id]) || !(int)$p['viva']) continue;
        vit_borrar_imagen((string)$p['fichero']);
        $pdo->prepare("UPDATE vit_piezas SET viva = 0, fichero = '', actualizada = NOW() WHERE pieza_id = ?")->execute([$id]);
        $fuera++;
    }
    $pdo->exec("UPDATE vit_grupos SET vivo = 0");
    $ug = $pdo->prepare("INSERT INTO vit_grupos (grupo_id, nombre, vivo) VALUES (?,?,1) ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), vivo = 1");
    foreach ((array)($j['grupos'] ?? []) as $g) if ((int)($g['id'] ?? 0) > 0) $ug->execute([(int)$g['id'], mb_substr((string)($g['nombre'] ?? ''), 0, 190)]);
    $n = count($vistas);
    return "$n anuncios" . ($nuevas ? ", $nuevas imágenes copiadas" : '') . ($fuera ? ", $fuera retirados" : '') . ($fallos ? ", $fallos SIN IMAGEN (ver admin → Publicidad)" : '')
         . ((int)($j['no_imagen'] ?? 0) ? ', ' . (int)$j['no_imagen'] . ' marcados para Deltha que no son de imagen y no se pintan' : '');
}
/** Manda al central los totales de hoy y de los dos días anteriores (son totales, no sumas: repetirlo no duplica). */
function vit_enviar_dias(PDO $pdo): string {
    $dias = [];
    foreach ($pdo->query("SELECT dia, pieza_id, zona, vistas, clics FROM vit_dia WHERE dia >= CURDATE() - INTERVAL 2 DAY") as $r)
        $dias[] = ['d' => (string)$r['dia'], 'p' => (int)$r['pieza_id'], 'z' => (string)$r['zona'], 'v' => (int)$r['vistas'], 'c' => (int)$r['clics']];
    if (!$dias) return 'sin estadísticas que enviar';
    $j = vit_llamar('POST', (string)json_encode(['dias' => $dias]));
    if (empty($j['ok'])) throw new RuntimeException('estadísticas: ' . (string)($j['error'] ?? 'error'));
    return (int)($j['filas'] ?? 0) . ' filas de estadísticas enviadas';
}
function vit_cfg_set(PDO $pdo, string $k, string $v): void {
    $pdo->prepare("UPDATE config SET cvalue = ? WHERE ckey = ?")->execute([mb_substr($v, 0, 250), $k]);
    $GLOBALS['CFG'][$k] = $v;
}
/** Pasada del cron (cada minuto): cada vitrina_cada_min minutos lee los anuncios y devuelve las estadísticas. $force: ahora. */
function vitrina_tick(PDO $pdo, bool $force = false): array {
    if (!$force && (!vit_on() || !vit_configurado())) return [];
    $cada = max(1, (int)cfg('vitrina_cada_min', 5)) * 60;
    if (!$force && time() - (int)cfg('vitrina_leido', 0) < $cada - 20) return [];
    vit_cfg_set($pdo, 'vitrina_leido', (string)time());
    $out = [];
    try {
        $l = vit_sincronizar($pdo);
        try { $l .= '; ' . vit_enviar_dias($pdo); } catch (Throwable $e) { $l .= '; ERROR ' . $e->getMessage(); }
        vit_cfg_set($pdo, 'vitrina_estado', date('d/m H:i') . ' · ' . $l);
        if ($force || str_contains($l, 'copiadas') || str_contains($l, 'retirados') || str_contains($l, 'ERROR') || str_contains($l, 'SIN IMAGEN')) $out[] = "publicidad: $l";
    } catch (Throwable $e) {
        vit_cfg_set($pdo, 'vitrina_estado', date('d/m H:i') . ' · ERROR: ' . $e->getMessage());
        $out[] = 'publicidad: ERROR ' . $e->getMessage();
    }
    return $out;
}
