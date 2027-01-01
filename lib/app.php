<?php
/**
 * lib/app.php — bootstrap comun de todas las paginas.
 *
 * Reglas:
 *  - Ningun anonimo recibe cookie: solo se arranca sesion si ya existe
 *    la cookie (usuario logueado) o en el propio login.
 *  - Sin JS obligatorio, sin recursos de terceros.
 */
declare(strict_types=1);
mb_internal_encoding('UTF-8');
date_default_timezone_set('Europe/Madrid');

define('DDD_ROOT', dirname(__DIR__));
define('DDD_MEDIA_DIR', DDD_ROOT . '/public/media');
/** Motivos del cuestionario de baja (/perfil -> /baja, migra-127): clave guardada en bajas.motivo => texto (se traduce con t()). */
const DDD_BAJA_MOTIVOS = ['' => 'Prefiero no contestar', 'entiendo' => 'No entiendo la plataforma', 'gusta' => 'No me gusta la plataforma',
                          'usuarios' => 'He tenido una mala experiencia con otros usuarios', 'admin' => 'He tenido una mala experiencia con la administración', 'otra' => 'Otra (cuéntanos abajo)'];
define('DDD_SESSION', 'ddd_s');
define('DDD_CSS_VER', 359);   // subir al cambiar ddd.css o los .js que se sirven con esta version

/* ---- credenciales fuera del repo ---------------------------------- */
$ini = @parse_ini_file('/etc/deltha/config.ini', true);
if ($ini === false) {
    $ini = @parse_ini_file(DDD_ROOT . '/config.ini', true);   // fallback dev
}
if ($ini === false || !isset($ini['db'])) {
    http_response_code(500);
    exit('Falta /etc/deltha/config.ini');
}
// Zona horaria unica para web y CLI (cron): si difieren, NOW() de MySQL
// se desplaza y el ciclo no ve cumplidos los 30 min de las nuevas.
date_default_timezone_set($ini['app']['timezone'] ?? 'Europe/Madrid');
$pdo = new PDO($ini['db']['dsn'], $ini['db']['user'], $ini['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '" . date('P') . "'");   // NOW() de MySQL alineado con la hora de PHP
$DDD_SECRET = $ini['app']['secret'] ?? 'cambia-este-secreto';

/* ---- config de BD -------------------------------------------------- */
$CFG = [];
foreach ($pdo->query("SELECT ckey, cvalue FROM config") as $r) {
    $CFG[$r['ckey']] = $r['cvalue'];
}
function cfg(string $k, $default = null) { global $CFG; return $CFG[$k] ?? $default; }
/** Logo del sitio: el subido en Admin > Logo (/media/logo) o el de serie. El oscuro cae al claro personalizado si no hay uno propio. */
function logo_src(string $mode): string {
    $f = cfg($mode === 'dark' ? 'logo_dark' : 'logo_light');
    if (!$f && $mode === 'dark') $f = cfg('logo_light');
    return $f ? '/media/logo/' . rawurlencode($f) : ($mode === 'dark' ? '/img/logo-dark.png' : '/img/logo.png');
}
/** Icono del sitio (favicon, pantalla de inicio, PWA): el subido en Admin > Logo (config logo_icon = base del nombre en /media/logo,
 *  con variantes -64/-180/-192/-512/-512m) o los de serie. $size: 64 | 180 | 192 | 512 | '512m' (maskable). */
function icon_src($size): string {
    $b = (string)cfg('logo_icon');
    if ($b) return '/media/logo/' . rawurlencode($b) . "-$size.png";
    return ['64' => '/img/favicon.png', '180' => '/img/icon-180.png', '192' => '/app/icon-192.png', '512' => '/app/icon-512.png', '512m' => '/app/icon-512-maskable.png'][(string)$size] ?? '/img/favicon.png';
}

/* ---- sesion solo si ya hay cookie (nunca para anonimos) ------------
 * De serie PHP cierra la sesion sola: la cookie muere al cerrar el navegador (session.cookie_lifetime = 0) y el
 * servidor borra el fichero de sesion a los 24 min de inactividad (session.gc_maxlifetime = 1440). Por eso «se
 * cerraban las sesiones de vez en cuando». Aqui dura config.session_days (30) y el plazo cuenta desde la ultima
 * visita, no desde que se entro. En el droplet hace falta ademas un .ini en conf.d de php-fpm: el limpiador de
 * sesiones de Debian/Ubuntu lee gc_maxlifetime de php.ini + conf.d, no de aqui ni del pool (ver README, «Sesiones»). */
/** Dias que dura la sesion iniciada. */
function session_dias(): int { return max(1, (int)cfg('session_days', 30)); }
/** ¿La peticion llega por HTTPS? (con Cloudflare delante, Apache puede verla como HTTP: entonces la cabecera lo dice). */
function es_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}
/** Arranca la sesion con la duracion de session_days (la usan app.php y login.php: los mismos parametros en los dos sitios). */
function session_arranca(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $ttl = session_dias() * 86400;
    ini_set('session.gc_maxlifetime', (string)$ttl);
    // (19/10/2026) PHP, con sesion, manda «Cache-Control: no-store» y el navegador no guarda la pagina para «atras»: vuelve a pedirla y
    // aparece arriba. Con private/no-cache sigue sin cachearse entre usuarios (ni en Cloudflare) pero «atras» vuelve al punto exacto.
    // Las paginas que de verdad no deben guardarse (login, cambiar-skin, ir…) ya mandan su propio no-store.
    session_cache_limiter('');
    header('Cache-Control: private, no-cache');
    session_start(['cookie_lifetime' => $ttl, 'cookie_httponly' => true, 'cookie_secure' => es_https(), 'cookie_samesite' => 'Lax', 'use_strict_mode' => true]);
}
/** Vuelve a mandar la cookie en cada visita: asi el plazo corre desde la ultima vez y no desde que se entro. */
function session_refresca(): void {
    if (session_status() !== PHP_SESSION_ACTIVE || headers_sent()) return;
    setcookie(session_name(), session_id(), ['expires' => time() + session_dias() * 86400, 'path' => '/', 'httponly' => true, 'secure' => es_https(), 'samesite' => 'Lax']);
}
$USER = null;
session_name(DDD_SESSION);
if (isset($_COOKIE[DDD_SESSION])) {
    session_arranca();
    if (!empty($_SESSION['uid'])) {
        $st = $pdo->prepare("SELECT user_id, login, level, aura, avatar, bio, theme, skin, landing, lang, src_mylang, src_langs, skin_propio FROM users WHERE user_id = ? AND verified = 1");
        $st->execute([$_SESSION['uid']]);
        $USER = $st->fetch() ?: null;
        if ($USER && PHP_SAPI !== 'cli') {   // ultima visita, como mucho una vez por minuto (para /estadisticas)
            session_refresca();   // ventana deslizante: mientras entre, no se le cierra la sesion
            $pdo->prepare("UPDATE users SET last_seen = NOW() WHERE user_id = ? AND (last_seen IS NULL OR last_seen < NOW() - INTERVAL 1 MINUTE)")
                ->execute([$USER['user_id']]);
            // modo hacker (cookie del navegador): se apunta en users.ui_hacker solo para el recuento de Admin > Internas (migra-227).
            // Una vez por sesión y cuando cambia; sin la migración, nada.
            $hk = (string)($_COOKIE['ddd_hacker'] ?? '') === '1' ? 1 : 0;
            if (($_SESSION['hk'] ?? null) !== $hk) {
                try { $pdo->prepare("UPDATE users SET ui_hacker = ? WHERE user_id = ? AND ui_hacker <> ?")->execute([$hk, $USER['user_id'], $hk]); $_SESSION['hk'] = $hk; } catch (Throwable $e) { /* migra-227 sin aplicar */ }
            }
        }
    }
}
require_once __DIR__ . '/contadores.php';   // lecturas y clics de cada envio (migra-120)
require_once __DIR__ . '/cache.php';     // cache Redis opcional: si Redis no esta, todo sigue contra MySQL
require_once __DIR__ . '/i18n.php';
i18n_load();
require_once __DIR__ . '/bloqueos.php';   // medios bloqueados (source_blocked)
require_once __DIR__ . '/avisos.php';     // campanita: menciones, respuestas y privados
require_once __DIR__ . '/seguir.php';     // seguir un hilo: aviso por cada comentario nuevo (migra-192)
require_once __DIR__ . '/iplog.php';      // registro de IP con caducidad: multicuentas y requerimientos (migra-193)
require_once __DIR__ . '/ghost.php';      // «Ghostear» a un usuario: velo simetrico, comentarios plegados (user_ghosts)
require_once __DIR__ . '/destacar.php';   // «Destacar»: envios y noticias RSS los primeros de su lista, con halo (migra-111)
require_once __DIR__ . '/analitica.php';  // analitica propia sin cookies (hits, ana_daily)
require_once __DIR__ . '/ia.php';         // capa comun de IA: ia_pedir() encola para el worker del PC, cada tarea su handler (migra-173)
require_once __DIR__ . '/vectores.php';   // vectores de titulares: «¿es la misma noticia?» al enviar y relacionadas del hilo, al momento (migra-175)
require_once __DIR__ . '/menu.php';       // catálogo de piezas y pestañas de los menús (26/11/2026)
require_once __DIR__ . '/sanciones.php';  // sanciones y apelaciones (migra-239)

/* ---- presencia anonima: huella no reversible (ip+navegador+dia, HMAC truncado)
 * guardada unos minutos, solo para contar visitantes en /estadisticas.
 * No se guarda la IP; el dia dentro de la huella impide seguir a nadie de un dia a otro. */
if ($USER === null && PHP_SAPI !== 'cli' && !preg_match('~bot|crawl|spider|slurp|fetch|monitor~i', $_SERVER['HTTP_USER_AGENT'] ?? '')) {
    $fp = substr(hash_hmac('sha256', client_ip() . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . date('Y-m-d'), $DDD_SECRET), 0, 16);
    try {
        $pdo->prepare("INSERT INTO presence (fp, seen) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE seen = NOW()")->execute([$fp]);
        if (random_int(1, 20) === 1) $pdo->exec("DELETE FROM presence WHERE seen < NOW() - INTERVAL 10 MINUTE");
    } catch (Throwable $e) { /* tabla aun sin crear: no romper la pagina */ }
}
function user(): ?array { global $USER; return $USER; }
/** «Abrir en una pestaña nueva los enlaces que salen de Deltha» (users.ext_blank, casilla del perfil; migra-229). Por defecto, no.
 *  Se lee una vez por sesion y se guarda en ella (el perfil la actualiza al guardar); sin la migracion, false. */
function ext_blank(): bool {
    global $pdo; $u = user();
    if (!$u) return false;
    if (!isset($_SESSION['ext_blank'])) {
        try { $st = $pdo->prepare("SELECT ext_blank FROM users WHERE user_id = ?"); $st->execute([(int)$u['user_id']]); $_SESSION['ext_blank'] = (int)$st->fetchColumn() === 1 ? 1 : 0; }
        catch (Throwable $e) { return false; }   // migra-229 sin aplicar: no se guarda, para volver a mirar
    }
    return (int)$_SESSION['ext_blank'] === 1;
}
function is_admin(): bool { $u = user(); return $u && $u['level'] === 'admin'; }
/** ¿Modera esta cuenta? Por nivel (mod, admin: lo pone el admin) o por aura: desde config.mod_aura (20; 0 = solo por nivel)
 *  cualquier registrado modera mientras la mantenga (el aura baja cada dia, asi que se pierde solo si deja de participar). */
function user_is_mod(?array $u): bool {
    if (!$u) return false;
    if (in_array($u['level'] ?? 'normal', ['mod', 'admin'], true)) return true;
    $min = (float)cfg('mod_aura', 20);
    return $min > 0 && (float)($u['aura'] ?? 0) >= $min;
}
function is_mod(): bool { return user_is_mod(user()); }
/** De donde le viene la moderacion: 'admin' | 'mod' (nivel) | 'aura' | '' (no modera). Para las fichas y admin -> Usuarios. */
function mod_origen(?array $u): string {
    if (!$u) return '';
    if ($u['level'] === 'admin') return 'admin';
    if ($u['level'] === 'mod') return 'mod';
    return user_is_mod($u) ? 'aura' : '';
}

/* ---- acceso privado temporal (clave) --------------------------------
 * Mientras config.access_key no este vacia, la web es privada: quien no
 * tenga la clave va a la puerta (/delta/clave.php) en vez de a la portada.
 * Pasan: usuarios logueados y quien haya introducido la clave en
 * /delta/clave.php (cookie tecnica ddd_k con un HMAC de la clave; cambiar
 * la clave en admin invalida todas las cookies). Vaciar access_key abre
 * la web y la cookie deja de tener efecto.
 * Las paginas exentas definen DDD_PUBLIC antes de incluir este fichero.
 * ------------------------------------------------------------------ */
define('DDD_KEY_COOKIE', 'ddd_k');
function gate_active(): bool { return trim((string)cfg('access_key', '')) !== ''; }
function gate_token(): string { global $DDD_SECRET; return hash_hmac('sha256', 'clave|' . trim((string)cfg('access_key', '')), $DDD_SECRET); }
function gate_open(): bool {
    if (!gate_active() || user()) return true;
    return isset($_COOKIE[DDD_KEY_COOKIE]) && hash_equals(gate_token(), (string)$_COOKIE[DDD_KEY_COOKIE]);
}
// En CLI (cron: promocionar.php, moderar.php) no hay cookie ni sesion: sin esta
// excepcion, con la clave activa redirect() hacia exit y el ciclo moria en silencio
// (nada salia del radar a las portadas, ni revelado, ni archivo, ni decaimiento de aura).
if (PHP_SAPI !== 'cli' && !defined('DDD_PUBLIC') && !gate_open()) redirect('/delta/clave.php');   // /que-es, privacidad, normas y algoritmo son publicas (DDD_PUBLIC)
/* ---- sanciones: un baneo temporal activo bloquea la cuenta (migra-239) ----
 * Solo afecta a usuarios con sesion: los anonimos siguen viendo el sitio igual. Las paginas que el sancionado tiene que
 * poder abrir (su expediente, la apelacion y salir) definen DDD_SANCION_OK antes de cargar app.php; el perfil solo deja
 * ver la pestaña «Sanciones» por GET. El login sigue funcionando y aterriza aqui. */
if (PHP_SAPI !== 'cli' && !defined('DDD_SANCION_OK') && ($su = user()) && sancion_activa($pdo, (int)$su['user_id'])) {
    redirect('/sanciones');
}

/* ---- helpers ------------------------------------------------------- */
/** Casilla «mostrar contraseña» para un formulario (la activa /app/pw.js; sin JS no aparece). */
function pw_toggle(): string {
    return "<span class=\"showpw\" hidden><label><input type=\"checkbox\"> mostrar contraseña</label></span><script src=\"/app/pw.js\" defer></script>";
}
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
/** Apunta un intento de registro en el historico permanente (tabla reg_log, migra-102; lo ve el admin en Procesos -> Registros).
 *  $estado: pendiente | activada | rechazado. Nunca rompe el registro: si la tabla no existe todavia, no hace nada. */
function reg_log_add(PDO $pdo, string $login, string $email, string $estado, string $motivo = '', int $uid = 0): void {
    try {
        $pdo->prepare("INSERT INTO reg_log (login, email, user_id, estado, motivo, activated) VALUES (?,?,?,?,?,?)")
            ->execute([mb_substr($login, 0, 64), mb_substr($email, 0, 128), $uid ?: null, $estado, mb_substr($motivo, 0, 160), $estado === 'activada' ? date('Y-m-d H:i:s') : null]);
    } catch (Throwable $e) { /* sin migra-102 */ }
}
/** Saltos de linea de un texto ya escapado, para pintarlo: como mucho una linea en blanco seguida (tres o mas saltos se quedan en dos) y
 *  cada salto pasa a ser un <br> SIN el salto literal detras. nl2br() dejaba «<br />\n» y, como los comentarios y el chat se pintan con
 *  white-space: pre-wrap, cada salto contaba dos veces (un parrafo aparte salia con tres lineas en blanco). */
function saltos(string $html): string {
    $html = preg_replace('/\n{3,}/', "\n\n", trim(str_replace(["\r\n", "\r"], "\n", $html)));
    return str_replace("\n", '<br>', $html);
}
/** Titular o entradilla en texto plano: fuera etiquetas HTML (incluidas las que llegan escapadas, como «&lt;span lang="gl"&gt;…»),
 *  entidades decodificadas y espacios normalizados. Para lo que viene de los feeds, de la og:title y de los formularios (08/10/2026). */
/** Cursivas en los titulares (06/12/2026, pedido por Ángel): lo que va *entre asteriscos* sale en cursiva (el título de un libro, de
 *  una película, una palabra en otro idioma). Es la única marca que admite un titular: ni negritas ni enlaces. El titular se guarda
 *  tal cual, con sus asteriscos.
 *   · titulo_html():  para pintarlo donde sale entero (tarjetas, hilo, foros…). Escapa y pone <i>.
 *   · titulo_plano(): sin los asteriscos, para donde no cabe HTML o se recorta: <title>, Open Graph, RSS, compartir, listas
 *     recortadas del lateral y de moderación. Devuelve texto SIN escapar: sigue haciendo falta h().
 *  Un asterisco suelto, o pegado a una letra por fuera («5*», «a*b*c»), no es una marca y se queda como está. */
const DDD_TITULO_CURSIVA = '~(?<![\\w*])\\*(?=\\S)([^*\\n]+?)(?<=\\S)\\*(?![\\w*])~u';
function titulo_html(?string $t): string { return (string)preg_replace(DDD_TITULO_CURSIVA, '<i>$1</i>', h((string)$t)); }
function titulo_plano(?string $t): string { return (string)preg_replace(DDD_TITULO_CURSIVA, '$1', (string)$t); }

/** Titular de un envío sin emojis ni dibujitos (08/12/2026, pedido por Ángel): los titulares no los llevan, pero quien envía los
 *  añadía a mano o venían con el título de la página («🟠 Puede que tengas que…»). Se quitan al guardar el envío (/enviar, /editar,
 *  agentes) y al proponer el titular en el paso 1. Fuera: pictogramas (U+1F000–1FAFF, con banderas y tonos de piel), símbolos y
 *  dingbats (☀ ✅ ❤ ⭐ ⬛ ▶ ⌚), y lo que los acompaña (selector de variación, unión de ancho cero, tecla). Se quedan las letras de
 *  cualquier alfabeto, las flechas (→), ©, ® y ™ y toda la puntuación. Si al quitarlos no queda nada, se deja como estaba. */
function titulo_sin_emojis(string $t): string {
    $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2300}-\x{23FF}\x{25A0}-\x{27BF}\x{2B00}-\x{2BFF}\x{3030}\x{303D}\x{3297}\x{3299}\x{FE00}-\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]+/u', ' ', $t);
    if ($s === null) return $t;
    $s = trim(preg_replace('/\s{2,}/u', ' ', $s) ?? $s);
    $s = preg_replace('/^[\s\-–—|·:,;.]+(?=\p{L}|\p{N}|[¿¡«"“(\[*])/u', '', $s) ?? $s;   // «🟠 - Titular» no se queda en «- Titular»
    return $s !== '' ? $s : trim($t);
}

/** Titulos en mayusculas («EL GOBIERNO APRUEBA...»): si mas del 70 % de las letras son mayusculas y hay al menos tres palabras, se
 *  pasa a frase normal: minusculas, mayuscula inicial y tras . ! ? : y las siglas corrientes (PSOE, UE, EEUU...) se respetan. Lo pidio
 *  Angel el 16/11/2026 para que no se envien titulares a gritos. Un titulo normal no se toca. */
function titulo_normalizar(string $t): string {
    $t = trim($t);
    $letras = preg_replace('/[^\p{L}]/u', '', $t);
    if (mb_strlen($letras) < 12 || str_word_count(preg_replace('/[^\p{L}\s]/u', ' ', $t)) < 3) return $t;
    $may = mb_strlen(preg_replace('/[^\p{Lu}]/u', '', $letras));
    if ($may / max(1, mb_strlen($letras)) <= 0.7) return $t;
    $siglas = ['EEUU', 'EE.UU.', 'UE', 'PSOE', 'PP', 'VOX', 'OTAN', 'ONU', 'FMI', 'BCE', 'IA', 'PIB', 'RTVE', 'TVE', 'UCO', 'CIS', 'INE', 'DANA', 'CGPJ', 'TC', 'TS', 'OPA', 'ERE', 'ERTE', 'LGTBI', 'FBI', 'CIA', 'NASA', 'USA', 'UK', 'EU', 'NBA', 'NFL', 'OCDE', 'UEFA', 'FIFA', 'SMI', 'BBVA', 'MIR', 'ETA', 'DNI', 'IVA', 'IRPF', 'ONG', 'PNV', 'ERC', 'BNG', 'OMS', 'ONCE', 'AVE', 'RENFE', 'CEOE', 'UGT', 'CCOO', 'OK', 'TV', 'PC', 'GPT', 'CEO', 'DGT', 'CNMC', 'CNMV', 'BOE', 'ITV', 'ADN', 'VIH', 'SIDA', 'UCI', 'URSS', 'RAE', 'COI', 'JJOO', 'F1', 'LGBT', 'LGTB', 'RRSS', 'IPC', 'PIN', 'SMS', 'GPS', 'EH', 'CUP', 'UPN', 'CC', 'AI', 'US', 'UN', 'NATO', 'EU', 'IMF', 'WHO', 'BBC', 'CNN', 'NYT', 'MIT'];
    $sig = array_fill_keys(array_map('mb_strtoupper', $siglas), true);
    $out = ''; $inicio = true;
    foreach (preg_split('/(\s+)/u', $t, -1, PREG_SPLIT_DELIM_CAPTURE) as $w) {
        if ($w === '' || preg_match('/^\s+$/u', $w)) { $out .= $w; continue; }
        $nucleo = trim($w, "¿¡?!.,;:()[]\"'«»“”‘’-–—*");   // el * de las cursivas (*UE*) tampoco estorba a las siglas
        if (isset($sig[mb_strtoupper($nucleo)])) { $out .= $w; $inicio = (bool)preg_match('/[.!?:]$/u', $w); continue; }
        $l = mb_strtolower($w);
        if ($inicio) $l = preg_replace_callback('/\p{L}/u', fn($m) => mb_strtoupper($m[0]), $l, 1);
        $out .= $l;
        $inicio = (bool)preg_match('/[.!?:]$/u', $w);
    }
    return $out;
}
function texto_plano(?string $s): string {
    $t = html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8');   // primero: «&lt;span&gt;» pasa a ser una etiqueta de verdad
    $t = strip_tags(preg_replace('~<br\s*/?>|</p>~i', ' ', $t));
    $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');           // segundo: lo doblemente escapado (&amp;amp;)
    return trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $t));
}
/** URLs sueltas del texto (ya escapado con h()) → enlaces (nofollow, recortados a 60 caracteres). Lo usan los comentarios y el Chat.
 *  No toca lo que ya es un atributo o va dentro de una etiqueta (lookbehind de comillas y >); la puntuacion final se queda fuera del enlace. */
function enlaces(string $html): string {
    if (!str_contains($html, '://')) return $html;
    return preg_replace_callback('~(?<![">=/])\bhttps?://[^\s<]+~', function ($m) {
        $url = rtrim(preg_split('~&(?:quot|lt|gt|#0?39);~', $m[0])[0], '.,;:)');   // una comilla o < > escritos por el usuario (ya escapados) cierran la URL
        $tail = substr($m[0], strlen($url));
        return "<a href=\"$url\" rel=\"noopener nofollow\">" . h(mb_strimwidth(html_entity_decode($url, ENT_QUOTES), 0, 60, '…')) . "</a>$tail";
    }, $html);
}
/** Indicacion de las marcas de texto: la misma en articulos, comentarios, chat y mensajes privados (21/10/2026). */
function md_ayuda(bool $breve = false): string {   // $breve: solo lo que admite la entradilla de un envio (sin citas ni parrafos)
    if ($breve) return '<p class="meta mdhelp">' . t('Marcas: <code>**negrita**</code> · <code>*cursiva*</code> · <code>[texto](https://enlace)</code>.') . '</p>';
    return '<p class="meta mdhelp">' . t('Marcas: <code>**negrita**</code> · <code>*cursiva*</code> · una línea que empiece por <code>&gt;</code> es una cita · <code>[texto](https://enlace)</code>. Los párrafos se separan con una línea en blanco.') . '</p>';
}
function redirect(string $to): never { header("Location: $to"); exit; }
/** Registro de acciones de moderadores y admin (migra-134, 09/10/2026): tabla mod_log, se ve en admin -> Registro.
 *  Se llama al entrar en el POST de cada pagina de moderacion/administracion; apunta al terminar el script (tambien si hubo redirect),
 *  asi que recoge la accion (pagina:act), los campos enviados (sin contraseñas, recortados) y, si se le pasa $out, el resultado.
 *  $no_log: acciones de la pagina que no se apuntan (migra-191: escribir en la conversación no es una acción de moderación).
 *  $GLOBALS['DDD_LOG_ITEM'] = [tipo, id] enlaza la acción con su elemento y, a través de él, con su conversación. */
