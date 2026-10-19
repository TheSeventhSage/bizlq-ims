# Wave D test report (tester and findings recorder)

Build under test: `348e961` (Wave D, `3649cdd..348e961`) in worktree `_review/wd-qa`. Old code: `ad99385` in worktree `_review/wd-qa-old`.
Databases used: `ims_wdq_test` (new), `ims_wdq_old_test` (old), `ims_wdq_noguard` (tripwire guard). `ims_db` and `ims_test` were never touched. All three were dropped at the end.
Probe scripts (untracked, in `database/tests/`): `_qa_wd_http.php`, `_qa_wd_race.php`, `_qa_wd_more.php`, `_qa_wd_uom.php`, `_qa_wd_f049.php`, `_qa_wd_set.php`.

## 1. Full suite, twice

| Run | Result | Time |
|---|---|---|
| 1 | `Checks: 1790 of 1790 pass. ALL GREEN` | 371 s |
| 2 | `Checks: 1790 of 1790 pass. ALL GREEN` | similar |

The two outputs are identical line for line once timings are stripped (`diff` printed IDENTICAL). No flaky gate was seen in two runs.

Plan suites (both runs): money 20 pass / 3 fail, pay 1 / 4, race 5 / 0, rba 19 / 0, smb 8 / 1. That is 53 of 61 cases passing. The 8 failures are exactly the ones the log assigns to later waves: FIN-02, FIN-03, FIN-03b (Wave E reports), PLN-03 to PLN-06 (Wave F billing), INT-05 (Wave F). The log says "43 of 57" for the last full run, and 15 cases newly passing; 53 of 61 is consistent with that (43 + 15 = 58, minus four rewritten cases that were already counted). The case total is 61, not 57, so the log's denominator is out of date. PLN-03 gives different detail text between runs ("12 of 15" versus "15 of 15" trials) but fails in both, so it is a known failing case, not flakiness.

Note: with `IMS_GUARD_DB` pointing at a missing database, `run_all` prints "Tripwire skipped" and still passes. I created the empty guard database `ims_wdq_noguard` first; the second run did not repeat the warning problem.

## 2. Results table

Verdict key: flawless = matches the desired result with proof; flawed = does not.

