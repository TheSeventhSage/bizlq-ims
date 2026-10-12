# Phase 0 logic review (commit de0319d)

Reviewer: logic reviewer, independent of the author. Worktree `_review/p0-logic` at de0319d, database `ims_p0logic_test`, test server port 8191. All evidence below was re-run by me. Worktree and databases are removed.

**Verdict: SOUND WITH FIXES**

The name guard works in every order I tried and the full run reproduces 1468 of 1468 with `ims_db` untouched. But the runner can report ALL GREEN when suites never ran, it can hang forever, the race suite can pass for the wrong reason, and the exit criterion ("a deliberate attempt to point a suite at ims_db or at a real outside service is refused") is only half met: a test can still read and write `ims_db` by name, and the CRM URL guard accepts the dev CRM.

## Findings (most severe first)

### 1. run_all reports ALL GREEN when a suite never connected

- **What.** `Database::getInstance()` calls `die('Service temporarily unavailable...')` on a failed connection. `die('string')` exits with code 0. `run_all.php` treats exit 0 as ok and does not check that any checks ran.
- **Evidence.**
  ```
  $ IMS_TEST_DB=nosuch_test php database/tests/billing_scenarios.php
  Service temporarily unavailable. Please try again later.
  exit=0
  $ IMS_TEST_DB=nosuch_test php database/tests/run_all.php --only=billing --no-reset
    billing                      ok       0/0     0.2s
    billing (on)                 ok       0/0     0.2s
  Checks: 0 of 0 pass.
  ALL GREEN
  exit=0
  ```
  Code: `src/Helpers/Database.php:22-26`, `database/tests/run_all.php:49-52`.
- **Impact.** A broken test database, a wrong password in CI, or a dropped connection gives a green run. This is the worst kind of false pass for a gate.
- **Fix.** In `run_all.php`, a suite passes only if `$code === 0 && $n > 0 && $p === $n`. Also, in `Database::getInstance()`, add `if (PHP_SAPI === 'cli') { fwrite(STDERR, ...); exit(1); }` before the `die`, so a CLI script that cannot connect exits non-zero. A `try/catch` in `_test_bootstrap.php` would not help, because `die` is not an exception.

### 2. run_all hangs forever when a suite writes more than a pipe buffer to stderr

- **What.** `run()` reads all of stdout, then all of stderr (`run_all.php:16-17`). If the child fills the stderr pipe first, the child blocks on write and the parent blocks on read. Classic deadlock.
- **Evidence.** Same `run()` body, child writes N bytes to stderr:
  ```
  N=4000    code=0 len=4149 0.2s
  N=200000  (killed by timeout after 20 s, exit 124)
  ```
  With `2 => ['redirect', 1]` and a single read: `N=200000 code=0 len=200149 0.2s`.
- **Impact.** One noisy deprecation storm or a stack-trace loop and CI hangs until the job timeout. `plan_race.php:34` (`finish()`) has the same pattern.
- **Fix.** `proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], ...)` and `$out = stream_get_contents($pipes[1]);`. This also keeps stdout and stderr in true order, so the "last 15 lines" shown on failure are the real last lines.

### 3. plan_race passes cases for the wrong reason when any other transaction is in a lock wait

- **What.** `waitingAtLock()` counts every `LOCK WAIT` transaction on the whole server (`plan_race.php:25`). Waits in another database, or in the author's parallel run on `ims_test`, make it return at once, before the children reach the lock. The holder then commits early, the children run one after the other, and the race never happens.
- **Evidence.** Three clean runs: all five cases FAIL every time (deterministic). Then I parked two sessions in a lock wait on an unrelated scratch database and ran it again:
  ```
  unrelated_waits = 2
  [FAIL] RACE-01 ...
  [PASS] RACE-02 ... cashier refused: day not open; sales on the closed day: 0
  [PASS] RACE-03 ... O1 ok; O2 refused: You cannot deactivate the last Owner.
  [FAIL] RACE-04 ...
  [PASS] RACE-05 ... A ok; B ok; invoices INV-000001,INV-000002
  ```
  Three known bugs (F-059, F-061, F-052) reported as passing.
- **Impact.** The race suite is the proof for Phase 2 fixes. It can turn green with no fix at all.
- **Fix.** Count only waits from the children's own connections. Simplest exact form: count `LOCK WAIT` rows in `information_schema.innodb_trx` joined to `information_schema.processlist` on `trx_mysql_thread_id = id` where `processlist.db = DB_NAME` and the thread is not the parent's own connection or the holder. I tested the narrower form `SELECT COUNT(DISTINCT requesting_trx_id) FROM information_schema.innodb_lock_waits WHERE blocking_trx_id = <holder trx id>`: with the same two unrelated waits, all five cases correctly FAIL. Prefer the processlist form, because after a fix child B may wait on child A instead of on the holder.

