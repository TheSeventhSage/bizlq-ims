# Test run 1: baseline execution of the system test plan

**Date:** 2026-10-10. **Tester:** Claude Code (IMS session). **Rule applied:** record only, nothing fixed ([SYSTEM-TEST-PLAN.md](SYSTEM-TEST-PLAN.md) Sec. 0).
**Findings:** [TEST-FINDINGS-LOG.md](TEST-FINDINGS-LOG.md) section "Test-run findings", F-001 to F-040.

## Summary

| Part | Result |
|---|---|
| L0 static checks (syntax of 267 PHP files, no browser dialogs, LF line endings, no committed secrets, no em dash outside third-party vendor files) | all pass |
| Existing gate suites (22) | 22 suites, 883 of 883 checks pass |
| Plan cases run by script (4 suites) | 16 pass, 40 fail, 0 blocked |
| Browser sweep, 39 pages at 360 px and 1366 px as an Enterprise owner | 78 of 78 page views pass (no PHP or script errors, no sideways scroll, slowest 1.8 s) |
| CRM cases (CRM-01 to CRM-04) | **blocked**: no Customers app session was running |

Every failure reproduces a problem already recorded by the pre-test code review. No new class of defect was found; two existing ones turned out worse than read (see the log).

## Environment

- Windows dev machine, XAMPP PHP 8.2 and MariaDB, server clock Africa/Lagos; test servers on PHP built-in server; headless Chrome for the browser sweep.
- Disposable test businesses created and removed by each suite (names start with `__PLAN__`). The dev data was not changed, except that one suite updated the global "last acknowledged" time of Customer sync.
- Scripts: `database/tests/plan/` (`plan_rba.php`, `plan_money.php`, `plan_pay.php`, `plan_smb.php`, shared `_plan.php`); raw results in `database/tests/plan/results/run1.jsonl`.

## Harness corrections before the counted run

A dry run found four errors in the test scripts themselves (not in the product), corrected before the counted run: the form token was read from a page without a form; two controls compared against a wrong figure; a MariaDB time-zone offset of +14:00 is out of range (+13:00 used); the day-close form needs `?gate=1`. Every permission case now runs the same action as the Owner first, so a malformed request cannot pass as "refused".

## Results by case

