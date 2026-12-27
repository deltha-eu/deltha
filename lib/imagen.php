<?php
/** lib/imagen.php — foto del envio: subida del usuario o og:image; recorte a WxH y JPEG limpio (sin EXIF).
 *  Formatos de entrada: los de GD (JPEG, PNG, GIF, WebP, BMP) y AVIF (ver imagen_decodificar()). */
declare(strict_types=1);

/** ¿Son bytes de un AVIF? Contenedor ISOBMFF: caja `ftyp` en el byte 4 y marca avif/avis entre las marcas (mayor o compatibles). */
function imagen_es_avif(string $bytes): bool {
    return strlen($bytes) > 16 && substr($bytes, 4, 4) === 'ftyp' && preg_match('/avi[fs]/', substr($bytes, 8, 40)) === 1;
}

/** Primer ejecutable existente de la lista (o de la clave de config), como curl_impersonate_bin(). */
function imagen_bin(string $cfgKey, array $cands): ?string {
    static $cache = [];
    if (!array_key_exists($cfgKey, $cache)) {
        $cache[$cfgKey] = null;
        foreach (array_merge([cfg($cfgKey, '')], $cands) as $c) {
            if ($c && is_executable($c)) { $cache[$cfgKey] = $c; break; }
        }
    }
    return $cache[$cfgKey];
}

/** Decodifica bytes de imagen a un recurso GD, o null. Lo que entiende imagecreatefromstring (JPEG, PNG, GIF, WebP, BMP…)
 *  y ademas AVIF (cada vez mas habitual en los RSS de los medios): 1) GD compilado con libavif (imagecreatefromavif, PHP 8.1+);
 *  2) si no, `avifdec` o ImageMagick (`magick`/`convert`) si estan instalados, pasando por un PNG temporal.
 *  $como, si se pasa, recibe el metodo que funciono (para el diagnostico de admin). */
function imagen_decodificar(string $bytes, ?string &$como = null): ?GdImage {
    $como = 'gd';
    $img = @imagecreatefromstring($bytes);
    if ($img) return $img;
    if (!imagen_es_avif($bytes)) { $como = null; return null; }
    $tmp = tempnam(sys_get_temp_dir(), 'ddd-avif-');
    if ($tmp === false || @file_put_contents($tmp, $bytes) === false) { $como = null; return null; }
    $png = $tmp . '.png';
    try {
        if (function_exists('imagecreatefromavif')) {
            $como = 'gd/libavif';
            if ($img = @imagecreatefromavif($tmp)) return $img;
        }
        $cmds = [];
        if ($b = imagen_bin('avifdec', ['/usr/bin/avifdec', '/usr/local/bin/avifdec'])) $cmds['avifdec'] = escapeshellarg($b) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($png);
        if ($b = imagen_bin('imagemagick', ['/usr/bin/magick', '/usr/local/bin/magick', '/usr/bin/convert', '/usr/local/bin/convert'])) $cmds['imagemagick'] = escapeshellarg($b) . ' ' . escapeshellarg('avif:' . $tmp) . ' ' . escapeshellarg('png:' . $png);
        foreach ($cmds as $como => $cmd) {
            @shell_exec($cmd . ' >/dev/null 2>&1');
            if (is_file($png) && filesize($png) > 0 && ($img = @imagecreatefrompng($png))) return $img;
        }
        $como = null;
        return null;
    } finally {
        @unlink($tmp); @unlink($png);
    }
}

/** Tope real de una foto subida: img_max_bytes o, si PHP admite menos (upload_max_filesize / post_max_size), eso; asi el aviso
 *  no promete un maximo que el servidor descarta antes de llegar aqui (25/10/2026). */
function imagen_max_bytes(): int {
    $max = (int)cfg('img_max_bytes', 6000000);
    foreach (['upload_max_filesize', 'post_max_size'] as $k) {
        $v = trim((string)ini_get($k));
        if ($v === '' || $v === '0' || $v === '-1') continue;
        $n = (int)$v; $u = strtolower(substr($v, -1));
        if ($u === 'g') $n *= 1 << 30; elseif ($u === 'm') $n *= 1 << 20; elseif ($u === 'k') $n *= 1 << 10;
        if ($n > 0 && $n < $max) $max = $n;
    }
    return $max;
}
/** El tope en MB redondeado, para los avisos. */
function imagen_max_mb(): int { return max(1, (int)round(imagen_max_bytes() / 1000000)); }

/** Devuelve nombre de fichero guardado en /media o null.
 *  $recortar = false: la foto entera, sin recortar a la proporcion del sitio (img_w:img_h), solo encajada en esa caja. Lo usa la
 *  miniatura de YouTube (29/10/2026): es 16:9 y recortarla a 4:3 se comia los lados del poster. */
function imagen_desde_bytes(string $bytes, bool $recortar = true): ?string {
    if (strlen($bytes) < 100 || strlen($bytes) > (int)cfg('img_max_bytes', 6000000)) return null;
    $src = imagen_decodificar($bytes);
    if (!$src) return null;
    $W = (int)cfg('img_w', 1200); $H = (int)cfg('img_h', 900);
    $sw = imagesx($src); $sh = imagesy($src);
    if ($sw < 240 || $sh < 180) { imagedestroy($src); return null; }   // demasiado pequena (icono, logo)

    // recorte centrado a proporcion W:H
    $ratio = $W / $H;
    if ($sw / $sh > $ratio) { $cw = (int)round($sh * $ratio); $ch = $sh; $cx = intdiv($sw - $cw, 2); $cy = 0; }
    else                    { $cw = $sw; $ch = (int)round($sw / $ratio); $cx = 0; $cy = intdiv($sh - $ch, 2); }
    $dw = $W; $dh = $H;
    if (!$recortar) {   // entera: la caja manda (cabe a lo ancho o a lo alto) y la proporcion se queda como estaba
        $k = min($W / $sw, $H / $sh);
        $cw = $sw; $ch = $sh; $cx = 0; $cy = 0;
        $dw = max(1, (int)round($sw * $k)); $dh = max(1, (int)round($sh * $k));
    }

    $dst = imagecreatetruecolor($dw, $dh);
    imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $dw, $dh, $cw, $ch);
    imagedestroy($src);

    $name = bin2hex(random_bytes(12)) . '.jpg';
    if (!is_dir(DDD_MEDIA_DIR)) mkdir(DDD_MEDIA_DIR, 0775, true);
    $ok = imagejpeg($dst, DDD_MEDIA_DIR . '/' . $name, 82);   // GD no escribe EXIF: la foto sale limpia
    imagedestroy($dst);
    return $ok ? $name : null;
}

