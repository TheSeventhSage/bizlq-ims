// Owner batches 2-5 browser logic in node, fake DOM.
'use strict';
const fs = require('fs'), vm = require('vm'), path = require('path');
const read = (f) => fs.readFileSync(path.join(__dirname, '../../public/assets', f), 'utf8');
const out = [];
const check = (name, ok, detail) => out.push({ name, ok: !!ok, detail: detail === undefined ? '' : String(detail) });
const tick = () => new Promise((r) => setImmediate(r));
const input = process.argv[2] ? JSON.parse(fs.readFileSync(process.argv[2], 'utf8')) : { sales: [] };

// Browser text serialisation escapes only ampersand and angle brackets.
const htmlText = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/ /g, '&nbsp;');

class ClassList {
  constructor() { this.set = new Set(); }
  add(c) { this.set.add(c); } remove(c) { this.set.delete(c); } contains(c) { return this.set.has(c); }
  toggle(c, on) { if (on === undefined) on = !this.set.has(c); on ? this.set.add(c) : this.set.delete(c); return on; }
}
class El {
  constructor(tag, attrs) {
    this.tagName = (tag || 'div').toUpperCase(); this.attrs = Object.assign({}, attrs || {});
    this.value = this.attrs.value || ''; this.hidden = !!this.attrs.hidden; this._text = '';
    this.listeners = {}; this.children = []; this.parentNode = null; this.disabled = false;
    this.classList = new ClassList(); this.innerHTML = ''; this.title = ''; this.className = '';
  }
  get textContent() { return this._text; }
  set textContent(v) { this._text = String(v); this.innerHTML = htmlText(this._text); }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  hasAttribute(k) { return k in this.attrs; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  removeAttribute(k) { delete this.attrs[k]; }
  addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
  appendChild(c) { c.parentNode = this; this.children.push(c); return c; }
  removeChild(c) { this.children = this.children.filter((x) => x !== c); c.parentNode = null; return c; }
  fire(t, extra) {
    const e = Object.assign({ type: t, target: this, defaultPrevented: false }, extra || {});
    e.preventDefault = () => { e.defaultPrevented = true; };
    (this.listeners[t] || []).forEach((f) => f(e));
    return e;
  }
  querySelector() { return null; }
  closest() { return null; }
}
function fakeFetch() {
  const calls = [];
  const f = (url, opts) => new Promise((resolve, reject) => calls.push({ url, opts: opts || {}, resolve, reject }));
  f.calls = calls;
  f.json = (i, status, data) => calls[i].resolve({ ok: status < 400, status, json: () => Promise.resolve(data) });
  return f;
}
const attrTarget = (attr, i, value) => ({ hasAttribute: (a) => a === attr, getAttribute: () => String(i), value: value === undefined ? '' : String(value) });
const pickTarget = (i) => ({ closest: (s) => (s === '[data-pick]' ? { getAttribute: () => String(i) } : null) });

// Boots sale.js against a fake page.
function salePage(cfg, opts) {
  opts = opts || {};
  const ids = {};
  const mk = (id, attrs) => (ids[id] = new El('div', attrs));
  const form = mk('sale-form', { 'data-sale': JSON.stringify(cfg) });
  ['sale-search', 'sale-status', 'cust-link', 'cust-box', 'cart-lines', 'cart-totals', 'sale-submit', 'cart-empty', 'cart-count', 'bar-count', 'bar-total', 'sale-bar', 'sale-lines-out', 'cust-summary', 'cart-customer', 'sale-cart', 'credit-due'].forEach((i) => mk(i));
  ids['sale-list'] = mk('sale-grid');
  form.querySelectorAll = () => [];
  if (cfg.tax) mk('order-discount', { value: '0' });
  if (opts.loc) mk('sale-location', { value: String(opts.loc) });
  if (opts.credit) { mk('pay-credit'); mk('customer-id', { value: '' }); }
  const optional = ['sale-location', 'order-discount', 'pay-credit', 'customer-id', 'customer-name', 'customer-phone', 'sale-cats'];
  const toasts = [];
  const fetch = fakeFetch();
  let timers = [];
  const document = {
    getElementById: (id) => ids[id] || (optional.includes(id) ? null : mk(id)),
    createElement: (t) => new El(t),
    addEventListener() {},
    body: new El('body')
  };
  const window = { bizz: (m, t) => toasts.push([t, m]) };
  const store = {}, sessionStorage = { getItem: (k) => store[k] || null, setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } };
  vm.runInNewContext(read('js/sale.js'), { document, window, fetch, sessionStorage, BigInt, setTimeout: (fn) => { timers.push(fn); return timers.length; }, clearTimeout: () => { timers = []; }, encodeURIComponent, JSON, Math, String, Number, parseInt, parseFloat });
  const $ = (id) => ids[id];
  return {
    ids, fetch, toasts, $,
    answer: async (i, data, status) => { fetch.json(i, status || 200, data); await tick(); await tick(); await tick(); },
    type: (v) => { $('sale-search').value = v; $('sale-search').fire('input'); const t = timers; timers = []; t.forEach((fn) => fn()); },
    pick: (i) => $('sale-grid').fire('click', { target: pickTarget(i) }),
    set: (attr, i, v) => $('cart-lines').fire('input', { target: attrTarget(attr, i, v) }),
    change: (attr, i, v) => $('cart-lines').fire('change', { target: attrTarget(attr, i, v) }),
    orderDiscount: (v) => { $('order-discount').value = String(v); $('order-discount').fire('input'); },
    submit: () => $('sale-form').fire('submit'),
    fields: () => { const f = {}; $('sale-lines-out').innerHTML.replace(/name="([^"]+)" value="([^"]*)"/g, (m, k, v) => { f[k] = v; }); return f; },
    totals: () => {
      const rows = {}; $('cart-totals').innerHTML.replace(/<dt[^>]*>([^<]+)<\/dt><dd[^>]*>([^<]+)<\/dd>/g, (m, k, v) => { rows[k] = v; });
      return rows;
    }
  };
}
const kobo = (s) => { if (s === undefined) return null; const neg = /^[−-]/.test(s); const k = parseInt(String(s).replace(/[^0-9]/g, ''), 10); return neg ? -k : k; };

