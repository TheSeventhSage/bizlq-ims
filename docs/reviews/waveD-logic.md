# Wave D logic review (commits 3649cdd..348e961 plus 4fec2bf)

Reviewer: independent logic reviewer. Worktree `_review/wd-logic` (detached at 348e961). Database `ims_wdl_test` only (dropped at the end).
All scripts are in `docs/reviews/waveD-tests/`. Run each with `IMS_TEST_DB=ims_wdl_test IMS_GUARD_DB=ims_wdl_noguard C:/xampp/php/php.exe <script> [args]`.

## Ranked findings

| # | Severity | Finding | Where |
|---|---|---|---|
| 1 | High | Two concurrent voids of one sale both succeed: stock restored twice, revenue reversed twice | SaleModel.php:447 (status read) vs :462 (lock) |
| 2 | High | Credit limit is not held under concurrency: 3 parallel credit sales of 107.50 against a 150.00 limit all succeed | SaleModel.php:306 |
| 3 | High | A credit sale can be refunded in cash while its invoice stays unpaid (cash out, customer still owes) | Returns.php (no check), ReturnModel.php:68 |
| 4 | Medium | Void breaks plan 3.8 lock order, has no day lock and no retry: deadlocks with returns, and can post into a day that is being closed | SaleModel.php:459-471 |
| 5 | Medium | Sale create locks products in input order, not ascending id, and never retries: opposite-order baskets deadlock and the user sees raw SQL | SaleModel.php:218, :361 |
| 6 | Medium | A UoM line bypasses the price-override ability and limit entirely | SaleModel.php:244 |
| 7 | Medium | `returns.writeoff` is defined and granted but never checked; any `returns.create` holder can write off | Returns.php:27, :44; ReturnModel.php:57 |
| 8 | Medium | Inclusive-mode return rounding does not follow plan 3.11 (plan example gives 333, plan says 334) | Returns.php:53-54 |
| 9 | Medium | The sale-page preview still uses the old split and ignores `vat_inclusive` and the default tax class | public/sales.php:541-585, TaxModel::rateForProduct |
| 10 | Medium | Discount and price limits stack: a Manager with 10% limits sells 27.1% below list | SalePolicy.php:20-42 |
| 11 | Medium | UI cannot send the `free` flag or `credit_override`; expense page cannot choose drawer or bank or location | public/sales.php:40-52, public/expenses.php:30 |
| 12 | Low | Main drawer expected cash ignores drawer expenses with no location; receipts and float are not per drawer | CashUpModel.php:34-48 |
| 13 | Low | An empty basket or zero-quantity line creates a sale and burns a receipt number | SaleModel.php:create |
| 14 | Low | Two credit-note returns of one sale can fail spuriously (stale invoice read, no customer lock) | Returns.php:73, InvoiceModel.php:178 |
| 15 | Low | A zero-value credit-note return is refused, the same return as cash is allowed | CreditNoteModel.php:24 |
| 16 | Low | SalePolicy returns early when there is no actor (CLI and tests only; every web path has a session) | SalePolicy.php:17 |
| 17 | Low | Audit rows for sale.create, sale.void, return.create are written after commit (plan 3.8 says inside) | SaleModel.php:429, :501; ReturnModel.php:77 |
| 18 | Low | Returns have no idempotency key (double submit of a partial return refunds twice) | Returns.php |

### 1. Double void (High)
Cause: `SaleModel::void` loads the sale and checks `status === 'cancelled'` at :447 before the transaction; at :462 it takes the row lock but never re-reads the status. The second void waits, then runs the whole body again.
Reproduce: `t3_conc.php voidvoid 5`
```
round 0: ok=2 fail=0 stock +8 (should be +4) ledger net=-40000 (should be 0) VIOLATION   (5 of 5 rounds)
```
Fix: inside the transaction `SELECT status FROM sales WHERE id=? FOR UPDATE`, and return "Sale already cancelled" if it is not `completed`.

### 2. Credit limit breached by parallel sales (High)
Cause: the default isolation is REPEATABLE READ. The snapshot is taken at the first plain read in the transaction (`ProductModel::find`, :219). `FOR UPDATE` on the customer at :305 waits correctly but `CustomerModel::balance` (plain SELECT) then reads the old snapshot, so the invoice the first sale committed is invisible.
Reproduce: `t3_conc.php credit 4`
```
round 0: ok=3 fail=0 balance=32250 limit=15000 each=10750 LIMIT BREACHED   (4 of 4 rounds)
```
Verified fix (temporary patch, reverted): read the balance with a locking read after the customer lock (`SELECT COALESCE(SUM(total-amount_paid),0) FROM invoices WHERE customer_id=? AND tenant_id=? AND status IN ('unpaid','partial') FOR UPDATE`). Result with the patch: `ok=1 fail=2 ... balance=10750 ... OK` in 3 of 3 rounds. A locking read is a current read, so it is the exact method; moving the lock before the first read would also work but is fragile.

