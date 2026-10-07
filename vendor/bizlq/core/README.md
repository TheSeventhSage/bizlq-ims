# bizlq/core

Shared code for the BIZLQ apps (IMS, Customers, and later the rest): money in kobo, Nigerian phone
normalisation, signed server-to-server requests, the golden contract files, test vectors and the design
preset. Defined in `docs/CRM-INTEGRATION-PLAN.md` Sec. 8 in the IMS repository.

PHP 8.1+, no Composer, no dependencies beyond `curl` and `mbstring`. Safe on shared hosting.

## What is in it

| Path | What |
|---|---|
| `src/Money.php` | Integer-kobo arithmetic: parse, format, `mulQty`, `pct`, `ratio`, `perUnit`, `split`, `average`. Every product of money and a decimal rounds once, half away from zero. |
| `src/Phone.php` | `Phone::normalize()` and the display helpers. One function, one set of vectors. |
| `src/Integration.php`, `NonceStore.php`, `SignedClient.php` | The request-signing scheme (version, key id, nonce, body hash), verification, and the one outbound client with hard timeouts. |
| `src/CircuitBreaker.php`, `CircuitStore.php` | Stops an app waiting on a peer that keeps failing. |
| `src/Schema.php` | A small JSON-Schema subset used to validate against the golden files. |
| `contracts/v1/*.json` | The executable definition of every payload (schema plus a golden example). |
| `vectors/*.json` | Test vectors every app must reproduce: phone, money, signatures. |
| `design/tailwind.preset.js` | Semantic colour tokens, fonts and shadows. |
| `tests/core_scenarios.php` | The core gate. Every app runs it from its vendored copy. |
| `bin/update-core.php` | Vendors this package into an app and writes `core.lock`. |
| `bin/check-lock.php` | Fails if two apps run different core majors. |

## Using it in an app

```
php bin/update-core.php ../ims        # copies into ../ims/vendor/bizlq/core and writes ../ims/core.lock
```

```php
require __DIR__ . '/vendor/bizlq/core/autoload.php';
use Bizlq\Core\{Money, Phone, Integration};
```

An app that already has global classes with these names keeps them with a one-file alias shim
(`class_alias(Bizlq\Core\Money::class, 'Money')`); see the IMS `src/Helpers/core_aliases.php`.

Run the gate from the app: `php vendor/bizlq/core/tests/core_scenarios.php`.

## Versioning

Semantic versions as git tags (`v1.0.0`). Within a major, changes are additive. A breaking change is a new
major and apps move on their own schedule; `bin/check-lock.php ims/core.lock crm/core.lock` fails the build
if two apps are on different majors. Bump `VERSION`, tag, then run `update-core.php` in each app and commit
the vendored copy and `core.lock` there.

## What each app still provides

- A `NonceStore` on its own database (unique key on `(client, nonce)`, purged after ten minutes).
- A `CircuitStore` (a tiny key/value table).
- Its own CSS build: `presets: [require('./vendor/bizlq/core/design/tailwind.preset.js')]`.

## Not here yet (planned, later steps)

`Csrf`, `Sanitize`, session hardening, `Logger`, `RateLimiter` and the shared view components, the
migration runner and the backup script move in as the apps are brought onto the core (the CRM already
keeps its copies in `src/Core/` so they can be moved without changes).