/** Imagen de un comentario (migra-166, 20/10/2026): sin recorte, reducida a comment_image_px de lado largo, JPG sin EXIF, en
 *  /media/c/AAAA/MM/<nombre>.jpg (carpeta por mes). Devuelve la ruta relativa a /media o null. $err recibe el motivo si se intento y fallo. */
function imagen_comentario_desde_subida(array $file, ?string &$err = null): ?string {
    $err = null;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if (($ie = imagen_subida_error_basico($file)) !== null) { $err = $ie; return null; }
    $bytes = file_get_contents($file['tmp_name']);
    $src = $bytes === false ? null : imagen_decodificar($bytes);
    if (!$src) { $err = t('La imagen no es válida: vale JPG, PNG, WebP o AVIF.'); return null; }
    $sw = imagesx($src); $sh = imagesy($src);
    // minimo por lado: config comment_image_min_px (40). Era 120×120 fijo y dejaba fuera recortes de pantalla estrechos, que es justo
    // lo que se pega para enseñar un detalle (20/12/2026, lo aviso Vorotas: una captura de 62×301). Sigue fuera lo diminuto (iconos, pixeles sueltos).
    $min = max(8, (int)cfg('comment_image_min_px', 40));
    if ($sw < $min || $sh < $min) { imagedestroy($src); $err = t('La imagen es demasiado pequeña (%d×%d): hace falta al menos %d px por lado.', $sw, $sh, $min); return null; }
    $max = max(400, (int)cfg('comment_image_px', 1000));
    $k = min(1, $max / max($sw, $sh));
    $w = max(1, (int)round($sw * $k)); $hh = max(1, (int)round($sh * $k));
    $dst = imagecreatetruecolor($w, $hh);
    $white = imagecolorallocate($dst, 255, 255, 255); imagefill($dst, 0, 0, $white);   // PNG con transparencia: fondo blanco, no negro
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $hh, $sw, $sh);
    imagedestroy($src);
    $rel = 'c/' . date('Y/m');
    $dir = DDD_MEDIA_DIR . '/' . $rel;
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = bin2hex(random_bytes(10)) . '.jpg';
    $ok = imagejpeg($dst, "$dir/$name", 80);
    imagedestroy($dst);
    if (!$ok) { $err = t('La imagen no se ha podido guardar. Prueba con otra.'); return null; }
    return "$rel/$name";
}
/** Variantes del icono del sitio a partir de una imagen cuadrada (admin → Logo): <base>-64 (favicon), -180 (iOS), -192 y -512 (PWA)
 *  y -512m (maskable: el icono al 80 % sobre blanco, para que Android lo recorte sin comerselo). Devuelve false si no pudo escribir.
 *  El favicon y el de iOS llevan fondo blanco (20/12/2026): un icono oscuro con transparencia no se distingue en la pestaña de un
 *  navegador en tema oscuro (lo aviso Vorotas), e iOS pinta de negro la transparencia. El favicon, con las esquinas redondeadas.
 *  Un icono que ya trae su fondo queda igual, salvo esas esquinas. Los de 192 y 512 conservan la transparencia. */
function imagen_icono_variantes(GdImage $src, string $dir, string $base): bool {
    $sw = imagesx($src); $sh = imagesy($src);
    $side = min($sw, $sh); $cx = intdiv($sw - $side, 2); $cy = intdiv($sh - $side, 2);
    foreach ([192 => '192', 512 => '512'] as $px => $suf) {
        $dst = imagecreatetruecolor($px, $px); imagealphablending($dst, false); imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $px, $px, $side, $side);
        $ok = imagepng($dst, "$dir/$base-$suf.png", 6); imagedestroy($dst);
        if (!$ok) return false;
    }
    // iOS: fondo blanco opaco
    $dst = imagecreatetruecolor(180, 180); imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagealphablending($dst, true);
    imagecopyresampled($dst, $src, 0, 0, $cx, $cy, 180, 180, $side, $side);
    $ok = imagepng($dst, "$dir/$base-180.png", 6); imagedestroy($dst);
    if (!$ok) return false;
    // favicon: el icono sobre un cuadrado blanco de esquinas redondeadas. Se compone a 256 px y se reduce a 64 para que el borde salga suave.
    $G = 256; $r = 48;
    $big = imagecreatetruecolor($G, $G); imagealphablending($big, false); imagesavealpha($big, true);
    imagefill($big, 0, 0, imagecolorallocatealpha($big, 255, 255, 255, 127));
    $w = imagecolorallocate($big, 255, 255, 255);
    imagefilledrectangle($big, $r, 0, $G - 1 - $r, $G - 1, $w); imagefilledrectangle($big, 0, $r, $G - 1, $G - 1 - $r, $w);
    foreach ([[$r, $r], [$G - 1 - $r, $r], [$r, $G - 1 - $r], [$G - 1 - $r, $G - 1 - $r]] as [$x, $y]) imagefilledellipse($big, $x, $y, 2 * $r, 2 * $r, $w);
    $ico = imagecreatetruecolor($G, $G); imagealphablending($ico, false); imagesavealpha($ico, true);
    imagefill($ico, 0, 0, imagecolorallocatealpha($ico, 0, 0, 0, 127));
    imagecopyresampled($ico, $src, 0, 0, $cx, $cy, $G, $G, $side, $side);
    // el icono solo pinta donde hay fondo: la mascara redondeada manda en las esquinas
    for ($y = 0; $y < $G; $y++) for ($x = 0; $x < $G; $x++) {
        if ((imagecolorat($big, $x, $y) >> 24) === 127) continue;
        $c = imagecolorat($ico, $x, $y); $al = (127 - (($c >> 24) & 127)) / 127;
        if ($al <= 0) continue;
        $R = (int)round((($c >> 16) & 255) * $al + 255 * (1 - $al)); $Gn = (int)round((($c >> 8) & 255) * $al + 255 * (1 - $al)); $B = (int)round(($c & 255) * $al + 255 * (1 - $al));
        imagesetpixel($big, $x, $y, ($R << 16) | ($Gn << 8) | $B);
    }
    imagedestroy($ico);
    $dst = imagecreatetruecolor(64, 64); imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $big, 0, 0, 0, 0, 64, 64, $G, $G); imagedestroy($big);
    $ok = imagepng($dst, "$dir/$base-64.png", 6); imagedestroy($dst);
    if (!$ok) return false;
    // maskable: fondo blanco y el icono al 80 % centrado (zona segura de Android)
    $dst = imagecreatetruecolor(512, 512); imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagealphablending($dst, true);
    imagecopyresampled($dst, $src, 51, 51, $cx, $cy, 410, 410, $side, $side);
    $ok = imagepng($dst, "$dir/$base-512m.png", 6); imagedestroy($dst);
    return $ok;
}
/** Errores de subida comunes (tamaño, fallo de PHP) o null. */
function imagen_subida_error_basico(array $file): ?string {
    $e = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    $mb = imagen_max_mb();
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE) return t('La foto pesa demasiado: el máximo es %d MB. Redúcela o elige otra.', $mb);
    if ($e !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) return t('La foto no se ha podido subir (error %d). Inténtalo de nuevo o elige otra.', (int)$e);
    if (filesize($file['tmp_name']) > (int)cfg('img_max_bytes', 6000000)) return t('La foto pesa demasiado: el máximo es %d MB. Redúcela o elige otra.', $mb);
    return null;
}
/** Borra el fichero de la imagen de un comentario (ruta relativa a /media, solo dentro de c/). */
function imagen_comentario_borrar(?string $rel): void {
    if ($rel && preg_match('~^c/\d{4}/\d{2}/[a-f0-9]{20}\.jpg$~', $rel)) @unlink(DDD_MEDIA_DIR . '/' . $rel);
}
/** ¿Puede esta persona adjuntar una imagen a un comentario? Con cuenta y aura mayor que comment_image_min_aura (mods y admin, siempre). */
function comment_image_can(): bool {
    $u = user();
    if (!$u || cfg('comment_images', '1') !== '1') return false;
    return is_mod() || (float)$u['aura'] > (float)cfg('comment_image_min_aura', 6);
}
/** ¿Y a un mensaje del Chat? (migra-203) Misma regla, con su interruptor y su aura: chat_images y chat_image_min_aura. */
function chat_image_can(): bool {
    $u = user();
    if (!$u || cfg('chat_images', '1') !== '1') return false;
    return is_mod() || (float)$u['aura'] > (float)cfg('chat_image_min_aura', 6);
}

