# Codebase revamp plan: IMS and Customers app

**Status:** proposed, waiting for the owner's approval. Nothing here is started.
**Version:** 2, 2026-10-11. Version 1 was reviewed by an independent reviewer: 34 problems were found and all are taken in (see the review log at the end).

**Inputs:**
- Four read-only maps of the IMS: schema, pages, infrastructure and models (2026-10-11).
- The Customers app's own map, from its session.
- [SYSTEM-TEST-PLAN.md](SYSTEM-TEST-PLAN.md) and [TEST-RUN-1.md](TEST-RUN-1.md).
- [TEST-FINDINGS-LOG.md](TEST-FINDINGS-LOG.md): RV-01 to RV-28, F-001 to F-060, and the "Owner decisions" section.

**Replaces:** the phases in [TAILWIND-REVAMP.md](TAILWIND-REVAMP.md). The Tailwind work is now done page by page inside each module. The brand and colour model in [UI-REVAMP-PLAN.md](UI-REVAMP-PLAN.md) stays.

---

## 0. The approach in one page

1. **No hot-fixes in the old code.** Nobody uses the system yet, so every finding is fixed once, in the new code. Permissions are built once, centrally. The one exception is Phase 0, which protects data and is not a product fix.
2. **Phase 0, test isolation first.** Tests get their own databases and stubbed outside services, so no test can touch real data or real services again (F-041, F-042, CRM-023).
3. **Phase 1, a small kernel in `bizlq/core` 2.0.** It is plain PHP, not a framework. It provides:
   - a front controller and route table;
   - a request context and a clock;
   - one permission guard;
   - per-business settings;
   - an event dispatcher;
   - response objects, an autoloader, sessions, views, forms, uploads and a test harness.

   Both apps use the same kernel.
4. **Phase 2, a bridge.** The old IMS pages keep working on top of the kernel, with no change in behaviour. The dev data is checked for broken rows, which are cleaned up with the owner's approval.
5. **Phase 3, module by module.** Each module is rewritten in one slice: service, data, routes, pages in Tailwind, and tests. The owner's decisions and the fixes for its findings are built in. Modules move in dependency order, in six waves.
6. **Phase 4, the Customers app adopts the kernel.** This runs in its own session, in parallel with the IMS waves. Its integration layer stays intact.
7. **Phase 5, clean-up.** Delete the bridge, old pages, legacy columns and dead tables.
8. **Phase 6, proof.** Run the system test plan again from scratch (run 2), the speed and security tests, the stock corrections, and then a pilot with one real business.

Every piece of work is checked by an independent reviewer, and a set of invariant tests runs on every change (Section 7).

---

## 1. Why a revamp and not repairs (evidence)

| Measure | Today |
|---|---|
| Entry scripts | 68 PHP files in `public/`, each doing its own boot, auth, logic and HTML |
| Session-bound business id | `Tenant::id()` 226 calls in 50 files; `$_SESSION['tenant_id']` 58 uses in about 31 files, including the tests and 4 writes |
| Permission checks | Per page and partly missing: 5 keys never enforced, plus gaps on single pages (RV-01, F-043 to F-045) |
| Feature flags | `Tier::feature` 70 calls, uncached; the layout runs about 20 queries for them on every page |
| Exits | `redirect`, `CSRF::require`, `Permission::require`, `Crm::notFound`, `Database` connect all exit mid-request |
| Clocks | PHP `date()` and SQL `NOW()`/`CURDATE()` mixed; database time zone never set (RV-18) |
| Shared writes | `financial_ledger` 3 writers, `stock_by_location` 4, `tenants` 4 models plus pages |
| Money truth | Revenue stored in 3 places; P&L and export disagree once a return exists (RV-06) |
| Quantities | Computed to 4 decimals, stored to 2 (RV-03) |
| Settings | A `settings` table nobody reads; config piled onto `tenants` columns |
| Borrowed sessions | The API and the job runner write `$_SESSION['tenant_id']` to borrow a context; order confirm relies on the signed-in session |
| Design | 50 of 57 pages on the raw palette (about 2,430 classes, 76 inline styles) |

Each repair to the old code would touch the same 50 files again. The structure itself is the cause of most findings.

---

## 2. Ground rules for all new code

These rules apply to every line written in the revamp. Each is checked by a test where a test is possible.

1. **The ledger is the truth for stock.** Days, counts and screens only control who may change stock and when. Stock changes only through the Stock module's posting API. Every movement carries its location, Main included.
2. **Money is integer kobo.** Arithmetic is in integers, never floats. Rounding is half-up and happens only at the defined points in Section 3.11. Each line is rounded, and totals are the sum of the rounded lines.
3. **Quantities have 4 decimals.** They are stored as DECIMAL(14,4) and held in PHP as scaled integers (ten-thousandths), not floats.
4. **No globals in modules.** Code reads the business, user, settings and time from the `Context` it is given. Inside `src/Modules` there is no `$_SESSION`, no `Tenant::id()`, no `date()`, `time()`, `NOW()` or `CURDATE()`.
5. **No exits.** Handlers return a `Response`, and services throw typed exceptions. Inside modules there is no `exit`, `die` or `header()`, and no call to the old exit-based helpers.
6. **One permission guard,** called by the router for each route and by services for each action (Section 3.5).
7. **Every variable business rule is a setting** with a declared default. Defaults keep today's behaviour unless the owner decided otherwise (Section 3.6).
8. **One owner per table.** Only the owning module writes a table, and other modules call its API (Section 3.7).
9. **Transactions use `Database::transaction(fn)`,** with savepoints. A posting primitive checks that a transaction is open and throws if not. Locks are taken in a fixed order (3.8).
10. **Every query is scoped to the business.** Isolation tests prove it for every repository. The few deliberately cross-business queries are on a named list (3.7).
11. **Front end rules:**
    - in-app dialogs only, never `alert`, `confirm` or `prompt`;
    - Alpine components are registered, never inline object expressions;
    - strict CSP with a nonce;
    - no CDN.
12. **House style:** code comments are one line of 7 to 10 words, LF line endings, no em dashes in docs, and docs that match the code.

---

## 3. Target architecture

### 3.1 The life of a request

```
Apache rewrite (unknown path)  ->  public/app.php (front controller)
  -> Kernel: strip the base path, load config, start error handling, pick the session kind
  -> Router: match method + path  ->  Route { handler, auth, ability, csrf, feature, flags }
  -> Middleware, in this order:
       session + idle timeout -> signed in? -> revalidate hook (CRM) -> active user?
       -> email verified / 2FA enrolment (unless the route is exempt)
       -> business access: paid, trial, read-only, expired (unless exempt)
       -> feature on for this plan? -> route ability -> CSRF (unsafe methods) -> rate limit
       -> idempotency key (marked routes)
  -> Context built once: business, user, role, abilities, settings, clock, request id, CSP nonce
  -> Session closed early on read-only routes, so other tabs are not blocked
  -> Handler(Request, Context) calls module services  ->  returns Response
  -> Kernel sends the security headers once (one CSP for the route, one nonce),
     saves the session, writes the access log with time and query count
```

There are four kinds of route, set by the `auth` field:
- `public`: the order page, health, login, the landing page.
- `user`: any signed-in user, with no ability needed. Examples: the dashboard shell, the security page, logout, the notifications drawer, the plan page.
- `ability`: a named ability is required.
- `signed`: server-to-server calls (the internal API). These use the same pipeline without a session.

Route flags replace today's `basename(PHP_SELF)` lists:
- `skip2fa`: for security and logout.
- `skipPaywall`: for upgrade, initiate, callback, logout, `sso/authorize` and customer lookup.
- `readOnlyAllowed`: for unsafe routes that still work for an expired business, such as billing and export.

### 3.2 Kernel pieces (in `bizlq/core` 2.0)

