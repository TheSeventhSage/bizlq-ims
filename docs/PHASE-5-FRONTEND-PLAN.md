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