### 4. RACE-02 cannot pass against the planned F-059 fix; it will stall and then crash

- **What.** The plan (REVAMP-PLAN "Locks") says a sale takes a shared lock on the business day first, and close takes an exclusive lock. In RACE-02 the parent holds the stock row on connection `$h`, the child sale takes the day lock and waits on `$h`, then the parent calls `closeDay()` on its other connection and waits on the child. The parent never reaches `$h->commit()`. InnoDB sees no cycle (the `$h` transaction is idle, not waiting), so `closeDay()` fails only after `innodb_lock_wait_timeout` (50 s here), times the planned two retries, then throws out of the script.
- **Evidence.** `plan_race.php:58-60`; plan lines 353 and 365; `SELECT @@innodb_lock_wait_timeout` = 50. Reasoned from the planned lock order, not run (the fix does not exist yet).
- **Also.** The assertion `sales on the closed day === 0` is wrong for the correct fix: with the day lock, the sale that started first is allowed to finish on the open day, and then the day closes with it inside. The right invariant is "every sale on a closed day committed before `closed_at`, and is in the day's totals".
- **Fix.** Run the close in a child process too (`startPeople(['C' => sale, 'X' => close])`), wait until both are parked or the closer has finished, then commit `$h`. Assert `no sale has created_at > business_days.closed_at` instead of "no sale at all".

### 5. A test can still reach ims_db by name; the guard trusts names, not the server

- **What.** The guard pins `DB_NAME`, but tests connect as `root`. Any qualified name or `USE` goes straight to the dev data.
- **Evidence.**
  ```
  require _test_bootstrap.php; Database::query("USE ims_db"); SELECT DATABASE(), COUNT(*) FROM tenants
  -> ims_db rows:8   exit=0
  SELECT COUNT(*) FROM ims_db.tenants   -> 8   exit=0
  ```
  The tripwire would catch a later write to most tables, but only after the damage, and it has blind spots (finding 6).
- **Impact.** The exit criterion says a deliberate attempt is refused. This one is not.
- **Fix (simpler and exact).** Run tests as a MySQL user that only has rights on test databases: `CREATE USER 'ims_tester'@'localhost'; GRANT ALL ON \`ims\_%test\`.* TO 'ims_tester'@'localhost';` and have `_test_env.php` define `DB_USER`/`DB_PASS` (config must then guard those two with `defined() ||` like `DB_NAME`). I checked that such a user is refused by the server: `SELECT ... FROM ims_db.tenants` gives `ERROR 1142 SELECT command denied`, `USE ims_db` and `CREATE DATABASE ims_db_x` give `ERROR 1044`. Note: on this XAMPP the database-level `GRANT` itself failed with `ERROR 1034 Index for table 'db' is corrupt`, so `mysqlcheck -uroot --repair mysql db` is needed first (ops task). With this in place the tripwire becomes a backup, not the only defence.

### 6. Tripwire blind spots: schema changes, triggers, views, excluded tables

- **What.** `CHECKSUM TABLE` only covers row data of base tables, and MariaDB's row checksum skips NULL values. Three tables are excluded.
- **Evidence.** Scratch database run through the exact `devFingerprint()` code:
  ```
  update one value                 detected
  swap values between rows         detected
  NULL to empty string             detected
  fractional second change         detected
  create table                     detected
  insert then delete (AI bump)     MISSED
  add index                        MISSED
  add nullable column              MISSED
  change column default            MISSED
  create trigger                   MISSED
  create view                      MISSED
  write to excluded rate_limits    MISSED
  ```
  The excluded tables (`integration_nonces`, `integration_state`, `rate_limits`, `run_all.php:27`) are exactly what a test that wrongly talks HTTP to the dev host would write (logins, signed calls).
- **Cost.** Not a concern: 0.043 s for all 63 tables (3.5 MB). It is a full scan per table, so it grows with data, but this is a dev copy.
- **Impact.** A test that runs a migration or DDL against `ims_db` passes the tripwire.
- **Fix.** Add a schema hash to the fingerprint: rows of `information_schema.columns`, `statistics`, `triggers`, `views`, `routines` for the schema, plus `tables.auto_increment`. For the excluded tables, keep them out of the CHECKSUM but compare `MAX(id)` / row counts filtered to rows created during the run window, or accept the noise and tell the developer to pause the "BIZLQ CRM pull from IMS" scheduled task (it exists and is Ready) during a run.

### 7. The CRM URL guard accepts the real dev CRM

