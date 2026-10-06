# Browser checks (optional, headless Chrome)

Real-browser checks the PHP suites cannot do: JavaScript errors, the Alpine UI and the sale
builder's client-side money math. They need `puppeteer-core` installed in a scratch folder (it is not a
dependency of this repo) and a local Chrome or Edge:

    mkdir %TEMP%\ims-browser && cd %TEMP%\ims-browser && npm i puppeteer-core
    set NODE_PATH=%CD%
ode_modules

    node database/tools/browser/smoke.js USER PASS [page.php ...]      # loads pages, reports console/JS/HTTP errors
    node database/tools/browser/sales_parity.js USER PASS               # preview totals must equal the recorded sale
    node database/tools/browser/csp_check.js USER PASS                  # strict CSP enforced, injections blocked, Alpine controls work
    node database/tools/browser/location_sale.js USER PASS "Store" "Product" 4   # sells from a non-main location through the UI

Environment: `IMS_BASE` (where the app is served, default `http://localhost/BIZLQ-mini/ims/public`),
`IMS_CONFIGURED_BASE` (the `BASE_URL` in config.php, default `http://localhost/ims/public`; redirects use it
and are mapped back), `CHROME_PATH`. Run against a local or staging database with a disposable tenant
(`sales_parity.js` records a real sale).