| # | Tested | Desired | Actual | Verdict | Proof |
|---|---|---|---|---|---|
| 1 | Sale paid by POS, transfer, USSD, cash over HTTP as Owner | Method stored on the sale and as one tender equal to the gross | `payment_method` and one `sale_payments` row per sale, amount = gross (10750) | flawless | `_qa_wd_http.php` T-pos, T-transfer, T-ussd, T-cash |
| 2 | Unknown payment method posted | Refused or safe default | Falls back to cash silently | flawless (note) | T-bad |
| 3 | Split tender (cash 5000 + POS 5750) and a negative tender | Split stored; payments must add up; negative refused | Split stored, expected-cash delta 5000; negative tender refused "Choose how the sale was paid." | flawless | `_qa_wd_more.php` |
| 4 | Manager discount at 10% and over (10.01%, 11%), order discount 10% and 11% | At limit allowed, over refused, no PIN | 10% recorded; 10.01%, 11% refused; order discount 10% ok, 11% refused | flawless | L-Manager, L-ord10, L-ord11 |
| 5 | Cashier discount or order discount | Refused (no ability) | Refused | flawless | L-Cashier, L-ordC |
| 6 | Manager price override -10%, -11%, +50% | Within limit allowed and audited, over refused | -10% recorded with `sale.price_override`; -11% refused; +50% allowed and audited | flawless | L-Manager |
| 7 | Manager sale below cost through a -5% override | Allowed with the ability, audited | Recorded; audit `sale.price_override`, `sale.below_cost_override` | flawless | L-Manager (thin-margin product) |
| 8 | Cashier price change; Accountant sale | Refused; page blocked | Refused ("you may not change the selling price"); Accountant 403 | flawless | L-Cashier, L-Accountant |
| 9 | Owner 100% discount, 150% discount | Refused unless marked free | Refused. But the till form has no "free" control | flawed (UI gap, see F7) | L-Owner; form check printed `free-item control: NO` |
| 10 | Price override on a unit-of-measure line | Same ability and limit as any line | Cashier sold a carton (list 1200) at 700 with no ability; Manager at 41.7% below list with a 10% limit | flawed (F2) | `_qa_wd_uom.php` |
| 11 | Credit sale under, then over the customer limit | Under allowed; over refused | 107.50 allowed; second refused ("over their credit limit of 150.00") | flawless sequentially | C-1, C-2 |
| 12 | Credit limit under concurrency (2 parallel, 6 trials) | Exactly one accepted | Both accepted in 6 of 6 trials; balance 215.00 against a limit of 150.00 | flawed (F1) | `_qa_wd_race.php` |
| 13 | Limit 0 = no limit; enforcement setting off; Owner override audited | As the log says | All three hold; override wrote one `sale.credit_override` audit row | flawless | `_qa_wd_more.php` |
| 14 | Credit override from the till page | An authorised seller can override | The page has no override field and does not forward `credit_override` | flawed (F7) | sales.php:64-67; C-3 |
| 15 | `credit.sell` ability on a credit sale | Needed to sell on credit (plan 3.5) | User with only `sales.record` raised a credit sale and invoice | flawed (F4) | `_qa_wd_more.php` line "credit sale by user without credit.sell" |
| 16 | Repeated form submit (same key twice) | One sale, stock down once | One row, stock -2 once, both posts redirect to the same receipt | flawless | I-1 |
| 17 | Idempotent submit under concurrency (2 and 6 parallel, same key) | One row, all callers get the same sale | 6 of 6 trials: one row, same sale id for every caller | flawless | `_qa_wd_race.php` |
| 18 | Same key, different content | Not specified | Returns the first sale silently, even for a different basket | note (F11) | I-2 |
| 19 | VAT inclusive: list price 100.00 and 107.50 | Customer pays the shelf price, VAT inside | At 100.00: revenue 9302, VAT 698, gross 10000. At 107.50: 10000 / 750 / 10750 | flawless | V-1, `_qa_wd_more.php` |
| 20 | Inclusive sale with order discount, then three returns | Refunds add to exactly the sale | Net 27814, tax 2086, gross 29900 equal to the sale | flawless | `_qa_wd_more.php` "EXACT" |
| 21 | F-049: five 1.00 lines, order discount 0.03 | No negative share, shares add up | Old code: `[1,1,1,1,-1]`. Now: `[1,1,1,0,0]` | flawless (old fails) | `_qa_wd_f049.php` on both trees |
| 22 | Return with write-off (HTTP, Manager) | Refund money, no restock, no cost reversal | Refund net 10000, tax 750, cogs restored 0, stock unchanged | flawless | R-wo |
| 23 | Restock return, over-return, full sum (RV-16) | Cumulative shares end exactly on the line | Stock +1; over-return refused; net 40000, tax 3000 equal the line | flawless | R-rs, R-over, R-sum |
| 24 | Void after a return (F-050) | Refused | Refused; sale still completed | flawless | R-void; also plan RACE-04 |
| 25 | `returns.writeoff` ability | Needed to write off (plan 3.5) | User with `returns.create` but not `returns.writeoff` wrote off | flawed (F3) | W-1 |
| 26 | Cashier and Accountant on returns.php | Cashier has no `returns.create` by default | Cashier 403; Accountant GET 200 (read-only list through `sales.view_all`) | flawless (note) | R-Cashier, R-Accountant |
| 27 | Small shop refund, setting on, sale 2 days old (RV-15) | Refund recorded today, stock back | Recorded, dated today, stock +1; refund link shown | flawless | S-2, S-3, S-3b |
| 28 | Small shop, setting off | Refund path closed | Page 302, POST refused, no extra return row | flawless | S-4 |
| 29 | Over-return race (F-051), two Owners race (F-061) | One accepted; one Owner left | Both pass in plan_race; old code fails them | flawless (old fails) | see section 3 |
| 30 | Void against two returns at once (8 and 6 trials) | Consistent revenue and stock | 100% consistent, no stock drift | flawless | `_qa_wd_race.php` |
| 31 | Cash-up expected cash with POS and transfer sales | Cash tenders only | Expected equals cash tenders; POS and transfer excluded | flawless | K-1 |
| 32 | Cash-up: drawer expense, float, void, cash refund | Float + cash - refunds - drawer expenses; voids drop out | Expense -3000, float +500000 respected, void returns expected to the start | flawless | K-2, `_qa_wd_more.php` |
| 33 | Cash-up page shows its parts | Breakdown shows float and drawer expenses | Page shows only sales, receipts, refunds; float and expenses missing, so parts do not add to "Expected" | flawed (F6) | page grep: `mentions float: NO` |
| 34 | Expenses from the page: bank versus drawer, location | Choose source and location (plan S6) | Page has no field: every expense is "drawer" with no location | flawed (F5) | expenses.php:30; K-2 |
| 35 | Main-location cash-up with a drawer expense | Included | Expense (NULL location) counted for all locations, excluded for Main: 5000 versus 0 | flawed (F5) | `_qa_wd_set.php` |
| 36 | Settings page lists the new settings | Opening float, later-day refunds, VAT inclusive, credit limit enforcement | All four labels present | flawless | `_qa_wd_set.php` |
| 37 | Earlier fixes, Waves A, B, C | Still hold | Full suite green twice (wavea, golden, guard, rbac, costing, day, catalog gates all pass) | flawless | run1/run2 |
| 38 | Quantity inputs with `step="0.01"` (Wave C known gap) | Gap noted | Down from 8 to 7: `returns.php` fixed; still open: `sales.php:435`, `transfers.php:64`, `inventory.php:317` (delta), `cycle_count.php:88`, `stock_intake.php:87`, `batches.php:71`, `purchase_orders.php:197` | known gap (F9) | grep |
| 39 | House rules: native dialogs | None in new code | None found in the Wave D diff | flawless | `git grep alert(/confirm(/prompt(` on added lines: 0 hits |
| 40 | House rules: comments | One line, 7 to 10 words | Eight violations and one multi-line docblock | flawed (F8) | see F8 |

