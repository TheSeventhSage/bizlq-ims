# Wave C logic review (ad99385..d4c78f2)

Reviewer: independent logic review. Database: ims_wcl_test only. Scratch scripts: `_scratch/` (brute_costing.php, race.php + conc.php, day.php, qty.php, mainneg.php, misc.php, mig.php). All commands run with `IMS_TEST_DB=ims_wcl_test IMS_GUARD_DB=ims_wcl_noguard C:/xampp/php/php.exe ...`.

Gates at d4c78f2: architecture 17/17, costing 23/23, finance 11/11, day 18/18; full run_all 1761 of 1761 (ALL GREEN). ims_wcl_test dropped after the review.

## Ranked findings

### H1. Sale locks product rows in cart order, no deadlock retry (breaks plan 3.8)
- Where: src/Models/SaleModel.php:202 (`Database::beginTransaction`, not `transaction(retry:true)`), per-line `InventoryModel::postMovement` at :332 locks product then location row line by line; `Stock::lock` (ascending) is never called by the sale.
- Repro: `race.php deadlock_order 12` (4 parallel sales of the same two products, carts in opposite order). Observed: `ERR SQLSTATE[40001] 1213 Deadlock found` 16 of 48 sales; the same run with identical cart order (`race.php deadlock_order 12 same`) gives 48/48 OK. The raw SQL error text is what the cashier sees.
- Fix: in SaleModel, before the line loop call `Stock::lock($tenantId, $pids)` (ascending), then location rows; wrap the sale (and void, return) in `Database::transaction(fn, retry: true)` so a deadlock retries up to twice as plan 3.8 says.

### H2. Sale void takes no day lock and no sale lock (F-059 not covered for void; double void)
- Where: src/Models/SaleModel.php:414-426. Status read and `ReconPolicy::isLocked` run before the transaction, and the void never calls `Day::forPosting`.
- Repro A: `race.php void_vs_close 15`. Observed: void succeeded in 11 rounds; in 10 the day had closed and on-hand ended 100 while the closing record said expected 95 (void landed after the close read stock; expected figure wrong, stock moved on a closed day).
- Repro B: `race.php double_void 15`. Observed: both voids return OK in 15 of 15 rounds; on-hand 105 (should be 100), ledger revenue -5000 (should be 0).
- Repro C: `race.php void_vs_return 15`. Both OK in 15 of 15; on-hand 105 (void plus a full return restock). Plan puts the sale lock and F-050/F-051 in Wave D (Returns), so C and B are flagged as present, not Wave C regressions; A is Wave C (F-059, RV-02).
- Fix: void in one transaction: `Day::forPosting`, then `SELECT ... FROM sales WHERE id=? FOR UPDATE`, re-check status and returns inside it, then the isLocked check.

