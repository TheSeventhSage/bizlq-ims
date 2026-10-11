# Test findings log

Companion to [SYSTEM-TEST-PLAN.md](SYSTEM-TEST-PLAN.md).

## The rule

1. **Record every finding the moment it is seen.** Misbehaviour, error, bug, wrong figure, confusing screen, broken promise.
2. **Do not fix anything during a test run.** No code, data, configuration or test changes. Mark the test Blocked if it cannot go on, and continue.
3. **Inspect after the run.** Confirm, find the root cause, group duplicates, set severity, and decide what to do. Only then fix, with a regression test.
4. Never delete an entry. A wrong finding becomes **Rejected** with the reason.

Severity: S1 Critical, S2 Major, S3 Minor, S4 Cosmetic (plan Sec. 5). Status: Recorded, Confirmed, Rejected, Duplicate,
Decision needed, Fixed, Verified.

## Entry template

```
### <ID>  <one-line title>
- Severity (provisional): S?        Module: ???        Profiles: P?
- Found by: <test case ID | code review | user report>   Date: YYYY-MM-DD   Tester: ...
- Where: <page / file:line / endpoint>
- Steps: ...
- Expected: ...
- Actual: ...
- Evidence: <output, query, screenshot path>
- Status: Recorded
- Inspection notes (after the run): ...
- Decision / fix (after inspection): ...
```

## Owner decisions (2026-10-11)

**Every variable rule becomes a business setting.** The admin of the main business (the tenant Owner) sets them on a new
**Settings** page. Defaults keep today's behaviour unless the decision says otherwise. Settings that follow from the decisions:

| Setting | Default | Resolves |
|---|---|---|
| Prices include VAT (for service providers) | off | RV-07 |
| Business day: on / off; a day stays open past midnight until closed | on (daily) | RV-11, RV-25 |
| Price override and discount: who may, and up to what limit (permissions in the one RBAC) | Owner and Manager; limit set by the Owner | RV-12 |
| Refunds on a later day for small shops | on | RV-15 |
| Costing: product cost price (simple) or FIFO / weighted average | product cost price | RV-17 |
| Day-close counts: optional, blank means "not counted" | optional | RV-23 |
| Mode after upgrading to Enterprise: daily or continuous | asked at upgrade | RV-26 |
| Enforce customer credit limits | on | RV-13 |
| Damaged returns: back to stock or written off, chosen per return | ask | RV-14 |
| Payment methods taken (cash, POS, transfer, USSD) and opening float | cash, POS, transfer | RV-04, RV-05 |

Items with no decision needed (plain defects to fix): RV-01, RV-03, RV-04, RV-05, RV-06, RV-08, RV-09, RV-10, RV-13, RV-14,
RV-16, RV-18, RV-20, RV-21, RV-22, RV-24, RV-25, RV-28. Upcoming feature: RV-27.