## 3. Closures proven against the old code (`ad99385`)

New gates and plan files were copied into the old worktree and run against a database migrated only to the old migrations.

| Closure | Old code | New code |
|---|---|---|
| F-049 negative share | line discounts `[1,1,1,1,-1]` | `[1,1,1,0,0]` |
| F-051 over-return race | RACE-01 FAIL: "returned 8 of 5; stock 13 from 10" | PASS: "returned 4 of 5; stock 9 from 10" |
| F-061 last Owner | RACE-03 FAIL: "active Owners left 0" | PASS: "active Owners left 1" |
| F-050 void after return | RACE-04 FAIL: "void allowed; stock 24 (true 14)" | PASS: "void refused" |
| RV-16 cumulative refunds | RET-01 FAIL: "refunded net 60, tax 6" | PASS |
| RV-14 write-off | gate R2 FAIL: "cogs_restored 400", stock goes back | PASS |
| RV-15 later-day refund | RET-03 FAIL: "returns page: status 302" | PASS |
| RV-04 tenders | SAL-07 FAIL: "payment_method is NULL" | PASS |
| RV-07 VAT inclusive | SAL-05 FAIL: "no setting" | PASS |
| RV-12 limits | SAL-06a and SAL-06b FAIL: "recorded silently" | PASS |
| RV-13 credit limit (sequential) | CUS-01 FAIL: "credit sale recorded" | PASS |
| RV-05 expected cash | CSH-01 FAIL: "system expects N98,000.00" | PASS |

