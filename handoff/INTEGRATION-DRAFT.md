# BIZLQ Integration Draft: IMS and CRM

Status: starting draft, not binding. 2026-10-06.

This is a first pass at how the IMS and the CRM could connect. The IMS Claude Code session is responsible for producing the real design in `docs/CRM-INTEGRATION-PLAN.md`. Use this draft as input: keep what holds up, change what doesn't, and say why. Once the plan is approved, it replaces this file as the contract both apps build against.

## 1. The shape of the system

Three separately deployed parts, each on its own subdomain, each with its own database, all on the same hosting plan.

| Part | Local URL | Database | Role |
|---|---|---|---|
| Marketing site | `http://bizlq.test` | none | Public landing page |
| IMS | `http://ims.bizlq.test` | `ims_db` | Identity provider, tenants, users, billing, stock, sales |
| CRM | `http://crm.bizlq.test` | `crm_db` | Customer records, purchase history, notes, follow-up |

The production domain is not decided yet. Every URL lives in config (`SITE_URL`, `IMS_URL`, `CRM_URL`). Nothing is hard-coded.

Ownership rules:

- The IMS owns tenants, users, roles, permissions, plans, and every sale. The CRM never writes to the IMS in v1.
- The CRM owns customer relationship data: the customer record keyed on phone number, tags, notes, and the purchase history it builds from IMS events.
- The IMS keeps its existing Enterprise `customers` table because credit sales, invoices and receivables depend on it. It links each row to the CRM through a nullable `crm_customer_id`. Nothing is migrated out of the IMS.

The CRM has no registration, no passwords, and no billing of its own. Every login goes through the IMS.

## 2. Shared conventions

- Timezone: `Africa/Lagos`. Timestamps in payloads are ISO 8601 with offset, e.g. `2026-10-06T14:05:00+01:00`.
- Money: integer kobo in every payload and in every CRM column. The IMS converts at the boundary with bcmath, never float: `bcmul((string) $amount, '100', 0)` on the DECIMAL string PDO returns.
- Tenant identity: the IMS `tenants.id` is canonical. The CRM uses the same integer as its own tenant primary key.
- User identity: the IMS `users.id` is canonical. Same rule.
- Phone numbers: stored and sent only in normalized form (section 3).
- IDs for events: UUID v4 strings.
- Encoding: UTF-8, `Content-Type: application/json`.

## 3. Phone number normalization

Both apps implement the same function, `Phone::normalize(string $raw): ?string`, and both test suites include the vectors below. It returns `+234` followed by 10 digits, or `null` if the input is not a valid Nigerian mobile number.

Rules, in order:

1. Remove spaces, hyphens, dots and brackets.
2. If it starts with `+234`, keep the 10 digits after it.
3. Else if it starts with `234` and is 13 digits long, keep the last 10.
4. Else if it starts with `0` and is 11 digits long, keep the last 10.
5. Else if it is exactly 10 digits and starts with 7, 8 or 9, keep it.
6. The 10 kept digits must start with 7, 8 or 9 and be all digits. Otherwise return `null`.

| Input | Output |
|---|---|
| `08031234567` | `+2348031234567` |
| `0803 123 4567` | `+2348031234567` |
| `+234 803-123-4567` | `+2348031234567` |
| `2348031234567` | `+2348031234567` |
| `8031234567` | `+2348031234567` |
| `07012345678` | `+2347012345678` |
| `0803123456` | `null` |
| `05031234567` | `null` |
| `+44 7911 123456` | `null` |
| empty string | `null` |

## 4. Signed server-to-server requests

Every request from one app to the other, in either direction, is signed with a shared secret. Config key `INTEGRATION_SECRET` (at least 32 random bytes, hex encoded), identical on both sides.

Headers:

```
X-Bizlq-Client: ims | crm
X-Bizlq-Timestamp: <unix seconds>
X-Bizlq-Signature: <base64 of HMAC-SHA256>
```

The signed string is:

```
<timestamp>.<HTTP method uppercase>.<request path, no host, including query string>.<raw body, empty string for GET>
```

The receiver rejects with `401` if the timestamp is more than 300 seconds from its own clock, if the signature does not match (compare with `hash_equals`), or if the client header is unknown. Both apps put this in one helper, `Integration::sign()` and `Integration::verify()`, so it is written once per app and tested.

Outbound calls use cURL with a connect timeout of 2 seconds and a total timeout of 5 seconds, except the live phone lookup, which uses 1.5 seconds total.

## 5. Single sign-on (IMS as identity provider)

Flow:

1. User opens any CRM page without a CRM session. The CRM creates a random `state` (32 bytes, hex), stores it in its session, and redirects to:
   `IMS_URL/sso/authorize.php?client_id=crm&state=<state>&redirect_uri=<urlencoded CRM_URL/sso/callback.php>`
2. The IMS checks `redirect_uri` against an exact-match allowlist in its config. Unknown values get a plain error page, never a redirect.
3. If the user is not logged into the IMS, the IMS sends them through its normal login and returns them to the authorize URL afterwards.
4. The IMS creates a one-time code: 32 random bytes, hex. It stores only `sha256(code)` in `sso_codes` with `user_id`, `tenant_id`, `client_id`, `expires_at = now + 60s`, `used_at = NULL`. It redirects to `redirect_uri?code=<code>&state=<state>`.
5. The CRM checks `state` against its session with `hash_equals`, then makes a signed `POST IMS_URL/api/internal/sso_exchange.php` with body `{"code":"<code>"}`.
6. The IMS consumes the code atomically (`UPDATE sso_codes SET used_at = NOW() WHERE code_hash = ? AND used_at IS NULL AND expires_at > NOW()`; zero affected rows means reject with `400`) and returns:

```json
{
  "user": { "id": 12, "name": "Ada Obi", "username": "ada", "email": "ada@example.com", "active": true },
  "tenant": { "id": 4, "name": "Ada Stores", "tier": "smb", "plan": "pro", "plan_expires_at": "2027-03-01T00:00:00+01:00", "access": "active" },
  "role": { "name": "Owner" },
  "permissions": ["customers.view", "customers.manage"]
}
```

`access` is `active`, `trial`, or `expired`, computed by the IMS from its existing plan and trial logic. For an SMB tenant, the single admin is reported as role `Owner` with every permission the CRM uses.

7. The CRM upserts its tenant and user mirrors, calls `session_regenerate_id(true)`, and starts its session.

Logout: CRM `/logout.php` destroys the CRM session and redirects to `IMS_URL/logout.php?return=<SITE_URL>`. The IMS logout must accept a `return` that is on the allowlist and ignore anything else.

## 6. Events: IMS to CRM

The IMS writes events to a transactional outbox inside the same database transaction as the change that caused them, and a worker delivers them. A sale never waits on the CRM, and a sale can never commit without its event.

Delivery: signed `POST CRM_URL/api/v1/events.php`, one event per request.

Envelope:

```json
{
  "event_id": "1f0c6c9e-6a52-4f53-9d1b-6c2e1d2c9a10",
  "event_type": "sale.created",
  "occurred_at": "2026-10-06T14:05:00+01:00",
  "tenant_id": 4,
  "data": { }
}
```

### 6.1 `sale.created`

Emitted only when the sale has a customer phone. Sales without a customer are not sent.

```json
{
  "sale_id": 981,
  "sale_ref": "S-2026-000981",
  "sold_at": "2026-10-06T14:05:00+01:00",
  "business_date": "2026-10-06",
  "total_kobo": 1550000,
  "payment_method": null,
  "items": [
    { "product_id": 33, "name": "Peak Milk 400g", "qty": 2, "unit_price_kobo": 450000, "line_total_kobo": 900000 }
  ],
  "customer": { "phone": "+2348031234567", "name": "Chika Eze", "ims_customer_id": null },
  "recorded_by": { "user_id": 12, "name": "Ada Obi" }
}
```

