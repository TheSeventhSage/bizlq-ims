# Wave A tests (tester run)

- Code: branch `revamp/wave-a`, commit `b972981`, in an isolated worktree (`_review/wa-qa`).
- Database: only `ims_waqa_test`. Test server: port 8202. The dev database fingerprint was identical after both full runs.
- Desired result: REVAMP-PLAN 3.5, 3.6, 3.8, the Wave A rows of section 5, and RV-01, RV-20, F-043, F-044, F-045, F-047, F-048.
- Author's claims: REVAMP-LOG "Wave A".
- Everything below was re-run by me. Tools: `run_all.php --plan` (twice), my own HTTP role matrix over every page and form action in `PageGuard::MAP`, headless Chrome scripts for the menu, sign-in forms and sign-out, smoke.js and csp_check.js, and a before-and-after migration test that runs the old code (72b0e8e) and the new code against the same data.

## Ranked summary

| Rank | Finding | Severity |
|---|---|---|
| 1 | WA-T01 Old page checks still run after the page map, so approved defaults are not what users get (Manager refused Tax Classes, Cashier refused Customers and Cash-up, and any role holding only new abilities is refused on 5 pages) | S2 |
| 2 | WA-T02 F-045 is not closed: `customer_lookup.php` never runs the guard; an Accountant gets a customer's name by phone | S2 |
| 3 | WA-T03 Refusals on old pages are not audited on a small-shop plan | S2 |
| 4 | WA-T04 Discount, price override and below-cost limits are not enforced; a Cashier gave 90% off and sold below cost. The log says over-limit discounts are refused. | S2 |
| 5 | WA-T05 Migration 037a does not carry `sales.record` to `orders.manage`; custom roles lose the Orders page they had | S3 |
| 6 | WA-T06 Legacy `tenant_admin` users are not given the Owner role (plan 3.5; promised in the Phase 2 log) | S3 |
| 7 | WA-T07 The menu shows a link that answers 403 (custom role, Stock Intake) | S3 |
| 8 | WA-T08 The Settings page has no link anywhere in the app | S3 |
| 9 | WA-T09 Role editor: no copy, built-in roles cannot be edited, no way to set limits | S3 |
| 10 | WA-T10 `prices.manage` is never checked; price changes need `products.manage` | S3 |
| 11 | WA-T11 Settings errors say "(kobo)" and quote the maximum in kobo on a naira field | S3 |
| 12 | WA-T12 Settings covers 2 keys; old pages write only the old column, so `tenant_settings` goes stale | S3 |
| 13 | WA-T13 TESTING.md is out of date | S4 |
| 14 | WA-T14 Implication map has four rules not in plan 3.5 (undocumented) | S4 |
| 15 | WA-T15 Cashier of an expired business sees "no permission" instead of a plan message (by reading) | S4 |
| 16 | WA-T16 `invoice_print.php` without a valid id gives 500 (older defect, not Wave A) | S4 |

## Summary table

