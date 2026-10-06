# Claude Code Brief: BIZLQ Customers (CRM), v1

A new, separate application. Target: working locally today at `http://crm.bizlq.test`, signed in through the IMS at `http://ims.bizlq.test`.

How the CRM connects to the IMS is being designed in the IMS session, in `docs/CRM-INTEGRATION-PLAN.md` in the IMS repository. Until that plan is approved, build the product and keep every touchpoint with the IMS (login, receiving sales, the phone lookup, backfill) behind small interfaces with stub implementations, so the real integration drops in without touching pages or models. `INTEGRATION-DRAFT.md` shows the likely shape but is not binding. Wherever this brief says "per contract", read it as "per the approved integration plan".

Shared code (auth helpers, CSRF, phone normalization, request signing, money formatting, the design system) will live in a shared core package defined by that plan. Until it exists, keep these in a clearly separated `src/Core/` folder so they can be moved into the package without changes.

If you have read access to the IMS repository, study it before starting and reuse its patterns. It is the reference for structure, helpers, security headers, migration runner, test style and the BIZLQ design system. Copy what you need into this repo; do not import across repositories.

## What this product is

A simple customer book for Nigerian small businesses. It answers four questions for the owner: who are my customers, what has each one bought, who has stopped coming back, and how do I reach them. Customers arrive automatically from sales recorded in the IMS, and can also be added by hand or imported. It is deliberately small. If a feature needs stock, it belongs in the IMS.

## Ground rules

- Same stack as the IMS: PHP 8.1+, PDO, MySQL or MariaDB, Tailwind (self-hosted build, no CDN), Alpine.js self-hosted, vanilla JS. Shared hosting friendly: no daemons, no Composer packages that need extensions beyond `pdo_mysql`, `mbstring`, `curl`, `openssl`.
- Multi-tenant by `tenant_id` on every query, enforced at the model layer, exactly like the IMS.
- Money is integer kobo in every column and calculation. Format to Naira only in views.
- Prepared statements everywhere, CSRF on every mutating form, output escaping on every echo, security headers and session hardening matching the IMS bootstrap.
- Every multi-table write in a transaction.
- No em dashes and no section sign anywhere: code, comments, UI strings, docs. Use "Sec." when referring to a section.
- No registration, no passwords, no billing pages. Identity comes from the IMS.
- Mobile first. Most owners will use this on a phone. Every screen must work at 360px wide.

## Decisions already made (do not reopen)

1. Local URL `http://crm.bizlq.test`, database `crm_db`, all URLs in config.
2. The IMS tenant ID and user ID are used as this app's primary keys for tenants and users.
3. A customer is unique per tenant by normalized phone number.
4. Purchases are never typed into the CRM. They only arrive as IMS events (or the backfill), so the IMS remains the single record of sales.
5. Customer totals (`purchase_count`, `total_spent_kobo`, `first_seen_at`, `last_purchase_at`) are recomputed from active purchases inside the same transaction that changes a purchase. Never increment counters, so retries and voids stay correct.
6. Every tenant gets the CRM in v1, SMB and Enterprise, any plan. Access follows the IMS `access` value: `expired` tenants see a full-page notice with a link to IMS billing and nothing else.
7. Permissions come from the IMS on login. `customers.view` lets a user see everything. `customers.manage` lets them add, edit, tag, note, import, delete and change settings. If the IMS sent different keys, use those and say so in your summary.
8. Follow-up is by WhatsApp link (`https://wa.me/234...?text=...`) and `tel:` link. No messaging API in v1.

## Project structure

Mirror the IMS:

```
crm/
├── .htaccess
├── config/config.example.php        # SITE_URL, IMS_URL, CRM_URL/BASE_URL, DB_*, INTEGRATION_SECRET, APP_ENV
├── database/
│   ├── migrations/
│   ├── migrate.php
│   ├── backfill_from_ims.php
│   └── tests/
├── docs/                             # TESTING.md, the approved integration plan once it exists, README-level notes
├── logs/
├── public/
│   ├── index.php                     # Dashboard
│   ├── customers.php                 # List
│   ├── customer.php                  # Profile (?id=)
│   ├── customer_edit.php             # Create and edit
│   ├── import.php / export.php
│   ├── tags.php
│   ├── settings.php                  # Message templates
│   ├── sso/callback.php
│   ├── login.php / logout.php        # login.php only starts the SSO redirect
│   ├── api/v1/events.php
│   ├── api/v1/customers/lookup.php
│   ├── api/v1/health.php
│   └── assets/vendor/
└── src/
    ├── bootstrap.php
    ├── Helpers/                      # Auth, CSRF, Flash, Sanitize, Phone, Integration, Money, Permission
    ├── Models/                       # TenantModel, UserModel, CustomerModel, PurchaseModel, NoteModel, TagModel, EventModel
    └── Views/
```

