# Phase 0.1 - Full Reconciliation Integrity (execution roadmap)

> **STATUS: COMPLETE (2026-07-07).** All steps S0–S7 implemented and verified - model-level
> scenario harness **16/16** (adds product-create initial stock and expense edit/delete
> append-only), an 8-way concurrent-sale race (5 units → exactly 5 sold, never negative), and an
> HTTP end-to-end (login → cycle-count POST → on-hand corrected). Product creation and expense
> edit/delete now also route through the append-only path. The close-day flow carries a
> confirmation spelling out that closing commits variance adjustments and is final for the day.
> Production tenant-1 data confirmed byte-for-byte unchanged. Test scripts live in
> `database/tests/`; re-runnable regression via `php database/tests/integrity_scenarios.php`.
>
> **Update 2026-10-05:** the repo is now under git, so the "not a git repo" blocker below no longer applies; CI is still not set up.
>
> **⚠ ONE ITEM REMAINS (not blocking correctness): automated CI/CD.** The integrity logic is
> fully fixed and green. What is *not* yet in place is a pipeline that runs
> `integrity_scenarios.php` automatically on every change. Today it is a **manual regression
> gate** - it must be run by hand after any edit to the stock/ledger models. This is a process
> gap, not a data-integrity gap. **Reminder:** stand up CI/CD (see Phase 0.2 / [ROADMAP.md](ROADMAP.md))
> so the gate can't be skipped. Blocked locally only because this deployment is not a git repo.

The **blocking** prerequisite before any enterprise work. Turns the system from a
"daily-full-count + overwrite" model into a **perpetual, append-only ledger** - the standard
inventory core. Requirements: FR-RECON-01..09 (see [SRS-ENTERPRISE.md](SRS-ENTERPRISE.md) Sec. 4.1).

## The one idea behind all of it

Today, stock truth is changed **three different ways**: sales deduct directly, adjustments
`UPDATE`, and closing **overwrites** the balance; voids/expense-deletes **remove** ledger rows.
That divergence is the root of every reconciliation gap.

**The fix is a single architectural rule:** *the balance changes only by a posted, immutable
movement - never a direct overwrite, never a delete.* On-hand must always equal `Σ movements`.
Every step below is an application of that rule.

```
        BEFORE                                AFTER (standard perpetual ledger)
  sale ─► UPDATE quantity            sale ─┐
  adjust ─► UPDATE quantity          adjust├─► postMovement(delta,type,ref,reason)
  close ─► OVERWRITE quantity        close ─┘     • row-lock inventory (FOR UPDATE)
  void  ─► DELETE ledger rows        void  ─► postReversal()   • balance += delta
                                                                • append immutable movement
        on-hand ≠ Σ movements               on-hand == Σ movements  (always)
```

---

## Step 0 - Safety net (GATE: do not touch logic until this is green)

- **S0.1** Verified `mysqldump` backup of `ims_db`; confirm it restores into a scratch DB.
- **S0.2** Migration runner (`schema_migrations` tracker) so each step's DDL is ordered &
  idempotent. *(Phase 0.2 item, pulled forward - the integrity work needs it.)*
- **S0.3** Characterization tests on a **scratch tenant** that capture *current* numbers for a full
  `open → sell → adjust → close → variance → void` cycle. These lock existing behaviour so we can
  prove each change is intentional. **Never run against tenant 1** (production data).
