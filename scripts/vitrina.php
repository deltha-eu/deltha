#!/usr/bin/php
<?php
/** Publicidad a mano (migra-246). El cron no llama a este script: lee los anuncios desde scripts/promocionar.php (vitrina_tick).
 *    php scripts/vitrina.php --probar    comprueba la dirección y la clave contra el gestor de Jot Down; no guarda nada
 *    php scripts/vitrina.php --leer      lee ahora los anuncios, copia las imágenes y manda las estadísticas (aunque vitrina_on esté a 0)
 *    php scripts/vitrina.php --estado    huecos, anuncios recibidos y última lectura */
declare(strict_types=1);
$_SERVER['REQUEST_METHOD'] = 'CLI';
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/vitrina.php';

$op = $argv[1] ?? '';
try {
    if ($op === '--probar') {
        echo "Dirección: " . (vit_url() ?: '(falta: vitrina_url en admin → Publicidad)') . "\nCabecera:  " . vit_cabecera() . "\nClave:     " . (vit_cred()['clave'] !== '' ? 'puesta' : '(falta: sección [vitrina] de /etc/deltha/config.ini, clave = "…")') . "\n";
        $j = vit_llamar('GET');
        if (empty($j['ok'])) throw new RuntimeException((string)($j['error'] ?? 'error'));
        $ps = (array)($j['piezas'] ?? []);
        echo "Responde: " . count($ps) . " anuncios de imagen marcados para «" . vit_cabecera() . "», " . count((array)($j['grupos'] ?? [])) . " grupos"
           . ((int)($j['no_imagen'] ?? 0) ? ", y " . (int)$j['no_imagen'] . " que no son de imagen (no se pintan en Deltha)" : '') . "\n";
        foreach ($ps as $a) echo "  #" . (int)$a['id'] . "  " . (string)$a['titulo'] . "  →  " . (string)$a['imagen'] . "\n";
        echo "vitrina_on = " . cfg('vitrina_on', '0') . (vit_on() ? " (encendida)\n" : " (apagada: enciéndela en admin → Publicidad)\n");
    } elseif ($op === '--leer') {
        foreach (vitrina_tick($pdo, true) as $l) echo "$l\n";
    } elseif ($op === '--estado') {
        echo "Última lectura: " . (cfg('vitrina_estado', '') ?: 'ninguna') . "\n\nHuecos:\n";
        foreach ($pdo->query("SELECT * FROM vit_huecos ORDER BY FIELD(zona, 'superior', 'superior-movil', 'lateral'), tras, hueco_id") as $h)
            echo sprintf("  %-15s %-8s %s #%d%s\n", $h['zona'], (int)$h['activo'] ? 'activo' : 'apagado', $h['tipo'], $h['ref'], $h['zona'] === 'lateral' ? "  (tras {$h['tras']} cajas)" : '');
        echo "\nAnuncios:\n";
        foreach ($pdo->query("SELECT * FROM vit_piezas ORDER BY viva DESC, pieza_id") as $p)
            echo sprintf("  #%-5d %-9s %4d×%-4d %s%s\n", $p['pieza_id'], (int)$p['viva'] ? ($p['fichero'] !== '' ? 'ok' : 'SIN IMG') : 'retirado', $p['ancho'], $p['alto'], $p['titulo'], $p['error'] !== '' ? "  [{$p['error']}]" : '');
    } else {
        fwrite(STDERR, "Uso: php scripts/vitrina.php --probar | --leer | --estado\n"); exit(2);
    }
} catch (Throwable $e) { fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n"); exit(1); }
