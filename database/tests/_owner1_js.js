// Owner batch 1 browser logic in node, fake DOM.
'use strict';
const fs = require('fs'), vm = require('vm'), path = require('path');
const js = (f) => fs.readFileSync(path.join(__dirname, '../../public/assets/js', f), 'utf8');
const out = [];
const check = (name, ok, detail) => out.push({ name, ok: !!ok, detail: detail === undefined ? '' : String(detail) });
const tick = () => new Promise((r) => setImmediate(r));

class El {
  constructor(tag, attrs) {
    this.tagName = tag.toUpperCase(); this.attrs = Object.assign({}, attrs || {});
    this.value = this.attrs.value || ''; this.hidden = !!this.attrs.hidden; this.textContent = '';
    this.listeners = {}; this.children = []; this.disabled = false; this.focused = 0;
  }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  removeAttribute(k) { delete this.attrs[k]; }
  addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
  fire(t, extra) {
    const e = Object.assign({ type: t, defaultPrevented: false }, extra || {});
    e.preventDefault = () => { e.defaultPrevented = true; };
    (this.listeners[t] || []).forEach((f) => f(e));
    return e;
  }
  focus() { this.focused++; }
  select() {}
}

// Fetch that waits until the test answers it.
function fakeFetch() {
  const calls = [];
  const f = (url, opts) => new Promise((resolve, reject) => calls.push({ url, opts: opts || {}, resolve, reject }));
  f.calls = calls;
  f.json = (i, status, data) => calls[i].resolve({ ok: status < 400, status, json: () => data === undefined ? Promise.reject(new Error('html')) : Promise.resolve(data) });
  return f;
}

async function crmLookup() {
  const input = new El('input', { 'data-crm-lookup': '/customer_lookup.php', 'data-crm-name': 'customer-name', 'data-crm-label': 'crm-label' });
  const nameEl = new El('input'), labelEl = new El('span');
  let timers = [];
  const fetch = fakeFetch();
  const document = { querySelector: (s) => (s === '[data-crm-lookup]' ? input : null), getElementById: (id) => ({ 'customer-name': nameEl, 'crm-label': labelEl }[id] || null) };
  vm.runInNewContext(js('crm_lookup.js'), { document, fetch, setTimeout: (fn) => { timers.push(fn); return timers.length; }, clearTimeout: () => { timers = []; }, encodeURIComponent });
  const type = async (v) => { input.value = v; input.fire('input'); const t = timers; timers = []; t.forEach((fn) => fn()); await tick(); };
  const answer = async (i, data) => { fetch.json(i, 200, data); await tick(); await tick(); };
  const known = (n) => ({ valid: true, name: n, label: 'Returning customer', enrich: false });
  const unknown = { valid: true, name: '', label: 'New customer', enrich: false };

  await type('0803 111 1111'); await answer(0, known('Ada'));
  check('JS phone: a found customer fills the name', nameEl.value === 'Ada', nameEl.value);
  await type('08032222222'); await answer(1, unknown);
  check('JS phone: an unknown number clears a name the script filled', nameEl.value === '', nameEl.value);
  await type('0803111111');
  check('JS phone: back to a found number uses the cache', fetch.calls.length === 2);
  check('JS phone: an incomplete number clears a filled name', nameEl.value === '', nameEl.value);
  await type('08031111111');
  check('JS phone: the cached customer name comes back', nameEl.value === 'Ada', nameEl.value);
  await type('080311');
  nameEl.value = 'Bob';
  await type('08032222222');
  check('JS phone: a typed name is kept for an unknown number', nameEl.value === 'Bob', nameEl.value);
  await type('0803');
  check('JS phone: a typed name is kept for an incomplete number', nameEl.value === 'Bob', nameEl.value);
  await type('08031111111');
  check('JS phone: a found customer replaces a typed name', nameEl.value === 'Ada', nameEl.value);
  nameEl.value = 'Ada Obi';
  await type('08032222222');
  check('JS phone: a looked-up name, even edited, clears for a new unknown number', nameEl.value === '', nameEl.value);
  nameEl.value = '';
  await type('08033333333'); const slow = fetch.calls.length - 1;
  await type('08034444444'); const fast = fetch.calls.length - 1;
  await answer(fast, known('Chi'));
  await answer(slow, known('Old answer'));
  check('JS phone: a late answer for an older number is ignored', nameEl.value === 'Chi', nameEl.value);
  await type('08035555555'); await answer(fetch.calls.length - 1, { valid: false });
  check('JS phone: an invalid number clears a filled name', nameEl.value === '', nameEl.value);
  await type('08036666666'); const i6 = fetch.calls.length - 1;
  fetch.calls[i6].reject(new Error('offline')); await tick(); await tick();
  check('JS phone: a failed lookup leaves no stale name or error', nameEl.value === '' && labelEl.textContent === '', nameEl.value);
  await type('08037777777'); await answer(fetch.calls.length - 1, { valid: true, name: 'Ngozi', label: 'Returning', enrich: true });
  const ie = fetch.calls.length - 1;
  await answer(ie, { crm: { checked: true, found: true, name: 'Ngozi Okafor', tags: ['vip'] } });
  check('JS phone: the CRM answer upgrades the filled name and label', nameEl.value === 'Ngozi Okafor' && labelEl.textContent.includes('vip'), nameEl.value);
  await type('08038888888'); await answer(fetch.calls.length - 1, unknown);
  check('JS phone: a CRM-filled name clears for a new unknown number', nameEl.value === '', nameEl.value);
}

