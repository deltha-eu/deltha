-- migra-232 (08/12/2026): la página «Cookies y JavaScript» al día y en los diez idiomas, pedido por Ángel.
--  La página se había quedado en el inventario de octubre: siete cookies y nueve o diez archivos de JavaScript. Ahora cuenta lo que
--  hay en el código: doce cookies (se añaden ddd_ayuda, ddd_fk, ddd_av, ddd_foco y ddd_hacker), quince archivos de JavaScript
--  (menu-pc, foto, menus, columna y etiquetas, además de fuera), el segundo uso de sessionStorage (columna.js) y las tres peticiones
--  que el JavaScript hace por su cuenta (avisos, Chat y lista de la caché). Corrige además «Nunca se guarda tu dirección IP», que
--  dejó de ser cierto con el registro de IP de la migra-193: remite a Privacidad y usa su marcador {ipdays}.
--  Existía en español, inglés y turco; se crea en catalán, euskera, gallego, francés, alemán, italiano y portugués (hasta ahora
--  esos idiomas veían la española). SUSTITUYE el texto entero de las diez filas: el 08/12/2026 las tres publicadas en deltha.eu eran
--  las de las migraciones (079, 107, 231), sin retoques de admin. Generada con un guion a partir de una sola plantilla.
--  Se mantiene a mano: al añadir una cookie o un archivo de /app, actualizar esta página. Se puede ejecutar más de una vez.
SET NAMES utf8mb4;

