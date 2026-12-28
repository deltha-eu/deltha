<?php
/**
 * lib/oncf.php — federacion de comentarios por ONCF 1.0.0-draft.3 (migra-240, 27/12/2026, pedido por Angel).
 * Especificacion: github.com/rafapedroche/oncf-protocol (SPECIFICATION.md, de Rafael Pastor, CC BY 4.0). Implementacion propia,
 * escrita contra la especificacion y comprobada con sus TEST_VECTORS.json (scripts/oncf.php --vectores).
 *
 * Aqui va lo comun y lo que RECIBE Deltha: claves y firmas Ed25519, JSON estricto y huellas, el documento de descubrimiento,
 * el cliente HTTP firmado, la autenticacion de una peticion y los puntos de entrada (/oncf/v1/*, los sirve public/oncf.php):
 * health, federation-requests, comments, updates, deletions, skips, batch y control. Lo que ENVIA Deltha (cola de salida,
 * negociacion iniciada aqui, salud de los pares, cron) esta en lib/oncf-out.php. El panel es /federacion.
 *
 * Decisiones de Angel (27/12/2026): salen solo los comentarios de registrados en envios de tipo enlace con URL https; los que
 * entran se publican y los revisa despues la IA local, con bloqueo por autor (dominio + author_id); no cuentan para el δ ni para
 * el ciclo; se admiten respuestas a comentarios de otro sitio cuando se ha acordado con el (propuesta OEP-cross-origin-replies).
 *
 * La clave privada vive en la seccion [oncf] de /etc/deltha/config.ini (secret_key, key_id). Sin ella no hay federacion.
 */
declare(strict_types=1);

const ONCF_VER = '1.0.0-draft.3';
const ONCF_MAX_BODY = 1048576;          // 1 MiB por peticion
const ONCF_MAX_CONTENT = 20000;         // caracteres Unicode por comentario
const ONCF_MAX_INT = 9007199254740991;
/** Lo que queda en el hilo de un comentario ajeno que su sitio ha borrado y aqui tenia respuestas (se traduce con t()). */
const ONCF_BORRADO_TXT = 'Comentario original eliminado';
const ONCF_ENDPOINTS = ['federation_requests' => 'federation-requests', 'health' => 'health', 'federation' => 'comments', 'updates' => 'updates',
                        'deletions' => 'deletions', 'skips' => 'skips', 'control' => 'control', 'batch' => 'batch'];
/** Parametros de rastreo que se quitan de news_url (lista corta y documentada: los demas parametros se conservan y en su orden). */
const ONCF_TRACK = ['fbclid', 'gclid', 'dclid', 'gbraid', 'wbraid', 'msclkid', 'mc_cid', 'mc_eid', 'igshid', 'yclid', '_ga', '_gl'];

class OncfError extends RuntimeException {
    public function __construct(public int $http, public string $oncf_code, string $msg = '', public array $details = [], public string $oncf_status = 'rejected') { parent::__construct($msg !== '' ? $msg : $oncf_code); }
}

/* ---- lo basico ------------------------------------------------------------------------------------------------------------- */
function oncf_migrada(): bool { return cfg('oncf_on') !== null; }   // la migra-240 crea la clave de config: sin ella no se toca ninguna tabla
function oncf_on(): bool { return cfg('oncf_on', '0') === '1' && oncf_keys() !== null; }
function oncf_domain(): string { return strtolower(trim((string)cfg('oncf_domain', 'deltha.eu'))); }
function oncf_b64u(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function oncf_b64u_dec(string $s): ?string {
    if ($s === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) return null;
    $b = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $b === false ? null : $b;
}
function oncf_uuid(): string {
    $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 0x0f | 0x40); $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
function oncf_es_uuid(mixed $s): bool { return is_string($s) && (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $s); }
function oncf_es_dominio(mixed $d): bool {
    return is_string($d) && strlen($d) <= 190 && (bool)preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $d);
}
/** Hora UTC en el formato de las cabeceras y de la negociacion: YYYY-MM-DDTHH:mm:ssZ. */
function oncf_ts(?int $t = null): string { return gmdate('Y-m-d\TH:i:s\Z', $t ?? time()); }
/** Marca de tiempo ISO 8601 en UTC acabada en Z, con o sin fracciones de segundo (KillBait manda nueve decimales) → epoch, o null. */
function oncf_ts_parse(mixed $s, bool $fraccion = true): ?int {
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,12})?Z$/', $s, $m)) return null;
    if (!$fraccion && !empty($m[7])) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 60) return null;
    return gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
}
/** DATETIME guardado en UTC (oncf_requests) → texto con Z. */
function oncf_utc_txt(?string $dt): ?string { return $dt ? str_replace(' ', 'T', $dt) . 'Z' : null; }
function oncf_log(PDO $pdo, string $dir, string $peer, string $kind, int $http, string $code, string $ref = '', string $detail = ''): void {
    try {
        $pdo->prepare("INSERT INTO oncf_log (dir, peer, kind, http, code, ref, detail) VALUES (?,?,?,?,?,?,?)")
            ->execute([$dir, mb_substr($peer, 0, 190), mb_substr($kind, 0, 40), $http, mb_substr($code, 0, 60), mb_substr($ref, 0, 255), mb_substr($detail, 0, 500)]);
    } catch (Throwable $e) { error_log('oncf_log: ' . $e->getMessage()); }
}

/* ---- claves ---------------------------------------------------------------------------------------------------------------- */
/** Clave con la que firma Deltha: ['key_id', 'secret' (64 bytes), 'public' (32 bytes)] o null si no esta puesta en config.ini. */
function oncf_keys(): ?array {
    static $k = false;
    if ($k !== false) return $k;
    $ini = $GLOBALS['ini']['oncf'] ?? [];
    $sec = oncf_b64u_dec(trim((string)($ini['secret_key'] ?? '')));
    if ($sec === null || !function_exists('sodium_crypto_sign_detached')) return $k = null;
    try {
        if (strlen($sec) === SODIUM_CRYPTO_SIGN_SEEDBYTES) $sec = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($sec));
        if (strlen($sec) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) return $k = null;
        $kid = trim((string)($ini['key_id'] ?? '')) ?: 'ed25519-1';
        return $k = ['key_id' => $kid, 'secret' => $sec, 'public' => sodium_crypto_sign_publickey_from_secretkey($sec)];
    } catch (Throwable $e) { return $k = null; }
}
/** Par nuevo para config.ini: [semilla en Base64URL, clave publica en Base64URL]. */
function oncf_key_nueva(): array {
    $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
    return [oncf_b64u($seed), oncf_b64u(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)))];
}

/* ---- JSON estricto y huella ------------------------------------------------------------------------------------------------ */
/** Lee JSON como pide la especificacion (7.1): nombres de miembro sin repetir, sin sustitutos sueltos y solo enteros entre 0 y 2^53-1.
 *  Los objetos salen como stdClass y las listas como array (hace falta distinguirlos para la huella). Lanza OncfError 400. */
function oncf_json_parse(string $s): mixed {
    if (!mb_check_encoding($s, 'UTF-8')) throw new OncfError(400, 'invalid_request', 'el cuerpo no es UTF-8');
    $i = 0; $n = strlen($s);
    $ws = function () use (&$i, $s, $n) { while ($i < $n && strpos(" \t\n\r", $s[$i]) !== false) $i++; };
    $mal = fn(string $q) => new OncfError(400, 'invalid_request', "JSON no valido: $q");
    $str = function () use (&$i, $s, $n, $mal): string {
        $out = ''; $i++;
        while (true) {
            if ($i >= $n) throw $mal('cadena sin cerrar');
            $c = $s[$i];
            if ($c === '"') { $i++; return $out; }
            if (ord($c) < 0x20) throw $mal('caracter de control en una cadena');
            if ($c !== '\\') { $l = strcspn($s, "\"\\", $i); $t = substr($s, $i, $l); if (preg_match('/[\x00-\x1f]/', $t)) throw $mal('caracter de control en una cadena'); $out .= $t; $i += $l; continue; }
            $e = $s[$i + 1] ?? ''; $i += 2;
            switch ($e) {
                case '"': case '\\': case '/': $out .= $e; break;
                case 'b': $out .= "\x08"; break; case 'f': $out .= "\x0c"; break; case 'n': $out .= "\n"; break; case 'r': $out .= "\r"; break; case 't': $out .= "\t"; break;
                case 'u':
                    $hx = substr($s, $i, 4); if (!preg_match('/^[0-9a-fA-F]{4}$/', $hx)) throw $mal('escape \\u');
                    $cp = hexdec($hx); $i += 4;
                    if ($cp >= 0xD800 && $cp <= 0xDBFF) {
                        if (substr($s, $i, 2) !== '\\u' || !preg_match('/^[dD][c-fC-F][0-9a-fA-F]{2}$/', substr($s, $i + 2, 4))) throw $mal('sustituto suelto');
                        $cp = 0x10000 + (($cp - 0xD800) << 10) + (hexdec(substr($s, $i + 2, 4)) - 0xDC00); $i += 6;
                    } elseif ($cp >= 0xDC00 && $cp <= 0xDFFF) throw $mal('sustituto suelto');
                    $out .= mb_chr($cp, 'UTF-8'); break;
                default: throw $mal('escape desconocido');
            }
        }
    };
    $val = function (int $depth) use (&$val, &$i, $s, $n, $ws, $str, $mal): mixed {
        if ($depth > 32) throw $mal('demasiado anidado');
        $ws();
        if ($i >= $n) throw $mal('vacio');
        $c = $s[$i];
        if ($c === '{') {
            $o = new stdClass(); $i++; $ws();
            if (($s[$i] ?? '') === '}') { $i++; return $o; }
            while (true) {
                $ws(); if (($s[$i] ?? '') !== '"') throw $mal('se esperaba un nombre');
                $k = $str(); $ws();
                if (($s[$i] ?? '') !== ':') throw $mal('falta :');
                $i++;
                if (property_exists($o, $k)) throw $mal("nombre repetido: $k");
                $o->{$k} = $val($depth + 1); $ws();
                $d = $s[$i] ?? ''; $i++;
                if ($d === '}') return $o;
                if ($d !== ',') throw $mal('objeto mal cerrado');
            }
        }
        if ($c === '[') {
            $a = []; $i++; $ws();
            if (($s[$i] ?? '') === ']') { $i++; return $a; }
            while (true) {
                $a[] = $val($depth + 1); $ws();
                $d = $s[$i] ?? ''; $i++;
                if ($d === ']') return $a;
                if ($d !== ',') throw $mal('lista mal cerrada');
            }
        }
        if ($c === '"') return $str();
        if (substr_compare($s, 'true', $i, 4) === 0) { $i += 4; return true; }
        if (substr_compare($s, 'false', $i, 5) === 0) { $i += 5; return false; }
        if (substr_compare($s, 'null', $i, 4) === 0) { $i += 4; return null; }
        if (preg_match('/\G-?(0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?/', $s, $m, 0, $i) && $m[0] !== '') {
            $i += strlen($m[0]);
            if (!empty($m[2]) || !empty($m[3])) throw $mal('solo se admiten numeros enteros');
            if ($m[0] === '-0') return 0;
            if ($m[0][0] === '-' || strlen($m[0]) > 16 || (int)$m[0] > ONCF_MAX_INT) throw $mal('numero fuera de rango');
            return (int)$m[0];
        }
        throw $mal('valor inesperado');
    };
    $v = $val(0); $ws();
    if ($i !== $n) throw $mal('sobra texto al final');
    return $v;
}
/** Serializacion canonica de la huella (8): claves ordenadas por punto de codigo, sin espacios, escapes minimos. */
function oncf_canon(mixed $v): string {
    if ($v === null) return 'null';
    if (is_bool($v)) return $v ? 'true' : 'false';
    if (is_int($v)) return (string)$v;
    if (is_string($v)) {
        $s = str_replace(['\\', '"'], ['\\\\', '\\"'], $v);
        return '"' . preg_replace_callback('/[\x00-\x1f]/', fn($m) => sprintf('\\u%04x', ord($m[0])), $s) . '"';
    }
    if (is_array($v) && array_is_list($v)) return '[' . implode(',', array_map('oncf_canon', $v)) . ']';
    $a = (array)$v; $ks = array_map('strval', array_keys($a)); sort($ks, SORT_STRING);
    $out = [];
    foreach ($ks as $k) $out[] = oncf_canon($k) . ':' . oncf_canon($a[$k]);
    return '{' . implode(',', $out) . '}';
}
function oncf_fingerprint(mixed $op): string { return hash('sha256', oncf_canon($op)); }
/** stdClass anidados → arrays, para leer campos con comodidad (la huella se calcula antes, sobre el original). */
function oncf_arr(mixed $v): mixed {
    if ($v instanceof stdClass) $v = (array)$v;
    if (is_array($v)) foreach ($v as $k => $x) $v[$k] = oncf_arr($x);
    return $v;
}
function oncf_json(mixed $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }

