<?php
/** Contador de la publicidad (migra-246). Recibe por POST: a = anuncios que han entrado en pantalla, b = anuncio en el que se ha
 *  pulsado. No usa cookies ni guarda nada de quien lee: solo suma en el total del día (vit_dia). Lo llama /app/vt.js. */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(204); exit; }
$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('~bot|crawl|spider|slurp|fetch|monitor|curl|wget|python|headless|lighthouse|preview~i', $ua)) { http_response_code(204); exit; }
$a = isset($_POST['a']) && is_string($_POST['a']) ? $_POST['a'] : '';
$b = isset($_POST['b']) && is_string($_POST['b']) ? $_POST['b'] : '';
if (($a === '' && $b === '') || strlen($a) > 2000 || strlen($b) > 100) { http_response_code(204); exit; }
require __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/vitrina.php';
try {
    if (vit_on()) {
        if ($a !== '') vit_contar($pdo, $a, 'vistas', 30);
        if ($b !== '') vit_contar($pdo, $b, 'clics', 1);
    }
} catch (Throwable $e) { /* migra-246 sin aplicar: no se cuenta */ }
http_response_code(204);