/** Avatar: cuadrado 256x256 en /media/avatars */
function avatar_desde_subida(array $file): ?string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) return null;
    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false || strlen($bytes) > (int)cfg('img_max_bytes', 6000000)) return null;
    $src = imagen_decodificar($bytes);
    if (!$src) return null;
    $sw = imagesx($src); $sh = imagesy($src); $side = min($sw, $sh);
    if ($side < 64) { imagedestroy($src); return null; }
    $dst = imagecreatetruecolor(256, 256);
    imagecopyresampled($dst, $src, 0, 0, intdiv($sw - $side, 2), intdiv($sh - $side, 2), 256, 256, $side, $side);
    imagedestroy($src);
    $dir = DDD_MEDIA_DIR . '/avatars';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = bin2hex(random_bytes(12)) . '.jpg';
    $ok = imagejpeg($dst, "$dir/$name", 85);
    imagedestroy($dst);
    return $ok ? $name : null;
}

/** Imagen de una comunidad (migra-126): recorte centrado a $w x $h en /media/comunidades (logo 256x256, portada 1600x400). */
function comunidad_imagen_desde_subida(array $file, int $w, int $h): ?string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) return null;
    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false || strlen($bytes) > (int)cfg('img_max_bytes', 6000000)) return null;
    $src = imagen_decodificar($bytes);
    if (!$src) return null;
    $sw = imagesx($src); $sh = imagesy($src);
    if ($sw < 64 || $sh < 32) { imagedestroy($src); return null; }
    $ratio = $w / $h;
    if ($sw / $sh > $ratio) { $cw = (int)round($sh * $ratio); $ch = $sh; $cx = intdiv($sw - $cw, 2); $cy = 0; }
    else                    { $cw = $sw; $ch = (int)round($sw / $ratio); $cx = 0; $cy = intdiv($sh - $ch, 2); }
    $dst = imagecreatetruecolor($w, $h);
    imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $w, $h, $cw, $ch);
    imagedestroy($src);
    $dir = DDD_MEDIA_DIR . '/comunidades';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = bin2hex(random_bytes(12)) . '.jpg';
    $ok = imagejpeg($dst, "$dir/$name", 85);
    imagedestroy($dst);
    return $ok ? $name : null;
}

/** Por que no ha entrado la foto subida (12/10/2026): texto para el usuario, o null si no se intento subir nada o entro bien.
 *  Antes fallaba en silencio y la noticia se publicaba sin foto. Se llama despues de imagen_desde_subida() con el mismo $_FILES. */
function imagen_subida_error(array $file): ?string {
    $e = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    $mb = imagen_max_mb();
    if ($e === UPLOAD_ERR_NO_FILE) return null;
    if ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE) return t('La foto pesa demasiado: el máximo es %d MB. Redúcela o elige otra.', $mb);
    if ($e !== UPLOAD_ERR_OK) return t('La foto no se ha podido subir (error %d). Inténtalo de nuevo o elige otra.', (int)$e);
    if (!is_uploaded_file($file['tmp_name'])) return t('La foto no se ha podido subir (error %d). Inténtalo de nuevo o elige otra.', 0);
    $bytes = @file_get_contents($file['tmp_name']);
    if ($bytes === false || strlen($bytes) > (int)cfg('img_max_bytes', 6000000)) return t('La foto pesa demasiado: el máximo es %d MB. Redúcela o elige otra.', $mb);
    $src = imagen_decodificar($bytes);
    if (!$src) return t('La foto no es una imagen válida: vale JPG, PNG, WebP o AVIF.');
    [$sw, $sh] = [imagesx($src), imagesy($src)]; imagedestroy($src);
    if ($sw < 240 || $sh < 180) return t('La foto es demasiado pequeña (%d×%d): hace falta al menos 240×180.', $sw, $sh);
    return t('La foto no se ha podido procesar. Prueba con otra.');
}
/** Si el POST entero supero post_max_size, PHP lo descarta y llega vacio: avisar en vez de pintar el formulario en blanco (12/10/2026). */
function post_descartado(): bool {
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
}

function imagen_desde_subida(array $file): ?string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    if (!is_uploaded_file($file['tmp_name'])) return null;
    $bytes = file_get_contents($file['tmp_name']);
    return $bytes === false ? null : imagen_desde_bytes($bytes);
}

/* ---- fotos genericas de los medios (migra-118) -----------------------------------------------------------------
 * Cuando una noticia no tiene foto propia, muchos medios ponen de og:image su logo o una imagen de relleno. Dos señales:
 *   1) la misma imagen (sha1 de los bytes originales) en config.img_generic_min paginas distintas del mismo dominio;
 *   2) el nombre del fichero (logo, default, placeholder, fallback, og-image…).
 * La noticia queda sin foto. Solo pasa por aqui lo que Deltha saca de la pagina o del feed, nunca lo que sube una persona. */

/** ¿El nombre del fichero de la imagen delata un logo o un relleno? Solo el ultimo tramo de la ruta: «/sites/default/files/»
 *  es la carpeta de cualquier Drupal, y «hqdefault.jpg» (YouTube) no cuenta porque «default» va pegado a otras letras. */
