# Integrity tests (Phase 0.1)

Regression + verification harnesses for the reconciliation-integrity work (FR-RECON-01..09).
All run against the test database `ims_test` (or `IMS_TEST_DB`, which must end in `_test`); they refuse any
other database. `php database/tests/run_all.php` rebuilds it from the migrations and runs every gate, and fails
if the dev database `ims_db` changed during the run. Run from the project root with the XAMPP PHP CLI.

| Command | What it checks |
|---|---|
| `php database/tests/integrity_scenarios.php` | The full scenario suite (A–I): opening/closing deltas, adjustment-aware expected, void reversal & day-close guard, backdated-sale guard, cycle count, product-create initial stock, expense edit/delete append-only. Exit 0 = all green. |
| `php database/tests/tier_upgrade_scenarios.php` | Phase 1 tier/upgrade wizard (FR-TIER, FR-UPG): SMB stays inert while a wizard is in progress, commit is the only tier writer + backfills inventory→Main Location exactly, and upgrade→downgrade→re-upgrade is lossless/reversible-by-hiding (NFR-COMPAT-02). Exit 0 = all green. |
| `php database/tests/rbac_scenarios.php` | Phase 2 RBAC (FR-RBAC): Owner is full-access & protected (non-deletable, can't be demoted/deactivated as last Owner), roles grant exactly their permissions, built-in roles are immutable, and deactivated users can't sign in. Exit 0 = all green. |
| `php database/tests/billing_scenarios.php` | Paid ladder Trial→Pro→Enterprise (FR-PAY): `PaymentModel::markPaid` grants the plan a payment was for, an Enterprise payment also unlocks the wizard (`enterprise_eligible=1`), grants are idempotent, and `Plan::isPro` is a superset (Enterprise satisfies Pro). Exit 0 = all green. |
| `php database/tests/purchasing_scenarios.php` | Phase 3 purchasing (FR-PUR): PO draft→sent→partial→received lifecycle, GRN posts a typed idempotent `purchase` stock-in + a FIFO cost lot, over-receipt is rejected, sales consume lots FIFO for COGS (void restores them), and an SMB sale is unaffected (static cost). Exit 0 = all green. |
| `php database/tests/location_scenarios.php` | Phase 4 multi-location (FR-LOC): derived-Main model - transfers rebalance locations without changing the product total, over-transfer is blocked, a sale auto-reduces Main, `Σ locations == product total` always holds, and SMB is unaffected. Exit 0 = all green. |
| `php database/tests/customer_scenarios.php` | Phase 5 customers/invoicing (FR-CUST): a credit sale raises one unpaid invoice and grows the customer balance, a cash sale attributed to a customer raises no receivable, part-payments move unpaid→partial→paid, over-payment is rejected, lump payments allocate oldest-first, aged receivables reconcile to the balance, voiding a credit sale voids its invoice (blocked once paid), and SMB is unaffected. Exit 0 = all green. |
| `php database/tests/reliability_scenarios.php` | Phase 10 reliability (NFR-REL): markPaid grants the plan + extends expiry + queues a receipt + is idempotent, markFailed (charge.failed) records failure without granting, the reconcile-sweep age filter ignores fresh pending payments, and renewal reminders enqueue once/day (throttled). Does NOT call the live Paystack sweep or the mail worker (integration-only). Exit 0 = all green. |
| `php database/tests/platform_scenarios.php` | Phase 9 platform (FR-ANALYTICS, FR-AUDIT, FR-NOTIF, FR-API): the audit log captures privileged actions with before→after (and no-ops for SMB), reorder suggestions fire on low stock/velocity and auto-draft POs grouped by supplier, the job queue enqueues/claims/retries-with-backoff/parks, notification digests enqueue once/day (throttled), and API tokens hash at rest + resolve + scope + revoke. Exit 0 = all green. |
| `php database/tests/cashup_scenarios.php` | Phase 8 cash-up + operating model (FR-CASH, FR-RECON-10/11): continuous mode lets sales happen with no open day while daily still gates them, continuous downgrades to daily without Enterprise tier, the period lock freezes backdated voids, expected cash = cash sales + cash receipts − cash refunds (credit excluded), variance = counted − expected, within-threshold self-finalizes while over-threshold requires an audited approve/reject (reject → recountable), and an SMB daily tenant is byte-identical (INV-1). Exit 0 = all green. |
| `php database/tests/uom_batch_scenarios.php` | Phase 7 units/batches/barcodes (FR-UOM, FR-BATCH, FR-SKU): a UoM sale converts to base units for stock while pricing per the entry unit (money exact, ledger unchanged), a PO ordered in cartons stocks the right base quantity at the right per-base cost, batch-tracked sales consume FEFO (soonest expiry first) with Σ(batch remaining)==on-hand, a void restores the exact batches, a return goes back to its original batch, barcode/SKU scan resolves the product + unit, near-expiry alerts fire, and an un-configured/SMB product is byte-identical (INV-1). Exit 0 = all green. |
| `php database/tests/returns_tax_scenarios.php` | Phase 6 returns/tax/discounts (FR-RET, FR-TAX): tax-class inheritance (category → product override), the net/tax/gross money model (revenue stays NET), line + order discounts landing before tax, a credit sale invoicing the GROSS, returns restocking + reversing the ledger on the current day (even against a closed-day sale), over-return blocked, credit notes offsetting a customer balance with no double-counted revenue, the VAT report, and SMB computing exactly as before. Exit 0 = all green. |
| `php database/tests/ledger_probe.php [tenantId]` | Ongoing monitor: on-hand == Σ(stock movements) per product. Flags any NEW divergence (pre-fix history is a frozen baseline). |
| Concurrency race | See the orchestrator in `_concurrency_worker.php`'s header - launches N parallel buyers to prove the `FOR UPDATE` oversell guard. |
| HTTP end-to-end | `_http_e2e.php` sets up a trialing tenant; drive login + page POSTs against the test server (`php database/tests/serve.php`, `http://127.0.0.1:8090`). |

Migrations are applied with `php database/migrate.php` (status: `--status`). New schema changes must
go through a numbered file in `database/migrations/` so the runner tracks them in `schema_migrations`.

## Scheduled worker (Phase 10, NFR-REL)

`php database/run_jobs.php [--reconcile] [--notify] [--max=N]` drains the async job queue (email) and,
with flags, runs the payment reconciliation sweep and the notification digest sweep. Schedule it every
few minutes via cron / Windows Task Scheduler.

> DANGER: `--reconcile` and `--notify` have real side effects. `--reconcile` calls the live Paystack
> API for EVERY pending payment across ALL tenants and can grant plans; `--notify` and the queue
> drain send REAL email via SMTP. NEVER run them against the live database while developing. Verify
> reliability logic through `reliability_scenarios.php`, which exercises the pure-DB paths only.

> No CI service is wired because this deployment is not a git repository. `integrity_scenarios.php`
> is the single-command regression gate; run it after any change to the stock/ledger models.
