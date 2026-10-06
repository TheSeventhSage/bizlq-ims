# IMS - Recent Updates

> **Historical (2026-06-30).** Early change log for the first business-day work. Later changes (append-only ledger, migrations 009-023, Enterprise tier) supersede parts of it. For current status see [docs/PROJECT-SCOPE.md](docs/PROJECT-SCOPE.md).

This document summarizes the changes made to the Inventory Management System in the
business‑day lifecycle work, plus the bug fixes and UX improvements that followed.

> **Date:** 2026‑06‑30
> **Scope:** Business day lifecycle, opening/closing stock gating, variance reason
> capture, dashboard notifications, sidebar fix, product update bug fix.

---

## 1. Business Day Lifecycle

A business day must now be explicitly **opened** and **closed** from the dashboard.
Sales can only be recorded while a day is open. This drives stock reconciliation and
locks the books once a day is closed.

### Database - `database/migrations/002_business_days.sql`
A new migration (already applied to `ims_db`):

- **New table `business_days`** - one row per calendar date:
  | Column | Type | Notes |
  |---|---|---|
  | `id` | INT UNSIGNED PK | auto‑increment |
  | `date` | DATE | `UNIQUE` (one record per day) |
  | `status` | ENUM('open','closed') | default `open` |
  | `opened_at` | TIMESTAMP | set on open |
  | `closed_at` | TIMESTAMP NULL | set on close |

- **New columns on `closing_stock_records`** for variance explanations:
  - `edit_reason` VARCHAR(100) NULL
  - `edit_note` TEXT NULL

> ⚠️ This migration is **not idempotent** - the `ALTER TABLE` will error if re‑run,
> because the columns already exist. It has already been run once.

### New model - `src/Models/BusinessDayModel.php`
| Method | Purpose |
|---|---|
| `today()` | Fetch today's `business_days` row, or `null` |
| `isOpen()` | True if today exists and `status = 'open'` |
| `isClosed()` | True if today exists and `status = 'closed'` |
| `hasAnyToday()` | True if any record exists for today |
| `openDay()` | Insert/raise today's record to `open`, `opened_at = NOW()` |
| `closeDay()` | Set today's record to `closed`, `closed_at = NOW()` |

---

## 2. Stock Models - `src/Models/StockModel.php`

### `OpeningStockModel::saveBulk()`
Each entry can now carry `suggested_qty`, `reason`, and `custom_note`.
When the recorded opening qty **differs** from the pre‑filled suggested qty:

1. A `stock_movements` row is logged with notes formatted as `[REASON] custom message`.
2. **Yesterday's** closing record for that product (`record_date = DATE_SUB(date, INTERVAL 1 DAY)`)
   is reconciled: `physical_quantity` is updated, `variance` recalculated, and the reason +
   message appended to its `notes`.
3. If no closing record exists for yesterday, the reconciliation is skipped silently.

All operations run inside a transaction with rollback on failure.

### `ClosingStockModel::saveBulk()`
- When `physical_quantity` differs from `expected_quantity`, the selected `edit_reason`
  and `edit_note` are stored on the closing record.
- `getForDate()` now returns `edit_reason` and `edit_note` so the history view can render them.

---

## 3. Dashboard - `public/index.php`

### Business day status banner (top of page)
A full‑width banner above the KPI cards, reflecting today's state:

| State | Color | Message | CTA |
|---|---|---|---|
| No record | amber | "No business day is open for today." | **Open New Day** → `opening_stock.php?gate=1` |
| Open | green | "Business day is open - [date]" | **Close Day** → `closing_stock.php?gate=1` |
| Closed | slate/grey | "Business day is closed. Sales are locked." | none |

### Low‑stock notification (new)
A prominent banner (shown only when products are at/below reorder level) was added near
the top, splitting **out of stock** (qty ≤ 0, shown in red) from **low** (0 < qty ≤ reorder):

> ⚠ **N products need restocking** - *X out of stock · Y at or below reorder level*
> → **Review Inventory** (`inventory.php`)

The detailed low‑stock list remains at the bottom of the dashboard. Tracking itself is
driven by `InventoryModel::lowStockProducts()` and was verified to trigger correctly.

---

## 4. Opening Stock - `public/opening_stock.php`

Two modes, decided by the `?gate=1` query param:

