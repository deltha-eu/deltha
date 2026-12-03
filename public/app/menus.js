/* Barra superior (skins con reparto propio): los desplegables <details> del menú de herramientas y del de la cuenta se
 * cierran al pulsar fuera de ellos o con Escape. Sin JS se cierran volviendo a pulsar el resumen, como cualquier <details>. */
(function () {
  var sel = '.menubar details.menu-cuenta, .menubar details.menu-user';
  function cierra(excepto) {
    document.querySelectorAll(sel + '[open]').forEach(function (d) {
      if (d !== excepto) d.open = false;
    });
  }
  document.addEventListener('click', function (e) {
    var dentro = e.target.closest ? e.target.closest(sel) : null;   // dentro de uno: se queda abierto; fuera: se cierran todos
    cierra(dentro);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') cierra(null);
  });
})();