### 3. Cash refund of an unpaid credit sale (High)
Reproduce: `t4_policy.php` section P8.
```
customer balance after credit sale          10750
cash refund of an UNPAID credit sale        {"success":true,...} balance now 10750 cash refunds on drawer 22501
```
The customer keeps owing 107.50 for goods that came back and the drawer pays out 107.50. Fix: for a sale with an open invoice, refuse the cash method (or force a credit note, which reduces the invoice); cap the cash refund at what was actually paid.

### 4. Void: lock order, day lock, retry (Medium)
- Plan 3.8 order is day, products, customer, sale. Return does products then sale; void does sale (:462) then products (:471). `t3_conc.php retvoid 6`: void lost by deadlock in 3 of 6 rounds, with the raw message `SQLSTATE[40001] ... Deadlock found`. State stayed consistent (OK in 6 of 6), but the cashier sees SQL text and the void does not retry (it uses `beginTransaction`, not `Database::transaction(retry: true)`).
- Void never calls `Day::forPosting`. `t3_conc.php closelock 1`: sale and return wait on an uncommitted close; void runs through (`void RAN THROUGH ... {"success":true}`). `t3b_voidclose.php`:
```
close recorded expected=95 at close; void result: {"success":true}
sale status now: cancelled; day status: closed
stock now: 100.0000 (closing record expected 95.0000)
```
So a void racing a close lands after the closing count, which is the F-059 problem the day lock was meant to stop (`ReconPolicy::isLocked` is checked before the transaction only).
Fix: run void in `Database::transaction(retry: true)`: `Day::forPosting`, `Stock::lock(products asc)`, then the sale `FOR UPDATE` and the status re-check (finding 1).

### 5. Sale create deadlocks (Medium)
Reproduce: `t3_conc.php order 6`: four parallel sales over products A,B in orders AB, BA, AB, BA.
```
round 0: ok=2 fail=2 [SQLSTATE[40001]: Serialization failure: 1213 Deadlock found ...]   (6 of 6 rounds)
```
`SaleModel::create` posts movements in input order and uses `Database::beginTransaction` with no retry. Fix: `Stock::lock($tid, all product ids)` right after `Day::forPosting` (ascending), and `Database::transaction(..., retry: true)`.
Oversell is safe: `t3_conc.php oversell 6` gives `ok=1 fail=2 ... stock=0 OK`.

### 6. UoM price override bypass (Medium)
`SaleModel.php:244` sets `price_pct` to 0 whenever a UoM is used, so SalePolicy never sees the change.
Reproduce: `t4_policy.php` section P2.
```
Cashier sells a carton (list 120000) at 30000, no price_override ability   [true,null]
same price cut on a plain unit, Cashier                                    [false,"Item: you may not change the selling price."]
Manager carton at 75% below list (limit 10%)                               [true,null]
```
Fix: compare the typed price to `selling_price * factor` for UoM lines (the list price per carton is the base price times the factor).

### 7. `returns.writeoff` not enforced (Medium)
`grep -rn writeoff src public` finds only the role seed (RoleModel.php:19). `t4_policy.php` P6: a role holding only `returns.create` (`has returns.writeoff? no`) records `{"success":true,...}` with `write_off => true`. Plan 3.5 lists `returns.writeoff` as an ability. Fix: in `Returns::record`, if any line has `write_off` and `Permission::can('returns.writeoff')` is false, refuse; audit write-offs. Also line 27 takes the flag of the last duplicate line for a repeated `sale_item_id` (read, not run).

### 8. Inclusive-mode return rounding (Medium)
Plan 3.11: in inclusive mode the share is worked on gross and tax, net = gross - tax; for gross 1,001, tax 70, 3 units "returning 1 must refund 334, not 310 + 23 = 333". The code works on net and tax separately (Returns.php:53-54).
Reproduce: `t4_policy.php` P7, inclusive sale of 0.3 x 3337 (gross 1001, tax 70), three returns of 0.1:
```
refund_gross of each third (plan says 334,334,333)    [333,335,333]
```
The total is exact (1001). Each return can be off from the true share by up to 1.9 kobo. `t7_return_share.php` (200,000 random sales, 540k returns):
```
worst |refund - exact share| current=1.913 kobo plan=0.999 kobo; returns off by >1 kobo: current=29047 plan=0; plan negative net=1
```
The plan method is strictly better. Fix: in inclusive mode use `gross share = ratio(gross, done+q, sold) - gross_so_far`, `tax share` as now, `net = gross - tax`, and clamp net at 0 (the one negative case in 200,000 is a gross of a few kobo). Needs gross per line (`line_revenue + tax_amount` in inclusive mode).

