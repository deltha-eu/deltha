/* /mi-columna: ordenar las cajas de la columna derecha arrastrando (API nativa de drag and drop, sin librerias) y con las
 * flechas sin recargar. Sin JS todo sigue funcionando: las flechas son botones que guardan, y «Guardar» manda el orden del DOM
 * (los input w[] van en el orden de las filas, asi que mover un <li> ya cambia lo que se envia). En movil/tactil el arrastre
 * nativo no va bien: quedan las flechas. */
/* Sube o baja una fila dentro de su lista (cajas, menú de la izquierda o piezas de un menú) sin recargar: el orden que se
 * guarda es el del DOM (los input ocultos van en el orden de las filas). Devuelve true si la ha movido. */
function dddMueve(li, arriba) {
  var otro = arriba ? li.previousElementSibling : li.nextElementSibling;
  if (!otro) return false;
  var ol = li.parentNode;
  if (arriba) ol.insertBefore(li, otro); else ol.insertBefore(otro, li);
  if (window.dddGuardarPronto) window.dddGuardarPronto();   // pestaña «Aspecto» del perfil: el orden se guarda solo
  return true;
}

/* Vale para las dos listas de /mi-columna: las cajas de la derecha (#colsel) y el menú de la izquierda (#railsel, migra-213). */
['colsel', 'railsel'].forEach(function (id) {
  var ol = document.getElementById(id);
  if (!ol) return;
  ol.classList.add('dnd');
  var dragging = null;

  function flechas() {   // la primera no sube, la ultima no baja
    var lis = ol.querySelectorAll('li');
    for (var i = 0; i < lis.length; i++) {
      var b = lis[i].querySelectorAll('.mv button');
      if (b.length < 2) continue;
      b[0].disabled = i === 0;
      b[1].disabled = i === lis.length - 1;
    }
  }
  function mover(li, arriba) {
    if (!dddMueve(li, arriba)) return;
    flechas();
    li.classList.add('moved'); setTimeout(function () { li.classList.remove('moved'); }, 350);
  }

  ol.addEventListener('click', function (e) {
    var b = e.target.closest('.mv button');
    if (!b) return;
    e.preventDefault();
    mover(b.closest('li'), b.value.indexOf('up:') !== -1);   // up:… (cajas y menús) y rup:… (menú de la izquierda)
  });
  ol.addEventListener('dragstart', function (e) {
    var li = e.target.closest('li');
    if (!li) return;
    dragging = li;
    li.classList.add('dragging');
    e.dataTransfer.effectAllowed = 'move';
    try { e.dataTransfer.setData('text/plain', li.dataset.k); } catch (x) {}
  });
  ol.addEventListener('dragover', function (e) {
    if (!dragging) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    var li = e.target.closest('li');
    if (!li || li === dragging) return;
    var r = li.getBoundingClientRect();
    var despues = (e.clientY - r.top) > r.height / 2;
    ol.insertBefore(dragging, despues ? li.nextSibling : li);
  });
  ol.addEventListener('drop', function (e) { e.preventDefault(); });
  ol.addEventListener('dragend', function () {
    if (dragging) dragging.classList.remove('dragging');
    dragging = null;
    flechas();
    if (window.dddGuardarPronto) window.dddGuardarPronto();
  });
  flechas();
});

/* Menús: cada cambio (mover, ordenar, marcar) es una petición con UNA pieza: su clave, el menú de destino y su posición,
 * o su clave y si se ve. La página no manda nunca el estado de los menús, así que no puede reordenar nada por su cuenta
 * ni devolver los otros menús a como estaban en esta pestaña (refactor 27/11/2026). La lista buena es la de la base. */