### H3. Total count (null location) can drive derived Main negative; Day close counts are blind to locations
- Where: src/Modules/Stock/Stock.php:42-43 (`$d = $t - $current` ignores stock held at other locations; `post` has the `heldElsewhere` guard, `count` has none); Day.php:73 uses it for every closing adjustment.
- Repro: `_scratch/mainneg.php`. Total 160, 60 at Shop2, Main 100. `post(-101)` is refused ("Insufficient stock at the Main Location"), but `count(30)` is accepted, delta -130, derived Main = -30. After that a sale at Main says "Available: -30". `Day::close` counting 10 gave inventory 10, Shop2 60, Main -50.
- Plan 3.11 also says expected stock at close is per location (sum of that location's movements); closing_stock_records has no location and expected is the product total.
- Fix: in `count` with null location and locations on, refuse (or clamp) when target < heldElsewhere, or make closing counts per location (record location_id on closing_stock_records and count Main as `target - heldElsewhere`).

### H4. Costing switch in continuous mode races with sales
- Where: src/Modules/Stock/Costing.php:62 only checks for an open day (continuous mode has no day rows), plan says "no day open, or at a period lock"; src/Models/SaleModel.php:197 reads the method before the transaction, so a sale in flight uses the old method after the switch committed.
- Repro: `race.php sale_vs_switch_continuous 15` (switch to fifo plus 3 parallel sale loops). Observed: FIFO lots exceed on-hand in 12 of 15 rounds (example lots 56, on-hand 55), invariant "lots == stock" broken permanently.
- Fix: in continuous mode require `period_lock_date` to cover today, or take an exclusive lock that sales share (read the method inside the sale transaction under a shared lock on the business row, switch holds it exclusive).

### M1. Average cost: sale then void is not a no-op
- Where: Costing.php:46-53 (`restoreSale` re-enters at `sale_items.unit_cost`, an integer kobo from `Money::perUnit`), SaleModel.php:362-366.
- Repro: `_scratch/misc.php` step 4. Average 10000.4166, sell 3 (cogs 30001, stored unit_cost 10000), void: average 10000.3124. In `brute_costing.php average 1200 12/13` the average moved on 93 and 83 of ~1195 operations.
- Fix: restore at the exact average at sale time. Store `avg_cost` snapshot per sale item (4 dp), or keep sale_items.unit_cost at 4 decimals.

### M2. Method switch loses stock value to integer lot cost
- Where: Costing.php:75 `(int)round((float)$cost)`; cost_lots.unit_cost is an integer.
- Repro: `misc.php` step 3. FIFO value 704 kobo, to average 100.5714 x 7, back to FIFO: 707 kobo. Worst case is 0.5 kobo x quantity (100,000 units = 50,000 kobo). Plan rule says one lot "at its cost under the old method", so value should be preserved.
- Fix: widen cost_lots.unit_cost to DECIMAL(18,4) (COGS is still rounded once per line), or open two lots (floor and ceil) so value is exact.

### M3. Opening count writes stock for products of another business or deleted products
- Where: Day.php:49-51 (`counted()` keeps any product id; no ownership check).
- Repro: `_scratch/day.php`, last block. Tenant A counts tenant B's product id: inventory row (tenant A, B's product) created at 5.0000, 1 movement and 1 opening record under tenant A. Closing is safe (iterates own products).
- Fix: intersect counted ids with the business's non-deleted product ids before posting.

### M4. Strict SQL mode is off; oversize quantities silently clamp
- Repro: `qty.php` last lines. `Stock::post(99999999999)`: inventory 9999999999.9999, SUM(movements) 10000000059.2673, so on-hand != SUM(movements). The same happens for `Day::close` with a 99999999999 count (accepted).
- Fix: cap at 999999999.9999 in `Qty::of` callers (throw), and set `sql_mode` with STRICT_TRANS_TABLES on connect.

### M5. Void restore in FIFO leaves lots != stock for legacy stock
- 045 sets Enterprise businesses to FIFO but opens no lots for stock that has none (tenant 4 in the migration run: fifo, 0 lots, on-hand 1234567.89). Sales beyond lots use the fallback with no allocation (CostLotModel.php), so void cannot restore them. Invariant "lots always equal stock" (REVAMP-LOG) holds only for data created after Wave C.
- Fix: in 045 (or the first switch) open one lot per product for the on-hand not covered by lots, at product cost.

### M6. Migration 044 fails with raw SQL on two Main locations and blocks 045-047
- Repro: `_scratch/mig.php` then `database/migrate.php` (with the test prepend). Output: `044 FAILED: ... Duplicate entry '6-1' for key 'uq_location_one_main'`; rerun fails the same way; 045-047 stay pending. Other checks in 044 (unit factors) give an actionable message; this one does not. Also `PERSISTENT` (044:12) is MariaDB-only syntax.
- Fix: pre-check duplicates with a message naming the business; use `GENERATED ALWAYS AS (...) VIRTUAL` portable form if MySQL is ever targeted.

### L1. Sequence seed trusts any numeric suffix
- 046:16. An old number like `XYZ-9999999999` seeded invoice `next = 9999999999`; the next invoice would be `INV-10000000000` (no 6-digit pad). Duplicate invoice numbers cannot occur (unique key uq_invoice_tenant_number already rejects them). Fix: match `^INV-[0-9]{1,9}$` only.

