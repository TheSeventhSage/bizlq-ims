# Phase 2 (bridge) logic review

Reviewer: logic reviewer, independent of the author. Code: branch `revamp/phase-2`, commit `24e3182`, diff against `fd621cd`.
Isolation: worktree `_review/p2-logic` (plus `_review/p2-old` at `fd621cd`, used only to compare old behaviour), database `ims_p2logic_test`.

**Verdict: not ready to merge. Fix findings 1 to 4 first (two are a few lines each). The bridge design is sound. The baseline passes (1,542 of 1,542 on my own rebuild). Old pages load the same classes, and the Database swap keeps the same call surface. Phase 2 can exit once those four are fixed, the browser sweep is recorded, and the owner has decided on the orphan rows.**

## Incident during this review (read first)

While testing finding 1, I ran `database/run_jobs.php`, `database/migrate.php` and `database/backup.php` with `IMS_TEST_DB` set. Those three scripts do not load `_test_env.php`, so they ignored the variable and connected to **ims_db**. Evidence and effect:

- `migrate.php`: nothing was applied. `schema_migrations` still has 37 rows, and the last `applied_at` is `2026-10-10 12:50:58`.
- `backup.php`: it only read ims_db. It wrote a dump inside my worktree, which is deleted with the worktree.
- `run_jobs.php`: the dev config has `INTEGRATION_ENABLED = true`, so its housekeeping ran on ims_db. `information_schema.tables.update_time` shows `sso_codes` and `sso_sessions` changed at `2026-10-12 06:40:05`, the moment I ran it. Its purges delete only sign-in codes that expired more than 1 day ago and SSO session rows older than 2 days (`SsoModel::purge`, `src/Models/SsoModel.php:152-153`). It may also have deleted expired integration nonces. `integration_feed`, `orders`, `jobs` and `integration_state` were not touched. Their update times are still 2026-10-10, and `feed_purged_through` did not move. Today `sso_codes` has 0 rows and `sso_sessions` has 1. The binary log and the general log are both off, so I cannot count the deleted rows.
- No business data was touched. These deletions are the same routine clean-up that the dev cron job does. But they were writes to ims_db, and they broke the isolation rule. I am reporting it so the owner knows.

## Findings, most severe first

### 1. A CLI script that cannot reach the database now exits 0 and prints nothing (regression)

- **What.** The old IMS `Database::getInstance` printed the error to STDERR and called `exit(1)` in the CLI. Phase 0 added this on purpose ("A CLI script that cannot connect must fail, not exit 0"). The core class re-throws the `PDOException` instead (`vendor/bizlq/core/src/Database.php:36-41`). The IMS exception handler in `src/load.php:30-36` only logs it. In PHP 8.2, an exception that a user handler has handled ends the script with exit code 0.
- **Evidence.** The same scratch script (bootstrap, then `Database::fetchValue('SELECT 1')`) pointed at a missing database:
  - old tree (`fd621cd`): `old exit=1`, STDERR `Database connection failed: SQLSTATE[HY000] [1049] Unknown database ...`
  - new tree: `new exit=0`, STDERR empty. The only trace is two lines in `logs/app.log`.
  - control test: `set_exception_handler(fn) ; throw` in a file gives `exit=0`.
- **Impact.** If MySQL is down, `migrate.php`, `run_jobs.php`, `backup.php` and every other cron or deploy script reports success. A deploy can go ahead with migrations that never ran. This also applies to any other uncaught exception in the CLI. That part was already true before (same handler), but the database case had been fixed and is now broken again.
- **Fix** (`src/load.php`, exception handler). In the CLI, also write to STDERR and exit non-zero:
  `if (PHP_SAPI === 'cli') { fwrite(STDERR, 'Uncaught ' . get_class($e) . ': ' . $e->getMessage() . "\n"); exit(255); }`
  Add a guard case: a child process with a bad `DB_NAME` must exit non-zero and print to STDERR.

### 2. Per-request state leaks between kernel requests in one process: wrong business and wrong owner flag

