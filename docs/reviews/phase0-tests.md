# Phase 0 test report (tester)

Commit tested: `de0319d` on `revamp/phase-0`. Tested in a separate worktree (`_review/p0-qa`) on the test database `ims_p0qa_test`, test server port 8192. Date: 2026-10-12.

Desired result: `docs/REVAMP-PLAN.md` section 5, Phase 0, steps 1 to 8 and the exit criterion. Author's claims: `docs/REVAMP-LOG.md`, Phase 0.

## Summary

| Requirement | Expected | Actual | Verdict | Evidence |
|---|---|---|---|---|
| Step 1: test databases | `ims_test` and `crm_test`; DB settings overridable only outside production; core `Testing` guard refuses names not ending in `_test` | `ims_test` done with a guard in `database/tests/_test_env.php`. No `crm_test`. No guard in core. Config uses `defined('DB_NAME') \|\|` instead of an env override; that design is sound and stronger than the plan. The missing parts are not mentioned in the log. | FLAWED | P0-T07. Refusal tests all pass (see exit criterion row). |
| Step 2: no dev-host tests | Router for `php -S`; every HTTP test, browser tool and the demo script runs against a test server, never the Apache dev host | Router works (`/o/demo-shop` 200, `/o/nope-slug` 404). The router sets the test env even without the prepend. PHP HTTP tests use the test server. The browser tools only changed their default URL. They still drive any host in `IMS_BASE`, including the Apache dev host, with no check. | FLAWED | P0-T02 |
| Step 3: stubbed outside services | Mail to a file, Paystack and the other app stubbed, job runner cannot reach real services under test | Mail goes to `logs/test-mail.log`. Paystack throws. `run_jobs.php --reconcile --notify` under the test prepend hit the Paystack stub and wrote mail to the log. The other app defaults to `127.0.0.1:9`, but `IMS_TEST_CRM_URL` accepts any URL, including the real dev Customers app. | FLAWED | P0-T05 |
| Step 4: fresh database each run | Drop and rebuild from migrations every run | `run_all.php` drops, creates and migrates the test DB every run (twice confirmed, "Rebuilt ims_p0qa_test from migrations (exit 0)"). | FLAWLESS | run outputs |
| Step 5: clean suites | Suites stop deleting global rows | Not done. Author says a rebuilt DB makes it unnecessary. That is valid for data safety. These deletes stay in `integration_scenarios.php`, `integration_off_scenarios.php`, `lookup_scenarios.php`. | Deviation accepted | grep of `DELETE FROM rate_limits / integration_state` |
| Step 6: scheduler kept apart | Recorded in `TESTING.md` that the Customers app's pull reads the dev IMS only | `TESTING.md` mentions the pull only as the reason three tables are skipped by the tripwire. It does not say the pull keeps reading the dev IMS only. The task does run every 3 minutes against `crm/database/pull_ims.php`. | FLAWED (minor) | P0-T10 |
| Step 7: baseline | 22 gates, plan suites and browser sweep green on test DBs; becomes the baseline | Gates: 1468/1468 on run 2. Run 1 gave 1467/1468 (core replay check flaked, reproduced, P0-T04). Plan: 61 cases, 18 pass, 43 fail, both runs. Browser sweep: not green. `smoke.js` exits 1 on a clean app and `csp_check.js` fails 5 checks. The 78-page sweep from run 1 (`browser_sweep`) has no script in the repo and was not re-run. | FLAWED | P0-T03, P0-T04, P0-T06 |
| Step 8: characterisation tests | Tests for sale arithmetic, VAT report, isolation, ledger consistency, integration contract that survive moving a module | Not written. Author names the existing gates plus 18 passing plan cases as the set. These cover the listed topics, but they call the old model classes directly (`SaleModel::create` etc.), which Phase 3 and 5 remove. They cannot prove a moved module behaves the same. | FLAWED | P0-T08 |
| Exit: suites only on `*_test` | Every attempt to use `ims_db` refused | Refused (exit 2, before connecting) for: every gate, `run_all.php`, `plan_money.php`, `plan_race.php`, `_demo_tenant.php`, `serve.php`, `_http_e2e.php`, `ledger_probe.php`; also `ims_db_test_x`, `IMS_DB_TEST`, `ims_db;_test`; a prepend file and a script that define `DB_NAME='ims_db'` first. | FLAWLESS for PHP entry points | commands in "How I tested" |
| Exit: outside services refused | Real email, Paystack, Customers app unreachable | Email and Paystack refused. Customers app reachable through `IMS_TEST_CRM_URL`. Browser tools reach the dev host through `IMS_BASE`. | FLAWED | P0-T02, P0-T05 |
| `ims_db` unchanged (own method) | Identical before and after | Per-table `mysqldump` hash of all 63 tables (no tables skipped) plus a schema hash: identical before run 1, after run 2, and after the browser and job runner tests. | FLAWLESS | `diff` of fp0 and fp2: no difference |
| Runner reports truthfully | A suite that did not run is not "ok" | With a missing test DB, every suite prints a message, exits 0, and the runner prints `ok 0/0` and `ALL GREEN`. | FLAWED | P0-T01 |
| Plan results vs run 1 | Only documented changes | Case by case, only STK-05, STK-05b (FAIL to PASS) and the 5 new RACE cases differ. Matches the log exactly. | FLAWLESS | see "Plan comparison" |
| Docs accuracy | `TESTING.md` and `database/tests/README.md` match the code; nothing sends people to `ims_db` | Main sections updated. Several stale parts remain that point to the dev host or `ims_db`. | FLAWED | P0-T09 |
| Regressions | Nothing that worked before breaks | `smoke.js` now exits 1 by default (favicon). The README "working login fast" step no longer gives a dev login. | FLAWED | P0-T03, P0-T09 |

