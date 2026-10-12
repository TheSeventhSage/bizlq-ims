// Proves the Content-Security-Policy is enforced in a real browser and that the UI still works under it.
//   node database/tools/browser/csp_check.js USER PASS
// 1. the CSP header has no unsafe-inline / unsafe-eval in script-src;
// 2. an injected inline script, an inline handler and an Alpine attribute gadget are all blocked
//    (eval itself cannot be probed from here: DevTools evaluation is exempt from the page policy);
// 3. every Alpine toggle/modal/dropdown on a set of pages can be clicked without a console error.
const puppeteer = require('puppeteer-core');
const CFG = process.env.IMS_CONFIGURED_BASE || process.env.IMS_BASE || 'http://127.0.0.1:8090';
const BASE = process.env.IMS_BASE || 'http://127.0.0.1:8090';
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const [user, pass] = [process.argv[2], process.argv[3]];

(async () => {
  const browser = await puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--no-sandbox'] });
  const page = await browser.newPage();
  const problems = []; let failed = 0;
  const ok = (name, cond, detail = '') => { console.log(`  [${cond ? 'PASS' : 'FAIL'}] ${name}${detail ? '  - ' + detail : ''}`); if (!cond) failed++; };
  let current = 'login';
  page.on('console', m => { if (['error', 'warning'].includes(m.type()) && !/favicon|Content Security Policy|Refused to/.test(m.text())) problems.push(`[${current}] ${m.type()}: ${m.text().slice(0, 160)}`); });
  page.on('pageerror', e => problems.push(`[${current}] pageerror: ${String(e).slice(0, 160)}`));
  const dialogs = [];
  page.on('dialog', d => { dialogs.push(d.message()); d.dismiss(); });
  await page.setRequestInterception(true);
  page.on('request', req => { const u = req.url(); u.startsWith(CFG) ? req.continue({ url: u.replace(CFG, BASE) }) : req.continue(); });

  const resp = await page.goto(BASE + '/login.php', { waitUntil: 'networkidle0' });
  const __first = resp;
  if (!/_test$/.test(__first.headers()['x-ims-test-db'] || '')) { console.error('REFUSED: not a test server (no X-IMS-Test-DB header). Start php database/tests/serve.php and set IMS_BASE.'); await browser.close(); process.exit(3); }
  const csp = resp.headers()['content-security-policy'] || '';
  console.log('\n== header ==\n  ' + csp);
  const script = (csp.match(/script-src([^;]*)/) || [, ''])[1];
  ok('CSP header is sent', csp.length > 0);
  ok("script-src has no 'unsafe-inline'", !/unsafe-inline/.test(script));
  ok("script-src has no 'unsafe-eval'", !/unsafe-eval/.test(script));
  ok('script-src has a nonce', /'nonce-[A-Za-z0-9_-]+'/.test(script));

  await page.type('input[name=username]', user); await page.type('input[name=password]', pass);
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('button[type=submit]')]);

  console.log('\n== injection is blocked ==');
  await page.goto(BASE + '/index.php', { waitUntil: 'networkidle0' });
  const violations = [];
  await page.exposeFunction('__report', v => violations.push(v));
  await page.evaluate(() => {
    document.addEventListener('securitypolicyviolation', e => window.__report(e.violatedDirective));
    const s = document.createElement('script'); s.textContent = 'window.__inline = 1'; document.body.appendChild(s);          // inline script, no nonce
    const b = document.createElement('button'); b.id = 'evil'; b.setAttribute('onclick', 'window.__handler = 1'); b.textContent = 'x'; document.body.appendChild(b); // inline handler
    const d = document.createElement('div'); d.setAttribute('x-data', ''); d.setAttribute('x-init', 'window.__alpine = 1'); document.body.appendChild(d);          // Alpine eval gadget
  });
  await page.click('#evil').catch(() => {});
  await new Promise(r => setTimeout(r, 500));
  const flags = await page.evaluate(() => ({ inline: window.__inline, handler: window.__handler, alpine: window.__alpine, ev: window.__eval, ev2: window.__eval2 }));
  ok('injected inline <script> did not run', flags.inline === undefined);
  ok('injected onclick handler did not run', flags.handler === undefined);
  ok('Alpine x-init gadget did not set a global', flags.alpine === undefined);
  ok('the browser reported CSP violations', violations.length >= 2, violations.join(','));

  problems.length = 0;   // the injection probe above makes Alpine log an error on purpose (it refused the gadget)
  console.log('\n== every Alpine control works under the policy ==');
  const pages = ['customers.php', 'suppliers.php', 'locations.php', 'roles.php', 'users.php', 'api_tokens.php', 'batches.php', 'cash_up.php',
                 'inventory.php', 'transfers.php', 'invoices.php', 'purchase_orders.php', 'returns.php', 'sales.php?action=new', 'stock_intake.php', 'index.php'];
  let clicks = 0;
  const tag = () => page.evaluate(() => { let n = 0; document.querySelectorAll('*').forEach(e => { if (e.hasAttribute('@click')) e.setAttribute('data-tc', n++); }); return n; });
  for (const p of pages) {
    current = p;
    const url = `${BASE}/${p}`;
    await page.goto(url, { waitUntil: 'networkidle0' });
    let count = await tag();
    for (let i = 0; i < count; i++) {
      try {
        const h = await page.$(`[data-tc="${i}"]`);
        if (!h) continue;
        const info = await h.evaluate(el => ((el.innerText || el.getAttribute('aria-label') || '') + ' ' + (el.getAttribute('@click') || '')).trim());
        if (/submit\(|confirm|yes|delete|record|save|remove/i.test(info)) continue;
        await h.evaluate(el => el.scrollIntoView({ block: 'center' }));
        await h.click();
        clicks++;
        await new Promise(r => setTimeout(r, 60));
        if (page.url().split('#')[0] !== url) { await page.goto(url, { waitUntil: 'networkidle0' }); count = await tag(); }
      } catch (e) {
        await page.goto(url, { waitUntil: 'networkidle0' }); count = await tag();
      }
    }
  }
  ok(`clicked ${clicks} Alpine controls across ${pages.length} pages with no console error`, problems.length === 0, problems.slice(0, 6).join(' | '));
  // Behaviour, not just absence of errors: a toggle must really show its panel, a modal must really open.
  const toggles = [
    ['customers.php',  'addOpen=!addOpen',     '[x-show="addOpen"]'],
    ['locations.php',  'addOpen=!addOpen',     '[x-show="addOpen"]'],
    ['cash_up.php',    'settingsOpen=!settingsOpen', '[x-show="settingsOpen"]'],
    ['purchase_orders.php', 'open=!open',      '[x-show="open"]'],
  ];
  for (const [pg, expr, panel] of toggles) {
    await page.goto(`${BASE}/${pg}`, { waitUntil: 'networkidle0' });
    const r = await page.evaluate((expr, panel) => {
      const btn = [...document.querySelectorAll('*')].find(e => e.getAttribute('@click') === expr);
      const el = btn && btn.closest('[x-data]') && btn.closest('[x-data]').querySelector(panel);   // the panel in the same component
      if (!btn || !el) return { missing: true };
      const before = getComputedStyle(el).display !== 'none';
      btn.click();
      return new Promise(res => setTimeout(() => res({ before, after: getComputedStyle(el).display !== 'none' }), 300));
    }, expr, panel);
    ok(`${pg}: the toggle shows its panel`, !r.missing && r.before === false && r.after === true, JSON.stringify(r));
  }
  await page.goto(`${BASE}/inventory.php`, { waitUntil: 'networkidle0' });
  const modal = await page.evaluate(() => {
    const btn = [...document.querySelectorAll('*')].find(e => (e.getAttribute('@click') || '').startsWith('openAdjust('));
    const el = document.querySelector('[x-show="adjust.open"]');
    if (!btn || !el) return { missing: true };
    const before = getComputedStyle(el).display !== 'none';
    btn.click();
    return new Promise(res => setTimeout(() => res({ before, after: getComputedStyle(el).display !== 'none', name: document.querySelector('[x-text="adjust.name"]')?.textContent }), 300));
  });
  ok('inventory.php: Adjust opens the modal and fills the product name', !modal.missing && modal.before === false && modal.after === true && !!modal.name, JSON.stringify(modal));
  // data-confirm opens the in-app dialog (never a native one); Cancel stops the submit.
  await page.goto(`${BASE}/index.php`, { waitUntil: 'networkidle0' });
  dialogs.length = 0;
  const conf = await page.evaluate(() => {
    const f = document.createElement('form'); f.setAttribute('data-confirm', 'Really?'); f.method = 'POST'; f.action = location.href;
    const b = document.createElement('button'); b.type = 'submit'; b.id = 'cf'; f.appendChild(b); document.body.appendChild(f);
    window.__marker = 1;
    b.click();
    return new Promise(res => setTimeout(() => {
      const box = document.querySelector('.ims-dlg');
      const msg = box ? box.querySelector('.ims-dlg-msg')?.textContent : null;
      const cancel = box ? [...box.querySelectorAll('.ims-dlg-btn')].find(x => !x.classList.contains('is-primary') && !x.classList.contains('is-danger')) : null;
      if (cancel) cancel.click();
      setTimeout(() => res({ shown: !!box, msg, stayed: window.__marker === 1, gone: !document.querySelector('.ims-dlg') }), 300);
    }, 300));
  });
  ok('data-confirm shows the in-app dialog, no native dialog, and Cancel stops the submit',
     conf.shown && conf.msg === 'Really?' && conf.stayed && conf.gone && dialogs.length === 0, JSON.stringify({ ...conf, native: dialogs }));
  const data = await page.evaluate(() => typeof window.Alpine);
  ok('Alpine (CSP build) is running', data === 'object');
  console.log(failed ? `\nFAILED (${failed})` : '\nCSP OK');
  await browser.close(); process.exit(failed ? 1 : 0);
})().catch(e => { console.error('HARNESS ERROR', e); process.exit(2); });