/* ---- firmas (17) ----------------------------------------------------------------------------------------------------------- */
function oncf_sig_input(string $ver, string $method, string $path, string $sender, string $receiver, string $kid, string $ts, string $nonce, string $hash, string $rid): string {
    return implode("\n", ['ONCF-SIGNATURE-V1', $ver, strtoupper($method), $path, $sender, $receiver, $kid, $ts, $nonce, $hash, $rid]);
}
function oncf_resp_input(string $ver, int $http, string $method, string $path, string $responder, string $requester, string $kid, string $ts, string $rid, string $hash): string {
    return implode("\n", ['ONCF-RESPONSE-V1', $ver, sprintf('%03d', $http), strtoupper($method), $path, $responder, $requester, $kid, $ts, $rid, $hash]);
}
function oncf_sign(string $input): string { return oncf_b64u(sodium_crypto_sign_detached($input, oncf_keys()['secret'])); }
function oncf_verify(string $input, string $sig, string $pub_b64u): bool {
    $s = oncf_b64u_dec($sig); $p = oncf_b64u_dec($pub_b64u);
    if ($s === null || $p === null || strlen($s) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($p) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) return false;
    try { return sodium_crypto_sign_verify_detached($s, $input, $p); } catch (Throwable $e) { return false; }
}

/* ---- descubrimiento (11) --------------------------------------------------------------------------------------------------- */
/** Lo que Deltha ofrece a cualquiera. Las tres links_to_* son la oferta global; lo que vale con cada par se pacta a mano. */
function oncf_capabilities(): array {
    return ['supports_new_comments' => true, 'supports_deletions' => true, 'supports_edits' => true, 'supports_vote_updates' => false,
            'supports_images' => false, 'supports_videos' => false, 'supports_links' => true,   // las fotos ajenas no se incrustan (CSP: sin recursos de terceros); llegan como enlaces
            'links_to_original_comment' => true, 'links_to_original_website' => true, 'links_to_original_author_profile' => true,
            'supports_cross_origin_replies' => true];   // OEP-cross-origin-replies: solo con quien se acuerde
}
function oncf_base(): string { return 'https://' . oncf_domain(); }
function oncf_discovery_doc(): array {
    $k = oncf_keys();
    $creada = trim((string)cfg('oncf_key_created', '')) ?: oncf_ts();
    $keys = [['key_id' => $k['key_id'], 'algorithm' => 'Ed25519', 'public_key' => oncf_b64u($k['public']), 'status' => 'active', 'created_at' => $creada]];
    foreach ((array)json_decode((string)cfg('oncf_extra_keys', ''), true) as $x)
        if (is_array($x) && isset($x['key_id'], $x['public_key'], $x['status']) && $x['key_id'] !== $k['key_id'])
            $keys[] = ['key_id' => (string)$x['key_id'], 'algorithm' => 'Ed25519', 'public_key' => (string)$x['public_key'], 'status' => (string)$x['status'], 'created_at' => (string)($x['created_at'] ?? $creada)];
    $ep = [];
    foreach (ONCF_ENDPOINTS as $name => $path) $ep[$name] = oncf_base() . '/oncf/v1/' . $path;
    return ['protocol' => 'ONCF', 'protocol_versions' => [ONCF_VER], 'domain' => oncf_domain(), 'updated_at' => oncf_ts(max(strtotime('today'), (int)(oncf_ts_parse($creada) ?? 0))),
            'supports_automatic_federation' => cfg('oncf_auto_requests', '1') === '1', 'endpoints' => $ep, 'capabilities' => oncf_capabilities(),
            'contact_emails' => oncf_contactos(), 'public_keys' => $keys];
}
function oncf_contactos(): array {
    return array_slice(array_values(array_filter(array_map('trim', explode(',', (string)cfg('oncf_contact', ''))), fn($e) => $e !== '' && strlen($e) <= 254)), 0, 5);
}
/** Valida un documento de descubrimiento ajeno. Devuelve el array o lanza RuntimeException con el motivo. */
function oncf_discovery_valida(mixed $d, string $domain): array {
    if (!is_array($d)) throw new RuntimeException('el documento no es un objeto JSON');
    if (($d['protocol'] ?? '') !== 'ONCF') throw new RuntimeException('no es un documento ONCF');
    if (($d['domain'] ?? '') !== $domain) throw new RuntimeException('el dominio del documento (' . (is_string($d['domain'] ?? null) ? $d['domain'] : '?') . ') no es ' . $domain);
    if (!in_array(ONCF_VER, (array)($d['protocol_versions'] ?? []), true)) throw new RuntimeException('no admite la version ' . ONCF_VER);
    foreach (['federation', 'health', 'updates', 'deletions', 'skips', 'control', 'batch'] as $e) {
        $u = $d['endpoints'][$e] ?? null;
        if (!is_string($u) || !preg_match('~^https://[^?#\s]+$~', $u)) throw new RuntimeException("falta el punto de entrada «{$e}» o no es https");
    }
    $ok = false;
    foreach ((array)($d['public_keys'] ?? []) as $k)
        if (is_array($k) && ($k['algorithm'] ?? '') === 'Ed25519' && in_array($k['status'] ?? '', ['active', 'rotating'], true) && is_string($k['key_id'] ?? null)
            && ($b = oncf_b64u_dec((string)($k['public_key'] ?? ''))) !== null && strlen($b) === 32) $ok = true;
    if (!$ok) throw new RuntimeException('no publica ninguna clave Ed25519 activa');
    if (!is_array($d['capabilities'] ?? null) || empty($d['capabilities']['supports_new_comments']) || empty($d['capabilities']['supports_deletions'])) throw new RuntimeException('no anuncia las capacidades obligatorias');
    return $d;
}
/** Descarga el documento de descubrimiento de un dominio (solo https, solo IPs publicas, sin seguir redirecciones). */
function oncf_discovery_fetch(string $domain): array {
    if (!oncf_es_dominio($domain)) throw new RuntimeException('dominio no valido');
    $r = oncf_http('GET', "https://$domain/.well-known/oncf.json");
    if ($r['http'] !== 200) throw new RuntimeException('descubrimiento: ' . ($r['err'] !== '' ? $r['err'] : 'HTTP ' . $r['http']));
    return oncf_discovery_valida(json_decode($r['body'], true), $domain);
}
function oncf_peer(PDO $pdo, string $domain): ?array {
    $q = $pdo->prepare("SELECT * FROM oncf_peers WHERE domain = ?"); $q->execute([$domain]);
    return $q->fetch() ?: null;
}
function oncf_peer_disc(?array $peer): ?array { $d = $peer ? json_decode((string)($peer['discovery'] ?? ''), true) : null; return is_array($d) ? $d : null; }
/** Documento de descubrimiento de un dominio, de la cache si la hay. $fresco = volver a pedirlo (clave desconocida, o el panel).
 *  De un par conocido se guarda en su fila; de un desconocido (que pide federarse o pregunta por la salud), en un fichero temporal
 *  durante 10 minutos, aciertos y fallos, para que nadie haga a Deltha pedir el mismo documento una y otra vez. */
function oncf_discovery_de(PDO $pdo, string $domain, bool $fresco = false): ?array {
    $peer = oncf_peer($pdo, $domain);
    if ($peer) {
        $d = oncf_peer_disc($peer);
        $edad = $peer['discovery_at'] ? time() - strtotime((string)$peer['discovery_at']) : PHP_INT_MAX;
        if ($d && !$fresco && $edad < 86400) return $d;
        if ($d && $fresco && $edad < 60) return $d;
        try {
            $n = oncf_discovery_fetch($domain);
            $pdo->prepare("UPDATE oncf_peers SET discovery = ?, discovery_at = NOW() WHERE peer_id = ?")->execute([oncf_json($n), $peer['peer_id']]);
            return $n;
        } catch (Throwable $e) { return $d; }
    }
    $f = sys_get_temp_dir() . '/deltha-oncf-' . hash('sha256', $domain) . '.json';
    $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    if (is_array($c) && time() - (int)($c['t'] ?? 0) < ($fresco ? 60 : 600)) return is_array($c['d'] ?? null) ? $c['d'] : null;
    try { $n = oncf_discovery_fetch($domain); } catch (Throwable $e) { $n = null; error_log("oncf: descubrimiento de $domain: " . $e->getMessage()); }
    @file_put_contents($f, json_encode(['t' => time(), 'd' => $n]), LOCK_EX);
    return $n;
}
function oncf_clave_publica(?array $disc, string $kid): ?string {
    foreach ((array)($disc['public_keys'] ?? []) as $k)
        if (is_array($k) && ($k['key_id'] ?? null) === $kid) return in_array($k['status'] ?? '', ['active', 'rotating'], true) && ($k['algorithm'] ?? '') === 'Ed25519' ? (string)$k['public_key'] : '';
    return null;   // null = no esta (se refresca el documento); '' = esta, pero revocada
}