| Requirement | Expected | Actual | Verdict | Evidence |
|---|---|---|---|---|
| Full gate run, twice | 1592/1592 | 1592/1592 both runs, identical per gate; dev DB untouched | FLAWLESS | run1.txt, run2.txt (`ALL GREEN`) |
| Plan cases | 61 cases, 33 pass, 28 fail; OPS-04 and all RBA pass | 61, 33 pass, 28 fail, both runs identical. Against phase0.jsonl, 15 cases moved FAIL to PASS: OPS-04, RBA-01a, RBA-02a to 02h (9 cases), RBA-03, ACC-07 login and forgot password. No case moved the other way. RACE-02 only has a new title (changed in f5bf132), still FAIL. | FLAWLESS | waqa1.jsonl, waqa2.jsonl vs phase0.jsonl |
| 3.5 ability catalogue | Approved catalogue in `permissions`, `limits` column | 43 abilities with labels; `role_permissions.limits` added; old keys relabelled "Old names" | FLAWLESS | 037_abilities.sql; DB rows after migration |
| 3.5 default roles stored | Owner all; Manager all minus 5; Cashier 10; Accountant 8 | Role rows after 037a match plan 3.5 exactly; Manager limits 10% | FLAWLESS | `roles`/`role_permissions` dump after migrate |
| 3.5 what users really get (role matrix) | Each role can open what its abilities allow | 33 of 504 cells differ from plan: 28 refusals caused by old `Permission::require` calls left on pages, 2 allowed by an unguarded page, 3 allowed by extra implications | FLAWED | Role matrix below; WA-T01, WA-T02, WA-T14 |
| RV-01 page guard | Every old page and form action refused without the ability | True for 43 of 44 mapped pages; `customer_lookup.php` not guarded | FLAWED | WA-T02 |
| F-047 real 403 | 403 page, audited | 218 of 218 refusals were status 403 with the refusal page; 218 `permission.denied` rows with user, method, URL, IP | FLAWLESS | matrix.json, audit row sample |
| Refusals audited on a small shop | `permission.denied` row on every plan | 3 refusals, 0 rows (only app.log) | FLAWED | WA-T03 |
| F-043 | Cashier cannot use `upgrade_enterprise.php` | 403 for Manager, Cashier, Accountant, custom on GET and POST | FLAWLESS | matrix |
| F-044 | Only billing ability starts a payment | `upgrade.php`, `payments/initiate.php`, `callback.php` 403 for all but Owner | FLAWLESS | matrix |
| F-045 | `customer_lookup.php` needs `sales.record` or `crm.view` | Accountant got 200 with the customer's name | FLAWED | WA-T02 |
| F-048 array token | Clean refusal | `csrf_token[]=x` gives 403 "Invalid request token." on a signed-in page, the refusal message on login, forgot, reset and super-admin login, and 403 on `/settings`; no 500 | FLAWLESS | csrf.php output |
| RV-20 CSRF on 4 auth forms | Works in a browser; missing or wrong token refused | Chrome: login, forgot, reset, super-admin login all succeed. Missing, wrong, array token: no sign-in, no reset row, no password change, no super-admin session. Tampered token in Chrome: "This page has expired." Header token accepted. | FLAWLESS | auth.txt, csrf.php output |
| Menu shows only openable links | No link answers 403 | Owner 36, Manager 30, Cashier 8, Accountant 14 links: all 200. Custom role: Stock Intake link answers 403. Settings page not in the menu for anyone. | FLAWED | menu.txt; WA-T07, WA-T08 |
| Sign-out | Menu button signs out; CRM link shows the confirm page; only the button signs out | Menu button: signed out, lands on login. GET `logout.php`: "Sign out?", still signed in. CRM link: "Sign out of both apps?" with the agreed text, still signed in; button goes to the allowlisted return and signs out. POST with no, wrong or array token: still signed in. Unlisted return address is dropped. No native dialog. | FLAWLESS | auth.txt, logout.php output |
| Settings page | Owner saves; Cashier refused; invalid refused; flash; audit | Owner: save 303, flash "Settings saved.", both tables written, audit row with before, after, actor, IP. Manager and Cashier: 403 page, audited. Invalid `abc`, `-5`, `1e3`, 20 digits, over max, blank: 422, nothing saved. Unchanged save writes nothing. Small-shop Owner: saved and audited. | FLAWED (minor) | settings.php output; WA-T08, WA-T11, WA-T12 |
| Migration 037a: nobody loses access | No user loses an access they had | Legacy owner and Owner: no loss. Custom role with `sales.record` lost Orders (an explicit old check). All other losses are pages that had no check before (the RV-01 fix) or the approved defaults (Manager and billing). No gains. Legacy `tenant_admin` not moved to the Owner role. | FLAWED | before.json, after.json; WA-T05, WA-T06 |
| 3.8 events and outbox | Feed pointer in the same transaction; none on rollback; registry jobs | `bus` gate 6/6 and `integration` 88/88 on both runs. Not tested further by me. | FLAWLESS (gate evidence only) | run1.txt, run2.txt |
| Over-limit discount refused (owner decision) | Refused | Not enforced anywhere | FLAWED | WA-T04 |
| Deactivated user signed out on next click | Signed out | Next request 302 to login; session gone after reactivation | FLAWLESS | deact.php output |
| Browser sweep, Enterprise demo | No errors; CSP holds | smoke.js: no browser errors on 23 pages, plus `/settings`, the sign-out page and security. csp_check.js: CSP OK, 82 Alpine controls on 16 pages, in-app confirm dialog. | FLAWLESS | smoke and csp output |
| Docs accuracy | TESTING.md and the log match the code | Several statements wrong or stale | FLAWED | WA-T04, WA-T06, WA-T13 |

