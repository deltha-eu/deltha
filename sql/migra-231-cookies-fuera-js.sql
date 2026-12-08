-- migra-231 (08/12/2026): la página «Cookies y JavaScript» cuenta el archivo nuevo /app/fuera.js (migra-229: abre en una pestaña
-- nueva los enlaces que salen de Deltha, solo a quien lo marca en su perfil). Añade su fila a la tabla de archivos, delante de la
-- de pw.js, como hizo la migra-107 con video.js. Español, inglés y turco, que son las páginas que tienen esa tabla.
-- Si la página se editó en admin y ya no tiene la fila de pw.js tal cual, el REPLACE no hace nada: añadirla a mano.
-- No toca la frase que cuenta los archivos («Nueve archivos propios…»): revisarla en admin. Se puede ejecutar más de una vez.
SET NAMES utf8mb4;

UPDATE pages SET body = REPLACE(body, '<tr><td><code>pw.js</code>', '<tr><td><code>fuera.js</code></td><td>solo si lo marcas en tu perfil</td><td>abre en una pestaña nueva los enlaces que salen de {site}</td></tr>
<tr><td><code>pw.js</code>') WHERE slug = 'cookies' AND body NOT LIKE '%fuera.js%';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>pw.js</code>', '<tr><td><code>fuera.js</code></td><td>only if you tick it in your profile</td><td>opens links that leave {site} in a new tab</td></tr>
<tr><td><code>pw.js</code>') WHERE slug = 'cookies.en' AND body NOT LIKE '%fuera.js%';

UPDATE pages SET body = REPLACE(body, '<tr><td><code>pw.js</code>', '<tr><td><code>fuera.js</code></td><td>yalnızca profilinde işaretlersen</td><td>{site} dışına çıkan bağlantıları yeni sekmede açar</td></tr>
<tr><td><code>pw.js</code>') WHERE slug = 'cookies.tr' AND body NOT LIKE '%fuera.js%';