/* ---- cliente HTTP ---------------------------------------------------------------------------------------------------------- */
/** Peticion a otro sitio: https, IP publica clavada en la conexion (SSRF) y sin redirecciones. → ['http','body','headers','err']. */
function oncf_http(string $method, string $url, string $body = '', array $headers = []): array {
    $out = ['http' => 0, 'body' => '', 'headers' => [], 'err' => ''];
    if (!preg_match('~^https://~i', $url)) { $out['err'] = 'solo https'; return $out; }
    $resolve = http_resolve_seguro($url);
    if (!$resolve && empty($GLOBALS['ONCF_TEST_RESOLVE'])) { $out['err'] = 'direccion no publica o sin DNS'; return $out; }
    $ch = curl_init($url);
    $h = [];
    foreach ($headers as $k => $v) $h[] = "$k: $v";
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => max(5, (int)cfg('oncf_timeout', 15)), CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'Deltha-ONCF/1 (+' . oncf_base() . ')', CURLOPT_ENCODING => 'identity', CURLOPT_HTTPHEADER => $h,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$out) { if (($p = strpos($line, ':')) !== false) $out['headers'][strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); return strlen($line); }];
    if ($resolve) $opt[CURLOPT_RESOLVE] = $resolve;
    if (!empty($GLOBALS['ONCF_TEST_RESOLVE'])) { $opt[CURLOPT_RESOLVE] = (array)$GLOBALS['ONCF_TEST_RESOLVE']; $opt[CURLOPT_SSL_VERIFYPEER] = false; $opt[CURLOPT_SSL_VERIFYHOST] = 0; }   // solo las pruebas en local (scripts/oncf.php --dos-nodos)
    if ($method === 'POST') { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = $body; }
    curl_setopt_array($ch, $opt);
    $r = curl_exec($ch);
    if ($r === false) $out['err'] = curl_error($ch) ?: 'sin respuesta';
    else { $out['body'] = strlen((string)$r) > 2 * ONCF_MAX_BODY ? '' : (string)$r; $out['http'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); }
    curl_close($ch);
    return $out;
}
/** POST firmado a un punto de entrada de un par y comprobacion de la firma de su respuesta (17.4).
 *  → ['ok' => respuesta verificada, 'http', 'json' (array), 'err']. Una respuesta sin firma valida no se toma por un resultado. */
function oncf_post(PDO $pdo, string $domain, array $disc, string $url, string $body): array {
    $k = oncf_keys();
    $path = (string)parse_url($url, PHP_URL_PATH);
    $rid = oncf_uuid(); $ts = oncf_ts(); $nonce = oncf_b64u(random_bytes(18)); $hash = hash('sha256', $body);
    $ver = ONCF_VER;
    $sig = oncf_sign(oncf_sig_input($ver, 'POST', $path, oncf_domain(), $domain, $k['key_id'], $ts, $nonce, $hash, $rid));
    $r = oncf_http('POST', $url, $body, ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'ONCF-Domain' => oncf_domain(), 'ONCF-Key-Id' => $k['key_id'],
        'ONCF-Request-Id' => $rid, 'ONCF-Timestamp' => $ts, 'ONCF-Nonce' => $nonce, 'ONCF-Content-Hash' => $hash, 'ONCF-Signature' => $sig]);
    $res = ['ok' => false, 'http' => $r['http'], 'json' => [], 'err' => $r['err']];
    if ($r['err'] !== '') return $res;
    $hd = $r['headers'];
    foreach (['oncf-domain', 'oncf-key-id', 'oncf-timestamp', 'oncf-request-id', 'oncf-content-hash', 'oncf-signature'] as $n)
        if (!isset($hd[$n])) { $res['err'] = "respuesta sin firmar (HTTP {$r['http']}, falta $n)"; return $res; }
    $j = json_decode($r['body'], true);
    $rts = oncf_ts_parse($hd['oncf-timestamp'], false);
    if ($hd['oncf-domain'] !== $domain) $res['err'] = 'la respuesta viene firmada por otro dominio';
    elseif ($hd['oncf-request-id'] !== $rid) $res['err'] = 'la respuesta no corresponde a esta peticion';
    elseif (!hash_equals(hash('sha256', $r['body']), $hd['oncf-content-hash'])) $res['err'] = 'la huella del cuerpo de la respuesta no cuadra';
    elseif ($rts === null || $rts < time() - 300 || $rts > time() + 60) $res['err'] = 'la hora de la respuesta esta fuera de margen';
    elseif (!is_array($j) || !is_string($j['protocol_version'] ?? null)) $res['err'] = 'la respuesta no es JSON de ONCF';
    else {
        $pub = oncf_clave_publica($disc, $hd['oncf-key-id']);
        if ($pub === null) { $disc = oncf_discovery_de($pdo, $domain, true) ?? $disc; $pub = oncf_clave_publica($disc, $hd['oncf-key-id']); }
        // quien responde firma con nuestro dominio como solicitante o, si no llego a autenticarnos (un error previo), con «unknown»
        $vale = false;
        foreach ([oncf_domain(), 'unknown'] as $req) {
            $input = oncf_resp_input($j['protocol_version'], $r['http'], 'POST', $path, $domain, $req, $hd['oncf-key-id'], $hd['oncf-timestamp'], $rid, $hd['oncf-content-hash']);
            if ($pub && oncf_verify($input, $hd['oncf-signature'], $pub)) { $vale = true; if ($req === 'unknown' && $r['http'] < 400) $vale = false; break; }
        }
        if (!$vale) $res['err'] = 'la firma de la respuesta no es valida';
        else { $res['ok'] = true; $res['json'] = $j; }
    }
    return $res;
}

/* ---- URL de la noticia (3.1) ----------------------------------------------------------------------------------------------- */
/** Normaliza news_url como pide el protocolo: esquema y dominio en minusculas, sin fragmento ni parametros de rastreo conocidos;
 *  el resto de parametros, su orden y la barra final se dejan como estan. '' si no es una URL https. */
function oncf_news_url(?string $url): string {
    $url = trim((string)$url);
    if (!preg_match('~^https://([^/?#\s]+)([^?#\s]*)(\?[^#\s]*)?(#\S*)?$~i', $url, $m)) return '';
    $host = strtolower($m[1]);
    if (str_contains($host, '@')) return '';
    if (preg_match('/[^\x00-\x7f]/', $host) && function_exists('idn_to_ascii')) $host = (string)idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
    if ($host === '') return '';
    $keep = [];
    foreach (explode('&', substr((string)($m[3] ?? ''), 1)) as $par) {
        if ($par === '') continue;
        $k = strtolower(rawurldecode(explode('=', $par, 2)[0]));
        if (str_starts_with($k, 'utm_') || in_array($k, ONCF_TRACK, true)) continue;
        $keep[] = $par;
    }
    return mb_substr('https://' . $host . ($m[2] ?? '') . ($keep ? '?' . implode('&', $keep) : ''), 0, 2048);
}
/** Envio de Deltha que enlaza esa noticia y sigue abierto a comentarios, o null. Primero la URL exacta, con y sin barra final (asi lo
 *  hace tambien KillBait); despues, si oncf_match_key = 1, la clave de duplicados de Deltha (www, http/https, /amp, barra final). */
function oncf_story_de(PDO $pdo, string $news_url): ?array {
    if ($news_url === '') return null;
    $base = rtrim($news_url, '/');
    $vars = array_values(array_unique([$news_url, $base, $base . '/']));
    $in = implode(',', array_fill(0, count($vars), '?'));
    $q = $pdo->prepare("SELECT story_id, status, comments_closed, url FROM stories WHERE url IN ($in) AND content_type = 'link' AND status IN ('nuevas','destacadas') ORDER BY story_id DESC LIMIT 1");
    $q->execute($vars);
    $s = $q->fetch();
    if (!$s && cfg('oncf_match_key', '1') === '1' && ($key = url_key($news_url)) !== '') {
        try {
            $q = $pdo->prepare("SELECT story_id, status, comments_closed, url FROM stories WHERE url_key = ? AND content_type = 'link' AND status IN ('nuevas','destacadas') ORDER BY story_id DESC LIMIT 1");
            $q->execute([$key]);
            $s = $q->fetch();
        } catch (Throwable $e) { $s = false; }
    }
    return $s && empty($s['comments_closed']) ? $s : null;
}

/* ---- responder (17.4, 18) -------------------------------------------------------------------------------------------------- */
/** Envia la respuesta firmada y termina. $ctx: method, path, requester ('unknown' si no se autentico), rid ('invalid' si no vino). */
function oncf_respond(int $http, array $body, array $ctx): never {
    if (isset($body['details']) && !$body['details']) unset($body['details']);
    $body = ['protocol_version' => ONCF_VER] + $body;
    $json = oncf_json($body);
    $k = oncf_keys(); $ts = oncf_ts(); $hash = hash('sha256', $json);
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-transform');
    header('X-Robots-Tag: noindex');
    header('ONCF-Domain: ' . oncf_domain());
    header('ONCF-Key-Id: ' . $k['key_id']);
    header('ONCF-Timestamp: ' . $ts);
    header('ONCF-Request-Id: ' . $ctx['rid']);
    header('ONCF-Content-Hash: ' . $hash);
    header('ONCF-Signature: ' . oncf_sign(oncf_resp_input(ONCF_VER, $http, $ctx['method'], $ctx['path'], oncf_domain(), $ctx['requester'], $k['key_id'], $ts, $ctx['rid'], $hash)));
    if (isset($body['retry_after'])) header('Retry-After: ' . (int)$body['retry_after']);
    echo $json;
    exit;
}
function oncf_err_body(OncfError $e, ?string $opid = null): array {
    $b = ['status' => $e->oncf_status, 'code' => $e->oncf_code];
    if ($opid !== null) $b = ['status' => $e->oncf_status, 'operation_id' => $opid, 'code' => $e->oncf_code];
    if ($e->getMessage() !== $e->oncf_code) $b['message'] = $e->getMessage();
    if ($e->details) $b['details'] = $e->details;
    if (isset($e->details['retry_after'])) { $b['retry_after'] = $e->details['retry_after']; unset($b['details']['retry_after']); if (!$b['details']) unset($b['details']); }
    return $b;
}

