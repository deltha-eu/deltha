<?php
/**
 * lib/sanciones.php — sanciones a usuarios (migra-235, 14/12/2026).
 *
 * Cuatro niveles (advertencia, leve, media, grave): bajan el aura y, salvo la advertencia, bloquean la cuenta unos dias.
 * La sancion congela la tarifa y el criterio de visibilidad de quien la impuso; el aura no vuelve al terminar el baneo,
 * solo si una apelacion (una por sancion) se resuelve a favor. La resolucion puede retirar, mantener o cambiar el nivel
 * (hacia arriba o hacia abajo) recalculando aura y fin de baneo desde la fecha de imposicion.
 */
declare(strict_types=1);
require_once __DIR__ . '/aura.php';

const SANCION_NIVELES = ['advertencia' => 'Advertencia', 'leve' => 'Leve', 'media' => 'Media', 'grave' => 'Grave'];
const SANCION_MAX_MOTIVO = 1000;
const SANCION_MAX_APELACION = 3000;
const SANCION_MAX_MENSAJE = 1000;
const SANCION_MAX_RESPUESTA = 3000;

/** Tarifa configurable de un nivel: aura a restar y dias de baneo (la advertencia nunca banea). */
function sancion_cfg(string $nivel): array {
    $defAura = ['advertencia' => 1.0, 'leve' => 2.0, 'media' => 5.0, 'grave' => 10.0][$nivel] ?? 0.0;
    $defDias = ['advertencia' => 0, 'leve' => 1, 'media' => 7, 'grave' => 30][$nivel] ?? 0;
    $aura = max(0.0, (float)cfg('sancion_' . $nivel . '_aura', $defAura));
    $dias = $nivel === 'advertencia' ? 0 : max(0, (int)cfg('sancion_' . $nivel . '_dias', $defDias));
    return ['aura' => round($aura, 3), 'dias' => $dias];
}

/** Foto de la tarifa completa (se guarda en cada sancion al imponerla). */
function sancion_tarifa(): array {
    $out = [];
    foreach (array_keys(SANCION_NIVELES) as $n) $out[$n] = sancion_cfg($n);
    return $out;
}

/** Tarifa congelada de una sancion; si falta o esta rota, cae a la config actual. */
function sancion_tarifa_de(array $s): array {
    $t = json_decode((string)($s['tariff'] ?? ''), true);
    if (!is_array($t)) $t = [];
    $out = [];
    foreach (array_keys(SANCION_NIVELES) as $n) {
        $row = is_array($t[$n] ?? null) ? $t[$n] : sancion_cfg($n);
        $out[$n] = ['aura' => round(max(0.0, (float)($row['aura'] ?? 0)), 3), 'dias' => $n === 'advertencia' ? 0 : max(0, (int)($row['dias'] ?? 0))];
    }
    return $out;
}

/** Valor global de la config: mostrar el nick de quien sanciona/resuelve. */
function sancion_mostrar_autor(): bool { return (string)cfg('sancion_mostrar_autor', '1') === '1'; }

/** Solo cuentas con nivel mod o admin (nunca los moderadores por aura) sancionan y resuelven. */
function sancion_es_staff(?array $u): bool {
    return $u && in_array((string)($u['level'] ?? ''), ['mod', 'admin'], true);
}

/** ¿Puede $actor sancionar a $target? Misma jerarquia que modedit_puede(): un mod no toca a staff; un admin si. */
function sancion_puede_sancionar(?array $actor, array $target): bool {
    if (!$actor || !sancion_es_staff($actor)) return false;
    if ((int)$actor['user_id'] === (int)$target['user_id']) return false;
    $al = (string)($actor['level'] ?? 'normal');
    $tl = (string)($target['level'] ?? 'normal');
    if ($tl === 'admin') return $al === 'admin';
    if ($tl === 'mod') return $al === 'admin';
    if (user_is_mod($target)) return $al === 'admin';   // moderador por aura: solo lo sanciona un admin
    return true;
}

/** ¿Puede $actor resolver la apelacion de esta sancion? Nunca el autor; lo de un admin solo otro admin. */
function sancion_puede_resolver(array $actor, array $sanction): bool {
    if (!sancion_es_staff($actor)) return false;
    if (!empty($sanction['by_id']) && (int)$actor['user_id'] === (int)$sanction['by_id']) return false;
    if ((string)($sanction['by_level'] ?? 'mod') === 'admin' && (string)($actor['level'] ?? '') !== 'admin') return false;
    return true;
}

