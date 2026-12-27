<?php
/**
 * lib/sigfrid.php — Sigfrid, el ayudante del Chat (migra-182, 09/11/2026). El nombre es por el psiquiatra de IA de «Pórtico».
 *
 * Es una cuenta normal (config sigfrid_login, «Sigfrid») que responde en el Chat a quien le habla: con @Sigfrid en cualquier
 * parte del mensaje o empezando por «Sigfrid, …». Contesta siempre como respuesta (#N) al mensaje que le pregunta.
 *
 * Dos capas, y la primera basta para funcionar:
 *   1. Reglas en PHP (sigfrid_intencion): expresiones regulares sobre el texto sin acentos. Lo previsto —radar, ganador y tema del
 *      concurso de relatos, medio mas leido, noticia mas votada o leida, ayuda— se resuelve al instante y sin modelo.
 *   2. Si las reglas no entienden la frase y hay sigfrid_ia_url, se le pregunta de forma SINCRONA a un servidor OpenAI-compatible
 *      (/v1/chat/completions: llama-server, Strata, vLLM...) con un esquema JSON cerrado: el modelo solo elige la accion y el
 *      periodo, nunca redacta la respuesta ni ve datos. Tope sigfrid_ia_timeout_ms (8 s); si no llega, la ayuda. Pensado para un modelo
 *      pequeño en el propio droplet (LFM3-1.7B con llama-server), no para la capa asincrona de lib/ia.php: el Chat no puede esperar
 *      a que el PC de la redaccion pida trabajo.
 *
 * Reglas (14/11/2026): las dudas de funcionamiento («¿hace falta aura para editar un comentario?») se contestan con la tabla config
 *   (sus descripciones) al instante; si ninguna encaja, el PC redacta con todas las reglas en el paquete; sin PC, las paginas de ayuda.
 * Memoria del hilo (sigfrid_contexto): «¿y este mes?» o «¿y hoy?» tras una pregunta heredan su accion con el periodo nuevo.
 * Las respuestas salen de consultas fijas (sigfrid_accion) y solo cuentan lo que cualquiera ve en la web: nada de admin ni privado.
 * Los textos van en el idioma de quien pregunta (t(): la peticion es la suya). Nunca rompe el Chat: todo va en try/catch.
 */
declare(strict_types=1);

/** Acciones que Sigfrid sabe hacer (las mismas para las reglas y para el esquema del modelo). */
const SIGFRID_ACCIONES = ['radar', 'portada', 'concurso_ganador', 'concurso_tema', 'medio_leido', 'noticia_top', 'comunidad_activa', 'temas', 'top_enviador', 'conectados', 'proximo_ciclo', 'mis_envios', 'ultimos_comentarios', 'origen', 'reglas', 'ayuda'];
/** Acciones a las que el periodo (hoy / semana / mes) les cambia la respuesta: una continuacion «¿y este mes?» solo tiene sentido con estas. */
/** Lo que contesta a cualquier pregunta que no vaya de Deltha (decision de Angel, 09/11/2026; sin traducir: es un chiste). Veinte variantes
 *  al estilo de Chiquito de la Calzada, una al azar cada vez (sigfrid_fuera()); todas dicen lo mismo: que solo atiende cosas de Deltha. */
const SIGFRID_FUERAS = [
    'Estimado fistro diodenal, solo atiendo cuestiones relacionadas con Deltha. ¡Hasta luego Lucas!',
    '¡No puedor, no puedor! Eso no va de Deltha, pecador de la pradera. Pregúntame por el radar o la portada y hablamos.',
    'Te das cuen, torpedo: aquí solo se habla de Deltha. Lo demás, por la gloria de mi madre, no me lo sé.',
    '¡Jarl! Eso es del mundo exterior. Yo soy un fistro de Deltha y de Deltha no me muevo. ¡Condemor!',
    'Pecadorrr de la praderaaa, que eso no es de Deltha. Pregúntame cosas de aquí dentro, que es donde sé ir.',
    'Siéntate ahí, criaturita, que te lo explico: solo atiendo cuestiones de Deltha. Lo tuyo no lo veo, ¡hasta luego Lucas!',
    'Eso no me lo sé, cobarde. Que yo soy el ayudante de Deltha, no el teletexto. ¡Al ataquerrr… pero con el radar!',
    '¡Fistro diodenal! Eso se sale de Deltha por la tangente. Vuelve con una pregunta de la casa y te la miro.',
    'Por la gloria de mi madre que eso no va de Deltha. ¿Te da cuen? Pregúntame por las comunidades, que ahí me duelen prendas.',
    'No puedorrr. Mi cabeza está en el radar y en la portada de Deltha; lo de fuera, que lo mire otro fistro.',
    '¡Gromenauer! Eso no es de Deltha ni con ganas. Si quieres saber quién va ganando el concurso, eso sí, pecador.',
    'Jarl, qué pregunta más sexy, pero no va de Deltha. Yo solo sé de lo que pasa aquí dentro. ¡Hasta luego Lucas!',
    'Te lo digo con cariño, torpedo: eso no es de Deltha. Pregúntame por el medio más leído y te caerás de espaldas.',
    'Eso es del grupo Toro, pecador, no de Deltha. Yo atiendo lo de aquí: radar, portada, foros y poco más.',
    'Condemor, condemor… eso se escapa de Deltha. Tráeme una pregunta de la casa y verás qué finura.',
    '¡Ay, mi fistro! Eso no va de Deltha. Yo soy un bot de barrio: solo sé lo que pasa en esta web.',
    'Caballo blanco, caballo negro, pero de Deltha. Lo demás no lo atiendo, pecador de la pradera.',
    'No te digo trigo por no llamarte Rodrigor, pero eso no va de Deltha. Pregunta por aquí dentro y te lo miro.',
    'Ese tema me pilla fuera de Deltha, diodenal. Lo que sí: quién ha enviado más, qué hay en portada y cuántos estamos. ¡Jarl!',
    'Hasta luego Lucas, que eso no es de Deltha. Cuando quieras saber del radar o del concurso, aquí me tienes, fistro.',
];
const SIGFRID_FUERA = SIGFRID_FUERAS[0];   // la de siempre, por si alguien la referencia
/** Las de Chiquito solo en castellano; en los demas idiomas, una frase neutra en el idioma de quien pregunta (10/11/2026). */
function sigfrid_fuera(?string $lang = null): string {
    $lang = $lang ?? lang();
    if ($lang !== 'es') return t_in($lang, 'Solo atiendo cuestiones relacionadas con Deltha: pregúntame por el radar, la portada, los medios o las comunidades.');
    return SIGFRID_FUERAS[random_int(0, count(SIGFRID_FUERAS) - 1)];
}
/** Dudas de la cuenta (19/12/2026, pedido por Ángel: a «¿cómo cambio el email?» contestaba «eso no lo sé mirar»): respuestas fijas, sin
 *  modelo. No estan en SIGFRID_ACCIONES porque el clasificador del droplet no las necesita: las encajan las reglas o no las encaja nadie. */
const SIGFRID_CUENTA = ['cuenta_activacion', 'cuenta_correo', 'cuenta_clave', 'cuenta_baja', 'cuenta_nick', 'cuenta_idioma', 'interfaz_fallo', 'interfaz_giro'];   // las dos de la interfaz (27/12/2026) van aquí por ser, como las de la cuenta, texto fijo sin modelo
/** Correo de contacto que da Sigfrid cuando algo solo se arregla a mano (el de /privacidad). */
const SIGFRID_CONTACTO = 'info@deltha.eu';
const SIGFRID_CON_PERIODO = ['medio_leido', 'noticia_top', 'comunidad_activa', 'temas', 'top_enviador', 'mis_envios', 'ultimos_comentarios'];

function sigfrid_on(): bool { return (string)cfg('sigfrid_enabled', '1') === '1'; }

/** La cuenta de Sigfrid (fila de users) o null si no existe. */
function sigfrid_user(PDO $pdo): ?array {
    static $u = false;
    if ($u !== false) return $u;
    try { $q = $pdo->prepare("SELECT * FROM users WHERE login = ?"); $q->execute([(string)cfg('sigfrid_login', 'Sigfrid')]); $u = $q->fetch() ?: null; }
    catch (Throwable $e) { $u = null; }
    return $u;
}

/** ¿Le hablan a Sigfrid? «@Sigfrid …» en cualquier sitio, o el mensaje empieza por «Sigfrid» seguido de coma, dos puntos o espacio. */
function sigfrid_dirigido(string $content, string $login = ''): bool {
    $l = preg_quote($login !== '' ? $login : (string)cfg('sigfrid_login', 'Sigfrid'), '~');
    return (bool)preg_match("~(?<![\\w@])@$l\\b|^\\s*(#\\d+\\s+)*$l\\s*[,:]?\\s~iu", $content);   // «#508 Sigfrid, …» tambien (14/11/2026)
}

/** Texto en minusculas, sin acentos, sin la mencion a Sigfrid y con los espacios compactados: sobre esto van las reglas. */
function sigfrid_normaliza(string $t, string $login = ''): string {
    $l = preg_quote($login !== '' ? $login : (string)cfg('sigfrid_login', 'Sigfrid'), '~');
    $t = preg_replace("~(?<![\\w@])@$l\\b|^\\s*$l\\s*[,:]?~iu", ' ', $t);
    $t = preg_replace('~(?<!\\w)#\\d+\\b~', ' ', $t);   // las citas (#508) no son texto: sin esto «#508 @Sigfrid ¿y para…?» no parecia una continuacion (14/11/2026)
    $t = preg_replace("~^\\s*$l\\s*[,:]?~iu", ' ', $t);   // «#508 Sigfrid, …»: el nombre tras la cita
    $t = preg_replace('/[¿¡?!«»"]+/u', ' ', $t);   // «¿y este mes?»: los signos no son texto (sin esto «¿y…» no empezaba por «y» y no era continuacion)
    $t = mb_strtolower($t, 'UTF-8');
    $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'ç' => 'c']);
    return trim(preg_replace('/\s+/u', ' ', $t));
}

/** Periodo que la frase dice expresamente, o null si no dice ninguno (para heredarlo de la pregunta anterior). */
function sigfrid_periodo_explicito(string $n): ?string {
    if (preg_match('/\b(hoy|today|avui|hoxe|gaur|oggi|heute|hoje|bugun|aujourd)/u', $n)) return 'hoy';
    if (preg_match('/\b(mes|month|mois|monat|hilabete|mese|ay)\b/u', $n)) return 'mes';
    if (preg_match('/\b(semana|week|setmana|astea?|settimana|woche|hafta)\b/u', $n)) return 'semana';
    return null;
}
/** Periodo pedido en la frase: hoy, semana (por defecto) o mes. */
function sigfrid_periodo(string $n): string { return sigfrid_periodo_explicito($n) ?? 'semana'; }
/** Condicion SQL de fecha para un periodo sobre la columna $col. */
function sigfrid_desde(string $periodo, string $col): string {
    return $periodo === 'hoy' ? "$col >= CURDATE()" : ($periodo === 'mes' ? "$col >= NOW() - INTERVAL 30 DAY" : "$col >= NOW() - INTERVAL 7 DAY");
}
/** «hoy» / «esta semana» / «este mes» para la respuesta. */
function sigfrid_periodo_txt(string $periodo): string {
    return $periodo === 'hoy' ? t('hoy') : ($periodo === 'mes' ? t('este mes') : t('esta semana'));
}

/** Idioma en que está escrita la pregunta (03/12/2026): a una pregunta en castellano Sigfrid contestaba en inglés si quien preguntaba
 *  tenía la interfaz o el navegador en inglés. Cuenta palabras corrientes de cada idioma; si ninguno llega a dos, o hay empate, gana el
 *  de la interfaz ($defecto) cuando está entre los empatados, y si no el castellano. Solo los diez idiomas de Deltha. */