`qty` is a number and may be fractional where the IMS unit allows it. `payment_method` is `null` in v1 and reserved for the payment upgrade.

### 6.2 `sale.voided`

Emitted only if a `sale.created` was emitted for that sale.

```json
{ "sale_id": 981, "voided_at": "2026-10-06T15:10:00+01:00", "voided_by": { "user_id": 12, "name": "Ada Obi" } }
```

### 6.3 `customer.upserted`

Emitted when an Enterprise tenant creates or edits a customer in the IMS and that customer has a valid phone.

```json
{ "ims_customer_id": 57, "name": "Chika Eze", "phone": "+2348031234567", "email": null }
```

### 6.4 `tenant.updated`

Emitted when a tenant's name, tier, plan, plan expiry or access state changes.

```json
{ "name": "Ada Stores", "tier": "enterprise", "plan": "pro", "plan_expires_at": "2027-03-01T00:00:00+01:00", "access": "active" }
```

### 6.5 `user.deactivated`

```json
{ "user_id": 15 }
```

### 6.6 Responses and retries

- `200` with `{"ok": true, "crm_customer_id": 123}` on success. `crm_customer_id` is present for `sale.created` and `customer.upserted`, otherwise `null`. The IMS writes it back to `sales.crm_customer_id` or `customers.crm_customer_id`.
- The CRM records every `event_id` it has processed. A repeated `event_id` returns `200` with the original result and does nothing else.
- `400` and `422` are permanent failures. The IMS marks the event `failed` and does not retry.
- `401`, `5xx`, timeouts and connection errors are retried with backoff: 1 min, 5 min, 30 min, 2 h, 6 h, then every 12 h, up to 10 attempts, after which the event is `dead`.
- Events for one tenant are delivered in `id` order. If an older event for that tenant is still pending retry, newer events for that tenant wait.

## 7. Live customer lookup: IMS asks CRM

While staff type a phone number on the IMS sale page, the IMS asks the CRM whether that customer exists.

Signed `GET CRM_URL/api/v1/customers/lookup.php?tenant_id=4&phone=%2B2348031234567`

```json
{ "found": true, "customer": { "id": 123, "name": "Chika Eze", "phone": "+2348031234567", "tags": ["Wholesale"], "purchase_count": 7, "last_purchase_at": "2026-09-30T11:20:00+01:00" } }
```

or `{"found": false}`.

The browser never calls the CRM directly. The IMS page calls an IMS endpoint, which calls the CRM with a 1.5 second timeout. If the CRM is slow or down, the IMS returns `{"found": false, "unavailable": true}` and the staff member types the name by hand. The sale is never blocked.

## 8. Backfill: CRM reads from IMS

Used once per tenant to seed the CRM from history. Signed GET requests, cursor pagination by ascending id, 200 rows per page.

- `GET IMS_URL/api/internal/customers.php?tenant_id=4&after_id=0` returns Enterprise customers that have a valid phone, in the `customer.upserted` data shape plus `id`.
- `GET IMS_URL/api/internal/sales.php?tenant_id=4&after_id=0` returns non-voided and voided sales that have a customer phone or an Enterprise customer, each in the `sale.created` data shape plus `voided_at` (null if active).

Both return `{"data": [...], "next_after_id": 1234}` with `next_after_id: null` on the last page.

## 9. Health

Each app exposes `GET /api/v1/health.php` (CRM) or its existing health endpoint (IMS), unsigned, returning `{"ok": true}` plus a database check. No tenant data.

## 10. The payment upgrade seam

Payment-to-order matching is deliberately out of v1. To make it a clean upgrade later:

- `sale.created` already carries `payment_method`, always `null` for now.
- CRM `purchases` has nullable `payment_method` and `payment_ref` columns from day one.
- The CRM event handler is a dispatch table keyed on `event_type`. A future `order.paid` or `payment.matched` event adds a handler, not a rewrite.

Nothing else is built for payments in v1.
