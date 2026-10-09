# BIZLQ Inventory (IMS)

Multi-tenant inventory, sales, and financial management, built to run as one codebase for both a
single-shop SMB and a multi-location Enterprise operation - same tables, same ledger, an additive
upgrade path between them instead of a rewrite.

**Stack:** PHP 8.1+, MySQL/MariaDB, Tailwind CSS (self-hosted, no CDN), Alpine.js + vanilla JS.

---

## What it does

| Area | Capabilities |
|---|---|
| **Catalog** | Products, categories, image uploads, units of measure, batch/expiry tracking, barcodes/SKU scanning |
| **Stock** | Consolidated inventory view, typed adjustments (append-only ledger), stock changes history, cycle counts, mobile scan-driven stock intake (camera or manual code) |
| **Business day** | Opening/closing stock counts with live variance |
| **Cash-up** *(Enterprise)* | Expected vs counted cash, variance threshold, manager approval |
| **Sales & money** | Multi-line POS-style sale builder, pre-save confirmation preview, printable receipts, void (same-day), expenses, P&L/financial reports |
| **Purchasing** *(Enterprise)* | Suppliers, purchase orders, goods receipts, per-batch cost lots |
| **Locations** *(Enterprise)* | Multi-location stock, transfers between locations |
| **Customers** *(Enterprise)* | Customer records, credit sales, invoicing, returns & credit notes |
| **Tax** *(Enterprise)* | Tax classes, per-line tax, VAT report |
| **Administration** *(Enterprise)* | Multi-user accounts, roles & permissions (RBAC), tenant audit log of every create, edit, delete, void and refusal, filterable by category, kind, person, date and text |
| **Analytics** *(Pro plan)* | Top/lowest performers, dead-stock detection, category breakdown, product lifecycle |
| **Order page** | A public link per business where customers pick items and send an order request; the business confirms it into a sale ([docs/ORDER-PAGE.md](docs/ORDER-PAGE.md)). No payment yet |
| **Platform** | Notifications, REST API (Bearer-token, tenant-scoped), super-admin control panel for platform operators |

Every enterprise feature is additive and gated by `Tier::feature()` - an SMB tenant's experience and
data shape are completely unaffected by code that exists to serve Enterprise tenants. See
[`docs/ROADMAP.md`](docs/ROADMAP.md) for the invariants this is built on, and
[`docs/SRS-ENTERPRISE.md`](docs/SRS-ENTERPRISE.md) for the full requirements spec.

### Feature reference

**Catalog** - products with images and categories ([products.php](public/products.php),
[categories.php](public/categories.php)); units of measure and conversions
([product_units.php](public/product_units.php)); batch/lot and expiry tracking
([batches.php](public/batches.php)); barcode/SKU lookup.

**Stock** - consolidated inventory ([inventory.php](public/inventory.php)); every change is a row in an
append-only movement ledger ([movements.php](public/movements.php)), so history is never overwritten.
Cycle counts post the *difference* to the ledger ([cycle_count.php](public/cycle_count.php)). Camera or
manual-code stock intake ([stock_intake.php](public/stock_intake.php)); reorder suggestions
([reorder.php](public/reorder.php)); CSV export ([export.php](public/export.php)).

**Business day** - a day is explicitly opened and closed. Sales are only accepted while it is open.
Opening and closing counts show live variance, closing needs a reason for discrepancies, and closed
days are locked. Cash-up compares expected and counted cash, and variances above tolerance need
someone with `cash.approve` ([cash_up.php](public/cash_up.php), [docs/BUSINESS-DAY-MODEL.md](docs/BUSINESS-DAY-MODEL.md)).

**Sales & money** - multi-line sale builder with a confirmation preview, printable receipts, same-day
voids (a reversing entry, not a delete), expenses, P&L and financial reports, and a dashboard that
nudges you if a prior day was never closed.

**Purchasing** *(Enterprise)* - suppliers, purchase orders (draft to received), goods receipts that
post typed stock-in movements, and per-receipt cost lots for COGS.

**Customers & receivables** *(Enterprise)* - customer records, credit sales, invoices (printable),
returns and credit notes.

