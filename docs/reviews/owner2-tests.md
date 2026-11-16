# Owner batches 2-5: findings record (2026-11-16)

Reviewed: app commit `228a882` (branch `revamp/wave-f`), core commit `44d59e7` (2.2.0, vendored and published to
`public/assets/core`), and the Customers app layouts `crm/src/Views/layouts/main.php` and `plain.php` as they are now.
Measured against `docs/OWNER-FIXES-PLAN.md` (owner decisions 1-5, batches 2-5), `docs/PHASE-5-FRONTEND-PLAN.md`,
the stock ledger rule, and the global rules in `~/.claude/CLAUDE.md`. No product code was changed.

Severity: **S1** data loss, money or stock wrong, security hole. **S2** an owner request not met, or a customer-facing
document that misstates money. **S3** wrong or confusing behaviour with a workaround, or a rule broken. **S4** polish and hygiene.

## What was checked

- Every file in `git show 228a882 --stat` and `44d59e7 --stat`; the diffs read line by line.
- Automatic day: `Day::rollover/autoClose/ensureOpen/forPosting/businessDate`, migration 052, `day_rollover.php`,
  `ReconPolicy::isManual`, the layout hooks, void and refund paths (`SaleModel::void`, `ReturnModel::create`, `returns.php`).
- Ledger rule: every new write path for whether a day changes stock.
- Security: kernel CSRF on `POST /settings/brand` (`Kernel.php:91`, CSRF on by default for unsafe methods), `settings.manage`
  ability on the route, `PageGuard` for `sales.php`, `inventory.php`, `invoice_print.php`; tenant scoping in `SaleCatalog`,
  `Branding`, `Stock::onHandAt`; escaping in `doc_render`, `sale.js`, `sale_new.php`, `order_page.php`; `brand_css.php`;
  logo re-encoding and upload folder `.htaccess`.
- Money: sale.js totals compared with `Pricing::price` (used by `SaleModel::create`) by a fuzz run: 5,000 random baskets
  (1-6 lines, 4-decimal quantities, line discounts, order discount, rates 0 / 0.01 / 5 / 7.5 / 12.25 %, inclusive and exclusive).
  **0 mismatches** in net, tax and gross.
- Global rules: grep for `alert(`, `confirm(`, `prompt(` in both apps; comment length on every new comment; rule 3 UX on the
  sale screen, branding panel, receipt and invoice, bizz toast.
- Bizz toast CSS and JS against the owner's description.
- Missed places: old flash banner, `flashMessage` callers, printable documents not on `doc_render`, manual day controls in auto mode.

## Findings

### S2

**F1. Order page keeps white text on the brand colour; light brand colours become unreadable.**
`public/assets/css/order.css:130, 212, 303, 1274` hard-code `color:#fff` on `var(--primary)` backgrounds (avatar, progress dot,
main button, add button), and `:133, 213, 304` keep green shadows `rgba(14,159,110,…)`. `Branding::css` computes `--on-primary`,
but the order page never uses it. With a yellow or light-blue brand colour the "Place order" button text fails contrast.
The owner asked for "readable text colour picked automatically". Fix: use `color:var(--on-primary,#fff)` in those rules, and
drive the shadows from a variable (or drop the tint).

**F2. Receipt says "Amount paid" and "Cash" for credit and card sales.**
`public/sales.php:317-326`. The headline is always "Amount paid", the closing row "Total paid", and the note is
`ucfirst(payment_type)`, which is only `cash` or `credit`. A POS, transfer or USSD sale shows "Cash"; a credit sale shows
"Amount paid ₦X" when nothing was paid. The old receipt also said "Total paid", but the redesign makes it the headline.
Fix: read `sales.payment_method` (`cash/pos/transfer/ussd/split/credit`, set at `SaleModel.php:352`); for credit, use
"Amount due" and link the invoice.

### S3

