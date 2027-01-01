/* Publicidad (migra-246): avisa a este mismo sitio (/vt.php) de qué anuncios han entrado de verdad en pantalla (una vez por
   anuncio y página, cuando se ve al menos la mitad) y de cuándo se pulsa uno. Sin cookies y sin ningún dato de quien lee. */
(function () {
  var u = '/vt.php', q = [], s = {}, t, n = navigator, e = document.querySelectorAll('[data-vt]');
  if (!e.length || !n.sendBeacon) return;
  function f() { if (q.length) { n.sendBeacon(u, new URLSearchParams({ a: q.join(',') })); q = []; } }
  function v(x) { var k = x.getAttribute('data-vt'); if (s[k]) return; s[k] = 1; q.push(k); clearTimeout(t); t = setTimeout(f, 800); }
  if ('IntersectionObserver' in window) {
    var o = new IntersectionObserver(function (l) { l.forEach(function (i) { if (i.isIntersecting) { v(i.target); o.unobserve(i.target); } }); }, { threshold: .5 });
    e.forEach(function (x) { o.observe(x); });
  } else e.forEach(function (x) { if (x.offsetParent !== null) v(x); });
  function c(ev) { var a = ev.target.closest && ev.target.closest('a'); if (a && (ev.type === 'click' || ev.button === 1)) n.sendBeacon(u, new URLSearchParams({ b: this.getAttribute('data-vt') })); }
  e.forEach(function (x) { x.addEventListener('click', c, true); x.addEventListener('auxclick', c, true); });
  addEventListener('pagehide', f);
})();