## Plan comparison

Both of my runs gave per suite: plan_money 8 pass 15 fail, plan_pay 1/4, plan_race 0/5, plan_rba 5/14, plan_smb 4/5. Total 61 lines, 18 pass, 43 fail. 61 lines hold 57 distinct ids because `RBA-02g` is recorded 4 times and `ACC-07` twice; this matches run 1 and `phase0.jsonl`.

Compared line by line with `run1.jsonl` (the 56 plan lines; the 78 `browser_sweep` lines excluded):

| Case | Run 1 | Now | Why |
|---|---|---|---|
| STK-05 | FAIL | PASS | Fresh database has no dev drift (documented) |
| STK-05b | FAIL | PASS | Same (documented) |
| RACE-01 | none | FAIL | New: returned 8 of 5 (F-051) |
| RACE-02 | none | FAIL | New: sale saved to a closed day (F-059) |
| RACE-03 | none | FAIL | New: 0 active Owners left (F-061) |
| RACE-04 | none | FAIL | New: void allowed after a return (F-050) |
| RACE-05 | none | FAIL | New: duplicate invoice number (F-052) |

No other result changed. Detail text changes only (ids, and PLN-03 "12 of 15" / "15 of 15" / "14 of 15" trials, a FAIL each time). RACE-05 is a FAIL every time but which person wins (A or B) varies between runs.

## Findings

### P0-T01 (S2) The runner reports "ALL GREEN" when no test ran

Steps:
1. `IMS_TEST_DB=ims_p0qa_absent_test IMS_GUARD_DB=none php database/tests/run_all.php --no-reset --only=money,rbac`

Expected: the run fails, because the suites never connected.

Actual: each suite prints "Service temporarily unavailable" and exits 0 (the old `Database` connect exit). The runner prints `rbac ok 0/0`, `money ok 0/0`, `Checks: 0 of 0 pass.`, `ALL GREEN`, exit 0. `run_all.php` trusts the exit code alone and never requires `n > 0`. The same happens for any suite that dies early with exit 0. `php database/tests/money_scenarios.php` alone on a missing DB also exits 0.

### P0-T02 (S2) Browser tools still drive any host, including the Apache dev host on ims_db

Steps:
1. Start any web server, for example a fake on `127.0.0.1:8196`.
2. `IMS_BASE=http://127.0.0.1:8196 node database/tools/browser/smoke.js demo demopass123`

Expected (plan step 2 and exit criterion): the browser tools may not drive the Apache dev host; an attempt is refused.

Actual: the tool sent `GET /login.php` to whatever host it was given. Only the default changed to `127.0.0.1:8090`. With `IMS_BASE=http://localhost/BIZLQ-mini/ims/public` it would log in on `ims_db` (tenant 30 has user `demo`), and `sales_parity.js` and `location_sale.js` record real sales. I did not run that against the dev host, to keep `ims_db` untouched. `database/tools/browser/README.md` still names the dev host as the default (P0-T09). Suggested fix: the test server sends a marker header (for example `X-IMS-Test-DB`), and every browser tool refuses to run without it.

### P0-T03 (S3) smoke.js fails on a clean app on the test server (regression)

Steps:
1. `IMS_TEST_DB=ims_p0qa_test php database/tests/serve.php 8192`
2. `php database/tests/_demo_tenant.php create`
3. `IMS_BASE=http://127.0.0.1:8192 node database/tools/browser/smoke.js demo demopass123`

Expected: "NO BROWSER ERRORS", exit 0.

Actual: exit 1 with one problem: `[login] console.error: Failed to load resource: ... 404`. The server log shows the only 4xx is `GET /favicon.ico`. The tool filters favicon from the response URL but not from the console message, whose text has no URL. On Apache the request was served by XAMPP's own `C:/xampp/htdocs/favicon.ico`, so this passed before Phase 0. All 23 default pages loaded with no PHP error and no other HTTP error. The log says the smoke ran "12 pages"; the default list has 23, so the author's run was not the default one.

