<?php
/** Cuerpo del formulario de «Proponer un medio», compartido por /proponer-fuente y por la pestaña «Mis fuentes» del perfil
 *  (28/11/2026): así el globo «Propón un medio o un substack» abre el formulario dentro del perfil, sin salir de él.
 *  El envío se procesa aparte (proponer_fuente_pre) porque tiene que ir antes de pintar; el error se guarda para el cuerpo.
 *  Ver lib/propuestas.php (fprop_*). */
require_once __DIR__ . '/app.php';
require_once __DIR__ . '/propuestas.php';
require_once __DIR__ . '/fuentes.php';   // fuente_kind_visible(), youtube_feed_de()

/** Error del último intento: lo pone proponer_fuente_pre y lo lee el cuerpo. */
function proponer_fuente_err(?string $set = null): ?string {
    static $e = null;
    if ($set !== null) $e = $set;
    return $e;
}

/** Tipos que se pueden proponer (09/10/2026): medio y substack siempre; canal y agregador si el usuario los ve. */
function proponer_fuente_tipos(): array {
    $t = ['medio' => t('Medio'), 'newsletter' => t('Substack o newsletter')];
    if (fuente_kind_visible('youtube')) $t['youtube'] = t('Canal de YouTube');
    if (fuente_kind_visible('agregador')) $t['agregador'] = t('Agregador o foro');
    return $t;
}

/** Lo escrito en el formulario: del POST si se acaba de enviar, si no del ?k= (para abrirlo ya en ese tipo). */
function proponer_fuente_campos(): array {
    $tipos = proponer_fuente_tipos();
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $k = $post ? (string)post('kind') : (string)($_GET['k'] ?? '');
    $f = ['kind' => isset($tipos[$k]) ? $k : 'medio', 'name' => '', 'home' => '', 'feed' => '', 'descr' => '', 'note' => ''];
    if ($post) {
        $f['name']  = mb_substr(trim(post('name')), 0, 48);
        $f['home']  = trim(post('home'));
        $f['feed']  = trim(post('feed'));
        $f['descr'] = mb_substr(trim(post('descr')), 0, 200);
        $f['note']  = mb_substr(trim(post('note')), 0, 500);
    }
    return $f;
}

