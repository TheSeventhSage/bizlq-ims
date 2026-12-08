# Revamp log

One entry per phase or wave of [REVAMP-PLAN.md](REVAMP-PLAN.md): what was built, the evidence, and what the two review agents found. After each phase:
- the logic reviewer brute-tests the implementation and judges whether it is the best method;
- the tester checks the result against the desired outcome and records findings in [TEST-FINDINGS-LOG.md](TEST-FINDINGS-LOG.md).

---

## Phase 0: safe tests (2026-10-11, branch `revamp/phase-0`)

### What was built

- **Test environment.** `database/tests/_test_env.php` is the single test environment. It:
  - sets `IMS_TESTING`;
  - pins `DB_NAME` to `IMS_TEST_DB` (default `ims_test`) and refuses any name not ending in `_test`;
  - refuses if `DB_NAME` was already set to something else;
  - sets the integration constants, with the other app as a stub or unreachable (`127.0.0.1:9`).
- **Entry points.** `database/tests/_test_bootstrap.php` boots the app through it and checks the connected database ends in `_test`. Every suite, plan script, helper and the demo script now boots through it; none boots `src/bootstrap.php` directly.
- **Config.** `config.php` and `config.example.php` now say `defined('DB_NAME') || define(...)`. No environment variable can redirect the production database; only a test entry point that runs before config can.
- **Outside services.** Under `IMS_TESTING`, `Mailer` writes to `logs/test-mail.log` instead of sending, and `Paystack::request` throws.
- **Runner.** `database/tests/run_all.php` drops and rebuilds the test database from the migrations, then runs the 22 gates with the integration off and 16 with it on (the same lists as CI). It fingerprints every table of `ims_db` before and after the run and fails the run if anything changed. Options: `--only`, `--no-reset`, `--plan`.
- **Router.** `database/tests/_router.php` is the router for `php -S` (the `/o/<slug>` route). It loads the test environment itself, because the server's prepend file does not run for a router script.
- **Test server.** `database/tests/serve.php` serves the test database on port 8090. The browser tools now default to it.
- **Race suite.** `database/tests/plan/plan_race.php` holds a row lock so two people clash on every run (RACE-01 to RACE-05).
- **CI.** The workflow runs `run_all.php` on `ims_test`.
- **Docs.** `docs/TESTING.md` and `database/tests/README.md` are updated.

### Evidence

| Check | Result |
|---|---|
| `run_all.php` on a database rebuilt from zero | 1,468 of 1,468 checks pass. The 22 gates give 883 checks, the same as test run 1; the integration-on pass adds 585. |
| `ims_db` fingerprint (CHECKSUM of all 63 tables) before and after a full run | identical |
| Tripwire self-test: a scratch database changed mid-run | the run failed with "DEV DATABASE CHANGED" while all 88 checks passed |
| `IMS_TEST_DB=ims_db php database/tests/money_scenarios.php` | refused, exit 2, before connecting |
| A script that sets `DB_NAME` to `ims_db` first | refused |
| `/o/demo-shop` and `/o/nope-slug` on the test server | 200 with the business's order page; 404 |
| Browser smoke (headless Chrome, 12 pages, demo business on `ims_test`) | no page or script errors; the only 404 is the browser's automatic `/favicon.ico` (the app has no icon) |
| Plan suites with the integration on (`plan/results/phase0.jsonl`) | 61 cases: 18 pass, 43 fail |

**How 61 cases reconcile with run 1:**
- Run 1 had 56 cases: 16 pass, 40 fail.
- The 5 new race cases all fail.
- STK-05 and STK-05b now pass, because a fresh database has no dev drift. They are only meaningful on a dev copy, which is Phase 2's report.
- So: 16 + 2 = 18 pass, and 40 − 2 + 5 = 43 fail.

### Found while building

- **The test router read the real `ims_db`.** `php -S` does not apply `auto_prepend_file` to the router script. A routed request (only `/o/<slug>`) connected to `ims_db`. The requests were read-only, and the fingerprint proves no write happened. Fixed, and now guarded by the tripwire.
- **A startup warning pollutes captured output.** "Module openssl is already loaded" comes from the dev `php.ini` loading openssl twice (same as CRM-020). It is filtered out of captured output; the `php.ini` fix is an ops task.
- **`run1.jsonl` was at risk.** The plan harness defaulted to appending to `run1.jsonl`, the historical record of run 1. The default is now `adhoc.jsonl`.

### Plan steps answered differently, and why

- **Step 5** (suites stop deleting global rows): no longer needed. On a database rebuilt for every run, deleting rate limits or circuit state touches nothing real. The tripwire proves the dev database is never touched.
- **Step 8** (characterisation tests): the 1,468 existing gate checks plus the 18 passing plan cases are the characterisation set. Phase 2 must leave every one of them unchanged.

### Review agents

**Logic reviewer: SOUND WITH FIXES** ([reviews/phase0-logic.md](reviews/phase0-logic.md)). 14 findings, all accepted. Fixed on the same branch, then re-tested:

| # | Finding | What was done | Evidence after the fix |
|---|---|---|---|
| 1 | `run_all` said ALL GREEN when a suite never connected (`die()` exits 0) | A suite passes only with exit 0, at least one check, and every check passing. The IMS `Database` exits 1 in the CLI when it cannot connect. | `run_all` fails on 0 checks |
| 2 | `run_all` could hang on a noisy child (stdout read before stderr) | One pipe for both streams (`2 => ['redirect', 1]`), in `run_all` and `plan_race` | full runs complete |
| 3 | The race suite counted lock waits across the whole server, so unrelated waits made known bugs pass | It counts only waits of its own child connections on its own database, excluding the lock holder | With 2 unrelated waits parked on another database, all 5 cases still FAIL correctly |
| 4 | RACE-02 would hang against the planned day-lock fix, and its assertion was wrong for a correct fix | The close now runs as a third person. Safe means the sale is refused, or the close finishes after the sale. | On today's code the close finishes 0.04 to 0.07 s before the sale: FAIL, 3 of 3 runs |
| 5 | Tests connect as root, so `ims_db` can still be named directly | Support added for a scoped test user (`IMS_TEST_DB_USER`/`PASS`; config guards `DB_USER`/`DB_PASS`), checked by the guard gate when set | **Open, owner task:** the grant needs `mysqlcheck --repair mysql db` on this XAMPP first. Not done unattended. |
| 6 | The tripwire missed schema changes, auto-increment bumps, triggers, views and routines | The fingerprint now covers data plus schema, `auto_increment`, triggers, views and routines | "data and schema fingerprint identical" after the full run |
| 7 | The CRM URL guard accepted the dev CRM | Only `127.0.0.1`, `localhost` or `*.invalid` hosts. The SSO suite uses `crm.invalid`. | guard gate: a real CRM address is refused |
| 8 | `--only` with a wrong name ran nothing and said green | Unknown names and unknown arguments stop with exit 2 | |
| 9 | The name guard accepted `crm_test` and a trailing newline | Pattern `^ims(_[a-z0-9]+)*_test\z` | guard gate checks both |
| 10 | Browser tools could drive the dev host | The test router sends `X-IMS-Test-DB`; every tool refuses without it (exit 3). Browser README rewritten. | dev host refused; test server: no browser errors on 23 pages |
| 11 | Router: unknown paths gave 302 under `php -S`, 404 under Apache | The router answers 404 for missing files | `/nope.php` 404 |
| 12 | A refusal under `php -S` was a fatal "STDERR undefined" | Refusal message works in both the CLI and the web server | |
| 13 | No gate proved the exit criterion | New `guard_scenarios.php` (16 checks), first in `GATES` | 16/16 |
| 14 | Small items | The tripwire says when it is skipped. `csp` and `core` were dropped from the integration-on pass (they never touch it). | |

**After the fixes:** `run_all --plan` gives 1,394 of 1,394 checks. The total changed from 1,468 because the two pointless re-runs (90 checks) went and the guard gate (16) came in. The plan suites are unchanged (61 cases: 18 pass, 43 fail). The dev database's data and schema fingerprint is identical.

**Tester: partly flawed at de0319d** ([reviews/phase0-tests.md](reviews/phase0-tests.md)). Data protection held: no test reached `ims_db`, and the plan results matched run 1 case by case, except for the documented differences. 12 findings:

| Finding | Status |
|---|---|
| P0-T01 false green on a missing database; P0-T02 browser tools could drive the dev host; P0-T03 smoke exits 1 on a favicon 404; P0-T05 CRM URL accepted the dev CRM | Fixed. These were the same faults as logic findings 1, 10 and 7; smoke now ignores the browser's automatic favicon request. Smoke: no browser errors on 23 pages. |
| P0-T04 the core gate's replay check fails when runs share the machine (one shared nonce file) | Fixed in core: one nonce file and one stub log per run, keyed by port. 6 parallel runs: 6 of 6 pass (the tester saw 5 of 6 fail). |
| P0-T06 `csp_check.js` fails 5 checks | Fixed. The demo script takes `create enterprise`, and the old native-dialog check now checks the in-app dialog. Full run: exit 0, "CSP OK", 82 controls on 16 pages, no native dialog. It takes 5 min 44 s on the single-threaded test server. The demo also now posts its opening stock through the ledger: it used to write `inventory` directly. |
| P0-T07 step 1 half done (no `crm_test`, no core guard) | The core guard now exists (`Bizlq\Core\Kernel\Testing`, core 2.0). `crm_test` is the Customers app's own Phase 4 adoption, agreed with its session. |
| P0-T08 the characterisation set calls old models that later phases delete; no recorded outputs | Fixed by a new `golden_scenarios.php` gate. One fixed scenario (VAT, line and order discounts, a credit sale, a part payment, a return against a credit note) records 13 figures read from the tables in `golden/figures.json`. Every figure was checked by hand. A one-kobo change in the file fails the gate. Each wave re-points the scenario at the new code, and the figures must not move. |
| P0-T09 stale docs pointing at the dev host or `ims_db`; P0-T10 the scheduled pull was not explained | Fixed in TESTING.md (layer 4, the CI paragraph, the whole-suite command, M1, `csp_check`, the scheduled pull), README step 6, and the browser README |
| P0-T11 the tripwire skips some tables and is silent when skipped | It now prints when it is skipped, and covers schema too. The three excluded tables are written by the Customers app's pull on dev; tests only touch them in `ims_test`. |
| P0-T12 plan result files pile up | `plan/results/.gitignore` keeps only `run1.jsonl` and `phase0.jsonl` |

**Phase 0 closed.** `run_all --plan` gives 1,408 of 1,408 checks: 24 gates including `guard` (16) and `golden` (14), plus 14 with the integration on. The plan suites are unchanged (61 cases: 18 pass, 43 fail). The dev database's data and schema fingerprint is identical. **One open owner task:** to enable the scoped MySQL test user, the XAMPP `mysql.db` index needs `mysqlcheck -uroot --repair mysql db` first.

---

## Phase 1: core 2.0 kernel (2026-10-12; core branch `v2-kernel`, IMS branch `revamp/phase-1`)

### What was built

- **`bizlq/core` 2.0.0** (core commits `feac1e4`, `9e7e720`): the kernel in `Bizlq\Core\Kernel`.
  - **Pipeline and routing:** `Kernel` (one fixed pipeline), `App` (the hooks each app fills in), `Router` and `Route` (auth kinds public, user, ability and signed; flags; named URLs; legacy aliases answering 308).
  - **Requests and responses:** `Request` (raw URI and body kept for signatures; one trusted-proxy list), `Response` (no exits; streamed CSV; an off-origin redirect after a POST becomes a 200 refresh page).
  - **Who and what:** `Context` (with system contexts for jobs, and a null business for cross-business jobs), `Abilities` (implication map and limits), `Forbidden` and `HttpError`, `Clock` with `SystemClock` and `FixedClock`.
  - **State:** `Session` (strict mode, idle timeout, login rotates the CSRF token, safe return path), `Settings`, `SettingsSchema`, `SettingsStore` and `DbSettingsStore`, `Events`, `RateLimiter`, `Idempotency`.
  - **Helpers:** `Form`, `Upload`, `View`, `Testing`, `Reset`.
  - **`Database`:** `afterCommit()` runs on the outermost commit and is dropped on rollback; deadlock retry is opt-in and outermost only; a query counter and timer; the `+01:00` session time zone; `inTransaction()` no longer connects.
  - **Also:** `Csv` (formula-safe; numbers stay numbers); `Csrf` takes the `X-CSRF-Token` header; `Phone` gets the CRM-011 and CRM-017 rules, 10 new vectors, and `Phone::stillValid()`.
  - **Docs:** CHANGELOG with a "Breaking" heading (time zone, Phone), as the Customers app asked; README section and transition note.
- **API agreed with the Customers app session** before and during the build. Its 14 review points were all accepted, including: opt-in retry, verifier hooks for signed routes, the revalidate hook returning a Response, the return path, CSRF rotation on login, POST-to-other-origin, null-business system contexts, legacy aliases, CSV options and the trusted-proxy setting. It stays on 1.1.1 until its Phase 4.
- **IMS:**
  - core 2.0 vendored (`core.lock` 2.0.0, tree `2630c0e2886f`);
  - new `kernel` gate runs the vendored kernel suites, the database half on `ims_test`;
  - `database/tools/phone_report.php` (read-only);
  - `database/tools/gen_large.php`, the large data set: one heavy business plus noise businesses in `ims_perf_test`, deterministic, refuses non-test databases, and ends by checking stock drift, last balance and ledger revenue against the lines.

### Evidence

| Check | Result |
|---|---|
| `core/tests/kernel_scenarios.php` (no database) | 97/97, including every request logged exactly once |
| `core/tests/kernel_db_scenarios.php` | 25/25. Includes a forced real deadlock: the victim retries once and commits (value 101 proves the failed attempt left nothing), and without opt-in the deadlock surfaces. |
| `core/tests/core_scenarios.php` with the new phone vectors | 81/81; 6 parallel runs, 6 of 6 green |
| IMS `run_all --plan` on core 2.0 | 1,530 of 1,530 checks (25 gates, `kernel` 122/122). The plan suites are unchanged (61 cases: 18 pass, 43 fail). The dev database's data and schema fingerprint is identical. |
| Phone report on the dev data (read-only) | All 18 stored numbers pass the new rule |
| `gen_large.php` at small scale (500 products, 3,000 sales) | stock drift 0, last balance mismatch 0, ledger revenue minus lines 0 |

### Found while building

- **`Money::parse` never returns null.** It strips junk silently, so `"abc"` would become ₦0. `Form`'s money rule checks the shape first.
- **The kernel's crash handler opened a database connection** just to ask "in a transaction?". `Database::inTransaction()` now answers without connecting.
- **The IMS `rate_limits` column is `attempts`, not `hits`.** The core `RateLimiter` matches the real schema.
- **Generator bugs caught by its own checks:** `array_rand` returns a scalar for one item; child rows flushed before their parents broke foreign keys. Fixed by flushing parents first and adding the sale row before its lines.

### Deferred, with reason

- **Merging the two apps' `ui_*` components and `AppShell` into core moves to Wave A** (Platform), where the shell is built against real pages. Designing them before a page uses them would be guesswork.
- **The shared migration runner** stays deferred to Phase 5, as the plan says.

### Review agents

_(running)_

---

## Phase 2: bridge (2026-10-12, branch `revamp/phase-2`)

### What was built

- **Bootstrap split.** `src/load.php` loads config, the core and its aliases, `helpers.php`, the class-map autoloader and the error handlers, and sends nothing. `src/bootstrap.php` (the old pages) is load plus the same headers, CSP and tenant session as before.
- **Autoloader instead of glob.** The glob that required all 38 models and every helper on each request is gone. A generated `src/classmap.php` (`database/tools/build_classmap.php`) maps 55 classes, including the files whose names differ from their classes (`ExpenseModel` in `FinancialModel.php`, the opening and closing stock models in `StockModel.php`, `ProductLifecycleModel` in `LifecycleModel.php`, the two integration stores). An `Ims\` namespace loader serves new code. The architecture gate fails when the map is stale.
- **One `Database`.** The IMS copy is deleted. `Database` is now an alias of the core class, like `Money` and `Phone`. All 9 methods the old code uses exist with the same signatures. New: the `+01:00` session time zone, `afterCommit`, opt-in retry and query stats.
- **Front controller.**
  - `public/app.php` runs `Bizlq\Core\Kernel\Kernel` with `Ims\Kernel\ImsApp`.
  - `public/.htaccess` sends only paths with no real file or folder to it, so every old page is still served directly. The test router does the same.
  - `ImsApp` uses today's rules: user active and verified in their own business, 2FA enrolment gate, paywall to `upgrade.php`, abilities from `Permission`, features from the tier, refusals audited through `Permission::recordDenial`, slow requests logged.
  - Its only route is `/_kernel/ping`. Real routes arrive module by module from Wave A.
- **Shim.** `Tenant::id()` reads the routed request's `Context` first (`CurrentContext`), then the session as before.
- **Architecture gate** (12 checks): the class map is current; `Database` is the core class; no model glob; the bootstrap goes through `load.php`; exactly one CSP header on an old page, a routed page, a kernel 404 and the order route; routed pages have no `unsafe-inline` styles; unknown paths get the kernel's 404.
- **`database/tools/data_health.php`**: a read-only report of orphans, legacy rows, drift and setup gaps.

### Evidence

| Check | Result |
|---|---|
| `run_all --plan` before and after the bootstrap split and Database swap | 1,530 of 1,530 both times; nothing moved |
| Final `run_all --plan` | 1,542 of 1,542 (architecture gate added). The dev database's data and schema fingerprint is identical. |
| Plan suites | 61 cases: **19 pass, 42 fail**. **OPS-04 (RV-18) now passes:** the session time zone is `+01:00`, and the database date equals the app date. The case checked for a string in the deleted IMS `Database.php`; it now checks the behaviour itself. |
| Real dev site `http://ims.bizlq.test` through Apache | `/_kernel/ping` answers from the kernel with 1 CSP header; `login.php` still 200 with 1 CSP header; an unknown path 404 |
| Stale class map | adding a stray class makes `build_classmap.php --check` exit 1 |
| Large data set (`gen_large.php`, full size) | 110,000 sales, 220,019 lines, 232,124 movements, 11,000 products in 232 s; stock drift 0, last balance mismatch 0, ledger revenue minus lines 0 |

