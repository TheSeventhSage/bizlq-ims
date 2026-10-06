# Claude Code Brief: IMS

Repository: the existing BIZLQ IMS. You have two jobs, in this order:

1. Complete what remains in the IMS.
2. Design the integration between the IMS and a new, separate CRM app, and write it up as a plan for approval. Do not build the integration until the plan is approved.

Read first: `docs/PROJECT-SCOPE.md`, `docs/ROADMAP.md` (the invariants), `docs/SRS-ENTERPRISE.md` Appendix B, `docs/BUSINESS-DAY-MODEL.md`, `docs/TESTING.md`. Also in `handoff/`: `CRM-BUILD-BRIEF.md` (what the CRM will be) and `INTEGRATION-DRAFT.md` (a non-binding first pass at the connection).

Rules that apply throughout: INV-1 to INV-3 hold; every multi-table write is transactional; the gate suite, including `integrity_scenarios.php`, is green before you start and after every work item; no em dashes and no section sign anywhere in code, UI or docs (write "Sec." instead); docs are updated as each item lands so `PROJECT-SCOPE.md`, the README and SRS Appendix B always match the code.

## Part 1: Complete what remains

The open work is the table in `PROJECT-SCOPE.md` Sec. 4 and the list in Sec. 5. Before writing code, produce `docs/COMPLETION-PLAN.md`: every open item, in the order you will do it, with its dependencies, the risk to existing data, the migration it needs, and how you will test it. Order by correctness first (H items), then by what unblocks the most.

Then work through the plan item by item. Commit each item separately with its tests and doc updates.

Some items need a decision from the owner before building. Do not build these; list them at the top of the completion plan with the options and your recommendation, and move on:

- G1 global user attribution (`created_by` / `updated_by` everywhere). The owner asked to brainstorm it first.
- G2 user location tracking. Privacy and consent design must come first.
- H2 service items and H3 purchase, sale and profit taxes. Documented as deferred by the owner.
- Item 8, email login. Recommend supporting login by email or username, and say what changes.
- Item 14, server-side PDF invoices. Recommend whether browser print-to-PDF is acceptable.

Notes on specific items:

- Money in integer kobo (item 2) touches every money path. Plan it as its own phase with a data migration that is verified by recomputing every stored total before and after. Do not mix it with other work.
- Per-location sales (item 4) must also resolve the Main Location drift: today Main's stock is derived as product total minus other locations, so a sale at a non-main location reduces Main while the selling location stays the same. Decide whether Main keeps a derived figure or gets its own stored quantity, and prove the per-location sums with tests.
- CI (item 1): the repo is git. A GitHub Actions workflow with a MariaDB service that runs every gate suite on push is enough.
- Also fix the README leftovers: label cash-up as Enterprise in the feature table, change plans to `free` / `pro` to match the SRS, say test suites run against a local or staging database (not production), and replace every section sign in `docs/` with "Sec.".

## Part 2: Plan the CRM integration

### What we want

A separate CRM app (customer profiles, purchase history, notes, tags, retention, WhatsApp follow-up) on its own subdomain with its own database, on the same hosting plan as the IMS. See `CRM-BUILD-BRIEF.md` for the product. The IMS and the CRM work together as follows:

- The IMS stays the system of record for tenants, users, roles, plans, billing and every sale. The CRM never records sales.
- One login across both apps. Users never create a second account or password.
- Staff can add a customer's phone and name to any sale, SMB and Enterprise. When they type a number that has bought before, the name fills in automatically with a short summary such as "Returning customer, 7 purchases."
- Every sale with a customer reaches the CRM reliably, and voids are reflected. A slow, broken or offline CRM must never block, slow or fail a sale.
- The IMS's existing Enterprise customers (credit sales, invoices, receivables) keep working. Define how they relate to CRM customers.
- Existing history can be brought into the CRM once per tenant.
- No duplicated code between the two apps. Shared pieces (auth helpers, CSRF, phone normalization, request signing, money formatting, the design system) live in one shared core package both apps consume.

### What it must allow later, without a rewrite

- **Order reconciliation.** Matching an incoming payment to a specific order. The direction being explored: every order gets a unique payment identifier before money moves. At the counter, push the order amount to the business's Moniepoint POS terminal tagged with the order reference (Moniepoint POS API, push payment request with `merchantReference`, plus webhook subscription events). Remotely, a Monnify one-time account per order with the order reference, confirmed by Monnify's webhook. Undecided: whether each business connects its own payment accounts, or the platform holds one Monnify account with a sub-account per business.
- **A single self-order page per business.** A customer picks items, enters name and phone, confirms, and is shown payment details for that order. Once reconciliation confirms payment, the order becomes a sale in the IMS and a purchase in the CRM. Staff can use the same page at the counter. Stock leaves at payment, so the plan must account for reservations, expiries, wrong amounts, and payments that arrive after the business day has closed.

The plan must leave clean seams for both. Do not build either.

### Constraints

Cheap Nigerian shared hosting: PHP 8.1+, MySQL or MariaDB, cron jobs, no long-running daemons, no message brokers. Unreliable connectivity for end users. Tenant isolation on every query. Integer kobo for all money in new code. Africa/Lagos timezone. Everything must be testable with the other app stubbed out.

### What the plan must contain

Write `docs/CRM-INTEGRATION-PLAN.md`. It must be scalable, maintainable, optimized, readable, standard and performant, and it must justify its choices. Cover:

1. The options you considered (at least: separate apps over HTTP, separate apps with a shared core package, and anything better you can find) and why you chose one.
2. Data ownership: which app owns what, and how IDs map across them.
3. Authentication and session design across subdomains, including logout and deactivated users.
4. How sales and changes move from the IMS to the CRM: mechanism, ordering, idempotency, retries, failure states and how an operator sees and fixes stuck items.
5. The live fill-in lookup: latency target, timeout, and behaviour when the CRM is unavailable.
6. API contracts for every endpoint and payload, with versioning.
7. Security: request signing, replay protection, secrets handling, rate limits, and what each side must validate.
8. The shared core package: what goes in, how it is versioned and consumed, and how it deploys on shared hosting.
9. Migrations needed in the IMS, and confirmation that with the integration switched off the IMS behaves exactly as today.
10. The seams for order reconciliation and the self-order page, and what each will need when built.
11. Test strategy, local multi-app setup, rollout order, and a rough effort estimate.

Treat `INTEGRATION-DRAFT.md` as input to challenge, not a spec. Stop when the plan is written and wait for approval before implementing Part 2.

## Out of scope for this session

Building the CRM app itself (a separate session does that), building order reconciliation or the self-order page, and the marketing site.

## Finish with

A summary of everything completed in Part 1 (files touched, migrations, tests added), the decision list for the owner, and the location of both plan documents.