**Tax** *(Enterprise)* - tax classes, per-line tax, VAT report ([vat_report.php](public/vat_report.php)).

**Analytics** *(Pro plan)* - top and lowest performers, dead stock, category breakdown, product
lifecycle ([analytics.php](public/analytics.php), [product_lifecycle.php](public/product_lifecycle.php)).

**Platform** - in-app notifications and email digests, tenant audit log
([audit_log.php](public/audit_log.php)), bearer-token REST API with token management
([api_tokens.php](public/api_tokens.php), [api/v1.php](public/api/v1.php)), Paystack billing and webhooks,
email verification and password reset, and a separate super-admin panel for platform operators.

### SMB vs Enterprise, and the upgrade path

A new tenant starts as **SMB**: one owner, one implicit location, no role or location UI. When the
business outgrows that, the self-serve wizard ([upgrade_enterprise.php](public/upgrade_enterprise.php))
walks through locations, roles and users, tax, suppliers and catalog enrichment, previews the result,
then commits once, atomically. Existing stock moves to the Main Location, the single admin becomes
Owner, and nothing is deleted. Downgrading hides Enterprise data rather than removing it, so
re-upgrading is instant.

### Multi-location and multi-user

These are two independent features. Read this section before you design your staffing around them.

**Users and roles** ([users.php](public/users.php), [roles.php](public/roles.php)). Each user belongs
to one tenant and has exactly one role. A role is a named set of permissions, and every protected page
checks the permission and returns 403 on denial. Built-in roles:

| Role | Can do |
|---|---|
| Owner | Everything. Unique, cannot be deleted or demoted. |
| Manager | Products, inventory, day open/close, sales and voids, expenses, financials, purchasing, **locations and transfers**, customers, cash-up approval, audit log |
| Cashier | Record sales, open/close the day |
| Accountant | Financials, expenses, customers and invoicing |

You can create custom roles from the permission catalogue (e.g. `locations.manage`, `sales.void`,
`users.manage`, `api.manage`).

**Locations** ([locations.php](public/locations.php), [transfers.php](public/transfers.php)). Every
Enterprise tenant has a Main Location, which cannot be deactivated, plus any warehouses or stores you
add. Stock is tracked per location. Only non-main locations store their own quantity
(`stock_by_location`). The Main Location is the remainder: the product total minus everything held
elsewhere. So the sum across locations always equals the product total. A transfer checks the source
has enough stock, blocks inactive destinations, moves the quantity in one transaction, and records who
did it.

**How they interact today.** Be aware of what is and isn't wired up:

- **Locations are a stock concept, not a permission boundary.** A user's role applies across the
  whole tenant. There is no user-to-location assignment, so a Cashier at one store has the same
  access as a Cashier at another.
- **Managing locations and transfers is gated by one permission, `locations.manage`.** Anyone holding
  it can create or edit locations and move stock between any two of them. Transfers are attributed to
  the user in `created_by`, and privileged actions appear in the audit log.
- **Sales, voids, returns, adjustments, cycle counts and cash-ups are per location** (Enterprise with more than one
  location). A sale is made *at* a location (default Main) and stock leaves there; a void or return puts it back
  there; availability on the sale screen follows the chosen location. Main stays the derived remainder (the product
  total less every other location), so the sum of the locations always equals the total. Opening and closing counts
  and the business day stay tenant-wide, batches and FIFO cost lots are tracked per product (not per location), and
  customer cash receipts count only in the all-locations cash-up.
- **Users can be assigned to locations** (Users page, Enterprise): a user with an assignment can sell, adjust, count, send, receive and cash up only at those locations; none means all, and an Owner always means all. Roles still control *what* a person may do.

In practice: use locations to track where stock sits and to move it between sites, and use roles to
control *what* each person can do. Separating people by site is only a convention for now; the app
does not enforce it.

Plans (`free` / `pro` / `enterprise`, billed via Paystack) are a separate axis from tier (`smb` /
`enterprise`, the shape of the business) - see `src/Helpers/Plan.php` and `src/Helpers/Tier.php`.

---

## Project status

