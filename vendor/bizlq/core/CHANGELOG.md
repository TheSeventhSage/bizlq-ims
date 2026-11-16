# Changelog

## 2.2.0 - 2026-11-16

### Added

- `ui/`: browser files shared by every app, published to `public/assets/core/` by `bin/update-core.php` (`--ui-only` publishes just these).
  - `bizz.js` and `bizlq-ui.css`: the bizz toast. It enters top right as a circle with the icon, slides open to show the text, and folds into a line as it fades. `bizz(message, type)` or `bizz.success(...)`; `[data-bizz]` elements are shown on load.
  - `busy.js`: loading states. A submitted form's button shows a spinner and a second submit is blocked; `busy(button, promise)` for fetch actions; `a[data-busy]` for links.
- `ui_bizz($flash)` renders a flash message for the toast.

### Fixed

- `Sanitize::date()` returns null for a non-string (an array query value no longer raises a warning).

## 2.1.0 - 2026-10-19

### Added (additive contract changes, contract version 1 unchanged)

- `changes.response` and `changes.resync` answers may carry `epoch`, the feed's generation id. A new epoch means the feed was reset and the Customers app must resync (CRM-006).
- `ack.request` links and failures may carry `tenant_id`. The IMS refuses a link whose business does not own the row (CRM-007).
- `customer.upserted` may carry `phone: null` with `erased: true`: the customer's personal data was erased under the NDPA, and the Customers app must erase its copy (CRM-002).

## 2.0.2 - 2026-10-13

### Changed

- A route segment named `{id}` or `{..._id}` matches digits only, so `/products/4abc/edit` is a 404 instead of opening product 4. Other segments still match any text.

## 2.0.1 - 2026-10-13

### Fixed

- `Money::split` no longer overflows on large amounts (a N100M line with a N10M order discount threw a TypeError). Each share is computed exactly without forming `total x weight`. A negative total or weight is refused with `InvalidArgumentException`.

## 2.0.0 - 2026-10-12

### Breaking

- **`Database` sets the session time zone to `+01:00` on every connection** (override with a `DB_TIME_ZONE` constant). Nigeria has no daylight saving, so SQL `NOW()` and `CURDATE()` now agree with PHP's Africa/Lagos clock on any server. `TIMESTAMP` columns now display in Lagos time.
- **`Phone::normalize` has new rules.** A trunk 0 kept after +234 is accepted (`+234 0803 123 4567` and `23408031234567` become `+2348031234567`; CRM-011). Only allocated mobile ranges are valid: after the leading 0 the next two digits must be 70, 80, 81, 90 or 91, so `0713...` is now refused (CRM-017). The vector `["+23408031234567", null]` changed to `"+2348031234567"`, and 15 vectors were added. `Phone::stillValid()` lets each app report stored numbers the new rule refuses.

### Added: the kernel (`Bizlq\Core\Kernel`)

A small front-controller kernel in plain PHP, no container. Pieces: `Kernel` (one fixed pipeline), `App` (the hooks each app fills in), `Router` and `Route` (routes as data, auth kinds public, user, ability and signed; flags; named URLs; legacy aliases answering 308), `Request` (raw URI and body kept for signatures; one trusted-proxy list drives the client IP and HTTPS), `Response` (html, text, json, redirect, streamed CSV and files, status pages; an off-origin redirect after a POST becomes a 200 refresh page), `Context` (business, user, abilities, settings, clock, access state; `Context::system()` for jobs, with no business for cross-business jobs), `Abilities` (implication map and limits), `Forbidden` and `HttpError`, `Clock` with `SystemClock` and `FixedClock`, `Session` (strict mode, idle timeout, regenerate also rotates the CSRF token, safe return path), `Settings`, `SettingsSchema`, `SettingsStore` and `DbSettingsStore`, `Events`, `RateLimiter` and `Idempotency` (database tables, names per app), `Form`, `Upload`, `View`, `Testing` (test database guard, in-process requests) and `Reset`.

