# BIZLQ / IMS - Project Scope and Status

**As of:** 2026-10-05 · **Method:** read of every doc, all 23 migrations, all models and helpers,
the public pages, and the git history (15 commits). **Not run:** the database was offline, so
`migrate.php --status` and the 12 test suites (16 since the money, CSP, two-factor and core gates) were not executed for this audit. "Built" means the
code exists and, where a suite covers it, a suite exists. Re-run the gate suite before relying on it
([TESTING.md](TESTING.md)).

This is the master view. Requirement-level detail is in
[SRS-ENTERPRISE.md](SRS-ENTERPRISE.md) (Appendix B). The user-facing summary is in the
[README](../README.md).

---

## 1. What the project is

A multi-tenant inventory, sales and money system in **one PHP/MariaDB codebase** that serves two
shapes of business:

- **SMB** (default): one owner, one implicit location, daily open/close, no roles or tax UI.
- **Enterprise**: multi-user RBAC, multi-location, purchasing, customers and invoices, returns, tax,
  units/batches/barcodes, cash-up, audit log and API.

Tier (the shape) and plan (free / trial / pro, the billing state) are independent axes. Enterprise
is additive and gated by `Tier::feature()`, so an SMB tenant is never affected (INV-1).

**Stack:** PHP 8.1+, MySQL/MariaDB, Tailwind (self-hosted build), Alpine.js, Chart.js, ZXing (all
self-hosted), PHPMailer, Paystack.

## 2. Full scope (what the product covers)

| # | Area | Scope |
|---|---|---|
| 1 | Tenancy and accounts | Multi-tenant isolation (`tenant_id` on every query), registration with email verification, trial paywall, password reset, session timeout, lockout, auth rate limiting |
| 2 | Billing | Free / trial / pro plans, Paystack initiate, callback, webhook, scheduled verify sweep, `charge.failed`, renewal reminders |
| 3 | Super admin | Separate auth and session, tenant list and detail, plan override, Enterprise eligibility grant, audit |
| 4 | Catalog | Products, categories, images, units of measure, batches and expiry, barcodes and SKU |
| 5 | Stock | Consolidated inventory, append-only movement ledger, typed adjustments, cycle counts, mobile scan intake, reorder suggestions, CSV export |
| 6 | Business day | Open/close with variance, opening reconciliation, continuous mode and period lock (Enterprise) |
| 7 | Sales and money | Multi-line sales, confirmation preview, receipts, voids, expenses with receipt image, P&L, ledger |
| 8 | Tier and upgrade | Eligibility, resumable wizard, category-inherited enrichment, snapshot and atomic commit, backfill, non-destructive downgrade |
| 9 | Identity and RBAC | Multi-user, built-in and custom roles, permission catalogue, Owner protection |
| 10 | Purchasing | Suppliers, POs (draft, sent, partial, received, cancelled), goods receipts, FIFO cost lots |
| 11 | Multi-location | Locations, per-location stock, transfers |
| 12 | Customers | Customer records, credit sales, invoices, part payments, aged receivables, emailed invoices |
| 13 | Returns and tax | Returns, credit notes, tax classes, line and order discounts, VAT report with input tax |
| 14 | Cash-up | Expected vs counted cash, variance threshold, manager approval |
| 15 | Analytics | Top and lowest performers, dead stock, category breakdown, lifecycle, reorder and auto-draft POs |
| 16 | Platform | Tenant audit log, notifications and digests, async job queue, REST API (read), health endpoint, backup and restore |
| 17 | Brand and UI | BIZLQ design system, landing page |

## 3. What has been done

All of the original roadmap, Phases 0 to 9, is built, and Phase 10 is mostly built. The post-Enterprise
backlog is built except G2, H2 and H3 (G1 was resolved on 2026-10-07 by widening the audit log).