## Database

All tables `utf8mb4_unicode_ci`, all tenant data carries `tenant_id` and is indexed on it.

- `tenants`: `id` (IMS id, not auto-increment), `name`, `tier`, `plan`, `plan_expires_at`, `access`, `synced_at`.
- `users`: `id` (IMS id), `tenant_id`, `name`, `username`, `email NULL`, `role_name`, `permissions JSON`, `active TINYINT`, `last_login_at`.
- `customers`: `id BIGINT AUTO_INCREMENT`, `tenant_id`, `phone VARCHAR(16)`, `name VARCHAR(120)`, `email NULL`, `address NULL`, `birthday DATE NULL`, `source ENUM('ims_sale','ims_customer','manual','import')`, `ims_customer_id NULL`, `purchase_count INT DEFAULT 0`, `total_spent_kobo BIGINT DEFAULT 0`, `first_seen_at`, `last_purchase_at NULL`, `created_by NULL`, `created_at`, `updated_at`, `deleted_at NULL`. Unique `(tenant_id, phone)`.
- `purchases`: `id`, `tenant_id`, `customer_id`, `ims_sale_id`, `sale_ref`, `sold_at`, `business_date DATE`, `total_kobo BIGINT`, `items JSON`, `recorded_by_name`, `payment_method NULL`, `payment_ref NULL`, `status ENUM('active','voided')`, `voided_at NULL`. Unique `(tenant_id, ims_sale_id)`.
- `customer_notes`: `id`, `tenant_id`, `customer_id`, `body TEXT`, `created_by`, `created_at`, `deleted_at NULL`. Notes are not edited; a wrong note is deleted (soft) and rewritten.
- `tags` (`id`, `tenant_id`, `name`, `color`), unique `(tenant_id, name)`; `customer_tags` (`customer_id`, `tag_id`).
- `message_templates`: `tenant_id`, `key ENUM('thank_you','miss_you')`, `body`. Seed defaults on first tenant sync.
- `processed_events`: `event_id CHAR(36) PRIMARY KEY`, `tenant_id`, `event_type`, `received_at`, `result JSON`.
- `schema_migrations` via the runner.

A soft-deleted customer keeps their phone reserved. If a new event arrives for that phone, restore the customer rather than creating a duplicate.

## Login

`login.php` and any request without a session start the SSO redirect per the approved integration plan. `sso/callback.php` completes it, upserts the tenant and user mirrors, and starts the session. A user marked inactive is refused with a clear message. Session idle timeout matches the IMS. The header shows the business name, the user's name, an app switcher back to "Inventory" at `IMS_URL`, and sign out.

## Event endpoint

`api/v1/events.php` verifies the signature, then:

1. If `event_id` is in `processed_events`, return the stored result.
2. Otherwise dispatch on `event_type` through a handler map. Unknown types return `422`.
3. Inside one transaction: apply the change, recompute affected customer totals, insert into `processed_events`, commit, return the result.

Handlers:

- `sale.created`: normalize the phone (reject `422` if invalid), find or create (or restore) the customer by phone. If the customer was just created, take the name from the event. If they already exist, keep the existing name; do not overwrite a name the business may have corrected. Insert the purchase. Return `crm_customer_id`.
- `sale.voided`: mark the purchase voided. If the purchase is unknown, return `200` and do nothing (it may predate the CRM).
- `customer.upserted`: find or create by phone, set `ims_customer_id`, update name and email from the IMS (the Enterprise record is authoritative here). Return `crm_customer_id`.
- `tenant.updated`: update the mirror.
- `user.deactivated`: set inactive. Their next request is signed out.

If the tenant does not exist yet in the mirror, create it from `tenant_id` with a placeholder name; the next login or `tenant.updated` fills it in.

## Lookup endpoint

`api/v1/customers/lookup.php` per the approved integration plan. Signed, tenant-scoped, read-only, fast: a single indexed query. Excludes soft-deleted customers.

## Screens

Plain, warm, Nigerian English copy throughout. No "CRM", "COGS", "LTV" or similar jargon in the UI. The product is called "Customers" inside the app.

**Dashboard (`index.php`)**
- Tiles: total customers, new this month, returning customers (two or more purchases) as a count and a share, money from returning customers this month.
- "Your best customers": top 10 by spend, with a period switch (this month, last 3 months, all time).
- "Haven't seen in a while": customers with two or more purchases whose last purchase was more than 60 days ago, each with a WhatsApp button using the "miss you" template.
- "Recent purchases": last 10 purchases with customer name and amount.
- A friendly empty state for a new tenant explaining that customers appear here when a phone number is added to a sale in Inventory, with a link to the IMS sales page.