## Role matrix

How it was run: business "WAQA Enterprise" (Enterprise tier, Pro plan, Customers app on, daily mode, day open). Users: Owner (system Owner role), Legacy owner (`tenant_admin`, no role), Manager, Cashier, Accountant (system roles after 037a), and Custom ("Clerk": `products.view`, `stock.receive`, `stock.count`, `suppliers.manage`, `returns.create`, `customers.view`, `cash.count`, `orders.manage`, `tax.manage`). Each user signed in through the real login form. Every page in `PageGuard::MAP` was fetched, every `?action=` variant, and every POST action was submitted with a valid token (the "other actions" row uses an unknown action, which falls under `*`). "yes" means not refused (200, 302 or 303); "no" means a 403 refusal page. Bold cells differ from what plan 3.5 defaults give through the page map. The "plan" column uses only the implications written in plan 3.5.


Warning: Module "openssl" is already loaded in Unknown on line 0
| Page | Request | Ability (any) | Owner | Legacy owner | Manager | Cashier | Accountant | Custom |
|---|---|---|---|---|---|---|---|---|
| index.php | GET | none | yes | yes | yes | yes | yes | yes |
| products.php | GET | products.view | yes | yes | yes | yes | no | yes |
| products.php | POST other actions | products.manage | yes | yes | yes | no | no | no |
| categories.php | GET | products.view | yes | yes | yes | yes | no | yes |
| categories.php | POST other actions | products.manage | yes | yes | yes | no | no | no |
| product_units.php | GET | products.manage | yes | yes | yes | no | no | no |
| product_units.php | POST other actions | products.manage | yes | yes | yes | no | no | no |
| inventory.php | GET | stock.view | yes | yes | yes | yes | yes | **yes (plan: no)** |
| inventory.php | POST other actions | stock.adjust | yes | yes | yes | no | no | no |
| movements.php | GET | stock.view | yes | yes | yes | yes | yes | **yes (plan: no)** |
| stock_intake.php | GET | stock.receive | yes | yes | yes | no | no | **no (plan: yes)** |
| stock_intake.php | POST other actions | stock.receive | yes | yes | yes | no | no | **no (plan: yes)** |
| cycle_count.php | GET | stock.count | yes | yes | yes | no | no | yes |
| cycle_count.php | POST other actions | stock.count | yes | yes | yes | no | no | yes |
| batches.php | GET | stock.view | yes | yes | yes | **no (plan: yes)** | **no (plan: yes)** | no |
| batches.php | POST other actions | stock.receive | yes | yes | yes | no | no | **no (plan: yes)** |
| transfers.php | GET | transfers.manage | yes | yes | yes | no | no | no |
| transfers.php | POST other actions | transfers.manage | yes | yes | yes | no | no | no |
| locations.php | GET | locations.manage | yes | yes | yes | no | no | no |
| locations.php | POST other actions | locations.manage | yes | yes | yes | no | no | no |
| opening_stock.php | GET | day.open or day.close | yes | yes | yes | yes | no | no |
| opening_stock.php | POST other actions | day.open | yes | yes | yes | yes | no | no |
| closing_stock.php | GET | day.open or day.close | yes | yes | yes | yes | no | no |
| closing_stock.php | POST other actions | day.close | yes | yes | yes | yes | no | no |
| sales.php | GET | sales.record or sales.view_all | yes | yes | yes | yes | yes | no |
| sales.php | GET new | sales.record | yes | yes | yes | yes | no | no |
| sales.php | POST create_sale | sales.record | yes | yes | yes | yes | no | no |
| sales.php | POST save_note | sales.record | yes | yes | yes | yes | no | no |
| sales.php | POST void | sales.void | yes | yes | yes | no | no | no |
| sales.php | POST other actions | sales.record | yes | yes | yes | yes | no | no |
| returns.php | GET | returns.create or sales.view_all | yes | yes | yes | no | **no (plan: yes)** | **no (plan: yes)** |
| returns.php | GET new | returns.create | yes | yes | yes | no | no | **no (plan: yes)** |
| returns.php | POST other actions | returns.create | yes | yes | yes | no | no | **no (plan: yes)** |
| customer_lookup.php | GET | sales.record or crm.view | yes | yes | yes | yes | **yes (plan: no)** | **yes (plan: no)** |
| customers.php | GET | customers.view | yes | yes | yes | **no (plan: yes)** | yes | **no (plan: yes)** |
| customers.php | POST payment | payments.record | yes | yes | yes | no | yes | no |
| customers.php | POST create | customers.create | yes | yes | yes | **no (plan: yes)** | **yes (plan: no)** | no |
| customers.php | POST other actions | customers.manage | yes | yes | yes | no | yes | no |
| invoices.php | GET | customers.view or financials.view | yes | yes | yes | **no (plan: yes)** | yes | **no (plan: yes)** |
| invoices.php | POST other actions | payments.record | yes | yes | yes | no | yes | no |
| invoice_print.php | GET | customers.view or financials.view | yes | yes | yes | **no (plan: yes)** | yes | **no (plan: yes)** |
| invoice_print.php | POST other actions | customers.manage | yes | yes | yes | no | yes | no |
| expenses.php | GET | expenses.record or financials.view | yes | yes | yes | no | yes | no |
| expenses.php | POST create | expenses.record | yes | yes | yes | no | yes | no |
| expenses.php | POST other actions | expenses.manage | yes | yes | yes | no | yes | no |
| financial.php | GET | financials.view | yes | yes | yes | no | yes | no |
| reports.php | GET | financials.view | yes | yes | yes | no | yes | no |
| analytics.php | GET | financials.view | yes | yes | yes | no | yes | no |
| product_lifecycle.php | GET | financials.view | yes | yes | yes | no | yes | no |
| export.php | GET | financials.view | yes | yes | yes | no | yes | no |
| vat_report.php | GET | financials.view | yes | yes | yes | no | yes | no |
| cash_up.php | GET | cash.count or financials.view | yes | yes | yes | **no (plan: yes)** | yes | **no (plan: yes)** |
| cash_up.php | POST decide | cash.approve | yes | yes | yes | no | yes | no |
| cash_up.php | POST save_settings | settings.manage | yes | yes | no | no | no | no |
| cash_up.php | POST other actions | cash.count | yes | yes | yes | **no (plan: yes)** | yes | **no (plan: yes)** |
| suppliers.php | GET | suppliers.manage or purchasing.manage | yes | yes | yes | no | no | **no (plan: yes)** |
| suppliers.php | POST other actions | suppliers.manage | yes | yes | yes | no | no | **no (plan: yes)** |
| purchase_orders.php | GET | purchasing.manage | yes | yes | yes | no | no | no |
| purchase_orders.php | POST other actions | purchasing.manage | yes | yes | yes | no | no | no |
| reorder.php | GET | purchasing.manage | yes | yes | yes | no | no | no |
| reorder.php | POST other actions | purchasing.manage | yes | yes | yes | no | no | no |
| tax_classes.php | GET | tax.manage | yes | yes | **no (plan: yes)** | no | no | **no (plan: yes)** |
| tax_classes.php | POST other actions | tax.manage | yes | yes | **no (plan: yes)** | no | no | **no (plan: yes)** |
| orders.php | GET | orders.manage or orders.settings | yes | yes | yes | no | no | **no (plan: yes)** |
| orders.php | POST settings | orders.settings | yes | yes | yes | no | no | no |
| orders.php | POST other actions | orders.manage | yes | yes | yes | no | no | **no (plan: yes)** |
| customer_sync.php | GET | crm.manage | yes | yes | yes | no | no | no |
| customer_sync.php | POST other actions | crm.manage | yes | yes | yes | no | no | no |
| users.php | GET | users.manage | yes | yes | no | no | no | no |
| users.php | POST other actions | users.manage | yes | yes | no | no | no | no |
| roles.php | GET | users.manage | yes | yes | no | no | no | no |
| roles.php | POST other actions | users.manage | yes | yes | no | no | no | no |
| notifications.php | GET | settings.manage | yes | yes | no | no | no | no |
| notifications.php | POST other actions | settings.manage | yes | yes | no | no | no | no |
| audit_log.php | GET | audit.view | yes | yes | yes | no | no | no |
| api_tokens.php | GET | api.manage | yes | yes | no | no | no | no |
| api_tokens.php | POST other actions | api.manage | yes | yes | no | no | no | no |
| security.php | GET | none | yes | yes | yes | yes | yes | yes |
| upgrade.php | GET | billing.manage | yes | yes | no | no | no | no |
| upgrade_enterprise.php | GET | billing.manage | yes | yes | no | no | no | no |
| upgrade_enterprise.php | POST other actions | billing.manage | yes | yes | no | no | no | no |
| payments/initiate.php | GET | billing.manage | yes | yes | no | no | no | no |
| payments/initiate.php | POST other actions | billing.manage | yes | yes | no | no | no | no |
| payments/callback.php | GET | billing.manage | yes | yes | no | no | no | no |

