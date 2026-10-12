// Headless Chrome smoke test. Usage: node smoke.js <user> <pass> [--csp-report]
const puppeteer = require('puppeteer-core');
// BASE is where the app really lives; CFG is the BASE_URL in config.php (redirects use it).
const CFG = process.env.IMS_CONFIGURED_BASE || process.env.IMS_BASE || 'http://127.0.0.1:8090';
const BASE = process.env.IMS_BASE || 'http://127.0.0.1:8090';
const [user, pass] = [process.argv[2], process.argv[3]];
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe';

(async () => {
  const browser = await puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--no-sandbox'] });
  const page = await browser.newPage();
  const problems = [];
  let current = '';
  page.on('console', m => { if (['error', 'warning'].includes(m.type()) && !/favicon/.test(m.text() + ((m.location() && m.location().url) || ''))) problems.push(`[${current}] console.${m.type()}: ${m.text().slice(0, 200)}`); });
  page.on('pageerror', e => problems.push(`[${current}] pageerror: ${String(e).slice(0, 200)}`));
  page.on('requestfailed', r => problems.push(`[${current}] requestfailed: ${r.url().slice(0, 100)}`));
  page.on('response', r => { if (r.status() >= 400 && !/favicon/.test(r.url())) problems.push(`[${current}] HTTP ${r.status()} ${r.url().slice(0, 100)}`); });

  // The app redirects to its configured BASE_URL (/ims/public); map that to the real path.
  await page.setRequestInterception(true);
  page.on('request', req => {
    const u = req.url();
    if (u.startsWith(CFG)) return req.continue({ url: u.replace(CFG, BASE) });
    req.continue();
  });

  current = 'login';
  const __first = await page.goto(BASE + '/login.php', { waitUntil: 'networkidle0' });
  if (!/_test$/.test(__first.headers()['x-ims-test-db'] || '')) { console.error('REFUSED: not a test server (no X-IMS-Test-DB header). Start php database/tests/serve.php and set IMS_BASE.'); await browser.close(); process.exit(3); }
  await page.type('input[name=username]', user);
  await page.type('input[name=password]', pass);
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('button[type=submit]')]);

  const pages = process.argv.slice(4).filter(a => !a.startsWith('--'));
  const list = pages.length ? pages : ['index.php', 'products.php', 'inventory.php', 'sales.php', 'sales.php?action=new', 'invoices.php', 'customers.php', 'returns.php', 'purchase_orders.php', 'cash_up.php', 'expenses.php', 'financial.php', 'analytics.php', 'reports.php?report=sales', 'vat_report.php', 'locations.php', 'users.php', 'roles.php', 'tax_classes.php', 'stock_intake.php', 'batches.php', 'closing_stock.php', 'opening_stock.php'];
  for (const p of list) {
    current = p;
    await page.goto(`${BASE}/${p}`, { waitUntil: 'networkidle0' });
    await new Promise(r => setTimeout(r, 300));
  }
  console.log(problems.length ? problems.join('\n') : 'NO BROWSER ERRORS on ' + list.length + ' pages');
  await browser.close();
  process.exit(problems.length ? 1 : 0);
})().catch(e => { console.error('HARNESS ERROR', e); process.exit(2); });
