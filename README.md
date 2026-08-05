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
| **Business day** | Opening/closing stock counts with live variance, cash-up & variance approval |
| **Sales & money** | Multi-line POS-style sale builder, pre-save confirmation preview, printable receipts, void (same-day), expenses, P&L/financial reports |
| **Purchasing** *(Enterprise)* | Suppliers, purchase orders, goods receipts, per-batch cost lots |
| **Locations** *(Enterprise)* | Multi-location stock, transfers between locations |
| **Customers** *(Enterprise)* | Customer records, credit sales, invoicing, returns & credit notes |
| **Tax** *(Enterprise)* | Tax classes, per-line tax, VAT report |
| **Administration** *(Enterprise)* | Multi-user accounts, roles & permissions (RBAC), tenant audit log |
| **Analytics** *(Pro plan)* | Top/lowest performers, dead-stock detection, category breakdown, product lifecycle |
| **Platform** | Notifications, REST API (Bearer-token, tenant-scoped), super-admin control panel for platform operators |

Every enterprise feature is additive and gated by `Tier::feature()` - an SMB tenant's experience and
data shape are completely unaffected by code that exists to serve Enterprise tenants. See
[`docs/ROADMAP.md`](docs/ROADMAP.md) for the invariants this is built on, and
[`docs/SRS-ENTERPRISE.md`](docs/SRS-ENTERPRISE.md) for the full requirements spec.

Plans (`free` / `pro` / `enterprise`, billed via Paystack) are a separate axis from tier (`smb` /
`enterprise`, the shape of the business) - see `src/Helpers/Plan.php` and `src/Helpers/Tier.php`.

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
├── docs/                     # Architecture, roadmap, SRS, deployment, testing, backup/DR
├── logs/                     # App error log (auto-created)
├── public/                   # WEB ROOT - point the server here
│   ├── index.php             # Dashboard
│   ├── login.php / register.php / forgot_password.php / verify_email.php
│   ├── products.php / categories.php / product_units.php / batches.php
│   ├── inventory.php / movements.php / cycle_count.php / stock_intake.php
│   ├── opening_stock.php / closing_stock.php / cash_up.php
│   ├── sales.php / expenses.php / financial.php / reports.php / analytics.php
│   ├── purchase_orders.php / suppliers.php / customers.php / invoices.php
│   ├── locations.php / transfers.php / users.php / roles.php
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
the full gate matrix (12 self-cleaning suites, each creates and tears down its own disposable test
tenant - safe to run against a live database).

## Requirements

- PHP 8.1+ with `pdo_mysql`, `mbstring`, `curl`, `openssl`
- MySQL 5.7+ / MariaDB 10.3+
- Apache with `mod_rewrite` + `mod_headers` (or nginx - see `docs/DEPLOYMENT.md` §3 for the equivalent rules)
- Node/npm only if rebuilding Tailwind CSS locally - not required to run the app
