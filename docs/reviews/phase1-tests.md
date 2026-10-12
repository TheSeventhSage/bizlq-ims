# Phase 1 test report: core 2.0 kernel

Tester: independent QA agent. Tested on 2026-10-12.

Code under test:
- core `9e7e720` (branch `v2-kernel`)
- IMS `fd621cd` (branch `revamp/phase-1`)

Desired result:
- REVAMP-PLAN section 5 "Phase 1" (steps 1 to 5 and the exit)
- section 3.2, the kernel table
- the 14 points agreed with the Customers app

Isolation:
- I worked in my own worktrees `_review/p1-qa-core` and `_review/p1-qa-ims`, plus a temporary `_review/p1-qa-ims-p0` at `f5bf132` for the Phase 0 comparison.
- Databases used: `core_p1qa_test`, `ims_p1qa_test` and `ims_p1qaperf_test`.
- One slip: `database/tools/phone_report.php` does not read `IMS_TEST_DB`. When I ran it, it made three read-only SELECTs on `ims_db`. Nothing was written.

I wrote every proof script myself and ran each suite myself.

## Summary table

| # | Requirement | Expected | Actual | Verdict | Evidence |
|---|---|---|---|---|---|
| 1 | Core suite | 81/81 | 81/81 | FLAWLESS | `core_scenarios.php`, exit 0 |
| 2 | Kernel suite (no DB) | 97/97 | 97/97 | FLAWLESS | `kernel_scenarios.php`, exit 0 |
| 3 | Kernel DB suite | 25/25 | 25/25 on `core_p1qa_test` | FLAWLESS | `CORE_TEST_DB=core_p1qa_test`, exit 0 |
| 4 | IMS `run_all --plan`, run twice | 1530/1530; plan 61 cases, 18 pass, 43 fail | Both runs 1530/1530, `kernel` gate 122/122; plan 8+1+0+5+4 = 18 pass, 15+4+5+14+5 = 43 fail; the two runs are identical apart from timings; dev fingerprint unchanged | FLAWLESS | 1m57s and 1m48s |
| 5 | Kernel table 3.2: every row present, working or deferred with a reason | All rows | 18 rows working; `ui_*` and AppShell deferred to Wave A with a reason; migration runner deferred to Phase 5 as planned. Testing has the guard and in-process requests but no factories or stubs. | FLAWED (minor) | P1-T06; table below |
| 6 | Plan step 2: settle the four divergences | Sanitize money/decimal, `e(?string)`, components, CSP settled | Not settled and not mentioned in the log. The IMS keeps `e(string)`, `Sanitize::money` and `Sanitize::decimal`; core has `e(?string)` and neither of those Sanitize methods. CSP differs: the IMS sends `'unsafe-inline'` styles and no `form-action`. | FLAWED | P1-T03 |
| 7 | Step 3: large data generator (products, sales, returns, transfers, noise) | Data set including transfers | Products, sales, returns and noise businesses are present and correct. No transfers, no locations, and no business days, even though `operating_mode = daily`. | FLAWED | P1-T04 |
| 8 | Step 4: Phone rules, tested in both apps | Vectors plus app-level tests in both apps | Core vectors pass (10 new). The IMS has no Phone test of its own (only the vendored vectors through the `core` gate). The CRM is not on 2.0, so it is not tested there. | FLAWED (minor) | P1-T05 |
| 9 | Step 5: release 2.0.0, vendor into both apps, `check-lock` passes, IMS tree-hash test | All | Vendored into the IMS, byte identical (all 68 git blobs match the core commit; only `bin/` and `.gitignore` are left out, by design). The tree-hash gate catches a tampered file (proven). No `v2.0.0` tag. Not vendored into the CRM, so `check-lock.php ims crm` exits 1. This was agreed and noted in the README. | FLAWED (agreed deviation) | P1-T07 |
| 10 | Exit: both apps pass their suites on core 2.0, Phone the only intended difference | Both apps | The IMS passes on 2.0 with the same per-gate counts as Phase 0. The CRM stays on 1.1.1, untouched (lock and tree hash match `v1.1.1`; no vendored file changed since 2026-10-07). The CRM half of the exit is deferred to Phase 4. | FLAWED (agreed deviation) | P1-T07 |
| 11 | P-1: a signed route never starts a session | No cookie, no session | `session_status()` = 1 (none) inside the handler; no Set-Cookie; no session file, even when a session cookie is sent; the verifier hook is called for good and bad signatures (401 on bad) | FLAWLESS | HTTP test on `php -S` |
| 12 | P-2: revalidate returning a Response destroys the session | Session gone | Cookie set to `deleted`, session file removed, the hook's 302 is returned; the next request goes to login | FLAWLESS | HTTP test |
| 13 | P-3: return path remembered and taken back | Back to the page after login | GET `/report/7?x=1` gives 302 to `/login`; after login `takeReturn` gives `/report/7?x=1`. `safeReturn` refuses `//host`, schemes, backslash and newlines. | FLAWLESS | HTTP test, code |
| 14 | P-4: regenerate rotates the CSRF token | New token and new id | Token and session id both change | FLAWLESS | HTTP test |
| 15 | P-5: a POST redirect to another origin becomes a 200 refresh page | 200 meta refresh, escaped | A different host becomes 200 with an escaped meta refresh. A different port or scheme on the same host stays 302. | FLAWED (minor) | P1-T02 |
| 16 | P-6: `Context::system(null)` | No business, no user, all abilities | Yes; `requireBusiness()` throws; the given clock is used | FLAWLESS | CLI script |
| 17 | P-7: `Router::alias` answers 308 | 308 to the named route | `/old_report.php?id=42` gives 308 to `/report/42`; POST gives 405 | FLAWLESS | HTTP test |
| 18 | P-8: CSV has a BOM, a safe filename, no-store and per-column formatters | All four | BOM `EF BB BF`; `sales report 2026/10.csv` becomes `sales_report_2026_10.csv`; `Cache-Control: no-store`; the formatter turned 123 into `1.23`; `=cmd` became `'=cmd` | FLAWLESS | HTTP test |
| 19 | P-9: retry is opt-in and never runs in a savepoint | As stated | Off by default (1 attempt); opt-in makes 3 attempts; on success the failed attempt leaves nothing; nested: inner 1, outer 1 | FLAWLESS for the point | CLI script. A related savepoint defect is P1-T01. |
| 20 | P-10: rate limit and idempotency on DB tables with per-app names | Works on named tables | Rate limit 3 ok, the 4th refused, a new window allowed; works on the real IMS `rate_limits` table. Idempotency: new, then busy (409), then done (replays the 303). Bad table names refused. | FLAWLESS | CLI script |
| 21 | P-11: `testDatabaseName` env override | Override, default, refuse | Reads the env var; falls back to the default; `ims_db` refused with exit 2 | FLAWLESS | CLI script |
| 22 | P-12: 1.x class names and compat globals still load | All load | All 17 `Bizlq\Core` 1.x names load (two are interfaces). The globals alias works. A class name the app already owns (`Flash`) is kept. `e(null)` works. | FLAWLESS | CLI script. Behaviour change: P1-T01. |
| 23 | P-13: the `read_only` mapping is app-defined | Default plus override | By default an unsafe request on a `read_only` business gets 403; an app override returned 402; an unknown state is refused | FLAWLESS | CLI script |
| 24 | P-14: one trusted-proxy setting drives ip, https and the secure cookie; XFF ignored without it | As stated | Without trust: ip 127.0.0.1, secure 0, no Secure flag, even with XFF and X-Forwarded-Proto sent. With trust: ip 9.9.9.9 (first XFF hop), secure 1, cookie `secure`. | FLAWLESS | Two servers, HTTP test |
| 25 | `gen_large.php` own checks | 0, 0, 0 | 2000 products, 20000 sales, 190 returns, 2 noise businesses, 53 s; drift 0, last balance 0, revenue 0 | FLAWLESS | `gen.txt` |
| 26 | Independent SQL on the generated data | Clean | All 0: stock vs movements, balance chain (by id and by time), negative balances, revenue and COGS per tenant, sale header vs lines, orphans, cross-tenant rows, returns before sales; all 23 declared foreign keys hold | FLAWLESS | queries below |
| 27 | Docs: CHANGELOG "Breaking" heading (time zone, Phone) | Present | Present, with both | FLAWLESS | `CHANGELOG.md` |
| 28 | Docs: README transition note | Present | Present ("Transition:" paragraph) | FLAWLESS | `README.md` lines 60 to 69 |
| 29 | Docs: IMS docs mention the new gates | `kernel` gate in TESTING.md | Only REVAMP-LOG mentions it. TESTING.md still says "22 gates ... 16 of them again with it on"; the real numbers are 25 and 14. | FLAWED | P1-T08 |
| 30 | No regressions versus Phase 0 | Same results | Phase 0 code on the same machine: 1408 checks in 24 gates with every per-gate count identical; Phase 1 adds the `kernel` gate (+122). Plan results identical. | FLAWLESS | Phase 0 rerun |

