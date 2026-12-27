<?php
/**
 * /api/ia.php — punto de acceso unico del worker generico de IA (local/ia/ia.py), que corre en el PC de la redaccion.
 * El servidor nunca llama al PC: es el PC quien pide trabajo y devuelve resultados. lib/ia.php, migra-173.
 * Autenticacion: cabecera X-Deltha-Token = [ia] token de /etc/deltha/config.ini (si no existe, vale [mod] token;
 * vacio = API cerrada).
 *
 *   GET  ?act=ping                  -> {"ok":true,"enabled":bool}
 *   GET  ?act=tareas                -> {"tareas":{key:{kind,model,system,schema,temperature,max_tokens}}, "hash":"..."}
 *                                      (solo las activas; el worker la pide en cada pasada y se queda con el hash para saber si cambio algo)
 *   GET  ?act=lease&n=4             -> {"enabled":bool,"jobs":[{"id","task","user"}]}
 *                                      id numerico = ia_jobs; "m123" = elemento 123 de mod_queue (tarea «moderacion»: mismo flujo
 *                                      que /api/moderacion.php, lib/moderacion.php decide y la cola humana no cambia)
 *   POST ?act=result {"id","result":{...},"model","ms","tokens"}   -> {"ok":true,"status":"done|failed|ok|flag|hidden"}
 *   POST ?act=sigfrid_prueba / sigfrid_valida                         -> ensayo de Sigfrid sin tocar el Chat (ver abajo)
 *   POST ?act=fail   {"id","error"}                                 -> {"ok":true,"status":"queued|needs_human"}
 */
define('DDD_PUBLIC', 1);   // sin la puerta de la clave de acceso: la protege el token
require __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/moderacion.php';   // lib/ia.php ya lo carga app.php
require_once __DIR__ . '/../../lib/sigfrid.php';      // handler de la tarea «sigfrid» (Sigfrid conversacional, migra-187)
require_once __DIR__ . '/../../lib/x.php';            // handler de la tarea «x_post» (texto de los borradores para X, migra-238)

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function api_out(array $a, int $code = 200): never {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}

$token = trim((string)($ini['ia']['token'] ?? $ini['mod']['token'] ?? ''));
$given = (string)($_SERVER['HTTP_X_DELTHA_TOKEN'] ?? '');
if (strlen($token) < 24 || !hash_equals($token, $given)) api_out(['error' => 'no autorizado'], 403);

// ultimo contacto del worker (admin → IA y /moderacion); si sirve la moderacion, tambien cuenta como worker de moderacion
$up = $pdo->prepare("INSERT INTO config (ckey, cvalue, descr) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE cvalue = VALUES(cvalue)");
$up->execute(['ia_worker_seen', date('Y-m-d H:i:s'), 'Ultima conexion del worker generico de IA (lo escribe /api/ia.php)']);
$moderaAqui = ($t = ia_tarea($pdo, 'moderacion')) && (int)$t['enabled'] && mod_on();
if ($moderaAqui) $up->execute(['mod_worker_seen', date('Y-m-d H:i:s'), 'Ultima conexion del worker de IA local']);

$act = (string)($_GET['act'] ?? '');
$body = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) api_out(['error' => 'JSON no valido'], 400);
}

if ($act === 'ping') api_out(['ok' => true, 'enabled' => ia_on()]);

if ($act === 'tareas') {
    $out = [];
    foreach (ia_tareas($pdo) as $t) {
        if (!(int)$t['enabled']) continue;
        $schema = trim((string)$t['schema_json']) !== '' ? json_decode((string)$t['schema_json'], true) : null;
        $out[$t['task_key']] = ['kind' => $t['kind'], 'model' => (string)$t['model'], 'system' => (string)$t['system_prompt'], 'schema' => $schema,
                                'temperature' => (float)$t['temperature'], 'max_tokens' => (int)$t['max_tokens']];
    }
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    api_out(['tareas' => $out, 'hash' => substr(sha1((string)$json), 0, 12)]);
}

