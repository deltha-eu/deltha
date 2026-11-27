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

/* Menús (/mi-columna): arrastrar una pieza dentro de su menú o a otro (Principal / Herramientas / Usuario) por el asa.
 * Al soltar se sincronizan la casilla oculta (w[grupo][]), el desplegable de destino y los botones ↑/↓ de esa pieza,
 * para que «Guardar» mande el menú nuevo. Sin JS quedan el desplegable y las flechas, que es el camino de siempre. */
(function () {
  var listas = [].slice.call(document.querySelectorAll('ol.menulist[data-grupo]'));
  if (!listas.length) return;
  var arrastrada = null, origen = null, antes = null;
  /* Menús que se han tocado en esta página: al guardar solo se mandan esos. Si se mandaran los tres siempre, una pestaña
   * abierta hace rato devolvería los otros menús a como estaban en ella (pasó el 27/11/2026: al mover una pieza
   * «reaparecían» en Principal las que se habían pasado a Herramientas en otra pestaña). */
  window.dddMenuTocado = {};
  function toca(grupo) { if (grupo) window.dddMenuTocado[grupo] = true; }
  // foto de las listas: piezas en orden y si están marcadas. Sirve para no guardar cuando el arrastre no cambia nada.
  function estado() {
    var e = {};
    listas.forEach(function (o) {
      e[o.dataset.grupo] = [].map.call(o.querySelectorAll('li'), function (l) {
        var c = l.querySelector('input[type="checkbox"]');
        return l.dataset.k + (c && !c.checked ? '-' : '+');
      }).join(',');
    });
    return e;
  }

  function sincroniza(li, grupo) {
    if (!grupo) return;
    var oculto = li.querySelector('input[type="hidden"]');
    if (oculto) oculto.name = 'mw[' + grupo + '][]';
    var sel = li.querySelector('select');
    if (sel) sel.value = grupo;
    var bs = li.querySelectorAll('.mv button');
    for (var i = 0; i < bs.length; i++) bs[i].value = bs[i].value.replace(/^(up|down):[a-z]+:/, '$1:' + grupo + ':');
  }
  function listaDe(grupo) { return listas.filter(function (o) { return o.dataset.grupo === grupo; })[0] || null; }
  function flechas() {   // la primera no sube y la última no baja, igual que en las cajas y en el rail
    listas.forEach(function (ol) {
      var lis = ol.querySelectorAll('li');
      for (var i = 0; i < lis.length; i++) {
        var b = lis[i].querySelectorAll('.mv button');
        if (b.length < 2) continue;
        b[0].disabled = i === 0;
        b[1].disabled = i === lis.length - 1;
      }
    });
  }

  listas.forEach(function (ol) {
    ol.classList.add('dnd');
    // las flechas mueven la fila sin recargar, igual que en las cajas: se guarda al soltar el dedo o el ratón
    ol.addEventListener('click', function (e) {
      var b = e.target.closest('.mv button');
      if (!b) return;
      e.preventDefault();
      if (dddMueve(b.closest('li'), b.value.indexOf('up:') === 0)) { flechas(); toca(ol.dataset.grupo); }
    });
    // el desplegable de destino (sin arrastre, o en pantallas táctiles): mueve la fila de verdad, para que la lista sea
    // siempre la que manda al guardar
    ol.addEventListener('change', function (e) {
      var t = e.target;
      if (!t) return;
      if (t.type === 'checkbox') { toca(ol.dataset.grupo); return; }
      if (t.tagName !== 'SELECT') return;
      var li = t.closest('li'), destino = t.value, desde = ol.dataset.grupo || '', otra = listaDe(destino);
      if (!li || !otra || destino === desde) return;
      otra.appendChild(li);
      sincroniza(li, destino);
      toca(desde); toca(destino);
      flechas();
      if (window.dddGuardarPronto) window.dddGuardarPronto();
    });
    ol.addEventListener('dragstart', function (e) {
      var li = e.target.closest('li');
      if (!li) return;
      arrastrada = li;
      origen = ol;
      antes = estado();
      li.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', li.dataset.k); } catch (x) {}
    });
    ol.addEventListener('dragover', function (e) {
      if (!arrastrada) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'move';
      /* A otro menú solo se pasa si se suelta ahí: antes la pieza saltaba en cuanto el puntero rozaba la lista de al lado
       * y se quedaba en el menú equivocado al ordenar (27/11/2026). */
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
        origen = ol;
      } else if (!e.target.closest('li')) ol.appendChild(arrastrada);   // al hueco de la lista: al final
      sincroniza(arrastrada, ol.dataset.grupo || '');
    });
    ol.addEventListener('dragend', function () {
      listas.forEach(function (o) { o.classList.remove('dropover'); });
      if (!arrastrada) return;
      arrastrada.classList.remove('dragging');
      sincroniza(arrastrada, arrastrada.parentNode.dataset.grupo || '');
      arrastrada = null;
      origen = null;
      flechas();
      /* Si se suelta donde estaba, no se guarda nada: se compara con cómo estaban las listas al empezar y solo se marca
       * (y se envía) el menú que de verdad ha cambiado. Así coger una pieza y dejarla es un no-op (27/11/2026). */
      var ahora = estado(), toca1 = false;
      listas.forEach(function (o) {
        var g = o.dataset.grupo;
        if (((antes || {})[g] || '') !== (ahora[g] || '')) { toca(g); toca1 = true; }
      });
      antes = null;
      if (!toca1) return;
      if (window.dddGuardarPronto) window.dddGuardarPronto();
    });
  });
  flechas();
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
    var fd = new FormData(form);
    /* Solo viaja lo que se ha tocado de los menús. Una pestaña abierta hace rato, o una lista que no se ha mirado,
     * no pisa lo demás: el servidor conserva lo que no llega (27/11/2026). */
    var tocado = window.dddMenuTocado || {};
    [].forEach.call(document.querySelectorAll('ol.menulist[data-grupo]'), function (ol) {
      if (tocado[ol.dataset.grupo]) return;
      [].forEach.call(ol.querySelectorAll('input[name], select[name]'), function (el) { fd.delete(el.getAttribute('name')); });
    });
    window.dddMenuTocado = {};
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
    if (t && (t.tagName === 'SELECT' || t.type === 'checkbox' || t.type === 'radio')) window.dddGuardarPronto();
  });
})();