Weaknesses in the proof:
- Returns gate R1 ("three thirds") passes on the old code too, so the claim that every gate is written to fail without its rule is not true for RV-16 in that gate. The plan case RET-01 does fail on old code, so the closure itself is proven.
- The salesmod gate crashes on the old code (unknown column `vat_inclusive`), so it proves only that the schema is new. The sales closures are proven by the plan cases above, not by that gate.
- No gate or plan case runs two credit sales at once against a limit. That is why F1 was missed.

## 4. Regressions against the old pages and sale flow

- A sale for a UoM product no longer goes through the same checks as a plain line (F2); that is a gap, not a regression.
- The till now hard-refuses what it used to record: a Manager price change over 10%, any Cashier discount or price change. This is by design (RV-12). The refusal message shows as a flash on the sales page and the form values are lost.
- The Returns menu entry now needs `returns.create` instead of `sales.void`. A migration (037a) maps `sales.void` to `returns.create`, so existing roles keep access. Default Cashiers cannot do returns (403); this matches plan 3.5.
- Voided-sale view: the "Void Sale" button (`public/sales.php:732`) is still offered after a return exists; the server refuses with a message (F10).
- The sale receipt and detail pages do not show how the sale was paid (F10).
- Old expenses were all migrated to `paid_from = 'bank'` (the column default), so history does not change cash-up figures. New expenses default to "drawer", with no way to choose.
- A small shop with the later-day setting off has no refund path at all, same day included (the old behaviour for small shops).
- No regression found in small-shop sales: tax and discounts stay off, the POS tender stores, refunds restock.

## 5. Ranked flaws

### F1 (high) Credit limit is not safe under concurrency (RV-13 "under the customer lock")
- File: `src/Models/SaleModel.php:305-306`. The row is locked with `SELECT credit_limit ... FOR UPDATE` and then `CustomerModel::balance()` (`src/Models/CustomerModel.php:32`) reads invoices with a plain `SELECT`. The transaction's snapshot was taken before the lock wait, so the second seller still sees the old balance.
- Reproduction: `IMS_TEST_DB=... php database/tests/_qa_wd_race.php`. Customer limit 150.00, credit sale 107.50, two parallel processes. Result in 6 of 6 trials: both accepted, balance 215.00. With six parallel sellers, 3 to 6 were accepted.
- Fix: read the balance with `FOR UPDATE` (or `LOCK IN SHARE MODE`) after taking the customer lock, or sum the invoices in the same locking statement. Add a parallel credit test to the gates and plan (RACE-05 only tests invoice numbers).

### F2 (high) Unit-of-measure lines skip the price-override ability and limit (RV-12)
- File: `src/Models/SaleModel.php:244`: `$item['price_pct'] = (!$uomId && ...)`. With a UoM the price change is set to 0, so `SalePolicy` never sees it.
- Reproduction: `php database/tests/_qa_wd_uom.php`. As Cashier (no `sales.price_override`) a carton listed at 1200.00 sold at 700.00 (cost 600.00): `success: true`. Same without UoM is refused. Manager 41.7% below list also passes (limit 10%). Only the below-cost rule still applies.
- Fix: compare the typed unit price with `selling_price x factor` for UoM lines and pass that percentage to `SalePolicy::check`.

### F3 (medium) `returns.writeoff` is never enforced
- Files: `src/Modules/Returns/Returns.php:27,44` and `public/returns.php:15` read `write_off` from the form with no ability check. The key exists only in `RoleModel.php:19` and the abilities migration.
- Reproduction: custom role with `sales.record`, `returns.create`, `sales.view_all`; POST a return with `lines[id][write_off]=1`. The return row has `disposition = write_off` (`_qa_wd_http.php` W-1). A write-off reverses revenue with no stock back, so it is the riskier choice.
- Fix: in `Returns::record` (or the page) throw unless `Permission::can('returns.writeoff')` when any line is written off; hide the checkbox for users without it.

