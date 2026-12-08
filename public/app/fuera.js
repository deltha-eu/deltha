/* Deltha — enlaces que salen de Deltha, en una pestaña nueva. Solo se carga a quien lo ha marcado en su perfil (Lectura,
   users.ext_blank, migra-229). «Salir» es un enlace a otro dominio o una salida contada (/ir, /ir-fuente), que redirige al medio.
   Se decide al pulsar, asi vale tambien para lo que llega despues (Chat, votos sin recargar). Nunca se pone noreferrer: /ir y
   /ir-fuente cuentan el clic solo si llega con el Referer de Deltha. Sin JS, los enlaces abren aqui, como siempre. Sin dependencias; defer. */
document.addEventListener('click', function (e) {
  var a = e.target.closest && e.target.closest('a[href]');
  if (!a || a.target || a.hasAttribute('download')) return;
  var u;
  try { u = new URL(a.href, location.href); } catch (err) { return; }
  if (u.protocol !== 'http:' && u.protocol !== 'https:') return;
  var sinW = function (h) { return h.replace(/^www\./, ''); };
  var sale = sinW(u.hostname) !== sinW(location.hostname) || /^\/ir(-fuente)?(\.php)?$/.test(u.pathname);
  if (!sale) return;
  a.target = '_blank';
  if (!/\bnoopener\b/.test(a.rel)) a.rel = (a.rel ? a.rel + ' ' : '') + 'noopener';
}, true);
