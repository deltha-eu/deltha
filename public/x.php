<?php
/** /x — borradores para la cuenta de Deltha en X (migra-238, lib/x.php). Solo administradores.
 *  Cada envío que sube a portada sale aquí con el texto que propone la IA local y la cuenta de X del medio enlazado. Se confirman
 *  dos cosas, el texto y la mención, y «Abrir en X» abre el redactor de X con el tuit escrito: quien publica es la persona, en X.
 *  Deltha no publica nada en X por su cuenta (ni por la API ni manejando la web).
 *    POST act=publicar   id, texto, handle   confirma, apunta la cuenta si ha cambiado y redirige al redactor de X
 *    POST act=copiar     id, texto, handle   lo mismo, pero deja el tuit para copiarlo y pegarlo en X (cuentas delegadas)
 *    POST act=descartar  id                  lo quita de la lista
 *    POST act=devolver   id                  un publicado o descartado vuelve a pendientes
 *    POST act=cuenta     dominio, handle     apunta a mano la cuenta de un medio (vacío = sin mención) */
require __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/x.php';
$u = user();
if (!$u) redirect('/login');
if (!is_admin()) { http_response_code(403); page_header('X'); echo "<p class=\"end\">Solo administradores.</p>"; page_footer(); exit; }
header('Cache-Control: no-store');

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    mod_log_post($pdo, 'x', $err);
    $act = post('act');
    $id = (int)post('id');
    $uid = (int)$u['user_id'];
    if ($act === 'publicar' || $act === 'copiar') {   // copiar: lo mismo, pero en vez de abrir el redactor deja el tuit listo para pegarlo (cuentas delegadas)
        $q = $pdo->prepare("SELECT s.*, p.status AS x_status FROM x_posts p JOIN stories s ON s.story_id = p.story_id WHERE p.story_id = ?"); $q->execute([$id]);
        $st = $q->fetch();
        $texto = x_texto_limpio(post('texto'));
        $crudo = trim(post('handle'));
        $handle = x_handle($crudo);
        if (!$st) $err = 'Ese borrador ya no existe.';
        elseif ($texto === '') $err = 'El texto está vacío.';
        elseif ($crudo !== '' && $handle === '') $err = 'La cuenta «' . $crudo . '» no es una cuenta de X válida (letras, números y _, hasta 15).';
        elseif (mb_strlen($texto) > x_hueco($handle)) $err = 'El tuit no cabe: sobran ' . (mb_strlen($texto) - x_hueco($handle)) . ' caracteres.';
        else {
            x_cuenta_apuntar($pdo, x_dominio($st['url'] ?? ''), $handle, 'mano', $uid);   // la última confirmada es la que saldrá la próxima vez
            $final = $texto . x_cola($handle);
            $pdo->prepare("UPDATE x_posts SET status = 'publicado', final = ?, handle = ?, user_id = ?, posted_at = NOW() WHERE story_id = ?")->execute([$final, $handle, $uid, $id]);
            redirect('/x?' . ($act === 'copiar' ? 'copiar' : 'abrir') . '=' . $id);   // no directamente a x.com: la CSP del sitio (form-action 'self') corta la redirección de un formulario hacia fuera
        }
    } elseif ($act === 'descartar') {
        $pdo->prepare("UPDATE x_posts SET status = 'descartado', user_id = ? WHERE story_id = ? AND status = 'pendiente'")->execute([$uid, $id]);
        redirect('/x');
    } elseif ($act === 'devolver') {
        $pdo->prepare("UPDATE x_posts SET status = 'pendiente', posted_at = NULL, created = NOW() WHERE story_id = ? AND status <> 'pendiente'")->execute([$id]);
        redirect('/x');
    } elseif ($act === 'cuenta') {
        $dom = x_dominio('https://' . preg_replace('~^https?://~i', '', strtolower(post('dominio'))));
        $crudo = trim(post('handle'));
        $handle = x_handle($crudo);
        if ($dom === '') $err = 'Falta el dominio del medio (p. ej. jotdown.es).';
        elseif ($crudo !== '' && $handle === '') $err = 'La cuenta «' . $crudo . '» no es una cuenta de X válida.';
        else { x_cuenta_apuntar($pdo, $dom, $handle, 'mano', $uid); redirect('/x#cuentas'); }
    }
}