### Deviations from the plan, with reason

- **`Tier` and `Plan` stay uncached on the old pages.** Code paths and tests change the tier or plan within one request and then read it back (upgrade, payment grants, tests). A static cache would serve stale answers there, a behaviour change. The saving was only worth having on pages Wave A rewrites anyway. Routed pages read features and access from the `Context`, built once.
- **The old-key mapping in `Permission` moves to Wave A**, where the ability catalogue actually changes. Until then the keys are unchanged, so there is nothing to map.

### Owner decision needed: dev data clean-up

`php database/tools/data_health.php --db=ims_db` (read-only) found 82 rows. They block only the foreign-key and NOT NULL migrations (S12, S14) in later waves, not Wave A.

| Rows | What | Proposed action |
|---|---|---|
| 28 cost lots in businesses #596 to #1252 | Their product no longer exists. These are leftovers of deleted test businesses: the old test clean-up lists missed `cost_lots`. | Delete them; they belong to no real business. |
| 2 ledger rows, business #445 | Reference a sale that no longer exists | Inspect, then delete or re-link |
| 16 legacy snapshot movements, 12 negative balances, business #1 | RV-22 legacy rows | Tag as `legacy` (S15) and correct after a physical count (Phase 6) |
| 12 products whose stock differs from the ledger (business #1: 5, #445: 4, #878: 3) | Drift (RV-22) | Correct after a physical count (Phase 6) |
| 7 businesses with no Main location | Today SMB businesses have none | Created automatically by the Locations module (S11); no decision needed |
| 5 users on the legacy role only | `users.role_id` is NULL | Given the Owner role by the Identity migration; no decision needed |

### Review agents

_(running)_

### Phase 1 review results

**Logic reviewer: SOUND WITH FIXES** ([reviews/phase1-logic.md](reviews/phase1-logic.md)). Every finding was reproduced by the reviewer against MariaDB 10.4. All fixed in core `aa07ae5`, each with a regression test:

| # | Finding | Fix |
|---|---|---|
| 1 | **A failed savepoint could commit half its work.** On a lock-wait timeout only one statement was undone. After a deadlock, later writes ran in autocommit and the commit "succeeded". | A failed savepoint always rolls back to the savepoint. After a deadlock the transaction is marked dead: further statements and the commit throw, carrying the deadlock, so an opted-in retry runs the unit again cleanly. Tests: "a timed-out savepoint leaves none of its earlier writes", "after a deadlock in a savepoint, later writes are refused and the commit fails", "with retry the whole unit runs again cleanly and commits once". |
| 2 | **Refusals were audited, and idempotency keys released, before rollback** of an open transaction | Rollback first in every catch. Test: "a refusal is audited after the open transaction is rolled back". |
| 3 | A 420 KB PNG claiming 12000x12000 pixels caused an out-of-memory error | Refused over 25 megapixels before decoding. Test with a crafted header. |
| 4 | Idempotency replayed an error redirect as "already saved" | Only a redirect without an error flash is replayed |
| 5 | Nested layouts lost the inner layout | Fixed, and an unclosed `start()` is refused |
| 6 | A 20-digit amount gave a 500 | Numbers over 15 digits are refused in forms and settings |
| 7 | `safeReturn` accepted a tab (browsers strip it into `//`) | Every control byte is refused |
| 8 | Phone accepted 0700, 0800, 0900 | Refused (vanity, toll-free and premium in the NCC plan). Vectors added; the dev data report is still 18 of 18 valid. |
| 9 | CSV quoted negative numbers held as text | Plain numbers are left as numbers |
| 10 | Retrying lock-wait timeouts could hold a request about 150 s | Only deadlocks retry |
| smaller | 61 s rate window; integer enums refused "7"; unchecked box refused; ability on signed routes; no `Allow` on 405; missing ability found only at request time; query counter gaps; no early session close | All fixed: exact window; enums match text; null is off; `ability()` refuses public and signed routes; `Allow` sent; checked at boot; begins, commits and failures counted; `closeSession` flag |
| documented | `Settings::set` writes no audit; no test factories in core; `gen_large` has no locations, transfers or days (every movement `location_id NULL`) | `Settings::set` is the low-level call, and the IMS `SettingsService` audits. Factories stay per app (schemas differ). `gen_large` grows locations and transfers with the Stock module (Wave C). |

After the fixes: core 81/81, kernel 108/108, kernel_db 30/30. IMS `run_all --plan`: 1,558 of 1,558 (kernel 138). The dev database is untouched.

**Tester:** _(resumed after the session limit; still running)_

### Phase 2 review results

**Logic reviewer: not ready until findings 1 to 4 were fixed** ([reviews/phase2-logic.md](reviews/phase2-logic.md)). All fixed on `revamp/wave-a`:

| # | Finding | Fix and evidence |
|---|---|---|
| 1 | CLI scripts exited 0 when the database was down (cron and deploy would report success) | The `load.php` exception handler prints to stderr and exits 255 in the CLI |
| 2 | State leaked between kernel requests in one process: `Tenant::id()` stuck on the previous business; a clerk could inherit the owner flag | `Permission` and `Crm` caches register `Reset` hooks. `ImsApp` resets at the start of each request and clears `CurrentContext` at the end. **Proved:** with the reset disabled the test fails ("200 then 200"); with it, an Owner request then a Cashier request gives 200 then 403. |
| 3 | No test of ImsApp's signed-in path | The Settings gate covers: signed out; unverified or deactivated (now signed out, as `Auth::require` does); expired plan to `upgrade.php`; 2FA enrolment on routed pages; Owner versus Cashier |
| 4 | Redirect loop behind a TLS proxy (`TRUSTED_PROXIES` undefined) | `TRUSTED_PROXIES` is in `config.example.php` with the reason. **Deploy note:** behind a proxy, list its address. |
| 5 | `data_health.php`: a ledger query took 60 s for 300 sales; the orphan check looked at only 4 tables; order lines mislabelled | Grouped queries (the whole report takes 0.4 s on dev and 23 s on the 232,000-movement set). The orphan check now covers every table with `tenant_id`. **It now finds 928 rows of deleted test businesses** (audit and other leftovers), 1,010 rows to decide in all. |
| 6 | The class map generator missed readonly classes, enums, attributes and nested classes | It uses PHP's tokenizer. Proved with a probe file: all three tricky declarations found; anonymous classes and `::class` ignored. |
| 7 | Missing assets ran PHP (about 45 ms each) | `.htaccess` and the test router give missing css, js, images and fonts a plain 404 (14 ms on Apache) |
| 8 | 2FA redirect on public routes; a rejected user's session not destroyed | The gate runs only on `user` and `ability` routes; rejected sessions are destroyed. (The unused saved return address is harmless.) |
| 9 | 5 extra plan queries per routed request | `Plan::accessOf($business, clock)` on the row already loaded |
| 10 | The Phase 2 exit was not fully met | The browser sweep was re-run on Phase 0's fixed tools. The orphan decisions are listed for the owner (now 1,010 rows). |

**Isolation incident, reported by the reviewer.** It ran `database/run_jobs.php`, `migrate.php` and `backup.php` with `IMS_TEST_DB` set. Those dev scripts do not load the test guard, so they connected to `ims_db`:
- `migrate.php` applied nothing;
- `backup.php` only read;
- `run_jobs.php` ran its routine housekeeping, deleting expired SSO codes, old SSO sessions and perhaps expired integration nonces.

No business data was touched; it is the same clean-up the dev scheduler runs. **Closed:** `load.php` now refuses to run any app script when `IMS_TEST_DB` is set without the test environment.

**Tester: tested 24e3182, before the fixes above** ([reviews/phase2-tests.md](reviews/phase2-tests.md)).

**What held:**
- 1,542 of 1,542, twice.
- Only OPS-04 changed in the plan cases.
- smoke.js and csp_check.js identical before and after the bridge.
- The full HTML of 13 real pages identical after normalising (only the 404 page changed, as intended).
- The session, CSRF, flash and idle timeout shared between old and routed pages.
- `data_health` read-only.

| Finding | Status |
|---|---|
| P2-T01 (S2) CLI exits 0 with the database down | Fixed (logic finding 1). Re-checked on the current code: exit 255 with the error printed. |
| P2-T04 caches not reset; P2-T05 `csp_nonce()` differs from the kernel's; P2-T08 audit rows of deleted businesses missed; P2-T10 missing assets ran PHP | Fixed in `72b0e8e`, with tests (reset leak test, nonce bridge check, all-table orphan check, asset 404) |
| P2-T06 no check that new code avoids the old exit helpers | Fixed. The architecture gate refuses exits, `redirect()`, `CSRF::require`, `Permission::require`, `$_SESSION`, `Tenant::id()` and PHP clocks in `src/Modules`; proved with a probe file that calls `exit`. 13/13. |
| P2-T02 `/o/<slug>` not yet a kernel route | Planned with the Orders module (Wave E). The route keeps working through `.htaccess` until then. |
| P2-T03 only `Tenant::id()` reads the Context; `Auth` and `Permission` do not | Stated deviation. Routed requests share the same session, so `Auth` and `Permission` already give the same answers there. The shims become necessary only for jobs and the API, which move in Waves E and F. |
| P2-T07 orphan clean-up not done | Owner decision (1,010 rows, see above); it blocks only S12/S14 |
| P2-T09 business #30 is an empty Enterprise demo leftover | Added to the owner clean-up list |
| P2-T11 `/index.php/extra` differs between the test router and Apache; P2-T12 routed pages refuse an unknown session id (strict mode) where old pages accept it | Recorded; the second is the intended hardening |
| P2-T13 TESTING.md counts | Updated |
| P2-T14 the class map check ignores a functions-only helper | By design: functions-only files load at boot (`helpers.php`) |
| P2-T15 OPS-04 rewritten in the commit that makes it pass | Noted. The old version checked for a string in a file that no longer exists; the new one checks the behaviour itself (session time zone and dates). |

**Note:** in one full run, the lookup gate's "breaker open answers instantly" took 613 ms while a browser test ran on the same machine. Three reruns gave 24 to 35 ms. It is a timing check that can trip under heavy load, not a regression.

---

## Wave A (in progress, branch `revamp/wave-a`)

### Settings module (first routed module)

- **Migration `036_settings_idempotency.sql`:** `tenant_settings`, `idempotency_keys`.
- **`Ims\Modules\Platform\Audit`:** audit rows for every plan, written in the caller's transaction, with the time from the context clock. Refusals on routed pages are audited through it (today's `AuditModel` audits Enterprise only).
- **`Ims\Modules\Settings`:**
  - **Registry:** only settings that something reads today. "Require two-step sign-in" and "cash difference that needs approval" are both still read by old pages.
  - **Service:** checks the ability; validates; writes the new table and the old `tenants` column together during the bridge; one audit row per change with before, after and who; unchanged values write nothing.
  - **Handler and view:** Tailwind tokens and `ui_*` components inside the app shell; money typed in naira, stored in kobo.
