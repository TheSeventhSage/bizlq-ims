# Software Requirements Specification - BIZLQ / IMS (Enterprise)

**Version:** 1.1 · **Status:** Largely implemented (2026-10-05); see Appendix B for per-requirement status · **Supersedes/extends:** the shipped SMB
baseline (see [README](../README.md)) and the in-code `FR-*`/`NFR-*` requirements.
**Companion:** build order and phasing in **[ROADMAP.md](ROADMAP.md)**.

---

## 1. Introduction

### 1.1 Purpose
Specify the requirements for turning BIZLQ/IMS from a shipped **SMB** inventory system into a
single codebase that also serves **Enterprise** businesses, plus the **SMB→Enterprise upgrade**.
This SRS is the authoritative source for the `FR-*`/`NFR-*` identifiers referenced throughout
the code and roadmap.

### 1.2 Scope
- **In scope:** the enterprise capability superset (RBAC, purchasing, multi-location,
  customers/invoicing, returns, tax, batches/units/barcodes, cash-up, analytics/forecasting,
  audit/notifications/API), the **tier model**, the **upgrade wizard**, the **reconciliation
  integrity fixes** that the enterprise layers depend on, and the enterprise non-functional bar
  (RBAC enforcement, SSO/2FA, reliability/DR).
- **Baseline (already shipped, in scope only where extended):** products, categories, inventory,
  opening/closing stock, sales+void, expenses, financials, reports, multi-tenancy, plan gating,
  Paystack billing, super-admin console, registration + email verification + trial paywall.
- **Out of scope (this version):** native mobile apps, marketplace/e-commerce storefront,
  manufacturing/BOM, payroll.

### 1.3 Definitions & acronyms
| Term | Meaning |
|---|---|
| **Tenant** | An isolated business account; every row is scoped by `tenant_id`. |
| **Tier** | The *shape* of a tenant's system: `smb` or `enterprise`. Independent of plan. |
| **Plan** | The *billing* state: `free` / trial / `pro` / `enterprise` (paid ladder, `enterprise` implies `pro`; migration 012). Independent of tier. |
| **`enterprise_eligible`** | Flag unlocking the upgrade wizard (self-serve or admin-granted). |
| **RBAC** | Role-Based Access Control (users × roles × permissions). |
| **UoM** | Unit of Measure (e.g. carton ↔ piece). |
| **COGS** | Cost of Goods Sold. |
| **PO / GRN** | Purchase Order / Goods-Received Note. |
| **Cash-up** | End-of-day reconciliation of expected vs counted cash. |
| **Cost lot** | A received quantity at a specific unit cost, for accurate COGS. |
| **Backfill** | Non-destructive mapping of SMB data into enterprise structures at upgrade. |

### 1.4 References
README.md · ROADMAP.md · in-code requirement comments (`FR-PAY`, `FR-SA`, `FR-TEN`, `FR-PLAN`,
`FR-SYNC`, `NFR-SEC`, `NFR-PERF`).

### 1.5 Requirement ID convention
`FR-<MODULE>-<NN>` (functional) / `NFR-<QUALITY>-<NN>` (non-functional). Existing modules
(`PAY`, `SA`, `TEN`, `PLAN`, `SYNC`) are retained. New modules introduced here: `TIER`, `UPG`,
`RECON`, `RBAC`, `PUR`, `LOC`, `CUST`, `RET`, `TAX`, `UOM`, `BATCH`, `SKU`, `CASH`, `ANALYTICS`,
`AUDIT`, `NOTIF`, `API`. Each requirement is a single testable statement.

---

## 2. Overall description

### 2.1 Product perspective
A **single multi-tenant PHP/MariaDB codebase**. Enterprise capability is delivered by an
**additive schema** (nullable columns, optional tables) gated by a **feature-flag layer keyed on
`tier`**. There is no separate enterprise fork, build, or database.

### 2.2 The tier model
| | **SMB** (default) | **Enterprise** |
|---|---|---|
| Locations | One implicit warehouse | Many + transfers |
| Users | Single `tenant_admin` | Multi-user + RBAC |
| Restocking | Untyped adjustment | Suppliers, POs, GRN, cost lots |
| Customers | Anonymous/cash | Customers, credit, invoices |
| Tax | None (qty × price) | VAT classes, discounts |
| Stock granularity | Product | Product + UoM + batch/expiry |
| Close | Stock variance | + cash-up + variance approval |
| Governance | - | Audit log, notifications, API |

