/*
 * Public order page. Without this script the page is a plain form (number boxes, details at the bottom, the server totals the order).
 * With it: search and category chips, an Add button that becomes a stepper, a cart bar, and a review sheet that holds the details.
 * No inline handlers and no innerHTML with data: every string goes through textContent.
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
  document.documentElement.classList.add('o-js');

  var $ = function (id) { return document.getElementById(id); };
  var rows = Array.prototype.slice.call(form.querySelectorAll('[data-product]'));
  var sections = Array.prototype.slice.call(form.querySelectorAll('[data-cat-section]'));
  var sheet = $('o-checkout'), backdrop = $('o-backdrop'), bar = $('o-cartbar');
  var storeKey = 'bizlq-order:' + (form.getAttribute('data-slug') || '');
  var lastFocus = null;

  function naira(kobo) {
    var n = kobo / 100;
    return '₦' + n.toLocaleString('en-NG', { minimumFractionDigits: kobo % 100 ? 2 : 0, maximumFractionDigits: 2 });
  }
  function qtyText(q) { return String(Math.round(q * 100) / 100); }
  function info(row) {
    return {
      row: row, input: row.querySelector('input[type=number]'), add: row.querySelector('[data-add]'), stepper: row.querySelector('[data-stepper]'),
      line: row.querySelector('[data-line]'), price: parseInt(row.getAttribute('data-price'), 10), max: parseFloat(row.getAttribute('data-max')) || 9999,
      name: row.getAttribute('data-label')
    };
  }
  var items = rows.map(info);

  function qtyOf(it) { var q = parseFloat(it.input.value); return q > 0 ? q : 0; }

  // ---- one row: Add button when empty, stepper when chosen -------------------------------------
  function paintRow(it, bump) {
    var q = qtyOf(it);
    it.add.hidden = q > 0;
    it.stepper.hidden = q <= 0;
    it.row.classList.toggle('is-chosen', q > 0);
    it.line.hidden = true;   // the line under the price is only used for the "all the shop has" message
    if (bump) { it.row.classList.remove('o-bump'); void it.row.offsetWidth; it.row.classList.add('o-bump'); }
  }

  function setQty(it, q, bump) {
    q = Math.max(0, Math.min(it.max, q));
    it.input.value = q > 0 ? qtyText(q) : '';
    paintRow(it, bump);
    recount();
  }

  // ---- totals, cart bar, review list ---------------------------------------------------------
  function recount() {
    var kobo = 0, n = 0, chosen = [];
    items.forEach(function (it) { var q = qtyOf(it); if (q > 0) { kobo += Math.round(it.price * q); n += 1; chosen.push([it, q]); } });
    bar.hidden = n === 0 || sheet.classList.contains('is-open');
    $('o-count').textContent = String(n);
    $('o-total-bar').textContent = naira(kobo);
    $('o-total').textContent = naira(kobo);
    var ul = $('o-summary');
    while (ul.firstChild) ul.removeChild(ul.firstChild);
    chosen.forEach(function (c) {
      var it = c[0], q = c[1];
      var li = document.createElement('li'); li.className = 'flex items-center gap-3 py-2.5';
      var left = document.createElement('div'); left.className = 'min-w-0 flex-1';
      var nm = document.createElement('p'); nm.className = 'font-semibold leading-snug'; nm.textContent = it.name;
      var sub = document.createElement('p'); sub.className = 'font-mono text-xs text-ink-2'; sub.textContent = qtyText(q) + ' x ' + naira(it.price);
      left.appendChild(nm); left.appendChild(sub);
      var amt = document.createElement('span'); amt.className = 'font-mono font-bold'; amt.textContent = naira(Math.round(it.price * q));
      var rm = document.createElement('button'); rm.type = 'button'; rm.className = 'grid h-8 w-8 place-items-center rounded-lg text-ink-2 hover:bg-surface-2'; rm.setAttribute('aria-label', 'Remove ' + it.name); rm.textContent = '×';
      rm.addEventListener('click', function () { setQty(it, 0, false); });
      li.appendChild(left); li.appendChild(amt); li.appendChild(rm); ul.appendChild(li);
    });
    $('o-summary-empty').classList.toggle('hidden', n !== 0);
    $('o-send').disabled = n === 0;
    $('o-send').classList.toggle('opacity-50', n === 0);
    save();
    if (n === 0 && sheet.classList.contains('is-open')) closeSheet();
  }

  function save() {
    try {
      var o = {}; items.forEach(function (it) { var q = qtyOf(it); if (q > 0) o[it.row.querySelector('input').name] = q; });
      sessionStorage.setItem(storeKey, JSON.stringify(o));
    } catch (e) { /* private mode: fine */ }
  }
  function restore() {
    if (form.getAttribute('data-has-qty') === '1') return;     // the server sent values back after an error: keep those
    try {
      var o = JSON.parse(sessionStorage.getItem(storeKey) || '{}');
      items.forEach(function (it) { var q = parseFloat(o[it.input.name]); if (q > 0) it.input.value = qtyText(Math.min(q, it.max)); });
    } catch (e) { /* ignore */ }
  }

  // ---- row buttons ------------------------------------------------------------------------------
  items.forEach(function (it) {
    it.add.addEventListener('click', function () { setQty(it, 1, true); });
    it.stepper.addEventListener('click', function (e) {
      var b = e.target.closest('[data-step]'); if (!b) return;
      var step = parseInt(b.getAttribute('data-step'), 10), q = qtyOf(it);
      if (step > 0 && q >= it.max) { it.line.hidden = false; it.line.textContent = 'That is all the shop has.'; return; }
      setQty(it, q + step, true);
    });
    it.input.addEventListener('input', function () { var q = parseFloat(it.input.value); if (q > it.max) it.input.value = qtyText(it.max); paintRow(it, false); recount(); });
    it.input.addEventListener('focus', function () { it.input.select(); });
  });

  // ---- search and categories --------------------------------------------------------------------
  var cats = sections.map(function (s) { return s.getAttribute('data-cat'); });
  var activeCat = '';
  var chips = $('o-chips');
  function chip(label, value) {
    var b = document.createElement('button'); b.type = 'button'; b.className = 'o-chip'; b.textContent = label; b.setAttribute('data-value', value); b.setAttribute('aria-pressed', value === activeCat ? 'true' : 'false');
    b.addEventListener('click', function () { activeCat = value; filter(); window.scrollTo({ top: 0, behavior: 'smooth' }); });
    return b;
  }
  function buildChips() {
    while (chips.firstChild) chips.removeChild(chips.firstChild);
    if (cats.length > 1) { chips.appendChild(chip('All', '')); cats.forEach(function (c) { chips.appendChild(chip(c, c)); }); }
    else chips.hidden = true;
  }
  function filter() {
    var term = $('o-search').value.trim().toLowerCase(), shown = 0;
    sections.forEach(function (s) {
      var catOk = activeCat === '' || s.getAttribute('data-cat') === activeCat, any = 0;
      Array.prototype.forEach.call(s.querySelectorAll('[data-product]'), function (r) {
        var ok = catOk && (term === '' || r.getAttribute('data-name').indexOf(term) !== -1);
        r.hidden = !ok; if (ok) any++;
      });
      s.hidden = any === 0; shown += any;
    });
    $('o-empty').classList.toggle('hidden', shown !== 0);
    Array.prototype.forEach.call(chips.children, function (c) { c.setAttribute('aria-pressed', c.getAttribute('data-value') === activeCat ? 'true' : 'false'); });
  }
  $('o-search').addEventListener('input', filter);
  $('o-toolbar').hidden = false;

  // ---- review sheet -----------------------------------------------------------------------------
  function openSheet() {
    lastFocus = document.activeElement;
    sheet.classList.add('is-open'); backdrop.hidden = false; bar.hidden = true; document.body.classList.add('o-lock');
    var first = $('o-name'); if (first && !first.value) setTimeout(function () { first.focus(); }, 320);
  }
  function closeSheet() {
    sheet.classList.remove('is-open'); backdrop.hidden = true; document.body.classList.remove('o-lock');
    recountBarOnly(); if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  function recountBarOnly() { var n = items.filter(function (it) { return qtyOf(it) > 0; }).length; bar.hidden = n === 0; }
  $('o-open').addEventListener('click', openSheet);
  $('o-close').hidden = false;
  $('o-close').addEventListener('click', closeSheet);
  backdrop.addEventListener('click', closeSheet);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheet.classList.contains('is-open')) closeSheet(); });

  // ---- send: check the details first, say what is wrong, never send twice -------------------------
  function fail(msg, field) { var p = $('o-err'); p.textContent = msg; p.classList.remove('hidden'); if (field) field.focus(); }
  form.addEventListener('submit', function (e) {
    $('o-err').classList.add('hidden');
    if (!items.some(function (it) { return qtyOf(it) > 0; })) { e.preventDefault(); fail('Choose at least one item first.'); return; }
    var name = $('o-name'), phone = $('o-phone');
    if (name.value.trim().length < 2) { e.preventDefault(); fail('Please enter your name.', name); return; }
    var digits = phone.value.replace(/\D/g, '');
    if (!/^(0[789][01]\d{8}|234[789][01]\d{8})$/.test(digits)) { e.preventDefault(); fail('Enter a Nigerian mobile number like 0803 123 4567.', phone); return; }
    var s = $('o-send'); s.disabled = true; s.textContent = 'Sending...';
    try { sessionStorage.removeItem(storeKey); } catch (x) { /* ignore */ }
  });

  // ---- start ------------------------------------------------------------------------------------
  restore();
  buildChips();
  items.forEach(function (it) { paintRow(it, false); });
  recount();
  if (form.getAttribute('data-reopen') === '1') openSheet();
})();