Cell count: 84 requests x 6 users = 504 cells. Of the 33 cells that differ: 28 are refusals caused by old page checks (WA-T01), 2 are allowed because `customer_lookup.php` is not guarded (WA-T02), and 3 are allowed by implications the code adds beyond plan 3.5 (WA-T14). Owner and Legacy owner match the plan everywhere. The refusals in the Manager column for users, roles, notifications, API tokens, billing and `save_settings` match the approved defaults.

## Migration 037a test

- Built `ims_waqa_test` from migrations up to 036 with the old code (72b0e8e).
- Business "MIG Ent" (Enterprise): old system roles seeded by the old `RoleModel`, a legacy `tenant_admin`, and four custom roles holding old keys: "Stock and day" (`inventory.manage`, `day.manage`), "Seller plus" (`sales.record`, `financials.view`), "Back office" (`settings.manage`, `customers.manage`, `sales.void`, `purchasing.manage`, `locations.manage`), "Catalog" (`products.manage`, `expenses.manage`).
- Served the old code on 8202 and ran the same 84 requests for every user. A refusal was counted when a `permission.denied` audit row appeared (the old code answered refusals with a 302, F-047).
- Ran the new `migrate.php` (037, 037a), served the new code, ran the matrix again, compared.

Result after 037a:
- Custom roles got the expected new keys, for example "Stock and day" gained `stock.view`, `stock.adjust`, `stock.count`, `stock.receive`, `day.open`, `day.close`; "Back office" gained `returns.create`, `payments.record`, `suppliers.manage`, `transfers.manage`, `tax.manage`, `orders.settings`.
- Legacy owner: no change; still full access. Still `role = tenant_admin`, `role_id = NULL` (WA-T06).
- Losses that came from a page that had an explicit check before: only `orders.php` for roles holding `sales.record` ("Seller plus", and the system Cashier). See WA-T05.
- All other losses are on pages that had no check at all before (products, categories, stock, day, sales, expenses, financial pages for roles without those abilities). That is the RV-01 fix, intended.
- Manager lost billing pages: approved defaults (F-044).
- No user gained access.
- One caveat: the "Catalog" user's old session ended partway through the old run (its later rows were 302 with no audit row), so its later old-code rows are not reliable. The other seven users ran cleanly.

