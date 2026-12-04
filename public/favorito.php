<?php
/** /favorito — guardar o quitar un envio de los favoritos del usuario (POST id, act=guardar|quitar). Sin JS: vuelve a la pagina de origen.
 *  act=etiquetas (migra-224): pone al favorito las etiquetas escritas en «tags» (lib/etiquetas.php). */
require __DIR__ . '/../lib/app.php';
$u = user();
if (!$u || $_SERVER['REQUEST_METHOD'] !== 'POST') redirect('/login');
$id = (int)post('id');
$act = in_array(post('act'), ['quitar', 'etiquetas'], true) ? post('act') : 'guardar';

try {
    $st = $pdo->prepare("SELECT status FROM stories WHERE story_id = ?");
    $st->execute([$id]);
    $status = $st->fetchColumn();
    if ($status !== false && (!in_array($status, ['pending_mod', 'rejected', 'discard'], true) || is_admin())) {
        if ($act === 'etiquetas') { require_once __DIR__ . '/../lib/etiquetas.php'; etq_guardar($pdo, (int)$u['user_id'], $id, (string)($_POST['tags'] ?? '')); }
        elseif ($act === 'guardar') $pdo->prepare("INSERT IGNORE INTO favorites (user_id, story_id) VALUES (?, ?)")->execute([$u['user_id'], $id]);
        else                    $pdo->prepare("DELETE FROM favorites WHERE user_id = ? AND story_id = ?")->execute([$u['user_id'], $id]);
    }
} catch (Throwable $e) { /* tabla aun sin crear: no romper la navegacion */ }

if (isset($_POST['ajax'])) {   // con fetch (app/scroll.js): solo el boton actualizado, sin recargar (10/10/2026). En /favoritos se recarga (el post quitado desaparece)
    require_once __DIR__ . '/../lib/render.php';
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    echo fav_link(['story_id' => $id]);
    exit;
}
// volver a la misma pagina, al post (ancla s{id}); desde /favoritos, sin ancla (el post quitado ya no esta)
$back = strtok((string)($_SERVER['HTTP_REFERER'] ?? ''), '#');
if ($act === 'etiquetas' && $back !== '' && preg_match('~^https?://' . preg_quote($_SERVER['HTTP_HOST'] ?? '', '~') . '/~i', $back)) redirect($back . "#favtags-$id");   // de vuelta a su cuadro, en /favoritos o en el hilo
if ($back === '' || !preg_match('~^https?://' . preg_quote($_SERVER['HTTP_HOST'] ?? '', '~') . '/~i', $back)) $back = "/hilo/$id";
redirect($back . (str_contains($back, '/favoritos') || isset($_POST['js']) ? '' : "#s$id"));   // con JS (app/scroll.js) sin ancla
