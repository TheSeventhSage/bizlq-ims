# Owner batch 1 logic test (commit 804a54c)

Logic brute-tester. Gate: `database/tests/owner1_scenarios.php` (registered in `run_all.php` as `owner1`), with the browser logic in `database/tests/_owner1_js.js` (node, fake DOM). The working tree changed while I tested (set-count by `count`/`seen`, per-branch stock lookup, label on reports and CSV, phone name tied to the number, auto day). The gate tests the current tree. Product code was not changed.

Result: 102 of 106 checks pass. The 4 failing checks are the open defects D1 to D4 below.

## Open defects (gate fails on these)

| # | Sev | Where | Reproduction | Expected | Actual |
|---|---|---|---|---|---|
| D1 | S2 | `src/Models/StockModel.php:93` (`COALESCE(cs.expected_quantity, CASE ... )`) | Close a day with a count, so `closing_stock_records` is saved (expected 5). Reopen it with `Day::reopen` (Owner, "Reopen the day"). Sell 2 more, so stock is 6. Open the close screen for that day. Check: "a reopened day expects live stock (6)". | The day is open again, so expected is the live stock: 6. | The saved row wins: expected shows 5, the old figure. This is the same symptom the owner reported (screen 7, stock 5). `Day::close` still saves the right figure, because it reads stock under lock, but the screen and the variance preview are wrong until then. Fix: apply the saved row only when the day is not open, for example `CASE WHEN <open or today> THEN inv.quantity ELSE COALESCE(cs.expected_quantity, <ledger>) END`. |
| D2 | S4 | `public/sales.php:677` (`Sanitize::date($_GET['daily'] ?? '')`), with `Sanitize::date` at `src/Helpers/helpers.php:336-338` | `GET sales.php?action=view&id=N&back=financial&daily[]=x&from[a]=1` | The bad values are dropped quietly, the same as other junk. | The page prints `Warning: Array to string conversion in ...\src\Helpers\helpers.php on line 338` twice (where display_errors is on), which leaks the server path. Otherwise it is safe, and the link falls back to `financial.php?#daily-summary`. `financial.php:20` has the same pattern. Fix: `Sanitize::date` returns null when the value is not a string. |
| D3 | S4 | `public/assets/js/ui.js:132-135` (`add`) and `:154` (Enter on the input) | On the product form choose "+ Add a new category", type "Drinks", and press Enter twice quickly. | One request. | Two POSTs. The button is disabled, but Enter calls `add()` directly. The second POST gets 422 "Another category already uses that name", and that error appears under a select that already shows the new category. Fix: return early from `add()` while `btn.disabled`. |
| D4 | S4 | `public/assets/js/components.js` `loadStock` (`a.current = d.qty` with no check of `a.loc`) | In the Adjust modal with branches, change the location from Main to Branch quickly, before Main's answer comes back. Main's answer then arrives last. | The figure for the chosen branch (Branch). | The Main figure is shown against Branch. The server's `countIfUnchanged` then refuses the save ("Stock changed while you were counting") because `seen` is the Main figure, so no wrong stock is posted. The user just gets a confusing refusal. Fix: remember the `loc` and `id` the request was made for, and ignore the answer if either changed. |

## Defects in 804a54c that are already fixed in the working tree (now covered by passing checks)

| # | Sev | Where (804a54c) | What was wrong | Gate check now passing |
|---|---|---|---|---|
| X1 | S2 | `public/inventory.php:316-317`, `components.js` `change()` | With branches the modal showed the all-branches total, but the delta went to the one branch chosen. With Main 6 and Branch 4, counting 3 at Branch posted -7 to Branch. A user limited to one branch saw "Stock now" with the total. | "with branches the modal reads stock per branch", "counting 3 at the Branch leaves the Branch at 3", "the all-branches figure is not accepted as the Branch figure" |
| X2 | S2 | `public/inventory.php:317` | The delta was taken from the page-load figure, so sales made after the page loaded were subtracted twice from a later physical count. | "a count against a stale figure is refused" |
| X3 | S3 | `public/reports.php:263`, `:99`; `FinancialModel::exportCsv` | The expense report, its CSV and the P&L CSV showed bare "Miscellaneous". | "the expense report shows the label too", "the expense report CSV shows the label", "the P&L CSV shows the label" |
| X4 | S4 | `public/assets/js/crm_lookup.js:32,36` | A looked-up name the user had edited stayed when a different, unknown phone was typed. | "JS phone: a looked-up name, even edited, clears for a new unknown number" |

## Notes (not counted as defects)

- Dashboard: the Cashier still sees "Total sales today" and "Total expenses today". Only stock value, gross and net need `financials.view`, the same as before the commit. If the owner meant that no money at all shows for a Cashier, that is a policy change.
- Dashboard: "Net profit today" shows "In profit: ..." when net is exactly 0 (every morning before any sale). "Break-even" would be more accurate. Cosmetic.
- A late CRM answer for the same phone replaces a name the user has just edited. This is consistent with "the name follows the phone", so the gate asserts it as intended.
- JSON from `POST /categories` returns names unescaped (`<b>`) as `application/json`. The page inserts them with `textContent`, so this is safe.

## Covered and passing

Close screen: an old open day with late sales (the 10 Oct / 16 Nov case), decimals, sold quantity, another business's open day, a never-opened past day, a closed day with a saved row, a closed day without one, today with no day open, multi-location totals, and the close screen over HTTP. Category JSON: trim, empty, missing, case-duplicate, 101 characters, 100 multibyte characters, markup, no or forged CSRF (403), Cashier (403), another business (own id, cannot rename theirs), rename, plain form still 303, a product posted with `new` (422), and the sidebar position. Label: stored value unchanged, options, list, summary, filter, label refused as a value, P&L, daily summary, report and CSVs. Links: the sale link carries the dates, the back link keeps them, hostile or impossible dates are dropped (no script, no `javascript:`), any other `back` keeps "Back to Sales", and another business cannot open the sale. Cards: Owner sees 6 titles and notes, old titles gone, Cashier sees no value or profit cards, Accountant sees them. Set-count: plain-text figure, live read, exact four decimals, bad inputs, no reason, Cashier refused, another business's product, per-branch. JS: phone fill, clear, cache, races, failures; adjust loading, races, decimals, refusals in-app; category add, refusals, no connection, Escape, submit guard.
