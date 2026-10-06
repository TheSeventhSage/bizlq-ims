# BIZLQ / IMS - Engineering Roadmap (Fixes-First → Enterprise)

**One system, two tiers.** BIZLQ runs a single multi-tenant codebase that serves both
**SMB** and **Enterprise** businesses. `tier` (SMB/Enterprise - the *shape* of the business)
and `plan` (free/trial/pro - the *billing* state) are **independent axes**. This roadmap
sequences (A) the foundation fixes that must land **before** any enterprise work, then
(B) the enterprise build in strict dependency order.

Every `FR-*` / `NFR-*` reference is specified in **[SRS-ENTERPRISE.md](SRS-ENTERPRISE.md)**.

---

## Status (2026-10-05)

| Phase | Status |
|---|---|
| 0 Foundation fixes | Done (CI and integer-kobo money added 2026-10-06) |
| 1 Tier and wizard | Done |
| 2 RBAC | Done except 2FA, email login, per-location permissions |
| 3 Purchasing | Done |
| 4 Multi-location | Mostly done: in-transit transfers, per-location sales/adjustments/counts/cash-up; opening/closing tenant-wide; no per-location permissions |
| 5 Customers and invoicing | Done (PDF via browser print) |
| 6 Returns and tax | Done |
| 7 Units, batches, barcodes | Done |
| 8 Cash-up | Done (tenant-wide scope) |
| 9 Analytics and platform | Mostly done: no forecasting; API read-only, no rate limit |
| 10 Polish | Mostly done: CSP nonce refactor and error tracking pending |

Detail: [PROJECT-SCOPE.md](PROJECT-SCOPE.md) and SRS Appendix B.

---

## Governing invariants (do not violate in any phase)

- **INV-1 - Additive & non-blocking.** Every enterprise column is nullable/defaulted; every
  enterprise table is optional. An SMB row is fully valid with none of them. *The absence of
  an enterprise feature must never block or complicate the SMB experience.*
- **INV-2 - Smooth reconciliation.** SMB→Enterprise is **progressive enrichment + a
  non-destructive backfill**, committed atomically with a pre-commit snapshot. Downgrade
  **hides, never deletes**, so re-upgrade is instant.
- **INV-3 - Controlled tier writes.** `tier='enterprise'` is written **only** by the upgrade
  wizard's atomic commit. `enterprise_eligible` is unlocked either by self-serve qualification
  or by a super-admin grant (negotiated deals) - the grant *unlocks the wizard*, it does not
  flip the tier. (Mirrors the existing two-writer rule for `plan='pro'`.)

---

## Phase 0 - Foundation fixes (BLOCKING - do before any enterprise work)

**Why first:** every enterprise layer (multi-location, batches, cash-up, forecasting,
invoicing) builds on the core stock and reconciliation numbers. If those are wrong, racy, or
imprecise, every layer above inherits the error. Lock the base.

### 0.1 Reconciliation integrity - *see Appendix A for the systemic analysis*
| Fix | Gap (App. A) | Requirement |
|---|---|---|
| Opening sets `inventory.quantity` | #1 | FR-RECON-01 |
| `expected = opening − sold + net adjustments` | #2 | FR-RECON-02 |
| Block/route void after close | #3 | FR-RECON-03 |
| Backdated-sale guard | #4 | FR-RECON-04 |
| Concurrency: `SELECT … FOR UPDATE` + delta close | #5 | FR-RECON-05 |
| Unclosed-day discipline nudge | #6 | FR-RECON-06 |
| Append-only ledger (reversing entries, never DELETE) | - | FR-RECON-08 |
| Daily full-count optional; cycle counts post adjustments | - | FR-RECON-09 |

> Detailed, ordered execution plan for this sub-phase: **[PHASE-0-INTEGRITY.md](PHASE-0-INTEGRITY.md)**.

### 0.2 Safety net (prerequisites for a large build)
- **Automated tests + CI** - models (tenant scoping, sale/void math, webhook idempotency,
  plan/trial logic) + happy-path e2e; run on every push. *Lock current behaviour before change.*
