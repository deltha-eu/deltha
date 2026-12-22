/* /x — borradores para X (migra-238): cuenta los caracteres que quedan según el texto y la mención, apaga «Abrir en X» si no cabe
   y quita el borrador de la lista al confirmarlo (el redactor de X se abre en otra pestaña). */
document.querySelectorAll('form.xb').forEach(function (f) {
  var t = f.elements.texto, a = f.elements.handle, n = f.querySelector('.xn'), b = f.querySelector('button[value=publicar]');
  function cuenta() {
    var h = a.value.trim().replace(/^@/, ''), via = f.dataset.via;
    var cola = h ? 1 + (via ? via.length + 1 : 0) + 1 + h.length : 0;
    var queda = +f.dataset.max - +f.dataset.url - 1 - cola - Array.from(t.value.trim()).length;
    n.textContent = queda >= 0 ? 'quedan ' + queda + ' caracteres' : 'sobran ' + (-queda) + ' caracteres';
    n.style.color = queda < 0 ? '#b32d2e' : '';
    b.disabled = queda < 0;
  }
  t.addEventListener('input', cuenta); a.addEventListener('input', cuenta); cuenta();
  f.addEventListener('submit', function (e) {
    if (e.submitter && e.submitter.value === 'publicar') setTimeout(function () { f.remove(); }, 400);   // el redactor de X se abre en otra pestaña; aquí el borrador ya está confirmado
  });
});
