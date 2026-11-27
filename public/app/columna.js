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
  var arrastrada = null;

  function sincroniza(li, grupo) {
    if (!grupo) return;
    var oculto = li.querySelector('input[type="hidden"]');
    if (oculto) oculto.name = 'mw[' + grupo + '][]';
    var sel = li.querySelector('select');
    if (sel) sel.value = grupo;
    var bs = li.querySelectorAll('.mv button');
    for (var i = 0; i < bs.length; i++) bs[i].value = bs[i].value.replace(/^(up|down):[a-z]+:/, '$1:' + grupo + ':');
  }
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
    // las flechas mueven la fila sin recargar, igual que en las cajas: se guarda al pulsar «Guardar» (27/11/2026)
    ol.addEventListener('click', function (e) {
      var b = e.target.closest('.mv button');
      if (!b) return;
      e.preventDefault();
      if (dddMueve(b.closest('li'), b.value.indexOf('up:') === 0)) flechas();
    });
    ol.addEventListener('dragstart', function (e) {
      var li = e.target.closest('li');
      if (!li) return;
      arrastrada = li;
      li.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', li.dataset.k); } catch (x) {}
    });
    ol.addEventListener('dragover', function (e) {
      if (!arrastrada) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'move';
      listas.forEach(function (o) { o.classList.toggle('dropover', o === ol); });
      var li = e.target.closest('li');
      if (!li || li === arrastrada) return;
      var r = li.getBoundingClientRect();
      ol.insertBefore(arrastrada, (e.clientY - r.top) > r.height / 2 ? li.nextSibling : li);
    });
    ol.addEventListener('drop', function (e) {
      if (!arrastrada) return;
      e.preventDefault();
      if (!e.target.closest('li')) ol.appendChild(arrastrada);   // al hueco de la lista: al final
    });
    ol.addEventListener('dragend', function () {
      listas.forEach(function (o) { o.classList.remove('dropover'); });
      if (!arrastrada) return;
      arrastrada.classList.remove('dragging');
      sincroniza(arrastrada, arrastrada.parentNode.dataset.grupo || '');
      arrastrada = null;
      flechas();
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

/* Pestaña «Aspecto» del perfil: allí no hay botón de guardar (va en <noscript>). Lo que se toca se guarda solo: los
 * selectores y el orden con fetch, sin recargar ni perder el sitio; la skin sí recarga, porque hay que pintarla. Un aviso
 * pequeño dice «Guardado.» (27/11/2026). */
(function () {
  var form = document.querySelector('form[data-auto]');
  if (!form) return;
  var aviso = document.getElementById('autoguardado');
  var enCurso = false, otraVez = false, espera = null;
  function dice(txt) {
    if (!aviso || !txt) return;
    aviso.textContent = txt;
    aviso.hidden = false;
    clearTimeout(dice._t);
    dice._t = setTimeout(function () { aviso.hidden = true; }, 1600);
  }
  function guarda() {
    if (enCurso) { otraVez = true; return; }
    enCurso = true;
    fetch(form.getAttribute('action') || location.href, {
      method: 'POST', body: new FormData(form), credentials: 'same-origin', redirect: 'manual'
    }).then(function () { dice(form.dataset.ok); }, function () { dice(form.dataset.fallo); })
      .then(function () {
        enCurso = false;
        if (otraVez) { otraVez = false; setTimeout(guarda, 200); }
      });
  }
  window.dddGuardarPronto = function () { clearTimeout(espera); espera = setTimeout(guarda, 400); };
  form.addEventListener('change', function (e) {
    var t = e.target;
    if (!t) return;
    if (t.name === 'skin') { form.submit(); return; }   // la skin hay que verla: recarga y ya se guarda en el POST
    if (t.tagName === 'SELECT' || t.type === 'checkbox' || t.type === 'radio') window.dddGuardarPronto();
  });
})();
