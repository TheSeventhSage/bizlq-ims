# Handover: design reset before more Phase 5 coding

**Update 17 Nov 2026:** the owner approved the mockups (phone tables are option B), the spec is `docs/DESIGN-SPEC.md`, and Phase 5 steps A to H are built and tested. See section 9 of `docs/PHASE-5-FRONTEND-PLAN.md` for what is done and what is open. The rest of this note is the history.

Written 16 Nov 2026 for a new session taking over. Branch `revamp/wave-f`. Read this, then `docs/PHASE-5-FRONTEND-PLAN.md` section 7.

## Where things stand

- Phase 5 moves every screen into `frontend/pages` using shared `bz_` components from `../core/views/ui/`.
- Rebuilt so far: dashboard, new sale, sales list, sale detail. Everything else is still the old look.
- The owner is unhappy with the result and has stopped coding until the design is agreed.
- Last commits: IMS `dbd23f5`, core `7356089`. `public/vat_report.php` has an uncommitted change that is the owner's, not ours.

## The owner's instruction (16 Nov)

1. Study real designs on Pinterest, Behance and ThemeForest and bring back good, distinctive ideas. Not done yet: only two web searches were run.
2. No more coding until the design is sanded down on screenshots.
3. Plan the work so agents do the repeats and tokens are not wasted.

Design direction in their words: simple, premium, calm, easy to use, smooth animation only where needed (like the toast). An inventory SaaS dashboard, not a POS. Reference: https://dreamscore.dreamstechnologies.com/tailwind/index.html

## Screenshots of the current state

In `docs/screens/2026-11-16/`, desktop (1366) and phone (390) for: dashboard, new-sale, products, sales-table, settings, financials.

## Problems seen in them

1. Sale cart: an added item cannot be removed or have its quantity changed from the cart. The owner called this out by name.
2. The restocking banner covers the bottom of every page, including pagination.
3. Three looks at once: Products, Settings and Financials still use capital-letter headings, a blue Apply button and old filters.
4. Phone tables are too tall: six lines per product, five per sale. The owner's reference shows a real table with about ten rows and a sideways swipe.
5. Pagination is only Back and Next, with no page numbers.
6. Dashboard on phone stacks four tall cards before the graphs.
7. Financials shows raw dates (2026-11-01, 11/16/2026) and the word "COGS".
8. The page title appears twice: top bar and page heading.

## Open question for the owner

Phone tables: real columns with a sideways swipe (their picture), or compact two-line rows that open on tap. Not answered yet. Mock up both.

## Agreed plan

1. Research: save reference pictures from Behance, ThemeForest and Pinterest.
2. Mockups before code: a table page, a form or settings page, and the sale page with a proper cart, at desktop and phone, for the owner to approve.
3. Write one design spec in the repo with one finished example of each template.
4. Agents do the repeats: one per group of screens, in parallel, on a cheaper model, each given only the spec and the example, each touching only its own page files.
5. One check per wave: one Tailwind build, one full test run, one screenshot pass, then the two review agents.
6. A fresh session per wave to keep history small.

## Rules that must not be broken

- Never change the colour tokens (`--primary`, `--shell*`, active nav) and never drop an existing chart or figure without asking.
- No pill buttons. Font stays Hanken Grotesk.
- No `alert`, `confirm` or `prompt`; use the in-app modal and toast.
- Code comments: one line, 7 to 10 words, only where needed.
- UX rules: global CLAUDE.md rule 3. Design at 360px first.
- Tests never touch `ims_db`; they use `ims_test`.
- Do not say the revamp is finished.
- Keep replies short; the owner dislikes wasted tokens.

## How to run things

- Tailwind: `npx tailwindcss -i resources/tailwind.css -o public/assets/vendor/app.css --minify`. Class names must be literal.
- All tests: `C:\xampp\php\php.exe database/tests/run_all.php` (no arguments). One suite: `C:/xampp/php/php.exe database/tests/<name>_scenarios.php`. Core: `C:/xampp/php/php.exe ../core/tests/core_scenarios.php`.
- A full run resets `ims_test`; recreate the demo login after it with `php database/tests/_demo_tenant.php create` (demo / demopass123).
- Test server: `php database/tests/serve.php 8097`. Settings lives at `/settings`, not `app.php`.
- The app scrolls inside `<main>`, so full-page screenshots do not work; scroll `main` instead.
- MySQL may stop by itself: `C:\xampp\mysql\bin\mysqld.exe --defaults-file=C:\xampp\mysql\bin\my.ini --standalone`.

## Still owed

- A full test run after the last `sale.js` guard fix (owner2 passed alone, 182 of 182).
- Review agents for wave 1 and the wave 2 start; both stopped on the usage limit and produced nothing.
- Wave 2 remainder: Stock, Products, Categories, Expenses, Count stock, Add new stock. Do not start until the mockups are approved.
- Small: favicon is missing; the demo tenant has no credit customers, so the credit-limit tick was never seen in a browser.
