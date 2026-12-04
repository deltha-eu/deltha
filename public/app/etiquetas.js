// Etiquetas de los favoritos (migra-224): pulsar una de las «más usadas» la añade al cuadro, sin repetirla. Sin JS se escriben a mano.
(function () {
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.favtags button[data-etq]');
    if (!b) return;
    var box = b.closest('.favtags'), inp = box && box.querySelector('input[name="tags"]');
    if (!inp) return;
    var n = b.getAttribute('data-etq'), ya = inp.value.split(/[,;]/).map(function (x) { return x.trim().toLowerCase(); });
    if (ya.indexOf(n.toLowerCase()) < 0) inp.value = inp.value.trim().replace(/[,;]\s*$/, '') + (inp.value.trim() ? ', ' : '') + n;
    b.hidden = true;
    inp.focus();
  });
})();
