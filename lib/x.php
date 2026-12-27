<?php
/** lib/x.php — borradores para la cuenta de Deltha en X (migra-238, 22/12/2026, pedido por Ángel).
 *
 *  En X Deltha NO publica sola. Programar la web de X va contra sus normas de automatización (suspensión de la cuenta) y la API
 *  cobra por publicación, más si lleva enlace. Así que aquí solo se prepara: el ciclo apunta en `x_posts` lo que sube a portada
 *  (x_encolar, tras el commit de run_cycle), la IA local propone el texto (tarea «x_post» del worker, lib/ia.php) y el cron
 *  (x_tick, desde scripts/promocionar.php) mira si el medio enlazado tiene cuenta en X. Un administrador lo repasa en /x
 *  (public/x.php), confirma dos cosas —el texto y la mención— y el botón abre el redactor de X ya relleno (x_intent): publica él.
 *
 *  La cuenta de cada medio vive en `x_cuentas`, por dominio del enlace, como historial: la que se encuentra en la web del medio
 *  y cada una que se confirma a mano añaden una fila, y la mención que se ofrece es siempre la última del dominio (x_cuenta_de).
 *  Una fila con el handle vacío quiere decir «este medio, sin mención». Nunca se apunta una cuenta que no salga de la propia
 *  web del medio o de un administrador: una mención equivocada molesta a un tercero. */
declare(strict_types=1);
require_once __DIR__ . '/bluesky.php';   // bsky_recorta(), bsky_plano(), bsky_sitio()

const X_MAX      = 280;   // caracteres de un tuit
const X_URL_LEN  = 23;    // lo que cuenta cualquier enlace en X (t.co), sea cual sea su largo
/** Cuentas que aparecen en las webs de los medios y no son la del medio: la de la plataforma del blog o botones de compartir. */
const X_NO_SON = ['x', 'twitter', 'share', 'intent', 'home', 'search', 'hashtag', 'i', 'explore', 'login', 'signup', 'privacy', 'tos',
                  'substack', 'substackinc', 'wordpressdotcom', 'wordpress', 'medium', 'blogger', 'youtube', 'google', 'ghost', 'beehiiv', 'tumblr'];

function x_on(): bool { return cfg('x_on', '0') === '1'; }

/** Dominio de un enlace para x_cuentas: el host en minúsculas y sin «www.». '' si no hay enlace o es de YouTube (el vídeo es de
 *  un canal, no de youtube.com: no hay cuenta «del medio» que valga para todo el dominio). */
function x_dominio(?string $url): string {
    $h = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
    $h = (string)preg_replace('~^www\d*\.~', '', $h);
    if ($h === '' || strlen($h) > 120 || preg_match('~(^|\.)(youtube\.com|youtu\.be)$~', $h)) return '';
    return $h;
}
/** Una cuenta de X bien escrita, sin la @ (acepta «@medio» y «https://x.com/medio»). '' si no lo es. */
function x_handle(?string $h): string {
    $h = trim((string)$h);
    if (preg_match('~^https?://(?:www\.|mobile\.)?(?:x|twitter)\.com/@?([A-Za-z0-9_]{1,15})/?(?:[?#].*)?$~i', $h, $m)) $h = $m[1];
    $h = ltrim($h, '@');
    return preg_match('/^[A-Za-z0-9_]{1,15}$/', $h) ? $h : '';
}
/** La cuenta que toca mencionar para un dominio: la última fila de x_cuentas. null = no hay ninguna apuntada; '' = sin mención. */
function x_cuenta_de(PDO $pdo, string $dominio): ?string {
    if ($dominio === '') return null;
    $q = $pdo->prepare("SELECT handle FROM x_cuentas WHERE dominio = ? ORDER BY cuenta_id DESC LIMIT 1");
    $q->execute([$dominio]);
    $r = $q->fetchColumn();
    return $r === false ? null : (string)$r;
}
/** Apunta la cuenta de un dominio si no es ya la última. Devuelve true si añadió fila. */
function x_cuenta_apuntar(PDO $pdo, string $dominio, string $handle, string $origen = 'mano', ?int $userId = null): bool {
    if ($dominio === '' || ($handle !== '' && x_handle($handle) === '')) return false;
    $ult = x_cuenta_de($pdo, $dominio);
    if ($ult !== null && strcasecmp($ult, $handle) === 0) return false;
    if ($ult === null && $handle === '') return false;   // sin cuenta apuntada, «ninguna» no añade nada (y taparía la búsqueda en la web del medio)
    $pdo->prepare("INSERT INTO x_cuentas (dominio, handle, origen, user_id) VALUES (?,?,?,?)")->execute([$dominio, $handle, $origen === 'web' ? 'web' : 'mano', $userId]);
    return true;
}