/* ---- una peticion que llega ------------------------------------------------------------------------------------------------ */
/** Punto de entrada de public/oncf.php para /oncf/v1/<algo>. Autentica, despacha y responde firmado. */
function oncf_handle(PDO $pdo, string $method, string $uri): never {
    $path = (string)parse_url($uri, PHP_URL_PATH);
    $hd = fn(string $n) => (string)($_SERVER['HTTP_ONCF_' . strtoupper(str_replace('-', '_', $n))] ?? '');
    $rid = oncf_es_uuid($hd('Request-Id')) ? $hd('Request-Id') : 'invalid';
    $ctx = ['method' => $method, 'path' => $path, 'requester' => 'unknown', 'rid' => $rid];
    $opid = null;
    try {
        $name = array_search(substr($path, strlen('/oncf/v1/')), ONCF_ENDPOINTS, true);
        if (!str_starts_with($path, '/oncf/v1/') || $name === false) throw new OncfError(404, 'not_found', 'ese punto de entrada no existe');
        if (str_contains($uri, '?')) throw new OncfError(400, 'invalid_request', 'los puntos de entrada no admiten parametros');
        if ($method !== 'POST') throw new OncfError(400, 'invalid_request', 'solo POST');
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > ONCF_MAX_BODY) throw new OncfError(413, 'payload_too_large');
        $raw = (string)file_get_contents('php://input', false, null, 0, ONCF_MAX_BODY + 1);
        if (strlen($raw) > ONCF_MAX_BODY) throw new OncfError(413, 'payload_too_large');
        if (!empty($_SERVER['HTTP_CONTENT_ENCODING'])) throw new OncfError(400, 'invalid_request', 'el cuerpo no puede ir comprimido');

        // cabeceras y ventana de tiempo
        $sender = $hd('Domain'); $kid = $hd('Key-Id'); $ts = $hd('Timestamp'); $nonce = $hd('Nonce'); $hash = $hd('Content-Hash'); $sig = $hd('Signature');
        if ($rid === 'invalid' || !oncf_es_dominio($sender) || $kid === '' || strlen($kid) > 100 || $sig === '' || $sender === oncf_domain()) throw new OncfError(400, 'invalid_request', 'faltan cabeceras ONCF o no son validas');
        $t = oncf_ts_parse($ts, false);
        if ($t === null) throw new OncfError(400, 'invalid_request', 'ONCF-Timestamp debe ser YYYY-MM-DDTHH:mm:ssZ');
        $nb = oncf_b64u_dec($nonce);
        if ($nb === null || strlen($nb) < 16 || strlen($nonce) > 100) throw new OncfError(400, 'invalid_request', 'ONCF-Nonce debe llevar al menos 128 bits en Base64URL');
        if ($t < time() - 300 || $t > time() + 60) throw new OncfError(401, 'invalid_signature', 'la hora de la peticion esta fuera de margen');
        if (!hash_equals(hash('sha256', $raw), strtolower($hash))) throw new OncfError(401, 'invalid_signature', 'ONCF-Content-Hash no coincide con el cuerpo');

        // el cuerpo: JSON estricto y version
        $obj = oncf_json_parse($raw);
        if (!$obj instanceof stdClass) throw new OncfError(400, 'invalid_request', 'el cuerpo debe ser un objeto');
        $ver = $obj->protocol_version ?? null;
        if (!is_string($ver)) throw new OncfError(400, 'invalid_request', 'falta protocol_version');
        if ($ver !== ONCF_VER) throw new OncfError(400, 'unsupported_version', 'solo ' . ONCF_VER);
        if (isset($obj->operation_id) && oncf_es_uuid($obj->operation_id)) $opid = $obj->operation_id;

        // quien firma: su clave publicada. De un desconocido solo se va a buscar para pedir federacion o preguntar por la salud.
        $peer = oncf_peer($pdo, $sender);
        if (!$peer && !in_array($name, ['federation_requests', 'health'], true)) throw new OncfError(403, 'unauthorized', 'ese dominio no esta autorizado');
        $disc = oncf_discovery_de($pdo, $sender);
        $pub = oncf_clave_publica($disc, $kid);
        if ($pub === null) { $disc = oncf_discovery_de($pdo, $sender, true); $pub = oncf_clave_publica($disc, $kid); }
        if (!$pub || !oncf_verify(oncf_sig_input($ver, 'POST', $path, $sender, oncf_domain(), $kid, $ts, $nonce, strtolower($hash), $rid), $sig, $pub)) throw new OncfError(401, 'invalid_signature');

        // repeticiones (17.2) y ritmo (20)
        try { $pdo->prepare("INSERT INTO oncf_nonces (sender, nonce) VALUES (?, ?)")->execute([$sender, $nonce]); }
        catch (PDOException $e) { if ((string)$e->getCode() === '23000') throw new OncfError(401, 'replay_detected'); throw $e; }
        $ctx['requester'] = $sender;
        $q = $pdo->prepare("SELECT COUNT(*) FROM oncf_nonces WHERE sender = ? AND seen > NOW() - INTERVAL 60 SECOND"); $q->execute([$sender]);
        if ((int)$q->fetchColumn() > max(10, (int)cfg('oncf_rate_per_min', 600))) throw new OncfError(429, 'rate_limited', '', ['retry_after' => 60]);

        if ($name === 'health') [$http, $body] = oncf_in_health($pdo, $sender, $peer, $obj);
        elseif ($name === 'federation_requests') [$http, $body] = oncf_in_fedreq($pdo, $sender, $obj);
        else {
            // operaciones de comentarios y control: hace falta relacion activa o preparada, y la IP si se pacto
            if (!$peer || !in_array($peer['status'], ['activa', 'preparada'], true)
                || ($peer['status'] === 'preparada' && $peer['prepared_until'] !== null && strtotime((string)$peer['prepared_until'] . ' UTC') <= time())) throw new OncfError(403, 'unauthorized', 'ese dominio no esta autorizado');
            if ($name !== 'control' && trim((string)$peer['ip_allow']) !== '') {
                $ok = false;
                foreach (preg_split('/[\s,]+/', (string)$peer['ip_allow'], -1, PREG_SPLIT_NO_EMPTY) as $r) if (ip_in_cidr(client_ip(), $r)) { $ok = true; break; }
                if (!$ok) throw new OncfError(403, 'source_ip_not_allowed');
            }
            if ($name === 'control') [$http, $body] = oncf_in_control($pdo, $peer, $obj);
            elseif ($name === 'batch') [$http, $body] = oncf_in_batch($pdo, $peer, $obj);
            else [$http, $body] = oncf_in_op($pdo, $peer, $obj, ['federation' => 'create', 'updates' => 'update', 'deletions' => 'delete', 'skips' => 'skip'][$name]);
        }
        if ($name !== 'health') oncf_log($pdo, 'in', $sender, $name === 'batch' ? 'batch' : (string)($obj->operation ?? $name), $http, (string)($body['code'] ?? ''), (string)($obj->comment_id ?? ($opid ?? '')));
        oncf_respond($http, $body, $ctx);
    } catch (OncfError $e) {
        if ($e->http !== 404 && $ctx['requester'] !== 'unknown') oncf_log($pdo, 'in', $ctx['requester'], basename($path), $e->http, $e->oncf_code, (string)$opid, $e->getMessage());
        oncf_respond($e->http, oncf_err_body($e, $opid), $ctx);
    } catch (Throwable $e) {
        error_log('oncf: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
        if ($pdo->inTransaction()) $pdo->rollBack();
        oncf_respond(500, ['status' => 'rejected', 'code' => 'internal_error'], $ctx);
    }
}

/* ---- health (15) ----------------------------------------------------------------------------------------------------------- */
/** Capacidades efectivas con un par: las opcionales de siempre y, de los enlaces y las respuestas cruzadas, solo lo pactado. */
function oncf_caps_con(?array $peer): array {
    $c = oncf_capabilities();
    $rel = $peer && in_array($peer['status'], ['activa', 'preparada'], true);
    $c['links_to_original_comment'] = $rel && !empty($peer['link_comment']);
    $c['links_to_original_website'] = $rel && !empty($peer['link_site']);
    $c['links_to_original_author_profile'] = $rel && !empty($peer['link_profile']) && trim((string)$peer['profile_tpl']) !== '';
    $c['supports_cross_origin_replies'] = $rel && !empty($peer['cross_replies']);
    return $c;
}
function oncf_in_health(PDO $pdo, string $sender, ?array $peer, stdClass $obj): array {
    if (($obj->requesting_domain ?? null) !== $sender) throw new OncfError(400, 'invalid_request', 'requesting_domain no es el dominio que firma');
    $rel = $peer && in_array($peer['status'], ['activa', 'preparada'], true)
        && !($peer['status'] === 'preparada' && $peer['prepared_until'] !== null && strtotime((string)$peer['prepared_until'] . ' UTC') <= time());
    return [200, ['status' => 'processed', 'code' => 'success', 'responding_domain' => oncf_domain(), 'requesting_domain' => $sender, 'authenticated' => true,
        'authorized' => $rel, 'relationship_id' => $rel ? $peer['relationship_id'] : null, 'agreement_id' => $rel ? $peer['agreement_id'] : null,
        'federation_status' => $rel && $peer['status'] === 'activa' && empty($peer['out_paused']) ? 'active' : 'paused',
        'accepting_operations' => $rel && !empty($peer['in_accepting']),
        'supported_comment_languages' => array_values(array_filter(array_map('trim', explode(',', (string)cfg('oncf_languages', 'es'))))),
        'capabilities' => oncf_caps_con($rel ? $peer : null)]];
}

