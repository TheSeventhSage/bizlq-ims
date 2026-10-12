# Phase 1 logic review: core 2.0 kernel

Reviewer: logic reviewer (independent). Date: 2026-10-12.
Code: core `9e7e720` (diff from `34c41a0`), IMS `fd621cd`. Run in my own worktrees (`_review/p1-logic-core`, `_review/p1-logic-ims`) on `core_p1logic_test` and `ims_p1logic_test` only. PHP 8.2, MariaDB 10.4.32 (`innodb_lock_wait_timeout` 50, `innodb_rollback_on_timeout` 0, REPEATABLE-READ).

Baseline: `kernel_scenarios.php` 97/97, `kernel_db_scenarios.php` 25/25, `core_scenarios.php` 81/81, all green in my worktree. My own probe scripts are listed per finding.

**Verdict: SOUND WITH FIXES.** The pipeline order, guard, CSRF, signed routes, idempotency race and after-commit queue are right. Two transaction paths lose or half-commit data, the kernel does not roll back before it audits, and one 420 KB upload kills the request. All fixes are small.

---

## Findings, most severe first

### 1. A failed savepoint can commit half its work, or silently lose the outer work

**What.** `Database::savepoint()` skips `ROLLBACK TO SAVEPOINT` for any retryable error (`src/Database.php:165`). The comment says "after a deadlock InnoDB already rolled everything back". That holds for 1213 only.
- **1205 (lock wait timeout):** with `innodb_rollback_on_timeout = 0` (the default, confirmed above) only the one statement is undone. The transaction stays open and the savepoint's earlier writes stay in it.
- **1213 (deadlock):** the server ends the whole transaction, but PDO still says `inTransaction() = true`. Later statements run in autocommit, and the outer `commit()` "succeeds".

**Evidence.** Probe `b3.php` and `b4.php`. The outer unit catches the inner failure, which is the pattern the savepoint exists for:
- 1205: inner wrote id2=20, then timed out on id5. Output: `inner failed with 1205`, `still in tx true`, rows after outer commit `[10,20,0,0,0]`. The inner unit's id2=20 was committed.
- 1213 with my process as the victim: `{"code":1213,"pdoInTx":true,"serverTrx":0,"outerCommit":"ok"}`, rows `[2,2,0,4,0]`. The outer write id3=100 is gone, the write made after the catch (id4=4) was autocommitted, and the outer commit reported success.

**Impact.** Any caller that catches an inner failure (backfill dry runs, "try this optional step" code) can commit partial stock or money work, or lose the outer work while being told it committed. The retry at the outermost level is fine only if nothing in between swallows the exception.

**Fix.**
1. In `savepoint()`, always try `ROLLBACK TO SAVEPOINT` (it is already wrapped in a try/catch, so a missing savepoint after a deadlock is harmless). Drop the `!self::isRetryable($e)` condition.
2. On 1213, set a static `$doomed` flag. In `transaction()`, before the outer commit, if `$doomed` is set, roll back and rethrow the original deadlock (and retry if opt-in). Reset the flag in `beginTransaction()` and `rollback()`.
3. Add both probes as gate checks.

### 2. The kernel audits and releases idempotency keys before it rolls back

**What.** In `Kernel::handle()` the `Forbidden` and `HttpError` catches never roll back (`src/Kernel/Kernel.php:110-114`). The `Throwable` catch rolls back only after the inner catch has already run `idempotency->release()` (`Kernel.php:104-106` then `117`).

**Evidence.** Probe `b5.php`, handler using the legacy `Database::beginTransaction()` (still everywhere in IMS during the bridge):
- Forbidden inside the open transaction: status 403, `in tx after response true`, audit rows after the request ends `0`. The audit row was written inside the open transaction and died with it.
- Same key resubmitted: `[409,"That request is still being processed..."]`. The release was rolled back too.
- RuntimeException inside the open transaction: 500, then idempotency row `{"status":null,"location":null}` left behind, resubmit gives 409 forever.