### Kernel table 3.2, row by row

| Piece | State |
|---|---|
| Kernel, Router, routes as data | Working: base path, path parameters, method per route, flags, 404/405 |
| Url | Working: `Router::url` with base path, encoding, extra parameters go to the query |
| Request, Response | Working: html, text, json, redirect 301/302/303/307/308, csv stream, file, status pages; nothing exits |
| Context, `Context::system` | Working (P-6) |
| Clock, SystemClock, FixedClock | Working; Africa/Lagos |
| Guard (Abilities) | Working: implication map, limits, `authorize` throws Forbidden, which becomes a 403 and calls the `denied` hook |
| Settings | Working: typed, validated, ability enforced, stored values fall back to the default when invalid. Audit row and per-request cache are left to the app. |
| Events | Working: exact class, then parents and interfaces |
| Session | Working: strict mode, idle timeout, regenerate, destroy, early close, Secure behind a trusted proxy |
| Csrf | Working: form field or `X-CSRF-Token`, empty token refused |
| Database | Working: `+01:00`, opt-in retry at the outermost level, counter and timer, `afterCommit`. See P1-T01. |
| Form | Working: money to kobo, phone, date, in, qty |
| Upload | Working: sniffed type, a fake image refused, a PNG with a payload re-encoded clean under a random name |
| Idempotency | Working (P-10) |
| View | Working: layout, sections, escaping |
| `ui_*`, AppShell, AuthShell, PrintDocument | Deferred to Wave A, with a reason |
| Autoloader | Core PSR-4 present. `Ims\`/`Crm\` namespaces are an app concern for Phase 2. |
| Testing | Partial: guard and in-process kernel. No business or user factories, fixed-clock helper or mail/Paystack stubs, and no deferral stated (P1-T06). |
| RateLimiter, Csv, NonceStore | Working |
| Static reset hook | Working: runs on every new Context |

## Findings

### P1-T01 (S2): a lock wait timeout inside a savepoint leaves the savepoint's earlier writes in place

Steps:
1. Run an outer `Database::transaction`.
2. Inside it, run an inner `Database::transaction` that updates row 1, then waits on row 2, which another connection holds. Use `innodb_lock_wait_timeout = 1`.
3. The caller catches the 1205 error and continues. The outer transaction commits.

Expected: the inner unit is undone as one unit, so row 1 keeps its old value. 1.1.1 did this: it always ran `ROLLBACK TO SAVEPOINT`.

Actual:
- Row 1 ends at 99, and that write is committed.
- `savepoint()` skips the rollback for every "retryable" error, and 1205 is in `RETRY_CODES`.
- The code comment says "after a deadlock InnoDB already rolled everything back". That is true for 1213. It is not true for 1205: with `innodb_rollback_on_timeout = 0` (the server default here) only the last statement is undone and the transaction stays open.

Impact:
- This is an undocumented change from 1.x behaviour.
- Any caller that catches a nested failure gets a half-applied unit, for example "record the feed row, ignore failure".

Fix: roll back to the savepoint for 1205, and skip the rollback only for 1213.

### P1-T02 (S3): an off-origin POST redirect is detected by host only

Steps: on a POST, return a redirect to the same host on a different port (`http://127.0.0.1:8091/sso/callback` from `127.0.0.1:8090`), or from https to http on the same host.

