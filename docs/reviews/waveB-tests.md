# Wave B: tests and findings (QA run)

Commit under test: `45854f3` (detached worktree `_review/wb-qa`). Database: `ims_wbq_test` only.
The run_all tripwire normally checksums `ims_db`. It was pointed at a database that does not exist (`IMS_GUARD_DB=ims_wbq_noguard`), so this run sent no query to `ims_db`.
Probe scripts (not committed) are in the session scratchpad: `wbqa/probe.php` (HTTP, 79 checks), `wbqa/unit.php` (pricing, unit factors, the live F-049 path), `wbqa/look.php` (CSP and nav).

## 1. Full suite, run twice

| Run | Result | Notes |
|---|---|---|
| 1 | 1667 of 1668, FAILED: kernel | `kernel_db_scenarios.php` 29/30. The runner shows only the last 15 lines, so the failing check name was cut off. Plan suites: money 8/15 fail, pay 1/4, race 0/5, rba 19/0, smb 5/4 (unchanged from the log). |
| 2 | 1668 of 1668, ALL GREEN | Same plan figures. |
| kernel_db alone x5 | 30/30 every time | **Flaky.** It is not a Wave B gate, but the suite is not reliably green. The likely cause is a timing-sensitive check (deadlock retry or lock-wait), since everything else is deterministic. |

Every Wave B gate passed in both runs: pricing 10/10, tax 17/17, locmod 16/16, catalog 31/31, uom_batch 39/39.

## 2. What was tested

