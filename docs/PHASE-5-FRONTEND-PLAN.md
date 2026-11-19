# Phase 5 frontend plan: one component library, every screen rebuilt (draft for the owner, 2026-11-16)

Phase 5 rebuilds every screen of both apps from one shared set of components, following the UX rules
(global CLAUDE.md rule 3). It then deletes the old view code. Nothing here changes business logic: the modules
and models stay, and the tests must stay green after every wave.

## 1. Where the frontend lives

| Folder | What goes there |
|---|---|
| `core/views/ui/` | Shared PHP components, one file each (`button.php`, `field.php`, `sheet.php`, ...). Used by both apps. |
| `core/ui/` | Shared browser files: `bizz.js` and `busy.js` (done), plus one small script per interactive component. Published to `public/assets/core/`. |
| `core/design/` | Tokens: colours, type scale, spacing, radius, shadows; light and dark. |
| `ims/frontend/` (and `crm/frontend/`) | The app's own screens: `layouts/`, `pages/<module>/`, `partials/`, and page scripts. |
| `ims/public/*.php` | Thin entry points only: check access, load data, pick a page. No markup. |

Each page gets its data as one plain array, which is also the shape a JSON API would return. That keeps a later
React move cheap: the same arrays become API answers.

## 2. Design rules every component follows

- **Type:** one sans family. Body 16 px, line height 1.5. Three sizes per screen: 14 (secondary), 16 (body), 24 (titles).
  Hierarchy comes from size and weight.
- **Touch:** every control is at least 44 px; the primary action is 48-56 px and sits in the thumb zone on phones.
- **Colour:** one accent (the brand colour) for the primary action and progress; good, warning and bad colours only for state;
  text contrast at least 4.5:1; light by default, dark mode cared for.
- **Clutter:** no eyebrow labels, no card around everything, no explanation paragraphs; an "i" tap opens the explanation.
- **Feedback:** every tap answers at once (pressed state, busy spinner, bizz toast); an empty state is one sentence and one action.
- **Mobile first:** designed at 360 px, then 768 and 1366.
- **No inline styles or handlers**, so `style-src 'unsafe-inline'` can be removed at the end.

## 3. The components

| Group | Components |
|---|---|
| Shell | App layout (sidebar, top bar, bottom tabs on phones), page header with one primary action, back link |
| Actions | Button (primary, secondary, quiet, danger; busy state), icon button, confirm modal (replaces every `data-confirm`) |
| Input | Field wrapper (label, hint, error), text, number, money (₦), quantity, phone, date, select, search box, toggle, checkbox, segmented control, chips |
| Display | Stat with "what this means" tip, badge, money and quantity formatters, list row, responsive table (rows become stacked items on phones), empty state, pagination, tabs, disclosure |
| Overlays | Bottom sheet on phones that becomes a side panel on desktop, bizz toast (done) |
| Commerce | Product card, cart line with quantity stepper, totals block, document (receipt and invoice) |
| Charts | Chart frame with title, plain-language sum line and accessible table |

## 4. What was built in this session and how it moves in

| Built now | Becomes |
|---|---|
| bizz toast, busy states (`core/ui`) | Already shared; stays as is |
| New sale screen (`src/Views/sale_new.php`, `sale.js`) | Split into search box, chips, product card, cart line, stepper, sheet, segmented control |
| Receipt and invoice (`src/Views/document.php`) | The document component |
| Branding panel, set-count modal, inline category add | Field, toggle, sheet and confirm components |

## 5. Waves

Each wave: rebuild the screens, check them at 360 and 1366 px in a browser, keep every test green,
then run the two review agents (logic tester and findings recorder).

1. **Foundation:** tokens, `core/views/ui`, the shell, the confirm modal, the sheet. Fold in the screens from section 4.
2. **Every day:** Home, Sales (list and detail), Stock, Products, Categories, Expenses, Count stock, Add new stock.
3. **Money:** Financial, Reports, Analytics, Cash-up, VAT. This is where owner batch 6 lands:
   plain titles, a "what this means" tip on every figure, and sums such as "Received 40 − Sold 30 − Adjusted 2 = Net change +8",
   plus pre-summed daily figures for speed.
4. **Buying and branches:** Suppliers, Purchase orders, Reorder, Transfers, Batches, Units.
5. **Customers and orders:** Orders, Returns, Invoices, Customers, Customer sync, the public order page.
6. **Admin:** Users, Roles, Security, API tokens, Audit log, Notifications, Billing, Upgrade, sign-in pages.
7. **Customers app:** after Phase 5, by owner decision (it needs core 2.x first; see `CRM-ADOPTION-HANDOFF.md`).
8. **Clean-up:** delete `view_helper.php`, the old `components.php`, `order.css`, the raw palette, the bridge shims and
   `style-src 'unsafe-inline'`; run the architecture tests in strict mode on the whole codebase.

## 6. Owner decisions (2026-11-16)

1. Folder layout agreed: `frontend/` inside each app, shared components in `core`.
2. The Customers app moves after Phase 5, not inside it.
3. "Powered by BIZLQ" links to `landing.php` until `BIZLQ_SITE_URL` is set.
4. The sale confirmation pop-up stays (restored, with "Don't ask again").

## 7. Status

**Wave 1, foundation (2026-11-16): done.**

