<?php
/** lib/mail.php — envio de correo del sistema. Texto plano, remitente fijo.
 *  Sin [mail] en config.ini usa mail() del servidor; con smtp_host usa SMTP (STARTTLS o SSL, AUTH LOGIN). */
declare(strict_types=1);

function send_mail(string $to, string $subject, string $body): bool {
    global $ini;
    $from = (string)cfg('mail_from', 'noreply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $name = (string)cfg('site_name', 'Deltha');
    $m = $ini['mail'] ?? [];
    if (!empty($m['smtp_host'])) return smtp_send($m, $from, $name, $to, $subject, $body);
    $headers = "From: =?UTF-8?B?" . base64_encode($name) . "?= <$from>\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    return @mail($to, "=?UTF-8?B?" . base64_encode($subject) . "?=", $body, $headers, "-f$from");
}

/** Cliente SMTP minimo. config.ini [mail]: smtp_host, smtp_port (587 STARTTLS | 465 SSL), smtp_user, smtp_pass */
function smtp_send(array $m, string $from, string $name, string $to, string $subject, string $body): bool {
    $host = $m['smtp_host']; $port = (int)($m['smtp_port'] ?? 587);
    $ssl = $port === 465;
    $fp = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 10);
    if (!$fp) { error_log("smtp: $errstr"); return false; }
    stream_set_timeout($fp, 10);
    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) { $out .= $line; if (!isset($line[3]) || $line[3] !== '-') break; }
        return $out;
    };
    $cmd = function (string $c, string $ok) use ($fp, $read): bool {
        fwrite($fp, $c . "\r\n"); $r = $read();
        if (!str_starts_with($r, $ok)) { error_log("smtp: $c -> " . trim($r)); return false; }
        return true;
    };
    $me = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!str_starts_with($read(), '220')) return false;
    if (!$cmd("EHLO $me", '250')) return false;
    if (!$ssl) {
        if (!$cmd('STARTTLS', '220')) return false;
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return false;
        if (!$cmd("EHLO $me", '250')) return false;
    }
    if (!empty($m['smtp_user'])) {
        if (!$cmd('AUTH LOGIN', '334') || !$cmd(base64_encode($m['smtp_user']), '334') || !$cmd(base64_encode($m['smtp_pass'] ?? ''), '235')) return false;
    }
    if (!$cmd("MAIL FROM:<$from>", '250') || !$cmd("RCPT TO:<$to>", '250') || !$cmd('DATA', '354')) return false;
    $hdr = "From: =?UTF-8?B?" . base64_encode($name) . "?= <$from>\r\nTo: <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n"
         . "Date: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@$me>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
    $data = $hdr . "\r\n" . preg_replace('/^\./m', '..', str_replace("\n", "\r\n", $body));
    $ok = $cmd($data . "\r\n.", '250');
    $cmd('QUIT', '221');
    fclose($fp);
    return $ok;
}

/* ---- activacion de cuenta ---------------------------------------- */
function email_domain(string $email): string { return mb_strtolower(substr(strrchr($email, '@') ?: '', 1)); }

/* ---- dominios de correo: lista negra, lista blanca y comprobacion de la web del dominio -------------------------
 * Al registrarse (email_rejected):
 *   1. banned_domains (lista negra: moderacion, desechables conocidos y los que no pasan la comprobacion) -> no se crea la cuenta.
 *   2. allowed_domains (lista blanca: proveedores reconocidos y revisiones manuales de moderacion) -> se admite sin mas.
 *   3. Sin registros MX ni A -> «ese dominio de correo no existe».
 *   4. email_web_check=1: se mira si la web del dominio (https://dominio/, https://www.dominio/ y, salvo email_web_https=1,
 *      http://dominio/) responde 2xx tras seguir redirecciones (www, https…). Ojo: los navegadores prueban primero https; un dominio que solo
 *      contesta por http (iol.ie: webmail de Blacknight) lo da por caido el navegador, pero es valido.
 *      Desde el 19/12/2026 (migra-235) que la web no responda ya no veta a nadie por si solo: hasta entonces el dominio entraba en la lista
 *      negra («auto: …») y la persona veia el aviso de «email temporal», y asi se quedaban fuera dominios propios sin web o con una web que
 *      contesta 403 a las IP de centro de datos («cualquier email que no sea hotmail, gmail… es temporal», en el Chat). Ahora:
 *        - con registros MX (el dominio recibe correo): se admite, y queda anotado en el historico de registros (email_nota() → reg_log.motivo)
 *          para que moderacion lo vea en Procesos → Registros;
 *        - sin MX (solo A) y sin web: no se crea la cuenta, con un aviso que no habla de correos temporales, y nada entra en la lista negra.
 * Las dos listas cubren tambien los subdominios (alumnos.us.es cae con us.es). Se gestionan en /moderacion#dominios.
 * Tablas y config: sql/migra-058-dominios-correo.sql. */

