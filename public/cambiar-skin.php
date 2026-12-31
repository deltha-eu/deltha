<?php
/** /cambiar-skin — cambio rapido desde el menu lateral: ?s=plantilla | ?t=auto|light|dark | ?l=es|en|fr | ?lset=1&ml[]=es|en (idiomas de fuentes y envios) | ?m=0|1 (casilla antigua: solo el idioma de la interfaz) | ?z=1|0|vacio (sin distracciones: siempre | nunca | solo en Originales)
 *  | ?tp=medio|revista|vacio (template de la portada) | ?k=1|0 (modo hacker) | ?p=1|0 (plantilla propia en comunidades y fuentes: la mia | la suya) | ?a=1|0 (avisos de ayuda:
 *  todos, y se reabren los cerrados | ninguno) | ?ms=1|0 (menu superior en las skins clasicas). Las cuatro ultimas sirven al perfil, donde se eligen con enlaces.
 *  Con cuenta se guarda en users (skin / theme / lang / skin_propio / help_hidden), como en el perfil. Sin cuenta, cookie de un año
 *  (ddd_skin / ddd_theme / ddd_lang / ddd_ayuda) que solo existe porque la persona la ha pedido; el valor vacio o "auto" la borra
 *  (save_skin_pref / save_theme_pref / ayuda_guardar / pref_cookie en lib/app.php; /plantilla usa las mismas).
 *  Vuelve a la pagina de origen. */
define('DDD_PUBLIC', true);
require __DIR__ . '/../lib/app.php';
$u = user();
if (isset($_GET['s'])) save_skin_pref((string)$_GET['s']);
if (isset($_GET['t'])) save_theme_pref((string)$_GET['t']);
if (isset($_GET['p']) && $u) {   // plantilla propia en comunidades y fuentes (perfil > Aspecto): 1 = la mia, 0 = la de la comunidad o el medio
    try { $pdo->prepare("UPDATE users SET skin_propio = ? WHERE user_id = ?")->execute([(string)$_GET['p'] === '1' ? 1 : 0, (int)$u['user_id']]); } catch (Throwable $e) { /* migra-143 sin aplicar */ }
}
if (isset($_GET['a'])) ayuda_guardar((string)$_GET['a'] === '1' ? [] : ['*']);   // avisos de ayuda: 1 = todos (y se reabren los cerrados), 0 = ninguno
if (isset($_GET['lset'])) {   // idiomas de fuentes y envios: la misma preferencia que el perfil (vacio = todos)
    require_once __DIR__ . '/../lib/fuentes.php';
    fuentes_guardar_idiomas($pdo, $u ? (int)$u['user_id'] : null, fuentes_langs_field('ml', $_GET));
}
if (isset($_GET['m'])) {   // compatibilidad: la casilla antigua (1 = solo el idioma de la interfaz)
    require_once __DIR__ . '/../lib/fuentes.php';
    fuentes_guardar_idiomas($pdo, $u ? (int)$u['user_id'] : null, [], (string)$_GET['m'] === '1');
}
if (isset($_GET['ms']) && $u) {   // menú superior en las skins clásicas (perfil > Aspecto): 1 = barra superior en el ordenador, 0 = como siempre
    require_once __DIR__ . '/../lib/editor-lateral.php';
    editor_lateral_top_clasicas((string)$_GET['ms'] === '1');
}
if (isset($_GET['tp'])) { require_once __DIR__ . '/../lib/template.php'; tpl_guardar((string)$_GET['tp']); }   // template de la portada (31/12/2026): clave, o vacío = ninguno
if (isset($_GET['k'])) pref_cookie('ddd_hacker', (string)$_GET['k'] === '1' ? '1' : '');   // modo hacker (20/10/2026): 1 = activo; otra cosa = fuera
if (isset($_GET['z'])) pref_cookie('ddd_foco', in_array((string)$_GET['z'], ['0', '1'], true) ? (string)$_GET['z'] : '');   // modo «sin distracciones» del escritorio (1 = siempre, 0 = nunca, vacio = solo en Originales): del navegador, con o sin cuenta (foco() en lib/app.php)
if (isset($_GET['l'])) {
    $l = (string)$_GET['l']; if (!isset(DDD_LANGS[$l])) $l = '';
    if ($u) { $pdo->prepare("UPDATE users SET lang = ? WHERE user_id = ?")->execute([$l, $u['user_id']]); pref_cookie('ddd_lang', ''); }
    else pref_cookie('ddd_lang', $l);
}
$back = (string)($_SERVER['HTTP_REFERER'] ?? '');
$host = $_SERVER['HTTP_HOST'] ?? '';
$bu = $back !== '' ? parse_url($back) : null;
$hu = $host !== '' ? parse_url('http://' . $host) : null;
$mismoSitio = $bu && $hu && !empty($bu['host']) && strcasecmp((string)$bu['host'], (string)($hu['host'] ?? '')) === 0
    && (int)($bu['port'] ?? 0) === (int)($hu['port'] ?? 0);   // con puerto: en local (localhost:3080) host y HTTP_HOST no coinciden y se perdia el origen
if (!$mismoSitio || str_contains($back, 'cambiar-skin.php')) $back = '/';
$back = preg_replace('/([?&])(skin|lang)=[^&]*&?/', '$1', $back); $back = rtrim($back, '?&');   // fuera los ?skin= / ?lang= de prueba
header('Cache-Control: no-store');   // ni el navegador ni Cloudflare deben guardar esta redireccion
redirect($back);
