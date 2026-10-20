# Waves E and F: independent logic review

Scope: commits 072e8fa..89fe53a (branch revamp/wave-f, detached at 89fe53a). Database: ims_wfl_test only (guard ims_wfl_noguard). Every figure below comes from a real run; the throwaway scripts are in `_bt/` of this worktree (untracked, no secrets). Gates re-run on the test database: salesmod 28/28, wavef 18/18, reports 6/6, returnsmod 10/10, billing 16/16, purchasing 16/16, order 65/65.

## Ranked findings

### 1. HIGH: a genuine payment is lost after an earlier failed or mismatched event for the same reference
- File: src/Models/PaymentModel.php:42 (guarded update `WHERE id=? AND status='pending'`), :33-38 (mismatch writes `failed`), :95-103 (markFailed), reconcilePending selects only `pending`.
- Cause: the guard only lets a `pending` row win. Any row already `failed` can never be granted, and nothing re-opens it.
- Repro `php _bt/t2_pay.php B 1`:
  ```
  B wrong-then-right: first={"applied":false,"plan":null,"mismatch":true} second={"applied":false,"plan":"pro"} status=failed plan=free
  B2 charge.failed then genuine success: {"applied":false,"plan":"pro"} status=failed plan=free
  ```
  The second payload is amount- and currency-correct and the tenant stays `free`. Before Wave F the unguarded update would have granted B2. The callback also returns `failed` to a user who did pay. The reconcile sweep never retries it.
- Fix: let a verified success win from `pending` or `failed` (`status IN ('pending','failed')`), still one winner. On amount mismatch do not set a terminal `failed`; set `review` (or leave `pending` and log) so a later correct payload and the sweep can still settle it.

### 2. MEDIUM: a lower plan payment overwrites a higher plan (last writer wins)
- File: src/Models/PaymentModel.php:56-65 (`plan='pro'` is written unconditionally).
- Repro `php _bt/t2_pay.php D 50`:
  ```
  D2 then a pro payment lands on enterprise tenant: plan=pro elig=1
  D3 parallel pro+enterprise pay: final plan not enterprise in 32/50 trials
  ```
  A tenant who paid for Enterprise ends on `pro` if a Pro payment is applied later or races with it, while `enterprise_eligible` stays 1 and expiry is extended.
- Fix: grant `GREATEST(rank)` of current unexpired plan and purchased plan (keep `enterprise` while unexpired), and have initiate.php refuse a Pro purchase to an active Enterprise plan. Super-admin "grant Pro" (tenant_detail.php:61) has the same downgrade effect; make it explicit in the UI or guard it.

### 3. MEDIUM: wizard writes an explicit `stock.costing = fifo`, so a downgraded SMB business keeps FIFO costing
- File: src/Models/UpgradeModel.php:225 (`INSERT IGNORE ... 'stock.costing' '"fifo"'`) with src/Modules/Stock/Costing.php:18-23 (a set value wins over the tier).
- Repro `php _bt/t6c.php` (SMB tier, 20 units at 100 plus 10 at 250, sell 25):
  ```
  SMB tier, stock.costing unset: method=simple sale cogs=2500
  SMB tier, stock.costing pinned fifo: method=fifo sale cogs=3250
  ```
  `php _bt/t6_wiz.php` shows the real path: after commit then downgrade, `Costing::method` = fifo for an SMB tenant. This breaks "SMB behaves exactly as before" (INV-1) after a downgrade.
- Fix: do not write the setting (Enterprise already defaults to FIFO when unset), or make `Costing::method` ignore the setting unless the tier is Enterprise.

### 4. MEDIUM: per-location ledger is wrong after an expense edit or delete
- File: src/Models/FinancialModel.php:113,115,137 (reversal and re-post pass no location, so `Ledger::post` uses Main). Create at :87 does pass it.
- Repro `php _bt/t1b.php`: expense of 1000 at Shop2 (loc 34), edited to 1500, then deleted:
  ```
  after create: [{"location_id":34,"amount":1000}]
  after edit:   [{34,1000},{33,-1000},{33,1500}]      expenses.location_id=34
  after delete: [{34,1000},{33,-1000},{33,1500},{33,-1500}]
  ```
  Shop2 keeps +1000 forever and Main shows -1000. Company totals still reconcile (the net is zero), so `reconcile()` does not see it; any per-location P&L or location cash-up is wrong.
- Fix: pass `$old['location_id']` for the reversal and the expense's location for the re-post; ideally have `Ledger` copy the location from the row it reverses.