- **Routes:** `GET` and `POST /settings`, ability `settings.manage`. The front controller has the double-submit guard (`idempotency_keys`).
- **Bridge rules:** `csp_nonce()` returns the routed request's nonce, so the old layout's scripts run under the kernel's CSP. Routed pages pass their menu entry (`$activeNav`). Links on routed pages are path-only (`Urls::to`), so they work on any host.
- **Gate `settings_scenarios.php`: 19/19.**

**Found and fixed while building:**
- absolute `BASE_URL` redirects made the kernel treat a same-site POST as off-origin, on the test server;
- a template key typo (`ui_empty` takes `body`);
- a shell edit that turned `\U`/`\L` into case changes;
- the first version of the test turned on required 2FA and then wondered why the page redirected. The gate now checks that redirect deliberately.

### Owner decision still pending for Wave A

The ability catalogue and default roles (plan 3.5, section 11 item 1) were not confirmed before the night's work. The Identity part of Wave A, which renames the abilities and enforces them on every routed page, is held until you confirm, or tell me to go ahead with the proposal as written.

### Identity: abilities, roles and the guard (owner approved the proposal on 2026-10-12)

- **Migration `037_abilities.sql`:**
  - adds the approved catalogue from plan 3.5, 43 abilities with plain labels;
  - adds `role_permissions.limits`;
  - relabels the two renamed keys as "Old names".
- **Migration `037a_role_defaults.php`:** gives the four built-in roles of every business the approved defaults, and translates custom roles key for key, so they keep everything they could do.
- **Over-limit discounts:** the owner left this open, so the simpler default is chosen: an over-limit discount will be refused, with no PIN approval. The limits are stored now and enforced by the Sales module in Wave D (corrected after the Wave A review). Manager's default limit is 10% for discounts and price changes; Cashiers have no discount ability.
- **`Permission`:**
  - implication map (for example manage implies view);
  - old names still pass (`inventory.manage` to `stock.adjust`, `day.manage` to `day.open`), whether the role holds the old key or the new one;
  - `limit()`;
  - `canAny()`;
  - a refusal is a real 403 page, not a redirect (F-047).
- **`PageGuard::MAP`** (bridge): every old page and form action maps to its ability, enforced as gate 3 of `Auth::require`. A refusal is audited. The menu hides links the user cannot open. The architecture gate fails when a protected page is missing from the map, or the map names a page that no longer exists.
- **The dashboard** hides stock value, gross and net profit, and the profit chart without `financials.view`. The profit series is not sent in the page source either.
- **Deactivated users are signed out on their next click**; before, they kept working until the session expired.
- **CSRF tokens (RV-20)** on login, forgot password, reset password and super-admin login. `CSRF::verify()` refuses an array token cleanly (F-048) and accepts the header.
- **`crm.export`** is sent to the Customers app at sign-in (CRM-005).
- **Sign-out is a POST** with a token, from a small form in the menu. The Customers app's sign-out link shows a one-button "Sign out of both apps?" page: it says the person is already signed out there and that closing the page keeps the IMS session, as agreed with that app's session. A GET alone signs nobody out, and a forged post signs nobody out.

**Evidence:**
- The plan permission suite (`plan_rba`) passes **19 of 19, up from 5**: Cashier void, price change, delete, stock adjust, expense, category, the financial pages, dashboard profit, Accountant recording a sale, refusals audited, login and forgot-password tokens.
- The SSO gate passes 54/54 with the new sign-out flow.

### Platform: events, feed outbox, jobs

- **`Ims\Kernel\Bus`:** the app's one dispatcher.
- **Feed outbox:** events `SaleRecorded` and `CustomerSaved`; `FeedRecorder` writes the feed pointer in the same transaction as the change.
- **`Ims\Modules\Platform\Jobs`:** a job-type registry; `JobModel::run` delegates to it, and modules register their own types.
- **Gate `bus_scenarios.php`, 6/6:**
  - a committed change writes its pointers, and a rolled-back one leaves none;
  - a business with sync off gets none;
  - email runs through the registry, and an unknown type fails cleanly.

### Wave A closed

`run_all --plan` gives 1,592 of 1,592; the dev database is untouched. Plan cases are 33 pass and 28 fail, up from 19 and 42 at Phase 2 (all 19 permission cases now pass).

**Moved to the waves where they belong, with reason:**
- **Login, 2FA, registration and password pages stay old pages behind the guard;** they move to `AuthShell` with the Public pages (Wave F). They are protected now by tokens and the page map.
- **The super-admin pages** move in Wave F.
- **The shared `ui_*` and `AppShell` merge into core** waits until two or more modules render through the shell (Wave B onward).

**Review agents:** done; results under "Wave A review results" below.

## Wave B (branch `revamp/wave-b`)

### What was built

- **Pricing (`Ims\Modules\Tax\Pricing`, F-049, RV-07):**
  - line discount capped at the line;
  - the order discount spread with `Money::split`, so no line goes negative;
  - VAT added on top or included, per line.
  - Gate `pricing_scenarios.php` 10/10, including 150 real sales priced identically to the old code.
- **Tax module:** tax classes with a kind (standard, zero-rated, exempt; RV-28; migration 038) on the routed page `/tax-classes`. Gate 17/17.
- **Locations module:**
  - one Main location per business, created by migration 039 and at registration (S11);
  - routed page `/locations`;
  - delete runs in one locked transaction (F-058).
  - Gate 16/16.
- **Catalog module:**
  - products and categories as routed pages (`/products`, `/products/new`, `/products/{id}/edit`, `/products/export`, `/categories`);
  - cost, margin and stock value only with `financials.view`, on screen and in the CSV;
  - changing an existing price needs `prices.manage`; adding a product sets its first price;
  - margin is over the selling price and markup over cost, both labelled (F-056);
  - opening stock goes through the stock ledger, signed by the user;
  - removing a product is a soft delete;
  - a category is deleted only when no product points at it, including removed ones, so their history keeps its name;
  - every change is audited.
  - The old addresses redirect, with their actions translated (for example `products.php?action=edit&id=7` goes to `/products/7/edit`, and an old delete form post goes to `/products/7/delete` with a 308). The plan permission suite now uses the new addresses and still passes 19/19.
  - Gate `catalog_scenarios.php` 31/31. It fails (29/31) when the price-permission check is removed.
- **Whole unit factors (F-060):**
  - a unit must hold a whole number of base units, at least 2; 0.0833, 1, 12.5, 0 and -12 are refused;
  - the form takes whole numbers only;
  - migration 040 and the data-health report list any unit that breaks the rule (the dev data has one unit, factor 12, so none).

### Deviations from the plan, with reason

- **The units, barcodes and batches page stays an old page behind the guard** and moves with the Stock module in Wave C. Batches are stock, and the barcode lookup is used by the till. Only the whole-factor rule was needed now.
- **There is no "Uncategorised" bucket.** `products.category_id` is NOT NULL with a foreign key, so a product always has a category. The list still shows "Uncategorised" if a product ever points at another business's category; the gate tests that case.

