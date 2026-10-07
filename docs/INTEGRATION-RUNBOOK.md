# Customer sync with the CRM: operator runbook

The design and the contract are in [CRM-INTEGRATION-PLAN.md](CRM-INTEGRATION-PLAN.md). This page is for the person who
switches it on, runs it, and fixes it. The Customers app (the CRM) has its own copy of the plan and its own runbook.

## What it does

- A sale that carries a customer phone number, and an Enterprise customer with a valid phone, leave a small **pointer** in
  `integration_feed` inside the same database transaction as the sale or customer. The CRM **pulls** the feed on a schedule
  and reads the current state of each record. Sales are never held up by the CRM, and never fail because of it.
- People sign in to the CRM **through the IMS** (the IMS is the identity provider). The CRM asks the IMS about each session
  every two minutes.
- Typing a phone on the sale screen fills the name from past sales at once; the CRM's view is added in the background.

## Two switches, both must be on

| Switch | Where | Default |
|---|---|---|
| `INTEGRATION_ENABLED` | `config/config.php` | `false` |
| `tenants.crm_enabled` | per business: super-admin tenant page, or `php database/crm_enable.php --tenant=ID` | `0` |

With either off the IMS behaves exactly as before: no phone fields, no feed rows, every integration URL answers a plain 404
(`database/tests/integration_off_scenarios.php` proves it).

## Configuration (`config/config.php`, see `config.example.php`)

| Constant | Meaning |
|---|---|
| `INTEGRATION_ENABLED` | the environment switch |
| `CRM_URL` | the Customers app, no trailing slash |
| `INTEGRATION_KEY_ID`, `INTEGRATION_KEYS` | the signing key(s): id => 64-hex secret, **the same string in both apps**. The secret text is the HMAC key as written (not hex-decoded). |
| `SSO_REDIRECT_URIS` | where a sign-in code may be sent: `['crm' => [CRM_URL . '/sso/callback.php']]`, exact match |
| `LOGOUT_RETURN_ALLOW` | where sign-out may send the browser: `[CRM_URL . '/login.php?signed_out=1']`, exact match |
| `FEED_RETENTION_DAYS` | how long feed rows are kept (default 30) |
| `CRM_BACKUP_INTERVAL_DAYS`, `FEED_RETENTION_MARGIN_DAYS` | defaults 1 and 7 |

**Retention rule:** `FEED_RETENTION_DAYS` must exceed `CRM_BACKUP_INTERVAL_DAYS + FEED_RETENTION_MARGIN_DAYS`. The purge never
goes below that minimum (9 days with the defaults), whatever the setting, and a warning shows on the Customer sync panel and the
super-admin dashboard when the setting is lower.

Use `defined('X') || define('X', ...)` for any constant a test harness may need to set first (the shipped template already does).

## Cron

The existing `run_jobs.php` entry also does the integration housekeeping (forget old request ids, purge the feed past its
retention, drop expired sign-in codes and dead CRM sessions) whenever `INTEGRATION_ENABLED` is on:

```
*/5 * * * * php /path/to/ims/database/run_jobs.php --notify --reconcile
```

The **CRM** runs its own pull job (`php database/pull_ims.php`, every `PULL_INTERVAL_SECONDS`, default 60). End-to-end latency from
a sale to the customer profile equals that interval.

## Switching a business on (rollout step 6)

1. `php database/crm_enable.php --tenant=ID` (fills the customers' normalised phones, sets the flag, prints the counts).
2. In the CRM: `php database/backfill_from_ims.php --tenant=ID --dry-run`, then for real, then **again**: the second run must change nothing.
3. Compare: the CRM's purchases for that business equal the IMS "sales with a phone"; its customers cover the distinct phones.
4. Give the roles that should see Customers the permissions **crm.view / crm.manage** (Owner and Manager have both, Cashier view).
   Super-admin and the role editor show the group only while the business is switched on.

`php database/crm_enable.php --tenant=ID --off` switches it off again; the CRM's sessions for that business end at the next revalidation.

## Where to look when something is wrong

| Symptom | Where it shows | What to do |
|---|---|---|
| The CRM is not collecting | **Customer sync** page (Waiting, Oldest waiting), `health.php` `crm_sync`, super-admin dashboard warning past 15 minutes | Start the CRM cron or the app. It catches up by itself; sales were never affected. |
| The CRM could not apply a record | Customer sync page, "Records the Customers app could not apply" | Fix the cause, press **Resend** (adds a fresh pointer), or press Retry in the CRM. |
| `409 resync_needed` | CRM sync page, IMS `logs/app.log` is quiet (this is normal after a restore) | Nothing: the CRM records the head, runs the snapshot for every business it mirrors, sets its cursor to the head. |
| `stale_timestamp` / `bad_signature` / `unknown_key` | `logs/app.log` on the IMS (`Internal API refused ...`), the CRM sync page | Fix the host clock (NTP); check the same secret and key id are in both configs. |
| Too many failed signatures | HTTP 429 `rate_limited` from the IMS | Wait a minute; find the misconfigured caller. |
| People land on "This sign-in link is not valid" | the IMS authorize page | The CRM `redirect_uri` is not exactly `SSO_REDIRECT_URIS`. |
| People get "No access to Customers" | the IMS authorize page | Their role lacks `crm.view`/`crm.manage`. |
| Sign-out of the CRM does not return to the CRM | | The return address is not exactly in `LOGOUT_RETURN_ALLOW`. |

## Rotating the secret (no downtime)

1. Add the new key to `INTEGRATION_KEYS` in **both** apps (`['k1' => old, 'k2' => new]`).
2. Switch each sender's active id (`INTEGRATION_KEY_ID`) to `k2`, IMS and CRM.
3. A day later remove `k1` from both.

## Restoring from a backup

- **IMS restored:** feed ids restart from the restored table; the CRM's cursor may then be ahead of the head. Run the CRM
  `pull_ims.php --reset-cursor=N` with the restored head, or resync.
- **CRM restored from its daily backup:** its cursor is at most a backup interval old, and the IMS still holds that much feed
  (the retention rule). It simply replays; applying an event twice is harmless. If the cursor is older than the retained feed it
  resyncs by itself (`409 resync_needed`).

## Privacy

Phone numbers and names are personal data (NDPA 2023): only the business's own customers, per business, sent only to the CRM,
never across businesses. An erasure request: delete in the CRM, and in the IMS clear `customer_phone` and `customer_name` on that
person's sales (they then drop out of the feed and the snapshot).

## Tests

`integration_scenarios.php` (capture, feed, signed endpoints, retention and resync), `integration_off_scenarios.php`, `sso_scenarios.php`
and `lookup_scenarios.php` (see [TESTING.md](TESTING.md)). CI also runs the 16 older gates with the integration switched on.