- **What.** Plan 3.10 says: "Static caches (`Permission`, `Crm`, `Tier`, the CSP nonce) are reset whenever a new Context starts." The core supports this through `Reset::register` (`vendor/bizlq/core/src/Kernel/Reset.php`), which runs from `Context::__construct` (`Context.php:35`). The IMS registers no hooks. `ImsApp::context` (`src/Kernel/ImsApp.php:362-380`) does not flush `Permission` before it calls `Permission::isOwner()`. It also builds the abilities *before* the `Context` exists, so a reset hook alone would come too late. `CurrentContext` is never cleared after the response.
- **Evidence** (in-process `Testing::request` on `ims_p2logic_test`, scratch `brute.php`):
  - `H Tenant::id after request, session says 81: 80 (A=80)`. After a kernel request for business 80, code in the same process that switches the session to business 81 still gets 80 from `Tenant::id()`.
  - `I1 owner A {"owner":true}` then `I2 clerk B next request {"biz":81,...,"owner":true}`. A non-owner clerk in another business gets the owner flag, so `Abilities` gets every key. After `Permission::flush()`: `I3 ... "owner":false`.
- **Impact.** In production today there is one request per PHP process, so nothing is affected. But Wave A tests will use `Testing::request` many times in one process. Permission tests will then pass when they should fail, and business-scoping tests can act on the wrong business. A future long-running worker would do the same with real data.
- **Fix.**
  - At the top of `ImsApp::context`: `\CurrentContext::set(null); \Permission::flush(); \Crm::flush();`.
  - In `load.php`, register the same flushes with `Reset::register('ims', ...)` for contexts built outside `ImsApp` (jobs).
  - Clear `CurrentContext` at the end of each request: `\CurrentContext::set(null);` in `ImsApp::log()`, which the kernel calls from `finish()`.
  - Add the H and I cases above to the architecture gate.

### 3. ImsApp's signed-in path has no tests

- **What.** The architecture gate only hits `/_kernel/ping` (public), a 404, `login.php` and the order route (`database/tests/architecture_scenarios.php:36-48`). Nothing tests `identify`, `context`, `gate` or `access` with a signed-in user. The log says these "use today's rules", but no gate shows it.
- **Evidence.** I tested them by hand (scratch `brute.php`, all in-process):
  - owner on pro: 200, Context business = `Tenant::id()` = session business
  - unverified user: 302 to login.php
  - inactive user: 302 to login.php
  - session business not matching the user's business: 302 to login.php
  - expired free plan: 302 to upgrade.php
  - trial: 200 with `access: trial`
  - 2FA required and not set up: 302 to security.php
  - idle session: destroyed, 302 to login.php
  - Context features equal `Tier::feature` for all 12 keys.
  These results are correct. But finding 2 shows how easily this path breaks, and nothing would catch it.
- **Fix.** Move these cases into `architecture_scenarios.php`, or into a new `bridge` gate, with routes added via `$kernel->router()` in the test.

### 4. Routed pages and old pages disagree on HTTPS behind a proxy (risk of a redirect loop in production)

- **What.** `bootstrap.php:14-16` trusts `X-Forwarded-Proto` from any client. The kernel trusts it only from `TRUSTED_PROXIES` (`Request.php:47-50`, `ImsApp.php:345`). `config.php` does not define `TRUSTED_PROXIES` (grep finds no match).
- **Impact.** In production behind a proxy that terminates TLS, old pages work. Every routed page gets `301 https://...`, and the proxy forwards that to the app as http again, so the redirect loops forever. Today that affects only `/_kernel/ping`, but it will hit every Wave A page.
- **Fix.** Add `TRUSTED_PROXIES` to `config.php`, empty by default with a comment, and to the deploy checklist. Before Wave A, check the production host (`HTTPS` set by Apache, or a proxy).

### 5. `data_health.php`: one check takes hours on large data; some checks miss rows or mislabel them

