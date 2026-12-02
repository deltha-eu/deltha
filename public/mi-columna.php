<?php
/** /mi-columna — «Barra lateral y menús» como página propia (migra-179, 06/11/2026). Retirada el 02/12/2026: el editor vive en
 *  la pestaña «Aspecto» del perfil (lib/editor-lateral.php), en dos desplegables, y esta página era ya una salida de más
 *  (sin enlace en ninguna parte y con la barra de pestañas sin pestaña activa). Se deja la dirección para los enlaces viejos:
 *  quien la tenga guardada acaba en el mismo editor. */
require __DIR__ . '/../lib/app.php';
redirect('/perfil?tab=aspecto#columna');