### 9. Page preview out of step with the server (Medium)
`public/sales.php:541-585` "mirrors" the old algorithm: last line takes the remainder, tax always added on top, no `vat_inclusive` anywhere in `public/`, rate from `TaxModel::rateForProduct` which ignores the default class and kinds.
Reproduce: `t8_preview.php`: `page preview rate (TaxModel::rateForProduct): 0%  server rate (TaxService::resolve): 7.5%`.
Effect: the cashier and the customer see a total that differs from what is charged; in inclusive mode the preview adds VAT on top of a shelf price the server treats as final (the FCCPC point the plan makes). Fix: emit `vat_inclusive` and `TaxService::resolve` rates to the page and port `Pricing::price` (same split and rounding), or call a small JSON endpoint that runs `Pricing::price`.

### 10. Limits stack (Medium)
`t4_policy.php` P1: Manager (10% line, 10% order, 10% price override): price 9000 of 10000, line discount 900, order discount 810 is accepted, revenue 7290 (27.1% below list). Each mechanism is checked on its own. Fix (needs the owner's decision): check the combined discount against list (list - final net) / list against the discount limit, and count a price cut as part of it.

### 11. UI gaps (Medium)
`public/sales.php:40-52` builds items with product, quantity, price, discount, uom only: there is no `free` flag, so a 100% discount can never be saved from the page (even by the Owner), and `credit_override` is never sent, so the audited override cannot be used. `public/expenses.php:30` calls `ExpenseModel::create` without `paid_from` or location: every expense entered on the page reduces the drawer (default 'drawer') even when paid by bank. The log admits the pages come in Phase 5, but until then the rules are unreachable and the cash-up is wrong for bank expenses.

### 12. Cash-up details (Low)
`t5_cashup.php 2` (60 random sales with split tenders across Main, Branch and null location, voids, cash and credit-note returns, drawer and bank expenses, receipts, a sale of an earlier day): cash sales, refunds, tenders, voids and earlier days all match the independent tally. Differences found:
```
main    ... "drawer_expenses":700 ... independent 1000 (a 300 drawer expense with no location)
```
The sales filter treats a NULL location as Main (`locationFilter`) but the expenses filter at :34-37 does not. Receipts are tenant-wide only (`$receipts = $locationId ? 0 : ...`, no `customer_payments.location_id`, plan S2), so drawer figures omit them; the float is added in each drawer and once in the tenant-wide figure; pay-ins, drops and supplier payments are not built (log says so). Fix: reuse the NULL-as-Main rule for expenses; add `customer_payments.location_id`.

### 13. Empty sale (Low)
`t4_policy.php`: `empty basket accepted? {"success":true,"sale_id":797}` and the same for a zero-quantity line. The page guards it (`public/sales.php:78`), the model does not. Fix: refuse an empty basket or any line with quantity <= 0 in `SaleModel::create`.

### 14. Spurious credit-note failure (Low)
`t3_conc.php retcredit 4`: two parallel credit-note returns of one credit sale after a part payment: `ok=1 fail=1 [Payment exceeds the outstanding balance of 7.50.]` in 4 of 4 rounds; serially both succeed and the second leaves standing credit. Cause: `allocateInTransaction` reads the open invoices without a lock (InvoiceModel.php:178) and `Returns::record` takes no customer lock, which plan 3.8 requires (day, products, location, customer, sale). Safe (rolls back, no corruption). Fix: after reading the sale, lock the customer row, then the sale, and read open invoices `FOR UPDATE`.

### 15. Zero-value credit note (Low)
`t4_policy.php` P9: credit-note return of a free item `{"success":false,"error":"Credit note amount must be greater than zero."}`, the cash return of the same item succeeds. Fix: skip issuing a note when the refund is 0.

### 16 to 18 (Low)
- 16: `SalePolicy.php:17` returns `[]` with no actor. Confirmed bypass in `t4_policy.php` P5 (`price 1 kobo, discounts [true,null]`). Callers: `public/sales.php:82` and `OrderModel::confirm` (:229), both signed in. Safe today; make it fail closed (refuse unless an explicit system flag is passed).
- 17: three audit calls after `Database::commit()`.
- 18: a double click on a partial return records two returns; sales have `idem_key`, returns do not.

## Lock order against plan 3.8 (read from code, confirmed by runs)
- Sale create: day (shared) -> customer -> products in input order (not ascending) -> location rows -> sequence last. Plan: day, products ascending, location, customer, sale, invoice, sequence. The customer lock is early and products unsorted (finding 5).
- Return: day -> products ascending -> sale -> (invoice for credit notes) -> sequence. Missing: customer lock (finding 14). Retried (`retry: true`).
- Void: sale -> products, no day lock, no retry (finding 4).
- Owners: user rows ascending then count: correct.

## Verified correct (with runs)
- Pricing and sale totals: `t1_baskets.php`: 295 + 390 baskets (seeds 1 and 4; seeds 2 and 3 crashed at start-up on an unrelated test-harness deadlock in `roleBusiness`), both VAT modes, 5 tax classes (7.5, 5, 12.34, exempt, zero-rated, default), random line and order discounts including over-clamp, UoM lines, free flags, split prices. All 685 accepted baskets: `failures=0` against an independent bcmath implementation of line, order split (largest remainder) and VAT; header equals sum of lines; gross = revenue + tax; list - discount equals net (exclusive) or gross (inclusive); no negative line; COGS exact; ledger revenue and COGS equal the sale; tenders equal gross; stock per product exact; total ledger revenue equals total sales revenue. Refusals (15) were free-item or below-cost rules, as intended. (Costing was FIFO, the Enterprise default; `t2` also ran simple and average.)
- Cumulative returns: `t2_returns.php 120 7 {simple,fifo,average}`: 111 sales each, 453 partial returns each (1,359 in all, restock and write-off mixed, cash and credit note, both VAT modes, discounted lines, free lines): `failures=0`. Per line never above sold revenue, tax or cost; fully returned lines end exactly on line revenue and tax; restored cost equals `ratio(line_cogs, restocked qty, sold)`; header equals lines; ledger revenue and COGS equal sale minus returns; credit notes equal credit-note refunds; stock equals before - sold + restocked; inclusive full refund equals the sale gross; an over-return after full return is refused (111 of 111).
- Returns vs returns (`t3_conc.php ret 6`): 6 workers x 2 on a 10-unit line: exactly 5 succeed, returned = 10, net = line revenue, every round.
- Same-key duplicate submit (`idem 6`): 8 workers: one sale row, one id returned to all, every round.
- Two Owners deactivating each other (`owners 6`): exactly one succeeds, one Owner stays active, every round.
- Last unit sold three times (`oversell 6`): one wins, stock 0, never negative.
- Return vs void keeps state consistent when both are attempted (no both-win, ledger and stock agree, 6 of 6), apart from findings 1 and 4.
- Sale vs day close: sale and return wait for the day lock held by a close; they never post to a closed day.
- SalePolicy boundaries (`t4_policy.php` P3, P4): Manager exactly 10% line discount passes, 10.01% refused; price 10% below passes, 10.01% below refused; price above list passes with the ability; order discount exactly 10% passes, over refused; 100% line discount needs the free flag; Cashier has no discount or price ability; custom role limits of 0 and 5 respected; below-cost needs its ability; the free flag lets a zero price through. Orders confirm goes through `SaleModel::create`, so the policy applies (inferred from the code path and the same policy result, not run through `OrderModel`). A confirm whose stored price now sits below list is treated as a price override and may be refused for the confirmer (inferred).
- Cash-up (`t5_cashup.php`): see finding 12; everything else in the formula matched, including POS, transfer and USSD tenders left out, voided sales out, earlier-day sales out, cash refunds in by return date, credit-note refunds out, bank expenses out.
- Gates on the test database: salesmod 19/19, returnsmod 10/10, cashup 32/32.
- Migrations 048 and 049 on awkward old data (schema rolled back, rows inserted, migrate run twice): cash credit and cancelled and zero-total sales got no wrong tender; one cash tender per completed cash sale (no duplicates on rerun: `dup_tenders 0`, second run `Up to date`); old return lines default to `restock` (right, all earlier returns restocked); old expenses default to `bank` (so history does not touch the drawer). Notes: a legacy sale with `payment_method` already set to 'card' or 'split' gets a cash tender regardless (cannot occur in v1 data, the column was reserved NULL); cancelled legacy sales get `payment_method = 'cash'` cosmetically; the file is not transactional but every step is guarded and rerunnable.

## Design choices
- Order discount by largest remainder before tax, in both modes, through `Pricing`: correct and exact (matches the independent split in 685 baskets).
- Idempotency by unique `(tenant_id, idem_key)` with a pre-check and a duplicate-key fallback: correct under 8-way parallel submit. Keep.
- Cumulative return shares on net and tax: correct for exclusive; for inclusive use the plan's gross method (finding 8, measured better).
- Credit limit through a customer row lock is the right method, but only with a current read of the balance (finding 2).
- Wrapping void in the same use-case shape as return (day, products ascending, sale, retry) is the best method and removes findings 1, 4 and the deadlock.