## Findings

### WA-T01 Old page checks still run after the page map, so users do not get the approved defaults (S2)
- Steps: role matrix above. Example: sign in as Manager, open `tax_classes.php`.
- Expected: plan 3.5 gives Manager `tax.manage`; `PageGuard::MAP` asks for `tax.manage`. Page opens.
- Actual: 403. `tax_classes.php` line 7 still calls `Permission::require('settings.manage')`. The old checks are an extra gate after `PageGuard`. Same pattern:
  - Cashier refused `customers.php` (has `customers.view`, `customers.create`; page still needs `customers.manage`), `invoices.php`, `invoice_print.php`, `cash_up.php` (has `cash.count`; page still needs `financials.view`), `batches.php` (has `stock.view`; page needs `inventory.manage`).
  - Accountant refused `returns.php` list (has `sales.view_all`; page needs `sales.void`) and `batches.php`.
  - A role holding only the new ability is refused: `stock.receive` on `stock_intake.php` and `batches.php` POST, `suppliers.manage` on `suppliers.php`, `returns.create` on `returns.php`, `orders.manage` on `orders.php`, `tax.manage` on `tax_classes.php`.
- Effect: 28 cells of the matrix. The page map, the menu and the role editor say one thing; the server does another. The old-name aliases only work one way (`can('inventory.manage')` passes with `stock.adjust`, not with `stock.receive`).
- Fix direction: remove the page-level `Permission::require` calls that `PageGuard` now covers, or make them ask for the same ability as the map.

