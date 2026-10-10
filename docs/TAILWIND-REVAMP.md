# Task: move the whole platform to Tailwind and revamp the design

**Status:** planned, waiting for the owner's directives. Nothing here is started. Opened 2026-10-10.
Builds on [UI-REVAMP-PLAN.md](UI-REVAMP-PLAN.md) (foundation, shell and dashboard are done; the page sweep is not).

## Where things stand today (measured 2026-10-10)

| Area | State |
|---|---|
| IMS (`ims/`) | Tailwind is already built (`resources/tailwind.css` to `public/assets/vendor/app.css`, tokens from the shared core preset). But 50 of its 57 pages still use the raw palette (`slate-`, `indigo-`, `amber-` and so on): about 2,430 class uses, plus 76 inline `style=` attributes. Only the shell, dashboard, order page and a few newer pages use the semantic tokens (`bg-primary`, `text-ink-2`, `border-line`). |
| Order page | Styled by 1,389 lines of hand-written `public/assets/css/order.css`, not by Tailwind utilities. |
| Dialog | The in-app confirmation dialog is hand-written CSS in `resources/tailwind.css` (`.ims-dlg*`). |
| Customers app (`crm/`) | Own Tailwind build and tokens (deep navy). Not audited for legacy classes yet. |
| Marketing site (`site/`) | Own Tailwind build; component CSS in `resources/site.css`. |
| Shared | `bizlq/core` holds the token preset; the three apps copy their own token values. |

## Scope still to be decided by the owner's directives

- What "revamp" means: new visual language for every app, or one app first (IMS, Customers, site, order page).
- Whether the three apps share one design system and one build, or stay separate builds with shared tokens.
- Whether hand-written CSS (order page, dialog, site components) is rewritten as utilities or moved into a small component layer.
- Dark mode, density (compact tables for the back office), mobile-first rules, and branding changes (logo, colours, fonts).
- Order of work, and what must not change.

## Constraints that stay

- No CDN, no external requests; fonts and scripts self-hosted; strict CSP (nonce, no inline handlers, no `eval`).
- The gates stay green (`database/tests`, 21 suites), including `csp_scenarios.php`; the committed `app.css` must match `npm run build:css`.
- No behaviour change hidden inside a restyle: SMB and Enterprise gating, INV-1 to INV-3 and the transactional rules are untouched.
- Docs match code; no em dashes or section sign; line endings LF.
- In-app dialog instead of browser alert and confirm; code comments one short line.

## Proposed phases (to be confirmed or replaced by the owner's directives)

1. **Decide and freeze** the design direction and tokens (this document gets the directives).
2. **Foundation:** one component vocabulary (buttons, inputs, tables, cards, badges, dialogs, empty states) as Tailwind-based partials.
3. **Sweep the IMS pages** by group (catalog, stock, sales and money, Enterprise surfaces, platform, admin), replacing raw palette classes and inline styles, with a page snapshot before and after.
4. **Order page, dialog and site** moved off hand-written CSS.
5. **Customers app** aligned to the same vocabulary.
6. **Close-out:** remove the legacy palette from the Tailwind config, rebuild, run all gates and the browser checks.

## Directives from the owner

_(to be added)_