### Environment note

MySQL stopped twice during the night without a clean shutdown entry. It was restarted, and InnoDB crash recovery completed normally. Nothing in the test suite depends on it staying up between runs.

### Wave B closed

`run_all --plan` gives 1,668 of 1,668; the dev database is untouched. Plan cases are unchanged at 33 pass and 28 fail: the cases Wave B could close were already passing, and the rest belong to Waves C to F (stock, money, payments, races).

**Review agents:** done; results under "Wave B review results" below.

## Wave A review results (fixed on `revamp/wave-c`)

Reports: [waveA-logic.md](reviews/waveA-logic.md) and [waveA-tests.md](reviews/waveA-tests.md). Both agreed on the main defect. New gate `wavea_scenarios.php`, 18/18; its page-check test fails (17/18) when one old check is put back.

**Fixed, each with a test:**
- **Old page checks overrode the approved roles (High, WA-T01).** 21 old pages still called `Permission::require` with old keys after `PageGuard`, so a Cashier was refused Customers, Cash-up and Batches, and a Manager Tax Classes. The page-level calls are removed; the map is the one rule. The order page's settings check now uses `orders.settings`.
- **A Cashier could see cost and profit (High).** The inventory list, its CSV and the purchase history now hide cost, value and spend without `financials.view`. The sales list, sale view, sale screen totals, the page source and the product lookup no longer carry cost or profit. (The products page was already fixed by the Catalog module.)
- **`customer_lookup.php` was unguarded (F-045).** It now checks the page map and answers 403 with an audit row; tested in the lookup gate.
- **Staff of an expired business got a 403 loop.** They now see "This business's plan has ended; ask the owner to renew it" (402), and nothing is written to the audit log. The Owner is still sent to the payment page.
- **The first sign-in after an idle timeout failed.** The timeout now starts a fresh session, so the new form token is saved.
- **Refusals were not audited on small-shop plans (WA-T03).** The audit log is written on every plan, as the plan says; only its page is an Enterprise feature.
- **Migration 043:** custom roles holding `sales.record` keep the product, stock and order pages they had; legacy `tenant_admin` users get the Owner role.
- **Settings:** the audit "before" value is read under the business row lock; amount errors are shown in naira; the menu links to Settings.
- **The menu showed links that answer 403** for routed pages. The menu now checks routed pages too (`PageGuard::ROUTES`).
- **`invoice_print.php` without an id gave a 500;** it is a 404.

**Not fixed now, with reason:**
- **Discount, price-override and below-cost limits are not enforced yet (WA-T04).** They belong to the Sales module in Wave D. The Wave A entry wrongly said over-limit discounts were already refused; that sentence is withdrawn.
- **The system Cashier no longer opens online orders.** The approved plan 3.5 roles do not give Cashier `orders.manage`. This is listed for the owner (below), not changed silently.
- **Smaller points kept for their waves:** the dashboard hides figures by label text (Reports, Wave E); super-admin sign-out is still a GET (Wave F); the token is not rotated at sign-in (Identity in Wave F); role defaults are reset outside a transaction; the Owner passes unknown ability keys; the event bus has no production dispatch yet (Wave D wires sales).

**Owner decision:** should the default Cashier role include `orders.manage`, so cashiers can confirm online orders as before?

## Wave B review results (fixed on `revamp/wave-c`)

Reports: [waveB-logic.md](reviews/waveB-logic.md) and [waveB-tests.md](reviews/waveB-tests.md). The logic reviewer checked 20,000 random baskets against its own exact implementation: no mismatch.

**Fixed, each with a test:**
- **Unit factors (F-060) let bad text through** (`'1e400'` stored 0, `'1.999'` became 2). The raw text must now be 1 to 7 digits, and migration 044 makes the column an integer with `CHECK (factor >= 2)`.
- **Pricing read the VAT rate by the original array key.** Lines keyed from 1 lost their VAT; the lines are now reindexed, and negative prices are refused.
- **`Money::split` overflowed** on a ₦100M line with a ₦10M discount. Core 2.0.1 computes each share exactly without forming the product; 200,000 random cases match bcmath.
- **Locations:**
  - a delete is refused while any stock row is non-zero (+5 and -5 no longer pass), or while any movement, sale or cash-up names the location;
  - transfers take shared locks on both locations, so a delete cannot run mid-transfer;
  - migration 044 adds foreign keys from transfers and location stock to locations, and a unique key that allows one Main per business;
  - `ensureMain` serialises on the business row and promotes an existing location called "Main" instead of crashing; migration 039 does the same.
- **Saving a product cleared a switched-off tax class.** A missing field keeps the current class, and the form lists it.
- **Rate resolution** (plan row B): `TaxService::resolve` picks the product class, then the category class, then the default class, then none; exempt and zero-rated give 0%. A switched-off class cannot be the default. It is wired into sales with the Sales module (Wave D), so live VAT does not change in this wave.
- **Routes:** `{id}` segments match digits only (core 2.0.2), so `/products/4abc/edit` is a 404.
- **Catalog:**
  - the category and tax class are locked while a product is saved, and a removed one gives a message instead of a 500;
  - photo and description changes are audited;
  - a replaced photo's old file is removed;
  - the edit form shows the current photo.
- **Old form posts to `tax_classes.php` and `locations.php`** are translated to the new routes (`Moved::action`), like the products and categories pages.
- **Comment rule:** 40 comments in the new code are rewritten to one line of 7 to 10 words, and two multi-line docblocks are gone.

**Withdrawn claims:** F-049 is closed in the calculator only; live sales still use the old split until Wave D. F-058 is now closed by the locks and keys above.

**Kept for their waves:** the location page's stock-by-location table and stock value come back with the Stock pages (Wave C); category sorting and pagination; the kernel database gate failed once in 6 runs under load (logged as flaky, like the lookup timing check).

## Wave C (branch `revamp/wave-c`)

### Stock

- **Single writer.** `Ims\Modules\Stock\Stock` is the only code that writes `inventory`, `stock_by_location` and `stock_movements`; the architecture gate fails on any other writer. `InventoryModel` and `TransferModel` delegate to it.
- **Quantities keep four decimals (RV-03).** Migration 041 widens the 20 quantity columns to DECIMAL(14,4), keeping each column's nullability and default. Stock arithmetic runs on integers of ten-thousandths (`Qty`). Input, rounding and displays (`fmt_qty`) follow. The golden stock figures changed only in scale ("18.00" to "18.0000").
- **Every movement names its location (S14).** Main movements store Main's id; transit stays 0. Migration 042 backfills old rows.
- **Main is derived and never stored (F-054).** The upgrade wizard no longer writes a full-quantity Main row, and 042 removes existing ones.
- **The instant transfer checks stock under the product lock (F-053),** and transfers take shared locks on both locations.
- **Costing (RV-17, F-055).** `Costing` supports simple (the product cost price), FIFO and weighted average, chosen with the `stock.costing` setting:
  - every stock-in is costed: receipts, intake (now its own movement type), found stock, count gains and restocked returns;
  - losses consume the oldest lots, so lots always equal stock;
  - the average is kept to four decimals of a kobo, and zero or negative stock takes the incoming cost;
  - a void puts stock back at the cost it left at;
  - switching needs no open day; it closes every lot (audited) and opens one per product at the old method's cost;
  - an unset setting keeps FIFO for Enterprise and simple for others, so no figure changes (045).

### Finance core

- **`Ledger::post`** is the only writer of `financial_ledger`, and every row names its location (Main by default). Migration 046 backfills old rows.
- **Document numbers (F-052).** `Sequences::next` uses `INSERT … ON DUPLICATE KEY UPDATE next = LAST_INSERT_ID(next + 1)` inside the posting transaction, so a rollback returns the number. Invoices, credit notes and the new per-business receipt numbers (`RCP`, taken last) use it; 046 seeds each sequence from the highest number. Three processes taking 153 numbers with rollbacks gave no duplicate and no gap.

### Day

- **A day trades past midnight until closed (RV-11).** The business date is the open day's date.
- **The day lock (F-059).** Sales and returns take a shared lock on the open day row inside their transaction; close takes an exclusive one. `SaleModel::create` now refuses a sale with no open day itself; before, only the page checked. Plan case RACE-02 passes.
- **Expected stock is read under the locks at save time (RV-02).** The form's expected figure is no longer trusted.
- **Counts are optional (RV-23).** The opening and closing forms start blank; a blank product is recorded as "not counted" with no figure and no variance (047).
- **Reopen (RV-25).** Opening never revives a closed day. `day.reopen` reopens one only while no later day exists, and it is audited. The closing page shows the Reopen button to those who hold the ability.
- **Day mode** is a setting (daily or continuous, continuous on Enterprise only), written to the old `operating_mode` column during the bridge.

### Evidence

- Gates: costing 23/23, finance 11/11, day 18/18. Each fails when its key rule is removed (the costing gate on two mutations, the day gate when the service-side lock is removed).
- `run_all --plan`: 1,761 of 1,761; the dev database is untouched.
- Plan cases: 37 pass and 24 fail, up from 33 and 28. Newly passing: RACE-02, RACE-05, DAY-04 and DAY-06. DAY-06 was rewritten: it assumed the calendar-day model and counted opening the next day as a reopen.

