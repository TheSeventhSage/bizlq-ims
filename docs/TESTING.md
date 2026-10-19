# BIZLQ Inventory: Structured Testing Guide

How to test this system: the layers, the flow you run them in, and how everything
depends on everything else. Pair this with `database/tests/README.md` (the per-gate detail).

Three rules hold everywhere (since the revamp's Phase 0, 2026-10-11):
- **Tests run only on a test database.** Every test entry point boots through
  `database/tests/_test_bootstrap.php` (or `_test_env.php` for the test web server), which refuses any
  database whose name does not end in `_test`. The default is `ims_test`; set `IMS_TEST_DB` to use another.
- **The dev database is guarded.** `run_all.php` fingerprints every table of `ims_db` before and after a run
  and fails the run if anything changed (it skips `integration_nonces`, `integration_state`, `rate_limits`, `sso_codes` and `sso_sessions`,
  which the Customers app's scheduled pull and its sign-in write on the dev site).
- **No outside services from tests.** Under test, email goes to `logs/test-mail.log`, Paystack calls throw,
  and the Customers app is a stub or unreachable (`127.0.0.1:9`). `run_jobs.php` is never run by a test.
- **The guard is itself a gate.** `guard_scenarios.php` (first in `run_all.php`) proves the refusals: dev database
  names, loading order, a non-local CRM address, Paystack and mail. A suite only counts as passing when it exits 0
  and at least one check ran; an unknown `--only` name stops the run.
- **Optional, stronger:** run tests as a MySQL user granted only on `ims\_%test` databases (set `IMS_TEST_DB_USER`
  and `IMS_TEST_DB_PASS`). The server then refuses any read or write of `ims_db` outright. On this XAMPP the grant
  first needs `mysqlcheck -uroot --repair mysql db` (its index is corrupt); that is an owner task, not done by tests.

---

## 1. The five testing layers

Fast, deterministic checks at the bottom; slow, human checks at the top. Run bottom-up.

```mermaid
flowchart TD
  L5["Layer 5 - Manual UI flows<br/>browser walkthrough + light/dark + responsive"]
  L4["Layer 4 - HTTP end-to-end<br/>_http_e2e.php: real login + page POSTs"]
  L3["Layer 3 - Concurrency<br/>_concurrency_worker.php: oversell race"]
  L2["Layer 2 - Integrity monitors<br/>integrity_scenarios.php + ledger_probe.php"]
  L1["Layer 1 - Logic gates<br/>44 self-cleaning *_scenarios.php suites"]
  L1 --> L2 --> L3 --> L4 --> L5
```

| Layer | What it proves | Speed | Touches HTTP? |
|---|---|---|---|
| 1 Logic gates | Business rules on pure DB paths (money, ledger, tier, RBAC, billing ...) | Seconds | No |
| 2 Integrity monitors | on-hand always equals the sum of stock movements | Seconds | No |
| 3 Concurrency | The `FOR UPDATE` guard blocks overselling under parallel buyers | Seconds | No |
| 4 HTTP e2e | The app boots, login works, page POSTs behave, on the test web server (`php -S` with `_router.php`, database `ims_test`) | ~1 min | Yes |
| 5 Manual UI | It looks right and feels right: the parts automation cannot see | Manual | Yes (browser) |

---

## 2. Running the tests

```mermaid
flowchart LR
  A["Start MySQL"] --> B["php database/tests/run_all.php<br/>rebuilds ims_test, runs every gate"]
  B --> C["php database/tests/serve.php<br/>test web server on :8090"]
  C --> D["php database/tests/_demo_tenant.php<br/>demo business in ims_test"]
  D --> E["browser tools with IMS_BASE=http://127.0.0.1:8090"]
```

- **All gates:** `php database/tests/run_all.php` drops and rebuilds `ims_test` from the migrations, then runs the
  gates with the integration off (`guard`, `golden`, `architecture`, `settings`, `kernel` and the feature gates (44 in all)) and 14 of
  them again with it on (the same list CI runs). Options:
  `--only=money,rbac`, `--no-reset`, `--plan` (also runs the system-test-plan suites, record only).
- **One gate:** `php database/tests/money_scenarios.php` (on the existing `ims_test`).
- **Plan suites:** `PLAN_RUN=<name> IMS_TEST_INTEGRATION=1 php database/tests/plan/plan_money.php` writes
  `plan/results/<name>.jsonl`. `plan_race.php` forces two people to clash on one row (a held lock) and checks the
  safe outcome.
- **Browser tools:** start `php database/tests/serve.php` (port 8090; the `/o/<slug>` route works through
  `_router.php`), create the demo business with `php database/tests/_demo_tenant.php`, then run e.g.
  `node database/tools/browser/smoke.js demo demopass123`. The tools default to `http://127.0.0.1:8090`.
- **Login on the test server:** username **`demo`**, password **`demopass123`**.

---

## 3. The testing flow (what you run, in order)

The path from a code change to a green commit. What you run depends on what you changed.

```mermaid
flowchart TD
  Start([Made a change]) --> Q{What did you change?}
  Q -->|Stock / ledger / money model| I["integrity_scenarios.php<br/>(the core regression gate)"]
  Q -->|One phase's feature| P["that phase's *_scenarios.php"]
  Q -->|UI / markup / tokens| U["npm run build:css"]
  Q -->|Release or broad change| ALL["Run ALL 44 gates"]
  I --> MON["ledger_probe.php<br/>no new divergence"]
  P --> MON
  ALL --> MON
  U --> E2E["_http_e2e.php<br/>login + page POSTs"]
  MON --> E2E
  E2E --> MAN["Manual UI flows<br/>(section 6)"]
  MAN --> G{All green?}
  G -->|Yes| Commit([Commit])
  G -->|No| Fix([Fix and repeat]) --> Q
```

**Golden rule:** any change to the stock/ledger/money code must pass
`integrity_scenarios.php` before commit. It is the single most important gate.

---

## 4. The functional flow being tested (the business journeys)

This is what the tests exercise: how a real business moves through the product. SMB uses the
solid path; Enterprise unlocks the dashed branches.

```mermaid
flowchart LR
  Reg["Register / Login"] --> Cat["Categories + Products"]
  Cat --> Open["Open Day<br/>daily mode"]
  Open --> Sale["Record Sale"]
  Sale --> Exp["Record Expense"]
  Exp --> Close["Close Day"]
  Close --> Rep["Reports + Financial"]

  Cat -. enterprise .-> Pur["Purchasing -> GRN -> FIFO cost lots"]
  Pur -. feeds COGS .-> Sale
  Cat -. enterprise .-> UB["Units + Batches"]
  UB -. FEFO consume .-> Sale
  Cat -. enterprise .-> Loc["Locations + Transfers"]
  Loc -. reduces Main .-> Sale
  Sale -. enterprise .-> Ret["Returns + Credit notes"]
  Sale -. enterprise .-> Cust["Customers + Invoices"]
  Sale -. enterprise .-> Cash["Cash-up + variance"]
  Close -. continuous mode .-> Cash
```

---

## 5. Relationships: the dependency map

The heart of "what depends on what". Read an arrow as **"is required by"**. A test for a node
implicitly relies on every node upstream of it, which is why the gates are layered and why the
integrity gate underpins the whole suite.

```mermaid
graph TD
  Ledger["Append-only ledger<br/>on-hand = sum of movements"]
  Tier["Enterprise tier flag"]
  Products --> Inventory
  Ledger --> Inventory
  Inventory --> Sales
  Day["Open business day - daily"] --> Sales
  Ledger --> Opening["Opening / Closing stock"]

  Products --> Purchasing
  Tier --> Purchasing
  Purchasing --> Lots["FIFO cost lots"]
  Lots --> COGS["COGS"]
  COGS --> Sales

  Tier --> UoM["Units of measure"]
  UoM --> Batches["FEFO batches"]
  Tier --> Batches
  Batches --> Sales

  Tier --> Locations
  Locations --> Sales
  Tier --> Customers
  Customers --> Invoices
  Sales --> Invoices
  Tier --> Returns
  Sales --> Returns
  Tier --> Tax["Tax + discounts"]
  Tax --> Sales

  Sales --> Cashup["Cash-up + variance"]
  Tier --> Cashup
  Sales --> Audit["Audit log"]
  Tier --> Audit

  Billing["Trial -> Pro -> Enterprise"] --> Tier
  RBAC["Roles + permissions"] --> Sales
  RBAC --> Cashup
```

**How to read it for testing:** if you touch anything with many arrows leaving it (the ledger,
Products, Tier, Sales), you have changed a foundation and should run the **full** suite. If you
touch a leaf (VAT report, audit view), its own gate plus the integrity gate is enough.

---

## 6. Automated gate matrix

Each gate is one command, exits 0 when green, and cleans up its tenants. Reference pass counts
are the last known-green totals; re-run to confirm.

| Gate | Phase | Proves (short) | Depends on | Ref |
|---|---|---|---|---|
| `guard_scenarios.php` | Revamp 0 | The test database guard refuses any name but `ims_..._test`, and the dev tripwire fingerprints `ims_db` | none | 16 |
| `golden_scenarios.php` | Revamp 0 | Fixed money and stock figures of a scripted business stay byte-identical across the revamp | Ledger | 14 |
| `architecture_scenarios.php` | Revamp 2 | Class map current, core Database in use, no banned calls in modules, every old page in the page map, only the Stock module writes stock tables, one CSP header per response | none | 16 |
| `settings_scenarios.php` | Wave A | Settings page, declared keys, dual write of moved keys, audit | Platform | 19 |
| `bus_scenarios.php` | Wave A | Event bus and feed outbox commit and roll back with the change; job registry | Platform | 6 |
| `pricing_scenarios.php` | Wave B | The pricing calculator: discounts by largest remainder, VAT added or included, 150 real sales priced identically | Tax | 12 |
| `tax_scenarios.php` | Wave B | Tax classes with kinds over HTTP, audit, rate resolution (product, category, default) | Tax | 23 |
| `locmod_scenarios.php` | Wave B | Locations module: one Main per business (also in the database), delete rules under locks, history blocks delete | Locations | 21 |
| `catalog_scenarios.php` | Wave B | Products and categories over HTTP: roles, cost hidden without financials.view, price changes need prices.manage, CSV, uploads, audit, old addresses | Catalog | 35 |
| `wavea_scenarios.php` | Wave A review | Every Wave A review finding: page checks follow the roles, no cost leaks, menu, expired business, idle timeout, migration 043 | Identity | 18 |
| `costing_scenarios.php` | Wave C | Simple, FIFO and weighted average costing; every stock-in costed; switch rules; the Settings page | Stock | 23 |
| `finance_scenarios.php` | Wave C | Gap-free document numbers across three processes with rollbacks; ledger rows carry a location; receipt numbers | Finance | 11 |
| `day_scenarios.php` | Wave C | Trading past midnight, expected stock at save time, blank counts, reopen rules, day mode | Day | 18 |
| `wavec_scenarios.php` | Wave C review | Parallel sales with opposite cart orders, one winner among four voids, counts, foreign products, close reason, continuous date | Stock, Day | 11 |
| `returnsmod_scenarios.php` | Wave D | Cumulative refunds, write-off, void after a return, later-day refunds for small shops | Returns | 10 |
| `salesmod_scenarios.php` | Wave D | VAT added or included, tenders, idempotent submit, limits, below-cost, credit limit (also in parallel), credit refunds, inclusive returns | Sales | 28 |
| `reports_scenarios.php` | Wave E | Ledger totals, the breakdown invariant over 40 sales, returns, write-offs and voids | Reports | 6 |
| `wavef_scenarios.php` | Wave F | Payment amount and currency check, read-only after expiry, token renewal, feed links, the upgrade wizard's choices | Billing | 18 |
| `crmside_scenarios.php` | Phase 4 | Feed epoch, tenant-checked acks, customer erasure, API scopes per resource | Integration | 13 |
| `robust_scenarios.php` | Phase 6 | Every page answers a missing token and junk input without a server error | none | 3 |
| `kernel_scenarios.php` | Revamp 1 | The shared kernel run from the vendored copy: router, requests, responses, sessions, forms, uploads, settings, idempotency, rate limits, database | core | 142 |
| `integrity_scenarios.php` | 0.1 | Opening/closing deltas, void reversal, day-close + backdated guards, cycle count, append-only | Ledger | 19 |
| `tier_upgrade_scenarios.php` | 1 | Wizard is the only tier writer, lossless upgrade/downgrade/re-upgrade | Ledger | 27 |
| `rbac_scenarios.php` | 2 | Owner protected, roles grant exactly their permissions, deactivated users blocked | Tier | 25 |
| `billing_scenarios.php` | Pay | markPaid grants the right plan, Enterprise unlocks the wizard, idempotent | Tier | 16 |
| `purchasing_scenarios.php` | 3 | PO lifecycle, GRN posts stock-in + FIFO lot, FIFO COGS on sale, over-receipt blocked | Products, Ledger | 16 |
| `location_scenarios.php` | 4 | Transfers rebalance without changing totals, sum of locations = total, per-location sales/void/return/adjust/count/cash-up, per-location availability, per-location ledger sums equal quantities, in-transit dispatch/receive/cancel, SMB unaffected | Inventory | 107 |
| `customer_scenarios.php` | 5 | Credit sale raises one invoice, part-payments, aged receivables reconcile | Sales | 35 |
| `returns_tax_scenarios.php` | 6 | Tax inheritance, net/tax/gross model, discounts before tax, returns restock + reverse | Sales, Tax | 49 |
| `uom_batch_scenarios.php` | 7 | UoM converts to base units, FEFO consume, void/return restore exact batches, scan resolve | UoM, Batches | 39 |
| `cashup_scenarios.php` | 8 | Continuous vs daily gating, period lock, expected cash + variance, over-threshold approval | Sales, Tier | 32 |
| `platform_scenarios.php` | 9 | Audit before/after, edits/deletes/voids audited and every audit filter, reorder auto-draft, job queue retry/backoff, API token hash/scope | Sales, Tier | 38 |
| `reliability_scenarios.php` | 10 | markPaid/markFailed, reconcile-sweep age filter, renewal reminder throttle | Billing | 25 |
| `money_scenarios.php` | 0.2 | Integer-kobo money: parse/format and rounding vectors, exact allocation, every money column is BIGINT, a sale's totals are the exact sum of its lines, part payments and returns settle to the kobo, FIFO cost exact | Ledger | 39 |
| `core_scenarios.php` | 0 | The shared bizlq/core package, run from the vendored copy: proves `vendor/bizlq/core` still matches `core.lock`, then phone, money and signing vectors, request verification (tamper, stale, replay, key rotation), every golden contract and its negative cases, the circuit breaker, Sanitize/Time/Uuid/Csrf/Flash/Http/Logger, and a real signed round trip against a stub server (replay, timeout, unreachable), and that the vendored tree is complete | none | 83 |
| `twofactor_scenarios.php` | 2 | TOTP against the RFC 6238 vectors, drift window and replay refusal, secrets encrypted at rest and tamper-proof, the second sign-in step, five-try limit, single-use recovery codes, the Owner's require-for-everyone | none | 29 |
| `integration_scenarios.php` | CRM | Customer sync, IMS side: a sale with a phone is stored normalised with exactly one feed pointer written in the same transaction, none without a phone or when the sale rolls back, a second on void, nothing while the business is off; Enterprise customer pointers and `phone_e164`; the signed internal API over real HTTP (changes, ack, entity, snapshot; every refusal: unsigned, wrong secret, unknown key or client, stale, replay, altered body, wrong path, throttle, off = 404); events render current state, coalesce, page, and satisfy the golden contracts; tenant isolation; retention never below the minimum; a stale cursor gets 409 with no events and the resync path recovers | Sales, Customers, core | 88 |
| `integration_off_scenarios.php` | CRM | With the integration off everything is as before: a sale written with phone input is byte-identical to one without, no feed rows, every integration URL is a plain 404 even when validly signed, the sale page has no phone field or lookup script, no sync link, no health block, no CRM permission group; and with the switches on the same things appear | Sales | 32 |
| `sso_scenarios.php` | CRM | Single sign-on over real HTTP: exact-match redirect allowlist, login round trip, codes single use / expiring / hashed, identity satisfies the contract, role / plan / deactivation / switch-off / age honoured at revalidation, IMS sign-out ends CRM sessions and the return address is an exact allowlist | RBAC, Plan | 54 |
| `lookup_scenarios.php` | CRM | The sale screen lookup: local count and name, Enterprise record wins, tenant isolation, endpoint auth and rate limit, enrichment against a stub CRM that is fast, empty, slow, failing, garbage, contract-breaking and refusing, the circuit breaker opens after three failures and closes after the window, a sale is never affected by the CRM being down | Sales, core | 34 |
| `order_scenarios.php` | Orders | The public order page: address rules (reserved, taken, switched off, lapsed plan), taking a request (price and total from the database, phone and name rules, stock, another business's items refused, per-phone and per-business caps), confirming into exactly one sale (stock out, no double sale, a refusal puts the order back, cancel, customer-sync pointer), and over real HTTP: 404 when off, no cost or exact stock shown, CSRF, honeypot, rate limit, the customer's private confirmation link, the Orders screen per business | Sales, Customers | 64 |
| `movements_scenarios.php` | Stock | Rich ledger rows (who, what it refers to, balance after), every movement type in exactly one category, category filter and summary agree with the ledger and never cross businesses, expected at day close is the ledger balance (today, an earlier day, a closed day), the Stock Changes page and CSV over real HTTP | Stock | 30 |
| `csp_scenarios.php` | 9 | Static CSP lint: no inline `on*` handlers, every inline `<script>` nonced, no `unsafe-inline`/`unsafe-eval` in script-src, the CSP build of Alpine only, no Alpine syntax the CSP build rejects (arrow functions, statements, methods in `x-data`) | none | 9 |

**CI:** `.github/workflows/gates.yml` runs `php database/tests/run_all.php` on a fresh MariaDB for every push and pull request: it rebuilds `ims_test` from the migrations, runs every gate, then 14 of them again with the customer-sync integration switched on for the environment (businesses still opt in one by one). A second job fails if `public/assets/vendor/app.css` is stale. Locally, run the same command; never run `php database/migrate.php` against a test schema by hand, because without the test environment it migrates `ims_db`. Use XAMPP's PHP (`C:\xampp\php\php.exe`): other builds may lack `pdo_mysql`.

Plus: `ledger_probe.php [tenantId]` (ongoing on-hand monitor) and the concurrency worker.

**Money units in the suites.** Every amount is integer kobo. Suites written before the kobo change
pass small integers straight to the models (a `unit_price` of 100 is 100 kobo, one naira), which
keeps their arithmetic unit-free. `returns_tax_scenarios.php` and `money_scenarios.php` state
amounts in naira through `N()` (naira in, kobo out) and `K()` (kobo in, naira out) so that
decimals and rounding are exercised for real.

**Verification tools (`database/tools/`, read-only).** For any risky change to money or pages:

| Tool | Use |
|---|---|
| `money_totals.php --out=a.json` / `--compare=a.json,b.json` | Per tenant, the exact sum of every money column in kobo plus cross-table reconciliations (sale revenue vs lines, ledger vs sales, receivables vs payments, stock value). Works on both the old DECIMAL and the new BIGINT schema, so a before and after file can be diffed. Pass full `C:/...` paths on Windows (Git Bash does not translate paths after a comma). |
| `browser/csp_check.js` | Headless Chrome on the test server, against an Enterprise demo business (`_demo_tenant.php create enterprise`): the CSP header is strict, injected inline script, inline handler and Alpine `x-init` gadget are all blocked, every Alpine control clicks without error (82 on 16 pages), toggles and the adjust modal really open, and `data-confirm` opens the in-app dialog (never a native one) and Cancel stops the submit. About 6 minutes on the single-threaded test server. |
| `browser/smoke.js`, `browser/sales_parity.js` | Optional headless-Chrome checks (see `database/tools/browser/README.md`): the first loads pages and reports JS, console and HTTP errors; the second drives the real sale builder and asserts its preview totals equal the recorded sale. They caught a duplicated-block bug in `sales.php` that every PHP-side check missed. |
| `page_snapshot.php --user= --pass= --tenant= --out=DIR` | Logs in over HTTP and saves a normalised copy of every readable page for one tenant. Run before and after a change and diff the two folders; ignore `audit_log.php`, which records the export URLs the tool itself hits. |

**Run the whole suite:** `php database/tests/run_all.php` (stops nothing early; prints every gate and fails the run if any gate fails, if no checks ran, or if the dev database changed). `--only=golden,money` runs a subset.

**Golden figures.** `golden_scenarios.php` runs one fixed business scenario (VAT, line and order discounts, a credit sale, a part payment, a return against a credit note) and compares 13 outcome figures, read straight from the tables, with `database/tests/golden/figures.json`. The figures were checked by hand. Every rewrite must reproduce them; only behaviour that is correct today is in the file (the P&L, which ignores returns, is not). Regenerate only on purpose with `--update`, and review the diff by hand.

**The Customers app's scheduled pull** reads the dev IMS (`ims_db` over HTTP) every 3 minutes and never the test database; tests never reach it either (`CRM_URL` is a stub or unreachable). If the tripwire ever fires during a run, check whether the pull linked new dev data at that moment.

---

## 7. Manual UI flows (Layer 5)

Automation covers the logic; these cover what it cannot see: layout, wording, the design system,
and that a real click does the right thing. Each flow lists the automated gate that backs its
logic, so a red here with a green gate means a UI/wiring bug, not a rule bug.

| # | Flow | Preconditions | Steps | Expect | Backed by gate |
|---|---|---|---|---|---|
| M1 | Sign in | Test server running (`serve.php`) and demo business created | Load http://127.0.0.1:8090/login.php, enter demo / demopass123 | Lands on dashboard, no error | rbac |
| M2 | Dashboard reads | Signed in | View KPIs, charts, low-stock, notifications | Numbers match, charts render, theme correct | integrity |
| M3 | Product create + edit | Signed in | Add a product, set reorder level, edit it | Appears in list, stock log shows initial stock | integrity |
| M4 | Record a sale | Products exist, day open | Open Sales, add lines, complete | Stock drops, revenue rises, receipt shows | integrity, returns_tax |
| M5 | Expense | Signed in | Add an expense | Shows in list, financial updates | integrity |
| M6 | Close day / cash-up | A sale happened today | Close day or run cash-up | Variance computed, day locks (daily) | cashup |
| M7 | Purchasing (ent) | Enterprise, supplier exists | Draft PO, send, receive (GRN) | Stock in, cost lot created | purchasing |
| M8 | Returns (ent) | A sale exists | Process a return | Stock restored, ledger reversed today | returns_tax |
| M9 | Scan to add a product (ent) | A product has a barcode or SKU | On the Sales screen, scan the barcode or type the SKU | The correct product and unit are added to the sale, no name search needed | uom_batch |
| M10 | Batch expiry order, FEFO (ent) | A batch-tracked product with 2+ batches at different expiry dates | Sell some units of it | The batch that expires soonest is reduced first, so old stock leaves before it can expire | uom_batch |
| M11 | RBAC: create a Cashier (ent) | Enterprise | Create a Cashier, sign in as them | Sees only permitted nav and pages | rbac |
| M12 | Design QA | Any page | Toggle pages, resize, check the dark option | No overflow, tokens consistent, readable | visual only |

---

## 8. Regression protocol (before every commit)

1. If you changed **stock/ledger/money**: `php database/tests/integrity_scenarios.php` (must be green).
2. If you changed a **feature**: run that feature's gate (see the matrix).
3. If you changed **UI/markup/tokens**: `npm run build:css`, then reload the page and check it renders.
4. Before a **release or after a broad change**: run all 44 gates + `_http_e2e.php` + the manual flows.
5. Confirm no stray test tenants remain: the gates self-clean, but a crashed run can leave one.

Never skip the integrity gate for a stock change, and never point the reconcile/notify worker at
the live database.
