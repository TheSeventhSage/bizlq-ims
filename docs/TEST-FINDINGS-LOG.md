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

### RV-02  Day-close "expected" double-counted stock added before opening (code fixed, data still wrong)
- Severity: **S1**   Module: DAY, STK   Profiles: all daily-mode businesses
- Found by: user report 2026-10-10 (BMW Car Body Frame showed 27 instead of 7)
- Where: `ClosingStockModel::getForDate`. Fixed in commits 1e57b02 and 29584d6 (expected now comes from the ledger).
- Still open: the close of 2026-10-08 for McRelish (tenant 923) **Toyota Chasis** saved expected 30 instead of 10, and posted a phantom +20 to stock (on-hand 18, should be about 0 or below). Three demo-business closing rows (tenant 445, 2026-08-01) are also inflated. The 2026-10-09 sale #1394 had no Customer sync pointer (cause unknown).
- Verify with: DAY-02, STK-05, INT-06.   Status: Recorded (code fixed, data correction pending a physical count)

### RV-03  Quantities computed to 4 decimals but stored with 2
- Severity: **S2**   Module: UOM, STK   Profiles: P5, P4
- Where: `SaleModel::create` rounds base quantity to 4 dp; `inventory.quantity`, `stock_movements.quantity`, `sale_items.quantity`, `stock_by_location.quantity`, `order_lines.quantity` are `DECIMAL(12,2)`; `product_uoms.factor` is `DECIMAL(12,4)`.
- Expected: selling 1 g of a product kept in kg takes 0.001 kg off stock.
- Actual (by reading): 0.001 is stored as 0.00, so stock does not move while money is recorded; repeated small sales drift.
- Verify with: UOM-02, UOM-04.   Status: Recorded

### RV-04  No payment method: every non-credit sale counts as cash
- Severity: **S1 for P2 to P4, S2 for P1**   Module: SAL, CSH
- Where: sales have `payment_type` cash or credit only; `sales.payment_method` is reserved and always NULL; `CashUpModel::expectedCash` sums all `payment_type = 'cash'` sales.
- Expected: record cash, POS card, bank transfer, USSD, and split payments; cash-up expects only real cash. Most in-person payments in Nigeria go through POS and transfers.
- Actual (by reading): a shop taking N30,000 by POS and N20,000 by transfer is told to expect N50,000 more cash than it holds.
- Verify with: SAL-07, CSH-01.   Status: Recorded

### RV-05  Cash-up ignores the opening float and cash expenses paid from the drawer
- Severity: **S2**   Module: CSH, EXP
- Where: `CashUpModel::expectedCash` = cash sales + cash receipts - cash refunds.
- Expected: + opening float - cash paid out (expenses, supplier cash payments).
- Verify with: CSH-01.   Status: Recorded

### RV-06  P&L and dashboard ignore returns; the VAT report does not
- Severity: **S1**   Module: FIN, RET
- Where: `FinancialModel::pnl` and `SaleModel::todayRevenue / todayGrossProfit / trend` read `sales` only. `ReturnModel` posts negative revenue and COGS to `financial_ledger`, but the P&L does not read the ledger. `TaxModel` subtracts returns.
- Expected: revenue, COGS and profit reduced by returns; P&L equal to the ledger.
- Actual (by reading): profit is overstated by every return; P&L and VAT report disagree.
- Verify with: FIN-02, FIN-03.   Status: Recorded

### RV-07  Prices are always tax-exclusive; VAT is added at the till
- Severity: **S2**   Module: SAL, TAX   Profiles: VAT-registered P2 to P4
- Where: `SaleModel::create` computes tax on top of the entered price; there is no VAT-inclusive price option.
- Expected: shops display the price the customer pays (FCCPC: shelf price must match the till). A VAT-inclusive mode is needed.
- Verify with: SAL-05.   Status: Recorded (Decision needed)