Expected: both are another origin, so the response becomes the 200 refresh page. `form-action 'self'` blocks them otherwise.

Actual: both stay 302. Only a different host name becomes 200.

Impact: test servers and local setups that run the two apps on one host with different ports, which is the case for SSO hops.

Fix: compare scheme, host and port.

### P1-T03 (S3): plan step 2, "settle the four divergences", was not done and is not mentioned

Expected: one decision each for `Sanitize` money and decimal, `e(?string)`, the components and the CSP policy.

Actual:
- `Sanitize`: the IMS `Sanitize::money` and `Sanitize::decimal` (in `src/Helpers/helpers.php`) have no core version.
- `e()`: the IMS `e(string)` still differs from the core `e(?string)`.
- Components: deferred to Wave A, with a reason.
- CSP: the IMS policy (`style-src 'unsafe-inline'`, no `form-action`, no `frame-ancestors`) differs from the kernel default, and the difference is not recorded as intended.

REVAMP-LOG Phase 1 says nothing about step 2 except the components.

### P1-T04 (S3): the large data set has no transfers, locations or business days

Expected (step 3): "one heavy business (10,000 products, 100,000 sales, returns, transfers) plus noise businesses".

Actual:
- `stock_transfers`, `locations`, `stock_by_location` and `business_days` all have 0 rows.
- Every business is Enterprise, but has no locations.
- Every business has `operating_mode = daily` but no open or closed day, so every page shows the open-day prompt.
- The generator writes no `sale_payments` table rows. That table does not exist in this schema, so this point is noted only.

Impact: Wave B budgets for per-location stock, transfers and day-scoped reports would be measured on a data set that never takes those paths.

Smaller points:
- The data is not fully deterministic, because dates are relative to "today".

### P1-T05 (S4): the Phone change has no IMS-level test

Expected (step 4): the Phone change is "tested in both" apps.