function sancion_es_autor(array $actor, array $sanction): bool {
    return !empty($sanction['by_id']) && (int)$actor['user_id'] === (int)$sanction['by_id'];
}

/** Staff por nivel (mod/admin), sin agentes: quienes pueden sancionar, debatir y resolver. */
function sancion_staff_ids(PDO $pdo): array {
    try {
        $q = $pdo->query("SELECT u.user_id FROM users u WHERE u.level IN ('mod','admin') AND NOT EXISTS (SELECT 1 FROM agents a WHERE a.user_id = u.user_id)");
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        try { return array_map('intval', $pdo->query("SELECT user_id FROM users WHERE level IN ('mod','admin')")->fetchAll(PDO::FETCH_COLUMN)); }
        catch (Throwable $e2) { return []; }
    }
}

/** Baneo activo del usuario (el que acaba mas tarde), o null. Cacheado por peticion. */
function sancion_activa(PDO $pdo, int $userId): ?array {
    if (array_key_exists($userId, $GLOBALS['DDD_SANCION_ACTIVA'] ?? [])) return $GLOBALS['DDD_SANCION_ACTIVA'][$userId];
    $r = null;
    try {
        $q = $pdo->prepare("SELECT * FROM sanctions WHERE user_id = ? AND revoked_at IS NULL AND ends_at IS NOT NULL AND ends_at > NOW() ORDER BY ends_at DESC, sanction_id DESC LIMIT 1");
        $q->execute([$userId]);
        $r = $q->fetch() ?: null;
    } catch (Throwable $e) { $r = null; }   // migra-235 sin aplicar: no bloquea a nadie
    $GLOBALS['DDD_SANCION_ACTIVA'][$userId] = $r;
    return $r;
}
function sancion_cache_limpiar(int $userId): void { unset($GLOBALS['DDD_SANCION_ACTIVA'][$userId]); }

/** Impone una sancion. Devuelve [sanction_id, error]; error vacio si ha ido bien. */
function sancion_crear(PDO $pdo, array $actor, int $targetId, string $level, string $reason): array {
    $reason = trim(str_replace(["\r\n", "\r"], "\n", $reason));
    if (!isset(SANCION_NIVELES[$level])) return [0, 'Nivel de sanción no válido.'];
    if (mb_strlen($reason) < 5) return [0, 'Escribe el motivo de la sanción (al menos 5 caracteres).'];
    if (mb_strlen($reason) > SANCION_MAX_MOTIVO) $reason = mb_substr($reason, 0, SANCION_MAX_MOTIVO);
    if (!sancion_es_staff($actor)) return [0, 'Solo moderadores y administradores pueden sancionar.'];
    $q = $pdo->prepare("SELECT user_id, login, level, aura, verified FROM users WHERE user_id = ?");
    $q->execute([$targetId]);
    $target = $q->fetch();
    if (!$target) return [0, 'No existe ese usuario.'];
    if (!sancion_puede_sancionar($actor, $target)) return [0, 'No puedes sancionar a esa cuenta.'];

    $tariff = sancion_tarifa();
    $cfg = $tariff[$level];
    $show = sancion_mostrar_autor() ? 1 : 0;
    $byLevel = (string)$actor['level'] === 'admin' ? 'admin' : 'mod';
    $now = date('Y-m-d H:i:s');
    $days = $level === 'advertencia' ? 0 : max(0, (int)$cfg['dias']);
    $ends = $days > 0 ? date('Y-m-d H:i:s', strtotime($now . " +$days days")) : null;
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare("SELECT aura FROM users WHERE user_id = ? FOR UPDATE");
        $q->execute([$targetId]);
        $auraNow = (float)$q->fetchColumn();
        $penalty = round(max(0.0, (float)$cfg['aura']), 3);
        $charged = round(min(max(0.0, $auraNow), $penalty), 3);
        $pdo->prepare("INSERT INTO sanctions (user_id, by_id, by_level, level, original_level, reason, aura_penalty, aura_net, created, ends_at, show_author, tariff) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$targetId, (int)$actor['user_id'], $byLevel, $level, $level, $reason, $penalty, $charged, $now, $ends, $show, json_encode($tariff, JSON_UNESCAPED_UNICODE)]);
        $sid = (int)$pdo->lastInsertId();
        if ($charged > 0) {
            $pdo->prepare("UPDATE users SET aura = GREATEST(0, aura - ?) WHERE user_id = ?")->execute([$charged, $targetId]);
            $pdo->prepare("INSERT INTO aura_log (user_id, amount, reason, ref_id) VALUES (?,?,?,?)")->execute([$targetId, -$charged, 'sancion:' . $sid, $sid]);
        }
        if (function_exists('aviso_insert')) {
            $q = $pdo->prepare("SELECT login FROM users WHERE user_id = ?");
            $q->execute([(int)$actor['user_id']]);
            $byLogin = (string)($q->fetchColumn() ?: '');
            aviso_insert($pdo, $targetId, $show ? (int)$actor['user_id'] : null, $show ? $byLogin : '', 'sanction', $sid, null, $reason);
        }
        $pdo->commit();
        sancion_cache_limpiar($targetId);
        return [$sid, ''];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('sancion_crear: ' . $e->getMessage());
        return [0, 'No se ha podido guardar la sanción.'];
    }
}

