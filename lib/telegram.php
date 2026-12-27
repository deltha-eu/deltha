<?php
/** lib/telegram.php — Deltha publica en su canal de Telegram lo que llega a portada (migra-237, 21/12/2026, pedido por Ángel).
 *
 *  Mismo patrón que Bluesky (lib/bluesky.php, de donde toma los ayudantes de texto): el ciclo apunta en `telegram_posts` lo que
 *  sube a portada (telegram_encolar, tras el commit de run_cycle) y el cron (scripts/promocionar.php) llama a telegram_tick(), que
 *  lo manda al canal con el bot propio de Deltha: la foto con el titular enlazado al hilo, la entradilla y el medio. Sin foto, un
 *  mensaje de texto. Reintenta (telegram_max_tries) y deja lo que lleve más de telegram_max_hours esperando.
 *
 *  El token del bot (lo da @BotFather) va fuera del repo y de la base de datos: sección [telegram] de /etc/deltha/config.ini (token)
 *  o, si no está, la variable de entorno TELEGRAM_BOT_TOKEN. El canal va en config (telegram_chat, p. ej. @deltha_eu) y el bot
 *  tiene que ser administrador del canal con permiso para publicar mensajes. */
declare(strict_types=1);
require_once __DIR__ . '/bluesky.php';   // bsky_recorta(), bsky_plano(), bsky_sitio()

const TG_MAX_CAPTION = 1024;   // tope de Telegram para el pie de una foto
const TG_MAX_TEXT    = 4096;   // y para un mensaje de texto

function tg_cred(): array {
    $b = $GLOBALS['ini']['telegram'] ?? [];
    return [
        'token' => trim((string)($b['token'] ?? (getenv('TELEGRAM_BOT_TOKEN') ?: ''))),
        'api'   => rtrim(trim((string)($b['api'] ?? '')) ?: 'https://api.telegram.org', '/'),   // solo se cambia para pruebas
    ];
}
function tg_chat(): string { return trim((string)cfg('telegram_chat', '')); }
function tg_configurado(): bool { return tg_cred()['token'] !== '' && tg_chat() !== ''; }
function tg_on(): bool { return cfg('telegram_on', '0') === '1' && tg_configurado(); }

/** Una llamada a la Bot API. $params admite un CURLFile (la foto). Devuelve la respuesta decodificada (['ok' => bool, …]);
 *  si no hubo respuesta, ['ok' => false, 'description' => motivo]. El token no sale nunca en los mensajes de error. */