| Piece | What it does | Replaces |
|---|---|---|
| `Kernel`, `Router`, route table as data | Front controller, base-path stripping, path parameters, a route per method, route flags | 68 entry scripts, `basename(PHP_SELF)` checks |
| `Url` | Builds links from route names and parameters | 177 `BASE_URL` concatenations |
| `Request`, `Response` (html, redirect 302/303/308, json, csv stream, file, 402, 403, 404) | Handlers return a value; nothing exits | `redirect()`, `jsonResponse`, `die`, `exit` |
| `Context` (immutable), `Context::system(businessId, clock)` for jobs and the CLI | Business, user, abilities, settings, clock, business date, request id | `Tenant::id`, `$_SESSION`, borrowed sessions |
| `Clock` interface, `SystemClock` (Africa/Lagos), `FixedClock` | One source of time; tests can freeze it | `date()`, `time()`, `NOW()`, `CURDATE()` |
| `Guard` | One permission decision point, with limits and an implication map (3.5) | `Permission::require` per page, `SsoModel` copy |
| `Settings` | Typed per-business settings, declared by modules, cached per request (3.6) | `tenants` columns, unused `settings` table, constants |
| `Events` | Synchronous dispatcher; listeners run inside the transaction; an after-commit queue flushed on the outermost commit (3.8) | Inline `FeedModel::record`, `AuditModel::log`, `JobModel::enqueue` |
| `Session` | Hardened start, regenerate, destroy, idle timeout, strict mode, Secure behind a trusted proxy, early close | `Auth::start`, `SuperAdminAuth::start`, the CRM's copy (CRM-015) |
| `Csrf` | Form field plus header token for fetch, string-checked | IMS `CSRF` (F-048) |
| `Database` | The existing core class, plus new work: sets the session time zone to `+01:00` on connect; retries a deadlocked transaction at the outermost level only; counts queries and times them | IMS `Database`, RV-18 |
| `Form` | Validation rules, error messages, keeping old input after a failed post | Hand-written checks in 79 forms |
| `Upload` | Type sniffing, size limits, safe names, storage outside the web root, image re-encoding | Two upload copies (products, receipts) |
| `Idempotency` | A one-time key per form; a repeated submit returns the first result instead of posting twice | Nothing today; a double-clicked sale posts twice |
| `View` | PHP templates, layouts with slots, escaping by default | `renderView` + `extract` + `ob_start` |
| `ui_*` components, `AppShell`, `AuthShell`, `PrintDocument` | One component library for both apps (3.9) | Two diverged `components.php`, two icon registries |
| Autoloader (PSR-4) | `Ims\` and `Crm\` namespaces | `glob()` of every model and helper on each request |
| `Testing` | Test database guard, business and user factories, HTTP and in-process kernels, fixed clock, stubs for mail, Paystack and the other app, the large data generator | Hand-written fixtures in the dev database |
| `RateLimiter`, `Csv` (safe cells), `NonceStore` (database) | Generic helpers both apps already copy | App-local copies |
| Static reset hook | Clears every per-request cache when a new Context starts (tests, jobs) | Ad hoc `flush()` calls |

The app supplies the hooks: route tables, the ability catalogue and implication map, setting declarations, the revalidate hook (CRM), the access-state rules (IMS plans), the nav, and error copy.

There is **no DI container.** Each app has one small factory that builds its services. Services are plain classes, their methods take `Context` first, and data access stays in plain repositories.

**Deferred:** the shared migration runner (both runners work; Phase 5), and supervisor approvals at the till (they wait for owner decision 11.1).

### 3.3 IMS code layout

```
ims/
  public/app.php                 front controller (old *.php files stay until their module moves)
  public/router.php              router script for the php -S test server
  src/Kernel/                    app hooks: routes.php, access rules, nav registry, factory
  src/Modules/<Module>/
    <Module>Service.php          use cases; takes Context; enforces abilities and settings
    <Thing>Repository.php        SQL only; business id always a parameter
    Http/<Thing>Handler.php      Request + Context in, Response out
    views/*.php                  Tailwind templates built from ui_* components
    module.php                   routes, abilities, settings, tables owned, nav items, listeners
  tests/                         new suites (unit, module, http, invariants, concurrency, architecture)
```

**Modules:** Identity, Settings, Platform, Catalog, Locations, Tax, Stock, Finance, Day, Customers (AR), Sales, Returns, Expenses, Cash-up, Reports, Purchasing, Orders, Notifications, Billing, Integration, Api, SuperAdmin, Public.

The module boundaries follow the models map. They break its five module-level cycles as follows:
- Per-location stock belongs to Stock. Locations keeps only the master list.
- `user_locations` belongs to Identity.
- Credit notes belong to AR.
- Integration sends a "link CRM id" command to Sales and AR instead of writing their tables.
- Notifications reads Stock data through query interfaces.

### 3.4 Context, clock and business date

- The kernel builds the `Context` once per request with three queries: the business row, its settings, and the user's role with abilities. Everything else reads from it.
  - The layout's 20 or so `tenants` queries become zero.
  - `Tier::feature` becomes `$ctx->feature('batches')`, keyed to the context's own business. This fixes the case where a model is given one business id but checks features against the signed-in session (models map, fact A).
- Jobs, the CLI, the public API and the order page build `Context::system($businessId, $clock)`, or a context for the API token. No code writes `$_SESSION` to borrow an identity.
- **Business date:**
  - With Day mode on, the business date is the date of the open day, even after midnight.
  - With Day mode off, it is the calendar date from the clock.
  - Every sale, return, ledger row, cash-up and report uses the business date, never the calendar date. That includes VAT periods: a sale at 00:30 on 1 February, made while the 31 January day is still open, belongs to January.
  - Services ask `$ctx->businessDate()`.
- **During the bridge:** the old `Tenant::id()`, `Auth` and `Permission` read the current `Context` first. This is a temporary shim, deleted in Phase 5.

### 3.5 Authorization: one guard

**API:**
- `$ctx->can('sales.void')` returns a yes or no.
- `$ctx->authorize('sales.void')` throws `Forbidden`, which the kernel turns into a real 403 and an audit row (F-047). Services call `authorize` before they open a transaction, so the denial is never inside a rollback.
- `$ctx->limit('sales.discount')` returns the role's limit, such as a maximum percentage.

**Where the guard runs:**
- The router checks each route's declared ability.
- Services check again for each action, because the same service is called from pages, the API, the order page and jobs.
- The sidebar and buttons read the same abilities, so a user never sees a button they cannot use.

**Storage:**
- The ability catalogue is declared in each `module.php` and synced to `permissions` by migration.
- `role_permissions` gains a `limits` JSON column.
- Owner becomes a real system role on every business. Users still on the legacy `tenant_admin` row are given the Owner role first; the `users.role` column is dropped in Phase 5.

**During the bridge:** old pages still call `Permission::require('inventory.manage')` and the other old keys. The shim maps each old key to its new abilities, and each role's new abilities are seeded from its old keys. Nobody gains or loses access until their module moves.

**Implication map** (one list, used by both apps):
- every `*.manage` implies the matching `*.view`;
- `expenses.manage` implies `expenses.record`;
- `cash.approve` implies `cash.count`;
- `day.close` and `day.open` include posting that day's counts;
- `crm.manage` implies `crm.view`.

**Access state** (paid, trial, read-only, expired) is decided by the guard as well:
- An expired business becomes read-only. Viewing and exporting stay allowed; changes are refused, except routes flagged `readOnlyAllowed` (RV-19).
- The sign-in contract with the Customers app knows only `active`, `trial` and `expired`. Read-only is sent as `expired` until both apps agree a contract change.
- Whether the Customers app also gives read-only access after expiry (today it answers 402 on every page, CRM-021) is a joint decision, raised with its session in Phase 4.

**Proposed ability catalogue** (owner to confirm):

| Area | Abilities |
|---|---|
| Catalog | `products.view`, `products.manage`, `prices.manage` |
| Stock | `stock.view`, `stock.adjust`, `stock.count`, `stock.receive`, `transfers.manage` |
| Day | `day.open`, `day.close`, `day.reopen` |
| Sales | `sales.record`, `sales.view_all` (others' sales), `sales.void`, `sales.discount` (limit), `sales.price_override` (limit), `sales.below_cost` |
| Returns | `returns.create`, `returns.writeoff` |
| Customers and credit | `customers.view`, `customers.create`, `customers.manage`, `payments.record`, `credit.sell`, `credit.override` |
| Orders | `orders.manage` (confirm, cancel), `orders.settings` |
| Money | `cash.count`, `cash.approve`, `expenses.record`, `expenses.manage`, `financials.view` (cost, profit, margin, stock value), `reports.view` |
| Purchasing | `purchasing.manage`, `suppliers.manage` |
| Tax | `tax.manage` |
| Admin | `settings.manage`, `users.manage`, `billing.manage`, `audit.view`, `api.manage`, `locations.manage` |
| Customers app | `crm.view`, `crm.manage`, `crm.export` (CRM-005) |

`crm.export` is also added to the list the IMS sends at sign-in (`SsoModel::PERMISSIONS`), or the Customers app would never receive it.

**Cost figures:** anything that shows cost, margin, profit or stock value needs `financials.view`, on every page that shows it (products, inventory, reports, dashboard), not only on the report pages.

**Proposed default roles.** Defaults keep today's access where today's access is right:

| Role | Abilities |
|---|---|
| Owner | All abilities. `day.reopen` is Owner-only by default. |
| Manager | All except `billing.manage`, `users.manage`, `settings.manage`, `api.manage`, `day.reopen`. Discount and price-override limits set by the Owner. |
| Cashier | `sales.record`, `customers.view`, `customers.create`, `credit.sell`, `cash.count`, `day.open`, `day.close`, `stock.view`, `products.view`, `crm.view`, `orders.manage` (the owner added it on 2026-10-21 so cashiers can confirm online orders). Discount limit 0. |
| Accountant | `financials.view`, `reports.view`, `expenses.manage`, `customers.manage`, `payments.record`, `cash.approve`, `sales.view_all`, `stock.view` |

The Owner can copy a role and edit any role except Owner.

### 3.6 Settings

**Storage:** one table, `tenant_settings (tenant_id, key, value JSON, updated_by, updated_at)`. The dead `settings` table is dropped.

**What moves into settings:** only rules an admin chooses.
- From `tenants`: `operating_mode`, `period_lock_date`, `cash_variance_threshold`, `require_2fa`, `orders_enabled`, `order_intro`.
- From `notification_prefs`: the switches and the email address.

**What does not move:**
- `order_slug` needs a platform-wide unique index and a lookup across businesses. It becomes a unique column in an Orders-owned `order_pages` table.
- `crm_enabled` is integration state, switched by the super-admin and joined in feed queries. It stays with Integration.
- The `*_last_sent` throttle dates are machine state. They go to a Notifications state table, because in settings they would write an audit row every day.
- Plan and tier stay on `tenants`, owned by Billing.

**During the bridge:** until Phase 5, the Settings module writes both the new table and the old column for every moved key. The old pages keep reading their columns and stay in step, with no edits to old code.

**Declaration:** each module declares its settings with a key, type, default, allowed values, the ability needed to change it, and a help line. `Settings` validates on save, writes an audit row with the before and after values, and serves typed values through the context.

**Page:** one Settings page with a section per module, built from the declarations. The main business's Owner sees every section. Other users see only the sections their abilities allow.

**Settings from the owner's decisions:**

| Setting | Default | Resolves |
|---|---|---|
| Prices include VAT (service providers) | off | RV-07 |
| Business day: on or off; an open day trades past midnight until closed | on | RV-11, RV-25 |
| Day-close counts optional; blank means "not counted" | on | RV-23 |
| Mode after upgrading to Enterprise | asked at upgrade | RV-26 |
| Discount and price override: limits per role (in the guard) | Owner and Manager; Owner sets limits | RV-12 |
| Refund on a later day for small shops | on | RV-15 |
| Costing method: product cost price, FIFO, or weighted average | product cost price; **FIFO for businesses where FIFO runs today** (purchasing on) | RV-17 |
| Enforce customer credit limits | on | RV-13 |
| Damaged returns: back to stock or written off, chosen per return | ask on each return | RV-14 |
| Payment methods taken, and the opening float | cash, POS, transfer; float 0 | RV-04, RV-05 |

**Proposed further settings** (today hard-coded; owner to confirm):

| Setting | Default |
|---|---|
| Selling below zero stock | blocked |
| Selling below cost | needs `sales.below_cost` |
| Void window | same business day |
| Back-dated sales | not allowed |
| Return window | none |
| Invoice terms | none |
| Document number prefixes | INV, CN, RET, RCP |
| Expense categories | an editable list, seeded with today's 7 |
| Ageing buckets | 30, 60, 90 days |
| Reorder window and cover | 30 and 14 days |
| Near-expiry and renewal reminders | 30 and 7 days |
| Order page limits | today's values |
| Cash variance threshold | today's value |
| Blind cash count (the counter does not see the expected figure first) | on |

### 3.7 One owner per table

Every one of the 65 tables gets exactly one owning module, listed in that module's `module.php`. An architecture test fails the build on any SQL write to a table outside its owner.

| Owner | Tables |
|---|---|
| Identity | `users`, `roles`, `role_permissions`, `permissions`, `user_locations`, `user_recovery_codes`, `email_verifications`, `password_resets`, `user_prefs`, `super_admins` |
| Settings | `tenant_settings` |
| Platform | `tenant_audit_log`, `super_admin_audit_log`, `jobs`, `rate_limits`, `schema_migrations` |
| Billing | `tenants` (plan, tier), `payments`, `upgrade_sessions`, `tier_snapshots`. Registration creates the business row through `Billing::openBusiness`; the super-admin overrides go through Billing too. |
| Catalog | `products`, `categories`, `product_uoms`, `product_barcodes` |
| Locations | `locations` |
| Tax | `tax_classes` |
| Stock | `inventory`, `stock_by_location`, `stock_movements`, `cost_lots`, `sale_cost_lots`, `batches`, `sale_batches`, `stock_transfers` |
| Finance | `financial_ledger`, `document_sequences` |
| Day | `business_days`, `opening_stock_records`, `closing_stock_records` |
| Customers (AR) | `customers`, `invoices`, `customer_payments`, `credit_notes` |
| Sales | `sales`, `sale_items`, `sale_payments` |
| Returns | `returns`, `return_lines` |
| Expenses | `expenses`, `expense_categories` |
| Cash-up | `cash_ups`, `cash_up_approvals`, `cash_movements` |
| Purchasing | `suppliers`, `purchase_orders`, `po_lines`, `goods_receipts`, `grn_lines` |
| Orders | `orders`, `order_lines`, `order_pages` |
| Notifications | `notification_state` |
| Integration | `integration_feed`, `integration_state`, `integration_failures`, `integration_nonces`, `sso_codes`, `sso_sessions`, the business's `crm_enabled` flag |
| Api | `api_tokens` |

**Deliberately cross-business queries** (the only ones allowed, each with a test):
- the feed page and snapshot for the other app;
- API token lookup;
- order page lookup by slug;
- SSO code and session lookup;
- super-admin reports;
- the job runner's list of businesses.

### 3.8 Transactions, locks and events

**Use cases:** each use case is one `Database::transaction`. Inside it, the service calls the posting primitives (`Stock::post`, `Ledger::post`, `AR::invoiceFor`, `Sequences::next`) and dispatches domain events, such as `SaleRecorded`, `SaleVoided`, `ReturnRecorded`, `CustomerSaved`, `StockAdjusted`, `SettingChanged`.

**Inside the transaction:**
- The audit row for any action that changes money, stock or access is written here, so it commits or rolls back with the action. Today it is written after commit and can be lost.
- The integration feed pointer is written here (outbox pattern).
- Email jobs are queued here as database rows.

**After commit:** side effects outside the database, such as HTTP calls, are queued in `Database` and run when the outermost transaction commits. Entries queued inside a savepoint that rolls back are dropped. This works the same for requests, jobs and the CLI.

**Denials** are checked before any transaction opens and written straight away.

**Locks.** Every check-then-write runs under `SELECT ... FOR UPDATE`, or a guarded update, on the row it protects:

| Row | Protects |
|---|---|
| Business day | Sales, returns and order confirms take a shared lock; close and reopen take an exclusive lock. Nothing posts to a closed day (F-059). |
| Product stock rows, in ascending product id | Stock checks and posting, transfers included (F-053) |
| Location stock rows | Per-location stock |
| Customer | Credit limit |
| Sale | Void and returns: no over-return (F-051); void refused once a return exists (F-050) |
| Invoice, credit note | Applying payments and credit |
| Purchase order | Over-receipt |
| Cash-up | Count and approval |
| User rows of the Owners | Deactivating or removing an Owner never leaves zero active Owners (F-061) |
| Payment | Plan grant (RV-08) |
| Sequence | Document numbers, taken last in the transaction |

**Lock order,** always: business day, product rows (ascending id), location rows, customer, sale, invoice, sequence. A deadlock or lock timeout retries the whole transaction up to twice, at the outermost level only. After a deadlock the database has already rolled everything back, so retrying a savepoint would hide the real error.

### 3.9 Views and front end

- **One library** of `ui_*` components in core, used by both apps:
  - Shells: `AppShell`, `AuthShell`, `PrintDocument`.
  - Layout and content: page header, panel, stat, data table (sorting, numeric alignment, empty row, mobile scroll), pagination, filter bar with date range, tabs, badge with status maps, empty state, alert and callout, description list, stepper.
  - Forms: field, input, select, money input, date input.
  - Domain pieces: modal, CRUD list, bulk quantity table with a reason row, line-item builder, payment form, location picker, permission grid, chart panel.
- **Styling:** semantic tokens only. The raw palette is removed from the Tailwind config at the end, so a stray `slate-` class fails the build.
- **CSP:**
  - Each route has its own policy.
  - Old pages keep `style-src 'unsafe-inline'` for their 76 inline styles until Phase 5; new routes do not need it.
  - A test asserts exactly one CSP header per response, from Phase 2.
- **Alpine:** components are registered in `components.js`, never as inline objects. A test refuses expressions the CSP build cannot evaluate. Chart.js loads only on pages with charts.
- **Mobile:**
  - Every page is checked at 360 px and 1366 px.
  - No sideways scroll.
  - Primary actions stay reachable on phones; the order page lesson is built into the components.
- **Order page:** the hand-written `order.css` (1,383 lines) becomes utilities and components.
- **Dialogs:** the in-app dialog moves into the component layer.

### 3.10 URLs, the strangler and frozen paths

**New routes** use clean paths, such as `/sales`, `/sales/{id}` and `/sales/new`. They avoid the names of existing folders (`api`, `payments`, `webhooks`, `sso`, `superadmin`), so Apache's directory rule never captures them. The router strips the base path, because the dev copy runs under `/ims/public`.

**When a module moves,** its old page becomes:
- a 301 redirect for GET;
- a 308 redirect for POST, which keeps the method and the body.

**Frozen paths** are never redirected. Their file becomes a one-line include of the kernel, so the URL stays byte-identical. Request signatures include the path, and signed clients may not follow redirects. The frozen paths are:
- in the IMS: `api/internal/v1/*`, `sso/authorize.php`, `logout.php?return=`, `webhooks/paystack.php`, `api/v1.php`;
- in the Customers app: `customer.php?id=`, `sso/callback.php`, `api/v1/customers/lookup.php`, `logout.php?continue=1`.

**Logout:**
- Inside the IMS, sign-out is a POST with a token.
- The Customers app signs users out with a plain link to `logout.php?return=`, which cannot carry a token. That link, with an allowlisted `return` only, shows a "Sign out of both apps?" page with one button that posts. There is no script and no automatic submit.
- The Customers app session is told before Wave A.

**Shared state between old and new pages.** These must match exactly, so a user moving between the two never notices:
- the session cookie name and parameters, and the idle-timeout key;
- the CSRF token key and field name;
- the flash key.

**Bridge rules:**
- The old bootstrap is split into a load step and a boot step, so a kernel page never sends a second header or nonce.
- Static caches (`Permission`, `Crm`, `Tier`, the CSP nonce) are reset whenever a new Context starts.
- New handlers never call old exit-based helpers; the architecture test enforces it.

**Order page:** the `/o/<slug>` rewrite becomes a kernel route.

### 3.11 Figures and precision (decided once, in code next to the query)

All arithmetic is in integer kobo and scaled-integer quantities.

**Order discount:**
- The order discount is shared over the lines with core `Money::split` (largest remainder), weighted by each line's amount after its own line discount.
- No share is negative, none exceeds its line, and the shares add up to the discount exactly. This fixes F-049.
- The split happens before tax, in both VAT modes.

**VAT:**
- *Added on top (default):* line tax = round(line net × rate / 100). Gross = net + tax.
- *Included in the price (setting):* line tax = round(line gross × rate / (100 + rate)). Net = gross − tax. The customer pays exactly the shelf price, which the FCCPC rule requires.

**Returns:** refunds are computed cumulatively. "Returned so far" is the quantity returned so far ÷ the quantity sold.
- *Exclusive mode:* refund net and refund tax are each "returned so far" × the original line figure, rounded, minus what was already refunded.
- *Inclusive mode:* the same is done for gross and tax, and net = gross − tax. Rounding net and tax separately could drift a kobo from the gross share. For example, gross 1,001 for 3 units at 7.5% has tax 70; returning 1 must refund 334, not 310 + 23 = 333.
- Restored cost of goods is cumulative in the same way.
- Refunds can never exceed what was charged (RV-16), and the last unit returned ends exactly on the line totals.
- *Write-off return* (RV-14): revenue and tax are reversed and the stock is not restored. The cost stays booked, because the goods are gone. Write-offs are reported separately through `returns.disposition`.
- A sale with any return cannot be voided; the rest is returned instead (F-050).

**Costing:**
- *Product cost price:* cost of goods = quantity × the product's cost price at the time of sale.
- *FIFO:*
  - Every stock-in creates a lot: receipts, intake, positive adjustments, count gains and restocked returns. This fixes F-055.
  - The lot's cost is the cost entered, or the product cost price if none is given. A restocked return uses the original line's unit cost.
- *Weighted average:*
  - New average = (on hand × average + quantity in × cost in) ÷ (on hand + quantity in).
  - If on hand is zero or below, the new average is the incoming cost. This avoids a division by zero and negative weights.
  - Positive adjustments and count gains come in at the current average; restocked returns at the original unit cost.
  - The average is stored on the Stock-owned `inventory` row, under its lock, to 4 decimals of a kobo. Cost of goods is rounded per line.
- *Stock-ins without a purchase order* (intake, adjustments) capture a unit cost whenever FIFO or average is on, for small shops as well. The default is the product cost price.
- *Changing the method:*
  - Allowed only when no day is open, or at a period lock.
  - All remaining lots are closed first, with an audit row, before anything new opens.
  - Then one lot per product opens, for its stock on hand at its cost under the old method: the average if leaving average, the product cost price if leaving simple mode, the remaining lots' weighted cost if leaving FIFO.
  - A product with zero or negative stock opens no lot.
- *Migration:* businesses where FIFO runs today (purchasing on; 28 lots exist) are set to FIFO, so their figures do not change.

**Units of measure:**
- The base unit must be the smallest unit sold. Every other unit is a whole number of base units (a carton = 12 pieces, factor 12).
- A fraction such as 0.0833 cannot be entered. This removes residue such as 12 × 0.0833 = 0.9996 (F-060).
- The migration checks the one existing unit row and flags any factor below 1 for the owner.

**Margin and markup:** "margin" is gross profit ÷ revenue everywhere. Markup is labelled as markup (F-056).

**Money reports:**
- Totals (P&L, dashboard tiles) come from `financial_ledger`, which returns already correct (RV-06).
- Breakdowns (by product, category, location, cashier, tax) come from sale lines minus return lines.
- An invariant checks that, for any date range, the breakdown adds up to the ledger total.
- Ledger rows gain `location_id`, for a P&L per location.
- Uncategorised products appear as "Uncategorised" (F-057).

**Expected cash at cash-up,** for one drawer and one business day:
- opening float
- \+ cash taken for sales, as the amount applied to the bill, not the amount handed over (5,000 handed over for a 3,500 bill counts as 3,500)
- \+ cash received from customers at that drawer (`customer_payments.location_id`)
- \+ pay-ins
- − cash refunds
- − expenses and supplier payments paid from the drawer
- − cash drops to the safe or bank

Refunds can be paid by cash, POS, transfer or credit note, and customer payments by every tender type. The count is blind by default (setting).

**Expected stock at day close:**
- The expected figure is the stock on hand under the product lock at the moment the close is saved. That is the `balance_after` of the product's last movement by id, worked out at save time, not when the page renders. It cannot count the opening twice, which was RV-02.
- Per location, it is the sum of that location's movements. Every movement carries its location, including Main and transit.
- Any window over movements is bounded by movement id, never by time, because many movements share the same second.

**Document numbers:**
- Numbers are per business and kind, from `document_sequences`.
- A number is taken with `INSERT ... ON DUPLICATE KEY UPDATE next = LAST_INSERT_ID(next + 1)`. This is safe even for the first document, and it is taken last in the posting transaction.
- A rollback returns the number, so there are no gaps and no duplicates (F-052).
- The migration seeds each sequence from the highest existing number.
- Sales gain a per-business receipt number (`RCP`), which NRS e-invoicing (RV-27) will need later.

---

## 4. Schema changes

**Rules for every change:**
- Every change is a numbered migration.
- Each migration is tested on a fresh test database built from zero, then on a copy of the dev data, before it runs on dev.
- Expand changes come first; contract changes (drops) come in Phase 5.
- A backup is taken before each migration on dev, because MariaDB schema changes are not transactional.

| # | Change | Why |
|---|---|---|
| S1 | All stock quantity columns become DECIMAL(14,4); `reorder_level` too. Runs early, while tables are small (each table is rebuilt). | RV-03 |
| S2 | `sale_payments` (sale, method: cash, POS, transfer, card, credit, other; amount applied; reference). Credit becomes a tender type; `sales.payment_type` is dropped later. `order_ref` is filled from orders; `payment_method` and `payment_ref` are dropped once the feed reads tenders. `returns.refund_method` and `customer_payments.method` widen to every tender type; `customer_payments.location_id`. `sales.receipt_number`. | RV-04, F-052, feed fields |
| S3 | `tenant_settings`; `order_pages` (unique slug); `notification_state`; `user_prefs`; drop `settings` | 3.6 |
| S4 | `document_sequences`, seeded from existing numbers | F-052 |
| S5 | `role_permissions.limits` | RV-12 |
| S6 | `expenses.paid_from` (drawer or bank), `expenses.location_id`, input tax amount and recoverable flag on expenses; `expense_categories` replaces the ENUM; `cash_movements` (pay-in, drop) | RV-05, RV-28 |
| S7 | `business_days.opened_at` / `closed_at` drive the business date. A stored generated column `open_flag = IF(status='open', 1, NULL)` with `UNIQUE(tenant_id, open_flag)` allows one open day per business, because MariaDB has no partial unique index. | RV-11, RV-25 |
| S8 | `returns.disposition` (restock or write-off) | RV-14 |
| S9 | `tax_classes.kind` (standard, zero-rated, exempt). Fixed assets are recorded as expenses with an asset category and recoverable input tax; a fixed-asset register is out of scope. | RV-28 |
| S10 | Business id first in the unique keys of `inventory`, opening and closing records, `product_uoms`; add it to `user_recovery_codes` | Isolation |
| S11 | A Main location for every business, created now and at registration (today 1 row for 8 businesses). `location_id` on every stock movement and ledger row, Main included. Transit is a transfer reference, not location 0 or a NULL marker. | RV-03, 3.11, F-053 |
| S12 | Foreign keys inside each module only (parent to child, business-aware). Each parent gets a unique `(tenant_id, id)` index for them. Today's hard deletes of expenses, locations and users become soft deletes (F-058). Runs only after the Phase 2 orphan clean-up. | Integrity without coupling |
| S13 | The composite indexes from the schema map, plus `order_lines(tenant_id, product_id)` for open-order holds. Drop the 18 redundant indexes: 7 single `idx_tenant`, `stock_movements.idx_tenant`, the duplicate payments reference, 9 pre-tenancy ones. Rewrite `DATE(col)` filters as ranges. | Speed, RV-24 |
| S14 | `cash_ups.location_id` NOT NULL, pointing at Main by default, so the unique key holds (needs S11) | Integrity |
| S15 | `stock_movements.reference_type` required; legacy 'opening'/'closing' rows tagged `legacy`, their values kept but never written | Traceable ledger |
| S16 | Integration: ack links carry the business id; a feed epoch (generation id) in `changes`; an erasure event (`customer.upserted` with phone null). All are additive contract changes, agreed with the Customers app; the IMS accepts the new fields first, then the Customers app sends them. | RV-21, CRM-002, CRM-006, CRM-007 |
| S17 | Phase 5: drop the 41 `*_legacy_naira` columns after `money_totals.php` matches and the owner signs off; drop `users.role` after every user has a `role_id` and `SsoModel` no longer reads `role` | Clean-up |

---

## 5. Phases

### Phase 0: safe tests (before anything else)

1. **Separate test databases** `ims_test` and `crm_test`.
   - `DB_NAME` and the other database settings change from a plain `define` to one that an environment variable can override, but only when `APP_ENV` is not production.
   - The core `Testing` guard refuses to run unless the name ends in `_test` (F-041, F-042, CRM-023).
2. **No dev-host tests.** The router script for `php -S` comes now, not in the bridge. Every HTTP test runs against a test server on the test database. That includes `_http_e2e.php`, the browser tools (smoke, CSP check, sales parity, location sale) and the demo business script, none of which may drive the Apache dev host.
3. **Stubbed outside services.** Under `APP_ENV=test`, mail goes to a file, Paystack and the other app go to stubs, and the job runner's `--reconcile` and `--notify` cannot reach the real services.
4. **Fresh database each run.** The test database is dropped and rebuilt from the migrations on every run. This also proves the migrations build a working database from zero.
5. **Clean suites.** The existing suites stop deleting global rows (rate limits, circuit state, the feed watermark) and clean only what they create.
6. **Scheduler kept apart.** The Customers app's scheduled pull keeps reading the dev IMS only. This is recorded in `TESTING.md`.
7. **Baseline.** The 22 gate suites, the plan suites and the browser sweep run green on the test databases. That run becomes the baseline.
8. **Characterisation tests** for behaviour that is correct today: sale arithmetic, the VAT report, isolation, ledger consistency, the integration contract. Moving a module must not change these results.

Exit: every suite runs on `*_test` only, and a deliberate attempt to point a suite at `ims_db` or at a real outside service is refused.

### Phase 1: core 2.0 kernel

1. **Build the kernel** pieces in Section 3.2, in `core/`, each with its own tests in `core_scenarios.php`. The API is agreed with the Customers app's session before coding.
2. **Settle the four divergences** between the IMS and core:
   - `Sanitize` money and decimal;
   - `e(?string)`;
   - the components;
   - the CSP policy.
3. **Large data generator:** one heavy business (10,000 products, 100,000 sales, returns, transfers) plus noise businesses. Query budgets are measured from Wave B on.
4. **Phone rules:** the core `Phone` changes (CRM-011, CRM-017) with their vectors. This is a deliberate behaviour change in both apps, tested in both.
5. **Release 2.0.0** and vendor it into both apps with `update-core.php`. `check-lock.php` must pass, and a new IMS test checks the vendored tree hash.

Exit: core gate green; both apps pass their suites on core 2.0, with the Phone change as the only intended difference.

### Phase 2: IMS bridge (no behaviour change)

1. **Split `bootstrap.php`** into a load step (config, autoloader) and a boot step (headers, session). The models and helpers glob is replaced by the autoloader.
2. **Front controller.** `public/app.php` and the Apache rule send only unknown paths to it, so the old pages are still served directly.
3. **Shims:**
   - `Tenant::id()`, `Auth` and `Permission` read the current `Context` first;
   - old permission keys map to the new abilities;
   - `Tier::feature` and `Plan` read through the per-request cache.
4. **Database and CSP:** the core `Database` replaces the IMS copy and sets the time zone to `+01:00` on connect (RV-18); Nigeria has no daylight saving, so a fixed offset is exact. The one-CSP-header test goes in.
5. **Dev data check:** a report of orphan rows, legacy snapshot movements and negative balances on a copy of the dev data. The owner approves the clean-up, which must finish before S12 and S14. The RV-22 stock correction itself still waits for a physical count (Phase 6).
6. **Baseline re-run:** all baseline tests must give identical results.

Exit: baseline and characterisation tests pass, the browser sweep is unchanged, and the orphan report is cleared.

### Phase 3: modules in six waves

A wave starts when the modules it depends on are merged. Modules marked with the same step run in parallel in separate worktrees; a later step waits for the earlier one.

Each module delivers:
- its service, repository, routes and pages in Tailwind;
- its abilities and settings;
- its tests;
- redirects from its old pages;
- the findings it closes, each with a test that fails on the old code and passes on the new.

| Wave | Step | Module | What gets built in | Closes |
|---|---|---|---|---|
| A | 1 | **Identity** | Users, roles, ability catalogue, guard with limits and implications, Owner role on every business, old-key mapping; login, 2FA, registration, verify, forgot and reset as services; CSRF on every form; one login path; logout as in 3.10; super-admin sign-in on the kernel | RV-01 (the guard), RV-20, F-043, F-044, F-045, F-047, F-048 |
| A | 1 | **Settings** | Table, declarations, Settings page, dual-write of moved keys | Owner decision: settings page |
| A | 1 | **Platform** | Audit inside the transaction, with an explicit business id, for every plan; jobs with a handler registry; rate limiter; health; mailer; `AppShell` with nav registry; components; error pages; the **feed outbox listener**, so sales and customers keep feeding the other app from the first move on | Audit gaps |
| B | 1 | **Catalog** | Products, categories, units (whole factors), barcodes, images; cost price edited simply on the product; cost and margin only with `financials.view`; margin and markup labelled | RV-17 (simple cost), F-056, F-060 |
| B | 1 | **Locations** | Location master; a Main location for every business | Stock and Locations cycle, S11, S14 |
| B | 1 | **Tax** | Tax classes with kinds, rate resolution; the VAT and discount calculation in a pure pricing class | RV-07 (calculation), RV-28 |
| C | 1 | **Stock** | Single writer of the stock tables; scaled-integer quantities; location on every movement; transfers under locks; counts; batches; lots for every stock-in; costing method and switch rules; the upgrade's stale Main row removed; drift report | RV-03, RV-17 (methods), RV-22 (tooling), F-053, F-054 (stock part), F-055 |
| C | 1 | **Finance core** | `Ledger::post` with location, `document_sequences` | RV-06 (source), F-052 |
| C | 2 | **Day** | Day mode setting; the business date; counts optional; expected stock at save time; `day.reopen` (audited, allowed only while no later day exists) | RV-23, RV-25 |
| D | 1 | **Customers (AR)** | Customers (phone unique, created at the till with `customers.create`), invoices, credit notes, payments with tender and drawer, credit limit check under the customer lock, sequences, ageing setting, invoice as `PrintDocument` | RV-13 (check) |
| D | 2 | **Sales** | Pricing calculator plus posting; tenders with amount applied; discount and price override by limit; below-cost rule; credit limit enforced; day lock and business date in the service; idempotent submit; receipt number and `PrintDocument` | RV-04, RV-11 (with Day), RV-12, RV-13, F-049, F-059 |
| D | 3 | **Returns** | Cumulative refunds and cost; restock or write-off; later-day refund for small shops; sale lock; void blocked after a return | RV-14, RV-15, RV-16, F-050, F-051 |
| D | 3 | **Expenses** | Categories list; paid from drawer or bank; location; input tax | RV-05 (drawer side), RV-28 (expenses) |
| D | 4 | **Cash-up** | Float, pay-ins, drops, drawer expenses and supplier payments, tenders, blind count, `cash.count` so a Cashier can count their own drawer | RV-05 |
| E | 1 | **Reports** | P&L and dashboard totals from the ledger; breakdowns from lines with the reconciliation invariant; reports, analytics and product life as read services; one CSV response | RV-06, RV-01 (financial pages), F-057 |
| E | 1 | **Purchasing** | Suppliers, POs under lock, receiving to a chosen location, reorder settings | GRN always to Main |
| E | 1 | **Orders** | Public page as a kernel route; `order_pages`; availability shown net of open orders (a display hold, no ledger change); `order_ref` on the sale; explicit context | RV-24 |
| E | 1 | **Notifications** | Digests with an explicit business id; settings windows; throttle state table | Borrowed session in jobs |
| F | 1 | **Billing** | Grant under a guarded update (only the first success extends the plan); amount and currency checked; Paystack timeouts; read-only after expiry with export; Enterprise upgrade owner-only, applying the wizard's choices, mode chosen at upgrade | RV-08, RV-09, RV-10, RV-19, RV-26, F-054 (wizard part) |
| F | 1 | **Integration (IMS side)** | Internal API middleware; ack checks the business owns the row and has sync on; feed epoch; customer erasure use case and event; SSO uses the guard; frozen paths; contract tests | RV-21, CRM-002 (IMS side), CRM-006 (IMS side), CRM-007 |
| F | 1 | **Api** | Token scopes checked per resource | F-046 |
| F | 1 | **SuperAdmin** | Super-admin pages on the kernel, reusing the tenant components (sign-in moved in Wave A) | |
| F | 1 | **Public** | `landing.php` hands over to `site/`; auth pages on `AuthShell` | |

RV-02 and RV-22 also need data corrections, done in Phase 6 after a physical count, with the owner's approval. RV-27 (NRS e-invoicing) stays an upcoming feature. Immutable documents and per-business receipt numbers make it straightforward to add later.

### Phase 4: Customers app on the kernel (its own session, in parallel)

Run by the Customers app session after core 2.0 ships, with the same review rules. From its own map:
- **Kernel adoption:**
  - Context, guard with the shared implication map, and Session (CRM-015);
  - routes, with its frozen paths kept;
  - settings: message templates, lapsed days, export permission (CRM-005), consent (CRM-004);
  - per-business sync state (CRM-008);
  - one figures class (CRM-001, CRM-010);
  - test database guard (CRM-023).
- **Kept intact:** `src/Integration`, `EventProcessor` and `PullJob`, with their 275 contract checks.
- **Explicit work:**
  - erasure and data export under the NDPA, using the IMS erasure event (CRM-002, CRM-003);
  - feed safety using the epoch and business-aware acks (CRM-006, CRM-007, CRM-009);
  - CRM-012 to CRM-022 from its log;
  - the joint decision on access after expiry (CRM-021).
- **Contract order:** for every contract change, the IMS ships the side that accepts it first (Wave F), then the Customers app starts sending.

### Phase 5: clean-up

Delete:
- the bridge shims (`Tenant::id`, session-reading `Auth`, the old-key mapping, `Tier` statics, the settings dual-write);
- the old pages, which remain only as redirects;
- `view_helper.php`, the old `components.php`, `order.css` and the raw palette;
- `style-src 'unsafe-inline'`;
- the dead columns and tables (S17), after sign-off.

Then:
- move to the shared migration runner;
- run the architecture tests in strict mode on the whole codebase, not only on `src/Modules`.

### Phase 5b: holding cost (owner request, 2026-12-07; before the remaining page moves)

Show what it costs to hold stock, built on the kernel in the Stock and Reports modules.

1. **Losses in naira.**
   - Every stock adjustment carries a reason: damaged, expired, missing or theft, found, or correction. Counts take the reason "count".
   - Each adjustment and count row in `stock_movements` stores the cost of the units it moved, worked out by the business's costing method at that moment (migration 059).
   - The adjust sheet asks for the reason first; the note becomes optional.
2. **Turnover and days of stock,** overall and per product, for a chosen period:
   - average stock value, at cost, between the start and the end of the period;
   - cost of goods sold in the period, net of returns;
   - days of stock = average stock value ÷ cost of goods sold per day.
3. **A monthly holding-cost estimate.**
   - A new setting, `stock.carrying_rate`: yearly holding cost as a percentage of stock value, default 20.
   - Estimate = stock value × rate ÷ 12. The page shows how much of it is stock that did not sell in the period.

One new page, **Holding cost** (`/holding_cost.php`, needs `financials.view`). From top to bottom:
- the monthly estimate as its single focal point;
- three figures: stock value, days of stock, and losses in the period;
- losses by reason;
- the slowest-moving products.

It is linked from the Money menu and gets its own gate file, `holding_scenarios.php`.

### Phase 6: proof

1. **Run 2 of the system test plan,** record-only like run 1, on a fresh test database plus a copy of dev data. Every RV, F and CRM item gets a re-test result.
2. **Non-functional tests:**
   - speed on the large data set, against the budgets in Section 9;
   - a security pass: auth, CSRF, IDOR across businesses, upload abuse, signed API replay, double submit;
   - an accessibility audit;
   - real phones.
3. **Data corrections** (owner-approved): the day-close records hit by RV-02, the drift found by RV-22, the Toyota stock after a physical count, and the CRM-023 test data.
4. **Pilot:**
   - One real business, chosen by the owner, runs on the new system for 2 weeks.
   - A daily check compares cash-up against the drawer and stock against a count.
   - Any S1 or S2 issue stops the pilot until it is fixed and re-tested.

---

## 6. Where each finding is fixed

| Finding | Module | How |
|---|---|---|
| RV-01, F-043 to F-045, F-047 | Identity guard, every module | Abilities on every route and service action; real 403 |
| RV-02 | Phase 6 data | Code already fixed; records corrected |
| RV-03, F-060 | Stock, Catalog, S1 | 4-decimal scaled quantities; whole unit factors |
| RV-04, RV-05 | Sales, Cash-up, Expenses, AR, S2, S6 | Tenders as amount applied, float, pay-ins, drops, drawer expenses |
| RV-06 | Finance, Reports | Ledger totals; breakdowns reconciled to them |
| RV-07 | Tax, Sales | Inclusive pricing setting (3.11) |
| RV-08, RV-09, RV-10 | Billing | Guarded grant, amount and currency check, timeouts |
| RV-11, F-059 | Day, Sales | Business date from the open day; day row locked while posting |
| RV-12 | Guard, Sales | Limits per role; below-cost ability |
| RV-13 | AR, Sales | Credit limit under the customer lock; override ability |
| RV-14 | Returns, S8 | Restock or write-off per return |
| RV-15 | Returns, Day | Later-day refund for small shops |
| RV-16, F-051 | Returns | Cumulative refunds under the sale lock |
| RV-17, F-055 | Catalog, Stock | Simple cost by default; FIFO or average as a setting; lots for every stock-in |
| RV-18 | Kernel `Database`, Clock | Session time zone set; one clock |
| RV-19 | Guard, Billing | Read-only access and export after expiry |
| RV-20, F-048 | Identity, core `Csrf` | Tokens on every form; logout as in 3.10 |
| RV-21, CRM-007 | Integration, S16 | Ack checks ownership and sync status |
| RV-22 | Stock tooling, Phase 2 report, Phase 6 | Drift report; owner-approved correction |
| RV-23 | Day | Counts optional; blank is "not counted" |
| RV-24 | Orders | Availability net of open orders |
| RV-25 | Day | No reopen from the opening screen; Owner-only audited reopen |
| RV-26, F-054 | Billing, Stock | Mode chosen at upgrade; wizard choices applied; no stale Main row |
| RV-27 | Later | Upcoming feature |
| RV-28 | Tax, Expenses, S6, S9 | Tax kinds; input tax on expenses and assets |
| F-041, F-042, CRM-023 | Phase 0 | Test databases, guard and stubs |
| F-046 | Api | Scopes per resource |
| F-049 | Sales | `Money::split` |
| F-050 | Returns, Sales | Void refused once a return exists |
| F-052 | Finance | Sequences |
| F-053 | Stock | Transfers under locks |
| F-056, F-057 | Catalog, Reports | One margin definition; uncategorised products included |
| F-058 | Locations, Identity | Soft deletes inside transactions |
| F-001 to F-040 | As their linked RV | Each run-1 failure becomes a passing test |
| CRM items | Phase 4, Integration | As listed there |

---

## 7. How the team works

### Roles (all run as agents; I lead)

- **Lead (this session).** Owns this plan and the interfaces between modules. Assigns work, reserves migration numbers per wave, merges, keeps the docs true and reports to the owner after every merge.
- **Implementer, one per module.** Works in its own git worktree on its own branch. Gets this plan, the module's slice of the maps, the findings it closes, and the interface contracts.
- **Independent reviewer, one per change, never the implementer.** Starts with a fresh context, the spec and the diff, and nothing else. Its job is to break the change:
  - reread the logic line by line;
  - find a cheaper or more exact way;
  - write the failing test it suspects exists.

  Nothing merges without its written sign-off, and its objections are answered in the code or in writing. This plan went through the same step.
- **Customers app session (crm-1b).** Owns Phase 4 and agrees every core API and contract change before it is built.

**Visibility.** Background agents do not show as sessions on the owner's screen. If the owner wants to watch the work, the owner opens one Claude Code session per active module, and I coordinate them by message, as I do with the Customers app. Either way, after each merge I post a short note: what changed, which tests, the reviewer's verdict, and what is next.

### The loop for every work package

1. **Spec.** The lead writes a one-page spec: interfaces, invariants, findings closed, tests required.
2. **Tests first.** The implementer writes failing tests: the finding's case, the invariants and the edge cases.
3. **Build** to green.
4. **Self-review** against the logic checklist below.
5. **Independent review.** On objection, back to step 3.
6. **Gates:** every suite, the architecture tests, the browser check at 360 px and 1366 px, the CSP check and the query budget.
7. **Merge,** update the docs, post the report.

### Logic checklist (every change, every reviewer)

- **Correctness:**
  - integer kobo and scaled quantities, no floats;
  - rounding only at the defined points (3.11);
  - totals equal the sum of the lines;
  - boundaries tested: zero, one, maximum, negative, fractional units, last unit of a return.
- **Concurrency:**
  - every check-then-write under a row lock (3.8 table) or a guarded update;
  - locks in the fixed order;
  - idempotent where a retry or a double click is possible;
  - a parallel test where money or stock is at stake.
- **Isolation:** every query is scoped to the business; a second business in the test proves it.
- **Authorization:**
  - the route's auth kind and ability are declared, and the service ability is enforced before the transaction;
  - the denial path is tested and audited.
- **Time:** only the context clock; the business date, never the calendar date.
- **Failure:**
  - a partial failure rolls back completely, and a deadlock retries cleanly;
  - errors reach the user in plain words;
  - no silent catches.
- **Cost:**
  - query count within budget, with no query in a loop;
  - indexes for the new filters;
  - no work repeated that the context already holds.
- **Simplicity:** the smallest design that meets the spec, with no speculative options and no duplicated rules.
- **House rules:** no native dialogs, one-line comments, LF, docs updated.

### Invariant tests

These run on every change against fresh test databases. On the dev copy they run as a report only, until the Phase 6 corrections, because legacy snapshot rows and the 12 negative balances would fail them.

- **Stock:**
  - for every product, stock on hand = the sum of its movements;
  - for every location, its stock row = the sum of that location's movements;
  - each row's `balance_after` chains from the previous row.
- **Revenue and cost:**
  - ledger revenue = sale lines − return lines, for every date range and location;
  - ledger cost of goods matches the costing method.
- **Customers:** invoice paid = sum of allocations; credit note applied ≤ amount.
- **Refunds** never exceed what was charged, per line, for net, tax and gross.
- **Days:** at most one open business day per business; nothing posts to a closed day.
- **Isolation:** no row of one business is visible to another, through any route.
- **Architecture tests:**
  - every unsafe route has CSRF or a signature;
  - every route has an auth kind, and an ability where its kind is `ability`;
  - no forbidden calls in modules (Section 2);
  - single table owners (3.7), with only the listed cross-business queries.

---

## 8. Definition of done for a module

- [ ] Service, repository, handlers and views in `src/Modules/<Module>`; nothing from the module left in old pages.
- [ ] Abilities declared and enforced on routes and actions; settings declared with defaults and on the Settings page.
- [ ] Each finding it closes has a test that failed on the old code and passes now.
- [ ] Unit, module, HTTP and isolation tests; concurrency tests where money or stock is involved; invariants green.
- [ ] Pages built from `ui_*` components with semantic tokens only, checked at 360 px and 1366 px, CSP clean, no native dialogs.
- [ ] Old URLs redirect (301 for GET, 308 for POST); frozen paths untouched; the Customers app's contract tests green.
- [ ] Query budget met on the large data set.
- [ ] Reviewer's written sign-off; docs updated (`TESTING.md`, this plan, the findings log status).

## 9. Done for the whole revamp

- All RV findings closed or accepted by the owner in writing; RV-27 tracked as upcoming.
- Run 2 of the system test plan: no open S1 or S2; every S3 either fixed or accepted.
- Both apps on core 2.0; bridge and legacy code deleted; architecture tests strict on the whole codebase.
- **Speed budgets.** Measured with the kernel's query counter and timer, over 20 warm runs, opcache on, on a server like production (2 vCPU, 4 GB RAM, MariaDB on the same host), with the large data set:

  | Kind of request | Server time | Queries |
  |---|---|---|
  | Ordinary pages | median under 300 ms, 95th percentile under 500 ms | at most 25 |
  | Reports and analytics over a year | under 1 s | at most 40 |
  | CSV exports | first byte under 500 ms | streamed |
  | Writes | under 500 ms for a 20-line sale | at most 8 plus 6 per line |

  These replace the "under 2 s" line in the system test plan, which will be updated to match.
- The 2-week pilot passes with daily cash-up and stock checks matching.

---

## 10. Risks and how they are handled

| Risk | Handling |
|---|---|
| Old and new pages disagree on session, CSRF or flash state during the bridge | Same keys and cookie (3.10); HTTP tests that walk old to new and back |
| Old pages read config columns that moved to settings | Dual-write of every moved key until Phase 5 |
| Old pages use old permission keys | The shim maps old keys to new abilities |
| Two CSP headers or nonces | Bootstrap split into load and boot; one-header test from Phase 2 |
| Signed calls break if a path changes or redirects | Frozen paths are one-line kernel includes, never redirects; contract tests on both apps in every gate run |
| A module move silently changes correct behaviour | Characterisation tests from Phase 0 must stay green |
| Parallel worktrees collide on shared files (routes, nav, migrations) | Each module registers itself in its own `module.php`; migration numbers reserved per wave |
| Schema changes on MariaDB are not transactional | Backup before each migration; every migration rehearsed on a fresh test database and a copy of dev data |
| Foreign keys fail on old orphan rows | Orphan report and owner-approved clean-up in Phase 2, before S12 |
| Deadlocks under real load | Fixed lock order; outermost retry; parallel tests |
| Scope creep inside a module | The spec lists what is in; anything else goes to the backlog |
| The bridge outlives its purpose | Phase 5 is a gate: the revamp is not done while a shim exists |

## 11. Decisions the owner is asked to make

These are needed before the wave that uses them, not now.

1. **Before Wave A:**
   - the ability catalogue and default roles (3.5);
   - when a discount or price change is over the limit, should the till refuse it, or ask a manager to approve on the spot? Approval needs a manager PIN, so it is built only if you choose it.
2. **Before Wave B:** the proposed further settings and their defaults (3.6).
3. **Before Phase 2 ends:** approval of the dev data clean-up from the orphan report.
4. **Before Phase 5:** sign-off to drop the legacy naira columns after the totals match.
5. **Before Phase 6:** which business runs the pilot.
6. **Any time:** watch the work in separate sessions you open, or let it run as background agents here with a report after each merge.

---

## Review log

**Review 1 (2026-10-11), independent reviewer, 34 findings, all taken in.** The main changes from version 1:

- **Formulas:**
  - The order discount uses `Money::split`; the old method can make a line negative (now F-049).
  - Inclusive-mode refunds are cumulative on gross and tax; restored cost is cumulative too.
  - Write-off returns are defined.
  - Weighted average handles zero and negative stock.
  - The costing switch closes old lots first.
  - FIFO stays the default where it runs today.
  - Units are whole factors (F-060).
- **Day close:** expected stock is taken under the lock at save time, per location by movement id. A clock window could have brought back RV-02.
- **Expected cash** uses the amount applied and includes pay-ins, drops, supplier payments, drawer location and the business day.
- **Money reports:** totals come from the ledger and breakdowns from lines, reconciled. The ledger alone cannot give breakdowns.
- **Settings:** `order_slug`, `crm_enabled` and the throttle dates stay out of settings. Moved keys are dual-written during the bridge.
- **Waves:**
  - AR comes before Sales, and Sales before Returns.
  - Expenses moves before Cash-up.
  - The feed outbox moves to Wave A.
  - RV-11 closes with Sales.
  - The data generator moves to Phase 1.
  - The orphan clean-up moves to Phase 2, before foreign keys.
- **Locks:** added the business day, sale, cash-up, purchase order, Owner rows, invoice and credit note. Added the lock order and the outermost deadlock retry. Void after a return and concurrent returns are now F-050 and F-051.
- **Guard and abilities:**
  - Added the `user` auth kind and route flags for 2FA, paywall and read-only.
  - Added an old-key mapping, the implication map, and abilities for orders, tax, payments, customer creation, reopen and below-cost sales.
  - Kept Cashier `crm.view` and Accountant `customers.manage`; Manager no longer gets `api.manage`.
  - Cost figures need `financials.view` everywhere.
- **Kernel:**
  - Added the URL generator, forms, uploads, idempotent submit, query counter, static reset and after-commit on the outermost commit.
  - Deferred approvals and the shared migrator.
  - Time zone and deadlock retry are new core work.
- **URLs:** frozen paths are kernel includes, not redirects. POST redirects use 308. Clean routes avoid folder names. The base path is stripped. Logout from the other app goes through a one-button page.
- **Phase 0:** `DB_NAME` must change to be overridable. Dev-host tests move to test servers. Mail, Paystack and the other app are stubbed.
- **Schema:**
  - Added a Main location for every business and a location on every movement.
  - Transit is a transfer reference.
  - Added the generated column for one open day, composite parent keys for foreign keys, and soft deletes.
  - Added sequence seeding and first-use safety, receipt numbers, and input tax on expenses.
  - The redundant index count is corrected to 18.
- **Integration:** IMS erasure, a feed epoch, the ack sync-off check and the contract ordering are added.
- **Acceptance:** speed budgets are measurable and per kind of request, and replace the test plan's 2 s line.
- **Factual corrections:** the counts of session uses and unenforced keys; order confirm relies on the session but does not write it; core `Database` does not set the time zone today; the Phone change is a real behaviour change; super-admin sign-in is in Wave A and its pages in F.