async function inventoryAdjust() {
  let reg = {}, init = null; const errors = [];
  const document = { addEventListener: (t, f) => { if (t === 'alpine:init') init = f; } };
  const fetch = fakeFetch();
  vm.runInNewContext(js('components.js'), { document, setTimeout, fetch, encodeURIComponent, window: { bizz: { error: (m) => errors.push(m) } }, Alpine: { data: (n, f) => { reg[n] = f; } } });
  init();
  const c = reg.inventoryAdjust();
  const locSel = { value: '' };
  c.$nextTick = (f) => f(); c.$refs = { adjQty: { select() {} } };
  c.$root = { querySelector: (s) => (s === 'select[name="location_id"]' ? locSel : null), getAttribute: () => '/inventory.php?ajax=onhand' };
  const reply = async (i, data, status) => { fetch.json(i, status || 200, data); await tick(); await tick(); await tick(); };
  c.openAdjust(7, 'Rice', '12.5');
  check('JS adjust: opens with the shown stock and Save off while loading', c.adjust.open && c.adjust.qty === '12.5' && c.adjust.loading && c.noChange());
  check('JS adjust: asks the server for this product at this place', fetch.calls[0].url === '/inventory.php?ajax=onhand&pid=7&loc=', fetch.calls[0].url);
  await reply(0, { ok: true, qty: '11' });
  check('JS adjust: live stock replaces the page figure', c.adjust.current === '11' && c.adjust.qty === '11' && !c.adjust.loading && c.noChange());
  c.adjust.qty = '10'; check('JS adjust: a lower count shows a removal', c.change() === -1 && c.changeText() === 'Removes 1' && !c.noChange(), c.change());
  c.adjust.qty = 15.25; check('JS adjust: a number from x-model works too', c.change() === 4.25 && c.changeText() === 'Adds 4.25', c.change());
  c.adjust.qty = ''; check('JS adjust: an empty box is no change', c.change() === 0 && c.noChange());
  c.adjust.current = '0.3'; c.adjust.qty = '0.1';
  check('JS adjust: decimals do not drift (0.1 - 0.3 = -0.2)', c.change() === -0.2, c.change());
  locSel.value = '5'; c.openAdjust(8, 'Oil', '9');
  check('JS adjust: the chosen branch goes in the request', fetch.calls[1].url.endsWith('pid=8&loc=5'), fetch.calls[1].url);
  await reply(1, { ok: false, error: 'No access to that location.' }, 422);
  check('JS adjust: a refusal is shown in the app, not a native dialog', errors[0] === 'No access to that location.' && !c.adjust.loading);
  c.openAdjust(9, 'Salt', '3'); const slow = 2;
  c.openAdjust(10, 'Sugar', '4'); const fast = 3;
  await reply(fast, { ok: true, qty: '4' }); await reply(slow, { ok: true, qty: '99' });
  check('JS adjust: a late answer for another product is ignored', c.adjust.id === 10 && c.adjust.current === '4', c.adjust.current);
  c.adjust.loc = '1'; c.loadStock(); const mainCall = fetch.calls.length - 1;
  c.adjust.loc = '2'; c.loadStock(); const brCall = fetch.calls.length - 1;
  await reply(brCall, { ok: true, qty: '2' }); await reply(mainCall, { ok: true, qty: '7' });
  check('JS adjust: a late answer for the previous branch is ignored', c.adjust.loc === '2' && c.adjust.current === '2', 'branch 2 shows ' + c.adjust.current);
}