**Impact.** Plan 3.5 says every denial writes an audit row (F-047). Inside a legacy transaction it is silently lost. A crashed form submit leaves its key stuck at 409 until the user reloads the form.

**Fix.** At the top of all three catches, and before the idempotency release, call `if (Database::inTransaction()) Database::rollback();`. Move the release after that rollback (one helper, called from each catch). A gate check: a Forbidden inside `beginTransaction()` still leaves one audit row.

### 3. A small image file exhausts memory and kills the request

**What.** `Upload::image()` checks file size but not pixel dimensions before `imagecreatefromstring()` (`src/Kernel/Upload.php:17-33`).

**Evidence.** Probe `b2a.php`/`b2b.php`: a 12000x12000 truecolor PNG is 420,604 bytes, well under the 2 MB cap. Upload result: `Fatal error: Allowed memory size of 536870912 bytes exhausted ... Upload.php on line 33`. A fatal error is not a `Throwable`, so the kernel cannot catch it: no response, no idempotency release.

**Impact.** Any user who may upload a product image or receipt can crash the request on demand. It also leaves the key stuck (finding 2).

**Fix.** After `getimagesize()`, refuse when `$info[0] * $info[1] > 25_000_000` (or `> $maxSide * $maxSide * 16`), with the message "The image is too large". Related, not tested here: GD drops the EXIF orientation tag, so phone photos come out rotated after re-encoding. Read `exif_read_data()` for JPEG and `imagerotate()` before saving.

### 4. Idempotency stores any redirect as success, including a "try again" redirect

**What.** `Idempotency::finish()` keeps every 3xx as the replay result (`src/Kernel/Idempotency.php:47`). The usual post/redirect/get pattern redirects back to the form with an error flash when validation fails.

**Evidence.** Probe `b5.php`: first submit `[303,[["error","Amount is required"]]]`; second submit with the same key (a double click) `[303,[["warning","That was already saved; it was not saved twice."]]]`.

**Impact.** The user is told a sale or payment was saved when nothing was saved. On a till this leads to a lost sale or a manual re-entry with doubt.

**Fix.** Store the replay only when the handler marks success. For example a `Response::saved()` flag (or `->withFlash('success', ...)` present) checked in `finish()`; otherwise release. Add a gate check for the failure redirect.

### 5. Nested layouts drop the inner layout

**What.** `View::render()` uses `$this->sections['content'] ??= $content` (`src/Kernel/View.php:25`). Once set, `content` is never replaced, so an outer layout receives the page, not the inner layout's output.

**Evidence.** Probe `b1.php`: page -> `layouts/inner` (prints `<nav>NAV</nav>` plus content) -> `layouts/outer`. Output: `"<html>PAGE</html>"`. The nav is gone.

**Impact.** The plan's AppShell over a base document (3.9) cannot be built as nested layouts; the first module to try will lose its shell.

**Fix.** Track whether the template itself defined `content` with `start('content')`. If not, set `$this->sections['content'] = $content` on every loop. Also reset `$this->sections` and `$this->open` at the start of `render()` (see finding 14).

### 6. A long amount crashes the form with a 500

**What.** The money rule accepts any digit run (`src/Kernel/Form.php:82`), then `Money::parse()` overflows and returns a float under `strict_types`.

**Evidence.** Probe `b1.php`: `money "99999999999999999999" => THROW TypeError: Money::parse(): Return value must be of type int, float returned`. `"92233720368547758"` is accepted as `9223372036854775800` kobo.

**Impact.** A typo in any amount field gives a 500 instead of "not a valid amount". Absurd amounts pass and later overflow sums.

**Fix.** Limit the whole part in the regex to 13 digits (`\d{1,13}` and the grouped form to at most 13 digits), so the kobo value always fits. Same cap for the `int` rule (`Form.php:74`, `"99999999999999999999"` saturates to `PHP_INT_MAX`) and for `SettingsSchema` int and money (`SettingsSchema.php:48`, same saturation).

### 7. `Session::safeReturn()` lets a tab through