function imagen_nombre_generico(string $imgUrl): bool {
    $base = strtolower(basename(rawurldecode((string)parse_url($imgUrl, PHP_URL_PATH))));
    if ($base === '') return false;
    // «default» a secas ya no cuenta (09/10/2026): elDiario.es nombra TODAS sus fotos «…aspect-ratio_default_0.jpg» y se quedaban sin foto;
    // solo delata relleno junto a image/img/thumb/og («default-image», «img_default», «og-default») o como nombre entero («default.jpg»)
    if (preg_match('/^default\.[a-z0-9]+$/', $base)) return true;
    return preg_match('/(?:^|[^a-z])(?:logo|logotipo|placeholder|fallback|default[-_]?(?:image|img|thumb|og)|(?:image|img|thumb)[-_]?default|no[-_]?image|sin[-_]?(?:imagen|foto)|og[-_]?(?:image|img|default)|(?:share|social)[-_]?(?:image|img|default|card))(?:[^a-z]|$)/', $base) === 1;
}

/** Foto sacada de una pagina o de un feed: como imagen_desde_bytes(), pero devuelve null si es la generica del medio.
 *  $pageUrl: la noticia; $imgUrl: de donde salio la imagen, si se sabe. Si la tabla aun no existe o la BD falla, se guarda sin mirar. */