### WA-T02 F-045 not closed: `customer_lookup.php` is not guarded (S2)
- Steps: sign in as Accountant (no `sales.record`, no `crm.view`); GET `/customer_lookup.php?phone=08031234567` for a business with a customer "Ada Secret" on that phone.
- Expected: 403 and an audit row (map: `sales.record` or `crm.view`).
- Actual: 200 `{"valid":true,"phone":"+2348031234567","found":true,"name":"Ada Secret",...,"enrich":true}`. The custom role also got 200.
- Cause: the page calls `Auth::check()` only, never `Auth::require()`, so `PageGuard::enforce()` never runs. The architecture gate only checks that the page is in the map.

### WA-T03 Refusals on old pages are not audited on a small-shop plan (S2)
- Steps: small-shop business (SMB tier) with a user on the Cashier role; GET `financial.php`, `expenses.php`, POST a product delete.
- Expected: plan 3.5 and F-047: a real 403 and an audit row; Platform row of section 5: audit "for every plan".
- Actual: three 403 refusal pages, but 0 `permission.denied` rows in `tenant_audit_log`; only app.log lines. `Permission::recordDenial` writes through `AuditModel::log`, which returns early when `Tier::feature('audit')` is off. Routed pages do audit on a small shop (the Settings refusal and save rows exist), so the two paths disagree.

### WA-T04 Discount, price override and below-cost limits not enforced; the log claims otherwise (S2)
- Steps: as Cashier (no `sales.discount`, no `sales.price_override`, no `sales.below_cost`), POST `sales.php` `create_sale` with a line discount of N40 and an order discount of N50 on a N100 item; then a sale at N1 for an item that costs N50.
- Expected: owner decision "over-limit discounts are refused"; plan 3.5 Cashier discount limit 0. REVAMP-LOG Wave A says "an over-limit discount is refused".
- Actual: both sales saved. Sale 135: gross N10, discount N90. Sale 136: gross N1, cost N50. No code reads `sales.discount`, `sales.price_override`, `sales.below_cost` or `Permission::limit()`.
- Note: section 5 schedules the enforcement (RV-12) for the Sales module in Wave D. The finding is that the log states it as done.

### WA-T05 037a drops Orders access for roles holding `sales.record` (S3)
- Steps: migration test above, user "Seller plus".
- Expected: plan 3.5 "nobody gains or loses access until their module moves"; the log: custom roles "keep everything they could do".
- Actual: before, `orders.php` (GET and POST) was allowed: the old page required `sales.record`. After, 403: the map needs `orders.manage` or `orders.settings`, and 037a maps `sales.record` only to `customers.view`, `customers.create`, `credit.sell`, `cash.count`. Also note that today's Cashiers confirm online orders and the approved Cashier default does not include `orders.manage`; worth confirming with the owner.

### WA-T06 Legacy `tenant_admin` users are not given the Owner role (S3)
- Steps: migration test; check `users` after 037a.
- Expected: plan 3.5 "Users still on the legacy `tenant_admin` row are given the Owner role first". The Phase 2 log says the 5 legacy users are "given the Owner role by the Identity migration".
- Actual: `m_legacy` still `role = tenant_admin`, `role_id = NULL`. 037a only creates the role rows. Access is unaffected because `Permission::isOwner()` still trusts `tenant_admin`, but the plan step and the log statement are not done.

