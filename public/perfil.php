<?php
// con un baneo activo solo se puede abrir la pestaña «Sanciones» por GET (migra-239); el resto de pestañas redirige a /sanciones
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (string)($_GET['tab'] ?? '') === 'sanciones') define('DDD_SANCION_OK', true);
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/render.php';
require __DIR__ . '/../lib/imagen.php';
require __DIR__ . '/../lib/fuentes.php';
require __DIR__ . '/../lib/editor-lateral.php';   // el editor de «Barra lateral y menús», que aquí se abre dentro de «Aspecto»
require_once __DIR__ . '/../lib/mis-fuentes.php';  // el cuerpo de «Mis fuentes», compartido con /mis-fuentes (28/11/2026)
require_once __DIR__ . '/../lib/proponer-fuente.php';  // el formulario de proponer, que se abre dentro de la pestaña (28/11/2026)
$u = user();
if (!$u) redirect('/login');
$err = null; $ok = null; $errCom = ''; $errCorreo = false; $errClave = false;   // $errCorreo / $errClave: el error es del cambio de correo o de contraseña (se abre su desplegable)   // $errCom: lo que ha fallado al crear una comunidad en la pestaña «Mi selección»

$tab = (string)($_GET['tab'] ?? 'perfil');   // una pestaña por formulario (27/11/2026): cada una guarda solo sus columnas
if (!in_array($tab, ['perfil', 'aspecto', 'lectura', 'fuentes', 'sanciones'], true)) $tab = 'perfil';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('act');
    // los formularios del editor de la barra lateral (dentro de «Aspecto») guardan y vuelven aquí
    if (in_array($act, ['guardar', 'restablecer', 'rail_guardar', 'rail_restablecer', 'menu_restablecer'], true)) {
        editor_lateral_post('/perfil?tab=aspecto');
    }
    if ($act === 'proponer') {   // «Propón un medio o un substack» dentro de «Mis fuentes»: vuelve a la pestaña (28/11/2026)
        proponer_fuente_pre($pdo, $u, '/perfil?tab=fuentes&k=propuestas');   // al enviar se acaba en «Mis propuestas», con el aviso (28/11/2026)
    }
    if ($act === 'comunidad_crear') {   // crear una comunidad desde «Mis comunidades», sin salir del perfil (28/11/2026)
        $slug = '';
        $errCom = comunidad_crear($pdo, $u, community_quota($pdo, $u), $slug);
        if ($errCom === '') redirect('/perfil?tab=fuentes&k=comunidad&ok=creada&c=' . rawurlencode((string)$slug));
    }
    // Cambio de correo (migra-235, 19/12/2026): pide la dirección nueva y la contraseña, y envía un enlace de confirmación A LA NUEVA
    // (/confirmar-correo). users.email no cambia hasta que se abre; mientras, el cambio se puede cancelar. Uno cada 10 minutos.
    if ($act === 'correo' || $act === 'correo_cancelar') {
        require_once __DIR__ . '/../lib/mail.php';
        try { $q = $pdo->prepare("SELECT email, pass, email_new, email_sent FROM users WHERE user_id = ?"); $q->execute([$u['user_id']]); $row = $q->fetch(); } catch (Throwable $e) { $row = null; /* migra-235 sin aplicar */ }
        if (!$row) redirect('/perfil?tab=perfil');
        if ($act === 'correo_cancelar') {
            $pdo->prepare("UPDATE users SET email_new = NULL, email_token = NULL WHERE user_id = ?")->execute([$u['user_id']]);   // email_sent se queda: cancelar no salta la espera de 10 minutos entre peticiones
            redirect('/perfil?tab=perfil&ok=correo-cancelado#correo');
        }
        $nuevo = mb_strtolower(post('email'));
        $errCorreo = true;
        if (!password_verify(post('pass'), (string)$row['pass'])) $err = t('Contraseña incorrecta.');
        elseif (!filter_var($nuevo, FILTER_VALIDATE_EMAIL) || mb_strlen($nuevo) > 128) $err = t('Correo no válido.');
        elseif ($nuevo === mb_strtolower((string)$row['email'])) $err = t('Ese ya es tu correo.');
        elseif ($row['email_sent'] && strtotime((string)$row['email_sent']) > time() - 600) $err = t('Acabas de pedir un cambio de correo. Espera unos minutos antes de pedir otro.');
        else {
            $q = $pdo->prepare("SELECT 1 FROM users WHERE email = ? AND user_id <> ?"); $q->execute([$nuevo, $u['user_id']]);
            if ($q->fetchColumn()) $err = t('Ese correo ya lo usa otra cuenta.');
            elseif ($r = email_rejected($pdo, $nuevo)) $err = $r === email_temp_msg() ? t('No admitimos correos de ese dominio.') : html_entity_decode(strip_tags($r), ENT_QUOTES | ENT_HTML5, 'UTF-8');   // el aviso de la lista negra habla de registrarse, y aquí ya hay cuenta; los demás llevan un enlace y $err se pinta con h()
            elseif (!send_email_change($pdo, (int)$u['user_id'], $nuevo, (string)$row['email'])) $err = t('No se ha podido enviar el correo de confirmación. Inténtalo de nuevo en unos minutos o escríbenos.');
            else redirect('/perfil?tab=perfil&ok=correo#correo');
        }
    }
    // Cambio de contraseña sin salir de la cuenta (19/12/2026, pedido por Ángel: «si solo quiero cambiar la contraseña y no el correo»).
    // Hasta ahora solo se podía con el enlace de /recuperar, que exige haber salido. Pide la actual y la nueva dos veces; la sesión sigue
    // abierta y se avisa por correo, por si no ha sido su dueño.
    if ($act === 'clave') {
        $q = $pdo->prepare("SELECT email, pass FROM users WHERE user_id = ?"); $q->execute([$u['user_id']]); $row = $q->fetch();
        $nueva = post('pass');   // con post(), que recorta los espacios de los extremos: así la lee /login, y guardada sin recortar no dejaría entrar
        $errClave = true;
        if (!$row || !password_verify(post('actual'), (string)$row['pass'])) $err = t('Contraseña incorrecta.');
        elseif (strlen($nueva) < 8) $err = t('Contraseña de al menos 8 caracteres.');
        elseif ($nueva !== post('pass2')) $err = t('Las dos contraseñas no coinciden.');
        else {
            $pdo->prepare("UPDATE users SET pass = ?, reset_token = NULL, reset_sent = NULL WHERE user_id = ?")->execute([password_hash($nueva, PASSWORD_DEFAULT), $u['user_id']]);
            session_regenerate_id(true);
            require_once __DIR__ . '/../lib/mail.php';
            try { send_pass_changed((string)$row['email']); } catch (Throwable $e) { error_log('cambio de contraseña, aviso: ' . $e->getMessage()); }
            redirect('/perfil?tab=perfil&ok=clave-cambiada#clave');
        }
    }
    if ($act === 'perfil') {   // identidad, ficha pública y acceso
        $bio = mb_substr(post('bio'), 0, 160);
        $login = post('login') ?: $u['login'];
        if ($login !== $u['login']) {
            if (!preg_match('/^[a-z0-9_\-]{3,32}$/i', $login)) $err = t('Usuario: 3–32 caracteres, letras, números, guion o guion bajo.');
            else {
                $q = $pdo->prepare("SELECT 1 FROM users WHERE login = ? AND user_id <> ?"); $q->execute([$login, $u['user_id']]);
                if ($q->fetchColumn()) $err = t('Ese nombre de usuario ya está cogido.');
            }
        }
        $avatar = $u['avatar'];
        if (!empty($_FILES['photo']['name'])) {
            $new = avatar_desde_subida($_FILES['photo']);
            if (!$new) $err = t('No se pudo procesar la foto (mínimo 64×64, máximo 6 MB).');
            else { if ($avatar) @unlink(DDD_MEDIA_DIR . '/avatars/' . $avatar); $avatar = $new; }
        }
        if (post('quitar') === '1' && $avatar) { @unlink(DDD_MEDIA_DIR . '/avatars/' . $avatar); $avatar = null; }
        if (!$err) {
            $pdo->prepare("UPDATE users SET login = ?, bio = ?, avatar = ? WHERE user_id = ?")->execute([$login, $bio ?: null, $avatar, $u['user_id']]);
            try { $pdo->prepare("UPDATE users SET show_follows = ? WHERE user_id = ?")->execute([post('show_follows') === '1' ? 1 : 0, $u['user_id']]); } catch (Throwable $e) { /* migra-116 sin aplicar */ }
            try { $pdo->prepare("UPDATE users SET twofa = ? WHERE user_id = ?")->execute([post('twofa') === '1' ? 1 : 0, $u['user_id']]); } catch (Throwable $e) { /* migra-095 sin aplicar */ }
            redirect('/perfil?tab=perfil&ok=guardado');
        }
    } elseif ($act === 'aspecto') {   // skin, y las cajas y menús del editor (tema, plantilla, avisos, sin distracciones y modo hacker se guardan al pulsar)
        if (isset($_POST['theme'])) save_theme_pref(post('theme'));   // el tema se cambia con enlaces; queda por si llega un formulario antiguo
        if (isset($_POST['skin'])) save_skin_pref(post('skin'));
        if (isset($_POST['tpl'])) { require_once __DIR__ . '/../lib/template.php'; tpl_guardar(post('tpl')); }   // el template de la portada (cookie del navegador)   // la skin se elige en un desplegable de la pestaña (27/11/2026)
        // un solo «Guardar» al final: con lo de arriba se guardan también las cajas de la derecha y los menús
        // («Volver al orden de Deltha» son botones del mismo formulario y llegan como reset=; redirigen y terminan)
        $reset = ['restablecer' => 'cajas', 'rail_restablecer' => 'rail', 'menu_restablecer' => 'menus'][(string)post('reset')] ?? '';
        if ($reset !== '') editor_lateral_restablecer($reset, '/perfil?tab=aspecto');
        redirect('/perfil?tab=aspecto&ok=' . (editor_lateral_guardar_todo() ? '7#menu' : 'guardado'));
    } elseif ($act === 'lectura') {   // idioma, filtro de idiomas, portada de aterrizaje, seguir hilos propios y enlaces de fuera en pestaña nueva
        $landing = preg_match('/^((t|c):\d{1,9}|u:(medio|sub|yt|agg))$/', post('landing')) ? post('landing') : '';
        $ulang = isset(DDD_LANGS[post('ulang')]) ? post('ulang') : '';
        $mylang = post('src_mylang') === '1';   // filtrar fuentes y envios por los idiomas elegidos (vacio = el de la interfaz)
        $mlangs = fuentes_langs_post('src_langs');
        $pdo->prepare("UPDATE users SET landing = ?, lang = ? WHERE user_id = ?")->execute([$landing, $ulang, $u['user_id']]);
        fuentes_guardar_idiomas($pdo, (int)$u['user_id'], $mlangs, $mylang);
        try { $pdo->prepare("UPDATE users SET follow_own = ? WHERE user_id = ?")->execute([post('follow_own') === '1' ? 1 : 0, $u['user_id']]); } catch (Throwable $e) { /* migra-192 sin aplicar */ }
        try { $eb = post('ext_blank') === '1' ? 1 : 0; $pdo->prepare("UPDATE users SET ext_blank = ? WHERE user_id = ?")->execute([$eb, $u['user_id']]); $_SESSION['ext_blank'] = $eb; } catch (Throwable $e) { /* migra-229 sin aplicar */ }
        redirect('/perfil?tab=lectura&ok=guardado');
    }
}
if (($_GET['ok'] ?? '') === 'guardado') $ok = t('Perfil guardado.');   // palabra, para no pisar los códigos 1-7 del editor de la barra lateral
if (($_GET['ok'] ?? '') === 'clave-cambiada') $ok = t('Contraseña cambiada.');
if (($_GET['ok'] ?? '') === 'correo-cancelado') $ok = t('Cambio de correo cancelado.');
if (($_GET['ok'] ?? '') === 'correo-cambiado') $ok = t('Correo cambiado.');   // viene de /confirmar-correo
if (isset($_GET['clave'])) $ok = t('Contraseña cambiada: ya has entrado con la nueva.');   // viene de /nueva-clave
if (($_GET['ok'] ?? '') === 'creada') {   // viene de crear una comunidad en «Mi selección» (28/11/2026)
    $c = community_by_slug($pdo, (string)($_GET['c'] ?? ''));
    $ok = $c ? t('Comunidad «%s» creada: ya la sigues.', (string)$c['name']) : t('Comunidad creada: ya la sigues.');
}