**Customer list (`customers.php`)**
- Search by name or phone (any common format; normalize the query when it looks like a phone).
- Filters: tag, last purchase (any time, last 30 days, 30 to 90 days, over 90 days, never), spend band.
- Sort by name, last purchase, total spent, purchase count.
- Columns on desktop: name, phone, tags, purchases, total spent, last purchase. On mobile, a card per customer with name, phone and last purchase.
- Pagination and an "Export CSV" button, styled like the IMS export action.

**Customer profile (`customer.php`)**
- Header: name, phone in local display format, tags, and three actions: WhatsApp (thank-you template), Call, Edit.
- Stats: total spent, number of purchases, average spend per visit, customer since, last purchase.
- Purchase history: newest first, each row expandable to show items, the sale reference, who recorded it, and a "Voided" badge where relevant. Voided purchases are shown but excluded from totals.
- Notes: a simple timeline with an "Add note" box, author and time on each.
- Details: email, address, birthday if set.

**Create and edit (`customer_edit.php`)**
- Name and phone required, the rest optional. Duplicate phone shows "This number already belongs to [name]" with a link to that customer.
- Changing a phone that already has purchases needs a confirmation step.
- Delete is soft, `customers.manage` only, with a confirmation that names the customer.

**Import (`import.php`)**
- CSV with columns `name, phone, email, tags` (header row required, tags separated by `|`).
- Two steps: preview showing new, already existing (will be skipped, or updated if the user ticks "update names"), and invalid rows with the reason. Then commit in one transaction.
- Provide a downloadable template file.

**Tags (`tags.php`)**: create, rename, recolor, delete (removes from customers, never deletes customers).

**Settings (`settings.php`)**: edit the two WhatsApp templates. Placeholders `{name}` (customer first name) and `{business}`. Show a live preview.

All pages follow the BIZLQ design system from the IMS: deep navy palette, Plus Jakarta Sans for UI, DM Mono for numbers, the ledger-grid texture used sparingly, Naira formatting with thousands separators. Self-host the fonts. It should feel like a sibling of the IMS, not a different product.

## Backfill

`php database/backfill_from_ims.php --tenant=4 [--dry-run]` pages through the IMS internal endpoints per the approved integration plan, and feeds every record through the same handlers as live events (synthesize a deterministic `event_id` per record, e.g. a UUID v5 of `backfill:customer:<id>` and `backfill:sale:<id>`, so a rerun is a no-op). Print a summary: customers created, purchases imported, voided, skipped with reasons.

## Tests

Self-cleaning suites in `database/tests/` in the IMS style, each creating and removing its own tenant. Document them in `docs/TESTING.md`.

- Phone normalization vectors from the integration plan (the draft has a starting set).
- Signature verification: valid, tampered, stale, unknown client.
- `sale.created` for a new phone creates a customer and purchase with correct kobo totals; for an existing phone it adds a purchase and keeps the existing name.
- Replaying the same `event_id` changes nothing and returns the same result.
- `sale.voided` drops the purchase from totals; voiding an unknown sale is a harmless `200`.
- Totals stay correct after a create, a void, and a replay in any order.
- Tenant isolation: a lookup or event for tenant A never touches tenant B's data, including the same phone in both tenants.
- Import: duplicates, invalid phones, tag creation, and rollback on failure.
- Soft-deleted customer is restored, not duplicated, when a new sale arrives.
- SSO callback rejects a bad state and an inactive user. Stub the IMS exchange.

## Local environment

Hosts entry `127.0.0.1 crm.bizlq.test` (add `ims.bizlq.test` and `bizlq.test` too if not already there). Apache vhost with `DocumentRoot` at this repo's `public/`. Create `crm_db`, copy the config, set the same `INTEGRATION_SECRET` as the IMS, run migrations. Write these steps in the README.

## Done means

1. Opening `http://crm.bizlq.test` sends you through IMS login and back to the dashboard.
2. A sale with a phone recorded in the IMS appears on that customer's profile after one IMS worker cycle, with the right items and total. A void shows as voided and leaves the totals.
3. The IMS sale page shows "Returning customer, N purchases" for a known number.
4. Search, filters, profile, notes, tags, import, export and WhatsApp links all work on a 360px screen.
5. Backfill on a demo tenant runs twice with identical results.
6. All test suites green.
7. A closing summary listing what you built, decisions you made that the brief did not cover, and anything unfinished.

## Out of scope for v1

Payment matching of any kind, a public customer-facing order page, SMS or WhatsApp sending APIs, campaigns, loyalty points, customer self-service, writing anything back to the IMS, and super-admin screens.
