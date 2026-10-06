# BIZLQ / IMS - Completion Plan

**Written:** 2026-10-06 · **Baseline:** all 12 gate suites green on the local database before any
change (integrity 16, tier_upgrade 27, rbac 18, billing 16, purchasing 16, location 19, customer 27,
returns_tax 49, uom_batch 38, cashup 32, platform 26, reliability 25). Migration 023 was pending
locally and was applied first. Item numbers refer to the table in
[PROJECT-SCOPE.md](PROJECT-SCOPE.md) Sec. 4.

Rules for every item: INV-1 to INV-3 hold; every multi-table write is transactional; the whole gate
suite, including `integrity_scenarios.php`, is green after the item and before the commit; docs
(`PROJECT-SCOPE.md`, README, SRS Appendix B, this file's status column) change in the same commit as
the code; one commit per item.

Run PHP with XAMPP's binary (`C:\xampp\php\php.exe`). The standalone PHP on the shell path has no
`pdo_mysql` and fails with "could not find driver".

---

## 1. Decisions needed from the owner (not built)

| Item | Question | Options | Recommendation |
|---|---|---|---|
| **G1 / #10** global attribution | How far should `created_by` / `updated_by` go? | (a) every table, both columns, set in a DB layer; (b) a single `record_changes` table written by model hooks; (c) status quo plus the tenant audit log for privileged actions | **(b) for new work, (c) for old tables.** Adding two columns to ~45 tables is a large migration and models would each need to remember to set them. A narrow `record_changes (tenant_id, table, row_id, user_id, action, at)` written from the few mutating paths gives the "who touched this" answer without altering existing tables. Decide after seeing the brainstorm in Sec. 4 below. |
| **G2 / #17** user location | Capture where staff are when they act? | (a) none; (b) per-session consent-based coarse location; (c) per-action GPS | **(a) now.** The business need (which branch made the sale) is met by the user-to-location assignment in #5, with no personal tracking. If it returns, it needs a written consent flow, a retention limit and a per-tenant switch before any code (NDPA 2023 applies). |
| **H2 / #15** service items | Non-stock sellable items | Deferred by owner | Keep deferred. When built: `products.is_service`, skip stock and FIFO paths, exclude from reorder and stock value. |
| **H3 / #16** purchase, sale, profit taxes | Beyond VAT | Deferred by owner | Keep deferred. Build after kobo (#2) so tax math is integer from the start. |
| **#8** email login | Login by email or by username? | (a) username only (today); (b) email only (what the SRS says); (c) either | **(c).** Accept one field; if it contains `@` look up by email, otherwise by username. Changes: `Auth` lookup, the login form label, a unique index on `users.email` per tenant is not enough (login has no tenant yet) so email must be globally unique like username already is, registration and user-create must enforce it, the SRS wording becomes "email or username", and lockout and rate limits key on the normalised identifier. Existing users keep working untouched. SMB users without an email on file can still log in by username. |
| **#14** server PDF invoices | Is browser print-to-PDF enough? | (a) yes; (b) add a PDF library | **(a) yes.** `invoice_print.php` has a print stylesheet; Ctrl+P gives a PDF on every device and needs no dependency, which matters on shared hosting where Composer packages like dompdf are heavy and need extra PHP memory. Revisit only if emailed invoices must carry an attachment; then generate on the queue worker. Update FR-CUST-05 to say so. |
| **Plan names** | README and SRS disagree with the code | SRS says `free` / `pro`; migration 012 added a paid `enterprise` plan level | The code is authoritative (`plan ENUM('free','pro','enterprise')`, three payment paths use it). The brief asked to change the README to `free` / `pro`; that would make the README wrong, so the **SRS was corrected instead** and the README keeps three levels. Confirm. |

---

## 2. Work items in order

Status key: **todo**, **done**, **partial**. Priority from PROJECT-SCOPE. The order is: correctness
(H) first, then what unblocks the most, then the remainder.

| Order | Item | Pri | Depends on | Unblocks |
|---|---|---|---|---|
| 0 | README leftovers, section signs, plan names, baseline | H | none | all |
| 1 | #1 CI | H | none | every later item has an automatic gate |
| 2 | #2 Integer kobo | H | #1 | #16, #11 writes, integration (new code is kobo already; this removes the boundary conversion) |
| 3 | #3 CSP nonce | H | #1 | security posture |
| 4 | #9 Denied-permission audit | M | none | #5, #11 |
| 5 | #4 Per-location sales | M | #2 | #5, #6, #13, per-location cash-up |
| 6 | #6 Transfer in-transit | M | #4 | none |
| 7 | #5 User-to-location assignment | M | #4 | none |
| 8 | #7 2FA (TOTP) | M | #1 | none |
| 9 | #11 API writes | M | #2, #9, G1 decision | none |
| 10 | #12 Demand forecasting | M | #2 | #13 |
| 11 | #13 Per-location analytics | L | #4 | none |
| 12 | #18 UI page sweep | M | none | none |
| 13 | #19, #20, #21 | L | none | none |

### 0. Housekeeping (done)

- Replaced every section sign in `docs/`, the README and two code comments with "Sec.".
- README: cash-up labelled Enterprise, test suites say local or staging database, plans stay at
  three levels (see decisions).
- Stale statement found while planning: PROJECT-SCOPE #11 and SRS say the API has **no rate limit**.
  `public/api/v1.php` already limits to 120 requests per minute per token via `RateLimiter`. Docs
  corrected under item 9.

### 1. #1 CI - H

- **What:** `.github/workflows/gates.yml`. On push and pull request: checkout, set up PHP 8.2 with
  `pdo_mysql, mbstring, curl, openssl`, start a `mariadb:10.11` service, write `config/config.php`
  from `config.example.php` with the service credentials, `php database/migrate.php`, run the 12
  gates in order, stop on the first red. A second job runs `npm ci && npm run build:css` and fails
  if `public/assets/vendor/app.css` is stale.
- **Migration:** none. **Risk to data:** none (CI database only).
- **Test:** the workflow is exercised by running the same command sequence locally against a scratch
  database; a green run on GitHub is the final proof and cannot be observed from this session.
- **Docs:** TESTING.md Sec. 6 note, PROJECT-SCOPE #1 done, PHASE-0 banner.

### 2. #2 Integer kobo - H (own phase, nothing else mixed in)

- **Scope:** every money column becomes `BIGINT` kobo: about 45 `DECIMAL(12,2)` columns across
  `products`, `sales`, `sale_items`, `financial_ledger`, `expenses`, `invoices`, `payments`,
  `po_lines`, `goods_receipts` lines, `cost_lots`, `returns`, `credit_notes`, `customers.credit_limit`,
  `cash_up_records`, `tenants.cash_variance_threshold`. Quantities and tax rates stay `DECIMAL`.
  No `round()` on money remains in the models; line totals are computed once, in integers, and
  allocations (order discount, tax) use largest-remainder so they sum exactly.
- **Approach:**
  1. Add `src/Helpers/Money.php`: `Money::toKobo(string|float $naira): int` (parse a decimal string,
     never multiply a float), `Money::fromKobo(int): string`, `Money::format(int)`, `Money::mulQty(int $kobo, string $qty): int` (half-up on one rounding point), `Money::pct(int, string $rate)`.
  2. **Verification tool first:** `database/tools/money_totals.php` snapshots, per tenant, every
     stored total and the recomputed total from lines (sale revenue vs sum of lines, ledger sums,
     invoice balances, receivables, stock value) into a JSON file. It is run before and after the
     migration and the two files are diffed (after multiplied by 100). A mismatch aborts the deploy.
  3. Migration `024_money_kobo.sql`: for each column, `ALTER ... ADD COLUMN x_k BIGINT`, `UPDATE x_k =
     ROUND(x*100)` using `DECIMAL` arithmetic (exact), verify row counts, then rename columns.
     Additive first so a failure leaves the original columns intact; the rename step is a second
     migration `025`. Backup required before running (BACKUP-DR.md).
  4. Convert models in dependency order: `Money` helper, `ProductModel`, `TaxModel`, `SaleModel`,
     `CostLotModel`, `FinancialModel`, `InvoiceModel`/`PaymentModel`, `ReturnModel`/`CreditNoteModel`,
     `PurchaseOrderModel`, `CashUpModel`, analytics, then views (`money()` takes kobo; forms parse
     with `Money::toKobo`), CSV export, API (API v1 keeps a naira decimal string for compatibility
     and adds `*_kobo` integers; versioned, documented).
- **Dependencies:** none, but done before any new money-touching feature.
- **Risk:** highest of the plan. Every report and every form is affected. Mitigations: additive
  migration, the before/after totals diff, the gate suites updated to assert integer arithmetic,
  and a new `money_scenarios.php` gate (rounding vectors, discount allocation sums exactly, tax
  per line, FIFO line cogs).
- **Rollback:** restore the pre-migration backup; the additive columns make a partial failure
  recoverable without a restore.
- **Exit criterion (from the roadmap):** no float arithmetic on money in `SaleModel` or
  `FinancialModel`.

### 3. #3 CSP nonce - H

- **Step A (script nonce):** per-request nonce in `bootstrap.php`; `<script>` blocks get
  `nonce="<?= csp_nonce() ?>"`; the 43 inline `on*=` handlers move to delegated listeners keyed on
  `data-*` attributes; drop `'unsafe-inline'` from `script-src`.
- **Step B (no eval):** Alpine's standard build evaluates `x-data` strings with `new Function`, so
  `'unsafe-eval'` cannot go until the 81 Alpine usages use the `@alpinejs/csp` build with
  `Alpine.data()` registered components. Done page by page, then `'unsafe-eval'` removed.
- **Style:** `style-src 'unsafe-inline'` stays (inline `style=` attributes are pervasive and low
  risk without script injection). Documented as accepted.
- **Migration:** none. **Data risk:** none. **Test:** a lint test (`csp_scenarios.php`) that greps
  the tree for `on\w+=` and un-nonced `<script>`; `_http_e2e.php` asserts the header has no
  `unsafe-inline` in `script-src`; manual flows M1-M12 in a browser, since breakage is visual.

### 4. #9 Denied-permission events - M

- `Permission::require` and the API/route guards write `permission.denied` (user, key, URL) to the
  tenant audit log through `AuditModel::log`. Enterprise-only by existing design; SMB owners are
  never denied, so nothing changes for them. Fix the stale comment in `Permission.php`.
- **Migration:** none. **Test:** extend `rbac_scenarios.php`: a cashier denied `products.manage`
  produces exactly one audit row with the key and no row for an Owner.

### 5. #4 Per-location sales - M

- **Main Location decision:** **keep Main derived** (total minus the other locations) and make
  non-main sales explicit. Reason: a stored Main quantity would need a data migration of every
  tenant's stock and a second source of truth that the integrity monitor must reconcile; the
  derived figure keeps "sum of locations equals product total" true by construction. The drift is
  not a flaw in derivation, it is that a sale at a non-main location posted only to the product
  total, so Main absorbed it. Fix: `InventoryModel::postMovement` and `postCount` take an optional
  `$locationId`. For a non-main location the `stock_by_location` row is locked and changed with the
  total (and blocked if it would go negative); for Main (or null) only the total changes, and the
  derived Main must stay non-negative. `stock_movements` gains a nullable `location_id` (NULL means
  Main) so the ledger can be summed per location. Transfers write paired ledger rows
  (`transfer_out` / `transfer_in`, net zero on the product total).
- **Migration:** `026_location_sales.sql`: `stock_movements.location_id`, `sales.location_id`,
  `cash_up_records.location_id` already exists, opening/closing tables get `location_id`. All
  nullable, backfilled NULL (= Main), so existing data keeps its meaning.
- **Behaviour:** Enterprise sale page gets a location selector defaulting to the user's assigned
  location (#5) or Main; SMB sees nothing. Cash-up expected cash filters by `sales.location_id`.
  Day open/close stays tenant-wide for SMB and continuous Enterprise; per-location closing is
  limited to cycle counts per location in this item.
- **Tests (`location_scenarios.php`, extended):** sale at non-main reduces that location and the
  total and leaves Main unchanged; a sale at Main leaves other locations unchanged; for every
  product, sum of per-location quantities equals the product total, and per-location ledger sum
  equals per-location quantity (new check in `ledger_probe.php`); void and return restore the same
  location; oversell guard per location under the concurrency worker.

### 6. #6 Transfer in-transit - M

- `stock_transfers.status` (`in_transit`, `received`, `cancelled`), `received_at`, `received_by`.
  Dispatch removes stock from the source and records the quantity as in transit (counted in the
  product total, in no location). Receive adds it to the destination. Cancel returns it to the
  source. Because Main is derived, in-transit stock must be excluded from Main's remainder: derived
  Main = total - in transit - Σ non-main. Depends on #4's location-aware ledger.
- **Migration:** `027_transfer_in_transit.sql`, existing rows backfilled `received`.
- **Tests:** totals unchanged through dispatch, receive and cancel; Main does not absorb in-transit
  stock; a transfer cannot be received twice.

### 7. #5 User-to-location assignment - M

- `user_locations (user_id, location_id)`; a user with no rows sees all locations (today's
  behaviour). With rows, sale, transfer, count and cash-up pages restrict to those locations.
  Permission keys stay tenant-wide; assignment narrows the data scope, not the action set.
- **Migration:** `028_user_locations.sql`. **Tests:** `rbac_scenarios.php` extended.

### 8. #7 2FA (TOTP) - M

- RFC 6238 in `src/Helpers/Totp.php` (no dependency: HMAC-SHA1, base32, 30 s step, one step of
  drift), `users.totp_secret` (encrypted with an app key from config), recovery codes (hashed),
  enrolment page with QR drawn client-side from the otpauth URI, per-role enforcement flag
  `roles.require_2fa`, Owner may always enrol. Super admin separate and out of scope.
- **Migration:** `029_two_factor.sql`. **Tests:** RFC 6238 vectors, replay of a used code rejected,
  recovery code single use, enforced role cannot reach pages before enrolment.

### 9. #11 API: rate limit and writes - M

- Rate limiting already exists (see Sec. 0); correct the docs. Writes: after #2, #9 and the G1
  decision, add `POST /sales` and `POST /products` behind the `write` scope, with an
  `Idempotency-Key` header, actor attribution to the token's owner user, and the same model methods
  the UI uses. Until G1 is decided only the doc correction ships.
- **Migration:** `api_idempotency` table. **Tests:** platform gate extended.

### 10. #12 Forecasting and #13 per-location analytics - M / L

- Moving-average and day-of-week index in `AnalyticsModel` (no ML, deterministic, explainable),
  hourly buckets need the sale time which `sales.created_at` has. #13 filters the same queries by
  `sales.location_id`.
- **Migration:** none. **Tests:** seeded series with a known weekly pattern.

### 11. #18 UI sweep - M

- About 39 pages to the BIZLQ system, grouped by area, each commit one area, checked with
  `npm run build:css` and manual flow M12. No logic change; the e2e script guards boot and login.

### 12. Later items (#19 SSO/SCIM, #20 error tracking, #21 registration tier choice)

Not planned for build. #20 is covered by the health endpoint and logs; revisit with the integration
(its dead-letter view needs the same operator screen).

---

## 3. Status log

| Item | State | Commit |
|---|---|---|
| 0 Housekeeping | done | docs commit |
| 1 CI | done (first remote run pending) | ci commit |
| 2 Kobo | todo | |
| 3 CSP | todo | |
| 4 Denials | todo | |
| 5 Per-location sales | todo | |
| 6 In-transit | todo | |
| 7 User locations | todo | |
| 8 2FA | todo | |
| 9 API | todo | |
| 10 Forecasting | todo | |
| 11 UI sweep | todo | |

## 4. G1 brainstorm (for the owner)

Attribution today: `sales`, `expenses`, `purchase_orders`, `stock_transfers`, returns have
`created_by`; nothing has `updated_by`. The privileged-action log (`tenant_audit_log`) is
Enterprise-only and stores before and after. The real questions behind "who did this" are: who
recorded it (have it for money records), who changed it afterwards (mostly no edit paths exist, the
ledger is append-only), and who changed master data (products, prices, customers). Prices and
customers are the gap. A change-history table for those four masters answers it without touching
45 tables. Cost: one table, four hook points, no impact on SMB if limited to Enterprise like the
audit log.
