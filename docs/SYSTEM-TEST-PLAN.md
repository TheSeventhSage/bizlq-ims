# BIZLQ System Test Plan (IMS, Customers app, integration, order page, site)

**Status:** approved to write 2026-10-10; not yet executed.
**Goal:** decide, with evidence, whether BIZLQ is ready for production use by any sales business in Nigeria, from a one-person kiosk to a multi-branch distributor.
**Owner of execution:** Claude Code for the IMS, the integration and the site; the Customers (CRM) session for the CRM side; the business owner for user acceptance.
**Companion document:** [TEST-FINDINGS-LOG.md](TEST-FINDINGS-LOG.md), where every error is recorded.

---

## 0. Strict rule: record first, fix later

> **During a test run, nothing is fixed.** Every misbehaviour, error, bug, wrong figure, confusing screen or broken promise is
> **recorded in [TEST-FINDINGS-LOG.md](TEST-FINDINGS-LOG.md) the moment it is seen**, with the steps, the expected result, the
> actual result and the evidence (output, screenshot path, query result). The tester then continues the run.
>
> - No code, data, configuration or test is changed to make a test pass while a run is in progress.
> - A test that cannot continue because of a finding is marked **Blocked** and the run moves to the next test.
> - Only when the run is complete do we **inspect** every finding: confirm it, find the root cause, group duplicates, rate it,
>   and agree what must be done. Fixes come after that review, each with a regression test, and the affected tests are re-run.
> - Findings already known before the run (from the code review in the log, section "Pre-test review") are **confirmed or
>   rejected by tests**, not fixed early.

---

## 1. Scope

| In scope | Notes |
|---|---|
| IMS (Inventory): all 52 tenant pages, super admin, REST API, jobs, webhooks | `ims/` |
| Customers app (CRM): all pages, pull job, backfill, import, SSO client | `crm/`, executed by the CRM session |
| Integration: change feed, snapshot, resync, SSO, session revalidation, live lookup, signing | both apps and `bizlq/core` |
| Public order page and the Orders screen | `ims/public/order.php`, `orders.php` |
| Marketing site | `site/` (content truth, links, CSP, performance) |
| Operations: migrations, scheduler, backups, restore, monitoring, configuration | dev and a production-like server |

**Out of scope for this round:** payment collection on the order page (D5, deferred), e-invoicing integration with the NRS
(recorded as a compliance gap, not tested), load beyond the targets in Sec. 9.

---

## 2. Who the product must work for (modular breakdown)

Each business profile uses a subset of modules. A test run can be limited to one profile; the release decision needs all.

| Profile | Example | Tier / plan | Modules that matter most |
|---|---|---|---|
| **P1 Kiosk** | provisions kiosk, one owner, phone only | SMB, trial then Pro | ACC, PLN, CAT, STK, DAY, SAL, EXP, FIN, UI |
| **P2 Shop with attendants** | supermarket with 2 to 5 staff | Enterprise | P1 + RBA, CSH, RET, CUS |
| **P3 Multi-branch retailer** | 3 branches and a store room | Enterprise | P2 + LOC, PUR, ANA |
| **P4 Wholesaler / distributor** | cartons and dozens, credit customers | Enterprise | P3 + UOM, CUS (credit, invoices), TAX |
| **P5 Loose or weighed goods** | rice by the mudu, cement by the bag, fabric by the yard | any | UOM, STK precision, SAL rounding |
| **P6 Expiry goods** | pharmacy, cosmetics, food | Enterprise | BAT (FEFO), RET, STK |
| **P7 Online / WhatsApp seller** | sells by link and phone | any | ORD, INT, CRM |
| **P8 Late-night trade** | bar, lounge, 24-hour pharmacy | any | DAY across midnight, SAL, CSH |

---

## 3. Test levels