function tg_api(string $metodo, array $params = []): array {
    $c = tg_cred();
    $ch = curl_init($c['api'] . '/bot' . $c['token'] . '/' . $metodo);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $params, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => max(5, (int)cfg('telegram_timeout', 20)), CURLOPT_USERAGENT => 'Deltha/1.0 (+https://deltha.eu)',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) return ['ok' => false, 'error_code' => 0, 'description' => str_replace($c['token'], '…', $err ?: 'sin respuesta')];
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) return ['ok' => false, 'error_code' => $code, 'description' => "HTTP $code"];
    return $j;
}
function tg_error(array $r): string {
    $m = 'Telegram ' . (int)($r['error_code'] ?? 0) . ': ' . (string)($r['description'] ?? 'error');
    if (!empty($r['parameters']['retry_after'])) $m .= ' (reintentar en ' . (int)$r['parameters']['retry_after'] . ' s)';
    return $m;
}
function tg_h(string $t): string { return htmlspecialchars($t, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** Lo que se va a mandar de un envío: ['html' (texto con las marcas de Telegram), 'image' (ruta del fichero o null), 'uri']. */
function tg_componer(array $st): array {
    $titulo = bsky_recorta(trim(titulo_plano((string)$st['title'])), 250);
    $medio  = trim((string)($st['source'] ?? ''));
    $hilo   = bsky_sitio() . '/hilo/' . (int)$st['story_id'];
    $alMedio = cfg('telegram_link', 'hilo') === 'medio' && preg_match('~^https?://~i', (string)($st['url'] ?? ''));
    $uri = $alMedio ? url_con_utm((string)$st['url']) : $hilo;
    $n = max(0, (int)cfg('telegram_lead', 280));
    $lead = $n > 0 ? bsky_recorta(bsky_plano($st['content'] ?? ''), $n) : '';
    $html = '<b><a href="' . htmlspecialchars($uri, ENT_QUOTES, 'UTF-8') . '">' . tg_h($titulo) . '</a></b>';
    if ($lead !== '') $html .= "\n\n" . tg_h($lead);
    $pie = [];
    if ($medio !== '') $pie[] = tg_h($medio);
    if ($alMedio) $pie[] = '<a href="' . htmlspecialchars($hilo, ENT_QUOTES, 'UTF-8') . '">' . tg_h(t('comentarios')) . '</a>';   // con la tarjeta al medio, el hilo va aparte
    if ($pie) $html .= "\n\n" . implode(' · ', $pie);
    $img = !empty($st['image']) ? DDD_MEDIA_DIR . '/' . basename((string)$st['image']) : null;
    return ['html' => $html, 'image' => $img && is_file($img) && filesize($img) < 9500000 ? $img : null, 'uri' => $uri];
}
/** Manda un envío al canal. Devuelve ['message_id', 'url' (enlace al mensaje si el canal es público)]. Lanza RuntimeException si falla.
 *  Si Telegram rechaza la foto (formato, tamaño), lo manda como texto. */
function tg_publicar(array $st): array {
    $p = tg_componer($st);
    $chat = tg_chat();
    $r = null;
    if ($p['image']) {
        $r = tg_api('sendPhoto', ['chat_id' => $chat, 'photo' => new CURLFile($p['image'], 'image/jpeg', 'foto.jpg'), 'caption' => $p['html'], 'parse_mode' => 'HTML']);
        if (empty($r['ok']) && (int)($r['error_code'] ?? 0) === 400 && stripos((string)($r['description'] ?? ''), 'photo') !== false) $r = null;   // la foto no vale: como texto
    }
    if ($r === null) $r = tg_api('sendMessage', ['chat_id' => $chat, 'text' => $p['html'], 'parse_mode' => 'HTML']);
    if (empty($r['ok'])) throw new RuntimeException(tg_error($r));
    $mid = (int)($r['result']['message_id'] ?? 0);
    return ['message_id' => $mid, 'url' => str_starts_with($chat, '@') ? 'https://t.me/' . substr($chat, 1) . '/' . $mid : ''];
}

/** Portadas que se mandan a Telegram (config telegram_portadas, lista separada por comas; vacía = todas). */
function telegram_portada_ok(?string $portada): bool {
    $l = array_filter(array_map('trim', explode(',', strtolower((string)cfg('telegram_portadas', '')))));
    return !$l || in_array(strtolower((string)$portada), $l, true);
}
/** El ciclo acaba de subir este envío a portada: queda pendiente de mandar. No hace red ni rompe nunca el ciclo. */
function telegram_encolar(PDO $pdo, int $storyId, ?string $portada): void {
    if (!tg_on() || !telegram_portada_ok($portada)) return;
    try { $pdo->prepare("INSERT IGNORE INTO telegram_posts (story_id) VALUES (?)")->execute([$storyId]); } catch (Throwable $e) {}
}
/** Pasada del cron: manda los pendientes (telegram_per_tick como mucho). Devuelve las líneas del registro. */
function telegram_tick(PDO $pdo): array {
    if (!tg_on()) return [];
    $log = [];
    $max = max(1, (int)cfg('telegram_max_tries', 3));
    $pdo->prepare("UPDATE telegram_posts SET status = 'caducado' WHERE status = 'pendiente' AND created < NOW() - INTERVAL ? HOUR")->execute([max(1, (int)cfg('telegram_max_hours', 6))]);
    $q = $pdo->prepare("SELECT b.tries, s.* FROM telegram_posts b JOIN stories s ON s.story_id = b.story_id
                         WHERE b.status = 'pendiente' AND (b.tried_at IS NULL OR b.tried_at < NOW() - INTERVAL 2 MINUTE) ORDER BY b.created LIMIT ?");
    $q->bindValue(1, max(1, min(10, (int)cfg('telegram_per_tick', 2))), PDO::PARAM_INT);
    $q->execute();
    foreach ($q->fetchAll() as $st) {
        $id = (int)$st['story_id'];
        if ($st['status'] !== 'destacadas') {   // retirado de portada antes de salir
            $pdo->prepare("UPDATE telegram_posts SET status = 'omitido' WHERE story_id = ?")->execute([$id]);
            continue;
        }
        try {
            $r = tg_publicar($st);
            $pdo->prepare("UPDATE telegram_posts SET status = 'publicado', message_id = ?, error = NULL, tries = tries + 1, tried_at = NOW(), posted_at = NOW() WHERE story_id = ?")->execute([$r['message_id'], $id]);
            $log[] = "telegram: publicado #$id" . ($r['url'] !== '' ? " → {$r['url']}" : '');
        } catch (Throwable $e) {
            $n = (int)$st['tries'] + 1;
            $pdo->prepare("UPDATE telegram_posts SET status = ?, error = ?, tries = ?, tried_at = NOW() WHERE story_id = ?")
                ->execute([$n >= $max ? 'error' : 'pendiente', mb_substr($e->getMessage(), 0, 250), $n, $id]);
            $log[] = "telegram: ERROR #$id (intento $n de $max): " . $e->getMessage();
            if (preg_match('/Telegram (401|403|404|429)\b/', $e->getMessage())) break;   // token malo, bot sin permiso, canal que no existe o tope: no seguir en esta pasada
        }
    }
    return $log;
}