function sigfrid_idioma(string $content, string $login, string $defecto): string {
    static $W = [
        'es' => 'que el la los las un una es en por para como cuando donde puedo puede esta estan hay mi mis del al con se lo si ya esto eso pero muy mas quien cual cuanto cuantos cuantas noticia noticias comentario comentarios envio envios he ha han tengo hacer sobre sin tambien porque',
        'ca' => 'que el la els les un una es en per com quan on puc pot esta hi ha amb meu meva dels al si ja aixo pero molt mes qui quin quina quant quants noticia noticies comentari comentaris enviament tinc fer sobre sense tambe perque i o',
        'gl' => 'que o a os as un unha e en por para como cando onde podo pode esta hai meu mina do da ao con se si xa isto pero moi mais quen cal canto cantos nova novas comentario comentarios envio teno facer sobre sen tamen porque non',
        'eu' => 'zer nola noiz non nor zein zenbat da dira dago daude eta edo bat nire dut ditut ezin ahal albiste albisteak iruzkin iruzkinak bidalketa bai ez hau hori baina oso gehiago gabe ere zergatik',
        'en' => 'what how when where who which the is are a an in for my can do does did i you it of to and or not this that but very more news comment comments post posts story stories have has with without also why much many',
        'fr' => 'que quoi comment quand ou qui quel quelle le la les un une est sont en pour mon ma mes puis peut je tu il du des au avec ce cette mais tres plus article articles commentaire commentaires envoi ai a avoir sur sans aussi pourquoi combien et pas',
        'de' => 'was wie wann wo wer welche welcher der die das ein eine ist sind in fur mein meine kann ich du es von zu und oder nicht dies aber sehr mehr nachricht nachrichten kommentar kommentare beitrag habe hat mit ohne auch warum viel viele',
        'it' => 'che cosa come quando dove chi quale il lo la gli le un una e sono in per mio mia posso puo io tu del della al con questo ma molto piu notizia notizie commento commenti invio ho ha avere su senza anche perche quanto quanti non',
        'pt' => 'que o a os as um uma e sao em por para como quando onde quem qual posso pode eu tu voce do da ao com isto mas muito mais noticia noticias comentario comentarios envio tenho tem fazer sobre sem tambem porque quanto quantos nao meu minha',
        'tr' => 've veya bir bu su ne nasil neden nerede kim hangi kac mi mu var yok icin ile benim ben sen haber haberler yorum yorumlar gonderi cok daha ama degil gibi kadar',
    ];
    static $S = null;
    if ($S === null) { $S = []; foreach ($W as $l => $ws) $S[$l] = array_flip(explode(' ', $ws)); }
    $t = sigfrid_normaliza($content, $login);
    $n = array_fill_keys(array_keys($S), 0);
    foreach (preg_split('/[^\p{L}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) as $w) foreach ($S as $l => $set) if (isset($set[$w])) $n[$l]++;
    if (preg_match('/[¿¡]/u', $content)) $n['es'] += 2;                      // solo el castellano (y el gallego, que empata y cede) abre con ¿ ¡
    if (preg_match('/ñ/iu', $content)) { $n['es']++; $n['gl']++; $n['eu']++; }
    if (preg_match('/[ğışİ]/u', $content)) $n['tr'] += 2;
    if (preg_match('/ß|[äöü]\w/iu', $content)) $n['de']++;
    if (preg_match('/[ãõ]/iu', $content)) $n['pt'] += 2;
    if (preg_match('/l·l|[àèò]/iu', $content)) $n['ca']++;
    $max = max($n);
    if ($max < 2) return $defecto;
    $top = array_keys($n, $max, true);
    if (count($top) === 1) return $top[0];
    if (in_array($defecto, $top, true)) return $defecto;
    return in_array('es', $top, true) ? 'es' : $top[0];
}

/** Capa 1: reglas. Devuelve ['accion' => …, 'periodo' => …] o null si no entiende la frase. */
function sigfrid_intencion(string $content, string $login = '', bool $reglas = true): ?array {   // $reglas = false: sin la regla de funcionamiento (segunda pasada)
    $n = sigfrid_normaliza($content, $login);
    if ($n === '') return ['accion' => 'ayuda', 'periodo' => 'semana'];
    $p = sigfrid_periodo($n);
    // su nombre y su historia (06/12/2026): «¿por qué te llamas Sigfrid?», «¿cuál es tu historia?», «¿de dónde viene tu nombre?». Lo primero:
    // «¿qué significa tu nombre?» caia en las reglas de funcionamiento. «¿quién eres?» sigue siendo la ayuda.
    if (preg_match('/\bte llamas\b|\b(tu|vuestro|el teu|o teu|ton|dein|il tuo|zure|senin) (nombre|nom|nome|name|izena|ad[iı]n?)\b|\btu (historia|origen|biografia|pasado)\b|\bde donde (vienes|sales|viene tu|sale tu)\b|\bquien te (puso|bautizo|llamo)\b'
                 . '|\b(portico|gateway|pohl|von shrink|heechee|broadhead)\b|\b(why|how) .*\b(your name|you called|you named)\b|\byour (name|story|origin|backstory)\b|\bt appelles\b|\bheisst du\b|\bti chiami\b|\bte chamas\b|\bet dius\b/u', $n))
        return ['accion' => 'origen', 'periodo' => $p];
    // la cuenta (19/12/2026): correo de activación que no llega, cambiar el correo o la contraseña, darse de baja, cambiar el nombre, el idioma de la interfaz (21/12). Antes que
    // la ayuda («hola, ¿cómo cambio el email?») y que las reglas de funcionamiento, que se quedaban con «borrar», «editar» y «puedo».
    if (($c = sigfrid_cuenta_intencion($n)) !== null) return ['accion' => $c, 'periodo' => $p];
    // la interfaz (27/12/2026): un botón tapado por un menú es un aviso de fallo, no una consulta ni una duda de aura; y girar la pantalla no es ajeno a Deltha
    if (($c = sigfrid_interfaz_intencion($n)) !== null) return ['accion' => $c, 'periodo' => $p];
    // ¿se admite este dominio de correo? (19/12/2026): «¿está netscape.net en la lista blanca?», «¿puedo registrarme con un correo de x.org?».
    // Hace falta un dominio (o un correo entero) en la frase y que hable de las listas o del correo: «¿está vetado elmundo.es?» a secas es de fuentes.
    if (($d = sigfrid_dominio_en($n)) !== null && preg_match('/\blista (blanca|negra)\b|\b(white|black|allow|block) ?list\w*\b|\b(correos?|e ?-?mails?|mails?|registr\w*|cuentas?|temporal(es)?|desechables?)\b/u', $n)) {
        $GLOBALS['SIGFRID_DOMINIO'] = $d;
        return ['accion' => 'dominio_correo', 'periodo' => $p];
    }
    // lo mismo con el nombre a secas (19/12/2026): «¿está netscape en la lista blanca de correos?». Sin extensión no hay dominio que mirar,
    // así que se buscan en las dos listas los que se llamen así (netscape.net, netscape.com…). Solo cuando se pregunta si algo ESTÁ en una
    // lista: «¿qué es la lista blanca?» sigue siendo una duda de funcionamiento.
    if ($d === null && preg_match('/\b(esta|estan|estais|figura\w*|aparece\w*|sale|salen|teneis|tienes|hay|is|are)\b.*\b(en|in|on)\b (la |las |the )?(lista (blanca|negra)|listas|(white|black|allow|block) ?list)/u', $n)) {
        $GLOBALS['SIGFRID_DOMINIO'] = implode(',', sigfrid_dominios_por_nombre($n)) ?: '?';   // «?»: no hay ninguno con ese nombre, y se pide el dominio entero
        return ['accion' => 'dominio_correo', 'periodo' => $p];
    }
    // le dicen que no sirve (19/12/2026): no es una pregunta ajena a Deltha, asi que nada de Chiquito; se contesta con lo que sabe hacer
    if (preg_match('/\binutil(es)?\b|\bno (pareces|eres|resultas|estas siendo) (muy |nada |demasiado |tan |de mucha )?(util|listo|inteligente|ayuda)\b|\bno (sirves|vales|ayudas|te enteras|aportas)\b|\bno sabes (nada|mucho|ni)\b|\bpoco util\b|\bpara que (sirves|vales|estas)\b'
                 . '|\buseless\b|\bnot (very |really |that )?(useful|helpful|smart)\b|\binutile\b|\bnutzlos\b/u', $n)) return ['accion' => 'ayuda', 'periodo' => $p];
    if (preg_match('/\b(ayuda|help|comandos|que sabes|que puedes|que haces|quien eres|hola|aide|aiuto|hilfe|ajuda|laguntza|yardim|yardım)\b/u', $n)) return ['accion' => 'ayuda', 'periodo' => $p];
    // como funciona Deltha: normas, permisos, aura que hace falta, plazos, topes (14/11/2026). Antes que radar, comunidades, portada…:
    // «¿cuántas comunidades puedo crear?» o «¿cuántos votos hacen falta para portada?» son reglas, no la comunidad mas activa ni la portada.
    // Solo con marcadores claros; «mis envíos», «mi aura» y «cuánta aura tengo» siguen siendo lo de cada uno (mis_envios, mas abajo).
    if ($reglas && !preg_match('/\b(mis|mi|my)\s+(env[ií]os?|aura|comentarios?|noticias?)\b|\bcu[aá]nt[ao] aura (tengo|llevo)\b/u', $n)
        && preg_match('/\b(hace falta|hacen falta|necesari[oa]s?|necesit[oa]|requisitos?|m[ií]nim[oa]s?|se puede|se pueden|puedo|podemos|pueden|permit\w*|permisos?|normas?|reglas?|como funciona|cuanto (dura|duran|tarda|tiempo|cuesta|vale)|plazos?|limites?|topes?|maxim[oa]s?|editar|modificar|corregir|borrar|eliminar|cuesta|archiv\w*|caduca\w*|cuant[ao] aura|se (gana|ganan|pierde|pierden|consigue)|que pasa (si|cuando)|que es (el|la|un|una)|que significa|para que sirve|how (do|does|can|much|many|long)|can i|is it possible|peut-on|puis-je|posso|kann (ich|man)|darf)\b/u', $n))
        return ['accion' => 'reglas', 'periodo' => $p];
    // los ultimos comentarios (06/12/2026): «¿cuáles son los últimos comentarios de hoy?», «¿qué se ha comentado?», «comentarios recientes».
    // «mis comentarios» es lo de cada uno (mis_envios, mas abajo) y «el más comentado» es un ranking (noticia_top): ninguno de los dos entra aqui.
    if (!preg_match('/\b(mis|mi|my|meus?|mes|miei|mie|meine?|nire|benim)\b/u', $n) && !preg_match('/\bmas\s+comentad|\bmost commented\b/u', $n)
        && preg_match('/\b(ultim\w*|recientes?|nuev[oa]s|last|latest|recent|derniers?|recents?|ultimi|letzten?|neueste\w*|azken\w*|darrers?)\b.*\b(comentari\w*|comments?|commentaires?|commenti|kommentare?|iruzkin\w*|yorum\w*)\b'
                    . '|\b(comentari\w*|comments?|commentaires?|commenti|kommentare?|iruzkin\w*|yorum\w*)\b.*\b(ultim\w*|recientes?|nuev[oa]s|de hoy|de ayer|de esta semana|de este mes|today|recent|latest)\b'
                    . '|\bque se (ha |esta |han )?coment(a|ado|ando)\b|\bque (han|ha) comentado\b/u', $n))
        return ['accion' => 'ultimos_comentarios', 'periodo' => $p];
    if (preg_match('/\bradar\b|\b(cola|pendientes?)\b.*\bportada\b/u', $n)) return ['accion' => 'radar', 'periodo' => $p];
    $super = '/\bm[aá]s\s+(leid|visit|clic|lectur|vist|popular|votad|comentad|seguid|activ|movid)|\b(top|mejor|ranking|mas votos|mas lecturas|most|plus|piu|meist|gehien|en cok)\b/u';
    $superIn = '(?:' . substr($super, 1, -2) . ')';   // el mismo patron, agrupado, para meterlo dentro de otra expresion
    // lo mio: mis envios, mi aura, mis comentarios (solo con cuenta; a un anonimo se le dice que entre)
    if (preg_match('/\b(mis|mi|my|meus?|mes|miei|mie|meine?|nire|benim|els meus|os meus)\b.*\b(env[ií]os?|noticias?|aura|comentarios?|posts?|stats|estad[ií]sticas?|n[uú]meros|cuenta|perfil)\b|\bcu[aá]nt[ao]\s+aura\s+(tengo|llevo)\b|\bcomo voy\b/u', $n)) return ['accion' => 'mis_envios', 'periodo' => $p];
    // cuanta gente hay ahora
    if (preg_match('/\bconectad|\bonline\b|\ben l[ií]nea\b|\bcu[aá]nt[oa]s\s+(estamos|somos|hay|sois)\b|\b(usuarios?|gente|personas?)\b.*\b(hay|activ|ahora)\b|\bwho is here\b|\bnor dago\b/u', $n)) return ['accion' => 'conectados', 'periodo' => $p];
    // proximo ciclo (cuando sube la siguiente a candidatas / portada)
    if (preg_match('/\b(ciclo|cycle|zyklus|ziklo|d[oö]ng[uü]|cicle)\b|\bcu[aá]ndo\b.*\b(portada|sube|siguiente|pr[oó]xim)/u', $n)) return ['accion' => 'proximo_ciclo', 'periodo' => $p];
    // comunidades: la mas activa / con mas envios
    if (preg_match('/\bcomunidad(es)?\b|\bcommunit(y|ies)\b|\bcomunitats?\b|\bkomunitate|\btopluluk|\bgemeinschaft|\bcomunit[aà]/u', $n)) return ['accion' => 'comunidad_activa', 'periodo' => $p];
    // quien envia mas / usuario mas activo
    if (preg_match('/\b(qui[eé]n(es)?|who|qui|chi|wer|nork|kim)\b.*\b(env[ií]a|enviado|env[ií]os?|publica|publicado|manda|posted|posts|comenta|comentado)\b|\b(usuari[oa]s?|users?|utilisateurs?|utenti|benutzer|erabiltzaile|kullan[ıi]c[ıi])\b.*' . $superIn . '|' . $superIn . '.*\b(usuari[oa]s?|users?)\b/u', $n)) return ['accion' => 'top_enviador', 'periodo' => $p];
    // que hay en portada (sin «mas votado»: eso es noticia_top)
    if (preg_match('/\bportadas?\b|\bfront ?page\b|\bprima pagina\b|\btitelseite\b|\bazalean?\b|\bman[sş]et\b|\bla une\b/u', $n) && !preg_match($super, $n)) return ['accion' => 'portada', 'periodo' => $p];
    $concurso = preg_match('/\b(concurso|microrrelatos?|relatos?|certamen|contest|concours|concorso|wettbewerb|lehiaketa|yarisma|ganad\w*|vencedor|winner|gagnant|vincitore|gewinner|irabazle|kazanan)\b/u', $n) === 1;   // «ganador» a secas tambien es el concurso
    if ($concurso) {
        if (preg_match('/\b(tema|tem[aá]tica|consigna|asunto|de que va|sobre que|theme|thema|gaia|konu)\b/u', $n)) return ['accion' => 'concurso_tema', 'periodo' => $p];
        return ['accion' => 'concurso_ganador', 'periodo' => $p];   // ganador, quien va primero, el mas votado… y por defecto
    }
    if (preg_match('/\b(tema|consigna)\b.*\bsemana\b|\bsemana\b.*\b(tema|consigna)\b/u', $n)) return ['accion' => 'concurso_tema', 'periodo' => $p];
    // temas (secciones) con mas envios: «¿cuál es la temática del día?», «¿de qué se habla hoy?», «¿qué temas se mueven?» (10/11/2026)
    if (preg_match('/\btem[aá]tic\w*|\btemas\b|\btema (del d[ií]a|del momento|m[aá]s (candente|caliente|hablado|comentado|repetido))\b|\bcandente\b|\bde qu[eé] se (est[aá] )?(habla|hablando|va)\b|\bqu[eé] se (est[aá] )?(habla|hablando|mueve|cuece)\b|\bhot topic\b|\btopics?\b|\bthemes?\b|\bthemen\b|\bargomenti\b|\bgaiak?\b|\bkonular\b|\bsujets\b/u', $n))
        return ['accion' => 'temas', 'periodo' => sigfrid_periodo_explicito($n) ?? 'hoy'];   // sin periodo dicho, el de hoy: «de qué se habla» es de hoy
    if (preg_match('/\b(noticias?|env[ií]os?|enlaces?|articulos?|historias?|hilos?|posts?)\b/u', $n) && preg_match($super, $n)) return ['accion' => 'noticia_top', 'periodo' => $p];
    if (preg_match('/\b(medios?|periodicos?|diarios?|fuentes?|substacks?|newsletters?|cabeceras?|canal(es)?|webs?)\b/u', $n) && preg_match($super, $n)) return ['accion' => 'medio_leido', 'periodo' => $p];
    if (preg_match($super, $n)) return ['accion' => 'noticia_top', 'periodo' => $p];   // «lo mas leido» a secas: las noticias
    return null;
}

/** ¿Es una duda de la cuenta? Devuelve la accion (una de SIGFRID_CUENTA) o null. $n: el texto ya normalizado (sin acentos ni signos; la ñ
 *  se queda). El orden importa: «no me llega el correo» antes que «cambiar el correo». Reglas estrechas a proposito: «¿puedo borrar un
 *  comentario de otro usuario?» o «¿puedo cambiar el nombre de una comunidad?» son dudas de funcionamiento, no de la cuenta. */
function sigfrid_cuenta_intencion(string $n): ?string {
    $mail  = '(?:e ?-?mail|correo|mail|e-?posta|adresse)';
    $clave = '(?:contraseña|contrasena|clave|password|contrasenya|contrasinal|mot de passe|passwort|kennwort|pasahitza|sifre|şifre|senha)';
    $camb  = '(?:cambi\w*|modific\w*|actualiz\w*|corre[gj]\w*|canvi\w*|chang\w*|updat\w*|andern|aldatu|degistir\w*)';
    $cta   = '(?<!en )(?<!doy )(?<!das )(?<!dar )(?<!date )(?:cuenta|account|compte|konto|conta|kontua|hesab\w*)';   // «tener en cuenta», «darse cuenta» no son la cuenta
    // el correo de activación o de confirmación no llega; activar la cuenta
    if (preg_match("/\\bno (me |nos |le )?(llega\\w*|llego|ha llegado|han llegado|recibo|he recibido|recibi|aparece)\\b.*\\b($mail|enlace|link|activacion|confirmacion|registro|verificacion)\\b"
                 . "|\\b($mail|enlace|link)\\b.*\\bno (me |nos |le )?(llega\\w*|llego|ha llegado|han llegado|aparece)\\b|\\bsin (recibir|llegar)\\b.*\\b$mail\\b"
                 . "|\\b(activ\\w+|reenvi\\w+|verific\\w+|confirm\\w+)\\b.*\\b($cta|registro|alta)\\b|\\b($cta|registro)\\b.*\\b(sin activar|no (se |esta |me )?activ\\w+)\\b"
                 . "|\\b(did ?n.?t|not|never|haven.?t) (get|receive|received|got)\\b.*\\b(e ?-?mail|link)\\b|\\bactivation (e ?-?mail|link)\\b/u", $n)) return 'cuenta_activacion';
    // darse de baja, borrar la cuenta
    if (preg_match("/\\b(borr\\w*|elimin\\w*|cerrar|cierro|cancel\\w*|suprim\\w*|delet\\w*|remov\\w*|clos\\w*|losch\\w*|esborr\\w*|apag\\w*|ezabatu)\\b.*\\b$cta\\b"
                 . "|\\b(darme|darse|me doy|doy|dado) de baja\\b|\\bbaja (de|en) (la cuenta|deltha)\\b/u", $n)) return 'cuenta_baja';
    // cambiar la contraseña, o haberla olvidado
    if (preg_match("/\\b($camb|olvid\\w*|recuper\\w*|restablec\\w*|perdi\\w*|reset\\w*|forg[eo]t\\w*|lost|oubli\\w*|vergess\\w*|dimentic\\w*|esquec\\w*|ahaztu|unuttu\\w*|nuev[ao])\\b.*\\b$clave\\b"
                 . "|\\b$clave\\b.*\\b($camb|olvid\\w*|recuper\\w*|restablec\\w*|perdi\\w*|nuev[ao]|no (me )?(funciona|vale|sirve|acuerdo|deja))\\b/u", $n)) return 'cuenta_clave';
    // cambiar el correo de la cuenta
    if (preg_match("/\\b$camb\\b.*\\b$mail\\b|\\b$mail\\b.*\\b($camb|equivocad\\w*|mal escrit\\w*)\\b|\\b(otr[oa]|nuev[ao]) (direccion de )?$mail\\b|\\b(new|another|different) e ?-?mail\\b/u", $n)) return 'cuenta_correo';
    // cambiar el nombre de usuario
    if (preg_match("/\\b$camb\\b.*\\b(nick|nombre de usuario|mi nombre|mi usuario|username|user name|my name|nom d.utilisateur|benutzername|nome utente|erabiltzaile izena)\\b"
                 . "|\\b(nick|nombre de usuario|username)\\b.*\\b$camb\\b/u", $n)) return 'cuenta_nick';
    // el idioma de la interfaz (21/12/2026): «¿cómo cambio el idioma?», «me aparece todo en inglés y lo quiero en español». En el Chat (#762)
    // acabó en una de Chiquito. Hace falta que se hable de cambiarlo o de que la interfaz (todo, los menús, la web) sale en un idioma:
    // «¿hay fuentes en inglés?» o «¿en qué idiomas está Deltha?» no entran.
    $idi  = '(?:idiomas?|lenguas?|lenguajes?|languages?|langues?|sprachen?|lingua|lingue|hizkuntza\w*|dili?|llengua|llengues)';
    $leng = '(?:ingles|english|castellano|español|espanol|spanish|catalan|catala|euskera|euskara|vasco|gallego|galego|frances|francais|french|aleman|deutsch|german|italiano|italian|portugues|portuguese|turco|turkce|turkish)';
    $pon  = "(?:$camb|pon\\w*|pongo|elegir|elijo|eli[gj]\\w*|selecc\\w*|configur\\w*|ajust\\w*|quit\\w*|volver|vuelv\\w*|set|switch\\w*|choose|select|pick)";
    if (preg_match("/\\b$pon\\b.*\\b$idi\\b|\\b$idi\\b.*\\b$pon\\b"
                 . "|\\b(todo|interfaz|interface|menus?|botones|la web|la pagina|el sitio|deltha|everything|the site)\\b.{0,40}\\ben $leng\\b"
                 . "|\\b(me|se|lo|la) (sale|salen|aparece\\w*|apatece\\w*|muestra\\w*|ve|veo|pone|ha puesto|quiero|gustaria)\\b.{0,25}\\ben $leng\\b"
                 . "|\\b(in|to|into) $leng\\b.*\\b(interface|menus?|site|everything)\\b/u", $n)) return 'cuenta_idioma';
    return null;
}

/** ¿Es un aviso de fallo de la interfaz, o una duda sobre girar la pantalla? (27/12/2026, pedido por Ángel: en el Chat, #770-#775, a «los
 *  botones de imagen y enviar quedan tapados por el menú herramientas» contestó «eso no lo sé mirar», después que mirase si tenía el aura
 *  mínima para adjuntar imágenes —una causa inventada: el botón lo veía— y a «¿se puede cambiar de orientación la pantalla?», una de
 *  Chiquito). Devuelve 'interfaz_fallo', 'interfaz_giro' o null. $n: el texto ya normalizado. Estrecho a propósito: hace falta una pieza de
 *  la interfaz (botón, menú, barra…) y que se diga que algo la tapa o que no se llega a pulsar. «No veo el botón de editar» no entra: eso
 *  suele ser un permiso o un plazo, y es una duda de funcionamiento; «¿en qué menú están los envíos ocultos?», tampoco. */
function sigfrid_interfaz_intencion(string $n): ?string {
    $pieza = '\b(boton\w*|menus?|cuadro|caja|formulario|barra|muelle|iconos?|pestañas?|teclado|buttons?|toolbar|bar|boutons?|schaltflache\w*|pulsant\w*|botoes|botao|botons?)\b';
    $tapa  = '\b(queda\w*|esta|estan|sale|salen|aparece\w*|se ven?)\b(?: \w+){0,3} (tapad\w*|cortad\w*|solapad\w*|montad\w*|descuadrad\w*|(ocult[oa]s?|escondid\w*) (por|bajo|debajo|detras|tras)|debajo|detras|encima)\b'   // «ocultos» a secas no: los envíos ocultos son una función
           . '|\b(tapa|tapan|cubren?|pisan?)\b|\bvisibiliz\w*'
           . '|\bno (puedo|consigo|me deja|hay forma de|hay manera de) (pulsar|pinchar|tocar|clicar|darle|dar a|llegar a)\b'
           . '|\b(hidden|covered|overlap\w*|cut off|behind|underneath|can ?not (tap|click|press|reach)|cant (tap|click|press|reach))\b';
    if (preg_match("/$pieza/u", $n) && preg_match("/$tapa/u", $n)) return 'interfaz_fallo';
    if ((preg_match('/\b(orientacion|orientation|girar?|giro|rotar|rotacion|rotate|rotation|voltear)\b/u', $n) && preg_match('/\b(pantalla|movil|telefono|tablet\w*|dispositivo|screen|phone|display|ecran|bildschirm|schermo|pantaila|ekran)\b/u', $n))
        || preg_match('/\b(pantalla|vista|modo|screen|mode)\b.{0,20}\b(horizontal|vertical|apaisad\w*|landscape|portrait)\b/u', $n)) return 'interfaz_giro';
    return null;
}

/** El dominio del que se habla en la frase ya normalizada: el de un correo entero («pepe@x.org») o uno suelto («x.org»); null si no hay.
 *  El de Deltha no cuenta («¿cómo me registro en deltha.eu?»). */
function sigfrid_dominio_en(string $n): ?string {
    if (!preg_match('/(?<![\w.@-])(?:[\w.+-]+@)?((?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,})(?![\w-])/u', $n, $m)) return null;
    $d = $m[1];
    $propio = preg_replace('/^www\./', '', mb_strtolower((string)parse_url((string)cfg('site_url', 'https://deltha.eu'), PHP_URL_HOST)));
    return ($d === $propio || $d === 'deltha.eu' || strlen($d) > 120) ? null : $d;
}

/** Dominios de las dos listas que se llaman como alguna palabra de la frase («netscape» → netscape.net, netscape.com), hasta tres.
 *  Solo nombres: la primera etiqueta del dominio o de uno de sus subdominios. */
function sigfrid_dominios_por_nombre(string $n): array {
    global $pdo;
    $no = ['esta', 'estan', 'estais', 'lista', 'listas', 'blanca', 'negra', 'correo', 'correos', 'email', 'emails', 'mail', 'mails', 'dominio', 'dominios', 'del', 'los', 'las', 'que', 'hay', 'the', 'and', 'are',
           'whitelist', 'blacklist', 'allowlist', 'blocklist', 'white', 'black', 'list', 'domain', 'domains', 'figura', 'aparece', 'sale', 'salen', 'tienes', 'teneis', 'para', 'por', 'con', 'una', 'uno', 'registro', 'registrarse'];
    $out = [];
    foreach (array_unique(preg_split('/[^a-z0-9-]+/', $n, -1, PREG_SPLIT_NO_EMPTY)) as $w) {
        if (strlen($w) < 3 || strlen($w) > 60 || in_array($w, $no, true)) continue;
        foreach (['allowed_domains', 'banned_domains'] as $tabla) {
            try {
                $q = $pdo->prepare("SELECT domain FROM $tabla WHERE domain LIKE ? OR domain LIKE ? ORDER BY LENGTH(domain), domain LIMIT 3");
                $q->execute([addcslashes($w, '%_\\') . '.%', '%.' . addcslashes($w, '%_\\') . '.%']);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $dm) $out[(string)$dm] = true;
            } catch (Throwable $e) { /* sin las tablas (migra-058) */ }
        }
    }
    return array_slice(array_keys($out), 0, 3);
}

/** ¿Se admite ese dominio de correo al registrarse? (19/12/2026, pedido por Ángel: a «¿está netscape.net en la lista blanca?» contestaba
 *  «eso no lo sé mirar»). Mira las dos listas de Moderación → Dominios (con sus subdominios, como el registro) y dice en cuál está, o que
 *  en ninguna y qué se comprueba entonces. Solo de un dominio cada vez y solo sí o no: ni la lista entera ni el motivo del veto, que es
 *  cosa de moderación. Es lo mismo que cualquiera averigua intentando registrarse. */
function sigfrid_dominio_correo(PDO $pdo, string $d): string {
    require_once __DIR__ . '/mail.php';
    if (str_contains($d, ',')) return implode(' ', array_map(fn($x) => sigfrid_dominio_correo($pdo, $x), explode(',', $d)));   // varios con el mismo nombre: uno detrás de otro
    $sin = $d === '?';
    $d = (string)(email_domain_normalize($d) ?? '');
    if ($d === '') return ($sin ? t('No veo ningún dominio con ese nombre en la lista blanca ni en la negra.') . ' ' : '') . t('Dime el dominio y te lo miro: por ejemplo, «¿está ejemplo.org en la lista blanca?».');
    if (email_domain_listed($pdo, 'banned_domains', $d)) return t('%s está en la lista negra: no se admiten registros con correos de ese dominio. Si crees que es un error, escribe a %s.', $d, SIGFRID_CONTACTO);
    if (email_domain_listed($pdo, 'allowed_domains', $d)) return t('%s está en la lista blanca: los correos de ese dominio se admiten al registrarse.', $d);
    return t('%s no está en la lista blanca ni en la negra. Con un correo de ese dominio, al registrarse se comprueba que el dominio existe y que su web responde; si no, la cuenta no se crea.', $d);
}

/** Respuesta fija a una duda de la cuenta: dónde se hace y, si solo se arregla a mano, a quién escribir. */
function sigfrid_cuenta(string $accion): string {
    switch ($accion) {
        case 'cuenta_activacion':
            return t('Si no te llega el correo de activación, mira primero en la carpeta de spam y, si no está, pide otro enlace en %s. Si sigue sin llegar, escribe a %s desde ese correo y activamos la cuenta a mano.', sigfrid_enlace(t('Reenviar el enlace'), '/reenviar'), SIGFRID_CONTACTO);
        case 'cuenta_correo':
            return t('El correo se cambia en tu perfil, en el apartado «Correo»: escribes la dirección nueva y tu contraseña, y te enviamos un enlace para confirmarla. Hasta que lo abras sigue valiendo la de antes. %s', sigfrid_enlace(t('Abrir mi perfil'), '/perfil#correo'));
        case 'cuenta_clave':
            return t('La contraseña se cambia en tu perfil, en el apartado «Contraseña»: %s. Si la has olvidado, sal de tu cuenta y pide un enlace en %s; vale %d horas.', sigfrid_enlace(t('Abrir mi perfil'), '/perfil#clave'), sigfrid_enlace(t('Recuperar contraseña'), '/recuperar'), (int)cfg('reset_hours', 2));
        case 'cuenta_baja':
            return t('La cuenta se borra desde tu perfil, en «Cuenta y baja» → «Borrar mi cuenta». Te pide la contraseña y no se puede deshacer. %s', sigfrid_enlace(t('Abrir mi perfil'), '/perfil#baja'));
        case 'cuenta_idioma':
            return t('El idioma de la interfaz se cambia en tu perfil, en la pestaña «Lectura» → «Idioma»: eliges uno y pulsas «Guardar». %s También vale, con cuenta o sin ella, la lista de idiomas de %s.', sigfrid_enlace(t('Abrir mi perfil'), '/perfil?tab=lectura'), sigfrid_enlace(t('Skin'), '/plantilla'));
        case 'interfaz_fallo':   // sin aventurar causas (aura, permisos): quien avisa ve el botón, lo que no puede es pulsarlo
            return t('Eso suena a un fallo de la interfaz, no a nada de tu cuenta, y yo no veo tu pantalla. Cuéntalo aquí en el Chat diciendo qué dispositivo, navegador y skin usas, o escribe a %s con una captura, y el equipo lo mira. Mientras tanto, prueba a recargar la página o a girar el dispositivo.', SIGFRID_CONTACTO);
        case 'interfaz_giro':
            return t('Deltha no tiene un ajuste de orientación: sigue la del dispositivo. Si la pantalla no gira, mira el bloqueo de rotación en los ajustes de tu móvil o tableta.');
        default:   // cuenta_nick
            return t('El nombre de usuario se cambia en tu perfil, en el primer campo. %s', sigfrid_enlace(t('Abrir mi perfil'), '/perfil'));
    }
}

/** ¿Este mensaje responde a uno de Sigfrid? (19/12/2026): quien pulsa «responder» en un mensaje suyo le habla a él aunque no ponga @Sigfrid. */
function sigfrid_le_responden(PDO $pdo, int $mid, int $sigId): bool {
    try {
        $q = $pdo->prepare("SELECT p.user_id FROM chat c JOIN chat p ON p.msg_id = c.reply_to WHERE c.msg_id = ?"); $q->execute([$mid]);
        $r = $q->fetchColumn();
        return $r !== false && $r !== null && (int)$r === $sigId;
    } catch (Throwable $e) { return false; }
}

/* ---- memoria del hilo (09/11/2026, tarde): «¿y este mes?», «¿y hoy?», «otra vez» heredan la accion de la pregunta anterior ------
 * Sigfrid contesta citando (#N) la pregunta, y el Chat guarda reply_to. Asi que la pregunta anterior de esta persona se encuentra
 * sin guardar nada: o bien cita (#N) una respuesta de Sigfrid, o bien se toma la ultima respuesta de Sigfrid a esta misma persona
 * (user_id o huella anonima) de los ultimos sigfrid_contexto_min minutos (30). De ahi se vuelve a la pregunta y se re-evalua su
 * intencion; si tambien era una continuacion, se sigue hacia atras (tope 3 saltos). */

/** ¿La frase es una continuacion de lo anterior y no una pregunta completa? Corta y con un periodo, o «y …», o «otra vez». */
/** ¿Es una pregunta abierta, de las que no se contestan con un listado? (22/11/2026). Las reglas de sigfrid_intencion() saltan con una palabra
 *  suelta: «¿qué diferencia hay entre el radar y la portada?» devolvia el radar, «¿por qué mi envío no ha llegado a portada?» los envios de la
 *  semana y «eres un pirata… ¿la mejor receta de paella?» la noticia mas votada. Tenia sentido cuando el modelo del PC tardaba 5 s; ahora
 *  contesta en 1 s con todas las acciones a la vista, asi que lo que pide explicar, comparar, opinar o recomendar, o es largo, va a el.
 *  $n: el texto ya normalizado (minusculas, sin acentos ni signos). */
function sigfrid_abierta(string $n): bool {
    if (count(preg_split('/\s+/u', $n, -1, PREG_SPLIT_NO_EMPTY)) > 14) return true;
    return preg_match('/\b(por ?que|porque|per ?que|perche|pourquoi|why|warum|zergatik|neden)\b|diferenc|differen|unterschied|recom[ie]+nd|recommand|empf[ie]+hl|consigli|aconsej'
                    . '|compar|vergleich|\bopin|que te parece|what do you think|penses|\bexpli[cq]|\bexplain|\berklar|\bresum|\bsummar|\bque (es|son)\b|\bwhat (is|are)\b|qu.est-ce'
                    . '|\bwas ist\b|\bcos.e\b|\bdeberia|\bshould\b|\bmerece|mas cerca|a partir de ahora|\bignora|\beres un|\bimagina/u', $n) === 1;
}

function sigfrid_es_continuacion(string $n): bool {
    if ($n === '') return false;
    $palabras = count(preg_split('/\s+/u', $n));
    if (preg_match('/^(y|and|et|e|eta|ve|und|i)\b/u', $n) && $palabras <= 8) return true;
    if (preg_match('/\b(otra vez|de nuevo|again|repite|repetir|actualiza|encore|ancora|nochmal|berriro|tekrar|outra vez|un altre cop)\b/u', $n)) return true;
    return sigfrid_periodo_explicito($n) !== null && $palabras <= 6;
}

/** La pregunta a la que Sigfrid respondio por ultima vez a esta persona (o la que cita el mensaje $mid), con su intencion. */
function sigfrid_contexto(PDO $pdo, int $mid, string $login, int $salto = 0): ?array {
    if ($salto > 3) return null;
    $sig = sigfrid_user($pdo);
    if (!$sig) return null;
    $q = $pdo->prepare("SELECT user_id, anon_key, reply_to FROM chat WHERE msg_id = ?"); $q->execute([$mid]);
    if (!($m = $q->fetch())) return null;
    $resp = null;
    if ($m['reply_to']) {   // cita (#N) una respuesta de Sigfrid
        $r = $pdo->prepare("SELECT msg_id, reply_to FROM chat WHERE msg_id = ? AND user_id = ? AND reply_to IS NOT NULL"); $r->execute([(int)$m['reply_to'], (int)$sig['user_id']]);
        $resp = $r->fetch() ?: null;
    }
    if (!$resp) {   // la ultima respuesta de Sigfrid a esta misma persona, reciente
        $min = max(1, (int)cfg('sigfrid_contexto_min', 30));
        $r = $pdo->prepare("SELECT s.msg_id, s.reply_to FROM chat s JOIN chat p ON p.msg_id = s.reply_to
                             WHERE s.user_id = ? AND s.msg_id < ? AND s.created >= NOW() - INTERVAL $min MINUTE AND " . ($m['user_id'] ? "p.user_id = ?" : "p.user_id IS NULL AND p.anon_key = ?") . "
                             ORDER BY s.msg_id DESC LIMIT 1");
        $r->execute([(int)$sig['user_id'], $mid, $m['user_id'] ? (int)$m['user_id'] : (string)$m['anon_key']]);
        $resp = $r->fetch() ?: null;
    }
    if (!$resp || !$resp['reply_to']) return null;
    $q = $pdo->prepare("SELECT msg_id, content FROM chat WHERE msg_id = ?"); $q->execute([(int)$resp['reply_to']]);
    if (!($preg = $q->fetch())) return null;
    $in = sigfrid_intencion((string)$preg['content'], $login);
    $cont = sigfrid_es_continuacion(sigfrid_normaliza((string)$preg['content'], $login));
    if ($cont && ($mas = sigfrid_contexto($pdo, (int)$preg['msg_id'], $login, $salto + 1)) && $mas['accion'] === 'reglas')   // «¿y para crear una comunidad?» tras una duda de
        return $mas + ['previa' => trim(($mas['previa'] ?? '') . ' ' . $preg['content'])];                                  // funcionamiento sigue siendo de reglas, diga lo que diga sola
    if ($in !== null && $in['accion'] !== 'ayuda') return $in + ['previa' => (string)$preg['content']];   // 'previa': la pregunta anterior, por si la continuacion es de reglas
    if ($cont) return $mas ?? null;   // tambien era «¿y hoy?»: lo de mas atras
    return null;
}

/** Capa 2: el modelo pequeño (si hay sigfrid_ia_url). Solo clasifica: devuelve ['accion', 'periodo'] o null si no hay, falla o tarda. */
function sigfrid_ia(string $content, string $login = ''): ?array {
    $url = trim((string)cfg('sigfrid_ia_url', ''));
    if ($url === '' || !function_exists('curl_init')) return null;
    $texto = sigfrid_normaliza($content, $login);
    if ($texto === '') return null;
    $acciones = implode(' | ', SIGFRID_ACCIONES);
    // Corto a proposito (09/11/2026): el droplet lee el prompt a ~90 tokens/s y el mensaje largo (330 tokens) se pasaba del tope.
    // El esquema JSON cerrado ya limita las acciones; aqui solo la pista de cada una. ~120 tokens.
    // Primero decide si la frase va de este sitio (deltha), luego la accion. Con ejemplos: un modelo de 1,7B sin ellos encajaba «¿cómo quedó el
    // Depor?» en radar o conectados (09/11/2026). ~230 tokens; el prompt se cachea entre peticiones.
    $system = "Clasificas frases que la gente escribe a Sigfrid, el ayudante de Deltha, un agregador de noticias. Devuelve JSON. "
            . "1) deltha: true solo si la frase pregunta por Deltha mismo (sus noticias, portada, radar, comunidades, foros, concurso de relatos, medios, usuarios, aura, conectados, ciclo, y tambien sus normas y funcionamiento: que hace falta para hacer algo, cuanta aura, cuanto tiempo, si se puede editar o borrar). "
            . "false si pregunta por el mundo exterior: resultados deportivos, equipos, el tiempo, cultura general, chistes, programacion, otras webs, aunque sea una noticia. "
            . "2) accion: radar=cola de lo que espera para portada; portada=lo que hay en portada; concurso_ganador=quien gana el concurso de relatos; concurso_tema=tema del concurso; "
            . "medio_leido=medio mas leido; noticia_top=noticia mas votada o leida; comunidad_activa=comunidad con mas movimiento; temas=el asunto o noticia del que mas se habla (tematica del dia, tema candente, de que se habla); top_enviador=usuario que mas envia; "
            . "conectados=cuanta gente hay conectada; proximo_ciclo=cuando sube la siguiente; mis_envios=los envios o aura de quien pregunta; ultimos_comentarios=los comentarios mas recientes; origen=por que se llama Sigfrid, su nombre o su historia; reglas=como funciona Deltha (normas, permisos, cuanta aura hace falta para algo, plazos para editar o votar, topes de envio, que es el aura o el ciclo); "
            . "conversar=va de Deltha pero no pide exactamente ninguna de las anteriores (vaga, de ambiente, compara o mezcla); ayuda=saludo o pide ayuda. "
            . "Elige una accion concreta solo si la frase la pide claramente; en la duda, conversar. Si deltha es false, accion=ayuda. 3) periodo: hoy, semana (defecto) o mes. "
            . "Ejemplos: «¿cómo quedó el Depor?» → {\"deltha\":false,\"accion\":\"ayuda\",\"periodo\":\"semana\"}; «¿qué tiempo hace?» → deltha false; "
            . "«muéstrame el radar» → {\"deltha\":true,\"accion\":\"radar\",\"periodo\":\"semana\"}; «¿cuántos estamos conectados?» → conectados; "
            . "«¿hay ambiente por aquí?» → {\"deltha\":true,\"accion\":\"conversar\",\"periodo\":\"semana\"}; «¿hace falta aura para editar un comentario?» → reglas; «¿cuál fue el medio más leído este mes?» → medio_leido, mes.";
    $schema = ['type' => 'object', 'properties' => ['deltha' => ['type' => 'boolean'], 'accion' => ['type' => 'string', 'enum' => array_merge(SIGFRID_ACCIONES, ['conversar'])], 'periodo' => ['type' => 'string', 'enum' => ['hoy', 'semana', 'mes']]], 'required' => ['deltha', 'accion', 'periodo'], 'additionalProperties' => false];
    $body = ['model' => (string)cfg('sigfrid_ia_model', 'sigfrid'), 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $texto]],
             'temperature' => 0, 'max_tokens' => 60, 'stream' => false,
             'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'sigfrid', 'strict' => true, 'schema' => $schema]],
             'chat_template_kwargs' => ['enable_thinking' => false], 'reasoning_effort' => 'none'];
    $ms = max(500, (int)cfg('sigfrid_ia_timeout_ms', 8000));
    $hdr = ['Content-Type: application/json'];
    if (($k = trim((string)cfg('sigfrid_ia_key', ''))) !== '') $hdr[] = "Authorization: Bearer $k";
    $ch = curl_init(rtrim($url, '/') . (str_contains($url, '/chat/completions') ? '' : '/v1/chat/completions'));
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => $hdr,
                            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => min(500, $ms), CURLOPT_TIMEOUT_MS => $ms, CURLOPT_NOSIGNAL => true]);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($out === false || $code !== 200) return null;
    $j = json_decode((string)$out, true);
    $txt = (string)($j['choices'][0]['message']['content'] ?? '');
    if ($txt === '' || !preg_match('/\{.*\}/su', $txt, $m)) return null;   // por si el modelo envuelve el JSON en texto
    $r = json_decode($m[0], true);
    if (!is_array($r) || !in_array($r['accion'] ?? '', array_merge(SIGFRID_ACCIONES, ['conversar']), true)) return null;
    if (array_key_exists('deltha', $r) && $r['deltha'] === false) return ['accion' => 'fuera', 'periodo' => 'semana'];   // no va de Deltha
    if ($r['accion'] === 'conversar') return ['accion' => 'ayuda', 'periodo' => 'semana', 'conversar' => true];   // va de Deltha pero no es ninguna accion concreta → capa 3 (o ayuda si no se puede)
    return ['accion' => (string)$r['accion'], 'periodo' => in_array($r['periodo'] ?? '', ['hoy', 'semana', 'mes'], true) ? (string)$r['periodo'] : 'semana'];
}