- **S0.4** Reconciliation probe: a query/report asserting `inventory.quantity == Σ stock_movements`
  per product. Run it before and after every step. (Expect current mismatches from historical
  overwrites/deletes - that's the baseline we stop growing.)

**Exit:** backup restorable · migration runner working · characterization tests green · probe runs.

---

## Step 1 - Append-only ledger + single write path  → FR-RECON-05, FR-RECON-08
Foundational; every later step depends on it.

- **S1.1** Add a canonical stock-mutation primitive (e.g. `InventoryModel::postMovement($productId,
  $delta, $type, $refType, $refId, $reason)`) that, **in one transaction**: `SELECT … FOR UPDATE`
  the inventory row → `quantity += delta` → append an **immutable** `stock_movements` row.
- **S1.2** Add a financial-ledger append primitive; a reversal is a **contra entry**, not a delete.
- **S1.3** Route existing writers through the primitive:
  - Sales deduct → `postMovement(-qty, 'sale', …)`.
  - `InventoryModel::adjust` → `postMovement(±delta, 'adjustment', …)`.
  - **Closing sync**: replace the overwrite at [StockModel.php:182](../src/Models/StockModel.php#L182)
    with `postMovement(physical − current, 'closing_adjustment', …)` - a **delta**, not `SET quantity = physical`.
  - **Void**: replace `DELETE FROM financial_ledger` at [SaleModel.php:171](../src/Models/SaleModel.php#L171)
    with reversing entries + `postMovement(+qty, 'void_reversal', …)`.
  - **Expense delete**: replace `DELETE FROM financial_ledger` at
    [FinancialModel.php:100](../src/Models/FinancialModel.php#L100) with a reversing entry.

**Exit:** no `DELETE` against `stock_movements`/`financial_ledger` anywhere · balance always
`== Σ movements` on the scratch tenant · characterization math still balances (values may shift
from overwrite→delta, which is the point - update the locked expectations deliberately).

---

## Step 2 - Opening posts the count as a delta  → FR-RECON-01
- **S2.1** On open, if opening physical ≠ system on-hand, call `postMovement(opening − current,
  'opening_count', …)` inside the open transaction. Stop retro-patching *yesterday's* close.

**Exit:** immediately after open, `inventory.quantity == opening physical` and a movement exists;
mid-day inventory reflects the real starting count, not the stale suggestion.

---

## Step 3 - Adjustment-aware expected  → FR-RECON-02
- **S3.1** Change the close computation to `expected = opening − sold_today + net_adjustments_today`
  (sum of `adjustment` movements for the day) in
  [StockModel](../src/Models/StockModel.php) and the reconciliation report.

**Exit:** a legitimate mid-day adjustment produces **zero** variance at close (was: false variance).

---

## Step 4 - Day-status guards  → FR-RECON-03, FR-RECON-04
- **S4.1** `SaleModel::void` checks **business-day status**, not just `sale_date == today`; a
  post-close reversal is refused or routed through an adjustment that also amends the closing record.
- **S4.2** New sales restricted to the open day (`sale_date = today`) unless the target day is
  explicitly reopened.

**Exit:** voiding a sale on a closed day is blocked/routed (no more double-count); a backdated sale
into a closed day is rejected or routed.

---

## Step 5 - Concurrency verification  → FR-RECON-05 (finalize)
- **S5.1** Confirm the sale-create path uses the locking primitive; add a concurrency test (two
  parallel sales of the last units; a sale landing mid-close) asserting no oversell / no lost update.

**Exit:** concurrent operations cannot drive `quantity` negative or lose a movement.

---

## Step 6 - Cycle counting + demote the daily full count  → FR-RECON-09
Largest item; the boundary between "integrity fix" and enterprise scale.

- **S6.1** Make the daily whole-catalog physical count **optional** (config/policy), so stock truth
  no longer depends on it.
- **S6.2** Add a **cycle-count** action: count a subset of products; each counted item posts an
  `adjustment` movement (via Step 1's primitive) for its delta - the standard drift-correction path.
- **S6.3** Keep open/close as the **trading session + cash-up** (feeds FR-CASH), decoupled from
  stock recounting.

**Exit:** a business can run for days on the perpetual ledger, correcting drift by cycle counts,
without a mandatory full recount; open/close still governs the session and cash-up.

---

## Step 7 - Daily-discipline nudge  → FR-RECON-06
- **S7.1** Dashboard surfaces unclosed prior business days (and, optionally, products overdue for a
  cycle count).

**Exit:** unclosed days are visible; no silent gaps.

---

## Data & migration considerations (non-destructive)

- **Forward-only.** Past overwrites/deletes cannot be recovered and are **not** retro-fixed
  (consistent with INV-2 / FR-UPG-12). We stop *creating* new divergence from Step 1 onward.
- **No balance rebuild.** Do **not** rebuild `inventory.quantity` from surviving movements -
  historical deletes make the ledger incomplete, so a rebuild would be *wrong*. Start clean going
  forward; the S0.4 probe reports current mismatch as a known, frozen baseline.
- **Tenant 1 is production.** Every step is validated on a scratch tenant first; tenant-1 data is
  confirmed untouched after each merge.

## Suggested order & sizing

`S0 (gate) → S1 (foundational, largest of core) → S2 → S3 → S4 → S5 → [S6 optional-but-recommended] → S7`

S1–S5 + S7 are the tight "make the numbers correct" set and can land quickly with tests. S6
(cycle counting) is larger and may be scheduled at the Phase-0/Phase-1 boundary, but the SRS
records it now so open/close is never mistaken for the source of truth.