- Components: `core/views/ui/` (prefix `bz_`), loaded by `core/views/ui.php`; core is 2.3.0.
- Sheet: `core/ui/sheet.js`. Confirm modal: the existing `data-confirm` dialog in `ui.js` (styles already in core).
- Shell: `frontend/layouts/app.php` (moved from `src/Views/layouts/main.php`). Bottom tabs on phones are not built.
- Pages in `frontend/`: `pages/dashboard.php`, `pages/sales/new.php`, `partials/document.php`.
- `FRONTEND_PATH` is defined in `src/load.php`.
- Rule from the owner: redesigns never change the colour tokens and never drop an existing chart or figure.
- Design reference the owner chose: dreamscore.dreamstechnologies.com/tailwind.

**Next: wave 2**, starting with the Sales list and detail, then Stock and Products.

## 8. Plan to finish Phase 5 (agreed 16 Nov 2026)

The owner approved the mockups (`docs/screens/mockups-v1/`): phone tables are two-line rows that open on tap, the restocking
banner moves to the bell, Settings groups Tax, Returns and Customers under "Sales". The rules for every screen are in
`docs/DESIGN-SPEC.md`. Tick each line when it is done and checked. An hourly job in the working session reads this list and
carries on from the first unticked line.

**How each step is done**

- Steps A and B are done by the lead session, by hand, because every later screen copies them.
- Steps C to G: one agent per line, in parallel, on a cheaper model. Each gets the spec, the three example pages and its own
  list of files, and touches nothing else (no shared component, no layout, no CSS, no test, no Tailwind build).
- After each step: `php -l` on changed files, one Tailwind build, one full test run, recreate the demo login, screenshots at
  1366 and 390, then fix what they show.
- Nothing is committed until the owner asks.

**Cross-check (risks found before starting)**

| Risk | Guard |
|---|---|
| Tests read page wording or ids | Agents search `database/tests/` before changing wording; full run after each step |
| Two agents edit one file | Each agent has a fixed file list; shared pieces change only in step A |
| A screen loses a field or action | Spec section 7; lead compares old and new for each screen |
| `public/vat_report.php` holds the owner's uncommitted change | Built on top of it, never reverted |
| Clean-up deletes something still used | Step H deletes a file only after a search shows no caller and the full run passes |
| Tailwind drops a class built from pieces | Spec forbids it; build runs after each step |
| Tests reset `ims_test` | Demo login recreated after each run; `ims_db` never touched |

**Checklist**

- [x] A1. Shared components: toolbar, row menu, numbered pagination, two-line phone rows with tap sheet, toggle, textarea, tabs, sections, disclosure, tip, key-value list; cards at 16 px corners
- [x] A2. Shell: title once in the top bar, banner removed (bell keeps the count), bottom tabs on phones
- [x] A3. Sale cart: change quantity and remove a line from the cart
- [x] B1. Example table page: Products list (and Categories)
- [x] B2. Example form pages: Product form, Settings
- [x] B3. Bring Dashboard, Sales list and Sale detail in line with the spec
- [x] B4. Check step A and B: build, full tests, screenshots
- [x] C. Every day: Stock (`inventory`), Expenses, Count stock (`cycle_count`), Add new stock (`stock_intake`), Opening stock, Closing stock, Movements, Product history (`product_lifecycle`)
- [x] D. Money: Profit and loss (`financial`), Reports, Analytics, Cash-up, VAT report, Export
- [x] E. Buying and branches: Suppliers, Purchase orders, Reorder, Transfers, Batches, Units (`product_units`), Locations, Tax classes
- [x] F. Customers and orders: Online orders, Returns, Invoices, Invoice print, Customers, Customer sync, public order page
- [x] G. Admin: Users, Roles, Security, API tokens, Audit log, Notifications, Upgrade (both), sign-in, two-step, register, forgot and reset password, verify email, landing, 404
- [x] H. Clean-up: delete `src/Views/components.php` helpers no longer called, old pagination and sort helpers, the stacked-row CSS, unused JS and CSS, dead view files; then full tests
- [x] I. Final check: both review agents (logic brute-tester, findings recorder), fix findings, update section 7 status

## 9. Status (17 Nov 2026)

- Steps A to H are done. Every screen in `public/` and the module views now renders from `frontend/pages/` with the `bz_` components; the operator console uses `frontend/layouts/superadmin.php`, the sign-in pages `frontend/layouts/auth.php`.
- Checks after the last change: `php -l` on every file, Tailwind build, core 99 of 99, full suite 2170 of 2170, and a signed-in crawl of every page on both plans with no PHP errors and no double-escaped text.
- Removed: `src/Views/components.php` (its three extra icons moved into core), the six old module views, `paginationHtml`, `sortLink`, `cashUpBadge`, `invoiceBadge`, the old stacked-row CSS and script, the bottom notice banner, the closing-day Alpine helper, `src/Views/order_page.php`, `src/Views/layouts/superadmin.php`.
- New in core: `bz_toolbar`, `bz_menu*`, `bz_tabs`, `bz_sections*`, `bz_disclosure`, `bz_tip`, `bz_kv`, `bz_toggle`, `bz_textarea`, `bz_sign_class`, `bz_text`, numbered `bz_pagination` (with a page parameter), table phone slots and sort headings, `ui/rows.js`.
- Owner-visible changes worth a look: the landing and sign-in pages are now light (they were dark); the opening-stock "Note" field was never saved and every opening note gets an "[Unrecorded Sale]" prefix (both old behaviour, left as is); the 404 page stays inside the app shell.
- Step I done: both review reports and the fixes are in `docs/reviews/phase5-logic.md` and `docs/reviews/phase5-tests.md`. The core preset still offers the raw Tailwind palette for other apps; no IMS page uses it.
