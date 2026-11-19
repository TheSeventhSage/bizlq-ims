# Phase 5 logic review

Reviewer: independent logic brute-tester. Date: 17 Nov 2026. Scope: the uncommitted Phase 5 work in `ims` and `core`.

## Verdict

The move is sound. No permission check, POST handler, redirect, CSRF field, form field `name`, hidden field or `action` value was lost on any money or stock screen. No raw user data reaches the page, and no reflected input came back unescaped in about 150 hostile requests.

Two component bugs need fixing before commit:

1. Three pages close tables by hand and leave a `<div>` open.
2. `bz_text()` now runs on user data and lets numeric entities through.

The rest are low-severity edge cases.

## How I checked

- **Logic.** I tokenised every changed `public/*.php` file, old (`git show HEAD:`) and new, and dropped inline HTML and `<?= ?>` echoes. Then I diffed the remaining PHP statements. Only template `if`/`foreach` lines, `require` of the page file and `renderView` titles changed. The few moved statements are view-only (listed under "Fine").
- **Field names.** For each screen I extracted every `name=`, `action=`, hidden `value=`, `bz_input/select/textarea/check/toggle/segmented` name and `bz_menu_post` field from the old file and from the new page files, then compared the two sets. Every difference traced back to a renamed helper call, not a lost field.
- **Live tests.** I signed in as `demo` and loaded about 150 URLs with script tags, quote-breakers, numeric entities, negative and huge page numbers, foreign ids, unknown `?report=`/`?s=` values and array parameters. For each response I checked the status, PHP warnings, raw reflection and tag balance.
- **Test records.** I created two products through `/products` and one return (#44 on sale 426) through the new return form.
- **Interrupted.** At about 09:45 the test database was reset by another process. The app showed "Database update needed", then the `demo` login stopped working, so live testing ended there. My test records may be gone.

## Findings

### 1. Medium: tables closed by hand leave the wrapper `<div>` open

- **Where.** `frontend/pages/sales/view.php:30` and `:65`, `frontend/pages/returns/view.php:13` and `:33`, `frontend/pages/invoices/aged.php:13` and `:33`.
- **What is wrong.** `bz_table_open()` (`core/views/ui/table.php:18-20`) now opens `<div class="sm:overflow-x-auto">` and pushes onto `$GLOBALS['bz_table_wrap']`. These three pages need a `<tfoot>`, so they write `</tbody><tfoot>…</tfoot></table>` themselves and never call `bz_table_close()`. As a result the div is never closed, and the stack keeps a stale `true`. A later `bz_table_close()` on the same page would pop the wrong entry. This is a regression: in HEAD, `bz_table_open()` had no wrapper.
- **Proof.**
  - `GET /sales.php?action=view&id=425` gave 46 `<div` openings and 45 closings.
  - `GET /returns.php?action=view&id=44` gave 44 openings and 43 closings.
  - Every other crawled page balanced.
- **Fix.** Let the component close a table that has a footer, for example `bz_table_close(string $foot = '')` returning `'</tbody>' . $foot . '</table>' . (wrap ? '</div>' : '')`. Then the three pages pass their `<tfoot>…</tfoot>` HTML to it.

### 2. Medium: `bz_text()` lets numeric entities from user data through

- **Where.**
  - The change itself: `core/views/ui/page.php:3-6`. Commit-level diff: `badge.php:12`, `card.php:10,12`, `empty.php:5`, `field.php:22,24`, `stat.php:22,24`, and the layout subtitle at `frontend/layouts/app.php:296`.
  - User data reaches it at:
    - `frontend/pages/catalog/products.php:43`: the unit in the stock badge.
    - `frontend/pages/stock/lifecycle.php:32`: the product name as the subtitle.
    - `frontend/pages/money/cashup.php:51`: the shift label as the card title.
    - `frontend/pages/day/closing_history.php:30`: the posted `reason` in a badge.
- **What is wrong.** These helpers used `e()` before. They now use `bz_text()`, which turns `&amp;#…;` back into a live entity. A stored `&#60;b&#62;` or `&#x202E;` therefore shows as `<b>` or as a right-to-left override, instead of the literal text. It cannot add tags or scripts, because an entity in a text node stays text. But it breaks the "escaped exactly once" rule and allows text spoofing, for example reversing a product name.
- **Proof.**
  - I created a product with name `ZZQB &#60;b&#62;bold &#x202E;txet` and unit `pc&#60;i&#62;`.
  - The products list badge rendered `3 pc&#60;i&#62;`, which displays as "pc<i>".
  - `/product_lifecycle.php?product_id=179` rendered the subtitle as `ZZQB &#60;b&#62;bold &#x202E;txet`, with live entities.
  - The `<title>` on the same page showed `&amp;#60;`, correctly escaped.
- **Fix.** Make `bz_text()` restore only the currency entity, for example `str_replace('&amp;#8358;', '&#8358;', e($s))`. Or go back to `e()` and keep the brief's rule of passing `html_entity_decode(money(...))` to escaped arguments. Either way, user text is then escaped exactly once.

### 3. Low: `bz_text(null)` and `bz_table_close()` without an open table are fatal

- **Where.** `core/views/ui/page.php:3` and `core/views/ui/table.php:25`.
- **What is wrong.**
  - `bz_text()` accepts `?string`, but the ims `e(string $v)` (`src/Helpers/helpers.php:404`) does not accept null. So `bz_stat()` with a missing title, or a `bz_kv()` row with a null label, throws.
  - `bz_table_close()` calls `array_pop()` on a global that may not exist yet.
- **Proof.** From the PHP CLI:
  - `bz_text(null)` gives `TypeError: e(): Argument #1 ($v) must be of type string, null given`.
  - `bz_table_close()` with no open table gives `TypeError: array_pop(): Argument #1 ($array) must be of type array, null given`.
- **Fix.**
  - In `bz_text()`, use `e((string)$s)`.
  - In `bz_table_close()`, pop from `$GLOBALS['bz_table_wrap'] ??= []`.

### 4. Low: on Cash-up, Enter in the Reason box now means Reject

- **Where.** `frontend/pages/money/cashup.php:74-78`.
- **What is wrong.** The Reject button now comes before Approve in the DOM. `flex-col-reverse` only changes the visual order. When both the Reason input and Reject are shown (a variance over the threshold and the user may approve), pressing Enter in Reason clicks the first submit button, which is Reject. The old page had Approve first. The `data-confirm` on Reject still asks first, so nothing is posted without a second action.
- **Proof.** Code path: the browser's implicit submission uses the first submit button in tree order. `ui.js:76-84` then opens the "Reject this cash-up?" dialog.
- **Fix.** Put Approve first in the markup and order them visually with `sm:flex-row-reverse` or `order-*` classes.

### 5. Low: `?report[]=x` gives HTTP 500, and an unknown report looks like an empty inventory report

- **Where.** `frontend/pages/money/reports_head.php:8` and `public/reports.php:6,135`.
- **What is wrong.**
  - An array `report` reaches `urlencode()` and throws.
  - An unknown `report` string loads the inventory page file, but `$data` is empty and the page title is blank. It then says "No products to show yet" even when the business has products.
  - Note that the old page printed `$report` raw (HEAD `public/reports.php:157` and `:168`), which was a reflected XSS. The new page escapes it, so this phase fixed a real hole.
- **Proof.**
  - `GET /reports.php?report[]=x` returned 500. `logs/app.log` recorded `urlencode(): Argument #1 ($string) must be of type string, array given … reports_head.php:8`.
  - `GET /reports.php?report=<script>…` returned 200 with an empty "Inventory report".
- **Fix.** In the entry file, normalise once: if `$report` is not one of the five known strings, set it to `'inventory'`. This is a one-line input check before the `switch`, and the query and permission logic stay the same.

### 6. Low: an array `?s=` on Settings raises a warning

- **Where.** `frontend/pages/settings/settings.php:18`.
- **What is wrong.** `(string)($_GET['s'] ?? '')` on an array gives "Array to string conversion".
- **Proof.** `GET /settings?s[]=x` printed `Warning: Array to string conversion in …settings.php on line 18`.
- **Fix.** Use `$asked = is_string($_GET['s'] ?? null) ? $_GET['s'] : '';`.

### 7. Low: the lifecycle page has its own copy of the pager

- **Where.** `frontend/pages/stock/lifecycle.php:9-30` and `:75`.
- **What is wrong.** This duplicates `bz_pagination()`, which already takes a custom parameter name. The copy also has no Previous and Next arrows.
- **Proof.** Read both. `bz_pagination($pg, $baseUrl, $noun, $param)` is at `core/views/ui/pagination.php:3`.
- **Fix.** Replace the closure with `bz_pagination($tl, $tlBase, 'days', 'p')`.

### 8. Low: keyboard and screen-reader gaps in the menu, sheet and phone rows

- **Where.** `core/ui/rows.js:7-26`, `:99`, `:101` and `:109`; `core/ui/sheet.js:116-130`.
- **What is wrong.**
  - **Menu.** The menu button says `aria-haspopup`, but Escape does not return focus to it. Tab moves out and leaves the menu open, and there is no arrow-key movement.
  - **Sheet.** The sheet sets `aria-modal`, but focus is not trapped. Tab reaches the page behind it.
  - **Sheet focus.** A sheet opened from the phone row sheet remembers the cloned button as "last". That clone sits in the now-hidden row sheet, so focus is lost on close.
  - **Phone footers.** Footer cells with `colspan` get the first column's heading as their label, so the phone footer shows "Product  Net of tax" (`rows.js:38`, CSS `bizlq-ui.css:88`).
- **Proof.** Code path only. JavaScript could not be run here.
- **Fix.**
  - In `closeMenu()`, focus the button on Escape, and close the menu on `focusout` outside the list.
  - In `sheet.js`, trap Tab inside `.bz-sheet`.
  - When the row sheet hands off, pass the real row as `from`.
  - Set `data-label=""` on footer label cells.

### 9. Low: four entry files changed line endings

- **Where.** `public/batches.php`, `public/product_units.php`, `public/purchase_orders.php` and `public/users.php`.
- **What is wrong.** These were LF in HEAD and are now CRLF. `git diff` therefore shows each as a full rewrite, which hides the real change from reviewers. My token diff shows the logic is unchanged.
- **Proof.** `od -c` on the first bytes: HEAD has `<?php\n`, the working copy has `<?php\r\n`.
- **Fix.** Convert the four files back to LF before committing.

### 10. Low, existed before this phase: the return sale picker always shows page 1

- **Where.** `public/returns.php:51`, which calls `SaleModel::all(['status' => 'completed'], 1)`, and `frontend/pages/returns/pick_sale.php:22`.
- **What is wrong.** The page prints numbered page links, but the entry file hard-codes page 1, so page 2 shows page 1 again. HEAD had the same code at `public/returns.php:97`.
- **Proof.** Code path. I could not confirm it live because the database reset first.
- **Fix.** Pass `max(1, (int)($_GET['page'] ?? 1))`. This is a logic change, so the owner should approve it.

## Existed before this phase, outside this phase's code

Entry logic that was not changed throws on array parameters:

- `GET /inventory.php?q[]=x` returns 500 (`trim()` in `public/inventory.php:41`).
- `GET /movements.php?cat[]=x` returns 500 (illegal offset in `public/movements.php:8`).
- `sales.php` and `expenses.php` print warnings from `Database.php:57` and `field.php:42`.

These are noted only. They are not part of this phase.

## Checked and fine

### Money and stock forms

Every posted field is preserved. I compared the old and new names one by one:

| Screen | Fields checked |
|---|---|
| Closing stock | `record_date`, `expected_qty[]`, `physical_qty[]`, `notes[]`, `reason[]`, `custom_note[]`, `action=reopen` |
| Opening stock | `record_date`, `suggested[]`, `qty[]`, `notes[]`, `reason[]`, `custom_note[]` |
| Count stock | `location`, `location_id`, `counted[]`, `note[]` |
| Add new stock | AJAX fields `ajax`, `csrf_token`, `product_id`, `quantity`, `code`, `expiry_date`, `unit_cost` |
| Returns | `sale_id`, `lines[id][quantity]`, `lines[id][write_off]`, `refund_method`, `reason` |
| Cash-up | `operating_mode`, `cash_variance_threshold`, `period_lock_date`, `shift`, `location_id`, `counted_cash`, `note`, `decision`, `reason`, `action`, `id` |
| Purchase orders | `recv[]`, `batch[][code]`, `batch[][expiry]`, `location_id`, `note`, `action=receive/send/cancel`, `id`; create lines `product_id[]`, `quantity[]`, `unit_cost[]`, `uom_id[]` |
| Transfers | `product_id`, `from_location_id`, `to_location_id`, `quantity`, `note`, `instant`, `action=receive/cancel`, `id` |
| Invoices | `action=payment`, `invoice_id`, `amount`, `method`, `paid_on`, `reference` |
| Expenses | `paid_from`, `receipt` with `multipart`, `action=create/update/delete`, `id` |

All other screens (auth, superadmin, settings, catalog, tax, locations, users, roles, tokens, notifications, upgrade) also match. For example, the upgrade payment form keeps its `CSRF::field()`, `plan` and `payments/initiate.php`.

### End-to-end check

I posted a return using only the new form's field names (`lines[810][quantity]=1`, `refund_method=cash`). It was recorded as return #44, and the app redirected to the return view.

### Logic moved out of entry files is view-only and unchanged

- `$locSelect` and `CashUpModel::approvals()` (cash-up).
- `$adjLocs` with `Permission::filterLocations()` (stock list).
- `UserModel::locationIds()` (users).
- `CustomerModel::find()` (return form).
- The `planButton()` rules (upgrade).

`purchase_orders.php` now serves the create form at `?new=1`. The POST handler and redirects are the same as before.

### Escaping

- No raw `<script>` or `"><b>` came back in about 150 hostile requests.
- Login failure echoes the username escaped.
- `data-confirm` texts built from product, customer, supplier, location and user names are escaped once by `bz_menu_post()` (`core/views/ui/menu.php:27`). The dialog shows them with `textContent` (`ui.js:25`).
- Chart labels in `analytics.php` use `json_encode()`, which escapes `</`.
- The Adjust `@click` arguments are `htmlspecialchars(json_encode(...))`.
- The Phase 5 pages pass `html_entity_decode(money())` or `bz_text` notes correctly. No `money()` output is wrapped in `e()`.

### Other ids and odd numbers

- Foreign or missing ids for sales, returns, products, lifecycle, expenses and stock history give the branded 404.
- A foreign `sale_id` on the return form falls back to the sale picker.
- Negative, zero and huge page numbers are clamped by `paginate()` and `bz_pagination()`. There were no errors.

### Components

- `bz_pagination` handles one page (prints nothing), a page past the end (clamped), and a base URL that ends in `?` or `&`.
- `bz_select` with a `null` or `0` selection behaves.
- In `bz_toggle` with `off`, the checked box wins over the hidden value.
- Menus clamp to the left edge, open upwards near the bottom, and cannot pass the right edge.
- The phone row sheet clones menu forms with their CSRF fields and `data-confirm`, and the Adjust button on the stock list is routed to the real button.
- The sale page table is `noStack`, so the rows that `sale.js` renders later are not hidden on phones.

### Other

- **`money()`.** The minus now comes before the naira sign. No test or script depends on the old order.
- **Removed helpers.** No caller remains for `paginationHtml`, `sortLink`, `cashUpBadge`, `invoiceBadge` or the deleted views. Module handlers now load `frontend/pages/<module>/`.

## Fixes applied (17 Nov 2026, lead session)

- Unclosed table wrapper: `bz_table_close()` now takes the footer rows; sales detail, return detail and aged receivables use it. Live check: sales, returns, settings and reports pages have equal `<div>` and `</div>` counts.
- `bz_text()` now restores only the naira sign entity; all other entities from user data stay escaped.
- `bz_text(null)` and `bz_table_close()` with nothing open no longer throw.
- `?report[]=` and `?s[]=` no longer error (reports entry, settings page and settings handler accept strings only).
- Cash-up: Approve comes first in the markup, so Enter approves; the order on screen is unchanged.
- Lifecycle uses `bz_pagination(..., 'p')`; its local copy is gone.
- Escape on a row menu returns focus to its button; Tab stays inside an open sheet.
- Line endings of `batches.php`, `product_units.php`, `purchase_orders.php`, `users.php` restored to LF; their diffs now show only the HTML move.
- Not changed, owner to decide: the return sale picker always shows page 1 (old bug), and array parameters still error on `inventory.php` and `movements.php` (old entry code). The phone footer label point is left as low priority.
