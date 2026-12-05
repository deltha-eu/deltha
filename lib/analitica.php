<?php
/**
 * lib/analitica.php — analitica propia, sin cookies, sin JS y sin terceros.
 *
 * Cada pagina que pasa por page_header() (GET, no admin, no bots) deja una fila en hits con la huella
 * del dia (la misma de presence: HMAC de ip+navegador+dia, truncado; nunca la IP). Con eso:
 *   visitantes = huellas distintas (por dia; el mes y el año suman los dias, porque la huella cambia a diario),
 *   sesiones   = paginas marcadas new_session (primera tras analytics_session_minutes sin actividad),
 *   paginas    = filas.
 * ana_tick() (cron) cierra cada dia en ana_daily y borra el detalle de mas de analytics_keep_days dias.
 * /analitica (registrados) muestra ayer / mes / año desde ana_daily; admin -> Analitica, el detalle en vivo desde hits.
 */
declare(strict_types=1);

function ana_on(): bool { return (string)cfg('analytics_enabled', '1') === '1'; }
/** ¿Ve la analitica completa en /analitica (por fechas, paginas, procedencia, paises…, salidas por visitante y uso de las relacionadas)?
 *  El admin siempre; un registrado, con aura por encima de config.analytics_full_aura (50; 0 = solo el admin). El resto de registrados
 *  ve la version limitada. Decision de Angel del 13/11/2026 (antes: completa desde 10). */
function ana_full(): bool {
    if (is_admin()) return true;
    $u = user(); $min = (float)cfg('analytics_full_aura', 50);
    return $u && $min > 0 && (float)($u['aura'] ?? 0) > $min;
}
/** ¿Ve la version limitada (ademas de las cifras cerradas y la actividad, «Ahora» y «Hoy»)? Desde config.analytics_live_aura (10, el
 *  limite de aura que la analitica tenia de siempre; 0 = nadie salvo quien ve la completa). Por debajo, solo las cifras cerradas:
 *  para todo el mundo esta /estadisticas. */
function ana_live(): bool {
    if (ana_full()) return true;
    $u = user(); $min = (float)cfg('analytics_live_aura', 10);
    return $u && $min > 0 && (float)($u['aura'] ?? 0) >= $min;
}

/** Registrar la pagina actual. Se llama desde page_header(); nunca rompe la pagina. */
function ana_hit(): void {
    global $pdo, $DDD_SECRET;
    static $done = false;
    if ($done || PHP_SAPI === 'cli' || !ana_on()) return;
    $done = true;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return;
    // peticiones del propio servidor (agentes, cron, comprobaciones) no son lecturas (07/11/2026)
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip !== '' && in_array($ip, [(string)($_SERVER['SERVER_ADDR'] ?? ''), '127.0.0.1', '::1'], true)) return;
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '' || preg_match('~bot|crawl|spider|slurp|fetch|monitor|curl|wget|python|headless|lighthouse|preview~i', $ua)) return;
    if (($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? '') !== '') return;   // prefetch/prerender: no es una lectura
    if (($_GET['auto'] ?? '') === '1') return;   // recarga automatica (meta refresh del chat y de procesos, refresh_meta()): no es una lectura nueva
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
    if (preg_match('~^/(admin|moderacion|api/|app/|css/|img/|media/|ir(-fuente)?(\.php)?$)~', $path)) return;   // /ir (salida al medio) no es una pagina vista: se cuenta aparte (clicks_daily, migra-144/145)
    parse_str((string)(parse_url($uri, PHP_URL_QUERY) ?? ''), $q);
    $keep = [];
    foreach (['id', 'c', 't', 'portada', 'k', 'u', 'p'] as $k) if (isset($q[$k]) && is_scalar($q[$k]) && (string)$q[$k] !== '') $keep[$k] = (string)$q[$k];
    if ($keep) $path .= '?' . http_build_query($keep);
    $path = mb_substr($path, 0, 190);

    $fp = substr(hash_hmac('sha256', client_ip() . '|' . $ua . '|' . date('Y-m-d'), $DDD_SECRET), 0, 16);
    $ref = '';
    $rh = strtolower((string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST));
    $own = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    // el propio sitio por su IP, localhost o la direccion del servidor tambien es «interno»: la IP del droplet salia en «Procedencia» (07/11/2026)
    $interno = [$own, "www.$own", (string)($_SERVER['SERVER_ADDR'] ?? ''), (string)($_SERVER['SERVER_NAME'] ?? ''), '127.0.0.1', 'localhost'];
    if ($rh !== '' && !in_array($rh, $interno, true) && "www.$rh" !== $own && !preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $rh)) $ref = mb_substr(preg_replace('/^www\./', '', $rh), 0, 120);
    $device = preg_match('~iPad|Tablet|Silk|Kindle|PlayBook~i', $ua) ? 'tablet' : (preg_match('~Mobi|Android|iPhone|IEMobile|Opera Mini~i', $ua) ? 'mobile' : 'desktop');
    $country = strtoupper(substr((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''), 0, 2));
    if (!preg_match('/^[A-Z]{2}$/', $country)) $country = '';
    $lang = strtolower(substr(trim(explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''))[0]), 0, 2));
    if (!preg_match('/^[a-z]{2}$/', $lang)) $lang = '';
    $gap = max(1, (int)cfg('analytics_session_minutes', 30));
    try {
        $st = $pdo->prepare("SELECT 1 FROM hits WHERE fp = ? AND ts >= NOW() - INTERVAL $gap MINUTE LIMIT 1");
        $st->execute([$fp]);
        $new = $st->fetchColumn() ? 0 : 1;
        $pdo->prepare("INSERT INTO hits (ts, fp, logged, new_session, path, ref_host, device, country, lang) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$fp, user() ? 1 : 0, $new, $path, $ref, $device, $country, $lang]);
    } catch (Throwable $e) { /* tabla aun sin crear: no romper la pagina */ }
}

