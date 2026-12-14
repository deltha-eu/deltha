<?php
/** /sanciones — expediente propio y apelaciones (migra-235). Accesible tambien con un baneo activo (DDD_SANCION_OK). */
define('DDD_SANCION_OK', true);
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
$u = user();
if (!$u) redirect('/login');
$myId = (int)$u['user_id'];
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'apelar') {
    $sid = (int)post('sanction_id');
    $e = sancion_apelar($pdo, $myId, $sid, post('body'));
    if ($e === null) {
        $volver = post('volver');
        if ($volver !== '' && $volver[0] === '/' && !str_starts_with($volver, '//') && !str_contains($volver, '\\')) redirect($volver . '#s' . $sid);
        redirect('/sanciones?ok=apelada#s' . $sid);
    }
    $err = $e;
}
$bloqueo = sancion_activa($pdo, $myId);
page_header(t('Sanciones'));
echo '<div class="sanciones-page">';
if ($bloqueo) {
    echo '<p class="error sancion-bloqueo">' . h(t('Tu cuenta está bloqueada hasta el %s por una sanción. Puedes revisarla y apelarla aquí.', date('d/m/Y H:i', strtotime((string)$bloqueo['ends_at'])))) . '</p>';
}
if ($err !== '') echo '<p class="error">' . h($err) . '</p>';
if (($_GET['ok'] ?? '') === 'apelada') echo '<p class="notice">' . h(t('Apelación enviada. El equipo de moderación la revisará y te responderá.')) . '</p>';
echo '<p class="notice ayuda">' . h(t('Aquí ves todas tus sanciones y puedes apelar cada una (una sola vez). Si una apelación se acepta, la sanción se retira o se rebaja y se te devuelve el aura que corresponda.')) . '</p>';
echo sanciones_usuario_html($pdo, $myId, ['can_appeal' => true, 'volver' => '/sanciones']);
if ($bloqueo) echo '<p class="meta"><a href="/salir">' . h(t('Cerrar sesión')) . '</a></p>';
echo '</div>';
page_footer();