**F3. Receipt and invoice lines do not add up to the totals shown.**
`public/sales.php:319-329` and `public/invoice_print.php:33-34`. The Amount column is `line_revenue`, which is already net of
line and order discounts (and excludes VAT in inclusive mode). The receipt then lists "Discount −₦D" under it, which reads as a
second discount. The invoice has no Tax row, so with VAT the lines sum to less than "Total". Fix: show `qty × price` per line
and then Subtotal, Discount, Before tax, Tax, Total. The figures can come from `Pricing::price`, or from `list_total` if stored.
`Price` is also `unit_price`, which `SaleModel` rewrites per base unit for UoM lines (`SaleModel.php:274`), so a "2 Cartons"
line prints a per-piece price.

**F4. Receipt total ignores tax when the tax feature is off now.**
`public/sales.php:316-317`. `$paid = $taxed ? gross_total : revenue`, where `$taxed` depends on today's `Tier::feature('tax')`.
A sale taxed before a downgrade prints the total without its VAT. Fix: always print `gross_total` (it equals `revenue` when tax is 0).

**F5. Bizz toast likely enters as a tall capsule, not a circle.**
`vendor/bizlq/core/ui/bizlq-ui.css:2, 9` (same in `public/assets/core` and `crm/public/assets/core`). While closed, `.bizz` is
`max-width:48px`, and `.bizz-text` is `flex:1; min-width:0; white-space:normal`. The text box gets 0px content width, so each
word wraps to its own line. A four-word message makes the toast about 48×104px, and it then shrinks in height as it widens. That
does not match "enters as a circle with the icon first". The exit (squash to a line while fading) and the slide-open do match.
Fix: `.bizz:not(.is-open) .bizz-text{white-space:nowrap}`, or `height:48px` until `.is-open`. Check in a browser at 360px.

**F6. Brand text colour threshold is 3:1, not 4.5:1.**
`src/Modules/Settings/Branding.php:38`. `--on-primary` is white when contrast ≥ 3. Button text is 15-16px semibold, which is not
WCAG "large", and the UX rule requires 4.5:1. Fix: pick whichever of white or near-black has the higher contrast.

**F7. The brand colour cannot be cleared, and saving a logo silently sets a colour.**
`src/Modules/Settings/views/settings.php:34`. `<input type="color">` always submits a value (default `#0E9F6E`), so
`BrandHandler.php:145` always stores a colour and the `''` branch never runs. Fix: add a "Use the default colour" toggle or
reset button that sends an empty value.

**F8. Logo decode happens before the size check.**
`src/Modules/Settings/Branding.php:48-57`. `imagecreatefrom*` decodes the whole image before the 6000px check. A 2 MB PNG can
declare tens of thousands of pixels per side and exhaust memory as a fatal error (a 500, not the friendly message). Fix: call
`getimagesize()` first and reject large dimensions before decoding. Re-encoding to PNG is otherwise correct: finfo MIME check,
fresh truecolor canvas, random name, `.htaccess` blocks scripts in `uploads/`, and the stored path is pattern-checked.
The comment says "square-fitted", but the code keeps the aspect ratio (see F25).

**F9. Auto mode still offers manual day screens.**
`src/Views/layouts/main.php:108-109` keep "Day openings" and "Day closings" in the sidebar. `public/closing_stock.php:60-66`
(history view) shows "Close This Day" for today in auto mode, and the read-only text says "close the day from the dashboard".
Tapping it bounces to Count stock with a notice. The header button and day notices are correctly hidden (`main.php:13`,
`view_helper.php:112`). Fix: hide both sidebar items when `!ReconPolicy::isManual()` (or keep one "Day history" link), and hide
the Close button and that copy in auto mode.

**F10. Earlier-day sales cannot be corrected when "Refunds on a later day" is off.**
`src/Models/SaleModel.php:479-481` tells the user "Refund it instead; the refund is recorded today". But `public/returns.php:7`
blocks non-Enterprise businesses when `returns.later_day` is off. In auto mode a sale from 23:55 can then be neither voided nor
refunded at 00:05, which breaks owner decision 2. Fix: in auto mode, always allow refunds of the previous days' sales, or hide
or disable the setting with an explanation, and make the void message match.

