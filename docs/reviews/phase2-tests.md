# Phase 2 (bridge): test report

Tester: QA agent. I did not write the code.
Tested: IMS commit `24e3182` (branch `revamp/phase-2`), in my own worktree `_review/p2-qa`.
Baseline for comparison: commit `fd621cd` (Phase 1), in a second worktree.
Desired result: REVAMP-PLAN.md section 5 "Phase 2" (steps 1 to 6 and its exit) and section 3.10.
Author's claims: REVAMP-LOG.md "Phase 2".
Date: 2026-10-12.

Important: while I was testing, the main checkout gained uncommitted Phase 2 review fixes and then moved to `revamp/wave-a` (72b0e8e). Every result here is for `24e3182`, not for the main checkout. One exception: the dev site `http://ims.bizlq.test` serves the main checkout, so the dev-site probes in R3 show the main checkout's working tree at that time. Where a fix seems to exist in the main checkout, I say so. I did not verify those fixes.

Isolation: test database `ims_p2qa_test` only. Test server on port 8195 (24e3182) and 8196 (fd621cd). Only read-only GETs went to the dev site. `run_jobs.php` was not run. I fingerprinted `ims_db` myself (row count and checksum for every table, plus the schema) before my dev-site probes, between them and data_health, and after data_health.

## Summary

| # | Requirement | Expected | Actual | Verdict | Evidence |
|---|---|---|---|---|---|
| R1 | Baseline re-run (step 6), twice | 1542/1542; plan 61 cases, 19 pass, 42 fail; only OPS-04 changed from phase0 | Both runs: 1542/1542, ALL GREEN, dev fingerprint identical. Plan: 19 pass, 42 fail. Comparing case by case (suite, id and occurrence, since RBA-02g and ACC-07 appear twice) against `phase0.jsonl`: only `plan_smb/OPS-04` changed, FAIL to PASS | FLAWLESS | Run logs; positional diff of `gate.jsonl` against `phase0.jsonl` for both runs |
| R2 | Old pages unchanged; browser sweep unchanged (exit) | smoke and csp_check identical between fd621cd and 24e3182; full HTML identical | smoke: "NO BROWSER ERRORS on 23 pages" on both, outputs byte-identical. csp_check: "CSP OK" on both (82 Alpine controls, 16 pages), identical once the nonce is removed. Full HTML of 14 pages (13 real pages plus 1 missing page): all 13 real pages identical after normalising. Only `settings.php`, which does not exist, differs: its 404 now comes from the kernel | FLAWLESS | Saved outputs; see R2 notes |
| R3 | Front controller (step 2): only unknown paths reach `app.php`; exactly one CSP everywhere | Old pages served directly; unknown paths answered by the kernel; one CSP header | Old pages, folders and `/o/<slug>` are served as before. `/_kernel/ping` returns 200 JSON with 1 CSP header, also with a query string and a trailing slash. Unknown paths get a kernel 404 with 1 CSP header. Missing assets also reach the kernel at 24e3182 (P2-T10). Apache and the test router disagree on `/index.php/extra` (P2-T11) | FLAWED (minor) | Probe table in R3 notes |
| R4 | Shared session between old and routed pages (3.10) | Cookie name, idle key, CSRF key and flash key all shared; idle timeout the same | Same session id, CSRF token kept, flash kept by the routed page and then shown by the old page, user and business kept, `last_activity` touched. Idle for 3,700 s signs out on both page types. Idle for 3,500 s keeps the user on both. One difference: strict mode (P2-T12) | FLAWLESS (one S4 note) | R4 notes |
| R5 | Dev data check (step 5) and exit "orphan report is cleared" | Read-only report; owner table matches; report cleared at exit | Read-only: confirmed. Output matches the log's table (82 rows). 3 rows checked by hand: all match. But the report misses 900 orphan audit rows (P2-T08), one table row is described wrongly (P2-T09), and the report is not cleared (P2-T07) | FLAWED | R5 notes |
| R6 | CLI scripts after the bootstrap split | Same behaviour as before | `migrate.php --status` and `money_totals.php` give identical output on both commits. But when the database cannot be reached, 24e3182 exits 0 and prints nothing. fd621cd prints the error and exits 1 (P2-T01) | FLAWED | R6 notes |
| R7 | Step 1: split bootstrap; autoloader replaces glob | `load.php` sends nothing; `bootstrap.php` = load plus headers and session; no glob | Done as described. Class map has 55 classes and matches the classes on disk. `--check` exits 1 when a class is added. Every helper or model file holds only classes, so nothing is lost by dropping the glob today. Gap: the check misses a functions-only file (P2-T14) | FLAWLESS (one S4 note) | Code read; R7 notes |
| R8 | Step 3: shims (Tenant, Auth and Permission read Context; old keys mapped; Tier and Plan cached) | All three | Only `Tenant::id()` reads the Context. Auth and Permission do not, and the log does not mention this (P2-T03). Key mapping and the Tier/Plan cache are deferred, with reasons, in the log | FLAWED | grep for `CurrentContext` |
| R9 | Step 4: core Database, `+01:00`, one-CSP test | IMS copy deleted; session time zone `+01:00`; test present | Done. `@@session.time_zone` is `+01:00`. All 9 old methods exist. The architecture gate checks one CSP on 4 kinds of response. Side effect: CLI connection failures are now silent (P2-T01) | FLAWLESS for the step itself | OPS-04 detail; architecture gate 12/12 |
| R10 | 3.10 bridge rules | Static caches reset per Context; no second nonce; architecture test bans old exit helpers; `/o/<slug>` is a kernel route | No cache reset (P2-T04). `csp_nonce()` differs from the kernel nonce (P2-T05). No check for exit helpers (P2-T06). `/o/<slug>` still goes to `order.php` (P2-T02) | FLAWED | R10 notes |
| R11 | Docs: TESTING.md lists the new gates | guard, golden, architecture and kernel listed; nothing stale | guard and golden: yes. architecture and kernel: no mention at all. "22 gates" and "16 of them" are stale; the real numbers are 26 and 14 (P2-T13) | FLAWED | grep counts |

