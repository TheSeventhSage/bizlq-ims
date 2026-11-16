// New sale screen: search, cart, live totals, submit.
(function () {
  'use strict';
  var form = document.getElementById('sale-form');
  if (!form) return;
  var cfg = JSON.parse(form.getAttribute('data-sale') || '{}');
  var $ = function (id) { return document.getElementById(id); };
  var search = $('sale-search'), grid = $('sale-grid'), status = $('sale-status');
  var linesEl = $('cart-lines'), totalsEl = $('cart-totals'), submit = $('sale-submit');
  var cart = [], shown = [], cat = 0, ticket = 0, timer = null;

  // Integer kobo, rounded once, half away from zero, as on the server.
  var K = {
    parse: function (v) {
      var s = String(v == null ? '' : v).replace(/[^0-9.\-]/g, '');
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

  function get(url) {
    return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) {
      if (!r.ok) throw new Error('bad');
      return r.json();
    });
  }

  function load() {
    var mine = ++ticket;
    status.textContent = 'Loading…';
    grid.setAttribute('aria-busy', 'true');
    get(cfg.search + '&q=' + encodeURIComponent(search.value.trim()) + '&cat=' + cat + '&loc=' + encodeURIComponent(loc()))
      .then(function (d) {
        if (mine !== ticket) return;
        shown = d.items || [];
        status.textContent = shown.length ? (search.value.trim() || cat ? '' : 'Popular products') : 'No products match. Try another word.';
        renderGrid();
      })
      .catch(function () { if (mine === ticket) status.textContent = 'Could not load products. Check the connection.'; })
      .then(function () { if (mine === ticket) grid.removeAttribute('aria-busy'); });
  }

  function inCart(id) { for (var i = 0; i < cart.length; i++) if (cart[i].p.id === id) return cart[i]; return null; }

  function renderGrid() {
    grid.innerHTML = shown.map(function (p, i) {
      var line = inCart(p.id), out = p.qty <= 0;
      return '<button type="button" data-pick="' + i + '" class="relative text-left min-h-[96px] p-3 rounded-2xl border bg-surface hover:border-primary focus-visible:ring-2 focus-visible:ring-primary transition-colors ' + (line ? 'border-primary' : 'border-line') + '">' +
        '<span class="block font-semibold text-ink leading-snug line-clamp-2">' + esc(p.name) + '</span>' +
        '<span class="block mt-1 text-base font-bold text-ink">' + K.fmt(p.price) + '</span>' +
        '<span class="block text-sm ' + (out ? 'text-danger-fg' : 'text-ink-3') + '">' + (out ? 'Out of stock' : qtyText(p.qty) + ' ' + esc(p.unit) + ' left') + '</span>' +
        (line ? '<span class="absolute top-2 right-2 min-w-[1.75rem] h-7 px-2 rounded-full bg-primary text-primary-fg text-sm font-bold flex items-center justify-center">' + qtyText(line.qty) + '</span>' : '') +
        '</button>';
    }).join('');
  }

  function add(p) {
    var line = inCart(p.id);
    if (line) line.qty = Math.round((line.qty + 1) * 10000) / 10000;
    else cart.push(line = { p: p, qty: 1, price: p.price, disc: 0, uom: '', factor: 1 });
    if (line.qty * line.factor > p.qty) toast('Only ' + qtyText(p.qty) + ' ' + p.unit + ' of ' + p.name + ' in stock.', 'warning');
    renderCart(); renderGrid();
  }

  function renderCart() {
    $('cart-empty').hidden = cart.length > 0;
    linesEl.innerHTML = cart.map(function (l, i) {
      var uoms = cfg.uom && l.p.uoms && l.p.uoms.length;
      return '<li class="py-3" data-line="' + i + '">' +
        '<div class="flex items-start gap-2"><span class="flex-1 min-w-0 font-semibold text-ink leading-snug">' + esc(l.p.name) + '</span>' +
        '<button type="button" data-rm="' + i + '" class="-mt-2 -mr-2 inline-flex items-center justify-center w-11 h-11 rounded-xl text-ink-3 hover:bg-surface-2 hover:text-danger-fg" aria-label="Remove ' + esc(l.p.name) + '">✕</button></div>' +
        '<div class="mt-1 flex items-center gap-3">' +
        '<div class="inline-flex items-center rounded-xl border border-line">' +
        '<button type="button" data-step="-1" data-i="' + i + '" class="w-11 h-11 text-xl text-ink-2 hover:bg-surface-2 rounded-l-xl" aria-label="One less">−</button>' +
        '<input type="number" inputmode="decimal" step="0.0001" min="0.0001" value="' + qtyText(l.qty) + '" data-qty="' + i + '" aria-label="Quantity" class="w-16 h-11 text-center text-base font-semibold border-x border-line bg-surface">' +
        '<button type="button" data-step="1" data-i="' + i + '" class="w-11 h-11 text-xl text-ink-2 hover:bg-surface-2 rounded-r-xl" aria-label="One more">+</button></div>' +
        '<span class="ml-auto text-base font-bold text-ink" data-total="' + i + '"></span></div>' +
        '<details class="mt-1"><summary class="list-none cursor-pointer inline-flex items-center min-h-[44px] text-sm text-ink-3 hover:text-ink">' + K.fmt(l.price) + ' each · change</summary>' +
        '<div class="grid gap-2 ' + (cfg.tax ? 'grid-cols-2' : '') + '">' +
        '<label class="text-sm text-ink-2">Price (₦)<input type="number" step="0.01" min="0" value="' + K.input(l.price) + '" data-price="' + i + '" class="mt-1 w-full h-11 px-3 rounded-xl border border-line bg-surface text-base"></label>' +
        (cfg.tax ? '<label class="text-sm text-ink-2">Discount (₦)<input type="number" step="0.01" min="0" value="' + K.input(l.disc) + '" data-disc="' + i + '" class="mt-1 w-full h-11 px-3 rounded-xl border border-line bg-surface text-base"></label>' : '') +
        (uoms ? '<label class="text-sm text-ink-2 ' + (cfg.tax ? 'col-span-2' : '') + '">Unit<select data-uom="' + i + '" class="mt-1 w-full h-11 px-3 rounded-xl border border-line bg-surface text-base"><option value="">' + esc(l.p.unit) + '</option>' +
          l.p.uoms.map(function (u) { return '<option value="' + u.id + '"' + (String(u.id) === String(l.uom) ? ' selected' : '') + '>' + esc(u.name) + ' (×' + u.factor + ')</option>'; }).join('') + '</select></label>' : '') +
        '</div></details></li>';
    }).join('');
    totals();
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

  function totals() {
    var lines = cart.map(function (l) {
      var list = K.mulQty(l.price, l.qty);
      return { list: list, discount: Math.min(Math.max(l.disc, 0), list), cogs: K.mulQty(l.p.cost, Math.round(l.qty * l.factor * 10000) / 10000), rate: cfg.tax ? (l.p.rate || 0) : 0 };
    });
    var subtotal = 0, afterLine = 0;
    lines.forEach(function (l) { subtotal += l.list; afterLine += l.list - l.discount; });
    var od = $('order-discount') ? Math.min(Math.max(K.parse($('order-discount').value), 0), afterLine) : 0;
    var shares = split(od, lines.map(function (l) { return l.list - l.discount; }));
    var revenue = 0, tax = 0, cogs = 0, discount = 0;
    lines.forEach(function (l, i) {
      var amount = l.list - l.discount - shares[i], bp = Math.round(l.rate * 100);
      var lt = cfg.vatInclusive ? (bp > 0 ? K.scaled(amount, bp, 10000 + bp) : 0) : K.pct(amount, l.rate);
      revenue += cfg.vatInclusive ? amount - lt : amount; tax += lt; cogs += l.cogs; discount += l.discount + shares[i];
      var el = linesEl.querySelector('[data-total="' + i + '"]'); if (el) el.textContent = K.fmt(l.list - l.discount);
    });
    var due = revenue + tax, rows = [];
    if (cfg.tax && (discount || tax)) {
      rows.push(['Subtotal', K.fmt(subtotal)]);
      if (discount) rows.push(['Discount', '−' + K.fmt(discount)]);
      if (tax) rows.push(['Tax', K.fmt(tax)]);
    }
    totalsEl.innerHTML = rows.map(function (r) { return '<div class="flex justify-between text-ink-2"><dt>' + r[0] + '</dt><dd>' + r[1] + '</dd></div>'; }).join('') +
      '<div class="flex justify-between items-baseline pt-1"><dt class="text-base font-semibold text-ink">Total</dt><dd class="text-2xl font-extrabold text-ink">' + K.fmt(due) + '</dd></div>' +
      (cfg.money && cart.length ? '<div class="flex justify-between text-ink-3"><dt>Profit</dt><dd>' + K.fmt(revenue - cogs) + '</dd></div>' : '');
    var n = cart.length;
    $('cart-count').textContent = n ? n + (n === 1 ? ' item' : ' items') : '';
    $('bar-count').textContent = n + (n === 1 ? ' item · view' : ' items · view');
    $('bar-total').textContent = K.fmt(due);
    $('sale-bar').hidden = n === 0;
    submit.disabled = n === 0;
    submit.textContent = n ? 'Record sale · ' + K.fmt(due) : 'Record sale';
  }

  function openCart(on) {
    var c = $('sale-cart');
    c.classList.toggle('hidden', !on);
    document.body.classList.toggle('overflow-hidden', on);
  }

  function scan(code) {
    return get(cfg.scan + '&code=' + encodeURIComponent(code)).then(function (d) {
      if (!d.product_id) return false;
      return get(cfg.search.replace('ajax=search', 'ajax=items') + '&ids=' + d.product_id + '&loc=' + encodeURIComponent(loc())).then(function (r) {
        var p = (r.items || [])[0]; if (!p) return false;
        add(p);
        if (d.uom_id) { var l = inCart(p.id); var u = (p.uoms || []).filter(function (x) { return x.id === d.uom_id; })[0]; if (l && u) { l.uom = String(u.id); l.factor = u.factor; l.price = K.mulQty(p.price, u.factor); renderCart(); } }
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
      if (ok) { search.value = ''; load(); return; }
      if (shown.length === 1) { add(shown[0]); search.value = ''; load(); }
    };
    if (cfg.scan) scan(code).then(done); else done(false);
  });

  var cats = $('sale-cats');
  if (cats) cats.addEventListener('click', function (e) {
    var b = e.target.closest('[data-cat]'); if (!b) return;
    cat = parseInt(b.getAttribute('data-cat'), 10) || 0;
    cats.querySelectorAll('[data-cat]').forEach(function (x) {
      var on = x === b;
      x.setAttribute('aria-pressed', on ? 'true' : 'false');
      x.classList.toggle('bg-ink', on); x.classList.toggle('text-surface', on);
      x.classList.toggle('bg-surface', !on); x.classList.toggle('text-ink-2', !on);
    });
    load();
  });

  grid.addEventListener('click', function (e) {
    var b = e.target.closest('[data-pick]'); if (b) add(shown[+b.getAttribute('data-pick')]);
  });

  linesEl.addEventListener('click', function (e) {
    var rm = e.target.closest('[data-rm]'), st = e.target.closest('[data-step]');
    if (rm) { cart.splice(+rm.getAttribute('data-rm'), 1); renderCart(); renderGrid(); }
    if (st) {
      var l = cart[+st.getAttribute('data-i')];
      var q = Math.round((l.qty + (+st.getAttribute('data-step'))) * 10000) / 10000;
      if (q <= 0) cart.splice(+st.getAttribute('data-i'), 1); else l.qty = q;
      renderCart(); renderGrid();
    }
  });
  linesEl.addEventListener('input', function (e) {
    var t = e.target, i;
    if (t.hasAttribute('data-qty')) { i = +t.getAttribute('data-qty'); cart[i].qty = Math.max(0, parseFloat(t.value) || 0); totals(); }
    if (t.hasAttribute('data-price')) { i = +t.getAttribute('data-price'); cart[i].price = Math.max(0, K.parse(t.value)); totals(); }
    if (t.hasAttribute('data-disc')) { i = +t.getAttribute('data-disc'); cart[i].disc = Math.max(0, K.parse(t.value)); totals(); }
  });
  linesEl.addEventListener('change', function (e) {
    var t = e.target;
    if (t.hasAttribute('data-qty')) renderGrid();
    if (t.hasAttribute('data-uom')) {
      var l = cart[+t.getAttribute('data-uom')], u = (l.p.uoms || []).filter(function (x) { return String(x.id) === t.value; })[0];
      l.uom = t.value; l.factor = u ? u.factor : 1; l.price = K.mulQty(l.p.price, l.factor); renderCart();
    }
  });

  if ($('order-discount')) $('order-discount').addEventListener('input', totals);
  var credit = $('pay-credit');
  if (credit) credit.addEventListener('change', function () { $('credit-due').hidden = !credit.checked; });
  var custSel = $('customer-id'), custName = $('customer-name');
  function custSummary() {
    var t = (custName && custName.value.trim()) || (custSel && custSel.value ? custSel.options[custSel.selectedIndex].text : '');
    $('cust-summary').textContent = t || 'Add customer';
  }
  [custSel, custName, $('customer-phone')].forEach(function (el) { if (el) { el.addEventListener('change', custSummary); el.addEventListener('input', custSummary); } });

  var locSel = $('sale-location');
  if (locSel) locSel.addEventListener('change', function () {
    load();
    if (!cart.length) return;
    get(cfg.search.replace('ajax=search', 'ajax=items') + '&ids=' + cart.map(function (l) { return l.p.id; }).join(',') + '&loc=' + encodeURIComponent(loc()))
      .then(function (r) { (r.items || []).forEach(function (p) { var l = inCart(p.id); if (l) l.p.qty = p.qty; }); renderGrid(); });
  });

  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-cart-open]')) openCart(true);
    if (e.target.closest('[data-cart-close]')) openCart(false);
  });

  form.addEventListener('submit', function (e) {
    var bad = cart.filter(function (l) { return !(l.qty > 0); })[0];
    if (!cart.length || bad) { e.preventDefault(); toast(bad ? 'Each item needs a quantity above 0.' : 'Add at least one product.', 'warning'); return; }
    if (credit && credit.checked && custSel && !custSel.value) { e.preventDefault(); toast('Pick the account customer for a credit sale.', 'warning'); $('cart-customer').open = true; return; }
    var out = $('sale-lines-out'), html = '';
    cart.forEach(function (l, i) {
      var f = function (k, v) { return '<input type="hidden" name="items[' + i + '][' + k + ']" value="' + esc(v) + '">'; };
      html += f('product_id', l.p.id) + f('quantity', qtyText(l.qty)) + f('unit_price', K.input(l.price)) + (cfg.tax ? f('discount', K.input(l.disc)) : '') + (l.uom ? f('uom_id', l.uom) : '');
    });
    out.innerHTML = html;
  });

  totals();
  load();
})();