**F11. No route from an earlier-day sale to its refund.**
`public/sales.php:255`. The Void button shows only for today's sales, and the sale page has no "Refund" action, so the cashier has
to find Returns alone. Fix: show "Refund" (to `returns.php?action=new&sale_id=`) when the sale is completed and not voidable.

**F12. Enter in a cart field records the sale.**
`src/Views/sale_new.php:10`, with fields built in `public/assets/js/sale.js:94-100`. Quantity, price, discount and note inputs sit
inside the form, so Enter submits it. The confirmation pop-up was dropped (open owner decision 4), so a stray Enter records the
sale. Fix: in `sale.js`, prevent Enter submits from inputs other than the submit button (blur or move focus instead).

**F13. VAT-inclusive totals on the sale screen do not add up.**
`public/assets/js/sale.js:136-140`. Inclusive mode shows "Subtotal / Discount / Tax / Total", but Total is
Subtotal − Discount, because the tax is inside. Fix: in inclusive mode, label the row "Includes VAT ₦x" under Total.
(The amounts themselves are correct; see "Confirmed fine".)

**F14. A failed sale drops the whole cart.**
`public/sales.php:94-108`. On error (for example not enough stock), the POST falls through to the list page, and the JS cart is
gone. The grid lets you add more than stock (warning only, `sale.js:80`), so this is easy to hit. Fix: keep the cart in
`sessionStorage` (as `order.js` does) and redirect back to `?action=new` with the error. Or block the add when it would exceed stock.

**F15. Documents use the app sans, not Georgia.**
`src/Views/document.php:8`. Rule 3 says "Georgia stays the default for documents". The receipt and invoice also use six text
sizes (13, 14, 15, 18, 26, 30). Fix: Georgia stack for the document body, three sizes.

**F16. The in-app confirm on the invoice page is unstyled.**
`src/Views/document.php:88-103` loads `ui.js` (which builds `.ims-dlg*`) but not `app.css`, where those classes live. "Email to
customer" (`invoice_print.php:53`, `data-confirm`) opens an unstyled dialog. This was already true before the commit and is
carried over. Fix: move the dialog styles into `core/ui/bizlq-ui.css`.

**F17. The receipt does not consume the flash, so "Sale recorded" shows on the next page.**
`public/sales.php:332` calls `doc_page()` without `Flash::get()`, unlike `invoice_print.php:56`. After recording a sale, the
success toast appears later on whichever page comes next. Fix: pass `Flash::get()`.

### S4

**F18. Comments over 10 words or on two lines.** `public/assets/js/sale.js:12` (12 words); `src/Modules/Sales/SaleCatalog.php:9`
(11 words); `database/tools/day_rollover.php:2-3` (two comment lines). `public/sales.php:304-307` (receipt) keeps a four-line
comment in a block the commit rewrote.

**F19. Orphaned docblock.** `src/Modules/Stock/Stock.php:59`. "Lock products in ascending id order" now sits above `onHandAt()`;
it belongs to `lock()` at `:83`.

**F20. Sale screen UX details.** Category chips are `h-10` (40px, `sale_new.php:36-38`), below 44px. The screen uses five text
sizes (2xl, lg, base, sm, xs). The product image (`img`) is returned but not shown in the picker. A category with more than 40
products shows only the first 40, with no "type to find more" line (`SaleCatalog::LIMIT`). The scan on Enter has no busy indicator.

**F21. Money parse edge.** `sale.js:15` `K.parse` drops the exponent (`1e3` → ₦13.00), while `Money::parse` reads 1000.
Browsers allow `1e3` in `type=number`. The client value is what gets submitted for line prices. Fix: `Number(v).toFixed(3)`
before stripping.