Kept in sync with [`docs/SRS-ENTERPRISE.md`](docs/SRS-ENTERPRISE.md) (Appendix B has every
requirement) and [`docs/PROJECT-SCOPE.md`](docs/PROJECT-SCOPE.md) (full scope, open work, doc audit).
Last audited 2026-10-05 by reading the code; the test suites were not re-run for that audit.

| Module (SRS ID) | Status | Gap |
|---|---|---|
| Tier and upgrade wizard (FR-TIER, FR-UPG) | Built | Registration-time tier choice (optional) |
| Reconciliation integrity (FR-RECON) | Built | Day opening/closing reconciliation is tenant-wide; per-location counts via cycle count (RECON-07 partial) |
| Users and RBAC (FR-RBAC) | Built | Two-factor is business-wide, not per role |
| Purchasing (FR-PUR) | Built | None |
| Multi-location (FR-LOC) | Partial | Opening/closing and the day stay tenant-wide, batches and cost lots not per location |
| Customers and invoicing (FR-CUST) | Built | Invoices use browser print-to-PDF, not server-side PDF |
| Returns (FR-RET) | Built | None |
| Tax and discounts (FR-TAX) | Built | None |
| Units, batches, barcodes (FR-UOM, FR-BATCH, FR-SKU) | Built | None |
| Cash-up (FR-CASH) | Built | Tenant-wide or per location |
| Analytics (FR-ANALYTICS) | Partial | No demand forecasting or hourly patterns; not per-location |
| Audit, notifications (FR-AUDIT, FR-NOTIF) | Partial | No `updated_by`; email is the only channel |
| REST API (FR-API) | Partial | Read-only, 4 resources, 120 requests a minute per token |
| Production polish (NFR) | Partial | CI, integer-kobo money and the strict CSP (no `unsafe-inline`/`unsafe-eval` for scripts) done; error tracking still file logs only |
| Post-Enterprise backlog | Mostly built | G1 resolved by widening the audit log (below). Not built: G2 location tracking, H2 service items, H3 extra taxes (all deferred by the owner) |
| UI revamp | In progress | Design system, shell and dashboard done; most pages not yet restyled |

---

## Local development setup

1. **Get the code.** `vendor/` (Composer) and `public/assets/vendor/app.css` (built Tailwind) are
   already committed, so a bare checkout runs as-is.
2. **Create the database:**
   ```sql
   CREATE DATABASE ims_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
3. **Configure the app:**
   ```bash
   cp config/config.example.php config/config.php
   ```
   Edit `config/config.php` - at minimum `DB_HOST`/`DB_NAME`/`DB_USER`/`DB_PASS` and `BASE_URL`
   (e.g. `http://localhost/ims/public` for XAMPP/WAMP, no trailing slash). Never commit this file.
4. **Run migrations** (there's a real runner - don't hand-run the `.sql` files):
   ```bash
   php database/migrate.php
   php database/migrate.php --status   # confirm every migration reads [applied]
   ```
5. **Point your web server at `public/`.** For XAMPP/WAMP: drop the whole repo into `htdocs/` -
   `public/` doesn't need to be the literal document root locally, since `BASE_URL` carries the
   `/public` suffix. For a real vhost:
   ```apache
   <VirtualHost *:80>
       ServerName ims.local
       DocumentRoot /path/to/ims/public
       <Directory /path/to/ims/public>
           AllowOverride All
           Require all granted
       </Directory>
   </VirtualHost>
   ```
6. **Get a working login fast:** either register a real account through `/register.php` (email
   verification required), or seed a disposable demo tenant for local testing:
   ```bash
   php database/tests/_demo_tenant.php create   # prints the demo login (username: demo)
   php database/tests/_demo_tenant.php destroy  # tear it down when you're done
   ```
   This never touches a real tenant - it's built specifically for local/dev use.
7. **(Optional) Rebuild CSS** if you change Tailwind classes/tokens:
   ```bash
   npm install && npm run build:css
   ```

## Production deployment

