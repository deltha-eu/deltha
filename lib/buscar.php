<?php
/** Piezas comunes de la búsqueda por texto (10/12/2026): el buscador de `/buscar` (migra-085) y el del perfil
 *  (`lib/buscar-perfil.php`, `/u/<login>`). Se sacaron de `public/buscar.php` para no duplicarlas.
 *
 *  El FULLTEXT de InnoDB está en `stories` (title, content) y `comments` (content); lo que no tiene índice (chat,
 *  usenet_comments, messages) se busca con LIKE palabra a palabra (`buscar_like`). Las palabras de menos de 3 letras (el
 *  mínimo del índice: innodb_ft_min_token_size) van siempre por LIKE; una frase entre comillas se busca tal cual.
 */

const BUSCAR_MIN = 2;          // letras minimas de la consulta
const BUSCAR_FT_MIN = 3;       // innodb_ft_min_token_size: por debajo, LIKE

/** Trocea la consulta: frases entre comillas y palabras. Devuelve [ft => cadena para AGAINST (o ''), like => palabras cortas, all => todas las piezas]. */
function buscar_terminos(string $q): array {
    $ft = []; $like = []; $all = [];
    preg_match_all('/"([^"]+)"|(\S+)/u', $q, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        $frase = isset($x[1]) && $x[1] !== '';
        $t = trim($frase ? $x[1] : $x[2]);
        $t = preg_replace('/[+\-~<>()@*"]/u', ' ', $t);   // operadores del modo booleano: fuera
        $t = trim(preg_replace('/\s+/u', ' ', $t));
        if ($t === '') continue;
        $all[] = $t;
        if ($frase) {
            // una frase entra en el indice si alguna palabra suya llega al minimo; si no, LIKE
            $ok = false; foreach (explode(' ', $t) as $w) if (mb_strlen($w) >= BUSCAR_FT_MIN) { $ok = true; break; }
            if ($ok) $ft[] = '+"' . $t . '"'; else $like[] = $t;
        } elseif (mb_strlen($t) >= BUSCAR_FT_MIN) $ft[] = '+' . $t . '*';   // prefijo: «vacuna» encuentra «vacunas», «vacunación»
        else $like[] = $t;
    }
    return ['ft' => implode(' ', $ft), 'like' => $like, 'all' => $all];
}
/** Condicion SQL y parametros para unas columnas: MATCH (si hay terminos largos) AND LIKE por cada palabra corta. */
function buscar_where(array $T, string $matchCols, array $likeCols): array {
    $w = []; $p = [];
    if ($T['ft'] !== '') { $w[] = "MATCH($matchCols) AGAINST (? IN BOOLEAN MODE)"; $p[] = $T['ft']; }
    foreach ($T['like'] as $t) {
        $w[] = '(' . implode(' OR ', array_map(fn($c) => "$c LIKE ?", $likeCols)) . ')';
        foreach ($likeCols as $c) $p[] = '%' . addcslashes($t, '%_\\') . '%';
    }
    return [$w ? implode(' AND ', $w) : '0', $p];
}
/** Condicion SQL y parametros solo con LIKE, para columnas sin indice FULLTEXT (chat, usenet_comments, messages):
 *  todas las palabras de la consulta, también las largas. */
function buscar_like(array $T, array $cols): array {
    $w = []; $p = [];
    foreach ($T['all'] as $t) {
        $w[] = '(' . implode(' OR ', array_map(fn($c) => "$c LIKE ?", $cols)) . ')';
        foreach ($cols as $c) $p[] = '%' . addcslashes($t, '%_\\') . '%';
    }
    return [$w ? implode(' AND ', $w) : '0', $p];
}
/** ORDER BY: relevancia del MATCH (si lo hay) y despues la fecha. Devuelve [sql, params]. */
function buscar_orden(array $T, string $matchCols, string $fecha): array {
    if ($T['ft'] === '') return ["$fecha DESC", []];
    return ["MATCH($matchCols) AGAINST (? IN BOOLEAN MODE) DESC, $fecha DESC", [$T['ft']]];
}
/** Resalta los terminos en texto YA escapado (h()). */
function buscar_marca(string $html, array $T): string {
    if (!$T['all']) return $html;
    // sin distinguir acentos, como el indice (utf8mb4_unicode_ci): «sanchez» marca «Sánchez»
    $v = ['a' => '[aáàäâ]', 'e' => '[eéèëê]', 'i' => '[iíìïî]', 'o' => '[oóòöô]', 'u' => '[uúùüû]', 'n' => '[nñ]', 'c' => '[cç]'];
    $alt = implode('|', array_map(function ($t) use ($v) {
        $r = '';
        foreach (preg_split('//u', h($t), -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            $k = mb_strtolower(strtr($ch, ['á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c']));
            $r .= $v[$k] ?? preg_quote($ch, '/');
        }
        return $r;
    }, $T['all']));
    return preg_replace("/($alt)(?![^<]*>)/iu", '<mark>$1</mark>', $html) ?? $html;   // (?![^<]*>): nunca dentro de una etiqueta
}
/** Extracto de un texto largo alrededor de la primera coincidencia (escapado y marcado). */
function buscar_extracto(string $txt, array $T, int $len = 220): string {
    $pos = null;
    foreach ($T['all'] as $t) { $p = mb_stripos($txt, $t); if ($p !== false && ($pos === null || $p < $pos)) $pos = $p; }
    $ini = max(0, ($pos ?? 0) - (int)($len / 3));
    if ($ini > 0) { $sp = mb_strrpos(mb_substr($txt, 0, $ini + 1), ' '); if ($sp !== false && $sp > $ini - 30) $ini = $sp + 1; }   // que empiece en palabra entera
    $x = mb_substr($txt, $ini, $len);
    return buscar_marca(h(($ini > 0 ? '…' : '') . $x . (mb_strlen($txt) > $ini + $len ? '…' : '')), $T);
}
/** Un comentario encontrado, con el extracto marcado y el enlace a su sitio en el hilo (lo usan /buscar y el perfil). */
function buscar_pinta_comentario(array $c, array $T): void {
    $rev = ghost_over_comment($c['created']);
    $n = display_name($c, $rev);
    $href = "/hilo/{$c['story_id']}#c{$c['comment_id']}";
    echo "<article class=\"post reply root found\">" . who_avatar($c, $rev, (float)$c['aura'], $n) . "<div class=\"pc\">";
    echo "<div class=\"l1\"><b>" . (shown($c, $rev) ? "<a href=\"/u/" . rawurlencode($c['login']) . "\">" . h($n) . "</a>" : h($n)) . "</b><span class=\"meta\"> · " . h(hace($c['created'])) . "</span></div>";
    echo "<p>" . buscar_extracto($c['content'], $T) . "</p>";
    echo "<div class=\"actions\"><a href=\"" . h($href) . "\">" . icon('reply') . "<span>" . t('en «%s»', h(mb_strimwidth(titulo_plano($c['story_title']), 0, 80, '…'))) . "</span></a>";
    if ((int)$c['likes'] > 0) echo "<span class=\"suns\">" . icon('sun') . "<span>" . (int)$c['likes'] . "</span></span>";
    echo "</div></div></article>";
}
