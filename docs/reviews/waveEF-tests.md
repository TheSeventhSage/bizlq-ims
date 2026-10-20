# Waves E and F test record (commit 89fe53a)

Tester and findings recorder. Worktree `_review/wf-qa`, database `ims_wfq_test` (guard `ims_wfq_noguard`). Old-code runs used a second worktree at d4c78f2 and 072e8fa with database `ims_wfqold_test` (removed afterwards). Both test databases are dropped. Probe scripts are left untracked in `database/tests/_wfq_*.php`.

## 1. Full suite, twice

| Run | Result | Plan cases | Flakiness |
|---|---|---|---|
| 1 | exit 0, 1836 of 1836 checks, ALL GREEN (3m28s) | plan_money 23, plan_pay 5, plan_race 5, plan_rba 19, plan_smb 9 = **61 pass, 0 fail, 0 blocked** | none |
| 2 | exit 0, 1836 of 1836, ALL GREEN | same 61 | none; the two outputs are identical apart from timings |

The log claim (1,836 of 1,836, 61 plan cases) is confirmed.

## 2. Results table

Verdict: FLAWLESS or FLAWED.

| Tested | Desired | Actual | Verdict | Proof |
|---|---|---|---|---|
| GET sweep, 45 pages, Owner (Enterprise) | no 5xx, no PHP error text | 44 x 200, 1 x 404 (`customer_sync.php`, sync off); zero PHP errors | FLAWLESS | `_wfq_crawl.php`, row GET-ent-Owner |
| GET sweep, Manager, Cashier, Accountant | role limits respected, no errors | Manager 37 x 200, 7 x 403; Cashier 15 x 200, 29 x 403; Accountant 19 x 200, 25 x 403; no errors | FLAWLESS | GET-ent-* rows |
| GET sweep, small-shop Owner | SMB hides Enterprise pages | 24 x 200, 18 x 302 (Enterprise-only), 3 x 404; no errors | FLAWLESS | GET-smb-Owner |
| Write POSTs live as Owner (sale cash/POS/credit, same idem key twice, empty basket, free item, void, returns cash/write-off/credit note, expenses drawer/bank, cash-up page) | each works or is refused correctly | all 15 behave as claimed (see section 3) | FLAWLESS | `_wfq_posts.php` |
| Expired business, Owner: 21 write POSTs | nothing changes | tables, stock and tenant row unchanged. Plain pages redirect to `upgrade.php`; the routed pages (categories, products, settings, locations, tax-classes) answer 200 with a "Continue" page that links to `upgrade.php` | FLAWLESS | `_wfq_expired.php` EXPPOST-Owner; control run on a live business wrote rows with the same bodies |
| Expired, Cashier and Manager: 21 write POSTs | nothing changes | 402 plan-ended page, nothing changed | FLAWLESS | EXPPOST-Cashier/Manager |
| Expired: reads and exports | readable and exportable | owner 200 on 40 pages; `/products/export`, `export.php?type=pl|vat|ledger`, `financial.php` csv, `reports.php` csv all 200 and CSV | FLAWLESS | EXP-export-* rows and `_wfq_probe2.php` |
| Expired: banner, dashboard, plan page, logout | banner on read pages; owner dashboard to plan page; staff get notice | all as claimed. Logout shows its confirmation page (a POST signs out) | FLAWLESS | EXP-banner/dash rows |
| Expired: `analytics.php`, `product_lifecycle.php` | "records stay readable" | redirect to `upgrade.php` because they call `Plan::requirePro()` | FLAWED (Low) | flaw F7 |
| Expired: forms still shown | read-only should not offer dead forms | sale form, Void button and the other forms render and bounce on submit | FLAWED (Low) | flaw F8 |
| Reports: `financial.php` P&L vs ledger after 1 return, 1 write-off, 1 credit-note return, 1 void | equals ledger | revenue 31,600.00 and net -5,400.00 equal the ledger | FLAWLESS | `_wfq_posts.php` REP-financial rows |
| Reports: `reports.php?report=sales` and its CSV | agrees with ledger | shows the sum of `sales.revenue` = 45,500.00; ledger = 31,600.00 | **FLAWED (High)** | flaw F1 |
| Reports: `financial.php` daily summary | agrees with ledger | dailySummary revenue 4,550,000 kobo vs ledger 3,160,000 | **FLAWED (Medium)** | flaw F2 |
| Reports: `analytics.php` performers and categories | agree with ledger | Milk 1,800,000 vs 1,350,000 net; category total 4,550,000 vs ledger 3,160,000 | **FLAWED (High)** | flaw F3 |
| Dashboard 30-day trend | agrees with tiles | `SaleModel::trend` reads `sales.revenue`, tiles read the ledger; trend today 4,550,000, `todayRevenue` 3,160,000 | **FLAWED (Medium)** | flaw F4 |
| `vat_report.php` | sales tax minus returns tax | 341,250 - 104,250 = 237,000, on the page | FLAWLESS | REP rows |
| Breakdown invariant `Reports::reconcile` | lines add up to ledger | ok=true: revenue 3,160,000, cogs 3,000,000 on both sides | FLAWLESS | probe output; gate `reports_scenarios` 6/6 |
| PO receipt location (E) | goods land in the chosen location | Shop B 10, Main 0 | FLAWLESS | `_wfq_po.php` PO-location |
| PO receipt lock (E) | 4 parallel full receipts of one PO: one wins | received 10, 1 GRN, stock +10 only | FLAWLESS | PO-race, new code |
| Digest with explicit business id (E) | runs with no business session | `enqueueDigests($T)` queued 1 with the session unset | FLAWLESS | DIG-explicit |
| Order availability net of open orders, `order_ref`, double confirm (E, RV-24) | as claimed | gate `order_scenarios` 65/65 | FLAWLESS | run_all |
| Billing: amount, currency, no-amount, bad signature (RV-09), through the real webhook | refused, nothing granted | N1 vs N550,000: payment `failed`, plan stays free; USD refused; bad signature gives 400 | FLAWLESS | `_wfq_f.php` WH rows |
| Billing: enterprise payment | plan enterprise, eligible | yes | FLAWLESS | WH-enterprise |
| Billing: guarded grant (RV-08) | one grant under a race | 10 of 10 trials give exactly 365 days (note: `php -S` serialises requests; the real race proof is `plan_pay` PLN-03 with child processes, 15 of 15) | FLAWLESS | `_wfq_race.php`, plan_pay |
| Paystack timeouts (RV-10) | 5 s connect, 15 s total | present in `Paystack.php:33-34` | FLAWLESS | wavef gate, PLN-05 |
| Callback with a mismatch | shows failed | `callback.php:43-44` returns `failed` on `mismatch` (code reading; the live call needs Paystack) | FLAWLESS (read only) | diff |
| Feed link only with sync on (RV-21) | no link when off | linked only when on | FLAWLESS | wavef B4 |
| Feed ack cross business | a business cannot link another's row | with both businesses sync on, an ack for business X links business Y's sale (`crm_customer_id=777`) | FLAWED (Low, plan gap) | flaw F6 |
| Wizard (RV-26) over HTTP | tax class, batch, supplier applied; mode kept; one Main | all applied, mode `daily` kept, 1 Main, `stock.costing` = "fifo" | FLAWLESS | WIZ-http, WIZ-main |
| Sale after upgrade | works with sane cost | success, cogs 200,000 = 2 x 100,000 | FLAWLESS | WIZ-sale |
| Token renewal at sign-in (tenant, super-admin) | new token after login | differs (SA-token-renewed OK; tenant gate B3) | FLAWLESS | `_wfq_f.php` |
| Super-admin sign-out by POST | GET and tokenless POST do nothing | GET 302 to index, still signed in; POST without token still signed in; POST with token signs out; only link is the form in `layouts/superadmin.php:24` | FLAWLESS | SA-logout rows |
| Wave D: credit limit lock, credit refund, UoM price rule, writeoff and credit.sell, inclusive returns, empty basket | enforced | `salesmod_scenarios` 28/28 on new code; manager 98% below list refused; cash refund of an unpaid credit sale refused, credit note works | FLAWLESS | section 3 |
| Wave D: expenses drawer/bank and cash-up | drawer expense lowers expected; bank does not | saved with `paid_from`; page shows "Opening float" and "Drawer expenses"; expected 552,500 | FLAWLESS | UI-cashup |
| Cash refund of a POS-paid sale reduces the drawer | (logged as kept) | refunds 1,182,500 include the POS-paid line | Known, accepted in the log | log "Kept" |
| House rules | no native dialogs; one-line comments of 7 to 10 words; no multi-line docblocks | no `alert/confirm/prompt` in any added line; but 7 comments over 10 words and docblock issues remain | FLAWED (Low) | flaw F5 |