### RV-08  A payment can extend the plan twice
- Severity: **S2**   Module: PLN
- Where: `PaymentModel::markPaid` reads the payment status, then updates without a row lock or a conditional update. The webhook and the browser callback can run at the same moment for the same reference.
- Expected: one year added once.
- Actual (by reading): both can pass the "still pending" check and each add a year.
- Verify with: PLN-03.   Status: Recorded

### RV-09  Paid amount and currency are not checked
- Severity: **S2**   Module: PLN
- Where: `public/webhooks/paystack.php`, `public/payments/callback.php`, `PaymentModel::markPaid` grant the plan on `charge.success` / verify status without comparing `data.amount` and `data.currency` to the stored payment.
- Expected: grant only when amount and currency match (Paystack's own guidance).
- Verify with: PLN-04.   Status: Recorded

### RV-10  Paystack calls have no timeout
- Severity: **S3**   Module: PLN
- Where: `Paystack::request` sets no `CURLOPT_TIMEOUT` / `CURLOPT_CONNECTTIMEOUT`.
- Expected: a slow gateway cannot hang the payment page.
- Verify with: PLN-05.   Status: Recorded

### RV-11  The business day ends at midnight
- Severity: **S2**   Module: DAY   Profiles: P8
- Where: `BusinessDayModel::today()` and `isOpen()` use the calendar date; `SaleModel::create` refuses any date other than today.
- Expected: a day opened at 18:00 can trade past midnight (bars, lounges, 24-hour pharmacies).
- Actual (by reading): at 00:00 the open day no longer counts and sales are refused until a new day is opened.
- Verify with: DAY-05.   Status: Recorded (Decision needed)

### RV-12  No control on price changes and discounts at the till
- Severity: **S2**   Module: SAL, RBA
- Where: `sales.php` accepts any `unit_price` and line discount from the form; `SaleModel::create` caps a discount at the line, nothing more. No permission, limit, approval, or audit flag; selling below cost or at N0 is silent.
- Expected: price override and discounts above a limit need a permission or approval, and are flagged in the audit log.
- Verify with: SAL-06, CAT-02.   Status: Recorded (Decision needed)

### RV-13  Customer credit limit is never enforced
- Severity: **S2**   Module: CUS   Profiles: P4
- Where: `customers.credit_limit` is stored; `SaleModel::create` and `InvoiceModel::createForSale` do not check it.
- Verify with: CUS-01.   Status: Recorded

### RV-14  Every return goes back into sellable stock
- Severity: **S2**   Module: RET, STK
- Where: `ReturnModel::create` always posts a `return` movement into stock.
- Expected: choose "back to stock" or "damaged / write off".
- Verify with: RET-02.   Status: Recorded

### RV-15  SMB has no refund path after the day
- Severity: **S2**   Module: RET   Profiles: P1
- Where: returns are an Enterprise feature; SMB has same-day void only.
- Expected: a small shop can record a refund on a later day so money and stock stay right.
- Verify with: RET-03.   Status: Recorded (Decision needed)

### RV-16  Partial returns may not add up to the original line
- Severity: **S3**   Module: RET
- Where: `ReturnModel::create` pro-rates net per return (`Money::ratio`) and recomputes tax per return instead of pro-rating the original tax.
- Expected: three returns of one third refund exactly the original line and its tax.
- Verify with: RET-01.   Status: Recorded

### RV-17  SMB cost of goods follows the latest cost price
- Severity: **S2**   Module: CAT, FIN   Profiles: P1
- Where: SMB COGS uses `products.cost_price` at the time of sale; editing the cost price revalues all stock on hand.
- Expected: a stated costing method (weighted average or FIFO) for stock bought at different prices.
- Verify with: CAT-03.   Status: Recorded (Decision needed)

### RV-18  Database time zone is not set by the app
- Severity: **S2**   Module: OPS, DAY, FIN
- Where: `Database` never runs `SET time_zone`; PHP uses Africa/Lagos. Code compares PHP dates with MySQL `CURDATE()`, `NOW()` and `created_at`. Dev works because the machine is in Lagos time.
- Expected: identical dates on a server whose MySQL runs in UTC.
- Actual (by reading): between 00:00 and 01:00 Lagos time the two disagree (day-close expected, trends, Stock Changes date filters).
- Verify with: OPS-04.   Status: Recorded

### RV-19  After the trial or plan ends, the owner cannot reach their own data
- Severity: **S2**   Module: PLN   (NDPA access and portability)
- Where: `Auth::require` hard paywall allows only the payment pages.
- Expected: read-only access or an export of the business's own records.
- Verify with: PLN-06.   Status: Recorded (Decision needed)

### RV-20  Sign-in, forgot-password and reset forms have no CSRF token
- Severity: **S3**   Module: ACC
- Where: `public/login.php`, `forgot_password.php`, `reset_password.php`, `superadmin/login.php`.
- Verify with: ACC-07.   Status: Recorded

### RV-21  Customer sync acknowledgement writes links by id without the business
- Severity: **S3**   Module: INT
- Where: `FeedModel` (around line 270) updates `sales.crm_customer_id` / `customers.crm_customer_id` by id only. The call is signed and comes from the trusted CRM.
- Expected: scope by tenant as defence in depth.
- Verify with: INT-05.   Status: Recorded

### RV-22  Legacy stock drift on demo and seed businesses
- Severity: **S3**   Module: STK, OPS
- Where: 12 products on tenants 1, 445 and 878 have on-hand different from the sum of movements; old `opening` / `closing` movement types hold snapshots, not changes; 12 ledger rows show negative balance after.
- Expected: real businesses start clean; legacy rows explained or migrated.
- Verify with: STK-05.   Status: Recorded

### RV-23  Day close pre-fills the physical count with the expected count
- Severity: **S2**   Module: DAY, UI
- Where: `closing_stock.php` pre-fills each physical count with expected. Saving without counting records zero variance; with a wrong expected (RV-02) it wrote phantom stock.
- Expected: the count is typed, or the screen makes untouched rows obvious.
- Verify with: DAY-04.   Status: Recorded (Decision needed)

### RV-24  Order page does not hold stock
- Severity: **S3** (by design, D5 deferred)   Module: ORD
- Where: `OrderModel`. A customer can be told an item is available and the confirm later fails. The request price is honoured at confirm even if the price changed (intended).
- Verify with: ORD-03.   Status: Recorded

### RV-25  A closed day can be reopened from the opening screen
- Severity: **S3**   Module: DAY
- Where: `opening_stock.php` calls `BusinessDayModel::openDay()`, whose upsert sets a closed day back to open. Combined with RV-01, any user can do it.
- Verify with: DAY-06.   Status: Recorded

### RV-26  Upgrading to Enterprise switches the business to continuous mode
- Severity: **S3**   Module: DAY, Tier
- Where: `UpgradeModel` commit sets `operating_mode = 'continuous'`, so daily open and close stop.
- Expected: the owner chooses, or is told clearly.
- Verify with: DAY-09.   Status: Recorded (Decision needed)

### RV-27  No e-invoicing with the NRS
- Severity: **S2 for businesses over the threshold**   Module: TAX, CUS
- Where: invoices are printable PDFs only. Large taxpayers have had to use NRS e-invoicing (Merchant Buyer Solution) since 31 July 2026; medium businesses are being onboarded.
- Verify with: TAX-05.   Status: Recorded (Decision needed)

### RV-28  VAT cannot tell zero-rated from exempt, and input tax covers stock purchases only
- Severity: **S2**   Module: TAX   Profiles: VAT-registered businesses
- Where: tax classes are a rate only; `TaxModel` input tax = tax on goods received (GRN). The Nigeria Tax Act 2025 lets input VAT on services and fixed assets be recovered, and treats zero-rated (recoverable) and exempt (not recoverable) differently.
- Expected: zero-rated and exempt classes; input VAT on expenses and assets where allowed.
- Verify with: TAX-02, TAX-03.   Status: Recorded

---

## Test-run findings

_None yet. Entries start at F-001 for the IMS and CRM-001 for the Customers app._