| Level | What | How | Where |
|---|---|---|---|
| L0 Static | syntax, CSP lint, no native dialogs, no em dashes, line endings, secrets not committed | scripts | repo |
| L1 Unit | pure functions: Money, Phone, signing, contracts, slug rules, VAT maths, rounding | PHP CLI suites | `vendor/bizlq/core/tests`, `database/tests` |
| L2 Module | one model or page with the database: rules, permissions, isolation | gate suites (22 today) plus new suites per module in Sec. 6 | `database/tests` |
| L3 Subsystem | modules together: sale to stock to ledger to P&L; return to stock to VAT; purchase to cost to COGS | scenario suites | `database/tests` |
| L4 Integration | IMS with CRM, Paystack (test mode), mail, scheduler | real servers, stub providers, Paystack test keys | two-app run |
| L5 System / E2E | full journeys in a real browser, per profile | headless and real Chrome, real phones | Sec. 7 |
| L6 Non-functional | security, performance, reliability, backup and restore, accessibility, compatibility, data protection | Sec. 9 | |
| L7 Acceptance | the owner runs the day-in-the-life scripts; one pilot business for a week | Sec. 11 | |

---

## 4. Environments and data

- **Test database:** a fresh schema from `database/migrate.php`, plus a copy of the dev database (real-shaped data, including the known bad records) for regression.
- **Clock:** tests that depend on the date run with the PHP and MySQL clocks set, and are repeated with the **server in UTC and PHP in Africa/Lagos** (the production shape) and around **23:55 to 00:05**.
- **Devices:** low-end Android (Chrome, 360 px, 2 GB RAM), iPhone Safari, desktop Chrome and Edge at 1366 and 1920 px.
- **Network:** normal, throttled "Fast 3G", and offline mid-action.
- **Roles:** SMB owner; Enterprise Owner, Manager, Cashier, Accountant, a custom role with one permission, and a user limited to one location.
- **Fixed fixtures:** one business per profile P1 to P8, with known products (including weighed goods, cartons, expiry batches), customers, suppliers and opening stock, so every expected figure can be computed by hand.

---

## 5. Severity, status and exit criteria

| Severity | Meaning |
|---|---|
| **S1 Critical** | wrong money or stock, data loss, cross-business data leak, security bypass, cannot trade |
| **S2 Major** | a business rule is wrong or missing for a real profile, a figure is misleading, a common task fails |
| **S3 Minor** | edge case, rounding of a kobo, confusing wording, recoverable error |
| **S4 Cosmetic** | layout, spelling, visual polish |

Status of a finding: **Recorded** (as found), **Confirmed** (reproduced at inspection), **Rejected** (not a defect), **Duplicate**,
**Decision needed** (the owner chooses the rule), then after fixing **Fixed**, **Verified**.

**Production exit criteria:** zero open S1; every S2 either fixed or accepted by the owner in writing with a workaround; all
L2 to L5 tests for the target profiles pass; backup and restore drill passed; pilot week passed with no S1 or S2.

---

## 6. Module catalogue and test cases

Each case has an ID, what to do, and the expected result. "Precision" cases state the exact kobo or quantity expected.
Cases marked (RV-nn) verify a finding from the pre-test review.

### ACC Accounts, sign-in, sessions
| ID | Case | Expected |
|---|---|---|
| ACC-01 | Register a business; verify email; first sign-in | trial of 14 days starts; one owner; no card asked |
| ACC-02 | Sign in by username and by email; wrong password 5 times | lockout after the configured attempts, clear message |
| ACC-03 | 11 sign-in attempts in 5 minutes from one network | the 11th is refused with a wait message |
| ACC-04 | Password reset end to end; reuse the link | second use refused; old password stops working |
| ACC-05 | Two-step sign-in: enrol, sign in, use a recovery code, owner requires it for all | each works; a user without it is sent to set it up |
| ACC-06 | Idle 60 minutes, then click | sent to sign in; no data shown |
| ACC-07 | Forms without a CSRF token (sign-in, forgot password, reset) | record behaviour (RV-20) |

### TEN Business isolation
| ID | Case | Expected |
|---|---|---|
| TEN-01 | For every page with an `id` in the URL, open another business's id | not found; nothing leaked |
| TEN-02 | For every POST that takes an id, post another business's id | refused; nothing changed |
| TEN-03 | Same phone, same product name, same order code in two businesses | kept apart everywhere (IMS, CRM, order page) |
| TEN-04 | API token of business A on business B data | refused |