**F22. The profit preview uses the product cost price.** `sale.js:122`. In FIFO or average costing, the saved COGS can differ.
Label it "Est. profit" or hide it when costing is not `simple`.

**F23. Search cost per keystroke.** `SaleCatalog::shape` runs `TaxService::resolve` and, with a location, `Stock::onHandAt` per
row: up to about 80-120 queries per search. Batch both.

**F24. Bizz toast details.** Text is 15px (rule: 16). There is no keyboard dismissal (click only). Hover pause works; touch has none.

**F25. Branding comment is inaccurate.** `Branding.php:43` says "square-fitted"; the code keeps the aspect ratio.

**F26. Two primary buttons on Settings** ("Save branding" and the settings Save). The "Show Powered by BIZLQ" label row is not
44px high (`settings.php:39-45`).

**F27. Migration 052 converts every `daily` business, including Enterprise owners who chose daily in onboarding.**
This matches decision 1 ("automatic by default"), but those owners chose manual explicitly. Tell them, or keep `daily` for
`tier='enterprise'`.

**F28. Time zones.** The rollover uses PHP `date()` (Africa/Lagos), while `opened_at` uses MySQL `NOW()` and `autoClose` compares
against `stock_movements.created_at`. If MySQL runs in another zone, the auto-close balance is taken at the wrong hour. There is
also no per-business time zone yet (the plan says "business time zone"). The same pattern existed in the closing screen.

**F29. Stale 10 Oct day after auto-close.** Its record's expected quantity is the ledger at the end of 10 Oct, while its sold
figure counts every sale dated 10 Oct (through 16 Nov). Decision 3 accepts this, but the history screen for that day will not
balance. A one-line note on that day's screen would help.

**F30. `busy.js` locks a form for 12s when the submit downloads a file** (CSV export): `pageshow` never fires. Add `data-no-busy` to
export forms.

**F31. `brand_css.php` returns any business's colour by id.** This is harmless (the order page shows it anyway), but ids are
enumerable. Optionally require the order-page slug instead of the id.

**F32. Leftovers.** `hide_preview_again` handling (`sales.php:104-108`) is dead now that the preview modal is gone. The Customers
app copies `public/assets/core` by hand while vendoring core 1.1.1 (no `ui_bizz`; it repeats the markup inline in
`crm/src/Views/layouts/main.php:143-145`), so drift is possible until wave 7. `landing.php:185` still sells "Close the day".

**F33. Pre-existing, not from this commit:** the `invoice_print.php` header says it needs `customers.manage`, but GET only needs
`customers.view` or `financials.view` (`PageGuard.php:23`). POST (email) is correctly `customers.manage`.

## Owner requests: status

| Request | Status |
|---|---|
| B2 Sale date is always today | Done: `Day::businessDate` and `forPosting` return today in auto mode. |
| B2 First action after midnight closes yesterday at 23:59:59 "not counted", opens today; scheduled script | Done: `rollover` from the layout and `businessDate`; `autoClose` writes uncounted records with `closed_at = date 23:59:59`; `day_rollover.php` is CLI only. |
| B2 Stock counts move to Count stock, any time | Done for gate and POST (redirect to `cycle_count.php`); sidebar and history still offer the day screens (F9). |
| B2 Voids and refunds of a closed day post as today's correction | Refunds yes (`Returns::record` posts on today); void is refused and points to refund; gaps F10, F11. |
| B2 Day-rule tests | Still to add (tester agent: `owner2_scenarios.php`). |
| Decision 3 (10 Oct sales left alone) | Respected; migration and rollover do not move sales. Display note F29. |
| B3 Bizz toast | Top right, icon circle, slides open, squashes to a line while fading, reduced motion respected; entrance shape F5. |
| B3 Replaces every alert in both apps | Done: no `alert/confirm/prompt` in either app; both layouts and the document page use `data-bizz`. |
| B3 Loading states | Done for form submits (`busy.js`), stock modal, category add, sale search; small gaps F20, F30. |
| B3 Components in core / `resources/views` | Deferred to Phase 5 wave 1 by the plan (not a finding). |
| B4 Logo upload, checked and resized | Done (512px PNG re-encode); F8. |
| B4 Brand colour with readable text | Colour applied on the order page and the document bar; readable text not applied (F1, F6); cannot clear (F7). |
| Decision 4 "Powered by BIZLQ", Enterprise-only removal | Done: order page and documents; non-Enterprise cannot turn it off (server check in `BrandHandler.php:138`, read-side check in `Branding::for`). |
| B4 Invoice redesign | Done (`doc_render`); F2, F3, F15. |
| Decision 5 "Miscellaneous (Other)" | Label only, now also in the P&L CSV and expense reports. |
| B5 Sale screen: search, picker, speed | Done: server search with a limit of 40, popular products first, categories, scan, mobile cart sheet with 56px "Record sale". |

