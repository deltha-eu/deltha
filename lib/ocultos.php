<?php
/** Envíos ocultos (migra-230, 08/12/2026, pedido por Ángel): en las tarjetas del radar y de las portadas, quien tiene cuenta puede
 *  «ocultar» un envío para que no le vuelva a salir en esas listas la próxima vez que entre. Es suyo y solo le afecta a él: no toca
 *  los votos, el δ ni lo que ven los demás, y el envío sigue en su hilo, en el buscador y en las demás listas (tema, medio, comunidad).
 *  Se deshace en el momento («deshacer») o en /ocultos, que los lista. POST a /ocultar. Sin la migración, nada se pinta ni se filtra. */
declare(strict_types=1);

/** ¿Está la migración 230? (una consulta por petición) */
function ocu_on(PDO $pdo): bool {
    static $on = null;
    if ($on !== null) return $on;
    try { $pdo->query("SELECT 1 FROM user_hidden_stories LIMIT 1"); $on = true; } catch (Throwable $e) { $on = false; }
    return $on;
}

/** Trozo SQL para el radar y las portadas: fuera los envíos que el usuario actual ha ocultado. '' para anónimos. */
function ocu_sql(string $alias = 's'): string {
    global $pdo;
    $u = user();
    if (!$u || !ocu_on($pdo)) return '';
    return " AND NOT EXISTS (SELECT 1 FROM user_hidden_stories uh WHERE uh.user_id = " . (int)$u['user_id'] . " AND uh.story_id = $alias.story_id)";
}

/** De una lista de ids de envío, los que el usuario actual tiene ocultos (para las destacadas de la portada, que no pasan por ocu_sql). */
function ocu_de(PDO $pdo, array $ids): array {
    $u = user();
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$u || !$ids || !ocu_on($pdo)) return [];
    try { return array_map('intval', $pdo->query("SELECT story_id FROM user_hidden_stories WHERE user_id = " . (int)$u['user_id'] . " AND story_id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_COLUMN)); }
    catch (Throwable $e) { return []; }
}

/** Cuántos envíos tiene ocultos el usuario (para la línea de Perfil → Lectura). */
function ocu_cuantos(PDO $pdo, int $uid): int {
    if (!ocu_on($pdo)) return 0;
    try { $st = $pdo->prepare("SELECT COUNT(*) FROM user_hidden_stories uh JOIN stories s ON s.story_id = uh.story_id WHERE uh.user_id = ? AND s.status NOT IN ('rejected','discard')"); $st->execute([$uid]); return (int)$st->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}

/** Las listas donde se ofrece el botón lo piden aquí: 'ocultar' (radar y portadas) o 'mostrar' (/ocultos). '' = sin botón. */
function ocu_modo(?string $modo = null): string {
    static $m = '';
    if ($modo !== null) $m = $modo;
    return $m;
}

/** El botón de la tarjeta: «ocultar» en el radar y las portadas, «mostrar de nuevo» en /ocultos. '' si no procede. */
function ocu_boton(array $s): string {
    global $pdo;
    $modo = ocu_modo();
    if ($modo === '' || !user() || !ocu_on($pdo)) return '';
    $id = (int)$s['story_id'];
    if ($modo === 'mostrar') return "<form class=\"ocultar mostrar\" method=\"post\" action=\"/ocultar\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"act\" value=\"mostrar\">"
        . "<button title=\"" . h(t('volverá a salirte en el radar y en las portadas')) . "\">" . icon('eye') . "<span>" . t('mostrar de nuevo') . "</span></button></form>";
    $tt = h(t('ocultar este envío: no volverá a salirte en el radar ni en las portadas'));
    return "<form class=\"ocultar\" method=\"post\" action=\"/ocultar\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"act\" value=\"ocultar\">"
        . "<button title=\"$tt\" aria-label=\"$tt\">" . icon('eyeoff') . "<span>" . t('ocultar') . "</span></button></form>";
}

/** Lo que queda en el sitio de la tarjeta recién ocultada (respuesta a fetch de /ocultar): aviso y «deshacer». */
function ocu_aviso(int $id, string $title): string {
    return "<div class=\"notice oculto\" id=\"s$id\">" . t('Envío oculto: no volverá a salirte en el radar ni en las portadas.') . " <span class=\"meta\">" . h(mb_strimwidth($title, 0, 80, '…')) . "</span>"
        . " <form class=\"ocultar mostrar\" method=\"post\" action=\"/ocultar\"><input type=\"hidden\" name=\"id\" value=\"$id\"><input type=\"hidden\" name=\"act\" value=\"mostrar\"><button>" . t('deshacer') . "</button></form>"
        . " · <a href=\"/ocultos\">" . t('ver los ocultos') . "</a></div>";
}
