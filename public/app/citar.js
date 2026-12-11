/* Deltha — multicita (02/12/2026). Sin dependencias ni terceros.
   - «Citar» en un párrafo añade un bloque «> @Autor escribió: / > texto» al cuadro de comentario. El mismo botón otra vez lo quita.
   - «Responder» en la cabecera de un comentario solo enlaza la respuesta (parent), sin copiar texto.
   - Sin JS no hay nada de esto: los enlaces ?q=ID&p=N y ?r=ID recargan con la cita o el parent puestos (una por envío). */
(function () {
  'use strict';
  var form = document.getElementById('responder') || document.getElementById('escribir');   // hilos y Chat usan el mismo editor
  if (!form) return;
  var ta = form.querySelector('textarea[name="content"]');
  if (!ta) return;
  var bar = document.getElementById('composer-cites');
  var chips = document.getElementById('composer-citechips');
  var count = document.getElementById('composer-citecount');
  var parentBox = document.getElementById('composer-parent');
  var parentName = document.getElementById('composer-parent-name');
  var parentId = document.getElementById('composer-parent-id');
  var cites = [];   // [{key,id,p,who,head,block}] en orden de inserción; todas del mismo comentario/mensaje (el destino)
  var inChat = !!form.closest('.chat');
  var home = inChat ? form.closest('.chat') : (form.closest('.hilo') || form.parentNode);   // dónde vive la caja cuando no respondes a nadie
  var homeNext = form.nextElementSibling;   // y justo delante de qué nodo (al cancelar vuelve ahí)
  var startedWithTarget = !!(parentId && parentId.value);   // la caja ya venía con destino (?r= o ?q=): cancelar recarga como siempre

  function hidden(id) { return form.querySelector('input[data-cite-input="' + id + '"]'); }
  function citeKey(id, p) { return 'c' + id + 'p' + (p || 0); }   // una cita por PÁRRAFO, no por comentario (03/12/2026)
  function findCite(key) {
    for (var i = 0; i < cites.length; i++) if (cites[i].key === key) return i;
    return -1;
  }
  function dropCite(key) {
    var i = findCite(key);
    if (i < 0) return false;
    var id = cites[i].id;
    remove(cites[i].block);
    cites.splice(i, 1);
    // el campo cites[] es por comentario: solo se quita cuando ya no queda ningún párrafo suyo citado
    var left = false;
    for (var j = 0; j < cites.length; j++) if (cites[j].id === id) { left = true; break; }
    if (!left) {
      var inp = hidden(id);
      if (inp && inp.parentNode) inp.parentNode.removeChild(inp);
    }
    return true;
  }

  function ensureInput(id, who, head, block) {
    var inp = hidden(id);
    if (!inp) {
      inp = document.createElement('input');
      inp.type = 'hidden';
      inp.name = 'cites[]';
      inp.value = id;
      inp.setAttribute('data-cite-input', id);
      form.appendChild(inp);
    }
    inp.setAttribute('data-cite-who', who || '');
    inp.setAttribute('data-cite-head', head || '');
    inp.setAttribute('data-cite-block', block || '');
    return inp;
  }

  function blockFor(head, txt) {
    var lines = String(txt || '').split(/\r?\n/);
    var out = '> ' + head;
    for (var i = 0; i < lines.length; i++) out += '\n> ' + lines[i];
    return out + '\n\n';
  }

  function append(block) {
    var v = ta.value;
    if (v !== '' && !/\n\n$/.test(v)) v += (/\n$/.test(v) ? '\n' : '\n\n');
    ta.value = v + block;
  }

  function remove(block) {
    if (!block) return;
    var v = ta.value;
    var i = v.indexOf(block);
    if (i < 0) return;
    ta.value = (v.slice(0, i) + v.slice(i + block.length)).replace(/\n{3,}/g, '\n\n').replace(/^\n+/, '');
  }

  function updateCount() {
    var n = cites.length;
    if (bar) bar.hidden = n === 0;
    if (count && bar) {
      var pat = n === 1 ? (bar.getAttribute('data-one') || '%d') : (bar.getAttribute('data-many') || '%d');
      count.textContent = pat.replace('%d', n);
    }
    if (!chips) return;
    var cnt = {}, seen = {};
    cites.forEach(function (c) { cnt[c.id] = (cnt[c.id] || 0) + 1; });
    // solo se quitan las fichas: los campos ocultos cites[] que puso el servidor (?q=) viven aquí dentro (03/12/2026)
    Array.prototype.forEach.call(chips.querySelectorAll('.citechip'), function (el) { el.parentNode.removeChild(el); });
    cites.forEach(function (c) {
      seen[c.id] = (seen[c.id] || 0) + 1;
      var chip = document.createElement('span');
      chip.className = 'citechip';
      chip.appendChild(document.createTextNode((c.who || c.id) + (cnt[c.id] > 1 ? ' · ' + seen[c.id] : '')));
      var x = document.createElement('button');
      x.type = 'button';
      x.className = 'x';
      x.textContent = '×';
      x.setAttribute('data-cite-off', c.key);
      x.title = (bar && bar.getAttribute('data-quitar')) || 'quitar';
      x.setAttribute('aria-label', x.title);
      chip.appendChild(x);
      chips.appendChild(chip);
    });
  }

  function revealComposer() {
    var r = form.getBoundingClientRect();
    if (r.top < 0 || r.bottom > (window.innerHeight || 0)) form.scrollIntoView({ block: 'center' });
  }

  function setParent(id, who, art, doFocus) {
    if (!parentId) return;
    parentId.value = id || '';
    if (parentBox) parentBox.hidden = !id;
    if (parentName) parentName.textContent = who || '';
    // la caja sigue al comentario al que respondes y, al cancelar, vuelve a su sitio (03/12/2026)
    if (id && art) {
      if (form.previousElementSibling !== art) art.insertAdjacentElement('afterend', form);
      form.classList.add('inreply');
    } else if (!id) {
      if (homeNext && homeNext.parentNode) homeNext.parentNode.insertBefore(form, homeNext);   // vuelve a su sitio
      else if (form.parentNode !== home) home.appendChild(form);
      form.classList.remove('inreply');
    }
    if (doFocus) focusComposer();
    else revealComposer();
  }

  function clearCites() {   // al cambiar o cancelar la respuesta se van sus citas; el texto propio se queda (03/12/2026)
    for (var i = cites.length - 1; i >= 0; i--) remove(cites[i].block);
    cites = [];
    Array.prototype.forEach.call(form.querySelectorAll('input[data-cite-input]'), function (inp) { inp.parentNode.removeChild(inp); });
    updateCount();
  }

  function focusComposer() {
    try { ta.focus(); ta.selectionStart = ta.selectionEnd = ta.value.length; } catch (e) {}
    revealComposer();
  }

  document.addEventListener('click', function (e) {
    var el = e.target;
    if (!el || !el.closest) return;
    var a = el.closest('a.citebtn');
    if (a) {
      e.preventDefault();
      var id = a.getAttribute('data-cite') || '';
      var p = a.getAttribute('data-p') || '0';
      if (!id) return;
      var cur = parentId ? parentId.value : '';
      if (id !== cur) {   // otro comentario: se descarta lo citado del anterior y el editor se va con el nuevo (03/12/2026)
        clearCites();
        setParent(id, a.getAttribute('data-who') || '', a.closest('article'), false);
      }
      var key = citeKey(id, p);
      var added = !dropCite(key);
      if (added) {   // si ya estaba, el segundo toque lo quita
        var head = a.getAttribute('data-head') || '';
        var who = a.getAttribute('data-who') || '';
        var block = blockFor(head, a.getAttribute('data-txt') || '');
        append(block);
        cites.push({ key: key, id: id, p: p, who: who, head: head, block: block });
        ensureInput(id, who, head, block);
      }
      updateCount();
      if (added) focusComposer();   // al citar, el cursor al final del cuadro, listo para escribir
      return;
    }
    var off = el.closest('button[data-cite-off]');
    if (off) {
      e.preventDefault();
      dropCite(off.getAttribute('data-cite-off') || '');
      updateCount();
      focusComposer();
      return;
    }
    var rep = el.closest('a.replylink');
    if (rep) {
      e.preventDefault();
      var pid = rep.getAttribute('data-parent') || '';
      var pwho = rep.getAttribute('data-parent-who') || '';
      var cur = parentId ? parentId.value : '';
      if (cur === pid) { clearCites(); setParent('', '', null, true); return; }   // el mismo botón cancela
      if (cur) clearCites();   // otro comentario: se descarta lo actual y la caja se va con el nuevo (03/12/2026)
      setParent(pid, pwho, rep.closest('article'), true);
      return;
    }
    var px = el.closest('#composer-parent-x');
    if (px) {
      if (startedWithTarget) return;   // ya venía respondiendo: se recarga al cancelar, como antes
      e.preventDefault();
      clearCites();
      setParent('', '', null, true);
    }
  });

  // selector de @ (multicita): botón, búsqueda y lista de participantes del hilo
  var atBtn = document.getElementById('composer-at');
  var atPick = document.getElementById('composer-atpick');
  var atSearch = document.getElementById('composer-atsearch');
  var atList = document.getElementById('composer-atlist');
  var atClose = document.getElementById('composer-atclose');
  function atOpen(open) {
    if (!atPick) return;
    atPick.hidden = !open;
    if (atBtn) atBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && atSearch) { atSearch.value = ''; filterAt(''); atSearch.focus(); }
    // en móvil el panel puede quedar por debajo de la pantalla: se lleva a la vista (10/12/2026)
    if (open && atPick.getBoundingClientRect().bottom > (window.innerHeight || 0)) atPick.scrollIntoView({ block: 'nearest' });
  }
  function filterAt(q) {
    if (!atList) return;
    q = String(q || '').toLowerCase();
    Array.prototype.forEach.call(atList.querySelectorAll('.atitem'), function (b) {
      b.hidden = q !== '' && (b.getAttribute('data-at') || '').toLowerCase().indexOf(q) < 0;
    });
  }
  function insertAt(nick) {
    if (!nick) return;
    var token = '@' + nick + ' ';
    var v = ta.value;
    // siempre al final del texto, separada de lo anterior por un espacio; el cursor queda al final,
    // no pegado tras la mención (así, si alguien teclea un espacio de más, no se pega al nick) (10/12/2026)
    var sep = (v !== '' && !/[\s\u00a0]$/.test(v)) ? ' ' : '';
    ta.value = v + sep + token;
    var pos = ta.value.length;
    ta.focus();
    try { ta.setSelectionRange(pos, pos); } catch (err) {}
    atOpen(false);   // elegido: se cierra la lista
  }
  if (atBtn && atPick) atBtn.addEventListener('click', function () { atOpen(atPick.hidden); });
  if (atClose) atClose.addEventListener('click', function () { atOpen(false); ta.focus(); });
  if (atSearch) {
    atSearch.addEventListener('input', function () { filterAt(atSearch.value); });
    atSearch.addEventListener('keydown', function (e) {   // Enter elige al primero: no debe enviar el comentario
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var first = atList && atList.querySelector('.atitem:not([hidden]):not(:disabled)');
      if (first) insertAt(first.getAttribute('data-at') || '');
    });
  }
  if (atPick) atPick.addEventListener('keydown', function (e) { if (e.key === 'Escape') { atOpen(false); ta.focus(); } });
  if (atList) atList.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.atitem');
    if (!b || b.disabled) return;
    insertAt(b.getAttribute('data-at') || '');
  });

  // citas que vienen ya puestas por el servidor (?q=): mismo estado para poder quitarlas
  Array.prototype.forEach.call(form.querySelectorAll('input[data-cite-input]'), function (inp) {
    var cid = inp.value, cp = inp.getAttribute('data-cite-p') || '0';
    cites.push({
      key: citeKey(cid, cp),
      id: cid,
      p: cp,
      who: inp.getAttribute('data-cite-who') || '',
      head: inp.getAttribute('data-cite-head') || '',
      block: inp.getAttribute('data-cite-block') || ''
    });
  });
  updateCount();
})();
