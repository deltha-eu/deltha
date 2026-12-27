#!/usr/bin/php
<?php
/** Telegram a mano (migra-237). El cron no llama a este script: publica solo desde scripts/promocionar.php (telegram_tick).
 *    php scripts/telegram.php --probar     comprueba el token, el canal (telegram_chat) y que el bot puede publicar en él; no publica nada
 *    php scripts/telegram.php --ver N      enseña lo que se mandaría del hilo N, sin mandarlo
 *    php scripts/telegram.php --hilo N     manda ahora el hilo N (aunque telegram_on esté a 0) y lo apunta en telegram_posts
 *    php scripts/telegram.php --estado     las últimas 15 filas de telegram_posts */
declare(strict_types=1);
$_SERVER['REQUEST_METHOD'] = 'CLI';
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/telegram.php';

$op = $argv[1] ?? '';
$n  = (int)($argv[2] ?? 0);
$hilo = function (int $id) use ($pdo): array {
    $q = $pdo->prepare("SELECT * FROM stories WHERE story_id = ?"); $q->execute([$id]);
    $st = $q->fetch();
    if (!$st) { fwrite(STDERR, "No existe el hilo $id\n"); exit(1); }
    return $st;
};
$falta = function (): void {
    if (tg_cred()['token'] === '') { fwrite(STDERR, "Falta el token del bot: sección [telegram] de /etc/deltha/config.ini (token = \"…\")\n"); exit(1); }
    if (tg_chat() === '') { fwrite(STDERR, "Falta el canal: telegram_chat en admin → Config (p. ej. @deltha_eu)\n"); exit(1); }
};
try {
    if ($op === '--probar') {
        $falta();
        $me = tg_api('getMe');
        if (empty($me['ok'])) throw new RuntimeException('el token no vale. ' . tg_error($me));
        echo "Bot: @{$me['result']['username']} ({$me['result']['first_name']})\n";
        $ch = tg_api('getChat', ['chat_id' => tg_chat()]);
        if (empty($ch['ok'])) throw new RuntimeException('el bot no ve el canal ' . tg_chat() . ' (¿está añadido como administrador?). ' . tg_error($ch));
        echo "Canal: " . ($ch['result']['title'] ?? '') . " (" . tg_chat() . ", {$ch['result']['type']})\n";
        $m = tg_api('getChatMember', ['chat_id' => tg_chat(), 'user_id' => $me['result']['id']]);
        $st = $m['result']['status'] ?? '';
        $puede = $st === 'creator' || ($st === 'administrator' && !empty($m['result']['can_post_messages']));
        echo $puede ? "Permisos: el bot es administrador y puede publicar\n" : "Permisos: EL BOT NO PUEDE PUBLICAR (estado: " . ($st ?: tg_error($m)) . "). Hazlo administrador del canal con «Publicar mensajes»\n";
        echo "telegram_on = " . cfg('telegram_on', '0') . (cfg('telegram_on', '0') === '1' ? " (publicando las portadas)\n" : " (apagado: ponlo a 1 en admin → Config para que publique)\n");
        exit($puede ? 0 : 1);
    } elseif ($op === '--ver' && $n) {
        $p = tg_componer($hilo($n));
        echo "--- mensaje (HTML de Telegram) ---\n{$p['html']}\n--- foto ---\n" . ($p['image'] ?? 'sin foto: saldrá como texto') . "\n";
    } elseif ($op === '--hilo' && $n) {
        $falta();
        $st = $hilo($n);
        $ya = $pdo->prepare("SELECT 1 FROM telegram_posts WHERE story_id = ? AND status = 'publicado'"); $ya->execute([$n]);
        if ($ya->fetchColumn()) { fwrite(STDERR, "El hilo $n ya está publicado en Telegram\n"); exit(1); }
        $r = tg_publicar($st);
        $pdo->prepare("INSERT INTO telegram_posts (story_id, status, message_id, tries, tried_at, posted_at) VALUES (?, 'publicado', ?, 1, NOW(), NOW())
                       ON DUPLICATE KEY UPDATE status = 'publicado', message_id = VALUES(message_id), error = NULL, tries = tries + 1, tried_at = NOW(), posted_at = NOW()")->execute([$n, $r['message_id']]);
        echo "Publicado" . ($r['url'] !== '' ? ": {$r['url']}" : " (mensaje {$r['message_id']})") . "\n";
    } elseif ($op === '--estado') {
        foreach ($pdo->query("SELECT b.*, s.title FROM telegram_posts b JOIN stories s ON s.story_id = b.story_id ORDER BY b.created DESC LIMIT 15") as $r)
            echo "{$r['created']}  #{$r['story_id']}  {$r['status']}" . ($r['tries'] ? " ({$r['tries']})" : '') . "  " . mb_strimwidth((string)$r['title'], 0, 60, '…') . ($r['error'] ? "\n    {$r['error']}" : '') . "\n";
    } else {
        echo "Uso: php scripts/telegram.php --probar | --ver N | --hilo N | --estado\n";
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