/** El usuario sancionado presenta su apelacion (una por sancion, sin limite de tiempo). Devuelve error o null. */
function sancion_apelar(PDO $pdo, int $userId, int $sanctionId, string $body): ?string {
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    if (mb_strlen($body) < 10) return t('Escribe tu apelación (al menos 10 caracteres).');
    if (mb_strlen($body) > SANCION_MAX_APELACION) $body = mb_substr($body, 0, SANCION_MAX_APELACION);
    $q = $pdo->prepare("SELECT sanction_id FROM sanctions WHERE sanction_id = ? AND user_id = ?");
    $q->execute([$sanctionId, $userId]);
    if (!$q->fetchColumn()) return t('Esa sanción no existe.');
    $q = $pdo->prepare("SELECT 1 FROM sanction_appeals WHERE sanction_id = ?");
    $q->execute([$sanctionId]);
    if ($q->fetchColumn()) return t('Ya has apelado esta sanción: solo se puede apelar una vez.');
    try {
        $pdo->prepare("INSERT INTO sanction_appeals (sanction_id, user_id, body) VALUES (?,?,?)")->execute([$sanctionId, $userId, $body]);
        $aid = (int)$pdo->lastInsertId();
        if (function_exists('aviso_insert')) {
            $q = $pdo->prepare("SELECT login FROM users WHERE user_id = ?");
            $q->execute([$userId]);
            $login = (string)($q->fetchColumn() ?: '');
            foreach (sancion_staff_ids($pdo) as $uid) {
                if ($uid !== $userId) aviso_insert($pdo, $uid, $userId, $login, 'appeal_new', $aid, null, $body);
            }
        }
        return null;
    } catch (Throwable $e) {
        error_log('sancion_apelar: ' . $e->getMessage());
        return t('No se ha podido enviar la apelación.');
    }
}

/** Mensaje en el debate privado de una apelacion (solo staff; el sancionado no participa). */
function sancion_apelacion_add(PDO $pdo, array $actor, int $appealId, string $body): ?string {
    if (!sancion_es_staff($actor)) return 'Solo moderadores y administradores pueden escribir en la apelación.';
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    if (mb_strlen($body) < 2) return 'Escribe el mensaje antes de enviarlo.';
    if (mb_strlen($body) > SANCION_MAX_MENSAJE) $body = mb_substr($body, 0, SANCION_MAX_MENSAJE);
    $q = $pdo->prepare("SELECT appeal_id, resolved_at FROM sanction_appeals WHERE appeal_id = ?");
    $q->execute([$appealId]);
    $a = $q->fetch();
    if (!$a) return 'Esa apelación no existe.';
    if (!empty($a['resolved_at'])) return 'La apelación ya está resuelta: la conversación es de solo lectura.';
    try {
        $pdo->prepare("INSERT INTO sanction_messages (appeal_id, user_id, body) VALUES (?,?,?)")->execute([$appealId, (int)$actor['user_id'], $body]);
        if (function_exists('aviso_insert')) {
            foreach (sancion_staff_ids($pdo) as $uid) {
                if ($uid !== (int)$actor['user_id']) aviso_insert($pdo, $uid, (int)$actor['user_id'], (string)$actor['login'], 'appeal_message', $appealId, null, $body);
            }
        }
        return null;
    } catch (Throwable $e) {
        error_log('sancion_apelacion_add: ' . $e->getMessage());
        return 'No se ha podido guardar el mensaje.';
    }
}

