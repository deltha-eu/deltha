<?php
/**
 * /oncf.php — puerta de ONCF (migra-240, lib/oncf.php). La usan SOLO otros sitios, de servidor a servidor; no es una pagina.
 * Apache le pasa dos rutas (apache.conf.example):
 *   GET  /.well-known/oncf.json   documento de descubrimiento: dominio, puntos de entrada, capacidades y clave publica
 *   POST /oncf/v1/<punto>         federation-requests, health, comments, updates, deletions, skips, control, batch
 * Toda peticion POST va firmada con Ed25519 por el dominio que la envia y toda respuesta va firmada por Deltha.
 * Con oncf_on = 0, o sin clave en [oncf] de config.ini, todo responde 404.
 */
define('DDD_PUBLIC', 1);   // sin la puerta de la clave de acceso: la protege la firma
$_SERVER['HTTP_USER_AGENT'] = 'oncf-fetch ' . (string)($_SERVER['HTTP_USER_AGENT'] ?? '');   // llamada de servidor a servidor: que lib/app.php no la cuente como visitante (presencia)
require __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/moderacion.php';
require_once __DIR__ . '/../lib/avisos.php';
require_once __DIR__ . '/../lib/oncf.php';

$uri = (string)($_SERVER['REQUEST_URI'] ?? '');
$path = (string)parse_url($uri, PHP_URL_PATH);
if (!oncf_migrada() || !oncf_on()) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit("ONCF no esta activo\n"); }
if ($path === '/.well-known/oncf.json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('Access-Control-Allow-Origin: *');
    echo json_encode(oncf_discovery_doc(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}
oncf_handle($pdo, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $uri);
