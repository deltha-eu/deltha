<?php
/** /confirmar-correo?u=ID&t=TOKEN — termina el cambio de correo pedido en el perfil (migra-235, 19/12/2026). El enlace llega a la dirección
 *  NUEVA; al abrirlo, users.email pasa a ser esa y el pendiente se borra. Vale config.token_hours y una sola vez. No abre sesión: quien
 *  ya la tiene vuelve a su perfil; quien no, ve el aviso y entra como siempre. Visible sin clave. */
define('DDD_PUBLIC', true);
require __DIR__ . '/../lib/app.php';
$uid = (int)($_GET['u'] ?? 0); $t = (string)($_GET['t'] ?? '');
try {
    $st = $pdo->prepare("SELECT user_id, email_new, email_token, email_sent FROM users WHERE user_id = ?");
    $st->execute([$uid]);
    $u = $st->fetch();
} catch (Throwable $e) { $u = false; /* migra-235 sin aplicar */ }
$hours = (int)cfg('token_hours', 48);
header('Cache-Control: no-store');

// primero se decide, luego se pinta: la redirección al perfil necesita que no haya salido HTML
$err = '';
if (!$u || !$u['email_token'] || (string)$u['email_new'] === '' || !preg_match('/^[a-f0-9]{32}$/', $t) || !hash_equals((string)$u['email_token'], $t)) $err = t('El enlace no es válido o ya se ha usado.');
elseif (strtotime((string)$u['email_sent']) < time() - $hours * 3600) $err = t('El enlace ha caducado: valía %d horas.', $hours);
else {
    try {
        $pdo->prepare("UPDATE users SET email = email_new, email_new = NULL, email_token = NULL, email_sent = NULL WHERE user_id = ? AND email_token = ?")->execute([$uid, $t]);
    } catch (PDOException $e) {   // uq_email: mientras estaba pendiente, otra cuenta se ha quedado con esa dirección
        $pdo->prepare("UPDATE users SET email_new = NULL, email_token = NULL, email_sent = NULL WHERE user_id = ?")->execute([$uid]);
        $err = t('Ese correo ya lo usa otra cuenta.');
    }
}
if ($err === '' && user() && (int)user()['user_id'] === $uid) redirect('/perfil?tab=perfil&ok=correo-cambiado#correo');

page_header(t('Cambiar el correo'));
if ($err !== '') echo "<p class=\"error\">" . h($err) . "</p><p class=\"end\"><a href=\"/perfil#correo\">" . t('Cambiar el correo') . "</a></p>";
else echo "<h1>" . t('Correo cambiado.') . "</h1><p class=\"end\">" . t('Desde ahora los correos de Deltha te llegarán a la dirección nueva.') . " <a href=\"/login\">" . t('entrar') . "</a></p>";
page_footer();