- **Heavy query.** "ledger revenue not matching sale totals" is a correlated subquery. `financial_ledger` has no index on `(reference_type, reference_id)`, so EXPLAIN shows `idx_fl_type` with about 110,647 rows per sale, for about 54,742 sales. On `ims_perf_test` (read only), even the first 300 sales hit a 60-second limit (`ERROR 1969 ... max_statement_time exceeded`). The same check written as a grouped join took 5.7 s and found the same 0 rows:
  `SELECT s.tenant_id, s.id FROM sales s LEFT JOIN (SELECT reference_id, SUM(amount) amt FROM financial_ledger WHERE reference_type='sale' AND type='revenue' AND amount>0 GROUP BY reference_id) f ON f.reference_id = s.id WHERE s.status='completed' AND s.revenue <> COALESCE(f.amt,0)`
  "stock that differs from its ledger" took 20.6 s on 11,000 products. Rewrite it the same way, with `GROUP BY product_id`. Neither check had been run on large data: the log's large-data numbers come from `gen_large.php`, not from this tool.
- **Missed rows.** "rows of a business that no longer exists" looks at only 4 tables. A read-only scan of every base table that has a `tenant_id` column in ims_db finds `cost_lots 28` (shown under a different check) and **`tenant_audit_log 900`, which is not reported at all**. S12's business-aware foreign keys would trip on them. Fix: build this check from `information_schema.columns WHERE column_name = 'tenant_id'`.
- **Not checked, and S12 needs them** (all 0 today in ims_db, by my read-only probe):
  - `sale_items` to `products`, `po_lines` to `purchase_orders`, `grn_lines` to `goods_receipts`
  - `stock_by_location` to `locations` and `products`; `sale_cost_lots` to `cost_lots`
  - movements and sales to `locations`
  - rows whose business differs from their parent's (for example `sale_items.tenant_id <> sales.tenant_id`)
  - per-location stock against the per-location ledger
  Add them, so that "Clean" really means S12 can run.
- **Mislabelled.** "order lines whose order is missing" selects `ol.id` first, so the "by business" breakdown would print line ids as business ids (`data_health.php:125`). Select `ol.tenant_id` first. "rows of a business that no longer exists" adds up groups, not rows (`x.n` is ignored in the total).
- **Read-only: confirmed.** `SET SESSION TRANSACTION READ ONLY` followed by `beginTransaction` refuses both `UPDATE` and `CREATE TEMPORARY TABLE` (`1792 Cannot execute statement in a READ ONLY transaction`). The tool ends with a rollback. On ims_db it runs in 0.35 s and finds the same 82 rows the log reports.

### 6. The class map generator can miss classes, and `--check` cannot notice

- **What.** The regex `^(?:final\s+|abstract\s+)?(?:class|interface|trait)\s+(\w+)` (`build_classmap.php:72`) was tested against edge cases:
  - **missed:** `#[X] class D` (attribute on the same line), `final readonly class E`, `readonly class F`, `enum G`, a class declared inside a block (`if (...) { class M {} }`)
  - **false hit:** a column-0 line inside a string, `"\nclass L in a string\n"`, maps `L`
  - **wrong key:** a namespaced class is mapped by its short name
  - **found correctly:** an attribute on the line before, two classes in one file, docblock text, CRLF line endings.
  `--check` uses the same regex, so a missed class still shows as "up to date". The page then fails at run time with "Class not found".
- **Today: complete.** After loading every Helpers and Models file, 60 classes are declared under `src/`. 55 are in the map, and the other 5 (`Logger`, `Auth`, `CSRF`, `Flash`, `Sanitize`) are eager in `helpers.php`. No map entry points to an undeclared class.
- **Fix.** Use `token_get_all`. Take the `T_STRING` after `T_CLASS`, `T_INTERFACE`, `T_TRAIT` or `T_ENUM`, skip `::class` and `new class`, and prefix the current `T_NAMESPACE`. In the gate, also load every mapped file and compare with `get_declared_classes()`, as I did.

### 7. Paths that do not exist, including missing images and the favicon, now run PHP