(function () {
  var zona = document.querySelector('[data-menu-edit]');
  if (!zona) return;
  var listas = [].slice.call(zona.querySelectorAll('ol.menulist[data-grupo]'));
  if (!listas.length) return;
  var url = zona.getAttribute('data-url') || location.href;
  var arrastrada = null, origen = null, antes = null;

  function grupo(li) { return (li.parentNode && li.parentNode.dataset.grupo) || ''; }
  function posicion(li) { return Array.prototype.indexOf.call(li.parentNode.children, li); }
  function foto() {   // qué piezas hay en cada menú, en orden: para saber si el arrastre ha cambiado algo
    var f = {};
    listas.forEach(function (o) {
      f[o.dataset.grupo] = [].map.call(o.querySelectorAll('li'), function (l) { return l.dataset.k; }).join(',');
    });
    return f;
  }
  function manda(datos, act) {
    var cuerpo = new URLSearchParams();
    cuerpo.set('act', act || 'menu_pieza');
    Object.keys(datos).forEach(function (k) { if (datos[k] !== '' && datos[k] != null) cuerpo.set(k, datos[k]); });
    fetch(url, { method: 'POST', body: cuerpo, credentials: 'same-origin', redirect: 'manual' })
      .then(function () { location.reload(); }, function () { /* se queda como está: se puede reintentar */ });
  }

  // separadores y piezas de un clic (28/11/2026): «Añadir separador» al final de cada menú, la × de cada fila, y los botones
  // que suman la campana de avisos o el sobre de mensajes a ese menú (misma acción `menu_pieza`, al final de la lista).
  zona.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sep]');
    if (b) { manda({ menu: b.getAttribute('data-sep'), op: 'add' }, 'menu_sep'); return; }
    var d = e.target.closest('[data-borra]');
    if (d) { manda({ k: d.getAttribute('data-borra'), op: 'del' }, 'menu_sep'); return; }
    var p = e.target.closest('[data-pieza]');
    if (p) manda({ k: p.getAttribute('data-pieza'), menu: p.getAttribute('data-menu'), pos: 9999, ver: '1' });
  });

  listas.forEach(function (ol) {
    ol.classList.add('dnd');
    // flechas: mueven la pieza un puesto dentro de su menú
    ol.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mueve]');
      if (!b || b.disabled) return;
      var li = b.closest('li');
      if (!li || !ol.contains(li)) return;
      var i = posicion(li), j = b.getAttribute('data-mueve') === 'up' ? i - 1 : i + 1;
      if (j < 0 || j >= ol.querySelectorAll('li').length) return;
      manda({ k: li.dataset.k, menu: grupo(li), pos: j });
    });
    // casilla: se ve o no se ve. La clave va en el propio value y no hay nombre de campo: no viaja en ningún formulario.
    ol.addEventListener('change', function (e) {
      var c = e.target;
      if (!c || c.type !== 'checkbox') return;
      var li = c.closest('li');
      if (!li) return;
      manda({ k: li.dataset.k, ver: c.checked ? '1' : '0' });
    });
    ol.addEventListener('dragstart', function (e) {
      var li = e.target.closest('li');
      if (!li) return;
      arrastrada = li;
      origen = ol;
      antes = foto();
      li.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', li.dataset.k); } catch (x) {}
    });
    ol.addEventListener('dragover', function (e) {
      if (!arrastrada) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'move';
      // a otro menú solo se pasa si se suelta ahí: rozar la lista de al lado no mueve nada
      if (ol !== origen) { listas.forEach(function (o) { o.classList.toggle('dropover', o === ol); }); return; }
      listas.forEach(function (o) { o.classList.remove('dropover'); });
      var li = e.target.closest('li');
      if (!li || li === arrastrada) return;
      var r = li.getBoundingClientRect();
      ol.insertBefore(arrastrada, (e.clientY - r.top) > r.height / 2 ? li.nextSibling : li);
    });
    ol.addEventListener('drop', function (e) {
      if (!arrastrada) return;
      e.preventDefault();
      if (ol !== origen) {   // soltada en otro menú: entra en el hueco donde se suelta
        var li = e.target.closest('li');
        if (li) {
          var r = li.getBoundingClientRect();
          ol.insertBefore(arrastrada, (e.clientY - r.top) > r.height / 2 ? li.nextSibling : li);
        } else ol.appendChild(arrastrada);
      } else if (!e.target.closest('li')) ol.appendChild(arrastrada);   // al hueco de la lista: al final
    });
    ol.addEventListener('dragend', function () {
      listas.forEach(function (o) { o.classList.remove('dropover'); });
      if (!arrastrada) return;
      arrastrada.classList.remove('dragging');
      var li = arrastrada, ahora = foto(), igual = true;
      arrastrada = null;
      origen = null;
      Object.keys(antes || {}).forEach(function (g) { if ((antes[g] || '') !== (ahora[g] || '')) igual = false; });
      antes = null;
      if (igual) return;   // soltarla donde estaba no manda nada
      manda({ k: li.dataset.k, menu: grupo(li), pos: posicion(li) });
    });
  });
})();
var pista = document.getElementById('pista');
if (pista && pista.dataset.t) {
  /* /mi-columna: el ancho real de la ventana, junto a la pista de la columna. Sirve para saber por qué no se ven las cajas:
   * si el número no llega al ancho que pide la skin, es la ventana; si llega, es «sin distracciones» o el zoom. */
  var pintaPista = function () {
    pista.textContent = pista.dataset.t.replace('%d', Math.round(window.innerWidth));
  };
  pintaPista();
  window.addEventListener('resize', pintaPista);
}

