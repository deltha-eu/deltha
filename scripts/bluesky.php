#!/usr/bin/php
<?php
/** Bluesky a mano (migra-236). El cron no llama a este script: publica solo desde scripts/promocionar.php (bluesky_tick).
 *    php scripts/bluesky.php --probar          abre sesión con lo de [bluesky] de config.ini y dice con qué cuenta; no publica nada
 *    php scripts/bluesky.php --ver N           enseña lo que se publicaría del hilo N, sin publicarlo
 *    php scripts/bluesky.php --hilo N          publica ahora el hilo N (aunque bluesky_on esté a 0) y lo apunta en bluesky_posts
 *    php scripts/bluesky.php --estado          las últimas 15 filas de bluesky_posts */
declare(strict_types=1);
$_SERVER['REQUEST_METHOD'] = 'CLI';
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/bluesky.php';

$op = $argv[1] ?? '';
$n  = (int)($argv[2] ?? 0);
$hilo = function (int $id) use ($pdo): array {
    $q = $pdo->prepare("SELECT * FROM stories WHERE story_id = ?"); $q->execute([$id]);
    $st = $q->fetch();
    if (!$st) { fwrite(STDERR, "No existe el hilo $id\n"); exit(1); }
    return $st;
};
try {
    if ($op === '--probar') {
        if (!bsky_configurado()) { fwrite(STDERR, "Faltan handle y app_password en [bluesky] de /etc/deltha/config.ini\n"); exit(1); }
        $s = bsky_sesion($pdo, true);
        echo "Sesión abierta: @{$s['handle']} ({$s['did']}) en " . bsky_cred()['service'] . "\n";
        echo "bluesky_on = " . cfg('bluesky_on', '0') . (cfg('bluesky_on', '0') === '1' ? " (publicando las portadas)\n" : " (apagado: ponlo a 1 en admin → Config para que publique)\n");
    } elseif ($op === '--ver' && $n) {
        $p = bsky_componer($hilo($n));
        echo "--- texto (" . bsky_grafemas($p['text']) . " de " . BSKY_MAX_GRAFEMAS . ") ---\n{$p['text']}\n--- tarjeta ---\n{$p['uri']}\n{$p['title']}\n{$p['description']}\nfoto: " . ($p['image'] ?? 'sin foto') . "\nidioma: " . ($p['lang'] ?: '—') . "\n";
    } elseif ($op === '--hilo' && $n) {
        $st = $hilo($n);
        $ya = $pdo->prepare("SELECT uri FROM bluesky_posts WHERE story_id = ? AND status = 'publicado'"); $ya->execute([$n]);
        if ($ya->fetchColumn()) { fwrite(STDERR, "El hilo $n ya está publicado en Bluesky\n"); exit(1); }
        $r = bsky_publicar($pdo, $st);
        $pdo->prepare("INSERT INTO bluesky_posts (story_id, status, uri, tries, tried_at, posted_at) VALUES (?, 'publicado', ?, 1, NOW(), NOW())
                       ON DUPLICATE KEY UPDATE status = 'publicado', uri = VALUES(uri), error = NULL, tries = tries + 1, tried_at = NOW(), posted_at = NOW()")->execute([$n, $r['uri']]);
        echo "Publicado: {$r['url']}\n";
    } elseif ($op === '--estado') {
        foreach ($pdo->query("SELECT b.*, s.title FROM bluesky_posts b JOIN stories s ON s.story_id = b.story_id ORDER BY b.created DESC LIMIT 15") as $r)
            echo "{$r['created']}  #{$r['story_id']}  {$r['status']}" . ($r['tries'] ? " ({$r['tries']})" : '') . "  " . mb_strimwidth((string)$r['title'], 0, 60, '…') . ($r['error'] ? "\n    {$r['error']}" : '') . "\n";
    } else {
        echo "Uso: php scripts/bluesky.php --probar | --ver N | --hilo N | --estado\n";
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