/** ¿Tiene ana_daily la columna active_users (migra-226)? Una consulta por petición. */
function ana_activos_on(PDO $pdo): bool {
    static $on = null;
    if ($on !== null) return $on;
    try { $pdo->query("SELECT active_users FROM ana_daily LIMIT 1"); $on = true; } catch (Throwable $e) { $on = false; }
    return $on;
}

/** Totales de un dia calculados desde hits. active_users (migra-226) = «usuarios activos»: huellas distintas que vieron alguna página
 *  con la sesión iniciada. La analítica no sabe qué usuario es cada una: quien entra desde dos aparatos cuenta dos veces. */
function ana_day_from_hits(PDO $pdo, string $day): array {
    $st = $pdo->prepare("SELECT COUNT(DISTINCT fp) visitors, COALESCE(SUM(new_session),0) sessions, COUNT(*) pageviews, COALESCE(SUM(logged),0) logged,
                                COUNT(DISTINCT CASE WHEN logged = 1 THEN fp END) active_users
                         FROM hits WHERE ts >= ? AND ts < ? + INTERVAL 1 DAY");
    $st->execute([$day, $day]);
    return array_map('intval', $st->fetch());
}

/** Cron (cada minuto): cierra en ana_daily los dias completos que falten y poda el detalle viejo. Idempotente. */
function ana_tick(PDO $pdo): array {
    $out = [];
    try {
        $first = $pdo->query("SELECT DATE(MIN(ts)) FROM hits")->fetchColumn();
        if (!$first) return $out;
        $last = $pdo->query("SELECT MAX(day) FROM ana_daily")->fetchColumn();
        $day = $last ? date('Y-m-d', strtotime("$last +1 day")) : $first;
        $yesterday = date('Y-m-d', strtotime('yesterday'));
        $n = 0;
        while ($day <= $yesterday && $n < 400) {
            $d = ana_day_from_hits($pdo, $day);
            $pdo->prepare("INSERT INTO ana_daily (day, visitors, sessions, pageviews, logged) VALUES (?,?,?,?,?)
                           ON DUPLICATE KEY UPDATE visitors = VALUES(visitors), sessions = VALUES(sessions), pageviews = VALUES(pageviews), logged = VALUES(logged)")
                ->execute([$day, $d['visitors'], $d['sessions'], $d['pageviews'], $d['logged']]);
            if (ana_activos_on($pdo)) $pdo->prepare("UPDATE ana_daily SET active_users = ? WHERE day = ?")->execute([$d['active_users'], $day]);   // migra-226; aparte, para que cerrar el día no dependa de ella
            $out[] = "analitica: $day cerrado ({$d['visitors']} visitantes, {$d['sessions']} sesiones, {$d['pageviews']} paginas)";
            $day = date('Y-m-d', strtotime("$day +1 day")); $n++;
        }
        if ((int)date('i') === 7) {   // una vez por hora: podar el detalle
            $keep = max(7, (int)cfg('analytics_keep_days', 90));
            $del = $pdo->exec("DELETE FROM hits WHERE ts < CURDATE() - INTERVAL $keep DAY LIMIT 20000");
            if ($del) $out[] = "analitica: $del paginas vistas de mas de $keep dias borradas";
        }
    } catch (Throwable $e) { $out[] = 'analitica: ERROR ' . $e->getMessage(); }
    return $out;
}

/** Primer dia que cuenta (config analytics_since, '2026-10-06': el dia que Deltha se abrio al publico; '' = todo). Lo anterior era la beta
 *  cerrada y no se enseña en ninguna cifra, ni en /analitica ni en la analitica completa; los datos siguen en ana_daily/hits. 17/10/2026. */
function ana_since(): string {
    $d = (string)cfg('analytics_since', '2026-10-06');
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
}
/** Sumas de ana_daily entre dos fechas (incluidas), nunca antes de ana_since() */
function ana_sum(PDO $pdo, string $from, string $to): array {
    if (($since = ana_since()) !== '' && $from < $since) $from = $since;
    $st = $pdo->prepare("SELECT COALESCE(SUM(visitors),0) visitors, COALESCE(SUM(sessions),0) sessions, COALESCE(SUM(pageviews),0) pageviews, COALESCE(SUM(logged),0) logged, COUNT(*) days FROM ana_daily WHERE day BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    return array_map('intval', $st->fetch());
}