/* ---- las acciones: consultas fijas sobre lo que cualquiera ve en la web ---------------------------------------------------- */

/** Lo que Sigfrid sabe hacer, para la respuesta de ayuda y para el perfil. */
function sigfrid_ayuda(): string {
    return t('Soy Sigfrid, el ayudante del Chat. Pregúntame con @%s delante:', (string)cfg('sigfrid_login', 'Sigfrid')) . ' '
         . t('«muéstrame el radar» · «¿quién va ganando el concurso de relatos?» · «¿cuál es el tema de la semana?» · «¿cuál es el medio más leído?» · «¿cuál es la noticia más votada hoy?»')
         . ' · ' . t('«¿qué hay en portada?» · «¿cuál es la comunidad más activa?» · «¿cuál es la temática del día?» · «¿quién ha enviado más?» · «¿cuántos estamos conectados?» · «¿cuándo es el próximo ciclo?» · «¿cómo van mis envíos?»')
         . ' · ' . t('«¿cuáles son los últimos comentarios?»') . ' · ' . t('«¿por qué te llamas Sigfrid?»')
         . ' · ' . t('«¿cuánta aura hace falta para editar un comentario?» (y cualquier otra duda sobre cómo funciona Deltha)')
         . ' ' . t('Entiendo «hoy», «esta semana» (por defecto) y «este mes».') . ' ' . t('Y si después me preguntas «¿y este mes?», sé de qué hablabas.');
}