/** Cuenta de X que declara una página en su etiqueta twitter:site. '' si no la declara o no es del medio. */
function x_de_meta(string $html): string {
    if (!preg_match_all('~<meta\b[^>]*>~i', substr($html, 0, 400000), $mm)) return '';
    foreach ($mm[0] as $tag) {
        if (!preg_match('~\b(?:name|property)\s*=\s*["\']twitter:site["\']~i', $tag)) continue;
        if (!preg_match('~\bcontent\s*=\s*["\']([^"\']*)["\']~i', $tag, $c)) continue;
        $h = x_handle(html_entity_decode($c[1], ENT_QUOTES));
        if ($h !== '' && !in_array(strtolower($h), X_NO_SON, true)) return $h;
    }
    return '';
}
/** Cuenta de X más enlazada en una página (la portada del medio: cabecera y pie suelen llevarla). '' si no hay una clara. */
function x_de_enlaces(string $html): string {
    if (!preg_match_all('~href\s*=\s*["\']https?://(?:www\.|mobile\.)?(?:x|twitter)\.com/@?([A-Za-z0-9_]{1,15})/?(?:\?[^"\']*)?["\']~i', $html, $m)) return '';
    $n = [];
    foreach ($m[1] as $h) { $k = strtolower($h); if (!in_array($k, X_NO_SON, true)) $n[$k] = ($n[$k] ?? 0) + 1; }
    if (!$n) return '';
    arsort($n);
    $k = array_keys($n);
    if (count($k) > 1 && $n[$k[0]] === $n[$k[1]]) return '';   // empate entre dos cuentas: no se adivina
    foreach ($m[1] as $h) if (strtolower($h) === $k[0]) return $h;   // con las mayúsculas de la web
    return '';
}
/** Busca en la red la cuenta de X del medio de un enlace: twitter:site del artículo; si no, twitter:site o enlaces de su portada.
 *  '' si no aparece. Sale a la red (http_get, que no deja llegar a direcciones internas): solo desde el cron. */
function x_buscar_cuenta(string $url): string {
    if (!preg_match('~^https?://~i', $url)) return '';
    require_once __DIR__ . '/imagen.php';   // http_get()
    $html = (string)http_get($url, 8, 800000);
    if ($html !== '' && ($h = x_de_meta($html)) !== '') return $h;
    $p = parse_url($url);
    $home = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . '/';
    if (rtrim($home, '/') === rtrim($url, '/')) return $html !== '' ? x_de_enlaces($html) : '';
    $html = (string)http_get($home, 8, 800000);
    if ($html === '') return '';
    return x_de_meta($html) ?: x_de_enlaces($html);
}

/** Enlace que lleva el tuit de un envío (config x_link: al hilo de Deltha o al artículo del medio). */
function x_enlace(array $st): string {
    $hilo = bsky_sitio() . '/hilo/' . (int)$st['story_id'];
    return cfg('x_link', 'hilo') === 'medio' && preg_match('~^https?://~i', (string)($st['url'] ?? '')) ? url_con_utm((string)$st['url']) : $hilo;
}
/** Cola de la mención: « vía @medio» ('' sin cuenta). */
function x_cola(string $handle): string {
    if ($handle === '') return '';
    $via = trim((string)cfg('x_via', 'vía'));
    return ' ' . ($via !== '' ? $via . ' ' : '') . '@' . $handle;
}
/** Caracteres que quedan para el texto con esa mención (el enlace cuenta X_URL_LEN y un espacio). */
function x_hueco(string $handle): int { return X_MAX - X_URL_LEN - 1 - mb_strlen(x_cola($handle)); }
/** Texto limpio de un tuit: una línea por párrafo, sin enlaces ni menciones que no ha puesto nadie. */
function x_texto_limpio(?string $t): string {
    $t = (string)preg_replace('~https?://\S+~u', '', (string)$t);
    $t = (string)preg_replace('/(?<![\w@])@(\w{1,15})/u', '$1', $t);   // una @ suelta mencionaría a un desconocido
    $t = (string)preg_replace('/[ \t]+/u', ' ', $t);
    return trim((string)preg_replace('/\s*\n\s*/u', "\n", $t));
}
/** Texto que se propone para un envío: el de la IA si ha llegado; si no, el titular. */
function x_propuesta(array $st): string {
    $t = x_texto_limpio($st['x_texto'] ?? '');
    return $t !== '' ? $t : trim(titulo_plano((string)$st['title']));
}
/** Dirección que abre el redactor de X con el tuit ya escrito. No publica nada: lo hace quien pulse «Postear» allí. */
function x_intent(string $texto, string $url): string {
    return 'https://x.com/intent/post?' . http_build_query(['text' => $texto, 'url' => $url], '', '&', PHP_QUERY_RFC3986);
}