function mod_log_post(PDO $pdo, string $page, &$out = null, string $extra = '', array $no_log = []): void {   // $out: array de mensajes, texto de error o nada (por referencia: se lee al final)
    $u = user();
    if (!$u || !user_is_mod($u) || $_SERVER['REQUEST_METHOD'] !== 'POST') return;
    if (in_array((string)($_POST['act'] ?? ''), $no_log, true)) return;
    $campos = [];
    foreach ($_POST as $k => $v) {
        if (in_array($k, ['act', 't', 'js'], true) || preg_match('/pass|clave|pw|token/i', (string)$k)) continue;
        if (is_array($v)) $v = implode(',', array_map('strval', $v));
        $v = trim(preg_replace('/\s+/', ' ', (string)$v));
        if ($v === '') continue;
        $campos[] = $k . '=' . mb_strimwidth($v, 0, 120, '…');
    }
    if (!empty($_FILES)) foreach ($_FILES as $k => $f) if (!empty($f['name'])) $campos[] = "$k=[archivo " . (string)$f["name"] . "]";
    $accion = $page . (($_POST['act'] ?? '') !== '' ? ':' . (string)$_POST['act'] : '');
    $detalle = mb_strimwidth(implode(' · ', $campos), 0, 700, '…');
    $uid = (int)$u['user_id']; $ip = client_ip();
    register_shutdown_function(function () use ($pdo, $uid, $accion, $detalle, $extra, &$out, $ip) {
        // migra-191: el manejador decide de qué elemento trata la acción ya avanzada la petición
        $item = $GLOBALS['DDD_LOG_ITEM'] ?? null;
        $itType = in_array((string)($item[0] ?? ''), ['story', 'comment', 'chat'], true) ? (string)$item[0] : null;
        $itId = $itType !== null && (int)($item[1] ?? 0) > 0 ? (int)$item[1] : null;
        $res = $out ? mb_strimwidth(implode(' | ', array_map('strval', (array)$out)), 0, 500, '…') : null;
        if ($extra !== '') $res = trim($extra . ($res !== null ? " | $res" : ''));
        // migra-176: lo que haga falta para deshacer la acción, sellado con el estado en que quedó (mod_undo_seal)
        $ops = mod_undo_seal($pdo, mod_undo_ops());
        $undo = null;
        if ($ops) {
            $payload = ['ops' => $ops];
            if (!empty($GLOBALS['DDD_UNDO_META']) && is_array($GLOBALS['DDD_UNDO_META'])) $payload['meta'] = $GLOBALS['DDD_UNDO_META'];
            $undo = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $act = mb_substr($accion, 0, 60);
        try { $pdo->prepare("INSERT INTO mod_log (user_id, action, item_type, ref_id, detail, result, ip, undo_ops) VALUES (?,?,?,?,?,?,?,?)")->execute([$uid, $act, $itType, $itId, $detalle ?: null, $res, $ip, $undo]); }
        catch (Throwable $e) {   // sin la migración 191: la acción se apunta sin elemento
            try { $pdo->prepare("INSERT INTO mod_log (user_id, action, detail, result, ip, undo_ops) VALUES (?,?,?,?,?,?)")->execute([$uid, $act, $detalle ?: null, $res, $ip, $undo]); }
            catch (Throwable $e2) {   // sin la migración 173: se apunta la acción igualmente, sin poder deshacerla
                try { $pdo->prepare("INSERT INTO mod_log (user_id, action, detail, result, ip) VALUES (?,?,?,?,?)")->execute([$uid, $act, $detalle ?: null, $res, $ip]); } catch (Throwable $e3) {}
            }
        }
    });
}

/** Motivo de una edición de moderación (13/11/2026, pedido por Ángel): cuando un moderador cambia el texto de algo ajeno
 *  (envío, artículo, comentario, mensaje del Chat) escribe por qué, y ese motivo se le envía al autor por mensaje privado,
 *  en su idioma, igual que al eliminar un envío. El campo viaja en el POST, así que mod_log_post() lo deja en el registro. */
function mod_motivo_post(): string { return mb_substr(trim(preg_replace('/\s+/', ' ', post('motivo'))), 0, 300); }
function mod_motivo_campo(string $cuando = ''): string {   // $cuando: cuándo es obligatorio, si no es lo habitual
    return "<label>Motivo de la edición <small>(" . h($cuando !== '' ? $cuando : 'obligatorio si cambias el texto') . ": queda en el registro de moderación y se le envía al autor por mensaje)</small></label>"
         . "<input type=\"text\" name=\"motivo\" maxlength=\"300\" placeholder=\"p. ej. cambiada la palabra «nazi» por «ultra» para evitar problemas legales\" value=\"" . h(post('motivo')) . "\">";
}
/** $k: cadena del aviso (va por t_in() al idioma del autor); $a: sus argumentos, ya con el motivo; $path: enlace a lo editado. */
function mod_aviso_edicion(PDO $pdo, int $toId, string $path, string $k, ...$a): void {
    $me = (int)(user()['user_id'] ?? 0);
    if (!$toId || !$me || $toId === $me) return;
    try {
        $ql = $pdo->prepare("SELECT lang FROM users WHERE user_id = ?"); $ql->execute([$toId]);
        $al = (string)$ql->fetchColumn() ?: 'es';
        $pdo->prepare("INSERT INTO messages (from_id, to_id, content) VALUES (?,?,?)")->execute([$me, $toId, t_in($al, $k, ...$a) . ($path !== '' ? "\n" . abs_url($path) : '')]);
    } catch (Throwable $e) { /* el aviso no debe impedir la edición */ }
}

/* ---- deshacer una acción del registro (migra-176, 30/10/2026) ----------------------------------------
 * Cada manejador de /moderacion copia el estado de la fila ANTES de tocarla con mod_undo_row(); al terminar la petición,
 * mod_log_post() guarda esas operaciones inversas en mod_log.undo_ops, selladas con los valores que quedaron (mod_undo_seal).
 * mod_log_revert() las aplica al revés y solo si la fila sigue como la dejó la acción: si alguien la ha cambiado después,
 * se niega en vez de pisar el cambio. Las tablas y columnas que se pueden tocar están en MOD_UNDO_COLS y no hay más. */
const MOD_UNDO_COLS = [   // tabla => [clave primaria, columnas restaurables]
    'comments'        => ['comment_id', ['status', 'deleted', 'content', 'content_orig', 'edited_at']],
    'chat'            => ['msg_id',     ['status', 'deleted', 'deleted_at', 'content', 'content_orig']],
    'comment_reports' => ['report_id',  ['status', 'decided_by', 'decided']],
    'chat_reports'    => ['report_id',  ['status', 'decided_by', 'decided']],
    'mod_queue'       => ['item_id',    ['status', 'decided_by', 'processed', 'prev_status', 'category', 'score', 'verdict', 'reason', 'leased_until', 'attempts']],
    'sources'         => ['source_id',  ['slug', 'kind', 'name', 'home', 'descr', 'lang', 'topic_id', 'feed_portada', 'feed_nuevas', 'interval_min', 'status', 'last_error', 'listed', 'featured']],
    'topics'          => ['topic_id',   ['name', 'color', 'bonus']],
    'banned_domains'  => ['domain',     ['domain', 'reason', 'added_by']],
    'allowed_domains' => ['domain',     ['domain', 'reason', 'added_by']],
    'banned_sources'  => ['domain',     ['domain', 'reason', 'added_by']],
    'stories'         => ['story_id',   ['status', 'comments', 'title', 'content', 'url', 'source', 'topic_id', 'community_id', 'lang', 'image', 'forum_id', 'edited_at', 'indexable']],
];
/** Operaciones inversas pendientes de la petición. */
function mod_undo_add(array $op): void { $GLOBALS['DDD_UNDO'][] = $op; }
function mod_undo_ops(): array { return $GLOBALS['DDD_UNDO'] ?? []; }
/** Copia el estado actual de una fila antes de modificarla: al deshacer, esas columnas vuelven a tener estos valores.
 *  Devuelve false si la fila no existía (entonces la acción la va a crear y al deshacer se borra). */
function mod_undo_row(PDO $pdo, string $table, $id, array $cols = []): bool {
    if (!isset(MOD_UNDO_COLS[$table])) return false;
    [$pk, $validas] = MOD_UNDO_COLS[$table];
    $cols = array_values(array_unique(array_merge(array_intersect($cols ?: $validas, $validas), [$pk])));   // con la clave: sirve para reinsertar la fila
    if ($cols === []) return false;
    try {
        $q = $pdo->prepare("SELECT " . implode(', ', $cols) . " FROM $table WHERE $pk = ?"); $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return false; }
    if (!$row) { mod_undo_add(['t' => 'del', 'table' => $table, 'pk' => $pk, 'id' => $id]); return false; }
    mod_undo_add(['t' => 'set', 'table' => $table, 'pk' => $pk, 'id' => $id, 'set' => $row]);
    return true;
}
/** Las filas que la acción va a tocar de golpe (reportes de un comentario, por ejemplo): una operación por fila. */
function mod_undo_rows(PDO $pdo, string $table, array $ids, array $cols): void {
    foreach ($ids as $id) mod_undo_row($pdo, $table, $id, $cols);
}
/** La acción acaba de crear esta fila: al deshacer se borra. */
function mod_undo_created(string $table, $id): void {
    if (!isset(MOD_UNDO_COLS[$table])) return;
    mod_undo_add(['t' => 'del', 'table' => $table, 'pk' => MOD_UNDO_COLS[$table][0], 'id' => $id]);
}
/** Comentario con sus reportes (borrarlo o descartarlos cambia las dos cosas). */
function mod_undo_comment(PDO $pdo, int $cid, bool $reports = true): void {
    if (!mod_undo_row($pdo, 'comments', $cid, ['status', 'deleted', 'content', 'content_orig', 'edited_at'])) return;
    if (!$reports) return;
    try { $q = $pdo->prepare("SELECT report_id FROM comment_reports WHERE comment_id = ?"); $q->execute([$cid]); mod_undo_rows($pdo, 'comment_reports', $q->fetchAll(PDO::FETCH_COLUMN), ['status', 'decided_by', 'decided']); } catch (Throwable $e) {}
}
/** Mensaje del chat con sus reportes. */
function mod_undo_chat(PDO $pdo, int $mid): void {
    if (!mod_undo_row($pdo, 'chat', $mid, ['status', 'deleted', 'deleted_at', 'content', 'content_orig'])) return;
    try { $q = $pdo->prepare("SELECT report_id FROM chat_reports WHERE msg_id = ?"); $q->execute([$mid]); mod_undo_rows($pdo, 'chat_reports', $q->fetchAll(PDO::FETCH_COLUMN), ['status', 'decided_by', 'decided']); } catch (Throwable $e) {}
}
/** Sella las operaciones con el estado en que quedaron y las convierte en lo que de verdad hay que hacer al deshacer:
 *   · la fila sigue igual ...................... no se apunta nada (la acción falló o dejó el mismo valor);
 *   · la fila cambió ........................... se restaura a los valores de antes;
 *   · la acción la borró ....................... se vuelve a insertar tal como estaba;
 *   · la fila que la acción creó no existe ..... no se apunta nada.
 *  Devuelve null si algo va raro (mejor no ofrecer el deshacer que hacerlo mal). */
function mod_undo_seal(PDO $pdo, array $ops): ?array {
    $out = [];
    foreach ($ops as $op) {
        $t = $op['t'] ?? '';
        try {
            if ($t === 'set') {
                $cols = array_keys($op['set']);
                $q = $pdo->prepare("SELECT " . implode(', ', $cols) . " FROM {$op['table']} WHERE {$op['pk']} = ?"); $q->execute([$op['id']]);
                $now = $q->fetch(PDO::FETCH_ASSOC);
                if (!$now) { $out[] = ['t' => 'new', 'table' => $op['table'], 'pk' => $op['pk'], 'id' => $op['id'], 'vals' => $op['set']]; continue; }   // la borró la acción
                $cambio = false;
                foreach ($op['set'] as $c => $v) if ((string)$now[$c] !== (string)$v) { $cambio = true; break; }
                if (!$cambio) continue;
                $op['was'] = $now;
            } elseif ($t === 'del') {
                $q = $pdo->prepare("SELECT 1 FROM {$op['table']} WHERE {$op['pk']} = ?"); $q->execute([$op['id']]);
                if (!$q->fetchColumn()) continue;   // nunca llegó a crearse
            } else continue;
        } catch (Throwable $e) { return null; }
        $out[] = $op;
    }
    return $out;
}
/** ¿Puede este usuario deshacer esta fila del registro? (migra-176) Lo que hizo un administrador solo lo deshace un
 *  administrador: moderar por aura no llega a las decisiones de quien sí lo es. Si el autor ya no existe, tampoco. */
function mod_revert_puede(PDO $pdo, array $row, ?array $u = null): bool {
    $u = $u ?? user();
    if (!$u || !user_is_mod($u) || !empty($row['undone']) || empty($row['undo_ops'])) return false;
    if (($u['level'] ?? '') === 'admin') return true;
    try {
        $q = $pdo->prepare("SELECT level FROM users WHERE user_id = ?"); $q->execute([(int)$row['user_id']]);
        $autor = $q->fetchColumn();
    } catch (Throwable $e) { return false; }
    return $autor !== false && $autor !== null && $autor !== 'admin';
}
/** Deshace una acción apuntada en mod_log. null si fue bien; si no, el motivo (para enseñarlo tal cual). */
function mod_log_revert(PDO $pdo, int $log_id, int $by): ?string {
    try { $q = $pdo->prepare("SELECT * FROM mod_log WHERE log_id = ?"); $q->execute([$log_id]); $row = $q->fetch(); }
    catch (Throwable $e) { return 'falta la migración 176 (mod_log.undo_ops).'; }
    if (!$row) return 'esa acción no está en el registro.';
    if (!empty($row['item_type']) && (int)($row['ref_id'] ?? 0) > 0) $GLOBALS['DDD_LOG_ITEM'] = [(string)$row['item_type'], (int)$row['ref_id']];   // el deshacer se apunta con su elemento (migra-191)
    if (!empty($row['undone'])) return 'esa acción ya se deshizo el ' . date('d/m/Y H:i', strtotime((string)$row['undone'])) . '.';
    if (empty($row['undo_ops'])) return 'esa acción no se puede deshacer desde aquí.';
    if (!user_is_mod(user())) return 'no tienes permiso.';
    if (!mod_revert_puede($pdo, $row)) return 'esa acción la hizo un administrador: solo un administrador puede deshacerla.';
    $data = json_decode((string)($row['undo_ops'] ?? ''), true);
    $ops = is_array($data['ops'] ?? null) ? $data['ops'] : [];
    if (!$ops) return 'esa acción no se puede deshacer desde aquí.';
    $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
    $story_id = 0; $recalc_rel = false;
    foreach ($ops as $op) {
        if (($op['table'] ?? '') !== 'stories') continue;
        $story_id = (int)($op['id'] ?? 0);
        foreach (['title', 'content', 'url'] as $c) if (isset($op['set'][$c]) && array_key_exists($c, (array)($op['was'] ?? [])) && (string)$op['set'][$c] !== (string)$op['was'][$c]) { $recalc_rel = true; break; }
    }
    $pdo->beginTransaction();
    try {
        foreach (array_reverse($ops) as $op) {
            $tab = (string)($op['table'] ?? '');
            if (!isset(MOD_UNDO_COLS[$tab])) throw new RuntimeException('operación desconocida en el registro.');
            [$pk, $validas] = MOD_UNDO_COLS[$tab];
            if (($op['t'] ?? '') === 'set') {
                if (!empty($op['was'])) {   // nadie lo ha cambiado desde entonces
                    $q = $pdo->prepare("SELECT " . implode(', ', array_keys($op['was'])) . " FROM $tab WHERE $pk = ?"); $q->execute([$op['id']]);
                    $now = $q->fetch(PDO::FETCH_ASSOC);
                    if (!$now) throw new RuntimeException("el dato ya no existe ($tab #{$op['id']}).");
                    foreach ($op['was'] as $c => $v) if (array_key_exists($c, $now) && (string)$now[$c] !== (string)$v) throw new RuntimeException("alguien lo ha cambiado después ($tab #{$op['id']}: $c).");
                }
                $set = []; $args = [];
                foreach ((array)$op['set'] as $c => $v) if (in_array($c, $validas, true)) { $set[] = "$c = ?"; $args[] = $v; }
                if (!$set) continue;
                $args[] = $op['id'];
                $pdo->prepare("UPDATE $tab SET " . implode(', ', $set) . " WHERE $pk = ?")->execute($args);
            } elseif (($op['t'] ?? '') === 'new') {   // la acción borró la fila: se vuelve a insertar
                $newId = $op['id'] ?? ($op['vals'][$pk] ?? null);
                $q = $pdo->prepare("SELECT 1 FROM $tab WHERE $pk = ?"); $q->execute([$newId]);
                if ($q->fetchColumn()) throw new RuntimeException("ya hay otra fila con ese identificador ($tab #$newId): se ha vuelto a crear después.");
                $cols = []; $args = [];
                foreach ((array)$op['vals'] as $c => $v) if (in_array($c, $validas, true) || $c === $pk) { $cols[] = $c; $args[] = $v; }
                if (!$cols) throw new RuntimeException('no hay datos para reponer la fila.');
                $pdo->prepare("INSERT INTO $tab (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")->execute($args);
            } elseif (($op['t'] ?? '') === 'del') {
                $pdo->prepare("DELETE FROM $tab WHERE $pk = ?")->execute([$op['id']]);
            } else throw new RuntimeException('operación desconocida en el registro.');
        }
        if (!empty($meta['story_communities']) && is_array($meta['story_communities'])) mod_undo_apply_sc($pdo, $meta['story_communities']);
        $pdo->prepare("UPDATE mod_log SET undone = NOW(), undone_by = ? WHERE log_id = ?")->execute([$by, $log_id]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); return $e->getMessage(); }
    if ($recalc_rel && $story_id > 0) { try { story_relacionadas_calcular($pdo, $story_id); } catch (Throwable $e) {} }
    return null;
}
/** Restaura las pertenencias a comunidades de un envío (clave compuesta) que cambió una edición deshecha. */
function mod_undo_apply_sc(PDO $pdo, array $sc): void {
    $sid = (int)($sc['story_id'] ?? 0);
    if ($sid <= 0) return;
    $norm = function (array $rows): array {
        $out = [];
        foreach ($rows as $r) {
            $cid = (int)($r['community_id'] ?? 0);
            if ($cid <= 0) continue;
            $out[$cid] = [(int)($r['added_by'] ?? 0), (string)($r['created'] ?? '')];
        }
        ksort($out);
        return $out;
    };
    $before = $norm((array)($sc['before'] ?? [])); $after = $norm((array)($sc['after'] ?? []));
    $q = $pdo->prepare("SELECT community_id, added_by, created FROM story_communities WHERE story_id = ?"); $q->execute([$sid]);
    if ($norm($q->fetchAll(PDO::FETCH_ASSOC)) !== $after) throw new RuntimeException("alguien ha cambiado las comunidades del envío #$sid después.");
    $pdo->prepare("DELETE FROM story_communities WHERE story_id = ?")->execute([$sid]);
    if ($before) {
        $ins = $pdo->prepare("INSERT INTO story_communities (story_id, community_id, added_by, created) VALUES (?,?,?,?)");
        foreach ($before as $cid => [$byc, $created]) $ins->execute([$sid, $cid, $byc ?: null, $created]);
    }
}
// Los navegadores envian los textarea con CRLF: se normaliza a LF, que es lo que esperan los parrafos (\n\n) al pintar.
function post(string $k, string $d = ''): string { return trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST[$k] ?? $d))); }
/** Rangos desde los que Cloudflare llama al servidor (cloudflare.com/ips, sin cambios desde el 28/09/2023). Solo a una petición que
 *  llega desde ellos se le cree la cabecera CF-Connecting-IP (migra-193): quien llame al droplet saltándose Cloudflare podría escribir
 *  en ella la IP que quisiera. Si Cloudflare añade un rango, se pone en config.ip_proxies sin esperar a un despliegue. */
function ip_cf_ranges(): array {
    return ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
            '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
}
/** ¿Está la IP dentro del rango CIDR? Vale para IPv4 e IPv6; con datos que no son una IP o un rango, false. */
function ip_in_cidr(string $ip, string $cidr): bool {
    [$net, $bits] = array_pad(explode('/', trim($cidr), 2), 2, null);
    $a = @inet_pton($ip); $b = @inet_pton((string)$net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $max = strlen($a) * 8;
    $bits = $bits === null ? $max : (int)$bits;
    if ($bits < 0 || $bits > $max) return false;
    $full = intdiv($bits, 8); $rest = $bits % 8;
    if ($full && strncmp($a, $b, $full) !== 0) return false;
    if (!$rest) return true;
    $mask = 0xFF << (8 - $rest) & 0xFF;
    return (ord($a[$full]) & $mask) === (ord($b[$full]) & $mask);
}
/** ¿Viene la petición de un proxy de confianza? Cloudflare, lo que se añada en config.ip_proxies (rangos separados por comas o
 *  espacios) o el propio servidor (un proxy local: desde fuera nadie llega con una dirección de bucle). */
function ip_de_proxy(string $remote): bool {
    if ($remote === '127.0.0.1' || $remote === '::1') return true;
    $extra = preg_split('/[\s,]+/', (string)cfg('ip_proxies', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach (array_merge(ip_cf_ranges(), $extra) as $r) if (ip_in_cidr($remote, $r)) return true;
    return false;
}
/** IP de quien hace la petición. Detrás de Cloudflare es la de CF-Connecting-IP, pero solo si la petición llega de Cloudflare
 *  (ip_de_proxy) y la cabecera trae una IP de verdad; si no, la de la conexión. */
function client_ip(): string {
    static $ip = null;
    if ($ip !== null) return $ip;
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $cf = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) && ip_de_proxy($remote)) return $ip = $cf;
    return $ip = ($remote !== '' ? $remote : '0.0.0.0');
}

function hace(string $dt): string {
    $s = time() - strtotime($dt);
    if ($s < 60)    return t('ahora');
    if ($s < 3600)  return t('hace %d min', intdiv($s, 60));
    if ($s < 86400) return t('hace %d h', intdiv($s, 3600));
    return t('hace %d d', intdiv($s, 86400));
}
function queda(string $published): string {
    $ttl = (int)cfg('thread_ttl_hours', 48) * 3600;
    $s = strtotime($published) + $ttl - time();
    if ($s <= 0) return t('archivado');
    return $s < 3600 ? t('se archiva en %d min', intdiv($s, 60)) : t('se archiva en %d h', intdiv($s, 3600));   // antes «muere en» (cambiado el 07/10/2026 a peticion de Angel)
}
function vida_pct(string $published): int {
    $ttl = (int)cfg('thread_ttl_hours', 48) * 3600;
    $used = time() - strtotime($published);
    return max(0, min(100, 100 - (int)round($used * 100 / $ttl)));
}
/** Quita de una URL los codigos de seguimiento (pedido por Angel, 08/10/2026): todos los utm_*, los identificadores de clic de las
 *  redes y plataformas de anuncios (fbclid, gclid, msclkid…), los de boletines (mc_cid, _hsenc, mkt_tok…), el «si» de YouTube y
 *  Spotify, y el «r» de quien comparte en Substack. Lo demas queda tal cual, en su orden y sin recodificar (hay medios cuyo
 *  enlace depende de ?id= o ?p=). Se aplica al enviar, al editar, al leer los feeds, en los envios de los agentes y en /ir.php. */
const DDD_URL_TRACK = ['fbclid', 'gclid', 'gclsrc', 'dclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid', 'msclkid', 'yclid', 'twclid', 'ttclid', 'li_fat_id', 'igshid', 'igsh',
    'mc_cid', 'mc_eid', '_hsenc', '_hsmi', '__hssc', '__hstc', '__hsfp', 'hsctatracking', 'mkt_tok', 'vero_id', 'vero_conv', 'oly_enc_id', 'oly_anon_id', 's_cid', '_ga', '_gl',
    'ref_src', 'ref_url', 'srsltid', 'xtor', 'smid', 'smtyp', 'cmpid', 'ocid', 'triedredirect', 'at_medium', 'at_campaign', 'at_custom1', 'at_custom2', 'at_custom3', 'at_custom4', 'pk_campaign', 'pk_kwd', 'pk_source', 'pk_medium',
    'mtm_campaign', 'mtm_source', 'mtm_medium', 'mtm_kwd', 'mtm_content', 'mtm_cid', 'mtm_group', 'mtm_placement'];
/** ¿La peticion a /ir o /ir-fuente es un clic humano desde Deltha? (20/10/2026). Un scraper recorrio las fichas de medios y metio
 *  cientos de «salidas» en un dia (402 de 449, todas sin Referer y con un Chrome/104 de 2022). Se descarta: user-agent vacio o de bot
 *  (misma lista que story_cuenta), navegadores de hace años (Chrome/Firefox < 120: firma tipica de scrapers), prefetch/prerender, y
 *  toda peticion cuyo Referer no sea una pagina de Deltha — los enlaces /ir solo existen en nuestras paginas y el navegador manda
 *  el Referer completo en la misma origen con cualquier politica por defecto; quien llega sin el no ha pulsado nada. */
function salida_humana(): bool {
    if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return false;
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '' || preg_match('~bot|crawl|spider|slurp|fetch|monitor|curl|wget|python|headless|lighthouse|preview|indexer~i', $ua)) return false;
    if (preg_match('~(?:Chrome|Firefox)/(\d+)~', $ua, $m) && (int)$m[1] < 120) return false;
    if (($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? '') !== '') return false;
    $ref = strtolower((string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST));
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return $ref !== '' && preg_replace('~^www\.~', '', $ref) === preg_replace('~^www\.~', '', $host);
}
/** Apunta una salida a un medio (13/10/2026): total por dia (clicks_daily, migra-144) y por dia y dominio (clicks_source, migra-147),
 *  para «Salidas a los medios» de /estadisticas y su top de medios. La llaman /ir (envios) e /ir-fuente (fichas). Nunca rompe.
 *  Solo cuenta clics humanos desde Deltha (salida_humana, 20/10/2026); la redireccion se hace igual. */
function salida_cuenta(PDO $pdo, ?string $dominio): void {
    if (!salida_humana()) return;
    try { $pdo->exec("INSERT INTO clicks_daily (day, n) VALUES (CURDATE(), 1) ON DUPLICATE KEY UPDATE n = n + 1"); } catch (Throwable $e) {}
    $dominio = strtolower(trim((string)$dominio));
    if ($dominio === '') return;
    try { $pdo->prepare("INSERT INTO clicks_source (day, source, n) VALUES (CURDATE(), ?, 1) ON DUPLICATE KEY UPDATE n = n + 1")->execute([mb_substr($dominio, 0, 100)]); } catch (Throwable $e) {}
}
/** URL de salida a un medio con nuestro utm (13/10/2026): utm_source=deltha&utm_medium=referral, detras de la query y antes del
 *  #fragmento, para que el medio vea en su analitica de donde le llega el trafico aunque se pierda el referer (apps, lectores).
 *  Se parte de la URL limpia (url_limpia) para no acumular utm ajenos. La usan /ir (envios) y fuente_post() (medios y substacks). */
function url_con_utm(?string $url): string {
    $url = url_limpia($url);
    if (!preg_match('~^https?://~i', $url)) return $url;
    $frag = ''; if (($p = strpos($url, '#')) !== false) { $frag = substr($url, $p); $url = substr($url, 0, $p); }
    return $url . (str_contains($url, '?') ? '&' : '?') . 'utm_source=deltha&utm_medium=referral' . $frag;
}
/** Enlace envuelto en una cache de AMP (27/12/2026): «https://www-eldiario-es.cdn.ampproject.org/c/s/www.eldiario.es/x.amp.html»,
 *  «https://www.google.com/amp/s/www.eldiario.es/x.amp.html» o lo mismo en bing-amp.com. La direccion del medio va entera en la ruta:
 *  tras el tipo de contenido (/c/ pagina, /v/ visor, /i/ imagen…), «s/» = https (sin ella, http) y despues dominio y ruta originales.
 *  Devuelve la del medio, sin los parametros que añade la cache; si no es una cache de AMP, el enlace tal cual. No sale a la red.
 *  Lo que queda puede seguir siendo la version AMP del medio (x.amp.html, /amp): esa la resuelve su canonical (url_resolver). */