/** Mensaje al rechazar un dominio de la lista negra. */
function email_temp_msg(): string {
    return t('No se ha registrado la cuenta por el uso de un email temporal. Recuerda que no necesitas cuenta para enviar o comentar. Si crees que es un error, puedes <a href="/privacidad">escribirnos</a> para que te activemos la cuenta manualmente.');
}

/** Mensaje al rechazar un dominio sin MX cuya web tampoco responde (19/12/2026): no se sabe si es temporal, asi que no se dice. */
function email_nocheck_msg(): string {
    return t('No hemos podido comprobar ese dominio de correo. Si la dirección es correcta, puedes <a href="/privacidad">escribirnos</a> para que te activemos la cuenta manualmente.');
}
/** Lo que email_rejected() ha visto raro en un correo que aun asi ha admitido ('' si nada): va al historico de registros. */
function email_nota(): string { return (string)($GLOBALS['DDD_EMAIL_NOTA'] ?? ''); }

/** Normaliza lo que pegue un moderador (dominio, correo entero o URL) a un dominio; null si no vale. */
function email_domain_normalize(string $raw): ?string {
    $d = mb_strtolower(trim($raw));
    $d = preg_replace('~^.*@~', '', $d);                                         // correo entero
    if (preg_match('~^[a-z][a-z0-9+.-]*://~', $d)) $d = (string)parse_url($d, PHP_URL_HOST);
    $d = preg_replace('~[/?#].*$~', '', $d);
    $d = preg_replace('/^www\./', '', trim((string)$d, " \t\n\r."));
    return ($d !== '' && strlen($d) <= 120 && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $d)) ? $d : null;
}

/** ¿Esta el dominio (o uno superior) en esta lista? Devuelve el dominio de la lista que lo cubre, o null. $tabla: banned_domains | allowed_domains */
function email_domain_listed(PDO $pdo, string $tabla, string $d): ?string {
    if (!in_array($tabla, ['banned_domains', 'allowed_domains'], true) || $d === '') return null;
    $cands = []; $p = explode('.', $d);
    for ($i = 0; $i < count($p) - 1; $i++) $cands[] = implode('.', array_slice($p, $i));   // a.b.us.es, b.us.es, us.es
    try {
        $st = $pdo->prepare("SELECT domain FROM $tabla WHERE domain IN (" . implode(',', array_fill(0, count($cands), '?')) . ") ORDER BY LENGTH(domain) DESC LIMIT 1");
        $st->execute($cands);
        $r = $st->fetchColumn();
        return $r === false ? null : (string)$r;
    } catch (Throwable $e) { return null; }   // sin la tabla (migracion pendiente)
}