/* ---- idempotencia (8) ------------------------------------------------------------------------------------------------------ */
function oncf_op_get(PDO $pdo, string $sender, string $opid, bool $lock = false): ?array {
    $q = $pdo->prepare("SELECT * FROM oncf_ops WHERE sender = ? AND operation_id = ?" . ($lock ? ' FOR UPDATE' : '')); $q->execute([$sender, $opid]);
    return $q->fetch() ?: null;
}
/** Guarda (o actualiza) el resultado de una operacion. $seq null = rechazada antes de admitirla: no reserva secuencia. */
function oncf_op_put(PDO $pdo, string $sender, string $opid, string $fp, string $kind, ?string $oncf_id, ?int $seq, string $state, array $res, ?string $payload = null): void {
    $pdo->prepare("INSERT INTO oncf_ops (sender, operation_id, fingerprint, kind, oncf_id, seq, state, http, status, code, details, payload, processed)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?, IF(? = 'final', NOW(), NULL))
                   ON DUPLICATE KEY UPDATE state = VALUES(state), http = VALUES(http), status = VALUES(status), code = VALUES(code), details = VALUES(details), payload = VALUES(payload), processed = VALUES(processed)")
        ->execute([$sender, $opid, $fp, $kind, $oncf_id, $seq, $state, $res[0], $res[1]['status'], $res[1]['code'], !empty($res[1]['details']) ? oncf_json($res[1]['details']) : null, $payload, $state]);
}
function oncf_op_res(array $row): array {
    $b = ['status' => $row['status'], 'operation_id' => $row['operation_id'], 'code' => $row['code']];
    if (!empty($row['details'])) $b['details'] = json_decode((string)$row['details'], true);
    return [(int)$row['http'], $b];
}
function oncf_res(int $http, string $status, string $code, string $opid, array $details = []): array {
    $b = ['status' => $status, 'operation_id' => $opid, 'code' => $code];
    if ($details) $b['details'] = $details;
    return [$http, $b];
}

/* ---- operaciones de comentarios (7) ---------------------------------------------------------------------------------------- */
/** Una operacion create / update / delete / skip de un par autorizado. $tipo = el que corresponde al punto de entrada (null en un lote).
 *  Devuelve [http, cuerpo]. Los errores de formato lanzan OncfError (en un lote se convierten en el resultado de esa entrada). */
function oncf_in_op(PDO $pdo, array $peer, stdClass $obj, ?string $tipo): array {
    $sender = (string)$peer['domain'];
    $a = oncf_arr($obj);
    // 1. identidad minima y propiedad del origen
    $opid = $a['operation_id'] ?? null; $cid = $a['comment_id'] ?? null; $seq = $a['sequence'] ?? null; $op = $a['operation'] ?? null;
    if (!oncf_es_uuid($opid)) throw new OncfError(400, 'invalid_request', 'operation_id debe ser un UUID v4');
    if (!in_array($op, ['create', 'update', 'delete', 'skip'], true)) throw new OncfError(400, 'invalid_request', 'operation desconocida');
    if ($tipo !== null && $op !== $tipo) throw new OncfError(400, 'invalid_request', "este punto de entrada es para $tipo");
    if (!is_string($cid) || strlen($cid) > 255 || !preg_match('/^[^@\s]+@(.+)$/su', $cid, $m)) throw new OncfError(400, 'invalid_request', 'comment_id debe ser <id>@<dominio>');
    if ($m[1] !== $sender) throw new OncfError(400, 'invalid_request', 'solo el sitio de origen puede operar sobre su comentario');
    if (!is_int($seq) || $seq < 1) throw new OncfError(400, 'invalid_request', 'sequence debe ser un entero positivo');
    if (($a['protocol_version'] ?? null) !== ONCF_VER) throw new OncfError(400, 'invalid_request', 'protocol_version de la operacion');
    $fp = oncf_fingerprint($obj);

    $lock = 'oncf:' . sha1($cid);
    $pdo->prepare("SELECT GET_LOCK(?, 15)")->execute([$lock]);
    $despues = [];   // lo que se hace fuera de la transaccion (purgar un comentario, avisos)
    try {
        $pdo->beginTransaction();
        // 2. ¿ya la conociamos?
        if ($row = oncf_op_get($pdo, $sender, $opid, true)) {
            if (!hash_equals((string)$row['fingerprint'], $fp)) { $pdo->commit(); return oncf_res(409, 'rejected', 'duplicate_operation_conflict', $opid); }
            if ($row['state'] === 'final') { $pdo->commit(); return oncf_op_res($row); }
            if ($row['state'] === 'caducada') {   // se vuelve a entregar la carga que caduco esperando un hueco
                $pdo->prepare("UPDATE oncf_ops SET state = 'pendiente', payload = ?, admitted = NOW(), http = 202, status = 'pending', code = 'sequence_gap' WHERE sender = ? AND operation_id = ?")
                    ->execute([oncf_json($obj), $sender, $opid]);
            }
            $st = oncf_stream($pdo, $cid, $sender);
            oncf_drenar($pdo, $peer, $cid, $st, $despues);
            $row = oncf_op_get($pdo, $sender, $opid);
            $pdo->commit();
            oncf_despues($pdo, $despues);
            if ($row['state'] === 'final') return oncf_op_res($row);
            return [202, ['status' => 'pending', 'operation_id' => $opid, 'code' => 'sequence_gap', 'details' => ['expected_sequence' => (int)$st['watermark'] + 1], 'retry_after' => 60]];
        }
        $st = oncf_stream($pdo, $cid, $sender);
        $final = function (array $res, ?int $reserva = null) use ($pdo, $sender, $opid, $fp, $op, $cid): array {
            oncf_op_put($pdo, $sender, $opid, $fp, $op, $cid, $reserva, 'final', $res);
            $pdo->commit();
            return $res;
        };
        // 3. lapida: nada resucita un comentario borrado
        if ($st && !empty($st['deleted'])) return $final(oncf_res(200, 'ignored', 'comment_deleted', $opid));
        // 4. el resto del sobre, limites y capacidades (un rechazo aqui no reserva secuencia)
        try { $norm = oncf_valida_op($pdo, $peer, $a, $op, $seq); }
        catch (OncfError $e) { return $final([$e->http, oncf_err_body($e, $opid)]); }
        if ($op !== 'delete' && empty($peer['in_accepting'])) { $pdo->rollBack(); throw new OncfError(503, 'federation_paused'); }
        // 5. la secuencia ya es de otra operacion admitida
        $q = $pdo->prepare("SELECT 1 FROM oncf_ops WHERE sender = ? AND oncf_id = ? AND seq = ?"); $q->execute([$sender, $cid, $seq]);
        if ($q->fetchColumn()) return $final(oncf_res(409, 'rejected', 'sequence_conflict', $opid));
        // 6. secuencia ya consumida y sin dueño (se salto)
        $wm = $st ? (int)$st['watermark'] : 0;
        if ($seq <= $wm) return $final(oncf_res(200, 'ignored', 'stale_operation', $opid));
        // 7. admitir
        if ($op === 'skip' && $wm < 1) return $final(oncf_res(409, 'rejected', 'recovery_requires_create', $opid));
        if (!$st) { $pdo->prepare("INSERT INTO oncf_streams (oncf_id, sender) VALUES (?, ?)")->execute([$cid, $sender]); $st = oncf_stream($pdo, $cid, $sender); }
        if ($op === 'delete') {
            $res = oncf_res(200, 'processed', 'success', $opid);
            oncf_op_put($pdo, $sender, $opid, $fp, $op, $cid, $seq, 'final', $res);
            oncf_aplica_delete($pdo, $cid, $sender, $seq, $opid, $despues);
        } elseif ($op === 'skip') {
            $res = oncf_res(200, 'processed', 'success', $opid);
            oncf_op_put($pdo, $sender, $opid, $fp, $op, $cid, $seq, 'final', $res);
            $pdo->prepare("UPDATE oncf_ops SET state = 'final', http = 200, status = 'ignored', code = 'sequence_skipped', details = NULL, payload = NULL, processed = NOW()
                            WHERE sender = ? AND oncf_id = ? AND seq < ? AND state IN ('pendiente','caducada')")->execute([$sender, $cid, $seq]);
            $pdo->prepare("UPDATE oncf_streams SET watermark = GREATEST(watermark, ?) WHERE oncf_id = ?")->execute([$seq, $cid]);
            $st = oncf_stream($pdo, $cid, $sender);
            oncf_drenar($pdo, $peer, $cid, $st, $despues);
        } elseif ($seq === $wm + 1) {
            $res = oncf_procesa($pdo, $peer, $norm, $op, $seq, $opid, $despues);
            oncf_op_put($pdo, $sender, $opid, $fp, $op, $cid, $seq, 'final', $res);
            $st = oncf_stream($pdo, $cid, $sender);
            oncf_drenar($pdo, $peer, $cid, $st, $despues);
        } else {   // hueco: se guarda y espera
            $res = [202, ['status' => 'pending', 'operation_id' => $opid, 'code' => 'sequence_gap', 'details' => ['expected_sequence' => $wm + 1], 'retry_after' => 60]];
            oncf_op_put($pdo, $sender, $opid, $fp, $op, $cid, $seq, 'pendiente', $res, oncf_json($obj));
        }
        $pdo->commit();
        oncf_despues($pdo, $despues);
        return $res;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        try { $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$lock]); } catch (Throwable $e) {}
    }
}
function oncf_stream(PDO $pdo, string $cid, string $sender): ?array {
    $q = $pdo->prepare("SELECT * FROM oncf_streams WHERE oncf_id = ? AND sender = ?"); $q->execute([$cid, $sender]);
    return $q->fetch() ?: null;
}
/** Procesa en orden las operaciones guardadas que ya no tienen hueco por delante. */
function oncf_drenar(PDO $pdo, array $peer, string $cid, ?array $st, array &$despues): void {
    if (!$st || !empty($st['deleted'])) return;
    $sender = (string)$peer['domain'];
    for ($i = 0; $i < 200; $i++) {
        $next = (int)$st['watermark'] + 1;
        $q = $pdo->prepare("SELECT * FROM oncf_ops WHERE sender = ? AND oncf_id = ? AND seq = ? AND state = 'pendiente'"); $q->execute([$sender, $cid, $next]);
        if (!($row = $q->fetch()) || $row['payload'] === null) return;
        $a = oncf_arr(json_decode((string)$row['payload']));
        try { $res = oncf_procesa($pdo, $peer, oncf_valida_op($pdo, $peer, $a, (string)$row['kind'], $next, true), (string)$row['kind'], $next, (string)$row['operation_id'], $despues); }
        catch (OncfError $e) { $res = [$e->http, oncf_err_body($e, (string)$row['operation_id'])]; $pdo->prepare("UPDATE oncf_streams SET watermark = GREATEST(watermark, ?) WHERE oncf_id = ?")->execute([$next, $cid]); }
        $pdo->prepare("UPDATE oncf_ops SET state = 'final', http = ?, status = ?, code = ?, details = ?, payload = NULL, processed = NOW() WHERE sender = ? AND operation_id = ?")
            ->execute([$res[0], $res[1]['status'], $res[1]['code'], !empty($res[1]['details']) ? oncf_json($res[1]['details']) : null, $sender, $row['operation_id']]);
        $st = oncf_stream($pdo, $cid, $sender);
    }
}
function oncf_despues(PDO $pdo, array $despues): void {
    foreach ($despues as $f) { try { $f(); } catch (Throwable $e) { error_log('oncf (despues): ' . $e->getMessage()); } }
}

/** Valida una operacion (paso 4 de 7.5) y devuelve el comentario normalizado (create, update) o [] (delete, skip).
 *  $admitida = ya se admitio antes (sale de la cola de espera): conserva la decision de capacidades que se tomo entonces. */