### 2.3 Governing invariants (normative)
- **INV-1 - Additive & non-blocking.** No enterprise artifact may be required for an SMB tenant
  to function. An SMB row must be valid with all enterprise columns null/default.
- **INV-2 - Smooth reconciliation.** Upgrade is progressive enrichment + a non-destructive,
  atomic, snapshotted backfill. Downgrade hides (never deletes) enterprise data.
- **INV-3 - Controlled tier writes.** `tier='enterprise'` is written only by the wizard commit;
  `enterprise_eligible` is set by self-serve qualification or super-admin grant.

### 2.4 Tier vs Plan (orthogonal axes)
`tier ∈ {smb, enterprise}` × `plan ∈ {free, pro, enterprise}` (+ trial window). A tenant may be
Enterprise-in-trial, or a lapsed Enterprise (plan expired) that keeps its Enterprise *shape*.
Billing entitlement continues to be governed by `Plan::hasAccess()`; capability shape by `Tier`.

### 2.5 User classes
| Class | Description | Session domain |
|---|---|---|
| **Owner** | Full tenant control; the upgraded `tenant_admin`. | `IMS_SESSION` |
| **Manager** | Operations + approvals (variance, returns). | `IMS_SESSION` |
| **Cashier** | Sales, opening/closing counts. | `IMS_SESSION` |
| **Accountant** | Financials, invoices, exports (read-mostly). | `IMS_SESSION` |
| **Custom role** | Tenant-defined permission set. | `IMS_SESSION` |
| **Super Admin** | Platform operator (grants eligibility, overrides). | `IMS_SUPERADMIN_SESSION` |
| **Visitor** | Unauthenticated (register/login/verify only). | - |

### 2.6 Operating environment
PHP 8.1+ (local dev runs 8.3), MySQL 5.7+ / MariaDB 10.3+, Apache (nginx supported); PHPMailer/SMTP; Paystack. Runs today on XAMPP
(`http://localhost/ims/public`); production over HTTPS with HSTS.

### 2.7 Design & implementation constraints
- Tenant scoping (`tenant_id`) on **every** query, including all new tables.
- `plan='pro'` writers remain exactly two (webhook + super-admin override); `tier='enterprise'`
  writer is exactly one (wizard commit).
- Transactions for any multi-table write; `renderView` guarded by `function_exists`.
- Secrets via config/env only; `config/config.php` gitignored.

### 2.8 Assumptions & dependencies
Phase 0 fixes (Sec. 4.1) and the migration runner land before enterprise modules; money is stored
as integer minor units before invoicing/tax; RBAC (Sec. 4.2) lands before modules that need
approvals or per-location permissions.

---

## 3. Tier & upgrade requirements

### 3.1 Tier state & eligibility - FR-TIER
- **FR-TIER-01** `tenants.tier` ∈ {`smb`,`enterprise`}, default `smb`; every tenant has exactly one.
- **FR-TIER-02** `tenants.enterprise_eligible` (bool, default per self-serve policy) gates access
  to the upgrade wizard; it does **not** change tier.
- **FR-TIER-03** A super admin MAY set `enterprise_eligible=1` for a tenant (negotiated deals);
  the action is audited (FR-AUDIT). This never writes `tier`.
- **FR-TIER-04** `tier='enterprise'` is written **only** by a successful wizard commit (FR-UPG-08).
- **FR-TIER-05** `Tier::isEnterprise()` and `Tier::feature(<key>)` gate every enterprise code path
  and UI element; when false, the enterprise path is inert (INV-1).
- **FR-TIER-06** First-entry classification: registration MAY set the initial tier; a tenant may
  start as SMB and upgrade, or (if eligible) begin Enterprise onboarding directly.

### 3.2 Upgrade wizard - FR-UPG
- **FR-UPG-01** The wizard is available only when `enterprise_eligible=1` and the plan permits it.
- **FR-UPG-02** The wizard is **resumable**: progress persists in `upgrade_sessions`; the tenant
  keeps operating as SMB throughout (non-blocking, INV-1/INV-2).
- **FR-UPG-03 - Stage 1 (Org scaffolding).** Collect/create org-level structures that per-product
  data will reference: locations, roles & users, tax configuration, supplier master, company
  legal/tax-ID details. No product data may be enriched before its dependencies exist.
