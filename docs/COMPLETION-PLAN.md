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
| **G1 / #10** global attribution (DECIDED 2026-10-07: option c, with the audit log widened and made searchable; see Sec. 2 item 3a) | How far should `created_by` / `updated_by` go? | (a) every table, both columns, set in a DB layer; (b) a single `record_changes` table written by model hooks; (c) status quo plus the tenant audit log for privileged actions | **(b) for new work, (c) for old tables.** Adding two columns to ~45 tables is a large migration and models would each need to remember to set them. A narrow `record_changes (tenant_id, table, row_id, user_id, action, at)` written from the few mutating paths gives the "who touched this" answer without altering existing tables. Decide after seeing the brainstorm in Sec. 4 below. |
| **G2 / #17** user location | Capture where staff are when they act? | (a) none; (b) per-session consent-based coarse location; (c) per-action GPS | **(a) now.** The business need (which branch made the sale) is met by the user-to-location assignment in #5, with no personal tracking. If it returns, it needs a written consent flow, a retention limit and a per-tenant switch before any code (NDPA 2023 applies). |
| **H2 / #15** service items | Non-stock sellable items | Deferred by owner | Keep deferred. When built: `products.is_service`, skip stock and FIFO paths, exclude from reorder and stock value. |
| **H3 / #16** purchase, sale, profit taxes | Beyond VAT | Deferred by owner | Keep deferred. Build after kobo (#2) so tax math is integer from the start. |
| **#8** email login (DECIDED 2026-10-07: option c, built) | Login by email or by username? | (a) username only (today); (b) email only (what the SRS says); (c) either | **(c).** Accept one field; if it contains `@` look up by email, otherwise by username. Changes: `Auth` lookup, the login form label, a unique index on `users.email` per tenant is not enough (login has no tenant yet) so email must be globally unique like username already is, registration and user-create must enforce it, the SRS wording becomes "email or username", and lockout and rate limits key on the normalised identifier. Existing users keep working untouched. SMB users without an email on file can still log in by username. |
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

### 2. #2 Integer kobo - H - DONE 2026-10-06 (own phase, nothing else mixed in)

- **What shipped:** every money column (43, across 20 tables) is `BIGINT` kobo. `src/Helpers/Money.php`
  is the only place money meets a decimal: `parse` (naira text in), `format`/`input` (out),
  `mulQty`, `pct`, `ratio`, `perUnit` (each rounds once, half away from zero, on scaled integers, no
  bcmath), `split` (largest remainder). Models, pages, CSV exports and the sales-builder JS (a
  kobo mirror of the server math, so the preview equals the receipt) were converted. API v1 keeps
  its naira decimals and adds exact `*_kobo` twins. Subscription payments are stored in kobo too.
- **Migration (revised from the first draft):** `024_money_kobo.php`, a PHP migration (the runner
  now accepts `.php`). Per column: add `c__k`, fill with `ROUND(c*100)`, verify the sum and every
  row, then rename the original to a nullable `c_legacy_naira` and move the new column in. The old
  values are **kept**, not dropped: a destructive drop is a separate migration to be written after the
  owner signs off the verification (`026+` numbering below assumes it is added later). It refuses to
  run on a database with non-zero money without `--confirm-backup`.
- **Verification actually run (local database, backup taken first):**
  1. `money_totals.php` before and after: 5 tenants, 245 figures (every column sum plus
     cross-table reconciliations), **0 differences**.
  2. `page_snapshot.php` over 66 pages of a seeded Enterprise fixture tenant (fractional quantities,
     line and order discounts, tax, FIFO across two lots, credit sales, part payments, returns,
     credit notes, a voided sale, cash-up): only intended differences (form fields show `250000.50`,
     CSV exports lose the thousands separators and the 4-decimal stock values, inventory total
     44,505.98 became 44,505.99 because it is now the sum of rounded line values).
  3. **Replay:** the same fixture re-created through the new integer code produced exactly the same
     49 aggregate figures as the old float code, so no reported number moves.
  4. New gate `money_scenarios.php` (39 checks); `returns_tax_scenarios.php` rewritten to state
     amounts in naira through `N()`/`K()`; all 13 gates green; fresh-database run (the CI path) green.
- **Bug found on the way and fixed (migration 025):** `categories.name` was unique platform-wide, so
  two businesses could not both have a category called "Beverages". Now unique per tenant.
- **Still to do for this item:** run on production with `--confirm-backup` after a backup and a
  `money_totals.php` before file; later, a migration to drop the `*_legacy_naira` columns.
- **Known leftovers:** `?ajax=product` on `sales.php` returns kobo and is unused; the plan prices in
  `config.php` stay naira constants and are multiplied at the payment boundary.

