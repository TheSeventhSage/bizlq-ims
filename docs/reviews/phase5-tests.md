# Phase 5 test record (design reset, steps A to H)

Tester and findings recorder, 17 Nov 2026. Test server `http://127.0.0.1:8097` on `ims_test`, signed in as `demo` (Pro plan).
Headless Chrome at 1366 px (desktop) and 390 px (phone); 360 px for the sideways-scroll check.
Desired result: `docs/DESIGN-SPEC.md`, the eight problems in `docs/HANDOVER-DESIGN-RESET.md`, section 8 of `docs/PHASE-5-FRONTEND-PLAN.md`, and the mockups in `docs/screens/mockups-v1/`.

Screenshots are in `C:\Users\user\AppData\Local\Temp\claude\37172003133ea85a\d337b75e-4875-4da7-b03a-1cb26a506797\scratchpad\review\` (called `review\` below).
Each page has `<name>-desktop.png`, `<name>-phone.png` and `<name>-phone-bottom.png`; `review\audit.json` holds the DOM checks.

Notes on scope:

- The demo business is on Pro, so Suppliers, Customers, Invoices, Staff, Cash-up, VAT and the other Enterprise pages redirect to the dashboard. They were not checked.
- I switched the demo business to "Manual" day mode to test opening and closing the day. The sidebar then shows "Day openings" and "Day closings".
- Another reviewer used the same demo business at the same time (a second void, products named `ZZQA`/`ZZQB`). Some totals moved between screenshots because of that. Those moves are not reported as flaws.

## 1. The owner's eight problems

| # | Problem | Now | Verdict | Proof |
|---|---|---|---|---|
| 1 | Cart lines cannot be changed or removed | + and − change the quantity, typing a quantity works, the bin removes the line, totals follow | FIXED | `review\sale-phone-cart-edited.png`, `review\sale-phone-cart-removed.png` |
| 2 | Restocking banner covers the page bottom | No banner. Restocking sits in the bell drawer. The bottom tabs are not fixed, so nothing covers content or pagination | FIXED | `review\ui-bell-phone.png`, `review\ui-sales-phone-bottom.png` |
| 3 | Three looks at once | Products, Settings and Profit and loss use the same cards, toolbar and buttons. No capital headings, no blue Apply button | FIXED | `review\products-desktop.png`, `review\settings-desktop.png`, `review\financial-desktop.png` |
| 4 | Phone tables too tall | Most tables are two-line rows (64 to 81 px) that open a sheet. Stock history rows are three lines; sale detail rows show one line with no figures | PARTLY FIXED | F5, F9 |
| 5 | Back and Next only | Numbered pages with "1 to 20 of 23" | FIXED | `review\ui-sales-page2-desktop.png`, `review\ui-sales-phone-bottom.png` |
| 6 | Dashboard on phone stacks four tall cards before the graphs | Still one card per row. The first graph starts 1,355 px down | NOT FIXED | F1 |
| 7 | Raw dates and "COGS" on Financials | Text dates are "1 Nov 2026"; "Cost of goods" everywhere. The date filter boxes still show `11/01/2026` | PARTLY FIXED | F14 |
| 8 | Title shown twice | Title appears once, in the top bar, on every page checked. No `<h1>` inside `<main>` | FIXED | `review\audit.json` (`h1InMain` 0, `titleRepeated` 0 everywhere) |

## 2. Screens

| Screen | Desktop | Phone | Verdict | Flaws |
|---|---|---|---|---|
| Home (dashboard) | ok | stats one per row | flawed | F1 |
| Sales list | ok | ok | flawed (low) | F2 |
| New sale and cart | ok | ok | flawed (low) | F3 |
| Sale detail | ok | rows and date | flawed | F4, F5 |
| Stock | ok | ok | flawless | |
| Products | ok | ok | flawed (low) | F6 |
| Add product / Edit product | ok | ok | flawless | |
| Categories (with add sheet) | ok | ok | flawless | |
| Add new stock | ok | ok | flawless | |
| Expenses (with record sheet) | ok | ok | flawed (low) | F2 |
| Day openings (history and open form) | ok | ok | flawless | |
| Day closings (history and close form) | sum line | sum line | flawed | F7 |
| Stock history (`movements.php`) | table scrolls in its card | three-line rows | flawed | F8, F9 |
| Count stock | ok | ok | flawless | |
| Profit and loss | date boxes | date boxes | flawed (low) | F14 |
| Reports: Inventory, Sales, Expenses, Stock changes | ok | ok | flawless | |
| Reports: Stock count | figures disagree | figures disagree | flawed | F10 |
| Analytics | ok | cards overflow, sideways scroll | flawed | F11, F12 |
| Product trends (`product_lifecycle.php`) | ok | ok | flawless | |
| Online orders | ok | ok | flawless | |
| Refunds (`returns.php`) | ok | ok | flawless | |
| Settings (6 groups, list and section on phone) | ok | ok | flawed (low) | F13 |
| Security | ok | ok | flawless | |
| Upgrade (`upgrade.php`) | ok | sideways scroll at 360 | flawed | F15 |
| Shell: top bar, drawer, bottom tabs, bell | ok | small targets, day button | flawed | F6, F16, F17 |

Checks that passed on every screen above, both widths:

- One primary button at most in `<main>` (except F2). No `uppercase` text anywhere. No "COGS".
- No raw `2026-11-17` or `11/17/2026` dates in page text (date input boxes aside, F14).
- Three text sizes or fewer inside `<main>` (14, 16 and 24 px).
- No raw palette classes inside `<main>`. No JavaScript errors. No native `alert`/`confirm`/`prompt` fired (the driver listened for them on every page and flow).
- No sideways page scroll at 390 px. At 360 px only Analytics and Upgrade scroll (F11, F15).

Interactions tried:

| Interaction | Result | Proof |
|---|---|---|
| Three-dot row menu (Products, desktop) | Opens with Edit and Remove | `review\ui-products-menu-desktop.png` |
| Row tap on phone (Products) | Bottom sheet lists every column; Edit and Remove as buttons, 48 px tall | `review\ui-products-rowsheet-phone.png` |
| Row tap on phone (Sales, `data-href` row) | Opens the sale | `review\ui-saleview-phone.png` |
| Sheet (Add a category, desktop and phone) | Opens, saves, toast "Category saved." | `review\ui-categories-sheet-phone.png`, `review\ui-cat-added-desktop.png` |
| Confirm dialog (Remove product) | In-app dialog; Cancel keeps the product, Remove deletes it | `review\ui-remove-confirm-desktop.png` |
| Confirm dialog (Void sale, phone) | "Void this sale? Stock will be put back." | `review\ui-void-confirm-phone.png` |
| Sale confirmation sheet | Lists lines, total, payment, "Don't ask again" | `review\sale-phone-confirm.png` |
| Bell drawer | Day status, restocking (5 products), upgrade note | `review\ui-bell-phone.png` |
| More tab | Opens the sidebar drawer | `review\ui-more-phone.png` |

## 3. Flows

| Flow | How | Result | Verdict |
|---|---|---|---|
| Record a sale, phone | Browser: add 2 products, + on line 1, − on line 2, type 3, remove line 2, Record, confirm | Receipt for sale #405, ₦450.00, toast "Sale #405 recorded successfully." | FLAWLESS |
| Record a sale, desktop | Browser: add 2, +1, remove 1, Transfer, Record, confirm | Receipt for sale #406 | FLAWLESS |
| Record 21 sales | `curl` POST `sales.php` `action=create_sale` | 21 × 302 to receipts #407 to #427 | FLAWLESS |
| Void a sale | Browser, phone: sale #425, Void, confirm | Status "Voided"; Stock history shows "+1 Sale voided, Void of Sale #425" | FLAWLESS |
| Add a product | Browser, phone: Products › Add product form | "Product added."; Test Tea 100g with 12 in stock; history "+12 Initial stock on product creation" | FLAWLESS |
| Remove a product | Row menu › Remove › confirm | Product gone from the list | FLAWLESS |
| Add a category | Sheet on Categories | "Category saved."; row added | FLAWLESS |
| Record an expense | Sheet on Expenses, phone | "Expense recorded."; Rent ₦1,200.00 row; Profit and loss net profit drops by ₦1,200 | FLAWLESS |
| Count stock | Count stock, Potato Chips counted 23 (was 25) | Stock shows 23; history "−2 Cycle count" | FLAWLESS |
| Change day mode | Settings › Business day › Manual › Save | Saved; top bar shows the day button | FLAWLESS |
| Open the day | `opening_stock.php?gate=1`, submit | Refused correctly: "A business day is already open. Close it first." and, after closing, "Today was already closed. Reopen it instead". A fresh open could not be tried on the same date | NOT FULLY TESTED |
| Close the day | Close business day › submit › confirm | Toast "Business day closed. 0 counted, 6 not counted."; New sale then sends you to the sales list with "Day not open" | FLAWLESS (see F7 for the sum line) |
| Reopen the day | Closed day page › Reopen › confirm | Back to Home; New sale works again | FLAWLESS |

## 4. Flaws

**F1. Dashboard stats stack one per row on phones (problem 6 not fixed).**
Home, phone. The four 30-day cards are full width and about 215 px tall each. The first graph starts 1,355 px from the top.
Proof: `review\home-phone.png`, `review\ui-home-phone-mid.png`; `ui2.mjs` printed `first chart top 1355`.
Breaks: spec 4.3 "On phones the stats sit two per row: `grid grid-cols-2 lg:grid-cols-4`"; handover problem 6.

**F2. Empty states add a second primary button.**
Sales list and Expenses, both widths, when there are no rows. "New sale" and "Record your first sale" are both green primary buttons; on Expenses "Record expense" and "Record your first expense".
Proof: first audit run (before any data) reported `primary 2` with those labels for `sales.php` and `expenses.php`; `review\empty-sales-phone.png` and `review\empty-expenses-phone.png` (taken on the fresh demo after the suite; the same two labels were read from the page again).
Breaks: spec 7 "One primary button"; 2 "One accent".

**F3. Out-of-stock products can be added to the cart.**
New sale, both widths. "Add" stays enabled for "Out of stock" rows. Tapping it adds a line and shows a toast "Only 0 pieces of Bottled Water in stock." The mockup shows a disabled Add.
Proof: `review\sale-desktop-added.png` (Bottled Water out of stock, in the cart); mockup `docs\screens\mockups-v1\sale-desktop.png`.
Breaks: approved mockup. Also small: the cart line "Edit" button is 41 × 44 px (`sale.mjs` output).

**F4. Sale detail item rows lose their figures on phones; the totals row is mislabelled.**
Sale detail, phone. Each item row shows only the product name. Quantity, price and line total are hidden until tapped. The totals footer shows a row "Product … Total" above "Total ₦450.00", because footer cells take the column headings as labels.
Proof: `review\saleview-phone.png`.
Breaks: spec 4.1 two-line rows (title, sub, value, state should be marked).

**F5. Sale date and seller are not shown anywhere on phones.**
Sale detail, phone (and any width under 1024 px). The date "17 Nov 2026, 9:29 am · recorded by demo" is only in the top bar subtitle, which is `hidden lg:block`. The Details card has no date.
Proof: `review\saleview-desktop.png` (subtitle present) against `review\saleview-phone.png` (absent); `frontend/layouts/app.php` line 296.
Breaks: spec 7 "Every field … that the old screen had is still reachable".

**F6. Products bottom tab is not marked active on the Products page.**
Shell, phone. On `/products` no bottom tab has `aria-current`; the Products tab stays grey. The tab links to `products.php`, while the page is `/products`.
Proof: `review\products-phone.png`; `ui3.mjs` printed `Products:-:…/products.php`. Mockup `products-phone-B-rows.png` shows Products active.
Breaks: approved mockup; UX rule "active state".

**F7. Close-day sum line does not add up.**
Close business day, both widths. Rows read "Opening 0 − Sold 3 = Expected 0" and "Opening 0 − Sold 20 = Expected 20". The opening count was blank because the day had opened automatically, but the line still states a false sum.
Proof: `review\closeday-desktop.png`, `review\flow-close-day-phone.png`.
Breaks: spec 4.3 "Sums are written out in words" (the words must be true).

**F8. Stock history table scrolls sideways inside its card on desktop.**
Stock history, 1366 px. Table 1133 px wide in a 1060 px card; "Why / notes" is cut at the card edge.
Proof: `review\movements-desktop.png`; `deskwrap.mjs` printed `movements.php ["1133/1060"]`.
Breaks: owner's direction (calm SaaS table); the Reports › Stock changes table fits.

**F9. Stock history rows are three lines on phones, under seven stat tiles.**
Stock history, phone. Rows are 97 px: name, date, then a badge with the group name under it. Seven stat tiles come before the table.
Proof: `review\movements-phone-bottom.png`, `review\movements-phone.png`; audit row heights 97.
Breaks: spec 4.1 "each row shows two lines and nothing else"; handover problem 4.

**F10. Stock count report figures disagree.**
Reports › Stock count, both widths. Top cards: "Counted 0", "Difference −61, Counted 0 − Expected 61". Every row shows Counted 0 and Difference 0, and "Products off 0 of 8". Uncounted products show "0", not "Not counted".
Proof: `review\rrec-desktop.png`.
Breaks: spec 4.3 sums in words must match the figures below them.

**F11. Analytics stat cards overflow on phones.**
Analytics, phone. Two cards per row leave no room: titles wrap word by word ("Cost / of / goods"), the "i" button is 16 to 27 px wide, and the "↗ 100.0%" badge runs past the card edge. At 360 px the page scrolls sideways (`main` 373 px wide).
Proof: `review\analytics-phone.png`, `review\w360-analytics-scrolled.png`; `w360.mjs` printed `analytics.php main 373/360`.
Breaks: spec 7 "At 360 px wide: nothing scrolls sideways, every tap target is 44 px".

**F12. Analytics says every stocked product sold when some did not.**
Analytics, both widths. "No dead stock. Every stocked product sold in this period." Potato Chips (23 in stock) had no sales in the period. The cause was not checked; all demo products were created today.
Proof: `review\analytics-phone-bottom.png`; `review\analytics-desktop.png` ("Top 5 by revenue" lists only Coca-Cola, Bottled Water and Digestive Biscuits).
Breaks: plain, true copy.

**F13. Settings hints run to several lines; one uses internal words.**
Settings › Business day, both widths. The hint is four lines on a phone and reads "auto closes each day at midnight …; daily means …; continuous never blocks …". Other hints are two to three lines.
Proof: `review\settingsday-phone.png`, `review\setsales-phone.png`, `review\setcash-desktop.png`.
Breaks: spec 4.2 "Hints are one short line"; plain words.

**F14. Date filter boxes still show `11/01/2026`.**
Profit and loss, Reports, Sales, Expenses, Stock history, Day pages; both widths. These are native date inputs; this headless Chrome uses en-US, so the box reads `11/01/2026`. The owner named this format in problem 7. On a device set to another locale it will read differently.
Proof: `review\financial-desktop.png`; old `docs\screens\2026-11-16\financials-desktop.png`.
Breaks: spec 2 "Dates are `j M Y`, never raw"; handover problem 7.

**F15. Upgrade page scrolls sideways at 360 px.**
Upgrade, 360 px. The plan cards are 375 px wide; `main` scrolls 15 px sideways and the left gutter disappears.
Proof: `review\w360-upgrade-scrolled.png`; `w360.mjs` printed `upgrade.php main 375/360`.
Breaks: spec 7 "At 360 px wide: nothing scrolls sideways".

**F16. Day button in the top bar: small, unnamed, title case.**
Shell, phone and desktop, Manual day mode. On phones the button is 44 × 32 px and icon only, with no `aria-label`. On desktop it reads "Close Day" / "Open Day" in title case. The bell drawer repeats "Close Day".
Proof: `review\flow-day-open-phone.png`, `review\movements-desktop.png`; `flows2.mjs` printed `null 44x32`; `frontend/layouts/app.php` lines 306 to 316.
Breaks: spec 2 "Sentence case everywhere", spec 7 "every tap target is 44 px".

**F17. Small tap targets in the shell on phones.**
Shell, phone. Bell button 40 × 40 px. Drawer links 40 px tall; the drawer "More" toggle 32 px; "Security" 16 px; "Sign out" 20 px. The bell's upgrade card says "RBAC".
Proof: `review\ui-more-phone.png`, `review\ui-bell-phone.png`; `ui3.mjs` printed the heights.
Breaks: spec 7 "every tap target is 44 px"; spec 2 plain words.

Smaller observations, not counted:

- Sidebar names differ from page titles: "Stock history" opens "Stock changes", "Product trends" opens "Product lifecycle", "Refunds" opens "Returns", "Day history" opens "Closing stock".
- On desktop the sidebar "Upgrade to Enterprise" is a second green button on every page.
- Sales list says "newest first", but sales recorded in the same second are listed oldest first (#425, #426, #427, then #422).
- Analytics shows "↗ 100.0%" when the earlier period was ₦0.
- The open row menu stays visible behind the confirm dialog (`review\ui-remove-confirm-desktop.png`).

## 5. Full suite

Run once, after all browser checks: `C:\xampp\php\php.exe database\tests\run_all.php`, exit 0.

Printed: **"Checks: 2170 of 2170 pass."**, "Dev database untouched (data and schema fingerprint identical).", **"ALL GREEN"**.

The demo login was then recreated with `_demo_tenant.php create` (demo / demopass123, Pro). The recreated business is back in its default day mode.
After that, two read-only screenshots were taken for F2 (`review\empty-sales-*.png`, `review\empty-expenses-*.png`); both pages showed two primary buttons.

## Fixes applied (17 Nov 2026, lead session)

| Flaw | Fix |
|---|---|
| F1 | Dashboard figures two per row on phones; figure cards use smaller padding on phones. |
| F2 | `bz_empty()` turns a primary button into a secondary one, so a list shows one primary action. |
| F3 | Not changed: stock never blocks a sale (owner's stock-ledger rule); the out-of-stock badge and the warning toast stay. |
| F4 | Sale detail rows on phones show quantity and line total; footer rows no longer get a column label. |
| F5 | The top-bar subtitle (sale date and seller, report periods) shows at every width. |
| F6 | Routed pages mark their bottom tab (Products). |
| F7 | Close-day sum adds "Other changes" (received, adjusted), so Opening − Sold ± Other = Expected holds. |
| F8, F9 | Stock changes: group cards replaced on phones by a group picker; rows are two lines; the table no longer forces a wide notes column. |
| F10 | Stock count report totals cover counted products only; uncounted rows say "Not counted". |
| F11 | Figures wrap only at thousands commas and the card header wraps; no sideways scroll at 360 px. |
| F12 | Empty dead-stock text is now "No dead stock in this period." |
| F13 | Every setting hint is one short line in plain words. |
| F14 | Not changed: date boxes are the phone's own date picker and follow the device language (dd/mm/yyyy on a Nigerian English phone). |
| F15 | Upgrade cards fit 360 px; the duplicate subtitle is gone. |
| F16 | Day button is 44 px, labelled "Open day"/"Close day" for screen readers, sentence case; bell actions sentence case. |
| F17 | Bell, sidebar links, group toggles and sign-out are 44 px; "RBAC" reads "staff roles". |

Checks after the fixes: core 99 of 99, full suite 2170 of 2170, owner2 182 of 182 (its day-button check now looks for the new labels), and a 360 px pass over ten screens with no sideways scroll.
