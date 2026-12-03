/* Menú superior en las skins clásicas (03/12/2026): solo en pantallas de ordenador. La página lleva data-menu-pc en <html>
 * y trae la barra superior y, además, la cabecera y el muelle de siempre; aquí se pone data-menu="top" cuando la ventana
 * llega a 1300 px (el ancho en que esas skins pintan la columna izquierda) y se quita por debajo. Va sin defer y lo primero
 * del <head> para que no haya salto al cargar. Sin JS se queda el diseño de siempre, sin la columna izquierda. */
(function () {
  var d = document.documentElement;
  if (!d.hasAttribute('data-menu-pc') || !window.matchMedia) return;
  var m = window.matchMedia('(min-width: 1300px)');
  function pon() { if (m.matches) d.setAttribute('data-menu', 'top'); else d.removeAttribute('data-menu'); }
  pon();
  if (m.addEventListener) m.addEventListener('change', pon); else if (m.addListener) m.addListener(pon);
})();
