<?php
/**
 * lib/i18n.php — idioma de la interfaz: es (fuente), ca, eu, gl, en, fr, de, it, pt, tr.
 *
 * Las cadenas del codigo estan en español y son la clave: t('Portada') devuelve la
 * traduccion del idioma activo o la propia clave si no la hay. Con argumentos usa
 * vsprintf: t('hace %d min', $n). Los diccionarios estan en lib/lang/<idioma>.php.
 *
 * Orden de preferencia del idioma: ?lang= en la URL (probar sin guardar) >
 * users.lang > cookie ddd_lang (solo anonimos que eligieron idioma en el menu) > cabecera Accept-Language del navegador > es.
 * Se traduce la interfaz publica; admin y moderacion siguen en español. Las paginas editables
 * (que-es, privacidad, normas, algoritmo) tienen una fila por idioma en pages (slug «normas.en»…,
 * migra-050) y page_get() cae en la española si falta la traduccion.
 */
declare(strict_types=1);

const DDD_LANGS = ['es' => 'Español', 'ca' => 'Català', 'eu' => 'Euskara', 'gl' => 'Galego', 'en' => 'English', 'fr' => 'Français', 'de' => 'Deutsch', 'it' => 'Italiano', 'pt' => 'Português', 'tr' => 'Türkçe'];
$I18N = [];

function lang(): string {
    if (!empty($GLOBALS['DDD_LANG_FORZADO'])) return (string)$GLOBALS['DDD_LANG_FORZADO'];   // lang_forzar(): Sigfrid contesta en el idioma de la pregunta
    static $l = null;
    if ($l !== null) return $l;
    $c = [(string)($_GET['lang'] ?? ''), (string)(user()['lang'] ?? ''), user() ? '' : (string)($_COOKIE['ddd_lang'] ?? '')];
    foreach (explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $part) $c[] = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
    foreach ($c as $x) if (isset(DDD_LANGS[$x])) return $l = $x;
    return $l = 'es';
}
/** Cambia el idioma de t() y de lang() durante un rato (03/12/2026): Sigfrid contesta en el idioma en que le preguntan, no en el
 *  de la interfaz de quien pregunta. Devuelve lo que hay que pasar a lang_restaurar() al terminar. */
function lang_forzar(string $l): array {
    global $I18N;
    $antes = [$GLOBALS['DDD_LANG_FORZADO'] ?? null, $I18N];
    if (!isset(DDD_LANGS[$l])) return $antes;
    $GLOBALS['DDD_LANG_FORZADO'] = $l;
    $f = __DIR__ . "/lang/$l.php";
    $I18N = ($l !== 'es' && is_file($f)) ? (require $f) : [];
    return $antes;
}
function lang_restaurar(array $antes): void {
    global $I18N;
    $GLOBALS['DDD_LANG_FORZADO'] = $antes[0];
    $I18N = $antes[1];
}
function i18n_load(): void {
    global $I18N;
    $l = lang();
    $f = __DIR__ . "/lang/$l.php";
    $I18N = ($l !== 'es' && is_file($f)) ? (require $f) : [];
}
function t(string $k, ...$a): string {
    global $I18N;
    $s = $I18N[$k] ?? $k;
    return $a ? vsprintf($s, $a) : $s;
}
/** Como t(), pero en el idioma indicado (el del destinatario de un mensaje, no el de quien lo envia). Diccionarios en cache. */
function t_in(string $lang, string $k, ...$a): string {
    static $D = [];
    if (!isset($D[$lang])) { $f = __DIR__ . "/lang/$lang.php"; $D[$lang] = ($lang !== 'es' && isset(DDD_LANGS[$lang]) && is_file($f)) ? (require $f) : []; }
    $s = $D[$lang][$k] ?? $k;
    return $a ? vsprintf($s, $a) : $s;
}
