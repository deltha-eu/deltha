<?php
/** Etiquetas de los favoritos (migra-224, 04/12/2026, pedido por Ángel).
 *  Quien guarda un envío puede ponerle etiquetas. El vocabulario es COMÚN a todos los lectores (tabla fav_tags): la primera persona
 *  que escribe una etiqueta la deja en la base de datos tal como la escribió, y quien después escriba lo mismo (sin mirar
 *  mayúsculas ni tildes: «Política», «politica») usa esa. Los moderadores corrigen el nombre en /moderacion?t=etiquetas (mayúsculas,
 *  erratas); si al corregir coincide con otra que ya existe, las dos se funden. Qué envío etiquetó cada uno es privado, como
 *  los favoritos (fav_story_tags cuelga de favorites: al quitar el favorito se van sus etiquetas).
 *  En /favoritos se filtra por etiqueta (?e=clave). Sin la migración, nada de esto se pinta. */

const ETQ_MAX_LARGO = 32;      // caracteres de una etiqueta
const ETQ_MAX_POR_FAV = 10;    // etiquetas por favorito
const ETQ_SUGERIDAS = 12;      // cuántas de las más usadas se ofrecen bajo el cuadro

/** ¿Está la migración 224? (una consulta por petición) */
function etq_on(PDO $pdo): bool {
    static $on = null;
    if ($on !== null) return $on;
    try { $pdo->query("SELECT 1 FROM fav_tags LIMIT 1"); $on = true; } catch (Throwable $e) { $on = false; }
    return $on;
}

/** Deja una etiqueta presentable: sin «#» delante, sin signos que rompan la lista (comas, punto y coma), espacios seguidos en uno
 *  y recortada a ETQ_MAX_LARGO. '' si no queda nada con una letra o una cifra. */
function etq_limpia(string $s): string {
    $s = preg_replace('/[\x00-\x1F\x7F,;<>"]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    $s = ltrim($s, "# \t");
    $s = trim(mb_substr($s, 0, ETQ_MAX_LARGO));
    return preg_match('/[\p{L}\p{N}]/u', $s) ? $s : '';
}

/** Clave de una etiqueta: lo que decide si dos escritas distinto son la misma. Minúsculas, vocales sin tilde ni diéresis, y todo
 *  lo que no sea letra o cifra convertido en guion. La ñ y la ç se quedan («año» no es «ano»). */
function etq_slug(string $name): string {
    $s = mb_strtolower($name);
    $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
                    'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
                    'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u']);
    $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?? '';
    return mb_substr(trim($s, '-'), 0, 64);
}

/** Lo escrito en el cuadro (separado por comas, punto y coma o saltos de línea) => [clave => nombre], sin repetidas y hasta ETQ_MAX_POR_FAV. */
function etq_parse(string $texto): array {
    $out = [];
    foreach (preg_split('/[,;\n\r]+/u', $texto) ?: [] as $p) {
        $n = etq_limpia($p);
        if ($n === '') continue;
        $k = etq_slug($n);
        if ($k === '' || isset($out[$k])) continue;
        $out[$k] = $n;
        if (count($out) >= ETQ_MAX_POR_FAV) break;
    }
    return $out;
}

/** Pone a un favorito exactamente las etiquetas escritas (las que falten en el vocabulario se crean con el nombre tal cual; las que
 *  ya existan se usan como estén). Si el envío no está guardado, no hace nada. Devuelve cuántas quedan puestas. */
