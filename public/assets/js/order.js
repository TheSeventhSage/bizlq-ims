// Order page: browse product cards, set quantities, then details.
(function () {
  'use strict';

  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-copy]');
    if (!b) return;
    var text = b.getAttribute('data-copy');
    var done = function () { var o = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = o; }, 1500); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () { });
    else { var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select(); try { document.execCommand('copy'); done(); } catch (x) { } document.body.removeChild(t); }
  });

  var form = document.getElementById('order-form');
  if (!form) return;
  var DATA;
  // try { DATA = JSON.parse(document.getElementById('o-data').textContent); } catch (e) { return; }

  document.documentElement.classList.add('o-js');
  Array.prototype.forEach.call(form.querySelectorAll('.o-nojs input'), function (i) { i.disabled = true; });

  var $ = function (id) { return document.getElementById(id); };
  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); }

  var products = DATA.products, byId = {};
  products.forEach(function (p) { byId[p.id] = p; });
  var cart = {}, cards = {};
  var step = 1, LAST = form.querySelectorAll('[data-step]').length;
  var storeKey = 'bizlq-order:' + (form.getAttribute('data-slug') || '');
  var finePointer = window.matchMedia('(pointer: fine)').matches;
  var cat = '', term = '';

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
  function toast(msg, type) {
    if (window.bizz) { window.bizz(msg, type || 'success'); return; }
    var old = document.querySelector('.o-toast'); if (old) old.parentNode.removeChild(old);
    var t = el('div', 'o-toast', msg); t.setAttribute('role', 'status'); document.body.appendChild(t);
    setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 2300);
  }
  function lock(on) { document.body.classList.toggle('o-lock', on); }

  function lines() { return Object.keys(cart).map(function (id) { return { p: byId[id], q: cart[id] }; }).filter(function (l) { return l.p && l.q > 0; }); }
  function setCart(id, q) {
    var p = byId[id]; if (!p) return;
    var had = !!cart[id];
    q = Math.max(0, Math.min(p.max, Math.round(q * 100) / 100));
    if (q > 0) cart[id] = q; else delete cart[id];
    if (!had && q > 0) toast(p.name + ' added');
    if (q >= p.max && q > 0) toast('That is all the shop has of ' + p.name, 'warning');
    updateCard(id); renderSummary();
  }
  function save() { try { sessionStorage.setItem(storeKey, JSON.stringify(cart)); } catch (e) { } }
  function restore() {
    var src = DATA.hasQty ? DATA.initial : null;
    if (!src) { try { src = JSON.parse(sessionStorage.getItem(storeKey) || '{}'); } catch (e) { src = {}; } }
    Object.keys(src || {}).forEach(function (id) { var p = byId[id], q = parseFloat(src[id]); if (p && q > 0) cart[id] = Math.min(q, p.max); });
  }

  // Categories as chips; hidden when there is only one.
  var catList = [];
  products.forEach(function (p) { if (catList.indexOf(p.cat) === -1) catList.push(p.cat); });
  function renderCats() {
    var box = $('o-cats'); clear(box);
    if (catList.length < 2) { box.hidden = true; return; }
    [''].concat(catList).forEach(function (c) {
      var n = c === '' ? products.length : products.filter(function (p) { return p.cat === c; }).length;
      var b = el('button', 'o-cat' + (c === cat ? ' is-on' : ''));
      b.type = 'button'; b.setAttribute('aria-pressed', c === cat ? 'true' : 'false');
      b.appendChild(document.createTextNode(c === '' ? 'All' : c));
      b.appendChild(el('span', 'o-cat-n', String(n)));
      b.addEventListener('click', function () { cat = c; renderCats(); renderGrid(); });
      box.appendChild(b);
    });
  }

  function buildCard(p) {
    var li = el('li', 'o-prod');
    var media = thumb(p, 'o-prod-img');
    if (p.low) media.appendChild(el('span', 'o-prod-low', 'Few left'));
    li.appendChild(media);
    var body = el('div', 'o-prod-body');
    body.appendChild(el('h3', 'o-prod-name', p.name));
    if (p.desc) body.appendChild(el('p', 'o-prod-desc', p.desc));
    var foot = el('div', 'o-prod-foot');
    var price = el('p', 'o-prod-price');
    price.appendChild(el('strong', 'o-mono', naira(p.price)));
    price.appendChild(el('span', null, ' per ' + p.unit));
    foot.appendChild(price);
    var act = el('div', 'o-prod-act'); foot.appendChild(act);
    body.appendChild(foot); li.appendChild(body);
    cards[p.id] = { li: li, act: act };
    updateCard(p.id);
    return li;
  }
  function updateCard(id) {
    var c = cards[id], p = byId[id]; if (!c) return;
    var q = cart[id] || 0, focused = document.activeElement && c.act.contains(document.activeElement);
    c.li.classList.toggle('is-in', q > 0);
    if (q === 0) {
      clear(c.act);
      var add = el('button', 'o-add', '+ Add'); add.type = 'button'; add.setAttribute('aria-label', 'Add ' + p.name);
      add.addEventListener('click', function () { setCart(id, 1); var n = cards[id].act.querySelector('input'); if (n && finePointer) n.focus(); });
      c.act.appendChild(add);
      if (focused) add.focus();
      return;
    }
    var box = c.act.querySelector('.o-qty');
    if (!box) {
      clear(c.act);
      box = el('div', 'o-qty o-qty-sm');
      var minus = el('button', 'o-minus', '−'); minus.type = 'button'; minus.setAttribute('aria-label', 'One less ' + p.name);
      var num = el('input'); num.type = 'number'; num.inputMode = 'decimal'; num.min = '0'; num.max = String(p.max); num.setAttribute('aria-label', 'Quantity of ' + p.name);
      var plus = el('button', 'o-plus', '+'); plus.type = 'button'; plus.setAttribute('aria-label', 'One more ' + p.name);
      minus.addEventListener('click', function () { setCart(id, (cart[id] || 0) - 1); });
      plus.addEventListener('click', function () { setCart(id, (cart[id] || 0) + 1); });
      num.addEventListener('change', function () { setCart(id, parseFloat(num.value) || 0); });
      num.addEventListener('focus', function () { num.select(); });
      box.appendChild(minus); box.appendChild(num); box.appendChild(plus); c.act.appendChild(box);
    }
    var input = box.querySelector('input');
    if (document.activeElement !== input) input.value = qtyText(q);
    box.querySelector('.o-plus').disabled = q >= p.max;
  }

  function renderGrid() {
    var grid = $('o-grid'), shown = 0;
    clear(grid);
    products.forEach(function (p) {
      if (cat && p.cat !== cat) return;
      if (term && p.name.toLowerCase().indexOf(term) === -1 && p.cat.toLowerCase().indexOf(term) === -1 && (p.desc || '').toLowerCase().indexOf(term) === -1) return;
      grid.appendChild(cards[p.id] ? cards[p.id].li : buildCard(p));
      shown++;
    });
    $('o-noresult').hidden = shown > 0;
  }
  $('o-search').addEventListener('input', function () { term = this.value.trim().toLowerCase(); renderGrid(); });
  $('o-search').addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });

  function renderSummary() {
    var ls = lines(), kobo = 0, ul = $('o-sum-list'); clear(ul);
    ls.forEach(function (l) {
      var p = l.p; kobo += Math.round(p.price * l.q);
      var li = document.createElement('li');
      li.appendChild(thumb(p, 'o-sum-thumb'));
      var info = el('div', 'o-sum-info'); info.appendChild(el('p', 'o-sum-name', p.name)); info.appendChild(el('p', 'o-sum-amt o-mono', qtyText(l.q) + ' x ' + naira(p.price))); li.appendChild(info);
      li.appendChild(el('span', 'o-mono o-sum-line', naira(Math.round(p.price * l.q))));
      var rm = el('button', 'o-sum-rm', '×'); rm.type = 'button'; rm.setAttribute('aria-label', 'Remove ' + p.name);
      rm.addEventListener('click', function () { setCart(p.id, 0); });
      li.appendChild(rm);
      ul.appendChild(li);
    });
    var units = ls.length;
    $('o-sum-count').textContent = units + (units === 1 ? ' item' : ' items');
    $('o-sum-empty').hidden = units > 0;
    $('o-sum-total').textContent = naira(kobo);
    $('o-pill-count').textContent = String(units);
    $('o-pill-total').textContent = naira(kobo);
    $('o-pill').hidden = units === 0 || step !== 1;
    $('o-next').disabled = units === 0; $('o-send').disabled = units === 0; $('o-sum-next').disabled = units === 0;
    save();
    if (units === 0 && $('o-aside').classList.contains('is-open')) closeSummary();
  }
  function openSummary() { $('o-aside').classList.add('is-open'); $('o-sum-backdrop').hidden = false; $('o-sum-close').hidden = false; lock(true); }
  function closeSummary() { $('o-aside').classList.remove('is-open'); $('o-sum-backdrop').hidden = true; lock(false); }
  $('o-pill').addEventListener('click', openSummary);
  $('o-sum-next').addEventListener('click', function () { closeSummary(); goStep(2, false); });
  $('o-sum-close').addEventListener('click', closeSummary);
  $('o-sum-backdrop').addEventListener('click', closeSummary);

  function goStep(n, back) {
    if (n < 1 || n > LAST) return;
    if (n > step && lines().length === 0) { toast('Choose at least one product first', 'warning'); return; }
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
    if (ls.length === 0) { e.preventDefault(); goStep(1, true); toast('Choose at least one product first', 'warning'); return; }
    var name = $('o-name'), phone = $('o-phone');
    if (name.value.trim().length < 2) { e.preventDefault(); fail('Please enter your name.', name); return; }
    var digits = phone.value.replace(/\D/g, '');
    if (!/^(0[789][01]\d{8}|234[789][01]\d{8})$/.test(digits)) { e.preventDefault(); fail('Enter a Nigerian mobile number like 0803 123 4567.', phone); return; }
    var box = $('o-hidden'); clear(box);
    ls.forEach(function (l) { var h = document.createElement('input'); h.type = 'hidden'; h.name = 'qty[' + l.p.id + ']'; h.value = qtyText(l.q); box.appendChild(h); });
    var s = $('o-send'); s.disabled = true; s.textContent = 'Sending...';
    try { sessionStorage.removeItem(storeKey); } catch (x) { }
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && $('o-aside').classList.contains('is-open')) closeSummary(); });

  // Keep the search bar just under the sticky header.
  function pinTools() { var top = form.querySelector('.o-top'); if (top) form.style.setProperty('--o-top-h', top.offsetHeight + 'px'); }
  window.addEventListener('resize', pinTools);

  $('o-send').hidden = true;
  $('o-shop').hidden = false;
  restore();
  renderCats();
  renderGrid();
  renderSummary();
  pinTools();
  if (DATA.reopen) goStep(2, false);
})();