### PLN Plans, trial, paywall, billing
| ID | Case | Expected |
|---|---|---|
| PLN-01 | Trial day 14, day 15 | full access, then only the payment page |
| PLN-02 | Pay Pro with a Paystack test card | Pro for one year from the later of now and the current expiry |
| PLN-03 | Webhook and browser callback for the same payment at the same moment | plan extended once (RV-08) |
| PLN-04 | Verify response or webhook with an amount different from the one initialised | not granted; logged (RV-09) |
| PLN-05 | Paystack slow or down during verify | page answers within a timeout; payment applied later by the sweep (RV-10) |
| PLN-06 | Expired business wants its data | record whether the owner can export (RV-19) |
| PLN-07 | Renewal reminders 7 and 1 day before expiry | sent once each |

### RBA Roles and permissions (every page, every action)
| ID | Case | Expected |
|---|---|---|
| RBA-01 | Build the matrix: every page and POST action against Owner, Manager, Cashier, Accountant, a one-permission role | each allowed or refused exactly as the role table in the README says (RV-01) |
| RBA-02 | Cashier posts directly: void a sale, edit a price, delete a product, adjust stock, add an expense, open financial reports | all refused on the server, audit log shows the refusal (RV-01) |
| RBA-03 | Cashier dashboard | no profit or cost figures shown unless the role allows financials |
| RBA-04 | User limited to one location sells, adjusts, counts, transfers elsewhere | refused |
| RBA-05 | Owner role cannot be removed or demoted | refused |

### CAT Catalogue
| ID | Case | Expected |
|---|---|---|
| CAT-01 | Create a product with opening quantity | one ledger row "Initial stock", balance after equals the quantity |
| CAT-02 | Selling price below cost, or zero | record behaviour; expected: warning, not silent (RV-12) |
| CAT-03 | Change cost price with stock on hand (SMB) | record effect on COGS of stock bought earlier (RV-17) |
| CAT-04 | Delete a product that has stock and history | soft delete; history kept; not sellable |
| CAT-05 | Image upload: large, wrong type, PHP file renamed .jpg | size and type refused |

### UOM Units of measure (P4, P5)
| ID | Case | Expected |
|---|---|---|
| UOM-01 | Base pieces, carton = 24; sell 2 cartons at N12,000 a carton | 48 pieces leave stock; revenue N24,000.00 exactly |
| UOM-02 | Base kg, unit gram = 0.001; sell 1 g, 250 g, 1,999 g | stock falls 0.001, 0.25, 1.999 kg exactly (precision, RV-03) |
| UOM-03 | Base piece, half-carton = 12; return 1 half-carton | 12 pieces back |
| UOM-04 | Repeating factors (1/3) | money exact to the kobo from the typed quantity; stock never drifts over 100 sales |

### BAT Batches and expiry (P6)
| ID | Case | Expected |
|---|---|---|
| BAT-01 | Two batches, different expiry; sell more than the first | soonest expiry used first, then the next |
| BAT-02 | Void and return of a batch sale | stock goes back to the exact batches |
| BAT-03 | Expired batch | not sold, or clearly warned (record behaviour) |
| BAT-04 | Near-expiry notification | raised at the configured days |

### STK Stock ledger (principle: stock is only the ledger; days gate access)
| ID | Case | Expected |
|---|---|---|
| STK-01 | After any sequence of create, sale, void, return, adjust, count, transfer, receive | on-hand equals the sum of movements; balance after chain is continuous |
| STK-02 | Two cashiers sell the last unit at the same time | one sale succeeds, one is refused; never negative |
| STK-03 | Adjustment without a reason; adjustment below zero | refused |
| STK-04 | Stock Changes page: every category card equals the rows behind it; CSV equals the screen | exact |
| STK-05 | Run the drift probe on every business | zero drift for real businesses; legacy drift listed (RV-22) |
| STK-06 | Stock Changes filters by date, product, category, type and location | correct rows only |