### Deviations from the plan, with reason

- **The Stock pages stay old pages behind the guard:** inventory, stock changes, transfers, cycle count, intake, batches, and units and barcodes. Wave C moved all stock and money logic into the modules, which is what the later waves build on. The seven pages already call the new services. They become routed pages in Phase 5, with the remaining strangler work, so Waves D to F are not held up by UI work.
- **Expenses carry no location yet;** they use Main until the Expenses module (Wave D) adds the drawer and location choice.

**Review agents:** _(running)_

## Where the work stands (handoff, 2026-10-19)

- **Branches:** `revamp/wave-c` (Wave C, closed, commit d4c78f2) and `revamp/wave-d` (in progress, commit 3649cdd, cut from wave-c). Nothing is merged to `main`.
- **Wave D done so far:** the last-Owner race (F-061) and the Returns module (RV-14, RV-15, RV-16, F-050, F-051). Plan cases pass 43 of 57 on the last full run; the full gate suite was 1,761 of 1,761 before the Returns module, and the Returns gate (10/10) and the plan suites passed after it. A full run after the last commit has not been done.
- **Wave D still to build:** Sales (pricing through `Pricing`, VAT-inclusive setting, discount and price-override limits with the below-cost rule, tenders, credit limit under the customer lock, idempotent submit; closes SAL-05, SAL-06a, SAL-06b, SAL-07, CUS-01, F-049), Customers (AR), Expenses, Cash-up (CSH-01, RV-05).
- **Wave C review:** both agents were cut off by the weekly usage limit (resets 2026-10-16, already passed) before writing reports. Resume them with `SendMessage` to `a69a147fb0c3ec440` (logic) and `ae0ab1f8bc139d56b` (tests); their worktrees are `_review/wc-logic`, `_review/wc-qa` and `_review/wc-qa-old`. Their databases are `ims_wcl_test` and `ims_wcq_test`. Wave A and B reports are filed in `docs/reviews/` and their findings are fixed.
- **Not started:** Waves E and F, Phase 4 (the Customers app, session `crm-1b`), Phases 5 and 6.
- **Owner decisions outstanding:** the dev-data clean-up (1,010 rows from `data_health`); `mysqlcheck -uroot --repair mysql db`; whether the default Cashier role should include `orders.manage`.

## Wave D (branch `revamp/wave-d`)

### Built

- **Returns module (RV-14, RV-15, RV-16, F-050, F-051).**
  - One transaction in the plan's lock order (day, products, sale); returnable quantity is read under the sale lock.
  - Refund, tax and restored cost are cumulative shares that end exactly on the line totals.
  - Each line is restocked or written off (migration 048): a write-off reverses revenue and tax, restores no stock and keeps its cost.
  - A sale with any return cannot be voided.
  - Small shops refund on a later day while the `returns.later_day` setting is on.
- **Last Owner kept under concurrency (F-061).** Owner rows are locked in id order and counted from the locked rows.
- **Sales (RV-04, RV-07, RV-12, RV-13, F-049):**
  - sales price through `Pricing` (no negative share; the default tax class now applies through `TaxService::resolve`; VAT added or included by the `vat_inclusive` setting);
  - `SalePolicy`: a discount, a price change or a sale below cost needs its ability, and the role's limit applies. An over-limit discount is refused with no PIN (the owner's default). A 100% discount must be marked as a free item. Allowed overrides are audited;
  - tenders per sale (`sale_payments`: cash, POS, transfer, USSD, split), and the payments must add up to the total;
  - a credit sale checks the customer's limit under the customer lock; only an explicit, audited override passes (a limit of 0 means no limit);
  - a repeated submit with the same key returns the first sale;
  - the sale form gets "Paid by" and a submit key.
- **Cash-up (RV-05, CSH-01).** Expected cash = opening float + cash tenders + cash receipts - cash refunds - drawer expenses. Expenses carry `paid_from` (drawer or bank, new ones default to drawer) and a location. The float is the `cash.opening_float` setting.
- Migration 049 adds the tenders table, the VAT-inclusive column, expense source and location, sale keys, and backfills a cash tender and payment method for old cash sales.

### Evidence

- Gates: returns 10/10 and sales 19/19, each written to fail without its rule. `run_all --plan`: 1,790 of 1,790; the dev database is untouched.
- Plan cases newly passing: RACE-01, RACE-03, RACE-04, RET-01, RET-02, RET-03, UOM-02a, UOM-02b, CSH-01, CUS-01, SAL-06a, SAL-06b, SAL-07, SAL-05 and CAT-03. Four of those were rewritten because they assumed the old model: UOM-02 (no fractional units; it sells 0.001 kg), RET-02 (a real write-off), CSH-01 (it needs tenders and a float) and CAT-03 (the owner picks weighted average).
- The plan suites now pass all but FIN-02, FIN-03, FIN-03b (reports, Wave E), INT-05 (Wave F) and PLN-03 to PLN-06 (billing, Wave F).

### Deviations from the plan, with reason

- **The customer, invoice, expense and cash-up pages stay old pages behind the guard.** Their rules moved into services (credit limit, sequences, tenders, drawer expenses). Routed pages and the `PrintDocument` invoice come with Phase 5, as for the Wave C pages.
- **Not built yet in Customers (AR):** the ageing setting, "created at the till with `customers.create`" for new customers. They need UI that Phase 5 builds.
- **Not built yet in Expenses and Cash-up:** the expense category list and input tax (RV-28 for expenses), pay-ins, drops and supplier payments in the expected cash, and the blind count with `cash.count`. The drawer figure above is the part the plan cases test.

**Review agents:** _(running)_

## Wave C review results (fixed on `revamp/wave-e`)

Reports: [waveC-logic.md](reviews/waveC-logic.md) and [waveC-tests.md](reviews/waveC-tests.md). The logic reviewer's brute tests over costing (7 seeds, up to 1,500 operations each) and 4,000,000 quantity conversions found no drift; sequences held under 6 processes. New gate `wavec_scenarios.php`, 11/11; with the ascending product lock removed it fails (13 of 48 sales deadlock).

**Fixed, each with a test:**
- **Sales deadlocked and nothing retried (High).** A sale locked products in cart order. Products are now locked in ascending id first, and the whole sale retries a deadlock or lock timeout up to twice.
- **Void took no day lock or sale lock (High).** Four parallel voids of one sale all succeeded, and a void could land after the close. A void now runs in one transaction: day (shared), then the sale row, with the status re-checked under the lock. Exactly one of four parallel voids succeeds, and stock returns once.
- **A count of the whole product could drive Main negative (High).** A count below what other locations hold is refused with a clear message; a negative count is a clear refusal too.
- **A costing switch raced with sales in continuous mode (High).** A sale takes a shared lock on the business row and reads the costing method after it, so a switch (which holds the exclusive lock) cannot slip in.
- **An opening count could name another business's product (Medium).** The Day service and the Stock writer both refuse it.
- **Oversize quantities were clamped silently (Medium).** They are refused ("That quantity is too large"), since strict SQL mode is off on this server.
- **Closing a day lost the variance reason and note (Medium).** Both are stored again.
- **After midnight the "Close Day" button was a dead end, and a legitimate past-midnight day was reported as an earlier day left open (Medium).** The button carries the open day's date, and the newest open day is not "earlier".
- **A stale open day dated continuous-mode sales to an old day (Medium).** In continuous mode the business date is today.
- **Eight forms blocked four-decimal quantities** (`step="0.01"`); they now accept them, and the stock-change summary tiles show four decimals.
- **Migrations:** 044 keeps the oldest Main when a business has two and no longer uses the MariaDB-only `PERSISTENT`; 045 opens a lot for FIFO stock that had none. The Void button follows the business date.
- **Documentation:** the log's plan-case count for Wave C (38 pass, 23 fail, DAY-05 included) and the widened column count (22) are corrected here.

**Kept, with reason:**
- **Closing a multi-location business counts the whole product against Main (tester 4).** The refusal above stops the damage; per-location closing counts need the day screens rebuilt in Phase 5.
- **Average cost: a sale then a void moves the average by up to a kobo, and a costing switch rounds lot cost to whole kobo (Medium).** The fix is to keep per-unit costs at four decimals in lots and sale lines; it touches every cost reader, so it is scheduled with the Phase 5 column clean-up rather than patched here.
- **Smaller points:** the expected stock at close is per business, not per location (same Phase 5 item); the average is stored by truncation; `reorder_level` is still an integer; the day gate does not prove the share lock (the new void test does, in parallel).

## Wave E (branch `revamp/wave-e`)

- **Reports (RV-06):**
  - P&L revenue, cost and expenses come from the ledger, so returns and voids are already in;
  - the dashboard tiles and the daily digest read the ledger too;
  - `Reports::byProduct` gives the breakdown from sale lines minus return lines, and `Reports::reconcile` is the invariant: the breakdown adds up to the ledger. Gate `reports_scenarios.php` 6/6 over 40 random sales, 10 returns (some written off) and 4 voids.
  - Plan cases FIN-02, FIN-03, FIN-03b and FIN-01 pass.