### P0-T04 (S3) Core gate flakes when two runs share the machine

Steps:
1. Start 6 copies of `php database/tests/core_scenarios.php` at the same time.

Expected: 81/81 each time.

Actual: 5 of 6 failed `replaying the identical request is refused - 200 then 200`. My run 1 hit the same failure (`core (on) FAIL 80/81`), while another reviewer's run was on the same machine (`ims_p0logic_test` existed). Cause: `vendor/bizlq/core/tests/stub_peer.php` keeps nonces in one fixed temp file `bizlq-core-stub-nonces.json` with a read-modify-write, so parallel runs lose each other's writes. `_test_server.php` and `lookup_scenarios.php` also write fixed temp files (`ims-test-server.out`, `ims-stubcrm.out`). The plan runs modules in parallel worktrees, so this will recur. The code is in core (outside this commit), but Phase 0 claims a reliable green baseline.

### P0-T05 (S3) The other app can be pointed at the real dev Customers app

Steps:
1. `IMS_TEST_DB=ims_p0qa_test IMS_TEST_CRM_URL=http://crm.bizlq.test php <script that boots _test_bootstrap.php and prints CRM_URL>`

Expected (step 3 and exit criterion): under test the other app is a stub; a real service is refused.

Actual: `CRM_URL=http://crm.bizlq.test`. `crm.bizlq.test` resolves to 127.0.0.1 in the hosts file and is the dev Customers app on `crm_db`. `_test_env.php` accepts any URL. Same for `IMS_TEST_BASE_URL`. Suggested fix: accept only `127.0.0.1` or `localhost` with an explicit port, and refuse known dev host names.

### P0-T06 (S3) csp_check.js is not green on the documented flow

Steps:
1. As P0-T03 steps 1 and 2, then `IMS_BASE=http://127.0.0.1:8192 node database/tools/browser/csp_check.js demo demopass123`

Expected: "CSP OK" (step 7, browser sweep green).

Actual: `FAILED (5)`.
- Four toggles missing on `customers.php`, `locations.php`, `cash_up.php`, `purchase_orders.php`. The demo script makes an SMB business (`Tier: SMB`); the old dev demo tenant 30 is Enterprise. After setting the test demo to Enterprise these 4 pass.
- `data-confirm shows a prompt and Cancel stops the submit - []`. The check waits for a native browser dialog, but `ui.js` now uses the in-app dialog. The check is stale (it predates Phase 0), and still fails.
The log does not mention `csp_check.js`. Header, injection and 82 to 85 Alpine control checks pass.

### P0-T07 (S3) Step 1 only half done, without saying so

Steps: read `REVAMP-PLAN.md` Phase 0 step 1, then search the code.

Expected: `crm_test`, and a `Testing` guard in core, or a recorded reason.

Actual: no `crm_test` anywhere, no guard in `vendor/bizlq/core`. The guard lives in the IMS test folder only. The log lists steps 5 and 8 as "answered differently" but not step 1. If the Customers app is meant to do its own part in its own session, the log should say so.

### P0-T08 (S3) Step 8 reason only partly valid

Steps: compare the plan text with the gates named as the characterisation set.

Expected: tests that keep the same result when a module moves.

Actual: the named gates do cover sale arithmetic (`money`), VAT report (`returns_tax`), ledger (`integrity`, `ledger_probe`), integration contract (`integration`) and isolation (several). But they call the old classes directly (`SaleModel::create`, `ReturnModel::create`, `BusinessDayModel::openDay`). Phase 3 rewrites and Phase 5 deletes these classes, so the gates must be rewritten too. A rewritten test does not prove unchanged behaviour. No recorded figures (for example a VAT report output or HTTP page snapshots) exist to compare against. Suggested: record golden outputs over HTTP or through a thin adapter now.

### P0-T09 (S3) Stale docs still point to the dev host or ims_db

Steps: read the docs after the change.

