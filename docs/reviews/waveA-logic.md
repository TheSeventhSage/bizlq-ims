# Wave A logic review (commit b972981)

**Verdict: SOUND CORE, NOT READY TO CLOSE.** The guard, migrations, CSRF and sign-out work and were brute-tested. Two claims do not hold, though. First, the guard does not stop a Cashier seeing cost and profit. Second, the old page-level checks override the approved roles on 9 pages. Findings 1 to 6 should be fixed or decided before Wave A is closed.

Method: own worktree `_review/wa-logic` at b972981 and a second one at f330254 (the code before Wave A), one test database `ims_walogic_test`, and test servers on ports 8201 (new), 8291 (old) and 8292 (new, integration on). Baseline `run_all.php`: **1592 of 1592, dev database fingerprint identical**. I created one Enterprise business (#84) with these users: a legacy `tenant_admin`, the 4 system roles, the 3 old system role key sets as custom roles, and 17 custom roles that each hold one old key. The crawler (`scratchpad/crawl.php`) signed in as each of the 25 users and sent 62 GETs. It also sent 50 POSTs per user with a bad token. A guard refusal returns 403 "You do not have permission"; a pass reaches the page's own token check. The crawl ran on the old code, then again on the new code after migration 037a, and I compared the two results.

## Findings (most severe first)

### 1. A Cashier still sees cost, profit and stock value. Hiding them on the dashboard alone changes nothing (high)
- **What:** `index.php` now hides the profit KPIs and the profit chart. But these pages, which a Cashier can open (they need `products.view`, `stock.view` or `sales.record`), still show the same figures:
  - `products.php`: Cost and Margin columns (lines 247, 272, 274); `?export=csv` exports cost and margin (lines 86-87).
  - `inventory.php`: "Total inventory value" (line 231), a value per product, `?export=csv` with cost and inventory value (lines 33-36), and the product view with unit cost and total spent (lines 170, 189).
  - `sales.php`: the list has a gross profit column (line 937). The new-sale page puts `cost_price` for every product into the page source (line 319) and shows live gross profit (lines 273, 576). The sale view shows profit per line (lines 698, 707). `?ajax=product` returns `cost_price` as JSON (line 20).
- **Evidence:** a crawl as `rv_cashier` on the new code: `GET products.php: OK[cost,margin,cost_price]`, `products.php?export=csv: OK[cost,margin]`, `inventory.php?export=csv: OK[cost,invval]`, `sales.php?ajax=product&pid=96: OK[cost_price]`, `sales.php?action=new: OK[GP,cost_price]`. The probe product costs 777.00 and that figure is in every one of these bodies. The dashboard is clean: `GET index.php: OK`.
- **Impact:** RV-01 and plan 3.5 ("anything that shows cost ... needs financials.view, on every page that shows it") are not met. Test RBA-03 passes only because it looks at the dashboard and nothing else.
- **Fix:** check `Permission::can('financials.view')` on these 4 pages now, in the bridge. Drop the cost and margin columns and CSV fields. Take `cost_price` out of the ajax answer and out of the embedded product JSON. Hide the gross profit cells and the live profit line. Add one plan case per page and per CSV. If this has to wait for Waves B and D, write that down and do not record RV-01 as closed for cost figures.

### 2. Old page-level checks contradict PageGuard::MAP and override the approved roles (high)
- **What:** `PageGuard` runs first and lets the user in. Then the page's own `Permission::require` with an old key refuses them. The two checks disagree on these pages:

| Page:line | Page requires | Map allows | Who is wrongly refused |
|---|---|---|---|
| tax_classes.php:7 | settings.manage | tax.manage | **Manager** (approved tax.manage) |
| orders.php:14 | `$canSet` = settings.manage | 'settings' => orders.settings | **Manager**: order-page settings post is silently ignored |
| customers.php:7 | customers.manage | GET customers.view, POST create => customers.create | **Cashier** (approved customers.view, customers.create) |
| cash_up.php:11 | financials.view | cash.count | **Cashier** (approved cash.count; plan says a Cashier counts their own drawer) |
| returns.php:7 | sales.void | GET returns.create or sales.view_all | **Accountant** (sales.view_all) |
| invoices.php:7, invoice_print.php:11 | customers.manage | customers.view or financials.view | a role with financials.view only |
| stock_intake.php:13, batches.php:12 | inventory.manage (= stock.adjust) | stock.receive / stock.view | a role with stock.receive |
| transfers.php:7 | locations.manage | transfers.manage | a role with transfers.manage |
| suppliers.php:7 | purchasing.manage | suppliers.manage | a role with suppliers.manage |

- **Evidence:** crawl, new code: `rv_manager GET tax_classes.php: DENY403`, `rv_cashier GET customers.php: DENY403`, `rv_cashier GET cash_up.php: DENY403`. `curl -b <cashier jar> http://127.0.0.1:8201/cash_up.php` returns 403. In the old-versus-new comparison the GAINED list is empty for every one of the 25 users. So none of the new grants in the map takes effect anywhere.
- **Impact:** the owner approved defaults that the code does not deliver. The map is not "one guard"; it is a second guard. Because the map is wider, the menu (`canOpen`) and the real access can also drift apart.
- **Fix:** on pages that are in the map, remove the page-level `Permission::require` (or replace it with the map's key). Keep only the in-page action checks that the map cannot express. Change `$canSet` in orders.php to `Permission::can('orders.settings')`. Add an architecture check: a mapped page may not call `Permission::require` with a key outside its map entry.

### 3. Staff of an expired business get "You do not have permission" in a loop (medium)
- **What:** gate 2 of `Auth::require` sends every user of an expired business to `upgrade.php`. The map then requires `billing.manage` for that page (PageGuard.php:47). Every non-Owner gets the 403 page. "Back to the dashboard" leads back to the paywall, and each visit writes a `permission.denied` row.
- **Evidence:** `UPDATE tenants SET plan_expires_at='2020-01-01' WHERE id=84` (test database). As rv_cashier and as rv_manager: `index 302 -> upgrade.php`, then `upgrade 403 "You do not have permission for this"`. Before Wave A they saw the upgrade page (crawl, old code: `rv_oldmanager GET upgrade.php: OK`).
- **Fix:** map `upgrade.php` GET to `[]`. On that page, show the pay button only with `billing.manage` and otherwise say "The plan has expired. Ask the business owner to renew."

### 4. Limits and the discount, price and below-cost abilities have no effect, and the log claims otherwise (medium)
- **What:** `Permission::limit()` is never called (`grep -rn "limit('" src public` finds no caller). `sales.discount`, `sales.price_override`, `sales.below_cost`, `sales.view_all` (except as a GET entry), `credit.sell`, `credit.override`, `prices.manage` and `day.reopen` are never checked. On routed pages, `ImsApp.php:56` builds `new Abilities($keys, [], $owner)` without limits, so `$ctx->limit()` always returns null. The log says: "an over-limit discount is refused ... Cashiers have no discount ability".
- **Evidence:** rv_cashier posted `create_sale` with `unit_price=1.00`, `discount=0.50` and `order_discount=0.20` for a product priced 999.00 and costing 777.00. Result: sale #108, revenue 30 kobo, gross profit -77670 kobo, status completed.
- **Impact:** RV-12 is still open, and the Wave A log overstates it. Wave D services will read `$ctx->limit()` as null and treat it as "no limit".
- **Fix:** correct the log (enforcement arrives with Sales, D2). Pass the role limits into `Abilities` in `ImsApp::context`. Decide what null means for a non-Owner who holds an ability with no limit row: it should be "0 / not allowed over list price", not unlimited. `Permission::limit()` also returns null for a non-Owner with `role_id` NULL.

### 5. The map entry for customer_lookup.php never runs (medium)
- **What:** `customer_lookup.php` checks only `Auth::check()` and never calls `Auth::require()`, so `PageGuard` never runs on it. The map entry (PageGuard.php:23, sales.record or crm.view) gives a false sense of cover. The architecture gate only looks at pages that call `Auth::require`.
- **Evidence:** on port 8292 (integration on), rv_accountant (no sales.record, no crm.view): `GET /customer_lookup.php?phone=08031234567` returns 200 `{"found":true,"name":"Rev Customer",...}`. A deactivated user whose session is still live is also not refused, because there is no `is_active` check.
- **Fix:** after `Auth::check()`, refuse with JSON 403 unless `PageGuard::needed(...)` passes, and check `is_active`. Extend the gate to every page that reads `$_SESSION['user_id']` or calls `Auth::check()` and returns business data.

### 6. Signing in after an idle timeout fails once with "This page has expired" (medium)
- **What:** `Auth::start()` (helpers.php:48-52) calls `logout()` and so `session_destroy()`. `CSRF::field()` then writes a token into a session that is no longer active, and that token is never saved. The first sign-in from that page always fails. The same applies to forgot password and reset password.
- **Evidence:** sign in, then set `last_activity|i:1000` in the session file. `GET /login.php` shows a token. The POST with correct credentials returns "This page has expired. Refresh it and try again." (200). A second try gives 302 to index.php.
- **Impact:** every user who returns to a stale tab, or uses a bookmark to `login.php`, is told the page expired. This is the most common real sign-in path.
- **Fix:** in `Auth::start()`, after `self::logout()`, start a fresh session (`session_start(); session_regenerate_id(true);`) so the token is saved. Add a regression test.

### 7. 037a: some old access disappears, and legacy Owners still have no Owner role (medium, needs an owner decision)
- **What:**
  - The log says custom roles "keep everything they could do". They cannot. Before Wave A most pages had no check at all, so every custom role could open products, inventory, sales, expenses and the financial pages. The tightening is intended (RV-01), but some of it falls outside each old key's own meaning. `sales.record` translates to customers.view, customers.create, credit.sell and cash.count. It does **not** translate to `products.view`, `stock.view` or `orders.manage`. So a custom "till" role loses the product and stock lists. It also loses `orders.php`, which before Wave A explicitly required `sales.record` (orders.php:10). The system Cashier also loses online orders (approved list, but no one was told).
  - Plan 3.5 and the Phase 2 log ("5 users ... Given the Owner role by the Identity migration") say legacy `tenant_admin` users get the Owner role. 037a has no `UPDATE users`. Evidence: `select count(*) from users where role='tenant_admin' and role_id is null` returns 2 in the test database after the migration.
- **Evidence:** `php cmp.php` (old crawl against new crawl): `rv_old_sales_record LOST: GET products.php, inventory.php, movements.php, orders.php, POST orders.php confirm/cancel`; `rv_oldcashier vs rv_cashier LOST: GET orders.php, POST orders.php confirm`.
- **Fix:** add `products.view` and `stock.view` to `sales.record` in `$oldToNew`. Ask the owner whether Cashiers keep `orders.manage`. Add `UPDATE users SET role_id = <Owner id> WHERE role = 'tenant_admin' AND role_id IS NULL` per business. Correct the log sentence.

### 8. Two settings saves at once write a wrong "before" value and can lose a change (low)
- **What:** `SettingsService::save` reads the current values outside the transaction and without a lock (SettingsService.php:28). It then compares and audits against that stale read.
- **Evidence:** process B commits 500 while it holds the row (`race.php B 500 3`). Process A saves 700 during B's sleep. The audit rows read: `B before:"B-before" after:500`, then `A before:0 after:700`. The true before value for A was 500. If A had submitted 0 (the stale value), it would have written nothing and still shown "Settings saved", leaving B's 500 in place.
- **Fix:** inside the transaction, `SELECT ... FROM tenants WHERE id = ? FOR UPDATE`, then re-read the current values and compute `$clean` there.

### 9. The Settings page cannot be found, and its errors name the wrong unit (low)
- No menu entry links to `/settings`. `grep -rn settings src/Views/layouts/main.php` finds none, so an Owner can reach the page only by typing its URL.
- The field label is shown as "(naira)", but error messages use the declared label "(kobo)" (SettingsRegistry.php:24): "Cash difference that needs approval (kobo) must be at least 0". Use the naira label in errors too, or declare the label without a unit.
- A typed "₦100" is refused, although `Form` strips ₦. This is minor and safe.

### 10. Event bus and feed outbox: correct inside a transaction, but nothing enforces it (low)
- No production code dispatches `SaleRecorded` or `CustomerSaved` yet. `SaleModel` and `CustomerModel` still call `FeedModel::record` directly. This is fine for Wave A, but the outbox is untested in real use.
- Outside a transaction `FeedRecorder` writes the pointer in autocommit and gives no warning. Evidence: `bus.php`: "outside a transaction: pointers +1". Fix: throw when `!Database::inTransaction()`.
- `onCustomer` records customers that have no phone. `CustomerModel.php:79,110` records only when the phone normalises. Evidence: "customer without phone: pointers +1". The two paths will diverge when Customers moves. Put the rule in one place.
- `Crm::tenantEnabled` caches per process. Kernel requests reset it, but long CLI runs (`run_jobs.php`) do not. Evidence: "after sync switched off in the same process: pointers +1". Flush it per business in the job loop.

### 11. Smaller points (low)
- `index.php:64` filters KPIs by their label text. Renaming a label would leak the figure again. Filter by a key instead.
- Refusals on old pages are audited only for Enterprise (`recordDenial` uses `AuditModel`), while routed pages audit for every plan (`ImsApp::denied`). Use `Platform\Audit` for both.
- `superadmin/logout.php` still signs out on a GET (unchanged; a forged sign-out is possible there).
- The CSRF token is not rotated at sign-in. `session_regenerate_id` keeps it, so the anonymous page's token stays valid after sign-in.
- `RoleModel::ensureSystemRoles` deletes and re-inserts grants in autocommit. During 037a a Manager can briefly have no grants. Wrap each role in a transaction.
- An Owner's `can()` returns true for an unknown key, so a typo in code passes for the Owner and fails for everyone else. Tests run as Owner do not see it. Consider asserting the key exists in development.
- A guard refusal on a JSON endpoint (`sales.php?ajax=`) returns the HTML 403 page.

## Confirmed correct
- **Test suite:** 1592 of 1592 on `ims_walogic_test`; dev database fingerprint unchanged.
- **System roles** equal plan 3.5 exactly. The Manager lacks only api.manage, billing.manage, day.reopen, settings.manage and users.manage, plus the two old names (SQL against role 64). Cashier and Accountant match key for key (RoleModel.php:345-352).
- **037 and 037a are idempotent.** The role_permissions hash for business 84 was identical after two more runs: `186 rows, d98c19f8...`. The runner sorts `037_` before `037a`.
- **No custom role gained access** in any of 112 probes. The legacy `tenant_admin` and the Owner role have identical access before and after.
- **PageGuard::needed:**
  - an array `action` falls back to `'*'` safely;
  - case variants are caught on Windows: `/FINANCIAL.PHP` and `/Users.php` give 403, because realpath normalises case;
  - a POST to a page with no post rule uses the GET rule;
  - every page that calls `Auth::require` is in the map (the gate). The one gap is finding 5.
- **Permission:**
  - implication chains expand (customers.manage implies create, which implies view);
  - an old key passes whether the role holds the old key or the new one;
  - unknown keys are false for non-Owners;
  - `flush` and the Reset hooks clear every cache.
- **Dashboard:** the Cashier view has no profit KPIs, no inventory value and no profit series in the page source.
- **CSRF:**
  - tokens on login, forgot, reset and super-admin login;
  - an array token is refused cleanly on old pages (403 "Invalid request token") and on super-admin login ("page has expired"); no 500 (F-048);
  - the `X-CSRF-Token` header is accepted;
  - with two tabs, the second submit after sign-in just redirects.
- **Sign-out:**
  - GET only shows the page;
  - a POST with no token or an array token signs nobody out;
  - the return address must match the allowlist exactly: `https://evil.example/`, `//evil.example`, an appended `&next=`, and CRLF are all refused and go to `login.php`;
  - the allowed return gives 303 to the Customers app, and when already signed out, 302 there;
  - with the integration off the return is ignored and the plain wording shows;
  - routed pages' `form-action 'self'` is compatible, because the cross-origin redirect only follows the confirm page, which is an old page without form-action.
- **Settings:**
  - money parsing: `1,000.50` gives 100050; ` 12 ` gives 1200; `-5`, `1e3`, `abc`, `12.345`, `1,00` and a 17-digit amount are refused with 422 and nothing written;
  - the new table and the old column are written in one transaction;
  - one audit row per change, with before, after and the user;
  - an unchanged value writes nothing;
  - the old column wins (`UPDATE tenants SET cash_variance_threshold=5000` shows 50.00 on the page).
- **Bus and jobs:** a committed transaction writes its pointers, a rolled-back one writes none, a business with sync off gets none, and the job registry fails cleanly on an unknown type (bus gate 6/6).

## Isolation note
My first old-code server was started on port 8202, which the QA reviewer's server (`wa-qa`, `ims_waqa_test`) was already using. A few signed-out requests reached their server before I noticed: one failed sign-in as `rv_cashier`, and bad-token POSTs that redirected to the sign-in page. They changed nothing but a rate-limit row. I stopped my process (PIDs 14224 and 16468) and moved to port 8291. Nothing touched `ims_db`.