### 5. MEDIUM: dashboard chart and the daily page still read sales, not the ledger (RV-06 incomplete)
- Files: src/Models/SaleModel.php:566 (`trend`, used by public/index.php:18), src/Models/FinancialModel.php dailySummary (public/financial.php:21), src/Models/AnalyticsModel.php:13-98 (sale_items).
- Repro `php _bt/t1c.php` (sale 30000, return 12000):
  ```
  ledger tile revenue=18000 | dashboard trend chart=30000 | financial.php dailySummary revenue=30000 | P&L=18000
  ```
- Fix: build `trend` and `dailySummary` from `Reports::totals` per date (one GROUP BY ledger_date query), and take analytics from `Reports::byProduct`.

### 6. MEDIUM: an order stuck in `confirming` can never be recovered
- File: src/Models/OrderModel.php:219 (claim `new`->`confirming`), :243-250, cancel :255 (only from `new`).
- If the process dies after `SaleModel::create` commits but before the final status update, the sale exists, the order is `confirming`, and both confirm and cancel refuse it. It also holds availability forever (the catalogue counts `confirming`).
- Repro `php _bt/t6_wiz.php` last line: `stuck confirming order: confirm={"ok":false,"error":"That order was already handled."} cancel=false`.
- Fix: in `confirm`, when the order is `confirming` and a sale with `order_ref` or `idem_key = 'order-<id>'` exists, finish it (set `confirmed`); if none and the claim is older than N minutes, revert to `new`. Better: create the sale and update the order in one transaction.

### 7. LOW-MEDIUM: a cancel can overwrite a fully received PO
- File: src/Models/PurchaseOrderModel.php:134-145 (`setStatus`: stale read, unconditional UPDATE, no lock). Receive itself is safe.
- Repro `php _bt/t4_po.php`: `receive vs cancel, 30 trials: PO cancelled although fully received in 3 trials` (sample: both calls returned success, status `cancelled`, quantity_received 5 of 5).
- Fix: do the status change in a transaction with `SELECT ... FOR UPDATE` on the order, or `UPDATE ... WHERE id=? AND status NOT IN ('received','cancelled')` and check rowCount.

### 8. LOW: expired business with `require_2fa` on and an owner not yet enrolled is locked out of the payment page
- Files: src/Helpers/helpers.php:90 (gate 1b only allows security.php and logout.php) and :102-111.
- Repro `php _bt/t3b.php`: `require_2fa + not enrolled, expired owner GET upgrade.php: 302 -> /security.php`; `POST security.php: 302 -> /upgrade.php`. Enrolment is a write, so after expiry it is refused, and upgrade.php redirects back to security.php. The owner cannot enrol or pay. Edge case (needs `require_2fa=1` with an unenrolled owner), but it is a dead end.
- Fix: put `security.php` enrolment POSTs and `upgrade.php` on the expiry write whitelist, or let gate 1b skip `upgrade.php`, `initiate.php` and `callback.php`.

### 9. LOW: public order availability is a display hold only, so it can be oversubscribed
- File: src/Models/OrderModel.php:123-130 (check happens outside any lock).
- Repro `php _bt/t5_orders.php`: `8 parallel public orders of 3 vs stock 10: accepted 8`. This matches the documented "display hold" design; confirm then refuses the extra ones and returns them to `new` with a reason. Not a ledger risk. Fix only if the owner wants a hard hold: lock the product rows in `place`.

### 10. LOW: daily digest can report an unfinished business day
- File: src/Models/NotificationModel.php:108-113 (uses calendar yesterday). In daily mode a day trades past midnight (sales are dated to the open day), so the "yesterday" digest at 00:xx covers a day still open: `_bt/t1c.php` shows a sale dated 2026-10-19 booked after midnight, digest figure includes it while the day is open.
- Fix: send the digest for the last closed business day, or for yesterday only in continuous mode.

### 11. LOW: expired staff see different outcomes on the two paths
- Old pages: staff write gets the 402 "plan has ended" notice (helpers.php Plan::endedForStaff). Kernel routes: a write redirects to upgrade.php, which answers staff with a 403 (crawl: Cashier `POST /products` 200 refresh to upgrade.php; `GET upgrade.php` 403). The rule is the same (reads open, writes closed) but the message is not. Fix: in `ImsApp::access`, send staff without `billing.manage` to the same notice.