// «Copiar tuit» (22/12/2026): con una cuenta delegada de X (X Delega) el redactor que abre el enlace vuelve al perfil propio de quien
// pulsa; así que se deja el tuit entero, con su enlace, para copiarlo y pegarlo en la pestaña de X donde está activa la cuenta de Deltha.
if (($cp = (int)($_GET['copiar'] ?? 0)) > 0) {
    $q = $pdo->prepare("SELECT s.*, p.final FROM x_posts p JOIN stories s ON s.story_id = p.story_id WHERE p.story_id = ? AND p.status = 'publicado' AND p.final IS NOT NULL"); $q->execute([$cp]);
    if ($st = $q->fetch()) {
        $cta = ltrim(trim((string)cfg('x_cuenta', 'delthaeu')), '@');
        page_header('X');
        echo "<div class=\"admin\"><nav class=\"tabs\"><a href=\"/x\">← Borradores</a></nav><h1>Tuit listo para pegar</h1>"
           . "<p><textarea id=\"xtuit\" rows=\"5\" style=\"width:100%\" readonly>" . h((string)$st['final'] . ' ' . x_enlace($st)) . "</textarea></p>"
           . "<p><button type=\"button\" class=\"xcopiar\" data-de=\"xtuit\" data-ok=\"Copiado\">Copiar</button> <small class=\"meta\">y pégalo en X, en la pestaña donde tengas activa <b>@" . h($cta) . "</b>. La tarjeta con la foto la pone X al pegar el enlace.</small></p>"
           . "<p><a href=\"/x\">Volver a los borradores</a></p></div>";
        echo '<script src="/app/x.js?v=' . DDD_CSS_VER . '" defer></script>';
        page_footer(); exit;
    }
    redirect('/x');
}

// Paso intermedio de «Abrir en X»: una página de Deltha que salta sola al redactor de X (meta refresh, que es una navegación normal
// y no un envío de formulario) y deja el enlace a la vista por si el navegador no salta.
if (($ab = (int)($_GET['abrir'] ?? 0)) > 0) {
    $q = $pdo->prepare("SELECT s.*, p.final FROM x_posts p JOIN stories s ON s.story_id = p.story_id WHERE p.story_id = ? AND p.status = 'publicado' AND p.final IS NOT NULL"); $q->execute([$ab]);
    if ($st = $q->fetch()) {
        $url = x_intent((string)$st['final'], x_enlace($st));
        page_header('X', '', '<meta http-equiv="refresh" content="0;url=' . h($url) . '">');
        echo "<div class=\"admin\"><h1>Abriendo X…</h1><p>" . h((string)$st['final']) . " <small class=\"meta\">" . h(x_enlace($st)) . "</small></p>"
           . "<p><a class=\"xabrir\" href=\"" . h($url) . "\" rel=\"noopener noreferrer\"><b>Abrir el redactor de X</b></a> <small class=\"meta\">si no se abre solo</small> · <small class=\"meta\">se publica con la cuenta de X abierta en este navegador: que sea @" . h(ltrim(trim((string)cfg('x_cuenta', 'delthaeu')), '@')) . "</small> · <a href=\"/x\">volver a los borradores</a></p></div>";
        page_footer(); exit;
    }
    redirect('/x');
}

$fecha = fn($d) => h(date('d/m H:i', strtotime((string)$d)));
$pend = x_pendientes($pdo);
page_header('X');
echo "<div class=\"admin\"><nav class=\"tabs\"><a href=\"/admin\">← Admin</a><a href=\"/x\" class=\"on\">X</a></nav><h1>Borradores para X</h1>";
echo "<p><small>Lo que sube a portada queda aquí con el texto que propone la IA local y la cuenta de X del medio. Repasa las dos cosas y pulsa <b>Abrir en X</b>: se abre el redactor de X con el tuit escrito y lo publicas tú. Deltha no publica en X por su cuenta. "
   . "El redactor publica con <b>la cuenta de X que tengas abierta en este navegador</b>: comprueba que es <b>@" . h(ltrim(trim((string)cfg('x_cuenta', 'delthaeu')), '@')) . "</b> y no la tuya. " . (x_on() ? '' : "<b>Ahora está apagado</b> (<code>x_on</code> = 0 en Config): no entran borradores nuevos.") . "</small></p>";
if ($err !== '') echo "<p class=\"end\" style=\"color:var(--neg)\">" . h($err) . "</p>";