## 3. Closures proven on old code

Old trees: 072e8fa for Wave F and the Wave D review; d4c78f2 for Wave E. The new test files were copied in (`git checkout 89fe53a -- database/tests`).

| Closure | Old code result | New code |
|---|---|---|
| RV-08 one grant under race | plan_pay PLN-03: 13 of 15 trials gave two years | 15 of 15 single |
| RV-09 amount and currency | wavef B1: N1 charge, wrong currency and no-amount all FAIL (plan became pro) | pass |
| RV-10 timeouts | PLN-05 FAIL, no timeout options | pass |
| RV-19 read-only after expiry | wavef B2 "read records" and "export" FAIL; PLN-06 export 302 to upgrade | pass |
| RV-21 feed link, sync off | wavef B4 FAIL; INT-05 `crm_customer_id` became 999999 | pass |
| Token at sign-in | B3 FAIL | pass |
| RV-26 wizard choices | tax class, batch, supplier, mode all FAIL | pass; also over HTTP |
| Wave D: limit under four parallel credit sales | FAIL, ok=4 | pass |
| Wave D: credit sale cash refund, UoM carton, empty basket, writeoff, credit.sell | all FAIL | pass |
| RV-06 reports from the ledger (d4c78f2) | FIN-02, FIN-03, FIN-03b, FIN-01 FAIL (P&L 10,000,000 vs ledger 9,800,000); `reports` gate cannot run (no class) | pass |
| RV-24 net availability (d4c78f2) | `order_scenarios` 64/65: shown 50 stock 50 open 2 | 65/65 |
| PO receipt lock (d4c78f2) | 4 parallel receipts: received 40 of 10 ordered, 4 GRNs | received 10, 1 GRN |
| PO receipt location (d4c78f2) | goods landed in Main (B=0) | Shop B = 10 |
| Digest with explicit id (d4c78f2) | `RuntimeException: No tenant context in session.` | queued |