async function categoryQuick() {
  const box = new El('div', { 'data-cat-quick': '/ims/public/categories', 'data-csrf': 'tok123' });
  const select = new El('select'); const row = new El('div', { hidden: true }); const input = new El('input');
  const btn = new El('button'); const err = new El('p', { hidden: true }); const form = new El('form');
  const newOpt = new El('option', { value: 'new' });
  select.value = ''; select.form = form; select.options = [new El('option', { value: '' }), new El('option', { value: '3' }), newOpt];
  select.querySelector = (s) => (s === 'option[value="new"]' ? newOpt : null);
  select.insertBefore = (o, ref) => { const i = select.options.indexOf(ref); select.options.splice(i < 0 ? select.options.length : i, 0, o); };
  row.querySelector = (s) => (s === 'input' ? input : s === '[data-cat-add]' ? btn : null);
  box.querySelector = (s) => ({ select, '[data-cat-new]': row, '[data-cat-error]': err }[s] || null);
  const fetch = fakeFetch();
  const document = { querySelector: (s) => (s === '[data-cat-quick]' ? box : null), addEventListener() {}, createElement: (t) => new El(t), getElementById: () => null };
  const window = {};
  vm.runInNewContext(js('ui.js'), { document, window, fetch, FormData, WeakSet, setTimeout });

  select.value = '3'; select.fire('change');
  select.value = 'new'; select.fire('change');
  check('JS category: choosing "+ Add" shows the name box', row.hidden === false && input.focused > 0);
  btn.fire('click');
  check('JS category: an empty name is refused without a request', fetch.calls.length === 0 && !err.hidden && err.textContent.includes('name'));
  check('JS category: submitting while "+ Add" is chosen is stopped', form.fire('submit').defaultPrevented);
  input.value = '  Snacks  '; btn.fire('click');
  const c0 = fetch.calls[0];
  check('JS category: posts name and token as JSON request', c0 && c0.url === '/ims/public/categories' && c0.opts.method === 'POST' && c0.opts.headers.Accept === 'application/json'
    && c0.opts.body.get('name') === 'Snacks' && c0.opts.body.get('csrf_token') === 'tok123' && btn.disabled);
  fetch.json(0, 422, { ok: false, error: 'Another category already uses that name.' }); await tick(); await tick();
  check('JS category: a server refusal is shown and the box stays', !err.hidden && err.textContent === 'Another category already uses that name.' && select.value === 'new' && !btn.disabled);
  input.value = 'Snacks 2'; btn.fire('click');
  fetch.json(1, 403); await tick(); await tick();
  check('JS category: a non-JSON refusal shows a plain message', !err.hidden && err.textContent.length > 10 && !/undefined|\{/.test(err.textContent), err.textContent);
  btn.fire('click'); fetch.calls[2].reject(new Error('offline')); await tick(); await tick(); await tick();
  check('JS category: no connection is said plainly and the button comes back', err.textContent.includes('No connection') && !btn.disabled);
  btn.fire('click');
  fetch.json(3, 200, { ok: true, id: 41, name: '<img src=x>' }); await tick(); await tick();
  const added = select.options[select.options.length - 2];
  check('JS category: the new category is added above "+ Add" and chosen', added.value === '41' && added.textContent === '<img src=x>' && select.value === '41' && row.hidden && err.hidden && input.value === '');
  check('JS category: submitting with the new category is allowed', !form.fire('submit').defaultPrevented);
  select.value = 'new'; select.fire('change'); input.fire('keydown', { key: 'Escape' });
  check('JS category: Escape goes back to the last real choice', select.value === '41' && row.hidden);
  select.value = 'new'; select.fire('change');
  input.value = 'Drinks'; const before = fetch.calls.length;
  input.fire('keydown', { key: 'Enter' }); input.fire('keydown', { key: 'Enter' });
  check('JS category: pressing Enter twice sends one request', fetch.calls.length - before === 1, (fetch.calls.length - before) + ' requests');
}

(async () => {
  try { await crmLookup(); } catch (e) { check('JS phone: harness ran', false, e.stack); }
  try { await inventoryAdjust(); } catch (e) { check('JS adjust: harness ran', false, e.stack); }
  try { await categoryQuick(); } catch (e) { check('JS category: harness ran', false, e.stack); }
  process.stdout.write(JSON.stringify(out));
})();
