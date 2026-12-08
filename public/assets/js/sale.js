// Sale screen: search products, build the cart, record.
(function () {
  'use strict';
  var form = document.getElementById('sale-form');
  if (!form) return;
  var cfg = JSON.parse(form.getAttribute('data-sale') || '{}');
  var $ = function (id) { return document.getElementById(id); };
  var search = $('sale-search'), list = $('sale-list'), status = $('sale-status');
  var linesEl = $('cart-lines'), totalsEl = $('cart-totals'), submit = $('sale-submit');
  var cart = [], shown = [], cat = 0, ticket = 0, timer = null, open = -1, snCache = {};

  // Integer kobo, rounded once, half away from zero.
  var K = {
    parse: function (v) {
      var t = String(v == null ? '' : v).trim();
      if (/e/i.test(t) && isFinite(Number(t))) t = Number(t).toFixed(3);
      var s = t.replace(/[^0-9.\-]/g, '');
      if (!s || s === '-' || s === '.') return 0;
      var neg = s[0] === '-', parts = s.replace('-', '').split('.'), w = parts[0], f = ((parts[1] || '') + '000').slice(0, 3);
      var k = parseInt(w || '0', 10) * 100 + parseInt(f.slice(0, 2), 10) + (parseInt(f[2], 10) >= 5 ? 1 : 0);
      return neg ? -k : k;
    },
    fmt: function (k) {
      var neg = k < 0; k = Math.abs(k);
      return (neg ? '-' : '') + '₦' + Math.floor(k / 100).toLocaleString('en-US') + '.' + String(k % 100).padStart(2, '0');
    },
    input: function (k) { return (k / 100).toFixed(2); },
    scaled: function (k, n, d) {
      if (!k || !n || !d) return 0;
      var p = BigInt(k) * BigInt(n), sg = p < 0n ? -1n : 1n, a = p < 0n ? -p : p;
      return Number(sg * ((a * 2n + BigInt(d)) / (2n * BigInt(d))));
    },
    mulQty: function (k, q) { return K.scaled(k, Math.round(q * 10000), 10000); },
    pct: function (k, r) { return K.scaled(k, Math.round(r * 100), 10000); }
  };

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function qtyText(q) { return String(Math.round(q * 10000) / 10000); }
  function loc() { var l = $('sale-location'); return l ? l.value : ''; }
  function toast(m, t) { if (window.bizz) window.bizz(m, t || 'info'); }
  function itemsUrl(ids) { return cfg.search.replace('ajax=search', 'ajax=items') + '&ids=' + ids.join(',') + '&loc=' + encodeURIComponent(loc()); }

  function get(url) {
    return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) {
      if (!r.ok) throw new Error('bad');
      return r.json();
    });
  }

  function save() {
    try {
      sessionStorage.setItem(cfg.key, JSON.stringify(cart.map(function (l) { return { id: l.p.id, qty: l.qty, price: l.price, disc: l.disc, uom: l.uom, sn: l.sn }; })));
    } catch (e) {}
  }

  function restore() {
    var saved;
    try { saved = JSON.parse(sessionStorage.getItem(cfg.key) || '[]'); } catch (e) { saved = []; }
    if (!saved.length) return;
    get(itemsUrl(saved.map(function (s) { return s.id; }))).then(function (r) {
      var byId = {};
      (r.items || []).forEach(function (p) { byId[p.id] = p; });
      saved.forEach(function (s) {
        var p = byId[s.id]; if (!p) return;
        var u = (p.uoms || []).filter(function (x) { return String(x.id) === String(s.uom); })[0];
        var sn = p.sn ? (s.sn || []) : null;
        cart.push({ p: p, qty: sn ? sn.length : s.qty, price: s.price, disc: s.disc || 0, uom: u ? String(u.id) : '', factor: u ? u.factor : 1, sn: sn });
        if (sn) serialsFor(p.id);
      });
      renderCart(); renderList();
    }).catch(function () {});
  }

  function load() {
    var mine = ++ticket;
    list.setAttribute('aria-busy', 'true');
    get(cfg.search + '&q=' + encodeURIComponent(search.value.trim()) + '&cat=' + cat + '&loc=' + encodeURIComponent(loc()))
      .then(function (d) {
        if (mine !== ticket) return;
        shown = d.items || [];
        status.textContent = shown.length ? '' : 'Nothing matches. Try another word.';
        status.hidden = shown.length > 0;
        renderList();
      })
      .catch(function () { if (mine === ticket) status.textContent = 'Could not load products. Check the connection.'; })
      .then(function () { if (mine === ticket) list.removeAttribute('aria-busy'); });
  }

  function inCart(id) { for (var i = 0; i < cart.length; i++) if (cart[i].p.id === id) return cart[i]; return null; }

  function stockBadge(p) {
    var out = p.qty <= 0, low = !out && p.qty <= 5;
    var cls = out ? 'bg-danger-bg text-danger-fg' : (low ? 'bg-warning-bg text-warning-fg' : 'bg-success-bg text-success-fg');
    return '<span class="inline-flex items-center h-7 px-2.5 rounded-md text-sm font-medium ' + cls + '">' + (out ? 'Out of stock' : qtyText(p.qty) + ' in stock') + '</span>';
  }

  function renderList() {
    list.innerHTML = shown.map(function (p, i) {
      var line = inCart(p.id);
      return '<tr class="hover:bg-surface-2">' +
        '<td class="px-4 sm:px-5 py-3"><span class="block font-medium text-ink [overflow-wrap:anywhere]">' + esc(p.name) + '</span>' +
        '<span class="sm:hidden mt-1 flex flex-wrap items-center gap-2"><span class="text-sm text-ink-2 tabular-nums">' + K.fmt(p.price) + '</span>' + stockBadge(p) + '</span></td>' +
        '<td class="px-5 py-3 hidden sm:table-cell">' + stockBadge(p) + '</td>' +
        '<td class="px-5 py-3 hidden sm:table-cell text-right text-ink tabular-nums whitespace-nowrap">' + K.fmt(p.price) + '</td>' +
        '<td class="pl-2 pr-4 sm:px-5 py-3 text-right align-middle w-px">' + (line
          ? '<div class="inline-flex items-center h-11 rounded-lg border border-primary-border bg-primary-soft text-primary-strong">' +
            '<button type="button" data-less="' + i + '" class="w-11 h-11 text-lg" aria-label="One less">−</button>' +
            '<span class="min-w-[1.75rem] text-center text-base font-semibold tabular-nums">' + qtyText(line.qty) + '</span>' +
            '<button type="button" data-pick="' + i + '" class="w-11 h-11 text-lg" aria-label="One more">+</button></div>'
          : '<button type="button" data-pick="' + i + '" class="inline-flex items-center justify-center h-11 min-w-[5.5rem] px-3 rounded-lg text-sm font-semibold whitespace-nowrap border border-line text-ink hover:bg-surface-2">Add</button>') +
        '</td></tr>';
    }).join('');
  }

  // Serial lines: quantity is the number of serials.
  function serialsFor(pid) {
    if (snCache[pid] || !cfg.serials) return;
    snCache[pid] = [];
    get(cfg.serials + '&pid=' + pid).then(function (d) { snCache[pid] = d.serials || []; renderCart(); }).catch(function () {});
  }
  function focusSerial(l) {
    var el = linesEl.querySelector('[data-sn-input="' + cart.indexOf(l) + '"]');
    if (el) el.focus();
  }
  function addSerial(l, raw) {
    var v = String(raw || '').trim().replace(/\s+/g, ' ');
    if (!v) return false;
    if (l.sn.some(function (x) { return x.toUpperCase() === v.toUpperCase(); })) { toast(v + ' is already on this sale.', 'warning'); return false; }
    l.sn.push(v); l.qty = l.sn.length;
    if (l.qty > l.p.qty) toast('Only ' + qtyText(l.p.qty) + ' of ' + l.p.name + ' in stock.', 'warning');
    renderCart(); renderList(); focusSerial(l);
    return true;
  }

  function add(p) {
    var line = inCart(p.id);
    if (p.sn) {
      if (!line) { cart.push(line = { p: p, qty: 0, price: p.price, disc: 0, uom: '', factor: 1, sn: [] }); serialsFor(p.id); }
      renderCart(); renderList(); openCart(window.innerWidth < 1024); focusSerial(line);
      return;
    }
    if (line) line.qty = Math.round((line.qty + 1) * 10000) / 10000;
    else cart.push(line = { p: p, qty: 1, price: p.price, disc: 0, uom: '', factor: 1 });
    if (line.qty * line.factor > p.qty) toast('Only ' + qtyText(p.qty) + ' ' + p.unit + ' of ' + p.name + ' in stock.', 'warning');
    renderCart(); renderList();
  }

  function serialHtml(l, i) {
    var have = l.sn.map(function (x) { return x.toUpperCase(); });
    var opts = (snCache[l.p.id] || []).filter(function (x) { return have.indexOf(x.toUpperCase()) < 0; });
    return '<div class="pb-3"><div class="flex gap-2">' +
      '<input type="text" data-sn-input="' + i + '" list="sn-opts-' + i + '" autocomplete="off" maxlength="80" placeholder="Scan or type serial" aria-label="Serial number for ' + esc(l.p.name) + '" class="flex-1 min-w-0 h-11 px-3 rounded-lg border border-line bg-surface text-base font-mono">' +
      '<button type="button" data-sn-add="' + i + '" class="h-11 px-4 rounded-lg border border-line text-base font-semibold text-ink hover:bg-surface-2">Add</button></div>' +
      '<datalist id="sn-opts-' + i + '">' + opts.map(function (x) { return '<option value="' + esc(x) + '">'; }).join('') + '</datalist>' +
      (l.sn.length ? '<ul class="mt-2 flex flex-wrap gap-2">' + l.sn.map(function (x, j) {
        return '<li class="inline-flex items-center h-11 pl-3 rounded-lg bg-surface-2 text-sm font-mono text-ink">' + esc(x) +
          '<button type="button" data-sn-rm="' + i + ':' + j + '" class="w-11 h-11 text-lg text-ink-3 hover:text-danger-fg" aria-label="Remove serial ' + esc(x) + '">×</button></li>';
      }).join('') + '</ul>' : '<p class="mt-2 text-sm text-warning-fg">Add one serial number per unit.</p>') + '</div>';
  }

  function lineHtml(l, i) {
    var edit = i === open, uoms = cfg.uom && l.p.uoms && l.p.uoms.length, inp = 'w-full h-11 px-3 rounded-lg border border-line bg-surface text-base';
    var bin = '<svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/></svg>';
    var head = '<div class="flex items-start gap-3 pt-3"><span class="flex-1 min-w-0 text-base font-semibold text-ink [overflow-wrap:anywhere]">' + esc(l.p.name) + '</span>' +
      '<span class="text-base font-semibold text-ink tabular-nums" data-total="' + i + '"></span></div>' +
      '<div class="flex items-center gap-2 pt-2 pb-3">' + (l.sn ? '<span class="text-sm text-ink-2 tabular-nums">' + l.sn.length + '</span>' : '<div class="inline-flex items-center rounded-lg border border-line">' +
      '<button type="button" data-step="-1" data-i="' + i + '" class="w-11 h-11 text-lg text-ink-2 hover:bg-surface-2 rounded-l-lg" aria-label="One less">−</button>' +
      '<input type="number" inputmode="decimal" step="0.0001" min="0.0001" value="' + qtyText(l.qty) + '" data-qty="' + i + '" aria-label="Quantity" class="w-12 h-11 text-center text-base font-semibold border-0 bg-transparent">' +
      '<button type="button" data-step="1" data-i="' + i + '" class="w-11 h-11 text-lg text-ink-2 hover:bg-surface-2 rounded-r-lg" aria-label="One more">+</button></div>') +
      '<span class="text-sm text-ink-3 tabular-nums" data-unit="' + i + '">× ' + K.fmt(l.price) + '</span>' +
      '<button type="button" data-open="' + i + '" aria-expanded="' + edit + '" class="ml-auto min-h-[44px] px-2 text-sm font-semibold text-primary-strong hover:underline">' + (edit ? 'Done' : 'Edit') + '</button>' +
      '<button type="button" data-rm="' + i + '" class="inline-flex items-center justify-center w-11 h-11 rounded-lg text-ink-2 hover:bg-danger-bg hover:text-danger-fg" aria-label="Remove">' + bin + '</button></div>';
    if (l.sn) head += serialHtml(l, i);
    if (!edit) return '<li>' + head + '</li>';
    return '<li>' + head + '<div class="pb-4 space-y-3">' +
      '<label class="block text-sm text-ink-3">Price (₦)<input type="number" step="0.01" min="0" value="' + K.input(l.price) + '" data-price="' + i + '" class="mt-1 ' + inp + '"></label>' +
      (cfg.tax ? '<label class="block text-sm text-ink-3">Discount (₦)<input type="number" step="0.01" min="0" value="' + K.input(l.disc) + '" data-disc="' + i + '" class="mt-1 ' + inp + '"></label>' : '') +
      (uoms && !l.sn ? '<label class="block text-sm text-ink-3">Unit<select data-uom="' + i + '" class="mt-1 ' + inp + '"><option value="">' + esc(l.p.unit) + '</option>' +
        l.p.uoms.map(function (u) { return '<option value="' + u.id + '"' + (String(u.id) === String(l.uom) ? ' selected' : '') + '>' + esc(u.name) + ' (×' + u.factor + ')</option>'; }).join('') + '</select></label>' : '') +
      '</div></li>';
  }

  function renderCart() {
    if (open >= cart.length) open = -1;
    $('cart-empty').hidden = cart.length > 0;
    $('cart-extra').hidden = cart.length === 0;
    linesEl.innerHTML = cart.map(lineHtml).join('');
    totals();
    save();
  }

  function split(total, weights) {
    var sum = weights.reduce(function (a, b) { return a + b; }, 0);
    if (sum <= 0 || total === 0) return weights.map(function () { return 0; });
    var T = BigInt(total), S = BigInt(sum), parts = [], rem = [], given = 0n;
    weights.forEach(function (w, i) { var ex = T * BigInt(w); parts.push(ex / S); rem.push([ex % S, i]); given += ex / S; });
    var left = Number(T - given);
    rem.sort(function (a, b) { return (a[0] === b[0] ? 0 : (a[0] > b[0] ? -1 : 1)) || (a[1] - b[1]); });
    for (var j = 0; j < rem.length && left > 0; j++, left--) parts[rem[j][1]] += 1n;
    return parts.map(Number);
  }

  function uncheck(box) { var i = box.querySelector('input'); if (i) i.checked = false; }

  function totals() {
    var lines = cart.map(function (l) {
      var gross = K.mulQty(l.price, l.qty);
      return { list: gross, discount: Math.min(Math.max(l.disc, 0), gross), rate: cfg.tax ? (l.p.rate || 0) : 0 };
    });
    var afterLine = 0, anyFree = lines.some(function (l) { return l.list - l.discount <= 0; }), freeRow = $('free-row');
    if (freeRow) { freeRow.hidden = !anyFree; if (!anyFree) uncheck(freeRow); }
    lines.forEach(function (l) { afterLine += l.list - l.discount; });
    var od = $('order-discount') ? Math.min(Math.max(K.parse($('order-discount').value), 0), afterLine) : 0;
    var shares = split(od, lines.map(function (l) { return l.list - l.discount; }));
    var revenue = 0, tax = 0;
    lines.forEach(function (l, i) {
      var amount = l.list - l.discount - shares[i], bp = Math.round(l.rate * 100);
      var lt = cfg.vatInclusive ? (bp > 0 ? K.scaled(amount, bp, 10000 + bp) : 0) : K.pct(amount, l.rate);
      revenue += cfg.vatInclusive ? amount - lt : amount; tax += lt;
      var el = linesEl.querySelector('[data-total="' + i + '"]'); if (el) el.textContent = K.fmt(l.list - l.discount);
    });
    var due = revenue + tax, rows = [];
    if (od) rows.push(['Discount', '−' + K.fmt(od)]);
    if (tax && !cfg.vatInclusive) rows.push(['Tax', K.fmt(tax)]);
    totalsEl.innerHTML = rows.map(function (r) { return '<div class="flex justify-between text-ink-3"><dt>' + r[0] + '</dt><dd class="tabular-nums">' + r[1] + '</dd></div>'; }).join('') +
      '<div class="flex justify-between items-baseline"><dt class="text-base text-ink">Total</dt><dd class="text-2xl font-bold text-ink tabular-nums">' + K.fmt(due) + '</dd></div>' +
      (tax && cfg.vatInclusive ? '<div class="flex justify-between text-sm text-ink-3"><dt>Includes tax</dt><dd class="tabular-nums">' + K.fmt(tax) + '</dd></div>' : '');
    var n = 0; cart.forEach(function (l) { n += l.qty; });
    var count = qtyText(n) + (n === 1 ? ' item' : ' items');
    $('bar-count').textContent = count;
    $('bar-total').textContent = K.fmt(due);
    $('sale-bar').hidden = cart.length === 0;
    submit.disabled = cart.length === 0;
    submit.textContent = cart.length ? 'Record sale · ' + K.fmt(due) : 'Record sale';
  }

  function openCart(on) {
    $('sale-cart').classList.toggle('hidden', !on);
    $('sale-cart').classList.toggle('flex', on);
    document.body.classList.toggle('overflow-hidden', on);
  }

  function scan(code) {
    return get(cfg.scan + '&code=' + encodeURIComponent(code)).then(function (d) {
      if (!d.product_id) return false;
      return get(itemsUrl([d.product_id])).then(function (r) {
        var p = (r.items || [])[0]; if (!p) return false;
        if (d.serial && p.sn) { add(p); addSerial(inCart(p.id), d.serial); toast(p.name + ' added.', 'success'); return true; }
        add(p);
        var l = inCart(p.id), u = (p.uoms || []).filter(function (x) { return x.id === d.uom_id; })[0];
        if (l && u) { l.uom = String(u.id); l.factor = u.factor; l.price = K.mulQty(p.price, u.factor); renderCart(); }
        toast(p.name + ' added.', 'success');
        return true;
      });
    }).catch(function () { return false; });
  }

  search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(load, 250); });
  search.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    var code = search.value.trim();
    if (!code) return;
    var done = function (ok) {
      if (!ok && shown.length === 1) { add(shown[0]); ok = true; }
      if (ok) { search.value = ''; load(); }
    };
    scan(code).then(done);
  });

  var catSel = $('sale-cat');
  if (catSel) catSel.addEventListener('change', function () { cat = parseInt(catSel.value, 10) || 0; load(); });

  list.addEventListener('click', function (e) {
    var b = e.target.closest('[data-pick]'); if (b) { add(shown[+b.getAttribute('data-pick')]); return; }
    var less = e.target.closest('[data-less]'), l = less && inCart(shown[+less.getAttribute('data-less')].id);
    if (!l) return;
    if (l.sn) { l.sn.pop(); l.qty = l.sn.length; if (!l.qty) { cart.splice(cart.indexOf(l), 1); open = -1; } renderCart(); renderList(); return; }
    var q = Math.round((l.qty - 1) * 10000) / 10000;
    if (q <= 0) { cart.splice(cart.indexOf(l), 1); open = -1; } else l.qty = q;
    renderCart(); renderList();
  });

  linesEl.addEventListener('click', function (e) {
    var op = e.target.closest('[data-open]'), rm = e.target.closest('[data-rm]'), st = e.target.closest('[data-step]');
    var sa = e.target.closest('[data-sn-add]'), sr = e.target.closest('[data-sn-rm]');
    if (sa) { var si = +sa.getAttribute('data-sn-add'), inp = linesEl.querySelector('[data-sn-input="' + si + '"]'); if (inp) addSerial(cart[si], inp.value); return; }
    if (sr) { var ij = sr.getAttribute('data-sn-rm').split(':'), sl = cart[+ij[0]]; sl.sn.splice(+ij[1], 1); sl.qty = sl.sn.length; renderCart(); renderList(); focusSerial(sl); return; }
    if (op) { var i = +op.getAttribute('data-open'); open = open === i ? -1 : i; renderCart(); return; }
    if (rm) { cart.splice(+rm.getAttribute('data-rm'), 1); open = -1; renderCart(); renderList(); }
    if (st) {
      var k = +st.getAttribute('data-i'), l = cart[k];
      var q = Math.round((l.qty + (+st.getAttribute('data-step'))) * 10000) / 10000;
      if (q <= 0) { cart.splice(k, 1); open = -1; } else l.qty = q;
      renderCart(); renderList();
    }
  });
  linesEl.addEventListener('keydown', function (e) {
    var t = e.target;
    if (e.key === 'Enter' && t.hasAttribute('data-sn-input')) { e.preventDefault(); addSerial(cart[+t.getAttribute('data-sn-input')], t.value); }
  });
  linesEl.addEventListener('input', function (e) {
    var t = e.target, i;
    if (t.hasAttribute('data-qty')) { i = +t.getAttribute('data-qty'); cart[i].qty = Math.max(0, parseFloat(t.value) || 0); }
    else if (t.hasAttribute('data-price')) { i = +t.getAttribute('data-price'); cart[i].price = Math.max(0, K.parse(t.value)); }
    else if (t.hasAttribute('data-disc')) { i = +t.getAttribute('data-disc'); cart[i].disc = Math.max(0, K.parse(t.value)); }
    else return;
    var head = linesEl.querySelector('[data-unit="' + i + '"]');
    if (head) head.textContent = '× ' + K.fmt(cart[i].price);
    totals(); save();
  });
  linesEl.addEventListener('change', function (e) {
    var t = e.target;
    if (t.hasAttribute('data-qty')) renderList();
    if (t.hasAttribute('data-uom')) {
      var l = cart[+t.getAttribute('data-uom')], u = (l.p.uoms || []).filter(function (x) { return String(x.id) === t.value; })[0];
      l.uom = t.value; l.factor = u ? u.factor : 1; l.price = K.mulQty(l.p.price, l.factor); renderCart();
    }
  });

  form.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target.type !== 'submit') e.preventDefault();
  });

  form.querySelectorAll('[data-toggle]').forEach(function (b) {
    b.addEventListener('click', function () {
      var box = $(b.getAttribute('data-toggle'));
      box.hidden = !box.hidden;
      if (!box.hidden) { var f = box.querySelector('input,select'); if (f) f.focus(); }
    });
  });

  if ($('order-discount')) $('order-discount').addEventListener('input', totals);
  var credit = $('pay-credit');
  if (credit) credit.addEventListener('change', function () {
    $('credit-due').hidden = !credit.checked;
    var over = $('override-row');
    if (over) { over.hidden = !credit.checked; if (!credit.checked) uncheck(over); }
  });
  var custSel = $('customer-id'), custName = $('customer-name');
  function custLink() {
    var t = (custName && custName.value.trim()) || (custSel && custSel.value ? custSel.options[custSel.selectedIndex].text : '');
    $('cust-link').textContent = t ? 'Customer: ' + t : 'Add customer';
  }
  [custSel, custName, $('customer-phone')].forEach(function (el) { if (el) { el.addEventListener('change', custLink); el.addEventListener('input', custLink); } });

  // Add an account customer without leaving the sale.
  var newCust = $('new-cust'), newSave = $('new-cust-save');
  function saveCustomer() {
    var name = $('new-cust-name').value.trim();
    if (name.length < 2) { toast('Enter the customer name.', 'warning'); $('new-cust-name').focus(); return; }
    var body = new FormData();
    body.append('csrf_token', form.querySelector('[name="csrf_token"]').value);
    body.append('action', 'create');
    body.append('name', name);
    body.append('phone', $('new-cust-phone').value.trim());
    body.append('is_active', '1');
    newSave.disabled = true;
    fetch(newCust.getAttribute('data-new-customer'), { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { toast(d.error || 'Could not save the customer.', 'error'); return; }
        var o = document.createElement('option');
        o.value = d.customer.id; o.textContent = d.customer.name;
        custSel.appendChild(o); custSel.value = String(d.customer.id);
        $('new-cust-name').value = ''; $('new-cust-phone').value = '';
        newCust.hidden = true; custLink();
        toast(d.customer.name + ' added.', 'success');
      })
      .catch(function () { toast('Could not save the customer. Check the connection.', 'error'); })
      .then(function () { newSave.disabled = false; });
  }
  if (newSave) {
    newSave.addEventListener('click', saveCustomer);
    newCust.addEventListener('keydown', function (e) { if (e.key === 'Enter') saveCustomer(); });
  }

  var locSel = $('sale-location');
  if (locSel) locSel.addEventListener('change', function () {
    load();
    if (!cart.length) return;
    get(itemsUrl(cart.map(function (l) { return l.p.id; })))
      .then(function (r) { (r.items || []).forEach(function (p) { var l = inCart(p.id); if (l) l.p.qty = p.qty; }); renderList(); });
  });

  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-cart-open]')) openCart(true);
    if (e.target.closest('[data-cart-close]')) openCart(false);
  });

  var confirmed = false, dlg = $('sale-confirm');
  var okBtn = dlg && dlg.querySelector('[data-confirm-ok]'), backBtn = dlg && dlg.querySelector('[data-confirm-cancel]');
  if (!okBtn || !backBtn) dlg = null;
  function askConfirm(due) {
    $('confirm-lines').innerHTML = cart.map(function (l) {
      return '<li class="flex justify-between gap-3 py-2"><span class="min-w-0"><span class="block truncate">' + esc(qtyText(l.qty)) + ' × ' + esc(l.p.name) + '</span>' + (l.sn ? '<span class="block text-sm text-ink-3 font-mono [overflow-wrap:anywhere]">' + esc(l.sn.join(', ')) + '</span>' : '') + '</span><span class="tabular-nums">' + K.fmt(Math.max(K.mulQty(l.price, l.qty) - l.disc, 0)) + '</span></li>';
    }).join('');
    $('confirm-total').textContent = submit.textContent.replace(/^Record sale · /, '');
    var m = form.querySelector('[name="payment_method"]:checked'), who = $('cust-link').textContent;
    $('confirm-meta').textContent = 'Paid by ' + (m ? m.parentNode.textContent.trim() : 'Cash') + (who !== 'Add customer' ? ' · ' + who.replace('Customer: ', '') : '');
    dlg.hidden = false;
    document.body.style.overflow = 'hidden';
    okBtn.focus();
  }
  function closeConfirm() { dlg.hidden = true; document.body.style.overflow = ''; submit.focus(); }
  if (dlg) {
    backBtn.addEventListener('click', closeConfirm);
    dlg.addEventListener('mousedown', function (e) { if (e.target === dlg) closeConfirm(); });
    dlg.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); closeConfirm(); } });
    okBtn.addEventListener('click', function () {
      $('hide-preview-again').value = $('confirm-skip').checked ? '1' : '';
      confirmed = true; dlg.hidden = true; document.body.style.overflow = '';
      form.requestSubmit(submit);
    });
  }

  form.addEventListener('submit', function (e) {
    var bad = cart.filter(function (l) { return !(l.qty > 0); })[0];
    if (!cart.length || bad) { e.preventDefault(); toast(!bad ? 'Add at least one product.' : (bad.sn ? 'Add the serial number for ' + bad.p.name + '.' : 'Each item needs a quantity above 0.'), 'warning'); if (bad && bad.sn) { openCart(window.innerWidth < 1024); focusSerial(bad); } return; }
    if (credit && credit.checked && custSel && !custSel.value) { e.preventDefault(); toast('Pick the account customer for a credit sale.', 'warning'); $('cust-box').hidden = false; return; }
    var html = '';
    cart.forEach(function (l, i) {
      var f = function (k, v) { return '<input type="hidden" name="items[' + i + '][' + k + ']" value="' + esc(v) + '">'; };
      html += f('product_id', l.p.id) + f('quantity', qtyText(l.qty)) + f('unit_price', K.input(l.price)) + (cfg.tax ? f('discount', K.input(l.disc)) : '') + (l.uom ? f('uom_id', l.uom) : '') + (l.sn ? f('serials', l.sn.join('\n')) : '');
    });
    $('sale-lines-out').innerHTML = html;
    if (cfg.confirm && dlg && !confirmed) { e.preventDefault(); askConfirm(); return; }
    confirmed = false;
  });

  totals();
  load();
  restore();
})();
