# BIZLQ IMS and Customers (CRM) - Integration Plan

**Status:** **APPROVED by the owner on 2026-10-07** with all six decisions as recommended (D5 stays deferred),
plus three amendments recorded in Sec. 4.6, Sec. 11.3 and Sec. 11.6 (money-in-kobo prerequisite, feed retention
and resync, configurable pull interval). Rollout has started at step 0 (Sec. 11.3).
**Written:** 2026-10-06 · **Inputs:** `handoff/IMS-BRIEF.md` (Part 2), `handoff/CRM-BUILD-BRIEF.md`,
`handoff/INTEGRATION-DRAFT.md` (challenged below, not followed blindly) and the IMS code as it stands
after the completion work (integer-kobo money, strict CSP, per-location stock).

Once approved, this document replaces `INTEGRATION-DRAFT.md` as the contract both apps build against,
and is copied into the CRM repository's `docs/`.

---

## 0. Summary and the decisions I need from you

The IMS stays the system of record. The CRM is a separate app on its own subdomain and database that
mirrors what it needs. The design in one paragraph:

> The IMS records an optional customer phone and name on any sale. Inside the same database
> transaction as the sale it appends a tiny pointer row to a **change feed**. The CRM **pulls** that
> feed from a cron job, in batches, and upserts the current state of each sale and customer
> (idempotent, order-safe, no retry schedules). People sign in once through the IMS (authorization
> code flow, with the IMS as identity provider) and the CRM re-checks the IMS every two minutes, so a
> logout, a deactivated user or an expired tenant is honoured quickly. The sale screen answers "returning
> customer, 7 purchases" **from the IMS's own sales** (instant, works when the CRM is down) and then
> optionally enriches the name and tags from the CRM behind a one-second timeout and a circuit breaker.
> Everything shared (phone normalisation, request signing, money formatting, CSRF, the design system)
> lives in one **core package** vendored into both apps.

Four places this **deliberately differs from the draft**, each justified in Sec. 1 and Sec. 4:
(1) the CRM pulls instead of the IMS pushing, (2) the live lookup is local-first instead of a
synchronous CRM call, (3) events carry current state, not "created / voided" deltas, and (4) session
revalidation replaces the `user.deactivated` and `tenant.updated` events.

### Decisions for the owner

| # | Decision | Options | My recommendation |
|---|---|---|---|
| D1 | Transport for sales and customers | (a) IMS pushes events (draft); (b) CRM pulls a feed | **(b) pull.** Fewer failure states, nothing for the IMS to retry or dead-letter, a sale can never be slowed by the CRM because the IMS never calls it on the sale path. Latency equals the configured pull interval (default one minute) either way. |
| D2 | Where the fill-in lookup gets its answer | (a) CRM only (draft); (b) IMS first, CRM as optional enrichment | **(b).** "Has bought before" is a fact the IMS already holds; it must not depend on another app being up. The CRM adds corrected names, tags and imported contacts. |
| D3 | CRM permission keys | (a) reuse `customers.manage` (invoicing); (b) new `crm.view` and `crm.manage` | **(b).** `customers.manage` means receivables and invoices today; overloading it would give every invoicing user write access to the customer book. Cashier gets `crm.view`, Manager and Owner both, Accountant none. The CRM brief allows different keys ("say so in your summary"). |
| D4 | Rollout switch | (a) all tenants at once; (b) per-tenant `crm_enabled` plus a global flag | **(b).** Enable per tenant after its history is backfilled. A global `INTEGRATION_ENABLED=false` makes the IMS behave exactly as today. |
| D5 | **DEFERRED by the owner (2026-10-07): order reconciliation and the self-order page are left out entirely for now.** Original question: reconciliation payment accounts | (a) each business connects its own Monnify and Moniepoint credentials; (b) platform holds one Monnify account with sub-accounts | **(a) first.** (b) makes BIZLQ a custodian of customers' money (regulatory exposure, settlement and dispute liability). Build the provider seam so (b) can be added as a mode later. |
| D6 | Do CRM edits ever flow back to the IMS? | (a) never in v1 (draft); (b) corrected names go back | **(a) for v1.** Corrected names still reach the sale screen through the optional CRM enrichment, so nothing is lost. Revisit when the self-order page needs one customer record. |

If you approve as recommended, no other decision blocks the build.

---

## 1. Options considered

| # | Option | Verdict |
|---|---|---|
| A | **Two apps, IMS pushes signed events to the CRM** (the draft). Outbox in the IMS, worker delivers, retries with backoff, dead letters. | Works, but the IMS owns the hard part: retry schedules, per-tenant ordering rules, a dead state, operator replay tooling, and a hard dependency on the CRM being reachable from the IMS cron host. Most of the failure modes of the whole design live here. |
| B | **Two apps, CRM pulls a change feed from the IMS.** IMS appends pointer rows in the sale transaction; the CRM cron fetches batches by cursor and acknowledges. | **Chosen.** The IMS never makes an outbound call on the sale path and has no retry state. The cursor lives with the consumer, so a CRM outage, a CRM database restore or a bug fix is "reset the cursor and replay" (safe because events are idempotent state upserts). Batching comes free. |
| C | **Two apps, one shared database** (CRM reads IMS tables through grants or views). | Trivial delivery and zero latency, but the apps stop being separate: schema changes in one break the other, a CRM bug can read or write any tenant's IMS rows, and "its own database" (a stated requirement) is lost. Rejected. |
| D | **CRM as a module inside the IMS.** | No integration at all, but the product decision (separate app, own subdomain, sibling brand) is already made, and a customer book has a different release cadence from a ledger. Rejected. |
| E | **Message broker or webhooks queue** (Redis, SQS). | No daemons or brokers on this hosting. Rejected. |
| F | **Shared core package** consumed by both apps (the brief requires one for shared code). | **Chosen for shared code**, orthogonal to the transport: Sec. 8. |

So the answer to "separate apps over HTTP, with a shared core package" is **B + F**, plus the two
refinements in Sec. 5 (local-first lookup) and Sec. 3 (session revalidation).

Why pull beats push here, concretely:

| Concern | Push (draft) | Pull (chosen) |
|---|---|---|
| CRM offline for a day | Events back up in the IMS outbox, backoff reaches 12 h gaps, then `dead` after 10 attempts and need manual replay | Nothing happens on the IMS side. When the CRM returns it continues from its cursor. No dead state exists. |
| Head-of-line blocking | Needs a per-tenant ordering rule so one stuck event does not freeze a tenant | A global id order and a consumer that either applies, or records a failure and moves on |
| Restore CRM from backup | IMS has already marked events delivered; replay tooling is needed | Set the cursor back; replay is a no-op for what is already applied |
| IMS needs to know | `CRM_URL`, a secret, an outbound HTTP client, a worker | Only the secret, to verify the CRM's signed requests |
| Throughput | One request per event | 200 events per request |
| Operator visibility | Outbox screen in the IMS | Lag and failures visible in both apps (Sec. 4.5) |

---

