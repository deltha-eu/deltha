// Votar, guardar, seguir un medio o comentar recarga la pagina (POST + redireccion) y el navegador la abre por el ancla, arriba:
// el scroll «sube». Aqui el formulario avisa de que hay JS (js=1), se guarda donde estabas y se vuelve ahi al cargar; si el
// servidor redirige con ancla (#cN, el comentario recien publicado), manda el ancla y la vista se centra en ese comentario.
// Sin JS, manda el ancla como siempre.
(function () {
  var K = 'ddd-scroll', url = location.pathname;   // solo la ruta: el chat vuelve con ?ok=1
  // Votar, sol/lagrima y guardar (10/10/2026): sin recargar. Se envia con fetch (ajax=1), el servidor devuelve solo el widget
  // actualizado y se cambia en su sitio: ni parpadeo ni salto. Si falla (red, sesion caducada), se envia como siempre.
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f.matches('form.vote, form.cvote, form.fav, form.ocultar:not(.mostrar)') || !window.fetch || !window.FormData) return;   // ocultar un envío (migra-230): el aviso con «deshacer» ocupa el sitio de la tarjeta; «mostrar de nuevo» recarga
    if (f.matches('form.fav') && location.pathname.indexOf('/favoritos') === 0) return;   // ahi el post quitado debe desaparecer: recarga normal
    if (f.dataset.busy) { e.preventDefault(); return; }
    var btn = e.submitter, fd = new FormData(f);
    if (btn && btn.name) fd.append(btn.name, btn.value);
    fd.append('ajax', '1');
    e.preventDefault(); f.dataset.busy = '1'; f.style.opacity = '.55';
    fetch(f.action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok || (r.headers.get('content-type') || '').indexOf('text/html') < 0) throw 0; return r.text(); })
      .then(function (html) {
        html = html.trim();
        if (!html || html.indexOf('<!') === 0 || html.indexOf('<html') === 0) throw 0;   // una pagina entera (login, error): no es el widget
        var t = document.createElement('div'); t.innerHTML = html;
        var n = t.firstElementChild;
        if (!n) throw 0;
        if (n.matches('.notice.oculto')) { (f.closest('article.post') || f).replaceWith(n); try { sessionStorage.removeItem(K); } catch (_) {} return; }   // envío ocultado: fuera la tarjeta entera
        f.replaceWith(n);
        if (n.matches('form.fav')) {   // en el hilo, el cuadro de etiquetas del favorito (migra-224) se enseña al guardar y se esconde al quitar
          var ft = document.getElementById('favtags-' + (fd.get('id') || ''));
          if (ft) {
            var on = n.classList.contains('on'), d = ft.querySelector('details'), inp = ft.querySelector('input[name="tags"]');
            ft.hidden = !on;
            if (on) { if (d) d.open = true; }   // recién guardado: el cuadro abierto, para etiquetar en el momento
            else {   // al quitar el favorito se van sus etiquetas: fuera las fichas y lo escrito
              Array.prototype.forEach.call(ft.querySelectorAll('a.etq'), function (a) { a.remove(); });
              if (inp) inp.value = '';
            }
          }
        }
        try { sessionStorage.removeItem(K); } catch (_) {}   // no hubo recarga: el punto guardado ya no hace falta (ver el clic en enlaces, abajo)
      })
      .catch(function () {   // recarga clasica, conservando el boton pulsado (v=1|-1), que submit() no envia
        delete f.dataset.busy; f.style.opacity = '';
        if (btn && btn.name && !f.querySelector('input[name="' + btn.name + '"]')) { var h = document.createElement('input'); h.type = 'hidden'; h.name = btn.name; h.value = btn.value; f.appendChild(h); }
        HTMLFormElement.prototype.submit.call(f);
      });
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f.matches('form.vote, form.cvote, form.fav, form.ocultar, form.seguir, form#responder, form#escribir')) return;
    if (!f.querySelector('input[name="js"]')) { var i = document.createElement('input'); i.type = 'hidden'; i.name = 'js'; i.value = '1'; f.appendChild(i); }
    try { sessionStorage.setItem(K, JSON.stringify({ u: url, y: window.scrollY, t: Date.now() })); } catch (_) {}
  }, true);
  // «responder» en el chat es un enlace (?r=N): el cuadro se pinta bajo el mensaje, asi que se guarda el sitio y se va sin ancla
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a.replylink');
    if (!a || a.hasAttribute('data-parent') || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;   // data-parent: responder en un hilo lo lleva app/citar.js
    try { sessionStorage.setItem(K, JSON.stringify({ u: url, y: window.scrollY, t: Date.now() })); } catch (_) {}
    e.preventDefault(); location.href = a.href.split('#')[0];
  });
  // (17/11/2026) Un punto guardado solo vale para la recarga del propio formulario. Votar o guardar por fetch no recarga, asi que
  // el punto se quedaba vivo 15 s y el siguiente enlace a la misma ruta (pasar de pagina en el radar: /radar?p=2) abria la pagina
  // nueva a esa altura, abajo, en vez de arriba. Cualquier enlace que no sea «responder» lo descarta.
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href]');
    if (!a || a.matches('a.replylink')) return;
    try { sessionStorage.removeItem(K); } catch (_) {}
  }, true);
  // (19/10/2026) Antes se ponia scrollRestoration = 'manual' siempre y el navegador dejaba de volver al sitio al pulsar «atras»:
  // cada vuelta a la portada empezaba arriba. Ahora solo se toma el mando cuando hay un punto guardado (justo tras votar, guardar,
  // comentar o responder) y se devuelve al navegador en cuanto se ha colocado la pagina.
  // (03/12/2026) Al publicar un comentario (o al llegar por un enlace a #cN) la vista se centra en ese comentario. Manda sobre el
  // punto guardado: si no, se volveria al sitio donde estaba el formulario y el comentario nuevo quedaba fuera de la pantalla.
  var cFocus = /^#c\d+$/.test(location.hash) ? document.getElementById(location.hash.slice(1)) : null;
  var centrar = function () {
    if (!cFocus) return;
    // un comentario mas alto que la pantalla se lee desde arriba (el CSS ya le pone scroll-margin-top); uno corto, centrado
    cFocus.scrollIntoView({ block: cFocus.getBoundingClientRect().height > window.innerHeight * 0.8 ? 'start' : 'center' });
  };
  if (cFocus) {
    try { sessionStorage.removeItem(K); } catch (_) {}
    if ('scrollRestoration' in history) history.scrollRestoration = 'auto';
    centrar();
    window.addEventListener('load', function () { centrar(); setTimeout(centrar, 50); }, { once: true });
  } else {
    var s = null;
    try { s = JSON.parse(sessionStorage.getItem(K) || 'null'); sessionStorage.removeItem(K); } catch (_) {}
    if (s && s.u === url && Date.now() - s.t <= 15000) {
      if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
      var go = function () { window.scrollTo({ top: s.y, left: 0, behavior: 'instant' }); };
      go(); requestAnimationFrame(go);
      window.addEventListener('load', function () { go(); setTimeout(go, 0); setTimeout(function () { go(); if ('scrollRestoration' in history) history.scrollRestoration = 'auto'; }, 100); }, { once: true });
    } else if ('scrollRestoration' in history) {
      history.scrollRestoration = 'auto';
    }
  }
  // un enlace a otro comentario de la misma pagina («Citado en», avisos) tambien se centra sin recargar
  window.addEventListener('hashchange', function () {
    cFocus = /^#c\d+$/.test(location.hash) ? document.getElementById(location.hash.slice(1)) : null;
    centrar();
    setTimeout(centrar, 50);
  });

  // la × de los avisos de ayuda (migra-181): se guarda con fetch (js=1 → 204) y se quita el aviso en el sitio; sin JS, el enlace recarga
  document.addEventListener('click', function (e) {
    var a = e.target.closest('.notice.ayuda a.x');
    if (!a || !window.fetch) return;
    e.preventDefault();
    var p = a.closest('.notice'); p.style.transition = 'opacity .2s'; p.style.opacity = '0';
    setTimeout(function () { p.remove(); }, 200);
    fetch(a.href + '&js=1', { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }).catch(function () {});
  });
})();
