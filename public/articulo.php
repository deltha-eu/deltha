<?php
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/encuesta.php';   // encuesta en el hilo (migra-204)
require __DIR__ . '/../lib/imagen.php';
require_once __DIR__ . '/../lib/aura.php';
require __DIR__ . '/../lib/moderacion.php';

if (!user() && cfg('anon_can_submit') !== '1') redirect('/login');

$topics = $pdo->query("SELECT topic_id, name FROM topics ORDER BY name")->fetchAll();   // alfabetico, como en el resto de selectores
$comms  = $pdo->query("SELECT community_id, name FROM communities WHERE status = 'ok' ORDER BY name")->fetchAll();
$maxWords = (int)cfg('article_max_words', 1000);   // tope de palabras: Admin → Config
// foro de destino (migra-159): ?f=slug lo preselecciona (viene de /foros); si no hay foros (sin migrar) se publica sin foro, como antes
$foros = foros(is_admin());
$fsel = (string)($_GET['f'] ?? $_POST['f'] ?? '');
if (!isset($foros[$fsel])) $fsel = (string)(array_key_first($foros) ?? '');
$maxChars = max(2000, $maxWords * 12);                // tope de caracteres derivado (holgura para palabras largas), por si llega mas de la cuenta
$err = null;
$f = ['title' => '', 'content' => '', 'topic' => 0, 'community' => 0, 'indexable' => 0, 'f' => $fsel];
$canIndex = user() && cfg('index_articles', '1') === '1';   // solo registrados: el anonimo no elige salir en buscadores

function contar_palabras(string $t): int {
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    return $t === '' ? 0 : count(explode(' ', $t));
}

if (post_descartado()) $err = t('El envío era demasiado grande (la foto, seguramente) y el servidor lo ha descartado entero. El máximo por foto es %d MB.', imagen_max_mb());
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f['title']   = mb_substr(post('title'), 0, 200);
    $f['content'] = mb_substr(post('content'), 0, $maxChars);
    $f['topic']   = (int)post('topic');
    $f['community'] = (int)post('community');
    $f['indexable'] = $canIndex && post('indexable') === '1' ? 1 : 0;
    if ($f['community'] && !in_array($f['community'], array_column($comms, 'community_id'), false)) $f['community'] = 0;
    $words = contar_palabras($f['content']);

    if (mb_strlen($f['title']) < 8) $err = t('El titular es demasiado corto.');
    elseif ($words < 20) $err = t('El artículo es demasiado corto (mínimo 20 palabras).');
    elseif ($words > $maxWords) $err = t('El artículo tiene %d palabras; el máximo es %d.', $words, $maxWords);
    elseif (!in_array($f['topic'], array_column($topics, 'topic_id'), false)) $err = t('Elige un tema.');
    elseif ($foros && !isset($foros[$f['f']])) $err = t('Elige un foro.');

    // la foto se procesa primero y solo si no entra se pide el motivo: imagen_subida_error() da «no se ha podido procesar» para cualquier
    // foto valida, y al llamarla antes de intentarlo (12/10/2026) ningun articulo podia llevar foto (25/10/2026)
    $image = null;
    if (!$err) {
        if (($up = imagen_desde_subida($_FILES['photo'] ?? [])) !== null) $image = $up;
        elseif (($ie = imagen_subida_error($_FILES['photo'] ?? [])) !== null) $err = $ie;   // la foto no entra: se avisa antes de publicar, por si quiere cambiarla
    }
    // encuesta (migra-204): solo con cuenta; si esta mal rellenada, se avisa antes de publicar
    $encuesta = null;
    if (!$err && user()) { $encuesta = encuesta_desde_post($f['title']); if (is_string($encuesta)) { $err = $encuesta; $encuesta = null; } }
    if (!$err) {
        $u = user();
        $premod = !$u && premod_anon();   // anonimo con premod_anon = 1 (migra-183): el hilo entra oculto (pending_mod) y lo aprueba un moderador en /moderacion
        $status = $premod ? 'pending_mod' : 'nuevas';   // si no, posmoderacion: la IA local lo revisa despues (lib/moderacion.php)
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO stories (content_type, user_id, topic_id, community_id, title, url, source, lang, content, image, status, indexable, forum_id, sent_act)
                       VALUES ('article', ?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?, ?, (SELECT CAST(cvalue AS UNSIGNED) FROM config WHERE ckey = 'act_counter'))")
            ->execute([$u['user_id'] ?? null, $f['topic'], $f['community'] ?: null, $f['title'], lang_detect($f['title'] . ' ' . $f['content']), $f['content'], $image, $status, $f['indexable'], $foros ? (int)$foros[$f['f']]['forum_id'] : null]);
        $sid = (int)$pdo->lastInsertId();
        if ($encuesta) encuesta_crear($pdo, $encuesta, (int)$u['user_id'], $sid, null);   // encuesta del hilo (migra-204)
        hilo_seguir_propio($pdo, $u['user_id'] ?? null, $sid);   // «Seguir hilos propios»: el hilo nace seguido (migra-192)
        ip_log_add($pdo, 'story', isset($u['user_id']) ? (int)$u['user_id'] : null, $sid);   // registro de IP con caducidad (migra-193)
        // la comunidad se lee de story_communities (como en /enviar); faltaba aqui y los originales no salian en la suya (12/10/2026, migra-141 repone los antiguos)
        if ($f['community']) $pdo->prepare("INSERT IGNORE INTO story_communities (story_id, community_id, added_by) VALUES (?,?,?)")->execute([$sid, $f['community'], $u['user_id'] ?? null]);
        $alias = $u ? alias_user($pdo, $sid, (int)$u['user_id']) : alias_anon($sid)[0];
        $pdo->prepare("UPDATE stories SET author_alias = ? WHERE story_id = ?")->execute([$alias, $sid]);
        if ($premod) mod_premod($pdo, 'story', $sid, 'nuevas'); else mod_enqueue($pdo, 'story', $sid);
        if ($u) aura_add($pdo, (int)$u['user_id'], (float)cfg('aura_envio', 0.1), 'envio', $sid);
        $pdo->commit();
        story_touch($pdo, $sid);   // last_activity = fecha del hilo (migra-170)
        if ($premod) redirect(($foros && isset($foros[$f['f']]) ? foro_url($foros[$f['f']]) . '&' : '/foros?') . 'premod=1');   // el aviso de que espera aprobacion; el hilo aun no se ve
        avisos_story($pdo, $sid, $u['user_id'] ?? null, $alias, $f['content']);   // @mencionados en el texto (migra-169, 25/10/2026)
        redirect("/hilo/$sid");
    }
}