function oncf_valida_op(PDO $pdo, array $peer, array $a, string $op, int $seq, bool $admitida = false): array {
    $sender = (string)$peer['domain'];
    $mal = fn(string $m) => new OncfError(400, 'invalid_request', $m);
    if ($op === 'delete' || $op === 'skip') {
        if (array_key_exists('comment', $a) || array_key_exists('update_type', $a)) throw $mal("$op no lleva comment");
        return [];
    }
    $c = $a['comment'] ?? null;
    if (!is_array($c) || array_is_list($c) && $c) throw $mal('falta comment');
    if (($c['id'] ?? null) !== $a['comment_id']) throw $mal('comment.id no coincide con comment_id');
    $esUrl = fn($u) => is_string($u) && strlen($u) <= 2048 && (bool)preg_match('~^https://[^\s/?#@]+\.[^\s/?#@]+([/?#]\S*)?$~i', $u);
    $n = ['id' => $c['id']];
    $std = ['id', 'original_domain', 'news_url', 'author_id', 'author_name', 'content', 'published_at', 'language', 'comment_url', 'in_reply_to', 'bot', 'updated_at', 'upvotes', 'downvotes', 'images', 'videos', 'links'];
    foreach ($std as $f) if (array_key_exists($f, $c) && $c[$f] === null && !($op === 'update' && $f === 'comment_url')) throw $mal("$f no puede ser null");

    if ($op === 'create') {
        if ($seq !== 1) throw $mal('create lleva siempre la secuencia 1');
        if (array_key_exists('update_type', $a)) throw $mal('create no lleva update_type');
        if (($c['original_domain'] ?? null) !== $sender) throw $mal('original_domain no es el dominio que firma');
        $n['news_url'] = oncf_news_url(is_string($c['news_url'] ?? null) ? $c['news_url'] : '');
        if ($n['news_url'] === '') throw $mal('news_url debe ser una URL https');
        if (!is_string($c['author_id'] ?? null) || $c['author_id'] === '' || strlen($c['author_id']) > 255 || str_contains($c['author_id'], '@')) throw $mal('author_id');
        if (!is_string($c['author_name'] ?? null) || $c['author_name'] === '' || mb_strlen($c['author_name']) > 200) throw $mal('author_name');
        $n['author_id'] = $c['author_id']; $n['author_name'] = $c['author_name'];
        $n['published_ts'] = oncf_ts_parse($c['published_at'] ?? null);
        if ($n['published_ts'] === null) throw $mal('published_at debe ser ISO 8601 en UTC y acabar en Z');
        $n['published_at'] = $c['published_at'];
        if (!is_string($c['content'] ?? null)) throw $mal('content');
        if (!is_string($c['language'] ?? null) || !preg_match('/^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$/', $c['language'])) throw $mal('language debe ser una etiqueta BCP 47 (o und)');
        if (array_key_exists('bot', $c) && !is_bool($c['bot'])) throw $mal('bot');
        $n['bot'] = !empty($c['bot']);
        if (array_key_exists('in_reply_to', $c)) {
            if (!is_string($c['in_reply_to']) || strlen($c['in_reply_to']) > 255 || !preg_match('/^[^@\s]+@(.+)$/su', $c['in_reply_to'], $pm)) throw $mal('in_reply_to');
            $n['in_reply_to'] = $c['in_reply_to']; $n['parent_domain'] = $pm[1];
            // respuesta a un comentario de Deltha (OEP-cross-origin-replies): solo si se acordo, y con la misma noticia que el padre
            if ($pm[1] === oncf_domain()) {
                if (empty($peer['cross_replies'])) throw new OncfError(400, 'unsupported_capability', 'las respuestas a comentarios de otro sitio no estan acordadas');
                $lp = oncf_local_por_id($pdo, $c['in_reply_to']);
                if ($lp && $lp['news_url'] !== $n['news_url']) throw $mal('news_url no es la del comentario al que responde');
            }
        }
    } else {   // update
        $tipo = $a['update_type'] ?? null;
        if (!in_array($tipo, ['content', 'votes'], true)) throw $mal('update_type debe ser content o votes');
        if ($tipo === 'votes' && !$admitida) throw new OncfError(400, 'unsupported_capability', 'Deltha no admite actualizaciones de votos');
        $ok = $tipo === 'content' ? ['id', 'content', 'language', 'comment_url', 'images', 'videos', 'links', 'updated_at'] : ['id', 'upvotes', 'downvotes'];
        foreach ($std as $f) if (array_key_exists($f, $c) && !in_array($f, $ok, true)) throw $mal("$f no se puede cambiar en una actualizacion de " . ($tipo === 'content' ? 'contenido' : 'votos'));
        $n['update_type'] = $tipo;
        if ($tipo === 'content') {
            if (!array_key_exists('updated_at', $c)) throw $mal('falta updated_at');
            if (count(array_intersect(array_keys($c), ['content', 'language', 'comment_url', 'images', 'videos', 'links'])) < 1) throw $mal('la actualizacion no cambia nada');
            if (array_key_exists('content', $c) && !is_string($c['content'])) throw $mal('content');
            if (array_key_exists('language', $c) && (!is_string($c['language']) || !preg_match('/^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$/', $c['language']))) throw $mal('language');
        } elseif (!array_key_exists('upvotes', $c) && !array_key_exists('downvotes', $c)) throw $mal('faltan los votos');
    }
    foreach (['upvotes', 'downvotes'] as $f) if (array_key_exists($f, $c)) { if (!is_int($c[$f]) || $c[$f] < 0) throw $mal($f); $n[$f] = $c[$f]; }
    foreach (['content', 'language'] as $f) if (array_key_exists($f, $c)) $n[$f] = $c[$f];
    if (isset($n['content']) && mb_strlen($n['content']) > ONCF_MAX_CONTENT) throw new OncfError(413, 'payload_too_large', 'content pasa de 20.000 caracteres');
    if (array_key_exists('comment_url', $c)) { if ($c['comment_url'] !== null && !$esUrl($c['comment_url'])) throw $mal('comment_url'); $n['comment_url'] = $c['comment_url']; }
    if (array_key_exists('updated_at', $c)) { $n['updated_ts'] = oncf_ts_parse($c['updated_at']); if ($n['updated_ts'] === null) throw $mal('updated_at'); $n['updated_at'] = $c['updated_at']; }
    foreach (['images' => 10, 'videos' => 5, 'links' => 10] as $f => $max) {
        if (!array_key_exists($f, $c)) continue;
        if (!is_array($c[$f]) || !array_is_list($c[$f])) throw $mal($f);
        if (count($c[$f]) > $max) throw new OncfError(413, 'payload_too_large', "demasiados $f");
        $n[$f] = [];
        foreach ($c[$f] as $it) {
            if (!is_array($it) || !$esUrl($it['url'] ?? null)) throw $mal("$f: url");
            if ($f !== 'links' && (!is_string($it['mime_type'] ?? null) || !preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', $it['mime_type']))) throw $mal("$f: mime_type");
            $x = ['url' => $it['url']];
            foreach (['mime_type', 'title', 'alt', 'description'] as $k) if (is_string($it[$k] ?? null)) $x[$k] = mb_substr($it[$k], 0, 500);
            $n[$f][] = $x;
        }
    }
    // extension de KillBait (y campo estandar de un borrador futuro): avatar del autor. Si no vale, se ignora sin rechazar nada.
    $av = $c['author_avatar_url'] ?? ($c['x_ext']['author_avatar_url'] ?? null);
    if ($esUrl($av)) $n['avatar_url'] = $av;
    return $n;
}

/** Aplica un create o un update que ya esta en cabeza de su secuencia. Consume la secuencia pase lo que pase. */
function oncf_procesa(PDO $pdo, array $peer, array $n, string $op, int $seq, string $opid, array &$despues): array {
    $sender = (string)$peer['domain']; $cid = $n['id'];
    $pdo->prepare("UPDATE oncf_streams SET watermark = GREATEST(watermark, ?) WHERE oncf_id = ?")->execute([$seq, $cid]);
    $silencio = oncf_res(200, 'accepted', 'success', $opid);   // lo mismo se haya publicado o no: no se revela la moderacion (10)
    $suprime = function () use ($pdo, $cid) { $pdo->prepare("UPDATE oncf_streams SET suppressed = 1 WHERE oncf_id = ?")->execute([$cid]); };
    if ($op === 'create') {
        $q = $pdo->prepare("SELECT 1 FROM oncf_blocks WHERE domain = ? AND author_id = ?"); $q->execute([$sender, $n['author_id']]);
        if ($q->fetchColumn()) { $suprime(); return $silencio; }
        $gone = 0;
        if (isset($n['in_reply_to'])) {
            $pd = $n['parent_domain'];
            if ($pd === $sender) {
                $q = $pdo->prepare("SELECT 1 FROM oncf_comments WHERE oncf_id = ?"); $q->execute([$n['in_reply_to']]);
                if (!$q->fetchColumn()) {
                    $q = $pdo->prepare("SELECT deleted FROM oncf_streams WHERE oncf_id = ?"); $q->execute([$n['in_reply_to']]);
                    if ((int)$q->fetchColumn() === 1) $gone = 1; else { $suprime(); return oncf_res(200, 'ignored', 'reply_target_unknown', $opid); }
                }
            } elseif ($pd === oncf_domain()) {
                $lp = oncf_local_por_id($pdo, $n['in_reply_to']);
                if (!$lp) { $suprime(); return oncf_res(200, 'ignored', 'reply_target_unknown', $opid); }
                if (!empty($lp['deleted'])) $gone = 1;
            } else { $suprime(); return oncf_res(200, 'ignored', 'reply_target_unknown', $opid); }   // padre de un tercer sitio
        }
        $media = array_filter(['images' => $n['images'] ?? [], 'videos' => $n['videos'] ?? [], 'links' => $n['links'] ?? []]);
        $pdo->prepare("INSERT INTO oncf_comments (oncf_id, domain, author_id, author_name, content, language, published_at, published, updated_at, comment_url, in_reply_to, parent_gone, bot, avatar_url, media, upvotes, downvotes, news_url, news_key)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$cid, $sender, $n['author_id'], $n['author_name'], $n['content'], $n['language'], $n['published_at'], date('Y-m-d H:i:s', min($n['published_ts'], time())),
                       $n['updated_at'] ?? null, $n['comment_url'] ?? null, $n['in_reply_to'] ?? null, $gone, (int)$n['bot'], $n['avatar_url'] ?? null,
                       $media ? oncf_json($media) : null, $n['upvotes'] ?? null, $n['downvotes'] ?? null, $n['news_url'], mb_substr(url_key($n['news_url']), 0, 255)]);
        $rc = (int)$pdo->lastInsertId();
        oncf_proyecta($pdo, $rc, $despues);
        return $silencio;
    }
    // update
    $q = $pdo->prepare("SELECT * FROM oncf_comments WHERE oncf_id = ? FOR UPDATE"); $q->execute([$cid]);
    if (!($rc = $q->fetch())) return $silencio;   // alta suprimida o ignorada: no se crea nada ahora
    $q = $pdo->prepare("SELECT 1 FROM oncf_blocks WHERE domain = ? AND author_id = ?"); $q->execute([$sender, $rc['author_id']]);
    if ($q->fetchColumn()) return $silencio;
    if ($n['update_type'] === 'votes') {
        $pdo->prepare("UPDATE oncf_comments SET upvotes = COALESCE(?, upvotes), downvotes = COALESCE(?, downvotes) WHERE rc_id = ?")->execute([$n['upvotes'] ?? null, $n['downvotes'] ?? null, $rc['rc_id']]);
        return $silencio;
    }
    $pub = oncf_ts_parse((string)$rc['published_at']); $ant = $rc['updated_at'] ? oncf_ts_parse((string)$rc['updated_at']) : null;
    if ($n['updated_ts'] < $pub || ($ant !== null && $n['updated_ts'] < $ant)) return oncf_res(400, 'rejected', 'invalid_request', $opid, ['reason' => 'updated_at retrocede']);
    $media = (array)json_decode((string)$rc['media'], true);
    foreach (['images', 'videos', 'links'] as $f) if (array_key_exists($f, $n)) { if ($n[$f]) $media[$f] = $n[$f]; else unset($media[$f]); }
    $set = ['updated_at = ?', 'media = ?']; $args = [$n['updated_at'], $media ? oncf_json($media) : null];
    foreach (['content', 'language'] as $f) if (array_key_exists($f, $n)) { $set[] = "$f = ?"; $args[] = $n[$f]; }
    if (array_key_exists('comment_url', $n)) { $set[] = 'comment_url = ?'; $args[] = $n['comment_url']; }
    if (isset($n['avatar_url'])) { $set[] = 'avatar_url = ?'; $args[] = $n['avatar_url']; }
    $args[] = $rc['rc_id'];
    $pdo->prepare("UPDATE oncf_comments SET " . implode(', ', $set) . " WHERE rc_id = ?")->execute($args);
    if (!empty($rc['comment_id']) && array_key_exists('content', $n))   // la copia del hilo, si sigue a la vista (lo que un moderador retiro aqui no vuelve)
        $pdo->prepare("UPDATE comments SET content = ?, edited_at = NOW() WHERE comment_id = ? AND oncf = 1 AND deleted = 0 AND status IN ('ok','pending_mod')")->execute([oncf_recorta($n['content']), $rc['comment_id']]);
    return $silencio;
}
/** Texto para comments.content (TEXT, 64 KB): el comentario entero vive en oncf_comments; la copia se corta sin partir un caracter. */
function oncf_recorta(string $s): string { return strlen($s) <= 60000 ? $s : mb_strcut($s, 0, 60000, 'UTF-8') . '…'; }

/** Borrado (7.4): se aplica ya, haya o no llegado el alta, y deja lapida para siempre. */
function oncf_aplica_delete(PDO $pdo, string $cid, string $sender, int $seq, string $opid, array &$despues): void {
    $pdo->prepare("UPDATE oncf_streams SET deleted = 1, delete_seq = ?, watermark = GREATEST(watermark, ?) WHERE oncf_id = ?")->execute([$seq, $seq, $cid]);
    $pdo->prepare("UPDATE oncf_ops SET state = 'final', http = 200, status = 'ignored', code = 'comment_deleted', details = NULL, payload = NULL, processed = NOW()
                    WHERE sender = ? AND oncf_id = ? AND state IN ('pendiente','caducada') AND operation_id <> ?")->execute([$sender, $cid, $opid]);
    $q = $pdo->prepare("SELECT rc_id, comment_id FROM oncf_comments WHERE oncf_id = ?"); $q->execute([$cid]);
    if (!($rc = $q->fetch())) return;
    $pdo->prepare("DELETE FROM oncf_comments WHERE rc_id = ?")->execute([$rc['rc_id']]);
    if (empty($rc['comment_id'])) return;
    $lid = (int)$rc['comment_id'];
    $q = $pdo->prepare("SELECT status FROM comments WHERE comment_id = ? AND oncf = 1"); $q->execute([$lid]);
    $st = (string)$q->fetchColumn();
    // la copia del hilo: fuera texto y firma. Si tiene respuestas queda el hueco («comentario eliminado»); si no, desaparece.
    $pdo->prepare("UPDATE comments SET content = ?, content_orig = NULL, alias = ?, deleted = 1, image = NULL WHERE comment_id = ? AND oncf = 1")->execute([ONCF_BORRADO_TXT, '—', $lid]);
    if ($st === 'ok') { $despues[] = function () use ($pdo, $lid) { comment_purge($pdo, $lid); }; return; }
    // no estaba a la vista (esperaba a un moderador, o ya se habia retirado): no cuenta en el hilo, asi que no pasa por
    // comment_purge(), que restaria uno al contador. Si esperaba, queda retirado y sale de la cola de /moderacion.
    if ($st === 'pending_mod') {
        $pdo->prepare("UPDATE comments SET status = 'rejected' WHERE comment_id = ? AND status = 'pending_mod'")->execute([$lid]);
        try { $pdo->prepare("DELETE FROM mod_queue WHERE item_type = 'comment' AND ref_id = ? AND reason = 'premod'")->execute([$lid]); } catch (Throwable $e) {}
    }
}

/** Pone un comentario ajeno en el hilo del envio que enlaza su noticia, si lo hay y esta abierto. Si no, queda guardado y
 *  oncf_proyecta_pendientes() (cron) lo coloca cuando alguien envie esa noticia. */
function oncf_proyecta(PDO $pdo, int $rc_id, array &$despues): bool {
    $q = $pdo->prepare("SELECT * FROM oncf_comments WHERE rc_id = ?"); $q->execute([$rc_id]);
    if (!($rc = $q->fetch()) || !empty($rc['comment_id'])) return false;
    if (!($s = oncf_story_de($pdo, (string)$rc['news_url']))) return false;
    $sid = (int)$s['story_id'];
    $parent = null; $root = null;
    if (!empty($rc['in_reply_to']) && empty($rc['parent_gone'])) {
        if (str_ends_with((string)$rc['in_reply_to'], '@' . oncf_domain())) $pl = (int)(oncf_local_por_id($pdo, (string)$rc['in_reply_to'])['comment_id'] ?? 0);
        else { $q = $pdo->prepare("SELECT comment_id FROM oncf_comments WHERE oncf_id = ?"); $q->execute([$rc['in_reply_to']]); $pl = (int)$q->fetchColumn(); }
        if ($pl) {
            $q = $pdo->prepare("SELECT comment_id, root_id, user_id FROM comments WHERE comment_id = ? AND story_id = ? AND status IN ('ok','pending_mod')"); $q->execute([$pl, $sid]);   // el padre puede estar esperando a un moderador (premoderacion del par)
            if ($pr = $q->fetch()) { $parent = $pr; $root = $pr['root_id'] ?: (int)$pr['comment_id']; }
        }
    }
    $alias = oncf_alias((string)$rc['author_name'], (string)$rc['domain']);
    // premoderacion del par (migra-242): entra como pending_mod, no cuenta en el hilo ni avisa a nadie, y espera en /moderacion
    // a que un moderador lo apruebe (mod_unhide lo publica y suma el contador) o lo retire. Igual que lo de los anonimos.
    $premod = oncf_premod($pdo, (string)$rc['domain']);
    $pdo->prepare("INSERT INTO comments (story_id, parent_id, root_id, user_id, alias, anon_key, aura, content, status, oncf, created, edited_at) VALUES (?,?,?,NULL,?,NULL,?,?,?,1,?,?)")
        ->execute([$sid, $parent ? (int)$parent['comment_id'] : null, $root, $alias, (float)cfg('aura_anon', 5), oncf_recorta((string)$rc['content']), $premod ? 'pending_mod' : 'ok', $rc['published'],
                   $rc['updated_at'] ? date('Y-m-d H:i:s', min((int)oncf_ts_parse((string)$rc['updated_at']), time())) : null]);
    $lid = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE oncf_comments SET comment_id = ? WHERE rc_id = ?")->execute([$lid, $rc_id]);
    if ($premod) {
        if (function_exists('mod_premod')) mod_premod($pdo, 'comment', $lid, 'ok', 'premoderación: llega de ' . $rc['domain'] . ', pendiente de que lo apruebe un moderador', (string)$rc['domain']);
        return true;
    }
    $pdo->prepare("UPDATE stories SET comments = comments + 1 WHERE story_id = ?")->execute([$sid]);
    $content = (string)$rc['content'];
    $despues[] = function () use ($pdo, $sid, $lid, $alias, $content, $parent) {
        story_touch($pdo, $sid);
        if (function_exists('mod_enqueue')) mod_enqueue($pdo, 'comment', $lid);   // posmoderacion: la IA local lo revisa despues, como a cualquiera
        // avisos: al autor del comentario respondido y a quien sigue el hilo. Las @menciones de fuera no avisan a nadie.
        if (function_exists('avisos_comment')) avisos_comment($pdo, ['comment_id' => $lid, 'story_id' => $sid, 'user_id' => null, 'alias' => $alias, 'content' => str_replace('@', "@\u{200B}", $content), 'parent_id' => $parent ? (int)$parent['comment_id'] : null], $parent ?: null, [], true);
    };
    return true;
}
/** ¿Lo que llega de ese sitio espera a un moderador antes de publicarse? (oncf_peers.premod, migra-242). Es cosa de Deltha:
 *  no forma parte del acuerdo ni se le dice al otro sitio, que recibe la misma respuesta de siempre. */
function oncf_premod(PDO $pdo, string $domain): bool { return !empty(oncf_peer($pdo, $domain)['premod']); }
/** Firma visible de un comentario ajeno en comments.alias (48 caracteres): «nombre (dominio)», recortando el nombre si no cabe.
 *  Hasta la migra-243 era nombre@dominio, que se leia como una direccion de correo o una mencion. */
function oncf_alias(string $name, string $domain): string {
    $name = trim(preg_replace('/\s+/u', ' ', $name)) ?: 'Anonymous';
    $hueco = max(4, 45 - mb_strlen($domain));
    return mb_substr(mb_strlen($name) > $hueco ? mb_substr($name, 0, $hueco - 1) . '…' : $name, 0, $hueco) . ' (' . mb_substr($domain, 0, 41) . ')';
}
/** Cron: comentarios ajenos guardados sin envio, por si ya ha llegado su noticia a Deltha (los de los ultimos 30 dias). */
function oncf_proyecta_pendientes(PDO $pdo, int $max = 100): int {
    $n = 0;
    $rows = $pdo->query("SELECT rc_id FROM oncf_comments WHERE comment_id IS NULL AND received > NOW() - INTERVAL 30 DAY ORDER BY (in_reply_to IS NOT NULL), rc_id LIMIT " . (int)$max)->fetchAll();
    foreach ($rows as $r) {
        $despues = [];
        $pdo->beginTransaction();
        try { $ok = oncf_proyecta($pdo, (int)$r['rc_id'], $despues); $pdo->commit(); }
        catch (Throwable $e) { $pdo->rollBack(); error_log('oncf_proyecta: ' . $e->getMessage()); continue; }
        if ($ok) { $n++; oncf_despues($pdo, $despues); }
    }
    return $n;
}
/** Comentario de Deltha exportado, por su id publico (<uuid>@dominio). */
function oncf_local_por_id(PDO $pdo, string $oncf_id): ?array {
    $uuid = substr($oncf_id, 0, -strlen('@' . oncf_domain()));
    $q = $pdo->prepare("SELECT * FROM oncf_local WHERE uuid = ?"); $q->execute([$uuid]);
    return $q->fetch() ?: null;
}

/* ---- lote (9) -------------------------------------------------------------------------------------------------------------- */
function oncf_in_batch(PDO $pdo, array $peer, stdClass $obj): array {
    $ops = $obj->operations ?? null;
    if (!is_array($ops) || !array_is_list($ops) || !$ops) throw new OncfError(400, 'invalid_request', 'operations debe ser una lista con algo dentro');
    if (count($ops) > 100) throw new OncfError(413, 'payload_too_large', 'mas de 100 operaciones');
    $ids = [];
    foreach ($ops as $o) {
        if (!$o instanceof stdClass) throw new OncfError(400, 'invalid_request', 'cada entrada debe ser un objeto');
        if (in_array($o->operation ?? null, ['federation.pause', 'federation.resume', 'federation.request', 'federation.confirm', 'federation.cancel'], true)) throw new OncfError(400, 'invalid_request', 'eso no va en un lote');
        if (oncf_es_uuid($o->operation_id ?? null)) { if (isset($ids[$o->operation_id])) throw new OncfError(400, 'invalid_request', 'operation_id repetido en el lote'); $ids[$o->operation_id] = 1; }
    }
    $results = [];
    foreach ($ops as $i => $o) {
        try { [$http, $b] = oncf_in_op($pdo, $peer, $o, null); }
        catch (OncfError $e) { $http = $e->http; $b = oncf_err_body($e, oncf_es_uuid($o->operation_id ?? null) ? $o->operation_id : null); }
        $r = ['index' => $i, 'http_status' => $http, 'status' => $b['status'], 'code' => $b['code']];
        if (isset($b['operation_id'])) $r['operation_id'] = $b['operation_id'];
        if (!empty($b['details'])) $r['details'] = $b['details'];
        if (isset($b['retry_after'])) $r['retry_after'] = $b['retry_after'];
        $results[] = $r;
    }
    return [200, ['status' => 'processed', 'code' => 'batch_processed', 'results' => $results]];
}

/* ---- control: pausa y reanudacion (16) ------------------------------------------------------------------------------------- */
function oncf_in_control(PDO $pdo, array $peer, stdClass $obj): array {
    $a = oncf_arr($obj); $sender = (string)$peer['domain'];
    $opid = $a['operation_id'] ?? null; $cs = $a['control_sequence'] ?? null; $op = $a['operation'] ?? null;
    if (!oncf_es_uuid($opid) || !in_array($op, ['federation.pause', 'federation.resume'], true) || !is_int($cs) || $cs < 1
        || !is_string($a['reason'] ?? null) || oncf_ts_parse($a['timestamp'] ?? null) === null || isset($a['comment_id']) || isset($a['sequence'])) throw new OncfError(400, 'invalid_request', 'mensaje de control no valido');
    $fp = oncf_fingerprint($obj);
    $pdo->beginTransaction();
    try {
        if ($row = oncf_op_get($pdo, $sender, $opid, true)) {
            $pdo->commit();
            return hash_equals((string)$row['fingerprint'], $fp) ? oncf_op_res($row) : oncf_res(409, 'rejected', 'duplicate_operation_conflict', $opid);
        }
        $q = $pdo->prepare("SELECT ctl_seq_in FROM oncf_peers WHERE peer_id = ? FOR UPDATE"); $q->execute([$peer['peer_id']]);
        if ($cs <= (int)$q->fetchColumn()) $res = oncf_res(200, 'ignored', 'stale_operation', $opid);
        else {
            $pdo->prepare("UPDATE oncf_peers SET ctl_seq_in = ?, peer_out_status = ? WHERE peer_id = ?")->execute([$cs, $op === 'federation.pause' ? 'paused' : 'active', $peer['peer_id']]);
            $res = oncf_res(200, 'processed', 'success', $opid);
        }
        oncf_op_put($pdo, $sender, $opid, $fp, 'control', null, null, 'final', $res);
        $pdo->commit();
        return $res;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/* ---- negociacion que llega: federation.request / confirm / cancel (13.3) --------------------------------------------------- */
/** Respuesta al sondeo de la solicitud original, segun su estado de ahora. */
function oncf_req_res(array $r): array {
    $map = ['pending' => [202, 'pending', 'federation_pending'], 'accepted' => [202, 'pending', 'federation_accepted'], 'confirmed' => [200, 'processed', 'federation_confirmed'],
            'rejected' => [200, 'rejected', 'federation_rejected'], 'expired' => [200, 'rejected', 'federation_expired'], 'cancelled' => [200, 'rejected', 'federation_cancelled']];
    [$http, $status, $code] = $map[$r['state']];
    $b = ['status' => $status, 'operation_id' => $r['operation_id'], 'code' => $code, 'requesting_domain' => $r['peer_domain'], 'responding_domain' => oncf_domain(),
          'request_state' => $r['state'], 'expires_at' => oncf_utc_txt($r['expires_at'])];
    if (in_array($r['state'], ['accepted', 'confirmed'], true)) { $b['agreement_id'] = $r['agreement_id']; $b['approved_at'] = oncf_utc_txt($r['approved_at']); }
    if (!in_array($r['state'], ['pending', 'accepted'], true)) $b['decided_at'] = oncf_utc_txt($r['decided_at']);
    if ($r['state'] === 'confirmed') $b['relationship_id'] = $r['operation_id'];
    if ($http === 202) $b['retry_after'] = 300;
    if ($c = oncf_contactos()) $b['contact_emails'] = $c;
    return [$http, $b];
}
/** Caduca la solicitud si ya paso su plazo (30 dias desde que se admitio). Devuelve la fila al dia. */
function oncf_req_caduca(PDO $pdo, array $r): array {
    if (in_array($r['state'], ['pending', 'accepted'], true) && $r['expires_at'] !== null && strtotime($r['expires_at'] . ' UTC') <= time()) {
        $pdo->prepare("UPDATE oncf_requests SET state = 'expired', decided_at = expires_at WHERE req_id = ? AND state IN ('pending','accepted')")->execute([$r['req_id']]);
        $r['state'] = 'expired'; $r['decided_at'] = $r['expires_at'];
    }
    return $r;
}
function oncf_req_in(PDO $pdo, string $sender, string $opid, bool $lock = false): ?array {
    $q = $pdo->prepare("SELECT * FROM oncf_requests WHERE direction = 'in' AND peer_domain = ? AND operation_id = ?" . ($lock ? ' FOR UPDATE' : '')); $q->execute([$sender, $opid]);
    return $q->fetch() ?: null;
}
function oncf_in_fedreq(PDO $pdo, string $sender, stdClass $obj): array {
    $a = oncf_arr($obj);
    $op = $a['operation'] ?? null; $opid = $a['operation_id'] ?? null;
    if (!in_array($op, ['federation.request', 'federation.confirm', 'federation.cancel'], true) || !oncf_es_uuid($opid)) throw new OncfError(400, 'invalid_request', 'operation u operation_id');
    if (($a['requesting_domain'] ?? null) !== $sender || ($a['target_domain'] ?? null) !== oncf_domain()) throw new OncfError(400, 'invalid_request', 'requesting_domain o target_domain');
    foreach (['comment_id', 'sequence', 'control_sequence', 'comment'] as $f) if (array_key_exists($f, $a)) throw new OncfError(400, 'invalid_request', "$f no va en este mensaje");
    $fp = oncf_fingerprint($obj);
    $pdo->prepare("SELECT GET_LOCK(?, 15)")->execute(['oncf:neg:' . $sender]);
    try {
        $pdo->beginTransaction();
        // el mismo mensaje otra vez: su resultado guardado (o, si es la solicitud, su estado de ahora)
        if ($row = oncf_op_get($pdo, $sender, $opid, true)) {
            if (!hash_equals((string)$row['fingerprint'], $fp)) { $pdo->commit(); return oncf_res(409, 'rejected', 'duplicate_operation_conflict', $opid); }
            if ($row['kind'] === 'fed.request' && ($r = oncf_req_in($pdo, $sender, $opid, true))) { $r = oncf_req_caduca($pdo, $r); $pdo->commit(); return oncf_req_res($r); }
            $pdo->commit();
            [$http, $b] = oncf_op_res($row);
            $d = (array)($b['details'] ?? []); unset($b['details']);
            return [$http, $b + $d];
        }
        if ($op === 'federation.request') {
            if (isset($a['request_operation_id']) || isset($a['agreement_id'])) throw new OncfError(400, 'invalid_request', 'la solicitud no lleva request_operation_id ni agreement_id');
            $mails = $a['contact_emails'] ?? [];
            if (!is_array($mails) || !array_is_list($mails) || count($mails) > 5) throw new OncfError(400, 'invalid_request', 'contact_emails');
            foreach ($mails as $m) if (!is_string($m) || mb_strlen($m) > 254 || preg_match('/[\r\n]/', $m)) throw new OncfError(400, 'invalid_request', 'contact_emails');
            if (cfg('oncf_auto_requests', '1') !== '1') throw new OncfError(503, 'federation_requests_disabled');
            $peer = oncf_peer($pdo, $sender);
            if ($peer && in_array($peer['status'], ['activa', 'preparada'], true)) { $res = oncf_res(409, 'rejected', 'federation_request_closed', $opid); oncf_op_put($pdo, $sender, $opid, $fp, 'fed.rechazo', null, null, 'final', $res); $pdo->commit(); return $res; }
            $q = $pdo->prepare("SELECT * FROM oncf_requests WHERE peer_domain = ? AND state IN ('pending','accepted') FOR UPDATE"); $q->execute([$sender]);
            foreach ($q->fetchAll() as $o) {
                $o = oncf_req_caduca($pdo, $o);
                if (!in_array($o['state'], ['pending', 'accepted'], true)) continue;
                $pdo->commit();   // no se guarda: es un conflicto de ahora, no un resultado de este mensaje para siempre
                return oncf_res(409, 'rejected', 'federation_request_conflict', $opid, ['existing_requesting_domain' => $o['direction'] === 'in' ? $sender : oncf_domain(), 'existing_operation_id' => $o['operation_id']]);
            }
            $exp = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
            $pdo->prepare("INSERT INTO oncf_requests (direction, peer_domain, operation_id, state, expires_at, contact_emails) VALUES ('in', ?, ?, 'pending', ?, ?)")
                ->execute([$sender, $opid, $exp, $mails ? mb_substr(implode(', ', $mails), 0, 1400) : null]);
            oncf_op_put($pdo, $sender, $opid, $fp, 'fed.request', null, null, 'final', oncf_res(202, 'pending', 'federation_pending', $opid));
            $r = oncf_req_in($pdo, $sender, $opid);
            $pdo->commit();
            return oncf_req_res($r);
        }
        // confirm / cancel: se refieren a una solicitud de este mismo dominio
        $ref = $a['request_operation_id'] ?? null;
        if (!oncf_es_uuid($ref) || $ref === $opid) throw new OncfError(400, 'invalid_request', 'request_operation_id');
        if ($op === 'federation.confirm' && !oncf_es_uuid($a['agreement_id'] ?? null)) throw new OncfError(400, 'invalid_request', 'agreement_id');
        if (!($r = oncf_req_in($pdo, $sender, $ref, true))) { $pdo->commit(); throw new OncfError(404, 'not_found', 'no hay ninguna solicitud con ese identificador'); }
        $r = oncf_req_caduca($pdo, $r);
        $extra = ['request_operation_id' => $ref];
        $guarda = function (array $res) use ($pdo, $sender, $opid, $fp, $op, &$extra): array {
            $res[1]['details'] = $extra + (array)($res[1]['details'] ?? []);
            oncf_op_put($pdo, $sender, $opid, $fp, $op === 'federation.confirm' ? 'fed.confirm' : 'fed.cancel', null, null, 'final', $res);
            $pdo->commit();
            unset($res[1]['details']);
            return [$res[0], $res[1] + $extra];
        };
        if (!in_array($r['state'], ['pending', 'accepted'], true)) return $guarda(oncf_res(409, 'rejected', 'federation_request_closed', $opid));
        if ($op === 'federation.cancel') {
            $pdo->prepare("UPDATE oncf_requests SET state = 'cancelled', decided_at = UTC_TIMESTAMP() WHERE req_id = ?")->execute([$r['req_id']]);
            $extra += ['request_state' => 'cancelled', 'requesting_domain' => $sender, 'responding_domain' => oncf_domain(), 'decided_at' => oncf_ts()];
            return $guarda(oncf_res(200, 'processed', 'federation_cancelled', $opid));
        }
        if ($r['state'] === 'pending') return $guarda(oncf_res(409, 'rejected', 'federation_not_accepted', $opid));
        if ($a['agreement_id'] !== $r['agreement_id']) return $guarda(oncf_res(409, 'rejected', 'agreement_mismatch', $opid));
        $peer = oncf_peer($pdo, $sender);
        if (!$peer || (in_array($peer['status'], ['activa', 'preparada'], true) && $peer['relationship_id'] !== $ref) || $peer['agreement_id'] !== $r['agreement_id'])
            return $guarda(oncf_res(409, 'rejected', 'federation_request_closed', $opid));   // las reglas aprobadas ya no son las de esta solicitud
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare("UPDATE oncf_requests SET state = 'confirmed', decided_at = ? WHERE req_id = ?")->execute([$now, $r['req_id']]);
        $pdo->prepare("UPDATE oncf_peers SET status = 'activa', relationship_id = ?, agreement_id = ?, out_paused = 0, in_accepting = 1, prepared_until = NULL, active_since = COALESCE(active_since, NOW()), health_at = NULL WHERE peer_id = ?")
            ->execute([$ref, $r['agreement_id'], $peer['peer_id']]);
        $extra += ['request_state' => 'confirmed', 'requesting_domain' => $sender, 'responding_domain' => oncf_domain(), 'agreement_id' => $r['agreement_id'],
                   'approved_at' => oncf_utc_txt($r['approved_at']), 'decided_at' => oncf_utc_txt($now), 'relationship_id' => $ref, 'expires_at' => oncf_utc_txt($r['expires_at'])];
        return $guarda(oncf_res(200, 'processed', 'federation_confirmed', $opid));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        try { $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute(['oncf:neg:' . $sender]); } catch (Throwable $e) {}
    }
}