/** Por que se llama Sigfrid y de donde sale (06/12/2026, pedido por Ángel): Sigfrid von Shrink, el psicoanalista artificial de «Pórtico»
 *  (Gateway, Frederik Pohl, 1977). Texto fijo; en los demas idiomas la novela va con su titulo original. */
function sigfrid_origen(): string {
    return t('Me llamo Sigfrid por Sigfrid von Shrink, el psicoanalista artificial de *Pórtico* (1977), la novela de Frederik Pohl. Allí, Robinette Broadhead, un prospector que se hizo rico viajando a ciegas en las naves que dejaron los Heechee, le va contando a una máquina paciente lo que no se atreve a contarse a sí mismo; la máquina escucha, pregunta y no se deja engañar.')
         . ' ' . t('Lo mío es más modesto: no psicoanalizo a nadie, atiendo el Chat de Deltha y contesto lo que sé mirar. Me pusieron el nombre en su honor.');
}

/** El radar: cuantos esperan por portada y los tres con mas δ. */
function sigfrid_radar(PDO $pdo): string {
    $tot = 0; $por = [];
    foreach ($pdo->query("SELECT portada, COUNT(*) n FROM stories WHERE status = 'nuevas' AND content_type = 'link' GROUP BY portada") as $r) { $por[(string)$r['portada']] = (int)$r['n']; $tot += (int)$r['n']; }
    if ($tot === 0) return t('El radar está vacío: no hay nada esperando para llegar a portada.') . ' ' . sigfrid_enlace(t('Radar'), '/radar');
    $partes = [];
    foreach (portadas() as $k => $lbl) if (!empty($por[$k])) $partes[] = $por[$k] . ' ' . t('hacia %s', t($lbl));
    $top = $pdo->query("SELECT s.story_id, s.title, " . delta_sql() . " AS d FROM stories s JOIN topics t ON t.topic_id = s.topic_id WHERE s.status = 'nuevas' AND s.content_type = 'link' ORDER BY d DESC, s.sent_date ASC LIMIT 3")->fetchAll();
    $lista = array_map(fn($s) => sigfrid_enlace((string)$s['title'], "/hilo/{$s['story_id']}") . ' (δ ' . num_es(round((float)$s['d'], 2)) . ')', $top);
    return t('En el radar hay %d envíos', $tot) . ($partes ? ' (' . implode(', ', $partes) . ')' : '') . '. ' . t('Los más cerca de portada:') . ' ' . implode(' · ', $lista) . '. ' . sigfrid_enlace(t('Ver el radar'), '/radar');
}

/** El hilo de concurso mas reciente del foro Originales (titulo que casa con sigfrid_concurso_regex), o null. */
function sigfrid_concurso(PDO $pdo): ?array {
    $f = foro('originales');
    $re = trim((string)cfg('sigfrid_concurso_regex', 'concurso|microrrelato|relato')) ?: 'concurso';
    $w = "s.content_type = 'article' AND s.status IN ('nuevas','destacadas','archived') AND s.title REGEXP ?" . ($f ? " AND s.forum_id = " . (int)$f['forum_id'] : '');
    $q = $pdo->prepare("SELECT s.story_id, s.title, s.content, s.status, s.sent_date, u.login FROM stories s LEFT JOIN users u ON u.user_id = s.user_id WHERE $w ORDER BY s.sent_date DESC LIMIT 1");
    $q->execute([$re]);
    return $q->fetch() ?: null;
}

/** Quien gana (o va ganando) el concurso: el comentario del hilo con mas soles menos lagrimas; empate, el mas antiguo. */
function sigfrid_concurso_ganador(PDO $pdo): string {
    $c = sigfrid_concurso($pdo);
    if (!$c) return t('No encuentro ningún hilo de concurso en el foro Originales.') . ' ' . sigfrid_enlace(t('Foros'), '/foros?f=originales');
    $hilo = sigfrid_enlace((string)$c['title'], "/hilo/{$c['story_id']}");
    $q = $pdo->prepare("SELECT c.comment_id, c.likes, c.dislikes, u.login FROM comments c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.story_id = ? AND c.status = 'ok' ORDER BY (c.likes - c.dislikes) DESC, c.created ASC LIMIT 3");
    $q->execute([(int)$c['story_id']]);
    $rows = $q->fetchAll();
    if (!$rows) return t('En %s todavía no hay ningún relato.', $hilo);
    $cerrado = $c['status'] === 'archived';
    $fmt = fn($r) => '**' . ($r['login'] !== null ? $r['login'] : t('anónimo')) . '** (' . t('%d soles, %d lágrimas', (int)$r['likes'], (int)$r['dislikes']) . ', ' . sigfrid_enlace(t('leer'), "/hilo/{$c['story_id']}#c{$r['comment_id']}") . ')';
    $primero = array_shift($rows);
    $txt = ($cerrado ? t('En %s ganó %s', $hilo, $fmt($primero)) : t('En %s va ganando %s', $hilo, $fmt($primero)));
    if ($rows) $txt .= '; ' . t('le siguen %s', implode(' ' . t('y') . ' ', array_map($fmt, $rows)));
    return $txt . '.';
}

/** El tema de la semana: titulo y arranque del hilo de concurso. */
function sigfrid_concurso_tema(PDO $pdo): string {
    $c = sigfrid_concurso($pdo);
    if (!$c) return t('No encuentro ningún hilo de concurso en el foro Originales.') . ' ' . sigfrid_enlace(t('Foros'), '/foros?f=originales');
    $cuerpo = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$c['content'])));
    $cuerpo = mb_strimwidth($cuerpo, 0, 280, '…');
    return t('El concurso de esta semana es %s', sigfrid_enlace((string)$c['title'], "/hilo/{$c['story_id']}")) . ($c['login'] ? ' (' . t('lo abrió %s', '**' . $c['login'] . '**') . ')' : '') . ($cuerpo !== '' ? ': ' . $cuerpo : '.');
}

/** Medios con mas lecturas (entradas al hilo) en el periodo, con sus clics. stories.source es el dominio; el nombre sale del catalogo. */
function sigfrid_medio_leido(PDO $pdo, string $periodo): string {
    $rows = $pdo->query("SELECT source, SUM(views) v, SUM(clicks) c, COUNT(*) n FROM stories WHERE content_type = 'link' AND status IN ('nuevas','destacadas','archived') AND source IS NOT NULL AND source <> '' AND "
                       . sigfrid_desde($periodo, 'sent_date') . " GROUP BY source HAVING v > 0 ORDER BY v DESC, c DESC LIMIT 3")->fetchAll();
    if (!$rows) return t('No hay lecturas registradas %s.', sigfrid_periodo_txt($periodo));
    $fmt = function ($r) use ($pdo) {
        $src = function_exists('fuente_por_dominio') ? fuente_por_dominio($pdo, (string)$r['source']) : null;
        $nombre = $src ? sigfrid_enlace((string)$src['name'], fuente_url($src)) : '**' . $r['source'] . '**';
        return $nombre . ' (' . t('%d lecturas, %d clics, %d noticias', (int)$r['v'], (int)$r['c'], (int)$r['n']) . ')';
    };
    $primero = array_shift($rows);
    return t('El medio más leído %s es %s', sigfrid_periodo_txt($periodo), $fmt($primero)) . ($rows ? '; ' . t('le siguen %s', implode(' ' . t('y') . ' ', array_map($fmt, $rows))) : '') . '.';
}