function url_sin_cache_amp(string $url): string {
    if (!preg_match('~^https?://([^/?#]+)(/[^?#]*)?(\?[^#]*)?(#.*)?$~i', $url, $m)) return $url;
    $host = strtolower($m[1]); $path = $m[2] ?? ''; $query = ltrim($m[3] ?? '', '?'); $frag = $m[4] ?? '';
    if (preg_match('~(^|\.)(cdn\.ampproject\.org|bing-amp\.com)$~', $host)) $re = '~^/(?:[a-z]{1,3}/)?(s/)?([^/]+\.[^/]+(?:/.*)?)$~';
    elseif (preg_match('~^(www\.)?google\.[a-z.]{2,6}$~', $host))                 $re = '~^/amp/(s/)?([^/]+\.[^/]+(?:/.*)?)$~';
    else return $url;
    if (!preg_match($re, $path, $r)) return $url;
    $dentro = strtolower(explode('/', $r[2], 2)[0]);
    if (!preg_match('~^[a-z0-9.-]+\.[a-z]{2,}$~', $dentro)) return $url;   // lo que sigue tiene que ser un dominio
    $keep = [];
    foreach (explode('&', $query) as $par) {
        if ($par === '') continue;
        $k = strtolower(rawurldecode(explode('=', $par, 2)[0]));
        if ($k === 'usqp' || str_starts_with($k, 'amp_')) continue;   // amp_js_v, amp_gsa, amp_tf, amp_kit_…: del visor de Google
        $keep[] = $par;
    }
    return ($r[1] !== '' ? 'https://' : 'http://') . $r[2] . ($keep ? '?' . implode('&', $keep) : '') . $frag;
}
function url_limpia(?string $url): string {
    $url = trim((string)$url);
    if ($url === '' || !preg_match('~^https?://~i', $url)) return $url;
    $url = url_sin_cache_amp($url);   // la cache de AMP de Google no es el medio: se guarda, se compara y se cuenta la direccion del medio
    $frag = ''; $query = null;
    if (($p = strpos($url, '#')) !== false) { $frag = substr($url, $p + 1); $url = substr($url, 0, $p); }
    if (($p = strpos($url, '?')) !== false) { $query = substr($url, $p + 1); $url = substr($url, 0, $p); }
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $path = (string)parse_url($url, PHP_URL_PATH);
    $esDe = fn(string ...$ds) => (bool)array_filter($ds, fn($d) => $host === $d || str_ends_with($host, '.' . $d));
    if ($query !== null) {
        $keep = [];
        foreach (explode('&', $query) as $par) {
            if ($par === '') continue;
            $k = strtolower(rawurldecode(explode('=', $par, 2)[0]));
            $v = explode('=', $par, 2)[1] ?? '';
            if (str_starts_with($k, 'utm_') || in_array($k, DDD_URL_TRACK, true)) continue;
            if ($k === 'si' && $esDe('youtube.com', 'youtu.be', 'spotify.com')) continue;                                             // quien comparte
            if ($k === 'r' && preg_match('~^[a-z0-9]{2,10}$~i', $v) && ($esDe('substack.com') || str_starts_with($path, '/p/'))) continue;   // Substack: quien comparte
            $keep[] = $par;
        }
        if ($keep) $url .= '?' . implode('&', $keep);
    }
    if ($frag !== '' && !preg_match('~^(utm_|xtor=|at_medium=|Echobox=)~i', $frag)) $url .= '#' . $frag;
    return $url;
}
/* ---- Duplicados (migra-168, 21/10/2026): la misma noticia llega con ?m=1 (Blogger movil), /amp, www. o sin, http o https, barra final o no,
 *  mayusculas en el dominio, o a traves de un acortador. url_key() reduce cada enlace a una clave canonica para compararlos; url_resolver()
 *  sigue las redirecciones (acortadores) y toma la URL canonica que declara la propia pagina (<link rel="canonical"> / og:url) si es del
 *  mismo dominio. Lo que se guarda en stories.url es el enlace resuelto y limpio; stories.url_key, la clave. ---- */
const DDD_SHORTENERS = ['bit.ly', 't.co', 'tinyurl.com', 'goo.gl', 'ow.ly', 'buff.ly', 'dlvr.it', 'ift.tt', 'lnkd.in', 'is.gd', 'cutt.ly', 'rb.gy', 'shorturl.at', 'trib.al', 'n.pr', 'wp.me',
    'acortar.link', 'tinyurl.es', 'rebrand.ly', 'bl.ink', 'short.io', 'tiny.cc', 'v.gd', 'qr.ae', 'fb.me', 'amzn.to', 'amzn.eu', 'youtu.be', 'redd.it', 'flip.it', 'mol.im', 'bbc.in', 'nyti.ms', 'wapo.st',
    'reut.rs', 'econ.st', 'elpais.com/s', 'eldiario.es/s', 'ara.cat/s', 'vozpopuli.com/s', 'smarturl.it', 'lnk.to', 'urlz.fr', 'cort.as', 'hoy.es/s', 'ow.ly'];
function url_key(?string $url): string {
    $url = url_limpia($url);
    if ($url === '' || !preg_match('~^https?://~i', $url)) return mb_substr($url, 0, 255);
    $p = parse_url($url); if (!$p || empty($p['host'])) return mb_substr($url, 0, 255);
    $host = strtolower($p['host']);
    $host = preg_replace('~^(www\d*|m|amp|mobile)\.~', '', $host);
    $path = (string)($p['path'] ?? '/');
    $path = preg_replace('~/+$~', '', $path);                                  // barra final (antes que /amp: «/noticia/amp/»)
    $path = preg_replace('~/(amp|index\.html?|index\.php)$~i', '', $path);     // /amp, index.html
    $path = preg_replace('~\.amp(\.html?)?$~i', '$1', $path);                 // noticia.amp.html = noticia.html (27/12/2026: antes se quedaba sin el .html y no casaba)
    $path = preg_replace('~/+$~', '', $path);
    $pares = [];
    if (!empty($p['query'])) foreach (explode('&', $p['query']) as $par) {
        if ($par === '') continue;
        $k = strtolower(rawurldecode(explode('=', $par, 2)[0])); $v = explode('=', $par, 2)[1] ?? '';
        if (in_array($k, ['m', 'amp', 'output', 'outputtype', 'amp_js_v', 'usqp', 'ref', 'source', 'src', 'share', 'via', 'feature', 'app', 'platform', 'ncid', 'cmpid', 'ss', 'ssm', 'mc_cid', 'mc_eid', '_ga', 'rss', 'feed', 'format'], true)) continue;
        if ($k === 'v' && str_contains($host, 'youtube.com')) { $pares = ["v=$v"]; break; }   // un video de YouTube: solo su id
        $pares[] = "$k=$v";
    }
    sort($pares);
    if ($host === 'youtu.be') { $host = 'youtube.com'; $pares = ['v=' . trim($path, '/')]; $path = '/watch'; }   // youtu.be/ID = youtube.com/watch?v=ID
    return mb_substr($host . $path . ($pares ? '?' . implode('&', $pares) : ''), 0, 255);
}
/* ---- ¿se puede pedir esta URL desde el servidor? (SSRF, 01/11/2026) ---------------------------------------
 * El servidor descarga lo que le mandan (un envío, una propuesta de fuente, la foto de una noticia), así que no debe poder
 * llegar a su propia red ni a servicios internos: nada de localhost, 127.0.0.1, 169.254.169.254 (metadatos), 10.x, 172.16-31.x,
 * 192.168.x, rangos reservados ni puertos que no sean 80/443. La IP se resuelve una vez y se clava en la conexión
 * (CURLOPT_RESOLVE / --resolve) para que el DNS no devuelva otra cosa entre la comprobación y la petición, y las redirecciones
 * se siguen a mano (http_seguir(), lib/imagen.php) comprobando cada salto. */
/** IPs públicas de la URL (v4 y v6), o [] si no vale: esquema, puerto, credenciales, dominio real y ningún rango privado. */
function url_ips_publicas(string $url): array {
    if (!preg_match('#^https?://[^\s\'"<>]+$#i', $url)) return [];
    $p = parse_url($url);
    if (!$p || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return [];
    if (isset($p['port']) && !in_array((int)$p['port'], [80, 443], true)) return [];
    $host = strtolower(trim((string)$p['host'], '[]'));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) return [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {   // IP escrita tal cual: no pasa por DNS
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? [$host] : [];
    }
    if (!preg_match('/\.[a-z]{2,}$/', $host)) return [];   // nombre sin dominio (una intranet, un host suelto)
    $ips = @gethostbynamel($host) ?: [];
    if (function_exists('dns_get_record')) foreach ((array)@dns_get_record($host, DNS_AAAA) as $r) if (!empty($r['ipv6'])) $ips[] = (string)$r['ipv6'];
    $ips = array_values(array_unique($ips));
    if (!$ips) return [];
    foreach ($ips as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return [];   // basta una privada: fuera
    return $ips;
}
/** ¿Es una web pública a la que el servidor pueda pedir cosas? */
function url_publica_ok(string $url): bool { return url_ips_publicas($url) !== []; }
/** Para CURLOPT_RESOLVE / --resolve: clava la IP ya comprobada en el host de la URL (host:puerto:ip). [] si no hay ninguna. */
function http_resolve_seguro(string $url): array {
    $p = parse_url($url);
    $host = strtolower(trim((string)($p['host'] ?? ''), '[]'));
    if ($host === '') return [];
    $port = (int)($p['port'] ?? (($p['scheme'] ?? '') === 'https' ? 443 : 80));
    foreach (url_ips_publicas($url) as $ip) return ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)];   // la IPv6, entre corchetes (curl >= 7.57)
    return [];
}

/** Sigue redirecciones (acortadores) y, si la pagina declara canonical/og:url del mismo dominio registrable, devuelve ese enlace limpio.
 *  Si no, el enlace final de las redirecciones; si tampoco, el original. No sustituye por paginas de login/consentimiento.
 *  No sale a la red hacia direcciones internas: un enlace de usuario no debe poder llegar a la red del servidor (01/11/2026, SSRF). */
function url_resolver(string $url, ?string $html = null): string {
    $url = url_limpia($url);
    if ($url === '' || !preg_match('~^https?://~i', $url) || cfg('url_resolve', '1') !== '1') return $url;
    // Un video de YouTube ya tiene enlace canonico y no hace falta salir a la red a averiguarlo: sin ?t=, sin listas y, sobre todo,
    // sin que una redireccion a consent.youtube.com o a la pagina de «no eres un bot» sustituya al video (29/10/2026).
    if (($yt = youtube_video_id($url)) !== '') return 'https://www.youtube.com/watch?v=' . $yt;
    if (!url_publica_ok($url)) return $url;   // red interna, puerto raro o host que no resuelve: no se pide nada
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $final = $url; $saltos = 0; $u = $url;
    if (function_exists('curl_init')) {
        for ($i = 0; $i < 7; $i++) {   // las redirecciones se siguen a mano: cada destino se comprueba antes de pedirlo
            if (!url_publica_ok($u)) break;
            $ch = curl_init($u);
            curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Deltha/1.0; +https://deltha.eu)', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => http_resolve_seguro($u)]);   // la IP comprobada, clavada: el DNS no puede cambiar de idea a mitad
            @curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $loc  = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            curl_close($ch);
            if ($code < 300 || $code >= 400 || $loc === '') break;
            $u = http_absoluta($loc, $u); $saltos++;
        }
        // HEAD: algunos sitios responden 405/403 y aun así han redirigido; lo que no sustituye nunca es una página de login o de consentimiento
        if ($saltos > 0 && url_publica_ok($u) && !preg_match('~/(login|signin|sign-in|acceso|consent|cookies?|captcha|challenge)~i', (string)parse_url($u, PHP_URL_PATH))) $final = url_limpia($u);
    }
    // canonical de la propia pagina (misma raiz de dominio): quita ?m=1, /amp, versiones movil…
    if ($html !== null && $html !== '' && (preg_match('~<link[^>]+rel=["\']canonical["\'][^>]+href=["\']([^"\']+)["\']~i', $html, $m) || preg_match('~<link[^>]+href=["\']([^"\']+)["\'][^>]+rel=["\']canonical["\']~i', $html, $m)
        || preg_match('~<meta[^>]+property=["\']og:url["\'][^>]+content=["\']([^"\']+)["\']~i', $html, $m))) {
        $can = html_entity_decode(trim($m[1]), ENT_QUOTES);
        if (preg_match('~^https?://~i', $can) && url_publica_ok($can)) {
            $raiz = fn(string $h) => implode('.', array_slice(explode('.', preg_replace('~^(www\d*|m|amp|mobile)\.~', '', strtolower($h))), -2));
            $hc = (string)parse_url($can, PHP_URL_HOST); $hf = (string)parse_url($final, PHP_URL_HOST);
            if ($hc !== '' && $raiz($hc) === $raiz($hf) && !preg_match('~/(login|signin|consent)~i', (string)parse_url($can, PHP_URL_PATH)) && strlen($can) < 600) $final = url_limpia($can);
        }
    }
    return $final;
}
/** Cron: rellena stories.url_key en los envios anteriores a migra-168, unos cientos por pasada. */
function url_key_tick(PDO $pdo): array {
    try {
        $st = $pdo->query("SELECT story_id, url FROM stories WHERE url_key IS NULL AND url IS NOT NULL AND url <> '' ORDER BY story_id DESC LIMIT 400");
        $rows = $st->fetchAll(); if (!$rows) return [];
        $up = $pdo->prepare("UPDATE stories SET url_key = ? WHERE story_id = ?");
        foreach ($rows as $r) $up->execute([url_key((string)$r['url']), (int)$r['story_id']]);
        return ['url_key: ' . count($rows) . ' envios con clave'];
    } catch (Throwable $e) { return []; }
}
function source_of(?string $url): ?string {
    if (!$url) return null;
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return null;
    return strtolower(preg_replace('/^www\./', '', $host));
}

/** El velo Ghost de una aportacion ha caducado? (fecha de la aportacion + ghost_minutes). En los foros no hay velo (ghost_off): el hilo
 *  y sus comentarios salen con el nombre desde el primer minuto, como en el chat (decision de Angel, 20/10/2026: el velo solo tiene sentido
 *  donde hay votos en juego). La pagina lo activa con $GLOBALS['DDD_SIN_GHOST'] = true antes de pintar. El velo de «Silenciar» (ghost.php)
 *  es otro y sigue aplicandose. */
function ghost_over(string $dt): bool {
    if (!empty($GLOBALS['DDD_SIN_GHOST'])) return true;
    return time() - strtotime($dt) >= (int)cfg('ghost_minutes', 30) * 60;
}
/** El velo Ghost de un COMENTARIO: desde el 20/10/2026 no hay (decision de Angel: los comentarios no influyen en los votos a la noticia,
 *  y el velo estorba la conversacion —todos «Ghost» durante la media hora mas viva del hilo—). Ghost queda solo para los envios.
 *  Se conserva la firma con la fecha para poder volver atras con una linea (return ghost_over($dt)). */
function ghost_over_comment(string $dt): bool { return true; }

/* ---- comunidades ----------------------------------------------------
 * Segunda clasificacion de los envios, ortogonal a los temas: cada envio tiene un
 * tema y, opcionalmente, una comunidad. Las crean los usuarios con aura > comm_min_aura,
 * hasta comm_max_per_user cada uno (comm_max_per_user_more con aura > comm_more_min_aura, migra-183). El creador (y los mods) editan nombre, descripcion y color. */
function community_slug(string $name): string {
    $s = mb_strtolower(trim($name));
    $s = strtr($s, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n','à'=>'a','è'=>'e','ì'=>'i','ò'=>'o','ù'=>'u','ç'=>'c']);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim(substr($s, 0, 40), '-');
}
function community_by_slug(PDO $pdo, string $slug): ?array {
    $st = $pdo->prepare("SELECT c.*, u.login AS owner FROM communities c JOIN users u ON u.user_id = c.owner_id WHERE c.slug = ?");
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}
/** Cuantas comunidades mas puede crear este usuario (0 = ninguna) */
/** Tope de comunidades que puede crear este usuario: comm_max_per_user (3) o, con aura > comm_more_min_aura (20; 0 = desactivado)
 *  y para los moderadores, comm_max_per_user_more (6). migra-183. */
function community_max(?array $u): int {
    if (!$u) return 0;
    $more = (float)cfg('comm_more_min_aura', 20);
    if (is_mod() || ($more > 0 && (float)$u['aura'] > $more)) return max(0, (int)cfg('comm_max_per_user_more', 6));
    return max(0, (int)cfg('comm_max_per_user', 3));
}
function community_quota(PDO $pdo, ?array $u): int {
    if (!$u) return 0;
    $max = community_max($u);
    if (!is_mod() && (float)$u['aura'] <= (float)cfg('comm_min_aura', 6)) return 0;   // mods y admin: sin requisito de aura
    $st = $pdo->prepare("SELECT COUNT(*) FROM communities WHERE owner_id = ?"); $st->execute([$u['user_id']]);
    return is_admin() ? 99 : max(0, $max - (int)$st->fetchColumn());
}
/** Formulario de «Crear una comunidad» (/comunidades y, desde el 28/11/2026, la pestaña «Mis comunidades» del perfil).
 *  Va dentro de un `<details>` (el mismo dibujo que los `details.editbox` del perfil: sin JS, con su triangulito) y sale
 *  **plegado**; solo se abre si hay un `$err` que enseñar. Envía a `$accion`, que es la que procesa el alta (hoy siempre /comunidades): así el mismo
 *  formulario vale en cualquier página sin duplicar la validación. `$err` = mensaje que se enseña encima (y abre el cajón). */
function comunidad_crear_form(?array $u, int $quota, string $err = '', string $accion = '/comunidades'): string {
    $abierto = $err !== '';   // plegado de origen; solo se abre si hay un error que enseñar
    if (!$u || $quota <= 0) return $err !== '' ? "<p class=\"error\">" . h($err) . "</p>" : '';
    return ($err !== '' ? "<p class=\"error\">" . h($err) . "</p>" : '')
        . "<details class=\"editbox crear-comm\"" . ($abierto ? ' open' : '') . " id=\"crear\">"
        . "<summary>" . t('Crear una comunidad') . " <small>" . (is_admin() ? t('Puedes crear las que quieras.') : t('Puedes crear %d más.', $quota)) . "</small></summary>"
        . "<form class=\"plain\" method=\"post\" action=\"" . h($accion) . "\" enctype=\"multipart/form-data\"><input type=\"hidden\" name=\"act\" value=\"comunidad_crear\">" . t('<label>Nombre</label>') . "<input type=\"text\" name=\"name\" maxlength=\"48\" required placeholder=\"" . t('p. ej. Cine clásico') . "\" value=\"" . h(post('name')) . "\">"
        . "" . t('<label>De qué va (hasta 200 caracteres)</label>') . "<input type=\"text\" name=\"descr\" maxlength=\"200\" value=\"" . h(post('descr')) . "\">"
        . "" . t('<label>Color</label>') . "<input type=\"color\" name=\"color\" value=\"" . h(post('color') ?: '#534AB7') . "\">"
        . skin_select(post('skin'))
        . "<label>" . t('Logo') . " <small>" . t('cuadrado; sustituye al punto de color') . "</small></label><input type=\"file\" name=\"logo\" accept=\"image/*\">"
        . "<label>" . t('Imagen de fondo') . " <small>" . t('apaisada, se recorta a 4:1; va detrás de la cabecera') . "</small></label><input type=\"file\" name=\"cover\" accept=\"image/*\">"
        . "" . t('<button>Crear</button>') . "</form></details>";
}
/** Da de alta la comunidad del POST de `comunidad_crear_form()`. Devuelve `''` si se creó —y deja el slug en `$slug`— o el
 *  mensaje de error. **No redirige**: decide la página, para poder crear sin salir del perfil (28/11/2026). */
function comunidad_crear(PDO $pdo, ?array $u, int $quota, ?string &$slug = null): string {
    require_once __DIR__ . '/imagen.php';
    $slug = null;
    if (!$u) return t('Entra para crear una comunidad.');
    $name = trim(preg_replace('/\s+/', ' ', post('name')));
    $descr = mb_substr(trim(post('descr')), 0, 200);
    $color = post('color') ?: '#534AB7';
    $skin = isset(DDD_SKINS[post('skin')]) ? post('skin') : '';
    $s = community_slug($name);
    if ($quota <= 0) return t('No puedes crear más comunidades.');
    if (mb_strlen($name) < 3 || mb_strlen($name) > 48) return t('El nombre debe tener entre 3 y 48 caracteres.');
    if (strlen($s) < 2) return t('El nombre necesita letras o números.');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) return t('Color no válido.');
    // logo (cuadrado) y fondo (apaisado, 4:1) opcionales, como en «Editar la comunidad» (migra-126): /media/comunidades
    $img = ['logo' => null, 'cover' => null];
    foreach ([['logo', 256, 256], ['cover', 1600, 400]] as [$campo, $w, $h]) {
        if (empty($_FILES[$campo]['name'])) continue;
        $new = comunidad_imagen_desde_subida($_FILES[$campo], $w, $h);
        if (!$new) { foreach ($img as $f) if ($f) @unlink(DDD_MEDIA_DIR . '/comunidades/' . $f); return t('No se ha podido leer la imagen (JPG, PNG, WebP o AVIF, hasta %d MB).', (int)round((int)cfg('img_max_bytes', 6000000) / 1000000)); }
        $img[$campo] = $new;
    }
    try {
        $pdo->prepare("INSERT INTO communities (slug, name, descr, color, skin, logo, cover, owner_id) VALUES (?,?,?,?,?,?,?,?)")->execute([$s, $name, $descr ?: null, $color, $skin, $img['logo'], $img['cover'], $u['user_id']]);
        try { comunidad_seguir_set($pdo, (int)$u['user_id'], (int)$pdo->lastInsertId(), true); } catch (Throwable $e) {}   // quien la crea, la sigue (migra-142)
        $slug = $s;
        return '';
    } catch (PDOException $e) {
        foreach ($img as $f) if ($f) @unlink(DDD_MEDIA_DIR . '/comunidades/' . $f);   // no se creó: fuera las imágenes ya guardadas
        return t('Ya existe una comunidad con ese nombre.');
    }
}

function community_link(array $s): string {
    return "<a href=\"/comunidad/" . rawurlencode((string)$s['comm_slug']) . "\">" . h($s['comm_name']) . "</a>";
}
/** Todas las comunidades del envio (story_communities), la principal primero: " · Cine clásico, Cortos". '' si no hay.
 *  Usa comm_list (GROUP_CONCAT de story_query_base) si viene; si no, la principal. */