- **What.** The new rule sends every missing file, under any folder, to `app.php` (`public/.htaccess:6-8`). `uploads/.htaccess` has no rewrite rules, so the parent's rules apply there too. No view declares a favicon (grep for `rel="icon"` finds none), so browsers ask for `/favicon.ico` on page loads.
- **Evidence** (dev site, GET only): `/favicon.ico`, `/assets/js/nope.js`, `/uploads/nope.png`, `/api/nope`, `/payments/nope.php`, `/sso/nope`, `/superadmin/nope`, `/webhooks/nope` and `/nope?x=1` all return `404 text/plain` from the kernel. They take about 44 to 48 ms, against 23 to 37 ms for a real CSS file. They send **no** `Set-Cookie`: the router fails to match before any session starts (`Kernel.php:45-46`), and they touch no database. A missing asset is therefore a PHP worker plus the config, core and helpers load, but no session and no query.
- **Impact.** Low. Each page view costs one more PHP worker, and bots scanning for paths now use PHP instead of Apache.
- **Fix.** Before the kernel rule, add `RewriteRule \.(ico|png|jpe?g|gif|svg|webp|css|js|map|woff2?|ttf)$ - [R=404,L]` (it is reached only when the file is missing), and add a real favicon.

### 8. Smaller differences from `Auth::require` on routed pages

- **Rejected user keeps a signed-in session.** When a session holds an unverified or inactive user, `identify` returns null. The kernel then redirects to login without destroying the session (test B: `session user_id after: 40`). `Auth::require` logs out and redirects to `login.php?error=unverified` (`helpers.php:74-77`). Because `login.php:4` sends any `Auth::check()` session to `index.php`, an inactive user bounces from a routed page back into the old pages, which never check `is_active` (that is an old gap, F-class). Fix: return the row from `identify` and put the refusal in `revalidate()`. The kernel then destroys the session (`Kernel.php:60-63`), as `Auth::require` does.
- **2FA gate on public routes.** It also fires on public routes (test F2: `/_t/pub` gives 302 to security.php). Old public pages never call `Auth::require`. Fix: in `gate()`, return null when `$route->auth === 'public'`. The old flash "Your business requires two-factor sign-in" is also missing.
- **Return path not used after login.** The kernel saves `return_to`. Old login reads `login_next`. Map one to the other in Wave A Identity.
- **Base path is case-sensitive.** `/bizlq-mini/ims/public/_kernel/ping` keeps the full path when `BASE_URL` has `/BIZLQ-mini/...` (scratch `bp.php`). Windows Apache serves both spellings, so the lower-case one gets a kernel 404. This is in the core (`Request.php:40`). Compare case-insensitively, or note it as a known limit.

### 9. Context does five more queries than it needs

- **What.** `ImsApp::context` already loads the business row (`SELECT * FROM tenants`), then calls `Plan::hasAccess()` and `Plan::inTrial()`, which read the plan 5 more times.
- **Evidence.** An empty signed-in route uses 9 queries, and the Plan calls alone use 5. `Plan::accessOf($business)` gives the same answer from the row already loaded: trial gives `trial`, and the logic matches `isPro` and `inTrial` line for line (`Plan.php:24,61,78-79`).
- **Fix.** `$access = \Plan::accessOf($business);`. The 2FA gate can also read `require_2fa` from `$ctx->business` and `totp_enabled` from the user row (add it to the `identify` SELECT), which saves one more query. Both are exact.

### 10. Phase 2 exit is not shown yet

- **Browser sweep.** The plan's exit needs it "unchanged". The log's evidence table has no browser sweep.
- **Orphan report.** It needs owner decisions, as the log says. Add the 900 `tenant_audit_log` rows of deleted businesses (finding 5) to the decision list. Also decide whether audit rows should outlive their business, which matters for S12.
- **Deploy note for RV-18.** On a server whose MySQL zone is not Lagos, `DATETIME` rows written with `NOW()` before the deploy are in the server's zone. Short-lived tokens written just before the deploy (`password_resets`, `email_verifications`, `sso_codes`, `rate_limits`) can expire early or late by the zone gap, once. `TIMESTAMP` columns (63 of them) are converted automatically. Before deploying, check `@@system_time_zone` on production.

## The two stated deviations

- **Tier and Plan stay uncached on old pages: agree.** A static cache would change old behaviour wherever code changes the tier or plan and reads it back in the same request. Old pages are being replaced anyway. Routed pages read from the Context, which is built once. But the Context should use `Plan::accessOf($business)` (finding 9). Otherwise the deviation keeps routed pages doing the uncached reads too.
- **Old-key mapping moves to Wave A: agree.** `Abilities` uses `Permission::keys()` as they are (`ImsApp.php:373`), and the catalogue has not changed, so there is nothing to map yet. The other bridge item in the same paragraph of the plan, the reset of static caches on a new Context (3.10), is *not* a stated deviation, and it is missing (finding 2).