### DAY Business day
| ID | Case | Expected |
|---|---|---|
| DAY-01 | Open with counts that differ from on-hand | difference posted as an opening count with the reason |
| DAY-02 | Close: expected equals on-hand for every product | (RV-02 regression) product created with stock before opening shows the right expected |
| DAY-03 | Close with a physical count different from expected | variance recorded; reason required; stock set to the count |
| DAY-04 | Close without changing the pre-filled count | record behaviour (RV-23) |
| DAY-05 | Trade continues past midnight (P8) | record: can the cashier keep selling? (RV-11) |
| DAY-06 | Reopen a closed day; sell; close again | record who can reopen and whether it is audited (RV-25) |
| DAY-07 | Earlier day left open | banner; closing it uses the balance at the end of that day |
| DAY-08 | Enterprise continuous mode; period lock | voids and adjustments on or before the lock refused |
| DAY-09 | Upgrade to Enterprise | record that operating mode switches to continuous and whether the owner is told (RV-26) |

### SAL Sales
| ID | Case | Expected (precision) |
|---|---|---|
| SAL-01 | 3 lines, no tax | gross = sum of qty x price, to the kobo |
| SAL-02 | Line discount N50.00 on a N333.33 line; order discount N100 across 3 lines | allocation sums exactly to N100.00; no line negative |
| SAL-03 | VAT 7.5% on N1,000.00 | tax N75.00; gross N1,075.00 |
| SAL-04 | VAT on N0.13 and on 1,000 lines of N0.07 | per-line rounding half-up; total tax equals the sum of line taxes; documented |
| SAL-05 | Shelf price is VAT-inclusive N1,075 | record: can the shop sell at N1,075 total? (RV-07) |
| SAL-06 | Cashier changes the unit price to N1 or gives a 100% discount | record: no limit or approval (RV-12) |
| SAL-07 | Payment method: cash, POS card, transfer, split | record: no capture (RV-04) |
| SAL-08 | Same product on two lines exceeding stock in total | refused cleanly |
| SAL-09 | Void same day; void tomorrow; void after close | allowed, refused, refused |
| SAL-10 | Receipt shows business name, items, VAT, total, code; prints on 58 mm | correct and legible |
| SAL-11 | Customer phone on a sale with Customer sync on and off | stored and fed only when on |

### RET Returns and credit notes
| ID | Case | Expected |
|---|---|---|
| RET-01 | Return 1 of 3 at N333.33 with VAT, then 1, then 1 | total refunded equals the original line plus its tax exactly (RV-16) |
| RET-02 | Return a damaged item | record: it goes back into sellable stock (RV-14) |
| RET-03 | SMB customer returns goods two days later | record: no refund path (RV-15) |
| RET-04 | Credit note applied to the next credit invoice | applied; remainder kept |
| RET-05 | Return more than sold | refused |

### CUS Customers, credit, invoices
| ID | Case | Expected |
|---|---|---|
| CUS-01 | Credit sale over the customer's credit limit | record: allowed today (RV-13) |
| CUS-02 | Part payments, overpayment, payment on a voided invoice | balance correct; overpayment refused |
| CUS-03 | Aged receivables buckets at 0, 30, 60, 90+ days | exact amounts |
| CUS-04 | Two customers with the same number typed differently | second refused, names the first |
| CUS-05 | Invoice print and email | figures equal the sale; email delivered by the queue |

### PUR Purchasing and cost
| ID | Case | Expected |
|---|---|---|
| PUR-01 | PO, partial receipt, full receipt, cancel | stock in only on receipt; statuses right |
| PUR-02 | Two receipts at N100 and N120; sell 15 of 10 + 10 | COGS N1,600.00 (FIFO) |
| PUR-03 | Receive with VAT on the PO line | input tax counted once |
| PUR-04 | Stock that existed before purchasing | COGS falls back to the product cost |

### LOC Locations and transfers
| ID | Case | Expected |
|---|---|---|
| LOC-01 | Transfer with in-transit, receive, cancel | in transit belongs to no location; totals unchanged |
| LOC-02 | Sum of locations equals the product total after every action | exact |
| LOC-03 | Sell at a branch with no stock there but stock at Main | refused at the branch |