- **Migration runner** - a `schema_migrations` tracker so the many enterprise migrations are
  ordered, idempotent, and rollback-able.
- **Money as integer minor units (kobo)** end-to-end - do this **before** invoicing, tax, and
  multi-currency compound the existing float math.

**Exit criteria:** green CI · reconciliation report balances on a seeded day · migrations
idempotent · no float arithmetic in `SaleModel`/`FinancialModel`.

---

## Phase 1 - Tier foundation & upgrade wizard  → FR-TIER, FR-UPG
The axis and engine everything else plugs into.
- `tenants.tier` (`smb`|`enterprise`), `tenants.enterprise_eligible`, `upgrade_sessions`,
  `tier_snapshots` (for hide-don't-delete).
- Feature-flag layer keyed on tier: `Tier::isEnterprise()`, `Tier::feature('locations')`.
- **Self-serve upgrade wizard** (Stage 0 eligibility → Stage 1 org scaffolding → Stage 2
  catalog enrichment with **category→product inheritance** → Stage 3 preview + atomic commit +
  backfill). Non-blocking and resumable; SMB keeps operating until commit.
- Super-admin grant of `enterprise_eligible` (negotiated deals).
- Downgrade = snapshot + hide.

## Phase 2 - Identity, users & RBAC  → FR-RBAC, NFR-SEC
Prerequisite for approvals, `created_by` audit, and per-location permissions.
- Multi-user per tenant; **email login**, password reset, 2FA.
- Roles & permissions (owner/manager/cashier/accountant + custom); enforced checks.
- **Reconciliation:** the existing single `tenant_admin` becomes **Owner** with full perms.

## Phase 3 - Purchasing & suppliers  → FR-PUR
Biggest product gap; feeds cost lots for accurate COGS.
- Supplier master, purchase orders, goods-received (GRN) → **typed** stock-in with cost lots
  and landed cost.
- **Reconciliation:** historical untyped restock adjustments → attributed to **Legacy Supplier**.

## Phase 4 - Multi-location & transfers  → FR-LOC
Depends on RBAC (per-location perms) and Phase 0 (per-location ledger correctness).
- Locations, per-location inventory (`stock_by_location`), transfers with in-transit state.
- **Reconciliation:** all existing inventory assigned to **Main Location**; quantities preserved.

## Phase 5 - Customers, receivables & invoicing  → FR-CUST
- Customers, credit sales, outstanding balances, invoices/receipts (PDF + email).

## Phase 6 - Returns, tax & discounts  → FR-RET, FR-TAX
- Returns/refunds distinct from same-day void (restock + ledger reversal).
- VAT/tax classes per product/category; line discounts.

## Phase 7 - Units, batches & barcodes  → FR-UOM, FR-BATCH, FR-SKU
- UoM conversions (carton↔piece); batch + expiry tracking; SKU/barcode + scan.

## Phase 8 - Cash-up & variance approval  → FR-CASH, FR-RECON-10/11
Depends on RBAC (sign-off) and Phase 0 (trustworthy numbers).
- **Enterprise operating model** (decided 2026-07-15, see `docs/BUSINESS-DAY-MODEL.md`): Enterprise
  tenants may run **continuous mode** (sales never gated by an open day) with a **period lock**
  replacing the daily closed-day guard. SMB keeps daily open/close, byte-identical.
- Cash-up (expected cash = cash sales + cash receipts − cash refunds vs counted drawer, variance).
- Variance-approval workflow (manager `cash.approve` sign-off + audit) for large discrepancies.

## Phase 9 - Analytics, forecasting & platform  → FR-ANALYTICS, FR-AUDIT, FR-NOTIF, FR-API
- Reorder suggestions / auto-draft POs; demand forecasting; VAT + accounting export.
- Tenant-side audit log; notifications (low-stock, trial-ending, receipts) via async mail
  queue; public API.

## Phase 10 - Production polish  → NFR-*
- Tailwind **build** (replace Play CDN); CSP **nonce** refactor (drop `unsafe-inline`);
  self-host Chart.js.
- Async email + a scheduled `Paystack::verify` reconciliation sweep for missed webhooks;
  handle `charge.failed`; renewal reminders.
- Observability (structured logs, error tracking, health check); backups/DR.

---

## Dependency graph (why the order is what it is)

```
Phase 0 (fixes) ──┬─→ Phase 1 (tier + wizard) ──┬─→ Phase 3 (purchasing)
                  │                              ├─→ Phase 4 (multi-location) ← needs Phase 2
                  └─→ Phase 2 (RBAC) ────────────┤
                                                 ├─→ Phase 5 (customers/invoices)
                                                 ├─→ Phase 6 (returns/tax)
                                                 ├─→ Phase 7 (units/batches/barcodes)
                                                 └─→ Phase 8 (cash-up) ← needs Phase 2
Phases 3–8 ──→ Phase 9 (analytics/platform) ──→ Phase 10 (polish)
```

---

## Appendix A - Systemic model: the business-day → sales → stock lifecycle

> **Historical.** This describes the flow and the six gaps as they were before Phase 0.1. All six are fixed (FR-RECON-01..06); the current model is in [BUSINESS-DAY-MODEL.md](BUSINESS-DAY-MODEL.md).

### How it currently flows

```
   OPEN DAY   opening_stock.php?gate=1
   ────────    • records opening_stock_records (prefilled from yesterday's closing
                 physical, else current inventory.quantity)
               • if opening ≠ suggestion: log 'opening' movement + reconcile YESTERDAY's close
               • BusinessDayModel::openDay() → status open
                        │  (sales allowed only while open)
                        ▼
   SELL       sales.php → SaleModel::create()
   ────        • inventory.quantity -= qty
               • log 'sale' movement (−qty, ref=sale_id)
               • financial_ledger: revenue + cogs rows
               void(): restores stock, 'void' movement, deletes ledger rows (same-day only)
                        │
                        ▼
   CLOSE DAY  closing_stock.php?gate=1
   ─────────   • expected = opening_recorded − sold_today
               • enter physical count; variance = physical − expected
               • log 'closing' movement
               • inventory.quantity := physical   (Phase-2 sync fix)
               • BusinessDayModel::closeDay() → status closed
```

The **single source of truth for on-hand stock is `inventory.quantity`**, mutated only by
three writers - sales (deduct), manual adjustments (`InventoryModel::adjust`), and the closing
sync. `stock_movements` is the append-only audit ledger behind it.

### Integrity gaps (correctness issues in the *couplings*)

1. **Opening does not set `inventory.quantity`.** An operator override at open (counts 8 when
   the system suggested 10) logs a movement and patches *yesterday's* close, but inventory
   still reads 10 all day; the chain only self-heals at close. **Fix (FR-RECON-01):** on open,
   set `inventory.quantity := opening physical count` in-transaction and log the delta.
2. **`expected_quantity` ignores mid-day adjustments.** Computed as `opening − sold_today`, so a
   legitimate `InventoryModel::adjust` shows up as unexplained variance. **Fix (FR-RECON-02):**
   `expected = opening − sold + net_adjustments_today`.
3. **Void after close causes drift.** `void()` is gated on `sale_date == today`, not day status;
   closing already set `inventory := physical`, so a post-close void over-counts. **Fix
   (FR-RECON-03):** block voids on a closed day, or route a post-close reversal through an
   adjustment that also amends the closing record.
4. **Backdated sales bypass a closed day.** A sale dated yesterday isn't reflected in yesterday's
   finalized reconciliation. **Fix (FR-RECON-04):** restrict `sale_date = today`, or require
   reopening the target day.
5. **No concurrency control.** `create` checks availability then deducts with no `SELECT … FOR
   UPDATE`; closing overwrites `inventory.quantity` wholesale. **Fix (FR-RECON-05):** row-lock in
   the transaction; make closing sync a **delta**, not an overwrite.
6. **No enforced daily discipline.** Nothing requires closing before opening the next day; gaps
   are silent. **Fix (FR-RECON-06):** dashboard nudge for unclosed prior days.
