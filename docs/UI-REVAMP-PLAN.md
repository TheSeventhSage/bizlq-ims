# BIZLQ UI Revamp + Post-Enterprise Backlog: Final Build Plan

**Status:** In progress, started 2026-07-18 (after Phase 10). Supersedes the sequence in
`POST-ENTERPRISE-BACKLOG.md` (which was written before the brand direction existed).
**Direction reference:** BIZLQ brand system + Inventory demo (see `bizlq-brand-system` memory).
**Safety net:** git baseline commit `0b472c8`; DB backup `ims_db_backup_20260718_145143.sql`.

---

## 1. Brand and color model (finalized with the user)

BIZLQ is a **branded house** (an ecosystem of products). Every product shares one identity,
type, component system, and neutral/semantic palette. A product differs from its siblings by
**one thing: its primary color.**

- **Primary = the product color.** For this product (Inventory / IMS) the primary is **jade green**.
  It is a *main* color, not just an accent: it colors the product shell (sidebar) and primary actions.
- **Secondary / accent = BIZLQ indigo.** The house color, shared across all products. Used for
  ecosystem moments (master logo, product switcher, cross-product links, the Enterprise signal).
- **Semantic state = global,** identical in every product: **success, warning, danger (error), info.**
- **Neutrals + typography = global** house. Cool, faintly neutral surfaces and text; Hanken Grotesk
  for everything, JetBrains Mono for data (money, SKUs, quantities, IDs).

**Theme:** light-mode by default (never auto-follows the OS). Dark is an opt-in option applied via
`data-theme="dark"`. Every color comes from ONE token block; dark is overrides of the same names.

**Token roles (semantic, not hue-named):**

| Group | Tokens |
|---|---|
| Page / surfaces | `--canvas`, `--surface`, `--surface-2`, `--surface-3` |
| Text | `--text`, `--text-2` (muted), `--text-3` (faint) |
| Borders | `--border`, `--border-2` |
| Primary (product) | `--primary`, `--primary-strong`, `--primary-soft`, `--primary-border`, `--on-primary` |
| Secondary (BIZLQ) | `--secondary`, `--secondary-strong`, `--secondary-soft`, `--secondary-border`, `--on-secondary` |
| Product shell | `--shell`, `--shell-2`, `--shell-line`, `--on-shell`, `--on-shell-muted` |
| Success | `--success`, `--success-fg`, `--success-bg`, `--success-border` |
| Warning | `--warning`, `--warning-fg`, `--warning-bg`, `--warning-border` |
| Danger / error | `--danger`, `--danger-fg`, `--danger-bg`, `--danger-border` |
| Info | `--info`, `--info-fg`, `--info-bg`, `--info-border` |

A future product (BIZLQ Finance, etc.) overrides only `--primary*` and `--shell*`. Everything else
stays. Tailwind exposes these as semantic utilities (`bg-primary`, `text-ink-2`, `border-line`,
`bg-success-bg text-success-fg`, `bg-shell`, and so on) so pages never hardcode a raw color.

---

## 2. Sequence (design foundation first, one sweep per page)

Rationale: doing copy/UX on the old markup and then re-skinning would edit and re-test ~40 pages
twice. So the foundation lands first, then each page is touched **once**.

1. **Foundation**
   - Token layer in `resources/tailwind.css` (light `:root` + `[data-theme="dark"]`).
   - `tailwind.config.js`: semantic colors + font families (additive; default Tailwind palette stays
     so unswept pages keep working during the migration).
   - Self-host Hanken Grotesk + JetBrains Mono (`@font-face`, fallback-safe).
   - Shared component partials: page header, card, stat/KPI, button, badge, table shell, filter bar,
     form field, empty state.
   - Re-skin the app shell (`layouts/main.php`), rebuild CSS, verify live.
2. **Page sweep** (dashboard, then catalog, stock, sales/money, enterprise surfaces, platform, admin).
   Each page: apply the system + fold in the copy fixes and UX below, and move inline `on*` handlers to
   `addEventListener` (finishes the deferred Phase 10 CSP hardening while the markup is open anyway).
   - **A1** remove all em dashes.
   - **C1** "COGS" to plain language in the UI (keep COGS in exports/reports). **C2** rename "Run"
     buttons to say what they do. **C3** "Stock Movements" / "Stock Log" to "Stock Changes". **C4**
     clearer sale reference/labeling.
   - **B2** self-explanatory inventory tabs + a real filter UI (chips / multiselect / date range).
     **B3** a standard, discoverable "Export CSV" affordance on every table.
3. **Schema features** (backup + additive, tier-gated, SMB and tenant-1 byte-identical):
   - **D1/D2** capture customer + operator on every sale; show on detail/receipt.
   - **F1/F2** receipt image + creator on expenses.
4. **Mobile scan intake**
   - **E1** scan-to-identify intake screen (quantity, batch, expiry, cost).
   - **E2** rapid continuous batch-intake **session**: open once, then scan + fill + save in a loop
     until "Stop". Builds on `BarcodeModel::resolve`, `BatchModel`, and the GRN/opening-batch path.
5. **Hold: G (brainstorm).** G1 (global actor stamp on every write) and G2 (login + continuous
   location tracking, privacy-sensitive) are NOT built now. Dedicated design session later.

**Invariants held throughout:** INV-1 (every enterprise feature additive, SMB rows unchanged), no
corruption of production tenant 1, verified backup before each schema change, all 12 logic gates stay
green, and no global crons run against live data.
