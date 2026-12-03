/* Menú superior, solo en pantallas de ordenador (03/12/2026). La página lleva data-menu-pc="<ancho>" en <html> y trae la barra
 * superior y, además, la cabecera, las pestañas y el muelle de siempre; aquí se pone data-menu="top" cuando la ventana llega a
 * ese ancho (1300 px en las skins clásicas, 1000 en las de reparto propio) y se quita por debajo, donde manda el diseño de
 * móvil y tableta de la skin. Va sin defer y lo primero del <head> para que no haya salto al cargar. Sin JS se queda el
 * diseño de siempre, sin la columna izquierda. */
(function () {
  var d = document.documentElement;
  if (!d.hasAttribute('data-menu-pc') || !window.matchMedia) return;
  var px = parseInt(d.getAttribute('data-menu-pc'), 10);
  if (!(px >= 600)) px = 1300;
  var m = window.matchMedia('(min-width: ' + px + 'px)');
  function pon() { if (m.matches) d.setAttribute('data-menu', 'top'); else d.removeAttribute('data-menu'); }
  pon();
  if (m.addEventListener) m.addEventListener('change', pon); else if (m.addListener) m.addListener(pon);
})();