function x_portada_ok(?string $portada): bool {
    $l = array_filter(array_map('trim', explode(',', strtolower((string)cfg('x_portadas', '')))));
    return !$l || in_array(strtolower((string)$portada), $l, true);
}
/** Pide a la IA local el texto del tuit de un envío. No hace red: solo encola. */
function x_pedir_texto(PDO $pdo, array $st): ?int {
    $txt = "NOTICIA\n<datos>\nTitular: " . trim(titulo_plano((string)$st['title'])) . "\n"
         . (trim((string)($st['source'] ?? '')) !== '' ? "Medio: " . trim((string)$st['source']) . "\n" : '')
         . (($l = bsky_recorta(bsky_plano($st['content'] ?? ''), 600)) !== '' ? "Entradilla: $l\n" : '') . "</datos>";
    return ia_pedir($pdo, 'x_post', ['user' => $txt], 'story', (int)$st['story_id']);
}
/** El ciclo acaba de subir este envío a portada: queda como borrador y se pide su texto. No hace red ni rompe nunca el ciclo. */
function x_encolar(PDO $pdo, int $storyId, ?string $portada): void {
    if (!x_on() || !x_portada_ok($portada)) return;
    try {
        $q = $pdo->prepare("INSERT IGNORE INTO x_posts (story_id) VALUES (?)"); $q->execute([$storyId]);
        if (!$q->rowCount()) return;
        $s = $pdo->prepare("SELECT story_id, title, source, content FROM stories WHERE story_id = ?"); $s->execute([$storyId]);
        if ($st = $s->fetch()) x_pedir_texto($pdo, $st);
    } catch (Throwable $e) {}
}
/** Llega el texto del worker: se guarda en el borrador si sigue pendiente. */
if (function_exists('ia_handler')) ia_handler('x_post', function (PDO $pdo, array $job, array $res): void {
    $t = x_texto_limpio((string)($res['texto'] ?? ($res['text'] ?? '')));
    if ($t === '') return;
    $pdo->prepare("UPDATE x_posts SET texto = ? WHERE story_id = ? AND status = 'pendiente'")->execute([mb_substr($t, 0, 500), (int)$job['ref_id']]);
});

/** Pasada del cron: retira los borradores viejos y busca la cuenta de X de los medios que aún no tienen ninguna apuntada
 *  (dos envíos por pasada, que cada uno son una o dos páginas). Devuelve las líneas del registro. */
function x_tick(PDO $pdo): array {
    if (!x_on()) return [];
    $log = [];
    $pdo->prepare("UPDATE x_posts SET status = 'caducado' WHERE status = 'pendiente' AND created < NOW() - INTERVAL ? HOUR")->execute([max(1, (int)cfg('x_max_hours', 48))]);
    $q = $pdo->query("SELECT p.story_id, s.url FROM x_posts p JOIN stories s ON s.story_id = p.story_id WHERE p.status = 'pendiente' AND p.buscada = 0 ORDER BY p.created LIMIT 2");
    foreach ($q->fetchAll() as $r) {
        $id = (int)$r['story_id'];
        $pdo->prepare("UPDATE x_posts SET buscada = 1 WHERE story_id = ?")->execute([$id]);   // antes de salir a la red: si la página cuelga el cron, no se repite
        $dom = x_dominio($r['url']);
        if ($dom === '' || cfg('x_buscar', '1') !== '1' || x_cuenta_de($pdo, $dom) !== null) continue;
        try {
            $h = x_buscar_cuenta((string)$r['url']);
            if ($h !== '' && x_cuenta_apuntar($pdo, $dom, $h, 'web')) $log[] = "x: $dom → @$h (leída en su web)";
            elseif ($h === '') $log[] = "x: $dom sin cuenta de X a la vista (#$id)";
        } catch (Throwable $e) { $log[] = "x: ERROR buscando la cuenta de $dom: " . $e->getMessage(); }
    }
    return $log;
}
/** Borradores pendientes, con lo necesario para pintarlos en /x. */
function x_pendientes(PDO $pdo, int $max = 60): array {
    $q = $pdo->prepare("SELECT s.*, p.texto AS x_texto, p.buscada AS x_buscada, p.created AS x_created FROM x_posts p JOIN stories s ON s.story_id = p.story_id
                         WHERE p.status = 'pendiente' ORDER BY p.created DESC LIMIT ?");
    $q->bindValue(1, $max, PDO::PARAM_INT); $q->execute();
    return $q->fetchAll();
}