/**
 * Resuelve una apelacion: 'retirar', 'mantener' o 'cambiar' a $newLevel.
 * Recalcula la diferencia de aura y el fin de baneo (imposicion + dias del nuevo nivel) con la tarifa congelada.
 */
function sancion_resolver(PDO $pdo, array $actor, int $appealId, string $modo, string $newLevel, string $response): ?string {
    if (!in_array($modo, ['retirar', 'mantener', 'cambiar'], true)) return 'Decisión no válida.';
    if ($modo === 'cambiar' && !isset(SANCION_NIVELES[$newLevel])) return 'Nivel nuevo no válido.';
    $response = trim(str_replace(["\r\n", "\r"], "\n", $response));
    if (mb_strlen($response) < 5) return 'Escribe la respuesta al usuario (al menos 5 caracteres).';
    if (mb_strlen($response) > SANCION_MAX_RESPUESTA) $response = mb_substr($response, 0, SANCION_MAX_RESPUESTA);
    if (!sancion_es_staff($actor)) return 'Solo moderadores y administradores pueden resolver apelaciones.';
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare("SELECT * FROM sanction_appeals WHERE appeal_id = ? FOR UPDATE");
        $q->execute([$appealId]);
        $a = $q->fetch();
        if (!$a) { $pdo->rollBack(); return 'Esa apelación no existe.'; }
        if (!empty($a['resolved_at'])) { $pdo->rollBack(); return 'Esa apelación ya está resuelta.'; }
        $q = $pdo->prepare("SELECT * FROM sanctions WHERE sanction_id = ? FOR UPDATE");
        $q->execute([(int)$a['sanction_id']]);
        $s = $q->fetch();
        if (!$s) { $pdo->rollBack(); return 'La sanción de esa apelación no existe.'; }
        if (!sancion_puede_resolver($actor, $s)) {
            $pdo->rollBack();
            return sancion_es_autor($actor, $s)
                ? 'No puedes resolver una apelación de una sanción que impusiste tú.'
                : 'No puedes resolver esta apelación.';
        }

        $tariff = sancion_tarifa_de($s);
        $oldLevel = (string)$s['level'];
        $newLevelFinal = $oldLevel;
        $resolution = 'mantenida';
        $auraReturned = 0.0; $auraCharged = 0.0;
        $banBefore = $s['ends_at'] ?: null;
        $banAfter = $banBefore;
        $auraNet = round((float)$s['aura_net'], 3);
        $auraPenalty = round((float)$s['aura_penalty'], 3);
        $ends = $banBefore;
        $max = (float)cfg('aura_max', 50);

        if ($modo === 'retirar') {
            $resolution = 'retirada';
            if ($auraNet > 0) {
                $q = $pdo->prepare("SELECT aura FROM users WHERE user_id = ? FOR UPDATE");
                $q->execute([(int)$s['user_id']]);
                $cur = (float)$q->fetchColumn();
                $newAura = min($max, $cur + $auraNet);
                $ret = round($newAura - $cur, 3);
                if ($ret > 0) {
                    $pdo->prepare("UPDATE users SET aura = ? WHERE user_id = ?")->execute([$newAura, (int)$s['user_id']]);
                    $pdo->prepare("INSERT INTO aura_log (user_id, amount, reason, ref_id) VALUES (?,?,?,?)")->execute([(int)$s['user_id'], $ret, 'apelacion:' . $appealId, $appealId]);
                    $auraReturned = $ret;
                    $auraNet = round($auraNet - $ret, 3);
                }
            }
            $pdo->prepare("UPDATE sanctions SET aura_net = ?, revoked_at = NOW(), revoked_by = ?, ends_at = NULL WHERE sanction_id = ?")
                ->execute([$auraNet, (int)$actor['user_id'], (int)$s['sanction_id']]);
            $banAfter = null;
        } elseif ($modo === 'cambiar') {
            if ($newLevel === $oldLevel) { $pdo->rollBack(); return 'El nivel nuevo es el mismo que ya tiene la sanción.'; }
            $resolution = 'modificada';
            $newLevelFinal = $newLevel;
            $target = $tariff[$newLevel] ?? null;
            if (!$target) { $pdo->rollBack(); return 'Falta la tarifa congelada de ese nivel.'; }
            $targetAura = round(max(0.0, (float)$target['aura']), 3);
            $targetDays = $newLevel === 'advertencia' ? 0 : max(0, (int)$target['dias']);
            $q = $pdo->prepare("SELECT aura FROM users WHERE user_id = ? FOR UPDATE");
            $q->execute([(int)$s['user_id']]);
            $cur = (float)$q->fetchColumn();
            if ($targetAura < $auraNet) {
                $want = round($auraNet - $targetAura, 3);
                $newAura = min($max, $cur + $want);
                $ret = round($newAura - $cur, 3);
                if ($ret > 0) {
                    $pdo->prepare("UPDATE users SET aura = ? WHERE user_id = ?")->execute([$newAura, (int)$s['user_id']]);
                    $pdo->prepare("INSERT INTO aura_log (user_id, amount, reason, ref_id) VALUES (?,?,?,?)")->execute([(int)$s['user_id'], $ret, 'apelacion:' . $appealId, $appealId]);
                    $auraReturned = $ret;
                    $auraNet = round($auraNet - $ret, 3);
                }
            } elseif ($targetAura > $auraNet) {
                $want = round($targetAura - $auraNet, 3);
                $chg = round(min($want, max(0.0, $cur)), 3);
                if ($chg > 0) {
                    $pdo->prepare("UPDATE users SET aura = GREATEST(0, aura - ?) WHERE user_id = ?")->execute([$chg, (int)$s['user_id']]);
                    $pdo->prepare("INSERT INTO aura_log (user_id, amount, reason, ref_id) VALUES (?,?,?,?)")->execute([(int)$s['user_id'], -$chg, 'apelacion:' . $appealId, $appealId]);
                    $auraCharged = $chg;
                    $auraNet = round($auraNet + $chg, 3);
                }
            }
            if ($targetDays > 0) {
                $q = $pdo->prepare("SELECT DATE_FORMAT(DATE_ADD(created, INTERVAL ? DAY), '%Y-%m-%d %H:%i:%s') FROM sanctions WHERE sanction_id = ?");
                $q->execute([$targetDays, (int)$s['sanction_id']]);
                $ends = $q->fetchColumn() ?: null;
            } else {
                $ends = null;
            }
            $pdo->prepare("UPDATE sanctions SET level = ?, aura_penalty = ?, aura_net = ?, ends_at = ? WHERE sanction_id = ?")
                ->execute([$newLevel, $targetAura, $auraNet, $ends, (int)$s['sanction_id']]);
            $banAfter = $ends;
        }

        $showRes = sancion_mostrar_autor() ? 1 : 0;
        $resLevel = (string)$actor['level'] === 'admin' ? 'admin' : 'mod';
        $pdo->prepare("UPDATE sanction_appeals SET resolved_at = NOW(), resolved_by = ?, resolved_by_level = ?, resolution = ?, show_resolver = ?, response = ?, level_before = ?, level_after = ?, aura_returned = ?, aura_charged = ?, ban_before = ?, ban_after = ? WHERE appeal_id = ?")
            ->execute([(int)$actor['user_id'], $resLevel, $resolution, $showRes, $response, $oldLevel, $newLevelFinal, $auraReturned, $auraCharged, $banBefore, $banAfter, $appealId]);

        if (function_exists('aviso_insert')) {
            $q = $pdo->prepare("SELECT login FROM users WHERE user_id = ?");
            $q->execute([(int)$actor['user_id']]);
            $login = (string)($q->fetchColumn() ?: '');
            aviso_insert($pdo, (int)$s['user_id'], $showRes ? (int)$actor['user_id'] : null, $showRes ? $login : '', 'appeal_response', (int)$s['sanction_id'], null, $response);
        }
        $pdo->commit();
        sancion_cache_limpiar((int)$s['user_id']);
        return null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('sancion_resolver: ' . $e->getMessage());
        return 'No se ha podido resolver la apelación.';
    }
}