### WA-T07 The menu shows a link that answers 403 (S3)
- Steps: headless Chrome, sign in as the custom role, read the sidebar, open each link.
- Expected: every link opens.
- Actual: "Stock Intake" is shown (the menu filter asks `PageGuard`: `stock.receive`) and answers 403 (the page still asks `inventory.manage`). Same root as WA-T01. The four system roles had no broken links.

### WA-T08 The Settings page has no link (S3)
- Steps: sign in as Owner, read the sidebar; grep views and pages for `/settings`.
- Expected: plan 3.6 one Settings page; Platform: nav registry.
- Actual: no menu item or other link to `/settings`; only its own form posts there. Owners can reach it only by typing the address.

### WA-T09 Role editor does not do what plan 3.5 says (S3)
- Expected: "The Owner can copy a role and edit any role except Owner"; "Discount and price-override limits set by the Owner".
- Actual: `roles.php` has create, update, delete only. `RoleModel::update` refuses every built-in role (Manager, Cashier, Accountant included). There is no copy action and no field for limits, so the 10% Manager limit cannot be changed.

### WA-T10 `prices.manage` is never checked (S3)
- Expected: plan 3.5 separates `products.manage` and `prices.manage` ("Change selling prices").
- Actual: `products.php` POST needs `products.manage` for every action, price change included. A role with `prices.manage` only cannot change a price; a role with `products.manage` but without `prices.manage` can.

### WA-T11 Settings error messages show kobo on a naira field (S3)
- Steps: as Owner, save the cash difference as `1000000001`.
- Expected: a naira message, since the field is typed in naira.
- Actual: "Cash difference that needs approval (kobo) must be at most 10000000000." The label keeps "(kobo)" in every error, and the maximum is quoted in kobo (it reads as N10 billion; the real limit is N100 million).

### WA-T12 Settings scope and bridge drift (S3)
- Expected: plan 3.6 moves `operating_mode`, `period_lock_date`, `cash_variance_threshold`, `require_2fa`, `orders_enabled`, `order_intro` and the notification switches, and writes both stores.
- Actual: 2 keys are declared (`require_2fa`, `cash_variance_threshold`). The log gives the reason ("only settings that something reads today"), but `operating_mode`, `period_lock_date`, `orders_enabled` are read today too. Old pages still write only the old column: after Owner saved N2,500.50 on `/settings` and then N77 on `cash_up.php`, `tenants` held 7700 and `tenant_settings` still held 250050. The Settings page shows N77.00 (it trusts the old column), so nothing is wrong today, but `tenant_settings` cannot be trusted when the columns are dropped in Phase 5 unless it is re-synced.

### WA-T13 TESTING.md out of date (S4)
- Gate table says `rbac` 18 checks (now 25) and `sso` 51 (now 54).
- `architecture`, `settings`, `bus` and `kernel` have no row in the gate table; the run list in section 2 omits `bus`.
- "22 self-cleaning suites" and "Run ALL 22 gates" no longer match `run_all.php` (28 integration-off suites).
- `_demo_tenant.php` prints port 8090 even when the server runs on another port.

### WA-T14 Implication map has rules not in plan 3.5 (S4)
- The code adds `stock.adjust`, `stock.count`, `stock.receive`, `transfers.manage` imply `stock.view`; `customers.manage` implies `customers.create`; `financials.view` implies `reports.view`; `credit.override` implies `credit.sell`. They look sensible, and the matrix shows their effect (3 cells), but plan 3.5 calls its list "one list, used by both apps". Add them to the plan or remove them.

### WA-T15 Cashier of an expired business sees "no permission" (S4, by reading)
- `Auth::require` sends every non-billing page to `upgrade.php` when the plan lapses, and `upgrade.php` needs `billing.manage`, so a Cashier gets the 403 "You do not have permission" page instead of a "the plan has expired, ask the owner" message.

### WA-T16 `invoice_print.php` without a valid id gives 500 (S4, older defect)
- GET `/invoice_print.php` as Owner: 500, "Call to undefined function renderView()" from `errors/404.php`, because the page does not load `view_helper.php`. Neither file changed in Wave A; recorded so it is not lost.

## Clean-up

Test server stopped, both review worktrees removed, `ims_waqa_test` dropped, scratch files left only in the session scratchpad. No commits.
