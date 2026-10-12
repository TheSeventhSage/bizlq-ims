# bizlq/core

Shared code for the BIZLQ apps (IMS, Customers, and later the rest). Nothing in it knows about any one app's
tables: the generic classes the apps had been copying are here once, versioned, tested and vendored into each app.
Defined in `docs/CRM-INTEGRATION-PLAN.md` Sec. 8 in the IMS repository.

PHP 8.1+, no Composer, no dependencies beyond `pdo_mysql`, `curl`, `mbstring` and `openssl`. Safe on shared hosting.

## What is in it

| Path | What |
|---|---|
| `src/Money.php` | Integer-kobo arithmetic: parse, format, `naira()`, `mulQty`, `pct`, `ratio`, `perUnit`, `split`, `average`. Every product of money and a decimal rounds once, half away from zero. |
| `src/Phone.php` | `Phone::normalize()` and the display helpers. One function, one set of vectors. |
| `src/Integration.php`, `NonceStore.php`, `SignedClient.php` | The approved request-signing scheme (version, key id, nonce, body hash), verification, and the outbound signed client. |
| `src/HttpClient.php` | cURL wrapper with hard timeouts that never throws: a failure is status 0 and an error string. |
| `src/CircuitBreaker.php`, `CircuitStore.php` | Stops an app waiting on a peer that keeps failing. |
| `src/Schema.php` | A small JSON-Schema subset used to validate against the golden files. |
| `src/Database.php` | PDO singleton with `fetchAll/One/Value`, transactions and savepoints. Reads `DB_*` constants from the app's `config.php`. |
| `src/Csrf.php`, `Flash.php`, `Sanitize.php`, `Http.php` | CSRF tokens, one-time messages, input cleaning, security headers (CSP is a parameter), hardened session cookie, JSON responses. |
| `src/Logger.php`, `Time.php`, `Uuid.php` | `LOG_PATH/app.log`; Africa/Lagos time helpers and friendly phrases; UUID v4 and deterministic v5. |
| `functions.php` | Guarded global helpers: `e()`, `redirect()`, `naira()`, `paginate()`, `url_with()`. Load explicitly. |
| `views/components.php` | The shared `ui_*` view components (already guarded with `function_exists`). Load explicitly. |
| `compat/globals.php` | Optional: registers the short global names (`Money`, `Phone`, `Csrf`, `Flash`, `Sanitize`, `Logger`, `Database`, `Http`, `HttpClient`, `Time`, `Uuid`, `Integration`) for an app written against them. A name the app already owns is skipped. |
| `contracts/v1/*.json` | The executable definition of every payload (schema plus a golden example). |
| `vectors/*.json` | Test vectors every app must reproduce: phone, money, signatures. |
| `design/tailwind.preset.js` | Semantic colour tokens, fonts and shadows. |
| `tests/core_scenarios.php` (+ `stub_peer.php`) | The core gate, 81 checks, including a real signed round trip against a stub server. Every app runs it from its vendored copy. |
| `bin/update-core.php`, `bin/check-lock.php` | Vendor into an app and write `core.lock`; fail if two apps run different majors. |

## Using it in an app

```
php bin/update-core.php ../crm        # copies into ../crm/vendor/bizlq/core and writes ../crm/core.lock
```

```php
require __DIR__ . '/vendor/bizlq/core/autoload.php';
require __DIR__ . '/vendor/bizlq/core/compat/globals.php';   // optional short names
require __DIR__ . '/vendor/bizlq/core/functions.php';        // optional helpers
use Bizlq\Core\{Money, Phone, Integration};
```

Run the gate from the app: `php vendor/bizlq/core/tests/core_scenarios.php`. Step-by-step for moving an app that
keeps its own copies onto the core: `docs/ADOPTING.md`.

## Versioning

Semantic versions as git tags (`v1.1.0`). Within a major, changes are additive. A breaking change is a new major and
apps move on their own schedule; `bin/check-lock.php ims/core.lock crm/core.lock` fails the build if two apps are on
different majors. Bump `VERSION` and `CHANGELOG.md`, tag, run `update-core.php` in each app, commit the vendored copy
and `core.lock` there. Never edit `vendor/bizlq/core` in an app: edit it here.

## What each app still provides

- Its `config.php` constants (`DB_*`, `LOG_PATH`, `BASE_URL`, `APP_ENV`, `ITEMS_PER_PAGE` as used).
- A `NonceStore` on its own database (unique key on `(client, nonce)`, purged after ten minutes) and a `CircuitStore`.
- Its own CSS build: `presets: [require('./vendor/bizlq/core/design/tailwind.preset.js')]`.

## The kernel (2.0)

`Bizlq\Core\Kernel` is the shared front controller: each app writes one `App` subclass (routes, session name,
how to find the signed-in user, how to build a `Context`, and optional hooks for revalidation, 2FA, paywall, signed
requests, rate limits, CSP, audit of refusals and error pages) and calls `(new Kernel($app))->run()` from its front
controller. Handlers take `(Request, Context)` and return a `Response`; nothing exits. See `CHANGELOG.md` 2.0.0 and
`ims/docs/REVAMP-PLAN.md` section 3 for the design, and `tests/kernel_scenarios.php` for worked examples.

**Transition:** during the revamp the IMS moves to 2.0 first and the Customers app stays on 1.1.1 until its own
adoption (plan Phase 4), so `bin/check-lock.php` reports different majors on purpose until then.

## Not here yet

The migration runner and the backup script move in when both apps adopt the kernel (plan Phase 5). Per-app
`Auth` and `Permission` helpers stay until each app has moved its pages onto the kernel.
