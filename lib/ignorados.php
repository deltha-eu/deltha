<?php
/** Dominios ignorados (migra-225, 04/12/2026, pedido por Ángel): cada usuario tiene una lista de dominios y subdominios cuyos envíos
 *  no le salen en el radar ni en las portadas. La lista es suya y solo le afecta a él: no toca los votos, el δ ni lo que ven los demás.
 *  Un dominio incluye sus subdominios: «ejemplo.com» oculta también «blog.ejemplo.com»; «blog.ejemplo.com» solo oculta ese subdominio
 *  (y los suyos). Se compara con stories.source, que es el host del enlace sin «www.» (source_of()).
 *  Se añade en Perfil → Lectura (escribiendo el dominio o pegando un enlace) o desde el hilo de un envío («ignorar dominio»);
 *  se quita con la × de la lista. POST a /ignorar-dominio. Sin la migración, nada se pinta ni se filtra. */

const IGN_MAX = 200;   // dominios por usuario

/** ¿Está la migración 225? (una consulta por petición) */
function ign_on(PDO $pdo): bool {
    static $on = null;
    if ($on !== null) return $on;
    try { $pdo->query("SELECT 1 FROM user_ignored_domains LIMIT 1"); $on = true; } catch (Throwable $e) { $on = false; }
    return $on;
}

/** De lo que escriba el usuario (un dominio, o un enlace pegado entero) saca el dominio como lo guarda stories.source: minúsculas,
 *  sin esquema, ruta, puerto ni «www.». '' si no es un dominio (hace falta al menos un punto). */
function ign_limpia(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = preg_replace('~^[a-z][a-z0-9+.-]*://~', '', $s) ?? '';   // https://
    $s = preg_replace('~[/?#].*$~u', '', $s) ?? '';               // ruta, consulta, ancla
    $s = preg_replace('~^[^@]*@~', '', $s) ?? '';                 // usuario@
    $s = preg_replace('~:\d+$~', '', $s) ?? '';                   // puerto
    $s = trim($s, ". \t");
    $s = preg_replace('/^www\./', '', $s) ?? '';
    if ($s === '' || mb_strlen($s) > 100) return '';
    return preg_match('/^[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)+$/u', $s) ? $s : '';
}

/** La lista de un usuario, de la más reciente a la más antigua: [['domain' =>, 'created' =>], …]. */
function ign_lista(PDO $pdo, int $uid): array {
    if (!ign_on($pdo)) return [];
    $st = $pdo->prepare("SELECT domain, created FROM user_ignored_domains WHERE user_id = ? ORDER BY created DESC, domain");
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Los dominios que ignora el usuario actual (cacheado por petición). [] para anónimos. */
function ign_mios(): array {
    global $pdo;
    static $c = null;
    if ($c !== null) return $c;
    if (!user()) return $c = [];
    return $c = array_column(ign_lista($pdo, (int)user()['user_id']), 'domain');
}

/** Añade un dominio a la lista. Devuelve 'ok', 'ya' (ya estaba), 'mal' (no es un dominio) o 'tope'. */
function ign_add(PDO $pdo, int $uid, string $texto): string {
    if (!ign_on($pdo)) return 'mal';
    $d = ign_limpia($texto);
    if ($d === '') return 'mal';
    $n = $pdo->prepare("SELECT COUNT(*), SUM(domain = ?) FROM user_ignored_domains WHERE user_id = ?");
    $n->execute([$d, $uid]);
    [$total, $esta] = $n->fetch(PDO::FETCH_NUM);
    if ((int)$esta > 0) return 'ya';
    if ((int)$total >= IGN_MAX) return 'tope';
    $pdo->prepare("INSERT IGNORE INTO user_ignored_domains (user_id, domain) VALUES (?, ?)")->execute([$uid, $d]);
    return 'ok';
}

/** Quita un dominio de la lista (la × de Perfil → Lectura). */
function ign_remove(PDO $pdo, int $uid, string $domain): void {
    if (!ign_on($pdo)) return;
    $pdo->prepare("DELETE FROM user_ignored_domains WHERE user_id = ? AND domain = ?")->execute([$uid, mb_strtolower(trim($domain))]);
}

/** ¿Cae este dominio (stories.source) bajo alguno de los ignorados por el usuario actual? Él mismo o un subdominio suyo. */
function ign_match(?string $source): bool {
    $source = mb_strtolower((string)$source);
    if ($source === '') return false;
    foreach (ign_mios() as $d) if ($source === $d || str_ends_with($source, '.' . $d)) return true;
    return false;
}

/** Trozo SQL para las listas del radar y las portadas: fuera los envíos de los dominios ignorados y de sus subdominios.
 *  '' para anónimos y para quien no ignora nada. Los envíos sin dominio (originales) no se tocan. */
function ign_sql(string $alias = 's'): string {
    global $pdo;
    $ds = ign_mios();
    if (!$ds) return '';
    $in = implode(',', array_map([$pdo, 'quote'], $ds));
    $like = '';
    foreach ($ds as $d) $like .= " OR $alias.source LIKE " . $pdo->quote('%.' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $d));
    return " AND NOT ($alias.source IN ($in)$like)";
}

/** El botón «ignorar dominio» / «dejar de ignorar» del hilo de un envío, para quien tiene cuenta. '' si no procede. */
function ign_boton(PDO $pdo, ?string $source, string $back): string {
    $source = mb_strtolower((string)$source);
    if (!user() || $source === '' || ign_limpia($source) !== $source || !ign_on($pdo)) return '';
    $mio = in_array($source, ign_mios(), true);
    if (!$mio && ign_match($source)) return '';   // ya cae bajo un dominio padre ignorado: se gestiona en el perfil
    // estilos en línea (la CSP los admite): es un enlace discreto bajo la fuente, y así la función no necesita subir la versión del CSS
    return "<form class=\"inline ign\" method=\"post\" action=\"/ignorar-dominio\" style=\"display:block;margin:0 0 8px\"><input type=\"hidden\" name=\"d\" value=\"" . h($source) . "\"><input type=\"hidden\" name=\"back\" value=\"" . h($back) . "\">"
         . "<input type=\"hidden\" name=\"act\" value=\"" . ($mio ? 'quitar' : 'ignorar') . "\"><button class=\"link\" style=\"font:inherit;font-size:13px;background:none;border:0;padding:0;color:var(--muted);cursor:pointer;text-decoration:underline;text-underline-offset:2px\">" . h($mio ? t('dejar de ignorar %s', $source) : t('ignorar %s', $source)) . "</button></form>";
}