- **Purchasing:** receiving locks the order and re-checks over-receipt under the lock; goods can be received into a chosen location instead of always Main; the input-tax rate on a line comes from the tax resolver.
- **Orders (RV-24):** the order page shows availability net of open orders (a display hold with no ledger change); confirming records `order_ref` on the sale and uses a per-order key, so confirming twice makes one sale.
- **Notifications:** the digest sweep no longer borrows a business session; every call takes the business id explicitly.

**Deviations from the plan, with reason:**
- **The report pages, the order page and the notification page stay old pages behind the guard.** Their logic moved into services; routed pages come in Phase 5.
- **`order_pages` table and the kernel route for the public order page are not built.** `/o/<slug>` works today through its rewrite. Moving it needs the same Phase 5 front-end pass.
- **The throttle state table for digests is not built;** the `*_last_sent` columns already throttle once a day.
- **"One CSV response" (F-057) is not done:** five pages still write their own CSV. Core has the safe `Csv` helper; swapping them is Phase 5 clean-up.

## Wave D review results (fixed on `revamp/wave-f`)

Reports: [waveD-logic.md](reviews/waveD-logic.md) and [waveD-tests.md](reviews/waveD-tests.md). The logic reviewer checked 685 baskets against an independent bcmath implementation and 1,359 cumulative returns: no failure. Extra checks in the sales gate (now 28/28) cover each finding below.

**Fixed, each with a test:**
- **Two concurrent voids of one sale both succeeded, and a void took no day lock (High).** Fixed in the Wave C fixes; the void now runs day, products ascending, then the sale, re-checks the status under the lock, and retries a deadlock.
- **The credit limit was not held under concurrency (High).** The balance was read from a stale snapshot after the customer lock. It is now a locking read; four parallel credit sales over one limit let exactly one through.
- **A credit sale could be refunded in cash while its invoice stayed unpaid (High).** Refused; the refund goes by credit note.
- **A unit-of-measure line skipped the price-override rule (High/Medium).** The list price per ordered unit is compared, so a carton sold far below list is refused.
- **`returns.writeoff` and `credit.sell` were never checked.** Both are enforced.
- **Inclusive-mode returns rounded wrongly (plan 3.11).** Returns share the gross and the tax, and net is what is left; three thirds refund the gross exactly, each within a kobo of a third.
- **Discount and price limits stacked (a Manager sold 27% below list).** A line with both is held to the larger of the two limits.
- **The sale preview used the old algorithm.** It now splits by largest remainder, adds or includes VAT, and uses the same tax rates as the server.
- **The till could not send "free" or a credit override, and typing a price of 0 skipped the free rule.** Two checkboxes were added, and any zero-value line must be marked free.
- **The expense page could not choose drawer or bank, or a location; the Main drawer ignored expenses with no location; the cash-up page did not show float and drawer expenses.** All three fixed.
- **An empty basket created a sale and used a receipt number;** it is refused.
- **Returns took no customer lock;** they now lock day, products, customer, then the sale.
- **The Void button showed after a return;** it is hidden.
- **Comment rule:** over-long comments in the new code were rewritten.

**Kept, with reason:**
- The audit rows for sale create, void and return are written after commit (Audit-in-transaction is a Platform item in Phase 5).
- A zero-value return by credit note is refused (cosmetic).
- Cash refunds of POS-paid sales still reduce the drawer, because the refund method is only cash or credit note; a refund tender needs the payment form rework in Phase 5.
- Returns and sales have no per-user idempotency key beyond the basket key.

## Wave F (branch `revamp/wave-f`)

- **Billing (RV-08, RV-09, RV-10, RV-19):**
  - a payment is granted by a guarded update (`status = 'pending'` to `'success'`), so webhook and callback racing give one grant (PLN-03: 15 of 15 trials single);
  - the gateway's amount and currency must match the order, and a payload with no amount is refused (PLN-04);
  - Paystack calls have a 5 s connect and 15 s total timeout (PLN-05);
  - after expiry the records stay readable and exportable by every signed-in user, and writes go to the plan page; the dashboard sends the owner there and staff get a plan-ended notice (PLN-06). A banner says the business is read-only.
- **Integration (RV-21):** an acknowledgement links a sale or customer only for a business that has Customer sync on (INT-05).
- **Upgrade wizard (RV-26, F-054):** the tax class, batch tracking and default supplier chosen in the wizard are applied at commit; the owner picks daily or continuous trading at upgrade; Enterprise gets an explicit FIFO setting.
- **Identity:** the form token is renewed at sign-in (tenant and super-admin), and super-admin sign-out is a POST with a token.
- **Evidence:** the Wave F gate passes 18/18. **`run_all --plan`: 1,836 of 1,836, and all 61 plan cases pass** (they were 33 pass and 28 fail after Wave A); the dev database is untouched.

**Deviations from the plan, with reason:**
- **The Api, SuperAdmin and Public modules stay old pages behind the guard** (login, registration, 2FA, the public order page, API tokens, super-admin screens). Their logic and rules are covered above; moving them onto the kernel front end is part of Phase 5.
- **Not built:** the Api token lookup under an explicit context, and the Public `AuthShell` pages. They need the shell merge in Phase 5.

**Review agents (Waves E and F together):** done; results below.

## Waves E and F review results (fixed on `revamp/wave-f`)

Reports: [waveEF-logic.md](reviews/waveEF-logic.md) and [waveEF-tests.md](reviews/waveEF-tests.md). Both agents were cut off once by the session limit and resumed. The logic reviewer ran 50 parallel trials of webhook against callback (one grant every time), two references at once (exactly two years every time), and 6 random multi-day, two-location report runs: the ledger invariant held in all.

**Fixed, each with a test (wavef 24/24, reports 11/11):**
- **A genuine payment was lost when its reference was already marked failed (High).** A failed or mismatched row can still be granted when the right confirmation arrives; a mismatch no longer makes the row final.
- **A lower plan overwrote a higher one (Medium).** A Pro payment after an Enterprise one keeps Enterprise (32 of 50 parallel trials ended on Pro before).
- **Four report views still ignored returns (High/Medium).** The sales report and its CSV, analytics by product and by category, the daily page and the dashboard 30-day chart now read net of returns or the ledger. Each adds up to the ledger in the reports gate. Analytics also lists products whatever their category.
- **Expense edits and deletes landed on Main instead of their location (Medium).** They keep the location, so per-location totals net to zero.
- **A downgraded business kept FIFO costing (Medium).** The wizard and migration 045 no longer pin the setting; Enterprise defaults to FIFO and everyone else to simple.
- **An order stuck in "confirming" could not be recovered (Medium).** It can be confirmed again; the per-order sale key means a second try cannot make a second sale.
- **Cancelling a purchase order could overwrite a fully received one (Low/Medium).** The status change waits for any receipt and is checked again under the lock.
- **Comment rule** applied to the new code again; the CSV header test follows the shared CSV writer.

**Kept, with reason:**
- **An expired owner with required two-factor and no 2FA set up cannot reach the payment page (Low).** It needs the sign-in flow reworked in Phase 5.
- **A feed ack without `tenant_id` can still link another business's sale when both have sync on (Low).** The IMS now checks the business whenever the ack names it; the Customers app starts sending it in Phase 4, and the field becomes required in a later contract version.
- **The daily digest uses calendar yesterday, so it can report a day still open past midnight; analytics and product-life pages redirect an expired owner (Pro-only pages); an expired business still shows the sale form (Low).**
- **Public order availability is a display hold only (by design, RV-24).** The confirm step refuses extras.
- **No gate yet for the order-confirm retry;** the order gate still covers double confirms.

## Phase 4: Customers app (IMS side done; the app's own work handed over)

- **Built on the IMS side** (core 2.1.0, additive contract fields, contract version 1 unchanged): a feed epoch in the `changes` answers (CRM-006); ack links and failures may name their business, and the IMS ignores a link the business does not own (CRM-007); customer erasure under the NDPA removes personal data, keeps the money history, and sends an erased `customer.upserted` event plus re-sent sales with the phone and name removed (CRM-002); the erase control on the Customers page. Gate `crmside_scenarios.php` 13/13; core gate 87/87.
- **The Customers app itself was not touched.** Its session (`crm-1b`) was not running, and the plan keeps that app on core 1.1.1 until it adopts the kernel itself. The handoff is `docs/CRM-ADOPTION-HANDOFF.md`: what is ready, what the app must do (kernel adoption, settings, erasure and export, CRM-012 to CRM-022, the access-after-expiry decision CRM-021), and how to check against the IMS.

## Phase 5: clean-up (partly done)

**Done:**
- One formula-safe CSV writer (`csv_put`, through core `Csv`) for all five exports, with a test that a product named `=1+1` is exported as text.
- Dead and repeated code removed during the waves: the old stock writers, the duplicated costing and numbering code, 40+ over-long comments.
- The robustness gate `robust_scenarios.php` (3/3): all 53 pages answer a missing token and junk input without a server error.