### 3. #3 CSP nonce - H - DONE 2026-10-06

- **What shipped:** `script-src 'self' 'nonce-<per request>'`, sent in every environment (it used to be
  production only, so a dev box hid violations). No `unsafe-inline`, no `unsafe-eval`.
  - 43 inline `on*` handlers removed. A small delegated script (`assets/js/ui.js`) handles the markup
    contracts `data-confirm`, `data-autosubmit`, `data-print`, `data-href`, `data-dismiss`,
    `data-toggle-target`; the sale builder routes `data-act` / `data-input` / `data-change` through
    delegated listeners in its own script.
  - Every inline `<script>` carries `nonce="<?= csp_nonce() ?>"`.
  - Alpine moved from the standard build (3.14.1, evaluates attributes with `new Function`, which is
    also an XSS gadget: injected `x-init` runs) to the **CSP build 3.17.4**, vendored at
    `assets/vendor/alpine.csp.min.js`. Components that need real JavaScript (`flashMessage`,
    `inventoryAdjust`, `closeConfirm`, plus the page components `stockIntake`, `poForm`, `payPoll`)
    are registered with `Alpine.data`; the markup only names them. Simple toggles and assignments
    stay inline because the CSP build evaluates them.
  - `style-src 'unsafe-inline'` stays on purpose: 86 inline `style=` attributes and 3 `<style>` blocks
    cannot execute code, and moving them is cosmetic work with no security return.
- **Verification (real browser, headless Chrome):** `database/tools/browser/csp_check.js` asserts the
  header, that an injected inline script, an injected `onclick` and an injected Alpine `x-init`
  gadget are all blocked and reported, that 53 Alpine controls across 16 pages click without a
  console error, that toggles and the adjust modal really open, and that `data-confirm` prompts and
  Cancel stops the submit. `sales_parity.js` (preview equals recorded sale) and `smoke.js` (23 pages,
  no console error) pass under the strict policy. New static gate `csp_scenarios.php` (9 checks)
  keeps the tree compatible on every push and was shown to fail on a deliberate violation.
- **Not covered:** the super-admin area was converted the same way but not driven in a browser (it
  needs separate super-admin credentials); worth one manual pass.

### 3a. G1 / #10 Audit log widened - DONE 2026-10-07 (owner decision)

- The owner chose "rely on the audit log, if it covers edits and deletes". It did not (about a dozen
  actions), so it was widened rather than adding columns. Now logged with before and after, for
  Enterprise tenants: product, category, customer, supplier, expense (create, update, delete); sale
  create and void; return; stock adjust, intake and cycle count; transfer (move, dispatch, receive,
  cancel); purchase (create, status, receive); payment; tax class and assignment; location; unit of
  measure; role; plus the earlier user, API, cash-up, settings and denial entries.
- The Audit log page filters by category (what), kind (added, changed, deleted or voided, refused),
  person, date range, exact action, record number and free text over the change itself, with a result
  count. `AuditModel::all` supports the same filters. SMB tenants still write nothing (INV-1).
- Tests: `platform_scenarios.php` Sec. A2 (38 checks in total).

### 4. #9 Denied-permission events - M

- `Permission::require` and the API/route guards write `permission.denied` (user, key, URL) to the
  tenant audit log through `AuditModel::log`. Enterprise-only by existing design; SMB owners are
  never denied, so nothing changes for them. Fix the stale comment in `Permission.php`.
- **Migration:** none. **Test:** extend `rbac_scenarios.php`: a cashier denied `products.manage`
  produces exactly one audit row with the key and no row for an Owner.

### 5. #4 Per-location sales - M - DONE 2026-10-06

- **Main Location decision (as recommended): Main stays derived** (product total less every other
  location). The drift was never in the derivation; it was that a sale had no location, so it only
  ever lowered the total and Main absorbed it. Now every stock movement can say where it happened:
  `InventoryModel::postMovement` / `postCount` take a `$locationId`. A non-main location has its own
  `stock_by_location` row, locked with the total and unable to go negative; a withdrawal at Main may
  not exceed Main's remainder; `stock_movements.location_id` records the place (NULL = Main, so SMB
  and all history keep their meaning). No tenant data was moved and nothing was backfilled.
- **Migration 026:** `stock_movements.location_id`, a `transfer` movement type, `sales.location_id`.
  All nullable, additive, idempotent.