**How tightly day mode is tied to the app (owner's question on RV-11).** Loosely. The day is a gate, not part of stock or
money: it is checked in three places through `ReconPolicy::salesAllowed()` (new sale, return, order confirm) and once through
`ReconPolicy::isLocked()` (void), plus the open and close pages, a menu entry and a reminder banner. Stock and every figure come
from the ledger, not from the day. Continuous mode already turns the gate off for Enterprise. So switching day mode off for any
business is a small change: offer the existing continuous mode as a setting to everyone, and hide the day pages and banner when
it is off. Opening and closing counts then become ordinary cycle counts.

---

## Pre-test review (code review, 2026-10-10)

Found by reading the code before any test run. **Recorded only, not fixed.** Each will be confirmed or rejected by the test
case named in "Verify with".

### RV-01  Many pages do not check permissions on the server
- Severity (provisional): **S1**   Module: RBA   Profiles: P2, P3, P4
- Found by: code review   Date: 2026-10-10
- Where: `public/sales.php` (record, void, notes), `products.php` (create, edit, delete, prices), `inventory.php` (adjust), `expenses.php`, `categories.php`, `opening_stock.php`, `closing_stock.php`, `cycle_count.php`, `movements.php`, `financial.php`, `reports.php`, `index.php` (profit tiles), `analytics.php`, `product_lifecycle.php`. These call `Auth::require()` only; no `Permission::require()`, and the models do not check either. There is no central page guard.
- Expected: the README role table: a Cashier may only record sales and open or close the day; voids need `sales.void`, prices need `products.manage`, adjustments `inventory.manage`, reports `financials.view`.
- Actual (by reading): any signed-in user of the business can void sales, change prices, delete products, adjust stock, add expenses and read profit by posting the form directly. The menu hides links, the server does not refuse.
- Evidence: page-by-page grep of `Permission::require` (2026-10-10).
- Verify with: RBA-01, RBA-02, RBA-03.   Status: Recorded
- Run 1: reproduced by RBA-01a, RBA-02a, RBA-02b, RBA-02c, RBA-02d, RBA-02e, RBA-02f, RBA-02g, RBA-02h, RBA-03; passed RBA-02g.

### RV-02  Day-close "expected" double-counted stock added before opening (code fixed, data still wrong)
- Severity: **S1**   Module: DAY, STK   Profiles: all daily-mode businesses
- Found by: user report 2026-10-10 (BMW Car Body Frame showed 27 instead of 7)
- Where: `ClosingStockModel::getForDate`. Fixed in commits 1e57b02 and 29584d6 (expected now comes from the ledger).
- Still open: the close of 2026-10-08 for McRelish (tenant 923) **Toyota Chasis** saved expected 30 instead of 10, and posted a phantom +20 to stock (on-hand 18, should be about 0 or below). Three demo-business closing rows (tenant 445, 2026-08-01) are also inflated. The 2026-10-09 sale #1394 had no Customer sync pointer (cause unknown).
- Verify with: DAY-02, STK-05, INT-06.   Status: Recorded (code fixed, data correction pending a physical count)
- Run 1: passed DAY-02.

### RV-03  Quantities computed to 4 decimals but stored with 2
- Severity: **S2**   Module: UOM, STK   Profiles: P5, P4
- Where: `SaleModel::create` rounds base quantity to 4 dp; `inventory.quantity`, `stock_movements.quantity`, `sale_items.quantity`, `stock_by_location.quantity`, `order_lines.quantity` are `DECIMAL(12,2)`; `product_uoms.factor` is `DECIMAL(12,4)`.
- Expected: selling 1 g of a product kept in kg takes 0.001 kg off stock.
- Actual (by reading): 0.001 is stored as 0.00, so stock does not move while money is recorded; repeated small sales drift.
- Verify with: UOM-02, UOM-04.   Status: Recorded
- Run 1: reproduced by UOM-02a, UOM-02b.

### RV-04  No payment method: every non-credit sale counts as cash
- Severity: **S1 for P2 to P4, S2 for P1**   Module: SAL, CSH
- Where: sales have `payment_type` cash or credit only; `sales.payment_method` is reserved and always NULL; `CashUpModel::expectedCash` sums all `payment_type = 'cash'` sales.
- Expected: record cash, POS card, bank transfer, USSD, and split payments; cash-up expects only real cash. Most in-person payments in Nigeria go through POS and transfers.
- Actual (by reading): a shop taking N30,000 by POS and N20,000 by transfer is told to expect N50,000 more cash than it holds.
- Verify with: SAL-07, CSH-01.   Status: Recorded
- Run 1: reproduced by CSH-01, SAL-07.

### RV-05  Cash-up ignores the opening float and cash expenses paid from the drawer
- Severity: **S2**   Module: CSH, EXP
- Where: `CashUpModel::expectedCash` = cash sales + cash receipts - cash refunds.
- Expected: + opening float - cash paid out (expenses, supplier cash payments).
- Verify with: CSH-01.   Status: Recorded
- Run 1: reproduced by CSH-01.

### RV-06  P&L and dashboard ignore returns; the VAT report does not
- Severity: **S1**   Module: FIN, RET
- Where: `FinancialModel::pnl` and `SaleModel::todayRevenue / todayGrossProfit / trend` read `sales` only. `ReturnModel` posts negative revenue and COGS to `financial_ledger`, but the P&L does not read the ledger. `TaxModel` subtracts returns.
- Expected: revenue, COGS and profit reduced by returns; P&L equal to the ledger.
- Actual (by reading): profit is overstated by every return; P&L and VAT report disagree.
- Verify with: FIN-02, FIN-03.   Status: Recorded
- Run 1: reproduced by FIN-02, FIN-03, FIN-03b.

### RV-07  Prices are always tax-exclusive; VAT is added at the till
- Severity: **S2**   Module: SAL, TAX   Profiles: VAT-registered P2 to P4
- Where: `SaleModel::create` computes tax on top of the entered price; there is no VAT-inclusive price option.
- Expected: shops display the price the customer pays (FCCPC: shelf price must match the till). A VAT-inclusive mode is needed.
- Verify with: SAL-05.   Status: Decision made
- Run 1: reproduced by SAL-05.
- Decision (owner, 2026-10-11): Add a VAT-inclusive price mode as a business setting, off by default. In Nigeria it is used by service providers only; product sellers keep VAT added on top.

### RV-08  A payment can extend the plan twice
- Severity: **S2**   Module: PLN
- Where: `PaymentModel::markPaid` reads the payment status, then updates without a row lock or a conditional update. The webhook and the browser callback can run at the same moment for the same reference.
- Expected: one year added once.
- Actual (by reading): both can pass the "still pending" check and each add a year.
- Verify with: PLN-03.   Status: Recorded
- Run 1: reproduced by PLN-03.

### RV-09  Paid amount and currency are not checked
- Severity: **S2**   Module: PLN
- Where: `public/webhooks/paystack.php`, `public/payments/callback.php`, `PaymentModel::markPaid` grant the plan on `charge.success` / verify status without comparing `data.amount` and `data.currency` to the stored payment.
- Expected: grant only when amount and currency match (Paystack's own guidance).
- Verify with: PLN-04.   Status: Recorded
- Run 1: reproduced by PLN-04.

### RV-10  Paystack calls have no timeout
- Severity: **S3**   Module: PLN
- Where: `Paystack::request` sets no `CURLOPT_TIMEOUT` / `CURLOPT_CONNECTTIMEOUT`.
- Expected: a slow gateway cannot hang the payment page.
- Verify with: PLN-05.   Status: Recorded
- Run 1: reproduced by PLN-05.

### RV-11  The business day ends at midnight
- Severity: **S2**   Module: DAY   Profiles: P8
- Where: `BusinessDayModel::today()` and `isOpen()` use the calendar date; `SaleModel::create` refuses any date other than today.
- Expected: a day opened at 18:00 can trade past midnight (bars, lounges, 24-hour pharmacies).
- Actual (by reading): at 00:00 the open day no longer counts and sales are refused until a new day is opened.
- Verify with: DAY-05.   Status: Decision made
- Run 1: reproduced by DAY-05.
- Decision (owner, 2026-10-11): Go with the expected: an open day keeps trading past midnight until it is closed. Day mode is to be a setting that can be switched off on its own later (see the coupling note in "Owner decisions").

### RV-12  No control on price changes and discounts at the till
- Severity: **S2**   Module: SAL, RBA
- Where: `sales.php` accepts any `unit_price` and line discount from the form; `SaleModel::create` caps a discount at the line, nothing more. No permission, limit, approval, or audit flag; selling below cost or at N0 is silent.
- Expected: price override and discounts above a limit need a permission or approval, and are flagged in the audit log.
- Verify with: SAL-06, CAT-02.   Status: Decision made
- Run 1: reproduced by SAL-06a, SAL-06b.
- Decision (owner, 2026-10-11): Go with the expected, through one central control: price override and discounts are permissions (with limits) in the single RBAC that every feature uses, not rules built into each feature.

### RV-13  Customer credit limit is never enforced
- Severity: **S2**   Module: CUS   Profiles: P4
- Where: `customers.credit_limit` is stored; `SaleModel::create` and `InvoiceModel::createForSale` do not check it.
- Verify with: CUS-01.   Status: Recorded
- Run 1: reproduced by CUS-01.

### RV-14  Every return goes back into sellable stock
- Severity: **S2**   Module: RET, STK
- Where: `ReturnModel::create` always posts a `return` movement into stock.
- Expected: choose "back to stock" or "damaged / write off".
- Verify with: RET-02.   Status: Recorded
- Run 1: reproduced by RET-02.

### RV-15  SMB has no refund path after the day
- Severity: **S2**   Module: RET   Profiles: P1
- Where: returns are an Enterprise feature; SMB has same-day void only.
- Expected: a small shop can record a refund on a later day so money and stock stay right.
- Verify with: RET-03.   Status: Decision made
- Run 1: reproduced by RET-03.
- Decision (owner, 2026-10-11): Go with the expected: a small shop can record a refund on a later day.

### RV-16  Partial returns may not add up to the original line
- Severity: **S3**   Module: RET
- Where: `ReturnModel::create` pro-rates net per return (`Money::ratio`) and recomputes tax per return instead of pro-rating the original tax.
- Expected: three returns of one third refund exactly the original line and its tax.
- Verify with: RET-01.   Status: Recorded
- Run 1: reproduced by RET-01.

### RV-17  SMB cost of goods follows the latest cost price
- Severity: **S2**   Module: CAT, FIN   Profiles: P1
- Where: SMB COGS uses `products.cost_price` at the time of sale; editing the cost price revalues all stock on hand.
- Expected: a stated costing method (weighted average or FIFO) for stock bought at different prices.
- Verify with: CAT-03.   Status: Decision made
- Run 1: reproduced by CAT-03.
- Decision (owner, 2026-10-11): Cost stays simple by default: the cost price entered on the product is used, and editing it updates that one figure. Add an optional costing method (FIFO or weighted average) that a business can switch on in settings. (The owner answered this under "RV-16"; RV-16 itself is the return-rounding bug and needs no decision.)

### RV-18  Database time zone is not set by the app
- Severity: **S2**   Module: OPS, DAY, FIN
- Where: `Database` never runs `SET time_zone`; PHP uses Africa/Lagos. Code compares PHP dates with MySQL `CURDATE()`, `NOW()` and `created_at`. Dev works because the machine is in Lagos time.
- Expected: identical dates on a server whose MySQL runs in UTC.
- Actual (by reading): between 00:00 and 01:00 Lagos time the two disagree (day-close expected, trends, Stock Changes date filters).
- Verify with: OPS-04.   Status: Recorded
- Run 1: reproduced by OPS-04.

### RV-19  After the trial or plan ends, the owner cannot reach their own data
- Severity: **S2**   Module: PLN   (NDPA access and portability)
- Where: `Auth::require` hard paywall allows only the payment pages.
- Expected: read-only access or an export of the business's own records.
- Verify with: PLN-06.   Status: Decision made
- Run 1: reproduced by PLN-06.
- Decision (owner, 2026-10-11): Go with the expected: after a plan ends the owner keeps read-only access and can export their own records.

### RV-20  Sign-in, forgot-password and reset forms have no CSRF token
- Severity: **S3**   Module: ACC
- Where: `public/login.php`, `forgot_password.php`, `reset_password.php`, `superadmin/login.php`.
- Verify with: ACC-07.   Status: Recorded
- Run 1: reproduced by ACC-07.

### RV-21  Customer sync acknowledgement writes links by id without the business
- Severity: **S3**   Module: INT
- Where: `FeedModel` (around line 270) updates `sales.crm_customer_id` / `customers.crm_customer_id` by id only. The call is signed and comes from the trusted CRM.
- Expected: scope by tenant as defence in depth.
- Verify with: INT-05.   Status: Recorded
- Run 1: reproduced by INT-05.

### RV-22  Legacy stock drift on demo and seed businesses
- Severity: **S3**   Module: STK, OPS
- Where: 12 products on tenants 1, 445 and 878 have on-hand different from the sum of movements; old `opening` / `closing` movement types hold snapshots, not changes; 12 ledger rows show negative balance after.
- Expected: real businesses start clean; legacy rows explained or migrated.
- Verify with: STK-05.   Status: Recorded
- Run 1: reproduced by STK-05, STK-05b.

### RV-23  Day close pre-fills the physical count with the expected count
- Severity: **S2**   Module: DAY, UI
- Where: `closing_stock.php` pre-fills each physical count with expected. Saving without counting records zero variance; with a wrong expected (RV-02) it wrote phantom stock.
- Expected: the count is typed, or the screen makes untouched rows obvious.
- Verify with: DAY-04.   Status: Decision made
- Run 1: reproduced by DAY-04.
- Decision (owner, 2026-10-11): Go with the expected, and make every count optional: the physical count is not pre-filled and is not required; a product left blank is recorded as "not counted" with no variance.

### RV-24  Order page does not hold stock
- Severity: **S3** (by design, D5 deferred)   Module: ORD
- Where: `OrderModel`. A customer can be told an item is available and the confirm later fails. The request price is honoured at confirm even if the price changed (intended).
- Verify with: ORD-03.   Status: Recorded
- Run 1: not executed (needs a case outside this run).

### RV-25  A closed day can be reopened from the opening screen
- Severity: **S3**   Module: DAY
- Where: `opening_stock.php` calls `BusinessDayModel::openDay()`, whose upsert sets a closed day back to open. Combined with RV-01, any user can do it.
- Verify with: DAY-06.   Status: Recorded
- Run 1: reproduced by DAY-06.

### RV-26  Upgrading to Enterprise switches the business to continuous mode
- Severity: **S3**   Module: DAY, Tier
- Where: `UpgradeModel` commit sets `operating_mode = 'continuous'`, so daily open and close stop.
- Expected: the owner chooses, or is told clearly.
- Verify with: DAY-09.   Status: Decision made
- Run 1: not executed (needs a case outside this run).
- Decision (owner, 2026-10-11): Go with the expected: at upgrade the owner chooses daily or continuous mode, and is told what changes.

### RV-27  No e-invoicing with the NRS
- Severity: **S2 for businesses over the threshold**   Module: TAX, CUS
- Where: invoices are printable PDFs only. Large taxpayers have had to use NRS e-invoicing (Merchant Buyer Solution) since 31 July 2026; medium businesses are being onboarded.
- Verify with: TAX-05.   Status: Decision made
- Run 1: not executed (needs a case outside this run).
- Decision (owner, 2026-10-11): Upcoming feature; not part of this release.

### RV-28  VAT cannot tell zero-rated from exempt, and input tax covers stock purchases only
- Severity: **S2**   Module: TAX   Profiles: VAT-registered businesses
- Where: tax classes are a rate only; `TaxModel` input tax = tax on goods received (GRN). The Nigeria Tax Act 2025 lets input VAT on services and fixed assets be recovered, and treats zero-rated (recoverable) and exempt (not recoverable) differently.
- Expected: zero-rated and exempt classes; input VAT on expenses and assets where allowed.
- Verify with: TAX-02, TAX-03.   Status: Recorded
- Run 1: not executed (needs a case outside this run).

---

## Test-run findings

### Run 1, 2026-10-10 (baseline execution of the plan)

Recorded as found, nothing fixed. Each row is one failed case; "Links" points to the pre-test finding it reproduces.
Status of every row: **Recorded**. Inspection comes next.

| ID | Case | What happened | Links | Sev. (prov.) |
|---|---|---|---|---|
| F-001 | RBA-02a a Cashier cannot void a sale (no sales.void) | sale status after cashier post: cancelled | RV-01 | S1 |
| F-002 | RBA-02b a Cashier cannot change a selling price (no products.manage) | price after cashier post: 100 kobo | RV-01 | S1 |
| F-003 | RBA-02c a Cashier cannot delete a product | failed | RV-01 | S1 |
| F-004 | RBA-02d a Cashier cannot adjust stock (no inventory.manage) | on hand 100 -> 50 | RV-01 | S1 |
| F-005 | RBA-02e a Cashier cannot record an expense (no expenses.manage) | expenses now 2 | RV-01 | S1 |
| F-006 | RBA-02f a Cashier cannot create a category | categories now 6 | RV-01 | S1 |
| F-007 | RBA-02g a Cashier cannot open financial.php (no financials.view) | status 200, financial content shown | RV-01 | S1 |
| F-008 | RBA-02g a Cashier cannot open analytics.php (no financials.view) | status 200, financial content shown | RV-01 | S1 |
| F-009 | RBA-02g a Cashier cannot open product_lifecycle.php (no financials.view) | status 200, financial content shown | RV-01 | S1 |
| F-010 | RBA-03 a Cashier dashboard shows no profit figures | status 200 | RV-01 | S1 |
| F-011 | RBA-01a an Accountant cannot record a sale (no sales.record) | sales now 4 | RV-01 | S1 |
| F-012 | RBA-02h refused attempts appear in the audit log | 0 denial(s) logged | RV-01 | S1 |
| F-013 | ACC-07 /login.php form carries a CSRF token | failed | RV-20 | S3 |
| F-014 | ACC-07 /forgot_password.php form carries a CSRF token | failed | RV-20 | S3 |
| F-015 | SAL-05 a VAT-inclusive price option exists (shelf N1,075 = till N1,075) | no setting for VAT-inclusive prices; VAT is always added on top | RV-07 | S2 |
| F-016 | SAL-06a selling far below cost (N0.01 against cost N100) needs approval or a warning | sale #1767 recorded silently at 1 kobo | RV-12 | S2 |
| F-017 | SAL-06b a 100% line discount needs a permission or approval | recorded with revenue 0 | RV-12 | S2 |
| F-018 | SAL-07 a sale records how it was paid (cash, POS, transfer) | payment_method is NULL; the sale form has no payment method | RV-04 | S1 |
| F-019 | CSH-01 expected cash = float N10,000 + cash N50,000 - refund N2,000 - drawer expense N5,000 = N53,000 | system expects N98,000.00 | RV-04, RV-05 | S1 |
| F-020 | FIN-02 P&L revenue is reduced by the N2,000 return (N98,000) | P&L revenue N100,000.00 | RV-06 | S1 |
| F-021 | FIN-03 P&L revenue equals the financial ledger | P&L 10000000 vs ledger 9800000 | RV-06 | S1 |
| F-022 | FIN-03b P&L and VAT report agree on net sales | VAT report net 9800000 vs P&L 10000000 | RV-06 | S1 |
| F-023 | CUS-01 a credit sale of N5,000 over a N1,000 credit limit is refused or needs approval | credit sale recorded, invoice #303 | RV-13 | S2 |
| F-024 | RET-01 three returns of one item refund exactly the line (60 kobo) and its tax (5 kobo) | refunded net 60, tax 6 | RV-16 | S3 |
| F-025 | RET-02 a damaged return can be written off instead of going back on the shelf | no option; on hand went back to 10 | RV-14 | S2 |
| F-026 | UOM-02a selling 1 g of rice kept in kg leaves 9.999 kg | on hand 10 kg | RV-03 | S2 |
| F-027 | UOM-02b selling 250 g more leaves 9.749 kg | on hand 9.75 kg | RV-03 | S2 |
| F-028 | DAY-05 a day opened at 18:00 yesterday still allows sales after midnight | sales allowed: false | RV-11 | S2 |
| F-029 | DAY-06 reopening a closed day is controlled and recorded | closed=true, reopened=true, day audit entries=0 | RV-25 | S3 |
| F-030 | PLN-03 one payment extends the plan once, even when webhook and callback race (15 trials) | 12 of 15 trials gave two years | RV-08 | S2 |
| F-031 | PLN-04 a charge of N1.00 against a N550,000 payment does not grant Pro | plan is now pro | RV-09 | S2 |
| F-032 | PLN-05 calls to Paystack have a connect and total timeout | no CURLOPT_TIMEOUT / CURLOPT_CONNECTTIMEOUT in Paystack::request | RV-10 | S3 |
| F-033 | PLN-06 after expiry the owner can still read or export their own records | export 302 http://ims.bizlq.test/upgrade.php; products 302 http://ims.bizlq.test/upgrade.php | RV-19 | S2 |
| F-034 | CAT-03 stock bought at N300 keeps its cost after the cost price is raised to N800 | COGS of the next sale is N800.00 | RV-17 | S2 |
| F-035 | RET-03 a small shop can record a refund on a later day | returns page: status 302 to http://ims.bizlq.test/index.php | RV-15 | S2 |
| F-036 | DAY-04 the day-close count is typed by the person counting, not pre-filled | physical count arrives pre-filled: name="physical_qty[1751]" step="0.01" min="0" required                      value="6.00"                      class="variance-input w-28 px-2 py-1 border border-slate-300 rounded text-sm text-right"                      data-expected="6.00"> | RV-23 | S2 |
| F-037 | OPS-04 the app pins the database to Lagos time, so dates agree on a UTC server | Database.php sets no time_zone; with a server clock of +13:00 the database says 2026-10-11 while the app says 2026-10-10 | RV-18 | S2 |
| F-038 | STK-05 no business has stock that differs from its ledger | #1 Default Business: 5 product(s); #878 E2E Stores: 3 product(s) | RV-22 | S3 |
| F-039 | STK-05b no ledger row shows a negative balance | 12 row(s) | RV-22 | S3 |
| F-040 | INT-05 an acknowledgement cannot link a sale of a business that has Customer sync off | crm_customer_id is now 999999 | RV-21 | S3 |

New issues not already in the pre-test review: **none**. Two refinements of existing ones:
- RV-01 also lets an **Accountant record sales** (F-011), and refused attempts never reach the audit log because no check runs.
- RV-16 is worse than a kobo of rounding: three one-item returns refunded **6 kobo of VAT on 5 kobo charged**, so refunds can exceed the tax collected.

### Found after run 1 (2026-10-11, while inspecting CRM-006)

| ID | Case | What happened | Links | Sev. (prov.) |
|---|---|---|---|---|
| F-041 | OPS-03 scheduler against shared data | The CRM pull scheduled every 3 minutes reads the same dev IMS database the test suites write to. During the 2026-10-10 runs it pulled and acknowledged test businesses' sales (IMS cursor moved to 206 at 15:38), which the suites then deleted. The IMS feed is now empty (0 rows, next id 213), so the CRM recorded head 0 with cursor 206 (CRM-006). | CRM-006 | S2 |
| F-042 | Test isolation | Test runs removed feed rows of a real business: McRelish (#923) pointers 139 and 140 no longer exist. The integration gate's purge and watermark checks act on the whole feed, not only on its own test businesses. Live data must never be touched by a test. | INT, RV-22 | S2 |

### Found while mapping the code for the revamp plan (2026-10-11)

| ID | Case | What happened | Links | Sev. (prov.) |
|---|---|---|---|---|
| F-043 | RBA (code review) | `upgrade_enterprise.php` has no owner or permission check: any signed-in user of an eligible business, a Cashier included, can commit the Enterprise upgrade or downgrade an Enterprise business. | RV-01 | S1 |
| F-044 | RBA (code review) | `upgrade.php` and `payments/initiate.php` let any user start a plan payment; expected: Owner or `settings.manage`. | RV-01 | S2 |
| F-045 | RBA (code review) | `customer_lookup.php` checks sign-in only (deliberately skips the paywall); it has no `sales.record` or `crm.view` check, so any user can look up customers by phone. | RV-01 | S3 |
| F-046 | API (code review) | `api/v1.php` records the request in the audit log but does not check the token's scopes per resource. | API-01 | S2 |
| F-047 | RBA (code review) | `Permission::require()` sets 403 then redirects, so the response is a 302; clients and tests never see the refusal status. | RV-01 | S3 |
| F-048 | ACC (code review) | `CSRF::verify()` reads `$_POST['csrf_token']` without a string check; posting `csrf_token[]=x` makes `hash_equals` throw a TypeError (500) instead of a clean refusal. The core `Csrf` already has the guard. | RV-20 | S3 |
| F-049 | SAL-02 (code review) | Order discount spread (`SaleModel.php:263-275`) gives the last line `D - allocated`, which can be negative. Lines of 100, 100, 100, 100 and 1 kobo with a 3 kobo order discount: shares 1, 1, 1, 1 and -1, so the last line's price goes up. `min($share, $base)` caps only the top. Core `Money::split` (largest remainder) already does this correctly. | SAL-02 | S2 |
| F-050 | RET (code review) | `SaleModel::void` (`:418-478`) never checks for returns. Voiding a sale after a partial return puts the full quantity back in stock and reverses the full revenue, so the returned part is counted twice. | RV-06, RV-15 | S1 |
| F-051 | RET (code review) | `ReturnModel::create` (`:57-95`) reads the quantity already returned without locking the sale or its lines. Two returns at the same time can over-return a line. | RV-16 | S2 |
| F-052 | CUS (code review) | Invoice and credit-note numbers come from `COUNT(*)+1` (`InvoiceModel.php:19`, `CreditNoteModel.php:26`) with no lock. Two documents at the same time get the same number; one fails on the unique key. | | S3 |
| F-053 | LOC (code review) | `TransferModel::transfer` (`:54-59`) checks availability before its transaction and never calls `lockProduct`; `dispatch()` does both. A one-step transfer can move stock that a sale took at the same moment. | | S2 |
| F-054 | TIER (code review) | `UpgradeModel::commit` (`:213-221`) writes each product's full quantity into a Main `stock_by_location` row. Main is meant to be derived, and nothing updates that row afterwards, so it goes stale. The wizard's tax, batch and supplier choices show in the preview but are never applied. | RV-26 | S2 |
| F-055 | BAT (code review) | `BatchModel::receiveStock` (`:178-206`) creates no cost lot even when a unit cost is given, so that stock is later costed at the product cost price; its movements get a NULL `reference_type`. | RV-17 | S3 |
| F-056 | CAT (code review) | `ProductModel` "margin" (`:38`, `:64`) is markup, (sell - cost) / cost; `AnalyticsModel:17` computes true margin. The same word shows two different numbers. | | S3 |
| F-057 | ANA (code review) | `AnalyticsModel::performers` and `categoryBreakdown` (`:21`, `:100`) inner-join categories, so products with no category vanish from analytics. | | S3 |
| F-058 | LOC, USR (code review) | `LocationModel::delete` (`:77-80`) and `UserModel::delete` (`:177-178`) run several DELETEs without a transaction; a failure halfway leaves partial data. | | S3 |
| F-059 | DAY (code review) | A sale checks "day open" and commits without locking the day row, so a sale can commit just after the day was closed. | RV-11 | S3 |
| F-060 | UOM (design review) | Four decimals do not remove all residue: a factor of 0.0833 (one piece of a 12-piece carton) times 12 pieces is 0.9996 carton, leaving a phantom 0.0004 in stock. | RV-03 | S3 |

### Reproduced by the concurrency demonstration (2026-10-11)

Run on a throwaway copy of the schema (`ims_race_test`, deleted afterwards; `ims_db` untouched), calling the same model methods the pages call, one process per person. A third connection held a row lock so both actions reached the clash point every run, then released it. Nothing fixed.

| ID | What was done | Result on today's code |
|---|---|---|
| F-051 | Sale of 5; two cashiers each return 4 at the same moment | Both accepted: 8 returned of 5 sold, stock 13 from a true 10, N4,000 refunded on a N2,500 sale |
| F-059 | Cashier passes the "day open" check (as `sales.php:8`); manager closes the day; the sale finishes | Sale saved after the day was closed; the closed day's count no longer matches stock |
| F-061 | Two Owners deactivate each other at the same moment | Both accepted; 0 active Owners left, so nobody can run the business. `UserModel::setActive` checks `ownerCount()` without a lock. |
| F-050 | Sale of 10 from 20; return 4; void the sale | Void allowed: stock 24 from a true 20, revenue N-2,000 from a true N0 |
| F-052 | Two credit sales to one customer at the same moment | Second sale fails with a duplicate `INV-000001` key error, so a real sale is refused |

| ID | Case | What happened | Links | Sev. (prov.) |
|---|---|---|---|---|
| F-061 | USR (concurrency demo) | Two Owners deactivating each other at the same moment both pass the "not the last Owner" check, leaving no active Owner. | | S2 |

Not reproduced: the 2026-10-09 missing Customer sync pointer (INT-06 passed). RV-02 code fix holds (DAY-02 passed).