### L2. Calendar date still used where the business date is meant
- src/Models/SaleModel.php:471-486 `todayRevenue` / `todayGrossProfit` use `date('Y-m-d')` (dashboard tiles empty after midnight while the day is open); public/sales.php:723 hides the Void button unless sale_date equals the calendar date although the model allows it; public/cash_up.php:12, public/expenses.php:14, public/reports.php:8,105, public/vat_report.php:9, InvoiceModel.php:130,156 default to calendar date. Later waves own most of these, but the first two are sale paths. Verified correct: sale and return dates after midnight (`day.php`: open day 18th, calendar 19th, sale_date, ledger_date and return_date all 18th).

### L3. Smaller items
- Average stored by truncation (`bcdiv` scale 4): after 1200 operations the stored average differs from an exact rational chain by up to 0.23 kobo (negative bias, `brute_costing.php average 1200 12`). Round half up instead (it matches my independent half-up chain within 0.0005).
- Negative cycle-count target hits DB check `chk_inventory_qty` and surfaces as a raw SQLSTATE message (`misc.php` step 1). Stock::count should validate `$t >= 0`.
- Stock::post Main guard needs `Tier::feature('locations')`; after a downgrade, rows at other locations are ignored (Stock.php:30).
- Switching `day.mode` to continuous while a day is open leaves that day open forever (not guarded).
- `Costing::method` runs a settings query per movement.

## Verified correct (with run evidence)
- Costing brute test (`brute_costing.php`, 7 seeds, up to 1500 random operations each: purchases, intake, +/- adjustments, counts, sales, voids, restocked returns). simple, fifo and average: 0 failures. On-hand equals SUM(movements) at every checkpoint; FIFO remaining lots equal on-hand and match an independent lot model; COGS equals the independent model on every sale (integer kobo, 0 mismatches); average never negative and equals the independent truncation model to 4 dp; zero stock then a stock-in takes the incoming cost (`misc.php` step 5: 123.0000).
- Qty: 4,000,000 string and float conversions, 0 mismatches against exact integers (`qty.php`); 4,000 mixed movements across Main, 3 locations, transfers, dispatch, receive and cancel: inventory == SUM(movements), stock_by_location == location movements, in-transit transfers == movements at location 0, derived Main == Main movements, last `balance_after` == inventory, 0 violations (note the derived Main itself was negative here because of H3).
- Sales vs day close (F-059): 20 rounds with 3 selling processes and one close, 0 inconsistencies; expected_at_close equals final on-hand and no sale movement after close.
- Two transfers vs location delete: 25 rounds, 0 corrupt states (delete wins or refuses; losers get a generic message).
- Sequences: 6 processes, 245 committed numbers with 30% rollbacks, 0 duplicates, 0 gaps, stored next 245 (`race.php seq 60`).
- Concurrent method switches (15 rounds): final state consistent, no open lots after leaving FIFO, audits one per real change; round trip via simple resets to product cost as the plan states.
- Day: blank counts store NULL physical and variance and post no movement; counts validated (abc, -1, 1e3, 1.23456, 1,5 refused); expected is read at save time (7.0000 after a sale of 3 from 10); variance -1 posts a closing_adjustment of -1; reopen refused when a later day exists, when another day is open, and allowed for the latest day; opening twice refused; sale after close refused.
- Architecture: grep finds no writer of inventory, stock_by_location, stock_movements or financial_ledger outside Stock and Ledger.
- Migrations 041-047 on awkward data (`mig.php`): 041 keeps 1234567.89 exactly and skips columns already DECIMAL(14,4); 042 removes the stale Main stock row and keeps the real location row (10.5); 046 numbers sales 1..n per business, seeds sequences, fills ledger locations; second run reports "Up to date". Movements and ledger rows of a business with no Main location stay NULL (expected).

## Design choices
- Stock/Costing split with `Stock` as single writer and `onMove` hook: sound. Integer ten-thousandths for quantities and bcmath for average: sound, except the integer lot cost (M2) and the integer sale unit cost (M1), which are where precision is lost.
- Sequence via `LAST_INSERT_ID(next+1)` inside the transaction: verified safe; it serialises each business's sales at the commit tail, acceptable.
- Better alternative for M1/M2: keep cost per unit with 4 decimals everywhere (lots, sale items) and round only the line total once.