function imagen_de_pagina(string $bytes, string $pageUrl, string $imgUrl = ''): ?string {
    global $pdo;
    $min = (int)cfg('img_generic_min', 3);
    $dom = source_of($pageUrl);
    if ($min <= 0 || !$dom || !($pdo instanceof PDO)) return imagen_desde_bytes($bytes);
    if ($imgUrl !== '' && imagen_nombre_generico($imgUrl)) return null;
    $hash = sha1($bytes);
    try {
        $q = $pdo->prepare("SELECT 1 FROM image_generic WHERE domain = ? AND hash = ?");
        $q->execute([$dom, $hash]);
        if ($q->fetchColumn()) return null;
    } catch (Throwable $e) { return imagen_desde_bytes($bytes); }

    $name = imagen_desde_bytes($bytes);
    if (!$name) return null;
    try {
        $pdo->prepare("INSERT INTO image_seen (domain, hash, page, file, seen) VALUES (?,?,?,?,?)")->execute([$dom, $hash, md5($pageUrl), $name, date('Y-m-d H:i:s')]);
        if (random_int(1, 200) === 1) $pdo->prepare("DELETE FROM image_seen WHERE seen < ?")->execute([date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $q = $pdo->prepare("SELECT COUNT(DISTINCT page) FROM image_seen WHERE domain = ? AND hash = ?");
        $q->execute([$dom, $hash]);
        if ((int)$q->fetchColumn() < $min) return $name;

        // generica: se apunta y se retira de todo lo que ya la llevaba (envios, noticias de fuentes y sus copias)
        try { $pdo->prepare("INSERT INTO image_generic (domain, hash, created) VALUES (?,?,?)")->execute([$dom, $hash, date('Y-m-d H:i:s')]); } catch (Throwable $e) {}   // ya apuntada
        $q = $pdo->prepare("SELECT DISTINCT file FROM image_seen WHERE domain = ? AND hash = ? AND file IS NOT NULL");
        $q->execute([$dom, $hash]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $f) {
            if (!preg_match('/^[a-f0-9]{24}\.jpg$/', (string)$f)) continue;
            $pdo->prepare("UPDATE stories SET image = NULL WHERE image = ?")->execute([$f]);
            $pdo->prepare("UPDATE source_items SET image = NULL WHERE image = ?")->execute([$f]);
            @unlink(DDD_MEDIA_DIR . '/' . $f);
        }
        $pdo->prepare("UPDATE image_seen SET file = NULL WHERE domain = ? AND hash = ?")->execute([$dom, $hash]);
        return null;
    } catch (Throwable $e) { return $name; }
}

/** Copia una foto de /media con nombre nuevo (la de una noticia de fuente pasa a un envio) y apunta la copia junto a la
 *  original, para que tambien se retire si la imagen resulta ser la generica del medio. Devuelve el nombre nuevo o null. */
function imagen_copiar(string $orig): ?string {
    global $pdo;
    // miniatura de agregador (/media/fuentes/slug-id.ext, guardada tal cual del feed): se procesa como una foto normal (recorte 4:3, JPEG
    // limpio) en vez de copiarla; asi «enviar al radar» desde una fuente de ese tipo lleva foto (17/10/2026)
    if (preg_match('~^fuentes/[A-Za-z0-9_.-]+\.(?:jpg|jpeg|png|webp|gif|avif)$~i', $orig) && is_file(DDD_MEDIA_DIR . '/' . $orig)) {
        $bytes = @file_get_contents(DDD_MEDIA_DIR . '/' . $orig);
        return $bytes ? imagen_desde_bytes($bytes) : null;
    }
    if (!preg_match('/^[a-f0-9]{24}\.jpg$/', $orig) || !is_file(DDD_MEDIA_DIR . '/' . $orig)) return null;
    $copia = bin2hex(random_bytes(12)) . '.jpg';
    if (!@copy(DDD_MEDIA_DIR . '/' . $orig, DDD_MEDIA_DIR . '/' . $copia)) return null;
    try {
        $q = $pdo->prepare("SELECT domain, hash, page, seen FROM image_seen WHERE file = ? LIMIT 1");
        $q->execute([$orig]);
        if ($r = $q->fetch(PDO::FETCH_ASSOC)) $pdo->prepare("INSERT INTO image_seen (domain, hash, page, file, seen) VALUES (?,?,?,?,?)")->execute([$r['domain'], $r['hash'], $r['page'], $copia, $r['seen']]);
    } catch (Throwable $e) {}
    return $copia;
}

/** Ruta al curl-impersonate si esta instalado (huella TLS de Chrome: pasa Cloudflare/Akamai). */
function curl_impersonate_bin(): ?string {
    static $bin = false;
    if ($bin === false) {
        $bin = null;
        foreach ([cfg('curl_impersonate', ''), '/opt/curl-impersonate/curl_chrome116', '/usr/local/bin/curl_chrome116'] as $c) {
            if ($c && is_executable($c)) { $bin = $c; break; }
        }
    }
    return $bin;
}

/** Rastro de la ultima http_get(): un texto por intento («curl-impersonate: HTTP 403 en 210 ms»), para el diagnostico de admin. */
function http_last(): array { return $GLOBALS['ddd_http_last'] ?? []; }

/** Un cuerpo (con 200, 202, 403...) que no es la pagina sino un desafio anti-bots: reCAPTCHA, Cloudflare, AWS WAF (Irish Mirror / Reach:
 *  devuelve 202 con un HTML que pide ejecutar JS), Imperva, PerimeterX, DataDome. Devuelve el nombre o '' (29/10/2026). */
function http_es_desafio(string $body): string {
    $h = substr($body, 0, 6000);
    if (stripos($h, 'recaptcha/challengepage') !== false || stripos($h, 'RecaptchaChallengePage') !== false) return 'reCAPTCHA de Google';
    if (stripos($h, 'cf-chl') !== false || stripos($h, 'challenge-platform') !== false || stripos($h, 'Just a moment') !== false) return 'desafio de Cloudflare';
    if (stripos($h, 'awsWafCookie') !== false || stripos($h, 'aws-waf-token') !== false || stripos($h, 'awswaf') !== false) return 'desafio de AWS WAF';
    if (stripos($h, '_Incapsula_Resource') !== false || stripos($h, 'Incapsula incident') !== false) return 'desafio de Imperva/Incapsula';
    if (stripos($h, 'px-captcha') !== false || stripos($h, 'perimeterx') !== false) return 'desafio de PerimeterX';
    if (stripos($h, 'datadome') !== false) return 'desafio de DataDome';
    if (stripos($h, 'captcha') !== false && stripos($h, '<html') !== false) return 'captcha';
    return '';
}

/** Peticion HTTP. 1) curl-impersonate como Chrome si existe; 2) curl de PHP con cascada navegador -> bot propio -> Twitterbot ->
 *  facebookexternalhit. Un cuerpo que es un desafio anti-bots (http_es_desafio) no vale como respuesta: se pasa al siguiente intento,
 *  porque muchos WAF solo retan a lo que parece un navegador y sirven el feed tal cual a un bot declarado (Irish Mirror, 29/10/2026).
 *  Las redirecciones se siguen a mano (http_seguir): cada destino se comprueba antes de pedirlo, para que un enlace de usuario
 *  no pueda acabar en la red interna del servidor (01/11/2026). */
function http_get(string $url, int $timeout, int $max = 3000000): ?string {
    $GLOBALS['ddd_http_last'] = [];
    if (!preg_match('#^https?://[^\s\'"]+$#i', $url)) { $GLOBALS['ddd_http_last'][] = 'URL no valida'; return null; }
    $t0 = microtime(true);
    $traza = function (string $via, int $code, int $bytes, string $err = '') use (&$t0) {
        $GLOBALS['ddd_http_last'][] = "$via: " . ($code > 0 ? "HTTP $code" : 'sin codigo') . ", $bytes bytes en " . (int)round((microtime(true) - $t0) * 1000) . " ms" . ($err !== '' ? " ($err)" : '');
        $t0 = microtime(true);
    };

    if ($bin = curl_impersonate_bin()) {
        $r = http_seguir($url, $bin, '', $timeout, $max);
        $des = $r['body'] !== '' ? http_es_desafio($r['body']) : '';
        $traza('curl-impersonate', $r['code'], strlen($r['body']), $r['err'] !== '' ? $r['err'] : $des);
        if ($r['code'] > 0 && $r['code'] < 400 && $r['body'] !== '' && $des === '') return $r['body'];
        if (str_starts_with($r['err'], 'direccion no permitida')) return null;   // no insistir con otros agentes
        // si falla, seguimos con el curl normal
    }

    $agents = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
        'Mozilla/5.0 (compatible; Deltha/1.0; +https://deltha.eu)',   // bot declarado: AWS WAF y similares no le ponen el desafio JS
        'Twitterbot/1.0',
        'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
    ];
    foreach ($agents as $ua) {
        $r = http_seguir($url, null, $ua, $timeout, $max);
        $des = $r['body'] !== '' ? http_es_desafio($r['body']) : '';
        $traza('curl ' . (str_starts_with($ua, 'Mozilla/5.0 (compatible; Deltha') ? 'Deltha' : explode('/', $ua)[0]), $r['code'], strlen($r['body']), $r['err'] !== '' ? $r['err'] : $des);
        if ($r['code'] > 0 && $r['code'] < 400 && $r['body'] !== '' && $des === '') return $r['body'];
        if (str_starts_with($r['err'], 'direccion no permitida')) return null;   // red interna: no se pide nada más
        if ($des !== '') continue;   // desafio anti-bots (200/202/403...): probar con el siguiente agente
        if ($r['code'] !== 403 && $r['code'] !== 429 && $r['code'] !== 503 && $r['code'] !== 0) return null; // 404 etc: no reintentar
    }
    return null;
}

/** Sigue hasta 4 redirecciones comprobando cada destino. Devuelve ['code','body','err'] del ultimo salto. */
function http_seguir(string $url, ?string $bin, string $ua, int $timeout, int $max): array {
    for ($i = 0; $i < 5; $i++) {
        if (!url_publica_ok($url)) return ['code' => 0, 'body' => '', 'err' => 'direccion no permitida (red interna o puerto no habitual)'];
        $r = http_salto($url, $bin, $ua, $timeout, $max);
        if ($r['code'] >= 300 && $r['code'] < 400 && $r['loc'] !== '') { $url = http_absoluta($r['loc'], $url); continue; }
        return ['code' => $r['code'], 'body' => $r['body'], 'err' => $r['err']];
    }
    return ['code' => 0, 'body' => '', 'err' => 'demasiadas redirecciones'];
}

/** Una sola peticion, sin seguir redirecciones. La conexion va clavada a la IP ya comprobada (CURLOPT_RESOLVE / --resolve),
 *  asi que entre la comprobacion y la conexion el DNS no puede devolver otra cosa (rebinding).
 *  $bin: curl-impersonate, o null para el curl de PHP. */
function http_salto(string $url, ?string $bin, string $ua, int $timeout, int $max): array {
    $r = ['code' => 0, 'body' => '', 'loc' => '', 'err' => ''];
    $resolve = http_resolve_seguro($url);
    if ($bin !== null) {
        if (!$resolve) return $r + ['err' => 'direccion no permitida (sin IP publica)'];
        $cmd = escapeshellarg($bin) . ' -s --max-time ' . ((int)$timeout + 3) . ' --max-filesize ' . (int)$max
             . ' --resolve ' . escapeshellarg($resolve[0])
             . ' -H ' . escapeshellarg('Accept-Language: es-ES,es;q=0.9')
             . ' -H ' . escapeshellarg('Accept: text/html,application/xhtml+xml,image/avif,image/webp,image/*,*/*;q=0.8')
             . ' -w ' . escapeshellarg("\n%{http_code}\n%{redirect_url}") . ' ' . escapeshellarg($url) . ' 2>/dev/null';
        $out = (string)shell_exec($cmd);
        $p2 = strrpos($out, "\n");
        if ($p2 === false) return $r + ['err' => 'sin salida'];
        $r['loc'] = trim(substr($out, $p2 + 1));
        $rest = substr($out, 0, $p2);
        $p1 = strrpos($rest, "\n");
        $r['code'] = (int)substr($rest, $p1 === false ? 0 : $p1 + 1);
        $r['body'] = $p1 === false ? '' : substr($rest, 0, $p1);
        return $r;
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,   // las sigue http_seguir(), comprobando cada salto
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_TIMEOUT        => $timeout + 3,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml,image/avif,image/webp,image/*,*/*;q=0.8',
                                   'Accept-Language: es-ES,es;q=0.9', 'Cache-Control: no-cache'],
        CURLOPT_ENCODING       => '',
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS=> CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_NOPROGRESS     => false,
        CURLOPT_PROGRESSFUNCTION => function ($ch, $dlTotal, $dl) use ($max) { return $dl > $max ? 1 : 0; },
    ];
    if ($resolve) $opts[CURLOPT_RESOLVE] = $resolve;
    curl_setopt_array($ch, $opts);
    $data = curl_exec($ch);
    $r['code'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $r['loc']  = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $r['err']  = curl_errno($ch) ? curl_error($ch) : '';
    curl_close($ch);
    $r['body'] = is_string($data) ? $data : '';
    return $r;
}

/** Location relativa -> absoluta (para seguir las redirecciones a mano). */
function http_absoluta(string $loc, string $base): string {
    $loc = trim(html_entity_decode($loc, ENT_QUOTES));
    if (preg_match('#^https?://#i', $loc)) return $loc;
    $p = parse_url($base);
    $sch = $p['scheme'] ?? 'https'; $host = $p['host'] ?? '';
    if (str_starts_with($loc, '//')) return "$sch:$loc";
    if (str_starts_with($loc, '/')) return "$sch://$host$loc";
    $dir = preg_replace('#/[^/?]*$#', '/', (string)($p['path'] ?? '/')) ?: '/';
    return "$sch://$host" . $dir . $loc;
}

/** Tope de bytes al leer el HTML de una noticia. Antes 400 KB fijos: las paginas grandes (medios con mucho JSON
 *  incrustado) abortaban la descarga entera ('Callback aborted') y se perdia la og:image aunque este en el <head>. */
function og_max_bytes(): int { return max(200000, (int)cfg('og_max_bytes', 2500000)); }

/** Busca og:image / twitter:image en la pagina y la procesa. $html: la pagina ya leida (extraer_meta), para no pedirla dos veces. */
function imagen_desde_og(string $url, ?string $html = null): ?string {
    $t = (int)cfg('og_timeout_sec', 3);
    if ($html === null) $html = http_get($url, $t, og_max_bytes());
    if (!$html) return null;
    $img = null;
    if (preg_match('/<meta[^>]+(?:property|name)=["\']og:image(?::secure_url|:url)?["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)
     || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']og:image["\']/i', $html, $m)
     || preg_match('/<meta[^>]+(?:name|property)=["\']twitter:image(?::src)?["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)
     || preg_match('/"image"\s*:\s*(?:\{[^}]*"url"\s*:\s*)?"(https?:[^"]+)"/i', $html, $m)) {   // JSON-LD
        $img = html_entity_decode($m[1]);
    }
    if ($img) {
        $img = imagen_url_absoluta($img, $url);
        $bytes = http_get($img, $t);
        if ($bytes && ($f = imagen_de_pagina($bytes, $url, $img))) return $f;   // null si es la generica del medio: se prueba con el cuerpo
    }
    // sin og:image util (09/10/2026): la primera foto del cuerpo del articulo (<article> / <main>), saltando logos, iconos, svg, gifs,
    // pixeles y marcadores de carga perezosa (data-src antes que src). Hasta tres candidatas, la primera que mida lo suficiente.
    foreach (imagen_candidatas_cuerpo($html, $url) as $cand) {
        $bytes = http_get($cand, $t);
        if ($bytes && ($f = imagen_de_pagina($bytes, $url, $cand))) return $f;
    }
    return null;
}
/** URL absoluta de una imagen a partir de la de la pagina (//cdn…, /ruta, ruta relativa). */
function imagen_url_absoluta(string $img, string $pageUrl): string {
    $img = trim(html_entity_decode($img));
    if (preg_match('#^https?://#i', $img)) return $img;
    $p = parse_url($pageUrl);
    $base = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($img, '//')) return ($p['scheme'] ?? 'https') . ':' . $img;
    if (str_starts_with($img, '/')) return $base . $img;
    $dir = preg_replace('#/[^/]*$#', '/', (string)($p['path'] ?? '/')) ?: '/';
    return $base . $dir . $img;
}
/** Candidatas a foto dentro del cuerpo del articulo, en orden de aparicion (hasta $max). Se mira <article>, si no <main>, si no todo el
 *  <body>. De cada <img>: data-src / data-lazy-src / data-original, el primer src de srcset o src. Fuera: data:, .svg, .gif, nombres
 *  de logo o relleno (imagen_nombre_generico), pixeles (width o height < 100 en atributos) y los avatares (/avatar). */
function imagen_candidatas_cuerpo(string $html, string $pageUrl, int $max = 3): array {
    $zona = $html;
    if (preg_match('~<article\b[^>]*>(.*?)</article>~is', $html, $m) && strlen($m[1]) > 500) $zona = $m[1];
    elseif (preg_match('~<main\b[^>]*>(.*?)</main>~is', $html, $m) && strlen($m[1]) > 500) $zona = $m[1];
    elseif (preg_match('~<body\b[^>]*>(.*)~is', $html, $m)) $zona = $m[1];
    if (!preg_match_all('~<img\b[^>]*>~i', $zona, $tags)) return [];
    $out = [];
    foreach ($tags[0] as $tag) {
        $attr = function (string $n) use ($tag): string { return preg_match('~\s' . $n . '\s*=\s*["\']([^"\']*)["\']~i', $tag, $a) ? trim($a[1]) : ''; };
        $src = '';
        foreach (['data-src', 'data-lazy-src', 'data-original', 'data-srcset', 'srcset', 'src'] as $n) {
            $v = $attr($n);
            if ($v === '' || str_starts_with($v, 'data:')) continue;
            if (str_contains($n, 'srcset')) $v = trim(explode(',', $v)[0]); $v = trim(explode(' ', $v)[0]);   // srcset: la primera entrada, sin el descriptor
            if ($v !== '') { $src = $v; break; }
        }
        if ($src === '') continue;
        $src = imagen_url_absoluta($src, $pageUrl);
        if (!preg_match('#^https?://#i', $src) || preg_match('/\.(svg|gif|ico)(\?|$)/i', $src) || str_contains(strtolower($src), 'avatar') || imagen_nombre_generico($src)) continue;
        $w = (int)$attr('width'); $h = (int)$attr('height');
        if (($w && $w < 100) || ($h && $h < 100)) continue;   // iconos y pixeles de seguimiento
        if (!in_array($src, $out, true)) $out[] = $src;
        if (count($out) >= max(1, $max)) break;
    }
    return $out;
}

/** Candidatas a foto de una página, para elegir en /enviar (24/11/2026): og:image (las que haya), twitter:image, JSON-LD y las del
 *  cuerpo, en ese orden, deducidas y hasta $max. Solo devuelve URLs: no descarga nada. */
function imagen_candidatas(string $html, string $pageUrl, int $max = 6): array {
    $out = [];
    $add = function (string $u) use (&$out, $pageUrl, $max): void {
        $u = imagen_url_absoluta($u, $pageUrl);
        if (!preg_match('#^https?://#i', $u) || preg_match('/\.(svg|gif|ico)(\?|$)/i', $u)) return;
        if (count($out) < $max && !in_array($u, $out, true)) $out[] = $u;
    };
    foreach ([
        '~<meta[^>]+(?:property|name)=["\']og:image(?::secure_url|:url)?["\'][^>]+content=["\']([^"\']+)["\']~i',
        '~<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']og:image["\']~i',
        '~<meta[^>]+(?:name|property)=["\']twitter:image(?::src)?["\'][^>]+content=["\']([^"\']+)["\']~i',
    ] as $re) if (preg_match_all($re, $html, $m)) foreach ($m[1] as $u) $add($u);
    if (preg_match_all('~"image"\s*:\s*(?:\{[^}]*"url"\s*:\s*)?"(https?:[^"]+)"~i', $html, $m)) foreach ($m[1] as $u) $add($u);
    foreach (imagen_candidatas_cuerpo($html, $pageUrl, $max) as $u) $add($u);
    return $out;
}

/** Miniaturas de las candidatas de /enviar: descarga cada URL (tope de bytes y presupuesto de tiempo total), la recorta como la foto
 *  final (img_w:img_h) y guarda un JPEG de $px de ancho en $dir. El poster de un video de YouTube se encaja entero (16:9, con franjas):
 *  recortado a 4:3 se comia los lados y el texto, y no se reconocía como la miniatura del video. Devuelve [indice => fichero] con los
 *  que han salido bien; los fallos se quedan fuera y, si el presupuesto se agota, se corta con lo que haya. Nunca lanza. */
function imagen_miniaturas(array $urls, string $dir, int $px = 320, int $maxSecs = 5): array {
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return [];
    $ok = []; $t0 = microtime(true);
    foreach (array_values($urls) as $i => $u) {
        if ($ok && microtime(true) - $t0 > $maxSecs) break;   // presupuesto agotado: con las que haya
        $bytes = http_get((string)$u, max(1, min(3, (int)cfg('og_timeout_sec', 3))), 4000000);
        $src = $bytes ? imagen_decodificar($bytes) : null;
        if (!$src) continue;
        $sw = imagesx($src); $sh = imagesy($src);
        if ($sw < 160 || $sh < 120) { imagedestroy($src); continue; }   // icono o marcador de carga
        $R = max(1, (int)cfg('img_w', 1200)) / max(1, (int)cfg('img_h', 900));   // mismo recorte que la foto publicada
        $dw = $px; $dh = max(1, (int)round($px / $R));
        $dst = imagecreatetruecolor($dw, $dh);
        if (es_poster_youtube((string)$u)) {   // entero y centrado en la caja, con franjas
            $k = min($dw / $sw, $dh / $sh);
            $iw = max(1, (int)round($sw * $k)); $ih = max(1, (int)round($sh * $k));
            imagefill($dst, 0, 0, imagecolorallocate($dst, 0, 0, 0));
            imagecopyresampled($dst, $src, intdiv($dw - $iw, 2), intdiv($dh - $ih, 2), 0, 0, $iw, $ih, $sw, $sh);
        } else {
            if ($sw / $sh > $R) { $cw = (int)round($sh * $R); $ch = $sh; $cx = intdiv($sw - $cw, 2); $cy = 0; }
            else                { $cw = $sw; $ch = (int)round($sw / $R); $cx = 0; $cy = intdiv($sh - $ch, 2); }
            imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $dw, $dh, $cw, $ch);
        }
        imagedestroy($src);
        $f = rtrim($dir, '/') . '/' . ($i + 1) . '.jpg';
        if (imagejpeg($dst, $f, 80)) $ok[$i + 1] = $f;
        imagedestroy($dst);
    }
    return $ok;
}

