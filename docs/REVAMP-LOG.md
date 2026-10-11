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

_(to be filled when they report)_
