# Moving an app onto bizlq/core

For an app that keeps its own `src/Core/` of generic classes (the Customers app). The classes in `src/Core/` were
written to move across unchanged; this is what actually changes.

## 1. Vendor the package

```
cd ../core && php bin/update-core.php ../crm
```

That creates `crm/vendor/bizlq/core/` and `crm/core.lock`. Commit both.

## 2. Load it in `src/bootstrap.php`

Replace the requires of `src/Core/*.php` with:

```php
require_once __DIR__ . '/../vendor/bizlq/core/autoload.php';
require_once __DIR__ . '/../vendor/bizlq/core/compat/globals.php';   // Money, Phone, CSRF, Flash, ... as global names
require_once __DIR__ . '/../vendor/bizlq/core/functions.php';        // e(), redirect(), naira(), paginate(), url_with()
require_once __DIR__ . '/../vendor/bizlq/core/views/components.php'; // ui_* components
```

Every class the CRM calls by its short name (`Money`, `Phone`, `CSRF`, `Flash`, `Sanitize`, `Logger`, `Database`,
`Http`, `HttpClient`, `Time`, `Uuid`) keeps working through the aliases, with the same method names and behaviour.
Config constants are unchanged (`DB_*`, `LOG_PATH`, `BASE_URL`, `APP_ENV`, `ITEMS_PER_PAGE`).

## 3. Delete the copies

Delete `src/Core/{Csrf,Database,Flash,Http,HttpClient,Logger,Money,Phone,Sanitize,Time,Uuid,functions}.php` and
`src/Core/Views/components.php`, and the CRM's own `src/Core/Integration.php` (see 4). Nothing app specific should be
left in `src/Core/`.

`Http::securityHeaders()` takes an optional policy; with none it sends the same strict CSP the CRM used.

## 4. Replace the signing code (this one is a change, not a move)

The CRM's `Integration` implements the **draft** scheme (`timestamp.method.path.body`). The approved scheme is the
core's `Bizlq\Core\Integration`:

| Draft (CRM today) | Approved (core) |
|---|---|
| Headers: Client, Timestamp, Signature | Client, **Key**, Timestamp, **Nonce**, Signature |
| `Integration::sign($secret, $ts, $method, $path, $body)` | `Integration::sign($secret, $ts, $nonce, $method, $path, $body)` (body is hashed, version tag `v1`) |
| `Integration::headers($secret, $client, ...)` | `Integration::headers($keyId, $secret, $client, ...)` |
| `Integration::verify($secret, $headers, ..., $knownClients)` returning `stale` etc. | `Integration::verify($keys, $headers, ..., $knownClients, $nonceStore)` returning `stale_timestamp`, `unknown_key`, `replayed`, ... |

- Config: `INTEGRATION_SECRET` becomes a list of `{key id: secret}` (several during a rotation) plus the active key id.
- Implement `Bizlq\Core\NonceStore` on the CRM database (table `integration_nonces`, unique on `(client, nonce)`,
  purged after ten minutes) and pass it to `verify()`.
- Outbound calls use `SignedClient`. Its `post()` and `get()` never throw.
- `DraftRequestVerifier` is the only CRM class that touches the draft scheme; swap it for a verifier built on the core.
- Reproduce `vectors/signing.json` in the CRM suite (the core gate already does, from the vendored copy).

## 5. Verify

- `php vendor/bizlq/core/tests/core_scenarios.php` is green (80 checks).
- The CRM's own `database/tests/core_scenarios.php` Phone and Money checks still pass; the vectors now live in
  `vendor/bizlq/core/vectors/*.json` and can replace the inline copies.
- `php ../core/bin/check-lock.php ../ims/core.lock core.lock` prints `OK`.
- Run the CRM's full suite and the headless smoke test.
