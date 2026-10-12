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

Run them only against the test server: `php database/tests/serve.php` (port 8090, database `ims_test`), then
`php database/tests/_demo_tenant.php create` for the `demo` / `demopass123` login. Every tool refuses to run unless the
server answers with an `X-IMS-Test-DB` header naming a `_test` database, so the Apache dev host cannot be driven.

Environment: `IMS_BASE` (default `http://127.0.0.1:8090`), `IMS_CONFIGURED_BASE` (redirect base to map back, defaults
to `IMS_BASE`), `CHROME_PATH`.