if ($act === 'lease') {
    $n = max(1, min(20, (int)($_GET['n'] ?? 4)));
    // Sondeo largo (migra-208, 22/11/2026): con wait=N (tope 25 s) y la cola vacia, la peticion se queda abierta y se suelta en cuanto entra
    // un trabajo, en vez de que el worker pregunte cada pocos segundos. Mientras espera solo hace dos consultas sin bloqueo cada 0,4 s.
    // Sin wait (workers anteriores) responde al momento, como siempre.
    // Si el worker se va mientras espera (se reinicia, se corta la red), no hay que reservarle nada: el trabajo se quedaria retenido hasta
    // caducar la reserva y Sigfrid diria «no he podido mirarlo». PHP solo se entera de que el otro lado colgo al escribir, asi que cada
    // segundo sale un espacio (el JSON admite espacios delante) y, si ya no hay nadie, la peticion termina sin tocar la cola.
    $wait = max(0, min(25, (int)($_GET['wait'] ?? 0)));
    if ($wait > 0) {
        @set_time_limit($wait + 30);
        ignore_user_abort(true);
        while (ob_get_level() > 0) @ob_end_flush();
        $fin = microtime(true) + $wait; $latido = microtime(true) + 1;
        $hayMod = $pdo->prepare("SELECT 1 FROM mod_queue WHERE status = 'queued' OR (status = 'processing' AND leased_until < NOW()) LIMIT 1");
        while (microtime(true) < $fin) {
            if (ia_on() && ia_hay_trabajo($pdo)) break;
            if ($moderaAqui) { $hayMod->execute(); $hay = $hayMod->fetchColumn(); $hayMod->closeCursor(); if ($hay) break; }
            if (!ia_on() && !$moderaAqui) break;
            usleep(400000);
            if (microtime(true) >= $latido) { echo ' '; @flush(); $latido = microtime(true) + 1; }
            if (connection_aborted()) exit;
        }
        echo ' '; @flush();
        if (connection_aborted()) exit;
    }
    $jobs = [];
    // Primero lo que tenga MAS prioridad que la moderacion (migra-208: la tarea «sigfrid» pasa a 10; hay una persona esperando en el Chat);
    // luego la moderacion (prioridad 9 de serie) y lo que aun quede de cupo se sirve del resto de ia_jobs
    $prioMod = (int)(ia_tarea($pdo, 'moderacion')['priority'] ?? 9);
    if ($moderaAqui && ia_on()) foreach (ia_lease($pdo, $n, $prioMod + 1) as $j) $jobs[] = $j;
    if ($moderaAqui && count($jobs) < $n) foreach (mod_lease($pdo, $n - count($jobs)) as $it)
        $jobs[] = ['id' => 'm' . $it['id'], 'task' => 'moderacion', 'user' => ($it['context'] !== '' ? "Contexto: {$it['context']}\n\n" : '') . "<texto>\n{$it['text']}\n</texto>"];
    if (ia_on() && count($jobs) < $n) foreach (ia_lease($pdo, $n - count($jobs)) as $j) $jobs[] = $j;
    api_out(['enabled' => ia_on() || $moderaAqui, 'jobs' => $jobs]);
}

// Ensayo de Sigfrid (22/11/2026), para la bateria del worker (ia.py --bateria): nada de esto escribe en el Chat ni en la cola.
//   POST ?act=sigfrid_prueba[&lang=xx] {"pregunta", "login"?}  -> lo que haria Sigfrid: {"via":"accion","accion","texto"} o {"via":"pc","user"}
//   POST ?act=sigfrid_valida[&lang=xx] {"texto", "user"}       -> que haria con esa redaccion del modelo: {"estado":"fuera|ok|rechazada","texto"}
if ($act === 'sigfrid_prueba') {
    $preg = trim((string)($body['pregunta'] ?? ''));
    if ($preg === '') api_out(['error' => 'falta pregunta'], 400);
    $u = null;
    if (($lg = trim((string)($body['login'] ?? ''))) !== '') { $q = $pdo->prepare("SELECT * FROM users WHERE login = ?"); $q->execute([$lg]); $u = $q->fetch() ?: null; }
    $t0 = microtime(true);
    $r = sigfrid_ensayo($pdo, $preg, $u);
    api_out($r + ['ms' => (int)((microtime(true) - $t0) * 1000), 'lang' => lang()]);
}
if ($act === 'sigfrid_valida') {
    api_out(sigfrid_veredicto((string)($body['texto'] ?? ''), (string)($body['user'] ?? ''), lang(), (string)cfg('sigfrid_login', 'Sigfrid')));
}

if ($act === 'result' || $act === 'fail') {
    $id = (string)($body['id'] ?? '');
    $esMod = str_starts_with($id, 'm');
    $num = (int)ltrim($id, 'm');
    if ($num <= 0) api_out(['error' => 'falta id'], 400);

    if ($act === 'fail') {
        $st = $esMod ? mod_fail($pdo, $num, (string)($body['error'] ?? '')) : ia_fallo($pdo, $num, (string)($body['error'] ?? ''));
        if ($st === null) api_out(['error' => 'ese trabajo no esta reservado (caducado o ya resuelto)'], 409);
        api_out(['ok' => true, 'status' => $st]);
    }

    $res = $body['result'] ?? null;
    if (!is_array($res)) api_out(['error' => 'falta result'], 400);
    $model = (string)($body['model'] ?? '');
    if ($esMod) {
        $q = $pdo->prepare("SELECT * FROM mod_queue WHERE item_id = ? AND status = 'processing'"); $q->execute([$num]);
        if (!($it = $q->fetch())) api_out(['error' => 'ese elemento no esta reservado (caducado o ya resuelto)'], 409);
        $cat = (string)($res['categoria'] ?? '');
        if ($cat !== 'ninguna' && !in_array($cat, MOD_CATS, true)) api_out(['error' => 'categoria desconocida: ' . mb_substr($cat, 0, 40)], 400);
        if (!is_numeric($res['confianza'] ?? null)) api_out(['error' => 'falta confianza'], 400);
        $pdo->beginTransaction();
        $st = mod_apply_verdict($pdo, $it, $res + ['modelo' => $model]);
        $pdo->commit();
        api_out(['ok' => true, 'status' => $st]);
    }
    $st = ia_aplicar($pdo, $num, $res, $model, isset($body['ms']) ? (int)$body['ms'] : null, isset($body['tokens']) ? (int)$body['tokens'] : null);
    if ($st === null) api_out(['error' => 'ese trabajo no esta reservado (caducado o ya resuelto)'], 409);
    api_out(['ok' => true, 'status' => $st]);
}

api_out(['error' => 'accion desconocida'], 400);