| Phase | Result |
|---|---|
| 0 Integrity | Done and test-gated (append-only ledger, row locks, delta close, void and backdate guards, migration runner). CI added 2026-10-06. |
| 1 Tier and wizard | Done |
| 2 RBAC | Done |
| 3 Purchasing | Done |
| 4 Multi-location | Partly done: locations, per-location stock, transfers, per-location sales/adjustments/counts/cash-up. In-transit transfers; opening/closing tenant-wide |
| 5 Customers and invoicing | Done (PDF is browser print-to-PDF) |
| 6 Returns and tax | Done |
| 7 Units, batches, barcodes | Done |
| 8 Cash-up | Done (tenant-wide or per location) |
| 9 Analytics, platform | Mostly done: no demand forecasting, API is read-only and not rate-limited |
| 10 Polish | Tailwind build, self-hosted Chart.js, async mail, verify sweep, health check, backup docs done. CSP nonce done 2026-10-06, no error tracking |
| Post-Enterprise backlog | A1, B2, B3, C1-C3, D1, D2, E1, E2, F1, F2, H1 built. C4 probably built. See [POST-ENTERPRISE-BACKLOG.md](POST-ENTERPRISE-BACKLOG.md) |

## 4. What is yet to be done

Priority: **H** correctness or contract gap, **M** planned feature, **L** later or optional.

| # | Item | Pri | Source | Notes |
|---|---|---|---|---|
| 1 | Automated CI that runs the gate suite on every push | H | Phase 0.2 | **Done 2026-10-06**: `.github/workflows/gates.yml` (16 gates on fresh MariaDB + CSS freshness). Proven on a fresh local database; first remote run pending |
| 2 | Money as integer minor units (kobo) | H | NFR-MAINT-03, Phase 0.2 | **Done 2026-10-06** (migration 024, `Money` helper, `money_scenarios.php`). All 43 money columns are BIGINT kobo; the old naira values are kept in nullable `*_legacy_naira` columns until a later migration removes them after sign-off. See [COMPLETION-PLAN.md](COMPLETION-PLAN.md) Sec. 2 item 2 |
| 3 | ~~CSP nonce refactor, drop `unsafe-inline` and `unsafe-eval`~~ | H | Phase 10 | **Done 2026-10-06** for scripts: per-request nonce, no inline handlers (`assets/js/ui.js` + `data-*`), Alpine CSP build 3.17.4 with components in `assets/js/components.js`, policy sent in every environment. `style-src` keeps `unsafe-inline` on purpose (inline `style=` attributes cannot run code) |
| 4 | ~~Per-location sales, adjustments, counts, cash-up~~ | M | FR-LOC-04, FR-RECON-07 | **Done 2026-10-06** (migration 026). Main stays derived; the drift is fixed; per-location ledger sums are tested. Opening/closing stay tenant-wide by design; batches and cost lots are not per location |
| 5 | ~~User-to-location assignment~~ | M | FR-RBAC-06 | **Done 2026-10-06** (migration 028): enforced in models for sales, adjustments, counts, transfers and cash-up |
| 6 | ~~Transfer in-transit state~~ | M | FR-LOC-03 | **Done 2026-10-06** (migration 027): dispatch, receive, cancel; in-transit stock is at no location |
| 7 | ~~2FA (TOTP)~~ | M | FR-RBAC-03, NFR-SEC-09 | **Done 2026-10-07** (migration 029): authenticator-app codes, recovery codes, encrypted secrets, Owner can require it for everyone. Per-role enforcement was not built; enforcement is business-wide |
| 8 | ~~Email login~~ | M | FR-RBAC-01/02 | **Done 2026-10-07** (owner approved option c): sign in with username or email; usernames may not contain `@` |
| 9 | ~~Denied-permission events in the tenant audit log~~ | M | FR-RBAC-05 | **Done 2026-10-06**: `Permission::recordDenial` writes `permission.denied`; the stale comment is fixed |
| 10 | ~~`created_by` / `updated_by` on all mutating records (G1)~~ | M | FR-AUDIT-02 | **Resolved 2026-10-07 by the owner's decision:** use the audit log, widened to cover edits, deletes and voids across the product, with filters by category, kind, person, record number, date and free text. No `updated_by` columns |
| 11 | API: write endpoints | M | FR-API-01 | 4 read resources, rate limited at 120 requests a minute per token (this was wrongly listed as missing); scopes exist; no write endpoints |
| 12 | Demand forecasting, hourly and day-of-week patterns | M | FR-ANALYTICS-03 | Not started |
| 13 | Per-location analytics | L | FR-ANALYTICS-05 | Unblocked by #4 (`sales.location_id` exists) |
| 14 | Real PDF invoices (server-side) | L | FR-CUST-05 | Browser print-to-PDF only; decide if acceptable |
| 15 | Service items (non-stock) | M | Backlog H2 | Documented, deferred |
| 16 | Purchase, sale and yearly-profit taxes | M | Backlog H3 | Documented, deferred |
| 17 | User location capture and tracking | L | Backlog G2 | Privacy and consent design first. Do not build blind |
| 18 | UI page sweep to the BIZLQ system | M | UI-REVAMP-PLAN | Foundation, shell and dashboard done. About 39 pages still use legacy `slate-*` markup |
| 19 | SSO (SAML/OIDC) and SCIM | L | NFR-SEC-08 | Marked "later" |
| 20 | Error tracking beyond file logs | L | NFR-MAINT-02 | Health check and logs exist |
| 21 | Registration-time tier choice | L | FR-TIER-06 | Optional (MAY); tenants start SMB |
| 22 | Move the whole platform to Tailwind and revamp the design | M | Owner, 2026-10-10 | Planned, waiting for the owner's directives. See [TAILWIND-REVAMP.md](TAILWIND-REVAMP.md) |