**What.** It refuses `\`, CR and LF but not tab (`src/Kernel/Session.php:79`). Browsers remove every tab, CR and LF from a URL before parsing it (WHATWG URL standard), so `/\t/evil.com` becomes `//evil.com`.

**Evidence.** Probe `b1.php`: `safeReturn "/\t/evil.com" => "/\t/evil.com"` (accepted). Also accepted: NUL, VT, FF.

**Impact.** Today the kernel only stores `rawUri`, where a tab arrives encoded as `%09`, so the kernel path is safe. But `safeReturn` is public API, and any app that passes a decoded `?return=` value gets an open redirect after login.

**Fix.** Refuse any control character: `preg_match('/[\x00-\x1F\x7F\\\\]/', $path)` plus the existing `//` check, applied after stripping nothing. Add `"/\t/evil.com"` to the gate.

### 8. Phone: 0700 and 0800 are not mobile ranges

**What.** The rule `^(70|80|81|90|91)[0-9]{8}$` (`src/Phone.php:35`) accepts `0700...` and `0800...`.

**Evidence.** Probe `b1.php`: `0700 123 4567 => +2347001234567`, `0800 123 4567 => +2348001234567`, `0900 123 4567 => +2349001234567`. Requested cases all behave: 0702, 0704, 0709, 0819, 0911, 0915, 0919 accepted; 0711, 0721, 0821, 0921 refused; `+234(0)803...`, `234 0803...`, `+234-0-803-...` give `+2348031234567`; 14-digit `23480312345678` (no trunk 0) refused.