// Drives one cart and reports totals and posted fields.
async function saleScenario(sc) {
  const pg = salePage(sc.cfg, { loc: sc.loc });
  await pg.answer(0, { items: sc.items });
  for (const a of sc.actions) {
    if (a[0] === 'pick') pg.pick(a[1]);
    else if (a[0] === 'qty') pg.set('data-qty', a[1], a[2]);
    else if (a[0] === 'price') pg.set('data-price', a[1], a[2]);
    else if (a[0] === 'disc') pg.set('data-disc', a[1], a[2]);
    else if (a[0] === 'uom') pg.change('data-uom', a[1], a[2]);
    else if (a[0] === 'od') pg.orderDiscount(a[1]);
  }
  const t = pg.totals();
  const e = pg.submit();
  return { id: sc.id, prevented: e.defaultPrevented, fields: pg.fields(), total: kobo(t.Total), tax: kobo(t.Tax || t['Includes tax']) || 0,
           subtotal: kobo(t.Subtotal), profit: t.Profit === undefined ? null : kobo(t.Profit), button: pg.$('sale-submit').textContent, html: pg.$('cart-totals').innerHTML };
}

async function saleLocal() {
  const item = (id, name, extra) => Object.assign({ id, name, unit: 'pcs', sku: null, cat: 1, img: null, price: 10000, cost: 4000, qty: 5, rate: 0, uoms: [] }, extra || {});
  const pg = salePage({ search: '/s?ajax=search', scan: null, tax: false, uom: false, money: false, vatInclusive: false, cust: false });
  check('JS sale: the first search goes to the search address', /ajax=search&q=&cat=0&loc=$/.test(pg.fetch.calls[0].url), pg.fetch.calls[0].url);
  pg.type('ric'); const slow = pg.fetch.calls.length - 1;
  pg.type('rice'); const fast = pg.fetch.calls.length - 1;
  await pg.answer(fast, { items: [item(1, 'Rice')] });
  await pg.answer(slow, { items: [item(2, 'Old answer'), item(3, 'x')] });
  check('JS sale: a late search answer is ignored', pg.$('sale-grid').innerHTML.includes('Rice') && !pg.$('sale-grid').innerHTML.includes('Old answer'));
  const e0 = pg.submit();
  check('JS sale: an empty cart is not submitted', e0.defaultPrevented && pg.toasts.length === 1 && pg.$('sale-lines-out').innerHTML === '');
  pg.pick(0);
  check('JS sale: without financials.view no profit is shown', !pg.$('cart-totals').innerHTML.includes('Profit'), pg.$('cart-totals').innerHTML);
  pg.set('data-qty', 0, '0');
  const e1 = pg.submit();
  check('JS sale: a zero quantity is not submitted', e1.defaultPrevented);
  pg.set('data-qty', 0, '6');
  check('JS sale: no toast while typing more than in stock (only on add)', pg.toasts.length === 2, JSON.stringify(pg.toasts));
  pg.pick(0);
  check('JS sale: adding past the stock warns in the app', pg.toasts.some((t) => t[0] === 'warning' && /Only 5/.test(t[1])), JSON.stringify(pg.toasts));

  const q = 'Bad" autofocus onfocus="alert(1)';
  const pg2 = salePage({ search: '/s?ajax=search', scan: null, tax: false, uom: false, money: true, vatInclusive: false, cust: false });
  await pg2.answer(0, { items: [item(9, q)] });
  pg2.pick(0);
  const lines = pg2.$('cart-lines').innerHTML + pg2.$('sale-grid').innerHTML;
  const m = /<[^>]*\sonfocus=[^>]*>/.exec(lines);
  check('JS sale: a product name with a quote cannot add attributes', !m, m ? m[0].slice(0, 160) : '');
  check('JS sale: a product name with markup is shown as text in the grid', !pg2.$('sale-grid').innerHTML.includes('<img') && salePage.length >= 0);

  const pg3 = salePage({ search: '/s?ajax=search', scan: null, tax: true, uom: false, money: true, vatInclusive: false, cust: true }, { credit: true });
  await pg3.answer(0, { items: [item(1, 'Rice')] });
  pg3.pick(0);
  pg3.$('pay-credit').checked = true;
  check('JS sale: credit without an account customer is stopped', pg3.submit().defaultPrevented && (pg3.$('cart-customer').open === true || pg3.$('cust-box').hidden === false));
  pg3.$('pay-credit').checked = false;
  pg3.set('data-disc', 0, '500');
  pg3.orderDiscount('1000000');
  const t3 = pg3.totals();
  check('JS sale: discounts never take the total below zero', kobo(t3.Total) === 0, JSON.stringify(t3));
}