/** Borra la carpeta temporal de candidatas de un envío (token de 16 hex). Nunca lanza. */
function imagen_cand_borrar(string $tok): void {
    if (!preg_match('/^[a-f0-9]{16}$/', $tok)) return;
    $dir = DDD_MEDIA_DIR . '/cand/' . $tok;
    foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}

/** Barre las carpetas de candidatas que quedaron de envíos abandonados (más de $horas). Devuelve cuántas ha borrado. */
function imagen_cand_barrer(int $horas = 4, int $max = 500): int {
    $base = DDD_MEDIA_DIR . '/cand';
    if (!is_dir($base)) return 0;
    $lim = time() - max(1, $horas) * 3600; $n = 0;
    foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $st = @stat($dir);
        if (!$st || $st['mtime'] > $lim) continue;
        imagen_cand_borrar(basename($dir));
        if (++$n >= $max) break;
    }
    return $n;
}

/** Miniatura de un video de YouTube, resuelta sin guardar nada: la que se ve en su pagina. Se prueban por orden maxresdefault
 *  (1280x720), sddefault (640x480), hqdefault (480x360) y mqdefault, y vale la primera que descargue y decodifique como foto de
 *  verdad: cuando esa medida no existe, YouTube responde 404 o el marcador de «sin imagen» de 120x90, que aqui se descarta.
 *  Devuelve ['url' => …, 'bytes' => …] o null. Se memoiza porque /enviar la necesita dos veces (la foto y la galeria).
 *  Separada de imagen_youtube() para poder ofrecerla en la galeria sin escribir un fichero de mas (02/12/2026). */
