/*
 * Public order page. Without this script the page is a plain form (a list of number boxes, then the details).
 * With it: a product picker (bottom sheet on a phone, dropdown on a desktop), a preview with quantity, an order summary
 * (a sheet on a phone, a column on a desktop), and one step at a time. No inline handlers; every string from the shop
 * goes through textContent, never innerHTML.
 */
(function () {
  'use strict';

  // ---- confirmation page: copy the order code ------------------------------------------------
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
  var dataEl = document.getElementById('o-data');
  var DATA;
  try { DATA = JSON.parse(dataEl.textContent); } catch (e) { return; }   // no data: leave the plain form

  var root = document.documentElement;
  root.classList.add('o-js');
  Array.prototype.forEach.call(form.querySelectorAll('.o-nojs input'), function (i) { i.disabled = true; });   // the hidden inputs below replace them

  var $ = function (id) { return document.getElementById(id); };
  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); }

  var products = DATA.products, byId = {};
  products.forEach(function (p) { byId[p.id] = p; });
  var cart = {};                       // product id -> quantity
  var preview = null;                  // { id, qty } being looked at
  var step = 1, LAST = form.querySelectorAll('[data-step]').length;
  var storeKey = 'bizlq-order:' + (form.getAttribute('data-slug') || '');
  var lastAdded = false;
  var phoneLayout = window.matchMedia('(max-width: 47.99rem)');
  var narrow = window.matchMedia('(max-width: 61.99rem)');
  var finePointer = window.matchMedia('(pointer: fine)').matches;

  // ---- helpers ------------------------------------------------------------------------------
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

  // ---- cart ---------------------------------------------------------------------------------
  function lines() { return Object.keys(cart).map(function (id) { return { p: byId[id], q: cart[id] }; }).filter(function (l) { return l.p && l.q > 0; }); }
  function setCart(id, q) {
    var p = byId[id]; if (!p) return;
    q = Math.max(0, Math.min(p.max, Math.round(q * 100) / 100));
    if (q > 0) cart[id] = q; else delete cart[id];
    renderSummary(); renderOptions(); if (preview) renderPreview(false);
  }
  function save() { try { sessionStorage.setItem(storeKey, JSON.stringify(cart)); } catch (e) { /* private mode */ } }
  function restore() {
    var src = DATA.hasQty ? DATA.initial : null;
    if (!src) { try { src = JSON.parse(sessionStorage.getItem(storeKey) || '{}'); } catch (e) { src = {}; } }
    Object.keys(src || {}).forEach(function (id) { var p = byId[id], q = parseFloat(src[id]); if (p && q > 0) cart[id] = Math.min(q, p.max); });
  }

  // ---- summary (column on a desktop, sheet on a phone) ----------------------------------------
  function renderSummary() {
    var ls = lines(), kobo = 0;
    var ul = $('o-sum-list'); clear(ul);
    ls.forEach(function (l) {
      var p = l.p; kobo += Math.round(p.price * l.q);
      var li = document.createElement('li');
      li.appendChild(thumb(p, 'o-sum-thumb'));
      var info = el('div', 'o-sum-info');
      info.appendChild(el('p', 'o-sum-name', p.name));
      info.appendChild(el('p', 'o-sum-amt o-mono', naira(Math.round(p.price * l.q))));
      li.appendChild(info);
      var q = el('div', 'o-qty o-qty-sm');
      var minus = el('button', null, '−'); minus.type = 'button'; minus.setAttribute('aria-label', 'One less ' + p.name);
      var num = el('input'); num.type = 'number'; num.inputMode = 'decimal'; num.min = '0'; num.max = String(p.max); num.value = qtyText(l.q); num.setAttribute('aria-label', 'Quantity of ' + p.name);
      var plus = el('button', null, '+'); plus.type = 'button'; plus.setAttribute('aria-label', 'One more ' + p.name); plus.disabled = l.q >= p.max;
      minus.addEventListener('click', function () { setCart(p.id, l.q - 1); });
      plus.addEventListener('click', function () { setCart(p.id, l.q + 1); });
      num.addEventListener('change', function () { setCart(p.id, parseFloat(num.value) || 0); });
      q.appendChild(minus); q.appendChild(num); q.appendChild(plus); li.appendChild(q);
      var rm = el('button', 'o-sum-rm', '×'); rm.type = 'button'; rm.setAttribute('aria-label', 'Remove ' + p.name);
      rm.addEventListener('click', function () { setCart(p.id, 0); });
      li.appendChild(rm);
      ul.appendChild(li);
    });
    $('o-sum-count').textContent = ls.length + (ls.length === 1 ? ' item' : ' items');
    $('o-sum-empty').hidden = ls.length > 0;
    $('o-sum-total').textContent = naira(kobo);
    $('o-pill-count').textContent = String(ls.length);
    $('o-pill-total').textContent = naira(kobo);
    $('o-pill').hidden = ls.length === 0 || step !== 1;
    $('o-next').disabled = ls.length === 0;
    $('o-send').disabled = ls.length === 0;
    save();
    if (ls.length === 0 && $('o-aside').classList.contains('is-open')) closeSummary();
    return kobo;
  }
  function openSummary() { $('o-aside').classList.add('is-open'); $('o-sum-backdrop').hidden = false; $('o-sum-close').hidden = false; lock(true); }
  function closeSummary() { $('o-aside').classList.remove('is-open'); $('o-sum-backdrop').hidden = true; lock(false); }
  $('o-pill').addEventListener('click', openSummary);
  $('o-sum-next').addEventListener('click', function () { closeSummary(); goStep(2, false); });
  $('o-sum-close').addEventListener('click', closeSummary);
  $('o-sum-backdrop').addEventListener('click', closeSummary);

  // ---- picker -------------------------------------------------------------------------------------
  var picker = $('o-picker'), selectBtn = $('o-select'), pop = $('o-pop'), search = $('o-search'), optionsUl = $('o-options');
  var visible = [], activeIdx = -1;

  function renderOptions() {
    var term = search.value.trim().toLowerCase(), lastCat = null;
    clear(optionsUl); visible = [];
    products.forEach(function (p) {
      if (term && p.name.toLowerCase().indexOf(term) === -1 && p.cat.toLowerCase().indexOf(term) === -1) return;
      if (p.cat !== lastCat) { var g = el('li', 'o-group', p.cat); g.setAttribute('role', 'presentation'); optionsUl.appendChild(g); lastCat = p.cat; }
      var li = el('li', 'o-option'); li.id = 'o-opt-' + p.id; li.setAttribute('role', 'option'); li.setAttribute('aria-selected', preview && preview.id === p.id ? 'true' : 'false');
      li.appendChild(thumb(p, 'o-opt-thumb'));
      var tx = el('span', 'o-opt-text'); tx.appendChild(el('span', 'o-opt-name', p.name)); tx.appendChild(el('span', 'o-opt-price o-mono', naira(p.price) + ' per ' + p.unit)); li.appendChild(tx);
      if (cart[p.id]) li.appendChild(el('span', 'o-opt-badge', qtyText(cart[p.id]) + ' in order'));
      else if (p.low) li.appendChild(el('span', 'o-opt-low', 'Few left'));
      li.addEventListener('click', function () { choose(p.id); });
      optionsUl.appendChild(li); visible.push({ p: p, li: li });
    });
    $('o-noresult').hidden = visible.length > 0;
    if (activeIdx >= visible.length) activeIdx = visible.length - 1;
    markActive();
  }
  function markActive() {
    visible.forEach(function (v, i) { v.li.classList.toggle('is-active', i === activeIdx); });
    if (activeIdx >= 0 && visible[activeIdx]) { visible[activeIdx].li.scrollIntoView({ block: 'nearest' }); search.setAttribute('aria-activedescendant', visible[activeIdx].li.id); }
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
    else if (e.key === 'Enter') { e.preventDefault(); if (visible[Math.max(0, activeIdx)]) choose(visible[Math.max(0, activeIdx)].p.id); }
    else if (e.key === 'Escape') { e.preventDefault(); closePicker(true); }
  });
  selectBtn.addEventListener('keydown', function (e) { if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && pop.hidden) { e.preventDefault(); openPicker(); } });

  function choose(id) {
    var p = byId[id];
    preview = { id: id, qty: cart[id] || 1 };
    var lab = $('o-select-label'); lab.textContent = p.name;
    $('o-select-sub').textContent = naira(p.price) + ' per ' + p.unit;
    var t = $('o-select-thumb'); clear(t); t.style.background = ''; t.style.color = '';
    if (p.img) { var im = document.createElement('img'); im.src = p.img; im.alt = ''; t.appendChild(im); } else { t.textContent = p.name.charAt(0).toUpperCase(); tint(t, p.name); }
    closePicker(true); renderPreview(true);
  }

  // ---- preview ------------------------------------------------------------------------------------
  function renderPreview(animate) {
    var box = $('o-preview'), empty = $('o-empty-preview');
    if (!preview) {
      box.hidden = true; clear(box); empty.hidden = false;
      empty.textContent = lastAdded ? 'Added! Choose another product above, or continue to your details.' : 'Choose a product above to see it here, then set how many you want.';
      syncActions();
      return;
    }
    var p = byId[preview.id], inCart = cart[p.id] || 0;
    empty.hidden = true; box.hidden = false; clear(box);
    box.className = 'o-preview o-card'; if (!animate) box.style.animation = 'none'; else box.style.animation = '';
    var media = el('div', 'o-pv-media');
    if (p.img) { var im = document.createElement('img'); im.src = p.img; im.alt = p.name; media.appendChild(im); }
    else { var ini = el('span', 'o-pv-initial', p.name.charAt(0).toUpperCase()); media.appendChild(ini); tint(media, p.name); }
    media.appendChild(el('span', 'o-pv-tag' + (p.low ? ' low' : ''), p.low ? 'Only a few left' : 'In stock'));
    box.appendChild(media);
    var body = el('div', 'o-pv-body');
    body.appendChild(el('p', 'o-pv-cat', p.cat));
    body.appendChild(el('h3', 'o-pv-name', p.name));
    var price = el('p', 'o-pv-price o-mono', naira(p.price) + ' '); price.appendChild(el('small', null, 'per ' + p.unit)); body.appendChild(price);
    if (p.desc) body.appendChild(el('p', 'o-pv-desc', p.desc));

    var row = el('div', 'o-pv-row');
    var q = el('div', 'o-qty');
    var minus = el('button', null, '−'); minus.type = 'button'; minus.setAttribute('aria-label', 'One less');
    var num = el('input'); num.type = 'number'; num.inputMode = 'decimal'; num.min = '1'; num.max = String(p.max); num.value = qtyText(preview.qty); num.setAttribute('aria-label', 'Quantity');
    var plus = el('button', null, '+'); plus.type = 'button'; plus.setAttribute('aria-label', 'One more');
    q.appendChild(minus); q.appendChild(num); q.appendChild(plus); row.appendChild(q);
    var lineTotal = el('span', 'o-pv-line o-mono'); row.appendChild(lineTotal);
    body.appendChild(row);
    var note = el('p', 'o-pv-note'); note.hidden = true; note.textContent = 'That is all the shop has.'; body.appendChild(note);

    box.appendChild(body);
    var add = $('o-add');

    function refresh() {
      preview.qty = Math.max(1, Math.min(p.max, preview.qty));
      num.value = qtyText(preview.qty);
      minus.disabled = preview.qty <= 1; plus.disabled = preview.qty >= p.max; note.hidden = preview.qty < p.max;
      lineTotal.textContent = naira(Math.round(p.price * preview.qty));
      add.textContent = inCart ? (inCart === preview.qty ? 'Already in your order' : 'Update order') : 'Add to order · ' + naira(Math.round(p.price * preview.qty));
      add.disabled = inCart === preview.qty;
    }
    minus.addEventListener('click', function () { preview.qty -= 1; refresh(); });
    plus.addEventListener('click', function () { preview.qty += 1; refresh(); });
    num.addEventListener('input', function () { var v = parseFloat(num.value); if (v > 0) { preview.qty = v; lineTotal.textContent = naira(Math.round(p.price * Math.min(v, p.max))); } });
    num.addEventListener('change', function () { preview.qty = parseFloat(num.value) || 1; refresh(); });
    num.addEventListener('focus', function () { num.select(); });
    add.onclick = function () {
      var wasIn = !!cart[p.id];
      setCart(p.id, preview.qty);
      toast(wasIn ? 'Order updated' : 'Added to your order');
      lastAdded = true; preview = null;
      var lab = $('o-select-label'); lab.textContent = 'Choose a product'; $('o-select-sub').textContent = products.length + ' available';
      var t = $('o-select-thumb'); t.style.background = ''; t.style.color = ''; setPlaceholderThumb(t);
      renderPreview(false); renderOptions(); syncActions();
      selectBtn.scrollIntoView({ block: 'center', behavior: 'smooth' });
    };
    refresh(); syncActions();
  }
  function syncActions() {
    var show = step === 1 && !!preview;
    $('o-add').hidden = !show;
    $('o-actions').classList.toggle('has-preview', show && lines().length > 0);
    if (show && lines().length === 0) $('o-next').hidden = true; else $('o-next').hidden = step === LAST;
  }
  function setPlaceholderThumb(t) {
    clear(t);
    var NS = 'http://www.w3.org/2000/svg', s = document.createElementNS(NS, 'svg'); s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('fill', 'none'); s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-width', '2'); s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round');
    var p1 = document.createElementNS(NS, 'path'); p1.setAttribute('d', 'M21 8l-9-5-9 5v8l9 5 9-5V8z'); var p2 = document.createElementNS(NS, 'path'); p2.setAttribute('d', 'M3 8l9 5 9-5M12 13v8');
    s.appendChild(p1); s.appendChild(p2); t.appendChild(s);
  }

  // ---- steps -----------------------------------------------------------------------------------------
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
    $('o-back').hidden = n === 1; $('o-send').hidden = n !== LAST; syncActions();
    $('o-pill').hidden = lines().length === 0 || n !== 1;
    window.scrollTo({ top: 0, behavior: 'smooth' });
    if (n === 2 && finePointer && !$('o-name').value) setTimeout(function () { $('o-name').focus(); }, 200);
  }
  $('o-next').addEventListener('click', function () { goStep(step + 1, false); });
  $('o-back').addEventListener('click', function () { goStep(step - 1, true); });

  // ---- send ------------------------------------------------------------------------------------------
  function fail(msg, field) { var p = $('o-err'); p.textContent = msg; p.hidden = false; if (field) field.focus(); }
  form.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && step < LAST && e.target.tagName === 'INPUT') e.preventDefault();   // Enter must not send the order from step 1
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
    try { sessionStorage.removeItem(storeKey); } catch (x) { /* ignore */ }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if ($('o-aside').classList.contains('is-open')) closeSummary();
  });

  // ---- start -----------------------------------------------------------------------------------------
  picker.hidden = false;
  setPlaceholderThumb($('o-select-thumb'));
  restore();
  renderOptions();
  renderSummary();
  renderPreview(false);
  if (DATA.reopen) goStep(2, false);
})();