### F4 (medium) `credit.sell` is never enforced
- File: `public/sales.php:64-67` and `SaleModel.php:163`; no `Permission::can('credit.sell')` anywhere in `src` or `public`.
- Reproduction: user whose role has only `sales.record` creates a sale with `customer_id` and `credit => true`: success with invoice #107 (`_qa_wd_more.php`).
- Fix: refuse a credit sale without `credit.sell` in `SaleModel::create`.

### F5 (medium) The expenses page cannot say bank or drawer, or the location, so cash-up is wrong for bank-paid and per-location expenses
- Files: `public/expenses.php:30` calls `ExpenseModel::create(...)` with no source or location; `src/Models/CashUpModel.php:34-37` filters drawer expenses by `location_id = ?`, while sales use Main-owns-NULL (`locationFilter`, lines 53-61).
- Reproduction: any expense through the page is `paid_from=drawer, location_id=NULL` (K-2). Rent paid by transfer therefore lowers expected cash. With two locations, an expense of 50.00 shows in the all-locations figure (-5000) and not in Main's (`_qa_wd_set.php`: all `-5000`, main `0`).
- Fix: add the "paid from" and location fields to the expense form now, or default the page to bank until they exist; make the drawer-expense location filter use the same Main-owns-NULL rule.

### F6 (medium/low) Cash-up page hides float and drawer expenses
- File: `public/cash_up.php:146-151`, and the restricted-user sum at `:86`. The breakdown shows only sales, receipts and refunds, so with a float or drawer expense the parts do not add to the "Expected" figure. The number is right; the display is not.
- Fix: add "Opening float" and "Drawer expenses" tiles and include the new keys in the `$b` array at line 86.

### F7 (low) Overrides that the rules rely on cannot be reached from the till
- No "free item" control on the sale form (`SalePolicy.php:26,35` need `free`), so a 100% discount can never be completed on the page. No credit-override field (`sales.php:64-67`). Separately, a price of 0 (Owner, with `sales.below_cost`) records a free sale with only an audit entry, so "a 100% discount must be marked free" can be bypassed by typing price 0 (`_qa_wd_uom.php`, "Owner price 0").
- Fix: add both controls; treat price 0 like a 100% discount in `SalePolicy`.

### F8 (low) Comment rule: one line of 7 to 10 words
Added by Wave D (word counts by hand):
- `src/Models/CashUpModel.php:27` (14 words)
- `src/Models/SaleModel.php:142` (12), `:267` (11), `:311` (11)
- `src/Modules/Sales/SalePolicy.php:8` (14) and the multi-line docblock at `:11-14`
- `database/tests/plan/plan_smb.php:8` (14)
- `database/tests/salesmod_scenarios.php:2` (11)
- `database/migrations/048_return_disposition.sql:1` (14)
No native `alert`, `confirm` or `prompt` was added. Fix: shorten or delete.

### F9 (low, known gap) Quantity fields still `step="0.01"`
Seven remain (down from eight; `returns.php` is fixed): `public/sales.php:435`, `public/transfers.php:64`, `public/inventory.php:317`, `public/cycle_count.php:88`, `public/stock_intake.php:87`, `public/batches.php:71`, `public/purchase_orders.php:197`. The till (`sales.php:435`) matters most: the server sells 0.001 kg (UOM-02) but a browser refuses it. Fix: `step="0.0001"`, plus a gate that greps served forms.

### F10 (low) Small UI gaps
- "Void Sale" is still shown on a sale that has a return (`public/sales.php:732`); the server refuses it.
- The sale detail and receipt do not show the payment method or tenders.

### F11 (low) The idempotency key is not tied to the user or the basket
`SaleModel.php:142-145` returns the first sale for any later submit with the same key, even with different items (I-2). It is silent, so a stale form can look like a successful new sale.

### Notes, no action needed now
- A cash refund of a POS-paid or credit sale still lowers the drawer: the refund method is only cash or credit note (plan S2 widening not built).
- The Accountant can open the returns list (`sales.view_all`); creating one is refused.
- The returns gate and the log say the Returns "sale lock" is proven; it is, by RACE-01 and my void-versus-return race (8 of 8, 6 of 6 clean).
