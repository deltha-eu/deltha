<?php
/** lib/bluesky.php — Deltha publica en Bluesky lo que llega a portada (migra-236, 20/12/2026, pedido por Ángel).
 *
 *  Cómo va: cuando el ciclo asciende un envío a portada (run_cycle, lib/ciclo.php) lo apunta en `bluesky_posts` como pendiente
 *  (bluesky_encolar). El cron (scripts/promocionar.php), ya fuera de la transacción del ciclo, llama a bluesky_tick(), que publica
 *  los pendientes: titular + medio como texto y una tarjeta (app.bsky.embed.external) con el titular, la entradilla y la foto,
 *  que enlaza al hilo de Deltha (o al medio, config bluesky_link). Si Bluesky no responde, se reintenta en las pasadas siguientes
 *  (bluesky_max_tries) y, pasadas bluesky_max_hours, se deja: una portada de ayer no se publica hoy.
 *
 *  Credenciales, fuera del repo y de la base de datos: sección [bluesky] de /etc/deltha/config.ini (handle y app_password) o, si
 *  no está, las variables de entorno BLUESKY_HANDLE y BLUESKY_APP_PASSWORD. La contraseña es una «contraseña de aplicación»
 *  (Bluesky → Ajustes → Privacidad y seguridad → Contraseñas de aplicación), nunca la de la cuenta.
 *
 *  Sesión: com.atproto.server.createSession tiene un tope bajo (unas 300 al día por cuenta), así que no se abre una por
 *  publicación: los tokens se guardan en `bluesky_session` y se renuevan con refreshSession cuando el de acceso caduca. */
declare(strict_types=1);

const BSKY_MAX_GRAFEMAS = 300;        // tope de Bluesky para el texto de una publicación
const BSKY_MAX_BLOB     = 976000;     // tope de una imagen (1 MB menos un margen)

/** Credenciales: [bluesky] de config.ini o variables de entorno. service = el servidor de la cuenta (por defecto bsky.social). */
function bsky_cred(): array {
    $b = $GLOBALS['ini']['bluesky'] ?? [];
    return [
        'handle'  => ltrim(trim((string)($b['handle'] ?? (getenv('BLUESKY_HANDLE') ?: ''))), '@'),
        'pass'    => trim((string)($b['app_password'] ?? (getenv('BLUESKY_APP_PASSWORD') ?: ''))),
        'service' => rtrim(trim((string)($b['service'] ?? (getenv('BLUESKY_SERVICE') ?: ''))) ?: 'https://bsky.social', '/'),
    ];
}
function bsky_configurado(): bool { $c = bsky_cred(); return $c['handle'] !== '' && $c['pass'] !== ''; }
function bsky_on(): bool { return cfg('bluesky_on', '0') === '1' && bsky_configurado(); }