- **FR-UPG-04 - Stage 2 (Catalog enrichment).** Pull up the complete product catalog grouped by
  category with per-product drill-down. Enterprise attributes (tax class, default supplier,
  location assignment, UoM, batch-tracking flag) are set **once per category** and **inherited**
  by all products in it; individual products may **override**.
- **FR-UPG-05** Enrichment MUST support bulk category-level apply and per-product exceptions
  without requiring every product to be edited individually.
- **FR-UPG-06 - Stage 3 (Preview).** Before commit, present a dry-run summary of everything that
  will be created/changed (e.g. "1 location, 3 suppliers, 812 products tax-classified").
- **FR-UPG-07** The tenant explicitly confirms the preview to proceed.
- **FR-UPG-08 - Commit.** On confirmation, in a single transaction: snapshot current state
  (`tier_snapshots`), run the backfill (Sec. 3.3), set `tier='enterprise'`, activate features. On any
  error, roll back entirely (tenant remains SMB, unchanged).

### 3.3 Reconciliation / backfill rules - FR-UPG (data mapping)
- **FR-UPG-09** All existing `inventory` rows are assigned to the designated **Main Location**;
  quantities preserved exactly.
- **FR-UPG-10** The existing single `tenant_admin` becomes **Owner** with the full permission set;
  no access is lost.
- **FR-UPG-11** Historical untyped restock adjustments are attributed to a system-created
  **Legacy Supplier** so past stock movements still reconcile; only future stock-in requires POs.
- **FR-UPG-12** Tax, batches, and UoM apply **going forward**; historical sales/records remain
  exactly as recorded (no retroactive rewrite).
- **FR-UPG-13** The tenant audit log begins at commit; prior state is untouched.

### 3.4 Downgrade - FR-TIER
- **FR-TIER-07** Downgrade (Enterprise→SMB) is non-destructive: enterprise data is retained and
  **hidden** (via the snapshot/flags), not deleted; re-upgrade restores it without re-entry.
- **FR-TIER-08** After downgrade the tenant presents as SMB (single implicit location = Main
  Location; single-user view of the Owner); INV-1 holds.

---

## 4. Functional requirements - enterprise modules

### 4.1 Core reconciliation integrity - FR-RECON *(Phase 0, prerequisite)*
- **FR-RECON-01** Opening a business day sets `inventory.quantity := opening physical count`
  within the open transaction and logs the delta as a movement.
- **FR-RECON-02** Closing `expected = opening_recorded − sold_today + net_adjustments_today`
  (mid-day adjustments no longer register as variance).
- **FR-RECON-03** A sale MUST NOT be voidable once its business day is closed; post-close
  reversals go through an adjustment that also amends the closing record.
- **FR-RECON-04** Sales are restricted to the current open day (`sale_date = today`) unless the
  target day is explicitly reopened/adjusted.
- **FR-RECON-05** Stock deduction and the closing sync are concurrency-safe: inventory rows are
  row-locked (`SELECT … FOR UPDATE`) in-transaction and the closing sync is applied as a **delta**,
  not a wholesale overwrite.
- **FR-RECON-06** The dashboard surfaces unclosed prior business days (daily-discipline nudge).
- **FR-RECON-07** *(Enterprise)* All reconciliation is **per-location** once multi-location is active.
- **FR-RECON-08** The stock and financial **ledgers are append-only**: on-hand balance changes only
  by a posted movement, never by a direct overwrite; corrections/voids/refunds are **reversing
  (contra) entries**, never `DELETE`. Replaces the current void/expense ledger deletes
  ([SaleModel::void](../src/Models/SaleModel.php), [FinancialModel](../src/Models/FinancialModel.php))
  and the closing balance overwrite ([StockModel](../src/Models/StockModel.php)).
- **FR-RECON-09** The daily **full physical count is optional**, not the mechanism of truth. Stock
  truth is the perpetual ledger; drift is corrected by **cycle counts** that post adjustment
  movements. The open/close *day* is retained as a **trading session + cash-up** (FR-CASH), not as
  a mandatory whole-catalog recount.