- **Data entry (`?gate=1`)** - reached from the dashboard "Open New Day" button:
  - Each row pre‑fills from yesterday's closing `physical_quantity`, falling back to current
    inventory quantity when no closing record exists.
  - When an opening qty is changed from its pre‑filled value, JavaScript reveals an inline
    **reason `<select>`** (Unrecorded Sale · Spoilage / Damage · Internal Use · Counting Error)
    and a **required explanation `<textarea>`**.
  - On submit: saves opening records, calls `BusinessDayModel::openDay()`, and redirects to
    the dashboard with *"Business day opened successfully."*
- **Read‑only history (no gate)** - reached from the sidebar. Date picker + saved records,
  no editable inputs.

---

## 5. Closing Stock - `public/closing_stock.php`

- **Data entry (`?gate=1`)** - reached from the dashboard "Close Day" button. Requires
  today's business day to be **open** (otherwise redirects to the dashboard).
  - Live variance calculation as before.
  - When a physical count differs from the expected value, JavaScript reveals the same inline
    **reason `<select>`** + **required explanation `<textarea>`**.
  - On submit: saves closing records (including `edit_reason` / `edit_note`), calls
    `BusinessDayModel::closeDay()`, redirects to the dashboard with *"Business day closed successfully."*
- **Read‑only history (no gate)** - date picker + saved records. Any record with an
  `edit_reason` shows a labelled **amber badge** with the custom note beneath it.

---

## 6. Sales - `public/sales.php`

- `$dayOpen = BusinessDayModel::isOpen();` is evaluated right after auth.
- Recording a sale (`action=new` and the `create_sale` POST) is blocked when no day is open,
  with the flash: *"No active business day. Open the day from the dashboard before recording sales."*
- On the sales list, when the day is not open the **"+ New Sale"** button is replaced by a
  disabled grey **"Day Not Open"** button with an explanatory tooltip.

---

## 7. Sidebar - `src/Views/layouts/main.php`

**Fix:** the sidebar used Tailwind `@apply` rules inside a plain `<style>` block, which the
Tailwind **Play CDN** does not process - so the links had no layout or color and the active
state never showed.

- Removed the dead `@apply` rules.
- Applied the Tailwind utilities **directly** to each link, computing active vs. inactive
  state in PHP (active = `bg-blue-600 text-white`).
- "Opening Stock" / "Closing Stock" link to their pages **without** the gate param, so the
  sidebar opens the read‑only history views; data entry is triggered only via the dashboard.

---

## 8. Products - `public/products.php` & `src/Models/ProductModel.php`

### Update bug (fixed)
The edit form emitted a hidden `action` of **`edit`**, but the POST handler only matched
`create` / `update`. Result: clicking **Update** matched no branch, wrote nothing, and just
re‑rendered the form ("nothing happened").

- The hidden field now emits `update` for edits / `create` for new products.
- `$id` now falls back to `$_POST['id']` so an update can never silently target id `0`.
- Verified with a live DB round‑trip (price changed and restored).

### Quantity guidance note (new)
Product **quantity is not editable on the product form** by design - stock lives in the
`inventory` table and is ledger‑driven (changed only via recorded `stock_movements`:
sales, opening/closing counts, and inventory adjustments). "Initial Quantity" is a one‑time
seed shown only when *creating* a product.

The edit form now shows an info box explaining this and linking to:
- the **Inventory** page (to make a proper, audited adjustment), and
- the product's **stock movement history** (`inventory.php?movements=<id>`).

---

## 9. Form audit (no further bugs)

The product update bug prompted an audit of every create/update/delete form:

| Page | Status |
|---|---|
| products.php | Fixed |
| categories.php | Correct (explicit create/update/delete branches) |
| expenses.php | Correct (`in_array($postAction, ['create','update'])`) |
| sales.php | Correct (`create_sale` / `void`) |

---

## 10. Verification notes

- All changed PHP files pass `php -l` (syntax check).
- `renderView()` is declared **only** in `src/Views/view_helper.php` (guarded by
  `function_exists`); a stray redeclaration in `public/inventory.php` that would have caused a
  fatal "Cannot redeclare" error on the stock‑movements view was removed.
- `BusinessDayModel` open/close lifecycle, product update, and low‑stock detection were each
  tested against the live `ims_db` database.

---

## Quick reference - daily flow

1. **Dashboard** → amber banner → **Open New Day** → record opening stock (explain any changes) → day opens.
2. Record **Sales** throughout the day (allowed only while the day is open).
3. **Dashboard** → green banner → **Close Day** → record closing counts (explain any variances) → day closes, sales lock.
4. Use the sidebar **Opening/Closing Stock** links any time to review read‑only history.
5. Watch the dashboard **low‑stock notification**; restock via the **Inventory** page (which records an audited adjustment).