INSERT INTO pages (slug, title, body) VALUES ('cookies', 'Cookies y JavaScript', '<h1>Cookies y JavaScript</h1>

<p>Esta página es el inventario completo de lo que {site} guarda en tu navegador y del código que ejecuta en él. No hay nada de terceros, con una excepción que solo se activa si tú quieres: el reproductor de YouTube (al final de esta página). Por lo demás, ni una cookie, ni un script, ni una tipografía que venga de fuera. Se mantiene a mano y a la vista, y puedes comprobarlo todo abriendo las herramientas de tu navegador.</p>

<h2>Cookies</h2>
<p>Doce, todas propias y ninguna para seguirte. <b>Quien no inicia sesión ni elige nada no recibe ninguna.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>Cuándo se crea</th><th>Cuánto dura</th><th>Para qué</th></tr>
<tr><td><code>ddd_s</code></td><td>al iniciar sesión</td><td>30 días, se renueva en cada visita</td><td>mantener la sesión abierta</td></tr>
<tr><td><code>ddd_k</code></td><td>al acertar la clave, mientras la web está en privado</td><td>30 días</td><td>no volver a pedirte la clave</td></tr>
<tr><td><code>ddd_skin</code></td><td>al elegir una skin sin tener cuenta</td><td>1 año</td><td>recordar la skin</td></tr>
<tr><td><code>ddd_theme</code></td><td>al elegir claro u oscuro sin tener cuenta</td><td>1 año</td><td>recordar el aspecto</td></tr>
<tr><td><code>ddd_lang</code></td><td>al elegir idioma sin tener cuenta</td><td>1 año</td><td>recordar el idioma</td></tr>
<tr><td><code>ddd_srclang</code></td><td>al filtrar las fuentes por idioma sin tener cuenta</td><td>1 año</td><td>recordar ese filtro</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>al cerrar con la × un recuadro de ayuda sin tener cuenta</td><td>1 año</td><td>no volver a enseñártelo</td></tr>
<tr><td><code>ddd_portada</code></td><td>al abrir Medios, Substacks o Canales</td><td>1 año</td><td>devolverte a la última portada que viste</td></tr>
<tr><td><code>ddd_fk</code></td><td>al abrir un tipo de fuente (medios, substacks, canales…)</td><td>1 año</td><td>abrir la lista de fuentes por el último tipo que viste</td></tr>
<tr><td><code>ddd_av</code></td><td>al cerrar con la × un aviso a la comunidad</td><td>1 año</td><td>no volver a enseñarte ese aviso</td></tr>
<tr><td><code>ddd_foco</code></td><td>al elegir el modo «Sin distracciones»</td><td>1 año</td><td>recordar esa elección en este navegador</td></tr>
<tr><td><code>ddd_hacker</code></td><td>al activar el modo hacker</td><td>1 año</td><td>recordar ese modo en este navegador</td></tr>
</table></div>
<p>Todas van marcadas <code>HttpOnly</code> (el JavaScript no puede leerlas), <code>SameSite=Lax</code> (no viajan a otros sitios) y, cuando la conexión es HTTPS, <code>Secure</code>. Con cuenta, la skin, el aspecto, el idioma, el filtro de idiomas y los recuadros de ayuda cerrados se guardan en tu perfil en vez de en cookies. Las cinco últimas de la tabla son de este navegador, tengas cuenta o no. Al salir se borra la de sesión.</p>

<h2>Lo demás que queda en tu navegador</h2>
<ul>
<li><b>Una nota de posición</b> (<code>sessionStorage</code>): al votar, guardar o comentar se apunta por dónde ibas para devolverte ahí. Se borra al usarla y caduca a los 15 segundos.</li>
<li><b>Qué desplegables tienes abiertos</b> (<code>sessionStorage</code>) al ordenar la barra lateral y los menús en tu perfil, para que sigan abiertos después de guardar. Se borra al cerrar la pestaña.</li>
<li><b>Una caché de archivos propios</b> (service worker): la hoja de estilos, los logos, los iconos y la página que se ve sin conexión. Nada de contenido: los envíos, los comentarios y las fotos se piden siempre al servidor.</li>
</ul>
<p>No se usa <code>localStorage</code> ni ninguna base de datos del navegador.</p>

<h2>JavaScript</h2>
<p>Quince archivos propios, unos 42 KB en total, servidos desde este mismo dominio. Ninguna biblioteca de terceros. <b>Sin JavaScript la web funciona entera</b>: se lee, se vota, se comenta, se envía y se cambia de idioma o de skin igual.</p>
<div class="tabla"><table>
<tr><th>Archivo</th><th>Dónde</th><th>Qué hace</th></tr>
<tr><td><code>menu-pc.js</code></td><td>en ordenador, con el menú superior</td><td>coloca el menú superior antes de pintar la página, para que no salte</td></tr>
<tr><td><code>register.js</code></td><td>todas las páginas</td><td>pone en marcha la caché de archivos propios</td></tr>
<tr><td><code>tabs.js</code></td><td>todas</td><td>encaja las pestañas de arriba cuando la pantalla es estrecha</td></tr>
<tr><td><code>scroll.js</code></td><td>todas</td><td>vota, guarda u oculta un envío sin recargar la página, y te devuelve al punto donde estabas tras votar, guardar o comentar</td></tr>
<tr><td><code>foto.js</code></td><td>todas</td><td>enseña la foto que has elegido antes de enviarla, y deja pegarla o arrastrarla en los comentarios y el Chat</td></tr>
<tr><td><code>escribir.js</code></td><td>todas</td><td>pone el cursor detrás de la cita al responder, evita que una recarga se lleve lo que estás escribiendo y refresca el Chat mientras lo tienes abierto</td></tr>
<tr><td><code>avisos.js</code></td><td>solo con la sesión iniciada</td><td>actualiza el número de la campanita cada minuto</td></tr>
<tr><td><code>video.js</code></td><td>todas</td><td>al pulsar la miniatura de un vídeo de YouTube, pone el reproductor en su sitio</td></tr>
<tr><td><code>share.js</code></td><td>todas</td><td>«compartir»: abre el menú del móvil o copia el enlace</td></tr>
<tr><td><code>menus.js</code></td><td>con el menú superior</td><td>cierra los desplegables del menú al pulsar fuera</td></tr>
<tr><td><code>fuera.js</code></td><td>solo si lo marcas en tu perfil</td><td>abre en una pestaña nueva los enlaces que salen de {site}</td></tr>
<tr><td><code>columna.js</code></td><td>en tu perfil (Aspecto)</td><td>ordenar arrastrando las cajas de la barra lateral y los menús</td></tr>
<tr><td><code>etiquetas.js</code></td><td>en Favoritos y en los envíos que has guardado</td><td>añade al cuadro la etiqueta que pulsas</td></tr>
<tr><td><code>sw.js</code></td><td>en segundo plano</td><td>guarda los archivos propios y enseña una página cuando te quedas sin conexión</td></tr>
<tr><td><code>pw.js</code></td><td>formularios con contraseña</td><td>el botón de ver la contraseña que escribes</td></tr>
</table></div>
<p>Lo que el JavaScript pide por su cuenta son tres cosas, y las tres a este mismo sitio: el número de avisos, las novedades del Chat mientras lo tienes abierto y la lista de archivos propios que guarda la caché. Nada sale de aquí.</p>

<h2>Lo que no hay</h2>
<ul>
<li>Ni Google Analytics, ni píxeles, ni botones de redes, ni anuncios, ni mapas incrustados de otros.</li>
<li>Ningún perfil publicitario, ningún dato vendido ni cedido.</li>
<li>Ninguna cookie para contar visitas: las visitas se cuentan con una huella del día, un resumen irreversible de tu conexión y tu navegador que cambia cada día y del que no se puede volver atrás; para eso no se guarda tu dirección IP. La IP solo se anota al registrarte, al iniciar sesión y al publicar, para detectar cuentas múltiples y atender requerimientos de un juzgado o de la policía, y se borra sola a los {ipdays} días. Está contado en <a href="/privacidad.php">Privacidad y contacto</a>.</li>
</ul>

<h2>Vídeos de YouTube</h2>
<p>Los vídeos de YouTube se muestran con una miniatura guardada en {site}: mientras no pulses reproducir, tu navegador no se conecta con YouTube. Al pulsar, el vídeo se carga desde <code>youtube-nocookie.com</code> y, desde ese momento, Google recibe tu dirección IP y puede guardar datos en tu navegador según su propia política de privacidad. Es el único contenido de terceros del sitio y solo se carga si tú lo pides. Sin JavaScript, el enlace abre el vídeo en YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.ca', 'Cookies i JavaScript', '<h1>Cookies i JavaScript</h1>

<p>Aquesta pàgina és l’inventari complet del que {site} desa al teu navegador i del codi que hi executa. No hi ha res de tercers, amb una excepció que només s’activa si tu vols: el reproductor de YouTube (al final d’aquesta pàgina). Per la resta, ni una cookie, ni un script, ni una tipografia que vingui de fora. Es manté a mà i a la vista, i ho pots comprovar tot obrint les eines del teu navegador.</p>

<h2>Cookies</h2>
<p>Dotze, totes pròpies i cap per seguir-te. <b>Qui no inicia sessió ni tria res no en rep cap.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>Quan es crea</th><th>Quant dura</th><th>Per a què</th></tr>
<tr><td><code>ddd_s</code></td><td>en iniciar sessió</td><td>30 dies, es renova a cada visita</td><td>mantenir la sessió oberta</td></tr>
<tr><td><code>ddd_k</code></td><td>en encertar la clau, mentre el web és privat</td><td>30 dies</td><td>no tornar-te a demanar la clau</td></tr>
<tr><td><code>ddd_skin</code></td><td>en triar una skin sense tenir compte</td><td>1 any</td><td>recordar la skin</td></tr>
<tr><td><code>ddd_theme</code></td><td>en triar clar o fosc sense tenir compte</td><td>1 any</td><td>recordar l’aspecte</td></tr>
<tr><td><code>ddd_lang</code></td><td>en triar idioma sense tenir compte</td><td>1 any</td><td>recordar l’idioma</td></tr>
<tr><td><code>ddd_srclang</code></td><td>en filtrar les fonts per idioma sense tenir compte</td><td>1 any</td><td>recordar aquest filtre</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>en tancar amb la × un requadre d’ajuda sense tenir compte</td><td>1 any</td><td>no tornar-te’l a ensenyar</td></tr>
<tr><td><code>ddd_portada</code></td><td>en obrir Mitjans, Substacks o Canals</td><td>1 any</td><td>tornar-te a l’última portada que vas veure</td></tr>
<tr><td><code>ddd_fk</code></td><td>en obrir un tipus de font (mitjans, substacks, canals…)</td><td>1 any</td><td>obrir la llista de fonts pel darrer tipus que vas veure</td></tr>
<tr><td><code>ddd_av</code></td><td>en tancar amb la × un avís a la comunitat</td><td>1 any</td><td>no tornar-te a ensenyar aquest avís</td></tr>
<tr><td><code>ddd_foco</code></td><td>en triar el mode «Sense distraccions»</td><td>1 any</td><td>recordar aquesta tria en aquest navegador</td></tr>
<tr><td><code>ddd_hacker</code></td><td>en activar el mode hacker</td><td>1 any</td><td>recordar aquest mode en aquest navegador</td></tr>
</table></div>
<p>Totes van marcades <code>HttpOnly</code> (el JavaScript no les pot llegir), <code>SameSite=Lax</code> (no viatgen a altres llocs) i, quan la connexió és HTTPS, <code>Secure</code>. Amb compte, la skin, l’aspecte, l’idioma, el filtre d’idiomes i els requadres d’ajuda tancats es desen al teu perfil en lloc de fer-ho en cookies. Les cinc últimes de la taula són d’aquest navegador, tinguis compte o no. En sortir s’esborra la de sessió.</p>

<h2>La resta que queda al teu navegador</h2>
<ul>
<li><b>Una nota de posició</b> (<code>sessionStorage</code>): en votar, desar o comentar s’apunta per on anaves per tornar-t’hi. S’esborra en fer-la servir i caduca al cap de 15 segons.</li>
<li><b>Quins desplegables tens oberts</b> (<code>sessionStorage</code>) quan ordenes la barra lateral i els menús al teu perfil, perquè continuïn oberts després de desar. S’esborra en tancar la pestanya.</li>
<li><b>Una memòria cau de fitxers propis</b> (service worker): el full d’estils, els logotips, les icones i la pàgina que es veu sense connexió. Res de contingut: els enviaments, els comentaris i les fotos es demanen sempre al servidor.</li>
</ul>
<p>No es fa servir <code>localStorage</code> ni cap base de dades del navegador.</p>

<h2>JavaScript</h2>
<p>Quinze fitxers propis, uns 42 KB en total, servits des d’aquest mateix domini. Cap biblioteca de tercers. <b>Sense JavaScript el web funciona sencer</b>: es llegeix, es vota, es comenta, s’envia i es canvia d’idioma o de skin igualment.</p>
<div class="tabla"><table>
<tr><th>Fitxer</th><th>On</th><th>Què fa</th></tr>
<tr><td><code>menu-pc.js</code></td><td>en ordinador, amb el menú superior</td><td>col·loca el menú superior abans de pintar la pàgina, perquè no salti</td></tr>
<tr><td><code>register.js</code></td><td>totes les pàgines</td><td>posa en marxa la memòria cau de fitxers propis</td></tr>
<tr><td><code>tabs.js</code></td><td>totes</td><td>encaixa les pestanyes de dalt quan la pantalla és estreta</td></tr>
<tr><td><code>scroll.js</code></td><td>totes</td><td>vota, desa o amaga un enviament sense recarregar la pàgina, i et torna al punt on eres després de votar, desar o comentar</td></tr>
<tr><td><code>foto.js</code></td><td>totes</td><td>ensenya la foto que has triat abans d’enviar-la, i deixa enganxar-la o arrossegar-la als comentaris i al Chat</td></tr>
<tr><td><code>escribir.js</code></td><td>totes</td><td>posa el cursor darrere de la cita en respondre, evita que una recàrrega s’endugui el que estàs escrivint i refresca el Chat mentre el tens obert</td></tr>
<tr><td><code>avisos.js</code></td><td>només amb la sessió iniciada</td><td>actualitza el número de la campaneta cada minut</td></tr>
<tr><td><code>video.js</code></td><td>totes</td><td>en prémer la miniatura d’un vídeo de YouTube, posa el reproductor al seu lloc</td></tr>
<tr><td><code>share.js</code></td><td>totes</td><td>«compartir»: obre el menú del mòbil o copia l’enllaç</td></tr>
<tr><td><code>menus.js</code></td><td>amb el menú superior</td><td>tanca els desplegables del menú en prémer a fora</td></tr>
<tr><td><code>fuera.js</code></td><td>només si ho marques al teu perfil</td><td>obre en una pestanya nova els enllaços que surten de {site}</td></tr>
<tr><td><code>columna.js</code></td><td>al teu perfil (Aspecte)</td><td>ordenar arrossegant les caixes de la barra lateral i els menús</td></tr>
<tr><td><code>etiquetas.js</code></td><td>a Favorits i als enviaments que has desat</td><td>afegeix al quadre l’etiqueta que prems</td></tr>
<tr><td><code>sw.js</code></td><td>en segon pla</td><td>desa els fitxers propis i ensenya una pàgina quan et quedes sense connexió</td></tr>
<tr><td><code>pw.js</code></td><td>formularis amb contrasenya</td><td>el botó de veure la contrasenya que escrius</td></tr>
</table></div>
<p>El que el JavaScript demana pel seu compte són tres coses, i totes tres a aquest mateix lloc: el nombre d’avisos, les novetats del Chat mentre el tens obert i la llista de fitxers propis que desa la memòria cau. Res no surt d’aquí.</p>

<h2>El que no hi ha</h2>
<ul>
<li>Ni Google Analytics, ni píxels, ni botons de xarxes, ni anuncis, ni mapes incrustats d’altres.</li>
<li>Cap perfil publicitari, cap dada venuda ni cedida.</li>
<li>Cap cookie per comptar visites: les visites es compten amb una empremta del dia, un resum irreversible de la teva connexió i el teu navegador que canvia cada dia i del qual no es pot tornar enrere; per a això no es desa la teva adreça IP. La IP només s’anota en registrar-te, en iniciar sessió i en publicar, per detectar comptes múltiples i atendre requeriments d’un jutjat o de la policia, i s’esborra sola al cap de {ipdays} dies. Està explicat a <a href="/privacidad.php">Privacitat i contacte</a>.</li>
</ul>

<h2>Vídeos de YouTube</h2>
<p>Els vídeos de YouTube es mostren amb una miniatura desada a {site}: mentre no premis reproduir, el teu navegador no es connecta amb YouTube. En prémer, el vídeo es carrega des de <code>youtube-nocookie.com</code> i, des d’aquell moment, Google rep la teva adreça IP i pot desar dades al teu navegador segons la seva pròpia política de privadesa. És l’únic contingut de tercers del lloc i només es carrega si tu ho demanes. Sense JavaScript, l’enllaç obre el vídeo a YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.eu', 'Cookieak eta JavaScript', '<h1>Cookieak eta JavaScript</h1>

<p>Orri hau {site} guneak zure nabigatzailean gordetzen duenaren eta bertan exekutatzen duen kodearen inbentario osoa da. Ez dago hirugarrenen ezer, zuk nahi baduzu bakarrik aktibatzen den salbuespen batekin: YouTubeko erreproduzigailua (orri honen amaieran). Gainerakoan, ez cookie bat, ez script bat, ez kanpotik datorren tipografia bat. Eskuz eta agerian mantentzen da, eta dena egiazta dezakezu zure nabigatzailearen tresnak irekita.</p>

<h2>Cookieak</h2>
<p>Hamabi, denak geureak eta bat ere ez zu jarraitzeko. <b>Saiorik hasten ez duenak eta ezer aukeratzen ez duenak ez du bat ere jasotzen.</b></p>
<div class="tabla"><table>
<tr><th>Cookiea</th><th>Noiz sortzen den</th><th>Zenbat irauten duen</th><th>Zertarako</th></tr>
<tr><td><code>ddd_s</code></td><td>saioa hastean</td><td>30 egun, bisita bakoitzean berritzen da</td><td>saioa irekita mantentzea</td></tr>
<tr><td><code>ddd_k</code></td><td>gakoa asmatzean, webgunea pribatuan dagoen bitartean</td><td>30 egun</td><td>gakoa berriro ez eskatzea</td></tr>
<tr><td><code>ddd_skin</code></td><td>konturik gabe skin bat aukeratzean</td><td>urtebete</td><td>skina gogoratzea</td></tr>
<tr><td><code>ddd_theme</code></td><td>konturik gabe argia edo iluna aukeratzean</td><td>urtebete</td><td>itxura gogoratzea</td></tr>
<tr><td><code>ddd_lang</code></td><td>konturik gabe hizkuntza aukeratzean</td><td>urtebete</td><td>hizkuntza gogoratzea</td></tr>
<tr><td><code>ddd_srclang</code></td><td>konturik gabe iturriak hizkuntzaren arabera iragaztean</td><td>urtebete</td><td>iragazki hori gogoratzea</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>konturik gabe laguntza-koadro bat ×-rekin ixtean</td><td>urtebete</td><td>berriro ez erakustea</td></tr>
<tr><td><code>ddd_portada</code></td><td>Hedabideak, Substackak edo Kanalak irekitzean</td><td>urtebete</td><td>ikusi zenuen azken azalera itzultzea</td></tr>
<tr><td><code>ddd_fk</code></td><td>iturri mota bat irekitzean (hedabideak, substackak, kanalak…)</td><td>urtebete</td><td>iturrien zerrenda ikusi zenuen azken motarekin irekitzea</td></tr>
<tr><td><code>ddd_av</code></td><td>komunitatearentzako ohar bat ×-rekin ixtean</td><td>urtebete</td><td>ohar hori berriro ez erakustea</td></tr>
<tr><td><code>ddd_foco</code></td><td>«Distrakziorik gabe» modua aukeratzean</td><td>urtebete</td><td>aukera hori nabigatzaile honetan gogoratzea</td></tr>
<tr><td><code>ddd_hacker</code></td><td>hacker modua aktibatzean</td><td>urtebete</td><td>modu hori nabigatzaile honetan gogoratzea</td></tr>
</table></div>
<p>Guztiak <code>HttpOnly</code> (JavaScriptek ezin ditu irakurri), <code>SameSite=Lax</code> (ez dira beste gune batzuetara joaten) eta, konexioa HTTPS denean, <code>Secure</code> gisa markatuta daude. Kontuarekin, skina, itxura, hizkuntza, hizkuntza-iragazkia eta itxitako laguntza-koadroak zure profilean gordetzen dira, ez cookieetan. Taulako azken bostak nabigatzaile honenak dira, kontua izan ala ez. Irtetean saioarena ezabatzen da.</p>

<h2>Zure nabigatzailean geratzen den gainerakoa</h2>
<ul>
<li><b>Kokapen-ohar bat</b> (<code>sessionStorage</code>): bozkatzean, gordetzean edo iruzkintzean, non zinen apuntatzen da hara itzultzeko. Erabiltzean ezabatzen da eta 15 segundora iraungitzen da.</li>
<li><b>Zein zabalgarri dituzun irekita</b> (<code>sessionStorage</code>) zure profilean alboko barra eta menuak ordenatzean, gorde ondoren irekita jarrai dezaten. Fitxa ixtean ezabatzen da.</li>
<li><b>Geure fitxategien cache bat</b> (service worker): estilo-orria, logoak, ikonoak eta konexiorik gabe ikusten den orria. Edukirik ez: bidalketak, iruzkinak eta argazkiak beti zerbitzariari eskatzen zaizkio.</li>
</ul>
<p>Ez da <code>localStorage</code> erabiltzen, ezta nabigatzailearen datu-baserik ere.</p>

<h2>JavaScript</h2>
<p>Hamabost fitxategi geure, 42 KB inguru guztira, domeinu honetatik bertatik zerbitzatuak. Hirugarrenen liburutegirik ez. <b>JavaScript gabe webguneak osorik funtzionatzen du</b>: berdin irakurtzen, bozkatzen, iruzkintzen, bidaltzen eta hizkuntza edo skina aldatzen da.</p>
<div class="tabla"><table>
<tr><th>Fitxategia</th><th>Non</th><th>Zer egiten duen</th></tr>
<tr><td><code>menu-pc.js</code></td><td>ordenagailuan, goiko menuarekin</td><td>goiko menua bere lekuan jartzen du orria marraztu aurretik, jauzirik egin ez dezan</td></tr>
<tr><td><code>register.js</code></td><td>orri guztietan</td><td>geure fitxategien cachea abiarazten du</td></tr>
<tr><td><code>tabs.js</code></td><td>guztietan</td><td>goiko fitxak egokitzen ditu pantaila estua denean</td></tr>
<tr><td><code>scroll.js</code></td><td>guztietan</td><td>bidalketa bat bozkatu, gorde edo ezkutatzen du orria berriro kargatu gabe, eta bozkatu, gorde edo iruzkindu ondoren zeunden lekura itzultzen zaitu</td></tr>
<tr><td><code>foto.js</code></td><td>guztietan</td><td>aukeratu duzun argazkia erakusten du bidali aurretik, eta iruzkinetan eta Chatean itsasten edo arrastatzen uzten du</td></tr>
<tr><td><code>escribir.js</code></td><td>guztietan</td><td>erantzutean kurtsorea aipuaren atzean jartzen du, birkargatze batek idazten ari zarena eraman ez dezan eragozten du eta Chata freskatzen du irekita duzun bitartean</td></tr>
<tr><td><code>avisos.js</code></td><td>saioa hasita dagoenean bakarrik</td><td>kanpaiaren zenbakia minuturo eguneratzen du</td></tr>
<tr><td><code>video.js</code></td><td>guztietan</td><td>YouTubeko bideo baten miniatura sakatzean, erreproduzigailua bere lekuan jartzen du</td></tr>
<tr><td><code>share.js</code></td><td>guztietan</td><td>«partekatu»: mugikorraren menua irekitzen du edo esteka kopiatzen du</td></tr>
<tr><td><code>menus.js</code></td><td>goiko menuarekin</td><td>menuaren zabalgarriak ixten ditu kanpoan sakatzean</td></tr>
<tr><td><code>fuera.js</code></td><td>zure profilean markatzen baduzu bakarrik</td><td>{site} gunetik kanpora doazen estekak fitxa berri batean irekitzen ditu</td></tr>
<tr><td><code>columna.js</code></td><td>zure profilean (Itxura)</td><td>alboko barraren kutxak eta menuak arrastatuz ordenatzea</td></tr>
<tr><td><code>etiquetas.js</code></td><td>Gogokoak atalean eta gorde dituzun bidalketetan</td><td>sakatzen duzun etiketa koadroan gehitzen du</td></tr>
<tr><td><code>sw.js</code></td><td>atzeko planoan</td><td>geure fitxategiak gordetzen ditu eta orri bat erakusten du konexiorik gabe geratzen zarenean</td></tr>
<tr><td><code>pw.js</code></td><td>pasahitza duten formularioetan</td><td>idazten duzun pasahitza ikusteko botoia</td></tr>
</table></div>
<p>JavaScriptek bere kabuz hiru gauza eskatzen ditu, eta hirurak gune honi berari: oharren kopurua, Chateko berritasunak irekita duzun bitartean eta cacheak gordetzen dituen geure fitxategien zerrenda. Hemendik ez da ezer ateratzen.</p>

<h2>Ez dagoena</h2>
<ul>
<li>Ez Google Analytics, ez pixelik, ez sare sozialetako botoirik, ez iragarkirik, ez besteren mapa txertaturik.</li>
<li>Publizitate-profilik ez, saldutako edo lagatako daturik ez.</li>
<li>Bisitak zenbatzeko cookierik ez: bisitak eguneko aztarna batekin zenbatzen dira, zure konexioaren eta nabigatzailearen laburpen itzulezin bat, egunero aldatzen dena eta atzera egiterik ez duena; horretarako ez da zure IP helbidea gordetzen. IPa erregistratzean, saioa hastean eta argitaratzean bakarrik apuntatzen da, kontu anizkoitzak antzemateko eta epaitegi baten edo poliziaren errekerimenduei erantzuteko, eta bere kabuz ezabatzen da {ipdays} egunera. <a href="/privacidad.php">Pribatutasuna eta harremana</a> orrian azalduta dago.</li>
</ul>

<h2>YouTubeko bideoak</h2>
<p>YouTubeko bideoak {site} gunean gordetako miniatura batekin erakusten dira: erreproduzitu sakatu arte, zure nabigatzailea ez da YouTuberekin konektatzen. Sakatzean, bideoa <code>youtube-nocookie.com</code> helbidetik kargatzen da eta, une horretatik aurrera, Googlek zure IP helbidea jasotzen du eta datuak gorde ditzake zure nabigatzailean, bere pribatutasun-politikaren arabera. Guneko hirugarrenen eduki bakarra da eta zuk eskatzen baduzu bakarrik kargatzen da. JavaScript gabe, estekak bideoa YouTuben irekitzen du.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.gl', 'Cookies e JavaScript', '<h1>Cookies e JavaScript</h1>

<p>Esta páxina é o inventario completo do que {site} garda no teu navegador e do código que executa nel. Non hai nada de terceiros, cunha excepción que só se activa se ti queres: o reprodutor de YouTube (ao final desta páxina). Polo demais, nin unha cookie, nin un script, nin unha tipografía que veña de fóra. Mantense á man e á vista, e podes comprobalo todo abrindo as ferramentas do teu navegador.</p>

<h2>Cookies</h2>
<p>Doce, todas propias e ningunha para seguirte. <b>Quen non inicia sesión nin escolle nada non recibe ningunha.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>Cando se crea</th><th>Canto dura</th><th>Para que</th></tr>
<tr><td><code>ddd_s</code></td><td>ao iniciar sesión</td><td>30 días, renóvase en cada visita</td><td>manter a sesión aberta</td></tr>
<tr><td><code>ddd_k</code></td><td>ao acertar a clave, mentres a web está en privado</td><td>30 días</td><td>non volver pedirche a clave</td></tr>
<tr><td><code>ddd_skin</code></td><td>ao escoller unha skin sen ter conta</td><td>1 ano</td><td>lembrar a skin</td></tr>
<tr><td><code>ddd_theme</code></td><td>ao escoller claro ou escuro sen ter conta</td><td>1 ano</td><td>lembrar o aspecto</td></tr>
<tr><td><code>ddd_lang</code></td><td>ao escoller idioma sen ter conta</td><td>1 ano</td><td>lembrar o idioma</td></tr>
<tr><td><code>ddd_srclang</code></td><td>ao filtrar as fontes por idioma sen ter conta</td><td>1 ano</td><td>lembrar ese filtro</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>ao pechar coa × un recadro de axuda sen ter conta</td><td>1 ano</td><td>non volver amosarcho</td></tr>
<tr><td><code>ddd_portada</code></td><td>ao abrir Medios, Substacks ou Canles</td><td>1 ano</td><td>devolverte á última portada que viches</td></tr>
<tr><td><code>ddd_fk</code></td><td>ao abrir un tipo de fonte (medios, substacks, canles…)</td><td>1 ano</td><td>abrir a lista de fontes polo último tipo que viches</td></tr>
<tr><td><code>ddd_av</code></td><td>ao pechar coa × un aviso á comunidade</td><td>1 ano</td><td>non volver amosarche ese aviso</td></tr>
<tr><td><code>ddd_foco</code></td><td>ao escoller o modo «Sen distraccións»</td><td>1 ano</td><td>lembrar esa escolla neste navegador</td></tr>
<tr><td><code>ddd_hacker</code></td><td>ao activar o modo hacker</td><td>1 ano</td><td>lembrar ese modo neste navegador</td></tr>
</table></div>
<p>Todas van marcadas <code>HttpOnly</code> (o JavaScript non pode lelas), <code>SameSite=Lax</code> (non viaxan a outros sitios) e, cando a conexión é HTTPS, <code>Secure</code>. Con conta, a skin, o aspecto, o idioma, o filtro de idiomas e os recadros de axuda pechados gárdanse no teu perfil en vez de en cookies. As cinco últimas da táboa son deste navegador, teñas conta ou non. Ao saír bórrase a de sesión.</p>

<h2>O demais que queda no teu navegador</h2>
<ul>
<li><b>Unha nota de posición</b> (<code>sessionStorage</code>): ao votar, gardar ou comentar apúntase por onde ías para devolverte alí. Bórrase ao usala e caduca aos 15 segundos.</li>
<li><b>Que despregables tes abertos</b> (<code>sessionStorage</code>) ao ordenar a barra lateral e os menús no teu perfil, para que sigan abertos despois de gardar. Bórrase ao pechar a lapela.</li>
<li><b>Unha caché de ficheiros propios</b> (service worker): a folla de estilos, os logos, as iconas e a páxina que se ve sen conexión. Nada de contido: os envíos, os comentarios e as fotos pídense sempre ao servidor.</li>
</ul>
<p>Non se usa <code>localStorage</code> nin ningunha base de datos do navegador.</p>

<h2>JavaScript</h2>
<p>Quince ficheiros propios, uns 42 KB en total, servidos desde este mesmo dominio. Ningunha biblioteca de terceiros. <b>Sen JavaScript a web funciona enteira</b>: lese, vótase, coméntase, envíase e cámbiase de idioma ou de skin igual.</p>
<div class="tabla"><table>
<tr><th>Ficheiro</th><th>Onde</th><th>Que fai</th></tr>
<tr><td><code>menu-pc.js</code></td><td>en ordenador, co menú superior</td><td>coloca o menú superior antes de pintar a páxina, para que non salte</td></tr>
<tr><td><code>register.js</code></td><td>todas as páxinas</td><td>pon en marcha a caché de ficheiros propios</td></tr>
<tr><td><code>tabs.js</code></td><td>todas</td><td>encaixa as lapelas de arriba cando a pantalla é estreita</td></tr>
<tr><td><code>scroll.js</code></td><td>todas</td><td>vota, garda ou oculta un envío sen recargar a páxina, e devólvete ao punto onde estabas despois de votar, gardar ou comentar</td></tr>
<tr><td><code>foto.js</code></td><td>todas</td><td>amosa a foto que escolliches antes de enviala, e deixa pegala ou arrastrala nos comentarios e no Chat</td></tr>
<tr><td><code>escribir.js</code></td><td>todas</td><td>pon o cursor detrás da cita ao responder, evita que unha recarga leve o que estás a escribir e refresca o Chat mentres o tes aberto</td></tr>
<tr><td><code>avisos.js</code></td><td>só coa sesión iniciada</td><td>actualiza o número da campaíña cada minuto</td></tr>
<tr><td><code>video.js</code></td><td>todas</td><td>ao premer a miniatura dun vídeo de YouTube, pon o reprodutor no seu sitio</td></tr>
<tr><td><code>share.js</code></td><td>todas</td><td>«compartir»: abre o menú do móbil ou copia a ligazón</td></tr>
<tr><td><code>menus.js</code></td><td>co menú superior</td><td>pecha os despregables do menú ao premer fóra</td></tr>
<tr><td><code>fuera.js</code></td><td>só se o marcas no teu perfil</td><td>abre nunha lapela nova as ligazóns que saen de {site}</td></tr>
<tr><td><code>columna.js</code></td><td>no teu perfil (Aspecto)</td><td>ordenar arrastrando as caixas da barra lateral e os menús</td></tr>
<tr><td><code>etiquetas.js</code></td><td>en Favoritos e nos envíos que gardaches</td><td>engade ao cadro a etiqueta que premes</td></tr>
<tr><td><code>sw.js</code></td><td>en segundo plano</td><td>garda os ficheiros propios e amosa unha páxina cando quedas sen conexión</td></tr>
<tr><td><code>pw.js</code></td><td>formularios con contrasinal</td><td>o botón de ver o contrasinal que escribes</td></tr>
</table></div>
<p>O que o JavaScript pide pola súa conta son tres cousas, e as tres a este mesmo sitio: o número de avisos, as novidades do Chat mentres o tes aberto e a lista de ficheiros propios que garda a caché. Nada sae de aquí.</p>

<h2>O que non hai</h2>
<ul>
<li>Nin Google Analytics, nin píxeles, nin botóns de redes, nin anuncios, nin mapas incrustados doutros.</li>
<li>Ningún perfil publicitario, ningún dato vendido nin cedido.</li>
<li>Ningunha cookie para contar visitas: as visitas cóntanse cunha pegada do día, un resumo irreversible da túa conexión e do teu navegador que cambia cada día e do que non se pode volver atrás; para iso non se garda o teu enderezo IP. A IP só se anota ao rexistrarte, ao iniciar sesión e ao publicar, para detectar contas múltiples e atender requirimentos dun xulgado ou da policía, e bórrase soa aos {ipdays} días. Está contado en <a href="/privacidad.php">Privacidade e contacto</a>.</li>
</ul>

<h2>Vídeos de YouTube</h2>
<p>Os vídeos de YouTube amósanse cunha miniatura gardada en {site}: mentres non premas reproducir, o teu navegador non se conecta con YouTube. Ao premer, o vídeo cárgase desde <code>youtube-nocookie.com</code> e, desde ese momento, Google recibe o teu enderezo IP e pode gardar datos no teu navegador segundo a súa propia política de privacidade. É o único contido de terceiros do sitio e só se carga se ti o pides. Sen JavaScript, a ligazón abre o vídeo en YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.en', 'Cookies and JavaScript', '<h1>Cookies and JavaScript</h1>

<p>This page is the full inventory of what {site} stores in your browser and of the code it runs there. Nothing comes from anyone else, with one exception that only switches on if you want it to: the YouTube player (at the end of this page). Otherwise, not a cookie, not a script, not a typeface. It is kept by hand and in the open, and you can check all of it with your browser''s developer tools.</p>

<h2>Cookies</h2>
<p>Twelve, all our own and none of them for tracking you. <b>If you neither log in nor choose anything, you get none at all.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>When it is set</th><th>How long it lasts</th><th>What for</th></tr>
<tr><td><code>ddd_s</code></td><td>when you log in</td><td>30 days, renewed on every visit</td><td>keeping you logged in</td></tr>
<tr><td><code>ddd_k</code></td><td>when you enter the key, while the site is private</td><td>30 days</td><td>not asking you for the key again</td></tr>
<tr><td><code>ddd_skin</code></td><td>when you pick a skin without an account</td><td>1 year</td><td>remembering the skin</td></tr>
<tr><td><code>ddd_theme</code></td><td>when you pick light or dark without an account</td><td>1 year</td><td>remembering the theme</td></tr>
<tr><td><code>ddd_lang</code></td><td>when you pick a language without an account</td><td>1 year</td><td>remembering the language</td></tr>
<tr><td><code>ddd_srclang</code></td><td>when you filter sources by language without an account</td><td>1 year</td><td>remembering that filter</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>when you close a help box with the × without an account</td><td>1 year</td><td>not showing it to you again</td></tr>
<tr><td><code>ddd_portada</code></td><td>when you open Media, Substacks or Channels</td><td>1 year</td><td>taking you back to the front page you last read</td></tr>
<tr><td><code>ddd_fk</code></td><td>when you open a kind of source (media, substacks, channels…)</td><td>1 year</td><td>opening the list of sources on the kind you last viewed</td></tr>
<tr><td><code>ddd_av</code></td><td>when you close a community notice with the ×</td><td>1 year</td><td>not showing you that notice again</td></tr>
<tr><td><code>ddd_foco</code></td><td>when you choose «Distraction-free» mode</td><td>1 year</td><td>remembering that choice in this browser</td></tr>
<tr><td><code>ddd_hacker</code></td><td>when you switch on hacker mode</td><td>1 year</td><td>remembering that mode in this browser</td></tr>
</table></div>
<p>All of them are marked <code>HttpOnly</code> (JavaScript cannot read them), <code>SameSite=Lax</code> (they never travel to other sites) and, over HTTPS, <code>Secure</code>. With an account, the skin, the theme, the language, the language filter and the help boxes you have closed live in your profile instead of in cookies. The last five in the table belong to this browser, whether you have an account or not. Logging out deletes the session one.</p>

<h2>What else stays in your browser</h2>
<ul>
<li><b>A scroll note</b> (<code>sessionStorage</code>): when you vote, save or comment, where you were is written down so you can be put back there. It is deleted as soon as it is used and expires after 15 seconds.</li>
<li><b>Which drop-downs you have open</b> (<code>sessionStorage</code>) while you reorder the sidebar and the menus in your profile, so that they stay open after you save. It is deleted when you close the tab.</li>
<li><b>A cache of our own files</b> (service worker): the stylesheet, the logos, the icons and the offline page. No content: posts, comments and photos are always requested from the server.</li>
</ul>
<p>No <code>localStorage</code> and no browser databases.</p>

<h2>JavaScript</h2>
<p>Fifteen files of our own, about 42 KB altogether, served from this domain. No third-party libraries. <b>Without JavaScript the site works in full</b>: you can read, vote, comment, post and change language or skin just the same.</p>
<div class="tabla"><table>
<tr><th>File</th><th>Where</th><th>What it does</th></tr>
<tr><td><code>menu-pc.js</code></td><td>on a computer, with the top menu</td><td>sets the top menu in place before the page is drawn, so that it does not jump</td></tr>
<tr><td><code>register.js</code></td><td>every page</td><td>starts the cache of our own files</td></tr>
<tr><td><code>tabs.js</code></td><td>every page</td><td>fits the top tabs on narrow screens</td></tr>
<tr><td><code>scroll.js</code></td><td>every page</td><td>votes, saves or hides a post without reloading the page, and puts you back where you were after voting, saving or commenting</td></tr>
<tr><td><code>foto.js</code></td><td>every page</td><td>shows the photo you have picked before you send it, and lets you paste or drag one into comments and the Chat</td></tr>
<tr><td><code>escribir.js</code></td><td>every page</td><td>puts the cursor after the quote when you reply, keeps a reload from wiping what you are writing and refreshes the Chat while you have it open</td></tr>
<tr><td><code>avisos.js</code></td><td>only when logged in</td><td>updates the number on the bell once a minute</td></tr>
<tr><td><code>video.js</code></td><td>every page</td><td>when you press the thumbnail of a YouTube video, puts the player in its place</td></tr>
<tr><td><code>share.js</code></td><td>every page</td><td>«share»: opens the phone''s menu or copies the link</td></tr>
<tr><td><code>menus.js</code></td><td>with the top menu</td><td>closes the menu''s drop-downs when you click outside them</td></tr>
<tr><td><code>fuera.js</code></td><td>only if you tick it in your profile</td><td>opens links that leave {site} in a new tab</td></tr>
<tr><td><code>columna.js</code></td><td>in your profile (Appearance)</td><td>reordering the sidebar boxes and the menus by dragging</td></tr>
<tr><td><code>etiquetas.js</code></td><td>in Favourites and on posts you have saved</td><td>adds the tag you click to the box</td></tr>
<tr><td><code>sw.js</code></td><td>in the background</td><td>keeps our own files and shows a page when you go offline</td></tr>
<tr><td><code>pw.js</code></td><td>forms with a password</td><td>the button that shows the password you are typing</td></tr>
</table></div>
<p>JavaScript asks for three things on its own, all three from this very site: the number of notifications, what is new in the Chat while you have it open, and the list of our own files that the cache keeps. Nothing leaves here.</p>

<h2>What there isn''t</h2>
<ul>
<li>No Google Analytics, no pixels, no social buttons, no ads, no embedded maps from anyone else.</li>
<li>No advertising profile, no data sold or handed over.</li>
<li>No cookie for counting visits: they are counted with a fingerprint of the day, an irreversible summary of your connection and your browser that changes daily and cannot be traced back; your IP address is not stored for that. The IP is only noted when you sign up, log in and post, to detect multiple accounts and to answer formal requests from a court or the police, and it is deleted automatically after {ipdays} days. It is explained in <a href="/privacidad.php">Privacy and contact</a>.</li>
</ul>

<h2>YouTube videos</h2>
<p>YouTube videos are shown with a thumbnail stored on {site}: until you press play, your browser does not connect to YouTube. When you press it, the video loads from <code>youtube-nocookie.com</code> and, from that moment, Google receives your IP address and may store data in your browser under its own privacy policy. It is the only third-party content on the site and it loads only if you ask for it. Without JavaScript, the link opens the video on YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.fr', 'Cookies et JavaScript', '<h1>Cookies et JavaScript</h1>

<p>Cette page est l’inventaire complet de ce que {site} conserve dans votre navigateur et du code qu’il y exécute. Rien ne vient de tiers, à une exception près, qui ne s’active que si vous le voulez : le lecteur YouTube (à la fin de cette page). Pour le reste, pas un cookie, pas un script, pas une police qui vienne d’ailleurs. Elle est tenue à la main et au grand jour, et vous pouvez tout vérifier en ouvrant les outils de votre navigateur.</p>

<h2>Cookies</h2>
<p>Douze, tous à nous et aucun pour vous suivre. <b>Qui ne se connecte pas et ne choisit rien n’en reçoit aucun.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>Quand il est créé</th><th>Combien de temps il dure</th><th>À quoi il sert</th></tr>
<tr><td><code>ddd_s</code></td><td>à la connexion</td><td>30 jours, renouvelé à chaque visite</td><td>garder la session ouverte</td></tr>
<tr><td><code>ddd_k</code></td><td>quand vous saisissez la bonne clé, tant que le site est privé</td><td>30 jours</td><td>ne pas vous redemander la clé</td></tr>
<tr><td><code>ddd_skin</code></td><td>quand vous choisissez un skin sans avoir de compte</td><td>1 an</td><td>se souvenir du skin</td></tr>
<tr><td><code>ddd_theme</code></td><td>quand vous choisissez clair ou sombre sans avoir de compte</td><td>1 an</td><td>se souvenir de l’apparence</td></tr>
<tr><td><code>ddd_lang</code></td><td>quand vous choisissez une langue sans avoir de compte</td><td>1 an</td><td>se souvenir de la langue</td></tr>
<tr><td><code>ddd_srclang</code></td><td>quand vous filtrez les sources par langue sans avoir de compte</td><td>1 an</td><td>se souvenir de ce filtre</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>quand vous fermez un encadré d’aide avec la × sans avoir de compte</td><td>1 an</td><td>ne plus vous le montrer</td></tr>
<tr><td><code>ddd_portada</code></td><td>quand vous ouvrez Médias, Substacks ou Chaînes</td><td>1 an</td><td>vous ramener à la dernière une que vous avez vue</td></tr>
<tr><td><code>ddd_fk</code></td><td>quand vous ouvrez un type de source (médias, substacks, chaînes…)</td><td>1 an</td><td>ouvrir la liste des sources sur le dernier type consulté</td></tr>
<tr><td><code>ddd_av</code></td><td>quand vous fermez un avis à la communauté avec la ×</td><td>1 an</td><td>ne plus vous montrer cet avis</td></tr>
<tr><td><code>ddd_foco</code></td><td>quand vous choisissez le mode « Sans distractions »</td><td>1 an</td><td>se souvenir de ce choix dans ce navigateur</td></tr>
<tr><td><code>ddd_hacker</code></td><td>quand vous activez le mode hacker</td><td>1 an</td><td>se souvenir de ce mode dans ce navigateur</td></tr>
</table></div>
<p>Tous sont marqués <code>HttpOnly</code> (le JavaScript ne peut pas les lire), <code>SameSite=Lax</code> (ils ne voyagent pas vers d’autres sites) et, quand la connexion est en HTTPS, <code>Secure</code>. Avec un compte, le skin, l’apparence, la langue, le filtre de langues et les encadrés d’aide fermés sont enregistrés dans votre profil et non dans des cookies. Les cinq derniers du tableau appartiennent à ce navigateur, que vous ayez un compte ou non. À la déconnexion, celui de session est supprimé.</p>

<h2>Ce qui reste d’autre dans votre navigateur</h2>
<ul>
<li><b>Une note de position</b> (<code>sessionStorage</code>) : quand vous votez, enregistrez ou commentez, on note où vous en étiez pour vous y ramener. Elle est supprimée dès qu’elle sert et expire au bout de 15 secondes.</li>
<li><b>Les menus déroulants que vous avez ouverts</b> (<code>sessionStorage</code>) quand vous réorganisez la barre latérale et les menus dans votre profil, pour qu’ils restent ouverts après l’enregistrement. Supprimé à la fermeture de l’onglet.</li>
<li><b>Un cache de nos propres fichiers</b> (service worker) : la feuille de style, les logos, les icônes et la page affichée hors connexion. Aucun contenu : les envois, les commentaires et les photos sont toujours demandés au serveur.</li>
</ul>
<p>Ni <code>localStorage</code> ni aucune base de données du navigateur ne sont utilisés.</p>

<h2>JavaScript</h2>
<p>Quinze fichiers à nous, environ 42 Ko au total, servis depuis ce même domaine. Aucune bibliothèque tierce. <b>Sans JavaScript, le site fonctionne en entier</b> : on lit, on vote, on commente, on envoie et on change de langue ou de skin de la même façon.</p>
<div class="tabla"><table>
<tr><th>Fichier</th><th>Où</th><th>Ce qu’il fait</th></tr>
<tr><td><code>menu-pc.js</code></td><td>sur ordinateur, avec le menu supérieur</td><td>met le menu supérieur en place avant l’affichage de la page, pour qu’elle ne saute pas</td></tr>
<tr><td><code>register.js</code></td><td>toutes les pages</td><td>lance le cache de nos propres fichiers</td></tr>
<tr><td><code>tabs.js</code></td><td>toutes</td><td>ajuste les onglets du haut quand l’écran est étroit</td></tr>
<tr><td><code>scroll.js</code></td><td>toutes</td><td>vote, enregistre ou masque un envoi sans recharger la page, et vous ramène où vous étiez après avoir voté, enregistré ou commenté</td></tr>
<tr><td><code>foto.js</code></td><td>toutes</td><td>montre la photo que vous avez choisie avant de l’envoyer, et permet de la coller ou de la glisser dans les commentaires et le Chat</td></tr>
<tr><td><code>escribir.js</code></td><td>toutes</td><td>place le curseur après la citation quand vous répondez, empêche un rechargement d’emporter ce que vous écrivez et rafraîchit le Chat tant qu’il est ouvert</td></tr>
<tr><td><code>avisos.js</code></td><td>seulement une fois connecté</td><td>met à jour le chiffre de la cloche chaque minute</td></tr>
<tr><td><code>video.js</code></td><td>toutes</td><td>quand vous appuyez sur la miniature d’une vidéo YouTube, met le lecteur à sa place</td></tr>
<tr><td><code>share.js</code></td><td>toutes</td><td>« partager » : ouvre le menu du téléphone ou copie le lien</td></tr>
<tr><td><code>menus.js</code></td><td>avec le menu supérieur</td><td>ferme les menus déroulants quand vous cliquez en dehors</td></tr>
<tr><td><code>fuera.js</code></td><td>seulement si vous le cochez dans votre profil</td><td>ouvre dans un nouvel onglet les liens qui sortent de {site}</td></tr>
<tr><td><code>columna.js</code></td><td>dans votre profil (Apparence)</td><td>réorganiser par glisser-déposer les blocs de la barre latérale et les menus</td></tr>
<tr><td><code>etiquetas.js</code></td><td>dans Favoris et sur les envois que vous avez enregistrés</td><td>ajoute au champ l’étiquette sur laquelle vous cliquez</td></tr>
<tr><td><code>sw.js</code></td><td>en arrière-plan</td><td>conserve nos propres fichiers et affiche une page quand vous êtes hors connexion</td></tr>
<tr><td><code>pw.js</code></td><td>formulaires avec mot de passe</td><td>le bouton pour voir le mot de passe que vous tapez</td></tr>
</table></div>
<p>Le JavaScript demande trois choses de lui-même, toutes les trois à ce même site : le nombre de notifications, les nouveautés du Chat tant qu’il est ouvert et la liste de nos propres fichiers que le cache conserve. Rien ne sort d’ici.</p>

<h2>Ce qu’il n’y a pas</h2>
<ul>
<li>Ni Google Analytics, ni pixels, ni boutons de réseaux sociaux, ni publicités, ni cartes intégrées venues d’ailleurs.</li>
<li>Aucun profil publicitaire, aucune donnée vendue ni cédée.</li>
<li>Aucun cookie pour compter les visites : elles sont comptées avec une empreinte du jour, un résumé irréversible de votre connexion et de votre navigateur qui change chaque jour et dont on ne peut pas remonter ; votre adresse IP n’est pas conservée pour cela. L’IP n’est notée qu’à l’inscription, à la connexion et à la publication, pour détecter les comptes multiples et répondre aux réquisitions d’un tribunal ou de la police, et elle s’efface d’elle-même au bout de {ipdays} jours. C’est expliqué dans <a href="/privacidad.php">Confidentialité et contact</a>.</li>
</ul>

<h2>Vidéos YouTube</h2>
<p>Les vidéos YouTube sont affichées avec une miniature enregistrée sur {site} : tant que vous n’appuyez pas sur lecture, votre navigateur ne se connecte pas à YouTube. Quand vous appuyez, la vidéo est chargée depuis <code>youtube-nocookie.com</code> et, à partir de ce moment, Google reçoit votre adresse IP et peut enregistrer des données dans votre navigateur selon sa propre politique de confidentialité. C’est le seul contenu tiers du site et il n’est chargé que si vous le demandez. Sans JavaScript, le lien ouvre la vidéo sur YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.de', 'Cookies und JavaScript', '<h1>Cookies und JavaScript</h1>

<p>Diese Seite ist das vollständige Verzeichnis dessen, was {site} in deinem Browser speichert, und des Codes, der dort ausgeführt wird. Von Dritten kommt nichts, mit einer Ausnahme, die nur aktiv wird, wenn du es willst: der YouTube-Player (am Ende dieser Seite). Ansonsten kein Cookie, kein Skript, keine Schrift von außerhalb. Sie wird von Hand und offen gepflegt, und du kannst alles mit den Werkzeugen deines Browsers überprüfen.</p>

<h2>Cookies</h2>
<p>Zwölf, alle eigene und keines, um dich zu verfolgen. <b>Wer sich nicht anmeldet und nichts auswählt, bekommt kein einziges.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>Wann es gesetzt wird</th><th>Wie lange es hält</th><th>Wozu</th></tr>
<tr><td><code>ddd_s</code></td><td>bei der Anmeldung</td><td>30 Tage, wird bei jedem Besuch erneuert</td><td>die Sitzung offen halten</td></tr>
<tr><td><code>ddd_k</code></td><td>wenn du den richtigen Schlüssel eingibst, solange die Seite privat ist</td><td>30 Tage</td><td>dich nicht erneut nach dem Schlüssel fragen</td></tr>
<tr><td><code>ddd_skin</code></td><td>wenn du ohne Konto einen Skin wählst</td><td>1 Jahr</td><td>den Skin merken</td></tr>
<tr><td><code>ddd_theme</code></td><td>wenn du ohne Konto hell oder dunkel wählst</td><td>1 Jahr</td><td>das Erscheinungsbild merken</td></tr>
<tr><td><code>ddd_lang</code></td><td>wenn du ohne Konto eine Sprache wählst</td><td>1 Jahr</td><td>die Sprache merken</td></tr>
<tr><td><code>ddd_srclang</code></td><td>wenn du ohne Konto die Quellen nach Sprache filterst</td><td>1 Jahr</td><td>diesen Filter merken</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>wenn du ohne Konto einen Hilfekasten mit dem × schließt</td><td>1 Jahr</td><td>ihn dir nicht noch einmal zeigen</td></tr>
<tr><td><code>ddd_portada</code></td><td>wenn du Medien, Substacks oder Kanäle öffnest</td><td>1 Jahr</td><td>dich zur zuletzt gesehenen Titelseite zurückbringen</td></tr>
<tr><td><code>ddd_fk</code></td><td>wenn du eine Art von Quelle öffnest (Medien, Substacks, Kanäle …)</td><td>1 Jahr</td><td>die Quellenliste mit der zuletzt gesehenen Art öffnen</td></tr>
<tr><td><code>ddd_av</code></td><td>wenn du einen Hinweis an die Community mit dem × schließt</td><td>1 Jahr</td><td>dir diesen Hinweis nicht noch einmal zeigen</td></tr>
<tr><td><code>ddd_foco</code></td><td>wenn du den Modus „Ohne Ablenkung“ wählst</td><td>1 Jahr</td><td>diese Wahl in diesem Browser merken</td></tr>
<tr><td><code>ddd_hacker</code></td><td>wenn du den Hacker-Modus einschaltest</td><td>1 Jahr</td><td>diesen Modus in diesem Browser merken</td></tr>
</table></div>
<p>Alle sind als <code>HttpOnly</code> (JavaScript kann sie nicht lesen), <code>SameSite=Lax</code> (sie wandern nicht zu anderen Seiten) und bei HTTPS-Verbindung als <code>Secure</code> markiert. Mit Konto werden Skin, Erscheinungsbild, Sprache, Sprachfilter und geschlossene Hilfekästen in deinem Profil statt in Cookies gespeichert. Die letzten fünf der Tabelle gehören zu diesem Browser, ob du ein Konto hast oder nicht. Beim Abmelden wird das Sitzungs-Cookie gelöscht.</p>

<h2>Was sonst noch in deinem Browser bleibt</h2>
<ul>
<li><b>Eine Positionsnotiz</b> (<code>sessionStorage</code>): Beim Abstimmen, Speichern oder Kommentieren wird notiert, wo du warst, um dich dorthin zurückzubringen. Sie wird gelöscht, sobald sie benutzt wurde, und verfällt nach 15 Sekunden.</li>
<li><b>Welche Aufklappmenüs du geöffnet hast</b> (<code>sessionStorage</code>), während du in deinem Profil die Seitenleiste und die Menüs ordnest, damit sie nach dem Speichern offen bleiben. Wird beim Schließen des Tabs gelöscht.</li>
<li><b>Ein Cache eigener Dateien</b> (Service Worker): das Stylesheet, die Logos, die Symbole und die Seite, die ohne Verbindung angezeigt wird. Keine Inhalte: Einsendungen, Kommentare und Fotos werden immer vom Server angefordert.</li>
</ul>
<p>Es wird weder <code>localStorage</code> noch eine Browser-Datenbank verwendet.</p>

<h2>JavaScript</h2>
<p>Fünfzehn eigene Dateien, insgesamt etwa 42 KB, von derselben Domain ausgeliefert. Keine Bibliotheken von Dritten. <b>Ohne JavaScript funktioniert die Seite vollständig</b>: Lesen, Abstimmen, Kommentieren, Einsenden und der Wechsel von Sprache oder Skin gehen genauso.</p>
<div class="tabla"><table>
<tr><th>Datei</th><th>Wo</th><th>Was sie tut</th></tr>
<tr><td><code>menu-pc.js</code></td><td>am Computer, mit dem oberen Menü</td><td>setzt das obere Menü an seinen Platz, bevor die Seite gezeichnet wird, damit sie nicht springt</td></tr>
<tr><td><code>register.js</code></td><td>alle Seiten</td><td>startet den Cache eigener Dateien</td></tr>
<tr><td><code>tabs.js</code></td><td>alle</td><td>passt die oberen Reiter an, wenn der Bildschirm schmal ist</td></tr>
<tr><td><code>scroll.js</code></td><td>alle</td><td>stimmt ab, speichert oder blendet eine Einsendung aus, ohne die Seite neu zu laden, und bringt dich nach dem Abstimmen, Speichern oder Kommentieren dorthin zurück, wo du warst</td></tr>
<tr><td><code>foto.js</code></td><td>alle</td><td>zeigt das gewählte Foto vor dem Absenden und lässt es in Kommentare und den Chat einfügen oder ziehen</td></tr>
<tr><td><code>escribir.js</code></td><td>alle</td><td>setzt den Cursor beim Antworten hinter das Zitat, verhindert, dass ein Neuladen deinen Text mitnimmt, und aktualisiert den Chat, solange er offen ist</td></tr>
<tr><td><code>avisos.js</code></td><td>nur wenn angemeldet</td><td>aktualisiert die Zahl an der Glocke jede Minute</td></tr>
<tr><td><code>video.js</code></td><td>alle</td><td>setzt beim Klick auf das Vorschaubild eines YouTube-Videos den Player an dessen Stelle</td></tr>
<tr><td><code>share.js</code></td><td>alle</td><td>„Teilen“: öffnet das Menü des Telefons oder kopiert den Link</td></tr>
<tr><td><code>menus.js</code></td><td>mit dem oberen Menü</td><td>schließt die Aufklappmenüs, wenn du daneben klickst</td></tr>
<tr><td><code>fuera.js</code></td><td>nur wenn du es in deinem Profil ankreuzt</td><td>öffnet Links, die {site} verlassen, in einem neuen Tab</td></tr>
<tr><td><code>columna.js</code></td><td>in deinem Profil (Erscheinungsbild)</td><td>Kästen der Seitenleiste und Menüs per Ziehen ordnen</td></tr>
<tr><td><code>etiquetas.js</code></td><td>in Favoriten und bei Einsendungen, die du gespeichert hast</td><td>fügt das angeklickte Schlagwort in das Feld ein</td></tr>
<tr><td><code>sw.js</code></td><td>im Hintergrund</td><td>bewahrt die eigenen Dateien auf und zeigt eine Seite, wenn du offline bist</td></tr>
<tr><td><code>pw.js</code></td><td>Formulare mit Passwort</td><td>die Schaltfläche, die das eingetippte Passwort anzeigt</td></tr>
</table></div>
<p>Von sich aus fragt das JavaScript drei Dinge ab, alle drei bei dieser Seite selbst: die Zahl der Benachrichtigungen, Neues im Chat, solange er offen ist, und die Liste der eigenen Dateien, die der Cache aufbewahrt. Nichts verlässt diese Seite.</p>

<h2>Was es nicht gibt</h2>
<ul>
<li>Kein Google Analytics, keine Pixel, keine Social-Media-Buttons, keine Werbung, keine eingebetteten Karten von anderen.</li>
<li>Kein Werbeprofil, keine verkauften oder weitergegebenen Daten.</li>
<li>Kein Cookie zum Zählen der Besuche: Sie werden mit einem Tagesabdruck gezählt, einer unumkehrbaren Zusammenfassung deiner Verbindung und deines Browsers, die sich täglich ändert und sich nicht zurückverfolgen lässt; dafür wird deine IP-Adresse nicht gespeichert. Die IP wird nur bei der Registrierung, bei der Anmeldung und beim Veröffentlichen notiert, um Mehrfachkonten zu erkennen und förmliche Anfragen eines Gerichts oder der Polizei zu beantworten, und sie wird nach {ipdays} Tagen automatisch gelöscht. Erklärt wird das unter <a href="/privacidad.php">Datenschutz und Kontakt</a>.</li>
</ul>

<h2>YouTube-Videos</h2>
<p>YouTube-Videos werden mit einem auf {site} gespeicherten Vorschaubild gezeigt: Solange du nicht auf Abspielen drückst, verbindet sich dein Browser nicht mit YouTube. Beim Abspielen wird das Video von <code>youtube-nocookie.com</code> geladen; ab diesem Moment erhält Google deine IP-Adresse und kann gemäß seiner eigenen Datenschutzerklärung Daten in deinem Browser speichern. Es ist der einzige Inhalt von Dritten auf der Seite und wird nur geladen, wenn du es verlangst. Ohne JavaScript öffnet der Link das Video auf YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.it', 'Cookie e JavaScript', '<h1>Cookie e JavaScript</h1>

<p>Questa pagina è l’inventario completo di ciò che {site} conserva nel tuo browser e del codice che vi esegue. Non c’è nulla di terze parti, con un’eccezione che si attiva solo se lo vuoi tu: il lettore di YouTube (in fondo a questa pagina). Per il resto, né un cookie, né uno script, né un carattere tipografico che venga da fuori. È tenuta a mano e alla luce del sole, e puoi verificare tutto aprendo gli strumenti del tuo browser.</p>

<h2>Cookie</h2>
<p>Dodici, tutti nostri e nessuno per tracciarti. <b>Chi non accede e non sceglie nulla non ne riceve nessuno.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>Quando viene creato</th><th>Quanto dura</th><th>A cosa serve</th></tr>
<tr><td><code>ddd_s</code></td><td>quando accedi</td><td>30 giorni, si rinnova a ogni visita</td><td>mantenere aperta la sessione</td></tr>
<tr><td><code>ddd_k</code></td><td>quando inserisci la chiave giusta, mentre il sito è privato</td><td>30 giorni</td><td>non chiederti di nuovo la chiave</td></tr>
<tr><td><code>ddd_skin</code></td><td>quando scegli una skin senza avere un account</td><td>1 anno</td><td>ricordare la skin</td></tr>
<tr><td><code>ddd_theme</code></td><td>quando scegli chiaro o scuro senza avere un account</td><td>1 anno</td><td>ricordare l’aspetto</td></tr>
<tr><td><code>ddd_lang</code></td><td>quando scegli la lingua senza avere un account</td><td>1 anno</td><td>ricordare la lingua</td></tr>
<tr><td><code>ddd_srclang</code></td><td>quando filtri le fonti per lingua senza avere un account</td><td>1 anno</td><td>ricordare quel filtro</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>quando chiudi con la × un riquadro di aiuto senza avere un account</td><td>1 anno</td><td>non mostrartelo più</td></tr>
<tr><td><code>ddd_portada</code></td><td>quando apri Media, Substack o Canali</td><td>1 anno</td><td>riportarti all’ultima prima pagina che hai visto</td></tr>
<tr><td><code>ddd_fk</code></td><td>quando apri un tipo di fonte (media, substack, canali…)</td><td>1 anno</td><td>aprire l’elenco delle fonti sull’ultimo tipo che hai visto</td></tr>
<tr><td><code>ddd_av</code></td><td>quando chiudi con la × un avviso alla comunità</td><td>1 anno</td><td>non mostrarti più quell’avviso</td></tr>
<tr><td><code>ddd_foco</code></td><td>quando scegli la modalità «Senza distrazioni»</td><td>1 anno</td><td>ricordare quella scelta in questo browser</td></tr>
<tr><td><code>ddd_hacker</code></td><td>quando attivi la modalità hacker</td><td>1 anno</td><td>ricordare quella modalità in questo browser</td></tr>
</table></div>
<p>Sono tutti contrassegnati <code>HttpOnly</code> (JavaScript non può leggerli), <code>SameSite=Lax</code> (non viaggiano verso altri siti) e, quando la connessione è HTTPS, <code>Secure</code>. Con un account, la skin, l’aspetto, la lingua, il filtro delle lingue e i riquadri di aiuto chiusi vengono salvati nel tuo profilo anziché nei cookie. Gli ultimi cinque della tabella appartengono a questo browser, che tu abbia un account o no. All’uscita viene cancellato quello di sessione.</p>

<h2>Il resto che rimane nel tuo browser</h2>
<ul>
<li><b>Una nota di posizione</b> (<code>sessionStorage</code>): quando voti, salvi o commenti si annota dove eri arrivato per riportartici. Viene cancellata appena usata e scade dopo 15 secondi.</li>
<li><b>Quali menu a tendina hai aperti</b> (<code>sessionStorage</code>) mentre riordini la barra laterale e i menu nel tuo profilo, perché restino aperti dopo il salvataggio. Viene cancellato alla chiusura della scheda.</li>
<li><b>Una cache di file nostri</b> (service worker): il foglio di stile, i loghi, le icone e la pagina che si vede senza connessione. Nessun contenuto: gli invii, i commenti e le foto vengono sempre richiesti al server.</li>
</ul>
<p>Non si usa <code>localStorage</code> né alcun database del browser.</p>

<h2>JavaScript</h2>
<p>Quindici file nostri, circa 42 KB in tutto, serviti da questo stesso dominio. Nessuna libreria di terze parti. <b>Senza JavaScript il sito funziona per intero</b>: si legge, si vota, si commenta, si invia e si cambia lingua o skin allo stesso modo.</p>
<div class="tabla"><table>
<tr><th>File</th><th>Dove</th><th>Cosa fa</th></tr>
<tr><td><code>menu-pc.js</code></td><td>su computer, con il menu superiore</td><td>sistema il menu superiore prima che la pagina venga disegnata, perché non salti</td></tr>
<tr><td><code>register.js</code></td><td>tutte le pagine</td><td>avvia la cache dei file nostri</td></tr>
<tr><td><code>tabs.js</code></td><td>tutte</td><td>adatta le schede in alto quando lo schermo è stretto</td></tr>
<tr><td><code>scroll.js</code></td><td>tutte</td><td>vota, salva o nasconde un invio senza ricaricare la pagina, e ti riporta dov’eri dopo aver votato, salvato o commentato</td></tr>
<tr><td><code>foto.js</code></td><td>tutte</td><td>mostra la foto che hai scelto prima di inviarla, e permette di incollarla o trascinarla nei commenti e nella Chat</td></tr>
<tr><td><code>escribir.js</code></td><td>tutte</td><td>mette il cursore dopo la citazione quando rispondi, evita che un ricaricamento si porti via ciò che stai scrivendo e aggiorna la Chat mentre la tieni aperta</td></tr>
<tr><td><code>avisos.js</code></td><td>solo dopo l’accesso</td><td>aggiorna il numero della campanella ogni minuto</td></tr>
<tr><td><code>video.js</code></td><td>tutte</td><td>quando premi la miniatura di un video di YouTube, mette il lettore al suo posto</td></tr>
<tr><td><code>share.js</code></td><td>tutte</td><td>«condividi»: apre il menu del telefono o copia il link</td></tr>
<tr><td><code>menus.js</code></td><td>con il menu superiore</td><td>chiude i menu a tendina quando fai clic fuori</td></tr>
<tr><td><code>fuera.js</code></td><td>solo se lo spunti nel tuo profilo</td><td>apre in una nuova scheda i link che escono da {site}</td></tr>
<tr><td><code>columna.js</code></td><td>nel tuo profilo (Aspetto)</td><td>riordinare trascinando i riquadri della barra laterale e i menu</td></tr>
<tr><td><code>etiquetas.js</code></td><td>in Preferiti e negli invii che hai salvato</td><td>aggiunge alla casella l’etichetta su cui fai clic</td></tr>
<tr><td><code>sw.js</code></td><td>in background</td><td>conserva i file nostri e mostra una pagina quando resti senza connessione</td></tr>
<tr><td><code>pw.js</code></td><td>moduli con password</td><td>il pulsante per vedere la password che scrivi</td></tr>
</table></div>
<p>Ciò che JavaScript chiede per conto suo sono tre cose, tutte e tre a questo stesso sito: il numero di notifiche, le novità della Chat mentre la tieni aperta e l’elenco dei file nostri che la cache conserva. Nulla esce da qui.</p>

<h2>Quello che non c’è</h2>
<ul>
<li>Né Google Analytics, né pixel, né pulsanti dei social, né annunci, né mappe incorporate di altri.</li>
<li>Nessun profilo pubblicitario, nessun dato venduto o ceduto.</li>
<li>Nessun cookie per contare le visite: le visite si contano con un’impronta del giorno, un riassunto irreversibile della tua connessione e del tuo browser che cambia ogni giorno e da cui non si può tornare indietro; per questo non si conserva il tuo indirizzo IP. L’IP viene annotato solo quando ti registri, quando accedi e quando pubblichi, per individuare account multipli e rispondere a richieste formali di un tribunale o della polizia, e si cancella da solo dopo {ipdays} giorni. È spiegato in <a href="/privacidad.php">Privacy e contatti</a>.</li>
</ul>

<h2>Video di YouTube</h2>
<p>I video di YouTube vengono mostrati con una miniatura salvata su {site}: finché non premi riproduci, il tuo browser non si collega a YouTube. Quando premi, il video viene caricato da <code>youtube-nocookie.com</code> e, da quel momento, Google riceve il tuo indirizzo IP e può salvare dati nel tuo browser secondo la propria informativa sulla privacy. È l’unico contenuto di terze parti del sito e viene caricato solo se lo chiedi tu. Senza JavaScript, il link apre il video su YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.pt', 'Cookies e JavaScript', '<h1>Cookies e JavaScript</h1>

<p>Esta página é o inventário completo do que o {site} guarda no teu navegador e do código que nele executa. Não há nada de terceiros, com uma exceção que só se ativa se tu quiseres: o leitor do YouTube (no fim desta página). De resto, nem um cookie, nem um script, nem um tipo de letra que venha de fora. É mantida à mão e à vista, e podes verificar tudo abrindo as ferramentas do teu navegador.</p>

<h2>Cookies</h2>
<p>Doze, todos próprios e nenhum para te seguir. <b>Quem não inicia sessão nem escolhe nada não recebe nenhum.</b></p>
<div class="tabla"><table>
<tr><th>Cookie</th><th>Quando é criado</th><th>Quanto dura</th><th>Para quê</th></tr>
<tr><td><code>ddd_s</code></td><td>ao iniciar sessão</td><td>30 dias, renova-se a cada visita</td><td>manter a sessão aberta</td></tr>
<tr><td><code>ddd_k</code></td><td>ao acertar na chave, enquanto o site está em privado</td><td>30 dias</td><td>não voltar a pedir-te a chave</td></tr>
<tr><td><code>ddd_skin</code></td><td>ao escolher uma skin sem ter conta</td><td>1 ano</td><td>lembrar a skin</td></tr>
<tr><td><code>ddd_theme</code></td><td>ao escolher claro ou escuro sem ter conta</td><td>1 ano</td><td>lembrar a aparência</td></tr>
<tr><td><code>ddd_lang</code></td><td>ao escolher o idioma sem ter conta</td><td>1 ano</td><td>lembrar o idioma</td></tr>
<tr><td><code>ddd_srclang</code></td><td>ao filtrar as fontes por idioma sem ter conta</td><td>1 ano</td><td>lembrar esse filtro</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>ao fechar com o × uma caixa de ajuda sem ter conta</td><td>1 ano</td><td>não voltar a mostrá-la</td></tr>
<tr><td><code>ddd_portada</code></td><td>ao abrir Meios, Newsletters ou Canais</td><td>1 ano</td><td>levar-te de volta à última capa que viste</td></tr>
<tr><td><code>ddd_fk</code></td><td>ao abrir um tipo de fonte (meios, newsletters, canais…)</td><td>1 ano</td><td>abrir a lista de fontes no último tipo que viste</td></tr>
<tr><td><code>ddd_av</code></td><td>ao fechar com o × um aviso à comunidade</td><td>1 ano</td><td>não voltar a mostrar-te esse aviso</td></tr>
<tr><td><code>ddd_foco</code></td><td>ao escolher o modo «Sem distrações»</td><td>1 ano</td><td>lembrar essa escolha neste navegador</td></tr>
<tr><td><code>ddd_hacker</code></td><td>ao ativar o modo hacker</td><td>1 ano</td><td>lembrar esse modo neste navegador</td></tr>
</table></div>
<p>Todos estão marcados <code>HttpOnly</code> (o JavaScript não os pode ler), <code>SameSite=Lax</code> (não viajam para outros sites) e, quando a ligação é HTTPS, <code>Secure</code>. Com conta, a skin, a aparência, o idioma, o filtro de idiomas e as caixas de ajuda fechadas ficam guardados no teu perfil em vez de em cookies. Os cinco últimos da tabela são deste navegador, tenhas conta ou não. Ao sair, o de sessão é apagado.</p>

<h2>O resto que fica no teu navegador</h2>
<ul>
<li><b>Uma nota de posição</b> (<code>sessionStorage</code>): ao votar, guardar ou comentar, aponta-se por onde ias para te devolver a esse ponto. É apagada ao ser usada e expira ao fim de 15 segundos.</li>
<li><b>Que menus pendentes tens abertos</b> (<code>sessionStorage</code>) ao ordenar a barra lateral e os menus no teu perfil, para que continuem abertos depois de guardar. É apagado ao fechar o separador.</li>
<li><b>Uma cache de ficheiros próprios</b> (service worker): a folha de estilos, os logótipos, os ícones e a página que se vê sem ligação. Nenhum conteúdo: os envios, os comentários e as fotos são sempre pedidos ao servidor.</li>
</ul>
<p>Não se usa <code>localStorage</code> nem nenhuma base de dados do navegador.</p>

<h2>JavaScript</h2>
<p>Quinze ficheiros próprios, cerca de 42 KB no total, servidos a partir deste mesmo domínio. Nenhuma biblioteca de terceiros. <b>Sem JavaScript o site funciona por inteiro</b>: lê-se, vota-se, comenta-se, envia-se e muda-se de idioma ou de skin da mesma forma.</p>
<div class="tabla"><table>
<tr><th>Ficheiro</th><th>Onde</th><th>O que faz</th></tr>
<tr><td><code>menu-pc.js</code></td><td>em computador, com o menu superior</td><td>coloca o menu superior antes de desenhar a página, para que não salte</td></tr>
<tr><td><code>register.js</code></td><td>todas as páginas</td><td>põe a funcionar a cache de ficheiros próprios</td></tr>
<tr><td><code>tabs.js</code></td><td>todas</td><td>encaixa os separadores de cima quando o ecrã é estreito</td></tr>
<tr><td><code>scroll.js</code></td><td>todas</td><td>vota, guarda ou oculta um envio sem recarregar a página, e devolve-te ao ponto onde estavas depois de votar, guardar ou comentar</td></tr>
<tr><td><code>foto.js</code></td><td>todas</td><td>mostra a foto que escolheste antes de a enviares, e deixa colá-la ou arrastá-la nos comentários e no Chat</td></tr>
<tr><td><code>escribir.js</code></td><td>todas</td><td>põe o cursor depois da citação ao responder, evita que um recarregamento leve o que estás a escrever e atualiza o Chat enquanto o tens aberto</td></tr>
<tr><td><code>avisos.js</code></td><td>só com a sessão iniciada</td><td>atualiza o número do sino a cada minuto</td></tr>
<tr><td><code>video.js</code></td><td>todas</td><td>ao carregar na miniatura de um vídeo do YouTube, põe o leitor no seu lugar</td></tr>
<tr><td><code>share.js</code></td><td>todas</td><td>«partilhar»: abre o menu do telemóvel ou copia a ligação</td></tr>
<tr><td><code>menus.js</code></td><td>com o menu superior</td><td>fecha os menus pendentes ao carregar fora deles</td></tr>
<tr><td><code>fuera.js</code></td><td>só se o marcares no teu perfil</td><td>abre num novo separador as ligações que saem do {site}</td></tr>
<tr><td><code>columna.js</code></td><td>no teu perfil (Aparência)</td><td>ordenar, arrastando, as caixas da barra lateral e os menus</td></tr>
<tr><td><code>etiquetas.js</code></td><td>em Favoritos e nos envios que guardaste</td><td>acrescenta à caixa a etiqueta em que carregas</td></tr>
<tr><td><code>sw.js</code></td><td>em segundo plano</td><td>guarda os ficheiros próprios e mostra uma página quando ficas sem ligação</td></tr>
<tr><td><code>pw.js</code></td><td>formulários com palavra-passe</td><td>o botão para ver a palavra-passe que escreves</td></tr>
</table></div>
<p>O que o JavaScript pede por conta própria são três coisas, e as três a este mesmo site: o número de avisos, as novidades do Chat enquanto o tens aberto e a lista de ficheiros próprios que a cache guarda. Nada sai daqui.</p>

<h2>O que não há</h2>
<ul>
<li>Nem Google Analytics, nem píxeis, nem botões de redes sociais, nem anúncios, nem mapas incorporados de terceiros.</li>
<li>Nenhum perfil publicitário, nenhum dado vendido ou cedido.</li>
<li>Nenhum cookie para contar visitas: as visitas contam-se com uma impressão do dia, um resumo irreversível da tua ligação e do teu navegador que muda todos os dias e do qual não se pode voltar atrás; para isso não se guarda o teu endereço IP. O IP só é anotado ao registares-te, ao iniciares sessão e ao publicares, para detetar contas múltiplas e responder a pedidos formais de um tribunal ou da polícia, e apaga-se sozinho ao fim de {ipdays} dias. Está explicado em <a href="/privacidad.php">Privacidade e quem somos</a>.</li>
</ul>

<h2>Vídeos do YouTube</h2>
<p>Os vídeos do YouTube são mostrados com uma miniatura guardada no {site}: enquanto não carregares em reproduzir, o teu navegador não se liga ao YouTube. Ao carregares, o vídeo é carregado a partir de <code>youtube-nocookie.com</code> e, a partir desse momento, a Google recebe o teu endereço IP e pode guardar dados no teu navegador segundo a sua própria política de privacidade. É o único conteúdo de terceiros do site e só é carregado se tu o pedires. Sem JavaScript, a ligação abre o vídeo no YouTube.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);