- **FR-RECON-10 (Enterprise operating mode)** A tenant has an `operating_mode`: **`daily`** (the SMB
  default - the existing open→trade→count→close lifecycle, sales gated on an open day) or
  **`continuous`** (Enterprise - operations never blocked by a day; a sale is always permitted).
  SMB tenants are always `daily`; only Enterprise may select `continuous`. Behaviour under `daily`
  is byte-identical to pre-Phase-8 (INV-1). See `docs/BUSINESS-DAY-MODEL.md`.
- **FR-RECON-11 (Period lock)** In `continuous` mode the closed-day void guard (FR-RECON-03) is
  generalised to a **period lock**: a tenant-level `period_lock_date` freezes all backdated
  mutation (voids, returns, adjustments dated ≤ the lock date) without blocking new trading. This is
  the Enterprise analog of “closing a day”, at period granularity. In `daily` mode the original
  closed-day guard is unchanged.

### 4.2 Identity, users & RBAC - FR-RBAC
- **FR-RBAC-01** A tenant MAY have multiple users, each with a unique email within the platform.
- **FR-RBAC-02** Authentication is by **email + password** *(as built: username + password; see Appendix B)*; password reset via emailed token.
- **FR-RBAC-03** Optional **2FA** (TOTP) per user; enforceable per role by tenant policy.
- **FR-RBAC-04** Roles = named permission sets. Built-ins: Owner, Manager, Cashier, Accountant;
  tenants MAY define custom roles (Enterprise).
- **FR-RBAC-05** Every privileged action is guarded by a permission check; denial yields 403 and
  is audited.
- **FR-RBAC-06** *(Enterprise)* Permissions MAY be scoped per location.
- **FR-RBAC-07** Owner is unique and non-deletable; at least one Owner must always exist.
- **FR-RBAC-08 (SMB compatibility)** For an SMB tenant, the single Owner sees no role UI; RBAC is
  transparent (INV-1).

### 4.3 Purchasing & suppliers - FR-PUR
- **FR-PUR-01** Supplier master records (name, contact, terms), tenant-scoped.
- **FR-PUR-02** Purchase Orders (draft → sent → partially/fully received → closed/cancelled).
- **FR-PUR-03** Goods-Received (GRN) increases stock as a **typed** stock-in movement referencing
  the PO and supplier.
- **FR-PUR-04** Each receipt records a **cost lot** (quantity × unit cost + allocated landed cost)
  used for COGS.
- **FR-PUR-05** COGS uses the configured lot method (FIFO default) rather than a static product cost.
- **FR-PUR-06** Stock-in is idempotent per GRN and cannot double-post.

### 4.4 Multi-location & transfers - FR-LOC
- **FR-LOC-01** Locations (warehouses/stores), tenant-scoped; every Enterprise tenant has ≥1
  (Main Location).
- **FR-LOC-02** Inventory is tracked **per location** (`stock_by_location`); the product-level
  total is the sum across locations.
- **FR-LOC-03** Stock transfers move quantity between locations with an **in-transit** state *(built: dispatch, receive, cancel, plus an immediate "move at once" path)* and a
  two-sided ledger (out at source, in at destination).
- **FR-LOC-04** Sales, opening/closing, and adjustments operate on a selected location.
- **FR-LOC-05 (SMB compatibility)** SMB tenants operate against the single implicit Main Location
  with no location selector shown (INV-1).

### 4.5 Customers, receivables & invoicing - FR-CUST
- **FR-CUST-01** Customer master records, tenant-scoped.
- **FR-CUST-02** Sales MAY be attributed to a customer; anonymous/cash sales remain supported.
- **FR-CUST-03** Credit sales create a receivable; customer balance = Σ unpaid invoices.
- **FR-CUST-04** Payments/part-payments against invoices update the balance and ledger.
- **FR-CUST-05** Invoices/receipts are generated as PDF and MAY be emailed.
- **FR-CUST-06** Aged-receivables reporting (current / 30 / 60 / 90+).

### 4.6 Returns & refunds - FR-RET
- **FR-RET-01** A return references an original sale line and is distinct from a same-day void.
- **FR-RET-02** A return restocks the returned quantity (typed `return` movement) at the correct
  location and reverses revenue/COGS in the ledger.
- **FR-RET-03** Refund method (cash/credit-note) is recorded; a credit note offsets a customer
  balance.
- **FR-RET-04** Returns are permitted across closed days without corrupting prior reconciliation
  (posted to the current day with reference to the original).