/** La noticia mas votada y la mas leida del periodo (publicadas en portada o aun en el radar). */
function sigfrid_noticia_top(PDO $pdo, string $periodo): string {
    $w = "content_type = 'link' AND status IN ('nuevas','destacadas','archived') AND " . sigfrid_desde($periodo, 'sent_date');
    $v = $pdo->query("SELECT story_id, title, votes_pos, votes_neg, views FROM stories WHERE $w ORDER BY (votes_pos - votes_neg) DESC, views DESC LIMIT 1")->fetch();
    if (!$v) return t('No hay noticias %s.', sigfrid_periodo_txt($periodo));
    $l = $pdo->query("SELECT story_id, title, views FROM stories WHERE $w ORDER BY views DESC, (votes_pos - votes_neg) DESC LIMIT 1")->fetch();
    $txt = t('La noticia más votada %s es %s', sigfrid_periodo_txt($periodo), sigfrid_enlace((string)$v['title'], "/hilo/{$v['story_id']}") . ' (' . t('%d votos', (int)$v['votes_pos'] - (int)$v['votes_neg']) . ')');
    if ($l && (int)$l['story_id'] !== (int)$v['story_id']) $txt .= '; ' . t('la más leída, %s', sigfrid_enlace((string)$l['title'], "/hilo/{$l['story_id']}") . ' (' . t('%d lecturas', (int)$l['views']) . ')');
    elseif ($l) $txt .= ' ' . t('y también la más leída (%d lecturas)', (int)$l['views']);
    return $txt . '.';
}

/** Lo que hay en portada: cuantas por portada y las tres ultimas en llegar. */
function sigfrid_portada(PDO $pdo): string {
    $tot = 0; $por = [];
    foreach ($pdo->query("SELECT portada, COUNT(*) n FROM stories WHERE status = 'destacadas' GROUP BY portada") as $r) { $por[(string)$r['portada']] = (int)$r['n']; $tot += (int)$r['n']; }
    if ($tot === 0) return t('Ahora mismo no hay nada en portada.') . ' ' . sigfrid_enlace(t('Portada'), '/');
    $partes = [];
    foreach (portadas() as $k => $lbl) if (!empty($por[$k])) $partes[] = $por[$k] . ' ' . t('en %s', t($lbl));
    $top = $pdo->query("SELECT story_id, title, votes_pos, votes_neg FROM stories WHERE status = 'destacadas' ORDER BY published_date DESC LIMIT 3")->fetchAll();
    $lista = array_map(fn($s) => sigfrid_enlace((string)$s['title'], "/hilo/{$s['story_id']}") . ' (' . t('%d votos', (int)$s['votes_pos'] - (int)$s['votes_neg']) . ')', $top);
    return t('En portada hay %d noticias', $tot) . ($partes ? ' (' . implode(', ', $partes) . ')' : '') . '. ' . t('Las últimas en llegar:') . ' ' . implode(' · ', $lista) . '. ' . sigfrid_enlace(t('Portada'), '/');
}

/** Los ultimos comentarios del periodo (06/12/2026, pedido por Ángel: Sigfrid contestaba «eso no lo sé mirar»): cuantos se han escrito y
 *  los cuatro mas recientes, con quien lo firma, el hilo (enlace al comentario) y un extracto. Lo mismo que cualquiera ve en la web: solo
 *  comentarios publicados y sin borrar, en hilos visibles (noticias y foros abiertos a todos; los foros con aura minima o apagados no
 *  salen, porque la respuesta se publica en el Chat), sin los de quien se ha silenciado con quien pregunta, y con el nombre que tocaria ver
 *  en el hilo (display_name). El extracto va sin marcas y sin @ ni #: en el Chat serian menciones y citas, y avisarian a gente que nadie ha nombrado. */
function sigfrid_ultimos_comentarios(PDO $pdo, string $periodo): string {
    if (!function_exists('display_name')) require_once __DIR__ . '/render.php';
    $w = "c.status = 'ok' AND c.deleted = 0 AND s.status IN ('nuevas','destacadas','archived') AND " . sigfrid_desde($periodo, 'c.created') . foros_cerrados_sql() . ghost_sql_not_in('c.user_id');
    $from = "FROM comments c JOIN stories s ON s.story_id = c.story_id LEFT JOIN users u ON u.user_id = c.user_id WHERE $w";
    $tot = (int)$pdo->query("SELECT COUNT(*) $from")->fetchColumn();
    if ($tot === 0) return t('No hay comentarios %s.', sigfrid_periodo_txt($periodo));
    $rows = $pdo->query("SELECT c.comment_id, c.story_id, c.content, c.created, c.alias, c.user_id, u.login, s.title $from ORDER BY c.created DESC, c.comment_id DESC LIMIT 4")->fetchAll();
    $lista = [];
    foreach ($rows as $r) {
        $quien = strtr(display_name($r, ghost_over_comment((string)$r['created'])), ['*' => '', '@' => '', '#' => '']);
        $ex = trim((string)preg_replace('/\s+/u', ' ', strtr(md_plano(strip_tags((string)$r['content'])), ['@' => '', '#' => '', '*' => '', '[' => '(', ']' => ')', '«' => '"', '»' => '"'])));
        $lista[] = "**$quien** " . t('en') . ' ' . sigfrid_enlace(mb_strimwidth(titulo_plano((string)$r['title']), 0, 50, '…'), "/hilo/{$r['story_id']}#c{$r['comment_id']}")
                 . ($ex !== '' ? ': «' . mb_strimwidth($ex, 0, 70, '…') . '»' : '');
    }
    return t('Comentarios %s: %d.', sigfrid_periodo_txt($periodo), $tot) . ' ' . t('Los últimos:') . ' ' . implode(' · ', $lista);
}

/** Comunidades con mas movimiento en el periodo: envios añadidos (story_communities.created) y comentarios en sus hilos. */
function sigfrid_comunidad_activa(PDO $pdo, string $periodo): string {
    $rows = $pdo->query("SELECT c.community_id, c.name, c.slug,
                                (SELECT COUNT(*) FROM story_communities sc JOIN stories s ON s.story_id = sc.story_id WHERE sc.community_id = c.community_id AND s.status IN ('nuevas','destacadas','archived') AND " . sigfrid_desde($periodo, 'sc.created') . ") n,
                                (SELECT COUNT(*) FROM comments co JOIN story_communities sc2 ON sc2.story_id = co.story_id WHERE sc2.community_id = c.community_id AND co.status = 'ok' AND " . sigfrid_desde($periodo, 'co.created') . ") nc
                           FROM communities c WHERE c.status = 'ok' HAVING n + nc > 0 ORDER BY n + nc DESC, n DESC, c.name ASC LIMIT 3")->fetchAll();
    if (!$rows) return t('Ninguna comunidad ha tenido movimiento %s.', sigfrid_periodo_txt($periodo)) . ' ' . sigfrid_enlace(t('Comunidades'), '/comunidades');
    $fmt = fn($r) => sigfrid_enlace((string)$r['name'], '/comunidad/' . rawurlencode((string)$r['slug'])) . ' (' . t('%d envíos, %d comentarios', (int)$r['n'], (int)$r['nc']) . ')';
    $primero = array_shift($rows);
    return t('La comunidad más activa %s es %s', sigfrid_periodo_txt($periodo), $fmt($primero)) . ($rows ? '; ' . t('le siguen %s', implode(' ' . t('y') . ' ', array_map($fmt, $rows))) : '') . '.';
}

/** «¿Cuál es la temática del día?» = el asunto del que mas se habla: grupos de envios relacionados (story_related, vectores de titulares,
 *  migra-175) dentro del periodo, el mayor primero (y a igual tamaño, el mas votado). Cada grupo se presenta por su envio mas votado. Si
 *  ningun asunto se repite (o aun no hay vectores), responde con los temas-seccion (sigfrid_temas). Ángel, 10/11/2026: «el tema como la
 *  noticia más mencionada, no como categoría». */
function sigfrid_asuntos(PDO $pdo, string $periodo): string {
    $rows = $pdo->query("SELECT story_id, title, votes_pos - votes_neg v, comments, status FROM stories WHERE status IN ('nuevas','destacadas','archived') AND content_type = 'link' AND " . sigfrid_desde($periodo, 'sent_date'))->fetchAll();
    if (!$rows) return sigfrid_temas($pdo, $periodo);
    $S = []; foreach ($rows as $r) $S[(int)$r['story_id']] = $r;
    $ids = implode(',', array_keys($S));
    // grupos en estrella, no en cadena: el envio con mas parecidos directos es el centro de un grupo con todos ellos; se quitan y se
    // repite. Con la union transitiva, una semana de noticias sobre Trump acababa en un solo bloque de 42 envios («Estados Miller Trump»).
    $vec = [];
    try {
        foreach ($pdo->query("SELECT story_id, related_id FROM story_related WHERE story_id IN ($ids) AND related_id IN ($ids)") as $r) {
            $vec[(int)$r['story_id']][(int)$r['related_id']] = true; $vec[(int)$r['related_id']][(int)$r['story_id']] = true;
        }
    } catch (Throwable $e) { return sigfrid_temas($pdo, $periodo); }
    $grupos = []; $libre = array_fill_keys(array_keys($S), true);
    while (true) {
        $centro = 0; $max = 0;
        foreach ($libre as $id => $_) { $k = count(array_filter(array_keys($vec[$id] ?? []), fn($o) => isset($libre[$o]))); if ($k > $max || ($k === $max && $k > 0 && (int)$S[$id]['v'] > (int)$S[$centro]['v'])) { $max = $k; $centro = $id; } }
        if ($max === 0) break;
        $g = [$S[$centro]]; unset($libre[$centro]);
        foreach (array_keys($vec[$centro]) as $o) if (isset($libre[$o])) { $g[] = $S[$o]; unset($libre[$o]); }
        $grupos[] = $g;
    }
    $grupos = array_filter($grupos, fn($g) => count($g) >= 2);
    if (!$grupos) return t('%s ningún asunto se repite entre los envíos.', ucfirst(sigfrid_periodo_txt($periodo))) . ' ' . sigfrid_temas($pdo, $periodo);
    $peso = fn(array $g) => [count($g), array_sum(array_map(fn($r) => (int)$r['v'], $g)), array_sum(array_map(fn($r) => (int)$r['comments'], $g))];
    usort($grupos, fn($a, $b) => $peso($b) <=> $peso($a));
    // el grupo mayor, con sus enfoques (hasta cuatro titulares, el mas votado primero); los siguientes, solo por su titular mas votado
    $orden = function (array $g): array { usort($g, fn($a, $b) => [(int)$b['v'], $b['status'] === 'destacadas'] <=> [(int)$a['v'], $a['status'] === 'destacadas']); return $g; };
    $enlace = fn(array $r) => sigfrid_enlace((string)$r['title'], '/hilo/' . (int)$r['story_id']);
    $lang = lang();
    $nombre = fn(array $g) => '**' . sigfrid_etiqueta(array_column($g, 'title'), $lang, $pdo) . '**';
    $primero = $orden(array_shift($grupos)); [$n, $v, $c] = $peso($primero);
    $txt = t('%s el tema con más envíos es %s: %d envíos desde distintos enfoques (%d votos, %d comentarios)', ucfirst(sigfrid_periodo_txt($periodo)), $nombre($primero), $n, $v, $c)
         . ' — ' . implode(' · ', array_map($enlace, array_slice($primero, 0, 3))) . (count($primero) > 3 ? ' …' : '') . '.';
    if ($grupos) $txt .= ' ' . t('Le siguen %s', implode(' ' . t('y') . ' ', array_map(function (array $g) use ($orden, $enlace, $peso, $nombre) { $g = $orden($g); [$n] = $peso($g); return $nombre($g) . ' (' . t('%d envíos', $n) . ', ' . $enlace($g[0]) . ')'; }, array_slice($grupos, 0, 2)))) . '.';
    return $txt;
}

/** Nombre corto de un asunto a partir de los titulares de su grupo («Abascal en La Revuelta», «los Javis»): se lo pide al modelo pequeño
 *  del droplet (el clasificador, ~1 s) y, si no hay o falla, lo saca de las palabras con mayuscula que se repiten en los titulares. */
function sigfrid_etiqueta(array $titulos, string $lang, ?PDO $pdo = null): string {
    $titulos = array_values(array_filter(array_map(fn($t) => trim((string)$t), $titulos)));
    // Guardadas (migra-209, 22/11/2026): cada nombre le cuesta 1-4 s al modelo del droplet y el paquete de la capa 3 lleva hasta seis
    // (temas de la semana y de hoy), asi que el POST del Chat tardaba 20 s en devolver el «un momento». El nombre de un mismo grupo de
    // titulares no cambia: se guarda en sigfrid_etiquetas y solo se pide al modelo la primera vez.
    $clave = '';
    if ($pdo && count($titulos) >= 2) {
        $orden = $titulos; sort($orden, SORT_STRING);
        $clave = sha1($lang . "\n" . implode("\n", $orden));
        try {
            $q = $pdo->prepare("SELECT tema FROM sigfrid_etiquetas WHERE clave = ?"); $q->execute([$clave]);
            $ya = $q->fetchColumn();
            if (is_string($ya) && $ya !== '') return $ya;
        } catch (Throwable $e) { $clave = ''; }   // sin la migra-209: como antes, sin guardar
    }
    $url = trim((string)cfg('sigfrid_ia_url', ''));
    if ($url !== '' && sigfrid_etiqueta_modelo() && function_exists('curl_init') && count($titulos) >= 2) {
        $idioma = DDD_LANGS[$lang] ?? 'español';
        $system = "Te dan titulares de noticias que tratan el mismo asunto. Devuelve JSON con \"tema\": el nombre del asunto en $idioma, de dos a seis palabras, "
                . "con los nombres propios tal cual (personas, programas, obras, lugares), sin verbo, sin punto final y sin comillas. Ejemplo: titulares sobre la visita de un político a un programa → {\"tema\":\"Abascal en La Revuelta\"}.";
        $body = ['model' => (string)cfg('sigfrid_ia_model', 'sigfrid'), 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => implode("\n", array_map(fn($t) => "- $t", array_slice($titulos, 0, 8)))]],
                 'temperature' => 0, 'max_tokens' => 40, 'stream' => false,
                 'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'tema', 'strict' => true, 'schema' => ['type' => 'object', 'properties' => ['tema' => ['type' => 'string']], 'required' => ['tema'], 'additionalProperties' => false]]],
                 'chat_template_kwargs' => ['enable_thinking' => false], 'reasoning_effort' => 'none'];
        $ms = max(500, (int)cfg('sigfrid_ia_timeout_ms', 8000));
        $hdr = ['Content-Type: application/json'];
        if (($k = trim((string)cfg('sigfrid_ia_key', ''))) !== '') $hdr[] = "Authorization: Bearer $k";
        $ch = curl_init(rtrim($url, '/') . (str_contains($url, '/chat/completions') ? '' : '/v1/chat/completions'));
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => $hdr,
                                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => min(500, $ms), CURLOPT_TIMEOUT_MS => $ms, CURLOPT_NOSIGNAL => true]);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($out !== false && $code === 200) {
            $j = json_decode((string)$out, true);
            if (preg_match('/\{.*\}/su', (string)($j['choices'][0]['message']['content'] ?? ''), $m)) {
                $tema = trim((string)(json_decode($m[0], true)['tema'] ?? ''), " \t\n.«»\"'");
                if ($tema !== '' && mb_strlen($tema) <= 60 && !preg_match('/<|https?:/u', $tema)) {
                    if ($clave !== '') { try { $pdo->prepare("INSERT IGNORE INTO sigfrid_etiquetas (clave, lang, tema) VALUES (?,?,?)")->execute([$clave, $lang, $tema]); } catch (Throwable $e) {} }
                    return $tema;
                }
            }
        }
    }
    // sin modelo: palabras que se repiten en al menos dos titulares; primero las de mayuscula (nombres propios, no al principio del
    // titular), luego las largas en minuscula; hasta tres, en el orden en que salen en el titular que mas tiene
    $may = []; $min = [];
    foreach ($titulos as $t) {
        preg_match_all('/(?<!^)(?<![.:!?¿¡]\s)\b\p{Lu}[\p{L}\-]{2,}\b/u', $t, $m);
        foreach (array_unique($m[0]) as $w) $may[$w] = ($may[$w] ?? 0) + 1;
        preg_match_all('/\b\p{Ll}[\p{Ll}\-]{3,}\b/u', $t, $m);
        foreach (array_unique($m[0]) as $w) if (!in_array($w, ['contra', 'sobre', 'entre', 'para', 'como', 'cuando', 'donde', 'porque', 'pero', 'desde', 'hasta', 'tras', 'este', 'esta', 'estos', 'estas', 'with', 'from', 'that', 'this', 'about', 'after', 'avec', 'dans', 'pour', 'nach', 'über', 'eine', 'einer', 'della', 'dello', 'nella', 'sono'], true)) $min[$w] = ($min[$w] ?? 0) + 1;
    }
    $rep = array_merge(array_keys(array_filter($may, fn($n) => $n >= 2)), array_keys(array_filter($min, fn($n) => $n >= 2)));
    $rep = array_slice($rep, 0, 3);
    if (!$rep) return mb_strimwidth($titulos[0] ?? '', 0, 60, '…');
    $mejor = ''; $max = -1;
    foreach ($titulos as $t) { $k = count(array_filter($rep, fn($w) => mb_stripos($t, $w) !== false)); if ($k > $max) { $max = $k; $mejor = $t; } }
    usort($rep, fn($a, $b) => mb_stripos($mejor, $a) <=> mb_stripos($mejor, $b));
    return implode(' ', $rep);
}

