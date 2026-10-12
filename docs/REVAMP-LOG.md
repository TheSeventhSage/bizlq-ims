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