function community_links(array $s): string {
    $out = [];
    if (!empty($s['comm_list'])) {
        foreach (explode("\n", (string)$s['comm_list']) as $row) {
            [$slug, $name] = array_pad(explode('|', $row, 2), 2, '');
            if ($slug !== '') $out[] = community_link(['comm_slug' => $slug, 'comm_name' => $name]);
        }
    } elseif (!empty($s['comm_slug'])) $out[] = community_link($s);
    return $out ? ' · ' . implode(', ', $out) : '';
}
const DDD_COMM_PUBLIC = "('nuevas','destacadas','archived')";   // fases en las que un envio se puede adoptar y se ve en la comunidad
/** Comunidades en las que esta un envio (principal primero), con quien la añadio. */
function story_communities(PDO $pdo, int $story_id): array {
    $st = $pdo->prepare("SELECT c.community_id, c.name, c.slug, c.color, c.owner_id, c.status, sc.added_by, sc.created, (c.community_id = s.community_id) AS main
                           FROM story_communities sc JOIN communities c ON c.community_id = sc.community_id JOIN stories s ON s.story_id = sc.story_id
                          WHERE sc.story_id = ? ORDER BY main DESC, c.name");
    $st->execute([$story_id]);
    return $st->fetchAll();
}
/** Comunidades que administra el usuario: las suyas; los mods y el admin, todas las visibles. */
/** Seguir comunidades (migra-142, 12/10/2026): user_communities. Las que sigue el usuario, por nombre; quien crea una la sigue. */function comunidades_seguidas(PDO $pdo, ?array $u): array {
    if (!$u) return [];
    static $c = [];
    $k = (int)$u['user_id'];
    if (!isset($c[$k])) { try { $st = $pdo->prepare("SELECT c.* FROM user_communities uc JOIN communities c ON c.community_id = uc.community_id WHERE uc.user_id = ? AND c.status = 'ok' ORDER BY c.name"); $st->execute([$k]); $c[$k] = $st->fetchAll(); } catch (Throwable $e) { $c[$k] = []; } }
    return $c[$k];
}
function comunidad_seguida(PDO $pdo, ?array $u, int $cid): bool { foreach (comunidades_seguidas($pdo, $u) as $c) if ((int)$c['community_id'] === $cid) return true; return false; }
function comunidad_seguir_set(PDO $pdo, int $uid, int $cid, bool $on): void {
    if ($on) $pdo->prepare("INSERT IGNORE INTO user_communities (user_id, community_id) VALUES (?,?)")->execute([$uid, $cid]);
    else $pdo->prepare("DELETE FROM user_communities WHERE user_id = ? AND community_id = ?")->execute([$uid, $cid]);
}
/** Boton «Seguir» / «Siguiendo» de una comunidad (misma forma que el de las fuentes: form.seguir, app/scroll.js lo envia sin saltar). */
function comunidad_seguir_form(array $c, bool $nombre = false): string {
    $u = user(); if (!$u || ($c['status'] ?? 'ok') !== 'ok') return '';
    global $pdo; $on = comunidad_seguida($pdo, $u, (int)$c['community_id']);
    $title = h($on ? t('dejar de seguir %s', $c['name']) : t('Seguir %s', $c['name']));
    return "<form class=\"seguir" . ($on ? ' on' : '') . "\" method=\"post\" action=\"/seguir-comunidad\"><input type=\"hidden\" name=\"c\" value=\"" . (int)$c['community_id'] . "\"><input type=\"hidden\" name=\"act\" value=\"" . ($on ? 'quitar' : 'guardar') . "\">"
         . "<button title=\"$title\">" . h($on ? t('Siguiendo') : ($nombre ? t('Seguir %s', $c['name']) : t('Seguir'))) . "</button></form>";
}
/** ¿Puede añadir envios a cualquier comunidad visible? Los mods y, sin moderar, quien tiene aura mayor que
 *  config.comm_add_min_aura (migra-178, 05/11/2026: 20; 0 = solo dueños y mods). El permiso no depende de mod_aura. */
function community_can_add_any(?array $u): bool {
    if (!$u) return false;
    if (user_is_mod($u)) return true;
    $min = (float)cfg('comm_add_min_aura', 20);
    return $min > 0 && (float)($u['aura'] ?? 0) > $min;
}
/** Comunidades a las que el usuario puede añadir envios: las suyas; los mods, el admin y quien supera comm_add_min_aura, todas las visibles. */
function my_communities(PDO $pdo, ?array $u): array {
    if (!$u) return [];
    if (community_can_add_any($u)) return $pdo->query("SELECT community_id, name, slug FROM communities WHERE status = 'ok' ORDER BY name")->fetchAll();
    $st = $pdo->prepare("SELECT community_id, name, slug FROM communities WHERE owner_id = ? AND status = 'ok' ORDER BY name");
    $st->execute([$u['user_id']]);
    return $st->fetchAll();
}
/** ¿Puede este usuario añadir o quitar envios en esa comunidad? Su dueño, los mods y el admin. */
function community_can_manage(PDO $pdo, ?array $u, int $community_id): bool {
    if (!$u) return false;
    if (is_mod()) return true;
    $st = $pdo->prepare("SELECT 1 FROM communities WHERE community_id = ? AND owner_id = ?"); $st->execute([$community_id, $u['user_id']]);
    return (bool)$st->fetchColumn();
}
/** ¿Puede añadir envios a esa comunidad? Quien la gestiona y, por aura, cualquiera (community_can_add_any). */
function community_can_add(PDO $pdo, ?array $u, int $community_id): bool {
    return community_can_add_any($u) || community_can_manage($pdo, $u, $community_id);
}
/** ¿Puede quitar ese envio de esa comunidad? Quien la gestiona; ademas, quien lo añadio por aura puede deshacer lo suyo
 *  (nunca la comunidad principal, que es la del autor: esa la cambian los mods). */
function community_can_remove(PDO $pdo, ?array $u, int $story_id, int $community_id): bool {
    if (!$u) return false;
    if (community_can_manage($pdo, $u, $community_id)) return true;
    $st = $pdo->prepare("SELECT 1 FROM story_communities sc JOIN stories s ON s.story_id = sc.story_id
                          WHERE sc.story_id = ? AND sc.community_id = ? AND sc.added_by = ? AND (s.community_id IS NULL OR s.community_id <> sc.community_id)");
    $st->execute([$story_id, $community_id, $u['user_id']]);
    return (bool)$st->fetchColumn();
}
/** Añade un envio a una comunidad (adopcion). Devuelve null si va bien o el mensaje de error. */
function community_add_story(PDO $pdo, int $story_id, int $community_id, ?int $by): ?string {
    $st = $pdo->prepare("SELECT status FROM stories WHERE story_id = ?"); $st->execute([$story_id]);
    $status = $st->fetchColumn();
    if (!$status || !in_array($status, ['nuevas', 'destacadas', 'archived'], true)) return t('Ese envío no se puede añadir a una comunidad.');
    $st = $pdo->prepare("SELECT 1 FROM communities WHERE community_id = ? AND status = 'ok'"); $st->execute([$community_id]);
    if (!$st->fetchColumn()) return t('Esa comunidad no existe.');
    $st = $pdo->prepare("SELECT COUNT(*) FROM story_communities WHERE story_id = ?"); $st->execute([$story_id]);
    $max = max(1, (int)cfg('comm_max_per_story', 3));
    if ((int)$st->fetchColumn() >= $max) return t('Un envío puede estar como mucho en %d comunidades.', $max);
    $pdo->prepare("INSERT IGNORE INTO story_communities (story_id, community_id, added_by) VALUES (?,?,?)")->execute([$story_id, $community_id, $by]);
    return null;
}
/** Quita un envio de una comunidad. Si era la principal, pasa a serlo la mas antigua de las que queden (o ninguna). */
function community_remove_story(PDO $pdo, int $story_id, int $community_id): void {
    $pdo->prepare("DELETE FROM story_communities WHERE story_id = ? AND community_id = ?")->execute([$story_id, $community_id]);
    $st = $pdo->prepare("SELECT community_id FROM stories WHERE story_id = ?"); $st->execute([$story_id]);
    if ((int)$st->fetchColumn() === $community_id) {
        $st = $pdo->prepare("SELECT community_id FROM story_communities WHERE story_id = ? ORDER BY created LIMIT 1"); $st->execute([$story_id]);
        $pdo->prepare("UPDATE stories SET community_id = ? WHERE story_id = ?")->execute([$st->fetchColumn() ?: null, $story_id]);
    }
}
/** Cambia la comunidad principal (la que elige el autor o los mods): sustituye la antigua principal por la nueva
 *  en story_communities y deja las adoptadas como estan. 0 = sin principal (la antigua se quita). */
function story_set_main_community(PDO $pdo, int $story_id, int $community_id, ?int $by): void {
    $st = $pdo->prepare("SELECT community_id FROM stories WHERE story_id = ?"); $st->execute([$story_id]);
    $old = (int)$st->fetchColumn();
    if ($old === $community_id) return;
    if ($community_id) {
        $st = $pdo->prepare("SELECT 1 FROM communities WHERE community_id = ?"); $st->execute([$community_id]);
        if (!$st->fetchColumn()) return;
    }
    if ($old) $pdo->prepare("DELETE FROM story_communities WHERE story_id = ? AND community_id = ?")->execute([$story_id, $old]);
    if ($community_id) $pdo->prepare("INSERT IGNORE INTO story_communities (story_id, community_id, added_by) VALUES (?,?,?)")->execute([$story_id, $community_id, $by]);
    $pdo->prepare("UPDATE stories SET community_id = ? WHERE story_id = ?")->execute([$community_id ?: null, $story_id]);
}

/** Fusiona dos comunidades (admin, 28/10/2026): todo lo de $from pasa a $to y $from desaparece. Envíos (story_communities y la
 *  principal en stories), seguidores (user_communities) y quien aterrizaba en ella (users.landing); los que ya estaban en las dos
 *  quedan una vez. Logo y portada de $from se borran del disco. Devuelve null si va bien (y rellena $info) o el mensaje de error. */
function community_merge(PDO $pdo, int $from, int $to, ?array &$info = null): ?string {
    if ($from === $to) return 'Elige dos comunidades distintas.';
    $st = $pdo->prepare("SELECT community_id, name, slug, logo, cover FROM communities WHERE community_id = ?");
    $st->execute([$from]); $a = $st->fetch();
    $st->execute([$to]);   $b = $st->fetch();
    if (!$a || !$b) return 'Esa comunidad no existe.';
    $cnt = function (string $sql) use ($pdo, $from): int { $q = $pdo->prepare($sql); $q->execute([$from]); return (int)$q->fetchColumn(); };
    $info = ['from' => $a['name'], 'to' => $b['name'], 'slug_from' => $a['slug'], 'slug_to' => $b['slug'],
             'envios' => $cnt("SELECT COUNT(*) FROM story_communities WHERE community_id = ?"),
             'seguidores' => $cnt("SELECT COUNT(*) FROM user_communities WHERE community_id = ?"),
             'landing' => $cnt("SELECT COUNT(*) FROM users WHERE landing = CONCAT('c:', ?)")];
    $pdo->beginTransaction();
    try {
        // envios: se copian a la de destino (si ya estaban en ella, INSERT IGNORE los deja como estaban) y se quitan de la de origen
        $pdo->prepare("INSERT IGNORE INTO story_communities (story_id, community_id, added_by, created) SELECT story_id, ?, added_by, created FROM story_communities WHERE community_id = ?")->execute([$to, $from]);
        $pdo->prepare("DELETE FROM story_communities WHERE community_id = ?")->execute([$from]);
        $pdo->prepare("UPDATE stories SET community_id = ? WHERE community_id = ?")->execute([$to, $from]);
        // seguidores y pagina de entrada
        $pdo->prepare("INSERT IGNORE INTO user_communities (user_id, community_id) SELECT user_id, ? FROM user_communities WHERE community_id = ?")->execute([$to, $from]);
        $pdo->prepare("DELETE FROM user_communities WHERE community_id = ?")->execute([$from]);
        $pdo->prepare("UPDATE users SET landing = ? WHERE landing = ?")->execute(["c:$to", "c:$from"]);
        $pdo->prepare("DELETE FROM communities WHERE community_id = ?")->execute([$from]);
        $pdo->commit();
    } catch (PDOException $e) { $pdo->rollBack(); return 'No se pudo fusionar: ' . $e->getMessage(); }
    foreach (['logo', 'cover'] as $f) if (!empty($a[$f])) @unlink(DDD_MEDIA_DIR . '/comunidades/' . $a[$f]);
    return null;
}

/* ---- temas: renombrar y borrar (moderadores y admin) ---------------- */
/** Renombra un tema (minusculas, 2-32 letras/numeros/espacio/guion). Devuelve null o el error. */
function topic_rename(PDO $pdo, int $topic_id, string $name): ?string {
    $name = mb_strtolower(trim(preg_replace('/\s+/', ' ', $name)));
    if (!preg_match('/^[\p{L}\p{N} \-]{2,32}$/u', $name)) return 'Nombre de tema no válido (2–32 letras, números, espacio o guion).';
    try { $pdo->prepare("UPDATE topics SET name = ? WHERE topic_id = ?")->execute([$name, $topic_id]); }
    catch (PDOException $e) { return 'Ya hay otro tema con ese nombre.'; }
    return null;
}
/** Borra un tema moviendo antes sus envios (y los medios que lo proponian, y quien aterrizaba en el) al tema $to. */
function topic_delete(PDO $pdo, int $topic_id, int $to): ?string {
    if ($topic_id === $to) return 'Elige otro tema al que mover los envíos.';
    $n = $pdo->query("SELECT COUNT(*) FROM topics")->fetchColumn();
    if ((int)$n < 2) return 'Tiene que quedar al menos un tema.';
    $st = $pdo->prepare("SELECT name FROM topics WHERE topic_id = ?");
    $st->execute([$topic_id]); $name = $st->fetchColumn();
    $st->execute([$to]);       $toName = $st->fetchColumn();
    if (!$name || !$toName) return 'Ese tema no existe.';
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE stories SET topic_id = ? WHERE topic_id = ?")->execute([$to, $topic_id]);
        try { $pdo->prepare("UPDATE sources SET topic_id = ? WHERE topic_id = ?")->execute([$to, $topic_id]); } catch (PDOException $e) {}   // sin fuentes en esta instalacion
        $pdo->prepare("UPDATE users SET landing = ? WHERE landing = ?")->execute(["t:$to", "t:$topic_id"]);
        $pdo->prepare("DELETE FROM topics WHERE topic_id = ?")->execute([$topic_id]);
        $pdo->commit();
    } catch (PDOException $e) { $pdo->rollBack(); return 'No se pudo borrar el tema: ' . $e->getMessage(); }
    return null;
}
/** A donde aterriza el usuario al entrar: '' = portada | t:ID | c:ID | u:medio / u:sub / u:yt / u:agg (lo ultimo de Mis medios / Mis substacks / Mis canales / Mis agregadores, /ultimo) */
function landing_url(PDO $pdo, ?array $u): string {
    $l = (string)($u['landing'] ?? '');
    if ($l === 'u:medio' || $l === 'u:sub') return (string)cfg('sources_enabled', '1') === '1' ? '/mis-fuentes?k=' . ($l === 'u:sub' ? 'newsletter' : 'medio') : '/';
    if (preg_match('/^t:(\d+)$/', $l, $m)) {
        $st = $pdo->prepare("SELECT 1 FROM topics WHERE topic_id = ?"); $st->execute([(int)$m[1]]);
        if ($st->fetchColumn()) return '/tema/' . (int)$m[1];
    } elseif (preg_match('/^c:(\d+)$/', $l, $m)) {
        $st = $pdo->prepare("SELECT slug FROM communities WHERE community_id = ? AND status = 'ok'"); $st->execute([(int)$m[1]]);
        if ($slug = $st->fetchColumn()) return '/comunidad/' . rawurlencode($slug);
    }
    if ($l === 'u:agg' && (string)cfg('sources_enabled', '1') === '1' && (string)cfg('sources_agregadores', '0') === '1') return '/mis-fuentes?k=agregador';
    if ($l === 'u:yt' && (string)cfg('sources_enabled', '1') === '1' && (string)cfg('sources_youtube', '1') === '1') return '/mis-fuentes?k=youtube';
    return '/';
}

/* ---- reportes y borrado de comentarios ------------------------------ */
const DDD_DELETED_TXT = 'Comentario eliminado por incumplir las normas de uso';
function report_reasons(): array {
    return ['insulto' => t('Insulta o veja a alguien'), 'odio' => t('Incita al odio o la discriminación'), 'acoso' => t('Amenaza o acosa'),
            'datos' => t('Publica datos personales de otra persona (doxxing)'), 'ilegal' => t('Contenido ilegal'), 'spam' => t('Spam o publicidad encubierta'), 'otro' => t('Otra cosa')];
}
/** Borrado de moderacion: el comentario sigue en el hilo (y en el contador) pero con el texto sustituido;
 *  el original queda en content_orig por si hace falta ante un requerimiento. Cierra sus reportes. */
function comment_delete(PDO $pdo, int $id): bool {
    try { $qi = $pdo->prepare("SELECT image FROM comments WHERE comment_id = ?"); $qi->execute([$id]); if (($img = $qi->fetchColumn()) && function_exists('imagen_comentario_borrar')) { imagen_comentario_borrar((string)$img); $pdo->prepare("UPDATE comments SET image = NULL WHERE comment_id = ?")->execute([$id]); } } catch (Throwable $e) {}   // la imagen adjunta se borra con el comentario (migra-166)
    $st = $pdo->prepare("UPDATE comments SET content_orig = IF(deleted = 1, content_orig, content), deleted = 1, content = ? WHERE comment_id = ? AND status = 'ok'");
    $st->execute([DDD_DELETED_TXT, $id]);
    try { $pdo->prepare("UPDATE comment_reports SET status = 'deleted', decided_by = ?, decided = NOW() WHERE comment_id = ? AND status = 'open'")->execute([user()['user_id'] ?? null, $id]); } catch (Throwable $e) {}
    return $st->rowCount() > 0;
}
/** Borrado total de un comentario (solo admin, 20/10/2026: pruebas y limpieza): desaparece la fila, sus votos, sus reportes, su imagen,
 *  sus avisos y su entrada en la cola de moderacion, y baja el contador del hilo. Solo si no tiene respuestas (si las tiene, el borrado
 *  de moderacion normal, que deja el aviso). Devuelve false si tenia respuestas o no existia. */
function comment_purge(PDO $pdo, int $id): bool {
    $q = $pdo->prepare("SELECT story_id, image FROM comments WHERE comment_id = ?"); $q->execute([$id]);
    if (!($c = $q->fetch())) return false;
    $r = $pdo->prepare("SELECT COUNT(*) FROM comments WHERE parent_id = ?"); $r->execute([$id]);
    if ((int)$r->fetchColumn() > 0) return false;
    $pdo->beginTransaction();
    try {
        foreach (["DELETE FROM comment_reports WHERE comment_id = ?", "DELETE FROM comment_votes WHERE comment_id = ?",
                  "DELETE FROM notifications WHERE kind IN ('mention_comment','reply_comment','thread_comment','reply_story') AND ref_id = ?",
                  "DELETE FROM mod_queue WHERE item_type = 'comment' AND ref_id = ?", "DELETE FROM comments WHERE comment_id = ?"] as $sql) {
            try { $pdo->prepare($sql)->execute([$id]); } catch (Throwable $e) { if (str_contains($sql, 'FROM comments ')) throw $e; }   // tablas opcionales: si no estan, se sigue
        }
        $pdo->prepare("UPDATE stories SET comments = GREATEST(comments - 1, 0) WHERE story_id = ?")->execute([(int)$c['story_id']]);
        $pdo->commit();
        story_touch($pdo, (int)$c['story_id']);
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    if (!empty($c['image']) && function_exists('imagen_comentario_borrar')) imagen_comentario_borrar((string)$c['image']);
    return true;
}
/** El usuario actual puede editar este comentario suyo? Aura > comment_edit_min_aura y menos de comment_edit_minutes desde que lo publico. */
function can_edit_own_comment(array $c): bool {
    $u = user();
    if (!$u || empty($c['user_id']) || (int)$c['user_id'] !== (int)$u['user_id'] || !empty($c['deleted'])) return false;
    if ((float)$u['aura'] <= (float)cfg('comment_edit_min_aura', 6)) return false;
    return time() - strtotime($c['created']) < (int)cfg('comment_edit_minutes', 10) * 60;
}
/** El usuario actual puede editar (o retirar) este envio suyo? Aura > story_edit_min_aura, menos de
 *  story_edit_minutes desde el envio y el envio aun sin llegar a portada (en el radar). */
function can_edit_own_story(array $s): bool {
    $u = user();
    if (!$u || empty($s['user_id']) || (int)$s['user_id'] !== (int)$u['user_id']) return false;
    if (!in_array($s['status'], ['pending_mod', 'nuevas'], true)) return false;   // en portada (o archivado) ya no
    if ((float)$u['aura'] <= (float)cfg('story_edit_min_aura', 6)) return false;
    return time() - strtotime($s['sent_date']) < (int)cfg('story_edit_minutes', 15) * 60;
}
/** Reportes de comentarios pendientes (para el enlace de moderacion) */
function open_reports(): int {
    static $n = null; global $pdo;
    if ($n !== null) return $n;
    try { $n = (int)$pdo->query("SELECT COUNT(DISTINCT comment_id) FROM comment_reports WHERE status = 'open'")->fetchColumn(); } catch (Throwable $e) { $n = 0; }
    try { $n += (int)$pdo->query("SELECT COUNT(DISTINCT msg_id) FROM chat_reports WHERE status = 'open'")->fetchColumn(); } catch (Throwable $e) {}
    try { $n += (int)$pdo->query("SELECT COUNT(*) FROM source_proposals WHERE status = 'pending'")->fetchColumn(); } catch (Throwable $e) {}   // fuentes propuestas (migra-057)
    try { $n += (int)$pdo->query("SELECT COUNT(*) FROM mod_queue WHERE status IN ('flag','hidden','needs_human')")->fetchColumn(); } catch (Throwable $e) {}   // señalado por la IA local (migra-062)
    return $n;
}

/* ---- paginas editables (tabla pages, admin) ------------------------- */
/** Pagina editable en el idioma pedido ($lang; por defecto el de la interfaz). Las traducciones son filas propias con slug
 *  «que-es.en», «normas.fr»…; si no hay traduccion se sirve la española. 'lang' dice en que idioma ha salido. */
function page_get(PDO $pdo, string $slug, ?string $lang = null): array {
    $lang ??= lang();
    $st = $pdo->prepare("SELECT slug, title, body, updated FROM pages WHERE slug = ?");
    if ($lang !== 'es' && isset(DDD_LANGS[$lang])) {
        $st->execute(["$slug.$lang"]);
        if ($pg = $st->fetch()) return ['slug' => $slug, 'lang' => $lang] + $pg;
    }
    $st->execute([$slug]);
    $pg = $st->fetch() ?: ['slug' => $slug, 'title' => ucfirst($slug), 'body' => '<p>Sin contenido todavía.</p>', 'updated' => null];
    return ['lang' => 'es'] + $pg;
}
/** Cuerpo HTML con {site}, {ttl}, {gm}… sustituidos por la config actual (lista en admin -> Paginas) */
/** Numero en formato español, sin ceros sobrantes (0.05 -> 0,05; 1.00 -> 1; 2.50 -> 2,5) */
function num_es($v): string { $s = rtrim(rtrim(number_format((float)$v, 3, ',', '.'), '0'), ','); return $s === '' ? '0' : $s; }
/** Numero de las paginas editables: coma decimal salvo en ingles (0,05 / 0.05) */
function num_pg(string $lang, $v): string { $s = num_es($v); return $lang === 'en' ? strtr($s, [',' => '.', '.' => ',']) : $s; }
/** Fecha larga de una Y-m-d en el idioma de la pagina (para {auradl}): «31 de diciembre de 2027», «31 December 2027»,
 *  «31. Dezember 2026», «2026ko abenduaren 31»… */
function fecha_larga(string $ymd, string $lang = 'es'): string {
    $t = strtotime($ymd) ?: time();
    $M = [
        'es' => ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'],
        'ca' => ['gener','febrer','març','abril','maig','juny','juliol','agost','setembre','octubre','novembre','desembre'],
        'gl' => ['xaneiro','febreiro','marzo','abril','maio','xuño','xullo','agosto','setembro','outubro','novembro','decembro'],
        'eu' => ['urtarrilaren','otsailaren','martxoaren','apirilaren','maiatzaren','ekainaren','uztailaren','abuztuaren','irailaren','urriaren','azaroaren','abenduaren'],
        'en' => ['January','February','March','April','May','June','July','August','September','October','November','December'],
        'fr' => ['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'],
        'de' => ['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'],
        'it' => ['gennaio','febbraio','marzo','aprile','maggio','giugno','luglio','agosto','settembre','ottobre','novembre','dicembre'],
        'pt' => ['janeiro','fevereiro','março','abril','maio','junho','julho','agosto','setembro','outubro','novembro','dezembro'],
        'tr' => ['Ocak','Şubat','Mart','Nisan','Mayıs','Haziran','Temmuz','Ağustos','Eylül','Ekim','Kasım','Aralık'],
    ];
    $d = (int)date('j', $t); $y = date('Y', $t); $m = ($M[$lang] ?? $M['es'])[(int)date('n', $t) - 1];
    // catalan: «d'abril», «d'agost», «d'octubre» (apostrofo ante vocal)
    if ($lang === 'ca') return "$d " . (preg_match('/^[aeiou]/', $m) ? "d'$m" : "de $m") . " de $y";
    return match ($lang) {
        'gl', 'pt' => "$d de $m de $y",
        'eu'       => "{$y}ko $m $d",
        'de'       => "$d. $m $y",
        'en', 'fr', 'it', 'tr' => "$d $m $y",
        default    => "$d de $m de $y",
    };
}
/** Temas con bonus, para la pagina del algoritmo: «cultura, ciencia y relatos (+0,3)» o, con bonus distintos, «cultura (+0,3), ciencia (+0,2)». */
function bonus_temas_txt(string $L): string {
    global $pdo;
    try { $rows = $pdo->query("SELECT name, bonus FROM topics WHERE bonus > 0 ORDER BY bonus DESC, name")->fetchAll(); } catch (Throwable $e) { $rows = []; }
    if (!$rows) return '—';
    $and = ['es' => 'y', 'ca' => 'i', 'gl' => 'e', 'eu' => 'eta', 'en' => 'and', 'fr' => 'et', 'de' => 'und', 'it' => 'e', 'pt' => 'e', 'tr' => 've'][$L] ?? 'y';
    $vals = array_unique(array_map(fn($r) => (float)$r['bonus'], $rows));
    $names = array_map(fn($r) => h($r['name']), $rows);
    $join = fn(array $a) => count($a) > 1 ? implode(', ', array_slice($a, 0, -1)) . " $and " . end($a) : ($a[0] ?? '');
    if (count($vals) === 1) return $join($names) . ' (+' . num_pg($L, $rows[0]['bonus']) . ')';
    return $join(array_map(fn($r) => h($r['name']) . ' (+' . num_pg($L, $r['bonus']) . ')', $rows));
}
function page_body(array $pg): string {
    $L = $pg['lang'] ?? 'es';
    return strtr($pg['body'], [
        '{site}' => h(cfg('site_name', 'Deltha')),
        '{ttl}'  => (string)(int)cfg('thread_ttl_hours', 48),
        '{gm}'   => (string)(int)cfg('ghost_minutes', 30),
        '{ipdays}' => (string)ip_log_days(),   // dias que se conserva el registro de IP (migra-193/194; pagina de privacidad)
        // topes de envio (migra-155 y migra-214; apartado «Cuanto se puede enviar» de las normas, migra-215)
        '{sendday}'  => (string)(int)cfg('send_person_per_day', 15),
        '{senddaym}' => (string)(int)cfg('send_person_per_day_medios', 10),
        '{senddays}' => (string)(int)cfg('send_person_per_day_substacks', 10),
        '{sendhour}' => (string)(int)cfg('send_user_per_hour', 10),
        '{sendanon}' => (string)(int)cfg('send_anon_per_hour', 3),
        '{senddom}'  => (string)(int)cfg('send_domain_per_day', 5),
        '{sendsrcgap}' => (string)(int)cfg('send_person_source_gap_min', 60),   // migra-217: misma persona y misma fuente
        '{sendsrcday}' => (string)(int)cfg('send_person_source_per_day', 3),
        // sanciones (migra-239; apartado «Sanciones» de las normas). La advertencia no lleva baneo.
        '{sancionadvertenciaaura}' => num_pg($L, sancion_cfg('advertencia')['aura']),
        '{sancionleveaura}'   => num_pg($L, sancion_cfg('leve')['aura']),
        '{sancionlevedias}'   => (string)(int)sancion_cfg('leve')['dias'],
        '{sancionmediaaura}'  => num_pg($L, sancion_cfg('media')['aura']),
        '{sancionmediadias}'  => (string)(int)sancion_cfg('media')['dias'],
        '{sanciongraveaura}'  => num_pg($L, sancion_cfg('grave')['aura']),
        '{sanciongravedias}'  => (string)(int)sancion_cfg('grave')['dias'],
        // parametros del algoritmo (pagina «Como funciona el δ»)
        '{cycle}'    => (string)(int)cfg('cycle_minutes', 5),
        '{minage}'   => (string)(int)cfg('delta_min_age_min', 30),
        '{minpub}'   => num_pg($L, delta_minpub('medios')),
        '{minpubs}'  => num_pg($L, delta_minpub('substacks')),
        // umbrales en una frase (migra-140): «1 en las dos portadas» si coinciden; si no, «1 (Medios) o 2 (Substacks)» / «… y …» (linea de los numeros)
        '{minpubtxt}'  => abs(delta_minpub('medios') - delta_minpub('substacks')) < 0.0005 ? t_in($L, '%s en las dos portadas', num_pg($L, delta_minpub('medios'))) : t_in($L, '%s (Medios) o %s (Substacks)', num_pg($L, delta_minpub('medios')), num_pg($L, delta_minpub('substacks'))),
        '{minpubtxt2}' => abs(delta_minpub('medios') - delta_minpub('substacks')) < 0.0005 ? t_in($L, '%s en las dos portadas', num_pg($L, delta_minpub('medios'))) : t_in($L, '%s (Medios) y %s (Substacks)', num_pg($L, delta_minpub('medios')), num_pg($L, delta_minpub('substacks'))),
        '{nlangs}'   => (string)count(DDD_LANGS),   // idiomas de la interfaz (migra-140)
        '{minvotos}' => (string)delta_min_votes(),
        '{newttl}'   => (string)(int)cfg('nuevas_ttl_hours', 168),
        '{newttltxt}'=> dur_pg($L, (int)cfg('nuevas_ttl_hours', 168)),
        '{ttltxt}'   => dur_pg($L, (int)cfg('thread_ttl_hours', 48)),
        '{decay}'    => num_pg($L, delta_decay('medios')),
        '{decays}'   => num_pg($L, delta_decay('substacks')),
        '{actk}'     => num_pg($L, delta_act_k()),
        '{actmodo}'  => delta_por_actividad() ? t_in($L, 'actividad') : t_in($L, 'reloj'),
        '{quar}'     => (string)(int)cfg('vote_quarantine_hours', 24),
        '{quartxt}'  => dur_pg($L, (int)cfg('vote_quarantine_hours', 24)),
        '{bonustemas}' => bonus_temas_txt($L),
        '{auraport}' => num_pg($L, cfg('aura_portada', 0.5)),
        '{auraenv}'  => num_pg($L, cfg('aura_envio', 0.1)),
        '{auracom}'  => num_pg($L, cfg('aura_comentario', 0.02)),
        '{auracap}'  => num_pg($L, cfg('aura_daily_cap', 2)),
        '{auradec}'  => num_pg($L, cfg('aura_daily_decay', 0.5)),
        '{aurastart}'=> num_pg($L, cfg('aura_start', 5)),
        '{auramax}'  => num_pg($L, cfg('aura_max', 50)),
        '{commaura}' => num_pg($L, cfg('comm_min_aura', 6)),
        '{commmax}'  => (string)(int)cfg('comm_max_per_user', 3),
        '{editaura}' => num_pg($L, cfg('comment_edit_min_aura', 6)),
        '{editmin}'  => (string)(int)cfg('comment_edit_minutes', 10),
        '{seditaura}'=> num_pg($L, cfg('story_edit_min_aura', 6)),
        '{pincost}'  => num_pg($L, cfg('pin_cost', 0.5)),                    // destacar en portada, en aura (migra-132)
        '{pincostorig}' => num_pg($L, cfg('pin_cost_originales', 1)),          // destacar un original
        '{aurafloor}'=> num_pg($L, cfg('aura_gasto_minimo', cfg('aura_start', 5))),   // suelo del aura como moneda
        '{pinmin}'   => (string)(int)cfg('pin_user_minutes', 30),               // minutos que dura la destacada de usuario en portada
        '{pinhorig}' => num_pg($L, round((int)cfg('pin_user_minutes_originales', 240) / 60, 1)),   // horas en Originales
        '{seditmin}' => (string)(int)cfg('story_edit_minutes', 15),
        // fuentes RSS (cuantos medios y newsletters favoritos salen en el menu, aura para proponer)
        '{mediamax}' => (string)(int)cfg('media_max_per_user', 3),
        '{newsmax}'  => (string)(int)cfg('news_max_per_user', 3),
        '{propaura}' => num_pg($L, cfg('source_propose_aura', 6)),
        // pagina «¿Que es Deltha?»
        '{skins}'    => (string)count(DDD_SKINS),
        '{auradl}'   => fecha_larga(cfg('aura_deadline', '2027-12-31'), $L),
    ]);
}

/* ---- plantillas visuales ----------------------------------------------
 * editorial (la clasica, con mas aire) | comunidad (tarjetas, usuarios)
 * | delta (identidad grafica: espiga, δ visible, fotos en gris) | flujo (fotos laterales, denso).
 * Orden de preferencia: ?skin= en la URL (probar sin guardar) > communities.skin (en la comunidad y sus hilos) > users.skin > cookie ddd_skin (solo anonimos que eligieron) > config.skin_default. */
const DDD_SKINS = ['editorial' => 'Editorial', 'comunidad' => 'Comunidad', 'delta' => 'Delta', 'flujo' => 'Flujo', 'retro' => 'Retrocomputer', 'manga' => 'Manga', 'punk' => 'Punk', 'popart' => 'Pop Art', 'zen' => 'Zen', 'orange' => 'Orange', 'foro' => 'Foro',
    'hyperpop' => 'Hyperpop / Y2K', 'neobrutal' => 'Neo-Brutal', 'stickerbomb' => 'Stickerbomb', 'riso' => 'Riso / Zine', 'aero' => 'Frutiger Aero', 'hud' => 'Game HUD', 'acid' => 'Acid Web', 'pixel' => 'Pixel / 16-bit', 'dopamine' => 'Dopamine', 'www1998' => 'WWW 1998', 'solarpunk' => 'Solarpunk',
    'galactica' => 'Galáctica', 'impresionismo' => 'Impresionismo', 'grotesque' => 'Grotesque', 'phantom' => 'Phantom', 'bw' => 'B/W', 'surrealismo' => 'Surrealismo',
    'marino' => 'Marino', 'acero' => 'Acero', 'sendero' => 'Sendero', 'pildora' => 'Píldora', 'brasa' => 'Brasa', 'greyssue' => 'Greyssue', 'greensue' => 'Greensue', 'bluessue' => 'Bluessue', 'betico' => 'Bético', 'heroica' => 'Heroica', 'merengue' => 'Merengue', 'cule' => 'Culé', 'blanquiazul' => 'Blanquiazul', 'artbrut' => 'Art Brut', 'johnsmith' => 'John Smith\'s Special (Experimental)'];
/** Familias de skins: una skin puede heredar toda la estructura de otra y cambiar solo colores, letra y detalles. Se emite en
 *  <html data-fam="…">; el CSS de la skin base se escribe contra [data-fam="base"] y el de la derivada, despues, contra [data-skin="…"].
 *  Las cuatro de foro (v156: Marino = Burbuja, Acero = HTCMania, Sendero = ForoMTB, Pildora = ForoBeta) heredan de Comunidad. */
const DDD_SKIN_FAM = ['marino' => 'comunidad', 'acero' => 'comunidad', 'sendero' => 'comunidad', 'pildora' => 'comunidad', 'brasa' => 'comunidad',   // brasa = Mediavida (v158)
    'greyssue' => 'orange', 'greensue' => 'orange', 'bluessue' => 'orange',   // Orange en grises, en verdes de Game HUD y en azules (19/10/2026)
    'betico' => 'orange', 'heroica' => 'orange',   // para aficiones (19/10/2026): Betico = Greensue verdiblanca con rayas; Heroica = interfaz de pelicula de superheroes: azul noche, rojo neon y cian (oscura por defecto)
    'merengue' => 'orange', 'cule' => 'orange', 'blanquiazul' => 'orange', 'artbrut' => 'orange', 'johnsmith' => 'orange'];   // Art Brut = collage de rotulador, papel rasgado y fondo azul garabateado (19/10/2026). Merengue = blanco, oro y morado; Cule = rayas azulgrana y senyera; Blanquiazul = rayas azul y blanco (Deportivo) (19/10/2026): el CSS de Orange va contra [data-fam="orange"]. John Smith's Special = edición especial con barra superior (26/11/2026)
function skin_fam(): string { return DDD_SKIN_FAM[skin()] ?? skin(); }
/** Cookie de plantilla para quien no tiene cuenta: solo se crea si la persona elige una plantilla en el menu (/cambiar-skin) o en /plantilla. */
const DDD_SKIN_COOKIE = 'ddd_skin';
/** Cookie de preferencia (plantilla, tema, idioma) para quien no tiene cuenta: un año, y solo porque la persona la pidio; '' la borra. */
function pref_cookie(string $name, string $v): void {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if ($v === '') setcookie($name, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => $secure, 'samesite' => 'Lax']);
    else setcookie($name, $v, ['expires' => time() + 365 * 86400, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
}
/** Guarda la plantilla elegida: con cuenta en users.skin (y borra la cookie); sin cuenta, cookie. '' = la del sitio. */
function save_skin_pref(string $s): void {
    global $pdo; $u = user();
    if (!isset(DDD_SKINS[$s])) $s = '';
    if ($u) { $pdo->prepare("UPDATE users SET skin = ? WHERE user_id = ?")->execute([$s, $u['user_id']]); pref_cookie(DDD_SKIN_COOKIE, ''); }
    else pref_cookie(DDD_SKIN_COOKIE, $s);
}
/** Guarda el tema (auto|light|dark) igual que la plantilla. */
function save_theme_pref(string $t): void {
    global $pdo; $u = user();
    $t = in_array($t, ['light', 'dark'], true) ? $t : 'auto';
    if ($u) { $pdo->prepare("UPDATE users SET theme = ? WHERE user_id = ?")->execute([$t, $u['user_id']]); pref_cookie('ddd_theme', ''); }
    else pref_cookie('ddd_theme', $t === 'auto' ? '' : $t);
}
/** Tema claro/oscuro: users.theme o, sin cuenta, la cookie ddd_theme (solo si se eligio en el menu). null = sigue al sistema. */
/** Modo «sin distracciones» (solo cambia el escritorio de tres columnas): sin columna derecha, la central se ensancha hasta ocupar su
 *  sitio y las fotos dejan de ir como tarjeta bajo el texto para ir a la derecha del titular, al ancho que tenia esa columna. Pensado para
 *  leer los hilos de los foros. Es una preferencia del navegador, no de la cuenta (depende de la pantalla): cookie ddd_foco, con o sin sesion;
 *  se cambia en el menu lateral (/cambiar-skin?z=…). Tres estados: sin cookie = solo en Foros (la lista /foros y el hilo
 *  de un texto propio: esas paginas llaman a foco_por_defecto() antes de pintar); '1' = siempre; '0' = nunca.
 *  page_header() lo marca en <html data-foco="1">. */
$DDD_FOCO_DEF = false;
function foco_por_defecto(bool $on = true): void { global $DDD_FOCO_DEF; $DDD_FOCO_DEF = $on; }
function foco_pref(): string { $c = (string)($_COOKIE['ddd_foco'] ?? ''); return in_array($c, ['0', '1'], true) ? $c : ''; }
function foco(): bool { global $DDD_FOCO_DEF; if (hacker()) return true; $p = foco_pref(); return $p === '1' || ($p === '' && $DDD_FOCO_DEF); }
/** Modo hacker (20/10/2026, pedido por Angel): para pantallas de 2400 px logicos o mas (un 4K al 150 % mide 2560). Es «sin distracciones» (columna central ancha, fotos a la derecha)
 *  mas la columna derecha desdoblada en dos, con todos los modulos a la vista sin bajar: cinco columnas en total (rail · central doble ·
 *  dos laterales). Cookie ddd_hacker del navegador (depende de la pantalla, no de la cuenta); <html data-hacker="1">. En pantallas menores
 *  el CSS lo ignora y queda como «sin distracciones». El interruptor del rail solo se ve a partir de 2400 px. */
function hacker(): bool { return (string)($_COOKIE['ddd_hacker'] ?? '') === '1'; }
function theme(): ?string {
    $u = user();
    $t = $u ? (string)($u['theme'] ?? 'auto') : (string)($_COOKIE['ddd_theme'] ?? 'auto');
    return in_array($t, ['light', 'dark'], true) ? $t : null;
}
/** Plantilla propia de la comunidad que se esta viendo (su pagina y sus hilos): la fija la pagina antes de page_header().
 *  Manda sobre la del usuario, pero no sobre ?skin= (probar). '' = la comunidad no tiene plantilla propia. */
$DDD_COMM_SKIN = '';
/** La comunidad o la fuente imponen su plantilla, salvo que el usuario haya pedido en su perfil «usar siempre la mía» (users.skin_propio, migra-143). */
function community_skin(?string $skin): void { global $DDD_COMM_SKIN; $DDD_COMM_SKIN = isset(DDD_SKINS[(string)$skin]) && empty(user()['skin_propio']) ? (string)$skin : ''; }
/** Enlace para conmutar esa preferencia desde la propia comunidad (cabecera): «ver con mi plantilla» / «ver con la suya». */
function skin_propio_link(): string {
    $u = user(); if (!$u) return '';
    $on = !empty($u['skin_propio']);
    // solo el boton, atado por form="" a un formulario que pinta page_footer(): un <form> dentro de un <p class="notice"> cerraria el parrafo (12/10/2026)
    $GLOBALS['DDD_SKINPROP_FORM'] = "<form id=\"skinprop\" method=\"post\" action=\"/skin-propio\" hidden><input type=\"hidden\" name=\"v\" value=\"" . ($on ? 0 : 1) . "\"></form>";
    return "<button class=\"link\" form=\"skinprop\">" . ($on ? t('ver con su plantilla') : t('ver con mi plantilla')) . "</button>";
}
function skin(): string {
    static $s = null;
    if ($s !== null) return $s;
    global $DDD_COMM_SKIN;
    // con un template encendido, el resto de páginas llevan su skin de acompañamiento (01/01/2027), por delante de la del usuario y la de la comunidad
    require_once __DIR__ . '/template.php';
    if (($tp = tpl_dentro()) !== '' && isset(DDD_SKINS[DDD_TPL_SKIN[$tp] ?? ''])) return $s = DDD_TPL_SKIN[$tp];
    $q = (string)($_GET['skin'] ?? '');
    $u = user();
    $ck = $u ? '' : (string)($_COOKIE[DDD_SKIN_COOKIE] ?? '');   // sin cuenta: la elegida en el menu (cookie), si la hay
    foreach ([$q, $DDD_COMM_SKIN, (string)($u['skin'] ?? ''), $ck, (string)cfg('skin_default', 'editorial')] as $c) {
        if (isset(DDD_SKINS[$c])) return $s = $c;
    }
    return $s = 'editorial';
}
/* ---- delta: la formula publica (2026-09-26, migra-080) -------------------
 *   δ = signo(n) × √|n| + bonus del tema (solo si n > 0) − decaimiento de la portada × max(0, medias horas − medias horas minimas)
 * n = votos netos QUE CUENTAN (stories.eff_pos − eff_neg): un voto por conexion y envio (votes.fp, HMAC de ip+envio, sin guardar la IP)
 * y solo de cuentas con mas de vote_quarantine_hours. La raiz comprime: cuatro votos valen dos, dieciseis valen cuatro, asi una
 * camarilla necesita el cuadrado de lo de antes. El bonus suma, no multiplica (un coeficiente amplificaba tambien los negativos y el
 * decaimiento). El decaimiento empieza a contar cuando el envio es elegible (delta_min_age_min), no al enviarse, y es distinto por
 * portada (Substacks mas lento: lo suyo no caduca con la actualidad). Misma formula en SQL (delta_sql) y en PHP (delta_live). */
function delta_decay(?string $portada): float {
    if ($portada === 'canales') return (float)cfg('decay_canales', 0.02);   // un video, como un Substack, no caduca con la actualidad
    return (float)cfg($portada === 'substacks' ? 'decay_substacks' : 'decay_medios', $portada === 'substacks' ? 0.02 : 0.05);
}
function delta_minpub(?string $portada): float {
    if ($portada === 'canales') return (float)cfg('delta_min_publish_canales', 1);
    return (float)cfg($portada === 'substacks' ? 'delta_min_publish_substacks' : 'delta_min_publish_medios', 1);
}
/** Votos netos que cuentan necesarios para ser candidato (migra-083). Con la raiz, un voto da δ = 1 y alcanzaba el umbral: la puerta
 *  se pone en votos, no en δ, y el bonus del tema no sustituye a ninguno. */
function delta_min_votes(): int { return max(0, (int)cfg('delta_min_votes', 2)); }
/** Medias horas minimas antes de que empiece a descontar la antigüedad (= delta_min_age_min / 30). */
function delta_hh_min(): int { return intdiv(max(0, (int)cfg('delta_min_age_min', 30)), 30); }
/* ---- edad por actividad (2026-11-09, migra-189) ------------------------------------------------------------------------------
 * Deltha es internacional y el reloj no lo es: lo enviado de madrugada en Madrid perdia δ durante horas en las que nadie votaba. Con
 * decay_edad = 'actividad' la «media hora» de la formula no la marca el reloj sino la actividad del sitio: cada decay_act_k votos que
 * se emiten en todo Deltha (act_counter, que suma en /votar) cuentan como una media hora de espera. Cuando nadie vota, nada caduca;
 * cuando el sitio hierve, el radar se renueva igual que antes. stories.sent_act guarda el contador al enviarse (NULL en lo anterior a
 * la migra y si el contador falla: entonces se usa el reloj). El ciclo, la caducidad y el velo siguen en minutos. */
function delta_por_actividad(): bool { return cfg('decay_edad', 'reloj') === 'actividad' && delta_act_k() > 0 && act_counter() > 0; }
/** Votos del sitio que equivalen a una media hora de espera (la migra lo calcula con la media de los ultimos 7 dias). */
function delta_act_k(): float { return max(0.0, (float)cfg('decay_act_k', 0)); }
/** Contador de votos emitidos en todo el sitio (config act_counter; suma uno cada voto nuevo en /votar). */
function act_counter(): int { return max(0, (int)cfg('act_counter', 0)); }
/** Medias horas que descuentan a un envio enviado en $sent (0 mientras no es elegible). Con la edad por actividad y $sentAct
 *  (stories.sent_act) conocido, las medias horas son los votos del sitio desde el envio entre decay_act_k. */
function delta_hh(string $sent, ?int $sentAct = null): int {
    if ($sentAct !== null && delta_por_actividad()) return max(0, (int)floor(max(0, act_counter() - $sentAct) / delta_act_k()) - delta_hh_min());
    return max(0, intdiv(max(0, time() - strtotime($sent)), 1800) - delta_hh_min());
}
/** Edad de un envio en palabras: «3 h» por el reloj o «≈ 3 h» si es la equivalente por actividad (votos del sitio / decay_act_k). */
function delta_edad_txt(array $s): string {
    $act = isset($s['sent_act']) && $s['sent_act'] !== null && delta_por_actividad();
    $hh = $act ? (int)floor(max(0, act_counter() - (int)$s['sent_act']) / delta_act_k()) : intdiv(max(0, time() - strtotime((string)$s['sent_date'])), 1800);
    $txt = $hh < 2 ? ($hh * 30) . ' min' : number_format($hh / 2, $hh % 2 ? 1 : 0, ',', '') . ' h';
    return $act ? '≈ ' . $txt : $txt;
}
/** Valor del delta en vivo de una noticia (misma formula que delta_sql). $s: eff_pos, eff_neg, bonus, portada, sent_date. */
function delta_live(array $s): float {
    $n = (int)($s['eff_pos'] ?? 0) - (int)($s['eff_neg'] ?? 0);
    $bonus = $n > 0 ? (float)($s['bonus'] ?? 0) : 0.0;
    return ($n <=> 0) * sqrt(abs($n)) + $bonus - delta_decay($s['portada'] ?? null) * delta_hh((string)$s['sent_date'], isset($s['sent_act']) ? (int)$s['sent_act'] : null);
}
/** Expresion SQL del delta en vivo (tablas: stories s, topics t). La usan el ciclo (para guardarlo) y las listas (para ordenar/mostrar). */
function delta_sql(): string {
    $dm = number_format(delta_decay('medios'), 4, '.', ''); $ds = number_format(delta_decay('substacks'), 4, '.', ''); $dc = number_format(delta_decay('canales'), 4, '.', '');
    $n  = "(s.eff_pos - s.eff_neg)";
    $hh = "GREATEST(0, FLOOR(TIMESTAMPDIFF(MINUTE, s.sent_date, NOW()) / 30) - " . delta_hh_min() . ")";
    if (delta_por_actividad()) {   // edad por actividad (migra-189): votos del sitio desde el envio / decay_act_k; el reloj solo para lo anterior a la migra
        $act = "GREATEST(0, FLOOR(GREATEST(0, " . act_counter() . " - s.sent_act) / " . number_format(delta_act_k(), 2, '.', '') . ") - " . delta_hh_min() . ")";
        $hh = "IF(s.sent_act IS NULL, $hh, $act)";
    }
    return "(SIGN($n) * SQRT(ABS($n)) + IF($n > 0, t.bonus, 0) - (CASE s.portada WHEN 'substacks' THEN $ds WHEN 'canales' THEN $dc ELSE $dm END) * $hh)";
}
/** Huella de un voto: la misma para todas las cuentas que voten el mismo envio desde la misma conexion. HMAC truncado con el secreto
 *  del sitio y el id del envio dentro: no se guarda la IP y la huella de un envio no sirve para enlazar votos en otro. */
function vote_fp(int $story_id): string { global $DDD_SECRET; return substr(hash_hmac('sha256', "voto|$story_id|" . client_ip(), $DDD_SECRET), 0, 16); }
/** Recalcula los votos que cuentan (eff_pos / eff_neg) de un envio o de todo el radar: un voto por huella y sentido, solo de cuentas
 *  con mas de vote_quarantine_hours. Los votos de una cuenta recien creada se guardan y se ven, pero entran en el δ cuando madura. */
function eff_votes_update(PDO $pdo, ?int $story_id = null): void {
    $q = max(0, (int)cfg('vote_quarantine_hours', 24));
    $where = $story_id !== null ? "s.story_id = ?" : "s.status = 'nuevas'";
    $sql = "UPDATE stories s LEFT JOIN (
                SELECT v.story_id,
                       COUNT(DISTINCT CASE WHEN v.value = 1  THEN COALESCE(v.fp, CONCAT('u', v.user_id)) END) AS pos,
                       COUNT(DISTINCT CASE WHEN v.value = -1 THEN COALESCE(v.fp, CONCAT('u', v.user_id)) END) AS neg
                  FROM votes v JOIN users u ON u.user_id = v.user_id
                 WHERE u.created <= NOW() - INTERVAL $q HOUR" . ($story_id !== null ? " AND v.story_id = ?" : "") . "
                 GROUP BY v.story_id) e ON e.story_id = s.story_id
               SET s.eff_pos = COALESCE(e.pos, 0), s.eff_neg = COALESCE(e.neg, 0)
             WHERE $where";
    $pdo->prepare($sql)->execute($story_id !== null ? [$story_id, $story_id] : []);
}
/* ---- el ciclo: ventanas de cycle_minutes con un minuto de ejecucion imprevisible ------------------
 * El cron llama cada minuto. Antes el ciclo corria en los minutos multiplos de cycle_minutes, y como el radar muestra el δ de todos,
 * bastaba votar un minuto antes para adelantar a quien fuera (sniping). Ahora cada ventana de cycle_minutes tiene un minuto de
 * ejecucion derivado del secreto del sitio (ciclo_desfase): dentro de la ventana, nadie de fuera sabe cuando. La web dice
 * «antes de las hh:mm» (final de la ventana) en vez de la cuenta atras. cycle_jitter = 0 vuelve al minuto 0 de la ventana. */
function ciclo_ventana(int $ts): int { $c = max(1, (int)cfg('cycle_minutes', 5)); $m = intdiv($ts, 60); return ($m - $m % $c) * 60; }
function ciclo_desfase(int $ventana): int {
    global $DDD_SECRET;
    $c = max(1, (int)cfg('cycle_minutes', 5));
    if ($c < 2 || cfg('cycle_jitter', '1') !== '1') return 0;
    return (int)(hexdec(substr(hash_hmac('sha256', "ciclo|$ventana", $DDD_SECRET), 0, 8)) % $c);
}
/** ¿Toca ejecutar el ciclo en el minuto de $ts? */
function ciclo_toca(int $ts): bool { $v = ciclo_ventana($ts); return intdiv($ts - $v, 60) === ciclo_desfase($v); }
/** Inicio de la ventana cuyo ciclo aun no se ha ejecutado (si el minuto de esta ya paso, la siguiente). */
function ciclo_pendiente(?int $now = null): int {
    $now ??= time(); $c = max(1, (int)cfg('cycle_minutes', 5)) * 60;
    $v = ciclo_ventana($now);
    return intdiv($now, 60) > intdiv($v + ciclo_desfase($v) * 60, 60) ? $v + $c : $v;
}
/** Final de la ventana: «antes de las hh:mm». */
function ciclo_antes_de(int $ventana): int { return $ventana + max(1, (int)cfg('cycle_minutes', 5)) * 60; }

/* ---- las dos portadas: Medios y Substacks -------------------------------
 * Un enlace va a Substacks si su dominio es *.substack.com, *.blogspot.com (host_de_blogs()) o el de una fuente del catalogo marcada como newsletter
 * (asi entran los Substacks con dominio propio); todo lo demas va a Medios. Los originales (content_type = article)
 * no van a ninguna portada: se quedan en su pestaña. El ciclo alterna: cada cycle_minutes publica en una portada,
 * y la otra espera al siguiente, asi que cada portada recibe como mucho una cada 2 × cycle_minutes.
 * Tercera portada, Canales (migra-106): los enlaces a YouTube. No entra en la alternancia: tiene TURNO CONDICIONADO. Un ciclo es
 * suyo solo si tiene algun video publicable y han pasado canales_gap_min desde su ultima publicacion; si no, el ciclo es de
 * Medios o Substacks como siempre (portada_turno no cambia). Se apaga con config.portada_canales = 0 (YouTube vuelve a Medios). */
const DDD_PORTADAS = ['medios' => 'Medios', 'substacks' => 'Substacks', 'canales' => 'Canales'];
const DDD_YOUTUBE_HOSTS = ['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'];
/** Id del video de una URL de YouTube (watch?v=, /shorts/, /live/, /embed/, youtu.be/); '' si no lo es. */
function youtube_video_id(?string $url): string {
    return preg_match('#^https?://(?:www\.|m\.|music\.)?(?:youtube\.com/(?:watch\?(?:[^\#]*&)?v=|shorts/|live/|embed/)|youtu\.be/)([A-Za-z0-9_-]{11})#', (string)$url, $m) ? $m[1] : '';
}
/** Reproducir los videos dentro de Deltha (config.youtube_embed, migra-107): la miniatura sigue siendo la copia local y nada de
 *  YouTube se carga hasta que se pulsa; entonces /app/video.js cambia la foto por el reproductor de youtube-nocookie.com.
 *  Hace falta «frame-src https://www.youtube-nocookie.com» en la CSP (apache.conf.example); sin ella o sin JS, el enlace abre YouTube. */
function youtube_embed_on(): bool { return (string)cfg('youtube_embed', '1') === '1'; }
/** Atributo data-yt="ID" para el enlace de la foto de un video (vacio si la URL no es de YouTube o la reproduccion esta apagada). */
function youtube_attr(?string $url): string {
    return youtube_embed_on() && ($id = youtube_video_id($url)) !== '' ? ' data-yt="' . $id . '" title="' . h(t('reproducir aquí')) . '"' : '';
}
function portada_canales_on(): bool { return (string)cfg('portada_canales', '1') === '1' && (string)cfg('sources_youtube', '1') === '1'; }   // con los canales apagados (admin > Config) tampoco hay portada Canales
/** Portadas en uso, en su orden: clave => etiqueta (sin Canales si esta apagada). */
function portadas(): array { $p = DDD_PORTADAS; if (!portada_canales_on()) unset($p['canales']); return $p; }
/* ---- Foros (migra-159, 16/10/2026): la seccion Foros (/foros) agrupa los textos propios (content_type = article) por foro. Tabla forums:
 *  slug (URL /foros?f=slug y grupo de destacados en pins), nombre, descr (aviso de cabecera), status on/off (apagado = solo lo ve el
 *  admin), position (orden de pestañas) y orden de los hilos ('fecha' = hilo mas reciente arriba; 'actividad' = ultimo mensaje arriba).
 *  Lo que era Originales es el foro «originales»; cada original es un hilo. ---- */
/** Foros por orden de pestaña; sin $todos, solo los activos (el admin ve tambien los apagados, marcados en la pestaña). Una consulta por pagina. */
function foros(bool $todos = false): array {
    static $all = null; global $pdo;
    if ($all === null) { try { $all = array_column($pdo->query("SELECT * FROM forums ORDER BY position, forum_id")->fetchAll(), null, 'slug'); } catch (Throwable $e) { $all = []; } }   // sin migra-159: sin foros
    return $todos ? $all : array_filter($all, fn($f) => $f['status'] === 'on' && foro_abierto($f));
}
/** Foros con aura minima (migra-165, 19/10/2026: Hardusers, aura > 20): lo ven y escriben quienes la superan; admin y mods, siempre. */
function foro_abierto(array $f): bool {
    $min = (float)($f['min_aura'] ?? 0);
    if ($min <= 0 || is_mod()) return true;
    $u = user();
    return $u && (float)($u['aura'] ?? 0) > $min;
}
/** Aviso para quien no llega a la aura del foro. */
function foro_cerrado_txt(array $f): string { return t('El foro «%s» es solo para quien tiene más de %s de aura.', (string)$f['name'], num_es((float)$f['min_aura'])); }
/** Condicion SQL que deja fuera los hilos de los foros que esta persona no puede ver ('' si puede verlos todos). $col = columna forum_id. */
function foros_cerrados_sql(string $col = 's.forum_id'): string {
    $ids = [];
    foreach (foros(true) as $f) if (!foro_abierto($f)) $ids[] = (int)$f['forum_id'];
    return $ids ? " AND ($col IS NULL OR $col NOT IN (" . implode(',', $ids) . "))" : '';
}
/** El foro de un slug (incluidos los apagados y los de aura minima: quien los abre comprueba foro_abierto). */
function foro(string $slug): ?array { return foros(true)[$slug] ?? null; }
/** El foro de un envio (por stories.forum_id); null para los enlaces y los originales anteriores a la migracion. */
function foro_de(array $s): ?array { $id = (int)($s['forum_id'] ?? 0); if (!$id) return null; foreach (foros(true) as $f) if ((int)$f['forum_id'] === $id) return $f; return null; }
function foro_url(array $f): string { return '/foros?f=' . rawurlencode((string)$f['slug']); }

/* ---- seguir foros e hilos sin leer (migra-170, 25/10/2026) ----------------------------------------------------------------
 * user_forums: foros que sigue cada persona (Deltha por defecto). story_reads: ultima lectura de cada hilo. Un hilo cuenta como
 * «sin leer» si esta en un foro seguido, su last_activity es posterior al suelo (user_forums.created) y nunca se abrio o se abrio
 * antes de esa actividad. El total sale junto a «Foros» en el menu y por foro en las pestañas de /foros; se cachea en sesion
 * forum_unread_cache_sec segundos y se invalida al abrir un hilo o cambiar los foros seguidos. Sin migra-170, todo devuelve vacio. */
/** forum_id => created de los foros que sigue el usuario actual (una consulta por pagina). */
function foros_seguidos(): array {
    static $c = null; global $pdo;
    if ($c !== null) return $c;
    $c = [];
    if ($u = user()) { try { $st = $pdo->prepare("SELECT forum_id, created FROM user_forums WHERE user_id = ?"); $st->execute([$u['user_id']]); foreach ($st as $r) $c[(int)$r['forum_id']] = (string)$r['created']; } catch (Throwable $e) {} }
    return $c;
}
function foro_seguido(int $fid): bool { return isset(foros_seguidos()[$fid]); }
/** Cuenta nueva: sigue los foros por defecto (config forum_follow_default, slugs separados por coma; «deltha» de salida). */
function foros_seguir_por_defecto(PDO $pdo, int $uid): void {
    foreach (array_filter(array_map('trim', explode(',', (string)cfg('forum_follow_default', 'deltha')))) as $slug) {
        if ($f = foro($slug)) { try { $pdo->prepare("INSERT IGNORE INTO user_forums (user_id, forum_id) VALUES (?,?)")->execute([$uid, (int)$f['forum_id']]); } catch (Throwable $e) {} }
    }
}
function foro_seguir_set(PDO $pdo, int $uid, int $fid, bool $on): void {
    if ($on) $pdo->prepare("INSERT IGNORE INTO user_forums (user_id, forum_id) VALUES (?,?)")->execute([$uid, $fid]);
    else $pdo->prepare("DELETE FROM user_forums WHERE user_id = ? AND forum_id = ?")->execute([$uid, $fid]);
    unset($_SESSION['ddd_foros_nl']);
}
/** Boton «Seguir» / «Siguiendo» de un foro (form.seguir, como comunidades y fuentes; app/scroll.js lo envia sin saltar). */
function foro_seguir_form(array $f): string {
    $u = user(); if (!$u || ($f['status'] ?? 'on') !== 'on' || !foro_abierto($f)) return '';
    $on = foro_seguido((int)$f['forum_id']);
    $title = h($on ? t('dejar de seguir %s', $f['name']) : t('Seguir %s', $f['name']));
    return "<form class=\"seguir" . ($on ? ' on' : '') . "\" method=\"post\" action=\"/seguir-foro\"><input type=\"hidden\" name=\"f\" value=\"" . (int)$f['forum_id'] . "\"><input type=\"hidden\" name=\"act\" value=\"" . ($on ? 'quitar' : 'guardar') . "\">"
         . "<button title=\"$title\">" . h($on ? t('Siguiendo') : t('Seguir')) . "</button></form>";
}
/** Hilos sin leer por foro seguido: [forum_id => n] (solo los que tienen alguno). Cacheado en sesion. */
/** Trozo de WHERE: un hilo que lleva forum_reads_days dias parado no cuenta como pendiente. Desde que los hilos no caducan (migra-212)
 *  hace falta: su lectura se olvida a ese plazo (scripts/promocionar.php) y sin esto volveria a salir como sin leer. */
function foros_reads_sql(string $a = 's'): string { return " AND $a.last_activity > DATE_SUB(NOW(), INTERVAL " . max(7, (int)cfg('forum_reads_days', 180)) . " DAY)"; }
function foros_sin_leer(): array {
    static $m = null; global $pdo;
    if ($m !== null) return $m;
    $m = [];
    $u = user(); if (!$u || !foros_seguidos()) return $m;
    $ttl = max(0, (int)cfg('forum_unread_cache_sec', 120));
    $c = $_SESSION['ddd_foros_nl'] ?? null;
    if (is_array($c) && isset($c['t'], $c['m']) && time() - (int)$c['t'] < $ttl) return $m = (array)$c['m'];
    try {
        $st = $pdo->prepare("SELECT s.forum_id, COUNT(*) AS n FROM stories s JOIN user_forums uf ON uf.forum_id = s.forum_id AND uf.user_id = ?"
            . " LEFT JOIN story_reads r ON r.story_id = s.story_id AND r.user_id = ?"
            . " WHERE s.content_type = 'article' AND s.status IN ('nuevas','destacadas') AND s.last_activity > uf.created"
            . " AND (r.read_at IS NULL OR s.last_activity > r.read_at)" . foros_reads_sql() . stories_mylang_sql() . foros_cerrados_sql() . " GROUP BY s.forum_id");
        $st->execute([$u['user_id'], $u['user_id']]);
        foreach ($st as $r) $m[(int)$r['forum_id']] = (int)$r['n'];
    } catch (Throwable $e) { $m = []; }
    $_SESSION['ddd_foros_nl'] = ['t' => time(), 'm' => $m];
    return $m;
}
function foros_sin_leer_total(): int { return array_sum(foros_sin_leer()); }
/** Primer comentario sin leer de cada hilo dado, para el usuario actual: [story_id => comment_id] (18/11/2026). «Sin leer» = posterior a
 *  su ultima lectura del hilo o, si nunca lo abrio, a cuando empezo a seguir el foro. Un hilo que nunca abrio y es posterior a ese
 *  momento no sale: es nuevo entero y se abre por arriba. Solo hilos de foros que sigue. */
function hilos_primer_nuevo(PDO $pdo, array $sids): array {
    $u = user(); $sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
    if (!$u || !$sids) return [];
    $out = [];
    try {
        $st = $pdo->prepare("SELECT c.story_id, MIN(c.comment_id) AS cid FROM comments c JOIN stories s ON s.story_id = c.story_id"
            . " JOIN user_forums uf ON uf.forum_id = s.forum_id AND uf.user_id = ? LEFT JOIN story_reads r ON r.story_id = c.story_id AND r.user_id = ?"
            . " WHERE c.story_id IN (" . implode(',', $sids) . ") AND c.status = 'ok' AND c.created > COALESCE(r.read_at, uf.created)"
            . " AND NOT (r.read_at IS NULL AND s.sent_date > uf.created) GROUP BY c.story_id");
        $st->execute([$u['user_id'], $u['user_id']]);
        foreach ($st as $r) $out[(int)$r['story_id']] = (int)$r['cid'];
    } catch (Throwable $e) {}   // sin migra-170
    return $out;
}
/** Apunta que el usuario actual acaba de leer un hilo de foro (al pintar /hilo/N). */
function story_read_mark(PDO $pdo, array $s): void {
    $u = user(); if (!$u || ($s['content_type'] ?? '') !== 'article') return;
    try {
        $pdo->prepare("INSERT INTO story_reads (user_id, story_id, read_at) VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE read_at = NOW()")->execute([$u['user_id'], (int)$s['story_id']]);
        unset($_SESSION['ddd_foros_nl']);
    } catch (Throwable $e) {}
}
/** story_id => true de los hilos sin leer entre los dados, para la lista de /foros (negrita). */
function story_reads_pendientes(PDO $pdo, array $stories, string $suelo): array {
    $u = user(); if (!$u || !$stories) return [];
    $ids = array_map(fn($s) => (int)$s['story_id'], $stories);
    $out = [];
    try {
        $st = $pdo->prepare("SELECT story_id, read_at FROM story_reads WHERE user_id = ? AND story_id IN (" . implode(',', $ids) . ")"); $st->execute([$u['user_id']]);
        $leido = []; foreach ($st as $r) $leido[(int)$r['story_id']] = (string)$r['read_at'];
        $viejo = date('Y-m-d H:i:s', time() - max(7, (int)cfg('forum_reads_days', 180)) * 86400);
        foreach ($stories as $s) {
            $la = (string)($s['last_activity'] ?? $s['sent_date']);
            if (($s['status'] ?? '') === 'archived') continue;   // los cerrados no cuentan (y su lectura se poda)
            if ($la <= $viejo) continue;   // ni los que llevan forum_reads_days parados (migra-212)
            if ($la > $suelo && (!isset($leido[(int)$s['story_id']]) || $la > $leido[(int)$s['story_id']])) $out[(int)$s['story_id']] = true;
        }
    } catch (Throwable $e) {}
    return $out;
}
/** Recalcula stories.last_activity de un hilo (ultimo comentario visible o la fecha del hilo); se llama al comentar o retirar un comentario. */
function story_touch(PDO $pdo, int $sid): void {
    try { $pdo->prepare("UPDATE stories s SET s.last_activity = GREATEST(s.sent_date, COALESCE((SELECT MAX(c.created) FROM comments c WHERE c.story_id = s.story_id AND c.status = 'ok'), s.sent_date)) WHERE s.story_id = ?")->execute([$sid]); }
    catch (Throwable $e) {}   // sin migra-170
}
/** Quien ve la pestaña «Registro» de un envio (/hilo/N?v=registro, migra-205): moderadores y admin siempre; un registrado, con aura
 *  por encima de config.story_log_aura (50; 0 = solo moderadores y admin). Moderador = por nivel, no por aura: con mod_aura = 20
 *  is_mod() dejaria pasar a cualquiera con aura 20, y el registro es para quien pasa de story_log_aura. */
function registro_envio_ve(): bool {
    $u = user(); if (!$u) return false;
    if (in_array($u['level'] ?? 'normal', ['mod', 'admin'], true)) return true;
    $min = (float)cfg('story_log_aura', 50);
    return $min > 0 && (float)($u['aura'] ?? 0) > $min;
}
/** Minutos minimos entre dos publicaciones en Canales. */
function canales_gap(): int { return max(1, (int)cfg('canales_gap_min', 15)); }
/** Instante de la ultima publicacion en Canales (0 = nunca). */
function canales_ultima(PDO $pdo): int {
    static $t = null;
    if ($t !== null) return $t;
    try { $c = $pdo->query("SELECT MAX(created) FROM promo_log WHERE portada = 'canales'")->fetchColumn(); } catch (Throwable $e) { $c = null; }
    return $t = $c ? (int)strtotime((string)$c) : 0;
}
const DDD_PORTADA_COOKIE = 'ddd_portada';
/** Dominios (sin www.) de las fuentes del catalogo de tipo newsletter. */
function newsletter_hosts(PDO $pdo): array {
    static $h = null;
    if ($h !== null) return $h;
    $h = [];
    try { foreach ($pdo->query("SELECT home FROM sources WHERE kind = 'newsletter'") as $r) if ($d = source_of((string)$r['home'])) $h[$d] = true; }
    catch (Throwable $e) { /* tabla aun sin crear */ }
    return $h;
}
/** ¿Es el dominio de una plataforma de blogs y boletines personales? *.substack.com y, desde el 12/11/2026 (Ángel: «todo blogspot es
 *  newsletter»), *.blogspot.com con sus variantes por pais (blogspot.com.es, blogspot.co.uk, blogspot.fr...). Lo alojado ahi va a la
 *  portada de Substacks aunque el blog no este en el catalogo, y al proponerlo o añadirlo como fuente nace como newsletter. */
function host_de_blogs(string $host): bool {
    $host = strtolower($host);
    return $host === 'substack.com' || str_ends_with($host, '.substack.com') || (bool)preg_match('/(^|\.)blogspot\.(com|[a-z]{2}|com?\.[a-z]{2})$/', $host);
}
/** Portada a la que va un envio: 'medios' | 'substacks' | 'canales' (YouTube); null para los originales. */
function portada_de(PDO $pdo, array $s): ?string {
    if (($s['content_type'] ?? 'link') === 'article') return null;
    $d = strtolower((string)($s['source'] ?? '')) ?: (string)source_of((string)($s['url'] ?? ''));
    if ($d === '') return 'medios';
    if (in_array($d, DDD_YOUTUBE_HOSTS, true) && portada_canales_on()) return 'canales';
    return (host_de_blogs($d) || isset(newsletter_hosts($pdo)[$d])) ? 'substacks' : 'medios';
}
/** Portada que publica en el ciclo que empieza en $ts (minuto multiplo de cycle_minutes): alternan medios, substacks, medios... */
function portada_turno(int $ts): string {
    $cycle = max(1, (int)cfg('cycle_minutes', 5));
    return intdiv(intdiv($ts, 60), $cycle) % 2 === 0 ? 'medios' : 'substacks';
}
/** Portada que ve quien llega por primera vez (sin ?portada= ni cookie): config.portada_default (admin > Config; migra-202), Medios de serie.
 *  Si apunta a una portada que no existe o esta apagada (canales), Medios. */
function portada_defecto(): string {
    $d = (string)cfg('portada_default', 'medios');
    return isset(portadas()[$d]) ? $d : 'medios';
}
/** Portada que se esta viendo: ?portada= en la URL (y entonces se recuerda en la cookie ddd_portada) o la ultima elegida; si no, portada_defecto().
 *  (No ?p=: ese es el numero de pagina de paginate().) */
function portada_actual(): string {
    static $p = null;
    if ($p !== null) return $p;
    $q = (string)($_GET['portada'] ?? '');
    if (isset(portadas()[$q])) {
        if (($_COOKIE[DDD_PORTADA_COOKIE] ?? '') !== $q && !headers_sent()) pref_cookie(DDD_PORTADA_COOKIE, $q);
        return $p = $q;
    }
    $c = (string)($_COOKIE[DDD_PORTADA_COOKIE] ?? '');
    return $p = isset(portadas()[$c]) ? $c : portada_defecto();
}
/** Portada mezclada (03/12/2026): /?portada=todo junta lo publicado en Medios, Substacks y Canales por orden de publicación. Es
 *  la pestaña «Portada» del móvil. Se recuerda en la misma cookie que las demás, así que quien la eligió vuelve a ella al abrir
 *  «/»; portada_actual() no la conoce (para el resto del sitio —RSS, destacar, columna— sigue habiendo tres portadas). */
const DDD_PORTADA_MEZCLA = 'todo';
function portada_mezcla(): bool {
    static $m = null;
    if ($m !== null) return $m;
    $q = (string)($_GET['portada'] ?? '');
    if ($q === DDD_PORTADA_MEZCLA) {
        if (($_COOKIE[DDD_PORTADA_COOKIE] ?? '') !== $q && !headers_sent()) pref_cookie(DDD_PORTADA_COOKIE, $q);
        return $m = true;
    }
    if (isset(portadas()[$q])) return $m = false;
    return $m = ($_COOKIE[DDD_PORTADA_COOKIE] ?? '') === DDD_PORTADA_MEZCLA;
}
/** Franja de las portadas bajo los menús (03/12/2026): Medios, Substacks, Canales y Agregadores, donde el radar lleva su
 *  «Hacia Medios…». $on = la que se está viendo ('' en la portada mezclada). Solo se ve sin columna izquierda (móvil y tablet),
 *  que es donde esas pestañas ya no están arriba; en la mezclada se ve siempre, para poder salir de ella. */
function portadas_sub(string $on): string {
    $o = "<nav class=\"sub portadas" . ($on === '' ? ' mez' : '') . "\">";
    foreach (portadas() as $k => $lbl) $o .= "<a href=\"/?portada=$k\"" . ($on === $k ? ' class="on"' : '') . ">" . h(t($lbl)) . "</a>";
    if (isset(menu_tabs()['agregadores'])) $o .= "<a href=\"/agregadores\"" . ($on === 'agregadores' ? ' class="on"' : '') . ">" . t('Agregadores') . "</a>";
    return $o . "</nav>";
}
/** Las piezas del δ de un envío: votos netos que cuentan, su raíz con signo, el bonus del tema y lo que resta la antigüedad. */
function delta_partes(array $s): array {
    $n = (int)($s['eff_pos'] ?? 0) - (int)($s['eff_neg'] ?? 0);
    $raiz = ($n <=> 0) * sqrt(abs($n));
    $bonus = $n > 0 ? (float)($s['bonus'] ?? 0) : 0.0;
    $dec = delta_decay($s['portada'] ?? null) * delta_hh((string)$s['sent_date'], isset($s['sent_act']) ? (int)$s['sent_act'] : null);
    return [$n, $raiz, $bonus, $dec];
}
function delta_explica(array $s): string {
    [$n, $raiz, $bonus, $dec] = delta_partes($s);
    $f = fn(float $x) => number_format($x, 2, ',', '');
    $txt = ($n < 0 ? '−' : '') . '√' . abs($n) . ' ' . t('votos') . ' = ' . number_format($raiz, 2, ',', '');
    if ($bonus > 0) $txt .= ' + ' . $f($bonus) . ' ' . h((string)($s['topic'] ?? ''));
    $txt .= ' − ' . $f($dec) . ' ' . (isset($s['sent_act']) && $s['sent_act'] !== null && delta_por_actividad() ? t('por actividad') . ' (' . delta_edad_txt($s) . ')' : t('por antigüedad'));
    return $txt . ' = ' . number_format($raiz + $bonus - $dec, 1, ',', '');
}
/** Línea del δ de un envío en el radar (13/11/2026, pedido por los usuarios): a la vista solo el valor y el estado ($estado, texto
 *  plano); la cuenta entera queda plegada tras «ver cálculo», para quien quiera mirarla. <details>: se abre sin JS. */
function delta_linea(array $s, string $estado): string {
    [, $raiz, $bonus, $dec] = delta_partes($s);
    return "<details class=\"delta\"><summary>δ " . number_format($raiz + $bonus - $dec, 1, ',', '') . " · " . h($estado) . " · <span class=\"dver\">" . t('ver cálculo') . "</span></summary>"
         . "<span class=\"dcalc\">δ " . h(delta_explica($s)) . "</span></details>";
}
/** Duracion en horas, en palabras y en el idioma de la pagina: 48 → «dos días», 168 → «una semana», 36 → «36 horas». */
function dur_pg(string $lang, int $hours): string {
    $W = [
        'es' => [['hora', 'horas'], ['día', 'días'], ['semana', 'semanas'], ['una', 'un', 'una']],
        'ca' => [['hora', 'hores'], ['dia', 'dies'], ['setmana', 'setmanes'], ['una', 'un', 'una']],
        'gl' => [['hora', 'horas'], ['día', 'días'], ['semana', 'semanas'], ['unha', 'un', 'unha']],
        'eu' => [['ordu', 'ordu'], ['egun', 'egun'], ['aste', 'aste'], ['bat', 'bat', 'bat']],
        'en' => [['hour', 'hours'], ['day', 'days'], ['week', 'weeks'], ['one', 'one', 'one']],
        'fr' => [['heure', 'heures'], ['jour', 'jours'], ['semaine', 'semaines'], ['une', 'un', 'une']],
        'de' => [['Stunde', 'Stunden'], ['Tag', 'Tage'], ['Woche', 'Wochen'], ['eine', 'ein', 'eine']],
        'it' => [['ora', 'ore'], ['giorno', 'giorni'], ['settimana', 'settimane'], ["un'", 'un', 'una']],
        'pt' => [['hora', 'horas'], ['dia', 'dias'], ['semana', 'semanas'], ['uma', 'um', 'uma']],
        'tr' => [['saat', 'saat'], ['gün', 'gün'], ['hafta', 'hafta'], ['bir', 'bir', 'bir']],   // en turco el nombre no lleva plural tras un numero
    ];
    [$h, $d, $w, $one] = $W[$lang] ?? $W['es'];
    $NUM = ['es' => ['dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete'], 'ca' => ['dues', 'tres', 'quatre', 'cinc', 'sis', 'set'],
            'gl' => ['dúas', 'tres', 'catro', 'cinco', 'seis', 'sete'], 'eu' => ['bi', 'hiru', 'lau', 'bost', 'sei', 'zazpi'],
            'en' => ['two', 'three', 'four', 'five', 'six', 'seven'], 'fr' => ['deux', 'trois', 'quatre', 'cinq', 'six', 'sept'],
            'de' => ['zwei', 'drei', 'vier', 'fünf', 'sechs', 'sieben'], 'it' => ['due', 'tre', 'quattro', 'cinque', 'sei', 'sette'],
            'pt' => ['duas', 'três', 'quatro', 'cinco', 'seis', 'sete'], 'tr' => ['iki', 'üç', 'dört', 'beş', 'altı', 'yedi']];
    $DOS_M = ['ca' => 'dos', 'gl' => 'dous', 'pt' => 'dois'];   // «dos» masculino (dias): el resto de unidades son femeninas en estas lenguas
    if ($hours > 0 && $hours % 168 === 0)     { $n = intdiv($hours, 168); $u = $w; $a = $one[2]; }
    elseif ($hours > 0 && $hours % 24 === 0)  { $n = intdiv($hours, 24);  $u = $d; $a = $one[1]; }
    else                                      { $n = $hours;              $u = $h; $a = $one[0]; }
    if ($n === 1) return $lang === 'eu' ? "$u[0] $a" : ($lang === 'it' && $u === $h ? "un'ora" : "$a $u[0]");
    $num = ($n >= 2 && $n <= 7) ? ($NUM[$lang] ?? $NUM['es'])[$n - 2] : (string)$n;
    if ($n === 2 && $u === $d && isset($DOS_M[$lang])) $num = $DOS_M[$lang];
    if ($lang === 'eu') return "$num $u[1]";
    if ($lang === 'de' && $u === $d && $n >= 2) return "$num Tage";
    return "$num $u[1]";
}

/* ---- alias Ghost ----------------------------------------------------
 * Apellido de una figura de la ciencia, la filosofia, el arte o las letras
 * (mujeres y hombres, ya fallecidos) + guion + un pueblo o ciudad de
 * cualquier parte del mundo: Mozart-Alburquerque, Curie-Kioto...
 * ------------------------------------------------------------------ */
const DDD_NOMBRES = [
    // ciencia
    'Curie','Einstein','Newton','Darwin','Galileo','Kepler','Copérnico','Hipatia','Lovelace','Noether',
    'Franklin','Meitner','Turing','Tesla','Faraday','Maxwell','Bohr','Planck','Heisenberg','Schrödinger',
    'Dirac','Fermi','Feynman','Hawking','Pasteur','Mendel','Linneo','Humboldt','Cajal','Ochoa',
    'Herschel','Somerville','Hodgkin','Fossey','Carson','Margulis','McClintock','Rubin','Leavitt','Bassi',
    'Euler','Gauss','Hilbert','Gödel','Ramanujan','Germain','Kovalévskaya','Lavoisier','Boyle','Volta',
    // filosofía
    'Platón','Aristóteles','Sócrates','Epicuro','Séneca','Averroes','Maimónides','Spinoza','Kant','Hegel',
    'Nietzsche','Kierkegaard','Schopenhauer','Wittgenstein','Arendt','Beauvoir','Weil','Zambrano','Ortega','Unamuno',
    'Descartes','Pascal','Montaigne','Voltaire','Rousseau','Diderot','Hume','Locke','Leibniz','Bergson',
    'Camus','Sartre','Foucault','Deleuze','Benjamin','Adorno','Marx','Gramsci','Murdoch','Anscombe',
    // arte y música
    'Mozart','Bach','Beethoven','Vivaldi','Chopin','Schubert','Debussy','Ravel','Mahler','Stravinski',
    'Falla','Albéniz','Granados','Piazzolla','Ellington','Armstrong','Holiday','Fitzgerald','Simone','Callas',
    'Kahlo','Goya','Velázquez','Picasso','Dalí','Miró','Sorolla','Zurbarán','Murillo','Greco',
    'Leonardo','Miguel Ángel','Rafael','Caravaggio','Rembrandt','Vermeer','Monet','Cézanne','Gauguin','Matisse',
    'Klimt','Schiele','Kandinski','Klee','Rothko','Pollock','Hopper','Basquiat','Warhol','Haring',
    'Gentileschi','Carrington','Varo','Modersohn','Münter','Lempicka','Bourgeois','Hepworth','Kollwitz','Cassatt',
    // letras
    'Cervantes','Quevedo','Góngora','Lope','Calderón','Bécquer','Galdós','Pardo Bazán','Machado','Lorca',
    'Cernuda','Alberti','Hernández','Delibes','Martín Gaite','Matute','Laforet','Chacel','Rodoreda','Pizarnik',
    'Borges','Cortázar','Rulfo','Onetti','Bolaño','Mistral','Storni','Castellanos','Garro','Ocampo',
    'Homero','Safo','Virgilio','Ovidio','Dante','Petrarca','Boccaccio','Shakespeare','Milton','Blake',
    'Austen','Brontë','Eliot','Woolf','Dickinson','Whitman','Poe','Melville','Twain','Hemingway',
    'Tolstói','Dostoievski','Chéjov','Gógol','Ajmátova','Tsvetáieva','Kafka','Mann','Rilke','Brecht',
    'Proust','Flaubert','Balzac','Zola','Colette','Duras','Yourcenar','Sand','Baudelaire','Rimbaud',
    'Joyce','Beckett','Wilde','Yeats','Orwell','Lessing','Murasaki','Tagore','Mahfuz','Achebe',
];
const DDD_LUGARES = [
    // España
    'Alburquerque','Cádiz','Ronda','Úbeda','Trujillo','Cuéllar','Sigüenza','Frómista','Laguardia','Cudillero',
    'Ribadeo','Betanzos','Combarro','Llanes','Potes','Sos','Aínsa','Albarracín','Morella','Peñíscola',
    'Altea','Cehegín','Moguer','Carmona','Osuna','Écija','Almagro','Zafra','Pedraza','Sepúlveda',
    // Europa
    'Lisboa','Oporto','Évora','Óbidos','Sintra','Burdeos','Aviñón','Carcasona','Colmar','Amberes',
    'Brujas','Gante','Delft','Leiden','Lübeck','Bamberg','Heidelberg','Ratisbona','Innsbruck','Salzburgo',
    'Trieste','Mantua','Ferrara','Siena','Lucca','Ravena','Bérgamo','Matera','Palermo','Siracusa',
    'Dubrovnik','Kotor','Ohrid','Corfú','Nauplia','Tesalónica','Cracovia','Toruń','Tallin','Riga',
    'Vilna','Tartu','Bergen','Tromsø','Uppsala','Visby','Odense','Aarhus','Reikiavik','Galway',
    'Kilkenny','Bath','York','Durham','Edimburgo','Inverness','Lviv','Odesa','Tiflis','Ereván',
    // África y Oriente Medio
    'Tánger','Fez','Esauira','Chauen','Tombuctú','Dakar','Saint-Louis','Zanzíbar','Lamu','Asmara',
    'Adís Abeba','Lalibela','Luxor','Asuán','Alejandría','Túnez','Kairuán','Trípoli','Alepo','Damasco',
    'Beirut','Jerusalén','Acre','Petra','Bagdad','Basora','Isfahán','Shiraz','Yazd','Tabriz',
    // Asia y Oceanía
    'Samarcanda','Bujará','Jiva','Kabul','Lahore','Jaipur','Udaipur','Benarés','Pondicherry','Cochín',
    'Katmandú','Timbu','Mandalay','Luang Prabang','Hoi An','Malaca','Yogyakarta','Kioto','Nara','Kanazawa',
    'Takayama','Hakodate','Gyeongju','Lijiang','Pingyao','Suzhou','Hangzhou','Kashgar','Lhasa','Ulán Bator',
    'Hobart','Fremantle','Dunedin','Nelson','Apia','Suva','Papeete','Nukualofa','Cebú','Vigan',
    // América
    'Valparaíso','Punta Arenas','Ushuaia','Bariloche','Salta','Colonia','Paraty','Ouro Preto','Olinda','Salvador',
    'Cuzco','Arequipa','Chachapoyas','Cartagena','Mompox','Popayán','Cuenca','Loja','Sucre','Potosí',
    'Antigua','Granada','Trinidad','Cienfuegos','Oaxaca','Guanajuato','Zacatecas','Morelia','Mérida','Campeche',
    'Querétaro','Santa Fe','Taos','Savannah','Charleston','Nueva Orleans','Natchez','Galena','Sitka','Quebec',
    'Tadoussac','Lunenburg','San Juan','Ponce','Quito','Cajamarca','Vicuña','Chiloé','Tilcara','Cafayate',
];

function alias_random(): string {
    return DDD_NOMBRES[random_int(0, count(DDD_NOMBRES) - 1)] . '-' . DDD_LUGARES[random_int(0, count(DDD_LUGARES) - 1)];
}
/** Alias estable para un anonimo dentro de un hilo, sin cookie: hash(ip+hilo+secreto). No se guarda la IP. */
function alias_anon(int $story_id): array {
    global $DDD_SECRET;
    if (cfg('anon_alias_mode') === 'random') return [alias_random(), null];
    $key = substr(hash_hmac('sha256', client_ip() . '|' . $story_id, $DDD_SECRET), 0, 16);
    $n = hexdec(substr($key, 0, 8));
    $alias = DDD_NOMBRES[$n % count(DDD_NOMBRES)] . '-' . DDD_LUGARES[intdiv($n, 997) % count(DDD_LUGARES)];
    return [$alias, $key];
}
/** Alias Ghost de un registrado en un hilo: se crea la primera vez y se reutiliza. */
function alias_user(PDO $pdo, int $story_id, int $user_id): string {
    $st = $pdo->prepare("SELECT alias FROM thread_aliases WHERE story_id=? AND user_id=?");
    $st->execute([$story_id, $user_id]);
    if ($a = $st->fetchColumn()) return $a;
    $alias = alias_random();
    $pdo->prepare("INSERT IGNORE INTO thread_aliases (story_id, user_id, alias) VALUES (?,?,?)")
        ->execute([$story_id, $user_id, $alias]);
    return $alias;
}

/* ---- idioma de un texto (envios) ------------------------------------
 * Deteccion barata por palabras frecuentes y distintivas de cada idioma de la interfaz: sirve para titular + entradilla.
 * Devuelve el codigo (es, en, pt, ca, gl, eu, fr, de, it, tr) o '' si no esta claro (texto corto o empate): '' = se ve para todos. */
function lang_detect(string $text): string {
    // [palabras casi exclusivas del idioma (pesan 3), palabras frecuentes que comparte con otros (pesan 1)]
    static $W = [
        'es' => [['y','el','los','las','del','es','para','por','como','pero','también','muy','sus','más','ya','entre','lo','su','este','esta','hay','con','una'], ['de','en','un','a','no','se','al','que','la']],
        'en' => [['the','and','of','to','is','that','for','with','are','this','by','from','was','it','be','as','at','have','not','an','has','their','which'], ['a','in','on']],
        'pt' => [['não','é','uma','um','você','também','já','são','pelo','pela','mais','ao','com','isso','muito','em','dos','das'], ['o','a','os','as','de','do','da','e','que','para','como','nas','nos']],
        'ca' => [['els','les','amb','és','per','aquest','aquesta','també','molt','dels','més','però','són','ho','hi','i','seva','seu'], ['el','la','de','del','que','en','un','una','al','no','ha']],
        'gl' => [['unha','non','máis','ao','cos','polo','pola','tamén','xa','moi','coa','cando','mentres','ata'], ['de','en','un','con','o','a','os','as','e','do','da','das','dos','que','para','nas','nos']],
        'eu' => [['eta','da','du','ez','dira','ere','bere','dute','izan','zen','bat','hau','hori','egin','dago','ditu','edo','baina','zer','oso','dela','zuen','izango','arte'], []],
        'fr' => [['les','des','est','pour','dans','qui','pas','sur','une','ce','et','du','au','plus','avec','par','sont','cette','à','elle','ne'], ['le','la','de','un','que','en','il','se','on']],
        'de' => [['der','die','das','und','ist','nicht','mit','für','ein','eine','den','dem','von','zu','sich','auf','auch','wird','werden','sind','im','als','bei','nach','über','hat','einer','einem'], ['es','an']],
        'it' => [['il','gli','della','nel','che','è','sono','anche','più','alla','dei','delle','essere','si','da','di','nella','sul'], ['la','le','un','una','con','del','per','in','al','lo','e','non']],
        'tr' => [['ve','bir','bu','için','ile','çok','daha','olarak','gibi','ama','var','yok','değil','olan','sonra','kadar','veya','her','göre','ise','nasıl','neden','oldu','yeni','ilk','büyük','karşı','üzerine','değil','şu','hem'], ['da','de','ne','mi','ki','o','en','ya']],
    ];
    $t = mb_strtolower($text);
    preg_match_all('/\p{L}+/u', $t, $m);
    $words = $m[0];
    if (count($words) < 6) return '';
    $cnt = array_count_values($words);
    $score = [];
    foreach ($W as $l => [$dist, $comun]) {
        $n = 0;
        foreach ($dist as $w) $n += 3 * ($cnt[$w] ?? 0);
        foreach ($comun as $w) $n += $cnt[$w] ?? 0;
        $score[$l] = $n;
    }
    arsort($score);
    $best = array_key_first($score); $vals = array_values($score);
    if ($vals[0] < 3 || $vals[0] <= $vals[1]) return '';   // poco claro o empate
    return $best;
}
/** Idioma para un envio nuevo: el de la fuente del catalogo si el dominio esta (sources.lang), si no, detectado del texto. */
/** <select name="lang"> para elegir el idioma de un envio (enviar, editar): «detectar» ('' → lang_for_story al guardar), los diez
 *  idiomas y «otro» ('??'). Nombres traducidos a la interfaz, codigos estables. $value: el actual o el detectado para proponerlo. */
function lang_select(string $value = '', string $name = 'lang'): string {
    $names = ['es' => 'Español', 'ca' => 'Catalán', 'eu' => 'Euskera', 'gl' => 'Gallego', 'en' => 'Inglés', 'fr' => 'Francés', 'de' => 'Alemán', 'it' => 'Italiano', 'pt' => 'Portugués', 'tr' => 'Turco'];
    $h = "<select name=\"" . h($name) . "\"><option value=\"\"" . ($value === '' ? ' selected' : '') . ">" . t('detectar automáticamente') . "</option>";
    foreach (array_keys(DDD_LANGS) as $c) $h .= "<option value=\"$c\"" . ($value === $c ? ' selected' : '') . ">" . h(t($names[$c])) . "</option>";
    return $h . "<option value=\"??\"" . ($value === '??' ? ' selected' : '') . ">" . t('otro idioma') . "</option></select>";
}
/** Idioma elegido en un formulario: un codigo de DDD_LANGS o '??'; cualquier otra cosa → '' (detectar). */
function lang_post(string $name = 'lang'): string { $v = post($name); return (isset(DDD_LANGS[$v]) || $v === '??') ? $v : ''; }
/** Etiqueta con el idioma de un envio en la fila de meta, solo cuando se sabe y no es el de la interfaz (asi no hace ruido). */
function lang_tag(array $s): string {
    $l = (string)($s['lang'] ?? '');
    if ($l === '' || $l === '??' || $l === lang() || !isset(DDD_LANGS[$l])) return '';
    return " · <span class=\"lang\" title=\"" . h(t('Idioma') . ': ' . DDD_LANGS[$l]) . "\">" . $l . "</span>";
}
function lang_for_story(PDO $pdo, ?string $url, string $title, ?string $content): string {
    $host = source_of($url);
    if ($host) {
        try {
            $st = $pdo->prepare("SELECT lang FROM sources WHERE lang <> '' AND SUBSTRING_INDEX(REPLACE(REPLACE(REPLACE(home, 'https://', ''), 'http://', ''), 'www.', ''), '/', 1) = ? LIMIT 1");
            $st->execute([$host]);
            if ($l = $st->fetchColumn()) return (string)$l;
        } catch (Throwable $e) {}
    }
    return lang_detect($title . ' ' . (string)$content);
}
/** Trozo SQL para las listas de envios: con filtro de idioma, fuera los de otro idioma (los sin idioma se ven). */
function stories_mylang_sql(string $alias = 's'): string {
    if (!function_exists('fuentes_idiomas')) require_once __DIR__ . '/fuentes.php';
    $ls = fuentes_idiomas();
    if (!$ls) return '';
    $in = implode(',', array_map(fn($l) => "'" . preg_replace('/[^a-z]/', '', (string)$l) . "'", $ls));
    return " AND $alias.lang IN ('', '??', $in)";
}
/** Cron: pone idioma a los envios que aun no lo tienen (los anteriores a migra-092), unos pocos por pasada. */
function lang_tick(PDO $pdo): array {
    try {
        $rows = $pdo->query("SELECT story_id, url, title, content FROM stories WHERE lang = '' ORDER BY story_id DESC LIMIT 40")->fetchAll();
    } catch (Throwable $e) { return []; }
    if (!$rows) return [];
    $n = 0; $up = $pdo->prepare("UPDATE stories SET lang = ? WHERE story_id = ?");
    foreach ($rows as $r) {
        $l = lang_for_story($pdo, $r['url'], (string)$r['title'], (string)$r['content']);
        if ($l === '') $l = '??';   // no se sabe: se marca para no volver a intentarlo (se ve para todos igual que '')
        $up->execute([$l, $r['story_id']]); $n++;
    }
    return ["idioma de envios: $n revisados"];
}

/* ---- aura -> halo --------------------------------------------------- */
function halo_style(float $aura): string {
    $max = (float)cfg('aura_max', 50);
    $t = max(0.0, min(1.0, ($aura - 5) / max(1, $max - 5)));   // 5 -> 0, 50 -> 1
    $op = 0.25 + 0.75 * $t;
    return "opacity:" . number_format($op, 2, '.', '') . ";border-width:" . (1 + (int)round(2 * $t)) . "px";
}

/* ---- iconos SVG inline (sin terceros) ---------------------------- */
function icon(string $n): string {
    $p = [
        'home'   => '<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10.5V20h13v-9.5"/>',
        'image'  => '<rect x="3.5" y="5" width="17" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m5 18 5-5 3 3 2-2 5 4"/>',
        'cand'   => '<path d="M12 20V6"/><path d="m6 12 6-6 6 6"/>',
        'new'    => '<circle cx="12" cy="12" r="8.5"/><path d="M12 8v4.5l3 2"/>',
        'radar'  => '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.5"/><path d="M12 12 18 6"/><circle cx="15.5" cy="9.2" r="1" fill="currentColor"/>',
        'art'    => '<path d="M6 3h9l4 4v14H6z"/><path d="M9 12h6M9 16h6"/>',
        'stats'  => '<path d="M4 20h16"/><path d="M7 16V10"/><path d="M12 16V5"/><path d="M17 16v-3"/>',
        'proc'   => '<path d="M3 12h4l3-7 4 14 3-7h4"/>',
        'users'  => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M15.5 4.6a3.5 3.5 0 0 1 0 6.8"/><path d="M17 13.6a6.5 6.5 0 0 1 4.5 6.4"/>',
        'msg'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'chat'   => '<path d="M4 5h11a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2H9l-4 3v-3H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z"/><path d="M19 9h1a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-1v3l-4-3h-3"/>',
        'reply'  => '<path d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1.1-3.9A8 8 0 1 1 20 12z"/>',
        'up'     => '<path d="M12 19V5"/><path d="m6 11 6-6 6 6"/>',
        'down'   => '<path d="M12 5v14"/><path d="m6 13 6 6 6-6"/>',
        'link'   => '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
        'plus'   => '<path d="M12 5v14M5 12h14"/>',
        'edit'   => '<path d="M4 20h4L18.5 9.5l-4-4L4 16z"/><path d="m12.5 7.5 4 4"/>',   // lapiz: caja «Editar envio» del hilo (05/10/2026)
        'pin'    => '<path d="M9 4h6l-1 6 3 3H7l3-3z"/><path d="M12 13v7"/>',   // chincheta: destacar noticia (migra-111); relleno via CSS cuando esta destacada
        'skin'   => '<path d="M12 3a9 9 0 0 0 0 18c1.5 0 2-1 2-2s-1-1.5-1-2.5 1-1.5 2-1.5h1.5A4.5 4.5 0 0 0 21 10.5C21 6.4 17 3 12 3z"/><circle cx="7.5" cy="11" r="1"/><circle cx="10.5" cy="7" r="1"/><circle cx="15.5" cy="7.5" r="1"/>',
        'theme'  => '<circle cx="12" cy="12" r="8.5"/><path d="M12 3.5v17"/><path d="M12 3.5a8.5 8.5 0 0 1 0 17z" fill="currentColor" stroke="none"/>',
        'lang'   => '<circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17"/><path d="M12 3.5c3 3 3 14 0 17"/><path d="M12 3.5c-3 3-3 14 0 17"/>',
        'share'  => '<circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="m8.2 10.8 7.6-4.4M8.2 13.2l7.6 4.4"/>',
        'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'news'   => '<rect x="3" y="5" width="15" height="15" rx="2"/><path d="M18 9h2a1 1 0 0 1 1 1v8a2 2 0 0 1-2 2"/><path d="M7 9h7M7 13h7M7 17h4"/>',
        'edit'   => '<path d="M4 20h4l10.5-10.5a2.1 2.1 0 0 0-3-3L5 17z"/><path d="m13.5 8.5 3 3"/>',
        'fav'    => '<path d="M6 4h12v17l-6-4.5L6 21z"/>',
        'focus'  => '<path d="M4 9V5h4M20 9V5h-4M4 15v4h4M20 15v4h-4"/><path d="M9 10h6M9 14h4"/>',   // modo sin distracciones: marco con dos lineas de texto
        'hacker' => '<rect x="3" y="4.5" width="18" height="15" rx="2"/><path d="m7 9 3 3-3 3M12.5 15h4.5"/>',   // modo hacker: terminal con >_
        'menu'   => '<path d="M4 7h16M4 12h16M4 17h16"/>',   // hamburguesa: herramientas en la barra superior (26/11/2026)
        'agg'    => '<circle cx="5" cy="6" r="1.4" fill="currentColor" stroke="none"/><path d="M9.5 6H20"/><circle cx="5" cy="12" r="1.4" fill="currentColor" stroke="none"/><path d="M9.5 12H20"/><circle cx="5" cy="18" r="1.4" fill="currentColor" stroke="none"/><path d="M9.5 18H20"/>',   // agregadores: lista de fuentes
        'tag'    => '<path d="M3 11V4h7l10 10-7 7z"/><circle cx="7.5" cy="8.5" r="1.3" fill="currentColor" stroke="none"/>',   // temas
        'comm'   => '<circle cx="12" cy="8" r="3.2"/><circle cx="5" cy="11" r="2.2"/><circle cx="19" cy="11" r="2.2"/><path d="M6.5 20a5.5 5.5 0 0 1 11 0"/><path d="M2 17.5a3.5 3.5 0 0 1 3-2.3M22 17.5a3.5 3.5 0 0 0-3-2.3"/>',   // comunidades
        'play'   => '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M10 9.2v5.6l5-2.8z" fill="currentColor" stroke="none"/>',   // canales de YouTube: pantalla con triangulo (generico, no el logotipo)
        'letter' => '<path d="M6 3h8l5 5v13H6z"/><path d="M14 3v5h5"/><path d="M9 12h7M9 16h7"/>',   // newsletter / substack: hoja con esquina doblada   // marcador: relleno via CSS cuando esta guardado
        'bell'   => '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20a2 2 0 0 0 4 0"/><path d="M12 3v2"/>',   // avisos (campanita)
        'help'   => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.4-1 1-1 1.7"/><path d="M12 17h.01"/>',   // interrogacion: «Como empezar» en el Chat (migra-122)
        'poll'   => '<path d="M5 20V10"/><path d="M12 20V4"/><path d="M19 20v-7"/><path d="M3 20h18"/>',
        'ok'     => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'mega'   => '<path d="M3 10v4h3l7 4V6l-7 4z"/><path d="M17 9a4.5 4.5 0 0 1 0 6"/><path d="M6 14v4h2"/>',   // megafono: mensaje a la comunidad en el Chat (migra-121)
        'shield' => '<path d="M12 3 5 6v5.5c0 4.3 2.9 7.2 7 8.5 4.1-1.3 7-4.2 7-8.5V6z"/><path d="m9 12 2 2 4-4"/>',   // escudo: aviso de la conversación de moderación (migra-195)
        'sun'    => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5V5M12 19v2.5M2.5 12H5M19 12h2.5M5.3 5.3l1.8 1.8M16.9 16.9l1.8 1.8M5.3 18.7l1.8-1.8M16.9 7.1l1.8-1.8"/>',   // me gusta (comentarios)
        'tear'   => '<path d="M12 3.5c3.2 4.6 6 7.8 6 11.2a6 6 0 0 1-12 0c0-3.4 2.8-6.6 6-11.2z"/>',   // no me gusta (comentarios): lagrima; relleno via CSS cuando es la tuya
        'eye'    => '<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.8"/>',   // lecturas del hilo (migra-120)
        'eyeoff' => '<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.8"/><path d="M4.5 4.5l15 15"/>',   // ojo tachado: ocultar un envío del radar y las portadas (migra-230)
        'out'    => '<path d="M14 4h6v6"/><path d="M20 4 11 13"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',   // clics de salida al medio (migra-120)
        'search' => '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.3-4.3"/>',   // lupa: buscador (/buscar, migra-085)
        'cite'   => '<path d="M9.5 6.5 6.5 12H9v5H4v-5l3-5.5z"/><path d="M19.5 6.5 16.5 12H19v5h-5v-5l3-5.5z"/>',   // comillas: citar un parrafo (multicita, 02/12/2026)
    ][$n] ?? '';
    return "<svg class=\"i\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\">$p</svg>";
}

/** Enlace «editar» de moderación junto a un envío o artículo (solo mods y admin); lleva a /editar. */
function mod_edit_link(array $s): string {
    if (!is_mod()) return '';
    return "<a class=\"modlink\" href=\"/editar?id={$s['story_id']}\" title=\"" . t('editar (moderación)') . "\">" . icon('edit') . "<span>" . t('editar') . "</span></a>";
}
/** El autor puede RETIRAR su envio (sin editarlo) fuera del plazo de edicion: mientras siga en el radar (o pendiente de moderacion)
 *  y nadie lo haya comentado. Sin limite de tiempo ni de aura: un error no deberia quedarse ahi una semana (migra-123, 08/10/2026). */
function can_retire_own_story(array $s): bool {
    $u = user();
    if (!$u || empty($s['user_id']) || (int)$s['user_id'] !== (int)$u['user_id']) return false;
    return in_array($s['status'], ['pending_mod', 'nuevas'], true) && (int)($s['comments'] ?? 0) === 0;
}
/** Enlace «editar» para el autor de un envío dentro del plazo (misma pagina /editar, campos limitados); pasado el plazo, «retirar»
 *  si aun puede (can_retire_own_story). '' si no procede. */
function own_edit_link(array $s): string {
    if (is_mod()) return '';
    if (can_edit_own_story($s)) return "<a class=\"modlink\" href=\"/editar?id={$s['story_id']}\" title=\"" . t('puedes corregirlo durante %d min', (int)cfg('story_edit_minutes', 15)) . "\">" . icon('edit') . "<span>" . t('editar') . "</span></a>";
    if (can_retire_own_story($s)) return "<a class=\"modlink\" href=\"/editar?id={$s['story_id']}\" title=\"" . t('mientras esté en el radar y nadie lo haya comentado') . "\">" . icon('edit') . "<span>" . t('retirar') . "</span></a>";
    return '';
}

/* ---- layout (estilo timeline) -------------------------------------- */
/** URL absoluta (esquema + host) de una ruta del sitio, para Open Graph y compartir. */
function abs_url(string $path): string {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $path;
}
/** Metas Open Graph: titulo, descripcion, imagen (absoluta; por defecto el icono de 512 en vigor) y url (la actual). */
function og_tags(string $title, string $descr = '', string $image = '', string $url = ''): string {
    $img = $image !== '' ? (preg_match('#^https?://#i', $image) ? $image : abs_url($image)) : abs_url(icon_src(512));
    $h  = "<meta property=\"og:site_name\" content=\"" . h(cfg('site_name', 'Deltha')) . "\"><meta property=\"og:type\" content=\"website\">";
    $h .= "<meta property=\"og:title\" content=\"" . h($title) . "\">";
    if ($descr !== '') $h .= "<meta property=\"og:description\" content=\"" . h(mb_strimwidth($descr, 0, 200, '…')) . "\">";
    $h .= "<meta property=\"og:image\" content=\"" . h($img) . "\"><meta property=\"og:url\" content=\"" . h($url ?: abs_url((string)($_SERVER['REQUEST_URI'] ?? '/'))) . "\">";
    $h .= "<meta name=\"twitter:card\" content=\"" . ($image !== '' ? 'summary_large_image' : 'summary') . "\">";
    return $h;
}
/* ---- buscadores e IA (robots) -----------------------------------------
 * Deltha no se indexa por defecto: cada pagina sale con <meta name="robots" content="noindex, nofollow, noarchive">
 * y la cabecera X-Robots-Tag equivalente. Solo se indexan las paginas escaparate (que-es, algoritmo, normas,
 * privacidad: definen DDD_INDEX) y los articulos cuyo autor lo ha pedido (stories.indexable, si config.index_articles = 1),
 * que llaman a robots_index(true) antes de page_header(). Los rastreadores de IA se vetan aparte en /robots.txt.
 * ------------------------------------------------------------------ */
function robots_index(?bool $set = null): bool {
    static $v = null;
    if ($set !== null) $v = $set;
    return $v ?? defined('DDD_INDEX');
}
function robots_meta(): string {
    $c = robots_index() ? 'index, follow, noai, noimageai' : 'noindex, nofollow, noarchive, noai, noimageai';
    if (!headers_sent()) header('X-Robots-Tag: ' . $c);
    return "<meta name=\"robots\" content=\"$c\">";
}
/** ¿Puede este articulo entrar en los buscadores? Tiene que ser articulo, estar visible, marcado por el autor y permitido en config. */
function story_indexable(array $s): bool {
    return cfg('index_articles', '1') === '1' && ($s['content_type'] ?? '') === 'article' && (int)($s['indexable'] ?? 0) === 1
        && in_array($s['status'] ?? '', ['nuevas', 'destacadas', 'archived'], true);
}
/** $head: etiquetas extra para <head> (p. ej. el meta refresh de /procesos); $doc: titulo del documento (<title>) cuando
 *  no debe ser el de la barra (las paginas fijas llevan «Sobre Deltha» en la barra y su titulo real en la pestaña del navegador). */
/** <meta refresh> a la misma URL con auto=1, para que la analitica no cuente las recargas automaticas como paginas vistas (ana_hit) */
/** La propia pagina con auto=1: la recarga automatica no cuenta como visita nueva en la analitica. */
function refresh_url(): string {
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
    parse_str((string)(parse_url($uri, PHP_URL_QUERY) ?? ''), $q);
    $q['auto'] = '1';
    return $path . '?' . http_build_query($q);
}
function refresh_meta(int $seconds): string {
    return '<meta http-equiv="refresh" content="' . $seconds . ';url=' . h(refresh_url()) . '">';
}
/** Miga delante del titulo de la cabecera: «Originales › Hilo», con la primera parte enlazada para volver atras. La fija la pagina antes
 *  de page_header() (hoy, el hilo de un original). */
$DDD_CRUMB = null;
function page_crumb(string $href, string $label): void { global $DDD_CRUMB; $DDD_CRUMB = [$href, $label]; }
/** Aviso a la comunidad (13/10/2026, admin → Avisos): un texto de hasta 150 palabras que, mientras este activado, sustituye a todos los
 *  avisos grises de cabecera (<p class="notice">) de las paginas publicas. Se hace al vuelo: page_header() abre un buffer y
 *  page_footer() cambia los notice por el aviso antes de enviar (salvo los <p class="notice keep">, que llevan una accion y se quedan
 *  debajo del aviso). Admin y moderacion quedan fuera. Vacio = no hay aviso activo. */
function aviso_comunidad(): string {
    static $h = null;
    if ($h !== null) return $h;
    $txt = trim((string)cfg('aviso_txt', ''));
    if ((string)cfg('aviso_on', '0') !== '1' || $txt === '') return $h = '';
    // (17/10/2026) se puede cerrar con la × (pedido por Kosako): cookie ddd_av con la huella del texto, un año; si el aviso cambia, vuelve a salir
    if (($_COOKIE[DDD_AVISO_COOKIE] ?? '') === aviso_clave($txt)) return $h = '';
    $html = saltos(h($txt));
    $html = preg_replace('~(https?://[^\s<]+)~u', '<a href="$1" rel="noopener">$1</a>', $html);   // enlaces sueltos, pinchables
    return $h = "<p class=\"notice aviso\"><a class=\"x\" href=\"/cerrar-aviso?k=" . aviso_clave($txt) . "\" rel=\"nofollow\" title=\"" . h(t('cerrar este aviso')) . "\" aria-label=\"" . h(t('cerrar este aviso')) . "\">×</a>$html</p>";
}
const DDD_AVISO_COOKIE = 'ddd_av';
/** Huella corta del texto del aviso: es lo que guarda la cookie de «ya lo he cerrado» y lo que comprueba /cerrar-aviso. */
function aviso_clave(string $txt): string { return substr(sha1($txt), 0, 12); }

/* ---- Avisos de ayuda (migra-181, 07/11/2026): los <p class="notice ayuda" data-k="clave"> que explican cada pagina se pueden cerrar con
 *      una × (uno a uno) y apagar o encender todos desde el perfil. Con cuenta: users.help_hidden ('' = todos se ven, '*' = ninguno,
 *      si no claves cerradas separadas por comas); sin cuenta: cookie ddd_ayuda con lo mismo. page_footer() es quien pone la × y quita
 *      los cerrados, sobre el buffer de la pagina. ---- */
const DDD_AYUDA_COOKIE = 'ddd_ayuda';
/** Lo guardado: '*' o lista de claves. */
function ayuda_ocultos(): array {
    static $c = null; global $pdo;
    if ($c !== null) return $c;
    $u = user(); $v = '';
    if ($u) {
        try { $st = $pdo->prepare("SELECT help_hidden FROM users WHERE user_id = ?"); $st->execute([(int)$u['user_id']]); $v = (string)$st->fetchColumn(); } catch (Throwable $e) { /* migra-181 sin aplicar */ }
    } else $v = (string)($_COOKIE[DDD_AYUDA_COOKIE] ?? '');
    return $c = ($v === '*') ? ['*'] : array_values(array_filter(array_map('trim', explode(',', $v)), fn($k) => $k !== ''));
}
function ayuda_apagada(): bool { return ayuda_ocultos() === ['*']; }
function ayuda_visible(string $k): bool { $o = ayuda_ocultos(); return $o !== ['*'] && !in_array($k, $o, true); }
/** Guarda '' / '*' / lista. */
function ayuda_guardar(array $lista): void {
    global $pdo;
    $v = $lista === ['*'] ? '*' : implode(',', array_slice(array_unique($lista), 0, 80));
    if ($u = user()) { try { $pdo->prepare("UPDATE users SET help_hidden = ? WHERE user_id = ?")->execute([$v, (int)$u['user_id']]); } catch (Throwable $e) {} }
    else pref_cookie(DDD_AYUDA_COOKIE, $v);
}
/** Cierra un aviso (la ×). */
function ayuda_cerrar(string $k): void {
    if (!preg_match('/^[a-z0-9-]{1,40}$/', $k)) return;
    $o = ayuda_ocultos(); if ($o === ['*'] || in_array($k, $o, true)) return;
    $o[] = $k; ayuda_guardar($o);
}
/** Pone la × y quita los cerrados en el HTML de la pagina (page_footer). */
function ayuda_filtrar(string $html): string {
    if (!str_contains($html, 'class="notice ayuda')) return $html;
    $x = h(t('cerrar este aviso'));
    return preg_replace_callback('~<p class="notice ayuda(?: [^"]*)?" data-k="([a-z0-9-]+)"[^>]*>.*?</p>~su', function ($m) use ($x) {
        if (!ayuda_visible($m[1])) return '';
        $pos = strpos($m[0], '>') + 1;
        return substr($m[0], 0, $pos) . "<a class=\"x\" href=\"/cerrar-aviso?a=" . $m[1] . "\" rel=\"nofollow\" title=\"$x\" aria-label=\"$x\">×</a>" . substr($m[0], $pos);
    }, $html);
}
function page_header(string $title, string $tab = '', string $head = '', string $doc = ''): void {
    global $DDD_TAB; $DDD_TAB = $tab;
    $robots = robots_meta();   // antes del primer echo: tambien manda la cabecera X-Robots-Tag
    ana_hit();                 // analitica propia: una fila por pagina vista (GET, sin bots, sin admin)
    $u = user();
    require_once __DIR__ . '/template.php';
    $tp = tpl_dentro();   // template encendido: esta página va vestida de él (su cabecera en vez de la de la skin; 01/01/2027)
    $GLOBALS['DDD_MENU_LAY'] = $tp !== '' ? null : menu_layout();   // null = camino de siempre
    $GLOBALS['DDD_MENU_TOP'] = $GLOBALS['DDD_MENU_LAY'] !== null && ($GLOBALS['DDD_MENU_LAY']['principal'] ?? '') === 'top';
    $GLOBALS['DDD_MENU_PC'] = $GLOBALS['DDD_MENU_TOP'] && menu_top_solo_pc();   // el menú superior va solo en el ordenador, en todas las skins (03/12/2026)
    $theme = theme();   // null = sigue al sistema
    echo "<!doctype html><html lang=\"" . lang() . "\"" . ($theme ? " data-theme=\"$theme\"" : "") . " data-skin=\"" . skin() . "\" data-fam=\"" . skin_fam() . "\"" . (!empty($GLOBALS['DDD_MENU_PC']) ? ' data-menu-pc="' . menu_top_pc_desde() . '"' : (!empty($GLOBALS['DDD_MENU_TOP']) ? ' data-menu="top"' : '')) . (hacker() ? ' data-hacker="1"' : '') . (foco() ? ' data-foco="1"' : '') . ($tp !== '' ? " data-tpl=\"$tp\"" : '') . "><head><meta charset=\"utf-8\">";
    echo "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\">";
    echo "<meta name=\"color-scheme\" content=\"" . ($theme ?: 'light dark') . "\">";
    echo "<link rel=\"icon\" href=\"" . icon_src(64) . "\"><link rel=\"apple-touch-icon\" href=\"" . icon_src(180) . "\">";
    // PWA: manifiesto dinamico (lleva los iconos en vigor), color de barra y registro del service worker
    echo "<link rel=\"manifest\" href=\"/app/manifest.php\"><meta name=\"theme-color\" content=\"#ffffff\" media=\"(prefers-color-scheme: light)\"><meta name=\"theme-color\" content=\"#000000\" media=\"(prefers-color-scheme: dark)\">";
    echo "<meta name=\"apple-mobile-web-app-capable\" content=\"yes\"><meta name=\"apple-mobile-web-app-title\" content=\"" . h(cfg('site_name', 'Deltha')) . "\"><meta name=\"mobile-web-app-capable\" content=\"yes\">";
    // sin defer y lo primero: pone data-menu="top" antes de pintar nada si la ventana es de ordenador (sin JS, el diseño de siempre)
    if (!empty($GLOBALS['DDD_MENU_PC'])) echo "<script src=\"/app/menu-pc.js?v=" . DDD_CSS_VER . "\"></script>";
    echo "<script src=\"/app/register.js?v=" . DDD_CSS_VER . "\" data-v=\"" . DDD_CSS_VER . "\" defer></script>";
    echo "<script src=\"/app/tabs.js?v=" . DDD_CSS_VER . "\" defer></script>";   // encaja las pestañas de arriba en movil
    echo "<script src=\"/app/scroll.js?v=" . DDD_CSS_VER . "\" defer></script>";   // votar/guardar/comentar: vuelve al punto de scroll en que estabas; el comentario recien publicado (#cN) se centra
    echo "<script src=\"/app/foto.js?v=" . DDD_CSS_VER . "\" defer></script>";   // previsualiza la foto elegida antes de enviar (enviar, articulo, editar)
    echo "<script src=\"/app/escribir.js?v=" . DDD_CSS_VER . "\" defer></script>";   // cursor detras del «#N» y refresco del Chat que no se lleva lo escrito
    echo "<script src=\"/app/citar.js?v=" . DDD_CSS_VER . "\" defer></script>";   // multicita: «citar» un parrafo y «responder» sin recargar (02/12/2026)
    if ($u && avisos_on() && (int)cfg('notif_poll_sec', 60) > 0) echo "<script src=\"/app/avisos.js?v=" . DDD_CSS_VER . "\" data-every=\"" . (int)cfg('notif_poll_sec', 60) . "\" defer></script>";   // refresca la burbuja de avisos sin recargar
    echo "<title>" . h($doc ?: $title) . " · " . h(cfg('site_name')) . "</title>";
    echo $robots;   // noindex salvo paginas escaparate y articulos que el autor abre a buscadores
    // Open Graph: lo que enseñan los cuadros de «compartir» (Windows, WhatsApp, Telegram...). Por defecto el icono del sitio en vigor;
    // una pagina (el hilo) puede mandar los suyos en $head y entonces no se repiten.
    if (!str_contains($head, 'og:image')) $head = og_tags($doc ?: $title) . $head;
    require_once __DIR__ . '/vitrina.php';   // publicidad (migra-246): hoja y contador solo si hay algún hueco activo
    echo "<link rel=\"stylesheet\" href=\"/css/ddd.css?v=" . DDD_CSS_VER . "\">" . ($tp !== '' ? tpl_css($tp, false) : '') . vit_head() . $head . "</head><body>";
    if ($tp !== '') echo tpl_cromo($tp, $doc ?: $title, $tab);   // la cabecera del template; la de la skin, las columnas y el muelle los oculta su CSS
    require_once __DIR__ . '/lateral.php';
    if ($tp === '') echo vit_superior();   // el hueco de arriba (1200×250, o 350×350 en móvil), antes de la barra y de las columnas; con template lo pinta tpl_cromo()
    if ($GLOBALS['DDD_MENU_TOP']) menu_topbar($GLOBALS['DDD_MENU_LAY'], $tab);   // barra a todo el ancho, fuera de .cols
    echo "<div class=\"cols\">";   // escritorio: rail | shell | side (las columnas laterales van ocultas en movil)
    if (!$GLOBALS['DDD_MENU_TOP']) rail($tab);
    echo "<div class=\"shell\">";
    echo "<header class=\"top\"><a class=\"logo\" href=\"/\" aria-label=\"" . h(cfg('site_name')) . "\"><img src=\"" . logo_src('light') . "\" alt=\"\" class=\"l\"><img src=\"" . logo_src('dark') . "\" alt=\"\" class=\"d\"></a>";
    global $DDD_CRUMB;
    echo "<span class=\"ttl\">" . ($DDD_CRUMB ? "<a class=\"crumb\" href=\"" . h($DDD_CRUMB[0]) . "\">" . h($DDD_CRUMB[1]) . "</a><span class=\"crumbsep\"> › </span>" : '') . h($title) . "</span>";
    if (buscar_on()) echo "<a class=\"lupa\" href=\"/buscar\" title=\"" . t('Buscar') . "\" aria-label=\"" . t('Buscar') . "\">" . icon('search') . "</a>";   // movil y tablet; en escritorio la caja va en el rail
    if ($u) echo avisos_bell('top') . "<a class=\"me\" href=\"/perfil\" title=\"" . t('perfil') . "\">" . ($u['avatar'] ? "<span class=\"av photo mini\" style=\"background-image:url('/media/avatars/" . h($u['avatar']) . "')\"></span>" : icon('user')) . "<span>" . h($u['login']) . "</span></a>";
    else    echo "<a class=\"me\" href=\"/login\">" . icon('user') . "<span>" . t('entrar') . "</span></a>";
    echo "</header>";
    nav_tabs($tab, 'tabs-top');
    nav_fuentes($tab);
    echo "<main>";
    if (!preg_match('~/(admin|moderacion)(\.php)?$~', (string)$_SERVER['SCRIPT_NAME'])) { $GLOBALS['DDD_AVISO_OB'] = true; ob_start(); }   // buffer: avisos de ayuda (× y cerrados, migra-181) y aviso a la comunidad   // aviso a la comunidad: se sustituyen los notice en page_footer()
}
/* Dos menus: arriba el contenido (las dos portadas, el radar del que se nutren y los foros), abajo la comunidad y las
 * herramientas. href null = pestaña anunciada pero sin pagina todavia (Mensajes). */
/** Pestañas de un menu ($cls: tabs-top | rail-top | tabs-bottom | rail-bottom), ya filtradas por lo que esta encendido y por quien mira:
 *  clave => [href, rotulo, icono]. El catálogo está en menu_tabs() (lib/menu.php); aquí solo se elige la zona.
 *  Aparte de nav_tabs() para que el rail pueda pintarlas una a una en el orden del usuario (migra-213). */
function nav_tabs_def(string $cls): array {
    $tabs = [];
    foreach (menu_tabs() as $k => $t) {
        if (!in_array($cls, $t[3], true)) continue;
        $tabs[$k] = [$t[0], $cls === 'rail-top' && isset($t[4]) ? $t[4] : $t[1], $cls === 'rail-top' && $k === 'portada' ? 'home' : $t[2]];   // en la columna «Portada» lleva la casa: el periódico ya es el de Medios, que cuelga de ella (19/12/2026)   // en escritorio (rail) la pestaña anuncia tambien la ayuda; en movil sigue «Chat», que no cabe mas (07/10/2026)
    }
    return $tabs;
}
/** Una pestaña: enlace con icono, rotulo y burbuja (mensajes sin leer, hilos de foro sin leer). */
function nav_tab_a(string $k, array $def, string $tab, string $cls = ''): string {   // $cls: clase de más («sub», las portadas que cuelgan de «Portada» en la columna)
    [$href, $label, $ic] = $def;
    if ($href === null) return "<span class=\"soon\" title=\"" . t('pronto') . "\">" . icon($ic) . "<span>" . h($label) . "</span></span>";
    $n = $k === 'mensajes' ? unread_msgs() : ($k === 'foros' ? foros_sin_leer_total() : 0);   // Foros: hilos sin leer en los foros seguidos (migra-170)
    $badge = $n > 0 ? "<i class=\"badge\" title=\"" . ($k === 'foros' ? h(t('%d hilos sin leer', $n)) : '') . "\">" . ($n > 99 ? '99+' : $n) . "</i>" : '';
    // «Foros» lleva siempre a /foros, la lista (02/12/2026): antes, con algo sin leer, saltaba al foro (o al hilo) que lo tenía
    $c = trim(($k === $tab ? 'on ' : '') . $cls);
    return "<a href=\"" . h($href) . "\"" . ($c !== '' ? " class=\"$c\"" : '') . ">" . icon($ic) . "<span>" . h($label) . "</span>" . $badge . "</a>";   // la burbuja, detras del rotulo (en el rail queda a la derecha y el rotulo alineado)
}
function nav_tabs(string $tab, string $cls): void {
    $tabs = nav_tabs_def($cls);
    // pestañas de arriba: Radar va en el centro exacto en movil (v160). Lo de antes y lo de despues se envuelve en dos grupos
    // (span.g, display: contents salvo en movil) que ocupan mitades iguales; Radar lleva la clase «radar» y se destaca un poco.
    // Desde el 03/12/2026 la del centro es «Portada» (con Radar a su izquierda) y conserva la clase «radar», que es la que
    // centran y destacan las skins. Se enciende también en Medios, Substacks, Canales y Agregadores, que cuelgan de ella.
    $centro = isset($tabs['portada']) ? 'portada' : 'radar';
    if ($cls === 'tabs-top' && isset($tabs['portada']) && (isset(DDD_PORTADAS[$tab]) || $tab === 'agregadores')) $tab = 'portada';
    $keys = array_keys($tabs); $ri = $cls === 'tabs-top' ? array_search($centro, $keys, true) : false;
    $ctr = $ri !== false && $ri > 0 && $ri < count($keys) - 1;
    echo "<nav class=\"$cls" . ($ctr ? ' ctr' : '') . "\">" . ($ctr ? '<span class="g l">' : '');
    foreach ($tabs as $k => $def) {
        [$href, $label, $ic] = $def;
        if ($ctr && $k === $centro) { echo "</span><a class=\"radar" . ($k === $tab ? ' on' : '') . "\" href=\"" . h($href) . "\">" . icon($ic) . "<span>" . h($label) . "</span></a><span class=\"g r\">"; continue; }
        echo nav_tab_a($k, $def, $tab);
    }
    echo ($ctr ? '</span>' : '') . "</nav>";
}
/** Franja bajo las pestañas, solo cuando no hay rail (movil y tablet, < 1100 px): lo que en escritorio esta en el rail y en la columna
 *  derecha — Mis fuentes y Todas las fuentes (08/10/2026; antes una entrada por tipo), Temas y Comunidades — con icono y rotulo como el muelle de abajo. */
function nav_fuentes(string $tab): void {
    global $pdo; require_once __DIR__ . '/fuentes.php';
    $tabs = [];
    if (fuentes_on() && fuentes_tipos($pdo)) { $tabs['misfuentes'] = [mis_fuentes_url(), mis_fuentes_label(), 'news']; $tabs['fuentes'] = ['/fuentes', t('Todas las fuentes'), 'agg']; }
    $tabs['temas'] = ['/temas', t('Temas'), 'tag'];
    $tabs['comunidades'] = ['/comunidades', t('Comunidades'), 'comm'];
    echo "<nav class=\"tabs-fuentes\">";
    foreach ($tabs as $k => [$href, $label, $ic]) echo "<a href=\"" . h($href) . "\" title=\"" . h($label) . "\"" . ($k === $tab ? ' class="on"' : '') . ">" . icon($ic) . "<span>" . h($label) . "</span></a>";   // icono y rotulo debajo (v159); «Mis canales» y «Mis agregadores» solo salen si estan encendidos en admin > Config
    echo "</nav>";
}
/** Mensajes privados sin leer del usuario actual (una consulta por pagina, cacheada) */
function unread_msgs(): int {
    static $n = null; global $pdo;
    if ($n !== null) return $n;
    $n = 0;
    if (user() && (string)cfg('msg_enabled', '1') === '1') {
        try { $st = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE to_id = ? AND read_at IS NULL"); $st->execute([user()['user_id']]); $n = (int)$st->fetchColumn(); }
        catch (Throwable $e) { /* tabla aun sin crear */ }
    }
    return $n;
}
function footer_links(): string {
    $h  = "<a href=\"/que-es\">" . t('¿Qué es Deltha?') . "</a> · <a href=\"/empezar\">" . t('Cómo empezar') . "</a> · <a href=\"https://contralgoritmia.com/\" rel=\"noopener\">" . t('Manifiesto contralgorítmico') . "</a> · <a href=\"/privacidad\">" . t('Privacidad y contacto') . "</a> · <a href=\"/cookies\">" . t('Cookies y JavaScript') . "</a> · <a href=\"/normas\">" . t('Normas de uso') . "</a> · <a href=\"/algoritmo\">" . t('Cómo funciona el δ') . "</a> · <a href=\"/comunidades\">" . t('Comunidades') . "</a>";
    // fuentes externas pintadas con Deltha: el catalogo entero (/fuentes, «Todas las fuentes»; antes un enlace por tipo)
    global $pdo; require_once __DIR__ . '/fuentes.php';
    if (fuentes_on() && fuentes_tipos($pdo)) $h .= " · <a href=\"/fuentes\">" . t('Todas las fuentes') . "</a>";
    $h .= " · <a href=\"/rss?portada=" . portada_actual() . "\" type=\"application/rss+xml\">RSS</a>";   // el feed de la portada que se esta viendo (o la ultima elegida)
    // Deltha en Bluesky y en Telegram (21/12/2026, pedido por Angel): junto al RSS, que es lo mismo por otro camino. Solo salen si esa
    // difusion esta encendida (bluesky_on / telegram_on / x_on), y la direccion se saca de lo ya configurado: el handle de [bluesky] de
    // config.ini y el canal de telegram_chat. Sin recursos de terceros: son enlaces de texto.
    $bh = ltrim(trim((string)($GLOBALS['ini']['bluesky']['handle'] ?? '')), '@');
    if (cfg('bluesky_on', '0') === '1' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $bh)) $h .= " · <a href=\"https://bsky.app/profile/" . h($bh) . "\" rel=\"me noopener\" title=\"" . h(t('Sigue a Deltha en %s', 'Bluesky')) . "\">Bluesky</a>";
    $tc = trim((string)cfg('telegram_chat', ''));
    if (cfg('telegram_on', '0') === '1' && preg_match('/^@[A-Za-z0-9_]{5,}$/', $tc)) $h .= " · <a href=\"https://t.me/" . h(substr($tc, 1)) . "\" rel=\"me noopener\" title=\"" . h(t('Sigue a Deltha en %s', 'Telegram')) . "\">Telegram</a>";
    $xc = ltrim(trim((string)cfg('x_cuenta', '')), '@');   // X (migra-238): la cuenta va en config; sale con x_on = 1, como las otras dos
    if (cfg('x_on', '0') === '1' && preg_match('/^[A-Za-z0-9_]{1,15}$/', $xc)) $h .= " · <a href=\"https://x.com/" . h($xc) . "\" rel=\"me noopener\" title=\"" . h(t('Sigue a Deltha en %s', 'X')) . "\">X</a>";
    $h .= " · " . t('Sin cookies para quien no inicia sesión (salvo las de skin, tema, idioma y portada, si los eliges) · sin rastreo · sin algoritmo oculto');
    // «moderación» y «admin» ya no van en el pie (27/11/2026): son piezas del menú, o van en /perfil en las skins sin menús
    return $h;
}
function page_footer(): void {
    if (!empty($GLOBALS['DDD_AVISO_OB'])) {   // buffer de la pagina: avisos de ayuda (migra-181) y aviso a la comunidad (aviso_comunidad)
        $GLOBALS['DDD_AVISO_OB'] = false;
        $cuerpo = ayuda_filtrar((string)ob_get_clean());   // avisos de ayuda: × y fuera los cerrados
        if (aviso_comunidad() !== '') {   // aviso a la comunidad: cada <p class="notice"> de la pagina pasa a ser el aviso
            // los <p class="notice keep"> no se tocan: llevan una accion (el «Escribe el tuyo» de /foros se perdia mientras habia aviso, 16/10/2026)
            $re = '~<p class="notice(?![^"]*\\b(?:keep|aviso)\\b)(?: [^"]*)?"[^>]*>.*?</p>~su';   // tampoco el propio aviso ya insertado; [^>]* por el data-k de los de ayuda
            $cuerpo = preg_replace($re, aviso_comunidad(), $cuerpo, 1, $n);   // el primero pasa a ser el aviso…
            if (!$n) $cuerpo = aviso_comunidad() . $cuerpo;   // pagina sin aviso gris (o solo con keep): el aviso va arriba del todo
            else $cuerpo = preg_replace($re, '', $cuerpo);   // …y los demas se quitan: /usuarios y /mis-fuentes llevan dos y salia duplicado (16/10/2026)
        }
        echo $cuerpo;
    }
    echo "</main>";
    if (!empty($GLOBALS['DDD_SKINPROP_FORM'])) echo $GLOBALS['DDD_SKINPROP_FORM'];   // formulario de «ver con mi/su plantilla» (skin_propio_link)
    echo "<a class=\"fab\" href=\"/enviar\" aria-label=\"" . t('Enviar') . "\">" . icon('plus') . "</a>";
    $menuTop = !empty($GLOBALS['DDD_MENU_TOP']);
    // pie en flujo (movil): al final de cada pagina. Con reparto propio (skin), el pie es .sitefoot
    $menuPc = !empty($GLOBALS['DDD_MENU_PC']);   // skin clásica con menú superior: van los dos pies y el muelle, y el CSS enseña los que tocan
    if (!$menuTop || $menuPc) {
        echo "<footer class=\"inflow\"><a class=\"ctr\" href=\"https://contralgoritmia.com/\" rel=\"noopener\" title=\"" . t('Manifiesto contralgorítmico') . "\"><img src=\"/img/contralgoritmia.png\" alt=\"" . t('Sello contralgorítmico') . "\"></a>";
        // moderación, admin y salir también aquí (03/12/2026): en escritorio van al pie de la columna izquierda o en el menú de
        // la cuenta, y en móvil no sale ninguno de los dos. Con menús propios se pide igual ($siempre): la barra es solo de PC.
        echo "<p>" . footer_links() . menu_barra_links(true) . "</p></footer>";
    }
    echo "</div>";
    side();
    echo "</div>";   // .cols
    if ($menuTop) menu_sitefoot((array)$GLOBALS['DDD_MENU_LAY']);
    if (!$menuTop || $menuPc) {
        // muelle fijo (PC: enlaces + iconos; movil: solo iconos)
        echo "<div class=\"dock\">";
        nav_tabs(current_tab(), 'tabs-bottom');
        $ml = menu_barra_links(true);   // entre el móvil y la columna (tablet, portátil estrecho) el pie que se ve es este
        echo "<footer class=\"docked\"><p>" . footer_links() . ($ml !== '' ? "<span class=\"solo-sin-rail\">$ml</span>" : '') . "</p></footer></div>";
    }
    if (youtube_embed_on()) echo "<script src=\"/app/video.js?v=" . DDD_CSS_VER . "\" defer></script>";   // videos de YouTube: al pulsar la miniatura, el reproductor en su sitio; sin JS el enlace abre YouTube
    if (ext_blank()) echo "<script src=\"/app/fuera.js?v=" . DDD_CSS_VER . "\" defer></script>";   // enlaces que salen de Deltha, en una pestaña nueva: solo a quien lo marca en su perfil (migra-229)
    echo "<script src=\"/app/share.js?v=" . DDD_CSS_VER . "\" defer></script>";   // «compartir»: copia el enlace (o abre el menu nativo); sin JS el enlace lleva al hilo
    if (!empty($GLOBALS['DDD_MENU_TOP'])) echo "<script src=\"/app/menus.js?v=" . DDD_CSS_VER . "\" defer></script>";   // los desplegables de la barra se cierran al pulsar fuera (26/11/2026)
    echo "</body></html>";
}
function current_tab(): string { global $DDD_TAB; return $DDD_TAB ?? ''; }
/** Buscador interno (/buscar): lupa en la cabecera y caja en el rail. config.search_enabled (migra-085). */
function buscar_on(): bool { return (string)cfg('search_enabled', '1') === '1'; }
