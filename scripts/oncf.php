#!/usr/bin/php
<?php
/** ONCF a mano (migra-240, lib/oncf.php):
 *    php scripts/oncf.php --clave              genera la clave Ed25519 y dice que pegar en la seccion [oncf] de /etc/deltha/config.ini
 *    php scripts/oncf.php --estado             que hay puesto: dominio, clave, pares y colas
 *    php scripts/oncf.php --documento          el documento de descubrimiento tal como se publica
 *    php scripts/oncf.php --descubrir DOMINIO  lee y valida el documento de otro sitio (no apunta nada)
 *    php scripts/oncf.php --salud DOMINIO      pregunta la salud a un par ya dado de alta
 *    php scripts/oncf.php --pasada             una pasada del cron ahora (lo mismo que hace promocionar.php cada minuto)
 *    php scripts/oncf.php --vectores FICHERO   comprueba firmas y huellas con el TEST_VECTORS.json del repositorio del protocolo */
declare(strict_types=1);
$_SERVER['REQUEST_METHOD'] = 'CLI';
require __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/moderacion.php';
require_once __DIR__ . '/../lib/oncf-out.php';
$arg = $argv[1] ?? '--estado';
$val = $argv[2] ?? '';

if ($arg === '--clave') {
    if (oncf_keys()) { echo "Ya hay una clave en [oncf] de config.ini (key_id " . oncf_keys()['key_id'] . "). Cambiarla rompe las relaciones activas: no se genera otra.\n"; exit(1); }
    [$sec, $pub] = oncf_key_nueva();
    if (oncf_migrada()) $pdo->prepare("UPDATE config SET cvalue = ? WHERE ckey = 'oncf_key_created'")->execute([oncf_ts()]);
    echo "Pega esto al final de /etc/deltha/config.ini (la clave privada no debe salir de ahi):\n\n[oncf]\nkey_id = \"ed25519-1\"\nsecret_key = \"$sec\"\n\nClave publica (la que se vera en /.well-known/oncf.json): $pub\nDespues: oncf_on = 1 en admin → Config.\n";
    exit(0);
}
if ($arg === '--vectores') {
    $v = json_decode((string)@file_get_contents($val), true);
    if (!is_array($v)) { echo "No se puede leer $val\n"; exit(1); }
    $pub = []; foreach ($v['keys'] as $k) $pub[$k['domain']] = $k['public_key'];
    $fallos = 0; $n = 0;
    $ok = function (bool $c, string $q) use (&$fallos, &$n) { $n++; if (!$c) { $fallos++; echo "FALLA: $q\n"; } };
    $rq = $v['request']; $h = $rq['headers'];
    $in = oncf_sig_input($v['protocol_version'], $rq['method'], $rq['path'], $h['ONCF-Domain'], $rq['receiver_domain'], $h['ONCF-Key-Id'], $h['ONCF-Timestamp'], $h['ONCF-Nonce'], $h['ONCF-Content-Hash'], $h['ONCF-Request-Id']);
    $ok($in === $rq['canonical_utf8'], 'texto canonico de la peticion');
    $ok(hash('sha256', $rq['body_utf8']) === $h['ONCF-Content-Hash'], 'huella del cuerpo de la peticion');
    $ok(oncf_verify($in, $h['ONCF-Signature'], $pub[$h['ONCF-Domain']]), 'firma de la peticion');
    $rs = $v['response']; $hr = $rs['headers'];
    $in2 = oncf_resp_input($v['protocol_version'], (int)$rs['http_status'], $rq['method'], $rq['path'], $hr['ONCF-Domain'], $h['ONCF-Domain'], $hr['ONCF-Key-Id'], $hr['ONCF-Timestamp'], $hr['ONCF-Request-Id'], $hr['ONCF-Content-Hash']);
    $ok($in2 === $rs['canonical_utf8'], 'texto canonico de la respuesta');
    $ok(oncf_verify($in2, $hr['ONCF-Signature'], $pub[$hr['ONCF-Domain']]), 'firma de la respuesta');
    foreach ($v['fingerprints'] as $f) foreach ($f['bodies_utf8'] as $b) {
        $o = oncf_json_parse($b);
        $ok(oncf_canon($o) === $f['canonical_utf8'], 'serializacion canonica: ' . $f['description']);
        $ok(oncf_fingerprint($o) === $f['sha256'], 'huella: ' . $f['description']);
    }
    foreach ($v['federation_exchanges'] ?? [] as $x) foreach (['request', 'response'] as $lado) {
        $m = $x[$lado] ?? null; if (!is_array($m) || empty($m['headers']) || empty($m['canonical_utf8'])) continue;
        $hh = $m['headers'];
        $ok(hash('sha256', $m['body_utf8']) === $hh['ONCF-Content-Hash'], "huella del cuerpo ($lado): " . $x['description']);
        $ok(oncf_verify($m['canonical_utf8'], $hh['ONCF-Signature'], $pub[$hh['ONCF-Domain']] ?? ''), "firma ($lado): " . $x['description']);
        try { oncf_json_parse($m['body_utf8']); $ok(true, ''); } catch (Throwable $e) { $ok(false, "JSON ($lado): " . $x['description']); }
    }
    foreach (['{"a":1,"a":2}', '{"a":1.5}', '{"a":"\ud800"}', '{"a":9007199254740992}', '[1,]', '{"a":-1}'] as $malo) { try { oncf_json_parse($malo); $ok(false, "deberia rechazar $malo"); } catch (OncfError $e) { $ok(true, ''); } }
    echo $fallos ? "$fallos de $n comprobaciones fallan\n" : "OK: $n comprobaciones\n";
    exit($fallos ? 1 : 0);
}
if (!oncf_migrada()) { echo "Falta la migra-240.\n"; exit(1); }
if ($arg === '--documento') { if (!oncf_keys()) { echo "Falta la clave ([oncf] en config.ini): php scripts/oncf.php --clave\n"; exit(1); } echo json_encode(oncf_discovery_doc(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"; exit(0); }
if ($arg === '--descubrir') {
    try { $d = oncf_discovery_fetch(strtolower($val)); } catch (Throwable $e) { echo "No vale: " . $e->getMessage() . "\n"; exit(1); }
    echo "Documento valido de {$d['domain']}: versiones " . implode(', ', $d['protocol_versions']) . "; solicitudes automaticas: " . (!empty($d['supports_automatic_federation']) ? 'si' : 'no') . "\n";
    foreach ($d['capabilities'] as $k => $x) echo "  $k: " . ($x ? 'si' : 'no') . "\n";
    foreach ($d['public_keys'] as $k) echo "  clave {$k['key_id']} ({$k['status']}): {$k['public_key']}\n";
    exit(0);
}
if ($arg === '--salud') {
    if (!($p = oncf_peer($pdo, strtolower($val)))) { echo "No hay ningun par con ese dominio.\n"; exit(1); }
    $ok = oncf_health_poll($pdo, $p); $p = oncf_peer($pdo, strtolower($val));
    echo ($ok ? "Bien" : "Mal: " . $p['health_err']) . "\n" . ($p['health'] ?? '') . "\n";
    exit($ok ? 0 : 1);
}
if ($arg === '--pasada') { foreach (oncf_tick($pdo) as $l) echo "$l\n"; exit(0); }
// --estado
$k = oncf_keys();
echo "ONCF " . ONCF_VER . " · dominio " . oncf_domain() . " · oncf_on = " . cfg('oncf_on', '0') . " · clave: " . ($k ? $k['key_id'] . ' ' . oncf_b64u($k['public']) : 'FALTA (php scripts/oncf.php --clave)') . "\n";
foreach ($pdo->query("SELECT * FROM oncf_peers ORDER BY domain") as $p) echo "  par {$p['domain']}: {$p['status']}" . ($p['out_paused'] ? ', envios en pausa' : '') . ($p['in_accepting'] ? '' : ', entrada cerrada') . ', salud ' . ($p['health_ok'] ? 'bien' : 'sin confirmar' . ($p['health_err'] ? " ({$p['health_err']})" : '')) . "\n";
foreach ($pdo->query("SELECT state, COUNT(*) n FROM oncf_outbox GROUP BY state") as $r) echo "  cola de salida, {$r['state']}: {$r['n']}\n";
echo "  comentarios de otros sitios: " . $pdo->query("SELECT COUNT(*) FROM oncf_comments")->fetchColumn() . " (" . $pdo->query("SELECT COUNT(*) FROM oncf_comments WHERE comment_id IS NULL")->fetchColumn() . " sin noticia en Deltha)\n";