function imagen_youtube_resolver(string $id): ?array {
    static $memo = [];
    if (array_key_exists($id, $memo)) return $memo[$id];
    foreach (['maxresdefault', 'sddefault', 'hqdefault', 'mqdefault'] as $q) {
        $u = 'https://i.ytimg.com/vi/' . $id . '/' . $q . '.jpg';
        $bytes = http_get($u, 4, 4000000);
        $src = $bytes ? imagen_decodificar($bytes) : null;
        if (!$src) continue;
        $ok = imagesx($src) >= 240 && imagesy($src) >= 180;
        imagedestroy($src);
        if ($ok) return $memo[$id] = ['url' => $u, 'bytes' => $bytes];
    }
    return $memo[$id] = null;
}

/** Miniatura de un video de YouTube, guardada en /media: la que se ve en su pagina (imagen_youtube_resolver). Se guarda sin
 *  recortar, con su 16:9: es el poster del video y recortarlo a 4:3 se comia los lados (29/10/2026). $url recibe la URL de la
 *  que salio, que /enviar ofrece tambien en la galeria de fotos de la pagina. */
function imagen_youtube(string $id, ?string &$url = null): ?string {
    $r = imagen_youtube_resolver($id);
    if (!$r) return null;
    $url = $r['url'];
    return imagen_desde_bytes($r['bytes'], false);
}

