# Wave C test and findings record

Tested: commits `ad99385..d4c78f2` (worktree `_review/wc-qa`, detached at `d4c78f2`). Old code for comparison: `45854f3` in a second worktree (`wc-qa-old`), its own database `ims_wcqold_test`. Databases used: `ims_wcq_test`, `ims_wcqold_test`, `ims_wcqmig_test` (a copy of the old database, migrated to prove the migrations on data). `ims_db` and `ims_test` were never touched (`IMS_GUARD_DB=ims_wcq_noguard`, so the tripwire was skipped by design). Raw outputs and every probe script are in `docs/reviews/waveC-probes/`.

Verdicts: **flawless** = behaves as the desired result says, proved by a real run. **flawed** = does not, or only partly. **info** = observation, no defect.

## 1. Full suite, twice

| Run | Result | Plan cases (pass / fail) |
|---|---|---|
| 1 (`run_all --plan`) | 1761 of 1761, ALL GREEN | money 10/13, pay 1/4, race 2/3, rba 19/0, smb 6/3 = **38 / 23** |
| 2 | 1761 of 1761, ALL GREEN | identical to run 1 (diff of both outputs, timings removed, is empty) |
| Old code `45854f3` | 1668 of 1668 | money 8/15, pay 1/4, race 0/5, rba 19/0, smb 5/4 = **33 / 28** |

Plan-case movement old to new: newly passing **RACE-02, RACE-05, DAY-04, DAY-05, DAY-06** (five). REVAMP-LOG says four (37 pass, 24 fail) and omits DAY-05 (old: "sales allowed: false"; new: true). Measured 38 / 23. Info (F14).

Still failing and not Wave C's (SAL-05..07, CSH-01, FIN-02/03, CUS-01, RET-01/02, PLN-03..06, RACE-01/03/04, RET-03, INT-05): unchanged. Two still failing cases touch Wave C: UOM-02a/b (the case creates a gram unit with factor 0.001, which the Wave B whole-factor rule F-060 now refuses, so it sells 1 kg; the stock ledger itself keeps 9.9990, see RV03-a; the case needs rewriting for the whole-factor model) and CAT-03 (a small shop on the default `simple` method costs at today's cost price, by the owner's decision; it passes once the shop picks FIFO, SMB-b/SMB-d).

Flakiness: runs 1 and 2 agree. In isolation, `plan_race` RACE-02 failed 1 of 5 unmutated runs ("close finished -0.06s after the sale", a timing comparison; sale and close both reported ok). The old code also printed -0.06s. See F11.

## 2. What was tested

Tests marked "old fails" were run against `45854f3` and failed there; they pass now.

### Stock (RV-03, S14, F-053, F-054)

