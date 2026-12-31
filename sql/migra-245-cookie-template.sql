-- migra-245 (31/12/2026): la cookie ddd_tpl entra en el inventario de «Cookies y JavaScript», en los diez idiomas.
--  El template «Medio» (portada con aspecto de medio de comunicación) deja de ser solo para admins y lo puede encender cualquiera;
--  la elección se recuerda en la cookie ddd_tpl del navegador (un año), que solo existe si la persona lo pide. Son trece cookies.
--  No sustituye la página: añade la fila detrás de la de ddd_hacker y cambia el número. Si una de las diez se retocó a mano y esas
--  frases ya no coinciden, esa no cambia (se añade desde admin → Páginas). Se puede ejecutar más de una vez.
SET NAMES utf8mb4;

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>al activar el modo hacker</td><td>1 año</td><td>recordar ese modo en este navegador</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>al activar el modo hacker</td><td>1 año</td><td>recordar ese modo en este navegador</td></tr>
<tr><td><code>ddd_tpl</code></td><td>al elegir un template de portada</td><td>1 año</td><td>recordar esa elección en este navegador</td></tr>') WHERE slug = 'cookies' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Doce, todas', '<p>Trece, todas') WHERE slug = 'cookies';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>en activar el mode hacker</td><td>1 any</td><td>recordar aquest mode en aquest navegador</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>en activar el mode hacker</td><td>1 any</td><td>recordar aquest mode en aquest navegador</td></tr>
<tr><td><code>ddd_tpl</code></td><td>en triar un template de portada</td><td>1 any</td><td>recordar aquesta tria en aquest navegador</td></tr>') WHERE slug = 'cookies.ca' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Dotze, totes', '<p>Tretze, totes') WHERE slug = 'cookies.ca';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>hacker modua aktibatzean</td><td>urtebete</td><td>modu hori nabigatzaile honetan gogoratzea</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>hacker modua aktibatzean</td><td>urtebete</td><td>modu hori nabigatzaile honetan gogoratzea</td></tr>
<tr><td><code>ddd_tpl</code></td><td>azalerako template bat aukeratzean</td><td>urtebete</td><td>aukera hori nabigatzaile honetan gogoratzea</td></tr>') WHERE slug = 'cookies.eu' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Hamabi, denak', '<p>Hamahiru, denak') WHERE slug = 'cookies.eu';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>ao activar o modo hacker</td><td>1 ano</td><td>lembrar ese modo neste navegador</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>ao activar o modo hacker</td><td>1 ano</td><td>lembrar ese modo neste navegador</td></tr>
<tr><td><code>ddd_tpl</code></td><td>ao escoller un template de portada</td><td>1 ano</td><td>lembrar esa escolla neste navegador</td></tr>') WHERE slug = 'cookies.gl' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Doce, todas', '<p>Trece, todas') WHERE slug = 'cookies.gl';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>when you switch on hacker mode</td><td>1 year</td><td>remembering that mode in this browser</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>when you switch on hacker mode</td><td>1 year</td><td>remembering that mode in this browser</td></tr>
<tr><td><code>ddd_tpl</code></td><td>when you choose a front-page template</td><td>1 year</td><td>remembering that choice in this browser</td></tr>') WHERE slug = 'cookies.en' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Twelve, all', '<p>Thirteen, all') WHERE slug = 'cookies.en';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>quand vous activez le mode hacker</td><td>1 an</td><td>se souvenir de ce mode dans ce navigateur</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>quand vous activez le mode hacker</td><td>1 an</td><td>se souvenir de ce mode dans ce navigateur</td></tr>
<tr><td><code>ddd_tpl</code></td><td>quand vous choisissez un template pour la une</td><td>1 an</td><td>se souvenir de ce choix dans ce navigateur</td></tr>') WHERE slug = 'cookies.fr' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Douze, tous', '<p>Treize, tous') WHERE slug = 'cookies.fr';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>wenn du den Hacker-Modus einschaltest</td><td>1 Jahr</td><td>diesen Modus in diesem Browser merken</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>wenn du den Hacker-Modus einschaltest</td><td>1 Jahr</td><td>diesen Modus in diesem Browser merken</td></tr>
<tr><td><code>ddd_tpl</code></td><td>wenn du ein Template für die Startseite wählst</td><td>1 Jahr</td><td>diese Wahl in diesem Browser merken</td></tr>') WHERE slug = 'cookies.de' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Zwölf, alle', '<p>Dreizehn, alle') WHERE slug = 'cookies.de';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>quando attivi la modalità hacker</td><td>1 anno</td><td>ricordare quella modalità in questo browser</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>quando attivi la modalità hacker</td><td>1 anno</td><td>ricordare quella modalità in questo browser</td></tr>
<tr><td><code>ddd_tpl</code></td><td>quando scegli un template per la prima pagina</td><td>1 anno</td><td>ricordare quella scelta in questo browser</td></tr>') WHERE slug = 'cookies.it' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Dodici, tutti', '<p>Tredici, tutti') WHERE slug = 'cookies.it';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>ao ativar o modo hacker</td><td>1 ano</td><td>lembrar esse modo neste navegador</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>ao ativar o modo hacker</td><td>1 ano</td><td>lembrar esse modo neste navegador</td></tr>
<tr><td><code>ddd_tpl</code></td><td>ao escolher um template de capa</td><td>1 ano</td><td>lembrar essa escolha neste navegador</td></tr>') WHERE slug = 'cookies.pt' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>Doze, todos', '<p>Treze, todos') WHERE slug = 'cookies.pt';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>ddd_hacker</code></td><td>hacker modunu açtığında</td><td>1 yıl</td><td>bu modu bu tarayıcıda hatırlamak</td></tr>', '<tr><td><code>ddd_hacker</code></td><td>hacker modunu açtığında</td><td>1 yıl</td><td>bu modu bu tarayıcıda hatırlamak</td></tr>
<tr><td><code>ddd_tpl</code></td><td>ana sayfa için bir şablon seçtiğinde</td><td>1 yıl</td><td>bu seçimi bu tarayıcıda hatırlamak</td></tr>') WHERE slug = 'cookies.tr' AND body NOT LIKE '%ddd_tpl%';
UPDATE pages SET body = REPLACE(body, '<p>On iki tane;', '<p>On üç tane;') WHERE slug = 'cookies.tr';