| # | Area | Desired result | Actual result | Verdict | Proof |
|---|---|---|---|---|---|
| 1 | Status codes, Owner | 200 on /products, /new, /{id}/edit, /export, /categories, /tax-classes, /locations | all 200 | flawless | probe "status matrix Owner" |
| 2 | Manager | same as Owner | all 200 | flawless | probe |
| 3 | Cashier | list, export and categories 200; add, edit, tax and locations 403 | `[200,403,403,200,200,403,403]` | flawless | probe |
| 4 | Accountant (no products.view) | 403 on catalog pages (plan 3.5 role table) | all 403 | flawless | probe |
| 5 | Small-shop Owner | catalog 200; tax and locations 404 (feature off) | 200 / 404 | flawless | probe |
| 6 | Shell, CSP | rendered in the shell, one CSP header, no inline script without a nonce | `<aside` present, 1 CSP header, only 4 external `'self'` scripts, no `on*=` handlers | flawless | look.php: CSP `script-src 'self' 'nonce-…'`; scripts are chart, ui.js, components.js, alpine.csp |
| 7 | No native dialogs | no alert/confirm/prompt in new views or JS | none in the diff; deletes use `data-confirm` (ui.js in-app dialog) | flawless | `git diff 539163e~1..45854f3 \| grep alert\|confirm\|prompt(` is empty |
| 8 | Menu links | sidebar points at /products, /categories, /tax-classes, /locations; no old .php links | yes; Products is marked active | flawless | probe "menu *" |
| 9 | Menu per ability | "a user never sees a button they cannot use" (3.5) | Accountant sees Products and Categories and gets 403 on both | **flawed** | `src/Views/layouts/main.php:77-80` has no `Permission::can('products.view')` check |
| 10 | Other links to moved pages | updated to new paths | `transfers.php:46` still links `locations.php`; `vat_report.php:17` still links `tax_classes.php` (both work through the 301) | flawed (cosmetic) | grep |
| 11 | Cost hidden without financials.view | list, CSV and sort keep cost hidden | Cashier: no ₦350.00, no Margin, CSV header has no cost; `sort=cost` falls back to name | flawless | probe "cost visibility" |
| 12 | Cost and price editing, custom role (products.manage only) | no cost field, price readonly, cost kept, first price allowed | as desired; a posted cost_price is ignored | flawless | probe "custom role" |
| 13 | Margin and markup (F-056) | margin over price, markup over cost, both labelled | list 30.0%; form "Margin 30.0% of the selling price (markup 42.9% on cost)" | flawless | probe; catalog gate C1 (old code showed 42.9 as "margin", so the gate fails on old code) |
| 14 | Sorting and pagination | 25 per page, sort kept across pages | stock desc puts Item 30 first; page 2 link `?sort=stock&dir=desc&page=2` shows the last 5 | flawless | probe |
| 15 | Old URLs | GET 301, POST 308, actions translated | products and categories translated; old sort and page params forwarded | flawless | probe, catalog gate C6 |
| 16 | Old POSTs to tax_classes.php and locations.php | translated like products and categories | `action=delete&id=…` goes to POST `/tax-classes` or `/locations`, which is the *create* handler (422 or a wrong create) | **flawed** (low) | `public/tax_classes.php:4`, `public/locations.php:4` |
| 17 | Flash after redirect | 303, then the message is shown once | product, category, tax and location flashes all appear once | flawless | probe |
| 18 | Validation | messages, typed values kept, 422 | negative opening stock refused; bad price or category shows field errors and keeps typed values; tax rate >100 and unknown kind refused; location name >120 refused | flawless | probe |
| 19 | Opening stock | through the ledger, signed | 3.5 posted as a movement; `created_by` set (catalog gate) | flawless | probe, catalog gate |
| 20 | CSV formula injection | neutralised | `'=HYPERLINK(...)` is prefixed with `'` | flawless | probe |
| 21 | Small shop | no tax field; a posted tax_class_id is ignored | tax_class_id NULL | flawless | probe |
| 22 | Edit keeps a switched-off tax class | a product's class survives a plain save | option missing (`taxOptions` lists active classes only), so the save sets `tax_class_id` to NULL | **flawed** | `CatalogService.php:192` with `:87`; probe "saving the edit form unchanged keeps the tax class" gives NULL. The old page did the same (`TaxModel::all(null,true)`), so this was carried over, not introduced. |
| 23 | Default tax class | an inactive class should not be the default | `is_default=1, is_active=0` is accepted | **flawed** | `TaxService.php:45-46`; probe |
| 24 | Pricing: lines keyed other than 0..n | VAT applied per line | `[5 => line @7.5%]` and string keys give **tax 0**; the `?? 0` hides the warning | **flawed** | `Pricing.php:19` loops `array_values($lines)` but `:31` reads `$lines[$i]['rate']` from the original keys; unit.php |
| 25 | Pricing edge cases | caps, negatives, inclusive rounding | line and order discount capped; negatives ignored; inclusive 3×1001 gives tax 210; throws "too large" above ₦1bn a line (loud, not wrong) | flawless | unit.php, lim.php |
| 26 | Pricing used anywhere? | the calculator is wired in by Wave D (plan) | not called from any `src/` or `public/` code | as planned | grep `Pricing` |
| 27 | F-049 in the live sale path | — | `SaleModel::create` with basket [100,100,100,100,1] and order discount 3 still gives shares `[1,1,1,1,-1]`; the calculator gives `[1,1,1,0,0]` | still open (plan: Wave D) | unit.php |
| 28 | Unit factors (F-060) | 0.0833, 1, 12.5, 0, -12 refused; 2, 12 accepted; form `step=1 min=2` | as desired; `UomModel::create` is the only writer | flawless | unit.php; uom_batch gate (fails on old code); `product_units.php:116` |
| 29 | Migration 040 and data health | list bad factors, change nothing | report-only query `factor < 2 OR factor <> FLOOR(factor)` | flawless | `040_whole_unit_factors.php`, `data_health.php` |
| 30 | Main location (S11) | one Main per business; also at registration | migration 039 ran; a business registered over HTTP got exactly 1 Main | flawless | probe "registration creates Main" (the gate only greps the source) |
| 31 | Location delete, mixed stock | not deleted while any product is held | +5 of one product and -5 of another sum to 0, so it is **deleted** and both stock_by_location rows are erased | **flawed** | `LocationService.php:71-72,75` (`SUM(quantity) > 0.0001`); probe. Same rule as old `LocationModel::delete:73`. |
| 32 | Location delete, ledger history | history kept | location with stock_movements (no transfer) is **hard-deleted**; 2 movements now point at a missing location; `sales.location_id` and `cash_ups.location_id` are not checked either | **flawed** | `LocationService.php:73-77`; probe |
| 33 | F-058 lock | "Checked under a lock so a transfer cannot slip in" | `FOR UPDATE` on `locations`, but transfers never lock that row (they lock `stock_by_location`, `TransferModel.php:199`), so the lock serialises nothing | **flawed** | `LocationService.php:69-70` |
| 34 | F-058 transaction | deletes are atomic | yes, one transaction; but no gate check fails on old code (none checks atomicity) | partly closed | locmod gate |
| 35 | Main can't be switched off or deleted | yes | yes | flawless | locmod gate |
| 36 | Tax kinds (RV-28) | standard, zero-rated, exempt; non-standard forced to 0% | yes; 0% standard refused | flawless | tax gate (fails on old code, which has no `kind`) |
| 37 | RV-17 (simple cost) | cost price edited on the product | works; no new behaviour, so there is no failing-on-old test | closed by design, no test | catalog gate C2 |
| 38 | House rule: comments | at most one line of 7 to 10 words | 2 multi-line docblocks; about 15 prose comments over 10 words or under 7 (list in §4) | **flawed** (low) | see §4 |