| ID | What | Desired | Actual | Verdict | Proof |
|---|---|---|---|---|---|
| RV03-a..c | 10 - 0.001, then - 0.0001 | 9.9990, 9.9989; movement stores -0.0001 | 9.9990, 9.9989, -0.0001. Old: 10.00, 10.00, 0.00 | flawless (old fails) | `probe_core.php` |
| RV03-d | 600 random 4-decimal moves | on hand = exact integer sum = sum of movements | 1009.1354 = 1009.1354 = 1009.1354. Old: on hand 1009.12, movements 1009.08 (drift) | flawless (old fails) | `probe_core.php` |
| RV03-g | every quantity column DECIMAL(14,4) | all, `reorder_level` too (PLAN S1, line 504) | all but `products.reorder_level int(10) unsigned` | **flawed** (F10) | `probe_core.php` |
| RV03-f | `fmt_qty` | 4 decimals, zeros trimmed | `9.9989`, `1,234.5`, `18`, `-0.0001` | flawless | probe |
| RV03-h | forms accept 4 decimals | inputs accept `0.001` | server accepts (CYC-a 7.5001, INV-c -0.0005, TRF-a 1.2345, SALE-a 0.2500). Browser blocks: 8 forms still `step="0.01"` | **flawed** (F6) | `probe_http.php`, `probe_http3.php`, grep below |
| RV03-i | 4-decimal display | every page | opening, closing, inventory list, sale view, transfers, movements show it. Movement summary tile "Total out" shows `0.00` for a -0.0003 movement | **flawed** (F6) | `probe_http3.php` |
| S14-a/b | every movement names its location | no NULL; transfer legs name Main and Branch | 0 NULL; legs 31 and 32. Old: 605 NULL; leg Main = NULL | flawless (old fails) | `probe_core.php` |
| F054-a | no stored Main row | none | 0 rows; migration 042 on the copy: 614 NULL movements to 0, Main rows 0 | flawless | `probe_core.php`, `migcheck.php` |
| F054-b | upgrade wizard writes no Main row | none | new `tier_upgrade_scenarios.php` run against old code: 25/27 (wizard stored `{"150":"40.00",...}`); new code 27/27 | flawless (old fails) | run on `wc-qa-old` |
| F053 | two concurrent instant transfers of 4 from stock 5, 8 trials, 2 real processes | never over-allocated | new: 0 of 8 over-allocated (loser: "Only 1 available at Main"). Old: 3 of 8 over-allocated (branch held 8 of 5) | flawless (old fails) | `probe_race.php` |
| ARCH | single writer | a rogue `UPDATE inventory` in `src/Models` fails the gate | architecture 15/17 with the rogue file; 17/17 without | flawless | mutation run |

### Costing (RV-17, F-055)

| ID | What | Desired | Actual | Verdict | Proof |
|---|---|---|---|---|---|
| F055-a..d | FIFO: intake with cost, found stock, loss, oldest lot consumed | each stock-in a lot; lots = stock | lots 10, 15, 12 (= on hand 12), oldest lot 7 left. Old: no lots at all | flawless (old fails) | `probe_core.php` |
| RV17-a | stock bought at N300 keeps cost after cost price rises to N800 | COGS 30000 | 30000. Old: 80000 | flawless (old fails) | `probe_core.php` |
| F055-e..g | count gain, restocked return | lot at cost entered / original unit cost; lots = stock | lots 11 = 11; return lot 30000; 12 = 12 | flawless | `probe_core.php` |
| AVG-a..d | weighted average | 150.0000; 143.6086 (4 dp, truncated); COGS 3303; from zero the incoming cost | exactly that | flawless | `probe_core.php` |
| AVG-e | void puts stock back at the cost it left at | average (5x300 + 23x143.6087)/28 = 171.5357 | 171.8571 (restored at integer 144, so 3312 re-enters where 3303 left) | **flawed** (F7) | `probe_core.php` |
| SW-a..c | switch rules | refused with a day open; closes lots, opens one per product at old cost | refused with "Close the business day..."; average to FIFO opened one lot at 172 for 30; FIFO to average closed it | flawless | `probe_core.php`, HTTP SET-c/SET-d |
| SW-d | `switchTo` outside a transaction | refused or guarded | runs (its `FOR UPDATE` does nothing); only `SettingsService` calls it, inside a transaction | flawed (F13, Low) | `probe_core.php` |
| COST-a | Enterprise with no setting | FIFO; others simple | fifo; migration 045 on the copy: 5 Enterprise businesses set to FIFO | flawless | `probe_core.php`, `migcheck.php` |
| MIG-045 | existing FIFO businesses stay true | lots = stock after migration | 2 products differ (stock that never had a lot) | **flawed** (F9) | `migcheck.php` |
| INT | intake via the real page | movement type `intake`, lot at the typed cost | `intake`, lot 450 (Enterprise) and 110 (small shop on FIFO) | flawless | `probe_http.php` INT-a/b, SMB-d |
| SET | settings page, costing | Owner only; bad value 422; audited | Owner 200; Manager, Cashier, Accountant 403; `bogus` 422; `setting.change` and `costing.switch` audited; avg_cost filled for stocked products | flawless | `probe_http.php` |
| SMB | small shop costing | can choose FIFO or average, refused while a day is open | switched to FIFO (303); average refused with the day open (422) | flawless | `probe_http.php` SMB-b/e |