## 5. Items that need re-looking

Things that are marked done or documented as fact but do not match the code, or that need a decision.

1. **SRS says email + password login; the code logs in by username.** One of them must change (#8).
2. ~~SRS says API is rate-limited; it has no rate limit~~ (#11). Wrong the other way: `public/api/v1.php` already limits each token to 120 requests a minute. Only write endpoints are missing.
3. ~~SRS says transfers have an in-transit state; they do not~~ (#6). They do now (2026-10-06).
4. ~~"Money in minor units" is a Phase 0.2 exit criterion that was never met~~ (#2). Done 2026-10-06:
   money is integer kobo end to end. Replaying a seeded fixture with the new integer math gave
   exactly the same 49 aggregate figures as the old float math, so no reported number moved.
5. ~~CSP hardening was claimed but `bootstrap.php` still allowed `unsafe-inline` and `unsafe-eval`~~ (#3). Done 2026-10-06, verified in headless Chrome.
6. **PHASE-0-INTEGRITY.md says CI is blocked because the deployment is not a git repo.** It is a git repo now.
7. ~~Cash-up expected cash is computed tenant-wide, wrong once sales are per location~~ (#4). Fixed: a cash-up can be scoped to a location.
8. **Business-day `continuous` mode and `period_lock_date`** were added late (migration 018, commit
   `6b9382b`). Confirm every void, return and adjustment path honours the lock, not only voids.
9. **Super-admin `enterprise_eligible` grant and the wizard commit are the two tier writers.** Re-verify
   nothing else writes `tenants.tier` (confirmed by grep: only `UpgradeModel` writes it, the wizard commit to `enterprise` and the downgrade back to `smb`).
10. **Backlog C4 (sale naming) and B1 (design mockup)** are unconfirmed.

## 6. Documentation audit

| Document | State | Action taken or needed |
|---|---|---|
| README.md | Was missing most features and the status picture | Rewritten and synchronised with the SRS (this change) |
| SRS-ENTERPRISE.md | Written as "draft for build"; no status; wrong in places | Status appendix and corrections added (this change) |
| ROADMAP.md | Accurate plan, no status; Appendix A describes the pre-fix flow | Status column added; Appendix A marked historical (this change) |
| PROJECT-SCOPE.md | New | This document |
| POST-ENTERPRISE-BACKLOG.md | Header said "implement after Phase 10" | Status table added earlier |
| UI-REVAMP-PLAN.md | Says "in progress"; accurate, but page sweep is mostly pending | Keep. Update when sweep progresses |
| PHASE-0-INTEGRITY.md | Complete, but its "not a git repo" blocker is stale | Banner note added (this change) |
| BUSINESS-DAY-MODEL.md | Approved and implemented | Fine |
| TESTING.md, database/tests/README.md | Match the 12 suites on disk | Fine. Add CI when #1 is done |
| DEPLOYMENT.md, BACKUP-DR.md | Current (Aug 2026) | Fine |
| UPDATES.md | A 2026-06-30 change log of the first business-day work; superseded by migrations 009 onward | Banner added marking it historical (this change) |
| IMS_SRS_v2.0_MultiTenant.pdf | Pre-Enterprise SRS | Superseded by SRS-ENTERPRISE.md. Keep as history |
| Code comment in Permission.php | Said audit log "lands in Phase 9"; it has | Fixed with #9 |

## 7. Legend

Status words used across the docs: **Built** (code present), **Partial** (some of the requirement),
**Not built**, **Deferred** (documented, intentionally not built), **Unverified** (could not confirm
without running the app).