| Case | Result | Detail | Links |
|---|---|---|---|
| RBA-00 test server started | **PASS** |  |  |
| RBA-00b all three users signed in and got a form token | **PASS** |  |  |
| RBA-02a a Cashier cannot void a sale (no sales.void) | **FAIL** | sale status after cashier post: cancelled | RV-01 |
| RBA-02b a Cashier cannot change a selling price (no products.manage) | **FAIL** | price after cashier post: 100 kobo | RV-01 |
| RBA-02c a Cashier cannot delete a product | **FAIL** |  | RV-01 |
| RBA-02d a Cashier cannot adjust stock (no inventory.manage) | **FAIL** | on hand 100 -> 50 | RV-01 |
| RBA-02e a Cashier cannot record an expense (no expenses.manage) | **FAIL** | expenses now 2 | RV-01 |
| RBA-02f a Cashier cannot create a category | **FAIL** | categories now 6 | RV-01 |
| RBA-02g a Cashier cannot open financial.php (no financials.view) | **FAIL** | status 200, financial content shown | RV-01 |
| RBA-02g a Cashier cannot open reports.php (no financials.view) | **PASS** | status 200 | RV-01 |
| RBA-02g a Cashier cannot open analytics.php (no financials.view) | **FAIL** | status 200, financial content shown | RV-01 |
| RBA-02g a Cashier cannot open product_lifecycle.php (no financials.view) | **FAIL** | status 200, financial content shown | RV-01 |
| RBA-03 a Cashier dashboard shows no profit figures | **FAIL** | status 200 | RV-01 |
| RBA-01a an Accountant cannot record a sale (no sales.record) | **FAIL** | sales now 4 | RV-01 |
| RBA-02h refused attempts appear in the audit log | **FAIL** | 0 denial(s) logged | RV-01 |
| TEN-01 pages with another business id show nothing of it | **PASS** |  |  |
| TEN-02 posting another business ids changes nothing | **PASS** | price 10000, status completed |  |
| ACC-07 /login.php form carries a CSRF token | **FAIL** |  | RV-20 |
| ACC-07 /forgot_password.php form carries a CSRF token | **FAIL** |  | RV-20 |
| SAL-01 gross is the exact sum of qty x price with no tax | **PASS** | gross 200001 |  |
| SAL-02 an order discount of N100 is allocated exactly, no line negative | **PASS** | discounts 3333/3333/3334 |  |
| SAL-03 VAT 7.5% on N1,000.00 is N75.00, gross N1,075.00 | **PASS** | tax 7500 gross 107500 |  |
| SAL-04 VAT on 13 kobo rounds half-up to 1 kobo; total tax equals the sum of line taxes | **PASS** | tax 1 kobo |  |
| SAL-05 a VAT-inclusive price option exists (shelf N1,075 = till N1,075) | **FAIL** | no setting for VAT-inclusive prices; VAT is always added on top | RV-07 |
| SAL-06a selling far below cost (N0.01 against cost N100) needs approval or a warning | **FAIL** | sale #1767 recorded silently at 1 kobo | RV-12 |
| SAL-06b a 100% line discount needs a permission or approval | **FAIL** | recorded with revenue 0 | RV-12 |
| SAL-07 a sale records how it was paid (cash, POS, transfer) | **FAIL** | payment_method is NULL; the sale form has no payment method | RV-04 |
| SAL-08 two lines of one product that exceed stock together are refused cleanly | **PASS** | refused: Insufficient stock: movement would drive quantity below zero. |  |
| CSH-01 expected cash = float N10,000 + cash N50,000 - refund N2,000 - drawer expense N5,000 = N53,000 | **FAIL** | system expects N98,000.00 | RV-04, RV-05 |
| FIN-02 P&L revenue is reduced by the N2,000 return (N98,000) | **FAIL** | P&L revenue N100,000.00 | RV-06 |
| FIN-03 P&L revenue equals the financial ledger | **FAIL** | P&L 10000000 vs ledger 9800000 | RV-06 |
| FIN-03b P&L and VAT report agree on net sales | **FAIL** | VAT report net 9800000 vs P&L 10000000 | RV-06 |
| FIN-01 dashboard revenue today equals independent SQL on completed sales | **PASS** |  |  |
| CUS-01 a credit sale of N5,000 over a N1,000 credit limit is refused or needs approval | **FAIL** | credit sale recorded, invoice #303 | RV-13 |
| RET-01 three returns of one item refund exactly the line (60 kobo) and its tax (5 kobo) | **FAIL** | refunded net 60, tax 6 | RV-16 |
| RET-02 a damaged return can be written off instead of going back on the shelf | **FAIL** | no option; on hand went back to 10 | RV-14 |
| UOM-02a selling 1 g of rice kept in kg leaves 9.999 kg | **FAIL** | on hand 10 kg | RV-03 |
| UOM-02b selling 250 g more leaves 9.749 kg | **FAIL** | on hand 9.75 kg | RV-03 |
| STK-01a on hand equals the sum of movements for every product | **PASS** | 10 products checked |  |
| STK-01b balance after is a continuous running total for every product | **PASS** | 0 product(s) with a break |  |
| DAY-05 a day opened at 18:00 yesterday still allows sales after midnight | **FAIL** | sales allowed: false | RV-11 |
| DAY-06 reopening a closed day is controlled and recorded | **FAIL** | closed=true, reopened=true, day audit entries=0 | RV-25 |
| PLN-03 one payment extends the plan once, even when webhook and callback race (15 trials) | **FAIL** | 12 of 15 trials gave two years | RV-08 |
| PLN-04 a charge of N1.00 against a N550,000 payment does not grant Pro | **FAIL** | plan is now pro | RV-09 |
| PLN-05 calls to Paystack have a connect and total timeout | **FAIL** | no CURLOPT_TIMEOUT / CURLOPT_CONNECTTIMEOUT in Paystack::request | RV-10 |
| PLN-01 after the trial the app sends the owner to the payment page | **PASS** | status 302 to http://ims.bizlq.test/upgrade.php |  |
| PLN-06 after expiry the owner can still read or export their own records | **FAIL** | export 302 http://ims.bizlq.test/upgrade.php; products 302 http://ims.bizlq.test/upgrade.php | RV-19 |
| DAY-02 stock added before opening is not counted twice: expected 7 equals on hand | **PASS** | expected 7, on hand 7 | RV-02 |
| CAT-03 stock bought at N300 keeps its cost after the cost price is raised to N800 | **FAIL** | COGS of the next sale is N800.00 | RV-17 |
| RET-03 a small shop can record a refund on a later day | **FAIL** | returns page: status 302 to http://ims.bizlq.test/index.php | RV-15 |
| DAY-04 the day-close count is typed by the person counting, not pre-filled | **FAIL** | physical count arrives pre-filled: name="physical_qty[1751]" step="0.01" min="0" required                      value="6.00"                      class="variance-input w-28 px-2 py-1 border border-slate-300 rounded text-sm text-right"                      data-expected="6.00"> | RV-23 |
| OPS-04 the app pins the database to Lagos time, so dates agree on a UTC server | **FAIL** | Database.php sets no time_zone; with a server clock of +13:00 the database says 2026-10-11 while the app says 2026-10-10 | RV-18 |
| STK-05 no business has stock that differs from its ledger | **FAIL** | #1 Default Business: 5 product(s); #878 E2E Stores: 3 product(s) | RV-22 |
| STK-05b no ledger row shows a negative balance | **FAIL** | 12 row(s) | RV-22 |
| INT-06 a sale made right after a business is switched on is in the feed | **PASS** | 1 pointer(s) |  |
| INT-05 an acknowledgement cannot link a sale of a business that has Customer sync off | **FAIL** | crm_customer_id is now 999999 | RV-21 |