### Finance core (F-052, ledger, receipts)

| ID | What | Desired | Actual | Verdict | Proof |
|---|---|---|---|---|---|
| F052-a/b | a rollback returns the number; outside a transaction refused | INV-000001 twice; `LogicException` | exactly that | flawless | `probe_core.php` |
| F052-race | 3 processes x 20 numbers, every 4th rolled back | no duplicate, no gap | 45 issued, max 45, 0 duplicates, 0 gaps. Old: RACE-05 "Duplicate entry '132-INV-00..." | flawless (old fails) | `probe_race.php`, `plan_old.txt` |
| FIN-a | every ledger row names a location | none NULL | 0 NULL (also 0 after migration 046 on the copy) | flawless | `probe_core.php`, `migcheck.php` |
| RCP | receipt numbers per business | RCP-000001 each, unique per business | `RCP-000001` in each business; migration: 3 sales numbered, 3 distinct, sequences seeded; invoice sequences below max: 0 | flawless | `probe_core.php`, `migcheck.php` |
| MIG | migrations 041 to 047 on data | values kept, schema widened | quantities 1048.12 / 1048.08 unchanged; 22 columns widened (log says 20); ledger sum 130800 unchanged | flawless | `migcheck.php` |

### Day (RV-02, RV-11, RV-23, RV-25, F-059, day mode)