## Notes per requirement

### R1
- Run 1 and run 2: `Checks: 1542 of 1542 pass. Dev database untouched (data and schema fingerprint identical). ALL GREEN`, exit 0.
- Plan suites in both runs: money 8/15, pay 1/4, race 0/5, rba 5/14, smb 5/4 (pass/fail), 0 blocked.
- OPS-04 before: "Database.php sets no time_zone; with a server clock of +13:00 the database says 2026-10-12 while the app says 2026-10-11". After: "session time_zone +01:00; database date 2026-10-12, app date 2026-10-12". This matches the claim.
- The other detail changes are only ids, timings or race order (SAL-06a, CUS-01, PLN-03 "14 of 15" against "15 of 15", RACE-01 to 05, DAY-04). Their results did not change.

### R2
- Demo business: `_demo_tenant.php create enterprise` on `ims_p2qa_test` (business #110). Both servers used the same database.
- Pages compared as full HTTP responses (status, headers except Date and Set-Cookie, body): login, index, products, inventory, `sales.php?action=new` (302 to sales.php on both), invoices, financial, `reports.php?report=sales`, users, closing_stock, roles, register, forgot_password. All identical after replacing nonces, CSRF tokens, session ids, host and timestamps.
- `settings.php` (missing): fd621cd sends `text/html` "Not found" with no CSP. 24e3182 sends `text/plain` "Not found" with the kernel's security headers and `default-src 'none'`. This is the intended change.

### R3
Test server 24e3182 (fd621cd in brackets where it differs):

| Path | Result |
|---|---|
| `/_kernel/ping`, `?x=1&y=%20`, trailing `/` | 200 JSON `{"ok":true,"kernel":"ims"}`, 1 CSP (fd621cd: 404) |
| `/_KERNEL/ping`, `//_kernel/ping`, `/no-such-page`, `?a=1`, `/app.php`, `/app.php/_kernel/ping`, `/config/config.php` | 404 text/plain from the kernel, 1 CSP, no cookie (fd621cd: 404 HTML, no CSP) |
| `/assets/js/nope.js`, `/assets/css/nope.css`, `/uploads/nope.png` | 404 from the kernel, 1 CSP (P2-T10) |
| `/api/`, `/payments/`, `/webhooks/`, `/sso/`, `/api` | php -S built-in 404 page, 0 CSP. Same on fd621cd |
| `/superadmin/` | 302 to superadmin login, 1 CSP. Same |
| `/o/demo-shop`, `/o/demo-shop/`, `?x=1` | 200 order page, 1 CSP. Same |
| `/o/no-such-shop` | 404 from `order.php`, 1 CSP. Same |
| `/login.php`, `?x=1`, `/` | Same as fd621cd, 1 CSP |
| `/index.php/extra` | 404 from the kernel (fd621cd: 404). On Apache: 302 to login (P2-T11) |

Dev site, read-only GETs (main checkout working tree, not 24e3182): `/_kernel/ping` 200 with 1 CSP, with a query string and a trailing slash too. Unknown paths: kernel 404 with 1 CSP. `/o/mcrelish` 200 with 1 CSP. `/login.php` 200 with 1 CSP. `/api/v1.php` 401 with 1 CSP. Folders `/api/`, `/payments/`, `/webhooks/` and `/sso/` give Apache 403, `/superadmin/` gives 302. Missing assets give Apache's 404, not the kernel's, because of the main checkout's uncommitted `.htaccess` change. On 24e3182 they go to the kernel. "Exactly one CSP" holds for every PHP response. Static files, Apache 403 and 404 pages, and php -S folder 404s send none, as before.

### R4
Done on the test server with a cookie jar. I read and edited the session file directly.
- Signed in on `login.php`, opened `index.php` and `products.php`, then added a flash to the session. `/_kernel/ping` returned 200 with no new cookie. Same session id, same `csrf_token`, flash still present, `user_id` 56 and `tenant_id` 110 kept, `last_activity` updated.
- Then `index.php`: the flash was shown and consumed, and the CSRF token was still the same.
- Set `last_activity` to 3,700 s ago. Routed page: session emptied and a new session id issued. The next old page sends the browser to login.php. Old page with the same setup: 302 to login.php and the cookie deleted. Both sign the user out.
- 3,500 s ago: the routed page keeps user 56, and the old page shows 200.

### R5
- `ims_db` fingerprints (66 lines): before my dev-site probes and before data_health, the only differences were `integration_nonces` (8 to 17 rows) and `rate_limits` (checksum). The changed bucket was `internal:changes`, window 10:40:49. That is the Customers app's signed pull, which TESTING.md already lists as an outside writer. My GETs do not write these tables. Around data_health itself the fingerprint was identical. data_health exit code: 1 ("82 row(s) ... Nothing was changed").
- Hand checks with my own SQL (NOT EXISTS and GROUP BY, not its queries):
  1. Cost lots with no product: 28 rows in 22 businesses, 4 of them in #1217. Matches. None of the 22 businesses still exists.
  2. Ledger rows for a missing sale: #445, ledger ids 1720 (revenue 45000) and 1721 (cogs 30000), both for sale 599. Matches.
  3. Stock that differs from the ledger: #1=5, #445=4, #878=3. Matches. Also checked negative balances (#1=12) and no Main location (7). Both match.
- Owner table in the log: 28 + 2 + 16 + 12 + 12 + 7 + 5 = 82, and each line matches the output. The wording for the Main location line is wrong for one business (P2-T09).

### R6
- `migrate.php --status` on `ims_p2qa_test`, through the test prepend: same output on both commits (md5 `cf4f2bf0...`), exit 0. I did not run it on `ims_db`, because it first runs `CREATE TABLE IF NOT EXISTS`.
- `money_totals.php --out` on `ims_p2qa_test`: "2 tenants, 49 figures each" on both commits. The JSON files are byte-identical.
- Missing database (`IMS_TEST_DB=ims_p2qa_nosuch_test`): see P2-T01.

### R7
- Class map: 55 classes. My own scan of `class` declarations in `src/Helpers` and `src/Models` matches it, apart from Auth, CSRF, Flash, Logger and Sanitize, which live in `helpers.php` and are loaded eagerly. No helper or model file has top-level functions, constants or other code.
- `build_classmap.php --check`: exit 0 when clean. Exit 1 after I added `src/Models/P2qaStray.php` with a new class. I removed the file afterwards, and the worktree was clean.

### R10
- The `nonce_probe.php` script (a routed page that renders `csp_nonce()` the way old views do) printed: header nonce `0l4l5tZWQVCSvWVRn5DOxQ`, body nonce `0eDo6rJmfZMp9srZnaYFJg`, match NO.

## Findings

### P2-T01 (S2) CLI scripts exit 0 silently when the database cannot be reached
- Steps: `IMS_TEST_DB=ims_p2qa_nosuch_test php -d auto_prepend_file=database/tests/_integration_prepend.php database/migrate.php --status`. Repeat with `database/tools/money_totals.php`. Run the same on fd621cd.
- Expected: same as before the split. fd621cd prints `Database connection failed: SQLSTATE[HY000] [1049] Unknown database ...` and exits 1. The deleted IMS `Database.php` did this on purpose: "A CLI script that cannot connect must fail, not exit 0."
- Actual (24e3182): nothing on screen, exit code 0, for both scripts. The error appears only in `logs/app.log`. The core `Database` rethrows the PDOException. The IMS exception handler in `load.php` logs it but does not set an exit code for CLI.
- Impact: a deploy step (`migrate.php`) or a cron job (`run_jobs.php` boots the same way) that cannot connect looks successful. This breaks the "no behaviour change" rule of Phase 2.
- Note: the main checkout's uncommitted `load.php` adds `exit(255)` for CLI in the exception handler. I did not verify it.

### P2-T02 (S3) `/o/<slug>` is not a kernel route
- Steps: read `public/.htaccess` and `database/tests/_router.php`; GET `/o/demo-shop`.
- Expected (3.10): "the `/o/<slug>` rewrite becomes a kernel route."
- Actual: the Apache rule and the test router still send it to `order.php`. The log does not list this as a deviation. Behaviour is unchanged, so nothing breaks today.

### P2-T03 (S3) Auth and Permission do not read the Context
- Steps: `grep -rn CurrentContext src public`.
- Expected (step 3): "`Tenant::id()`, `Auth` and `Permission` read the current `Context` first."
- Actual: only `Tenant::id()` does. `Auth` and `Permission` still read `$_SESSION`. The log lists two other step 3 deviations (key mapping, Tier/Plan cache) but not this one. Inside a routed request today the session holds the same values, so there is no visible effect yet. It matters for jobs and system contexts, which have no session.

### P2-T04 (S3) Static caches are not reset when a new Context starts
- Steps: read `ImsApp::context()`, `Permission`, `Crm`, `Tier` and `csp_nonce()`.
- Expected (3.10): "Static caches (`Permission`, `Crm`, `Tier`, the CSP nonce) are reset whenever a new Context starts."
- Actual: `context()` only resets `CurrentContext`. `Permission::$cacheKeys` and `$cacheLocations`, the Crm cache and the `csp_nonce()` static all survive. It is harmless with one request per process. It is wrong for in-process tests and long-running workers. The main checkout adds `Reset::register` for Permission and Crm (not Tier, not the nonce). I did not verify that.

### P2-T05 (S3) A routed page would get two different nonces
- Steps: run `nonce_probe.php` (R10 notes).
- Expected (3.10): "a kernel page never sends a second header or nonce."
- Actual: the header carries the kernel's nonce, while `csp_nonce()`, which the old layouts and components use, makes its own. Any routed page that renders an old view would have its inline scripts blocked by the browser. This is latent, because the only route is `/_kernel/ping`. It must be fixed before Wave A's first page.

### P2-T06 (S3) The architecture gate does not check for old exit-based helpers
- Steps: read `database/tests/architecture_scenarios.php` (12 checks).
- Expected (3.10): "New handlers never call old exit-based helpers; the architecture test enforces it."
- Actual: no such check. With no handlers yet, it would pass anyway, but the rule should be in place before Wave A.

### P2-T07 (S3) Phase exit "the orphan report is cleared" is not met
- Steps: `php database/tools/data_health.php --db=ims_db`.
- Expected: exit says the report is cleared.
- Actual: 82 rows, waiting for an owner decision. The log reports this honestly. The plan contradicts itself: step 5 says the clean-up "must finish before S12 and S14", while the exit says it is cleared at Phase 2. The plan or the exit needs to say which applies.

### P2-T08 (S3) data_health misses 900 orphan audit rows
- Steps: for each `ims_db` table with a `tenant_id` column, count rows whose business is missing.
- Expected: the "rows of a business that no longer exists" check finds all of them.
- Actual: it looks only at products, sales, stock_movements and users, and reports "none". Two tables have such rows: `cost_lots` 28 (reported elsewhere as "product missing") and `tenant_audit_log` 900 rows from 107 deleted businesses, created between 2026-07-17 and 2026-10-10. Plan S12 adds business-aware foreign keys, so these rows would block it if the audit log gets one. The newest row is two days old, so some clean-up still leaks rows.

### P2-T09 (S4) The owner table describes one business wrongly
- Steps: list businesses with no Main location and their tier.
- Expected: the log says "Today SMB businesses have none" for all 7.
- Actual: 6 are SMB, but #30 is Enterprise. It is `__DEMO__ BIZLQ` from 2026-07-09, with no products and no locations: a leftover demo business in the dev data. It should be named in the table, probably as "delete".

### P2-T10 (S4) Missing assets go through PHP and the kernel
- Steps: on 24e3182, GET `/assets/js/nope.js` and `/uploads/nope.png` (test server, or Apache with the committed `.htaccess`).
- Expected: a missing image or script costs nothing and looks like before.
- Actual: each miss boots PHP and the kernel, which answers `text/plain` "Not found". The kernel's error pages are plain text, because `ImsApp` does not override `error()`. The main checkout's uncommitted `.htaccess` and `_router.php` exclude asset extensions. On the dev site that change was live: Apache answered with its own 404. I did not test the fix on its own.

### P2-T11 (S4) The test router and Apache disagree on PATH_INFO URLs
- Steps: GET `/index.php/extra` on the test server and on the dev site.
- Expected: the test server copies Apache, as its comment says.
- Actual: the test server gives a kernel 404. Apache serves `index.php` (302 to login). Folder URLs differ too (php -S 404 against Apache 403), but that was already true before.

### P2-T12 (S4) Session strict mode differs between old and routed pages
- Steps: send `IMS_SESSION=<made-up id>` to `/_kernel/ping` and to `/login.php`.
- Expected (3.10): session cookie parameters match exactly.
- Actual: the routed page refuses the unknown id and issues a new one. The old page adopts it and creates a session file under that id. Login regenerates the id, so session fixation is limited. The two kinds of page still behave differently. Setting `session.use_strict_mode` in `Auth::start()` would make them equal.

### P2-T13 (S4) TESTING.md is stale
- Steps: grep `docs/TESTING.md` at 24e3182.
- Expected: the new gates are listed and the counts are right.
- Actual: `guard` and `golden` are documented. `architecture` and `kernel` are not mentioned anywhere, nor in `database/tests/README.md`. "22 gates" (3 places, plus the diagram) and "16 of them again with it on" are wrong: there are 26 gates and 14 run with the integration on. Also not mentioned: the test server now sends unknown paths to the kernel, `data_health.php`, and `build_classmap.php`. The main checkout changes 7 lines of TESTING.md. I did not review that.

### P2-T14 (S4) The class map check passes a file that would never load
- Steps: add `src/Helpers/p2qa_funcs.php` holding only a function, then run `build_classmap.php --check`.
- Expected: the gate warns, because the glob that used to load every helper file is gone.
- Actual: "classmap up to date", exit 0. The function would be undefined at run time. No such file exists today, so this is latent.

### P2-T15 (S4) The OPS-04 case was rewritten in the same commit that makes it pass
- Old test: set the session zone to `+13:00` and compare dates. New test: read `@@session.time_zone` and compare `CURDATE()` with the app date. The new test checks the right thing, because the zone is pinned at connect. But this MySQL server is already on Africa/Lagos, so the date comparison alone would pass even without the fix. The `+01:00` check is what carries the test. Acceptable. Recorded so that later phases keep the `+01:00` assertion.

## Clean-up
- Test servers stopped. Worktrees `_review/p2-qa` and `_review/p2-qa-base` removed. Database `ims_p2qa_test` dropped. Stray session files from my probes deleted.
- The fd621cd worktree I first created (`_review/p1-qa`) was removed by someone else during my run, after the browser sweep. I recreated it as `_review/p2-qa-base` for the CLI comparison.
- No commits. The only change in the main checkout is this file.
