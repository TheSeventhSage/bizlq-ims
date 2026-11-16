# Owner fixes plan (2026-11-16)

Issues the owner reported on 2026-11-16, the decisions made, and the order of work.
After each batch, two review agents run (a logic brute-tester and a findings recorder).

## Where each issue sits in the revamp

| Issue | Phase |
|---|---|
| Better sale screen and product picking | Phase 5 (the sale screen needs a product search instead of the full list) |
| Loading states, the new toast, invoice design | Touches Phase 5 (page rebuild); not listed there as features |
| Analysis made understandable | Touches Phase 6 (speed of analytics and financial); clarity is new |
| Automatic day open and close | Roadmap Phase 8 "continuous mode" (Enterprise only); for all businesses it is new |
| Close-day count differs from stock | A bug, in no phase |
| Category add, stock modal, phone and name, expense label, sale links, card titles, logo and colour, trademark | New |
| Separate frontend folder with components | In no phase; becomes the first step of Phase 5 |

## Causes found

- **A sale on 16 Nov was dated 10 Oct.** Sales are dated to the open day. The 10 Oct day was never closed, so it kept running and took later sales.
- **Close screen showed 7 while stock showed 5.** For a past day the close screen reads stock up to the end of that calendar date, so sales made later into the same open day were left out. The close action itself uses the real stock, so the screen and the saved record disagree.

## Decisions (owner, 2026-11-16)

1. Automatic days are a setting, automatic by default; manual open and close stays available.
2. After a day closes by itself, a void or refund of one of its sales is recorded as a correction on today.
3. The sales already dated into the stale 10 Oct day are left as they are.
4. "Powered by BIZLQ" shows on the public order page and the invoice. Only Enterprise can turn it off.
5. The expense category "Miscellaneous" is shown as "Miscellaneous (Other)". Display text only; the stored value does not change.

## Batches

1. **Fixes and quick wins**
   - Close screen uses real stock for an open day.
   - Sale form: the name fills in for a known phone and clears for a new one.
   - Stock modal shows current stock and has a "set new count" field filled with it.
   - Add a category from the product form; Categories moves from "More" into the Stock group.
   - Expense label "Miscellaneous (Other)".
   - Each sale in the financial Daily Summary links to the sale; Back returns to that summary and date.
   - Dashboard card titles say what they count and for which period.
2. **Automatic business day**
   - Sale date is always today in the business time zone.
   - The first action after midnight closes yesterday as of 23:59:59 ("not counted") and opens today; a scheduled script does the same on time.
   - Stock counts move to Count stock, any time.
   - Voids and refunds of a closed day post as today's correction.
   - Day-rule tests rewritten to the new rule.
3. **Frontend foundation (start of Phase 5)**
   - Shared components in `bizlq/core`; page layouts in each app's `resources/views/`; `public/` files only load data and pick a layout.
   - The **bizz** toast: enters top right as a circle with the icon, slides wide to show the text; on exit it squeezes to a thin line while fading; reduced motion respected. Replaces every alert in both apps.
   - Loading states on every button and in-page action.
4. **Branding**: logo upload (checked and resized), brand colour (readable text colour picked automatically), used on the order page and the invoice; "Powered by BIZLQ"; invoice redesign.
5. **Sale screen rebuild**: product search, better picker and layout; fixes its speed problem.
6. **Analysis made clear**: plain titles, a "what this means" line per figure, each figure shown as its sum (for example "Received 40 − Sold 30 − Adjusted 2 = Net change +8"); pre-summed daily figures for speed.

## Status (2026-11-16)

- **Batch 1:** done. Review findings fixed; gate `owner1` added by the tester agent. Reports: `docs/reviews/owner1-*.md`.
- **Batch 2:** built. Day mode `auto` is the default (migration 052, dev database migrated after a backup). Scheduled script `database/tools/day_rollover.php`. Earlier-day sales are refunded, not voided. Dedicated tests still to add.
- **Batches 3-5:** first versions built (bizz toast, loading states, branding, receipt and invoice, new sale screen). They are folded into the component library in `docs/PHASE-5-FRONTEND-PLAN.md` wave 1, not treated as final.
- **Batch 6:** moves into Phase 5 wave 3.