### 4.7 Tax & discounts - FR-TAX
- **FR-TAX-01** Tax classes (e.g. Standard VAT, Zero-rated, Exempt) with rates, tenant-scoped.
- **FR-TAX-02** A tax class is assignable per category (inherited) and overridable per product.
- **FR-TAX-03** Sale lines compute tax per class; totals show net, tax, and gross.
- **FR-TAX-04** Line- and order-level discounts (amount or %) applied before tax per configured rule.
- **FR-TAX-05** VAT report over a date range (output tax, and input tax from purchases).
- **FR-TAX-06 (SMB compatibility)** With no tax class configured, behaviour equals the SMB
  baseline (gross = qty × price, zero tax).

### 4.8 Units, batches & barcodes - FR-UOM / FR-BATCH / FR-SKU
- **FR-UOM-01** Products MAY define UoM conversions (e.g. 1 carton = 12 pieces); purchase in one
  unit, sell in another with correct stock math.
- **FR-BATCH-01** Products MAY be **batch-tracked**; each batch has a code and optional expiry.
- **FR-BATCH-02** Batch-tracked sales/receipts move specific batches; expiry drives FEFO
  suggestions and near-expiry alerts.
- **FR-SKU-01** Products MAY carry SKU/barcode identifiers.
- **FR-SKU-02** Barcode scan resolves a product (and batch, if applicable) in sales and stock counts.
- **FR-*-compat** All three are opt-in per product; unset products behave exactly as the SMB baseline.

### 4.9 Cash-up & variance approval - FR-CASH
- **FR-CASH-01** A cash-up computes **expected cash = cash sales + cash AR receipts − cash refunds**
  for its scope (business date, and location once per-location sales land, FR-RECON-07). The operator
  enters the **counted** amount; **variance = counted − expected**. (“Cash sales” = sales with
  `payment_type = cash`; credit sales are excluded - they are receivables, not drawer cash.)
- **FR-CASH-02** Cash-up records are retained per scope with the operator's identity and timestamps;
  a scope has at most one active cash-up (idempotent per date/location/shift).
- **FR-CASH-03** A variance whose absolute value exceeds a **configurable threshold**
  (`cash_variance_threshold`) requires **manager approval** (`cash.approve`, RBAC) before the cash-up
  can be finalized; within threshold it may be self-finalized.
- **FR-CASH-04** Approvals/rejections are audited with actor, timestamp, and reason
  (`cash_up_approvals`; full tenant audit log is FR-AUDIT, Phase 9).
- **FR-CASH-05 (compatibility)** Cash-up is Enterprise-tier and additive; an SMB tenant never sees it
  and its day-close is unchanged (INV-1).

### 4.10 Analytics & forecasting - FR-ANALYTICS *(extends current Pro analytics)*
- **FR-ANALYTICS-01** Reorder suggestions from reorder level + sales velocity (reusing the existing
  avg-daily-sales / stock-out projection in `ProductLifecycleModel`).
- **FR-ANALYTICS-02** Auto-draft POs from reorder suggestions (feeds FR-PUR-02).
- **FR-ANALYTICS-03** Demand forecasting and hourly/day-of-week sales patterns.
- **FR-ANALYTICS-04** Accounting export (VAT report, P&L, ledger) in a standard format.
- **FR-ANALYTICS-05** All analytics are Enterprise/Pro-gated and per-location aware.

### 4.11 Platform: audit, notifications, API - FR-AUDIT / FR-NOTIF / FR-API
- **FR-AUDIT-01** A **tenant-side audit log** records privileged actions (who/what/when/before→after),
  tenant-scoped; complements the existing super-admin audit.
- **FR-AUDIT-02** Mutating records carry `created_by`/`updated_by`.
- **FR-NOTIF-01** Notifications for low-stock, near-expiry, trial-ending, payment receipt, and daily
  summary, delivered via the **async mail queue** (NFR-REL).
- **FR-NOTIF-02** Per-tenant notification preferences (channels, thresholds).
- **FR-API-01** A tenant-scoped, token-authenticated REST API for core resources (products,
  inventory, sales, POs), rate-limited and audited.

---

## 5. Data model additions (additive, tier-gated)

All new tables carry `tenant_id` and are optional to SMB operation (INV-1).