See **[`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md)** for the full guide: server requirements, document
root options (including cPanel-specific steps and gotchas), `config.php` setup, migrations, file
permissions, cron jobs, and a go-live checklist. **[`docs/BACKUP-DR.md`](docs/BACKUP-DR.md)** covers
backup/restore procedures.

---

## Project structure

```
ims/
├── .htaccess                 # Blocks direct access to src/config/logs/database
├── config/
│   ├── config.example.php    # Template - copy to config.php (gitignored, never commit)
│   └── config.php
├── database/
│   ├── migrations/           # Numbered, sequential, applied via migrate.php
│   ├── migrate.php           # CLI migration runner (tracks schema_migrations)
│   ├── backup.php            # mysqldump wrapper with rotation
│   ├── run_jobs.php          # Notification digests + payment reconciliation sweep
│   └── tests/                # The gate suite - see docs/TESTING.md
├── docs/                     # PROJECT-SCOPE (status), SRS, roadmap, deployment, testing, backup/DR
├── logs/                     # App error log (auto-created)
├── public/                   # WEB ROOT - point the server here
│   ├── index.php             # Dashboard
│   ├── login.php / register.php / forgot_password.php / verify_email.php
│   ├── products.php / categories.php / product_units.php / batches.php
│   ├── inventory.php / movements.php / cycle_count.php / stock_intake.php
│   ├── opening_stock.php / closing_stock.php / cash_up.php
│   ├── sales.php / returns.php / expenses.php / financial.php / reports.php / export.php
│   ├── analytics.php / product_lifecycle.php / reorder.php / vat_report.php / tax_classes.php
│   ├── purchase_orders.php / suppliers.php / customers.php / invoices.php / invoice_print.php
│   ├── locations.php / transfers.php / users.php / roles.php / audit_log.php / api_tokens.php
│   ├── upgrade.php / upgrade_enterprise.php   # Plan upgrade; SMB-to-Enterprise wizard
│   ├── order.php / orders.php (public order page and the Orders screen)
│   ├── notifications.php / landing.php / health.php
│   ├── payments/ / webhooks/ # Paystack initiate, callback, webhook
│   ├── api/v1.php            # Tenant-scoped REST API
│   ├── superadmin/           # Platform operator control panel (separate auth)
│   ├── assets/vendor/        # Self-hosted Alpine.js, Chart.js, ZXing, built app.css
│   └── uploads/              # Product images, receipts (script execution blocked)
└── src/
    ├── bootstrap.php         # Autoload, session, security headers, error logging
    ├── Helpers/               # Auth, Tier, Plan, Permission, CSRF, Flash, Sanitize, Paystack, ...
    ├── Models/                # One class per domain concept, all tenant-scoped
    └── Views/
        ├── layouts/main.php   # App shell (sidebar, notifications, banner)
        ├── components.php     # Shared UI components (buttons, tables, stat tiles, ...)
        └── view_helper.php    # renderView(), paginationHtml(), sortLink()
```

---

## Security

- Bcrypt password hashing, CSRF tokens on every mutating form, prepared statements throughout
- Tenant isolation enforced at the query layer (every model call is tenant-scoped)
- RBAC (roles & permissions) for Enterprise multi-user accounts; tenant audit log for privileged actions
- Session idle timeout, account lockout after repeated failed logins, rate limiting on auth endpoints
- HTTPS enforced + HSTS + CSP + security headers in production (`APP_ENV=production`)
- Upload directory blocks script execution; sensitive folders (`src/`, `config/`, `database/`, `logs/`)
  are denied at the web server level

## Testing

`database/tests/integrity_scenarios.php` is the core regression gate (ledger/stock invariants) - run
it after any change touching stock, sales, or money. See **[`docs/TESTING.md`](docs/TESTING.md)** for
the full gate matrix (16 self-cleaning suites, each creates and tears down its own disposable test
tenant). Run them against a local or staging database, never production: a crashed run can leave
test tenants behind, and the billing and reliability suites exercise plan-granting paths.

## Requirements

- PHP 8.1+ with `pdo_mysql`, `mbstring`, `curl`, `openssl`
- MySQL 5.7+ / MariaDB 10.3+
- Apache with `mod_rewrite` + `mod_headers` (or nginx - see `docs/DEPLOYMENT.md` Sec. 3 for the equivalent rules)
- Node/npm only if rebuilding Tailwind CSS locally - not required to run the app