/** Procesa el envío. $volver = a dónde se vuelve con ?ok=1|2 (la página suelta o la pestaña del perfil). */
function proponer_fuente_pre(PDO $pdo, array $u, string $volver): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !fprop_puede($u)) return;
    $tipos = proponer_fuente_tipos();
    $f = proponer_fuente_campos();
    if ($f['home'] !== '' && !preg_match('#^https?://#i', $f['home'])) $f['home'] = 'https://' . $f['home'];
    if ($f['feed'] !== '' && !preg_match('#^https?://#i', $f['feed'])) $f['feed'] = 'https://' . $f['feed'];
    $uid = (int)$u['user_id'];
    $pend = $pdo->prepare("SELECT COUNT(*) FROM source_proposals WHERE user_id = ? AND status = 'pending'"); $pend->execute([$uid]);
    $dia  = $pdo->prepare("SELECT COUNT(*) FROM source_proposals WHERE user_id = ? AND created > NOW() - INTERVAL 1 DAY"); $dia->execute([$uid]);
    $err = null;
    if (mb_strlen($f['name']) < 2) $err = t('Falta el nombre del medio.');
    elseif (!fprop_url_ok($f['home'])) $err = t('La dirección de la web no es válida.');
    elseif ($f['feed'] !== '' && !fprop_url_ok($f['feed'])) $err = t('La dirección del RSS no es válida.');
    elseif (($b = source_blocked($pdo, $f['home'])) || ($f['feed'] !== '' && ($b = source_blocked($pdo, $f['feed'])))) $err = t('Ese medio está bloqueado en este sitio (%s): no se admiten sus enlaces.', h($b));
    elseif (($ya = fprop_existe($pdo, $f['feed'], $f['home'])) !== null) $err = t('Ese medio ya está en el catálogo o pendiente de revisión: %s.', h($ya));
    elseif ((int)$pend->fetchColumn() >= max(1, (int)cfg('source_propose_max_pending', 3))) $err = t('Ya tienes %d propuestas pendientes de revisión; espera a que las revisen.', max(1, (int)cfg('source_propose_max_pending', 3)));
    elseif ((int)$dia->fetchColumn() >= max(1, (int)cfg('source_propose_per_day', 5))) $err = t('Has propuesto muchas fuentes hoy; vuelve mañana.');
    else {
        // canal de YouTube: el RSS se calcula de la direccion del canal (youtube_feed_de); el resto, como siempre
        if ($f['kind'] === 'youtube' && $f['feed'] === '') { $e = null; $f['feed'] = (string)(youtube_feed_de($f['home'], $e) ?? ''); }
        $r = fprop_probar($f['feed'], $f['home']);
        if ($r['items'] && ($ya = fprop_existe($pdo, $r['feed'], '')) !== null) $err = t('Ese medio ya está en el catálogo o pendiente de revisión: %s.', h($ya));   // el RSS encontrado en la web ya lo tenemos
        else {
            $pdo->prepare("INSERT INTO source_proposals (user_id, kind, name, home, feed, descr, note, lang, test_items, test_info) VALUES (?,?,?,?,?,?,?,?,?,?)")
                ->execute([$uid, $f['kind'], $f['name'], $f['home'], $r['feed'] !== '' ? $r['feed'] : $f['home'], $f['descr'] ?: null, $f['note'] ?: null, $r['lang'], $r['items'], fprop_info($r)]);
            $sep = str_contains($volver, '?') ? '&' : '?';
            redirect($volver . $sep . 'ok=' . ($r['items'] ? '1' : '2'));
        }
    }
    proponer_fuente_err($err);
}

/** Aviso de «propuesta enviada» (`?ok=1|2`), el mismo lo pinte el formulario o la pestaña «Mis propuestas», que es donde se
 *  acaba después de enviar. '' si no se viene de enviar. */
function proponer_fuente_aviso(): string {
    $ok = (string)($_GET['ok'] ?? '');
    if ($ok === '1') return "<p class=\"notice\">" . t('Gracias. Hemos leído su RSS sin problemas y la propuesta queda pendiente: un moderador la revisará y te avisará por mensaje privado.') . "</p>";
    if ($ok === '2') return "<p class=\"notice\">" . t('Gracias. No hemos podido leer su RSS, pero la propuesta queda pendiente: un moderador lo revisará y te avisará por mensaje privado.') . "</p>";
    return '';
}

/** Pinta el aviso, el formulario y «Tus propuestas» (sin cabecera ni pie). El formulario va dentro de un cajón
 *  (`details.editbox`) y, **cuando acabas de enviar** (`?ok=1|2`), la página enseña primero el resultado —el aviso y tus
 *  propuestas— y deja el formulario plegado para proponer otra cosa (28/11/2026: antes salía el formulario vacío en medio). */
