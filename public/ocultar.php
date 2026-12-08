<?php
/** /ocultar — oculta un envío del radar y las portadas para el usuario, o lo vuelve a mostrar (migra-230, lib/ocultos.php).
 *  POST id + act=ocultar | mostrar. Solo registrados. Con fetch (app/scroll.js, ajax=1) al ocultar devuelve el aviso con «deshacer»
 *  que ocupa el sitio de la tarjeta; sin JS, o al mostrar de nuevo, vuelve a la página de origen. */
require __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/ocultos.php';
$u = user();
if (!$u || $_SERVER['REQUEST_METHOD'] !== 'POST') redirect('/login');
$id = (int)post('id');
$act = post('act') === 'mostrar' ? 'mostrar' : 'ocultar';
$title = '';
if (ocu_on($pdo)) {
    try {
        $st = $pdo->prepare("SELECT title, status FROM stories WHERE story_id = ?");
        $st->execute([$id]);
        if ($s = $st->fetch()) {
            $title = (string)$s['title'];
            if ($act === 'mostrar') $pdo->prepare("DELETE FROM user_hidden_stories WHERE user_id = ? AND story_id = ?")->execute([$u['user_id'], $id]);
            elseif (!in_array($s['status'], ['pending_mod', 'rejected', 'discard'], true)) $pdo->prepare("INSERT IGNORE INTO user_hidden_stories (user_id, story_id) VALUES (?, ?)")->execute([$u['user_id'], $id]);
        }
    } catch (Throwable $e) { /* no romper la navegación */ }
}
if (isset($_POST['ajax']) && $act === 'ocultar' && $title !== '') {
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    echo ocu_aviso($id, $title);
    exit;
}
$back = strtok((string)($_SERVER['HTTP_REFERER'] ?? ''), '#');
if ($back === '' || !preg_match('~^https?://' . preg_quote($_SERVER['HTTP_HOST'] ?? '', '~') . '/~i', $back)) $back = '/radar';
redirect($back);