| Table | Purpose | Phase |
|---|---|---|
| `tenants.tier`, `tenants.enterprise_eligible` (cols) | Tier axis & eligibility | 1 |
| `upgrade_sessions`, `tier_snapshots` | Resumable wizard + hide-don't-delete | 1 |
| `users` (extend), `roles`, `permissions`, `role_permissions`, `password_resets`, `user_2fa` | RBAC + identity | 2 |
| `suppliers`, `purchase_orders`, `po_lines`, `goods_receipts`, `cost_lots` | Purchasing | 3 |
| `locations`, `stock_by_location`, `stock_transfers` | Multi-location | 4 |
| `customers`, `invoices`, `invoice_lines`, `customer_payments` | Receivables/invoicing | 5 |
| `returns`, `return_lines`, `credit_notes` | Returns | 6 |
| `tax_classes`, `product_tax_class`, `discounts` | Tax & discounts | 6 |
| `product_uom`, `batches`, `product_barcodes` | Units/batches/barcodes | 7 |
| `cash_ups`, `approvals` | Cash-up & variance approval | 8 |
| `tenant_audit_log`, `notifications`, `notification_prefs`, `api_tokens`, `jobs` | Platform | 9 |
| `schema_migrations` | Migration runner | 0 |

---

## 6. Non-functional requirements

### 6.1 Security - NFR-SEC *(extends existing NFR-SEC-01..06)*
- **NFR-SEC-07** Every enterprise action is authorized by RBAC before execution (default-deny).
- **NFR-SEC-08** *(Enterprise, later)* Optional SSO (SAML/OIDC) and SCIM provisioning for tenants
  that require it.
- **NFR-SEC-09** 2FA available to all users; enforceable per role.
- **NFR-SEC-10** API tokens are hashed at rest, scoped, revocable, and rate-limited.
- **NFR-SEC-11** All secrets remain config/env-only; no secret is committed.

### 6.2 Performance & scale - NFR-PERF / NFR-SCALE
- **NFR-PERF-03** Reconciliation and inventory writes hold row locks for the minimum span; no
  full-table locks on the hot path.
- **NFR-SCALE-01** Catalog, sales, and per-location queries remain indexed and paginated; the
  upgrade wizard handles catalogs of ≥10k products without per-product manual entry (FR-UPG-05).

### 6.3 Reliability & DR - NFR-REL
- **NFR-REL-01** Email and other slow side-effects run via a durable `jobs` queue; a request never
  blocks on SMTP.
- **NFR-REL-02** A scheduled `Paystack::verify` sweep reconciles `pending` payments in case a
  webhook is missed; `charge.failed` is handled.
- **NFR-REL-03** Documented, tested backup + restore procedure; upgrade commits are snapshotted
  (FR-UPG-08) so an upgrade is recoverable.

### 6.4 Compatibility / SMB-unaffected invariant - NFR-COMPAT
- **NFR-COMPAT-01** Enabling/adding any enterprise capability MUST NOT change SMB behaviour or
  schema validity for SMB rows (INV-1). Enforced by regression tests over the SMB baseline.
- **NFR-COMPAT-02** SMB→Enterprise upgrade is lossless and reversible-by-hiding (INV-2), verified
  by an upgrade→downgrade→re-upgrade test that asserts data equality.

### 6.5 Maintainability & observability - NFR-MAINT
- **NFR-MAINT-01** Schema changes flow only through the migration runner (`schema_migrations`).
- **NFR-MAINT-02** Structured application logs + error tracking + a health-check endpoint.
- **NFR-MAINT-03** Money is stored/computed as integer minor units (or bcmath) - no float in
  financial paths.

---

## 7. Backward compatibility & reconciliation invariants (normative summary)

1. **Additive-only schema.** No migration may make an existing SMB row invalid or require an
   enterprise value for SMB operation. *(INV-1 / NFR-COMPAT-01)*
2. **Single tier writer.** `tier='enterprise'` ⇐ wizard commit only. *(INV-3 / FR-TIER-04)*
3. **Non-destructive upgrade/downgrade.** Backfill creates, never rewrites history; downgrade
   hides, never deletes. *(INV-2 / FR-UPG, FR-TIER-07)*
4. **Trustworthy base.** Reconciliation integrity (FR-RECON) lands before layers that depend on
   stock/financial correctness. *(Phase 0)*

---

## 8. Traceability (module → roadmap phase)