## 2. Data ownership and ID mapping

**Rule:** the IMS owns identity, billing and every sale. The CRM owns relationship data. Nothing is
owned by both.

| Data | Owner | Notes |
|---|---|---|
| Tenants, users, roles, permissions, plans, trial and expiry, billing | IMS | CRM keeps a **read-only mirror** refreshed at login and at each revalidation (Sec. 3). |
| Sales and their lines, voids | IMS | The CRM never records or edits a sale. |
| Enterprise `customers` (credit accounts, invoices, receivables) | IMS | Unchanged. Linked to the CRM by phone (below). |
| Customer record keyed on phone, tags, notes, message templates, imports | CRM | CRM-only fields never go to the IMS. |
| Purchase history in the CRM | Derived | Built from `sale.upserted` and the backfill. A cache of IMS facts, rebuildable at any time. |
| Sync cursor and sync failures | CRM | Plus an acknowledgement record in the IMS for visibility. |

**ID mapping**

| Concept | IMS id | CRM id | Rule |
|---|---|---|---|
| Tenant | `tenants.id` | `tenants.id` (same integer, not auto-increment) | Canonical in IMS. IMS ids are never reused (auto-increment, tenants are never hard deleted). |
| User | `users.id` | `users.id` (same integer) | Same. |
| Person | `customer_phone` on sales, `customers.phone_e164` | `customers.id` + unique `(tenant_id, phone)` | The **normalised phone** is the join key between the apps. |
| Enterprise customer | `customers.id` | `customers.ims_customer_id` | One-way link carried in events. |
| CRM customer | `sales.crm_customer_id`, `customers.crm_customer_id` | `customers.id` | Written back by the CRM's acknowledgement (Sec. 4.4). Used only for a "view in Customers" link. |
| Sale | `sales.id` | `purchases.ims_sale_id` (unique with tenant) | `sale_ref` is `"#"` plus the id, the same label the IMS prints on receipts. |

**How an Enterprise customer relates to a CRM customer.** They are different things on purpose: the
IMS record is a **credit account** (limits, invoices, balance); the CRM record is a **person**. A person
may have zero or one IMS account per phone. When an IMS customer has a valid phone, a sale to that
customer carries the phone automatically (the staff never type it twice) and the IMS emits
`customer.upserted` so the CRM links `ims_customer_id`. Edge cases, decided now:
- IMS customer with no or invalid phone: not synced. They stay an IMS-only credit account.
- Two IMS customers sharing a phone (for example two companies, one owner): the CRM links the first
  and ignores later ones for linkage only. Both still produce purchases against the one person.
- An IMS customer's phone changes: the new phone gets (or finds) its CRM person and is linked. Past
  sales keep the phone they were made with, so history does not move. Documented limitation.

---

## 3. Authentication and sessions across subdomains

### 3.1 Flow (IMS is the identity provider)

```
Browser            CRM                                  IMS
  | GET crm/…  ----> no CRM session
  |                  state = random(32), saved in CRM session
  | <--- 302 -------- ims/sso/authorize.php?client_id=crm&state=…&redirect_uri=crm/sso/callback.php
  | GET authorize --------------------------------------> redirect_uri exact-match allowlist (else plain error page)
  |                                                       not signed in? normal login, then back here
  |                                                       tenant access ok? user active? (else a clear message page)
  |                                                       code = random(32); store sha256(code), user, tenant, client, exp+60s
  | <--- 302 ---------------------------------------------- crm/sso/callback.php?code=…&state=…
  | GET callback --> verify state (hash_equals)
  |                  POST ims/api/internal/v1/sso_exchange.php {code}  (signed)
  |                                                       UPDATE … SET used_at=NOW() WHERE hash=? AND used_at IS NULL AND exp>NOW()
  |                                                       0 rows: 400 invalid_code
  |                  <---- identity {sid, user, tenant, role, permissions, access}
  |                  upsert tenant and user mirrors, session_regenerate_id(true), store sid, last_check=now
  | <--- 302 dashboard
```

The draft's flow is kept; the additions are the `sid`, the access check at authorize time, and
revalidation.

### 3.2 Identity payload (exchange and revalidation return the same shape)

```json
{
  "ok": true,
  "sid": "b3f1…64 hex",
  "user":   { "id": 12, "name": "Ada Obi", "username": "ada", "email": "ada@example.com", "active": true },
  "tenant": { "id": 4, "name": "Ada Stores", "tier": "smb", "plan": "pro",
              "plan_expires_at": "2027-03-01T00:00:00+01:00", "access": "active" },
  "role": { "name": "Owner" },
  "permissions": ["crm.view", "crm.manage"]
}
```

- `access` is `active`, `trial` or `expired`, computed by the IMS with its existing logic
  (`Plan::hasAccess()` is Pro or an active trial; the Enterprise plan counts as Pro). An expired tenant
  gets the full-page notice in the CRM.
- `permissions`: IMS filters the full set down to the keys the CRM uses. New keys `crm.view` and
  `crm.manage` (D3). The SMB single admin (role `tenant_admin`, no role row) is reported as `Owner`
  with both. Built-in roles: Owner and Manager both, Cashier `crm.view`, Accountant none; custom roles
  by the role editor (a new "Customers (CRM)" group).

### 3.3 Revalidation, logout and deactivated users

The draft relied on events for these (`user.deactivated`). Events are not a security mechanism: they
can be late or lost. Instead:

| Event | How it is honoured | Worst-case delay |
|---|---|---|
| User deactivated or removed in the IMS | CRM calls `session.php {sid}` every **2 minutes** while a session is active; `valid:false` ends the session | 2 minutes |
| User signs out of the IMS | IMS marks every `sso_sessions` row of that user revoked; the next revalidation fails | 2 minutes |
| User signs out of the CRM | CRM destroys its session and redirects to `IMS_URL/logout.php?return=<allowed url>`, which signs out of the IMS and revokes the SSO sessions | immediate |
| Tenant plan or trial expires | Revalidation returns `access: expired`; CRM shows the notice | 2 minutes |
| Role or permission change | Revalidation returns the fresh permission list | 2 minutes |
| IMS unreachable at revalidation | Keep the session until the last successful check is **30 minutes** old, then force sign-in. A short IMS blip does not eject staff; a long one fails closed. | 30 minutes |

