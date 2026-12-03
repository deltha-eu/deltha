/* Editor de «Barra lateral y menús» (/perfil?tab=aspecto): arrastrar, las flechas y los separadores solo mueven las filas
 * del DOM; lo que se guarda viaja en el formulario de la pestaña y se manda con su «Guardar» (02/12/2026: se quitó el
 * guardado automático, que recargaba la página a media interacción y hacía desmarcar la pieza de al lado).
 * Campos ocultos que se envían:
 *   cajas de la derecha:  w[] (orden) y on[k] (marcadas)
 *   menús:                mw[grupo][] (orden de cada lista), ver[k] (marcadas) y menu[k] (menú de destino)
 *   menú de la izquierda: rw[] (orden) y ron[k] (marcadas)
 * Al mover una fila de menú se resincronizan sus campos, porque puede cambiar de lista. Sin JS quedan el desplegable de
 * destino y las flechas, que mandan el formulario. */

/* Mueve una fila un puesto dentro de su lista. Devuelve true si la ha movido. */
function dddMueve(li, arriba) {
  var otro = arriba ? li.previousElementSibling : li.nextElementSibling;
  if (!otro) return false;
  var ol = li.parentNode;
  if (arriba) ol.insertBefore(li, otro); else ol.insertBefore(otro, li);
  return true;
}

/* Cajas de la derecha (#colsel) y menú de la izquierda (#railsel): listas simples, el orden que se guarda es el del DOM y
 * las marcadas son sus casillas. */
['colsel', 'railsel'].forEach(function (id) {
  var ol = document.getElementById(id);
  if (!ol) return;
  ol.classList.add('dnd');
  var dragging = null;

  function flechas() {   // la primera no sube, la última no baja
    var lis = ol.children;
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
    e.preventDefault();   // las flechas son «submit» para quien no tiene JS; con JS solo mueven
    mover(b.closest('li'), b.value.indexOf('up:') !== -1);   // up:… (cajas) y rup:… (menú de la izquierda)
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
    ol.insertBefore(dragging, (e.clientY - r.top) > r.height / 2 ? li.nextSibling : li);
  });
  ol.addEventListener('drop', function (e) { e.preventDefault(); });
  ol.addEventListener('dragend', function () {
    if (dragging) dragging.classList.remove('dragging');
    dragging = null;
    flechas();
  });
  flechas();
});

/* Menús: tres listas (ol.menulist[data-grupo]) y una fila puede pasar de una a otra. Después de cada movimiento se
 * resincronizan los campos de la fila: mw[grupo][] (su lista), menu[k] (el desplegable de destino) y las flechas
 * (up|down:grupo:clave). */
(function () {
  var listas = [].slice.call(document.querySelectorAll('ol.menulist[data-grupo]'));
  if (!listas.length) return;
  var plantilla = document.getElementById('sepplantilla');
  var arrastrada = null, origen = null;

  function sincroniza() {
    listas.forEach(function (ol) {
      var g = ol.dataset.grupo;
      var lis = ol.children;
      for (var i = 0; i < lis.length; i++) {
        var li = lis[i], k = li.dataset.k;
        var oc = li.querySelector('input[type=hidden][name^="mw["]');
        if (oc) oc.name = 'mw[' + g + '][]';
        var sel = li.querySelector('select[name^="menu["]');
        if (sel) sel.value = g;
        var b = li.querySelectorAll('.mv button');
        if (b[0]) { b[0].value = 'up:' + g + ':' + k; b[0].disabled = i === 0; }
        if (b[1]) { b[1].value = 'down:' + g + ':' + k; b[1].disabled = i === lis.length - 1; }
      }
    });
  }

  function sepLibre() {   // sep1, sep2… sin repetir ninguno de los que ya hay en pantalla
    var max = 0;
    listas.forEach(function (ol) {
      for (var i = 0; i < ol.children.length; i++) {
        var m = /^sep(\d+)$/.exec(ol.children[i].dataset.k || '');
        if (m) max = Math.max(max, parseInt(m[1], 10));
      }
    });
    return 'sep' + (max + 1);
  }
  function anadeSep(g) {   // clona el molde del final del editor (los textos van traducidos desde PHP)
    var ol = document.querySelector('ol.menulist[data-grupo="' + g + '"]');
    if (!ol || !plantilla) return;
    var li = plantilla.content.firstElementChild.cloneNode(true);
    li.dataset.k = sepLibre();
    li.querySelector('input[type=hidden]').value = li.dataset.k;
    ol.appendChild(li);
    sincroniza();
  }

  // separadores: «Añadir separador» y la × de cada fila (se guardan al pulsar «Guardar»)
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sep]');
    if (b) { anadeSep(b.getAttribute('data-sep')); return; }
    var x = e.target.closest('.sepdel');
    if (x) { var li = x.closest('li'); if (li) { li.parentNode.removeChild(li); sincroniza(); } }
  });

  listas.forEach(function (ol) {
    ol.classList.add('dnd');
    ol.addEventListener('click', function (e) {
      var b = e.target.closest('.mv button');
      if (!b || b.disabled) return;
      var li = b.closest('li');
      if (!li) return;
      e.preventDefault();   // con JS solo mueve; sin JS el botón manda el formulario
      if (dddMueve(li, b.value.indexOf('up:') !== -1)) {
        sincroniza();
        li.classList.add('moved'); setTimeout(function () { li.classList.remove('moved'); }, 350);
      }
    });
    ol.addEventListener('dragstart', function (e) {
      var li = e.target.closest('li');
      if (!li) return;
      arrastrada = li;
      origen = ol;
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
      var li = e.target.closest('li');
      if (li && li !== arrastrada) {
        var r = li.getBoundingClientRect();
        ol.insertBefore(arrastrada, (e.clientY - r.top) > r.height / 2 ? li.nextSibling : li);
      } else if (ol !== origen) ol.appendChild(arrastrada);   // soltada en otra lista, en su hueco: al final
    });
    ol.addEventListener('dragend', function () {
      listas.forEach(function (o) { o.classList.remove('dropover'); });
      if (!arrastrada) return;
      arrastrada.classList.remove('dragging');
      arrastrada = null;
      origen = null;
      sincroniza();
    });
  });
  sincroniza();
})();

/* El ancho real de la ventana, junto a la pista de la columna. Sirve para saber por qué no se ven las cajas: si el número
 * no llega al ancho que pide la skin, es la ventana; si llega, es «sin distracciones» o el zoom. */
var pista = document.getElementById('pista');
if (pista && pista.dataset.t) {
  var pintaPista = function () {
    pista.textContent = pista.dataset.t.replace('%d', Math.round(window.innerWidth));
  };
  pintaPista();
  window.addEventListener('resize', pintaPista);
}

/* El editor vive dentro de un <details> en /perfil?tab=aspecto: si se llega con #menus o #colsel en la dirección, se abre
 * para que se vea lo que se ha pedido. */
(function () {
  var id = (location.hash || '').replace('#', '');
  if (!id) return;
  var d = document.getElementById(id);
  if (!d) return;
  while (d && d.tagName !== 'DETAILS') d = d.parentElement;
  if (d) d.open = true;
})();

/* Los desplegables abiertos se recuerdan en esta pestaña del navegador (sessionStorage): al guardar se recarga la página y,
 * sin esto, se cerraría lo que estabas tocando. */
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