Browser sweep: 78 page views pass. `customer_sync.php` answers 404 because Customer sync is off for that business, which is the designed behaviour.

## Coverage of the plan in this run

| Module | This run |
|---|---|
| ACC | ACC-07 run; ACC-01 to 06 covered by the twofactor and platform gates; registration and email delivery not run |
| TEN | TEN-01, TEN-02 pass; also covered by isolation checks in every gate |
| PLN | PLN-01, 03, 04, 05, 06 run; PLN-02 (real Paystack test card) and PLN-07 not run: needs Paystack test keys and the job runner |
| RBA | RBA-01 to RBA-03 run with Owner controls; RBA-04, 05 covered by the rbac and location gates |
| CAT, UOM, BAT | CAT-03, UOM-02 run; batches covered by the uom_batch gate; CAT-05 image abuse not run |
| STK, DAY | STK-01, STK-05, DAY-02, 04, 05, 06 run; others covered by integrity and movements gates |
| SAL, RET, CUS, CSH, FIN | run as listed above; invoices and receivables covered by the customer gate |
| PUR, LOC, ANA, NOT, API | covered by the purchasing, location, platform and reliability gates only |
| TAX | SAL-03, 04, 05 and FIN-03b run; TAX-02 to 05 (zero-rated, input VAT, e-invoicing) not run: features absent (RV-27, RV-28) |
| ORD, INT | order, integration, sso, lookup gates green; INT-05, INT-06 run |
| CRM | blocked: no Customers app session |
| SITE | not run: Lighthouse not installed on this machine |
| UI | UI-01 (L0) and UI-02 (browser sweep) run; UI-03 accessibility audit and real phones not run |
| OPS | OPS-04 run; OPS-01 (migrations on a production copy), OPS-02 backup drill, OPS-03 scheduler soak not run |
| Non-functional | performance with 10,000 products and 100,000 sales, penetration test, real devices: not run |

## Next

Step 2 of the agreed order: the inspection. Every finding is confirmed, rated and root-caused, and the owner decides the items marked "Decision needed". No fixes before that.