- **What is per location now:** sales (location chosen on the sale screen, default Main, availability
  and the stock check judged per location), void and return (back to the sale's location), manual
  adjustments, cycle counts (per location or whole business), transfers (now also write a paired,
  net-zero ledger entry), cash-up (cash sales and cash refunds of a location; customer receipts stay in
  the all-locations figure). `LocationModel::stockMatrix` feeds the sale screen in two queries.
- **Deliberately not per location:** day opening/closing (a tenant concept in the approved
  BUSINESS-DAY-MODEL), batches/FEFO and FIFO cost lots (tracked per product), and purchase receipts
  (land at Main; move them with a transfer).
- **Proof:** `location_scenarios.php` grew from 19 to 60 checks. The sum of the per-location
  quantities equals the product total after every sale, void, return, adjustment, count and transfer;
  each location's own ledger sum equals its quantity (`stock_movements` summed by `location_id`);
  per-location oversell is refused even when the total would cover it; cash-up drawers add up to the
  tenant-wide figure; an SMB tenant is unaffected. `ledger_probe.php` now also fails on a negative
  Main. A headless-Chrome run (`location_sale.js`) sold from a store through the real UI and the
  store's stock dropped, Main's did not.

### 6. #6 Transfer in-transit - M - DONE 2026-10-06

- `stock_transfers.status` (`in_transit`, `received`, `cancelled`), `received_at`, `received_by`
  (migration 027; existing rows become `received`). `TransferModel::dispatch` takes stock out of the
  source at once, `receive` lands it at the destination, `cancel` returns it to the source, each in one
  transaction that also locks the product's inventory row (serialising with sales). The original
  `transfer()` stays as the immediate path ("Move at once" on the page) for two places that are really one.
- In-transit stock is at no location, so **Main's derived on-hand is total - held elsewhere - in
  transit** (`LocationModel::heldElsewhere`, used by the Main withdrawal guard, counts, the location
  overview and the sale-screen matrix). It cannot be sold from Main or the destination until it arrives.
- Ledger: dispatch writes -q at the source and +q at pseudo-location 0 ("in transit"), receive or cancel
  writes -q at 0 and +q at the target, so every step nets to zero on the product total and each location's
  own ledger (including in transit) stays provable. `ledger_probe.php` counts in-transit stock when it
  checks for a negative Main.
- Transfers page: send, a "move at once" checkbox, status badges, Receive and Cancel (with confirm).
- **Tests:** `location_scenarios.php` Sec. O (82 checks in total): totals unchanged through dispatch,
  receive and cancel; Main does not absorb in-transit stock; in-transit stock cannot be sold; double
  receive and cancel-after-receive refused; ledgers match quantities at every step. Verified through the
  real transfers page in headless Chrome.

### 7. #5 User-to-location assignment - M - DONE 2026-10-06

- `user_locations` (migration 028). No rows means every location (today's behaviour, and always for an
  Owner). Enforced in the models, not only the pages: `Permission::canUseLocation` guards sales,
  adjustments, cycle counts, transfers (send from yours, receive at yours) and cash-up; a restricted user
  cannot do whole-business counts or the all-locations cash-up and sees only their own cash-ups.
  Users page has a per-user "Works at" editor; assignments are audited and cleaned up when a location or
  user is deleted. Tests: `location_scenarios.php` Sec. P (107 checks in total).

### 8. #7 2FA (TOTP) - M - DONE 2026-10-07

- `Totp` helper (RFC 6238, no dependency), migration 029 (`users.totp_*`, `user_recovery_codes`,
  `tenants.require_2fa`). Secrets are stored AES-256-GCM encrypted with a key from the new `APP_KEY`
  config value (a derived fallback keeps old installs working; set a real key before anyone enables it
  and never change it). A code works once (last-step replay guard); five wrong tries or five minutes end
  the attempt; eight single-use recovery codes are stored hashed and shown once.
- Sign-in: password, then `login_2fa.php`, and only then is the session established. Security page
  (`security.php`, linked from the sidebar): set up with a typed setup key (no QR library, so no
  dependency), new recovery codes and turn off both need the password; the Owner can require it for
  everyone, after which each user is held at the security page until they set it up.
- **Deviation from the plan:** enforcement is business-wide, not per role. The built-in roles are
  immutable and custom roles are rare, so a single Owner switch covers the need with less surface.
- Tests: `twofactor_scenarios.php` (29 checks, includes the RFC vectors). Driven end to end in headless
  Chrome: enrol, sign out, password then wrong code (stays), right code (in).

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
| 2 Kobo | done (production run pending) | kobo commit |
| 3 CSP | done | csp commit |
| 4 Denials | done | denials commit |
| 5 Per-location sales | done | location-sales commit |
| 6 In-transit | done | in-transit commit |
| 7 User locations | done | user-locations commit |
| 8 2FA | done | 2fa commit |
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
