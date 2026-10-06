# Post-Enterprise Backlog (UX, copy, features, cross-cutting)

**Status:** Recorded 2026-07-15. Mostly implemented; see "Implementation status" below.
**Source:** Direct user feedback. Captured verbatim first, with an engineering interpretation under each.
**Note:** No em dashes anywhere in this project going forward (see A1).

## Implementation status (as of 2026-10-05)

Checked against the git log and migrations, not by running the app.

| Item | Status | Evidence |
|---|---|---|
| A1 Remove em dashes | Built | `8f66589` |
| B1 Design mockup document | Likely superseded | BIZLQ design-system foundation `41bed28`, `docs/UI-REVAMP-PLAN.md`; not verified |
| B2 Inventory page UX | Built | `d543424` |
| B3 CSV export | Built | `d543424`, `public/export.php` |
| C1-C3 Copy fixes | Built | `1213ca0` |
| C4 Sale naming | Probably built | `034935c` "clearer sale reference"; not verified |
| D1 Customer per sale | Built | migration 015, `034935c` |
| D2 Operator per sale | Built | migration 021, `034935c` |
| E1/E2 Mobile scan intake | Built | `9619f22`, `public/stock_intake.php` |
| F1 Expense receipt image | Built | `02ba8b3` |
| F2 Expense operator | Built | migration 022, `02ba8b3` |
| G1 Global user attribution | Not built | Brainstorm first. Partial: sales, expenses, POs, transfers record `created_by` |
| G2 Location tracking | Not built | Brainstorm first. Privacy and consent design required |
| H1 Purchase history per product | Built | `d543424` |
| H2 Service items | Not built | Documented, deferred |
| H3 Purchase/sale/profit taxes | Not built | Documented, deferred |

---

## A. Global style

### A1. Remove all em dashes project-wide

- **Ask:** "Remove all em dashes in this project."
- **Scope:** every `-` (and any `–` used as an em dash) in PHP comments, UI/display strings, docs, and
  memory. Replace with a comma, colon, parentheses, or a plain hyphen as reads best.
- **Care:** a few model error strings contain `-`; changing them is fine, but re-run the full gate
  suite afterward in case any test asserts on message text.
- **Going forward:** already adopted. New code and docs use no em dashes.

---

## B. Design system and page UX

### B1. Full design mockup document (whole project)

- **Ask:** "Full design mock up document for this project after this Enterprise upgrade required."
  and "there isn't any uniqueness to this design at all."
- **Interpretation:** produce a proper design system + mockups: visual identity (color, type, spacing,
  components), a distinctive look (not generic Tailwind default), and page-by-page mockups covering the
  full Enterprise surface. This becomes the reference for a UI refresh pass.

### B2. Inventory page UX overhaul

- **Ask:**
  - "First users wont understand the essence of the tabs above." (the movement-type tabs / filters)
  - "Filters lack UI with good UX. Current one will give bad UX. Use libs if needed."
  - "there isn't any uniqueness to this design at all."
- **Interpretation:**
  - Make the tabs self-explanatory (clear labels, short helper text, or an intro line explaining what
    each view is for).
  - Rebuild the filter controls with a real filter UI (consider a small library for multiselect / date
    range / chips) instead of raw selects.
  - Give the page a distinct, branded layout consistent with B1.

### B3. CSV export button more discoverable and reusable

- **Ask:** "CSV export button should be more user relatable."
- **Interpretation:** make export a prominent, consistent, reusable action wherever a table appears
  (a standard "Export CSV" affordance), not buried or one-off.
  button text should be relatable.

---

## C. Copy and wording (make text relatable)

### C1. "COGS" wording

- **Ask:** "COGS txt. should be relateable."
- **Interpretation:** replace the acronym in the UI with plain language, e.g. "Cost of goods" or
  "What it cost you". Keep COGS only where an accountant expects it (exports/reports), tooltip the rest.

### C2. "Run" button wording

- **Ask:** "Run btn. make more relateable text."
- **Interpretation:** rename generic "Run" buttons to say what they do (e.g. "Generate report",
  "Apply filters"). Audit all "Run" labels.

### C3. "Stock Movements" wording

- **Ask:** "Stock Movements txt => Stock Changes or something better."
- **Interpretation:** rename "Stock Movements" / "Stock Log" nav + headings to "Stock Changes" (or a
  clearer phrase). Update the nav item, page title, and any references.

### C4. Sale naming is confusing

- **Ask:** "Name given to a sale == Confusing. Better name Required."
- **Interpretation:** the identifier/label for a sale ("Sale #N" / the notes field) reads as confusing.
  Design a clearer sale reference and labeling, tied to customer + operator attribution (see D). Decide
  what a sale is called on the list, the detail page, and the receipt.

---

## D. Sales: customer and operator attribution

### D1. Record the customer per sale (Enterprise)

- **Ask:** "I believe that the enterprise takes down the customer's name for each sale, in order to
  know who bought what."
- **Current state:** `sales.customer_id` exists (Phase 5) and is captured for attributed/credit sales,
  but cash/anonymous sales may skip it.
- **Interpretation:** for Enterprise, make customer capture a first-class, encouraged step on every
  sale (quick pick or walk-in), so "who bought what" is answerable. Keep anonymous allowed but easy to
  attribute.

### D2. Record who recorded the sale (operator)

- **Ask:** "Also I believe it does take note of who is recording."
- **Current state:** `sales` has no `created_by`.
- **Interpretation:** add operator attribution to sales (and show it on the detail/receipt). Part of the
  broader cross-cutting attribution in G1.

---

## E. New feature: mobile stock intake with scanning

### E1. Scan-driven intake on mobile

