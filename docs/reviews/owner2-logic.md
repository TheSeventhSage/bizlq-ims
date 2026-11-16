# Owner batches 2-5 logic test (commits 228a882, core 44d59e7)

Logic brute-tester. Gate: `database/tests/owner2_scenarios.php` (registered in `run_all.php` as `owner2`), with the browser logic in `database/tests/_owner2_js.js` (node, fake DOM). The gate starts worker copies of itself for the concurrency test, and runs `database/tools/day_rollover.php` against the test database through the test prepend. Product code was not changed.

Result: 173 of 182 checks pass. The 9 failing checks are the open defects D1 to D8 below. D7 has two checks.

## Open defects (gate fails on these)

| # | Sev | Where | Reproduction | Expected | Actual |
|---|---|---|---|---|---|
| D1 | S2 | `public/cash_up.php:20` (and the radios at `:117-121`, `:66`) | An Enterprise business in automatic mode opens Cash-up and saves the settings (for example, to change the threshold only). The form has no "auto" choice and pre-selects "daily". | The mode stays `auto`. | `operating_mode` becomes `daily` with no warning. After midnight no day is open, so sales are refused ("No active business day") until someone opens the day by hand. Line 20 maps anything that is not `continuous` to `daily`. Check: "saving the cash-up settings keeps automatic mode". |
| D2 | S3 | `src/Modules/Day/Day.php:57-62` (`autoClose`, `ON DUPLICATE KEY UPDATE expected_quantity` only), with `ensureOpen` at `:48-51` | Manual business: open today, sell 1, close with a count of 7 (expected 9, variance -2). Switch to automatic. Sell 1 (today reopens by itself). Next midnight run (`Day::rollover($tid, tomorrow)`). | The closing row stays consistent: variance = physical - expected. Either keep the manual figures, or recount the variance. | Expected becomes 6 (ledger), physical stays 7, variance stays -2. The row now says 7 - 6 = -2. `ensureOpen` also reopened the manually closed day with no audit entry. Check: "...and its variance still equals physical minus expected". |
| D3 | S3 | `src/Modules/Day/Day.php:84-85` (`forPosting`, automatic branch), called from `src/Models/SaleModel.php:160` and `:220` | A sale request computes its date (`businessDate`) just before midnight. The midnight run (cron or another request) then closes that day. The sale then reaches `forPosting` with the old date. The gate reproduces this with `Day::rollover($A, tomorrow)` and then a sale. | The closed day stays closed. The sale is dated the new day, or it is refused and retried. | `forPosting` sees the day is not open and calls `ensureOpen` for the old date, which reopens the closed day (`status = 'open'`, `closed_at = NULL`). The sale is dated the closed day. Its stock movement is after that day's 23:59:59 close. The day stays open until another request rolls it over again. Check: "a sale started before midnight does not reopen the closed day". |
| D4 | S3 | `src/Modules/Settings/Branding.php:48-57` (decode, then size check) | Owner uploads a 1-bit PNG of about 110 KB whose header says 30000 x 30000. | A refusal ("The logo must be between 16 and 6000 pixels..."). | `imagecreatefrompng` tries to allocate about 900 MB: `Fatal error: Allowed memory size of 536870912 bytes exhausted ... Branding.php`. With display_errors on, the path leaks. In every case each upload uses 512 MB. Fix: read the size with `getimagesize()` and refuse before decoding. Check: "a tiny PNG declaring 30000x30000 is refused cleanly, not a crash". |
| D5 | S3 | `public/assets/js/sale.js:90` (`aria-label="Remove ' + esc(l.p.name) + '"`) | A Manager names a product `Bad" autofocus onfocus="alert(1)`. A Cashier adds it to a sale. | The name stays inside the attribute. | `esc()` uses `textContent` and `innerHTML`, which does not escape `"`. The name ends the attribute and adds its own attributes to the Remove button. The CSP (`script-src 'self' 'nonce-...'`) blocks inline handlers, but `style-src 'unsafe-inline'` on legacy pages allows a full-screen overlay. This is stored HTML injection on the cashier's screen. Fix: escape `"` (and `'`) in `esc`, or build the buttons with `setAttribute`. Check: "JS sale: a product name with a quote stays inside the Remove label". |
| D6 | S4 | `public/assets/js/sale.js:15-19` (`K.parse`), used for the order discount at `:126`. The server uses `Money::parse` (`vendor/bizlq/core/src/Money.php:36`). | In "Discount on the whole sale", type `1e2`. A number input allows this. | The screen and the server agree (₦100). | The screen strips the `e` and reads `12` (₦12). The raw field is posted, so the server applies ₦100. The screen showed a total of ₦1,314.25 but the server charged ₦1,219.65. Check: "JS totals = server totals: exp". |
| D7 | S4 | `src/Modules/Settings/Branding.php:37` and `:38` | `Branding::css` for all 4096 #RGB colours. | (a) `--primary-strong` reaches 4.5:1 on white. (b) Text on the brand colour is the more readable of the two choices whenever the chosen one is under 4.5:1. | (a) For some colours the shade is 4.47 to 4.497, because the hex is rounded after the float check (#009977 gives #008769 at 4.497, #00DDDD gives #008585 at 4.474). (b) White is chosen whenever it reaches 3:1, even when #111111 reaches 4.5:1. This affects 750 colours. On #FF0000, white is 4.0:1 and #111 would be 4.72:1. Normal-size button text needs 4.5:1. Checks: "the strong brand shade always reads on white", "text on the brand colour is the more readable choice". |
| D8 | S4 | `public/sales.php:44` (`(string)($_GET['ids'] ?? '')`) | `GET sales.php?ajax=items&ids[]=1` | Answers JSON, with the junk dropped. | `Warning: Array to string conversion in ...\public\sales.php` is printed before the JSON (where display_errors is on). The response body is then not valid JSON, and the server path leaks. This is the same class as owner1 D2. Check: "ajax=items with a list parameter answers JSON, no warning". |

## Notes (not counted as defects)

- **Later-day refunds turned off.** A small shop in automatic mode that has turned off "Refunds on a later day" gets "Refund it instead" on the void of an earlier sale. `returns.php` then sends it away ("switched off"). Decide whether the message should depend on the setting.
- **Migration 052 switched every `daily` business to `auto`.** This includes Enterprise businesses that chose "Day by day" in the upgrade wizard. This matches decision 1, but those owners made an explicit choice.
- **Rollover marks itself done before the work.** `Day::rollover` sets its per-process "done" flag before the transaction. If the transaction fails after retries, that process does not try again. Requests are short, so the effect is small.
- **Records for products created later.** `autoClose` writes a closing row (expected 0) for every current product, including products created after that day.
- **The colour input always posts a value.** `<input type="color">` always sends one, so the first branding save sets a brand colour (#0E9F6E by default). The UI cannot clear it.
- **Branch stock and no location.** A user limited to one branch who calls `sales.php?ajax=search` with no `loc` sees product totals across branches. The sale screen always sends `loc`, and `ajax=product` already returned totals before this commit.
- **Odd bizz input.** Two `mouseleave` events without a `mouseenter` between them leave two close timers. `leave()` is idempotent, so this is harmless.
- **"Free" with a full discount.** An order discount that brings the total to 0 is refused by `SalePolicy` unless "Includes a free item" is ticked. The screen does not warn before submit. The gate ticks it.

## Covered and passing

**Automatic days**
- The 10 Oct / 16 Nov case: the sale is dated today, and the stale day closes at 23:59:59.
- The close is "not counted", with expected equal to the ledger at the end of that day (8, not the live 10). The close screen agrees.
- Today opens by itself. Stock and the movement ledger are not changed by any day.
- Several stale days each get their own day-end figure, including a product with no movement.
- Another automatic business is untouched, and a manual business is never rolled over.
- 10 concurrent rollover and sale processes: no errors, each day closes once, one open day, 5 sales today.
- Mode switches: daily to auto, auto to daily (close by hand, then refused), and continuous (unchanged).
- Migration 052 default, and the upgrade wizard (`auto`, `daily`, junk to `continuous`).
- Voids: a same-day void works. An earlier-day void is refused with the refund message. The refund is dated today, restocks, and its ledger is dated today. The manual-mode message is unchanged.
- Over HTTP: the first page view rolls over, and there are no Open or Close Day buttons. The gate pages and a hand-posted close redirect to Count stock. A manual business still gets the close screen.
- Settings: the plain mode names, switching, and junk refused (422). The Void button shows only for today's sale.
- The cron script: it rolls over once, a second run changes nothing, and it leaves manual businesses alone.

**Stock-count modal**
- Another business's product reads 0, and another business's location is refused.
- A user limited to one branch can read that branch but not Main.
- A count outside a transaction is refused, and a count at another business's branch changes nothing.

**Logo**
- PNG (resized to 512 x 256), JPG (kept at its size, old file removed) and WebP are accepted.
- Refused: GIF, SVG, a PHP file renamed `.png`, 10 x 10, 6001 x 20 and over 2 MB.
- A PNG polyglot (PHP in a `tEXt` chunk and after `IEND`) is re-encoded with no PHP left.
- Another business's file and removal are separate. A Cashier gets 403, and a missing token gets 403.

**Colour and mark**
- Saved upper-case. Five bad values are refused. A list value does not crash. A bad colour also stops the logo in the same save.
- A small shop cannot hide the mark, and a stored hide is ignored for it. The settings switch is disabled for a small shop.
- Enterprise can hide and show the mark. A business that leaves Enterprise shows it again.

**Brand stylesheet**
- The colour is served as CSS with nosniff.
- Junk ids return plain CSS with no error text: text, 0, negative, `1e99`, 20 digits, SQL, markup, a trailing suffix, an array, and no id.

**Order page**
- Shows the logo, the colour link and the mark. An Enterprise page with the mark hidden has none.

**Sale search**
- `%`, `_` and `\` match literally. Three injection strings return empty with status 200.
- Deleted products and other businesses are excluded, and names starting with the word come first. An exact SKU is found.
- List parameters do not break the search, and another business's category gives nothing.
- A Cashier never sees cost (search, items, product, screen config). The Owner and the Accountant do.
- `ajax=items` drops ids from other businesses, deleted ids and junk.
- Another business's location is refused. Branch stock is per branch.
- A user limited to one branch is refused Main, can use their branch, and the screen lists only that branch.
- A small shop ignores `loc`.

**Totals (JS against the server, real HTTP posts of the fields the screen built)**
- Matching: VAT exclusive and inclusive with line and order discounts, UoM cartons with a typed price at 3 decimals and a 0.3333 quantity, UoM inclusive with a discount, and an order discount larger than the sale.
- A repeated submit records one sale.
- The item field names are the same as the old form.

**JS**
- sale.js: late search answers, the empty cart and zero-quantity guards, no profit without money view, the stock warning, the credit guard, and the total never going below 0.
- bizz.js: page flashes, trimming, type fallback, text only, role, timing, hover pause, timeout fold, removal without animation end, tap, and the stack rebuilt.
- busy.js: double submit, the 12 s release, prevented submits, `data-no-busy`, `_blank`, the pressed button, links, `pageshow`, and the `busy()` helper.

**Receipt and invoice**
- The receipt has the logo, the colour and the mark. Its total and tax are what was charged, and the business name is escaped.
- The Enterprise receipt without the mark has none. Another business gets 404. A small shop receipt is branded.
- A credit sale from the new form gives a branded invoice with the customer escaped and an in-app email confirm. Another business gets 404.
- The layouts load bizz.js and busy.js.
