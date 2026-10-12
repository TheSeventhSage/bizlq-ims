// Drives the real sale builder in headless Chrome and checks the preview totals equal what the server records.
const puppeteer = require('puppeteer-core');
// BASE is where the app really lives; CFG is the BASE_URL in config.php (redirects use it).
const CFG = process.env.IMS_CONFIGURED_BASE || process.env.IMS_BASE || 'http://127.0.0.1:8090';
const BASE = process.env.IMS_BASE || 'http://127.0.0.1:8090';
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const [user, pass] = [process.argv[2], process.argv[3]];
const num = t => Number(String(t).replace(/[^0-9.\-−]/g, '').replace('−', '-'));

(async () => {
  const browser = await puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--no-sandbox'] });
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(String(e)));
  page.on('dialog', d => { errors.push('dialog: ' + d.message()); d.dismiss(); });
  await page.setRequestInterception(true);
  page.on('request', req => { const u = req.url(); u.startsWith(CFG) ? req.continue({ url: u.replace(CFG, BASE) }) : req.continue(); });
  const __first = await page.goto(BASE + '/login.php', { waitUntil: 'networkidle0' });
  if (!/_test$/.test(__first.headers()['x-ims-test-db'] || '')) { console.error('REFUSED: not a test server (no X-IMS-Test-DB header). Start php database/tests/serve.php and set IMS_BASE.'); await browser.close(); process.exit(3); }
  await page.type('input[name=username]', user); await page.type('input[name=password]', pass);
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('button[type=submit]')]);
  await page.goto(BASE + '/sales.php?action=new', { waitUntil: 'networkidle0' });

  const cases = [
    { name: 'three lines, line discount, fractional qty, order discount',
      lines: [['Alpha Tin', 7, 12.34], ['Delta Sachet', 2.5, 0], ['Bravo Pack', 3, 0]], order: 33.33 },
  ];
  let failed = 0;
  for (const c of cases) {
    await page.goto(BASE + '/sales.php?action=new', { waitUntil: 'networkidle0' });
    for (let i = 0; i < c.lines.length; i++) {
      await page.evaluate(() => addLine());
      const [pname, qty, disc] = c.lines[i];
      await page.evaluate((i, pname) => {
        const sel = document.querySelector(`[name="items[${i}][product_id]"]`);
        const opt = [...sel.options].find(o => o.text.startsWith(pname));
        sel.value = opt.value; sel.dispatchEvent(new Event('change', { bubbles: true }));
      }, i, pname);
      await page.type(`#qty-${i}`, String(qty));
      if (disc) { await page.$eval(`#disc-${i}`, el => el.value = ''); await page.type(`#disc-${i}`, String(disc)); }
    }
    await page.$eval('#order-discount', el => el.value = '');
    await page.type('#order-discount', String(c.order));
    const get = id => page.$eval('#' + id, el => el.textContent);
    const preview = {
      revenue: num(await get('total-revenue')), tax: num(await get('total-tax')), gross: num(await get('total-gross')),
      cogs: num(await get('total-cogs')), discount: Math.abs(num(await get('total-discount'))), profit: num(await get('total-profit')),
    };
    console.log('preview ', JSON.stringify(preview));

    await page.click('button[data-act="showPreview"]');
    await new Promise(r => setTimeout(r, 400));
    const visible = await page.$eval('#preview-modal', el => getComputedStyle(el).display !== 'none');
    if (visible) { await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('button[data-act="confirmSale"]')]); }
    // The save redirects to the sale list (or receipt); find the newest sale id and open its detail.
    const href = await page.evaluate(() => [...document.querySelectorAll('a[href*="action=view&id="]')].map(a => a.href)[0]);
    await page.goto(href.replace(CFG, BASE), { waitUntil: 'networkidle0' });
    const text = await page.evaluate(() => document.body.innerText);
    const grab = re => { const m = text.match(re); return m ? num(m[1]) : NaN; };
    const server = {
      discount: grab(/Discount given\s*[−-]?₦?\s*([\d,\.]+)/), tax: grab(/Tax\s*₦\s*([\d,\.]+)/), gross: grab(/Total charged\s*₦\s*([\d,\.]+)/),
    };
    const rows = text.match(/Net of tax\s*₦([\d,\.]+)\s*₦([\d,\.]+)\s*₦([\d,\.]+)/);
    if (rows) { server.revenue = num(rows[1]); server.cogs = num(rows[2]); server.profit = num(rows[3]); }
    console.log('recorded', JSON.stringify(server));
    for (const k of ['revenue', 'tax', 'gross', 'cogs', 'discount', 'profit']) {
      if (Math.abs((preview[k] ?? NaN) - (server[k] ?? NaN)) > 0.001) { failed++; console.log(`MISMATCH ${k}: preview ${preview[k]} vs server ${server[k]}`); }
    }
  }
  console.log(errors.length ? 'JS ERRORS: ' + errors.join(' | ') : 'no js errors');
  console.log(failed ? `FAILED (${failed} mismatches)` : 'PARITY OK: preview == recorded sale');
  await browser.close(); process.exit(failed || errors.length ? 1 : 0);
})().catch(e => { console.error('HARNESS ERROR', e); process.exit(2); });
