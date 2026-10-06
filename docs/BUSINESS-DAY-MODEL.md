# Business-Day Model - Dependency Analysis & Enterprise Direction

**Status:** ✅ Approved 2026-07-15 - folded into Phase 8 (see Sec. 8). SRS: FR-RECON-10/11, FR-CASH-01..05.
**Author:** Engineering
**Date:** 2026-07-15
**Related:** `docs/ROADMAP.md` (Phase 0 reconciliation, Phase 8 cash-up), `docs/SRS-ENTERPRISE.md` (FR-RECON)

---

## 1. Purpose

This note answers two questions:

1. **What in the system depends on the business-day open/close feature?**
2. **Can that model be changed later - and should it, for enterprise tenants?**

It exists because the daily open/close flow is an SMB-shaped mental model, and we need a
decision on the enterprise operating model **before Phase 8 (cash-up)** is built on top of it.

---

## 2. The current model

BIZLQ tracks a per-tenant **business day** with an explicit lifecycle:

```
Open the day  →  record sales / movements  →  count closing stock  →  Close the day
```

One record per tenant per calendar date (`business_days` table), status `open` → `closed`.
This mirrors how a single owner-operated shop runs: open in the morning, cash up and do a
full physical count at night. For an SMB tenant it is correct and reassuring.

The lifecycle itself lives in one place: [`src/Models/BusinessDayModel.php`](../src/Models/BusinessDayModel.php)
(~75 lines) - `today()`, `isOpen()`, `isClosed()`, `openDay()`, `closeDay()`, `unclosedPriorDays()`.

---

## 3. Dependency analysis

The coupling is **small, centralized, and logical (status checks) - not structural.**
No table has a foreign key to `business_days`; sales and stock movements are dated by
`sale_date` / movement date, never linked to a day row. The dependency is a handful of `if`
guards funnelling through `BusinessDayModel`.

### 3.1 Hard dependencies (block an action)

| Where | Rule | Reason |
|---|---|---|
| [`public/sales.php:35`](../public/sales.php#L35), [`:91`](../public/sales.php#L91) | Cannot **record a sale** unless the day is open | A sale must land inside an open, un-reconciled day |
| [`src/Models/SaleModel.php:318`](../src/Models/SaleModel.php#L318) | Cannot **void** a sale once the day is **closed** | Closing already reconciled stock to the physical count; adding stock back would over-count (FR-RECON-03) |
| [`src/Models/ReturnModel.php:64`](../src/Models/ReturnModel.php#L64) | A **return** requires an open day | Returns post to the current open day (same reconciliation reason) |
| [`public/closing_stock.php:112`](../public/closing_stock.php#L112) | Can only **close** a day that is open | - |

### 3.2 Soft dependencies (cosmetic only)

- [`src/Views/view_helper.php`](../src/Views/view_helper.php) and [`src/Views/layouts/main.php`](../src/Views/layouts/main.php)
  - dashboard banner, nav "Close Day" button, and notifications merely **display** day state.

### 3.3 Independent of the day entirely

Expenses, inventory adjustments, cycle counts, purchasing (PO / receive), transfers,
customers, invoices, tax, batches, and all reporting. **Reports filter by date, not by day
status.** Confirmed by grepping every page - only `sales.php` and `closing_stock.php`
reference the day gate.

### 3.4 Where the real weight is

The open/close **flag** is cheap. The substance is the **reconciliation math at close**
(`closing_stock.php`: expected-vs-counted, posting variance adjustments). That logic - not
the flag - is what the guards protect, and it is the valuable part of Phase 0.

---

## 4. Why it does not fit enterprise

The daily *blocking* open/close is a corner-shop model. Enterprise reality:

- **24/7 / continuous operations** - supermarkets and e-commerce never "close." A gate that
  refuses a sale because "the day isn't open" is a non-starter at a real till.
- **Multiple registers / cashiers** - enterprises reconcile per **drawer / shift**, not one
  global daily count.
- **Multiple locations** - each site has its own hours; a single tenant-wide day is wrong
  (already tracked as deferred **FR-RECON-07**).
- **Perpetual inventory** - accuracy is maintained by **rotating cycle counts**, not a full
  daily physical count. Daily full counts are a small-shop practice.

**Conclusion:** the *blocking daily open/close* is SMB-shaped and would not be accepted by the
enterprise businesses we are targeting.

---

## 5. But the boundary underneath is legitimate

What the day-close really provides is a **reconciliation boundary**. Enterprises have those -
in three different forms, none of which block live operation:

1. **Cycle counts** for stock accuracy - *already built* (Phase 0).
2. **Shift / drawer cash-up** at the register - this is **Phase 8**.
3. **Accounting period lock** (month-end) - freezes *backdated edits* to a closed period, but
   **never blocks new sales**.

Crucially, the **append-only ledger already supports continuous operation** (on-hand ==
Σ movements, no daily rebuild). The daily open/close is a *policy layer on top* - the only
thing standing between us and a perpetual model, isolated to the ~4 guards in Sec. 3.1.

---

## 6. Recommendation - a tier-gated operating model

Because tier is orthogonal and additive (INV-1), nothing is ripped out. Enterprise gets a
**different operating mode**:

| | **SMB (unchanged)** | **Enterprise (new mode)** |
|---|---|---|
| Operation | Daily open → close | **Continuous** - sales never gated |
| Stock accuracy | Closing-stock count at day-end | **Cycle counts** (rotating) |
| Cash control | Implicit in day-close | **Per-shift / per-drawer cash-up** (Phase 8) |
| Backdating guard | Closed-day void guard | **Period lock** (month-end) - freezes a past period against backdated mutation, at month granularity instead of daily |
| Multi-location | Single implicit day | Per-location days / periods (FR-RECON-07) |

The **period lock** is the enterprise analog of "closing a day": same job as today's closed-day
void guard, just at period granularity and without blocking new sales.

**Why this is modest:** the guards are already centralized (`BusinessDayModel` + ~4 call
sites), and the ledger already supports continuous operation. This is a policy/gating change,
not a data-model rewrite.

---

## 7. Timing - this blocks Phase 8

**Phase 8 (Cash-up & variance approval) is *about* reconciliation-at-close.** If the enterprise
reconciliation unit should be **shift / drawer** rather than **whole-tenant-day**, that must be
decided **before** Phase 8 is built - otherwise cash-up gets built against a model we then
change.

---

## 8. Open decision

> **Do we redefine the enterprise reconciliation model (continuous ops + shift cash-up +
> period lock) as part of Phase 8, or ship Phase 8 on the current daily model and revisit
> later?**

**Engineering recommendation:** the former. Fold the enterprise operating model into Phase 8
and record it in the SRS (new/normative FR-RECON items) before implementation.

### Follow-up work - **approved, in Phase 8**

- [x] Write the enterprise operating model into `docs/SRS-ENTERPRISE.md` (FR-RECON-10/11, FR-CASH-01..05).
- [ ] Enterprise "continuous mode": make the sale/return day-gate a no-op for enterprise tenants
      (sales never blocked), keeping SMB behaviour byte-identical - via a `ReconPolicy` layer.
- [ ] Cash-up reconciliation unit (business date/location/shift), Phase 8.
- [ ] Period-lock concept (freeze backdated mutation ≤ a lock date) replacing the closed-day void
      guard for enterprise.
- [ ] Sequence per-location days / periods (FR-RECON-07) alongside - **still deferred** (needs
      per-location sales, FR-LOC-04); Phase 8 cash-up is tenant-date scoped until then.

---

*Decision recorded 2026-07-15. SMB behaviour is not changed by anything here (INV-1 / NFR-COMPAT-01).*