**Not done, and why (listed so nothing is lost):**
- **Dropping the dead columns and tables (S17) and the legacy naira columns.** The plan requires the owner's sign-off after the totals match; it has not been given.
- **Deleting the bridge shims** (`Tenant::id`, session-reading `Auth`, the old-key mapping, `Tier` statics, the settings dual-write), the old pages, `view_helper.php`, the old `components.php`, `order.css`, the raw palette, and `style-src 'unsafe-inline'`. These go together with moving about 40 pages onto the kernel front end (the Stock, Customers, Sales, Expenses, Cash-up, Reports, Purchasing, Orders, Billing, Api, SuperAdmin and Public pages). Their rules already live in the modules; the pages still call the old model classes. This needs page-by-page rendering checks at 360 px and 1366 px in a browser, which could not be done here, so it was not started.
- **The shared migration runner** and **architecture tests in strict mode on the whole codebase** follow the same page move, because the old pages would fail the strict rules today.

## Phase 6: proof (the automatic part done; the rest needs the owner)

**Done:**
- **Run 2 of the system test plan.** `run_all --plan` runs the plan suites after every change. The last run: all 61 cases pass (run 1 passed 19; Wave A raised it to 33). Each fixed case was changed only where it asked for the old behaviour, and those changes are listed under each wave above.
- **Security checks in the gates:** CSRF (every routed POST without a token changes nothing), cross-business ids on every routed page and every module service, upload abuse, double submit and idempotent keys, payment amount and replay, signed API checks, formula injection in CSV, and 53 pages hammered with junk input.
- **Review agents** ran after every wave and phase; their reports are in `docs/reviews/`, and every finding was fixed or is listed as kept with its reason.

**Speed on the large data set (done, with a caveat).** `database/tools/gen_large.php` built one business with 10,000 products and 100,000 sales (plus noise businesses; stock drift 0, ledger minus lines 0). `database/tools/speed_check.php` times each page over warm runs against the Section 9 budgets. It ran on this development PC with PHP's built-in server, not on a 2 vCPU production-like server, so the numbers show relative cost and are not the final proof.

| Page | First run | After the fixes |
|---|---|---|
| Stock changes | 16.3 s | 0.26 s |
| Purchase orders | 6.0 s | 0.22 s |
| Sales report (year) | 6.2 s | 0.12 s |
| Sales report CSV, first byte | 3.9 s | 0.11 s |
| VAT report (year) | 3.9 s | 0.88 s |
| Dashboard | 0.39 s | 0.26 s |

What was wrong: date filters wrote `DATE(created_at) >= ?`, which cannot use the index; two pages ran one query per product (10,000 queries); the sales report grouped and listed 100,000 sales; and the VAT report summed lines instead of the header totals. All are fixed and the gates pass. **Still over budget:** analytics for a year (1.8 s against 1 s), the financial page for a year (1.7 s) and the sale screen (0.69 s, because it loads all 10,000 products into the page). The first two need the Reports module to read pre-summed daily figures; the sale screen needs a product search box instead of a full list. Both are Phase 5 work with the page rebuild.

**Not done (needs the owner or real devices):**
- **A proper speed run** on a production-like server with opcache on and the query counter, to confirm the budgets.
- **Accessibility audit and real phones.**
- **Data corrections** (RV-02 close records, RV-22 drift, the Toyota stock after a physical count, the test data) and the **two-week pilot** with a business the owner chooses.
- **Owner sign-offs still open:** the dev-data clean-up (1,010 rows from `data_health`), dropping the legacy columns, `mysqlcheck -uroot --repair mysql db`, whether the default Cashier role should include `orders.manage`, and which business runs the pilot.

## Dev database fix and owner decision (2026-10-21)

- **The server errors on product creation, settings and refunds** came from one cause: the program on the dev site had been updated but the dev database (`ims_db`) had never been migrated. The log showed `Table 'ims_db.tenant_settings' doesn't exist` and `Unknown column 'vat_inclusive'`. Fifteen migrations (036 to 050) were pending.
- **Fix:** a backup was taken (`database/backups/ims_db_backup_20261021_101051.sql`), then `php database/migrate.php` applied 036 to 051 to the dev database. All applied cleanly on the real data (7 businesses got a Main location, 28 old cash sales got a cash tender, 6 legacy owners got the Owner role, 0 units needed fixing). The dev schema was then compared with the freshly built test schema: no column, index or constraint differs, and nothing is pending.
- **Check on the real data:** the three failed flows (settings load and save, product creation with opening stock, a refund of a real sale) were run on the dev database inside one transaction that was rolled back. All three worked, and nothing was kept.
- **It cannot happen silently again.** A web request now stops with a plain "The database needs updating" page (503) when migrations are pending, with a gate check (`wavef_scenarios.php`, 26/26).
- **Owner decision made: the built-in Cashier role includes `orders.manage`,** so cashiers can confirm online orders. The code, migration 051, the plan table and the tests follow; the Accountant still cannot.
- **Fixed on the way:** the sale form no longer raises a warning when no payment method is posted.
- **Evidence:** `run_all --plan`: all 61 plan cases pass and the gates pass. One run showed a one-off failure in the two-factor gate (it depends on the clock's 30-second code window); it passed 3 of 3 on re-run.

## Phase 5 continued (2026-12-07)

- **Pages on the kernel:** sales, dashboard, sign-in and sign-up, payments, the Paystack webhook and the REST API v1. `Auth::require`, the PageGuard page map, `Permission::ALIASES` and the two old permission names are gone. Still served directly: landing, health, brand CSS, the order page, four redirect stubs and the superadmin pages.
- **Settings dual-write removed.** Migration 058 copied two-step sign-in, the cash threshold, day mode and VAT-inclusive into `tenant_settings` and dropped the four tenant columns. Code reads them through `SettingsService::valueOf`.
- **Shared migration runner.** Core 2.4.0 adds `Bizlq\Core\Migrator` (5 checks in core's database gate); the IMS `migrate.php` is now a thin wrapper with its own baseline and `--confirm-backup`. The Customers app moves to it when it adopts the kernel.
- **Architecture rules on the whole codebase.** The banned calls (exits, `$_SESSION`, `Tenant::id`, clock reads and the old helpers) are now counted in `src`, `frontend` and `public`. `src/Modules` must stay at zero; every other file is held to `architecture_baseline.json` (71 files today, mostly the old Models' 209 `Tenant::id` calls), and a count may only go down. Formatting a given timestamp with `date()` is allowed; only clock reads count.
- **Deployment.** `database/tools/build_release.sh` builds the ims and core zips; `database/secure_install.php` locks the seeded logins on a new server; `database/mail_test.php` checks SMTP. `ims/.htaccess` and `core/.htaccess` deny every request, and only `public/` is served, for hosts where everything sits inside `public_html`.

## Phase 5b: holding cost (2026-12-07)

- **Losses in naira.** Migration 059 adds `reason` and `value` to `stock_movements`. Every adjustment and count now stores the cost of the units it moved, by the business's costing method (simple, FIFO lots or average). The adjust sheet asks why stock is lower or higher before it saves; the note is optional.
- **Holding cost page** (`/holding_cost.php`, `financials.view`, Money menu). It shows the monthly estimate (stock value × yearly rate ÷ 12), how much of it is unsold stock, days of stock, losses by reason and the slowest-moving products, for 30, 90 or 365 days. The rate is the new setting `stock.carrying_rate` (default 20%).
- **Built on the kernel:** `Ims\Modules\Reports\Holding` and `Costing::value` in the Stock module; no banned calls.
- **Evidence:** new gate `holding_scenarios.php` 23/23; full suite 2,324 of 2,324, dev database untouched. Checked by screenshot at 360px and 1366px.
- **Known limit:** losses recorded before this change have no cost, so the first periods under-report them.

## Serial numbers, stock-in for new products, menu (2026-12-08)

- **Confirm dialog fixed.** Its styles had been dropped from `tailwind.css` in a72a7cc, so every in-app confirm showed as plain text. Restored, with 48px buttons and a bottom sheet on phones; the CSP gate now checks that every class `ui.js` builds is styled.
- **Serial numbers** (migration 060, `Ims\Modules\Stock\Serials`). A product can track serials (product form, More options). Stock-in takes one serial per unit; the till asks for each unit's serial, and scanning a serial finds the product; a serial already sold is refused with its sale. Receipts and the sale page print the serials. Returns tick the serials that came back; voids put them back; the adjust sheet can name lost or found units. `/serials.php` (Stock page, "Find a serial") shows a unit's status and history with the sale and customer. Stock from before tracking sells by typing its serial and is marked "Not received on record". Online orders and the API still sell without serials.
- **Stock-in adds new products.** A code that matches nothing offers "Add it as a new product": name, category, prices and quantity, saved with the code as its SKU and the stock as an intake. Needs `products.manage`.
- **Menu.** A "Products and Stock" section holds Stock, Add new stock, Products and Categories; Refunds, Expenses and the day pages join Home and Sales at the top; Count the till moved under More.
- **Evidence:** new gate `serials_scenarios.php` 34/34; screenshots at 360px of the till, stock-in, the new-product form and the serial lookup.