### 12. INFO: export.php writes an audit row on GET
- public/export.php:36 logs `export.*` on every download, so a read under the read-only banner changes `tenant_audit_log` (`_bt/t3c.php`: audit rows +1 per export, CSV served 200 for expired owner and Accountant). This is the desired audit trail, not a state hole; note it so the "no writes on GET" rule is stated as "no business-record writes".

## Verified correct (with run evidence)

- Reports: 6 random multi-day, two-location, VAT-inclusive and exclusive runs (`_bt/t1_reports.php 1..6`, 41 to 67 sales each with line and order discounts, partial and write-off returns dated a later day than the sale, same-day voids, expense edits and deletes): `bad=0` every seed. Per-day and range `reconcile()` holds, P&L revenue, COGS and expenses equal the ledger, per-location ledger revenue equals completed sales minus returns for each location. FIFO lots with two cost layers were used, so COGS rounding is covered.
- Date edges: sales and returns post to the open business day in daily mode (including past midnight) and to the calendar date in continuous mode; the return of a day-1 sale posts on the later day in both the ledger and `byProduct`, so the breakdown still matches.
- Billing concurrency (`_bt/t2_pay.php`, real parallel processes): webhook plus callback on one reference, 50 of 50 trials single grant with exactly +1 year; two different references on one tenant, 50 of 50 give +2 years from the greater of now or the current expiry (expired and unexpired bases); amount or currency mismatch is refused and nothing is granted. `tenants.plan` is written only by `PaymentModel::markPaid` and the super-admin override (grep over src, public, database), plus the registration INSERT.
- Read-only after expiry (`_bt/t3_crawl.php`, expired Owner and expired Cashier, GET and POST on every `public/*.php` plus kernel routes, table checksums before and after): no GET changed any business table. Every old-page POST is refused (302 to upgrade.php for the owner, 402 for staff); kernel POSTs to /products, /categories, /tax-classes, /settings changed nothing (refresh to upgrade.php). Logout works and the payment flow (upgrade, initiate, callback) stays open. Export streams CSV for the owner and Accountant. The old-page path and the kernel path agree on the rule.
- API: `public/api/v1.php` is read-only (501 for writes), so it cannot bypass the paywall.
- PO receive (`_bt/t4_po.php`): 4 parallel receipts of 3 against a line of 10, 30 trials: always exactly 3 succeed, never over-received, on-hand total 270 as expected. Receive into a chosen location works; a foreign or other-tenant location is refused. PO line tax rate uses `TaxService::resolve` (7.50 with a default VAT 7.5 class).
- Orders: availability is net of open orders (stock 10 with a 4 order open shows 6; at 4+6 the product is hidden); 20 trials of three parallel confirms of one order give exactly one sale and stock reduced once. Catalogue with 230 orders: about 8 ms per call.
- Wizard (`_bt/t6_wiz.php`, `_bt/t6b.php`): tax class names match case-insensitively with spaces trimmed; the per-product override beats the category default; batch tracking and the supplier are applied; supplier "Acme" and "acme " produce one supplier; day mode choice is stored; a second commit says "Already on the Enterprise tier"; an injected failure (trigger on the tier update) rolls back everything (tier, batch flags, suppliers, snapshot, location, setting); 3 parallel commits, 15 trials, one success and one Main location each; re-commit after downgrade keeps the same Main location and stock (inventory 25, derived Main).
- Tokens (`_bt/t7_tok.php`): the form token changes at sign-in (9c666441 to b03dc17b) and the pre-login token cannot sign out the session; `superadmin/logout.php` on GET only redirects, POST needs a valid token.
- Integration: `FeedModel::acknowledge` links only for a business with `crm_enabled` (code read plus wavef gate 18/18).
- Wave D fixes: credit limit race `_bt/t8_credit.php` (limit 7000, sale 3000, 8 parallel, 10 customers) never admits a third sale and balance equals invoices every time; sales and returns gates are green.

## Is each design the best method?
- Ledger as the single source for totals, lines only for breakdown, with `reconcile()` as the invariant: yes. The remaining readers of the sales table (finding 5) should move to it.
- Guarded `UPDATE ... WHERE status='pending'` for payments: right idea, wrong set of source states (finding 1). A tenant-row lock plus "read expiry after the lock" is correct and tested (finding-free).
- Whitelisting read-only by HTTP method in `Auth::require`: works, and no GET writes business data. A stronger design is a per-page "writes" declaration, but the crawl shows no need today.
- Money lives in `plan` as a single column with last-write-wins: replace with a rank-aware grant (finding 2).