## 3. Regressions against the old pages

| Old page had | New page | Proof |
|---|---|---|
| Current product photo shown on the edit form | not shown | `product_form.php:35` (file input only); probe |
| Stock status badge (Out of stock / Low / OK; out of stock in red) | only an amber number at or below the reorder level; out of stock not told apart | `products.php:34,45`; probe |
| "Quantity is not edited here" note linking Inventory and stock changes | gone | old products.php edit view; new `product_form.php` has no such text (the probe's pass was a false positive from the sidebar word "Inventory") |
| Placeholder icon when a product has no image, and a "Clear" filter link | gone | old products.php list |
| Categories: sortable columns, pagination | neither (one flat list) | old `CategoryModel::all($sort,$dir,$page)`; new `CatalogService::categories` |
| Tax classes: link to the VAT report | gone | old tax_classes.php:45 |
| Locations: on-hand quantity and stock **value** per location, stock-by-location matrix, Main's quantity | value and matrix gone; Main shows "the rest" | `locations.php:19`; old locations.php cards and matrix |
| Locations listed only for Enterprise | same (feature gate, 404) | probe |

Kept: search, category filter, sort (more keys now), pagination, images in the list, low-stock highlight, CSV export, inline edit (`<details>`) for categories, tax classes and locations.

## 4. Comments that break the house rule (new code)

- Multi-line docblocks: `src/Modules/Catalog/CatalogService.php:63-66`, `src/Modules/Tax/Pricing.php:11-14`.
- Over 10 words: `Pricing.php:8` (12), `Pricing.php:25` (13), `CatalogService.php:10` (11), `views/product_form.php:2` (13), `views/products.php:2` (11), `LocationService.php:10` (11), `LocationService.php:69` (11), `views/locations.php:2` (11), `Kernel/Moved.php:6` (11), `038_tax_kinds.sql:1` (12), `039_main_location.php:2` (11), `040_whole_unit_factors.php:2` (11); `@return` prose at `LocationService.php:22` (14), `TaxService.php:15` (12), `TaxService.php:30` (12).
- Under 7 words: `public/register.php:61` (6), `CatalogService.php:82` (6), `LocationService.php:45` (6), `TaxService.php:43` (6).
- Not counted: bare `@var` and `@return` type hints.

## 5. Ranked flaws

| Rank | Severity | Flaw | Where | Reproduce | Suggested fix |
|---|---|---|---|---|---|
| 1 | High (latent) | Pricing drops VAT when line keys are not 0..n | `src/Modules/Tax/Pricing.php:19,31` | `Pricing::price([5=>['unit_price'=>100000,'qty'=>1,'rate'=>7.5]])['tax']` gives 0 | `$lines = array_values($lines);` at the top, and read `$l['rate']`. Add a gate case. Latent until Wave D wires it in. |
| 2 | Medium | Location with ledger or sales history is hard-deleted; its movements and sales are orphaned | `LocationService.php:73-77` | add a location, post stock_movements at it (no transfer), delete it: 2 orphan movements | refuse when `stock_movements`, `sales` or `cash_ups` reference it, or soft-delete (plan S12, F-058 "soft deletes") |
| 3 | Medium | Mixed-sign stock sums to 0, so the location is deleted and its rows erased | `LocationService.php:71-72,75` | stock_by_location +5 / -5 at a branch, then delete | refuse when `EXISTS(... quantity <> 0)` |
| 4 | Medium | Saving a product silently clears a switched-off tax class | `CatalogService.php:87,192`; `product_form.php:31` | product on class X, switch X off, open edit, save: tax_class_id NULL | include the product's current class in the options (marked "off"), or keep the old value when the posted id equals it |
| 5 | Low | F-058 lock is ineffective (transfers don't lock `locations`); the comment overstates it | `LocationService.php:69-70`, `TransferModel.php:199` | code reading | lock the location row in transfers too, or check `stock_by_location ... FOR UPDATE` |
| 6 | Low | Sidebar shows Products and Categories to roles without products.view (Accountant gets 403) | `src/Views/layouts/main.php:77-80` | sign in as Accountant | wrap the items in `Permission::can('products.view')` |
| 7 | Low | An inactive class can be the default | `TaxService.php:45-46` | edit form: tick Default, untick In use | refuse, or clear `is_default` when inactive |
| 8 | Low | Old POSTs to tax_classes.php and locations.php are not translated (delete goes to create) | `public/tax_classes.php:4`, `public/locations.php:4` | POST `/tax_classes.php` `action=delete&id=N` gives 308 `/tax-classes` | translate like `products.php` and `categories.php` |
| 9 | Low | Regressions in §3 (edit-form photo, out-of-stock badge, quantity note, category sort and pagination, location value and matrix, VAT report link) | see §3 | open the pages | restore the photo preview and the out-of-stock badge at least |
| 10 | Low | Flaky kernel_db gate (1 failure in 7 runs) | `vendor/bizlq/core/tests/kernel_db_scenarios.php` | run_all run 1 | have run_all print the failing check names, not just the last 15 lines; stabilise the timing check |
| 11 | Low | House-rule comments (§4) | listed in §4 | — | shorten to one line of 7 to 10 words; drop the two docblocks |
| 12 | Info | Stale links to the old pages | `transfers.php:46`, `vat_report.php:17` | — | point at `/locations` and `/tax-classes` |
| 13 | Info | F-049 is still live in `SaleModel` (shares `[1,1,1,1,-1]`); Pricing is unused | `SaleModel.php:264-275` | unit.php | as planned for Wave D; the log should not count F-049 closed yet |
| 14 | Info | Weak proof: the S11 registration check greps the source; F-058 and RV-17 have no failing-on-old test | `locmod_scenarios.php` | — | registration over HTTP (as in the probe); a rollback test for delete |

## 6. Claimed closures

| Finding | Closed? | Test that fails on old code |
|---|---|---|
| RV-07 (calculation) | yes, as a calculator; not wired in yet | pricing gate P1 inclusive case (no old equivalent) |
| RV-17 (simple cost) | yes (behaviour unchanged) | none |
| RV-28 (kinds) | yes | tax gate T2 |
| F-049 | calculator only; live sales still negative | pricing gate P1 tests the calculator, not SaleModel |
| F-056 | yes on catalog pages | catalog gate C1 "30.0%" |
| F-058 | transaction yes; lock ineffective, still hard delete | none |
| F-060 | yes | uom_batch gate A |
| S11 | yes (probe proved registration over HTTP) | locmod L1 (registration part is a source grep) |