/** ¿Responde la web del dominio? [bool, descripcion]. Solo hosts con IP publica; sigue hasta 5 redirecciones; no descarga mas de 64 KB. */
function email_web_check(string $d): array {
    if (!function_exists('curl_init')) return [true, 'sin curl: no se comprueba'];
    $timeout = max(2, min(15, (int)cfg('email_web_timeout', 6)));
    $trazas = [];
    $urls = ["https://$d/", "https://www.$d/"];
    if ((string)cfg('email_web_https', '0') !== '1') $urls[] = "http://$d/";   // por defecto tambien vale http
    foreach ($urls as $url) {
        $host = (string)parse_url($url, PHP_URL_HOST);
        $ips = @gethostbynamel($host) ?: [];
        if (!$ips) { $trazas[] = "$host: no resuelve"; continue; }
        $priv = false;
        foreach ($ips as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) $priv = true;
        if ($priv) { $trazas[] = "$host: IP privada"; continue; }
        $n = 0; $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CONNECTTIMEOUT => min(4, $timeout), CURLOPT_TIMEOUT => $timeout,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,*/*;q=0.8', 'Accept-Language: es-ES,es;q=0.9,en;q=0.8'],
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$n, &$body) { $n += strlen($chunk); if (strlen($body) < 65536) $body .= $chunk; return $n > 65536 ? -1 : strlen($chunk); },
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $title = preg_match('~<title[^>]*>(.*?)</title>~is', $body, $tm) ? mb_strimwidth(trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($tm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 60, '…') : '';
        $donde = ($final !== '' && $final !== $url ? " → $final" : '') . ($title !== '' ? " «{$title}»" : '');
        $err = curl_errno($ch) && curl_errno($ch) !== CURLE_WRITE_ERROR ? curl_error($ch) : '';
        curl_close($ch);
        if ($code >= 200 && $code < 300) return [true, implode(' · ', array_merge($trazas, ["$url$donde: HTTP $code"]))];
        $trazas[] = "$url$donde: " . ($code ? "HTTP $code" : ($err !== '' ? $err : 'sin respuesta'));
    }
    return [false, implode(' · ', $trazas)];
}

/** ¿Se rechaza este correo al registrarse? Devuelve el motivo (HTML seguro, texto fijo) o null si se admite. */
function email_rejected(PDO $pdo, string $email): ?string {
    $GLOBALS['DDD_EMAIL_NOTA'] = '';
    $d = email_domain($email);
    if ($d === '') return t('Correo no válido.');
    if (email_domain_listed($pdo, 'banned_domains', $d)) return email_temp_msg();
    if (email_domain_listed($pdo, 'allowed_domains', $d)) return null;
    $mx = !function_exists('checkdnsrr') || checkdnsrr($d . '.', 'MX');   // sin checkdnsrr no se puede saber: se da por bueno
    if (!$mx && !checkdnsrr($d . '.', 'A')) return t('Ese dominio de correo no existe.');
    if ((string)cfg('email_web_check', '1') === '1') {
        [$ok, $info] = email_web_check($d);
        if (!$ok) {
            if (!$mx) return email_nocheck_msg();   // ni correo ni web: no se crea, pero tampoco se veta el dominio
            $GLOBALS['DDD_EMAIL_NOTA'] = mb_substr('la web del dominio no responde; admitido por tener MX (' . $info . ')', 0, 160);   // reg_log.motivo es VARCHAR(160)
        }
    }
    return null;
}

/** Borra las cuentas que nunca se activaron: sin validar, con token pendiente y cuyo enlace caduco hace mas de 24 h
 *  (token_hours + 24). Liberan nombre de usuario y correo. No toca a quien el admin desvalido a mano (token NULL). Devuelve cuantas. */
function users_purge_unverified(PDO $pdo): int {
    $horas = (int)cfg('token_hours', 48) + 24;
    // antes de borrarlas, quedan como «caducada» en el historico de registros (reg_log, migra-102)
    try { $pdo->prepare("UPDATE reg_log r JOIN users u ON u.user_id = r.user_id SET r.estado = 'caducada' WHERE u.verified = 0 AND u.token IS NOT NULL AND u.token_sent IS NOT NULL AND u.token_sent < NOW() - INTERVAL ? HOUR AND u.level = 'normal'")->execute([$horas]); } catch (Throwable $e) { }
    try {
        $st = $pdo->prepare("DELETE FROM users WHERE verified = 0 AND token IS NOT NULL AND token_sent IS NOT NULL AND token_sent < NOW() - INTERVAL ? HOUR AND level = 'normal'");
        $st->execute([(int)cfg('token_hours', 48) + 24]);
        return $st->rowCount();
    } catch (Throwable $e) { return 0; }
}

/** Genera token, lo guarda y envia el correo de activacion. Texto fijo: nada del usuario viaja en el correo. */
function send_activation(PDO $pdo, int $uid, string $email): bool {
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("UPDATE users SET token = ?, token_sent = NOW() WHERE user_id = ?")->execute([$token, $uid]);
    $site = (string)cfg('site_name', 'Deltha');
    $url  = rtrim((string)cfg('site_url', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')), '/') . "/activar?u=$uid&t=$token";
    $body = "Hola.\n\nAlguien (probablemente tú) ha creado una cuenta en $site con esta dirección de correo.\n\n"
          . "Para activarla, abre este enlace en las próximas " . (int)cfg('token_hours', 48) . " horas:\n\n$url\n\n"
          . "Si no has sido tú, no hagas nada: la cuenta no se activará y este correo no se repetirá.\n\n— $site\n";
    return send_mail($email, "Activa tu cuenta en $site", $body);
}

/** Cambio de correo desde el perfil (migra-235, 19/12/2026): guarda la direccion nueva con un token y envia el enlace de confirmacion
 *  A LA NUEVA (/confirmar-correo); users.email no cambia hasta que se abre. Si el correo sale, avisa tambien a la direccion de siempre,
 *  por si no ha sido su dueño. Si no sale, no deja nada pendiente. Texto fijo, como la activacion. */
function send_email_change(PDO $pdo, int $uid, string $nuevo, string $actual): bool {
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("UPDATE users SET email_new = ?, email_token = ?, email_sent = NOW() WHERE user_id = ?")->execute([$nuevo, $token, $uid]);
    $site = (string)cfg('site_name', 'Deltha');
    $horas = (int)cfg('token_hours', 48);
    $url  = rtrim((string)cfg('site_url', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')), '/') . "/confirmar-correo?u=$uid&t=$token";
    $body = "Hola.\n\nAlguien (probablemente tú) ha pedido que su cuenta en $site use esta dirección de correo.\n\n"
          . "Para confirmarlo, abre este enlace en las próximas $horas horas:\n\n$url\n\n"
          . "Si no has sido tú, no hagas nada: el cambio no se hará y este correo no se repetirá.\n\n— $site\n";
    if (!send_mail($nuevo, "Confirma tu nuevo correo en $site", $body)) {
        $pdo->prepare("UPDATE users SET email_new = NULL, email_token = NULL, email_sent = NULL WHERE user_id = ?")->execute([$uid]);
        return false;
    }
    require_once __DIR__ . '/twofa.php';   // twofa_mask()
    $aviso = "Hola.\n\nSe ha pedido cambiar el correo de tu cuenta en $site a " . twofa_mask($nuevo) . ".\n\n"
           . "El cambio no se hace hasta que se confirme desde la dirección nueva. Si has sido tú, no tienes que hacer nada más aquí.\n\n"
           . "Si no has sido tú, entra en tu perfil, cancela el cambio y cambia tu contraseña: alguien la conoce.\n\n— $site\n";
    try { send_mail($actual, "Cambio de correo pedido en $site", $aviso); } catch (Throwable $e) { error_log('cambio de correo, aviso: ' . $e->getMessage()); }
    return true;
}

/** Recuperar contraseña (migra-129): genera reset_token, lo guarda y envia el enlace a /nueva-clave. Texto fijo, como la activacion. */
function send_reset(PDO $pdo, int $uid, string $email): bool {
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("UPDATE users SET reset_token = ?, reset_sent = NOW() WHERE user_id = ?")->execute([$token, $uid]);
    $site = (string)cfg('site_name', 'Deltha');
    $url  = rtrim((string)cfg('site_url', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')), '/') . "/nueva-clave?u=$uid&t=$token";
    $body = "Hola.\n\nAlguien (probablemente tú) ha pedido cambiar la contraseña de su cuenta en $site.\n\n"
          . "Para elegir una nueva, abre este enlace en las próximas " . (int)cfg('reset_hours', 2) . " horas:\n\n$url\n\n"
          . "Si no has sido tú, no hagas nada: tu contraseña sigue siendo la misma y este correo no se repetirá.\n\n— $site\n";
    return send_mail($email, "Cambiar tu contraseña en $site", $body);
}
