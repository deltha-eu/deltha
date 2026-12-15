/* Registro de moderación (/moderacion?t=registro): ventanas emergentes, copiar y filtros que se aplican solos.
   Va en fichero externo porque la CSP del sitio (script-src 'self') bloquea los scripts en línea. */
(function () {
  // «Ver» / «Ver elemento»: abre el <dialog> asociado.
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.modlog-ver');
    if (!b) return;
    var d = document.getElementById(b.getAttribute('data-dialog'));
    if (d && d.showModal) d.showModal();
  });

  document.querySelectorAll('dialog.modmodal').forEach(function (d) {
    d.addEventListener('click', function (e) { if (e.target === d) d.close(); });   // clic fuera (en el fondo) = cerrar
    d.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { d.close(); }); });
    d.querySelectorAll('[data-copy]').forEach(function (b) {
      b.addEventListener('click', function () {
        var el = document.getElementById(b.getAttribute('data-copy'));
        if (!el) return;
        var txt = el.textContent, orig = b.textContent, copied = b.getAttribute('data-copied') || orig;
        var done = function () { b.textContent = copied; setTimeout(function () { b.textContent = orig; }, 1400); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(txt).then(done, done);
        else done();
      });
    });
  });

  // Filtros: el tipo y la fecha se aplican al cambiar; quién, al dejar de escribir o con Enter.
  var f = document.querySelector('form.filtros-reg');
  if (!f) return;
  var t = null, env = function () { f.submit(); };
  f.querySelectorAll('select, input[type=date]').forEach(function (el) {
    el.addEventListener('change', env);
  });
  f.querySelectorAll('input[type=search], input[type=text]').forEach(function (el) {
    el.addEventListener('input', function () { clearTimeout(t); t = setTimeout(env, 700); });
    el.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(t); env(); } });
  });
})();