/** ¿La URL es el poster de un video de YouTube (i.ytimg.com/vi/<id>/<medida>.jpg)? Estos van sin recortar: son 16:9. */
function es_poster_youtube(string $url): bool {
    return (bool)preg_match('~^https?://(?:i|img)\.ytimg\.com/(?:vi|vi_webp)/[^/]+/~i', $url);
}

/** Lee la pagina y devuelve ['title','description','image'] (image = fichero ya procesado en /media o null).
 *  $conImagen = false: no descarga la og:image (el llamante ya tiene foto, p. ej. la del RSS de un medio).
 *  $candidatas = true: devuelve ademas 'imgs', las URLs de las fotos que ofrece la pagina, para elegir una en /enviar (24/11/2026). */
function extraer_meta(string $url, bool $conImagen = true, bool $candidatas = false): array {
    $out = ['title' => '', 'description' => '', 'image' => null, 'channel' => null, 'canonical' => null, 'imgs' => []];   // channel: id del canal (UC…) si es un video de YouTube (topes de envio, 15/10/2026); canonical: el <head> para url_resolver (migra-168)
    $yt = youtube_video_id($url);   // video de YouTube: sus propios datos mandan sobre lo que diga la pagina (29/10/2026)
    $ytUrl = null;   // el poster del propio video, resuelto contra i.ytimg.com: es la unica candidata de la galeria, aunque la pagina no lo traiga
    if ($yt !== '' && ($conImagen || $candidatas)) {
        $r = imagen_youtube_resolver($yt);
        if ($r) {
            $ytUrl = $r['url'];
            // no depende de la pagina: cuando llegaba la de consentimiento o la de «no eres un bot», el envio se quedaba sin foto
            if ($conImagen) $out['image'] = imagen_desde_bytes($r['bytes'], false);
        }
    }
    $html = http_get($url, (int)cfg('og_timeout_sec', 3), og_max_bytes());
    if (!$html) {
        if ($candidatas && $ytUrl !== null) $out['imgs'] = [$ytUrl];   // sin pagina legible, al menos esta
        return $out;
    }
    $out['canonical'] = substr($html, 0, 60000);   // solo la cabecera: canonical y og:url van ahi
    if ($candidatas) {
        $out['imgs'] = imagen_candidatas($html, $url);
        if ($yt !== '') {
            // (08/12/2026) de un video de YouTube solo vale su propia miniatura. La pagina trae ademas las de los videos
            // recomendados, que salian en la rejilla de /enviar como si fueran fotos de la noticia. Si el poster no se pudo
            // resolver contra i.ytimg.com, quedan las que la pagina da de este mismo video (su og:image); ninguna ajena.
            $misma = '/^https?:\/\/(?:i|img)\.ytimg\.com\/(?:vi|vi_webp)\/' . preg_quote($yt, '/') . '\//i';
            $out['imgs'] = $ytUrl !== null ? [$ytUrl]
                : array_slice(array_values(array_filter($out['imgs'], function ($u) use ($misma) { return (bool)preg_match($misma, (string)$u); })), 0, 1);
        }
    }
    if (preg_match('/itemprop=["\']channelId["\'][^>]*content=["\'](UC[\w-]{20,40})["\']/i', $html, $m)
     || preg_match('/content=["\'](UC[\w-]{20,40})["\'][^>]*itemprop=["\']channelId["\']/i', $html, $m)
     || preg_match('/"channelId"\s*:\s*"(UC[\w-]{20,40})"/', $html, $m)) $out['channel'] = $m[1];
    $raw = $html;   // para la og:image, el HTML tal cual (sin la conversion de charset)
    // charset: si no es utf-8, convertir
    if (preg_match('/charset=["\']?([\w-]+)/i', $html, $m) && strcasecmp($m[1], 'utf-8') !== 0) {
        $conv = @iconv($m[1], 'UTF-8//IGNORE', $html);
        if ($conv) $html = $conv;
    }
    $meta = function (array $names) use ($html): ?string {
        foreach ($names as $n) {
            $n = preg_quote($n, '/');
            if (preg_match('/<meta[^>]+(?:property|name)=["\']' . $n . '["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)
             || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']' . $n . '["\']/i', $html, $m)) {
                $v = texto_plano($m[1]);   // sin etiquetas ni entidades (08/10/2026)
                if ($v !== '') return $v;
            }
        }
        return null;
    };
    $title = $meta(['og:title', 'twitter:title']);
    if (!$title && preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) $title = texto_plano($m[1]);
    if ($title) {
        // quitar sufijo de medio: "Titular - El Pais" / "Titular | eldiario.es". Nunca en un video de YouTube: su og:title es el
        // titulo del video y «PSY - GANGNAM STYLE» o «Luis Fonsi - Despacito» se quedaban en «PSY» y «Luis Fonsi» (29/10/2026).
        if ($yt === '') $title = preg_replace('/\s+[\-|–—·]\s+[^\-|–—·]{2,40}$/u', '', $title);
        $out['title'] = mb_substr(preg_replace('/\s+/', ' ', $title), 0, 200);
    }
    if ($yt !== '') {
        // descripcion entera del video, con sus saltos de linea: og:description la corta YouTube a ~160 caracteres y le pone «...»
        foreach (['/"shortDescription":"((?:[^"\\\\]|\\\\.)*)"/', '/"attributedDescription":\{"content":"((?:[^"\\\\]|\\\\.)*)"/'] as $re) {
            if (!preg_match($re, $html, $m)) continue;
            $d = json_decode('"' . $m[1] . '"');   // el JSON de la pagina escapa saltos, comillas y acentos
            if (is_string($d) && ($d = texto_plano($d)) !== '') { $out['description'] = mb_substr(preg_replace('/\n{3,}/', "\n\n", $d), 0, 2000); break; }
        }
    } else {
        $desc = $meta(['og:description', 'twitter:description', 'description']);
        if ($desc) $out['description'] = mb_substr(preg_replace('/\s+/', ' ', $desc), 0, 2000);
    }
    if ($conImagen && $yt === '') $out['image'] = imagen_desde_og($url, $raw);
    return $out;
}