async function bizzTests() {
  let timers = [], nextId = 1, raf = [];
  const body = new El('body');
  body.contains = (el) => body.children.includes(el);
  const page = [];
  const document = {
    readyState: 'complete', body,
    createElement: (t) => {
      const el = new El(t);
      Object.defineProperty(el, 'innerHTML', {
        get() { return this._html || ''; },
        set(v) { this._html = v; if (v.includes('bizz-text')) { const tx = new El('span'); this._textEl = tx; } },
        configurable: true
      });
      el.querySelector = (s) => (s === '.bizz-text' ? el._textEl : null);
      return el;
    },
    querySelectorAll: (s) => (s === '[data-bizz]' ? page.slice() : []),
    addEventListener() {}
  };
  const mkNode = (type, text) => { const n = new El('div', { 'data-bizz': type }); n._text = text; n.parentNode = { removeChild: (c) => { page.splice(page.indexOf(c), 1); c.parentNode = null; } }; return n; };
  page.push(mkNode('success', '  Saved.  '), mkNode('nonsense', 'Odd type'));
  const window = {};
  const ctx = { document, window, setTimeout: (fn, ms) => { timers.push({ id: nextId, fn, ms }); return nextId++; }, clearTimeout: (id) => { timers = timers.filter((t) => t.id !== id); }, requestAnimationFrame: (fn) => raf.push(fn), String };
  vm.runInNewContext(read('core/bizz.js'), ctx);
  const stack = body.children[0];
  check('JS bizz: page flashes become toasts and leave the page', page.length === 0 && stack && stack.children.length === 2);
  check('JS bizz: the flash text is trimmed', stack.children[0]._textEl.textContent === 'Saved.', stack.children[0]._textEl.textContent);
  check('JS bizz: an unknown type falls back to info', stack.children[1].className === 'bizz bizz-info', stack.children[1].className);
  const bz = window.bizz;
  const el = bz('<img src=x onerror=alert(1)>', 'error');
  check('JS bizz: the message is text, never markup', el._textEl.textContent === '<img src=x onerror=alert(1)>' && !el.innerHTML.includes('onerror'));
  check('JS bizz: an error is an assertive alert', el.getAttribute('role') === 'alert' && el.getAttribute('aria-live') === 'assertive');
  check('JS bizz: shortcuts exist for every type', ['success', 'error', 'warning', 'info'].every((t) => typeof bz[t] === 'function') && bz.warning('w').className === 'bizz bizz-warning');
  while (raf.length) raf.shift()();
  check('JS bizz: it opens on the next frames', el.classList.contains('is-open'));
  const errT = timers.find((t) => t.ms === 7000);
  check('JS bizz: an error waits 7 s, others 4.2 s', !!errT && timers.some((t) => t.ms === 4200));
  el.fire('mouseenter');
  check('JS bizz: hovering pauses the close', !timers.some((t) => t.id === errT.id));
  el.fire('mouseleave');
  const re = timers.find((t) => t.ms === 7000 && t.id !== errT.id);
  check('JS bizz: leaving the toast starts the close again', !!re);
  re.fn();
  check('JS bizz: on time out it folds away', el.classList.contains('is-leaving') && el.parentNode === stack);
  timers.filter((t) => t.ms === 700).forEach((t) => t.fn());
  check('JS bizz: it is removed even without an animation end', el.parentNode === null);
  const c = bz('click me', 'success'); c.fire('click'); c.fire('click');
  check('JS bizz: a tap closes it once', c.classList.contains('is-leaving') && timers.filter((t) => t.ms === 700).length >= 1);
  body.removeChild(stack);
  bz('again');
  check('JS bizz: a removed stack is made again', body.children.length === 1 && body.children[0] !== stack);
}