/* El editor también vive dentro de un <details> en /perfil?tab=aspecto (27/11/2026): si se llega con #menus o #colsel en
 * la dirección, se abre para que se vea lo que se ha pedido. Y al revés: el ancla del guardado no abre nada por sí sola. */
(function () {
  var id = (location.hash || '').replace('#', '');
  if (!id) return;
  var d = document.getElementById(id);
  if (!d) return;
  while (d && d.tagName !== 'DETAILS') d = d.parentElement;
  if (d) d.open = true;
})();

/* En la pestaña «Aspecto» los bloques plegables («Skin», «Barra lateral y menús») están dentro del único formulario de la
 * pestaña, que tiene su «Guardar» al final: al guardar se recarga la página y, sin esto, se cerraría lo que estabas tocando.
 * Se recuerda en esta pestaña del navegador (sessionStorage) cuáles estaban abiertos (27/11/2026). */
(function () {
  var cajas = document.querySelectorAll('details.editbox[id]');
  for (var i = 0; i < cajas.length; i++) {
    (function (d) {
      var clave = 'ddd-abierto-' + d.id;
      try { if (sessionStorage.getItem(clave) === '1') d.open = true; } catch (x) {}
      d.addEventListener('toggle', function () {
        try { sessionStorage.setItem(clave, d.open ? '1' : ''); } catch (x) {}
      });
    })(cajas[i]);
  }
})();

/* Pestaña «Aspecto» del perfil: allí no hay botón de guardar (va en <noscript>). Lo que se toca se guarda solo y
 * después la página se recarga en el mismo sitio: casi todo lo que se guarda lo pinta el servidor (la skin, la colocación del
 * menú, las cajas de la columna, los menús de arriba), así que sin recargar el cambio no se vería. Los desplegables vuelven
 * a abrirse solos (sessionStorage, más arriba) y el navegador conserva la posición del scroll (27/11/2026). */
(function () {
  var form = document.querySelector('form[data-auto]');
  if (!form) return;
  var aviso = document.getElementById('autoguardado');
  var enCurso = false, espera = null;
  function dice(txt) {
    if (!aviso || !txt) return;
    aviso.textContent = txt;
    aviso.hidden = false;
    clearTimeout(dice._t);
    dice._t = setTimeout(function () { aviso.hidden = true; }, 4000);
  }
  function guarda() {
    if (enCurso) return;
    enCurso = true;
    // Las piezas de los menús ya no van en este formulario: cada una se guarda sola con `menu_pieza` (refactor 27/11/2026).
    var fd = new FormData(form);
    fetch(form.getAttribute('action') || location.href, {
      method: 'POST', body: fd, credentials: 'same-origin', redirect: 'manual'
    }).then(function () {
      location.reload();
    }, function () {
      enCurso = false;
      dice(form.dataset.fallo);
    });
  }
  window.dddGuardarPronto = function () { clearTimeout(espera); espera = setTimeout(guarda, 400); };
  form.addEventListener('change', function (e) {
    var t = e.target;
    if (!t) return;
    if (t.closest && t.closest('[data-menu-edit]')) return;   // las piezas de los menús van sueltas, no con este formulario
    if (t.tagName === 'SELECT' || t.type === 'checkbox' || t.type === 'radio') window.dddGuardarPronto();
  });
})();