/** ¿Puede sigfrid_etiqueta() llamar al modelo del droplet si el nombre no esta guardado? Si, salvo mientras se monta el paquete de la capa 3
 *  dentro del POST del Chat (migra-209): ahi, lo que no este guardado sale con las palabras repetidas y el cron lo nombra en el siguiente ciclo. */
function sigfrid_etiqueta_modelo(?bool $v = null): bool {
    static $on = true;
    if ($v !== null) $on = $v;
    return $on;
}

/** Cron (scripts/promocionar.php, una vez por ciclo): deja nombrados y guardados los asuntos de hoy y de la semana, que son los que van en el
 *  paquete, para que el Chat no tenga que esperarlos; y olvida los nombres de hace mas de 30 dias. En el idioma por defecto del sitio. */
function sigfrid_calentar(PDO $pdo): void {
    if (!sigfrid_on() || trim((string)cfg('sigfrid_ia_url', '')) === '') return;
    try {
        foreach (['hoy', 'semana'] as $p) sigfrid_asuntos($pdo, $p);
        $pdo->exec("DELETE FROM sigfrid_etiquetas WHERE created < NOW() - INTERVAL 30 DAY");
    } catch (Throwable $e) { /* sin la migra-209 o sin datos: nada que calentar */ }
}

/** Los temas (secciones) con mas envios en el periodo, con sus votos (lo usa sigfrid_asuntos cuando ningun asunto se repite). */
function sigfrid_temas(PDO $pdo, string $periodo): string {
    $rows = $pdo->query("SELECT t.topic_id, t.name, COUNT(*) n, COALESCE(SUM(s.votes_pos - s.votes_neg), 0) v, SUM(s.status = 'destacadas') port
                           FROM stories s JOIN topics t ON t.topic_id = s.topic_id
                          WHERE s.status IN ('nuevas','destacadas','archived') AND s.content_type = 'link' AND " . sigfrid_desde($periodo, 's.sent_date') . "
                          GROUP BY t.topic_id ORDER BY n DESC, v DESC, t.name ASC LIMIT 4")->fetchAll();
    if (!$rows) return t('%s no se ha enviado nada todavía.', ucfirst(sigfrid_periodo_txt($periodo))) . ' ' . sigfrid_enlace(t('Radar'), '/radar');
    $fmt = fn($r) => sigfrid_enlace((string)$r['name'], '/tema/' . (int)$r['topic_id']) . ' (' . t('%d envíos, %d votos', (int)$r['n'], (int)$r['v']) . ((int)$r['port'] > 0 ? ', ' . t('%d en portada', (int)$r['port']) : '') . ')';
    $primero = array_shift($rows);
    return t('El tema con más envíos %s es %s', sigfrid_periodo_txt($periodo), $fmt($primero)) . ($rows ? '; ' . t('le siguen %s', implode(', ', array_map($fmt, $rows))) : '') . '.';
}

/** Quien mas ha enviado (y quien mas ha comentado) en el periodo. Solo cuentas con nombre: los anonimos no se suman a nadie. */
function sigfrid_top_enviador(PDO $pdo, string $periodo): string {
    $env = $pdo->query("SELECT u.login, COUNT(*) n FROM stories s JOIN users u ON u.user_id = s.user_id WHERE s.status IN ('nuevas','destacadas','archived') AND " . sigfrid_desde($periodo, 's.sent_date') . " GROUP BY u.user_id ORDER BY n DESC, u.login ASC LIMIT 3")->fetchAll();
    if (!$env) return t('Nadie con cuenta ha enviado nada %s.', sigfrid_periodo_txt($periodo));
    $fmt = fn($r, $k) => sigfrid_enlace((string)$r['login'], '/u/' . rawurlencode((string)$r['login'])) . ' (' . t($k, (int)$r['n']) . ')';
    $primero = array_shift($env);
    $txt = t('Quien más ha enviado %s es %s', sigfrid_periodo_txt($periodo), $fmt($primero, '%d envíos')) . ($env ? '; ' . t('le siguen %s', implode(' ' . t('y') . ' ', array_map(fn($r) => $fmt($r, '%d envíos'), $env))) : '') . '.';
    $com = $pdo->query("SELECT u.login, COUNT(*) n FROM comments c JOIN users u ON u.user_id = c.user_id WHERE c.status = 'ok' AND " . sigfrid_desde($periodo, 'c.created') . " GROUP BY u.user_id ORDER BY n DESC, u.login ASC LIMIT 1")->fetch();
    if ($com) $txt .= ' ' . t('Quien más ha comentado, %s.', $fmt($com, '%d comentarios'));
    return $txt;
}

/** Cuanta gente hay ahora: cuentas vistas en los ultimos online_minutes y visitantes anonimos (presence). */
function sigfrid_conectados(PDO $pdo): string {
    $min = max(1, (int)cfg('online_minutes', 5));
    $reg = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE last_seen >= NOW() - INTERVAL $min MINUTE")->fetchColumn();
    $anon = 0;
    try { $anon = (int)$pdo->query("SELECT COUNT(*) FROM presence WHERE seen >= NOW() - INTERVAL $min MINUTE")->fetchColumn(); } catch (Throwable $e) {}
    return t('Ahora mismo hay %d personas con cuenta y %d visitantes sin cuenta (últimos %d minutos).', $reg, $anon, $min) . ' ' . sigfrid_enlace(t('Estadísticas'), '/estadisticas');
}

/** Cuando es el proximo ciclo (la siguiente noticia que sube del radar a candidatas) y cuantas esperan. */
function sigfrid_proximo_ciclo(PDO $pdo): string {
    require_once __DIR__ . '/cola.php';
    $n = (int)$pdo->query("SELECT COUNT(*) FROM stories WHERE status = 'nuevas' AND content_type = 'link'")->fetchColumn();
    return t('El próximo ciclo es %s (cada %d minutos sube una del radar).', proximo_ciclo_txt(), max(1, (int)cfg('cycle_minutes', 5))) . ' ' . ($n > 0 ? t('Esperan %d envíos.', $n) : t('El radar está vacío.')) . ' ' . sigfrid_enlace(t('Cómo funciona el δ'), '/algoritmo');
}

/** Los numeros de quien pregunta: envios del periodo (y cuantos llegaron a portada), comentarios y aura. Sin cuenta, que entre. */
function sigfrid_mis_envios(PDO $pdo, ?array $u, string $periodo): string {
    if (!$u) return t('Eso solo lo sé de quien tiene cuenta: entra y vuelve a preguntarme.') . ' ' . sigfrid_enlace(t('Entrar'), '/login');
    $uid = (int)$u['user_id'];
    $q = $pdo->prepare("SELECT COUNT(*) n, SUM(status = 'destacadas' OR (status = 'archived' AND published_date IS NOT NULL)) port, COALESCE(SUM(votes_pos - votes_neg), 0) v FROM stories WHERE user_id = ? AND status IN ('nuevas','destacadas','archived') AND " . sigfrid_desde($periodo, 'sent_date'));
    $q->execute([$uid]); $s = $q->fetch();
    $q = $pdo->prepare("SELECT COUNT(*) FROM comments WHERE user_id = ? AND status = 'ok' AND " . sigfrid_desde($periodo, 'created')); $q->execute([$uid]);
    $nc = (int)$q->fetchColumn();
    $q = $pdo->prepare("SELECT aura FROM users WHERE user_id = ?"); $q->execute([$uid]);
    $aura = (float)$q->fetchColumn();
    return t('%s has enviado %d noticias (%d llegaron a portada, %d votos en total) y has escrito %d comentarios.', ucfirst(sigfrid_periodo_txt($periodo)), (int)$s['n'], (int)$s['port'], (int)$s['v'], $nc)
         . ' ' . t('Tu aura es %s.', num_es(round($aura, 1))) . ' ' . sigfrid_enlace(t('Tu perfil'), '/u/' . rawurlencode((string)$u['login']));
}

/* ---- reglas: como funciona Deltha (14/11/2026) ------------------------------------------------------------------------------------
 * La tabla config ya explica cada parametro en castellano (columna descr): «Aura minima (estricta: mayor que) para poder editar los
 * comentarios propios» = 6. Sigfrid responde con eso. Solo entran las claves que describen reglas de cara al usuario
 * (SIGFRID_REGLAS_KEYS) y nunca tokens, claves, URL ni marcas internas (SIGFRID_REGLAS_NO). */
const SIGFRID_REGLAS_KEYS = '~^(aura_|comm_|comment_|msg_|delta_|decay_(medios|substacks|canales|edad)|vote_|cycle_(minutes|lottery|cede_turno)|thread_ttl|nuevas_ttl|ghost_|anon_|premod_|article_|media_max|news_max|yt_max|side_user|analytics_|mod_aura|ip_log_days|send_|pin_|pins_enabled|chat_|notif_enabled|portada_|canales_gap|per_page|hardusers|test_mode)~';
const SIGFRID_REGLAS_NO   = '~token|secret|_key$|seen|url|pass|smtp|platforms|_px$~';

/** Las reglas en vigor: una linea por parametro, «clave = valor — descripcion». Cacheadas en la peticion. */
function sigfrid_reglas_lineas(PDO $pdo): array {
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    try {
        foreach ($pdo->query("SELECT ckey, cvalue, descr FROM config ORDER BY ckey") as $r) {
            $k = (string)$r['ckey'];
            if (!preg_match(SIGFRID_REGLAS_KEYS, $k) || preg_match(SIGFRID_REGLAS_NO, $k) || trim((string)$r['descr']) === '') continue;
            $out[] = ['ckey' => $k, 'cvalue' => (string)$r['cvalue'], 'descr' => trim((string)$r['descr'])];
        }
    } catch (Throwable $e) {}
    return $out;
}

/** Raices (5 letras, sin acentos) de las palabras con sustancia de un texto, con sinonimos llevados a la palabra de las descripciones. */
function sigfrid_raices(string $t): array {
    static $stop = ['para','poder','puedo','puede','pueden','hace','falta','hacer','tiene','tener','esta','este','esta','estos','estas','desde','hasta','entre','sobre','como','cual','cuales','cuanto','cuanta','cuantos','cuantas','donde','cuando','porque','quien','necesario','necesaria','necesito','necesita','se','que','los','las','del','una','uno','unos','unas','con','sin','por','mas','menos','hay','ser','son','algo','alguien','esto','eso','ello','the','for','with','you','can','are','does','deltha','sigfrid','reglas','regla','normas','norma','permite','permiten','permiso','posible','minimo','minima','minimos','minimas','requisito','requisitos','propio','propios','propia','propias','ahora','mismo','todo','toda','todos','todas','otro','otra','otros','otras','nada','vale','tipo'];
    static $sin  = ['modificar' => 'editar', 'cambiar' => 'editar', 'corregir' => 'editar', 'retocar' => 'editar', 'edit' => 'editar',
                    'borrar' => 'eliminar', 'quitar' => 'eliminar', 'delete' => 'eliminar',
                    'mandar' => 'enviar', 'subir' => 'enviar', 'postear' => 'enviar', 'submit' => 'enviar', 'post' => 'enviar', 'envio' => 'enviar', 'envios' => 'enviar', 'enviado' => 'enviar',
                    'comentar' => 'comentario', 'comment' => 'comentario', 'comments' => 'comentario', 'comentarios' => 'comentario',
                    'comunidades' => 'comunidad', 'community' => 'comunidad', 'communities' => 'comunidad', 'crear' => 'crear', 'abrir' => 'crear', 'create' => 'crear',
                    'privado' => 'privados', 'privados' => 'privados', 'mensaje' => 'mensajes', 'mensajes' => 'mensajes', 'dm' => 'mensajes',
                    'votar' => 'votos', 'voto' => 'votos', 'votos' => 'votos', 'vote' => 'votos', 'votes' => 'votos', 'llegar' => 'portada', 'llega' => 'portada', 'llegan' => 'portada', 'sube' => 'portada', 'subir' => 'portada', 'suben' => 'portada',
                    'tiempo' => 'minutos', 'plazo' => 'minutos', 'rato' => 'minutos', 'tardar' => 'minutos', 'tarda' => 'minutos', 'dura' => 'minutos', 'duran' => 'minutos',
                    'imagen' => 'imagen', 'imagenes' => 'imagen', 'foto' => 'imagen', 'fotos' => 'imagen', 'adjuntar' => 'imagen',
                    'anonimo' => 'anonimos', 'anonimos' => 'anonimos', 'registrarse' => 'registrado', 'registro' => 'registrado', 'cuenta' => 'registrado',
                    'ganar' => 'gana', 'gano' => 'gana', 'consigue' => 'gana', 'conseguir' => 'gana', 'suma' => 'gana', 'pierde' => 'pierde', 'perder' => 'pierde', 'baja' => 'pierde',
                    'destacar' => 'destacar', 'destacado' => 'destacar', 'destacada' => 'destacar', 'pin' => 'destacar',
                    'portada' => 'portada', 'portadas' => 'portada', 'radar' => 'radar', 'ciclo' => 'ciclos', 'ciclos' => 'ciclos',
                    'articulo' => 'articulo', 'articulos' => 'articulo', 'original' => 'articulo', 'originales' => 'articulo', 'relato' => 'articulo', 'hilo' => 'hilo',
                    'palabras' => 'palabras', 'largo' => 'palabras', 'extension' => 'palabras',
                    'archiva' => 'archivarse', 'archivan' => 'archivarse', 'caduca' => 'archivarse', 'desaparece' => 'archivarse', 'archivo' => 'archivarse',
                    'hardusers' => 'hardusers', 'ghost' => 'ghost', 'alias' => 'alias', 'chat' => 'chat', 'avisos' => 'avisos', 'campanita' => 'avisos', 'notificaciones' => 'avisos',
                    'medios' => 'medios', 'medio' => 'medios', 'substack' => 'substack', 'substacks' => 'substack', 'newsletter' => 'substack', 'youtube' => 'youtube', 'canal' => 'canales', 'canales' => 'canales',
                    'analitica' => 'analitica', 'estadisticas' => 'analitica', 'columna' => 'columna', 'cajas' => 'columna', 'moderar' => 'modera', 'moderador' => 'modera', 'moderadores' => 'modera',
                    'ip' => 'ip', 'ips' => 'ip', 'propiedad' => 'propiedad', 'reparto' => 'propiedad', 'tope' => 'tope', 'topes' => 'tope', 'maximo' => 'tope', 'maximos' => 'tope', 'maxima' => 'tope', 'maximas' => 'tope', 'limite' => 'tope', 'limites' => 'tope',
                    'cuesta' => 'cuesta', 'gasta' => 'cuesta', 'gastar' => 'cuesta', 'usa' => 'cuesta', 'precio' => 'cuesta', 'coste' => 'cuesta', 'vale' => 'cuesta', 'creditos' => 'cuesta',
                    'noticia' => 'enviar', 'noticias' => 'enviar', 'enlace' => 'enviar', 'enlaces' => 'enviar', 'link' => 'enviar', 'hora' => 'hora', 'dia' => 'dia', 'dias' => 'dia'];
    $t = sigfrid_normaliza($t);
    $t = strtr($t, ['ñ' => 'n']);
    $out = [];
    foreach (preg_split('/[^a-z0-9]+/u', $t) as $w) {
        if ($w === '' || mb_strlen($w) < 2 || in_array($w, $stop, true)) continue;
        $w = $sin[$w] ?? $w;
        if (mb_strlen($w) < 3) { if (!in_array($w, ['ip', 'dm'], true)) continue; }
        $out[mb_substr($w, 0, 5)] = true;
    }
    return array_keys($out);
}

/** Respuesta inmediata a una duda de funcionamiento: los parametros de config cuya descripcion comparte mas raices con la pregunta.
 *  null si ninguno encaja lo bastante (entonces lo intenta el modelo del PC con todas las reglas a la vista, o la ayuda). */
function sigfrid_reglas_responder(PDO $pdo, string $content, string $login = '', string $previa = ''): ?string {
    // $previa: la pregunta anterior en una continuacion («¿y para destacar?»): sus raices ayudan a puntuar, pero cada parametro
    // elegido tiene que compartir al menos una raiz con lo que se pregunta ahora, o saldria otra vez lo de antes.
    // Lo que va de normas o de moderación (publicidad, autopromoción, insultos, «me han ocultado un comentario»…) no está en la config:
    // casaba de rebote con parámetros que no tenían nada que ver (03/12/2026). Sin respuesta directa: el modelo, que tiene las normas
    // en el paquete, o las páginas de ayuda.
    if (preg_match('/\b(publicidad|autopublicidad|auto ?promo\w*|promocion\w*|anunci\w+|spam|insult\w*|odio|ilegal\w*|suplant\w*|trampas?|afiliad\w*|moderad[oa]s?|moderacion|premoderac\w*|ocult\w*|censur\w*|banead\w*|expuls\w*|report\w*)\b/u', sigfrid_normaliza($content, $login))) return null;
    $ahora = sigfrid_raices(sigfrid_normaliza_mencion($content, $login));
    $q = $previa === '' ? $ahora : array_values(array_unique(array_merge($ahora, sigfrid_raices(sigfrid_normaliza_mencion($previa, $login)))));
    if (count($ahora) === 0) return null;
    // cada parametro puntua por las raices que comparte con la pregunta, pesadas por rareza (una raiz que esta en muchas descripciones,
    // como «aura» o «portada», vale poco; «votos» o «archivarse», mucho). Hacen falta al menos dos raices en comun.
    $filas = []; $df = [];
    foreach (sigfrid_reglas_lineas($pdo) as $r) {
        $raices = sigfrid_raices(str_replace('_', ' ', $r['ckey']) . ' ' . $r['descr']);
        $filas[] = ['r' => $r, 'raices' => $raices, 'clave' => sigfrid_raices(str_replace('_', ' ', $r['ckey']))];
        foreach ($raices as $x) $df[$x] = ($df[$x] ?? 0) + 1;
    }
    $cand = [];
    foreach ($filas as $f) {
        $comunes = array_intersect($q, $f['raices']);
        if (count($comunes) < 2 || !array_intersect($ahora, $f['raices'])) continue;
        $peso = 0.0;
        foreach ($comunes as $x) $peso += (in_array($x, $f['clave'], true) ? 2 : 1) / $df[$x];   // lo que esta en el nombre del parametro pesa doble
        $cand[] = ['n' => $peso, 'r' => $f['r']];
    }
    if (!$cand) return null;
    usort($cand, fn($a, $b) => $b['n'] <=> $a['n']);
    // El mejor parámetro tiene que explicar una parte razonable de la pregunta (03/12/2026): a «¿la autopublicidad de servicios
    // inmobiliarios está permitida en los envíos?» le bastaban dos raíces sueltas («envío» y «publi», de «publicado») para soltar el aura
    // por envío y los topes. Con menos del 40 % de las raíces de la pregunta en común, no hay respuesta directa: que conteste el modelo
    // con las normas a la vista o, sin PC, las páginas de ayuda.
    $cubre = count(array_intersect($ahora, sigfrid_raices(str_replace('_', ' ', $cand[0]['r']['ckey']) . ' ' . $cand[0]['r']['descr'])));
    if ($cubre / max(1, count($ahora)) < 0.4) return null;
    $max = $cand[0]['n'];
    $cand = array_slice(array_values(array_filter($cand, fn($c) => $c["n"] >= $max * 0.5)), 0, 3);   // el mejor y los que se le acercan
    $partes = array_map(fn($c) => sigfrid_reglas_texto($c['r']) . ': **' . sigfrid_reglas_valor($c['r']) . '**', $cand);
    return t('Según la configuración de Deltha:') . ' ' . implode(' · ', $partes) . ' ' . t('Más en %s.', sigfrid_enlace(t('¿Qué es Deltha?'), '/que-es') . ' · ' . sigfrid_enlace(t('Normas de uso'), '/normas') . ' · ' . sigfrid_enlace(t('Cómo funciona el δ'), '/algoritmo'));
}

/** ¿Es un interruptor? Valor 0/1 y descripcion del tipo «1 = …; 0 = …». */
function sigfrid_reglas_interruptor(array $r): bool { return ($r['cvalue'] === '0' || $r['cvalue'] === '1') && preg_match('/\b1 ?=/', $r['descr']) === 1; }
/** La descripcion tal como se lee: a los interruptores se les quita el «1 = » y la parte del «0 = …». */
function sigfrid_reglas_texto(array $r): string {
    $d = $r['descr'];
    if (sigfrid_reglas_interruptor($r)) { $d = preg_replace('/^\s*1\s*=\s*/', '', $d); $d = trim(preg_split('/;\s*0\s*=|\s0\s*=/', $d)[0]); }
    return rtrim($d, '. ');
}
/** El valor en palabras: los interruptores dicen si/no. */
function sigfrid_reglas_valor(array $r): string {
    $v = $r['cvalue'];
    if (sigfrid_reglas_interruptor($r)) return $v === '1' ? t('sí') : t('no');
    return $v === '' ? '—' : $v;
}

/** Cuando no hay respuesta directa ni PC: a las paginas de ayuda. */
function sigfrid_reglas_fallback(): string {
    return t('Eso no lo tengo a mano.') . ' ' . t('Más en %s.', sigfrid_enlace(t('¿Qué es Deltha?'), '/que-es') . ' · ' . sigfrid_enlace(t('Normas de uso'), '/normas') . ' · ' . sigfrid_enlace(t('Cómo funciona el δ'), '/algoritmo'));
}

/** Todas las reglas, para el paquete del modelo (capa 3): una linea por parametro. */
function sigfrid_reglas_paquete(PDO $pdo): string {
    $l = [];
    foreach (sigfrid_reglas_lineas($pdo) as $r) $l[] = $r['ckey'] . ' = ' . ($r['cvalue'] === '' ? '—' : $r['cvalue']) . ' — ' . $r['descr'];
    return implode("\n", $l);
}

/** Enlace en las marcas del Chat: [texto](url). md_inline() solo admite URL absolutas (https://…), de ahi abs_url(); el texto va sin
 *  corchetes ni parentesis para no romper la marca. */
function sigfrid_enlace(string $texto, string $url): string {
    return '[' . strtr(mb_strimwidth(trim($texto), 0, 90, '…'), ['[' => '(', ']' => ')']) . '](' . (preg_match('#^https?://#', $url) ? $url : abs_url($url)) . ')';
}

/** Ejecuta una accion y devuelve el texto de la respuesta (marcas del Chat). */
function sigfrid_accion(PDO $pdo, string $accion, string $periodo, ?array $u = null): string {
    switch ($accion) {
        case 'radar':            return sigfrid_radar($pdo);
        case 'fuera':            return sigfrid_fuera();   // la pregunta no va de Deltha (lo dice el clasificador)
        case 'portada':          return sigfrid_portada($pdo);
        case 'comunidad_activa': return sigfrid_comunidad_activa($pdo, $periodo);
        case 'temas':            return sigfrid_asuntos($pdo, $periodo);
        case 'top_enviador':     return sigfrid_top_enviador($pdo, $periodo);
        case 'conectados':       return sigfrid_conectados($pdo);
        case 'proximo_ciclo':    return sigfrid_proximo_ciclo($pdo);
        case 'mis_envios':       return sigfrid_mis_envios($pdo, $u, $periodo);
        case 'origen':           return sigfrid_origen();
        case 'dominio_correo':   return sigfrid_dominio_correo($pdo, (string)($GLOBALS['SIGFRID_DOMINIO'] ?? ''));   // el dominio lo deja sigfrid_intencion()
        case 'cuenta_activacion': case 'cuenta_correo': case 'cuenta_clave': case 'cuenta_baja': case 'cuenta_nick': case 'cuenta_idioma': case 'interfaz_fallo': case 'interfaz_giro':
                                 return sigfrid_cuenta($accion);   // dudas de la cuenta: texto fijo (19/12/2026)
        case 'ultimos_comentarios': return sigfrid_ultimos_comentarios($pdo, $periodo);
        case 'reglas':           return sigfrid_reglas_fallback();   // la respuesta con la pregunta a mano la da sigfrid_contestar()
        case 'concurso_ganador': return sigfrid_concurso_ganador($pdo);
        case 'concurso_tema':    return sigfrid_concurso_tema($pdo);
        case 'medio_leido':      return sigfrid_medio_leido($pdo, $periodo);
        case 'noticia_top':      return sigfrid_noticia_top($pdo, $periodo);
        default:                 return sigfrid_ayuda();
    }
}

/* ---- capa 3: Sigfrid conversacional (migra-187, 09/11/2026) -----------------------------------------------------------------------
 * Cuando la pregunta no encaja en ninguna accion, Sigfrid contesta al momento «un momento, que lo miro», encola una tarea «sigfrid»
 * en lib/ia.php (la sirve el worker del PC de la redaccion, con un modelo grande) con la pregunta, los mensajes anteriores del hilo
 * y un PAQUETE con todo lo que Sigfrid sabe sacar, y cuando llega el texto redactado sustituye el mensaje de espera. El modelo no
 * consulta nada ni ejecuta nada: solo redacta con el paquete. Si mete una cifra o un enlace que no estan en el paquete, se descarta.
 * Si el worker lleva mas de 3 min sin conectarse, o la tarea esta apagada, no se promete nada y Sigfrid cae en la ayuda de siempre. */

/** Todo lo que Sigfrid sabe ahora mismo, ya redactado por las acciones (en el idioma de quien pregunta, con sus enlaces). */
function sigfrid_paquete(PDO $pdo, ?array $u): string {
    $partes = [];
    $antes = sigfrid_etiqueta_modelo(); sigfrid_etiqueta_modelo(false);   // migra-209: aqui no se espera al modelo del droplet (esto corre dentro del POST del Chat)
    foreach (['origen', 'radar', 'portada', 'concurso_ganador', 'concurso_tema', 'medio_leido', 'noticia_top', 'comunidad_activa', 'temas', 'top_enviador', 'conectados', 'proximo_ciclo'] as $a) {
        try { $partes[] = "[$a] " . sigfrid_accion($pdo, $a, 'semana', $u); } catch (Throwable $e) {}
    }
    try { $partes[] = "[ultimos_comentarios] " . sigfrid_accion($pdo, 'ultimos_comentarios', 'hoy', $u); } catch (Throwable $e) {}   // «¿qué se ha comentado?», «¿quién ha comentado lo último?» (06/12/2026)
    try { $partes[] = "[temas_hoy] " . sigfrid_accion($pdo, 'temas', 'hoy', $u); } catch (Throwable $e) {}   // «de qué se habla» suele ser de hoy; el de arriba es de la semana
    if ($u) { try { $partes[] = "[mis_envios] " . sigfrid_accion($pdo, 'mis_envios', 'semana', $u); } catch (Throwable $e) {} }
    foreach (SIGFRID_CUENTA as $a) $partes[] = "[$a] " . sigfrid_cuenta($a);   // dónde se hace cada cosa de la cuenta, para las preguntas que las reglas no encajan (19/12/2026)
    sigfrid_etiqueta_modelo($antes);
    return implode("\n", $partes);
}

/** La parte del paquete que no cambia de una pregunta a otra (14/11/2026: normas, permisos, aura, plazos). Va aparte y delante de todo en el
 *  mensaje (migra-208) para que el modelo reutilice ese prefijo ya leido: solo cambia cuando alguien toca la config. Sin idioma: es igual para todos. */
function sigfrid_paquete_reglas(PDO $pdo): string {
    try { return "[reglas] Cómo funciona Deltha, parámetro a parámetro (clave = valor — qué es):\n" . sigfrid_reglas_paquete($pdo) . sigfrid_paquete_normas($pdo); } catch (Throwable $e) { return ''; }
}

/** Las normas de uso tal como están publicadas en /normas, en castellano y sin HTML (03/12/2026): qué se puede enviar y qué no (publicidad
 *  encubierta, autopromoción, insultos…) no está en la config, y sin esto el modelo no podía contestarlo. Hasta sigfrid_normas_max
 *  caracteres (4000; 0 = no se incluyen). Va con las reglas, en la parte del mensaje que no cambia de una pregunta a otra. */
function sigfrid_paquete_normas(PDO $pdo): string {
    $max = (int)cfg('sigfrid_normas_max', 4000);
    if ($max <= 0) return '';
    try {
        $q = $pdo->prepare("SELECT * FROM pages WHERE slug = 'normas'"); $q->execute();
        if (!($pg = $q->fetch())) return '';
        $pg['lang'] = 'es';
        $txt = function_exists('page_body') ? page_body($pg) : (string)$pg['body'];
        $txt = preg_replace('~<(h[1-6]|p|li|br)\b[^>]*>~i', ' ', $txt);
        $txt = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($txt), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($txt === '') return '';
        return "\n[normas] Normas de uso de Deltha (texto de " . abs_url('/normas') . "): " . mb_substr($txt, 0, $max);
    } catch (Throwable $e) { return ''; }
}

/** Los mensajes anteriores del hilo (lo que cita #N, hasta tres hacia atras), para que el modelo sepa de que se hablaba. */
function sigfrid_hilo(PDO $pdo, int $mid): string {
    $out = []; $id = $mid;
    for ($i = 0; $i < 3 && $id > 0; $i++) {
        $q = $pdo->prepare("SELECT c.reply_to, c.content, c.alias, u.login FROM chat c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.msg_id = ?"); $q->execute([$id]);
        if (!($m = $q->fetch()) || !$m['reply_to']) break;
        $id = (int)$m['reply_to'];
        $q->execute([$id]);
        if ($p = $q->fetch()) array_unshift($out, '#' . $id . ' ' . chat_who($p) . ': ' . mb_substr(preg_replace('/\s+/u', ' ', (string)$p['content']), 0, 300));
    }
    return implode("\n", $out);
}

/** ¿Puede Sigfrid prometer una respuesta redactada? Tarea encendida y worker visto hace poco. */
function sigfrid_conversar_posible(PDO $pdo): bool {
    if (!function_exists('ia_tarea_activa') || !ia_tarea_activa($pdo, 'sigfrid')) return false;
    $seen = (string)cfg('ia_worker_seen', '');
    return $seen !== '' && time() - strtotime($seen) < 180;
}

/** El mensaje de usuario que ve el modelo del PC (capa 3). Lo usan la pregunta real (sigfrid_conversar) y el ensayo (sigfrid_ensayo).
 *  Orden (migra-208, 22/11/2026): de lo que menos cambia a lo que mas. El modelo reutiliza el prefijo que ya leyo en la peticion anterior,
 *  asi que las reglas (fijas mientras no se toque la config) van primero, luego los datos del momento y al final lo unico que es siempre
 *  distinto: el hilo y la pregunta. Antes la pregunta iba delante y lo releia todo cada vez. */
function sigfrid_mensaje_pc(PDO $pdo, string $pregunta, ?array $u, string $hilo = ''): string {
    $reglas = sigfrid_paquete_reglas($pdo);
    return "<datos>\nPAQUETE DE DATOS (lo que Sigfrid sabe ahora mismo; cada linea empieza por el nombre de la accion):\n"
         . ($reglas !== '' ? $reglas . "\n" : '') . sigfrid_paquete($pdo, $u) . "\n</datos>\n"
         . ($hilo !== '' ? "<datos>\nMensajes anteriores del hilo:\n$hilo\n</datos>\n" : '')
         . "Idioma de la respuesta: " . lang() . ". Quien pregunta: " . ($u ? $u['login'] : 'una persona sin cuenta') . ".\n"
         . "<datos>\nPREGUNTA: $pregunta\n</datos>";
}

/** Que hace Sigfrid con lo que redacta el modelo: ['estado' => fuera | ok | rechazada, 'texto' => lo que se publicaria]. Lo usan el handler
 *  de la tarea y el ensayo, para que la bateria de pruebas juzgue con la misma vara que el Chat. */
function sigfrid_veredicto(string $txt, string $paquete, string $lg, string $login): array {
    $txt = preg_replace('/^#\d+\s+/', '', trim($txt));   // por si repite la cita
    if (str_contains($txt, 'FUERA_DE_DELTHA')) return ['estado' => 'fuera', 'texto' => sigfrid_fuera($lg)];
    if (!sigfrid_respuesta_valida($txt, $paquete)) return ['estado' => 'rechazada', 'texto' => t_in($lg, 'No he sabido responder a eso.') . ' ' . t_in($lg, 'Escribe «@%s ayuda» para ver lo que sé hacer.', $login)];
    return ['estado' => 'ok', 'texto' => $txt];
}

/** Ensayo (22/11/2026): lo que Sigfrid haria con una pregunta, sin escribir en el Chat ni encolar nada. Sigue el camino de sigfrid_contestar
 *  con el PC a la vista y sin hilo previo: ['via' => 'accion', 'accion', 'texto'] si lo resuelven las reglas, o ['via' => 'pc', 'user'] con el
 *  mensaje que recibiria el modelo. Lo sirve /api/ia.php?act=sigfrid_prueba para la bateria del worker (ia.py --bateria). */
function sigfrid_ensayo(PDO $pdo, string $content, ?array $u): array {
    $sig = sigfrid_user($pdo);
    $login = (string)($sig['login'] ?? cfg('sigfrid_login', 'Sigfrid'));
    $pc = fn() => ['via' => 'pc', 'user' => sigfrid_mensaje_pc($pdo, trim(sigfrid_normaliza_mencion($content, $login)), $u)];
    $in = sigfrid_intencion($content, $login);
    if ($in === null) return $pc();
    // Igual que sigfrid_contestar(): una pregunta abierta que las reglas encajan en una acción la redacta el modelo (migra-210). El ensayo
    // no lo hacía y la batería daba por malas ocho preguntas que en el Chat sí van al PC (03/12/2026).
    if (!in_array($in['accion'], array_merge(['ayuda', 'reglas', 'origen', 'dominio_correo'], SIGFRID_CUENTA), true) && (string)cfg('sigfrid_pc_primero', '1') === '1' && sigfrid_abierta(sigfrid_normaliza($content, $login))) return $pc();
    if ($in['accion'] === 'reglas') {
        $r = sigfrid_reglas_responder($pdo, $content, $login);
        $alt = $r === null ? sigfrid_intencion($content, $login, false) : null;
        if ($alt !== null && !in_array($alt['accion'], ['ayuda', 'reglas'], true)) return ['via' => 'accion', 'accion' => $alt['accion'], 'texto' => sigfrid_accion($pdo, $alt['accion'], $alt['periodo'], $u)];
        return $r === null ? $pc() : ['via' => 'accion', 'accion' => 'reglas', 'texto' => $r];
    }
    return ['via' => 'accion', 'accion' => $in['accion'], 'texto' => sigfrid_accion($pdo, $in['accion'], $in['periodo'], $u)];
}

/** Publica el «un momento» citando la pregunta y encola el trabajo. Devuelve false si no se puede (y Sigfrid sigue con la ayuda). */
function sigfrid_conversar(PDO $pdo, int $mid, string $content, ?array $u, string $quien, array $sig): bool {
    if (!sigfrid_conversar_posible($pdo)) return false;
    $login = (string)$sig['login'];
    $pregunta = trim(sigfrid_normaliza_mencion($content, $login));
    if ($pregunta === '') return false;
    $txt = "#$mid " . ($quien !== '' ? "$quien " : '') . t('Un momento, que lo miro…');
    $pdo->prepare("INSERT INTO chat (user_id, alias, anon_key, reply_to, content, anuncio) VALUES (?,?,?,?,?,0)")->execute([(int)$sig['user_id'], '', null, $mid, $txt]);
    $nid = (int)$pdo->lastInsertId();
    $user = sigfrid_mensaje_pc($pdo, $pregunta, $u, sigfrid_hilo($pdo, $mid));
    $job = ia_pedir($pdo, 'sigfrid', ['user' => $user, 'mid' => $mid, 'quien' => $quien, 'login' => $login, 'lang' => lang()], 'chat', $nid);
    if ($job === null) {   // no se pudo encolar (tope diario, tarea apagada entre medias): se retira el «un momento» y que siga la ayuda
        $pdo->prepare("DELETE FROM chat WHERE msg_id = ?")->execute([$nid]);
        return false;
    }
    return true;
}

/** El texto sin la mencion a Sigfrid pero con mayusculas y acentos (para el modelo, no para las reglas). */
function sigfrid_normaliza_mencion(string $t, string $login): string {
    $l = preg_quote($login, '~');
    return trim(preg_replace('/\s+/u', ' ', preg_replace("~(?<![\\w@])@$l\\b|^\\s*$l\\s*[,:]?~iu", ' ', $t)));
}

/** La respuesta del modelo solo vale si todas sus cifras (de 2+ digitos) y todos sus enlaces estan en el paquete que se le dio. */
function sigfrid_respuesta_valida(string $txt, string $paquete): bool {
    if (trim($txt) === '' || mb_strlen($txt) > 900) return false;
    preg_match_all('/\d[\d.,]*\d/u', $txt, $nums);
    // La cifra vale si esta en el paquete tal cual o con el otro separador decimal (22/11/2026): la config dice «0.05» y el modelo, que
    // contesta en castellano, escribe «0,05»; con la comparacion literal una respuesta correcta acababa en «No he sabido responder a eso».
    foreach ($nums[0] as $n) {
        if (mb_strlen(preg_replace('/\D/', '', $n)) < 2) continue;
        if (!str_contains($paquete, $n) && !str_contains($paquete, str_replace(',', '.', $n)) && !str_contains($paquete, str_replace('.', ',', $n))) return false;
    }
    // Los enlaces, enteros (22/11/2026): antes bastaba con que el paquete contuviera el texto del enlace, y «…/hilo/1» pasaba si existia «…/hilo/12»
    $re = '~https?://\S+?(?=[)\s]|$)~u'; $limpia = fn(string $x) => rtrim($x, '.,;:');
    preg_match_all($re, $paquete, $hay); $hay = array_flip(array_map($limpia, $hay[0]));
    preg_match_all($re, $txt, $urls);
    foreach ($urls[0] as $url) if (!isset($hay[$limpia($url)])) return false;
    return !preg_match('/<\/?(script|iframe|img)/i', $txt);
}

ia_handler('sigfrid', function (PDO $pdo, array $job, array $res): void {
    $nid = (int)$job['ref_id']; $in = $job['input'];
    $mid = (int)($in['mid'] ?? 0); $quien = (string)($in['quien'] ?? '');
    $paquete = (string)($in['user'] ?? '');
    // fuera de Deltha (migra-188): el modelo devuelve FUERA_DE_DELTHA y Sigfrid despacha con una de Chiquito (castellano) o la neutra en el idioma de quien pregunta
    $lg = (string)($in['lang'] ?? 'es');   // idioma de quien pregunto (el handler corre en /api/ia.php, donde lang() es el del worker)
    $txt = sigfrid_veredicto((string)($res['text'] ?? $res['respuesta'] ?? ''), $paquete, $lg, (string)($in['login'] ?? cfg('sigfrid_login', 'Sigfrid')))['texto'];
    $final = mb_substr("#$mid " . ($quien !== '' ? "$quien " : '') . $txt, 0, 1000);
    $sig = sigfrid_user($pdo);
    $pdo->prepare("UPDATE chat SET content = ? WHERE msg_id = ? AND user_id = ?")->execute([$final, $nid, (int)($sig['user_id'] ?? 0)]);
    if ($sig && function_exists('avisos_chat')) avisos_chat($pdo, $nid, (int)$sig['user_id'], (string)$sig['login'], $final, $mid);   // «te ha respondido Sigfrid», ahora que hay respuesta
});

/** Mensajes de Sigfrid que esperan al PC en esta pagina (ids de chat) → el Chat se refresca mas deprisa mientras tanto. */
function sigfrid_pendientes(PDO $pdo, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    try {
        $in = implode(',', $ids);
        return array_map('intval', $pdo->query("SELECT ref_id FROM ia_jobs WHERE task_key = 'sigfrid' AND ref_type = 'chat' AND ref_id IN ($in) AND status IN ('queued','processing')")->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
}

/** Esperas vencidas (sigfrid_espera_seg) o trabajos fallidos: el «un momento» pasa a ser una disculpa. La llama /chat antes de pintar.
 *  Se marca el trabajo (result._caducado) para no repetirlo; el texto de espera puede estar en cualquier idioma, asi que no se busca. */
function sigfrid_caducar(PDO $pdo): void {
    $seg = max(30, (int)cfg('sigfrid_espera_seg', 120));
    try {
        $q = $pdo->query("SELECT job_id, ref_id, input, status FROM ia_jobs WHERE task_key = 'sigfrid' AND ref_type = 'chat'
                           AND ((status IN ('queued','processing') AND created < NOW() - INTERVAL $seg SECOND) OR status IN ('failed','needs_human'))
                           AND (result IS NULL OR result NOT LIKE '%_caducado%')");
        foreach ($q->fetchAll() as $j) {
            $in = json_decode((string)$j['input'], true) ?: [];
            $txt = "#" . (int)($in['mid'] ?? 0) . ' ' . (($in['quien'] ?? '') !== '' ? $in['quien'] . ' ' : '') . t('No he podido mirarlo a tiempo.') . ' ' . t('Escribe «@%s ayuda» para ver lo que sé hacer.', (string)($in['login'] ?? cfg('sigfrid_login', 'Sigfrid')));
            $pdo->prepare("UPDATE chat SET content = ? WHERE msg_id = ?")->execute([mb_substr($txt, 0, 1000), (int)$j['ref_id']]);
            $pdo->prepare("UPDATE ia_jobs SET status = IF(status IN ('queued','processing'), 'needs_human', status), result = ? WHERE job_id = ?")
                ->execute([json_encode(['_caducado' => 1, '_error' => 'sin respuesta en ' . $seg . ' s'], JSON_UNESCAPED_UNICODE), (int)$j['job_id']]);
        }
    } catch (Throwable $e) { /* sin la migracion 173 no hay cola */ }
}

/**
 * Punto de entrada desde /chat tras guardar el mensaje $mid con texto $content de $u (null = anonimo con alias $alias).
 * Si el mensaje va para Sigfrid, publica su respuesta como mensaje del Chat citando #$mid y avisa a quien pregunto.
 */
function sigfrid_contestar(PDO $pdo, int $mid, string $content, ?array $u, string $alias = ''): void {
    if (!sigfrid_on()) return;
    try {
        $sig = sigfrid_user($pdo);
        if (!$sig || ($u && (int)$u['user_id'] === (int)$sig['user_id'])) return;   // no se contesta a si mismo
        $login = (string)$sig['login'];
        // Le hablan si le mencionan o si responden a un mensaje suyo (19/12/2026: a «¿y qué sabes entonces?», dicho con «responder» y sin
        // @Sigfrid, no contestaba). Sin mención es más prudente: solo contesta lo que entienden las reglas o lo que es una pregunta; a un
        // «gracias» o un «jajaja» no les suelta ni la ayuda ni una de Chiquito.
        $mencion = sigfrid_dirigido($content, $login);
        if (!$mencion && !sigfrid_le_responden($pdo, $mid, (int)$sig['user_id'])) return;
        // Contesta en el idioma de la pregunta, no en el de la interfaz de quien pregunta (03/12/2026). Todo lo de abajo (t(), lang(),
        // el idioma que viaja con el trabajo del PC) sale ya en ese idioma; el finally lo devuelve a su sitio para el resto de la página.
        $idiomaAntes = lang_forzar(sigfrid_idioma($content, $login, lang()));
        $in = sigfrid_intencion($content, $login);
        $n = sigfrid_normaliza($content, $login);
        $ctx = sigfrid_es_continuacion($n) ? sigfrid_contexto($pdo, $mid, $login) : null;
        if (!$mencion && $in === null && !$ctx && !preg_match('/[?¿]/u', $content)) return;
        if ($ctx && $ctx['accion'] === 'reglas') {   // «¿y para crear una comunidad?» tras una duda de funcionamiento sigue siendo una duda de funcionamiento (14/11/2026),
            $in = ['accion' => 'reglas', 'periodo' => 'semana', 'previa' => (string)($ctx['previa'] ?? '')];   // aunque «comunidad» por si sola fuera la comunidad mas activa
        } elseif ($in === null) {   // memoria del hilo: «¿y este mes?» hereda la accion de la pregunta anterior; el periodo, si lo dice, es el nuevo
            if ($ctx) {
                $pe = sigfrid_periodo_explicito($n);
                $in = ['accion' => $ctx['accion'], 'periodo' => $pe ?? $ctx['periodo']];
                if ($pe !== null && !in_array($in['accion'], SIGFRID_CON_PERIODO, true)) $in = null;   // «¿y hoy?» tras el radar no significa nada: que lo decida el modelo o la ayuda
            }
        }
        $quien = $u ? '@' . $u['login'] : ($alias !== '' ? $alias : '');
        // Pregunta abierta que las reglas habian encajado en una accion (22/11/2026): con el PC a la vista la redacta el modelo, que tiene esa
        // accion y todas las demas en el paquete. Las dudas de funcionamiento (reglas) y la ayuda siguen su camino; sin PC, la accion de siempre.
        if ($in !== null && !$ctx && !in_array($in['accion'], array_merge(['ayuda', 'reglas', 'origen', 'dominio_correo'], SIGFRID_CUENTA), true) && (string)cfg('sigfrid_pc_primero', '1') === '1'
            && sigfrid_abierta($n) && sigfrid_conversar($pdo, $mid, $content, $u, $quien, $sig)) return;
        if ($in === null) {
            // El PC primero (migra-208, 22/11/2026): si el worker esta a la vista, el «un momento» sale ya y lo redacta el modelo grande, que
            // tiene todas las acciones en el paquete; el clasificador del droplet (2-4 s dentro del POST del Chat) queda para cuando no hay PC.
            if ((string)cfg('sigfrid_pc_primero', '1') === '1' && sigfrid_conversar($pdo, $mid, $content, $u, $quien, $sig)) return;
            $in = sigfrid_ia($content, $login);
            // capa 3 (migra-187): ni las reglas ni el clasificador lo encajan en una accion → lo redacta el PC con todos los datos a la vista
            // 'fuera' del clasificador tambien pasa por aqui (09/11/2026, 22:50): LFM3 se equivocaba en las dos direcciones («el comentario mas
            // reciente» → fuera), asi que la ultima palabra sobre si va de Deltha la tiene Qwen (FUERA_DE_DELTHA); sin PC, se queda la frase.
            if (($in === null || in_array($in['accion'], ['ayuda', 'fuera'], true)) && sigfrid_conversar($pdo, $mid, $content, $u, $quien, $sig)) return;
            $in = $in ?? ['accion' => 'ayuda', 'periodo' => 'semana'];
        }
        if ($in['accion'] === 'reglas') {   // como funciona Deltha (14/11/2026): primero la config, si no el PC con las reglas a la vista, si no las paginas de ayuda
            $r = sigfrid_reglas_responder($pdo, $content, $login);
            if ($r === null && ($in['previa'] ?? '') !== '') $r = sigfrid_reglas_responder($pdo, $content, $login, (string)$in['previa']);   // continuacion: con las palabras de la pregunta anterior
            $alt = $r === null ? sigfrid_intencion($content, $login, false) : null;   // «¿puedo ver el radar?»: sin regla que encaje, vale la accion de siempre
            if ($alt !== null && !in_array($alt['accion'], ['ayuda', 'reglas'], true)) $r = sigfrid_accion($pdo, $alt['accion'], $alt['periodo'], $u);
            if ($r === null && sigfrid_conversar($pdo, $mid, $content, $u, $quien, $sig)) return;
            $txt = "#$mid " . ($quien !== '' ? "$quien " : '') . ($r ?? sigfrid_reglas_fallback());
        } else {
            $txt = "#$mid " . ($quien !== '' ? "$quien " : '') . sigfrid_accion($pdo, $in['accion'], $in['periodo'], $u);
        }
        $txt = mb_substr($txt, 0, 1000);   // chat.content es VARCHAR(1000); Sigfrid no pasa por chat_max_len
        $pdo->prepare("INSERT INTO chat (user_id, alias, anon_key, reply_to, content, anuncio) VALUES (?,?,?,?,?,0)")->execute([(int)$sig['user_id'], '', null, $mid, $txt]);
        $nid = (int)$pdo->lastInsertId();
        if (function_exists('avisos_chat')) avisos_chat($pdo, $nid, (int)$sig['user_id'], $login, $txt, $mid);   // «te ha respondido Sigfrid»
    } catch (Throwable $e) { error_log('sigfrid: ' . $e->getMessage()); }
    finally { if (isset($idiomaAntes)) lang_restaurar($idiomaAntes); }
}