$fk = $tab === 'fuentes' ? mis_fuentes_k($pdo) : '';   // antes de pintar: guarda la cookie del último tipo de fuente
page_header($tab === 'fuentes' ? mis_fuentes_label() : t('Perfil'), $tab === 'fuentes' ? 'misfuentes' : '');   // «Mi selección» con sesión; la pestaña también enciende la pieza del menú» del menú
echo "<div class=\"profile\">" . avatar((float)$u['aura'], $u['login'], $u['avatar']) . "<div><h1>" . h($u['login']) . "</h1>";
if ($u['bio']) echo "<p class=\"bio\">" . h($u['bio']) . "</p>";
echo "<p class=\"meta\">" . t('aura') . " " . number_format((float)$u['aura'], 1, ',', '') . " · <a href=\"/u/" . rawurlencode($u['login']) . "\">" . t('ver perfil público') . "</a>" . (($ml = menu_barra_links(true)) !== '' ? "<span class=\"solo-sin-rail\">$ml</span>" : '') . "</p></div></div>";   // 28/11/2026: sin «Mi selección», que ya está en los menús (y en la pestaña); el resto, en los menús o (skins sin menús) en el pie de la barra lateral. Ese pie no existe en móvil y tablet, así que ahí moderación, admin y salir vuelven a esta línea (03/12/2026)
profile_tabs($tab);
if ($err) echo "<p class=\"error\">" . h($err) . "</p>";
if ($ok)  echo "<p class=\"notice\">" . h($ok) . "</p>";
if ($tab === 'perfil') {   // lo que te identifica, el acceso y la baja (27/11/2026: un formulario por pestaña)
echo "<p class=\"notice ayuda\" data-k=\"perfil\">" . t('Tu foto y tu frase se ven en tu perfil y junto a tu nombre cuando se revela, a los %d minutos de cada aportación. Hasta entonces eres un alias con halo.', (int)cfg('ghost_minutes', 30)) . "</p>";
echo '<form class="plain" method="post" enctype="multipart/form-data"><input type="hidden" name="act" value="perfil">';
echo "" . t('<label>Nombre de usuario</label>') . "<input type=\"text\" name=\"login\" required pattern=\"[A-Za-z0-9_\\-]{3,32}\" value=\"" . h($u['login']) . "\" autocomplete=\"username\">";
echo "" . t('<label>Frase (hasta 160 caracteres)</label>') . "<input type=\"text\" name=\"bio\" maxlength=\"160\" value=\"" . h($u['bio'] ?? '') . "\">";
echo "" . t('<label>Foto</label>') . "<input type=\"file\" name=\"photo\" accept=\"image/*\">";
if ($u['avatar']) echo "<label><input type=\"checkbox\" name=\"quitar\" value=\"1\"" . t('> quitar la foto actual</label>') . "";
if (fuentes_on()) echo "<label id=\"ficha-fuentes\"><input type=\"checkbox\" name=\"show_follows\" value=\"1\"" . (show_follows($pdo, (int)$u['user_id']) ? ' checked' : '') . "> " . t('Mostrar en mi ficha los medios y substacks que sigo') . "</label><small class=\"hint\">" . t('Cualquiera que abra tu perfil público verá la lista, como quien mira a quién sigues, y podrá seguirlos también. Si la desmarcas, solo la ves tú.') . "</small>";
echo '<h3 class="sec">' . t('Acceso') . '</h3>';
// verificacion en dos pasos por correo (lib/twofa.php): casilla; a los administradores se les puede exigir desde admin -> Config (twofa_admin)
try {
    require_once __DIR__ . '/../lib/twofa.php';
    $r2 = twofa_row($pdo, (int)$u['user_id']);
    if ($r2 && twofa_email_ok((string)$r2['email'])) {
        $forz = $r2['level'] === 'admin' && twofa_admin_forced();
        echo "<label id=\"dos-pasos\">" . t('Verificación en dos pasos') . "</label><label><input type=\"checkbox\" name=\"twofa\" value=\"1\"" . ((int)$r2['twofa'] === 1 || $forz ? ' checked' : '') . ($forz ? ' disabled' : '') . "> " . t('Pedir un código por correo al entrar') . "</label>"
           . ($forz ? "<input type=\"hidden\" name=\"twofa\" value=\"1\">" : '')
           . "<small class=\"hint\">" . t('Además de la contraseña, al entrar te enviaremos un código de seis cifras a %s. Solo se pide al iniciar sesión, no en cada visita.', h(twofa_mask((string)$r2['email']))) . ($forz ? ' ' . t('Es obligatoria para administradores.') : '') . "</small>";
    }
} catch (Throwable $e) { /* migra-095 sin aplicar: sin casilla */ }
echo t('<button>Guardar</button>') . "</form>";
// correo de la cuenta y su cambio, con confirmación en la dirección nueva (migra-235, 19/12/2026). Formulario aparte: pide la contraseña
try { $q = $pdo->prepare("SELECT email, email_new, email_sent FROM users WHERE user_id = ?"); $q->execute([$u['user_id']]); $ec = $q->fetch(); } catch (Throwable $e) { $ec = null; /* migra-235 sin aplicar: sin apartado */ }
if ($ec) {
    $th = (int)cfg('token_hours', 48);
    $pend = (string)($ec['email_new'] ?? '') !== '' && $ec['email_sent'] && strtotime((string)$ec['email_sent']) >= time() - $th * 3600;
    echo '<h3 class="sec" id="correo">' . t('Correo') . '</h3>';
    echo "<p class=\"cuenta-correo\">" . t('Tu correo es %s.', '<b>' . h((string)$ec['email']) . '</b>') . "</p>";
    if ($pend) {
        echo "<p class=\"notice\">" . (($_GET['ok'] ?? '') === 'correo'
                ? t('Hemos enviado un enlace de confirmación a %s. Ábrelo para terminar el cambio; hasta entonces tu correo sigue siendo el de antes. Si no lo ves, mira en la carpeta de spam.', '<b>' . h((string)$ec['email_new']) . '</b>')
                : t('Cambio pendiente de confirmar: %s.', '<b>' . h((string)$ec['email_new']) . '</b>')) . "</p>";
        echo "<form class=\"plain\" method=\"post\" action=\"/perfil?tab=perfil\"><input type=\"hidden\" name=\"act\" value=\"correo_cancelar\"><button class=\"danger\">" . t('Cancelar el cambio') . "</button></form>";
    }
    echo "<details class=\"editbox\"" . ($errCorreo ? ' open' : '') . "><summary>" . t('Cambiar el correo') . "</summary>";
    echo "<form class=\"plain\" method=\"post\" action=\"/perfil?tab=perfil#correo\"><input type=\"hidden\" name=\"act\" value=\"correo\">";
    echo "<p class=\"hint\">" . t('Te enviaremos un enlace a la dirección nueva. El correo no cambia hasta que lo abras; el enlace vale %d horas.', $th) . "</p>";
    echo "<label>" . t('Correo nuevo') . "</label><input type=\"email\" name=\"email\" required maxlength=\"128\" autocomplete=\"off\" value=\"" . ($errCorreo ? h(post('email')) : '') . "\">";
    echo "<label>" . t('Tu contraseña, para confirmar') . "</label><input type=\"password\" name=\"pass\" required autocomplete=\"current-password\">";
    echo "<button>" . t('Enviar el enlace de confirmación') . "</button></form></details>";
}
// contraseña: cambiarla aquí, con la actual (19/12/2026). Quien la ha olvidado sigue teniendo /recuperar
echo '<h3 class="sec" id="clave">' . t('Contraseña') . '</h3>';
echo "<details class=\"editbox\"" . ($errClave ? ' open' : '') . "><summary>" . t('Cambiar la contraseña') . "</summary>";
echo "<form class=\"plain\" method=\"post\" action=\"/perfil?tab=perfil#clave\"><input type=\"hidden\" name=\"act\" value=\"clave\">";
echo "<label>" . t('Contraseña actual') . "</label><input type=\"password\" name=\"actual\" data-pw required autocomplete=\"current-password\">";
echo "<label>" . t('Contraseña nueva (mínimo 8 caracteres)') . "</label><input type=\"password\" name=\"pass\" data-pw required minlength=\"8\" autocomplete=\"new-password\">";
echo t('<label>Repite la contraseña</label>') . "<input type=\"password\" name=\"pass2\" data-pw required minlength=\"8\" autocomplete=\"new-password\">";
echo pw_toggle() . "<button>" . t('Guardar la contraseña') . "</button></form></details>";
// baja voluntaria (08/10/2026): /baja borra la cuenta; lo escrito se queda como anonimo salvo que marque la casilla. Los admin no pueden.
if (($u['level'] ?? '') !== 'admin') {
    echo '<h3 class="sec">' . t('Cuenta y baja') . '</h3>';   // el título va dentro: a un admin no se le enseña un bloque vacío
    $bm = ['pass' => t('Contraseña incorrecta.'), 'error' => t('No se ha podido borrar la cuenta. Vuelve a intentarlo o escríbenos.')][$_GET['baja'] ?? ''] ?? '';
    echo "<details class=\"editbox baja\" id=\"baja\"" . ($bm !== '' ? ' open' : '') . "><summary>" . t('Borrar mi cuenta') . "</summary>";
    if ($bm !== '') echo "<p class=\"error\">" . h($bm) . "</p>";
    echo "<form class=\"plain\" method=\"post\" action=\"/baja\" onsubmit=\"return confirm(" . json_encode(t('¿Seguro? No se puede deshacer.'), JSON_HEX_APOS | JSON_HEX_QUOT) . ")\">";
    echo "<p class=\"hint\">" . t('Se borran tu cuenta, tu correo, tu foto, tus votos, tus favoritos y tus mensajes privados; el nick queda libre. Lo que has escrito se conserva como anónimo para no dejar huecos en las conversaciones de los demás, salvo que marques la casilla.') . "</p>";
    echo "<label><input type=\"checkbox\" name=\"todo\" value=\"1\"> " . t('Borrar también todos mis envíos y comentarios (y las respuestas que cuelgan de ellos)') . "</label>";
    echo "<label>" . t('¿Por qué te vas? Nos ayuda a mejorar; puedes no contestar.') . "</label>";
    foreach (DDD_BAJA_MOTIVOS as $k => $lbl) echo "<label class=\"radio\"><input type=\"radio\" name=\"motivo\" value=\"$k\"" . ($k === '' ? ' checked' : '') . "> " . t($lbl) . "</label>";
    echo "<input type=\"text\" name=\"motivo_txt\" maxlength=\"500\" placeholder=\"" . h(t('si es otra, cuéntanos')) . "\">";
    echo "<label>" . t('Tu contraseña, para confirmar') . "</label><input type=\"password\" name=\"pass\" required autocomplete=\"current-password\">";
    echo "<button class=\"danger\">" . t('Borrar la cuenta para siempre') . "</button></form></details>";
}
} elseif ($tab === 'aspecto') {   // cómo se ve Deltha para ti
echo '<form class="plain" method="post"><input type="hidden" name="act" value="aspecto">';
// el tema, con el mismo mecanismo que «sin distracciones» y «modo hacker»: se cambia al pulsar y vuelve aquí (27/11/2026)
$th = in_array((string)($u['theme'] ?? 'auto'), ['light', 'dark'], true) ? (string)$u['theme'] : 'auto';
echo "" . t('<label>Tema</label>') . "<p class=\"prefseg\">";   // la clave lleva el <label> porque t('Tema') es «tema de un envío» («Topic» en inglés)
foreach (['auto' => t('Automático'), 'light' => t('Claro'), 'dark' => t('Oscuro')] as $k => $v) {
    echo $th === $k ? '<b>' . h($v) . '</b>' : '<a href="/cambiar-skin?t=' . $k . '">' . h($v) . '</a>';
}
echo "</p>";
// plantilla en comunidades y fuentes con la suya (migra-143) y avisos de ayuda: se cambian al pulsar, como el tema
$sp = !empty($u['skin_propio']);
$apagada = ayuda_apagada();
echo "<label>" . t('Plantilla en comunidades y fuentes') . "</label><p class=\"prefseg\">";
foreach ([['0', t('La de la comunidad/medio')], ['1', t('La mía')]] as [$v, $lbl]) {
    echo ($v === '1') === $sp ? '<b>' . h($lbl) . '</b>' : '<a href="/cambiar-skin?p=' . $v . '">' . h($lbl) . '</a>';
}
echo '</p><small class="hint">' . t('Algunas comunidades y medios se ven con su propia plantilla. Desde la cabecera de cada una puedes cambiar esto en cualquier momento.') . "</small>";
echo '<label id="avisos">' . t('Avisos de ayuda') . '</label><p class="prefseg">';
foreach ([['1', t('Sí')], ['0', t('No')]] as [$v, $lbl]) {
    echo ($v === '1') === !$apagada ? '<b>' . h($lbl) . '</b>' : '<a href="/cambiar-skin?a=' . $v . '">' . h($lbl) . '</a>';
}
echo '</p><small class="hint">' . t('Los recuadros grises que explican cada página. Cada uno se puede cerrar con su ×; apagados, no sale ninguno.') . (count(ayuda_ocultos()) && !$apagada ? ' <a href="/cambiar-skin?a=1">' . t('Volver a mostrar los %d que cerré', count(ayuda_ocultos())) . '</a>' : '') . "</small>";
// «Sin distracciones» y «modo hacker»: son del navegador, no de la cuenta; se cambian al pulsar. Van aquí, encima de las skins,
// que es donde se buscan (con la skin JSS el menú está en la barra superior y no hay rail) (27/11/2026)
editor_lateral_prefs();
editor_lateral_top_interruptor();   // «Menú superior», elegible en las skins clásicas y apagado de fábrica (03/12/2026)
// la skin, en un desplegable como el de los menús: se elige aquí y se guarda con el «Guardar» del final (27/11/2026)
$cur = (string)($u['skin'] ?? ''); if (!isset(DDD_SKINS[$cur])) $cur = '';
$descs = skin_descs();
echo '<details class="editbox" id="skins"><summary>' . t('Skin') . ' · ' . h($cur !== '' ? DDD_SKINS[$cur] : $descs['']) . '</summary>';
echo '<small class="hint">' . t('Misma portada, mismos números, distinta piel. Elige una y pulsa «Guardar», al final de la pestaña; el enlace de cada una la enseña antes de decidir.') . '</small><div class="skinlist">';
foreach ($descs as $k => $d) {
    if ($k !== '' && !isset(DDD_SKINS[$k])) continue;
    [$name, $desc] = $k === '' ? [t('La del sitio'), t('Ahora, %s; cambia si el sitio cambia', DDD_SKINS[cfg('skin_default', 'editorial')])] : [DDD_SKINS[$k], array_pad(explode(' — ', $d, 2), 2, '')[1]];
    echo "<div class=\"sk\"><label><input type=\"radio\" name=\"skin\" value=\"$k\"" . ($cur === $k ? ' checked' : '') . ">";
    echo "<i class=\"sw sw-" . ($k === '' ? cfg('skin_default', 'editorial') : $k) . "\"></i>";
    echo "<span><b>" . h($name) . "</b><small>" . h($desc) . "</small></span></label>";
    echo "<a class=\"ver\" href=\"/?skin=" . ($k === '' ? cfg('skin_default', 'editorial') : $k) . "\">" . t('ver') . "</a></div>";
}
echo '</div></details>';
// el template, debajo de la skin y elegido igual que ella (31/12/2026, pedido por Ángel: «un apartado en Aspecto que sea Template y
// permita elegir como los skins»): cambia la portada entera y se guarda con el mismo «Guardar»
require_once __DIR__ . '/../lib/template.php';
$tcur = tpl_guardado();
echo '<details class="editbox" id="templates"><summary>Template · ' . h($tcur !== '' ? DDD_TEMPLATES[$tcur] : t('Ninguno')) . '</summary>' . tpl_selector() . '</details>';
// dos desplegables: la columna derecha por un lado y los menús por otro, dentro del mismo formulario de la pestaña (27/11/2026)
$okEd = (string)($_GET['ok'] ?? '');
echo '<details class="editbox" id="columna"' . (in_array($okEd, ['1', '2'], true) ? ' open' : '') . '><summary>' . t('Barra lateral') . '</summary>';
editor_lateral_html('/perfil?tab=aspecto', 'cajas');
echo '</details>';
// los menús propios solo donde la skin declara posiciones; en las demás skins se edita el «Menú de la izquierda» de siempre
if (editor_lateral_puede()) {
    echo '<details class="editbox" id="menus"' . (in_array($okEd, ['3', '4', '5', '6', '7'], true) ? ' open' : '') . '><summary>' . (editor_lateral_menus() ? t('Menús') : t('Menú de la izquierda')) . '</summary>';
    editor_lateral_html('/perfil?tab=aspecto', 'menus');
    echo '</details>';
}
// un solo «Guardar» al final, como antes del guardado automático (02/12/2026): lo que se ordena o marca no se manda hasta pulsarlo
echo '<p class="colbtns"><button>' . t('Guardar') . '</button></p></form>';
echo '<script src="/app/columna.js?v=' . DDD_CSS_VER . '" defer></script>';
} elseif ($tab === 'fuentes') {   // «Mis fuentes» dentro del perfil (28/11/2026): mismo cuerpo que /mis-fuentes
mis_fuentes_cuerpo($pdo, $u, $fk, '/perfil?tab=fuentes', (string)($_GET['v'] ?? ''), $errCom);
} elseif ($tab === 'sanciones') {   // expediente propio y apelaciones (migra-239); las sanciones estan siempre visibles aqui
echo '<p class="notice ayuda">' . t('Aquí figuran todas tus sanciones, también las ya cumplidas o retiradas. Puedes apelar cada una una sola vez; si se acepta, se retira o se rebaja la sanción y se te devuelve el aura que corresponda.') . '</p>';
echo sanciones_usuario_html($pdo, (int)$u['user_id'], ['can_appeal' => true, 'volver' => '/perfil?tab=sanciones']);
} else {   // lectura: qué contenido te llega
echo '<form class="plain" method="post"><input type="hidden" name="act" value="lectura">';
echo "<label>" . t('Idioma') . "</label><select name=\"ulang\"><option value=\"\">" . t('El del navegador') . "</option>";
foreach (DDD_LANGS as $k => $v) echo "<option value=\"$k\"" . (($u['lang'] ?? '') === $k ? ' selected' : '') . ">$v</option>";
echo "</select>";
if (fuentes_on()) {
    $sel = fuentes_langs_parse((string)($u['src_langs'] ?? ''));
    if (!$sel && !empty($u['src_mylang'])) $sel = [lang()];   // cuenta antigua: la casilla sola era el idioma de la interfaz
    echo "<label id=\"fuentes-idioma\"><input type=\"checkbox\" name=\"src_mylang\" value=\"1\"" . (!empty($u['src_mylang']) ? ' checked' : '') . "> " . t('Mostrar fuentes y envíos solo en estos idiomas') . "</label><div class=\"langpick\">";
    foreach (DDD_LANGS as $k => $v) echo "<label><input type=\"checkbox\" name=\"src_langs[]\" value=\"$k\"" . (in_array($k, $sel, true) ? ' checked' : '') . "> " . h($v) . "</label>";
    echo "</div><small class=\"hint\">" . t('Marca uno o varios. Si no marcas ninguno, se usa el idioma de la interfaz (%s). Dejan de salir las fuentes y envíos en los demás idiomas; los de idioma desconocido se ven siempre.', h(DDD_LANGS[lang()] ?? lang())) . "</small>";
}
echo "<label id=\"seguir-propios\"><input type=\"checkbox\" name=\"follow_own\" value=\"1\"" . (seguir_propios($pdo, (int)$u['user_id']) ? ' checked' : '') . "> " . t('Seguir hilos propios') . "</label><small class=\"hint\">" . t('Los hilos que abres se marcan solos para seguimiento: te avisamos de cada comentario nuevo que reciban.') . "</small>";
echo "<label id=\"enlaces-fuera\"><input type=\"checkbox\" name=\"ext_blank\" value=\"1\"" . (ext_blank() ? ' checked' : '') . "> " . t('Abrir en una pestaña nueva los enlaces que salen de Deltha') . "</label><small class=\"hint\">" . t('Las noticias, los vídeos y los enlaces de los comentarios que llevan a otra web se abren aparte, y Deltha se queda donde estaba. Necesita JavaScript.') . "</small>";
echo "<label id=\"aterrizar\">" . t('Al abrir Deltha, entrar en…') . "</label><select name=\"landing\"><option value=\"\"" . t('>La portada</option>')
   . (fuentes_on() ? "<option value=\"u:medio\"" . (($u['landing'] ?? '') === 'u:medio' ? ' selected' : '') . ">" . t('Mis medios') . "</option><option value=\"u:sub\"" . (($u['landing'] ?? '') === 'u:sub' ? ' selected' : '') . ">" . t('Mis substacks') . "</option>" . (fuente_kind_visible('youtube') && fuentes_activas($pdo, 'youtube') ? "<option value=\"u:yt\"" . (($u['landing'] ?? '') === 'u:yt' ? ' selected' : '') . ">" . t('Mis canales') . "</option>" : '') . (fuente_kind_visible('agregador') ? "<option value=\"u:agg\"" . (($u['landing'] ?? '') === 'u:agg' ? ' selected' : '') . ">" . t('Mis agregadores') . "</option>" : '') : '')
   . "<optgroup label=\"" . t('Un tema') . "\">";
foreach ($pdo->query("SELECT topic_id, name FROM topics ORDER BY name") as $t) echo "<option value=\"t:{$t['topic_id']}\"" . (($u['landing'] ?? '') === "t:{$t['topic_id']}" ? ' selected' : '') . ">" . h($t['name']) . "</option>";
echo "</optgroup><optgroup label=\"" . t('Una comunidad') . "\">";
foreach ($pdo->query("SELECT community_id, name FROM communities WHERE status = 'ok' ORDER BY name") as $co) echo "<option value=\"c:{$co['community_id']}\"" . (($u['landing'] ?? '') === "c:{$co['community_id']}" ? ' selected' : '') . ">" . h($co['name']) . "</option>";
echo "</optgroup></select><small class=\"hint\">" . t('Se aplica al entrar con tu cuenta y al abrir Deltha desde fuera (un marcador, la app); la pestaña Portada sigue llevando a la portada.') . "</small>";
echo t('<button>Guardar</button>') . "</form>";
if (fuentes_on()) { require_once __DIR__ . '/../lib/propuestas.php'; if (fprop_puede($u)) echo "<p class=\"fprop-cta\">" . t('¿Falta alguno? <a href="%s">Propón un medio o un substack</a>.', '/proponer-fuente') . "</p>"; }
if (ghost_on() && (($gl = ghost_list($pdo, (int)$u['user_id'])) || isset($_GET['ghost']))) {
    echo "<div class=\"ghostlist\" id=\"ghost\"><h3 class=\"sec\">" . t('Silenciados') . "</h3>";
    if (isset($_GET['ghost'])) echo "<p class=\"notice\">" . ($_GET['ghost'] === 'quitado' ? t('Hecho: volvéis a veros con normalidad.') : t('Hecho: para ese usuario ya eres un Ghost, y él para ti.')) . "</p>";
    if (!$gl) echo "<p class=\"end\">" . t('No has silenciado a nadie.') . "</p>";
    foreach ($gl as $g) {
        echo "<div class=\"ulist\">" . avatar((float)$g['aura'], $g['login'], $g['avatar']) . "<div><b>" . h($g['login']) . "</b><span class=\"meta\"> · " . t('desde') . " " . h(hace($g['created'])) . "</span>";
        echo "<form class=\"inline\" method=\"post\" action=\"/ghostear\"><input type=\"hidden\" name=\"u\" value=\"" . h($g['login']) . "\"><input type=\"hidden\" name=\"act\" value=\"deshacer\"><button class=\"link\">" . t('deshacer') . "</button></form></div></div>";
    }
    if ($gl) echo "<small class=\"hint\">" . t('Ni ellos ven tu nombre ni tú el suyo; sus comentarios te salen plegados y no podéis escribiros. Nadie recibe aviso.') . "</small>";
    echo "</div>";
}
// dominios ignorados (migra-225): la lista, con una × para quitar cada uno, y el cuadro para añadir
require_once __DIR__ . '/../lib/ignorados.php';
if (ign_on($pdo)) {
    $il = ign_lista($pdo, (int)$u['user_id']);
    $id_ = h((string)($_GET['d'] ?? ''));
    $im = ['ok' => t('Hecho: ya no verás los envíos de %s en el radar ni en las portadas.', "<b>$id_</b>"), 'ya' => t('Ya ignorabas %s.', "<b>$id_</b>"),
           'quitado' => t('Hecho: vuelves a ver los envíos de %s.', "<b>$id_</b>"), 'mal' => t('Eso no es un dominio: escribe algo como ejemplo.com o pega un enlace.'),
           'tope' => t('Has llegado al máximo de %d dominios ignorados.', IGN_MAX)][(string)($_GET['ign'] ?? '')] ?? '';
    echo "<div class=\"ghostlist\" id=\"ignorados\"><h3 class=\"sec\">" . t('Dominios ignorados') . "</h3>";
    if ($im !== '') echo "<p class=\"notice\">$im</p>";
    echo "<form class=\"plain\" method=\"post\" action=\"/ignorar-dominio\"><input type=\"hidden\" name=\"act\" value=\"ignorar\">";
    echo "<input type=\"text\" name=\"d\" maxlength=\"300\" required placeholder=\"" . h(t('dominio o subdominio: ejemplo.com')) . "\" autocomplete=\"off\" autocapitalize=\"none\" spellcheck=\"false\" inputmode=\"url\">";
    echo "<button>" . t('Ignorar') . "</button></form>";
    if (!$il) echo "<p class=\"end\">" . t('No ignoras ningún dominio.') . "</p>";
    foreach ($il as $g) {
        echo "<div class=\"ulist\"><div><b>" . h($g['domain']) . "</b><span class=\"meta\"> · " . t('desde') . " " . h(hace($g['created'])) . "</span>";
        echo "<form class=\"inline\" method=\"post\" action=\"/ignorar-dominio\"><input type=\"hidden\" name=\"d\" value=\"" . h($g['domain']) . "\"><input type=\"hidden\" name=\"act\" value=\"quitar\">";
        echo "<button class=\"link\" title=\"" . h(t('dejar de ignorar %s', $g['domain'])) . "\" aria-label=\"" . h(t('dejar de ignorar %s', $g['domain'])) . "\" style=\"text-decoration:none;font-size:18px;line-height:1\">×</button></form></div></div>";
    }
    echo "<small class=\"hint\">" . t('Los envíos de estos dominios no te salen en el radar ni en las portadas. Un dominio incluye sus subdominios: «ejemplo.com» también oculta «blog.ejemplo.com». Solo te afecta a ti: nadie lo ve ni cambia los votos.') . "</small>";
    echo "</div>";
}
}

// envíos ocultos (migra-230): cuántos hay y el enlace a la lista, donde se vuelven a mostrar
if ($tab === 'lectura') {
    require_once __DIR__ . '/../lib/ocultos.php';
    if (ocu_on($pdo)) {
        $on_ = ocu_cuantos($pdo, (int)$u['user_id']);
        echo "<div class=\"ghostlist\" id=\"ocultos\"><h3 class=\"sec\">" . t('Envíos ocultos') . "</h3><div class=\"ulist\"><div>" . ($on_ > 0 ? ($on_ === 1 ? t('Tienes un envío oculto.') : t('Tienes %d envíos ocultos.', $on_)) . " · <a href=\"/ocultos\" style=\"text-decoration:underline;text-underline-offset:2px\">" . t('ver los ocultos') . "</a>" : t('No tienes envíos ocultos.')) . "</div></div>";   // .ulist: la misma sangría que las filas de «Dominios ignorados»
        echo "<small class=\"hint\">" . t('Con el botón «ocultar» de las tarjetas del radar y de las portadas, un envío deja de salirte en esas listas. Solo te afecta a ti.') . "</small></div>";
    }
}
page_footer();
