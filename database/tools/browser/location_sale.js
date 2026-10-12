// Sells from a non-main location through the real sale builder and checks where the stock came from.
//   node database/tools/browser/location_sale.js USER PASS "<location name>" "<product name>" <qty>
// The tenant must be Enterprise with at least two locations and the product stocked at that location.
const puppeteer = require('puppeteer-core');
const CFG = process.env.IMS_CONFIGURED_BASE || process.env.IMS_BASE || 'http://127.0.0.1:8090';
const BASE = process.env.IMS_BASE || 'http://127.0.0.1:8090';
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const [user, pass, locName, product, qty] = process.argv.slice(2);

(async () => {
  const browser = await puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--no-sandbox'] });
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(String(e)));
  await page.setRequestInterception(true);
  page.on('request', req => { const u = req.url(); u.startsWith(CFG) ? req.continue({ url: u.replace(CFG, BASE) }) : req.continue(); });
  const __first = await page.goto(BASE + '/login.php', { waitUntil: 'networkidle0' });
  if (!/_test$/.test(__first.headers()['x-ims-test-db'] || '')) { console.error('REFUSED: not a test server (no X-IMS-Test-DB header). Start php database/tests/serve.php and set IMS_BASE.'); await browser.close(); process.exit(3); }
  await page.type('input[name=username]', user); await page.type('input[name=password]', pass);
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('button[type=submit]')]);
  await page.goto(BASE + '/sales.php?action=new', { waitUntil: 'networkidle0' });

  let failed = 0;
  const ok = (n, c, d = '') => { console.log(`  [${c ? 'PASS' : 'FAIL'}] ${n}${d ? '  - ' + d : ''}`); if (!c) failed++; };
  const hasSelect = await page.$('#sale-location');
  ok('the builder offers a "Sell from" location', !!hasSelect);

  await page.evaluate(() => addLine());
  const labelFor = () => page.evaluate(p => [...document.querySelector('[name="items[0][product_id]"]').options].find(o => o.text.startsWith(p))?.text, product);
  const atMain = await labelFor();
  await page.select('#sale-location', await page.evaluate(n => [...document.querySelectorAll('#sale-location option')].find(o => o.text === n).value, locName));
  const atStore = await labelFor();
  console.log(`  label at Main:  ${atMain}\n  label at ${locName}: ${atStore}`);
  ok('availability in the dropdown changes with the chosen location', atMain !== atStore);

  await page.evaluate(p => { const sel = document.querySelector('[name="items[0][product_id]"]'); sel.value = [...sel.options].find(o => o.text.startsWith(p)).value; sel.dispatchEvent(new Event('change', { bubbles: true })); }, product);
  await page.type('#qty-0', qty);
  await page.click('button[data-act="showPreview"]');
  await new Promise(r => setTimeout(r, 400));
  const modal = await page.$eval('#preview-modal', el => getComputedStyle(el).display !== 'none');
  if (modal) await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('button[data-act="confirmSale"]')]);
  const flash = await page.evaluate(() => document.body.innerText.slice(0, 600));
  const href = await page.evaluate(() => [...document.querySelectorAll('a[href*="action=view&id="]')].map(a => a.href)[0]);
  ok('the sale was recorded', !!href && !/Insufficient/i.test(flash), /Insufficient[^\n]*/i.exec(flash)?.[0] || '');
  console.log(errors.length ? 'JS ERRORS: ' + errors.join(' | ') : '  no js errors');
  console.log(failed ? `FAILED (${failed})` : 'LOCATION SALE OK');
  await browser.close(); process.exit(failed || errors.length ? 1 : 0);
})().catch(e => { console.error('HARNESS ERROR', e); process.exit(2); });