function proponer_fuente_cuerpo(PDO $pdo, array $u): void {
    $puede = fprop_puede($u);
    $err = proponer_fuente_err();
    $TIPOS = proponer_fuente_tipos();
    $f = proponer_fuente_campos();
    $ok = (string)($_GET['ok'] ?? '');
    $recien = $ok === '1' || $ok === '2';
    $aviso = ''; $form = '';
    if (!$puede) {
        $aviso = "<p class=\"notice\">" . t('Pueden proponer medios y substacks las cuentas con aura %s o más. La tuya es %s: sigue enviando y comentando y podrás hacerlo.', num_pg(lang(), cfg('source_propose_aura', 6)), num_pg(lang(), round((float)$u['aura'], 1))) . "</p>";
    } else {
        $aviso = proponer_fuente_aviso();
        if ($err) $aviso .= "<p class=\"error\">" . h($err) . "</p>";
        // el formulario, en un cajón que arranca abierto salvo que vengas de enviar una propuesta
        $form .= "<details class=\"editbox\" id=\"proponer\"" . ($recien ? '' : ' open') . "><summary>" . t('Proponer una fuente') . "</summary>";
        $form .= "<p class=\"notice ayuda\" data-k=\"proponer-fuente\">" . str_replace('href="/medios"', 'href="/fuentes"', t('Propón un medio o un substack que tenga RSS. No se añade directamente: un moderador comprueba que su RSS se lee bien antes de que entre en el <a href="/medios">catálogo</a>.')) . (count($TIPOS) > 2 ? ' ' . t('También canales de YouTube (la dirección del canal basta) y agregadores o foros con RSS.') : '') . "</p>";
        $form .= "<form class=\"plain\" method=\"post\"><input type=\"hidden\" name=\"act\" value=\"proponer\">";
        $form .= "<label>" . t('Tipo') . "</label><select name=\"kind\">"; foreach ($TIPOS as $tk => $tl) $form .= "<option value=\"$tk\"" . ($f['kind'] === $tk ? ' selected' : '') . ">" . h($tl) . "</option>"; $form .= "</select>";
        $form .= "<label>" . t('Nombre') . "</label><input type=\"text\" name=\"name\" maxlength=\"48\" required value=\"" . h($f['name']) . "\">";
        $form .= "<label>" . t('Web') . "</label><input type=\"url\" name=\"home\" required value=\"" . h($f['home']) . "\" placeholder=\"https://…\">";
        $form .= "<label>" . t('RSS (opcional)') . "</label><input type=\"url\" name=\"feed\" value=\"" . h($f['feed']) . "\" placeholder=\"https://…/feed\"><small class=\"hint\">" . t('Si lo dejas vacío, lo buscamos en la web.') . "</small>";
        $form .= "<label>" . t('Descripción (opcional)') . "</label><input type=\"text\" name=\"descr\" maxlength=\"200\" value=\"" . h($f['descr']) . "\" placeholder=\"" . h(t('De qué trata, en una línea')) . "\">";
        $form .= "<label>" . t('Nota para moderación (opcional)') . "</label><textarea name=\"note\" maxlength=\"500\">" . h($f['note']) . "</textarea>";
        $form .= "<button>" . t('Enviar propuesta') . "</button></form></details>";
    }

    echo $aviso . $form;   // la lista de propuestas tiene su propia pestaña (28/11/2026)
}

/** «Tus propuestas»: lo que ha propuesto el usuario, con su estado y la respuesta del moderador. '' si no hay ninguna.
 *  Vive aparte porque desde el 28/11/2026 tiene su propia pestaña en «Mi selección». */
function proponer_fuente_lista(PDO $pdo, array $u): string {
    $mias = $pdo->prepare("SELECT name, kind, status, reply, created FROM source_proposals WHERE user_id = ? ORDER BY created DESC LIMIT 20");
    $mias->execute([(int)$u['user_id']]);
    if (!$mias = $mias->fetchAll()) return '';
    $EST = ['pending' => t('pendiente'), 'ok' => t('aceptada'), 'rejected' => t('rechazada')];
    $o = "<ul class=\"fprops\">";
    foreach ($mias as $m) $o .= "<li><b>" . h($m['name']) . "</b> <span class=\"meta\">· " . h(['medio' => t('Medio'), 'newsletter' => t('Substack o newsletter'), 'youtube' => t('Canal de YouTube'), 'agregador' => t('Agregador o foro')][$m['kind']] ?? $m['kind']) . " · " . h(hace($m['created'])) . " · <span class=\"st-{$m['status']}\">" . h($EST[$m['status']] ?? $m['status']) . "</span>" . ($m['reply'] ? " · " . h($m['reply']) : '') . "</span></li>";
    return $o . "</ul>";
}