| Module | Requirements | Phase |
|---|---|---|
| Reconciliation integrity | FR-RECON-01..06 | 0 |
| Tests/CI, migration runner, money precision | NFR-MAINT, NFR-COMPAT | 0 |
| Tier & upgrade wizard | FR-TIER, FR-UPG | 1 |
| Identity & RBAC | FR-RBAC, NFR-SEC-07..09 | 2 |
| Purchasing & suppliers | FR-PUR | 3 |
| Multi-location & transfers | FR-LOC, FR-RECON-07 | 4 |
| Customers, receivables, invoicing | FR-CUST | 5 |
| Returns, tax & discounts | FR-RET, FR-TAX | 6 |
| Units, batches, barcodes | FR-UOM, FR-BATCH, FR-SKU | 7 |
| Cash-up & variance approval | FR-CASH | 8 |
| Analytics/forecasting, audit, notifications, API | FR-ANALYTICS, FR-AUDIT, FR-NOTIF, FR-API | 9 |
| Front-end build, CSP, async mail, observability, DR | NFR-REL, NFR-MAINT, NFR-SEC-10 | 10 |

---

## Appendix A - Summary

Every enterprise module (tier and upgrade, reconciliation, purchasing, customers, returns, tax,
units/batches/barcodes, cash-up, audit, notifications) is built. The gaps are: per-location
tenant-wide day opening/closing (FR-RECON-07 partial), 2FA
(FR-RBAC-03), demand forecasting (FR-ANALYTICS-03), API writes (FR-API-01;
the read API is already rate limited at 120 requests a minute per token).
CI, integer-kobo money (NFR-MAINT-03) and the CSP nonce refactor were completed 2026-10-06.

## Appendix B - Implementation status by requirement

Status as of 2026-10-05, from reading the code, migrations and tests. The database was offline, so
suites were not re-run. **B** = Built, **P** = Partial, **N** = Not built, **D** = Deferred.
Open work is tracked in [PROJECT-SCOPE.md](PROJECT-SCOPE.md) Sec. 4.