INSERT INTO pages (slug, title, body) VALUES ('cookies.tr', 'Çerezler ve JavaScript', '<h1>Çerezler ve JavaScript</h1>

<p>Bu sayfa, {site} sitesinin tarayıcında sakladığı her şeyin ve orada çalıştırdığı kodun eksiksiz dökümüdür. Üçüncü taraflara ait hiçbir şey yoktur; yalnızca sen istersen devreye giren tek bir istisna dışında: YouTube oynatıcısı (bu sayfanın sonunda). Bunun dışında, dışarıdan gelen ne bir çerez, ne bir betik, ne de bir yazı tipi vardır. Bu döküm elle ve herkesin gözü önünde güncel tutulur; tarayıcının araçlarını açarak her şeyi doğrulayabilirsin.</p>

<h2>Çerezler</h2>
<p>On iki tane; hepsi bize ait ve hiçbiri seni izlemek için değil. <b>Oturum açmayan ve hiçbir şey seçmeyen kişi hiçbirini almaz.</b></p>
<div class="tabla"><table>
<tr><th>Çerez</th><th>Ne zaman oluşturulur</th><th>Ne kadar sürer</th><th>Ne için</th></tr>
<tr><td><code>ddd_s</code></td><td>oturum açıldığında</td><td>30 gün, her ziyarette yenilenir</td><td>oturumu açık tutmak</td></tr>
<tr><td><code>ddd_k</code></td><td>site özel moddayken anahtar doğru girildiğinde</td><td>30 gün</td><td>senden anahtarı yeniden istememek</td></tr>
<tr><td><code>ddd_skin</code></td><td>hesabın olmadan bir kaplama (skin) seçtiğinde</td><td>1 yıl</td><td>kaplamayı hatırlamak</td></tr>
<tr><td><code>ddd_theme</code></td><td>hesabın olmadan açık veya koyu seçtiğinde</td><td>1 yıl</td><td>görünümü hatırlamak</td></tr>
<tr><td><code>ddd_lang</code></td><td>hesabın olmadan dil seçtiğinde</td><td>1 yıl</td><td>dili hatırlamak</td></tr>
<tr><td><code>ddd_srclang</code></td><td>hesabın olmadan kaynakları dile göre süzdüğünde</td><td>1 yıl</td><td>o süzgeci hatırlamak</td></tr>
<tr><td><code>ddd_ayuda</code></td><td>hesabın olmadan bir yardım kutusunu × ile kapattığında</td><td>1 yıl</td><td>onu sana yeniden göstermemek</td></tr>
<tr><td><code>ddd_portada</code></td><td>Medya, Substacks veya Kanallar bölümünü açtığında</td><td>1 yıl</td><td>seni en son gördüğün ön sayfaya geri götürmek</td></tr>
<tr><td><code>ddd_fk</code></td><td>bir kaynak türünü açtığında (medya, substack''ler, kanallar…)</td><td>1 yıl</td><td>kaynak listesini en son baktığın türle açmak</td></tr>
<tr><td><code>ddd_av</code></td><td>topluluğa yönelik bir duyuruyu × ile kapattığında</td><td>1 yıl</td><td>o duyuruyu sana yeniden göstermemek</td></tr>
<tr><td><code>ddd_foco</code></td><td>«Dikkat dağıtmadan» modunu seçtiğinde</td><td>1 yıl</td><td>bu seçimi bu tarayıcıda hatırlamak</td></tr>
<tr><td><code>ddd_hacker</code></td><td>hacker modunu açtığında</td><td>1 yıl</td><td>bu modu bu tarayıcıda hatırlamak</td></tr>
</table></div>
<p>Hepsi <code>HttpOnly</code> (JavaScript bunları okuyamaz), <code>SameSite=Lax</code> (başka sitelere gitmezler) ve bağlantı HTTPS olduğunda <code>Secure</code> olarak işaretlenir. Hesabın varsa kaplama, görünüm, dil, dil süzgeci ve kapattığın yardım kutuları çerezlerde değil profilinde saklanır. Tablodaki son beşi, hesabın olsun ya da olmasın, bu tarayıcıya aittir. Çıkış yaptığında oturum çerezi silinir.</p>

<h2>Tarayıcında kalan diğer şeyler</h2>
<ul>
<li><b>Bir konum notu</b> (<code>sessionStorage</code>): oy verirken, kaydederken veya yorum yaparken, seni oraya geri götürmek için nerede kaldığın not edilir. Kullanıldığında silinir ve 15 saniye sonra geçerliliğini yitirir.</li>
<li><b>Hangi açılır bölümleri açık tuttuğun</b> (<code>sessionStorage</code>): profilinde kenar çubuğunu ve menüleri sıralarken, kaydettikten sonra açık kalmaları için. Sekmeyi kapattığında silinir.</li>
<li><b>Kendi dosyalarımızın bir önbelleği</b> (service worker): stil sayfası, logolar, simgeler ve bağlantı yokken görünen sayfa. İçerik kesinlikle yok: gönderiler, yorumlar ve fotoğraflar her zaman sunucudan istenir.</li>
</ul>
<p><code>localStorage</code> veya tarayıcının herhangi bir veritabanı kullanılmaz.</p>

<h2>JavaScript</h2>
<p>Bize ait on beş dosya, toplam yaklaşık 42 KB, bu aynı alan adından sunulur. Üçüncü taraflara ait hiçbir kitaplık yok. <b>JavaScript olmadan site eksiksiz çalışır</b>: aynı şekilde okunur, oy verilir, yorum yapılır, gönderi yapılır ve dil ya da kaplama değiştirilir.</p>
<div class="tabla"><table>
<tr><th>Dosya</th><th>Nerede</th><th>Ne yapar</th></tr>
<tr><td><code>menu-pc.js</code></td><td>bilgisayarda, üst menüyle</td><td>sayfa çizilmeden önce üst menüyü yerine koyar, böylece sayfa sıçramaz</td></tr>
<tr><td><code>register.js</code></td><td>tüm sayfalar</td><td>kendi dosyalarımızın önbelleğini çalıştırır</td></tr>
<tr><td><code>tabs.js</code></td><td>tümü</td><td>ekran dar olduğunda üstteki sekmeleri sığdırır</td></tr>
<tr><td><code>scroll.js</code></td><td>tümü</td><td>sayfayı yeniden yüklemeden bir gönderiye oy verir, onu kaydeder veya gizler; oy verdikten, kaydettikten veya yorum yaptıktan sonra seni bulunduğun noktaya geri götürür</td></tr>
<tr><td><code>foto.js</code></td><td>tümü</td><td>seçtiğin fotoğrafı göndermeden önce gösterir; yorumlara ve Sohbet''e yapıştırmana veya sürüklemene izin verir</td></tr>
<tr><td><code>escribir.js</code></td><td>tümü</td><td>yanıtlarken imleci alıntının arkasına koyar, sayfanın yeniden yüklenmesinin yazmakta olduğunu silip götürmesini önler ve Sohbet açıkken onu yeniler</td></tr>
<tr><td><code>avisos.js</code></td><td>yalnızca oturum açıkken</td><td>zil simgesindeki sayıyı her dakika günceller</td></tr>
<tr><td><code>video.js</code></td><td>tümü</td><td>bir YouTube videosunun küçük resmine basıldığında oynatıcıyı onun yerine koyar</td></tr>
<tr><td><code>share.js</code></td><td>tümü</td><td>«paylaş»: mobil cihazın menüsünü açar veya bağlantıyı kopyalar</td></tr>
<tr><td><code>menus.js</code></td><td>üst menüyle</td><td>dışına tıklandığında menünün açılır bölümlerini kapatır</td></tr>
<tr><td><code>fuera.js</code></td><td>yalnızca profilinde işaretlersen</td><td>{site} dışına çıkan bağlantıları yeni sekmede açar</td></tr>
<tr><td><code>columna.js</code></td><td>profilinde (Görünüm)</td><td>kenar çubuğu kutularını ve menüleri sürükleyerek sıralamak</td></tr>
<tr><td><code>etiquetas.js</code></td><td>Favoriler bölümünde ve kaydettiğin gönderilerde</td><td>tıkladığın etiketi kutuya ekler</td></tr>
<tr><td><code>sw.js</code></td><td>arka planda</td><td>kendi dosyalarımızı saklar ve bağlantın kesildiğinde bir sayfa gösterir</td></tr>
<tr><td><code>pw.js</code></td><td>parola içeren formlar</td><td>yazdığın parolayı görme düğmesi</td></tr>
</table></div>
<p>JavaScript''in kendi başına istediği üç şey vardır ve üçü de bu aynı siteden istenir: bildirim sayısı, Sohbet açıkken oradaki yenilikler ve önbelleğin sakladığı kendi dosyalarımızın listesi. Buradan dışarı hiçbir şey çıkmaz.</p>

<h2>Olmayanlar</h2>
<ul>
<li>Ne Google Analytics, ne pikseller, ne sosyal ağ düğmeleri, ne reklamlar, ne de başkalarına ait gömülü haritalar.</li>
<li>Hiçbir reklam profili, satılan veya devredilen hiçbir veri.</li>
<li>Ziyaretleri saymak için hiçbir çerez: ziyaretler günlük bir izle sayılır; bu, bağlantının ve tarayıcının her gün değişen ve geriye dönülemeyen bir özetidir; bunun için IP adresin saklanmaz. IP yalnızca kaydolurken, oturum açarken ve bir şey yayımlarken not edilir; amaç çoklu hesapları saptamak ve bir mahkemenin ya da polisin resmî taleplerini yanıtlamaktır ve kayıt {ipdays} gün sonra kendiliğinden silinir. Bu, <a href="/privacidad.php">Gizlilik ve iletişim</a> sayfasında anlatılmıştır.</li>
</ul>

<h2>YouTube videoları</h2>
<p>YouTube videoları, {site} üzerinde saklanan bir küçük resimle gösterilir: oynat düğmesine basmadığın sürece tarayıcın YouTube''a bağlanmaz. Bastığında video <code>youtube-nocookie.com</code> adresinden yüklenir ve o andan itibaren Google IP adresini alır ve kendi gizlilik politikasına göre tarayıcına veri kaydedebilir. Bu, sitedeki tek üçüncü taraf içeriğidir ve yalnızca sen istersen yüklenir. JavaScript olmadan bağlantı videoyu YouTube''da açar.</p>')
ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body);