## Confirmed fine

- **Ledger rule:** no new path changes stock because of a day. `autoClose` only writes `closing_stock_records` (expected = last
  `stock_movements.balance_after` before day end, physical NULL) and sets the day closed. `ensureOpen` only touches `business_days`.
  The closing screen now uses live stock for any open day. The stock modal writes through `Stock::countIfUnchanged`, which locks
  and refuses if stock moved since it was read.
- **Concurrency:** `rollover` locks the business row, then the older open days, inside one transaction (or the caller's), and is
  memoised per request. In auto mode `forPosting` takes a shared lock on today's day row.
- **Money:** `sale.js` totals equal `Pricing::price` in 5,000 fuzzed baskets (line discounts, largest-remainder order discount
  with the same tie-break, inclusive and exclusive VAT, 4-decimal quantities, UoM price × factor). The server stays the authority:
  it recomputes everything from the posted quantity, unit price and discount.
- **CSRF:** the kernel route `POST /settings/brand` (CSRF by default), `sales.php`, `inventory.php`, `invoice_print.php` POSTs
  call `CSRF::require()`. The multipart branding form carries `csrf_token`.
- **Permissions:** brand route `->ability('settings.manage')`, and the panel renders only with that ability. The sale search and
  items AJAX endpoints sit behind the `sales.php` PageGuard and check `canUseLocation`. `inventory.php?ajax=onhand` needs
  `stock.view` and checks the location. Cost is sent to the browser only with `financials.view`.
- **Tenant isolation:** every `SaleCatalog` query is scoped by `tenant_id` (products, inventory join, uoms, popular sales).
  `Branding` reads and writes by tenant; logo files are named per tenant with random bytes; old-logo unlink only uses a
  regex-validated path.
- **XSS:** `doc_render` escapes every text field; the raw slots (headline, price, amount, totals) receive only `money()` output.
  `sale.js` escapes names, units and UoM names, sends toasts as `textContent`, and builds hidden inputs through `esc`.
  `data-sale` JSON goes through `e()` (ENT_QUOTES). The logo path is pattern-checked before output. `powered_by_bizlq()` escapes
  the configured URL.
- **`brand_css.php`:** outputs only colours derived from a validated `#RRGGBB`, `nosniff`, `text/css`, cache-busted by the colour hash.
- **Global rule 1:** no native dialogs anywhere in either app; `data-confirm` uses the in-app dialog, and `busy.js` cooperates
  with it (the dialog's capture-phase handler runs first, and busy skips prevented submits).
- **Old flash banner:** gone from `main.php` and `superadmin.php` (now `ui_bizz`), and from the Customers app `main.php`
  (`data-bizz`). No caller of the removed `flashMessage` component remains. `plain.php` (Customers) has no flash to show.
- **Documents:** the only printable documents are the sale receipt and the invoice, and both use `doc_render`.
- **Core 2.2.0:** vendored `ui/` is identical to `ims/public/assets/core` and `crm/public/assets/core`. `Sanitize::date` now
  rejects non-strings in both copies.
- **Comments:** every other new comment is a single line of 7-10 words.