/** Estado visible de una sancion: retirada | activa (baneo en curso) | cumplida (baneo pasado) | vigente (sin baneo). */
function sancion_estado(array $s): string {
    if (!empty($s['revoked_at'])) return 'retirada';
    if (!empty($s['ends_at'])) return strtotime((string)$s['ends_at']) > time() ? 'activa' : 'cumplida';
    return 'vigente';
}

function sancion_estado_label(array $s): string {
    return match (sancion_estado($s)) {
        'retirada' => t('Retirada'),
        'activa' => t('Activa'),
        'cumplida' => t('Cumplida'),
        default => t('Vigente'),
    };
}

function sancion_nivel_label(string $nivel): string {
    return t(SANCION_NIVELES[$nivel] ?? $nivel);
}

/** Nombre visible de quien impuso la sancion. Para el staff siempre el login real; para el usuario, segun el criterio congelado. */
function sancion_autor_texto(array $s, ?string $login, bool $staff = false): string {
    if ($staff) return $login ?: t('moderación');
    if ((int)($s['show_author'] ?? 1) !== 1) return t('moderación');
    return $login ?: t('moderación');
}

/** Nombre visible de quien resolvio la apelacion (mismo criterio, congelado en la resolucion). */
function sancion_resolutor_texto(array $a, ?string $login, bool $staff = false): string {
    if ($staff) return $login ?: t('moderación');
    if ((int)($a['show_resolver'] ?? 1) !== 1) return t('moderación');
    return $login ?: t('moderación');
}