- **What.** `_test_env.php:19` takes `IMS_TEST_CRM_URL` as is. `sso_scenarios.php:15,72` sets it to `http://crm.bizlq.test`, which the hosts file maps to 127.0.0.1, the live dev CRM on Apache.
- **Evidence.**
  ```
  IMS_TEST_CRM_URL=http://crm.bizlq.test php -r 'require _test_bootstrap.php; echo Crm::crmUrl();'
  -> CRM_URL accepted: http://crm.bizlq.test
  ```
  `LookupModel.php:53-62` sends a signed request to `Crm::crmUrl()`. The SSO suite does not call lookup today, so no request was made, but nothing stops one.
- **Impact.** Exit criterion "a real outside service is refused" is not met for the other app.
- **Fix.** In `_test_env.php`, refuse a CRM URL unless its host is `127.0.0.1`, `localhost` or ends in `.invalid`. In `sso_scenarios.php` use `http://crm.invalid` (reserved, never resolves); the SSO test only needs an exact string match.

### 8. --only with a wrong name runs nothing and reports ALL GREEN

- **Evidence.** `run_all.php --only=biling --no-reset` prints no suites, `Checks: 0 of 0 pass.`, `ALL GREEN`, exit 0. Unknown long options (`--bogus`) are also ignored.
- **Fix.** `if ($only && ($bad = array_diff($only, GATES))) { fwrite(STDERR, 'Unknown gate: ' . implode(',', $bad)); exit(2); }`. Finding 1's `$n > 0` rule also makes an empty run fail.

### 9. The guard allows any `*_test` name, including other apps' test databases

- **What.** The regex is `/^[a-z0-9_]+_test$/`. `IMS_TEST_DB=crm_test` is accepted, and `run_all.php:36` then drops it.
- **Also.** `$` matches before a trailing newline: `IMS_TEST_DB=$'ims_test\n'` passes the check (`DB_NAME=ims_test` plus newline). It fails closed later (`ERROR 1102 Incorrect database name`), so no harm, but the check is not exact.
- **Fix.** `/^ims_[a-z0-9_]*test\z/` (or `^ims(_[a-z0-9]+)*_test\z`). It keeps `ims_test`, `ims_p0logic_test`, and refuses `crm_test` and the newline.

### 10. Browser tools are not refused when pointed at the dev host

- **What.** The tools default to `http://127.0.0.1:8090`, which is good, but `IMS_BASE=http://ims.bizlq.test` is accepted silently. The plan says none of them may drive the Apache dev host.
- **Fix.** In `_router.php` (it runs on every request) send `header('X-IMS-Test-DB: ' . DB_NAME)`. Each tool fetches `/login.php` first and exits if the header is missing or does not end in `_test`. Also update `database/tools/browser/README.md`, which still says the default is `http://localhost/BIZLQ-mini/ims/public`.

### 11. Router parity gaps with Apache (minor)

- **Evidence (serve.php on 8191).** `/o/no-such-shop` 404, `/o/no-such-shop/` 404, `/order.php?b=no-such-shop` 404: correct. `/o/AB` and `/o/ab` give **302**: `php -S` falls back to `index.php` for any unknown path without a file, while Apache gives 404.
- **Also.** With `[QSA]`, Apache builds `order.php?b=slug&b=other` for `/o/slug?b=other`, so PHP sees `b=other`. The router forces `b=slug`. The router's behaviour is the better one; the difference only matters if a test relies on it. (Reasoned from mod_rewrite rules, not run on Apache.)
- **Fix.** In `_router.php`, after the `/o/` branch: `if (!is_file(PUBLIC . $path) && !is_dir(PUBLIC . $path)) { http_response_code(404); return true; }`.

### 12. Refusal inside php -S is a fatal error, not a message (minor)

- **Evidence.** `IMS_TEST_DB=ims_db php -S ... _router.php`, request `/login.php`: `Fatal error: Uncaught Error: Undefined constant "STDERR" in _test_env.php:8`. The CLI server SAPI has no `STDERR` constant. It is still refused, so this is cosmetic.
- **Fix.** `error_log($msg); if (PHP_SAPI !== 'cli') http_response_code(500); exit(2);` or `fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), $msg)`.

### 13. The exit criterion has no gate of its own