### CSH Cash-up
| ID | Case | Expected |
|---|---|---|
| CSH-01 | Cash sales N50,000, POS N30,000, transfer N20,000, cash refund N2,000, cash expense N5,000, float N10,000 | record what "expected cash" says against the true drawer N53,000 (RV-04, RV-05) |
| CSH-02 | Variance over the threshold | needs approval by `cash.approve` |
| CSH-03 | Per-location cash-up | only that location's sales |

### EXP Expenses
| ID | Case | Expected |
|---|---|---|
| EXP-01 | Add, edit, delete with receipt image | ledger and P&L follow; audit entries |
| EXP-02 | Zero or negative amount | refused |

### FIN Figures: dashboard, P&L, reports, exports
| ID | Case | Expected |
|---|---|---|
| FIN-01 | Dashboard tiles equal independent SQL for the same day | exact |
| FIN-02 | P&L after a return | revenue and profit reduced by the return (RV-06) |
| FIN-03 | P&L equals the financial ledger for the same period | identical |
| FIN-04 | Very large figures (N1,245,499,999.96) | shown in full, no overflow |
| FIN-05 | CSV export opens in Excel with correct numbers and dates | exact |

### TAX Tax and compliance
| ID | Case | Expected |
|---|---|---|
| TAX-01 | Standard rate 7.5% (Nigeria Tax Act 2025, unchanged from 2026) | applied per line |
| TAX-02 | Zero-rated item (basic food) versus exempt item | record: the system cannot tell them apart (RV-28) |
| TAX-03 | VAT report: output tax minus returns minus input tax | exact; input tax on services and assets (allowed from 2026) is not captured (RV-28) |
| TAX-04 | Small business under the turnover threshold (reported as N50m, to be confirmed) | can run with no VAT at all |
| TAX-05 | E-invoicing (NRS MBS) for a business over the threshold | recorded as a gap (RV-27) |

### ANA Analytics, reorder, lifecycle
| ID | Case | Expected |
|---|---|---|
| ANA-01 | Top and slowest sellers, dead stock, category breakdown | equal independent SQL |
| ANA-02 | Reorder suggestions and auto-draft PO | quantities follow the documented formula |

### NOT Notifications, jobs, email
| ID | Case | Expected |
|---|---|---|
| NOT-01 | Low stock, near expiry, trial ending, daily summary | each once, to the right people |
| NOT-02 | SMTP down | job retried with back-off; app not slowed |

### API REST API
| ID | Case | Expected |
|---|---|---|
| API-01 | Each resource with a valid token, wrong scope, revoked token, 121 requests in a minute | data, 403, 401, 429 |

### ORD Public order page and Orders screen
| ID | Case | Expected |
|---|---|---|
| ORD-01 | Pick several products, change quantities, send | one request with the right lines and total |
| ORD-02 | Phone without the script, and from a phone on the local network | page works; Send visible |
| ORD-03 | Price changed after the request; stock gone at confirm | sale at the request price; confirm refused with a reason, order back to waiting (RV-24) |
| ORD-04 | Abuse: honeypot, rate limit, caps, CSRF | as documented |
| ORD-05 | Confirm creates exactly one sale under a double click | one sale |

