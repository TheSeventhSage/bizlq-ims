# Handoff to the Customers app session (Phase 4)

This is written for the session that owns the Customers app (`crm-1b`). It could not be reached from the IMS session on 2026-10-19 (only an unrelated session was listed), so nothing in the Customers app was changed. Phase 4 starts here.

## What is ready on the IMS side

Core **2.1.0** (`core` repo, tag `v2.1.0`, branch `v2-kernel`) is vendored into the IMS. The Customers app is still pinned to core 1.1.1. Nothing changes for it until it runs `php bin/update-core.php <path-to-crm>` from the core repo and then `bin/check-lock.php` on its own `core.lock`.

The IMS now accepts and sends these **additive** contract fields (contract version 1 is unchanged, so an app that ignores them keeps working):

| Item | IMS behaviour | What the Customers app does next |
|---|---|---|
| CRM-006, feed epoch | `changes.php` answers carry `epoch`, a 16-character generation id. It changes when the feed is reset. | Store the epoch with the cursor. A different epoch means resync from a snapshot, never continue from the old cursor. |
| CRM-007, business-aware acks | An ack link or failure may carry `tenant_id`. The IMS ignores a link whose business does not own the row, and a business with Customer sync off cannot be linked at all. | Send `tenant_id` with every link and failure. |
| CRM-002, erasure | An erased customer is sent as `customer.upserted` with `phone: null`, `erased: true`, name "Erased customer". Their sales are re-sent with the phone and name removed. | On `erased: true`, erase the person's data (phone, name, notes, consent) in the Customers app and keep only aggregates. |
| F-046 | API tokens can be limited per resource (`read:products` and so on). | Nothing; the Customers app uses signed calls, not API tokens. |

The IMS also now refuses an ack link for a business that has sync off (RV-21). The contract order rule is met: the IMS side shipped first.

## What the Customers app still has to do (from the plan)

- Adopt the kernel: Context, the guard with the shared implication map, and Session (CRM-015); routes with its frozen paths kept (`customer.php?id=`, `sso/callback.php`, `api/v1/customers/lookup.php`, `logout.php?continue=1`).
- Settings through the kernel: message templates, lapsed days, export permission (CRM-005), consent (CRM-004); per-business sync state (CRM-008); one figures class (CRM-001, CRM-010); the test database guard (CRM-023).
- Keep `src/Integration`, `EventProcessor` and `PullJob` with their 275 contract checks, and add checks for the three fields above.
- Erasure and data export under the NDPA (CRM-002, CRM-003); CRM-012 to CRM-022 from its own log.
- The joint decision on access after expiry (CRM-021): the IMS now lets an expired business read and export its own records and refuses writes. The Customers app should do the same for its copy.

## How to check it works against the IMS

Run the IMS gate `database/tests/crmside_scenarios.php` (13 checks) and `integration_scenarios.php` (88). They cover the epoch, tenant-checked acks, the erased customer event against the contract schema, and that an unknown business cannot be linked.

## Rules to keep

Never re-vendor the Customers app from the IMS session. Comments in code are one line of 7 to 10 words. No native `alert`, `confirm` or `prompt`; use the in-app modal. Review agents (one logic brute-tester and one findings recorder) run after the phase, each with its own worktree and `*_test` database.
