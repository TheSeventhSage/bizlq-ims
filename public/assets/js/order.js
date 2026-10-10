// Order page: pick several products, then details.
(function () {
  'use strict';

  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-copy]');
    if (!b) return;
    var text = b.getAttribute('data-copy');
    var done = function () { var o = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = o; }, 1500); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () {});
    else { var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select(); try { document.execCommand('copy'); done(); } catch (x) {} document.body.removeChild(t); }
  });

  var form = document.getElementById('order-form');
  if (!form) return;
  var DATA;
  try { DATA = JSON.parse(document.getElementById('o-data').textContent); } catch (e) { return; }

  document.documentElement.classList.add('o-js');
  Array.prototype.forEach.call(form.querySelectorAll('.o-nojs input'), function (i) { i.disabled = true; });

  var $ = function (id) { return document.getElementById(id); };
  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); }

  var products = DATA.products, byId = {};
  products.forEach(function (p) { byId[p.id] = p; });
  var cart = {};
  var step = 1, LAST = form.querySelectorAll('[data-step]').length;
  var storeKey = 'bizlq-order:' + (form.getAttribute('data-slug') || '');
  var phoneLayout = window.matchMedia('(max-width: 47.99rem)');
  var finePointer = window.matchMedia('(pointer: fine)').matches;

  function naira(kobo) {
    var n = kobo / 100;
    return DATA.currency + n.toLocaleString('en-NG', { minimumFractionDigits: kobo % 100 ? 2 : 0, maximumFractionDigits: 2 });
  }
  function qtyText(q) { return String(Math.round(q * 100) / 100); }
  var TINTS = [['--primary-soft', '--primary-strong'], ['--secondary-soft', '--secondary-strong'], ['--info-bg', '--info-fg'], ['--warning-bg', '--warning-fg'], ['--success-bg', '--success-fg']];
  function tint(node, name) {
    var h = 0; for (var i = 0; i < name.length; i++) h = (h * 31 + name.charCodeAt(i)) >>> 0;
    var t = TINTS[h % TINTS.length]; node.style.background = 'var(' + t[0] + ')'; node.style.color = 'var(' + t[1] + ')';
  }
  function thumb(p, cls) {
    var n = el('span', cls);
    if (p.img) { var im = document.createElement('img'); im.src = p.img; im.alt = ''; im.loading = 'lazy'; n.appendChild(im); }
    else { n.textContent = p.name.charAt(0).toUpperCase(); tint(n, p.name); }
    return n;
  }
  function toast(msg) {
    var old = document.querySelector('.o-toast'); if (old) old.parentNode.removeChild(old);
    var t = el('div', 'o-toast', msg); t.setAttribute('role', 'status'); document.body.appendChild(t);
    setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 2300);
  }
  function lock(on) { document.body.classList.toggle('o-lock', on); }
  function svg(d, w, extra) {
    var NS = 'http://www.w3.org/2000/svg', s = document.createElementNS(NS, 'svg');
    s.setAttribute('viewBox', w); s.setAttribute('fill', 'none'); s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round');
    s.setAttribute('stroke-width', extra || '2');
    d.forEach(function (x) { var p = document.createElementNS(NS, 'path'); p.setAttribute('d', x); s.appendChild(p); });
    return s;
  }

  function lines() { return Object.keys(cart).map(function (id) { return { p: byId[id], q: cart[id] }; }).filter(function (l) { return l.p && l.q > 0; }); }
  function setCart(id, q) {
    var p = byId[id]; if (!p) return;
    q = Math.max(0, Math.min(p.max, Math.round(q * 100) / 100));
    if (q > 0) cart[id] = q; else delete cart[id];
    renderAll();
  }
  function save() { try { sessionStorage.setItem(storeKey, JSON.stringify(cart)); } catch (e) {} }
  function restore() {
    var src = DATA.hasQty ? DATA.initial : null;
    if (!src) { try { src = JSON.parse(sessionStorage.getItem(storeKey) || '{}'); } catch (e) { src = {}; } }
    Object.keys(src || {}).forEach(function (id) { var p = byId[id], q = parseFloat(src[id]); if (p && q > 0) cart[id] = Math.min(q, p.max); });
  }
  function renderAll() { renderPicked(false); renderSummary(); renderOptions(); updateSelect(); }

  function renderPicked(scrollToEnd) {
    var ls = lines(), ul = $('o-picked-list'), top = ul.scrollTop;
    $('o-picked').hidden = ls.length === 0; $('o-empty-picked').hidden = ls.length > 0;
    $('o-picked-count').textContent = String(ls.length);
    clear(ul);
    ls.forEach(function (l) {
      var p = l.p, li = document.createElement('li');
      li.appendChild(thumb(p, 'o-row-thumb'));
      var info = el('div', 'o-row-info'); info.appendChild(el('p', 'o-row-name', p.name)); info.appendChild(el('p', 'o-row-price o-mono', naira(p.price) + ' per ' + p.unit)); li.appendChild(info);
      var rm = el('button', 'o-row-rm', '×'); rm.type = 'button'; rm.setAttribute('aria-label', 'Remove ' + p.name); rm.addEventListener('click', function () { setCart(p.id, 0); }); li.appendChild(rm);
      var q = el('div', 'o-qty o-qty-sm o-row-qty');
      var minus = el('button', null, '−'); minus.type = 'button'; minus.setAttribute('aria-label', 'One less ' + p.name);
      var num = el('input'); num.type = 'number'; num.inputMode = 'decimal'; num.min = '1'; num.max = String(p.max); num.value = qtyText(l.q); num.setAttribute('aria-label', 'Quantity of ' + p.name);
      var plus = el('button', null, '+'); plus.type = 'button'; plus.setAttribute('aria-label', 'One more ' + p.name); plus.disabled = l.q >= p.max;
      minus.addEventListener('click', function () { setCart(p.id, Math.max(1, l.q - 1)); });
      plus.addEventListener('click', function () { setCart(p.id, l.q + 1); });
      num.addEventListener('change', function () { setCart(p.id, Math.max(1, parseFloat(num.value) || 1)); });
      num.addEventListener('focus', function () { num.select(); });
      q.appendChild(minus); q.appendChild(num); q.appendChild(plus); li.appendChild(q);
      li.appendChild(el('span', 'o-row-total o-mono', naira(Math.round(p.price * l.q))));
      ul.appendChild(li);
    });
    ul.scrollTop = scrollToEnd ? ul.scrollHeight : top;
  }
  $('o-clear').addEventListener('click', function () { cart = {}; renderAll(); });

  function renderSummary() {
    var ls = lines(), kobo = 0, ul = $('o-sum-list'); clear(ul);
    ls.forEach(function (l) {
      var p = l.p; kobo += Math.round(p.price * l.q);
      var li = document.createElement('li');
      li.appendChild(thumb(p, 'o-sum-thumb'));
      var info = el('div', 'o-sum-info'); info.appendChild(el('p', 'o-sum-name', p.name)); info.appendChild(el('p', 'o-sum-amt o-mono', qtyText(l.q) + ' x ' + naira(p.price))); li.appendChild(info);
      li.appendChild(el('span', 'o-mono o-sum-line', naira(Math.round(p.price * l.q))));
      ul.appendChild(li);
    });
    $('o-sum-count').textContent = ls.length + (ls.length === 1 ? ' item' : ' items');
    $('o-sum-empty').hidden = ls.length > 0;
    $('o-sum-total').textContent = naira(kobo);
    $('o-pill-count').textContent = String(ls.length);
    $('o-pill-total').textContent = naira(kobo);
    $('o-pill').hidden = ls.length === 0 || step !== 1;
    $('o-next').disabled = ls.length === 0; $('o-send').disabled = ls.length === 0;
    save();
    if (ls.length === 0 && $('o-aside').classList.contains('is-open')) closeSummary();
  }
  function openSummary() { $('o-aside').classList.add('is-open'); $('o-sum-backdrop').hidden = false; $('o-sum-close').hidden = false; lock(true); }
  function closeSummary() { $('o-aside').classList.remove('is-open'); $('o-sum-backdrop').hidden = true; lock(false); }
  $('o-pill').addEventListener('click', openSummary);
  $('o-sum-next').addEventListener('click', function () { closeSummary(); goStep(2, false); });
  $('o-sum-close').addEventListener('click', closeSummary);
  $('o-sum-backdrop').addEventListener('click', closeSummary);

  var picker = $('o-picker'), selectBtn = $('o-select'), pop = $('o-pop'), search = $('o-search'), optionsUl = $('o-options');
  var visible = [], activeIdx = -1;

  function updateSelect() {
    var n = lines().length;
    $('o-select-label').textContent = n ? n + (n === 1 ? ' product selected' : ' products selected') : 'Choose products';
    $('o-select-sub').textContent = n ? 'Tap to add or remove more' : products.length + ' available';
    $('o-pop-close').textContent = n ? 'Done (' + n + ')' : 'Done';
  }
  function renderOptions() {
    var term = search.value.trim().toLowerCase(), lastCat = null, keep = optionsUl.scrollTop;
    clear(optionsUl); visible = [];
    products.forEach(function (p) {
      if (term && p.name.toLowerCase().indexOf(term) === -1 && p.cat.toLowerCase().indexOf(term) === -1) return;
      if (p.cat !== lastCat) { var g = el('li', 'o-group', p.cat); g.setAttribute('role', 'presentation'); optionsUl.appendChild(g); lastCat = p.cat; }
      var li = el('li', 'o-option'); li.id = 'o-opt-' + p.id; li.setAttribute('role', 'option'); li.setAttribute('aria-selected', cart[p.id] ? 'true' : 'false');
      li.appendChild(thumb(p, 'o-opt-thumb'));
      var tx = el('span', 'o-opt-text'); tx.appendChild(el('span', 'o-opt-name', p.name)); tx.appendChild(el('span', 'o-opt-price o-mono', naira(p.price) + ' per ' + p.unit)); li.appendChild(tx);
      if (p.low) li.appendChild(el('span', 'o-opt-low', 'Few left'));
      var cb = el('span', 'o-check-box'); cb.appendChild(svg(['M4 10.5l4 4 8-9'], '0 0 20 20', '3')); li.appendChild(cb);
      li.addEventListener('click', function () { toggle(p.id); });
      optionsUl.appendChild(li); visible.push({ p: p, li: li });
    });
    $('o-noresult').hidden = visible.length > 0;
    optionsUl.scrollTop = keep;
    if (activeIdx >= visible.length) activeIdx = visible.length - 1;
    visible.forEach(function (v, i) { v.li.classList.toggle('is-active', i === activeIdx); });
  }
  function markActive() {
    visible.forEach(function (v, i) { v.li.classList.toggle('is-active', i === activeIdx); });
    if (activeIdx >= 0 && visible[activeIdx]) { visible[activeIdx].li.scrollIntoView({ block: 'nearest' }); search.setAttribute('aria-activedescendant', visible[activeIdx].li.id); }
  }
  function toggle(id) {
    if (cart[id]) { setCart(id, 0); return; }
    setCart(id, 1); renderPicked(true);
  }
  function openPicker() {
    pop.hidden = false; selectBtn.setAttribute('aria-expanded', 'true');
    if (phoneLayout.matches) { $('o-pop-backdrop').hidden = false; lock(true); }
    search.value = ''; activeIdx = -1; renderOptions();
    if (finePointer) search.focus();
  }
  function closePicker(returnFocus) {
    pop.hidden = true; $('o-pop-backdrop').hidden = true; selectBtn.setAttribute('aria-expanded', 'false');
    if (!$('o-aside').classList.contains('is-open')) lock(false);
    if (returnFocus) selectBtn.focus();
  }
  selectBtn.addEventListener('click', function () { pop.hidden ? openPicker() : closePicker(false); });
  $('o-pop-close').addEventListener('click', function () { closePicker(true); });
  $('o-pop-backdrop').addEventListener('click', function () { closePicker(false); });
  document.addEventListener('click', function (e) { if (!pop.hidden && !phoneLayout.matches && !picker.contains(e.target)) closePicker(false); });
  search.addEventListener('input', function () { activeIdx = visible.length ? 0 : -1; renderOptions(); markActive(); });
  search.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown') { e.preventDefault(); activeIdx = Math.min(visible.length - 1, activeIdx + 1); markActive(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); activeIdx = Math.max(0, activeIdx - 1); markActive(); }
    else if (e.key === 'Enter') { e.preventDefault(); var i = Math.max(0, activeIdx), v = visible[i]; if (v) { toggle(v.p.id); activeIdx = i; markActive(); } }
    else if (e.key === 'Escape') { e.preventDefault(); closePicker(true); }
  });
  selectBtn.addEventListener('keydown', function (e) { if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && pop.hidden) { e.preventDefault(); openPicker(); } });

  function goStep(n, back) {
    if (n < 1 || n > LAST) return;
    if (n > step && lines().length === 0) { toast('Choose at least one product first'); return; }
    if (!pop.hidden) closePicker(false);
    step = n;
    Array.prototype.forEach.call(form.querySelectorAll('[data-step]'), function (s) {
      var on = parseInt(s.getAttribute('data-step'), 10) === n;
      s.classList.toggle('is-active', on); s.classList.toggle('back', on && !!back);
    });
    Array.prototype.forEach.call($('o-progress').children, function (li) {
      var k = parseInt(li.getAttribute('data-for'), 10);
      li.classList.toggle('is-current', k === n); li.classList.toggle('is-done', k < n);
    });
    $('o-back').hidden = n === 1; $('o-next').hidden = n === LAST; $('o-send').hidden = n !== LAST;
    $('o-pill').hidden = lines().length === 0 || n !== 1;
    window.scrollTo({ top: 0, behavior: 'smooth' });
    if (n === 2 && finePointer && !$('o-name').value) setTimeout(function () { $('o-name').focus(); }, 200);
  }
  $('o-next').addEventListener('click', function () { goStep(step + 1, false); });
  $('o-back').addEventListener('click', function () { goStep(step - 1, true); });

  function fail(msg, field) { var p = $('o-err'); p.textContent = msg; p.hidden = false; if (field) field.focus(); }
  form.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && step < LAST && e.target.tagName === 'INPUT') e.preventDefault();
  });
  form.addEventListener('submit', function (e) {
    $('o-err').hidden = true;
    if (step < LAST) { e.preventDefault(); goStep(step + 1, false); return; }
    var ls = lines();
    if (ls.length === 0) { e.preventDefault(); goStep(1, true); toast('Choose at least one product first'); return; }
    var name = $('o-name'), phone = $('o-phone');
    if (name.value.trim().length < 2) { e.preventDefault(); fail('Please enter your name.', name); return; }
    var digits = phone.value.replace(/\D/g, '');
    if (!/^(0[789][01]\d{8}|234[789][01]\d{8})$/.test(digits)) { e.preventDefault(); fail('Enter a Nigerian mobile number like 0803 123 4567.', phone); return; }
    var box = $('o-hidden'); clear(box);
    ls.forEach(function (l) { var h = document.createElement('input'); h.type = 'hidden'; h.name = 'qty[' + l.p.id + ']'; h.value = qtyText(l.q); box.appendChild(h); });
    var s = $('o-send'); s.disabled = true; s.textContent = 'Sending...';
    try { sessionStorage.removeItem(storeKey); } catch (x) {}
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && $('o-aside').classList.contains('is-open')) closeSummary(); });

  $('o-send').hidden = true;
  picker.hidden = false;
  $('o-select-thumb').appendChild(svg(['M21 8l-9-5-9 5v8l9 5 9-5V8z', 'M3 8l9 5 9-5M12 13v8'], '0 0 24 24'));
  restore();
  renderAll();
  if (DATA.reopen) goStep(2, false);
})();