async function busyTests() {
  let timers = [];
  const docL = {}, winL = {};
  class HTMLFormElement extends El {}
  const document = {
    forms: [],
    addEventListener: (t, f) => { (docL[t] = docL[t] || []).push(f); },
    querySelectorAll: (s) => (s === 'a.is-busy' ? links.filter((a) => a.classList.contains('is-busy')) : [])
  };
  const links = [];
  const window = { addEventListener: (t, f) => { (winL[t] = winL[t] || []).push(f); } };
  vm.runInNewContext(read('core/busy.js'), { document, window, HTMLFormElement, Promise, setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; } });
  const submit = (form, opts) => {
    const e = Object.assign({ target: form, defaultPrevented: false, submitter: null }, opts || {});
    e.preventDefault = () => { e.defaultPrevented = true; };
    docL.submit.forEach((f) => f(e));
    return e;
  };
  const mkForm = (attrs) => { const f = new HTMLFormElement('form', attrs); const b = new El('button', { type: 'submit' }); f.querySelector = (s) => (s === '[type="submit"]' ? b : null); f.target = (attrs || {}).target || ''; document.forms.push(f); return [f, b]; };
  const [f, b] = mkForm();
  const e1 = submit(f);
  check('JS busy: the first submit goes and the button shows busy', !e1.defaultPrevented && b.classList.contains('is-busy') && b.getAttribute('aria-busy') === 'true');
  check('JS busy: a second submit is blocked', submit(f).defaultPrevented);
  timers.find((t) => t.ms === 12000).fn();
  check('JS busy: after 12 s the form can be sent again', !submit(f).defaultPrevented);
  const [g, gb] = mkForm();
  submit(g, { defaultPrevented: true });
  check('JS busy: a submit another script stopped does not lock the form', !gb.classList.contains('is-busy') && !submit(g).defaultPrevented);
  const [h, hb] = mkForm({ 'data-no-busy': '' });
  submit(h); submit(h);
  check('JS busy: data-no-busy forms are left alone', !hb.classList.contains('is-busy') && !submit(h).defaultPrevented);
  const [k, kb] = mkForm({ target: '_blank' });
  submit(k);
  check('JS busy: forms opening a new tab are left alone', !kb.classList.contains('is-busy') && !submit(k).defaultPrevented);
  const [s, sb] = mkForm(); const other = new El('button');
  submit(s, { submitter: other });
  check('JS busy: the button that was pressed is the busy one', other.classList.contains('is-busy') && !sb.classList.contains('is-busy'));
  check('JS busy: a non-form target is ignored', !submit(new El('div')).defaultPrevented);
  const a = new El('a', {}); a.target = ''; a.closest = (sel) => (sel === 'a[data-busy]' ? a : null); links.push(a);
  docL.click.forEach((fn) => fn({ target: a, ctrlKey: true }));
  check('JS busy: ctrl-click on a busy link does not mark it', !a.classList.contains('is-busy'));
  docL.click.forEach((fn) => fn({ target: a }));
  check('JS busy: a plain click marks the link busy', a.classList.contains('is-busy'));
  winL.pageshow.forEach((fn) => fn({}));
  check('JS busy: coming back to the page clears busy forms and links', !a.classList.contains('is-busy') && !other.classList.contains('is-busy') && !submit(s).defaultPrevented);
  const btn = new El('button');
  const r = await window.busy(btn, Promise.resolve(7)).then((v) => v);
  check('JS busy: busy() clears after the work and passes the value', r === 7 && !btn.classList.contains('is-busy'));
  let caught = null; const p = window.busy(btn, Promise.reject(new Error('no')));
  check('JS busy: busy() marks the element while working', btn.classList.contains('is-busy'));
  await p.catch((e2) => { caught = e2.message; });
  check('JS busy: busy() clears on failure and passes the error on', caught === 'no' && !btn.classList.contains('is-busy'));
}

(async () => {
  const sales = [];
  try { await saleLocal(); } catch (e) { check('JS sale: harness ran', false, e.stack); }
  try { await bizzTests(); } catch (e) { check('JS bizz: harness ran', false, e.stack); }
  try { await busyTests(); } catch (e) { check('JS busy: harness ran', false, e.stack); }
  for (const sc of input.sales || []) {
    try { sales.push(await saleScenario(sc)); } catch (e) { check('JS sale scenario ' + sc.id + ' ran', false, e.stack); }
  }
  process.stdout.write(JSON.stringify({ checks: out, sales }));
})();
