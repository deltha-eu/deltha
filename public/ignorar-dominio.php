<?php
/** /ignorar-dominio — añade o quita un dominio de la lista de ignorados del usuario (migra-225, lib/ignorados.php).
 *  POST d + act=ignorar   lo añade (d puede ser un dominio o un enlace entero)
 *  POST d + act=quitar    lo quita (la × de la lista)
 *  Vuelve a Perfil → Lectura (#ignorados) o, con back=/hilo/N, al hilo desde el que se pulsó. Solo registrados. Sin JS. */
require __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/ignorados.php';
$u = user();
if (!$u) redirect('/login');
$back = preg_match('~^/hilo/\d+$~', post('back')) ? post('back') : '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !ign_on($pdo)) redirect('/perfil?tab=lectura#ignorados');
$d = (string)post('d');
if (post('act') === 'quitar') {
    ign_remove($pdo, (int)$u['user_id'], $d);
    redirect($back !== '' ? $back : '/perfil?tab=lectura&ign=quitado&d=' . rawurlencode(ign_limpia($d)) . '#ignorados');
}
$r = ign_add($pdo, (int)$u['user_id'], $d);
if ($back !== '' && in_array($r, ['ok', 'ya'], true)) redirect($back);
redirect('/perfil?tab=lectura&ign=' . $r . ($r === 'ok' || $r === 'ya' ? '&d=' . rawurlencode(ign_limpia($d)) : '') . '#ignorados');