- **What.** The refusals were proved by hand (author's log, and this review). No suite in `GATES` checks them, and no gate sends mail (after a full run `logs/test-mail.log` did not exist), so a later change can silently remove a stub or the guard.
- **Fix.** Add `guard_scenarios.php` to `GATES`: spawn `php -r` children with `IMS_TEST_DB=ims_db`, `crm_test`, `''`, `ims_test\n` and assert exit 2 or success as expected; assert `Paystack::verify()` throws; assert `Mailer::sendRaw()` appends to the log; assert a non-local `IMS_TEST_CRM_URL` is refused; with the scoped user (finding 5), assert `SELECT FROM ims_db.tenants` is denied.

### 14. Small items

- The tripwire silently disables itself when the guard database is missing (`run_all.php:28,70`), including a typo in `IMS_GUARD_DB`. Print "tripwire skipped: <name> not found" so it is visible.
- `csp` and `core` do not touch the database or the integration flag, so their "(on)" runs repeat the same work. Drop them from `GATES_ON`.
- Possible false positive: the CRM pull's `ack.php` path writes `sales.crm_customer_id`, `customers.crm_customer_id`, `integration_failures` and prunes `integration_feed` in `ims_db` (`FeedModel.php:261-295`). If the scheduled pull links new dev data during a run, the tripwire fires. Rare in steady state.
- Plan deviations, acceptable for the IMS but worth recording: the override is by a test-only constant, not an env var gated on `APP_ENV`; the guard lives in the IMS test env, not in a core `Testing` class.

## Confirmed correct

- **Full run.** `IMS_TEST_DB=ims_p0logic_test php database/tests/run_all.php`: rebuilt from migrations (exit 0), 22 gates off and 16 on, `Checks: 1468 of 1468 pass.`, `Dev database untouched (fingerprint identical).`, exit 0.
- **CI config path.** Same full run with `config.php` generated from `config.example.php` by the workflow's own `sed` (host 127.0.0.1): 1468 of 1468, exit 0. No unguarded constant clashes with `_test_env.php`. Requires in test paths resolve with exact case against `git ls-files` (Linux safe). `vendor/` (PHPMailer, bizlq/core) is tracked, so no composer step is needed. Root over TCP with `MARIADB_ROOT_PASSWORD` can DROP and CREATE; `MARIADB_DATABASE: ims_test` is redundant but harmless; `healthcheck.sh` ships in `mariadb:10.11`. Not run on GitHub itself, and CI uses MariaDB 10.11 while dev is 10.4.32.
- **Name guard, every order I tried.**
  - `ims_db`, `ims_db_test2`, `x_test;DROP`, `IMS_TEST`, `_test`, `'ims_test '`: refused, exit 2.
  - `''` falls back to `ims_test`.
  - config loaded before `_test_env`: `Refusing to run: DB_NAME is already 'ims_db'.` exit 2.
  - `define('DB_NAME','ims_db')` then `_test_bootstrap`: refused, exit 2.
  - `IMS_TESTING` defined early (skips the env file): `_test_bootstrap`'s `SELECT DATABASE()` check refuses, exit 2.
  - Uppercase `IMS_P0LOGIC_TEST` predefined: refused.
- **Every test entry point** (all `*_scenarios.php`, `_*.php` helpers, `plan/*`, `run_all.php`, `serve.php`, `_router.php`) loads `_test_env.php` before config. The only files that boot `src/bootstrap.php` directly are tools for dev (`migrate.php`, `backup.php`, `run_jobs.php`, `crm_enable.php`, `tools/*.php`), and no test spawns them; `run_all` runs `migrate.php` under the prepend.
- **Child processes.** Every `proc_open` in tests either passes `null` env (inherits) or `array_merge(getenv(), ...)`, so `IMS_TEST_DB` always reaches the child; each child boots through the guard. `_retention_probe.php`, `_race_child.php`, `_pay_child.php`, the stub CRM and the test servers all checked.
- **Author's router claim.** With `IMS_TEST_DB=ims_db`, the stack trace starts in `_router.php(3)`, not the prepend file, confirming that `php -S` does not run `auto_prepend_file` before the router. Loading the env in the router is the right fix.
- **Stubs.** Under the guard, `Paystack::verify('x')` throws `RuntimeException: Paystack is not reachable from tests.`; `PaymentModel::reconcilePending` catches it (`PaymentModel.php:110-121`). `Mailer::sendRaw()` returns true and appends `to=a@example.com subject=s` to `logs/test-mail.log`. PHPMailer is constructed only in `Mailer::send`; no `mail()` call exists. `LookupModel` is the only outbound CRM call and defaults to `127.0.0.1:9`.
- **Migration failure handling.** A bad migration with a failing second statement: `Rebuilt ... (exit 1)`, run stops with exit 1. A single failing statement: same.
- **plan_race determinism.** Three clean runs, five FAIL each time with the same details (4 to 5 s each). Timeouts give `null` (BLOCKED), not a pass.
- **Tripwire value checks.** Detects value changes, swaps between rows, NULL versus empty or zero, fractional seconds, new tables. Cost 0.043 s.
- **Cleanup.** Worktree removed, `ims_p0logic_test` and `ims_p0logic_guard_test` dropped, temporary MySQL user `p0logic_rev` dropped. No file in the main checkout was changed except this report.