| ID | Status | Evidence / gap |
|---|---|---|
| FR-TIER-01..05 | B | `Tier.php`, migration 010 |
| FR-TIER-06 | N | Optional (MAY). Registration never sets tier; tenants start SMB |
| FR-TIER-07, 08 | B | `UpgradeModel::downgrade`, hide-not-delete; downgrade form in `upgrade_enterprise.php` |
| FR-UPG-01..13 | B | `UpgradeModel`, `upgrade_enterprise.php`, `tier_upgrade_scenarios.php` |
| FR-RECON-01..06 | B | `integrity_scenarios.php`; PHASE-0-INTEGRITY.md |
| FR-RECON-07 | P | Per-location cycle counts and cash-ups; day opening/closing stays tenant-wide (decision: the business day is a tenant concept, BUSINESS-DAY-MODEL.md) |
| FR-RECON-08, 09 | B | Append-only ledger, cycle counts (`CycleCountModel`) |
| FR-RECON-10, 11 | B | `operating_mode`, `period_lock_date` (migration 018, `ReconPolicy.php`); every mutation path honouring the lock is unverified |
| FR-RBAC-01 | B | Multi-user; username and email are each unique platform-wide (`uq_username`, `uq_user_email`) |
| FR-RBAC-02 | B | Sign in with username or email plus password; reset by emailed token |
| FR-RBAC-03 | B | TOTP two-factor (RFC 6238) with recovery codes; the Owner can require it for the whole business (per-role enforcement not built); `twofactor_scenarios.php` |
| FR-RBAC-04 | B | `RoleModel`, custom roles |
| FR-RBAC-05 | B | 403 and a `permission.denied` row (permission key, method, URL, actor) in the tenant audit log for Enterprise tenants (`Permission::recordDenial`); `rbac_scenarios.php` Sec. G |
| FR-RBAC-06 | B | `user_locations` (migration 028); restricted users act only at their locations; `location_scenarios.php` Sec. P |
| FR-RBAC-07, 08 | B | Owner protection in `UserModel`/`RoleModel` |
| FR-PUR-01..06 | B | `SupplierModel`, `PurchaseOrderModel`, `CostLotModel` (FIFO), `purchasing_scenarios.php` |
| FR-LOC-01, 02, 05 | B | `LocationModel`; Main Location is the derived remainder |
| FR-LOC-03 | B | Dispatch, receive and cancel with an in-transit state (migration 027); Main's derived on-hand excludes stock in transit; `location_scenarios.php` Sec. O. An immediate transfer remains for two places that are really one |
| FR-LOC-04 | P | Sales, voids, returns, adjustments and cycle counts operate on a selected location (migration 026; `location_scenarios.php` Sec. G-N); opening/closing remain tenant-wide |
| FR-CUST-01..04 | B | `CustomerModel`, `InvoiceModel`; sales carry `customer_id` |
| FR-CUST-05 | P | Printable invoice (browser print-to-PDF) and emailed; no server-side PDF |
| FR-CUST-06 | B | Aged report in `invoices.php` |
| FR-RET-01..04 | B | `ReturnModel`, `CreditNoteModel`, `returns_tax_scenarios.php` |
| FR-TAX-01..06 | B | `TaxModel`, line and order discounts in `SaleModel`, VAT report with input tax |
| FR-UOM-01, FR-BATCH-01, 02, FR-SKU-01, 02 | B | `UomModel`, `BatchModel` (FEFO), `BarcodeModel`; scan in sales and stock intake |
| FR-CASH-01..05 | B | `CashUpModel`, `cash_up.php`, `cashup_scenarios.php`. Scope is tenant-wide today |
| FR-ANALYTICS-01, 02 | B | `ReorderModel::suggestions`, `autoDraft` |
| FR-ANALYTICS-03 | N | No forecasting or hourly/day-of-week patterns |
| FR-ANALYTICS-04 | B | CSV export of P&L, VAT return, ledger (`export.php`) |
| FR-ANALYTICS-05 | P | Gated; not per-location aware |
| FR-AUDIT-01 | B | `AuditModel`, `audit_log.php` |
| FR-AUDIT-02 | B | Decision 2026-10-07 (G1): who-changed-what is answered by the tenant audit log, not `updated_by` columns. Products, categories, customers, suppliers, expenses, sales (create, void), returns, stock adjustments and counts, transfers, purchasing, payments, tax, locations, units, roles and users are logged with before/after; `created_by` stays on the records that already have it |
| FR-NOTIF-01 | B | Low stock, near expiry, trial/renewal, daily summary via `jobs` queue; payment receipt flag exists |
| FR-NOTIF-02 | P | Per-tenant toggles and recipient; email is the only channel |
| FR-API-01 | P | Hashed, scoped, revocable tokens; 4 read-only resources; no rate limit on `v1.php` |
| NFR-SEC-07 | P | Default-deny on Enterprise pages; the denial is not audited |
| NFR-SEC-08 | N | SSO/SCIM, marked later |
| NFR-SEC-09 | N | See FR-RBAC-03 |
| NFR-SEC-10 | P | Hashed (SHA-256), scoped, revocable; not rate-limited |
| NFR-SEC-11 | B | Config/env only; a leaked credential in the example template was removed (`825033c`) |
| NFR-PERF-03 | B | Row locks, `FOR UPDATE`; 8-way concurrency test |
| NFR-SCALE-01 | P | Pagination and indexes present; the 10k-product wizard target is untested |
| NFR-REL-01..03 | B | `JobModel` queue, verify sweep and `charge.failed`, `docs/BACKUP-DR.md`, `database/backup.php` |
| NFR-COMPAT-01, 02 | B | Suite covers SMB inertness and upgrade/downgrade/re-upgrade |
| NFR-MAINT-01 | B | `database/migrate.php` and `schema_migrations` (25 migrations; 024 is a verified PHP data conversion) |
| NFR-MAINT-02 | P | Logs and `health.php`; no error tracking |
| NFR-MAINT-03 | B | Money is integer kobo (`BIGINT`) everywhere; `Money` helper, migration 024, `money_scenarios.php` |
| Phase 0.2 CI | B | `.github/workflows/gates.yml`: 16 gates on a fresh MariaDB per push |
| Phase 10 CSP nonce | B | Nonce per request; no inline handlers; Alpine CSP build; `script-src 'self' 'nonce-...'` in every environment (`style-src` keeps `unsafe-inline`) |
| Phase 10 Tailwind build, self-hosted Chart.js | B | `public/assets/vendor/` |

Existing-module requirements retained from the baseline (`FR-PAY`, `FR-SA`, `FR-TEN`, `FR-PLAN`,
`FR-SYNC`, `NFR-SEC-01..06`, `NFR-PERF-01/02`) are shipped; they were not re-audited line by line.
