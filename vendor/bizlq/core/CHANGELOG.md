# Changelog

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