### INT Integration with the Customers app
| ID | Case | Expected |
|---|---|---|
| INT-01 | Sale with phone appears in the CRM within one pull interval (3 minutes on dev) | totals equal per phone |
| INT-02 | Void, customer edit, feed purge past the cursor (409), CRM restored from backup | as in the runbook |
| INT-03 | SSO round trip, sign-out both ways, role change, plan expiry | honoured within 2 minutes |
| INT-04 | Lookup when the CRM is slow or down | sale never delayed |
| INT-05 | Ack carrying a link for another business's sale id | record whether the IMS refuses it (RV-21) |
| INT-06 | Sale made just after a business is switched on | it is in the feed (open question from 2026-10-09: sale #1394 had no pointer) |

### CRM Customers app (run by the CRM session)
| ID | Case | Expected |
|---|---|---|
| CRM-01 | Customer book: search, filters, gone-quiet list, totals against independent recomputation | exact |
| CRM-02 | WhatsApp link, templates, tags, notes, CSV import and export | correct; phone format right |
| CRM-03 | Isolation, permissions `crm.view` / `crm.manage`, sync page, retry | as documented |
| CRM-04 | Code review of the CRM for the same classes of defect as Sec. 12 | findings logged with prefix CRM- |

### SAD Super admin
| ID | Case | Expected |
|---|---|---|
| SAD-01 | Separate sign-in; plan override; Enterprise grant; Customer sync switch; audit | each audited; tenant session cannot reach it |

### UI User experience
| ID | Case | Expected |
|---|---|---|
| UI-01 | No browser alert, confirm or prompt anywhere | in-app dialog only |
| UI-02 | Every page at 360 px | no sideways scroll; buttons reachable; bottom bars do not hide content |
| UI-03 | Keyboard only, screen reader labels, contrast | WCAG AA |
| UI-04 | Copy is plain and true; errors say what to do | |

### SITE Marketing site
| ID | Case | Expected |
|---|---|---|
| SITE-01 | Every claim against the product (prices, trial, features) | true |
| SITE-02 | Lighthouse mobile 95+ on all four scores; no external requests | |

### OPS Operations
| ID | Case | Expected |
|---|---|---|
| OPS-01 | Migrations on a fresh database and on a copy of production; run twice | clean, idempotent |
| OPS-02 | Backup, delete, restore, verify figures | identical |
| OPS-03 | Scheduler: CRM pull every 3 minutes, IMS jobs | both run unattended; failures logged |
| OPS-04 | Server in UTC, PHP in Lagos | dates and day boundaries correct (RV-18) |
| OPS-05 | Health endpoint and logs | report problems without leaking data |

---

## 7. End-to-end journeys (L5, real browser, per profile)

1. **P1 A day at the kiosk:** register, add 10 products with stock, open the day, 30 sales (some with phone), 1 void, 2 expenses, close with one difference, read the dashboard and P&L. Every figure is checked against a hand calculation sheet.
2. **P2 Attendants:** owner creates a Cashier; the Cashier sells, tries to void, edit a price and view profit; cash-up at close with cash, POS and transfer payments.
3. **P3 Branches:** receive a PO into Main, transfer to a branch (in transit), sell at the branch, count at the branch, close.
4. **P4 Wholesale credit:** carton sales on credit, part payment, credit note, aged receivables, monthly VAT report.
5. **P5 Weighed goods:** sell 1 g, 250 g, half a bag; check stock to the gram after 100 sales.
6. **P6 Pharmacy:** two batches, FEFO sale, return of an expired item, near-expiry alert.
7. **P7 Online seller:** share the order link, a customer orders on a phone, the shop confirms, the customer appears in the CRM, lookup on the next sale.
8. **P8 Night trade:** open at 18:00, sell through 00:30, close at 02:00.
9. **Month end:** P&L, VAT report, stock valuation, CSV exports, against an accountant's independent sheet.

---

## 8. Figure precision rules to assert everywhere

- Money is integer kobo; rounding is half-up to the kobo; display is two decimals (or none for whole naira where designed).
- For every sale: `gross_total = revenue + tax_total`; `revenue = sum(line_revenue)`; `line_revenue = list_total - discount`; `tax = sum(line tax)`.
- For every product: `on-hand = sum(movements)`; every `balance_after` equals the running total; sum of locations equals the total.
- `P&L revenue = financial ledger revenue` for any period, returns included.
- Cash-up: `expected cash = float + cash sales + cash receipts - cash refunds - cash expenses` (target rule; the current rule is recorded in RV-04, RV-05).
- Quantities: stored precision must be at least the precision of the smallest unit factor (target: 4 decimals; current: 2, RV-03).
- VAT: 7.5% standard; zero-rated and exempt kept distinct; input tax recoverable per the Nigeria Tax Act 2025.

---

## 9. Non-functional tests

| Area | Tests | Target |
|---|---|---|
| Security | OWASP top 10 walk-through; permission matrix (RBA); session fixation; CSRF on every form; upload abuse; SQL injection on every filter; XSS in every free-text field; secrets in logs | no S1 |
| Performance | dashboard, sales screen, Stock Changes with 10,000 products and 100,000 sales; order page on Fast 3G | under 2 s server time; order page usable under 5 s on Fast 3G |
| Concurrency | last-unit race, double confirm, double payment callback, two closings at once | no double effect |
| Reliability | CRM down, SMTP down, Paystack down, database restart mid-sale | sale atomic; nothing half-written |
| Backup and restore | full drill; CRM restore and resync | identical figures |
| Accessibility | WCAG 2.1 AA on the order page, sales screen, dashboard | pass |
| Compatibility | devices and browsers in Sec. 4 | pass |
| Data protection (NDPA 2023, GAID 2025) | privacy notice; consent text on the order page; access and deletion of a customer's data in both apps; retention; breach response plan (72 hours to the NDPC) | documented and working |

---

## 10. Order of execution

1. L0 and the existing 22 IMS suites plus the CRM's 9 suites, as a baseline (results logged, nothing fixed).
2. Confirm or reject every pre-test review finding (RV-nn) with the cases that cite it.
3. Module cases (Sec. 6) by profile: P1, P2, P4, P3, P5, P6, P7, P8.
4. Integration (INT) and CRM (by the CRM session).
5. Journeys (Sec. 7) in a real browser.
6. Non-functional (Sec. 9).
7. **Inspection meeting:** every finding confirmed, rated, root-caused, and given a decision.
8. Fixes with regression tests; re-run of affected cases; then acceptance (Sec. 11).

## 11. Acceptance and pilot

The owner runs journeys 1, 2 and 7 personally. One real business pilots for a week with the daily drift probe and lag
monitor; any S1 or S2 stops the pilot.

## 12. Evidence and reporting

Each executed case records: date, tester, environment, steps, expected, actual, pass or fail, evidence path. A summary at the
end of each run lists counts by module and severity. Failures go only to the findings log; this plan is not edited during a run.

## 13. Sources used for real-world rules

- VAT stays at 7.5% under the Nigeria Tax Act 2025 from 1 January 2026; zero-rated and exempt lists expanded; input VAT on services and fixed assets now recoverable: [BDO](https://www.bdo.global/en-gb/insights/tax/indirect-tax/nigeria-new-legislation-includes-important-changes-to-vat-rules), [Baker Tilly Nigeria](https://www.bakertilly.ng/insights/nigerias-2025-tax-reform-acts-explained).
- Small company definition reported as turnover up to N50 million (to be confirmed against the Act): [BusinessDay](https://businessday.ng/?p=1172670), [Mondaq](https://webiis10.mondaq.com/nigeria/tax-authorities/1734342/the-nigerian-tax-reforms-what-it-means-for-msmes-and-individuals).
- E-invoicing through the NRS Merchant Buyer Solution: large taxpayers by 31 July 2026, medium businesses onboarding from 2026: [ThisDay](https://thisdaylive.com/2026/07/20/nrs-issues-large-taxpayers-july-31-deadline-for-e-invoicing-compliance), [TechCabal](https://techcabal.com/2026/04/16/all-you-need-to-know-about-e-invoicing-in-nigeria/).
- Shelf price must match the till price (FCCPC): [ThisDay](https://www.thisdaylive.com/index.php/2026/07/30/fccpc-tasks-dealers), [NAN](https://nannews.ng/fccpc-lascopa-warn-businesses-against-indiscriminate-pricing-deficient-labelling/).
- Most in-person payments go through POS and transfers, not cash alone: [TechCabal](https://techcabal.com/?p=179521), [Intelpoint](https://intelpoint.co/insights/digital-payment-methods-are-expected-to-grow-over-100-by-2027-making-up-a-larger-share-of-pos-transaction-value/).
- NDPA 2023 and GAID 2025: breach notice within 72 hours, retention schedules, consent for direct marketing: [Mondaq](https://www.mondaq.com/nigeria/privacy-protection/1606106/the-nigeria-data-protection-commission-issues-the-general-application-and-implementation-directive-2025-gaid), [KPMG](https://assets.kpmg.com/content/dam/kpmg/ng/pdf/2025/05/Review%20of%20the%20NDPA%20General%20Application%20and%20Implementation%20Directive%20(GAID)%202025.pdf).