Coverage gap: no committed gate covers the PO receipt lock, the PO location or the digest without a session (the `purchasing` gate passes 16/16 on d4c78f2). My `_wfq_po.php` covers all three and should become a gate.

## 4. Ranked flaws

**F1 (High) Sales report and its CSV ignore returns.**
- File: `public/reports.php:54-70` (`report=sales` selects `s.revenue, s.cogs, s.gross_profit` per sale).
- Reproduction: 3 sales, 3 returns, 1 void in one day. The page and the CSV total 45,500.00; the ledger and P&L say 31,600.00.
- Fix: build this report from `Reports::byProduct` (sale lines minus return lines) or add a returns column, and show `Reports::reconcile` under it.

**F2 (High) Analytics performers and category breakdown ignore returns.**
- File: `src/Models/AnalyticsModel.php` (performers, lowestPerformers, categoryBreakdown read sale lines only).
- Reproduction: Milk shows 1,800,000 revenue; sale lines minus return lines give 1,350,000. Category total 4,550,000 against ledger 3,160,000.
- Fix: use `Reports::byProduct` as the source.

**F3 (Medium) Financial page daily summary reads sales, not the ledger.**
- File: `src/Models/FinancialModel.php:199-216` (`dailySummary`).
- Reproduction: 4,550,000 against ledger 3,160,000 on the same page as a P&L that is correct.
- Fix: take revenue from `Reports::totals` for the day.

**F4 (Medium) Dashboard 30-day trend reads `sales.revenue`.**
- File: `src/Models/SaleModel.php:561-575`.
- Reproduction: tiles use the ledger (3,160,000), the chart shows 4,550,000 for the same day.
- Fix: group the ledger by `ledger_date`.
- The Wave E log lists dashboard "tiles" as ledger based; the chart and F1 to F3 were left on the old queries. Plan line 50 ("P&L and export disagree once a return exists") is only closed for P&L, VAT and tiles.

**F5 (Low) House rules in new code.**
- Comments over 10 words:
  - `public/superadmin/logout.php:5` (13 words)
  - `src/Models/UpgradeModel.php:208` (16 words)
  - `src/Models/UpgradeModel.php:221` (17 words)
  - `database/tests/wavef_scenarios.php:2` header (13 words)
- Multi-line docblock kept in `src/Models/CashUpModel.php:16-22` (the first line was shortened, the paragraph below it was not).
- One-line docblocks over 10 words in `src/Modules/Reports/Reports.php` (the `reconcile` docblock).
- No native dialogs in any added code.
- Fix: shorten or remove them.

**F6 (Low, plan gap) Feed acknowledgement does not check which business the caller is.**
- File: `src/Models/FeedModel.php:267-272`. The check looks at the row's owner and its sync flag, not at the acknowledging business.
- Reproduction: with business X and business Y both on sync, `acknowledge()` for X links Y's sale.
- Plan line 601 says the ack "checks the business owns the row".
- Fix: carry the business id in the ack link, as plan S16 intends.

**F7 (Low) Pro-gated pages after expiry.**
- Files: `public/analytics.php:5`, `public/product_lifecycle.php:5` (`Plan::requirePro()`).
- An expired owner is redirected to `upgrade.php` on both, although PLN-06 says records stay readable.
- Fix: allow reads while `IMS_READ_ONLY` is set.

**F8 (Low) Read-only still offers forms.**
- The new-sale form, the Void button and the other write forms render on an expired business. A cashier fills a basket and gets the 402 page, losing the entry.
- Fix: hide the write forms or disable them when `IMS_READ_ONLY`.

Notes, not flaws:
- `free_items` on the sale form marks every line free.
- The test servers are single-threaded, so only child-process tests prove races.
- After 8 or more logins from one IP the sign-in rate limit makes `login()` fail silently in a crawl (it showed as all-302 for one role until I cleared `rate_limits`).

## 5. Regressions versus the old pages

- No page that returned 200 in the old tree now errors. Nothing regressed in the sweep (zero 5xx, zero PHP errors across all roles and the expired businesses).
- Behaviour changes, all intended:
  - the expired owner now reads `products`, `reports`, `financial` and exports, where the old tree redirected everything to `upgrade.php`;
  - super-admin sign-out needs a POST with a token, and the only link is the form;
  - a Cashier with a sale form under an expired plan gets 402 on submit (as before).
- Reports pages that still disagree with the ledger (F1 to F4) are old behaviour that the Wave E log text can be read as closing.