- **Ask:** "Stock intake on mobile == scan item + take req. txt records."
- **Interpretation:** a mobile-friendly intake screen: scan a barcode to identify the product, then
  capture the required fields (quantity, batch code, expiry, cost) quickly.

### E2. Rapid continuous batch-intake session (no add -> record -> save per item)

- **Ask:** "there is a batch intake that doesn't req. click add -> record -> save, per intake. Better ==
  record batch -> intake (with scan) - save, intake (with scan) - save, intake (with scan) - save, ->
  till final, -> stop for now closes the adding functionality."
- **Interpretation:** an intake **session**: open the session once, then repeatedly scan + fill + save
  each item in a fast loop (each save is instant and clears for the next scan), continuing until the
  operator taps "Stop", which closes the session. Optimized for speed on a phone at the stockroom.
- **Reuse:** builds on the existing scan resolve (`BarcodeModel::resolve`), batches (`BatchModel`), and
  the purchasing/GRN or an opening-batch path.

---

## F. Expenses

### F1. Receipt image per expense

- **Ask:** "Add functionality to add a receipt image for each expense."
- **Interpretation:** allow attaching a receipt image (upload) to each expense; store and show it on the
  expense record. Reuse the existing image-upload approach used for product images.

### F2. Record who created the expense

- **Ask:** "record the person who did it".
- **Interpretation:** operator attribution on expenses. Part of G1.

---

## G. Cross-cutting: global operator and location attribution (BRAINSTORM FIRST)

The user flagged these as **tiered globally** and to be **brainstormed** before implementing.

### G1. Attach the signed-in user to every action

- **Ask:** "I think there should be a global attachment of the signed in user to every action taken.
  Just for docs purposes. It's an extra added detail."
- **Interpretation:** a universal `created_by` / actor stamp on every mutating action (not just the
  privileged ones already in `tenant_audit_log`). Decide: extend the audit log to cover all writes, add
  `created_by`/`updated_by` columns broadly, or a hybrid. Keep it lightweight and non-blocking.

### G2. Capture and continuously track user location

- **Ask:** "grab the users location details upon login and continuously track."
- **Interpretation:** capture location at login and track over the session.
- **IMPORTANT (flag for the brainstorm):** this is privacy-sensitive. Continuous location tracking of
  staff needs explicit consent, a clear purpose, retention limits, and likely per-tenant and per-user
  opt-in. Scope the legal/ethical footprint before building. Record now, design carefully later.

### Decision for G

- "These should be actions tiered globally. We will brainstorm on them." Hold for a dedicated design
  session; do not implement G1/G2 blindly.

---

## H. New scope (raised 2026-07-18, during the UI revamp)

### H1. Purchase history per product (replaces "attach vendors")
- **Ask (updated 2026-07-18):** "instead of add vendors to a product, add a simple CTA to all stock lists
  to view purchase history." The purchase history shows every vendor the goods were bought from.
- **Why simpler:** the data already exists. `po_lines -> purchase_orders -> suppliers` (plus
  `goods_receipts`) already records which vendor supplied each purchase; nothing surfaces it per product.
  A product-vendor table is not needed.
- **Plan (preferred):** add a "Purchase history" CTA on every stock/product list row (alongside
  History/Adjust). It opens a per-product view listing each purchase: date, supplier/vendor, quantity,
  unit cost, and PO/GRN reference, newest first, with the distinct set of vendors summarised at the top.
  No new schema; reads existing purchasing data. Enterprise (purchasing) only; hidden/empty for SMB.
  Add a `PurchaseOrderModel::historyForProduct($productId)` query and a small view. Still DEFERRED per
  "document first" unless asked to build now.

### H2. Service-company support (non-stock / service items)
- **Ask:** "How does a service company make use of this then, we need to know."
- **Current:** every product tracks stock; there is no service / non-stock type. A pure service business
  cannot use it correctly today (they would fake infinite-stock products).
- **Plan:** add `products.type ENUM('stock','service') DEFAULT 'stock'`. A service line sells (price, tax,
  revenue) but posts NO stock movement, cost lot, batch, or reorder; inventory value and low-stock exclude
  services. Ledger invariant holds (services post nothing). Broadens toward the "every business" vision.
- **DECISION (user, 2026-07-18): goods AND services in one app.** Any tenant can sell stock items, service
  items, or both in the same sale (e.g. a phone shop that also does repairs). Do NOT force a tenant to be
  one or the other. Services support an OPTIONAL manual cost (so service margin is possible) but it is not
  required. Status: DOCUMENTED, build DEFERRED (do not build yet, per "just document these first").

### H3. Richer taxes: on purchase, on sale, and yearly profit
- **Ask:** "let them input the different taxes both on purchase, on sale, and at yearly calculated profit."
- **Current:** SALE tax = done (tax classes per category/product, per-line tax, VAT report). PURCHASE tax =
  partial (`po_lines.tax_rate` is captured and feeds the VAT report input side, but there is no first-class
  entry/flow). PROFIT / income (yearly) tax = NOT implemented.
- **Plan:** (a) make purchase/input tax first-class (choose a tax at intake/GRN; track input VAT; net VAT
  payable = output − input). (b) add a yearly/period income-tax module: a configurable rate applied to net
  profit, shown in Financial/Reports as an estimate. (c) optional: multiple/compound taxes per line if
  local levies need it. Keep the NET-revenue invariant: tax is never counted as revenue.

---

## Sequencing

1. Finish **Phase 10** (production polish) first.
2. Then work this backlog. Suggested order: A1 (quick), C1-C4 (copy), B2/B3 (inventory + export UX),
   D1/D2 (sales attribution), F1/F2 (expenses), E1/E2 (mobile intake), B1 (design system doc), then the
   G brainstorm.