Actual:
- In the IMS, only the vendored core vectors run, through the `core` gate.
- No IMS test checks that, for example, a customer saved as `+234 0803 123 4567` matches a sale on `08031234567`, or that `0713...` is now refused at the till or on the order page.
- The CRM cannot test it until Phase 4.
- `phone_report.php` is useful, but it is read-only and does not honour `IMS_TEST_DB`. It always reads the dev database.

### P1-T06 (S4): `Testing` is only partly built, with no deferral stated

Expected (3.2): test database guard, business and user factories, HTTP and in-process kernels, fixed clock, stubs for mail, Paystack and the other app, and the large data generator.

Actual: core `Testing` has the guard, the in-process request and the body reader. Factories and stubs are neither present nor listed as deferred. The generator lives in the IMS, which is reasonable.

### P1-T07 (S4): release and exit for the CRM, and no tag

Expected:
- vendored "into both apps", with `check-lock.php` passing
- a release 2.0.0

Actual:
- The CRM stays on 1.1.1 by agreement with the Customers app. `php bin/check-lock.php ims/core.lock crm/core.lock` exits 1 ("different majors"). The README says this is intended.
- There is no `v2.0.0` git tag in core, while `v1.0.0` to `v1.1.1` exist.

The CRM half of the Phase 1 exit is therefore deferred to Phase 4. That is acceptable if the owner signs it off. The plan text should be updated so the exit reads as met.

### P1-T08 (S4): TESTING.md has stale gate counts

Steps: read `docs/TESTING.md` lines 59, 82 and 265.

Expected: 25 gates, 14 again with the integration on, and the new `kernel` gate.

Actual: it says "22 gates" and "16 of them again", and does not name `kernel`, `gen_large.php` or `phone_report.php`.

### Observation (not a defect of Phase 1): a tripwire alarm caused by outside activity

My Phase 0 comparison run reported "DEV DATABASE CHANGED". The cause:
- `ims_db.sso_codes` and `sso_sessions` were written at 06:40:05.
- `integration_nonces` and `rate_limits` were written at 06:40:50.

The likely source is a sign-in from the Customers app and its scheduled pull on the dev host. It was not the suites: a rerun of the `sso`, `lookup` and `integration` gates changed nothing, and both Phase 1 runs reported the database untouched.

So the tripwire works. It can also fail a clean run while someone uses the dev apps. TESTING.md should say so.

## Proof scripts

The scripts are in my scratchpad and are not committed:
- `qa_cli.php`: 39 checks (two early failures were my own test errors on interfaces) over Context, Abilities, read_only, Router, Database, RateLimiter, Idempotency, Settings, Events, Reset, Form, View, Upload and the 1.x names.
- `qaapp/index.php`: a small App on the core worktree, served by `php -S` on ports 8291 (no trusted proxy) and 8292 (trusted 127.0.0.1), driven with curl.

Results: every point passed except the two defects above (P1-T01, P1-T02).

## Large data generator and page timing baseline

Generator: `IMS_TEST_DB=ims_p1qaperf_test php database/tools/gen_large.php --products=2000 --sales=20000 --noise=2`.
- Time: 53.4 s.
- Rows: 4 businesses, 2,400 products, 24,000 sales, 48,284 lines, 226 returns, 50,910 movements, 48,452 ledger rows.
- Own checks: drift 0, last balance 0, revenue 0.

Server: `IMS_TEST_DB=ims_p1qaperf_test php database/tests/serve.php 8193`, signed in as `perf2`.

Each page was fetched 4 times with curl (`time_total`). All returned 200 with no PHP notices, warnings or errors. This is a first baseline, not a pass or fail.

| Page | Times (s) | Median (s) | Size |
|---|---|---|---|
| `index.php` | 0.29, 0.75, 0.21, 0.24 | 0.27 | 49.8 KB |
| `sales.php` | 0.37, 0.26, 0.50, 0.33 | 0.35 | 66.2 KB |
| `inventory.php` | 0.29, 0.20, 0.17, 0.14 | 0.19 | 78.7 KB |
| `movements.php` | 1.43, 1.47, 1.68, 1.51 | 1.49 | 222.6 KB |
| `reports.php?report=sales` | 0.24, 0.38, 0.19, 0.34 | 0.29 | 422.4 KB |
| `products.php` | 0.27, 0.17, 0.15, 0.30 | 0.22 | 88.2 KB |
| `reports.php?report=profit` | 0.12, 0.13, 0.16, 0.16 | 0.15 | 44.2 KB |

Notes on the timings:
- `movements.php` is the slowest page by far: about 1.5 s on only 50,910 movements. Look at it first in Wave B.
- Every page shows the open-day prompt, because the generator creates no business day (P1-T04). The dashboard figures for "today" are therefore not representative.
- The data set is one fifth of the plan's size. Timings at 10,000 products and 100,000 sales will be higher.