| ID | What | Desired | Actual | Verdict | Proof |
|---|---|---|---|---|---|
| RV11-a/b | sale and return after midnight (open day dated yesterday) | dated to the open day | `sale_date` yesterday, `return_date` yesterday. Old: today; return refused | flawless at service level (old fails) | `probe_core.php`, HTTP MID-a |
| RV11-ui | the screens for that situation | the owner can close that day from the normal button, and it is not called "left open" | **fails**: the header "Close Day" link opens no form (redirect with "No open business day for that date"), and the dashboard says "1 earlier business day left open" | **flawed** (F1) | `probe_http.php` MID-b/c/d |
| F059-a | no open day, service refuses the sale | refused | "No active business day..." Old: sale accepted | flawless (old fails) | `probe_core.php` |
| F059-b | the lock itself | close cannot slip under a sale | RACE-02 passes in 4 of 5 isolated runs and in both full runs. Removing `LOCK IN SHARE MODE` leaves the day gate at 18/18 and RACE-02 passing 2 of 3 runs | behaviour flawless; the tests do not prove the lock (F11) | mutation runs |
| RV02 | expected stock read at save time | the figure at save, not the form's | closing page said 5, save-time stock 4: record `expected 4.0000`. Old `saveBulk` with a stale expected 20 stored `20.00` (real 18) | flawless (old fails) | `probe_http.php` CLOSE-c, `old_day.php` |
| RV23 | counts optional, blank is "not counted" | no figure, no variance, stock unchanged | blank gives `physical NULL, variance NULL`, stock unchanged; form has no `required`, placeholder "Not counted", step 0.0001. Old: blank saved as 0, variance -20, stock set to 0.00 | flawless (old fails) | `probe_http.php` CLOSE-a/c, OPEN-a/c/d; `old_day.php` |
| RV25 | no reopen from the opening screen; audited Owner reopen while no later day | exactly that | opening again leaves a closed day closed; Owner reopens (audited); Cashier 403, Manager 403 (Manager has no `day.reopen`, as plan 3.5); yesterday refused once today exists. Old: reopened silently | flawless (old fails) | HTTP CLOSE-e/i/j, MID-i; day gate |
| DAY-open | opening page as the roles | Accountant refused, Cashier allowed | Owner, Manager, Cashier 200; Accountant 403; Cashier opened with counts 19.5 / blank / 8.0001 (stock 19.5, 5.0, 8.0001, 2 opening records) | flawless | `probe_http.php` |
| DAY-close | variance reason and explanation | kept, as the old page kept them | **dropped**: the "Explanation" text is ignored, `edit_reason` and `edit_note` stay NULL | **flawed** (F2) | `probe_http.php` CLOSE-d, `probe_http2.php` CN-a |
| DAY-reclose | reopen then close again | the original variance stays on record | variance -2 overwritten by 0 | **flawed** (F8) | `reclose.php` |
| DAY-loc | closing with several locations | expected per location (plan, line 483) | expected is the product total; a count of 4 for Main (Main 4, Shop 2 holds 6) writes -6 and leaves Main derived at -2 | **flawed** (F4) | `probe_core.php` |
| MODE | day mode setting | Enterprise only; continuous never blocks sales | small shop refused (day gate); Enterprise switches (303, column `continuous`); continuous sale with no day accepted. With a stale open day, the sale is dated 3 days back | **flawed** (F5) | `probe_core.php` MODE-a |
| DAY-x | opening count for a product id of another business | refused | accepted: inventory row, movement and opening record created under the posting business (reproduced over HTTP when the other business's product has no inventory row) | **flawed** (F3, input path existed before Wave C) | `probe_core.php` DAY-x, `dbg` |

### Regression checks against the old pages

| Page | Old behaviour | Now | Verdict |
|---|---|---|---|
| Closing stock | reason, explanation saved to `edit_reason`/`edit_note`; list view shows them (`closing_stock.php:97-100`) | never saved | regression (F2) |
| Closing stock | "Close Day" button works for the open day | fails after midnight | regression of the RV-11 flow (F1) |
| Closing stock | one close per day, final | reopen allowed (Owner), variance overwritten on re-close | by design, with F8 |
| Opening stock | prefilled with suggested count | blank (RV-23, intended) | by design |
| Inventory | adjust, CSV, history | adjust (-0.0005 ok, below zero refused, Cashier 403), CSV without cost for Cashier, history | no regression; 2-decimal tiles (F6) |
| Sales, voids | void same day | void follows the business day; refused on a closed day (MID-g) | no regression |
| Returns | dated today | dated to the business day (RV11-b) | no regression |
| Movements page | lists types | shows `intake`, `0.0001` | no regression |
| Transfers | instant, dispatch, receive | instant 1.2345 ok, over-transfer refused, page shows `1.2345` | no regression |
| Dashboard banner | "Business day is open" with today's date | after midnight the banner prints today's date for yesterday's day (`view_helper.php:147`) | cosmetic (F1) |

### Wave A and B review fixes (still hold)

Gates all green in both runs: wavea 18/18, locmod 21/21, catalog 35/35, pricing 12/12, tax 23/23, rbac 25/25, location 107/107, uom_batch 39/39, settings 19/19. Spot checks over HTTP and SQL (`probe_ab.php`), all PASS: Cashier opens customers, cash-up and batches (200); Manager's `tax_classes.php` redirects to `/tax-classes`; Cashier inventory page, CSV and sales page source carry no cost; `invoice_print.php` without id is 404; `/products/4abc/edit` is 404; unit factors `1e400`, `1.999`, `0.0833`, `1`, `0`, `-12`, `12.5` refused and `24` accepted; `product_uoms.factor` is an integer and the CHECK stops 1; a second Main is refused by the unique key; deleting a location holding +5/-5 stock is refused (the legacy `LocationModel::delete` throws a `RuntimeException` rather than returning a message, but it has no callers, F16). Plan suite `plan_rba` 19/19.

### House rules in new code

- Native dialogs: **none** in 0 added lines (`alert`, `confirm`, `prompt`); the Reopen form uses `data-confirm`, handled by the in-app dialog in `public/assets/js/ui.js:5-6, 57-76`. flawless.
- Comments: **flawed**. 18 one-line comments in new code are 11 to 15 words (limit 10), for example `src/Modules/Stock/Stock.php:74` (15 words), `src/Modules/Stock/Costing.php:58` (14), `src/Modules/Day/Day.php:10, 19, 30, 40, 57, 80`, `src/Models/SaleModel.php:142, 204`, `src/Models/BusinessDayModel.php:41`, `database/migrations/047_day_counts.sql:1`. Two are type annotations (`Stock.php:95`, `Pricing.php:11`). Four more in tests (`costing_scenarios.php:2`, `wavea_scenarios.php:2`, `plan_money.php:115`, `integrity_scenarios.php:170`). No multi-line blocks in added code. Full list: `waveC-probes/rules.txt`. (F15)

## 3. Findings Wave C claims to close

| Finding | Verdict | Proof that fails on `45854f3` and passes now |
|---|---|---|
| RV-02 expected at save time | flawless | `old_day.php`: old stored expected 20.00 against real 18; new records the save-time figure (CLOSE-c, day gate D2) |
| RV-03 4-decimal quantities | flawless in storage and arithmetic; flawed in forms and some displays (F6, F10) | RV03-a..d |
| RV-11 past midnight | flawless in services; **flawed in the screens** (F1, F5) | RV11-a/b, DAY-05; MID-b/d fail |
| RV-17 costing methods | flawless except void-restore rounding (F7) and migration lots (F9) | RV17-a, F055-a..g, AVG, SW |
| RV-23 optional counts | flawless | `old_day.php` (old zeroed the stock), OPEN-a/c/d, CLOSE-a/c |
| RV-25 reopen | flawless; re-close loses variance (F8) | RV25-a, DAY-06, CLOSE-i/j |
| F-052 sequences | flawless | RACE-05 (old duplicate), `probe_race.php` |
| F-053 transfer locks | flawless | `probe_race.php`: old 3 of 8, new 0 of 8 |
| F-054 derived Main | flawless | tier_upgrade gate against old code 25/27 |
| F-055 lot for every stock-in | flawless for new stock-ins; existing stock not backfilled (F9) | F055-a..g |
| F-059 day lock | behaviour flawless; the tests do not detect loss of the share lock (F11) | F059-a; RACE-02 |
| S14 location on every movement | flawless | S14-a/b; migration 042 on data |

Closed rows not touched by the log but in the Wave C row: "drift report" (plan row C). Not built in Wave C; `database/tools/data_health.php:34` already reports "stock that differs from its ledger" (unchanged by Wave C). Counts and batches remain old pages behind the guard (stated deviation).

## 4. Ranked flaws

Severity: High = wrong money, stock or data in normal use. Medium = a stated result not met, or a data-integrity gap with a workaround. Low = polish, test strength, small drift.

No High flaws found. Mediums first.

### M1 (Medium) F1: after midnight the normal "Close Day" path is a dead end, and the dashboard calls the open day "left open"
- Where: `src/Views/layouts/main.php:313` (and `src/Views/view_helper.php:148`) link to `closing_stock.php?gate=1` with no date; `public/closing_stock.php:124-141` defaults the date to today, finds no open day for it and redirects with "No open business day for that date". `src/Models/BusinessDayModel.php:57-65` (`unclosedPriorDays`) lists every open day older than today, so a legitimate day opened yesterday raises the red banner "1 earlier business day left open". `view_helper.php:147` prints today's date for yesterday's day.
- Reproduce: insert an open `business_days` row dated yesterday; sign in as Owner; open `/index.php` (red banner present), then `/closing_stock.php?gate=1` (302 to index with a flash). Only the banner's dated link works (`probe_http.php` MID-b, MID-c, MID-d, MID-e).
- Fix: the closing page's default date is `Day::openRow()['date']`; the banner and button use the open day's date; `unclosedPriorDays` flags only open days older than a threshold (for example opened more than 24 hours ago) or not at all, since "trades past midnight until closed" is now the rule.

### M2 (Medium) F2: closing a day drops the variance reason and explanation
- Where: `public/closing_stock.php:20-22` builds the note from `notes[]` and the reason only; `custom_note[]` (the required "Explanation" box, lines 198-215) is ignored; `src/Modules/Day/Day.php:69-73` inserts `notes` only, so `edit_reason` and `edit_note` stay NULL, yet the list view still reads them (`closing_stock.php:97-100`). The old `saveBulk` wrote both.
- Reproduce: close with `physical_qty[p]=8`, `reason[p]=Spoilage / Damage`, `custom_note[p]=Rats ate it` (`probe_http2.php` CN-a): record `{"notes":"[Spoilage / Damage] short note","edit_reason":null,"edit_note":null}`.
- Fix: pass reason and explanation through `Day::close` (a structured array per product) and write `edit_reason`/`edit_note` when the count differs from expected.

### M3 (Medium) F3: an opening count can name another business's product
- Where: `src/Modules/Day/Day.php:48-51` takes product ids from the form; `Stock::count` then `Stock::lockRow` (`src/Modules/Stock/Stock.php:114-122`) inserts an inventory row for any id. Stock never checks the product belongs to the business. The same input path existed in the old `OpeningStockModel::saveBulk`, so it is not new, but the single writer is the place to close it.
- Reproduce: as business A's Owner, `POST /opening_stock.php` with `qty[<id of B's product>]=999`. When B's product has no inventory row, A gets an inventory row, a movement and an opening record for it (and B can no longer create its own inventory row for that product if `inventory.product_id` is unique). When B's row exists, the duplicate key makes the save fail with the generic "Failed to open" message.
- Fix: in `Stock::post/count/lock` verify `products.tenant_id`; filter the posted ids to the business's products in `Day::open`.

### M4 (Medium) F4: closing a multi-location business counts the whole product against Main
- Where: `src/Modules/Day/Day.php:65-73` uses `Stock::lock` (the product total) as expected and `Stock::count` with no location. Plan 3.8/day text (REVAMP-PLAN.md:483): "Per location, it is the sum of that location's movements."
- Reproduce: product 10, 6 moved to Shop 2; open and close a day with count 4. Result: total 4, Shop 2 still 6, Main derived -2; a `closing_adjustment` of -6 is booked at Main (`probe_core.php` DAY-loc).
- Fix: count Main (expected = total minus stock held elsewhere, via `Stock::count($tid,$pid,$q,type,null,note,Stock::mainId($tid))`) or run the close per location.

### M5 (Medium) F5: a stale open day dates sales in continuous mode
- Where: `src/Models/SaleModel.php:143-148` replaces `$date` with `Day::businessDate()` (the open day, whatever the mode), then `Day::forPosting` (`Day.php:31-39`) receives that date and returns it for continuous businesses. `Settings` also lets Owners switch `day.mode` while a day is open.
- Reproduce: Enterprise business, an open day dated 3 days ago, `operating_mode='continuous'`; `SaleModel::create(today, ...)` gives `sale_date` three days back (`probe_core.php` MODE-a: `2026-10-11`).
- Fix: `Day::businessDate` returns today when `Day::continuous`; refuse the mode switch while a day is open (as costing already does).

### M6 (Medium) F6: forms and some displays still stop at two decimals
- Forms with `step="0.01"` on a quantity: `public/sales.php:426`, `public/returns.php:169`, `public/transfers.php:64`, `public/inventory.php:317`, `public/cycle_count.php:88`, `public/stock_intake.php:87`, `public/batches.php:71`, `public/purchase_orders.php:197`. A browser refuses `0.001` kg although the server accepts it (UOM-02 stays failing).
- Displays: `public/inventory.php:79-81` (movement summary tiles, shows `0.00` for a -0.0003 movement) and `:173` ("Total received") use `number_format(..., 2)`; `public/index.php:95` shows low stock with 0 decimals (pre-existing).
- Fix: `step="0.0001"` and `fmt_qty` on all of these; add a gate that greps served forms for quantity steps.

### L7 (Low) F7: voiding an average-cost sale restores stock at a rounded cost
- Where: `src/Modules/Stock/Costing.php:54` passes `(int)$it['unit_cost']`, the per-unit cost already rounded to whole kobo.
- Reproduce: 23 units at average 143.6086 (cost 3303); void; with 5 on hand at 300 the average becomes 171.8571, expected 171.5357; 3312 re-enters for 3303 removed (`probe_core.php` AVG-e).
- Fix: restore at the exact line cost (`line_cogs / quantity` at 4 decimals of a kobo) or store the average used on the sale line.

### L8 (Low) F8: reopen then close again erases the original variance
- Where: `src/Modules/Day/Day.php:69-73` upserts `physical`, `expected`, `variance`; after the first close stock already equals the count, so the second close records expected = counted, variance 0.
- Reproduce: stock 10, close with count 8 (variance -2), reopen, close with 8: record shows variance 0 (`reclose.php`). Only the `closing_adjustment` movement and the audit rows remain.
- Fix: keep the first variance (do not overwrite when the new count equals current stock), or write a revision row.

### L9 (Low) F9: migration 045 leaves existing FIFO businesses with stock that has no lot
- Where: `database/migrations/045_costing.php:6-7` sets FIFO for Enterprise but opens no lots; `Costing::loss` and consumption assume lots equal stock.
- Reproduce: migrate a copy of old data: 2 products of FIFO businesses have lots different from stock (`migcheck.php`). Sales of the unlotted stock fall back to today's product cost price.
- Fix: open one lot per product for the unlotted remainder at the product cost price in 045 (or at the first costing switch), and add a "lots differ from stock" line to `data_health.php`.

### L10 (Low) F10: `products.reorder_level` is still an integer
- `database/migrations/041_quantity_scale.php:3-7` omits it; PLAN S1 (REVAMP-PLAN.md:504) says "`reorder_level` too". `probe_core.php` RV03-g.

### L11 (Low) F11: the day and race tests do not prove the shared lock
- Removing `LOCK IN SHARE MODE` in `Day::openRow` (`Day.php:31-39`): day gate stays 18/18; `plan_race` RACE-02 passed 2 of 3 mutated runs. Unmutated, RACE-02 failed 1 of 5 isolated runs on its own timing comparison (`plan_race.php`, RACE-02 block): the sale process returns after its commit and audit write, so "close finished before sale returned" can read negative without any lock failure. The REVAMP-LOG says the day gate fails when the lock is removed; true for removing the `forPosting` call (not re-tested here), not for the share mode.
- Fix: hold a sale transaction open on one connection and assert from a second that `SELECT ... FOR UPDATE` on the day row times out; drop the wall-clock comparison.

### L12 (Low) F12: a quantity that rounds to zero writes a 0.0000 movement
- `src/Modules/Stock/Stock.php:16-34` (`post`): `-0.00004` gives `Qty::of` = 0 and a movement row of `0.0000` (`probe_core.php` RV03-e). Reject `d === 0` in `post`.

### L13 (Low) F13: `Costing::switchTo` has no transaction guard
- `src/Modules/Stock/Costing.php:59-79`: outside a transaction its `FOR UPDATE` is inert (`probe_core.php` SW-d). `Sequences::next` and `Day::forPosting` already throw in that case; do the same.

### Info items
- F14 `docs/REVAMP-LOG.md` says 37 pass / 24 fail; measured 38 / 23 (DAY-05 also flipped, both runs). The log says 20 quantity columns widened; migration 041 reported 22 on the copy.
- F15 Comment rule: 18 comments of 11 to 15 words in new code, plus 4 in tests and 2 type annotations (see section 2).
- F16 `src/Models/LocationModel.php:67-82` (`delete`) has no callers now and throws instead of returning a message when `Stock::clearLocation` refuses.
- F17 Environment: MySQL was not running when the run resumed (connection refused); it was started again with `mysqld --defaults-file=C:\xampp\mysql\bin\my.ini --standalone` and no data was touched. The same stop is noted twice in the Wave B log.

## 5. Not covered, so no verdict

Transit transfers (dispatch, receive, cancel) beyond the gates; batches with FEFO and costing together; the order page; real browser rendering (only served HTML and HTTP behaviour were checked); a 300,000-movement data set; the Customers app.