## Confirmed correct

- **Baseline.** `IMS_TEST_DB=ims_p2logic_test php database/tests/run_all.php` gives `Checks: 1542 of 1542 pass`, `architecture ok 12/12`, and "Dev database untouched".
- **Old pages load the same code.**
  - Helpers and Models have no top-level code except `use` lines and the core `require_once` in `IntegrationStores.php`. My column-0 scan found nothing else, so lazy loading skips no side effects.
  - There are no function definitions outside `helpers.php`.
  - Every `class_exists('X')` in `src/` and `public/` uses the default autoload, and every class it names is in the map.
  - No file requires `src/Helpers/Database.php`. The only source-reading test was OPS-04, which is rewritten.
  - No class is declared under `public/`, `database/` (except `Bulk` in `gen_large.php`) or `src/Views` that could shadow a lazy model.
  - The deleted `Controllers` glob pointed to a folder that does not exist.
- **Database swap.** All 9 old methods keep their signatures.
  - `fetchValue` still returns `false` when there is no row (`fetchColumn`).
  - `fetchOne` returns `null`; `lastInsertId` and the PDO options are the same.
  - `rollback` no longer opens a connection just to roll back, which is harmless.
  - `commit` also runs `afterCommit` callbacks, but no old code registers any.
  - The core `Logger` writes the same line format to the same `LOG_PATH/app.log`.
  - A failed connection on the web still gives 503 with the same text.
- **Time zone.** `+01:00` is set by `MYSQL_ATTR_INIT_COMMAND` on the single connection. Africa/Lagos has no daylight saving.
  - The mixed comparisons are now consistent on any server. For example, `RateLimiter` writes `NOW()` and compares with PHP `strtotime(...) < time() - window` (`RateLimiter.php:24-27,45`), so on a UTC server the limiter used to see every window as expired. The same applies to `locked_until`, `plan_expires_at` and `trial_ends_at`, which are compared in PHP.
  - Comparisons done entirely in SQL (`sso_codes`, `password_resets`, `email_verifications`, `jobs.run_after`) were already consistent and stay so.
  - No code uses `UNIX_TIMESTAMP`, `FROM_UNIXTIME` or `CONVERT_TZ`.
  - The new OPS-04 fails if the pin is removed, because `@@session.time_zone` would read `SYSTEM`.
- **Front controller.**
  - Real files and folders are never rewritten: `login.php` 200, `/assets/` 403 as before, `/app.php` direct is a kernel 404.
  - `PATH_INFO` URLs still reach their file (`/login.php/extra` 200), so `api/v1.php` is safe.
  - `/o/<slug>` is matched first with `[L]`. The frozen files under `api/internal/v1/`, `sso/`, `webhooks/` and `payments/` are real files and are served directly.
  - Query strings are kept (`QSA`).
  - A kernel 404 sends exactly one CSP header and no cookie.
  - The test router (`_router.php`) behaves like Apache.
- **Shared session state.** The old pages and the kernel use the same values: cookie name `IMS_SESSION`, path `/`, `httponly`, `Lax`; idle key `last_activity`; CSRF key and field `csrf_token`; flash key `flash` (`helpers.php:38-57,245-290`; core `Session.php`, `Csrf.php`, `Flash.php`). The kernel refreshes `last_activity` only for a signed-in user, as `Auth::start` does. Test K: an anonymous public request leaves the session empty.
- **Tenant::id.** With no Context, or a Context without a business (anonymous, signed routes, CLI jobs), it falls back to the session exactly as before. Within one web request the Context business always equals the session business, because `identify` requires `users.tenant_id = session tenant_id` (test D). The only wrong-business path is the in-process leak in finding 2.
- **Class map.** It is complete today (60 declared classes: 55 mapped, 5 eager). Duplicate class names throw an error. `--check` compares the sorted maps with `===` and exits 1 when they differ.