**What I relied on.** The NCC numbering notification to the ITU and the Wikipedia summary of it list 700 as vanity/special numbers and 800 as toll-free, separate from the 70x/80x/81x/90x/91x mobile blocks ([Telephone numbers in Nigeria](https://en.wikipedia.org/wiki/Telephone_numbers_in_Nigeria), [NCC numbering standards](https://ncc.gov.ng/technology/standards/numbering)). Secondary lists found no live operator on 0818, 0819, 0901, 0910 or 0914, so accepting the whole 81x and 91x blocks is a deliberate future-proof choice, which I agree with. With number portability, prefixes say nothing about the current network.

**Impact.** Low: a corporate 0700 hotline or 0800 toll-free number can be stored as a customer's identity.

**Fix.** `^(70[1-9]|80[1-9]|81[0-9]|90[1-9]|91[0-9])[0-9]{7}$`, with vectors `["07001234567", null]`, `["08001234567", null]`, `["09001234567", null]`. Agree it with the Customers app, since the vectors are shared. Two smaller gaps, keep or decide: `00234...` (international prefix) is refused, and a no-break space (U+00A0, common in pasted numbers) is not stripped because the regex has no `/u` flag.

### 9. CSV marks negative numbers held as strings as text

**What.** `Csv::safeCell` prefixes `'` to any cell starting with `-` (`src/Csv.php:11`). PDO returns DECIMAL columns as strings, and formatters return strings.

**Evidence.** Probe `b1.php`: `"-5" => "'-5"`, `"-1,500.00" => "\"'-1,500.00\""`. Ints and floats are left alone (`-5 => -5`).

**Impact.** Refunds, negative balances and stock adjustments show a literal apostrophe in Excel and do not sum.

**Fix.** Leave a cell alone when it matches `/^-?\d+(\.\d+)?$/` (or the formatted `^-?[\d,]+(\.\d+)?$`); prefix everything else as now. Tab, CR, `=`, `+`, `@` stay covered; fullwidth `＝`/`＋` are not evaluated by Excel, so no change needed there.

### 10. Retrying a lock wait timeout can hold a request for minutes

**What.** 1205 is in `RETRY_CODES` (`Database.php:13`) with `MAX_RETRIES = 2`.

**Evidence.** Probe `b3.php` with the session timeout set to 1 s: `tries 3`, `seconds 6`, final error 1205, nothing left behind (row1 = 0). At the server default of 50 s, one request can wait about 150 s.

**Impact.** A till hangs for minutes behind a long lock instead of failing fast. On Linux, `max_execution_time` does not count that wait.

**Fix.** Add `innodb_lock_wait_timeout = 5` (or a `DB_LOCK_WAIT` constant) to the init command next to the time zone, or retry 1205 at most once. The plan says "deadlock or lock timeout retries", so the choice is the owner's; the bound is not optional.

### 11. RateLimiter: window is one second long, and parallel hits under-admit

**What.** `window_start < now - INTERVAL s SECOND` (`src/Kernel/RateLimiter.php:23-24`) keeps the window open at exactly `start + s`. The count is read in a second query, so parallel hits read each other's increments.

**Evidence.** Probe `b5.php`, max 3 per 60 s: `[true,true,true,false,"at+60:false:5","at+61:true:1:..."]`. Window is 61 s. Probe `race_worker.php`, 4 processes x 50 hits, budget 40: allowed 20+13+5+0 = 38, attempts 200.

**Impact.** Low. It never over-admits; it can refuse 1 or 2 legitimate hits at a burst.

**Fix.** Use `<=`. Return the post-update count atomically: `attempts = LAST_INSERT_ID(IF(..., 1, attempts + 1))` then `SELECT LAST_INSERT_ID()` (or `lastInsertId()`), which also saves one query.

### 12. Settings validation edges

**Evidence.** Probe `b1.php`:
- `int "99999999999999999999" => [true, 9223372036854775807]` (finding 6).
- `enum` with allowed `[7,14,30]`: `"7"` refused. Every HTML form posts strings, so an integer enum can never be saved from the settings page.
- `bool null => refused`. An unchecked checkbox sends nothing, so the page must remember to map it.
- `bool "On"`, `"TRUE"`, `"yes"` refused (strict; acceptable).
- Stored-but-invalid falls back to the default: confirmed (`-3 -> 0`, `"maybe" -> false`, `9 -> 7`, `["cash","card"] -> []`).

**Fix.** For enum, compare `(string)` forms and return the allowed value with its declared type. Treat `null` as `false` for bool. Cap int as in finding 6.

### 13. Route declaration footguns

**Evidence.** Probe `b5.php`:
- An `ability` route with no ability declared returns 500 at request time (`Kernel.php:81`), not at boot.
- `->ability('a')` on a `signed` route silently turns it into a session route (`Route.php:32`): result `[302, "ability"]`, a redirect to login for a server-to-server call.
- 405 has no `Allow` header (`[405,"no Allow header"]`), which HTTP requires.

**Fix.** Validate the route table once in `Kernel::__construct` (ability present for `ability` routes). Make `Route::ability()` throw on a `signed` route. Collect matching methods in `Router::match` and add `Allow` on 405.

### 14. View state after a template error

**Evidence.** Probe `b1.php`: a template that calls `start()` and forgets `stop()` printed `A` straight to output and left one extra output buffer (`ob level after nostop 1`). After an exception the `open` stack still holds the unclosed section.

**Fix.** In `capture()`, after the template, if `ob_get_level() > $level + 1`, clean the extra buffers and throw `LogicException('start() without stop()')`. Reset `sections`, `open` and `layout` at the start of `render()`.

### 15. gen_large: data is right, but its own checks prove little, and parts of the plan are missing

**Evidence.** Run: `--products=300 --sales=2000 --noise=1` on `ims_p1logic_test`: `stock drift 0, last balance mismatch 0, ledger revenue minus lines 0`, exit 0, 12 s. My independent SQL on the same data, all 0: balance chain by id and by (created_at, id) broken rows, movements out of time order, `sales.revenue` vs lines, `sales.tax_total` vs lines, line tax vs `FLOOR((net*bp+5000)/10000)` (half-up), ledger COGS vs lines minus return lines, `returns.refund_net` vs return lines, negative balances.

**Gaps.**
- The three built-in checks compare numbers written from the same PHP variables, so they catch only lost inserts. They do not check the full balance chain or the header-vs-lines totals. Add the SQL above to the script.
- Plan Phase 1 item 3 says "returns, transfers". There are no transfers, no `locations` or `stock_by_location` rows, and every movement has `location_id NULL`, against ground rule 1 ("every movement carries its location, Main included").
- Tenants are `operating_mode = 'daily'` but `business_days` is empty. No customers, credit sales, discounts, voids or non-cash payments.
- Query budgets measured on this data from Wave B will miss the Day, Locations and AR queries.
- A return is posted at sale time + 1 minute. A later sale of the same product inside that minute would break the time-ordered chain. At the planned scale this is very unlikely, and the run above had 0 such rows; ordering by time and then assigning ids would remove the case.

### 16. Departures from the plan (not from the 14 agreed points)

All 14 points agreed with the Customers app are present: opt-in retry (`transaction($fn, true)`), signed verifier hook (`App::signed`), revalidate returning a Response, safe return path, CSRF rotation on regenerate, POST-to-other-origin page, null-business system context, legacy aliases with 308, CSV BOM and per-column formatters, trusted proxies. Gaps against REVAMP-PLAN:
- 3.6: "Settings validates on save, writes an audit row with the before and after values". `Settings::set()` (`Settings.php:31-40`) writes no audit row and dispatches no `SettingChanged`. Either add an optional audit callback or move the sentence to the app's Settings module.
- 3.1: "Session closed early on read-only routes" is not built; the session stays locked until `finish()`. Add a `readOnlySession` flag (or close on GET by default) after `context()`.
- 3.2 `Testing`: no business and user factories, no HTTP kernel, no stubs. Not listed under "Deferred" in REVAMP-LOG.
- 3.2 `Database` "counts queries and times them": only `query()` is counted. Begin, savepoint, commit and failed queries are not (`b3.php`: one count for begin+savepoint+select+release+commit; a failed query counts 0). Count in a `finally` and count `exec()` too, or document "statements via query() only".

### 17. Smaller notes

- `Response::forPostOrigin` (`Response.php:103-104`) ignores the port and treats `/\evil.com`, `\t//evil.com` and `javascript:` as same origin (`b1.php`). It is a usability helper, not a security control, so the only effect is a redirect the browser blocks. Compare scheme, host and port from `parse_url`, and treat any Location that does not start with a single `/` followed by a non-`/`,`\` character as off-origin.
- Idempotency rows in the busy state never expire, and nothing purges the table. A fatal error (finding 3) leaves a key at 409 for good. Reclaim a busy row older than, say, 5 minutes in `claim()`, and purge rows older than a day in a job.
- `forceHttps` builds the redirect from the client's `Host` header (`Kernel.php:43`) and uses 301 for POST. Use a configured canonical host, and 308 for unsafe methods.
- Base path matching is case-sensitive, and a path outside the base path is routed as-is (`b1.php`: `/other/items/1` stays `/other/items/1`). Harmless behind the rewrite; a 404 would be stricter.
- `Request::fromGlobals` decodes `%2F` before routing, so an encoded slash in a parameter becomes a separator (`/items/a%2Fb` -> 404). A decoded `..` or NUL reaches handlers as a parameter value (`{"id":".."}`, `{"id":"a\u0000b"}`). Safe today because no handler uses parameters as paths; worth one line in the README.
- Form `min`/`max` are order-dependent with `money`: `min:100|money` compares `(float)"1,500" = 1` and fails; `money|min:100` compares kobo. Document "money first, limits in kobo", or make the money rule convert before other rules run.

---

## Confirmed correct

- **Pipeline order** matches plan 3.1 exactly (`Kernel.php:42-100`): session, identify, revalidate (destroys the session), touch, 2FA gate, access state, feature (404), ability, CSRF, rate limit, idempotency. No path reaches the handler on an `ability` route without `authorize()`; `user` routes deliberately have no ability. `b5.php`: POST to a `user` route signed out gives 302 to `/login` with no return stored; signed in without a token gives 403. Forbidden from a service inside the handler is audited (`denied()`), checked in the core gate too.
- **Access state**: expired GET and POST give 402, read-only GET 200 and POST 403 (`b5.php`); `skipPaywall` and `readOnlyAllowed` flags are honoured (`App.php:37-38`).
- **Signed routes**: no `Session` is built, `$_SESSION` stays unset, `rawBody` reaches the handler byte for byte (`b5.php`: `{"session":false,"body":"raw{\"a\":1}"}`), CSRF is never required (`Route.php:44`), `Request` fields are readonly.
- **Router**: 405 vs 404 correct, HEAD served by GET, trailing and leading slashes tolerated, static paths case-sensitive, parameters cannot span segments (`b1.php`). Base path `/app` does not strip `/application` (`b1.php`).
- **Aliases** answer 308 to the named route with mapped query values; the target's CSRF still applies to a POST alias.
- **CSRF**: field or `X-CSRF-Token` header, `hash_equals`, empty and non-string tokens refused (`Kernel.php:133-138`, `Csrf.php:25-26`). `regenerate()` drops the token and `Csrf::token()` makes a new one (`b6.php`).
- **Session idle timeout**: kept at exactly `idleSeconds`, expired one second later, session emptied (`b6.php`).
- **Idempotency**: six parallel processes with one key: 1 `new`, 5 `busy`, the guarded row updated once (`race_worker.php`: `v = 1`, stored `303 /done`). Replay after success returns the stored 303 (`b6.php`). The key is scoped by session id and user. `HttpError` releases the key (`b5.php`: no row left).
- **after-commit queue**: three-deep savepoints with one failing branch run `["L0","L1","L2-ok","L3"]` only after the outer commit; the failed branch's callback and row are dropped (rows `[1,1,0,1,1]`). A callback that opens its own transaction works and its own callback runs after it (`["cb1","cb1-inner","cb2"]`). Legacy `beginTransaction()`/`commit()` flushes nested callbacks; `rollback()` drops them (`b3.php`).
- **Retry**: only at the outermost level; every failed attempt is fully rolled back (row1 = 0 after three 1205 attempts); after-commit entries of failed attempts are dropped; a PDOException without a driver code is not retried (`b3.php`). Retrying re-runs the closure, so non-database side effects inside it repeat; `afterCommit` is the right place for them, as the README says.
- **Time zone**: `@@session.time_zone = +01:00` on connect (`b3.php`). There is no reconnect logic, so "on reconnect" means "on every new PDO", which is right.
- **Abilities**: cycles terminate and the closure is transitive (`["a","b","c","d"]`); owners (`all`) have every ability and no limit (`b1.php`).
- **Settings**: unknown types and enums without allowed values refused at declaration; a default that fails its own rule refused; `set()` calls `authorize()` before validating or saving (`Settings.php:34`); lists are trimmed, de-duplicated and checked against allowed values.
- **Form**: `1,00,000` refused, `₦1,500.50` = 150050, `1,500.505`, `.5`, `5.`, `+5`, `1e3` refused; `2024-02-29` accepted, `2023-02-29` refused; qty allows at most 4 decimals and no sign (`b1.php`).
- **Upload**: a PHP file named `.jpg` and a GIF named `.jpg` are refused; a PNG with PHP appended is accepted and the re-encoded file has no `<?php` in it (`b1.php`). Oversize refused.
- **View**: escaping covers quotes, ampersand, null and invalid UTF-8; `..` in a template name refused; absolute names cannot leave the template folders; buffers are restored after an exception in a template (`b1.php`).
- **Csv**: `=`, `+`, `-`, `@`, tab and CR prefixed; ints and floats left as numbers; cells with commas, quotes, newlines or edge spaces quoted.
- **gen_large** data is internally consistent at small scale (finding 15 lists the evidence); it refuses non-test names through `_test_env.php`.

## Clean-up

Both worktrees removed, `core_p1logic_test` and `ims_p1logic_test` dropped. No files changed in the main checkouts except this one.
