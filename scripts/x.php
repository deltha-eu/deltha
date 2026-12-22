#!/usr/bin/php
<?php
/** X a mano (migra-238). Deltha no publica en X: esto solo prepara y enseña lo que se ve en /x.
 *    php scripts/x.php --cuenta URL    busca en la web del medio su cuenta de X (twitter:site o enlaces de su portada); no apunta nada
 *    php scripts/x.php --ver N         el tuit que se propondría para el hilo N y la dirección del redactor de X
 *    php scripts/x.php --hilo N        deja el hilo N como borrador en /x (aunque x_on esté a 0) y pide su texto a la IA
 *    php scripts/x.php --estado        los últimos 15 borradores y las últimas cuentas apuntadas */
declare(strict_types=1);
$_SERVER['REQUEST_METHOD'] = 'CLI';
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/x.php';

$op = $argv[1] ?? '';
$arg = (string)($argv[2] ?? '');
$hilo = function (int $id) use ($pdo): array {
    $q = $pdo->prepare("SELECT s.*, p.texto AS x_texto FROM stories s LEFT JOIN x_posts p ON p.story_id = s.story_id WHERE s.story_id = ?"); $q->execute([$id]);
    $st = $q->fetch();
    if (!$st) { fwrite(STDERR, "No existe el hilo $id\n"); exit(1); }
    return $st;
};
try {
    if ($op === '--cuenta' && $arg !== '') {
        $dom = x_dominio($arg);
        $ya = x_cuenta_de($pdo, $dom);
        echo "Dominio: " . ($dom ?: '(ninguno)') . "\nApuntada: " . ($ya === null ? 'ninguna' : ($ya === '' ? 'sin mención' : "@$ya")) . "\n";
        $h = x_buscar_cuenta($arg);
        echo "En su web: " . ($h !== '' ? "@$h" : 'no aparece') . "\n";
        foreach (http_last() as $l) echo "    $l\n";
    } elseif ($op === '--ver' && (int)$arg) {
        $st = $hilo((int)$arg);
        $h = (string)x_cuenta_de($pdo, x_dominio($st['url'] ?? ''));
        $final = bsky_recorta(x_propuesta($st), x_hueco($h)) . x_cola($h);
        echo "--- tuit ---\n$final " . x_enlace($st) . "\n--- redactor ---\n" . x_intent($final, x_enlace($st)) . "\n";
    } elseif ($op === '--hilo' && (int)$arg) {
        $st = $hilo((int)$arg);
        $pdo->prepare("INSERT INTO x_posts (story_id) VALUES (?) ON DUPLICATE KEY UPDATE status = 'pendiente', created = NOW(), posted_at = NULL")->execute([(int)$arg]);
        $job = x_pedir_texto($pdo, $st);
        echo "Borrador en /x" . ($job ? " (texto pedido a la IA, trabajo $job)" : " (sin texto de la IA: la tarea x_post está apagada; saldrá el titular)") . "\n";
    } elseif ($op === '--estado') {
        echo "x_on = " . cfg('x_on', '0') . "\n";
        foreach ($pdo->query("SELECT p.*, s.title FROM x_posts p JOIN stories s ON s.story_id = p.story_id ORDER BY p.created DESC LIMIT 15") as $r)
            echo "{$r['created']}  #{$r['story_id']}  {$r['status']}  " . mb_strimwidth((string)($r['final'] ?? $r['texto'] ?? $r['title']), 0, 70, '…') . "\n";
        echo "--- cuentas ---\n";
        foreach ($pdo->query("SELECT * FROM x_cuentas ORDER BY cuenta_id DESC LIMIT 15") as $r) echo "{$r['created']}  {$r['dominio']}  " . ($r['handle'] !== '' ? '@' . $r['handle'] : 'sin mención') . "  ({$r['origen']})\n";
    } else {
        echo "Uso: php scripts/x.php --cuenta URL | --ver N | --hilo N | --estado\n";
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