/** Sanciones de un usuario con su apelacion y resolucion (si existe). */
function sancion_lista_usuario(PDO $pdo, int $userId): array {
    try {
        $q = $pdo->prepare("SELECT s.*, bu.login AS by_login,
                                   a.appeal_id, a.body AS appeal_body, a.created AS appeal_created,
                                   a.resolved_at, a.resolved_by, a.resolved_by_level, a.resolution, a.show_resolver,
                                   a.response, a.level_before, a.level_after, a.aura_returned, a.aura_charged, a.ban_before, a.ban_after,
                                   ru.login AS resolved_login
                              FROM sanctions s
                              LEFT JOIN users bu ON bu.user_id = s.by_id
                              LEFT JOIN sanction_appeals a ON a.sanction_id = s.sanction_id
                              LEFT JOIN users ru ON ru.user_id = a.resolved_by
                             WHERE s.user_id = ?
                             ORDER BY s.sanction_id DESC");
        $q->execute([$userId]);
        return $q->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Un registro completo de apelacion (con su sancion y logins) para la pestaña del staff. */
function sancion_apelacion(PDO $pdo, int $appealId): ?array {
    try {
        $q = $pdo->prepare("SELECT a.*, s.level, s.original_level, s.reason, s.aura_penalty, s.aura_net, s.created AS sanction_created,
                                   s.ends_at, s.revoked_at, s.show_author, s.tariff, s.by_id, s.by_level, s.user_id AS sanctioned_id,
                                   u.login, u.aura AS user_aura, u.level AS user_level,
                                   bu.login AS by_login, ru.login AS resolved_login
                              FROM sanction_appeals a
                              JOIN sanctions s ON s.sanction_id = a.sanction_id
                              JOIN users u ON u.user_id = a.user_id
                              LEFT JOIN users bu ON bu.user_id = s.by_id
                              LEFT JOIN users ru ON ru.user_id = a.resolved_by
                             WHERE a.appeal_id = ?");
        $q->execute([$appealId]);
        return $q->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}

/** Mensajes del debate privado de una apelacion. */
function sancion_mensajes(PDO $pdo, int $appealId): array {
    try {
        $q = $pdo->prepare("SELECT m.*, u.login FROM sanction_messages m LEFT JOIN users u ON u.user_id = m.user_id WHERE m.appeal_id = ? ORDER BY m.message_id");
        $q->execute([$appealId]);
        return $q->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Lista de apelaciones para la pestaña del staff (pendientes primero). */
function sancion_apelaciones_lista(PDO $pdo, int $limit = 200): array {
    try {
        $q = $pdo->prepare("SELECT a.appeal_id, a.sanction_id, a.user_id, a.created, a.resolved_at, a.resolution, s.level, s.original_level,
                                   u.login, s.user_id AS sanctioned_id, su.login AS sanctioned_login
                              FROM sanction_appeals a
                              JOIN sanctions s ON s.sanction_id = a.sanction_id
                              JOIN users u ON u.user_id = a.user_id
                              JOIN users su ON su.user_id = s.user_id
                             ORDER BY (a.resolved_at IS NOT NULL), a.resolved_at DESC, a.appeal_id DESC
                             LIMIT ?");
        $q->bindValue(1, $limit, PDO::PARAM_INT);
        $q->execute();
        return $q->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Ultimas sanciones para la pestaña del staff. */
function sancion_ultimas(PDO $pdo, int $limit = 100): array {
    try {
        $q = $pdo->prepare("SELECT s.*, u.login, bu.login AS by_login, a.appeal_id, a.resolved_at AS appeal_resolved
                              FROM sanctions s
                              JOIN users u ON u.user_id = s.user_id
                              LEFT JOIN users bu ON bu.user_id = s.by_id
                              LEFT JOIN sanction_appeals a ON a.sanction_id = s.sanction_id
                             ORDER BY s.sanction_id DESC
                             LIMIT ?");
        $q->bindValue(1, $limit, PDO::PARAM_INT);
        $q->execute();
        return $q->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Texto de la tarifa de un nivel para los formularios (solo staff, en español). */
function sancion_tarifa_linea(string $nivel): string {
    $c = sancion_cfg($nivel);
    $aura = num_es($c['aura']);
    return SANCION_NIVELES[$nivel] . ': −' . $aura . ' aura' . ($nivel === 'advertencia' ? ' · sin baneo' : ' · ' . $c['dias'] . ' ' . ($c['dias'] === 1 ? 'día' : 'días') . ' de baneo');
}

/** Formulario para imponer una sancion a un usuario concreto (staff). */
function sancion_form_html(array $target): string {
    $id = (int)$target['user_id'];
    $h = "<form class=\"plain sancion-form\" method=\"post\" action=\"/moderacion?t=sanciones\"><input type=\"hidden\" name=\"act\" value=\"sancion_crear\">"
       . "<input type=\"hidden\" name=\"user_id\" value=\"$id\"><input type=\"hidden\" name=\"volver\" value=\"u\"><input type=\"hidden\" name=\"login\" value=\"" . h((string)$target['login']) . "\">";
    $h .= "<label>Nivel de la sanción</label><select name=\"level\">";
    foreach (SANCION_NIVELES as $k => $lbl) $h .= "<option value=\"$k\">" . h(sancion_tarifa_linea($k)) . "</option>";
    $h .= "</select><small class=\"hint\">Las cifras salen de Admin → Config y quedan congeladas en esta sanción.</small>";
    $h .= "<label>Motivo (argumentado, obligatorio)</label><textarea name=\"reason\" rows=\"3\" maxlength=\"" . SANCION_MAX_MOTIVO . "\" required placeholder=\"Qué ha pasado y por qué se sanciona\"></textarea>";
    $h .= "<button class=\"btn danger\">Imponer sanción</button></form>";
    return $h;
}

/** HTML del expediente de un usuario. $opts: can_appeal (formulario de apelacion), staff (identidades internas y enlace a /moderacion), volver (a donde vuelve tras apelar). */
function sanciones_usuario_html(PDO $pdo, int $userId, array $opts = []): string {
    $canAppeal = !empty($opts['can_appeal']);
    $staff = !empty($opts['staff']);
    $volver = (string)($opts['volver'] ?? '/sanciones');
    $rows = sancion_lista_usuario($pdo, $userId);
    if (!$rows) return '<p class="end">' . h($staff ? t('No hay sanciones.') : t('No tienes ninguna sanción.')) . '</p>';
    $out = '<div class="sanitems">';
    foreach ($rows as $s) {
        $sid = (int)$s['sanction_id'];
        $level = (string)$s['level'];
        $estado = sancion_estado($s);
        $auraNet = (float)$s['aura_net'];
        $endsTs = !empty($s['ends_at']) ? strtotime((string)$s['ends_at']) : 0;
        $out .= '<div class="sanitem" id="s' . $sid . '">';
        $out .= '<div class="sanhead"><b class="sanlevel san-' . h($level) . '">' . h(sancion_nivel_label($level)) . '</b>';
        if ($level !== (string)$s['original_level']) $out .= ' <span class="meta">(' . h(t('era %s', sancion_nivel_label((string)$s['original_level']))) . ')</span>';
        $out .= ' <span class="sanestado est-' . h($estado) . '">' . h(sancion_estado_label($s)) . '</span>';
        $out .= '<span class="meta"> · ' . h(date('d/m/Y H:i', strtotime((string)$s['created']))) . '</span></div>';
        $out .= '<p class="sanmotivo">' . saltos(h((string)$s['reason'])) . '</p>';
        $out .= '<p class="meta sanmeta">' . h(t('Aura retirada')) . ': <b>' . h(num_es($auraNet)) . '</b>';
        if ($estado === 'activa' && $endsTs) {
            $out .= ' · ' . h(t('Baneo activo hasta %s', date('d/m/Y H:i', $endsTs)));
        } elseif ($estado === 'cumplida' && $endsTs) {
            $out .= ' · ' . h(t('Baneo cumplido el %s', date('d/m/Y H:i', $endsTs)));
        } elseif ($level === 'advertencia') {
            $out .= ' · ' . h(t('Sin baneo'));
        } elseif ($estado === 'retirada') {
            $out .= ' · ' . h(t('Retirada el %s', date('d/m/Y H:i', strtotime((string)$s['revoked_at']))));
        }
        $out .= ' · ' . h(t('Impuesta por %s', sancion_autor_texto($s, $s['by_login'] ?? null, $staff)));
        $out .= '</p>';

        if (!empty($s['appeal_id'])) {
            $out .= '<div class="sanappeal"><p class="meta"><b>' . h(t('Apelación')) . '</b> · ' . h(t('presentada el %s', date('d/m/Y H:i', strtotime((string)$s['appeal_created'])))) . '</p>';
            $out .= '<blockquote class="quote">' . saltos(h((string)$s['appeal_body'])) . '</blockquote>';
            if (empty($s['resolved_at'])) {
                $out .= '<p class="notice">' . h(t('Apelación pendiente de resolver. El equipo de moderación la revisará y te responderá.')) . '</p>';
            } else {
                $res = (string)$s['resolution'];
                $fechaRes = date('d/m/Y H:i', strtotime((string)$s['resolved_at']));
                $ret = (float)$s['aura_returned'];
                $chg = (float)$s['aura_charged'];
                if ($res === 'retirada') {
                    $out .= '<p class="notice"><b>' . h(t('Sanción retirada el %s.', $fechaRes)) . '</b> ' . h(t('Se te devolvió %s de aura.', num_es($ret))) . '</p>';
                } elseif ($res === 'modificada') {
                    $txt = t('Sanción modificada de %s a %s.', sancion_nivel_label((string)$s['level_before']), sancion_nivel_label((string)$s['level_after']));
                    if ($ret > 0) $txt .= ' ' . t('Se te devolvió %s de aura.', num_es($ret));
                    if ($chg > 0) $txt .= ' ' . t('Se te cobró %s de aura.', num_es($chg));
                    if (!empty($s['ban_after'])) {
                        $bt = strtotime((string)$s['ban_after']);
                        $txt .= ' ' . ($bt > time() ? t('Baneo activo hasta %s.', date('d/m/Y H:i', $bt)) : t('El baneo quedó cumplido el %s.', date('d/m/Y H:i', $bt)));
                    } elseif ((string)$s['level_after'] === 'advertencia') {
                        $txt .= ' ' . t('Sin baneo.');
                    }
                    $out .= '<p class="notice"><b>' . h($txt) . '</b></p>';
                } else {
                    $out .= '<p class="notice"><b>' . h(t('Sanción mantenida: tu apelación ha sido desestimada.')) . '</b></p>';
                }
                $out .= '<p class="meta">' . h(t('Resuelta por %s el %s', sancion_resolutor_texto($s, $s['resolved_login'] ?? null, $staff), $fechaRes)) . '</p>';
                $out .= '<div class="sanrespuesta"><b>' . h(t('Respuesta')) . ':</b><p>' . saltos(h((string)$s['response'])) . '</p></div>';
            }
            if ($staff) $out .= '<p class="meta"><a href="/moderacion?t=apelaciones&amp;id=' . (int)$s['appeal_id'] . '">' . h(t('Ver apelación y debate')) . '</a></p>';
            $out .= '</div>';
        } elseif ($canAppeal) {
            $out .= '<details class="editbox sanapelar"><summary>' . h(t('Apelar esta sanción')) . '</summary>'
                  . '<p class="meta">' . h(t('Puedes apelar una vez cada sanción, también si ya ha terminado. Explica por qué crees que no es justa o que el nivel no corresponde. El equipo de moderación lo debatirá y te responderá.')) . '</p>'
                  . '<form class="plain" method="post" action="/sanciones"><input type="hidden" name="act" value="apelar"><input type="hidden" name="sanction_id" value="' . $sid . '"><input type="hidden" name="volver" value="' . h($volver) . '">'
                  . '<textarea name="body" rows="4" maxlength="' . SANCION_MAX_APELACION . '" required placeholder="' . h(t('Escribe tu apelación')) . '"></textarea><button class="btn">' . h(t('Enviar apelación')) . '</button></form></details>';
        }
        $out .= '</div>';
    }
    return $out . '</div>';
}