### Added elsewhere

- `Database`: `afterCommit()` runs side effects after the outermost commit and drops them when their savepoint or transaction rolls back; `transaction($fn, retry: true)` retries a deadlock or lock timeout up to twice at the outermost level only; a query counter and timer (`stats()`); `inTransaction()` no longer opens a connection.
- `Csv`: formula-safe lines; numbers stay numbers; per-column formatters.
- `Csrf::verify()` also accepts the `X-CSRF-Token` header and refuses an empty token.

### Fixes from the independent logic review (before release)

- `Database`: a failed savepoint always rolls back to the savepoint. After a deadlock, which kills the whole transaction, later statements and the commit throw instead of running outside any transaction. Only deadlocks retry; a lock wait timeout surfaces at once. The query counter also counts begins, commits and failed statements.
- `Kernel`: an open transaction is rolled back before a refusal is audited or an idempotency key is released. Routes missing an ability are refused when the kernel starts. A 405 sends `Allow`. Routes flagged `closeSession` release the session lock before the handler runs.
- `Route::ability()` refuses public and signed routes. `Idempotency` replays only a redirect without an error flash. `View` keeps nested layouts and refuses an unclosed `start()`. `Session::safeReturn` refuses any control byte. `Upload` refuses images over 25 megapixels before decoding. `Form` and `SettingsSchema` refuse numbers over 15 digits. Enum settings match numbers sent as text; an unchecked box is off. `RateLimiter` windows are exact. `Csv` leaves plain numbers held as text unquoted.
- `Response::forPostOrigin` compares the full origin (scheme, host and port), so a redirect to another port or from https to http after a POST also becomes the refresh page (from the independent tester).
- `Phone`: 0700, 0800 and 0900 are refused (vanity, toll-free and premium in the NCC plan, not mobile).
- By design and documented: `Settings::set` is the low-level store call; apps audit and send events in their own service (the IMS `SettingsService` does both). Test factories stay in each app, because the schemas differ.

### Gates

`tests/kernel_scenarios.php` (111 checks, no database) and `tests/kernel_db_scenarios.php` (30 checks, needs a database whose name ends in `_test`, including a forced real deadlock). `tests/core_scenarios.php` still passes with the new phone vectors.

### Unchanged

Every 1.x class name and the `compat/globals.php` names are kept. Apps pinned to 1.1.1 by `core.lock` are untouched until they re-vendor.

## 1.1.1 - 2026-10-07

Fix: `bin/update-core.php` did not copy `functions.php`, `compat/`, `views/` or `CHANGELOG.md`, so a vendored app could not load what `docs/ADOPTING.md` tells it to. They are copied now, and the core gate checks that those files are present in the vendored tree.

## 1.1.0 - 2026-10-07

Added the generic classes the Customers app had been keeping in its own `src/Core/`, so it can drop them and use this
package: `Database`, `Csrf`, `Flash`, `Sanitize`, `Http`, `HttpClient`, `Logger`, `Time`, `Uuid`, plus `functions.php`,
`views/components.php` and `compat/globals.php`. Behaviour is the CRM's, unchanged; `Http::securityHeaders()` now takes
an optional CSP and `Logger` falls back to a temp folder when `LOG_PATH` is not defined. `SignedClient` now uses
`HttpClient`. The core gate grew from 50 to 80 checks (Sanitize, Time, Uuid, Csrf, Flash, Http, Logger, and a real
signed round trip against a stub server including replay and timeout). Added `docs/ADOPTING.md`.

## 1.0.0 - 2026-10-07

`Money`, `Phone`, the approved request-signing scheme (`Integration`, `NonceStore`, `SignedClient`), `CircuitBreaker`,
`Schema`, the golden contracts in `contracts/v1/`, vectors, the design preset, `bin/update-core.php` and
`bin/check-lock.php`.