function etq_guardar(PDO $pdo, int $uid, int $story_id, string $texto): int {
    if (!etq_on($pdo)) return 0;
    $f = $pdo->prepare("SELECT 1 FROM favorites WHERE user_id = ? AND story_id = ?");
    $f->execute([$uid, $story_id]);
    if (!$f->fetchColumn()) return 0;
    $tags = etq_parse($texto);
    $ids = [];
    $ins = $pdo->prepare("INSERT IGNORE INTO fav_tags (name, slug, created_by) VALUES (?, ?, ?)");   // la primera persona que la escribe la deja
    $sel = $pdo->prepare("SELECT tag_id FROM fav_tags WHERE slug = ?");
    foreach ($tags as $slug => $name) {
        $ins->execute([$name, $slug, $uid]);
        $sel->execute([$slug]);
        if (($id = (int)$sel->fetchColumn()) > 0) $ids[] = $id;
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM fav_story_tags WHERE user_id = ? AND story_id = ?")->execute([$uid, $story_id]);
        $put = $pdo->prepare("INSERT IGNORE INTO fav_story_tags (user_id, story_id, tag_id) VALUES (?, ?, ?)");
        foreach ($ids as $id) $put->execute([$uid, $story_id, $id]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return count($ids);
}

/** Etiquetas que un usuario ha puesto a cada uno de esos envíos: [story_id => [['name' =>, 'slug' =>], …]], por orden alfabético. */
function etq_de(PDO $pdo, int $uid, array $story_ids): array {
    $story_ids = array_values(array_unique(array_filter(array_map('intval', $story_ids))));
    if (!$story_ids || !etq_on($pdo)) return [];
    $q = $pdo->prepare("SELECT x.story_id, t.name, t.slug FROM fav_story_tags x JOIN fav_tags t ON t.tag_id = x.tag_id
                         WHERE x.user_id = ? AND x.story_id IN (" . implode(',', $story_ids) . ") ORDER BY t.name");
    $q->execute([$uid]);
    $out = [];
    foreach ($q as $r) $out[(int)$r['story_id']][] = ['name' => (string)$r['name'], 'slug' => (string)$r['slug']];
    return $out;
}

/** Las etiquetas que usa un usuario, con cuántos favoritos visibles tiene en cada una: [['name', 'slug', 'n'], …], por nombre. */
function etq_usuario(PDO $pdo, int $uid): array {
    if (!etq_on($pdo)) return [];
    $q = $pdo->prepare("SELECT t.name, t.slug, COUNT(*) AS n FROM fav_story_tags x JOIN fav_tags t ON t.tag_id = x.tag_id
                          JOIN stories s ON s.story_id = x.story_id
                         WHERE x.user_id = ? AND s.status NOT IN ('rejected','discard') GROUP BY t.tag_id, t.name, t.slug ORDER BY t.name");
    $q->execute([$uid]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Las más usadas del vocabulario común (por número de lectores que las usan), para ofrecerlas bajo el cuadro: nombres. */
function etq_populares(PDO $pdo, int $n = ETQ_SUGERIDAS): array {
    static $c = [];
    if (isset($c[$n])) return $c[$n];
    if (!etq_on($pdo)) return $c[$n] = [];
    try {
        return $c[$n] = $pdo->query("SELECT t.name FROM fav_tags t JOIN fav_story_tags x ON x.tag_id = t.tag_id
                                      GROUP BY t.tag_id, t.name ORDER BY COUNT(DISTINCT x.user_id) DESC, COUNT(*) DESC, t.name LIMIT " . max(1, $n))->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { return $c[$n] = []; }
}

/** Fichas de las etiquetas de un favorito: cada una filtra /favoritos. */
function etq_fichas(array $tags): string {
    $o = '';
    foreach ($tags as $t) $o .= "<a class=\"etq\" href=\"/favoritos?e=" . rawurlencode($t['slug']) . "\">" . h($t['name']) . "</a>";
    return $o;
}

/** El cuadro para etiquetar un favorito. Sin JS: se escribe, separado por comas, y se guarda (POST a /favorito, vuelve a la misma
 *  página). Con JS (app/etiquetas.js), pulsar una sugerida la añade al cuadro. $oculto: en el hilo va pintado aunque el envío no
 *  esté guardado, escondido, y el JS de «guardar» lo enseña sin recargar.
 *  $abierto: desplegado de entrada. */
function etq_editor(PDO $pdo, int $story_id, array $tags, bool $oculto = false, bool $abierto = false): string {
    if (!etq_on($pdo)) return '';
    $val = implode(', ', array_column($tags, 'name'));
    $sug = array_values(array_udiff(etq_populares($pdo), array_column($tags, 'name'), fn($a, $b) => strcmp(etq_slug((string)$a), etq_slug((string)$b))));
    $o = "<div class=\"favtags\" id=\"favtags-$story_id\"" . ($oculto ? ' hidden' : '') . ">" . etq_fichas($tags);
    $o .= "<details" . ($abierto ? ' open' : '') . "><summary>" . icon('tag') . h($tags ? t('editar etiquetas') : t('poner etiquetas')) . "</summary>";
    $o .= "<form method=\"post\" action=\"/favorito\"><input type=\"hidden\" name=\"id\" value=\"$story_id\"><input type=\"hidden\" name=\"act\" value=\"etiquetas\">";
    $o .= "<input type=\"text\" name=\"tags\" value=\"" . h($val) . "\" maxlength=\"" . (ETQ_MAX_POR_FAV * (ETQ_MAX_LARGO + 2)) . "\" placeholder=\"" . h(t('etiquetas, separadas por comas')) . "\" autocomplete=\"off\" autocapitalize=\"none\">";
    $o .= "<button class=\"btn\">" . h(t('guardar')) . "</button></form>";
    if ($sug) {
        $o .= "<p class=\"sug\"><small>" . h(t('más usadas')) . ":</small> ";
        foreach ($sug as $n) $o .= "<button type=\"button\" class=\"etq\" data-etq=\"" . h((string)$n) . "\">" . h((string)$n) . "</button>";
        $o .= "</p>";
    }
    $o .= "<p class=\"meta\">" . h(t('Las etiquetas son comunes a todos los lectores: si ya existe una igual, se usa esa. Qué guardas y cómo lo etiquetas solo lo ves tú.')) . "</p>";
    return $o . "</details></div>";
}

/* ---- moderación (/moderacion?t=etiquetas): corregir, fundir y borrar etiquetas del vocabulario común ---- */

/** El vocabulario, con cuántos favoritos y cuántos lectores usan cada etiqueta y quién la escribió primero. $q: filtro por nombre. */
function etq_mod_lista(PDO $pdo, string $q = '', int $limit = 300): array {
    if (!etq_on($pdo)) return [];
    $st = $pdo->prepare("SELECT t.tag_id, t.name, t.slug, t.created, u.login,
                                (SELECT COUNT(*) FROM fav_story_tags x WHERE x.tag_id = t.tag_id) AS usos,
                                (SELECT COUNT(DISTINCT x.user_id) FROM fav_story_tags x WHERE x.tag_id = t.tag_id) AS lectores
                           FROM fav_tags t LEFT JOIN users u ON u.user_id = t.created_by
                          WHERE (? = '' OR t.name LIKE ? OR t.slug LIKE ?) ORDER BY t.created DESC, t.tag_id DESC LIMIT " . max(1, $limit));
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $st->execute([$q, $like, '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], etq_slug($q)) . '%']);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Corrige el nombre de una etiqueta. Si con el nombre nuevo pasa a ser la misma que otra que ya existe, se funden: lo etiquetado
 *  con esta pasa a la otra y esta desaparece. Devuelve el mensaje para el registro. */
function etq_mod_renombrar(PDO $pdo, int $tag_id, string $nuevo): string {
    $nuevo = etq_limpia($nuevo);
    $slug = etq_slug($nuevo);
    if ($nuevo === '' || $slug === '') return 'El nombre no vale: tiene que llevar alguna letra o cifra.';
    $st = $pdo->prepare("SELECT name, slug FROM fav_tags WHERE tag_id = ?"); $st->execute([$tag_id]);
    if (!($t = $st->fetch())) return 'Esa etiqueta ya no existe.';
    $o = $pdo->prepare("SELECT tag_id, name FROM fav_tags WHERE slug = ? AND tag_id <> ?"); $o->execute([$slug, $tag_id]);
    if ($otra = $o->fetch()) {   // fundir en la que ya existía con esa clave
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT IGNORE INTO fav_story_tags (user_id, story_id, tag_id) SELECT user_id, story_id, ? FROM fav_story_tags WHERE tag_id = ?")->execute([(int)$otra['tag_id'], $tag_id]);
            $pdo->prepare("DELETE FROM fav_tags WHERE tag_id = ?")->execute([$tag_id]);   // sus filas de fav_story_tags caen con ella
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return "«{$t['name']}» fundida con «{$otra['name']}», que ya existía.";
    }
    $pdo->prepare("UPDATE fav_tags SET name = ?, slug = ? WHERE tag_id = ?")->execute([$nuevo, $slug, $tag_id]);
    return "Etiqueta «{$t['name']}» corregida: «{$nuevo}».";
}

/** Borra una etiqueta del vocabulario; desaparece de todos los favoritos que la llevaban (los favoritos siguen guardados). */
function etq_mod_borrar(PDO $pdo, int $tag_id): string {
    $st = $pdo->prepare("SELECT name FROM fav_tags WHERE tag_id = ?"); $st->execute([$tag_id]);
    if (($n = $st->fetchColumn()) === false) return 'Esa etiqueta ya no existe.';
    $pdo->prepare("DELETE FROM fav_tags WHERE tag_id = ?")->execute([$tag_id]);
    return "Etiqueta «{$n}» borrada.";
}