/** Una llamada XRPC. $body: array (se manda como JSON) o bytes ya hechos (con su $ctype). Devuelve [código HTTP, array|null, texto]. */
function bsky_http(string $nsid, $body, ?string $bearer = null, string $ctype = 'application/json'): array {
    $ch = curl_init(bsky_cred()['service'] . '/xrpc/' . $nsid);
    $head = ['Accept: application/json'];
    if ($bearer !== null) $head[] = 'Authorization: Bearer ' . $bearer;
    if ($body !== null) $head[] = 'Content-Type: ' . $ctype;
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body === null ? '' : (is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $body),
        CURLOPT_HTTPHEADER => $head, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => max(5, (int)cfg('bluesky_timeout', 15)),
        CURLOPT_USERAGENT => 'Deltha/1.0 (+https://deltha.eu)', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) return [0, null, $err ?: 'sin respuesta'];
    $j = json_decode((string)$raw, true);
    return [$code, is_array($j) ? $j : null, (string)$raw];
}
/** Texto corto de un fallo de la API, para el registro. Nunca lleva la contraseña ni los tokens. */
function bsky_error(array $r): string {
    [$code, $j, $raw] = $r;
    $m = $j ? trim(($j['error'] ?? '') . ': ' . ($j['message'] ?? ''), ': ') : mb_substr(trim(strip_tags($raw)), 0, 160);
    return "HTTP $code" . ($m !== '' ? " $m" : '');
}
/** Caducidad (epoch) de un JWT, leída de su cuerpo; 0 si no se entiende. */
function bsky_jwt_exp(string $jwt): int {
    $p = explode('.', $jwt);
    if (count($p) < 2) return 0;
    $j = json_decode((string)base64_decode(strtr($p[1], '-_', '+/')), true);
    return (int)($j['exp'] ?? 0);
}
function bsky_sesion_guardar(PDO $pdo, array $s): void {
    $pdo->prepare("INSERT INTO bluesky_session (id, ident, did, handle, access_jwt, refresh_jwt, updated) VALUES (1,?,?,?,?,?,NOW())
                   ON DUPLICATE KEY UPDATE ident = VALUES(ident), did = VALUES(did), handle = VALUES(handle), access_jwt = VALUES(access_jwt), refresh_jwt = VALUES(refresh_jwt), updated = NOW()")
        ->execute([bsky_cred()['handle'], (string)$s['did'], (string)($s['handle'] ?? ''), (string)$s['accessJwt'], (string)$s['refreshJwt']]);
}
/** Sesión en vigor: ['did', 'handle', 'jwt']. Usa la guardada si su token de acceso vale al menos dos minutos más; si no, la
 *  renueva con el de refresco; si tampoco (o $nueva), abre otra con la contraseña de aplicación. Lanza RuntimeException si no puede. */
function bsky_sesion(PDO $pdo, bool $nueva = false): array {
    $c = bsky_cred();
    if (!bsky_configurado()) throw new RuntimeException('faltan handle y app_password en [bluesky] de config.ini');
    $s = $nueva ? null : ($pdo->query("SELECT * FROM bluesky_session WHERE id = 1")->fetch() ?: null);
    if ($s && strcasecmp((string)$s['ident'], $c['handle']) !== 0) $s = null;   // se ha cambiado de cuenta en config.ini
    if ($s && bsky_jwt_exp((string)$s['access_jwt']) > time() + 120) return ['did' => $s['did'], 'handle' => $s['handle'], 'jwt' => $s['access_jwt']];
    if ($s && bsky_jwt_exp((string)$s['refresh_jwt']) > time() + 120) {
        $r = bsky_http('com.atproto.server.refreshSession', null, (string)$s['refresh_jwt']);
        if ($r[0] === 200 && !empty($r[1]['accessJwt'])) {
            bsky_sesion_guardar($pdo, $r[1] + ['handle' => $s['handle']]);
            return ['did' => $r[1]['did'], 'handle' => $r[1]['handle'] ?? $s['handle'], 'jwt' => $r[1]['accessJwt']];
        }
    }
    $r = bsky_http('com.atproto.server.createSession', ['identifier' => $c['handle'], 'password' => $c['pass']]);
    if ($r[0] !== 200 || empty($r[1]['accessJwt'])) throw new RuntimeException('no se pudo abrir sesión: ' . bsky_error($r));
    bsky_sesion_guardar($pdo, $r[1]);
    return ['did' => $r[1]['did'], 'handle' => $r[1]['handle'] ?? $c['handle'], 'jwt' => $r[1]['accessJwt']];
}
/** Llamada con sesión; si el token ha caducado antes de lo que decía, abre sesión nueva y repite una vez. */
function bsky_llamar(PDO $pdo, string $nsid, $body, string $ctype = 'application/json'): array {
    $s = bsky_sesion($pdo);
    $r = bsky_http($nsid, $body, $s['jwt'], $ctype);
    if (in_array($r[0], [400, 401], true) && in_array($r[1]['error'] ?? '', ['ExpiredToken', 'InvalidToken', 'AuthenticationRequired'], true)) {
        $s = bsky_sesion($pdo, true);
        $r = bsky_http($nsid, $body, $s['jwt'], $ctype);
    }
    return [$r, $s];
}

function bsky_grafemas(string $t): int { return function_exists('grapheme_strlen') ? (int)grapheme_strlen($t) : mb_strlen($t); }
function bsky_recorta(string $t, int $max): string {
    if (bsky_grafemas($t) <= $max) return $t;
    $c = function_exists('grapheme_substr') ? (string)grapheme_substr($t, 0, $max - 1) : mb_substr($t, 0, $max - 1);
    return rtrim($c, " \t\n,;:.-–—") . '…';
}
/** Texto sin marcas de Deltha (**negrita**, *cursiva*, > cita, [texto](url)) y en una línea: para la descripción de la tarjeta. */
function bsky_plano(?string $t): string {
    $t = (string)preg_replace('~\[([^\[\]]{1,200})\]\((https?://[^\s()<>]+)\)~u', '$1', (string)$t);
    $t = (string)preg_replace('~\*\*(?=\S)(.+?)(?<=\S)\*\*~su', '$1', $t);
    $t = titulo_plano($t);
    $t = (string)preg_replace('/^>\s?/mu', '', $t);
    return trim((string)preg_replace('/\s+/u', ' ', $t));
}
/** Dirección pública del sitio para los enlaces (el cron no tiene HTTP_HOST): config site_url o https://deltha.eu. */
function bsky_sitio(): string { return rtrim((string)cfg('site_url', 'https://deltha.eu'), '/'); }

/** Lo que se va a publicar de un envío: ['text', 'uri', 'title', 'description', 'lang', 'image' (ruta del fichero o null)]. */
function bsky_componer(array $st): array {
    $titulo = trim(titulo_plano((string)$st['title']));
    $medio  = trim((string)($st['source'] ?? ''));
    $hilo   = bsky_sitio() . '/hilo/' . (int)$st['story_id'];
    $alMedio = cfg('bluesky_link', 'hilo') === 'medio' && preg_match('~^https?://~i', (string)($st['url'] ?? ''));
    $cola = $medio !== '' ? "\n\n" . $medio : '';
    $text = bsky_recorta($titulo, BSKY_MAX_GRAFEMAS - bsky_grafemas($cola)) . $cola;
    $img = !empty($st['image']) ? DDD_MEDIA_DIR . '/' . basename((string)$st['image']) : null;
    return [
        'text' => $text, 'uri' => $alMedio ? url_con_utm((string)$st['url']) : $hilo, 'title' => bsky_recorta($titulo, 280),
        'description' => bsky_recorta(bsky_plano($st['content'] ?? ''), 280), 'lang' => preg_match('/^[a-z]{2}$/', (string)($st['lang'] ?? '')) ? (string)$st['lang'] : '',
        'image' => $img && is_file($img) ? $img : null,
    ];
}
/** Sube la foto de la tarjeta y devuelve el blob, o null (la publicación sale igual, sin foto). Si pesa más de lo que admite
 *  Bluesky se recomprime a JPEG bajando la calidad. */
function bsky_subir_foto(PDO $pdo, string $file): ?array {
    $bytes = @file_get_contents($file);
    if ($bytes === false || $bytes === '') return null;
    $mime = 'image/jpeg';
    if (strlen($bytes) > BSKY_MAX_BLOB || !str_starts_with($bytes, "\xFF\xD8")) {   // en /media todo es JPEG; por si acaso, se rehace
        $im = @imagecreatefromstring($bytes);
        if (!$im) return null;
        foreach ([80, 65, 50] as $q) {
            ob_start(); imagejpeg($im, null, $q); $bytes = (string)ob_get_clean();
            if (strlen($bytes) <= BSKY_MAX_BLOB) break;
        }
        imagedestroy($im);
        if (strlen($bytes) > BSKY_MAX_BLOB) return null;
    }
    [$r] = bsky_llamar($pdo, 'com.atproto.repo.uploadBlob', $bytes, $mime);
    return $r[0] === 200 && isset($r[1]['blob']) ? $r[1]['blob'] : null;
}
/** Publica un envío. Devuelve ['uri' => at://…, 'url' => https://bsky.app/…]. Lanza RuntimeException si Bluesky no lo acepta. */
function bsky_publicar(PDO $pdo, array $st): array {
    $p = bsky_componer($st);
    $ext = ['uri' => $p['uri'], 'title' => $p['title'], 'description' => $p['description']];
    if ($p['image'] && ($blob = bsky_subir_foto($pdo, $p['image']))) $ext['thumb'] = $blob;
    $rec = ['$type' => 'app.bsky.feed.post', 'text' => $p['text'], 'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'embed' => ['$type' => 'app.bsky.embed.external', 'external' => $ext]];
    if ($p['lang'] !== '') $rec['langs'] = [$p['lang']];
    $s0 = bsky_sesion($pdo);
    [$r, $s] = bsky_llamar($pdo, 'com.atproto.repo.createRecord', ['repo' => $s0['did'], 'collection' => 'app.bsky.feed.post', 'record' => $rec]);
    if ($r[0] !== 200 || empty($r[1]['uri'])) throw new RuntimeException(bsky_error($r));
    $uri = (string)$r[1]['uri'];
    return ['uri' => $uri, 'url' => 'https://bsky.app/profile/' . $s['handle'] . '/post/' . substr($uri, (int)strrpos($uri, '/') + 1)];
}

/** Portadas que se publican en Bluesky (config bluesky_portadas, lista separada por comas; vacía = todas). */
function bluesky_portada_ok(?string $portada): bool {
    $l = array_filter(array_map('trim', explode(',', strtolower((string)cfg('bluesky_portadas', '')))));
    return !$l || in_array(strtolower((string)$portada), $l, true);
}
/** El ciclo acaba de subir este envío a portada: queda pendiente de publicar. No hace red ni rompe nunca el ciclo. */
function bluesky_encolar(PDO $pdo, int $storyId, ?string $portada): void {
    if (!bsky_on() || !bluesky_portada_ok($portada)) return;
    try { $pdo->prepare("INSERT IGNORE INTO bluesky_posts (story_id) VALUES (?)")->execute([$storyId]); } catch (Throwable $e) {}
}
/** Pasada del cron: publica los pendientes (bluesky_per_tick como mucho). Devuelve las líneas del registro. */
function bluesky_tick(PDO $pdo): array {
    if (!bsky_on()) return [];
    $log = [];
    $max = max(1, (int)cfg('bluesky_max_tries', 3));
    // lo que lleva demasiado esperando ya no es noticia: se deja
    $pdo->prepare("UPDATE bluesky_posts SET status = 'caducado' WHERE status = 'pendiente' AND created < NOW() - INTERVAL ? HOUR")->execute([max(1, (int)cfg('bluesky_max_hours', 6))]);
    $q = $pdo->prepare("SELECT b.tries, s.* FROM bluesky_posts b JOIN stories s ON s.story_id = b.story_id
                         WHERE b.status = 'pendiente' AND (b.tried_at IS NULL OR b.tried_at < NOW() - INTERVAL 2 MINUTE) ORDER BY b.created LIMIT ?");
    $q->bindValue(1, max(1, min(10, (int)cfg('bluesky_per_tick', 2))), PDO::PARAM_INT);
    $q->execute();
    foreach ($q->fetchAll() as $st) {
        $id = (int)$st['story_id'];
        if ($st['status'] !== 'destacadas') {   // retirado de portada (moderación, borrado) antes de salir
            $pdo->prepare("UPDATE bluesky_posts SET status = 'omitido' WHERE story_id = ?")->execute([$id]);
            continue;
        }
        try {
            $r = bsky_publicar($pdo, $st);
            $pdo->prepare("UPDATE bluesky_posts SET status = 'publicado', uri = ?, error = NULL, tries = tries + 1, tried_at = NOW(), posted_at = NOW() WHERE story_id = ?")->execute([$r['uri'], $id]);
            $log[] = "bluesky: publicado #$id → {$r['url']}";
        } catch (Throwable $e) {
            $n = (int)$st['tries'] + 1;
            $pdo->prepare("UPDATE bluesky_posts SET status = ?, error = ?, tries = ?, tried_at = NOW() WHERE story_id = ?")
                ->execute([$n >= $max ? 'error' : 'pendiente', mb_substr($e->getMessage(), 0, 250), $n, $id]);
            $log[] = "bluesky: ERROR #$id (intento $n de $max): " . $e->getMessage();
            if (str_contains($e->getMessage(), 'abrir sesión') || str_contains($e->getMessage(), 'RateLimit')) break;   // sin sesión o con el tope alcanzado no tiene sentido seguir en esta pasada
        }
    }
    return $log;
}