Actual:
- `database/tools/browser/README.md` line 16: default `IMS_BASE` is `http://localhost/BIZLQ-mini/ims/public` (the dev host). The code default is now `127.0.0.1:8090`.
- `docs/TESTING.md` section 6 "CI" paragraph: says CI "runs the migrations and all 22 gates", and to reproduce "point a copy of config.php at an empty schema, run php database/migrate.php, then the loop below". `migrate.php` on its own migrates `ims_db`. Editing `config.php` has no effect on tests any more. CI now runs `run_all.php`.
- `docs/TESTING.md` section 6 "Run the whole suite" loop: still the old loop, not `run_all.php` (it runs on an unrebuilt `ims_test`).
- `docs/TESTING.md` section 1 table, layer 4: "page POSTs behave over Apache".
- `docs/TESTING.md` section 7, M1: "Load /ims/public, enter demo / demopass123" (the dev host).
- `README.md` setup step 6: `_demo_tenant.php create` is offered as the quick dev login. It now creates the demo in `ims_test` (or exits 0 with "Service temporarily unavailable" if that DB is missing), so it no longer gives a login on the dev site. This is a regression in the dev workflow.
- `_demo_tenant.php` always prints `http://127.0.0.1:8090/login.php`, even when the server runs on another port.
- `database/tests/integrity_scenarios.php` header still says "test tenant in ims_db".
- `TESTING.md` gate table reference counts are old (rbac 18, now 25; location 82, now 107).
- `TESTING.md` lists `page_snapshot.php` and `money_totals.php` as verification tools. Both still boot `src/bootstrap.php` on `ims_db`, and `page_snapshot.php` defaults to the dev host. They are not tests, but the doc does not warn about it.

### P0-T10 (S4) Scheduler separation not written down as the plan asks

Steps: search `TESTING.md` for the scheduler.

Expected: a line that the Customers app's scheduled pull keeps reading the dev IMS only.

Actual: only mentioned as why `integration_nonces`, `integration_state`, `rate_limits` are skipped by the tripwire. The Windows task `\BIZLQ CRM pull from IMS` runs `crm/database/pull_ims.php` every 3 minutes.

### P0-T11 (S4) The tripwire has blind spots and can be silenced

Steps:
1. Read `devFingerprint()` in `run_all.php`.
2. Run with `IMS_GUARD_DB=none` (as in P0-T01).

Actual:
- It skips `integration_nonces`, `integration_state` and `rate_limits`. These are exactly the tables the suites delete from (see the step 5 row). If the DB guard ever failed, those deletes on `ims_db` would not be caught.
- If `IMS_GUARD_DB` names a missing database, or `ims_db` does not exist, the check is skipped with no line printed. A reader cannot tell "untouched" from "not checked".
- `CHECKSUM TABLE` hashes are fine for detection; my own per-table dump agreed.

### P0-T12 (S4) Plan result files pile up as untracked files

Steps: `php database/tests/run_all.php --plan`, then `git status`.

Actual: each run appends to `database/tests/plan/results/gate.jsonl` (or `<PLAN_RUN>.jsonl`), which is not ignored by git. Repeated runs append duplicates to the same file. Minor, but easy to commit by mistake.

## How I tested

- Worktree `C:/xampp/htdocs/BIZLQ-mini/_review/p0-qa` at `de0319d`, config copied. `IMS_TEST_DB=ims_p0qa_test` for every run.
- `run_all.php --plan` twice (`PLAN_RUN=qa1`, `qa2`). Run 1: 1467/1468 (core replay flake, P0-T04). Run 2: 1468/1468. Off pass 883 checks (same as run 1 of the system test), on pass 585. Plan 61 / 18 / 43 both times.
- Refusal attempts (all exit 2 with "Refusing to run" before connecting): `IMS_TEST_DB=ims_db` with `money_scenarios.php`, `run_all.php`, `plan/plan_money.php`, `plan/plan_race.php`, `_demo_tenant.php create`, `serve.php 8192`, `_http_e2e.php setup`, `ledger_probe.php`; `IMS_TEST_DB` set to `ims_db_test_x`, `ims_db;_test`, `IMS_DB_TEST`; `-d auto_prepend_file` defining `DB_NAME='ims_db'` for a gate and for `serve.php`; a script defining `DB_NAME='ims_db'` then requiring `_test_bootstrap.php`.
- Router without the prepend: a probe page returned `{"testing":true,"db":"ims_p0qa_test"}`.
- Services: `Mailer::sendRaw` returned true in 0.001 s and wrote one line to `logs/test-mail.log`; `Paystack::verify` and `initialize` threw "Paystack is not reachable from tests."; `run_jobs.php --reconcile --notify` under the test prepend with one pending payment: reconcile checked 1, applied 0, payment still pending, one low-stock mail in the log file, none sent.
- `ims_db`: my own fingerprint is an md5 per table of `mysqldump --no-create-info --order-by-primary` for all 63 tables, plus a schema dump hash. Taken before run 1, twice to check it is stable, after run 2, and at the end. All identical. The runner's own check also said "Dev database untouched" both runs.
- Browser: `serve.php 8192`, demo created (tenant 109), `smoke.js` default list (23 pages) and `csp_check.js`, then again with the demo set to Enterprise in the test DB. `/o/demo-shop` gave 404 until the demo's order page was switched on (`order_slug`, `orders_enabled`), then 200; `/o/nope-slug` 404.
- Cleanup: test server stopped, `ims_p0qa_test` dropped, worktree removed.