$fo = $foros[$fsel] ?? null;
if ($fo) page_crumb(foro_url($fo), (string)$fo['name']);   // cabecera «Originales › Nuevo hilo»
page_header(t('Nuevo hilo'), 'foros');   // sin <h1>: el titulo ya va en la cabecera
echo "<p class=\"notice ayuda\" data-k=\"articulo\">" . t('Texto propio de hasta %d palabras, con foto si quieres. Abre un hilo en el foro que elijas, donde se lee, se vota y se comenta; no pasa por el radar ni va a las portadas.', $maxWords) . ($fsel === 'originales' ? ' <b>' . t('No se permiten textos ya publicados en otros sitios ni extractos de ellos.') . '</b>' : '') . "</p>";
if (!user()) echo "<p class=\"notice ayuda\" data-k=\"articulo-anonimo\">" . t('Escribes como anónimo. Si <a href="/login">entras</a>, firmarás con un alias y tu nombre aparecerá a los %d minutos.', (int)cfg('ghost_minutes', 30)) . "</p>";
if ($err) echo "<p class=\"error\">" . h($err) . "</p>";
echo "<form class=\"plain\" method=\"post\" enctype=\"multipart/form-data\">";
echo "" . t('<label>Titular</label>') . "<input type=\"text\" name=\"title\" maxlength=\"200\" required value=\"" . h($f['title']) . "\">" . "<small class=\"hint\">" . t('Para poner algo en cursiva, escríbelo *entre asteriscos*.') . "</small>";
echo "<label>" . t('Texto (máximo %d palabras)', $maxWords) . "</label><textarea name=\"content\" rows=\"14\" required>" . h($f['content']) . "</textarea>";
echo md_ayuda();
if ($foros) {   // foro de destino: con uno solo, campo oculto
    if (count($foros) === 1) echo "<input type=\"hidden\" name=\"f\" value=\"" . h($fsel) . "\">";
    else {
        echo "" . t('<label>Foro</label>') . "<select name=\"f\">";
        foreach ($foros as $x) echo "<option value=\"" . h($x['slug']) . "\"" . ($x['slug'] === $fsel ? ' selected' : '') . ">" . h($x['name']) . ($x['status'] !== 'on' ? ' (' . t('apagado') . ')' : '') . "</option>";
        echo "</select>";
    }
}
echo "" . t('<label>Tema</label>') . "<select name=\"topic\">";
foreach ($topics as $t) {
    $sel = ((int)$f['topic'] === (int)$t['topic_id']) ? ' selected' : '';
    echo "<option value=\"{$t['topic_id']}\"$sel>" . h($t['name']) . "</option>";
}
echo "</select>";
if (!$comms && community_quota($pdo, user()) > 0) echo "<p class=\"meta\" style=\"padding:0\">" . t('Todavía no hay comunidades: <a href="/comunidades#crear">crea la primera</a>.') . "</p>";
if ($comms) {
    echo "" . t('<label>Comunidad (opcional)</label>') . "<select name=\"community\"><option value=\"0\"" . t('>— ninguna —</option>') . "";
    foreach ($comms as $co) echo "<option value=\"{$co['community_id']}\"" . ((int)$f['community'] === (int)$co['community_id'] ? ' selected' : '') . ">" . h($co['name']) . "</option>";
    echo "</select>";
}
echo "" . t('<label>Foto</label>') . "<input type=\"file\" name=\"photo\" accept=\"image/*\">";
if (user()) echo encuesta_form_html($_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : []);   // encuesta opcional (migra-204); los campos se conservan si el formulario vuelve con error
if ($canIndex) echo "<label><input type=\"checkbox\" name=\"indexable\" value=\"1\"" . ($f['indexable'] ? ' checked' : '') . "> " . t('Dejar que los buscadores indexen este artículo') . "</label><p class=\"meta\" style=\"padding:0\">" . t('Por defecto nada de %s sale en Google ni en otros buscadores. Si lo marcas, solo este artículo podrá aparecer; los rastreadores de IA siguen vetados.', h(cfg('site_name', 'Deltha'))) . "</p>";
echo "" . t('<button>Abrir el hilo</button>') . "</form>";
page_footer();
