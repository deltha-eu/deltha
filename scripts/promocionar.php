#!/usr/bin/php
<?php
/** cron: cada minuto -> /usr/bin/php /var/www/deltha/scripts/promocionar.php >> /var/log/deltha-promo.log 2>&1
 *  El intervalo real lo marca config.cycle_minutes (admin -> Ciclo): cada ventana de cycle_minutes tiene UN minuto de
 *  ejecucion, imprevisible desde fuera (ciclo_toca, lib/app.php; cycle_jitter = 0 -> el minuto 0); el resto de veces sale en silencio.
 *  Con --force se ejecuta siempre (pruebas a mano).
 *  Con --huerfanas barre ya las fotos huerfanas de /media (fuentes_barrer_huerfanas; si no, una vez al dia a las 4:00).
 *  Ademas lee las fuentes externas (lib/fuentes.php) cuando vence su intervalo (sources.interval_min) y los grupos de Usenet
 *  marcados (lib/usenet.php, usenet_interval_min). */
declare(strict_types=1);
$_SERVER['REQUEST_METHOD'] = 'CLI';
if (function_exists('proc_nice')) @proc_nice(10);   // el cron cede la CPU a la web (php-fpm): leer feeds y convertir fotos puede esperar
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/ciclo.php';
require __DIR__ . '/../lib/fuentes.php';
require_once __DIR__ . '/../lib/bluesky.php';   // Bluesky (migra-236): lo que sube a portada se publica en la cuenta de Deltha
require_once __DIR__ . '/../lib/telegram.php';
require_once __DIR__ . '/../lib/vitrina.php';   // publicidad (migra-246): lee los anuncios del gestor de Jot Down y devuelve las estadísticas
require_once __DIR__ . '/../lib/x.php';          // X (migra-238): borradores de lo que sube a portada; se publican a mano desde /x
$force = in_array('--force', $argv, true);
$lock = fopen('/tmp/deltha-promo.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
if ($force || ciclo_toca(time())) {
    foreach (run_cycle($pdo) as $l) echo date('c') . "  $l\n";
    // Sigfrid (migra-209): los nombres de los asuntos de hoy y de la semana, ya pedidos al modelo del droplet y guardados, para que el Chat no los espere
    try { require_once __DIR__ . '/../lib/chat.php'; require_once __DIR__ . '/../lib/sigfrid.php'; sigfrid_calentar($pdo); }
    catch (Throwable $e) { echo date('c') . "  sigfrid: ERROR " . $e->getMessage() . "\n"; }
}
try { foreach (bluesky_tick($pdo) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  bluesky: ERROR " . $e->getMessage() . "\n"; }
try { foreach (telegram_tick($pdo) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  telegram: ERROR " . $e->getMessage() . "\n"; }   // Telegram (migra-237)
try { foreach (x_tick($pdo) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  x: ERROR " . $e->getMessage() . "\n"; }   // X (migra-238): busca la cuenta de X de los medios; no publica
try { foreach (vitrina_tick($pdo) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  publicidad: ERROR " . $e->getMessage() . "\n"; }   // publicidad (migra-246)
try { require_once __DIR__ . '/../lib/moderacion.php'; require_once __DIR__ . '/../lib/avisos.php'; require_once __DIR__ . '/../lib/oncf-out.php'; foreach (oncf_tick($pdo) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  oncf: ERROR " . $e->getMessage() . "\n"; }   // ONCF (migra-240): comentarios federados que salen, salud de los pares y negociaciones
try { foreach (fuentes_tick($pdo, $force) as $l) echo date('c') . "  $l\n"; }
catch (Throwable $e) { echo date('c') . "  fuentes: ERROR " . $e->getMessage() . "\n"; }
require __DIR__ . '/../lib/agente.php';   // agentes: envios al radar de noticias de las fuentes (sin modelo)
foreach (lang_tick($pdo) as $l) echo date('c') . "  $l\n";   // idioma de los envios sin el (migra-092)
foreach (url_key_tick($pdo) as $l) echo date('c') . "  $l\n";   // clave canonica del enlace en los envios anteriores (migra-168)
try { foreach (agentes_tick($pdo) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  agentes: ERROR " . $e->getMessage() . "\n"; }
require __DIR__ . '/../lib/usenet.php';   // Usenet (migra-206): mensajes nuevos de los grupos marcados en admin → Usenet
try { foreach (usenet_tick($pdo, $force) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  usenet: ERROR " . $e->getMessage() . "\n"; }
foreach (ana_tick($pdo) as $l) echo date('c') . "  $l\n";   // analitica: cierra los dias completos en ana_daily y poda hits
// lecturas de hilos de foro (migra-170): se olvidan las de hilos archivados y las de mas de forum_reads_days dias (una vez al dia, en la primera pasada tras las 4:00)
if ((int)date('G') === 4 && (int)date('i') < 2) { try {
    $d = max(7, (int)cfg('forum_reads_days', 180));
    $n = $pdo->prepare("DELETE r FROM story_reads r JOIN stories s ON s.story_id = r.story_id WHERE s.status = 'archived' OR (r.read_at < DATE_SUB(NOW(), INTERVAL ? DAY) AND s.last_activity < DATE_SUB(NOW(), INTERVAL ? DAY))"); $n->execute([$d, $d]);   // los hilos de foro ya no caducan (migra-212): la lectura se olvida cuando el hilo lleva ese tiempo parado, y un hilo asi ya no cuenta como pendiente (foros_reads_sql)
    if ($n->rowCount()) echo date('c') . "  foros: podadas " . $n->rowCount() . " lecturas\n";
} catch (Throwable $e) {} }
if ((int)date('G') === 4 && (int)date('i') < 2) { try { $n = usenet_podar($pdo); if ($n) echo date('c') . "  usenet: podados $n mensajes\n"; } catch (Throwable $e) {} }   // hilos caducados (usenet_keep_days)
// fotos huerfanas de la raiz de /media (08/11/2026): una vez al dia, con la poda de las 4:00, o a mano con --huerfanas
if (in_array('--huerfanas', $argv, true) || ((int)date('G') === 4 && (int)date('i') < 2)) {
    try { foreach (fuentes_barrer_huerfanas($pdo) as $l) echo date('c') . "  $l\n"; } catch (Throwable $e) { echo date('c') . "  media: ERROR " . $e->getMessage() . "\n"; }
    // galeria de fotos de /enviar (24/11/2026): carpetas de envios que se quedaron a medias
    try { require_once __DIR__ . '/../lib/imagen.php'; $nc = imagen_cand_barrer(); if ($nc) echo date('c') . "  media: $nc galerias temporales borradas\n"; }
    catch (Throwable $e) { echo date('c') . "  media: ERROR " . $e->getMessage() . "\n"; }
}
flock($lock, LOCK_UN);