if (!$pend) echo "<p class=\"end\">No hay borradores pendientes.</p>";
foreach ($pend as $st) {
    $id = (int)$st['story_id'];
    $dom = x_dominio($st['url'] ?? '');
    $cta = x_cuenta_de($pdo, $dom);
    $uri = x_enlace($st);
    $nota = $dom === '' ? 'sin medio enlazado'
          : ($cta === null ? (!(int)$st['x_buscada'] && cfg('x_buscar', '1') === '1' ? 'buscando la cuenta de ' . h($dom) . '…' : 'no hay cuenta apuntada de ' . h($dom))
          : ($cta === '' ? h($dom) . ': apuntado «sin mención»' : 'última apuntada de ' . h($dom)));
    echo "<form method=\"post\" action=\"/x\" target=\"_blank\" class=\"xb\" style=\"border:1px solid var(--line,#ccc);padding:10px 12px;margin:0 0 12px\" data-url=\"" . X_URL_LEN . "\" data-max=\"" . X_MAX . "\" data-via=\"" . h(trim((string)cfg('x_via', 'vía'))) . "\">"
       . "<input type=\"hidden\" name=\"id\" value=\"$id\">"
       . "<p style=\"margin:0 0 6px\"><a href=\"/hilo/$id\"><b>" . h(titulo_plano((string)$st['title'])) . "</b></a> <small class=\"meta\">" . h((string)($st['source'] ?? '')) . " · " . $fecha($st['x_created'])
       . ($st['x_texto'] === null ? ' · <i>texto: el titular (la IA aún no ha respondido)</i>' : '') . "</small></p>"
       . "<p style=\"margin:0 0 6px\"><label>1. Texto<br><textarea name=\"texto\" rows=\"3\" style=\"width:100%\" required>" . h(x_propuesta($st)) . "</textarea></label></p>"
       . "<p style=\"margin:0 0 6px\"><label>2. Mención al medio &nbsp;@<input name=\"handle\" value=\"" . h((string)$cta) . "\" size=\"16\" maxlength=\"40\" autocomplete=\"off\" spellcheck=\"false\"></label> <small class=\"meta\">$nota · vacío = sin mención</small></p>"
       . "<p style=\"margin:0 0 6px\"><small class=\"meta\">Enlace: " . h($uri) . " · <span class=\"xn\"></span></small></p>"
       . "<p style=\"margin:0\"><button name=\"act\" value=\"publicar\">Abrir en X</button> <button name=\"act\" value=\"copiar\" formtarget=\"_self\" title=\"deja el tuit listo para copiarlo y pegarlo en X: para publicar con una cuenta delegada, que el redactor no respeta\">Copiar tuit</button> <button name=\"act\" value=\"descartar\" formtarget=\"_self\" formnovalidate>Descartar</button></p></form>";
}

echo "<h2 id=\"cuentas\">Cuentas de X de los medios</h2>";
echo "<p><small>Por dominio del enlace. La mención que se ofrece es la <b>última</b> apuntada: la que se leyó en la web del medio o la última que confirmaste al publicar.</small></p>";
echo "<form method=\"post\" action=\"/x\"><input type=\"hidden\" name=\"act\" value=\"cuenta\"><input name=\"dominio\" placeholder=\"dominio.com\" size=\"24\" required> @<input name=\"handle\" placeholder=\"cuenta (vacío = sin mención)\" size=\"24\" maxlength=\"40\"> <button>Apuntar</button></form>";
$rows = $pdo->query("SELECT c.*, us.login FROM x_cuentas c JOIN (SELECT dominio, MAX(cuenta_id) m FROM x_cuentas GROUP BY dominio) u ON u.m = c.cuenta_id LEFT JOIN users us ON us.user_id = c.user_id ORDER BY c.cuenta_id DESC LIMIT 300")->fetchAll();
if ($rows) {
    echo "<table class=\"modlog\"><tr><th>medio</th><th>cuenta</th><th>de dónde sale</th><th>cuándo</th></tr>";
    foreach ($rows as $r) {
        echo "<tr><td>" . h($r['dominio']) . "</td><td>" . ($r['handle'] !== '' ? "<a href=\"https://x.com/" . h($r['handle']) . "\" rel=\"noopener noreferrer\" target=\"_blank\">@" . h($r['handle']) . "</a>" : '<small class="meta">sin mención</small>') . "</td>"
           . "<td>" . ($r['origen'] === 'web' ? 'su web' : 'a mano' . ($r['login'] !== null ? ' (' . h($r['login']) . ')' : '')) . "</td><td>" . $fecha($r['created']) . "</td></tr>";
    }
    echo "</table>";
} else echo "<p class=\"end\">Todavía no hay ninguna.</p>";

$hechos = $pdo->query("SELECT p.*, s.title FROM x_posts p JOIN stories s ON s.story_id = p.story_id WHERE p.status IN ('publicado','descartado') ORDER BY COALESCE(p.posted_at, p.created) DESC LIMIT 30")->fetchAll();
if ($hechos) {
    echo "<h2>Últimos</h2><table class=\"modlog\"><tr><th>cuándo</th><th>envío</th><th>tuit</th><th></th></tr>";
    foreach ($hechos as $r) {
        $id = (int)$r['story_id'];
        echo "<tr><td style=\"white-space:nowrap\">" . $fecha($r['posted_at'] ?? $r['created']) . "</td><td><a href=\"/hilo/$id\">" . h(titulo_plano((string)$r['title'])) . "</a></td>"
           . "<td>" . ($r['status'] === 'publicado' ? h((string)$r['final']) : '<small class="meta">descartado</small>') . "</td>"
           . "<td><form method=\"post\" action=\"/x\"><input type=\"hidden\" name=\"id\" value=\"$id\"><button name=\"act\" value=\"devolver\" title=\"vuelve a la lista de pendientes\">devolver</button></form></td></tr>";
    }
    echo "</table><p><small>«Publicado» quiere decir que se abrió el redactor de X: si allí no llegaste a publicarlo, <i>devolver</i> lo trae de nuevo.</small></p>";
}
echo "</div>";
echo '<script src="/app/x.js?v=' . DDD_CSS_VER . '" defer></script>';   // fichero externo: la CSP (script-src 'self') bloquea los scripts en línea
page_footer();