Cookie and session rules (same hardening as the IMS): own cookie `CRM_SESSION`, host-only (no
`Domain=`), `HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS, `session_regenerate_id(true)` on login,
1 hour idle timeout matching the IMS. The IMS logout accepts `return` only when it is on a config
allowlist and ignores anything else. SSO codes live 60 seconds, are single use, bound to
`client_id`, and are stored only as `sha256(code)`.

---

## 4. Sales and customers from the IMS to the CRM

### 4.1 Capturing the customer on the sale (IMS)

- Any sale (SMB and Enterprise) may carry `customer_phone` (normalised `+234…`) and `customer_name`.
  The sale screen gets two optional fields. Typing a phone runs the lookup (Sec. 5) and fills the name.
- Invalid input is refused inline ("Enter a Nigerian mobile number like 0803 123 4567, or leave it
  empty"). It never blocks a sale without a phone.
- For an Enterprise customer with a valid phone, the sale takes the phone and name from the customer
  record.
- Migration adds nullable `sales.customer_phone`, `sales.customer_name`, `sales.crm_customer_id`,
  `sales.voided_at`, and an index `(tenant_id, customer_phone)`.

### 4.2 The change feed (IMS, written in the sale transaction)

`integration_feed` holds **pointers only**:

```
id BIGINT UNSIGNED AUTO_INCREMENT   -- the cursor
tenant_id, entity ENUM('sale','customer'), entity_id, created_at
```

Rows are inserted **inside the same database transaction** as the change that caused them:
`SaleModel::create` (when the sale has a phone), `SaleModel::void` (when the sale had one),
`CustomerModel::create/update` (when the customer has a valid phone). A sale cannot commit without its
feed row, and a rolled-back sale leaves none. With `INTEGRATION_ENABLED` false, or the tenant's
`crm_enabled` off, no row is written.

**Why pointers, not payloads.** The feed endpoint renders the entity's **current state** when it is
read. That makes every event an idempotent state upsert:
- A sale created then voided produces two pointers; whichever order the CRM sees them, it reads the
  current (voided) state. No ordering bug, no tombstones, no revision numbers.
- A backfill from live tables produces the same shape, so there is one apply path and no race between
  backfill and live feed (the draft's `sale.created` before `sale.voided` problem disappears).
- Nothing is duplicated: no JSON blobs to keep in sync with sale schema changes.
The only requirement is that **one CRM apply loop runs at a time** (a file lock around the cron job).

Retention is configurable and carries a safety rule, Sec. 4.6. Purging is done by the existing `run_jobs.php`.

### 4.3 Event shapes (rendered current state)

Both apps validate against golden JSON files in the core package (`contracts/v1/*.json`).

`sale.upserted`
```json
{
  "feed_id": 90211, "type": "sale.upserted", "tenant_id": 4, "occurred_at": "2026-10-06T14:05:00+01:00",
  "data": {
    "sale_id": 981, "sale_ref": "#981",
    "status": "completed",
    "sold_at": "2026-10-06T14:05:00+01:00", "business_date": "2026-10-06", "voided_at": null,
    "total_kobo": 1550000, "tax_kobo": 0, "discount_kobo": 0,
    "payment_method": null, "payment_ref": null, "order_ref": null,
    "location": { "id": 3, "name": "Ikeja Store" },
    "items": [
      { "product_id": 33, "name": "Peak Milk 400g", "qty": 2, "unit": "pieces",
        "unit_price_kobo": 450000, "line_total_kobo": 900000 }
    ],
    "customer": { "phone": "+2348031234567", "name": "Chika Eze", "ims_customer_id": null },
    "recorded_by": { "user_id": 12, "name": "Ada Obi" }
  }
}
```
- `status` is `completed` or `cancelled`. **This depends on the IMS already storing money as integer kobo
  (completed 2026-10-06; see the prerequisite in Sec. 11.3).** `total_kobo` is the gross the customer paid (net plus tax),
  and the sum of `line_total_kobo`. All money is integer kobo straight from the IMS columns, so the
  draft's bcmath boundary conversion is no longer needed.
- `qty` is the base-unit quantity (may be fractional); `unit_price_kobo` is per base unit.
- `payment_method`, `payment_ref`, `order_ref` are always null in v1: the seam for Sec. 10.

`customer.upserted`
```json
{ "feed_id": 90212, "type": "customer.upserted", "tenant_id": 4, "occurred_at": "…",
  "data": { "ims_customer_id": 57, "name": "Chika Eze", "phone": "+2348031234567", "email": null, "is_active": true } }
```

`tenant.updated` and `user.deactivated` from the draft are **dropped**: the tenant mirror is refreshed
at every login and revalidation, and deactivation is enforced by revalidation (Sec. 3.3).

CRM handlers (same dispatch-table shape as the CRM brief, new names):
- `sale.upserted`: find or create (or restore a soft-deleted) customer by phone; **a new customer takes
  the event name, an existing one keeps its name** (the business may have corrected it); upsert the
  purchase by `(tenant_id, ims_sale_id)` with status from the event; recompute that customer's totals
  from active purchases in the same transaction. Voiding an unknown sale just creates it voided.
- `customer.upserted`: find or create by phone, set `ims_customer_id`, update name and email (the IMS
  record is authoritative here).

### 4.4 Pull, acknowledge, link back

CRM cron at the configured interval (`PULL_INTERVAL_SECONDS` in the CRM `config.php`, default 60, matching the crontab, for
example `* * * * * php database/pull_ims.php`; **end-to-end latency equals this interval**), guarded by `flock`:

1. `GET changes.php?after_id=<cursor>&limit=200` (signed). Response lists events in feed-id order.
2. Apply each event through the handlers, each in its own transaction.
3. Transient failure (database down, timeout): stop, do not advance the cursor, try next tick.
   Deterministic failure (a payload the handler rejects): record it in `sync_failures` (feed id, entity,
   code, message), **advance past it**, keep going. One poisoned row never freezes the stream.
4. Advance the cursor to the last processed id. Loop until `next_after_id` is null or 45 seconds have
   passed, so a backlog drains without overlapping the next tick.
5. `POST ack.php` with `through_id`, counts, `failed[]` and `links[]` (the `crm_customer_id` for each
   sale and customer touched). The IMS stores the cursor and writes the links back. The ack is
   best-effort: if it fails the CRM retries it next tick; nothing depends on it for correctness.

Within one page, repeated pointers to the same entity are rendered once (the latest state).

### 4.5 Failure states and how an operator sees and fixes them

| Situation | What happens | Where it shows | Fix |
|---|---|---|---|
| CRM cron not running or CRM down | Feed grows; sales are unaffected | IMS **Customer sync** panel and `health.php`: pending count and oldest-pending age; super-admin dashboard warns past 15 minutes | Start the cron or the app. It catches up by itself. |
| Handler rejects one event (bad data) | Recorded in CRM `sync_failures`, cursor moves on | CRM **Sync status** page (lag, last run, failures); acked failures appear in the IMS panel with the reason | Fix the cause, press **Retry** in the CRM (re-reads `entity.php` for that sale and reapplies) or **Resend** in the IMS (adds a new pointer) |
| CRM database restored from backup | Cursor and data go back together | Lag jumps | If only data was restored, set the cursor back (`pull_ims.php --reset-cursor=N`); replay is idempotent. If the restored cursor is older than the oldest retained feed row, see the next row. |
| **CRM cursor is older than the oldest retained feed row** (restore from an old backup, or the CRM was off longer than the retention window) | The IMS **never skips ahead silently.** `changes.php` answers `409 resync_needed` with the current `head_id` and the oldest retained id. | CRM Sync status shows "Resync in progress"; the IMS panel shows the same; both log it | Automatic (Sec. 4.6): the CRM records the head, runs the snapshot backfill for the affected tenants, sets its cursor to the recorded head and resumes |
| Clock skew | Signed requests rejected with `stale_timestamp` and the server time | Both apps log it; CRM status page shows "IMS rejected our clock" | Fix the host clock (NTP) |
| Secret mismatch after rotation | `bad_signature` | Same | Sec. 7.3 rotation procedure |
| A tenant's history predates the CRM | Backfill, Sec. 6 | CRM backfill summary | Run it once per tenant |

### 4.6 Backups, feed retention and resync

**Backups.** The CRM is backed up **daily**, with the same backup script the IMS uses (`database/backup.php`
moves into the core package so there is one script, one retention policy and one restore procedure for
both apps; each app keeps its own backup folder and database credentials).

**Feed retention is a setting, with a rule.**

| Setting (IMS `config.php`) | Default | Meaning |
|---|---|---|
| `FEED_RETENTION_DAYS` | 30 | How long feed rows are kept before the job runner purges them |
| `CRM_BACKUP_INTERVAL_DAYS` | 1 | How often the CRM is backed up (daily) |
| `FEED_RETENTION_MARGIN_DAYS` | 7 | Safety margin on top of the backup interval |

**Rule:** retention must always exceed the CRM backup interval plus the margin, i.e.
`FEED_RETENTION_DAYS > CRM_BACKUP_INTERVAL_DAYS + FEED_RETENTION_MARGIN_DAYS` (with the defaults, more than 8 days;
the default of 30 leaves a wide gap). Why: a CRM restored from its latest backup has a cursor up to one backup
interval old, and the feed must still hold everything after that cursor, plus time for someone to notice and act.
The purge job enforces it: it never purges below the minimum, whatever the configured value, and logs a warning (and
the IMS panel shows one) when the configuration is below it.

**If the CRM's cursor is older than the oldest retained row, the IMS does not skip ahead.** The IMS keeps a
`feed_purged_through` watermark (the highest feed id it has ever purged) in `integration_state`. When `changes.php`
is called with `after_id` below that watermark, rows the CRM has never seen no longer exist, so the IMS answers:

```json
HTTP 409
{ "ok": false, "error": { "code": "resync_needed", "message": "Your cursor is older than the retained feed." },
  "head_id": 90500, "oldest_retained_id": 88011 }
```

and returns no events. The CRM then:

1. records `head_id` as its **resync target** (persisted, so a crash mid-resync resumes instead of restarting);
2. runs the **snapshot backfill** (`snapshot.php`, the same path as the first-time backfill, Sec. 6) for the
   affected tenants, through the same handlers (idempotent state upserts, so already-correct rows are a no-op);
3. sets its cursor to the recorded `head_id` and resumes normal pulling. Events written between the recorded head and
   the end of the backfill are picked up by the normal feed, and applying them twice is harmless.

"Affected tenants" is every tenant with `crm_enabled` (the CRM cannot know which ones lost events). The CRM never
advances its cursor on its own initiative past a gap; only a completed resync moves it.

---

## 5. The live fill-in lookup

Goal: typing a phone on the sale screen fills the name and shows "Returning customer, 7 purchases"
without ever slowing or blocking the sale.

**Two layers, local first.**

1. **Local (IMS), always.** `GET customer_lookup.php?phone=…` (same-origin, session required, rate
   limited to 120 per user per minute). Normalises the phone (core `Phone::normalize`), then one
   indexed query on `sales (tenant_id, customer_phone)`: count of completed sales and the latest name
   and date. Returns in a few milliseconds and is correct the instant a sale is saved. For an Enterprise
   tenant it also checks `customers.phone_e164`. Latency target: **under 50 ms p95 server time**.
2. **CRM enrichment (optional).** Only for tenants with `crm_enabled`. The same endpoint with
   `&enrich=1` makes one signed call to the CRM's `customers/lookup.php`, **hard timeout 1.0 s**
   (connect 0.3 s), and merges the corrected name, tags and CRM profile link. Used for contacts the
   business imported or corrected in the CRM that have no local sales yet.

**Behaviour when the CRM is slow or down.** The browser already has the local answer and shows it.
The enrichment is a second background request; if it times out or fails the screen simply does not
upgrade the name, and there is **no error and no "unavailable" state to handle**. A **circuit breaker**
stops repeated waits: after 3 consecutive failures the IMS skips CRM calls for 60 seconds (state in
`integration_state`, a tiny table, because shared hosting has no APCu guarantee). The page debounces
typing (400 ms), only looks up complete numbers, and caches each answer per phone for the page's life.

Response (IMS to browser):
```json
{ "valid": true, "phone": "+2348031234567", "found": true,
  "name": "Chika Eze", "purchase_count": 7, "last_purchase_at": "2026-09-30T11:20:00+01:00",
  "label": "Returning customer, 7 purchases",
  "enrich": true,
  "crm": { "checked": true, "name": "Chika Eze-Okafor", "tags": ["Wholesale"], "profile_url": "https://crm…/customer.php?id=123" } }
```
`crm` is present only on the enrichment call. The name field is only auto-filled if the user has not
typed in it yet.

---

## 6. API contracts

### 6.1 Conventions (every server-to-server endpoint)

- Base: IMS `{IMS_URL}/api/internal/v1/<name>.php`; CRM `{CRM_URL}/api/v1/<name>.php`.
- HTTPS only in production; `Content-Type: application/json; charset=utf-8`.
- Money integer kobo; timestamps ISO 8601 with offset (`Africa/Lagos`, `+01:00`); ids integers;
  phones `+234` plus ten digits.
- Success: `{"ok": true, …}`. Failure: `{"ok": false, "error": {"code": "…", "message": "…"}}` with HTTP
  400 (bad input), 401 (auth), 403 (disabled), 404, 409 (conflict), 422 (invalid entity), 429 (rate), 5xx.
- Codes: `bad_signature`, `stale_timestamp`, `replayed`, `unknown_client`, `unknown_key`,
  `integration_disabled`, `invalid_code`, `invalid_session`, `invalid_request`, `rate_limited`,
  `not_found`, `resync_needed`, `server_error`.
- **Versioning:** the major version is in the path. Within a major, changes are **additive only**
  (new optional fields, new endpoints); receivers ignore unknown fields. Responses carry
  `X-Bizlq-Contract: 1`. A breaking change ships as `/v2/` served alongside `/v1/` for a full release.
  The golden files in `contracts/v1/` are the executable definition.

### 6.2 IMS endpoints (called by the CRM)

| Endpoint | Request | Response | Notes |
|---|---|---|---|
| `GET changes.php` | `after_id` (default 0), `limit` (default 200, max 500) | `{ok, head_id, next_after_id|null, events:[…Sec. 4.3…]}`, or **`409 resync_needed`** `{head_id, oldest_retained_id}` when `after_id` is below the purge watermark (Sec. 4.6) | Events in feed-id order, current state, duplicates coalesced. 120 requests per minute. |
| `POST ack.php` | `{through_id, applied, failed:[{feed_id, entity, entity_id, code, message}], links:[{entity, entity_id, crm_customer_id}]}` | `{ok}` | Stores the cursor, failures for display, and writes the links. |
| `GET entity.php` | `entity` (`sale`/`customer`), `id` | `{ok, event:{…}}` | Re-render one entity (retry). |
| `GET snapshot.php` | `kind` (`sales`/`customers`), `tenant_id`, `after_id`, `limit` (max 500) | `{ok, data:[{id, …event data…}], next_after_id|null}` | Backfill; same shapes as events; sales ordered by id, includes cancelled ones. |
| `POST sso_exchange.php` | `{code}` | identity payload (Sec. 3.2) or `400 invalid_code` | Atomic single-use. 30 per minute. |
| `POST session.php` | `{sid}` | identity payload, or `{ok:true, valid:false, reason:"signed_out|inactive|expired|unknown"}` | Called every 2 minutes per active CRM session. 600 per minute. |

Browser-facing IMS routes: `sso/authorize.php`, `logout.php?return=`, `customer_lookup.php`.

### 6.3 CRM endpoints (called by the IMS)

| Endpoint | Request | Response |
|---|---|---|
| `GET customers/lookup.php` | `tenant_id`, `phone` | `{ok, found:false}` or `{ok, found:true, customer:{id, name, phone, tags:[…], purchase_count, last_purchase_at, profile_url}}` |
| `GET health.php` | none, unsigned | `{ok, db:"up"}` |

The CRM exposes no events endpoint; it pulls. (The CRM brief's `api/v1/events.php` is replaced by the
`pull_ims.php` cron job; the handlers and tests are the same. See Sec. 11.4.)

---

## 7. Security

### 7.1 Request signing and replay protection

Headers on every signed request, either direction:

```
X-Bizlq-Client:    ims | crm
X-Bizlq-Key:       k1                    (key id, for rotation)
X-Bizlq-Timestamp: <unix seconds>
X-Bizlq-Nonce:     <16 random bytes, hex>
X-Bizlq-Signature: <base64 HMAC-SHA256>
```

Signed string (newline separated, so no field can bleed into another):

```
v1
<timestamp>
<nonce>
<METHOD>
<path including query string, no host>
<sha256 hex of the raw body; of the empty string for GET>
```

Improvements over the draft: the key id (rotation), the nonce (real replay protection instead of only a
5-minute window), the body **hash** (so a large body is not concatenated into the signed string), and an
explicit version tag.

The receiver rejects with 401 when: the client or key is unknown, the timestamp is more than **300 s**
from its clock (`stale_timestamp`, the response includes the receiver's time to make skew obvious), the
signature does not match (`hash_equals`), or the `(client, nonce)` pair was already seen in the last
10 minutes (`replayed`, stored in `integration_nonces` with a unique key and purged by the job runner).
Verification order is cheap to expensive, and an unsigned request never touches the database.

### 7.2 What each side must validate

| IMS validates | CRM validates |
|---|---|
| Signature, timestamp, nonce on every internal call | Signature, timestamp, nonce on every call from the IMS |
| `redirect_uri` exact-match allowlist; `logout?return` allowlist | `state` on the SSO callback (`hash_equals`) |
| SSO code: unused, unexpired, same client | `tenant_id` of every event and lookup against its own mirror; refuses cross-tenant reads |
| User active, tenant access, permissions at authorize and revalidation | Session revalidation result before every privileged action older than 2 minutes |
| Phone normalisation on write (invalid never stored) | Phone normalisation on every inbound value (reject `422`), with the **same shared function** |
| Money as integer kobo | Money as integer kobo |
| Feed `limit` bounds, `after_id` integer | Event `type` against its handler table (unknown type is a recorded failure, not a crash) |

### 7.3 Secrets, transport, rate limits

- `INTEGRATION_SECRET` is at least 32 random bytes, hex, one per environment, in `config/config.php`
  (git-ignored, not web readable, file mode 600), never logged, never in a URL. Config holds a list of
  `{key_id: secret}` so **rotation** is: add the new key to both apps, switch the sender's active key,
  remove the old key a day later. No downtime.
- HTTPS required in production (`APP_ENV=production` rejects plain HTTP for these endpoints). Hosts are
  taken from config, never from the request.
- Rate limits use the existing DB-backed `RateLimiter`: the numbers in Sec. 6.2, plus a per-IP limit on
  authorize and on failed signatures (10 per minute), so a probing client is throttled before it costs
  anything.
- The SSO code and the session id are 256-bit random; only hashes are stored.
- Optional hardening, off by default: an IP allowlist for the internal endpoints (the CRM host).
- Personal data: phone numbers and names are personal data (NDPA 2023). They are only the business's
  own customers, stored per tenant, never shared across tenants, never sent to anyone but the CRM, and
  the CRM supports soft deletion. An erasure request is handled in the CRM (delete) and the IMS (clear
  `customer_phone` and `customer_name` on that person's sales, which then drop out of the feed).

---

## 8. The shared core package

### 8.1 What goes in (and what does not)

| In `bizlq/core` | Stays in the app |
|---|---|
| `Phone::normalize` (with the ten shared test vectors) | Models, pages, business rules |
| `Money` (kobo parse, format, mulQty, pct, ratio, split; the class already written for the IMS) | Anything that touches a table |
| `Integration::sign/verify`, nonce check interface, HTTP client with timeouts and the circuit breaker interface | The nonce table and the breaker state table (each app owns its storage) |
| `Csrf`, `Sanitize`, session hardening helper, `Logger`, `RateLimiter` interface | Page controllers |
| Permission key constants for the CRM (`crm.view`, `crm.manage`) | Role editors |
| Migration runner (`migrate.php` core, including `.php` migrations and `--confirm-backup`) | The migrations themselves |
| Backup script (`backup.php`: dump, rotate, restore notes) used by both apps | Each app's backup folder and credentials |
| Test harness (`check()`, summary, self-cleaning tenant helper) and **contract fixtures** (`contracts/v1/*.json`, `vectors/*.json`) | The apps' scenario suites |
| Design system: Tailwind preset (tokens, palette, fonts config), the self-hosted fonts, the `ui_*` view helpers | Page markup |

### 8.2 Versioning and consumption on shared hosting

- Its own repository `bizlq-core`, **semantic versions** as git tags. A breaking change is a new major.
- No Composer on the server and no network at deploy time. Each app **vendors** a pinned copy under
  `vendor/bizlq/core/` (the IMS already commits `vendor/`), updated on a developer machine by
  `bin/update-core vX.Y.Z` (a script that copies the tag and writes `core.lock` with the version and the
  tree hash). Deployment is the same file copy as today.
- Classes are namespaced `Bizlq\Core\…` with a tiny own autoloader (`vendor/bizlq/core/autoload.php`),
  so nothing depends on Composer being installed. The IMS keeps its current global names
  (`Money`, `Phone`) through a one-file alias shim, so existing code and tests do not change.
- **Compatibility rule:** both apps must run the same core **major**. A CI check compares the two
  `core.lock` files; the apps also send `X-Bizlq-Core: 1.2` and a mismatched major is logged loudly.
- The core has its own gate (`core_scenarios.php`) run in both apps' CI and in the core repository.

### 8.3 Why vendoring rather than a symlink or a shared folder

A shared folder couples deploys (changing it changes both apps at once with no rollback) and breaks on
hosts that restrict paths across accounts. A pinned vendored copy gives each app its own rollback and a
visible diff when it adopts a new core.

---

## 9. IMS migrations and "integration off" equals today

### 9.1 Migrations (IMS), all additive, nullable or defaulted, idempotent

| Migration | Adds |
|---|---|
| `030_integration_core.sql` | `sales.customer_phone`, `customer_name`, `crm_customer_id`, `voided_at` (+ index `(tenant_id, customer_phone)`); `customers.phone_e164` (+ index), `crm_customer_id`; backfill of `phone_e164` from existing `customers.phone` using the shared normaliser (a `.php` migration); `tenants.crm_enabled` default 0 |
| `031_integration_feed.sql` | `integration_feed`, `integration_nonces`, `integration_state`, `integration_failures` |
| `032_sso.sql` | `sso_codes`, `sso_sessions` |
| `033_crm_permissions.sql` | permissions `crm.view`, `crm.manage`; grants for built-in roles on every existing tenant; `RoleModel::SYSTEM_ROLES` updated for new tenants |

### 9.2 With the integration switched off

`INTEGRATION_ENABLED` (config, default **false**) and `tenants.crm_enabled` (default 0) gate every touch
point. The IMS then behaves exactly as today:

| Touch point | Off behaviour |
|---|---|
| Sale screen phone and name fields | Not rendered |
| `SaleModel::create/void`, `CustomerModel::create/update` | Feed hook returns immediately; no row written; one extra boolean check |
| Internal endpoints, `sso/authorize.php`, `customer_lookup.php` | `404`, before touching the database |
| Role editor "Customers (CRM)" group | Hidden |
| Settings "Customer sync" panel | Hidden |
| New columns and tables | Exist, empty or NULL, never read |

A new gate, `integration_off_scenarios.php`, proves it: the same sale with the flag off writes
byte-identical rows (new columns NULL), writes no feed row, the sale page contains no phone field, and
every internal endpoint returns 404. With the flag on and a tenant not enabled the same holds for that
tenant. The existing 14 gates must stay green in both modes (CI runs the suite twice).

---

## 10. Seams for order reconciliation and the self-order page (DEFERRED, not built)

**Update 2026-10-09:** a small, payment-free version of the self-order page now exists (customers send an order request, the business confirms it into a sale). It is described in [ORDER-PAGE.md](ORDER-PAGE.md). Everything below about payments, reconciliation and stock reservations is still deferred and unbuilt.

**Owner decision 2026-10-07: this whole feature is left out until it has more time.** Only the three null
fields in 10.1 stay (they cost nothing); everything from 10.2 down is a record of thinking, not a plan
to build, and nothing in the rollout depends on it.

### 10.1 What is reserved today

- `sale.upserted` already carries `payment_method`, `payment_ref`, `order_ref` (null). The IMS adds the
  matching nullable `sales` columns in migration 030, so a later feature fills them and the CRM needs no
  change (CRM `purchases` already has `payment_method` and `payment_ref`).
- The CRM dispatch table keys on `type`, so a later `order.*` event is an added handler.
- The core `Integration` signing and the feed pattern are reusable for webhook verification and for any
  future event source.

### 10.2 Order reconciliation: what it will need when built

1. **An order is not a sale until it is paid.** New IMS tables: `orders` (tenant, public reference,
   status, total in kobo, customer phone and name, items, expiry) and `order_lines`. Statuses:
   `awaiting_payment`, `paid`, `underpaid`, `expired`, `paid_late`, `needs_attention`, `cancelled`.
2. **A unique payment reference per order**, generated before money moves: short, human-readable,
   tenant-prefixed, with a check digit, unique per tenant. This is the `merchantReference` for Moniepoint
   and the `accountReference` for Monnify.
3. **Provider adapters behind one interface** (`PaymentProvider`): `requestTerminalPayment(order)`
   (Moniepoint POS push with the reference), `createVirtualAccount(order)` (Monnify one-time account with
   expiry), `verifyWebhook(rawBody, headers)`, `normalizeEvent()`. Credentials per business in
   `payment_accounts (tenant_id, provider, mode ENUM('own','platform'), credentials_encrypted, status)`,
   encrypted with an app key (AES-256-GCM via `openssl`, already required). D5 recommends `own` first.
4. **Webhooks are received, stored, acknowledged, then processed.** `payment_events` stores the raw
   payload with a unique `(provider, provider_event_id)` (idempotency) and returns 200 immediately; a
   job (the existing queue) matches it to an order by reference. Signature verification is mandatory
   (Monnify HMAC-SHA512 of the body; the Moniepoint scheme per its docs).
5. **Matching rules.** Exact amount: mark `paid` and create the sale. Less: `underpaid`, a top-up on the
   same reference completes it. More: `paid` plus an `overpayment` record for refund or credit. Unknown
   reference: park in `payment_events` as unmatched for an operator screen. Duplicate event: ignored.
6. **Stock leaves at payment.** `stock_reservations (order_id, product_id, location_id, qty, expires_at)`
   hold availability (available = on hand minus live reservations) without moving stock; a cron sweep
   expires them. Payment after expiry: try to re-reserve; if stock is gone, accept the payment, set
   `needs_attention` (refund or backorder), never oversell silently.
7. **Payment after the business day closed.** The sale is recorded when payment is confirmed, in the
   day that is open then, exactly as returns already post to the current day (FR-RET-04): in continuous
   mode immediately; in daily mode with the day closed it waits as `paid_pending_day` and posts when a
   day opens. The order keeps its own created and paid timestamps.
8. **Creating the sale reuses `SaleModel::create`** inside one transaction (stock, ledger, FIFO, feed
   row), with `payment_method`, `payment_ref` and `order_ref` set, so nothing about stock or money is
   duplicated and the CRM receives it through the normal feed.

### 10.3 The self-order page: what it will need

- A public route per business (`/o/<business-slug>`), rate limited, CSP-clean (nonce, no inline
  handlers; the page is plain forms plus the delegated `ui.js`), mobile first, low data.
- Customer picks items from the live catalogue (respecting reservations), enters name and phone (the
  shared `Phone::normalize`), confirms, and is shown the payment details for that order only.
- The same page works for staff at the counter; the counter path pushes to the terminal.
- Anti-abuse: per-IP and per-phone limits on open orders, CAPTCHA-free proof of work or honeypot,
  short expiry, no stock reserved beyond a cap per phone.
- Consent text for the phone and name (NDPA), and a notice that the business sees them.
- An unauthenticated read of order status by an unguessable token, not an id.

---

## 11. Test strategy, local setup, rollout and effort

### 11.1 Test strategy (every app testable with the other stubbed out)

| Layer | What | Where |
|---|---|---|
| Core | Phone vectors (the ten from the draft plus more), Money vectors, signature vectors (valid, tampered body, wrong path, stale, replay, unknown key, key rotation), contract golden files | `core_scenarios.php`, run by both apps |
| IMS feed | Sale with phone writes exactly one pointer in the same transaction; a rolled-back sale writes none; void writes another; sale without phone writes none; Enterprise customer upsert; feed endpoint renders current state, coalesces, paginates; `ack` stores cursor, failures, links; retention purge; tenant isolation (an entity id from another tenant never renders) | `integration_scenarios.php` |
| IMS lookup | Local count and name; invalid phone; Enterprise customer; CRM enrichment against a **stub CRM** (PHP built-in server) that is fast, slow, down, and returns garbage; circuit breaker opens after 3 failures and closes after 60 s; the sale is never affected | `integration_scenarios.php` |
| IMS feed retention and resync | Purge never goes below the minimum and warns when configured lower; `changes.php` with a cursor above the watermark serves events normally; a cursor below it returns `409 resync_needed` with the head and **no events**; the head is never skipped silently; after the stub CRM records the head, runs the snapshot and sets its cursor to the head, it receives exactly the events written after it | `integration_scenarios.php` |
| IMS SSO | Authorize allowlist, code single use and expiry, state handling (with a stub CRM client), inactive user, expired tenant, revalidation `valid:false` after logout and deactivation, `return` allowlist | `sso_scenarios.php` |
| Integration off | Byte-identical sale, no rows, no fields, 404s (Sec. 9.2); the whole gate suite run with the flag off and on | `integration_off_scenarios.php`, CI matrix |
| CRM (its own session) | Handlers, idempotency, totals after any order of create and void, tenant isolation, backfill twice, pull loop with a **stub IMS** serving golden pages, transient versus deterministic failure handling | CRM `database/tests/` |
| Contract | The CRM's stub IMS and the IMS's stub CRM serve and accept the same golden JSON files from the core package, so the two sides cannot drift silently | core `contracts/v1/` |
| Browser | Headless Chrome: sale screen lookup fills name and label, CRM down does not slow typing, CSP stays strict, SSO redirect round trip with the real CRM | `database/tools/browser/` |

### 11.2 Local multi-app setup

Hosts: `127.0.0.1 bizlq.test ims.bizlq.test crm.bizlq.test`. Three Apache vhosts (document roots at each
repo's `public/`). Databases `ims_db`, `crm_db`. The same `INTEGRATION_SECRET` (and key id) in both
`config.php` files. `IMS_URL`, `CRM_URL`, `SITE_URL` in config, nothing hard-coded. Run migrations in
both, run the CRM pull by hand (`php database/pull_ims.php`), run the IMS suite and the CRM suite
independently (each stubs the other). A `docs/LOCAL-MULTI-APP.md` in each repo carries the steps.

### 11.3 Rollout order

Each step is independently shippable and leaves the IMS as it is today until step 6.

**Prerequisite (done): money in integer kobo.** The event payloads, the IMS columns and the CRM columns are all integer kobo, so the
IMS conversion (Part 1 item 2, migration 024, completed 2026-10-06 and verified) must be applied on every environment
(development, staging, production) **before step 1**. On production that is `php database/migrate.php --confirm-backup` after a
backup, with the before and after `money_totals.php` comparison showing zero differences (`docs/DEPLOYMENT.md`). Nothing in
steps 1 to 7 may be deployed to an environment that has not passed this.

| Step | What | Done when |
|---|---|---|
| prereq | Money in integer kobo applied and verified on the environment | `money_totals --compare` shows 0 differences; `money_scenarios` green |
| 0 | Core package: extract `Phone`, `Money`, `Integration`, contracts, design preset; IMS vendors it behind aliases | IMS gates unchanged and green; core gate green |
| 1 | IMS migrations 030 to 033, flags default off | `--status` all applied; integration-off gate green |
| 2 | IMS sale phone capture, local lookup, feed writes, internal feed endpoints, Customer sync panel (behind the flags, staging) | integration and lookup gates green |
| 3 | CRM pull job and handlers against the real staging IMS | A sale with a phone appears on the customer profile after one cron tick; voids show |
| 4 | SSO and revalidation | Open the CRM, land signed in; logout in either app signs out both within two minutes |
| 5 | CRM lookup enrichment and circuit breaker | Stub-CRM tests green; typing never waits |
| 6 | Per-tenant enablement: backfill, verify counts, set `tenants.crm_enabled` | Backfill run twice gives identical results; counts match the IMS for the pilot tenant |
| 7 | Pilot with one real tenant, then everyone | Lag and failures stay at zero for a week |

### 11.3a Rollout status

| Step | State | Notes |
|---|---|---|
| prereq: money in kobo | **Done 2026-10-06** on the development database | Production still needs `php database/migrate.php --confirm-backup` (Sec. 11.3). |
| 0: core package | **Done 2026-10-07** | `bizlq/core` 1.1.1 at `../core` (own git repository, tags `v1.0.0` to `v1.1.1`; 1.1.1 fixed `update-core.php` not copying `functions.php`, `compat/` and `views/`). Contains `Money`, `Phone`, the approved signing scheme (`Integration`, `NonceStore`, `SignedClient`), `CircuitBreaker`, `Schema`, the golden contracts in `contracts/v1/`, vectors and the design preset. The IMS vendors it at `vendor/bizlq/core` (pinned by `core.lock`), keeps its global `Money` / `Phone` / `Integration` names through `src/Helpers/core_aliases.php`, and builds its CSS from the shared preset (output byte-identical). 1.1.0 (2026-10-07) also folds in the generic classes the CRM kept in its `src/Core/` (`Database`, `Csrf`, `Flash`, `Sanitize`, `Http`, `HttpClient`, `Logger`, `Time`, `Uuid`, `functions.php`, `views/components.php`, `compat/globals.php`). New IMS gate `core_scenarios.php` (81 checks, includes a real signed round trip against a stub peer). |
| 1: IMS migrations 030 to 033, flags off | **Done 2026-10-07** | Migrations `030_integration_core.sql`, `030a_phone_e164_backfill.php` (the shared-normaliser backfill is its own file, because a migration is either SQL or PHP), `031_integration_feed.sql`, `032_sso.sql`, `033_crm_permissions.sql`. Gate `integration_off_scenarios.php` (32 checks). CI also runs the 16 older gates with the integration switched on. |
| 2: IMS capture, lookup, feed, internal endpoints, sync panel | **Done 2026-10-07** | Sale phone and name fields, feed pointers in the sale and customer transactions, `changes/ack/entity/snapshot`, retention purge with the safe minimum, Customer sync panel, `health.php` and super-admin lag warnings, `database/crm_enable.php`. Gate `integration_scenarios.php` (88 checks). |
| 3: CRM pull job and handlers | **Done by the CRM session, verified against the real IMS 2026-10-07** | Two-app run on ports 8081 and 8082: totals per phone match; resync after the feed was purged past the CRM cursor recovered via the snapshot (cursor set to the recorded head). |
| 4: SSO and revalidation | **IMS side done 2026-10-07**; browser round trip verified | `sso/authorize.php`, `sso_exchange.php`, `session.php`, logout return allowlist. Gate `sso_scenarios.php` (51 checks). |
| 5: lookup enrichment and circuit breaker | **IMS side done 2026-10-07**; verified in a real browser against the real CRM | `customer_lookup.php`, `crm_lookup.js`, breaker state in `integration_state`. Gate `lookup_scenarios.php` (33 checks). |
| 6: per-tenant enablement and backfill | Tooling done | `php database/crm_enable.php --tenant=ID`, the super-admin switch, and the CRM `backfill_from_ims.php`; to be run per business. |
| 7: pilot | Not started | |

**Decisions made while building (all additive to the contract above):**

- `authorize.php` issues a code to a business whose plan has **expired** (the identity then says `access: expired` and the CRM shows the notice); it refuses only when the business is not switched on or the user's role has neither CRM key.
- A CRM session also ends after an absolute **12 hours** (`session.php` answers `valid:false, reason:expired`); an expired plan is never a reason, it is `tenant.access`.
- `snapshot.php` carries an extra `enabled` flag and answers an empty page for a business that is not switched on or unknown, so a resync over every business the CRM mirrors never fails because one is off.
- `customers.phone_e164` is maintained whenever a customer is saved, whatever the switches say (it is derived data; nothing reads it while off). The new `sales` columns are written only while both switches are on.
- `line_total_kobo` is net line revenue plus the line tax, so the lines add up to `total_kobo`. Returns and credit notes are **not** reflected in the feed (the sale shows as recorded).
- `user.name` in the identity is the IMS username (the IMS has no separate display name).
- Constants a test harness must set first use `defined('X') || define('X', ...)` in `config.example.php`.
- Found in the real two-app run: the CRM sign-out form was blocked by its own `form-action 'self'` because Chrome checks the whole redirect chain of a form submission; the CRM now ends the chain on its own origin. The IMS sign-out is a plain GET link and is unaffected.

**Notes from the CRM session (2026-10-07), binding on rollout steps 1 to 4:**

- **Signing key:** the secret string is the HMAC key exactly as written (not hex-decoded). The IMS must reproduce both signatures in `vectors/signing.json` (the core gate does, from the vendored copy).
- **Sign-out return address:** the CRM sends people to `<CRM_URL>/login.php?signed_out=1` after sign-out. The IMS return-address allowlist (SSO sign-out) must include that URL, not only `SITE_URL` as the draft did.
- **Resync scope:** after `409 resync_needed` the CRM backfills every business it holds a mirror of, because it cannot see which ones the IMS has switched on. The snapshot endpoint must therefore answer for any tenant the CRM names, returning an empty snapshot (or a clear `not_enabled`) for a tenant with `crm_enabled = 0`, never an error that aborts the whole resync.

**Still not in the core:** `RateLimiter`, the migration runner and the backup script (Sec. 4.6); they move in when a second app needs them. The IMS keeps its own `Auth`, `Permission` and security headers (tied to its tenants and roles).

**For the CRM session (adopting the core):** its `src/Core/Phone.php` is the source of the core's `Phone` (same function, same
vectors; the core adds nothing the CRM does not already have). Its `Money::naira()` and `parseNaira()` are in the core's `Money`
with identical behaviour. Its `src/Core/Integration.php` implements the **draft** scheme and must be replaced by the core's
`Integration` (approved scheme: key id, nonce, body hash, version tag; see `vectors/signing.json` for the golden signatures its
implementation must reproduce). Since 1.1.0 the rest of its `src/Core/` (Csrf, Database, Flash, Http, HttpClient, Logger, Sanitize, Time, Uuid, functions, components) is in the core too, so the CRM can delete its copies. Run `php bin/update-core.php <crm path>` from the core repository to vendor it, and follow `docs/ADOPTING.md` in the core repository.

### 11.4 What changes in the CRM brief (so the other session is not surprised)

- Replace `api/v1/events.php` and `processed_events` with `database/pull_ims.php` (cron, `flock`),
  `sync_state` (cursor) and `sync_failures`. Handlers keep the dispatch-table shape: `sale.upserted`,
  `customer.upserted` (instead of `sale.created`, `sale.voided`, `tenant.updated`, `user.deactivated`).
- Add `sid` to the session and the 2-minute revalidation call; the 30-minute IMS-unreachable rule.
- The permission keys are `crm.view` and `crm.manage` (D3).
- `backfill_from_ims.php` pages `snapshot.php` and feeds the same handlers (idempotent by design now,
  so no synthesised UUIDs are needed).
- `customers/lookup.php` stays, called by the IMS only as optional enrichment.
- Add a Sync status page (lag, last run, failures, Retry).

### 11.5 Rough effort

Working days for one developer who knows the code; the CRM app itself is a separate estimate.

| Item | Days |
|---|---|
| Core package: extract, namespace, aliases, vendoring script, vectors, contract files | 3 to 4 |
| IMS migrations, flags, sale phone capture, normalisation, tests | 3 |
| Feed writes, feed and ack and entity and snapshot endpoints, signing and nonces, rate limits | 4 |
| Local lookup, CRM enrichment, circuit breaker, stub CRM tests | 2 |
| SSO authorize, exchange, revalidation, logout, allowlists, tests | 3 to 4 |
| IMS Customer sync panel, health additions, permission keys and role editor | 2 |
| Integration-off gate, CI matrix, docs, local setup notes | 2 |
| Multi-app QA, browser checks, pilot support | 3 |
| **IMS side total** | **about 22 to 24 days** |
| CRM side adaptation to this plan (pull job, sync pages, revalidation) | about 5 to 6 days on top of its own build |

### 11.6 Risks

| Risk | Mitigation |
|---|---|
| Cron granularity on a cheap host (some allow only 5 minutes) | The interval is a config value (`PULL_INTERVAL_SECONDS`, default 60) and **end-to-end latency equals that interval**: a sale appears in the CRM within one interval of being recorded. Correctness is unaffected. The value is used for the lag thresholds and the status pages ("expected delay: 1 minute"), so set it to match the real crontab schedule. State it in the tenant-facing copy. |
| Two CRM pulls overlapping | `flock` around the job and a unique key on every upsert. |
| Product renamed after a sale changes the name in a re-rendered event | Accepted: item names are display only; totals are in kobo and never change. |
| A bug in the shared core hits both apps | Pinned versions, per-app rollback, the core gate in both CIs. |
| Phone data quality (landlines, typos) | Strict normaliser, inline errors at capture, failures surfaced rather than swallowed. |
| Scope creep into reconciliation | Sec. 10 reserves seams only; nothing there is built. |
